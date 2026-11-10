<?php
/**
 * Server-rendered status page of a background job (D-4, no JavaScript needed).
 *
 * @package Dpma
 */

namespace Dpma\Jobs;

use Dpma\Async_Jobs;
use Dpma\Request;

defined( 'ABSPATH' ) || exit;

/**
 * `wp-admin/admin.php?page=dpma-job&job={id}` — the progress of one of the
 * current user's background jobs, without JavaScript.
 *
 * A form submitted without JavaScript starts its job on the server and
 * redirects here (Async_Jobs::status_url()). Each load resolves the job with
 * the REST routes' owner rule (Jobs_Rest::own_job_for(): 404 for a missing job
 * and another user's alike, 403 once the user has lost access) and renders its
 * state. A load that carries the nonce of the page's own link (url()) also
 * advances the job by one inline tick through the same poll-advance path as the
 * REST status poll (Async_Jobs::maybe_advance_inline(): same budget, same
 * lease); a load without it, such as a stale bookmark or a forged GET, shows
 * the job read-only. While the job is queued or running the page refreshes itself
 * (`<meta http-equiv="refresh">`, every few seconds, slowing gently), with a
 * link to switch that off and a Refresh link; a Cancel form posts to
 * admin-post with a nonce. When the job is complete its file is offered
 * through the pipeline's nonce'd admin-post download.
 *
 * The page is registered under the hidden `options.php` parent, without a
 * menu entry, under `read`:
 * access is decided per job, by the job's type, not by the page.
 */
final class Job_Status_Page {

	/**
	 * Page slug.
	 */
	public const SLUG = 'dpma-job';

	/**
	 * The admin-post action (and nonce action) of the Cancel form.
	 */
	public const CANCEL_ACTION = 'dpma_job_cancel';

	/**
	 * Nonce action prefix of the status link; the job id is appended. A load
	 * advances its job only with this nonce.
	 */
	private const VIEW_ACTION = 'dpma_job_view_';

	/**
	 * First automatic refresh interval, in seconds.
	 */
	public const REFRESH_MIN = 3;

	/**
	 * Longest automatic refresh interval, in seconds.
	 */
	public const REFRESH_MAX = 10;

	/**
	 * The interval grows by one second for every this many seconds the job has
	 * existed.
	 */
	private const REFRESH_STEP = 30;

	/**
	 * The job resolved for this request (set on the page's load hook).
	 *
	 * @var Job|null
	 */
	private static ?Job $job = null;

	/**
	 * Whether this request refreshes itself.
	 *
	 * @var bool
	 */
	private static bool $auto = true;

