<?php
/**
 * Portal order for the document category's own term list screen.
 *
 * The category list (Documents > Categories, edit-tags.php) is paginated by core.
 * Core orders it by name, and assets/js/admin/portal-order.js used to re-sort the
 * rows it was handed in the browser — which reorders only the current page: page 2
 * held the categories that sort after page 1 by NAME, not by portal order, so a
 * category with a low portal order could sit on a later page below its rank.
 *
 * The order is applied where the page is cut instead. When the admin has not
 * asked for a column sort, the list table's query is ordered by the stored portal
 * order (`dpma_portal_order`, unset reading as 0 exactly as the column and the
 * portal do), then name, so every page is correct and the script has nothing to
 * reorder on load. A column sort in the URL (`?orderby=`) is the admin's choice
 * and wins; the Portal order header sort is handled by
 * Shortcodes_Docsite_Trait::order_terms_by_portal_order().
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Orders the document category term list by portal order, then name.
 */
final class Portal_Order_Term_List {

	/**
	 * The term meta that holds a category's portal order (Privacy_Registry row `dpma_portal_order`).
	 */
	private const META_KEY = 'dpma_portal_order';

	/**
	 * Hook the filter. Admin only: the list screen is the only place it applies.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'terms_clauses', array( self::class, 'order_clauses' ), 10, 3 );
	}

	/**
	 * Order the category list table's term query by portal order, then name.
	 *
	 * Scoped three ways, so no other term query is touched: the document category
	 * taxonomy alone, that taxonomy's own list screen (edit-tags.php), and the list
	 * table's own query — the one carrying the `page` argument WP_Terms_List_Table
	 * builds, which the screen's Parent dropdown and other get_terms() calls do
	 * not. The total-count query has no ORDER BY and is skipped.
	 *
	 * @param mixed $clauses    The query's SQL clauses (fields, join, where, distinct, orderby, order, limits).
	 * @param mixed $taxonomies The taxonomies queried.
	 * @param mixed $args       The term query arguments.
	 * @return mixed The clauses, with the portal order joined and ordered when in scope.
	 */
	public static function order_clauses( $clauses, $taxonomies, $args ) {
		if ( ! is_array( $clauses ) || ! is_array( $taxonomies ) || ! is_array( $args ) ) {
			return $clauses;
		}

		if ( 'count' === ( $args['fields'] ?? '' ) || empty( $clauses['orderby'] ) || ! array_key_exists( 'page', $args ) ) {
			return $clauses;
		}

		$cat_tax = Content_Keys::document_category();
		if ( array( $cat_tax ) !== array_values( $taxonomies ) ) {
			return $clauses;
		}

		// A column sort the admin asked for is theirs to keep.
		if ( '' !== Request::get_key( 'orderby' ) ) {
			return $clauses;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen instanceof \WP_Screen || 'edit-tags' !== $screen->base || $cat_tax !== $screen->taxonomy ) {
			return $clauses;
		}

		global $wpdb;

		// One LEFT JOIN, so a category with no portal order stays in the list and
		// reads as 0, as the Portal order column and the member portal read it.
		$join               = (string) $wpdb->prepare(
			' LEFT JOIN %i AS dpma_po ON dpma_po.term_id = t.term_id AND dpma_po.meta_key = %s',
			$wpdb->termmeta,
			self::META_KEY
		);
		$clauses['join']    = ( $clauses['join'] ?? '' ) . $join;
		$clauses['orderby'] = 'ORDER BY CAST( COALESCE( dpma_po.meta_value, 0 ) AS UNSIGNED ), t.name, t.term_id';
		$clauses['order']   = 'ASC';

		return $clauses;
	}
}
