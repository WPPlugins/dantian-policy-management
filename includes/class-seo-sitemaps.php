<?php
/**
 * SEO plugin sitemaps — the visibility rule on sitemaps a third-party SEO
 * plugin serves in place of core's.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Seo_Sitemaps
 *
 * SP-1/SP-2 (the 2026-11-15 SEO plugin sitemaps audit). Yoast
 * SEO, Rank Math, All in One SEO, SEOPress and The SEO Framework each replace
 * core's sitemap with their own, built from raw SQL or from queries that skip
 * the plugin's clause filters. With every one of them on its defaults, an
 * anonymous crawler was handed every restricted document and FAQ, and the term
 * sitemaps listed terms whose archives a visitor is answered with a 404.
 *
 * One rule for every sitemap: it lists what a signed-out visitor may open,
 * whoever requests it, because a sitemap is a public, cacheable artefact (D-3).
 * The visitor's set is computed without switching the current user
 * ({@see Visibility::user_can_view_as()} with user 0), so a filter a plugin
 * runs outside its sitemap request cannot disturb the request's own state, and
 * cached across requests on the visibility-cache version. Each
 * plugin is reached only through its own sitemap hooks (names and signatures
 * read from the plugin source of the versions tested), so nothing here runs
 * unless that plugin fires them. Where a plugin builds its list in SQL, its
 * query is limited to the visitor-visible IDs (fail-closed: a post the set does
 * not name is not listed); where it takes an exclusion list, it gets the rest.
 *
 * SmartCrawl was added on 2026-11-17 (the 1.0.2 compatibility check).
 *
 * Slim SEO is handled in {@see Visibility} (SM-1/SM-2), beside the core hooks.
 */
final class Seo_Sitemaps {

	/**
	 * Option recording, per caching SEO plugin, the visibility-cache version
	 * its cached sitemaps were last purged at.
	 */
	private const PURGED_OPTION = 'dpma_seo_sitemaps_purged';

	/**
	 * Per-request memo: post type => published IDs.
	 *
	 * @var array<string,int[]>
	 */
	private static array $published = array();

	/**
	 * Per-request memo: post type => visitor-visible published IDs.
	 *
	 * @var array<string,int[]>
	 */
	private static array $visible = array();

	/**
	 * Per-request memo: taxonomy => term IDs carried by no visitor-visible object.
	 *
	 * @var array<string,int[]>
	 */
	private static array $hidden_terms = array();

	/**
	 * Per-request memo: restricted published document and FAQ IDs.
	 *
	 * @var int[]|null
	 */
	private static ?array $hidden_posts = null;

