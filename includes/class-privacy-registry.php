<?php
/**
 * Personal-data store registry.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/*
 * The one declaration of every place this plugin keeps data about a person.
 * The exporter and eraser (class-privacy.php), uninstall.php and the suggested
 * privacy-policy text are all derived from STORES, so a store is covered at
 * every point the moment it is declared here, and a store that is written but
 * not declared fails the inventory test.
 *
 * Pure data plus pure functions: nothing runs at load and no constant refers to
 * another plugin class, so the standalone uninstall.php can require this file.
 *
 * Entry shape (every key a literal):
 *
 *   'owner'        'free'.
 *   'kind'         table | user_meta | user_meta_prefix | post_meta | option |
 *                  option_prefix (one option row per entry, named by a key
 *                  prefix) | transient | cookie | browser | upload_dir |
 *                  egress (data leaving the site; disclosure only).
 *   'key'          Table suffix, meta key, key prefix, option name or folder.
 *   'per_site'     For kind user_meta, optional: true when the value only means
 *                  something on one site of a network, so each site keeps its own
 *                  row. 'key' is then the base key: read and write it through
 *                  user_meta_key(), which puts the site's table prefix in front.
 *   'related_keys' Further keys written with the same lifecycle (optional).
 *   'events'       Cron hooks whose queued single events belong to the store
 *                  (optional): uninstall unschedules them with wp_unschedule_hook()
 *                  when it removes the store (each must be in
 *                  Cron::SINGLE_EVENT_HOOKS).
 *   'subject'      How a row/entry names a person:
 *                  table:     ['column' => 'user_id', 'actor_columns' => [...]]
 *                  post_meta: ['fields' => [...], 'shape' => 'list'|'single'|'id_list',
 *                              'names' => [field => [cached name fields]]]
 *                             (a field is a key or a dotted path into a
 *                             nested array: 'decision.by')
 *                             or ['post_author' => true]: the key marks posts
 *                             whose author is the person (handler stores)
 *                  user_meta / user_meta_prefix: ['user_meta' => true] (the
 *                             user the row belongs to is the person)
 *                  option:    ['key_parser' => '<parser id>'] (reads the person
 *                             from each entry's key; 'none' = the key names no
 *                             one, so the store has no generic export and its
 *                             own eraser removes the person from its values)
 *                             or ['value_ids' => true]: the option's values are
 *                             user IDs, exported from the option and scrubbed
 *                             when the account is deleted
 *                  option_prefix: ['key_parser' => '<parser id>'] (reads the
 *                  person from the row name)
 *                  array(): the generic engine reads no per-person subject from
 *                             the entry. Either the store holds nothing a request
 *                             could find (a cache, counter or egress record:
 *                             export and erase 'none'), or its own 'handler'
 *                             finds the data
 *                  A subject shape the engine does not read is ignored.
 *   'export'       generic | handler | none.
 *   'erase'        delete | anonymise | retain | handler | none.
 *   'erases_as'    What a handler eraser does (anonymise | delete), for the
 *                  policy text.
 *   'anonymise'    Table column => replacement (0 or null) for erase=anonymise:
 *                  the columns that name the person on their own rows.
 *   'free_text'    Field/column => 'blank' | 'keep': free text written by, or
 *                  about, the person on a row or entry they are removed from
 *                  while the row or entry is kept — their own anonymised rows,
 *                  post-meta entries naming them, and rows naming them in an
 *                  actor column. 'blank' clears it with their ID; 'keep' is a
 *                  deliberate audit-trail decision, which the store's eraser
 *                  message and disclosure state.
 *   'retain_why'   Reason id for erase=retain (eraser message and policy text).
 *   'columns'      Exported columns (tables with export=generic).
 *   'exclude_columns' Column => reason, for every column of a generically
 *                  exported table that is not exported. Together with
 *                  'columns' it must name every column of the table's CREATE
 *                  TABLE (Activator::create_tables()); a unit test fails on a
 *                  column that is neither, so a column added later is either
 *                  handed to the person or excluded on purpose.
 *   'order'        Time column a table export is ordered by (tables).
 *   'uninstall'    tables | content | options | bounded | always (working
 *                  data removed on every uninstall, whatever the opt-ins) |
 *                  none.
 *   'retention'    ['option' => …] | ['ttl' => seconds] | ['purge' => …] |
 *                  ['indefinite' => reason id].
 *   'window_setting' For a `purge` retention whose window is a setting (days): the
 *                  option that holds it. Disclosed as "deleted after N days", so a
 *                  unit test requires the daily registry sweep to enforce the store,
 *                  as it does for an `option` retention.
 *   'readme_term'  The lead phrase of the store's disclosure ("Term: …"),
 *                  which the generated readme Privacy section shows in bold
 *                  (tools/readme-privacy/).
 *   'legacy'       true = no current writer; export/erase/uninstall only.
 *   'collected_when' The boolean setting that switches collection on (the
 *                  store is written only while it is on); the disclosure
 *                  names it.
 *   'capture_switches' Option => ['setting' => the setting's label as the settings
 *                  screen shows it, 'default' => 'off'] for each setting that
 *                  switches on recording a person's identity, an IP address or
 *                  downloads in the store. The generated readme lists them, so a
 *                  switch cannot go undisclosed; a store with an `ip_address`
 *                  column must declare one.
 *   'anonymous_rows' true = the store can hold rows written without a user ID (a
 *                  logged-out visitor, or an identity setting that is off). An
 *                  export or erasure request finds rows by user ID, so those
 *                  rows cannot be reached by one and wait for the retention
 *                  window; disclosure() adds the one shared sentence saying so.
 *   'egress'       For kind egress (D-07): ['recipient' => who receives it,
 *                  'data' => [data class ids sent], 'trigger' => what sends it,
 *                  'setting' => the setting or filter that controls it]. A unit
 *                  test requires all four and checks the disclosure names the
 *                  control and each kind of data.
 *   'links'        For kind egress, optional: the published terms of the
 *                  services a store reaches, ['services' => [service name =>
 *                  ['privacy' => privacy-policy URL, 'terms' => terms-of-service
 *                  URL]]], each listed by name in the suggested policy text and
 *                  the generated readme.
 *
 * The update channel's store (updater/, self-hosted build only) is not in
 * STORES: it is a data function there, with its own `owner`, `label` and
 * `disclosure` strings and one recipient's ['privacy' => …, 'terms' => …] as its
 * `links`, rendered by tools/readme-privacy and disclosed in its own Policy Guide
 * section.
 */

/**
 * Personal-data store registry.
 */
final class Privacy_Registry {

	// --- Keys shared by the writers and the registry ----------------------

	public const META_CHANGELOG                  = 'dpma_changelog';
	public const META_PENDING_VERSION_WORKFLOW   = '_dpma_pending_version';
	public const META_PENDING_VERSION_SCHEDULED  = 'dpma_pending_version';
	public const META_REVIEW_OUTCOME             = '_dpma_last_review_outcome';
	public const META_KEPT_REVIEW_TEXT           = '_dpma_kept_review_text';
	public const META_PENDING_SUGGESTION         = '_dpma_pending_suggestion';
	public const META_PENDING_SUGGESTION_NOTE    = '_dpma_pending_suggestion_note';
	public const META_PENDING_SUGGESTION_ID      = '_dpma_pending_suggestion_id';
	public const META_PENDING_APPLY              = '_dpma_pending_apply';
	public const OPTION_OWNER_ASSIGNMENTS        = 'dpma_document_owner_assignments';
	public const META_OWNER_ATTESTATIONS         = '_dpma_owner_attestations';
	public const META_USER_LIST_MEMBERS          = 'dpma_user_list_members';
	public const USER_META_BOOKMARKS             = 'dpma_bookmarked_documents';
	public const USER_META_SAVED_SEARCHES        = 'dpma_saved_searches';
	public const USER_META_REMINDER_OPTOUT       = '_dpma_ack_reminder_optout';
	public const USER_META_DISMISSED_NOTICE_PREFIX = 'dpma_dismissed_notice_';
	public const USER_META_REDIRECT_NOTICE         = 'dpma_redirect_notice';
	public const USER_META_COMPQ_ATTEMPTS_PREFIX   = '_dpma_compq_attempts_';
	public const OPTION_REMINDER_LEDGER          = 'dpma_ack_reminder_ledger';
	public const OPTION_COMPLIANCE_QUEUE         = 'dpma_compliance_reminder_queue';
	public const OPTION_BULK_REMINDER_QUEUE      = 'dpma_bulk_reminder_queue';
	// RA-F-S1-03 — each queued job (or fixed-size chunk of one) is its own row,
	// `dpma_bulk_reminder_queue_{row id}`; the option above is their small index.
	public const OPTION_BULK_REMINDER_QUEUE_ROW_PREFIX = 'dpma_bulk_reminder_queue_';
	// S38-04 — items of any kind, and erasures, parked while the queue lock is out of
	// reach: `dpma_bulk_reminder_spill_{uuid}`. Outside the prefix above: a row there that
	// the index does not name is an orphan, and these are still owed.
	public const OPTION_BULK_REMINDER_SPILL_PREFIX = 'dpma_bulk_reminder_spill_';
	public const OPTION_SCHEDULED_REMINDERS      = 'dpma_scheduled_bulk_reminders';
	// F-S20-05 — the cron event that releases a scheduled batch (args: the schedule
	// id). Named here because uninstall.php loads this file, and Cron::SINGLE_EVENT_HOOKS
	// reads it, without an autoloader; Bulk_Reminder_Queue::SCHEDULED_HOOK is its alias.
	public const EVENT_SCHEDULED_BULK_REMINDER   = 'dpma_send_scheduled_bulk_reminder';
	public const OPTION_EMAIL_FROM_ADDRESS       = 'dpma_email_from_address';
	public const OPTION_DELETED_ACCOUNTS         = 'dpma_deleted_accounts';
	// PV-F-S41-01 — the secret the deleted-account index is keyed with. A secret,
	// not personal data: it names nobody and is never exported.
	public const OPTION_PRIVACY_HASH_KEY         = 'dpma_privacy_hash_key';
	public const OPTION_SEARCH_SUGGEST_POOL      = 'dpma_search_suggest_pool';

	/**
	 * Longest the stored "Did you mean" pool is served before it is rebuilt: 8
	 * days, a day longer than the weekly search-log event that precomputes it. A
	 * literal, not 8 * DAY_IN_SECONDS: this file is also loaded by uninstall.php and
	 * the readme generator, where that constant need not exist.
	 */
	public const SEARCH_SUGGEST_POOL_MAX_AGE = 691200;

	/**
	 * Most address entries the deleted-account index keeps (one per email
	 * address, however many accounts it had); recording one more drops the
	 * oldest entry (PV-F-S32-01).
	 */
	public const DELETED_ACCOUNTS_MAX = 10000;

	/**
	 * Most former user IDs kept under one address hash in the deleted-account
	 * index; past it the oldest are dropped.
	 */
	public const DELETED_ACCOUNT_IDS_MAX = 20;

	/**
	 * Event-log `context` keys that hold a WordPress user ID — the only
	 * identity keys a writer may use. The `user_id` column is the actor.
	 *
	 * @var string[]
	 */
	public const EVENT_IDENTITY_KEYS = array( 'subject_user_id', 'approved_by', 'rejected_by', 'author' );

	/**
	 * Identity keys older rows carry. Read by the eraser and exporter; not for
	 * new writes.
	 *
	 * @var string[]
	 */
	public const EVENT_LEGACY_IDENTITY_KEYS = array( 'actor_user_id', 'acting_user_id', 'user_id' );

	/**
	 * The service behind each host FAQ_Answer_Html allows FAQ answers to embed
	 * by default (the `dpma_faq_allowed_iframe_hosts` filter's default list), for
	 * the embed disclosure. A unit test fails when the two lists differ.
	 *
	 * @var array<string, string> host => service name.
	 */
	public const EMBED_PROVIDERS = array(
		'youtube.com'              => 'YouTube',
		'youtube-nocookie.com'     => 'YouTube',
		'youtu.be'                 => 'YouTube',
		'vimeo.com'                => 'Vimeo',
		'player.vimeo.com'         => 'Vimeo',
		'docs.google.com'          => 'Google Docs',
		'drive.google.com'         => 'Google Drive',
		'calendar.google.com'      => 'Google Calendar',
		'forms.office.com'         => 'Microsoft Forms',
		'sway.office.com'          => 'Microsoft Sway',
		'sway.com'                 => 'Microsoft Sway',
		'view.officeapps.live.com' => 'Microsoft Office Online',
		'termageddon.com'          => 'Termageddon',
		'loom.com'                 => 'Loom',
		'www.canva.com'            => 'Canva',
		'slideshare.net'           => 'SlideShare',
		'spotify.com'              => 'Spotify',
		'soundcloud.com'           => 'SoundCloud',
	);

