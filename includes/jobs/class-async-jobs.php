<?php
/**
 * Shared async job pipeline (D-4): registry, runner, cancel, GC and erasure.
 *
 * @package Dpma
 */

namespace Dpma;

use Dpma\Jobs\Job;
use Dpma\Jobs\Job_Context;
use Dpma\Jobs\Job_Store;
use Dpma\Jobs\Job_Type;
use Dpma\Jobs\Step_Result;

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/class-atomic.php';

/**
 * Runs heavy exports and imports in bounded steps outside the request that
 * started them.
 *
 * A job is started from a request (REST `POST /dpma/v1/jobs`), stored as one
 * option row, and advanced by a self-rescheduling single cron event
 * (`dpma_job_tick`). Each tick holds a lease (Option_Lock), runs steps of the
 * job's type until its time budget runs low, saves the cursor after every
 * step, and reschedules itself. When WP-Cron is disabled or not keeping up,
 * the browser's status poll advances the job inline instead (no loopback).
 *
 * Types are registered by id during `dpma_register_job_types`, which fires on
 * the first type lookup after `init`; the id is what a job stores and a request
 * names, and it is resolved through this in-memory registry only.
 */
final class Async_Jobs {

	/**
	 * Job id prefix reserved for this plugin's own classes. Any other
	 * well-formed prefix belongs to an extension, which names itself.
	 */
	private const OWN_PREFIX = 'dpma';

	/**
	 * Seconds a tick's lease lasts before another runner may take it over.
	 */
	public const LEASE_TTL = 300;

	/**
	 * Consecutive ticks without progress before a job fails.
	 */
	public const MAX_ATTEMPTS = 3;

	/**
	 * Most job starts per user per START_WINDOW seconds.
	 */
	public const START_LIMIT = 10;

	/**
	 * Window of the start rate limit, in seconds.
	 */
	public const START_WINDOW = 600;

	/**
	 * Milliseconds a start waits for another start by the same user to finish
	 * its count, validation and save (F-S28-03, F-S42-03). The section is a few
	 * queries, a claim and one write; the inline plan of a type runs in it too.
	 */
	private const START_LOCK_WAIT_MS = 1000;

	/**
	 * Budget of a tick advanced from a status poll, in seconds.
	 */
	public const INLINE_BUDGET = 8.0;

	/**
	 * A heartbeat older than this means cron is not keeping up, so a poll may
	 * advance the job itself.
	 */
	public const INLINE_STALE = 15;

	/**
	 * A step longer than INLINE_BUDGET runs from a poll only when cron is
	 * disabled (or its own event is this overdue) and the heartbeat is older
	 * than this. It is the wait that proves cron is absent; once a poll has run
	 * such a tick (Job::$inline_tick), the next ones follow at INLINE_STALE.
	 */
	public const HEAVY_INLINE_STALE = 60;

	/**
	 * Seconds added to a poll's server-side worst case (the inline budget plus
	 * one whole step) to give the client's per-poll deadline, for network time.
	 */
	public const POLL_DEADLINE_MARGIN = 15;

	/**
	 * The shortest per-poll deadline sent to the client, in milliseconds: the
	 * shared fetch default, so a quick type never gets a shorter one than before.
	 */
	public const POLL_DEADLINE_FLOOR_MS = 60000;

	/**
	 * A queued job never started for this long has stalled.
	 */
	public const STALL_QUEUED = 3600;

	/**
	 * A running job whose heartbeat is this old has stalled.
	 */
	public const STALL_RUNNING = 7200;

	/**
	 * Marker file in a work directory naming the job that owns it ("owner:id"),
	 * so the GC can tell an orphaned directory from a live one.
	 */
	public const MARKER = '.dpma-job';

	/**
	 * Registered types, by id.
	 *
	 * @var array<string, Job_Type>
	 */
	private static array $types = array();

	/**
	 * True only while Free fires `dpma_register_job_types`.
	 *
	 * @var bool
	 */
	private static bool $registering = false;

	/**
	 * Whether `dpma_register_job_types` has fired in this request.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Wire the pipeline: the download handler and REST routes, and erasure of a
	 * deleted user's jobs. The cron callbacks are wired by Cron with the plugin's
	 * other events. Job types are registered on first use ({@see type()}), not
	 * here (P-S36-04): a request that never touches the pipeline instantiates
	 * none of them.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'deleted_user', array( self::class, 'forget_deleted_user' ) );
		Jobs\Jobs_Rest::boot();
		Jobs\Job_Status_Page::boot();
	}

	/**
	 * Fire `dpma_register_job_types` (once per request; a later call does
	 * nothing).
	 *
	 * Called by {@see type()} the first time a type is looked up after `init`.
	 *
	 * @return void
	 */
	public static function run_registration(): void {
		if ( self::$registered ) {
			return;
		}
		self::$registered  = true;
		self::$registering = true;
		try {
			/**
			 * Register async job types with \Dpma\Async_Jobs::register().
			 *
			 * Fires once per request, the first time the pipeline looks a type
			 * up after `init` (not on every request), so a listener must be
			 * attached by `init`: `plugins_loaded` or the `init` action itself.
			 *
			 * @since 1.0.0
			 */
			do_action( 'dpma_register_job_types' );
		} finally {
			self::$registering = false;
		}
	}

	/**
	 * Register a job type. Only during `dpma_register_job_types`; the id must
	 * match `/^([a-z][a-z0-9_]{1,15})\.[a-z0-9_]{3,40}$/`, be new, and carry its
	 * owner's prefix: this plugin's classes use the reserved `dpma.` prefix and an
	 * extension uses its own vendor prefix, never the reserved one.
	 *
	 * @param Job_Type $type Type.
	 * @return bool Whether it was registered.
	 */
	public static function register( Job_Type $type ): bool {
		$id    = $type->id();
		$error = '';
		if ( ! self::$registering ) {
			$error = 'job types can only be registered during the dpma_register_job_types action';
		} elseif ( 1 !== preg_match( '/^([a-z][a-z0-9_]{1,15})\.[a-z0-9_]{3,40}$/', $id, $m ) ) {
			$error = 'invalid job type id';
		} elseif ( isset( self::$types[ $id ] ) ) {
			$error = 'duplicate job type id';
		} elseif ( ( self::OWN_PREFIX === $m[1] ) !== str_starts_with( get_class( $type ), 'Dpma\\' ) ) {
			$error = 'a job type id must carry its owner\'s prefix (the reserved dpma prefix for this plugin, the extension\'s own vendor prefix for an extension)';
		}

		if ( '' !== $error ) {
			_doing_it_wrong( __METHOD__, esc_html( sprintf( 'Job type "%s" was not registered: %s.', $id, $error ) ), '1.0.0' );
			return false;
		}

		self::$types[ $id ] = $type;
		return true;
	}

	/**
	 * Why a user may not start another job right now, or null when they may.
	 *
	 * Reads the user's job rows uncached (Job_Store::jobs_for_user()), so under
	 * the start mutex it sees every job a concurrent start has saved.
	 *
	 * @param int $user_id User starting a job.
	 * @param int $now     Current Unix time.
	 * @return \WP_Error|null A 429 refusal, or null.
	 */
	private static function start_limit_error( int $user_id, int $now ): ?\WP_Error {
		$active = 0;
		$recent = 0;
		foreach ( Job_Store::jobs_for_user( $user_id ) as $existing ) {
			$active += $existing->is_terminal() ? 0 : 1;
			$recent += $existing->created > $now - self::START_WINDOW ? 1 : 0;
		}
		if ( $active >= self::max_active() ) {
			return new \WP_Error( 'dpma_job_limit', __( 'You already have the maximum number of background tasks running. Wait for one to finish, or cancel one, and try again.', 'dantian-policy-management' ), array( 'status' => 429 ) );
		}
		if ( $recent >= self::START_LIMIT ) {
			return self::start_rate_limited_error();
		}
		return null;
	}

