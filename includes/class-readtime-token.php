<?php
/**
 * Server-side bound on the reading time an acknowledgement claims.
 *
 * Read-time capture measures dwell in the reader's browser, so on its own the
 * number is whatever the request says it is: a single POST of
 * `dwell_seconds=99999` used to land on the acknowledgement record as evidence
 * (F10-11 / P17-01).
 *
 * When the acknowledgement form is rendered for a logged-in reader, Free stamps
 * it with a signed render-time token: the UTC time the form was rendered, bound
 * to the user, the document and its version with an HMAC over the site's auth
 * salt. Nothing is stored — the token carries its own time and the signature
 * proves the server issued it. On submit the token is checked (signature, same
 * user, same document and version, not from the future) and the claimed dwell
 * is clamped to the time that has really passed since the render. Without a
 * valid token the dwell is "unverified": it is not recorded.
 *
 * What the bound does and does not prove: the reader cannot claim more time
 * than has passed since the form was rendered. A form left open, or fetched and
 * submitted later, still counts that time (the token has no maximum age). Time
 * since render is not proof of reading (the browser still decides how much of it
 * counted), so the bound is a deterrent, not proof. Reading reach
 * (scroll / blocks seen) cannot be bounded on the server at all; it is kept and
 * labelled as client-reported wherever it is exported.
 *
 * Page caching: the form is rendered for logged-in readers only, which page
 * caches normally bypass. If a cache does serve the form anyway, the token in
 * it is older than the page view, so the bound is looser than the real time
 * on the page (never tighter — a legitimate reader is not refused by it), but
 * it still cannot exceed the time since that cached render. A form cached for
 * one user and served to another carries the wrong user, fails verification
 * and is treated as unverified — the same as the acknowledgement nonce, which
 * fails in that case already.
 *
 * @package Dpma
 * @since   1.0.0
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Signed render-time token for read-time capture.
 */
final class Readtime_Token {

	/**
	 * POST field the acknowledgement script sends the token in.
	 */
	public const FIELD = 'readtime_token';

	/**
	 * Form attribute the token is rendered into.
	 */
	public const ATTRIBUTE = 'data-readtime-token';

	/**
	 * Mint a token for a form rendered now.
	 *
	 * Shape: "{rendered_at}.{hex_hmac}" — the user, document and version are
	 * known to the server on submit, so only the time travels with the
	 * signature that binds them.
	 *
	 * @param int      $user_id     Reader the form is rendered for.
	 * @param int      $document_id Document being acknowledged.
	 * @param string   $version     Document version shown.
	 * @param int|null $now         Render time (UTC Unix seconds); null = now.
	 * @return string
	 */
	public static function issue( int $user_id, int $document_id, string $version, ?int $now = null ): string {
		$rendered_at = null === $now ? time() : $now;
		return $rendered_at . '.' . self::signature( $user_id, $document_id, $version, $rendered_at );
	}

	/**
	 * The render time a token vouches for, or null when it does not verify.
	 *
	 * Fails on a malformed token, a signature that does not match this user,
	 * document and version (a token rendered for someone else, another document,
	 * or a version since replaced), and a render time in the future.
	 *
	 * @param string   $token       Token from the request.
	 * @param int      $user_id     Acknowledging user.
	 * @param int      $document_id Document being acknowledged.
	 * @param string   $version     Document's current version.
	 * @param int|null $now         Verification time (UTC Unix seconds); null = now.
	 * @return int|null Render time (UTC Unix seconds).
	 */
	public static function rendered_at( string $token, int $user_id, int $document_id, string $version, ?int $now = null ): ?int {
		if ( 1 !== preg_match( '/^([0-9]{1,12})\.([0-9a-f]{64})$/', $token, $parts ) ) {
			return null;
		}

		$rendered_at = (int) $parts[1];
		$now         = null === $now ? time() : $now;
		if ( $rendered_at > $now ) {
			return null;
		}

		$expected = self::signature( $user_id, $document_id, $version, $rendered_at );
		return hash_equals( $expected, $parts[2] ) ? $rendered_at : null;
	}

	/**
	 * Bound the posted telemetry by the token.
	 *
	 * Returns the telemetry the acknowledgement is validated and stored with:
	 *
	 *  - `dwell_seconds`  present only when verified: the client-reported dwell
	 *                     clamped to the seconds since the form was rendered.
	 *                     Absent when unverified, so it is not recorded.
	 *  - `scroll_pct`     as posted (client-reported; cannot be bounded here).
	 *
	 * @param array<string,int> $posted      Posted values: optional `dwell_seconds`, `scroll_pct`.
	 * @param string            $token       Token from the request ('' when none).
	 * @param int               $user_id     Acknowledging user.
	 * @param int               $document_id Document being acknowledged.
	 * @param string            $version     Document's current version.
	 * @param int|null          $now         Verification time; null = now.
	 * @return array{dwell_seconds?:int,scroll_pct?:int}
	 */
	public static function bound_telemetry( array $posted, string $token, int $user_id, int $document_id, string $version, ?int $now = null ): array {
		$now         = null === $now ? time() : $now;
		$reported    = isset( $posted['dwell_seconds'] ) ? max( 0, (int) $posted['dwell_seconds'] ) : null;
		$rendered_at = '' === $token ? null : self::rendered_at( $token, $user_id, $document_id, $version, $now );
		$bound       = null === $rendered_at ? null : $now - $rendered_at;

		$telemetry = array();
		if ( null !== $reported && null !== $bound ) {
			$telemetry['dwell_seconds'] = min( $reported, $bound );
		}
		if ( isset( $posted['scroll_pct'] ) ) {
			$telemetry['scroll_pct'] = (int) $posted['scroll_pct'];
		}

		return $telemetry;
	}

	/**
	 * HMAC over the bound fields.
	 *
	 * The purpose label keeps this signature from ever matching one minted for
	 * a different token type over the same salt.
	 *
	 * @param int    $user_id     User ID.
	 * @param int    $document_id Document ID.
	 * @param string $version     Document version.
	 * @param int    $rendered_at Render time (UTC Unix seconds).
	 * @return string Hex SHA-256 HMAC.
	 */
	private static function signature( int $user_id, int $document_id, string $version, int $rendered_at ): string {
		$payload = (string) wp_json_encode(
			array(
				'p' => 'dpma-readtime',
				'u' => $user_id,
				'd' => $document_id,
				'v' => $version,
				't' => $rendered_at,
			)
		);
		return hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}
}
