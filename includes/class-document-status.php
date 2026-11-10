<?php
/**
 * Document Status — single definition of "active" vs retired documents.
 *
 * WS6-A (2026-06-12): `archived` and `superseded` both mean "no longer the
 * in-force policy". They behave identically for visibility — excluded from the
 * default hub listing, default search (REST + WP_Query), compliance KPIs, new
 * acknowledgement targeting, and page-gating resolution — and differ only in
 * meaning: superseded names a replacing document; archived has no replacement.
 * The clause gate, the retired-document set (retired_document_ids()) and is_active()
 * read every status row and fail closed; the meta_query form (active_meta_query())
 * relies on a document carrying one row.
 * Retired documents stay reachable by direct URL (with their status banner)
 * and remain fully visible in wp-admin.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Document_Status
 */
class Document_Status {

	/**
	 * Statuses that mean "no longer the in-force policy".
	 *
	 * @var string[]
	 */
	public const INACTIVE_STATUSES = array( 'archived', 'superseded' );

	/**
	 * The document meta {@see is_active()} and {@see is_actionable()} read — and
	 * only those (F-S48-01). Acknowledgements::ACK_PREDICATE_META_KEYS includes it,
	 * and a unit test fails when a reader here starts reading another key.
	 */
	public const PREDICATE_META_KEYS = array( 'dpma_document_status', 'dpma_effective_from' );

	/**
	 * Transient holding {@see retired_document_ids()}.
	 */
	private const RETIRED_IDS_TRANSIENT = 'dpma_retired_doc_ids';

	/**
	 * Request memo of {@see retired_document_ids()}, for the current site.
	 *
	 * The set is the same for every viewer: the status gate is not a visibility rule.
	 *
	 * @var int[]|null
	 */
	private static ?array $retired_ids = null;

	/**
	 * Singleton instance.
	 *
	 * @var Document_Status|null
	 */
	private static ?Document_Status $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return Document_Status
	 */
	public static function instance(): Document_Status {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		// Central exclusion: every non-admin, non-singular query on the document
		// CPT (hub get_posts, REST search/collections, cron targeting) drops
		// retired documents.
		//
		// PF-F33-1 — decided at clause time, when every pre_get_posts callback
		// has finished shaping the query, as one correlated NOT EXISTS (no
		// meta_query, so no unkeyed postmeta join and no GROUP BY; F-S22-02 — no
		// join at all, so duplicate status rows cannot multiply the result).
		add_filter( 'posts_where', array( $this, 'add_active_status_where' ), 10, 2 );
		// A query run with suppress_filters (get_posts()) never reaches those
		// filters, so S42-02 takes the cached retired-document set out of its ID
		// vars instead. Priority 11 — after Visibility's effective-date fallback
		// (10) and Page_Gating's search guard (10), which merges into the same
		// post__not_in.
		add_action( 'pre_get_posts', array( $this, 'filter_inactive_documents' ), 11 );

		add_action( 'added_post_meta', array( __CLASS__, 'forget_retired_ids_on_meta_write' ), 10, 3 );
		add_action( 'updated_post_meta', array( __CLASS__, 'forget_retired_ids_on_meta_write' ), 10, 3 );
		add_action( 'deleted_post_meta', array( __CLASS__, 'forget_retired_ids_on_meta_write' ), 10, 3 );
		add_action( 'switch_blog', array( __CLASS__, 'flush_site_memo' ) );
	}