	/**
	 * The refusal for starting jobs too fast (also given to a start that cannot
	 * take the start mutex: another start by the same user is in progress).
	 *
	 * @return \WP_Error
	 */
	private static function start_rate_limited_error(): \WP_Error {
		return new \WP_Error( 'dpma_job_rate_limited', __( 'Too many background tasks were started in the last few minutes. Please wait a moment and try again.', 'dantian-policy-management' ), array( 'status' => 429 ) );
	}

	/**
	 * How long the client should wait on one status poll of a job of this type,
	 * in milliseconds. A poll may run a whole step inline when cron is not doing
	 * it (maybe_advance_inline()): up to the inline budget plus the type's
	 * declared worst-case step, so the deadline derives from that, not from the
	 * shared 60 s default (F-S14-02).
	 *
	 * @param Job_Type|null $type The job's type (null when it is no longer registered).
	 * @return int Milliseconds.
	 */
	public static function poll_timeout_ms( ?Job_Type $type ): int {
		$step = null === $type ? 0.0 : $type->max_step_seconds();
		return max( self::POLL_DEADLINE_FLOOR_MS, (int) ceil( ( self::INLINE_BUDGET + $step + self::POLL_DEADLINE_MARGIN ) * 1000 ) );
	}

	/**
	 * Fail the stalled jobs among one user's unfinished jobs, so they stop
	 * counting against the active-job cap. Each goes through fail_stalled(),
	 * which takes the job's lease and re-tests the stall, so a job a runner
	 * resumed or finished meanwhile is left alone.
	 *
	 * @param int $user_id User.
	 * @param int $now     Current Unix time.
	 * @return int Jobs failed.
	 */
	private static function reap_stalled_for_user( int $user_id, int $now ): int {
		$reaped = 0;
		foreach ( Job_Store::jobs_for_user( $user_id ) as $existing ) {
			if ( self::is_stalled( $existing, $now ) && self::fail_stalled( $existing ) ) {
				++$reaped;
			}
		}
		return $reaped;
	}

	/**
	 * A registered type by id.
	 *
	 * @param string $id Type id.
	 * @return Job_Type|null
	 */
	public static function type( string $id ): ?Job_Type {
		self::ensure_registered();
		return self::$types[ $id ] ?? null;
	}

	/**
	 * Fire the registration on the first lookup after `init` (P-S36-04).
	 *
	 * A lookup before `init` registers nothing and finds nothing, as before the
	 * types were registered lazily: the listeners attach during `plugins_loaded`,
	 * so firing then could freeze a registry an extension had not joined yet.
	 *
	 * @return void
	 */
	private static function ensure_registered(): void {
		if ( self::$registered || ! did_action( 'init' ) ) {
			return;
		}
		self::run_registration();
	}

	/**
	 * Start a job for a user.
	 *
	 * @param string              $type     Type id.
	 * @param array<string,mixed> $raw_args Untrusted arguments.
	 * @param int                 $user_id  User starting it.
	 * @return Job|\WP_Error
	 */
	public static function start( string $type, array $raw_args, int $user_id ): Job|\WP_Error {
		$job_type = self::type( $type );
		if ( null === $job_type ) {
			return new \WP_Error( 'dpma_job_unknown_type', __( 'That background task is not available.', 'dantian-policy-management' ), array( 'status' => 400 ) );
		}
		if ( $user_id <= 0 || ! user_can( $user_id, $job_type->capability() ) ) {
			return new \WP_Error( 'dpma_job_forbidden', __( 'You are not allowed to start this task.', 'dantian-policy-management' ), array( 'status' => 403 ) );
		}

		// A cheap early refusal; the binding check is repeated under the start
		// mutex just before the save, below.
		$now         = time();
		$limit_error = self::start_limit_error( $user_id, $now );
		// F-S42-01 — a job that stalled still holds one of the user's active slots
		// until the daily sweep reaches it, so a cron that never ran could lock the
		// user out of starting anything. At the cap, fail the user's own stalled
		// jobs (the GC's terminal path) and count again; only a refusal pays for it.
		if ( null !== $limit_error && 'dpma_job_limit' === $limit_error->get_error_code() && self::reap_stalled_for_user( $user_id, $now ) > 0 ) {
			$limit_error = self::start_limit_error( $user_id, $now );
		}
		if ( null !== $limit_error ) {
			return $limit_error;
		}

		// F-0 — the measurement can take seconds, so it runs here, with nothing held.
		// Its answer is read under the mutex, in start_locked().
		Private_Storage::measure_if_unsettled();

		// F-S42-03 — the binding check and everything after it run under the
		// per-user start mutex, validate_args() included. A type may claim
		// something there that cannot be given back (the File Import types take
		// the user's upload), so a refusal on the limits or on the mutex must come
		// before it: the 429 then leaves the upload claimable, as it says. Counted
		// with nothing held, parallel starts all passed the cap before any of them
		// had saved (F-S28-03); only this section is serialised, and only against
		// the same user's other starts.
		$result = null;
		$ran    = Atomic::locked(
			'job_start|' . $user_id,
			static function () use ( $job_type, $type, $raw_args, $user_id, $now, &$result ): void {
				$result = self::start_locked( $job_type, $type, $raw_args, $user_id, $now );
			},
			self::START_LOCK_WAIT_MS
		);
		if ( ! $ran ) {
			return self::start_rate_limited_error();
		}
		if ( ! $result instanceof Job ) {
			return $result ?? self::storage_error();
		}

		self::schedule( $result->id, 0 );
		self::gc( 5 );

		return $result;
	}

	/**
	 * The part of a start that holds the user's start mutex: the binding limit
	 * count, the type's validation (which may claim a resource), the job's
	 * folder and marker, the inline plan and the save.
	 *
	 * Once validate_args() has succeeded, every refusal goes through
	 * abandon_start(), so what the type claimed is given up with the folder.
	 *
	 * @param Job_Type            $job_type Type being started.
	 * @param string              $type     Type id.
	 * @param array<string,mixed> $raw_args Untrusted arguments.
	 * @param int                 $user_id  User starting it.
	 * @param int                 $now      Unix time the start began.
	 * @return Job|\WP_Error The saved job, or the refusal to return as it is.
	 */
	private static function start_locked( Job_Type $job_type, string $type, array $raw_args, int $user_id, int $now ): Job|\WP_Error {
		// Reads the user's rows uncached, so it sees every job a start that held
		// the mutex before this one has saved.
		$limit_error = self::start_limit_error( $user_id, time() );
		if ( null !== $limit_error ) {
			return $limit_error;
		}

		$args = $job_type->validate_args( $raw_args, $user_id );
		if ( $args instanceof \WP_Error ) {
			$data = $args->get_error_data();
			if ( ! is_array( $data ) || ! isset( $data['status'] ) ) {
				$args = new \WP_Error( $args->get_error_code(), $args->get_error_message(), array( 'status' => 400 ) );
			}
			return $args;
		}

		$id        = bin2hex( random_bytes( 16 ) );
		$dir_token = Private_Storage::token( 32 );
		$job       = Job::new_job( $id, $type, $user_id, $args, $dir_token, $now );

		// F-S28-02 — the same predicate that gates status, cancel and the runner,
		// asked before any folder exists, so a type that narrows can_access()
		// beyond its capability() is held to it from the first request.
		if ( ! $job_type->can_access( $job, $user_id ) ) {
			self::abandon_start( $job_type, $job, $dir_token, $now );
			return new \WP_Error( 'dpma_job_forbidden', __( 'You are not allowed to start this task.', 'dantian-policy-management' ), array( 'status' => 403 ) );
		}

		// F-0 — no folder exists yet, so a refusal here writes nothing. Asked only at
		// the start: a job that began keeps its folder when a verdict later expires.
		if ( ! Private_Storage::jobs_may_start() ) {
			self::abandon_start( $job_type, $job, $dir_token, $now );
			return Private_Storage::unsafe_storage_error();
		}

		$dir = Private_Storage::dir( 'jobs/' . $dir_token );
		if ( '' === $dir ) {
			self::abandon_start( $job_type, $job, $dir_token, $now );
			return self::storage_error();
		}
		// F-S38-03 — the marker is the only link from this folder to its job. Without
		// it the orphan sweep would delete a completed job's file as an orphan well
		// before its retention window ends, so a start that cannot write it fails now.
		if ( ! self::write_marker( $dir, $user_id, $id ) ) {
			self::abandon_start( $job_type, $job, $dir_token, $now );
			return self::storage_error();
		}

		try {
			if ( $job_type->plan_inline() ) {
				$job = self::apply_plan( $job, $job_type->plan( $job, self::context( $job, $now + 10.0 ) ) );
			}
			$saved = Job_Store::save_job( $job );
		} catch ( \Throwable $e ) {
			self::log_exception( $job, $e );
			$saved = self::storage_error();
		}
		if ( true !== $saved ) {
			self::abandon_start( $job_type, $job, $dir_token, $now );
			$data = $saved->get_error_data();
			if ( is_array( $data ) && 429 === ( $data['status'] ?? null ) ) {
				return $saved; // A limit refusal keeps its own message.
			}
			return new \WP_Error( $saved->get_error_code(), __( 'The task could not be started.', 'dantian-policy-management' ), array( 'status' => 500 ) );
		}

		return $job;
	}

