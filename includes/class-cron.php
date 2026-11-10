<?php
/**
 * Cron Manager
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-atomic.php';

/**
 * Class Cron
 *
 * Handles scheduled tasks for acknowledgement reminders and cleanup.
 */
class Cron {

	/**
	 * Default retention window, in days, for each automatically pruned
	 * surface. 0 = keep indefinitely.
	 *
	 * Single source of truth: the settings registration (the saved-option
	 * default), the daily retention sweep, and the suggested privacy-policy text all
	 * read these through retention_days() / this constant, so what the admin
	 * sees, what is deleted, and what the privacy policy states cannot drift.
	 *
	 * The acknowledgement record is the compliance audit trail, so it defaults
	 * to 0 (keep indefinitely).
	 *
	 * @var array<string,int>
	 */
	public const RETENTION_DEFAULTS = array(
		'dpma_ack_retention_days'              => 0,
		'dpma_edit_suggestions_retention_days' => 730,
		'dpma_faq_feedback_retention_days'     => 365,
		'dpma_pdf_downloads_retention_days'    => 90,
		'dpma_search_log_retention_days'       => 90,
		'dpma_view_log_retention_days'         => 90,
		// PRIV-18 — pruned nightly by Event_Log::prune(), not the daily retention sweep.
		'dpma_event_log_retention_days'        => 30,
	);

	/**
	 * Effective retention window for one of the RETENTION_DEFAULTS options.
	 *
	 * Resolution order: saved setting, then the built-in default, then the
	 * option-named filter for programmatic overrides. The filter name is the
	 * option name, so the method only applies it for an option RETENTION_DEFAULTS
	 * lists; any other name is not a retention window and reads as 0 (keep
	 * indefinitely, never prune) without touching the option or running a hook.
	 *
	 * @param string $option One of the RETENTION_DEFAULTS option names.
	 * @return int Days to keep records; 0 = keep indefinitely.
	 */
	public static function retention_days( string $option ): int {
		$fallback = self::RETENTION_DEFAULTS[ $option ] ?? null;
		if ( null === $fallback ) {
			return 0;
		}

		$days = (int) get_option( $option, $fallback );

		// One literal arm per RETENTION_DEFAULTS key: each public filter is applied
		// by its own name, never by a name built from a variable.
		return (int) match ( $option ) {
			'dpma_ack_retention_days'              => apply_filters( 'dpma_ack_retention_days', $days ),
			'dpma_edit_suggestions_retention_days' => apply_filters( 'dpma_edit_suggestions_retention_days', $days ),
			'dpma_faq_feedback_retention_days'     => apply_filters( 'dpma_faq_feedback_retention_days', $days ),
			'dpma_pdf_downloads_retention_days'    => apply_filters( 'dpma_pdf_downloads_retention_days', $days ),
			'dpma_search_log_retention_days'       => apply_filters( 'dpma_search_log_retention_days', $days ),
			'dpma_view_log_retention_days'         => apply_filters( 'dpma_view_log_retention_days', $days ),
			'dpma_event_log_retention_days'        => apply_filters( 'dpma_event_log_retention_days', $days ),
			default                                => $days,
		};
	}

	/**
	 * Read a saved "days before" reminder schedule, honouring an empty list.
	 *
	 * The settings fields for these schedules say "Leave blank to disable", and a
	 * blank field is stored as an empty array. A saved list — even an empty one —
	 * is therefore honoured as-is (empty = no reminders of that kind). Only an
	 * option that was never saved, or a legacy non-array value, falls back to the
	 * default. A plain get_option( $option, $fallback ) cannot make that
	 * distinction, because a saved `array()` is returned as `array()` while the
	 * `is_array` fallback then discarded it.
	 *
	 * @param string $option   Option name holding the day list.
	 * @param array  $fallback Day list used when the option was never saved or is not an array.
	 * @return int[] Lead-time days as integers; empty when the admin switched the schedule off.
	 */
	public static function stored_day_list( string $option, array $fallback ): array {
		$stored = get_option( $option, false );

		return array_values( array_map( 'intval', is_array( $stored ) ? $stored : $fallback ) );
	}

	/**
	 * Single source of truth for every cron hook this plugin registers.
	 *
	 * Both schedule_events() and Deactivator::clear_scheduled_events() consume
	 * this list; new hooks must be added here so registration and teardown stay
	 * in lockstep.
	 *
	 * @var string[]
	 */
	// F7-12: dpma_import_run_chunk and dpma_cleanup_run_chunk were removed —
	// they were never scheduled, registered or fired anywhere in either variant,
	// so Deactivator was clearing two hooks that did not exist while a comment
	// asserted File_Import registered them. dpma_import_job_gc is real (wired in
	// __construct() against File_Import::gc_stale_extract_dirs) and stays.
	public const HOOKS = array(
		'dpma_daily_acknowledgement_check',
		'dpma_send_ack_reminders',
		'dpma_cleanup_search_logs',
		'dpma_daily_review_check',
		'dpma_annual_compliance_check',
		'dpma_flush_view_buffer',
		// Import job GC (File_Import::gc_stale_extract_dirs, wired in __construct).
		'dpma_import_job_gc',
		// Event log retention prune (Event_Log::prune). Added 2026-05-18 to
		// match the P4 wiring of Event_Log::maybe_create_table() in the
		// activator — without a prune hook the structured audit table grows
		// unbounded after the table starts being populated.
		'dpma_event_log_prune',
		// F3-10: single-event drain for queued bulk acknowledgement reminders
		// (Acknowledgements_Admin enqueues past the inline threshold through
		// Bulk_Reminder_Queue::enqueue(); Bulk_Reminder_Queue::drain_bulk_reminder_queue
		// sends, wired in __construct). Listed here so
		// Deactivator::clear_scheduled_events() clears a pending drain.
		'dpma_drain_bulk_reminders',
		// PERF-N4: single-event drain for queued acknowledgement-invalidation emails
		// (Email::notify_acknowledgements_invalidated enqueues; Email::drain_invalidation_queue sends).
		// Listed here so Deactivator::clear_scheduled_events() clears a pending drain on deactivation.
		'dpma_drain_ack_invalidations',
		// D-4: daily sweep of the async job pipeline (Async_Jobs::gc_daily) —
		// expired jobs and their files, stalled jobs, orphaned work folders.
		'dpma_jobs_gc',
		// F-S13-02: single no-args event that carries pending upgrade work
		// (Activator::PENDING_UPGRADE_HOOK, Activator::maybe_upgrade()) when no
		// administrator loads wp-admin. Listed so deactivation clears it.
		'dpma_run_pending_upgrade',
		// The daily registry retention sweep (run_registry_retention;
		// self::REGISTRY_RETENTION_HOOK).
		'dpma_registry_retention',
		// D-8 P-5: the daily audience-storage health check
		// (self::AUDIENCE_HEALTH_HOOK, run_audience_health_check()).
		'dpma_audience_health_check',
		// F-S55-04: the one-off rebuild of the "Did you mean" candidate pool, queued by
		// a sparse search that finds no usable pool and by switching log-derived
		// suggestions on (REST_API::schedule_search_suggestion_pool_rebuild(), handled
		// by REST_API::rebuild_search_suggestion_pool()). No arguments.
		'dpma_rebuild_search_suggest_pool',
	);

	/**
	 * Hook of the daily registry retention sweep.
	 *
	 * @var string
	 */
	public const REGISTRY_RETENTION_HOOK = 'dpma_registry_retention';

	/**
	 * Hook of the daily audience-storage health check (D-8 P-5).
	 *
	 * @var string
	 */
	public const AUDIENCE_HEALTH_HOOK = 'dpma_audience_health_check';

	/**
	 * Option holding the health check's last result: one array, not autoloaded,
	 * read only by the Site Health test `dpma_audience_storage`.
	 *
	 * @var string
	 */
	public const AUDIENCE_HEALTH_OPTION = 'dpma_audience_health';

	/**
	 * Option holding check E's cursor (the last post it has compared) and the
	 * tallies so far, until a pass over every row finishes. Not autoloaded.
	 *
	 * @var string
	 */
	public const AUDIENCE_HEALTH_CURSOR_OPTION = 'dpma_audience_health_cursor';

	/**
	 * Ids kept as a sample for each check.
	 *
	 * @var int
	 */
	private const AUDIENCE_HEALTH_SAMPLE = 10;

	/**
	 * Removed roles kept in the stored result (all of them are counted).
	 *
	 * @var int
	 */
	private const AUDIENCE_HEALTH_ROLES = 20;

	/**
	 * Seconds one run may spend on check E before it carries the cursor to the
	 * next day. The first chunk always runs.
	 *
	 * @var float
	 */
	private static float $parity_seconds = 2.0;

	/**
	 * Seconds one retention run may spend purging one table before it leaves the
	 * rest to the next day's run (F-S23-01). The first page always runs.
	 *
	 * @var float
	 */
	private static float $purge_seconds = 4.0;

	/**
	 * Rows one retention page selects and deletes (F-S23-01).
	 */
	private const PURGE_PAGE = 1000;

	/**
	 * Meta rows compared per chunk of check E.
	 *
	 * @var int
	 */
	private static int $parity_chunk = 500;

	/**
	 * How long the mail-queue drain event may be overdue before a normal request
	 * advances the queue itself (see {@see Cron::maybe_advance_mail_queue()}).
	 *
	 * @var int
	 */
	public const MAIL_QUEUE_OVERDUE_SECONDS = 60;

	/**
	 * How the registry retention sweep enforces each store's declared retention:
	 * Privacy_Registry store id => the method of this class that applies it.
	 *
	 * Retention used to be enforced only where a feature happened
	 * to run (a compliance queue purged only on a reminder day), so a feature
	 * that was off, or had nothing to send, kept data past what the registry
	 * declares. The sweep runs daily whatever is switched on, walks the registry
	 * and runs each store's method here; a feature's own pass becomes extra, not
	 * the mechanism.
	 *
	 * @var array<string,string>
	 */
	public const RETENTION_ENFORCEMENT = array(
		'pending_suggestion'        => 'reap_staged_suggestion_copies',
		// F-S6-01 — the editor-mode apply record is honoured for an hour; a lapsed one is deleted daily.
		'pending_apply'             => 'reap_lapsed_apply_records',
		'reminder_ledger'           => 'prune_reminder_ledger',
		'compliance_reminder_queue' => 'cleanup_compliance_queue',
		'redirect_notices'          => 'purge_redirect_notices',
		// PV-F-S30-01 — a decision's window is the edit-suggestion retention setting, disclosed as "deleted after N days at most".
		'review_outcome'            => 'purge_old_review_outcomes',
		// RA-PRIV-S1-05 — the tables whose window is a setting, purged daily.
		'ack_rows'                  => 'purge_option_window_tables',
		'edit_suggestions'          => 'purge_option_window_tables',
		'faq_feedback'              => 'purge_option_window_tables',
		'pdf_downloads'             => 'purge_option_window_tables',
		'view_logs'                 => 'purge_option_window_tables',
		'search_logs'               => 'purge_option_window_tables',
	);

	/**
	 * Stores whose declared retention is enforced by something other than the
	 * registry sweep, and what — each a mechanism that runs whatever features are
	 * switched on. Together with RETENTION_ENFORCEMENT this accounts for every
	 * `ttl`, `purge` and `option` (settings window) retention in Privacy_Registry;
	 * a unit test fails on one that is in neither (PV-F-S31-02), and on a
	 * settings window enforced less often than daily (RA-PRIV-S1-05).
	 *
	 * @var array<string,string>
	 */
	public const RETENTION_ENFORCED_ELSEWHERE = array(
		'event_log'                => 'Event_Log::prune() on the daily dpma_event_log_prune event.',
		'version_snapshots'        => 'Versioning trims a document\'s snapshots to the limit each time it saves one for that document.',
		'view_throttle'            => 'FAQ_Feedback::purge_view_throttle() on the hourly dpma_flush_view_buffer event.',
		'compq_attempts'           => 'purge_expired_compq_attempts() on the weekly dpma_cleanup_search_logs event.',
		'search_suggestion_pool'   => 'REST_API::rebuild_search_suggestion_pool() on the weekly dpma_cleanup_search_logs event replaces it (or deletes it when log-derived suggestions are off); a pool older than its TTL is never served (a search that finds none queues a one-off dpma_rebuild_search_suggest_pool rebuild), and forget_search_suggestion_pool() rebuilds it in the request that purges or erases search-log rows.',
		'bulk_reminder_queue'      => 'Bulk_Reminder_Queue drains it; heal_bulk_reminders() re-arms a lost drain hourly.',
		'scheduled_bulk_reminders' => 'Bulk_Reminder_Queue::run_scheduled_reminder() at the send time; heal_bulk_reminders() re-arms a lost event hourly.',
		'async_job_files'          => 'Async_Jobs::gc_daily() on the daily dpma_jobs_gc event.',
		'pdf_cache'                => 'PDF_Manager::gc_pdf_cache() on the daily dpma_daily_review_check event.',
		'async_jobs'               => 'Async_Jobs::gc_daily() on the daily dpma_jobs_gc event.',
		'rate_limit_counters'      => 'Rate_Limit::purge_expired() on the hourly dpma_flush_view_buffer event removes the expired ones where there is no persistent object cache; with one, they expire there.',
		'action_notices'           => 'Transients: WordPress expires them.',
		'file_import_session'      => 'Transients: WordPress expires them.',
		'listing_caches'         => 'Transients: WordPress expires them.',
		'browser_search_cache'     => 'Kept in the visitor\'s browser, which expires it.',
		'cookie_faq_throttle'      => 'A cookie: the visitor\'s browser expires it.',
	);

	/**
	 * Single-event hooks that are scheduled WITH arguments.
	 *
	 * WordPress matches a scheduled event on hook AND args, so the no-args
	 * wp_clear_scheduled_hook() the Deactivator runs over HOOKS cannot remove
	 * them; they are cleared by hook with wp_unschedule_hook() instead. Together
	 * with HOOKS this is every hook the plugin passes to wp_schedule_single_event()
	 * (the no-args drains are already in HOOKS), and a test fails when a scheduled
	 * single event is in neither — so registration and teardown stay in lockstep.
	 * Add a new args-bearing single event here, not to a list elsewhere.
	 *
	 * @var string[]
	 */
	public const SINGLE_EVENT_HOOKS = array(
		// Scheduled by Versioning::maybe_schedule_pending_version(), with the post ID as its one argument.
		'dpma_apply_scheduled_version',
		// Bulk_Reminder_Queue::schedule() schedules, ::run_scheduled_reminder handles
		// (wired in __construct) — args: array( $schedule_id ); the recipients are in
		// the registered dpma_scheduled_bulk_reminders option (PV-F-S10-01). Events
		// created before that carry array( $user_ids, $document_id ) and still run.
		// A literal on purpose (F-S20-05): the main plugin file calls unschedule_all()
		// before any autoloader exists, and uninstall.php reads this list with none, so
		// the list cannot name a class. Privacy_Registry::EVENT_SCHEDULED_BULK_REMINDER
		// is the name every other file uses; a test pins the two together.
		'dpma_send_scheduled_bulk_reminder',
		// Meta_Fields hold fallback (R-01) — args: array( $post_id ).
		'dpma_send_owed_approval_notice',
		// D-4: one async job's next tick (Async_Jobs::run_tick) — args: array( $job_id ).
		'dpma_job_tick',
		// F-S18-02 / S41-01: the background rebuild of a whole-library aggregate (the
		// dashboard widget's outstanding-users figure, the Compliance Overview KPIs,
		// the Acknowledgements tab's rows) that a reader found stale or aged;
		// Acknowledgements::KPI_REFRESH_HOOK, handled by refresh_kpi_caches() — args:
		// array( $cache_key ). An event queued before the key was added has no args and
		// is cleared by the same wp_unschedule_hook().
		'dpma_refresh_kpis',
	);

	/**
	 * Option key for the acknowledgement-reminder sent-ledger.
	 *
	 * Records which cadence reminders have already been sent for each
	 * acknowledgement cycle, keyed by user + document + cadence day + expiry
	 * date, so the daily reminder dispatch is idempotent: a given cadence
	 * reminder is sent at most once per acknowledgement cycle, no matter how
	 * many times (or how many cron hooks) the dispatch runs in a day.
	 *
	 * @var string
	 */
	private const REMINDER_LEDGER_OPTION = Privacy_Registry::OPTION_REMINDER_LEDGER;

	/**
	 * The expiry reminder sweep's key in the `dpma_ack_sweep_marks` option.
	 *
	 * @var string
	 */
	private const SWEEP_EXPIRY = 'expiry';

	/**
	 * The overdue reminder sweep's key in the `dpma_ack_sweep_marks` option.
	 *
	 * @var string
	 */
	private const SWEEP_OVERDUE = 'overdue';

	/**
	 * The furthest back a reminder sweep looks, however old its mark ({@see self::sweep_since()}).
	 *
	 * @var int
	 */
	private const REMINDER_CATCH_UP_DAYS = 14;

	/**
	 * Days overdue at which an unrated document gets its one follow-up.
	 *
	 * Later than a Critical document's first follow-up (day 3): a document nobody
	 * rated must not be chased sooner than the ones rated most serious.
	 *
	 * @var int
	 */
	private const UNRATED_FOLLOW_UP_DAY = 7;

	/**
	 * The overdue "interval" of a document that gets one follow-up and no repeats.
	 *
	 * @var int
	 */
	private const OVERDUE_ONE_FOLLOW_UP = -1;

