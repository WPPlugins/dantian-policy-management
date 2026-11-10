<?php
/**
 * Admin Controller
 *
 * @package Dpma
 */

namespace Dpma\Admin;

use Dpma\Plugin;
use Dpma\Redirect_Notice;
use Dpma\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Admin
 *
 * Main admin controller that sets up admin menus and pages.
 */
class Admin {

	/**
	 * Singleton instance
	 *
	 * @var Admin|null
	 */
	private static ?Admin $instance = null;

	/**
	 * Notices whose dismissal the AJAX endpoint persists, as per-user meta
	 * (`dpma_dismissed_notice_<key>`, with the site ID appended on a network): the Compliance Overview setup prompt, the
	 * global setup banner and the suggestion-roles notice.
	 *
	 * @var string[]
	 */
	private const DISMISSIBLE_NOTICE_KEYS = array( 'setup_prompt', 'setup_notice', 'suggestion_roles' );

	/**
	 * Resolve the analytics page render callback via handler-class seam.
	 *
	 * @return array{0: object, 1: string}
	 */
	private function get_analytics_render_callback(): array {
		$controller = $this->resolve_render_controller( 'dpma_analytics_handler_class', __NAMESPACE__ . '\\Analytics' );

		return array( $controller ?? Analytics::instance(), 'render_page' );
	}

	/**
	 * Resolve the moderation page render callback via handler-class seam.
	 *
	 * @return array{0: object, 1: string}
	 */
	private function get_moderation_render_callback(): array {
		$controller = $this->resolve_render_controller( 'dpma_moderation_handler_class', __NAMESPACE__ . '\\Moderation' );

		return array( $controller ?? Moderation::instance(), 'render_page' );
	}

	/**
	 * Instantiate the controller a handler-class filter resolves to.
	 *
	 * The filter is applied and normalised once, by Plugin::resolve_handler_class();
	 * what is Admin's own is confirming the controller can render a page. Duck-typed:
	 * an extension's class need not extend the Free one.
	 *
	 * @param string $filter        Handler-class filter name.
	 * @param string $default_class Fully-qualified default controller class.
	 * @return object|null The controller, or null when the caller should use its default.
	 */
	private function resolve_render_controller( string $filter, string $default_class ): ?object {
		$handler_class = Plugin::resolve_handler_class( $filter, $default_class );

		if ( class_exists( $handler_class ) && is_callable( array( $handler_class, 'instance' ) ) ) {
			$controller = $handler_class::instance();

			if ( is_object( $controller ) && method_exists( $controller, 'render_page' ) ) {
				return $controller;
			}
		}

		return null;
	}

