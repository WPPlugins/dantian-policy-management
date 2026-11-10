<?php
/**
 * Points a user who owes acknowledgements at My Acknowledgements.
 *
 * Core sends a user without `edit_posts` to their profile screen at login, so a
 * staff member with documents to acknowledge landed on a page that said nothing
 * about them. Two pieces fix that:
 *
 *  - a notice on the profile screen linking to the page where they acknowledge
 *    (always on: it only appears when something is owed), and
 *  - an opt-in login redirect that skips the profile screen and lands them there
 *    (`dpma_login_redirect_outstanding`, off by default, so login behaviour is
 *    unchanged until a site switches it on; the Setup Wizard's Pages step offers it).
 *
 * The target is the live My Acknowledgements page, else the document hub page; a
 * site with neither is left exactly as it was.
 *
 * @package Dpma
 * @since   1.0.0
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

// A leaf class (two option reads and a status check). Loaded by name so the
// hand-loading unit tier and the runtime autoloader resolve it alike.
require_once __DIR__ . '/class-wizard-pages.php';

/**
 * Login routing and the profile-screen notice for outstanding acknowledgements.
 */
final class Login_Routing {

	/**
	 * Opt-in setting: send a user who owes acknowledgements to My Acknowledgements at login.
	 */
	public const OPTION = 'dpma_login_redirect_outstanding';

	/**
	 * Register the login redirect and the profile-screen notice.
	 *
	 * @return void
	 */
	public static function register(): void {
		// `login_redirect`, not `wp_login` + wp_safe_redirect(): the filter also
		// covers the front-end wp_login_form() and leaves interim login and
		// REST / XML-RPC authentication alone.
		add_filter( 'login_redirect', array( __CLASS__, 'filter_login_redirect' ), 10, 3 );
		add_action( 'admin_notices', array( __CLASS__, 'maybe_show_profile_notice' ) );
	}

	/**
	 * The page a user who owes acknowledgements is sent to.
	 *
	 * The first of the live My Acknowledgements page and the hub page that the
	 * user can open: published, or private and readable by them. Both callers
	 * serve users without `edit_posts`, who usually lack `read_private_pages`, so
	 * a private page they cannot read is skipped rather than linked to.
	 *
	 * @param \WP_User|null $user The user being routed; the current user when omitted.
	 * @return string Absolute URL, or '' when neither page is available to them.
	 */
	public static function target_url( ?\WP_User $user = null ): string {
		$user ??= wp_get_current_user();

		$candidates = array(
			Wizard_Pages::live_page_id( 'my_acks' ),
			absint( get_option( 'dpma_hub_page', 0 ) ),
		);

		foreach ( $candidates as $page_id ) {
			if ( ! $page_id || ! self::user_can_open( $user, $page_id ) ) {
				continue;
			}

			$permalink = get_permalink( $page_id );
			if ( $permalink ) {
				return (string) $permalink;
			}
		}

		return '';
	}

	/**
	 * Whether the user can open a page: published, or private and readable by them.
	 *
	 * @param \WP_User $user    The user being routed.
	 * @param int      $page_id Page ID.
	 * @return bool
	 */
	private static function user_can_open( \WP_User $user, int $page_id ): bool {
		$status = get_post_status( $page_id );

		if ( 'publish' === $status ) {
			return true;
		}

		return 'private' === $status && user_can( $user, 'read_post', $page_id );
	}

	/**
	 * Whether this user owes at least one acknowledgement.
	 *
	 * The outstanding summary's total, with no items: a limit of 0 skips the
	 * summary's document hydration query, which this yes/no check never reads
	 * (F-S39-02). The total is counted over the whole outstanding set either way.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function owes_acknowledgements( int $user_id ): bool {
		$summary = Acknowledgements::instance()->get_outstanding_summary_for_user( $user_id, 0 );

		return ! empty( $summary['total'] );
	}

	/**
	 * `login_redirect`: send a user who owes acknowledgements to My Acknowledgements.
	 *
	 * Acts only when the setting is on, the login succeeded, nobody asked for a
	 * particular destination, the user cannot edit posts (those users have their
	 * own working screens), they owe at least one acknowledgement, and a target
	 * page resolves. In every other case the redirect core chose is returned.
	 *
	 * @param string             $redirect_to           Destination core chose.
	 * @param string             $requested_redirect_to Destination the login request asked for.
	 * @param \WP_User|\WP_Error $user                  The user, or an error when the login failed.
	 * @return string
	 */
	public static function filter_login_redirect( $redirect_to, $requested_redirect_to = '', $user = null ) {
		if ( ! $user instanceof \WP_User || ! (bool) get_option( self::OPTION, false ) ) {
			return $redirect_to;
		}

		// Core's own test for "no destination asked for": the login form posts
		// admin_url() when the visitor arrived without a redirect_to.
		$requested = (string) $requested_redirect_to;
		if ( '' !== $requested && 'wp-admin/' !== $requested && admin_url() !== $requested ) {
			return $redirect_to;
		}

		if ( user_can( $user, 'edit_posts' ) || ! self::owes_acknowledgements( (int) $user->ID ) ) {
			return $redirect_to;
		}

		$target = self::target_url( $user );

		return '' !== $target ? $target : $redirect_to;
	}

	/**
	 * Profile screen: tell a user who owes acknowledgements where to give them.
	 *
	 * @return void
	 */
	public static function maybe_show_profile_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'profile' !== $screen->id ) {
			return;
		}

		$user_id = get_current_user_id();
		if ( ! $user_id || current_user_can( 'edit_posts' ) || ! self::owes_acknowledgements( $user_id ) ) {
			return;
		}

		$target = self::target_url();
		if ( '' === $target ) {
			return;
		}

		printf(
			'<div class="notice notice-info"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html__( 'You have documents waiting for your acknowledgement.', 'dantian-policy-management' ),
			esc_url( $target ),
			esc_html__( 'Go to My Acknowledgements', 'dantian-policy-management' )
		);
	}
}
