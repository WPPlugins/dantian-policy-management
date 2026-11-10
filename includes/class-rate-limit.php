<?php
/**
 * Rate Limit — one definition of the public-endpoint abuse guard.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-atomic.php';

/**
 * Class Rate_Limit
 *
 * Transient-counter throttle for public endpoints: a request over the limit
 * gets a refusal instead of reaching the handler.
 *
 * Extracted while fixing F2-04. Three copies of this counter had grown
 * independently — the REST collection helper, the token-approval endpoint, and
 * the one the PDF endpoint was about to need. Three copies is three places for
 * the policy to drift, and the drift is invisible: a throttle that silently
 * stops throttling looks exactly like a throttle that is working.
 *
 * The class deliberately decides only ONE thing — "is this caller over its
 * allowance?" — and returns a bool. Response shape stays at the call site,
 * because the callers genuinely differ: REST routes return a `WP_REST_Response`
 * or `WP_Error`, and an `init`-hooked download handler must `wp_die()`. Folding
 * the response in here would force one of them into the wrong shape.
 */
class Rate_Limit {

	/**
	 * Default ceiling for browsing-shaped endpoints.
	 *
	 * Generous on purpose: this stops scripted enumeration of the corpus, not
	 * people. Guessing-shaped endpoints (token brute force) pass a much lower
	 * explicit limit.
	 */
	public const DEFAULT_LIMIT = 60;

	/**
	 * Prefix of every counter's name (a transient, or an object-cache key).
	 *
	 * The privacy registry's `rate_limit_counters` store declares this prefix as
	 * its key (PV-F-S40-01); a unit test requires the two to agree. The registry
	 * cannot reference this class: uninstall reads the registry without it.
	 */
	public const KEY_PREFIX = 'dpma_rl_';

	/**
	 * Object-cache group for the atomic counter.
	 */
	private const CACHE_GROUP = 'dpma_rate_limit';

	/**
	 * Whether an anonymous caller has exhausted its allowance for a bucket.
	 *
	 * Returns false immediately for logged-in users: they are accountable
	 * through the audit trail and their own capability checks, and throttling
	 * them turns fast clicking into an error.
	 *
	 * That exemption is right for browsing-shaped endpoints only. An endpoint
	 * that is guessing-shaped (a token) or expensive per hit (a PDF render)
	 * calls {@see self::exceeded()} instead, which counts members too.
	 *
	 * @param string $bucket Short endpoint identifier. Keeps allowances independent,
	 *                       so a burst on one endpoint cannot exhaust another's.
	 * @param string $scope  Optional extra key component (e.g. a post ID) for
	 *                       per-object rather than per-endpoint limiting.
	 * @param int    $limit  Requests permitted per window.
	 * @param int    $window Window length in seconds.
	 * @return bool True when the caller is over the limit and must be refused.
	 */
	public static function anonymous_exceeded(
		string $bucket,
		string $scope = '',
		int $limit = self::DEFAULT_LIMIT,
		int $window = MINUTE_IN_SECONDS
	): bool {
		if ( is_user_logged_in() ) {
			return false;
		}

		return self::exceeded( $bucket, $scope, $limit, $window );
	}

	/**
	 * Whether the caller — signed in or not — has exhausted its allowance for a bucket.
	 *
	 * F-S22-04 / F-S24-02 / F-S33-03 — the one counter, with no login exemption.
	 * A signed-in member is counted under their own user ID, so members who
	 * share an address (a school or office NAT) do not share a bucket; a visitor
	 * is counted under the client address, exactly as anonymous_exceeded()
	 * always did (same key, so the two methods share a visitor's count).
	 *
	 * Increments the counter as a side effect when under the limit, so a caller
	 * is one call, not a check-then-record pair that can be forgotten halfway.
	 *
	 * Key shape is `dpma_rl_<bucket>_<32 hex>`. The hex is
	 * `wp_hash( [scope|]subject )`, the subject being the client address as
	 * {@see self::address_subject()} reduces it (an IPv6 address counts as its
	 * /64) or `u:<user ID>`: keyed with the site's salts, so a transient name (visible to
	 * anyone who can read the options table or an object-cache key list) does
	 * not expose an address that a bare md5 of the 2^32 IPv4 space, or a user ID
	 * that a bare md5 of small integers, would give back.
	 *
	 * @param string $bucket Short endpoint identifier.
	 * @param string $scope  Optional extra key component (e.g. a post ID).
	 * @param int    $limit  Requests permitted per window.
	 * @param int    $window Window length in seconds.
	 * @return bool True when the caller is over the limit and must be refused.
	 */
	public static function exceeded(
		string $bucket,
		string $scope = '',
		int $limit = self::DEFAULT_LIMIT,
		int $window = MINUTE_IN_SECONDS
	): bool {
		$subject = is_user_logged_in() ? 'u:' . (int) get_current_user_id() : self::address_subject( self::client_ip() );
		$key     = self::KEY_PREFIX . $bucket . '_' . wp_hash( ( '' !== $scope ? $scope . '|' : '' ) . $subject );

		// F20-06 — with a persistent object cache the counter is atomic:
		// wp_cache_add() seeds it (a no-op when it exists) and wp_cache_incr()
		// bumps it in one step, so concurrent requests cannot each read N and
		// write N+1, and nothing is written to wp_options.
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, self::CACHE_GROUP, $window );
			$count = wp_cache_incr( $key, 1, self::CACHE_GROUP );

