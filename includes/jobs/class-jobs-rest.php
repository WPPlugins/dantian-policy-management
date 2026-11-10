<?php
/**
 * REST routes, download handler and UI config of the async job pipeline (D-4).
 *
 * @package Dpma
 */

namespace Dpma\Jobs;

use Dpma\Async_Jobs;
use Dpma\Json_Island;
use Dpma\Plugin;
use Dpma\Private_Storage;
use Dpma\Request;

defined( 'ABSPATH' ) || exit;

/**
 * `dpma/v1/jobs` (start, status, cancel, list active) and the admin-post
 * download of a finished job's file.
 *
 * Every per-id route authorises in its permission_callback (can_access_job()),
 * resolving the job with Async_Jobs::get_for_user() for the current user, so
 * another user's job id answers 404 exactly like a missing one; the type's
 * access is re-checked on every request and an unregistered type is refused.
 * No response ever carries a filesystem path or the work directory token.
 */
final class Jobs_Rest {

	/**
	 * REST namespace.
	 */
	public const ROUTE_NS = 'dpma/v1';

	/**
	 * The admin-post action (and nonce action prefix) of the file download.
	 */
	public const DOWNLOAD_ACTION = 'dpma_job_download';

	/**
	 * Id of the runner's JSON config island.
	 */
	public const CONFIG_ID = 'dpma-job-runner-config';

	/**
	 * Whether the config island was printed this request.
	 *
	 * @var bool
	 */
	private static bool $config_printed = false;

	/**
	 * F-S50-01 — the job each per-id request's permission_callback resolved and
	 * authorised, handed to the handler of the same request object so it is not
	 * read (forced fresh) and authorised a second time.
	 *
	 * Keyed on the request object, so the entry cannot outlive it and another
	 * request never sees it. {@see own_job()} consumes it.
	 *
	 * @var \WeakMap<\WP_REST_Request, Job>|null
	 */
	private static ?\WeakMap $resolved = null;

	/**
	 * Hook the routes and the download handler.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
		// Logged-in only: no admin_post_nopriv_ handler.
		add_action( 'admin_post_' . self::DOWNLOAD_ACTION, array( self::class, 'handle_download' ) );
	}

	/**
	 * Register the routes.
	 *
	 * @return void
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::ROUTE_NS,
			'/jobs',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( self::class, 'start_job' ),
					'permission_callback' => array( self::class, 'can_start' ),
					'args'                => array(
						'type' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
						),
						'args' => array(
							'type'    => 'object',
							'default' => array(),
						),
					),
				),
				array(
					'methods'             => 'GET',
					'callback'            => array( self::class, 'list_jobs' ),
					'permission_callback' => array( self::class, 'logged_in' ),
					'args'                => array(
						'status' => array(
							'type' => 'string',
							'enum' => array( 'active' ),
						),
					),
				),
			)
		);
		register_rest_route(
			self::ROUTE_NS,
			'/jobs/(?P<id>[a-f0-9]{32})',
			array(
				'methods'             => 'GET',
				'callback'            => array( self::class, 'get_job' ),
				'permission_callback' => array( self::class, 'can_access_job' ),
			)
		);
		register_rest_route(
			self::ROUTE_NS,
			'/jobs/(?P<id>[a-f0-9]{32})/cancel',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'cancel_job' ),
				'permission_callback' => array( self::class, 'can_access_job' ),
			)
		);
	}

	/**
	 * Permission for GET /jobs (list): a logged-in user (REST cookie auth requires
	 * the wp_rest nonce); active_for_user() scopes the list to the user's jobs.
	 *
	 * @return bool
	 */
	public static function logged_in(): bool {
		return is_user_logged_in();
	}