	/**
	 * Whether a document is the in-force version (not archived/superseded).
	 *
	 * Fails closed like the clause gate (add_active_status_where()): `(post_id,
	 * meta_key)` is not unique, so every status row is read and any one that marks the
	 * document inactive makes it inactive. Reading only the first row answered
	 * "active" for a document carrying `active` and `archived` rows.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public static function is_active( int $post_id ): bool {
		// get_post_meta() with $single false returns every row (false for an unknown post).
		foreach ( (array) get_post_meta( $post_id, 'dpma_document_status', false ) as $status ) {
			if ( is_scalar( $status ) && in_array( (string) $status, self::INACTIVE_STATUSES, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a document is actionable: a published document of the configured
	 * type that is the in-force version (not archived or superseded) and is in
	 * effect (no `dpma_effective_from` still ahead).
	 *
	 * The one document-level answer to "may anyone be asked to act on this
	 * document now?" — owe or record an acknowledgement, be reminded or
	 * escalated about it, attest it, suggest an edit to it. The write gate
	 * (Acknowledgements::document_accepts_acknowledgement()), the obligation
	 * predicate (Acknowledgements::user_must_acknowledge(), and through it every
	 * outstanding list, reminder and escalation), owner attestation and edit
	 * suggestions ask it, so none of them can drift from the others.
	 *
	 * It reads the post row and two meta keys: a caller looping over many
	 * documents primes the posts (_prime_post_caches()) and their meta
	 * (update_meta_cache()) first.
	 *
	 * @param \WP_Post|int $post Document or its ID.
	 * @return bool
	 */
	public static function is_actionable( $post ): bool {
		$post = get_post( $post );
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		if ( Content_Keys::document() !== $post->post_type ) {
			return false;
		}

		// Draft, pending, scheduled, private and trashed documents are not in force.
		if ( 'publish' !== $post->post_status ) {
			return false;
		}

		if ( ! self::is_active( (int) $post->ID ) ) {
			return false;
		}

		return ! Visibility::is_future_effective_date( (string) get_post_meta( (int) $post->ID, 'dpma_effective_from', true ) );
	}

	/**
	 * Meta_query clause matching only active documents.
	 *
	 * Active = no status meta, empty status, or explicit 'active'.
	 *
	 * This form relies on a document carrying ONE status row: WP_Meta_Query cannot say
	 * "no row with a value in the list" (`NOT EXISTS` ignores the value), so a document
	 * with an inactive row beside an active one matches here. Every plugin writer uses
	 * update_post_meta() without a previous value, which rewrites all rows of the key
	 * and so keeps the invariant. The clause gate (add_active_status_where()), the
	 * retired-document set (retired_document_ids()) and is_active() read every row and
	 * fail closed; use them where a stray second row must not count as active.
	 *
	 * The central gate uses this form only when the set cannot be read
	 * (filter_inactive_documents()): it costs an unkeyed postmeta join and a GROUP BY.
	 *
	 * @return array
	 */
	public static function active_meta_query(): array {
		return array(
			'relation' => 'OR',
			array(
				'key'     => 'dpma_document_status',
				'compare' => 'NOT EXISTS',
			),
			array(
				'key'     => 'dpma_document_status',
				'value'   => self::INACTIVE_STATUSES,
				'compare' => 'NOT IN',
			),
		);
	}

	/**
	 * WS6-B1 — default risk → cadence matrix.
	 *
	 * Per-tier keys:
	 * review_cycle: suggested review interval in days (seeds the per-document
	 * field; the author's hand-set value always wins).
	 * reminder_days: pre-due acknowledgement reminder lead days for documents
	 * in this tier (replaces the flat global set; the global
	 * `dpma_ack_reminder_days` remains the fallback for unrated documents).
	 * overdue_every: repeat-after-due reminder interval in days (0 = off).
	 *
	 * @var array<string, array{review_cycle:int, reminder_days:int[], overdue_every:int}>
	 */
	private const DEFAULT_CADENCE = array(
		'critical' => array(
			'review_cycle'  => 182,
			'reminder_days' => array( 30, 14, 7, 1 ),
			'overdue_every' => 3,
		),
		'high'     => array(
			'review_cycle'  => 365,
			'reminder_days' => array( 30, 7, 1 ),
			'overdue_every' => 7,
		),
		'medium'   => array(
			'review_cycle'  => 548,
			'reminder_days' => array( 30, 7 ),
			'overdue_every' => 14,
		),
		'low'      => array(
			'review_cycle'  => 730,
			'reminder_days' => array( 14 ),
			'overdue_every' => 0,
		),
	);

