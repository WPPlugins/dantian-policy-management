<?php
/**
 * View Counter
 *
 * Tracks document and FAQ views plus category aggregates.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-view-throttle.php';

/**
 * Class View_Counter
 *
 * Handles recording view counts and exposing admin columns.
 *
 * PF-F32-2 (perf refactor 2026-10-12, operator decision D-2b): a view used to
 * be added to one transient blob (every counter plus up to 1,000 log rows) with
 * a read-modify-write per request. On a host without a persistent object cache
 * that was an options SELECT and an UPDATE of up to ~125 KB per view, and two
 * overlapping requests could still lose each other's counts. Now:
 *
 * - No persistent object cache: each view does one atomic
 *   `meta_value = meta_value + 1` UPDATE per counter (post, then each term),
 *   inserting the row when it does not exist yet, and a document view writes
 *   its analytics row straight into dpma_view_logs.
 * - Persistent object cache: counters are buffered in the cache, one key per
 *   object, with wp_cache_add() + wp_cache_incr() (atomic, no blob), and the
 *   hourly flush writes them to meta. Analytics rows are inserted directly
 *   here too: a single-row INSERT on the indexed log table is cheaper and
 *   safer than any cache-side list of rows.
 *
 * Counter-only views write no log row: a FAQ, whether it is opened on its own
 * page or counted through the AJAX route. Only a document has a view history.
 */
class View_Counter {

	/**
	 * Post meta key used to store view totals.
	 */
	public const POST_META_KEY = '_dpma_view_count';

	/**
	 * Term meta key for aggregated category view counts.
	 */
	public const TERM_META_KEY = '_dpma_view_count';

	/**
	 * Cron hook name for flushing buffered counters.
	 */
	private const CRON_HOOK = 'dpma_flush_view_buffer';

	/**
	 * Object-cache group holding buffered counters (persistent-cache hosts only).
	 */
	private const CACHE_GROUP = 'dpma_view_counts';

	/**
	 * Lifetime of a buffered counter key.
	 *
	 * A generation is drained one flush after it closes, so its keys must
	 * outlive two flush intervals; a day leaves room for a stalled cron. Past
	 * that the counts expire, the same bounded, cosmetic loss as an eviction.
	 */
	private const CACHE_TTL = DAY_IN_SECONDS;

	/**
	 * Most closed generations one flush will drain (a day of hourly ticks).
	 */
	private const MAX_DRAIN_GENERATIONS = 24;

	/**
	 * Keys read per wp_cache_get_multiple() call while draining.
	 */
	private const DRAIN_CHUNK = 500;

	/**
	 * Seconds a first view waits for another request that is creating the
	 * same counter row (F21-04). The lock is held only for one UPDATE and one
	 * INSERT, so a real wait is milliseconds; the bound caps a stalled holder.
	 */
	private const CREATE_LOCK_TIMEOUT = 2;

	/**
	 * Most objects per meta table whose duplicate counter rows one hourly
	 * pass merges (F21-04). Later ones are merged on the next pass.
	 */
	private const MERGE_BATCH = 100;

	/**
	 * Singleton instance.
	 *
	 * @var View_Counter|null
	 */
	private static ?View_Counter $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return View_Counter
	 */
	public static function instance(): View_Counter {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'template_redirect', array( $this, 'track_view' ) );
		add_action( 'pre_get_posts', array( $this, 'apply_admin_sorting' ) );
		// B-1: scheduling of self::CRON_HOOK now lives solely in Cron::schedule_events()
		// (self-healing via Cron::maybe_schedule_once() on init), so there is exactly
		// one owner of the schedule. View_Counter keeps only the callback registration.
		// M3: the event runs on core's 'hourly' schedule.
		add_action( self::CRON_HOOK, array( $this, 'flush_on_schedule' ) );

		// Admin-only column hooks: manage_* filters only fire in wp-admin list tables.
		// Guard with is_admin() so these hooks are never registered on frontend requests.
		if ( ! is_admin() ) {
			return;
		}

		// L-8 (perf audit 2026-05-13): honour CPT/taxonomy key remaps so view
		// tracking continues to work on installs that point dpma_document_cpt /
		// dpma_faq_cpt / dpma_document_category_tax / dpma_faq_category_tax at
		// non-default keys.
		$doc_cpt = Content_Keys::document();
		$faq_cpt = Content_Keys::faq();
		$doc_cat = Content_Keys::document_category();
		$faq_cat = Content_Keys::faq_category();

