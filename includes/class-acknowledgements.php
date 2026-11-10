<?php
/**
 * Acknowledgements Manager
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-atomic.php';
require_once __DIR__ . '/class-kpi-invalidation.php';

/**
 * Class Acknowledgements
 *
 * Handles document acknowledgement functionality.
 */
class Acknowledgements {

	/**
	 * Singleton instance
	 *
	 * @var Acknowledgements|null
	 */
	private static ?Acknowledgements $instance = null;

	/**
	 * Database table name
	 *
	 * @var string
	 */
	private string $table_name;

	/**
	 * Request-level cache for get_user_acknowledgement() keyed by "docId:userId".
	 *
	 * @var array<string, object|null>
	 */
	private array $ack_cache = array();

	/**
	 * Milliseconds record_acknowledgement() waits for another writer's mutex on
	 * the same (document, user). The critical section is one SELECT and one
	 * INSERT, so a live holder is gone in milliseconds; a holder still there after
	 * this wait has crashed, and the write then proceeds unlocked (see
	 * record_acknowledgement()) rather than refuse a person's acknowledgement.
	 */
	private const WRITE_LOCK_WAIT_MS = 1000;

	/**
	 * Transient key for the cached ack-required document-ID universe (OOS-PERF-2).
	 *
	 * @var string
	 */
	private const ACK_REQUIRED_IDS_TRANSIENT = 'dpma_ack_required_doc_ids';

	/**
	 * The most documents get_ack_required_documents() returns: the picker is a
	 * bounded `<select>`, not a paginated archive. A surface that prints the list
	 * compares it with the uncapped get_ack_required_document_ids() and says so
	 * when the obligation set is longer (F-S15-01).
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const ACK_PICKER_BOUND = 500;

	/**
	 * Rows per page the reminder sweeps read from get_expired_acknowledgements_page()
	 * (F-S15-09) and get_acknowledgements_expiring_page() (S34-03): enough to keep
	 * the query count of a large backlog low, small enough that a cron request
	 * holds only one page of rows (each with a name, an email and a title) at a
	 * time.
	 *
	 * @since 1.0.0
	 *
	 * @var int
	 */
	public const EXPIRED_PAGE_SIZE = 500;

	/**
	 * The document meta the obligation predicate reads, apart from the three gate
	 * keys Visibility owns (F-S48-01): {@see user_must_acknowledge()} (the
	 * ack-required flag, Document_Status::is_actionable(), the audience) and
	 * {@see has_valid_acknowledgement()} (the current version).
	 *
	 * A batch caller primes exactly these for its documents with
	 * Visibility::prime_meta_keys(), plus Visibility::prime_gate_meta(), instead of
	 * loading every meta row of every document with update_meta_cache(). A unit
	 * test (AckPredicateMetaKeysGuardTest) fails when one of those readers reads a
	 * key that is in neither set, so the list cannot drift from the code.
	 *
	 * @var string[]
	 */
	public const ACK_PREDICATE_META_KEYS = array(
		'dpma_ack_required',
		'dpma_current_version',
		...Document_Status::PREDICATE_META_KEYS,
		...Audience::PREDICATE_META_KEYS,
	);

	/**
	 * Site option holding the named acknowledgement expiry schedules.
	 *
	 * Shape (F-S1-18): `array{ next_id:int, schedules: list<array{ id:int, name:string, dates:string[] }> }`.
	 * A document's `dpma_ack_expiry_schedule` meta holds a schedule's `id`, which
	 * never changes and is never handed out twice (`next_id` is the high-water
	 * mark), so the sanitizer can renumber nothing a document points at.
	 */
	public const SCHEDULES_OPTION = 'dpma_ack_schedules';

	/**
	 * Marks the integrity seal (see seal_row()): a keyed MAC over every evidence
	 * column of the row and the document's title. The only scheme 1.0.0 reads.
	 */
	public const INTEGRITY_SEAL_V4_PREFIX = 'v4:';

	/**
	 * Largest ack-ID list bound into one stored-title read (see stored_titles_by_ack()).
	 */
	private const STORED_TITLE_CHUNK = 500;

	/**
	 * Every evidence column of the row, in the order they are sealed. Anything
	 * that reads a row in order to verify or re-seal it must select all of these
	 * (and the title: SEALED_COLUMNS_V4).
	 *
	 * @var string[]
	 */
	public const SEALED_COLUMNS = array(
		'ack_source',
		'acknowledged_at',
		'comprehension_answers',
		'comprehension_questions',
		'comprehension_score',
		'content_hash_at_ack',
		'custom_text',
		'delegated_by',
		'delegation_reason',
		'document_id',
		'dwell_seconds',
		'expires_at',
		'ip_address',
		'role_at_ack',
		'scroll_pct',
		'user_id',
		'version',
	);

	/**
	 * The columns the `v4:` seal covers: the evidence columns and the title. The
	 * title is read through {@see stored_titles_by_ack()}, not the reader SQL.
	 *
	 * @var string[]
	 */
	public const SEALED_COLUMNS_V4 = array(
		...self::SEALED_COLUMNS,
		'document_title',
	);

	/**
	 * The insert format of each column the writer may store. wpdb reads a format
	 * list by position, so the list is built from the row's own keys
	 * ({@see record_acknowledgement()}) and an optional column cannot shift it.
	 */
	private const ROW_FORMATS = array(
		'user_id'                 => '%d',
		'document_id'             => '%d',
		'version'                 => '%s',
		'acknowledged_at'         => '%s',
		'expires_at'              => '%s',
		'ip_address'              => '%s',
		'custom_text'             => '%s',
		'role_at_ack'             => '%s',
		'ack_source'              => '%s',
		'content_hash_at_ack'     => '%s',
		'dwell_seconds'           => '%d',
		'scroll_pct'              => '%d',
		'comprehension_questions' => '%s',
		'comprehension_answers'   => '%s',
		'comprehension_score'     => '%d',
		'delegated_by'            => '%d',
		'delegation_reason'       => '%s',
		'document_title'          => '%s',
		'record_integrity_hash'   => '%s',
	);

	/**
	 * Largest document-ID list bound into one valid-set read (see fetch_valid_ack_expiries()).
	 */
	private const VALID_ACK_DOC_CHUNK = 500;

	/**
	 * Largest user-ID list bound into one valid-set read that is limited to some users
	 * (see fetch_valid_ack_expiries()). A public caller may pass any number of users.
	 */
	private const VALID_ACK_USER_CHUNK = 1000;

	/**
	 * Most rows one valid-set statement returns. The document chunk bounds the IN
	 * list; this bounds the rows a statement can hydrate, so peak memory follows
	 * the page, not every valid pair of 500 documents (PERF-S1-08).
	 */
	private const VALID_ACK_PAGE_ROWS = 10000;

	/**
	 * Rows per valid-set statement. Starts at VALID_ACK_PAGE_ROWS; a property only
	 * so the page-boundary test can shrink it without a public filter.
	 *
	 * @var int
	 */
	private int $valid_ack_page_rows = self::VALID_ACK_PAGE_ROWS;

	/**
	 * Transient holding the Acknowledgements screen's per-document summary rows
	 * (Admin\Acknowledgements_List_Table). Derived from the ack-required document
	 * set, so it is made stale with it (flush_ack_required_ids_cache()) and with
	 * the Compliance Overview KPIs (Plugin::register_kpi_cache_invalidation()).
	 *
	 * @since 1.0.0
	 */
	public const OVERVIEW_ROWS_CACHE_KEY = 'dpma_ack_overview_rows';

	/**
	 * Transient holding the Compliance Overview's KPI payload
	 * (Admin\Compliance_Overview::get_kpis()).
	 *
	 * @since 1.0.0
	 */
	public const OVERVIEW_KPI_CACHE_KEY = 'dpma_overview_kpi_v1';

	/**
	 * Transient holding the dashboard widget's outstanding-users figure
	 * (Admin\Dashboard_Widget).
	 *
	 * @since 1.0.0
	 */
	public const OUTSTANDING_COUNT_CACHE_KEY = 'dpma_outstanding_user_count';

	/**
	 * Option holding the generation of the whole-library aggregates (the three
	 * caches above). A write that changes who is outstanding replaces it instead
	 * of deleting them; a cached value built under an older generation is stale,
	 * not missing (see {@see kpi_cache_read()}). Not autoloaded.
	 *
	 * @since 1.0.0
	 */
	public const KPI_GENERATION_OPTION = 'dpma_kpi_generation';

	/**
	 * Single cron event that rebuilds the stale aggregates
	 * ({@see Cron::refresh_kpi_caches()}). Carries the cache key it refreshes, so it
	 * is on Cron::SINGLE_EVENT_HOOKS.
	 *
	 * @since 1.0.0
	 */
	public const KPI_REFRESH_HOOK = 'dpma_refresh_kpis';

