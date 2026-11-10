<?php
/**
 * Options-row mutex (INSERT IGNORE), shared by the private-storage layout
 * migration, the upgrade lock and the async job runner's lease; also the
 * atomic write-once option row ({@see Option_Lock::insert_once()}).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * An atomic lock held as one non-autoloaded options row.
 *
 * Extracted from Private_Storage::acquire_lock()/release_lock() (same SQL), and
 * name-parameterised so the async job pipeline can lease one job at a time
 * (D-4). The row value is "<unix time>:<random>": the leading integer is the
 * lock's age, the rest makes each holder's token unique.
 *
 * Why not add_option(): core implements it as INSERT … ON DUPLICATE KEY UPDATE
 * behind a get_option() pre-check, so two concurrent requests can both "add" the
 * row. INSERT IGNORE is atomic: exactly one of any number of concurrent callers
 * inserts it. This is the pattern core's WP_Upgrader::create_lock() uses.
 *
 * Every read here is an uncached direct query on purpose: a lock read through
 * the object cache can be stale on a persistent cache, which would defeat it.
 */
final class Option_Lock {

	/**
	 * Take the lock, taking over one abandoned by a crashed holder.
	 *
	 * A lock older than $ttl seconds is abandoned. It is taken over by deleting
	 * only the exact row that was read, so two takers cannot both clear a lock
	 * the first of them has already re-taken; only one re-insert then succeeds.
	 *
	 * @param string $name Option name of the lock row.
	 * @param int    $ttl  Seconds after which a held lock counts as abandoned.
	 * @return string|null The token to refresh/release the lock with, or null when it could
	 *                     not be had: another holder has it, or the database refused the row.
	 *                     {@see self::attempt()} tells the two apart.
	 */
	public static function acquire( string $name, int $ttl ): ?string {
		$token = self::attempt( $name, $ttl );

		return false === $token ? null : $token;
	}

	/**
	 * Take the lock as {@see self::acquire()} does, and say why it could not be had.
	 *
	 * A caller that only skips its work on failure wants acquire(). This is for one
	 * that treats the two failures differently: a live holder is contention, and a
	 * refused INSERT is the database failing. A live row seen after a refused INSERT
	 * is "held": the lock exists and is someone else's, whatever the INSERT hit.
	 *
	 * @param string $name Option name of the lock row.
	 * @param int    $ttl  Seconds after which a held lock counts as abandoned.
	 * @return string|false|null The token; null when another holder has it; false when the
	 *                           database refused the row and no live holder could be read.
	 */
	public static function attempt( string $name, int $ttl ): string|false|null {
		$token   = self::new_token();
		$refused = false;

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			$inserted = self::insert_ignore( $name, $token );
			if ( 1 === (int) $inserted ) {
				return $token;
			}
			$refused = false === $inserted;

			$held = self::read( $name );
			if ( null !== $held && (int) $held > time() - $ttl ) {
				return null; // Held by a live holder.
			}
			if ( null !== $held ) {
				// Abandoned. Delete only the exact row seen.
				self::delete_exact( $name, $held );
			}
			// Either way the row is gone (released, or just cleared): try the INSERT once more.
		}

