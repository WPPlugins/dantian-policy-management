<?php
/**
 * Setup Wizard
 *
 * First-run onboarding wizard guiding admins through essential configuration.
 *
 * @package Dpma
 */

namespace Dpma\Admin;

use Dpma\Brand_Contrast;
use Dpma\Content_Keys;
use Dpma\Document_Template;
use Dpma\Json_Island;
use Dpma\Json_Text;
use Dpma\Login_Routing;
use Dpma\Plugin;
use Dpma\Plural_Forms;
use Dpma\Redirect_Notice;
use Dpma\Refusal;
use Dpma\Request;
use Dpma\Settings_Policy;
use Dpma\Visibility;
use Dpma\Wizard_Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The administrator-only settings policy; the autoloader resolves it at runtime,
// named here so the class loads on its own.
require_once dirname( __DIR__ ) . '/class-settings-policy.php';
require_once dirname( __DIR__ ) . '/class-refusal.php';

// No NonceVerification suppression is used in this class. Each entry point (ajax_save_step()
// for the script, admin_post_save_step() for the no-JS form) verifies the nonce with its own
// transport's check + the capability, THEN reads only the posted step's own fields, each by
// name through its type sanitiser (read_step_fields() + STEP_FIELDS), and passes that array
// to the save_step_* helpers. The helpers never touch the $_POST superglobal.

/**
 * Class Setup_Wizard
 *
 * Multi-step setup wizard displayed after first activation.
 */
class Setup_Wizard {

	/**
	 * Singleton instance
	 *
	 * @var Setup_Wizard|null
	 */
	private static ?Setup_Wizard $instance = null;

	/**
	 * Wizard page slug.
	 *
	 * @var string
	 */
	private string $slug = 'dpma-setup';

	/**
	 * Whether this request shows the Finish panel of a wizard the no-JS form just
	 * completed (set by maybe_intercept_completed_wizard(), read by render_page()).
	 *
	 * @var bool
	 */
	private bool $finish_view = false;

	/**
	 * Ordered wizard steps that appear in the progress dots. The Welcome intro
	 * (first dot, no save) and the Finish success screen (no dot) sit outside it.
	 * The order matches the panels in render_page(), which the script pairs with
	 * the dots by index.
	 *
	 * @var string[]
	 */
	private const STEPS = array( 'content_types', 'branding', 'compliance', 'visibility', 'audience', 'email', 'pages', 'features', 'review' );

	/**
	 * Markup the wizard's link sentences may carry: the link and an inline code span.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private const LINK_KSES = array(
		'a'    => array(
			'href'   => true,
			'target' => true,
			'rel'    => true,
		),
		'code' => array(),
	);

	/**
	 * The request fields each step saves: step => field => type. The type names
	 * the sanitiser the field is read through (read_step_fields()). The Pages
	 * step's per-page fields are added from get_wizard_page_definitions().
	 *
	 * The content-type and email fields are read as text, not key/email:
	 * their save helpers judge the submitted value itself (a slug the registry
	 * would reject, a malformed address that must be ignored rather than
	 * cleared), so pre-normalising it would change what those checks see.
	 *
	 * @var array<string, array<string, string>>
	 */
	private const STEP_FIELDS = array(
		'content_types' => array(
			'dpma_document_cpt'          => 'text',
			'dpma_faq_cpt'               => 'text',
			'dpma_document_type_tax'     => 'text',
			'dpma_document_category_tax' => 'text',
			'dpma_document_tag_tax'      => 'text',
		),
		'branding'      => array(
			'dpma_brand_colour_primary'   => 'hex',
			'dpma_brand_colour_secondary' => 'hex',
		),
		'compliance'    => array(
			'dpma_enable_ack_system'  => 'bool',
			'dpma_ack_default_period' => 'int',
			'dpma_enable_versioning'  => 'bool',
		),
		'visibility'    => array(
			'dpma_default_target_audience' => 'key_list',
		),
		'audience'      => array(
			'dpma_default_ack_target_roles' => 'key_list',
		),
		'email'         => array(
			'dpma_email_from_name'    => 'text',
			'dpma_email_from_address' => 'text',
		),
		'pages'         => array(
			'dpma_wizard_login_routing' => 'bool',
		),
		'features'      => array(
			'dpma_wizard_enable_suggestions' => 'bool',
			'dpma_wizard_enable_page_gating' => 'bool',
		),
		'review'        => array(),
		'finish'        => array(),
	);

	/**
	 * Administrator-only settings this request's step left unchanged because
	 * the user lacks `manage_options` (F-S8-01), in the order they were met.
	 *
	 * @var string[]
	 */
	private array $refused_settings = array();

