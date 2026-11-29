<?php
/**
 * Main plugin class
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Plugin
 *
 * Main plugin orchestrator that initializes all components.
 */
class Plugin {

	/**
	 * Whether a shipped plugin file exists, memoised for the request.
	 *
	 * A plain file_exists(): the question is read-only and settled at deploy time,
	 * so it needs none of WP_Filesystem's credential and ownership machinery.
	 * Booting WP_Filesystem() here require_once'd wp-admin/includes/file.php and,
	 * without FS_METHOD, ran a temp-write ownership probe on every front-end and
	 * admin request that registers assets.
	 *
	 * @param string $path Absolute filesystem path.
	 * @return bool
	 */
	private static function file_exists_cached( string $path ): bool {
		static $cache = array();

		if ( ! array_key_exists( $path, $cache ) ) {
			$cache[ $path ] = file_exists( $path );
		}

		return $cache[ $path ];
	}

	/**
	 * Return the URL for a plugin asset, preferring the .min variant
	 * unless SCRIPT_DEBUG is enabled.
	 *
	 * @param string $relative_path Path relative to the plugin root, e.g. 'assets/css/frontend.css'.
	 * @return string Full URL to the (possibly minified) asset.
	 */
	public static function asset_url( string $relative_path ): string {
		/*
		 * Normalise a caller that already passed the .min path. This function
		 * owns the minified/source decision, and a pre-minified argument
		 * defeated it in both directions: under SCRIPT_DEBUG the argument was
		 * returned unchanged (so developers were served the bundle they were
		 * trying to debug), and in production the swap produced
		 * `.min.min.js`, which does not exist, so it silently fell back.
		 * Normalising here rather than only fixing the one caller means the
		 * next copy of the mistake is inert (audit 2026-08-12, JS-C-17).
		 */
		$relative_path = (string) preg_replace( '/\.min\.(css|js)$/', '.$1', $relative_path );

		if ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) {
			return DPMA_PLUGIN_URL . $relative_path;
		}

		// Replace .css/.js with .min.css/.min.js
		$min_path = preg_replace( '/\.(css|js)$/', '.min.$1', $relative_path );

		// Serve minified variant only when the file exists on disk.
		if ( self::file_exists_cached( DPMA_PLUGIN_DIR . $min_path ) ) {
			return DPMA_PLUGIN_URL . $min_path;
		}

