<?php
/**
 * File Import commit as a background job (D-4, PF-F27-1).
 *
 * @package Dpma
 */

namespace Dpma\Jobs;

use Dpma\File_Import;
use Dpma\Private_Storage;

defined( 'ABSPATH' ) || exit;

/**
 * `dpma.file_import_commit` — turns a File Import preview into draft documents
 * in bounded steps instead of one admin-post request.
 *
 * Start: claims the user's preview (the same delete_transient() claim as the
 * synchronous commit) and lists its files in a manifest. Plan (in the starting
 * request): moves the preview's sandbox into the job's private work directory.
 * Steps: up to FILES_PER_STEP files each, read from their dry-run sidecars,
 * each draft stamped with `_dpma_job_origin = "{job id}:{unit}"`; a step re-run
 * after a crash finds those in one query and skips them, so no file is imported
 * twice. Rows are kept per unit in a results file in the work directory (the
 * job record stays small). Last step: hands the result to the File Import tab
 * exactly as the synchronous commit does, and removes the imported files.
 */
final class File_Import_Commit_Job extends Abstract_Job_Type {

	/**
	 * Files imported per step.
	 */
	public const FILES_PER_STEP = 10;

	/**
	 * Work-directory folder holding the moved preview files.
	 */
	private const FILES_DIR = 'files';

	/**
	 * Work-directory file holding the result rows, by unit.
	 */
	private const RESULTS_FILE = 'results.json';

	/**
	 * Type id.
	 *
	 * @return string
	 */
	public function id(): string {
		return File_Import::COMMIT_JOB_TYPE;
	}

