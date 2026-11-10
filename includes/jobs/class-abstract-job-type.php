<?php
/**
 * Defaults for async job types (D-4).
 *
 * @package Dpma
 */

namespace Dpma\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Base class a job type extends: owner-only access, no inline plan, no cleanup.
 */
abstract class Abstract_Job_Type implements Job_Type {

	/**
	 * Plan in the first tick, not in the starting request.
	 *
	 * @return bool
	 */
	public function plan_inline(): bool {
		return false;
	}

	/**
	 * Nothing to undo beyond the work directory, which the pipeline deletes.
	 *
	 * @param Job         $job Job.
	 * @param Job_Context $ctx Per-tick handle.
	 * @return void
	 */
	public function cleanup( Job $job, Job_Context $ctx ): void {
	}

	/**
	 * A light step: a few seconds.
	 *
	 * @return float
	 */
	public function max_step_seconds(): float {
		return 5.0;
	}

	/**
	 * Only the user who started the job, and only while they still hold the
	 * type's capability.
	 *
	 * @param Job $job     Job.
	 * @param int $user_id User asking.
	 * @return bool
	 */
	public function can_access( Job $job, int $user_id ): bool {
		return $user_id > 0 && $job->owner === $user_id && user_can( $user_id, $this->capability() );
	}
}