	/**
	 * Each embed service's published privacy policy and terms (one row per
	 * distinct EMBED_PROVIDERS service), for the embed disclosure. A unit test
	 * fails when a service has no row.
	 *
	 * @var array<string, array{privacy: string, terms: string}> service name => URLs.
	 */
	public const EMBED_SERVICE_LINKS = array(
		'YouTube'                 => array(
			'privacy' => 'https://policies.google.com/privacy',
			'terms'   => 'https://www.youtube.com/t/terms',
		),
		'Vimeo'                   => array(
			'privacy' => 'https://vimeo.com/privacy',
			'terms'   => 'https://vimeo.com/terms',
		),
		'Google Docs'             => array(
			'privacy' => 'https://policies.google.com/privacy',
			'terms'   => 'https://policies.google.com/terms',
		),
		'Google Drive'            => array(
			'privacy' => 'https://policies.google.com/privacy',
			'terms'   => 'https://policies.google.com/terms',
		),
		'Google Calendar'         => array(
			'privacy' => 'https://policies.google.com/privacy',
			'terms'   => 'https://policies.google.com/terms',
		),
		'Microsoft Forms'         => array(
			'privacy' => 'https://privacy.microsoft.com/privacystatement',
			'terms'   => 'https://www.microsoft.com/servicesagreement',
		),
		'Microsoft Sway'          => array(
			'privacy' => 'https://privacy.microsoft.com/privacystatement',
			'terms'   => 'https://www.microsoft.com/servicesagreement',
		),
		'Microsoft Office Online' => array(
			'privacy' => 'https://privacy.microsoft.com/privacystatement',
			'terms'   => 'https://www.microsoft.com/servicesagreement',
		),
		'Termageddon'             => array(
			'privacy' => 'https://termageddon.com/privacy-policy/',
			'terms'   => 'https://termageddon.com/terms-conditions/',
		),
		'Loom'                    => array(
			'privacy' => 'https://www.atlassian.com/legal/privacy-policy',
			'terms'   => 'https://www.atlassian.com/legal/atlassian-customer-agreement',
		),
		'Canva'                   => array(
			'privacy' => 'https://www.canva.com/policies/privacy-policy/',
			'terms'   => 'https://www.canva.com/policies/terms-of-use/',
		),
		'SlideShare'              => array(
			'privacy' => 'https://www.slideshare.net/privacy',
			'terms'   => 'https://www.slideshare.net/terms',
		),
		'Spotify'                 => array(
			'privacy' => 'https://www.spotify.com/legal/privacy-policy/',
			'terms'   => 'https://www.spotify.com/legal/end-user-agreement/',
		),
		'SoundCloud'              => array(
			'privacy' => 'https://soundcloud.com/pages/privacy',
			'terms'   => 'https://soundcloud.com/terms-of-use',
		),
	);

	/**
	 * Keys the plugin writes that hold no data about a person, with the reason.
	 * The inventory test requires every written key to be a store or listed here.
	 *
	 * @var array<string, string>
	 */
	public const NON_PERSONAL_KEYS = array(
		// Post meta: document and FAQ settings and state.
		'_dpma_faq_source_document_id'    => 'FAQ to source-document link (a post ID).',
		// S41-01: the refresh event names the one stale aggregate it rebuilds.
		'dpma_refresh_kpis'               => 'Cron event argument: the name of a whole-library aggregate cache (a transient key).',
		// D-4: async job GC position (an option_id).
		'dpma_jobs_gc_cursor'             => 'GC sweep position (an option row id).',
		'dpma_jobs_dir_gc_cursor'         => 'GC sweep position over background-job work folders (a folder name).',
		'dpma_jobs_aux_gc_cursor'         => 'GC sweep position over background-job lease and cancel rows (an option row id).',
		'dpma_jobs_origin_gc_cursor'      => 'GC sweep position over background-job replay stamps (a post meta row id).',
		'_dpma_import_extraction_method'  => 'How an imported file was read.',
		// F-S4-11: the no-JS page-gating add/delete handlers write the rules option directly.
		'dpma_page_gating_rules'          => 'Page gating rules (page and document post IDs).',
		// PV-F-S41-01: random per-site key for the deleted-account index (an HMAC secret).
		'dpma_privacy_hash_key'           => 'Random secret that keys the deleted-account index. It holds no data about a person and is never exported or logged; it is removed with the plugin configuration, and may outlive the index when only the content is removed, which is harmless.',
		// F-S1-18: the option is stored in its id-carrying shape.
		'dpma_ack_schedules'              => 'Acknowledgement expiry schedule definitions (names and MM-DD dates); a site setting.',
		'_dpma_import_session'            => 'Import batch token.',
		'_dpma_job_origin'                => 'Background import job and file position that created a draft. Removed when the job is cleaned up.',
		'_dpma_imported_filename'         => 'Name of the imported file.',
		'_dpma_imported_pdf_path'         => 'Private-storage location of an imported PDF (a document file, not data about a person).',
		'_dpma_pending_notify_owed'       => 'Flag: an approval notice is owed.',
		'_dpma_pending_token'             => 'Hash of the one-time approval link token.',
		'_dpma_pending_token_expiry'      => 'Expiry time of the approval link.',
		'_dpma_went_live'                 => 'Flag: the document has been published.',
		'dpma_comprehension_enabled'      => 'Document setting.',
		'dpma_comprehension_passing_pct'  => 'Document setting.',
		'dpma_comprehension_show_count'   => 'Document setting.',
		'dpma_comprehension_pool'         => 'Question pool for a document.',
		'_dpma_comprehension_removed_ids' => 'Recently removed quiz question IDs with the time removed (not data about a person); expires after 7 days.',
		'_dpma_related_documents'         => 'Related-document post IDs.',
		'_dpma_shortcode_config_warnings' => 'Shortcode configuration warnings for a page.',
		'dpma_ack_custom_text'            => 'Document setting.',
		'dpma_ack_intro_text'             => 'Document setting.',
		'dpma_ack_required'               => 'Document setting.',
		'dpma_ack_invalidated_at'         => 'Time a new version reset acknowledgements.',
		'dpma_ack_target_roles'           => 'Roles (not people) a document targets.',
		'dpma_audience'                   => 'Roles (not people) allowed to view.',
		'dpma_confidentiality'            => 'Document setting.',
		'dpma_current_version'            => 'Version label.',
		'dpma_document_owner'             => 'Owner role slug; the person is resolved through the owner assignments setting.',
		'dpma_document_status'            => 'Document setting.',
		'dpma_effective_from'             => 'Document date.',
		'dpma_faq_helpful_count'          => 'Aggregate count.',
		'dpma_faq_not_helpful_count'      => 'Aggregate count.',
		'dpma_faq_order'                  => 'Display order.',
		'dpma_next_review_date'           => 'Document date.',
		'dpma_review_cycle'               => 'Document setting.',
		'dpma_risk_rating'                => 'Document setting.',
		'dpma_superseded_by'              => 'Post ID of the newer document.',
		'dpma_superseded_date'            => 'Document date.',
		'_dpma_view_count'                => 'Aggregate count.',
		// Term meta (PV-P-S28-01): settings on a taxonomy term, which is organisation reference data.
		'dpma_campaign_due_date'          => 'Due date of an acknowledgement campaign (a term setting).',
		'dpma_campaign_archived'          => 'Flag: the acknowledgement campaign is archived.',
		'_dpma_hub_tab_hidden'            => 'Flag: a document type is hidden from the hub tabs.',
		'_dpma_docs_type'                 => 'Flag: a document type is listed as documentation on the portal.',
		'dpma_portal_order'               => 'Display order of a portal term (a number).',
		// Options: settings, caches, flags and bookkeeping.
		'dpma_ack_default_period'                => 'Setting.',
		'dpma_ack_invalidation_queue'            => 'Queue keyed by document ID. Each job holds a resume cursor, the user ID of the last person mailed, only until the job drains (normally minutes); it records batch progress, not anything about that person.',
		'dpma_ack_sweep_marks'                   => 'Timestamps (sweep name to unix time) of the last reminder sweeps; no personal data.',
		'dpma_autoload_flags_v5'                 => 'Setup flag: the hot options are seeded.',
		'dpma_cron_bootstrapped'                 => 'Scheduler self-heal timestamp.',
		'dpma_db_version'                        => 'Schema version.',
		'dpma_kpi_generation'                    => 'Cache generation token (a random string that marks the cached compliance counts stale; no personal data).',
		'dpma_default_ack_target_roles'          => 'Setting (roles).',
		'dpma_default_faq_categories_created'    => 'Setup flag.',
		'dpma_default_target_audience'           => 'Setting (roles).',
		'dpma_default_types_created'             => 'Setup flag.',
		'dpma_doctype_suggestion_roles'          => 'Setting (roles).',
		'dpma_email_from_name'                   => 'Setting: the sender name on plugin email (the site name by default).',
		'dpma_enable_ack_system'                 => 'Setting.',
		'dpma_enable_page_gating'                => 'Setting.',
		'dpma_enable_suggestions'                => 'Setting.',
		'dpma_enable_versioning'                 => 'Setting.',
		'dpma_hub_page'                          => 'Page ID.',
		// F-S38-04: the event-log subject-index backfill (event ids, no people).
		'dpma_event_subjects_ready'              => 'Migration flag (a timestamp).',
		'dpma_migrate_event_subjects_cursor'     => 'Migration cursor (an event log id).',
		'dpma_audience_health'                   => 'Result of the daily audience-storage check: counts, post ids and role keys, no people.',
		'dpma_audience_health_cursor'            => 'Cursor and tallies of the audience-storage parity check (post ids and counts).',
		'dpma_portal_type_version'               => 'Cache version counter.',
		'dpma_review_reminder_queue'             => 'Queue keyed by document ID, not by person.',
		'dpma_rewrite_flush_needed'              => 'Flag.',
		'dpma_search_cache_version'              => 'Cache version counter.',
		'dpma_setup_complete'                    => 'Setup flag.',
		'dpma_setup_notice_dismissed'            => 'Site-wide notice flag.',
		'dpma_version'                           => 'Installed version.',
		'dpma_wizard_page_'                      => 'Page IDs the setup wizard created.',
		// F-0: where the private folder is, and what the web server last answered. A server path and a yes/no, no people.
		'dpma_private_root'                      => 'Location of the private folder outside the web root.',
		'dpma_private_storage_verdict'           => 'Whether the web server served the uploads folder when last tested.',
		'dpma_visibility_cache_version'          => 'Cache version counter.',
		'dpma_audience_max_users'                => 'Setting.',
		'dpma_audience_truncations'              => 'Documents whose audience exceeded the audience size limit (document post IDs and the limit); no user data.',
		'dpma_hub_cache_version'                 => 'Cache version counter.',
		'dpma_pdf_cache_version'                 => 'Cache version counter.',
		'dpma_analytics_cache_gen'               => 'Cache generation counter.',
		'dpma_pending_viewer_gen'                => 'Cache generation counter.',
		'dpma_pending_viewer_count_'             => 'Cached count of the pending changes one user may review (their user ID is in the name; the value is a number and the cache generation it was counted under), kept 5 minutes.',
		'dpma_pending_owner_count_'              => 'Cached count of the pending changes awaiting one document owner (their user ID is in the name; the value is a number and the cache generation it was counted under), kept 5 minutes.',
		'dpma_sugg_viewer_gen'                   => 'Cache generation counter.',
		'dpma_sugg_viewer_count_'                => 'Cached count of the pending edit suggestions one user may review (their user ID is in the name; the value is a number and the cache generation it was counted under), kept 5 minutes.',
		'dpma_portal_page_map'                   => 'Page IDs.',
		'dpma_rewrite_selfheal_throttle'         => 'Timestamp.',
		'dpma_schema_built_for'                 => 'Schema version the tables and capabilities were last built for.',
		'dpma_schema_retry_after'                => 'Timestamp.',
		'dpma_tables_verified'                   => 'Schema version and the names of the plugin database tables seen to exist; no personal data.',
		// Settings saved through the Settings API (register_setting()): site
		// configuration — flags, numbers, role slugs, labels and templates. The
		// two settings that name a person are registry stores.
		'dpma_document_cpt'                      => 'Setting (a post type slug).',
		'dpma_faq_cpt'                           => 'Setting (a post type slug).',
		'dpma_document_type_tax'                 => 'Setting (a taxonomy slug).',
		'dpma_document_category_tax'             => 'Setting (a taxonomy slug).',
		'dpma_document_tag_tax'                  => 'Setting (a taxonomy slug).',
		'dpma_version_snapshot_limit'            => 'Setting.',
		'dpma_changelog_desc_visibility'         => 'Setting.',
		'dpma_enable_version_approval'           => 'Setting.',
		'dpma_approval_auto_approve_owner'       => 'Setting.',
		'dpma_approval_notify_email'             => 'Setting (on/off; not an address).',
		'dpma_approval_token_expiry_days'        => 'Setting.',
		'dpma_enable_search_logging'             => 'Setting.',
		'dpma_show_view_counts'                  => 'Setting.',
		'dpma_frontend_document_meta_fields'     => 'Setting (which document fields to show).',
		'dpma_popular_exclude_ack_required'      => 'Setting.',
		'dpma_default_confidentiality_level'     => 'Setting.',
		'dpma_reack_trigger_level'               => 'Setting.',
		'dpma_risk_cadence_matrix'               => 'Setting.',
		'dpma_ack_reminder_days'                 => 'Setting.',
		'dpma_ack_reminder_body'                 => 'Setting (an email template).',
		'dpma_comprehension_retry_limit'         => 'Setting.',
		'dpma_comprehension_cooldown_hours'      => 'Setting.',
		'dpma_proxy_ack_enabled'                 => 'Setting.',
		'dpma_login_redirect_outstanding'         => 'Setting.',
		'dpma_record_ack_ip'                     => 'Setting.',
		'dpma_readtime_telemetry_enabled'        => 'Setting.',
		'dpma_readtime_show_user_record'         => 'Setting.',
		'dpma_annual_compliance_date'            => 'Setting (an MM-DD date).',
		'dpma_compliance_reminder_days'          => 'Setting.',
		'dpma_owner_attestation_enabled'         => 'Setting.',
		'dpma_owner_attestation_signoff_roles'   => 'Setting (roles).',
		'dpma_owner_attestation_require_separate_ack' => 'Setting.',
		'dpma_search_excerpt_length'             => 'Setting.',
		'dpma_search_title_only'                 => 'Setting.',
		'dpma_search_fuzzy_match'                => 'Setting.',
		'dpma_search_did_you_mean'               => 'Setting.',
		'dpma_search_suggest_from_log'           => 'Setting.',
		'dpma_hide_documents_from_guests'        => 'Setting.',
		'dpma_seo_sitemaps_purged'               => 'Marker: which SEO plugins\' cached sitemaps were purged.',
		'dpma_enable_regulatory_frameworks'      => 'Setting.',
		'dpma_analytics_excluded_roles'          => 'Setting (roles).',
		'dpma_search_log_retention_days'         => 'Setting.',
		'dpma_view_log_retention_days'           => 'Setting.',
		'dpma_ack_retention_days'                => 'Setting.',
		'dpma_edit_suggestions_retention_days'   => 'Setting.',
		'dpma_faq_feedback_retention_days'       => 'Setting.',
		'dpma_pdf_downloads_retention_days'      => 'Setting.',
		'dpma_event_log_retention_days'          => 'Setting.',
		'dpma_view_log_user_id'                  => 'Setting.',
		'dpma_enable_view_logging'               => 'Setting.',
		'dpma_search_log_user_id'                => 'Setting.',
		'dpma_faq_feedback_store_ip'             => 'Setting.',
		'dpma_enable_pdf_download_tracking'      => 'Setting.',
		'dpma_document_owner_roles'              => 'Setting (owner role definitions; the people are in the owner assignments store).',
		'dpma_owner_assignment_roles'            => 'Setting (roles).',
		'dpma_enable_review_alerts'              => 'Setting.',
		'dpma_review_reminder_days'              => 'Setting.',
		'dpma_approver_roles'                    => 'Setting (roles).',
		'dpma_approver_eligible_roles'           => 'Setting (roles).',
		'dpma_rest_allow_anonymous'              => 'Setting.',
		'dpma_access_denied_login_title'         => 'Setting (a message shown to visitors).',
		'dpma_access_denied_login_message'       => 'Setting (a message shown to visitors).',
		'dpma_access_denied_restricted_title'    => 'Setting (a message shown to visitors).',
		'dpma_access_denied_restricted_message'  => 'Setting (a message shown to visitors).',
		'dpma_pdf_header_content'                => 'Setting (PDF template text).',
		'dpma_pdf_footer_content'                => 'Setting (PDF template text).',
		'dpma_pdf_header_image'                  => 'Setting (an attachment ID).',
		'dpma_pdf_boilerplate'                   => 'Setting (PDF template text).',
		'dpma_pdf_cover_page'                    => 'Setting.',
		'dpma_pdf_org_legal_name'                => 'Setting (the organisation\'s name).',
		'dpma_pdf_regulatory_id_label'           => 'Setting (the organisation\'s registration label).',
		'dpma_pdf_regulatory_id'                 => 'Setting (the organisation\'s registration number).',
		'dpma_pdf_version_history_mode'          => 'Setting.',
		'dpma_brand_colour_primary'              => 'Setting.',
		'dpma_brand_colour_secondary'            => 'Setting.',
		'dpma_enable_dark_mode'                  => 'Setting.',
		'dpma_uninstall_remove_data'             => 'Setting.',
		'dpma_uninstall_remove_config'           => 'Setting.',
		'dpma_email_subject_'                    => 'Setting (an email subject line per template).',
		// Transients: caches, counts and site-wide flags (F-S23-04). The ones
		// keyed by a user ID, or by an identity that can carry one (the visible-
		// document and knowledge-base caches), are registry stores.
		'dpma_activation_redirect'               => 'Post-activation redirect flag (30 seconds).',
		'dpma_frontend_queue_url'                => 'Cached URL of the page hosting the approvals queue.',
		'dpma_ack_required_doc_ids'              => 'Cached IDs of the documents that require acknowledgement.',
		'dpma_retired_doc_ids'                   => 'Cached IDs of the archived and superseded documents.',
		'dpma_ack_overview_rows'                 => 'Cached per-document acknowledgement totals for the Acknowledgements screen (counts, no user IDs).',
		'dpma_ack_agg_'                          => 'Cached acknowledgement counts for one document.',
		'dpma_pending_version_count'             => 'Cached count.',
		'dpma_pending_suggestion_count'          => 'Cached count.',
		'dpma_overdue_doc_count'                 => 'Cached count.',
		'dpma_outstanding_user_count'            => 'Cached count.',
		'dpma_hub_popular_v'                     => 'Cached popular-document list (document IDs and view counts).',
		'dpma_portal_docs_'                      => 'Cached portal document IDs per tag.',
		'dpma_plural_'                           => 'Cached plural-form table for a locale.',
		'dpma_pc_'                               => 'Cached PDF page count, keyed by a hash of the rendered document.',
		'dpma_analytics_'                        => 'Cached analytics aggregates (counts by role, document and query text; no user ID), kept 5 minutes (the role list for an hour).',
		// Cron events scheduled with arguments (keyed by hook): what each event
		// carries until it runs.
		self::EVENT_SCHEDULED_BULK_REMINDER      => 'Cron event argument: a schedule id. The recipients wait in the scheduled reminders store.',
		'dpma_apply_scheduled_version'           => 'Cron event argument: a document post ID.',
		'dpma_send_owed_approval_notice'         => 'Cron event argument: a document post ID.',
		'dpma_job_tick'                          => 'Cron event argument: a random background-job id.',
	);