	/**
	 * Give up a start that failed after validate_args(): let the type undo what
	 * it claimed (cleanup() runs for a job that was never saved), then delete the
	 * job's folder.
	 *
	 * @param Job_Type $job_type  Type of the job.
	 * @param Job      $job       Job that was not saved.
	 * @param string   $dir_token Token of the job's folder.
	 * @param int      $now       Unix time the start began.
	 * @return void
	 */
	private static function abandon_start( Job_Type $job_type, Job $job, string $dir_token, int $now ): void {
		try {
			$job_type->cleanup( $job, self::context( $job, $now + 10.0 ) );
		} catch ( \Throwable $e ) {
			self::log_exception( $job, $e );
		}
		Private_Storage::delete_subdir( 'jobs/' . $dir_token );
	}

	/**
	 * A user's job, or null when it does not exist OR belongs to someone else
	 * (the same answer, so ids cannot be probed).
	 *
	 * @param string $job_id  Job id.
	 * @param int    $user_id User asking.
	 * @return Job|null
	 */
	public static function get_for_user( string $job_id, int $user_id ): ?Job {
		$job = Job_Store::load_job( $user_id, $job_id );
		if ( null !== $job && self::is_expired( $job, time() ) ) {
			// The retention the privacy notice states is enforced here, where every
			// reader (status, cancel, download, the status page) resolves a job,
			// not only by the daily sweep. Only the owner reaches this line: the
			// load above answers null for anyone else, so an id cannot be probed
			// into a deletion.
			self::purge( $job );
			return null;
		}
		return $job;
	}

	/**
	 * Whether a finished job has outlived its retention window.
	 *
	 * @param Job $job Job.
	 * @param int $now Unix time.
	 * @return bool
	 */
	private static function is_expired( Job $job, int $now ): bool {
		return $job->is_terminal() && $job->expires > 0 && $job->expires <= $now;
	}

	/**
	 * A user's unfinished jobs (to resume their progress after a reload),
	 * limited to types the user can still access.
	 *
	 * @param int $user_id User.
	 * @return Job[]
	 */
	public static function active_for_user( int $user_id ): array {
		$out = array();
		foreach ( Job_Store::jobs_for_user( $user_id ) as $job ) {
			$type = self::type( $job->type );
			if ( ! $job->is_terminal() && null !== $type && $type->can_access( $job, $user_id ) ) {
				$out[] = $job;
			}
		}
		return $out;
	}

	/**
	 * Ask for a job to be cancelled. Applied at once when no runner holds the
	 * job; otherwise the running tick stops after its current step.
	 *
	 * @param string $job_id  Job id.
	 * @param int    $user_id User asking.
	 * @return string|\WP_Error 'cancelled', 'cancelling', or an error (404 for a
	 *                          job that is not the user's, 403 once access is lost
	 *                          or the job's type is no longer registered).
	 */
	public static function cancel( string $job_id, int $user_id ): string|\WP_Error {
		$job = self::get_for_user( $job_id, $user_id );
		if ( null === $job ) {
			return self::not_found();
		}
		$type = self::type( $job->type );
		if ( null === $type || ! $type->can_access( $job, $user_id ) ) {
			return new \WP_Error( 'dpma_job_forbidden', __( 'You are not allowed to manage this task.', 'dantian-policy-management' ), array( 'status' => 403 ) );
		}
		if ( Job::CANCELLED === $job->status ) {
			return Job::CANCELLED;
		}
		if ( $job->is_terminal() ) {
			return new \WP_Error( 'dpma_job_finished', __( 'This task has already finished.', 'dantian-policy-management' ), array( 'status' => 409 ) );
		}

		Job_Store::request_cancel( $job_id );

		$lock  = Job_Store::LOCK_PREFIX . $job_id;
		$token = Option_Lock::acquire( $lock, self::LEASE_TTL );
		if ( null === $token ) {
			return 'cancelling';
		}
		try {
			$current = Job_Store::load_job( $job->owner, $job_id );
			if ( null !== $current && ! $current->is_terminal() ) {
				self::abandon( $current, Job::CANCELLED, null );
			}
		} finally {
			Option_Lock::release( $lock, $token );
		}
		return Job::CANCELLED;
	}

	/**
	 * Cron entry point for `dpma_job_tick`.
	 *
	 * @param mixed $job_id Job id from the event args.
	 * @return void
	 */
	public static function run_tick( $job_id ): void {
		/**
		 * Filters the seconds one cron tick of a background job may run.
		 *
		 * @since 1.0.0
		 *
		 * @param float $budget Seconds (default 20).
		 */
		$budget = (float) apply_filters( 'dpma_job_tick_budget', 20.0 );
		self::tick( is_string( $job_id ) ? $job_id : '', max( 1.0, $budget ) );
	}

	/**
	 * Advance a job by as many steps as fit in $budget seconds.
	 *
	 * @param string $job_id Job id.
	 * @param float  $budget Seconds.
	 * @return void
	 */
	public static function tick( string $job_id, float $budget = 20.0 ): void {
		self::advance( $job_id, $budget, false );
	}