	/**
	 * How long a whole-library aggregate is kept, in seconds.
	 *
	 * Longer than it is trusted ({@see self::KPI_SOFT_TTL}): the copy must still be
	 * there when an admin returns after a short idle, to be served while a
	 * background event rebuilds it. It is also the bound on staleness when WP-Cron
	 * does not run. One value for the three aggregates, so they cannot drift.
	 *
	 * @since 1.0.0
	 */
	public const KPI_CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * How long a whole-library aggregate is trusted, in seconds.
	 *
	 * Time passing changes the figures with no write to mark them stale (an
	 * acknowledgement expiring, a role change), so a copy older than this is
	 * revalidated in the background on the next read
	 * ({@see kpi_cache_read()}'s `$soft_ttl`).
	 *
	 * @since 1.0.0
	 */
	public const KPI_SOFT_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Name prefix of the paged reports' cached sets ({@see report_set()}).
	 *
	 * The Outstanding Users, Policy and Campaign reports page over a set built
	 * from the whole library or a whole audience. Each set is kept here so that a
	 * click to the next page slices it instead of building it again (F-S13-03).
	 * The sets hold user IDs, so they are deleted outright when a person is
	 * erased or leaves the site ({@see drop_report_sets()}).
	 *
	 * @since 1.0.0
	 */
	public const REPORT_SET_PREFIX = 'dpma_ack_report_';

	/**
	 * Transient holding the token every cached report set is stamped with.
	 *
	 * A random token, not a counter, moved by any input to the sets
	 * ({@see rotate_report_set_generation()}). When it is missing, a new one is
	 * drawn, so a token lost to cache eviction can never match an older set.
	 *
	 * @since 1.0.0
	 */
	public const REPORT_SET_GENERATION_KEY = self::REPORT_SET_PREFIX . 'generation';

	/**
	 * Transient listing the report-set names written, so that an erasure can
	 * delete each one by name (there is no delete-by-prefix under an object cache).
	 */
	private const REPORT_SET_INDEX_KEY = self::REPORT_SET_PREFIX . 'keys';

	/**
	 * Longest a report set is kept, in seconds. It is never served once an input
	 * has changed or a time boundary has passed; this bounds how long the user IDs
	 * stay stored when nobody pages.
	 *
	 * @since 1.0.0
	 */
	public const REPORT_SET_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Document meta that the report sets read and that is not already covered
	 * when it is written: the obligation predicate's keys and Visibility's three
	 * gate keys (Visibility::GATE_META_KEYS, which is private and repeated here;
	 * AckReportPagedSetCacheTest fails if the two lists drift). The ack-required
	 * flag is left out because its write already drops the ack-required set and
	 * moves the KPI generation.
	 *
	 * @var string[]
	 */
	private const REPORT_SET_DOCUMENT_META_KEYS = array(
		'dpma_current_version',
		'dpma_confidentiality',
		'dpma_audience',
		...Document_Status::PREDICATE_META_KEYS,
		...Audience::PREDICATE_META_KEYS,
	);

	/**
	 * Options the report sets depend on. A write to any of them makes every set
	 * stale. The roles option is added at run time because its name carries the
	 * table prefix.
	 *
	 * - `dpma_reack_trigger_level`: version validity (is_acknowledgement_version_valid()).
	 * - Audience::OPTION_MAX_USERS: the audience size limit.
	 * - `dpma_document_cpt`: which post type is a document.
	 * - `timezone_string`, `gmt_offset`: the site day that effective dates and excusal dates are judged on.
	 *
	 * @var string[]
	 */
	private const REPORT_SET_OPTIONS = array(
		'dpma_reack_trigger_level',
		Audience::OPTION_MAX_USERS,
		'dpma_document_cpt',
		'timezone_string',
		'gmt_offset',
	);

	/**
	 * Request-level memo for get_ack_required_document_ids().
	 *
	 * @var int[]|null
	 */
	private ?array $ack_required_ids = null;

	/**
	 * Markup the banner's own fragments may carry, applied with wp_kses() where
	 * each is placed in the form template.
	 */
	private const KSES_NOSCRIPT = array(
		'noscript' => array(),
		'p'        => array( 'class' => true ),
	);

	/**
	 * The no-JS comprehension quiz (render_no_js_quiz()): every value in it is
	 * escaped as it is built; this is the shape it may take.
	 */
	private const KSES_NO_JS_QUIZ = array(
		'noscript' => array(),
		'div'      => array(
			'class'            => true,
			'role'             => true,
			'aria-labelledby'  => true,
			'aria-describedby' => true,
		),
		'h4'       => array(
			'class' => true,
			'id'    => true,
		),
		'p'        => array(
			'class' => true,
			'id'    => true,
		),
		'label'    => array( 'class' => true ),
		'span'     => array( 'class' => true ),
		'input'    => array(
			'type'     => true,
			'name'     => true,
			'value'    => true,
			'required' => true,
		),
	);

	private const KSES_RETRY_BUTTON = array(
		'button' => array(
			'type'             => true,
			'class'            => true,
			'data-compq-retry' => true,
			'hidden'           => true,
		),
	);

	private const KSES_NOTICE = array(
		'div' => array(
			'class' => true,
			'id'    => true,
			'role'  => true,
		),
	);

	/**
	 * How the current acknowledgement request is answered: 'ajax' (JSON, the
	 * script's path) or 'post' (a redirect back to the document, the no-JS form
	 * post). Set by the entry point; the validation between is shared.
	 *
	 * @var string
	 */
	private string $ack_responder = 'ajax';

	/**
	 * Document the current acknowledgement request names, once it has been
	 * read. Posted, so not yet judged: redirect_to_document() asks before it
	 * builds a permalink from it. A refusal that comes before the posted ID is
	 * read holds the referring document instead (referring_document_id()).
	 *
	 * @var int
	 */
	private int $ack_request_document_id = 0;

	/**
	 * Get singleton instance
	 *
	 * @return Acknowledgements
	 */
	public static function instance(): Acknowledgements {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		global $wpdb;
		$this->table_name = $wpdb->prefix . 'dpma_acknowledgements';

		add_action( 'wp_ajax_dpma_acknowledge', array( $this, 'handle_acknowledgement' ) );
		// The same acknowledgement posted by the banner form without JavaScript.
		// Signed-in users only, like the AJAX action: the banner is never shown
		// to anyone else.
		add_action( 'admin_post_dpma_acknowledge', array( $this, 'handle_acknowledgement_post' ) );
		// F-S16-06: the same form posted from an expired session reaches the
		// nopriv action; without a listener core answered a blank 400.
		add_action( 'admin_post_nopriv_dpma_acknowledge', array( $this, 'redirect_logged_out_to_login' ) );
		add_action( 'dpma_major_version_change', array( $this, 'invalidate_acknowledgements' ), 10, 2 );
		add_filter( 'the_content', array( $this, 'maybe_show_ack_banner' ), 20 );

		// OOS-PERF-2: invalidate the cached ack-required document-ID universe
		// whenever a document is saved/trashed/deleted (covers the dpma_ack_required
		// meta toggle, which is written during save_post). PF-F21-6: the callback
		// ignores every other post type; save_post and deleted_post hand it the post
		// object (deleted_post fires after the row is gone), trashed_post and
		// untrashed_post carry the ID only.
		add_action( 'save_post', array( $this, 'flush_ack_required_ids_cache' ), 10, 2 );
		add_action( 'deleted_post', array( $this, 'flush_ack_required_ids_cache' ), 10, 2 );
		add_action( 'trashed_post', array( $this, 'flush_ack_required_ids_cache' ) );
		add_action( 'untrashed_post', array( $this, 'flush_ack_required_ids_cache' ) );
		// Catch the dpma_ack_required toggle via any path (e.g. CSV import that
		// writes the meta directly rather than through the edit-screen save_post).
		add_action( 'added_post_meta', array( $this, 'flush_ack_required_ids_cache_on_meta' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'flush_ack_required_ids_cache_on_meta' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'flush_ack_required_ids_cache_on_meta' ), 10, 3 );

		// F-S13-03 — the inputs of the paged reports' cached sets that move no KPI
		// generation. Each callback only marks the sets stale, so a request writes
		// the new token once, however many of these fire.
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'invalidate_report_sets_on_post_meta' ), 10, 3 );
		}
		foreach ( array( 'added_user_meta', 'updated_user_meta', 'deleted_user_meta' ) as $hook ) {
			add_action( $hook, array( $this, 'invalidate_report_sets_on_user_meta' ), 10, 3 );
		}
		foreach ( array( 'added_option', 'updated_option', 'deleted_option' ) as $hook ) {
			add_action( $hook, array( $this, 'invalidate_report_sets_on_option' ), 10, 1 );
		}
		add_action( 'set_object_terms', array( $this, 'invalidate_report_sets_on_post' ), 10, 1 );
		add_action( 'deleted_term_relationships', array( $this, 'invalidate_report_sets_on_post' ), 10, 1 );
		// After a REST or editor save has written the meta and terms that follow
		// save_post (WordPress 5.6+).
		add_action( 'wp_after_insert_post', array( $this, 'invalidate_report_sets_on_post' ), 10, 1 );
		foreach ( array( 'save_post', 'deleted_post', 'trashed_post', 'untrashed_post' ) as $hook ) {
			add_action( $hook, array( $this, 'invalidate_report_sets_on_user_list' ), 10, 2 );
		}
		add_action( 'profile_update', array( $this, 'invalidate_report_sets_on_profile_update' ), 10, 2 );
		// The sets hold user IDs: an erasure, or an account leaving the site,
		// deletes them outright, beside the KPI caches (drop_kpi_caches(), which
		// also moves the generation the sets are stamped with).
		foreach ( array( 'dpma_personal_data_erased', 'deleted_user', 'remove_user_from_blog' ) as $hook ) {
			add_action( $hook, array( self::class, 'drop_report_sets' ), 10, 0 );
		}

		// F-S12-02 — warn in the document editor when the acknowledgement
		// audience reaches people who cannot view the document: they are not
		// obligated (user_must_acknowledge()), so they are never asked. Since
		// FREE-H3 that includes everyone on a Restricted or Confidential
		// document with no Target Audience: the ack audience grants no
		// visibility (D-3), so the gap is flagged here, never filled silently.
		// admin_notices for the classic editor, a core/notices notice for the
		// block editor, which does not show admin_notices output.
		add_action( 'admin_notices', array( $this, 'maybe_show_unviewable_audience_notice' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'maybe_enqueue_unviewable_audience_notice' ) );

		// FREE-M7 — point a user who owes acknowledgements at My Acknowledgements:
		// a profile-screen notice, and an opt-in login redirect (off by default).
		Login_Routing::register();
	}

	/**
	 * F-S12-02 — classic editor: print the unviewable-audience warning.
	 *
	 * @return void
	 */
	public function maybe_show_unviewable_audience_notice(): void {
		$screen = get_current_screen();
		if ( $screen && method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			return; // The block editor gets it from maybe_enqueue_unviewable_audience_notice().
		}

		$message = $this->unviewable_audience_message();
		if ( '' === $message ) {
			return;
		}

		printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $message ) );
	}

	/**
	 * F-S12-02 — block editor: raise the unviewable-audience warning as an
	 * editor notice.
	 *
	 * @return void
	 */
	public function maybe_enqueue_unviewable_audience_notice(): void {
		$message = $this->unviewable_audience_message();
		if ( '' === $message ) {
			return;
		}

		// Inline JS with no $src (the meta-box save guard's pattern); only
		// `in_footer` is declared, as a loading strategy needs a src.
		wp_register_script( 'dpma-unviewable-audience-notice', '', array( 'wp-data', 'wp-notices' ), DPMA_VERSION, array( 'in_footer' => true ) );
		wp_enqueue_script( 'dpma-unviewable-audience-notice' );
		wp_add_inline_script(
			'dpma-unviewable-audience-notice',
			'window.wp && window.wp.data && window.wp.data.dispatch( \'core/notices\' ).createWarningNotice( '
				. wp_json_encode( $message )
				. ', { id: \'dpma-unviewable-ack-audience\', isDismissible: true } );'
		);
	}

	/**
	 * The unviewable-audience warning for the document being edited, or ''
	 * when there is nothing to warn about (another screen, a user who cannot
	 * edit the document, or an ack audience everyone in it may view).
	 *
	 * @return string
	 */
	private function unviewable_audience_message(): string {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || Content_Keys::document() !== $screen->post_type ) {
			return '';
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return '';
		}

		$count = $this->count_unviewable_audience( (int) $post->ID );
		if ( 0 === $count ) {
			return '';
		}

		return sprintf(
			/* translators: %s: number of people. */
			_n(
				'%s person in this document\'s acknowledgement audience cannot view the document, so they are not asked to acknowledge it. Add their role to the document\'s audience, or take them out of the acknowledgement audience.',
				'%s people in this document\'s acknowledgement audience cannot view the document, so they are not asked to acknowledge it. Add their roles to the document\'s audience, or take them out of the acknowledgement audience.',
				$count,
				'dantian-policy-management'
			),
			number_format_i18n( $count )
		);
	}

	/**
	 * How many people in a document's acknowledgement audience may not view it.
	 *
	 * Zero for a document that does not require acknowledgement, a public one
	 * (everyone signed in may view it) and one not yet in effect (nobody but
	 * its authors may view it until then, which is not an audience mismatch).
	 *
	 * @param int $document_id Document ID.
	 * @return int
	 */
	private function count_unviewable_audience( int $document_id ): int {
		if ( ! get_post_meta( $document_id, 'dpma_ack_required', true ) ) {
			return 0;
		}
		if ( 'public' === get_post_meta( $document_id, 'dpma_confidentiality', true ) ) {
			return 0;
		}
		if ( Visibility::is_future_effective_date( (string) get_post_meta( $document_id, 'dpma_effective_from', true ) ) ) {
			return 0;
		}

		$user_ids = Audience::get_target_user_ids( $document_id );
		if ( empty( $user_ids ) ) {
			return 0;
		}

		// The set form of the view rule that user_must_acknowledge() applies per
		// user (F-S15-06): it answers for everyone at once when every account may
		// view the document, and otherwise primes the users in one call. The same
		// call narrows the obligation lists (get_required_user_ids()), so this
		// notice and those lists agree.
		return count( $user_ids ) - count( Visibility::instance()->filter_viewers( $document_id, $user_ids ) );
	}

	/**
	 * Handle the acknowledgement form posted without JavaScript.
	 *
	 * The admin-post.php counterpart of the AJAX action: the banner form posts here
	 * when its script has not loaded. The request runs through exactly the same
	 * checks and write as handle_acknowledgement() — only the answer differs: a
	 * redirect back to the document, carrying a refusal as a read-once notice
	 * (see notice_screen()), instead of JSON. The notice is queued whenever the
	 * document it belongs to is known: the posted one, or for a stale nonce or a
	 * missing document ID the page the form was posted from. A system switched off
	 * prints no banner to show it, so queues none.
	 *
	 * @since 1.0.0
	 */
	public function handle_acknowledgement_post(): void {
		$this->ack_responder = 'post';
		$this->handle_acknowledgement();
	}

	/**
	 * Send a no-JS acknowledgement posted from an expired session to the login screen.
	 *
	 * For a visitor who is not signed in, admin-post.php fires the nopriv action:
	 * typically a reader whose session lapsed while the document was open. The
	 * login screen is the "please log in" notice, and `redirect_to` brings them
	 * back to the page they posted from. Nothing is written and no nonce is
	 * checked: the request acts on nothing. The target is the referrer (which
	 * wp_get_referer() keeps on this site), never a permalink built from the
	 * posted document ID, which could disclose the address of a document the
	 * visitor cannot see.
	 *
	 * @since 1.0.0
	 */
	public function redirect_logged_out_to_login(): void {
		$back = (string) wp_get_referer();
		if ( '' === $back ) {
			$back = home_url( '/' );
		}

		wp_safe_redirect( wp_login_url( $back ) );
		exit;
	}

	/**
	 * Handle an acknowledgement request.
	 *
	 * The AJAX action, and — through handle_acknowledgement_post() — the no-JS
	 * form post. Every refusal goes through refuse() and the success through
	 * respond_recorded(), which answer in the entry point's form.
	 */
	public function handle_acknowledgement(): void {
		// Both transports carry the same `dpma_acknowledge` nonce in a `nonce`
		// field. admin-ajax checks it the AJAX way (which also fires core's
		// `check_ajax_referer` action); the form post verifies it directly.
		// The call's result is assigned directly, so Plugin Check's VerifyNonce
		// sniff sees it checked; an absent field verifies '' (always false).
		if ( 'post' === $this->ack_responder ) {
			$nonce_ok = wp_verify_nonce( isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '', 'dpma_acknowledge' );
		} else {
			$nonce_ok = check_ajax_referer( 'dpma_acknowledge', 'nonce', false );
		}
		if ( ! $nonce_ok ) {
			// A page left open past the nonce lifetime: the reader is told on the
			// page they posted from, which is the only document known yet.
			$this->ack_request_document_id = $this->referring_document_id();
			$this->refuse( 'security' );
		}

		// Backstop: both registered entry points are signed-in only (the
		// logged-out form post goes to redirect_logged_out_to_login()), and the
		// write below must never run as user 0.
		if ( ! is_user_logged_in() ) {
			$this->refuse( 'logged_out' );
		}

		// F10-06 — the master switch gates the write, not only the banner. The
		// banner, the metabox and the cron sweeps already honour it; without this a
		// POST still wrote acknowledgement rows with the system switched off.
		if ( ! Feature_Flags::is_ack_system_enabled() ) {
			$this->refuse( 'switched_off' );
		}

		$document_id = isset( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;
		if ( ! $document_id ) {
			$this->ack_request_document_id = $this->referring_document_id();
			$this->refuse( 'invalid_document' );
		}
		$this->ack_request_document_id = $document_id;

		$user_id = get_current_user_id();

		// F10-01 / F9 — refuse to record an acknowledgement for a document the
		// requester could not have been asked to acknowledge: wrong post type, not
		// published (draft, pending, private, scheduled, trashed), retired, not
		// ack-required, outside their view, or not required of them. The banner is
		// gated the same way, but the handler must not trust the client, and the
		// evidence trail must stay limited to documents the user could read.
		// One generic refusal for every case, so this endpoint cannot be used to
		// learn whether an unpublished ID exists or is ack-required.
		if ( ! $this->document_accepts_acknowledgement( $document_id, $user_id ) ) {
			$this->refuse( 'not_acknowledgeable' );
		}

		// F-S15-08 — the "I have read and understood" declaration is verified here,
		// for both transports, not left to the form's `required` attribute: the
		// evidence row asserts it. Asked after the gate above, so a caller learns
		// nothing about a document it may not acknowledge.
		$this->refuse_unless_confirmed( isset( $_POST['dpma_confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['dpma_confirm'] ) ) : '' );

		// G7 — read-time capture. When the site has enabled read-time capture,
		// read the dwell/reach values the capture module attached to the ack
		// payload. Null when capture is off, and each key is only present when
		// the client could actually measure it (an unmeasurable page must not
		// be recorded as 0).
		$telemetry = null;
		if ( (bool) get_option( 'dpma_readtime_telemetry_enabled', false ) ) {
			$posted = array();
			if ( isset( $_POST['dwell_seconds'] ) ) {
				$posted['dwell_seconds'] = absint( wp_unslash( $_POST['dwell_seconds'] ) );
			}
			if ( isset( $_POST['scroll_pct'] ) ) {
				$posted['scroll_pct'] = absint( wp_unslash( $_POST['scroll_pct'] ) );
			}
			$readtime_token = isset( $_POST[ Readtime_Token::FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ Readtime_Token::FIELD ] ) ) : '';

			$telemetry = $this->bounded_telemetry( $posted, $readtime_token, $document_id, $user_id );
		}

		/**
		 * Validate the read-time telemetry before the acknowledgement is stored.
		 *
		 * Only `dwell_seconds` and `scroll_pct` are stored on the acknowledgement;
		 * anything an extension keeps about the acknowledgement is its own data,
		 * which it can store once the row exists (`dpma_acknowledgement_recorded`
		 * passes the row ID).
		 *
		 * `dwell_seconds` is server-bounded: it is present only when the form's
		 * render-time token verified, and is then no more than the seconds
		 * since the form was rendered. A callback may replace it with another
		 * server-bounded value, never more than the reader reported.
		 * `scroll_pct` is client-reported.
		 *
		 * @since 1.0.0
		 * @since 1.0.0 `dwell_seconds` is absent when the render-time token did
		 *              not verify.
		 *
		 * @param array|null $telemetry   Captured telemetry (dwell_seconds,
		 *                                scroll_pct), or null when capture is off.
		 * @param int        $document_id Document being acknowledged.
		 * @param int        $user_id     Acknowledging user.
		 * @return array|null The telemetry to store (possibly adjusted). Any other
		 *                    return is treated as no telemetry.
		 */
		$telemetry = apply_filters( 'dpma_validate_ack_telemetry', $telemetry, $document_id, $user_id );
		// Any return other than array|null is treated as no telemetry.
		$telemetry = self::telemetry_to_store( $telemetry );

		// G8 — comprehension gate. When enabled for the document, refuse to
		// record the ack until a passing score is verified server-side. The
		// quiz token binds the questions issued by /comprehension-quiz to
		// this user/doc/version so a tampered payload (e.g. answers for an
		// easier subset) is rejected.
		$comprehension_record = null;
		if ( Comprehension::is_enabled_for_document( $document_id ) ) {
			if ( Comprehension::is_in_cooldown( $user_id, $document_id ) ) {
				$this->refuse( 'comprehension_cooldown', array( 'code' => 'comprehension_cooldown' ) );
			}

			$token        = isset( $_POST['comprehension_token'] ) ? sanitize_text_field( wp_unslash( $_POST['comprehension_token'] ) ) : '';
			// Sanitise AT the read rather than on the following line. The suppression
			// this replaces was accurate — sanitize_key() really was applied one line
			// later — but a suppression that depends on the next line staying put is
			// a promise, not a guarantee. Sanitising in the same expression makes the
			// sniff pass on the merits and removes the promise.
			$qids_raw     = isset( $_POST['comprehension_question_ids'] )
				? (array) map_deep( wp_unslash( $_POST['comprehension_question_ids'] ), 'sanitize_key' )
				: array();
			$question_ids = array_values( array_filter( array_map( 'strval', $qids_raw ) ) );

			// map_deep(), NOT array_map(): a multi_choice answer is an ARRAY of
			// selected option indices (see the is_array() branch below), and a
			// flat array_map( 'strval', … ) would collapse it to the string
			// "Array" — silently destroying every multi-select answer while
			// looking like a tidy-up. map_deep() recurses, and WPCS recognises it
			// as sanitising, so the suppression goes with no promise attached.
			$answers_raw = isset( $_POST['comprehension_answers'] )
				? (array) map_deep( wp_unslash( $_POST['comprehension_answers'] ), 'sanitize_text_field' )
				: array();
			$answers     = array();
			foreach ( $answers_raw as $qid => $picked ) {
				$qid_clean = sanitize_key( (string) $qid );
				if ( '' === $qid_clean ) {
					continue;
				}
				// F-S19-07 — validated, not coerced: a blank or junk answer is -1 (no
				// pick), and a malformed multi_choice index is dropped, so neither
				// is taken as option 0 or turned into another index.
				if ( is_array( $picked ) ) {
					// multi_choice — array of selected option indices.
					$answers[ $qid_clean ] = Comprehension::answer_indices( $picked );
				} else {
					$answers[ $qid_clean ] = Comprehension::answer_index( $picked );
				}
			}

			$version_for_token = (string) ( get_post_meta( $document_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION );

			if ( '' === $token || empty( $question_ids ) ) {
				$this->refuse( 'comprehension_required', array( 'code' => 'comprehension_required' ) );
			}

			if ( ! Comprehension::verify_token( $token, $user_id, $document_id, $version_for_token, $question_ids ) ) {
				$this->refuse( 'comprehension_token_invalid', array( 'code' => 'comprehension_token_invalid' ) );
			}

			// Cooldown check, grading and the attempt counter run as ONE step under a
			// per-user, per-document lock (F12-02). Reading the counter here and
			// writing it later let parallel submissions all pass the cooldown check
			// before any had recorded a failure.
			$attempt = Comprehension::submit_attempt( $user_id, $document_id, $question_ids, $answers );

			if ( 'busy' === $attempt['status'] ) {
				$this->refuse( 'comprehension_busy', array( 'code' => 'comprehension_busy' ) );
			}

			if ( 'cooldown' === $attempt['status'] ) {
				$this->refuse( 'comprehension_cooldown', array( 'code' => 'comprehension_cooldown' ) );
			}

			$grade = $attempt['grade'];

			if ( 'failed' === $attempt['status'] ) {
				$attempts = (int) $attempt['attempts'];
				$limit    = Comprehension::get_retry_limit();
				$this->refuse(
					$attempts >= $limit ? 'comprehension_cooldown' : 'comprehension_failed',
					array(
						'message'       => sprintf(
							/* translators: 1: score percent, 2: passing percent */
							__( 'You scored %1$d%%. The passing mark is %2$d%%. Please review the document and try again.', 'dantian-policy-management' ),
							(int) $grade['score_pct'],
							Comprehension::get_passing_pct( $document_id )
						),
						'code'          => $attempts >= $limit ? 'comprehension_cooldown' : 'comprehension_failed',
						'score_pct'     => (int) $grade['score_pct'],
						'attempts_used' => $attempts,
						'retry_limit'   => (int) $limit,
					)
				);
			}

			$comprehension_record = array(
				'question_ids' => $question_ids,
				'answers'      => $answers,
				'score_pct'    => (int) $grade['score_pct'],
				'details'      => $grade['details'],
			);
		}

		$result = $this->record_acknowledgement( $document_id, $user_id, 'ui', $telemetry, $comprehension_record );

		if ( $result ) {
			$this->respond_recorded( $this->recorded_payload( $document_id, $user_id ) );
		} else {
			$this->refuse( 'record_failed' );
		}
	}

	/**
	 * The success response for an acknowledgement that record_acknowledgement()
	 * accepted: the message, and the time and expiry the stored row holds.
	 *
	 * The response describes the evidence row, not the request. record_acknowledgement()
	 * also returns true when it skipped the write because the user is already
	 * acknowledged (a double submit, or the mutex re-read finding the winner's
	 * row), and then "now" is not when the acknowledgement happened. The row is
	 * read back and formatted by the one formatter the banner and the evidence
	 * views use ({@see format_acknowledged_at()}), which localises month and
	 * meridiem names and honours the site's date and time formats.
	 *
	 * F5-15: no fabricated values. If the row cannot be read back, say nothing:
	 * the client already renders the time and expiry lines conditionally.
	 *
	 * @param int $document_id Document acknowledged.
	 * @param int $user_id     Acknowledging user.
	 * @return array{message:string,acknowledged_at:string,expires:string}
	 */
	private function recorded_payload( int $document_id, int $user_id ): array {
		$ack = $this->get_user_acknowledgement( $document_id, $user_id );

		return array(
			'message'         => __( 'Thank you for acknowledging this document.', 'dantian-policy-management' ),
			'acknowledged_at' => $ack ? self::format_acknowledged_at( $ack, true ) : '',
			// The old fallback rendered gmdate( '+365 days' ), which ignored
			// `dpma_ack_default_period` — the very option calculate_expiry_date()
			// honours — so the banner could state an expiry the row does not have.
			'expires'         => $ack && $ack->expires_at ? self::format_expires_at( $ack ) : '',
		);
	}

	/**
	 * The reader-facing message for each refusal of an acknowledgement request.
	 *
	 * One table for both transports: the AJAX answer carries the message, and
	 * the no-JS redirect carries only the key, which the banner looks up here
	 * (render_ack_banner()). A key outside this table is never printed.
	 *
	 * @return array<string,string> Refusal key => translated message.
	 */
	private static function refusal_messages(): array {
		return array(
			'security'                    => __( 'Security check failed.', 'dantian-policy-management' ),
			'logged_out'                  => __( 'You must be logged in to acknowledge this document.', 'dantian-policy-management' ),
			'switched_off'                => __( 'Acknowledgements are switched off.', 'dantian-policy-management' ),
			'invalid_document'            => __( 'Invalid document.', 'dantian-policy-management' ),
			'not_acknowledgeable'         => __( 'This document cannot be acknowledged.', 'dantian-policy-management' ),
			'confirm_missing'             => __( 'Please tick the confirmation box to acknowledge this document.', 'dantian-policy-management' ),
			'comprehension_cooldown'      => __( 'You have reached the maximum number of attempts. Please try again later.', 'dantian-policy-management' ),
			'comprehension_required'      => __( 'Please complete the comprehension quiz before acknowledging.', 'dantian-policy-management' ),
			'comprehension_token_invalid' => __( 'Your comprehension quiz session has expired. Please reload and try again.', 'dantian-policy-management' ),
			'comprehension_busy'          => __( 'Your previous answers are still being checked. Please wait a moment and try again.', 'dantian-policy-management' ),
			'comprehension_failed'        => __( 'Your answers did not reach the passing mark. Please review the document and try again.', 'dantian-policy-management' ),
			'record_failed'               => __( 'Failed to record acknowledgement.', 'dantian-policy-management' ),
		);
	}

	/**
	 * Refuse the acknowledgement request and stop.
	 *
	 * AJAX: a JSON error whose message is the refusal's, followed by $extra
	 * (which may carry a `code`). Form post: a redirect back to the page, the
	 * refusal queued as a read-once notice when a document is known to show it on
	 * (see redirect_to_document()). Nothing is queued for `logged_out`
	 * (Redirect_Notice is per user, so there is nobody to queue for) or for
	 * `switched_off` (no banner is printed to take it).
	 *
	 * @param string              $reason Key of refusal_messages().
	 * @param array<string,mixed> $extra  Further fields for the JSON error.
	 */
	private function refuse( string $reason, array $extra = array() ): void {
		if ( 'post' === $this->ack_responder ) {
			$this->redirect_to_document( $reason );
		}

		$messages = self::refusal_messages();
		// Obs C-O1 (2026-11-09 advanced-smoke) — a refused nonce, a signed-out
		// caller and the switched-off system answer 403. The other reasons are
		// outcomes the banner explains (an unticked box, a quiz to take, a
		// document that cannot be acknowledged) and keep the default status.
		$forbidden = array( 'security', 'logged_out', 'switched_off' );
		wp_send_json_error(
			array_merge( array( 'message' => $messages[ $reason ] ?? '' ), $extra ),
			in_array( $reason, $forbidden, true ) ? 403 : null
		);
	}

	/**
	 * Refuse the request unless the confirmation checkbox was ticked (F-S15-08).
	 *
	 * The banner's "I have read and understood" box posts `dpma_confirm` (the
	 * native `on` without JavaScript, `1` from the script, which appends it only
	 * when the box is checked). The server asks for it so a crafted request
	 * cannot record a declaration the reader never made. The proxy, attestation
	 * and admin paths call record_acknowledgement() directly and have no such box.
	 *
	 * @param string $confirmed The sanitised `dpma_confirm` value the request posted ('' when absent).
	 */
	private function refuse_unless_confirmed( string $confirmed ): void {
		if ( '' === $confirmed || '0' === $confirmed ) {
			$this->refuse( 'confirm_missing' );
		}
	}

	/**
	 * The telemetry to store, from what `dpma_validate_ack_telemetry` returned.
	 *
	 * The filter's contract is array|null. Any other return (a bool or a
	 * string from a careless callback) is treated as no telemetry rather than
	 * handed to record_acknowledgement()'s `?array` parameter, where it would be
	 * an uncaught TypeError and a 500 on a person's acknowledgement. The
	 * extension author is told which filter misbehaved.
	 *
	 * @param mixed $telemetry What the filter returned.
	 * @return array<string,mixed>|null
	 */
	private static function telemetry_to_store( $telemetry ): ?array {
		if ( is_array( $telemetry ) ) {
			return $telemetry;
		}

		if ( null !== $telemetry ) {
			_doing_it_wrong(
				'dpma_validate_ack_telemetry',
				esc_html__( 'The filter must return an array or null. Any other value is treated as no telemetry.', 'dantian-policy-management' ),
				'1.0.0'
			);
		}

		return null;
	}

	/**
	 * Answer a recorded acknowledgement and stop.
	 *
	 * AJAX: the JSON success the script renders its confirmation from. Form
	 * post: a redirect back to the document, which now renders the
	 * "Acknowledged" banner.
	 *
	 * @param array<string,string> $payload Success payload for the script.
	 */
	private function respond_recorded( array $payload ): void {
		if ( 'post' === $this->ack_responder ) {
			$this->redirect_to_document();
		}

		wp_send_json_success( $payload );
	}

	/**
	 * Redirect_Notice screen identifier for a document's acknowledgement banner.
	 *
	 * @param int $document_id Document the banner is rendered for.
	 */
	private static function notice_screen( int $document_id ): string {
		return 'ack_' . $document_id;
	}

	/**
	 * The document the no-JS form was posted from, for a refusal that comes
	 * before the posted document ID is read.
	 *
	 * The referrer (kept on this site by wp_get_referer()) resolved to a post, and
	 * only a document: any other post type is not a page that prints the banner.
	 * It is used only to key the reader's own read-once notice; the redirect target
	 * is still the referrer itself.
	 *
	 * @return int Document ID, or 0 when there is no referrer or it is not a document.
	 */
	private function referring_document_id(): int {
		$referer = wp_get_referer();
		if ( ! is_string( $referer ) || '' === $referer ) {
			return 0;
		}

		$post_id = (int) url_to_postid( $referer );

		return ( $post_id > 0 && Content_Keys::document() === get_post_type( $post_id ) ) ? $post_id : 0;
	}

	/**
	 * Send the no-JS form post back to the page it came from, and exit.
	 *
	 * The referrer is the document page (with any page-gate hand-off still on
	 * it); without one, the document's permalink; without that, the home page.
	 * wp_get_referer() and wp_safe_redirect() both keep the target on this site.
	 *
	 * The document ID is whatever was posted, and a refusal can be the gate
	 * rejecting it. A permalink carries the document's slug, so it is used only
	 * for a document in force that this user may view: every other ID, real or
	 * missing, goes to the home page, and the redirect cannot tell them apart.
	 * is_actionable() takes the post type and status, which user_can_view() does
	 * not read.
	 *
	 * @param string $reason Refusal key to report, or '' when recorded.
	 */
	private function redirect_to_document( string $reason = '' ): void {
		$target = (string) wp_get_referer();
		if (
			'' === $target
			&& $this->ack_request_document_id > 0
			&& Document_Status::is_actionable( $this->ack_request_document_id )
			&& Visibility::instance()->user_can_view( $this->ack_request_document_id )
		) {
			$target = (string) get_permalink( $this->ack_request_document_id );
		}
		if ( '' === $target ) {
			$target = home_url( '/' );
		}

		// The refusal rides in the user's read-once notice, not in the URL: a link
		// copied from the address bar cannot replay it, and a crawled or cached
		// document URL never carries it. The banner takes it once it renders.
		if ( '' !== $reason && $this->ack_request_document_id > 0 ) {
			Redirect_Notice::queue( self::notice_screen( $this->ack_request_document_id ), $reason );
		}

		wp_safe_redirect( $target . '#dpma-acknowledgement-section' );
		exit;
	}

	/**
	 * Bound the posted read-time values by the form's render-time token.
	 *
	 * The dwell the browser reports is clamped to the time since the form was
	 * rendered (Readtime_Token). Without a valid token the dwell is unverified
	 * and is not recorded; the acknowledgement proceeds without a dwell.
	 *
	 * @param array<string,int> $posted      Sanitised posted values: optional
	 *                                       `dwell_seconds`, `scroll_pct`.
	 * @param string            $token       Sanitised render-time token ('' when none).
	 * @param int               $document_id Document being acknowledged.
	 * @param int               $user_id     Acknowledging user.
	 * @return array<string,int> Telemetry, see Readtime_Token::bound_telemetry().
	 */
	private function bounded_telemetry( array $posted, string $token, int $document_id, int $user_id ): array {
		$version = (string) ( get_post_meta( $document_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION );

		return Readtime_Token::bound_telemetry( $posted, $token, $user_id, $document_id, $version );
	}

	/**
	 * Whether an acknowledgement may be recorded for this document by this user.
	 *
	 * The one gate in front of the AJAX write: the document must be a published,
	 * in-force document of the configured type that requires acknowledgement, the
	 * user must be able to read its body (audience and password), and the user
	 * must be required to acknowledge it (audience and the
	 * `dpma_user_must_acknowledge` filter). Cheapest checks first; the caller
	 * turns every failure into the same generic refusal.
	 *
	 * @param int $document_id Document ID.
	 * @param int $user_id     User ID.
	 * @return bool
	 */
	private function document_accepts_acknowledgement( int $document_id, int $user_id ): bool {
		// Wrong post type, not published (draft, pending, private, scheduled,
		// trashed), retired (archived or superseded) or not yet in effect: the
		// one document-level rule, shared with the obligation predicate and so
		// with every reminder and outstanding list (F-S16-01).
		if ( ! Document_Status::is_actionable( $document_id ) ) {
			return false;
		}

		if ( ! get_post_meta( $document_id, 'dpma_ack_required', true ) ) {
			return false;
		}

		// F-S12-01 — the body predicate, not the listing one: a password-protected
		// document the user has not unlocked withholds its body, so it cannot be
		// acknowledged as read.
		if ( ! Content_Gate::may_render_body( $document_id ) ) {
			return false;
		}

		return $this->user_must_acknowledge( $document_id, $user_id );
	}

	/**
	 * Record an acknowledgement
	 *
	 * Captures provenance fields at write time:
	 *  - role_at_ack:         primary role of $user_id at the moment of ack.
	 *  - ack_source:          'ui' (user clicked the button), 'proxy' (admin
	 *                         delegated on behalf), 'attestation' (owner
	 *                         sign-off), or 'legacy' (back-fill marker — never
	 *                         written here).
	 *  - content_hash_at_ack: SHA-256 of the acknowledged (current) version's
	 *                         live content, via
	 *                         Versioning::get_snapshot_hash_for_version(). Null
	 *                         only when the document cannot be read.
	 *  - dwell_seconds, scroll_pct:
	 *                         Read-time attestation telemetry (G7). Captured only
	 *                         when telemetry is enabled and the user came through
	 *                         the UI path. NULL on proxy / attestation / telemetry-off.
	 *  - delegated_by, delegation_reason: Proxy provenance (§4.1). Populated only
	 *                         when source = 'proxy'. Stored directly on the row for
	 *                         tamper-evident attribution.
	 *  - record_integrity_hash: the `v4:` seal over every column above and the
	 *                         title, as inserted (seal_row()).
	 *
	 * F-S12-06 — the table has no unique key on (document, user, version), so the
	 * "already acknowledged?" check and the insert run under a per-(document, user)
	 * Dpma\Atomic mutex, with the latest row re-read inside it (past the request's
	 * ack cache). Two concurrent requests (a double click, a retry, a proxy and the
	 * user together) therefore write one row and fire one
	 * `dpma_acknowledgement_recorded`. If the mutex stays held past
	 * WRITE_LOCK_WAIT_MS the write proceeds without it: a crashed holder must not
	 * stop a person acknowledging a policy, and the worst case is the duplicate row
	 * this method wrote before the mutex existed.
	 *
	 * @param int        $document_id   Document ID.
	 * @param int        $user_id       User ID.
	 * @param string     $source        Acknowledgement source: 'ui' (default),
	 *                                  'proxy', or 'attestation'. Other values
	 *                                  are coerced to 'ui'.
	 * @param array|null $telemetry     Optional read-time telemetry from the UI:
	 *                                  ['dwell_seconds' => int, 'scroll_pct' => int].
	 *                                  Null on non-UI paths or when telemetry is off.
	 * @param array|null $comprehension Optional G8 comprehension trail recorded
	 *                                  by handle_acknowledgement() after a passing
	 *                                  grade. Shape: ['question_ids'=>string[],
	 *                                  'answers'=>array<string,int|int[]> (an int
	 *                                  option index, or the list of indices a
	 *                                  multi_choice question was answered with),
	 *                                  'score_pct'=>int].
	 * @param array|null $delegation    Optional proxy provenance. Shape:
	 *                                  ['delegated_by' => int, 'delegation_reason' => string].
	 *                                  Only meaningful when source = 'proxy'.
	 * @return bool
	 */
	public function record_acknowledgement( int $document_id, int $user_id, string $source = 'ui', ?array $telemetry = null, ?array $comprehension = null, ?array $delegation = null ): bool {
		$version     = get_post_meta( $document_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION;
		$expires_at  = $this->calculate_expiry_date( $document_id );
		$custom_text = get_post_meta( $document_id, 'dpma_ack_custom_text', true );

		$existing = $this->get_user_acknowledgement( $document_id, $user_id );
		if ( $this->reacknowledgement_can_be_skipped( $existing, $document_id, $user_id, $version ) ) {
			return true;
		}

		$role_at_ack         = $this->resolve_user_primary_role( $user_id );
		$ack_source          = in_array( $source, array( 'ui', 'proxy', 'attestation' ), true ) ? $source : 'ui';
		// $version is the CURRENT version: its hash is computed from the live
		// content — the text this user is acknowledging (F12, SF-4).
		$content_hash_at_ack = Versioning::instance()->get_snapshot_hash_for_version( $document_id, $version );
		// acknowledged_at is stored on the UTC clock (A-M2) — the sibling column
		// expires_at on this same row is always UTC (calculate_expiry_date() uses
		// gmdate()), so the writer here must match. `current_time( 'mysql', true )`
		// requests the GMT form via the `$gmt` argument.
		// Source: https://developer.wordpress.org/reference/functions/current_time/
		$acknowledged_at = current_time( 'mysql', true );

		// Proxy provenance (§4.1) — stored on the row for tamper-evident attribution.
		$delegated_by      = ( 'proxy' === $ack_source && is_array( $delegation ) ) ? (int) ( $delegation['delegated_by'] ?? 0 ) : null;
		$delegation_reason = ( 'proxy' === $ack_source && is_array( $delegation ) ) ? sanitize_textarea_field( (string) ( $delegation['delegation_reason'] ?? '' ) ) : null;

		// Read-time capture columns, from Free's capture module. Null on
		// non-UI paths and when capture is off.
		$dwell_seconds = null;
		$scroll_pct    = null;
		if ( 'ui' === $ack_source && is_array( $telemetry ) ) {
			if ( isset( $telemetry['dwell_seconds'] ) ) {
				$dwell_seconds = max( 0, min( (int) $telemetry['dwell_seconds'], 4 * HOUR_IN_SECONDS ) );
			}
			if ( isset( $telemetry['scroll_pct'] ) ) {
				$scroll_pct = max( 0, min( (int) $telemetry['scroll_pct'], 100 ) );
			}
		}

		// G8 — comprehension trail. Stored as JSON for forensic readability;
		// score is stored as an integer for queryability + KPI joins.
		$comprehension_questions_json = null;
		$comprehension_answers_json   = null;
		$comprehension_score          = null;
		if ( is_array( $comprehension ) && ! empty( $comprehension['question_ids'] ) ) {
			$comprehension_questions_json = wp_json_encode( array_values( array_map( 'strval', $comprehension['question_ids'] ) ) );

			$ans = array();
			if ( isset( $comprehension['answers'] ) && is_array( $comprehension['answers'] ) ) {
				$ans = self::comprehension_answers_for_storage( $comprehension['answers'] );
			}
			$comprehension_answers_json = wp_json_encode( $ans );
			if ( isset( $comprehension['score_pct'] ) ) {
				$comprehension_score = max( 0, min( 100, (int) $comprehension['score_pct'] ) );
			}
		}

		// Privacy F-H2 — whether the IP is captured is decided in one place,
		// records_ack_ip() (option + `dpma_record_ack_ip` filter), shared with the
		// point-of-collection privacy notice. NULL is stored when disabled, or when
		// no address could be resolved: the column is `ip_address VARCHAR(45)
		// DEFAULT NULL`, and NULL is the one "no address" encoding the eraser and
		// the seal (`ip_address:-`) already use. Older rows hold '' for the same
		// thing; they are not rewritten.
		//
		// PRIV-07 — only an in-person ('ui') acknowledgement records an IP. A
		// proxy or owner sign-off is someone else's request: the person was not
		// at that address, and the address is the requester's personal data
		// stored on another person's record.
		$record_ip = 'ui' === $ack_source && $this->records_ack_ip( $document_id, $user_id );
		$ip_value  = $record_ip ? $this->get_client_ip() : null;

		$row = array(
			'user_id'                 => $user_id,
			'document_id'             => $document_id,
			'version'                 => $version,
			'acknowledged_at'         => $acknowledged_at,
			'expires_at'              => $expires_at,
			'ip_address'              => $ip_value,
			'custom_text'             => $custom_text ?: null,
			'role_at_ack'             => $role_at_ack,
			'ack_source'              => $ack_source,
			'content_hash_at_ack'     => $content_hash_at_ack,
			'dwell_seconds'           => $dwell_seconds,
			'scroll_pct'              => $scroll_pct,
			'comprehension_questions' => $comprehension_questions_json,
			'comprehension_answers'   => $comprehension_answers_json,
			'comprehension_score'     => $comprehension_score,
			'delegated_by'            => $delegated_by,
			'delegation_reason'       => $delegation_reason,
		);

		// D0093 — the title as acknowledged, sealed with the row (`v4:`).
		$row['document_title'] = self::storable_document_title( (string) get_post_field( 'post_title', $document_id, 'raw' ) );

		// Sealed over exactly the values inserted, so the seal describes the
		// row as stored (wpdb refuses an insert it would have to alter).
		$row['record_integrity_hash'] = self::seal_row( $row );

		$result = false;
		$stored = false;
		$ack_id = 0;
		$write  = function () use ( $document_id, $user_id, $version, $row, &$result, &$stored, &$ack_id ): void {
			global $wpdb;

			// Re-read the latest row inside the mutex, past the request's cache: the
			// copy read before it may predate a writer that has just finished.
			$cache_key = $document_id . ':' . $user_id;
			unset( $this->ack_cache[ $cache_key ] );
			if ( $this->reacknowledgement_can_be_skipped( $this->get_user_acknowledgement( $document_id, $user_id ), $document_id, $user_id, $version ) ) {
				$result = true; // Acknowledged while this request waited: nothing to add.
				return;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert into the plugin-owned dpma_acknowledgements table, inside the per-user mutex; no core API writes a custom table.
			$inserted = $wpdb->insert(
				$this->table_name,
				$row,
				array_map( static fn( string $column ): string => self::ROW_FORMATS[ $column ], array_keys( $row ) )
			);
			if ( $inserted ) {
				// Invalidate the memoized lookup so subsequent calls see the new record.
				unset( $this->ack_cache[ $cache_key ] );
				$stored = true;
				$ack_id = (int) $wpdb->insert_id;
			}
			$result = (bool) $inserted;
		};

		if ( ! Atomic::locked( 'ack|' . $document_id . '|' . $user_id, $write, self::WRITE_LOCK_WAIT_MS ) ) {
			$write();
		}

		// Outside the mutex: listeners are arbitrary code, and one that records
		// another acknowledgement for this pair would otherwise wait on its own lock.
		if ( $stored ) {
			/**
			 * Fires after an acknowledgement row is stored.
			 *
			 * @since 1.0.0 The fourth argument, the new row's ID, is additive:
			 *              listeners registered with fewer accepted arguments
			 *              are unaffected.
			 *
			 * @param int    $document_id Document ID.
			 * @param int    $user_id     User ID.
			 * @param string $version     Acknowledged version.
			 * @param int    $ack_id      ID of the new dpma_acknowledgements row.
			 */
			do_action( 'dpma_acknowledgement_recorded', $document_id, $user_id, $version, $ack_id );
		}

		return $result;
	}

	/**
	 * A title as the column can hold it, or null for "not known".
	 *
	 * An emoji into an old utf8mb3 table would otherwise make wpdb refuse the whole
	 * insert, so an acknowledgement would be lost over its title. The seal is taken
	 * after this, so it covers what is stored. The charset read is the one insert()
	 * makes anyway.
	 *
	 * @since 1.0.0
	 *
	 * @param string $title Raw title.
	 * @return string|null Null for an empty title or one the charset check refused.
	 */
	public static function storable_document_title( string $title ): ?string {
		global $wpdb;

		$storable = $wpdb->strip_invalid_text_for_column( $wpdb->prefix . 'dpma_acknowledgements', 'document_title', $title );
		if ( ! is_string( $storable ) || '' === $storable ) {
			return null;
		}

		return $storable;
	}

	/**
	 * The title stored on each of the given acknowledgement rows, raw.
	 *
	 * The reader seam: reader SQL does not name the column. A stored title is a document's name, so it reaches a viewer only
	 * through {@see Visibility::record_titles()}. A seal check reads it as stored.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $ack_ids Acknowledgement row IDs.
	 * @return array<int,?string> Row ID => title, null when none is stored.
	 */
	public static function stored_titles_by_ack( array $ack_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ack_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}

		global $wpdb;

		$titles = array();
		foreach ( array_chunk( $ids, self::STORED_TITLE_CHUNK ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads one column of a plugin-owned custom table by primary key; the callers read it once per page of rows.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, document_title FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
					array_merge( array( $wpdb->prefix . 'dpma_acknowledgements' ), $chunk )
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$titles[ (int) $row['id'] ] = null === $row['document_title'] ? null : (string) $row['document_title'];
			}
		}

		return $titles;
	}

	/**
	 * The answers as they are stored on the evidence row.
	 *
	 * A single-choice or true/false answer is one option index. A multi_choice
	 * answer is the LIST of option indices the user selected, and is stored as
	 * that list: casting it with (int) turned every non-empty selection into 1, so
	 * the forensic trail recorded "1" for every multi-select question however the
	 * user answered. Mirrors how handle_acknowledgement() reads the answers in.
	 *
	 * @param array<int|string,mixed> $answers Answers keyed by question ID.
	 * @return array<string,int|int[]>
	 */
	private static function comprehension_answers_for_storage( array $answers ): array {
		$stored = array();
		foreach ( $answers as $qid => $picked ) {
			$stored[ (string) $qid ] = is_array( $picked )
				? array_values( array_map( 'absint', $picked ) )
				: (int) $picked;
		}

		return $stored;
	}

	/**
	 * The integrity seal of a row about to be stored: `v4:`, then 61 hex digits
	 * of HMAC-SHA256 (64 characters, the CHAR(64) column).
	 *
	 * F10-05 — a keyed MAC, not a bare digest. A SHA-256 stored beside the data
	 * it covers can be recomputed by anyone who can edit the row (database
	 * access, another plugin, WP-CLI), which is exactly the threat the column
	 * exists for. An HMAC-SHA256 under the site's `auth` salt cannot: the salt
	 * lives in wp-config.php, not in the database. Changing the site's secret
	 * keys changes the salt, after which every seal reads as modified.
	 *
	 * It covers every column in SEALED_COLUMNS_V4, as stored: who, what, which
	 * version, when, how, the proxy provenance, the expiry, the IP, the role at
	 * the time, the read-time evidence and the title (D0093 — once a document is
	 * deleted the title is the only readable statement of what was acknowledged).
	 * Truncating the MAC to 61 hex digits (244 bits) is standard and safe at this
	 * length (RFC 2104 §5).
	 *
	 * @since 1.0.0
	 *
	 * @param object|array<string,mixed> $row The row's column values.
	 * @return string
	 */
	public static function seal_row( $row ): string {
		$prefix = self::INTEGRITY_SEAL_V4_PREFIX;
		$mac    = hash_hmac( 'sha256', 'dpma-ack-integrity-v4|' . self::row_canonical( (array) $row, self::SEALED_COLUMNS_V4 ), wp_salt( 'auth' ) );

		return $prefix . substr( $mac, 0, 64 - strlen( $prefix ) );
	}

	/**
	 * Whether a stored seal is in the `v4:` format.
	 *
	 * @since 1.0.0
	 *
	 * @param string $stored Stored record_integrity_hash ('' when NULL).
	 * @return bool
	 */
	public static function is_row_seal( string $stored ): bool {
		return 0 === strpos( $stored, self::INTEGRITY_SEAL_V4_PREFIX );
	}

	/**
	 * The new seal for a rewritten row.
	 *
	 * For the caller that changes a sealed row on purpose (the personal-data
	 * eraser, {@see Privacy}) and has already checked, with verify_integrity()
	 * and integrity_holds(), that the old seal matched the row before the
	 * change. Recomputing a seal that did not match would launder an
	 * out-of-band change.
	 *
	 * @since 1.0.0
	 *
	 * @param object|array<string,mixed> $row The row's values after the change.
	 * @return string
	 */
	public static function reseal( $row ): string {
		return self::seal_row( $row );
	}

	/**
	 * Verify a row's stored integrity seal against its current values.
	 *
	 * - 'verified' — a `v4:` seal that matches the row.
	 * - 'modified' — anything else stored: a `v4:` seal that does not match (a
	 *               sealed field was changed after the row was sealed, or the
	 *               site's secret keys changed), or a value in no format 1.0.0
	 *               writes, which only someone able to edit the row could have
	 *               put there.
	 * - 'none'     — no seal is stored.
	 *
	 * @since 1.0.0
	 *
	 * @param object|array<string,mixed> $row Row with record_integrity_hash and
	 *                                        every column in SEALED_COLUMNS_V4,
	 *                                        as stored (reader SQL does not name
	 *                                        `document_title`:
	 *                                        {@see stored_titles_by_ack()}). A
	 *                                        seal read without one of its columns
	 *                                        reads as modified.
	 * @return string 'verified' | 'modified' | 'none'
	 */
	public static function verify_integrity( $row ): string {
		$row    = (array) $row;
		$stored = (string) ( $row['record_integrity_hash'] ?? '' );
		if ( '' === $stored ) {
			return 'none';
		}

		return self::is_row_seal( $stored ) && hash_equals( self::seal_row( $row ), $stored ) ? 'verified' : 'modified';
	}

	/**
	 * Whether a verdict means the keyed seal still matches its row.
	 *
	 * The rule every rewrite of a sealed row follows: only a seal that still
	 * matches is recomputed. Recomputing one that does not would launder an
	 * out-of-band change.
	 *
	 * @since 1.0.0
	 *
	 * @param string $status A verdict from verify_integrity().
	 * @return bool
	 */
	public static function integrity_holds( string $status ): bool {
		return 'verified' === $status;
	}

	/**
	 * The canonical form a full-row seal covers: every value of its column list.
	 *
	 * Each value is taken as the database returns it — text, with NULL kept
	 * distinct from an empty string — so the seal written from the inserted
	 * values (integers included) is the one recomputed from the row read back.
	 * Every value is length-prefixed, so no value can be shifted into its
	 * neighbour, and the form needs no JSON encoding that could fail or
	 * rewrite invalid UTF-8 in free text.
	 *
	 * @param array<string,mixed> $row     Row values.
	 * @param string[]            $columns SEALED_COLUMNS or SEALED_COLUMNS_V4.
	 * @return string
	 */
	private static function row_canonical( array $row, array $columns ): string {
		$parts = array();
		foreach ( $columns as $column ) {
			$value   = $row[ $column ] ?? null;
			$parts[] = null === $value
				? $column . ':-'
				: $column . ':' . strlen( (string) $value ) . ':' . (string) $value;
		}

		return implode( "\n", $parts );
	}

	/**
	 * Resolve a user's primary role for storage on the ack record.
	 *
	 * "Primary" = first entry in WP_User::$roles. WordPress users can have
	 * multiple roles; for compliance evidence we store the user's first/default
	 * role at the moment they acknowledged. If the user has no roles or cannot
	 * be loaded, returns null (column is nullable).
	 *
	 * @param int $user_id User ID.
	 * @return string|null Role slug, or null if unavailable.
	 */
	private function resolve_user_primary_role( int $user_id ): ?string {
		$user = get_userdata( $user_id );
		if ( ! $user || empty( $user->roles ) ) {
			return null;
		}
		$role = (string) reset( $user->roles );
		return '' === $role ? null : $role;
	}

	/**
	 * Read the expiry-schedules option (shape: see {@see self::SCHEDULES_OPTION}).
	 *
	 * Any other value reads as no schedules. Malformed rows are skipped; a
	 * repeated id keeps its first row.
	 *
	 * @param mixed $raw Stored option value.
	 * @return array{next_id:int, schedules:list<array{id:int, name:string, dates:string[]}>}
	 */
	public static function normalize_expiry_schedules( $raw ): array {
		$next_id   = 0;
		$schedules = array();

		if ( ! is_array( $raw ) || ! array_key_exists( 'schedules', $raw ) ) {
			return array(
				'next_id'   => 0,
				'schedules' => array(),
			);
		}

		$rows    = is_array( $raw['schedules'] ) ? $raw['schedules'] : array();
		$next_id = isset( $raw['next_id'] ) && is_numeric( $raw['next_id'] ) ? max( 0, (int) $raw['next_id'] ) : 0;
		$ids     = array();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || ! isset( $row['id'] ) || ! is_numeric( $row['id'] ) || (int) $row['id'] < 0 ) {
				continue;
			}
			$id = (int) $row['id'];
			if ( isset( $ids[ $id ] ) ) {
				continue;
			}
			$ids[ $id ] = true;
			$next_id    = max( $next_id, $id + 1 );
			$schedule   = self::schedule_row( $id, $row );
			if ( null !== $schedule ) {
				$schedules[] = $schedule;
			}
		}

		return array(
			'next_id'   => $next_id,
			'schedules' => $schedules,
		);
	}

	/**
	 * The site's expiry schedules, in their stored order.
	 *
	 * @return list<array{id:int, name:string, dates:string[]}>
	 */
	public static function get_expiry_schedules(): array {
		return self::normalize_expiry_schedules( get_option( self::SCHEDULES_OPTION, array() ) )['schedules'];
	}

	/**
	 * One expiry schedule by its stable id.
	 *
	 * @param int $id Schedule id (a document's `dpma_ack_expiry_schedule`).
	 * @return array{id:int, name:string, dates:string[]}|null Null when no schedule has that id.
	 */
	public static function find_expiry_schedule( int $id ): ?array {
		foreach ( self::get_expiry_schedules() as $schedule ) {
			if ( $id === $schedule['id'] ) {
				return $schedule;
			}
		}
		return null;
	}

	/**
	 * One normalised schedule row, or null when it has no name.
	 *
	 * @param int                 $id  Schedule id.
	 * @param array<string,mixed> $row Stored row.
	 * @return array{id:int, name:string, dates:string[]}|null
	 */
	private static function schedule_row( int $id, array $row ): ?array {
		$name = isset( $row['name'] ) && is_scalar( $row['name'] ) ? (string) $row['name'] : '';
		if ( '' === $name ) {
			return null;
		}
		$dates = isset( $row['dates'] ) && is_array( $row['dates'] )
			? array_values( array_map( 'strval', array_filter( $row['dates'], 'is_scalar' ) ) )
			: array();

		return array(
			'id'    => $id,
			'name'  => $name,
			'dates' => $dates,
		);
	}

	/**
	 * Calculate expiry date for acknowledgement
	 *
	 * @param int $document_id Document ID.
	 * @return string Expiry date in Y-m-d H:i:s format.
	 */
	private function calculate_expiry_date( int $document_id ): string {
		$expiry_type = get_post_meta( $document_id, 'dpma_ack_expiry_type', true ) ?: 'days';

		if ( $expiry_type === 'date' ) {
			$expiry_date = get_post_meta( $document_id, 'dpma_ack_expiry_date', true );

			if ( is_string( $expiry_date ) && Clock::is_month_day( $expiry_date ) ) {
				return $this->calculate_next_boundary_expiry( array( $expiry_date ) );
			}
		}

		if ( $expiry_type === 'schedule' ) {
			// F-S1-18: the meta holds the schedule's stable id. An id that no
			// longer exists (the schedule was deleted) falls through to the
			// rolling-days default below; the editor panel shows that document
			// as "schedule missing" rather than as some other schedule.
			$schedule_id = get_post_meta( $document_id, 'dpma_ack_expiry_schedule', true );
			$schedule    = is_numeric( $schedule_id ) ? self::find_expiry_schedule( (int) $schedule_id ) : null;

			if ( null !== $schedule && ! empty( $schedule['dates'] ) ) {
				return $this->calculate_next_boundary_expiry( $schedule['dates'] );
			}
		}

		// Default to days-based expiry. Precedence: per-document meta -> site default
		// (dpma_ack_default_period, set in the setup wizard and Settings) -> 365.
		$renewal_days = (int) ( get_post_meta( $document_id, 'dpma_ack_renewal_days', true ) ?: 0 );
		if ( $renewal_days < 1 ) {
			$renewal_days = (int) get_option( 'dpma_ack_default_period', 365 );
		}
		if ( $renewal_days < 1 ) {
			$renewal_days = 365;
		}

		return gmdate( 'Y-m-d H:i:s', strtotime( '+' . $renewal_days . ' days' ) );
	}

	/**
	 * Calculate the next boundary expiry date from a list of MM-DD dates.
	 *
	 * Finds the nearest future boundary date. If the nearest boundary falls within
	 * the reminder safeguard window, advances to the following boundary to prevent
	 * users who respond to reminders from receiving a very short validity period.
	 *
	 * A boundary names a day on the SITE's calendar ("31 March"), and it ends at
	 * the site's 23:59:59, not UTC's: the result is the UTC instant of that local
	 * moment, stored on the UTC clock like every other expires_at (F10-08).
	 *
	 * @param string[] $mm_dd_dates Array of MM-DD formatted dates (sorted).
	 * @return string Expiry date in Y-m-d H:i:s format.
	 */
	private function calculate_next_boundary_expiry( array $mm_dd_dates ): string {
		$current_year   = (int) current_time( 'Y' );
		$current_date   = wp_date( 'Y-m-d' );
		$safeguard_days = $this->get_max_reminder_days();

		// Build a list of candidate boundary dates across this year and next. 29 February
		// resolves to 28 February in a year without one, and a value that is not a real
		// month-day yields no candidate, so a boundary never rolls into the next month.
		$candidates = array();
		foreach ( $mm_dd_dates as $md ) {
			foreach ( array( $current_year, $current_year + 1 ) as $year ) {
				$day = Clock::month_day_in_year( (string) $md, $year );
				if ( null !== $day ) {
					$candidates[] = $day->format( 'Y-m-d' );
				}
			}
		}
		sort( $candidates );

		// Find the first future candidate
		foreach ( $candidates as $candidate ) {
			if ( $candidate <= $current_date ) {
				continue;
			}

			$days_until = ( strtotime( $candidate ) - strtotime( $current_date ) ) / DAY_IN_SECONDS;

			if ( $days_until > $safeguard_days ) {
				return gmdate( 'Y-m-d H:i:s', Clock::local_wall_time_ts( $candidate . ' 23:59:59' ) );
			}
		}

		// All candidates within safeguard window — push to first boundary of year+2
		$first_date = Clock::month_day_in_year( (string) reset( $mm_dd_dates ), $current_year + 2 );
		if ( null === $first_date ) {
			// No usable boundary at all: the rolling default, as for a document with no date set.
			return gmdate( 'Y-m-d H:i:s', strtotime( '+365 days' ) );
		}

		return gmdate( 'Y-m-d H:i:s', Clock::local_wall_time_ts( $first_date->format( 'Y-m-d' ) . ' 23:59:59' ) );
	}

	/**
	 * Has this acknowledgement record's expiry passed?
	 *
	 * The ONE expiry predicate for a fetched row. `expires_at` has always been a
	 * UTC column, so it is parsed with an explicit UTC zone ({@see Clock::parse_utc()})
	 * rather than `strtotime()`, which is right only while WordPress happens to pin
	 * PHP's default zone. Semantics are the ones every caller had: no expiry (empty
	 * or NULL) never expires; the comparison is strictly `<`, so a record expiring
	 * at this exact second is still valid; a value that is present but unreadable
	 * (the zero date, garbage) counts as expired, because the old `strtotime()`
	 * returned false there and `false < time()` held.
	 *
	 * @param object   $record Row with an `expires_at` property.
	 * @param int|null $now    Unix time to compare against; null = now.
	 * @return bool
	 */
	public static function is_record_expired( object $record, ?int $now = null ): bool {
		$expires_at = (string) ( $record->expires_at ?? '' );
		if ( '' === $expires_at || '0' === $expires_at ) {
			return false;
		}

		$expires = Clock::parse_utc( $expires_at );

		return null === $expires || $expires->getTimestamp() < ( $now ?? time() );
	}

	/**
	 * The status of one person's acknowledgement of one document.
	 *
	 * The ONE ladder every renderer reads, so the tables and the progress widget
	 * cannot disagree (F-S45-02):
	 *
	 * - `pending`      no acknowledgement on record;
	 * - `acknowledged` a record the validity predicate accepts;
	 * - `expired`      a record that lapsed by date;
	 * - `outdated`     a record still within its date that no longer counts
	 *                  (the document's version moved past what was acknowledged).
	 *
	 * The caller supplies the validity answer ({@see has_valid_acknowledgement()}),
	 * which it has usually already primed; this adds no query.
	 *
	 * @since 1.0.0
	 *
	 * @param object|null $record    The latest acknowledgement row, or null when there is none.
	 * @param bool        $has_valid Whether has_valid_acknowledgement() accepted that row.
	 * @return string One of `acknowledged`, `expired`, `outdated`, `pending`.
	 */
	public static function status_for( ?object $record, bool $has_valid ): string {
		if ( null === $record ) {
			return 'pending';
		}
		if ( $has_valid ) {
			return 'acknowledged';
		}

		return self::is_record_expired( $record ) ? 'expired' : 'outdated';
	}

	/**
	 * The reader-facing label of each {@see status_for()} status.
	 *
	 * One map for every renderer. Built per call, not memoised: it is four
	 * translations, and a memo would carry one locale into a render that switched
	 * to another. A renderer fetches it once before its row loop.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string,string> Status => translated label.
	 */
	public static function status_labels(): array {
		return array(
			'acknowledged' => __( 'Acknowledged', 'dantian-policy-management' ),
			'pending'      => __( 'Pending', 'dantian-policy-management' ),
			'expired'      => __( 'Expired', 'dantian-policy-management' ),
			'outdated'     => __( 'Outdated', 'dantian-policy-management' ),
		);
	}

	/**
	 * F7-08 / F-S2-01 — whether the current viewer may see an acknowledgement
	 * subject's directly-identifying data: their email address and the IP address
	 * an acknowledgement was recorded from.
	 *
	 * The Acknowledgements screens and the attestation export admit
	 * `dpma_manage_acknowledgements` OR `dpma_view_acknowledgements`. The second is
	 * the plugin's weakest read capability and belongs to the `dpma_auditor` role,
	 * whose whole set is `read` + four view caps — no `list_users`, no
	 * `edit_users`. That role is designed to be handed to an EXTERNAL reviewer, so
	 * it could not see a single user's email address anywhere else in WordPress.
	 *
	 * So every surface stays reachable by the read capability and what it prints
	 * is proportional to it. An attestation's evidentiary value is *who
	 * acknowledged what version when*: the name, the version and the timestamps
	 * are shown to every viewer; the email and the IP only to a viewer this
	 * answers true for. The one rule for the export, the Logs tab, every report
	 * and the report user picker, so they cannot drift apart.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function current_user_sees_subject_identity(): bool {
		return current_user_can( 'dpma_manage_acknowledgements' );
	}

	/**
	 * A name that is an email address, masked; any other value unchanged.
	 *
	 * The one masking rule for a viewer {@see self::current_user_sees_subject_identity()}
	 * refuses: the attestation export and the Logs tab both call it, so what is
	 * masked on screen and in the file cannot drift apart. "Is an email address" is
	 * local@domain.tld in shape (no whitespace, one @), or equal (case-insensitively)
	 * to the row's own email. The test is by shape, not `is_email()`, so it needs no
	 * WordPress function and errs towards masking. The result keeps the first
	 * character of the local part and the domain ("s…@example.org"); masking that
	 * result again gives the same value.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value      Username or display name.
	 * @param string $user_email The row's email address (may be '').
	 * @return string
	 */
	public static function mask_email_shaped( string $value, string $user_email = '' ): string {
		if ( '' === $value ) {
			return '';
		}
		$is_email = 1 === preg_match( '/^[^\s@]+@[^\s@]+\.[^\s@]+$/u', $value ) || ( '' !== $user_email && 0 === strcasecmp( $value, $user_email ) );
		if ( ! $is_email ) {
			return $value;
		}
		$at = strrpos( $value, '@' );
		if ( false === $at ) {
			return '…';
		}
		return mb_substr( substr( $value, 0, $at ), 0, 1 ) . '…@' . substr( $value, $at + 1 );
	}

	/**
	 * The name to print for a subject (or an actor) of an acknowledgement.
	 *
	 * The one helper every name emitter on the Acknowledgements screen calls (the
	 * Logs tab, the user report header, the report user picker, the three rosters
	 * and the "Delegated by" badge), so a name that is really an email address is
	 * withheld from a viewer {@see self::current_user_sees_subject_identity()}
	 * refuses on every surface, not only on the Logs rows and in the export. A
	 * viewer who may see identity gets the name unchanged.
	 *
	 * @since 1.0.0
	 *
	 * @param object $user              A WP_User, or a row with `display_name` (and, when loaded, `user_email`).
	 * @param bool   $can_see_identity  The answer of {@see self::current_user_sees_subject_identity()}.
	 * @return string
	 */
	public static function subject_label( object $user, bool $can_see_identity ): string {
		$name = (string) ( $user->display_name ?? '' );
		if ( $can_see_identity ) {
			return $name;
		}
		return self::mask_email_shaped( $name, (string) ( $user->user_email ?? '' ) );
	}

	/**
	 * Render a record's `acknowledged_at` in the site's timezone.
	 *
	 * The column stores UTC (A-M2); the stored value is read as it is, never
	 * shifted (the UTC conversion is retired, D0071).
	 *
	 * @param object $record    Row with `acknowledged_at`.
	 * @param bool   $with_time Append the site's time format to the date format.
	 * @param string $fallback  Returned when the value is empty or unreadable.
	 * @return string
	 */
	public static function format_acknowledged_at( object $record, bool $with_time = false, string $fallback = '' ): string {
		$format = (string) get_option( 'date_format' );
		if ( $with_time ) {
			$format .= ' ' . get_option( 'time_format' );
		}

		return Clock::format_utc_for_site(
			(string) ( $record->acknowledged_at ?? '' ),
			$format,
			$fallback
		);
	}

	/**
	 * Render a record's `expires_at` (always UTC, never migrated) as a site-zone date.
	 *
	 * @param object $record   Row with `expires_at`.
	 * @param string $fallback Returned when the value is empty or unreadable.
	 * @return string
	 */
	public static function format_expires_at( object $record, string $fallback = '' ): string {
		return Clock::format_utc_for_site( (string) ( $record->expires_at ?? '' ), (string) get_option( 'date_format' ), $fallback );
	}

	/**
	 * The evidentiary timestamps of one acknowledgement row, as ISO 8601 UTC.
	 *
	 * The ONE definition, shared by the attestation export and any other
	 * export of these rows, because each column has its own basis and a consumer that
	 * re-decides it gets one wrong (F11-05):
	 *
	 * - `acknowledged_at` stores UTC (A-M2), so it goes straight to ISO.
	 * - `expires_at` has ALWAYS been UTC (both writers use gmdate()), so it
	 *   goes straight to ISO too.
	 *
	 * @param object $row Row with acknowledged_at, expires_at.
	 * @return array{acknowledged_at_utc:string, expires_at_utc:string} '' where empty.
	 */
	public static function export_timestamps( object $row ): array {
		return array(
			'acknowledged_at_utc' => Clock::utc_to_iso8601( (string) ( $row->acknowledged_at ?? '' ) ),
			'expires_at_utc'      => Clock::utc_to_iso8601( (string) ( $row->expires_at ?? '' ) ),
		);
	}

	/**
	 * A reading time as a short, translatable duration ("3m05s" / "45s").
	 *
	 * The one formatter for the Logs tab and the attestation PDF, so the units
	 * are translated in both and cannot drift apart.
	 *
	 * @param int $seconds Seconds spent on the document.
	 * @return string
	 */
	public static function format_dwell_time( int $seconds ): string {
		$seconds = max( 0, $seconds );
		$minutes = intdiv( $seconds, 60 );

		if ( $minutes > 0 ) {
			return sprintf(
				/* translators: 1: whole minutes, 2: remaining seconds as two digits; e.g. "3m05s". */
				__( '%1$dm%2$02ds', 'dantian-policy-management' ),
				$minutes,
				$seconds % 60
			);
		}

		return sprintf(
			/* translators: %d: seconds; e.g. "45s". */
			__( '%ds', 'dantian-policy-management' ),
			$seconds
		);
	}

	/**
	 * Canonical "now" comparand for any SQL producer that filters expires_at.
	 *
	 * `expires_at` is stored on the UTC clock by both writers —
	 * calculate_expiry_date() and calculate_next_boundary_expiry() both format
	 * with gmdate() — and the canonical per-row predicate,
	 * has_valid_acknowledgement(), compares it against time() (epoch/UTC).
	 * Any SQL producer that instead binds current_time( 'mysql' ) — site-local —
	 * shifts every result by the site's UTC offset (`timezone_string`), which is
	 * exactly the A-H1 defect. Every SQL producer filtering expires_at MUST bind
	 * this method's return value, never `current_time( 'mysql' )` and never a raw
	 * SQL `NOW()`.
	 *
	 * `current_time( 'mysql', true )` requests the GMT form — the `$gmt` argument.
	 * Source: https://developer.wordpress.org/reference/functions/current_time/
	 *
	 * Public and static (not an instance method) so an extension can bind it
	 * without booting the Acknowledgements singleton.
	 *
	 * @since 1.0.0
	 * @return string Current UTC time in MySQL datetime format (Y-m-d H:i:s).
	 */
	public static function expiry_cutoff_sql(): string {
		return current_time( 'mysql', true );
	}

	/**
	 * The published documents that require acknowledgement, ordered by title.
	 *
	 * The canonical answer to "which documents are ack-required?" for any
	 * surface that needs to list them — the attestation export's document
	 * filter and any extension's document list both consume this.
	 * Those two carried byte-identical private copies of this query until this
	 * helper existed; a shared owner is what stops the CPT option, the meta
	 * key, the bound, or the ordering drifting apart between the variants.
	 *
	 * Public and static so an extension can consume it,
	 * alongside expiry_cutoff_sql() and format_acknowledged_at().
	 *
	 * The list stops at ACK_PICKER_BOUND titles (PERF PHP-21/22): a `<select>` is
	 * not a paginated archive. The bound is not silent: the universe is the
	 * cached, uncapped get_ack_required_document_ids(), so a surface that prints
	 * the list compares its length with that set and says "first N of M" when the
	 * obligation set is longer (F-S15-01). The universe is read from the id cache
	 * rather than a second meta scan, so the list and the total cannot disagree
	 * about what "ack-required" means.
	 *
	 * @return \WP_Post[] Published ack-required documents, at most ACK_PICKER_BOUND; empty array if none.
	 */
	public static function get_ack_required_documents(): array {
		$ids = self::instance()->get_ack_required_document_ids();
		if ( array() === $ids ) {
			// An empty post__in is ignored by core and would list every document.
			return array();
		}

		$cpt   = Content_Keys::document();
		$query = new \WP_Query(
			array(
				'post_type'      => $cpt,
				'dpma_apply_visibility' => false, // System query: acknowledgement obligations follow the audience, not listing visibility.
				'post_status'    => 'publish',
				'post__in'       => $ids,
				'posts_per_page' => self::ACK_PICKER_BOUND,
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
				// Every consumer reads only ->ID and ->post_title, so the up-to-500 posts
				// are not worth a post-meta and a term cache fill each (PF-F22-7).
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$posts = $query->posts;
		wp_reset_postdata();

		return is_array( $posts ) ? $posts : array();
	}

	/**
	 * The IDs of every document that has at least one acknowledgement row.
	 *
	 * The data domain of the attestation export: its document filter accepts a
	 * document that holds evidence whether or not it still requires
	 * acknowledgement. get_ack_required_documents() is the current obligation
	 * set (published, flagged, bounded) and is the wrong list for that. Reads
	 * the leading column of the document_user_idx index.
	 *
	 * @since 1.0.0
	 *
	 * @return int[] Document IDs; not filtered by post type or status.
	 */
	public static function get_acknowledged_document_ids(): array {
		global $wpdb;

		$table = $wpdb->prefix . 'dpma_acknowledgements';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table that is not object-cacheable.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT document_id FROM %i',
				$table
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array_values( array_filter( array_map( 'intval', (array) $ids ) ) );
	}

	/**
	 * Get the maximum reminder days setting for safeguard calculation
	 *
	 * @return int Maximum days from reminder settings.
	 */
	private function get_max_reminder_days(): int {
		$reminder_days = get_option( 'dpma_ack_reminder_days', array( 30, 7, 1 ) );

		if ( ! is_array( $reminder_days ) || empty( $reminder_days ) ) {
			return 30; // Default safeguard of 30 days
		}

		return (int) max( $reminder_days );
	}

	/**
	 * The REQUIRED audience for a document: the target audience limited to the
	 * people who may view the document, minus anyone the
	 * `dpma_user_must_acknowledge` filter excuses (a callback may excuse a person).
	 *
	 * This is THE denominator for every "required" count, and the set form of
	 * {@see user_must_acknowledge()}: the same audience, view and filter rule,
	 * for a whole audience at once. Sizing a headline number on
	 * Audience::get_target_user_ids() directly over-counts excused users and
	 * contradicts the per-document report; leaving out the view test counted,
	 * and chased, people the write gate refuses (F-S12-02).
	 *
	 * The view test is Visibility::filter_viewers(), which loads no user when
	 * the document's audience is everyone signed in. The filter is applied per
	 * user only when something is hooked, starting from that user's view
	 * answer as user_must_acknowledge() does, so sites without an exemption
	 * add-on pay no per-user filter cost. Callers that loop over many documents
	 * prime the view test's keys first (Visibility::prime_gate_meta()):
	 * Audience::get_target_user_ids_bulk() primes only the audience's.
	 *
	 * @param int        $document_id Document ID.
	 * @param array|null $audience    Already-resolved target audience (user IDs), or null to resolve it.
	 * @return int[] Required user IDs.
	 */
	public function get_required_user_ids( int $document_id, ?array $audience = null ): array {
		if ( null === $audience ) {
			$audience = Audience::get_target_user_ids( $document_id );
		}
		$audience = array_values( array_map( 'intval', $audience ) );
		if ( array() === $audience ) {
			return array();
		}

		$viewers = Visibility::instance()->filter_viewers( $document_id, $audience );

		if ( ! has_filter( 'dpma_user_must_acknowledge' ) ) {
			return $viewers;
		}

		$can_view = array_flip( $viewers );
		$required = array();
		foreach ( $audience as $user_id ) {
			// This audience member is targeted by definition; the filter may excuse them.
			if ( apply_filters( 'dpma_user_must_acknowledge', isset( $can_view[ $user_id ] ), $document_id, $user_id ) ) {
				$required[] = $user_id;
			}
		}
		return $required;
	}

	/**
	 * Whether a user is obligated to acknowledge a document — the one obligation
	 * predicate behind the outstanding lists, the hub band, the REST "my
	 * outstanding" route, reminders, escalation and the write gate.
	 *
	 * Obligated = the document requires acknowledgement and is actionable (a
	 * published, in-force, in-effect document of the configured type —
	 * Document_Status::is_actionable(), F-S16-01), the user is in its ack
	 * audience, AND the user may view the document (F-S12-02). The view test is
	 * Visibility::user_can_view_as(), evaluated for this user, so a cron or
	 * batch path asks it for someone other than the requester. Without it, a
	 * user named in the ack audience of a document whose view audience excludes
	 * them was listed as owing it (its title shown to them) and chased for an
	 * acknowledgement the write gate refuses. The document editor warns when the
	 * ack audience reaches people who cannot view the document
	 * ({@see maybe_show_unviewable_audience_notice()}).
	 *
	 * Batch callers prime the posts (_prime_post_caches()), their meta
	 * (update_meta_cache() or Visibility::prime_gate_meta()), their role terms
	 * (Audience::prime_role_terms()) and the users (cache_users()) before
	 * looping; {@see prime_obligation_batch()} does all but the users.
	 *
	 * @param int $document_id Document ID.
	 * @param int $user_id     User ID.
	 * @return bool
	 */
	public function user_must_acknowledge( int $document_id, int $user_id ): bool {
		$ack_required = get_post_meta( $document_id, 'dpma_ack_required', true );
		if ( ! $ack_required ) {
			return false;
		}

		// F-S16-01 — nobody owes an acknowledgement of a draft, private, scheduled,
		// trashed, retired or not-yet-effective document, or of another post type.
		if ( ! Document_Status::is_actionable( $document_id ) ) {
			return false;
		}

		// Audience = roles ∪ saved-selector lists (G15 — see Audience::user_is_targeted()),
		// limited to the users who may view the document (F-S12-02).
		$must_acknowledge = Audience::user_is_targeted( $document_id, $user_id )
			&& Visibility::instance()->user_can_view_as( $document_id, $user_id );

		/**
		 * Filter whether a user must acknowledge a document.
		 *
		 * A callback may excuse a person by returning false,
		 * to document an approved exception and remove the user/document pair
		 * from reminder (including overdue and escalation), KPI and report
		 * calculations that rely on this method.
		 *
		 * @param bool $must_acknowledge Current must-ack decision.
		 * @param int  $document_id      Document ID.
		 * @param int  $user_id          User ID.
		 */
		return (bool) apply_filters( 'dpma_user_must_acknowledge', $must_acknowledge, $document_id, $user_id );
	}

	/**
	 * Decide whether an existing acknowledgement makes a fresh insert unnecessary.
	 *
	 * A re-acknowledgement is skipped ONLY when the stored ack is for the current
	 * version AND is still valid (not expired). A-1: the guard previously tested
	 * version equality alone, so re-acknowledging an expired same-version document
	 * silently no-oped — the annual renewal cohort stayed permanently overdue and
	 * compliance never recovered. Gating on has_valid_acknowledgement() as well
	 * lets an expired row fall through to a fresh insert, resetting expires_at.
	 *
	 * @param object|null $existing    Stored acknowledgement row, or null.
	 * @param int         $document_id Document ID.
	 * @param int         $user_id     User ID.
	 * @param string      $version     Current document version.
	 * @return bool True when re-acknowledgement can be skipped.
	 */
	private function reacknowledgement_can_be_skipped( ?object $existing, int $document_id, int $user_id, string $version ): bool {
		return $existing
			&& $existing->version === $version
			&& $this->has_valid_acknowledgement( $document_id, $user_id );
	}

	/**
	 * Check if user has valid acknowledgement
	 *
	 * @param int $document_id Document ID.
	 * @param int $user_id     User ID.
	 * @return bool
	 */
	public function has_valid_acknowledgement( int $document_id, int $user_id ): bool {
		$ack = $this->get_user_acknowledgement( $document_id, $user_id );
		if ( ! $ack ) {
			return false;
		}

		$current_version = get_post_meta( $document_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION;

		// Check if version change requires re-acknowledgement based on trigger level
		if ( ! $this->is_acknowledgement_version_valid( $ack->version, $current_version ) ) {
			return false;
		}

		if ( self::is_record_expired( $ack ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Pre-warm the request-level ack cache for a single user across multiple documents.
	 *
	 * Issues a single SELECT … WHERE user_id = %d AND document_id IN (…) to load
	 * all rows at once, storing results in $this->ack_cache so subsequent
	 * get_user_acknowledgement() / has_valid_acknowledgement() calls inside a
	 * document loop hit the cache and fire no additional queries.
	 *
	 * Already-cached (user, document) pairs are skipped; the method is safe to
	 * call multiple times (idempotent within a request).
	 *
	 * @param int   $user_id      User ID.
	 * @param int[] $document_ids Document IDs to pre-warm.
	 */
	public function prewarm_user_acknowledgements( int $user_id, array $document_ids ): void {
		if ( $user_id <= 0 || empty( $document_ids ) ) {
			return;
		}

		// Collect only the document IDs not already in the cache.
		$missing = array();
		foreach ( $document_ids as $doc_id ) {
			$doc_id    = (int) $doc_id;
			$cache_key = $doc_id . ':' . $user_id;
			if ( ! array_key_exists( $cache_key, $this->ack_cache ) ) {
				$missing[] = $doc_id;
			}
		}

		if ( empty( $missing ) ) {
			return;
		}

		global $wpdb;

		// Only each pair's LATEST row leaves the database (F-S26-02): the table is
		// append-only, so a renewed pair used to ship every historic row to PHP to
		// keep the first. Table bound via %i (WP 6.2+; plugin floor 6.7) — once for
		// the outer query and once, last, for the NOT EXISTS probe.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Direct query on a plugin-owned custom table; no Core API exists for custom tables and the result is not object-cacheable.
			$wpdb->prepare(
				'SELECT * FROM %i a
				 WHERE a.user_id = %d
				   AND a.document_id IN (' . implode( ', ', array_fill( 0, count( $missing ), '%d' ) ) . ')
				   AND NOT EXISTS (
				       SELECT 1 FROM %i newer
				       WHERE newer.document_id = a.document_id
				         AND newer.user_id = a.user_id
				         AND ( newer.acknowledged_at > a.acknowledged_at
				             OR ( newer.acknowledged_at = a.acknowledged_at AND newer.id > a.id ) )
				   )
				 ORDER BY a.acknowledged_at DESC, a.id DESC',
				array_merge( array( $this->table_name, $user_id ), array_map( 'intval', $missing ), array( $this->table_name ) )
			)
		);

		// Store the most recent row per document (query is ordered DESC so first
		// wins; a same-second tie goes to the higher id, PERF-S1-19).
		$seen = array();
		foreach ( (array) $rows as $row ) {
			$doc_id    = (int) $row->document_id;
			$cache_key = $doc_id . ':' . $user_id;
			if ( ! isset( $seen[ $cache_key ] ) ) {
				$this->ack_cache[ $cache_key ] = $row;
				$seen[ $cache_key ]            = true;
			}
		}

		// Mark documents with no row as explicitly null so get_user_acknowledgement()
		// does not re-query them.
		foreach ( $missing as $doc_id ) {
			$cache_key = $doc_id . ':' . $user_id;
			if ( ! array_key_exists( $cache_key, $this->ack_cache ) ) {
				$this->ack_cache[ $cache_key ] = null;
			}
		}
	}

	/**
	 * Load what the obligation predicate reads for a batch of documents, before a
	 * loop asks user_must_acknowledge() / has_valid_acknowledgement() of each one
	 * for a single user (F-S26-01, F-S56-01).
	 *
	 * The batch surfaces that classify one user's obligations take their
	 * candidates from an ids-only query, which loads no post row. The predicate
	 * still reads every candidate's post (Document_Status::is_actionable() and
	 * the view test's edit arm call get_post()), so without the post prime each
	 * candidate cost its own `wp_posts` query. Everything here is primed BEFORE
	 * the loop, one query per kind for the whole batch:
	 *
	 * - the post rows (no term cache: the predicate reads no post terms);
	 * - the document meta the predicate reads, keyed
	 *   ({@see self::ACK_PREDICATE_META_KEYS} and the gate keys), not every
	 *   meta row of every document;
	 * - the acknowledgement-role and audience terms (D-8: they
	 *   are terms of taxonomies attached to no post type, which neither the
	 *   post nor the meta prime loads);
	 * - the post rows and the member meta of the user lists those documents
	 *   target (Audience::user_is_targeted() reads each list's published status
	 *   and its members);
	 * - this user's acknowledgement rows (a plugin-owned table WP_Query cannot
	 *   prime).
	 *
	 * Every prime is a cache fill: a document or key it misses is read as
	 * before, so it changes the cost of the loop and never its answer.
	 *
	 * @internal Shared by the Free surfaces that classify one user's
	 *           obligations; not an extension API.
	 *
	 * @param int[] $document_ids Documents the loop is about to classify.
	 * @param int   $user_id      User the loop classifies them for.
	 * @return void
	 */
	public function prime_obligation_batch( array $document_ids, int $user_id ): void {
		$document_ids = array_values( array_unique( array_filter( array_map( 'intval', $document_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $document_ids ) {
			return;
		}

		$this->prime_obligation_documents( $document_ids );
		$this->prewarm_user_acknowledgements( $user_id, $document_ids );
	}

	/**
	 * Prime the document half of the obligation predicate for a batch (S38-03).
	 *
	 * The post rows, the predicate's meta, the role and audience terms and the
	 * target lists' members, one query per kind for the whole batch: the part of
	 * {@see prime_obligation_batch()} that does not depend on who is asked, for a
	 * caller that judges many users and warms their acknowledgement rows itself.
	 * Every prime is a cache fill that skips what is cached, so it changes the cost
	 * of the loop and never its answer.
	 *
	 * @since 1.0.0
	 *
	 * @internal Shared by the Free surfaces that classify obligations in a batch; not an extension API.
	 *
	 * @param int[] $document_ids Documents the loop is about to classify.
	 * @return void
	 */
	public function prime_obligation_documents( array $document_ids ): void {
		$document_ids = array_values( array_unique( array_filter( array_map( 'intval', $document_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $document_ids ) {
			return;
		}

		_prime_post_caches( $document_ids, false, false );

		// F-S26-02 — the keys the predicate reads and the gate keys, not every
		// meta row of every document (changelog and staged-version blobs
		// included), as the compliance widget primes them (F-S48-01).
		$visibility = Visibility::instance();
		$visibility->prime_meta_keys( $document_ids, self::ACK_PREDICATE_META_KEYS );
		$visibility->prime_gate_meta( $document_ids );

		// prime_gate_meta() loads the audience store only; the acknowledgement
		// roles are a second store. Each skips what is already cached.
		Audience::prime_role_terms( $document_ids );

		$list_ids = array();
		foreach ( $document_ids as $document_id ) {
			foreach ( Audience::get_target_user_lists( $document_id ) as $list_id ) {
				$list_ids[ $list_id ] = $list_id;
			}
		}
		if ( array() !== $list_ids ) {
			// Membership reads the list's post row (published gate) and its member
			// meta: both are primed here, as the bulk resolver primes its lists.
			_prime_post_caches( array_values( $list_ids ), false, false );
			update_meta_cache( 'post', array_values( $list_ids ) );
		}
	}

	/**
	 * Pre-warm the ack cache for a full document × user matrix in one batch.
	 *
	 * Runs a single SELECT … WHERE document_id IN (…) AND user_id IN (…) for
	 * the entire cross-product, seeds $this->ack_cache from the returned rows
	 * (first row per pair wins — the query is ordered newest-first), then
	 * explicitly null-fills every (document, user) pair in the cross-product
	 * that has no row. The null-fill is what makes subsequent
	 * has_valid_acknowledgement() / get_user_acknowledgement() calls cache
	 * hits for a MISSING acknowledgement, not just a present one — without
	 * it, callers pay a per-pair follow-up SELECT for every pair with no ack
	 * (the perf cliff this method exists to prevent on a large control
	 * matrix, e.g. a 200-user × 100-control accreditation survey). Public so
	 * callers outside this class (an extension's accreditation survey) can seed the
	 * cache without reaching into the private $ack_cache property.
	 *
	 * @param int[] $doc_ids  Document IDs.
	 * @param int[] $user_ids User IDs.
	 */
	public function prewarm_matrix( array $doc_ids, array $user_ids ): void {
		$doc_ids  = array_values( array_unique( array_map( 'intval', $doc_ids ) ) );
		$user_ids = array_values( array_unique( array_map( 'intval', $user_ids ) ) );
		if ( empty( $doc_ids ) || empty( $user_ids ) ) {
			return;
		}

		// Nothing to fetch when every pair is already cached (present or known-absent).
		$all_cached = true;
		foreach ( $doc_ids as $doc_id ) {
			foreach ( $user_ids as $user_id ) {
				if ( ! array_key_exists( $doc_id . ':' . $user_id, $this->ack_cache ) ) {
					$all_cached = false;
					break 2;
				}
			}
		}
		if ( $all_cached ) {
			return;
		}

		global $wpdb;

		// Only each pair's LATEST row leaves the database (F-S26-02), as in
		// prewarm_user_acknowledgements(). Table bound via %i (WP 6.2+; plugin
		// floor 6.7) — once for the outer query and once, last, for the probe.
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Direct query on a plugin-owned custom table; no Core API exists for custom tables and the result is not object-cacheable.
			$wpdb->prepare(
				'SELECT * FROM %i a
				 WHERE a.document_id IN (' . implode( ', ', array_fill( 0, count( $doc_ids ), '%d' ) ) . ')
				   AND a.user_id IN (' . implode( ', ', array_fill( 0, count( $user_ids ), '%d' ) ) . ')
				   AND NOT EXISTS (
				       SELECT 1 FROM %i newer
				       WHERE newer.document_id = a.document_id
				         AND newer.user_id = a.user_id
				         AND ( newer.acknowledged_at > a.acknowledged_at
				             OR ( newer.acknowledged_at = a.acknowledged_at AND newer.id > a.id ) )
				   )
				 ORDER BY a.acknowledged_at DESC, a.id DESC',
				$this->table_name,
				...array_merge( $doc_ids, $user_ids, array( $this->table_name ) )
			)
		);

		foreach ( (array) $rows as $row ) {
			$cache_key = (int) $row->document_id . ':' . (int) $row->user_id;
			// First row per pair wins (the query keeps only each pair's latest row, newest first).
			if ( ! array_key_exists( $cache_key, $this->ack_cache ) ) {
				$this->ack_cache[ $cache_key ] = $row;
			}
		}

		// Ensure every (doc, user) pair is keyed — pairs with no ack are cached
		// as null so has_valid_acknowledgement() / get_user_acknowledgement()
		// return false without a follow-up SELECT.
		foreach ( $doc_ids as $doc_id ) {
			foreach ( $user_ids as $user_id ) {
				$cache_key = $doc_id . ':' . $user_id;
				if ( ! array_key_exists( $cache_key, $this->ack_cache ) ) {
					$this->ack_cache[ $cache_key ] = null;
				}
			}
		}
	}

	/**
	 * Give back the memo entries of rows a paged sweep has finished judging.
	 *
	 * The memo lives on a singleton and {@see prewarm_matrix()} stores full rows, so
	 * a sweep that warms page after page would otherwise hold every row it ever
	 * judged, whatever the size of its pages (S34-04). Scoped to the rows given: an
	 * entry another surface warmed stays. Only a cache release: a later reader of a
	 * released pair queries it, so the answer never changes.
	 *
	 * @since 1.0.0
	 *
	 * @internal Called by the reminder sweeps at the end of each page; not an extension API.
	 *
	 * @param object[] $rows Rows carrying `document_id` and `user_id`.
	 * @return void
	 */
	public function release_acknowledgement_rows( array $rows ): void {
		foreach ( $rows as $row ) {
			unset( $this->ack_cache[ (int) $row->document_id . ':' . (int) $row->user_id ] );
		}
	}

	/**
	 * Which users hold a VALID acknowledgement of each document, in bulk.
	 *
	 * The set read model for every surface that counts compliance over many
	 * documents (the Compliance Overview KPIs, the Acknowledgements landing tab,
	 * an extension's reports). It returns exactly the pairs
	 * has_valid_acknowledgement() accepts — the pair's LATEST row (the row
	 * get_user_acknowledgement() reads) is unexpired and still version-valid
	 * under is_acknowledgement_version_valid() — without materialising a
	 * document x user matrix and without a query per user. Two definitions of
	 * "valid" that drift apart is the ACC-1 defect, so this is the only bulk one.
	 *
	 * The audience is NOT applied: intersect the result with
	 * get_required_user_ids() for a document's denominator.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $doc_ids Document IDs.
	 * @return array<int, array<int, true>> document_id => set of user IDs (user_id => true).
	 *                                      Every requested document is a key.
	 */
	public function get_valid_ack_user_ids_by_doc( array $doc_ids ): array {
		// Sets are built as the pages arrive; no expiry map is built and copied.
		return $this->fetch_valid_ack_expiries( $doc_ids, true );
	}

	/**
	 * The valid pairs of get_valid_ack_user_ids_by_doc(), with each pair's expiry.
	 *
	 * The expiry is the `expires_at` (UTC) of the row that makes the pair valid,
	 * or null when that row never expires — what get_user_acknowledgement()
	 * would return for the pair.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $doc_ids Document IDs.
	 * @return array<int, array<int, string|null>> document_id => ( user_id => expires_at|null ).
	 *                                             Every requested document is a key.
	 */
	public function get_valid_ack_expiries_by_doc( array $doc_ids ): array {
		return $this->fetch_valid_ack_expiries( $doc_ids );
	}

	/**
	 * The sets of get_valid_ack_user_ids_by_doc(), with the earliest moment one
	 * of them stops being valid by time alone.
	 *
	 * Same single read. For a cached set ({@see report_set()}): the set is exact
	 * until its first valid pair expires, so that expiry bounds how long it may
	 * be served.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $doc_ids Document IDs.
	 * @return array{sets: array<int, array<int, true>>, expires: string|null} The sets, and the earliest
	 *                                                                         `expires_at` (UTC) among the
	 *                                                                         valid pairs, or null when none expires.
	 */
	public function get_valid_ack_user_ids_by_doc_with_expiry( array $doc_ids ): array {
		$expires = null;
		$sets    = $this->fetch_valid_ack_expiries( $doc_ids, true, $expires );

		return array(
			'sets'    => $sets,
			'expires' => $expires,
		);
	}

	/**
	 * The sets of get_valid_ack_user_ids_by_doc(), limited to some users.
	 *
	 * For the limited outstanding map ({@see get_outstanding_doc_ids_for_users()}),
	 * which holds a batch of people and judges each pair alone, so the answer for
	 * those users is the unlimited sets restricted to them. Private: the public
	 * read keeps the signature extensions call.
	 *
	 * @param int[] $doc_ids  Document IDs.
	 * @param int[] $user_ids User IDs to read the pairs of.
	 * @return array<int, array<int, true>> document_id => set of user IDs (user_id => true), among $user_ids.
	 *                                      Every requested document is a key.
	 */
	private function get_valid_ack_user_ids_by_doc_for_users( array $doc_ids, array $user_ids ): array {
		$expires = null;

		return $this->fetch_valid_ack_expiries( $doc_ids, true, $expires, $user_ids );
	}

	/**
	 * Keyset-paged reads for the valid-set read model, per VALID_ACK_DOC_CHUNK documents.
	 *
	 * Expiry and "latest row per pair" are decided in SQL — a NOT EXISTS
	 * self-join, and the expiry boundary of has_valid_acknowledgement() (a row
	 * expiring this second is still valid). "Latest" is the highest
	 * (acknowledged_at, id), the rule of get_user_acknowledgement() and the
	 * reminder sweeps: without the id tie-break both rows of a same-second pair
	 * survived, and the set could count a pair valid on its superseded row
	 * (PERF-S1-19). That tie-break makes (document_id, user_id) unique in the
	 * result (acknowledged_at is NOT NULL and id is the primary key, so the pair's
	 * rows are totally ordered and only the maximum has no newer row), which is
	 * what makes the keyset below exact and leaves no duplicate pair to merge.
	 *
	 * Each chunk is read in pages of $valid_ack_page_rows rows ordered by
	 * (document_id, user_id), resuming after the last pair seen, and each page is
	 * reduced into the output before the next is read, so memory is bounded by a
	 * page rather than by every valid pair of the chunk (PERF-S1-08). wpdb::query()
	 * releases the previous statement's result before it runs the next.
	 *
	 * Document first so `document_user_idx (document_id, user_id)`
	 * serves both the IN list and the ORDER BY: a page is an index range read
	 * that stops at LIMIT, not a scan of the chunk and a filesort per page
	 * (S9-04). Without the index the result is the same, only slower. The output
	 * is unchanged: documents keep the requested order (array_fill_keys() below)
	 * and each document's users still arrive in ascending user_id order.
	 *
	 * Version validity depends on a site option and a semver comparison, so it
	 * is applied in PHP through the canonical is_acknowledgement_version_valid(),
	 * with the same '1.0' fallback as has_valid_acknowledgement().
	 *
	 * With a user list the statement gains `AND a.user_id IN (...)`, in runs of
	 * VALID_ACK_USER_CHUNK users per statement, read in ascending user order so each
	 * document's users still arrive ascending. The "latest row per pair" test and
	 * the keyset are per (document, user), so a pair's answer is the same with or
	 * without the list: the result is the unlimited one restricted to those users,
	 * and `document_user_idx (document_id, user_id)` serves the extra predicate.
	 * Without a list the statement text and its arguments are unchanged.
	 *
	 * @param int[]       $doc_ids         Document IDs.
	 * @param bool        $sets_only       True to return user_id => true sets, not expiries.
	 * @param string|null $earliest_expiry Set to the earliest `expires_at` among the valid
	 *                                     pairs returned, or null when none of them expires.
	 * @param int[]|null  $user_ids        User IDs to read the pairs of, or null for every user.
	 * @return array<int, array<int, string|true|null>>
	 */
	private function fetch_valid_ack_expiries( array $doc_ids, bool $sets_only = false, ?string &$earliest_expiry = null, ?array $user_ids = null ): array {
		$earliest_expiry = null;

		$doc_ids = array_values( array_unique( array_filter( array_map( 'intval', $doc_ids ) ) ) );
		$out     = array_fill_keys( $doc_ids, array() );
		if ( empty( $doc_ids ) ) {
			return $out;
		}

		// One null chunk means "every user": the statement carries no user predicate.
		$user_chunks = array( null );
		if ( null !== $user_ids ) {
			$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
			if ( empty( $user_ids ) ) {
				return $out;
			}
			sort( $user_ids );
			$user_chunks = array_chunk( $user_ids, self::VALID_ACK_USER_CHUNK );
		}

		global $wpdb;

		$now              = self::expiry_cutoff_sql();
		$current_versions = array();
		$page_rows        = max( 1, $this->valid_ack_page_rows );

		// Each read is one document chunk against one user chunk (a single null for every user).
		$reads = array();
		foreach ( array_chunk( $doc_ids, self::VALID_ACK_DOC_CHUNK ) as $doc_chunk ) {
			foreach ( $user_chunks as $user_chunk ) {
				$reads[] = array( $doc_chunk, $user_chunk );
			}
		}

		foreach ( $reads as list( $chunk, $user_chunk ) ) {
			$last_doc  = 0;
			$last_user = 0;

			do {
				// Two complete literal queries, with and without the user predicate: the SQL text never
				// depends on a runtime value, and every value still travels as %d in one run per IN list.
				$args = array_merge( array( $this->table_name ), $chunk, (array) $user_chunk, array( $now, $last_doc, $last_doc, $last_user, $this->table_name, $page_rows ) );

				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table that is not object-cacheable. Tables are bound via %i and every value via prepare(); the IN list is a run of literal %d tokens and the args are passed as one array.
				if ( null !== $user_chunk ) {
					$rows = (array) $wpdb->get_results(
						$wpdb->prepare(
							'SELECT a.document_id, a.user_id, a.version, a.expires_at
							 FROM %i a
							 WHERE a.document_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')
							   AND a.user_id IN (' . implode( ', ', array_fill( 0, count( $user_chunk ), '%d' ) ) . ')
							   AND ( a.expires_at IS NULL OR a.expires_at >= %s )
							   AND ( a.document_id > %d OR ( a.document_id = %d AND a.user_id > %d ) )
							   AND NOT EXISTS (
							       SELECT 1 FROM %i newer
							       WHERE newer.document_id = a.document_id
							         AND newer.user_id = a.user_id
							         AND ( newer.acknowledged_at > a.acknowledged_at
							             OR ( newer.acknowledged_at = a.acknowledged_at AND newer.id > a.id ) )
							   )
							 ORDER BY a.document_id, a.user_id
							 LIMIT %d',
							$args
						),
						ARRAY_A
					);
				} else {
					$rows = (array) $wpdb->get_results(
						$wpdb->prepare(
							'SELECT a.document_id, a.user_id, a.version, a.expires_at
							 FROM %i a
							 WHERE a.document_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')
							   AND ( a.expires_at IS NULL OR a.expires_at >= %s )
							   AND ( a.document_id > %d OR ( a.document_id = %d AND a.user_id > %d ) )
							   AND NOT EXISTS (
							       SELECT 1 FROM %i newer
							       WHERE newer.document_id = a.document_id
							         AND newer.user_id = a.user_id
							         AND ( newer.acknowledged_at > a.acknowledged_at
							             OR ( newer.acknowledged_at = a.acknowledged_at AND newer.id > a.id ) )
							   )
							 ORDER BY a.document_id, a.user_id
							 LIMIT %d',
							$args
						),
						ARRAY_A
					);
				}
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				$fetched = count( $rows );

				foreach ( $rows as $row ) {
					$doc_id  = (int) $row['document_id'];
					$user_id = (int) $row['user_id'];

					// The cursor advances over every row read, valid or not.
					$last_doc  = $doc_id;
					$last_user = $user_id;

					if ( ! isset( $out[ $doc_id ] ) ) {
						continue;
					}

					if ( ! isset( $current_versions[ $doc_id ] ) ) {
						$current_versions[ $doc_id ] = (string) ( get_post_meta( $doc_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION );
					}
					if ( ! $this->is_acknowledgement_version_valid( (string) ( $row['version'] ?? '' ), $current_versions[ $doc_id ] ) ) {
						continue;
					}

					// `Y-m-d H:i:s` strings sort as the times they name.
					$expires_at = isset( $row['expires_at'] ) ? (string) $row['expires_at'] : '';
					if ( '' !== $expires_at && ( null === $earliest_expiry || $expires_at < $earliest_expiry ) ) {
						$earliest_expiry = $expires_at;
					}

					if ( $sets_only ) {
						$out[ $doc_id ][ $user_id ] = true;
						continue;
					}

					$out[ $doc_id ][ $user_id ] = '' !== $expires_at ? $expires_at : null;
				}

				unset( $rows );
			} while ( $fetched >= $page_rows );
		}

		return $out;
	}

	/**
	 * Whether a reminder or escalation for this acknowledgement row is still owed.
	 *
	 * Expiry queries select rows by `expires_at` only, and every renewal INSERTs
	 * a new row, so a superseded row can stay in the window after the user has
	 * renewed. A reminder is owed only when the user still must acknowledge the
	 * document (an actionable document — published, in force, in effect —
	 * whose audience and view include them, and the `dpma_user_must_acknowledge`
	 * filter, e.g. an exemption; see user_must_acknowledge()) AND the row is the
	 * user's CURRENT acknowledgement. Callers judging many rows prime the posts
	 * (_prime_post_caches()) first.
	 *
	 * @param object $ack Acknowledgement row (needs id, document_id, user_id).
	 * @return bool
	 */
	public function is_reminder_owed( object $ack ): bool {
		$document_id = (int) $ack->document_id;
		$user_id     = (int) $ack->user_id;

		if ( ! $this->user_must_acknowledge( $document_id, $user_id ) ) {
			return false;
		}

		$current = $this->get_user_acknowledgement( $document_id, $user_id );

		// A cached row that carries no id (a partial record seeded into the cache)
		// cannot say whether it is THIS row, and comparing
		// its missing id to 0 would report the reminder as not owed. Treat it as a
		// cache miss and read the real row.
		if ( null !== $current && ! isset( $current->id ) ) {
			unset( $this->ack_cache[ $document_id . ':' . $user_id ] );
			$current = $this->get_user_acknowledgement( $document_id, $user_id );
		}

		return null !== $current && (int) $current->id === (int) $ack->id;
	}

	/**
	 * Whether a PRE-DUE ("expires in N days") reminder is still owed for this row.
	 *
	 * Adds the canonical version-validity rule to {@see is_reminder_owed()}: an
	 * acknowledgement invalidated by a version bump is already outstanding in the
	 * compliance reports, so telling the user it "will expire" is false. That user
	 * is chased by the overdue sweep instead
	 * ({@see get_version_invalidated_acknowledgements_page()}).
	 *
	 * @param object $ack Acknowledgement row (needs id, document_id, user_id, version).
	 * @return bool
	 */
	public function is_expiry_reminder_owed( object $ack ): bool {
		if ( ! $this->is_reminder_owed( $ack ) ) {
			return false;
		}

		// A partial row with no version cannot be judged: never drop the reminder.
		$ack_version = $ack->version ?? null;
		if ( null === $ack_version ) {
			return true;
		}

		// F-S16-05: the canonical reader, so a label-less document is at the legacy
		// fallback version here exactly as in has_valid_acknowledgement().
		$current_version = Meta_Fields::current_version( (int) $ack->document_id );

		return $this->is_acknowledgement_version_valid( (string) $ack_version, $current_version );
	}

	/**
	 * Get user's acknowledgement for a document
	 *
	 * @param int $document_id Document ID.
	 * @param int $user_id     User ID.
	 * @return object|null
	 */
	public function get_user_acknowledgement( int $document_id, int $user_id ): ?object {
		$cache_key = $document_id . ':' . $user_id;
		if ( array_key_exists( $cache_key, $this->ack_cache ) ) {
			return $this->ack_cache[ $cache_key ];
		}

		global $wpdb;

		// Table identifier bound via %i (WP 6.2+; plugin floor 6.7) — no
		// interpolation remains, so no InterpolatedNotPrepared suppression is needed.
		$result = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Latest row of the plugin-owned dpma_acknowledgements table for one document and user; no core API reads a custom table, and the request cache above ($this->ack_cache) is the cache, cleared by the writer.
			$wpdb->prepare(
				'SELECT * FROM %i
                WHERE document_id = %d AND user_id = %d
                ORDER BY acknowledged_at DESC, id DESC
                LIMIT 1',
				$this->table_name,
				$document_id,
				$user_id
			)
		);

		$this->ack_cache[ $cache_key ] = $result ?: null;
		return $this->ack_cache[ $cache_key ];
	}

	/**
	 * Check if acknowledged version is still valid given the trigger level setting.
	 *
	 * Public because this is the canonical version-validity predicate for the whole
	 * plugin: reporting paths that evaluate acknowledgement rows in bulk (see
	 * get_valid_ack_user_ids_by_doc(), which cannot call
	 * has_valid_acknowledgement() per row without reissuing a query each time) must
	 * consult this method rather than re-implement the semver/trigger-level rules.
	 * Two implementations of "is this ack valid" is the ACC-1 defect. Pure predicate,
	 * no side effects.
	 *
	 * @param string $ack_version     The version that was acknowledged.
	 * @param string $current_version The current document version.
	 * @return bool True if the acknowledgement is still valid.
	 */
	public function is_acknowledgement_version_valid( string $ack_version, string $current_version ): bool {
		// If versions match exactly, always valid
		if ( $ack_version === $current_version ) {
			return true;
		}

		$trigger_level = get_option( 'dpma_reack_trigger_level', 'major' );

		// Parse versions
		$ack_parts     = $this->parse_version( $ack_version );
		$current_parts = $this->parse_version( $current_version );

		// Determine what level of change occurred, most significant first. The
		// first level that differs decides: a current version LOWER at that level
		// (a rollback or restore) is an older version, so the acknowledgement of
		// the newer one stays valid, whatever the less significant levels read
		// (ack 2.0.0 against current 1.5.0 is not a minor bump).
		$change_level = null;
		foreach ( array( 'major', 'minor', 'patch' ) as $level ) {
			if ( $current_parts[ $level ] > $ack_parts[ $level ] ) {
				$change_level = $level;
				break;
			}
			if ( $current_parts[ $level ] < $ack_parts[ $level ] ) {
				return true;
			}
		}
		if ( null === $change_level ) {
			// Current version is the same - acknowledgement is valid.
			return true;
		}

		// Check if the change level meets the trigger threshold
		$levels           = array(
			'patch' => 1,
			'minor' => 2,
			'major' => 3,
		);
		$change_severity  = $levels[ $change_level ] ?? 0;
		$trigger_severity = $levels[ $trigger_level ] ?? 3;

		// If change severity is below trigger level, acknowledgement remains valid
		return $change_severity < $trigger_severity;
	}

	/**
	 * Parse version string into components.
	 *
	 * @param string $version Version string (e.g., "1.2.3" or "1.2").
	 * @return array{major: int, minor: int, patch: int}
	 */
	private function parse_version( string $version ): array {
		$parts = array_map( 'intval', explode( '.', $version ) );
		return array(
			'major' => $parts[0] ?? 1,
			'minor' => $parts[1] ?? 0,
			'patch' => $parts[2] ?? 0,
		);
	}

	/**
	 * Invalidate acknowledgements for major version change
	 *
	 * @param int    $document_id Document ID.
	 * @param string $new_version New version number.
	 */
	public function invalidate_acknowledgements( int $document_id, string $new_version ): void {
		// Anchor for "overdue since": the overdue sweep measures days from here for
		// rows that are version-invalid but whose date expiry has not yet passed.
		update_post_meta(
			$document_id,
			'dpma_ack_invalidated_at',
			array(
				'version' => $new_version,
				'at'      => current_time( 'mysql', true ),
			)
		);

		do_action( 'dpma_acknowledgements_invalidated', $document_id, $new_version );
	}

	/**
	 * Banner markup appended to the_content this request, keyed by document ID.
	 *
	 * @var array<int,string>
	 */
	private static array $appended_banner_html = array();

	/**
	 * Maybe show acknowledgement banner
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function maybe_show_ack_banner( $content = '' ): string {
		// F6-06 — untyped on purpose: this is a PUBLIC filter callback and the
		// argument list belongs to every caller of apply_filters(), not to core.
		// `the_content` is among the most re-applied filters in the wild, and a
		// caller passing one argument or a non-string produced an uncatchable
		// TypeError — a white screen attributed to this plugin. Coerce here; the
		// return type stays, because that we do control.
		$content = is_scalar( $content ) ? (string) $content : '';
		$document_cpt = Content_Keys::document();

		if ( ! is_singular( $document_cpt ) ) {
			return $content;
		}

		// F10-07 — only the document's own content. `the_content` is applied to
		// every excerpt builder, SEO description generator and nested query loop on
		// the page, and each would get a banner (duplicate ids, nonce markup in a
		// meta description) built from whatever post happens to be current. The
		// document template carries the same main-loop guard, and takes the banner
		// back out keyed by this ID.
		$post_id = (int) get_queried_object_id();
		if ( $post_id <= 0 || ! in_the_loop() || ! is_main_query() || (int) get_the_ID() !== $post_id ) {
			return $content;
		}

		if ( ! Feature_Flags::is_ack_system_enabled() ) {
			return $content;
		}

		$ack_required = get_post_meta( $post_id, 'dpma_ack_required', true );
		if ( ! $ack_required ) {
			return $content;
		}

		if ( ! is_user_logged_in() ) {
			return $content;
		}

		// F-S23-01 — a version preview shows the staged, unapproved body. The form
		// would record the live version, which is not what the viewer is reading, so
		// none is offered; the preview banner says so.
		if ( Document_Template::get_instance()->is_previewing( $post_id ) ) {
			return $content;
		}

		// F9 — never offer acknowledgement on a document the user cannot read
		// (future-effective date, audience/confidentiality gate). The ack banner
		// previously rendered — and recorded a valid ack — beside the "Access
		// Restricted" notice, polluting the evidence trail with acks for unread
		// content. F-S12-01 — the body predicate also holds the banner back on a
		// password-protected document until its password has been entered.
		if ( ! Content_Gate::may_render_body( $post_id ) ) {
			return $content;
		}

		$user_id = get_current_user_id();
		if ( ! $this->user_must_acknowledge( $post_id, $user_id ) ) {
			return $content;
		}

		$banner = $this->render_ack_banner( $post_id, $user_id );

		// F6-18 — record exactly what was appended.
		//
		// Document_Template has to lift the banner back out of $content so it
		// can place it after the status band, outside the body passes (which
		// would otherwise rewrite the <form> and <input>). It used to find it
		// by searching the filtered content for the literal string '<div class="dpma-ack-banner' — so a
		// document whose own body contained that text (a code sample, a support
		// article about this plugin, a pasted render) had everything from that
		// point truncated out of the body. And a class-name change here broke
		// the split with no error at all.
		//
		// Handing over the exact string makes the coupling explicit and exact
		// instead of textual and lucky.
		self::$appended_banner_html[ $post_id ] = $banner;

		return $content . $banner;
	}

	/**
	 * Take back the banner this request appended for a document, if any.
	 *
	 * Returns '' when no banner was appended. Reading it clears it, so a second
	 * caller cannot render the banner twice.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	public static function consume_appended_banner( int $post_id ): string {
		$banner = self::$appended_banner_html[ $post_id ] ?? '';
		unset( self::$appended_banner_html[ $post_id ] );

		return (string) $banner;
	}

	/**
	 * Render acknowledgement banner
	 *
	 * @param int $document_id Document ID.
	 * @param int $user_id     User ID.
	 * @return string
	 */
	private function render_ack_banner( int $document_id, int $user_id ): string {
		$has_valid   = $this->has_valid_acknowledgement( $document_id, $user_id );
		$version     = get_post_meta( $document_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION;
		$custom_text = get_post_meta( $document_id, 'dpma_ack_custom_text', true );
		$intro_text  = get_post_meta( $document_id, 'dpma_ack_intro_text', true );

		if ( $has_valid ) {
			$ack = $this->get_user_acknowledgement( $document_id, $user_id );
			// Both columns store UTC and are displayed as stored.
			$ack_date     = Clock::format_utc_for_site( (string) $ack->acknowledged_at );
			$expires_date = Clock::format_utc_for_site(
				(string) $ack->expires_at,
				(string) get_option( 'date_format' ),
				__( 'Never', 'dantian-policy-management' )
			);

			return sprintf(
				'<div class="dpma-ack-banner dpma-ack-confirmed" role="status">
                    <span class="dpma-ack-icon" aria-hidden="true">✓</span>
                    <div class="dpma-ack-content">
                        <strong>%s</strong>
                        <p>%s</p>
                        <p class="dpma-ack-expires">%s</p>
                    </div>
                </div>',
				esc_html__( 'Acknowledged', 'dantian-policy-management' ),
				sprintf(
					/* translators: 1: document version number, 2: date of acknowledgement */
					esc_html__( 'You acknowledged version %1$s on %2$s.', 'dantian-policy-management' ),
					// R6: state the version the user ACTUALLY acknowledged (from the ack
					// record), not the document's current version — otherwise, once the
					// document is bumped, this reports a false, audit-relevant claim.
					esc_html( ! empty( $ack->version ) ? $ack->version : $version ),
					esc_html( $ack_date )
				),
				sprintf(
					/* translators: %s: acknowledgement expiry date */
					esc_html__( 'Expires: %s', 'dantian-policy-management' ),
					esc_html( $expires_date )
				)
			);
		}

		// The form is on this page, so the entry will import the acknowledgement module
		// as soon as it runs. Enqueuing it here has WordPress modulepreload its static
		// graph with the page instead of after the entry evaluates; the already-
		// acknowledged banner above has no form and pays nothing.
		Plugin::enqueue_module( 'dpma-acknowledgement' );

		$nonce = wp_create_nonce( 'dpma_acknowledge' );

		// Use custom intro text if set, otherwise use default
		$intro_paragraph = ! empty( $intro_text )
			? $intro_text
			: sprintf(
				/* translators: %s: document version number */
				__( 'You are required to acknowledge that you have read and understood this document (version %s).', 'dantian-policy-management' ),
				$version
			);

		// Use custom checkbox text if set, otherwise use default
		$checkbox_text = ! empty( $custom_text )
			? $custom_text
			: __( 'I have read and understood this document', 'dantian-policy-management' );

		// If custom intro text is set (HTML), use div; otherwise use p tag for default plain text
		$intro_html = ! empty( $intro_text )
			? '<div class="dpma-ack-intro">' . wp_kses_post( $intro_paragraph ) . '</div>'
			: '<p>' . esc_html( $intro_paragraph ) . '</p>';

		// G7 — read-time capture. Free advertises capture state from its own
		// setting; the capture module activates on data-readtime-active="1". The
		// form carries both attributes as fixed, individually escaped values: the
		// flag, and the render-time token the handler bounds the reported dwell by
		// (F10-11 / P17-01), which is empty while capture is off.
		$capture = (bool) get_option( 'dpma_readtime_telemetry_enabled', false );
		$token   = $capture ? Readtime_Token::issue( $user_id, $document_id, (string) $version ) : '';

		// G8 — comprehension gate state. Advertised via data-attributes so
		// the frontend module can drop in a pre-ack quiz step without a
		// localized config bag.
		$compq_active = Comprehension::is_enabled_for_document( $document_id ) ? '1' : '0';
		$compq_show   = Comprehension::get_show_count( $document_id );

		// The quiz is fetched when the box is ticked. When that request fails the
		// script shows why and reveals this control to load it again; it stays
		// hidden otherwise. Rendered here so its label is translated server-side.
		$compq_retry = '1' === $compq_active
			? sprintf(
				// no-js-exempt: rendered hidden and revealed only by the module after its quiz request fails; without JavaScript the quiz is server-rendered into the form (render_no_js_quiz()) and there is no request to retry.
				'<button type="button" class="dpma-button dpma-button-secondary dpma-comprehension-retry" data-compq-retry hidden>%s</button>',
				esc_html__( 'Try again', 'dantian-policy-management' )
			)
			: '';

		// First-paint instruction explaining the confirmation gate. UX review
		// 2026-05-19 Pass 3 (finding 2E-008 / OOS-2E-001): a disabled button
		// alone leaves a first-time visitor unclear about the gate. The static
		// hint below labels the button via aria-describedby; the script hides it
		// and drops that reference while the button is enabled.
		$static_hint = __( 'Confirm you\'ve read this document to enable acknowledgement.', 'dantian-policy-management' );

		// A refusal the no-JS post queued for this user. Only a known key is
		// accepted, and the message printed is the server's own for that key.
		$notice      = Redirect_Notice::take( self::notice_screen( $document_id ) );
		$notice_key  = ( null !== $notice && array_key_exists( $notice['code'], self::refusal_messages() ) ) ? $notice['code'] : '';
		$notice_html = '';
		$described   = 'dpma-ack-static-hint';
		if ( '' !== $notice_key ) {
			$notice_html = sprintf(
				'<div class="dpma-inline-error" id="dpma-ack-notice" role="alert">%s</div>',
				esc_html( self::refusal_messages()[ $notice_key ] )
			);
			$described  .= ' dpma-ack-notice';
		}

		// S1-01 — the comprehension quiz without JavaScript: the issued question
		// set, its signed token and the answer controls, inside the form in a
		// <noscript>, so the post carries the same fields the script sends and the
		// one handler grades them. With the script on, <noscript> content is inert
		// text and the module issues its own quiz when the box is ticked.
		$compq_no_js = '1' === $compq_active
			? $this->render_no_js_quiz( $document_id, $user_id, (string) $version, $notice_key )
			: '';

		// F-S6-03 — the form works without JavaScript: it posts to admin-post.php
		// (handle_acknowledgement_post()), the button is rendered enabled, and the
		// checkbox's native `required` is the confirmation gate. The script still
		// takes the submit over and disables the button until its gates pass. A
		// comprehension quiz that could not be rendered above is refused by the
		// server without the script; say so up front.
		$needs_script = '1' === $compq_active && '' === $compq_no_js;
		$noscript     = $needs_script
			? sprintf(
				'<noscript><p class="dpma-ack-noscript">%s</p></noscript>',
				esc_html__( 'Acknowledging this document needs JavaScript. Please enable JavaScript in your browser and reload this page.', 'dantian-policy-management' )
			)
			: '';

		// GDPR Art.13 point-of-collection notice: the acknowledgement row records
		// the user and their role (and, unless IP capture is switched off, the
		// device IP) as compliance evidence, so the data subject must be told at the
		// moment they submit. The default wording is built from what is actually
		// collected — see build_privacy_notice_default(). Filterable so a site can
		// reword or suppress it (return '' to hide). Deep-audit PRIV-1.
		$privacy_notice_default = $this->build_privacy_notice_default(
			$document_id,
			$user_id,
			$capture,
			'1' === $compq_active
		);

		$privacy_notice = apply_filters(
			'dpma_acknowledgement_privacy_notice',
			$privacy_notice_default,
			$document_id
		);

		// R101-26 — reader arrived from a page gate's intercept: expose the
		// validated gated page so the script can offer a return link on success.
		$return_url   = '';
		$return_title = '';
		// An integer page ID; gate_return_target() validates it.
		$gate_page = Request::public_id( Page_Gating::RETURN_PARAM );
		if ( $gate_page > 0 ) {
			$target = Page_Gating::instance()->gate_return_target( $document_id, $gate_page );
			if ( $target ) {
				$return_url   = (string) $target['url'];
				$return_title = (string) $target['title'];
			}
		}

		return sprintf(
			'<div class="dpma-ack-banner dpma-ack-required" role="region" aria-labelledby="dpma-ack-heading" id="dpma-acknowledgement-section" data-return-url="%s" data-return-title="%s">
                <h3 id="dpma-ack-heading" class="dpma-ack-title">%s</h3>
                %s
                <form class="dpma-ack-form" method="post" action="%s" data-document-id="%d" data-readtime-active="%s" data-readtime-token="%s" data-compq-active="%s" data-compq-show="%d">
                    <input type="hidden" name="action" value="dpma_acknowledge">
                    <input type="hidden" name="nonce" value="%s">
                    <input type="hidden" name="document_id" value="%d">
                    %s
                    <label class="dpma-ack-checkbox">
                        <input type="checkbox" name="dpma_confirm" required>
                        <span>%s</span>
                    </label>
                    <p id="dpma-ack-static-hint" class="dpma-ack-static-hint" data-ack-static-hint>%s</p>
                    %s
                    <div class="dpma-ack-comprehension" data-comprehension-host role="group" hidden></div>
                    %s
                    <p class="dpma-ack-privacy-notice">%s</p>
                    %s
                    <div class="dpma-ack-actions">
                        <button type="submit" class="dpma-button dpma-button-primary" aria-describedby="%s">
                            %s
                        </button>
                    </div>
                </form>
            </div>',
			esc_url( $return_url ),
			esc_attr( $return_title ),
			esc_html__( 'Acknowledgement Required', 'dantian-policy-management' ),
			wp_kses_post( $intro_html ),
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( $document_id ),
			esc_attr( $capture ? '1' : '0' ),
			esc_attr( $token ),
			esc_attr( $compq_active ),
			esc_attr( (string) $compq_show ),
			esc_attr( $nonce ),
			esc_attr( $document_id ),
			wp_kses( $noscript, self::KSES_NOSCRIPT ),
			esc_html( $checkbox_text ),
			esc_html( $static_hint ),
			wp_kses( $compq_no_js, self::KSES_NO_JS_QUIZ ),
			wp_kses( $compq_retry, self::KSES_RETRY_BUTTON ),
			wp_kses_post( $privacy_notice . ( '' !== trim( (string) $privacy_notice ) ? $this->privacy_policy_link_html() : '' ) ),
			wp_kses( $notice_html, self::KSES_NOTICE ),
			esc_attr( $described ),
			esc_html__( 'Acknowledge', 'dantian-policy-management' )
		);
	}

	/**
	 * The comprehension quiz for a reader without JavaScript.
	 *
	 * Issues a quiz exactly as the REST route does (POST /comprehension-quiz):
	 * the attempt is refused while the reader is in cooldown, otherwise
	 * Comprehension::sample_quiz() picks the questions and
	 * Comprehension::mint_token() binds them to this user, document and version.
	 * The questions, the token and the answer controls are rendered in a
	 * <noscript> inside the acknowledgement form, named as the script posts them
	 * (`comprehension_token`, `comprehension_question_ids[]`,
	 * `comprehension_answers[<id>]` / `[<id>][]`), so handle_acknowledgement()
	 * verifies and grades the form post with the same code as the script's.
	 *
	 * The markup mirrors the module's quiz (renderComprehensionQuiz()) so the
	 * same stylesheet lays it out. No correct answer is ever printed.
	 *
	 * @param int    $document_id Document being acknowledged.
	 * @param int    $user_id     Acknowledging user.
	 * @param string $version     Document version the token is bound to.
	 * @param string $notice_key  Refusal key already shown above the form ('' for none).
	 * @return string Escaped markup, or '' when no quiz could be issued.
	 */
	private function render_no_js_quiz( int $document_id, int $user_id, string $version, string $notice_key ): string {
		if ( Comprehension::is_in_cooldown( $user_id, $document_id ) ) {
			// Nothing to answer until the cooldown ends. Say why, unless the
			// refusal notice above the form already does.
			if ( 'comprehension_cooldown' === $notice_key ) {
				return '<noscript></noscript>';
			}

			return sprintf(
				'<noscript><p class="dpma-comprehension-error">%s</p></noscript>',
				esc_html( self::refusal_messages()['comprehension_cooldown'] )
			);
		}

		$sample = Comprehension::sample_quiz( $document_id, $user_id, $version );
		if ( empty( $sample['quiz'] ) ) {
			return '';
		}

		$token = Comprehension::mint_token( $user_id, $document_id, $version, $sample['question_ids'] );

		$html  = '<noscript><div class="dpma-ack-comprehension" role="group" aria-labelledby="dpma-cq-nojs-heading">';
		$html .= sprintf(
			'<h4 class="dpma-comprehension-heading" id="dpma-cq-nojs-heading">%s</h4>',
			esc_html__( 'Quick comprehension check', 'dantian-policy-management' )
		);
		$html .= sprintf(
			'<p class="dpma-comprehension-intro">%s</p>',
			esc_html__( 'Answer every question before you acknowledge; your answers are checked when you submit.', 'dantian-policy-management' )
		);
		$html .= sprintf(
			'<input type="hidden" name="comprehension_token" value="%s">',
			esc_attr( $token )
		);

		foreach ( $sample['quiz'] as $index => $question ) {
			$qid      = (string) $question['id'];
			$is_multi = Comprehension::TYPE_MULTI === ( $question['type'] ?? Comprehension::TYPE_SINGLE );
			$label_id = 'dpma-cq-nojs-h-' . $qid;

			$html .= sprintf(
				'<input type="hidden" name="comprehension_question_ids[]" value="%s">',
				esc_attr( $qid )
			);
			$hint_id = 'dpma-cq-nojs-hint-' . $qid;

			// A multi-answer group is described by its instruction, so a
			// screen-reader user who tabs into the checkboxes hears it.
			$html .= sprintf(
				'<div class="dpma-comprehension-question" role="%s" aria-labelledby="%s"%s>',
				esc_attr( $is_multi ? 'group' : 'radiogroup' ),
				esc_attr( $label_id ),
				$is_multi ? ' aria-describedby="' . esc_attr( $hint_id ) . '"' : ''
			);
			$html .= sprintf(
				'<p class="dpma-comprehension-question-text" id="%s">%s</p>',
				esc_attr( $label_id ),
				esc_html( number_format_i18n( (int) $index + 1 ) . '. ' . (string) $question['question'] )
			);
			if ( $is_multi ) {
				$html .= sprintf(
					'<p class="dpma-comprehension-multi-hint" id="%s">%s</p>',
					esc_attr( $hint_id ),
					esc_html__( 'Select all correct answers.', 'dantian-policy-management' )
				);
			}

			$name = 'comprehension_answers[' . $qid . ']' . ( $is_multi ? '[]' : '' );
			foreach ( (array) $question['options'] as $option_index => $option ) {
				$html .= sprintf(
					'<label class="dpma-comprehension-option"><input type="%s" name="%s" value="%d"%s><span class="dpma-comprehension-option-text">%s</span></label>',
					esc_attr( $is_multi ? 'checkbox' : 'radio' ),
					esc_attr( $name ),
					(int) $option_index,
					// One choice of a single-answer question is required, as the
					// script requires before it enables the button. A multi-answer
					// question has no native "at least one", and is graded wrong
					// when none is picked.
					$is_multi ? '' : ' required',
					esc_html( (string) $option )
				);
			}

			$html .= '</div>';
		}

		return $html . '</div></noscript>';
	}

	/**
	 * Whether this acknowledgement records the user's device IP address.
	 *
	 * Privacy F-H2 — IP storage on acknowledgements is the most regulated field on
	 * the row. It is OFF until an administrator turns it on (the Activator seeds
	 * the option false, PV-F-S18-01, and a never-saved option reads false too).
	 * It can be changed site-wide
	 * via the `dpma_record_ack_ip` filter or the `dpma_record_ack_ip` option
	 * (Settings → Access & Privacy → Record IP Address with Acknowledgements).
	 *
	 * This is the single place that decision is made: the insert in
	 * record_acknowledgement() and the point-of-collection privacy notice both
	 * call it, so the notice can never claim a capture that does not happen (or
	 * omit one that does).
	 *
	 * @param int $document_id Document ID.
	 * @param int $user_id     User ID.
	 * @return bool True when the IP address is recorded with the acknowledgement.
	 */
	private function records_ack_ip( int $document_id, int $user_id ): bool {
		return (bool) apply_filters(
			'dpma_record_ack_ip',
			(bool) get_option( 'dpma_record_ack_ip', false ),
			$document_id,
			$user_id
		);
	}

	/**
	 * Build the default point-of-collection privacy notice for the ack form.
	 *
	 * Names only what is actually collected: the device IP is mentioned only when
	 * records_ack_ip() is true, and the read-time sentence is appended only when
	 * read-time capture is active (PRIVF-01 — an unconditional sentence would be
	 * its own inaccuracy, since the setting is off by default). The result is then
	 * passed through the `dpma_acknowledgement_privacy_notice` filter by the caller.
	 *
	 * @param int  $document_id          Document ID.
	 * @param int  $user_id              User ID.
	 * @param bool $readtime_active      Whether read-time capture is active on this form.
	 * @param bool $comprehension_active Whether the comprehension quiz gates this acknowledgement.
	 * @return string Plain-text notice (escaped by the caller at output).
	 */
	private function build_privacy_notice_default( int $document_id, int $user_id, bool $readtime_active, bool $comprehension_active = false ): string {
		if ( $this->records_ack_ip( $document_id, $user_id ) ) {
			$notice = __( 'When you acknowledge, your user account, your role, and your device IP address are recorded with the document version and date, and retained as compliance evidence.', 'dantian-policy-management' );
		} else {
			$notice = __( 'When you acknowledge, your user account and your role are recorded with the document version and date, and retained as compliance evidence.', 'dantian-policy-management' );
		}

		// PV-F-S20-01 — Art. 13(2)(a): how long the record is kept. States the criterion
		// the site actually applies (Cron::retention_days(), the same window the
		// registry's retention phrase reads), never a period of its own: with no
		// window set the record is kept as long as the site keeps its compliance records.
		$retention_days = Cron::retention_days( 'dpma_ack_retention_days' );
		if ( $retention_days > 0 ) {
			$notice .= ' ' . sprintf(
				/* translators: %s: number of days, formatted for the site locale. */
				_n( 'Earlier acknowledgements you have since renewed are deleted after %s day; your most recent acknowledgement of each document is kept.', 'Earlier acknowledgements you have since renewed are deleted after %s days; your most recent acknowledgement of each document is kept.', $retention_days, 'dantian-policy-management' ),
				number_format_i18n( $retention_days )
			);
		} else {
			$notice .= ' ' . __( 'It is kept for as long as this site keeps its compliance records.', 'dantian-policy-management' );
		}

		// PRIVF-01 — read-time capture is behavioural monitoring of the reader, and
		// Art. 13 requires the subject be informed BEFORE collection, so the sentence
		// is appended here, at the point of collection.
		if ( $readtime_active ) {
			$notice .= ' ' . __( 'While you have this document open, the time you spend on it and how many of its content blocks you pause on are also recorded against your acknowledgement.', 'dantian-policy-management' );
		}

		// PRIV-21 — the comprehension gate stores the questions put to the user,
		// their answers and the score on the same row. The notice is keyed off the
		// same predicate that turns the quiz on, so it names this collection exactly
		// when it happens.
		if ( $comprehension_active ) {
			$notice .= ' ' . __( 'The comprehension questions you are asked, your answers and your score are also recorded with your acknowledgement.', 'dantian-policy-management' );

			// PV-F-S20-02 — a failed attempt is written to the person's account before any
			// acknowledgement exists (Comprehension::record_failed_attempt()), so it is named too.
			$notice .= ' ' . __( 'If you do not pass, the number of attempts and any waiting period before you can try again are kept against your account until that waiting period ends.', 'dantian-policy-management' );
		}

		return $notice;
	}

	/**
	 * The "read the full privacy policy" pointer printed after the point-of-collection notice.
	 *
	 * Built at the render site rather than inside build_privacy_notice_default(), so the
	 * filterable notice stays plain text and a site that suppresses it (returns '') gets no
	 * orphaned link. Empty when the site has not set a privacy policy page (PV-F-S20-01).
	 *
	 * @return string HTML, already escaped; '' when there is no policy page.
	 */
	private function privacy_policy_link_html(): string {
		$url = get_privacy_policy_url();
		if ( '' === $url ) {
			return '';
		}

		// F-S16-07: one sentence for the translator, the link inside it; the
		// translation may carry only the anchor and its href.
		return ' ' . wp_kses(
			sprintf(
				/* translators: %s: URL of the site's privacy policy page. */
				__( 'Read the full <a href="%s">privacy policy</a>.', 'dantian-policy-management' ),
				esc_url( $url )
			),
			array( 'a' => array( 'href' => true ) )
		);
	}

	/**
	 * Return the published document IDs that require acknowledgement (OOS-PERF-2).
	 *
	 * This is the bounded "ack-required universe" — bounded by admin curation
	 * (the `dpma_ack_required` meta is set per document), not by total document
	 * count. The set is fetched once and cached in a transient (+ a request-level
	 * memo), then reused by every outstanding/cron/KPI path via `post__in`, so the
	 * unbounded meta scan no longer runs on each request and no row ceiling is
	 * needed (a ceiling could silently drop required acknowledgements). The cache
	 * is invalidated on any document save/trash/delete — see the constructor.
	 *
	 * Status filtering (active vs retired) is intentionally NOT applied here:
	 * callers that need it add `Document_Status::active_meta_query()` to their own
	 * `post__in` query, matching their prior behaviour exactly.
	 *
	 * @return int[] Published, ack-required document IDs.
	 */
	public function get_ack_required_document_ids(): array {
		if ( null !== $this->ack_required_ids ) {
			return $this->ack_required_ids;
		}

		$cached = get_transient( self::ACK_REQUIRED_IDS_TRANSIENT );
		if ( is_array( $cached ) ) {
			$this->ack_required_ids = $cached;
			return $cached;
		}

		$document_cpt = Content_Keys::document();

		// Unbounded fetch is intentional and safe here: it runs once per cache
		// period (not per request), and the result set is bounded by admin
		// curation of the ack-required flag. This IS the OOS-PERF-2 fix that
		// replaces the per-request unbounded scan / 500-row ceiling.
		$ids = get_posts(
			array(
				'post_type'      => $document_cpt,
				'dpma_apply_visibility' => false, // System query: acknowledgement obligations follow the audience, not listing visibility.
				'post_status'    => 'publish',
				'posts_per_page' => -1, // Fetched once then cached in a transient; bounded by ack-required curation (OOS-PERF-2).
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Indexed meta key; runs once per cache period, not per request.
					array(
						'key'     => 'dpma_ack_required',
						'value'   => '1',
						'compare' => '=',
					),
				),
			)
		);

		$ids = array_map( 'intval', (array) $ids );
		set_transient( self::ACK_REQUIRED_IDS_TRANSIENT, $ids, DAY_IN_SECONDS );
		$this->ack_required_ids = $ids;

		return $ids;
	}

	/**
	 * Flush the cached ack-required document-ID universe (OOS-PERF-2).
	 *
	 * Hooked on save_post / deleted_post / trashed_post / untrashed_post, which fire
	 * for EVERY post type. Only a document can enter or leave the ack-required
	 * universe (the toggle itself is caught by the meta-key-filtered hooks below),
	 * so a post of any other type — a page, a menu item, an attachment, a revision —
	 * leaves the cache alone (PF-F21-6). The type comes from the post object core
	 * hands over (deleted_post fires after the row is gone) or, for the hooks that
	 * pass only an ID, from get_post_type(); a post whose type cannot be resolved
	 * drops the cache, the safe side. Called with no post at all, it drops
	 * unconditionally, as it always did.
	 *
	 * @param int   $post_id Post ID (0 = unknown).
	 * @param mixed $post    Post object, when the hook supplies one.
	 * @return void
	 */
	public function flush_ack_required_ids_cache( $post_id = 0, $post = null ): void {
		if ( (int) $post_id > 0 ) {
			$type = $post instanceof \WP_Post ? $post->post_type : get_post_type( (int) $post_id );
			if ( is_string( $type ) && Content_Keys::document() !== $type ) {
				return;
			}
			// Opening Add New saves an auto-draft, which has never been published and
			// so is in no `post_status => publish` set; dropping here emptied the cache
			// and moved the KPI generation on every visit (wpgate 2026-11-09 W-2).
			$status = $post instanceof \WP_Post ? $post->post_status : get_post_status( (int) $post_id );
			if ( 'auto-draft' === $status ) {
				return;
			}
		}

		$this->drop_ack_required_ids_cache();
	}

	/**
	 * Drop the cached ID set and the request memo, and mark the overview rows
	 * built from it stale.
	 *
	 * @return void
	 */
	private function drop_ack_required_ids_cache(): void {
		$this->ack_required_ids = null;
		delete_transient( self::ACK_REQUIRED_IDS_TRANSIENT );
		// The Acknowledgements screen's summary rows are built from this set and
		// carry document titles. They are stale-while-revalidate (D-2, P-6): a
		// document change moves the generation, so the tab shows the previous rows
		// with their as-of stamp and one background refresh rebuilds them, instead
		// of the next view rebuilding inline (F-S26-04). An erasure still deletes
		// them outright (drop_kpi_caches()).
		self::bump_kpi_generation();
	}

	/**
	 * Flush the ack-required cache only when the dpma_ack_required meta changes.
	 *
	 * Hooked on added/updated/deleted_post_meta — guards on the meta key so a
	 * site-wide meta write does not needlessly drop the transient.
	 *
	 * @param int    $meta_id   Meta row ID (unused).
	 * @param int    $object_id Post ID (unused).
	 * @param string $meta_key  Meta key being written.
	 * @return void
	 */
	public function flush_ack_required_ids_cache_on_meta( $meta_id, $object_id, $meta_key ): void {
		if ( 'dpma_ack_required' === $meta_key ) {
			$this->drop_ack_required_ids_cache();
		}
	}

	/**
	 * Mark the paged reports' cached sets stale (F-S13-03).
	 *
	 * For an input to those sets that is not a KPI input. A KPI generation move
	 * marks them as well ({@see Kpi_Invalidation::flush()}). The token is written
	 * once per request, like the generation.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function invalidate_report_sets(): void {
		Kpi_Invalidation::mark_report_sets();
	}

	/**
	 * A document's predicate or gate meta, or a user list's members, changed.
	 *
	 * Hooked on added/updated/deleted_post_meta. A meta write that names no single
	 * object (a delete_metadata() across every object) marks the sets as well.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $meta_id   Meta row ID or IDs (unused).
	 * @param mixed  $object_id Post ID.
	 * @param string $meta_key  Meta key being written.
	 * @return void
	 */
	public function invalidate_report_sets_on_post_meta( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );
		if ( User_List::META_MEMBERS === $meta_key ) {
			self::invalidate_report_sets();
			return;
		}
		if ( ! in_array( $meta_key, self::REPORT_SET_DOCUMENT_META_KEYS, true ) ) {
			return;
		}
		$object_id = (int) $object_id;
		if ( $object_id <= 0 || Content_Keys::document() === get_post_type( $object_id ) ) {
			self::invalidate_report_sets();
		}
	}

	/**
	 * A user's capabilities changed (WP_User::add_cap(), remove_cap(), set_role()
	 * and the role methods all write this meta). Who may view a document is part
	 * of the required set.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $meta_id   Meta row ID or IDs (unused).
	 * @param mixed  $object_id User ID (unused).
	 * @param string $meta_key  Meta key being written.
	 * @return void
	 */
	public function invalidate_report_sets_on_user_meta( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id, $object_id );
		global $wpdb;
		if ( $wpdb->get_blog_prefix() . 'capabilities' === $meta_key ) {
			self::invalidate_report_sets();
		}
	}

	/**
	 * An option the report sets depend on changed: see REPORT_SET_OPTIONS, plus
	 * the role definitions, which hold each role's capabilities.
	 *
	 * Hooked on added_option, updated_option and deleted_option, which fire for
	 * every option. Only a name comparison runs for the others.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $option Option name.
	 * @return void
	 */
	public function invalidate_report_sets_on_option( $option ): void {
		global $wpdb;
		$option = (string) $option;
		if ( in_array( $option, self::REPORT_SET_OPTIONS, true ) || $wpdb->get_blog_prefix() . 'user_roles' === $option ) {
			self::invalidate_report_sets();
		}
	}

	/**
	 * A document's terms changed (its audience terms among them), or a save
	 * finished writing the meta and terms that come after save_post.
	 *
	 * Hooked on set_object_terms, deleted_term_relationships and
	 * wp_after_insert_post. The first argument of each is the object ID.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $object_id Post ID.
	 * @return void
	 */
	public function invalidate_report_sets_on_post( $object_id ): void {
		if ( Content_Keys::document() === get_post_type( (int) $object_id ) ) {
			self::invalidate_report_sets();
		}
	}

	/**
	 * A user list was saved, trashed, restored or deleted. Only a published list
	 * adds people to an audience, so its status is an input to the sets.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    Post object when the hook supplies one (deleted_post
	 *                       fires after the row is gone), otherwise unused.
	 * @return void
	 */
	public function invalidate_report_sets_on_user_list( $post_id, $post = null ): void {
		$type = $post instanceof \WP_Post ? $post->post_type : get_post_type( (int) $post_id );
		if ( User_List::CPT === $type ) {
			self::invalidate_report_sets();
		}
	}

	/**
	 * A user's display name changed. The policy report orders its users by it.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $user_id       User ID.
	 * @param mixed $old_user_data The user as it was before the update.
	 * @return void
	 */
	public function invalidate_report_sets_on_profile_update( $user_id, $old_user_data = null ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! is_object( $old_user_data ) || ! isset( $old_user_data->display_name ) || $user->display_name !== $old_user_data->display_name ) {
			self::invalidate_report_sets();
		}
	}

	/**
	 * Bounded summary of a user's outstanding acknowledgements.
	 *
	 * The counts-plus-top-N read of a user's outstanding acknowledgements: the
	 * ack-required universe, the user_must_acknowledge() test and the
	 * has_valid_acknowledgement() predicate, without hydrating a WP_Post it is
	 * not going to render.
	 *
	 * PERF-F14 (perf audit 2026-08-12). The hub obligation band used to read a
	 * whole-list enumeration on every logged-in hub render to display at most
	 * five rows. That enumeration's posts_per_page was
	 * count( $ack_required_ids ), so it materialised the entire ack-required
	 * library as full WP_Post objects, primes their term caches, and calls
	 * get_permalink() + get_document_campaign_names() for every outstanding
	 * item. Query count stayed flat at ~6 — which is why a query-count guard
	 * passed it — while memory tracked the size of the ack-required universe
	 * rather than the size of the result: 252 KB returning 1 row vs 263 KB
	 * returning 3, measured on the dev site at 12 ack-required documents
	 * (~21 KB per ack-required document). On a compliance product
	 * "ack-required" is most of the library, so that is O(library) on the page
	 * every member lands on, paid on server render time (LCP/TTFB) and paid
	 * concurrently at shift-change peaks.
	 *
	 * What this method does differently:
	 *
	 * - It classifies the cached ack-required universe as it stands: ids only,
	 *   no candidate query on top of it, no object-term cache priming (the
	 *   dominant term in the memory figure above). user_must_acknowledge()
	 *   re-tests each document's status, type and effective date, so the universe
	 *   needs no second narrowing (F-S26-01, S34-05).
	 * - Classification runs over IDs against caches primed for the whole batch
	 *   before the loop ({@see prime_obligation_batch()}): the post rows the
	 *   actionable check reads, the predicate's meta, the role terms, the
	 *   target lists' members and the user's ack rows, one query each.
	 * - Only the $limit documents actually rendered are described, from the post
	 *   rows that prime already cached, so get_permalink() is paid ≤ $limit times
	 *   instead of once per outstanding item and no further query is run.
	 * - Campaign names are not resolved at all. The band does not render them,
	 *   and get_document_campaign_names() reads the object-term cache that
	 *   the batch prime deliberately does not fill — so asking for them
	 *   here would reintroduce a per-document term query.
	 *
	 * NOT cached, deliberately. The obvious transient key
	 * (Shortcodes::get_hub_cache_version()) bumps on document save but not on
	 * acknowledgement recording, so a cached summary would keep telling a
	 * member they still owe a document they just acknowledged — trading a
	 * measured performance cost for a visible compliance-state lie on the
	 * flagship page. There is no per-user ack generation counter to key on
	 * today; adding one is the prerequisite, not this method.
	 *
	 * The REST "my outstanding" route reads only the first three items and the
	 * total, so it calls this method with a limit of 3 (PF-F21-4); its "next"
	 * documents are therefore overdue-first.
	 *
	 * @param int $user_id User ID.
	 * @param int $limit   Maximum number of items to hydrate and return.
	 * @return array{total:int,overdue:int,items:object[]} Counts over the whole
	 *                                                     outstanding set; items
	 *                                                     bounded to $limit,
	 *                                                     overdue first.
	 */
	public function get_outstanding_summary_for_user( int $user_id, int $limit = 5 ): array {
		$empty = array(
			'total'   => 0,
			'overdue' => 0,
			'items'   => array(),
		);

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return $empty;
		}

		if ( empty( (array) $user->roles ) ) {
			return $empty;
		}

		// The cached, un-ceilinged ack-required universe (OOS-PERF-2) — not a
		// second definition of "ack-required".
		$ack_required_ids = $this->get_ack_required_document_ids();
		if ( empty( $ack_required_ids ) ) {
			return $empty;
		}

		// The universe is already the published, ack-required documents, newest first,
		// and user_must_acknowledge() below re-tests each one (published, a document,
		// active, in force) before it counts: a document the cached universe still
		// names after it left that state is refused there, and a deleted one has no
		// post row. So there is no second query to narrow it, and a retired document
		// reaching the loop is kept out of the total and the items by the predicate
		// alone (S42-02).
		$candidate_ids = array_map( 'intval', $ack_required_ids );

		// F-S26-01 — the universe is ids only, which loads no post row, and the
		// predicate reads each document's post, meta, role terms, list members and ack
		// row: prime all of them for the batch before the loop. This also fills the
		// post cache the rendered items are read from below.
		$this->prime_obligation_batch( $candidate_ids, $user_id );

		$overdue_ids = array();
		$pending_ids = array();

		foreach ( $candidate_ids as $document_id ) {
			// The canonical predicate: audience (roles ∪ saved-selector lists, G15)
			// and the `dpma_user_must_acknowledge` filter, so an excused user is not
			// counted (F10-03).
			if ( ! $this->user_must_acknowledge( $document_id, $user_id ) ) {
				continue;
			}

			if ( $this->has_valid_acknowledgement( $document_id, $user_id ) ) {
				continue;
			}

			// Overdue classification is byte-for-byte the rule
			// Shortcodes_Approvals_Trait::render_compliance_progress() applies:
			// a (now-invalid) record exists and its expires_at has passed.
			// Reads the cache prewarmed above, so it costs no query.
			$record = $this->get_user_acknowledgement( $document_id, $user_id );
			if ( $record && self::is_record_expired( $record ) ) {
				$overdue_ids[] = $document_id;
			} else {
				$pending_ids[] = $document_id;
			}
		}

		$total = count( $overdue_ids ) + count( $pending_ids );
		if ( 0 === $total ) {
			return $empty;
		}

		// Overdue first (most urgent), then pending — the band's existing order.
		$ordered = array_merge( $overdue_ids, $pending_ids );
		$top_ids = array_slice( $ordered, 0, max( 0, $limit ) );

		$items = array();
		if ( ! empty( $top_ids ) ) {
			$overdue_lookup = array_flip( $overdue_ids );

			foreach ( $top_ids as $document_id ) {
				// A row the batch prime above filled (and is_actionable() just read), so
				// this costs no query; a document deleted mid-request is not listed.
				$document = get_post( $document_id );
				if ( ! $document instanceof \WP_Post ) {
					continue;
				}

				$items[] = (object) array(
					'document_id'    => (int) $document->ID,
					'document_title' => $document->post_title,
					'document_url'   => get_permalink( $document->ID ),
					'overdue'        => isset( $overdue_lookup[ (int) $document->ID ] ),
				);
			}
		}

		return array(
			'total'   => $total,
			'overdue' => count( $overdue_ids ),
			'items'   => $items,
		);
	}

	/**
	 * The current generation of the whole-library aggregates.
	 *
	 * Read BEFORE a build and stamped on what it produces, so a write that lands
	 * mid-build leaves the result stale rather than passing it off as current.
	 * A change this request marked but has not written yet is written first, so
	 * the request that made a change never reads the generation from before it.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function kpi_generation(): string {
		self::flush_kpi_invalidation();
		return (string) get_option( self::KPI_GENERATION_OPTION, '' );
	}

	/**
	 * Mark every whole-library aggregate stale, deleting none of them.
	 *
	 * Called on each acknowledgement and on every other change to who is
	 * outstanding. A random token, not a counter: two writers cannot land on the
	 * same value, which would let a reader that built between them pass as
	 * current. One write to an option row, however many aggregates there are.
	 *
	 * F-S41-01 — the mark is written once per request, at the end of it
	 * (flush_kpi_invalidation()): an import, a bulk role change or a governance
	 * drain marks the figures stale once per user or document, and one write
	 * moves the generation exactly as far as the many did. Every reader flushes
	 * first, so nothing in this request can read the generation from before.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function bump_kpi_generation(): void {
		Kpi_Invalidation::mark_generation();
	}

	/**
	 * Mark a small cached count wrong; it is deleted once, with the generation.
	 *
	 * For the count badges that are deleted on a change rather than served stale
	 * (the pending-version and expiring-acknowledgement counts). Their readers
	 * call flush_kpi_invalidation() before get_transient(), so a count deleted
	 * late is never read in the request that changed it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $transient Transient name.
	 * @return void
	 */
	public static function invalidate_kpi_count( string $transient ): void {
		Kpi_Invalidation::mark_count( $transient );
	}

	/**
	 * Write what this request marked: the generation once, each count once.
	 *
	 * Runs at shutdown (as the last callback), and wherever the generation or a
	 * count is read, so a reader never sees the value from before a change. Does
	 * nothing when no change is pending.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function flush_kpi_invalidation(): void {
		Kpi_Invalidation::flush();
	}

	/**
	 * Drop the three aggregates outright, for a change a stale copy must not
	 * outlive (an erasure: the KPI payload lists acknowledgement rows with their
	 * user IDs).
	 *
	 * Immediate, not deferred: the drop and the generation move are written now.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function drop_kpi_caches(): void {
		delete_transient( self::OVERVIEW_KPI_CACHE_KEY );
		delete_transient( self::OVERVIEW_ROWS_CACHE_KEY );
		delete_transient( self::OUTSTANDING_COUNT_CACHE_KEY );
		// A build that began before the drop must not be served as current after
		// it: the generation moves now, with anything else this request marked.
		Kpi_Invalidation::move_generation_now();
	}

	/**
	 * Read a whole-library aggregate, stale or not.
	 *
	 * Null is a miss (nothing stored, or a value in the shape written before this
	 * existed): the caller builds inline. Otherwise the stored value is returned
	 * whatever its generation; one built under an older generation is flagged
	 * stale and ONE refresh event for that key is queued (wp_next_scheduled() de-duplicates),
	 * so a write costs readers the old figure with its as-of time, not a rebuild
	 * on their request. The transient's own lifetime still bounds the staleness,
	 * and is all that does when WP-Cron is disabled.
	 *
	 * With `$soft_ttl`, a value that is current by generation but older than it
	 * (time changes the figures with no write to announce it) is returned as it is
	 * and the same one refresh is queued; `stale` still means "an older generation"
	 * only, so no caller prints an as-of line for a merely aged copy.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key      Transient key.
	 * @param int    $soft_ttl Seconds a current-generation value is trusted; 0 for no age check.
	 * @return array{value: mixed, generated_at: int, stale: bool}|null
	 */
	public static function kpi_cache_read( string $key, int $soft_ttl = 0 ): ?array {
		$entry = get_transient( $key );
		if ( ! is_array( $entry ) || ! array_key_exists( 'value', $entry ) || ! isset( $entry['generation'], $entry['generated_at'] ) ) {
			return null;
		}

		$stale = (string) $entry['generation'] !== self::kpi_generation();
		if ( $stale || ( $soft_ttl > 0 && ( time() - (int) $entry['generated_at'] ) > $soft_ttl ) ) {
			self::schedule_kpi_refresh( $key );
		}

		return array(
			'value'        => $entry['value'],
			'generated_at' => (int) $entry['generated_at'],
			'stale'        => $stale,
		);
	}

	/**
	 * The stored form of a whole-library aggregate: the value with the generation
	 * it was built under and when. The caller passes it to set_transient() under
	 * its own constant key, so each write site stays visible to the privacy
	 * inventory.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed  $value      The built value.
	 * @param string $generation {@see kpi_generation()} as read before the build.
	 * @return array{value: mixed, generation: string, generated_at: int}
	 */
	public static function kpi_cache_entry( $value, string $generation ): array {
		return array(
			'value'        => $value,
			'generation'   => $generation,
			'generated_at' => time(),
		);
	}

	/**
	 * Queue the background refresh of one stale aggregate, unless it is queued.
	 *
	 * The event names the aggregate that was read, so the refresh rebuilds what
	 * is wanted instead of all three ({@see Cron::refresh_kpi_caches()}).
	 *
	 * @since 1.0.0
	 *
	 * @param string $key Transient key of the aggregate read; empty queues the event
	 *                    that rebuilds all three.
	 * @return void
	 */
	public static function schedule_kpi_refresh( string $key = '' ): void {
		$args = '' === $key ? array() : array( $key );
		if ( false === wp_next_scheduled( self::KPI_REFRESH_HOOK, $args ) ) {
			wp_schedule_single_event( time(), self::KPI_REFRESH_HOOK, $args );
		}
	}

	/**
	 * A paged report's set: the stored copy while it is still exact, otherwise
	 * built now and stored (F-S13-03).
	 *
	 * The Outstanding Users, Policy and Campaign reports page over a set built
	 * from the whole library or a whole audience. Paging used to rebuild that set
	 * on every click. A stored copy is served only while all of these hold, so it
	 * never differs from a fresh build:
	 *
	 * - the stamp ({@see report_set_generation()}) is the one read before the
	 *   copy was built. Every input to the sets moves it: the KPI generation moves
	 *   with acknowledgements, invalidations, audience, role and user changes,
	 *   document saves, the ack-required flag, campaign membership and erasure;
	 *   the report-set token moves with the inputs only these sets read (the
	 *   invalidate_report_sets_on_* callbacks: document predicate and gate meta,
	 *   document terms, user lists, capabilities, display names and the options
	 *   in REPORT_SET_OPTIONS);
	 * - the caller's fingerprint of what it read outside the build is unchanged;
	 * - no valid acknowledgement the set relied on has expired since;
	 * - the site day has not turned. An effective date or an excusal's dates are
	 *   site days, so a document or an excusal can start or end at midnight with
	 *   no write.
	 *
	 * The set is the same for every viewer: it holds no visibility decision for
	 * the person viewing the report. A copy is kept at most REPORT_SET_TTL.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $name        Report-set name, appended to REPORT_SET_PREFIX (e.g. `policy_12`).
	 * @param string   $fingerprint What the caller read outside the build that the set depends on ('' for nothing).
	 * @param callable $build       (): array{value: mixed, expires: string|null}. `expires` is the earliest
	 *                              `expires_at` (UTC) among the valid acknowledgements the build read.
	 * @return mixed The set.
	 */
	public static function report_set( string $name, string $fingerprint, callable $build ) {
		$key        = self::REPORT_SET_PREFIX . $name;
		$generation = self::report_set_generation();
		$entry      = get_transient( $key );
		if (
			is_array( $entry )
			&& array_key_exists( 'value', $entry )
			&& isset( $entry['generation'], $entry['fingerprint'], $entry['valid_until'] )
			&& $generation === $entry['generation']
			&& $fingerprint === $entry['fingerprint']
			&& time() <= (int) $entry['valid_until']
		) {
			return $entry['value'];
		}

		// Read before the build, like the token: a build that runs past midnight
		// is stored already out of date, never trusted for the next day.
		$valid_until = Clock::local_wall_time_ts( 'tomorrow' ) - 1;
		$built       = $build();
		$value       = $built['value'] ?? null;
		$expires     = isset( $built['expires'] ) ? Clock::parse_utc( (string) $built['expires'] ) : null;
		if ( null !== $expires ) {
			// A pair is valid through the second it expires (expiry_cutoff_sql()).
			$valid_until = min( $valid_until, $expires->getTimestamp() );
		}

		$ttl = min( self::REPORT_SET_TTL, $valid_until - time() + 1 );
		if ( $ttl > 0 ) {
			set_transient(
				self::REPORT_SET_PREFIX . $name,
				array(
					'value'       => $value,
					'generation'  => $generation,
					'fingerprint' => $fingerprint,
					'valid_until' => $valid_until,
				),
				$ttl
			);
			self::index_report_set( $key );
		}

		return $value;
	}

	/**
	 * The stamp the cached report sets carry: the KPI generation and the
	 * report-set token.
	 *
	 * The generation moves with every KPI input; the token with the inputs only
	 * these sets read. A change this request marked is written first
	 * ({@see kpi_generation()}), so the request that made a change never reads a
	 * stamp from before it. A missing token is replaced with a new one, which no
	 * stored set carries.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function report_set_generation(): string {
		$generation = self::kpi_generation();
		$token      = get_transient( self::REPORT_SET_GENERATION_KEY );
		if ( ! is_string( $token ) || '' === $token ) {
			$token = self::rotate_report_set_generation();
		}

		return $generation . ':' . $token;
	}

	/**
	 * Move the report-set token: every stored set stops matching it.
	 *
	 * Called by Kpi_Invalidation::flush() when this request marked the sets. Use
	 * invalidate_report_sets() to mark them.
	 *
	 * @since 1.0.0
	 *
	 * @return string The new token.
	 */
	public static function rotate_report_set_generation(): string {
		// Kept far longer than any set (REPORT_SET_TTL), so it is not the
		// token's expiry that ends a set.
		$generation = bin2hex( random_bytes( 8 ) );
		set_transient( self::REPORT_SET_GENERATION_KEY, $generation, DAY_IN_SECONDS );

		return $generation;
	}

	/**
	 * Delete every stored report set now, for a change after which the user IDs
	 * they hold must not stay stored (an erasure, a person leaving the site).
	 *
	 * Hooked beside drop_kpi_caches(), which moves the generation the sets are
	 * stamped with, so a set whose name a concurrent write left out of the
	 * index is unreadable until it expires.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function drop_report_sets(): void {
		$keys = get_transient( self::REPORT_SET_INDEX_KEY );
		foreach ( is_array( $keys ) ? array_keys( $keys ) : array() as $key ) {
			if ( is_string( $key ) && str_starts_with( $key, self::REPORT_SET_PREFIX ) ) {
				delete_transient( $key );
			}
		}
		delete_transient( self::REPORT_SET_INDEX_KEY );
	}

	/**
	 * Record a stored report set's name in the index drop_report_sets() reads.
	 *
	 * The index is kept as long as the longest set, and each write renews it,
	 * so it outlives every set it lists.
	 *
	 * @param string $key Transient name.
	 * @return void
	 */
	private static function index_report_set( string $key ): void {
		$keys = get_transient( self::REPORT_SET_INDEX_KEY );
		$keys = is_array( $keys ) ? $keys : array();

		$keys[ $key ] = true;
		set_transient( self::REPORT_SET_INDEX_KEY, $keys, self::REPORT_SET_TTL );
	}

	/**
	 * The documents each user still owes an acknowledgement of.
	 *
	 * The one definition of "outstanding" for the enumerators (the Outstanding
	 * Users report, the dashboard count and the annual compliance email): a
	 * (document, user) pair is outstanding when the document is actionable
	 * (published, in force, in effect - {@see Document_Status::is_actionable()}),
	 * the user is in its REQUIRED audience ({@see get_required_user_ids()}) and holds no valid
	 * acknowledgement of it. Three reads whatever the audience size (PF-F21-1):
	 * the cached ack-required ID set (its posts and the predicate's meta keys
	 * primed in one batch), one bulk audience resolution (one grouped user query
	 * per distinct role), and one valid-set read
	 * ({@see get_valid_ack_user_ids_by_doc()}, the bulk twin of
	 * has_valid_acknowledgement()). Membership is tested against sets, never by
	 * scanning lists: no document x user matrix and no acknowledgement row is
	 * cached, so memory is the outstanding pairs plus the valid pairs.
	 *
	 * Not memoised: an acknowledgement, an excusal or a document edit later in the
	 * request must not be answered from a stale map.
	 *
	 * @since 1.0.0
	 *
	 * @return array<int, int[]> user_id => IDs of the documents the user owes, in the
	 *                           ack-required universe's order. Users are in the order
	 *                           they first appear in the documents' required audiences.
	 */
	public function get_outstanding_doc_ids_by_user(): array {
		return $this->outstanding_doc_ids_for( null );
	}

	/**
	 * The map of {@see get_outstanding_doc_ids_by_user()}, with the earliest moment
	 * an acknowledgement it relied on expires.
	 *
	 * Same build, same reads. For a cached copy of the map ({@see report_set()}):
	 * the map is exact until that expiry, after which a user may owe a document
	 * the map does not list.
	 *
	 * @since 1.0.0
	 *
	 * @return array{map: array<int, int[]>, expires: string|null} The map, and the earliest `expires_at`
	 *                                                              (UTC) among the valid pairs it read, or
	 *                                                              null when none expires.
	 */
	public function get_outstanding_doc_ids_by_user_with_expiry(): array {
		$expires = null;
		$map     = $this->outstanding_doc_ids_for( null, true, $expires );

		return array(
			'map'     => $map,
			'expires' => $expires,
		);
	}

	/**
	 * The map of {@see get_outstanding_doc_ids_by_user()}, limited to some users.
	 *
	 * For a caller that holds a batch of people and needs only theirs (the mail
	 * queue's compliance drain): each document's audience is narrowed to the
	 * given users before the view test, the excusal filter and the valid-set read
	 * (F-S29-01), and the valid-set read is limited to the same users (S38-01), so
	 * those steps follow the batch, not the library's audience. The
	 * audiences themselves are resolved whole, once per request and shared by the
	 * documents that name them ({@see Audience::get_target_user_ids_for_users()}),
	 * so the first batch of a request pays for the library's distinct audiences
	 * (one user query per distinct role) and a later batch pays only to filter them.
	 * A limited map equals the whole-library map restricted to those users, in the
	 * same document order. Not memoised, for the reason the whole map is not.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $user_ids User IDs to limit the map to.
	 * @return array<int, int[]> user_id => IDs of the documents the user owes. A user
	 *                           who owes nothing has no entry.
	 */
	public function get_outstanding_doc_ids_for_users( array $user_ids ): array {
		if ( array() === $user_ids ) {
			return array();
		}

		return $this->outstanding_doc_ids_for( array_values( array_unique( array_map( 'intval', $user_ids ) ) ) );
	}

	/**
	 * The users who owe an acknowledgement of any of the given documents.
	 *
	 * The set form of asking {@see user_must_acknowledge()} and
	 * {@see has_valid_acknowledgement()} of every pair, for a caller that needs who
	 * owes something and not what (a campaign blast about to queue them). It holds
	 * no acknowledgement row and no per-pair answer, so its memory is the outstanding
	 * pairs and not the document x user matrix.
	 *
	 * The documents need not be ack-required or actionable: a campaign holds any
	 * published document, so the two tests the required set does not apply are made
	 * here, and one that fails owes nobody. The cached universe cannot stand in for
	 * the flag test: it matches `= 1`, and the predicate reads the flag as truthy.
	 *
	 * @since 1.0.0
	 *
	 * @internal Shared with the campaign blast; not an extension API.
	 *
	 * @param int[] $document_ids Document IDs.
	 * @return int[] User IDs, in the order they first appear in the documents' required audiences.
	 */
	public function get_outstanding_user_ids_for_documents( array $document_ids ): array {
		$document_ids = array_values( array_unique( array_filter( array_map( 'intval', $document_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $document_ids ) {
			return array();
		}

		$this->prime_obligation_documents( $document_ids );

		$owed_documents = array_values(
			array_filter(
				$document_ids,
				static fn( int $id ): bool => get_post_meta( $id, 'dpma_ack_required', true ) && Document_Status::is_actionable( $id )
			)
		);

		$expires = null;

		return array_keys( $this->outstanding_doc_ids_for( null, false, $expires, $owed_documents ) );
	}

	/**
	 * The outstanding map of {@see get_outstanding_doc_ids_by_user()}, optionally
	 * limited to some users.
	 *
	 * The one builder behind the whole-library map, the per-user batch and the
	 * campaign blast, so the definition of "outstanding" cannot drift between them.
	 * With a document list it reads those documents instead of the actionable
	 * universe; the caller has filtered and primed them as
	 * {@see get_actionable_ack_required_document_ids()} does. With a user list,
	 * each document's target audience is intersected with it BEFORE the view test,
	 * the `dpma_user_must_acknowledge` filter and the valid-set read, and a document
	 * none of the users is required for drops out of the valid-set read entirely,
	 * and that read asks only for the users still required of some document
	 * ({@see get_valid_ack_user_ids_by_doc_for_users()}).
	 * The intersection filters the same memoised audiences the whole map reads
	 * ({@see Audience::get_target_user_ids_for_users()}), keeping their order and
	 * their ceiling, and each of the later steps judges a user on their own, so a
	 * limited map equals the whole-library map restricted to those users, in the
	 * same document order.
	 *
	 * @param int[]|null  $only_user_ids User IDs to limit the map to, or null for everyone.
	 * @param bool        $with_expiry   True to report, in $expires, when the map stops being exact by time.
	 * @param string|null $expires       Set to the earliest `expires_at` among the valid pairs
	 *                                   read, or null when none expires (or $with_expiry is false).
	 * @param int[]|null  $document_ids  Actionable, ack-required documents to read, or null for all of them.
	 * @return array<int, int[]> user_id => IDs of the documents the user owes.
	 */
	private function outstanding_doc_ids_for( ?array $only_user_ids, bool $with_expiry = false, ?string &$expires = null, ?array $document_ids = null ): array {
		$expires = null;
		$doc_ids = $document_ids ?? $this->get_actionable_ack_required_document_ids();

		if ( empty( $doc_ids ) ) {
			return array();
		}

		// Per-document REQUIRED audience: the target audience (roles + selector
		// lists, G15 / AID-3) limited to who may view the document (F-S12-02),
		// minus anyone the `dpma_user_must_acknowledge` filter excuses (a
		// callback may excuse a person), which costs nothing when nothing is hooked (F10-03).
		$audiences       = null === $only_user_ids
			? Audience::get_target_user_ids_bulk( $doc_ids )
			: Audience::get_target_user_ids_for_users( $doc_ids, $only_user_ids );
		$required_by_doc = array();
		$user_order      = array();
		foreach ( $doc_ids as $doc_id ) {
			if ( empty( $audiences[ $doc_id ] ) ) {
				continue;
			}
			$required = $this->get_required_user_ids( $doc_id, $audiences[ $doc_id ] );
			if ( empty( $required ) ) {
				continue;
			}
			$required_by_doc[ $doc_id ] = $required;
			foreach ( $required as $user_id ) {
				$user_order[ $user_id ] = $user_id;
			}
		}

		if ( empty( $required_by_doc ) ) {
			return array();
		}

		if ( $with_expiry ) {
			$read    = $this->get_valid_ack_user_ids_by_doc_with_expiry( array_keys( $required_by_doc ) );
			$valid   = $read['sets'];
			$expires = $read['expires'];
		} elseif ( null !== $only_user_ids ) {
			// Only the people the batch holds, and of those only the ones required of some document.
			$valid = $this->get_valid_ack_user_ids_by_doc_for_users( array_keys( $required_by_doc ), array_keys( $user_order ) );
		} else {
			$valid = $this->get_valid_ack_user_ids_by_doc( array_keys( $required_by_doc ) );
		}
		$owed = array();
		foreach ( $required_by_doc as $doc_id => $required ) {
			$valid_set = $valid[ $doc_id ] ?? array();
			foreach ( $required as $user_id ) {
				if ( ! isset( $valid_set[ $user_id ] ) ) {
					$owed[ $user_id ][] = $doc_id;
				}
			}
		}

		$by_user = array();
		foreach ( $user_order as $user_id ) {
			if ( isset( $owed[ $user_id ] ) ) {
				$by_user[ $user_id ] = $owed[ $user_id ];
			}
		}

		return $by_user;
	}

	/**
	 * The ack-required document IDs that may be acted on now.
	 *
	 * The cached universe ({@see get_ack_required_document_ids()}) holds every
	 * published, ack-required document, retired ones included. This keeps the
	 * ones {@see Document_Status::is_actionable()} accepts - the same per-document
	 * test user_must_acknowledge() applies to each pair - after priming their
	 * posts and the keys the map reads in one batch, so neither this loop nor the
	 * map costs a query per document. Keyed, not core's all-keys cache (S34-06):
	 * the universe's changelog and staged-version blobs are read by nothing here.
	 * The universe's order is kept.
	 *
	 * @return int[]
	 */
	private function get_actionable_ack_required_document_ids(): array {
		$doc_ids = array_map( 'intval', $this->get_ack_required_document_ids() );
		if ( empty( $doc_ids ) ) {
			return array();
		}

		_prime_post_caches( $doc_ids, false, false );

		$visibility = Visibility::instance();
		$visibility->prime_meta_keys( $doc_ids, self::ACK_PREDICATE_META_KEYS );
		$visibility->prime_gate_meta( $doc_ids );

		return array_values( array_filter( $doc_ids, array( Document_Status::class, 'is_actionable' ) ) );
	}

	/**
	 * Which users have a current acknowledgement of each document that expires
	 * within a number of days, in bulk.
	 *
	 * The set read model behind per-document "expiring" figures: a user is in the
	 * set when their LATEST row for the document (highest acknowledged_at, then id)
	 * expires after now and on or before now + $days. A superseded row, or a second
	 * row of the same pair, never adds a user. The audience and version validity
	 * are NOT applied — intersect with the required audience and
	 * get_valid_ack_user_ids_by_doc() for a figure that sits beside the compliance
	 * percentage.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $doc_ids Document IDs.
	 * @param int   $days    Window length in days.
	 * @return array<int, array<int, true>> document_id => set of user IDs (user_id => true).
	 *                                      Every requested document is a key.
	 */
	public function expiring_user_ids_by_doc( array $doc_ids, int $days = 30 ): array {
		$doc_ids = array_values( array_unique( array_filter( array_map( 'intval', $doc_ids ) ) ) );
		$out     = array_fill_keys( $doc_ids, array() );
		if ( empty( $doc_ids ) ) {
			return $out;
		}

		$now    = self::expiry_cutoff_sql();
		$cutoff = Clock::parse_utc( $now );
		if ( null === $cutoff ) {
			return $out;
		}
		// Stored values are UTC: the window end is parsed from the cutoff, never strtotime().
		$until = $cutoff->modify( '+' . max( 0, $days ) . ' days' )->format( 'Y-m-d H:i:s' );

		global $wpdb;

		foreach ( array_chunk( $doc_ids, self::VALID_ACK_DOC_CHUNK ) as $chunk ) {
			$args = array_merge( array( $this->table_name, $now, $until ), $chunk, array( $this->table_name ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table that is not object-cacheable. Tables are bound via %i and every value via prepare(); the IN list is a run of literal %d tokens and the args are passed as one array.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT a.document_id, a.user_id
					 FROM %i a
					 WHERE a.expires_at IS NOT NULL
					   AND a.expires_at > %s
					   AND a.expires_at <= %s
					   AND a.document_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')
					   AND NOT EXISTS (
					       SELECT 1 FROM %i newer
					       WHERE newer.document_id = a.document_id
					         AND newer.user_id = a.user_id
					         AND ( newer.acknowledged_at > a.acknowledged_at
					             OR ( newer.acknowledged_at = a.acknowledged_at AND newer.id > a.id ) )
					   )',
					$args
				),
				ARRAY_A
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			foreach ( $rows as $row ) {
				$out[ (int) $row['document_id'] ][ (int) $row['user_id'] ] = true;
			}
		}

		return $out;
	}

	/**
	 * One keyset page of the overdue window, after a cursor (F-S15-09).
	 *
	 * Rows are ordered by (expires_at, id) and the cursor is the last row of the
	 * previous page, so a page costs the same however deep the sweep is (no
	 * OFFSET) and a row that shares an expiry second with the cursor is neither
	 * skipped nor repeated. The cursor is OR-expanded rather than a row-value
	 * comparison so the optimiser uses `expires_idx` (expires_at, then the
	 * primary key it carries). The window is the last `$max_days` days before now;
	 * the join and the latest-row rule are in the query.
	 *
	 * Start with an empty `$after_expires`; continue from the last row's
	 * `expires_at` and `id` while a page comes back full.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $max_days      Maximum days overdue to include (filterable via `dpma_overdue_reminder_window_days`).
	 * @param string $after_expires `expires_at` of the last row already read, or '' for the first page.
	 * @param int    $after_id      `id` of the last row already read.
	 * @param int    $limit         Rows per page; at least 1.
	 * @return array Rows in (expires_at, id) order, at most $limit.
	 */
	public function get_expired_acknowledgements_page( int $max_days, string $after_expires, int $after_id, int $limit ): array {
		$max_days = max( 1, (int) apply_filters( 'dpma_overdue_reminder_window_days', $max_days ) );
		$limit    = max( 1, $limit );

		global $wpdb;

		$now    = gmdate( 'Y-m-d H:i:s' );
		$oldest = gmdate( 'Y-m-d H:i:s', strtotime( '-' . $max_days . ' days' ) );
		// The first page starts at the window's own lower edge; the strict `>` below
		// keeps a row exactly on it out.
		if ( '' === $after_expires ) {
			$after_expires = $oldest;
			$after_id      = 0;
		}

		// Every table identifier, the core users and posts tables included, is bound
		// via %i (WP 6.2+; plugin floor 6.7).
		//
		// PV-F-S20-05: the reminder sweeps select what the reminder and the
		// escalation read (id, user, document, version, dates, plus the joined name,
		// email and title) — not a.*, which would carry each person's IP address and
		// comprehension answers into the cron request and the reminder filters. The
		// same column list is in get_version_invalidated_acknowledgements_page() and
		// get_acknowledgements_expiring_page().
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron reminder sweep: one keyset page (LIMIT) of expired rows of the plugin-owned dpma_acknowledgements table joined to users and posts; no core API reads a custom table, and each page is read once.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.id, a.user_id, a.document_id, a.version, a.acknowledged_at, a.expires_at, u.display_name, u.user_email, p.post_title
                FROM %i a
                LEFT JOIN %i u ON a.user_id = u.ID
                LEFT JOIN %i p ON a.document_id = p.ID
                WHERE a.expires_at IS NOT NULL
                AND a.expires_at <= %s
                AND a.expires_at > %s
                AND ( a.expires_at > %s OR ( a.expires_at = %s AND a.id > %d ) )
                AND NOT EXISTS (
                    SELECT 1 FROM %i newer
                    WHERE newer.document_id = a.document_id
                    AND newer.user_id = a.user_id
                    AND ( newer.acknowledged_at > a.acknowledged_at
                        OR ( newer.acknowledged_at = a.acknowledged_at AND newer.id > a.id ) )
                )
                ORDER BY a.expires_at ASC, a.id ASC
                LIMIT %d',
				$this->table_name,
				$wpdb->users,
				$wpdb->posts,
				$now,
				$oldest,
				$after_expires,
				$after_expires,
				$after_id,
				$this->table_name,
				$limit
			)
		);

		return $results ?: array();
	}

	/**
	 * The documents whose acknowledgements a version bump invalidated (F-S16-02).
	 *
	 * Read once per sweep and handed to every
	 * {@see get_version_invalidated_acknowledgements_page()} call, so paging the
	 * rows never re-reads the anchors. A document counts when it is published,
	 * carries the `dpma_ack_invalidated_at` anchor, the anchor is inside the
	 * overdue window, and the anchor's version is still the document's current
	 * version (a later bump re-anchors). Bounded by the documents, not by their
	 * acknowledgement rows.
	 *
	 * @since 1.0.0
	 *
	 * @param int $max_days Maximum days since invalidation to include (filterable via `dpma_overdue_reminder_window_days`).
	 * @return array<int, array{at: string, version: string}> Document ID => the UTC
	 *               invalidation moment and the current version, in ascending ID order.
	 */
	public function get_version_invalidated_anchor_set( int $max_days = 365 ): array {
		$max_days = max( 1, (int) apply_filters( 'dpma_overdue_reminder_window_days', $max_days ) );

		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return array(); // No database layer available (e.g. a unit-test double).
		}

		// F-S15-07: the anchors are found through the meta API, over the published
		// documents that carry the key, not a raw postmeta SELECT. A trashed or
		// unpublished document's invalidated acknowledgements are no longer chased,
		// and the values are read from the keyed prime below. A system read, not
		// a listing, so listing visibility is off.
		$anchored_ids = get_posts(
			array(
				'post_type'             => Content_Keys::document(),
				'post_status'           => 'publish',
				'dpma_apply_visibility' => false,
				'meta_key'              => 'dpma_ack_invalidated_at', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Daily cron sweep over the documents holding the invalidation anchor; bounded by that set, not by total documents.
				'fields'                => 'ids',
				'nopaging'              => true, // Bounded by the anchored set: only a document whose version was bumped under acknowledgements carries the key.
				'no_found_rows'         => true,
				'orderby'               => 'ID',
				'order'                 => 'ASC',
			)
		);
		$anchored_ids = array_map( 'intval', (array) $anchored_ids );
		if ( empty( $anchored_ids ) ) {
			return array();
		}

		// PF-F21-7 / S34-07: load the two keys read below (the anchor and
		// dpma_current_version, both single) for every anchored document in one
		// keyed query, so the per-document reads are served from it instead of
		// costing a SELECT each, and no document's changelog and staged-version
		// blobs are loaded to read them. Visibility's constructor registers the
		// `get_post_metadata` answer, so the reads below hit it in cron too.
		Visibility::instance()->prime_meta_keys( $anchored_ids, array( 'dpma_ack_invalidated_at', 'dpma_current_version' ) );

		$oldest  = time() - ( $max_days * DAY_IN_SECONDS );
		$anchors = array();
		foreach ( $anchored_ids as $doc_id ) {
			$meta = get_post_meta( $doc_id, 'dpma_ack_invalidated_at', true );
			if ( ! is_array( $meta ) || empty( $meta['at'] ) || ! isset( $meta['version'] ) ) {
				continue;
			}
			// The anchor is a stored UTC string: parsed as UTC by Clock, never strtotime().
			$at = Clock::parse_utc( (string) $meta['at'] );
			if ( null === $at || $at->getTimestamp() < $oldest ) {
				continue;
			}
			$current = (string) get_post_meta( $doc_id, 'dpma_current_version', true );
			if ( (string) $meta['version'] !== $current ) {
				continue; // Superseded by a later version; that bump re-anchors.
			}
			$anchors[ $doc_id ] = array(
				'at'      => (string) $meta['at'],
				'version' => $current,
			);
		}
		ksort( $anchors );

		return $anchors;
	}

	/**
	 * One keyset page of version-invalidated acknowledgements, after a cursor (F-S16-02).
	 *
	 * Only each (document, user) pair's LATEST row is read: the NOT EXISTS drops a
	 * row when the same pair has a newer one, newer being a later acknowledged_at
	 * or, on the same instant, a higher id (PF-F21-7). That makes the pair unique
	 * in the result, so the cursor is the last (document_id, user_id) read and a
	 * page is an index range read on `document_user_idx (document_id, user_id)`
	 * that stops at LIMIT: no OFFSET, and a page costs the same however deep the
	 * sweep is. The IN list is bounded to VALID_ACK_DOC_CHUNK documents from the
	 * cursor on; when a chunk runs out before the page fills, the cursor moves to
	 * the next chunk's first document.
	 *
	 * Version validity depends on a site option and a semver comparison, so it is
	 * applied in PHP after the read. `rows` therefore holds only the invalidated
	 * rows of the page, and can be empty while `more` is true: continue from the
	 * returned cursor while `more` is true, never from the last returned row.
	 *
	 * Start with the cursor (0, 0). A cursor (D, -1) starts at document D itself.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array{at: string, version: string}> $anchors    {@see get_version_invalidated_anchor_set()}.
	 * @param int                                            $after_doc  `document_id` of the cursor.
	 * @param int                                            $after_user `user_id` of the cursor; -1 starts at $after_doc itself.
	 * @param int                                            $limit      Rows read per page; at least 1.
	 * @return array{rows: object[], after_doc: int, after_user: int, more: bool} The page's invalidated
	 *               rows (the columns the reminder sweeps read), the next cursor,
	 *               and whether rows may remain after it.
	 */
	public function get_version_invalidated_acknowledgements_page( array $anchors, int $after_doc, int $after_user, int $limit ): array {
		$limit = max( 1, $limit );
		$done  = array(
			'rows'       => array(),
			'after_doc'  => $after_doc,
			'after_user' => $after_user,
			'more'       => false,
		);

		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return $done; // No database layer available (e.g. a unit-test double).
		}

		$doc_ids = array();
		foreach ( array_keys( $anchors ) as $doc_id ) {
			$doc_id = (int) $doc_id;
			if ( $doc_id >= $after_doc && $doc_id > 0 ) {
				$doc_ids[] = $doc_id;
			}
		}
		sort( $doc_ids );
		if ( array() === $doc_ids ) {
			return $done;
		}
		$chunk = array_slice( $doc_ids, 0, self::VALID_ACK_DOC_CHUNK );

		// Table identifiers bound via %i; the IN() list is %d placeholders only.
		// PV-F-S20-05: the reminder fields, not a.* (no IP address, no answers).
		$args = array_merge(
			array( $this->table_name, $wpdb->users, $wpdb->posts ),
			$chunk,
			array( $after_doc, $after_doc, $after_user, $this->table_name, $limit )
		);
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Direct query on a plugin-owned custom table, one keyset page of the invalidated document set; not object-cacheable.
			$wpdb->prepare(
				'SELECT a.id, a.user_id, a.document_id, a.version, a.acknowledged_at, a.expires_at, u.display_name, u.user_email, p.post_title
                FROM %i a
                LEFT JOIN %i u ON a.user_id = u.ID
                LEFT JOIN %i p ON a.document_id = p.ID
                WHERE a.document_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')
                AND ( a.document_id > %d OR ( a.document_id = %d AND a.user_id > %d ) )
                AND NOT EXISTS (
                    SELECT 1 FROM %i newer
                    WHERE newer.document_id = a.document_id
                    AND newer.user_id = a.user_id
                    AND ( newer.acknowledged_at > a.acknowledged_at
                        OR ( newer.acknowledged_at = a.acknowledged_at AND newer.id > a.id ) )
                )
                ORDER BY a.document_id ASC, a.user_id ASC
                LIMIT %d',
				$args
			)
		);

		$result = array();
		foreach ( $rows as $row ) {
			// The cursor advances over every row read, valid or not.
			$after_doc  = (int) $row->document_id;
			$after_user = (int) $row->user_id;

			if ( ! isset( $anchors[ $after_doc ] ) ) {
				continue;
			}
			$anchor = $anchors[ $after_doc ];
			if ( $this->is_acknowledgement_version_valid( (string) $row->version, (string) $anchor['version'] ) ) {
				continue;
			}

			$row->original_expires_at = $row->expires_at;
			$row->expires_at          = (string) $anchor['at'];
			$row->reason              = 'version';
			$result[]                 = $row;
		}

		$more = count( $rows ) === $limit;
		if ( ! $more && count( $doc_ids ) > count( $chunk ) ) {
			// This chunk is exhausted: the next page starts at the next chunk's first document.
			$after_doc  = $doc_ids[ count( $chunk ) ];
			$after_user = -1;
			$more       = true;
		}

		return array(
			'rows'       => $result,
			'after_doc'  => $after_doc,
			'after_user' => $after_user,
			'more'       => $more,
		);
	}

	/**
	 * The rows whose N-day reminder fell due in `( $since, $now ]`, as a band of
	 * `expires_at` values `( start, end ]` in UTC (S34-03).
	 *
	 * A row's N-day reminder falls due at `expires_at - N days`, so the band is that
	 * interval moved N days forward. It is as wide as the gap between two sweeps, so
	 * no row falls between them, and the bands of two lead days overlap after a long
	 * gap. A row that has already expired stays out, whatever the gap.
	 *
	 * Worked out from the two moments the sweep passes in, so a walk over a band's
	 * pages reads it once and passes it to every page: a band that moved part-way
	 * would slide the window under the cursor, and skip or repeat rows.
	 *
	 * @since 1.0.0
	 *
	 * @internal Used by the expiry reminder sweep; not an extension API.
	 *
	 * @param int $days  Cadence day (days before expiry).
	 * @param int $since Start of the swept interval, exclusive (Unix).
	 * @param int $now   Sweep time, the end of the interval (Unix).
	 * @return array{start:string,end:string} The band's exclusive lower and inclusive upper bound.
	 */
	public function expiring_band_bounds( int $days, int $since, int $now ): array {
		$lead = $days * DAY_IN_SECONDS;

		return array(
			'start' => gmdate( 'Y-m-d H:i:s', max( $now, $since + $lead ) ),
			'end'   => gmdate( 'Y-m-d H:i:s', $now + $lead ),
		);
	}

	/**
	 * One keyset page of an expiry band, after a cursor (S34-03).
	 *
	 * The keyset form of {@see get_expired_acknowledgements_page()}: rows are ordered
	 * by (expires_at, id) and the cursor is the last row of the previous page, so a
	 * row that shares an expiry second with the cursor is neither skipped nor
	 * repeated, however many of a boundary-date cohort share that second. The
	 * band's own `>` stays in the query beside the cursor, so a row exactly on the
	 * lower edge stays out on the first page too.
	 *
	 * Start with an empty `$after_expires`; continue from the last row's
	 * `expires_at` and `id` while a page comes back full. Pass the same band to
	 * every page ({@see expiring_band_bounds()}).
	 *
	 * @since 1.0.0
	 *
	 * @param string $band_start    Exclusive lower bound of the band (UTC).
	 * @param string $band_end      Inclusive upper bound of the band (UTC).
	 * @param string $after_expires `expires_at` of the last row already read, or '' for the first page.
	 * @param int    $after_id      `id` of the last row already read.
	 * @param int    $limit         Rows per page; at least 1.
	 * @return array Rows in (expires_at, id) order, at most $limit, joined with user + document fields.
	 */
	public function get_acknowledgements_expiring_page( string $band_start, string $band_end, string $after_expires, int $after_id, int $limit ): array {
		$limit = max( 1, $limit );

		global $wpdb;

		if ( '' === $after_expires ) {
			$after_expires = $band_start;
			$after_id      = 0;
		}

		// Every table identifier, the core users and posts tables included, is bound
		// via %i (WP 6.2+; plugin floor 6.7).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cron reminder sweep: one keyset page (LIMIT) of rows of the plugin-owned dpma_acknowledgements table expiring in the band, joined to users and posts; no core API reads a custom table, and each page is read once.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.id, a.user_id, a.document_id, a.version, a.acknowledged_at, a.expires_at, u.display_name, u.user_email, p.post_title
                FROM %i a
                LEFT JOIN %i u ON a.user_id = u.ID
                LEFT JOIN %i p ON a.document_id = p.ID
                WHERE a.expires_at IS NOT NULL
                AND a.expires_at > %s
                AND a.expires_at <= %s
                AND ( a.expires_at > %s OR ( a.expires_at = %s AND a.id > %d ) )
                AND NOT EXISTS (
                    SELECT 1 FROM %i newer
                    WHERE newer.document_id = a.document_id
                    AND newer.user_id = a.user_id
                    AND ( newer.acknowledged_at > a.acknowledged_at
                        OR ( newer.acknowledged_at = a.acknowledged_at AND newer.id > a.id ) )
                )
                ORDER BY a.expires_at ASC, a.id ASC
                LIMIT %d',
				$this->table_name,
				$wpdb->users,
				$wpdb->posts,
				$band_start,
				$band_end,
				$after_expires,
				$after_expires,
				$after_id,
				$this->table_name,
				$limit
			)
		);

		return $results ?: array();
	}

	/**
	 * Get the client IP address used for compliance audit-trail records.
	 *
	 * SECURITY: REMOTE_ADDR is the only header set directly by the web
	 * server's TCP layer and therefore the only one a client cannot
	 * forge. `HTTP_X_FORWARDED_FOR` and `HTTP_CLIENT_IP` are arbitrary
	 * client-supplied headers — if a reverse proxy is present they may
	 * carry the real client IP, but in the absence of a configured
	 * trust boundary they can be set to anything by anyone. The prior
	 * "try X-Forwarded-For first" implementation made every IP in the
	 * acknowledgement audit trail spoofable by any logged-in user.
	 *
	 * For compliance evidence, we treat REMOTE_ADDR as canonical and
	 * provide an explicit hook so an operator with a known proxy
	 * topology can opt-in to honouring a specific forwarded header.
	 * The hook receives only the candidate IP (REMOTE_ADDR when valid,
	 * else an empty string); a callback that needs a forwarded header
	 * reads `$_SERVER` itself. An empty / invalid return falls back to
	 * the candidate.
	 *
	 * Operators with Cloudflare/AWS-ALB/Nginx in front of WP should
	 * either configure their reverse proxy to rewrite REMOTE_ADDR
	 * (preferred — nginx `ngx_http_realip_module`: `set_real_ip_from` with
	 * `real_ip_header`; Apache `mod_remoteip`: `RemoteIPHeader`), or filter via:
	 *
	 *     add_filter( 'dpma_compliance_client_ip', function ( $ip ) {
	 *         // ONLY do this if you trust the upstream proxy chain.
	 *         if ( ! empty( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) {
	 *             $candidate = sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) );
	 *             if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
	 *                 return $candidate;
	 *             }
	 *         }
	 *         return $ip;
	 *     } );
	 *
	 * @return string|null Validated IPv4/IPv6 address, or null when none could
	 *                     be resolved (never a placeholder address: a made-up
	 *                     value in an evidence column reads as a real one).
	 */
	private function get_client_ip(): ?string {
		$candidate = '';

		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$candidate = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
			if ( ! filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				$candidate = '';
			}
		}

		/**
		 * Filter the client IP used for compliance audit-trail records.
		 *
		 * The default is `REMOTE_ADDR` (unspoofable by the client). Operators
		 * with a known, trusted reverse-proxy topology may opt in to using a
		 * forwarded header by filtering this value. NEVER honour an arbitrary
		 * forwarded header without a trust boundary — doing so allows any
		 * authenticated user to forge their own audit-trail IP.
		 *
		 * @param string $candidate The default IP (REMOTE_ADDR if valid, else '').
		 */
		$filtered = (string) apply_filters( 'dpma_compliance_client_ip', $candidate );

		if ( '' !== $filtered && filter_var( $filtered, FILTER_VALIDATE_IP ) ) {
			return $filtered;
		}

		return '' !== $candidate ? $candidate : null;
	}

	/**
	 * Get table name
	 *
	 * @return string
	 */
	public function get_table_name(): string {
		return $this->table_name;
	}
}