	/**
	 * Key formats of the reminder ledger and the compliance queue (PRIV-14).
	 *
	 * The keys carry the person's user ID, which makes both options personal
	 * data. The writers below build keys from these constants and
	 * ledger_key_user_id() / compliance_queue_key_user_id() read them back, so
	 * the eraser and the writer share one format.
	 *
	 * Ledger: `{user}_{document}_{days}_{expiry Ymd}`; an overdue reminder
	 * prefixes `od_`, an overdue reminder for a version-invalidated
	 * acknowledgement prefixes `odv_`.
	 */
	public const LEDGER_KEY_ACK                 = '%d_%d_%d_%s';
	public const LEDGER_KEY_OVERDUE             = 'od_';
	public const LEDGER_KEY_OVERDUE_INVALIDATED = 'odv_';
	public const COMPLIANCE_QUEUE_KEY           = 'compliance_%d_%d';

	/**
	 * Get the canonical list of cron hooks owned by this plugin.
	 *
	 * @return string[]
	 */
	public static function get_hooks(): array {
		return self::HOOKS;
	}

	/**
	 * Remove every cron event this plugin schedules, and reset its bootstrap guard.
	 *
	 * The one teardown both deactivation paths run: Deactivator::deactivate(), and
	 * the main file's mbstring-missing branch, which returns before the plugin
	 * boots (F-S1-02). Loading this file and running this method needs neither
	 * mbstring nor the plugin's constants or autoloader.
	 *
	 * HOOKS are cleared with wp_clear_scheduled_hook(), which removes every queued
	 * occurrence of those no-args hooks. WordPress matches a scheduled event on
	 * hook AND args, so that cannot touch an args-bearing single event queued for
	 * a SINGLE_EVENT_HOOKS hook: those carry a variable post ID / schedule ID, so
	 * there is no fixed $args to match, and wp_unschedule_hook() removes every
	 * queued event for a hook regardless of its arguments. Do not "simplify" the
	 * second loop back to wp_clear_scheduled_hook(): it would silently stop
	 * clearing them again.
	 *
	 * The one-shot bootstrap guard is reset as well: maybe_schedule_once() (on
	 * `init`) early-returns while `dpma_cron_bootstrapped` is set, so without this
	 * the front-end init path could never re-schedule after a reactivation —
	 * leaving the compliance jobs (ack reminders, expiry/review checks, log prune)
	 * unscheduled on a headless/CLI reactivation or front-end-only traffic until
	 * an admin next loads wp-admin.
	 *
	 * @return void
	 */
	public static function unschedule_all(): void {
		foreach ( self::HOOKS as $event ) {
			wp_clear_scheduled_hook( $event );
		}

		foreach ( self::SINGLE_EVENT_HOOKS as $event ) {
			wp_unschedule_hook( $event );
		}

		delete_option( 'dpma_cron_bootstrapped' );
	}

	/**
	 * Singleton instance
	 *
	 * @var Cron|null
	 */
	private static ?Cron $instance = null;

	/**
	 * Get singleton instance
	 *
	 * @return Cron
	 */
	public static function instance(): Cron {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		// S2-3: schedule on init (not just admin_init) so events are registered on
		// frontend-only sites where admins rarely log in. A one-shot option guard
		// prevents the wp_next_scheduled() DB lookup on every frontend page load.
		// admin_init hook retained for immediate scheduling on admin upgrades.
		add_action( 'init', array( $this, 'maybe_schedule_once' ), 1 );
		add_action( 'admin_init', array( $this, 'schedule_events' ) );
		add_action( 'dpma_daily_acknowledgement_check', array( $this, 'check_expiring_acknowledgements' ) );
		add_action( 'dpma_send_ack_reminders', array( $this, 'send_reminders' ) );
		// RA-PRIV-S1-05 — the table purge (purge_option_window_tables()) runs in the daily
		// registry retention sweep, and PV-F-S30-01 moved the approval-decision purge
		// there too (its window is a setting, disclosed in days). The weekly run
		// deletes expired quiz-attempt records (PRIV-03).
		add_action( 'dpma_cleanup_search_logs', array( __CLASS__, 'purge_expired_compq_attempts' ) );
		// F-S47-01 — and the "Did you mean" candidate pool is precomputed from the
		// search log, so a sparse search does not aggregate 90 days of rows.
		add_action( 'dpma_cleanup_search_logs', array( REST_API::class, 'rebuild_search_suggestion_pool' ) );
		// F-S55-04 — a search that finds no usable pool never aggregates inline: it
		// queues this one-off event instead, and switching the setting on primes the
		// pool the same way.
		add_action( 'dpma_rebuild_search_suggest_pool', array( REST_API::class, 'rebuild_search_suggestion_pool' ) );
		add_action( 'update_option_dpma_search_suggest_from_log', array( REST_API::class, 'schedule_pool_rebuild_when_switched_on' ), 10, 2 );
		add_action( 'add_option_dpma_search_suggest_from_log', array( REST_API::class, 'schedule_pool_rebuild_when_added_on' ), 10, 2 );
		add_action( 'dpma_annual_compliance_check', array( $this, 'check_annual_compliance' ) );
		add_action( 'dpma_daily_review_check', array( $this, 'check_review_reminders' ) );
		// Import-sandbox GC (File_Import::gc_stale_extract_dirs). Registered here in
		// all contexts so wp-cron can fire dpma_import_job_gc on the front end too.
		add_action( 'dpma_import_job_gc', array( '\\Dpma\\File_Import', 'gc_stale_extract_dirs' ) );
		// Event log retention prune (Event_Log::prune). Registered here in all
		// contexts so wp-cron can fire dpma_event_log_prune on the front end too —
		// the WP-Cron request that fires this event never runs schedule_events().
		add_action( 'dpma_event_log_prune', array( '\\Dpma\\Event_Log', 'prune' ) );
		// D-9 / PF-F27-3 — expired repeat-view throttle rows go on the existing
		// hourly event (View_Counter owns its main callback); no new event, so
		// nothing new for the Deactivator to tear down.
		add_action( 'dpma_flush_view_buffer', array( '\\Dpma\\FAQ_Feedback', 'purge_view_throttle' ) );
		// S54-01 — expired rate-limit counters (transient pairs in wp_options on a host with
		// no persistent object cache) go on the same hourly event.
		add_action( 'dpma_flush_view_buffer', array( '\\Dpma\\Rate_Limit', 'purge_expired' ) );
		// D-4 — the async job pipeline's events, wired in all contexts so the
		// WP-Cron request that fires them (which never runs admin code) runs them.
		add_action( 'dpma_job_tick', array( '\\Dpma\\Async_Jobs', 'run_tick' ) );
		add_action( 'dpma_jobs_gc', array( '\\Dpma\\Async_Jobs', 'gc_daily' ) );
		// OOS-PHP-01 — the bulk-reminder drain and the scheduled-send callback, wired
		// in all contexts. They used to be hooked by Admin\Acknowledgements_Admin,
		// which exists only when is_admin() is true, so the WP-Cron request that
		// fires them ran neither and every queued or scheduled reminder was lost.
		add_action( 'dpma_drain_bulk_reminders', array( '\\Dpma\\Bulk_Reminder_Queue', 'drain_bulk_reminder_queue' ) );
		add_action( Privacy_Registry::EVENT_SCHEDULED_BULK_REMINDER, array( '\\Dpma\\Bulk_Reminder_Queue', 'run_scheduled_reminder' ), 10, 1 );
		// F-S30-01 / F-S32-03 — the one mail queue also carries the scheduled reminder
		// sweeps and the acknowledgement confirmations. When its cron event is overdue
		// (WP-Cron not firing) a normal request advances it at shutdown; the check is
		// one read of the autoloaded cron option, and the queue class loads only then.
		add_action( 'shutdown', array( __CLASS__, 'maybe_advance_mail_queue' ) );
		// The registry retention sweep, wired in all contexts: the
		// WP-Cron request that fires it never runs admin code.
		add_action( self::REGISTRY_RETENTION_HOOK, array( __CLASS__, 'run_registry_retention' ) );
		// F-S18-02 — the stale-aggregate refresh, wired in all contexts for the same reason.
		add_action( Acknowledgements::KPI_REFRESH_HOOK, array( __CLASS__, 'refresh_kpi_caches' ) );
		// D-8 P-5 — the daily audience-storage check, wired in all contexts for the same reason.
		add_action( self::AUDIENCE_HEALTH_HOOK, array( __CLASS__, 'run_audience_health_check' ) );
	}

	/**
	 * Rebuild the whole-library aggregates a reader found stale or aged.
	 *
	 * Readers serve the old figures with their as-of time and queue one event per
	 * aggregate they read ({@see Acknowledgements::kpi_cache_read()}), naming it in
	 * `$key`. Each is rebuilt only when it needs it ({@see self::kpi_keys_due()}),
	 * each stamped with the generation current when its build began. They live in
	 * admin classes, which a cron request does not load.
	 *
	 * @param string $key Cache key the reader found stale; empty for an event queued
	 *                    before the key was carried, which rebuilds all three.
	 * @return void
	 */
	public static function refresh_kpi_caches( string $key = '' ): void {
		self::load_kpi_admin_classes();

		$due = self::kpi_keys_due( $key );

		if ( in_array( Acknowledgements::OUTSTANDING_COUNT_CACHE_KEY, $due, true ) ) {
			Admin\Dashboard_Widget::refresh_counts();
		}
		if ( in_array( Acknowledgements::OVERVIEW_KPI_CACHE_KEY, $due, true ) ) {
			Admin\Compliance_Overview::instance()->refresh_kpis();
		}
		if ( in_array( Acknowledgements::OVERVIEW_ROWS_CACHE_KEY, $due, true ) ) {
			Admin\Acknowledgements_List_Table::refresh_rows_cache();
		}
	}

	/**
	 * The aggregates a refresh event has work for.
	 *
	 * One pass builds all three, so all three pass the soft age together and a
	 * reader of one finds only that one wanting a rebuild. An aggregate is rebuilt
	 * when it is stored under an older generation (a bump refreshes every stored
	 * copy, once: a second event queued meanwhile finds them current), or when it
	 * is the one named and is cold or past the soft age. A cold sibling is left to
	 * its own reader. An empty or unknown key means all three.
	 *
	 * @param string $key Cache key the event names.
	 * @return string[] Cache keys.
	 */
	private static function kpi_keys_due( string $key ): array {
		$all = array(
			Acknowledgements::OVERVIEW_KPI_CACHE_KEY,
			Acknowledgements::OVERVIEW_ROWS_CACHE_KEY,
			Acknowledgements::OUTSTANDING_COUNT_CACHE_KEY,
		);
		if ( ! in_array( $key, $all, true ) ) {
			return $all;
		}

		$generation = Acknowledgements::kpi_generation();
		$due        = array();
		foreach ( $all as $candidate ) {
			$entry  = get_transient( $candidate );
			$stored = is_array( $entry ) && array_key_exists( 'value', $entry ) && isset( $entry['generation'], $entry['generated_at'] );

			if ( $stored && (string) $entry['generation'] !== $generation ) {
				$due[] = $candidate;
			} elseif ( $candidate === $key && ( ! $stored || ( time() - (int) $entry['generated_at'] ) > Acknowledgements::KPI_SOFT_TTL ) ) {
				$due[] = $candidate;
			}
		}

		return $due;
	}

	/**
	 * Load the admin classes that own the whole-library KPI aggregates.
	 *
	 * A cron request does not load the admin tree.
	 *
	 * @return void
	 */
	private static function load_kpi_admin_classes(): void {
		foreach ( array( 'class-acknowledgements-admin.php', 'class-dashboard-widget.php', 'class-compliance-overview.php' ) as $file ) {
			require_once __DIR__ . '/admin/' . $file;
		}
	}

	/**
	 * Bootstrap cron events on the first init call after activation or upgrade.
	 * Uses a one-shot option so wp_next_scheduled() DB lookups don't run on every
	 * frontend page load — only on the first request after a fresh install.
	 */
	public function maybe_schedule_once(): void {
		// ADV-B1 — self-heal, not a one-shot. Events are scheduled on activation,
		// but anything that unschedules one afterwards (a cron-cleanup plugin, a
		// failed run, WP-CLI) would otherwise kill that job permanently —
		// silently, for compliance reminders. Re-verify on init, throttled to at
		// most once per hour so the wp_next_scheduled() lookups in
		// schedule_events() do not run on every frontend page load. The stored
		// value doubles as the throttle timestamp and the bootstrap marker.
		$last = (int) get_option( 'dpma_cron_bootstrapped', 0 );
		if ( $last && ( time() - $last ) < HOUR_IN_SECONDS ) {
			return;
		}
		$this->schedule_events();
		self::heal_bulk_reminders();
		// Autoloaded: read on every init (front + admin) as the hourly self-heal
		// throttle, so it must ride the alloptions bootstrap query, not a per-request
		// DB read. (A `false` here would silently un-autoload it every hour.)
		update_option( 'dpma_cron_bootstrapped', time(), true );
	}

	/**
	 * PV-F-S10-02 — re-arm the bulk-reminder events when there is work waiting.
	 *
	 * The queue and the scheduled-reminders store are purged only by the events
	 * that send them (Privacy_Registry retention `bulk_reminder_drain` /
	 * `scheduled_reminder_send`), and nothing re-armed a lost one. Run here,
	 * behind maybe_schedule_once()'s hourly throttle, not in schedule_events():
	 * that also runs on every admin_init, and both options are autoload=false, so
	 * reading them there would cost a query on every wp-admin page. A parked row
	 * or a row the index does not name can be the only thing stored, and each holds
	 * user IDs, so the gate reads their names too (one prefix read each).
	 */
	private static function heal_bulk_reminders(): void {
		$queue     = get_option( Privacy_Registry::OPTION_BULK_REMINDER_QUEUE, array() );
		$scheduled = get_option( Privacy_Registry::OPTION_SCHEDULED_REMINDERS, array() );

		if ( ( is_array( $queue ) && ! empty( $queue ) ) || ( is_array( $scheduled ) && ! empty( $scheduled ) ) || Bulk_Reminder_Queue::has_spilled_work() || Bulk_Reminder_Queue::has_stored_rows() ) {
			Bulk_Reminder_Queue::self_heal();
		}
	}

	/**
	 * Schedule the plugin's recurring events.
	 *
	 * The wall-clock times below ("6:00am", "next sunday 2:00am") are the SITE's:
	 * strtotime() would read them in PHP's default zone, which WordPress pins to
	 * UTC, so on a site 12 hours ahead the 6am acknowledgement check and the 8am
	 * reminders would run in the evening and the off-peak jobs mid-afternoon.
	 * Clock::local_wall_time_ts() reads them in the site timezone.
	 */
	public function schedule_events(): void {
		if ( ! wp_next_scheduled( 'dpma_daily_acknowledgement_check' ) ) {
			wp_schedule_event( Clock::local_wall_time_ts( 'tomorrow 6:00am' ), 'daily', 'dpma_daily_acknowledgement_check' );
		}

		if ( ! wp_next_scheduled( 'dpma_send_ack_reminders' ) ) {
			wp_schedule_event( Clock::local_wall_time_ts( 'tomorrow 8:00am' ), 'daily', 'dpma_send_ack_reminders' );
		}

		if ( ! wp_next_scheduled( 'dpma_cleanup_search_logs' ) ) {
			wp_schedule_event( Clock::local_wall_time_ts( 'next sunday 2:00am' ), 'weekly', 'dpma_cleanup_search_logs' );
		}

		if ( ! wp_next_scheduled( 'dpma_daily_review_check' ) ) {
			wp_schedule_event( Clock::local_wall_time_ts( 'tomorrow 7:00am' ), 'daily', 'dpma_daily_review_check' );
		}

		// Schedule annual compliance check only if a date is set
		if ( get_option( 'dpma_annual_compliance_date', '' ) && ! wp_next_scheduled( 'dpma_annual_compliance_check' ) ) {
			wp_schedule_event( Clock::local_wall_time_ts( 'tomorrow 7:00am' ), 'daily', 'dpma_annual_compliance_check' );
		}

		// P4 remediation: prune the structured event log nightly. The window is
		// the dpma_event_log_retention_days setting (RETENTION_DEFAULTS: 30 days),
		// still filterable under the same name. Daily 4am off-peak; the prune
		// deletes in batches (Event_Log::PRUNE_BATCH) inside the one run, so we do
		// not need a chunked cron.
		if ( ! wp_next_scheduled( 'dpma_event_log_prune' ) ) {
			wp_schedule_event( Clock::local_wall_time_ts( 'tomorrow 4:00am' ), 'daily', 'dpma_event_log_prune' );
		}

		// Import-sandbox GC: sweep orphaned sandboxes in Private_Storage's import-tmp
		// folder, outside the web root where a place exists (and, until they drain,
		// its old place under uploads) left when a fatal/timeout hits between
		// extract and the inline cleanup. It also moves imported originals out of
		// the uploads folder once a place outside the web root exists. Daily off-peak;
		// hook name is reserved in self::HOOKS so Deactivator clears it.
		if ( ! wp_next_scheduled( 'dpma_import_job_gc' ) ) {
			wp_schedule_event( Clock::local_wall_time_ts( 'tomorrow 3:30am' ), 'daily', 'dpma_import_job_gc' );
		}

		// D-4: async job GC — expired jobs and files, stalled jobs, orphaned work
		// folders under uploads/dantian-policy-management/jobs/. Daily off-peak; each
		// job start also runs a small opportunistic pass.
		if ( ! wp_next_scheduled( 'dpma_jobs_gc' ) ) {
			wp_schedule_event( Clock::local_wall_time_ts( 'tomorrow 3:45am' ), 'daily', 'dpma_jobs_gc' );
		}

		// B-1: dpma_flush_view_buffer was already in self::HOOKS (teardown) but was
		// never scheduled here — its only re-arm path was View_Counter's admin_init
		// hook, so a frontend-only site (or anything that unschedules the event)
		// silently and permanently stopped flushing view analytics. Scheduled here
		// so it self-heals like every other hook via maybe_schedule_once()'s hourly
		// throttle. View_Counter still owns the callback; this class only owns
		// scheduling. M3: core's 'hourly' schedule — the plugin registers no
		// custom cron interval (a sub-15-minute recurring event on every install
		// is needless load on every site, and the flush feeds an admin
		// analytics screen, not a real-time surface).
		if ( ! wp_next_scheduled( 'dpma_flush_view_buffer' ) ) {
			wp_schedule_event( time(), 'hourly', 'dpma_flush_view_buffer' );
		}

		// The registry retention sweep: scheduled unconditionally, so
		// retention holds whatever features are switched on. Daily off-peak.
		if ( ! wp_next_scheduled( self::REGISTRY_RETENTION_HOOK ) ) {
			wp_schedule_event( Clock::local_wall_time_ts( 'tomorrow 3:15am' ), 'daily', self::REGISTRY_RETENTION_HOOK );
		}

		// D-8 P-5 — the audience-storage health check: a few indexed aggregates over
		// the role taxonomies, off-peak, so Site Health can show the result without
		// running them on a page load.
		if ( ! wp_next_scheduled( self::AUDIENCE_HEALTH_HOOK ) ) {
			wp_schedule_event( Clock::local_wall_time_ts( 'tomorrow 4:30am' ), 'daily', self::AUDIENCE_HEALTH_HOOK );
		}
	}

