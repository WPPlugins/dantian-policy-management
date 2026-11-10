<?php
/**
 * The Setup Wizard's page pointers, readable without loading the wizard.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Front-end-safe lookup of the pages the Setup Wizard created.
 *
 * The wizard class is admin-only and large; the front end (the My
 * Acknowledgements link) needs only the "is this wizard page still live" rule,
 * so the rule lives here and the wizard calls it directly.
 */
final class Wizard_Pages {

	/**
	 * The page the wizard created for a key, when it still exists as a live page.
	 *
	 * The stored page ID is only a pointer: an admin who trashes or deletes the
	 * page leaves it dangling, and anything that read the option alone would treat
	 * that page as present forever. Only a published or private page counts; a
	 * trashed, deleted or draft page counts as absent.
	 *
	 * @param string $key Page definition key (hub, my_acks, …).
	 * @return int Page ID, or 0 when none was created or it is gone.
	 */
	public static function live_page_id( string $key ): int {
		$page_id = (int) get_option( 'dpma_wizard_page_' . $key );

		return ( $page_id > 0 && in_array( get_post_status( $page_id ), array( 'publish', 'private' ), true ) ) ? $page_id : 0;
	}
}