	/**
	 * Advance a job by as many steps as fit in $budget seconds.
	 *
	 * @param string $job_id Job id.
	 * @param float  $budget Seconds.
	 * @param bool   $inline Whether a status poll runs the tick (not cron); stored on
	 *                       the record so the next poll can pace a heavy job.
	 * @return void
	 */
	private static function advance( string $job_id, float $budget, bool $inline ): void {
		if ( ! Job_Store::valid_id( $job_id ) ) {
			return;
		}
		$lock  = Job_Store::LOCK_PREFIX . $job_id;
		$token = Option_Lock::acquire( $lock, self::LEASE_TTL );
		if ( null === $token ) {
			return; // Another runner holds the job.
		}

		$previous_user   = get_current_user_id();
		$switched        = false;
		$locale_switched = false;
		try {
			$job = Job_Store::find_job( $job_id );
			if ( null === $job || $job->is_terminal() ) {
				return;
			}
			$type = self::type( $job->type );
			if ( null === $type ) {
				self::abandon( $job, Job::FAILED, new \WP_Error( 'dpma_job_type_unavailable', '' ) );
				return;
			}

			// The last step may start just inside the budget and run its whole
			// declared length (see another_step_fits()).
			self::prepare_runtime( $budget + $type->max_step_seconds() );
			$started_at = microtime( true );
			$ctx        = self::context( $job, $started_at + $budget );

			// If this process dies, the watchdog resumes the job after the lease lapses.
			self::schedule( $job_id, self::LEASE_TTL + 30 );

			if ( Job_Store::cancel_requested( $job_id ) ) {
				self::abandon( $job, Job::CANCELLED, null, $type, $ctx );
				return;
			}

			// F-S28-02 — the type's own access predicate (owner, capability and any
			// narrowing it adds), the same one status and cancel use.
			$owner = get_userdata( $job->owner );
			if ( ! $owner || ! $type->can_access( $job, $job->owner ) ) {
				self::abandon( $job, Job::FAILED, new \WP_Error( 'dpma_job_forbidden', '' ), $type, $ctx );
				return;
			}
			wp_set_current_user( $job->owner );
			$switched = true;
			// F-S38-04 — the owner's locale as well as their identity, so the error text
			// the step stores and the files it generates match what the same action
			// produces in an interactive request (determine_locale() → the user's locale).
			$locale_switched = switch_to_user_locale( $job->owner );

			// Counted before the step: a step that kills the process still counts.
			$job = $job->with_changes(
				array(
					'status'      => Job::RUNNING,
					'attempts'    => $job->attempts + 1,
					'updated'     => time(),
					'heartbeat'   => time(),
					'inline_tick' => $inline,
				)
			);
			if ( $job->attempts > self::MAX_ATTEMPTS ) {
				self::abandon( $job, Job::FAILED, new \WP_Error( 'dpma_job_failed_repeatedly', '' ), $type, $ctx );
				return;
			}
			if ( true !== Job_Store::save_job( $job, true ) ) {
				return;
			}

			$finished = false;
			while ( true ) {
				$step_started = microtime( true );
				$result       = self::run_step( $job, $type, $ctx );

				if ( Step_Result::PROGRESS === $result->kind ) {
					$job = $job->with_changes(
						array(
							'cursor'    => $result->cursor,
							'done'      => $result->done,
							'label'     => $result->label,
							'attempts'  => 0,
							'planned'   => true,
							'updated'   => time(),
							'heartbeat' => time(),
						)
					);
					if ( true !== Job_Store::save_job( $job, true ) ) {
						return;
					}
					if ( Job_Store::cancel_requested( $job_id ) ) {
						self::abandon( $job, Job::CANCELLED, null, $type, $ctx );
						$finished = true;
						break;
					}
					$token = Option_Lock::refresh( $lock, $token );
					if ( null === $token ) {
						return; // The lease was taken over: stop, and leave the job to its new holder.
					}
					// The lease's age restarts from the refreshed token's whole second.
					$lease_at = (float) time();
					if ( ! self::another_step_fits( $ctx, $type->max_step_seconds(), $budget, microtime( true ) - $step_started, $lease_at ) || self::memory_high() ) {
						break;
					}
					continue;
				}

				if ( Step_Result::DONE === $result->kind ) {
					self::complete( $job, $result );
					$finished = true;
					break;
				}

				if ( Step_Result::RETRY === $result->kind ) {
					$attempts = max( 1, $job->attempts );
					if ( $attempts >= self::MAX_ATTEMPTS ) {
						self::abandon( $job, Job::FAILED, $result->error, $type, $ctx );
					} else {
						$job = $job->with_changes(
							array(
								'attempts'  => $attempts,
								'error'     => self::error_array( $result->error ),
								'updated'   => time(),
								'heartbeat' => time(),
							)
						);
						Job_Store::save_job( $job, true );
						self::schedule( $job_id, 60 * $attempts );
					}
					$finished = true; // The back-off event replaces the watchdog.
					break;
				}

				self::abandon( $job, Job::FAILED, $result->error, $type, $ctx );
				$finished = true;
				break;
			}

			if ( ! $finished ) {
				self::schedule( $job_id, 1 );
			}
		} finally {
			if ( $locale_switched ) {
				restore_previous_locale();
			}
			if ( $switched ) {
				wp_set_current_user( $previous_user );
			}
			if ( null !== $token ) {
				Option_Lock::release( $lock, $token );
			}
		}
	}

	/**
	 * Advance a job from a status poll when cron is not doing it: cron disabled,
	 * or the heartbeat older than INLINE_STALE seconds. A type whose steps run
	 * longer than the inline budget is advanced from a poll only when cron is
	 * not running (disabled, or the job's own tick event is more than
	 * HEAVY_INLINE_STALE seconds overdue) and the heartbeat is older than
	 * HEAVY_INLINE_STALE. Once a poll has run a tick of such a job (cron proved
	 * absent) the wait drops to INLINE_STALE, until a cron tick clears the note.
	 *
	 * @param Job $job Job (non-terminal).
	 * @return bool Whether a tick was run.
	 */
	public static function maybe_advance_inline( Job $job ): bool {
		if ( $job->is_terminal() ) {
			return false;
		}
		$type = self::type( $job->type );
		if ( null === $type ) {
			return false;
		}
		$age           = time() - max( $job->heartbeat, $job->updated );
		$cron_disabled = self::cron_disabled();
		$inline        = $cron_disabled || $age > self::INLINE_STALE;
		// A heavy step (a Dompdf volume) runs from a poll only as the last resort;
		// the tick's time limit then covers the whole step (prepare_runtime()).
		// F-S42-01 — "cron cannot run" is not only the DISABLE_WP_CRON constant: on
		// a site whose loopback is broken the job's own event stays in the past.
		// wp_next_scheduled() reads the autoloaded `cron` option (no query).
		// S60-01 — the long wait only proves cron is absent; after a poll has run a
		// tick (Job::$inline_tick) the following steps keep the ordinary pace. A tick
		// run by cron clears the note, so cron recovering restores the long wait.
		$heavy_wait = $job->inline_tick ? self::INLINE_STALE : self::HEAVY_INLINE_STALE;
		if ( $inline && $type->max_step_seconds() > self::INLINE_BUDGET && ( $age <= $heavy_wait || ! ( $cron_disabled || self::tick_event_overdue( $job, $heavy_wait ) ) ) ) {
			$inline = false;
		}
		if ( ! $inline ) {
			// Left to cron: make sure cron still has an event to run.
			self::rearm_if_lost( $job );
			return false;
		}
		self::advance( $job->id, self::INLINE_BUDGET, true );
		return true;
	}

	/**
	 * Whether the job's pending tick event is more than $wait seconds past due,
	 * i.e. cron is enabled but nobody is running its events. A job with no event
	 * is not overdue (rearm_if_lost() puts one back).
	 *
	 * @param Job $job  Job.
	 * @param int $wait Seconds past due that count as overdue.
	 * @return bool
	 */
	private static function tick_event_overdue( Job $job, int $wait ): bool {
		$next = wp_next_scheduled( 'dpma_job_tick', array( $job->id ) );
		return false !== $next && (int) $next < time() - $wait;
	}

