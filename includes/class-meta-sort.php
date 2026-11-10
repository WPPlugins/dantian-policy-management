<?php
/**
 * Orders a post query by one numeric meta value without joining the meta table.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Meta sort: "order by this meta value, a post with none counts as 0".
 *
 * Core's meta query cannot say that. `meta_key` + `meta_value_num` INNER JOINs
 * the meta row, so a post that has none drops out of the list; an EXISTS clause
 * OR'd with NOT EXISTS keeps it, but the EXISTS side joins the meta table on
 * the key alone, so a post with no row of its own can sort on a stray row of
 * another post's. This class orders through a correlated subquery on the post's
 * own meta row instead: the request gets no JOIN and no GROUP BY, every post
 * stays listed, and a post with no value sorts as 0.
 *
 * A query opts in with the non-public query var {@see self::QUERY_VAR}:
 * `array( 'key' => …, 'order' => 'ASC'|'DESC', 'then' => 'post_title ASC' )`.
 * Only the `posts_orderby` filter reads it, and only for a key on the allowlist
 * below and a tie-break on the column allowlist, so no request value reaches
 * the SQL as text. Anything else leaves the query's own ordering alone.
 *
 * `MAX()` keeps a post with duplicate meta rows (F21-04) to one sort value;
 * the view counter increments every duplicate, so they agree.
 *
 * WP APIs used: `posts_orderby` filter, `wpdb::prepare()` with `%i` @since 6.2
 * (plugin floor 6.7).
 * Source: https://developer.wordpress.org/reference/hooks/posts_orderby/
 *
 * @since 1.0.0
 */
final class Meta_Sort {

	/**
	 * The query var a query sets to opt in.
	 */
	public const QUERY_VAR = 'dpma_meta_sort';

	/**
	 * Meta keys a query may be sorted by.
	 */
	private const KEYS = array( '_dpma_view_count', 'dpma_faq_order' );

	/**
	 * Tie-break columns, as `posts` table columns.
	 */
	private const THEN_COLUMNS = array( 'post_date', 'post_title', 'ID' );

	/**
	 * Attach the `posts_orderby` filter. Called once from the plugin boot.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'posts_orderby', array( self::class, 'filter_orderby' ), 10, 2 );
	}

	/**
	 * `posts_orderby` callback.
	 *
	 * @param mixed $orderby The ORDER BY clause WordPress built.
	 * @param mixed $query   The query being built.
	 * @return mixed The clause, replaced only for a query that carries a valid sort.
	 */
	public static function filter_orderby( $orderby, $query ) {
		if ( ! $query instanceof \WP_Query ) {
			return $orderby;
		}

		$sort = $query->get( self::QUERY_VAR );
		if ( ! is_array( $sort ) ) {
			return $orderby;
		}

		$key   = $sort['key'] ?? null;
		$order = $sort['order'] ?? null;
		$then  = $sort['then'] ?? null;
		if ( ! is_string( $key ) || ! in_array( $key, self::KEYS, true ) || ! in_array( $order, array( 'ASC', 'DESC' ), true ) ) {
			return $orderby;
		}

		global $wpdb;

		$tie_break = self::tie_break( $then );
		if ( '' === $tie_break ) {
			return $orderby;
		}

		// Table names and the allowlisted key are bound. The direction is one of two
		// literals chosen from the allowlisted value, so no variable text reaches
		// the SQL after prepare().
		$value = $wpdb->prepare(
			'COALESCE( ( SELECT MAX( CAST( dpma_ms.meta_value AS SIGNED ) ) FROM %i AS dpma_ms WHERE dpma_ms.post_id = %i.ID AND dpma_ms.meta_key = %s ), 0 )',
			$wpdb->postmeta,
			$wpdb->posts,
			$key
		) . ( 'ASC' === $order ? ' ASC' : ' DESC' );

		return $value . ', ' . $tie_break;
	}

	/**
	 * The tie-break clause for an allowlisted `column DIRECTION` string.
	 *
	 * The column is bound as an identifier with `%i` and the direction is one of two
	 * literals chosen from the allowlisted value, so no variable text is appended.
	 *
	 * @param mixed $then Requested tie-break, e.g. `post_title ASC`.
	 * @return string The clause, or '' when the request is not on the allowlist.
	 */
	private static function tie_break( $then ): string {
		if ( ! is_string( $then ) ) {
			return '';
		}

		$parts = explode( ' ', $then );
		if ( 2 !== count( $parts ) || ! in_array( $parts[0], self::THEN_COLUMNS, true ) || ! in_array( $parts[1], array( 'ASC', 'DESC' ), true ) ) {
			return '';
		}

		global $wpdb;

		return $wpdb->prepare( '%i.%i', $wpdb->posts, $parts[0] ) . ( 'ASC' === $parts[1] ? ' ASC' : ' DESC' );
	}
}