		return $refused ? false : null;
	}

	/**
	 * Renew a held lock: compare-and-swap of the holder's own token for a fresh
	 * one, so the lock's age restarts. Fails when the row no longer carries the
	 * token (it was taken over), which tells a long-running holder it has lost
	 * the lock and must stop.
	 *
	 * @param string $name  Option name of the lock row.
	 * @param string $token Token currently held.
	 * @return string|null The new token, or null when the lock is no longer this holder's.
	 */
	public static function refresh( string $name, string $token ): ?string {
		global $wpdb;

		$fresh   = self::new_token();
		$updated = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-swap on the mutex row; must hit the row, not a cache.
			$wpdb->prepare(
				'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s',
				$wpdb->options,
				$fresh,
				$name,
				$token
			)
		);

		return 1 === (int) $updated ? $fresh : null;
	}

	/**
	 * Release the lock taken with the given token.
	 *
	 * Deleting by name AND token leaves a lock that was taken over from a holder
	 * which outlived the TTL to its new holder.
	 *
	 * @param string $name  Option name of the lock row.
	 * @param string $token Token returned by acquire() or refresh().
	 * @return void
	 */
	public static function release( string $name, string $token ): void {
		self::delete_exact( $name, $token );
	}

	/**
	 * The lock row's current value, uncached (null when there is no row).
	 *
	 * @param string $name Option name of the lock row.
	 * @return string|null
	 */
	public static function read( string $name ): ?string {
		global $wpdb;

		$held = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Uncached read of the mutex row: the lock's age must be current.
			$wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name )
		);

		return null === $held ? null : (string) $held;
	}

	/**
	 * Delete the lock row only while it still holds $value.
	 *
	 * @param string $name  Option name of the lock row.
	 * @param string $value Exact value the row must carry.
	 * @return void
	 */
	public static function delete_exact( string $name, string $value ): void {
		global $wpdb;

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-delete of the mutex row.
			$wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $name, $value )
		);
	}

	/**
	 * One atomic INSERT IGNORE of a non-autoloaded options row.
	 *
	 * The raw query result is returned, not a bool: attempt() tells a refused
	 * INSERT (false) from a row that already existed (0).
	 *
	 * @param string $name  Option name.
	 * @param string $value Option value.
	 * @return int|bool Rows inserted (1 or 0), or false when the database refused it.
	 */
	private static function insert_ignore( string $name, string $value ): mixed {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic first-writer-wins row on the options table (INSERT IGNORE, as core's WP_Upgrader::create_lock): add_option() is a cached pre-check then an upsert, so no WP API is atomic, and a cached read would defeat the lock.
		return $wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i ( option_name, option_value, autoload ) VALUES ( %s, %s, %s )',
				$wpdb->options,
				$name,
				$value,
				'off'
			)
		);
	}

	/**
	 * Write a non-autoloaded option row only if no row of that name exists.
	 *
	 * The first-writer-wins primitive for a value that must be fixed once and then
	 * never move (the privacy hash key, {@see Privacy::ensure_hash_key()}). core's add_option() is not it:
	 * it is `INSERT … ON DUPLICATE KEY UPDATE` behind a cached get_option()
	 * pre-check, so two requests that both pass the pre-check both "add" the row
	 * and the later one overwrites. One INSERT IGNORE is atomic.
	 *
	 * The caller's own request cache is cleared so a following get_option() reads
	 * the stored value (whoever won) rather than a cached "no such option".
	 *
	 * @param string     $name  Option name.
	 * @param string|int $value Scalar value to store.
	 * @return bool True when this call inserted the row; false when one already existed.
	 */
	public static function insert_once( string $name, $value ): bool {
		$inserted = self::insert_ignore( $name, (string) $value );

		self::forget_cached( $name );

		return 1 === (int) $inserted;
	}

	/**
	 * Drop this request's cached copy of one non-autoloaded option, so the next
	 * get_option() reads the database.
	 *
	 * Two caches can hold a stale answer: the option's own object-cache entry, and the
	 * `notoptions` entry that remembers an option as missing. Only THIS name is taken
	 * out of `notoptions`, as core's add_option() and update_option() do: that entry is
	 * shared by every option on the site, and deleting it whole would send every other
	 * missing option back to the database.
	 *
	 * Not for an autoloaded option: its value is held in `alloptions`, which this leaves.
	 *
	 * @param string $name Option name.
	 * @return void
	 */
	public static function forget_cached( string $name ): void {
		$not_options = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $not_options ) && isset( $not_options[ $name ] ) ) {
			unset( $not_options[ $name ] );
			wp_cache_set( 'notoptions', $not_options, 'options' );
		}

		wp_cache_delete( $name, 'options' );
	}

	/**
	 * A fresh "<unix time>:<random>" token.
	 *
	 * @return string
	 */
	private static function new_token(): string {
		return time() . ':' . bin2hex( random_bytes( 4 ) );
	}
}