	/**
	 * Put back the tick event of an unfinished job that has none.
	 *
	 * A job has exactly one `dpma_job_tick` event at a time (schedule() clears
	 * before it adds), and `cron` is a single read-modify-write option, so a
	 * concurrent writer can drop it. Without this, a job that cron must run
	 * (cron enabled and a heavy type, or a poll-less tab) would sit at
	 * "Working…" until GC failed it as stalled hours later. A job saved within
	 * the last INLINE_STALE seconds is left alone: its runner is about to
	 * schedule the next event itself.
	 *
	 * @param Job $job Job.
	 * @return bool Whether an event was scheduled.
	 */
	private static function rearm_if_lost( Job $job ): bool {
		if ( $job->is_terminal() || time() - max( $job->heartbeat, $job->updated ) <= self::INLINE_STALE ) {
			return false;
		}
		if ( false !== wp_next_scheduled( 'dpma_job_tick', array( $job->id ) ) ) {
			return false;
		}
		self::schedule( $job->id, 0 );
		return true;
	}

	/**
	 * Whether WP-Cron is disabled on this site (the inline-advance seam).
	 *
	 * @return bool
	 */
	public static function cron_disabled(): bool {
		/**
		 * Filters whether background jobs treat WP-Cron as disabled, so status
		 * polls advance them.
		 *
		 * @since 1.0.0
		 *
		 * @param bool $disabled Default: the DISABLE_WP_CRON constant.
		 */
		return (bool) apply_filters( 'dpma_jobs_cron_disabled', defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON );
	}

	/**
	 * Delete expired jobs, fail stalled ones, and sweep orphaned lease/cancel
	 * rows and work directories. Each pass examines at most $limit items.
	 *
	 * @param int $limit Most items per pass.
	 * @return int Items removed or failed.
	 */
	public static function gc( int $limit = 50 ): int {
		$limit = max( 1, $limit );
		$now   = time();
		$count = 0;

		foreach ( Job_Store::gc_batch( $limit ) as $job ) {
			if ( $job->is_terminal() ) {
				if ( self::is_expired( $job, $now ) ) {
					self::purge( $job );
					++$count;
				}
				continue;
			}
			if ( ! self::is_stalled( $job, $now ) ) {
				self::rearm_if_lost( $job );
			} elseif ( self::fail_stalled( $job ) ) {
				++$count;
			}
		}

		foreach ( Job_Store::aux_rows( $limit ) as $name => $value ) {
			$is_lock = str_starts_with( $name, Job_Store::LOCK_PREFIX );
			$id      = substr( $name, strlen( $is_lock ? Job_Store::LOCK_PREFIX : Job_Store::CANCEL_PREFIX ) );
			if ( null !== Job_Store::find_job( $id ) ) {
				continue;
			}
			if ( $is_lock ) {
				if ( (int) $value > $now - self::LEASE_TTL ) {
					continue; // A live lease (a runner just finishing): leave it to its holder.
				}
				Option_Lock::delete_exact( $name, $value );
			} else {
				Job_Store::clear_cancel( $id );
			}
			++$count;
		}

		$count += self::sweep_orphan_origin_stamps( $limit );

		$count += self::sweep_orphan_dirs( $limit, $now );

		// A site can reach the outside rung after its layout step ran.
		self::retire_uploads_dirs( $limit );

		return $count;
	}

	/**
	 * Clear the job folders left under uploads once the outside root is in use
	 * (F-0). An unfinished job fails, which runs its cleanup and gives its claims
	 * back; a finished one is purged. Nothing is moved: the work is repeatable and
	 * lives a day, and moving a tree under a running tick is the risky path. A tick
	 * racing the delete fails on the missing folder and cannot recreate it.
	 *
	 * @since 1.0.0
	 *
	 * @param int $limit Most folders examined.
	 * @return bool True when no folder is left, also when there is nothing to do.
	 */
	public static function retire_uploads_dirs( int $limit ): bool {
		if ( '' === Private_Storage::outside_parent() || null === Private_Storage::filesystem() ) {
			return true;
		}

		$limit = max( 1, $limit );
		$dirs  = Private_Storage::uploads_child_dirs( 'jobs', $limit + 1 );
		$done  = count( $dirs ) <= $limit;

		foreach ( array_slice( array_keys( $dirs ), 0, $limit ) as $dir_token ) {
			$dir_token = (string) $dir_token; // A numeric-looking name comes back as an int key.
			$done      = self::retire_uploads_dir( $dir_token ) && $done;
		}
		return $done;
	}

	/**
	 * End the job of one uploads folder, then delete the folder.
	 *
	 * @param string $dir_token Folder name.
	 * @return bool False when the folder stays for a later pass.
	 */
	private static function retire_uploads_dir( string $dir_token ): bool {
		$parts = explode( ':', self::read_marker( Private_Storage::base_dir() . 'jobs/' . $dir_token . '/' ) );
		$job   = 2 === count( $parts ) ? Job_Store::load_job( (int) $parts[0], (string) $parts[1] ) : null;
		if ( null !== $job && $job->dir === $dir_token && ! self::end_retired_job( $job ) ) {
			return false;
		}
		return Private_Storage::delete_uploads_subdir( 'jobs/' . $dir_token );
	}

	/**
	 * End a job whose folder is being retired, under its lease: a runner holding the
	 * job finishes its tick and the job is ended on a later pass.
	 *
	 * @param Job $seen The job as read from its marker.
	 * @return bool False when a runner holds it.
	 */
	private static function end_retired_job( Job $seen ): bool {
		$lock  = Job_Store::LOCK_PREFIX . $seen->id;
		$token = Option_Lock::acquire( $lock, self::LEASE_TTL );
		if ( null === $token ) {
			return false;
		}
		try {
			$job = Job_Store::load_job( $seen->owner, $seen->id );
			if ( null === $job ) {
				return true;
			}
			if ( $job->is_terminal() ) {
				self::purge( $job );
			} else {
				self::abandon( $job, Job::FAILED, new \WP_Error( 'dpma_job_storage_moved', '' ) );
			}
			return true;
		} finally {
			Option_Lock::release( $lock, $token );
		}
	}

	/**
	 * Delete work folders no job claims. Examines at most $limit folders per pass
	 * and resumes after the last one it examined (Job_Store::DIR_GC_CURSOR), so
	 * live folders that sort first cannot use the budget every pass and leave a
	 * later orphan, which may hold identifying attestation pages, unswept.
	 *
	 * @param int $limit Most folders examined.
	 * @param int $now   Unix time.
	 * @return int Folders deleted.
	 */
	private static function sweep_orphan_dirs( int $limit, int $now ): int {
		// F-S38-03 — an unavailable filesystem cannot read a marker, so it cannot tell
		// an orphan from a live job's folder: delete nothing and try again next pass.
		if ( null === Private_Storage::filesystem() ) {
			return 0;
		}

		$count  = 0;
		$cursor = get_option( Job_Store::DIR_GC_CURSOR, '' );
		$after  = is_string( $cursor ) && 1 === preg_match( '/^[A-Za-z0-9]+$/', $cursor ) ? $cursor : '';
		$dirs   = Private_Storage::child_dirs( 'jobs', $limit, $after );

		// A short batch reached the end: the next sweep starts from the top.
		$next = count( $dirs ) < $limit ? '' : (string) array_key_last( $dirs );
		if ( $next !== $after ) {
			update_option( Job_Store::DIR_GC_CURSOR, $next, false );
		}

		foreach ( $dirs as $dir_token => $mtime ) {
			$dir_token = (string) $dir_token; // A numeric-looking name comes back as an int key.
			if ( $mtime > $now - self::STALL_QUEUED * 2 ) {
				continue;
			}
			$marker = self::read_marker( Private_Storage::path_for( 'jobs/' . $dir_token ) . '/' );
			$parts  = explode( ':', $marker );
			$owner  = (int) ( $parts[0] ?? 0 );
			$job    = 2 === count( $parts ) ? Job_Store::load_job( $owner, (string) $parts[1] ) : null;
			if ( null !== $job && $job->dir === $dir_token ) {
				continue;
			}
			Private_Storage::delete_subdir( 'jobs/' . $dir_token );
			++$count;
		}

		return $count;
	}