	/**
	 * Fixed-key taxonomies the plugin registers or assigns terms in, with the
	 * reason their terms hold no data about a person. The inventory test
	 * requires every such taxonomy to be listed here. The configurable
	 * vocabulary taxonomies (document type, category and tag, FAQ category,
	 * regulatory framework) take their key from a setting and are classified
	 * in the test itself.
	 *
	 * @var array<string, string>
	 */
	public const NON_PERSONAL_TAXONOMIES = array(
		'dpma_audience_role' => 'Role slugs (not people) allowed to view a document or FAQ.',
		'dpma_ack_role'      => 'Role slugs (not people) a document asks to acknowledge it.',
		'dpma_ack_campaign'  => 'Acknowledgement campaign names (not people).',
	);

	/**
	 * Every store this plugin keeps.
	 *
	 * Order matters: WordPress runs erasers in registration order.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public const STORES = array(
		// --- Custom tables -------------------------------------------------
		'ack_rows'                 => array(
			'owner'        => 'free',
			'kind'         => 'table',
			'key'          => 'dpma_acknowledgements',
			// The Compliance Overview's 5-minute KPI cache lists acknowledgement
			// rows (with their user IDs); an erasure that changes these rows drops
			// it (dpma_personal_data_erased). The paged reports' sets
			// (Acknowledgements::report_set(), at most 10 minutes) hold the user IDs
			// of who has and has not acknowledged; an erasure, or an account
			// leaving the site, deletes them (Acknowledgements::drop_report_sets()).
			'related_keys' => array( 'dpma_overview_kpi_v1', 'dpma_ack_report_' ),
			'subject'      => array(
				'column'        => 'user_id',
				'actor_columns' => array( 'delegated_by' ),
			),
			// PV-ORCH-01 — the reason an administrator typed for a proxy acknowledgement
			// is blanked when either person is erased: the subject's own row, and the
			// rows the erased administrator acknowledged for others.
			'free_text'    => array( 'delegation_reason' => 'blank' ),
			'columns'      => 'id, document_id, version, acknowledged_at, expires_at, ip_address, custom_text, role_at_ack, ack_source, content_hash_at_ack, dwell_seconds, scroll_pct, comprehension_questions, comprehension_answers, comprehension_score, delegated_by, delegation_reason',
			'exclude_columns' => array(
				'user_id'               => 'The subject column: the export is already scoped to this person.',
				'record_integrity_hash' => 'The integrity seal over the record: a checksum, not information about the person.',
				'document_title'        => 'Printed as the Document field under the title rule; a document\'s name, not information about the person.',
			),
			'order'        => 'acknowledged_at',
			'export'       => 'generic',
			'erase'        => 'handler',
			'erases_as'    => 'anonymise',
			'uninstall'    => 'tables',
			'retention'    => array( 'option' => 'dpma_ack_retention_days' ),
			// PV-F-S58-01 — Acknowledgements::records_ack_ip() reads the option with a
			// `false` fallback, and the Activator seeds it false.
			'capture_switches' => array(
				'dpma_record_ack_ip' => array(
					'setting' => 'Record IP Address with Acknowledgements',
					'default' => 'off',
				),
			),
			'readme_term'  => 'Document acknowledgements',
			'legacy'       => false,
		),
		// Before edit_suggestions: it matches on the suggestion rows that store
		// then deletes. PV-F-S13-01 — the copy carries its suggestion's ID and
		// lives as long as that suggestion is pending: deciding the suggestion
		// clears it, and the daily retention sweep reaps a copy whose suggestion
		// is gone or decided (Edit_Suggestions::reap_staged_copies()).
		'pending_suggestion'       => array(
			'owner'        => 'free',
			'kind'         => 'post_meta',
			'key'          => self::META_PENDING_SUGGESTION,
			'related_keys' => array( self::META_PENDING_SUGGESTION_NOTE, self::META_PENDING_SUGGESTION_ID ),
			'subject'      => array( 'shape' => 'single' ),
			'export'       => 'none',
			'erase'        => 'handler',
			'erases_as'    => 'delete',
			'uninstall'    => 'content',
			'retention'    => array( 'purge' => 'suggestion_pending' ),
			'readme_term'  => 'Suggestion being applied (kept on the document)',
			'legacy'       => false,
		),
		// F-S6-01 — the editor-mode apply record (which suggestion, the reviewer, their
		// changelog entry, version type and review note), kept on the document so a
		// cache eviction cannot drop it. Edit_Suggestions::staged_apply_record() honours
		// it for one hour from staging; the daily sweep deletes a lapsed one, and it goes
		// with the staged copy (Edit_Suggestions::delete_staged_copy()). The record names
		// the reviewer, so an erasure request for that reviewer deletes it.
		'pending_apply'            => array(
			'owner'       => 'free',
			'kind'        => 'post_meta',
			'key'         => self::META_PENDING_APPLY,
			'subject'     => array( 'shape' => 'single' ),
			'export'      => 'none',
			'erase'       => 'handler',
			'erases_as'   => 'delete',
			'uninstall'   => 'content',
			'retention'   => array( 'purge' => 'staged_apply_lapse' ),
			'readme_term' => 'Applying a suggestion (kept on the document)',
			'legacy'      => false,
		),
		'edit_suggestions'         => array(
			'owner'       => 'free',
			'kind'        => 'table',
			'key'         => 'dpma_edit_suggestions',
			'subject'     => array(
				'column'        => 'user_id',
				'actor_columns' => array( 'reviewed_by' ),
			),
			// PV-F-S26-01 — the review written onto the row (its note and time) is
			// part of the suggester's record.
			'columns'     => 'id, document_id, suggested_content, suggestion_note, status, created_at, reviewed_at, review_note',
			'exclude_columns' => array(
				'user_id'     => 'The subject column: the export is already scoped to this person.',
				'reviewed_by' => 'The reviewer\'s user ID: another person. The export carries the review, not who wrote it.',
				'source_type' => 'Always the column\'s default, so it says nothing about the person.',
			),
			'order'       => 'created_at',
			'export'      => 'generic',
			'erase'       => 'delete',
			// The reviewer's note is the reviewer's own writing: erasing them clears
			// it, with their ID, on the suggestions they reviewed.
			'free_text'   => array( 'review_note' => 'blank' ),
			'uninstall'   => 'tables',
			'retention'   => array( 'option' => 'dpma_edit_suggestions_retention_days' ),
			'readme_term' => 'Edit suggestions',
			'legacy'      => false,
		),
		'faq_feedback'             => array(
			'owner'       => 'free',
			'kind'        => 'table',
			'key'         => 'dpma_faq_feedback',
			'subject'     => array( 'column' => 'user_id' ),
			'columns'     => 'id, faq_id, content_type, is_helpful, feedback_text, ip_address, created_at',
			'exclude_columns' => array(
				'user_id' => 'The subject column: the export is already scoped to this person.',
			),
			'order'       => 'created_at',
			'export'      => 'generic',
			'erase'       => 'delete',
			'uninstall'   => 'tables',
			'retention'   => array( 'option' => 'dpma_faq_feedback_retention_days' ),
			'capture_switches' => array(
				'dpma_faq_feedback_store_ip' => array(
					'setting' => 'Store FAQ Feedback IP Address',
					'default' => 'off',
				),
			),
			// PV-F-S35-01 — a logged-out visitor's vote has no user ID (and may hold an IP).
			'anonymous_rows' => true,
			'readme_term' => 'FAQ and document feedback',
			'legacy'      => false,
		),
		'pdf_downloads'            => array(
			'owner'       => 'free',
			'kind'        => 'table',
			'key'         => 'dpma_pdf_downloads',
			'subject'     => array( 'column' => 'user_id' ),
			'columns'     => 'id, post_id, user_role, downloaded_at',
			'exclude_columns' => array(
				'user_id' => 'The subject column: the export is already scoped to this person.',
			),
			'order'       => 'downloaded_at',
			'export'      => 'generic',
			'erase'       => 'delete',
			'uninstall'   => 'tables',
			'retention'   => array( 'option' => 'dpma_pdf_downloads_retention_days' ),
			// PV-F-S21-01 — no row is written while this is off.
			'collected_when' => 'dpma_enable_pdf_download_tracking',
			// PV-F-S58-01 — no download is recorded while the setting is off.
			'capture_switches' => array(
				'dpma_enable_pdf_download_tracking' => array(
					'setting' => 'Track PDF Downloads',
					'default' => 'off',
				),
			),
			'readme_term' => 'PDF downloads',
			'legacy'      => false,
		),
		'view_logs'                => array(
			'owner'        => 'free',
			'kind'         => 'table',
			'key'          => 'dpma_view_logs',
			'subject'      => array( 'column' => 'user_id' ),
			'columns'      => 'id, post_id, user_role, viewed_at',
			'exclude_columns' => array(
				'user_id' => 'The subject column: the export is already scoped to this person.',
			),
			'order'        => 'viewed_at',
			'export'       => 'generic',
			'erase'        => 'delete',
			'uninstall'    => 'tables',
			'retention'    => array( 'option' => 'dpma_view_log_retention_days' ),
			// PV-F-S18-02 — no row is written while view logging is off.
			'collected_when' => 'dpma_enable_view_logging',
			// PV-F-S58-01 — the user ID column is filled only while this is on.
			'capture_switches' => array(
				'dpma_view_log_user_id' => array(
					'setting' => 'Track View User Identity',
					'default' => 'off',
				),
			),
			// PV-F-S35-01 — role-only rows carry no user ID.
			'anonymous_rows' => true,
			'readme_term'  => 'Document view history',
			'legacy'       => false,
		),
		'search_logs'              => array(
			'owner'       => 'free',
			'kind'        => 'table',
			'key'         => 'dpma_search_logs',
			'subject'     => array( 'column' => 'user_id' ),
			'columns'     => 'id, query, user_role, result_count, searched_at',
			'exclude_columns' => array(
				'user_id' => 'The subject column: the export is already scoped to this person.',
			),
			'order'       => 'searched_at',
			'export'      => 'generic',
			// PRIV-22 — deleted, not anonymised: the query text is the personal
			// data, and an anonymised row would go on feeding other people's
			// search suggestions.
			'erase'       => 'delete',
			'uninstall'   => 'tables',
			'retention'   => array( 'option' => 'dpma_search_log_retention_days' ),
			// PV-F-S21-05 — no row is written while search logging is off, and a
			// new install starts with it off.
			'collected_when' => 'dpma_enable_search_logging',
			// PV-F-S58-01 — the user ID column is filled only while this is on.
			'capture_switches' => array(
				'dpma_search_log_user_id' => array(
					'setting' => 'Track Search User Identity',
					'default' => 'off',
				),
			),
			// PV-F-S35-01 — role-only rows carry no user ID.
			'anonymous_rows' => true,
			'readme_term' => 'Search queries',
			'legacy'      => false,
		),
		// The "Did you mean" candidate pool, kept so a host
		// without a persistent object cache does not re-aggregate 90 days of search
		// logs on every sparse search. A derived copy of the search-log store: the
		// queries searched at least the frequency floor (three) times, in one
		// non-autoloaded option, rebuilt by the weekly search-log event (or by a
		// one-off dpma_rebuild_search_suggest_pool event when a search finds none; a
		// visitor's request never aggregates the log). It is not
		// kept per person (no subject), so an erasure cannot target it; instead
		// every path that removes search-log rows (the eraser, the retention
		// purge, the log reset) announces dpma_personal_data_erased for
		// 'search_logs', and that rebuilds this option from the remaining rows in
		// the same request (REST_API::forget_search_suggestion_pool()).
		'search_suggestion_pool'   => array(
			'owner'       => 'free',
			'kind'        => 'option',
			'key'         => self::OPTION_SEARCH_SUGGEST_POOL,
			'subject'     => array(),
			'export'      => 'none',
			'erase'       => 'none',
			'uninstall'   => 'content',
			'retention'   => array( 'purge' => 'search_suggestion_pool' ),
			'readme_term' => 'Search suggestion list',
			'legacy'      => false,
		),
		'version_snapshots'        => array(
			'owner'       => 'free',
			'kind'        => 'table',
			'key'         => 'dpma_version_snapshots',
			'subject'     => array( 'column' => 'author' ),
			'columns'     => 'id, post_id, version, title, created_at',
			'exclude_columns' => array(
				'author'       => 'The subject column: the export is already scoped to this person.',
				'content'      => 'The document text at that version: document content, not information about the person.',
				'excerpt'      => 'The document excerpt at that version: document content, not information about the person.',
				'content_hash' => 'A checksum of the document content.',
				'note'         => 'A label the plugin writes (for example "Auto-saved before rollback"), not text by or about the person.',
			),
			'order'       => 'created_at',
			'export'      => 'generic',
			'erase'       => 'anonymise',
			'anonymise'   => array( 'author' => 0 ),
			'uninstall'   => 'tables',
			'retention'   => array( 'purge' => 'snapshot_limit' ),
			'readme_term' => 'Document version snapshots',
			'legacy'      => false,
		),
		'event_log'                => array(
			'owner'       => 'free',
			'kind'        => 'table',
			'key'         => 'dpma_event_log',
			'subject'     => array( 'column' => 'user_id' ),
			'columns'     => 'id, level, event, created_at',
			'order'       => 'created_at',
			'export'      => 'handler',
			'erase'       => 'handler',
			'erases_as'   => 'anonymise',
			// PV-F-S27-01 — a rejection's reason (context key) is the rejecter's
			// own writing: exported to them, cleared with their ID.
			'free_text'   => array( 'reason' => 'blank' ),
			'uninstall'   => 'tables',
			'retention'   => array( 'option' => 'dpma_event_log_retention_days' ),
			'readme_term' => 'Governance event log',
			'legacy'      => false,
		),
		// F-S38-04 (D-12) — the event log's subject index: one row per user ID
		// an entry names (actor and context), so the exporter and eraser read a
		// person's entries by index. It holds the IDs only as keys: the entries
		// themselves are exported by `event_log`. Its eraser runs after the
		// event log's (this order), which takes the rows it rewrites; it deletes
		// what is left. Rows go with their entry when the log is pruned.
		'event_log_subjects'       => array(
			'owner'       => 'free',
			'kind'        => 'table',
			'key'         => 'dpma_event_log_subjects',
			'subject'     => array( 'column' => 'subject_key' ),
			'export'      => 'none',
			'erase'       => 'handler',
			'erases_as'   => 'delete',
			'uninstall'   => 'tables',
			'retention'   => array( 'indefinite' => 'with_event_log_entry' ),
			'readme_term' => 'Event log index',
			'legacy'      => false,
		),
		// D-9 — repeat-view throttle (hosts without a persistent object cache);
		// F-S33-01 — the FAQ feedback throttle shares it; F-S36-08 — so does the
		// document and FAQ page view. A keyed one-way hash of the throttle source
		// (user ID, IP network prefix or, on the AJAX view route only, cookie
		// token), prefixed by what it throttles (view or feedback), and a
		// document or FAQ ID; nothing that names a person can be read back, so
		// there is nothing to export or erase per user. Deleted hourly once its
		// window has ended.
		'view_throttle'            => array(
			'owner'       => 'free',
			'kind'        => 'table',
			'key'         => 'dpma_view_throttle',
			'subject'     => array(),
			'export'      => 'none',
			'erase'       => 'none',
			'uninstall'   => 'tables',
			'retention'   => array( 'purge' => 'view_throttle_window' ),
			'readme_term' => 'Repeat-view throttle',
			'legacy'      => false,
		),
		// --- User meta -----------------------------------------------------
		'bookmarks'                => array(
			'owner'       => 'free',
			'kind'        => 'user_meta',
			'key'         => self::USER_META_BOOKMARKS,
			'per_site'    => true,
			'subject'     => array( 'user_meta' => true ),
			'export'      => 'generic',
			'erase'       => 'delete',
			'uninstall'   => 'content',
			'retention'   => array( 'indefinite' => 'until_removed' ),
			'readme_term' => 'Bookmarks',
			'legacy'      => false,
		),
		'saved_searches'           => array(
			'owner'       => 'free',
			'kind'        => 'user_meta',
			'key'         => self::USER_META_SAVED_SEARCHES,
			'per_site'    => true,
			'subject'     => array( 'user_meta' => true ),
			'export'      => 'generic',
			'erase'       => 'delete',
			'uninstall'   => 'content',
			'retention'   => array( 'indefinite' => 'until_removed' ),
			'readme_term' => 'Saved searches',
			'legacy'      => false,
		),
		'reminder_optout'          => array(
			'owner'       => 'free',
			'kind'        => 'user_meta',
			'key'         => self::USER_META_REMINDER_OPTOUT,
			'subject'     => array( 'user_meta' => true ),
			'export'      => 'generic',
			'erase'       => 'delete',
			'uninstall'   => 'content',
			'retention'   => array( 'indefinite' => 'until_removed' ),
			'readme_term' => 'Reminder email preference',
			'legacy'      => false,
		),
		'dismissed_notices'        => array(
			'owner'       => 'free',
			'kind'        => 'user_meta_prefix',
			'key'         => self::USER_META_DISMISSED_NOTICE_PREFIX,
			'subject'     => array( 'user_meta' => true ),
			'export'      => 'none',
			'erase'       => 'delete',
			'uninstall'   => 'content',
			'retention'   => array( 'indefinite' => 'until_removed' ),
			'readme_term' => 'Dismissed notices',
			'legacy'      => false,
		),
		// Redirect_Notice — the one-shot outcome of an action, kept for the
		// person who took it until the next screen shows it (or five minutes).
		'redirect_notices'         => array(
			'owner'       => 'free',
			'kind'        => 'user_meta',
			'key'         => self::USER_META_REDIRECT_NOTICE,
			'subject'     => array( 'user_meta' => true ),
			'export'      => 'none',
			'erase'       => 'delete',
			'uninstall'   => 'content',
			'retention'   => array( 'purge' => 'notice_window' ),
			'readme_term' => 'Notices after an action (on the user profile)',
			'legacy'      => false,
		),
		'compq_attempts'           => array(
			'owner'        => 'free',
			'kind'         => 'user_meta_prefix',
			'key'          => self::USER_META_COMPQ_ATTEMPTS_PREFIX,
			// The fast-path transient (`dpma_compq_atmpt_{user}_{document}`) holds
			// the same count; the eraser clears both (Comprehension::clear_attempts()).
			'related_keys' => array( 'dpma_compq_atmpt_' ),
			'subject'      => array( 'user_meta' => true ),
			'export'       => 'generic',
			'erase'        => 'handler',
			'erases_as'    => 'delete',
			'uninstall'    => 'content',
			'retention'    => array( 'purge' => 'expired_compq_attempts' ),
			'readme_term'  => 'Comprehension quiz attempts',
			'legacy'       => false,
		),
		// --- Post meta -----------------------------------------------------
		'changelog'                => array(
			'owner'       => 'free',
			'kind'        => 'post_meta',
			'key'         => self::META_CHANGELOG,
			// `author` / `approved_by` are user IDs; `author_name` is the display
			// name snapshot the changelog editor writes beside the ID. F-03 —
			// `applied_by` is the user who applied a change no approver could
			// approve (`via` = no_approver); no name is cached beside it.
			'subject'     => array(
				'fields' => array( 'author', 'approved_by', 'applied_by' ),
				'shape'  => 'list',
				'names'  => array(
					'author'      => array( 'author_name' ),
					'approved_by' => array( 'approved_by_name' ),
				),
			),
			'export'      => 'generic',
			'erase'       => 'anonymise',
			// PV-F-S50-02 — the author's text on an entry is part of the compliance
			// history: erasure removes the person's identity and keeps it. 'keep' is
			// disclosure only (the anonymiser acts on 'blank' entries alone).
			'free_text'   => array(
				'description' => 'keep',
				'note'        => 'keep',
			),
			'uninstall'   => 'content',
			'retention'   => array( 'indefinite' => 'compliance_history' ),
			'readme_term' => 'Version history',
			'legacy'      => false,
		),
		'pending_version_workflow' => array(
			'owner'       => 'free',
			'kind'        => 'post_meta',
			'key'         => self::META_PENDING_VERSION_WORKFLOW,
			'subject'     => array(
				'fields' => array( 'author', 'approved_by' ),
				'shape'  => 'single',
				'names'  => array(
					'author'      => array( 'author_name' ),
					'approved_by' => array( 'approved_by_name' ),
				),
			),
			'export'      => 'generic',
			'erase'       => 'anonymise',
			// PV-F-S52-02 — the author's description of the change is kept (identity removed).
			'free_text'   => array( 'description' => 'keep' ),
			'uninstall'   => 'content',
			'retention'   => array( 'indefinite' => 'until_decided' ),
			'readme_term' => 'Changes awaiting approval',
			'legacy'      => false,
		),
		'pending_version_scheduled' => array(
			'owner'       => 'free',
			'kind'        => 'post_meta',
			'key'         => self::META_PENDING_VERSION_SCHEDULED,
			'subject'     => array(
				// The scheduler, and the changelog entry attached to the schedule
				// (F-03: with who applied it, when no approver could).
				'fields' => array( 'author', 'entry.author', 'entry.approved_by', 'entry.applied_by' ),
				'shape'  => 'single',
				'names'  => array(),
			),
			'export'      => 'generic',
			'erase'       => 'anonymise',
			// PV-F-S52-02 — the changelog entry attached to the schedule keeps its description.
			'free_text'   => array( 'entry.description' => 'keep' ),
			'uninstall'   => 'content',
			'retention'   => array( 'indefinite' => 'until_scheduled' ),
			'readme_term' => 'Scheduled versions',
			'legacy'      => false,
		),
		'review_outcome'           => array(
			'owner'       => 'free',
			'kind'        => 'post_meta',
			'key'         => self::META_REVIEW_OUTCOME,
			'subject'     => array(
				// `by` decided; `author` wrote the decided change.
				'fields' => array( 'by', 'author' ),
				'shape'  => 'single',
				'names'  => array(),
			),
			'export'      => 'generic',
			'erase'       => 'anonymise',
			// The reason is free text written about (or by) the person.
			'free_text'   => array( 'reason' => 'blank' ),
			'uninstall'   => 'content',
			'retention'   => array( 'purge' => 'review_outcome_max_age' ),
			// PV-F-S30-01 — the purge's window is this setting, so the daily sweep must enforce it.
			'window_setting' => 'dpma_edit_suggestions_retention_days',
			'readme_term' => 'Approval decisions',
			'legacy'      => false,
		),
		// PV-F-S40-01 — a rejected or refused change is kept as a revision of the
		// document attributed to its author (post_author). The store is the
		// marker Meta_Fields::keep_text_as_revision() puts on each such revision
		// (a kept revision is otherwise indistinguishable from core's own); the
		// person is the revision's author. The eraser also follows the review
		// outcome's pointer, for revisions kept before the marker existed.
		// Erasure sets the author to 0 and keeps the text, which is document
		// content the revisions screen can still compare and restore.
		'kept_review_revisions'    => array(
			'owner'       => 'free',
			'kind'        => 'post_meta',
			'key'         => self::META_KEPT_REVIEW_TEXT,
			'subject'     => array( 'post_author' => true ),
			'export'      => 'handler',
			'erase'       => 'handler',
			'erases_as'   => 'anonymise',
			'uninstall'   => 'content',
			'retention'   => array( 'indefinite' => 'document_revision' ),
			'readme_term' => 'Kept change text',
			'legacy'      => false,
		),
		'owner_attestations'       => array(
			'owner'       => 'free',
			'kind'        => 'post_meta',
			'key'         => self::META_OWNER_ATTESTATIONS,
			'subject'     => array(
				'fields' => array( 'user_id' ),
				'shape'  => 'list',
				'names'  => array(),
			),
			'export'      => 'generic',
			'erase'       => 'anonymise',
			// D-18 — the note an owner writes with a sign-off is the substance of
			// the attestation and stays in the audit trail; only the ID goes.
			'free_text'   => array( 'note' => 'keep' ),
			'uninstall'   => 'content',
			'retention'   => array( 'indefinite' => 'compliance_history' ),
			'readme_term' => 'Owner review sign-offs',
			'legacy'      => false,
		),
		'user_list_members'        => array(
			'owner'       => 'free',
			'kind'        => 'post_meta',
			'key'         => self::META_USER_LIST_MEMBERS,
			'subject'     => array( 'shape' => 'id_list' ),
			'export'      => 'generic',
			'erase'       => 'retain',
			'retain_why'  => 'audience_semantics',
			'uninstall'   => 'content',
			'retention'   => array( 'indefinite' => 'audience_semantics' ),
			'readme_term' => 'Audience lists',
			'legacy'      => false,
		),
		// --- Options -------------------------------------------------------
		// The option stores that name
		// people (owner assignments, the reminder ledger, the compliance and bulk
		// reminder queues, the scheduled reminder batches) are removed with
		// "Remove plugin content & data" (uninstall.php STEP 1b), not only with
		// the configuration purge, which also still removes them as dpma_* options.
		'owner_assignments'        => array(
			'owner'       => 'free',
			'kind'        => 'option',
			'key'         => self::OPTION_OWNER_ASSIGNMENTS,
			// Owner role slug => user ID: the values name people.
			'subject'     => array( 'value_ids' => true ),
			'export'      => 'generic',
			'erase'       => 'retain',
			'retain_why'  => 'authority_assignment',
			'uninstall'   => 'content',
			'retention'   => array( 'indefinite' => 'until_account_deleted' ),
			'readme_term' => 'Document owner assignments',
			'legacy'      => false,
		),
		'reminder_ledger'          => array(
			'owner'       => 'free',
			'kind'        => 'option',
			'key'         => self::OPTION_REMINDER_LEDGER,
			'subject'     => array( 'key_parser' => 'reminder_ledger' ),
			'export'      => 'generic',
			'erase'       => 'delete',
			'uninstall'   => 'content',
			'retention'   => array( 'ttl' => 5184000 ),
			'readme_term' => 'Reminder history',
			'legacy'      => false,
		),
		'compliance_reminder_queue' => array(
			'owner'       => 'free',
			'kind'        => 'option',
			'key'         => self::OPTION_COMPLIANCE_QUEUE,
			'subject'     => array( 'key_parser' => 'compliance_queue' ),
			'export'      => 'generic',
			'erase'       => 'delete',
			'uninstall'   => 'content',
			'retention'   => array( 'ttl' => 3024000 ),
			'readme_term' => 'Compliance reminder history',
			'legacy'      => false,
		),
		'bulk_reminder_queue'      => array(
			'owner'        => 'free',
			'kind'         => 'option',
			// The index; the jobs themselves are rows named by the related prefixes
			// (RA-F-S1-03), written, drained, erased and purged with it, as are the
			// items and erasures parked for the next drain (S38-04).
			'key'          => self::OPTION_BULK_REMINDER_QUEUE,
			'related_keys' => array( self::OPTION_BULK_REMINDER_QUEUE_ROW_PREFIX, self::OPTION_BULK_REMINDER_SPILL_PREFIX ),
			'subject'      => array( 'key_parser' => 'none' ),
			'export'       => 'none',
			// OOS-PHP-03 — the eraser takes the person's ID out of every batch.
			'erase'        => 'handler',
			'erases_as'    => 'delete',
			'uninstall'    => 'content',
			'retention'    => array( 'purge' => 'bulk_reminder_drain' ),
			'readme_term'  => 'Queued reminders',
			'legacy'       => false,
		),
		// PV-F-S10-01 — a reminder batch scheduled for a later time. The cron event
		// carries only the schedule id; the recipients wait here (at most
		// Bulk_Reminder_Queue::SCHEDULE_HORIZON_DAYS) and move to the queue above
		// when the event fires.
		'scheduled_bulk_reminders' => array(
			'owner'       => 'free',
			'kind'        => 'option',
			'key'         => self::OPTION_SCHEDULED_REMINDERS,
			// The send events carry the batch id (recipient IDs in an event written
			// before PV-F-S10-01), so they leave with the batches.
			'events'      => array( self::EVENT_SCHEDULED_BULK_REMINDER ),
			'subject'     => array( 'key_parser' => 'none' ),
			'export'      => 'none',
			// OOS-PHP-03 — the eraser takes the person's ID out of every batch.
			'erase'       => 'handler',
			'erases_as'   => 'delete',
			'uninstall'   => 'content',
			'retention'   => array( 'purge' => 'scheduled_reminder_send' ),
			'readme_term' => 'Scheduled reminders',
			'legacy'      => false,
		),
		'email_from_address'       => array(
			'owner'       => 'free',
			'kind'        => 'option',
			'key'         => self::OPTION_EMAIL_FROM_ADDRESS,
			'subject'     => array(),
			'export'      => 'none',
			'erase'       => 'none',
			'uninstall'   => 'options',
			'retention'   => array( 'indefinite' => 'setting' ),
			'readme_term' => 'Email sender address',
			'legacy'      => false,
		),
		// --- Async job pipeline (D-4) ----------------------------------------
		// Files first: WordPress runs erasers in registration order, and the
		// files eraser finds a person's work folders through their job rows.
		// F-0: the key is the folder under uploads, where the work folders rest only
		// when no place outside the web root can be used. uninstall.php removes the
		// outside copy from the dpma_private_root record.
		'async_job_files'          => array(
			'owner'       => 'free',
			'kind'        => 'upload_dir',
			'key'         => 'dantian-policy-management/jobs',
			'subject'     => array(),
			'export'      => 'none',
			'erase'       => 'handler',
			'erases_as'   => 'delete',
			'uninstall'   => 'always',
			'retention'   => array( 'ttl' => 86400 ),
			'readme_term' => 'Generated export files',
			'legacy'      => false,
		),
		// PV-F-S30-03 — rendered document PDFs, cached in a private folder. A
		// render can show document owners' and approvers' names. Not kept per
		// person: an erasure (dpma_personal_data_erased with a user ID) or an
		// account deletion invalidates every cached PDF, and an erasure deletes
		// the files (PDF_Manager::flush_after_erasure()).
		'pdf_cache'                => array(
			'owner'       => 'free',
			'kind'        => 'upload_dir',
			'key'         => 'dantian-policy-management/pdf-cache',
			'subject'     => array(),
			'export'      => 'none',
			'erase'       => 'none',
			// Removed with the uploads folder when content removal is chosen.
			'uninstall'   => 'content',
			'retention'   => array( 'ttl' => 604800 ),
			'readme_term' => 'Cached PDFs',
			'legacy'      => false,
		),
		'async_jobs'               => array(
			'owner'        => 'free',
			'kind'         => 'option_prefix',
			// Rows are `dpma_job_{user id}_{job id}`; the lease and cancel rows share the lifecycle.
			'key'          => 'dpma_job_',
			'related_keys' => array( 'dpma_job_cancel_', 'dpma_job_lock_' ),
			'subject'      => array( 'key_parser' => 'async_job_owner' ),
			'export'       => 'handler',
			'erase'        => 'handler',
			'erases_as'    => 'delete',
			'uninstall'    => 'always',
			'retention'    => array( 'ttl' => 86400 ),
			'readme_term'  => 'Background export and import jobs',
			'legacy'       => false,
		),
		// --- Transients ----------------------------------------------------
		'rate_limit_counters'      => array(
			'owner'        => 'free',
			'kind'         => 'transient',
			// Rate_Limit's counters: `dpma_rl_{bucket}_{keyed hash of the requester}`
			// (Rate_Limit::KEY_PREFIX; a unit test requires the two to agree).
			'key'          => 'dpma_rl_',
			// The edit-suggestion counter, keyed by user ID (`dpma_sugg_rl_{user}`), and
			// the campaign clone replay window, keyed by user and campaign
			// (`dpma_clone_campaign_{user}_{term}`).
			'related_keys' => array( 'dpma_sugg_rl_', 'dpma_clone_campaign_' ),
			'subject'      => array(),
			'export'       => 'none',
			'erase'        => 'none',
			'uninstall'    => 'options',
			'retention'    => array( 'ttl' => 600 ),
			'readme_term'  => 'Rate limiting',
			'legacy'       => false,
		),
		// PV-F-S46-01 / PV-F-S56-01 / S71-01 — the visible-document, knowledge-base and hub caches
		// are keyed by the viewer's access profile: guest, or the roles, the
		// audience bypass, the author capability and, for an editor who edits only
		// their own items, the user. Those entries are per person, so the caches are
		// stores rather than NON_PERSONAL_KEYS. They hold document IDs only and
		// expire on their TTL; a content change moves the version they embed.
		'listing_caches'           => array(
			'owner'        => 'free',
			'kind'         => 'transient',
			'key'          => 'dpma_visible_docs_v',
			'related_keys' => array( 'dpma_kb_buckets_', 'dpma_hub_map_' ),
			'subject'      => array(),
			'export'       => 'none',
			'erase'        => 'none',
			'uninstall'    => 'options',
			'retention'    => array( 'ttl' => 300 ),
			'readme_term'  => 'Cached document lists',
			'legacy'       => false,
		),
		// F-S23-04 / PV-F-S13-02 / PV-F-S39-01 — a one-time notice for a staff
		// member's next screen, keyed by their user ID: the document whose change
		// was held for approval or scheduled, whose owner they may not change, or
		// whose suggestion they applied. (A framework import's outcome is a
		// Redirect_Notice, not one of these.) Read and deleted on that screen, or
		// expired.
		'action_notices'           => array(
			'owner'        => 'free',
			'kind'         => 'transient',
			'key'          => 'dpma_owner_locked_',
			'related_keys' => array( 'dpma_change_held_', 'dpma_hold_conflict_', 'dpma_schedule_held_', 'dpma_suggestion_applied_' ),
			'subject'      => array(),
			'export'       => 'none',
			'erase'        => 'none',
			'uninstall'    => 'options',
			'retention'    => array( 'ttl' => 300 ),
			'readme_term'  => 'Notices after an action (short-lived copy)',
			'legacy'       => false,
		),
		// PV-F-S28-01 — a file import in progress, keyed by the importing user's
		// ID: the upload's name and the files found in it, then the result or the
		// error shown once on the File Import tab.
		'file_import_session'      => array(
			'owner'        => 'free',
			'kind'         => 'transient',
			'key'          => 'dpma_file_import_preview_',
			'related_keys' => array( 'dpma_file_import_result_', 'dpma_file_import_error_' ),
			'subject'      => array(),
			'export'       => 'none',
			// OOS-PHP-41 — the eraser deletes the person's preview (with its
			// extracted upload), result and error (File_Import::erase_user_session()).
			'erase'        => 'handler',
			'erases_as'    => 'delete',
			'uninstall'    => 'options',
			'retention'    => array( 'ttl' => 900 ),
			'readme_term'  => 'File imports',
			'legacy'       => false,
		),
		// --- Outside the database --------------------------------------------
		'browser_search_cache'     => array(
			'owner'       => 'free',
			'kind'        => 'browser',
			// The IndexedDB database (assets/js/shared/search-cache.js DB_NAME); its
			// one object store is `searches`. A unit test reads the name from the script.
			'key'         => 'dpma_search_cache',
			'subject'     => array(),
			'export'      => 'none',
			'erase'       => 'none',
			'uninstall'   => 'none',
			'retention'   => array( 'purge' => 'browser_cache_window' ),
			'readme_term' => 'Browser search cache',
			'legacy'      => false,
		),
		'cookie_faq_throttle'      => array(
			'owner'       => 'free',
			'kind'        => 'cookie',
			'key'         => 'dpma_faq_throttle',
			'subject'     => array(),
			'export'      => 'none',
			'erase'       => 'none',
			'uninstall'   => 'none',
			'retention'   => array( 'ttl' => 86400 ),
			'readme_term' => 'View throttle cookie',
			'legacy'      => false,
		),
		// --- Data leaving the site (PRIV-42) ---------------------------------
		'egress_faq_embeds'        => array(
			'owner'       => 'free',
			'kind'        => 'egress',
			'key'         => 'dpma_faq_allowed_iframe_hosts',
			'subject'     => array(),
			'export'      => 'none',
			'erase'       => 'none',
			'uninstall'   => 'none',
			'retention'   => array(),
			'egress'      => array(
				'recipient' => 'The embedded service (self::EMBED_PROVIDERS by default).',
				'data'      => array( 'ip_address', 'browser_details' ),
				'trigger'   => 'A visitor opens an FAQ answer or document that embeds the service.',
				'setting'   => 'dpma_faq_allowed_iframe_hosts',
			),
			'links'       => array( 'services' => self::EMBED_SERVICE_LINKS ),
			'readme_term' => 'Embedded content',
			'legacy'      => false,
		),
		'egress_pdf_remote'        => array(
			'owner'       => 'free',
			'kind'        => 'egress',
			'key'         => 'dpma_dompdf_options',
			'subject'     => array(),
			'export'      => 'none',
			'erase'       => 'none',
			'uninstall'   => 'none',
			'retention'   => array(),
			'egress'      => array(
				'recipient' => 'The sites hosting images or fonts a PDF refers to (off unless site code enables remote fetching).',
				'data'      => array( 'server_address', 'file_address' ),
				'trigger'   => 'A PDF is built with remote fetching enabled.',
				'setting'   => 'dpma_dompdf_options',
			),
			'readme_term' => 'Remote content in PDFs',
			'legacy'      => false,
		),
		// --- Reach after account deletion -------------------------------------
		// Keyed hash of the normalised email address => the former user IDs that
		// had it (a list, oldest first) and the latest deletion time, written when
		// an account is deleted, so an export
		// or erasure request for that address still finds the records naming
		// the person. Its eraser removes the entry, and Privacy registers it
		// after every other eraser: removing it first
		// would leave the later erasers unable to find the person.
		// PV-F-S58-03 — the map names people (hash => former user IDs), so it goes
		// with "Remove plugin content & data" (uninstall.php STEP 1b), and with the
		// configuration purge as one of the plugin's options. The key that opens it
		// (OPTION_PRIVACY_HASH_KEY) is configuration: it may outlive the map, which
		// is harmless, and the map never outlives the key.
		'deleted_accounts'         => array(
			'owner'       => 'free',
			'kind'        => 'option',
			'key'         => self::OPTION_DELETED_ACCOUNTS,
			'subject'     => array(),
			'export'      => 'handler',
			'erase'       => 'handler',
			'erases_as'   => 'delete',
			'uninstall'   => 'content',
			'retention'   => array( 'indefinite' => 'until_erasure_request' ),
			'readme_term' => 'Deleted accounts',
			'legacy'      => false,
		),
	);

	/**
	 * Every store this plugin declares.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function stores(): array {
		return self::STORES;
	}

	/**
	 * A store's translated name: Privacy_Registry::label() for a Free store,
	 * the entry's own `label` string for the update channel's store.
	 *
	 * @param string               $id    Store id.
	 * @param array<string, mixed> $store Store.
	 * @return string
	 */
	public static function store_label( string $id, array $store ): string {
		return 'free' === ( $store['owner'] ?? 'free' ) ? self::label( $id ) : (string) $store['label'];
	}

