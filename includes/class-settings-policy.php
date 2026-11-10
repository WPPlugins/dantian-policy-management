<?php
/**
 * Which settings only an administrator may change, enforced for every writer.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings policy: the administrator-only settings and their write gate.
 *
 * The shared settings group saves
 * with the delegable `dpma_manage_settings`, but who approves, what is exposed to
 * visitors, what personal data is collected (D0070), what is kept and for how
 * long, what uninstall destroys and which post types and taxonomies the plugin
 * owns stay with administrators (`manage_options`).
 *
 * The list is declared here, at boot, and not in the admin-only
 * {@see \Dpma\Admin\Settings}, because the settings have more writers than
 * options.php: the setup wizard (AJAX and no-JS), the settings import and any
 * future handler. Each register_setting() call of an option listed here carries
 * the same class in its `dpma_admin_only` argument; a unit guard holds the two
 * equal. {@see self::register()} attaches the write gate on every request, so
 * a signed-in user without `manage_options` cannot change one of these options
 * through any writer. A writer that can say so (options.php, the wizard) asks
 * {@see self::current_user_can_change_option()} first and reports the refusal.
 */
final class Settings_Policy {

	/** Capacity: a site-wide memory and time decision. */
	public const CLASS_CAPACITY = 'capacity';

	/** Approval authority: who owns and approves documents, and whether approval applies. */
	public const CLASS_APPROVAL = 'approval';

	/** Exposure: what visitors and anonymous REST clients can reach. */
	public const CLASS_EXPOSURE = 'exposure';

	/** History and staff details: what the site and its PDFs say about past versions and the people behind them. */
	public const CLASS_HISTORY = 'history';

	/** Collection: what personal data is collected (D0070, F-S13-02). Retention decides how long it is kept. */
	public const CLASS_COLLECTION = 'collection';

	/** Retention: how long records are kept before they are purged. */
	public const CLASS_RETENTION = 'retention';

	/** Destructive: what uninstall deletes. */
	public const CLASS_DESTRUCTIVE = 'destructive';

	/**
	 * Identity: which post types and taxonomies the plugin owns (F-S13-01).
	 *
	 * Re-keying one moves the plugin's whole content surface, and the visibility
	 * gate with it, onto another type. Not withheld from an administrator's import:
	 * a restore brings the keys back.
	 */
	public const CLASS_IDENTITY = 'identity';