		add_filter( 'manage_' . $doc_cpt . '_posts_columns', array( $this, 'add_post_column' ) );
		add_action( 'manage_' . $doc_cpt . '_posts_custom_column', array( $this, 'render_post_column' ), 10, 2 );
		add_filter( 'manage_edit-' . $doc_cpt . '_sortable_columns', array( $this, 'register_sortable_column' ) );

		add_filter( 'manage_' . $faq_cpt . '_posts_columns', array( $this, 'add_post_column' ) );
		add_action( 'manage_' . $faq_cpt . '_posts_custom_column', array( $this, 'render_post_column' ), 10, 2 );
		add_filter( 'manage_edit-' . $faq_cpt . '_sortable_columns', array( $this, 'register_sortable_column' ) );

		add_filter( 'manage_edit-' . $doc_cat . '_columns', array( $this, 'add_taxonomy_column' ) );
		add_filter( 'manage_' . $doc_cat . '_custom_column', array( $this, 'render_taxonomy_column' ), 10, 3 );

		add_filter( 'manage_edit-' . $faq_cat . '_columns', array( $this, 'add_taxonomy_column' ) );
		add_filter( 'manage_' . $faq_cat . '_custom_column', array( $this, 'render_taxonomy_column' ), 10, 3 );
	}

	/**
	 * Map post types to their primary view-aware taxonomies.
	 *
	 * @return array<string, string>
	 */
	private function get_taxonomy_map(): array {
		return array(
			Content_Keys::document() => Content_Keys::document_category(),
			Content_Keys::faq()      => Content_Keys::faq_category(),
		);
	}

	/**
	 * Track a view when a document or FAQ is rendered on the frontend.
	 *
	 * Both count; only a document also gets a view-log row.
	 */
	public function track_view(): void {
		if ( is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		// F-S36-02 — only a single document or FAQ is a view. On a term or author
		// archive the queried object ID is a term or user ID, and it can equal an
		// unrelated published document's post ID. The same predicate Visibility
		// uses to decide whether the request is a plugin singular.
		$post_types = array_keys( $this->get_taxonomy_map() );
		if ( ! is_singular( $post_types ) ) {
			return;
		}

		$post_id = (int) get_queried_object_id();
		if ( $post_id <= 0 ) {
			return;
		}

		if ( ! in_array( get_post_type( $post_id ), $post_types, true ) ) {
			return;
		}

		if ( 'publish' !== get_post_status( $post_id ) ) {
			return;
		}

		// F5-17 / F-S26-04 — a refusal is not a view. Visibility::check_access()
		// runs on this same hook at priority 1 and, on denial, swaps the content
		// for "Access Restricted"/"Not Yet Effective" WITHOUT exiting, so this
		// callback (priority 10) still ran and recorded the refusal as
		// engagement. A password-protected document the visitor has not unlocked
		// is the same refusal, but core withholds that body, so the plugin's
		// access flag is never set for it. Ask the one body predicate instead:
		// this is a product that sells read evidence, and a view is only counted
		// when the viewer may actually receive the body.
		if ( ! Content_Gate::may_render_body( $post_id ) ) {
			return;
		}

		// F-S36-08 — a reload by the same source inside the window is one view, not
		// one per request: scripted or accidental reloads would otherwise write a
		// counter UPDATE and a log row each. The same window and store as the FAQ
		// AJAX route. After every refusal above, so a refused request never uses
		// the window up. No cookie fallback: a page served from a full-page cache
		// must not set one; with neither a user nor an address the view counts.
		$throttle_seconds = View_Throttle::view_seconds();
		if ( $throttle_seconds > 0 && ! View_Throttle::claim( 'view', $post_id, $throttle_seconds, true ) ) {
			return;
		}

		// F-S52-01 — every reader of dpma_view_logs is document-only, so a FAQ page
		// view is counter-only, as the AJAX route already is.
		$is_document = Content_Keys::document() === get_post_type( $post_id );
		$this->record_view( $post_id, $is_document ? $this->build_log_row( $post_id ) : null );
	}

	/**
	 * Static flag to avoid repeated SHOW TABLES queries.
	 *
	 * @var bool|null
	 */
	private static ?bool $view_logs_table_exists = null;

	/**
	 * Check if the dpma_view_logs table exists.
	 *
	 * Uses static caching, and dpma_owned_table_exists() answers without a SHOW
	 * TABLES query once the activator has stamped the schema as verified.
	 *
	 * @return bool
	 */
	private function view_logs_table_exists(): bool {
		if ( null !== self::$view_logs_table_exists ) {
			return self::$view_logs_table_exists;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'dpma_view_logs';

		self::$view_logs_table_exists = dpma_owned_table_exists( $table );

		return self::$view_logs_table_exists;
	}

	/**
	 * The role an analytics log row records for a user: their first role, or
	 * `guest` when they hold none.
	 *
	 * The one place the "logged role" is worked out (view log, search log, PDF
	 * download log). WP_User::$roles is built with array_filter(), which keeps
	 * keys, so a user whose first role was filtered out holds `array( 1 => 'x' )`
	 * and positional access (`$roles[0]`) raises "Undefined array key 0" and logs
	 * an empty role.
	 *
	 * @internal
	 *
	 * @param object $user A WP_User (or any object with a `roles` array).
	 * @return string
	 */
	public static function primary_role( object $user ): string {
		$roles = array_values( (array) ( $user->roles ?? array() ) );

		return isset( $roles[0] ) && '' !== (string) $roles[0] ? (string) $roles[0] : 'guest';
	}

	/**
	 * Build a single analytics row for the view log.
	 *
	 * Returns null when view logging is switched off or the view_logs table is
	 * missing — callers should treat a null row as "do not record analytics for
	 * this view" while still incrementing the aggregated counter, which holds
	 * no personal data (PV-F-S18-02).
	 *
	 * @param int $post_id Post ID being viewed.
	 * @return array<string,mixed>|null
	 */
	private function build_log_row( int $post_id ): ?array {
		$policy = $this->log_policy();
		if ( ! $policy['log'] ) {
			return null;
		}

		$user = wp_get_current_user();
		$role = self::primary_role( $user );

		// Respect the privacy setting – when disabled (default), anonymise user_id.
		$user_id = $policy['identity'] ? (int) $user->ID : 0;

		return array(
			'post_id'   => $post_id,
			'user_id'   => $user_id,
			'user_role' => (string) $role,
			'viewed_at' => current_time( 'mysql', true ),
		);
	}

	/**
	 * What an analytics row may record right now (PV-F-S45-01).
	 *
	 * The one place the collection predicate (`dpma_enable_view_logging`, and the
	 * table existing) and the identity predicate (`dpma_view_log_user_id`) are
	 * read by the writer into `dpma_view_logs` (build_log_row()).
	 *
	 * @return array{log: bool, identity: bool} `log`: write a row at all; `identity`: the row may carry the viewer's user ID.
	 */
	private function log_policy(): array {
		return array(
			'log'      => (bool) get_option( 'dpma_enable_view_logging', true ) && $this->view_logs_table_exists(),
			'identity' => (bool) get_option( 'dpma_view_log_user_id', false ),
		);
	}

	/**
	 * Public API: count one view of a post, with no analytics row.
	 *
	 * FAQ_Feedback's AJAX view route calls this. The name predates PF-F32-2,
	 * when views were buffered in a transient, and is kept for API stability.
	 *
	 * @param int $post_id Post ID to increment.
	 */
	public function buffer_increment( int $post_id ): void {
		if ( $post_id <= 0 || null === get_post( $post_id ) ) {
			return; // No counter row for a post that does not exist.
		}
		$this->record_view( $post_id );
	}

	/**
	 * Record one view: the post counter, each of its category counters, and
	 * (for a rendered document) its analytics row.
	 *
	 * @param int                      $post_id Post ID.
	 * @param array<string,mixed>|null $log_row Analytics row, or null for a counter-only view.
	 */
	private function record_view( int $post_id, ?array $log_row = null ): void {
		$targets = array( array( 'post', $post_id ) );

		$taxonomy = $this->get_taxonomy_map()[ (string) get_post_type( $post_id ) ] ?? '';
		if ( '' !== $taxonomy ) {
			// get_the_terms() reads the object term cache the main query primed.
			$terms = get_the_terms( $post_id, $taxonomy );
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$targets[] = array( 'term', (int) $term->term_id );
				}
			}
		}

		$buffered = wp_using_ext_object_cache();
		foreach ( $targets as list( $meta_type, $object_id ) ) {
			// A cache that refuses the increment must not lose the view.
			if ( ! $buffered || ! $this->increment_cached( $meta_type, $object_id ) ) {
				self::add_to_count( $meta_type, $object_id, 1 );
			}
		}

		if ( null !== $log_row ) {
			$this->insert_log_row( $log_row );
		}
	}

	/**
	 * Add to a stored view counter in one atomic statement.
	 *
	 * `meta_value = meta_value + n` is evaluated by the database, so two
	 * concurrent views both land. When no row exists yet, add it as unique;
	 * if a concurrent view added it first (the unique add returns false),
	 * repeat the UPDATE so this view still counts.
	 *
	 * F21-04: core's unique add is check-then-insert and the meta tables have
	 * no unique key on (object, key), so two concurrent FIRST views could both
	 * pass the check and insert two rows. The create step therefore runs under
	 * a named lock per counter and repeats the UPDATE inside it first; only the
	 * request that still finds no row inserts one. The hot path (the row
	 * exists) never takes the lock. Where GET_LOCK is unavailable (the SQLite
	 * driver returns no result) or times out, the view is written the unlocked
	 * way rather than dropped or delayed further: a page view must never fail
	 * on a counter, and the hourly merge_duplicate_counters() pass repairs a
	 * duplicate row that this rare path can still create.
	 *
	 * @param string $meta_type 'post' or 'term'.
	 * @param int    $object_id Post or term ID.
	 * @param int    $amount    Views to add (> 0).
	 */
	private static function add_to_count( string $meta_type, int $object_id, int $amount ): void {
		if ( $object_id <= 0 || $amount <= 0 ) {
			return;
		}

		global $wpdb;
		$is_post = 'post' === $meta_type;
		$table   = $is_post ? $wpdb->postmeta : $wpdb->termmeta;
		$column  = $is_post ? 'post_id' : 'term_id';
		$key     = $is_post ? self::POST_META_KEY : self::TERM_META_KEY;

		$updated = self::increment_count( $table, $column, $object_id, $key, $amount );

		if ( 0 === $updated ) {
			$lock   = self::counter_lock_name( $table, $meta_type, $object_id );
			$locked = self::acquire_lock( $lock );
			try {
				if ( $locked ) {
					// Double-checked: a request that held the lock may have created the row, so repeat the increment.
					$updated = self::increment_count( $table, $column, $object_id, $key, $amount );
				}
				if ( 0 === $updated ) {
					$added = $is_post
						? add_post_meta( $object_id, self::POST_META_KEY, $amount, true )
						: add_term_meta( $object_id, self::TERM_META_KEY, $amount, true );
					if ( false === $added || is_wp_error( $added ) ) {
						// A concurrent view created the row first: retry the increment.
						$updated = self::increment_count( $table, $column, $object_id, $key, $amount );
					}
				}
			} finally {
				if ( $locked ) {
					self::release_lock( $lock );
				}
			}
		}

		self::refresh_counter_cache( $meta_type, $object_id, $key, $amount, (int) $updated );
	}

	/**
	 * Add to a counter row with one atomic UPDATE.
	 *
	 * @param string $table     Meta table (postmeta or termmeta).
	 * @param string $column    Object column (post_id or term_id).
	 * @param int    $object_id Post or term ID.
	 * @param string $key       Counter meta key.
	 * @param int    $amount    Views to add.
	 * @return int|false Rows the UPDATE touched (0 when no counter row exists yet), false on a database error.
	 */
	private static function increment_count( string $table, string $column, int $object_id, string $key, int $amount ): int|false {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic counter increment; update_metadata() is a read-modify-write that loses concurrent views. The meta cache is refreshed by the caller.
		return $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET meta_value = meta_value + %d WHERE %i = %d AND meta_key = %s',
				$table,
				$amount,
				$column,
				$object_id,
				$key
			)
		);
	}

	/**
	 * Bring the cached meta of a counted object in line with the counter write.
	 *
	 * Dropping the object's whole `{type}_meta` cache entry makes the render
	 * that follows (the template reads the view count) re-select every meta row
	 * of the post, `dpma_changelog` included. Where that is safe the cached
	 * counter is patched in place instead: only without a persistent object
	 * cache (the runtime cache is then request-local, so no other request can
	 * have written the row), only when the UPDATE ran, and only when the cached
	 * entry holds exactly as many counter values as the UPDATE touched rows
	 * (it hits every duplicate row, F21-04). Anything else is dropped, as before.
	 * A row created by add_post_meta() / add_term_meta() clears its own cache.
	 *
	 * @param string $meta_type    'post' or 'term'.
	 * @param int    $object_id    Post or term ID.
	 * @param string $key          Counter meta key.
	 * @param int    $amount       Views just added.
	 * @param int    $rows_updated Rows the counter UPDATE touched (0 when it created the row).
	 */
	private static function refresh_counter_cache( string $meta_type, int $object_id, string $key, int $amount, int $rows_updated ): void {
		$group = $meta_type . '_meta';

		if ( $rows_updated > 0 && ! wp_using_ext_object_cache() ) {
			$cached = wp_cache_get( $object_id, $group );
			if ( is_array( $cached ) && isset( $cached[ $key ] ) && is_array( $cached[ $key ] ) && count( $cached[ $key ] ) === $rows_updated ) {
				$cached[ $key ] = array_map(
					static fn( $value ): string => (string) ( (int) $value + $amount ),
					$cached[ $key ]
				);
				wp_cache_set( $object_id, $cached, $group );
				return;
			}
		}

		wp_cache_delete( $object_id, $group );
	}

	/**
	 * Name of the lock that serialises creating one counter row.
	 *
	 * MySQL lock names are server-wide, so the meta table (hashed to stay
	 * under the 64-character limit) keeps two sites of a network, whose post
	 * IDs overlap, from waiting on each other.
	 *
	 * @param string $table     Meta table.
	 * @param string $meta_type 'post' or 'term'.
	 * @param int    $object_id Post or term ID.
	 * @return string
	 */
	private static function counter_lock_name( string $table, string $meta_type, int $object_id ): string {
		return 'dpma_vc_' . $meta_type . '_' . substr( md5( $table ), 0, 12 ) . '_' . $object_id;
	}

	/**
	 * Take a named database lock.
	 *
	 * @param string $name Lock name.
	 * @return bool True only when this connection now holds the lock; false on a timeout, an error, or a database without GET_LOCK.
	 */
	private static function acquire_lock( string $name ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock (prepared); a lock state must never be cached. No Core API for advisory locks.
		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $name, self::CREATE_LOCK_TIMEOUT ) );

		return null !== $result && 1 === (int) $result;
	}

	/**
	 * Release a named database lock this connection holds.
	 *
	 * @param string $name Lock name.
	 */
	private static function release_lock( string $name ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Releases the named lock taken in acquire_lock() (prepared); nothing to cache.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $name ) );
	}

	/**
	 * Merge duplicate view-counter rows left by concurrent first views (F21-04).
	 *
	 * Runs on the hourly flush. It repairs rows created before the create lock
	 * existed and any the lock-less fallback in add_to_count() still creates.
	 *
	 * @return void
	 */
	private static function merge_duplicate_counters(): void {
		global $wpdb;
		self::merge_duplicates_in( 'post', $wpdb->postmeta, 'post_id', self::POST_META_KEY );
		self::merge_duplicates_in( 'term', $wpdb->termmeta, 'term_id', self::TERM_META_KEY );
	}

	/**
	 * Collapse each object's duplicate counter rows in one meta table.
	 *
	 * The rows are NOT summed. Every view after the race ran the counter
	 * UPDATE, which matches every row of the object, so each row already holds
	 * all of those views; a row differs from the others only by the amount it
	 * was created with, which is at least one view. The exact total is the
	 * largest row plus the creating amount of each other row; the creating
	 * amounts are not stored, so each removed row adds one, its smallest
	 * possible value. That is exact for the usual race (two single views) and
	 * never counts a view twice.
	 *
	 * Concurrency: the largest row is kept, so a view landing mid-merge is
	 * already in it; each extra row is deleted by ID and only the rows this
	 * pass actually deleted are added, so two overlapping passes add once.
	 * Idempotent: an object with one row is never selected.
	 *
	 * @param string $meta_type 'post' or 'term'.
	 * @param string $table     Meta table.
	 * @param string $column    Object ID column.
	 * @param string $key       Counter meta key.
	 * @return void
	 */
	private static function merge_duplicates_in( string $meta_type, string $table, string $column, string $key ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Hourly repair scan (prepared; identifiers via %i) on the indexed meta_key; a duplicate-row census has no Core API and must read the table, not a cache.
		$object_ids = $wpdb->get_col( $wpdb->prepare( 'SELECT %i FROM %i WHERE meta_key = %s GROUP BY %i HAVING COUNT(*) > 1 LIMIT %d', $column, $table, $key, $column, self::MERGE_BATCH ) );

		foreach ( array_map( 'intval', (array) $object_ids ) as $object_id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads one object's duplicate counter rows by meta_id (prepared); get_metadata() returns values without their row IDs.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT meta_id, meta_value FROM %i WHERE %i = %d AND meta_key = %s ORDER BY meta_id ASC', $table, $column, $object_id, $key ) );
			if ( ! is_array( $rows ) || count( $rows ) < 2 ) {
				continue;
			}

			$keeper = 0;
			$most   = -1;
			foreach ( $rows as $row ) {
				if ( (int) $row->meta_value > $most ) {
					$most   = (int) $row->meta_value;
					$keeper = (int) $row->meta_id;
				}
			}

			$removed = 0;
			foreach ( $rows as $row ) {
				if ( (int) $row->meta_id === $keeper ) {
					continue;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Deletes one duplicate counter row by meta_id (prepared); delete_metadata() cannot target one of several rows with equal values. The meta cache is cleared below.
				$removed += (int) $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_id = %d AND %i = %d AND meta_key = %s', $table, (int) $row->meta_id, $column, $object_id, $key ) );
			}

			if ( $removed > 0 ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Atomic add to the kept row by meta_id (prepared), so a concurrent view is not overwritten. The meta cache is cleared below.
				$wpdb->query( $wpdb->prepare( 'UPDATE %i SET meta_value = meta_value + %d WHERE meta_id = %d', $table, $removed, $keeper ) );
			}

			wp_cache_delete( $object_id, $meta_type . '_meta' );
		}
	}

	/**
	 * Write one analytics row to dpma_view_logs.
	 *
	 * @param array<string,mixed> $row Row from build_log_row().
	 */
	private function insert_log_row( array $row ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Single-row write to the plugin-owned dpma_view_logs table; no Core API for custom tables and nothing to cache.
		$wpdb->insert(
			$wpdb->prefix . 'dpma_view_logs',
			array(
				'post_id'   => (int) $row['post_id'],
				'user_id'   => (int) $row['user_id'],
				'user_role' => (string) $row['user_role'],
				'viewed_at' => (string) $row['viewed_at'],
			),
			array( '%d', '%d', '%s', '%s' )
		);
	}

	/**
	 * Add one view to a counter buffered in the persistent object cache.
	 *
	 * Counters live in numbered generations. The open generation takes the
	 * writes; each flush closes it and drains the generation it closed one
	 * flush earlier, so no request is still writing to what it drains. The
	 * first view of an object in a generation (the one whose wp_cache_add()
	 * creates the counter) records the object in the generation's index under
	 * a slot from wp_cache_incr(): every write is atomic, none rewrites a list.
	 *
	 * @param string $meta_type 'post' or 'term'.
	 * @param int    $object_id Post or term ID.
	 * @return bool False when the cache did not take the increment; the caller writes it to the database instead.
	 */
	private function increment_cached( string $meta_type, int $object_id ): bool {
		$generation = self::open_generation();
		if ( $generation <= 0 ) {
			return false;
		}

		$prefix = 'g' . $generation . ':';
		$target = ( 'post' === $meta_type ? 'p' : 't' ) . ':' . $object_id;

		if ( wp_cache_add( $prefix . $target, 0, self::CACHE_GROUP, self::CACHE_TTL ) ) {
			wp_cache_add( $prefix . 'n', 0, self::CACHE_GROUP, self::CACHE_TTL );
			$slot = wp_cache_incr( $prefix . 'n', 1, self::CACHE_GROUP );
			if ( false === $slot || ! wp_cache_set( $prefix . 'i:' . (int) $slot, $target, self::CACHE_GROUP, self::CACHE_TTL ) ) {
				// An unindexed counter would never be drained: drop it so the
				// next view creates and indexes it again.
				wp_cache_delete( $prefix . $target, self::CACHE_GROUP );
				return false;
			}
		}

		return false !== wp_cache_incr( $prefix . $target, 1, self::CACHE_GROUP );
	}

	/**
	 * The generation buffered counters are currently written to.
	 *
	 * @return int Generation number, or 0 when the cache holds none.
	 */
	private static function open_generation(): int {
		$generation = wp_cache_get( 'gen', self::CACHE_GROUP );
		if ( false === $generation ) {
			wp_cache_add( 'gen', 1, self::CACHE_GROUP );
			$generation = wp_cache_get( 'gen', self::CACHE_GROUP );
		}
		return max( 0, (int) $generation );
	}

	/**
	 * Cron callback: drain the buffered counters of every closed generation.
	 *
	 * The generation that was open until this tick is closed here and drained
	 * on the next one, so a request that read the generation number just
	 * before the switch has long finished writing when its counts are read.
	 * Then merge any duplicate counter rows (F21-04).
	 */
	public function flush_on_schedule(): void {
		$this->drain_cached_counts( false );
		self::merge_duplicate_counters();
	}

	/**
	 * Write every buffered view to the database now, the open generation
	 * included. Deactivator::deactivate() calls this before it unschedules
	 * the flush event so buffered counts are not stranded.
	 */
	public function flush_view_buffer(): void {
		$this->drain_cached_counts( true );
	}

	/**
	 * Drain buffered counters from the persistent object cache into meta.
	 *
	 * @param bool $include_open Also drain the generation that was open until now.
	 */
	private function drain_cached_counts( bool $include_open ): void {
		if ( ! wp_using_ext_object_cache() ) {
			return;
		}

		// One drain at a time; a second one would count the same generation twice.
		if ( ! wp_cache_add( 'drain_lock', 1, self::CACHE_GROUP, 5 * MINUTE_IN_SECONDS ) ) {
			return;
		}

		$open = self::open_generation();
		if ( $open <= 0 ) {
			wp_cache_delete( 'drain_lock', self::CACHE_GROUP );
			return;
		}

		// Close the open generation: views from here on go to the next one.
		if ( false === wp_cache_incr( 'gen', 1, self::CACHE_GROUP ) ) {
			wp_cache_delete( 'drain_lock', self::CACHE_GROUP );
			return;
		}

		$drained = wp_cache_get( 'drained', self::CACHE_GROUP );
		// A missing marker, or one ahead of the generation (the cache lost 'gen'
		// and restarted it), means only the generation before this one can
		// still hold counts. Drained generations were deleted, so re-reading
		// one counts nothing twice.
		$from = ( false === $drained || (int) $drained >= $open ) ? max( 1, $open - 1 ) : (int) $drained + 1;
		$from = max( $from, $open - self::MAX_DRAIN_GENERATIONS );
		$to   = $include_open ? $open : $open - 1;

		for ( $generation = $from; $generation <= $to; $generation++ ) {
			$this->drain_generation( $generation );
		}
		if ( $to >= $from ) {
			wp_cache_set( 'drained', $to, self::CACHE_GROUP );
		}

		wp_cache_delete( 'drain_lock', self::CACHE_GROUP );
	}

	/**
	 * Write one generation's buffered counters to meta and delete its keys.
	 *
	 * @param int $generation Generation number.
	 */
	private function drain_generation( int $generation ): void {
		$prefix = 'g' . $generation . ':';
		$slots  = (int) wp_cache_get( $prefix . 'n', self::CACHE_GROUP );
		$keys   = array( $prefix . 'n' );

		$posts = array();
		$terms = array();
		for ( $first = 1; $first <= $slots; $first += self::DRAIN_CHUNK ) {
			$index_keys = array();
			$last       = min( $slots, $first + self::DRAIN_CHUNK - 1 );
			for ( $slot = $first; $slot <= $last; $slot++ ) {
				$index_keys[] = $prefix . 'i:' . $slot;
			}
			$keys = array_merge( $keys, $index_keys );

			// The same object can be indexed twice if its counter was evicted and re-created.
			$targets = array_unique( array_filter( wp_cache_get_multiple( $index_keys, self::CACHE_GROUP ), 'is_string' ) );
			$counts  = wp_cache_get_multiple(
				array_map( static fn( string $target ): string => $prefix . $target, $targets ),
				self::CACHE_GROUP
			);
			foreach ( $targets as $target ) {
				$keys[] = $prefix . $target;
				$amount = (int) ( $counts[ $prefix . $target ] ?? 0 );
				if ( $amount <= 0 ) {
					continue;
				}
				list( $kind, $id ) = explode( ':', $target, 2 );
				if ( 'p' === $kind ) {
					$posts[ (int) $id ] = ( $posts[ (int) $id ] ?? 0 ) + $amount;
				} else {
					$terms[ (int) $id ] = ( $terms[ (int) $id ] ?? 0 ) + $amount;
				}
			}
		}

		$this->write_counts( $posts, $terms );
		wp_cache_delete_multiple( $keys, self::CACHE_GROUP );
	}

	/**
	 * Add drained view counts to post and term meta.
	 *
	 * A post or term deleted after it was viewed gets no counter: an orphan
	 * meta row would never be cleaned up, not even by a full-removal uninstall.
	 *
	 * @param array<int,int> $posts Views per post ID.
	 * @param array<int,int> $terms Views per term ID.
	 */
	private function write_counts( array $posts, array $terms ): void {
		if ( ! empty( $posts ) ) {
			_prime_post_caches( array_keys( $posts ), false, false );
		}
		foreach ( $posts as $post_id => $increment ) {
			if ( null === get_post( $post_id ) ) {
				continue;
			}
			self::add_to_count( 'post', $post_id, $increment );
		}

		if ( ! empty( $terms ) ) {
			// One query for the terms' own rows; the counters are written with
			// direct SQL, so their meta is not read and is not primed.
			_prime_term_caches( array_keys( $terms ), false );
		}
		foreach ( $terms as $term_id => $increment ) {
			$term = get_term( $term_id );
			if ( ! $term || is_wp_error( $term ) ) {
				continue;
			}
			self::add_to_count( 'term', $term_id, $increment );
		}
	}

	/**
	 * Add view column to post list tables.
	 *
	 * @param array $columns Existing columns.
	 * @return array Modified columns.
	 */
	public function add_post_column( array $columns ): array {
		if ( isset( $columns['dpma_view_count'] ) ) {
			return $columns;
		}

		return $this->insert_column_before( $columns, 'date', 'dpma_view_count', __( 'Views', 'dantian-policy-management' ) );
	}

	/**
	 * Insert a column before a target key.
	 *
	 * @param array  $columns Column map.
	 * @param string $target  Target column key.
	 * @param string $key     New column key.
	 * @param string $label   Column label.
	 * @return array
	 */
	private function insert_column_before( array $columns, string $target, string $key, string $label ): array {
		$result = array();
		foreach ( $columns as $column_key => $column_label ) {
			if ( $column_key === $target ) {
				$result[ $key ] = $label;
			}
			$result[ $column_key ] = $column_label;
		}

		if ( ! isset( $result[ $key ] ) ) {
			$result[ $key ] = $label;
		}

		return $result;
	}

	/**
	 * Register sortable column key.
	 *
	 * @param array $columns Sortable columns.
	 * @return array
	 */
	public function register_sortable_column( array $columns ): array {
		// desc-first: the first click on the header shows the most-viewed documents.
		$columns['dpma_view_count'] = array( 'dpma_view_count', true );
		return $columns;
	}

	/**
	 * Render value for view column.
	 *
	 * @param string $column Column name.
	 * @param int    $post_id Post ID.
	 */
	public function render_post_column( string $column, int $post_id ): void {
		if ( 'dpma_view_count' !== $column ) {
			return;
		}

		$count = self::get_view_count( $post_id );
		echo '<span class="dpma-admin-view-count">' . esc_html( number_format_i18n( $count ) ) . '</span>';
	}

	/**
	 * Add view column to taxonomy tables.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_taxonomy_column( array $columns ): array {
		if ( isset( $columns['dpma_view_count'] ) ) {
			return $columns;
		}

		$columns['dpma_view_count'] = __( 'Views', 'dantian-policy-management' );
		return $columns;
	}

	/**
	 * Render taxonomy view count column.
	 *
	 * @param string $content  Column content.
	 * @param string $column   Column key.
	 * @param int    $term_id  Term ID.
	 * @return string Column content.
	 */
	public function render_taxonomy_column( string $content, string $column, int $term_id ): string {
		if ( 'dpma_view_count' !== $column ) {
			return $content;
		}

		$count = self::get_term_view_count( $term_id );
		return esc_html( number_format_i18n( $count ) );
	}

	/**
	 * Apply sorting when admin requests views column.
	 *
	 * @param \WP_Query $query Query object.
	 */
	public function apply_admin_sorting( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}

		$post_type = $query->get( 'post_type' );
		if ( ! in_array( $post_type, array_keys( $this->get_taxonomy_map() ), true ) ) {
			return;
		}

		if ( 'dpma_view_count' !== $query->get( 'orderby' ) ) {
			return;
		}

		// F21-08 / S58-01: `meta_key` + `meta_value_num` adds an INNER JOIN on the
		// meta row, which removes every document that has never been viewed, and an
		// EXISTS / NOT EXISTS pair joins the key alone, so an unviewed document sorts
		// on a stray row. Meta_Sort orders by a subquery on the document's own row
		// instead (no JOIN, no GROUP BY): an unviewed document sorts as zero views,
		// every document stays listed, and the requested direction applies. `orderby`
		// and any meta filter another component set stay as they are.
		$order = 'ASC' === strtoupper( (string) $query->get( 'order' ) ) ? 'ASC' : 'DESC';

		$query->set(
			Meta_Sort::QUERY_VAR,
			array(
				'key'   => self::POST_META_KEY,
				'order' => $order,
				'then'  => 'post_date DESC',
			)
		);
	}

	/**
	 * Get view count for a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	public static function get_view_count( int $post_id ): int {
		return absint( get_post_meta( $post_id, self::POST_META_KEY, true ) );
	}

	/**
	 * Get view count for a taxonomy term.
	 *
	 * @param int $term_id Term ID.
	 * @return int
	 */
	public static function get_term_view_count( int $term_id ): int {
		return absint( get_term_meta( $term_id, self::TERM_META_KEY, true ) );
	}
}