	/**
	 * Hook the page and the Cancel handler.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_action( 'admin_menu', array( self::class, 'register_page' ) );
		// Logged-in only: no admin_post_nopriv_ handler.
		add_action( 'admin_post_' . self::CANCEL_ACTION, array( self::class, 'handle_cancel' ) );
	}

	/**
	 * The status page URL of a job.
	 *
	 * @param string $job_id Job id.
	 * @param bool   $auto   Whether the page refreshes itself (default true).
	 * @return string
	 */
	public static function url( string $job_id, bool $auto = true ): string {
		$args = array(
			'page'     => self::SLUG,
			'job'      => $job_id,
			'_wpnonce' => wp_create_nonce( self::VIEW_ACTION . $job_id ),
		);
		if ( ! $auto ) {
			$args['auto'] = '0';
		}
		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Register the page without a menu entry.
	 *
	 * The parent is `options.php`: a real `$submenu` bucket with no top-level
	 * menu item, so the page is hidden for everyone, core resolves its title
	 * from the page title below, and the access check uses the page's own
	 * capability.
	 *
	 * @return void
	 */
	public static function register_page(): void {
		$hook = add_submenu_page(
			'options.php',
			__( 'Background task', 'dantian-policy-management' ),
			'',
			'read',
			self::SLUG,
			array( self::class, 'render_page' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/**
	 * The page's load hook (before any output): resolve the job, advance it when
	 * the request carries the link's nonce, or stop with the lookup's error;
	 * arrange the refresh.
	 *
	 * @return void
	 */
	public static function load(): void {
		$job_id      = Request::get_key( 'job' );
		$may_advance = false !== wp_verify_nonce( Request::get_key( '_wpnonce' ), self::VIEW_ACTION . $job_id );
		$job         = self::prepare_job( $job_id, get_current_user_id(), $may_advance );
		if ( $job instanceof \WP_Error ) {
			$data = $job->get_error_data();
			wp_die(
				esc_html( $job->get_error_message() ),
				esc_html__( 'Background task', 'dantian-policy-management' ),
				array(
					'response'  => (int) ( is_array( $data ) ? ( $data['status'] ?? 404 ) : 404 ),
					'back_link' => true,
				)
			);
		}

		self::$job  = $job;
		self::$auto = '0' !== Request::get_key( 'auto' );
		nocache_headers();

		if ( self::$auto && ! $job->is_terminal() ) {
			add_action( 'admin_head', array( self::class, 'print_refresh' ) );
		}
	}

	/**
	 * The current user's job for the page, advanced by one inline tick when
	 * cron is not advancing it; or the error to show (404 for a missing job
	 * and another user's alike, 403 once the user has lost access).
	 *
	 * @param string $job_id      Job id from the request.
	 * @param int    $user_id     Current user.
	 * @param bool   $may_advance Whether this request may advance the job (it carried the link's nonce).
	 * @return Job|\WP_Error
	 */
	public static function prepare_job( string $job_id, int $user_id, bool $may_advance = true ) {
		$job = Jobs_Rest::own_job_for( $job_id, $user_id );
		if ( $job instanceof \WP_Error ) {
			return $job;
		}
		if ( $may_advance && Async_Jobs::maybe_advance_inline( $job ) ) {
			$job = Async_Jobs::get_for_user( $job->id, $job->owner ) ?? $job;
		}
		return $job;
	}

	/**
	 * Seconds until the next automatic refresh: REFRESH_MIN at first, one more
	 * for every REFRESH_STEP seconds the job has existed, at most REFRESH_MAX.
	 *
	 * @param Job $job Job.
	 * @param int $now Unix time.
	 * @return int
	 */
	public static function refresh_seconds( Job $job, int $now ): int {
		$age = max( 0, $now - $job->created );
		return (int) min( self::REFRESH_MAX, self::REFRESH_MIN + intdiv( $age, self::REFRESH_STEP ) );
	}

	/**
	 * `admin_head`: the refresh of an unfinished job.
	 *
	 * @return void
	 */
	public static function print_refresh(): void {
		if ( null === self::$job || ! self::$auto || self::$job->is_terminal() ) {
			return;
		}
		// The refresh targets the page's own link, so every refresh carries a fresh nonce.
		printf(
			'<meta http-equiv="refresh" content="%1$s;url=%2$s">' . "\n",
			esc_attr( (string) self::refresh_seconds( self::$job, time() ) ),
			esc_url( self::url( self::$job->id ) )
		);
	}

	/**
	 * The page callback.
	 *
	 * @return void
	 */
	public static function render_page(): void {
		if ( null !== self::$job ) {
			self::render( self::$job, self::$auto );
		}
	}

	/**
	 * Render a job's state.
	 *
	 * @param Job  $job  Job (the current user's, already access-checked).
	 * @param bool $auto Whether the page refreshes itself.
	 * @return void
	 */
	public static function render( Job $job, bool $auto ): void {
		$type     = Async_Jobs::type( $job->type );
		$active   = ! $job->is_terminal();
		$download = Async_Jobs::download_url( $job );
		$return   = self::return_link( $job );
		?>
		<div class="wrap dpma-job-status dpma-admin-root">
			<h1><?php echo esc_html( self::title( $job ) ); ?></h1>

			<div class="dpma-job" data-dpma-job-status="<?php echo esc_attr( $job->status ); ?>">
				<?php if ( $active || Job::COMPLETE === $job->status ) : ?>
					<progress max="100" value="<?php echo esc_attr( (string) $job->percent() ); ?>" aria-label="<?php echo esc_attr( self::progress_label( $job ) ); ?>">
						<?php echo esc_html( self::percent_text( $job ) ); ?>
					</progress>
				<?php endif; ?>

				<?php if ( Job::FAILED === $job->status ) : ?>
					<p role="alert"><?php echo esc_html( Async_Jobs::error_message( $job ) ); ?></p>
				<?php else : ?>
					<p role="status"><?php echo esc_html( self::status_text( $job, '' !== $download ) ); ?></p>
				<?php endif; ?>

				<?php if ( $active && null !== $type && $type->max_step_seconds() > Async_Jobs::INLINE_BUDGET ) : ?>
					<p class="description"><?php esc_html_e( 'Some steps of this task can take up to a minute.', 'dantian-policy-management' ); ?></p>
				<?php endif; ?>

				<?php if ( '' !== $download ) : ?>
					<p>
						<a class="button button-primary" href="<?php echo esc_url( $download ); ?>">
							<?php
							$name = (string) ( $job->file['display_name'] ?? '' );
							echo esc_html(
								'' === $name
									? __( 'Download', 'dantian-policy-management' )
									/* translators: %s: file name. */
									: sprintf( __( 'Download %s', 'dantian-policy-management' ), $name )
							);
							?>
						</a>
					</p>
				<?php endif; ?>

				<?php if ( $active ) : ?>
					<p>
						<?php if ( $auto ) : ?>
							<?php
							printf(
								/* translators: %s: number of seconds. */
								esc_html__( 'This page updates itself every few seconds (next in %s seconds) until the task finishes.', 'dantian-policy-management' ),
								esc_html( number_format_i18n( self::refresh_seconds( $job, time() ) ) )
							);
							?>
							<a href="<?php echo esc_url( self::url( $job->id, false ) ); ?>"><?php esc_html_e( 'Stop automatic updates', 'dantian-policy-management' ); ?></a>
						<?php else : ?>
							<?php esc_html_e( 'Automatic updates are off.', 'dantian-policy-management' ); ?>
							<a href="<?php echo esc_url( self::url( $job->id, true ) ); ?>"><?php esc_html_e( 'Turn automatic updates on', 'dantian-policy-management' ); ?></a>
						<?php endif; ?>
					</p>
					<p>
						<a class="button" href="<?php echo esc_url( self::url( $job->id, $auto ) ); ?>"><?php esc_html_e( 'Refresh', 'dantian-policy-management' ); ?></a>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="<?php echo esc_attr( self::CANCEL_ACTION ); ?>">
						<input type="hidden" name="job" value="<?php echo esc_attr( $job->id ); ?>">
						<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::CANCEL_ACTION ) ); ?>">
						<button type="submit" class="button"><?php esc_html_e( 'Cancel', 'dantian-policy-management' ); ?></button>
					</form>
				<?php endif; ?>

				<p><a href="<?php echo esc_url( $return['url'] ); ?>"><?php echo esc_html( $return['label'] ); ?></a></p>
			</div>
		</div>
		<?php
	}

	/**
	 * Admin-post handler of the Cancel form: POST, nonce, then the pipeline's
	 * cancel for the current user (404 for a job that is not theirs), and back
	 * to the status page, which shows the outcome.
	 *
	 * @return void
	 */
	public static function handle_cancel(): void {
		if (
			! isset( $_POST['_wpnonce'] )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['_wpnonce'] ) ), self::CANCEL_ACTION )
		) {
			wp_die( esc_html__( 'This form has expired. Reload the page and try again.', 'dantian-policy-management' ), '', array( 'response' => 403 ) );
		}