	/**
	 * Free's administrator-only options, by class.
	 *
	 * @var array<string, string>
	 */
	public const ADMIN_ONLY_OPTIONS = array(
		// F-S13-01: the keys the plugin registers its post types and taxonomies under.
		'dpma_document_cpt'                    => self::CLASS_IDENTITY,
		'dpma_faq_cpt'                         => self::CLASS_IDENTITY,
		'dpma_document_type_tax'               => self::CLASS_IDENTITY,
		'dpma_document_category_tax'           => self::CLASS_IDENTITY,
		'dpma_document_tag_tax'                => self::CLASS_IDENTITY,
		// Bounds the memory the bulk audience expansions use.
		'dpma_audience_max_users'              => self::CLASS_CAPACITY,
		'dpma_approver_roles'                  => self::CLASS_APPROVAL,
		'dpma_approver_eligible_roles'         => self::CLASS_APPROVAL,
		'dpma_document_owner_roles'            => self::CLASS_APPROVAL,
		'dpma_owner_assignment_roles'          => self::CLASS_APPROVAL,
		'dpma_document_owner_assignments'      => self::CLASS_APPROVAL,
		'dpma_owner_attestation_signoff_roles' => self::CLASS_APPROVAL,
		'dpma_enable_version_approval'         => self::CLASS_APPROVAL,
		'dpma_approval_auto_approve_owner'     => self::CLASS_APPROVAL,
		// F-S7-01: approval is an AND of this switch and dpma_enable_version_approval,
		// so turning versioning off turns the approval gate off.
		'dpma_enable_versioning'               => self::CLASS_APPROVAL,
		// F-S7-02 / F-S12-04: how long an emailed approval link works, and who may
		// acknowledge on someone else's behalf.
		'dpma_approval_token_expiry_days'      => self::CLASS_APPROVAL,
		'dpma_proxy_ack_enabled'               => self::CLASS_APPROVAL,
		'dpma_hide_documents_from_guests'      => self::CLASS_EXPOSURE,
		'dpma_rest_allow_anonymous'            => self::CLASS_EXPOSURE,
		'dpma_default_confidentiality_level'   => self::CLASS_EXPOSURE,
		// Deleting a gating rule exposes the gated page to guests.
		'dpma_page_gating_rules'               => self::CLASS_EXPOSURE,
		// F-S12-01: switching gating off exposes every gated page, as deleting the rules does.
		'dpma_enable_page_gating'              => self::CLASS_EXPOSURE,
		// F-S7-02 / F-S12-03: who a new document is visible to, and whether other
		// visitors' logged search text is offered as suggestions.
		'dpma_default_target_audience'         => self::CLASS_EXPOSURE,
		'dpma_search_suggest_from_log'         => self::CLASS_EXPOSURE,
		// They decide whether version history and staff details are shown.
		'dpma_frontend_document_meta_fields'   => self::CLASS_HISTORY,
		'dpma_pdf_version_history_mode'        => self::CLASS_HISTORY,
		// F-S7-02: who sees the staff details recorded with each version.
		'dpma_changelog_desc_visibility'       => self::CLASS_HISTORY,
		// D0070 / F-S13-02: whether IP addresses, user IDs, read time and the
		// search, view and download logs are recorded at all.
		'dpma_enable_search_logging'           => self::CLASS_COLLECTION,
		'dpma_search_log_user_id'              => self::CLASS_COLLECTION,
		'dpma_enable_view_logging'             => self::CLASS_COLLECTION,
		'dpma_view_log_user_id'                => self::CLASS_COLLECTION,
		'dpma_enable_pdf_download_tracking'    => self::CLASS_COLLECTION,
		'dpma_record_ack_ip'                   => self::CLASS_COLLECTION,
		'dpma_readtime_telemetry_enabled'      => self::CLASS_COLLECTION,
		'dpma_faq_feedback_store_ip'           => self::CLASS_COLLECTION,
		// F-S12-02: a shorter window, or a lower snapshot limit, purges records on the next run.
		'dpma_version_snapshot_limit'          => self::CLASS_RETENTION,
		'dpma_ack_retention_days'              => self::CLASS_RETENTION,
		'dpma_event_log_retention_days'        => self::CLASS_RETENTION,
		'dpma_search_log_retention_days'       => self::CLASS_RETENTION,
		'dpma_view_log_retention_days'         => self::CLASS_RETENTION,
		'dpma_edit_suggestions_retention_days' => self::CLASS_RETENTION,
		'dpma_faq_feedback_retention_days'     => self::CLASS_RETENTION,
		'dpma_pdf_downloads_retention_days'    => self::CLASS_RETENTION,
		'dpma_uninstall_remove_data'           => self::CLASS_DESTRUCTIVE,
		'dpma_uninstall_remove_config'         => self::CLASS_DESTRUCTIVE,
	);

	/**
	 * Classes a settings import never writes, whoever runs it (F-S9-01, D-1).
	 *
	 * A file passed around or restored from an old backup must not open content
	 * to visitors or arm deletion of the site's data. The other classes, the
	 * identity keys included, are configuration an administrator's restore
	 * brings back; an import by a user without `manage_options` withholds them too
	 * ({@see \Dpma\Admin\Settings::is_withheld_from_import()}).
	 *
	 * @var string[]
	 */
	public const IMPORT_WITHHELD_CLASSES = array( self::CLASS_EXPOSURE, self::CLASS_DESTRUCTIVE );

	/**
	 * Options the plugin is writing for itself right now, with the nesting depth.
	 *
	 * @var array<string, int>
	 */
	private static array $system_writes = array();

