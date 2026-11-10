<?php
/**
 * Whether the upgrade path has anything to do (F-S27-03).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * The one statement of "nothing to upgrade", shared by the bootstrap and the Activator.
 *
 * `admin_init` (priority 1) runs Activator::maybe_upgrade() on every admin
 * request, admin-ajax and admin-post included, logged out or not. Loading the
 * Activator only to learn that nothing is pending cost every one of them a
 * large file. The bootstrap asks {@see is_current()} first and loads the
 * Activator only when it answers false; the Activator asks the same methods for
 * each of its own early returns, so the fast path cannot drift from the work it
 * skips.
 *
 * A leaf, like Schema_Stamp: the option names it shares with other classes are
 * read from their constants (classes the plugin loads on every request anyway,
 * or the autoloader finds), and every option it reads is autoloaded, so the
 * steady-state answer costs no query.
 *
 * A false "current" would skip migrations and schema repair on every admin load,
 * so each check errs toward false: a marker present but not autoloaded, or a
 * state the Activator itself would leave alone (a deferred retry), reads as
 * "not current" and simply loads the Activator as before.
 *
 * @since 1.0.0
 */
final class Upgrade_State {

	/**
	 * Autoloaded stamp of the tables seen to exist, for one schema version
	 * (F-S40-02). Read by dpma_owned_table_exists().
	 */
	public const VERIFIED_TABLES_OPTION = 'dpma_tables_verified';

	/**
	 * Whether Activator::maybe_upgrade() has nothing to do on this install.
	 *
	 * True only when every one of its gates is closed: the schema is this build's
	 * (not older, not a newer release's — that one shows a notice), no versioned
	 * step and no event-log subject backfill is pending, and the verified-tables
	 * stamp is this schema's.
	 *
	 * @return bool
	 */
	public static function is_current(): bool {
		return ! Schema_Stamp::is_newer()
			&& ! self::schema_steps_pending()
			&& self::verified_tables_current();
	}

	/**
	 * Whether a schema version step or the event-log subject-index backfill
	 * (D-12) is still to run.
	 *
	 * Callers outside the bootstrap rule out a newer release's schema first
	 * (Schema_Stamp::is_newer()); this compares the version as classified.
	 *
	 * @return bool
	 */
	public static function schema_steps_pending(): bool {
		return self::schema_steps_runnable( false );
	}

	/**
	 * Whether one of the steps {@see schema_steps_pending()} names may run now.
	 *
	 * The same arms, except that a subject-index backfill (D-12) held by the
	 * schema retry throttle (`dpma_schema_retry_after`, a host that refused the
	 * index table) does not count: inside that window the backfill returns
	 * without work, so taking the upgrade lock for it would only write and
	 * delete the lock row (F-S27-01). The caller reads the throttle, and only
	 * while the marker is absent. A version step stays runnable either way.
	 *
	 * @param bool $subjects_throttled Whether the subject-index backfill is inside its retry window.
	 * @return bool
	 */
	public static function schema_steps_runnable( bool $subjects_throttled ): bool {
		return Schema_Stamp::is_below_build()
			|| ( ! $subjects_throttled && ! self::event_subjects_ready() );
	}

	/**
	 * Whether the event-log subject index (D-12) is complete: its autoloaded
	 * marker exists.
	 *
	 * @return bool
	 */
	public static function event_subjects_ready(): bool {
		return array_key_exists( Event_Log::SUBJECTS_READY_OPTION, wp_load_alloptions() );
	}

	/**
	 * Whether the verified-tables stamp is this schema version's (F-S40-02).
	 *
	 * @return bool
	 */
	public static function verified_tables_current(): bool {
		$stamp = get_option( self::VERIFIED_TABLES_OPTION, array() );

		return is_array( $stamp ) && ( $stamp['version'] ?? '' ) === DPMA_DB_VERSION;
	}
}