	/**
	 * A store's privacy-policy line: Privacy_Registry::disclosure() for a Free
	 * store, the entry's own `disclosure` string for the update channel's store.
	 *
	 * @param string               $id    Store id.
	 * @param array<string, mixed> $store Store.
	 * @return string
	 */
	public static function store_disclosure( string $id, array $store ): string {
		return 'free' === ( $store['owner'] ?? 'free' ) ? self::disclosure( $id ) : (string) $store['disclosure'];
	}

	/**
	 * What an erasure request does to each store, grouped: the ids anonymised,
	 * deleted or kept, and the ids that keep a free-text note when they remove
	 * the person. The suggested policy text and the readme both list these, so
	 * the grouping lives in one place.
	 *
	 * @param array<string, array<string, mixed>> $stores Stores, keyed by id.
	 * @return array{anonymise: string[], delete: string[], retain: string[], keep_free_text: string[]}
	 */
	public static function erasure_effects( array $stores ): array {
		$effects = array(
			'anonymise'      => array(),
			'delete'         => array(),
			'retain'         => array(),
			'keep_free_text' => array(),
		);
		foreach ( $stores as $id => $store ) {
			$effect = 'handler' === $store['erase'] ? (string) ( $store['erases_as'] ?? '' ) : (string) $store['erase'];
			if ( isset( $effects[ $effect ] ) ) {
				$effects[ $effect ][] = (string) $id;
			}
			if ( in_array( 'keep', (array) ( $store['free_text'] ?? array() ), true ) ) {
				$effects['keep_free_text'][] = (string) $id;
			}
		}
		return $effects;
	}