	/**
	 * Attach the write gate. Called once at boot, on every request.
	 *
	 * The generic `pre_update_option` filter (core since 3.9) runs after every
	 * per-option filter, and the last priority means no other callback can put a
	 * refused value back.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'pre_update_option', array( self::class, 'keep_stored_value_for_non_administrator' ), PHP_INT_MAX, 3 );
	}

	/**
	 * `pre_update_option` callback: a signed-in user without `manage_options`
	 * cannot change an administrator-only option, whichever code writes it.
	 *
	 * A request with no signed-in user (cron, WP-CLI, the upgrade routine, the
	 * privacy eraser's background work) passes: no anonymous writer of these
	 * options exists. Before `init` the user is not known yet, and asking for it
	 * would fix the current user before REST and application-password
	 * authentication have run, so a write that early passes too; no request
	 * handler writes settings that early.
	 *
	 * A write the plugin makes for itself, through {@see self::write_as_system()},
	 * passes for the option it names.
	 *
	 * @param mixed  $value     New value about to be written.
	 * @param string $option    Option name.
	 * @param mixed  $old_value Stored value.
	 * @return mixed The value to write; `$old_value` makes update_option() a no-op.
	 */
	public static function keep_stored_value_for_non_administrator( $value, $option, $old_value ) {
		if ( ! is_string( $option ) || isset( self::$system_writes[ $option ] ) ) {
			return $value;
		}
		if ( ! did_action( 'init' ) || ! is_user_logged_in() || current_user_can( 'manage_options' ) ) {
			return $value;
		}

		return self::is_admin_only( $option ) ? $old_value : $value;
	}

	/**
	 * Run a write of an administrator-only option that is the plugin's own
	 * bookkeeping, not the current user's settings decision (OOS-PHP-16).
	 *
	 * Some actions a user without `manage_options` may take change such an
	 * option as a consequence: deleting an account (`delete_users`) removes it
	 * from the owner map. The write gate would keep the stored value and leave
	 * the map naming a deleted account. While `$write` runs, the gate lets
	 * `$option`, and only `$option`, through; every other option and every
	 * later write of `$option` stay gated. Nesting and a throwing callback are
	 * safe.
	 *
	 * Call it only for a write whose value the plugin derives, never for a
	 * value taken from the request.
	 *
	 * @param string   $option Option name the callback writes.
	 * @param callable $write  The write.
	 * @return mixed What `$write` returns.
	 */
	public static function write_as_system( string $option, callable $write ) {
		self::$system_writes[ $option ] = ( self::$system_writes[ $option ] ?? 0 ) + 1;
		try {
			return $write();
		} finally {
			--self::$system_writes[ $option ];
			if ( self::$system_writes[ $option ] <= 0 ) {
				unset( self::$system_writes[ $option ] );
			}
		}
	}

	/**
	 * Options in the shared settings group that only an administrator may change.
	 *
	 * @return string[] Option names.
	 */
	public static function admin_only_options(): array {
		return array_keys( self::ADMIN_ONLY_OPTIONS );
	}

	/**
	 * Whether an option is administrator-only.
	 *
	 * @param string $option Option name.
	 * @return bool
	 */
	public static function is_admin_only( string $option ): bool {
		return isset( self::ADMIN_ONLY_OPTIONS[ $option ] );
	}

	/**
	 * The class Free declares an administrator-only option in.
	 *
	 * @param string $option Option name.
	 * @return string One of the CLASS_* constants, or '' for an option Free does not declare.
	 */
	public static function class_of( string $option ): string {
		return self::ADMIN_ONLY_OPTIONS[ $option ] ?? '';
	}

	/**
	 * Whether the current user may change a settings option.
	 *
	 * @param string $option Option name.
	 * @return bool False for an administrator-only option and a user without `manage_options`.
	 */
	public static function current_user_can_change_option( string $option ): bool {
		return ! self::is_admin_only( $option ) || current_user_can( 'manage_options' );
	}
}