	/**
	 * Get singleton instance
	 *
	 * @return Setup_Wizard
	 */
	public static function instance(): Setup_Wizard {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_page' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect' ) );
		// Catch direct hits to `?page=dpma-setup` after the wizard has been
		// completed. By that point WordPress may have cleaned up the hidden
		// hook registration, so we intercept at admin_init and redirect to
		// Settings rather than returning the bare "Sorry, you are not
		// allowed" 403.
		add_action( 'admin_init', array( $this, 'maybe_intercept_completed_wizard' ), 9 );
		// Register only the notice that can actually fire in the current state, gated
		// on the autoloaded completion flag — so a completed install stops paying for
		// setup_notice's option reads on every admin page. (dpma_setup_complete is
		// autoloaded via Activator::maybe_autoload_hot_options().) The "already
		// complete" message is queued for the redirect's destination
		// (Redirect_Notice), so it is wired only on the Settings screen that
		// redirect lands on: nothing to probe for on any other admin request.
		if ( get_option( 'dpma_setup_complete' ) ) {
			if ( 'dpma-settings' === Request::get_key( 'page' ) ) {
				add_action( 'admin_notices', array( $this, 'maybe_render_already_complete_notice' ) );
			}
		} else {
			add_action( 'admin_notices', array( $this, 'setup_notice' ) );
		}
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_dpma_wizard_save_step', array( $this, 'ajax_save_step' ) );
		add_action( 'wp_ajax_dpma_wizard_skip', array( $this, 'ajax_skip' ) );
		// No-JS transport (DECISIONS 2026-10-18 + 2026-10-26): each step panel is a
		// real form posting here, and Skip posts here from a server-rendered confirm.
		// Both run the same implementation as the AJAX handlers above.
		add_action( 'admin_post_dpma_wizard_save_step', array( $this, 'admin_post_save_step' ) );
		add_action( 'admin_post_dpma_wizard_skip', array( $this, 'admin_post_skip' ) );
	}

	/**
	 * Register the wizard admin page.
	 *
	 * F-6: an abandoned wizard (never reaching `dpma_setup_complete`) had no
	 * durable route back — the activation redirect is one-shot and the admin
	 * notice permanently self-suppresses on dismiss or on
	 * `is_effectively_configured()` latching. So while setup is incomplete the
	 * page is registered under the real plugin menu (visible) and stays
	 * reachable; once complete it is registered under `options.php`, a real
	 * `$submenu` bucket with no top-level menu item, so it is hidden from the
	 * menu while core still resolves its title and applies its own capability.
	 *
	 * This MUST stay the only `add_submenu_page()` call for this slug.
	 * Registering the same slug a second time under a different parent (e.g.
	 * from `Admin::add_menu_pages()`) collapses onto the same WP-computed
	 * hook name the moment the current request IS this page — WordPress
	 * resolves `get_admin_page_parent()` from the already-registered
	 * `$submenu` entries, so both registrations' callbacks end up on the
	 * same hook and the wizard renders twice. Verified against
	 * `wp-admin/includes/plugin.php`'s `get_admin_page_parent()` /
	 * `get_plugin_page_hookname()` resolution.
	 */
	public function register_page(): void {
		$setup_complete = (bool) get_option( 'dpma_setup_complete' );
		$parent_slug    = $setup_complete ? 'options.php' : 'dpma-overview';
		$menu_title      = $setup_complete ? '' : __( 'Setup Wizard', 'dantian-policy-management' );

		add_submenu_page(
			$parent_slug,
			__( 'Setup Wizard', 'dantian-policy-management' ),
			$menu_title,
			'dpma_manage_settings',
			$this->slug,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Intercept direct URL hits to the setup wizard page when setup is
	 * already complete. Redirects to Settings at admin_init so we don't
	 * depend on the hidden submenu hook resolving — that is fragile across
	 * WP versions and add-on configurations.
	 */
	public function maybe_intercept_completed_wizard(): void {
		if ( ! is_admin() ) {
			return;
		}
		if ( wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( Request::get_key( 'page' ) !== $this->slug ) {
			return;
		}
		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			return;
		}
		if ( ! get_option( 'dpma_setup_complete' ) ) {
			return;
		}

		// The no-JS form that just completed setup lands on the Finish panel once:
		// admin_post_save_step() queued 'finished' for this user. Taking it spends
		// it, so a reload or a bookmark of this URL redirects as below.
		if ( 'finish' === Request::get_key( 'step' ) && null !== Redirect_Notice::take( $this->slug, array( 'finished' ) ) ) {
			$this->finish_view = true;
			return;
		}

		// F-W3 — setup is one-shot. Rather than dead-end on a wp_die screen,
		// send the user to Settings (where every wizard choice is adjustable)
		// with a one-time notice explaining it. A redirect is friendlier than
		// any interstitial and avoids the "looks like an error" perception. The
		// notice is queued for this user's next visit to Settings (F-S21-02): only
		// they see it, once.
		Redirect_Notice::queue( 'dpma-settings', 'setup_done' );
		wp_safe_redirect( admin_url( 'admin.php?page=dpma-settings' ) );
		exit;
	}

	/**
	 * F-W3 — one-time notice shown after a redirect away from the completed
	 * wizard, explaining that setup runs once and is editable in Settings.
	 *
	 * @return void
	 */
	public function maybe_render_already_complete_notice(): void {
		// Admin::display_notices() shares this slot; take only the code queued above.
		$notice = Redirect_Notice::take( 'dpma-settings', array( 'setup_done' ) );
		if ( null === $notice || 'setup_done' !== $notice['code'] ) {
			return;
		}

		printf(
			'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
			esc_html__( 'Setup has already been completed. The setup wizard runs once — adjust branding, content types, compliance defaults, and every other choice here in Settings at any time.', 'dantian-policy-management' )
		);
	}

	/**
	 * Redirect to wizard on first activation.
	 *
	 * PERF: `dpma_activation_redirect` is only ever meaningful for the
	 * 30-second window after activation, but was being probed via
	 * `get_transient()` on every admin_init for the entire life of the
	 * install. `dpma_setup_complete` is autoloaded
	 * (`Activator::maybe_autoload_hot_options()`), so reading it costs
	 * nothing on top of the alloptions query every admin request already
	 * pays. Check it first and bail before the transient read on the
	 * overwhelmingly common path (setup already complete). On a fresh
	 * activation `dpma_setup_complete` is seeded `false`
	 * (`Activator::set_default_options()` / `maybe_autoload_hot_options()`),
	 * so this still falls through to the transient check and the redirect
	 * still fires.
	 */
	public function maybe_redirect(): void {
		if ( get_option( 'dpma_setup_complete' ) ) {
			return;
		}

		if ( ! get_transient( 'dpma_activation_redirect' ) ) {
			return;
		}

		// The flag is a one-shot for the first capable admin page load, so a
		// request that cannot redirect (a background AJAX or cron call, WP-CLI, a
		// viewer without the capability) leaves it for the request that can; it
		// expires on its own after 30 seconds.
		if ( wp_doing_ajax() || wp_doing_cron() || defined( 'WP_CLI' ) ) {
			return;
		}

		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			return;
		}

		// Bulk activation is a deliberate skip, as in core and WooCommerce: end the
		// one-shot without redirecting. `activate-multi` is WP core's own flag.
		if ( Request::has_get( 'activate-multi' ) ) {
			delete_transient( 'dpma_activation_redirect' );
			return;
		}

		delete_transient( 'dpma_activation_redirect' );
		wp_safe_redirect( admin_url( 'admin.php?page=' . $this->slug ) );
		exit;
	}

	/**
	 * Determine whether the install shows real configuration evidence even
	 * though `dpma_setup_complete` was never explicitly set — e.g. an admin
	 * configured things directly via Settings, or only partially ran the
	 * wizard before abandoning it. Used by setup_notice() to stop nagging
	 * an install that is already effectively set up.
	 *
	 * Cheap, decisive signals only — no unbounded queries:
	 * - Default acknowledgement audience explicitly saved and non-empty
	 *   (Audience wizard step, or Settings).
	 * - A wizard-created page exists (e.g. the Document Hub), proving the
	 *   Pages step ran to completion.
	 * - At least one published document under the mapped document post
	 *   type — wp_count_posts() is a single cached aggregate query, not an
	 *   unbounded fetch.
	 *
	 * @return bool
	 */
	private function is_effectively_configured(): bool {
		$audience = get_option( 'dpma_default_ack_target_roles', null );
		if ( is_array( $audience ) && ! empty( $audience ) ) {
			return true;
		}

		if ( 0 !== $this->live_wizard_page_id( 'hub' ) ) {
			return true;
		}

		$document_cpt = Content_Keys::document();
		if ( post_type_exists( $document_cpt ) ) {
			$counts = wp_count_posts( $document_cpt );
			if ( $counts && ! empty( $counts->publish ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Show dismissible notice until wizard is completed.
	 */
	public function setup_notice(): void {
		// Only where a site owner looks for plugin housekeeping: the Dashboard, the
		// Plugins list and this plugin's own screens (their ids all carry
		// `_page_dpma-`). Not on the wizard page itself, and not on unrelated core
		// screens such as the post editor.
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}
		if ( str_contains( $screen->id, $this->slug ) ) {
			return;
		}
		if ( ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) && ! str_contains( $screen->id, '_page_dpma-' ) ) {
			return;
		}

		if ( get_option( 'dpma_setup_complete' ) ) {
			return;
		}

		// F-WIZARD-LATCH — "stop nagging" and "setup is complete" are
		// different facts. dpma_setup_notice_dismissed silences the notice
		// without latching dpma_setup_complete, so an install abandoned
		// partway through the wizard stays resumable (render_page() only
		// short-circuits to the already-complete screen on the real
		// completion flag, set by save_step_finish() or ajax_skip()).
		if ( get_option( 'dpma_setup_notice_dismissed' ) ) {
			return;
		}

		// W1 — dpma_setup_notice_dismissed above is a site-wide "stop nagging
		// everyone" flag that only the plugin itself ever sets (see the
		// is_effectively_configured() branch below). It encodes a different
		// fact than a user clicking the notice's own ✕: that per-user
		// dismissal is persisted via the shared dismissal channel
		// (Compliance_Overview::ajax_dismiss_notice()) as user meta, checked
		// here in addition to — not instead of — the option above.
		if ( get_user_meta( get_current_user_id(), \Dpma\Privacy_Registry::USER_META_DISMISSED_NOTICE_PREFIX . \Dpma\Privacy_Registry::site_scoped_notice_key( 'setup_notice' ), true ) ) {
			return;
		}

		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			return;
		}

		// R4 — an install can be effectively configured (Settings used
		// directly, or the wizard abandoned partway through) without the
		// completion flag ever being set. Stop nagging in that case by
		// setting the dismiss flag (not the completion flag) so this check
		// short-circuits on the next admin page load while the wizard
		// remains resumable. Only ever reached from the admin_notices hook,
		// so this never touches the front end.
		if ( is_admin() && $this->is_effectively_configured() ) {
			update_option( 'dpma_setup_notice_dismissed', true );
			return;
		}

		// The handler that saves this notice's dismissal (initNoticeDismiss() in
		// dpma-admin) is otherwise enqueued only on the plugin's own screens. Load it
		// wherever the notice itself prints (the Dashboard and Plugins screens too), so
		// a click on the dismiss button is always persisted.
		Plugin::enqueue_module( 'dpma-admin' );

		// no-js-exempt: core's common.js adds the dismiss button to an is-dismissible notice; without JS there is no dismiss control and the notice stays until setup is completed or skipped, both of which now work without JS.
		printf(
			'<div class="notice notice-info is-dismissible" data-dpma-dismiss-key="setup_notice" data-nonce="%s"><p>%s <a href="%s"><strong>%s</strong></a></p></div>',
			esc_attr( wp_create_nonce( 'dpma_dismiss_notice' ) ),
			esc_html__( 'Welcome to Dantian Policy Management!', 'dantian-policy-management' ),
			esc_url( admin_url( 'admin.php?page=' . $this->slug ) ),
			esc_html__( 'Run the setup wizard to get started.', 'dantian-policy-management' )
		);
	}

	/**
	 * Enqueue wizard assets.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( string $hook ): void {
		if ( ! str_contains( $hook, $this->slug ) ) {
			return;
		}

		// 2026-05-07 perf refactor (H-1): admin.css was split into per-page
		// bundles. The Setup Wizard needs the always-loaded core shell plus
		// its own dedicated wizard styles.
		wp_enqueue_style(
			'dpma-admin-core',
			Plugin::asset_url( 'assets/css/admin-core.css' ),
			array(),
			DPMA_VERSION
		);
		wp_enqueue_style(
			'dpma-setup-wizard',
			Plugin::asset_url( 'assets/css/admin-wizard.css' ),
			array( 'dpma-admin-core' ),
			DPMA_VERSION
		);

		wp_enqueue_script(
			'dpma-setup-wizard',
			Plugin::asset_url( 'assets/js/admin/setup-wizard.js' ),
			array(),
			DPMA_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer', // PERF PHP-23: classic enqueue uses the WP 6.3+ defer strategy.
			)
		);

		// Defer the inline JSON config emit to admin_print_footer_scripts
		// — the canonical pattern used by every other admin module
		// (`dpma-frontend-config`, `dpma-admin-changelog-config`, etc.).
		add_action( 'admin_print_footer_scripts', array( $this, 'print_wizard_config' ), 1 );
	}

	/**
	 * Emit the wizard JS config as an inline JSON script tag, matching the
	 * project-wide pattern. Replaces the legacy `wp_localize_script` call
	 * that polluted `window.pbWizard`.
	 */
	public function print_wizard_config(): void {
		if ( ! wp_script_is( 'dpma-setup-wizard', 'enqueued' ) ) {
			return;
		}

		// R13: role labels for the review-step audience patcher — same
		// source (`wp_roles()->roles`) as the Audience step's own render.
		$role_labels = array();
		foreach ( wp_roles()->roles as $role_slug => $role_data ) {
			$role_labels[ $role_slug ] = translate_user_role( $role_data['name'] );
		}

		Json_Island::print(
			'dpma-wizard-config',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'dpma_wizard' ),
				'settingsUrl' => admin_url( 'admin.php?page=dpma-settings' ),
				'review'      => array(
					'roleLabels' => $role_labels,
				),
				'i18n'        => array(
					'saving'              => __( 'Saving…', 'dantian-policy-management' ),
					'saved'               => __( 'Saved', 'dantian-policy-management' ),
					'error'               => __( 'Save failed. Please try again.', 'dantian-policy-management' ),
					/* translators: {link}: a "view it now ↗" link, inserted by JS after the Pages step creates the page. Keep the {link} token as is; it may be moved anywhere in the sentence. */
					'hubReady'            => __( 'Your Document Hub page is ready — {link}.', 'dantian-policy-management' ),
					/* translators: {link}: a "view it now ↗" link, inserted by JS after the Pages step creates the page. Keep the {link} token as is; it may be moved anywhere in the sentence. */
					'myAcksReady'         => __( 'Your My Acknowledgements page is ready — {link}.', 'dantian-policy-management' ),
					'viewItNow'           => __( 'view it now', 'dantian-policy-management' ),
					'reviewYes'           => __( 'Yes', 'dantian-policy-management' ),
					'reviewNo'            => __( 'No', 'dantian-policy-management' ),
					'reviewDefaultSender' => __( 'WordPress default sender', 'dantian-policy-management' ),
					'audienceNone'        => __( '— none selected (each document must declare its audience individually) —', 'dantian-policy-management' ),
					// F05-07: the review step patches this label as the period changes,
					// so every plural form the locale has is shipped (setup-wizard.js
					// selects one for the count).
					'daysPlural'          => Plural_Forms::table(
						'days',
						static function ( int $count ): string {
							/* translators: {count} is replaced client-side with the number of days; keep the token as written. */
							return _n( '{count} day', '{count} days', $count, 'dantian-policy-management' );
						}
					),
					// JS26-F3-15: context-specific failures.
					'skipFailed'          => __( 'Could not skip setup. Please try again.', 'dantian-policy-management' ),
					'finishFailed'        => __( 'Could not mark setup complete.', 'dantian-policy-management' ),
				),
			)
		);
	}

	/**
	 * AJAX handler: save a wizard step.
	 */
	public function ajax_save_step(): void {
		check_ajax_referer( 'dpma_wizard', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			// F3-17 — the `message` key is what the wizard JS shows the user, so it
			// is a user-facing string and must be translated like every other
			// message in this class.
			wp_send_json_error( array( 'message' => __( 'You do not have permission to run setup.', 'dantian-policy-management' ) ), 403 );
		}

		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';

		// Every step the wizard renders, plus the terminal Finish step.
		$allowed_steps   = self::STEPS;
		$allowed_steps[] = 'finish';
		if ( ! in_array( $step, $allowed_steps, true ) ) {
			// F3-17 — user-facing, see the permission message above.
			wp_send_json_error( array( 'message' => __( 'Unrecognised setup step.', 'dantian-policy-management' ) ), 400 );
		}

		// Setup is one-shot: render_page() and maybe_intercept_completed_wizard()
		// already refuse to show the wizard once it is complete, because re-running
		// it is destructive (content type remaps, page creation, matrix reseeding).
		// Enforce the same rule where the writes happen, so a nonce captured earlier
		// (24h lifetime) cannot replay a save. 'finish' only re-sets the flag.
		if ( 'finish' !== $step && get_option( 'dpma_setup_complete' ) ) {
			wp_send_json_error( array( 'message' => __( 'Setup is already complete. Change these settings in Policy Management → Settings.', 'dantian-policy-management' ) ), 409 );
		}

		$step_data = $this->dispatch_step( $step, $this->read_step_fields( $step ) );

		if ( is_array( $step_data ) && ! empty( $step_data['rejected'] ) ) {
			wp_send_json_error(
				array(
					'message'  => $this->rejected_slugs_message( $step_data['rejected'] ),
					'rejected' => $step_data['rejected'],
				),
				400
			);
		}

		wp_send_json_success( $this->with_refused_settings( $step_data ) );
	}

	/**
	 * The admin-post handler: save a wizard step posted by its panel's form (no JS).
	 *
	 * The same checks as ajax_save_step(), in the same order — nonce, capability,
	 * known step, the one-shot rule — and the same implementation
	 * (dispatch_step() over read_step_fields()). The outcome travels to the next
	 * screen as a Redirect_Notice code, never as a query argument. When the next
	 * step is the Finish screen, setup is marked complete, as the script does.
	 */
	public function admin_post_save_step(): void {
		check_admin_referer( 'dpma_wizard', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to run setup.', 'dantian-policy-management' ), '', array( 'response' => 403 ) );
		}

		$step = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : '';
		if ( ! in_array( $step, self::STEPS, true ) ) {
			wp_die( esc_html__( 'Unrecognised setup step.', 'dantian-policy-management' ), '', array( 'response' => 400 ) );
		}

		// One-shot, as in ajax_save_step(): a form left open (or a captured nonce)
		// must not replay a destructive step after setup is complete. Settings is
		// where these choices live now, and its notice says so.
		if ( get_option( 'dpma_setup_complete' ) ) {
			Redirect_Notice::queue( 'dpma-settings', 'setup_done' );
			wp_safe_redirect( admin_url( 'admin.php?page=dpma-settings' ) );
			exit;
		}

		$result = $this->dispatch_step( $step, $this->read_step_fields( $step ) );

		if ( is_array( $result ) && ! empty( $result['rejected'] ) ) {
			Redirect_Notice::queue( $this->slug, 'slugs_rejected', array( 'rejected' => $result['rejected'] ) );
			wp_safe_redirect( $this->step_url( $step ) );
			exit;
		}

		$next = $this->adjacent_step( $step, 1 );
		if ( 'finish' === $next ) {
			$this->dispatch_step( 'finish', array() );
			Redirect_Notice::queue( $this->slug, 'finished' );
			wp_safe_redirect( $this->step_url( 'finish' ) );
			exit;
		}

		$warning = is_array( $result ) ? (string) ( $result['warning'] ?? '' ) : '';
		if ( array() !== $this->refused_settings ) {
			Redirect_Notice::queue( $this->slug, 'admin_only', array( 'step' => $step ) );
		} elseif ( '' === $warning ) {
			Redirect_Notice::queue( $this->slug, 'saved' );
		} else {
			Redirect_Notice::queue( $this->slug, 'warning', array( 'step' => $step ) );
		}
		wp_safe_redirect( $this->step_url( $next ) );
		exit;
	}

	/**
	 * The admin-post handler: skip the wizard from the server-rendered confirm (no JS).
	 *
	 * Nonce and capability as ajax_skip(); acts only on `confirmed=1`, which only
	 * the confirm form sends — anything else goes back to that confirm and
	 * writes nothing. The same write as ajax_skip() (mark_setup_complete()).
	 */
	public function admin_post_skip(): void {
		check_admin_referer( 'dpma_wizard', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to run setup.', 'dantian-policy-management' ), '', array( 'response' => 403 ) );
		}

		if ( ! $this->skip_is_confirmed() ) {
			wp_safe_redirect( $this->skip_confirm_url() );
			exit;
		}

		$this->mark_setup_complete();
		wp_safe_redirect( admin_url( 'admin.php?page=dpma-settings' ) );
		exit;
	}

	/**
	 * Whether the request carries the Skip confirmation, `confirmed=1`.
	 *
	 * Skipping is one-way, so both transports (admin_post_skip(), ajax_skip()) ask
	 * the same question before writing. Called after each has verified the nonce
	 * with its own transport's check; the nonce is verified again here, beside the
	 * read it guards, so that without it nothing is read.
	 *
	 * @return bool
	 */
	private function skip_is_confirmed(): bool {
		if ( ! isset( $_POST['nonce'], $_POST['confirmed'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'dpma_wizard' ) ) {
			return false;
		}

		return '1' === sanitize_key( wp_unslash( $_POST['confirmed'] ) );
	}

	/**
	 * Mark setup complete — the one write behind Finish and both Skip transports.
	 */
	private function mark_setup_complete(): void {
		update_option( 'dpma_setup_complete', true );
	}

	/**
	 * The message for a Content Types save that refused one or more slugs.
	 *
	 * Both transports use it: the script shows it as the step's error, the no-JS
	 * form as the step's notice. It names each refused field and the reason, so
	 * the operator knows what to change. A key that is not one of the step's slug
	 * fields is left out. The result is plain text; the caller escapes it for its
	 * output.
	 *
	 * @param array<string, string> $rejected Refused option => reason.
	 * @return string
	 */
	private function rejected_slugs_message( array $rejected ): string {
		$labels = array(
			'dpma_document_cpt'          => __( 'Document post type', 'dantian-policy-management' ),
			'dpma_faq_cpt'               => __( 'FAQ post type', 'dantian-policy-management' ),
			'dpma_document_type_tax'     => __( 'Document type taxonomy', 'dantian-policy-management' ),
			'dpma_document_category_tax' => __( 'Document category taxonomy', 'dantian-policy-management' ),
			'dpma_document_tag_tax'      => __( 'Document tag taxonomy', 'dantian-policy-management' ),
		);

		$parts = array( __( 'Some slugs could not be saved.', 'dantian-policy-management' ) );
		foreach ( $rejected as $option => $reason ) {
			if ( ! isset( $labels[ $option ] ) ) {
				continue;
			}
			$parts[] = sprintf(
				/* translators: 1: the name of the slug field, 2: why its value was refused */
				__( '%1$s: %2$s', 'dantian-policy-management' ),
				$labels[ $option ],
				(string) $reason
			);
		}

		return implode( ' ', $parts );
	}

	/**
	 * Write one setting a step saves, unless only an administrator may change it.
	 *
	 * F-S8-01 — both wizard transports write options directly, outside
	 * options.php. The boot-time gate ({@see Settings_Policy::register()}) keeps
	 * an administrator-only option's stored value for a user without
	 * `manage_options` whichever code writes it; checking here first lets the
	 * step say so instead of reporting "Saved". A refused value that would not
	 * have changed anything is not reported.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Value to store.
	 * @return void
	 */
	private function save_setting( string $option, $value ): void {
		if ( Settings_Policy::current_user_can_change_option( $option ) ) {
			update_option( $option, $value );
			return;
		}

		if ( maybe_serialize( $value ) !== maybe_serialize( get_option( $option ) ) ) {
			$this->refused_settings[] = $option;
		}
	}

	/**
	 * Whether a step should write an administrator-only control's setting.
	 *
	 * A user who may not change the setting sees its control disabled, and a
	 * disabled control posts nothing, so its absence means "not offered", not
	 * "off" or "none". A value that is posted anyway still goes to
	 * save_setting(), which refuses and reports it.
	 *
	 * @param array  $post   The step's fields, read by name.
	 * @param string $field  Request field name.
	 * @param string $option Option the field saves.
	 * @return bool
	 */
	private function should_save_field( array $post, string $field, string $option ): bool {
		return isset( $post[ $field ] ) || Settings_Policy::current_user_can_change_option( $option );
	}

	/**
	 * The step's answer for the script, with any refused settings reported.
	 *
	 * The script shows `warning` in place of "Saved"; `skipped` names the options.
	 *
	 * @param mixed $step_data The step's response data, or null.
	 * @return mixed
	 */
	private function with_refused_settings( $step_data ) {
		if ( array() === $this->refused_settings ) {
			return $step_data;
		}

		$step_data            = is_array( $step_data ) ? $step_data : array();
		$step_data['skipped'] = $this->refused_settings;
		$step_data['warning'] = trim( $this->admin_only_message() . ' ' . (string) ( $step_data['warning'] ?? '' ) );

		return $step_data;
	}

	/**
	 * The message for a step that left administrator-only settings unchanged.
	 *
	 * The same sentence the Settings screen shows for the same refusal.
	 *
	 * @return string
	 */
	private function admin_only_message(): string {
		return __( 'Some settings can only be changed by an administrator. Those values were not saved.', 'dantian-policy-management' );
	}

	/**
	 * Print ` disabled` on a control whose setting only an administrator may change.
	 *
	 * @param string $option Option the control saves.
	 * @return void
	 */
	private function admin_only_disabled_attr( string $option ): void {
		if ( ! Settings_Policy::current_user_can_change_option( $option ) ) {
			echo ' disabled';
		}
	}

	/**
	 * Print the read-only note under a control only an administrator may change.
	 *
	 * @param string $option Option the control saves.
	 * @return void
	 */
	private function render_admin_only_note( string $option ): void {
		if ( ! Settings_Policy::current_user_can_change_option( $option ) ) {
			printf(
				'<p class="description dpma-admin-only-note">%s</p>',
				esc_html__( 'Only an administrator can change this setting.', 'dantian-policy-management' )
			);
		}
	}

	/**
	 * The step before or after a step in the order the wizard shows them.
	 *
	 * Welcome, the saved steps, then Finish. The Audience step is passed over
	 * while acknowledgements are off, as the script passes over panels marked
	 * `data-depends-on="acks"`.
	 *
	 * @param string $step Step id.
	 * @param int    $dir  +1 for the next step, -1 for the previous one.
	 * @return string The adjacent step, or the step itself at either end.
	 */
	private function adjacent_step( string $step, int $dir ): string {
		$order = array_merge( array( 'welcome' ), self::STEPS, array( 'finish' ) );
		$index = array_search( $step, $order, true );
		if ( false === $index ) {
			return 'welcome';
		}

		$acks_on = \Dpma\Feature_Flags::is_ack_system_enabled();
		$total   = count( $order );
		for ( $i = $index + $dir; $i >= 0 && $i < $total; $i += $dir ) {
			if ( 'audience' === $order[ $i ] && ! $acks_on ) {
				continue;
			}
			return $order[ $i ];
		}
		return $step;
	}

	/**
	 * The wizard URL that opens on a given step.
	 *
	 * @param string $step Step id.
	 * @return string
	 */
	private function step_url( string $step ): string {
		return add_query_arg(
			array(
				'page' => $this->slug,
				'step' => $step,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * The wizard URL of the server-rendered Skip confirm (the no-JS Skip).
	 *
	 * @return string
	 */
	private function skip_confirm_url(): string {
		return add_query_arg(
			array(
				'page' => $this->slug,
				'skip' => 'confirm',
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Run one wizard step's save by its literal id; an unknown id does nothing.
	 *
	 * @param string $step   Step id.
	 * @param array  $fields The step's fields, read by name.
	 * @return mixed The step's response data, or null.
	 */
	private function dispatch_step( string $step, array $fields ) {
		return match ( $step ) {
			'content_types' => $this->save_step_content_types( $fields ),
			'branding'      => $this->save_step_branding( $fields ),
			'compliance'    => $this->save_step_compliance( $fields ),
			'visibility'    => $this->save_step_visibility( $fields ),
			'audience'      => $this->save_step_audience( $fields ),
			'email'         => $this->save_step_email( $fields ),
			'pages'         => $this->save_step_pages( $fields ),
			'features'      => $this->save_step_features( $fields ),
			'review'        => $this->save_step_review(),
			'finish'        => $this->save_step_finish(),
			default         => null,
		};
	}

	/**
	 * Read the fields one step saves from the request, each by name through the
	 * sanitiser its type names. A field absent from the request stays absent,
	 * so the helpers' isset()/empty() checks keep their meaning; an array where a
	 * single value belongs is dropped, as a malformed value.
	 *
	 * Called only from ajax_save_step() and admin_post_save_step(), after each
	 * has verified the nonce with its own transport's check (which answers a bad
	 * nonce in that transport's shape) and the capability. The nonce is verified
	 * again here, transport-neutrally, beside the reads it guards: without it
	 * nothing is read.
	 *
	 * @param string $step A step from STEPS, or 'finish'.
	 * @return array<string, mixed> Field => sanitised value.
	 */
	private function read_step_fields( string $step ): array {
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'dpma_wizard' ) ) {
			return array();
		}

		$fields = self::STEP_FIELDS[ $step ] ?? array();
		if ( 'pages' === $step ) {
			foreach ( array_keys( $this->get_wizard_page_definitions() ) as $key ) {
				$fields[ 'dpma_create_page_' . $key ] = 'bool';
				$fields[ 'dpma_page_title_' . $key ]  = 'text';
			}
		}

		$data = array();
		foreach ( $fields as $name => $type ) {
			if ( ! isset( $_POST[ $name ] ) || ( 'key_list' !== $type && is_array( $_POST[ $name ] ) ) ) {
				continue;
			}

			$data[ $name ] = match ( $type ) {
				'hex'      => (string) sanitize_hex_color( sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) ),
				'int'      => absint( wp_unslash( $_POST[ $name ] ) ),
				'bool'     => rest_sanitize_boolean( sanitize_text_field( wp_unslash( $_POST[ $name ] ) ) ),
				'key_list' => array_map( 'sanitize_key', (array) wp_unslash( $_POST[ $name ] ) ),
				default    => sanitize_text_field( wp_unslash( $_POST[ $name ] ) ),
			};
		}

		return $data;
	}

	/**
	 * AJAX handler: skip/dismiss wizard.
	 */
	public function ajax_skip(): void {
		check_ajax_referer( 'dpma_wizard', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			// F3-17 — the `message` key is what the wizard JS shows the user, so it
			// is a user-facing string and must be translated like every other
			// message in this class.
			wp_send_json_error( array( 'message' => __( 'You do not have permission to run setup.', 'dantian-policy-management' ) ), 403 );
		}

		// The script sends `confirmed=1` once the user has confirmed the dialog,
		// as the no-JS confirm form does; a bare request must not skip the wizard.
		if ( ! $this->skip_is_confirmed() ) {
			wp_send_json_error( array( 'message' => __( 'Setup was not skipped because the request was not confirmed. Please try again.', 'dantian-policy-management' ) ), 400 );
		}

		$this->mark_setup_complete();
		wp_send_json_success();
	}

	/**
	 * Save content types step.
	 *
	 * Valid slugs are saved; a refused one is reported, not saved. The caller
	 * turns the refusals into its transport's answer (a JSON error for the
	 * script, a notice on the step for the no-JS form).
	 *
	 * @param array $post The step's fields, read by name.
	 * @return array{rejected: array<string, string>}|null The refused options and why, or null.
	 */
	private function save_step_content_types( array $post ): ?array {
		// CPT and taxonomy slug options — every value is a slug, sanitised with
		// sanitize_key(). $post is the nonce-verified, unslashed request read by read_step_fields().
		$option_keys = array(
			'dpma_document_cpt',
			'dpma_faq_cpt',
			'dpma_document_type_tax',
			'dpma_document_category_tax',
			'dpma_document_tag_tax',
		);

		$rejected   = array();
		$candidates = array();

		foreach ( $option_keys as $option ) {
			if ( ! isset( $post[ $option ] ) ) {
				continue;
			}

			// F-S13-01 — only an administrator changes an identity key. A delegate's
			// control is disabled and posts nothing; a value posted anyway is
			// refused and reported by save_setting(), not judged as a slug.
			if ( ! Settings_Policy::current_user_can_change_option( $option ) ) {
				$this->save_setting( $option, sanitize_key( $post[ $option ] ) );
				continue;
			}

			// F3-07 — sanitize_key() alone is not enough. register_post_type()
			// returns WP_Error for a key over 20 characters (a taxonomy: 32), and
			// the type is never registered, which from the operator's side is
			// silent — the documents list, the hub, every shortcode and the REST
			// routes just go blank. A name WordPress reserves for its own types is
			// not refused by core at all: the plugin would adopt core's type, or
			// replace it with its own arguments, so Content_Keys::RESERVED is the
			// only guard.
			//
			// F-S19-04 — the reason also covers a key another option of the same
			// kind holds (Content_Keys::conflicting_option()). The keys accepted
			// so far count as pending, because the options are saved in this
			// order and Content_Keys::sanitize() checks each write against what is
			// stored by then. The two taxonomies the wizard does not offer count
			// at their stored keys.
			$reason = Content_Keys::rejection_reason( $option, (string) $post[ $option ], $candidates );

			if ( '' !== $reason ) {
				// Tell them, and leave the existing (working) value in place.
				// Silently substituting the default would look like the field
				// ignored their input.
				$rejected[ $option ] = $reason;
				continue;
			}

			$value = sanitize_key( $post[ $option ] );
			if ( '' !== $value ) {
				$candidates[ $option ] = $value;
			}
		}

		foreach ( $candidates as $option => $value ) {
			$this->save_setting( $option, $value );
		}

		return array() === $rejected ? null : array( 'rejected' => $rejected );
	}

	/**
	 * Save branding step. A rejected/missing colour whose CURRENTLY STORED
	 * value is also empty (the activator seeds these as '' — see F-2 in
	 * class-activator.php) self-heals to the design default instead of
	 * leaving that seed in place forever; a value the admin has already set
	 * is never silently overwritten.
	 *
	 * The response carries the same contrast warning the Settings screen shows
	 * when the primary colour is too light to read as text, plus the label note
	 * when the secondary colour is too light for a white label (the wizard JS
	 * surfaces `warning`, as it does for the audience step).
	 *
	 * @param array $post Request data.
	 * @return array{warning:string}
	 */
	private function save_step_branding( array $post ): array {
		$colours = array(
			'dpma_brand_colour_primary'   => '#0073aa',
			'dpma_brand_colour_secondary' => '#005a87',
		);

		foreach ( $colours as $option => $default ) {
			$value = sanitize_hex_color( $post[ $option ] ?? '' );
			if ( $value ) {
				$this->save_setting( $option, $value );
			} elseif ( empty( get_option( $option, '' ) ) ) {
				$this->save_setting( $option, $default );
			}
		}

		return array(
			'warning' => $this->branding_warning(),
		);
	}

	/**
	 * The stored brand colours' contrast notes, as one string ('' when none).
	 *
	 * The primary's note, then the secondary's label note (the Settings screen
	 * raises both), as one string: the wizard shows a single warning.
	 *
	 * @return string
	 */
	private function branding_warning(): string {
		$warnings = array_filter(
			array(
				Brand_Contrast::warning_message( (string) get_option( 'dpma_brand_colour_primary', '' ) ),
				Brand_Contrast::label_warning_message( (string) get_option( 'dpma_brand_colour_secondary', '' ) ),
			),
			static fn( string $note ): bool => '' !== $note
		);

		return implode( ' ', $warnings );
	}

	/**
	 * Save visibility step — the Default Target Audience (FREE-H3, D-4).
	 *
	 * A Restricted or Confidential document with no Target Audience is visible
	 * only to people who can edit documents, and Restricted is the shipped
	 * default level, so the step warns when it is left empty under such a level.
	 *
	 * @param array $post The step's fields, read by name.
	 * @return array{saved_roles:string[],warning:string}
	 */
	private function save_step_visibility( array $post ): array {
		// Administrator-only (F-S7-02): a delegate's disabled control posts nothing.
		if ( $this->should_save_field( $post, 'dpma_default_target_audience', 'dpma_default_target_audience' ) ) {
			$raw = isset( $post['dpma_default_target_audience'] ) && is_array( $post['dpma_default_target_audience'] )
				? $post['dpma_default_target_audience']
				: array();

			$all_roles = array_keys( wp_roles()->roles );
			$chosen    = array();
			foreach ( $raw as $role ) {
				$role = sanitize_key( (string) $role );
				if ( in_array( $role, $all_roles, true ) ) {
					$chosen[] = $role;
				}
			}
			$this->save_setting( 'dpma_default_target_audience', array_values( array_unique( $chosen ) ) );
		}

		// Read back what is stored: a refused value was not saved.
		$saved = array_values( array_map( 'strval', (array) get_option( 'dpma_default_target_audience', array() ) ) );

		return array(
			'saved_roles' => $saved,
			'warning'     => $this->visibility_warning( $saved ),
		);
	}

	/**
	 * The warning for an empty default Target Audience under a fail-closed level.
	 *
	 * @param string[] $saved The saved default Target Audience.
	 * @return string The warning, or '' when there is nothing to warn about.
	 */
	private function visibility_warning( array $saved ): string {
		$level = (string) get_option( 'dpma_default_confidentiality_level', 'restricted' );
		return ( array() === $saved && Visibility::is_fail_closed_level( $level ) )
			? __( 'No default Target Audience selected. New Restricted or Confidential documents will be visible only to people who can edit documents until a Target Audience is set on each one.', 'dantian-policy-management' )
			: '';
	}

	/**
	 * Save audience step — default ack target roles. UX review 2026-05-19
	 * Pass 4 — 2E-001 governance defaults.
	 */
	private function save_step_audience( array $post ): array {
		$raw = isset( $post['dpma_default_ack_target_roles'] ) ? $post['dpma_default_ack_target_roles'] : array();
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		$all_roles = array_keys( wp_roles()->roles );
		$sanitised = array();
		foreach ( $raw as $role ) {
			$role = sanitize_key( (string) $role );
			if ( in_array( $role, $all_roles, true ) ) {
				$sanitised[] = $role;
			}
		}
		$saved = array_values( array_unique( $sanitised ) );
		$this->save_setting( 'dpma_default_ack_target_roles', $saved );

		// UX-004 — warn when the default audience just saved is empty while the
		// acknowledgement system is on: "inherit default" documents would then
		// target nobody. The answer carries the sanitised list this step saved
		// (the local $saved), not a read back of the stored option, and the
		// client surfaces the warning.
		return array(
			'saved_roles' => $saved,
			'warning'     => $this->audience_warning( $saved ),
		);
	}

	/**
	 * The warning for an empty default acknowledgement audience while acknowledgements are on.
	 *
	 * @param string[] $saved The saved default acknowledgement audience.
	 * @return string The warning, or '' when there is nothing to warn about.
	 */
	private function audience_warning( array $saved ): string {
		return ( empty( $saved ) && \Dpma\Feature_Flags::is_ack_system_enabled() )
			? __( 'No default audience selected. Documents set to "inherit default" will not require acknowledgement from anyone until you choose at least one role.', 'dantian-policy-management' )
			: '';
	}

	/**
	 * Save compliance step: versioning and acknowledgement defaults.
	 *
	 * The two switches are checkboxes, and the no-JS form posts nothing for an
	 * unchecked one while the script posts an explicit 0, so an absent switch
	 * reads as off for both transports (F-S8-01).
	 */
	private function save_step_compliance( array $post ): void {
		$this->save_setting( 'dpma_enable_ack_system', ! empty( $post['dpma_enable_ack_system'] ) );

		if ( isset( $post['dpma_ack_default_period'] ) ) {
			$period = absint( $post['dpma_ack_default_period'] );
			if ( $period > 0 ) {
				$this->save_setting( 'dpma_ack_default_period', $period );
			}
		}

		// Administrator-only (F-S7-01): approval depends on it. A user who may not
		// change it sees the box disabled, so its absence means "not offered".
		if ( $this->should_save_field( $post, 'dpma_enable_versioning', 'dpma_enable_versioning' ) ) {
			$this->save_setting( 'dpma_enable_versioning', ! empty( $post['dpma_enable_versioning'] ) );
		}
	}

	/**
	 * Save pages step — creates the selected WordPress pages with the
	 * chosen shortcodes as content. Idempotent: if a page for a shortcode
	 * already exists it is skipped. Stores created page IDs in options so
	 * future wizard runs can skip them. Returns the full list of wizard pages
	 * (created now + prior runs) so JS can patch the Review panel.
	 * UX review 2026-05-19 Tier-4 — Pages step.
	 *
	 * @return array{pages?: array<array{title:string,url:string}>, pages_by_key?: array<string,array{title:string,url:string}>, warning?: string}|null
	 */
	private function save_step_pages( array $post ): ?array {
		$shortcode_map = $this->get_wizard_page_definitions();

		// dpma_manage_settings is a custom capability a site owner can delegate; it
		// says nothing about publishing pages. Hold the wizard to the capability of
		// the action it performs.
		$page_type         = get_post_type_object( 'page' );
		$can_publish_pages = $page_type && current_user_can( $page_type->cap->publish_posts );
		$publish_blocked   = false;

		foreach ( $shortcode_map as $key => $def ) {
			if ( empty( $post[ 'dpma_create_page_' . $key ] ) ) {
				continue;
			}

			if ( ! $can_publish_pages ) {
				$publish_blocked = true;
				continue;
			}

			// Skip if a prior run created it and it still exists.
			if ( 0 !== $this->live_wizard_page_id( $key ) ) {
				continue;
			}

			$title = isset( $post[ 'dpma_page_title_' . $key ] )
				? sanitize_text_field( $post[ 'dpma_page_title_' . $key ] )
				: $def['title'];

			if ( '' === $title ) {
				$title = $def['title'];
			}

			$this->create_wizard_page( $key, $title, $def['shortcode'] );
		}

		// Owner ruling F3: the choice to send staff to My Acknowledgements at login.
		// Absent means the control was not drawn, so the stored setting stays; the
		// script posts 1 or 0, and the no-JS form posts the control's 0 then its 1.
		if ( isset( $post['dpma_wizard_login_routing'] ) ) {
			$this->save_setting( Login_Routing::OPTION, ! empty( $post['dpma_wizard_login_routing'] ) );
		}

		// Build the pages list for the Review panel DOM patch (JS uses this),
		// plus a key-addressed map so the Finish panel can swap its "create a
		// page" instructions for "ready — view it" links (both panels are
		// server-rendered at page load, before these pages exist, so JS patches
		// them from this AJAX response). The JS writes the titles with
		// textContent, and get_the_title() is HTML-context (texturized,
		// entity-encoded), so they are decoded at this JSON boundary.
		$pages_for_review = array();
		$pages_by_key     = array();
		foreach ( $this->get_wizard_page_definitions() as $pkey => $pdef ) {
			$pid = $this->live_wizard_page_id( (string) $pkey );
			if ( $pid ) {
				$entry              = array(
					'title' => Json_Text::plain( get_the_title( $pid ) ),
					'url'   => (string) get_permalink( $pid ),
				);
				$pages_for_review[] = $entry;
				$pages_by_key[ $pkey ] = $entry;
			}
		}

		$result = array();
		if ( ! empty( $pages_for_review ) ) {
			$result['pages']        = $pages_for_review;
			$result['pages_by_key'] = $pages_by_key;
		}
		if ( $publish_blocked ) {
			$result['warning'] = $this->publish_blocked_warning();
		}

		return array() === $result ? null : $result;
	}

	/**
	 * Draw the Pages step's login-routing choice: send staff who owe
	 * acknowledgements to My Acknowledgements when they log in (owner ruling F3).
	 *
	 * Drawn only when the wizard offers a My Acknowledgements page, which is the
	 * page Login_Routing::target_url() prefers. Ticked by default; a site that has
	 * already stored a choice sees it kept. A plain checkbox, so it works without
	 * JS: the hidden 0 before it makes an unticked box post "off" (the script skips
	 * hidden fields and posts the checkbox as 1 or 0 itself).
	 *
	 * @param array<string, array<string, mixed>> $page_definitions The Pages step's page definitions.
	 */
	private function render_login_routing_row( array $page_definitions ): void {
		if ( ! isset( $page_definitions['my_acks'] ) ) {
			return;
		}

		$stored = get_option( Login_Routing::OPTION, null );
		$ticked = null === $stored ? true : (bool) $stored;
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Staff login', 'dantian-policy-management' ); ?></th>
			<td>
				<input type="hidden" name="dpma_wizard_login_routing" value="0" />
				<label for="dpma_wizard_login_routing">
					<input type="checkbox"
						id="dpma_wizard_login_routing"
						name="dpma_wizard_login_routing"
						value="1"
						aria-describedby="dpma_wizard_login_routing_help"
						<?php checked( $ticked ); ?>/>
					<?php esc_html_e( 'Send staff who owe acknowledgements to My Acknowledgements when they log in', 'dantian-policy-management' ); ?>
				</label>
				<p class="description" id="dpma_wizard_login_routing_help"><?php esc_html_e( 'Applies to people who cannot edit posts. Anyone who follows a login link to a specific page still goes there. You can change this later in Settings.', 'dantian-policy-management' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * The warning for a Pages step whose user cannot publish pages.
	 *
	 * @return string
	 */
	private function publish_blocked_warning(): string {
		return __( 'Your account cannot publish pages, so the selected pages were not created. Ask an administrator to create them.', 'dantian-policy-management' );
	}

	/**
	 * The page the wizard created for a key, when it still exists as a live page.
	 *
	 * The stored page ID is only a pointer: an admin who trashes or deletes the
	 * page leaves it dangling, and anything that read the option alone would treat
	 * that page as present forever (the Pages step would never recreate it and
	 * the setup nag would latch off). Only a published or private page counts.
	 *
	 * @param string $key Page definition key (hub, my_acks, …).
	 * @return int Page ID, or 0 when none was created or it is gone.
	 */
	private function live_wizard_page_id( string $key ): int {
		return Wizard_Pages::live_page_id( $key );
	}

	/**
	 * Create one wizard page unless a concurrent request is already creating it.
	 *
	 * The existence check and the insert are not atomic, so two submits of the
	 * Pages step could each pass the check and create a duplicate. A per-key lock
	 * (core's atomic WP_Upgrader::create_lock(), an INSERT IGNORE on the options
	 * table) lets only one through; the loser leaves the page to the winner, and
	 * the winner's result is re-checked under the lock.
	 *
	 * @param string $key       Page definition key.
	 * @param string $title     Page title.
	 * @param string $shortcode Page content (the shortcode).
	 */
	private function create_wizard_page( string $key, string $title, string $shortcode ): void {
		if ( ! class_exists( 'WP_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		$lock = 'dpma_wizard_page_' . $key;
		if ( ! \WP_Upgrader::create_lock( $lock, MINUTE_IN_SECONDS ) ) {
			return;
		}

		try {
			// A concurrent request may have finished since this request cached its options.
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( $lock, 'options' );
			if ( 0 !== $this->live_wizard_page_id( $key ) ) {
				return;
			}

			$post_id = wp_insert_post(
				array(
					'post_title'   => $title,
					'post_content' => $shortcode,
					'post_status'  => 'publish',
					'post_type'    => 'page',
					'post_author'  => get_current_user_id(),
				),
				true
			);

			if ( is_wp_error( $post_id ) ) {
				return;
			}

			update_option( 'dpma_wizard_page_' . $key, $post_id );

			// Wire the hub page option so the plugin knows where the hub lives.
			if ( 'hub' === $key ) {
				update_option( 'dpma_hub_page', $post_id );
			}
		} finally {
			\WP_Upgrader::release_lock( $lock );
		}
	}

	/**
	 * Return the shortcode page definitions used by the Pages wizard step.
	 *
	 * Each entry: key → [ 'title', 'shortcode', 'description', 'recommended' ].
	 *
	 * @return array<string, array{title:string, shortcode:string, description:string, recommended:bool}>
	 */
	private function get_wizard_page_definitions(): array {
		$defaults = array(
			'hub'            => array(
				'title'       => __( 'Document Hub', 'dantian-policy-management' ),
				'shortcode'   => '[dpma_hub]',
				'description' => __( 'The main document discovery page — search, browse, and read policies.', 'dantian-policy-management' ),
				'recommended' => true,
			),
			'my_acks'        => array(
				'title'       => __( 'My Acknowledgements', 'dantian-policy-management' ),
				'shortcode'   => '[dpma_my_acknowledgements]',
				'description' => __( 'Shows each logged-in user their own acknowledgement history.', 'dantian-policy-management' ),
				'recommended' => true,
			),
			'pending_approvals' => array(
				'title'       => __( 'Pending Approvals', 'dantian-policy-management' ),
				'shortcode'   => '[dpma_pending_approvals]',
				'description' => __( 'Frontend page for document owners to approve or reject pending version changes.', 'dantian-policy-management' ),
				'recommended' => false,
			),
		);

		return $defaults;
	}

	/**
	 * Save features step — toggles opt-in features configured in the wizard.
	 */
	private function save_step_features( array $post ): void {
		// Edit Suggestions toggle.
		$enable_suggestions = ! empty( $post['dpma_wizard_enable_suggestions'] );
		$this->save_setting( 'dpma_enable_suggestions', $enable_suggestions );

		// R5: flipping the toggle alone leaves the feature dark for everyone
		// but administrators — Edit_Suggestions::user_can_suggest() also
		// requires the per-document-type role matrix
		// (`dpma_doctype_suggestion_roles`), which is empty on a cold install
		// with no cue that a second configuration step is needed. Seed it now
		// so "enabled" actually means "usable".
		if ( $enable_suggestions ) {
			$this->maybe_seed_suggestion_roles();
		}

		// Page Gating toggle — administrator-only (F-S12-01).
		if ( $this->should_save_field( $post, 'dpma_wizard_enable_page_gating', 'dpma_enable_page_gating' ) ) {
			$this->save_setting( 'dpma_enable_page_gating', ! empty( $post['dpma_wizard_enable_page_gating'] ) );
		}
	}

	/**
	 * Seed the per-document-type Edit Suggestion role matrix from the
	 * wizard's Audience step selection, when Edit Suggestions has just been
	 * enabled and no matrix has been configured yet (R5).
	 *
	 * Shape must match what Edit_Suggestions::user_can_suggest() reads and
	 * what Trait_Settings_Sanitize::sanitize_doctype_suggestion_roles()
	 * writes: `array( '<doctype-term-slug>' => array( '<role-slug>', … ) )`,
	 * keyed by the current terms of the document-type taxonomy, plus the
	 * "Other (no type)" row (Content_Keys::UNTYPED_DOCUMENT_TYPE) for documents
	 * with no type (FREE-M3, C3).
	 *
	 * Only seeds when the matrix is currently empty — never overwrites roles
	 * an admin has already configured explicitly (re-running the wizard, or
	 * a prior visit to Settings → Features). If there is no sensible
	 * audience to seed with (nothing selected on the Audience step) or the
	 * document types cannot be read, this is a no-op; Edit_Suggestions renders
	 * an admin notice covering that remaining gap. With no document-type terms
	 * yet, only the untyped row is seeded.
	 */
	private function maybe_seed_suggestion_roles(): void {
		if ( ! empty( get_option( 'dpma_doctype_suggestion_roles', array() ) ) ) {
			return;
		}

		$audience_roles = (array) get_option( 'dpma_default_ack_target_roles', array() );
		$audience_roles = array_values( array_unique( array_filter( array_map( 'sanitize_key', $audience_roles ) ) ) );

		if ( empty( $audience_roles ) ) {
			return;
		}

		$document_type_tax = Content_Keys::document_type();
		// Only the slugs are read, so no term object is built and no term meta is
		// loaded. Unbounded on purpose: every type is seeded.
		$slugs = get_terms(
			array(
				'taxonomy'               => $document_type_tax,
				'hide_empty'             => false,
				'fields'                 => 'slugs',
				'update_term_meta_cache' => false,
			)
		);

		// A failed term read seeds nothing: the matrix seeds only while empty, so a
		// partial seed here would stop the full one on a later run.
		if ( is_wp_error( $slugs ) ) {
			return;
		}

		$matrix = array();
		foreach ( $slugs as $slug ) {
			// Forms take no suggestions (Edit_Suggestions::may_suggest_on()), and the
			// Suggestion Roles grid draws no Form row, so seeding one would store a
			// key nobody can see. Same slug test as the grid.
			if ( Document_Template::FORM_TYPE_SLUG === (string) $slug ) {
				continue;
			}
			$matrix[ (string) $slug ] = $audience_roles;
		}
		$matrix[ Content_Keys::UNTYPED_DOCUMENT_TYPE ] = $audience_roles;

		// Journey F-1: register_setting()'s sanitizer runs on update_option()
		// too, and its representability gate (P-M1) treats input WITHOUT the
		// [__present] marker as "grid not rendered" and preserves the stored
		// value — silently discarding this programmatic seed. Carry the marker
		// so the sanitizer accepts the seed (it strips the marker on output).
		$matrix['__present'] = '1';

		$this->save_setting( 'dpma_doctype_suggestion_roles', $matrix );
	}

	/**
	 * Save review step — no-op (Review is a summary screen with nothing to persist).
	 */
	private function save_step_review(): void {
		// Intentionally empty — Review is a summary screen with nothing to persist.
	}

	/**
	 * Save email step.
	 */
	private function save_step_email( array $post ): void {
		if ( isset( $post['dpma_email_from_name'] ) ) {
			$this->save_setting( 'dpma_email_from_name', sanitize_text_field( $post['dpma_email_from_name'] ) );
		}

		if ( isset( $post['dpma_email_from_address'] ) ) {
			$raw   = trim( (string) $post['dpma_email_from_address'] );
			$email = sanitize_email( $raw );
			// Blank is a choice (use the WordPress default sender); a malformed
			// address is ignored, as before.
			if ( '' === $raw || is_email( $email ) ) {
				$this->save_setting( 'dpma_email_from_address', '' === $raw ? '' : $email );
			}
		}
	}

	/**
	 * Save finish step — mark wizard complete.
	 */
	private function save_step_finish(): void {
		$this->mark_setup_complete();
	}

	/**
	 * The Welcome panel's "We'll walk through" list: one line per wizard step, in
	 * STEPS order, so the list cannot drift from the steps. The closing `review`
	 * step is the wizard's own confirmation and has no line.
	 *
	 * @return array<string,string> Step id => summary.
	 */
	private function welcome_summaries(): array {
		$summaries = array(
			'content_types' => __( 'Content type slugs (documents & FAQs)', 'dantian-policy-management' ),
			'branding'      => __( 'Brand colours', 'dantian-policy-management' ),
			'compliance'    => __( 'Compliance — versioning and acknowledgements', 'dantian-policy-management' ),
			'visibility'    => __( 'Default target audience — who can open new documents', 'dantian-policy-management' ),
			'audience'      => __( 'Default audience — who must acknowledge each document', 'dantian-policy-management' ),
			'email'         => __( 'Email sender configuration', 'dantian-policy-management' ),
			'pages'         => __( 'Create the key pages with shortcodes pre-installed', 'dantian-policy-management' ),
			'features'      => __( 'Optional features', 'dantian-policy-management' ),
		);

		$ordered = array();
		foreach ( self::STEPS as $step ) {
			if ( isset( $summaries[ $step ] ) ) {
				$ordered[ $step ] = $summaries[ $step ];
			}
		}
		return $ordered;
	}

	/**
	 * Render the wizard page.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			Refusal::deny( __( 'You do not have permission to access this page.', 'dantian-policy-management' ) );
		}

		// The no-JS Skip: the Skip link opens this confirm; the script opens the
		// same form in a dialog instead.
		if ( ! $this->finish_view && 'confirm' === Request::get_key( 'skip', array( 'confirm' ) ) ) {
			$this->render_skip_page();
			return;
		}

		$current_settings = $this->get_current_values();

		// Progress dots: Welcome is the intro and gets its own dot at the start;
		// Finish is the success screen and does not appear.
		$progress_ids = self::STEPS;
		array_unshift( $progress_ids, 'welcome' );

		// The panel the server shows: `?step=` (each step's link and each form's
		// redirect carry it), so the wizard works one full page per step without
		// JS. The script starts from this panel and switches panels itself.
		$active_step  = $this->finish_view ? 'finish' : Request::get_key( 'step', $progress_ids, 'welcome' );
		$active_index = 'finish' === $active_step ? count( $progress_ids ) : (int) array_search( $active_step, $progress_ids, true );
		$post_url     = admin_url( 'admin-post.php' );
		$nonce        = wp_create_nonce( 'dpma_wizard' );

		$step_labels = array(
			'welcome'       => __( 'Welcome', 'dantian-policy-management' ),
			'content_types' => __( 'Content', 'dantian-policy-management' ),
			'branding'      => __( 'Branding', 'dantian-policy-management' ),
			'audience'      => __( 'Audience', 'dantian-policy-management' ),
			'compliance'    => __( 'Compliance', 'dantian-policy-management' ),
			'visibility'    => __( 'Visibility', 'dantian-policy-management' ),
			'email'         => __( 'Email', 'dantian-policy-management' ),
			'pages'         => __( 'Pages', 'dantian-policy-management' ),
			'features'      => __( 'Features', 'dantian-policy-management' ),
			'review'        => __( 'Review', 'dantian-policy-management' ),
		);

		?>
		<div class="wrap dpma-setup-wizard dpma-admin-root" id="dpma-setup-wizard">
			<h1 class="screen-reader-text"><?php esc_html_e( 'Dantian Policy Management Setup Wizard', 'dantian-policy-management' ); ?></h1>

			<?php $this->render_step_notice(); ?>

			<?php
			/*
			 * A labelled <nav>, not role="progressbar": the step list is made of
			 * interactive buttons, and a progressbar's children are presentational
			 * (ARIA 1.2), so AT flattened them. aria-current="step" on the active
			 * button carries the position; there is no aria-valuenow to drift from
			 * the panel count (audit 2026-10-13, F-S5-05 / F-S5-06).
			 */
			?>
			<!-- Step navigation — one button per step panel, in panel order. -->
			<nav class="dpma-wizard-progress" aria-label="<?php esc_attr_e( 'Setup steps', 'dantian-policy-management' ); ?>">
				<?php
				/*
				 * The step buttons submit this GET form (`?page=…&step=<id>`), so a
				 * step already reached opens without JS; the script handles the
				 * click itself and never lets the form submit.
				 */
				?>
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>">
					<input type="hidden" name="page" value="<?php echo esc_attr( $this->slug ); ?>" />
					<ol class="dpma-wizard-steps">
						<?php
						foreach ( $progress_ids as $index => $sid ) :
							$item_class = 'dpma-wizard-steps__item';
							if ( $index < $active_index ) {
								$item_class .= ' is-complete';
							} elseif ( $index === $active_index ) {
								$item_class .= ' is-active';
							}
							echo '<li class="' . esc_attr( $item_class ) . '" data-step="' . esc_attr( $sid ) . '"';
							if ( 'audience' === $sid ) {
								echo ' data-depends-on="acks"';
							}
							echo '>';
							?>
								<?php
								/*
								 * A real <button>, not a bare <li>. The JS used to bind an
								 * Enter handler to the <li>, which has no tabindex and no
								 * role — so it could never be focused and the handler was
								 * unreachable dead code, while a mouse click on the step
								 * did nothing at all. A native button fires click for both
								 * Enter and Space, and `disabled` encodes the "only steps
								 * already reached are navigable" rule (audit 2026-08-12,
								 * JS-B-04).
								 */
								?>
								<?php
								echo '<button type="submit" name="step" value="' . esc_attr( $sid ) . '" class="dpma-wizard-steps__button"';
								if ( $index === $active_index ) {
									echo ' aria-current="step"';
								}
								echo ' ';
								disabled( $index > $active_index );
								echo '>';
								?>
									<span class="dpma-wizard-steps__label">
										<?php echo esc_html( $step_labels[ $sid ] ); ?>
									</span>
								</button>
							</li>
							<?php
	endforeach;
						?>
					</ol>
				</form>
			</nav>

			<!-- Step 1: Welcome -->
			<div class="dpma-wizard-panel<?php echo esc_attr( $this->active_class( 'welcome', $active_step ) ); ?>" data-step="welcome">
				<div class="dpma-wizard-panel__icon dashicons dashicons-book-alt"></div>
				<h2><?php esc_html_e( 'Welcome to Dantian Policy Management', 'dantian-policy-management' ); ?></h2>
				<p><?php esc_html_e( 'This quick setup wizard will help you configure the essential settings. It takes about five minutes and you can change everything later in the full settings panel.', 'dantian-policy-management' ); ?></p>
				<p><?php esc_html_e( 'We\'ll walk through:', 'dantian-policy-management' ); ?></p>
				<ul>
					<?php foreach ( $this->welcome_summaries() as $summary ) : ?>
						<li><?php echo esc_html( $summary ); ?></li>
					<?php endforeach; ?>
				</ul>

				<div class="dpma-wizard-actions">
					<a href="<?php echo esc_url( $this->step_url( $this->adjacent_step( 'welcome', 1 ) ) ); ?>" class="button button-primary dpma-wizard-next"><?php esc_html_e( 'Let\'s Go', 'dantian-policy-management' ); ?></a>
					<a href="<?php echo esc_url( $this->skip_confirm_url() ); ?>" class="button button-link dpma-wizard-skip"><?php esc_html_e( 'Skip setup — I\'ll configure manually', 'dantian-policy-management' ); ?></a>
				</div>
			</div>

			<!-- Step 2: Content Types -->
			<div class="dpma-wizard-panel<?php echo esc_attr( $this->active_class( 'content_types', $active_step ) ); ?>" data-step="content_types">
				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<?php $this->render_step_form_fields( 'content_types', $nonce ); ?>
				<h2><?php esc_html_e( 'Content Types', 'dantian-policy-management' ); ?></h2>
				<p><?php esc_html_e( 'These are internal names for your content, stored in your database. They do not change the addresses visitors see. The defaults work well for most sites.', 'dantian-policy-management' ); ?></p>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dpma_document_cpt"><?php esc_html_e( 'Document post type', 'dantian-policy-management' ); ?></label></th>
						<td>
							<input type="text" id="dpma_document_cpt" name="dpma_document_cpt" value="<?php echo esc_attr( $current_settings['dpma_document_cpt'] ); ?>" class="regular-text" pattern="[a-z0-9_-]+"<?php $this->admin_only_disabled_attr( 'dpma_document_cpt' ); ?> />
							<p class="description"><?php esc_html_e( 'Lowercase letters, numbers, hyphens, and underscores only.', 'dantian-policy-management' ); ?></p>
							<?php $this->render_admin_only_note( 'dpma_document_cpt' ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dpma_faq_cpt"><?php esc_html_e( 'FAQ post type', 'dantian-policy-management' ); ?></label></th>
						<td>
							<input type="text" id="dpma_faq_cpt" name="dpma_faq_cpt" value="<?php echo esc_attr( $current_settings['dpma_faq_cpt'] ); ?>" class="regular-text" pattern="[a-z0-9_-]+"<?php $this->admin_only_disabled_attr( 'dpma_faq_cpt' ); ?> />
							<?php $this->render_admin_only_note( 'dpma_faq_cpt' ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dpma_document_type_tax"><?php esc_html_e( 'Document type taxonomy', 'dantian-policy-management' ); ?></label></th>
						<td>
							<input type="text" id="dpma_document_type_tax" name="dpma_document_type_tax" value="<?php echo esc_attr( $current_settings['dpma_document_type_tax'] ); ?>" class="regular-text" pattern="[a-z0-9_-]+"<?php $this->admin_only_disabled_attr( 'dpma_document_type_tax' ); ?> />
							<?php $this->render_admin_only_note( 'dpma_document_type_tax' ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dpma_document_category_tax"><?php esc_html_e( 'Document category taxonomy', 'dantian-policy-management' ); ?></label></th>
						<td>
							<input type="text" id="dpma_document_category_tax" name="dpma_document_category_tax" value="<?php echo esc_attr( $current_settings['dpma_document_category_tax'] ); ?>" class="regular-text" pattern="[a-z0-9_-]+"<?php $this->admin_only_disabled_attr( 'dpma_document_category_tax' ); ?> />
							<?php $this->render_admin_only_note( 'dpma_document_category_tax' ); ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dpma_document_tag_tax"><?php esc_html_e( 'Document tag taxonomy', 'dantian-policy-management' ); ?></label></th>
						<td>
							<input type="text" id="dpma_document_tag_tax" name="dpma_document_tag_tax" value="<?php echo esc_attr( $current_settings['dpma_document_tag_tax'] ); ?>" class="regular-text" pattern="[a-z0-9_-]+"<?php $this->admin_only_disabled_attr( 'dpma_document_tag_tax' ); ?> />
							<?php $this->render_admin_only_note( 'dpma_document_tag_tax' ); ?>
						</td>
					</tr>
				</table>

				<div class="dpma-wizard-actions">
					<a href="<?php echo esc_url( $this->step_url( $this->adjacent_step( 'content_types', -1 ) ) ); ?>" class="button dpma-wizard-prev"><?php esc_html_e( 'Back', 'dantian-policy-management' ); ?></a>
					<button type="submit" class="button button-primary dpma-wizard-next" data-save="content_types"><?php esc_html_e( 'Save & Continue', 'dantian-policy-management' ); ?></button>
				</div>
				</form>
			</div>

			<!-- Step 3: Branding -->
			<div class="dpma-wizard-panel<?php echo esc_attr( $this->active_class( 'branding', $active_step ) ); ?>" data-step="branding">
				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<?php $this->render_step_form_fields( 'branding', $nonce ); ?>
				<h2><?php esc_html_e( 'Brand Colours', 'dantian-policy-management' ); ?></h2>
				<p><?php esc_html_e( 'These colours are used for buttons, links, and accents throughout the document hub.', 'dantian-policy-management' ); ?></p>
				<p class="description">
					<?php esc_html_e( 'Your brand colours are applied across the document hub, buttons, email accents, and exported PDFs. Add a logo and cover page under Settings → PDF Export.', 'dantian-policy-management' ); ?>
				</p>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dpma_brand_colour_primary"><?php esc_html_e( 'Primary colour', 'dantian-policy-management' ); ?></label></th>
						<td>
							<input type="color" id="dpma_brand_colour_primary" name="dpma_brand_colour_primary" value="<?php echo esc_attr( $current_settings['dpma_brand_colour_primary'] ); ?>" class="dpma-color-picker" data-default-color="#0073aa" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dpma_brand_colour_secondary"><?php esc_html_e( 'Secondary colour', 'dantian-policy-management' ); ?></label></th>
						<td>
							<input type="color" id="dpma_brand_colour_secondary" name="dpma_brand_colour_secondary" value="<?php echo esc_attr( $current_settings['dpma_brand_colour_secondary'] ); ?>" class="dpma-color-picker" data-default-color="#005a87" />
						</td>
					</tr>
				</table>

				<div class="dpma-wizard-actions">
					<a href="<?php echo esc_url( $this->step_url( $this->adjacent_step( 'branding', -1 ) ) ); ?>" class="button dpma-wizard-prev"><?php esc_html_e( 'Back', 'dantian-policy-management' ); ?></a>
					<button type="submit" class="button button-primary dpma-wizard-next" data-save="branding"><?php esc_html_e( 'Save & Continue', 'dantian-policy-management' ); ?></button>
				</div>
				</form>
			</div>

			<!-- Step 4: Compliance -->
			<div class="dpma-wizard-panel<?php echo esc_attr( $this->active_class( 'compliance', $active_step ) ); ?>" data-step="compliance">
				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<?php $this->render_step_form_fields( 'compliance', $nonce ); ?>
				<h2><?php esc_html_e( 'Compliance', 'dantian-policy-management' ); ?></h2>
				<p><?php esc_html_e( 'Set how document versioning and acknowledgements behave.', 'dantian-policy-management' ); ?></p>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Version control', 'dantian-policy-management' ); ?></th>
						<td>
							<fieldset>
								<label>
									<input type="checkbox" name="dpma_enable_versioning" value="1" <?php checked( $current_settings['dpma_enable_versioning'] ); ?><?php $this->admin_only_disabled_attr( 'dpma_enable_versioning' ); ?> />
									<?php esc_html_e( 'Enable document versioning', 'dantian-policy-management' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'Track document changes with version history and optional approval workflows.', 'dantian-policy-management' ); ?></p>
								<?php $this->render_admin_only_note( 'dpma_enable_versioning' ); ?>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Acknowledgement system', 'dantian-policy-management' ); ?></th>
						<td>
							<fieldset>
								<label>
									<input type="checkbox" name="dpma_enable_ack_system" value="1" <?php checked( $current_settings['dpma_enable_ack_system'] ); ?> />
									<?php esc_html_e( 'Enable document acknowledgements', 'dantian-policy-management' ); ?>
								</label>
								<p class="description"><?php esc_html_e( 'Allow documents to require user acknowledgement with expiry tracking.', 'dantian-policy-management' ); ?></p>
							</fieldset>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dpma_ack_default_period"><?php esc_html_e( 'Default acknowledgement period', 'dantian-policy-management' ); ?></label></th>
						<td>
							<input type="number" id="dpma_ack_default_period" name="dpma_ack_default_period" value="<?php echo esc_attr( $current_settings['dpma_ack_default_period'] ); ?>" min="1" max="3650" class="small-text" />
							<span><?php esc_html_e( 'days', 'dantian-policy-management' ); ?></span>
							<p class="description"><?php esc_html_e( 'How long an acknowledgement remains valid before re-acknowledgement is required.', 'dantian-policy-management' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Reminders', 'dantian-policy-management' ); ?></th>
						<td>
							<p class="description">
								<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: link to the Acknowledgements & Notifications settings tab */
										__( 'Reminder schedules are configured under %s — both renewal reminders and outstanding-acknowledgement nudges.', 'dantian-policy-management' ),
										'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=compliance' ) ) . '">' . esc_html__( 'Settings → Acknowledgements & Notifications', 'dantian-policy-management' ) . '</a>'
									),
									self::LINK_KSES
								);
								?>
							</p>
						</td>
					</tr>
				</table>

				<div class="dpma-wizard-actions">
					<a href="<?php echo esc_url( $this->step_url( $this->adjacent_step( 'compliance', -1 ) ) ); ?>" class="button dpma-wizard-prev"><?php esc_html_e( 'Back', 'dantian-policy-management' ); ?></a>
					<button type="submit" class="button button-primary dpma-wizard-next" data-save="compliance"><?php esc_html_e( 'Save & Continue', 'dantian-policy-management' ); ?></button>
				</div>
				</form>
			</div>

			<!-- Step 5: Visibility — FREE-H3 / D-4 default Target Audience -->
			<?php
			// Never saved: pre-select Subscriber, the role the Audience step below
			// pre-selects too, so a click-through gives documents a Target Audience
			// that covers who must acknowledge them. Once saved (even empty), kept.
			$saved_visibility   = get_option( 'dpma_default_target_audience', null );
			$current_visibility = is_array( $saved_visibility ) ? $saved_visibility : array( 'subscriber' );
			?>
			<div class="dpma-wizard-panel<?php echo esc_attr( $this->active_class( 'visibility', $active_step ) ); ?>" data-step="visibility">
				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<?php $this->render_step_form_fields( 'visibility', $nonce ); ?>
				<h2><?php esc_html_e( 'Default Target Audience', 'dantian-policy-management' ); ?></h2>
				<p><?php esc_html_e( 'Pick the roles that can open a new document by default. New and imported documents start with this Target Audience; you can change it on each document.', 'dantian-policy-management' ); ?></p>
				<p class="description"><?php esc_html_e( 'A Restricted or Confidential document with no Target Audience is visible only to people who can edit documents. Internal Use documents with no Target Audience are visible to every signed-in user.', 'dantian-policy-management' ); ?></p>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Can open new documents', 'dantian-policy-management' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php esc_html_e( 'Roles a new document is visible to by default', 'dantian-policy-management' ); ?></legend>
								<?php foreach ( wp_roles()->roles as $role_slug => $role ) : ?>
									<label class="dpma-choice-label">
										<input type="checkbox"
											name="dpma_default_target_audience[]"
											value="<?php echo esc_attr( (string) $role_slug ); ?>"
											<?php checked( in_array( (string) $role_slug, array_map( 'strval', $current_visibility ), true ) ); ?><?php $this->admin_only_disabled_attr( 'dpma_default_target_audience' ); ?> />
										<?php echo esc_html( translate_user_role( $role['name'] ) ); ?>
									</label>
								<?php endforeach; ?>
								<?php $this->render_admin_only_note( 'dpma_default_target_audience' ); ?>
							</fieldset>
						</td>
					</tr>
				</table>

				<div class="dpma-wizard-actions">
					<a href="<?php echo esc_url( $this->step_url( $this->adjacent_step( 'visibility', -1 ) ) ); ?>" class="button dpma-wizard-prev"><?php esc_html_e( 'Back', 'dantian-policy-management' ); ?></a>
					<button type="submit" class="button button-primary dpma-wizard-next" data-save="visibility"><?php esc_html_e( 'Save & Continue', 'dantian-policy-management' ); ?></button>
				</div>
				</form>
			</div>

			<!-- Step 6: Audience — UX review 2026-05-19 Pass 4 — 2E-001 -->
			<?php
			// first-run R-4c: on a brand-new install (option never set) pre-select
			// a sensible default — Subscriber, the canonical "staff member" role —
			// so a user who clicks straight through the wizard still gets a working
			// default audience instead of none. Once saved (even empty), respect it.
			$saved_audience   = get_option( 'dpma_default_ack_target_roles', null );
			$current_audience = is_array( $saved_audience )
				? $saved_audience
				: array( 'subscriber' );
			$all_roles        = wp_roles()->roles;
			// Skip Administrator from the default-pick (admins always count
			// implicitly; we don't want the wizard to feel like it forces it).
			?>
			<div class="dpma-wizard-panel<?php echo esc_attr( $this->active_class( 'audience', $active_step ) ); ?>" data-step="audience" data-depends-on="acks">
				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<?php $this->render_step_form_fields( 'audience', $nonce ); ?>
				<h2><?php esc_html_e( 'Default Audience', 'dantian-policy-management' ); ?></h2>
				<p><?php esc_html_e( 'Pick the roles that must acknowledge documents by default. New documents will start with this audience; you can override per document later.', 'dantian-policy-management' ); ?></p>
				<p class="description"><?php esc_html_e( 'Only applies when acknowledgements are enabled above.', 'dantian-policy-management' ); ?></p>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Required to acknowledge', 'dantian-policy-management' ); ?></th>
						<td>
							<fieldset>
								<?php
								foreach ( $all_roles as $role_slug => $role ) :
									$role_slug = (string) $role_slug;
									$is_admin  = ( 'administrator' === $role_slug );
									$is_checked = in_array( $role_slug, $current_audience, true );
									?>
									<label class="dpma-choice-label">
										<input type="checkbox"
											name="dpma_default_ack_target_roles[]"
											value="<?php echo esc_attr( $role_slug ); ?>"
											<?php checked( $is_checked ); ?> />
										<?php echo esc_html( translate_user_role( $role['name'] ) ); ?>
										<?php if ( $is_admin ) : ?>
											<em class="description dpma-u-ms-4">
												<?php esc_html_e( '(administrators always have access regardless)', 'dantian-policy-management' ); ?>
											</em>
										<?php endif; ?>
									</label>
								<?php endforeach; ?>
								<p class="description">
									<?php esc_html_e( 'Selected roles will be the default acknowledgement audience for new documents. You can change a document\'s audience per-document at any time.', 'dantian-policy-management' ); ?>
								</p>
							</fieldset>
						</td>
					</tr>
				</table>

				<div class="dpma-wizard-actions">
					<a href="<?php echo esc_url( $this->step_url( $this->adjacent_step( 'audience', -1 ) ) ); ?>" class="button dpma-wizard-prev"><?php esc_html_e( 'Back', 'dantian-policy-management' ); ?></a>
					<button type="submit" class="button button-primary dpma-wizard-next" data-save="audience"><?php esc_html_e( 'Save & Continue', 'dantian-policy-management' ); ?></button>
				</div>
				</form>
			</div>

			<!-- Step 7: Email -->
			<div class="dpma-wizard-panel<?php echo esc_attr( $this->active_class( 'email', $active_step ) ); ?>" data-step="email">
				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<?php $this->render_step_form_fields( 'email', $nonce ); ?>
				<h2><?php esc_html_e( 'Email Configuration', 'dantian-policy-management' ); ?></h2>
				<p><?php esc_html_e( 'Set the sender details for all plugin emails (reminders, approval requests, compliance reminders).', 'dantian-policy-management' ); ?></p>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dpma_email_from_name"><?php esc_html_e( 'From name', 'dantian-policy-management' ); ?></label></th>
						<td>
							<input type="text" id="dpma_email_from_name" name="dpma_email_from_name" value="<?php echo esc_attr( $current_settings['dpma_email_from_name'] ); ?>" class="regular-text" />
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="dpma_email_from_address"><?php esc_html_e( 'From email address', 'dantian-policy-management' ); ?></label></th>
						<td>
							<input type="email" id="dpma_email_from_address" name="dpma_email_from_address" value="<?php echo esc_attr( $current_settings['dpma_email_from_address'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr_x( 'policies@your-organisation.org', 'Example sender email address', 'dantian-policy-management' ); ?>" aria-describedby="dpma_email_from_address_help" />
							<p class="description" id="dpma_email_from_address_help"><?php esc_html_e( 'Use a shared mailbox rather than a personal address. Leave it blank to use WordPress\'s default sender; your mail host or SMTP plugin may need that address allowed.', 'dantian-policy-management' ); ?></p>
						</td>
					</tr>
				</table>

				<div class="dpma-wizard-actions">
					<a href="<?php echo esc_url( $this->step_url( $this->adjacent_step( 'email', -1 ) ) ); ?>" class="button dpma-wizard-prev"><?php esc_html_e( 'Back', 'dantian-policy-management' ); ?></a>
					<button type="submit" class="button button-primary dpma-wizard-next" data-save="email"><?php esc_html_e( 'Save & Continue', 'dantian-policy-management' ); ?></button>
				</div>
				</form>
			</div>

			<!-- Pages step — auto-create shortcode pages — UX review 2026-05-19 Tier-4 -->
			<?php
			$page_definitions = $this->get_wizard_page_definitions();
			?>
			<div class="dpma-wizard-panel<?php echo esc_attr( $this->active_class( 'pages', $active_step ) ); ?>" data-step="pages">
				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<?php $this->render_step_form_fields( 'pages', $nonce ); ?>
				<h2><?php esc_html_e( 'Set Up Your Pages', 'dantian-policy-management' ); ?></h2>
				<p><?php esc_html_e( 'Create the key WordPress pages for your users. We\'ll add the right shortcode to each page so it\'s ready straight away. You can edit the titles or uncheck anything you don\'t need yet.', 'dantian-policy-management' ); ?></p>

				<table class="form-table" role="presentation">
					<?php
					foreach ( $page_definitions as $key => $def ) :
						$existing_id = $this->live_wizard_page_id( (string) $key );
						$existing_url = $existing_id ? get_permalink( $existing_id ) : '';
						?>
						<tr>
							<th scope="row">
								<fieldset>
									<label for="dpma_create_page_<?php echo esc_attr( $key ); ?>">
										<input type="checkbox"
											id="dpma_create_page_<?php echo esc_attr( $key ); ?>"
											name="dpma_create_page_<?php echo esc_attr( $key ); ?>"
											value="1"
											<?php checked( ! $existing_id ); ?>
											<?php disabled( (bool) $existing_id ); ?>/>
										<strong><?php echo esc_html( $def['title'] ); ?></strong>
										<?php if ( $def['recommended'] ) : ?>
											<span class="dpma-wizard-badge"><?php esc_html_e( 'Recommended', 'dantian-policy-management' ); ?></span>
										<?php endif; ?>
									</label>
								</fieldset>
							</th>
							<td>
								<?php if ( $existing_id && $existing_url ) : ?>
									<p class="description">
										<?php esc_html_e( 'Already created:', 'dantian-policy-management' ); ?>
										<a href="<?php echo esc_url( $existing_url ); ?>" target="_blank" rel="noopener"><?php echo esc_html( get_the_title( $existing_id ) ); ?> ↗</a>
									</p>
								<?php else : ?>
									<input type="text"
										id="dpma_page_title_<?php echo esc_attr( $key ); ?>"
										name="dpma_page_title_<?php echo esc_attr( $key ); ?>"
										value="<?php echo esc_attr( $def['title'] ); ?>"
										class="regular-text"
										aria-label="
										<?php
										echo esc_attr(
											sprintf(
												/* translators: %s: page-title field label, e.g. "Document Hub". */
												__( 'Page title for %s', 'dantian-policy-management' ),
												$def['title']
											)
										);
										?>
										" />
									<p class="description">
										<?php echo esc_html( $def['description'] ); ?>
										<code><?php echo esc_html( $def['shortcode'] ); ?></code>
									</p>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					<?php $this->render_login_routing_row( $page_definitions ); ?>
				</table>

				<div class="dpma-wizard-actions">
					<a href="<?php echo esc_url( $this->step_url( $this->adjacent_step( 'pages', -1 ) ) ); ?>" class="button dpma-wizard-prev"><?php esc_html_e( 'Back', 'dantian-policy-management' ); ?></a>
					<button type="submit" class="button button-primary dpma-wizard-next" data-save="pages"><?php esc_html_e( 'Create Pages & Continue', 'dantian-policy-management' ); ?></button>
					<a href="<?php echo esc_url( $this->step_url( $this->adjacent_step( 'pages', 1 ) ) ); ?>" class="button button-link dpma-wizard-next"><?php esc_html_e( 'Skip — set up pages later', 'dantian-policy-management' ); ?></a>
				</div>
				</form>
			</div>

			<!-- Features step: Page Gating + Edit Suggestions -->
			<?php
			$suggestions_enabled = \Dpma\Feature_Flags::is_suggestions_enabled();
			$page_gating_enabled = (bool) get_option( 'dpma_enable_page_gating', false );
			?>
			<div class="dpma-wizard-panel<?php echo esc_attr( $this->active_class( 'features', $active_step ) ); ?>" data-step="features">
				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<?php $this->render_step_form_fields( 'features', $nonce ); ?>
				<h2><?php esc_html_e( 'Optional Features', 'dantian-policy-management' ); ?></h2>
				<p><?php esc_html_e( 'Two powerful features are available but off by default. Enable them now or any time from Settings.', 'dantian-policy-management' ); ?></p>

				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="dpma_wizard_enable_suggestions">
								<?php esc_html_e( 'Edit Suggestions', 'dantian-policy-management' ); ?>
							</label>
						</th>
						<td>
							<label>
								<input type="checkbox"
									id="dpma_wizard_enable_suggestions"
									name="dpma_wizard_enable_suggestions"
									value="1"
									<?php checked( $suggestions_enabled ); ?> />
								<?php esc_html_e( 'Allow logged-in staff to submit suggested edits to documents', 'dantian-policy-management' ); ?>
							</label>
							<p class="description">
								<?php esc_html_e( 'Suggestions go to a review queue (Policy Management → Edit Suggestions) where reviewers accept or reject them. An accepted suggestion creates a new version; when Version Approval is on and the document has an owner, it waits for the owner\'s approval before going live. Enable this when you want structured staff input on policy content.', 'dantian-policy-management' ); ?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="dpma_wizard_enable_page_gating">
								<?php esc_html_e( 'Page Gating', 'dantian-policy-management' ); ?>
							</label>
						</th>
						<td>
							<label>
								<input type="checkbox"
									id="dpma_wizard_enable_page_gating"
									name="dpma_wizard_enable_page_gating"
									value="1"
									<?php checked( $page_gating_enabled ); ?><?php $this->admin_only_disabled_attr( 'dpma_enable_page_gating' ); ?> />
								<?php esc_html_e( 'Lock selected WordPress pages until the visitor has acknowledged the required policies', 'dantian-policy-management' ); ?>
							</label>
							<?php $this->render_admin_only_note( 'dpma_enable_page_gating' ); ?>
							<p class="description">
								<?php esc_html_e( 'Example: lock your staff intranet home page until the visitor has read and acknowledged your Code of Conduct. Once enabled, choose which pages to gate under Policy Management → Page Gating.', 'dantian-policy-management' ); ?>
							</p>
						</td>
					</tr>
				</table>

				<div class="dpma-wizard-actions">
					<a href="<?php echo esc_url( $this->step_url( $this->adjacent_step( 'features', -1 ) ) ); ?>" class="button dpma-wizard-prev"><?php esc_html_e( 'Back', 'dantian-policy-management' ); ?></a>
					<button type="submit" class="button button-primary dpma-wizard-next" data-save="features"><?php esc_html_e( 'Save & Continue', 'dantian-policy-management' ); ?></button>
				</div>
				</form>
			</div>

			<!-- Review step — UX review 2026-05-19 Pass 4 — 2E-001 -->
			<div class="dpma-wizard-panel<?php echo esc_attr( $this->active_class( 'review', $active_step ) ); ?>" data-step="review">
				<form method="post" action="<?php echo esc_url( $post_url ); ?>">
				<?php $this->render_step_form_fields( 'review', $nonce ); ?>
				<h2><?php esc_html_e( 'Review Your Setup', 'dantian-policy-management' ); ?></h2>
				<p><?php esc_html_e( 'Here\'s a summary of what you\'ve configured. Go back to change anything, or click Finish to save and continue.', 'dantian-policy-management' ); ?></p>

				<dl class="dpma-wizard-review">
					<dt><?php esc_html_e( 'Document post type', 'dantian-policy-management' ); ?></dt>
					<dd><code data-review-field="dpma_document_cpt"><?php echo esc_html( $current_settings['dpma_document_cpt'] ); ?></code></dd>

					<dt><?php esc_html_e( 'FAQ post type', 'dantian-policy-management' ); ?></dt>
					<dd><code data-review-field="dpma_faq_cpt"><?php echo esc_html( $current_settings['dpma_faq_cpt'] ); ?></code></dd>

					<dt><?php esc_html_e( 'Brand colours', 'dantian-policy-management' ); ?></dt>
					<dd>
						<span data-review-field="dpma_brand_colour_primary"><?php echo esc_html( $current_settings['dpma_brand_colour_primary'] ); ?></span>
						/
						<span data-review-field="dpma_brand_colour_secondary"><?php echo esc_html( $current_settings['dpma_brand_colour_secondary'] ); ?></span>
					</dd>

					<dt><?php esc_html_e( 'Default Target Audience', 'dantian-policy-management' ); ?></dt>
					<dd data-review-field="dpma_default_target_audience">
						<?php
						if ( empty( $current_visibility ) ) {
							esc_html_e( '— none selected (each document must declare its audience individually) —', 'dantian-policy-management' );
						} else {
							$labels = array();
							foreach ( $current_visibility as $r ) {
								$labels[] = isset( $all_roles[ $r ] ) ? translate_user_role( $all_roles[ $r ]['name'] ) : $r;
							}
							echo esc_html( implode( ', ', $labels ) );
						}
						?>
					</dd>

					<dt data-depends-on="acks"><?php esc_html_e( 'Default audience', 'dantian-policy-management' ); ?></dt>
					<dd data-review-field="dpma_default_ack_target_roles" data-depends-on="acks">
						<?php
						if ( empty( $current_audience ) ) {
							esc_html_e( '— none selected (each document must declare its audience individually) —', 'dantian-policy-management' );
						} else {
							$labels = array();
							foreach ( $current_audience as $r ) {
								$labels[] = isset( $all_roles[ $r ] ) ? translate_user_role( $all_roles[ $r ]['name'] ) : $r;
							}
							echo esc_html( implode( ', ', $labels ) );
						}
						?>
					</dd>

					<dt><?php esc_html_e( 'Acknowledgements enabled', 'dantian-policy-management' ); ?></dt>
					<dd data-review-field="dpma_enable_ack_system">
						<?php echo $current_settings['dpma_enable_ack_system'] ? esc_html__( 'Yes', 'dantian-policy-management' ) : esc_html__( 'No', 'dantian-policy-management' ); ?>
					</dd>

					<dt><?php esc_html_e( 'Acknowledgement period', 'dantian-policy-management' ); ?></dt>
					<dd data-review-field="dpma_ack_default_period">
						<?php
						printf(
							/* translators: %d: number of days */
							esc_html( _n( '%d day', '%d days', (int) $current_settings['dpma_ack_default_period'], 'dantian-policy-management' ) ),
							(int) $current_settings['dpma_ack_default_period']
						);
						?>
					</dd>

					<dt><?php esc_html_e( 'Versioning enabled', 'dantian-policy-management' ); ?></dt>
					<dd data-review-field="dpma_enable_versioning">
						<?php echo $current_settings['dpma_enable_versioning'] ? esc_html__( 'Yes', 'dantian-policy-management' ) : esc_html__( 'No', 'dantian-policy-management' ); ?>
					</dd>

					<dt><?php esc_html_e( 'Edit suggestions', 'dantian-policy-management' ); ?></dt>
					<dd data-review-field="dpma_wizard_enable_suggestions">
						<?php echo $current_settings['dpma_enable_suggestions'] ? esc_html__( 'Yes', 'dantian-policy-management' ) : esc_html__( 'No', 'dantian-policy-management' ); ?>
					</dd>

					<dt><?php esc_html_e( 'Page gating', 'dantian-policy-management' ); ?></dt>
					<dd data-review-field="dpma_wizard_enable_page_gating">
						<?php echo $current_settings['dpma_enable_page_gating'] ? esc_html__( 'Yes', 'dantian-policy-management' ) : esc_html__( 'No', 'dantian-policy-management' ); ?>
					</dd>

					<dt><?php esc_html_e( 'Email sender', 'dantian-policy-management' ); ?></dt>
					<dd>
						<span data-review-field="dpma_email_from_name"><?php echo esc_html( $current_settings['dpma_email_from_name'] ); ?></span>
						&lt;<span data-review-field="dpma_email_from_address"><?php echo '' === $current_settings['dpma_email_from_address'] ? esc_html__( 'WordPress default sender', 'dantian-policy-management' ) : esc_html( $current_settings['dpma_email_from_address'] ); ?></span>&gt;
					</dd>

					<?php
					// Pages created — show links so admin can verify.
					// The <dd> carries an id so JS can patch it after the pages
					// step saves (the AJAX response returns the created pages).
					$created_pages_review = array();
					foreach ( $this->get_wizard_page_definitions() as $key => $def ) {
						$page_id = $this->live_wizard_page_id( (string) $key );
						if ( $page_id ) {
							$created_pages_review[] = '<a href="' . esc_url( get_permalink( $page_id ) ) . '" target="_blank" rel="noopener">' . esc_html( get_the_title( $page_id ) ) . ' ↗</a>';
						}
					}
					?>
					<dt><?php esc_html_e( 'Pages', 'dantian-policy-management' ); ?></dt>
					<dd id="dpma-wizard-review-pages">
						<?php
						if ( ! empty( $created_pages_review ) ) {
							echo wp_kses_post( implode( ', ', $created_pages_review ) );
						} else {
							esc_html_e( '— not set up (can configure later)', 'dantian-policy-management' );
						}
						?>
					</dd>
				</dl>

				<div class="dpma-wizard-actions">
					<a href="<?php echo esc_url( $this->step_url( $this->adjacent_step( 'review', -1 ) ) ); ?>" class="button dpma-wizard-prev"><?php esc_html_e( 'Back', 'dantian-policy-management' ); ?></a>
					<button type="submit" class="button button-primary dpma-wizard-next" data-save="review"><?php esc_html_e( 'Finish setup', 'dantian-policy-management' ); ?></button>
				</div>
				</form>
			</div>

			<!-- Finish: Done -->
			<?php
			$finish_hub_id     = $this->live_wizard_page_id( 'hub' );
			$finish_my_ack_id  = $this->live_wizard_page_id( 'my_acks' );
			$finish_hub_url    = $finish_hub_id ? get_permalink( $finish_hub_id ) : '';
			$finish_my_ack_url = $finish_my_ack_id ? get_permalink( $finish_my_ack_id ) : '';
			?>
			<div class="dpma-wizard-panel<?php echo esc_attr( $this->active_class( 'finish', $active_step ) ); ?>" data-step="finish">
				<div class="dpma-wizard-panel__icon dashicons dashicons-yes-alt"></div>
				<h2><?php esc_html_e( 'You\'re All Set!', 'dantian-policy-management' ); ?></h2>
				<p><?php esc_html_e( 'The essential settings are configured. You can fine-tune everything from the full settings panel, including PDF export, analytics, and more.', 'dantian-policy-management' ); ?></p>

				<div class="dpma-wizard-next-steps">
					<h3><?php esc_html_e( 'Recommended next steps', 'dantian-policy-management' ); ?></h3>
					<ol>
						<?php if ( $finish_hub_url ) : ?>
							<li data-finish-step="hub">
								<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: link to the Document Hub page */
										__( 'Your Document Hub page is ready — %s.', 'dantian-policy-management' ),
										'<a href="' . esc_url( $finish_hub_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'view it now', 'dantian-policy-management' ) . ' ↗</a>'
									),
									self::LINK_KSES
								);
								?>
							</li>
						<?php else : ?>
							<li data-finish-step="hub">
								<?php
								echo wp_kses(
									sprintf(
										/* translators: 1: [dpma_hub] shortcode, 2: link to Settings → Content Management */
										__( 'Create a WordPress page, paste the %1$s shortcode into it, then set it as your Document Hub in %2$s.', 'dantian-policy-management' ),
										'<code>[dpma_hub]</code>',
										'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=content' ) ) . '">' . esc_html__( 'Settings → Content Management', 'dantian-policy-management' ) . '</a>'
									),
									self::LINK_KSES
								);
								?>
							</li>
						<?php endif; ?>
						<?php if ( $finish_my_ack_url ) : ?>
							<li data-finish-step="my_acks">
								<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: link to the My Acknowledgements page */
										__( 'Your My Acknowledgements page is ready — %s.', 'dantian-policy-management' ),
										'<a href="' . esc_url( $finish_my_ack_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'view it now', 'dantian-policy-management' ) . ' ↗</a>'
									),
									self::LINK_KSES
								);
								?>
							</li>
						<?php else : ?>
							<li data-finish-step="my_acks">
								<?php
								echo wp_kses(
									sprintf(
										/* translators: %s: [dpma_my_acknowledgements] shortcode */
										__( 'Create a page with the %s shortcode so users can view their own acknowledgement history.', 'dantian-policy-management' ),
										'<code>[dpma_my_acknowledgements]</code>'
									),
									self::LINK_KSES
								);
								?>
							</li>
						<?php endif; ?>
						<li><?php esc_html_e( 'Create your first document and assign an audience to start tracking acknowledgements.', 'dantian-policy-management' ); ?></li>
					</ol>
				</div>

				<div class="dpma-wizard-finish-links">
					<a href="<?php echo esc_url( add_query_arg( 'post_type', $current_settings['dpma_document_cpt'], admin_url( 'post-new.php' ) ) ); ?>" class="button button-primary"><?php esc_html_e( 'Create Your First Document', 'dantian-policy-management' ); ?></a>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=dpma-settings' ) ); ?>" class="button"><?php esc_html_e( 'Go to Settings', 'dantian-policy-management' ); ?></a>
				</div>
			</div>

			<div class="dpma-wizard-status" aria-live="polite" role="status"></div>
		</div>

		<!-- UX review 2026-05-19 Tier-4 Bundle E — 2E-D5: confirm dialog
			 for the Skip button so admins know they can return later. The
			 script opens it; without JS the Skip link opens the same confirm as
			 a page (render_skip_page()). -->
		<?php
		/*
		 * Named by its heading, and opened on "Go back" (`autofocus`, which the
		 * dialog focusing steps honour): the first focusable control used to be
		 * "Yes, skip setup", so Enter on open skipped setup (F-S5-09).
		 */
		?>
		<dialog id="dpma-wizard-skip-dialog" class="dpma-wizard-skip-dialog dpma-admin-root" aria-labelledby="dpma-wizard-skip-title">
			<h2 id="dpma-wizard-skip-title"><?php esc_html_e( 'Skip setup?', 'dantian-policy-management' ); ?></h2>
			<?php $this->render_skip_confirm( true ); ?>
		</dialog>
		<?php
	}

	/**
	 * The class suffix that makes a panel the one the server shows.
	 *
	 * @param string $step   Panel step id.
	 * @param string $active The step the server shows.
	 * @return string ' is-active' or ''.
	 */
	private function active_class( string $step, string $active ): string {
		return $step === $active ? ' is-active' : '';
	}

	/**
	 * The hidden fields a step panel's form posts to admin_post_save_step().
	 *
	 * Written out rather than through wp_nonce_field(), which would print the
	 * same `id` once per panel.
	 *
	 * @param string $step  Step id.
	 * @param string $nonce The `dpma_wizard` nonce.
	 */
	private function render_step_form_fields( string $step, string $nonce ): void {
		?>
		<input type="hidden" name="action" value="dpma_wizard_save_step" />
		<input type="hidden" name="step" value="<?php echo esc_attr( $step ); ?>" />
		<input type="hidden" name="nonce" value="<?php echo esc_attr( $nonce ); ?>" />
		<?php
	}

	/**
	 * Print the outcome of the step the no-JS form just saved, once.
	 *
	 * The no-JS handler admin_post_save_step() queues a code (Redirect_Notice); the wording lives
	 * here and in the methods the AJAX answer uses, so both transports say the
	 * same thing. Nothing is queued for the script, which reports in place.
	 */
	private function render_step_notice(): void {
		$notice = Redirect_Notice::take( $this->slug, array( 'saved', 'warning', 'slugs_rejected', 'admin_only' ) );
		if ( null === $notice ) {
			return;
		}

		$type    = 'success';
		$message = __( 'Saved', 'dantian-policy-management' );
		if ( 'slugs_rejected' === $notice['code'] ) {
			// The reasons were server-authored when the step refused the values;
			// they are read back as plain text, one string per known field.
			$rejected = array();
			foreach ( (array) ( $notice['args']['rejected'] ?? array() ) as $option => $reason ) {
				if ( is_string( $option ) && is_string( $reason ) ) {
					$rejected[ sanitize_key( $option ) ] = sanitize_text_field( $reason );
				}
			}
			$type    = 'error';
			$message = $this->rejected_slugs_message( $rejected );
		} elseif ( 'warning' === $notice['code'] ) {
			$step    = sanitize_key( (string) ( $notice['args']['step'] ?? '' ) );
			$warning = $this->step_warning( $step );
			if ( '' !== $warning ) {
				$type    = 'warning';
				$message = $warning;
			}
		} elseif ( 'admin_only' === $notice['code'] ) {
			// F-S8-01 — the step left administrator-only settings as they were.
			$step    = sanitize_key( (string) ( $notice['args']['step'] ?? '' ) );
			$type    = 'warning';
			$message = trim( $this->admin_only_message() . ' ' . $this->step_warning( $step ) );
		}

		printf(
			'<div class="%1$s"><p>%2$s</p></div>',
			esc_attr( 'notice notice-' . $type ),
			esc_html( $message )
		);
	}

	/**
	 * The warning a saved step raises, re-derived from what was stored.
	 *
	 * The same methods the save_step_* helpers answer the script with, read
	 * against the stored values the save just wrote.
	 *
	 * @param string $step Step id.
	 * @return string The warning, or ''.
	 */
	private function step_warning( string $step ): string {
		return match ( $step ) {
			'branding'   => $this->branding_warning(),
			'visibility' => $this->visibility_warning( (array) get_option( 'dpma_default_target_audience', array() ) ),
			'audience'   => $this->audience_warning( (array) get_option( 'dpma_default_ack_target_roles', array() ) ),
			'pages'      => $this->publish_blocked_warning(),
			default      => '',
		};
	}

	/**
	 * The Skip confirm form — one markup for the script's dialog and the no-JS page.
	 *
	 * It posts `confirmed=1` to admin_post_skip(). In the dialog the script takes
	 * the submit over (AJAX skip) and "Go back" closes the dialog natively
	 * (`formmethod="dialog"`); on the page "Go back" is a link to the wizard.
	 * The page and the dialog never render together, so the ids stay unique.
	 *
	 * @param bool $in_dialog Whether the form sits in the script's dialog.
	 */
	private function render_skip_confirm( bool $in_dialog ): void {
		?>
		<p>
			<?php esc_html_e( 'You can return to configure the plugin any time from Settings — you don\'t need to re-run the wizard.', 'dantian-policy-management' ); ?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="dpma_wizard_skip" />
			<input type="hidden" name="confirmed" value="1" />
			<input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( 'dpma_wizard' ) ); ?>" />
			<div class="dpma-wizard-skip-dialog__actions">
				<button type="submit" id="dpma-wizard-skip-confirm" class="button button-primary">
					<?php esc_html_e( 'Yes, skip setup', 'dantian-policy-management' ); ?>
				</button>
				<?php if ( $in_dialog ) : ?>
					<button type="submit" formmethod="dialog" formnovalidate autofocus id="dpma-wizard-skip-cancel" class="button">
						<?php esc_html_e( 'Go back', 'dantian-policy-management' ); ?>
					</button>
				<?php else : ?>
					<a href="<?php echo esc_url( $this->step_url( 'welcome' ) ); ?>" class="button">
						<?php esc_html_e( 'Go back', 'dantian-policy-management' ); ?>
					</a>
				<?php endif; ?>
			</div>
		</form>
		<?php
	}

	/**
	 * The Skip confirm as a page — where the Skip link leads without JS.
	 */
	private function render_skip_page(): void {
		?>
		<div class="wrap dpma-setup-wizard dpma-admin-root">
			<h1><?php esc_html_e( 'Skip setup?', 'dantian-policy-management' ); ?></h1>
			<?php $this->render_skip_confirm( false ); ?>
		</div>
		<?php
	}

	/**
	 * Get current option values for the wizard fields.
	 *
	 * The two brand-colour fields are the only ones here the activator
	 * seeds as '' rather than omitting (F-2: kept autoloaded for
	 * enqueue_frontend_assets() on every front-end request) — so the option
	 * always EXISTS and get_option()'s own $default parameter, which only
	 * applies when an option is ABSENT, never fires. Coalesce the stored ''
	 * to the design default here; every other field below is either seeded
	 * with its real intended value by Activator::set_default_options() or
	 * (the two email fields) has no empty-placeholder seed to begin with,
	 * so no coalesce is needed for them.
	 *
	 * @return array<string, mixed>
	 */
	private function get_current_values(): array {
		return array(
			'dpma_document_cpt'           => Content_Keys::document(),
			'dpma_faq_cpt'                => Content_Keys::faq(),
			'dpma_document_type_tax'      => Content_Keys::document_type(),
			'dpma_document_category_tax'  => Content_Keys::document_category(),
			'dpma_document_tag_tax'       => Content_Keys::document_tag(),
			'dpma_brand_colour_primary'   => get_option( 'dpma_brand_colour_primary', '#0073aa' ) ?: '#0073aa',
			'dpma_brand_colour_secondary' => get_option( 'dpma_brand_colour_secondary', '#005a87' ) ?: '#005a87',
			'dpma_enable_ack_system'      => \Dpma\Feature_Flags::is_ack_system_enabled(),
			'dpma_ack_default_period'     => (int) get_option( 'dpma_ack_default_period', 365 ),
			'dpma_enable_versioning'      => (bool) get_option( 'dpma_enable_versioning', true ),
			'dpma_enable_suggestions'     => (bool) get_option( 'dpma_enable_suggestions', false ),
			'dpma_enable_page_gating'     => (bool) get_option( 'dpma_enable_page_gating', false ),
			'dpma_email_from_name'        => get_option( 'dpma_email_from_name', get_bloginfo( 'name' ) ),
			'dpma_email_from_address'     => (string) get_option( 'dpma_email_from_address', '' ),
		);
	}
}