			if ( false !== $count ) {
				return $count > $limit;
			}
			// The increment failed (entry evicted between the two calls, or the
			// backend refused): fall through to the transient counter.
		}

		// No persistent object cache: a transient counter. A transient has no
		// atomic increment, so under heavy concurrency this is approximate — it
		// can overrun the limit by about the level of concurrency. It stays an
		// abuse guard, not an exact quota, and stays lock-free: this runs on
		// every anonymous request, where Atomic::reserve()'s mutex would add two
		// writes per hit.
		//
		// F-S24-01 — the window is fixed, as on the object-cache path above. A
		// bare count re-written with set_transient( …, $window ) renewed the
		// expiry on every hit, so a steady trickle under the limit kept one
		// window alive for ever and a shared address was eventually refused.
		// The value now carries the window's end and every write's TTL is the
		// time left until it (Atomic::window_add(), the one window rule).
		$now  = time();
		$next = Atomic::window_add( get_transient( $key ), 1, $limit, $window, $now );

		if ( null === $next ) {
			return true;
		}

		set_transient( $key, $next, max( 1, $next['expires'] - $now ) );

		return false;
	}

	/**
	 * Delete the expired transient counters of this throttle.
	 *
	 * Without a persistent object cache each counter is a pair of `wp_options`
	 * rows (the value and its timeout), one per subject, bucket and document.
	 * WordPress removes an expired transient only when it is read again, so a
	 * counter nobody returns to stays for as long as the site runs. This removes
	 * the pairs whose timeout has passed: rows `get_transient()` already treats as
	 * gone, so no throttle changes. A counter with a longer window has not expired
	 * and is untouched, as is the edit-suggestion counter (`dpma_sugg_rl_`), which
	 * this prefix does not match.
	 *
	 * Runs on the hourly `dpma_flush_view_buffer` event (wired in Cron). A no-op
	 * with a persistent object cache: the counters live there and expire there.
	 *
	 * @return void
	 */
	public static function purge_expired(): void {
		if ( wp_using_ext_object_cache() ) {
			return;
		}

		global $wpdb;

		// The same shape as core's delete_expired_transients(), scoped to this prefix. A
		// transient's value row is `_transient_<name>` and its timeout row
		// `_transient_timeout_<name>`; the 12th character on is the name.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retention purge of this class's own expired transient pairs; core has no API scoped to a prefix. Identifiers via %i, every value bound.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE a, b FROM %i a, %i b WHERE a.option_name LIKE %s AND b.option_name = CONCAT( %s, SUBSTRING( a.option_name, %d ) ) AND b.option_value < %d',
				$wpdb->options,
				$wpdb->options,
				$wpdb->esc_like( '_transient_' . self::KEY_PREFIX ) . '%',
				'_transient_timeout_',
				strlen( '_transient_' ) + 1,
				time()
			)
		);
	}

	/**
	 * The part of a client address a throttle counts as one visitor.
	 *
	 * An IPv4 address is returned as it is. An IPv6 address is reduced to its
	 * /64 network prefix: a single host or subscriber holds a whole /64 (often a
	 * /56 or larger) and can rotate through its addresses freely, so keying on the
	 * full address lets one client mint a fresh throttle identity per request.
	 * An IPv4-mapped IPv6 address (::ffff:a.b.c.d) is the same host as that IPv4
	 * address and counts as it. A value that is not an IP address is returned
	 * unchanged. This is the one rule the plugin's anonymous throttles use for
	 * their key, so it cannot drift between them.
	 *
	 * @param string $ip A client IP address, or ''.
	 * @return string The IPv4 address, the IPv6 /64 prefix (for example `2001:db8:1:2::`), or $ip unchanged.
	 */
	public static function address_subject( string $ip ): string {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}

		$packed = inet_pton( $ip );
		if ( false === $packed || 16 !== strlen( $packed ) ) {
			return $ip;
		}

		if ( str_repeat( "\0", 10 ) . "\xff\xff" === substr( $packed, 0, 12 ) ) {
			$v4 = inet_ntop( substr( $packed, 12 ) );
			return false === $v4 ? $ip : $v4;
		}

		$prefix = inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) );

		return false === $prefix ? $ip : $prefix;
	}

	/**
	 * The address a caller is throttled under.
	 *
	 * Defaults to the connection address (REMOTE_ADDR). Behind a reverse proxy,
	 * load balancer, CDN or a school or corporate NAT that is one shared address
	 * for every visitor, so the whole site would share a single bucket. The
	 * `dpma_rate_limit_client_ip` filter lets a site owner (or a proxy plugin)
	 * resolve the real client from a header its own trusted proxy sets.
	 * X-Forwarded-For and friends are never read here: they are
	 * attacker-controlled unless a proxy the site trusts overwrites them, and
	 * only the site owner knows whether one does.
	 *
	 * @return string A valid IP address, or '' when none can be determined.
	 */
	private static function client_ip(): string {
		$remote = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Filters the client IP address used to key the rate limit of a caller who is not signed in.
		 *
		 * Return the real client address when the site sits behind a proxy that
		 * you trust to set a forwarded-for header. A value that is not a valid IP
		 * address is ignored and the connection address is used instead.
		 *
		 * @param string $remote_addr The connection address (REMOTE_ADDR).
		 */
		$ip = apply_filters( 'dpma_rate_limit_client_ip', $remote );

		return ( is_string( $ip ) && false !== filter_var( $ip, FILTER_VALIDATE_IP ) ) ? $ip : $remote;
	}
}
