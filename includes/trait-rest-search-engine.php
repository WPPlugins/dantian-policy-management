<?php
/**
 * REST API — Search, search logs, fuzzy fallback
 *
 * Extracted from class-rest-api.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

trait REST_API_Search_Trait {
	/**
	 * Get recently viewed documents for the current user.
	 *
	 * Queries the view logs table for distinct post IDs viewed by the current user,
	 * ordered by most recent view first.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function get_recently_viewed( \WP_REST_Request $request ): \WP_REST_Response {
		global $wpdb;

		$user_id = get_current_user_id();
		$count   = min( (int) $request->get_param( 'count' ), 20 );

		$view_logs_table = $wpdb->prefix . 'dpma_view_logs';
		$document_cpt    = Content_Keys::document();

		// Check table exists.
		if ( ! dpma_owned_table_exists( $view_logs_table ) ) {
			return new \WP_REST_Response( array( 'documents' => array() ) );
		}

		// Latest view per post for this user, most recent first. PF-F37-7: the old
		// SELECT DISTINCT post_id ... ORDER BY viewed_at ordered by a column it did not
		// select, which forces a temp table and leaves the order indeterminate.
		// GROUP BY + MAX() is deterministic and reads user_id_idx (user_id, viewed_at).
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Direct query on plugin-owned custom tables that are not object-cacheable.
		$post_ids = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT post_id, MAX(viewed_at) AS last_viewed FROM %i
                 WHERE user_id = %d
                 GROUP BY post_id
                 ORDER BY last_viewed DESC
                 LIMIT %d',
				$view_logs_table,
				$user_id,
				$count * 3 // Over-fetch to account for visibility filtering.
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		if ( empty( $post_ids ) ) {
			return new \WP_REST_Response( array( 'documents' => array() ) );
		}

		// Prime the post rows in a single query so the get_post() calls in the loop
		// below hit the cache instead of issuing one query per id (PERF-2). The
		// response holds only id, title and permalink, so neither terms nor the
		// all-keys meta are loaded; the visibility gate gets its own batch (the
		// audience terms, D-8, and the gate meta keys), not a term query per
		// restricted document. Loop logic (DESC order, visibility filter, count
		// cap) is unchanged. _prime_post_caches is @since 3.4.
		$post_ids = array_map( 'absint', $post_ids );
		_prime_post_caches( $post_ids, false, false );

		$visibility = Visibility::instance();
		$visibility->prime_gate_meta( $post_ids );
		$documents  = array();

		foreach ( $post_ids as $post_id ) {
			$post_id = absint( $post_id );
			$post    = get_post( $post_id );

			if ( ! $post || 'publish' !== $post->post_status || $post->post_type !== $document_cpt ) {
				continue;
			}

			if ( ! $visibility->user_can_view( $post_id ) ) {
				continue;
			}

			// The hub writes the title with textContent; stored titles are
			// entity-encoded, so it is decoded at this JSON boundary.
			$documents[] = array(
				'id'    => $post_id,
				'title' => Json_Text::plain( (string) $post->post_title ),
				'url'   => get_permalink( $post_id ),
			);

			if ( count( $documents ) >= $count ) {
				break;
			}
		}

		return new \WP_REST_Response( array( 'documents' => $documents ) );
	}

	/**
	 * Check if the search logs table exists.
	 *
	 * The shared dpma_owned_table_exists() answers from the activator's verified-
	 * schema stamp (or one memoised probe per request), so this does not keep a
	 * memo of its own.
	 *
	 * @return bool True if table exists.
	 */
	private function search_logs_table_exists(): bool {
		return dpma_owned_table_exists( $this->search_logs_table );
	}

	/**
	 * Search queries already logged in this PHP request, keyed by lower-cased text.
	 *
	 * PV-F-S44-01 — a no-JS results page can render several search boxes, each
	 * running the search route for its own scope; they are one search by one visitor.
	 *
	 * @var array<string,true>
	 */
	private static array $logged_queries = array();

	/**
	 * Depth of the active without_search_logging() scopes; logging is off above 0.
	 *
	 * @var int
	 */
	private static int $search_logging_suspended = 0;

	/**
	 * Run a callable with search logging switched off.
	 *
	 * For a server-side re-run of a search the visitor already made (the no-JS
	 * "Load more" reload fetches the earlier pages again). The scope is a server
	 * call, deliberately not a request parameter or header: any client could
	 * otherwise suppress the analytics. It nests, and it is restored when the
	 * callable throws.
	 *
	 * @since 1.0.0
	 *
	 * @param callable $callback Work to run, normally a rest_do_request() of the search route.
	 * @return mixed What the callable returns.
	 */
	public static function without_search_logging( callable $callback ) {
		++self::$search_logging_suspended;
		try {
			return $callback();
		} finally {
			--self::$search_logging_suspended;
		}
	}

	/**
	 * What a search by the current visitor writes to the search log.
	 *
	 * The one predicate for the collection: log_search() writes by it and the
	 * pre-submit notice (Search_Notice) discloses by it, so what the box says and
	 * what is stored cannot drift apart.
	 *
	 * - `off`:      "Enable Search Logging" is off; nothing is written.
	 * - `identity`: "Track Search User Identity" is on and the visitor is signed
	 *               in; the row carries query, role, time and the user ID.
	 * - `role`:     anyone else; the row carries query, role and time, no user ID.
	 *
	 * @since 1.0.0
	 *
	 * @return string 'off', 'role' or 'identity'.
	 */
	public static function search_logging_mode(): string {
		if ( ! get_option( 'dpma_enable_search_logging', false ) ) {
			return 'off';
		}

		// GDPR-safe default: do NOT link search queries to user identity.
		// Admins who want user-level attribution can enable this in settings.
		if ( get_option( 'dpma_search_log_user_id', false ) && get_current_user_id() > 0 ) {
			return 'identity';
		}

		return 'role';
	}

	/**
	 * Log search query
	 *
	 * Privacy-conscious: stores user role but not IP address.
	 * Gracefully handles missing table schema.
	 *
	 * One row per search, not per route execution (PV-F-S44-01): a page after the
	 * first is the same search loaded further, a query already logged in this
	 * request is not written again, and without_search_logging() skips a re-run.
	 *
	 * @param string $query        Search query.
	 * @param int    $result_count Total matches for the search (the response total, not the
	 *                             rows on this page), the same on a cache hit or miss (F-S49-05).
	 * @param int    $page         Result page the route served; 1 is the search itself.
	 */
	private function log_search( string $query, int $result_count, int $page = 1 ): void {
		if ( $page > 1 || self::$search_logging_suspended > 0 ) {
			return;
		}

		// Check if logging is enabled
		$mode = self::search_logging_mode();
		if ( 'off' === $mode ) {
			return;
		}

		// Gracefully handle missing table - disable logging silently
		if ( ! $this->search_logs_table_exists() ) {
			return;
		}

		$logged_key = mb_strtolower( trim( $query ) );
		if ( isset( self::$logged_queries[ $logged_key ] ) ) {
			return;
		}
		self::$logged_queries[ $logged_key ] = true;

		global $wpdb;

		// Privacy-conscious: store role, not IP address
		$user_id   = get_current_user_id();
		$user      = wp_get_current_user();
		$user_role = View_Counter::primary_role( $user );

		$data = array(
			'query'        => substr( sanitize_text_field( $query ), 0, 255 ),
			'user_role'    => sanitize_text_field( $user_role ),
			'result_count' => absint( $result_count ),
			'searched_at'  => current_time( 'mysql', true ),
		);

		$format = array( '%s', '%s', '%d', '%s' );

		// Only store user_id if explicitly allowed (the 'identity' mode).
		if ( 'identity' === $mode ) {
			$data['user_id'] = $user_id;
			$format[]        = '%d';
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert into the plugin-owned search-logs custom table via $wpdb->insert() (values parameterized by WP). No Core API for custom tables.
		$wpdb->insert( $this->search_logs_table, $data, $format );
	}

	/**
	 * Fuzzy search fallback using partial word matching.
	 *
	 * When the exact WP_Query search returns zero results, this method
	 * splits the query into individual words and searches for posts
	 * where the title or content contains any of those words (OR logic)
	 * using SQL LIKE with partial matching.
	 *
	 * The matching runs inside a WP_Query so the visibility SQL
	 * (`dpma_apply_visibility`) applies to the LIKE query itself: restricted
	 * posts are never fetched, and there is no fixed list of "accessible" IDs
	 * to outgrow (F26-07).
	 *
	 * @param string     $query      The search query.
	 * @param array      $base_args  Base WP_Query args (post types, taxonomy filters).
	 * @param Visibility $visibility Visibility checker instance.
	 * @param bool       $truncated  Set to true when the similarity step scored only the newest
	 *                               SIMILARITY_CANDIDATE_MAX documents (F-S49-03).
	 * @return array Formatted post results (may be empty).
	 */
	private function fuzzy_search_fallback( string $query, array $base_args, Visibility $visibility, bool &$truncated = false ): array {
		// Split into individual words, filter short/common terms.
		$words = array_filter(
			preg_split( '/\s+/', sanitize_text_field( $query ) ),
			function ( string $word ): bool {
				return mb_strlen( $word ) >= 3;
			}
		);

		if ( empty( $words ) ) {
			return array();
		}

		// F-S62-02 — the route is public and each word adds a scan of post_content,
		// so both fallbacks read the first FALLBACK_MAX_WORDS words.
		$words = array_slice( array_values( $words ), 0, self::FALLBACK_MAX_WORDS );

		// F-S33-02 — the scope the caller searched in (types, taxonomy filters, the
		// protected-body exclusion) is inherited as one unit, so a fallback cannot
		// widen a type/category/tag-scoped search.
		$scope      = $this->fallback_scope_args( $base_args );
		$post_types = array_values( (array) $scope['post_type'] );

		if ( empty( $post_types ) ) {
			return array();
		}

		// F25-02 — the caller's `has_password => false` must hold here too: this
		// LIKE runs over post_content, so a protected body would otherwise be
		// probeable through the fallback exactly when the main query (which
		// excluded it) found nothing. Applied in SQL, as the main query applies it:
		// a protected document is left out whether the words matched its title or
		// its body.
		$exclude_protected = array_key_exists( 'has_password', $scope ) && false === $scope['has_password'];

		$like_clause = $this->fuzzy_like_clause( $words );
		$match_words = static function ( $search, $wp_query ) use ( $like_clause ) {
			// Only this query: a nested WP_Query run while it builds must not inherit it.
			return $wp_query->get( 'dpma_fuzzy_match' ) ? $like_clause : $search;
		};

		add_filter( 'posts_search', $match_words, 10, 2 );

		$args = array_merge(
			$scope,
			array(
				'post_status'            => 'publish',
				'posts_per_page'         => 20,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'fields'                 => 'ids',
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'dpma_fuzzy_match'       => true,
			)
		);

		$matches = new \WP_Query( $args );

		remove_filter( 'posts_search', $match_words, 10 );

		$post_ids = $matches->posts;

		if ( empty( $post_ids ) ) {
			// SQL LIKE failed — try phonetic/similarity matching on titles.
			return $this->similarity_search_fallback( $words, $base_args, $visibility, $truncated );
		}

		// PF-F37-3: the query above returned IDs only, so none of these posts is in
		// the cache yet. Load posts, terms and meta for all of them together, rather
		// than a post query, a meta query (user_can_view) and term lookups
		// (format_post_result) per hit. Meta stays on: format_post_result() reads the
		// version and the excerpt reads the post's meta. The audience (D-8) is a
		// term list core's primer does not reach, so the gate gets its own batch,
		// after the post prime so the gate meta reads core's warm cache.
		_prime_post_caches( $post_ids, true, true );
		$visibility->prime_gate_meta( $post_ids );

		$results = array();
		foreach ( $post_ids as $post_id ) {
			$post = get_post( (int) $post_id );
			if ( ! $post || ! $visibility->user_can_view( $post->ID ) ) {
				continue;
			}
			if ( $exclude_protected && '' !== (string) $post->post_password ) {
				continue;
			}
			$results[] = $this->format_post_result( $post );
		}

		return $results;
	}

	/**
	 * The WP_Query args that depend on WHO is searching.
	 *
	 * Visibility::search_scope() holds the rule (F25-02). The search query and the
	 * "Did you mean" visibility probe both merge it in (F-S33-04), and the fallbacks
	 * inherit it from the search args via fallback_scope_args().
	 *
	 * @return array{has_password?:false}
	 */
	private function viewer_search_scope(): array {
		return Visibility::search_scope();
	}

	/**
	 * The scope a search fallback inherits from the query that came up empty.
	 *
	 * The fallbacks build their own WP_Query, so every scope key has to be copied
	 * across by hand; tax_query was missed once (F-S33-02), letting a type-, category-
	 * or tag-scoped search return out-of-scope documents. This is the one explicit
	 * inherit-list, not an array_merge of the caller's args, which would also drag
	 * the search string, paging and page size into the fallback. Visibility is not
	 * inherited: it is always on.
	 *
	 * @param array $base_args The WP_Query args of the search that returned nothing.
	 * @return array{post_type:array,dpma_apply_visibility:true,tax_query?:array,has_password?:bool}
	 */
	private function fallback_scope_args( array $base_args ): array {
		$scope = array(
			'post_type'             => array_values( (array) ( $base_args['post_type'] ?? array() ) ),
			'dpma_apply_visibility' => true,
		);

		if ( ! empty( $base_args['tax_query'] ) ) {
			$scope = Query_Args::with_tax_query( $scope, (array) $base_args['tax_query'] );
		}

		if ( array_key_exists( 'has_password', $base_args ) && false === $base_args['has_password'] ) {
			$scope['has_password'] = false;
		}

		return $scope;
	}

	/**
	 * The `posts_search` clause for the fuzzy LIKE fallback.
	 *
	 * One prepared pair per word (title or content contains it), OR-ed across words.
	 * Core builds its search from the same pairs but ANDs them, and past nine terms
	 * it searches the whole phrase as one, which is why the caller caps the list at
	 * FALLBACK_MAX_WORDS. The template is a literal: the posts table binds as an
	 * identifier (`%i`) and every word through prepare() with its LIKE wildcards
	 * escaped.
	 *
	 * @param array<int,string> $words Words of three or more characters, at most
	 *                                 FALLBACK_MAX_WORDS of them.
	 * @return string SQL beginning with ` AND `.
	 */
	private function fuzzy_like_clause( array $words ): string {
		global $wpdb;

		$parts = array();
		foreach ( $words as $word ) {
			$like    = '%' . $wpdb->esc_like( $word ) . '%';
			$parts[] = $wpdb->prepare( '(%i.post_title LIKE %s OR %i.post_content LIKE %s)', $wpdb->posts, $like, $wpdb->posts, $like );
		}

		return ' AND (' . implode( ' OR ', $parts ) . ')';
	}

	/**
	 * Similarity-based search fallback using phonetic and string similarity.
	 *
	 * When LIKE-based fuzzy search fails (e.g. "shaitsu" vs "shiatsu"),
	 * this scores the titles of the newest published documents the viewer may
	 * see, using soundex and similar_text to catch transpositions and phonetic
	 * near-misses. The scan needs only (ID, title) per document, so the visible
	 * IDs come from one IDs-only query and the titles from one query over those IDs.
	 *
	 * The route is public, so the scan is bounded: at most SIMILARITY_CANDIDATE_MAX
	 * documents, newest first, and a library past that raises `$truncated` so the
	 * response says the oldest were not scored (F-S49-03). A query whose longest
	 * word is under four characters is not scanned at all: soundex over three
	 * letters matches nearly every title word.
	 *
	 * @param array      $words      Query words (already filtered to ≥3 chars).
	 * @param array      $base_args  WP_Query base arguments (for post_type).
	 * @param Visibility $visibility Visibility instance.
	 * @param bool       $truncated  Set to true when the candidate ceiling was hit.
	 * @return array Formatted post results.
	 */
	private function similarity_search_fallback( array $words, array $base_args, Visibility $visibility, bool &$truncated = false ): array {
		$scope      = $this->fallback_scope_args( $base_args );
		$post_types = $scope['post_type'];
		if ( empty( $post_types ) || empty( $words ) ) {
			return array();
		}

		$longest = 0;
		foreach ( $words as $word ) {
			$longest = max( $longest, mb_strlen( (string) $word ) );
		}
		if ( $longest < self::SIMILARITY_MIN_WORD_LENGTH ) {
			return array();
		}

		$query_soundex_parts = array_map( 'soundex', $words );
		$scored              = array();

		// The caller's `has_password => false` holds here as it does for the main
		// query and the LIKE fallback (F25-02): a protected document's title must
		// not be offered, whether or not the viewer may otherwise see it.
		$exclude_protected = array_key_exists( 'has_password', $scope ) && false === $scope['has_password'];

		// S1-7: only the current user's accessible posts (SQL-level visibility
		// filter), in date DESC, ID DESC order, within the caller's type/taxonomy
		// scope (F-S33-02). The query asks for one more than the ceiling, so a
		// larger library is detected rather than silently cut.
		$candidate_ids = $this->similarity_candidate_ids( $scope );
		if ( count( $candidate_ids ) > self::SIMILARITY_CANDIDATE_MAX ) {
			$candidate_ids = array_slice( $candidate_ids, 0, self::SIMILARITY_CANDIDATE_MAX );
			$truncated     = true;
		}
		if ( empty( $candidate_ids ) ) {
			return array();
		}

		// PF-F37-2 / OOS-44: titles are read for the candidate IDs only, in one query.
		// The map is not per viewer; visibility and scope were decided by the
		// candidate IDs above.
		$titles = $this->similarity_title_map( $candidate_ids );

		foreach ( $candidate_ids as $candidate_id ) {
			$candidate_id = (int) $candidate_id;
			if ( ! isset( $titles[ $candidate_id ] ) ) {
				continue;
			}

			$title_lower = mb_strtolower( wp_strip_all_tags( (string) $titles[ $candidate_id ] ) );
			$title_words = preg_split( '/[\s\-_\/]+/', $title_lower );

			$best_score = 0;

			foreach ( $words as $i => $word ) {
				$word_lower   = mb_strtolower( $word );
				$word_soundex = $query_soundex_parts[ $i ];

				foreach ( $title_words as $tw ) {
					if ( mb_strlen( $tw ) < 3 ) {
						continue;
					}

					$score = 0;

					// Phonetic match (soundex).
					if ( soundex( $tw ) === $word_soundex ) {
						$score += 50;
					}

					// String similarity (percentage).
					similar_text( $word_lower, $tw, $pct );
					if ( $pct >= 60 ) {
						$score += $pct;
					}

					$best_score = max( $best_score, $score );
				}
			}

			// Require a meaningful match — at least a phonetic hit or 70% similarity.
			if ( $best_score >= 70 ) {
				$scored[ $candidate_id ] = $best_score;
			}
		}

		if ( empty( $scored ) ) {
			return array();
		}

		arsort( $scored );
		$top_ids = array_slice( array_keys( $scored ), 0, 20, true );

		// PF-F37-2 / PF-F37-3: the scan read IDs and titles only, so none of the hits
		// is in the cache, and rendering each one needs the post, its terms and its
		// meta. Load all three for the top hits together instead of per hit. The
		// audience (D-8) is a term list core's primer does not reach, so the gate
		// gets its own batch, after the post prime so the gate meta reads core's
		// warm cache.
		_prime_post_caches( $top_ids, true, true );
		$visibility->prime_gate_meta( $top_ids );

		$results = array();
		foreach ( $top_ids as $pid ) {
			$post = get_post( $pid );
			if ( ! $post || ! $visibility->user_can_view( $post->ID ) ) {
				continue;
			}
			if ( $exclude_protected && '' !== (string) $post->post_password ) {
				continue;
			}
			$results[] = $this->format_post_result( $post );
		}

		return $results;
	}

	/**
	 * The IDs of the newest published documents the viewer may see.
	 *
	 * One IDs-only query with no offset, bounded at SIMILARITY_CANDIDATE_MAX + 1 so
	 * the caller can tell a library past the ceiling from one exactly at it
	 * (F-S49-03; this replaces the unbounded F26-07 scan on a public route). The
	 * visibility SQL applies to the query itself.
	 *
	 * @param array $scope The search scope from fallback_scope_args(): post types,
	 *                     taxonomy filters and the protected-body exclusion.
	 * @return int[] Up to SIMILARITY_CANDIDATE_MAX + 1 post IDs in date DESC, ID DESC order.
	 */
	private function similarity_candidate_ids( array $scope ): array {
		$args = array_merge(
			$scope,
			array(
				'post_status'            => 'publish',
				'posts_per_page'         => self::SIMILARITY_CANDIDATE_MAX + 1,
				'fields'                 => 'ids',
				'orderby'                => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
				'ignore_sticky_posts'    => true,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$query = new \WP_Query( $args );

		return array_map( 'intval', (array) $query->posts );
	}

	/**
	 * Post titles keyed by post ID, for the given candidate posts only.
	 *
	 * One prepared `WHERE ID IN (...)` over the candidate IDs, which
	 * similarity_candidate_ids() has already scoped to the caller's types and to what
	 * the viewer may see, and bounded at SIMILARITY_CANDIDATE_MAX. Reading titles for
	 * the candidates and not for every published title of the type keeps the cost
	 * proportional to the scan and keeps titles of documents the viewer cannot see out
	 * of memory. The map is not per viewer: it holds titles only. It is memoised for
	 * the request, keyed by the ID list, and never stored in the object cache, so a
	 * saved title cannot be served stale and no entry can pass an item-size limit.
	 *
	 * @param int[] $ids Candidate post IDs, in the order the caller iterates them.
	 * @return array<int,string> Raw post_title keyed by post ID.
	 */
	private function similarity_title_map( array $ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_map( 'intval', $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		$key = md5( implode( ',', $ids ) );
		if ( isset( $this->similarity_title_memo[ $key ] ) ) {
			return $this->similarity_title_memo[ $key ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads only (ID, post_title) for a title scan over the candidate IDs, which WP_Query cannot do without hydrating full rows; memoised for the request just below, and a persistent copy keyed by a viewer-specific ID list would only orphan entries.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ID, post_title FROM %i WHERE ID IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ") AND post_status = 'publish'",
				array_merge( array( $wpdb->posts ), $ids )
			)
		);

		$map = array();
		foreach ( (array) $rows as $row ) {
			$map[ (int) $row->ID ] = (string) $row->post_title;
		}

		$this->similarity_title_memo[ $key ] = $map;

		return $map;
	}

	/**
	 * Title maps already read this request, keyed by md5 of the candidate ID list.
	 *
	 * @var array<string,array<int,string>>
	 */
	private array $similarity_title_memo = array();

	/**
	 * Most documents the similarity fallback scores, newest first.
	 *
	 * The fallback runs on the public search route, so its work is bounded. A
	 * library past this raises the `similarityTruncated` flag on the response.
	 */
	private const SIMILARITY_CANDIDATE_MAX = 5000;

	/**
	 * Most query words the search fallbacks read, the first ones given.
	 *
	 * The most terms core searches separately (WP_Query::parse_search()).
	 */
	private const FALLBACK_MAX_WORDS = 9;

	/**
	 * Shortest longest-query-word the similarity fallback runs for.
	 *
	 * Soundex over fewer letters matches nearly every title word, so the scan is
	 * all cost and no signal.
	 */
	private const SIMILARITY_MIN_WORD_LENGTH = 4;

	/**
	 * Object-cache group holding the "Did you mean" candidate pool.
	 */
	private const SUGGEST_POOL_GROUP = 'dpma_search_suggest';

	/**
	 * Replace the stored "Did you mean" candidate pool after search-log rows went.
	 *
	 * Call wherever search-log rows are removed (retention purge, personal-data
	 * eraser, log reset), AFTER the rows are gone, so erased query text cannot
	 * outlive its erasure. Bumps the object-cache group's last_changed salt, so every
	 * floor's cached pool is orphaned at once without a delete per key, and rebuilds
	 * the stored option (the pool's copy that survives the request on a host with no
	 * persistent object cache, F-S47-01) from the surviving rows
	 * ({@see rebuild_search_suggestion_pool()}) - in this erasure / purge request,
	 * which is background or admin work, not on a visitor's sparse search. The
	 * option is overwritten in one write, so there is no window in which a search
	 * finds it missing and aggregates the log itself (RA-F-S1-11). When log-derived
	 * suggestions are off, or the table is missing, the rebuild deletes it instead.
	 */
	public static function forget_search_suggestion_pool(): void {
		wp_cache_set_last_changed( self::SUGGEST_POOL_GROUP );
		self::rebuild_search_suggestion_pool();
	}

	/**
	 * Whether "Did you mean" suggestions are drawn from the search log.
	 *
	 * A SEPARATE switch from dpma_search_did_you_mean (PRIVF-05). Off unless an
	 * operator turns it on (S100-03): the search route can be anonymous and
	 * the log holds other visitors' free text. A stored value is honoured.
	 *
	 * @return bool
	 */
	private static function search_suggestions_from_log(): bool {
		return (bool) get_option( 'dpma_search_suggest_from_log', false );
	}

	/**
	 * Minimum number of times a query must have been searched before it may be
	 * suggested to a different user.
	 *
	 * @return int At least 2; 3 by default.
	 */
	private static function search_suggestion_frequency_floor(): int {
		/**
		 * Filter the minimum number of times a query must have been searched
		 * before it may be suggested to a different user. This counts searches,
		 * not people: searches carry no user ID by default, so the same person
		 * repeating a phrase clears the floor too. The setting's description says so.
		 *
		 * @param int $threshold Minimum occurrences. Default 3.
		 */
		return max( 2, (int) apply_filters( 'dpma_search_suggestion_frequency_floor', 3 ) );
	}

	/**
	 * Aggregate the pool of frequent past queries from the search log.
	 *
	 * Distinct successful queries from the last 90 days that clear the frequency
	 * floor, most recent first, at most 500.
	 *
	 * @param string $table Search-logs table (prefixed).
	 * @param int    $floor Frequency floor.
	 * @return string[] Lower-cased query strings.
	 */
	private static function aggregate_search_suggestion_pool( string $table, int $floor ): array {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Direct query on plugin-owned custom tables that are not object-cacheable.
		$candidates = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT LOWER(`query`) FROM %i
                 WHERE result_count > 0
                 AND searched_at > %s
                 GROUP BY LOWER(`query`)
                 HAVING COUNT(*) >= %d
                 ORDER BY MAX(searched_at) DESC
                 LIMIT 500',
				$table,
				gmdate( 'Y-m-d H:i:s', strtotime( '-90 days' ) ),
				$floor
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return is_array( $candidates ) ? array_values( $candidates ) : array();
	}

	/**
	 * Aggregate the pool and keep it in the non-autoloaded option.
	 *
	 * The option is a derived copy of search-log content (Privacy_Registry store
	 * `search_suggestion_pool`): it carries the floor and build time it was made
	 * under so a changed floor or an aged pool is never served.
	 *
	 * @param string $table Search-logs table (prefixed).
	 * @param int    $floor Frequency floor.
	 * @return string[] The pool.
	 */
	private static function build_search_suggestion_pool( string $table, int $floor ): array {
		$pool = self::aggregate_search_suggestion_pool( $table, $floor );

		update_option(
			Privacy_Registry::OPTION_SEARCH_SUGGEST_POOL,
			array(
				'floor' => $floor,
				'built' => time(),
				'pool'  => $pool,
			),
			false
		);

		return $pool;
	}

	/**
	 * Precompute the pool (the weekly search-log event, `dpma_cleanup_search_logs`,
	 * and the one-off `dpma_rebuild_search_suggest_pool` a search without a usable
	 * pool, or switching the setting on, schedules).
	 *
	 * Keeps the 90-day GROUP BY off the request path. When log-derived suggestions
	 * are off, or the table is missing, any stored pool is dropped instead, so no
	 * query text is left behind by a switched-off feature.
	 */
	public static function rebuild_search_suggestion_pool(): void {
		global $wpdb;

		$table = $wpdb->prefix . 'dpma_search_logs';
		if ( ! self::search_suggestions_from_log() || ! dpma_owned_table_exists( $table ) ) {
			delete_option( Privacy_Registry::OPTION_SEARCH_SUGGEST_POOL );
			return;
		}

		self::build_search_suggestion_pool( $table, self::search_suggestion_frequency_floor() );
	}

	/**
	 * Queue one background rebuild of the "Did you mean" pool.
	 *
	 * Called by a search that finds no usable pool, and when the log-derived
	 * suggestions setting is switched on. A pending event is not queued twice
	 * (wp_next_scheduled(); core also drops an identical event scheduled within
	 * ten minutes), so concurrent misses queue one. The handler is
	 * {@see rebuild_search_suggestion_pool()}, wired in Cron; the hook is listed in
	 * Cron::HOOKS so deactivation clears it.
	 */
	public static function schedule_search_suggestion_pool_rebuild(): void {
		if ( ! wp_next_scheduled( 'dpma_rebuild_search_suggest_pool' ) ) {
			wp_schedule_single_event( time(), 'dpma_rebuild_search_suggest_pool' );
		}
	}

	/**
	 * Prime the pool when log-derived suggestions are switched on (option updated).
	 *
	 * Hooked to `update_option_dpma_search_suggest_from_log`.
	 *
	 * @param mixed $old_value Previous value (unused).
	 * @param mixed $value     New value.
	 */
	public static function schedule_pool_rebuild_when_switched_on( $old_value, $value ): void {
		unset( $old_value );
		if ( $value ) {
			self::schedule_search_suggestion_pool_rebuild();
		}
	}

	/**
	 * Prime the pool when log-derived suggestions are switched on (option created).
	 *
	 * Hooked to `add_option_dpma_search_suggest_from_log`.
	 *
	 * @param string $option Option name (unused).
	 * @param mixed  $value  New value.
	 */
	public static function schedule_pool_rebuild_when_added_on( string $option, $value ): void {
		unset( $option );
		if ( $value ) {
			self::schedule_search_suggestion_pool_rebuild();
		}
	}

	/**
	 * The "Did you mean" candidate pool for a frequency floor.
	 *
	 * The pool of frequent past queries is user-independent and changes slowly, so
	 * it is aggregated off the request path and only read here. Two layers, cheapest
	 * first: the object cache for an hour, salted with the group's last_changed
	 * value that the log purge and the personal-data eraser bump; then the stored
	 * option the search-log event, the one-off rebuild event and the erasure paths
	 * precompute (it survives the request on a host with no persistent object
	 * cache, where the cache layer is per-request). The option is deliberately NOT
	 * a transient, and not autoloaded: the pool is other people's query text.
	 *
	 * A missing option, a floor mismatch or a pool past its maximum age is NOT
	 * aggregated here (a visitor's sparse search would run, unlocked, the 90-day
	 * GROUP BY): the answer is empty, one rebuild is scheduled
	 * ({@see schedule_search_suggestion_pool_rebuild()}), and the empty answer is
	 * cached for a minute so the next request after the rebuild reads the new pool.
	 *
	 * @param int $frequency_floor Frequency floor.
	 * @return string[]
	 */
	private function get_search_suggestion_pool( int $frequency_floor ): array {
		$pool_key   = 'pool_' . $frequency_floor . '_' . wp_cache_get_last_changed( self::SUGGEST_POOL_GROUP );
		$candidates = wp_cache_get( $pool_key, self::SUGGEST_POOL_GROUP );

		// A cached empty pool is array(); a miss is false.
		if ( is_array( $candidates ) ) {
			return $candidates;
		}

		$stored = get_option( Privacy_Registry::OPTION_SEARCH_SUGGEST_POOL, false );
		$built  = is_array( $stored ) ? (int) ( $stored['built'] ?? 0 ) : 0;
		$age    = time() - $built;

		if (
			is_array( $stored )
			&& is_array( $stored['pool'] ?? null )
			&& (int) ( $stored['floor'] ?? 0 ) === $frequency_floor
			&& $age >= 0
			&& $age < Privacy_Registry::SEARCH_SUGGEST_POOL_MAX_AGE
		) {
			$candidates = $stored['pool'];
			wp_cache_set( $pool_key, $candidates, self::SUGGEST_POOL_GROUP, HOUR_IN_SECONDS );

			return $candidates;
		}

		self::schedule_search_suggestion_pool_rebuild();
		wp_cache_set( $pool_key, array(), self::SUGGEST_POOL_GROUP, MINUTE_IN_SECONDS );

		return array();
	}

	/**
	 * Get "Did you mean…" search suggestions from the search log.
	 *
	 * Queries past search queries that returned results (result_count > 0)
	 * and finds those closest to the current query using Levenshtein distance.
	 * Returns up to 3 suggestions.
	 *
	 * @param string $query The current search query.
	 * @return array Array of suggested query strings.
	 */
	private function get_search_suggestions( string $query ): array {
		if ( ! $this->search_logs_table_exists() ) {
			return array();
		}

		$trimmed = mb_strtolower( trim( $query ) );
		if ( mb_strlen( $trimmed ) < 2 ) {
			return array();
		}

		// PRIVF-05 — the suggestion pool is other people's raw free text.
		//
		// log_search() records the query string of every search; this method
		// then served those strings back to OTHER users as "Did you mean…".
		// The existing visibility probe below asks whether the candidate
		// MATCHES a document the requester may view — a content check. The
		// residual risk is that the query text is itself the personal data,
		// whatever it matches. The searches people bring to a policy library
		// are disproportionately about grievances, health and misconduct, so a
		// phrase like "bullying complaint about <manager>" could surface to a
		// colleague ninety days later simply because the harassment policy is
		// visible to them.
		//
		// Two controls, both needed:
		//
		// (1) An operator switch SEPARATE from dpma_search_did_you_mean, so
		// turning off log-derived suggestions does not mean turning off the
		// feature. It defaults OFF (S100-03): the route can be anonymous, so
		// redistributing other visitors' typed text is an operator's opt-in,
		// never the shipped behaviour.
		//
		// (2) A frequency floor, the standard mitigation for this class: a
		// normalised query must have been searched at least N times before it
		// is eligible, so an idiosyncratic phrase typed once can never
		// surface. Honest about its limit — occurrences are not distinct
		// people, and cannot be, because user_id is 0 by default. It bounds
		// the "typed once by one person" case, which is the sharp edge.
		//
		// The foundation fix — deriving suggestions from document titles and
		// taxonomy terms, removing the personal-data path entirely — is the
		// right end state and is NOT implemented here; it changes what the
		// feature suggests, not just where it sources from.
		if ( ! self::search_suggestions_from_log() ) {
			return array();
		}

		$candidates = $this->get_search_suggestion_pool( self::search_suggestion_frequency_floor() );

		if ( empty( $candidates ) ) {
			return array();
		}

		// Score each candidate by Levenshtein distance.
		$scored = array();
		foreach ( $candidates as $candidate ) {
			$candidate = trim( $candidate );

			// Skip exact matches and very short queries.
			if ( $candidate === $trimmed || mb_strlen( $candidate ) < 2 ) {
				continue;
			}

			$distance = levenshtein( $trimmed, $candidate );

			// Only consider suggestions within a reasonable edit distance.
			// Max distance: 40% of the query length, capped at 5.
			$max_distance = min( 5, (int) ceil( mb_strlen( $trimmed ) * 0.4 ) );
			if ( $distance > 0 && $distance <= $max_distance ) {
				$scored[ $candidate ] = $distance;
			}
		}

		if ( empty( $scored ) ) {
			return array();
		}

		asort( $scored );

		// The candidate pool spans every user's logged queries, and each
		// row's result_count was evaluated under the ORIGINAL searcher's
		// visibility — a privileged user's search against restricted content
		// must not surface its query text to a lower-privileged requester.
		// Only suggest a candidate that matches at least one document the
		// CURRENT requester can view (bounded: at most 9 unsorted one-row
		// existence lookups on an already-rare zero/low-result search).
		$suggestions = array();
		$checked     = 0;
		foreach ( array_keys( $scored ) as $candidate ) {
			if ( count( $suggestions ) >= 3 || $checked >= 9 ) {
				break;
			}
			++$checked;
			if ( $this->query_matches_visible_document( $candidate ) ) {
				$suggestions[] = $candidate;
			}
		}

		return $suggestions;
	}

	/**
	 * Whether a query string matches at least one published document the
	 * current requester is allowed to view.
	 *
	 * @param string $candidate Candidate query string.
	 * @return bool
	 */
	private function query_matches_visible_document( string $candidate ): bool {
		// F-S33-04 — the same protected-body rule as the search the suggestion is
		// for: a suggestion that matches only a protected body would confirm that
		// body's words to a viewer who does not hold the password.
		$probe = new \WP_Query(
			array_merge(
				array(
					's'                      => $candidate,
					// Only emptiness is read: with no ORDER BY, LIMIT 1 can stop at the first match.
					'orderby'                => 'none',
					'post_type'              => Content_Keys::document(),
					'post_status'            => 'publish',
					'posts_per_page'         => 1,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					'dpma_apply_visibility'  => true,
				),
				$this->viewer_search_scope()
			)
		);

		return ! empty( $probe->posts );
	}
}
