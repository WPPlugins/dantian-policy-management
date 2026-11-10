<?php
/**
 * Shortcodes — Pending approvals and compliance progress
 *
 * Extracted from class-shortcodes.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

trait Shortcodes_Approvals_Trait {

	/**
	 * Most pending documents [dpma_pending_approvals] looks through (F-S48-02).
	 *
	 * The same ceiling as the admin queue's scan, Admin\Pending_Approvals::VIEWER_SCAN_LIMIT;
	 * kept here rather than read from that class, whose file is loaded for admin
	 * requests only (a unit test pins the two equal).
	 *
	 * @var int
	 */
	private const PENDING_SCAN_LIMIT = 500;

	/**
	 * Redirect_Notice screen that carries a no-JS decision's outcome code back to the page.
	 */
	private const DECISION_NOTICE_SCREEN = 'frontend_decision';

	/**
	 * Render the [dpma_pending_approvals] shortcode.
	 *
	 * Shows a table of the pending versions the current user may decide, owns or is
	 * named on; an administrator sees them all.
	 *
	 * @param array $atts Shortcode attributes (none are read; the shared dispatcher in Shortcodes passes them to every renderer).
	 * @return string
	 */
	public function render_pending_approvals( array $atts = array() ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- the uniform render_*( $atts ) signature the Shortcodes dispatcher calls; this shortcode takes no attributes.
		// The base sheet first, before any branch can return markup: the gates and
		// "no results" notices use its classes too, and outside post_content this
		// is the only enqueue (OOS-F1-A). No entry module: nothing here drives it.
		wp_enqueue_style( 'dpma-frontend' );

		if ( ! is_user_logged_in() ) {
			return $this->render_login_gate( __( 'Please log in to view pending approvals.', 'dantian-policy-management' ) );
		}

		// F26-04: `show_all` is no longer read. Administrators have always been
		// listed every pending version (the attribute only repeated that), so it
		// has no effect either way; an old page that still passes it renders as
		// before.
		$user_id  = get_current_user_id();
		$is_admin = current_user_can( 'manage_options' );

		$document_cpt = Content_Keys::document();
		$meta_fields  = Meta_Fields::instance();

		// S68-02 — a row is shown to an administrator, to a holder of an approver
		// role and to an assigned owner, and to no one else: deciding and being named
		// both need eligibility, which is those three arms (Approver_Rule::is_eligible()),
		// and resolve_document_owner() can only return a value of the owner map. A
		// viewer with none of them can never be shown a row, so the scan is not run for
		// them; they fall through to the empty state (and a decision notice) with
		// nothing scanned or cut.
		$scanned   = array();
		$truncated = false;
		if ( $is_admin || $meta_fields->current_user_holds_approver_role() || $meta_fields->current_user_is_assigned_owner() ) {
			// Query all documents that have a pending version.
			$query = new \WP_Query(
				Query_Args::with_pending_version(
					array(
						'post_type'      => $document_cpt,
						'post_status'    => 'any',
						// F-05 / F-S48-02: bounded to avoid an unbounded full scan, one row past the
						// ceiling so a scan that was cut can be told from one that was not (the list is
						// then said to be cut, see cap_pending_scan()).
						'posts_per_page' => self::PENDING_SCAN_LIMIT + 1,
						// D0078: no listing gate. Those answer the view rule, which refuses a
						// person named on a document, so the read rule is asked of each row below.
						'dpma_apply_visibility'     => false,
						Visibility::ROW_CHECKED_SCAN => true,
						'no_found_rows'         => true, // PERF-F5-R: found_posts/max_num_pages never read here.
						'update_post_term_cache' => false, // PF-F37-8: no row reads a term.
					)
				)
			);

			list( $scanned, $truncated ) = $this->cap_pending_scan( $query->posts );
		}

		$visibility = Visibility::instance();

		$rows = array();
		foreach ( $scanned as $document ) {
			$pending = get_post_meta( $document->ID, '_dpma_pending_version', true );
			if ( empty( $pending ) ) {
				continue;
			}

			// An administrator is shown every pending version; anyone else, the
			// documents they may read (the one rule, Visibility::user_can_read_document())
			// and may decide (Meta_Fields::user_can_decide_pending()), own, or are named
			// on (D0078). Someone who may not decide is told so.
			$can_act  = $meta_fields->user_can_decide_pending( (int) $document->ID );
			$is_owner = $meta_fields->resolve_document_owner( $document->ID ) === $user_id;
			$is_named = current_user_can( Approver_Rule::CAP_READ_NAMED, (int) $document->ID );
			if ( ! $is_admin
				&& ! ( ( $can_act || $is_owner || $is_named ) && $visibility->user_can_read_document( (int) $document->ID, $user_id ) ) ) {
				continue;
			}

			$rows[] = array(
				'document' => $document,
				'pending'  => $pending,
				// F26-04 / D-03: the one rule every path applies (the AJAX and
				// no-JS guards included), so a button is only drawn when its
				// action can succeed.
				'can_act'  => $can_act,
				'is_owner' => $is_owner,
				'is_named' => $is_named,
				// Whether Approve is drawn; only asked for a row with buttons.
				'can_approve' => $can_act && $meta_fields->user_can_approve_pending( (int) $document->ID ),
				// F-S32-01 — the row's decision is bound to the change it shows.
				'fingerprint' => $meta_fields->pending_fingerprint( (int) $document->ID ),
			);
		}

		// PF-F37-8 — second pass: the rows are final, so load every submitter in one
		// query and then name them, instead of one get_userdata() per row.
		$author_ids = array_values(
			array_unique(
				array_filter(
					array_map(
						static fn( $row ) => absint( $row['pending']['author'] ?? 0 ),
						$rows
					)
				)
			)
		);
		if ( ! empty( $author_ids ) ) {
			cache_users( $author_ids );
		}
		foreach ( $rows as $index => $row ) {
			$author                       = get_userdata( absint( $row['pending']['author'] ?? 0 ) );
			$rows[ $index ]['author_name'] = $author ? $author->display_name : __( 'Unknown', 'dantian-policy-management' );
		}

		// F-S8-05: the outcome of a no-JS decision, carried back by the redirect.
		$decision_notice = $this->render_frontend_decision_notice();
		// F-S48-02: the scan was cut at its ceiling, so the list may not be everything.
		$scan_notice = $truncated ? $this->render_pending_scan_notice() : '';

		if ( empty( $rows ) ) {
			$empty = '<p class="dpma-no-results">' . esc_html__( 'No pending version approvals.', 'dantian-policy-management' ) . '</p>';
			if ( '' === $decision_notice && '' === $scan_notice ) {
				return $empty;
			}

			// The last pending version was just decided: keep the outcome on screen.
			wp_enqueue_style( 'dpma-frontend-reports' );

			return '<div class="dpma-pending-approvals"><div class="dpma-notice-slot">' . wp_kses_post( $decision_notice ) . '</div>' . wp_kses_post( $scan_notice ) . $empty . '</div>';
		}

		// One nonce for every row's no-JS form; the same action the AJAX path checks.
		$approval_nonce = wp_create_nonce( 'dpma_frontend_approval' );

		// F-S34-01 — the emailed link exists only when approval emails are on.
		$approval_email_on = (bool) get_option( 'dpma_approval_notify_email', true );

		// F-S8-05c: the row whose no-JS Approve/Reject is awaiting confirmation, if
		// any. Display state only (the confirm form still posts the nonce), and the
		// Cancel link is this same page without it.
		$confirm_action = Request::public_key( 'dpma_confirm', array( 'approve', 'reject' ) );
		$confirm_doc_id = '' !== $confirm_action ? Request::public_id( 'dpma_version' ) : 0;
		// F-S32-01 — the fingerprint the row's first click carried, so the confirm
		// step decides the change the reviewer was shown, not a later one.
		$confirm_fingerprint = '' !== $confirm_action ? Request::public_key( 'dpma_fingerprint' ) : '';
		$confirm_cancel      = remove_query_arg( array( 'dpma_confirm', 'dpma_version', 'dpma_fingerprint' ) );

		// The notice slot holds its height (no layout shift) only when a decision
		// can be made here, i.e. when some row is actionable and a notice can appear.
		$slot_class = array_filter( array_column( $rows, 'can_act' ) ) ? 'dpma-notice-slot dpma-notice-slot--reserved' : 'dpma-notice-slot';

		// Enqueue frontend styles.
		wp_enqueue_style( 'dpma-frontend-reports' );

		// Enqueue the version-approval JS. Pre-registered with its dependency
		// graph in Plugin::register_frontend_script_modules(); enqueue by id.
		Plugin::enqueue_module( 'dpma-version-approval' );
		// F-S34-03 — the config island prints from the footer, once per page, from a
		// named method: add_action() deduplicates a repeated registration, so it
		// does not matter which render of the shortcode the page ends up showing,
		// and nothing is echoed into a REST `content.rendered` body.
		add_action( 'wp_print_footer_scripts', array( $this, 'print_version_approval_config_island' ), 5 );

		ob_start();
		?>
		<div class="dpma-pending-approvals">
			<?php // Not a live region: the module announces each outcome once (F-S8-04). ?>
			<div class="<?php echo esc_attr( $slot_class ); ?>"><?php echo wp_kses_post( $decision_notice ); ?></div>
			<?php echo wp_kses_post( $scan_notice ); ?>
			<div class="dpma-pending-approvals-table-wrap" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Pending approvals', 'dantian-policy-management' ); ?>">
			<table class="dpma-ack-table dpma-pending-approvals-table" role="table">
				<caption class="screen-reader-text"><?php esc_html_e( 'Pending Approvals', 'dantian-policy-management' ); ?></caption>
				<thead role="rowgroup">
					<tr role="row">
						<th scope="col" role="columnheader"><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Version', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Change', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Submitted By', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Date', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Actions', 'dantian-policy-management' ); ?></th>
					</tr>
				</thead>
				<tbody role="rowgroup">
					<?php
					foreach ( $rows as $row ) :
						$pending      = $row['pending'];
						$doc_id       = $row['document']->ID;
						// A stored Y-m-d is a day on the site's calendar: render it through
						// the same rule as the admin Pending Approvals table (never shifted
						// west of UTC), in the site's configured date format.
						$pending_date = Clock::format_stored_day_or_datetime(
							(string) ( $pending['date'] ?? '' ),
							(string) get_option( 'date_format' )
						);
						?>
						<tr role="row" id="dpma-pending-row-<?php echo absint( $doc_id ); ?>">
							<td role="cell" data-label="<?php echo esc_attr__( 'Document', 'dantian-policy-management' ); ?>">
								<a href="<?php echo esc_url( get_permalink( $doc_id ) ); ?>">
									<?php echo esc_html( $row['document']->post_title ); ?>
								</a>
							</td>
							<td role="cell" data-label="<?php echo esc_attr__( 'Version', 'dantian-policy-management' ); ?>"><?php echo esc_html( $pending['version'] ?? '' ); ?></td>
							<td role="cell" data-label="<?php echo esc_attr__( 'Change', 'dantian-policy-management' ); ?>">
								<strong><?php echo esc_html( $this->pending_change_type_label( (string) ( $pending['type'] ?? '' ) ) ); ?></strong>
								<?php if ( ! empty( $pending['description'] ) ) : ?>
									<br><small><?php echo esc_html( $pending['description'] ); ?></small>
								<?php endif; ?>
								<?php
								// LEAD-8 — when approval makes a go-live candidate live is part of what is approved.
								$go_live = Meta_Fields::pending_go_live_label( is_array( $pending ) ? $pending : array() );
								?>
								<?php if ( '' !== $go_live ) : ?>
									<br><small class="dpma-pending-go-live"><?php echo esc_html( $go_live ); ?></small>
								<?php endif; ?>
							</td>
							<td role="cell" data-label="<?php echo esc_attr__( 'Submitted By', 'dantian-policy-management' ); ?>"><?php echo esc_html( $row['author_name'] ); ?></td>
							<td role="cell" data-label="<?php echo esc_attr__( 'Date', 'dantian-policy-management' ); ?>"><?php echo esc_html( $pending_date ); ?></td>
							<td role="cell" class="dpma-pending-actions" data-label="<?php echo esc_attr__( 'Actions', 'dantian-policy-management' ); ?>">
								<?php // The cell stays a table cell; the button row lives in this wrapper. ?>
								<div class="dpma-pending-actions__row">
								<?php // B:S82-03: preview mode admits an editor, a decider or a named reader; any other row would open the live page. ?>
								<?php if ( $row['can_act'] || $row['is_named'] || current_user_can( 'edit_post', $doc_id ) ) : ?>
									<?php
									$preview_url = add_query_arg( array( 'dpma_preview_version' => '1' ), get_permalink( $doc_id ) );
									?>
									<a href="<?php echo esc_url( $preview_url ); ?>"
										class="dpma-button dpma-button-secondary"
										target="_blank"
										rel="noopener noreferrer"
										aria-label="
										<?php
											/* translators: %s: document title */
											printf( esc_attr__( 'Preview version for %s', 'dantian-policy-management' ), esc_attr( $row['document']->post_title ) );
										?>
										">
										<?php esc_html_e( 'Preview', 'dantian-policy-management' ); ?>
									</a>
									<?php // F-4 — the same preview, opened at what it changes against the live text. ?>
									<?php if ( Versioning::pending_comparable( is_array( $pending ) ? $pending : array() ) ) : ?>
										<?php
										/* translators: %s: document title */
										$compare_label = sprintf( __( 'Compare version for %s with the live version', 'dantian-policy-management' ), $row['document']->post_title );
										?>
										<a href="<?php echo esc_url( $preview_url . '#dpma-compare' ); ?>"
											class="dpma-button dpma-button-secondary"
											target="_blank"
											rel="noopener noreferrer"
											aria-label="<?php echo esc_attr( $compare_label ); ?>">
											<?php esc_html_e( 'Compare', 'dantian-policy-management' ); ?>
										</a>
									<?php endif; ?>
								<?php endif; ?>
								<?php if ( $row['can_act'] ) : ?>
									<?php
									$this->print_decision_controls(
										array(
											'document_id'  => (int) $doc_id,
											'title'        => (string) $row['document']->post_title,
											'can_approve'  => (bool) $row['can_approve'],
											'fingerprint'  => (string) $row['fingerprint'],
											'nonce'        => $approval_nonce,
											'confirm'      => $confirm_doc_id === (int) $doc_id ? $confirm_action : '',
											'confirm_fingerprint' => $confirm_fingerprint,
											'cancel_url'   => $confirm_cancel,
											'from_document' => false,
										)
									);
									?>
								<?php elseif ( $row['is_owner'] && $approval_email_on ) : ?>
									<small class="dpma-pending-actions__note"><?php esc_html_e( 'You cannot approve or reject this version. Use the link in the approval email sent to you.', 'dantian-policy-management' ); ?></small>
								<?php else : ?>
									<small class="dpma-pending-actions__note"><?php esc_html_e( 'You cannot approve or reject this version. An administrator, or an approver who can read it, can.', 'dantian-policy-management' ); ?></small>
								<?php endif; ?>
								</div>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div><!-- /.dpma-pending-approvals-table-wrap -->
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Print the version-approval config island once per request.
	 *
	 * Hooked by name from render_pending_approvals() so add_action()'s own duplicate
	 * check does the deduplication (the shape print_hub_config_island() uses). The
	 * earlier static flag inside the render's output buffer lived in whichever render
	 * ran first, so a discarded render left the page it did not belong to without
	 * the island. The controls are real admin-post forms, so a missing island only
	 * costs the inline-confirm enhancement.
	 *
	 * @return void
	 */
	public function print_version_approval_config_island(): void {
		Json_Island::print(
			'dpma-version-approval-config',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'dpma_frontend_approval' ),
				'i18n'    => array(
					'approve'                 => __( 'Approve', 'dantian-policy-management' ),
					'reject'                  => __( 'Reject', 'dantian-policy-management' ),
					'cancel'                  => __( 'Cancel', 'dantian-policy-management' ),
					'processing'              => __( 'Processing…', 'dantian-policy-management' ),
					'approve_confirm'         => __( 'Are you sure you want to approve this version?', 'dantian-policy-management' ),
					'reject_confirm'          => __( 'Are you sure you want to reject this version?', 'dantian-policy-management' ),
					// JS26-F6-12 / F-S8-01: visible label of the reject-reason field.
					'reject_reason'           => __( 'Reason for rejection (sent to the author):', 'dantian-policy-management' ),
					'rejectReasonPlaceholder' => __( 'Why is this version being rejected?', 'dantian-policy-management' ),
					'approved'                => __( 'Version approved successfully.', 'dantian-policy-management' ),
					'rejected'                => __( 'Version rejected.', 'dantian-policy-management' ),
					/* translators: 1: document version, 2: document title */
					'approved_named'          => __( 'Version %1$s of "%2$s" approved.', 'dantian-policy-management' ),
					/* translators: 1: document version, 2: document title */
					'rejected_named'          => __( 'Version %1$s of "%2$s" rejected.', 'dantian-policy-management' ),
					'dismiss'                 => __( 'Dismiss', 'dantian-policy-management' ),
					'error'                   => __( 'An error occurred. Please try again.', 'dantian-policy-management' ),
					// F-S8-03: a refused nonce (HTTP 403) cannot succeed on retry.
					'sessionExpired'          => __( 'Your session has expired. Reload the page and sign in again.', 'dantian-policy-management' ),
					'no_pending'              => __( 'No pending version approvals.', 'dantian-policy-management' ),
				),
			)
		);
	}

	/**
	 * Shared precondition guard for the two frontend approval AJAX handlers.
	 *
	 * F1-07: the REST permission callback and the REST callback both confirm
	 * the target is the document CPT. The AJAX twins did not — they accepted any
	 * post id.
	 *
	 * One guard rather than two mirrored copies, because the asymmetry this
	 * closes was itself caused by hardening one path and not the other.
	 *
	 * Sends a JSON error and exits when a precondition fails.
	 *
	 * @param int    $post_id        The posted document ID, read by the caller after it verified the nonce.
	 * @param string $denied_message Permission-denied text for this action.
	 * @param string $decision       `approve` or `reject` (approve is the stricter check).
	 * @return int Validated document post ID.
	 */
	private function guard_frontend_approval_request( int $post_id, string $denied_message, string $decision = 'approve' ): int {
		$refusal = $this->frontend_approval_refusal( $post_id, $decision );

		// Obs C-O1 — each refusal answers with its true status: 403 for "you may
		// not", 404 for a target that is not a document.
		if ( 'denied' === $refusal ) {
			wp_send_json_error( array( 'message' => $denied_message ), 403 );
		}
		if ( '' !== $refusal ) {
			wp_send_json_error( array( 'message' => $this->frontend_decision_message( $refusal ) ), 404 );
		}

		return $post_id;
	}

	/**
	 * The decision panel on a document's signed-in preview (D0078).
	 *
	 * The same controls as a [dpma_pending_approvals] row, so a decision takes the
	 * same handlers, nonce and fingerprint. Without JavaScript or the module that
	 * enhances a row, both steps are plain posts back to this page.
	 *
	 * @param \WP_Post $post Document being previewed.
	 * @return void
	 */
	public function print_decision_panel( \WP_Post $post ): void {
		$doc_id      = (int) $post->ID;
		$meta_fields = Meta_Fields::instance();
		$fingerprint = $meta_fields->pending_fingerprint( $doc_id );
		if ( '' === $fingerprint || ! $meta_fields->user_can_decide_pending( $doc_id ) ) {
			return;
		}

		wp_enqueue_style( 'dpma-frontend-reports' );

		$confirm     = Request::public_key( 'dpma_confirm', array( 'approve', 'reject' ) );
		$can_approve = $meta_fields->user_can_approve_pending( $doc_id );
		$here        = Request::public_id( 'dpma_version' ) === $doc_id;
		?>
		<section class="dpma-decision-panel dpma-pending-actions dpma-ack-summary-card dpma-ack-summary-card--neutral" id="dpma-pending-row-<?php echo absint( $doc_id ); ?>" aria-labelledby="dpma-decision-panel-title">
			<h2 id="dpma-decision-panel-title"><?php esc_html_e( 'Your decision on this change', 'dantian-policy-management' ); ?></h2>
			<?php echo wp_kses_post( $this->render_frontend_decision_notice() ); ?>
			<div class="dpma-pending-actions__row">
				<?php
				$this->print_decision_controls(
					array(
						'document_id'         => $doc_id,
						'title'               => (string) $post->post_title,
						'can_approve'         => $can_approve,
						'fingerprint'         => $fingerprint,
						'nonce'               => wp_create_nonce( 'dpma_frontend_approval' ),
						'confirm'             => $here && ( $can_approve || 'reject' === $confirm ) ? $confirm : '',
						'confirm_fingerprint' => $here ? Request::public_key( 'dpma_fingerprint' ) : '',
						'cancel_url'          => remove_query_arg( array( 'dpma_confirm', 'dpma_version', 'dpma_fingerprint' ) ),
						'from_document'       => true,
					)
				);
				?>
			</div>
		</section>
		<?php
	}

	/**
	 * Approve and Reject for one pending change, or the confirm step of one of them.
	 *
	 * Real admin-post forms, so a decision works without JavaScript (F-S8-05). The
	 * row's forms carry no `confirmed`, so a first click only asks; only the confirm
	 * form lets the handler decide (F-S8-05c). The shortcode's module intercepts a
	 * `.dpma-pending-action-form` and confirms inline, and both end in the same
	 * handlers. A confirm form is not one, so it posts natively.
	 *
	 * @param array{document_id: int, title: string, can_approve: bool, fingerprint: string, nonce: string, confirm: string, confirm_fingerprint: string, cancel_url: string, from_document: bool} $controls What to draw: `confirm` is '', `approve` or `reject`.
	 * @return void
	 */
	private function print_decision_controls( array $controls ): void {
		$doc_id = $controls['document_id'];
		$title  = $controls['title'];

		if ( '' !== $controls['confirm'] ) {
			$is_reject = 'reject' === $controls['confirm'];
			if ( $is_reject ) {
				/* translators: %s: document title */
				$confirm_aria = sprintf( __( 'Reject version for %s', 'dantian-policy-management' ), $title );
			} else {
				/* translators: %s: document title */
				$confirm_aria = sprintf( __( 'Approve version for %s', 'dantian-policy-management' ), $title );
			}
			?>
			<form class="dpma-inline-confirm dpma-pending-confirm-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<p class="dpma-inline-confirm__message">
					<?php
					echo esc_html(
						$is_reject
							? __( 'Are you sure you want to reject this version?', 'dantian-policy-management' )
							: __( 'Are you sure you want to approve this version?', 'dantian-policy-management' )
					);
					?>
				</p>
				<input type="hidden" name="action" value="<?php echo esc_attr( $is_reject ? 'dpma_frontend_reject_version' : 'dpma_frontend_approve_version' ); ?>">
				<input type="hidden" name="post_id" value="<?php echo absint( $doc_id ); ?>">
				<input type="hidden" name="nonce" value="<?php echo esc_attr( $controls['nonce'] ); ?>">
				<input type="hidden" name="fingerprint" value="<?php echo esc_attr( $controls['confirm_fingerprint'] ); ?>">
				<input type="hidden" name="confirmed" value="1">
				<?php $this->print_decision_origin( $controls['from_document'] ); ?>
				<?php wp_referer_field(); ?>
				<?php if ( $is_reject ) : ?>
					<label class="dpma-inline-confirm__field-label" for="dpma-reject-reason-<?php echo absint( $doc_id ); ?>">
						<?php esc_html_e( 'Reason for rejection (sent to the author):', 'dantian-policy-management' ); ?>
					</label>
					<textarea class="dpma-inline-confirm__field"
						id="dpma-reject-reason-<?php echo absint( $doc_id ); ?>"
						name="reason"
						rows="2"
						required
						placeholder="<?php esc_attr_e( 'Why is this version being rejected?', 'dantian-policy-management' ); ?>"></textarea>
				<?php endif; ?>
				<button type="submit"
					class="dpma-button <?php echo esc_attr( $is_reject ? 'dpma-button-danger' : 'dpma-button-primary' ); ?>"
					aria-label="<?php echo esc_attr( $confirm_aria ); ?>">
					<?php echo esc_html( $is_reject ? __( 'Reject', 'dantian-policy-management' ) : __( 'Approve', 'dantian-policy-management' ) ); ?>
				</button>
				<a class="dpma-button dpma-button-secondary" href="<?php echo esc_url( $controls['cancel_url'] . '#dpma-pending-row-' . $doc_id ); ?>">
					<?php esc_html_e( 'Cancel', 'dantian-policy-management' ); ?>
				</a>
			</form>
			<?php
			return;
		}
		?>
		<?php if ( $controls['can_approve'] ) : ?>
		<form class="dpma-pending-action-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="dpma_frontend_approve_version">
			<input type="hidden" name="post_id" value="<?php echo absint( $doc_id ); ?>">
			<input type="hidden" name="nonce" value="<?php echo esc_attr( $controls['nonce'] ); ?>">
			<input type="hidden" name="fingerprint" value="<?php echo esc_attr( $controls['fingerprint'] ); ?>">
			<?php $this->print_decision_origin( $controls['from_document'] ); ?>
			<?php wp_referer_field(); ?>
			<button type="submit"
				class="dpma-button dpma-button-primary"
				data-action="approve"
				data-post-id="<?php echo absint( $doc_id ); ?>"
				aria-label="
				<?php
					/* translators: %s: document title */
					printf( esc_attr__( 'Approve version for %s', 'dantian-policy-management' ), esc_attr( $title ) );
				?>
				">
				<?php esc_html_e( 'Approve', 'dantian-policy-management' ); ?>
			</button>
		</form>
		<?php endif; ?>
		<form class="dpma-pending-action-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="dpma_frontend_reject_version">
			<input type="hidden" name="post_id" value="<?php echo absint( $doc_id ); ?>">
			<input type="hidden" name="nonce" value="<?php echo esc_attr( $controls['nonce'] ); ?>">
			<input type="hidden" name="fingerprint" value="<?php echo esc_attr( $controls['fingerprint'] ); ?>">
			<?php $this->print_decision_origin( $controls['from_document'] ); ?>
			<?php wp_referer_field(); ?>
			<button type="submit"
				class="dpma-button dpma-button-danger"
				data-action="reject"
				data-post-id="<?php echo absint( $doc_id ); ?>"
				aria-label="
				<?php
					/* translators: %s: document title */
					printf( esc_attr__( 'Reject version for %s', 'dantian-policy-management' ), esc_attr( $title ) );
				?>
				">
				<?php esc_html_e( 'Reject', 'dantian-policy-management' ); ?>
			</button>
		</form>
		<?php
		// Approve was left out: say why, and who can approve, beside Reject.
		$withheld_note = $controls['can_approve'] ? '' : Meta_Fields::instance()->approve_withheld_note( $doc_id );
		if ( '' !== $withheld_note ) {
			echo '<small class="dpma-pending-actions__note">' . esc_html( $withheld_note ) . '</small>';
		}
	}

	/**
	 * The field that tells the handler a decision form sits on the document's page.
	 *
	 * @param bool $from_document Whether it does.
	 * @return void
	 */
	private function print_decision_origin( bool $from_document ): void {
		if ( $from_document ) {
			echo '<input type="hidden" name="dpma_from_document" value="1">';
		}
	}

	/**
	 * Why a frontend approve/reject request must be refused, if it must.
	 *
	 * The one set of preconditions behind both transports — the AJAX handlers
	 * (via guard_frontend_approval_request()) and the no-JS admin-post handlers
	 * (F-S8-05) — so hardening one path can never again leave the other open.
	 *
	 * @param int    $post_id  The posted document ID, read after the nonce was verified.
	 * @param string $decision `approve` or `reject`.
	 * @return string '' when the request may proceed, else `invalid` or `denied`.
	 */
	private function frontend_approval_refusal( int $post_id, string $decision ): string {
		$post         = $post_id ? get_post( $post_id ) : null;
		$document_cpt = Content_Keys::document();

		if ( ! $post instanceof \WP_Post || $document_cpt !== $post->post_type ) {
			return 'invalid';
		}

		// F1-04 — being named owner is identity, not permission. This branch once
		// authorised on a user-ID match alone, so a Subscriber named as owner could
		// publish a change to a governed policy and force the organisation to
		// re-acknowledge it. D0078 — eligibility is that guard now, because approvers
		// do not edit, and it lives in the ONE shared predicate every path asks.
		$meta_fields = Meta_Fields::instance();
		$allowed     = 'approve' === $decision
			? $meta_fields->user_can_approve_pending( $post_id )
			: $meta_fields->user_can_decide_pending( $post_id );

		return $allowed ? '' : 'denied';
	}

	/**
	 * Translated label for a pending version's change type.
	 *
	 * @param string $type Stored change type (`major`, `minor` or `patch`).
	 * @return string An unrecognised type is shown as stored, capitalised.
	 */
	private function pending_change_type_label( string $type ): string {
		$labels = array(
			'major' => __( 'Major', 'dantian-policy-management' ),
			'minor' => __( 'Minor', 'dantian-policy-management' ),
			'patch' => __( 'Patch', 'dantian-policy-management' ),
		);

		return $labels[ strtolower( $type ) ] ?? ucfirst( $type );
	}

	/**
	 * AJAX handler: approve a pending version from the frontend shortcode.
	 */
	public function ajax_frontend_approve_version(): void {
		check_ajax_referer( 'dpma_frontend_approval', 'nonce' );

		$post_id = $this->guard_frontend_approval_request(
			absint( wp_unslash( $_POST['post_id'] ?? 0 ) ),
			$this->frontend_decision_message( 'approve_denied' ),
			'approve'
		);

		$this->send_frontend_decision_json( 'approve', $this->record_frontend_decision( 'approve', $post_id, '', ( isset( $_POST['fingerprint'] ) ? sanitize_key( wp_unslash( $_POST['fingerprint'] ) ) : '' ) ) );
	}

	/**
	 * AJAX handler: reject a pending version from the frontend shortcode.
	 */
	public function ajax_frontend_reject_version(): void {
		check_ajax_referer( 'dpma_frontend_approval', 'nonce' );

		$post_id = $this->guard_frontend_approval_request(
			absint( wp_unslash( $_POST['post_id'] ?? 0 ) ),
			$this->frontend_decision_message( 'reject_denied' ),
			'reject'
		);

		$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';
		if ( Meta_Fields::rejection_reason_refused( $reason ) ) {
			wp_send_json_error( array( 'message' => $this->frontend_decision_message( 'reason_required' ) ) );
		}

		$this->send_frontend_decision_json( 'reject', $this->record_frontend_decision( 'reject', $post_id, $reason, ( isset( $_POST['fingerprint'] ) ? sanitize_key( wp_unslash( $_POST['fingerprint'] ) ) : '' ) ) );
	}

	/**
	 * Form-post handler (no JavaScript): approve a pending version from the shortcode.
	 *
	 * F-S8-05 — hooked on `admin_post_dpma_frontend_approve_version`. Same nonce,
	 * same preconditions and the same write as the AJAX handler; only the
	 * response differs (a redirect back with an outcome code).
	 */
	public function post_frontend_approve_version(): void {
		check_admin_referer( 'dpma_frontend_approval', 'nonce' );

		// F-S8-05c: the row's Approve/Reject forms do not carry `confirmed=1`, so a first
		// click only asks; the server-rendered confirm form does.
		$confirmed = isset( $_POST['confirmed'] ) && '1' === sanitize_key( wp_unslash( $_POST['confirmed'] ) );

		$this->finish_frontend_decision_post(
			'approve',
			absint( wp_unslash( $_POST['post_id'] ?? 0 ) ),
			'',
			$confirmed,
			( isset( $_POST['fingerprint'] ) ? sanitize_key( wp_unslash( $_POST['fingerprint'] ) ) : '' ),
			isset( $_POST['dpma_from_document'] )
		);
	}

	/**
	 * Form-post handler (no JavaScript): reject a pending version from the shortcode.
	 *
	 * F-S8-05 — hooked on `admin_post_dpma_frontend_reject_version`.
	 */
	public function post_frontend_reject_version(): void {
		check_admin_referer( 'dpma_frontend_approval', 'nonce' );

		$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';

		// F-S8-05c: the row's Approve/Reject forms do not carry `confirmed=1`, so a first
		// click only asks; the server-rendered confirm form does.
		$confirmed = isset( $_POST['confirmed'] ) && '1' === sanitize_key( wp_unslash( $_POST['confirmed'] ) );

		$this->finish_frontend_decision_post(
			'reject',
			absint( wp_unslash( $_POST['post_id'] ?? 0 ) ),
			$reason,
			$confirmed,
			( isset( $_POST['fingerprint'] ) ? sanitize_key( wp_unslash( $_POST['fingerprint'] ) ) : '' ),
			isset( $_POST['dpma_from_document'] )
		);
	}

	/**
	 * Record an approve/reject decision — the one write behind both transports.
	 *
	 * Both transports reach Meta_Fields::decide_pending(), so every gate the
	 * decision carries (F-S32-01: only the change the reviewer was shown)
	 * applies to the no-JS path as well; nothing is re-implemented.
	 *
	 * @param string $decision    `approve` or `reject`.
	 * @param int    $post_id     Validated document ID.
	 * @param string $reason      Sanitised rejection reason (reject only).
	 * @param string $fingerprint The reviewed change's fingerprint.
	 * @return string One of the Meta_Fields::DECISION_* outcomes.
	 */
	private function record_frontend_decision( string $decision, int $post_id, string $reason, string $fingerprint ): string {
		return Meta_Fields::instance()->decide_pending(
			$post_id,
			$decision,
			$fingerprint,
			'approve' === $decision ? get_current_user_id() : 0,
			$reason
		);
	}

	/**
	 * Answer an AJAX decision with its outcome and exit.
	 *
	 * @param string $decision `approve` or `reject`.
	 * @param string $outcome  One of the Meta_Fields::DECISION_* outcomes.
	 */
	private function send_frontend_decision_json( string $decision, string $outcome ): void {
		if ( Meta_Fields::DECISION_DECIDED === $outcome ) {
			wp_send_json_success( array( 'message' => $this->frontend_decision_message( 'approve' === $decision ? 'approved' : 'rejected' ) ) );
		}

		wp_send_json_error( array( 'message' => $this->frontend_decision_message( $this->frontend_failure_code( $decision, $outcome ) ) ) );
	}

	/**
	 * The outcome code of a decision that was not recorded.
	 *
	 * @param string $decision `approve` or `reject`.
	 * @param string $outcome  One of the Meta_Fields::DECISION_* outcomes.
	 * @return string
	 */
	private function frontend_failure_code( string $decision, string $outcome ): string {
		if ( Meta_Fields::DECISION_STALE === $outcome ) {
			return 'stale';
		}

		return Meta_Fields::DECISION_BUSY === $outcome ? 'busy' : $decision . '_failed';
	}

	/**
	 * Decide a no-JS form post, then send the reviewer back to the page and exit.
	 *
	 * The outcome is queued as an allowlisted code for this user and taken once by
	 * the page it returns to, so no query argument can be used to put a notice on
	 * the page.
	 *
	 * F-S8-05c — an unconfirmed post (the row's own Approve/Reject button) decides
	 * nothing: it is sent back with `dpma_confirm` + `dpma_version`, and the
	 * shortcode draws that row's confirm step (and, for a reject, the reason
	 * field). Only the confirm form's post reaches record_frontend_decision(). A
	 * refused request is answered at once, so nobody is asked to confirm an
	 * action that cannot succeed.
	 *
	 * @param string $decision    `approve` or `reject`.
	 * @param int    $post_id     The posted document ID, read after the nonce was verified.
	 * @param string $reason      Sanitised rejection reason (reject only).
	 * @param bool   $confirmed   Whether the post came from the confirm step.
	 * @param string $fingerprint The reviewed change's fingerprint (F-S32-01),
	 *                            carried through the confirm step.
	 * @param bool   $from_document Whether the post came from a document's decision
	 *                            panel, which the decision may leave the reader
	 *                            unable to return to.
	 */
	private function finish_frontend_decision_post( string $decision, int $post_id, string $reason, bool $confirmed, string $fingerprint, bool $from_document = false ): void {
		$refusal = $this->frontend_approval_refusal( $post_id, $decision );
		$target  = $this->frontend_decision_return_url();

		// D0078 — no reason, no rejection: the same confirm step again, saying why.
		$no_reason = '' === $refusal && $confirmed && 'reject' === $decision && Meta_Fields::rejection_reason_refused( $reason );

		if ( '' === $refusal && ( ! $confirmed || $no_reason ) ) {
			$step = array(
				'dpma_confirm'     => $decision,
				'dpma_version'     => $post_id,
				'dpma_fingerprint' => $fingerprint,
			);
			if ( $no_reason ) {
				Redirect_Notice::queue( self::DECISION_NOTICE_SCREEN, 'reason_required' );
			}
			wp_safe_redirect( add_query_arg( $step, $target ) . '#dpma-pending-row-' . $post_id );
			exit;
		}

		if ( 'denied' === $refusal ) {
			$code = $decision . '_denied';
		} elseif ( '' !== $refusal ) {
			$code = $refusal;
		} else {
			$outcome = $this->record_frontend_decision( $decision, $post_id, $reason, $fingerprint );
			if ( Meta_Fields::DECISION_DECIDED === $outcome ) {
				$code = 'approve' === $decision ? 'approved' : 'rejected';
			} else {
				$code = $this->frontend_failure_code( $decision, $outcome );
			}
		}

		if ( $from_document ) {
			$this->end_document_decision( $post_id, $code );
		}

		Redirect_Notice::queue( self::DECISION_NOTICE_SCREEN, $code );
		wp_safe_redirect( $target );
		exit;
	}

	/**
	 * Answer a decision taken on a document's own page.
	 *
	 * There may be no page to go back to: the change has gone, so the preview has
	 * too, a rejected first publish is a draft again, and a reader named only while
	 * the change waited may be refused the document now. So the outcome is said
	 * here, with a link only to somewhere this reader can still go.
	 *
	 * @param int    $post_id Document ID.
	 * @param string $code    Outcome code (see frontend_decision_message()).
	 * @return void
	 */
	private function end_document_decision( int $post_id, string $code ): void {
		$success  = in_array( $code, array( 'approved', 'rejected' ), true );
		$readable = 'publish' === get_post_status( $post_id )
			&& Visibility::instance()->user_can_read_document( $post_id, get_current_user_id() );

		wp_die(
			esc_html( $this->frontend_decision_message( $code ) ),
			esc_html( $success ? __( 'Decision recorded', 'dantian-policy-management' ) : __( 'Decision not recorded', 'dantian-policy-management' ) ),
			array(
				'response'  => $success ? 200 : 409,
				'link_url'  => $readable ? esc_url( (string) get_permalink( $post_id ) ) : '',
				'link_text' => $readable ? esc_html__( 'View document', 'dantian-policy-management' ) : '',
			)
		);
	}

	/**
	 * The page a no-JS decision post returns to, without any earlier step's state.
	 *
	 * @return string The referring page (home when there is none), stripped of the
	 *                outcome and confirm-step query arguments and of any fragment.
	 */
	private function frontend_decision_return_url(): string {
		$target = (string) wp_get_referer();
		if ( '' === $target ) {
			$target = home_url( '/' );
		}

		$target = strtok( $target, '#' );

		return remove_query_arg( array( 'dpma_confirm', 'dpma_version', 'dpma_fingerprint' ), (string) $target );
	}

	/**
	 * Cut a pending-document scan to the shared ceiling and say whether it had more.
	 *
	 * The query asks for one row past the ceiling; a row past it is the signal that
	 * the list may not be the whole queue (F-S48-02).
	 *
	 * @param array<int,object> $posts The scan.
	 * @return array{0:array<int,object>,1:bool} The first rows up to the ceiling, and whether there were more.
	 */
	private function cap_pending_scan( array $posts ): array {
		$limit = self::PENDING_SCAN_LIMIT;

		return array( array_slice( $posts, 0, $limit ), count( $posts ) > $limit );
	}

	/**
	 * The notice printed above the pending-approvals table when the scan was cut.
	 *
	 * @return string Notice markup.
	 */
	private function render_pending_scan_notice(): string {
		return sprintf(
			'<p class="dpma-pending-approvals-truncated dpma-notice dpma-notice-info" role="status">%s</p>',
			esc_html(
				sprintf(
					/* translators: %s: number of pending changes the list looks through, formatted for the site locale. */
					__( 'Showing the first %s pending changes. Resolve some to see the rest.', 'dantian-policy-management' ),
					number_format_i18n( self::PENDING_SCAN_LIMIT )
				)
			)
		);
	}

	/**
	 * Translated text for a frontend decision outcome code.
	 *
	 * @param string $code Outcome code.
	 * @return string The message, or '' for an unknown code.
	 */
	private function frontend_decision_message( string $code ): string {
		$messages = array(
			'approved'       => __( 'Version approved successfully.', 'dantian-policy-management' ),
			'rejected'       => __( 'Version rejected.', 'dantian-policy-management' ),
			'invalid'        => __( 'Invalid document.', 'dantian-policy-management' ),
			'approve_denied' => __( 'You do not have permission to approve this version.', 'dantian-policy-management' ),
			'reject_denied'  => __( 'You do not have permission to reject this version.', 'dantian-policy-management' ),
			'approve_failed' => __( 'Failed to approve version.', 'dantian-policy-management' ),
			'reject_failed'  => __( 'Failed to reject version.', 'dantian-policy-management' ),
			'stale'          => Meta_Fields::stale_decision_message(),
			'busy'           => Meta_Fields::busy_decision_message(),
			'reason_required' => Meta_Fields::reason_required_message(),
		);

		return $messages[ $code ] ?? '';
	}

	/**
	 * The notice for a no-JS decision the redirect brought back, if any.
	 *
	 * The outcome is queued for the signed-in user by the handler and taken here
	 * once ({@see Redirect_Notice}), so a link cannot make the page claim a decision
	 * that was never taken. Display only: the code selects one of a fixed set of
	 * messages and changes nothing. It is a page-load notice, not a live update, so an error is an
	 * alert (read on arrival) and a success a status.
	 *
	 * @return string Notice markup, or '' when there is no (known) outcome.
	 */
	private function render_frontend_decision_notice(): string {
		$notice  = Redirect_Notice::take( self::DECISION_NOTICE_SCREEN );
		$code    = null === $notice ? '' : $notice['code'];
		$message = '' !== $code ? $this->frontend_decision_message( $code ) : '';

		if ( '' === $message ) {
			return '';
		}

		$success = in_array( $code, array( 'approved', 'rejected' ), true );

		return sprintf(
			'<div class="dpma-notice dpma-notice-%1$s" role="%2$s"><span class="dpma-notice-text">%3$s</span></div>',
			esc_attr( $success ? 'success' : 'error' ),
			esc_attr( $success ? 'status' : 'alert' ),
			esc_html( $message )
		);
	}

	/**
	 * Render compliance progress widget — [dpma_compliance_progress].
	 *
	 * Shows personal completion %, progress bar, upcoming expiries, and overdue items.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_compliance_progress( array $atts = array() ): string {
		// The base sheet first, before any branch can return markup: the gates and
		// "no results" notices use its classes too, and outside post_content this
		// is the only enqueue (OOS-F1-A). No entry module: nothing here drives it.
		wp_enqueue_style( 'dpma-frontend' );

		// A11Y-04 — this shortcode emitted hardcoded <h3> section headings as
		// its first headings, skipping <h2> beneath the page <h1> (axe
		// heading-order, confirmed on /my-compliance/ and
		// /smoke-compliance-progress/). $atts was accepted and ignored; it now
		// carries heading_level, defaulting to 2, so the output nests
		// correctly by default and an author can still opt into a deeper
		// level when embedding under an existing section.
		$atts = shortcode_atts(
			array(
				'heading_level' => '2',
			),
			$atts,
			'dpma_compliance_progress'
		);

		$heading_tag = $this->clamp_heading_tag( $atts['heading_level'] );

		if ( ! is_user_logged_in() ) {
			return $this->render_login_gate( __( 'Please log in to view your compliance status.', 'dantian-policy-management' ) );
		}

		$user_id      = get_current_user_id();
		$document_cpt = Content_Keys::document();
		$ack          = Acknowledgements::instance();

		// PF-F37-1 — the universe is the cached ack-required document set (bounded by
		// admin curation, flushed on any change to the flag), not a per-request meta
		// scan with a 500-row ceiling: the percentage now covers every required
		// document (DECISIONS 2026-06-14). An empty set is answered here, because
		// `post__in => array()` is ignored by WP_Query and would list every document.
		$required_ids = $ack->get_ack_required_document_ids();
		if ( empty( $required_ids ) ) {
			return '<p class="dpma-no-results">' . esc_html__( 'You have no acknowledgement requirements.', 'dantian-policy-management' ) . '</p>';
		}

		$query = new \WP_Query(
			array(
				'post_type'              => $document_cpt,
				'post_status'            => 'publish',
				'post__in'               => $required_ids,
				'posts_per_page'         => count( $required_ids ),
				'dpma_apply_visibility'  => true, // S3-1: SQL visibility filter.
				'no_found_rows'          => true, // PERF-F5-R: found_posts/max_num_pages never read here.
				'update_post_term_cache' => false, // Nothing in the widget reads terms.
				'update_post_meta_cache' => false, // F-S48-01: only the predicate's keys are read; primed narrowly below.
			)
		);

		$visibility = Visibility::instance();
		$doc_ids    = array_map( 'intval', wp_list_pluck( $query->posts, 'ID' ) );

		// F-S48-01 / F-S56-02 — the widget prints titles and decides who owes what,
		// so it primes what the obligation predicate reads and nothing else of the
		// documents' meta (changelog blobs included): the shared batch prime that
		// [dpma_my_acknowledgements] and the outstanding summary use (the
		// predicate's keys, the gate keys, the role terms, the target lists'
		// members and this user's ack rows, one query each). The post rows are
		// already loaded by the query above; the titles and the actionable check
		// read them.
		$ack->prime_obligation_batch( $doc_ids, $user_id );

		$total    = 0;
		$complete = 0;
		$overdue  = array();
		$expiring = array();
		$pending  = array();
		$outdated = array();

		foreach ( $query->posts as $document ) {
			if ( ! $ack->user_must_acknowledge( $document->ID, $user_id ) ) {
				continue;
			}
			if ( ! $visibility->user_can_view( $document->ID ) ) {
				continue;
			}

			++$total;
			$record    = $ack->get_user_acknowledgement( $document->ID, $user_id );
			$has_valid = $record ? $ack->has_valid_acknowledgement( $document->ID, $user_id ) : false;

			// F-S45-02 — the one status ladder the tables use, so an acknowledgement that no
			// longer counts after a version change reads "Outdated" here too, not "Pending".
			$status = Acknowledgements::status_for( $record, $has_valid );

			if ( 'acknowledged' === $status ) {
				++$complete;

				// Check if expiring within 30 days.
				if ( $record && ! empty( $record->expires_at ) ) {
					$expires_dt = Clock::parse_utc( (string) $record->expires_at );
					$days_left  = null !== $expires_dt ? (int) ceil( ( $expires_dt->getTimestamp() - time() ) / DAY_IN_SECONDS ) : 0;
					if ( $days_left > 0 && $days_left <= 30 ) {
						$expiring[] = array(
							'document'  => $document,
							'days_left' => $days_left,
							'expires'   => $record->expires_at,
						);
					}
				}
			} elseif ( 'expired' === $status ) {
				$overdue[] = array( 'document' => $document );
			} elseif ( 'outdated' === $status ) {
				$outdated[] = array( 'document' => $document );
			} else {
				$pending[] = array( 'document' => $document );
			}
		}

		if ( 0 === $total ) {
			return '<p class="dpma-no-results">' . esc_html__( 'You have no acknowledgement requirements.', 'dantian-policy-management' ) . '</p>';
		}

		// Floored, never rounded: 199 of 200 is "99% complete", not "100%" with one left.
		$percent = (int) floor( (float) Compliance_Rate::percent( $complete, $total ) );

		// Sort expiring by days_left ascending.
		usort(
			$expiring,
			function ( $a, $b ) {
				return $a['days_left'] <=> $b['days_left'];
			}
		);

		wp_enqueue_style( 'dpma-frontend-reports' );

		$status_labels = Acknowledgements::status_labels();

		ob_start();
		?>
		<div class="dpma-compliance-progress">
			<div class="dpma-compliance-progress__summary">
				<div class="dpma-compliance-progress__bar-wrap">
					<progress class="dpma-compliance-progress__bar"
						max="100"
						value="<?php echo esc_attr( (string) absint( $percent ) ); ?>"
						aria-label="<?php esc_attr_e( 'Compliance progress', 'dantian-policy-management' ); ?>"></progress>
				</div>
				<p class="dpma-compliance-progress__percent">
					<?php
					printf(
						/* translators: 1: percentage, 2: completed count, 3: total count */
						esc_html__( '%1$s%% complete — %2$s of %3$s documents acknowledged', 'dantian-policy-management' ),
						esc_html( number_format_i18n( (int) $percent ) ),
						esc_html( number_format_i18n( (int) $complete ) ),
						esc_html( number_format_i18n( (int) $total ) )
					);
					?>
				</p>
			</div>

			<?php if ( ! empty( $overdue ) || ! empty( $outdated ) || ! empty( $pending ) ) : ?>
				<div class="dpma-compliance-progress__section dpma-compliance-progress__action-needed">
					<<?php echo esc_html( $heading_tag ); ?> class="dpma-compliance-progress__heading"><?php esc_html_e( 'Action Needed', 'dantian-policy-management' ); ?></<?php echo esc_html( $heading_tag ); ?>>
					<ul>
						<?php foreach ( $overdue as $item ) : ?>
							<li class="dpma-compliance-progress__item dpma-compliance-progress__item--overdue">
								<span class="dpma-status dpma-status-expired"><?php echo esc_html( $status_labels['expired'] ); ?></span>
								<a href="<?php echo esc_url( get_permalink( $item['document']->ID ) ); ?>">
									<?php echo esc_html( $item['document']->post_title ); ?>
								</a>
							</li>
						<?php endforeach; ?>
						<?php foreach ( $outdated as $item ) : ?>
							<li class="dpma-compliance-progress__item dpma-compliance-progress__item--outdated">
								<span class="dpma-status dpma-status-outdated"><?php echo esc_html( $status_labels['outdated'] ); ?></span>
								<a href="<?php echo esc_url( get_permalink( $item['document']->ID ) ); ?>">
									<?php echo esc_html( $item['document']->post_title ); ?>
								</a>
							</li>
						<?php endforeach; ?>
						<?php foreach ( $pending as $item ) : ?>
							<li class="dpma-compliance-progress__item dpma-compliance-progress__item--pending">
								<span class="dpma-status dpma-status-pending"><?php echo esc_html( $status_labels['pending'] ); ?></span>
								<a href="<?php echo esc_url( get_permalink( $item['document']->ID ) ); ?>">
									<?php echo esc_html( $item['document']->post_title ); ?>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>

			<?php if ( ! empty( $expiring ) ) : ?>
				<div class="dpma-compliance-progress__section dpma-compliance-progress__expiring">
					<<?php echo esc_html( $heading_tag ); ?> class="dpma-compliance-progress__heading"><?php esc_html_e( 'Expiring Soon', 'dantian-policy-management' ); ?></<?php echo esc_html( $heading_tag ); ?>>
					<ul>
						<?php foreach ( $expiring as $item ) : ?>
							<li class="dpma-compliance-progress__item">
								<span class="dpma-compliance-progress__days">
									<?php
									printf(
										/* translators: %d: number of days */
										esc_html( _n( '%d day', '%d days', $item['days_left'], 'dantian-policy-management' ) ),
										(int) $item['days_left']
									);
									?>
								</span>
								<a href="<?php echo esc_url( get_permalink( $item['document']->ID ) ); ?>">
									<?php echo esc_html( $item['document']->post_title ); ?>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}
}