	/**
	 * Register the hooks. Every one is inert until its SEO plugin fires it.
	 *
	 * @return void
	 */
	public static function register(): void {
		// Yoast SEO — raw SQL lists and counts; terms by an ID exclusion list.
		add_filter( 'wpseo_posts_where', array( __CLASS__, 'yoast_where' ), 10, 2 );
		add_filter( 'wpseo_typecount_where', array( __CLASS__, 'yoast_where' ), 10, 2 );
		add_filter( 'wpseo_exclude_from_sitemap_by_term_ids', array( __CLASS__, 'all_hidden_term_ids' ) );
		add_filter( 'wpseo_sitemap_exclude_taxonomy', array( __CLASS__, 'exclude_taxonomy_without_visible_terms' ), 10, 2 );

		// Rank Math — raw SQL lists and counts (table alias `p`); terms per entry.
		add_filter( 'rank_math/sitemap/get_posts/where', array( __CLASS__, 'rank_math_where' ), 10, 2 );
		add_filter( 'rank_math/sitemap/post_count/where', array( __CLASS__, 'rank_math_where' ), 10, 2 );
		add_filter( 'rank_math/sitemap/entry', array( __CLASS__, 'rank_math_entry' ), 10, 3 );
		add_filter( 'rank_math/sitemap/exclude_taxonomy', array( __CLASS__, 'exclude_taxonomy_without_visible_terms' ), 10, 2 );

		// All in One SEO — ID exclusion lists for posts and terms.
		add_filter( 'aioseo_sitemap_exclude_posts', array( __CLASS__, 'aioseo_exclude_posts' ) );
		add_filter( 'aioseo_sitemap_exclude_terms', array( __CLASS__, 'aioseo_exclude_terms' ) );

		// Rank Math's HTML sitemap — the same SQL for posts; its term list has
		// no filter, so a taxonomy of the plugin's with a hidden term is left out.
		add_filter( 'rank_math/html_sitemap/get_posts/where', array( __CLASS__, 'rank_math_where' ), 10, 2 );
		add_filter( 'rank_math/sitemap/html_sitemap_taxonomies', array( __CLASS__, 'rank_math_html_taxonomies' ) );

		// Rank Math's llms.txt — WP_Query args for posts; a term list.
		add_filter( 'rank_math/llms_txt/posts_query_args', array( __CLASS__, 'limit_query_args' ) );
		add_filter( 'rank_math/llms_txt/terms', array( __CLASS__, 'drop_hidden_terms' ), 10, 2 );

		// SEOPress — get_posts() / WP_Term_Query args: each sitemap, the index
		// counts its pages are sized from, and the HTML sitemap.
		add_filter( 'seopress_sitemaps_single_query', array( __CLASS__, 'limit_post_args' ), 10, 2 );
		add_filter( 'seopress_sitemaps_index_post_types_query', array( __CLASS__, 'limit_post_args' ), 10, 2 );
		add_filter( 'seopress_sitemaps_html_query', array( __CLASS__, 'limit_post_args' ), 10, 2 );
		add_filter( 'seopress_sitemaps_single_term_query', array( __CLASS__, 'seopress_term_query' ), 10, 2 );
		add_filter( 'seopress_sitemaps_index_tax_query', array( __CLASS__, 'seopress_term_query' ), 10, 2 );

		// The SEO Framework — an ID exclusion list (it has no term sitemap).
		add_filter( 'the_seo_framework_sitemap_exclude_ids', array( __CLASS__, 'merge_hidden_post_ids' ) );

		// SmartCrawl 3.17.1 (added 2026-11-17) — an ID exclusion list per post
		// type for the SQL post query of its general and News sitemaps (News is
		// opt-in per post type). Its term query takes only an include list, so
		// the built items are filtered by address too (posts and terms alike).
		foreach ( self::post_types() as $post_type ) {
			add_filter( "wds_sitemap_ignored_{$post_type}_ids", array( __CLASS__, 'merge_hidden_post_ids' ) );
			add_filter( "wds_news_sitemap_ignored_{$post_type}_ids", array( __CLASS__, 'merge_hidden_post_ids' ) );
		}
		add_filter( 'wds_partial_sitemap_items', array( __CLASS__, 'smartcrawl_items' ) );

		// The guests-see-no-documents setting changes the visitor set without
		// a gate-meta write: move the visibility version (and so purge).
		add_action( 'add_option_dpma_hide_documents_from_guests', array( __CLASS__, 'guest_setting_changed' ), 10, 0 );
		add_action( 'update_option_dpma_hide_documents_from_guests', array( __CLASS__, 'guest_setting_changed' ), 10, 0 );

		// Archiving (or reinstating) a document changes the visitor set too, and
		// a status write is not a gate-meta write: move the version for it.
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'status_meta_written' ), 10, 3 );
		}

		// A caching plugin's sitemaps older than the last visibility change
		// (cached before this release, or while the plugin was inactive and
		// unreachable): purge them on the first request it is active on.
		add_action( 'init', array( __CLASS__, 'maybe_purge_once' ), 99 );
	}

	/* ── The visitor's view ─────────────────────────────────────────────── */

	/**
	 * The plugin's sitemap-listed post types: document and FAQ.
	 *
	 * @return string[]
	 */
	private static function post_types(): array {
		return array_values( array_filter( array( Content_Keys::document(), Content_Keys::faq() ) ) );
	}

	/**
	 * Published IDs of one post type, read straight from the posts table: no
	 * query filter can narrow the set the visitor rule is applied to, so an
	 * exclusion list built from it (published minus visible) cannot miss one.
	 *
	 * @param string $post_type Post type.
	 * @return int[]
	 */
	private static function published_ids( string $post_type ): array {
		if ( ! isset( self::$published[ $post_type ] ) ) {
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed read (type_status_date) per post type per request, memoised here; a query filter must not be able to narrow it (fail-closed exclusion lists), and the visitor set built from it is cached across requests in visible_ids().
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = %s AND post_status = 'publish'", $wpdb->posts, $post_type ) );

			self::$published[ $post_type ] = array_map( 'intval', (array) $ids );
		}

		return self::$published[ $post_type ];
	}

	/**
	 * Transient key of a post type's cached visitor set. It carries the
	 * visibility-cache version (every visibility change moves it, the
	 * guests-see-no-documents setting included) and the site date (the
	 * effective-date gate moves at midnight with no write), under the
	 * visibility cache's registered `dpma_visible_docs_v` family.
	 *
	 * @param string $post_type Post type.
	 * @return string
	 */
	private static function visible_cache_key( string $post_type ): string {
		return 'dpma_visible_docs_v' . Visibility::instance()->cache_version() . '_' . wp_date( 'Y-m-d' ) . '_sitemap_' . sanitize_key( $post_type );
	}

	/**
	 * The published IDs of a post type a signed-out visitor may open.
	 *
	 * The visitor rule ({@see Visibility::user_can_view_as()} for user 0), plus
	 * the two document-only conditions the plugin's listings apply on top of
	 * it: the "hide documents from guests" setting and the archived/superseded
	 * exclusion ({@see Document_Status::is_active()}).
	 *
	 * @param string $post_type Post type.
	 * @return int[]
	 */
	public static function visible_ids( string $post_type ): array {
		if ( isset( self::$visible[ $post_type ] ) ) {
			return self::$visible[ $post_type ];
		}

		$key    = self::visible_cache_key( $post_type );
		$cached = get_transient( $key );
		if ( is_array( $cached ) ) {
			self::$visible[ $post_type ] = array_map( 'intval', $cached );
			return self::$visible[ $post_type ];
		}

		$is_document = Content_Keys::document() === $post_type;
		$visible     = array();
		if ( ! ( $is_document && get_option( 'dpma_hide_documents_from_guests', false ) ) ) {
			$visibility = Visibility::instance();
			foreach ( array_chunk( self::published_ids( $post_type ), 500 ) as $chunk ) {
				update_meta_cache( 'post', $chunk );
				$visibility->prime_gate_meta( $chunk );
				foreach ( $chunk as $post_id ) {
					if ( $is_document && ! Document_Status::is_active( $post_id ) ) {
						continue;
					}
					if ( $visibility->user_can_view_as( $post_id, 0 ) ) {
						$visible[] = $post_id;
					}
				}
			}
		}

		self::$visible[ $post_type ] = $visible;
		/** This filter is documented in includes/class-visibility.php */
		$duration = (int) apply_filters( 'dpma_visibility_cache_duration', 5 * MINUTE_IN_SECONDS );
		// As in Visibility (F-S41-06): zero or less means "do not cache", never
		// the never-expiring, autoloaded transient set_transient() makes of 0.
		if ( $duration > 0 ) {
			set_transient( $key, $visible, $duration );
		}

		return $visible;
	}

	/**
	 * Restricted published documents and FAQs: what an exclusion list needs.
	 *
	 * @return int[]
	 */
	public static function hidden_post_ids(): array {
		if ( null === self::$hidden_posts ) {
			$hidden = array();
			foreach ( self::post_types() as $post_type ) {
				$hidden = array_merge( $hidden, array_diff( self::published_ids( $post_type ), self::visible_ids( $post_type ) ) );
			}
			self::$hidden_posts = array_values( array_map( 'intval', $hidden ) );
		}

		return self::$hidden_posts;
	}

	/**
	 * Term IDs of one of the plugin's taxonomies that no visitor-visible
	 * object carries — the terms whose archive a visitor is answered as
	 * missing and whose names would disclose a gated subject. A foreign
	 * taxonomy has none.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return int[]
	 */
	public static function hidden_term_ids( string $taxonomy ): array {
		if ( isset( self::$hidden_terms[ $taxonomy ] ) ) {
			return self::$hidden_terms[ $taxonomy ];
		}

		$map = Visibility::instance()->sitemap_taxonomy_object_map();
		if ( ! isset( $map[ $taxonomy ] ) ) {
			return array();
		}

		$all     = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		$visible = self::visible_ids( $map[ $taxonomy ] );
		$shown   = array() === $visible ? array() : get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'fields'     => 'ids',
				'object_ids' => $visible,
			)
		);

		$hidden = array_diff(
			array_map( 'intval', is_array( $all ) ? $all : array() ),
			array_map( 'intval', is_array( $shown ) ? $shown : array() )
		);

		self::$hidden_terms[ $taxonomy ] = array_values( $hidden );
		return self::$hidden_terms[ $taxonomy ];
	}

	/**
	 * Forget the per-request sets (tests; a long CLI job after a write). The
	 * cross-request cache needs no flush: its key moves with the version.
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$published    = array();
		self::$visible      = array();
		self::$hidden_terms = array();
		self::$hidden_posts = null;
	}

	/**
	 * A SQL condition limiting a sitemap query on one of the plugin's post
	 * types to the visitor-visible IDs, or '' for any other post type.
	 *
	 * @param string $id_column Fully qualified ID column (a fixed string from
	 *                          this class, never input).
	 * @param mixed  $post_type The post type (or types) the query is for.
	 * @return string
	 */
	private static function visible_clause( string $id_column, $post_type ): string {
		$types = array_intersect( array_map( 'strval', (array) $post_type ), self::post_types() );
		if ( array() === $types ) {
			return '';
		}

		$ids = array();
		foreach ( $types as $type ) {
			$ids = array_merge( $ids, self::visible_ids( $type ) );
		}

		// absint()-cast IDs only: no placeholder is needed, and no `%` reaches
		// the plugins' own $wpdb->prepare() over the assembled SQL.
		return array() === $ids
			? ' AND 1 = 0'
			: ' AND ' . $id_column . ' IN (' . implode( ',', array_map( 'absint', $ids ) ) . ')';
	}

	/* ── Yoast SEO ──────────────────────────────────────────────────────── */

	/**
	 * `wpseo_posts_where` / `wpseo_typecount_where`: the post list and the
	 * count its pages are sized from, both limited to the visitor's set.
	 *
	 * @param string|false $where     SQL part (false or '' when unset).
	 * @param string       $post_type Post type.
	 * @return string|false
	 */
	public static function yoast_where( $where, $post_type ) {
		global $wpdb;
		$clause = self::visible_clause( $wpdb->posts . '.ID', $post_type );

		return '' === $clause ? $where : (string) $where . $clause;
	}

	/**
	 * `wpseo_exclude_from_sitemap_by_term_ids`: add every hidden term of the
	 * plugin's taxonomies.
	 *
	 * @param mixed $term_ids Term IDs to exclude.
	 * @return int[]
	 */
	public static function all_hidden_term_ids( $term_ids ): array {
		$term_ids = is_array( $term_ids ) ? array_map( 'intval', $term_ids ) : array();
		foreach ( array_keys( Visibility::instance()->sitemap_taxonomy_object_map() ) as $taxonomy ) {
			$term_ids = array_merge( $term_ids, self::hidden_term_ids( (string) $taxonomy ) );
		}

		return array_values( array_unique( $term_ids ) );
	}

	/**
	 * `wpseo_sitemap_exclude_taxonomy` / `rank_math/sitemap/exclude_taxonomy`:
	 * leave out of the index a taxonomy of the plugin's that has no term a
	 * visitor may open, whose sitemap would otherwise be listed and empty.
	 *
	 * @param mixed  $exclude  Whether the plugin already excludes it.
	 * @param string $taxonomy Taxonomy.
	 * @return bool
	 */
	public static function exclude_taxonomy_without_visible_terms( $exclude, $taxonomy ): bool {
		if ( $exclude ) {
			return true;
		}

		$map = Visibility::instance()->sitemap_taxonomy_object_map();
		if ( ! isset( $map[ (string) $taxonomy ] ) ) {
			return false;
		}

		$all = get_terms(
			array(
				'taxonomy'   => (string) $taxonomy,
				'hide_empty' => false,
				'fields'     => 'count',
			)
		);

		return (int) ( is_numeric( $all ) ? $all : 0 ) <= count( self::hidden_term_ids( (string) $taxonomy ) );
	}

	/* ── Rank Math ──────────────────────────────────────────────────────── */

	/**
	 * `rank_math/sitemap/get_posts/where` and `…/post_count/where`.
	 *
	 * @param string $where      SQL part.
	 * @param mixed  $post_types Post type (string) or types.
	 * @return string
	 */
	public static function rank_math_where( $where, $post_types ): string {
		return (string) $where . self::visible_clause( 'p.ID', $post_types );
	}

	/**
	 * `rank_math/sitemap/entry`: drop a hidden term of the plugin's taxonomies.
	 * Posts are already limited in SQL.
	 *
	 * @param mixed  $url    The entry.
	 * @param string $type   'post', 'term' or 'user'.
	 * @param mixed  $item The entry's object.
	 * @return mixed
	 */
	public static function rank_math_entry( $url, $type, $item ) {
		if ( 'term' === $type && $item instanceof \WP_Term && in_array( (int) $item->term_id, self::hidden_term_ids( $item->taxonomy ), true ) ) {
			return false;
		}

		return $url;
	}

	/**
	 * `rank_math/sitemap/html_sitemap_taxonomies`: Rank Math reads the HTML
	 * sitemap's terms in its own query, with no filter. A taxonomy of the
	 * plugin's carrying any hidden term is left out of it.
	 *
	 * @param mixed $taxonomies Taxonomy name => object.
	 * @return mixed
	 */
	public static function rank_math_html_taxonomies( $taxonomies ) {
		if ( ! is_array( $taxonomies ) ) {
			return $taxonomies;
		}
		foreach ( array_keys( $taxonomies ) as $taxonomy ) {
			if ( array() !== self::hidden_term_ids( (string) $taxonomy ) ) {
				unset( $taxonomies[ $taxonomy ] );
			}
		}

		return $taxonomies;
	}

	/**
	 * `rank_math/llms_txt/posts_query_args`: WP_Query args carrying their own
	 * `post_type`, limited to the visitor's set.
	 *
	 * @param mixed $args WP_Query args.
	 * @return mixed
	 */
	public static function limit_query_args( $args ) {
		if ( ! is_array( $args ) || ! isset( $args['post_type'] ) || ! is_string( $args['post_type'] ) ) {
			return $args;
		}

		return self::limit_post_args( $args, $args['post_type'] );
	}

	/**
	 * `rank_math/llms_txt/terms`: drop the hidden terms of a term list.
	 *
	 * @param mixed  $terms    WP_Term objects (or IDs).
	 * @param string $taxonomy Taxonomy.
	 * @return mixed
	 */
	public static function drop_hidden_terms( $terms, $taxonomy ) {
		$hidden = is_array( $terms ) ? self::hidden_term_ids( (string) $taxonomy ) : array();
		if ( array() === $hidden ) {
			return $terms;
		}

		return array_values(
			array_filter(
				$terms,
				static function ( $term ) use ( $hidden ): bool {
					$id = $term instanceof \WP_Term ? (int) $term->term_id : (int) $term;
					return ! in_array( $id, $hidden, true );
				}
			)
		);
	}

	/* ── All in One SEO ─────────────────────────────────────────────────── */

	/**
	 * `aioseo_sitemap_exclude_posts`.
	 *
	 * @param mixed $ids Post IDs to exclude.
	 * @return int[]
	 */
	public static function aioseo_exclude_posts( $ids ): array {
		return self::merge_hidden_post_ids( $ids );
	}

	/**
	 * `aioseo_sitemap_exclude_terms`. AIOSEO also drops the posts carrying an
	 * excluded term; a hidden term is carried only by restricted posts, so
	 * that removes nothing a visitor may open.
	 *
	 * @param mixed $ids Term IDs to exclude.
	 * @return int[]
	 */
	public static function aioseo_exclude_terms( $ids ): array {
		return self::all_hidden_term_ids( $ids );
	}

	/* ── SEOPress ───────────────────────────────────────────────────────── */

	/**
	 * `seopress_sitemaps_single_query`, `…_index_post_types_query` and
	 * `…_html_query`: get_posts() args for one post type's sitemap, the index
	 * count its pages are sized from, and the HTML sitemap. get_posts()
	 * suppresses filters, so the set is named outright (`post__in` also holds
	 * on the index's count, a found_posts read).
	 *
	 * @param mixed  $args      get_posts() args.
	 * @param string $post_type Post type.
	 * @return mixed
	 */
	public static function limit_post_args( $args, $post_type ) {
		if ( ! is_array( $args ) || ! in_array( (string) $post_type, self::post_types(), true ) ) {
			return $args;
		}

		$visible = self::visible_ids( (string) $post_type );
		$wanted  = isset( $args['post__in'] ) && is_array( $args['post__in'] ) && array() !== $args['post__in']
			? array_values( array_intersect( array_map( 'intval', $args['post__in'] ), $visible ) )
			: $visible;

		// array( 0 ) matches nothing: an empty post__in is no constraint.
		$args['post__in'] = array() === $wanted ? array( 0 ) : $wanted;

		return $args;
	}

	/**
	 * `seopress_sitemaps_single_term_query` / `…_index_tax_query`:
	 * WP_Term_Query args for one taxonomy's sitemap and for the index count
	 * its pages are sized from — only terms on visitor-visible objects.
	 *
	 * @param mixed  $args     WP_Term_Query args.
	 * @param string $taxonomy Taxonomy.
	 * @return mixed
	 */
	public static function seopress_term_query( $args, $taxonomy ) {
		$map = Visibility::instance()->sitemap_taxonomy_object_map();
		if ( ! is_array( $args ) || ! isset( $map[ (string) $taxonomy ] ) ) {
			return $args;
		}

		$visible            = self::visible_ids( $map[ (string) $taxonomy ] );
		$args['object_ids'] = array() === $visible ? array( 0 ) : $visible;

		return $args;
	}

	/* ── The SEO Framework (and the shared list merge) ──────────────────── */

	/**
	 * Add the restricted documents and FAQs to a plugin's exclusion list.
	 *
	 * @param mixed $ids Post IDs the plugin already excludes.
	 * @return int[]
	 */
	public static function merge_hidden_post_ids( $ids ): array {
		$ids = is_array( $ids ) ? array_map( 'intval', $ids ) : array();

		return array_values( array_unique( array_merge( $ids, self::hidden_post_ids() ) ) );
	}

	/* ── SmartCrawl ─────────────────────────────────────────────────────── */

	/**
	 * `wds_partial_sitemap_items`: drop the items whose address is a
	 * restricted document or FAQ, or a term of the plugin's taxonomies that no
	 * visitor-visible object carries. SmartCrawl's items return their address
	 * urldecoded and use a term's own `wds_canonical` when an editor set one,
	 * so both forms are compared decoded.
	 *
	 * @param mixed $items SmartCrawl sitemap items (objects with get_location()).
	 * @return mixed
	 */
	public static function smartcrawl_items( $items ) {
		if ( ! is_array( $items ) || array() === $items ) {
			return $items;
		}
		$key    = static function ( string $url ): string {
			return untrailingslashit( urldecode( trim( $url ) ) );
		};
		$hidden = array();
		foreach ( self::hidden_post_ids() as $post_id ) {
			$hidden[ $key( (string) get_permalink( $post_id ) ) ] = true;
		}
		$term_meta = get_option( 'wds_taxonomy_meta' );
		foreach ( array_keys( Visibility::instance()->sitemap_taxonomy_object_map() ) as $taxonomy ) {
			foreach ( self::hidden_term_ids( $taxonomy ) as $term_id ) {
				$link = get_term_link( (int) $term_id, $taxonomy );
				if ( is_string( $link ) ) {
					$hidden[ $key( $link ) ] = true;
				}
				$canonical = is_array( $term_meta ) ? ( $term_meta[ $taxonomy ][ (int) $term_id ]['wds_canonical'] ?? '' ) : '';
				if ( is_string( $canonical ) && '' !== $canonical ) {
					$hidden[ $key( $canonical ) ] = true;
				}
			}
		}
		if ( array() === $hidden ) {
			return $items;
		}
		return array_values(
			array_filter(
				$items,
				static function ( $item ) use ( $hidden, $key ): bool {
					if ( ! is_object( $item ) || ! method_exists( $item, 'get_location' ) ) {
						return true;
					}
					return ! isset( $hidden[ $key( (string) $item->get_location() ) ] );
				}
			)
		);
	}

	/**
	 * Mark SmartCrawl's cached sitemap files out of date; it drops them on the
	 * next sitemap request.
	 *
	 * @return void
	 */
	public static function smartcrawl_purge(): void {
		$cache = 'SmartCrawl\\Sitemaps\\Cache';
		if ( class_exists( $cache ) && is_callable( array( $cache, 'get' ) ) ) {
			$instance = call_user_func( array( $cache, 'get' ) );
			if ( is_object( $instance ) && method_exists( $instance, 'invalidate' ) ) {
				$instance->invalidate();
			}
		}
	}

	/* ── Cached sitemaps ────────────────────────────────────────────────── */

	/**
	 * The SEO plugins that cache their sitemaps: by plugin, the constant that
	 * says it is loaded and its purge callable. Each class exists only while
	 * its plugin is active, so the constant is checked first (no autoload
	 * attempt when it is not), then the callable through is_callable().
	 *
	 * @return array<string,array{0:string,1:array{0:string,1:string}}>
	 */
	private static function purges(): array {
		return array(
			// Transient caching is off by default; clear() queues a full clear.
			'yoast'     => array( 'WPSEO_VERSION', array( 'WPSEO_Sitemaps_Cache', 'clear' ) ),
			// Cache files and transients, kept 100 days.
			'rank_math' => array( 'RANK_MATH_VERSION', array( 'RankMath\\Sitemap\\Cache', 'invalidate_storage' ) ),
			// Per-endpoint transients.
			'tsf'       => array( 'THE_SEO_FRAMEWORK_VERSION', array( 'The_SEO_Framework\\Sitemap\\Cache', 'clear_sitemap_caches' ) ),
			// Cache files, kept until SmartCrawl marks them out of date.
			'smartcrawl' => array( 'SMARTCRAWL_PLUGIN_DIR', array( __CLASS__, 'smartcrawl_purge' ) ),
		);
	}

	/**
	 * Purge the cached sitemaps of every loaded caching plugin whose record
	 * is not at the current visibility version (all of them when $all), and
	 * record the version for each one purged.
	 *
	 * @param bool $all Purge whatever the record says.
	 * @return void
	 */
	private static function purge( bool $all ): void {
		$version = Visibility::instance()->cache_version();
		$done    = null;
		$changed = false;
		foreach ( self::purges() as $plugin => list( $constant, $callable ) ) {
			if ( ! defined( $constant ) || ! is_callable( $callable ) ) {
				continue;
			}
			if ( null === $done ) {
				$done = get_option( self::PURGED_OPTION, array() );
				$done = is_array( $done ) ? $done : array();
			}
			if ( ! $all && $version === (int) ( $done[ $plugin ] ?? 0 ) ) {
				continue;
			}
			call_user_func( $callable );
			$done[ $plugin ] = $version;
			$changed         = true;
		}
		if ( $changed ) {
			// Autoloaded: maybe_purge_once() reads it on every request a
			// caching SEO plugin is active on.
			update_option( self::PURGED_OPTION, $done, true );
		}
	}

	/**
	 * Purge the sitemaps the active SEO plugins cache, so a visibility change
	 * reaches them. Called on the coalesced visibility-cache flush
	 * ({@see Visibility::flush_pending_cache_invalidation()}), after the
	 * version has moved.
	 *
	 * @return void
	 */
	public static function purge_caches(): void {
		self::flush();
		self::purge( true );
	}

	/**
	 * Purge a caching SEO plugin's sitemaps when they predate the current
	 * visibility version: cached before this release, or across a visibility
	 * change made while the plugin was inactive and dpma could not reach it.
	 * A site with none of those plugins loaded reads nothing.
	 *
	 * @return void
	 */
	public static function maybe_purge_once(): void {
		self::purge( false );
	}

	/**
	 * The guests-see-no-documents setting was written: the visitor set moved.
	 *
	 * @return void
	 */
	public static function guest_setting_changed(): void {
		Visibility::instance()->clear_visibility_cache();
	}

	/**
	 * A document's status was written (added/updated/deleted_post_meta): an
	 * archived or superseded document leaves the visitor set.
	 *
	 * @param int|int[] $meta_id   Meta row ID(s) (unused).
	 * @param int       $object_id Post ID (unused).
	 * @param string    $meta_key  Meta key written.
	 * @return void
	 */
	public static function status_meta_written( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id, $object_id );
		if ( 'dpma_document_status' === $meta_key ) {
			Visibility::instance()->clear_visibility_cache();
		}
	}
}
