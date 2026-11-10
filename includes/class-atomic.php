<?php
/**
 * Atomic — the plugin's one primitive for check-then-act state: a named mutex
 * and a capped fixed-window counter.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-option-lock.php';

/**
 * Named mutex and capped fixed-window counter, built on {@see Option_Lock}.
 *
 * WHY. Caps, claims and one-shot transitions kept being written as
 * `get_transient()` → compare → `set_transient()` (or `get_post_meta()` →
 * append → `update_post_meta()`). Two concurrent requests both read N and both
 * write N+1, so a daily cap overruns, a "once" action runs twice and an
 * appended entry is lost. Every copy needed the same two things, and this class
 * is the one place they live:
 *
 * - a **mutex** around a short critical section: {@see self::acquire()},
 *   {@see self::release()} and the closure form {@see self::locked()}, with
 *   {@see self::attempt()} for a caller that must tell a held lock from a refused
 *   one. It is the
 *   options-row INSERT IGNORE lock (atomic: exactly one concurrent INSERT wins),
 *   with an optional bounded wait. Never `add_option()`: core implements that as
 *   a get_option() pre-check plus INSERT … ON DUPLICATE KEY UPDATE, so two
 *   requests can both "add" the row (LEARNING-LOG 2026-10-11).
 * - a **capped fixed-window counter** stored as a transient:
 *   {@see self::reserve()} (all-or-nothing, under the mutex) and
 *   {@see self::give_back()}. The value is `array( 'count' => n, 'expires' => t )`
 *   and every write sets the TTL to the time left until `expires`, so the window
 *   is fixed when it opens and never slides: a steady trickle under the limit
 *   cannot keep one window alive for ever (F-S24-01). {@see self::window_add()}
 *   is the pure arithmetic, shared with Rate_Limit's lock-free fallback so the
 *   window rule has one implementation.
 *
 * The mutex row is named `dpma_mutex_<md5(name)>`: fixed length whatever the
 * caller's name, and no user or document id appears in an option name.
 */
final class Atomic {

	/**
	 * Seconds after which a held mutex counts as abandoned (its holder crashed).
	 */
	public const LOCK_TTL = 30;

	/**
	 * Default wait, in milliseconds, for a counter's mutex. Long enough to queue
	 * behind another request's few-millisecond critical section; short enough
	 * that a stuck holder cannot hang a page.
	 */
	public const COUNTER_WAIT_MS = 2000;

	/**
	 * First poll interval, in milliseconds, while waiting for a held mutex. Each
	 * further poll doubles it up to {@see self::POLL_MAX_MS}.
	 */
	private const POLL_MS = 25;

	/**
	 * Longest poll interval, in milliseconds, while waiting for a held mutex.
	 */
	private const POLL_MAX_MS = 250;

	/**
	 * Option-name prefix of the mutex rows.
	 */
	private const ROW_PREFIX = 'dpma_mutex_';

	/**
	 * Take the named mutex, waiting up to $wait_ms for a live holder to finish.
	 *
	 * @param string $name    Logical lock name (any length; hashed into the row name).
	 * @param int    $wait_ms Milliseconds to wait for a held lock; 0 = try once.
	 * @param int    $ttl     Seconds after which a held lock counts as abandoned.
	 * @return string|null The token to release with, or null when it could not be had: it
	 *                     stayed held, or the database refused the row.
	 *                     {@see self::attempt()} tells the two apart.
	 */
	public static function acquire( string $name, int $wait_ms = 0, int $ttl = self::LOCK_TTL ): ?string {
		$token = self::attempt( $name, $wait_ms, $ttl );

		return false === $token ? null : $token;
	}

