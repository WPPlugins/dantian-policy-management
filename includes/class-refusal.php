<?php
/**
 * The one way an admin or admin-post handler refuses a request with a page.
 *
 * @package Dpma
 */

declare( strict_types=1 );

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Class Refusal
 *
 * `wp_die( $message )` with no title or arguments answers 500, which monitoring
 * reads as an outage and which tells a caller nothing true. A handler reached
 * straight through admin-post.php has no menu-page check in front of it, so its
 * refusal is the only thing the client sees. This helper picks the status once:
 * 403 for "you may not" (a failed nonce included), 404 for "no such thing",
 * 400 for "that request makes no sense".
 *
 * The caller passes the plain translated message. It is escaped here, where it
 * reaches `wp_die()`, so no caller hands `wp_die()` a pre-escaped variable.
 */
final class Refusal {

	/**
	 * End the request with a refusal page.
	 *
	 * @param string $message Translated plain-text message.
	 * @param int    $status  HTTP status: 403 (default), 404 or 400.
	 * @return never
	 */
	public static function deny( string $message, int $status = 403 ): never {
		wp_die(
			esc_html( $message ),
			'',
			array(
				'response'  => (int) $status,
				'back_link' => true,
			)
		);
	}
}
