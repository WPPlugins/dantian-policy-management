<?php
/**
 * Settings Page
 *
 * @package Dpma
 */

namespace Dpma\Admin;

use Dpma\Plugin;
use Dpma\Privacy_Registry;
use Dpma\Redirect_Notice;
use Dpma\Refusal;
use Dpma\Request;
use Dpma\Settings_Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// S2-4: trait files extracted from this class. Loaded here because the toolkit
// autoloader resolves only class files (class-*.php), not trait files.
// The administrator-only policy loads at boot through the autoloader; named here
// too so this class and its traits never depend on load order.
require_once dirname( __DIR__ ) . '/class-settings-policy.php';
require_once dirname( __DIR__ ) . '/class-refusal.php';
require_once __DIR__ . '/trait-settings-document-types.php';
require_once __DIR__ . '/trait-settings-sanitize-trait.php';
require_once __DIR__ . '/trait-settings-framework-trait.php';
require_once __DIR__ . '/trait-settings-generic-fields-trait.php';
require_once __DIR__ . '/trait-section-headers-trait.php';
require_once __DIR__ . '/trait-import-export-trait.php';
require_once __DIR__ . '/trait-roles-fields-trait.php';
require_once __DIR__ . '/trait-page-gating-field-trait.php';
require_once __DIR__ . '/trait-schedule-fields-trait.php';
require_once __DIR__ . '/trait-settings-registration-trait.php';

/**
 * Class Settings
 *
 * Handles the plugin settings page.
 */
class Settings {
	// S2-4: method groups extracted into traits for maintainability.
	use Settings_Document_Types_Trait;
	use Settings_Sanitize_Trait;
	use Settings_Framework_Trait;
	use Settings_Generic_Fields_Trait;
	use Settings_Section_Headers_Trait;
	use Settings_Import_Export_Trait;
	use Settings_Roles_Fields_Trait;
	use Settings_Page_Gating_Field_Trait;
	use Settings_Schedule_Fields_Trait;
	use Settings_Registration_Trait;


	/**
	 * Singleton instance
	 *
	 * @var Settings|null
	 */
	private static ?Settings $instance = null;

	/**
	 * Settings group name
	 *
	 * @var string
	 */
	private string $option_group = 'dpma_settings_group';

	/**
	 * Names of this group's registered options the current options.php save
	 * carries.
	 *
	 * Recorded by record_posted_group_options() on core's `allowed_options`
	 * filter, once it has verified the group's own nonce, and read by
	 * keep_option_absent_from_post(). Names only: no value is kept.
	 *
	 * @var string[]
	 */
	private array $posted_option_names = array();

	/**
	 * Whether the "administrator only" notice has already been queued this request.
	 *
	 * @var bool
	 */
	private bool $admin_only_notice_queued = false;

	/**
	 * Capability required to save this plugin's option groups.
	 *
	 * Filters `option_page_capability_{$group}` so the Settings API save path
	 * requires the same capability the screens gate on. See the constructor for
	 * why (F4-19).
	 *
	 * The Tools screen deliberately keeps its higher `manage_options` bar — it
	 * performs destructive imports and a full settings overwrite, which is a
	 * different class of action from editing a setting.
	 *
	 * @return string
	 */
	public function settings_page_capability(): string {
		return 'dpma_manage_settings';
	}

	/**
	 * Capability required to save the page-gating option group.
	 *
	 * D-02 — a gating rule decides what visitors can reach, and deleting one
	 * exposes the gated page to guests, so the group (which holds only that
	 * option) saves with `manage_options`, not the delegable
	 * `dpma_manage_settings`. options.php refuses a delegated save outright.
	 *
	 * @return string
	 */
	public function gating_page_capability(): string {
		return 'manage_options';
	}

	/**
	 * Get singleton instance
	 *
	 * @return Settings
	 */
	public static function instance(): Settings {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		// F4-19 — make the plugin's own capability actually able to save.
		//
		// The settings screens gate rendering on `dpma_manage_settings`, but both
		// option groups post to options.php, which enforces `manage_options` and
		// no `option_page_capability_*` filter was registered anywhere in either
		// variant. A user holding the custom capability therefore SAW the screen
		// and could not save it — "Cheatin' uh?" on submit, with the screen
		// having given no hint that would happen.
		//
		// This is a no-op on a default install: only `administrator` is granted
		// `dpma_manage_settings` (class-activator.php) and administrators already
		// hold `manage_options`. It matters on the sites the custom capability
		// exists FOR — one that grants it to a compliance-manager role, where the
		// screen currently renders and then refuses.
		//
		// Registered in the constructor rather than on admin_init so the filter
		// is present before options.php runs its check, regardless of hook order.
		add_filter( 'option_page_capability_' . $this->option_group, array( $this, 'settings_page_capability' ) );
		add_filter( 'option_page_capability_dpma_page_gating_group', array( $this, 'gating_page_capability' ) );

		add_action( 'admin_init', array( $this, 'register_settings' ) );

		// F4-12 — Settings owns its own shell assets, on the hook.
		//
		// The tabs CSS + JS used to be pulled in by print_settings_tabs_styles()
		// / print_settings_tabs_script() called from FIVE render bodies, which is
		// the shape DECISIONS 2026-07-19 exists to stop: a body-render
		// wp_enqueue_style() lands after <head> is printed, and the same pattern
		// shipped a settings screen with both tab panels stacked because the
		// panel-hiding rule never loaded.
		//
		// Priority 20 so Plugin::enqueue_admin_assets() (priority 10) has
		// registered the dpma-admin-core shell that dpma-admin-tabs and
		// dpma-admin-settings declare as a dependency — without it
		// WP_Dependencies silently drops the dependent style while
		// wp_style_is() still reports 'enqueued'.
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_settings_shell_assets' ), 20 );
		add_action( 'wp_ajax_dpma_search_gating_documents', array( $this, 'ajax_search_gating_documents' ) );
		add_action( 'wp_ajax_dpma_search_gating_pages', array( $this, 'ajax_search_gating_pages' ) );
		// F-S4-11: the no-JS add / delete forms on the Page Gating screen.
		add_action( 'admin_post_dpma_add_gating_rule', array( $this, 'handle_add_gating_rule' ) );
		add_action( 'admin_post_dpma_delete_gating_rule', array( $this, 'handle_delete_gating_rule' ) );
		add_action( 'admin_post_dpma_purge_analytics', array( $this, 'handle_purge' ) );
		add_action( 'admin_post_dpma_export_settings', array( $this, 'handle_export_settings' ) );
		add_action( 'admin_post_dpma_import_settings', array( $this, 'handle_import_settings' ) );
		add_action( 'admin_post_dpma_export_framework_template', array( $this, 'handle_export_framework_template' ) );
		add_action( 'admin_post_dpma_import_framework_taxonomy', array( $this, 'handle_import_framework_taxonomy' ) );
		add_action( 'admin_post_dpma_export_framework_assignments', array( $this, 'handle_export_framework_assignments' ) );
		add_action( 'admin_post_dpma_export_framework_assignment_template', array( $this, 'handle_export_framework_assignment_template' ) );
		add_action( 'admin_post_dpma_export_framework_paths', array( $this, 'handle_export_framework_paths' ) );
		add_action( 'admin_post_dpma_import_framework_assignments', array( $this, 'handle_import_framework_assignments' ) );

		// Document type management handlers.
		add_action( 'admin_post_dpma_add_document_type', array( $this, 'handle_add_document_type' ) );
		add_action( 'admin_post_dpma_edit_document_type', array( $this, 'handle_edit_document_type' ) );
		add_action( 'admin_post_dpma_delete_document_type', array( $this, 'handle_delete_document_type' ) );

		// The Document Types panel prints beside the settings form, outside it (its forms
		// submit to admin-post.php and HTML does not nest forms).
		add_action( 'dpma_settings_companion_panels', array( $this, 'print_document_types_companion' ) );

		// Contextual "next step" links beneath feature toggles. Each destination
		// page is registered by Admin::add_menu_pages() under the same option, so
		// the link is valid exactly when the toggle (and thus this link) is shown.
		add_filter( 'dpma_feature_action_links_dpma_enable_ack_system', array( $this, 'feature_links_ack_system' ) );
		add_filter( 'dpma_feature_action_links_dpma_enable_suggestions', array( $this, 'feature_links_suggestions' ) );
		add_filter( 'dpma_feature_action_links_dpma_enable_search_logging', array( $this, 'feature_links_search_logging' ) );

		// F-SETTINGS-IA (2026-07-13): "Configure" deep-links (the arrow is
		// appended by .dpma-feature-link's CSS, not the label string — see
		// R9, 2026-07-14) for master toggles that now live on the dedicated
		// Features tab but whose
		// detail settings live on a different tab. Reuses the same
		// dpma_feature_action_links_{option} mechanism above rather than a
		// new rendering path — appears only once the toggle is on, exactly
		// like the other next-step links. Toggles whose detail settings are
		// disclosed inline on the Features tab itself (Edit Suggestions'
		// role matrix, Show View Counts, Popular: Exclude Ack-Required) are
		// self-contained and need no Configure link.
		add_filter( 'dpma_feature_action_links_dpma_enable_versioning', array( $this, 'feature_links_versioning' ) );
		// R-18: Version Approval's dependent settings live on the Workflows tab.
		add_filter( 'dpma_feature_action_links_dpma_enable_version_approval', array( $this, 'feature_links_version_approval' ) );

		// R3 (2026-07-14): Page Gating's master toggle previously had no
		// Settings UI at all (wizard-only). Now that it is a normal Features
		// tab checkbox (Settings_Registration_Trait::add_content_fields()),
		// give it the same "next step" link as the other standalone-page
		// toggles (Edit Suggestions → moderation queue, Search Logging →
		// analytics report).
		add_filter( 'dpma_feature_action_links_dpma_enable_page_gating', array( $this, 'feature_links_page_gating' ) );

		// Regulatory Frameworks: the Tools "frameworks" tab (the CSV importer) is shown
		// only while this toggle is on, so the link is valid exactly when it is shown.
		add_filter( 'dpma_feature_action_links_dpma_enable_regulatory_frameworks', array( $this, 'feature_links_frameworks' ) );
	}