	/**
	 * Free stores of one kind (the const: safe without WordPress loaded).
	 *
	 * @param string $kind Kind.
	 * @return array<string, array<string, mixed>>
	 */
	public static function by_kind( string $kind ): array {
		return array_filter(
			self::STORES,
			static function ( array $store ) use ( $kind ): bool {
				return $kind === $store['kind'];
			}
		);
	}

	/**
	 * The meta key a user_meta store is stored under on the current site.
	 *
	 * A `per_site` store uses the key update_user_option() writes: `$wpdb->prefix`
	 * is the current site's table prefix, which is what get_blog_prefix() answers
	 * for it, and it follows switch_to_blog(). The stored value is reached through
	 * the plain meta API so a writer can compare-and-swap it, which the option API
	 * cannot, and so a read never falls back to the unprefixed key as
	 * get_user_option() does.
	 *
	 * @param array<string, mixed> $store Store.
	 * @return string
	 */
	public static function user_meta_key( array $store ): string {
		global $wpdb;

		$key = (string) $store['key'];

		return empty( $store['per_site'] ) ? $key : $wpdb->prefix . $key;
	}

	/**
	 * The WordPress exporter/eraser key for a store.
	 *
	 * @param string               $id    Store id.
	 * @param array<string, mixed> $store Store.
	 * @return string
	 */
	public static function core_key( string $id, array $store ): string {
		return 'dpma-' . ( 'free' === $store['owner'] ? '' : str_replace( '_', '-', sanitize_key( $store['owner'] ) ) . '-' ) . str_replace( '_', '-', $id );
	}

