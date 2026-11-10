<?php
/**
 * File Import dry run as a background job (F-S34-01).
 *
 * @package Dpma
 */

namespace Dpma\Jobs;

use Dpma\File_Import;
use Dpma\Private_Storage;

defined( 'ABSPATH' ) || exit;

/**
 * `dpma.file_import_analyse` — extracts and inspects an uploaded ZIP in bounded
 * steps instead of inside the upload request.
 *
 * Start: claims the user's pending upload (the archive already stored in its
 * import sandbox by the upload request; nothing comes from the start request).
 * Steps: stream entries from the archive, extracting and inspecting files until
 * the step's deadline (the first file of a step always runs). A record per
 * analysed file or listed skip is kept by ZIP index in a file in the work
 * directory (the job record stays under its size cap, and a step replayed after
 * a crash overwrites the same keys instead of adding twice). Last step: hands
 * the finished preview to the File Import tab exactly as the one-request dry
 * run did, and removes the archive. A stopped job removes the sandbox.
 */
final class File_Import_Analyse_Job extends Abstract_Job_Type {

	/**
	 * Work-directory file holding the records, by ZIP index.
	 */
	private const RECORDS_FILE = 'analysis.json';

	/**
	 * Type id.
	 *
	 * @return string
	 */
	public function id(): string {
		return File_Import::ANALYSE_JOB_TYPE;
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
		return __( 'File import analysis', 'dantian-policy-management' );
	}

	/**
	 * The longest a step can take: one file is always analysed, and a large PDF
	 * is parsed in pure PHP (up to 150 pages of a file of up to 10 MB). Above the
	 * inline budget, so a status poll advances it only when cron is not running.
	 *
	 * @return float
	 */
	public function max_step_seconds(): float {
		return 30.0;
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
	 * Claim the user's pending upload. No request input is used: the upload is
	 * looked up by user, so a client cannot name a sandbox of its own.
	 *
	 * @param array<string,mixed> $raw     Request arguments (ignored).
	 * @param int                 $user_id User starting the job.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function validate_args( array $raw, int $user_id ): array|\WP_Error {
		if ( ! File_Import::user_can_import( $user_id ) ) {
			return new \WP_Error( 'dpma_job_forbidden', __( 'You do not have permission to perform this action.', 'dantian-policy-management' ), array( 'status' => 403 ) );
		}

		return File_Import::instance()->claim_upload( $user_id );
	}

	/**
	 * Planned in the starting request: the entry count was read at upload.
	 *
	 * @return bool
	 */
	public function plan_inline(): bool {
		return true;
	}

	/**
	 * Start at the first entry; progress is counted in ZIP entries.
	 *
	 * @param Job         $job Job.
	 * @param Job_Context $ctx Context.
	 * @return array{cursor: array<string,mixed>, total: int}
	 */
	public function plan( Job $job, Job_Context $ctx ): array {
		return array(
			'cursor' => File_Import::analysis_cursor(),
			'total'  => max( 0, (int) ( $job->args['entries'] ?? 0 ) ),
		);
	}

	/**
	 * Analyse the next entries, or finish once the archive is done.
	 *
	 * @param Job         $job Job.
	 * @param Job_Context $ctx Context.
	 * @return Step_Result
	 */
	public function step( Job $job, Job_Context $ctx ): Step_Result {
		if ( ! File_Import::user_can_import( $job->owner ) ) {
			return Step_Result::fail( new \WP_Error( 'dpma_job_forbidden', '' ) );
		}
		if ( '' === $ctx->work_dir() ) {
			return Step_Result::fail( new \WP_Error( 'dpma_file_import_storage', __( 'Could not prepare temporary import folder.', 'dantian-policy-management' ) ) );
		}

		$importer = File_Import::instance();
		$batch    = $importer->analyse_step(
			(string) ( $job->args['sandbox'] ?? '' ),
			max( 1, (int) ( $job->args['max_files'] ?? 1 ) ),
			$job->cursor,
			$ctx->deadline() - 1.0
		);
		if ( '' !== $batch['fatal'] ) {
			return Step_Result::fail( new \WP_Error( 'dpma_file_import_analyse', $batch['fatal'] ) );
		}

		// Keyed by ZIP index: a step replayed from the same cursor rewrites its keys.
		$records = $this->read_records( $ctx );
		foreach ( $batch['records'] as $index => $record ) {
			$records[ $index ] = $record;
		}
		if ( ! $this->write_records( $ctx, $records ) ) {
			return Step_Result::retry( new \WP_Error( 'dpma_file_import_records', '' ) );
		}

		if ( ! $batch['finished'] ) {
			return Step_Result::progress( $batch['cursor'], $batch['cursor']['next'], 'analysing' );
		}

		$analysis = File_Import::assemble_analysis( $records, $batch['cursor'] );
		if ( array() === $analysis['files'] ) {
			return Step_Result::fail( new \WP_Error( 'dpma_file_import_empty', __( 'The ZIP contained no importable files.', 'dantian-policy-management' ) ) );
		}

		$importer->finish_analysis( $job->owner, $job->args, $analysis );

		return Step_Result::done(
			null,
			array(
				'status' => 'preview_ready',
				'files'  => count( $analysis['files'] ),
			)
		);
	}

	/**
	 * On cancel or failure there is no preview to keep: remove the sandbox with
	 * the archive and what was extracted. (The work directory goes with the job.)
	 *
	 * @param Job         $job Job.
	 * @param Job_Context $ctx Context.
	 * @return void
	 */
	public function cleanup( Job $job, Job_Context $ctx ): void {
		File_Import::instance()->discard_sandbox( (string) ( $job->args['sandbox'] ?? '' ) );
	}

	/**
	 * Records saved so far, by ZIP index.
	 *
	 * @param Job_Context $ctx Context.
	 * @return array<int, array<string,mixed>>
	 */
	private function read_records( Job_Context $ctx ): array {
		$fs   = Private_Storage::filesystem();
		$file = $ctx->work_dir() . self::RECORDS_FILE;
		if ( null === $fs || ! $fs->exists( $file ) ) {
			return array();
		}
		$data    = json_decode( (string) $fs->get_contents( $file ), true );
		$records = array();
		foreach ( is_array( $data ) ? $data : array() as $index => $record ) {
			if ( is_array( $record ) ) {
				$records[ (int) $index ] = $record;
			}
		}
		return $records;
	}

	/**
	 * Save the records: written to a `.part` file, then renamed over the
	 * previous one.
	 *
	 * @param Job_Context                     $ctx     Context.
	 * @param array<int, array<string,mixed>> $records Records by ZIP index.
	 * @return bool
	 */
	private function write_records( Job_Context $ctx, array $records ): bool {
		$json = wp_json_encode( (object) $records );
		if ( ! is_string( $json ) ) {
			return false;
		}
		return Private_Storage::put_private( $ctx->work_dir() . self::RECORDS_FILE, $json );
	}
}
