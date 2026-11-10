<?php
/**
 * Compliance Attestation Export — G1
 *
 * Auditor-ready export of acknowledgement records as either:
 *  - CSV (machine-readable, with a SHA-256 checksum in the trailer)
 *  - PDF (rendered via PDF_Manager / Dompdf, with branded cover and a
 *         checksum line carrying the same export checksum so the CSV and
 *         PDF of the same export can be matched)
 *
 * Each row exports the Phase 2 provenance columns (`role_at_ack`,
 * `ack_source`, `content_hash_at_ack`) so an auditor sees:
 *  - Who acknowledged (user_login, display_name, email)
 *  - In what role at the moment of ack (NOT current role)
 *  - Which document and version
 *  - The SHA-256 of the version content at ack time (empty if it pre-dates content hashing)
 *  - When (UTC ISO 8601)
 *  - Source (ui / proxy / attestation)
 *
 * The export checksum is a SHA-256 digest of the canonicalised CSV body (LF
 * line endings, no BOM). Both formats carry it, so an auditor can confirm that
 * a CSV and a PDF were produced from the same rows by re-running the same
 * SHA-256 over the CSV body. It is an unkeyed digest: it detects accidental
 * corruption and mismatched artefacts, and is not proof against deliberate
 * editing, because anyone who alters the file can recompute it.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-refusal.php';

/**
 * Class Attestation_Export
 */
class Attestation_Export {

	/**
	 * Singleton instance
	 *
	 * @var Attestation_Export|null
	 */
	private static ?Attestation_Export $instance = null;

	/**
	 * The column registry for this request (export_columns(), built once).
	 *
	 * @var array<string,callable>|null
	 */
	private ?array $columns = null;

	/**
	 * The canonical attestation filter clause used at both query sites.
	 *
	 * Fixed five-predicate, ten-placeholder arity; bind order is from flag,
	 * from, to flag, to, document_id, document_id, role_at_ack, role_at_ack,
	 * ack_source, ack_source. See {@see build_where_args()} for the sentinel
	 * semantics.
	 *
	 * IMPORTANT — this constant is the documented reference form, NOT the
	 * string the queries use. Each query inlines the clause as a literal
	 * instead of concatenating this constant, because WPCS cannot trace a
	 * class constant into $wpdb->prepare() and reports `PreparedSQL.NotPrepared`
	 * on `'…' . self::WHERE_CLAUSE_SQL`. Using the constant at the call sites
	 * would reintroduce exactly the suppression this rewrite exists to delete.
	 *
	 * Why a fixed literal at all: static analysis of a direct database call
	 * judges how the fragment was assigned, not whether it carries data, and
	 * rejects every conditional construction: a `.=` chain in `if` branches,
	 * `implode( ' AND ', $where )`, and a value returned from a method are all
	 * reported "assigned unsafely". Each optional predicate is instead a no-op
	 * inside a fixed literal — `( %s = '' OR col = %s )` — so the SQL text
	 * never varies and there is nothing left for that analysis to flag.
	 *
	 * PERF-S1-01 — the two DATETIME predicates are switched off by an integer
	 * presence flag (`%d = 0 OR …`), never by an empty-string sentinel, and
	 * their comparison slot always binds a real DATETIME. MySQL 8 rejects
	 * `acknowledged_at >= ''` as ERROR 1525 at constant folding, before an
	 * `'' = ''` short-circuit applies and under WordPress's own session
	 * sql_mode, so the old `( %s = '' OR a.acknowledged_at >= %s )` form failed
	 * every export with a blank date.
	 * AttestationWhereClauseGuardTest asserts every inlined copy matches this
	 * constant verbatim, so the two cannot drift.
	 *
	 * @var string
	 */
	protected const WHERE_CLAUSE_SQL = "1=1 AND ( %d = 0 OR a.acknowledged_at >= %s ) AND ( %d = 0 OR a.acknowledged_at <= %s ) AND ( %d = 0 OR a.document_id = %d ) AND ( %s = '' OR a.role_at_ack = %s ) AND ( %s = '' OR a.ack_source = %s )";

	/**
	 * The bound an absent "from" date compares against: DATETIME's own minimum.
	 *
	 * Bound with a 0 presence flag, so the predicate is a no-op either way; the
	 * comparison slot just never carries '' (PERF-S1-01).
	 */
	private const OPEN_FROM = '1000-01-01 00:00:00';

	/**
	 * The bound an absent "to" date compares against, and the keyset cursor's
	 * start: DATETIME's own maximum.
	 */
	private const OPEN_TO = '9999-12-31 23:59:59';

	/**
	 * Get singleton instance
	 *
	 * @return Attestation_Export
	 */
	public static function instance(): Attestation_Export {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Id of the attestation form's job-runner string island.
	 */
	private const JOB_CONFIG_ID = 'dpma-attestation-job-config';

	/**
	 * Constructor — registers the admin-post handler, the background PDF job
	 * type, the form's script and the job status page's way back.
	 */
	private function __construct() {
		add_action( 'admin_post_dpma_attestation_export', array( $this, 'handle_export_request' ) );
		add_action( 'dpma_register_job_types', array( $this, 'register_job_type' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'dpma_job_status_return_link', array( $this, 'job_return_link' ), 10, 2 );
	}

	/**
	 * The job status page of a background PDF export links back to the
	 * Attestation record section of the Evidence & Exports screen.
	 *
	 * @param mixed    $link {url, label}.
	 * @param Jobs\Job $job  The job shown.
	 * @return mixed
	 */
	public function job_return_link( $link, $job ) {
		if ( ! $job instanceof Jobs\Job || Jobs\Attestation_Pdf_Job::ID !== $job->type ) {
			return $link;
		}
		$url = Admin\Exports_Screen::url( 'attestation' );
		if ( '' === $url ) {
			return $link;
		}
		return array(
			'url'   => $url,
			'label' => __( 'Back to the attestation record', 'dantian-policy-management' ),
		);
	}

	/**
	 * PF-F22-4 — register the background PDF export (`dpma.attestation_pdf`).
	 *
	 * A PDF used to be rendered in one synchronous Dompdf pass of every row
	 * inside the admin-post request. The job collects the rows in
	 * keyset pages and renders one bounded volume per step instead (D-4).
	 *
	 * @return void
	 */
	public function register_job_type(): void {
		Async_Jobs::register( new Jobs\Attestation_Pdf_Job() );
	}

	/**
	 * Load the form's script on the Attestation record section only. Without
	 * JavaScript the form posts to handle_export_request(), which starts the
	 * same background PDF job and redirects to its status page.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_assets( string $hook ): void {
		if ( ! Admin\Exports_Screen::is_open( $hook, 'attestation' ) ) {
			return;
		}
		if ( ! current_user_can( Jobs\Attestation_Pdf_Job::CAPABILITY ) ) {
			return;
		}
		Plugin::enqueue_module( 'dpma-attestation-export' );
		Jobs\Jobs_Rest::enqueue_runner();
	}

	/**
	 * Render the attestation export form.
	 *
	 * Called from the Evidence & Exports screen's Attestation record section,
	 * which prints the heading and summary above it.
	 */
	public function render_form(): void {
		// G12 — auditor role with dpma_view_acknowledgements can run exports
		// (read-only operation). Write/admin paths still gate on manage cap.
		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) && ! current_user_can( 'dpma_view_acknowledgements' ) ) {
			return;
		}

		// Ack-required document set is owned by Acknowledgements (shared with any
		// other export) so the CPT option, meta key, bound and ordering cannot drift.
		$documents    = Acknowledgements::get_ack_required_documents();
		$required_ids = Acknowledgements::instance()->get_ack_required_document_ids();
		// F-S14-01: documents that hold evidence but no longer require
		// acknowledgement (retired, unpublished) stay exportable, in their own
		// group. A document that still requires it is not in that group, even
		// when it sits past the picker's bound.
		$retired = self::retired_documents( $required_ids );
		// F-S15-01, F-S30-05: both lists are bounded; say so when the set behind either is longer.
		$picker_notice = self::picker_truncation_notice( count( $documents ), count( $required_ids ), count( $retired['titles'] ), $retired['total'] );
		// D0067 — the picker names a document the viewer may not see with the
		// neutral label; it stays selectable, as an exporter may still hold its rows.
		$document_titles = self::viewer_titles( wp_list_pluck( $documents, 'post_title', 'ID' ) );
		$retired_titles  = self::viewer_titles( $retired['titles'] );
		$roles     = wp_roles()->get_names();
		$today     = wp_date( 'Y-m-d' );
		$thirty    = gmdate( 'Y-m-d', strtotime( '-30 days', strtotime( $today ) ) );
		// The background PDF job is reached through the view capability, which
		// the Acknowledgements screen itself requires.
		$async_pdf = current_user_can( Jobs\Attestation_Pdf_Job::CAPABILITY );
		?>
		<div class="dpma-attestation-export">
			<p class="description">
				<?php
				esc_html_e( 'Generate an auditor-ready record of acknowledgements with full provenance: user, role at the moment of acknowledgement, document version, SHA-256 content hash, UTC timestamp, and source. CSV and PDF outputs share an export checksum so the two artefacts are linkable.', 'dantian-policy-management' );
				?>
			</p>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-attestation-form">
				<input type="hidden" name="action" value="dpma_attestation_export">
				<?php wp_nonce_field( 'dpma_attestation_export', 'dpma_attestation_nonce' ); ?>

				<table class="form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row">
								<label for="dpma-att-format"><?php esc_html_e( 'Format', 'dantian-policy-management' ); ?></label>
							</th>
							<td>
								<select id="dpma-att-format" name="format">
									<option value="csv"><?php esc_html_e( 'CSV (.csv)', 'dantian-policy-management' ); ?></option>
									<option value="pdf"><?php esc_html_e( 'PDF (.pdf)', 'dantian-policy-management' ); ?></option>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="dpma-att-from"><?php esc_html_e( 'Acknowledged from', 'dantian-policy-management' ); ?></label>
							</th>
							<td>
								<input type="date" id="dpma-att-from" name="from" value="<?php echo esc_attr( $thirty ); ?>">
								<span class="description"><?php esc_html_e( 'Defaults to last 30 days. Leave blank for no lower bound.', 'dantian-policy-management' ); ?></span>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="dpma-att-to"><?php esc_html_e( 'Acknowledged to', 'dantian-policy-management' ); ?></label>
							</th>
							<td>
								<input type="date" id="dpma-att-to" name="to" value="<?php echo esc_attr( $today ); ?>">
								<span class="description"><?php esc_html_e( 'Inclusive end of range. Leave blank for no upper bound.', 'dantian-policy-management' ); ?></span>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="dpma-att-document"><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></label>
							</th>
							<td>
								<select id="dpma-att-document" name="document_id"<?php echo '' !== $picker_notice ? ' aria-describedby="dpma-att-document-note"' : ''; ?>>
									<option value="0"><?php esc_html_e( 'All documents', 'dantian-policy-management' ); ?></option>
									<?php foreach ( $document_titles as $doc_id => $doc_title ) : ?>
										<option value="<?php echo esc_attr( $doc_id ); ?>"><?php echo esc_html( $doc_title ); ?></option>
									<?php endforeach; ?>
									<?php if ( ! empty( $retired_titles ) ) : ?>
										<optgroup label="<?php esc_attr_e( 'No longer requiring acknowledgement', 'dantian-policy-management' ); ?>">
											<?php foreach ( $retired_titles as $doc_id => $doc_title ) : ?>
												<option value="<?php echo absint( $doc_id ); ?>"><?php echo esc_html( $doc_title ); ?></option>
											<?php endforeach; ?>
										</optgroup>
									<?php endif; ?>
								</select>
								<?php if ( '' !== $picker_notice ) : ?>
									<p class="description" id="dpma-att-document-note"><?php echo esc_html( $picker_notice ); ?></p>
								<?php endif; ?>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="dpma-att-role"><?php esc_html_e( 'Role at acknowledgement', 'dantian-policy-management' ); ?></label>
							</th>
							<td>
								<select id="dpma-att-role" name="role_at_ack">
									<option value=""><?php esc_html_e( 'Any role', 'dantian-policy-management' ); ?></option>
									<?php foreach ( $roles as $slug => $label ) : ?>
										<option value="<?php echo esc_attr( $slug ); ?>"><?php echo esc_html( translate_user_role( $label ) ); ?></option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
						<tr>
							<th scope="row">
								<label for="dpma-att-source"><?php esc_html_e( 'Source', 'dantian-policy-management' ); ?></label>
							</th>
							<td>
								<select id="dpma-att-source" name="ack_source">
									<option value=""><?php esc_html_e( 'Any source', 'dantian-policy-management' ); ?></option>
									<option value="ui"><?php esc_html_e( 'UI (user clicked acknowledge)', 'dantian-policy-management' ); ?></option>
									<option value="proxy"><?php esc_html_e( 'Proxy (admin delegated)', 'dantian-policy-management' ); ?></option>
									<option value="attestation"><?php esc_html_e( 'Owner sign-off', 'dantian-policy-management' ); ?></option>
								</select>
							</td>
						</tr>
					</tbody>
				</table>

				<p>
					<button type="submit" class="button button-primary">
						<?php esc_html_e( 'Generate attestation export', 'dantian-policy-management' ); ?>
					</button>
				</p>

				<?php if ( $async_pdf ) : ?>
					<?php /* PF-F22-4 — a PDF is prepared in the background; the runner reveals this region. Without JavaScript the handler starts the same job and redirects to its status page. */ ?>
					<div class="dpma-job" data-dpma-job-region data-dpma-job-type="<?php echo esc_attr( Jobs\Attestation_Pdf_Job::ID ); ?>" data-dpma-job-config="<?php echo esc_attr( self::JOB_CONFIG_ID ); ?>" hidden>
						<progress max="100" value="0" aria-label="<?php esc_attr_e( 'Attestation PDF export progress', 'dantian-policy-management' ); ?>"></progress>
						<p role="status" aria-live="polite" aria-atomic="true"></p>
						<p role="alert" hidden></p>
						<?php /* no-js-exempt: the cancel button sits in a region that stays hidden until the job runner reveals it, so it never renders without JavaScript */ ?>
						<button type="button" class="button" data-dpma-job-cancel><?php esc_html_e( 'Cancel', 'dantian-policy-management' ); ?></button>
						<a class="button button-primary" data-dpma-job-download hidden><?php esc_html_e( 'Download', 'dantian-policy-management' ); ?></a>
					</div>
					<?php
					Json_Island::defer( self::JOB_CONFIG_ID, self::job_config() );
					?>
				<?php endif; ?>

				<p class="description">
					<?php esc_html_e( 'An export holds every record that matches your filter, however many there are; a large one can take a while to prepare.', 'dantian-policy-management' ); ?>
				</p>
				<?php if ( $async_pdf ) : ?>
					<p class="description">
						<?php
						printf(
							/* translators: %d: rows per PDF part */
							esc_html__( 'A PDF export is prepared in the background, and its progress is shown while it runs. A PDF of more than %d rows is split into numbered parts, delivered together as one ZIP file; every part carries the same export checksum.', 'dantian-policy-management' ),
							(int) Jobs\Attestation_Pdf_Job::volume_rows()
						);
						?>
					</p>
				<?php endif; ?>
			</form>
		</div>
		<?php
	}