	/**
	 * A notice key scoped to the current site, for a dismissal's user-meta key
	 * (USER_META_DISMISSED_NOTICE_PREFIX . site_scoped_notice_key( $key )).
	 *
	 * A notice reports the state of one site, so on a network the key carries the
	 * site's ID and a dismissal on one site leaves the notice up on the others
	 * (user meta is shared across a network). A single site keeps the plain key.
	 * Either way the meta key starts with the prefix, so the `dismissed_notices`
	 * store row still finds it for erasure and uninstall.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Notice key (an entry of Admin's allow-list).
	 * @return string
	 */
	public static function site_scoped_notice_key( string $key ): string {
		return $key . ( is_multisite() ? '_' . get_current_blog_id() : '' );
	}

	/**
	 * The user ID a key-parsed option entry belongs to (0 = none).
	 *
	 * @param string $parser Parser id from the store's subject.
	 * @param string $key    Entry key.
	 * @return int
	 */
	public static function parse_subject( string $parser, string $key ): int {
		// The key formats belong to their writer (Cron), so the parsers live there.
		switch ( $parser ) {
			case 'reminder_ledger':
				return Cron::ledger_key_user_id( $key );
			case 'compliance_queue':
				return Cron::compliance_queue_key_user_id( $key );
			case 'async_job_owner':
				return Jobs\Job_Store::owner_from_option_name( $key );
			default:
				return 0;
		}
	}

	/**
	 * Translated name of a Free store.
	 *
	 * @param string $id Store id.
	 * @return string
	 */
	public static function label( string $id ): string {
		switch ( $id ) {
			case 'ack_rows':
				return __( 'Document Acknowledgements', 'dantian-policy-management' );
			case 'edit_suggestions':
				return __( 'Document Edit Suggestions', 'dantian-policy-management' );
			case 'pending_suggestion':
				return __( 'Suggestion Being Applied (Kept on the Document)', 'dantian-policy-management' );
			case 'pending_apply':
				return __( 'Applying a Suggestion (Kept on the Document)', 'dantian-policy-management' );
			case 'owner_assignments':
				return __( 'Document Owner Assignments', 'dantian-policy-management' );
			case 'faq_feedback':
				return __( 'FAQ and Document Feedback', 'dantian-policy-management' );
			case 'pdf_downloads':
				return __( 'PDF Download History', 'dantian-policy-management' );
			case 'view_logs':
				return __( 'Document View History', 'dantian-policy-management' );
			case 'search_logs':
				return __( 'Search History', 'dantian-policy-management' );
			case 'search_suggestion_pool':
				return __( 'Search Suggestion List', 'dantian-policy-management' );
			case 'version_snapshots':
				return __( 'Version Snapshots', 'dantian-policy-management' );
			case 'event_log':
				return __( 'Event Log', 'dantian-policy-management' );
			case 'event_log_subjects':
				return __( 'Event Log Index', 'dantian-policy-management' );
			case 'bookmarks':
				return __( 'Bookmarked Documents', 'dantian-policy-management' );
			case 'saved_searches':
				return __( 'Saved Searches', 'dantian-policy-management' );
			case 'reminder_optout':
				return __( 'Reminder Email Preference', 'dantian-policy-management' );
			case 'dismissed_notices':
				return __( 'Dismissed Notices', 'dantian-policy-management' );
			case 'redirect_notices':
				return __( 'Notices After an Action (On the User Profile)', 'dantian-policy-management' );
			case 'compq_attempts':
				return __( 'Comprehension Quiz Attempts', 'dantian-policy-management' );
			case 'changelog':
				return __( 'Document Version History', 'dantian-policy-management' );
			case 'pending_version_workflow':
				return __( 'Changes Awaiting Approval', 'dantian-policy-management' );
			case 'pending_version_scheduled':
				return __( 'Scheduled Versions', 'dantian-policy-management' );
			case 'review_outcome':
				return __( 'Approval Decisions', 'dantian-policy-management' );
			case 'kept_review_revisions':
				return __( 'Kept Change Text', 'dantian-policy-management' );
			case 'owner_attestations':
				return __( 'Owner Review Sign-offs', 'dantian-policy-management' );
			case 'user_list_members':
				return __( 'Audience Lists', 'dantian-policy-management' );
			case 'reminder_ledger':
				return __( 'Acknowledgement Reminder History', 'dantian-policy-management' );
			case 'compliance_reminder_queue':
				return __( 'Compliance Reminder History', 'dantian-policy-management' );
			case 'bulk_reminder_queue':
				return __( 'Queued Reminders', 'dantian-policy-management' );
			case 'scheduled_bulk_reminders':
				return __( 'Scheduled Reminders', 'dantian-policy-management' );
			case 'browser_search_cache':
				return __( 'Browser Search Cache', 'dantian-policy-management' );
			case 'cookie_faq_throttle':
				return __( 'View Throttle Cookie', 'dantian-policy-management' );
			case 'email_from_address':
				return __( 'Email Sender Address', 'dantian-policy-management' );
			case 'rate_limit_counters':
				return __( 'Rate-Limit Counters', 'dantian-policy-management' );
			case 'action_notices':
				return __( 'Notices After an Action (Short-Lived Copy)', 'dantian-policy-management' );
			case 'file_import_session':
				return __( 'Document File Imports in Progress', 'dantian-policy-management' );
			case 'listing_caches':
				return __( 'Cached Document Lists', 'dantian-policy-management' );
			case 'view_throttle':
				return __( 'Repeat-View Throttle', 'dantian-policy-management' );
			case 'async_jobs':
				return __( 'Background Export and Import Jobs', 'dantian-policy-management' );
			case 'async_job_files':
				return __( 'Generated Export Files', 'dantian-policy-management' );
			case 'pdf_cache':
				return __( 'Cached PDFs', 'dantian-policy-management' );
			case 'egress_faq_embeds':
				return __( 'Embedded Content in FAQ Answers and Documents', 'dantian-policy-management' );
			case 'egress_pdf_remote':
				return __( 'Remote Content in PDFs', 'dantian-policy-management' );
			case 'deleted_accounts':
				return __( 'Deleted Account Records', 'dantian-policy-management' );
			default:
				return $id;
		}
	}

	/**
	 * The privacy-policy line for a Free store.
	 *
	 * The only place Free's policy bullets live: the suggested policy text is
	 * built from these, one per store, and a unit test fails when a store has
	 * none.
	 *
	 * @param string $id Store id.
	 * @return string
	 */
	public static function disclosure( string $id ): string {
		$text = self::disclosure_text( $id );

		// PV-F-S35-01 — one sentence for every store that can hold unattributable
		// rows, so the stores cannot drift apart.
		if ( '' !== $text && ! empty( self::STORES[ $id ]['anonymous_rows'] ) ) {
			$text .= ' ' . __( 'An entry recorded without a user ID cannot be found by an export or erasure request and is kept until the retention window deletes it.', 'dantian-policy-management' );
		}

		return $text;
	}