		$job_id = isset( $_POST['job'] ) && is_scalar( $_POST['job'] ) ? sanitize_key( wp_unslash( (string) $_POST['job'] ) ) : '';
		$status = Async_Jobs::cancel( $job_id, get_current_user_id() );

		// A job that finished before the cancel arrived is shown as it finished.
		if ( $status instanceof \WP_Error && 'dpma_job_finished' !== $status->get_error_code() ) {
			$data = $status->get_error_data();
			wp_die(
				esc_html( $status->get_error_message() ),
				'',
				array(
					'response'  => (int) ( is_array( $data ) ? ( $data['status'] ?? 404 ) : 404 ),
					'back_link' => true,
				)
			);
		}

		wp_safe_redirect( self::url( $job_id ) );
		exit;
	}

	/**
	 * Where the page's "back" link goes, by default the Dashboard. The feature
	 * that started the job points it back to itself (or to its result).
	 *
	 * @param Job $job Job.
	 * @return array{url: string, label: string}
	 */
	private static function return_link( Job $job ): array {
		$default = array(
			'url'   => admin_url(),
			'label' => __( 'Go to the Dashboard', 'dantian-policy-management' ),
		);

		/**
		 * Filters the link a background job's status page offers to leave it:
		 * back to the screen that started the job, or on to its result.
		 *
		 * @since 1.0.0
		 *
		 * @param array{url: string, label: string} $link {url, label}; the URL must be on this site.
		 * @param Job                               $job  The job (the current user's).
		 */
		$link = apply_filters( 'dpma_job_status_return_link', $default, $job );

		if ( ! is_array( $link ) ) {
			return $default;
		}
		$url   = is_string( $link['url'] ?? null ) ? wp_validate_redirect( $link['url'], '' ) : '';
		$label = is_string( $link['label'] ?? null ) ? trim( $link['label'] ) : '';
		if ( '' === $url || '' === $label ) {
			return $default;
		}
		return array(
			'url'   => $url,
			'label' => $label,
		);
	}

	/**
	 * The page heading: the job type's name.
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	private static function title( Job $job ): string {
		$type  = Async_Jobs::type( $job->type );
		$label = null !== $type ? $type->label() : '';
		return '' !== $label ? $label : __( 'Background task', 'dantian-policy-management' );
	}

	/**
	 * The progress bar's accessible name.
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	private static function progress_label( Job $job ): string {
		/* translators: %s: name of the background task. */
		return sprintf( __( '%s progress', 'dantian-policy-management' ), self::title( $job ) );
	}

	/**
	 * "N% complete", the progress bar's fallback text.
	 *
	 * @param Job $job Job.
	 * @return string
	 */
	private static function percent_text( Job $job ): string {
		/* translators: %s: percentage complete. */
		return sprintf( __( '%s%% complete', 'dantian-policy-management' ), number_format_i18n( $job->percent() ) );
	}

	/**
	 * The status line of a job that has not failed.
	 *
	 * @param Job  $job      Job.
	 * @param bool $has_file Whether a finished file can be downloaded.
	 * @return string
	 */
	private static function status_text( Job $job, bool $has_file ): string {
		switch ( $job->status ) {
			case Job::QUEUED:
				return __( 'Waiting to start…', 'dantian-policy-management' );
			case Job::COMPLETE:
				return $has_file ? __( 'Done. Your file is ready.', 'dantian-policy-management' ) : __( 'Done.', 'dantian-policy-management' );
			case Job::CANCELLED:
				return __( 'Cancelled.', 'dantian-policy-management' );
		}
		if ( $job->total <= 0 ) {
			return __( 'Working…', 'dantian-policy-management' );
		}
		return sprintf(
			/* translators: 1: units done, 2: units in all, 3: percentage complete. */
			__( 'Working… %1$s of %2$s done (%3$s%%).', 'dantian-policy-management' ),
			number_format_i18n( $job->done ),
			number_format_i18n( $job->total ),
			number_format_i18n( $job->percent() )
		);
	}
}
