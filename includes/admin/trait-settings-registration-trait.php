<?php
/**
 * Settings — option registration and field wiring sub-methods (S2-4).
 *
 * Reduces register_settings() and add_settings_fields() to thin orchestrators.
 *
 * @package Dpma\Admin
 */

namespace Dpma\Admin;

use Dpma\Approver_Rule;
use Dpma\Content_Keys;
use Dpma\Settings_Policy;

defined( 'ABSPATH' ) || exit;

// The `dpma_admin_only` declarations below name Settings_Policy's classes, and the
// approver option is Approver_Rule's; the autoloader resolves both at runtime, named
// here so the trait loads on its own.
require_once dirname( __DIR__ ) . '/class-approver-rule.php';
require_once dirname( __DIR__ ) . '/class-settings-policy.php';

trait Settings_Registration_Trait {

	/**
	 * Sanitizer for a whole-number setting held to the bounds its field shows.
	 *
	 * The field's `min`/`max` are HTML-only; a crafted options.php POST or a
	 * settings import run in wp-admin bypasses them (register_settings() runs on
	 * admin_init, so the sanitizers do not guard writes made elsewhere). A value
	 * that is not a non-negative number takes the default (a blank field is not
	 * "zero days"), and any other number is held to the range.
	 *
	 * @param int $min     Smallest valid value.
	 * @param int $max     Largest valid value.
	 * @param int $fallback Value for input that is not a usable number.
	 * @return \Closure(mixed): int
	 */
	private static function bounded_int( int $min, int $max, int $fallback ): \Closure {
		return static function ( $value ) use ( $min, $max, $fallback ): int {
			if ( ! is_numeric( $value ) || (float) $value < 0 ) {
				return $fallback;
			}

			return max( $min, min( $max, absint( $value ) ) );
		};
	}

	/**
	 * Sanitizer for a post type or taxonomy key option.
	 *
	 * OOS-UXR-B01: a bare 'sanitize_key' callback lets an admin store an empty
	 * string, which then EXISTS as '' and defeats register_setting()'s 'default'
	 * (only applied when the option is absent). Content_Keys::sanitize() knows the
	 * option's own default and the limit core puts on its kind of key (20 for a
	 * post type, 32 for a taxonomy), so the fallback and the registered 'default'
	 * cannot drift apart (S76-02).
	 *
	 * @param string $option Identity option name.
	 * @return \Closure(mixed): string
	 */
	private static function identity_key_sanitizer( string $option ): \Closure {
		return static function ( $value ) use ( $option ): string {
			return Content_Keys::sanitize( $option, $value );
		};
	}