	/**
	 * The four risk tiers the cadence matrix carries, in display order.
	 *
	 * @return string[]
	 */
	public static function risk_tiers(): array {
		return array_keys( self::DEFAULT_CADENCE );
	}

	/**
	 * Parse a submitted whole number, or null when it is not one in $min..$max.
	 *
	 * The WordPress absint() is abs( (int) ), so it quietly turns "-30" into 30, "7.5"
	 * into 7 and "7abc" into 7: the stored value differs from what was typed
	 * (F-S13-01). This accepts only an integer, or a string of digits (surrounding
	 * space and leading zeros allowed: "07"), inside the range; anything else is null
	 * so the caller can leave the field out and let the default apply.
	 *
	 * @param mixed $value Submitted value.
	 * @param int   $min   Lowest accepted value.
	 * @param int   $max   Highest accepted value.
	 * @return int|null
	 */
	public static function parse_int_in_range( $value, int $min, int $max ): ?int {
		if ( is_int( $value ) ) {
			$number = $value;
		} elseif ( is_string( $value ) && 1 === preg_match( '/^\d{1,9}$/', trim( $value ) ) ) {
			$number = (int) trim( $value );
		} else {
			return null;
		}

		return ( $number >= $min && $number <= $max ) ? $number : null;
	}

	/**
	 * The one definition of a valid reminder-day list, shared by the plain reminder
	 * settings and the risk-cadence matrix (the settings sanitiser and this class's
	 * read side).
	 *
	 * Days are whole numbers 1-365 ({@see self::parse_int_in_range()}): a negative, a
	 * decimal, a malformed entry or a nested array is skipped, not coerced to some
	 * other day. The list is de-duplicated and reindexed so the stored value is always
	 * a list (gapped keys JSON-encode as an object in the settings export). Order is
	 * kept; a caller that wants it sorted does so itself.
	 *
	 * @param array<int|string,mixed> $raw Submitted entries.
	 * @return int[]
	 */
	public static function normalise_day_list( array $raw ): array {
		$days = array();
		foreach ( $raw as $day ) {
			$day = self::parse_int_in_range( $day, 1, 365 );
			if ( null !== $day ) {
				$days[] = $day;
			}
		}

		return array_values( array_unique( $days ) );
	}

	/**
	 * The valid fields of one tier's cadence row — the contract the settings sanitiser
	 * and the read side (saved option, filtered value) both apply, so neither can accept
	 * what the other refuses.
	 *
	 * The review_cycle is 1-3650, overdue_every 0-365 and reminder_days a unique,
	 * descending list of 1-365 (a scalar is read as a comma-separated list). A field that is absent,
	 * blank, out of range, negative or not a number is left out of the result so the
	 * caller's default applies; it is never clamped or mirrored to another number
	 * (F-S13-01). A typed `0` is a value: `0` in overdue_every turns the repeat off and
	 * `0` in reminder_days gives an empty list (no pre-due reminders for the tier); a
	 * reminder_days list with no valid day and no typed `0` is left out like any other
	 * invalid field.
	 *
	 * @param mixed $row Candidate row (posted, saved or filtered).
	 * @return array{review_cycle?:int, reminder_days?:int[], overdue_every?:int}
	 */
	public static function validate_cadence_row( $row ): array {
		if ( ! is_array( $row ) ) {
			return array();
		}

		$out = array();

		$review_cycle = self::parse_int_in_range( $row['review_cycle'] ?? null, 1, 3650 );
		if ( null !== $review_cycle ) {
			$out['review_cycle'] = $review_cycle;
		}

		$days_raw = $row['reminder_days'] ?? null;
		$is_blank = null === $days_raw || ( is_string( $days_raw ) && '' === trim( $days_raw ) );
		if ( ! $is_blank && ( is_array( $days_raw ) || is_scalar( $days_raw ) ) ) {
			$list = is_array( $days_raw ) ? $days_raw : explode( ',', (string) $days_raw );
			$days = self::normalise_day_list( $list );
			// An empty result is an explicit "no reminders" only when every entry was a
			// typed zero (or the list was already stored empty); otherwise the field has
			// no valid day and is left out, so the tier default applies.
			$zero = array() === array_filter(
				$list,
				static fn ( $day ): bool => 0 !== self::parse_int_in_range( $day, 0, 0 )
			);
			if ( array() !== $days || $zero ) {
				rsort( $days );
				$out['reminder_days'] = $days;
			}
		}

		$overdue_every = self::parse_int_in_range( $row['overdue_every'] ?? null, 0, 365 );
		if ( null !== $overdue_every ) {
			$out['overdue_every'] = $overdue_every;
		}

		return $out;
	}