	/**
	 * Permission for the per-id routes (status, cancel): logged in, owning the
	 * job and still allowed to access it under its type's can_access(). Answers
	 * 404 for a missing job and another user's alike, 403 once access is lost or
	 * the job's type is no longer registered. The job it resolves is handed to
	 * the handler of the same request ({@see own_job()}), which resolves it itself
	 * when called without one.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function can_access_job( $request ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$job = self::own_job_for( (string) $request->get_param( 'id' ), get_current_user_id() );
		if ( $job instanceof \WP_Error ) {
			return $job;
		}
		self::$resolved ??= new \WeakMap();
		self::$resolved[ $request ] = $job;
		return true;
	}

	/**
	 * Permission for POST /jobs: logged in and holding the type's capability.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return bool|\WP_Error
	 */
	public static function can_start( $request ) {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$type = Async_Jobs::type( (string) $request->get_param( 'type' ) );
		if ( null === $type ) {
			return new \WP_Error( 'dpma_job_unknown_type', __( 'That background task is not available.', 'dantian-policy-management' ), array( 'status' => 400 ) );
		}
		return current_user_can( $type->capability() );
	}

	/**
	 * POST /jobs — start a job; 202 with its status.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function start_job( $request ) {
		$args = $request->get_param( 'args' );
		$job  = Async_Jobs::start( (string) $request->get_param( 'type' ), is_array( $args ) ? $args : array(), get_current_user_id() );
		if ( $job instanceof \WP_Error ) {
			return $job;
		}
		return new \WP_REST_Response( self::present( $job ), 202 );
	}

	/**
	 * GET /jobs/{id} — status; advances the job inline when cron is not doing so.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function get_job( $request ) {
		$job = self::own_job( $request );
		if ( $job instanceof \WP_Error ) {
			return $job;
		}
		if ( Async_Jobs::maybe_advance_inline( $job ) ) {
			$job = Async_Jobs::get_for_user( $job->id, $job->owner ) ?? $job;
		}
		return new \WP_REST_Response( self::present( $job ), 200 );
	}

	/**
	 * POST /jobs/{id}/cancel.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function cancel_job( $request ) {
		$job = self::own_job( $request );
		if ( $job instanceof \WP_Error ) {
			return $job;
		}
		$status = Async_Jobs::cancel( $job->id, get_current_user_id() );
		if ( $status instanceof \WP_Error ) {
			return $status;
		}
		return new \WP_REST_Response( array( 'status' => $status ), 200 );
	}

	/**
	 * GET /jobs?status=active — the current user's unfinished jobs.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function list_jobs( $request ) {
		unset( $request ); // Only status=active exists.
		$jobs = array_map( array( self::class, 'present' ), Async_Jobs::active_for_user( get_current_user_id() ) );
		return new \WP_REST_Response( array( 'jobs' => array_values( $jobs ) ), 200 );
	}

	/**
	 * The current user's job named by the route, or the error to return: 404
	 * for missing and not-yours alike, 403 when the user has lost access.
	 *
	 * F-S50-01 — a request that passed {@see can_access_job()} carries the job that
	 * callback resolved, used once and only when it is still the route's job and the
	 * current user's. Anything else (a handler called directly, a repeat call, a
	 * request that was refused) resolves and authorises here, as before, so the
	 * handler never serves a job that did not pass the same checks.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return Job|\WP_Error
	 */
	private static function own_job( $request ) {
		$job_id  = (string) $request->get_param( 'id' );
		$user_id = get_current_user_id();

		$handed = self::$resolved[ $request ] ?? null;
		if ( null !== $handed ) {
			unset( self::$resolved[ $request ] );
			if ( $handed->id === $job_id && $handed->owner === $user_id ) {
				return $handed;
			}
		}

		return self::own_job_for( $job_id, $user_id );
	}

