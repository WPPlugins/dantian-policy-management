<?php
/**
 * Per-source repeat-view throttle, shared by every path that counts a view.
 *
 * Extracted from FAQ_Feedback (F-S36-08) so the front-end document view hook
 * and the FAQ/document AJAX view route claim windows from one store with one
 * source rule, and the feedback throttle keeps using the same store.
 *
 * @package Dpma
 */

declare( strict_types=1 );

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-rate-limit.php';

/**
 * Claims a per-source, per-object throttle window, atomically.
 */
final class View_Throttle {

	/**
	 * Table (without the prefix) holding the throttle rows on hosts without a
	 * persistent object cache (decision D-9).
	 */
	public const TABLE = 'dpma_view_throttle';

	/**
	 * Object-cache group of the throttle keys (persistent caches).
	 */
	private const CACHE_GROUP = 'dpma_throttle';

	/**
	 * Default per-source throttle window for view tracking, in seconds.
	 *
	 * Shorter than feedback (10s vs 60s) so genuine rapid re-reads are
	 * allowed while still preventing view-count inflation via scripted spam.
	 */
	private const DEFAULT_VIEW_SECONDS = 10;

	/**
	 * Cookie name used as a fallback throttle key for view tracking when no request IP can be resolved.
	 */
	private const COOKIE = 'dpma_faq_throttle';

	/**
	 * The repeat-view throttle window in seconds, after the
	 * `dpma_view_throttle_seconds` filter. 0 means every view counts.
	 *
	 * The one place the window is read: the claim sites enforce it and the
	 * frontend config island ships it, so the browser can skip a view beacon the
	 * server would drop anyway (F-S12-04) without the two ever disagreeing about
	 * a filtered value.
	 *
	 * @return int Window in seconds, never negative.
	 */
	public static function view_seconds(): int {
		/**
		 * Filter the per-source repeat-view throttle window (seconds).
		 *
		 * Applies to every counted view of a document or FAQ: the page itself and
		 * the AJAX view route. Default: 10. Return 0 to count every view.
		 *
		 * @param int $seconds Throttle window in seconds.
		 */
		$seconds = (int) apply_filters( 'dpma_view_throttle_seconds', self::DEFAULT_VIEW_SECONDS );

		return max( 0, $seconds );
	}