	/**
	 * The attestation form's runner strings: the progress text of each job
	 * phase (the job's progress label keys).
	 *
	 * @return array<string,mixed>
	 */
	private static function job_config(): array {
		return array(
			'i18n' => array(
				'attestationCollect' => __( 'Reading acknowledgement records…', 'dantian-policy-management' ),
				'attestationRender'  => __( 'Rendering the PDF… each part can take up to a minute.', 'dantian-policy-management' ),
				'attestationPackage' => __( 'Packaging the export…', 'dantian-policy-management' ),
			),
		);
	}

	/**
	 * Handle the form submission.
	 *
	 * CSV streams a downloadable file. A PDF starts the background PDF job and
	 * redirects to its status page: a submit
	 * without JavaScript runs the same full job as the script does, not the
	 * single-pass synchronous render. A user the job is not available to (the
	 * manage capability without the view capability the job runs under) is
	 * refused with a 403; there is no synchronous fallback (F-S28-01).
	 */
	public function handle_export_request(): void {
		if (
			! isset( $_POST['dpma_attestation_nonce'] )
			|| ! wp_verify_nonce(
				sanitize_key( wp_unslash( $_POST['dpma_attestation_nonce'] ) ),
				'dpma_attestation_export'
			)
		) {
			Refusal::deny( __( 'Security check failed. Please refresh and try again.', 'dantian-policy-management' ) );
		}

		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) && ! current_user_can( 'dpma_view_acknowledgements' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		// Each filter is read by name through its type sanitiser; the shared
		// validator below applies the allow-lists and the date check.
		$filters = $this->sanitize_filters(
			array(
				'format'      => isset( $_POST['format'] ) ? sanitize_key( wp_unslash( $_POST['format'] ) ) : 'csv',
				'from'        => isset( $_POST['from'] ) ? sanitize_text_field( wp_unslash( $_POST['from'] ) ) : '',
				'to'          => isset( $_POST['to'] ) ? sanitize_text_field( wp_unslash( $_POST['to'] ) ) : '',
				'document_id' => isset( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0,
				'role_at_ack' => isset( $_POST['role_at_ack'] ) ? sanitize_key( wp_unslash( $_POST['role_at_ack'] ) ) : '',
				'ack_source'  => isset( $_POST['ack_source'] ) ? sanitize_key( wp_unslash( $_POST['ack_source'] ) ) : '',
			)
		);

		// F11-07 — a document filter is accepted only for a document the form
		// offers. The ID arrives from the client, and describe_filters() reads that
		// post's title into the trailer, the PDF header and the event log, so an
		// unchecked ID would disclose the title of any post to a view-only
		// (auditor) role. Refused rather than widened to "all documents", so a
		// tampered request cannot quietly return a different export.
		if ( ! $this->document_filter_allowed( $filters ) ) {
			wp_die(
				esc_html__( 'The selected document is not available for export.', 'dantian-policy-management' ),
				'',
				array( 'response' => 400 )
			);
		}

		// CSV exports always use chunked streaming (S3-3 graduated — unconditional).
		// Bounded memory per chunk; hash computed incrementally.
		if ( 'csv' === $filters['format'] ) {
			// The stream records the export itself, after its first read: it
			// exits, and a query that failed outright is not an export (F-S17-02).
			$this->stream_csv_chunked( $filters );
			return;
		}

		// The PDF is always the background job (D-4): the single-pass synchronous
		// Dompdf render of every row is gone (F-S28-01), so a user the
		// job is not available to is refused rather than given the unbounded path.
		// The job records the export itself when it first reads the rows, as its
		// owner (F7-08), so it is not logged here as well.
		if ( ! $this->pdf_job_available() ) {
			wp_die(
				esc_html__( 'The PDF export runs as a background task and is not available to your account. Use the CSV export, or ask an administrator for access to the Acknowledgements screen.', 'dantian-policy-management' ),
				'',
				array(
					'response'  => 403,
					'back_link' => true,
				)
			);
		}

		$this->start_pdf_job( $filters );
	}

	/**
	 * Whether the current user's PDF export runs as the background job: the
	 * job type is registered and the user holds the capability it runs under.
	 *
	 * @return bool
	 */
	private function pdf_job_available(): bool {
		return null !== Async_Jobs::type( Jobs\Attestation_Pdf_Job::ID )
			&& current_user_can( Jobs\Attestation_Pdf_Job::CAPABILITY );
	}

	/**
	 * Start the background PDF job for a submit without JavaScript, with the
	 * same arguments and checks as the script's REST start, and redirect to
	 * the job's status page. A job that cannot start (the per-user limit, no
	 * PDF support) stops with its own message and status.
	 *
	 * @param array<string,mixed> $filters Sanitised filter set.
	 * @return void
	 */
	private function start_pdf_job( array $filters ): void {
		unset( $filters['format'] );
		$job = Async_Jobs::start( Jobs\Attestation_Pdf_Job::ID, $filters, get_current_user_id() );
		if ( $job instanceof \WP_Error ) {
			$data = $job->get_error_data();
			wp_die(
				esc_html( $job->get_error_message() ),
				'',
				array(
					'response'  => (int) ( is_array( $data ) ? ( $data['status'] ?? 400 ) : 400 ),
					'back_link' => true,
				)
			);
		}
		wp_safe_redirect( Async_Jobs::status_url( $job->id ) );
		exit;
	}

	/**
	 * The PDF's export metadata, for every volume of the background PDF.
	 *
	 * @param array<string,mixed> $filters Sanitised filter set.
	 * @param array<string,mixed> $facts   generated_utc, row_count, export_checksum
	 *                                     and (optionally) has_reading_record of
	 *                                     the whole export.
	 * @return array<string,mixed>
	 */
	public function pdf_meta( array $filters, array $facts ): array {
		$meta = array(
			'generated_utc'   => (string) ( $facts['generated_utc'] ?? gmdate( 'c' ) ),
			'plugin_version'  => defined( 'DPMA_VERSION' ) ? DPMA_VERSION : 'unknown',
			'site_url'        => home_url(),
			'org_name'        => $this->resolve_org_name(),
			'filter_summary'  => $this->describe_filters( $filters ),
			'row_count'       => (int) ( $facts['row_count'] ?? 0 ),
			'export_checksum' => (string) ( $facts['export_checksum'] ?? '' ),
		);
		if ( array_key_exists( 'has_reading_record', $facts ) ) {
			$meta['has_reading_record'] = (bool) $facts['has_reading_record'];
		}
		return $meta;
	}

	/**
	 * One page of the background PDF job, from fetch_export_chunk() rows.
	 *
	 * The rows are decorated once under the payload decided when the job
	 * started (not the runner's current capability, so a long export is never
	 * part full and part redacted), then rendered both as CSV data lines — the
	 * bytes the export checksum is computed over, identical to the CSV
	 * stream's — and as PDF table rows.
	 *
	 * @param array<int,object> $rows        Raw rows of one chunk.
	 * @param bool              $identifying Whether the payload is the full one.
	 * @return array{csv:string,html:string,count:int,reading:bool}
	 */
	public function export_page( array $rows, bool $identifying ): array {
		$decorated = $this->decorate_rows( $rows, $identifying );

		return array(
			'csv'     => $this->build_csv_rows( $decorated ),
			'html'    => $this->render_pdf_rows( $decorated ),
			'count'   => count( $decorated ),
			'reading' => self::has_reading_record( $decorated ),
		);
	}

	/**
	 * The CSV header line every export checksum starts with.
	 *
	 * @return string
	 */
	public function csv_header(): string {
		return $this->build_csv_header_line();
	}

	/**
	 * Whether a filter set's document is one the export can legitimately filter on (or none).
	 *
	 * F11-07 — the ID arrives from the client, and describe_filters() reads that
	 * post's title into the trailer, the PDF header and the event log, so an
	 * unchecked ID would disclose the title of any post to a view-only (auditor)
	 * role. Refused rather than widened to "all documents", so a tampered request
	 * cannot quietly return a different export.
	 *
	 * F-S14-01 — the allow-list is the export's data domain: a configured
	 * document type post that has at least one acknowledgement row. It was the
	 * current ack-required set, so an auditor could not filter an export to a
	 * document retired, unpublished or past the picker's bound, though that
	 * document's evidence is exactly what the export exists to produce.
	 *
	 * @param array<string,mixed> $filters Sanitised filter set.
	 * @return bool
	 */
	public function document_filter_allowed( array $filters ): bool {
		$document_id = (int) ( $filters['document_id'] ?? 0 );
		if ( $document_id <= 0 ) {
			return true;
		}

		if ( ! in_array( $document_id, Acknowledgements::get_acknowledged_document_ids(), true ) ) {
			return false;
		}

		return get_post_type( $document_id ) === Content_Keys::document();
	}

	/**
	 * F7-08 — record an export. A bulk extract of attestation records — even
	 * redacted — leaves no trace otherwise, which is an OWASP A09 gap on a
	 * multi-user compliance product whose whole proposition is an auditable
	 * trail.
	 *
	 * The exporting user is the event's actor: Event_Log::write() records the
	 * current user in the user_id column, which the eraser and exporter read
	 * (the background job runs its steps as the user who started it).
	 *
	 * @param array<string,mixed> $filters     Sanitised filter set.
	 * @param bool                $identifying Whether the payload is the full one.
	 * @return void
	 */
	public function log_export( array $filters, bool $identifying ): void {
		\Dpma\Event_Log::security_event(
			'attestation_export',
			array(
				'format'  => $filters['format'] ?? '',
				'payload' => $identifying ? 'full' : 'redacted',
				'filters' => $this->describe_filters( $filters ),
			)
		);
	}

	/**
	 * Validate the background PDF job's arguments: the form's filters through
	 * the same sanitiser as the synchronous request, format fixed to PDF, and
	 * the document filter limited to the documents the form offers (F11-07).
	 *
	 * @param array<string,mixed> $raw Untrusted arguments (not slashed).
	 * @return array{format:string,from:string,to:string,document_id:int,role_at_ack:string,ack_source:string}|\WP_Error
	 */
	public function job_filters( array $raw ) {
		// Only scalars reach the sanitiser: absint() of an array is 1, which
		// would turn a malformed value into a real document filter.
		$filters           = $this->sanitize_filters( array_filter( $raw, 'is_scalar' ) );
		$filters['format'] = 'pdf';

		if ( ! $this->document_filter_allowed( $filters ) ) {
			return new \WP_Error(
				'dpma_attestation_document_unavailable',
				__( 'The selected document is not available for export.', 'dantian-policy-management' ),
				array( 'status' => 400 )
			);
		}
		return $filters;
	}

	/**
	 * Stream a CSV export in chunks to keep memory bounded.
	 *
	 * Walks the filtered rows one chunk at a time ({@see walk_export_chunks()}),
	 * decorates each chunk, writes CSV lines directly to output, and computes the
	 * export checksum incrementally via hash_init/hash_update/hash_final.
	 * Memory is bounded to one chunk of data rather than the full result set.
	 *
	 * PERF-S1-01 — the first chunk is read BEFORE any header is sent, so a
	 * query that fails outright ends in a 500 page, not a downloaded file. A
	 * failure on a later chunk ends the file with a failure trailer instead of
	 * a "complete" one ({@see write_csv()}).
	 *
	 * F-S17-02 — the export is logged once that first read has succeeded and
	 * before any byte is sent: the stream exits, so a line placed after it never
	 * runs, and a query that failed outright is not recorded as an export.
	 *
	 * @param array $filters Sanitised filter set.
	 */
	private function stream_csv_chunked( array $filters ): void {
		try {
			$first = $this->fetch_export_chunk( $filters, array() );
		} catch ( \RuntimeException $e ) {
			wp_die( esc_html( self::query_failed_message() ), '', array( 'response' => 500 ) );
		}

		$this->log_export( $filters, $this->emits_identifying_columns() );

		// S36-02 — after the read, so a failed one still reaches its 500 page: an
		// active buffer would hold the whole file, as flush() does not empty it, and
		// its stray bytes would prefix a checksummed CSV.
		Response_Body::discard_output_buffers();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="dpma-attestation-' . gmdate( 'Ymd-His' ) . '.csv"' );

		$this->write_csv( $filters, $first );
		exit;
	}

	/**
	 * Write the CSV body and its trailer to output, starting from an
	 * already-read first chunk.
	 *
	 * The `complete` trailer, its row count and its checksum are written only
	 * when every chunk was read. A database error on a later chunk ends the
	 * file with a failure trailer — `complete: no` and an `export_failed` line,
	 * no row count, no checksum — so a partial file can never pass for the
	 * whole record (PERF-S1-01).
	 *
	 * @param array<string,mixed> $filters Sanitised filter set.
	 * @param array<string,mixed> $first   The first chunk ({@see fetch_export_chunk()}).
	 * @return void
	 */
	private function write_csv( array $filters, array $first ): void {
		$total = 0;
		// What this stream's viewer is shown, by document ({@see decorate_rows()}).
		$titles = array();

		Response_Body::write( $this->build_csv_header_line() );

		$hash_ctx = hash_init( 'sha256' );
		hash_update( $hash_ctx, $this->build_csv_header_line() );

		$emit = function ( array $chunk_rows ) use ( $hash_ctx, &$total, &$titles ): void {
			$decorated = $this->decorate_rows( $chunk_rows, null, $titles );
			$csv_chunk = $this->build_csv_rows( $decorated );

			Response_Body::write( $csv_chunk );
			hash_update( $hash_ctx, $csv_chunk );
			flush();

			$total += count( $decorated );
		};

		try {
			$this->walk_export_chunks( $filters, $emit, $first );
		} catch ( \RuntimeException $e ) {
			Response_Body::write( $this->build_csv_failure_trailer() );
			return;
		}

		$checksum = hash_final( $hash_ctx );
		$meta     = array(
			'generated_utc'   => gmdate( 'c' ),
			'plugin_version'  => defined( 'DPMA_VERSION' ) ? DPMA_VERSION : 'unknown',
			'site_url'        => home_url(),
			'org_name'        => $this->resolve_org_name(),
			'filter_summary'  => $this->describe_filters( $filters ),
			'row_count'       => $total,
			'export_checksum' => $checksum,
		);

		Response_Body::write( $this->build_csv_trailer( $meta ) );
	}

	/**
	 * Walk the filtered acknowledgement rows in export order, one chunk at a time.
	 *
	 * PF-F22-2 — pages with a KEYSET cursor, not OFFSET. Each chunk seeks past
	 * the last row of the previous one under the export's total order
	 * (acknowledged_at DESC, id DESC — the id breaks timestamp ties, F7-03), so
	 * every chunk reads only its own rows through `acknowledged_idx
	 * (acknowledged_at, id)` instead of re-scanning and discarding every row
	 * before it. The CSV stream and the background PDF job page the same set in
	 * the same order, which the SHA-256 verification claim depends on.
	 *
	 * One chunk is read by {@see fetch_export_chunk()}, which the background PDF
	 * job also pages with, one chunk per step, so both paths share the cursor.
	 * There is no row cap: the walk runs to the end of the set, so the file is
	 * the whole record for the filter under one checksum (F-S17-01).
	 *
	 * @param array<string,mixed>      $filters Sanitised filter set.
	 * @param callable                 $emit    Receives each non-empty chunk (array<int,object>), in order.
	 * @param array<string,mixed>|null $first   The first chunk, when the caller already read it.
	 * @return void
	 * @throws \RuntimeException When a chunk's query fails (PERF-S1-01) — never read as the end of the set.
	 */
	private function walk_export_chunks( array $filters, callable $emit, ?array $first = null ): void {
		$state = array();

		do {
			$chunk = $first ?? $this->fetch_export_chunk( $filters, $state );
			$first = null;
			if ( array() !== $chunk['rows'] ) {
				$emit( $chunk['rows'] );
			}
			$state = $chunk['state'];
		} while ( ! $chunk['finished'] );
	}

	/**
	 * Read the next chunk of the export from a keyset cursor.
	 *
	 * The state is the cursor after the last row fetched; an empty state starts
	 * at the top of the export order. There is no row cap (DECISIONS 2026-06-13,
	 * rule 3 — a truncated export is data loss): the walk ends when a chunk comes
	 * back short or empty.
	 *
	 * @param array<string,mixed> $filters Sanitised filter set.
	 * @param array<string,mixed> $state   {after_at:string, after_id:int}, or [] to start.
	 * @return array{rows:array<int,object>,state:array{after_at:string,after_id:int},finished:bool}
	 */
	public function fetch_export_chunk( array $filters, array $state ): array {
		$chunk_size = 500;
		$after_at   = (string) ( $state['after_at'] ?? '' );
		$after_id   = (int) ( $state['after_id'] ?? 0 );

		$rows = $this->query_acknowledgements_page( $filters, $after_at, $after_id, $chunk_size );

		$fetched = count( $rows );
		if ( $fetched > 0 ) {
			// The cursor is the last row fetched: the next chunk starts strictly
			// after it in the export order.
			$last     = end( $rows );
			$after_at = (string) ( $last->acknowledged_at ?? '' );
			$after_id = (int) ( $last->id ?? 0 );
		}

		return array(
			'rows'     => $rows,
			'state'    => array(
				'after_at' => $after_at,
				'after_id' => $after_id,
			),
			'finished' => $fetched < $chunk_size || '' === $after_at,
		);
	}

	/**
	 * One keyset page of the filtered acknowledgement rows, in export order.
	 *
	 * The cursor test is a no-op on the first page (empty cursor), inside the
	 * same fixed literal as WHERE_CLAUSE_SQL, so the SQL text never varies. Like
	 * the date predicates it is switched off by an integer presence flag, and
	 * its comparison slots then carry OPEN_TO / PHP_INT_MAX — never '', which
	 * MySQL 8 rejects against the DATETIME column (PERF-S1-01).
	 *
	 * @param array<string,mixed> $filters  Sanitised filter set.
	 * @param string              $after_at acknowledged_at of the last row read ('' for the first page).
	 * @param int                 $after_id id of the last row read.
	 * @param int                 $limit    Rows to read.
	 * @return array<int,object>
	 * @throws \RuntimeException When the database reports an error.
	 */
	private function query_acknowledgements_page( array $filters, string $after_at, int $after_id, int $limit ): array {
		global $wpdb;

		// Raw table name — bound via the %i identifier placeholder below.
		// No esc_sql(): %i quotes the identifier itself, so pre-escaping double-quotes it.
		$table = $wpdb->prefix . 'dpma_acknowledgements';

		// Passed as explicit arguments rather than one array: WPCS's
		// PreparedSQLPlaceholders.ReplacementsWrongNumber counts a single array (or a
		// spread of one) as ONE replacement and reports a mismatch against the 16
		// placeholders.
		// The count is static now that WHERE_CLAUSE_SQL is a fixed literal, so listing
		// them is possible and removes the last reason for a suppression here.
		// Order mirrors the clause exactly: table, then each filter's sentinel test and
		// comparison value, then the cursor (presence flag, time, time, id), then the limit.
		$w          = $this->build_where_args( $filters );
		$has_cursor = '' !== $after_at ? 1 : 0;
		$cursor_at  = 1 === $has_cursor ? $after_at : self::OPEN_TO;
		$cursor_id  = 1 === $has_cursor ? $after_id : PHP_INT_MAX;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table that is not object-cacheable.
		// The query literal is inlined into prepare() rather than assigned to a
		// variable first: WPCS reports PreparedSQL.NotPrepared when prepare()'s
		// first argument is a variable, even one holding a literal. The WHERE
		// clause below is the fixed WHERE_CLAUSE_SQL literal (see its docblock)
		// plus the fixed keyset predicate — no variable of any kind reaches the
		// SQL text, including the sentinel no-op tests; every value travels
		// through prepare()'s arguments.
		$rows = (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT a.id, a.user_id, a.document_id, a.version,
				a.acknowledged_at, a.expires_at, a.ip_address, a.custom_text, a.role_at_ack,
				a.ack_source, a.content_hash_at_ack, a.dwell_seconds, a.scroll_pct,
				a.comprehension_questions, a.comprehension_answers, a.comprehension_score,
				a.delegated_by, a.delegation_reason, a.record_integrity_hash
				FROM %i a
				WHERE 1=1 AND ( %d = 0 OR a.acknowledged_at >= %s ) AND ( %d = 0 OR a.acknowledged_at <= %s ) AND ( %d = 0 OR a.document_id = %d ) AND ( %s = '' OR a.role_at_ack = %s ) AND ( %s = '' OR a.ack_source = %s )
				AND ( %d = 0 OR a.acknowledged_at < %s OR ( a.acknowledged_at = %s AND a.id < %d ) )
				ORDER BY a.acknowledged_at DESC, a.id DESC
				LIMIT %d",
				$table,
				$w[0],
				$w[1],
				$w[2],
				$w[3],
				$w[4],
				$w[5],
				$w[6],
				$w[7],
				$w[8],
				$w[9],
				$has_cursor,
				$cursor_at,
				$cursor_at,
				$cursor_id,
				$limit
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::assert_query_succeeded();

		return $rows;
	}

	/**
	 * How many rows the export of a filter set holds. Sizes the background job's
	 * progress; the rows themselves are read with the keyset pages.
	 *
	 * @param array<string,mixed> $filters Sanitised filter set.
	 * @return int
	 * @throws \RuntimeException When the database reports an error.
	 */
	public function count_export_rows( array $filters ): int {
		global $wpdb;

		$table = $wpdb->prefix . 'dpma_acknowledgements';
		$w     = $this->build_where_args( $filters );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table that is not object-cacheable.
		// Same fixed literal as the export queries (see WHERE_CLAUSE_SQL).
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i a
				WHERE 1=1 AND ( %d = 0 OR a.acknowledged_at >= %s ) AND ( %d = 0 OR a.acknowledged_at <= %s ) AND ( %d = 0 OR a.document_id = %d ) AND ( %s = '' OR a.role_at_ack = %s ) AND ( %s = '' OR a.ack_source = %s )",
				$table,
				$w[0],
				$w[1],
				$w[2],
				$w[3],
				$w[4],
				$w[5],
				$w[6],
				$w[7],
				$w[8],
				$w[9]
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		self::assert_query_succeeded();

		return max( 0, $count );
	}

	/**
	 * The trailer that ends a CSV whose export failed part-way (PERF-S1-01).
	 *
	 * States `complete: no` and why, and carries no row count and no
	 * checksum: the rows above it are a fragment, and a checksum over them
	 * would invite a reader to treat the file as the attestation record.
	 *
	 * @return string
	 */
	private function build_csv_failure_trailer(): string {
		$trailer  = "\n# --- Dantian Policy Management Attestation Export ---\n";
		$trailer .= '# generated_utc: ' . gmdate( 'c' ) . "\n";
		$trailer .= "# complete: no\n";
		$trailer .= '# export_failed: ' . self::single_line( self::query_failed_message() ) . "\n";

		return $trailer;
	}

	/**
	 * Build the plain-text trailer that follows the CSV body.
	 *
	 * Every value is collapsed to a single line first, the translated notices
	 * included: the trailer sits outside the checksum, so a newline inside the
	 * organisation name, the site URL, a document title or a translation (a
	 * `.mo` string or a `gettext` filter) could otherwise forge a `# complete:`
	 * or `# export_checksum_sha256:` line (F11-04, F-S18-02).
	 *
	 * @param array<string,mixed> $meta Export metadata.
	 * @return string Trailer text, ending in a newline.
	 */
	private function build_csv_trailer( array $meta ): string {
		$trailer  = "\n# --- Dantian Policy Management Attestation Export ---\n";
		$trailer .= '# generated_utc: ' . self::single_line( (string) $meta['generated_utc'] ) . "\n";
		$trailer .= '# plugin_version: ' . self::single_line( (string) $meta['plugin_version'] ) . "\n";
		$trailer .= '# site_url: ' . self::single_line( (string) $meta['site_url'] ) . "\n";
		$trailer .= '# org_name: ' . self::single_line( (string) $meta['org_name'] ) . "\n";
		$trailer .= '# filter: ' . self::single_line( (string) $meta['filter_summary'] ) . "\n";
		$trailer .= '# row_count: ' . (int) $meta['row_count'] . "\n";

		// F7-04 — the artefact states its own completeness. This file is handed
		// to external auditors as evidence. An export that reaches this trailer
		// holds every row of its filter, since F-S17-01 lifted the row cap; a
		// stream that fails part-way ends with the failure trailer's `no` instead.
		// The statement stays unconditional so its absence cannot be read as
		// "complete".
		//
		// Emitted BEFORE the checksum line and included in neither the hash
		// (the hash covers the body, not the trailer) nor row_count, so it
		// cannot be mistaken for data.
		$trailer .= "# complete: yes\n";

		// F7-08 — self-describing payload variant. Without this, an auditor's
		// redacted export and a manager's full one are byte-distinguishable only
		// by noticing that some columns happen to be empty, which reads as
		// missing data rather than withheld data.
		$trailer .= '# payload: ' . ( $this->emits_identifying_columns() ? 'full' : 'redacted' ) . "\n";
		if ( ! $this->emits_identifying_columns() ) {
			$trailer .= '# redaction_notice: ' . self::single_line( __( 'user_email, ip_address, comprehension_answers_json and delegation_reason are withheld, and a user_login, user_display_name or delegated_by that is an email address is masked: this export was produced under a view-only capability. The columns remain for schema stability.', 'dantian-policy-management' ) ) . "\n";
		}

		// F10-11 — the reading columns say how far they can be trusted. The
		// column names stay as they are (the header is part of the checksummed
		// body, and columns an extension appends follow the base columns).
		$trailer .= '# reading_record_notice: ' . self::single_line( self::reading_record_notice() ) . "\n";
		$trailer .= '# record_integrity_notice: ' . self::single_line( self::record_integrity_notice() ) . "\n";

		$trailer .= '# export_checksum_sha256: ' . self::single_line( (string) $meta['export_checksum'] ) . "\n";

		return $trailer;
	}

	/**
	 * What the record_integrity column's values mean (F10-05).
	 *
	 * @return string One line.
	 */
	private static function record_integrity_notice(): string {
		return __( 'record_integrity is "verified" when the row matches the keyed seal written with it; "modified" when a sealed field changed after sealing, or when the site\'s secret keys have changed since; "none" when the row was written before seals existed. The seal covers document_title.', 'dantian-policy-management' );
	}

	/**
	 * Collapse line breaks so a value stays on the one trailer line it belongs to.
	 *
	 * @param string $value Raw value.
	 * @return string Single-line value.
	 */
	private static function single_line( string $value ): string {
		return trim( (string) preg_replace( '/[\r\n\x0B\x0C]+/', ' ', $value ) );
	}

	/**
	 * What the reading-record columns (dwell_seconds, scroll_pct) attest to.
	 *
	 * Both are measured in the reader's browser. The server bounds the reading
	 * time by the form's render-time token (Readtime_Token); it cannot bound
	 * reach, so reach is client-reported and the export says so.
	 *
	 * @return string
	 */
	public static function reading_record_notice(): string {
		return __( 'Reading time (dwell_seconds) is measured in the reader\'s browser and capped by the server at the elapsed time it could confirm from its own clock; it is blank when that could not be confirmed. Acknowledgements recorded before this cap was introduced carry the browser\'s figure as reported. Reading reach (scroll_pct) is reported by the reader\'s browser and is not verified by the server.', 'dantian-policy-management' );
	}

	/**
	 * Whether any row carries a reading time or reach to explain.
	 *
	 * @param array<int,object> $rows Decorated rows.
	 * @return bool
	 */
	private static function has_reading_record( array $rows ): bool {
		foreach ( $rows as $row ) {
			if ( isset( $row->dwell_seconds ) || isset( $row->scroll_pct ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The line under the document picker when either list it holds is shorter
	 * than the set it draws from (F-S15-01, F-S30-05).
	 *
	 * "All documents" is the form's default and is not cut, so the line points at
	 * it: only singling out one of the documents past a bound is affected.
	 *
	 * @param int $listed         Documents the picker lists.
	 * @param int $total          Documents that require acknowledgement.
	 * @param int $retired_listed Documents the "no longer requiring acknowledgement" group lists.
	 * @param int $retired_total  Documents that hold acknowledgement records and no longer require it.
	 * @return string Plain text; empty when the picker lists every document.
	 */
	private static function picker_truncation_notice( int $listed, int $total, int $retired_listed = 0, int $retired_total = 0 ): string {
		$lines = array();

		if ( $listed >= Acknowledgements::ACK_PICKER_BOUND && $total > $listed ) {
			$lines[] = sprintf(
				/* translators: 1: number of documents the list shows, 2: number of documents that require acknowledgement */
				__( 'The list shows the first %1$d of %2$d documents that require acknowledgement. "All documents" exports every one of them.', 'dantian-policy-management' ),
				$listed,
				$total
			);
		}

		if ( $retired_total > $retired_listed ) {
			$lines[] = sprintf(
				/* translators: 1: number of documents the group shows, 2: number of documents in the group */
				__( 'The "No longer requiring acknowledgement" group shows the first %1$d of %2$d documents. "All documents" exports every one of them.', 'dantian-policy-management' ),
				$retired_listed,
				$retired_total
			);
		}

		return implode( ' ', $lines );
	}

	/**
	 * Documents that hold acknowledgement evidence but no longer require
	 * acknowledgement, for the export form's "no longer requiring
	 * acknowledgement" group.
	 *
	 * "No longer requiring" is read from the current obligation set, not from
	 * absence in the picker: the picker stops at ACK_PICKER_BOUND titles, so a
	 * document past that position still requires acknowledgement and is not
	 * retired.
	 *
	 * The bound is applied to documents that exist: the ids of documents deleted
	 * since they were acknowledged are dropped by the lookup first, so they do not
	 * use up the group's places or its count.
	 *
	 * @param int[] $required_ids Every document that requires acknowledgement
	 *                            (Acknowledgements::get_ack_required_document_ids(), uncapped).
	 * @return array{titles: array<int,string>, total: int} Document ID => stored title, A-Z, up to
	 *                                                      ACK_PICKER_BOUND; and how many documents the group holds in all.
	 */
	private static function retired_documents( array $required_ids ): array {
		$ids = array_values( array_diff( Acknowledgements::get_acknowledged_document_ids(), array_map( 'intval', $required_ids ) ) );
		if ( empty( $ids ) ) {
			return array(
				'titles' => array(),
				'total'  => 0,
			);
		}

		// IDs only, A-Z: the lookup is bounded by the explicit id list, and no post body is loaded.
		$existing = array_map( 'intval', get_posts( self::document_lookup_args( $ids, 'title' ) ) );

		return array(
			'titles' => self::stored_titles( array_slice( $existing, 0, Acknowledgements::ACK_PICKER_BOUND ) ),
			'total'  => count( $existing ),
		);
	}

	/**
	 * Stored titles of the documents a lookup chose, in its order.
	 *
	 * S36-01 — the export prints a title and nothing else of a document, so the
	 * lookup reads IDs and this reads the title column: no post body is loaded, and
	 * none stays in the object cache for the length of a stream. A document gone
	 * between the two reads is left out, as a lookup that had not found it would.
	 *
	 * @param array<int,int> $ids Document IDs from {@see document_lookup_args()}.
	 * @return array<int,string> Document ID => stored title (raw).
	 */
	private static function stored_titles( array $ids ): array {
		$stored = Visibility::stored_titles_for( $ids );

		$titles = array();
		foreach ( $ids as $id ) {
			if ( isset( $stored[ $id ] ) ) {
				$titles[ $id ] = $stored[ $id ];
			}
		}
		return $titles;
	}

	/**
	 * D0067 — the title each document may be shown under to the current viewer,
	 * in the order given.
	 *
	 * Holding an acknowledgement capability is not a grant to see every title: a
	 * document the viewer may not view is named with the neutral label, which
	 * carries its ID, and is kept, because the export's record of it still stands.
	 * Masked entries come last ({@see Visibility::titles_masked_last()}). The
	 * background job runs as the user who started it, so this asks about the same
	 * viewer in both paths.
	 *
	 * @param array<int,string> $stored Document ID => stored title, read just now
	 *                                  (the view rule trusts it, so never a cached one).
	 * @return array<int,string> Document ID => plain-text title or mask (escape at output).
	 */
	private static function viewer_titles( array $stored ): array {
		if ( empty( $stored ) ) {
			return array();
		}

		$titles = Visibility::instance()->titles_masked_last( array_keys( $stored ), $stored );

		return array_map( static fn( array $entry ): string => $entry['title'], $titles );
	}

	/**
	 * The get_posts() arguments that find documents by ID whatever their status.
	 *
	 * `post_status => any` skips every status registered with
	 * exclude_from_search (trash, auto-draft) and `post_type => any` every type
	 * registered the same way, so a trashed document, or a site whose document
	 * type is excluded from search, exported a blank title. The configured type
	 * and the full status list are named instead. get_posts() suppresses filters
	 * by default, and the plugin's own listing-visibility query filter is opted
	 * out: this is a system read, not a listing. It returns IDs, which
	 * {@see stored_titles()} turns into titles: no post row is loaded, so there are
	 * no terms or post meta to prime.
	 *
	 * @param array<int,int> $ids     Post IDs to read.
	 * @param string         $orderby Ascending sort, 'none' for a caller keying by ID.
	 * @return array<string,mixed>
	 */
	private static function document_lookup_args( array $ids, string $orderby = 'none' ): array {
		return array(
			'post_type'             => Content_Keys::document(),
			'post_status'           => array_keys( get_post_stati() ),
			'include'               => $ids,
			'fields'                => 'ids',
			'posts_per_page'        => count( $ids ), // PERF PHP-21: bounded by the explicit include list, never a full scan.
			'dpma_apply_visibility' => false,
			'orderby'               => $orderby,
			'order'                 => 'ASC',
		);
	}

	/**
	 * Build just the CSV header line (column names).
	 *
	 * @return string Header line with LF terminator.
	 */
	private function build_csv_header_line(): string {
		return $this->build_csv_line( $this->csv_columns() ) . "\n";
	}

	/**
	 * The canonical, ordered CSV column set: the keys of export_columns().
	 *
	 * Single source of truth for the header line and for every row's cells
	 * (csv_row_values() walks the same map), so a header and its cells cannot
	 * drift apart in this integrity-hashed format.
	 *
	 * @return array<int,string> Ordered column names.
	 */
	private function csv_columns(): array {
		return array_keys( $this->columns() );
	}

	/**
	 * The column registry for this export run (built once per request).
	 *
	 * @return array<string,callable> Column name => callable( object $row ): string.
	 */
	private function columns(): array {
		if ( null === $this->columns ) {
			$this->columns = self::export_columns();
		}
		return $this->columns;
	}

	/**
	 * The attestation export's columns: an ordered map of column name => a
	 * callable producing that column's cell from a decorated row.
	 *
	 * Free's own columns are defined here and pass through
	 * `dpma_attestation_export_columns`, so the header and every row cell are
	 * built from one map. An extension may add columns (and attach the values
	 * they read through `dpma_attestation_export_rows`); an entry whose name
	 * is not a string or whose cell is not callable is dropped.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string,callable> Column name => callable( object $row ): string.
	 */
	public static function export_columns(): array {
		$text = static function ( string $prop ): callable {
			return static function ( object $row ) use ( $prop ): string {
				return (string) ( $row->{$prop} ?? '' );
			};
		};
		$int  = static function ( string $prop ): callable {
			return static function ( object $row ) use ( $prop ): string {
				return isset( $row->{$prop} ) ? (string) (int) $row->{$prop} : '';
			};
		};

		$columns = array(
			'ack_id'                       => $text( 'id' ),
			'user_login'                   => $text( 'user_login' ),
			'user_display_name'            => $text( 'user_display_name' ),
			'user_email'                   => $text( 'user_email' ),
			'role_at_ack'                  => $text( 'role_at_ack' ),
			'document_id'                  => $text( 'document_id' ),
			'document_title'               => $text( 'document_title' ),
			'document_version'             => $text( 'version' ),
			'content_hash_at_ack'          => $text( 'content_hash_at_ack' ),
			'acknowledged_at_utc'          => $text( 'acknowledged_at_utc' ),
			'expires_at_utc'               => $text( 'expires_at_utc' ),
			'ack_source'                   => $text( 'ack_source' ),
			'delegated_by'                 => $text( 'delegated_by' ),
			'delegation_reason'            => $text( 'delegation_reason' ),
			'dwell_seconds'                => $int( 'dwell_seconds' ),
			'scroll_pct'                   => $int( 'scroll_pct' ),
			'comprehension_score'          => $int( 'comprehension_score' ),
			'comprehension_question_count' => static function ( object $row ): string {
				$questions = isset( $row->comprehension_questions ) ? (string) $row->comprehension_questions : '';
				$decoded   = '' !== $questions ? json_decode( $questions, true ) : null;
				return is_array( $decoded ) ? (string) count( $decoded ) : '';
			},
			'comprehension_questions_json' => $text( 'comprehension_questions' ),
			'comprehension_answers_json'   => $text( 'comprehension_answers' ),
			'ip_address'                   => $text( 'ip_address' ),
			// F10-05 — the row's integrity verdict (Acknowledgements::verify_integrity()).
			// Last, so every earlier column keeps its position for readers and
			// for extensions that insert relative to a named column.
			'record_integrity'             => $text( 'record_integrity' ),
		);

		/**
		 * Filters the attestation export's columns.
		 *
		 * An ordered map of column name => callable( object $row ): string. An
		 * extension may insert columns at any position; their cells read
		 * values it attached through `dpma_attestation_export_rows`.
		 *
		 * This filter is applied before any payload is chosen, so it cannot be told
		 * which one is being built: a column's cell must read a value its rows filter
		 * attached (which is passed the payload flag) and leave personal data out of
		 * it for the redacted payload.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string,callable> $columns Column name => cell callable.
		 */
		$filtered = apply_filters( 'dpma_attestation_export_columns', $columns );
		if ( ! is_array( $filtered ) ) {
			return $columns;
		}

		$out = array();
		foreach ( $filtered as $name => $cell ) {
			if ( is_string( $name ) && '' !== $name && is_callable( $cell ) ) {
				$out[ $name ] = $cell;
			}
		}
		return $out;
	}

	/**
	 * Build one row's cell values, in csv_columns() order.
	 *
	 * @param object $row Decorated row.
	 * @return array<int,string> Ordered cell values.
	 */
	private function csv_row_values( object $row ): array {
		$cells = array();
		foreach ( $this->columns() as $cell ) {
			$cells[] = (string) $cell( $row );
		}
		return $cells;
	}

	/**
	 * Build CSV data rows (no header) for a set of decorated rows.
	 *
	 * @param array $rows Decorated rows.
	 * @return string CSV data lines with LF terminators.
	 */
	private function build_csv_rows( array $rows ): string {
		$lines = array();
		foreach ( $rows as $row ) {
			$lines[] = $this->build_csv_line( $this->csv_row_values( $row ) );
		}
		return implode( "\n", $lines ) . ( $lines ? "\n" : '' );
	}

	/**
	 * Build one RFC 4180 CSV line from scalar values.
	 *
	 * @param array<int, scalar> $values Cell values.
	 * @return string
	 */
	private function build_csv_line( array $values ): string {
		$escaped = array_map( array( $this, 'escape_csv_cell' ), $values );
		return implode( ',', $escaped );
	}

	/**
	 * Escape a single CSV cell: formula-injection neutralisation first, then RFC 4180 quoting.
	 *
	 * CSV_Safe::escape_cell() prefixes trigger characters (= + - @ \t \r) with a
	 * single quote so spreadsheet apps treat the cell as plain text. RFC 4180
	 * quoting then handles commas, embedded quotes, and newlines. The two passes
	 * compose correctly: the prefix character (') is not itself a trigger.
	 *
	 * Line breaks inside a cell are normalised to LF last, here, so every path
	 * that builds a line (the PDF's body and the chunked CSV stream) hashes the
	 * same bytes. A leading CR has already been prefixed by CSV_Safe by then.
	 *
	 * @param scalar $value Raw value.
	 * @return string
	 */
	private function escape_csv_cell( $value ): string {
		// Neutralise formula-injection triggers before RFC-4180 quoting.
		$cell = CSV_Safe::escape_cell( $value );
		$cell = str_replace( array( "\r\n", "\r" ), "\n", $cell );
		$cell = str_replace( '"', '""', $cell );

		$must_quote = false !== strpos( $cell, ',' )
			|| false !== strpos( $cell, '"' )
			|| false !== strpos( $cell, "\n" )
			|| false !== strpos( $cell, "\r" );

		if ( $must_quote ) {
			return '"' . $cell . '"';
		}

		return $cell;
	}

	/**
	 * The attestation PDF's document title.
	 *
	 * @param array<string,mixed> $meta Export metadata.
	 * @return string
	 */
	public static function pdf_title( array $meta ): string {
		return sprintf(
			/* translators: 1: site/org name, 2: UTC timestamp */
			__( 'Dantian Policy Management Attestation Export — %1$s — %2$s', 'dantian-policy-management' ),
			(string) ( $meta['org_name'] ?? '' ),
			(string) ( $meta['generated_utc'] ?? '' )
		);
	}

	/**
	 * The attestation PDF's stylesheet.
	 *
	 * Handed to Dompdf's Stylesheet API through generate_pdf()'s $css argument
	 * (the same route as the document PDFs), so the PDF markup carries class
	 * names and no style attributes.
	 *
	 * @return string CSS.
	 */
	public static function pdf_stylesheet(): string {
		return '.dpma-att-title{margin:0 0 6px;}'
			. '.dpma-att-org{margin:0 0 4px;color:#555;font-size:11px;}'
			. '.dpma-att-generated{margin:0 0 12px;color:#777;font-size:10px;}'
			. '.dpma-att-note{margin:0 0 12px;color:#333;font-size:10px;}'
			. '.dpma-att-table{font-size:8.5px;border-collapse:collapse;width:100%;}'
			. '.dpma-att-head{background:#f0f0f0;font-weight:bold;}'
			. '.dpma-att-muted{color:#777;}'
			. '.dpma-att-italic{font-style:italic;}'
			. '.dpma-att-mono{font-family:monospace;}'
			. '.dpma-att-break{word-break:break-all;}'
			. '.dpma-att-checksum{margin-top:18px;font-size:8.5px;color:#444;border-top:1px solid #999;padding-top:10px;}'
			. '.dpma-att-footnote{margin-top:6px;font-size:8px;color:#666;}';
	}

	/**
	 * The attestation table's body rows for a set of decorated rows, one
	 * `<tr>` per line.
	 *
	 * Line breaks inside a row's markup are collapsed to spaces (HTML renders
	 * them identically), so the background job can store a page of rows as
	 * lines and cut a PDF volume at any row.
	 *
	 * @param array<int,object> $rows Decorated rows.
	 * @return string Escaped HTML, one row per line.
	 */
	public function render_pdf_rows( array $rows ): string {
		$out = '';
		foreach ( $rows as $row ) {
			$out .= str_replace( array( "\r\n", "\r", "\n" ), ' ', $this->render_pdf_row( $row ) ) . "\n";
		}
		return $out;
	}

	/**
	 * The attestation PDF (or one volume of it) around already-rendered rows.
	 *
	 * `$rows_html` is render_pdf_rows() output: every value in it was escaped
	 * when the row was rendered. `$meta` carries the whole export's facts —
	 * row count, checksum, `has_reading_record` — so every volume
	 * of a split export states them; `part` / `parts` number a volume when
	 * there is more than one.
	 *
	 * @param string              $rows_html Rendered table rows.
	 * @param array<string,mixed> $meta      Export metadata.
	 * @return string HTML document.
	 */
	public function pdf_volume_html( string $rows_html, array $meta ): string {
		return $this->render_pdf_open( $meta ) . $rows_html . $this->render_pdf_close( $meta );
	}

	/**
	 * The PDF's header block, notices and table head, up to the open `<tbody>`.
	 *
	 * @param array<string,mixed> $meta Export metadata.
	 * @return string
	 */
	private function render_pdf_open( array $meta ): string {
		$parts = (int) ( $meta['parts'] ?? 1 );
		ob_start();
		?>
		<h1 class="dpma-att-title"><?php echo esc_html( __( 'Compliance Attestation Export', 'dantian-policy-management' ) ); ?></h1>
		<p class="dpma-att-org">
			<strong><?php echo esc_html( $meta['org_name'] ); ?></strong>
		</p>
		<p class="dpma-att-generated">
			<?php
			printf(
				/* translators: 1: utc timestamp, 2: plugin version, 3: site url */
				esc_html__( 'Generated %1$s · Dantian Policy Management v%2$s · %3$s', 'dantian-policy-management' ),
				esc_html( $meta['generated_utc'] ),
				esc_html( $meta['plugin_version'] ),
				esc_html( $meta['site_url'] )
			);
			?>
		</p>
		<?php if ( $parts > 1 ) : ?>
			<p class="dpma-att-note">
				<strong>
					<?php
					printf(
						/* translators: 1: part number, 2: number of parts */
						esc_html__( 'Part %1$d of %2$d', 'dantian-policy-management' ),
						(int) ( $meta['part'] ?? 1 ),
						(int) $parts
					);
					?>
				</strong>
				<?php esc_html_e( 'This export is split into parts. Every part states the whole export\'s filter, row count and checksum; together the parts hold its rows in order.', 'dantian-policy-management' ); ?>
			</p>
		<?php endif; ?>
		<p class="dpma-att-note">
			<strong><?php echo esc_html( __( 'Filter:', 'dantian-policy-management' ) ); ?></strong>
			<?php echo esc_html( $meta['filter_summary'] ); ?>
			&nbsp;·&nbsp;
			<strong><?php echo esc_html( __( 'Rows:', 'dantian-policy-management' ) ); ?></strong>
			<?php echo esc_html( (string) $meta['row_count'] ); ?>
		</p>
		<?php if ( ! empty( $meta['has_reading_record'] ) ) : ?>
			<p class="dpma-att-note">
				<strong><?php echo esc_html( __( 'Reading record:', 'dantian-policy-management' ) ); ?></strong>
				<?php echo esc_html( self::reading_record_notice() ); ?>
			</p>
		<?php endif; ?>

		<table class="dpma-att-table" cellpadding="3" cellspacing="0" border="1">
			<thead>
				<tr class="dpma-att-head">
					<th><?php esc_html_e( 'User', 'dantian-policy-management' ); ?></th>
					<th><?php esc_html_e( 'Role at ack', 'dantian-policy-management' ); ?></th>
					<th><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></th>
					<th><?php esc_html_e( 'Version', 'dantian-policy-management' ); ?></th>
					<th><?php esc_html_e( 'Content hash', 'dantian-policy-management' ); ?></th>
					<th><?php esc_html_e( 'Acknowledged (UTC)', 'dantian-policy-management' ); ?></th>
					<th><?php esc_html_e( 'Reading record', 'dantian-policy-management' ); ?></th>
					<th><?php esc_html_e( 'Comprehension', 'dantian-policy-management' ); ?></th>
					<th><?php esc_html_e( 'Source', 'dantian-policy-management' ); ?></th>
				</tr>
			</thead>
			<tbody>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * One attestation table row.
	 *
	 * @param object $row Decorated row.
	 * @return string
	 */
	private function render_pdf_row( object $row ): string {
		$hash_display = '';
		if ( ! empty( $row->content_hash_at_ack ) ) {
			$hash_display = substr( (string) $row->content_hash_at_ack, 0, 12 ) . '…';
		}
		$readtime_display = '—';
		if ( isset( $row->dwell_seconds ) && null !== $row->dwell_seconds ) {
			$dwell_str = Acknowledgements::format_dwell_time( (int) $row->dwell_seconds );
			// A NULL reach was never measured (a proxy acknowledgement, or a
			// browser that sent no scroll figure); printing 0% would claim a
			// measurement nobody made.
			$readtime_display = isset( $row->scroll_pct )
				? sprintf(
					/* translators: 1: dwell time formatted, 2: reading reach percent */
					__( '%1$s · %2$d%% reach', 'dantian-policy-management' ),
					$dwell_str,
					(int) $row->scroll_pct
				)
				: sprintf(
					/* translators: %s: dwell time formatted */
					__( '%s · reach not measured', 'dantian-policy-management' ),
					$dwell_str
				);
		}
		$comprehension_display = Comprehension::format_score_display(
			$row->comprehension_score ?? null,
			$row->comprehension_questions ?? null
		);
		ob_start();
		?>
				<tr>
					<td>
						<?php echo esc_html( (string) $row->user_display_name ); ?>
						<br><span class="dpma-att-muted"><?php echo esc_html( (string) $row->user_login ); ?></span>
					</td>
					<td><?php echo esc_html( (string) $row->role_at_ack ); ?></td>
					<td><?php echo esc_html( (string) $row->document_title ); ?></td>
					<td><?php echo esc_html( (string) $row->version ); ?></td>
					<td class="dpma-att-mono"><?php echo esc_html( $hash_display ); ?></td>
					<td><?php echo esc_html( (string) $row->acknowledged_at_utc ); ?></td>
					<td><?php echo esc_html( $readtime_display ); ?></td>
					<td><?php echo esc_html( $comprehension_display ); ?></td>
					<td>
						<?php echo esc_html( (string) $row->ack_source ); ?>
						<?php if ( 'proxy' === (string) ( $row->ack_source ?? '' ) && ( '' !== (string) ( $row->delegated_by ?? '' ) || '' !== (string) ( $row->delegation_reason ?? '' ) ) ) : ?>
							<br><span class="dpma-att-muted">
								<?php
								printf(
									/* translators: %s: name of the admin who recorded the proxy acknowledgement */
									esc_html__( 'by %s', 'dantian-policy-management' ),
									esc_html( (string) ( $row->delegated_by ?? '' ) )
								);
								?>
							</span>
							<?php if ( '' !== (string) ( $row->delegation_reason ?? '' ) ) : ?>
								<br><span class="dpma-att-muted dpma-att-italic"><?php echo esc_html( (string) $row->delegation_reason ); ?></span>
							<?php endif; ?>
						<?php endif; ?>
					</td>
				</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The PDF's closing block: the end of the table, the checksum and the
	 * verification footnote.
	 *
	 * @param array<string,mixed> $meta Export metadata.
	 * @return string
	 */
	private function render_pdf_close( array $meta ): string {
		ob_start();
		?>
			</tbody>
		</table>

		<p class="dpma-att-checksum">
			<strong><?php esc_html_e( 'Export checksum (SHA-256 of canonical CSV body):', 'dantian-policy-management' ); ?></strong><br>
			<span class="dpma-att-mono dpma-att-break"><?php echo esc_html( (string) $meta['export_checksum'] ); ?></span>
		</p>
		<p class="dpma-att-footnote">
			<?php
			esc_html_e( 'This export was generated by Dantian Policy Management. To confirm this PDF and a CSV came from the same records, regenerate the CSV with the same filter and compute the SHA-256 of its body (everything above the # comment lines) — the value must match the checksum above. The checksum is not keyed, so it shows the two files agree, not that either was left unedited. The content_hash_at_ack column on each row is the version-time SHA-256 captured when that user acknowledged; an empty value means the acknowledgement was recorded before content hashing existed.', 'dantian-policy-management' );
			?>
		</p>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Validate the export filters. Both callers pass unslashed values: the
	 * form handler reads each named field through wp_unslash() and its type
	 * sanitiser, and the job's arguments arrive unslashed from REST. The type
	 * sanitisers here are idempotent; the allow-lists and the date check are
	 * the validation this method owns.
	 *
	 * @param array $input Unslashed filter input, keyed by filter name.
	 * @return array{format:string,from:string,to:string,document_id:int,role_at_ack:string,ack_source:string}
	 */
	private function sanitize_filters( array $input ): array {
		$format = isset( $input['format'] ) ? sanitize_key( (string) $input['format'] ) : 'csv';
		if ( ! in_array( $format, array( 'csv', 'pdf' ), true ) ) {
			$format = 'csv';
		}

		$from        = isset( $input['from'] ) ? sanitize_text_field( (string) $input['from'] ) : '';
		$to          = isset( $input['to'] ) ? sanitize_text_field( (string) $input['to'] ) : '';
		$document_id = isset( $input['document_id'] ) ? absint( $input['document_id'] ) : 0;
		$role_at_ack = isset( $input['role_at_ack'] ) ? sanitize_key( (string) $input['role_at_ack'] ) : '';
		$ack_source  = isset( $input['ack_source'] ) ? sanitize_key( (string) $input['ack_source'] ) : '';

		// Validate date strings — silently drop anything that is not a real
		// site-local YYYY-MM-DD day (2026-02-30 included: a shape check let it
		// roll over to 2 March).
		if ( '' !== $from && null === Clock::parse_local_day( $from ) ) {
			$from = '';
		}
		if ( '' !== $to && null === Clock::parse_local_day( $to ) ) {
			$to = '';
		}

		// Validate ack_source against allowlist.
		if ( ! in_array( $ack_source, array( '', 'ui', 'proxy', 'attestation' ), true ) ) {
			$ack_source = '';
		}

		return compact( 'format', 'from', 'to', 'document_id', 'role_at_ack', 'ack_source' );
	}

	/**
	 * Build the bound values for the fixed WHERE_CLAUSE_SQL literal.
	 *
	 * The clause text never varies (see {@see WHERE_CLAUSE_SQL}); only the ten
	 * bound values do. Each predicate binds two values, in clause order — its
	 * sentinel test, then the comparison value. An empty document, role or
	 * source filter binds the SAME empty/zero sentinel to both slots so the
	 * predicate short-circuits as a no-op.
	 *
	 * The two date predicates bind an integer presence flag instead (PERF-S1-01):
	 * 0 with the column's own extreme (OPEN_FROM / OPEN_TO) when the date is
	 * blank, 1 with the UTC bound when it is set. Their comparison slot never
	 * carries '': MySQL 8 rejects a DATETIME compared with '' (ERROR 1525) even
	 * inside an `'' = '' OR …` no-op, which emptied every export with a blank
	 * date. The flag follows the converted bound, so a set date that ever
	 * converted to '' would read as absent rather than reach the column.
	 *
	 * `from`/`to` are site-local dates typed by an admin into a date picker
	 * ("up to 30 June" means the site's 30 June), but acknowledged_at is bound
	 * on the UTC clock (A-M2) — so each non-empty bound is converted with
	 * Clock::local_day_bounds_utc() (core get_gmt_from_date(), per bound)
	 * before binding. Without this an export silently gains or drops a
	 * boundary day on any site whose timezone_string is not UTC.
	 *
	 * @param array<string,mixed> $filters Sanitised filter set.
	 * @return array<int,mixed> Ten values in clause order.
	 */
	protected function build_where_args( array $filters ): array {
		list( $from, $to ) = Clock::local_day_bounds_utc( (string) $filters['from'], (string) $filters['to'] );

		$has_from = '' !== $from ? 1 : 0;
		$has_to   = '' !== $to ? 1 : 0;

		$document_id = (int) $filters['document_id'];
		$role_at_ack = (string) $filters['role_at_ack'];
		$ack_source  = (string) $filters['ack_source'];

		return array(
			$has_from,
			1 === $has_from ? $from : self::OPEN_FROM,
			$has_to,
			1 === $has_to ? $to : self::OPEN_TO,
			$document_id,
			$document_id,
			$role_at_ack,
			$role_at_ack,
			$ack_source,
			$ack_source,
		);
	}

	/**
	 * Throw when the export query just run failed (PERF-S1-01).
	 *
	 * `$wpdb->get_results()` returns null on a database error and `(array) null`
	 * is `[]`, so a failed page used to read as "no more rows": the walk
	 * reported the export finished and the CSV wrote a `complete: yes` trailer
	 * and a checksum over whatever had been emitted — an empty compliance
	 * record presented as the whole one. wpdb resets `last_error` at the start
	 * of every query, so it describes this statement only.
	 *
	 * @return void
	 * @throws \RuntimeException When the database reports an error.
	 */
	private static function assert_query_succeeded(): void {
		global $wpdb;

		if ( '' !== (string) $wpdb->last_error ) {
			throw new \RuntimeException( 'dpma_attestation_query_failed' );
		}
	}

	/**
	 * What the user is told when the export could not read its rows.
	 *
	 * @return string
	 */
	private static function query_failed_message(): string {
		return __( 'The export stopped because the database returned an error while reading the acknowledgement records. No complete export was produced; please try again, and contact your site administrator if it keeps happening.', 'dantian-policy-management' );
	}

	/**
	 * F7-08 — whether this export may carry directly-identifying columns.
	 *
	 * The export is reachable by `dpma_view_acknowledgements`, which the
	 * `dpma_auditor` role (an external reviewer) holds, yet it used to hand that
	 * role every subject's email and IP in one click: the read/write split was
	 * drawn on the OPERATION ("export is a read") and never revisited when the
	 * column set grew to include `user_email`, `ip_address` and the raw
	 * comprehension answers. So the PAYLOAD is proportional to the capability.
	 * `user_login`, `user_display_name`, the version, the content hash and the
	 * UTC timestamps all survive redaction; they are what the artefact is for.
	 *
	 * The rule itself is the plugin's one subject-identity predicate,
	 * {@see Acknowledgements::current_user_sees_subject_identity()} (F-S2-01), which
	 * the Acknowledgements screens ask too.
	 *
	 * @return bool
	 */
	private function emits_identifying_columns(): bool {
		return Acknowledgements::current_user_sees_subject_identity();
	}

	/**
	 * Blank the identifying fields when the capability does not warrant them.
	 *
	 * The column SHAPE is deliberately unchanged — the values are emptied, not
	 * the headers removed. A consumer parsing the artefact by column index or
	 * name keeps working, and the trailer states which variant was produced, so
	 * an empty cell is documented rather than ambiguous.
	 *
	 * PV-F-S22-02 — the delegation reason goes too: it is free text an
	 * administrator wrote about the person they acknowledged for (often why the
	 * person could not do it themselves). Who acted (`delegated_by`) stays; that
	 * is part of the evidence, though an email-shaped name there is masked (see
	 * below).
	 *
	 * PV-F-S26-02 — the redaction is keyed on what the data is, not only on the
	 * column: on an email-login site `user_login` (and the default display name)
	 * is the person's email address, so an email-shaped value there is masked
	 * (first letter and domain). The delegating admin's display name in
	 * `delegated_by` is masked the same way (F-S30-02), as the "Delegated by"
	 * badge on screen is. Masking is idempotent, so the second pass after the
	 * `dpma_attestation_export_rows` filter changes nothing.
	 * An ordinary username or display name is kept: it is evidence of who
	 * acknowledged or acted.
	 *
	 * @param object $row Decorated row (mutated).
	 */
	private function redact_identifying_fields( object $row ): void {
		foreach ( array( 'user_login', 'user_display_name' ) as $name_field ) {
			if ( isset( $row->$name_field ) ) {
				$row->$name_field = Acknowledgements::mask_email_shaped( (string) $row->$name_field, (string) ( $row->user_email ?? '' ) );
			}
		}

		// The delegate is not the row's subject, so the subject's email does not apply.
		if ( isset( $row->delegated_by ) ) {
			$row->delegated_by = Acknowledgements::mask_email_shaped( (string) $row->delegated_by );
		}

		$row->user_email             = '';
		$row->ip_address             = '';
		$row->comprehension_answers  = '';
		$row->delegation_reason      = '';
	}

	/**
	 * Decorate raw rows with user/document fields needed in the export.
	 *
	 * @param array     $rows        Raw rows from query_acknowledgements_page().
	 * @param bool|null $identifying Payload decided by the caller (the background
	 *                               job decides it once, at start); null to use
	 *                               the current user's capability.
	 * @param array     $titles      S36-01 — what this viewer is shown, by document,
	 *                               carried between the chunks of one stream so a
	 *                               later chunk reads only documents it has not
	 *                               seen. It holds the decided answer, mask included,
	 *                               and belongs to that stream: this class is a
	 *                               singleton, so a memo on the instance would reach
	 *                               the next viewer of the request, and a stored
	 *                               title kept to decide again would print for a
	 *                               document gone since, which is no longer gated.
	 *                               D0093 — it answers only for a row with no title
	 *                               of its own; a row's stored title is decided by
	 *                               {@see Visibility::record_titles()}, which fails
	 *                               closed on a gone document.
	 * @return array<int,object> Decorated rows.
	 */
	private function decorate_rows( array $rows, ?bool $identifying = null, array &$titles = array() ): array {
		// Resolved once per call, not per row: capability checks hit the user's
		// cap map and this runs inside a 500-row chunk loop.
		$emit_identifying = $identifying ?? $this->emits_identifying_columns();

		// Pre-fetch users and documents to avoid N+1 lookups.
		$user_ids = array();
		$doc_ids  = array();

		// D0093 — the title each row stores, raw: read here because the page's SELECT
		// may not name the column. Only a row without one needs the live lookup below.
		$stored_titles = Acknowledgements::stored_titles_by_ack( array_map( static fn( object $row ): int => (int) ( $row->id ?? 0 ), $rows ) );

		foreach ( $rows as $row ) {
			$user_ids[] = (int) ( $row->user_id ?? 0 );
			if ( null === ( $stored_titles[ (int) ( $row->id ?? 0 ) ] ?? null ) ) {
				$doc_ids[] = (int) ( $row->document_id ?? 0 );
			}

			// PF-F22-5: a proxy row's delegating admin (the `delegated_by` column)
			// joins the one user lookup below, so no row resolves it on its own.
			if ( 'proxy' === (string) ( $row->ack_source ?? '' ) ) {
				$user_ids[] = (int) ( $row->delegated_by ?? 0 );
			}
		}
		$user_ids = array_unique( $user_ids );
		$doc_ids  = array_unique( $doc_ids );

		$user_ids = array_values( array_filter( $user_ids ) );
		$doc_ids  = array_values( array_filter( $doc_ids ) );

		// D0067 — the title the exporter may see, for the documents this stream has
		// not met yet. Their titles are all the export prints, so no post row is
		// read. A document not found stays out of $titles, and it is looked up again
		// if another chunk names it.
		$unseen = array_values( array_diff( $doc_ids, array_keys( $titles ) ) );
		if ( ! empty( $unseen ) ) {
			// F-S14-02: the configured type and every status (trash included), not
			// "any", which skips excluded types and statuses and left blank titles.
			$titles += self::viewer_titles( self::stored_titles( get_posts( self::document_lookup_args( $unseen ) ) ) );
		}

		// D0093 — a stored title, and a document found nowhere, are decided per row.
		$records = array();
		foreach ( $rows as $key => $row ) {
			$doc_id = (int) ( $row->document_id ?? 0 );
			$stored = $stored_titles[ (int) ( $row->id ?? 0 ) ] ?? null;
			if ( null !== $stored || ! isset( $titles[ $doc_id ] ) ) {
				$records[ $key ] = array(
					'document_id' => $doc_id,
					'title'       => $stored,
				);
			}
		}
		$row_titles = array() === $records ? array() : Visibility::instance()->record_titles( $records );
		foreach ( $row_titles as $key => $entry ) {
			// F-S14-02: a post the lookup refused is not a document, and it has no
			// title here. It keeps its blank; only a gone one reads as deleted.
			if ( ! $entry['deleted'] && ! isset( $records[ $key ]['title'] ) ) {
				unset( $row_titles[ $key ] );
			}
		}

		// Resolve acknowledging users and delegating admins in a single query.
		$lookup_ids = $user_ids;

		// Only the four columns the export prints. A default (fields=all) query
		// hydrates every wp_users column and cache_users() then primes ALL of each
		// user's usermeta — a second query and a capabilities blob per user — for
		// output that reads these four.
		//
		// blog_id 0: WP_User_Query defaults to the current site, so on multisite
		// an acknowledger since removed from this subsite would drop out and lose
		// their name on a record that still names them. The lookup is by explicit
		// id, never a roster, so it reads wp_users alone (no capabilities join).
		$users = array();
		if ( ! empty( $lookup_ids ) ) {
			foreach ( get_users(
				array(
					'include'     => $lookup_ids,
					'fields'      => array( 'ID', 'user_login', 'display_name', 'user_email' ),
					'number'      => count( $lookup_ids ),
					'count_total' => false,
					'blog_id'     => 0,
				)
			) as $user ) {
				$users[ (int) $user->ID ] = $user;
			}
		}

		$out = array();
		foreach ( $rows as $key => $row ) {
			$user_id           = (int) ( $row->user_id ?? 0 );
			$doc_id            = (int) ( $row->document_id ?? 0 );
			$user              = $users[ $user_id ] ?? null;

			$row->user_login         = $user ? $user->user_login : '';
			$row->user_display_name  = $user ? $user->display_name : '';
			$row->user_email         = $user ? $user->user_email : '';
			// F7-06 / F11-05 — both timestamps are UTC and go straight to ISO 8601
			// (D0071). One definition, shared with any other export of these rows.
			$timestamps               = Acknowledgements::export_timestamps( $row );
			$row->acknowledged_at_utc = $timestamps['acknowledged_at_utc'];
			$row->expires_at_utc      = $timestamps['expires_at_utc'];

			// F10-05 — verified against the row AS STORED, before the delegation
			// fields below are replaced with display text. The seal itself is
			// not exported: the verdict is what an auditor can act on.
			//
			// PV-F-S26-03 — custom_text is selected only because the seal
			// covers it (Acknowledgements::SEALED_COLUMNS); no export column
			// reads it. Dropped here, with the seal, so the statement text never
			// reaches the `dpma_attestation_export_rows` filter or a column callback.
			//
			// D0093 — so is document_title: the seal is checked against the raw stored
			// value, and only then is the field replaced with what this viewer may
			// read. The other way round, every `v4:` row would read as modified, and a
			// masked document's stored title must not outlive this line.
			$row->document_title   = $stored_titles[ (int) ( $row->id ?? 0 ) ] ?? null;
			$row->record_integrity = Acknowledgements::verify_integrity( $row );
			unset( $row->record_integrity_hash, $row->custom_text );
			$row->document_title = $row_titles[ $key ]['title'] ?? $titles[ $doc_id ] ?? '';

			// Attribute proxy acknowledgements to the delegating admin + reason.
			// §4.1: a row carries delegated_by (user ID int) and delegation_reason
			// as DB columns; resolve the ID to a display name below.
			// Capture raw DB values before overwriting with resolved strings.
			$db_delegated_by_id     = (int) ( $row->delegated_by ?? 0 );
			$db_delegation_reason   = (string) ( $row->delegation_reason ?? '' );
			$row->delegated_by      = '';
			$row->delegation_reason = '';
			if ( 'proxy' === (string) ( $row->ack_source ?? '' ) && $db_delegated_by_id > 0 ) {
				// Resolve the admin ID to a display name from the batch above; an ID
				// absent from it is a deleted user.
				$admin                  = $users[ $db_delegated_by_id ] ?? null;
				$row->delegated_by      = $admin ? $admin->display_name : '#' . $db_delegated_by_id;
				$row->delegation_reason = $db_delegation_reason;
			}

			// F7-08 — redact here, at the single point both the CSV and PDF
			// paths funnel through, so neither can grow a way around it.
			if ( ! $emit_identifying ) {
				$this->redact_identifying_fields( $row );
			}

			$out[] = $row;
		}

		/**
		 * Filters a batch of decorated attestation export rows.
		 *
		 * Applied once per batch (the CSV stream decorates in chunks), so an
		 * extension can attach the values its export columns read with one
		 * lookup per batch. Rows must be returned in the same order.
		 *
		 * The redaction above has already run, and Free's identifying fields are
		 * blanked again after this filter whatever it does when the payload is
		 * not identifying.
		 *
		 * @since 1.0.0
		 *
		 * @param object[] $out Decorated rows. `document_title` is what the
		 *                      exporter may see: the neutral label for a
		 *                      document they may not view (D0067).
		 */
		$filtered = apply_filters( 'dpma_attestation_export_rows', $out );
		$filtered = is_array( $filtered ) ? array_values( $filtered ) : $out;

		// PV-F-S22-03: a filter runs after the redaction, so redact again; Free's
		// own fields stay blank in the redacted payload whatever a filter wrote.
		if ( ! $emit_identifying ) {
			foreach ( $filtered as $row ) {
				if ( is_object( $row ) ) {
					$this->redact_identifying_fields( $row );
				}
			}
		}

		return $filtered;
	}

	/**
	 * Resolve the organisation name for the export header.
	 *
	 * Reads the organisation legal name entered in Settings > PDF
	 * (`dpma_pdf_org_legal_name`), falling back to the WordPress site name.
	 *
	 * @return string
	 */
	private function resolve_org_name(): string {
		$name = sanitize_text_field( (string) get_option( 'dpma_pdf_org_legal_name', '' ) );
		if ( '' !== trim( $name ) ) {
			return $name;
		}
		return (string) get_bloginfo( 'name' );
	}

	/**
	 * Build a human-readable filter description for the export header.
	 *
	 * @param array $filters Sanitised filter set.
	 * @return string
	 */
	private function describe_filters( array $filters ): string {
		$parts = array();

		if ( '' !== $filters['from'] || '' !== $filters['to'] ) {
			$from    = '' !== $filters['from'] ? $filters['from'] : '∅';
			$to      = '' !== $filters['to'] ? $filters['to'] : '∅';
			$parts[] = sprintf( '%s → %s', $from, $to );
		}

		if ( $filters['document_id'] > 0 ) {
			$post = get_post( $filters['document_id'] );
			if ( $post ) {
				/* translators: %s: document title */
				$parts[] = sprintf( __( 'Document: %s', 'dantian-policy-management' ), Visibility::instance()->title_for_viewer( (int) $filters['document_id'] ) );
			} else {
				/* translators: %d: ID of a document that no longer exists */
				$parts[] = sprintf( __( 'Document ID: %d', 'dantian-policy-management' ), $filters['document_id'] );
			}
		}

		if ( '' !== $filters['role_at_ack'] ) {
			$names = wp_roles()->get_names();
			if ( isset( $names[ $filters['role_at_ack'] ] ) ) {
				/* translators: %s: role display name */
				$parts[] = sprintf( __( 'Role: %s', 'dantian-policy-management' ), translate_user_role( $names[ $filters['role_at_ack'] ] ) );
			} else {
				/* translators: %s: slug of a role that is no longer defined */
				$parts[] = sprintf( __( 'Role slug: %s', 'dantian-policy-management' ), $filters['role_at_ack'] );
			}
		}

		if ( '' !== $filters['ack_source'] ) {
			/* translators: %s: ack source slug (ui|proxy|attestation) */
			$parts[] = sprintf( __( 'Source: %s', 'dantian-policy-management' ), $filters['ack_source'] );
		}

		if ( empty( $parts ) ) {
			return __( 'All acknowledgements', 'dantian-policy-management' );
		}

		/* translators: separator placed between the parts of the export's filter description, e.g. "Role: Editor · Source: ui" */
		return implode( _x( ' · ', 'filter description separator', 'dantian-policy-management' ), $parts );
	}
}