	/**
	 * A user's job by id, under the per-id routes' rule: 404 for a missing job
	 * and another user's alike, 403 once the user has lost access (the type's
	 * can_access()) or once its type is no longer registered. Shared with the
	 * no-JavaScript status page and the per-id permission_callback.
	 *
	 * @since 1.0.0
	 *
	 * @param string $job_id  Job id from the request.
	 * @param int    $user_id User asking.
	 * @return Job|\WP_Error
	 */
	public static function own_job_for( string $job_id, int $user_id ) {
		$job = Async_Jobs::get_for_user( $job_id, $user_id );
		if ( null === $job ) {
			return Async_Jobs::not_found();
		}
		$type = Async_Jobs::type( $job->type );
		if ( null === $type || ! $type->can_access( $job, $user_id ) ) {
			return new \WP_Error( 'dpma_job_forbidden', __( 'You are not allowed to view this task.', 'dantian-policy-management' ), array( 'status' => 403 ) );
		}
		return $job;
	}

	/**
	 * A job as the UI sees it. Never includes a path or the work directory token.
	 *
	 * @param Job $job Job.
	 * @return array<string,mixed>
	 */
	public static function present( Job $job ): array {
		$download = Async_Jobs::download_url( $job );
		$message  = Async_Jobs::error_message( $job );
		$type     = Async_Jobs::type( $job->type );

		return array(
			'id'              => $job->id,
			'type'            => $job->type,
			'type_label'      => null !== $type ? $type->label() : '',
			'status'          => $job->status,
			'progress'        => array(
				'done'    => $job->done,
				'total'   => $job->total,
				'percent' => $job->percent(),
				'label'   => $job->label,
			),
			'error'           => '' === $message ? null : array(
				'code'    => (string) ( $job->error['code'] ?? '' ),
				'message' => $message,
			),
			'download_url'    => '' === $download ? null : $download,
			'file'            => '' === $download ? null : array(
				'name'  => (string) ( $job->file['display_name'] ?? '' ),
				'bytes' => (int) ( $job->file['bytes'] ?? 0 ),
			),
			'result'          => array() === $job->result ? null : $job->result,
			'poll'            => '/' . self::ROUTE_NS . '/jobs/' . $job->id,
			// F-S14-02 — the client's per-poll deadline: a poll can run a whole heavy step inline.
			'poll_timeout_ms' => Async_Jobs::poll_timeout_ms( $type ),
			'created'         => $job->created,
			'finished'        => $job->finished,
		);
	}

	/**
	 * Decide a download: the file to serve and the job/type it belongs to, or
	 * the error (403 bad nonce; 404 missing, not yours, unfinished, expired or no
	 * file — one answer, so ids cannot be probed; an expired job is deleted by
	 * Async_Jobs::get_for_user() on the way).
	 *
	 * @param string $job_id  Job id from the request.
	 * @param string $nonce   Nonce from the request.
	 * @param int    $user_id Current user.
	 * @return array{path: string, job: Job, type: Job_Type}|\WP_Error
	 */
	public static function resolve_download( string $job_id, string $nonce, int $user_id ) {
		if ( ! Job_Store::valid_id( $job_id ) || ! wp_verify_nonce( $nonce, self::DOWNLOAD_ACTION . '_' . $job_id ) ) {
			return new \WP_Error( 'dpma_job_bad_nonce', __( 'This download link has expired. Reload the page and try again.', 'dantian-policy-management' ), array( 'status' => 403 ) );
		}
		$job  = Async_Jobs::get_for_user( $job_id, $user_id );
		$type = null === $job ? null : Async_Jobs::type( $job->type );
		$path = null === $job ? '' : Async_Jobs::file_path( $job );
		if ( null === $job || null === $type || Job::COMPLETE !== $job->status || '' === $path ) {
			return Async_Jobs::not_found();
		}
		return array(
			'path' => $path,
			'job'  => $job,
			'type' => $type,
		);
	}