	/**
	 * Acknowledgement system → the Acknowledgements management page.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function feature_links_ack_system( array $links ): array {
		if ( current_user_can( 'dpma_view_acknowledgements' ) ) {
			$links[] = array(
				'label' => __( 'Manage acknowledgements', 'dantian-policy-management' ),
				'url'   => admin_url( 'admin.php?page=dpma-acknowledgements' ),
			);
		}

		// F-SETTINGS-IA (2026-07-13): the master toggle now lives on the
		// Features tab; its detail settings (default period, re-ack trigger,
		// reminders/schedules) live on the Acknowledgements tab. No extra
		// capability check — anyone reaching this settings page already
		// holds dpma_manage_settings.
		// R9 (2026-07-14): label is the bare verb — .dpma-feature-link already
		// appends "→" via CSS (::after, admin-settings.css); a literal arrow
		// in the string doubled it ("Configure → →"). Same fix applied to
		// feature_links_versioning() and feature_links_page_gating() below so
		// every "Configure" next-step link renders identically.
		$links[] = array(
			'label' => __( 'Configure', 'dantian-policy-management' ),
			'url'   => admin_url( 'admin.php?page=dpma-settings&tab=compliance' ),
		);

		return $links;
	}

	/**
	 * Versioning → the Content Management tab (Version Snapshot Limit).
	 *
	 * F-SETTINGS-IA (2026-07-13): the master toggle (and its self-contained
	 * Version History Details Visibility field) now live on the Features tab;
	 * the Version Snapshot Limit detail setting lives on Content Management.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function feature_links_versioning( array $links ): array {
		// R9 (2026-07-14): bare verb — see the comment in feature_links_ack_system()
		// above for why the literal arrow was removed.
		$links[] = array(
			'label' => __( 'Configure', 'dantian-policy-management' ),
			'url'   => admin_url( 'admin.php?page=dpma-settings&tab=content' ),
		);
		return $links;
	}

	/**
	 * Version Approval → the Workflows tab (dependent approval settings).
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function feature_links_version_approval( array $links ): array {
		$links[] = array(
			'label' => __( 'Configure', 'dantian-policy-management' ),
			'url'   => admin_url( 'admin.php?page=dpma-settings&tab=workflows' ),
		);
		return $links;
	}

	/**
	 * Page Gating → the standalone Page Gating screen.
	 *
	 * R3 (2026-07-14): the master toggle previously had no Settings UI path
	 * at all — it could only be switched on inside the one-shot Setup
	 * Wizard. Now that it is a normal Features-tab checkbox, wire the same
	 * "next step" pattern used by the other master toggles that live on a
	 * standalone admin page. No extra capability check — anyone reaching
	 * this settings page already holds dpma_manage_settings, the same
	 * capability that gates the Page Gating submenu itself.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function feature_links_page_gating( array $links ): array {
		$links[] = array(
			'label' => __( 'Configure', 'dantian-policy-management' ),
			'url'   => admin_url( 'admin.php?page=dpma-page-gating' ),
		);
		return $links;
	}

	/**
	 * Regulatory Frameworks → the Tools "frameworks" tab (the CSV importer).
	 *
	 * The Tools screen needs `manage_options`, which a delegated settings manager
	 * may not hold, so the link is offered only to a user who can open it.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function feature_links_frameworks( array $links ): array {
		if ( current_user_can( 'manage_options' ) ) {
			$links[] = array(
				'label' => __( 'Import frameworks', 'dantian-policy-management' ),
				'url'   => self::tools_tab_url( 'frameworks' ),
			);
		}
		return $links;
	}

	/**
	 * Edit Suggestions → the Moderation queue.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function feature_links_suggestions( array $links ): array {
		if ( current_user_can( 'dpma_approve_edits' ) ) {
			$links[] = array(
				'label' => __( 'Open moderation queue', 'dantian-policy-management' ),
				'url'   => admin_url( 'admin.php?page=dpma-moderation' ),
			);
		}
		return $links;
	}

	/**
	 * Search logging → the Search Analytics report.
	 *
	 * @param array $links Existing links.
	 * @return array
	 */
	public function feature_links_search_logging( array $links ): array {
		if ( current_user_can( 'dpma_view_analytics' ) ) {
			$links[] = array(
				'label' => __( 'View search analytics', 'dantian-policy-management' ),
				'url'   => admin_url( 'admin.php?page=dpma-analytics' ),
			);
		}
		return $links;
	}

	/**
	 * Announce that a log table was emptied.
	 *
	 * Fires the action every erasure fires, so each cache built from the
	 * table's rows (the "Did you mean" pool, the analytics aggregates) drops
	 * them at once instead of serving the wiped data until it expires.
	 *
	 * @param string $store_id Privacy_Registry store id of the emptied table.
	 * @return void
	 */
	private function purged_store( string $store_id ): void {
		/** This action is documented in includes/class-privacy.php */
		do_action( 'dpma_personal_data_erased', $store_id, 0 );
	}

	/**
	 * Empty a log store: truncate its table and drop the keys the registry lists
	 * as written with the same lifecycle (view logs: the pre-PF-F32-2 buffer
	 * transient, which the next flush would otherwise re-insert), then announce
	 * the purge. Reading the store from Privacy_Registry keeps a key added there
	 * later from drifting out of the reset.
	 *
	 * Nothing is announced or deleted unless the TRUNCATE itself succeeded: a
	 * refused statement leaves the rows in place, and the caller must not say
	 * otherwise.
	 *
	 * @param string $store_id Privacy_Registry id of a Free log table store.
	 * @return bool True when the store was emptied; false for an id that is not a table store or when the database refused the TRUNCATE.
	 */
	private function purge_log_store( string $store_id ): bool {
		global $wpdb;

		$store = Privacy_Registry::stores()[ $store_id ] ?? null;
		if ( ! is_array( $store ) || 'table' !== ( $store['kind'] ?? '' ) || empty( $store['key'] ) ) {
			return false;
		}

		$truncated = $wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', $wpdb->prefix . (string) $store['key'] ) );
		if ( false === $truncated ) {
			return false;
		}

		foreach ( (array) ( $store['related_keys'] ?? array() ) as $related_key ) {
			delete_transient( (string) $related_key );
		}

		$this->purged_store( $store_id );
		return true;
	}