	/**
	 * Claim a per-source, per-object throttle window, atomically.
	 *
	 * The one store every anti-abuse throttle shares (views and feedback), so
	 * none writes `wp_options`:
	 * - Persistent object cache: one wp_cache_add() — add-if-absent, so a live
	 *   key means "seen inside the window". No database write.
	 * - Otherwise: the `dpma_view_throttle` table, in at most two statements. An
	 *   UPDATE renews the row when its window has expired (1 affected row: this
	 *   request holds the window); failing that, an INSERT IGNORE creates it (1:
	 *   this request holds the window; 0: a live row exists, a repeat inside the
	 *   window). The UPDATE's WHERE admits only rows it changes, so the decision
	 *   holds on a connection that reports matched rows too (CLIENT_FOUND_ROWS),
	 *   and concurrent requests serialise on the row lock: of them only one claims.
	 *   Expired rows are deleted hourly by purge().
	 * Both times in the claim come from PHP's clock, so the window does not
	 * depend on the database server's clock agreeing with the web server's.
	 *
	 * Post IDs are unique across post types, so documents and FAQs share the
	 * table without colliding.
	 *
	 * @param string $purpose      What the window throttles ('view' or 'feedback'); part of the hashed key.
	 * @param int    $object_id    Target post ID.
	 * @param int    $seconds      Window length, above zero.
	 * @param bool   $fail_open    Whether a failed statement (the table is created by the schema build) or an unresolvable source claims the window.
	 * @param bool   $allow_cookie Whether the opaque throttle cookie may stand in for a source that has neither a user nor an address. A path served from full-page caches must not set one.
	 * @return bool True when this request holds the window.
	 */
	public static function claim( string $purpose, int $object_id, int $seconds, bool $fail_open, bool $allow_cookie = false ): bool {
		$source_hash = self::source_hash( $purpose, $allow_cookie );

		// F-S26-01 — no resolvable source (a feedback submission with no user and no
		// address): there is nothing to key a window on, so the caller's own
		// fail-open/fail-closed choice decides — a view counts, a submission is refused.
		if ( '' === $source_hash ) {
			return $fail_open;
		}

		if ( wp_using_ext_object_cache() ) {
			return (bool) wp_cache_add( $source_hash . ':' . $object_id, 1, self::CACHE_GROUP, $seconds );
		}

		global $wpdb;

		$now = time();

		$table   = $wpdb->prefix . self::TABLE;
		$expires = gmdate( 'Y-m-d H:i:s', $now + $seconds );
		$now_sql = gmdate( 'Y-m-d H:i:s', $now );

		// 1. Renew an expired row. The WHERE admits only rows the statement then
		// changes, so its matched set equals its changed set and a connection that
		// reports matched rows (MYSQLI_CLIENT_FOUND_ROWS) cannot inflate the count.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic claim on a plugin-owned throttle table; the result (affected rows) is the throttle decision, so it cannot come from a cache. Identifier via %i, every value bound.
		$renewed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET expires_at = %s WHERE source_hash = %s AND object_id = %d AND expires_at < %s',
				$table,
				$expires,
				$source_hash,
				$object_id,
				$now_sql
			)
		);

		// A failed statement: a view counts (dropping real views is worse than an
		// unthrottled one); a feedback submission is refused, as the claim this
		// replaced refused whenever it could not take its lock.
		if ( false === $renewed ) {
			return $fail_open;
		}

		if ( 0 !== (int) $renewed ) {
			return true;
		}

		// 2. No expired row: insert. IGNORE turns a live row's duplicate key into 0
		// affected rows and touches nothing, so 1 means this request created the
		// window and 0 means a live one exists.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic claim on a plugin-owned throttle table; the result (affected rows) is the throttle decision, so it cannot come from a cache. Identifier via %i, every value bound.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i ( source_hash, object_id, expires_at ) VALUES ( %s, %d, %s )',
				$table,
				$source_hash,
				$object_id,
				$expires
			)
		);

		if ( false === $inserted ) {
			return $fail_open;
		}

		return 0 !== (int) $inserted;
	}

	/**
	 * The throttle source as a keyed one-way hash (64 hex characters).
	 *
	 * The source is the user ID when logged in, else the request IP's throttle
	 * subject (an IPv6 address counts as its /64, see Rate_Limit::address_subject()),
	 * else, when $allow_cookie, the opaque throttle-cookie token. Keyed with the
	 * site's auth salt — the same construction as wp_hash(), with SHA-256 — so the
	 * stored value cannot be reversed by hashing candidate IPs or user IDs without
	 * the salt. The purpose ('view', 'feedback') is part of the keyed message, so
	 * the two throttles never share a row.
	 *
	 * @internal Exposed for claim() and the tests that pin the key.
	 *
	 * @param string $purpose      What the window throttles.
	 * @param bool   $allow_cookie Whether the cookie fallback may stand in for an unresolved address.
	 * @return string The hash, or '' when no source can be resolved.
	 */
	public static function source_hash( string $purpose, bool $allow_cookie ): string {
		$token = self::source_token( $allow_cookie );
		if ( '' === $token ) {
			return '';
		}

		return hash_hmac( 'sha256', $purpose . '|' . $token, wp_salt( 'auth' ) );
	}

	/**
	 * The client IP address used for throttling and audit records.
	 *
	 * @return string IP address, or '' when none can be resolved.
	 */
	public static function client_ip(): string {
		$candidate = '';

		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$candidate = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
			if ( ! filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				$candidate = '';
			}
		}

		/**
		 * Filter the client IP used by every throttle claim (document and FAQ views, FAQ feedback) and by the FAQ feedback record.
		 *
		 * Default is REMOTE_ADDR (unspoofable by the client). Operators with a
		 * known, trusted reverse-proxy topology may opt in to reading a forwarded
		 * header by filtering this value. NEVER honour an arbitrary forwarded
		 * header without a verified trust boundary.
		 *
		 * @param string $candidate The default IP (REMOTE_ADDR if valid, else '').
		 */
		$filtered = (string) apply_filters( 'dpma_faq_client_ip', $candidate );

		if ( '' !== $filtered && filter_var( $filtered, FILTER_VALIDATE_IP ) ) {
			return $filtered;
		}

		return $candidate;
	}

	/**
	 * Delete throttle rows whose window ended over a minute ago.
	 *
	 * Runs on the hourly `dpma_flush_view_buffer` event (wired in Cron). One
	 * DELETE over `expires_idx`; a no-op on hosts that throttle in the object
	 * cache.
	 *
	 * @return void
	 */
	public static function purge(): void {
		global $wpdb;

		$table = $wpdb->prefix . self::TABLE;
		if ( function_exists( 'dpma_owned_table_exists' ) && ! dpma_owned_table_exists( $table ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention purge on a plugin-owned throttle table; nothing to cache. Identifier via %i, cut-off bound.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE expires_at < %s', $table, gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) ) );
	}

	/**
	 * Resolve a per-source throttle token without persisting raw identifiers.
	 *
	 * Order of preference: logged-in user id → server-resolved IP (an IPv6
	 * address as its /64, so a client rotating through its own prefix keeps one
	 * identity) → opaque session cookie set on first contact, when allowed.
	 * Returned value is opaque to the caller; only used as input to
	 * source_hash(), which keys it with the site's salt so the stored key does
	 * not expose the address or user ID it stands for.
	 *
	 * F-S26-01 — the cookie is a value the client chooses, so it is no identity
	 * for a write: a feedback submission with no user and no address gets '' and
	 * is refused by the caller. A view, which fails open, may use it where the
	 * caller allows (the AJAX route; never a cacheable page, F-S36-08).
	 *
	 * @param bool $allow_cookie Whether the cookie fallback may stand in for an unresolved address.
	 * @return string The token, or '' when none can be resolved.
	 */
	private static function source_token( bool $allow_cookie ): string {
		if ( is_user_logged_in() ) {
			return 'u:' . (int) get_current_user_id();
		}

		$ip = self::client_ip();
		if ( '' !== $ip ) {
			return 'i:' . Rate_Limit::address_subject( $ip );
		}

		if ( ! $allow_cookie ) {
			return '';
		}

		// Cookie fallback for environments where REMOTE_ADDR is unreliable.
		// Value is an opaque token, reused until its one-day cookie expires; never used for identification.
		if ( isset( $_COOKIE[ self::COOKIE ] ) ) {
			$existing = sanitize_key( wp_unslash( $_COOKIE[ self::COOKIE ] ) );
			if ( '' !== $existing ) {
				return 'c:' . $existing;
			}
		}

		// Lowercase: later requests read the cookie back through sanitize_key(), which lowercases,
		// so the token hashed now must already be the one they will read.
		$token = strtolower( wp_generate_password( 16, false, false ) );
		// 1-day cookie lifetime. Not renewed: an existing cookie is reused until it expires.
		setcookie(
			self::COOKIE,
			$token,
			array(
				'expires'  => time() + DAY_IN_SECONDS,
				'path'     => defined( 'COOKIEPATH' ) && COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN,
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);

		return 'c:' . $token;
	}
}
