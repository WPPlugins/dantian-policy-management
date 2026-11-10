<?php
/**
 * Background attestation PDF export (D-4 §9 row 1, PF-F22-4).
 *
 * @package Dpma
 */

namespace Dpma\Jobs;

use Dpma\Attestation_Export;
use Dpma\Dompdf_Renderer;
use Dpma\Private_Storage;

defined( 'ABSPATH' ) || exit;

/**
 * `dpma.attestation_pdf` — the compliance attestation export as a PDF, built
 * across job steps instead of one synchronous Dompdf pass of every row.
 *
 * Phases, one bounded unit per step:
 *
 * - plan: count the export's rows to size the progress bar.
 * - collect: one keyset page of 500 rows per step through
 *   Attestation_Export::fetch_export_chunk() (the CSV stream's own cursor; no
 *   row cap, F-S17-01), decorated under the payload decided at start, written as two page
 *   files: the CSV data lines and the PDF table rows (one row per line).
 *   When the last page is in, the export checksum is computed over the CSV
 *   header and the page files in order — the bytes the CSV export hashes.
 * - render: one Dompdf pass per volume of at most volume_rows() rows
 *   (default 500), each volume carrying the whole export's facts.
 * - package: one volume is the PDF itself; more are a ZIP of
 *   "Part i of n" PDFs with a README (operator decision D-10).
 *
 * Idempotent per cursor: page files have fixed names per page index, so a
 * collect step re-run after a crash overwrites its own files; a volume is
 * written to `.part` and renamed, and only volumes recorded in the cursor are
 * packaged.
 */
final class Attestation_Pdf_Job extends Abstract_Job_Type {

	/**
	 * Job type id.
	 */
	public const ID = 'dpma.attestation_pdf';

	/**
	 * Capability the background export needs. The export form lives on the
	 * Acknowledgements screen, whose menu entry requires it, so it is the
	 * capability of everyone who can reach the form (the synchronous handler
	 * also accepts dpma_manage_acknowledgements alone; that case keeps the
	 * synchronous path).
	 */
	public const CAPABILITY = 'dpma_view_acknowledgements';

	/**
	 * Rows in one PDF volume unless filtered.
	 *
	 * Measured (Dompdf 3, attestation table markup, PHP 8.5): 250 rows peak at
	 * ~74 MB, 500 at ~148 MB, 750 at ~242 MB, 1,000 at ~354 MB and 1,500 at
	 * ~632 MB — super-linear. 500 is the size that fits WordPress's 256 MB
	 * admin memory limit (wp_raise_memory_limit( 'admin' ), which every job
	 * tick applies) with room for WordPress itself.
	 */
	public const DEFAULT_VOLUME_ROWS = 500;

	/**
	 * Largest PDF volume the filter may ask for. This bounds one Dompdf pass
	 * (memory), not the export: a larger set is delivered as more parts.
	 */
	private const MAX_VOLUME_ROWS = 5000;

	/**
	 * Progress label keys (the attestation tab's runner island holds the text).
	 */
	private const LABEL_COLLECT = 'attestationCollect';
	private const LABEL_RENDER  = 'attestationRender';
	private const LABEL_PACKAGE = 'attestationPackage';

	/**
	 * Build the type.
	 *
	 * @param Attestation_Export|null $export   Exporter (default: the plugin's instance).
	 * @param Dompdf_Renderer|null    $renderer PDF renderer (default: a new Dompdf_Renderer).
	 */
	public function __construct(
		private readonly ?Attestation_Export $export = null,
		private readonly ?Dompdf_Renderer $renderer = null
	) {
	}

	/**
	 * Rows per PDF volume: the size of one Dompdf pass.
	 *
	 * @return int
	 */
	public static function volume_rows(): int {
		/**
		 * Filters how many rows one PDF volume of a background PDF export holds.
		 * A larger export is delivered as a ZIP of numbered parts. Lower it on a
		 * host where one part runs out of memory or time.
		 *
		 * @since 1.0.0
		 *
		 * @param int $rows Rows per volume (default 500; kept between 100 and 5,000).
		 */
		$rows = (int) apply_filters( 'dpma_job_pdf_volume_rows', self::DEFAULT_VOLUME_ROWS );
		return max( 100, min( self::MAX_VOLUME_ROWS, $rows ) );
	}

