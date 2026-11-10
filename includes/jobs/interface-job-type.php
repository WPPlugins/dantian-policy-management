<?php
/**
 * Async job type contract (D-4).
 *
 * @package Dpma
 */

namespace Dpma\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * A kind of background job the async pipeline can run.
 *
 * A type is registered with \Dpma\Async_Jobs::register() during the
 * `dpma_register_job_types` action (fired once per request, on the first type
 * lookup after `init`, so attach the listener by `init`) and is resolved
 * afterwards by its id string
 * only — class names and callbacks are never stored or accepted from a request.
 * Extend Abstract_Job_Type for the defaults.
 *
 * Idempotency is required of every type: a step may be re-run after a crash
 * between its side effect and the cursor save. Write file output to `*.part`
 * and rename it; stamp `_dpma_job_origin = "{job id}:{unit}"` on anything a
 * step creates and skip a unit whose origin already exists.
 */
interface Job_Type {

	/**
	 * Stable id: `<prefix>.<name>`. This plugin's types use the reserved `dpma.` prefix;
	 * an extension uses its own vendor prefix
	 * (`/^([a-z][a-z0-9_]{1,15})\.[a-z0-9_]{3,40}$/`).
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Capability checked when the job starts and again on every poll, cancel and
	 * download, so a user who loses it loses access to a running job.
	 *
	 * @return string
	 */
	public function capability(): string;

	/**
	 * Translated name, for the UI and notices.
	 *
	 * @return string
	 */
	public function label(): string;

	/**
	 * Validate and sanitise the request arguments. What this returns is the ONLY
	 * thing stored on the job.
	 *
	 * This may claim something that cannot be given back (the File Import types
	 * take the user's pending upload). It runs under the user's start mutex,
	 * after the active-job and rate limits were counted, so a refused start has
	 * claimed nothing. If a later step of the start fails, cleanup() is called
	 * for the job that was never saved and must undo the claim.
	 *
	 * @param array<string,mixed> $raw     Untrusted arguments from the request.
	 * @param int                 $user_id User starting the job.
	 * @return array<string,mixed>|\WP_Error
	 */
	public function validate_args( array $raw, int $user_id ): array|\WP_Error;

	/**
	 * Whether plan() is cheap enough to run inside the starting request. When
	 * false, the plan runs as step 0 of the first tick.
	 *
	 * @return bool
	 */
	public function plan_inline(): bool;

	/**
	 * Work out the job's size and starting point.
	 *
	 * @param Job         $job Job being planned.
	 * @param Job_Context $ctx Per-tick handle.
	 * @return array{cursor: array<string,mixed>, total: int}
	 */
	public function plan( Job $job, Job_Context $ctx ): array;

	/**
	 * Do one bounded unit of work from the job's cursor.
	 *
	 * @param Job         $job Job at its current cursor.
	 * @param Job_Context $ctx Per-tick handle.
	 * @return Step_Result
	 */
	public function step( Job $job, Job_Context $ctx ): Step_Result;

	/**
	 * Undo partial side effects when the job is cancelled, fails or expires, and
	 * what validate_args() claimed when the start fails after it (then for a job
	 * that was never saved). The work directory is deleted by the pipeline
	 * afterwards.
	 *
	 * @param Job         $job Job being abandoned.
	 * @param Job_Context $ctx Per-tick handle.
	 * @return void
	 */
	public function cleanup( Job $job, Job_Context $ctx ): void;

	/**
	 * Upper estimate, in seconds, of one step (it must stay well under the
	 * runner's lease). When it fits the tick's budget the runner stops a tick
	 * while less time than this is left; when it is longer than the whole
	 * budget, the runner estimates each next step by the one just run, so quick
	 * steps still share a tick. A type longer than the inline poll budget is
	 * only advanced from a browser poll when WP-Cron is disabled.
	 *
	 * @return float
	 */
	public function max_step_seconds(): float;

	/**
	 * Whether a user may see, cancel and download this job.
	 *
	 * @param Job $job     Job.
	 * @param int $user_id User asking.
	 * @return bool
	 */
	public function can_access( Job $job, int $user_id ): bool;
}