	/**
	 * One tier's row, validated field by field ({@see self::validate_cadence_row()}): a
	 * non-array row, or a field that is absent or invalid, takes the default for that
	 * tier.
	 *
	 * @param mixed $row      Candidate row (saved option or filtered value).
	 * @param array $defaults The tier's defaults.
	 * @return array{review_cycle:int, reminder_days:int[], overdue_every:int}
	 */
	private static function coerce_cadence_row( $row, array $defaults ): array {
		$valid = self::validate_cadence_row( $row );

		return array(
			'review_cycle'  => $valid['review_cycle'] ?? $defaults['review_cycle'],
			'reminder_days' => $valid['reminder_days'] ?? $defaults['reminder_days'],
			'overdue_every' => $valid['overdue_every'] ?? $defaults['overdue_every'],
		);
	}

	/**
	 * The effective risk → cadence matrix (option over defaults, filterable).
	 *
	 * The per-tier coercion runs on the saved option and again on the filtered
	 * value (F-S22-01): consumers read the result raw, and a callback may return a
	 * scalar `reminder_days` or a non-array row. A tier the filter omits keeps its
	 * pre-filter row; a tier it adds is dropped.
	 *
	 * @return array<string, array{review_cycle:int, reminder_days:int[], overdue_every:int}>
	 */
	public static function get_cadence_matrix(): array {
		$saved = get_option( 'dpma_risk_cadence_matrix', array() );
		$saved = is_array( $saved ) ? $saved : array();

		$matrix = array();
		foreach ( self::DEFAULT_CADENCE as $tier => $defaults ) {
			$matrix[ $tier ] = self::coerce_cadence_row( $saved[ $tier ] ?? null, $defaults );
		}

		/**
		 * Filter the effective risk cadence matrix.
		 *
		 * @param array $matrix Tier => { review_cycle, reminder_days, overdue_every }.
		 */
		$filtered = apply_filters( 'dpma_risk_cadence_matrix', $matrix );
		if ( ! is_array( $filtered ) ) {
			return $matrix;
		}

		$result = array();
		foreach ( self::DEFAULT_CADENCE as $tier => $defaults ) {
			$result[ $tier ] = is_array( $filtered[ $tier ] ?? null )
				? self::coerce_cadence_row( $filtered[ $tier ], $matrix[ $tier ] )
				: $matrix[ $tier ];
		}

		return $result;
	}