	/**
	 * The hand-written part of a Free store's privacy-policy line.
	 *
	 * @param string $id Store id.
	 * @return string
	 */
	private static function disclosure_text( string $id ): string {
		switch ( $id ) {
			case 'ack_rows':
				return __( 'Document acknowledgements: user ID, document ID, version, acknowledgement timestamp, the person\'s role at the time, how the acknowledgement was given (in person, on someone\'s behalf, or by owner sign-off), and optional expiry date. When the person acknowledges in person, the IP address of their device is also recorded if the site administrator turns this on (Settings → Access & Privacy → "Record IP Address with Acknowledgements" — off by default); no IP address is recorded on an acknowledgement given on someone\'s behalf or by owner sign-off. Where a comprehension gate is active: the question IDs presented, the answers submitted, and the score. Where a proxy/delegation acknowledgement is performed by an administrator: the admin user ID and the free-text reason entered. This record is retained as a compliance audit trail; when a person\'s data is erased, their identifiers are removed from it, the record\'s integrity checksum is recomputed over the anonymised record, and the redaction is logged. Staff with permission to manage acknowledgements can download these records as a CSV or PDF report — including each person\'s name, username, email address, IP address, comprehension answers and delegation details — to hand to auditors; users with the view-only auditor role get the same report without the email address, the IP address, the comprehension answers and the reason given for an acknowledgement made on someone\'s behalf. In that report a username or display name that is an email address is masked. An erasure request does not reach a file that has already been downloaded. Reading behaviour on acknowledgements: how long the document was open (dwell seconds) and how many of its content blocks the reader paused on (reach percentage), stored on the acknowledgement record. Collected only when "Capture Read Time and Reading Reach" is enabled in Settings → Acknowledgements & Notifications — off by default. When it is enabled, the acknowledgement screen tells the reader before they begin. Both are measured in the reader\'s browser: the reading time is capped by the server at the elapsed time it could confirm from its own clock (and not recorded when that cannot be confirmed), and the reading reach is recorded as the browser reports it, without server verification.', 'dantian-policy-management' );
			case 'pending_suggestion':
				return __( 'Suggestion being applied (kept on the document): while an editor applies an edit suggestion to a document, a copy of the suggested text and its note is kept on the document, with the suggestion\'s ID, while the suggestion is still pending. It is deleted when the change is finished or cancelled, when the suggestion is approved or rejected, and when the suggestion itself is deleted.', 'dantian-policy-management' );
			case 'owner_assignments':
				return __( 'Document owner assignments: which user is the owner (reviewer and approver) for each owner title, set by an administrator. The owner\'s name is shown on document pages and in PDF downloads — by default to any logged-in user, under the same "Version History Details Visibility" setting.', 'dantian-policy-management' );
			case 'edit_suggestions':
				return __( 'Edit suggestions: user ID, suggested content, the optional note sent with it, review status, the reviewer\'s note and the review time, and the user ID of the reviewer, for documents that support user-submitted edits. When a reviewer\'s data is erased, their user ID and the notes they wrote are removed from the suggestions they reviewed.', 'dantian-policy-management' );
			case 'faq_feedback':
				return __( 'FAQ and document feedback: user ID (when logged in), the IP address (only when "Store FAQ Feedback IP Address" is enabled under Settings → Access & Privacy → Analytics & Data Retention — off by default), whether feedback was positive or negative, optional free-text feedback, and whether it was about an FAQ or a document. An IP address, when stored, is kept for as long as the feedback it belongs to; there is no shorter period for the address alone.', 'dantian-policy-management' );
			case 'pdf_downloads':
				return __( 'PDF downloads: user ID, user role, document ID, and timestamp — recorded only when "Track PDF Downloads" is enabled under Settings → Access & Privacy → Analytics & Data Retention, which is off by default. Separately, and whether or not Track PDF Downloads is on, a PDF that a logged-in user downloads of a confidential or restricted document — including a document with no confidentiality level of its own, which takes the site\'s default level (restricted unless an administrator changes it) — ends with the name of the person who downloaded it and the date, and its file properties hold their user ID, so a copy shared onward can be traced to them. The Analytics screen withholds the per-document and per-day download reports for a role with fewer than three people, because they could identify one person.', 'dantian-policy-management' );
			case 'view_logs':
				return __( 'Document view history: user role, document ID, and timestamp — recorded while "Enable View Logging" is on under Settings → Access & Privacy → Analytics & Data Retention, which it is by default; with it off no views are logged, and only the anonymous view count on each document goes up. The user ID is recorded only when "Track View User Identity" is enabled under Settings → Access & Privacy → Analytics & Data Retention — off by default, so views are otherwise recorded against role alone and are not attributed to a named account — although where a role has only one holder, the role alone can identify that person. The Analytics screen withholds the per-document and per-day view reports for a role with fewer than three people, because they could identify one person.', 'dantian-policy-management' );
			case 'search_logs':
				return __( 'Search queries: query text, result count, user role, and user ID (when logged in and "Track Search User Identity" is enabled under Settings → Access & Privacy → Analytics & Data Retention — off by default). Query text is retained for site search analytics and, where enabled, to suggest alternative searches to other users of this site — only after the same phrase has been searched at least three times, counted in searches (not of distinct people, because searches are not tied to a user by default; a site can raise the minimum). Suggestions are turned off with the "Suggest From Search History" setting. When a person\'s data is erased, the searches recorded against their account are deleted. Where no user ID is recorded, the person\'s role is kept instead; where a role has only one holder, the role alone can identify that person.', 'dantian-policy-management' );
			case 'search_suggestion_pool':
				return __( 'Search suggestion list: when "Suggest From Search History" is on, a copy of the search queries that have been searched at least three times in the last 90 days (or the higher minimum a site sets) is kept as a single list, so "Did you mean" suggestions do not have to be worked out again on every search. It holds the query text only: no user ID, role or time. Because it is deleted whenever search history is deleted or erased, a search that has been erased is not suggested to anyone.', 'dantian-policy-management' );
			case 'version_snapshots':
				return __( 'Document version snapshots: for each saved version, the document ID, version label, the document content at that version, and the user ID of the editor who created it.', 'dantian-policy-management' );
			case 'event_log':
				return __( 'Governance event log: a record of governance actions (for example version approvals and acknowledgement-setting changes) including the acting user ID; where relevant, the user ID of the person the entry is about (for example who acknowledged a document or signed it off), of the person who approved or rejected a version, and of the version\'s author, and the reason given for a rejection; the action performed; and a timestamp — kept as an audit trail. When a person\'s data is erased, their user ID is removed from the entries that name them, and the reason they gave for a rejection is cleared.', 'dantian-policy-management' );
			case 'event_log_subjects':
				return __( 'Event log index: for each governance event log entry, the user IDs it names (the person who acted and anyone the entry is about), so that a request to export or erase a person\'s data finds their entries without reading the whole log. It holds nothing else; it is deleted with the entry, and when a person\'s data is erased their user ID is removed from it.', 'dantian-policy-management' );
			case 'bookmarks':
				return __( 'Bookmarks: the documents each person bookmarks, stored on their WordPress user profile. The entry for a document that has since been deleted is dropped the next time the person adds or removes a bookmark.', 'dantian-policy-management' );
			case 'saved_searches':
				return __( 'Saved searches: the searches each person saves, stored on their WordPress user profile.', 'dantian-policy-management' );
			case 'reminder_optout':
				return __( 'Reminder email preference: whether a person has opted out of repeat acknowledgement reminder emails.', 'dantian-policy-management' );
			case 'dismissed_notices':
				return __( 'Dismissed notices: which plugin notices a staff member has dismissed on the admin screens.', 'dantian-policy-management' );
			case 'redirect_notices':
				return __( 'Notices after an action (on the user profile): a short notice of what just happened after a staff member took an action (for example, a setting turned on) — a code and, for some settings screens, the message text shown, or the counts from a regulatory framework import. When a signed-in reader\'s suggested edit is refused, their own refused suggestion text is kept as well, so the form can be refilled. It is kept on their WordPress user profile until the next screen shows it, and for no more than five minutes, after which the daily cleanup removes it.', 'dantian-policy-management' );
			case 'compq_attempts':
				return __( 'Comprehension quiz attempts: after a failed comprehension quiz, how many attempts a person has used on a document and when their waiting period ends, so the attempt limit holds.', 'dantian-policy-management' );
			case 'changelog':
				return __( 'Version history: for each document version, the user IDs of the person who made the change and of the person who approved it, with their names, which are shown in the version history on document pages and in PDF downloads — by default to any logged-in user; an administrator can change who sees them with the "Version History Details Visibility" setting (Settings → Access & Privacy). Entries carried over from older versions may name an editor or approver as text instead; such a name is linked to the matching account when exactly one account has it, and a name that matches no single account (for example a committee) stays as text, is not linked to anyone, and is not changed by an erasure request. When a person\'s data is erased, their user ID is removed from the versions that name them.', 'dantian-policy-management' );
			case 'pending_version_workflow':
				return __( 'Changes awaiting approval: the user ID of the person whose change to a document is held for approval, until the change is approved, rejected or withdrawn.', 'dantian-policy-management' );
			case 'review_outcome':
				return __( 'Approval decisions: when a document owner or an approver approves or rejects a held change, the user IDs of the person who decided and of the change\'s author, the date, and the reason given for a rejection — shown to the author in the editor.', 'dantian-policy-management' );
			case 'kept_review_revisions':
				return __( 'Kept change text: when a document owner rejects a held change, or a change cannot be held because another author\'s change is already awaiting approval, the text of that change is kept as a revision of the document, recorded with the user ID of the person who wrote it, so it can be compared and restored from the document\'s revisions screen. When that person\'s data is erased, their user ID is removed from these revisions; the text is kept as part of the document.', 'dantian-policy-management' );
			case 'pending_version_scheduled':
				return __( 'Scheduled versions: when a new version of a document is scheduled to take effect on a later date, the user ID of the person who scheduled it and of the version\'s author and approver.', 'dantian-policy-management' );
			case 'owner_attestations':
				return __( 'Owner review sign-offs: for documents with owner attestation enabled, the reviewing user ID, an optional free-text note, and the sign-off timestamp — retained as part of the document compliance audit trail, up to the newest 50 sign-offs for each document: recording one more drops the oldest. The reviewer\'s user ID is removed when their data is erased; the timestamp and the note are kept when their data is erased, as part of the audit trail.', 'dantian-policy-management' );
			case 'user_list_members':
				return __( 'Audience lists: the user IDs an administrator adds to a named list, used to decide who a document applies to.', 'dantian-policy-management' );
			case 'reminder_ledger':
				return __( 'Reminder history: which acknowledgement reminder emails were sent to which user, for which document and when, kept so the same reminder is not sent twice.', 'dantian-policy-management' );
			case 'compliance_reminder_queue':
				return __( 'Compliance reminder history: which annual compliance reminder emails were sent to which user, kept so the same reminder is not sent twice.', 'dantian-policy-management' );
			case 'bulk_reminder_queue':
				return __( 'Queued reminders: when an administrator sends reminders to many people at once, or the daily schedule finds expiring, overdue, document review or annual compliance reminders to send, or a person acknowledges a document and is to be sent a confirmation, the recipients\' user IDs are queued, with the document and the dates each email is about, until the emails are sent.', 'dantian-policy-management' );
			case 'scheduled_bulk_reminders':
				return __( 'Scheduled reminders: when an administrator schedules reminders for a later date, the recipients\' user IDs are kept until that date, then queued and sent.', 'dantian-policy-management' );
			case 'email_from_address':
				return __( 'Email sender address: the address plugin emails are sent from, set by the site administrator (blank by default, in which case plugin emails use WordPress\'s own default sender).', 'dantian-policy-management' );
			case 'pending_apply':
				return __( 'Applying a suggestion (kept on the document): while an editor applies an edit suggestion, the editor\'s user ID, and the changelog entry and review note they entered, are kept on the document until the change is saved or cancelled, for up to an hour. A record left unused after that hour is deleted by the daily cleanup, and an erasure request for the editor deletes it at once.', 'dantian-policy-management' );
			case 'rate_limit_counters':
				return __( 'Rate limiting: short-lived counters that limit repeated requests, keyed by a one-way hash of the visitor\'s IP address or, for edit suggestions, for cloning an acknowledgement campaign, and for signed-in users downloading PDFs or opening approval links, by user ID. The IP address itself is not stored.', 'dantian-policy-management' );
			case 'action_notices':
				return __( 'Notices after an action (short-lived copy): after a staff member saves a document or applies an edit suggestion, a notice for their next screen is kept under their user ID for up to 5 minutes — a flag, the ID of the document concerned (for example one whose change was held for approval) — and deleted once shown.', 'dantian-policy-management' );
			case 'file_import_session':
				return __( 'File imports: while a staff member imports documents from an uploaded file or ZIP archive, the upload\'s name and the list of files found in it, and then the import result or error message, are kept under their user ID for up to 15 minutes. Temporary copies of the uploaded files are kept in a private folder until the import finishes or is cancelled; any left behind are deleted by a daily clean-up once they are more than an hour old, or after 24 hours if an import had already started on them. An erasure request deletes these details of the person\'s imports, with the temporary copies of an upload still waiting to be imported.', 'dantian-policy-management' );
			case 'listing_caches':
				return __( 'Cached document lists: so a document or knowledge-base listing loads quickly, the IDs of the documents a visitor may see are kept for up to 5 minutes, under a key that stands for their access profile — guest, or the roles they hold, whether they can see every document, whether they can author documents and, for someone who can edit only their own items, a one-way hash of their user ID made with a key unique to this site. No name or user ID is stored in the list.', 'dantian-policy-management' );
			case 'view_throttle':
				return __( 'Repeat-view throttle: when an FAQ or document view is counted or FAQ feedback is submitted, a one-way hash of the visitor\'s user ID, IP address (an IPv6 address is reduced to its network prefix first) or throttle-cookie token, made with a key unique to this site, is stored with the item\'s ID so a repeat view within a few seconds, or a repeat feedback submission within a minute, is not counted twice. The user ID and IP address themselves are not stored. Sites with a persistent object cache keep this in the cache instead.', 'dantian-policy-management' );
			case 'async_jobs':
				return __( 'Background export and import jobs: when a staff member starts a large export or import that runs in the background, the job\'s type, the options they chose, its progress and outcome, their user ID, and the start and finish times are kept until 24 hours after the job finishes, then deleted.', 'dantian-policy-management' );
			case 'async_job_files':
				return __( 'Generated export files: a file built by a background export (for example a PDF of acknowledgement records) is kept in a private folder, outside the site\'s web folder wherever the server allows it, and can only be downloaded by the person who started it. It can contain other people\'s data from the export. Generated export files are kept until 24 hours after the job finishes, then deleted. An erasure request deletes the files that person started; it does not change export files other staff members have already generated that include them alongside other people, which are deleted when they expire.', 'dantian-policy-management' );
			case 'pdf_cache':
				return __( 'Cached PDFs: a downloaded document PDF is kept in a private folder so the next download does not render it again. It can show the names of the document\'s owners and of the people who approved its versions. Cached PDFs are deleted after 7 days; any change to a document or to what its PDF shows makes the cached copy unused at once, and an erasure request deletes every cached PDF.', 'dantian-policy-management' );
			case 'browser_search_cache':
				return __( 'Browser search cache: the search terms and their results from searches made by signed-out visitors are kept in the browser\'s IndexedDB storage and used for up to 5 minutes, to avoid duplicate network requests, and are removed the next time that browser opens a page that uses the plugin\'s search or documents; if it never does, they stay until the visitor clears site data. Results for signed-in users are held in memory only. The cache never leaves the user\'s device and holds no identifier.', 'dantian-policy-management' );
			case 'cookie_faq_throttle':
				return __( 'View throttle cookie: a functional first-party cookie named "dpma_faq_throttle" (expires after 24 hours; HttpOnly, SameSite=Lax, and Secure when the site is served over HTTPS) is set for logged-out visitors when the plugin cannot determine a request IP address. It is used to rate-limit repeat view tracking of FAQs and documents. It is not used for feedback. It holds a random token that identifies the browser for rate limiting only; the token is not linked to an account and is not used for tracking, on this site or across sites.', 'dantian-policy-management' );
			case 'egress_faq_embeds':
				return sprintf(
					/* translators: %s: comma-separated names of online services, e.g. "YouTube, Vimeo, Loom". */
					__( 'Embedded content: an FAQ answer or a document may embed a video, document, form, presentation or audio player from an allowed service — by default %s. Site code can change the allowed services with the dpma_faq_allowed_iframe_hosts filter. When a visitor opens that answer or document, their browser loads the embedded content from that service, which receives the visitor\'s IP address and browser details under its own privacy policy.', 'dantian-policy-management' ),
					implode( ', ', array_unique( self::EMBED_PROVIDERS ) )
				);
			case 'deleted_accounts':
				return __( 'Deleted accounts: when a user account is deleted, a one-way hash of its email address, made with a key unique to this site, is kept with the former user IDs (more than one when an address was reused and deleted again) and the time of deletion, so that a later request to export or erase that person\'s data still finds the records this plugin holds about them. The email address itself is not stored. Deleting an account does not anonymise or delete those records; an erasure request does, and then removes this entry.', 'dantian-policy-management' );
			case 'egress_pdf_remote':
				return __( 'Remote content in PDFs: PDF generation does not fetch remote images or fonts. Site code can turn remote fetching on with the dpma_dompdf_options filter; if it does, the server requests those files from the sites hosting them when a PDF is built, which gives those sites the server\'s IP address and the address of each file requested.', 'dantian-policy-management' );
			default:
				return '';
		}
	}