	/**
	 * Daily cron entry point for `dpma_jobs_gc`.
	 *
	 * @return void
	 */
	public static function gc_daily(): void {
		self::gc( 50 );

		// Uploads is only usable while it is measured refusing, so that measurement
		// is kept current. Outside the web root nothing here depends on it.
		if ( '' === Private_Storage::outside_parent() ) {
			Private_Storage::refresh_storage_verdict();
		}
	}

	/**
	 * The nonce'd admin-post download URL of a complete job's file ('' when
	 * there is no file to download, or its retention window has passed).
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	public static function download_url( Job $job ): string {
		if ( Job::COMPLETE !== $job->status || empty( $job->file['name'] ) || self::is_expired( $job, time() ) ) {
			return '';
		}
		return add_query_arg(
			array(
				'action'   => Jobs\Jobs_Rest::DOWNLOAD_ACTION,
				'job'      => $job->id,
				'_wpnonce' => wp_create_nonce( Jobs\Jobs_Rest::DOWNLOAD_ACTION . '_' . $job->id ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The URL of a job's server-rendered status page, where a form submitted
	 * without JavaScript redirects after starting its job: it shows progress,
	 * advances the job when cron does not, refreshes itself while the job
	 * runs, offers Cancel, and the download once complete. Only the job's
	 * owner can open it (404 for anyone else).
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id Job id.
	 * @return string
	 */
	public static function status_url( string $job_id ): string {
		return Jobs\Job_Status_Page::url( $job_id );
	}