	/**
	 * Handle manual purge of search and/or view logs.
	 */
	public function handle_purge(): void {
		check_admin_referer( 'dpma_purge_analytics', 'dpma_purge_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		// F3-001: server-side confirmation for an irreversible TRUNCATE — a JS
		// confirm() is UX only and can be replayed. Require the explicit confirm
		// field the form now submits before wiping any log table.
		$confirmed = isset( $_POST['dpma_purge_confirm'] ) && '1' === sanitize_key( wp_unslash( $_POST['dpma_purge_confirm'] ) );
		if ( ! $confirmed ) {
			wp_die( esc_html__( 'Please confirm the purge before submitting.', 'dantian-policy-management' ), 400 );
		}

		$target = isset( $_POST['purge_target'] ) ? sanitize_key( wp_unslash( $_POST['purge_target'] ) ) : '';

		// Privacy_Registry store ids the chosen target covers, in the order they are emptied.
		$wanted = array();
		if ( in_array( $target, array( 'search', 'all' ), true ) ) {
			$wanted[] = 'search_logs';
		}
		if ( in_array( $target, array( 'views', 'all' ), true ) ) {
			$wanted[] = 'view_logs';
		}
		if ( in_array( $target, array( 'downloads', 'all' ), true ) ) {
			$wanted[] = 'pdf_downloads';
		}

		$purged = array();
		$failed = array();
		foreach ( $wanted as $store_id ) {
			if ( $this->purge_log_store( $store_id ) ) {
				$purged[] = $store_id;
			} else {
				$failed[] = $store_id;
			}
		}

		// F3-001: log the irreversible purge to the governance audit trail — a
		// multi-admin plugin that ships Event_Log must record who wiped which logs.
		// Only a store that was really emptied is recorded.
		if ( array() !== $purged ) {
			\Dpma\Event_Log::info(
				'analytics_purge',
				// Who purged is the actor: the event's user_id column.
				array(
					'target' => $target,
					'stores' => $purged,
				)
			);
		}

		// The outcome is kept on the server (Redirect_Notice), not on the URL: a
		// query flag is text anyone can put in a link to make this screen print a
		// success message that never happened. $target is already validated
		// against the purge allow-list above, so only a known key is stored, and
		// the renderer rebuilds the sentence from it. A store the database would
		// not empty is reported on its own code, so a refused TRUNCATE never
		// reads as a purge. Own screen id, because the 'dpma-settings' slot
		// belongs to the notices Admin and the setup wizard take on every
		// Settings load.
		if ( array() !== $failed ) {
			Redirect_Notice::queue(
				'dpma-settings-tools',
				'purge_failed',
				array(
					'emptied' => count( $purged ),
					'failed'  => $failed,
				)
			);
		} else {
			Redirect_Notice::queue(
				'dpma-settings-tools',
				'purged',
				array(
					'ok'     => array() === $purged ? 0 : 1,
					'target' => array() === $purged ? '' : $target,
				)
			);
		}
		wp_safe_redirect( admin_url( 'admin.php?page=dpma-tools&tab=maintenance' ) );
		exit;
	}

	/**
	 * Register settings
	 */
	public function register_settings(): void {
		$this->register_cpt_options();
		$this->register_content_options();
		$this->register_compliance_options();
		$this->register_analytics_options();
		$this->register_email_options();
		$this->register_user_role_options();
		$this->register_system_options();

		// F3-04/F3-05 — R1 preservation. Must run AFTER every register_setting()
		// above, because it walks the group's allow-list; and it runs on the same
		// admin_init that options.php fires, so the filters are in place before
		// options.php processes the payload.
		$this->protect_unfielded_options_on_save();

		// F4-18 — the M-2 (2026-05-07) perf gate, moved to where it actually
		// gates something. It used to sit at the END of register_system_options()
		// with no statements after it, so returning early skipped nothing and
		// every section and field was still built on every admin_init, on every
		// admin page. The optimisation the comment described had never been in
		// effect.
		//
		// register_setting() above MUST stay unconditional: the Settings API uses
		// it for option whitelisting and sanitize-callback registration, and
		// options.php refuses a group it has not seen. The save does not need
		// sections or fields. The option_page_capability_{group} filters are bound
		// in the constructor, and nothing on the save path reads
		// $wp_settings_sections or $wp_settings_fields: they are consumed only by
		// render_settings_sections(), which runs on the plugin's own settings
		// screens, so options.php builds none of them.
		$scope = $this->settings_build_scope();
		if ( 'full' === $scope ) {
			$this->register_sections_and_fields();
		} elseif ( 'page-gating' === $scope ) {
			$this->register_page_gating_fields();
		}
	}

	/**
	 * Which sections and fields this request needs registered.
	 *
	 * - 'full': every section and field (the Settings screen, which renders them
	 *   through render_settings_sections()).
	 * - 'page-gating': the Page Gating screen, which renders one section holding one
	 *   field.
	 * - 'none': everything else, including options.php, Tools and Analytics, which
	 *   render no Settings API section.
	 *
	 * @return string 'full', 'page-gating' or 'none'.
	 */
	private function settings_build_scope(): string {
		// Render path: only when a plugin settings page is being
		// loaded (a display parameter; Request sanitises it).
		$page_param = Request::get_key( 'page' );
		if ( 'dpma-settings' === $page_param ) {
			return 'full';
		}

		return 'dpma-page-gating' === $page_param ? 'page-gating' : 'none';
	}

	/**
	 * Add settings fields
	 */
	private function add_settings_fields(): void {
		$this->add_cpt_fields();
		$this->add_user_role_fields();
		$this->add_content_fields();
		$this->add_compliance_fields();
		$this->add_email_fields();
		$this->add_search_fields();
		$this->add_analytics_fields();
		$this->add_system_fields();
	}

	/**
	 * Prime the option cache for every setting registered to this page's group in
	 * a single DB query, so the many per-field get_option() reads during render
	 * become cache hits. Unsaved, non-autoloaded keys are otherwise a per-key
	 * cache miss = one DB query each (~69 on the 7-tab page). No behaviour change;
	 * admin-only. wp_prime_option_caches() is WP 6.4+ (plugin floor is 6.7).
	 *
	 * @return void
	 */
	private function prime_settings_option_caches(): void {
		$option_names = array();

		foreach ( get_registered_settings() as $option_name => $args ) {
			if ( isset( $args['group'] ) && $this->option_group === $args['group'] ) {
				$option_names[] = $option_name;
			}
		}

		if ( array() !== $option_names ) {
			wp_prime_option_caches( $option_names );
		}
	}

	/**
	 * `pre_update_option` callback — a user who holds only the delegated
	 * `dpma_manage_settings` capability cannot change an administrator-only option.
	 *
	 * D-02 — the save capability is lowered from `manage_options` to
	 * `dpma_manage_settings` for the whole shared group (see the constructor), but
	 * an option in {@see self::admin_only_options()} (Free's own approval, exposure,
	 * history, retention and uninstall settings) is kept for such a user. The
	 * boot-time gate ({@see Settings_Policy::register()}) refuses it for every
	 * writer; this callback refuses it first on options.php so the screen can say
	 * so.
	 *
	 * Attached only by protect_unfielded_options_on_save(), i.e. only during an
	 * options.php POST for this group.
	 *
	 * @param mixed  $value     New value about to be written.
	 * @param string $option    Option name.
	 * @param mixed  $old_value Stored value.
	 * @return mixed The value to write; `$old_value` makes update_option() a no-op.
	 */
	public function keep_admin_only_option_for_delegated_user( $value, $option, $old_value ) {
		if ( current_user_can( 'manage_options' ) ) {
			return $value;
		}

		$registered = get_registered_settings();
		if ( ! isset( $registered[ $option ]['group'] ) || $this->option_group !== $registered[ $option ]['group'] ) {
			return $value;
		}

		if ( in_array( $option, $this->admin_only_options(), true ) ) {
			return $this->refuse_admin_only_change( $value, $old_value );
		}

		return $value;
	}

	/**
	 * Keep the stored value of an option the current user may not change, and say so once.
	 *
	 * @param mixed $value     New value about to be written.
	 * @param mixed $old_value Stored value.
	 * @return mixed `$old_value`, which makes update_option() a no-op.
	 */
	private function refuse_admin_only_change( $value, $old_value ) {
		if ( $this->setting_value_changed( $value, $old_value ) && ! $this->admin_only_notice_queued ) {
			$this->admin_only_notice_queued = true;
			add_settings_error(
				'dpma_settings_group',
				'dpma_admin_only_setting',
				__( 'Some settings can only be changed by an administrator. Those values were not saved.', 'dantian-policy-management' ),
				'warning'
			);
		}

		return $old_value;
	}

	/**
	 * Options in the shared settings group that only an administrator may change.
	 *
	 * Public Free API; the list itself is declared at boot in
	 * {@see Settings_Policy::ADMIN_ONLY_OPTIONS}, where every writer can reach it.
	 *
	 * @return string[] Option names.
	 */
	public function admin_only_options(): array {
		return Settings_Policy::admin_only_options();
	}

	/**
	 * Whether the current user may change a settings option on this screen.
	 *
	 * @param string $option Option name.
	 * @return bool False for an administrator-only option and a user without `manage_options`.
	 */
	public function current_user_can_change_option( string $option ): bool {
		return Settings_Policy::current_user_can_change_option( $option );
	}

	/**
	 * Show the administrator-only fields of a section read-only to a delegated user.
	 *
	 * D-02 — each such field is re-added with its callback wrapped, so its
	 * controls render inside a disabled fieldset, followed by a one-line note. Disabled controls are not
	 * submitted, so the save leaves the stored value as it is; the save
	 * chokepoint refuses a crafted value regardless.
	 *
	 * @param string $page       Settings page slug.
	 * @param string $section_id Settings section ID.
	 * @return void
	 */
	private function lock_admin_only_fields( string $page, string $section_id ): void {
		global $wp_settings_fields;

		if ( current_user_can( 'manage_options' ) || empty( $wp_settings_fields[ $page ][ $section_id ] ) ) {
			return;
		}

		$admin_only = $this->admin_only_options();

		foreach ( $wp_settings_fields[ $page ][ $section_id ] as $field_id => $field ) {
			$args   = isset( $field['args'] ) && is_array( $field['args'] ) ? $field['args'] : array();
			$option = (string) ( $args['option'] ?? $field_id );
			if ( ! empty( $args['dpma_admin_only_locked'] ) || ! in_array( $option, $admin_only, true ) || ! is_callable( $field['callback'] ?? null ) ) {
				continue;
			}

			$callback                       = $field['callback'];
			$args['dpma_admin_only_locked'] = true;

			// Re-adding the same id replaces the field in place, keeping its position.
			add_settings_field(
				(string) $field_id,
				(string) ( $field['title'] ?? '' ),
				static function ( $field_args ) use ( $callback ): void {
					echo '<fieldset class="dpma-admin-only-field" disabled>';
					$callback( $field_args );
					echo '</fieldset>';
					printf(
						'<p class="description dpma-admin-only-note">%s</p>',
						esc_html__( 'Only an administrator can change this setting.', 'dantian-policy-management' )
					);
				},
				$page,
				$section_id,
				$args
			);
		}
	}

	/**
	 * Whether a settings write would change the stored value.
	 *
	 * Scalars are compared as strings so a sanitized false and a stored '' count as
	 * the same unchanged setting.
	 *
	 * @param mixed $value     New value.
	 * @param mixed $old_value Stored value.
	 */
	private function setting_value_changed( $value, $old_value ): bool {
		if ( is_scalar( $value ) && is_scalar( $old_value ) ) {
			return (string) $value !== (string) $old_value;
		}

		return maybe_serialize( $value ) !== maybe_serialize( $old_value );
	}

	/**
	 * F3-04/F3-05 — prevent options.php nulling options that have no control on
	 * the submitted page, without putting their values in the DOM.
	 *
	 * WordPress's options.php iterates the whole allow-list for the submitted
	 * option_page and calls `update_option( $option, null )` for anything absent
	 * from `$_POST` — which is R1: saving one settings tab wiped every option in
	 * the shared group that had no control on screen.
	 *
	 * Cancelling the write is strictly better than re-posting values: no second
	 * render, no values in the DOM, and it protects an option whether or not it
	 * has a control.
	 *
	 * The invariant it relies on (C-03): a rendered control always posts its key
	 * — checkbox lists and repeaters print a presence sentinel (see
	 * print_presence_sentinel()), boolean checkboxes a hidden "0". So a key absent
	 * from the POST means no control was rendered on this load, and only then is
	 * the stored value kept.
	 *
	 * F04-02 — the decision is made at WRITE time by one generic
	 * `pre_update_option` filter, not by walking get_registered_settings() here.
	 * This method runs at admin_init@10; an add-on registering options into the
	 * same group at admin_init@11 was never seen by a walk here. By the
	 * time options.php writes, every add-on's registration is in place.
	 *
	 * Scoped hard: only attached during an actual options.php POST for THIS
	 * group, and only cancels writes to options registered to this group that
	 * are genuinely missing from the payload. A programmatic `update_option()` of
	 * an option outside the group is untouched, and an option the user really
	 * did submit saves normally.
	 */
	private function protect_unfielded_options_on_save(): void {
		// A save of THIS group is an options.php POST carrying the group's own nonce
		// (settings_fields() prints it: field `_wpnonce`, action `{group}-options`).
		// Verifying it here, instead of trusting the `option_page` field and
		// options.php's later check, scopes the guard to a genuine save of this group
		// and lets the field names be read in the same scope as the check. Another
		// plugin's settings save carries a different action and attaches nothing.
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), $this->option_group . '-options' ) ) {
			return;
		}

		// The submitted names are read where options.php resolves the group's
		// allow-list: on `allowed_options`, after every admin_init registration
		// (an add-on's included) and before the update loop. Last priority, so
		// core's own merge of register_setting() names has run.
		add_filter( 'allowed_options', array( $this, 'record_posted_group_options' ), PHP_INT_MAX );

		add_filter( 'pre_update_option', array( $this, 'keep_option_absent_from_post' ), 10, 3 );

		// F04-04 — options.php applies one capability to the whole group, and it is
		// lowered above for Free's settings. Keep the stricter bar for the rest.
		// Priority 11 so an option absent from the POST has already been reset to
		// its stored value and does not raise the notice.
		add_filter( 'pre_update_option', array( $this, 'keep_admin_only_option_for_delegated_user' ), 11, 3 );
	}

	/**
	 * `allowed_options` callback (core since 5.5) — record which of this group's
	 * registered options the options.php POST carries.
	 *
	 * Attached only by protect_unfielded_options_on_save(). Each registered
	 * name is checked against the request by name; no request key is listed or
	 * kept. The allow-list itself is returned unchanged.
	 *
	 * @param array<string, string[]> $allowed Option group => registered option names.
	 * @return array<string, string[]> The allow-list, unchanged.
	 */
	public function record_posted_group_options( $allowed ) {
		if ( ! isset( $_POST['_wpnonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), $this->option_group . '-options' ) ) {
			return $allowed;
		}

		$names = array();
		foreach ( (array) ( $allowed[ $this->option_group ] ?? array() ) as $name ) {
			$name = (string) $name;
			if ( isset( $_POST[ $name ] ) ) {
				$names[] = $name;
			}
		}
		$this->posted_option_names = $names;

		return $allowed;
	}

	/**
	 * `pre_update_option` callback (core since 3.9) — keep the stored value of a
	 * group option whose key the options.php POST does not carry.
	 *
	 * Attached only by protect_unfielded_options_on_save(), i.e. only during an
	 * options.php POST for this group.
	 *
	 * @param mixed  $value     New value about to be written.
	 * @param string $option    Option name.
	 * @param mixed  $old_value Stored value.
	 * @return mixed The value to write; `$old_value` makes update_option() a no-op.
	 */
	public function keep_option_absent_from_post( $value, $option, $old_value ) {
		$registered = get_registered_settings();
		if ( ! isset( $registered[ $option ]['group'] ) || $this->option_group !== $registered[ $option ]['group'] ) {
			return $value;
		}

		// Present in the payload — the user's submitted value wins, including an
		// intentionally emptied field (a sentinel posts '').
		if ( in_array( $option, $this->posted_option_names, true ) ) {
			return $value;
		}

		return $old_value;
	}

	/**
	 * Print the presence sentinel for an option whose control can post nothing.
	 *
	 * Invariant (C-03): a rendered settings control always posts its key. A
	 * checkbox list with every box unticked, or a repeater with every row
	 * removed, posts no key at all — and the save guard keeps the stored value
	 * of any option absent from the POST, so the change was silently discarded
	 * (unticking every approver role could never revoke approval authority).
	 * A hidden `name="{option}" value=""` printed BEFORE the control posts the
	 * key; any ticked box or kept row (`{option}[]` / `{option}[key]`) replaces
	 * the scalar with an array, and the sanitizers map `''` to `array()`.
	 *
	 * Plain name, not `[__present]`, so a first save (add_option sanitizing a
	 * second time) still sees a plain value.
	 *
	 * @param string $option Option name.
	 * @return void
	 */
	public function print_presence_sentinel( string $option ): void {
		printf( '<input type="hidden" name="%s" value="">', esc_attr( $option ) );
	}

	public function render_page(): void {
		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			Refusal::deny( __( 'You do not have permission to access this page.', 'dantian-policy-management' ) );
		}

		$this->prime_settings_option_caches();

		$tab_groups = $this->get_settings_tab_groups();

		// The server decides the open tab (?tab=, else the last one this user opened, else
		// the first), so the page is painted with that panel showing and the tab module
		// has no switch left to make after first paint.
		$active_tab = self::resolve_settings_tab(
			array_keys( $tab_groups ),
			Request::get_key( 'tab' ),
			self::remembered_tab( 'dpma_settings_active_tab' )
		);
		?>
		<div class="wrap dpma-settings-wrap dpma-admin-root">
			<h1><?php esc_html_e( 'Dantian Policy Management Settings', 'dantian-policy-management' ); ?></h1>

			<?php
			$this->restore_settings_errors( self::DOCUMENT_TYPES_NOTICE_SCREEN );
			settings_errors();
			?>

			<div id="dpma-settings-tabs" class="dpma-settings-tabs dpma-settings-tabs--vertical" data-storage-key="dpma_settings_active_tab">
				<?php $this->render_settings_tabs_nav( $tab_groups, $active_tab ); ?>
				<div class="dpma-tab-panels">
					<form id="dpma-settings-options-form" method="post" action="options.php" data-dpma-dirty-guard="1" novalidate>
						<?php
						settings_fields( $this->option_group );

						// R1: options.php null-writes every option in the posted group whose
						// input is absent from $_POST. A handful of options are registered to
						// the main group but have no rendered field here (wizard/programmatic-
						// only, e.g. dpma_document_tag_tax) — without this they were silently
						// wiped on every settings save. protect_unfielded_options_on_save()
						// cancels that write at save time, so the save is a no-op for them.
						// Cross-screen options (page gating, analytics) now live in their own
						// groups and are unaffected here.
						// F3-04/F3-05 — the dry-run render that used to sit here is gone.
						//
						// It rendered every panel into a throwaway buffer, string-matched
						// `name="opt"` in the result to learn which options had controls, and
						// emitted hidden inputs carrying the CURRENT VALUE of the rest so
						// options.php would not null them (R1). Two problems with that:
						//
						// - Every section callback and all ~110 field callbacks ran twice, and
						// the per-tab extension action that fired after each panel (since
						// removed) ran twice per tab per load. Any add-on callback with a side
						// effect ran twice.
						// - Every field-less option in the shared group was serialised into the
						// page DOM, view-source, browser history and print output. Escaped, so
						// not XSS, but a disclosure — and not hypothetical: it once emitted
						// a secret stored in the same group.
						//
						// R1 is now prevented at SAVE time instead (see
						// protect_unfielded_options_on_save()), which needs neither a second
						// render nor the values in the DOM.

						// Render the panels. render_settings_tab_panel()
						// escapes at source via the WP Settings API, so nothing here echoes a
						// variable.
						foreach ( $tab_groups as $tab_id => $group ) {
							if ( 'upgrade' === $tab_id ) {
								continue;
							}
							$this->render_settings_tab_panel( (string) $tab_id, $group['sections'], (string) $tab_id === $active_tab );
						}

						// D0098: Save Changes sits inside the form, directly under the open
						// panel's fields and above any companion panel, so the first primary
						// button below a tab's fields is the one that saves them. A button
						// inside its own form needs no form="" association. The Upgrade tab
						// has no settings fields, so settings-tabs.js hides this wrapper (via
						// the [hidden] attribute) while that tab is active; until it runs,
						// admin-tabs.css hides it behind the pre-paint marker whenever the
						// Upgrade panel is the active one. Never hidden by the server: without
						// JS every panel shows, including the settings fields that need this
						// button.
						echo '<div id="dpma-settings-submit-wrap" class="dpma-settings-submit-wrap">';
						submit_button();
						echo '</div>';
						?>
					</form>

					<?php
					/**
					 * Prints companion panels beside the settings form, outside it.
					 *
					 * Fires after the shared settings form and its Save button, and before the
					 * Upgrade panel, inside the tab-panel container. A form cannot nest in
					 * another, and a control that must not be saved by everyone who can save
					 * the shared form (a different capability) cannot join it, so such a
					 * control is printed here as a panel of its own. A listener prints
					 * `<section class="dpma-tab-panel dpma-tab-panel--companion" data-dpma-companion-of="{tab id}">`,
					 * adding ` is-active` to the class when `$active_tab` is that tab; the tab
					 * script shows the panel with its tab (settings-tabs.js). The panel carries
					 * its own forms and its own Save button. Output must be escaped by the
					 * listener, and a listener checks the capability its controls need.
					 *
					 * Free's Document Types panel is a listener: it submits to admin-post.php
					 * and is a companion of the Content Management tab.
					 *
					 * @since 1.0.0
					 *
					 * @param string $active_tab Id of the tab the request opens.
					 */
					do_action( 'dpma_settings_companion_panels', $active_tab );

					// F-13 (2026-11-07): the maintenance tools (data purge, version
					// repair) are no longer a companion panel here. They sit on the Tools
					// screen's Maintenance tab, away from the Save button of this form.

					if ( isset( $tab_groups['upgrade'] ) ) {
						$this->render_upgrade_panel( 'upgrade' === $active_tab );
					}
					?>
				</div>
			</div>

		</div><?php // close .wrap ?>

		<?php
		// F4-12 — the print_settings_tabs_styles()/_script() pair that stood here
		// moved to Settings::enqueue_settings_shell_assets() on
		// admin_enqueue_scripts. A body-render enqueue lands after <head> is
		// printed; this screen is in TABS_SHELL_SCREENS.
	}

	/**
	 * Get the tab layout for settings groups
	 *
	 * @return array
	 */
	private function get_settings_tab_groups(): array {
		// The `compliance` tab (labelled "Acknowledgements & Notifications") holds
		// the reminders and schedules settings, so there is no separate reminders
		// tab. The `workflows` tab holds the version-approval and review sign-off
		// settings. Analytics-specific instrumentation stays on the Analytics
		// submenu page; the Settings sections are configuration only.
		// Vertical grouped rail (2026-06-16 IA reorg): tabs carry a `group` band so
		// the nav renders SETUP / FEATURES / SYSTEM / UPGRADE dividers, matching the
		// Tools page rail. Array order = nav order; an extension may insert tabs
		// and append sections to existing tabs by id.
		//
		// F8 (2026-08-21) moved two SECTIONS between tabs and relabelled one tab;
		// F-12 (2026-11-07) regrouped the notification settings by task. No tab KEY
		// changed, and no option name or option group changed — a section id is only
		// ever the fifth argument to add_settings_field(), while the group a value
		// saves into is fixed by register_setting(). See the per-tab notes below for
		// what moved and why.
		$tab_groups = array(
			// F-SETTINGS-IA (2026-07-13): dedicated "Features" tab, array-first
			// (and therefore the default-active/landing tab) — supersedes the
			// 2026-07-13 "Content Management is array-first" decision below.
			// Every feature master toggle lives in dpma_features_section, so
			// giving it its own tab, rather than sharing Content Management,
			// gives admins one obvious place to turn features on/off and makes
			// the `&tab=features` deep-links used by extensions + docs resolve to a
			// real tab instead of a heading buried on another tab. Tab KEY is
			// new but additive — extensions inject into EXISTING tabs by id
			// via the dpma_settings_tab_groups filter below; introducing a new
			// key does not affect that.
			'features'   => array(
				'label'    => __( 'Features', 'dantian-policy-management' ),
				'group'    => 'setup',
				'sections' => array( 'dpma_features_section' ),
			),
			// F-SETTINGS-LAND (2026-07-13): Content Management no longer needs
			// to be array-first now that dpma_features_section has its own
			// "Features" tab above — its own sections keep their existing
			// order. Tab KEY is unchanged — extensions inject into this by id.
			'content'    => array(
				'label'    => __( 'Content Management', 'dantian-policy-management' ),
				'group'    => 'setup',
				'sections' => array( 'dpma_document_section', 'dpma_meta_display_section' ),
			),
			'setup'      => array(
				'label'    => __( 'Appearance', 'dantian-policy-management' ),
				'group'    => 'setup',
				// Presentation only. (An extension that registers more frontend
				// themes adds its picker section here through the filter below.)
				// CPT/taxonomy slug plumbing (dpma_cpt_section) lives on the System
				// tab and access/audience config (dpma_access_section) lives on the
				// User Management tab — see Free R3 IA split, 2026-07-05.
				'sections' => array( 'dpma_branding_section' ),
			),
			'users'      => array(
				'label'    => __( 'User Management', 'dantian-policy-management' ),
				'group'    => 'setup',
				// dpma_access_section (the access-denied copy) was re-homed here from the
				// former "General" tab in the Free R3 IA split (2026-07-05) and moved on to
				// the Access & Privacy tab with the other who-can-see-what settings
				// (FREE-M10, 2026-10-25).
				'sections' => array( 'dpma_user_roles_section', 'dpma_user_lists_section' ),
			),
			'compliance' => array(
				// F8(b) 2026-08-21: relabelled, because the tab now carries the whole
				// notification surface rather than acknowledgements alone. The KEY stays
				// `compliance` — it is the extension injection contract
				// (dpma_settings_tab_groups), extensions add fields to dpma_ack_section
				// and dpma_reminders_section against it, and the setup wizard and the
				// Acknowledgements screen both deep-link `&tab=compliance`. Same
				// label-is-not-key rule that let `workflows` read "Version Approval".
				'label'    => __( 'Acknowledgements & Notifications', 'dantian-policy-management' ),
				'group'    => 'features',
				// Reminders merged in: one tab for everything acknowledgement-related.
				// F8(b): dpma_email_templates_section re-homed here from the System tab.
				// The eleven notification subject lines were configured a tab away from
				// the schedules that send them.
				// F-12 (2026-11-07) reverses F8(b)'s "sender stays on System": the sender
				// (dpma_email_section: From Name, From Email) now sits on this tab,
				// directly before the subject lines, together with the reminder body
				// (dpma_ack_reminder_body), so an admin sets who an email comes from,
				// what it says and when it is sent in one place. The tab is not
				// feature-gated, so the sender stays reachable with acknowledgements
				// off. The review-alert pair left for the Approval & Review tab.
				// dpma_comprehension_section was registered with four fields and a section
				// renderer but wired to NO tab, so render_settings_sections() never reached
				// it and the comprehension-quiz defaults were unreachable in the UI while
				// still being saveable via register_setting(). Fixed 2026-08-21; it sits
				// beside dpma_ack_section because the quiz gates acknowledgement (G8), so
				// the two are configured together.
				'sections' => array( 'dpma_ack_section', 'dpma_comprehension_section', 'dpma_reminders_section', 'dpma_email_section', 'dpma_email_templates_section' ),
			),
			// 2E-005(c): "Workflows" over-promised — and the mismatch already produced a
			// real docs error (first-run P-1: doc 06 pointed at the old "Workflows" tab
			// for a toggle that lives on Features). The tab KEY stays `workflows`: it is
			// the extension injection contract (dpma_settings_tab_groups) and renaming
			// it would break add-on targeting for a cosmetic gain.
			// FREE-L7 (2026-10-25): relabelled "Approval & Review". The tab holds two
			// jobs — version approval (gated by the Features switch) and the periodic
			// Document Review sign-off — and "Version Approval" named only the first,
			// so with approval off it showed review fields under an approval heading.
			'workflows'  => array(
				'label'    => __( 'Approval & Review', 'dantian-policy-management' ),
				'group'    => 'features',
				// Version-approval workflow first; extensions add their own approval
				// sections to it via the dpma_settings_tab_groups filter. The review
				// sign-off section follows (it is independent of version changes), and
				// F-12 (2026-11-07) adds the owner review reminders after it: the
				// Review Alerts switch and schedule left Reminders & Schedules. The
				// review cycle per risk tier stays in that section's cadence matrix,
				// which holds acknowledgement columns too.
				'sections' => array( 'dpma_version_approval_section', 'dpma_review_signoff_section', 'dpma_review_reminders_section' ),
			),
			'search'     => array(
				'label'    => __( 'Search', 'dantian-policy-management' ),
				'group'    => 'features',
				// Promoted from System tab: search has more toggles than Workflows.
				// F8(a) 2026-08-21: the analytics/retention/view-telemetry fields that
				// had accumulated in dpma_search_section moved out to
				// dpma_analytics_section on the System tab — they were filed here only
				// because the search log was the first thing they retained. What is left
				// is query matching and search-surface excerpts. Tab KEY unchanged.
				// FREE-M10 (2026-10-25): dpma_rest_allow_anonymous and
				// dpma_hide_documents_from_guests left for the Access & Privacy tab
				// (dpma_guest_access_section) — they govern who may see documents, not how
				// a query is matched. check_public_access() and the e2e spec now deep-link
				// `&tab=privacy`.
				'sections' => array( 'dpma_search_section' ),
			),
			// FREE-M10 (2026-10-25): "who can see documents anonymously, and what personal
			// data do we keep?" used to span Search, Features, Acknowledgements &
			// Notifications, System Configuration and User Management. One tab now holds:
			// guest and REST access, the access-denied copy, history visibility, the
			// acknowledgement IP switch, and the identity/IP capture and retention
			// fields (dpma_analytics_section, moved whole so an extension's retention fields
			// registered against that id follow it). The KEY is new and additive; no
			// existing key changed. It sits in the `features` band right after Search so
			// the band stays contiguous (settings-admin.md 2026-06-16: a split band
			// prints a duplicate header on the rail).
			'privacy'    => array(
				'label'    => __( 'Access & Privacy', 'dantian-policy-management' ),
				'group'    => 'features',
				'sections' => array( 'dpma_guest_access_section', 'dpma_access_section', 'dpma_history_privacy_section', 'dpma_ack_privacy_section', 'dpma_analytics_section' ),
			),
			'system'     => array(
				'label'    => __( 'System Configuration', 'dantian-policy-management' ),
				'group'    => 'system',
				// dpma_cpt_section (post type/taxonomy slug plumbing) re-homed here
				// from the former "General" tab — Free R3 IA split, 2026-07-05.
				// Post type/taxonomy slugs + uninstall behaviour. PDF export promoted to
				// its own tab.
				// F8(a) 2026-08-21 moved dpma_analytics_section here from the Search tab;
				// FREE-M10 (2026-10-25) moved it on to the Access & Privacy tab, where
				// every "what data do we keep, and for how long" decision now reads as
				// one block. Uninstall behaviour stays here.
				// F8(b): dpma_email_templates_section left for the Acknowledgements &
				// Notifications tab, to sit with the schedules and bodies of the same
				// emails. F-12 (2026-11-07): the From Name/From Email pair
				// (dpma_email_section) followed it there.
				'sections' => array( 'dpma_cpt_section', 'dpma_uninstall_section' ),
			),
			'pdf'        => array(
				'label'    => __( 'PDF Export', 'dantian-policy-management' ),
				'group'    => 'system',
				// dpma_pdf_org_section holds the organisation/regulatory-identifier
				// fields (F-ORG-FIELDS, 2026-07-13) — re-homed here from
				// dpma_branding_section (Appearance) since they are PDF/governance
				// metadata, not brand presentation.
				'sections' => array( 'dpma_pdf_section', 'dpma_pdf_org_section' ),
			),
			'upgrade'    => array(
				// F-UXR-04: in Free there are no integrations to configure, so
				// "Integrations & Upgrade" over-promises — the label is just
				// "Upgrade" (the CTA). An extension that fills the panel through
				// `dpma_upgrade_panel` may relabel the tab through the filter below.
				'label'    => __( 'Upgrade', 'dantian-policy-management' ),
				'group'    => 'upgrade',
				'sections' => array(),
			),
		);

		// An extension adds its own settings tabs through the
		// dpma_settings_tab_groups filter below.

		/**
		 * Filter the settings tab groups so extensions
		 * can append their own settings sections to existing tabs without
		 * modifying Free. Each value in the returned array is itself an
		 * array with `label` (string) and `sections` (string[]) — section
		 * ids must already be registered via `add_settings_section()`.
		 *
		 * @param array $tab_groups Tab id => { label, sections }.
		 */
		$filtered = apply_filters( 'dpma_settings_tab_groups', $tab_groups );

		return $this->normalise_settings_tab_groups( $filtered, $tab_groups );
	}

	/**
	 * Make the `dpma_settings_tab_groups` filter output safe to render.
	 *
	 * F04-11 — filter output is untrusted input. A tab with no `sections` key passed
	 * null to a typed array parameter and a missing `label` was read bare, so one
	 * malformed extension took the whole Settings page down. Entries that are not
	 * arrays are dropped, `sections` becomes a list of section id strings and
	 * `label` defaults to the tab id. Other keys (such as `group`) are kept. A
	 * filter that returns something other than an array leaves the built-in tabs.
	 *
	 * @param mixed $filtered Filter output.
	 * @param array $built_in Tab groups before the filter.
	 * @return array Tab id => { label, sections, ... }.
	 */
	private function normalise_settings_tab_groups( $filtered, array $built_in ): array {
		if ( ! is_array( $filtered ) ) {
			return $built_in;
		}

		$tab_groups = array();
		foreach ( $filtered as $tab_id => $group ) {
			if ( ! is_array( $group ) || '' === (string) $tab_id ) {
				continue;
			}

			$sections = is_array( $group['sections'] ?? null ) ? $group['sections'] : array();

			$group['label']    = is_string( $group['label'] ?? null ) ? $group['label'] : (string) $tab_id;
			$group['sections'] = array_values( array_filter( $sections, 'is_string' ) );

			$tab_groups[ $tab_id ] = $group;
		}

		return $tab_groups;
	}

	/**
	 * Render tab navigation buttons
	 *
	 * @param array  $tab_groups Tab definitions.
	 * @param string $active_tab Id of the tab the request opens (see resolve_settings_tab()).
	 */
	private function render_settings_tabs_nav( array $tab_groups, string $active_tab = '' ): void {
		if ( empty( $tab_groups ) ) {
			return;
		}

		// Band dividers for the vertical rail. A tab whose `group` is unset (or not
		// a known band) simply renders under the current band without a new header,
		// so third-party tabs degrade gracefully. Mirrors the Tools page rail.
		$group_labels = array(
			'setup'    => __( 'Setup', 'dantian-policy-management' ),
			// 2E-002: this band label must not duplicate the "features" TAB label
			// (under the Setup band — the master feature-toggles page).
			// Renamed here (the band) rather than the tab, since the tab is the
			// specific destination users hunt for; the band is just a rail divider.
			'features' => __( 'Feature Settings', 'dantian-policy-management' ),
			'system'   => __( 'System', 'dantian-policy-management' ),
			'upgrade'  => __( 'Upgrade', 'dantian-policy-management' ),
		);

		// RF-6: count tabs per band so a band divider only renders when the band
		// groups more than one tab. A single-tab band (Free's "Upgrade" band
		// sitting directly above its only "Upgrade" tab) is a redundant adjacent
		// duplicate label.
		$band_counts = array();
		foreach ( $tab_groups as $band_group ) {
			$b = isset( $band_group['group'] ) ? (string) $band_group['group'] : '';
			if ( '' !== $b ) {
				$band_counts[ $b ] = ( $band_counts[ $b ] ?? 0 ) + 1;
			}
		}

		echo '<div class="dpma-tabs-nav" role="tablist" aria-orientation="vertical">';
		$current_group = null;
		foreach ( $tab_groups as $tab_id => $group ) {
			$is_active  = (string) $tab_id === $active_tab;
			$band       = isset( $group['group'] ) ? (string) $group['group'] : '';
			$band_label = $group_labels[ $band ] ?? '';
			// A band is only a meaningful grouping when it holds >1 tab.
			$multi_band = ( ( $band_counts[ $band ] ?? 0 ) > 1 ) && '' !== $band_label;

			if ( $band !== $current_group && $multi_band ) {
				$current_group = $band;
				echo '<span class="dpma-tools-nav-group" aria-hidden="true">' . esc_html( $band_label ) . '</span>';
			}

			$button_id = 'dpma-tab-btn-' . $tab_id;
			$panel_id  = 'dpma-tab-panel-' . $tab_id;

			// RF-5: the band divider above is aria-hidden, so the 4-band grouping
			// is conveyed only visually. Give each tab in a multi-tab band a
			// band-qualified accessible name ("Approval & Review, Feature Settings") so
			// screen-reader users get the grouping instead of a flat list. The
			// visible label stays inside the accessible name (WCAG 2.5.3
			// label-in-name).
			$aria_label = '';
			if ( $multi_band ) {
				$aria_label = sprintf(
					/* translators: 1: settings tab label, 2: settings rail band/group name */
					_x( '%1$s, %2$s', 'settings tab accessible name: tab label, band name', 'dantian-policy-management' ),
					$group['label'],
					$band_label
				);
			}

			// no-js-exempt: tab switcher — every panel renders and stays visible unless the pre-paint marker is set, and that marker is withdrawn at load unless settings-tabs.js ran, so no panel is unreachable without JS.
			echo '<button type="button" id="' . esc_attr( $button_id )
				. '" class="dpma-tabs-nav__button' . ( $is_active ? ' is-active' : '' )
				. '" role="tab" aria-controls="' . esc_attr( $panel_id )
				. '" aria-selected="' . ( $is_active ? 'true' : 'false' )
				. '" data-tab-target="' . esc_attr( $panel_id ) . '"';
			if ( '' !== $aria_label ) {
				echo ' aria-label="' . esc_attr( $aria_label ) . '"';
			}
			echo '>' . esc_html( $group['label'] ) . '</button>';
		}
		echo '</div>';
	}

	/**
	 * Whether an extension supplies the upgrade panel's content (hooks
	 * `dpma_upgrade_panel`). When one does, Free shows none of its own
	 * upgrade copy.
	 *
	 * @return bool
	 */
	private function upgrade_panel_is_extended(): bool {
		return (bool) has_action( 'dpma_upgrade_panel' );
	}

	/**
	 * The Settings tab the request opens: `?tab=` when it names a tab, else the
	 * tab this user last opened, else the first.
	 *
	 * The Upgrade tab is never restored from memory: it has no Save button, so
	 * restoring it would strand every later visit there. It opens only when the
	 * URL names it.
	 *
	 * Pure logic — no WordPress calls.
	 *
	 * @param array<int|string, mixed> $tab_ids    Tab ids, in nav order.
	 * @param string                   $requested  The `tab` query value ('' when absent).
	 * @param string                   $remembered The stored tab id ('' when none).
	 * @return string A tab id, or '' when there are no tabs.
	 */
	public static function resolve_settings_tab( array $tab_ids, string $requested, string $remembered = '' ): string {
		$ids = array_map( 'strval', $tab_ids );
		if ( in_array( $requested, $ids, true ) ) {
			return $requested;
		}

		if ( 'upgrade' !== $remembered && in_array( $remembered, $ids, true ) ) {
			return $remembered;
		}

		return $ids[0] ?? '';
	}

	/**
	 * Render a tab panel with the requested sections
	 *
	 * @param string $tab_id Section group identifier.
	 * @param array  $section_ids Section IDs to display.
	 * @param bool   $is_active Whether this tab is active.
	 */
	private function render_settings_tab_panel( string $tab_id, array $section_ids, bool $is_active ): void {
		$panel_id    = 'dpma-tab-panel-' . $tab_id;
		$tab_btn_id  = 'dpma-tab-btn-' . $tab_id;
		printf(
			'<section id="%1$s" class="dpma-tab-panel%2$s" role="tabpanel" aria-labelledby="%3$s">',
			esc_attr( $panel_id ),
			$is_active ? ' is-active' : '',
			esc_attr( $tab_btn_id )
		);

		$this->render_settings_sections( $section_ids );

		echo '</section>';
	}

	/**
	 * Whether a conditional field row starts collapsed, judged from the saved options.
	 *
	 * Mirrors the rule settings-fields.js applies on load: an element carrying
	 * `dpma-conditional` is shown only while every checkbox named by a
	 * `dpma-when--<option>` token is checked, and a checkbox renders checked when
	 * its option reads as '1' (render_checkbox_field(): `checked( $value, true )`).
	 * It is a first-paint guess only. settings-fields.js recomputes the state from
	 * the live checkboxes and removes the tag, so a wrong guess is corrected there,
	 * and a missing script leaves the row visible. An element without
	 * `dpma-conditional` is never guessed at, because nothing would take it over.
	 *
	 * @param string[] $tokens Class tokens of the field row.
	 * @return bool True when the row should be tagged `dpma-pre-collapsed`.
	 */
	private function conditional_starts_collapsed( array $tokens ): bool {
		if ( ! in_array( 'dpma-conditional', $tokens, true ) ) {
			return false;
		}

		foreach ( $tokens as $token ) {
			if ( ! str_starts_with( $token, 'dpma-when--' ) ) {
				continue;
			}
			if ( '1' !== (string) get_option( substr( $token, strlen( 'dpma-when--' ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Tag the conditional field rows of a section that start collapsed.
	 *
	 * Core (4.2 and later) copies a field's `class` argument onto its <tr> in
	 * do_settings_fields(), so appending `dpma-pre-collapsed` to the argument of every
	 * field that conditional_starts_collapsed() expects to be hidden lets the
	 * admin disclosure marker hide the row from the first frame. Every field
	 * stays registered and rendered, so the form is complete either way.
	 *
	 * @param string $page       Settings page slug.
	 * @param string $section_id Settings section id.
	 */
	private function tag_pre_collapsed_fields( string $page, string $section_id ): void {
		global $wp_settings_fields;

		if ( empty( $wp_settings_fields[ $page ][ $section_id ] ) ) {
			return;
		}

		foreach ( $wp_settings_fields[ $page ][ $section_id ] as $field_id => $field ) {
			$class = isset( $field['args']['class'] ) && is_string( $field['args']['class'] ) ? $field['args']['class'] : '';
			if ( '' === $class ) {
				continue;
			}

			$tokens = preg_split( '/\s+/', trim( $class ) );
			if ( false === $tokens || in_array( 'dpma-pre-collapsed', $tokens, true ) || ! $this->conditional_starts_collapsed( $tokens ) ) {
				continue;
			}

			$args          = $field['args'];
			$args['class'] = $class . ' dpma-pre-collapsed';

			// Re-adding the same id replaces the field in place, keeping its position
			// (the same move lock_admin_only_fields() makes).
			add_settings_field(
				(string) $field_id,
				(string) ( $field['title'] ?? '' ),
				$field['callback'],
				$page,
				$section_id,
				$args
			);
		}
	}

	/**
	 * Render specific settings sections
	 *
	 * @param array  $section_ids Section identifiers to render.
	 * @param string $page        Settings page slug. Defaults to 'dpma-settings'.
	 */
	private function render_settings_sections( array $section_ids, string $page = 'dpma-settings' ): void {
		global $wp_settings_sections, $wp_settings_fields;

		$sections = $wp_settings_sections[ $page ] ?? array();

		// Sections rendered as collapsed <details> accordions — minimal or rarely
		// edited, so collapsing reduces visual noise on first view. The quiz defaults
		// and the reminder schedules (F-12) are set once and left alone. <details>
		// works without JavaScript. Extensions opt in via the filter.
		/**
		 * Filter the list of settings section ids rendered as collapsed accordions.
		 *
		 * @param string[] $collapsible Section ids to render inside a <details>.
		 */
		$collapsible = apply_filters(
			'dpma_settings_collapsible_sections',
			array( 'dpma_email_templates_section', 'dpma_meta_display_section', 'dpma_comprehension_section', 'dpma_reminders_section' )
		);

		foreach ( $section_ids as $section_id ) {
			if ( ! isset( $sections[ $section_id ] ) ) {
				continue;
			}

			$section        = $sections[ $section_id ];
			$is_collapsible = in_array( $section_id, $collapsible, true );

			// UX review 2026-05-19 Tier-4 Bundle F — 2E-D8: emit a class
			// alongside the id so CSS can target sections via class selectors
			// (specificity 0,1,0) rather than [id="…"] attribute selectors.
			//
			// The BEM modifier is kebab-cased at this boundary (2026-07-17):
			// $section_id is a Settings API section slug and is snake_case by
			// WP convention (it mirrors the option keys), but a CSS class is
			// kebab/BEM space. Interpolating the raw identifier leaked
			// snake_case into every `.dpma-section--*` selector. Sanitise here,
			// at the PHP→CSS boundary, rather than bending either convention.
			// The `id` attribute keeps the raw slug — it is an anchor target,
			// not a CSS hook.
			$section_classes = array(
				'dpma-settings-section',
				'dpma-section--' . str_replace( '_', '-', $section_id ),
			);

			/**
			 * Filters the CSS classes on a settings section wrapper.
			 *
			 * @param string[] $section_classes Wrapper classes.
			 * @param string   $section_id      Settings section ID.
			 * @param string   $page            Settings page slug.
			 */
			$section_classes = apply_filters( 'dpma_settings_section_classes', $section_classes, $section_id, $page );
			$class_tokens = array();
			foreach ( (array) $section_classes as $class_string ) {
				foreach ( preg_split( '/\s+/', trim( (string) $class_string ) ) as $class_token ) {
					$class_token = sanitize_html_class( $class_token );
					if ( '' !== $class_token ) {
						$class_tokens[] = $class_token;
					}
				}
			}
			$section_classes = array_unique( $class_tokens );

			printf(
				'<div class="%s" id="dpma-section-%s">',
				esc_attr( implode( ' ', $section_classes ) ),
				esc_attr( $section_id )
			);

			if ( $is_collapsible ) {
				echo '<details class="dpma-settings-section__collapsible">';
				if ( ! empty( $section['title'] ) ) {
					printf( '<summary class="dpma-settings-section__title">%s</summary>', esc_html( $section['title'] ) );
				}
			} elseif ( ! empty( $section['title'] ) ) {
				printf( '<h2 class="dpma-settings-section__title">%s</h2>', esc_html( $section['title'] ) );
			}

			if ( isset( $section['callback'] ) && is_callable( $section['callback'] ) ) {
				$section['callback']( $section );
			}

			// Only render the fields wrapper when there are registered fields —
			// self-contained callbacks (like email templates) output their own table.
			if ( ! empty( $wp_settings_fields[ $page ][ $section_id ] ) ) {
				$this->lock_admin_only_fields( $page, $section_id );
				$this->tag_pre_collapsed_fields( $page, $section_id );
				echo '<div class="dpma-settings-section__content">';
				echo '<table class="form-table" role="presentation"><tbody>';
				do_settings_fields( $page, $section_id );
				echo '</tbody></table>';
				echo '</div>';
			}

			if ( $is_collapsible ) {
				echo '</details>';
			}

			echo '</div>';
		}
	}

	// Note: render_document_types_panel() itself now lives in
	// Settings_Document_Types_Trait (trait-settings-document-types.php),
	// extracted under S2-4. It is bound to the Content Management tab via
	// data-dpma-companion-of="content" — see that trait for the current
	// companion-panel binding.

	/**
	 * Screens that render the shared settings-tabs shell.
	 *
	 * The union of every site that used to call print_settings_tabs_styles() or
	 * print_settings_tabs_script() from a render body. An extension's own
	 * screens are NOT here — Free does not know them, so the extension calls
	 * these methods from its own admin_enqueue_scripts callbacks.
	 *
	 * @var string[]
	 */
	private const TABS_SHELL_SCREENS = array(
		'dpma-settings',
		'dpma-page-gating',
		'dpma-tools',
		'dpma-acknowledgements',
		'dpma-exports',
	);

	/**
	 * Shell screens that render settings sections and so need the full
	 * settings-form stylesheet on top of the tab shell.
	 *
	 * The Page Gating screen renders the gating settings section, its rules
	 * table and the add/edit modal, all styled in admin-settings.css. Every
	 * other shell screen (Tools, Acknowledgements) uses only the
	 * tab shell in admin-tabs.css.
	 *
	 * @var string[]
	 */
	private const SETTINGS_FORM_SCREENS = array(
		'dpma-settings',
		'dpma-page-gating',
	);

	/**
	 * Shell screens that render settings fields and so need the field-interaction module.
	 *
	 * The JS counterpart of SETTINGS_FORM_SCREENS (XD-php-036), narrower than it. Every
	 * selector the module binds (conditional fields, repeaters, the template grid, the
	 * dirty guard) comes from the settings field callbacks, which only the Settings screen
	 * renders. Tools renders no field callback (its import form carries a custom guard the
	 * module skips) and Page Gating renders one field that page-gating.js owns, so neither
	 * has anything for the module to bind.
	 *
	 * @var string[]
	 */
	private const SETTINGS_FIELDS_SCREENS = array(
		'dpma-settings',
	);

	/**
	 * Shell screens whose tab container carries a `data-storage-key`: the screens
	 * where the server picks the open tab and the pre-paint marker hides the rest.
	 * Acknowledgements has no such container (its tabs are plain links) and Page
	 * Gating has no tabs, so neither pays for the marker or the tab modules.
	 *
	 * @var string[]
	 */
	private const STORED_TAB_SCREENS = array(
		'dpma-settings',
		'dpma-tools',
	);

	/**
	 * Enqueue the settings-tabs shell on the screens that use it.
	 *
	 * @param string $hook Current admin page hook suffix.
	 * @return void
	 */
	public function enqueue_settings_shell_assets( string $hook ): void {
		foreach ( self::TABS_SHELL_SCREENS as $slug ) {
			if ( Plugin::is_admin_page( $hook, $slug ) ) {
				$this->print_settings_tabs_styles();
				if ( in_array( $slug, self::SETTINGS_FORM_SCREENS, true ) ) {
					$this->enqueue_settings_form_styles();
				}
				// The modules bind to a `data-storage-key` tab container. Acknowledgements
				// (plain-link tabs) and Page Gating (no tabs) have none, so they take the
				// stylesheet alone.
				if ( in_array( $slug, self::STORED_TAB_SCREENS, true ) ) {
					$this->print_settings_tabs_marker();
					if ( in_array( $slug, self::SETTINGS_FIELDS_SCREENS, true ) ) {
						// Pre-paint marker for the conditional rows and sections
						// settings-fields.js collapses (assets/js/admin/disclosure-marker.js);
						// the module marks it ready once it has taken over.
						Plugin::enqueue_head_marker( 'dpma-admin-disclosure-js-marker' );
						$this->print_settings_tabs_script();
					} else {
						$this->print_settings_tabs_module();
					}
				}
				return;
			}
		}
	}

	/**
	 * Enqueue the shared tab shell stylesheet.
	 *
	 * The tabs nav, panels (including the rule that hides inactive panels),
	 * page wrap, vertical rail and section description: everything a tabbed
	 * screen needs and nothing of the Settings page's form styling. An
	 * extension's own tabbed screens call this from their admin_enqueue_scripts
	 * callbacks, so it carries its own source URL rather than relying on a
	 * prior registration.
	 */
	public function print_settings_tabs_styles(): void {
		wp_enqueue_style(
			'dpma-admin-tabs',
			Plugin::asset_url( 'assets/css/admin-tabs.css' ),
			array( 'dpma-admin-core' ),
			DPMA_VERSION
		);
	}

	/**
	 * Enqueue the settings-form stylesheet (sections, fields, gating modal,
	 * template picker) for the screens in SETTINGS_FORM_SCREENS.
	 *
	 * 2026-05-07 perf refactor (M-1) moved the former inline style block here
	 * as a static asset. It depends on the tab shell so the shell rules and
	 * the shared tokens it declares always precede it.
	 */
	private function enqueue_settings_form_styles(): void {
		wp_enqueue_style(
			'dpma-admin-settings',
			Plugin::asset_url( 'assets/css/admin-settings.css' ),
			array( 'dpma-admin-core', 'dpma-admin-tabs' ),
			DPMA_VERSION
		);
	}

	/**
	 * Enqueue only the settings tab shell module.
	 *
	 * For screens whose tab container carries a `data-storage-key` but that have no
	 * settings fields (Tools, Analytics, and an extension's own tabbed screens): they
	 * get the tab switching without paying for the settings-fields module. A screen
	 * with no such container (Acknowledgements, Page Gating) does not call it: the
	 * module would find nothing to bind.
	 */
	public function print_settings_tabs_module(): void {
		Plugin::enqueue_module( 'dpma-settings-tabs' );
	}

	/**
	 * Enqueue the pre-paint marker for a screen whose tab container carries a
	 * `data-storage-key` and whose server renders the open tab active.
	 *
	 * The marker (assets/js/admin/tabs-marker.js, inlined in <head>) lets
	 * admin-tabs.css hide the inactive panels from the first frame instead of
	 * after the module runs; it withdraws itself unless the module marks the
	 * page ready, so a failed module leaves every panel visible. It must run
	 * from admin_enqueue_scripts to land in <head>: this class does so for its
	 * own screens, and an extension's tabbed screen calls it from its own
	 * admin_enqueue_scripts callback next to print_settings_tabs_module().
	 */
	public function print_settings_tabs_marker(): void {
		Plugin::enqueue_head_marker( 'dpma-admin-tabs-js-marker' );
	}

	/**
	 * Enqueue the settings tab shell and settings field modules.
	 *
	 * Both are registered with their dependency graphs in
	 * Plugin::register_script_modules(), so they are enqueued by id only.
	 */
	public function print_settings_tabs_script(): void {
		$this->print_settings_tabs_module();
		// Settings field interactions (schedule + owner-role repeaters, PDF
		// sample button, role-select mutex, conditional fields, dirty guard).
		Plugin::enqueue_module( 'dpma-settings-fields' );
	}
}
