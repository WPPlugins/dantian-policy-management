<?php
/**
 * The options and transients this plugin writes, declared by name.
 *
 * Uninstall's configuration purge deletes what is listed here and nothing else:
 * an exact option name, or a row family whose names are built on a declared
 * prefix. A row that only shares the plugin's `dpma_` prefix is not this
 * plugin's to delete, so the bare prefix is never swept.
 *
 * Add a name here when code starts writing a new option or transient. A
 * written name built from a literal or a class constant is checked against this
 * list by UninstallDeletesOnlyDeclaredOptionsTest; a name built in a variable is
 * not, so declare its family prefix by hand.
 *
 * Pure data with no WordPress calls, so uninstall.php can load it without the
 * autoloader.
 *
 * @package Dpma
 * @since   1.0.0
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Declared option and transient inventory.
 */
final class Owned_Options {

	/**
	 * Option names the plugin writes or registers as settings.
	 *
	 * @var list<string>
	 */
	public const NAMES = array(
		'dpma_access_denied_login_message',
		'dpma_access_denied_login_title',
		'dpma_access_denied_restricted_message',
		'dpma_access_denied_restricted_title',
		'dpma_ack_default_period',
		'dpma_ack_invalidation_queue',
		'dpma_ack_invalidation_queue_lock',
		'dpma_ack_reminder_body',
		'dpma_ack_reminder_days',
		'dpma_ack_reminder_ledger',
		'dpma_ack_retention_days',
		'dpma_ack_schedules',
		'dpma_ack_sweep_marks',
		'dpma_analytics_cache_gen',
		'dpma_analytics_excluded_roles',
		'dpma_annual_compliance_date',
		'dpma_approval_auto_approve_owner',
		'dpma_approval_notify_email',
		'dpma_approval_token_expiry_days',
		'dpma_approver_eligible_roles',
		'dpma_approver_roles',
		'dpma_audience_health',
		'dpma_audience_health_cursor',
		'dpma_audience_max_users',
		'dpma_audience_truncations',
		'dpma_autoload_flags_v5',
		'dpma_brand_colour_primary',
		'dpma_brand_colour_secondary',
		'dpma_bulk_reminder_queue',
		'dpma_changelog_desc_visibility',
		'dpma_compliance_reminder_days',
		'dpma_compliance_reminder_queue',
		'dpma_comprehension_cooldown_hours',
		'dpma_comprehension_passing_pct',
		'dpma_comprehension_retry_limit',
		'dpma_comprehension_show_count',
		'dpma_cron_bootstrapped',
		'dpma_db_version',
		'dpma_default_ack_target_roles',
		'dpma_default_confidentiality_level',
		'dpma_default_faq_categories_created',
		'dpma_default_target_audience',
		'dpma_default_types_created',
		'dpma_deleted_accounts',
		'dpma_doctype_suggestion_roles',
		'dpma_document_category_tax',
		'dpma_document_cpt',
		'dpma_document_owner_assignments',
		'dpma_document_owner_roles',
		'dpma_document_tag_tax',
		'dpma_document_type_tax',
		'dpma_edit_suggestions_retention_days',
		'dpma_email_from_address',
		'dpma_email_from_name',
		'dpma_enable_ack_system',
		'dpma_enable_dark_mode',
		'dpma_enable_page_gating',
		'dpma_enable_pdf_download_tracking',
		'dpma_enable_regulatory_frameworks',
		'dpma_enable_review_alerts',
		'dpma_enable_search_logging',
		'dpma_enable_suggestions',
		'dpma_enable_version_approval',
		'dpma_enable_versioning',
		'dpma_enable_view_logging',
		'dpma_event_log_retention_days',
		'dpma_event_subjects_ready',
		'dpma_faq_category_tax',
		'dpma_faq_cpt',
		'dpma_faq_feedback_retention_days',
		'dpma_faq_feedback_store_ip',
		'dpma_frontend_document_meta_fields',
		'dpma_hide_documents_from_guests',
		'dpma_hub_cache_version',
		'dpma_hub_page',
		'dpma_jobs_aux_gc_cursor',
		'dpma_jobs_dir_gc_cursor',
		'dpma_jobs_gc_cursor',
		'dpma_jobs_origin_gc_cursor',
		'dpma_kpi_generation',
		'dpma_login_redirect_outstanding',
		'dpma_migrate_event_subjects_cursor',
		'dpma_owner_assignment_roles',
		'dpma_owner_attestation_enabled',
		'dpma_owner_attestation_require_separate_ack',
		'dpma_owner_attestation_signoff_roles',
		'dpma_page_gating_rules',
		'dpma_pdf_boilerplate',
		'dpma_pdf_cache_version',
		'dpma_pdf_cover_page',
		'dpma_pdf_downloads_retention_days',
		'dpma_pdf_footer_content',
		'dpma_pdf_header_content',
		'dpma_pdf_header_image',
		'dpma_pdf_org_legal_name',
		'dpma_pdf_regulatory_id',
		'dpma_pdf_regulatory_id_label',
		'dpma_pdf_version_history_mode',
		'dpma_pending_viewer_gen',
		'dpma_popular_exclude_ack_required',
		'dpma_portal_page_map',
		'dpma_portal_type_version',
		'dpma_privacy_hash_key',
		'dpma_private_root',
		'dpma_private_storage_verdict',
		'dpma_proxy_ack_enabled',
		'dpma_reack_trigger_level',
		'dpma_readtime_show_user_record',
		'dpma_readtime_telemetry_enabled',
		'dpma_record_ack_ip',
		'dpma_regulatory_framework_tax',
		'dpma_rest_allow_anonymous',
		'dpma_review_reminder_days',
		'dpma_review_reminder_queue',
		'dpma_rewrite_flush_needed',
		'dpma_rewrite_selfheal_throttle',
		'dpma_risk_cadence_matrix',
		'dpma_scheduled_bulk_reminders',
		'dpma_schema_built_for',
		'dpma_schema_retry_after',
		'dpma_search_cache_version',
		'dpma_search_did_you_mean',
		'dpma_search_excerpt_length',
		'dpma_search_fuzzy_match',
		'dpma_search_log_retention_days',
		'dpma_search_log_user_id',
		'dpma_search_suggest_from_log',
		'dpma_search_suggest_pool',
		'dpma_search_title_only',
		'dpma_seo_sitemaps_purged',
		'dpma_setup_complete',
		'dpma_setup_notice_dismissed',
		'dpma_show_view_counts',
		'dpma_sugg_viewer_gen',
		'dpma_tables_verified',
		'dpma_uninstall_remove_config',
		'dpma_uninstall_remove_data',
		'dpma_upgrade_lock',
		'dpma_version',
		'dpma_version_snapshot_limit',
		'dpma_view_log_retention_days',
		'dpma_view_log_user_id',
		'dpma_visibility_cache_version',
	);