	/**
	 * Absolute path of a complete job's output file ('' when none).
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	public static function file_path( Job $job ): string {
		$name = (string) ( $job->file['name'] ?? '' );
		if ( '' === $name || '' === $job->dir || 1 !== preg_match( '/^[A-Za-z0-9]+(\.[a-z0-9]{1,8})?$/', $name ) || 1 !== preg_match( '/^[A-Za-z0-9]+$/', $job->dir ) ) {
			return '';
		}
		return Private_Storage::path_for( 'jobs/' . $job->dir . '/' . $name );
	}

	/**
	 * The message to show for a failed job, translated for the current user
	 * where the pipeline owns the error code.
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	public static function error_message( Job $job ): string {
		switch ( (string) ( $job->error['code'] ?? '' ) ) {
			case '':
				return '';
			case 'dpma_job_type_unavailable':
				return __( 'This task can no longer run because the feature that started it is not active.', 'dantian-policy-management' );
			case 'dpma_job_forbidden':
				return __( 'This task stopped because the person who started it is no longer allowed to run it.', 'dantian-policy-management' );
			case 'dpma_job_stalled':
				return __( 'This task stopped making progress and was abandoned. Please start it again.', 'dantian-policy-management' );
			case 'dpma_job_failed_repeatedly':
			case 'dpma_job_exception':
				return __( 'This task failed repeatedly and was stopped. Please try again; if it keeps failing, check the site\'s error log.', 'dantian-policy-management' );
			case 'dpma_job_output_missing':
				return __( 'The task finished but its file could not be saved.', 'dantian-policy-management' );
			case 'dpma_job_storage_moved':
				return __( 'An update moved this task\'s storage. Please start it again.', 'dantian-policy-management' );
			case 'dpma_job_storage_unavailable':
				return __( 'The task could not continue because its private storage folder was unavailable. Please try again.', 'dantian-policy-management' );
		}
		$message = (string) ( $job->error['message'] ?? '' );
		return '' !== $message ? $message : __( 'The task failed.', 'dantian-policy-management' );
	}

	/**
	 * Delete every job a user started, with its files (erasure and `deleted_user`).
	 *
	 * Core erasure keeps the account, so a queued or running job of theirs would
	 * otherwise still run. purge() clears its tick, and a tick already running
	 * cannot bring it back: the runner's save_job( …, true ) refuses a row that is
	 * gone and stops there.
	 *
	 * @param int|string $user_id User.
	 * @return int Jobs deleted.
	 */
	public static function erase_user( $user_id ): int {
		$user_id = (int) $user_id;
		if ( $user_id <= 0 ) {
			return 0;
		}

		$count = 0;
		foreach ( Job_Store::all_jobs() as $job ) {
			if ( $job->owner === $user_id ) {
				self::purge( $job );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * `deleted_user` callback: a deleted account's jobs and files go with it.
	 *
	 * @param int|string $user_id Deleted user.
	 * @return void
	 */
	public static function forget_deleted_user( $user_id ): void {
		self::erase_user( $user_id );
	}

	/**
	 * Delete the work directories of a user's jobs, keeping the records (the
	 * `async_job_files` eraser; the records' eraser runs after it).
	 *
	 * @param int $user_id User.
	 * @return int Directories deleted.
	 */
	public static function erase_user_files( int $user_id ): int {
		$count = 0;
		foreach ( Job_Store::jobs_for_user( $user_id ) as $job ) {
			$dir = '' === $job->dir ? '' : Private_Storage::path_for( 'jobs/' . $job->dir );
			if ( '' === $dir || ! is_dir( $dir ) ) {
				continue;
			}
			if ( Private_Storage::delete_subdir( 'jobs/' . $job->dir ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Most unfinished jobs one user may have.
	 *
	 * @return int
	 */
	public static function max_active(): int {
		/**
		 * Filters how many unfinished background jobs one user may have.
		 *
		 * @since 1.0.0
		 *
		 * @param int $max Default 3.
		 */
		return max( 1, (int) apply_filters( 'dpma_jobs_max_active', 3 ) );
	}

	/**
	 * Seconds a finished job (and its file) is kept.
	 *
	 * The ceiling is the retention the privacy registry declares for the job store
	 * (and so the period the privacy-policy text promises): the filter can shorten
	 * the period, never extend it (PV-F-S47-01).
	 *
	 * @return int
	 */
	public static function ttl(): int {
		$ceiling = (int) Privacy_Registry::STORES['async_jobs']['retention']['ttl'];

		/**
		 * Filters how long a finished background job and its file are kept.
		 *
		 * The period can be shortened, not lengthened: a value above the
		 * retention the privacy-policy text states (one day) is reduced to it.
		 * Values below five minutes are raised to five minutes.
		 *
		 * @since 1.0.0
		 *
		 * @param int $ttl Seconds (default one day, the maximum).
		 */
		return min( $ceiling, max( 300, (int) apply_filters( 'dpma_job_ttl', $ceiling ) ) );
	}

	/**
	 * Reset the registry (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$types       = array();
		self::$registering = false;
		self::$registered  = false;
	}

	/**
	 * (Re)schedule a job's tick. Clear-then-schedule, because core drops an
	 * identical event scheduled within ten minutes of an existing one.
	 *
	 * @param string $job_id Job id.
	 * @param int    $delay  Seconds from now.
	 * @return void
	 */
	private static function schedule( string $job_id, int $delay ): void {
		wp_clear_scheduled_hook( 'dpma_job_tick', array( $job_id ) );
		wp_schedule_single_event( time() + max( 0, $delay ), 'dpma_job_tick', array( $job_id ) );
	}

	/**
	 * Whether a tick may start another step.
	 *
	 * Hard bound: a step never starts unless its declared maximum fits inside
	 * the lease that was just renewed, so no step can outlive the lease and run
	 * alongside a runner that took the job over.
	 *
	 * Budget: a type whose declared step fits the budget is held to it (the
	 * tick stops while a whole worst-case step still fits). A type whose
	 * declared step is longer than the whole budget (a Dompdf volume against
	 * the 20 s cron default) could never fit a second step that way, so all its
	 * steps, quick ones included, would cost a tick each. Its next step is
	 * estimated by the one it just ran instead: quick steps share a tick, and a
	 * heavy step that used the budget ends it. The tick's time limit covers the
	 * budget plus one whole declared step (prepare_runtime() in tick()).
	 *
	 * @param Job_Context $ctx      Per-tick handle (budget deadline).
	 * @param float       $max_step The type's declared longest step, in seconds.
	 * @param float       $budget   The tick's budget, in seconds.
	 * @param float       $elapsed  Seconds the step just run took.
	 * @param float       $lease_at Unix time the lease was last renewed.
	 * @return bool
	 */
	private static function another_step_fits( Job_Context $ctx, float $max_step, float $budget, float $elapsed, float $lease_at ): bool {
		$lease_left = self::LEASE_TTL - ( microtime( true ) - $lease_at );
		if ( $max_step >= $lease_left ) {
			return false;
		}
		$estimate = $max_step < $budget ? max( $elapsed, $max_step ) : $elapsed;
		return $ctx->time_left() >= $estimate;
	}

	/**
	 * Run one step (or the plan, as step 0), turning a throw into a retry.
	 *
	 * @param Job         $job  Job.
	 * @param Job_Type    $type Type.
	 * @param Job_Context $ctx  Context.
	 * @return Step_Result
	 */
	private static function run_step( Job &$job, Job_Type $type, Job_Context $ctx ): Step_Result {
		// P-S30-04 — "private storage is available" is enforced once, here, for plan() and
		// every step() of every job type. start() checks it, but storage can vanish between
		// ticks; with no work directory a type would build its output paths relative to the
		// process's working directory. A storage outage is transient, so the tick retries.
		if ( '' === $ctx->work_dir() ) {
			return Step_Result::retry( new \WP_Error( 'dpma_job_storage_unavailable', '' ) );
		}

		try {
			if ( ! $job->planned ) {
				$job = self::apply_plan( $job, $type->plan( $job, $ctx ) );
				return Step_Result::progress( $job->cursor, $job->done, $job->label );
			}
			return $type->step( $job, $ctx );
		} catch ( \Throwable $e ) {
			self::log_exception( $job, $e );
			// The stored message is empty on purpose: error_message() maps the code to translated text, and the exception detail goes to Event_Log.
			return Step_Result::retry( new \WP_Error( 'dpma_job_exception', '' ) );
		}
	}

	/**
	 * Store a plan's cursor and total on the job.
	 *
	 * @param Job                 $job  Job.
	 * @param array<string,mixed> $plan {cursor, total}.
	 * @return Job
	 */
	private static function apply_plan( Job $job, array $plan ): Job {
		return $job->with_changes(
			array(
				'cursor'  => (array) ( $plan['cursor'] ?? array() ),
				'total'   => max( 0, (int) ( $plan['total'] ?? 0 ) ),
				'planned' => true,
			)
		);
	}

	/**
	 * Mark a job complete, recording its output file.
	 *
	 * @param Job         $job    Job.
	 * @param Step_Result $result The done result.
	 * @return void
	 */
	private static function complete( Job $job, Step_Result $result ): void {
		$file = array();
		if ( array() !== $result->file ) {
			$file = self::describe_file( $job, $result->file );
			if ( array() === $file ) {
				self::abandon( $job, Job::FAILED, new \WP_Error( 'dpma_job_output_missing', '' ), self::type( $job->type ) );
				return;
			}
		}
		$now = time();
		$job = $job->with_changes(
			array(
				'status'    => Job::COMPLETE,
				'done'      => max( $job->done, $job->total ),
				'attempts'  => 0,
				'error'     => array(),
				'file'      => $file,
				'result'    => $result->result,
				'updated'   => $now,
				'heartbeat' => $now,
				'finished'  => $now,
				'expires'   => $now + self::ttl(),
			)
		);
		if ( true === Job_Store::save_job( $job, true ) ) {
			wp_clear_scheduled_hook( 'dpma_job_tick', array( $job->id ) );
			Job_Store::clear_cancel( $job->id );
		}
	}

	/**
	 * Metadata of an output file a type wrote, or [] when the file is not a
	 * real file directly inside the job's work directory.
	 *
	 * @param Job                 $job  Job.
	 * @param array<string,mixed> $file {path, display_name, mime?}.
	 * @return array<string,mixed>
	 */
	private static function describe_file( Job $job, array $file ): array {
		$dir  = Private_Storage::path_for( 'jobs/' . $job->dir );
		$path = (string) ( $file['path'] ?? '' );
		if ( '' === $dir || '' === $path || ! is_file( $path ) ) {
			return array();
		}
		$dir_real  = realpath( $dir );
		$file_real = realpath( $path );
		if ( false === $dir_real || false === $file_real || wp_normalize_path( dirname( $file_real ) ) !== wp_normalize_path( $dir_real ) ) {
			return array();
		}
		$display = sanitize_file_name( (string) ( $file['display_name'] ?? '' ) );
		return array(
			'dir_token'    => $job->dir,
			'name'         => basename( $file_real ),
			'display_name' => '' !== $display ? $display : basename( $file_real ),
			'mime'         => sanitize_mime_type( (string) ( $file['mime'] ?? '' ) ),
			'bytes'        => (int) filesize( $file_real ),
			'sha256'       => (string) hash_file( 'sha256', $file_real ),
		);
	}

	/**
	 * End a job as failed or cancelled: the type's cleanup, the work directory,
	 * the pending events and the cancel flag go; the record stays until its TTL
	 * so the outcome can be read.
	 *
	 * @param Job              $job    Job.
	 * @param string           $status Job::FAILED or Job::CANCELLED.
	 * @param \WP_Error|null   $error  Why (failed).
	 * @param Job_Type|null    $type   Type, when known (its cleanup runs).
	 * @param Job_Context|null $ctx    Context for cleanup.
	 * @return void
	 */
	private static function abandon( Job $job, string $status, ?\WP_Error $error, ?Job_Type $type = null, ?Job_Context $ctx = null ): void {
		$type = $type ?? self::type( $job->type );
		if ( null !== $type ) {
			try {
				$type->cleanup( $job, $ctx ?? self::context( $job, microtime( true ) + 10.0 ) );
			} catch ( \Throwable $e ) {
				self::log_exception( $job, $e );
			}
		}
		if ( '' !== $job->dir ) {
			Private_Storage::delete_subdir( 'jobs/' . $job->dir );
		}

		$now = time();
		Job_Store::save_job(
			$job->with_changes(
				array(
					'status'    => $status,
					'error'     => null === $error ? array() : self::error_array( $error ),
					'file'      => array(),
					'updated'   => $now,
					'heartbeat' => $now,
					'finished'  => $now,
					'expires'   => $now + self::ttl(),
				)
			),
			true
		);
		wp_clear_scheduled_hook( 'dpma_job_tick', array( $job->id ) );
		Job_Store::clear_cancel( $job->id );
	}

	/**
	 * Whether an unfinished job has stalled: queued and never started for
	 * STALL_QUEUED seconds, or no runner heartbeat for STALL_RUNNING seconds.
	 *
	 * @param Job $job Job.
	 * @param int $now Unix time.
	 * @return bool
	 */
	private static function is_stalled( Job $job, int $now ): bool {
		if ( $job->is_terminal() ) {
			return false;
		}
		$never_started = Job::QUEUED === $job->status && 0 === $job->attempts && $job->created < $now - self::STALL_QUEUED;
		return $never_started || $job->heartbeat < $now - self::STALL_RUNNING;
	}

	/**
	 * Fail a stalled job under its lease (skipped while a runner holds it).
	 * The record is read again under the lease and the stall re-tested, so a
	 * runner that finished or resumed the job after GC's batch read keeps its
	 * outcome. The job ends through abandon(), so its work folder goes now; the
	 * record, with its error, stays until the TTL.
	 *
	 * @param Job $seen The job as GC's batch read it (before the lease).
	 * @return bool Whether it was failed.
	 */
	private static function fail_stalled( Job $seen ): bool {
		$lock  = Job_Store::LOCK_PREFIX . $seen->id;
		$token = Option_Lock::acquire( $lock, self::LEASE_TTL );
		if ( null === $token ) {
			return false;
		}
		try {
			$now = time();
			$job = Job_Store::load_job( $seen->owner, $seen->id );
			if ( null === $job || ! self::is_stalled( $job, $now ) ) {
				return false;
			}
			// The one terminal path: the type's cleanup, the work folder (partial
			// output, never downloadable), the pending event and the cancel flag.
			// The error is on the record, so it stays readable until the TTL.
			self::abandon( $job, Job::FAILED, new \WP_Error( 'dpma_job_stalled', '' ) );
			return true;
		} finally {
			Option_Lock::release( $lock, $token );
		}
	}

	/**
	 * Remove a job entirely: events, record, flags and files.
	 *
	 * @param Job $job Job.
	 * @return void
	 */
	public static function purge( Job $job ): void {
		wp_clear_scheduled_hook( 'dpma_job_tick', array( $job->id ) );
		Job_Store::delete_job( $job );
		if ( '' !== $job->dir ) {
			Private_Storage::delete_subdir( 'jobs/' . $job->dir );
		}
		self::purge_origin_stamps( $job->id );
	}

	/**
	 * Delete replay stamps whose job no longer exists: those written before the
	 * purge deleted them with the job. Examines at most $limit stamps per pass,
	 * resuming from a stored position. A stamp that is not `{job id}:…` is left alone.
	 *
	 * @param int $limit Most stamps examined.
	 * @return int Stamps deleted.
	 */
	private static function sweep_orphan_origin_stamps( int $limit ): int {
		$known   = array();
		$removed = 0;
		foreach ( Job_Store::origin_stamp_batch( $limit ) as $mid => $value ) {
			$job_id = strstr( $value, ':', true );
			if ( false === $job_id || ! Job_Store::valid_id( $job_id ) ) {
				continue;
			}
			if ( ! isset( $known[ $job_id ] ) ) {
				$known[ $job_id ] = null !== Job_Store::find_job( $job_id );
			}
			if ( ! $known[ $job_id ] && delete_metadata_by_mid( 'post', $mid ) ) {
				++$removed;
			}
		}
		return $removed;
	}

	/**
	 * Delete the replay stamps (`_dpma_job_origin`) a purged job left on its
	 * drafts. A terminal job runs no more steps, so nothing reads them again, and
	 * leaving them makes every later job's replay lookup filter across all of them.
	 *
	 * @param string $job_id Job id.
	 * @return void
	 */
	private static function purge_origin_stamps( string $job_id ): void {
		$batch = 500;
		$more  = true;
		while ( $more ) {
			$ids     = Job_Store::origin_stamp_ids( $job_id, $batch );
			$removed = Job_Store::delete_origin_stamps( $ids );
			// Another pass only when this one was full and removed something, so a row
			// that will not delete cannot loop.
			$more = $removed > 0 && count( $ids ) === $batch;
		}
	}

	/**
	 * The per-tick context of a job.
	 *
	 * @param Job   $job      Job.
	 * @param float $deadline microtime(true) deadline.
	 * @return Job_Context
	 */
	private static function context( Job $job, float $deadline ): Job_Context {
		$dir = Private_Storage::path_for( 'jobs/' . $job->dir );
		return new Job_Context( '' === $dir ? '' : $dir . '/', $deadline );
	}

	/**
	 * Raise memory, survive a closed connection, and extend the time limit.
	 *
	 * @param float $budget Seconds the tick may run (at least one whole step).
	 * @return void
	 */
	private static function prepare_runtime( float $budget ): void {
		wp_raise_memory_limit( 'admin' );
		ignore_user_abort( true );
		self::set_time_limit( (int) ceil( $budget ) + 30 );
	}

	/**
	 * Call set_time_limit() where it is available and not disabled.
	 *
	 * @param int $seconds Seconds.
	 * @return void
	 */
	private static function set_time_limit( int $seconds ): void {
		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		if ( function_exists( 'set_time_limit' ) && ! in_array( 'set_time_limit', $disabled, true ) ) {
			set_time_limit( $seconds ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- A background job tick needs its declared budget; guarded for hosts that disable it.
		}
	}

	/**
	 * Whether the process is above 80% of its memory limit.
	 *
	 * Reads the memory in use, not the memory the allocator is holding: held
	 * bytes do not fall after a collection, so the guard would never see the room
	 * a volume's collection gave back. Garbage not yet collected still counts as in use.
	 *
	 * @return bool
	 */
	private static function memory_high(): bool {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		return $limit > 0 && memory_get_usage() > 0.8 * $limit;
	}

	/**
	 * Write the work directory's owner marker.
	 *
	 * @param string $dir     Work directory, trailing slash.
	 * @param int    $user_id Owner.
	 * @param string $id      Job id.
	 * @return bool True when the marker was written.
	 */
	private static function write_marker( string $dir, int $user_id, string $id ): bool {
		$fs = Private_Storage::filesystem();
		if ( null === $fs ) {
			return false;
		}
		return (bool) $fs->put_contents( $dir . self::MARKER, $user_id . ':' . $id, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
	}

	/**
	 * The owner marker of a work directory ('' when absent).
	 *
	 * @param string $dir Work directory, trailing slash.
	 * @return string
	 */
	private static function read_marker( string $dir ): string {
		$fs = Private_Storage::filesystem();
		if ( null === $fs || ! $fs->exists( $dir . self::MARKER ) ) {
			return '';
		}
		return (string) $fs->get_contents( $dir . self::MARKER );
	}

	/**
	 * Log a step exception to the event log.
	 *
	 * The message is not logged: it is third-party or I/O text (Dompdf, wpdb, the
	 * filesystem) that can carry a name, an address or a path, and the log is a
	 * retained store. What is kept is enough to triage and to match a repeat: the
	 * class, the code, the throw site's file name and line, and a short digest of
	 * the message.
	 *
	 * @param Job        $job Job.
	 * @param \Throwable $e   Exception.
	 * @return void
	 */
	private static function log_exception( Job $job, \Throwable $e ): void {
		Event_Log::error(
			'job_step_exception',
			array(
				'job_id'    => $job->id,
				'job_type'  => $job->type,
				'exception' => get_class( $e ),
				'code'      => $e->getCode(),
				'at'        => basename( $e->getFile() ) . ':' . $e->getLine(),
				'digest'    => substr( hash( 'sha256', $e->getMessage() ), 0, 12 ),
			)
		);
	}

	/**
	 * A WP_Error as the stored {code, message}.
	 *
	 * @param \WP_Error|null $error Error.
	 * @return array<string,string>
	 */
	private static function error_array( ?\WP_Error $error ): array {
		if ( null === $error ) {
			return array();
		}
		return array(
			'code'    => (string) $error->get_error_code(),
			'message' => (string) $error->get_error_message(),
		);
	}

	/**
	 * The 404 every per-id lookup returns for "missing" and "not yours" alike.
	 *
	 * @return \WP_Error
	 */
	public static function not_found(): \WP_Error {
		return new \WP_Error( 'dpma_job_not_found', __( 'That task was not found.', 'dantian-policy-management' ), array( 'status' => 404 ) );
	}

	/**
	 * The error for a work directory that could not be created or saved.
	 *
	 * @return \WP_Error
	 */
	private static function storage_error(): \WP_Error {
		return new \WP_Error( 'dpma_job_storage', __( 'The task could not be started because its private storage folder could not be created.', 'dantian-policy-management' ), array( 'status' => 500 ) );
	}
}