	/**
	 * How long a store keeps data, in words.
	 *
	 * @param array<string, mixed> $store Store.
	 * @return string
	 */
	public static function retention_phrase( array $store ): string {
		$retention = (array) ( $store['retention'] ?? array() );

		if ( isset( $retention['option'] ) ) {
			$days = Cron::retention_days( (string) $retention['option'] );
			if ( $days <= 0 ) {
				return __( 'kept indefinitely', 'dantian-policy-management' );
			}
			return sprintf(
				/* translators: %s: number of days, formatted for the site locale. */
				_n( 'deleted after %s day', 'deleted after %s days', $days, 'dantian-policy-management' ),
				number_format_i18n( $days )
			);
		}

		if ( isset( $retention['ttl'] ) ) {
			return sprintf(
				/* translators: %s: a duration, e.g. "24 hours" or "60 days". */
				__( 'kept for up to %s', 'dantian-policy-management' ),
				self::duration( (int) $retention['ttl'] )
			);
		}

		if ( isset( $retention['purge'] ) ) {
			switch ( $retention['purge'] ) {
				case 'snapshot_limit':
					$limit = absint( get_option( 'dpma_version_snapshot_limit', Versioning::DEFAULT_SNAPSHOT_LIMIT ) );
					if ( $limit <= 0 ) {
						return __( 'kept indefinitely as part of the document\'s compliance history (a Version Snapshot Limit under Settings → Content Management deletes older versions)', 'dantian-policy-management' );
					}
					return sprintf(
						/* translators: %s: maximum number of version snapshots kept per document, formatted for the site locale. */
						_n( 'only the newest %s saved version of each document is kept (Settings → Content Management → Version Snapshot Limit)', 'only the newest %s saved versions of each document are kept (Settings → Content Management → Version Snapshot Limit)', $limit, 'dantian-policy-management' ),
						number_format_i18n( $limit )
					);
				case 'bulk_reminder_drain':
					return __( 'kept only until the queued emails are sent, normally within minutes', 'dantian-policy-management' );
				case 'scheduled_reminder_send':
					return __( 'kept until the scheduled send time, which can be at most one year ahead, then queued and sent', 'dantian-policy-management' );
				case 'review_outcome_max_age':
					$days = Cron::retention_days( 'dpma_edit_suggestions_retention_days' );
					if ( $days <= 0 ) {
						return __( 'kept until the document is next saved after its author has seen it (the Edit Suggestion Retention setting is 0, so older decisions are not deleted)', 'dantian-policy-management' );
					}
					return sprintf(
						/* translators: %s: number of days, formatted for the site locale. */
						_n( 'removed when the document is next saved after its author has seen it, and deleted after %s day at most (the Edit Suggestion Retention setting)', 'removed when the document is next saved after its author has seen it, and deleted after %s days at most (the Edit Suggestion Retention setting)', $days, 'dantian-policy-management' ),
						number_format_i18n( $days )
					);
				case 'expired_compq_attempts':
					return __( 'cleared when the person passes, and deleted by the weekly cleanup once the waiting period has ended', 'dantian-policy-management' );
				case 'view_throttle_window':
					return __( 'deleted by the hourly cleanup once its repeat-view window (10 seconds by default) has ended', 'dantian-policy-management' );
				case 'search_suggestion_pool':
					return __( 'rebuilt weekly and kept for up to 8 days, and deleted as soon as search history is deleted or erased', 'dantian-policy-management' );
				case 'staged_apply_lapse':
					return __( 'kept for up to an hour, then deleted by the daily cleanup', 'dantian-policy-management' );
				case 'notice_window':
					return __( 'shown once, or removed by the daily cleanup after five minutes', 'dantian-policy-management' );
				case 'browser_cache_window':
					return __( 'used for up to five minutes; removed the next time the browser opens a page that uses the plugin\'s search or documents, and otherwise kept until the visitor clears site data', 'dantian-policy-management' );
				case 'suggestion_pending':
					return __( 'kept while the suggestion is pending; a copy whose suggestion has been decided or deleted is removed by the daily cleanup', 'dantian-policy-management' );
			}
		}

		switch ( $retention['indefinite'] ?? '' ) {
			case 'until_removed':
				return __( 'kept until the person removes it or their data is erased', 'dantian-policy-management' );
			case 'with_event_log_entry':
				return __( 'kept as long as the event log entry it belongs to, and deleted with it', 'dantian-policy-management' );
			case 'compliance_history':
				return __( 'kept as part of the document\'s compliance history; the person\'s identity is removed if their data is erased', 'dantian-policy-management' );
			case 'until_decided':
				return __( 'kept until the change is approved, rejected or withdrawn', 'dantian-policy-management' );
			case 'until_account_deleted':
				return __( 'kept while the assignment stands, and removed when the user account is deleted', 'dantian-policy-management' );
			case 'until_scheduled':
				return __( 'kept until the scheduled version takes effect or the schedule is cancelled — or, when the document was changed after it was scheduled, until an editor resolves the conflict, or, when the schedule cannot be verified, until an editor reschedules or cancels it', 'dantian-policy-management' );
			case 'document_revision':
				return __( 'kept with the document\'s revisions until the revision or the document is deleted; the person\'s identity is removed if their data is erased', 'dantian-policy-management' );
			case 'audience_semantics':
				return __( 'kept while the list exists', 'dantian-policy-management' );
			case 'setting':
				return __( 'kept until the administrator changes it', 'dantian-policy-management' );
			case 'until_erasure_request':
				return sprintf(
					/* translators: 1: maximum number of email addresses kept, 2: maximum number of former accounts kept for each address; both formatted for the site locale. */
					__( 'kept until an erasure request for that email address is completed; only the %1$s most recently recorded email addresses are kept (up to %2$s former accounts each)', 'dantian-policy-management' ),
					number_format_i18n( self::DELETED_ACCOUNTS_MAX ),
					number_format_i18n( self::DELETED_ACCOUNT_IDS_MAX )
				);
		}

		return '';
	}

	/**
	 * The "How long we keep data" line for a store.
	 *
	 * @param string               $id    Store id.
	 * @param array<string, mixed> $store Store.
	 * @return string
	 */
	public static function retention_line( string $id, array $store ): string {
		$names = array(
			'ack_rows'          => __( 'Acknowledgement records', 'dantian-policy-management' ),
			'edit_suggestions'  => __( 'Edit suggestions', 'dantian-policy-management' ),
			'faq_feedback'      => __( 'FAQ feedback', 'dantian-policy-management' ),
			'pdf_downloads'     => __( 'PDF download logs', 'dantian-policy-management' ),
			'view_logs'         => __( 'View logs', 'dantian-policy-management' ),
			'search_logs'       => __( 'Search logs', 'dantian-policy-management' ),
			'event_log'         => __( 'Governance event log', 'dantian-policy-management' ),
			'version_snapshots' => __( 'Document version snapshots', 'dantian-policy-management' ),
		);
		$line = sprintf(
			/* translators: 1: kind of data, e.g. "Search logs", 2: how long it is kept, e.g. "deleted after 90 days". */
			__( '%1$s: %2$s.', 'dantian-policy-management' ),
			$names[ $id ] ?? self::label( $id ),
			self::retention_phrase( $store )
		);

		// S7-1 — erasure and correction records are exempt from the window.
		if ( 'event_log' === $id ) {
			$line .= ' ' . __( 'Entries that record an erasure or a correction are kept indefinitely, so a changed record can always be explained. Each records the user ID of the staff member who made the erasure or correction, not the person whose data it was; that ID is removed if the staff member\'s own data is erased.', 'dantian-policy-management' );
		}

		// PHP-B06 — the acknowledgement window prunes superseded rows only.
		if ( 'ack_rows' === $id && Cron::retention_days( 'dpma_ack_retention_days' ) > 0 ) {
			$line .= ' ' . __( 'Only earlier acknowledgements a person has since renewed are deleted; each person\'s most recent acknowledgement of a document is always kept.', 'dantian-policy-management' );
		}
		return $line;
	}

	/**
	 * A duration in words (days, hours or minutes).
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	private static function duration( int $seconds ): string {
		// Whole days only above one day: exactly one day reads "24 hours" on purpose.
		// Literals, not DAY_IN_SECONDS: see SEARCH_SUGGEST_POOL_MAX_AGE.
		if ( $seconds > 86400 && 0 === $seconds % 86400 ) {
			$n = intdiv( $seconds, 86400 );
			/* translators: %s: number of days. */
			return sprintf( _n( '%s day', '%s days', $n, 'dantian-policy-management' ), number_format_i18n( $n ) );
		}
		if ( $seconds >= 3600 ) {
			$n = intdiv( $seconds, 3600 );
			/* translators: %s: number of hours. */
			return sprintf( _n( '%s hour', '%s hours', $n, 'dantian-policy-management' ), number_format_i18n( $n ) );
		}
		$n = max( 1, intdiv( $seconds, 60 ) );
		/* translators: %s: number of minutes. */
		return sprintf( _n( '%s minute', '%s minutes', $n, 'dantian-policy-management' ), number_format_i18n( $n ) );
	}

	/**
	 * Translated eraser message for a retained store.
	 *
	 * @param string $why Reason id.
	 * @return string
	 */
	public static function retain_message( string $why ): string {
		switch ( $why ) {
			case 'audience_semantics':
				return __( 'Audience-list memberships naming this person were kept: removing them would change who is required to acknowledge a policy. An administrator can remove the person from each list.', 'dantian-policy-management' );
			case 'authority_assignment':
				return __( 'Document owner assignments naming this person were kept: removing them would leave documents with no reviewer or approver. An administrator can reassign them; they are removed when the user account is deleted.', 'dantian-policy-management' );
			default:
				return __( 'Some records naming this person were kept because they are needed for the site\'s compliance records.', 'dantian-policy-management' );
		}
	}
}