	/**
	 * Take the named mutex as {@see self::acquire()} does, and say why it could not be had.
	 *
	 * For a caller that must not treat the two failures alike. The answer is the last
	 * poll's: a refusal earlier in the wait (a deadlock victim on the row, say) is polled
	 * past like a held lock, so false means the database was still refusing at the deadline.
	 *
	 * @param string $name    Logical lock name (any length; hashed into the row name).
	 * @param int    $wait_ms Milliseconds to wait for a held lock; 0 = try once.
	 * @param int    $ttl     Seconds after which a held lock counts as abandoned.
	 * @return string|false|null The token to release with; null when it stayed held; false
	 *                           when the database refused the mutex row.
	 */
	public static function attempt( string $name, int $wait_ms = 0, int $ttl = self::LOCK_TTL ): string|false|null {
		$row      = self::row_name( $name );
		$deadline = microtime( true ) + max( 0, $wait_ms ) / 1000;

		$attempt = 0;
		do {
			$token = Option_Lock::attempt( $row, $ttl );
			if ( is_string( $token ) ) {
				return $token;
			}
			$remaining_ms = (int) ceil( ( $deadline - microtime( true ) ) * 1000 );
			if ( $remaining_ms <= 0 ) {
				return $token;
			}
			// Every poll is two primary-DB statements (INSERT IGNORE + read), so the
			// wait backs off with jitter instead of polling at a fixed 25 ms (F-S30-01).
			usleep( self::poll_delay_ms( $attempt++, $remaining_ms, random_int( 50, 100 ) ) * 1000 );
		} while ( true );
	}

	/**
	 * Milliseconds to sleep before the next poll of a held mutex.
	 *
	 * Capped exponential backoff with jitter: the ceiling is 25 ms, 50, 100, 200,
	 * then 250 ms for every later poll, and the delay is a random 50-100% of the
	 * ceiling so waiters queued on one lock do not all poll in step. Never longer
	 * than the time left before the deadline, so the last poll lands on it. Pure
	 * (the jitter is passed in), so the schedule can be tested without sleeping.
	 *
	 * @param int $attempt      Polls made so far, from 0.
	 * @param int $remaining_ms Milliseconds left before the wait's deadline.
	 * @param int $jitter_pct   Share of the ceiling to use, 50 to 100.
	 * @return int Milliseconds, at least 1.
	 */
	private static function poll_delay_ms( int $attempt, int $remaining_ms, int $jitter_pct ): int {
		$ceiling = min( self::POLL_MAX_MS, self::POLL_MS * ( 1 << min( max( 0, $attempt ), 10 ) ) );
		$delay   = intdiv( $ceiling * max( 50, min( 100, $jitter_pct ) ), 100 );

		return max( 1, min( $delay, $remaining_ms ) );
	}

	/**
	 * Release a mutex taken with {@see self::acquire()}.
	 *
	 * @param string $name  Logical lock name.
	 * @param string $token Token acquire() returned.
	 * @return void
	 */
	public static function release( string $name, string $token ): void {
		Option_Lock::release( self::row_name( $name ), $token );
	}

	/**
	 * Run $critical while holding the named mutex; release it however $critical ends.
	 *
	 * The closure's own result is passed out by reference (`use ( &$result )`),
	 * so the boolean here says only whether it ran.
	 *
	 * @param string   $name     Logical lock name.
	 * @param callable $critical The critical section.
	 * @param int      $wait_ms  Milliseconds to wait for a held lock; 0 = try once.
	 * @param int      $ttl      Seconds after which a held lock counts as abandoned.
	 * @return bool True when $critical ran; false when the lock stayed held.
	 */
	public static function locked( string $name, callable $critical, int $wait_ms = 0, int $ttl = self::LOCK_TTL ): bool {
		$token = self::acquire( $name, $wait_ms, $ttl );
		if ( null === $token ) {
			return false;
		}

		try {
			$critical();
		} finally {
			self::release( $name, $token );
		}

		return true;
	}