	/**
	 * CPT + taxonomy option registration.
	 *
	 * F-S13-01: the keys decide which content the plugin, and its visibility
	 * gate, governs, so only an administrator changes them.
	 */
	private function register_cpt_options(): void {
		register_setting(
			$this->option_group,
			'dpma_document_cpt',
			array(
				'type'              => 'string',
				'sanitize_callback' => self::identity_key_sanitizer( 'dpma_document_cpt' ),
				'default'           => Content_Keys::default_for( 'dpma_document_cpt' ),
				'dpma_admin_only'   => Settings_Policy::CLASS_IDENTITY,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_faq_cpt',
			array(
				'type'              => 'string',
				'sanitize_callback' => self::identity_key_sanitizer( 'dpma_faq_cpt' ),
				'default'           => Content_Keys::default_for( 'dpma_faq_cpt' ),
				'dpma_admin_only'   => Settings_Policy::CLASS_IDENTITY,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_document_type_tax',
			array(
				'type'              => 'string',
				'sanitize_callback' => self::identity_key_sanitizer( 'dpma_document_type_tax' ),
				'default'           => Content_Keys::default_for( 'dpma_document_type_tax' ),
				'dpma_admin_only'   => Settings_Policy::CLASS_IDENTITY,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_document_category_tax',
			array(
				'type'              => 'string',
				'sanitize_callback' => self::identity_key_sanitizer( 'dpma_document_category_tax' ),
				'default'           => Content_Keys::default_for( 'dpma_document_category_tax' ),
				'dpma_admin_only'   => Settings_Policy::CLASS_IDENTITY,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_document_tag_tax',
			array(
				'type'              => 'string',
				'sanitize_callback' => self::identity_key_sanitizer( 'dpma_document_tag_tax' ),
				'default'           => Content_Keys::default_for( 'dpma_document_tag_tax' ),
				'dpma_admin_only'   => Settings_Policy::CLASS_IDENTITY,
			)
		);
	}

	/**
	 * Feature toggles, version approval, content staging.
	 */
	private function register_content_options(): void {
		// Feature Toggles
		register_setting(
			$this->option_group,
			'dpma_enable_ack_system',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_enable_versioning',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_APPROVAL,
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_version_snapshot_limit',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_RETENTION,
				'type'              => 'integer',
				// 0 = keep every snapshot. absint() would flip a negative entry positive
				// (-1 -> 1) and prune the history, and its content hashes, down to one
				// snapshot; a blank or non-numeric entry keeps everything instead.
				'sanitize_callback' => self::bounded_int( 0, 1000, \Dpma\Versioning::DEFAULT_SNAPSHOT_LIMIT ),
				'default'           => \Dpma\Versioning::DEFAULT_SNAPSHOT_LIMIT,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_changelog_desc_visibility',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_HISTORY,
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ) {
					$allowed = array( 'all', 'logged_in', 'editors' );
					return in_array( $value, $allowed, true ) ? $value : \Dpma\Document_Template::STAFF_DETAILS_VISIBILITY_DEFAULT;
				},
				'default'           => \Dpma\Document_Template::STAFF_DETAILS_VISIBILITY_DEFAULT,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_approval_auto_approve_owner',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_APPROVAL,
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_approval_notify_email',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_approval_token_expiry_days',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_APPROVAL,
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 1, 365, 30 ),
				'default'           => 30,
			)
		);

		// PV-F-S21-05: a NEW install stores this off (Activator::seed_fresh_install_defaults()).
		// The registered default stays on, like every reader's fallback: an upgrading
		// site with nothing stored keeps logging exactly as before.
		register_setting(
			$this->option_group,
			'dpma_enable_search_logging',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
				'dpma_admin_only'   => Settings_Policy::CLASS_COLLECTION,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_enable_suggestions',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// R3 (2026-07-14): previously this option was written ONLY by the
		// one-shot Setup Wizard (Setup_Wizard::save_step_features() calls
		// update_option() directly) with no register_setting()/
		// add_settings_field() anywhere — a site that declined it in the
		// wizard had no UI path to ever enable it. Registering it here, to
		// the same main option group as every other feature master toggle,
		// gives the Features tab checkbox (add_content_fields() below) a
		// save path; the wizard keeps writing the identical option key so
		// both paths agree.
		register_setting(
			$this->option_group,
			'dpma_enable_page_gating',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_EXPOSURE,
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// F-STAFF-SUGGEST — per-document-type Edit Suggestion role matrix.
		// Consumed by Edit_Suggestions::user_can_suggest(); without this
		// registration the option can never be populated via Settings and
		// non-admin staff can never be granted suggestion access.
		register_setting(
			$this->option_group,
			'dpma_doctype_suggestion_roles',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_doctype_suggestion_roles' ),
				'default'           => array(),
			)
		);

		register_setting(
			$this->option_group,
			'dpma_show_view_counts',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_frontend_document_meta_fields',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_HISTORY,
				'type'              => 'object',
				'sanitize_callback' => array( $this, 'sanitize_frontend_document_meta_fields' ),
				'default'           => array(),
			)
		);

		register_setting(
			$this->option_group,
			'dpma_popular_exclude_ack_required',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// Default confidentiality level for new and imported documents.
		// Restricted is the strictest tier and the privacy-first default: a new
		// document is treated as sensitive (limited audience, classification
		// stamped on its PDF exports) until an operator classifies it lower.
		register_setting(
			$this->option_group,
			'dpma_default_confidentiality_level',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_EXPOSURE,
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ) {
					$allowed = array( 'public', 'internal', 'confidential', 'restricted' );
					return in_array( $value, $allowed, true ) ? $value : 'restricted';
				},
				'default'           => 'restricted',
			)
		);

		// FREE-H3 / D-4 — the roles a new or imported document is visible to.
		// A Restricted or Confidential document with no Target Audience is
		// visible to its editors only (DECISIONS 2026-10-25), and Restricted is
		// the shipped default level, so without this every new document would
		// start hidden from staff. Seeded once, on the document's first insert
		// (Meta_Fields::seed_new_document_defaults()); valid role slugs only.
		register_setting(
			$this->option_group,
			'dpma_default_target_audience',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_EXPOSURE,
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_role_slugs' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Acknowledgements, annual compliance, readtime, report.
	 */
	private function register_compliance_options(): void {
		// Acknowledgement Settings
		register_setting(
			$this->option_group,
			'dpma_ack_default_period',
			array(
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 1, 3650, 365 ),
				'default'           => 365,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_reack_trigger_level',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_reack_trigger_level' ),
				'default'           => 'major',
			)
		);

		// F4-03 — this option ships with a complete four-tier editor
		// (render_risk_cadence_matrix_field) AND a correctly-bounded sanitizer
		// (sanitize_risk_cadence_matrix), and is READ at runtime by
		// Document_Status::get_cadence_matrix(), which merges it over the
		// defaults. It was never registered and never had a field added, in
		// either variant — so a shipped, consumed governance control was
		// unreachable, and any value reaching it via a filter or a direct
		// update_option() bypassed the sanitizer entirely.
		//
		// Registering it is the fix rather than deleting: the consumer is live,
		// so the feature is real and only the wiring was missing.
		register_setting(
			$this->option_group,
			'dpma_risk_cadence_matrix',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_risk_cadence_matrix' ),
				'default'           => array(),
				'show_in_rest'      => false,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_ack_reminder_days',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_reminder_days' ),
				'default'           => array( 30, 7, 1 ),
			)
		);

		register_setting(
			$this->option_group,
			'dpma_ack_reminder_body',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
				/* translators: Default body of the individual reminder email. Keep {user_name}, {document_title}, {document_url} and {days_remaining} exactly as written; they are replaced when the email is sent. */
				'default'           => __(
					"Hi {user_name},\n\nThis is a reminder that you need to acknowledge the following document:\n\n{document_title}\n\nPlease review and acknowledge it here:\n{document_url}\n\nThank you.",
					'dantian-policy-management'
				),
			)
		);

		// §4.2 — comprehension gate global defaults.
		// Per-document overrides are set in the document metabox; these values
		// serve as the site-wide fallback when no per-doc value is configured.
		register_setting(
			$this->option_group,
			'dpma_comprehension_show_count',
			array(
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 1, 20, \Dpma\Comprehension::DEFAULT_SHOW_COUNT ),
				'default'           => \Dpma\Comprehension::DEFAULT_SHOW_COUNT,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_comprehension_passing_pct',
			array(
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 1, 100, \Dpma\Comprehension::DEFAULT_PASSING_PCT ),
				'default'           => \Dpma\Comprehension::DEFAULT_PASSING_PCT,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_comprehension_retry_limit',
			array(
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 1, 10, \Dpma\Comprehension::DEFAULT_RETRY_LIMIT ),
				'default'           => \Dpma\Comprehension::DEFAULT_RETRY_LIMIT,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_comprehension_cooldown_hours',
			array(
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 1, 168, \Dpma\Comprehension::DEFAULT_COOLDOWN_HOURS ),
				'default'           => \Dpma\Comprehension::DEFAULT_COOLDOWN_HOURS,
			)
		);

		// §4.1 — proxy-ack opt-in. Off by default; admins explicitly enable
		// "Acknowledge on Behalf" to keep the audit trail intentional.
		register_setting(
			$this->option_group,
			'dpma_proxy_ack_enabled',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_APPROVAL,
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// FREE-M7 — opt-in: send a user who owes acknowledgements to My
		// Acknowledgements at login. Off by default so login behaviour is
		// unchanged until a site switches it on; the Setup Wizard's Pages step
		// offers it, ticked, to a site that is being set up.
		register_setting(
			$this->option_group,
			'dpma_login_redirect_outstanding',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// F-H2 — record-time IP capture for acknowledgements. Off by default
		// (PV-F-S18-01; the Activator also seeds it false). Admins can flip it in
		// Settings → Access & Privacy → Acknowledgement Records.
		register_setting(
			$this->option_group,
			'dpma_record_ack_ip',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
				'dpma_admin_only'   => Settings_Policy::CLASS_COLLECTION,
			)
		);

		// G7 — read-time capture. Off by default; when enabled, the time a
		// reader spent on the document and how far through its content they
		// got are recorded on the acknowledgement record.
		register_setting(
			$this->option_group,
			'dpma_readtime_telemetry_enabled',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
				'dpma_admin_only'   => Settings_Policy::CLASS_COLLECTION,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_readtime_show_user_record',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);

		// Annual Compliance Settings
		register_setting(
			$this->option_group,
			'dpma_annual_compliance_date',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_mm_dd_date' ),
				'default'           => '',
			)
		);

		register_setting(
			$this->option_group,
			'dpma_compliance_reminder_days',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_reminder_days' ),
				'default'           => array( 30, 14, 7 ),
			)
		);

		register_setting(
			$this->option_group,
			'dpma_ack_schedules',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_ack_schedules' ),
				'default'           => array(),
			)
		);

		// G13 Document Review feature toggle. Cycle length comes from the
		// existing per-document `dpma_review_cycle` meta and reminder
		// emails are handled by the existing review-cycle reminder cron;
		// this feature only adds the action layer (button + history).
		register_setting(
			$this->option_group,
			'dpma_owner_attestation_enabled',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_owner_attestation_require_separate_ack',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// R101-28 — the site default acknowledgement audience was writable only
		// from the Setup Wizard. Same sanitisation as the wizard (valid WP role
		// slugs only). The wizard reads it with an explicit null default to tell
		// "never saved" apart, which an explicit get_option() default preserves.
		register_setting(
			$this->option_group,
			'dpma_default_ack_target_roles',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_role_slugs' ),
				'default'           => array(),
			)
		);

		// The audience size limit is an option with a filter applied on top. It
		// bounds the memory the bulk audience expansions use;
		// Audience::max_audience_users() reads it.
		// The name is a literal (= Audience::OPTION_MAX_USERS) so the export and
		// autoload guards, which read register_setting() calls, see it.
		register_setting(
			$this->option_group,
			'dpma_audience_max_users',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_CAPACITY,
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( \Dpma\Audience::MIN_MAX_AUDIENCE_USERS, \Dpma\Audience::MAX_MAX_AUDIENCE_USERS, \Dpma\Audience::DEFAULT_MAX_AUDIENCE_USERS ),
				'default'           => \Dpma\Audience::DEFAULT_MAX_AUDIENCE_USERS,
			)
		);
	}

	/**
	 * Search, frameworks, interlinking, analytics, retention.
	 */
	private function register_analytics_options(): void {
		// Search Settings
		register_setting(
			$this->option_group,
			'dpma_search_excerpt_length',
			array(
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 5, 100, 30 ),
				'default'           => 30,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_search_title_only',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_search_fuzzy_match',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_search_did_you_mean',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);

		// PRIVF-05 — separate control for the SOURCE of those suggestions.
		// Deliberately distinct from dpma_search_did_you_mean: an operator who
		// does not want one user's typed query shown to another should not
		// have to switch the whole feature off. Defaults OFF (S100-03): the
		// search route can be anonymous and the log is other visitors' free
		// text, so redistributing it is an opt-in. A saved value is kept.
		register_setting(
			$this->option_group,
			'dpma_search_suggest_from_log',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_EXPOSURE,
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// OBS-1 — exclude documents (and FAQs) entirely from logged-out
		// visitors' discovery surfaces (search, feeds, listings) — not a
		// title-only redaction; the option name says so. Default false so
		// existing sites keep today's behaviour exactly. Enforced in
		// Visibility::add_visibility_where() (the same WHERE builder SEC-1
		// hardened), which every listing goes through — see
		// Visibility::guests_see_no_documents().
		register_setting(
			$this->option_group,
			'dpma_hide_documents_from_guests',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_EXPOSURE,
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// Regulatory Frameworks
		register_setting(
			$this->option_group,
			'dpma_enable_regulatory_frameworks',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// Analytics Role Exclusions.
		// 2E-016: the field originally rendered on the standalone dpma-analytics
		// report screen (its own options.php form), so R1 gave it its own group
		// ('dpma_analytics_group') — form/group congruence: a main-form save
		// would otherwise null it (its input is absent there) and an
		// analytics-form save would null the whole main group. The field has
		// now moved to render under Settings → Search (dpma_search_section on
		// the 'dpma-settings' page, see add_settings_field() below) — a real
		// settings form, not a report page, is where admins look for
		// configuration. Its registration group moves WITH it, back to the main
		// $this->option_group that the Settings page's single form posts to
		// (settings_fields( $this->option_group ) in class-settings.php
		// render_page()), preserving the same form/group congruence the R1 fix
		// established. Option key and sanitize callback are unchanged — no data
		// migration needed.
		register_setting(
			$this->option_group,
			'dpma_analytics_excluded_roles',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_role_slugs' ),
				'default'           => array(),
			)
		);

		// Data Retention
		register_setting(
			$this->option_group,
			'dpma_search_log_retention_days',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_RETENTION,
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 0, 3650, \Dpma\Cron::RETENTION_DEFAULTS['dpma_search_log_retention_days'] ),
				'default'           => \Dpma\Cron::RETENTION_DEFAULTS['dpma_search_log_retention_days'],
			)
		);

		register_setting(
			$this->option_group,
			'dpma_view_log_retention_days',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_RETENTION,
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 0, 3650, \Dpma\Cron::RETENTION_DEFAULTS['dpma_view_log_retention_days'] ),
				'default'           => \Dpma\Cron::RETENTION_DEFAULTS['dpma_view_log_retention_days'],
			)
		);

		// R101-14 — retention windows for the surfaces Cron::purge_option_window_tables()
		// prunes. These were options-plus-filter only: the weekly cleanup deleted
		// on hard-coded windows an admin could neither see nor change. Defaults
		// come from \Dpma\Cron::RETENTION_DEFAULTS so the saved-option default,
		// the cleanup and the suggested privacy-policy text share one source.
		// 0 = keep indefinitely; acknowledgement records default to 0 (D-1).
		register_setting(
			$this->option_group,
			'dpma_ack_retention_days',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_RETENTION,
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 0, 36500, \Dpma\Cron::RETENTION_DEFAULTS['dpma_ack_retention_days'] ),
				'default'           => \Dpma\Cron::RETENTION_DEFAULTS['dpma_ack_retention_days'],
			)
		);

		register_setting(
			$this->option_group,
			'dpma_edit_suggestions_retention_days',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_RETENTION,
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 0, 3650, \Dpma\Cron::RETENTION_DEFAULTS['dpma_edit_suggestions_retention_days'] ),
				'default'           => \Dpma\Cron::RETENTION_DEFAULTS['dpma_edit_suggestions_retention_days'],
			)
		);

		register_setting(
			$this->option_group,
			'dpma_faq_feedback_retention_days',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_RETENTION,
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 0, 3650, \Dpma\Cron::RETENTION_DEFAULTS['dpma_faq_feedback_retention_days'] ),
				'default'           => \Dpma\Cron::RETENTION_DEFAULTS['dpma_faq_feedback_retention_days'],
			)
		);

		register_setting(
			$this->option_group,
			'dpma_pdf_downloads_retention_days',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_RETENTION,
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 0, 3650, \Dpma\Cron::RETENTION_DEFAULTS['dpma_pdf_downloads_retention_days'] ),
				'default'           => \Dpma\Cron::RETENTION_DEFAULTS['dpma_pdf_downloads_retention_days'],
			)
		);

		// PRIV-18 — the event-log window was a filter with a hard-coded default.
		register_setting(
			$this->option_group,
			'dpma_event_log_retention_days',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_RETENTION,
				'type'              => 'integer',
				'sanitize_callback' => self::bounded_int( 0, 3650, \Dpma\Cron::RETENTION_DEFAULTS['dpma_event_log_retention_days'] ),
				'default'           => \Dpma\Cron::RETENTION_DEFAULTS['dpma_event_log_retention_days'],
			)
		);

		// View Log Privacy
		// PV-F-S18-02 — the master switch for the view log, like search logging.
		// On by default so existing sites keep their view analytics.
		register_setting(
			$this->option_group,
			'dpma_enable_view_logging',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
				'dpma_admin_only'   => Settings_Policy::CLASS_COLLECTION,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_view_log_user_id',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
				'dpma_admin_only'   => Settings_Policy::CLASS_COLLECTION,
			)
		);

		// R101-16 — Search Log Privacy and FAQ Feedback IP. Both are read at the
		// point of write (REST search logging; Faq_Feedback::save_feedback()) and
		// were described to admins as "settings" with no field to set them. Off
		// by default (D-8): search logs attribute to role only, feedback stores
		// no IP address.
		register_setting(
			$this->option_group,
			'dpma_search_log_user_id',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
				'dpma_admin_only'   => Settings_Policy::CLASS_COLLECTION,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_faq_feedback_store_ip',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
				'dpma_admin_only'   => Settings_Policy::CLASS_COLLECTION,
			)
		);

		// PDF Download Tracking — off by default (privacy-conservative).
		register_setting(
			$this->option_group,
			'dpma_enable_pdf_download_tracking',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
				'dpma_admin_only'   => Settings_Policy::CLASS_COLLECTION,
			)
		);
	}

	/**
	 * Email from-name and from-address.
	 */
	private function register_email_options(): void {
		// Email Settings
		register_setting(
			$this->option_group,
			'dpma_email_from_name',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => get_bloginfo( 'name' ),
			)
		);

		// A malformed address must not be stored: the previous working value is kept
		// and the admin is told. A BLANK address is a real choice and is stored as '':
		// plugin mail then carries no From header and wp_mail() applies WordPress's
		// default sender. The site admin's own address is
		// never filled in on the administrator's behalf.
		register_setting(
			$this->option_group,
			'dpma_email_from_address',
			array(
				'type'              => 'string',
				'sanitize_callback' => static function ( $value ): string {
					// A posted array or object is no address: drop it before it is cast.
					if ( ! is_scalar( $value ) ) {
						return '';
					}

					if ( '' === trim( (string) $value ) ) {
						return '';
					}

					$address = sanitize_email( (string) $value );
					if ( '' !== $address && is_email( $address ) ) {
						return $address;
					}

					add_settings_error(
						'dpma_email_from_address',
						'invalid_from_email',
						__( 'The From Email address is not valid, so the previous address was kept.', 'dantian-policy-management' ),
						'error'
					);

					$previous = (string) get_option( 'dpma_email_from_address', '' );

					return is_email( $previous ) ? $previous : '';
				},
				'default'           => '',
			)
		);
	}

	/**
	 * Owner roles, review alerts, approver, hub, access.
	 */
	private function register_user_role_options(): void {
		// Document Owner Roles
		register_setting(
			$this->option_group,
			'dpma_document_owner_roles',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_APPROVAL,
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_owner_roles' ),
				'default'           => array(),
			)
		);

		// R101-24 — the Document Review options Owner_Attestation reads were
		// advertised but had no field. Sign-off roles are OWNER-ROLE slugs (keys of
		// dpma_document_owner_roles), not WordPress roles: whoever is assigned to a
		// selected owner role may sign off any document. Registered right after
		// dpma_document_owner_roles so options.php has saved that list before this
		// sanitiser reads it.
		register_setting(
			$this->option_group,
			'dpma_owner_attestation_signoff_roles',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_APPROVAL,
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_signoff_owner_roles' ),
				'default'           => array(),
			)
		);

		// Owner Assignment Allowed Roles. Registered ahead of the assignments:
		// options.php sanitises and stores in registration order, and
		// sanitize_owner_assignments() judges each user against this list, so it
		// must already hold this save's roles (F-S14-08).
		register_setting(
			$this->option_group,
			'dpma_owner_assignment_roles',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_APPROVAL,
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_role_slugs' ),
				'default'           => array( 'administrator', 'editor' ),
			)
		);

		// Document Owner Assignments
		register_setting(
			$this->option_group,
			'dpma_document_owner_assignments',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_APPROVAL,
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_owner_assignments' ),
				'default'           => array(),
			)
		);

		// Review Alerts
		register_setting(
			$this->option_group,
			'dpma_enable_review_alerts',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => true,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_review_reminder_days',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_reminder_days' ),
				'default'           => array( 30, 7, 1 ),
			)
		);

		// Who can approve (D0078). Ahead of the switch below and of anything else
		// that reads it. It does not feed disposition, so it does not move holds.
		register_setting(
			$this->option_group,
			'dpma_approver_eligible_roles',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_APPROVAL,
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_role_slugs' ),
				'default'           => Approver_Rule::DEFAULT_ELIGIBLE,
			)
		);

		// Roles whose changes skip approval
		register_setting(
			$this->option_group,
			'dpma_approver_roles',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_APPROVAL,
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_role_slugs' ),
				'default'           => array(),
			)
		);

		// Version Approval Workflow — F-APPROVAL "mandatory owner": the
		// workflow may only be switched ON when at least one approver role
		// or document-owner assignment is configured. Without either, there
		// is nobody who can ever approve a held version, which is exactly
		// the fail-open misconfiguration that previously let a version
		// auto-publish AND get backfilled with a fake self-approval. Refuse
		// the enable, force the option back to false, and surface the
		// reason via add_settings_error() (the same pattern used elsewhere
		// in Settings_Sanitize_Trait, e.g. sanitize_page_gating_rules()).
		register_setting(
			$this->option_group,
			'dpma_enable_version_approval',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_APPROVAL,
				'type'              => 'boolean',
				'sanitize_callback' => array( $this, 'sanitize_enable_version_approval' ),
				'default'           => false,
			)
		);

		// Document Hub Root Page
		register_setting(
			$this->option_group,
			'dpma_hub_page',
			array(
				'type'              => 'integer',
				'sanitize_callback' => array( $this, 'sanitize_hub_page' ),
				'default'           => 0,
			)
		);

		// REST API anonymous access control. Governs whether the public
		// document/search/FAQ REST endpoints are accessible without authentication.
		// Default is false (secure) — administrators opt-in for public knowledge
		// base use cases. This register_setting() call ensures the option is
		// sanitized if ever submitted via options.php or the Settings API.
		register_setting(
			$this->option_group,
			'dpma_rest_allow_anonymous',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_EXPOSURE,
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// Access Denied Messages
		register_setting(
			$this->option_group,
			'dpma_access_denied_login_title',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => \Dpma\Visibility::access_message_default( 'dpma_access_denied_login_title' ),
			)
		);

		register_setting(
			$this->option_group,
			'dpma_access_denied_login_message',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
				// FREE-L14 — empty: the shipped message is chosen at render time per
				// post type ("this FAQ" on an FAQ). A registered default would be
				// rendered into the field and persisted by the first save.
				'default'           => '',
			)
		);

		register_setting(
			$this->option_group,
			'dpma_access_denied_restricted_title',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => \Dpma\Visibility::access_message_default( 'dpma_access_denied_restricted_title' ),
			)
		);

		register_setting(
			$this->option_group,
			'dpma_access_denied_restricted_message',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
				// FREE-L14 — empty, as for the login message above.
				'default'           => '',
			)
		);
	}

	/**
	 * PDF, page gating, brand colours, dark mode, uninstall.
	 */
	private function register_system_options(): void {
		// register_setting() has no autoload argument, so the PDF options below —
		// consumed only when a PDF is built — get their `auto-off` default from the
		// wp_default_autoload_value hook in the main plugin file (PF-P19-3), which
		// runs on every request so a first write from WP-CLI or cron is covered too.

		// dpma_rest_allow_anonymous is registered once in
		// register_user_role_options() above (M-F-1) — do not re-register it here.

		// PDF Export Settings
		register_setting(
			$this->option_group,
			'dpma_pdf_header_content',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_html_text' ),
				'default'           => '',
			)
		);

		register_setting(
			$this->option_group,
			'dpma_pdf_footer_content',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_html_text' ),
				'default'           => '',
			)
		);

		// Logo, cover page and cover boilerplate are
		// registered HERE, in Free, because the Free default PDF template
		// already implements all three (Default_Template::get_dompdf_chrome()
		// renders the logo in the running header, and build_dompdf_cover()
		// renders the cover with its boilerplate). An extension differentiates
		// additively, by registering EXTRA templates, not by withholding the
		// site's own logo and brand colours.
		register_setting(
			$this->option_group,
			'dpma_pdf_header_image',
			array(
				'type'              => 'integer',
				// absint() alone would accept any post id, and the consumer
				// passes it straight to get_attached_file() — so any attachment
				// on the site, not just an image, could be embedded in every
				// generated PDF. Validate that the id is an ATTACHMENT and an
				// image before storing. 0 = none configured, which the consumer
				// already falls back on (site custom logo).
				'sanitize_callback' => static function ( $value ): int {
					$id = absint( $value );
					if ( 0 === $id ) {
						return 0;
					}
					if ( 'attachment' !== get_post_type( $id ) ) {
						return 0;
					}
					return wp_attachment_is_image( $id ) ? $id : 0;
				},
				'default'           => 0,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_pdf_boilerplate',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_textarea_field',
				'default'           => '',
			)
		);

		register_setting(
			$this->option_group,
			'dpma_pdf_cover_page',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// Document Export Settings (extended PDF branding)
		register_setting(
			$this->option_group,
			'dpma_pdf_org_legal_name',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			)
		);

		register_setting(
			$this->option_group,
			'dpma_pdf_regulatory_id_label',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			)
		);

		register_setting(
			$this->option_group,
			'dpma_pdf_regulatory_id',
			array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
				'default'           => '',
			)
		);

		register_setting(
			$this->option_group,
			'dpma_pdf_version_history_mode',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_HISTORY,
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_version_history_mode' ),
				'default'           => 'full',
			)
		);

		// Page Gating Settings.
		// R1: the standalone Page Gating screen renders ONLY this field but its form
		// posted the shared main group — so saving it null-wrote ~40 unrelated options
		// (the deterministic F2 data-loss Blocker). Its own group scopes the save to
		// exactly what that form renders.
		register_setting(
			'dpma_page_gating_group',
			'dpma_page_gating_rules',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_EXPOSURE,
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_page_gating_rules' ),
				'default'           => array(),
			)
		);

		// Brand Colour Settings
		register_setting(
			$this->option_group,
			'dpma_brand_colour_primary',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_brand_colour_primary' ),
				'default'           => '#0073aa',
			)
		);

		register_setting(
			$this->option_group,
			'dpma_brand_colour_secondary',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( $this, 'sanitize_brand_colour_secondary' ),
				'default'           => '#005a87',
			)
		);

		// Dark mode is OFF by default. When enabled, frontend body receives
		// a dpma-dark-mode-enabled class; dark styles only activate if the
		// user agent also reports prefers-color-scheme: dark. This double-
		// gate prevents surprising visual changes for sites whose themes
		// are dark-mode-unaware.
		register_setting(
			$this->option_group,
			'dpma_enable_dark_mode',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// Uninstall Behaviour (System tab) — opt-in destructive cleanup
		// honoured by uninstall.php when the user clicks Delete in
		// wp-admin/plugins.php. All flags default to false — an accidental
		// Delete click never destroys any data.
		//
		// The Settings UI exposes two umbrella checkboxes (data / config).
		// O-7 (F-S13-03): the five granular flags the 2026-06-15 regrouping
		// replaced are retired: no longer registered, exported, imported or read
		// by uninstall.php.
		register_setting(
			$this->option_group,
			'dpma_uninstall_remove_data',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_DESTRUCTIVE,
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		register_setting(
			$this->option_group,
			'dpma_uninstall_remove_config',
			array(
				'dpma_admin_only'   => Settings_Policy::CLASS_DESTRUCTIVE,
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// Email Template Subject Customisation.
		$email_template_keys = $this->get_email_template_keys();
		foreach ( $email_template_keys as $key => $info ) {
			register_setting(
				$this->option_group,
				'dpma_email_subject_' . $key,
				array(
					'type'              => 'string',
					'sanitize_callback' => 'sanitize_text_field',
					'default'           => '',
				)
			);
		}

		// F4-18 — the dead early return that used to sit here has moved to
		// Settings::register_settings(), where it gates
		// register_sections_and_fields() instead of gating nothing.
	}

	/**
	 * Settings API sections and field declarations.
	 */
	private function register_sections_and_fields(): void {
		// Settings Sections
		add_settings_section(
			'dpma_branding_section',
			__( 'Brand Colours', 'dantian-policy-management' ),
			array( $this, 'render_branding_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_cpt_section',
			__( 'Post Types & Taxonomies', 'dantian-policy-management' ),
			array( $this, 'render_cpt_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_document_section',
			__( 'Document Settings', 'dantian-policy-management' ),
			array( $this, 'render_document_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_features_section',
			__( 'Features', 'dantian-policy-management' ),
			array( $this, 'render_features_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_meta_display_section',
			__( 'Frontend Document Meta Display', 'dantian-policy-management' ),
			array( $this, 'render_meta_display_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_ack_section',
			__( 'Acknowledgement Settings', 'dantian-policy-management' ),
			array( $this, 'render_ack_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_comprehension_section',
			__( 'Comprehension Gate', 'dantian-policy-management' ),
			array( $this, 'render_comprehension_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_version_approval_section',
			__( 'Version Approval Workflow', 'dantian-policy-management' ),
			array( $this, 'render_version_approval_section' ),
			'dpma-settings'
		);

		// FREE-L7: the periodic "still current" sign-off is its own section on the
		// Approval & Review tab — it does not depend on Enable Version Approval.
		add_settings_section(
			'dpma_review_signoff_section',
			__( 'Document Review Sign-off', 'dantian-policy-management' ),
			array( $this, 'render_review_signoff_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_reminders_section',
			__( 'Reminders & Schedules', 'dantian-policy-management' ),
			array( $this, 'render_reminders_section' ),
			'dpma-settings'
		);

		// F-12 (2026-11-07): the review-alert pair left Reminders & Schedules for the
		// Approval & Review tab, beside the review sign-off it reminds owners about.
		add_settings_section(
			'dpma_review_reminders_section',
			__( 'Review Reminders', 'dantian-policy-management' ),
			array( $this, 'render_review_reminders_section' ),
			'dpma-settings'
		);

		// 2E-016: dpma_analytics_config_section (the standalone dpma-analytics
		// report page's own settings section) has been retired — no section is
		// registered for the 'dpma-analytics' page any more. Its fields moved on
		// to the main settings form, where admins actually look for
		// configuration.
		//
		// F8(a) 2026-08-21: that landing spot was dpma_search_section, which put
		// log retention, role exclusion and view-identity tracking on the Search
		// tab — none of them search settings. They now have their own section on
		// the System Configuration tab (see add_analytics_fields()); FREE-M10
		// (2026-10-25) then moved the section to the Access & Privacy tab. A closure
		// supplies the description for the same reason dpma_pdf_org_section uses
		// one: a null callback would collide with the single-occurrence PHPStan
		// baseline entry for add_settings_section().
		add_settings_section(
			'dpma_analytics_section',
			__( 'Analytics & Data Retention', 'dantian-policy-management' ),
			function () {
				echo '<p class="dpma-section-description">' . esc_html__( 'Control what the analytics reports count, how long search and view logs are kept before automatic cleanup, and how much identifying information those logs record.', 'dantian-policy-management' ) . '</p>';
			},
			'dpma-settings'
		);

		add_settings_section(
			'dpma_email_section',
			__( 'Email Settings', 'dantian-policy-management' ),
			array( $this, 'render_email_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_search_section',
			__( 'Search Settings', 'dantian-policy-management' ),
			array( $this, 'render_search_section' ),
			'dpma-settings'
		);

		// FREE-M10 (2026-10-25): the Access & Privacy tab. "Who can see documents
		// anonymously, and what personal data do we keep?" was answered across four
		// tabs (Search, Features, Acknowledgements & Notifications, System
		// Configuration) plus the denied-message copy on User Management. These
		// three small sections take the settings that sat in a module's section only
		// because that module reads them; dpma_access_section and dpma_analytics_section
		// move whole (their ids are unchanged, so an extension's fields keep their place).
		add_settings_section(
			'dpma_guest_access_section',
			__( 'Guest & API Access', 'dantian-policy-management' ),
			array( $this, 'render_guest_access_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_access_section',
			__( 'Access Control Messages', 'dantian-policy-management' ),
			array( $this, 'render_access_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_history_privacy_section',
			__( 'Version History Visibility', 'dantian-policy-management' ),
			array( $this, 'render_history_privacy_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_ack_privacy_section',
			__( 'Acknowledgement Records', 'dantian-policy-management' ),
			array( $this, 'render_ack_privacy_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_pdf_section',
			__( 'PDF Export Settings', 'dantian-policy-management' ),
			array( $this, 'render_pdf_section' ),
			'dpma-settings'
		);

		// F-ORG-FIELDS (2026-07-13): organisation/regulatory-identifier fields
		// are PDF/governance metadata, not brand presentation — grouped under
		// their own labelled section on the PDF Export tab instead of living
		// inside Brand Colours. A closure (not null) is used for the callback
		// so this doesn't collide with the existing single-occurrence
		// PHPStan baseline entry for add_settings_section()'s null-callback case.
		add_settings_section(
			'dpma_pdf_org_section',
			__( 'Organisation', 'dantian-policy-management' ),
			function () {
				echo '<p class="dpma-section-description">' . esc_html__( 'Organisation identity used across PDF exports — footers, cover pages, and regulatory identifiers.', 'dantian-policy-management' ) . '</p>';
			},
			'dpma-settings'
		);

		add_settings_section(
			'dpma_uninstall_section',
			__( 'Uninstall Behaviour', 'dantian-policy-management' ),
			array( $this, 'render_uninstall_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_user_roles_section',
			__( 'User Role Configuration', 'dantian-policy-management' ),
			array( $this, 'render_user_roles_section' ),
			'dpma-settings'
		);

		// G15 — User Lists section. Replaces the standalone User Lists submenu.
		// Discovery happens here; the actual CRUD
		// still uses the dpma_user_list CPT edit screen via the links the
		// section renders.
		add_settings_section(
			'dpma_user_lists_section',
			__( 'User Lists', 'dantian-policy-management' ),
			array( $this, 'render_user_lists_section' ),
			'dpma-settings'
		);

		// The Page Gating screen's own section and field. The Page Gating screen builds
		// only these (register_settings()); the full build registers them as well.
		$this->register_page_gating_fields();

		add_settings_section(
			'dpma_tools_section',
			__( 'Tools', 'dantian-policy-management' ),
			array( $this, 'render_tools_section' ),
			'dpma-settings'
		);

		add_settings_section(
			'dpma_email_templates_section',
			__( 'Email Subject Lines', 'dantian-policy-management' ),
			array( $this, 'render_email_templates_section' ),
			'dpma-settings'
		);

		// Settings Fields
		$this->add_settings_fields();
	}

	/**
	 * The Page Gating screen's section and its one field.
	 *
	 * Split out of register_sections_and_fields() so the Page Gating screen builds
	 * this pair alone rather than every section and field of the Settings screen.
	 */
	private function register_page_gating_fields(): void {
		add_settings_section(
			'dpma_page_gating_section',
			__( 'Page Gating', 'dantian-policy-management' ),
			array( $this, 'render_page_gating_section' ),
			'dpma-page-gating'
		);

		add_settings_field(
			'dpma_page_gating_rules',
			__( 'Page Gating Rules', 'dantian-policy-management' ),
			array( $this, 'render_page_gating_rules_field' ),
			'dpma-page-gating',
			'dpma_page_gating_section',
			array(
				'option' => 'dpma_page_gating_rules',
			)
		);
	}

	/**
	 * CPT + taxonomy field wiring.
	 */
	private function add_cpt_fields(): void {
		// CPT Fields
		add_settings_field(
			'dpma_document_cpt',
			__( 'Document Post Type', 'dantian-policy-management' ),
			array( $this, 'render_text_field' ),
			'dpma-settings',
			'dpma_cpt_section',
			array(
				'label_for'   => 'dpma_document_cpt',
				'option'      => 'dpma_document_cpt',
				'description' => __( 'Slug of the document post type.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_faq_cpt',
			__( 'FAQ Post Type', 'dantian-policy-management' ),
			array( $this, 'render_text_field' ),
			'dpma-settings',
			'dpma_cpt_section',
			array(
				'label_for'   => 'dpma_faq_cpt',
				'option'      => 'dpma_faq_cpt',
				'description' => __( 'Slug of the FAQ post type.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_document_type_tax',
			__( 'Document Type Taxonomy', 'dantian-policy-management' ),
			array( $this, 'render_text_field' ),
			'dpma-settings',
			'dpma_cpt_section',
			array(
				'label_for'   => 'dpma_document_type_tax',
				'option'      => 'dpma_document_type_tax',
				'description' => __( 'Taxonomy for document types (Policy, Procedure, etc.).', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_document_category_tax',
			__( 'Document Category Taxonomy', 'dantian-policy-management' ),
			array( $this, 'render_text_field' ),
			'dpma-settings',
			'dpma_cpt_section',
			array(
				'label_for'   => 'dpma_document_category_tax',
				'option'      => 'dpma_document_category_tax',
				'description' => __( 'Taxonomy for document categories.', 'dantian-policy-management' ),
			)
		);
	}

	/**
	 * Owner roles, assignments, approver, KB hub.
	 */
	private function add_user_role_fields(): void {
		// Document Owner Roles Field
		add_settings_field(
			'dpma_document_owner_roles',
			__( 'Owner titles', 'dantian-policy-management' ),
			array( $this, 'render_owner_roles_field' ),
			'dpma-settings',
			'dpma_user_roles_section',
			array(
				'option'             => 'dpma_document_owner_roles',
				// Each title row carries its assignee select (F-02), so the assignments
				// option has no field of its own; it stays registered below.
				'assignments_option' => 'dpma_document_owner_assignments',
				'description'        => __( 'Define the owner titles that can be assigned to documents (for example Principal or Compliance Manager). Add a row for each title — enter a title key (lowercase, hyphenated, used internally) and the title name people will see — and pick the user who fills it. That person receives review reminders and approval requests for the documents with that title, and is shown as their owner.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_owner_assignment_roles',
			__( 'WordPress roles allowed to be owners', 'dantian-policy-management' ),
			array( $this, 'render_owner_assignment_roles_field' ),
			'dpma-settings',
			'dpma_user_roles_section',
			array(
				'option'      => 'dpma_owner_assignment_roles',
				'description' => __( 'Select which WordPress user roles can be assigned as document owners.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_version_snapshot_limit',
			__( 'Version Snapshot Limit', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_document_section',
			array(
				'label_for'   => 'dpma_version_snapshot_limit',
				'option'      => 'dpma_version_snapshot_limit',
				'min'         => 0,
				'max'         => 1000,
				'description' => __( 'Maximum snapshots kept per document. Older snapshots beyond this number are deleted each time a new one is saved, including their content hashes used to verify past acknowledgements. 0 = keep all (default).', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_enable_review_alerts',
			__( 'Enable Review Alerts', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_review_reminders_section',
			array(
				'option'      => 'dpma_enable_review_alerts',
				'description' => __( 'Send reminders to document owners when reviews are due or approaching.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_review_reminder_days',
			__( 'Review reminder schedule (days before due)', 'dantian-policy-management' ),
			array( $this, 'render_reminder_days_field' ),
			'dpma-settings',
			'dpma_review_reminders_section',
			array(
				'label_for'   => 'dpma_review_reminder_days',
				'option'      => 'dpma_review_reminder_days',
				'description' => __( 'Comma-separated days before the review due date to send reminders (e.g. "30,7,1"). Leave blank to disable these reminders.', 'dantian-policy-management' ),
			)
		);

		// Who Can Approve Field
		add_settings_field(
			'dpma_approver_eligible_roles',
			__( 'Who can approve', 'dantian-policy-management' ),
			array( $this, 'render_approver_roles_field' ),
			'dpma-settings',
			'dpma_user_roles_section',
			array(
				'option'      => 'dpma_approver_eligible_roles',
				'default'     => Approver_Rule::DEFAULT_ELIGIBLE,
				'legend'      => __( 'Select which user roles can approve document changes', 'dantian-policy-management' ),
				'note'        => __( 'Administrators can always approve.', 'dantian-policy-management' ),
				'description' => __( 'People in these roles can approve or reject changes to documents they can read, and can be chosen as approvers. Approving does not let them edit. A document\'s owner, and these roles while a change waits on them with no owner, can read that document.', 'dantian-policy-management' ),
			)
		);

		// Roles Whose Changes Skip Approval Field
		add_settings_field(
			'dpma_approver_roles',
			__( 'Roles whose changes skip approval', 'dantian-policy-management' ),
			array( $this, 'render_approver_roles_field' ),
			'dpma-settings',
			'dpma_user_roles_section',
			array(
				'option'      => 'dpma_approver_roles',
				'legend'      => __( 'Select which user roles skip approval', 'dantian-policy-management' ),
				'description' => __( "Changes saved by these roles go live without approval, and on documents with no owner, everyone else's changes wait for approval. Most sites leave this empty.", 'dantian-policy-management' ),
			)
		);

		// Document Hub Root Page Field
		add_settings_field(
			'dpma_hub_page',
			__( 'Document Hub Root Page', 'dantian-policy-management' ),
			array( $this, 'render_page_dropdown_field' ),
			'dpma-settings',
			'dpma_document_section',
			array(
				'label_for'   => 'dpma_hub_page',
				'option'      => 'dpma_hub_page',
				'description' => __( 'Select the page that displays your Document Hub (contains [dpma_hub] shortcode). This will be used as the root link in document breadcrumbs.', 'dantian-policy-management' ),
			)
		);

		// Default confidentiality level field.
		add_settings_field(
			'dpma_default_confidentiality_level',
			__( 'Default Confidentiality Level', 'dantian-policy-management' ),
			array( $this, 'render_default_confidentiality_field' ),
			'dpma-settings',
			'dpma_document_section',
			array(
				'label_for' => 'dpma_default_confidentiality_level',
				'option'    => 'dpma_default_confidentiality_level',
			)
		);

		// FREE-H3 / D-4 — default Target Audience, the visibility counterpart of
		// the default acknowledgement audience.
		add_settings_field(
			'dpma_default_target_audience',
			__( 'Default Target Audience', 'dantian-policy-management' ),
			array( $this, 'render_role_checklist_field' ),
			'dpma-settings',
			'dpma_document_section',
			array(
				'option'      => 'dpma_default_target_audience',
				'choices'     => array_map( 'translate_user_role', wp_list_pluck( wp_roles()->roles, 'name' ) ),
				'legend'      => __( 'Roles a new document is visible to by default', 'dantian-policy-management' ),
				'description' => __( 'Given to each new or imported document when it is created; you can change it on the document. A Restricted or Confidential document with no Target Audience is visible only to people who can edit documents.', 'dantian-policy-management' ),
			)
		);
	}

	/**
	 * Feature toggle fields.
	 */
	private function add_content_fields(): void {
		// Feature Fields
		add_settings_field(
			'dpma_enable_ack_system',
			__( 'Enable Acknowledgement System', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_features_section',
			array(
				'option'      => 'dpma_enable_ack_system',
				'description' => __( 'Allow documents to require user acknowledgement.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_enable_versioning',
			__( 'Enable Versioning', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_features_section',
			array(
				'option'      => 'dpma_enable_versioning',
				'description' => __( 'Show version information and changelog on documents. Version approval also depends on this setting: while it is off, changes go live without approval.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_changelog_desc_visibility',
			__( 'Version History Details Visibility', 'dantian-policy-management' ),
			array( $this, 'render_changelog_desc_visibility_field' ),
			'dpma-settings',
			'dpma_history_privacy_section',
			array(
				'label_for'   => 'dpma_changelog_desc_visibility',
				'option'      => 'dpma_changelog_desc_visibility',
				'description' => __( 'Who can see change descriptions and the names of document owners, authors and approvers, on document pages and in PDF downloads.', 'dantian-policy-management' ),
			)
		);

		// 2E-018: same defect as PR2 above, unfixed until now. This master
		// toggle was registered into dpma_version_approval_section, which
		// class-settings.php maps to the Workflows tab — not Features, where
		// every one of the twelve doc references (and the settings reference)
		// already sent admins looking for it. Re-home the switch itself beside
		// the other master toggles; the three dependent workflow settings
		// (auto-approve owner, email notifications, approval link expiry)
		// stay on Workflows — they configure the workflow, they are not the
		// on/off switch for it.
		add_settings_field(
			'dpma_enable_version_approval',
			__( 'Enable Version Approval', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_features_section',
			array(
				'option'      => 'dpma_enable_version_approval',
				'description' => __( 'Hold later changes to a published document until its owner, or someone in the approver roles, approves them.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_enable_suggestions',
			__( 'Enable Edit Suggestions', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_features_section',
			array(
				'option'      => 'dpma_enable_suggestions',
				'description' => __( 'Allow users to suggest edits to documents.', 'dantian-policy-management' ),
			)
		);

		// F-STAFF-SUGGEST — the per-document-type role matrix that grants
		// non-admin staff suggestion access. A sub-field of the master
		// toggle above; the `dpma-conditional dpma-when--` class is the
		// existing UX-002 client-side disclosure engine (settings-fields.js) —
		// it only shows while Enable Edit Suggestions is checked.
		add_settings_field(
			'dpma_doctype_suggestion_roles',
			__( 'Suggestion Roles by Document Type', 'dantian-policy-management' ),
			array( $this, 'render_doctype_suggestion_roles_field' ),
			'dpma-settings',
			'dpma_features_section',
			array(
				'option'      => 'dpma_doctype_suggestion_roles',
				'description' => __( 'Select which user roles can suggest edits for documents of each type. Administrators can always suggest edits regardless of this setting.', 'dantian-policy-management' ),
				'class'       => 'dpma-conditional dpma-when--dpma_enable_suggestions',
			)
		);

		// R3 (2026-07-14): master toggle for Page Gating, alongside the
		// other Features-tab master toggles above. Its "Configure" next-step
		// link (to the standalone Page Gating screen where rules are
		// configured) is wired via the same dpma_feature_action_links_{option}
		// filter as Edit Suggestions' "Open moderation queue" — see
		// Settings::feature_links_page_gating().
		add_settings_field(
			'dpma_enable_page_gating',
			__( 'Enable Page Gating', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_features_section',
			array(
				'option'      => 'dpma_enable_page_gating',
				'description' => __( 'Lock selected WordPress pages until the visitor has acknowledged the required policies. Tick Enable and save — the Page Gating screen then appears under Configuration, where you choose which pages to gate.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_show_view_counts',
			__( 'Show View Counts', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_features_section',
			array(
				'option'      => 'dpma_show_view_counts',
				'description' => __( 'Display document view counts on document pages. Views are counted whether or not this is shown; whether each view is also logged is set by Enable View Logging.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_frontend_document_meta_fields',
			__( 'Frontend Document Meta Display', 'dantian-policy-management' ),
			array( $this, 'render_frontend_document_meta_fields_field' ),
			'dpma-settings',
			'dpma_meta_display_section',
			array(
				'option'      => 'dpma_frontend_document_meta_fields',
				'description' => __( 'Choose which metadata fields are shown on frontend document pages.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_popular_exclude_ack_required',
			__( 'Exclude Acknowledgement-Required Documents from Popular', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_features_section',
			array(
				'option'      => 'dpma_popular_exclude_ack_required',
				'description' => __( 'When enabled, the Document Hub “Popular Documents” list excludes items marked as requiring acknowledgement.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_enable_regulatory_frameworks',
			__( 'Enable Regulatory Frameworks', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			// PR2: this master toggle lives on the Features tab where every cue
			// (the setup checklist, the disabled-page CTA, the Configure action-link)
			// deep-links — it was filed under CPT/slug plumbing (dpma_cpt_section), so
			// a naive upgrader followed "enable it under Settings -> Features" to a tab
			// that did not hold the switch. Re-home it beside the other master toggles.
			'dpma_features_section',
			array(
				'option'      => 'dpma_enable_regulatory_frameworks',
				'description' => __( 'Add a hierarchical Regulatory Framework taxonomy to documents for mapping to legal and compliance standards (e.g. RTO Standards, Privacy Laws).', 'dantian-policy-management' ),
			)
		);
	}

	/**
	 * Ack, IP capture, readtime, review, version approval.
	 */
	private function add_compliance_fields(): void {
		// Acknowledgement Fields
		// R101-28 — site default audience (previously Setup Wizard only).
		add_settings_field(
			'dpma_default_ack_target_roles',
			__( 'Default Acknowledgement Audience', 'dantian-policy-management' ),
			array( $this, 'render_role_checklist_field' ),
			'dpma-settings',
			'dpma_ack_section',
			array(
				'option'      => 'dpma_default_ack_target_roles',
				'choices'     => array_map( 'translate_user_role', wp_list_pluck( wp_roles()->roles, 'name' ) ),
				'legend'      => __( 'Roles that must acknowledge a document by default', 'dantian-policy-management' ),
				'description' => __( 'When a document requires acknowledgement but no audience (roles or user lists) is chosen on the document, these roles are assigned when it is saved.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_ack_default_period',
			__( 'Default Acknowledgement Period', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_ack_section',
			array(
				'label_for'   => 'dpma_ack_default_period',
				'option'      => 'dpma_ack_default_period',
				'description' => __( 'Default days until acknowledgement expires.', 'dantian-policy-management' ),
				'min'         => 1,
				'max'         => 3650,
			)
		);

		add_settings_field(
			'dpma_reack_trigger_level',
			__( 'Re-Acknowledgement Trigger Level', 'dantian-policy-management' ),
			array( $this, 'render_reack_trigger_level_field' ),
			'dpma-settings',
			'dpma_ack_section',
			array(
				'label_for'   => 'dpma_reack_trigger_level',
				'option'      => 'dpma_reack_trigger_level',
				'description' => __( 'Minimum version change level that requires users to re-acknowledge a document.', 'dantian-policy-management' ),
				// Closes the re-acknowledgement group: renders a fading rule +
				// extra spacing beneath this row. WP core applies this to the
				// <tr> in do_settings_fields() (@since 4.2.0), so the marker
				// travels with the field if it ever moves section — unlike the
				// `tr:has(#field-id)` selectors this replaced, three of which
				// had silently died that exact way. See admin-settings.css
				// → .dpma-field--group-end.
				'class'       => 'dpma-field--group-end',
			)
		);

		// §4.1 — proxy-ack opt-in toggle.
		add_settings_field(
			'dpma_proxy_ack_enabled',
			__( 'Allow Acknowledge on Behalf', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_ack_section',
			array(
				'option'       => 'dpma_proxy_ack_enabled',
				'toggle_label' => __( 'Enable proxy acknowledgement by administrators', 'dantian-policy-management' ),
				// Plain text — this description is esc_html()-rendered, so the
				// former <em> printed literally (CON-01, deep-audit 2026-07-05).
				'description'  => __( 'When enabled, administrators with the Manage Acknowledgements capability can record an acknowledgement on behalf of another user. A mandatory reason is required and stored on the audit trail. Off by default — enable only when your process requires delegated acknowledgement.', 'dantian-policy-management' ),
			)
		);

		// FREE-M7 — opt-in login redirect for users who owe acknowledgements.
		add_settings_field(
			'dpma_login_redirect_outstanding',
			__( 'Send Staff to My Acknowledgements at Login', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_ack_section',
			array(
				'option'       => 'dpma_login_redirect_outstanding',
				'toggle_label' => __( 'Take people who owe acknowledgements straight to My Acknowledgements after they log in', 'dantian-policy-management' ),
				'description'  => __( 'Applies to people who cannot edit posts and who owe at least one acknowledgement. Off by default, so they land on their profile page, which shows a link to My Acknowledgements; the setup wizard offers to turn it on. A login link that asks for a specific page is always respected. Uses the My Acknowledgements page, or the document hub page if there is none.', 'dantian-policy-management' ),
			)
		);

		// F-H2 — record-time IP capture toggle. Off by default (PV-F-S18-01).
		// Honoured by `Acknowledgements::record()` and gated behind the
		// `dpma_record_ack_ip` filter for code-level overrides.
		add_settings_field(
			'dpma_record_ack_ip',
			__( 'Record IP Address with Acknowledgements', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_ack_privacy_section',
			array(
				'option'      => 'dpma_record_ack_ip',
				'description' => __( 'When enabled, the IP address of the device is stored with each acknowledgement a person gives in person, for forensic dispute resolution. It is off by default. Turn it on only if you need it and your jurisdiction allows it. Turning it off stops new IP addresses being stored; addresses already stored stay on their existing acknowledgement records until that person\'s data is erased.', 'dantian-policy-management' ),
			)
		);

		// G7 — read-time capture toggles.
		add_settings_field(
			'dpma_readtime_telemetry_enabled',
			__( 'Capture Read Time and Reading Reach', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_ack_section',
			array(
				'option'      => 'dpma_readtime_telemetry_enabled',
				'description' => __( 'Record how long each user spent on the document and how much of its content they actually viewed before acknowledging. Stored on the acknowledgement record and included in the attestation export.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_readtime_show_user_record',
			__( 'Show Users Their Reading Record', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_ack_section',
			array(
				'option'      => 'dpma_readtime_show_user_record',
				'class'       => 'dpma-conditional dpma-when--dpma_readtime_telemetry_enabled',
				'description' => __( 'When read-time capture is on, show each user their own recorded reading time and reach in their acknowledgement history.', 'dantian-policy-management' ),
			)
		);

		// The audience size limit.
		add_settings_field(
			'dpma_audience_max_users',
			__( 'Audience size limit for reports and reminders', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_ack_section',
			array(
				'label_for'   => 'dpma_audience_max_users',
				'option'      => 'dpma_audience_max_users',
				'description' => sprintf(
					/* translators: %s: the default limit, a formatted number of people (e.g. 20,000). */
					__( 'The most people from a document\'s audience roles that compliance reports, reminders and exports list for one document (default %s). Higher values increase the memory and time those reports, reminders and exports use on very large sites. People above the limit still owe their acknowledgements, but are left out of those bulk lists; the Compliance Overview and acknowledgement reports name any document affected.', 'dantian-policy-management' ),
					number_format_i18n( \Dpma\Audience::DEFAULT_MAX_AUDIENCE_USERS )
				),
				'min'         => \Dpma\Audience::MIN_MAX_AUDIENCE_USERS,
				'max'         => \Dpma\Audience::MAX_MAX_AUDIENCE_USERS,
			)
		);

		// F4-03 — the control for the option registered above. Same section as
		// the reminder schedule it refines: this matrix sets per-risk-tier
		// review cycles and reminder cadences that override the flat defaults.
		add_settings_field(
			'dpma_risk_cadence_matrix',
			__( 'Review & reminder cadence by risk tier', 'dantian-policy-management' ),
			array( $this, 'render_risk_cadence_matrix_field' ),
			'dpma-settings',
			'dpma_reminders_section',
			array(
				'option'      => 'dpma_risk_cadence_matrix',
				'description' => __( 'Per-tier review cycle, pre-due reminder days, and overdue repeat interval. Documents with no risk rating fall back to Acknowledgement reminders below, and get one overdue follow-up 7 days after expiry, with no repeats.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_ack_reminder_days',
			__( 'Acknowledgement reminders (days before expiry)', 'dantian-policy-management' ),
			array( $this, 'render_reminder_days_field' ),
			'dpma-settings',
			'dpma_reminders_section',
			array(
				'label_for'   => 'dpma_ack_reminder_days',
				'option'      => 'dpma_ack_reminder_days',
				'description' => __( 'Comma-separated days before individual document expiry to send reminders (e.g. "14,7,1"). Used for documents with no risk rating; rated documents follow the table above. Leave blank to disable these reminders.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_annual_compliance_date',
			__( 'Annual Compliance Date', 'dantian-policy-management' ),
			array( $this, 'render_mm_dd_date_field' ),
			'dpma-settings',
			'dpma_reminders_section',
			array(
				'label_for'   => 'dpma_annual_compliance_date',
				'option'      => 'dpma_annual_compliance_date',
				'description' => __( 'Set an annual compliance deadline (MM-DD). Users will receive consolidated reminders for all outstanding acknowledgements leading up to this date. Leave empty to disable.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_compliance_reminder_days',
			__( 'Annual deadline reminders (days before the date)', 'dantian-policy-management' ),
			array( $this, 'render_reminder_days_field' ),
			'dpma-settings',
			'dpma_reminders_section',
			array(
				'label_for'   => 'dpma_compliance_reminder_days',
				'option'      => 'dpma_compliance_reminder_days',
				'description' => __( 'Comma-separated days before the annual compliance date to send consolidated reminder emails listing all outstanding documents (e.g. "30,14,7"). Leave blank to disable these reminders.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_ack_schedules',
			__( 'Acknowledgement Expiry Schedules', 'dantian-policy-management' ),
			array( $this, 'render_ack_schedules_field' ),
			'dpma-settings',
			'dpma_ack_section',
			array(
				'option'      => 'dpma_ack_schedules',
				'description' => __( 'Define named period schedules (e.g., Semester, Trimester) that can be selected as an expiry type on individual documents. Each schedule is a set of boundary dates when acknowledgements expire.', 'dantian-policy-management' ),
			)
		);

		// G13 — Document Review action layer for the existing review-cycle
		// system. Adds an "Mark reviewed and current" button to the document
		// edit screen and records a who/when/note history. The cycle length
		// is per-document (existing `dpma_review_cycle` meta);
		// reminder emails use the existing review-reminder cron.
		add_settings_field(
			'dpma_owner_attestation_enabled',
			__( 'Document Review Workflow', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_review_signoff_section',
			array(
				'option'      => 'dpma_owner_attestation_enabled',
				'description' => __( 'Add an action panel to the document edit screen so the assigned owner can formally record "this document has been reviewed and is still current" — even when no version change is needed. Each review pushes the document\'s Next Review Date forward by its configured Review Cycle, so the existing review-reminder emails track it automatically. Closes the "this policy hasn\'t been touched in N months — is it still valid?" audit gap.', 'dantian-policy-management' ),
			)
		);

		// R101-24 — delegated sign-off and the separate-acknowledgement opt-out.
		add_settings_field(
			'dpma_owner_attestation_signoff_roles',
			__( 'Sign-off owner titles', 'dantian-policy-management' ),
			array( $this, 'render_role_checklist_field' ),
			'dpma-settings',
			'dpma_review_signoff_section',
			array(
				'option'      => 'dpma_owner_attestation_signoff_roles',
				'choices'     => (array) get_option( 'dpma_document_owner_roles', array() ),
				'legend'      => __( 'Owner titles allowed to sign off any document', 'dantian-policy-management' ),
				// FREE-M9: owner titles are made on User Management — link there from the
				// empty state and the description (render_role_checklist_field() allows <a href>).
				'empty'       => sprintf(
					/* translators: %s: link to the User Management settings tab */
					__( 'No owner titles are set up yet — add them under %s.', 'dantian-policy-management' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=users' ) ) . '">' . esc_html__( 'Settings → User Management', 'dantian-policy-management' ) . '</a>'
				),
				'description' => sprintf(
					/* translators: %s: link to the User Management settings tab, where owner titles are defined and assigned */
					__( 'The person assigned to each selected owner title may record a review sign-off on any document they can open in the editor, in addition to the document\'s own owner and settings administrators. Leave all unchecked to allow only those two. Owner titles are defined and assigned under %s.', 'dantian-policy-management' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=users' ) ) . '">' . esc_html__( 'Settings → User Management', 'dantian-policy-management' ) . '</a>'
				),
			)
		);

		add_settings_field(
			'dpma_owner_attestation_require_separate_ack',
			__( 'Require a Separate Acknowledgement', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_review_signoff_section',
			array(
				'option'      => 'dpma_owner_attestation_require_separate_ack',
				'description' => __( 'When on, a review sign-off no longer also counts as the signer\'s acknowledgement of the document; they acknowledge it separately like everyone else. Off by default.', 'dantian-policy-management' ),
			)
		);

		// Comprehension Gate Fields (§4.2)
		add_settings_field(
			'dpma_comprehension_show_count',
			__( 'Questions Per Attempt', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_comprehension_section',
			array(
				'label_for'   => 'dpma_comprehension_show_count',
				'option'      => 'dpma_comprehension_show_count',
				'description' => __( 'How many questions to draw from the pool per attempt. Per-document override available in the document metabox.', 'dantian-policy-management' ),
				'min'         => 1,
				'max'         => 20,
				'step'        => 1,
			)
		);

		add_settings_field(
			'dpma_comprehension_passing_pct',
			__( 'Passing Score (%)', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_comprehension_section',
			array(
				'label_for'   => 'dpma_comprehension_passing_pct',
				'option'      => 'dpma_comprehension_passing_pct',
				'description' => __( 'Minimum percentage correct required to pass the quiz. Per-document override available in the document metabox.', 'dantian-policy-management' ),
				'min'         => 1,
				'max'         => 100,
				'step'        => 1,
			)
		);

		add_settings_field(
			'dpma_comprehension_retry_limit',
			__( 'Failed Attempt Limit', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_comprehension_section',
			array(
				'label_for'   => 'dpma_comprehension_retry_limit',
				'option'      => 'dpma_comprehension_retry_limit',
				'description' => __( 'Number of failed attempts before the user enters a cooldown period and cannot retry.', 'dantian-policy-management' ),
				'min'         => 1,
				'max'         => 10,
				'step'        => 1,
			)
		);

		add_settings_field(
			'dpma_comprehension_cooldown_hours',
			__( 'Cooldown Period (hours)', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_comprehension_section',
			array(
				'label_for'   => 'dpma_comprehension_cooldown_hours',
				'option'      => 'dpma_comprehension_cooldown_hours',
				'description' => __( 'Hours a user must wait after exhausting the failed attempt limit before they can try again. Maximum 168 (7 days).', 'dantian-policy-management' ),
				'min'         => 1,
				'max'         => 168,
				'step'        => 1,
			)
		);

		// Version Approval Workflow Fields.
		// dpma_enable_version_approval (the master toggle) moved to
		// add_content_fields() / dpma_features_section — see 2E-018 above.
		// These three remain here: they configure the workflow once it is on,
		// not whether it is on.
		add_settings_field(
			'dpma_approval_auto_approve_owner',
			__( 'Auto-Approve Owner Changes', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_version_approval_section',
			array(
				'option'      => 'dpma_approval_auto_approve_owner',
				'description' => __( 'Automatically approve version changes made by the document owner (no email notification).', 'dantian-policy-management' ),
				'class'       => 'dpma-conditional dpma-when--dpma_enable_version_approval',
			)
		);

		add_settings_field(
			'dpma_approval_notify_email',
			__( 'Email Notifications', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_version_approval_section',
			array(
				'option'      => 'dpma_approval_notify_email',
				'description' => __( 'Email the document owner when a version change requires approval. With no owner, the site administrator\'s account is asked first, then the people in the approver roles.', 'dantian-policy-management' ),
				'class'       => 'dpma-conditional dpma-when--dpma_enable_version_approval',
			)
		);

		add_settings_field(
			'dpma_approval_token_expiry_days',
			__( 'Approval Link Expiry (Days)', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_version_approval_section',
			array(
				'label_for'   => 'dpma_approval_token_expiry_days',
				'option'      => 'dpma_approval_token_expiry_days',
				'description' => __( 'Number of days before the email approval link expires.', 'dantian-policy-management' ),
				'min'         => 1,
				'max'         => 365,
				'default'     => 30,
				'class'       => 'dpma-conditional dpma-when--dpma_enable_version_approval',
			)
		);
	}

	/**
	 * Email from/to field.
	 */
	private function add_email_fields(): void {
		// Email Fields
		add_settings_field(
			'dpma_email_from_name',
			__( 'From Name', 'dantian-policy-management' ),
			array( $this, 'render_text_field' ),
			'dpma-settings',
			'dpma_email_section',
			array(
				'label_for'   => 'dpma_email_from_name',
				'option'      => 'dpma_email_from_name',
				'description' => __( 'Name shown in notification emails.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_email_from_address',
			__( 'From Email', 'dantian-policy-management' ),
			array( $this, 'render_email_field' ),
			'dpma-settings',
			'dpma_email_section',
			array(
				'label_for'   => 'dpma_email_from_address',
				'option'      => 'dpma_email_from_address',
				'description' => __( 'Address plugin emails are sent from. Use a shared mailbox such as policies@your-organisation.org rather than a personal address. Leave it blank to use WordPress\'s default sender, which is a no-reply style address on this site\'s domain; your mail host or SMTP plugin may need that address allowed.', 'dantian-policy-management' ),
			)
		);

		// F-12: the body of the reminder email sits with the sender and the subject
		// lines of the notification emails, after the sender pair.
		add_settings_field(
			'dpma_ack_reminder_body',
			__( 'Individual Reminder Body', 'dantian-policy-management' ),
			array( $this, 'render_textarea_field' ),
			'dpma-settings',
			'dpma_email_section',
			array(
				'label_for'   => 'dpma_ack_reminder_body',
				'option'      => 'dpma_ack_reminder_body',
				'description' => __( 'Email body template for individual reminders. Placeholders: {user_name}, {document_title}, {document_url} and {days_remaining} (the days until the recipient\'s acknowledgement expires).', 'dantian-policy-management' ),
				'rows'        => 5,
			)
		);
	}

	/**
	 * Search behaviour and search-surface visibility fields.
	 *
	 * F8(a) 2026-08-21: the analytics, log-retention and view-telemetry fields
	 * that used to trail this method now live in add_analytics_fields() below.
	 * What remains is what the Search tab is actually for — how a query is
	 * matched. (FREE-M10 2026-10-25: the guest-access and Public REST fields
	 * left for the Access & Privacy tab; they keep their registration here.)
	 */
	private function add_search_fields(): void {
		// Public REST access. Registered in register_user_role_options() but had no
		// field until 2026-07-22 — the option was settable only via filter or a
		// direct update_option(), and the check_public_access() docblock pointed at
		// a "Settings → Content → REST API" panel that did not exist. This is that
		// panel. Leads the section because it governs the whole public document /
		// search / FAQ REST surface these other fields tune.
		add_settings_field(
			'dpma_rest_allow_anonymous',
			__( 'Public REST API Access', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_guest_access_section',
			array(
				'option'      => 'dpma_rest_allow_anonymous',
				'toggle_label' => __( 'Allow anonymous access', 'dantian-policy-management' ),
				'description' => __( 'Off by default (secure). When off, the document, search, and FAQ REST endpoints require a logged-in user. Enable only for a public knowledge base where anyone should read documents without signing in — it exposes every non-restricted document, search result, and FAQ to unauthenticated visitors. Per-document visibility and confidentiality restrictions still apply, and anonymous requests are rate limited.', 'dantian-policy-management' ),
			)
		);

		// OBS-1 — a policy title can itself be sensitive even when the
		// document body is intentionally public. Off by default. Field label
		// and description are deliberately explicit that this REMOVES
		// documents from discovery entirely (not a title-only redaction),
		// and that a direct permalink is a separate, unaffected surface.
		add_settings_field(
			'dpma_hide_documents_from_guests',
			__( 'Hide Documents From Guests', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_guest_access_section',
			array(
				'option'       => 'dpma_hide_documents_from_guests',
				'toggle_label' => __( 'Hide from logged-out visitors', 'dantian-policy-management' ),
				'description'  => __( 'Off by default. When enabled, logged-out visitors will not see documents or FAQs — including ones marked Public — in search results, feeds, or listings at all; this removes the whole document from those result sets, not just its title. A visitor who already has a document\'s direct permalink (or requests it by ID over the REST API) can still open it — this setting controls whether guests can discover a document, not whether they can access one they already have a link to.', 'dantian-policy-management' ),
			)
		);

		// Search Fields
		add_settings_field(
			'dpma_search_excerpt_length',
			__( 'Excerpt Length', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_search_section',
			array(
				'label_for'   => 'dpma_search_excerpt_length',
				'option'      => 'dpma_search_excerpt_length',
				'description' => __( 'Number of words to show in search result excerpts.', 'dantian-policy-management' ),
				'min'         => 5,
				'max'         => 100,
			)
		);

		add_settings_field(
			'dpma_search_title_only',
			__( 'Title Only Results', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_search_section',
			array(
				'option'      => 'dpma_search_title_only',
				'description' => __( 'Show only document titles in search results (no excerpts).', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_search_fuzzy_match',
			__( 'Fuzzy Match', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_search_section',
			array(
				'option'      => 'dpma_search_fuzzy_match',
				'description' => __( 'When no exact results are found, try approximate matching on individual words, using built-in phonetic matching.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_search_did_you_mean',
			__( 'Did You Mean Suggestions', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_search_section',
			array(
				'option'      => 'dpma_search_did_you_mean',
				'description' => __( 'Show "Did you mean…" query suggestions when few results are found. Suggestions come from the site\'s search history, so this shows nothing unless "Suggest From Search History" below is also turned on.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_search_suggest_from_log',
			__( 'Suggest From Search History', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_search_section',
			array(
				'option'      => 'dpma_search_suggest_from_log',
				'description' => __( 'Allow "Did you mean…" to draw suggestions from what other people on this site have searched for. Off by default. Privacy: when on, suggestions can show other visitors\' frequent search text (never who searched). A phrase is only offered once it has been searched at least three times (counted in searches, not people) — leave this off if your library covers sensitive matters such as grievances or health.', 'dantian-policy-management' ),
			)
		);
	}

	/**
	 * Analytics, log retention, and view-telemetry privacy fields.
	 *
	 * F8(a) 2026-08-21: these rendered under Settings → Search because the
	 * search log happened to be the first thing they retained. They are not
	 * search settings — they govern what the Analytics reports count, how long
	 * this plugin keeps behavioural logs, and whether those logs carry a user
	 * identity. That is data-retention and privacy configuration, so they now
	 * render in dpma_analytics_section — on System Configuration, and since
	 * FREE-M10 (2026-10-25) on the Access & Privacy tab, beside the other
	 * who-can-see-what and personal-data settings.
	 *
	 * Only the add_settings_field() section id changed. Every option keeps its
	 * name and its register_setting() group ($this->option_group, see
	 * register_analytics_options()), so an existing install reads and writes
	 * exactly the values it did before and no migration is required.
	 */
	private function add_analytics_fields(): void {
		// The master switch for the search log the retention field below prunes.
		// F8(a) 2026-08-21: it used to render on the Search tab while the
		// retention that governs the very same log rendered here, so turning
		// logging on and deciding how long to keep it were two tabs apart. It
		// leads this section because everything under it is a property of the
		// data this switch starts collecting. Its "view the search analytics"
		// next-step link is unaffected — dpma_feature_action_links_{$option} is
		// applied by render_checkbox_field(), not by the section it sits in.
		add_settings_field(
			'dpma_enable_search_logging',
			__( 'Enable Search Logging', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'option'      => 'dpma_enable_search_logging',
				'description' => __( 'Keep a log of searches for the search analytics. Each entry holds the text of each search, how many results it found, the searcher\'s role and the time; the person\'s user ID is added only when "Track Search User Identity" is on. The text is also used to offer "Did you mean" suggestions to other people when "Suggest From Search History" is on, and each entry is deleted after the "Search Log Retention" period. Off on new sites until you turn it on; a site upgraded from an earlier version keeps the setting it had.', 'dantian-policy-management' ),
			)
		);

		// 2E-016: lifted out of the standalone dpma-analytics report page's own
		// config section — a real settings form, not a report page, is where
		// admins look for configuration. register_setting() moved with it then,
		// from its own 'dpma_analytics_group' to $this->option_group, and has
		// not moved since: F8(a) changed the SECTION this renders in, never the
		// option name or its group.
		add_settings_field(
			'dpma_analytics_excluded_roles',
			__( 'Exclude Roles from Analytics', 'dantian-policy-management' ),
			array( $this, 'render_analytics_excluded_roles_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'label_for'   => 'dpma_analytics_excluded_roles',
				'option'      => 'dpma_analytics_excluded_roles',
				'description' => __( 'Searches and views from selected roles will be hidden from analytics reports. Data is still logged but excluded from all dashboard views.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_search_log_retention_days',
			__( 'Search Log Retention', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'label_for'   => 'dpma_search_log_retention_days',
				'option'      => 'dpma_search_log_retention_days',
				'description' => __( 'Days to keep search log entries before automatic cleanup. Set to 0 to keep indefinitely.', 'dantian-policy-management' ),
				'min'         => 0,
				'max'         => 3650,
			)
		);

		add_settings_field(
			'dpma_view_log_retention_days',
			__( 'View Log Retention', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'label_for'   => 'dpma_view_log_retention_days',
				'option'      => 'dpma_view_log_retention_days',
				'description' => __( 'Days to keep document view log entries before automatic cleanup. Set to 0 to keep indefinitely.', 'dantian-policy-management' ),
				'min'         => 0,
				'max'         => 3650,
			)
		);

		// R101-14 — retention windows for the records Cron::purge_option_window_tables()
		// prunes on a schedule. The acknowledgement window sits first because it
		// governs the compliance audit trail and is the only one that defaults to
		// "keep indefinitely" (D-1); the rest mirror the log-retention wording.
		add_settings_field(
			'dpma_ack_retention_days',
			__( 'Acknowledgement Record Retention', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'label_for'   => 'dpma_ack_retention_days',
				'option'      => 'dpma_ack_retention_days',
				'description' => __( 'Days to keep earlier acknowledgements that a person has since renewed, before automatic deletion. Each person\'s most recent acknowledgement of a document is always kept, so current compliance evidence is never removed. 0 = keep indefinitely (default). Check your record-keeping obligations before setting a limit.', 'dantian-policy-management' ),
				'min'         => 0,
				'max'         => 36500,
			)
		);

		add_settings_field(
			'dpma_edit_suggestions_retention_days',
			__( 'Edit Suggestion Retention', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'label_for'   => 'dpma_edit_suggestions_retention_days',
				'option'      => 'dpma_edit_suggestions_retention_days',
				'description' => __( 'Days to keep edit suggestions before automatic cleanup. Set to 0 to keep indefinitely.', 'dantian-policy-management' ),
				'min'         => 0,
				'max'         => 3650,
			)
		);

		add_settings_field(
			'dpma_faq_feedback_retention_days',
			__( 'FAQ Feedback Retention', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'label_for'   => 'dpma_faq_feedback_retention_days',
				'option'      => 'dpma_faq_feedback_retention_days',
				'description' => __( 'Days to keep FAQ and document feedback — each helpful/not-helpful vote, any comment written with it, and the user ID of a signed-in person — before automatic cleanup. Set to 0 to keep indefinitely.', 'dantian-policy-management' ),
				'min'         => 0,
				'max'         => 3650,
			)
		);

		add_settings_field(
			'dpma_pdf_downloads_retention_days',
			__( 'PDF Download Log Retention', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'label_for'   => 'dpma_pdf_downloads_retention_days',
				'option'      => 'dpma_pdf_downloads_retention_days',
				'description' => __( 'Days to keep PDF download log entries before automatic cleanup. Set to 0 to keep indefinitely.', 'dantian-policy-management' ),
				'min'         => 0,
				'max'         => 3650,
			)
		);

		add_settings_field(
			'dpma_event_log_retention_days',
			__( 'Event Log Retention', 'dantian-policy-management' ),
			array( $this, 'render_number_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'label_for'   => 'dpma_event_log_retention_days',
				'option'      => 'dpma_event_log_retention_days',
				'description' => __( 'Days to keep governance event log entries (who did what, and when) before they are deleted each night. Entries that record an erasure or a correction are always kept. Set to 0 to keep indefinitely.', 'dantian-policy-management' ),
				'min'         => 0,
				'max'         => 3650,
			)
		);

		// 2E-010: the description discloses that the Document Hub "Recently
		// Viewed" panel depends on this — with it off the panel is permanently
		// empty (suppressed server-side, see
		// Shortcodes_Hub::recently_viewed_available(), 2E-001). 2E-010 also noted
		// that no section on this screen was a clean System/Privacy fit and
		// deferred re-homing the field; dpma_analytics_section is that fit, so
		// F8(a) closes the deferral.
		add_settings_field(
			'dpma_enable_view_logging',
			__( 'Enable View Logging', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'option'      => 'dpma_enable_view_logging',
				'description' => __( 'Log each view of a document (the viewer\'s role and the time) for the view analytics. When disabled, no views are logged; the anonymous view count on each document keeps counting.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_view_log_user_id',
			__( 'Track View User Identity', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'option'      => 'dpma_view_log_user_id',
				'description' => __( 'When enabled, view logs record the user ID for unique visitor counting, and the Document Hub "Recently Viewed" panel becomes available to logged-in users. When disabled, views are logged anonymously (role only, no user ID) and the "Recently Viewed" panel stays hidden. Disable for stricter privacy compliance.', 'dantian-policy-management' ),
			)
		);

		// R101-16 — read by the REST search logger; described to admins as a
		// setting before it had a field. Off by default (D-8).
		add_settings_field(
			'dpma_search_log_user_id',
			__( 'Track Search User Identity', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'option'      => 'dpma_search_log_user_id',
				'description' => __( 'When enabled, search logs record the user ID of logged-in searchers. When disabled (default), searches are logged against role only.', 'dantian-policy-management' ),
			)
		);

		// R101-16 — read by Faq_Feedback::save_feedback(); off by default (D-8).
		add_settings_field(
			'dpma_faq_feedback_store_ip',
			__( 'Store FAQ Feedback IP Address', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'option'      => 'dpma_faq_feedback_store_ip',
				'description' => __( 'Store the IP address with each vote or comment on FAQ and document feedback, for abuse moderation. Off by default. A vote or comment from a visitor who is not logged in has no user ID, so a privacy export or erasure request cannot find its IP address; it is deleted when the feedback retention window ends.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_enable_pdf_download_tracking',
			__( 'Track PDF Downloads', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_analytics_section',
			array(
				'option'      => 'dpma_enable_pdf_download_tracking',
				'description' => __( 'Log each PDF document download with the person\'s user ID, their role, the document and the time, for the downloads card on the Analytics dashboard and as a download audit trail. Off by default — enable only if your privacy policy covers download tracking.', 'dantian-policy-management' ),
			)
		);
	}

	/**
	 * Access messages, PDF, brand colours, dark mode, uninstall.
	 */
	private function add_system_fields(): void {
		// Access Control Message Fields
		add_settings_field(
			'dpma_access_denied_login_title',
			__( 'Login Required Title', 'dantian-policy-management' ),
			array( $this, 'render_text_field' ),
			'dpma-settings',
			'dpma_access_section',
			array(
				'label_for'   => 'dpma_access_denied_login_title',
				'option'      => 'dpma_access_denied_login_title',
				'placeholder' => \Dpma\Visibility::access_message_default( 'dpma_access_denied_login_title' ),
				'description' => __( 'Title shown when a signed-out visitor opens a restricted document or FAQ. Leave empty to use the default shown.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_access_denied_login_message',
			__( 'Login Required Message', 'dantian-policy-management' ),
			array( $this, 'render_textarea_field' ),
			'dpma-settings',
			'dpma_access_section',
			array(
				'label_for'   => 'dpma_access_denied_login_message',
				'option'      => 'dpma_access_denied_login_message',
				'placeholder' => \Dpma\Visibility::access_message_default( 'dpma_access_denied_login_message' ),
				'description' => __( 'Message shown when a signed-out visitor opens a restricted document or FAQ. Applies to both. Leave empty to use the default shown, which names what was opened (on an FAQ: "Please log in to view this FAQ.").', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_access_denied_restricted_title',
			__( 'Access Restricted Title', 'dantian-policy-management' ),
			array( $this, 'render_text_field' ),
			'dpma-settings',
			'dpma_access_section',
			array(
				'label_for'   => 'dpma_access_denied_restricted_title',
				'option'      => 'dpma_access_denied_restricted_title',
				'placeholder' => \Dpma\Visibility::access_message_default( 'dpma_access_denied_restricted_title' ),
				'description' => __( 'Title shown when a signed-in user outside the audience opens a document or FAQ. Leave empty to use the default shown.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_access_denied_restricted_message',
			__( 'Access Restricted Message', 'dantian-policy-management' ),
			array( $this, 'render_textarea_field' ),
			'dpma-settings',
			'dpma_access_section',
			array(
				'label_for'   => 'dpma_access_denied_restricted_message',
				'option'      => 'dpma_access_denied_restricted_message',
				'placeholder' => \Dpma\Visibility::access_message_default( 'dpma_access_denied_restricted_message' ),
				'description' => __( 'Message shown when a signed-in user outside the audience opens a document or FAQ. Applies to both. Leave empty to use the default shown, which names what was opened (on an FAQ it says "this FAQ").', 'dantian-policy-management' ),
			)
		);

		// PDF Export Fields
		add_settings_field(
			'dpma_pdf_active_template',
			__( 'PDF Template', 'dantian-policy-management' ),
			array( $this, 'render_pdf_template_field' ),
			'dpma-settings',
			'dpma_pdf_section',
			array(
				'description' => __( 'Layout used for exported document PDFs.', 'dantian-policy-management' ),
			)
		);

		// The logo, cover-page toggle and cover
		// boilerplate are Free controls — the Free default template renders
		// all three.
		add_settings_field(
			'dpma_pdf_header_image',
			__( 'PDF Header Image / Logo', 'dantian-policy-management' ),
			array( $this, 'render_image_upload_field' ),
			'dpma-settings',
			'dpma_pdf_section',
			array(
				'option'      => 'dpma_pdf_header_image',
				'description' => __( 'Logo shown in the PDF header and on the cover page. Recommended: PNG or JPG, max 300 px wide. Leave empty to use the site logo set in the theme customiser.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_pdf_header_content',
			__( 'PDF Header Text', 'dantian-policy-management' ),
			array( $this, 'render_wysiwyg_field' ),
			'dpma-settings',
			'dpma_pdf_section',
			array(
				'label_for'   => 'dpma_pdf_header_content',
				'option'      => 'dpma_pdf_header_content',
				'description' => __( 'Text content to display in the PDF header. Supports basic HTML formatting.', 'dantian-policy-management' ),
				'rows'        => 4,
			)
		);

		add_settings_field(
			'dpma_pdf_cover_page',
			__( 'PDF Cover Page', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_pdf_section',
			array(
				'option'       => 'dpma_pdf_cover_page',
				'toggle_label' => __( 'Add a cover page to exported documents', 'dantian-policy-management' ),
				'description'  => __( 'When enabled, each exported PDF begins with a cover page showing the logo, document type, title, metadata, and boilerplate statement.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_pdf_boilerplate',
			__( 'Cover Page Boilerplate Statement', 'dantian-policy-management' ),
			array( $this, 'render_textarea_field' ),
			'dpma-settings',
			'dpma_pdf_section',
			array(
				'label_for'   => 'dpma_pdf_boilerplate',
				'option'      => 'dpma_pdf_boilerplate',
				'description' => __( 'Statement printed at the foot of the cover page (e.g. a controlled-copy notice). Use {org_name} to insert your organisation legal name.', 'dantian-policy-management' ),
				'rows'        => 3,
			)
		);

		add_settings_field(
			'dpma_pdf_footer_content',
			__( 'PDF Footer Content (Documents)', 'dantian-policy-management' ),
			array( $this, 'render_wysiwyg_field' ),
			'dpma-settings',
			'dpma_pdf_section',
			array(
				'label_for'   => 'dpma_pdf_footer_content',
				'option'      => 'dpma_pdf_footer_content',
				'description' => __( 'HTML content for document PDFs (policies, procedures, guides). Available placeholders: {title}, {version}, {date}, {site}, {page}, {pages}', 'dantian-policy-management' ),
				'rows'        => 6,
			)
		);

		// Document Export Settings fields — governance/PDF metadata, grouped
		// under dpma_pdf_org_section on the PDF Export tab (F-ORG-FIELDS,
		// 2026-07-13; previously mis-filed under dpma_branding_section).
		add_settings_field(
			'dpma_pdf_org_legal_name',
			__( 'Organisation Legal Name', 'dantian-policy-management' ),
			array( $this, 'render_text_field' ),
			'dpma-settings',
			'dpma_pdf_org_section',
			array(
				'label_for'   => 'dpma_pdf_org_legal_name',
				'option'      => 'dpma_pdf_org_legal_name',
				'description' => __( 'Full legal name used in PDF footers and cover pages (e.g. "Good Health Network Ltd"). May differ from the site/brand name.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_pdf_regulatory_id_label',
			__( 'Regulatory Identifier Label', 'dantian-policy-management' ),
			array( $this, 'render_text_field' ),
			'dpma-settings',
			'dpma_pdf_org_section',
			array(
				'label_for'   => 'dpma_pdf_regulatory_id_label',
				'option'      => 'dpma_pdf_regulatory_id_label',
				'description' => __( 'Label for your regulatory identifier (e.g. "RTO Code", "ABN", "NDIS Registration No."). Leave blank to hide.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_pdf_regulatory_id',
			__( 'Regulatory Identifier Value', 'dantian-policy-management' ),
			array( $this, 'render_text_field' ),
			'dpma-settings',
			'dpma_pdf_org_section',
			array(
				'label_for'   => 'dpma_pdf_regulatory_id',
				'option'      => 'dpma_pdf_regulatory_id',
				'description' => __( 'Your organisation\'s regulatory identifier code (e.g. "90123"). Also used as the org code in exported filenames.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_pdf_version_history_mode',
			__( 'Version History in PDF', 'dantian-policy-management' ),
			array( $this, 'render_version_history_mode_field' ),
			'dpma-settings',
			'dpma_pdf_section',
			array(
				'option'      => 'dpma_pdf_version_history_mode',
				'description' => __( 'Controls how much version history is included in the exported PDF.', 'dantian-policy-management' ),
			)
		);

		// Brand Colour Fields
		add_settings_field(
			'dpma_brand_colour_primary',
			__( 'Primary Brand Colour', 'dantian-policy-management' ),
			array( $this, 'render_colour_field' ),
			'dpma-settings',
			'dpma_branding_section',
			array(
				'label_for'   => 'dpma_brand_colour_primary',
				'option'      => 'dpma_brand_colour_primary',
				'description' => __( 'Main brand colour used for links, buttons, and accents on the frontend, in PDFs, and in email templates.', 'dantian-policy-management' ),
				'default'     => '#0073aa',
			)
		);

		add_settings_field(
			'dpma_brand_colour_secondary',
			__( 'Secondary Brand Colour', 'dantian-policy-management' ),
			array( $this, 'render_colour_field' ),
			'dpma-settings',
			'dpma_branding_section',
			array(
				'label_for'   => 'dpma_brand_colour_secondary',
				'option'      => 'dpma_brand_colour_secondary',
				'description' => __( 'Secondary colour used for hover states, headings, and darker accents. Should be a darker shade of the primary colour.', 'dantian-policy-management' ),
				'default'     => '#005a87',
			)
		);

		add_settings_field(
			'dpma_enable_dark_mode',
			__( 'Enable Dark Mode', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_branding_section',
			array(
				'option'      => 'dpma_enable_dark_mode',
				'description' => __( 'Off by default. When enabled, plugin frontend surfaces adapt to dark colour schemes on browsers reporting prefers-color-scheme: dark. Test thoroughly — some themes are not dark-mode-aware and may conflict with these overrides.', 'dantian-policy-management' ),
			)
		);

		// Uninstall Behaviour fields — two umbrella checkboxes replacing the
		// former five granular ones (consolidated 2026-06-15). All default OFF.
		// uninstall.php reads only these two; the retired granular flags are no
		// longer read, so a stored one cannot arm a deletion.
		add_settings_field(
			'dpma_uninstall_remove_data',
			__( 'Remove content & data on uninstall', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_uninstall_section',
			array(
				'option'      => 'dpma_uninstall_remove_data',
				'description' => __( 'Permanently delete all Documents, FAQs, audience lists, version snapshots, acknowledgement records, search/view/download logs, taxonomy terms, every user\'s per-user preferences and saved items, reminder history, queued and scheduled reminders, document owner assignments, and private uploaded files when the plugin is deleted. On a post type the plugin adopted rather than created, its posts stay but the plugin\'s meta on them and its kept change-text revisions are removed. Also DROPs the custom database tables — this destroys the acknowledgement evidence trail and cannot be undone. Leave OFF if you may reinstall.', 'dantian-policy-management' ),
			)
		);

		add_settings_field(
			'dpma_uninstall_remove_config',
			__( 'Remove configuration & capabilities on uninstall', 'dantian-policy-management' ),
			array( $this, 'render_checkbox_field' ),
			'dpma-settings',
			'dpma_uninstall_section',
			array(
				'option'      => 'dpma_uninstall_remove_config',
				'description' => __( 'Delete all plugin options, settings, brand colours, and scheduled events, and remove the Policy Auditor role and all plugin capabilities (dpma_*) from every WordPress role. Leave OFF if you want to retain configuration for a reinstall.', 'dantian-policy-management' ),
			)
		);
	}

	/**
	 * Sanitize callback for `dpma_enable_version_approval` — F-APPROVAL
	 * "mandatory owner": the workflow may only be switched ON when at least one
	 * approver role or document-owner assignment is configured.
	 *
	 * F08-02 — judged against the configuration the admin is SAVING. options.php
	 * sanitizes and writes the group's options in registration order, and this
	 * switch is registered after the approver-role and owner-assignment options,
	 * so get_option() already returns the value this save wrote (or kept) for
	 * each of them. A settings import writes the keys in file order, and the
	 * export lists the prerequisites first, so the stored value decides there
	 * too.
	 *
	 * @param mixed $value Submitted value.
	 * @return bool
	 */
	public function sanitize_enable_version_approval( $value ): bool {
		$enabled = rest_sanitize_boolean( $value );
		if ( ! $enabled ) {
			return false;
		}

		$approver_roles    = get_option( 'dpma_approver_roles', array() );
		$owner_assignments = get_option( 'dpma_document_owner_assignments', array() );

		if ( \Dpma\Meta_Fields::can_enable_version_approval( $approver_roles, $owner_assignments ) ) {
			return true;
		}

		// settings_errors() echoes the message unescaped, and this one carries a link,
		// so the translated format is escaped here and the link pieces are escaped below.
		// RF-1: point the admin at where the prerequisite is actually configured
		// (owner titles + assignments live on the User Management tab), not just
		// state the rule.
		add_settings_error(
			'dpma_enable_version_approval',
			'dpma_no_approver',
			sprintf(
				/* translators: %s: link to the User Management settings tab */
				esc_html__( 'Assign a document owner or tick a role under Roles whose changes skip approval before enabling version approval. Set an owner title and assign a user under %s.', 'dantian-policy-management' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=users' ) ) . '">' . esc_html__( 'Settings → User Management', 'dantian-policy-management' ) . '</a>'
			),
			'error'
		);
		return false;
	}
} // end trait Settings_Registration_Trait