	/**
	 * A document's risk tier ('critical'|'high'|'medium'|'low'|'unrated').
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	public static function get_tier( int $post_id ): string {
		$risk = (string) get_post_meta( $post_id, 'dpma_risk_rating', true );
		return isset( self::DEFAULT_CADENCE[ $risk ] ) ? $risk : 'unrated';
	}

	/**
	 * Whether a query gets the archived/superseded exclusion.
	 *
	 * Admin screens see everything and singular requests are reachable (status
	 * banner renders).
	 *
	 * F5-06 — same scope test as the effective-date gate, via the same
	 * predicate, so this gate cannot inherit a blind spot the other one has
	 * fixed. A bare in_array() was false for core search and the feed, which
	 * is exactly where the class docblock promises archived/superseded
	 * documents are excluded.
	 *
	 * A scan that asks the read rule of each row is left to it
	 * ({@see Visibility::ROW_CHECKED_SCAN}): a retired document with a change
	 * waiting stays in the approvals queue the wp-admin bar counts it for.
	 *
	 * @param \WP_Query $query Query.
	 * @return bool
	 */
	private function status_gate_applies( \WP_Query $query ): bool {
		if ( is_admin() || $query->is_singular() || $query->get( Visibility::ROW_CHECKED_SCAN ) ) {
			return false;
		}

		return Visibility::instance()->query_in_scope(
			$query,
			array( Content_Keys::document() ),
			$query->is_main_query() || (bool) $query->get( 'dpma_apply_visibility' )
		);
	}

	/**
	 * PF-F33-1 — the archived/superseded exclusion's WHERE condition: a
	 * document passes unless a status row marks it inactive. Scoped by post
	 * type, so the other types a search returns pass.
	 *
	 * F-S22-02 — a correlated anti-join, not a LEFT JOIN. `(post_id, meta_key)`
	 * is not unique, so a join multiplies a post that carries two status rows and
	 * answers permissively when they disagree. NOT EXISTS reads the same index,
	 * never multiplies, and fails closed: any inactive row hides the document.
	 *
	 * @param string    $where WHERE clause.
	 * @param \WP_Query $query Query object.
	 * @return string
	 */
	public function add_active_status_where( string $where, \WP_Query $query ): string {
		if ( ! $this->status_gate_applies( $query ) ) {
			return $where;
		}

		global $wpdb;

		return $where . $wpdb->prepare(
			' AND ( %i.post_type <> %s OR ',
			$wpdb->posts,
			Content_Keys::document()
		) . self::not_inactive_where( $wpdb->posts ) . ' )';
	}

	/**
	 * The condition "no status row marks this document inactive", as SQL.
	 *
	 * One correlated anti-join shared by the front-end clause gate
	 * (add_active_status_where()) and the Documents list's Active filter, so both
	 * read the same rows the same way. It joins nothing and never multiplies a post.
	 *
	 * @param string $posts_table The posts table (or its alias) the subquery correlates to.
	 * @return string A prepared `NOT EXISTS ( ... )` condition, without a leading AND.
	 */
	public static function not_inactive_where( string $posts_table ): string {
		global $wpdb;

		return $wpdb->prepare(
			'NOT EXISTS ( SELECT 1 FROM %i AS dpma_status WHERE dpma_status.post_id = %i.ID'
				. ' AND dpma_status.meta_key = %s AND dpma_status.meta_value IN ( '
				. implode( ', ', array_fill( 0, count( self::INACTIVE_STATUSES ), '%s' ) ) . ' ) )',
			array_merge(
				array( $wpdb->postmeta, $posts_table, 'dpma_document_status' ),
				self::INACTIVE_STATUSES
			)
		);
	}