	/**
	 * The daily registry retention sweep.
	 *
	 * Walks Privacy_Registry's stores and applies each one's declared retention
	 * through RETENTION_ENFORCEMENT. Nothing here depends on a feature switch, a
	 * setting or a send: a store's retention holds because the store exists. A
	 * method shared by several stores runs once.
	 *
	 * @return void
	 */
	public static function run_registry_retention(): void {
		$ran = array();
		foreach ( array_keys( Privacy_Registry::stores() ) as $id ) {
			$method = self::RETENTION_ENFORCEMENT[ $id ] ?? '';
			if ( '' === $method || isset( $ran[ $method ] ) ) {
				continue;
			}
			$ran[ $method ] = true;
			self::dispatch_retention( $method );
		}
	}

	/**
	 * Run one RETENTION_ENFORCEMENT method by its literal name.
	 *
	 * A literal arm per RETENTION_ENFORCEMENT value; an unmapped name does nothing.
	 *
	 * @param string $method Enforcer method name.
	 * @return void
	 */
	private static function dispatch_retention( string $method ): void {
		match ( $method ) {
			'reap_staged_suggestion_copies' => self::reap_staged_suggestion_copies(),
			'reap_lapsed_apply_records'     => self::reap_lapsed_apply_records(),
			'prune_reminder_ledger'         => self::prune_reminder_ledger(),
			'cleanup_compliance_queue'      => self::cleanup_compliance_queue(),
			'purge_redirect_notices'        => self::purge_redirect_notices(),
			'purge_old_review_outcomes'     => self::purge_old_review_outcomes(),
			'purge_option_window_tables'    => self::purge_option_window_tables(),
			default                         => null,
		};
	}

	/**
	 * The daily audience-storage health check (D-8 P-5).
	 *
	 * The role taxonomies are the record of who may view a document or FAQ, and a post with no audience term is "missing state" that
	 * the visibility gate hides from everyone but the bypass roles. This is the one
	 * place that looks for the ways that record can be wrong, and keeps the answer
	 * in one non-autoloaded option for the Site Health test
	 * `dpma_audience_storage` to show (that test runs on a page load and must not
	 * run these queries itself). Everything asks the term tables directly: the
	 * taxonomies are detached from the post types (D-8b) and may not be registered
	 * in a cron request that has not reached `init`.
	 *
	 *   A. Missing state: a document/FAQ with no audience term.
	 *   B. The "any signed-in user" sentinel beside a role term.
	 *   C. Terms for roles WordPress no longer has (audience and acknowledgement).
	 *   D. Posts whose only role terms are such roles.
	 *   E. Parity with the shadow meta row, while it exists (one release).
	 *   F. Relationships pointing at something that is not a document or FAQ.
	 *
	 * E is budgeted ({@see self::$parity_seconds}) and resumes from a cursor, so a
	 * very large library is covered over several days rather than in one request.
	 *
	 * @return void
	 */
	public static function run_audience_health_check(): void {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! class_exists( Audience_Store::class ) ) {
			return;
		}

		$types   = Audience_Store::object_types();
		$counts  = array(
			'missing'                          => 0,
			'sentinel_and_roles'               => null,
			'removed_roles'                    => 0,
			'unregistered_only'                => null,
			'parity_roles_not_in_meta'         => 0,
			'parity_open_with_restricted_meta' => 0,
			'parity_count_mismatch'            => 0,
			'stray'                            => null,
		);
		$samples = array();

		list( $counts['missing'], $samples['missing'] ) = self::audience_health_missing( $types );

		// Role keys WordPress has now; the terms are slugs of sanitize_key()'d keys.
		$registered = array_values( array_unique( array_map( 'sanitize_key', array_map( 'strval', array_keys( wp_roles()->get_names() ) ) ) ) );

		list( $counts['sentinel_and_roles'], $samples['sentinel_and_roles'] ) = self::audience_health_sentinel_and_roles();
		list( $counts['unregistered_only'], $samples['unregistered_only'] )   = self::audience_health_unregistered_only( $registered );
		list( $counts['stray'], $samples['stray'] )                           = self::audience_health_stray( $types );

		$removed                = self::audience_health_removed_roles( $registered );
		$counts['removed_roles'] = count( $removed );

		$parity = self::audience_health_parity( $types );
		foreach ( $parity['counts'] as $key => $count ) {
			$counts[ $key ]  = $count;
			$samples[ $key ] = $parity['samples'][ $key ];
		}

