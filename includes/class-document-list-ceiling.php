<?php
/**
 * The one reader of the `dpma_document_list_max` filter.
 *
 * The hub, the acknowledgements list and the knowledge base each read the filter on
 * their own, and read it three ways: a hooked 0 meant "no ceiling" on the hub and the
 * acknowledgements list and "one document" in the knowledge base (F-S52-02). Every
 * caller now asks here, so one hooked value cannot mean three things.
 *
 * @package Dpma
 * @since   1.0.0
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Ceiling on how many documents a list shortcode reads.
 */
final class Document_List_Ceiling {

	/**
	 * The value `dpma_document_list_max` is handed to its listeners: the long-standing
	 * defensive ceiling. Whether it is also APPLIED is each caller's call, see read().
	 */
	public const FILTER_DEFAULT = 2000;

	/**
	 * What to apply.
	 *
	 * A site that has not hooked the filter gets `$unhooked`; a site that has gets what
	 * its listener returns, clamped at 0, and 0 means no ceiling at all. A hooked value
	 * never falls back to `$unhooked`, so a listener can lift a caller's default.
	 *
	 * @param int $unhooked Ceiling for a site that has not hooked the filter. 0 = none,
	 *                      which is what the hub and the acknowledgements list use.
	 * @return int The ceiling to apply. 0 = unbounded.
	 */
	public static function read( int $unhooked = 0 ): int {
		if ( ! has_filter( 'dpma_document_list_max' ) ) {
			return max( 0, $unhooked );
		}

		return max( 0, (int) apply_filters( 'dpma_document_list_max', self::FILTER_DEFAULT ) );
	}
}