	/**
	 * Type id.
	 *
	 * @return string
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Capability.
	 *
	 * @return string
	 */
	public function capability(): string {
		return self::CAPABILITY;
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'Attestation PDF export', 'dantian-policy-management' );
	}

	/**
	 * A Dompdf volume can take most of a minute on a small host.
	 *
	 * @return float
	 */
	public function max_step_seconds(): float {
		return 60.0;
	}

	/**
	 * The form's filters, sanitised as the synchronous request's are, and the
	 * payload variant, decided once for the whole export.
	 *
	 * @param array<string,mixed> $raw     Untrusted arguments.
	 * @param int                 $user_id User starting the export.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function validate_args( array $raw, int $user_id ): array|\WP_Error {
		if ( ! $this->renderer()->is_available() ) {
			return new \WP_Error( 'dpma_pdf_unavailable', __( 'PDF support is not available on this server. Use CSV export instead.', 'dantian-policy-management' ), array( 'status' => 400 ) );
		}
		$filters = $this->export()->job_filters( $raw );
		if ( $filters instanceof \WP_Error ) {
			return $filters;
		}
		return array(
			'filters'     => $filters,
			// F7-08 — the full payload (email, IP, answers) only for the manage
			// capability, as in the synchronous export.
			'identifying' => user_can( $user_id, 'dpma_manage_acknowledgements' ),
		);
	}

	/**
	 * Size the export and set up the collect phase.
	 *
	 * @param Job         $job Job.
	 * @param Job_Context $ctx Per-tick handle.
	 * @return array{cursor: array<string,mixed>, total: int}
	 */
	public function plan( Job $job, Job_Context $ctx ): array {
		$rows = $this->export()->count_export_rows( $this->filters( $job ) );
		// Recorded once, when the export is planned, as the owner (F7-08). The plan
		// runs as step 0 of the first tick and has no retry path; the collect step
		// retries before its cursor is saved, so a log there repeated (F-S42-04).
		$this->export()->log_export( $this->filters( $job ), ! empty( $job->args['identifying'] ) );
		return array(
			'cursor' => array(
				'phase'       => 'collect',
				// Page files are named from a token kept with the job: the work
				// directory is unguessable already, and so are the names in it.
				'token'       => \Dpma\Private_Storage::token( 24 ),
				'generated'   => time(),
				'volume_rows' => self::volume_rows(),
				'state'       => array(),
				'pages'       => array(),
				'rows'        => 0,
				'reading'     => false,
			),
			// Each row is collected once and rendered once.
			'total'  => max( 1, 2 * $rows ),
		);
	}

	/**
	 * One step of the current phase.
	 *
	 * @param Job         $job Job at its cursor.
	 * @param Job_Context $ctx Per-tick handle.
	 * @return Step_Result
	 */
	public function step( Job $job, Job_Context $ctx ): Step_Result {
		$denied = $this->access_error( $job );
		if ( null !== $denied ) {
			return Step_Result::fail( $denied );
		}

		switch ( (string) ( $job->cursor['phase'] ?? '' ) ) {
			case 'collect':
				return $this->collect( $job, $ctx );
			case 'render':
				return $this->render( $job, $ctx );
			case 'package':
				return $this->package( $job, $ctx );
		}
		return Step_Result::fail( new \WP_Error( 'dpma_attestation_bad_cursor', __( 'The export could not continue. Please start it again.', 'dantian-policy-management' ) ) );
	}

	/**
	 * Re-check, at every step, what the start checked: rights can change while
	 * the export runs (D-4 §6).
	 *
	 * @param Job $job Job.
	 * @return \WP_Error|null
	 */
	private function access_error( Job $job ): ?\WP_Error {
		// The payload was decided at start. A full-payload export whose owner
		// has lost the manage capability stops rather than continue with
		// identifying columns it may no longer see (or switch variant mid-file).
		if ( ! empty( $job->args['identifying'] ) && ! current_user_can( 'dpma_manage_acknowledgements' ) ) {
			return new \WP_Error( 'dpma_attestation_rights_changed', __( 'Your permissions changed while the export was being prepared. Please start it again.', 'dantian-policy-management' ) );
		}
		if ( ! $this->export()->document_filter_allowed( $this->filters( $job ) ) ) {
			return new \WP_Error( 'dpma_attestation_document_unavailable', __( 'The selected document is not available for export.', 'dantian-policy-management' ) );
		}
		return null;
	}

	/**
	 * Collect one keyset page into its page files.
	 *
	 * @param Job         $job Job.
	 * @param Job_Context $ctx Per-tick handle.
	 * @return Step_Result
	 */
	private function collect( Job $job, Job_Context $ctx ): Step_Result {
		$cursor  = $job->cursor;
		$filters = $this->filters( $job );
		$pages   = array_map( 'intval', (array) ( $cursor['pages'] ?? array() ) );
		$index   = count( $pages );

		$chunk = $this->export()->fetch_export_chunk( $filters, (array) ( $cursor['state'] ?? array() ) );
		$page  = $this->export()->export_page( $chunk['rows'], ! empty( $job->args['identifying'] ) );

		if ( $page['count'] > 0 ) {
			$written = $this->write( $this->page_path( $ctx, $cursor, $index, 'csv' ), $page['csv'] )
				&& $this->write( $this->page_path( $ctx, $cursor, $index, 'rows' ), $page['html'] );
			if ( ! $written ) {
				return Step_Result::retry( new \WP_Error( 'dpma_attestation_write_failed', __( 'The export could not be saved.', 'dantian-policy-management' ) ) );
			}
			$pages[] = $page['count'];
		}

		$cursor['pages']   = $pages;
		$cursor['state']   = $chunk['state'];
		$cursor['rows']    = (int) ( $cursor['rows'] ?? 0 ) + $page['count'];
		$cursor['reading'] = ! empty( $cursor['reading'] ) || $page['reading'];

		if ( $chunk['finished'] ) {
			$checksum = $this->checksum( $ctx, $cursor );
			if ( null === $checksum ) {
				return Step_Result::retry( new \WP_Error( 'dpma_attestation_read_failed', __( 'The export could not be read back.', 'dantian-policy-management' ) ) );
			}
			$cursor['meta']    = $this->export()->pdf_meta(
				$filters,
				array(
					'generated_utc'      => gmdate( 'c', (int) ( $cursor['generated'] ?? time() ) ),
					'row_count'          => (int) $cursor['rows'],
					'export_checksum'    => $checksum,
					'has_reading_record' => ! empty( $cursor['reading'] ),
				)
			);
			$cursor['phase']   = 'render';
			$cursor['part']    = 0;
			$cursor['parts']   = max( 1, (int) ceil( (int) $cursor['rows'] / max( 1, (int) $cursor['volume_rows'] ) ) );
			$cursor['volumes'] = array();
		}

		return Step_Result::progress( $cursor, (int) $cursor['rows'], self::LABEL_COLLECT );
	}

	/**
	 * Render one volume.
	 *
	 * @param Job         $job Job.
	 * @param Job_Context $ctx Per-tick handle.
	 * @return Step_Result
	 */
	private function render( Job $job, Job_Context $ctx ): Step_Result {
		$cursor = $job->cursor;
		$part   = (int) ( $cursor['part'] ?? 0 );
		$parts  = max( 1, (int) ( $cursor['parts'] ?? 1 ) );
		$size   = max( 1, (int) ( $cursor['volume_rows'] ?? self::DEFAULT_VOLUME_ROWS ) );
		$rows   = (int) ( $cursor['rows'] ?? 0 );
		$first  = $part * $size;
		$last   = min( $rows, $first + $size );

		$rows_html = $this->read_rows( $ctx, $cursor, $first, $last );
		if ( null === $rows_html ) {
			return Step_Result::fail( new \WP_Error( 'dpma_attestation_read_failed', __( 'A part of the export is missing. Please start it again.', 'dantian-policy-management' ) ) );
		}

		$meta          = (array) ( $cursor['meta'] ?? array() );
		$meta['part']  = $part + 1;
		$meta['parts'] = $parts;

		$path = Pdf_Volumes::render_volume(
			$ctx,
			$this->export()->pdf_volume_html( $rows_html, $meta ),
			Attestation_Export::pdf_stylesheet(),
			array(
				'title'    => Attestation_Export::pdf_title( $meta ),
				'renderer' => $this->renderer(),
			)
		);
		if ( $path instanceof \WP_Error ) {
			return Step_Result::fail( $path );
		}

		$cursor['volumes']   = array_merge( (array) ( $cursor['volumes'] ?? array() ), array( basename( $path ) ) );
		$cursor['part']      = $part + 1;
		$cursor['phase']     = $cursor['part'] >= $parts ? 'package' : 'render';
		$label               = 'package' === $cursor['phase'] ? self::LABEL_PACKAGE : self::LABEL_RENDER;

		return Step_Result::progress( $cursor, $rows + $last, $label );
	}

	/**
	 * Package the volumes as the job's file, and drop the page files.
	 *
	 * @param Job         $job Job.
	 * @param Job_Context $ctx Per-tick handle.
	 * @return Step_Result
	 */
	private function package( Job $job, Job_Context $ctx ): Step_Result {
		$cursor = $job->cursor;

		// The rows are in the volumes now; the page files go first, so a
		// replayed package step finds nothing it still needs among them.
		$fs = Private_Storage::filesystem();
		if ( null !== $fs ) {
			foreach ( array_keys( (array) ( $cursor['pages'] ?? array() ) ) as $index ) {
				foreach ( array( 'csv', 'rows' ) as $kind ) {
					$fs->delete( $this->page_path( $ctx, $cursor, (int) $index, $kind ) );
				}
			}
		}

		$paths = array();
		foreach ( (array) ( $cursor['volumes'] ?? array() ) as $name ) {
			$paths[] = $ctx->work_dir() . basename( (string) $name );
		}

		$file = Pdf_Volumes::package( $ctx, $paths, 'dpma-attestation-' . gmdate( 'Ymd-His', (int) ( $cursor['generated'] ?? time() ) ) );
		if ( $file instanceof \WP_Error ) {
			return Step_Result::fail( $file );
		}
		return Step_Result::done( $file );
	}

	/**
	 * SHA-256 over the CSV header and the CSV page files, in order: the bytes
	 * the CSV export of the same filter hashes (F11-04).
	 *
	 * @param Job_Context         $ctx    Per-tick handle.
	 * @param array<string,mixed> $cursor Cursor.
	 * @return string|null Null when a page file cannot be read.
	 */
	private function checksum( Job_Context $ctx, array $cursor ): ?string {
		$fs = Private_Storage::filesystem();
		if ( null === $fs ) {
			return null;
		}
		$hash = hash_init( 'sha256' );
		hash_update( $hash, $this->export()->csv_header() );
		foreach ( array_keys( (array) ( $cursor['pages'] ?? array() ) ) as $index ) {
			$csv = $fs->get_contents( $this->page_path( $ctx, $cursor, (int) $index, 'csv' ) );
			if ( ! is_string( $csv ) ) {
				return null;
			}
			hash_update( $hash, $csv );
		}
		return hash_final( $hash );
	}

	/**
	 * The rendered table rows [$first, $last) of the export, read from the
	 * page files that hold them.
	 *
	 * @param Job_Context         $ctx    Per-tick handle.
	 * @param array<string,mixed> $cursor Cursor.
	 * @param int                 $first  First row (0-based).
	 * @param int                 $last   One past the last row.
	 * @return string|null Null when a page file cannot be read.
	 */
	private function read_rows( Job_Context $ctx, array $cursor, int $first, int $last ): ?string {
		if ( $last <= $first ) {
			return '';
		}
		$fs = Private_Storage::filesystem();
		if ( null === $fs ) {
			return null;
		}

		$out   = '';
		$start = 0;
		foreach ( (array) ( $cursor['pages'] ?? array() ) as $index => $count ) {
			$end = $start + (int) $count;
			if ( $end > $first && $start < $last ) {
				$html = $fs->get_contents( $this->page_path( $ctx, $cursor, (int) $index, 'rows' ) );
				if ( ! is_string( $html ) ) {
					return null;
				}
				$lines = explode( "\n", rtrim( $html, "\n" ) );
				if ( count( $lines ) !== (int) $count ) {
					return null;
				}
				$from = max( 0, $first - $start );
				$to   = min( (int) $count, $last - $start );
				$out .= implode( "\n", array_slice( $lines, $from, $to - $from ) ) . "\n";
			}
			if ( $end >= $last ) {
				break;
			}
			$start = $end;
		}
		return $out;
	}

	/**
	 * Fixed path of one page file (the same path on a replay of the step).
	 *
	 * @param Job_Context         $ctx    Per-tick handle.
	 * @param array<string,mixed> $cursor Cursor.
	 * @param int                 $index  Page index.
	 * @param string              $kind   'csv' or 'rows'.
	 * @return string
	 */
	private function page_path( Job_Context $ctx, array $cursor, int $index, string $kind ): string {
		$token = (string) preg_replace( '/[^A-Za-z0-9]/', '', (string) ( $cursor['token'] ?? '' ) );
		return $ctx->work_dir() . $token . '-' . ( 'csv' === $kind ? 'csv' : 'rows' ) . '-' . $index . ( 'csv' === $kind ? '.csv' : '.html' );
	}

	/**
	 * Write a page file through `.part`, so a crash never leaves a short file
	 * under the final name.
	 *
	 * @param string $path  Final path.
	 * @param string $bytes Content.
	 * @return bool
	 */
	private function write( string $path, string $bytes ): bool {
		return Private_Storage::put_private( $path, $bytes );
	}

	/**
	 * The job's stored filters.
	 *
	 * @param Job $job Job.
	 * @return array<string,mixed>
	 */
	private function filters( Job $job ): array {
		return (array) ( $job->args['filters'] ?? array() );
	}

	/**
	 * The exporter.
	 *
	 * @return Attestation_Export
	 */
	private function export(): Attestation_Export {
		return $this->export ?? Attestation_Export::instance();
	}

	/**
	 * The PDF renderer.
	 *
	 * @return Dompdf_Renderer
	 */
	private function renderer(): Dompdf_Renderer {
		return $this->renderer ?? new Dompdf_Renderer();
	}
}