	/**
	 * The admin-post handler: stream a finished job's file through
	 * Private_Storage::serve(). The file is not deleted (re-download until the
	 * TTL).
	 *
	 * @return void
	 */
	public static function handle_download(): void {
		$user_id  = get_current_user_id();
		$decision = self::resolve_download(
			// The per-job nonce is verified in resolve_download() before anything is read.
			Request::get_key( 'job' ),
			Request::get_text( '_wpnonce' ),
			$user_id
		);
		if ( $decision instanceof \WP_Error ) {
			$data = $decision->get_error_data();
			wp_die( esc_html( $decision->get_error_message() ), '', array( 'response' => (int) ( is_array( $data ) ? ( $data['status'] ?? 404 ) : 404 ) ) );
		}

		$job  = $decision['job'];
		$type = $decision['type'];
		Private_Storage::serve(
			$decision['path'],
			static function () use ( $job, $type, $user_id ): bool {
				return $type->can_access( $job, $user_id );
			},
			array_filter(
				array(
					'filename' => (string) ( $job->file['display_name'] ?? '' ),
					'type'     => (string) ( $job->file['mime'] ?? '' ),
				)
			)
		);
	}

	/**
	 * Enqueue the shared progress module on an admin page and print its config
	 * island in the footer. Call from `admin_enqueue_scripts`.
	 *
	 * @return void
	 */
	public static function enqueue_runner(): void {
		Plugin::enqueue_module( 'dpma-job-runner' );
		if ( ! has_action( 'admin_print_footer_scripts', array( self::class, 'print_runner_config' ) ) ) {
			add_action( 'admin_print_footer_scripts', array( self::class, 'print_runner_config' ), 5 );
		}
	}

	/**
	 * The runner's config: REST root, nonce, poll interval and Free's strings.
	 * An extension's page adds its own island for its own strings.
	 *
	 * @return array<string,mixed>
	 */
	public static function runner_config(): array {
		return array(
			'restRoot'  => rest_url( self::ROUTE_NS . '/' ),
			'nonce'     => wp_create_nonce( 'wp_rest' ),
			'pollMs'    => 2000,
			'maxPollMs' => 10000,
			'i18n'      => array(
				'queued'     => __( 'Waiting to start…', 'dantian-policy-management' ),
				'running'    => __( 'Working…', 'dantian-policy-management' ),
				/* translators: 1: units done, 2: units in all. */
				'progress'   => __( '%1$s of %2$s done', 'dantian-policy-management' ),
				'complete'   => __( 'Done. Your file is ready.', 'dantian-policy-management' ),
				'completeNoFile' => __( 'Done.', 'dantian-policy-management' ),
				'download'   => __( 'Download', 'dantian-policy-management' ),
				/* translators: %s: file name. */
				'downloadNamed' => __( 'Download %s', 'dantian-policy-management' ),
				'cancel'     => __( 'Cancel', 'dantian-policy-management' ),
				'cancelling' => __( 'Cancelling…', 'dantian-policy-management' ),
				'cancelled'  => __( 'Cancelled.', 'dantian-policy-management' ),
				'cancelRefused' => __( 'The task could not be cancelled. It is still running.', 'dantian-policy-management' ),
				'failed'     => __( 'The task failed.', 'dantian-policy-management' ),
				'startFailed' => __( 'The task could not be started.', 'dantian-policy-management' ),
				'network'    => __( 'Lost contact with the server. Retrying…', 'dantian-policy-management' ),
				'serverError' => __( 'The server stopped responding, so progress is no longer shown. The task may still be running: reload the page to check on it.', 'dantian-policy-management' ),
				'sessionExpired' => __( 'Your session has expired. Reload the page (logging in again if asked) to see this task\'s progress.', 'dantian-policy-management' ),
			),
		);
	}

	/**
	 * Print the config island once per request.
	 *
	 * @return void
	 */
	public static function print_runner_config(): void {
		if ( self::$config_printed ) {
			return;
		}
		self::$config_printed = true;
		Json_Island::print( self::CONFIG_ID, self::runner_config() );
	}
}