		return DPMA_PLUGIN_URL . $relative_path;
	}

	/**
	 * Pre-paint markers: handle => the shipped file that is the marker's source.
	 *
	 * Each marker is a few hundred bytes of classic script that sets a class on
	 * <html> before first paint, so a stylesheet can hide what a deferred module
	 * will later collapse, and withdraws that class unless the module marks the
	 * page ready. It is inlined on a src-less head handle, so it costs no
	 * parser-blocking request; the file stays the reviewable, linted source.
	 *
	 * @var array<string,string>
	 */
	private const HEAD_MARKERS = array(
		'dpma-hub-js-marker'              => 'assets/js/hub/js-marker.js',
		'dpma-toc-js-marker'              => 'assets/js/document/toc-marker.js',
		'dpma-faq-js-marker'              => 'assets/js/frontend/faq-marker.js',
		'dpma-admin-tabs-js-marker'       => 'assets/js/admin/tabs-marker.js',
		'dpma-admin-disclosure-js-marker' => 'assets/js/admin/disclosure-marker.js',
	);

	/**
	 * Head markers already handled this request: handle => whether a body was attached.
	 *
	 * @var array<string,bool>
	 */
	private static $head_markers = array();

	/**
	 * Enqueue a pre-paint marker as an inline script on a src-less head handle.
	 *
	 * The body is read once per request, at the first enqueue, never at boot, so
	 * a page that prints no marker reads no file. The minified or source file is
	 * chosen exactly as asset_url() chooses it. A missing file adds nothing: no
	 * class is set, so nothing is hidden. Must run before wp_head prints scripts
	 * for the marker to land in <head>; a later call prints it in the footer.
	 * Sites with a strict CSP can add a nonce through `wp_inline_script_attributes`.
	 *
	 * @param string $handle A key of self::HEAD_MARKERS.
	 */
	public static function enqueue_head_marker( string $handle ): void {
		if ( ! isset( self::HEAD_MARKERS[ $handle ] ) ) {
			return;
		}

		if ( ! isset( self::$head_markers[ $handle ] ) ) {
			$source                         = self::head_marker_source( self::HEAD_MARKERS[ $handle ] );
			self::$head_markers[ $handle ] = '' !== $source;
			if ( '' !== $source ) {
				// Only `in_footer` is declared: a loading strategy applies to a
				// <script src> tag, and this handle never prints one.
				wp_register_script( $handle, false, array(), DPMA_VERSION, array( 'in_footer' => false ) );
				wp_add_inline_script( $handle, $source );
			}
		}

		if ( self::$head_markers[ $handle ] ) {
			wp_enqueue_script( $handle );
		}
	}

	/**
	 * The body of a shipped marker file, or '' when it cannot be read.
	 *
	 * @param string $relative_path Source path relative to the plugin root.
	 * @return string
	 */
	private static function head_marker_source( string $relative_path ): string {
		// asset_url() owns the minified/source choice; map its answer back to disk.
		$chosen = substr( self::asset_url( $relative_path ), strlen( DPMA_PLUGIN_URL ) );
		if ( ! is_readable( plugin_dir_path( DPMA_PLUGIN_FILE ) . $chosen ) ) {
			return '';
		}

		// A local file in the plugin's own directory, never a URL.
		$source = file_get_contents( plugin_dir_path( DPMA_PLUGIN_FILE ) . $chosen );

		return false === $source ? '' : trim( $source );
	}

	/**
	 * Tracks script modules enqueued via {@see self::enqueue_module()} this
	 * request. WordPress 6.5 exposes no public "is this module enqueued?" query,
	 * so we record it ourselves — config islands are printed on a footer hook
	 * and need to know whether their module actually loaded.
	 *
	 * @var array<string,bool>
	 */
	private static $enqueued_modules = array();

	/**
	 * Whether this request is a document edit screen, where the
	 * `dpma-changelog-config` island must print whether or not the changelog
	 * module is enqueued (the block editor imports it on demand).
	 *
	 * @var bool
	 */
	private static $needs_changelog_island = false;

	/**
	 * Enqueue a script module (WordPress 6.5+ Script Modules API).
	 *
	 * Replaces the legacy wp_enqueue_script() + the add_module_type_attribute()
	 * handle allowlist: the Script Modules API emits the `type="module"`
	 * attribute natively, so no per-handle flagging is required. Pass only the
	 * id to enqueue a module already registered via wp_register_script_module().
	 * Falls back to a no-op on WordPress < 6.5 (the plugin declares 6.7 as its
	 * minimum) rather than fatalling on an undefined function.
	 *
	 * @param string                                $id      Module identifier.
	 * @param string                                $src     Full URL to the module entry file (optional if pre-registered).
	 * @param array<int,string|array<string,mixed>> $deps Module dependencies (module ids).
	 * @param string|false|null                     $version Version string.
	 */
	public static function enqueue_module( string $id, string $src = '', array $deps = array(), $version = false ): void {
		if ( ! function_exists( 'wp_enqueue_script_module' ) ) {
			return;
		}
		wp_enqueue_script_module( $id, $src, $deps, $version );
		self::$enqueued_modules[ $id ] = true;
	}

	/**
	 * Queue the base stylesheet and the entry module every plugin renderer needs.
	 *
	 * The single contract for "this page renders a plugin widget": the enqueue-time
	 * pass calls it for a page whose post content carries a plugin shortcode, and
	 * each renderer that drives the entry module calls it again at render time. The
	 * second call is what covers a shortcode rendered outside `post_content` (a
	 * widget, a block template, a page builder, a programmatic do_shortcode()),
	 * where the content scan cannot see it (XD-php-039). Both underlying enqueues
	 * are idempotent, and the config island prints from module_enqueued(), so the
	 * overlap costs nothing.
	 */
	public static function enqueue_frontend_entry(): void {
		wp_enqueue_style( 'dpma-frontend' );
		self::enqueue_module( 'dpma-frontend' );
	}

	/**
	 * Whether a script module was enqueued this request via {@see self::enqueue_module()}.
	 *
	 * @param string $id Module identifier.
	 * @return bool
	 */
	public static function module_enqueued( string $id ): bool {
		return ! empty( self::$enqueued_modules[ $id ] );
	}

	/**
	 * Whether the current admin page hook belongs to the given menu/submenu slug.
	 *
	 * WordPress derives admin page hooks as `{sanitize_title(parent_menu_title)}_page_{slug}`
	 * for submenus and `toplevel_page_{slug}` for top-level menus. Comparing against a
	 * hard-coded prefix (e.g. `policy-mgmt_page_…`) silently breaks if the menu title is
	 * ever renamed. Matching the `_page_{slug}` suffix is rename-proof and covers both the
	 * top-level and submenu hooks for a slug.
	 *
	 * @param string $hook Current admin page hook (the value passed to admin_enqueue_scripts).
	 * @param string $slug Menu/submenu slug, e.g. 'dpma-settings'.
	 * @return bool
	 */
	public static function is_admin_page( string $hook, string $slug ): bool {
		return str_ends_with( $hook, '_page_' . $slug );
	}

	/**
	 * Singleton instance
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Get singleton instance
	 *
	 * @return Plugin
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		$this->load_dependencies();
		$this->init_components();
	}

	/**
	 * Load required class files
	 */
	private function load_dependencies(): void {
		$includes = array(
			'class-event-log.php',
			// Rate_Limit is a leaf with no plugin dependencies and is consumed
			// by REST routes and the PDF download handler, so it loads early.
			'class-rate-limit.php',
			'class-feature-flags.php',
			'class-cpt-manager.php',
			'class-meta-fields.php',
			// D-8 — audience and acknowledgement roles as private taxonomy terms.
			// One file holds Role_Terms and both stores, which the autoloader's
			// class-<name>.php mapping cannot find, so it is loaded by name.
			'class-role-terms.php',
			'class-visibility.php',
			// SP-1 — the visibility rule on third-party SEO plugin sitemaps.
			'class-seo-sitemaps.php',
			'class-page-gating.php',
			'class-ack-campaigns.php',
			// G15 — saved-selector distribution lists. Audience first
			// because it is referenced by Acknowledgements::user_must_acknowledge()
			// and downstream consumers; User_List defines the CPT used by
			// the per-document ack settings UI.
			'class-audience.php',
			'class-user-list.php',
			'class-acknowledgements.php',
			// G8 — comprehension question pool, sampling, signed quiz tokens,
			// grading, and attempts gate. Loaded ahead of REST_API since
			// comprehension routes register through it.
			'class-comprehension.php',
			'class-versioning.php',
			'class-view-counter.php',
			'class-rest-api.php',
			'class-shortcodes.php',
			'class-saved-items.php',
			'class-cron.php',
			'class-email.php',
			'class-edit-suggestions.php',
			'class-document-template.php',
			'pdf/interface-template.php',
			'pdf/class-default-template.php',
			'class-pdf-manager.php',
			'class-faq-feedback.php',
			'class-attestation-export.php',
			'class-owner-attestation.php',
			// D-4 — the async job pipeline. The interface and the facade are loaded
			// here because their file names do not follow the autoloader's
			// class-<name>.php mapping; the rest of Dpma\Jobs autoloads. Loaded on
			// every request: an extension probes interface_exists() for it, and
			// cron and REST run jobs outside wp-admin.
			'jobs/interface-job-type.php',
			'jobs/class-async-jobs.php',
		);

		foreach ( $includes as $file ) {
			$path = DPMA_PLUGIN_DIR . 'includes/' . $file;
			require_once $path;
		}

		if ( is_admin() ) {
			require_once DPMA_PLUGIN_DIR . 'includes/admin/class-admin.php';
			require_once DPMA_PLUGIN_DIR . 'includes/admin/class-settings.php';
			require_once DPMA_PLUGIN_DIR . 'includes/admin/class-analytics.php';
			require_once DPMA_PLUGIN_DIR . 'includes/admin/class-moderation.php';
			require_once DPMA_PLUGIN_DIR . 'includes/admin/class-acknowledgements-admin.php';
			require_once DPMA_PLUGIN_DIR . 'includes/admin/class-setup-wizard.php';
			require_once DPMA_PLUGIN_DIR . 'includes/admin/class-dashboard-widget.php';
			require_once DPMA_PLUGIN_DIR . 'includes/admin/class-compliance-overview.php';
			require_once DPMA_PLUGIN_DIR . 'includes/admin/class-exports-screen.php';
			require_once DPMA_PLUGIN_DIR . 'includes/admin/class-pending-approvals.php';

		}
	}

	/**
	 * Initialize plugin components
	 */
	private function init_components(): void {
		// Register Free's default pending-approvals controller. An extension
		// overrides via the same filter at the default priority (10), so its
		// controller wins when present.
		add_filter(
			'dpma_pending_approvals_handler_class',
			static function ( $class_name ) {
				if ( is_string( $class_name ) && '' !== trim( $class_name ) ) {
					return $class_name;
				}
				return __NAMESPACE__ . '\\Admin\\Pending_Approvals';
			},
			1
		);

		// A committed version lifts the quiz cooldown earned on the content it
		// replaced (F-S33-04). `dpma_version_approved` is the one event for every
		// commit path, so no writer has to remember to clear it.
		add_action( 'dpma_version_approved', array( Comprehension::class, 'clear_on_version_approved' ), 10, 2 );

		// D-1 — the administrator-only settings write gate, on every request:
		// the setup wizard, admin-post handlers and the settings import write
		// options outside options.php, and outside wp-admin too.
		Settings_Policy::register();

		// S58-01 — the `posts_orderby` filter behind the `dpma_meta_sort` query var
		// (the admin Views sort and the FAQ list sorts). It acts only on a query
		// that carries the var, so it registers on every request.
		Meta_Sort::register();

		CPT_Manager::instance();
		// D-8 — after CPT_Manager: both taxonomies register on init 5, after
		// the post types they attach to. Phase A mirrors the meta into terms;
		// nothing reads the terms yet.
		Audience_Store::register();
		Ack_Role_Store::register();
		Meta_Fields::instance();
		Visibility::instance();
		Seo_Sitemaps::register();
		Seo_Denied_Page::register();
		Robots_Txt::register();
		// F-3 — links in content to documents and FAQs the reader may not open.
		Content_Link_Guard::register();
		// WS6-A — central archived/superseded exclusion for non-admin queries.
		// Registers its pre_get_posts filter (priority 11, after Visibility's
		// effective-date filter) in its constructor, so it must boot every request.
		Document_Status::instance();
		Page_Gating::instance();
		Ack_Campaigns::instance();
		// G15 — saved-selector distribution list CPT + admin meta box.
		User_List::instance();
		Acknowledgements::instance();

		Versioning::instance();

		REST_API::instance();
		Shortcodes::instance();
		// Per-user bookmarks + saved searches (storage + AJAX). Frontend
		// feature; instantiated outside is_admin() so the wp_ajax_ handlers
		// register on admin-ajax.php requests.
		Saved_Items::instance();
		Cron::instance();
		Email::instance();
		Edit_Suggestions::instance();
		Document_Template::get_instance();
		View_Counter::instance();
		$this->get_pdf_manager_instance();

		// PDF template-sample preview endpoint. The handler lives on Free's
		// PDF_Manager (and delegates rendering to the active handler), so it
		// must be registered independently of which PDF_Manager is the active
		// renderer — when an extension supplies one, its PDF_Manager is
		// instantiated and may not extend Free's (a duck-typed handler), so Free's
		// constructor never runs, which would leave this admin-post action
		// unregistered (WP 7.0 admin-post.php then 400s). An extension that does
		// extend Free's manager boots through the instance() it inherits, so this call
		// then returns that manager instead of building a second one. The lazy instance()
		// keeps Free's other constructor hooks off unrelated requests; it only
		// resolves when the preview action actually fires.
		add_action(
			'admin_post_dpma_pdf_template_sample',
			static function () {
				PDF_Manager::instance()->handle_template_sample();
			}
		);

		FAQ_Feedback::instance();

		Privacy::instance();
		Attestation_Export::instance();
		Owner_Attestation::instance();

		// D-4 — async job pipeline: type registration (init 20), REST routes,
		// the file download handler and deleted-user cleanup. Its cron events
		// are wired by Cron.
		Async_Jobs::boot();

		// PRIV-24: a permanently deleted draft takes its privately stored
		// imported PDF with it. Registered on every request — deletion also
		// runs from REST and from the trash-emptying cron, not only wp-admin.
		add_action( 'before_delete_post', array( File_Import::class, 'delete_private_pdf' ) );

		// A permanently deleted document leaves the audience truncation record. Every
		// request, for the same reason: deletion also runs from REST and cron.
		add_action( 'deleted_post', array( Audience::class, 'forget_deleted_document' ), 10, 2 );

		// F-S19-01 — only a published user list binds an audience, so a list
		// trashed, unpublished or re-published in this request drops the audience
		// memos. Every request: a list's status changes from REST and cron too.
		add_action( 'transition_post_status', array( Audience::class, 'forget_list_status' ), 10, 3 );

		// F-S19-02 — the audience memos are per site, as Visibility's are: drop them
		// on every switch_to_blog() / restore_current_blog().
		add_action( 'switch_blog', array( Audience::class, 'flush_cache' ) );

		// PF-F27-1: the File Import commit runs as a background job. Registered on
		// every request — its steps run from cron and from REST status polls.
		add_action( 'dpma_register_job_types', array( File_Import::class, 'register_job_type' ) );

		// Wire the governance audit-trail listeners once at boot. Without this
		// call the Event_Log table stays empty after acks/approvals/sign-offs —
		// the audit trail readme.txt + the privacy policy advertise records
		// nothing. Registers add_action listeners only (no side effects here).
		Event_Log::register_governance_audit();

		// Wire the KPI cache-invalidation flush on EVERY request (not only admin).
		// Compliance_Overview / Dashboard_Widget bind their delete_transient()
		// invalidators only inside the is_admin() block below, so a front-end /
		// REST write — e.g. the logged-out email-token /approve-version path,
		// where is_admin() is false — would never mark the KPI caches stale, leaving
		// the "Pending approvals" KPI stale for its 5-minute TTL. RF-02.
		$this->register_kpi_cache_invalidation();

		if ( is_admin() ) {
			Admin\Admin::instance();
			Admin\Settings::instance();
			File_Import::instance();

			// Duck-typed resolution: handler class need not extend the Free base.
			// An extension may override Analytics and Moderation via dpma_*_handler_class filters.
			$this->resolve_component( $this->get_analytics_handler_class() );
			$this->resolve_component( $this->get_moderation_handler_class() );

			Admin\Acknowledgements_Admin::instance();
			Admin\Setup_Wizard::instance();
			Admin\Dashboard_Widget::instance();
			Admin\Site_Health::instance();
			Admin\Compliance_Overview::instance();
			Admin\Exports_Screen::instance();

			$this->resolve_component( $this->get_pending_approvals_handler_class() );

			// The document category list is ordered by portal order on the server, so
			// every page of it is right; the portal-order script only reorders after a
			// save. Scoped to that taxonomy's list screen inside the callback.
			Portal_Order_Term_List::register();
		}

		// F-S19-02 — core's weekly Site Health check runs on wp-cron.php, where
		// is_admin() is false, and reads `site_status_tests`. Without this the
		// plugin's tests never reach the cached result or the dashboard widget.
		if ( wp_doing_cron() ) {
			Admin\Site_Health::instance();
		}

		// Register the script-module dependency graph before anything enqueues a
		// module (frontend priority 4, admin priority 5) so WordPress can emit a
		// complete import map for the bare specifiers the modules import
		// (dpma-config, dpma-utils, …). Without this the modules load but fail at
		// runtime with "Failed to resolve module specifier". A public page registers
		// only the front-end graph (no admin-only modules, so no admin-asset stats
		// on every public request — F-S37-02); admin and the block editor the full one.
		add_action( 'wp_enqueue_scripts', array( $this, 'register_frontend_script_modules' ), 4 );
		add_action( 'admin_enqueue_scripts', array( $this, 'register_script_modules' ), 5 );
		// enqueue_block_editor_assets fires BEFORE admin_enqueue_scripts (see
		// wp-admin/edit-form-blocks.php, which calls the former, then requires
		// admin-header.php where the latter fires) — register the module graph
		// here too (priority 1) so block-editor panel modules enqueued on this
		// same hook (e.g. Cpt_Manager::hide_document_type_add_new(), default
		// priority 10) can be enqueued by id with a complete import map.
		add_action( 'enqueue_block_editor_assets', array( $this, 'register_script_modules' ), 1 );
		// Register scripts early (priority 5)
		add_action( 'wp_enqueue_scripts', array( $this, 'register_frontend_assets' ), 5 );
		// Enqueue on appropriate pages (default priority 10)
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend_assets' ) );
		// Render-time shortcodes enqueue the base sheet after the pass above; retry the opt-in dark layer in the footer.
		add_action( 'wp_footer', array( $this, 'enqueue_late_dark_mode' ), 1 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		// R-27: batch the plugin's per-request admin option/transient reads into one query.
		// FREE-L19: on `init`, not `admin_init` — wp-admin/admin.php builds the menu
		// (admin_menu, where the badge counts are read) BEFORE it fires admin_init,
		// so a primer there came too late for those reads. `init` precedes both,
		// and also runs on admin-ajax.php, which fires admin_init but no admin_menu.
		if ( is_admin() ) {
			add_action( 'init', array( self::class, 'prime_admin_option_caches' ), 0 );
		}

		// Print inline JSON config blocks for modules
		add_action( 'wp_print_footer_scripts', array( $this, 'print_frontend_config' ), 5 );
		add_action( 'admin_print_footer_scripts', array( $this, 'print_admin_config' ), 5 );
		// The islands a render queued: renders run before either footer hook.
		add_action( 'wp_print_footer_scripts', array( Json_Island::class, 'print_deferred' ), 5 );
		add_action( 'admin_print_footer_scripts', array( Json_Island::class, 'print_deferred' ), 5 );

		// Dark-mode opt-in: add body class when admin has enabled it in settings.
		// The CSS itself is scoped to `.dpma-dark-mode-enabled @media screen and (prefers-color-scheme: dark)`
		// so dark styles only activate when BOTH the admin opt-in AND the browser
		// preference are true.
		add_filter( 'body_class', array( $this, 'maybe_add_dark_mode_class' ) );

		// F-S16-08: translate_user_role() looks every stored role name up in the
		// `default` domain, so the Policy Auditor's name is answered from this
		// plugin's catalogue there. Every request: role names display anywhere.
		add_filter( 'gettext_with_context_default', array( self::class, 'translate_role_name' ), 10, 3 );

		// F-S46-01: a `?dpma_search=` URL runs a search and logs it, so it is
		// kept out of indexes like core's own search pages. Registered here, not
		// when the results render: on a classic theme that is after wp_head.
		add_filter( 'wp_robots', array( Search_Results::class, 'robots' ) );

		// Public URL parameters arrive through WordPress's parser. Late on
		// query_vars, so a name something else registered is seen as shared.
		add_filter( 'query_vars', array( Request::class, 'register_public_vars' ), PHP_INT_MAX );
		add_filter( 'request', array( Request::class, 'capture_public_vars' ) );
	}

	/**
	 * Whether a set_object_terms write left the object's terms as they were.
	 *
	 * An append changes the set only by the term taxonomy IDs it adds; a replace
	 * changes it unless the new and previous sets match. When either set is not
	 * known (a caller that omits the previous set) the write counts as a change.
	 *
	 * @param mixed $tt_ids     Term taxonomy IDs written.
	 * @param bool  $append     Whether the terms were appended to the existing ones.
	 * @param mixed $old_tt_ids Term taxonomy IDs before the write, or null when unknown.
	 * @return bool
	 */
	private static function object_terms_unchanged( $tt_ids, bool $append, $old_tt_ids ): bool {
		if ( ! is_array( $tt_ids ) || ! is_array( $old_tt_ids ) ) {
			return false;
		}
		$new_ids = array_map( 'intval', $tt_ids );
		$old_ids = array_map( 'intval', $old_tt_ids );
		if ( $append ) {
			return array() === array_diff( $new_ids, $old_ids );
		}
		sort( $new_ids );
		sort( $old_ids );
		return $new_ids === $old_ids;
	}

	/**
	 * Filter: gettext_with_context_default (@since 5.5) — the Policy Auditor
	 * role's display name in the site language (F-S16-08).
	 *
	 * The role is stored untranslated, as core stores its own
	 * (Activator::ensure_auditor_role()), and every display site calls
	 * translate_user_role(), which translates with context `User role` in the
	 * `default` domain. A plugin role name is never in that catalogue, so this
	 * answers for it from the plugin's. The literal _x() is also what puts the
	 * string in the POT. Context first: the filter runs for every `default`
	 * gettext call with a context. Before `init` the name is left as it is: a
	 * plugin catalogue loaded that early draws WordPress 6.7's just-in-time
	 * notice.
	 *
	 * @param string $translation Translation so far.
	 * @param string $text        Text being translated.
	 * @param string $context     Gettext context.
	 * @return string
	 */
	public static function translate_role_name( $translation, $text, $context ) {
		if ( 'User role' !== $context || 'Policy Auditor' !== $text || ! did_action( 'init' ) ) {
			return $translation;
		}
		return _x( 'Policy Auditor', 'User role', 'dantian-policy-management' );
	}

	/**
	 * Bind write-side KPI cache invalidation on EVERY request (not only admin), so a
	 * front-end / REST write (e.g. the logged-out email-token /approve-version path)
	 * busts the admin KPI transients immediately instead of after the 5-min TTL. RF-02.
	 *
	 * Compliance_Overview::CACHE_KEY is `private`, so the literal transient key is
	 * used here with a citation rather than referencing the constant.
	 *
	 * @return void
	 */
	private function register_kpi_cache_invalidation(): void {
		// F-S41-01 — every mark below is written once, at the end of the request
		// (Acknowledgements::flush_kpi_invalidation()); the readers flush first.
		// An import or a bulk role change fires these once per user or document.
		$flush = static function () {
			Acknowledgements::bump_kpi_generation(); // F-S18-02: KPI payload (the widget's expiring figure too, F-S5-01), ack-tab rows and widget count are served stale and refreshed in the background, not deleted.
			// RF-P1: the admin count-badge transients (menu bubble + dashboard widget).
			Acknowledgements::invalidate_kpi_count( 'dpma_pending_version_count' ); // includes/admin/class-pending-approvals.php get_pending_count().
		};
		// F-S16-03 — the overdue-review count reads published documents' review
		// date and status, never acknowledgements or users, so it is not in the
		// shared flush: it goes when a document's review date or status is
		// written, or a document enters or leaves 'publish' (below). The 5-minute
		// TTL still covers the date rolling over.
		$drop_overdue = static function () {
			Acknowledgements::invalidate_kpi_count( 'dpma_overdue_doc_count' ); // includes/admin/class-dashboard-widget.php get_overdue_document_count().
		};
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action(
				$hook,
				static function ( $meta_id = 0, $object_id = 0, $meta_key = '' ) use ( $drop_overdue ) {
					// Admin\Compliance_Overview::review_overdue_meta_query(): the review date and Document_Status::active_meta_query().
					if ( 'dpma_next_review_date' !== $meta_key && ! in_array( $meta_key, Document_Status::PREDICATE_META_KEYS, true ) ) {
						return;
					}
					if ( Content_Keys::document() === get_post_type( (int) $object_id ) ) {
						$drop_overdue();
					}
				},
				10,
				3
			);
		}
		// A document deleted outright leaves 'publish' with no status transition.
		add_action(
			'deleted_post',
			static function ( $post_id = 0, $post = null ) use ( $drop_overdue ) {
				if ( $post instanceof \WP_Post && Content_Keys::document() === $post->post_type ) {
					$drop_overdue();
				}
			},
			10,
			2
		);
		foreach (
			array(
				'dpma_version_approved',
				'dpma_version_rejected',
				'dpma_version_pending_approval',
				'dpma_acknowledgement_recorded',
				'dpma_acknowledgements_invalidated',
				// Who must acknowledge a document changed with no ack/version
				// event (fired by Free's governance save, and by any extension
				// whose data narrows the required audience).
				'dpma_required_audience_changed',
				'dpma_personal_data_erased',
			) as $hook
		) {
			add_action( $hook, $flush );
		}

		// An audience change alters who is outstanding without any ack/version event.
		add_action( 'dpma_document_visibility_updated', $flush );

		// FREE-L1 — audience membership (the required denominator) changes when a
		// user is created, deleted, re-roled or joins/leaves this site, with no
		// ack/version event. Audience resolution is uncached, so the generation
		// bump is enough. `deleted_user` (not `delete_user`): the pre-delete hook
		// would let the background refresh rebuild with the user still present.
		foreach (
			array(
				'user_register',
				'set_user_role',
				'add_user_role',
				'remove_user_role',
				'add_user_to_blog',
			) as $hook
		) {
			add_action( $hook, $flush, 10, 0 );
		}

		// PV-F-S14-01 — an account leaving the site is not a figure change: the KPI
		// payload and the ack-tab rows list acknowledgement rows with user IDs, so
		// serving them stale would keep a removed person's rows for up to an hour.
		// Drop them outright (drop_kpi_caches() also bumps the generation).
		$flush_and_drop = static function () use ( $flush ) {
			$flush();
			Acknowledgements::drop_kpi_caches();
		};
		foreach ( array( 'deleted_user', 'remove_user_from_blog' ) as $hook ) {
			add_action( $hook, $flush_and_drop, 10, 0 );
		}

		// F-S5-05 — each user's cached menu-bubble count
		// (Pending_Approvals::get_pending_count_for_viewer()) is keyed on a
		// generation: a change to what is pending, to who owns a document or to
		// which roles may approve makes every one stale; a role change drops that
		// user's. The eligible roles start absent, so their first save is an add.
		foreach ( array( 'dpma_version_approved', 'dpma_version_rejected', 'dpma_version_pending_approval', 'dpma_pending_version_withdrawn', 'update_option_dpma_document_owner_assignments', 'update_option_dpma_approver_roles', 'add_option_' . Approver_Rule::OPTION_ELIGIBLE_ROLES, 'update_option_' . Approver_Rule::OPTION_ELIGIBLE_ROLES ) as $hook ) {
			add_action( $hook, array( Admin\Pending_Approvals::class, 'flush_viewer_counts' ), 10, 0 );
		}
		foreach ( array( 'set_user_role', 'add_user_role', 'remove_user_role' ) as $hook ) {
			add_action( $hook, array( Admin\Pending_Approvals::class, 'forget_viewer_count' ) );
		}
		// V3 OOS-1 — a pending document trashed, permanently deleted or restored
		// changes what the queue shows without a version event.
		foreach ( array( 'trashed_post', 'before_delete_post', 'untrashed_post' ) as $hook ) {
			add_action( $hook, array( Admin\Pending_Approvals::class, 'flush_counts_for_document' ), 10, 1 );
		}
		// F-S17-01 — the suggestions menu bubble is cached per reviewer the same way; a role
		// change drops that user's count.
		foreach ( array( 'set_user_role', 'add_user_role', 'remove_user_role' ) as $hook ) {
			add_action( $hook, array( Edit_Suggestions::class, 'forget_viewer_count' ) );
		}
		// PV-F-S33-02 — those cached counts have the user ID in their name, so an
		// account leaving the site, or its data being erased, takes that user's rows
		// with it. The erasure action passes the store and the user ID (0 for a purge
		// or a retention sweep, which name nobody).
		add_action( 'deleted_user', array( Edit_Suggestions::class, 'forget_viewer_count' ) );
		add_action( 'deleted_user', array( Admin\Pending_Approvals::class, 'forget_user_counts' ) );
		add_action( 'dpma_personal_data_erased', array( Edit_Suggestions::class, 'forget_erased_viewer_count' ), 10, 2 );
		add_action( 'dpma_personal_data_erased', array( Admin\Pending_Approvals::class, 'forget_erased_counts' ), 10, 2 );

		// F-S5-04 — the campaign figures are built from term existence, a document's
		// campaign terms and the archived flag. Each of those is a write the
		// Compliance_Overview constructor (admin requests only) never saw, so they
		// are bound here on every request: a block-editor save is a REST request.
		// A campaign created, edited or deleted is a setting change the person
		// expects to see, so it drops the payload; a document's terms changing is a
		// membership change, which only makes it stale (D-2, F-S18-02).
		$drop_overview = static function () {
			delete_transient( Acknowledgements::OVERVIEW_KPI_CACHE_KEY );
		};
		foreach ( array( 'created_', 'edited_', 'delete_' ) as $event ) {
			add_action( $event . Ack_Campaigns::TAXONOMY, $drop_overview, 10, 0 );
		}
		// A save that re-sets the campaigns a document already has (a block-editor or
		// REST save does, every time) leaves the figures as they were: the previous set
		// arrives as $old_tt_ids, and when a caller omits it the change is assumed.
		add_action(
			'set_object_terms',
			static function ( $object_id = 0, $terms = array(), $tt_ids = array(), $taxonomy = '', $append = false, $old_tt_ids = null ) {
				if ( Ack_Campaigns::TAXONOMY !== $taxonomy || self::object_terms_unchanged( $tt_ids, (bool) $append, $old_tt_ids ) ) {
					return;
				}
				Acknowledgements::bump_kpi_generation();
			},
			10,
			6
		);
		// Archiving writes only the term meta flag (Ack_Campaigns::handle_toggle_archive()), and
		// Ack_Campaigns::get_campaign_terms() leaves archived campaigns out of the figures.
		foreach ( array( 'added_term_meta', 'updated_term_meta', 'deleted_term_meta' ) as $hook ) {
			add_action(
				$hook,
				static function ( $meta_id = 0, $term_id = 0, $meta_key = '' ) use ( $drop_overview ) {
					if ( 'dpma_campaign_archived' === $meta_key ) {
						$drop_overview();
					}
				},
				10,
				3
			);
		}

		// F-S6-01 / PV-F-S11-01 — caches built from the log tables. The eraser, the
		// admin log purge and the retention sweep all fire dpma_personal_data_erased;
		// the analytics aggregates drop on every one, the "Did you mean" pool when
		// search-log rows went.
		add_action(
			'dpma_personal_data_erased',
			static function ( $store_id = '' ) {
				// An erasure hard-drops the KPI caches: the KPI payload lists ack rows with user IDs.
				Acknowledgements::drop_kpi_caches();
				\Dpma\Admin\Analytics::flush_aggregate_cache();
				if ( 'search_logs' === $store_id ) {
					REST_API::forget_search_suggestion_pool();
				}
			}
		);

		// The admin-bar "Approvals" link caches the URL of the page that hosts
		// [dpma_pending_approvals] (Pending_Approvals::get_frontend_queue_url()). The
		// cached URL names a page, so every way a page can change or stop existing
		// must drop it: a save, a trash, a permanent delete (`wp post delete --force`,
		// emptying the trash) and a restore. These fire on block-editor REST saves,
		// WP-CLI and cron as well as in wp-admin, so they are bound here, not in the
		// admin-only controller; otherwise the day-long (and negatively cached) URL
		// outlived the page it named. The cached URL is looked up among pages only, so a
		// write to any other type (a document, an attachment, a revision) leaves it be:
		// the callback returns unless the post is a page. The second hook argument is a
		// WP_Post on deleted_post and save_post_page, but a status string on trashed_post
		// and untrashed_post; and by deleted_post the row is gone, so the type is read
		// off the object when there is one and looked up only when there is not.
		$flush_queue_url = static function ( $post_id, $post = null ) {
			$type = $post instanceof \WP_Post ? $post->post_type : get_post_type( (int) $post_id );
			if ( 'page' !== $type ) {
				return;
			}
			delete_transient( 'dpma_frontend_queue_url' );
		};
		foreach ( array( 'save_post_page', 'trashed_post', 'deleted_post', 'untrashed_post' ) as $hook ) {
			add_action( $hook, $flush_queue_url, 10, 2 );
		}

		// Publishing or unpublishing a document changes who is outstanding. Flush only
		// when a document crosses into or out of 'publish', not on every draft/autosave.
		add_action(
			'transition_post_status',
			static function ( $new_status, $old_status, $post ) use ( $flush, $drop_overdue ) {
				if ( $new_status === $old_status || ( 'publish' !== $new_status && 'publish' !== $old_status ) ) {
					return;
				}
				if ( ! $post instanceof \WP_Post || Content_Keys::document() !== $post->post_type ) {
					return;
				}
				$flush();
				$drop_overdue();
			},
			10,
			3
		);
	}

	/**
	 * Resolve a handler-class seam: apply the filter and normalise the answer.
	 *
	 * The one place the dpma_*_handler_class filters are applied (Admin asks here too).
	 *
	 * @param string $filter  Handler-class filter name.
	 * @param string $fallback Fully-qualified default class, or '' for none.
	 * @return string Class name without a leading backslash; the default when the filtered value is not a non-blank string.
	 */
	public static function resolve_handler_class( string $filter, string $fallback = '' ): string {
		$handler_class = apply_filters( $filter, $fallback ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- every caller passes a literal dpma_*_handler_class filter name.
		if ( ! is_string( $handler_class ) || '' === trim( $handler_class ) ) {
			return ltrim( $fallback, '\\' );
		}
		return ltrim( $handler_class, '\\' );
	}

	/**
	 * Resolve the pending approvals handler class.
	 *
	 * @return string
	 */
	private function get_pending_approvals_handler_class(): string {
		return self::resolve_handler_class( 'dpma_pending_approvals_handler_class' );
	}

	/**
	 * Resolve the analytics handler class.
	 *
	 * @return string
	 */
	private function get_analytics_handler_class(): string {
		return self::resolve_handler_class( 'dpma_analytics_handler_class', __NAMESPACE__ . '\\Admin\\Analytics' );
	}

	/**
	 * Resolve the moderation handler class.
	 *
	 * @return string
	 */
	private function get_moderation_handler_class(): string {
		return self::resolve_handler_class( 'dpma_moderation_handler_class', __NAMESPACE__ . '\\Admin\\Moderation' );
	}

	/**
	 * Resolve the PDF manager handler class.
	 *
	 * @return string
	 */
	private function get_pdf_manager_handler_class(): string {
		return self::resolve_handler_class( 'dpma_pdf_manager_handler_class', __NAMESPACE__ . '\\PDF_Manager' );
	}

	/**
	 * Resolve and instantiate a handler class.
	 *
	 * Duck-typed: the class need not extend any Free base class. Silently
	 * no-ops if $class_name is empty, doesn't exist, or has no static instance().
	 *
	 * @param string $class_name Fully-qualified class name.
	 */
	private function resolve_component( string $class_name ): void {
		if ( '' !== $class_name && class_exists( $class_name ) && is_callable( array( $class_name, 'instance' ) ) ) {
			$class_name::instance();
		}
	}

	/**
	 * Resolve the active PDF manager instance.
	 *
	 * @return object The handler instance (a PDF_Manager or an extension's duck-typed override).
	 */
	private function get_pdf_manager_instance(): object {
		$handler_class = $this->get_pdf_manager_handler_class();

		// Duck-typed: an extension's PDF_Manager can override without extending the base.
		if ( class_exists( $handler_class ) && is_callable( array( $handler_class, 'instance' ) ) ) {
			return $handler_class::instance();
		}

		return PDF_Manager::instance();
	}

	/**
	 * Add the dark-mode gate class to <body> when the admin has enabled it.
	 *
	 * @param array $classes Existing body classes.
	 * @return array
	 */
	public function maybe_add_dark_mode_class( $classes = array() ): array {
		// F6-06 — untyped on purpose; see the note on the_content callbacks.
		// `body_class` is re-applied by themes and page builders, sometimes with a
		// non-array first argument.
		$classes = is_array( $classes ) ? $classes : array();
		if ( get_option( 'dpma_enable_dark_mode', false ) ) {
			$classes[] = 'dpma-dark-mode-enabled';
		}
		return $classes;
	}

	/**
	 * Footer retry for the opt-in dark layer.
	 *
	 * The main frontend enqueue pass adds `dpma-frontend-dark-mode` only during the
	 * wp_enqueue_scripts pass. A shortcode rendered programmatically (do_shortcode()
	 * in a widget, block or template) enqueues `dpma-frontend` after that pass has
	 * run, so on an opted-in site the body class is added but the dark sheet never
	 * loads. This priority-1 wp_footer pass (before late styles print) enqueues it
	 * whenever the base sheet ended up on the page. wp_enqueue_style() is idempotent,
	 * so a page that already enqueued the sheet in the normal pass is unaffected.
	 */
	public function enqueue_late_dark_mode(): void {
		if ( is_admin() ) {
			return;
		}

		if ( ! wp_style_is( 'dpma-frontend', 'enqueued' ) ) {
			return;
		}

		if ( ! get_option( 'dpma_enable_dark_mode', false ) ) {
			return;
		}

		wp_enqueue_style( 'dpma-frontend-dark-mode' );
	}

	/**
	 * Register frontend assets early so they can be enqueued anywhere.
	 */
	public function register_frontend_assets(): void {
		// Register styles
		wp_register_style(
			'dpma-frontend',
			self::asset_url( 'assets/css/frontend.css' ),
			array(),
			DPMA_VERSION
		);

		// S8-08: the FAQ feedback widget has ONE stylesheet, shared by the FAQ sheet
		// (a dependency) and the portal document view (enqueued there directly).
		wp_register_style(
			'dpma-frontend-feedback',
			self::asset_url( 'assets/css/frontend-feedback.css' ),
			array( 'dpma-frontend' ),
			DPMA_VERSION
		);

		wp_register_style(
			'dpma-frontend-faq',
			self::asset_url( 'assets/css/frontend-faq.css' ),
			array( 'dpma-frontend', 'dpma-frontend-feedback' ),
			DPMA_VERSION
		);

		// UXR-002: a FAQ's own page (card, breadcrumb, back link) has its own small sheet,
		// so the [dpma_faqs] list, which never renders one, does not carry those rules.
		wp_register_style(
			'dpma-frontend-faq-single',
			self::asset_url( 'assets/css/frontend-faq-single.css' ),
			array( 'dpma-frontend', 'dpma-frontend-faq' ),
			DPMA_VERSION
		);

		// This sheet styles the acknowledgement, approval and progress reports only. The
		// bookmarks and saved-searches lists use classes from the base sheet (S5-04), and
		// no report prints an icon-font glyph (S5-02).
		wp_register_style(
			'dpma-frontend-reports',
			self::asset_url( 'assets/css/frontend-reports.css' ),
			array( 'dpma-frontend' ),
			DPMA_VERSION
		);

		// 2026-05-07 perf refactor (H-2): split sub-bundles. Comprehension,
		// suggest-edit modal, and dark-mode rules were extracted from
		// frontend.css and registered separately so they only load on the
		// pages/configurations that actually need them.
		wp_register_style(
			'dpma-frontend-comprehension',
			self::asset_url( 'assets/css/frontend-comprehension.css' ),
			array( 'dpma-frontend' ),
			DPMA_VERSION
		);
		wp_register_style(
			'dpma-frontend-modal',
			self::asset_url( 'assets/css/frontend-modal.css' ),
			array( 'dpma-frontend' ),
			DPMA_VERSION
		);
		wp_register_style(
			'dpma-frontend-dark-mode',
			self::asset_url( 'assets/css/frontend-dark-mode.css' ),
			array( 'dpma-frontend' ),
			DPMA_VERSION,
			// Every rule in the file sits inside this same query, so a light-mode
			// visitor's browser downloads it at low priority instead of blocking
			// first paint on it. Dark-mode visitors are unaffected. The `screen`
			// type keeps the layer out of print: a dark-OS visitor who prints
			// would otherwise get light text tokens on paper.
			'screen and (prefers-color-scheme: dark)'
		);

		// PERF-F20: dpma-hub-styles was the ONLY frontend stylesheet not
		// registered here — it was registered AND enqueued in one render-time
		// call in trait-shortcodes-hub.php, passing array() as its dependency
		// list. Every sibling declares array( 'dpma-frontend' ), so hub.css had
		// no declared cascade order relative to the base it overrides; it
		// worked only because dpma-frontend happens to be enqueued earlier on
		// wp_enqueue_scripts, and any change to enqueue order would have
		// flipped the cascade silently.
		//
		// Registering it here also makes it a first-class handle: it can be
		// preloaded (wp_preload_resources, WP 6.1, inside the 6.7 floor) and
		// deregistered by a site. Neither was possible while it existed only
		// at render time. enqueue_hub_assets() predates register_frontend_assets()
		// and was simply never migrated.
		wp_register_style(
			'dpma-hub-styles',
			self::asset_url( 'assets/css/hub.css' ),
			array( 'dpma-frontend' ),
			DPMA_VERSION
		);

		// The hub's JS-capable marker (XD-php-008) is not registered here. It is a
		// pre-paint head marker (self::HEAD_MARKERS), inlined on a src-less handle
		// at its first enqueue, so the member landing page makes no render-blocking
		// request for it and pages without a hub read no file (F-S11-01).

		wp_register_style(
			'dpma-frontend-docsite',
			// Register the source path; asset_url() swaps in .min.css in
			// production and serves the readable source under SCRIPT_DEBUG,
			// matching every sibling frontend style (F-7).
			self::asset_url( 'assets/css/frontend-docsite.css' ),
			// The portal's document view carries the FAQ feedback widget; declaring its
			// sheet here prints it in the head with this one (F-S57-05), as the FAQ sheet does.
			array( 'dpma-frontend', 'dpma-frontend-feedback' ),
			DPMA_VERSION
		);

		// F-4: the compare panel an approver sees on a pending-version preview. Registered
		// here so it is a first-class handle; Document_Template::render_compare_panel()
		// enqueues it only when the panel prints, so no other reader of a document pays for it.
		wp_register_style(
			'dpma-frontend-document-compare',
			self::asset_url( 'assets/css/frontend-document-compare.css' ),
			array( 'dpma-document' ),
			DPMA_VERSION
		);

		// Script modules (including the dpma-frontend entry point) are registered
		// centrally in register_script_modules() so their dependency graph is
		// complete and WordPress emits a working import map. See that method.
	}

	/**
	 * Prime the options and transients read on every admin request in one query.
	 *
	 * Options never saved on a fresh install miss the autoload cache, and each
	 * transient is two option rows when no external object cache is active; read
	 * individually they cost one query apiece on every wp-admin page. Core's
	 * privacy policy-change check runs on every admin page, so the privacy text
	 * (and its retention settings) cannot be deferred to the privacy screen.
	 *
	 * FREE-L19: the list is the set of plugin reads a query probe found on
	 * every admin page (edit.php, users.php, options-general.php, the
	 * dashboard): the menu-bubble counts, the generation the owner's admin-bar
	 * count is keyed on and the per-user notice transients. Reads that only the
	 * dashboard makes are primed by the dashboard widget itself
	 * (Dashboard_Widget::register_widget()).
	 *
	 * @return void
	 */
	public static function prime_admin_option_caches(): void {
		// With a persistent object cache, transients live there, not in wp_options.
		if ( wp_using_ext_object_cache() ) {
			return;
		}

		$keys = array(
			'dpma_ack_retention_days',
			'dpma_edit_suggestions_retention_days',
			'dpma_faq_feedback_retention_days',
			'dpma_pdf_downloads_retention_days',
			'dpma_view_log_retention_days',
			'dpma_search_log_retention_days',
			'dpma_version_snapshot_limit',
			'dpma_owner_attestation_enabled',
			// Non-autoloaded generation the menu-bubble and admin-bar counts are
			// valid for (Pending_Approvals::count_generation()).
			'dpma_pending_viewer_gen',
			// Non-autoloaded generation the suggestion viewer count is valid for
			// (Edit_Suggestions::VIEWER_COUNT_GEN_OPTION), read on every admin page
			// by a reviewer who is not an administrator.
			'dpma_sugg_viewer_gen',
			// Read by the owner's admin-bar count (Pending_Approvals::get_pending_count_for_user())
			// on every admin page. Autoloaded once saved, but absent until an owner is assigned,
			// so a fresh install paid one miss per page (wpgate 2026-11-09 W-1).
			'dpma_document_owner_assignments',
		);

		$transients = array(
			'dpma_activation_redirect',
			'dpma_pending_version_count',
			'dpma_pending_suggestion_count',
		);

		$uid = get_current_user_id();
		if ( $uid > 0 ) {
			$transients[] = 'dpma_change_held_' . $uid;
			$transients[] = 'dpma_hold_conflict_' . $uid;
			$transients[] = 'dpma_schedule_held_' . $uid;
			$transients[] = 'dpma_owner_locked_' . $uid; // Read by the owner-locked notice in Meta_Fields.
			// The user's cached menu-bubble and admin-bar counts. Each is one fixed row
			// per user (the generation is in the value), so the names are known here.
			$transients[] = 'dpma_pending_viewer_count_' . $uid;
			$transients[] = 'dpma_pending_owner_count_' . $uid;
			$transients[] = 'dpma_sugg_viewer_count_' . $uid;
		}

		foreach ( $transients as $transient ) {
			$keys[] = '_transient_' . $transient;
			$keys[] = '_transient_timeout_' . $transient;
		}

		wp_prime_option_caches( $keys );
	}

	/**
	 * Script Module dependencies that are loaded on demand (`import()`), as the
	 * Script Modules API declares them, so they still join the import map.
	 *
	 * @param string ...$ids Module ids.
	 * @return array<int, array{id: string, import: string}>
	 */
	private static function dynamic_imports( string ...$ids ): array {
		return array_map(
			static function ( string $id ): array {
				return array(
					'id'     => $id,
					'import' => 'dynamic',
				);
			},
			$ids
		);
	}

	/**
	 * Register every plugin script module with its dependency graph.
	 *
	 * The modules are authored as native ES modules that import shared code via
	 * bare specifiers (e.g. `import { getConfig } from 'dpma-config'`). For the
	 * browser to resolve those specifiers, WordPress must emit an import map,
	 * which it builds from the dependencies declared here. Registering an entry
	 * module with empty deps (the previous state) left every bare import
	 * unresolved at runtime. Each module is registered with its SOURCE path;
	 * asset_url() serves the .min build in production and the source under
	 * SCRIPT_DEBUG. A module that imports nothing is listed with an empty
	 * dependency list, so every module has an import-map entry and the same
	 * registered handle.
	 *
	 * Hooked early on admin_enqueue_scripts (5) and enqueue_block_editor_assets (1)
	 * so registration precedes every enqueue_module() call. Re-enqueuing an
	 * already-registered module preserves these deps (WP's enqueue() ignores the
	 * src/deps args once a module id is registered). Public pages use
	 * {@see self::register_frontend_script_modules()}, the same graph without the
	 * admin-only modules.
	 *
	 * @since 1.0.0
	 */
	public function register_script_modules(): void {
		$this->register_script_module_graph( true );
	}

	/**
	 * Register the script modules a public page can enqueue.
	 *
	 * The same registry as {@see self::register_script_modules()} minus the
	 * modules under assets/js/admin/, which only admin and block-editor screens
	 * enqueue. Each registration resolves its .min sibling with a file_exists()
	 * (asset_url()), so registering the admin modules on every public request
	 * cost ~27 stats for ids no public page can enqueue (F-S37-02). The shared
	 * leaves stay in this graph: no front-end module depends on an admin one, so
	 * the import map is still closed.
	 *
	 * Hooked early on wp_enqueue_scripts (4) so registration precedes every
	 * enqueue_module() call.
	 *
	 * @since 1.0.0
	 */
	public function register_frontend_script_modules(): void {
		$this->register_script_module_graph( false );
	}

	/**
	 * Register the module registry, optionally without its admin-only modules.
	 *
	 * A module is admin-only when its source lives under assets/js/admin/, so a
	 * new admin module needs no second list to be kept in step.
	 *
	 * @param bool $include_admin Whether to register the assets/js/admin/ modules.
	 */
	private function register_script_module_graph( bool $include_admin ): void {
		if ( ! function_exists( 'wp_register_script_module' ) ) {
			return;
		}

		// id => array( source path, array of dependencies ). A dependency is a module
		// id (a static import, preloaded) or array( 'id' => …, 'import' => 'dynamic' )
		// for a module the entry only loads on demand with import(): it is mapped so
		// the bare specifier resolves, but not preloaded.
		$modules = array(
			// Shared leaf modules.
			'dpma-config'                 => array( 'assets/js/shared/config.js', array() ),
			'dpma-utils'                  => array( 'assets/js/shared/utils.js', array() ),
			'dpma-modal'                  => array( 'assets/js/shared/modal.js', array( 'dpma-utils' ) ),
			'dpma-dom-update'             => array( 'assets/js/shared/dom-update.js', array( 'dpma-utils' ) ),
			// fetch-helpers.js imports nothing; declaring a dependency here would add a
			// needless import-map and modulepreload edge on every page that loads it.
			'dpma-fetch-helpers'          => array( 'assets/js/shared/fetch-helpers.js', array() ),
			'dpma-toast'                  => array( 'assets/js/shared/toast.js', array( 'dpma-utils', 'dpma-config' ) ),
			'dpma-search-cache'           => array( 'assets/js/shared/search-cache.js', array( 'dpma-config' ) ),
			'dpma-reading-reach'          => array( 'assets/js/shared/reading-reach.js', array() ),
			// Confirm-then-mutate for admin row lists: single-instance inline
			// confirm + in-flight guard (JS26-F2-02 / F2-07 / F3-16).
			'dpma-row-list'               => array( 'assets/js/shared/row-list.js', array( 'dpma-dom-update', 'dpma-utils' ) ),
			// D-4: progress UI of the async job pipeline (start, poll, cancel,
			// download). Admin pages enqueue it with Jobs\Jobs_Rest::enqueue_runner().
			'dpma-job-runner'             => array( 'assets/js/shared/job-runner.js', array( 'dpma-fetch-helpers', 'dpma-utils', 'dpma-config' ) ),

			// Frontend feature modules.
			'dpma-search-render'          => array( 'assets/js/shared/search-render.js', array( 'dpma-utils' ) ),
			'dpma-search'                 => array( 'assets/js/frontend/search.js', array( 'dpma-utils', 'dpma-search-cache', 'dpma-fetch-helpers', 'dpma-dom-update', 'dpma-search-render' ) ),
			// F-S6-17: the acknowledgement gate / comprehension / read-time tracker contract shared by the
			// acknowledgement form and read-time capture (replaces form expando properties).
			'dpma-ack-gate'               => array( 'assets/js/frontend/ack-gate.js', array( 'dpma-utils' ) ),
			'dpma-acknowledgement'        => array( 'assets/js/frontend/acknowledgement.js', array( 'dpma-utils', 'dpma-toast', 'dpma-fetch-helpers', 'dpma-ack-gate' ) ),
			'dpma-readtime-capture'       => array( 'assets/js/frontend/readtime-capture.js', array( 'dpma-reading-reach', 'dpma-ack-gate' ) ),
			'dpma-faqs'                   => array( 'assets/js/frontend/faqs.js', array( 'dpma-utils', 'dpma-fetch-helpers' ) ),
			'dpma-saved-searches'         => array( 'assets/js/frontend/saved-searches.js', array( 'dpma-utils', 'dpma-toast', 'dpma-fetch-helpers', 'dpma-row-list' ) ),

			// Document-view modules.
			'dpma-reading-progress'       => array( 'assets/js/document/reading-progress.js', self::dynamic_imports( 'dpma-reading-reach' ) ),
			'dpma-search-highlight'       => array( 'assets/js/document/search-highlight.js', array( 'dpma-utils', 'dpma-config' ) ),

			// Frontend entry / standalone modules.
			// index.js loads dpma-saved-searches on idle, and dpma-acknowledgement / dpma-faqs /
			// dpma-search only where their markup exists, each with a dynamic import(); declaring
			// them static would have WordPress modulepreload them on every frontend page anyway.
			// dpma-search is enqueued (so preloaded) by the four search-form renderers (F-S13-02),
			// and dpma-acknowledgement by Acknowledgements::render_ack_banner() where the form prints.
			'dpma-frontend'               => array(
				'assets/js/frontend/index.js',
				array(
					'dpma-config',
					array(
						'id'     => 'dpma-search',
						'import' => 'dynamic',
					),
					array(
						'id'     => 'dpma-search-cache',
						'import' => 'dynamic',
					),
					array(
						'id'     => 'dpma-acknowledgement',
						'import' => 'dynamic',
					),
					array(
						'id'     => 'dpma-faqs',
						'import' => 'dynamic',
					),
					array(
						'id'     => 'dpma-saved-searches',
						'import' => 'dynamic',
					),
				),
			),
			'dpma-document'               => array( 'assets/js/document/index.js', array_merge( array( 'dpma-reading-progress' ), self::dynamic_imports( 'dpma-search-highlight' ) ) ),
			'dpma-toc'                    => array( 'assets/js/document/toc.js', array_merge( array( '@wordpress/interactivity', 'dpma-config' ), self::dynamic_imports( 'dpma-reading-reach' ) ) ),
			'dpma-tabs'                   => array( 'assets/js/frontend/tabs.js', array( '@wordpress/interactivity', 'dpma-utils' ) ),
			'dpma-bookmarks'              => array( 'assets/js/frontend/bookmarks.js', array( '@wordpress/interactivity', 'dpma-config', 'dpma-toast', 'dpma-fetch-helpers', 'dpma-utils' ) ),
			'dpma-suggest-edit'           => array( 'assets/js/frontend/suggest-edit.js', array( '@wordpress/interactivity', 'dpma-utils', 'dpma-modal', 'dpma-toast', 'dpma-fetch-helpers' ) ),
			'dpma-user-ack'               => array( 'assets/js/frontend/user-acknowledgements.js', array( 'dpma-config', 'dpma-utils', 'dpma-fetch-helpers', 'dpma-dom-update' ) ),
			'dpma-version-approval'       => array( 'assets/js/frontend/version-approval.js', array( 'dpma-config', 'dpma-utils', 'dpma-dom-update', 'dpma-fetch-helpers', 'dpma-row-list' ) ),
			'dpma-hub-scripts'            => array( 'assets/js/hub/index.js', array( '@wordpress/interactivity', 'dpma-config', 'dpma-utils', 'dpma-fetch-helpers' ) ),

			// Admin modules (the entry id matches the existing enqueue calls).
			// Registered here so the enqueue site can name it by id like every
			// other module. It was the one of JS-B-16's four sites whose re-passed
			// $src was load-bearing — it had never been added to this registry, so
			// enqueuing by id alone would have registered it with no source at all.
			'dpma-admin'                  => array( 'assets/js/admin/admin.js', array( 'dpma-fetch-helpers', 'dpma-utils' ) ),
			'dpma-admin-changelog'        => array( 'assets/js/admin/changelog.js', array( 'dpma-utils', 'dpma-config', 'dpma-dom-update', 'dpma-fetch-helpers', 'dpma-row-list' ) ),
			'dpma-analytics'              => array( 'assets/js/admin/analytics.js', array( 'dpma-config', 'dpma-utils' ) ),
			'dpma-page-gating'            => array( 'assets/js/admin/page-gating.js', array( 'dpma-config', 'dpma-utils', 'dpma-modal', 'dpma-fetch-helpers', 'dpma-row-list' ) ),
			// Commit step of the ZIP import: a second submit cannot go out (F16-03);
			// with the background commit, it runs as a job (PF-F27-1).
			'dpma-file-import'            => array( 'assets/js/admin/file-import.js', array( 'dpma-utils', 'dpma-config', 'dpma-job-runner' ) ),
			'dpma-ack-admin'              => array( 'assets/js/admin/ack-admin.js', array( 'dpma-config', 'dpma-modal', 'dpma-utils', 'dpma-fetch-helpers', 'dpma-row-list' ) ),
			// PF-F22-4: the attestation export's PDF runs as a background job.
			'dpma-attestation-export'     => array( 'assets/js/admin/attestation-export.js', array( 'dpma-job-runner' ) ),
			'dpma-report-toggle'          => array( 'assets/js/admin/report-toggle.js', array( 'dpma-config', 'dpma-utils' ) ),
			'dpma-admin-version-approval' => array( 'assets/js/admin/version-approval.js', array( 'dpma-config', 'dpma-utils', 'dpma-fetch-helpers', 'dpma-row-list' ) ),
			'dpma-rollback'               => array( 'assets/js/admin/rollback.js', array( 'dpma-config', 'dpma-utils', 'dpma-fetch-helpers', 'dpma-row-list' ) ),
			'dpma-document-type-panel'          => array( 'assets/js/admin/document-type-panel.js', array( 'dpma-config' ) ),
			// FREE-L11 — the block editor's Acknowledgement content & quiz modal,
			// loaded by the panel on first use (F-S2-07).
			'dpma-ack-content-modal'            => array( 'assets/js/admin/ack-content-modal.js', array( 'dpma-config', 'dpma-utils' ) ),
			'dpma-acknowledgement-panel'        => array( 'assets/js/admin/acknowledgement-panel.js', array_merge( array( 'dpma-config', 'dpma-utils' ), self::dynamic_imports( 'dpma-ack-content-modal' ) ) ),
			'dpma-governance-panel'             => array( 'assets/js/admin/governance-panel.js', array( 'dpma-config', 'dpma-utils' ) ),
			// FREE-L11 — the Version history modal loads the changelog inline editor
			// and the rollback module on demand and initialises them on its body.
			'dpma-version-panel'                => array( 'assets/js/admin/version-panel.js', array_merge( array( 'dpma-config', 'dpma-fetch-helpers', 'dpma-utils' ), self::dynamic_imports( 'dpma-admin-changelog', 'dpma-rollback' ) ) ),
			'dpma-suggestion-moderation'        => array( 'assets/js/admin/suggestion-moderation.js', array( 'dpma-config' ) ),
			'dpma-admin-confirm-reason-dialog'  => array( 'assets/js/admin/confirm-reason-dialog.js', array( 'dpma-config', 'dpma-modal', 'dpma-utils' ) ),
			// Settings tab shell. Registered HERE so its import of the shared
			// inline confirm resolves (JS26-F3-16); Settings::print_settings_tabs_script()
			// enqueues it by id.
			'dpma-settings-tabs'                => array( 'assets/js/admin/settings-tabs.js', array( 'dpma-row-list' ) ),
			// Repeater screens: both take row indices from dpma-row-list's
			// never-reuse allocator / positional renumbering (JS26-F2-03,
			// JS26-F3-04), so they are modules rather than classic scripts.
			'dpma-meta-fields'                  => array( 'assets/js/admin/meta-fields.js', array( 'dpma-config', 'dpma-utils', 'dpma-row-list', 'dpma-fetch-helpers' ) ),
			'dpma-settings-fields'              => array( 'assets/js/admin/settings-fields.js', array( 'dpma-utils', 'dpma-row-list', 'dpma-fetch-helpers' ) ),
			// The search box on the FAQ "Related Document" picker (S64-01).
			'dpma-faq-source-picker'            => array( 'assets/js/admin/faq-source-picker.js', array( 'dpma-config', 'dpma-utils', 'dpma-fetch-helpers' ) ),
			// The block editor's pre-publish warning for a FAQ with no source document (F-7).
			'dpma-faq-publish-check'            => array( 'assets/js/admin/faq-publish-check.js', array( 'dpma-config' ) ),
			// Members/user list: a module so its result count uses the shared plural
			// island helper (F21-09); class-user-list.php enqueues it by id.
			'dpma-user-list-admin'              => array( 'assets/js/admin/user-list.js', array( 'dpma-config', 'dpma-fetch-helpers', 'dpma-utils' ) ),
			// F-S4-10: the Compliance Overview reminder buttons and the category
			// list's Portal order column — modules so they import the shared fetch
			// helper rather than carry a classic-script twin of withDeadline().
			'dpma-overview'                     => array( 'assets/js/admin/overview.js', array( 'dpma-config', 'dpma-fetch-helpers', 'dpma-utils' ) ),
			'dpma-portal-order-admin'           => array( 'assets/js/admin/portal-order.js', array( 'dpma-config', 'dpma-fetch-helpers' ) ),
		);

		foreach ( $modules as $id => $module ) {
			if ( ! $include_admin && str_starts_with( $module[0], 'assets/js/admin/' ) ) {
				continue;
			}
			wp_register_script_module(
				$id,
				self::asset_url( $module[0] ),
				$module[1],
				DPMA_VERSION
			);
		}
	}

	/**
	 * Enqueue frontend assets on appropriate pages.
	 */
	public function enqueue_frontend_assets(): void {
		if ( ! $this->should_load_assets() ) {
			return;
		}

		self::enqueue_frontend_entry();

		// PERF-F20: gate the sub-bundles HERE, where the decision belongs, now
		// that matched_asset_shortcodes() no longer throws the shortcode names
		// away. The 2026-05-07 H-2 split moved WHAT loads without moving WHERE
		// the decision is made, so the gate stayed at the render site because
		// that is where it already was.
		//
		// The render-time wp_enqueue_style() calls in the shortcode traits are
		// deliberately KEPT. They remain the correct fallback for a programmatic
		// do_shortcode() from a widget, block, or template part, where the
		// shortcode never appears in $post->post_content and this scan cannot
		// see it. They stop being the PRIMARY path; they do not stop being a
		// path. Enqueueing an already-enqueued handle is a no-op, so the overlap
		// costs nothing.
		$sub_bundles = array(
			'hub'                   => 'dpma-hub-styles',
			'docs'                  => 'dpma-frontend-docsite',
			'faq'                   => 'dpma-frontend-faq',
			'faqs'                  => 'dpma-frontend-faq',
			'my_acknowledgements'   => 'dpma-frontend-reports',
			'compliance_report'     => 'dpma-frontend-reports',
			'user_acknowledgements' => 'dpma-frontend-reports',
			'pending_approvals'     => 'dpma-frontend-reports',
			'compliance_progress'   => 'dpma-frontend-reports',
		);

		// The public pages print no icon-font glyph: their icons are inline SVG
		// (dpma_icon()), so no shortcode asks for core's dashicons font, which core
		// loads on the front end only for the admin bar.
		foreach ( $this->matched_asset_shortcodes() as $shortcode ) {
			if ( isset( $sub_bundles[ $shortcode ] ) ) {
				wp_enqueue_style( $sub_bundles[ $shortcode ] );
				if ( 'hub' === $shortcode ) {
					self::enqueue_head_marker( 'dpma-hub-js-marker' );
				}
				// F-S3-01: the portal's narrow TOC is collapsed from the first frame.
				// The marker must print in <head>, so it is enqueued here and not at
				// render time, which is after wp_head.
				if ( 'docs' === $shortcode ) {
					self::enqueue_head_marker( 'dpma-toc-js-marker' );
				}
				// S5-01: a search-only FAQ list is hidden from the first frame, so
				// its marker also prints in <head>. Only [dpma_faqs] has a search
				// box; [dpma_faq] does not. The module is enqueued beside it so it
				// is preloaded and the hidden window is short (F-S13-02); the entry
				// still imports it on demand.
				if ( 'faqs' === $shortcode ) {
					self::enqueue_head_marker( 'dpma-faq-js-marker' );
					self::enqueue_module( 'dpma-faqs' );
				}
			}
		}

		// UXR-002: a FAQ's own page prints in <head> its list sheet (a dependency of
		// this one) and the page sheet; no shortcode in its content names either.
		if ( is_singular( Content_Keys::faq() ) ) {
			wp_enqueue_style( 'dpma-frontend-faq-single' );
		}

		// 2026-05-07 perf refactor (H-2): dark-mode CSS is now a separate
		// bundle gated by the same opt-in option that controls the body
		// class. Behaviour is preserved — never auto-activate on system
		// preference alone; the @media screen and (prefers-color-scheme: dark) inside
		// the bundle still applies the role of "OS-confirmed".
		if ( get_option( 'dpma_enable_dark_mode', false ) ) {
			wp_enqueue_style( 'dpma-frontend-dark-mode' );
		}

		// Comprehension quiz bundle: only on a single document where the
		// quiz is enabled. should_load_assets() also returns true for
		// shortcode-rendered hub/list pages, so guard explicitly on the
		// document CPT singular here.
		if ( is_singular( Content_Keys::document() ) ) {
			$current_doc_id = (int) get_queried_object_id();
			if ( $current_doc_id > 0 && Comprehension::is_enabled_for_document( $current_doc_id ) ) {
				wp_enqueue_style( 'dpma-frontend-comprehension' );
			}

			// G7 — read-time capture: passive dwell/reach capture attached to
			// the ack form when the site has switched capture on. The module
			// self-guards on the form's data-readtime-active attribute.
			if ( (bool) get_option( 'dpma_readtime_telemetry_enabled', false ) ) {
				self::enqueue_module( 'dpma-readtime-capture' );
			}
		}

		// Suggest-edit modal bundle: only for a visitor who will actually be given the
		// suggest button. Edit_Suggestions::can_render_suggest() is the same predicate
		// the button's `the_content` filter applies (logged in, may view, not a Form
		// type, allowed role), so logged-out visitors, non-suggesters and Form
		// documents no longer download the stylesheet. A programmatic render outside
		// this path enqueues the handle itself when it emits the button.
		// S1-9: the dead [pb_suggest_edit] has_shortcode branch is gone; the feature
		// renders inline via the document template.
		if ( is_singular( Content_Keys::document() ) && Feature_Flags::is_suggestions_enabled() ) {
			$suggest_doc_id = (int) get_queried_object_id();
			if ( $suggest_doc_id > 0 && Edit_Suggestions::instance()->can_render_suggest( $suggest_doc_id ) ) {
				wp_enqueue_style( 'dpma-frontend-modal' );
			}
		}

		// Set CSS custom properties from saved brand colours.
		$primary   = sanitize_hex_color( get_option( 'dpma_brand_colour_primary', '#0073aa' ) );
		$secondary = sanitize_hex_color( get_option( 'dpma_brand_colour_secondary', '#005a87' ) );
		$primary   = $primary ?: '#0073aa';
		$secondary = $secondary ?: '#005a87';

		// A11Y-10: the primary is a fill/border colour AND the text colour of links,
		// tabs and the portal navigation. When the admin's colour is too light to
		// read as text on the plugin's light surfaces, text gets a darker shade of
		// the same hue through --dpma-color-primary-text. When it already reads, no
		// override is printed and the stylesheet's default (the primary itself)
		// applies, so a theme that remaps the primary still carries its own text.
		$text_shade = Brand_Contrast::text_shade( $primary );
		$css        = sprintf(
			':root { --dpma-color-primary: %s; --dpma-color-primary-dark: %s; }',
			$primary,
			$secondary
		);
		if ( $text_shade !== $primary ) {
			$css .= sprintf( ' :root { --dpma-color-primary-text: %s; }', $text_shade );
		}
		// S10-05: labels drawn ON the primary fill. White is the stylesheet default
		// (consumers read var(--dpma-color-text-on-primary, var(--dpma-color-text-inverse)));
		// a light brand fill gets a dark label instead. Same "print nothing when fine" contract.
		$label = Brand_Contrast::label_on_fill( $primary );
		if ( Brand_Contrast::LABEL_LIGHT !== $label ) {
			$css .= sprintf( ' :root { --dpma-color-text-on-primary: %s; }', $label );
		}
		// CC-F-01: the same for labels on the hover/focus fill (the secondary colour).
		$label_dark = Brand_Contrast::label_on_fill( $secondary );
		if ( Brand_Contrast::LABEL_LIGHT !== $label_dark ) {
			$css .= sprintf( ' :root { --dpma-color-text-on-primary-dark: %s; }', $label_dark );
		}
		wp_add_inline_style( 'dpma-frontend', $css );
	}

	/**
	 * Enqueue admin assets
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_admin_assets( string $hook ): void {
		// WordPress derives admin page hooks from the menu title
		// (`{sanitize_title(parent_title)}_page_{slug}`), so matching the
		// `_page_{slug}` suffix via self::is_admin_page() is rename-proof — a
		// menu-title change cannot silently break asset loading. These are the
		// plugin admin pages that load the shared CSS/JS.
		$admin_page_slugs = array(
			'dpma-overview',
			'dpma-settings',
			'dpma-page-gating',
			'dpma-analytics',
			'dpma-moderation',
			'dpma-acknowledgements',
			'dpma-pending-approvals',
		);

		$is_plugin_admin_page = false;
		foreach ( $admin_page_slugs as $page_slug ) {
			if ( self::is_admin_page( $hook, $page_slug ) ) {
				$is_plugin_admin_page = true;
				break;
			}
		}

		$document_cpt     = Content_Keys::document();
		$faq_cpt          = Content_Keys::faq();
		$is_document_edit  = false;
		$is_faq_edit       = false;
		$is_user_list_edit = false;

		if ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			$screen            = get_current_screen();
			$is_document_edit  = $screen && $screen->post_type === $document_cpt;
			$is_faq_edit       = $screen && $screen->post_type === $faq_cpt;
			$is_user_list_edit = $screen && $screen->post_type === User_List::CPT;
		}

		// Tools and Evidence & Exports are tabbed screens with no other bundle: the tab shell is all they take.
		$is_tool_screen = self::is_admin_page( $hook, 'dpma-tools' ) || self::is_admin_page( $hook, 'dpma-exports' );

		// The Documents list screen (edit.php for the document CPT) loads only its
		// own small sheet: the inline "More filters" disclosure in its filter row is
		// styled in admin-documents-list.css, so the shared admin-core shell is not
		// parsed there. No script and no other bundle loads there.
		if ( 'edit.php' === $hook ) {
			$screen = get_current_screen();
			if ( $screen && $screen->post_type === $document_cpt ) {
				wp_enqueue_style(
					'dpma-admin-documents-list',
					self::asset_url( 'assets/css/admin-documents-list.css' ),
					array(),
					DPMA_VERSION
				);
			}
			return;
		}

		if ( ! $is_plugin_admin_page && ! $is_document_edit && ! $is_faq_edit && ! $is_user_list_edit && ! $is_tool_screen ) {
			return;
		}

		// The admin stylesheet is split into per-context bundles, each enqueued
		// conditionally by page hook below. `dpma-admin-core` is the always-loaded
		// shell (custom properties, badges, screen-reader-text utility, responsive
		// helpers, forced-colors fallback) — it is the dependency for every other
		// bundle.
		wp_enqueue_style(
			'dpma-admin-core',
			self::asset_url( 'assets/css/admin-core.css' ),
			array(),
			DPMA_VERSION
		);

		// Compliance Overview (KPI landing page) — top-level hook AND its
		// canonical submenu duplicate. The submenu band styles are NOT here:
		// Admin::print_menu_band_styles() is their single source on every
		// admin screen (S6-14).
		if ( self::is_admin_page( $hook, 'dpma-overview' ) ) {
			wp_enqueue_style(
				'dpma-admin-overview',
				self::asset_url( 'assets/css/admin-overview.css' ),
				array( 'dpma-admin-core' ),
				DPMA_VERSION
			);
		}

		// Analytics page.
		if ( self::is_admin_page( $hook, 'dpma-analytics' ) ) {
			wp_enqueue_style(
				'dpma-admin-analytics',
				self::asset_url( 'assets/css/admin-analytics.css' ),
				array( 'dpma-admin-core' ),
				DPMA_VERSION
			);
		}

		// Acknowledgements + Moderation share the same bundle (suggestion
		// compare/apply modal lives in the Moderation render flow).
		if ( self::is_admin_page( $hook, 'dpma-acknowledgements' ) || self::is_admin_page( $hook, 'dpma-moderation' ) ) {
			wp_enqueue_style(
				'dpma-admin-acks',
				self::asset_url( 'assets/css/admin-acks.css' ),
				array( 'dpma-admin-core' ),
				DPMA_VERSION
			);
		}

		// Document edit screens (post.php / post-new.php for the configured
		// document CPT) load the version meta-box, changelog editor and
		// rollback diff styles, plus the edit-screen-only families the shell
		// used to carry: the block editor sidebar panels, the quiz option rows
		// and the floating suggestion panel (S2-03). Listed first so the moved
		// rules keep their place ahead of the sheets below.
		if ( $is_document_edit ) {
			wp_enqueue_style(
				'dpma-admin-document-edit',
				self::asset_url( 'assets/css/admin-document-edit.css' ),
				array( 'dpma-admin-core' ),
				DPMA_VERSION
			);
			wp_enqueue_style(
				'dpma-admin-changelog',
				self::asset_url( 'assets/css/admin-changelog.css' ),
				array( 'dpma-admin-core' ),
				DPMA_VERSION
			);
			wp_enqueue_style(
				'dpma-admin-rollback',
				self::asset_url( 'assets/css/admin-rollback.css' ),
				array( 'dpma-admin-core' ),
				DPMA_VERSION
			);
		}

		// Settings, Tools, and Page Gating pages share admin-settings.css.
		// Enqueuing here (admin_enqueue_scripts, before admin_head) ensures the
		// stylesheet loads — wp_enqueue_style() called during page render is too
		// late for print_late_styles() in admin (requires group=1, which regular
		// enqueues don't set), so the CSS was silently dropped and the tab JS
		// had no CSS partner to hide inactive panels.
		// F3-06 — the Acknowledgements screen belongs in this condition. It uses
		// the same tabbed layout, and the rule that HIDES inactive panels lives
		// only in this stylesheet — so without it every panel renders at once
		// and the screen looks broken. It was enqueueing this from inside the
		// page BODY instead, which is exactly the call shape the comment above
		// records as silently dropped.
		// The tab shell (nav, panels, the rule that hides inactive panels) is its own
		// sheet, admin-tabs.css: tabbed screens that have no settings form (the
		// Acknowledgements and Tools screens, Analytics) need only that. The
		// settings-FORM rules stay in admin-settings.css, which builds on the shell and
		// loads only where a settings form renders (Settings, Page Gating). Registered
		// on the plugin's admin screens so a tabbed screen can enqueue it by handle.
		wp_register_style( 'dpma-admin-tabs', self::asset_url( 'assets/css/admin-tabs.css' ), array( 'dpma-admin-core' ), DPMA_VERSION );
		wp_register_style( 'dpma-admin-settings', self::asset_url( 'assets/css/admin-settings.css' ), array( 'dpma-admin-core', 'dpma-admin-tabs' ), DPMA_VERSION );
		if ( self::is_admin_page( $hook, 'dpma-settings' ) || self::is_admin_page( $hook, 'dpma-page-gating' ) ) {
			wp_enqueue_style( 'dpma-admin-settings' );
		} elseif ( self::is_admin_page( $hook, 'dpma-acknowledgements' ) || $is_tool_screen ) {
			wp_enqueue_style( 'dpma-admin-tabs' );
		}

		// The media frame for the PDF header-image control. The only image
		// upload field the plugin registers lives on dpma-settings
		// (trait-settings-registration-trait.php), and it used to call
		// wp_enqueue_media() from inside its own field body — i.e. after
		// wp_head had been printed. It survived on footer-targeting alone.
		if ( self::is_admin_page( $hook, 'dpma-settings' ) ) {
			wp_enqueue_media();
			wp_enqueue_script(
				'dpma-media-uploader',
				self::asset_url( 'assets/js/admin/media-uploader.js' ),
				// media-editor, not jquery: the script contains no jQuery, and
				// declaring jquery pulled it onto every settings page for a file
				// that never touches it (audit 2026-08-12, JS-C-08).
				array( 'media-editor' ),
				DPMA_VERSION,
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
		}

		/*
		 * Enqueue by id only. The real dependency graph is declared centrally
		 * in register_script_modules(); re-passing $src and an EMPTY $deps
		 * here is redundant and is a latent trap — it is inert only because
		 * WP_Script_Modules::enqueue() ignores both when the id is already
		 * registered, which holds solely because registration runs at an
		 * earlier hook priority. Any future call that lands first would
		 * register these modules with no dependencies at all (audit
		 * 2026-08-12, JS-B-16). The block-editor panels already do this.
		 */
		self::enqueue_module( 'dpma-admin' );

		// Changelog editor on document edit screens. The config island it reads
		// (dpma-changelog-config) is needed on EVERY document edit screen: the
		// classic editor's Version & Changelog box binds it at load, and the block
		// editor's Version history modal imports the module on demand
		// (version-panel.js, a declared dynamic dependency so it is in the import
		// map without being enqueued). Only the classic editor needs the module
		// loaded eagerly, so the block editor skips the enqueue (F-S3-11).
		if ( $is_document_edit ) {
			self::$needs_changelog_island = true;
			$edit_screen                  = get_current_screen();
			$is_block_editor              = $edit_screen && method_exists( $edit_screen, 'is_block_editor' ) && $edit_screen->is_block_editor();
			if ( ! $is_block_editor ) {
				self::enqueue_module( 'dpma-admin-changelog' );
			}
		}

		// The FAQ source picker's search box. Whether the list was cut is known only
		// when the box renders, so the module does nothing unless its island printed.
		if ( $is_faq_edit ) {
			self::enqueue_module( 'dpma-faq-source-picker' );

			// F-7 — the block editor's pre-publish panel for a FAQ with no source document.
			// The classic editor gets a server-side notice instead (Meta_Fields).
			$faq_screen = get_current_screen();
			if ( $faq_screen && method_exists( $faq_screen, 'is_block_editor' ) && $faq_screen->is_block_editor() ) {
				// The panel needs the editor's wp.* globals; a module cannot declare a
				// classic script dependency, so an empty handle carries them.
				wp_register_script(
					'dpma-faq-publish-check-editor-deps',
					false,
					array( 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-components', 'wp-dom-ready' ),
					DPMA_VERSION,
					true
				);
				wp_enqueue_script( 'dpma-faq-publish-check-editor-deps' );
				self::enqueue_module( 'dpma-faq-publish-check' );

				$faq_post = get_post();
				Json_Island::defer(
					'dpma-faq-publish-check-config',
					Meta_Fields::instance()->faq_publish_check_config(
						$faq_post instanceof \WP_Post ? (int) get_post_meta( $faq_post->ID, '_dpma_faq_source_document_id', true ) : 0
					)
				);
			}
		}

		// Suggestion moderation behaviours: Apply-As-Is confirm gate on the
		// Moderation review screen, and the floating suggestion panel on the
		// document edit screen. Each behaviour no-ops when its markup is absent.
		// i18n strings via JSON config island.
		//
		// On the edit screen the panel only exists when the document carries a
		// pending suggestion — the same condition under which
		// Moderation::add_suggestion_meta_box() registers the meta box it mounts
		// on — so the module (and its mount poll) loads only then. The edit
		// post's meta is already cached by the time this hook fires; a new
		// document (post-new.php) has none.
		$has_pending_suggestion = false;
		if ( $is_document_edit ) {
			$edit_post              = get_post();
			$has_pending_suggestion = $edit_post instanceof \WP_Post
				&& (bool) get_post_meta( $edit_post->ID, Privacy_Registry::META_PENDING_SUGGESTION, true );
		}
		if ( self::is_admin_page( $hook, 'dpma-moderation' ) || $has_pending_suggestion ) {
			self::enqueue_module( 'dpma-suggestion-moderation' );
		}
	}

	/**
	 * Check if frontend assets should be loaded
	 *
	 * @return bool
	 */
	private function should_load_assets(): bool {
		return array() !== $this->matched_asset_shortcodes() || $this->is_plugin_singular();
	}

	/**
	 * Whether the current request is a plugin-owned singular view.
	 *
	 * @return bool
	 */
	private function is_plugin_singular(): bool {
		return is_singular( Content_Keys::document() )
			|| is_singular( Content_Keys::faq() );
	}

	/**
	 * The plugin shortcodes present in the current post's content.
	 *
	 * PERF-F20: should_load_assets() used to discard this. Its regex already
	 * captured the shortcode name and then threw it away to return a bare
	 * bool, which meant the sub-bundles COULD NOT be gated at
	 * wp_enqueue_scripts even in principle — the information needed to decide
	 * had been deleted one line after it was obtained. That is why nine
	 * sub-bundle enqueues live at render time rather than at registration
	 * time.
	 *
	 * preg_match_all instead of preg_match: a page can carry more than one
	 * plugin shortcode, and stopping at the first would under-enqueue the rest.
	 *
	 * @return string[] Matched shortcode names, deduplicated. Empty when none.
	 */
	private function matched_asset_shortcodes(): array {
		global $post;

		if ( ! $post || ! isset( $post->post_content ) ) {
			return array();
		}

		// S1-9: regex updated from pb_* to dpma_* to match registered shortcodes.
		if ( ! preg_match_all(
			'/\[dpma_(hub|search|documents|faqs?|my_acknowledgements|compliance_report|bookmarks|saved_searches|user_acknowledgements|pending_approvals|compliance_progress|docs|kb)[\]\s]/',
			(string) $post->post_content,
			$matches
		) ) {
			return array();
		}

		return array_values( array_unique( $matches[1] ) );
	}

	/**
	 * Namespace key for one user's client-side search cache.
	 *
	 * Derived from the user ID plus a fingerprint of the user's roles and granted
	 * plugin (`dpma_*`) capabilities, then salted with wp_hash(), so it is not
	 * guessable from the ID and changes whenever the user's permissions do.
	 * Unrelated capabilities (the whole core set) are left out on purpose: they do
	 * not affect which documents a search returns, and including them would purge
	 * the cache on changes that mean nothing for it.
	 *
	 * @param int                 $user_id      User ID (greater than zero).
	 * @param array<int,string>   $roles        The user's role slugs.
	 * @param array<string,mixed> $capabilities The user's capability map (cap => granted).
	 * @return string 16 hex characters.
	 */
	public static function search_cache_user_key( int $user_id, array $roles, array $capabilities ): string {
		$roles = array_map( 'strval', array_values( $roles ) );
		sort( $roles );

		$granted = array();
		foreach ( $capabilities as $capability => $allowed ) {
			if ( $allowed && str_starts_with( (string) $capability, 'dpma_' ) ) {
				$granted[] = (string) $capability;
			}
		}
		sort( $granted );

		return substr( wp_hash( 'dpma_search_cache:' . $user_id . '|' . implode( ',', $roles ) . '|' . implode( ',', $granted ) ), 0, 16 );
	}

	/**
	 * Print frontend config as inline JSON for ES modules.
	 * Runs on wp_print_footer_scripts so data is available when modules execute.
	 */
	public function print_frontend_config(): void {
		if ( ! self::module_enqueued( 'dpma-frontend' ) ) {
			return;
		}

		// User-namespace for the IDB search cache, so a different user (or the same
		// user after a permission change) cannot read results cached for another
		// audience. The key is salted (wp_hash) and fingerprints the roles and
		// plugin capabilities the results depend on, so a role or capability change
		// rotates it and the client purges the old namespace. Guests share the
		// 'guest' bucket, which is acceptable because guest results are
		// non-role-gated.
		$current_user_id = get_current_user_id();
		$user_key        = 'guest';
		if ( $current_user_id > 0 ) {
			$current_user = wp_get_current_user();
			$user_key     = self::search_cache_user_key( $current_user_id, (array) $current_user->roles, (array) $current_user->allcaps );
		}

		// RF-07: login redirect target for the anonymous-401 search prompt.
		// Uses the core-documented $wp->request pattern (home_url() +
		// add_query_arg() against the parsed request) rather than trusting
		// $_SERVER directly, so the redirect target can't be used for an
		// open redirect. Mirrors current_frontend_url() in
		// Shortcodes_Saved_Items_Trait.
		global $wp;
		$current_url = isset( $wp->request ) ? home_url( add_query_arg( array(), $wp->request ) ) : home_url( '/' );

		$data = array(
			'restUrl'        => esc_url_raw( rest_url() ),
			'nonce'          => wp_create_nonce( 'wp_rest' ),
			'ajaxUrl'        => admin_url( 'admin-ajax.php' ),
			'ackNonce'       => wp_create_nonce( 'dpma_acknowledge' ),
			'frontendNonce'  => wp_create_nonce( 'dpma_frontend' ),
			'faqViewThrottleSeconds' => FAQ_Feedback::view_throttle_seconds(),
			'userKey'        => $user_key,
			'loginUrl'       => esc_url_raw( wp_login_url( $current_url ) ),
			'i18n'           => array(
				'loading'                   => __( 'Loading...', 'dantian-policy-management' ),
				'noResults'                 => __( 'No results found.', 'dantian-policy-management' ),
				'error'                     => __( 'An error occurred. Please try again.', 'dantian-policy-management' ),
				'ackSessionExpired'         => __( 'Your session has expired. Reload the page and sign in again.', 'dantian-policy-management' ),
				'sessionExpired'            => __( 'Your session has expired. Reload the page and sign in again.', 'dantian-policy-management' ),
				'loginRequired'             => __( 'Please log in to search.', 'dantian-policy-management' ),
				'logIn'                     => __( 'Log in', 'dantian-policy-management' ),
				'search'                    => __( 'Search', 'dantian-policy-management' ),
				'clear'                     => __( 'Clear', 'dantian-policy-management' ),
				'confirm'                   => __( 'I acknowledge that I have read and understood this document.', 'dantian-policy-management' ),
				'saveSearchEmpty'           => __( 'Enter a search term before saving.', 'dantian-policy-management' ),
				'saveSearchLoading'         => __( 'Saving search…', 'dantian-policy-management' ),
				'saveSearchSuccess'         => __( 'Search saved.', 'dantian-policy-management' ),
				'saveSearchError'           => __( 'Unable to save search.', 'dantian-policy-management' ),
				'searchResultsLabel'        => __( 'Search results', 'dantian-policy-management' ),
				'noResultsTryDifferent'     => __( 'No results found. Try different keywords.', 'dantian-policy-management' ),
				// F19-03: count-bearing messages ship every plural form the locale has
				// (see Plural_Forms); the script picks the form for the count.
				'resultsFoundPlural'        => Plural_Forms::table(
					'resultsFound',
					static function ( int $count ): string {
						/* translators: {count} is replaced client-side with the number of results; keep the token as written. */
						return _n( '{count} result found', '{count} results found', $count, 'dantian-policy-management' );
					}
				),
				'loadingResults'            => __( 'Loading search results', 'dantian-policy-management' ),
				'searchFailed'              => __( 'Search failed', 'dantian-policy-management' ),
				'fuzzyMatchNotice'          => __( 'Showing approximate matches for your search.', 'dantian-policy-management' ),
				// O-6: shown when the similarity search stopped at its candidate cap.
				'similarityTruncatedNotice' => __( 'Showing matches from the newest documents only.', 'dantian-policy-management' ),
				'didYouMean'                => __( 'Did you mean:', 'dantian-policy-management' ),
				'searchSuggestionsLabel'    => __( 'Search suggestions', 'dantian-policy-management' ),
				'ackProcessing'             => __( 'Processing...', 'dantian-policy-management' ),
				'ackButton'                 => __( 'Acknowledge', 'dantian-policy-management' ),
				'ackThanksTitle'            => __( 'Thank you!', 'dantian-policy-management' ),
				'ackConfirmedText'          => __( 'You have acknowledged this document.', 'dantian-policy-management' ),
				/* translators: {date} is replaced client-side with the date the acknowledgement expires; keep the token as written. */
				'ackExpiresOn'              => __( 'Expires: {date}', 'dantian-policy-management' ),
				'ackSuccessSr'              => __( 'Document acknowledged successfully', 'dantian-policy-management' ),
				/* translators: {title} is replaced client-side with the title of the page the reader came from; keep the token as written. */
				'ackSuccessReturnSr'        => __( 'Document acknowledged successfully. Return to: {title}', 'dantian-policy-management' ),
				/* translators: {attempt} is replaced client-side with the current retry number and {max} with the retry limit; keep both tokens as written. */
				'ackRetrying'               => __( 'Retrying… ({attempt}/{max})', 'dantian-policy-management' ),
				'ackRetryFailed'            => __( 'Unable to connect. Please check your connection and try again.', 'dantian-policy-management' ),
				'compqHeading'              => __( 'Quick comprehension check', 'dantian-policy-management' ),
				'compqAddedPlural'          => Plural_Forms::table(
					'compqAdded',
					static function ( int $count ): string {
						/* translators: {count} is replaced client-side with the number of comprehension questions added to the form; keep the token as written. */
						return _n( 'Comprehension check added — {count} question must be answered before you can acknowledge.', 'Comprehension check added — {count} questions must be answered before you can acknowledge.', $count, 'dantian-policy-management' );
					}
				),
				// i18n cluster (audit 2026-08-12, JS-A-05 / JS-B-03): keys the JS
				// read with an English fallback that no island supplied, so the
				// fallback was what always shipped. Literals below are the ones
				// the JS was already rendering — no visible change, only
				// translatability.
				'loadMore'                  => __( 'Load more results', 'dantian-policy-management' ),
				'faqLoadMore'               => __( 'Load more FAQs', 'dantian-policy-management' ),
				'faqLoadRetry'              => __( 'Retry loading FAQs', 'dantian-policy-management' ),
				'moreResultsLoadedPlural'   => Plural_Forms::table(
					'moreResultsLoaded',
					static function ( int $count ): string {
						/* translators: {count} is replaced client-side with the number of additional results; keep the token as written. */
						return _n( '{count} more result loaded', '{count} more results loaded', $count, 'dantian-policy-management' );
					}
				),
				// The form follows {total}: "Showing 3 of 1 result" is not a sentence a
				// shown-count form could get right.
				'showingXofYPlural'         => Plural_Forms::table(
					'showingXofY',
					static function ( int $total ): string {
						/* translators: {shown} is replaced client-side with the number of results shown, {total} with the total; keep both tokens as written. */
						return _n( 'Showing {shown} of {total} result', 'Showing {shown} of {total} results', $total, 'dantian-policy-management' );
					}
				),
				// JS-A-04: the saved-search removal success path had no announcement.
				'savedSearchRemoved'        => __( 'Saved search removed.', 'dantian-policy-management' ),
				'savedSearchRemoveError'    => __( 'Unable to remove saved search.', 'dantian-policy-management' ),
				// F19-04: the whole sentence, so the title can sit wherever the
				// language wants it; the script inserts the title as a link/text node.
				/* translators: {title} is replaced client-side with the title of the next document to acknowledge; keep the token as written. */
				'ackNextDocument'           => __( 'Next required document: {title}', 'dantian-policy-management' ),
				// The whole sentence, like ackNextDocument: the "Return to:" label used to
				// be a fragment the script concatenated the link after.
				/* translators: {title} is replaced client-side with a link to the page the reader came from; keep the token as written. */
				'ackReturnTo'               => __( 'Return to: {title}', 'dantian-policy-management' ),
				'showHighlights'            => __( 'Show highlights', 'dantian-policy-management' ),
				'hideHighlights'            => __( 'Hide highlights', 'dantian-policy-management' ),
				'highlightsVisible'         => __( 'Highlights visible', 'dantian-policy-management' ),
				'highlightsHidden'          => __( 'Highlights hidden', 'dantian-policy-management' ),
				'highlightResultPlural'     => Plural_Forms::table(
					'highlightResult',
					static function ( int $count ): string {
						/* translators: {count} is replaced client-side with the number of matches highlighted, {query} with the search query; keep the tokens as written. */
						return _n( '{count} match highlighted for “{query}”', '{count} matches highlighted for “{query}”', $count, 'dantian-policy-management' );
					}
				),
				// PERF-F21: the zero-match case states itself in the reserved bar
				// instead of leaving it blank. JS26-F4-14: the bar now reads the
				// whole sentence (highlightNoMatchesFor) so translators control
				// word order and quotes; the query is inserted via textContent.
				/* translators: %s: the search query. */
				'highlightNoMatchesFor'     => __( 'No matches for “%s”', 'dantian-policy-management' ),
				'compqIntro'                => __( 'Answer every question to enable the acknowledge button; your answers are checked when you submit.', 'dantian-policy-management' ),
				'compqLoadFailed'           => __( 'Could not load comprehension questions. Please reload the page.', 'dantian-policy-management' ),
				'compqCooldown'             => __( 'Too many failed attempts. Please try again later.', 'dantian-policy-management' ),
				'selectAllCorrect'          => __( 'Select all correct answers.', 'dantian-policy-management' ),
				'faqFeedbackThanksSr'       => __( 'Thank you for your feedback!', 'dantian-policy-management' ),
				'faqFeedbackError'          => __( 'Error submitting feedback. Please try again.', 'dantian-policy-management' ),
				'faqsFoundPlural'           => Plural_Forms::table(
					'faqsFound',
					static function ( int $count ): string {
						/* translators: {count} is replaced client-side with the number of FAQs found; keep the token as written. */
						return _n( '{count} FAQ found', '{count} FAQs found', $count, 'dantian-policy-management' );
					}
				),
				'faqsLoadedPlural'          => Plural_Forms::table(
					'faqsLoaded',
					static function ( int $total ): string {
						/* translators: {shown} is replaced client-side with the number of FAQs loaded so far, {total} with the total number; keep both tokens as written. */
						return _n( '{shown} of {total} FAQ loaded', '{shown} of {total} FAQs loaded', $total, 'dantian-policy-management' );
					}
				),
				'dismissNotification'       => __( 'Dismiss notification', 'dantian-policy-management' ),
				/* translators: Read out by screen readers as the name of a table of contents entry whose section the reader has read on this page (for example "Scope, read"). {title} is replaced client-side with the entry's title; keep the token as written. */
				'tocSectionRead'            => __( '{title}, read', 'dantian-policy-management' ),
			),
		);

		/**
		 * Filter the frontend config island before it is printed.
		 *
		 * Extensions append their own config keys and i18n strings here (the
		 * i18n sub-array is merged by key). All values are JSON-encoded for a
		 * data island — never executed — and consuming modules treat the
		 * config bag as untrusted data.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string,mixed> $data Config payload for the
		 *                                  dpma-frontend-config island.
		 */
		$data = apply_filters( 'dpma_frontend_config_data', $data );

		Json_Island::print( 'dpma-frontend-config', $data );
	}

	/**
	 * Print admin config as inline JSON for ES modules.
	 * Runs on admin_print_footer_scripts.
	 */
	public function print_admin_config(): void {
		if ( self::$needs_changelog_island ) {
			Json_Island::print(
				'dpma-changelog-config',
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'i18n'    => array(
						'missingMetadata'      => __( 'Missing post metadata.', 'dantian-policy-management' ),
						'updateFailed'         => __( 'Update failed.', 'dantian-policy-management' ),
						'deleteFailed'         => __( 'Delete failed.', 'dantian-policy-management' ),
						'ajaxFailed'           => __( 'AJAX request failed.', 'dantian-policy-management' ),
						'saving'               => __( 'Saving...', 'dantian-policy-management' ),
						'typeMajor'            => __( 'Major', 'dantian-policy-management' ),
						'typeMinor'            => __( 'Minor', 'dantian-policy-management' ),
						'typePatch'            => __( 'Patch', 'dantian-policy-management' ),
						// XD-php-001: inline-delete-confirmation strings — previously
						// hardcoded English literals in changelog.js. The row-action names
						// ride `action_labels` in the save reply.
						'save'                 => __( 'Save', 'dantian-policy-management' ),
						'cancel'               => __( 'Cancel', 'dantian-policy-management' ),
						'updated'              => __( 'Updated.', 'dantian-policy-management' ),
						'deleted'              => __( 'Deleted.', 'dantian-policy-management' ),
						/* translators: %s: version number being deleted. */
						'deletePrompt'         => __( 'Delete v%s?', 'dantian-policy-management' ),
						'deletePromptNoVersion' => __( 'Delete this entry?', 'dantian-policy-management' ),
						'confirmYes'           => __( 'Yes', 'dantian-policy-management' ),
						'confirmNo'            => __( 'No', 'dantian-policy-management' ),
						// Live-region announcements for the focus-restoring row
						// updates (audit 2026-08-12, JS-B-01). Added with the
						// i18n-cluster sweep (JS-B-03): the JS carried English
						// fallbacks for these from the moment they were written,
						// so without the keys the announcements shipped
						// untranslatable.
						'editingEntry'         => __( 'Editing changelog entry.', 'dantian-policy-management' ),
						'entryUpdated'         => __( 'Changelog entry updated.', 'dantian-policy-management' ),
						'editCancelled'        => __( 'Edit cancelled.', 'dantian-policy-management' ),
						'deleteCancelled'      => __( 'Deletion cancelled.', 'dantian-policy-management' ),
					),
				)
			);
		}

		// XD-php-001: confirm-reason-dialog.js dialog chrome (heading default,
		// button labels, empty-reason error, fallback prompt) — the module has
		// no other data source for these (per-trigger prompt text already
		// arrives via the data-dpma-confirm-reason attribute; see
		// class-pending-approvals-list-table.php).
		if ( self::module_enqueued( 'dpma-admin-confirm-reason-dialog' ) ) {
			Json_Island::print(
				'dpma-confirm-reason-dialog-config',
				array(
					'i18n' => array(
						'confirmButton'   => __( 'Confirm', 'dantian-policy-management' ),
						'cancelButton'    => __( 'Cancel', 'dantian-policy-management' ),
						'defaultPrompt'   => __( 'Confirm', 'dantian-policy-management' ),
						'fallbackPrompt'  => __( 'Reason:', 'dantian-policy-management' ),
						'reasonRequired'  => __( 'Please enter a reason.', 'dantian-policy-management' ),
					),
				)
			);
		}

		if ( self::module_enqueued( 'dpma-suggestion-moderation' ) ) {
			Json_Island::print(
				'dpma-suggestion-panel-config',
				array(
					'title'    => __( 'Suggestion to integrate', 'dantian-policy-management' ),
					'collapse' => __( 'Collapse suggestion panel', 'dantian-policy-management' ),
					'expand'   => __( 'Show suggestion panel', 'dantian-policy-management' ),
				)
			);
		}

		if ( self::module_enqueued( 'dpma-analytics' ) ) {
			Json_Island::print(
				'dpma-analytics-config',
				array(
					'i18n' => array(
						'chartUnavailable'     => __( 'Chart unavailable', 'dantian-policy-management' ),
						'chartUnavailableHelp' => __( 'Chart data could not be read. The same data is in the table below.', 'dantian-policy-management' ),
						// translators: Legend of the analytics search-count chart series, a plural noun that sits beside the "Views" and "Downloads" series labels.
						'searchesLabel'        => _x( 'Searches', 'analytics chart series label', 'dantian-policy-management' ),
						// UXR-011 / F19-03: the count is only known in the browser, so every
						// plural form the locale has is shipped and the script picks one.
						'viewsLabelPlural'     => Plural_Forms::table(
							'viewsLabel',
							static function ( int $count ): string {
								/* translators: %s is the page-view count, formatted for the viewing user's locale; keep %s as written. "view" is the noun, not the verb "to view". */
								return _nx( '%s view', '%s views', $count, 'analytics count unit: page views (noun)', 'dantian-policy-management' );
							}
						),
						'downloadsLabelPlural' => Plural_Forms::table(
							'downloadsLabel',
							static function ( int $count ): string {
								/* translators: %s is the file-download count, formatted for the viewing user's locale; keep %s as written. "download" is the noun, not the verb "to download". */
								return _nx( '%s download', '%s downloads', $count, 'analytics count unit: file downloads (noun)', 'dantian-policy-management' );
							}
						),
						'viewsSeriesLabel'     => __( 'Views', 'dantian-policy-management' ),
						'visitorsSeriesLabel'  => __( 'Visitors', 'dantian-policy-management' ),
						// i18n cluster (audit 2026-08-12): the downloads chart's
						// two series labels were the only members of this group
						// the island never supplied.
						'downloadsSeriesLabel' => __( 'Downloads', 'dantian-policy-management' ),
						'downloadUsersSeriesLabel' => __( 'Users', 'dantian-policy-management' ),
					),
					// BCP 47 tag of the viewing user's locale, so chart numbers are
					// grouped the way number_format_i18n() groups the tables beside them.
					'locale'  => str_replace( '_', '-', get_user_locale() ),
				)
			);
		}
	}
}