	/**
	 * Get singleton instance
	 *
	 * @return Admin
	 */
	public static function instance(): Admin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu_pages' ) );
		// Priority 999 runs after Free and any extension have registered all submenu
		// items, so we can re-order them and inject visual band separators.
		add_action( 'admin_menu', array( $this, 'reorder_submenu_bands' ), 999 );
		add_action( 'admin_enqueue_scripts', array( $this, 'print_menu_band_styles' ) );
		// The band-separator a11y patch is enqueued on admin_enqueue_scripts and
		// registered for the footer, so it runs once #adminmenu exists. Until it
		// runs, the separators are still keyboard-reachable.
		add_action( 'admin_enqueue_scripts', array( $this, 'print_menu_band_a11y_patch' ) );
		add_action( 'admin_notices', array( $this, 'display_notices' ) );
		// F-GATING-403 — Page Gating's submenu only registers when the
		// feature is on (see add_menu_pages()), so a direct hit to the
		// disabled page never resolves to a registered admin page. Core
		// fires admin_page_access_denied immediately before its wp_die()
		// for that case (wp-admin/includes/menu.php) — see the method
		// docblock below for the verified ordering and why admin_init is
		// too late.
		add_action( 'admin_page_access_denied', array( $this, 'maybe_intercept_disabled_page_gating' ) );
		add_filter( 'plugin_action_links_' . DPMA_PLUGIN_BASENAME, array( $this, 'add_action_links' ) );
		// Persistent notice dismiss — stores a per-user flag so a dismissed admin
		// notice does not reappear on the next page load. The notices print on
		// several screens, so the endpoint is bound here, by the controller built
		// on every admin request, not by one screen's controller.
		add_action( 'wp_ajax_dpma_dismiss_notice', array( $this, 'ajax_dismiss_notice' ) );
	}

	/**
	 * AJAX handler — persist a per-user notice dismissal in user meta so the
	 * notice does not reappear on the next page load.
	 *
	 * POST params: dismiss_key (string), _ajax_nonce (string)
	 */
	public function ajax_dismiss_notice(): void {
		check_ajax_referer( 'dpma_dismiss_notice' );

		// L2 — this is a per-user preference (which notice a given admin has
		// already seen), not a privileged action: it only ever writes the
		// calling user's own meta against a fixed, allow-listed key. 'read'
		// is the correct level — gating to manage_options would make the
		// notices undismissable for lower-privileged roles that can see them.
		if ( ! current_user_can( 'read' ) ) {
			wp_send_json_error( array( 'message' => 'forbidden' ), 403 );
		}

		$key = sanitize_key( wp_unslash( $_POST['dismiss_key'] ?? '' ) );

		if ( ! in_array( $key, self::DISMISSIBLE_NOTICE_KEYS, true ) ) {
			wp_send_json_error( array( 'message' => 'invalid_key' ), 400 );
		}

		update_user_meta( get_current_user_id(), \Dpma\Privacy_Registry::USER_META_DISMISSED_NOTICE_PREFIX . \Dpma\Privacy_Registry::site_scoped_notice_key( $key ), 1 );
		wp_send_json_success();
	}

	/**
	 * F-GATING-403 — friendly landing for the disabled Page Gating screen.
	 *
	 * Page Gating is opt-in: add_menu_pages() below only calls
	 * add_submenu_page() for 'dpma-page-gating' when the feature is on, so
	 * WordPress never learns the page exists while it's off. A direct hit
	 * to the URL then never reaches render_page_gating_page() at all — core
	 * resolves the unregistered page before our callback would run and dies
	 * with the bare "Sorry, you are not allowed to access this page." for
	 * anyone, including an otherwise fully capable admin.
	 *
	 * UXR-009: this was previously hooked on admin_init, on the false
	 * assumption that it ran ahead of core's access-denial routing. It does
	 * not — that routing has already completed by the time admin_init
	 * fires. Verified against the installed WordPress 7.0.3 source:
	 *
	 *   wp-admin/admin.php:163          require ABSPATH . 'wp-admin/menu.php';
	 *   wp-admin/admin.php:180          do_action( 'admin_init' );
	 *   wp-admin/includes/menu.php:375  if ( ! user_can_access_admin_page() ) {
	 *   wp-admin/includes/menu.php:382      do_action( 'admin_page_access_denied' );
	 *   wp-admin/includes/menu.php:384      wp_die( __( 'Sorry, you are not allowed to access this page.' ), 403 );
	 *
	 * menu.php is required seventeen lines before admin_init fires, and it
	 * dies inside that include — an admin_init hook can never run first, so
	 * the interceptor was dead code. admin_page_access_denied fires
	 * immediately before that wp_die() and before admin-header.php, so it
	 * is both reachable and early enough that wp_safe_redirect() is still
	 * valid — mirroring Setup_Wizard::maybe_intercept_completed_wizard()'s
	 * redirect+notice pattern.
	 *
	 * admin_page_access_denied fires for EVERY denied admin page across
	 * wp-admin, not just this one, so the 'dpma-page-gating' page check
	 * below is load-bearing — without it this would hijack unrelated
	 * denials. A user who genuinely lacks dpma_manage_settings is
	 * deliberately left to fall through to WordPress's normal denial below;
	 * this only softens the feature-off path for a user who otherwise has
	 * the capability.
	 */
	public function maybe_intercept_disabled_page_gating(): void {
		if ( wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		if ( 'dpma-page-gating' !== Request::get_key( 'page' ) ) {
			return;
		}
		if ( \Dpma\Feature_Flags::is_page_gating_enabled() ) {
			return;
		}
		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			return;
		}

		// The landing notice travels as server state, not as a query argument:
		// a link carrying one could make the Settings screen announce a
		// redirect that never happened.
		Redirect_Notice::queue( 'dpma-settings', 'page_gating_disabled' );
		wp_safe_redirect( admin_url( 'admin.php?page=dpma-settings' ) );
		exit;
	}

	/**
	 * Add admin menu pages
	 *
	 * The top-level menu slug is `dpma-overview` (Compliance Overview KPI
	 * landing) so users with `dpma_view_analytics` see the headline screenshot
	 * first.
	 *
	 * Registration order here is intentional: items are listed in the band
	 * groupings they will be sorted into by reorder_submenu_bands() —
	 * Operations, then Reports & Tools, then Configuration. New items must
	 * be placed in the appropriate band; do not append to the end.
	 */
	public function add_menu_pages(): void {
		// Position 58: after the core content menus, before the separator (59) and Appearance (60).
		add_menu_page(
			__( 'Dantian Policy Management', 'dantian-policy-management' ),
			__( 'Policy Management', 'dantian-policy-management' ),
			'dpma_view_analytics',
			'dpma-overview',
			array( Compliance_Overview::instance(), 'render_page' ),
			'dashicons-book-alt',
			58
		);

		// ── Header ────────────────────────────────────────────────────
		// UX review 2026-05-19 Tier-3 Bundle A — 2E-019: renamed from
		// "Overview" so it telegraphs what it shows (ack KPIs, not doc KPIs).
		add_submenu_page(
			'dpma-overview',
			__( 'Compliance Overview', 'dantian-policy-management' ),
			__( 'Compliance Overview', 'dantian-policy-management' ),
			'dpma_view_analytics',
			'dpma-overview',
			array( Compliance_Overview::instance(), 'render_page' )
		);

		// ── Operations band ───────────────────────────────────────────
		// Daily-use operational surfaces.

		// G12 — auditor role can view this page; write paths inside still
		// require dpma_manage_acknowledgements explicitly.
		if ( \Dpma\Feature_Flags::is_ack_system_enabled() ) {
			add_submenu_page(
				'dpma-overview',
				__( 'Acknowledgements', 'dantian-policy-management' ),
				__( 'Acknowledgements', 'dantian-policy-management' ),
				'dpma_view_acknowledgements',
				'dpma-acknowledgements',
				array( Acknowledgements_Admin::instance(), 'render_page' )
			);
		}

		// Campaigns live under Documents (the taxonomy registers its own menu
		// there); this cross-link makes the same list reachable from the
		// Operations band. The slug is the taxonomy screen itself, so core
		// prints it as that link. It sits where the taxonomy's own screen is
		// shown, which keeps the sidebar highlighting on Documents — acceptable
		// for a cross-link.
		if ( \Dpma\Feature_Flags::is_ack_campaigns_enabled() && current_user_can( 'dpma_manage_acknowledgements' ) ) {
			add_submenu_page(
				'dpma-overview',
				__( 'Campaigns', 'dantian-policy-management' ),
				__( 'Campaigns', 'dantian-policy-management' ),
				'dpma_manage_acknowledgements',
				self::campaigns_menu_slug()
			);
		}

		// RF-01: the toggle no longer gates registration outright — pending
		// count is computed whenever versioning is on, and a stranded
		// in-flight version keeps the queue reachable even with the
		// approval toggle off (see Feature_Flags::should_offer_pending_approvals()).
		// The queue's gate and handler seam are resolved in one place,
		// Pending_Approvals::active_controller(), which the bubble, the dashboard
		// widget and the Compliance Overview KPI ask too, so the menu cannot
		// disagree with them about whether the queue exists.
		//
		// F-S14-01 — the capability its submenu needs is checked first: core
		// registers no page for a user without it, and an unregistered plugin page
		// still reaches `admin_page_access_denied` (Pending_Approvals'
		// owner redirect), so nobody else pays for the global count on every
		// admin page.
		$pending_approvals_controller = null;
		if ( current_user_can( 'dpma_manage_settings' ) ) {
			$pending_approvals_controller = Pending_Approvals::active_controller();
		}

		if ( null !== $pending_approvals_controller ) {
			$version_approval_on   = (bool) get_option( 'dpma_enable_version_approval', false );
			$pending_version_count = (int) $pending_approvals_controller->get_pending_count();

			if ( \Dpma\Feature_Flags::should_offer_pending_approvals( $version_approval_on, $pending_version_count ) ) {
				// "Approvals" matches the admin-bar node; the page title below keeps
				// the "Pending Approvals" wording.
				$approvals_title = __( 'Approvals', 'dantian-policy-management' );

				// The bubble counts what THIS user's queue lists: a non-administrator
				// sees only the pending documents they own or may edit, so the global
				// count would announce changes they cannot open. The resolver also
				// checks the capability the submenu needs before it counts, so the
				// per-document scan is not paid on every wp-admin load by a user the
				// item is hidden from. The dashboard widget and the Compliance
				// Overview KPI ask the same resolver.
				$bubble_count = (int) ( Pending_Approvals::viewer_pending_count_or_null() ?? 0 );

				if ( $bubble_count > 0 ) {
					$approvals_title .= self::menu_count_bubble(
						$bubble_count,
						sprintf(
							/* translators: %s: number of document changes awaiting approval, formatted for the locale. */
							_n( '%s change awaiting approval', '%s changes awaiting approval', $bubble_count, 'dantian-policy-management' ),
							number_format_i18n( $bubble_count )
						)
					);
				}

				add_submenu_page(
					'dpma-overview',
					__( 'Pending Approvals', 'dantian-policy-management' ),
					$approvals_title,
					'dpma_manage_settings',
					'dpma-pending-approvals',
					array( $pending_approvals_controller, 'render_page' )
				);
			}
		}

		if ( \Dpma\Feature_Flags::is_suggestions_enabled() ) {
			// The bubble counts what THIS user's moderation list shows: a reviewer who
			// is not an administrator sees only suggestions on documents they may edit.
			// Counted only for a user who holds the capability the submenu needs; the
			// item is hidden from everyone else, so the scan would be wasted on them.
			$menu_title = __( 'Edit Suggestions', 'dantian-policy-management' );
			if ( current_user_can( 'dpma_approve_edits' ) ) {
				$pending_count = \Dpma\Edit_Suggestions::instance()->get_pending_count_for_viewer();
				if ( $pending_count > 0 ) {
					$menu_title .= self::menu_count_bubble(
						$pending_count,
						sprintf(
							/* translators: %s: number of edit suggestions awaiting review, formatted for the locale. */
							_n( '%s edit suggestion awaiting review', '%s edit suggestions awaiting review', $pending_count, 'dantian-policy-management' ),
							number_format_i18n( $pending_count )
						)
					);
				}
			}

			add_submenu_page(
				'dpma-overview',
				__( 'Edit Suggestions', 'dantian-policy-management' ),
				$menu_title,
				'dpma_approve_edits',
				'dpma-moderation',
				$this->get_moderation_render_callback()
			);
		}

		// ── Reports & Tools band ──────────────────────────────────────
		// Reports, evidence outputs, and maintenance utilities.

		add_submenu_page(
			'dpma-overview',
			__( 'Analytics', 'dantian-policy-management' ),
			__( 'Analytics', 'dantian-policy-management' ),
			'dpma_view_analytics',
			'dpma-analytics',
			$this->get_analytics_render_callback()
		);

		// Evidence & Exports: one task-named place to get a file. The item shows
		// only to a viewer who holds at least one section's capability, so with the
		// acknowledgement system off and no add-on section there is no item.
		$exports_capability = Exports_Screen::menu_capability();
		if ( '' !== $exports_capability ) {
			add_submenu_page(
				'dpma-overview',
				__( 'Evidence & Exports', 'dantian-policy-management' ),
				__( 'Evidence & Exports', 'dantian-policy-management' ),
				$exports_capability,
				Exports_Screen::PAGE_SLUG,
				array( Exports_Screen::instance(), 'render_page' )
			);
		}

		add_submenu_page(
			'dpma-overview',
			__( 'Tools', 'dantian-policy-management' ),
			__( 'Tools', 'dantian-policy-management' ),
			'manage_options',
			'dpma-tools',
			array( Settings::instance(), 'render_tools_page' )
		);

		// ── Configuration band ────────────────────────────────────────
		// Setup, settings, and integrations. Always last.

		// Page Gating is an opt-in feature — only surface its submenu when the
		// feature is switched on, by the Page Gating checkbox in Settings or the
		// Setup Wizard's Features step.
		if ( \Dpma\Feature_Flags::is_page_gating_enabled() ) {
			add_submenu_page(
				'dpma-overview',
				__( 'Page Gating', 'dantian-policy-management' ),
				__( 'Page Gating', 'dantian-policy-management' ),
				'dpma_manage_settings',
				'dpma-page-gating',
				array( Settings::instance(), 'render_page_gating_page' )
			);
		}

		add_submenu_page(
			'dpma-overview',
			__( 'Settings', 'dantian-policy-management' ),
			__( 'Settings', 'dantian-policy-management' ),
			'dpma_manage_settings',
			'dpma-settings',
			array( Settings::instance(), 'render_page' )
		);
	}

	/**
	 * The submenu slug of the Campaigns cross-link: the taxonomy's own list
	 * screen under the document post type. One place builds it so the row that
	 * is registered and the band slot that places it cannot drift apart.
	 *
	 * @return string
	 */
	private static function campaigns_menu_slug(): string {
		return 'edit-tags.php?taxonomy=' . \Dpma\Ack_Campaigns::TAXONOMY . '&post_type=' . \Dpma\Content_Keys::document();
	}

	/**
	 * Markup for a count bubble appended to a menu title.
	 *
	 * Same shape as core's own bubbles (e.g. Comments): `awaiting-mod count-N`
	 * around a `pending-count` span core already styles, with the number
	 * formatted for the locale and hidden from assistive tech in favour of a
	 * screen-reader label that says what is being counted.
	 *
	 * @param int    $count   The number to show.
	 * @param string $sr_text Translated, plain-text description of the count.
	 * @return string Escaped HTML, with a leading space for the menu title.
	 */
	private static function menu_count_bubble( int $count, string $sr_text ): string {
		return ' <span class="awaiting-mod count-' . absint( $count ) . '">'
			. '<span class="pending-count" aria-hidden="true">' . esc_html( number_format_i18n( $count ) ) . '</span>'
			. '<span class="screen-reader-text">' . esc_html( $sr_text ) . '</span>'
			. '</span>';
	}

	/**
	 * Output minimal menu band CSS globally so the sidebar flyout on any
	 * admin screen shows the styled band separators (Operations / Reports &
	 * Tools / Configuration). The plugin's admin stylesheets are only loaded on Dantian Policy
	 * Management pages; this micro-snippet covers all other screens.
	 */
	public function print_menu_band_styles(): void {
		// Only where the Dantian submenu exists for this user: the assets style and patch its
		// entries, so on every other admin screen they would be dead weight.
		if ( empty( $GLOBALS['submenu']['dpma-overview'] ) ) {
			return;
		}
		// The inline menu-band CSS goes through wp_add_inline_style rather than a
		// raw inline-style emission. Hooked from
		// admin_enqueue_scripts; the target handle is registered and enqueued by
		// this same method immediately below, so no ordering dependency on any
		// other admin_enqueue_scripts callback exists.
		// This snippet is the single source of the band styling on every admin
		// screen, the Overview page included. The label takes no colour of its own:
		// core's scheme-aware submenu link colour applies, so it stays legible on
		// all nine admin colour schemes (a fixed near-white failed 4.5:1 on four).
		// The top rule follows the text colour; the plain line first is the fallback
		// for engines without color-mix().
		$css = '#adminmenu .wp-submenu li a[href^="#dpma-band-"]{pointer-events:none;cursor:default;padding-top:10px;padding-bottom:4px;margin-top:6px;border-top:1px solid rgba(128,128,128,0.35);border-top:1px solid color-mix(in srgb,currentColor 20%,transparent);}'
			. '#adminmenu .wp-submenu li a[href^="#dpma-band-"]:hover,#adminmenu .wp-submenu li a[href^="#dpma-band-"]:focus{background:transparent;box-shadow:none;}'
			. '.dpma-submenu-band-label{text-transform:uppercase;font-size:12px;font-weight:600;letter-spacing:0.5px;}';
		wp_register_style( 'dpma-menu-band', false, array(), DPMA_VERSION );
		wp_enqueue_style( 'dpma-menu-band' );
		wp_add_inline_style( 'dpma-menu-band', $css );
	}

	/**
	 * Mark band-separator anchors as non-interactive for assistive tech.
	 *
	 * The WordPress menu renderer emits each submenu row as
	 * `<a href="$slug">…</a>`. There is no PHP-side filter for individual
	 * submenu link attributes, so we DOM-patch the band separator anchors
	 * after render: remove them from the tab order (`tabindex="-1"`) and hide
	 * them from screen readers (`aria-hidden="true"`). Pairs with the CSS
	 * `pointer-events: none` already applied to the same selector to provide
	 * a complete non-interactive treatment (CSS-audit H-1).
	 */
	public function print_menu_band_a11y_patch(): void {
		// Only where the Dantian submenu exists for this user: the assets style and patch its
		// entries, so on every other admin screen they would be dead weight.
		if ( empty( $GLOBALS['submenu']['dpma-overview'] ) ) {
			return;
		}
		// The inline a11y patch goes through wp_add_inline_script rather than a
		// raw inline-script emission.
		$js = '(function(){var sep=document.querySelectorAll(\'#adminmenu .wp-submenu li a[href^="#dpma-band-"]\');for(var i=0;i<sep.length;i++){sep[i].setAttribute("tabindex","-1");sep[i].setAttribute("aria-hidden","true");var li=sep[i].parentNode;if(li&&li.tagName==="LI"){li.setAttribute("role","presentation");}}})();';
		// WP 6.3+ array form (floor is 6.7), not the positional $in_footer boolean.
		// Only `in_footer` is declared: this handle carries inline JS with no
		// $src, and a loading strategy applies to a <script src> tag that will
		// never be printed — declaring `defer` here would assert behaviour the
		// handle cannot honour.
		wp_register_script( 'dpma-menu-band-a11y', false, array(), DPMA_VERSION, array( 'in_footer' => true ) );
		wp_enqueue_script( 'dpma-menu-band-a11y' );
		wp_add_inline_script( 'dpma-menu-band-a11y', $js );
	}

	/**
	 * Re-order Dantian Policy Management submenu items into intent bands and inject
	 * visual separator rows between bands.
	 *
	 * Runs at admin_menu priority 999 so Free and any extension have already
	 * registered. Sorts the submenu deterministically by the band order
	 * defined in $bands and falls back to natural registration order for
	 * any unknown slug (so third-party additions are not silently dropped
	 * — they sit at the end).
	 *
	 * Visual separators are implemented as no-op submenu rows whose menu
	 * title is a styled span; the inline snippet from print_menu_band_styles()
	 * makes them non-interactive and draws the divider. Hidden when the band has
	 * no visible items.
	 */
	public function reorder_submenu_bands(): void {
		$current = $GLOBALS['submenu']['dpma-overview'] ?? array();
		if ( empty( $current ) || ! is_array( $current ) ) {
			return;
		}

		// Slug → band. Sub-order within a band is preserved by the list
		// position below. Items not listed here keep their natural order
		// after the Configuration band.
		$bands = array(
			'header'        => array( 'dpma-overview' ),
			// Only pages Free itself registers appear here. Add-on pages
			// enter through the dpma_admin_menu_bands filter below — an
			// extension's layout knowledge must not live in Free's map.
			'operations'    => array(
				'dpma-acknowledgements',
				self::campaigns_menu_slug(),
				'dpma-pending-approvals',
				'dpma-moderation',
			),
			'reports_tools' => array(
				'dpma-analytics',
				Exports_Screen::PAGE_SLUG,
				'dpma-tools',
			),
			'configuration' => array(
				'dpma-setup', // F-6: only registered (visible) while setup is incomplete — see Setup_Wizard::register_page().
				'dpma-page-gating',
				'dpma-settings',
			),
		);

		$default = $bands;

		/**
		 * Filter the admin submenu band map (band id → ordered slugs). Add-ons
		 * use this to place their pages in the right band instead of falling to
		 * the end. Unknown slugs still tail after Configuration.
		 *
		 * @param array<string,array<int,string>> $bands Band id → ordered slugs.
		 */
		$bands   = apply_filters( 'dpma_admin_menu_bands', $bands );
		if ( ! is_array( $bands ) ) {
			// Filter output is third-party input; a non-array falls back to Free's map.
			$bands = $default;
		}

		$band_labels = array(
			'operations'    => __( 'Operations', 'dantian-policy-management' ),
			'reports_tools' => __( 'Reports & Tools', 'dantian-policy-management' ),
			'configuration' => __( 'Configuration', 'dantian-policy-management' ),
		);

		// Index existing rows by slug (column 2). A row without a string slug
		// (rare) cannot be addressed by core's menu API and is left where it is.
		$by_slug = array();
		foreach ( $current as $row ) {
			if ( isset( $row[2] ) && is_string( $row[2] ) ) {
				$by_slug[ $row[2] ] = $row;
			}
		}
		$existing = array_keys( $by_slug );

		$rebuilt   = array();
		$separator = static function ( string $band_id, string $label ) {
			return array(
				sprintf( '<span class="dpma-submenu-band-label">%s</span>', esc_html( $label ) ),
				'read',
				'#dpma-band-' . $band_id,
				'',
			);
		};

		foreach ( $bands as $band_id => $slugs ) {
			if ( ! is_array( $slugs ) ) {
				continue;
			}

			$band_id   = (string) $band_id;
			$band_rows = array();
			foreach ( $slugs as $slug ) {
				if ( ! is_scalar( $slug ) ) {
					continue;
				}

				$slug = (string) $slug;
				if ( isset( $by_slug[ $slug ] ) ) {
					$band_rows[] = $by_slug[ $slug ];
					unset( $by_slug[ $slug ] );
				}
			}

			if ( empty( $band_rows ) ) {
				continue;
			}

			// A band label only divides two groups: with nothing above it (a user
			// who cannot open the header page) it would become the first row, and
			// core links the top-level menu item to its first submenu row.
			if ( ! empty( $rebuilt ) && 'header' !== $band_id && isset( $band_labels[ $band_id ] ) ) {
				$rebuilt[] = $separator( $band_id, $band_labels[ $band_id ] );
			}

			foreach ( $band_rows as $row ) {
				$rebuilt[] = $row;
			}
		}

		// Anything not explicitly placed (third-party additions) appears
		// after Configuration so it is still reachable.
		foreach ( $by_slug as $row ) {
			$rebuilt[] = $row;
		}

		// Apply the order through core's own menu API instead of assigning the
		// global. remove_submenu_page() drops each row; add_submenu_page() appends
		// them back in the new order (core keeps submenu rows in insertion order).
		// A row re-added without a callback keeps working: its page hook action and
		// $_registered_pages entry were set by the original registration, so
		// core still resolves it to admin.php?page=… . A separator has no hook, so
		// core prints its raw '#dpma-band-…' slug, which is what the menu script
		// and stylesheet target.
		foreach ( $existing as $slug ) {
			remove_submenu_page( 'dpma-overview', (string) $slug );
		}
		foreach ( $rebuilt as $row ) {
			add_submenu_page( 'dpma-overview', (string) ( $row[3] ?? '' ), (string) $row[0], (string) $row[1], (string) $row[2] );
		}
	}

	/**
	 * Display the notices this controller queued for the screen being rendered.
	 *
	 * Only Settings is handled here, and only for the outcome this controller
	 * itself produced (the Page Gating redirect). The one-shot outcome is read
	 * from server state ({@see Redirect_Notice}) and matched against the
	 * allow-list below, so nothing in the request can make a notice appear.
	 * Every other screen renders its own notices.
	 */
	public function display_notices(): void {
		$screen = get_current_screen();
		if ( ! is_object( $screen ) ) {
			return;
		}

		// Allow-lists, per landing screen. Each entry maps a code to the
		// user-facing translated text AND the notice type.
		$screens = array(
			'dpma-settings' => array(
				// F-GATING-403 — landing notice after the friendly redirect from a
				// direct hit on the disabled Page Gating screen.
				'page_gating_disabled' => array(
					'text' => __( 'Page Gating is currently turned off, so that screen isn\'t available.', 'dantian-policy-management' ),
					'type' => 'info',
				),
			),
		);

		foreach ( $screens as $slug => $messages ) {
			if ( ! Plugin::is_admin_page( (string) $screen->id, $slug ) ) {
				continue;
			}

			// Settings has a second consumer (the setup wizard), so take only the
			// codes this controller owns.
			$notice = Redirect_Notice::take( $slug, array_keys( $messages ) );
			if ( null === $notice || ! isset( $messages[ $notice['code'] ] ) ) {
				continue;
			}

			$entry = $messages[ $notice['code'] ];
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( $entry['type'] ),
				esc_html( $entry['text'] )
			);
			return;
		}
	}

	/**
	 * Add plugin action links
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function add_action_links( array $links ): array {
		// F3-18 — WordPress echoes this markup on the Plugins screen, so the
		// escape belongs here. The values are first-party, but a broken or
		// hostile translation file is the realistic vector and the rule is
		// "escape at the point of output regardless of source".
		$settings_link = sprintf(
			'<a href="%s">%s</a>',
			esc_url( admin_url( 'admin.php?page=dpma-settings' ) ),
			esc_html__( 'Settings', 'dantian-policy-management' )
		);

		array_unshift( $links, $settings_link );
		return $links;
	}
}
