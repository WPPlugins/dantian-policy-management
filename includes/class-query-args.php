<?php
/**
 * Shared WP_Query argument builders for the filters many listings repeat.
 *
 * Each builder writes one query-argument key that WordPress's SlowDBQuery sniff
 * reports wherever the key is written. The callers share one true reason for it,
 * so the reason is stated once, here, on the only line that writes the key.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Query argument builders.
 */
final class Query_Args {

	/**
	 * Meta key a held (pending) version of a document is stored under.
	 */
	public const PENDING_VERSION_META = '_dpma_pending_version';

	/**
	 * Return `$args` with `$tax_query` set as its tax_query.
	 *
	 * Every caller filters by term slug on the plugin's own taxonomies, on a
	 * query that is paged, capped or cached.
	 *
	 * @param array<string,mixed>     $args      WP_Query arguments.
	 * @param array<int|string,mixed> $tax_query The tax_query clauses.
	 * @return array<string,mixed>
	 */
	public static function with_tax_query( array $args, array $tax_query ): array {
		$args['tax_query'] = $tax_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Slug filter on the plugin's own taxonomies; term_relationships is indexed on (object_id, term_taxonomy_id) and every caller's query is bounded: paged, capped or cached.
		return $args;
	}

	/**
	 * Return `$args` limited to documents that hold a pending version.
	 *
	 * @param array<string,mixed>      $args  WP_Query arguments.
	 * @param array<string,mixed>|null $extra A second meta clause, joined with AND.
	 * @return array<string,mixed>
	 */
	public static function with_pending_version( array $args, ?array $extra = null ): array {
		$meta_query = array(
			array(
				'key'     => self::PENDING_VERSION_META,
				'compare' => 'EXISTS',
			),
		);
		if ( null !== $extra ) {
			$meta_query   = array( 'relation' => 'AND' ) + $meta_query;
			$meta_query[] = $extra;
		}

		$args['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- EXISTS on the indexed postmeta.meta_key; every caller's query is capped (a page, a scan ceiling or one row). The one extra clause, owner IN in Pending_Approvals::owned_pending_total(), is unindexed on meta_value but reads one row, cached per user.
		return $args;
	}
}