	/**
	 * Option row families: every row whose name starts with one of these.
	 * Each names one family, never the bare plugin prefix.
	 *
	 * @var list<string>
	 */
	public const PREFIXES = array(
		'dpma_mutex_', // Atomic's lock rows (dpma_mutex_<md5 of the lock name>), taken through Option_Lock.
		'dpma_decide_', // A document's pending-entry claim (dpma_decide_{post}), an Option_Lock row held for the length of one decision.
		'dpma_job_', // Async job rows and their cancel and lease rows (dpma_job_{user}_{id}, dpma_job_cancel_{id}, dpma_job_lock_{id}).
		'dpma_bulk_reminder_queue_', // One row per queued reminder-mail job behind the dpma_bulk_reminder_queue index.
		'dpma_bulk_reminder_spill_', // Mail items and erasures parked for the next mail-queue drain while its lock is out of reach (S38-04).
		'dpma_wizard_page_', // Page IDs the setup wizard created, one row per page.
		'dpma_email_subject_', // Email subject lines, one row per template.
	);

	/**
	 * Transient names the plugin sets.
	 *
	 * @var list<string>
	 */
	public const TRANSIENTS = array(
		'dpma_ack_overview_rows',
		'dpma_ack_required_doc_ids',
		'dpma_activation_redirect',
		'dpma_frontend_queue_url',
		'dpma_outstanding_user_count',
		'dpma_overdue_doc_count',
		'dpma_overview_kpi_v1',
		'dpma_pending_suggestion_count',
		'dpma_pending_version_count',
		'dpma_retired_doc_ids',
	);

	/**
	 * Transient families: every transient (and site transient) whose name
	 * starts with one of these. Most carry a user, document or cache-key
	 * suffix; `dpma_fc_` is a version-info cache a self-hosted build may have
	 * left behind.
	 *
	 * @var list<string>
	 */
	public const TRANSIENT_PREFIXES = array(
		'dpma_ack_agg_',
		'dpma_ack_report_',
		'dpma_analytics_',
		'dpma_bulk_reminder_cap_',
		'dpma_campaign_blast_',
		'dpma_change_held_',
		'dpma_clone_campaign_', // Campaign clone replay window (dpma_clone_campaign_{user}_{term}), an Atomic counter.
		'dpma_compq_atmpt_',
		'dpma_fb_cap_', // Anonymous FAQ feedback hourly ceiling (dpma_fb_cap_{faq}), an Atomic counter.
		'dpma_fc_',
		'dpma_file_import_error_',
		'dpma_file_import_preview_',
		'dpma_file_import_result_',
		'dpma_hold_conflict_',
		'dpma_hub_map_',
		'dpma_hub_popular_v',
		'dpma_kb_buckets_',
		'dpma_owner_locked_',
		'dpma_pc_',
		'dpma_pending_owner_count_',
		'dpma_pending_viewer_count_',
		'dpma_plural_',
		'dpma_portal_docs_',
		'dpma_rl_',
		'dpma_schedule_held_',
		'dpma_sugg_rl_',
		'dpma_sugg_viewer_count_',
		'dpma_suggestion_applied_',
		'dpma_visible_docs_v',
	);
}