	/**
	 * The IDs of every retired document on this site: those with a status row in
	 * {@see self::INACTIVE_STATUSES}, whatever other status rows they carry.
	 *
	 * Read straight from the tables because get_posts() would re-enter the gate this
	 * set feeds. Held for the request and in a transient, dropped on any write to the
	 * status key ({@see self::forget_retired_ids_on_meta_write()}), so a write outside
	 * the metadata API (a raw SQL import) is seen when the transient expires.
	 *
	 * @return int[]|null The IDs, or null when they could not be read. A failed read is
	 *                    not "nothing is retired", so it is neither held nor cached.
	 */
	public static function retired_document_ids(): ?array {
		if ( null !== self::$retired_ids ) {
			return self::$retired_ids;
		}

		$cached = get_transient( self::RETIRED_IDS_TRANSIENT );
		if ( is_array( $cached ) ) {
			self::$retired_ids = $cached;
			return $cached;
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One read of the retired ids straight from postmeta joined to posts: get_posts() would re-enter the visibility gate this set feeds (see the docblock). The result is held for the request and cached in a transient below.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT m.post_id FROM %i AS m INNER JOIN %i AS p ON p.ID = m.post_id'
					. ' WHERE m.meta_key = %s AND m.meta_value IN ( '
					. implode( ', ', array_fill( 0, count( self::INACTIVE_STATUSES ), '%s' ) ) . ' )'
					. ' AND p.post_type = %s',
				array_merge(
					array( $wpdb->postmeta, $wpdb->posts, 'dpma_document_status' ),
					self::INACTIVE_STATUSES,
					array( Content_Keys::document() )
				)
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( '' !== (string) $wpdb->last_error ) {
			return null;
		}

		$ids = array_map( 'intval', (array) $ids );
		set_transient( self::RETIRED_IDS_TRANSIENT, $ids, DAY_IN_SECONDS );
		self::$retired_ids = $ids;

		return $ids;
	}

	/**
	 * Drop the retired-document set when the status key is written.
	 *
	 * Hooked on added/updated/deleted_post_meta, which delete_post_meta_by_key() and
	 * wp_delete_post() fire as well.
	 *
	 * @param int|int[] $meta_id   Meta row ID, or IDs on delete (unused).
	 * @param int       $object_id Post ID (unused).
	 * @param string    $meta_key  Meta key written.
	 * @return void
	 */
	public static function forget_retired_ids_on_meta_write( $meta_id, $object_id, $meta_key ): void {
		if ( 'dpma_document_status' !== $meta_key ) {
			return;
		}

		self::$retired_ids = null;
		delete_transient( self::RETIRED_IDS_TRANSIENT );
	}

	/**
	 * Forget the memo, which holds one site's post IDs. Hooked to `switch_blog`; the
	 * transient is per site already.
	 *
	 * @return void
	 */
	public static function flush_site_memo(): void {
		self::$retired_ids = null;
	}

	/**
	 * Exclude archived/superseded documents from a query run with
	 * `suppress_filters` (get_posts() sets it), which never reaches
	 * add_active_status_where(). Every other query is
	 * gated at clause time instead, and is left alone here.
	 *
	 * S42-02 — through the query's ID vars, so the query gains no postmeta join and no
	 * GROUP BY, and a document with an inactive row beside an active one is excluded as
	 * the clause gate excludes it. Core reads `post__not_in` only when `post__in` is
	 * empty and takes an empty `post__in` as "no restriction", so a query with a list
	 * loses the retired IDs from it, and one left with nothing matches nothing. A `p`
	 * query needs no branch: it is singular, which status_gate_applies() skips.
	 *
	 * @param \WP_Query $query Current query.
	 */
	public function filter_inactive_documents( \WP_Query $query ): void {
		if ( ! $query->get( 'suppress_filters' ) ) {
			return;
		}

		if ( ! $this->status_gate_applies( $query ) ) {
			return;
		}

		$retired = self::retired_document_ids();

		if ( null === $retired ) {
			// The set could not be read: the gate must not vanish with it.
			// S4-N1 — AND-composed with the caller's meta_query, never appended:
			// appended, a caller's top-level OR made this gate optional.
			Visibility::and_meta_clause( $query, self::active_meta_query() );
			return;
		}

		if ( array() === $retired ) {
			return;
		}

		$post_in = array_filter( array_map( 'intval', (array) $query->get( 'post__in', array() ) ) );
		if ( array() !== $post_in ) {
			$kept = array_values( array_diff( $post_in, $retired ) );
			$query->set( 'post__in', array() === $kept ? array( 0 ) : $kept );
			return;
		}

		$excluded = array_filter( array_map( 'intval', (array) $query->get( 'post__not_in', array() ) ) );
		$query->set( 'post__not_in', array_values( array_unique( array_merge( $excluded, $retired ) ) ) );
	}
}