	/**
	 * The importer's tool capability; can_access() and every step add the rest
	 * of the importer's rights (upload_files, creating documents).
	 *
	 * @return string
	 */
	public function capability(): string {
		return 'dpma_manage_settings';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public function label(): string {
		return __( 'File import', 'dantian-policy-management' );
	}

	/**
	 * Owner only, and only while they may still run the importer.
	 *
	 * @param Job $job     Job.
	 * @param int $user_id User asking.
	 * @return bool
	 */
	public function can_access( Job $job, int $user_id ): bool {
		return parent::can_access( $job, $user_id ) && File_Import::user_can_import( $user_id );
	}

	/**
	 * Claim the user's preview. The job takes no request input: the preview is
	 * looked up by user.
	 *
	 * @param array<string,mixed> $raw     Request arguments (unused).
	 * @param int                 $user_id User starting the job.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function validate_args( array $raw, int $user_id ): array|\WP_Error {
		if ( ! File_Import::user_can_import( $user_id ) ) {
			return new \WP_Error( 'dpma_job_forbidden', __( 'You do not have permission to perform this action.', 'dantian-policy-management' ), array( 'status' => 403 ) );
		}

		return File_Import::instance()->claim_preview( $user_id );
	}

	/**
	 * Planned in the starting request: moving the sandbox is one rename.
	 *
	 * @return bool
	 */
	public function plan_inline(): bool {
		return true;
	}

	/**
	 * Move the claimed sandbox into the work directory and count its files.
	 *
	 * @param Job         $job Job.
	 * @param Job_Context $ctx Context.
	 * @return array{cursor: array<string,mixed>, total: int}
	 * @throws \RuntimeException When the files cannot be moved or listed.
	 */
	public function plan( Job $job, Job_Context $ctx ): array {
		$dir = $ctx->work_dir();
		if ( '' === $dir || ! File_Import::adopt_sandbox( (string) ( $job->args['sandbox'] ?? '' ), $dir . self::FILES_DIR ) ) {
			throw new \RuntimeException( 'The import files could not be moved into the job folder.' );
		}
		$manifest = File_Import::instance()->import_manifest( $dir . self::FILES_DIR . '/' );
		if ( null === $manifest ) {
			throw new \RuntimeException( 'The import file list could not be read.' );
		}

		return array(
			'cursor' => array( 'next' => 0 ),
			'total'  => count( $manifest['files'] ),
		);
	}

	/**
	 * Import the next batch of files, or finish once every file is done.
	 *
	 * @param Job         $job Job.
	 * @param Job_Context $ctx Context.
	 * @return Step_Result
	 */
	public function step( Job $job, Job_Context $ctx ): Step_Result {
		if ( ! File_Import::user_can_import( $job->owner ) ) {
			return Step_Result::fail( new \WP_Error( 'dpma_job_forbidden', '' ) );
		}

		$importer = File_Import::instance();
		$next     = max( 0, (int) ( $job->cursor['next'] ?? 0 ) );
		$rows     = $this->read_results( $ctx );

		if ( $next >= $job->total ) {
			return $this->finish( $job, $importer, $rows );
		}

		$files_dir = $ctx->work_dir() . self::FILES_DIR . '/';
		$manifest  = $importer->import_manifest( $files_dir );
		if ( null === $manifest ) {
			return Step_Result::fail( new \WP_Error( 'dpma_file_import_files_missing', __( 'The uploaded files for this import are no longer available. Please upload the ZIP file again.', 'dantian-policy-management' ) ) );
		}

		$last    = min( count( $manifest['files'] ), $next + self::FILES_PER_STEP ) - 1;
		$origins = array();
		for ( $unit = $next; $unit <= $last; $unit++ ) {
			$origins[ $unit ] = $job->id . ':' . $unit;
		}
		$existing = File_Import::drafts_by_origin( array_values( $origins ) );
		if ( array() !== $existing ) {
			// F-S50-03 — the replayed units' rows below read each draft's extraction
			// method: load their meta in one query, not one lazy read per draft.
			update_meta_cache( 'post', array_values( $existing ) );
		}

		$todo = array();
		foreach ( $origins as $unit => $origin ) {
			$file = $manifest['files'][ $unit ];
			if ( isset( $existing[ $origin ] ) ) {
				$rows[ $unit ] = $importer->existing_draft_row( $existing[ $origin ], $file['original'] );
				continue;
			}
			$todo[ $unit ] = array(
				'path'     => '' === $file['name'] ? '' : $files_dir . $file['name'],
				'original' => $file['original'],
				'ext'      => $file['ext'],
				'method'   => $file['method'],
				'origin'   => $origin,
			);
		}

		$next = $last + 1;
		if ( array() !== $todo ) {
			$batch = $importer->import_files(
				array(
					'session_id' => $manifest['session_id'],
					'files'      => array_values( $todo ),
					'deadline'   => $ctx->deadline() - 1.0,
				)
			);
			$units = array_keys( $todo );
			foreach ( array_values( $batch['rows'] ) as $i => $row ) {
				$rows[ $units[ $i ] ] = $row;
			}
			if ( $batch['total'] < count( $units ) ) {
				$next = $units[ $batch['total'] ]; // Out of time: resume at the first file not started.
			}
		}

		if ( ! $this->write_results( $ctx, $rows ) ) {
			// The drafts carry their origin, so the retried step re-creates the rows.
			return Step_Result::retry( new \WP_Error( 'dpma_file_import_results', '' ) );
		}

		return Step_Result::progress( array( 'next' => $next ), $next, 'importing' );
	}

	/**
	 * Hand the result to the File Import tab and remove the imported files.
	 *
	 * @param Job                              $job      Job.
	 * @param File_Import                      $importer Importer.
	 * @param array<int, array<string,string>> $rows     Result rows by unit.
	 * @return Step_Result
	 */
	private function finish( Job $job, File_Import $importer, array $rows ): Step_Result {
		$results = $this->results( $job, $rows );
		// PV-F-S48-01 — an erasure deletes the owner's job rows while a step may be in
		// flight. The result is a transient keyed by the user, so one written after the
		// purge would leave personal data nothing erases. The job is checked before the
		// write and again after it: an erasure that lands between the two is caught by
		// the second check, which removes the result it would otherwise have missed.
		$status = $this->store_while_job_exists( $job, $importer, $results ) ?? 'erased';

		if ( '' !== $job->dir ) {
			Private_Storage::delete_subdir( 'jobs/' . $job->dir . '/' . self::FILES_DIR );
		}

		return Step_Result::done(
			null,
			array(
				'status'  => $status,
				'total'   => $results['total'],
				'created' => $results['created_count'],
				'errors'  => $results['error_count'],
			)
		);
	}

	/**
	 * On cancel or failure, show what was imported so far on the File Import
	 * tab, as a partial result. The pipeline then deletes the work directory.
	 *
	 * A start that failed after claiming the preview (F-S43-02) reaches here for
	 * a job that was never saved, with the sandbox still where the claim left it
	 * when the plan did not move it: that is removed too. After a move the path is
	 * gone and this does nothing.
	 *
	 * @param Job         $job Job.
	 * @param Job_Context $ctx Context.
	 * @return void
	 */
	public function cleanup( Job $job, Job_Context $ctx ): void {
		$rows = $this->read_results( $ctx );
		if ( array() !== $rows ) {
			$this->store_while_job_exists( $job, File_Import::instance(), $this->results( $job, $rows ) );
		}
		File_Import::instance()->discard_sandbox( (string) ( $job->args['sandbox'] ?? '' ) );
	}

	/**
	 * Store the result for the File Import tab unless the job's owner was erased.
	 *
	 * The job is checked before the write and again after it. The erasure can land
	 * between the two, and the transient is keyed by the user, so the second check
	 * removes a result nothing else would.
	 *
	 * @param Job                 $job      Job.
	 * @param File_Import         $importer Importer.
	 * @param array<string,mixed> $results  Result as results() returns it.
	 * @return string|null The status, or null when the job no longer exists.
	 */
	private function store_while_job_exists( Job $job, File_Import $importer, array $results ): ?string {
		if ( ! $this->job_exists( $job ) ) {
			return null;
		}
		$status = $importer->store_import_result( $job->owner, $results );
		if ( ! $this->job_exists( $job ) ) {
			$importer->discard_import_result( $job->owner );
			return null;
		}
		return $status;
	}

	/**
	 * Whether the job's record still exists (an erasure of its owner deletes it).
	 *
	 * @phpstan-impure Reads the job table, which another request's erasure changes at any time.
	 *
	 * @param Job $job Job.
	 * @return bool
	 */
	private function job_exists( Job $job ): bool {
		return null !== Job_Store::load_job( $job->owner, $job->id );
	}

	/**
	 * The result in the shape the File Import tab reads (create_drafts()'s).
	 *
	 * @param Job                              $job  Job.
	 * @param array<int, array<string,string>> $rows Result rows by unit.
	 * @return array{total: int, created_count: int, error_count: int, rows: array<int, array<string, string>>, session_id: string}
	 */
	private function results( Job $job, array $rows ): array {
		ksort( $rows );
		$rows     = array_values( $rows );
		$statuses = array_column( $rows, 'status' );
		return array(
			'total'         => count( $rows ),
			'created_count' => count( array_keys( $statuses, 'created', true ) ),
			'error_count'   => count( array_keys( $statuses, 'error', true ) ),
			'rows'          => $rows,
			'session_id'    => (string) ( $job->args['session_id'] ?? '' ),
		);
	}

	/**
	 * Result rows saved so far, by unit.
	 *
	 * @param Job_Context $ctx Context.
	 * @return array<int, array<string,string>>
	 */
	private function read_results( Job_Context $ctx ): array {
		$fs   = Private_Storage::filesystem();
		$file = $ctx->work_dir() . self::RESULTS_FILE;
		if ( null === $fs || '' === $ctx->work_dir() || ! $fs->exists( $file ) ) {
			return array();
		}
		$data = json_decode( (string) $fs->get_contents( $file ), true );
		$rows = array();
		foreach ( is_array( $data ) ? $data : array() as $unit => $row ) {
			if ( is_array( $row ) ) {
				$rows[ (int) $unit ] = array_map( 'strval', array_filter( $row, 'is_scalar' ) );
			}
		}
		return $rows;
	}

	/**
	 * Save the result rows: written to a `.part` file, then renamed over the
	 * previous one.
	 *
	 * @param Job_Context                      $ctx  Context.
	 * @param array<int, array<string,string>> $rows Rows by unit.
	 * @return bool
	 */
	private function write_results( Job_Context $ctx, array $rows ): bool {
		$json = wp_json_encode( (object) $rows );
		if ( '' === $ctx->work_dir() || ! is_string( $json ) ) {
			return false;
		}
		return Private_Storage::put_private( $ctx->work_dir() . self::RESULTS_FILE, $json );
	}
}