		update_option(
			self::AUDIENCE_HEALTH_OPTION,
			array(
				'at'            => time(),
				'counts'        => $counts,
				'parity'        => array(
					'complete' => $parity['complete'],
					'through'  => $parity['through'],
				),
				'removed_roles' => array_slice( $removed, 0, self::AUDIENCE_HEALTH_ROLES ),
				'sample_ids'    => $samples,
			),
			false
		);
	}

	/**
	 * Check A: documents and FAQs with no audience term at all.
	 *
	 * @param string[] $types Document and FAQ post types.
	 * @return array{0:int,1:int[]} Count and a sample of post IDs.
	 */
	private static function audience_health_missing( array $types ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron-only aggregate over core term tables with no core API equivalent; the result is stored in a non-autoloaded option, so an object cache adds nothing. Identifiers bind via %i and values via prepare().

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i AS p WHERE p.post_type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) AND p.post_status NOT IN ( %s, %s ) AND NOT EXISTS ( SELECT 1 FROM %i AS r INNER JOIN %i AS x ON x.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id = p.ID AND x.taxonomy = %s )',
				array_merge( array( $wpdb->posts ), $types, array( 'auto-draft', 'trash', $wpdb->term_relationships, $wpdb->term_taxonomy, Audience_Store::TAXONOMY ) )
			)
		);
		if ( $count < 1 ) {
			return array( 0, array() );
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT p.ID FROM %i AS p WHERE p.post_type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) AND p.post_status NOT IN ( %s, %s ) AND NOT EXISTS ( SELECT 1 FROM %i AS r INNER JOIN %i AS x ON x.term_taxonomy_id = r.term_taxonomy_id WHERE r.object_id = p.ID AND x.taxonomy = %s ) ORDER BY p.ID ASC LIMIT %d',
				array_merge( array( $wpdb->posts ), $types, array( 'auto-draft', 'trash', $wpdb->term_relationships, $wpdb->term_taxonomy, Audience_Store::TAXONOMY, self::AUDIENCE_HEALTH_SAMPLE ) )
			)
		);

		return array( $count, self::health_ids( $ids ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Check B: a post carrying the "any signed-in user" sentinel and a role term.
	 *
	 * @return array{0:int,1:int[]} Count and a sample of post IDs.
	 */
	private static function audience_health_sentinel_and_roles(): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron-only aggregate over core term tables with no core API equivalent; the result is stored in a non-autoloaded option, so an object cache adds nothing. Identifiers bind via %i and values via prepare().

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ( SELECT r.object_id FROM %i AS r INNER JOIN %i AS x ON x.term_taxonomy_id = r.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = x.term_id WHERE x.taxonomy = %s GROUP BY r.object_id HAVING SUM( t.slug = %s ) > 0 AND SUM( t.slug <> %s ) > 0 ) AS q',
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$wpdb->terms,
				Audience_Store::TAXONOMY,
				Audience_Store::SENTINEL,
				Audience_Store::SENTINEL
			)
		);
		if ( $count < 1 ) {
			return array( 0, array() );
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT r.object_id FROM %i AS r INNER JOIN %i AS x ON x.term_taxonomy_id = r.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = x.term_id WHERE x.taxonomy = %s GROUP BY r.object_id HAVING SUM( t.slug = %s ) > 0 AND SUM( t.slug <> %s ) > 0 ORDER BY r.object_id ASC LIMIT %d',
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				$wpdb->terms,
				Audience_Store::TAXONOMY,
				Audience_Store::SENTINEL,
				Audience_Store::SENTINEL,
				self::AUDIENCE_HEALTH_SAMPLE
			)
		);

		return array( $count, self::health_ids( $ids ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Check C: role terms (audience and acknowledgement) for roles that no longer exist.
	 *
	 * A term is never removed with its role (that could open a restricted
	 * document), so this is the only place a removed role shows up.
	 *
	 * @param string[] $registered Role keys WordPress has now, sanitize_key()'d.
	 * @return array<int,array{taxonomy:string,slug:string,docs:int}> One entry per removed role and taxonomy.
	 */
	private static function audience_health_removed_roles( array $registered ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron-only GROUP BY over core term tables (no core API counts objects per term slug across two taxonomies); the result is stored in a non-autoloaded option, so an object cache adds nothing. Identifiers bind via %i and values via prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT x.taxonomy AS taxonomy, t.slug AS slug, COUNT( DISTINCT r.object_id ) AS docs FROM %i AS x INNER JOIN %i AS t ON t.term_id = x.term_id INNER JOIN %i AS r ON r.term_taxonomy_id = x.term_taxonomy_id WHERE x.taxonomy IN ( %s, %s ) AND t.slug <> %s GROUP BY x.taxonomy, t.slug ORDER BY x.taxonomy ASC, t.slug ASC',
				$wpdb->term_taxonomy,
				$wpdb->terms,
				$wpdb->term_relationships,
				Audience_Store::TAXONOMY,
				Ack_Role_Store::TAXONOMY,
				Audience_Store::SENTINEL
			)
		);

		$removed = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( in_array( (string) $row->slug, $registered, true ) ) {
				continue;
			}
			$removed[] = array(
				'taxonomy' => (string) $row->taxonomy,
				'slug'     => (string) $row->slug,
				'docs'     => (int) $row->docs,
			);
		}

		return $removed;
	}

	/**
	 * Check D: posts whose audience role terms are all for roles that no longer exist.
	 *
	 * Only the bypass roles can open them.
	 *
	 * @param string[] $registered Role keys WordPress has now, sanitize_key()'d.
	 * @return array{0:int,1:int[]} Count and a sample of post IDs.
	 */
	private static function audience_health_unregistered_only( array $registered ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron-only aggregate over core term tables with no core API equivalent; the result is stored in a non-autoloaded option, so an object cache adds nothing. Identifiers bind via %i and values via prepare().

		$roles = array() === $registered ? array( '' ) : $registered;

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ( SELECT r.object_id FROM %i AS r INNER JOIN %i AS x ON x.term_taxonomy_id = r.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = x.term_id WHERE x.taxonomy = %s AND t.slug <> %s GROUP BY r.object_id HAVING SUM( t.slug IN ( ' . implode( ', ', array_fill( 0, count( $roles ), '%s' ) ) . ' ) ) = 0 ) AS q',
				array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, Audience_Store::TAXONOMY, Audience_Store::SENTINEL ), $roles )
			)
		);
		if ( $count < 1 ) {
			return array( 0, array() );
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT r.object_id FROM %i AS r INNER JOIN %i AS x ON x.term_taxonomy_id = r.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = x.term_id WHERE x.taxonomy = %s AND t.slug <> %s GROUP BY r.object_id HAVING SUM( t.slug IN ( ' . implode( ', ', array_fill( 0, count( $roles ), '%s' ) ) . ' ) ) = 0 ORDER BY r.object_id ASC LIMIT %d',
				array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, Audience_Store::TAXONOMY, Audience_Store::SENTINEL ), $roles, array( self::AUDIENCE_HEALTH_SAMPLE ) )
			)
		);

		return array( $count, self::health_ids( $ids ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Check F: audience or acknowledgement relationships on something that is not
	 * a document or FAQ (a deleted post, a post of another type).
	 *
	 * @param string[] $types Document and FAQ post types.
	 * @return array{0:int,1:int[]} Count and a sample of object IDs.
	 */
	private static function audience_health_stray( array $types ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron-only aggregate over core term tables with no core API equivalent; the result is stored in a non-autoloaded option, so an object cache adds nothing. Identifiers bind via %i and values via prepare().

		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT( DISTINCT r.object_id ) FROM %i AS r INNER JOIN %i AS x ON x.term_taxonomy_id = r.term_taxonomy_id LEFT JOIN %i AS p ON p.ID = r.object_id WHERE x.taxonomy IN ( %s, %s ) AND ( p.ID IS NULL OR p.post_type NOT IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) )',
				array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->posts, Audience_Store::TAXONOMY, Ack_Role_Store::TAXONOMY ), $types )
			)
		);
		if ( $count < 1 ) {
			return array( 0, array() );
		}

		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT r.object_id FROM %i AS r INNER JOIN %i AS x ON x.term_taxonomy_id = r.term_taxonomy_id LEFT JOIN %i AS p ON p.ID = r.object_id WHERE x.taxonomy IN ( %s, %s ) AND ( p.ID IS NULL OR p.post_type NOT IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) ) ORDER BY r.object_id ASC LIMIT %d',
				array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->posts, Audience_Store::TAXONOMY, Ack_Role_Store::TAXONOMY ), $types, array( self::AUDIENCE_HEALTH_SAMPLE ) )
			)
		);

		return array( $count, self::health_ids( $ids ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Check E: do the audience terms agree with the shadow meta row?
	 *
	 * Compared in PHP, post by post, the way the role store reads the row
	 * (an entry counts only if it can be a role term), over keyset chunks of the
	 * meta rows. Three disagreements: a role term the meta does not list; a post
	 * whose meta restricts it while its terms say "any signed-in user" (the one
	 * that widens access); a different number of roles.
	 *
	 * A run that spends its time budget stores the cursor and the tallies so far
	 * and the next day carries on; a finished pass clears the cursor. Partial
	 * tallies are lower bounds, so a finding in one is still a finding.
	 *
	 * @param string[] $types Document and FAQ post types.
	 * @return array{complete:bool,through:int,counts:array<string,int>,samples:array<string,int[]>}
	 */
	private static function audience_health_parity( array $types ): array {
		global $wpdb;
		$keys   = array( 'parity_roles_not_in_meta', 'parity_open_with_restricted_meta', 'parity_count_mismatch' );
		$stored = get_option( self::AUDIENCE_HEALTH_CURSOR_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$after  = max( 0, (int) ( $stored['after'] ?? 0 ) );
		$tally  = array();
		$sample = array();
		foreach ( $keys as $key ) {
			$tally[ $key ]  = max( 0, (int) ( is_array( $stored['counts'] ?? null ) ? ( $stored['counts'][ $key ] ?? 0 ) : 0 ) );
			$sample[ $key ] = self::health_ids( is_array( $stored['samples'][ $key ] ?? null ) ? $stored['samples'][ $key ] : array() );
		}

		$started = microtime( true );
		$done    = false;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron-only keyset page (post_id > cursor, LIMIT) of core postmeta joined to posts for one plugin meta key; no core API pages raw meta rows by post ID, and the tally is stored in a non-autoloaded option, so an object cache adds nothing. Identifiers bind via %i and values via prepare().
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT m.post_id AS post_id, m.meta_value AS meta_value FROM %i AS m INNER JOIN %i AS p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.post_id > %d AND p.post_type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) AND p.post_status <> %s ORDER BY m.post_id ASC, m.meta_id ASC LIMIT %d',
					array_merge( array( $wpdb->postmeta, $wpdb->posts, Audience_Store::META_KEY, $after ), $types, array( 'auto-draft', self::$parity_chunk ) )
				)
			);
			$rows = is_array( $rows ) ? $rows : array();
			if ( array() === $rows ) {
				$done = true;
				break;
			}

			// The first row of a post is the one get_post_meta() returns.
			$by_post = array();
			foreach ( $rows as $row ) {
				$id = (int) $row->post_id;
				if ( ! isset( $by_post[ $id ] ) ) {
					$by_post[ $id ] = $row->meta_value;
				}
				$after = max( $after, $id );
			}
			$slugs = self::audience_health_terms( array_keys( $by_post ) );

			foreach ( $by_post as $id => $raw ) {
				$value      = maybe_unserialize( $raw );
				$meta_roles = array();
				$restricted = false;
				foreach ( is_array( $value ) ? $value : array() as $entry ) {
					if ( empty( $entry ) ) {
						continue;
					}
					$restricted = true;
					if ( is_string( $entry ) && sanitize_key( $entry ) === $entry && Audience_Store::SENTINEL !== $entry ) {
						$meta_roles[ $entry ] = true;
					}
				}
				$post_slugs = $slugs[ $id ] ?? array();
				$role_terms = array_values( array_diff( $post_slugs, array( Audience_Store::SENTINEL ) ) );

				$found = array(
					'parity_roles_not_in_meta'         => array() !== array_diff( $role_terms, array_keys( $meta_roles ) ),
					'parity_open_with_restricted_meta' => $restricted && in_array( Audience_Store::SENTINEL, $post_slugs, true ),
					'parity_count_mismatch'            => count( $meta_roles ) !== count( $role_terms ),
				);
				foreach ( $found as $key => $hit ) {
					if ( ! $hit ) {
						continue;
					}
					++$tally[ $key ];
					if ( count( $sample[ $key ] ) < self::AUDIENCE_HEALTH_SAMPLE ) {
						$sample[ $key ][] = $id;
					}
				}
			}

			if ( count( $rows ) < self::$parity_chunk ) {
				$done = true;
				break;
			}
		} while ( ( microtime( true ) - $started ) < self::$parity_seconds );

		if ( $done ) {
			delete_option( self::AUDIENCE_HEALTH_CURSOR_OPTION );
		} else {
			update_option(
				self::AUDIENCE_HEALTH_CURSOR_OPTION,
				array(
					'after'   => $after,
					'counts'  => $tally,
					'samples' => $sample,
				),
				false
			);
		}

		return array(
			'complete' => $done,
			'through'  => $after,
			'counts'   => $tally,
			'samples'  => $sample,
		);
	}

	/**
	 * The audience term slugs of a set of posts, in one query.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int,string[]> Slugs by post ID.
	 */
	private static function audience_health_terms( array $ids ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron-only read of one taxonomy's term slugs for a batch of post IDs over core term tables, one query for the batch instead of wp_get_object_terms() per post; the result feeds a non-autoloaded option, so an object cache adds nothing. Identifiers bind via %i and values via prepare().
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT r.object_id AS object_id, t.slug AS slug FROM %i AS r INNER JOIN %i AS x ON x.term_taxonomy_id = r.term_taxonomy_id INNER JOIN %i AS t ON t.term_id = x.term_id WHERE x.taxonomy = %s AND r.object_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				array_merge( array( $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, Audience_Store::TAXONOMY ), $ids )
			)
		);

		$slugs = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$slugs[ (int) $row->object_id ][] = (string) $row->slug;
		}

		return $slugs;
	}

	/**
	 * A sample of IDs: integers, positive, at most AUDIENCE_HEALTH_SAMPLE of them.
	 *
	 * @param mixed $ids Raw column values.
	 * @return int[]
	 */
	private static function health_ids( $ids ): array {
		return array_slice( array_values( array_filter( array_map( 'intval', is_array( $ids ) ? $ids : array() ) ) ), 0, self::AUDIENCE_HEALTH_SAMPLE );
	}

	/**
	 * Check for expiring acknowledgements
	 */
	public function check_expiring_acknowledgements(): void {
		// Sole dispatcher of acknowledgement-expiry reminders (dpma_send_ack_reminders
		// now dispatches only post-due overdue reminders). The sent-ledger still guards
		// against a same-day double-fire from a WP-cron catch-up run.
		$this->dispatch_reminders();
	}

	/**
	 * Dispatch acknowledgement-expiry reminders for today, idempotently.
	 *
	 * For each configured cadence day (e.g. 30, 7, 1) this sends one reminder to
	 * each acknowledgement whose threshold for that day (`expires_at` less the lead)
	 * passed since the last sweep ({@see self::sweep_since()}), so a run that lands
	 * more than 24 hours after the last one leaves no gap. The band is read a page at a
	 * time with {@see Acknowledgements::get_acknowledgements_expiring_page()}. After a
	 * long gap the bands overlap, so they are walked nearest lead first and a row
	 * matched at one lead is claimed for the run: at most one reminder per row per run.
	 * A persistent sent-ledger keyed by (user, document, cadence day, expiry
	 * date) guarantees each cadence reminder is sent at most once per ack cycle,
	 * so running this twice in a day — or from both cron hooks — does not
	 * duplicate. The expiry date in the key re-arms the cadence when an ack is
	 * renewed (a new expiry date yields fresh keys).
	 *
	 * Replaces the previous behaviour where send_reminders() iterated the
	 * cumulative set of everything expiring within N days (`expires_at <= now + N`)
	 * with no dedup: an ack 7 days out matched both the 30- and 7-day passes and
	 * was re-sent on every daily run (over-firing + duplicates).
	 *
	 * The global `dpma_ack_reminder_days` schedule applies to documents with no risk
	 * rating. A never-saved (non-array) option means the 30/7/1 default; a saved
	 * empty array means the admin cleared the field to disable those reminders, and
	 * is honoured — only rated documents then receive pre-due reminders.
	 */
	private function dispatch_reminders(): void {
		if ( ! Feature_Flags::is_ack_system_enabled() ) {
			return;
		}

		// An unsaved (or legacy non-array) option falls back to 30/7/1. A saved array
		// is honoured as-is — including an EMPTY one, which is what the settings field
		// stores for "Leave blank to disable": unrated documents then get no pre-due
		// reminders (rated documents still follow their risk tier's own cadence).
		$reminder_days = self::stored_day_list( 'dpma_ack_reminder_days', array( 30, 7, 1 ) );

		$acknowledgements = Acknowledgements::instance();
		// Read only: the sweep decides, the drain sends and records (F-S30-01).
		$ledger = get_option( self::REMINDER_LEDGER_OPTION, array() );
		if ( ! is_array( $ledger ) ) {
			$ledger = array();
		}
		$now   = time();
		$since = self::sweep_since( self::SWEEP_EXPIRY, $now );

		// WS6-B1 — per-risk-tier cadence. The day bands queried are the UNION of
		// the global fallback set and every tier's reminder_days; each ack is
		// then matched against ITS document's tier set (global set for unrated
		// documents). The (user, doc, day, expiry) ledger semantics are
		// unchanged, so idempotency and re-arming on renewal still hold.
		$matrix    = Document_Status::get_cadence_matrix();
		$all_days  = $reminder_days;
		foreach ( $matrix as $matrix_row ) {
			$all_days = array_merge( $all_days, array_map( 'intval', (array) $matrix_row['reminder_days'] ) );
		}
		$all_days = array_values( array_unique( array_filter( $all_days ) ) );
		sort( $all_days ); // Nearest lead first: it claims a row that sits in several bands.

		$tier_days_cache = array();
		$primed_docs     = array();
		$claimed         = array();

		foreach ( $all_days as $days ) {
			if ( $days < 1 ) {
				continue;
			}

			// S34-03 — a boundary-date expiry can put a whole cohort in one band, so the
			// band is read a keyset page at a time and each page is judged before the
			// next is read. The band is worked out once, here: recomputing it per page
			// would move the window under the cursor and skip or repeat rows. The items
			// (small arrays) gather across the pages, because each enqueue takes the
			// queue lock and scans every queued row of the kind.
			$band          = $acknowledgements->expiring_band_bounds( $days, $since, $now );
			$items         = array();
			$after_expires = '';
			$after_id      = 0;
			$page_size     = Acknowledgements::EXPIRED_PAGE_SIZE;
			do {
				$page = $acknowledgements->get_acknowledgements_expiring_page( $band['start'], $band['end'], $after_expires, $after_id, $page_size );
				if ( array() === $page ) {
					break;
				}
				$page_rows = count( $page );
				$items     = array_merge( $items, $this->expiry_items_for_rows( $acknowledgements, $page, $days, $reminder_days, $matrix, $ledger, $tier_days_cache, $primed_docs, $claimed ) );

				$last          = end( $page );
				$after_expires = (string) $last->expires_at;
				$after_id      = (int) $last->id;
			} while ( $page_rows === $page_size );

			Bulk_Reminder_Queue::enqueue_items( Bulk_Reminder_Queue::KIND_EXPIRY, $items );
		}

		self::record_sweep_mark( self::SWEEP_EXPIRY, $now );

		// The daily registry sweep enforces the ledger's retention whether or not
		// this dispatch runs (PV-F-S24-02); pruning here keeps today's run lean.
		self::prune_reminder_ledger();
	}

	/**
	 * Judge one page of an expiry band and collect the reminders that are due.
	 *
	 * The caches the per-row decision reads are primed for THIS page only, and its
	 * acknowledgement rows are released once it is judged (S34-04); the user cache
	 * and the document meta stay, bounded by the users and documents and not by the rows.
	 *
	 * @param Acknowledgements                                                            $acknowledgements Acknowledgements service.
	 * @param object[]                                                                    $rows             One page of the band's rows.
	 * @param int                                                                         $days             Cadence day the band belongs to.
	 * @param int[]                                                                       $reminder_days    The global cadence, for unrated documents.
	 * @param array<string,array{review_cycle:int,reminder_days:int[],overdue_every:int}> $matrix           Document_Status::get_cadence_matrix(), read once for the sweep.
	 * @param array<string,mixed>                                                         $ledger           The sent-ledger, read once for the sweep.
	 * @param array<int,int[]>                                                            $tier_days_cache  Document ID => its cadence, shared across pages.
	 * @param array<int,bool>                                                             $primed_docs      Documents whose meta is primed, shared across pages.
	 * @param array<int,bool>                                                             $claimed          Acknowledgement IDs a nearer lead matched this run, shared across bands.
	 * @return array<int,array<string,mixed>> Queue items.
	 */
	private function expiry_items_for_rows( Acknowledgements $acknowledgements, array $rows, int $days, array $reminder_days, array $matrix, array $ledger, array &$tier_days_cache, array &$primed_docs, array &$claimed ): array {
		// F-S30-02 — a document's tier is itself a post-meta read (`dpma_risk_rating`),
		// so prime the page's documents in one query before the first tier lookup
		// instead of paying one meta SELECT per document ahead of the batch warm.
		$page_docs = array();
		foreach ( $rows as $ack ) {
			$doc_id = (int) $ack->document_id;
			if ( ! isset( $primed_docs[ $doc_id ] ) ) {
				$primed_docs[ $doc_id ] = true;
				$page_docs[]            = $doc_id;
			}
		}
		if ( ! empty( $page_docs ) ) {
			update_meta_cache( 'post', $page_docs );
		}

		// Keep the rows whose document tier includes this lead day, then warm the
		// caches the per-row owed decision reads before the first decision (PF-F24-1).
		$due_today = array();
		foreach ( $rows as $ack ) {
			// A stored expiry the Clock cannot read is skipped: strtotime() read it
			// as 1970 (or rolled an impossible day over) and keyed the ledger on it.
			if ( null === self::stored_utc_timestamp( (string) $ack->expires_at ) ) {
				continue;
			}
			$doc_id = (int) $ack->document_id;
			if ( ! isset( $tier_days_cache[ $doc_id ] ) ) {
				// F-S33-01 — the tier's lead days, resolved from the matrix the sweep
				// read once, instead of rebuilding it per document.
				$tier                       = Document_Status::get_tier( $doc_id );
				$tier_set                   = 'unrated' === $tier ? null : ( $matrix[ $tier ]['reminder_days'] ?? null );
				$tier_days_cache[ $doc_id ] = null === $tier_set
					? $reminder_days
					: $tier_set;
			}

			if ( ! in_array( $days, $tier_days_cache[ $doc_id ], true ) ) {
				continue; // This lead day is not in the document's tier cadence.
			}

			// Claimed before the ledger is read: a nearer lead already sent still
			// outranks this one, or a catch-up would mail "30 days" after "7 days".
			$ack_id = (int) $ack->id;
			if ( isset( $claimed[ $ack_id ] ) ) {
				continue;
			}
			$claimed[ $ack_id ] = true;

			$due_today[] = $ack;
		}
		self::prewarm_reminder_rows( $acknowledgements, $due_today );

		$items = array();
		foreach ( $due_today as $ack ) {
			if ( ! $acknowledgements->is_expiry_reminder_owed( $ack ) ) {
				continue; // Renewed, excused, removed from the audience, or version-invalidated (chased as overdue).
			}

			// UTC on purpose: `expires_at` is a UTC column and this day is only the ledger key's
			// identity for the cycle, the same basis prune_reminder_ledger() and the overdue key
			// use; a site-local day would let the prune drop an entry before the ack expires.
			$expiry_ts = self::stored_utc_timestamp( (string) $ack->expires_at );
			if ( null === $expiry_ts ) {
				continue; // Not reachable: the rows above were read; kept so the key is never a guess.
			}
			$expiry_day = gmdate( 'Ymd', $expiry_ts );
			$key        = sprintf( self::LEDGER_KEY_ACK, (int) $ack->user_id, (int) $ack->document_id, (int) $days, $expiry_day );

			if ( isset( $ledger[ $key ] ) ) {
				continue; // This cadence reminder was already sent for this ack cycle.
			}

			$items[] = array(
				'key'         => $key,
				'user_id'     => (int) $ack->user_id,
				'document_id' => (int) $ack->document_id,
				'ack_id'      => (int) ( $ack->id ?? 0 ),
				'version'     => isset( $ack->version ) ? (string) $ack->version : null,
				'expires_at'  => (string) $ack->expires_at,
				'days'        => (int) $days,
			);
		}

		// S34-04 — the page is judged, so its warmed rows leave the memo with it.
		$acknowledgements->release_acknowledgement_rows( $due_today );

		return $items;
	}

	/**
	 * The user ID a reminder-ledger key belongs to (0 when it names nobody).
	 *
	 * Strips a known overdue prefix first: reading the first segment of
	 * `od_7_…` as the user ID found "od", so overdue entries were never erased
	 * (PRIV-14). Compared as an integer segment so user 7 never matches 77.
	 *
	 * @param string $key Ledger key.
	 * @return int
	 */
	public static function ledger_key_user_id( string $key ): int {
		foreach ( array( self::LEDGER_KEY_OVERDUE_INVALIDATED, self::LEDGER_KEY_OVERDUE ) as $prefix ) {
			if ( 0 === strpos( $key, $prefix ) ) {
				$key = substr( $key, strlen( $prefix ) );
				break;
			}
		}
		$first = explode( '_', $key )[0];
		return ctype_digit( $first ) ? (int) $first : 0;
	}

	/**
	 * The user ID a compliance-queue key belongs to (0 when it names nobody).
	 *
	 * @param string $key Queue key, `compliance_{user}_{days}`.
	 * @return int
	 */
	public static function compliance_queue_key_user_id( string $key ): int {
		$parts = explode( '_', $key );
		return ( 'compliance' === $parts[0] && isset( $parts[1] ) && ctype_digit( $parts[1] ) ) ? (int) $parts[1] : 0;
	}

	/**
	 * Whether a reminder-ledger key records an overdue (post-due) reminder.
	 *
	 * Checks the `odv_` prefix before `od_`, as {@see self::ledger_key_user_id()}
	 * does, so the pruner and the eraser read a key the same way.
	 *
	 * @param string $key Ledger key.
	 * @return bool
	 */
	private static function is_overdue_ledger_key( string $key ): bool {
		return 0 === strpos( $key, self::LEDGER_KEY_OVERDUE_INVALIDATED ) || 0 === strpos( $key, self::LEDGER_KEY_OVERDUE );
	}

	/**
	 * Prune the reminder sent-ledger.
	 *
	 * Each entry is kept for as long as the key it records can be produced again,
	 * because that is the only time it blocks a duplicate:
	 *
	 * - A pre-due key (`{user}_{doc}_{days}_{expiry Ymd}`) is kept until its
	 *   expiry day has passed; after that no further pre-due reminder is possible.
	 * - An overdue key (`od_…` / `odv_…`) ends in the expiry or invalidation day,
	 *   which is in the past by definition, so that date says nothing about when it
	 *   stops guarding. Its follow-up segment is re-derived only by a sweep whose
	 *   interval holds that follow-up's moment, and the sweep's mark moves the next
	 *   interval past it. The entry guards the gap before the mark lands (a second
	 *   sweep started meanwhile, or a mark that could not be written), so it is kept
	 *   while it was sent within the last two days.
	 *
	 * Every entry is also dropped once older than the ledger's registry TTL
	 * (60 days), so the option does not grow unbounded.
	 *
	 * Run by the daily registry retention sweep (RETENTION_ENFORCEMENT), so the
	 * declared retention holds while the acknowledgement system is off
	 * (PV-F-S24-02); a reminder dispatch also calls it.
	 */
	public static function prune_reminder_ledger(): void {
		// A held mutex defers the prune to the next run; nothing depends on it now.
		self::mutate_option_map(
			self::REMINDER_LEDGER_OPTION,
			static function ( array $ledger ): ?array {
				if ( empty( $ledger ) ) {
					return null;
				}

				$now             = time();
				$today           = (int) gmdate( 'Ymd', $now );
				$cutoff          = $now - self::registry_ttl( 'reminder_ledger' );
				$overdue_horizon = $now - 2 * DAY_IN_SECONDS;
				$cleaned         = array();

				foreach ( $ledger as $key => $sent_at ) {
					$key     = (string) $key;
					$sent_at = (int) $sent_at;
					if ( $sent_at <= $cutoff ) {
						continue;
					}

					if ( self::is_overdue_ledger_key( $key ) ) {
						$still_guarding = $sent_at > $overdue_horizon;
					} else {
						$parts          = explode( '_', $key );
						$still_guarding = (int) end( $parts ) >= $today;
					}

					if ( $still_guarding ) {
						$cleaned[ $key ] = $sent_at;
					}
				}

				return $cleaned;
			}
		);
	}

	/**
	 * Send queued reminders
	 */
	public function send_reminders(): void {
		// Expiry reminders are dispatched solely by dpma_daily_acknowledgement_check
		// (check_expiring_acknowledgements); this hook owns only the post-due overdue
		// reminders. Both hooks previously called dispatch_reminders() and relied on
		// the sent-ledger to dedupe — redundant work, now consolidated to one hook.
		$this->dispatch_overdue_reminders();
	}

	/**
	 * Warm the caches the per-row "is a reminder owed?" decision reads.
	 *
	 * Each decision resolves the user (audience check) and the pair's latest
	 * acknowledgement; on cold caches that is a `get_userdata()` SELECT and a
	 * `get_user_acknowledgement()` SELECT per row. This loads the users in one
	 * query, the documents' post rows in one (the actionable-document test reads
	 * their type and status, F-S16-01), their post meta (`dpma_ack_required`, the
	 * audience, the status and view keys) in one, and each document's
	 * acknowledgements in one batch. The batch is per document
	 * with only THAT document's users, never a documents x users cross-product,
	 * which would null-fill pairs nobody asks about.
	 *
	 * A drained batch is the exception (`$whole_batch`): it holds at most a few
	 * dozen people, so the cross-product is small and one read per chunk of 500
	 * documents answers it, where a read per document would cost one SELECT per
	 * document of a batch that spans many.
	 *
	 * Only a cache warm: {@see Acknowledgements::is_reminder_owed()} stays the
	 * authority on whether a reminder is owed.
	 *
	 * @param Acknowledgements $acknowledgements Acknowledgements service.
	 * @param object[]         $rows             Rows about to be judged (user_id, document_id).
	 * @param bool             $whole_batch      Read the acknowledgements of the whole batch together, not per document.
	 */
	private static function prewarm_reminder_rows( Acknowledgements $acknowledgements, array $rows, bool $whole_batch = false ): void {
		if ( empty( $rows ) ) {
			return;
		}

		$users_by_doc = array();
		$all_users    = array();
		foreach ( $rows as $row ) {
			$doc_id  = (int) $row->document_id;
			$user_id = (int) $row->user_id;

			$users_by_doc[ $doc_id ][ $user_id ] = $user_id;
			$all_users[ $user_id ]               = $user_id;
		}

		cache_users( array_values( $all_users ) );
		_prime_post_caches( array_keys( $users_by_doc ), false, false );
		update_meta_cache( 'post', array_keys( $users_by_doc ) );
		// The acknowledgement roles and audience the decision reads are terms: one query per store for every row's document.
		Audience::prime_role_terms( array_keys( $users_by_doc ) );

		if ( $whole_batch ) {
			foreach ( array_chunk( array_keys( $users_by_doc ), 500 ) as $doc_chunk ) {
				$acknowledgements->prewarm_matrix( $doc_chunk, array_values( $all_users ) );
			}
			return;
		}

		foreach ( $users_by_doc as $doc_id => $user_ids ) {
			$acknowledgements->prewarm_matrix( array( $doc_id ), array_values( $user_ids ) );
		}
	}

	/**
	 * WS6-B1 — repeat reminders AFTER the due date, per risk tier.
	 *
	 * Pre-due reminders stop at the expiry date; previously nothing fired
	 * after it. For each expired-but-not-renewed acknowledgement whose
	 * document tier sets `overdue_every` (E > 0), a follow-up is sent when a
	 * positive multiple of E days overdue passed since the last sweep
	 * ({@see self::sweep_since()}), so a run that misses the exact day still sends
	 * it, once, and several multiples inside one gap send one mail. The interval
	 * is what stops a repeat; the sent-ledger guards the gap before the sweep's mark
	 * lands ({@see self::prune_reminder_ledger()}).
	 *
	 * An unrated document has no E: it gets one follow-up per cycle, at
	 * {@see self::UNRATED_FOLLOW_UP_DAY}, and no repeats. A saved blank reminder
	 * schedule, the off switch for unrated reminders, turns that off too. A person
	 * already past that day when the sweep first looks gets nothing, because the
	 * follow-up belongs to the interval it fell in.
	 */
	private function dispatch_overdue_reminders(): void {
		if ( ! Feature_Flags::is_ack_system_enabled() ) {
			return;
		}

		$acknowledgements = Acknowledgements::instance();

		$ledger = get_option( self::REMINDER_LEDGER_OPTION, array() );
		if ( ! is_array( $ledger ) ) {
			$ledger = array();
		}
		$now   = time();
		$since = self::sweep_since( self::SWEEP_OVERDUE, $now );

		$unrated_days  = array_filter( self::stored_day_list( 'dpma_ack_reminder_days', array( 30, 7, 1 ) ) );
		$unrated_every = array() === $unrated_days ? 0 : self::OVERDUE_ONE_FOLLOW_UP;

		$every_cache       = array();
		$matrix            = null;
		$overdue_items     = array();
		$invalidated_items = array();
		$swept             = false;

		// F-S15-09 — the date-expired window is read a keyset page at a time, and each
		// page is judged (caches primed, owed decided, items collected, its warmed rows
		// released: S34-04) before the next is read, so the request holds one page of
		// rows, not a year of them. What outlives a page is bounded by the people and
		// documents, not the rows: the user cache, the document meta and the queue items.
		// Version-invalidated rows are outstanding from the invalidation, not the
		// date expiry. A (user, document) pair that is BOTH expired and invalidated
		// is chased once, from the date-expiry row, so every expired pair is noted
		// while paging (an int-sized key per pair, not the row).
		$seen_pairs    = array();
		$after_expires = '';
		$after_id      = 0;
		$page_size     = Acknowledgements::EXPIRED_PAGE_SIZE;
		do {
			$page = $acknowledgements->get_expired_acknowledgements_page( 365, $after_expires, $after_id, $page_size );
			if ( array() === $page ) {
				break;
			}
			$page_rows = count( $page );
			$swept = true;
			foreach ( $page as $expired_ack ) {
				$seen_pairs[ (int) $expired_ack->user_id . ':' . (int) $expired_ack->document_id ] = true;
			}
			$found             = $this->overdue_items_for_rows( $acknowledgements, $page, $ledger, $now, $since, $unrated_every, $every_cache, $matrix );
			$overdue_items     = array_merge( $overdue_items, $found['overdue'] );
			$invalidated_items = array_merge( $invalidated_items, $found['invalidated'] );

			$last          = end( $page );
			$after_expires = (string) $last->expires_at;
			$after_id      = (int) $last->id;
		} while ( $page_rows === $page_size );

		// F-S16-02 — the version-invalidated half is paged the same way: the anchors
		// are resolved once (bounded by the documents), then the latest rows are
		// read a keyset page at a time and each page is judged before the next is
		// read. A page's pairs are unique (latest row per pair), so the only pairs
		// to drop are those the date-expiry half already chased.
		$anchors = $acknowledgements->get_version_invalidated_anchor_set( 365 );
		$cursor  = array(
			'after_doc'  => 0,
			'after_user' => 0,
			'more'       => array() !== $anchors,
		);
		while ( $cursor['more'] ) {
			$cursor      = $acknowledgements->get_version_invalidated_acknowledgements_page( $anchors, $cursor['after_doc'], $cursor['after_user'], $page_size );
			$invalidated = array();
			foreach ( $cursor['rows'] as $invalidated_ack ) {
				if ( ! isset( $seen_pairs[ (int) $invalidated_ack->user_id . ':' . (int) $invalidated_ack->document_id ] ) ) {
					$invalidated[] = $invalidated_ack;
				}
			}
			if ( array() === $invalidated ) {
				continue;
			}
			$swept             = true;
			$found             = $this->overdue_items_for_rows( $acknowledgements, $invalidated, $ledger, $now, $since, $unrated_every, $every_cache, $matrix );
			$overdue_items     = array_merge( $overdue_items, $found['overdue'] );
			$invalidated_items = array_merge( $invalidated_items, $found['invalidated'] );
		}

		if ( ! $swept ) {
			// Nothing overdue is still a sweep: an idle site's next interval starts here.
			self::record_sweep_mark( self::SWEEP_OVERDUE, $now );
			return;
		}

		Bulk_Reminder_Queue::enqueue_items( Bulk_Reminder_Queue::KIND_OVERDUE, $overdue_items );
		Bulk_Reminder_Queue::enqueue_items( Bulk_Reminder_Queue::KIND_OVERDUE_INVALIDATED, $invalidated_items );

		self::record_sweep_mark( self::SWEEP_OVERDUE, $now );
	}

	/**
	 * Where a sweep's interval starts: the moment after which a threshold is new to it.
	 *
	 * The previous sweep's mark, so a run that lands late leaves no gap and a second
	 * run sends nothing the first one owned. With no mark (a fresh install, or the first
	 * sweep after an upgrade) the interval is the last 24 hours and nothing is caught
	 * up. A mark older than {@see self::REMINDER_CATCH_UP_DAYS} is capped there, so a
	 * site back from months with cron dead or the feature off does not mail a backlog;
	 * one ahead of the clock is read as now.
	 *
	 * @param string $sweep One of the SWEEP_* names.
	 * @param int    $now   Sweep time (Unix).
	 * @return int Start of the interval, exclusive (Unix).
	 */
	private static function sweep_since( string $sweep, int $now ): int {
		$marks = self::stored_queue( 'dpma_ack_sweep_marks' );
		$mark  = (int) ( $marks[ $sweep ] ?? 0 );
		if ( $mark < 1 ) {
			return $now - DAY_IN_SECONDS;
		}

		return min( $now, max( $mark, $now - self::REMINDER_CATCH_UP_DAYS * DAY_IN_SECONDS ) );
	}

	/**
	 * Record that a sweep has covered everything up to `$now`.
	 *
	 * Written only once the sweep has enqueued. A write that fails or finds the mutex
	 * held leaves the old mark: the next interval is wider, and the sent-ledger stops
	 * a repeat of what this one queued.
	 *
	 * @param string $sweep One of the SWEEP_* names.
	 * @param int    $now   The time the sweep read when it started (Unix).
	 */
	private static function record_sweep_mark( string $sweep, int $now ): void {
		self::mutate_option_map(
			'dpma_ack_sweep_marks',
			static function ( array $marks ) use ( $sweep, $now ): array {
				$marks[ $sweep ] = $now;
				return $marks;
			}
		);
	}

	/**
	 * The follow-up a row owes this sweep, in days overdue, or 0 when it owes none.
	 *
	 * Due when a positive multiple of the interval passed since the last sweep. The
	 * latest such multiple is returned, so one long gap sends one mail. A document on
	 * {@see self::OVERDUE_ONE_FOLLOW_UP} is due only as it passes the one follow-up day.
	 *
	 * @param int $every     The document's overdue interval in days, 0 for none, or {@see self::OVERDUE_ONE_FOLLOW_UP}.
	 * @param int $days      Whole days overdue at this sweep.
	 * @param int $prev_days Whole days overdue at the start of the swept interval (0 when it began before the anchor).
	 * @return int
	 */
	private static function overdue_step_due( int $every, int $days, int $prev_days ): int {
		if ( self::OVERDUE_ONE_FOLLOW_UP === $every ) {
			return ( $days >= self::UNRATED_FOLLOW_UP_DAY && $prev_days < self::UNRATED_FOLLOW_UP_DAY ) ? self::UNRATED_FOLLOW_UP_DAY : 0;
		}

		if ( $every < 1 ) {
			return 0;
		}

		$step = intdiv( $days, $every ) * $every;

		return ( $step >= 1 && $step > $prev_days ) ? $step : 0;
	}

	/**
	 * Judge one batch of overdue rows and collect the reminders that are due.
	 *
	 * A batch is one page of date-expired rows, or one page of version-invalidated rows.
	 * The caches the per-row decision reads are primed for THIS batch only, and its
	 * acknowledgement rows are released once it is judged (S34-04), so a long backlog
	 * never primes or holds more than a page of rows at a time. The user cache and
	 * the document meta stay: those are bounded by the users and documents.
	 *
	 * @param Acknowledgements    $acknowledgements Acknowledgements service.
	 * @param object[]            $rows             Rows to judge (expired, or invalidated with `original_expires_at`).
	 * @param array<string,mixed> $ledger           The sent-ledger, read once for the sweep.
	 * @param int                 $now              Sweep time (Unix).
	 * @param int                 $since            Start of the swept interval (Unix), {@see self::sweep_since()}.
	 * @param int                 $unrated_every    An unrated document's interval: {@see self::OVERDUE_ONE_FOLLOW_UP}, or 0 when switched off.
	 * @param array<int,int>      $every_cache      Document ID => overdue cadence, shared across batches.
	 * @param array|null          $matrix           Document_Status::get_cadence_matrix(), read on the first
	 *                                              rated document and shared across batches.
	 * @return array{overdue:array<int,array<string,mixed>>,invalidated:array<int,array<string,mixed>>} Queue items by kind.
	 */
	private function overdue_items_for_rows( Acknowledgements $acknowledgements, array $rows, array $ledger, int $now, int $since, int $unrated_every, array &$every_cache, ?array &$matrix = null ): array {
		// F-S30-02 — each document's tier is a post-meta read: prime them all in one
		// query before the first lookup.
		$sweep_docs = array();
		foreach ( $rows as $ack ) {
			$sweep_docs[ (int) $ack->document_id ] = (int) $ack->document_id;
		}
		if ( ! empty( $sweep_docs ) ) {
			update_meta_cache( 'post', array_values( $sweep_docs ) );
		}

		// Keep the rows whose follow-up fell due in the swept interval, then warm the
		// caches the per-row owed decision reads before the first decision (PF-F24-1).
		$due_today = array();
		$due_steps = array();
		foreach ( $rows as $ack ) {
			$doc_id = (int) $ack->document_id;
			if ( ! isset( $every_cache[ $doc_id ] ) ) {
				// F-S33-01 — the tier's repeat interval, resolved from one matrix per
				// sweep instead of one rebuild per document. Unrated documents have no
				// interval to read, so they need no matrix.
				$tier = Document_Status::get_tier( $doc_id );
				if ( 'unrated' === $tier ) {
					$every_cache[ $doc_id ] = $unrated_every;
				} else {
					$matrix               ??= Document_Status::get_cadence_matrix();
					$every_cache[ $doc_id ] = (int) ( $matrix[ $tier ]['overdue_every'] ?? 0 );
				}
			}
			$every = $every_cache[ $doc_id ];
			if ( 0 === $every ) {
				continue;
			}

			// Invalidated rows carry the UTC invalidation moment in `expires_at`.
			// A value the Clock cannot read is skipped: strtotime() read it as 1970
			// (or rolled an impossible day over), which made the row look overdue.
			$anchor_ts = self::stored_utc_timestamp( (string) $ack->expires_at );
			if ( null === $anchor_ts ) {
				continue;
			}
			$days_overdue = (int) floor( ( $now - $anchor_ts ) / DAY_IN_SECONDS );
			$prev_days    = max( 0, (int) floor( ( $since - $anchor_ts ) / DAY_IN_SECONDS ) );
			$step         = self::overdue_step_due( $every, $days_overdue, $prev_days );
			if ( $step < 1 ) {
				continue;
			}

			$due_today[] = $ack;
			$due_steps[] = $step;
		}
		self::prewarm_reminder_rows( $acknowledgements, $due_today );

		$overdue_items     = array();
		$invalidated_items = array();
		foreach ( $due_today as $index => $ack ) {
			// Invalidated rows carry the UTC invalidation moment in `expires_at`.
			$is_invalidated = isset( $ack->original_expires_at );
			$anchor_ts      = self::stored_utc_timestamp( (string) $ack->expires_at );
			if ( null === $anchor_ts ) {
				continue; // Not reachable: the rows above were read; kept so the anchor is never a guess.
			}
			$days_overdue = (int) floor( ( $now - $anchor_ts ) / DAY_IN_SECONDS );

			if ( ! $acknowledgements->is_reminder_owed( $ack ) ) {
				continue; // Renewed, excused or removed from the audience.
			}

			// The key names the follow-up that fell due, not the day this run landed on:
			// a run on day 15 records the day-14 follow-up. The mail prints the real days.
			$expiry_day = gmdate( 'Ymd', $anchor_ts );
			$key        = ( $is_invalidated ? self::LEDGER_KEY_OVERDUE_INVALIDATED : self::LEDGER_KEY_OVERDUE ) . sprintf( self::LEDGER_KEY_ACK, (int) $ack->user_id, (int) $ack->document_id, $due_steps[ $index ], $expiry_day );
			if ( isset( $ledger[ $key ] ) ) {
				continue;
			}

			$item = array(
				'key'          => $key,
				'user_id'      => (int) $ack->user_id,
				'document_id'  => (int) $ack->document_id,
				'ack_id'       => (int) ( $ack->id ?? 0 ),
				'version'      => isset( $ack->version ) ? (string) $ack->version : null,
				'expires_at'   => (string) $ack->expires_at,
				'days_overdue' => $days_overdue,
				// Whether another follow-up comes after this one: the mail says so. An
				// unrated document's one-follow-up interval is not a repeat.
				'repeats'      => $every_cache[ (int) $ack->document_id ] > 0,
			);
			if ( $is_invalidated ) {
				$invalidated_items[] = $item;
			} else {
				$overdue_items[] = $item;
			}
		}

		// S34-04 — the batch is judged, so its warmed rows leave the memo with it.
		$acknowledgements->release_acknowledgement_rows( $due_today );

		return array(
			'overdue'     => $overdue_items,
			'invalidated' => $invalidated_items,
		);
	}

	/**
	 * The Unix time of a stored UTC DATETIME value, or null when the Clock cannot
	 * read it (empty, the zero date, malformed, or an impossible day).
	 *
	 * @param string $stored Stored `Y-m-d H:i:s` UTC value.
	 * @return int|null
	 */
	private static function stored_utc_timestamp( string $stored ): ?int {
		$moment = Clock::parse_utc( $stored );
		return null === $moment ? null : $moment->getTimestamp();
	}

	/**
	 * Check for annual compliance deadline and send consolidated reminders
	 *
	 * Sends a single email to each user listing all their outstanding acknowledgements.
	 */
	public function check_annual_compliance(): void {
		if ( ! Feature_Flags::is_ack_system_enabled() ) {
			return;
		}

		$compliance_date = get_option( 'dpma_annual_compliance_date', '' );
		if ( empty( $compliance_date ) ) {
			return;
		}

		// A stored value that is not a real MM-DD calendar day (02-30) never runs,
		// rather than rolling over to a date nobody chose.
		$countdown = $this->annual_compliance_countdown( (string) $compliance_date, wp_date( 'Y-m-d' ) );
		if ( null === $countdown ) {
			return;
		}

		// A saved empty list is the "Leave blank to disable" state: no day can match,
		// so the run exits below without sending anything.
		$reminder_days = self::stored_day_list( 'dpma_compliance_reminder_days', array( 30, 14, 7 ) );

		// The full Y-m-d of the next occurrence (rolled to next year once passed).
		$compliance_full = $countdown['date'];
		$days_until      = $countdown['days'];

		// Check if today is a reminder day
		if ( ! in_array( $days_until, $reminder_days, true ) ) {
			return;
		}

		// Who owes what: one read of the shared outstanding map (the definition the
		// reports and the dashboard use). The sweep decides; the drain mails.
		$owed_by_user = Acknowledgements::instance()->get_outstanding_doc_ids_by_user();

		if ( empty( $owed_by_user ) ) {
			return;
		}

		$queued = self::stored_queue( 'dpma_compliance_reminder_queue' );
		$cutoff = strtotime( '-1 day' );
		$items  = array();

		foreach ( $owed_by_user as $user_id => $doc_ids ) {
			if ( empty( $doc_ids ) ) {
				continue;
			}

			// Check if we've already sent a reminder for this day
			$queued_key = sprintf( self::COMPLIANCE_QUEUE_KEY, (int) $user_id, (int) $days_until );
			if ( isset( $queued[ $queued_key ] ) && $queued[ $queued_key ] > $cutoff ) {
				continue; // Already sent today
			}

			// Carries the full Y-m-d computed above (already rolled to next year once
			// passed) so the email states that exact date. The documents are not
			// stored: the queue re-reads what the person owes when it sends (RA-F-S1-03).
			$items[] = array(
				'key'     => $queued_key,
				'user_id' => (int) $user_id,
				'days'    => (int) $days_until,
				'date'    => $compliance_full,
			);
		}

		Bulk_Reminder_Queue::enqueue_items( Bulk_Reminder_Queue::KIND_COMPLIANCE, $items );

		// Drop entries past the queue's retention now; the daily registry sweep
		// enforces it whether or not this run gets this far (PV-F-S24-01).
		self::cleanup_compliance_queue();
	}

	/**
	 * Mail one drained batch of queued reminders (F-S30-01).
	 *
	 * Called by Bulk_Reminder_Queue's drain with at most one tick's budget of items
	 * that the daily sweeps resolved. Each item is re-checked against CURRENT state
	 * (the delay between sweep and drain is when a person renews, is excused, leaves
	 * the audience or opts out of reminders). An opted-out person is skipped before
	 * the ledger, as the compliance drain does, so no unsent reminder is recorded.
	 * The batch's ledger keys are stored BEFORE any mail goes out (a crash
	 * mid-batch loses at most the batch in hand and never re-sends it), and then
	 * the mail is handed over.
	 *
	 * When the ledger's mutex stays held nothing is recorded and nothing is mailed,
	 * and the answer is false: the batch is already off the queue and no later sweep
	 * derives it again (the sweeps advance a mark), so the caller puts it back for
	 * its next tick. Sending only follows a recorded key, so keeping the batch
	 * cannot mail anyone twice.
	 *
	 * @param string                         $kind  A Bulk_Reminder_Queue::KIND_* reminder kind.
	 * @param array<int,array<string,mixed>> $items Items as the sweeps queued them.
	 * @return bool False when the ledger mutex stayed held and the batch was neither
	 *              recorded nor mailed; true otherwise (mailed, or nothing owed).
	 */
	public static function send_queued_reminders( string $kind, array $items ): bool {
		if ( empty( $items ) ) {
			return true;
		}

		// Review alerts are their own switch: they do not wait on the acknowledgement system (F-S21-01).
		if ( Bulk_Reminder_Queue::KIND_REVIEW === $kind ) {
			return self::send_queued_review_reminders( $items );
		}

		if ( ! Feature_Flags::is_ack_system_enabled() ) {
			return true;
		}

		if ( Bulk_Reminder_Queue::KIND_COMPLIANCE === $kind ) {
			return self::send_queued_compliance( $items );
		}

		$is_expiry = Bulk_Reminder_Queue::KIND_EXPIRY === $kind;
		$is_version = Bulk_Reminder_Queue::KIND_OVERDUE_INVALIDATED === $kind;

		$acknowledgements = Acknowledgements::instance();

		$rows = array();
		foreach ( $items as $item ) {
			$row = array(
				'id'          => (int) ( $item['ack_id'] ?? 0 ),
				'user_id'     => (int) ( $item['user_id'] ?? 0 ),
				'document_id' => (int) ( $item['document_id'] ?? 0 ),
				'expires_at'  => (string) ( $item['expires_at'] ?? '' ),
			);
			if ( isset( $item['version'] ) ) {
				$row['version'] = (string) $item['version'];
			}
			if ( $is_version ) {
				$row['reason']              = 'version';
				$row['original_expires_at'] = '';
			}
			$rows[] = (object) $row;
		}
		self::prewarm_reminder_rows( $acknowledgements, $rows, true );

		$ledger = get_option( self::REMINDER_LEDGER_OPTION, array() );
		if ( ! is_array( $ledger ) ) {
			$ledger = array();
		}

		// The decisions below read a snapshot of the ledger and cost post-meta reads, so
		// they run outside the mutex; the keys are claimed under it afterwards.
		$candidates = array();
		foreach ( $rows as $index => $ack ) {
			$key = (string) ( $items[ $index ]['key'] ?? '' );
			if ( '' === $key || isset( $ledger[ $key ] ) || isset( $candidates[ $key ] ) ) {
				continue; // Sent by an earlier tick or another path.
			}
			$owed = $is_expiry ? $acknowledgements->is_expiry_reminder_owed( $ack ) : $acknowledgements->is_reminder_owed( $ack );
			if ( ! $owed ) {
				continue; // Renewed, excused or removed from the audience since the sweep.
			}
			// Opted out: nothing is sent, so nothing is recorded (and no key naming
			// them is kept). User meta is primed by cache_users() in the prewarm.
			if ( (bool) get_user_meta( (int) $ack->user_id, Privacy_Registry::USER_META_REMINDER_OPTOUT, true ) ) {
				continue;
			}

			$candidates[ $key ] = array( $ack, $items[ $index ] );
		}

		if ( empty( $candidates ) ) {
			return true;
		}

		// Recorded BEFORE the mail goes out, and only for a key no other writer
		// recorded since the snapshot (F-S32-01). If the mutex stays held nothing is
		// recorded and nothing is sent, and the caller keeps the batch for its next tick.
		$send = array();
		$ran  = false;
		self::mutate_option_map(
			self::REMINDER_LEDGER_OPTION,
			static function ( array $current ) use ( $candidates, &$send, &$ran ): array {
				$ran = true;
				$now = time();
				foreach ( $candidates as $key => $pair ) {
					if ( isset( $current[ $key ] ) ) {
						continue;
					}
					$current[ $key ] = $now;
					$send[]          = $pair;
				}
				return $current;
			}
		);

		if ( ! $ran ) {
			return false; // Held: nothing recorded, nothing sent; the batch goes back.
		}

		// Each send on its own (Obs B-O1): a throw for one recipient is logged and
		// the rest of the batch still goes.
		$email = Email::instance();
		foreach ( $send as list( $ack, $item ) ) {
			Bulk_Reminder_Queue::send_isolated(
				static function () use ( $email, $ack, $item, $is_expiry ) {
					if ( $is_expiry ) {
						$email->send_acknowledgement_reminder( $ack, self::days_until_expiry( (string) ( $item['expires_at'] ?? '' ), (int) ( $item['days'] ?? 0 ) ) );
					} else {
						$email->send_overdue_acknowledgement_reminder( $ack, (int) ( $item['days_overdue'] ?? 0 ), ! empty( $item['repeats'] ) );
					}
				},
				$kind,
				(int) $ack->user_id,
				(int) $ack->document_id
			);
		}

		return true;
	}

	/**
	 * The days an expiry reminder prints: calendar days to the date the mail shows.
	 *
	 * Counted on the site's calendar, the zone the mail's date is in, so the number and
	 * the date agree. The queued lead day is only the reminder's identity in the
	 * ledger: a sweep that ran late or caught up may be nearer the expiry than that.
	 *
	 * @param string $expires_at Stored UTC expiry.
	 * @param int    $lead       The queued lead day, used when the expiry cannot be read.
	 * @return int Whole days, 0 when the expiry is today (or passed since the sweep).
	 */
	private static function days_until_expiry( string $expires_at, int $lead ): int {
		$days = Clock::local_days_between( Clock::today(), Clock::format_utc_for_site( $expires_at, 'Y-m-d' ) );

		return null === $days ? $lead : max( 0, $days );
	}

	/**
	 * Mail one drained batch of annual compliance reminders.
	 *
	 * Rebuilds each person's outstanding list from the document IDs the sweep queued,
	 * judging every pair by the same two predicates the rest of the plugin uses, so
	 * a document acknowledged since the sweep is not listed and a person left with
	 * nothing is not mailed. An opted-out person, or one with no role, is skipped
	 * and not recorded as sent today (F01-08). The day's record is stored BEFORE
	 * the mail goes out.
	 *
	 * @param array<int,array<string,mixed>> $items Items as the compliance sweep queued them.
	 * @return bool False when the queue option's mutex stayed held, so nothing was
	 *              recorded or mailed and the caller keeps the batch; true otherwise.
	 */
	private static function send_queued_compliance( array $items ): bool {
		$acknowledgements = Acknowledgements::instance();

		$user_ids     = array();
		$users_by_doc = array();
		foreach ( $items as $item ) {
			$user_id             = (int) ( $item['user_id'] ?? 0 );
			$user_ids[ $user_id ] = $user_id;
			foreach ( (array) ( $item['document_ids'] ?? array() ) as $doc_id ) {
				$users_by_doc[ (int) $doc_id ][ $user_id ] = $user_id;
			}
		}

		if ( ! empty( $user_ids ) ) {
			cache_users( array_values( $user_ids ) );
		}
		if ( ! empty( $users_by_doc ) ) {
			_prime_post_caches( array_keys( $users_by_doc ), false, false );
			update_meta_cache( 'post', array_keys( $users_by_doc ) );
			update_object_term_cache( array_keys( $users_by_doc ), Content_Keys::document() );
			// The role terms are attached to no post type, so the line above does not
			// load them; user_must_acknowledge() reads them.
			Audience::prime_role_terms( array_keys( $users_by_doc ) );
			// One read per chunk of documents for the batch's people: a drained batch holds
			// few of them, so the cross-product is exact and small, and nobody pays a SELECT per document.
			foreach ( array_chunk( array_keys( $users_by_doc ), 500 ) as $doc_chunk ) {
				$acknowledgements->prewarm_matrix( $doc_chunk, array_values( $user_ids ) );
			}
		}

		$queued      = self::stored_queue( 'dpma_compliance_reminder_queue' );
		$cutoff      = strtotime( '-1 day' );
		$now         = time();
		$descriptors = array();
		$candidates  = array();

		foreach ( $items as $item ) {
			$user_id = (int) ( $item['user_id'] ?? 0 );
			$key     = (string) ( $item['key'] ?? '' );
			if ( $user_id <= 0 || '' === $key || isset( $candidates[ $key ] ) || ( isset( $queued[ $key ] ) && $queued[ $key ] > $cutoff ) ) {
				continue;
			}

			$user = get_userdata( $user_id );
			if ( ! $user || empty( $user->roles ) ) {
				continue; // Gone, or has no role (never emailed).
			}
			if ( (bool) get_user_meta( $user_id, Privacy_Registry::USER_META_REMINDER_OPTOUT, true ) ) {
				continue;
			}

			$outstanding = array();
			foreach ( (array) ( $item['document_ids'] ?? array() ) as $doc_id ) {
				$doc_id = (int) $doc_id;
				if ( ! $acknowledgements->user_must_acknowledge( $doc_id, $user_id ) || $acknowledgements->has_valid_acknowledgement( $doc_id, $user_id ) ) {
					continue;
				}
				if ( ! isset( $descriptors[ $doc_id ] ) ) {
					if ( ! get_post( $doc_id ) ) {
						$descriptors[ $doc_id ] = false;
					} else {
						// Shared by every recipient of this document, so it names no
						// title or link: the consolidated-reminder mailer resolves both
						// for each recipient from the document ID (D0067).
						$version                = (string) get_post_meta( $doc_id, 'dpma_current_version', true );
						$descriptors[ $doc_id ] = array(
							'document_id' => $doc_id,
							'version'     => '' !== $version ? $version : '1.0.0',
							'campaigns'   => Ack_Campaigns::get_document_campaign_names( $doc_id ),
						);
					}
				}
				if ( false !== $descriptors[ $doc_id ] ) {
					$outstanding[] = (object) $descriptors[ $doc_id ]; // A fresh object per person.
				}
			}

			if ( empty( $outstanding ) ) {
				continue;
			}

			$candidates[ $key ] = array( $user_id, $outstanding, (int) ( $item['days'] ?? 0 ), (string) ( $item['date'] ?? '' ) );
		}

		if ( empty( $candidates ) ) {
			return true;
		}

		// Recorded BEFORE the mail goes out, under the mutex, and only for a key no
		// other writer recorded since the snapshot (F-S32-01). A held mutex records
		// and sends nothing, and the caller keeps the batch for its next tick.
		$send = array();
		$ran  = false;
		self::mutate_option_map(
			Privacy_Registry::OPTION_COMPLIANCE_QUEUE,
			static function ( array $current ) use ( $candidates, $cutoff, $now, &$send, &$ran ): array {
				$ran = true;
				foreach ( $candidates as $key => $descriptor ) {
					if ( isset( $current[ $key ] ) && $current[ $key ] > $cutoff ) {
						continue;
					}
					$current[ $key ] = $now;
					$send[]          = $descriptor;
				}
				return $current;
			}
		);

		if ( ! $ran ) {
			return false; // Held: nothing recorded, nothing sent; the batch goes back.
		}

		$email = Email::instance();
		foreach ( $send as list( $user_id, $outstanding, $days, $compliance_full ) ) {
			Bulk_Reminder_Queue::send_isolated(
				static fn() => $email->send_consolidated_compliance_reminder( $user_id, $outstanding, $days, $compliance_full ),
				Bulk_Reminder_Queue::KIND_COMPLIANCE,
				(int) $user_id,
				0
			);
		}

		return true;
	}

	/**
	 * Advance the mail queue at the end of a normal request when its cron event is overdue.
	 *
	 * Queued reminders and confirmations wait for `dpma_drain_bulk_reminders`; on a
	 * site where WP-Cron does not fire (DISABLE_WP_CRON with no system job, a broken
	 * loopback) they would wait forever. This runs on `shutdown` of every request
	 * and costs one read of the (autoloaded) cron option; only when the drain event
	 * is more than MAIL_QUEUE_OVERDUE_SECONDS past due does it run one bounded drain
	 * tick (the small visitor batch). A cron request never does this.
	 */
	public static function maybe_advance_mail_queue(): void {
		if ( wp_doing_cron() ) {
			return;
		}

		$due = wp_next_scheduled( 'dpma_drain_bulk_reminders' );
		if ( false === $due || time() - (int) $due <= self::MAIL_QUEUE_OVERDUE_SECONDS ) {
			return;
		}

		// The drain sends the small visitor batch; the response is never closed early
		// (S74-04). Keep going if the visitor disconnects mid-batch.
		ignore_user_abort( true );

		Bulk_Reminder_Queue::advance_overdue_drain();
	}

	/**
	 * The next occurrence of the annual compliance date, counted in site-local days.
	 *
	 * Calendar arithmetic on the site's days, not strtotime() on a built string:
	 * `strtotime( '2027-02-31' )` is 3 March, so an impossible date used to run
	 * on a date nobody chose. 29 February runs on 28 February in a year without one
	 * ({@see Clock::month_day_in_year()}).
	 *
	 * @param string $mmdd  Stored `MM-DD` date.
	 * @param string $today Site-local today, `Y-m-d`.
	 * @return array{days:int,date:string}|null Whole days until it and its `Y-m-d`; null when
	 *                                          the stored value is not a real calendar day.
	 */
	private function annual_compliance_countdown( string $mmdd, string $today ): ?array {
		$today_day = Clock::parse_local_day( $today );
		if ( null === $today_day ) {
			return null;
		}

		$year   = (int) $today_day->format( 'Y' );
		$target = Clock::month_day_in_year( $mmdd, $year );
		if ( null !== $target && $target < $today_day ) {
			$target = Clock::month_day_in_year( $mmdd, $year + 1 );
		}
		if ( null === $target ) {
			return null;
		}

		return array(
			'days' => (int) $today_day->diff( $target )->days,
			'date' => $target->format( 'Y-m-d' ),
		);
	}

	/**
	 * Check documents due for review and notify owners.
	 */
	public function check_review_reminders(): void {
		if ( ! get_option( 'dpma_enable_review_alerts', true ) ) {
			return;
		}

		// A saved empty list is the "Leave blank to disable" state for the days-BEFORE-due
		// schedule: no upcoming lead day matches, so only the due/overdue notice
		// (days_until <= 0, governed by the review-alerts toggle) is still sent.
		$reminder_days = self::stored_day_list( 'dpma_review_reminder_days', array( 30, 7, 1 ) );

		$document_ids = $this->get_documents_with_review_dates( $reminder_days );
		if ( empty( $document_ids ) ) {
			return;
		}

		$this->dispatch_review_reminders( $document_ids, $reminder_days );
	}

	/**
	 * Queue key that makes one review notice idempotent for one review cycle.
	 *
	 * The review date is part of every key, so a notice is sent once for the
	 * review date it was sent for: an overdue document is told once, not on every
	 * daily run until someone acts, and moving the review date forward re-arms the
	 * whole cadence under fresh keys. Keys carry a document ID and a date only —
	 * no person — so the queue stays out of the personal-data eraser.
	 *
	 * @param int    $document_id Document ID.
	 * @param int    $days_until  Days until the review date; 0 or less = due or overdue.
	 * @param string $next_review The document's `dpma_next_review_date` (Y-m-d).
	 * @return string
	 */
	public static function review_queue_key( int $document_id, int $days_until, string $next_review ): string {
		return sprintf( '%d_%s_%s', $document_id, $days_until <= 0 ? 'due' : (string) $days_until, $next_review );
	}

	/**
	 * Queue the review notices owed today for a set of documents (F-S21-01).
	 *
	 * Decides only who is owed: a document that is due or overdue, or on a lead day,
	 * whose notice is not already in the sent-ledger and whose owner resolves. Each
	 * becomes one KIND_REVIEW item on the one mail queue, naming the document and the
	 * review date and no person, and the drain mails it
	 * ({@see send_queued_review_reminders()}). Nothing is mailed, and the ledger is not
	 * written, in this request.
	 *
	 * The two meta keys it reads are loaded for the whole list in one query first;
	 * the reads below are answered from that ({@see Visibility::prime_meta_keys()}).
	 *
	 * @param int[] $document_ids  IDs of the documents that may be owed a notice.
	 * @param int[] $reminder_days Lead-time days before the review date to notify on.
	 */
	private function dispatch_review_reminders( array $document_ids, array $reminder_days ): void {
		$queue = self::stored_queue( 'dpma_review_reminder_queue' );
		$items = array();

		Visibility::instance()->prime_meta_keys( $document_ids, array( 'dpma_next_review_date', 'dpma_document_owner' ) );

		foreach ( $document_ids as $document_id ) {
			$document_id = (int) $document_id;
			$next_review = get_post_meta( $document_id, 'dpma_next_review_date', true );
			if ( empty( $next_review ) ) {
				continue;
			}

			$days_until = self::review_days_until( (string) $next_review );
			if ( null === $days_until ) {
				continue; // Not a real day: nothing to count down to.
			}
			$queue_key = self::review_queue_key( $document_id, $days_until, (string) $next_review );

			if ( isset( $queue[ $queue_key ] ) ) {
				continue; // Already sent for this review date.
			}

			if ( $days_until > 0 && ! in_array( $days_until, $reminder_days, true ) ) {
				continue;
			}

			if ( ! self::get_document_owner_user_id( $document_id ) ) {
				continue;
			}

			$items[] = array(
				'key'         => $queue_key,
				'document_id' => $document_id,
				'days_until'  => $days_until,
				'next_review' => (string) $next_review,
			);
		}

		Bulk_Reminder_Queue::enqueue_items( Bulk_Reminder_Queue::KIND_REVIEW, $items );

		$this->cleanup_review_queue();
	}

	/**
	 * Mail one drained batch of document review notices (F-S21-01).
	 *
	 * Called by Bulk_Reminder_Queue's drain. Each item is re-checked against CURRENT
	 * state, because the delay between the sweep and the drain is when a document is
	 * reviewed (its date moves), unpublished or loses its owner, or the site switches
	 * review alerts off: the date must still be the one the sweep saw, the document
	 * published and an owner assigned. The owner is resolved here, so the queued item
	 * holds no user ID. The batch's ledger keys are stored BEFORE any mail goes out,
	 * under the ledger's mutex and only for a key no other writer recorded since
	 * (a crash mid-batch loses at most the batch in hand and never re-sends it).
	 *
	 * Review alerts have their own switch and do not depend on the acknowledgement
	 * system, so this runs ahead of the gate in {@see send_queued_reminders()}.
	 *
	 * @param array<int,array<string,mixed>> $items Items as the sweep queued them.
	 * @return bool False when the ledger mutex stayed held, so nothing was recorded or
	 *              mailed and the caller keeps the batch; true otherwise.
	 */
	private static function send_queued_review_reminders( array $items ): bool {
		if ( ! get_option( 'dpma_enable_review_alerts', true ) ) {
			return true;
		}

		$ledger     = self::stored_queue( 'dpma_review_reminder_queue' );
		$candidates = array();

		// The loop reads each document's row and two meta keys: load them for the batch
		// in two queries (the meta through Visibility's keyed read, which the
		// get_post_meta() calls below are answered from), not once per item.
		$batch_ids = array();
		foreach ( $items as $item ) {
			$batch_id = (int) ( $item['document_id'] ?? 0 );
			if ( $batch_id > 0 ) {
				$batch_ids[ $batch_id ] = $batch_id;
			}
		}
		if ( array() !== $batch_ids ) {
			$batch_ids = array_values( $batch_ids );
			_prime_post_caches( $batch_ids, false, false );
			Visibility::instance()->prime_meta_keys( $batch_ids, array( 'dpma_next_review_date', 'dpma_document_owner' ) );
		}

		foreach ( $items as $item ) {
			$document_id = (int) ( $item['document_id'] ?? 0 );
			$key         = (string) ( $item['key'] ?? '' );
			$next_review = (string) ( $item['next_review'] ?? '' );
			if ( $document_id <= 0 || '' === $key || '' === $next_review || isset( $ledger[ $key ] ) || isset( $candidates[ $key ] ) ) {
				continue; // Sent by an earlier tick or another path.
			}

			$document = get_post( $document_id );
			if ( ! $document || 'publish' !== $document->post_status ) {
				continue;
			}
			if ( (string) get_post_meta( $document_id, 'dpma_next_review_date', true ) !== $next_review ) {
				continue; // Reviewed, or re-dated, since the sweep: a new cycle has its own notice.
			}

			$owner_user_id = self::get_document_owner_user_id( $document_id );
			if ( ! $owner_user_id ) {
				continue;
			}

			$days_until = self::review_days_until( $next_review );
			if ( null === $days_until ) {
				continue; // The stored date is not a real day (F-S21-04).
			}

			$candidates[ $key ] = array( $document_id, $owner_user_id, $days_until, $next_review );
		}

		if ( empty( $candidates ) ) {
			return true;
		}

		// Recorded BEFORE the mail goes out. If the mutex stays held nothing is recorded
		// and nothing is sent, and the caller keeps the batch for its next tick.
		$send = array();
		$ran  = false;
		self::mutate_option_map(
			'dpma_review_reminder_queue',
			static function ( array $current ) use ( $candidates, &$send, &$ran ): array {
				$ran = true;
				$now = time();
				foreach ( $candidates as $key => $notice ) {
					if ( isset( $current[ $key ] ) ) {
						continue;
					}
					$current[ $key ] = $now;
					$send[]          = $notice;
				}
				return $current;
			}
		);

		if ( ! $ran ) {
			return false; // Held: nothing recorded, nothing sent; the batch goes back.
		}

		$email = Email::instance();
		foreach ( $send as list( $document_id, $owner_user_id, $days_until, $review_date ) ) {
			Bulk_Reminder_Queue::send_isolated(
				static fn() => $email->send_document_review_reminder( $document_id, $owner_user_id, $days_until, $review_date ),
				Bulk_Reminder_Queue::KIND_REVIEW,
				(int) $owner_user_id,
				(int) $document_id
			);
		}

		return true;
	}

	/**
	 * Whole days from today to a review date; 0 or less = due or overdue.
	 *
	 * Calendar days on the site's calendar ({@see Clock::local_days_between()}), read
	 * strictly: a stored value that is not a real `Y-m-d` day has no answer, and null is
	 * not "overdue" (F-S21-04) — strtotime() on it was false, which the old sum turned
	 * into a huge negative count and a spurious "Review Due" notice.
	 *
	 * @param string $next_review A `dpma_next_review_date` value (Y-m-d).
	 * @return int|null Days until it; null when it is not a real day.
	 */
	private static function review_days_until( string $next_review ): ?int {
		return Clock::local_days_between( Clock::today(), $next_review );
	}

	/**
	 * Get the IDs of the documents whose review date may call for a notice today.
	 *
	 * Pages of 100, by ID, read as IDs only: no document body, no meta and no
	 * term is loaded here. The database keeps the documents whose review date is
	 * today or earlier, or falls on a reminder lead day (`Y-m-d` compares correctly
	 * as a string), so the work is bounded by the notices owed rather than by
	 * every document that carries a review date. That is a superset of what is
	 * owed: a stored value that is not a real day can still match (an empty one
	 * sorts before today), and dispatch_review_reminders() drops it with the
	 * strict day check ({@see review_days_until()}) and applies the already-sent
	 * queue, so this is only a pre-filter.
	 *
	 * @param int[] $reminder_days Lead-time days before the review date to notify on.
	 * @return int[]
	 */
	private function get_documents_with_review_dates( array $reminder_days ): array {
		$document_cpt = Content_Keys::document();

		// Due or overdue (today or earlier), or exactly a lead day away.
		$today    = Clock::today();
		$today_dt = Clock::parse_local_day( $today );
		$lead_on  = array();
		if ( null !== $today_dt ) {
			foreach ( $reminder_days as $lead ) {
				if ( (int) $lead > 0 ) {
					$lead_on[] = $today_dt->modify( '+' . (int) $lead . ' days' )->format( 'Y-m-d' );
				}
			}
		}
		$lead_on = array_values( array_unique( $lead_on ) );

		$meta_query = array(
			array(
				'key'     => 'dpma_next_review_date',
				'value'   => $today,
				'compare' => '<=',
				'type'    => 'CHAR',
			),
		);
		if ( array() !== $lead_on ) {
			$meta_query[]            = array(
				'key'     => 'dpma_next_review_date',
				'value'   => $lead_on,
				'compare' => 'IN',
			);
			$meta_query['relation'] = 'OR';
		}

		$collected = array();
		$after_id  = 0;
		do {
			// F-S21-05 — keyset paging in ID order, not OFFSET over the default `post_date DESC`:
			// that key is not unique, and a document leaving the meta set between pages shifts an
			// OFFSET window and skips the next one (a lead-day reminder missed for good).
			$cursor = static function ( $where ) use ( $after_id ): string {
				global $wpdb;

				return (string) $where . $wpdb->prepare( ' AND %i.ID > %d', $wpdb->posts, $after_id );
			};

			add_filter( 'posts_where', $cursor );
			try {
				$query = new \WP_Query(
					array(
						'post_type'              => $document_cpt,
						'dpma_apply_visibility'  => false, // System query (cron): there is no viewer.
						'post_status'            => 'publish',
						'posts_per_page'         => 100,
						'orderby'                => 'ID',
						'order'                  => 'ASC',
						'fields'                 => 'ids',
						'no_found_rows'          => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Cron only: the meta_key is indexed but the date-value IN is not; bounded to 100-row keyset pages in ID order, ids only, no found_rows and no cache priming.
						'meta_query'             => $meta_query,
					)
				);
			} finally {
				remove_filter( 'posts_where', $cursor );
			}

			foreach ( $query->posts as $post_id ) {
				$after_id    = max( $after_id, (int) $post_id );
				$collected[] = (int) $post_id;
			}

			$has_more = count( $query->posts ) === 100;
		} while ( $has_more );

		return $collected;
	}

	/**
	 * Get assigned owner user ID for a document.
	 *
	 * @param int $document_id Document ID.
	 * @return int
	 */
	private static function get_document_owner_user_id( int $document_id ): int {
		$owner_slug = get_post_meta( $document_id, 'dpma_document_owner', true );
		if ( ! $owner_slug ) {
			return 0;
		}

		$assignments = get_option( 'dpma_document_owner_assignments', array() );
		return isset( $assignments[ $owner_slug ] ) ? absint( $assignments[ $owner_slug ] ) : 0;
	}

	/**
	 * Read a reminder queue option as an array.
	 *
	 * A stored non-array value (a legacy row, a manual edit, a failed unserialize)
	 * would throw a TypeError the moment it is indexed or filtered under PHP 8 and
	 * take the whole cron callback with it, so no review or compliance reminder
	 * would go out. It reads as an empty queue instead, as the reminder ledger
	 * already does.
	 *
	 * @param string $option Queue option name.
	 * @return array<string,int> Key => time sent.
	 */
	private static function stored_queue( string $option ): array {
		$queue = get_option( $option, array() );

		return is_array( $queue ) ? $queue : array();
	}

	/**
	 * Change a whole-array reminder option (the sent-ledger, the compliance queue)
	 * under its mutex: the one way any code writes either of them.
	 *
	 * F-S32-01 — both options are stored as one array and were changed by
	 * read → edit → `update_option()` from the cron drain, the prunes and the
	 * privacy eraser, so a write from one request silently undid another's (an
	 * erased entry came back, a recorded send was lost and mailed twice). Every
	 * writer now runs here: the mutex is taken, the option is re-read past the
	 * object cache (a write that just released the mutex may not be in it), the
	 * caller's closure returns the new array, and the option is written only when
	 * it changed. Keep the closure to array work; mail is sent after this returns.
	 *
	 * A write that fails (update_option() returns false: on an old database default
	 * a very large array no longer fits its column) is logged as a warning and
	 * reported as false, like a held mutex. The send paths ignore the result and go
	 * on mailing what the closure collected, so a failed save can at worst repeat a
	 * reminder the same day, and never stops reminders; the eraser reads false as
	 * "not done" and is called again, so a failed erase is not reported as done.
	 *
	 * @param string   $option Option name.
	 * @param callable $change Receives the stored array; returns the array to store,
	 *                         or null to leave the option as it is.
	 * @return bool True when the closure ran and any change was saved; false when the
	 *              mutex stayed held past the wait (nothing was read or written) or the
	 *              save failed. The caller skips this tick (cron) or asks to be called
	 *              again (the eraser).
	 */
	public static function mutate_option_map( string $option, callable $change ): bool {
		$saved = true;
		$ran   = Atomic::locked(
			'cron|' . $option,
			static function () use ( $option, $change, &$saved ): void {
				wp_cache_delete( $option, 'options' );
				$stored = self::stored_queue( $option );
				$next   = $change( $stored );
				if ( is_array( $next ) && $next !== $stored ) {
					// Only an explicit false is a failed write; a stub or filter that
					// returns null still counts as written.
					$saved = false !== update_option( $option, $next, false );
				}
			},
			Atomic::COUNTER_WAIT_MS
		);

		if ( $ran && ! $saved ) {
			Event_Log::warning( 'cron_option_write_failed', array( 'option' => $option ) );
		}

		return $ran && $saved;
	}

	/**
	 * The retention a registry store declares as a TTL, in seconds.
	 *
	 * The registry's TTL is the one value: the privacy text states it and the
	 * prunes below cut at it, so the two cannot drift (PV-F-S31-02).
	 *
	 * @param string $store_id Privacy_Registry store id.
	 * @return int
	 */
	private static function registry_ttl( string $store_id ): int {
		return (int) ( Privacy_Registry::STORES[ $store_id ]['retention']['ttl'] ?? 0 );
	}

	/**
	 * Cleanup old compliance reminder queue entries.
	 *
	 * Run by the daily registry retention sweep (RETENTION_ENFORCEMENT), so the
	 * queue's declared retention holds when compliance reminders are off, not
	 * due, or have nobody to remind (PV-F-S24-01); a compliance run also calls it.
	 */
	public static function cleanup_compliance_queue(): void {
		$cutoff = time() - self::registry_ttl( 'compliance_reminder_queue' );

		// A held mutex defers the cleanup to the next run.
		self::mutate_option_map(
			Privacy_Registry::OPTION_COMPLIANCE_QUEUE,
			static function ( array $queued ) use ( $cutoff ): array {
				return array_filter(
					$queued,
					static function ( $timestamp ) use ( $cutoff ) {
						return $timestamp > $cutoff;
					}
				);
			}
		);
	}

	/**
	 * Cleanup old review reminder queue entries (dpma_review_reminder_queue).
	 *
	 * A lead-day entry only has to outlive the day it was sent. A due entry is
	 * what stops an overdue document being announced on every run, so it is kept
	 * for a year: a document still overdue after that is told once more.
	 */
	private function cleanup_review_queue(): void {
		$cutoff = strtotime( '-35 days' );
		$due_by = strtotime( '-1 year' );

		// Under the ledger's mutex, as the drain records into it (F-S21-01); a held mutex defers the cleanup to the next run.
		self::mutate_option_map(
			'dpma_review_reminder_queue',
			static function ( array $queued ) use ( $cutoff, $due_by ): array {
				return array_filter(
					$queued,
					static function ( $timestamp, $key ) use ( $cutoff, $due_by ) {
						return $timestamp > ( false !== strpos( (string) $key, '_due_' ) ? $due_by : $cutoff );
					},
					ARRAY_FILTER_USE_BOTH
				);
			}
		);
	}

	/**
	 * Delete comprehension-quiz attempt records whose window has ended (PRIV-03).
	 *
	 * The durable attempt record (user meta, written by
	 * Comprehension::record_failed_attempt()) carries its own expiry, applied on
	 * read; nothing deleted it, so a person's failed attempts stayed on their
	 * profile indefinitely. Batched by meta id.
	 *
	 * @return void
	 */
	public static function purge_expired_compq_attempts(): void {
		global $wpdb;

		$cursor = 0;
		$now    = time();

		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention sweep over this plugin's own user-meta prefix; no Core API selects meta by key prefix. Batched by meta id.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT umeta_id, user_id, meta_key, meta_value FROM %i WHERE umeta_id > %d AND meta_key LIKE %s ORDER BY umeta_id ASC LIMIT %d',
					$wpdb->usermeta,
					$cursor,
					$wpdb->esc_like( Privacy_Registry::USER_META_COMPQ_ATTEMPTS_PREFIX ) . '%',
					500
				)
			);

			foreach ( $rows as $row ) {
				$cursor = (int) $row->umeta_id;
				$record = maybe_unserialize( $row->meta_value );
				if ( ! is_array( $record ) || (int) ( $record['expires'] ?? 0 ) <= $now ) {
					delete_user_meta( (int) $row->user_id, (string) $row->meta_key );
				}
			}
			$fetched = count( $rows );
		} while ( 500 === $fetched );
	}

	/**
	 * Remove expired post-redirect notices from every user's profile.
	 *
	 * The registry sweep's enforcer for the `redirect_notices` store: a notice
	 * is otherwise dropped only when its own user next acts.
	 *
	 * @return void
	 */
	public static function purge_redirect_notices(): void {
		if ( class_exists( Redirect_Notice::class ) ) {
			Redirect_Notice::purge_expired();
		}
	}

	/**
	 * Delete owner decisions on held changes older than the edit-suggestion
	 * retention window (PRIV-05, operator decision S7-4).
	 *
	 * The decision (who decided, whose change, the rejection reason) is shown
	 * once to the change's author and removed on the document's next save after
	 * they have seen it — an outcome the author never saw had no other delete
	 * path. It ages out on the same window as the suggestion text it is about.
	 * 0 = keep.
	 *
	 * Run by the daily registry retention sweep (RETENTION_ENFORCEMENT), so a
	 * decision goes within a day of passing the window it is disclosed under
	 * (PV-F-S30-01); it ran on the weekly cleanup event, up to six days late.
	 *
	 * @return void
	 */
	public static function purge_old_review_outcomes(): void {
		$days = self::retention_days( 'dpma_edit_suggestions_retention_days' );
		if ( $days <= 0 ) {
			return;
		}
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		self::walk_post_meta(
			Privacy_Registry::META_REVIEW_OUTCOME,
			static function ( object $row ) use ( $cutoff ): void {
				$outcome = maybe_unserialize( $row->meta_value );
				$date    = is_array( $outcome ) ? (string) ( $outcome['date'] ?? '' ) : '';
				if ( '' === $date || $date < $cutoff ) {
					delete_post_meta( (int) $row->post_id, Privacy_Registry::META_REVIEW_OUTCOME );
				}
			}
		);
	}

	/**
	 * PV-F-S13-01 — delete staged suggestion copies whose suggestion is no longer
	 * pending.
	 *
	 * Applying a suggestion in the editor copies it onto the document with its
	 * ID. Deciding the suggestion removes the copy; this removes the rest: a copy
	 * whose suggestion row the retention purge deleted, or that was decided by a
	 * path that never reached Edit_Suggestions, and a copy with no stored ID. The
	 * editor apply
	 * record staged with the copy goes with it (Edit_Suggestions::delete_staged_copy()).
	 *
	 * @return int Copies deleted.
	 */
	public static function reap_staged_suggestion_copies(): int {
		$suggestions = Edit_Suggestions::instance();
		$reaped      = 0;
		/**
		 * The current page's pending suggestions, by document ID; refilled by the
		 * page callback below before that page's rows are visited.
		 *
		 * @var array<int, object[]> $pending_by
		 */
		$pending_by = array();

		self::walk_post_meta(
			Privacy_Registry::META_PENDING_SUGGESTION,
			static function ( object $row ) use ( &$pending_by, &$reaped ): void {
				$document_id = (int) $row->post_id;
				foreach ( $pending_by[ $document_id ] ?? array() as $pending ) {
					if ( Edit_Suggestions::staged_copy_is( $document_id, (int) $pending->id ) ) {
						return;
					}
				}

				Edit_Suggestions::delete_staged_copy( $document_id );
				++$reaped;
			},
			// F-S32-03 — per page, before its rows are visited: the page's pending
			// suggestions in one query.
			static function ( array $rows ) use ( $suggestions, &$pending_by ): void {
				$document_ids = array_values( array_unique( array_map( static fn( object $row ): int => (int) $row->post_id, $rows ) ) );
				$pending_by   = $suggestions->get_pending_by_documents( $document_ids );
			}
		);

		return $reaped;
	}

	/**
	 * F-S6-01 — delete editor-mode apply records past their one-hour lifetime.
	 *
	 * Edit_Suggestions::staged_apply_record() already ignores a lapsed record; this
	 * removes it from the document, so the reviewer's changelog entry and review note
	 * are not kept longer than the registry declares. Run by the daily registry
	 * retention sweep (RETENTION_ENFORCEMENT). The stored value on the row is judged
	 * as it is, so the walk reads no post's meta.
	 *
	 * @since 1.0.0
	 *
	 * @return int Records deleted.
	 */
	public static function reap_lapsed_apply_records(): int {
		$reaped = 0;

		self::walk_post_meta(
			Privacy_Registry::META_PENDING_APPLY,
			static function ( object $row ) use ( &$reaped ): void {
				if ( Edit_Suggestions::apply_record_lapsed( maybe_unserialize( $row->meta_value ) ) ) {
					delete_post_meta( (int) $row->post_id, Privacy_Registry::META_PENDING_APPLY );
					++$reaped;
				}
			}
		);

		return $reaped;
	}

	/**
	 * Visit every row of one plugin post-meta key, batched by meta id.
	 *
	 * The visitor may delete the row it is given: the walk pages on meta id, not
	 * on an offset, so a deletion never makes it skip a row.
	 *
	 * @param string        $meta_key Plugin post-meta key.
	 * @param callable      $visit    function ( object $row ): void — meta_id, post_id, meta_value.
	 * @param callable|null $page     Optional function ( object[] $rows ): void, run once per
	 *                                non-empty page before its rows are visited, so a visitor
	 *                                can read what the page needs in one batch.
	 */
	private static function walk_post_meta( string $meta_key, callable $visit, ?callable $page = null ): void {
		global $wpdb;

		$cursor = 0;
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention sweep over one plugin post-meta key, batched by meta id; WP_Query cannot page meta rows.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT meta_id, post_id, meta_value FROM %i WHERE meta_id > %d AND meta_key = %s ORDER BY meta_id ASC LIMIT %d',
					$wpdb->postmeta,
					$cursor,
					$meta_key,
					500
				)
			);

			if ( null !== $page && array() !== $rows ) {
				$page( $rows );
			}
			foreach ( $rows as $row ) {
				$cursor = (int) $row->meta_id;
				$visit( $row );
			}
			$fetched = count( $rows );
		} while ( 500 === $fetched );
	}

	/**
	 * Delete rows older than their retention window from the plugin tables whose
	 * window is a setting (search, view, acknowledgement, edit-suggestion,
	 * feedback and PDF-download records).
	 *
	 * Retention is controlled by saved settings (0 = keep indefinitely).
	 * Filters are still supported for programmatic overrides.
	 *
	 * RA-PRIV-S1-05 — runs on the daily registry retention sweep
	 * (RETENTION_ENFORCEMENT). On the weekly cleanup event a row outlived the
	 * disclosed "deleted after N days" by up to six days.
	 *
	 * @return void
	 */
	public static function purge_option_window_tables(): void {
		global $wpdb;

		// Search logs retention — the same resolver the privacy-policy text
		// states (setting, else default, then the option-named filter; 0 = keep
		// indefinitely), so the two can never disagree (PRIV-B2).
		$search_retention = self::retention_days( 'dpma_search_log_retention_days' );

		if ( $search_retention > 0 ) {
			$search_cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$search_retention} days" ) );

			self::announce_purge( 'search_logs', self::purge_rows_before( $wpdb->prefix . 'dpma_search_logs', 'searched_at', $search_cutoff ) );
		}

		// View logs retention — same resolver (PRIV-B2).
		$view_retention = self::retention_days( 'dpma_view_log_retention_days' );

		if ( $view_retention > 0 ) {
			$view_cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$view_retention} days" ) );

			self::announce_purge( 'view_logs', self::purge_rows_before( $wpdb->prefix . 'dpma_view_logs', 'viewed_at', $view_cutoff ) );
		}

		// Retention for surfaces that previously had no automated cleanup.
		// Each window is an integer day count read via retention_days()
		// (0 = keep indefinitely); defaults live in RETENTION_DEFAULTS.
		$retention_map = array(
			// Acknowledgements: the compliance audit trail — kept indefinitely
			// unless an admin sets a window (D-1), and even then only rows a
			// later acknowledgement has superseded are pruned (keep_latest).
			array(
				'option'      => 'dpma_ack_retention_days',
				'store'       => 'ack_rows',
				'table'       => $wpdb->prefix . 'dpma_acknowledgements',
				'column'      => 'acknowledged_at',
				'keep_latest' => true,
			),
			array(
				'option' => 'dpma_edit_suggestions_retention_days',
				'store'  => 'edit_suggestions',
				'table'  => $wpdb->prefix . 'dpma_edit_suggestions',
				'column' => 'created_at',
			),
			array(
				'option' => 'dpma_faq_feedback_retention_days',
				'store'  => 'faq_feedback',
				'table'  => $wpdb->prefix . 'dpma_faq_feedback',
				'column' => 'created_at',
			),
			array(
				'option' => 'dpma_pdf_downloads_retention_days',
				'store'  => 'pdf_downloads',
				'table'  => $wpdb->prefix . 'dpma_pdf_downloads',
				'column' => 'downloaded_at',
			),
		);

		foreach ( $retention_map as $spec ) {
			$days = self::retention_days( $spec['option'] );
			if ( $days <= 0 ) {
				continue;
			}
			$cutoff = gmdate( 'Y-m-d H:i:s', strtotime( "-{$days} days" ) );

			self::announce_purge(
				$spec['store'],
				self::purge_rows_before( $spec['table'], $spec['column'], $cutoff, ! empty( $spec['keep_latest'] ) )
			);
		}
	}

	/**
	 * Delete a plugin table's rows older than a cutoff, in keyset pages.
	 *
	 * F-S23-01 — one unbounded DELETE was written for steady state. The first
	 * sweep after a window is set on a never-pruned table (the acknowledgement
	 * table can be years deep) was one long locking statement on the table live
	 * writes go to. Each page now SELECTs up to PURGE_PAGE ids after the last one
	 * (primary-key order) and DELETEs those ids, until a page comes back short or
	 * the run has spent {@see self::$purge_seconds} on this table; whatever is
	 * left is resumed by the next daily run. The same rows go, a page at a time.
	 *
	 * Keep-latest (the acknowledgements table) — PHP-B06: never a person's latest
	 * acknowledgement of a document. It is the current compliance evidence
	 * (validity, reminders, escalation and page gates all read it). The table is
	 * append-only, so a row with a higher id for the same user and document is a
	 * later acknowledgement; only rows superseded that way, and older than the
	 * window, are selected.
	 *
	 * PRIV-38 — an erased person's rows are anonymised to user_id 0, and that one
	 * value stands for MANY people. Matched on user_id, a later anonymised row for
	 * the same document "superseded" an earlier one that belonged to someone else,
	 * so it was deleted as a duplicate it never was. A row without a person is
	 * nobody's latest, so the prune leaves it (`old.user_id > 0`), and the DELETE
	 * asks again, so a row anonymised between the SELECT and the DELETE is kept.
	 * The DELETE re-checks the cutoff for the same reason.
	 *
	 * @param string $table       Plugin table (from the hardcoded maps in purge_option_window_tables()).
	 * @param string $column      Its UTC DATETIME column.
	 * @param string $cutoff      UTC 'Y-m-d H:i:s'; rows strictly older are removed.
	 * @param bool   $keep_latest Acknowledgements only: keep each person's latest row per document.
	 * @return int Rows removed.
	 */
	private static function purge_rows_before( string $table, string $column, string $cutoff, bool $keep_latest = false ): int {
		global $wpdb;

		$deadline = microtime( true ) + self::$purge_seconds;
		$after    = 0;
		$removed  = 0;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Direct query on a plugin-owned custom table; nothing object-cacheable. Table and column identifiers (from the hardcoded maps in purge_option_window_tables()) passed via %i placeholders; values bound via prepare().
		do {
			if ( $keep_latest ) {
				$ids = $wpdb->get_col(
					$wpdb->prepare(
						'SELECT old.id FROM %i AS old WHERE old.id > %d AND old.user_id > 0 AND old.%i < %s AND EXISTS ( SELECT 1 FROM %i AS newer WHERE newer.user_id = old.user_id AND newer.document_id = old.document_id AND newer.id > old.id ) ORDER BY old.id ASC LIMIT %d',
						array( $table, $after, $column, $cutoff, $table, self::PURGE_PAGE )
					)
				);
			} else {
				$ids = $wpdb->get_col(
					$wpdb->prepare(
						'SELECT id FROM %i WHERE id > %d AND %i < %s ORDER BY id ASC LIMIT %d',
						array( $table, $after, $column, $cutoff, self::PURGE_PAGE )
					)
				);
			}

			$ids = array_map( 'intval', is_array( $ids ) ? $ids : array() );
			if ( array() === $ids ) {
				break;
			}
			$fetched = count( $ids );
			$after   = (int) end( $ids );
			$values  = array_merge( array( $table ), $ids, array( $column, $cutoff ) );

			if ( $keep_latest ) {
				$deleted = $wpdb->query(
					$wpdb->prepare(
						'DELETE FROM %i WHERE id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) AND %i < %s AND user_id > 0',
						$values
					)
				);
			} else {
				$deleted = $wpdb->query(
					$wpdb->prepare(
						'DELETE FROM %i WHERE id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) AND %i < %s',
						$values
					)
				);
			}
			if ( false === $deleted ) {
				break;
			}
			$removed += (int) $deleted;
		} while ( self::PURGE_PAGE === $fetched && microtime( true ) < $deadline );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return $removed;
	}

	/**
	 * Announce that a retention sweep removed rows from a store.
	 *
	 * Fires the action every erasure fires, so each cache built from the
	 * store's rows (the "Did you mean" pool, the analytics aggregates, the
	 * Compliance Overview KPIs) drops them instead of serving what the sweep
	 * just removed until it expires. Nothing fires when nothing was removed.
	 *
	 * @param string   $store_id Privacy_Registry store id.
	 * @param int|bool $deleted  Rows removed ($wpdb->query()'s result; false on error).
	 * @return void
	 */
	private static function announce_purge( string $store_id, $deleted ): void {
		if ( (int) $deleted <= 0 ) {
			return;
		}
		/** This action is documented in includes/class-privacy.php */
		do_action( 'dpma_personal_data_erased', $store_id, 0 );
	}

	/**
	 * Get users needing acknowledgement for a document
	 *
	 * The document's REQUIRED audience (Acknowledgements::get_required_user_ids():
	 * the target audience limited to who may view the document, less anyone
	 * the `dpma_user_must_acknowledge` filter excuses — the rule
	 * user_must_acknowledge() applies, F-S12-02) without a valid
	 * acknowledgement.
	 *
	 * "Without a valid acknowledgement" is the set difference against the
	 * valid-acknowledgement read model — the same rule as
	 * has_valid_acknowledgement(), by one query, with no per-user matrix.
	 * A resume cursor (`$after_id`) and a window (`$limit`) bound the READS, not
	 * only the sends (F-S32-02): the target audience is read as IDs only, ordered,
	 * and cut after the cursor FIRST; the obligation filter (and the view test
	 * inside it, which may load users) then walks what remains a chunk at a time
	 * and stops once the window is full, and only that window is loaded as users.
	 * The view test and the excusal filter judge each user on their own, so a chunk
	 * gives the same answer for its people as the whole audience would. A caller
	 * that mails in batches asks for the batch plus one to learn whether more remain.
	 *
	 * @param int      $document_id Document ID.
	 * @param int|null $after_id    Only users with an ID above this (null: from the start).
	 * @param int|null $limit       At most this many users (null: all). The result is then ordered by ID.
	 * @return array Users with ID, user_email and display_name.
	 */
	public function get_users_needing_acknowledgement( int $document_id, ?int $after_id = null, ?int $limit = null ): array {
		// Audience::get_target_user_ids() merges target_roles and target
		// user-lists (G15) into a single deduplicated set of IDs; nobody is
		// loaded to read it. The cursor cuts it before anything else runs.
		$audience = array_values( array_unique( array_map( 'intval', Audience::get_target_user_ids( $document_id ) ) ) );
		sort( $audience );
		if ( null !== $after_id ) {
			$audience = array_values( array_filter( $audience, static fn( int $user_id ): bool => $user_id > $after_id ) );
		}

		$total = count( $audience );
		$want  = null === $limit ? $total : max( 0, $limit );
		if ( 0 === $total || 0 === $want ) {
			return array();
		}

		// Unbounded, one chunk is the whole (cut) audience, as before; bounded, a
		// chunk holds twice the window (at least 200), so one chunk usually fills it.
		$chunk_size       = null === $limit ? $total : max( 2 * $want, 200 );
		$acknowledgements = Acknowledgements::instance();
		$valid            = null;
		$users            = array();
		$have             = 0;

		for ( $from = 0; $from < $total && $have < $want; $from += $chunk_size ) {
			// The required audience narrows the chunk to the people who owe an acknowledgement.
			$required = $acknowledgements->get_required_user_ids( $document_id, array_slice( $audience, $from, $chunk_size ) );
			if ( empty( $required ) ) {
				continue;
			}

			// One valid-set read per call, made only once someone is required.
			if ( null === $valid ) {
				$valid = $acknowledgements->get_valid_ack_user_ids_by_doc( array( $document_id ) )[ $document_id ] ?? array();
			}

			$outstanding = array();
			foreach ( array_unique( array_map( 'intval', $required ) ) as $user_id ) {
				if ( ! isset( $valid[ $user_id ] ) ) {
					$outstanding[] = $user_id;
				}
			}
			sort( $outstanding );

			// Hydrate to the WP_User objects the existing reminder template
			// expects (display_name, user_email) — the window only. A user deleted
			// since the audience was resolved leaves a gap, so the window is topped
			// up from the IDs that follow (in this chunk, then the next) rather than
			// coming back short while more remain (a short batch reads to the drain
			// as "no more").
			$count  = count( $outstanding );
			$offset = 0;
			while ( $have < $want && $offset < $count ) {
				$slice   = array_slice( $outstanding, $offset, $want - $have );
				$offset += count( $slice );
				$loaded  = get_users(
					array(
						'include' => $slice,
						'fields'  => array( 'ID', 'user_email', 'display_name' ),
					)
				);
				$users   = array_merge( $users, is_array( $loaded ) ? $loaded : array() );
				$have    = count( $users );
			}
		}

		if ( null !== $after_id || null !== $limit ) {
			usort( $users, static fn( $a, $b ): int => (int) $a->ID <=> (int) $b->ID );
		}

		return $users;
	}
}