	/**
	 * Reserve $units of a capped counter, all or nothing.
	 *
	 * The first reservation opens a window of $window seconds; later ones in the
	 * same window add to it, and the window closes at its fixed end. A
	 * reservation that would take the count past $limit is refused and changes
	 * nothing. When the counter's mutex cannot be had within $wait_ms the
	 * reservation is refused as well: a cap that cannot be checked is not granted.
	 *
	 * Zero units reserve nothing (a blast with no recipients): granted at once,
	 * without the mutex or a write. Negative units are refused, as {@see
	 * self::give_back()} refuses fewer than one: a negative reservation would
	 * lower the count and reset the cap.
	 *
	 * @param string $key     Transient name of the counter.
	 * @param int    $units   Units to reserve (not negative).
	 * @param int    $limit   Most units the window may hold.
	 * @param int    $window  Seconds a newly opened window lasts.
	 * @param int    $wait_ms Milliseconds to wait for the counter's mutex.
	 * @return bool True when the units are reserved.
	 */
	public static function reserve( string $key, int $units, int $limit, int $window, int $wait_ms = self::COUNTER_WAIT_MS ): bool {
		if ( $units < 0 ) {
			return false;
		}
		if ( 0 === $units ) {
			return true;
		}

		$granted = false;

		self::locked(
			'counter|' . $key,
			static function () use ( $key, $units, $limit, $window, &$granted ): void {
				$now  = time();
				$next = self::window_add( get_transient( $key ), $units, $limit, $window, $now );
				if ( null === $next ) {
					return;
				}
				set_transient( $key, $next, max( 1, $next['expires'] - $now ) );
				$granted = true;
			},
			$wait_ms
		);

		return $granted;
	}

	/**
	 * Return units a reservation did not use (a send that failed, a blast that
	 * found nobody to mail). The window keeps its end.
	 *
	 * @param string $key     Transient name of the counter.
	 * @param int    $units   Units to return.
	 * @param int    $wait_ms Milliseconds to wait for the counter's mutex.
	 * @return void
	 */
	public static function give_back( string $key, int $units, int $wait_ms = self::COUNTER_WAIT_MS ): void {
		if ( $units < 1 ) {
			return;
		}

		self::locked(
			'counter|' . $key,
			static function () use ( $key, $units ): void {
				$now    = time();
				$stored = get_transient( $key );
				if ( false === $stored ) {
					return; // The window has closed: nothing left to return to.
				}
				$state          = self::window_state( $stored, 0, $now );
				$state['count'] = max( 0, $state['count'] - $units );
				set_transient( $key, $state, max( 1, $state['expires'] - $now ) );
			},
			$wait_ms
		);
	}

	/**
	 * Add $units to a counter's stored value, or refuse.
	 *
	 * Pure: no I/O. The caller writes the result back with a TTL of
	 * `expires - $now`, which is what keeps the window fixed.
	 *
	 * @param mixed $stored The transient's value (false when absent).
	 * @param int   $units  Units to add (not negative).
	 * @param int   $limit  Most units the window may hold.
	 * @param int   $window Seconds a newly opened window lasts.
	 * @param int   $now    Current Unix time.
	 * @return array{count:int,expires:int}|null The new value, or null when it would pass $limit or $units is negative.
	 */
	public static function window_add( $stored, int $units, int $limit, int $window, int $now ): ?array {
		if ( $units < 0 ) {
			return null;
		}

		$state = self::window_state( $stored, $window, $now );
		if ( $state['count'] + $units > $limit ) {
			return null;
		}
		$state['count'] += $units;

		return $state;
	}

	/**
	 * Normalise a stored counter value to its current window.
	 *
	 * A value from before this shape (a bare integer count, written by a request
	 * in flight at deploy) keeps its count and gets a fresh end, so a deploy never
	 * hands out a new allowance. An expired or unreadable value opens a new window.
	 *
	 * @param mixed $stored The transient's value.
	 * @param int   $window Seconds a newly opened window lasts.
	 * @param int   $now    Current Unix time.
	 * @return array{count:int,expires:int}
	 */
	private static function window_state( $stored, int $window, int $now ): array {
		if ( is_array( $stored ) && isset( $stored['count'], $stored['expires'] ) && (int) $stored['expires'] > $now ) {
			return array(
				'count'   => max( 0, (int) $stored['count'] ),
				'expires' => (int) $stored['expires'],
			);
		}

		return array(
			'count'   => is_numeric( $stored ) ? max( 0, (int) $stored ) : 0,
			'expires' => $now + max( 1, $window ),
		);
	}

	/**
	 * The options row a logical lock name maps to.
	 *
	 * @param string $name Logical lock name.
	 * @return string
	 */
	private static function row_name( string $name ): string {
		return self::ROW_PREFIX . md5( $name );
	}
}
