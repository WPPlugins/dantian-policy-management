<?php
/**
 * The stored schema version, classified against this build (F-S1-01).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Reads `dpma_db_version` as a schema version — the one runtime place that does.
 *
 * Every runtime reader asks here: the admin_init fast path in the main plugin
 * file (through Upgrade_State) and the Activator. A leaf class with no
 * dependencies: the fast path runs on every admin request, which must not load
 * the Activator (PF-F11-2), and it is a class rather than a helper function so
 * the unit tier can load it without defining global functions its tests stub.
 * No query: the option is autoloaded.
 *
 * The three states:
 *
 * - `none`    nothing stored yet. Reads as 1.0.0.
 * - `current` a stamp at or below DPMA_DB_VERSION.
 * - `newer`   any stamp above this build: a newer release migrated this
 *             database and the site was rolled back. It reads as itself — at
 *             least this build — so readers stay on the new paths, no step
 *             re-runs and the stamp is never reset.
 *
 * @since 1.0.0
 */
final class Schema_Stamp {

	public const NONE    = 'none';
	public const CURRENT = 'current';
	public const NEWER   = 'newer';

	/**
	 * Classify the stored schema version.
	 *
	 * @return array{kind: 'none'|'current'|'newer', version: string} The state, and
	 *         the version readers compare against.
	 */
	public static function classify(): array {
		$stored = get_option( 'dpma_db_version', false );
		if ( false === $stored || '' === (string) $stored ) {
			return array(
				'kind'    => self::NONE,
				'version' => '1.0.0',
			);
		}

		$stored = (string) $stored;
		if ( version_compare( $stored, DPMA_DB_VERSION, '<=' ) ) {
			return array(
				'kind'    => self::CURRENT,
				'version' => $stored,
			);
		}

		return array(
			'kind'    => self::NEWER,
			'version' => $stored,
		);
	}

	/**
	 * The version readers compare a gate against: none reads as 1.0.0, any
	 * other stamp as stored.
	 *
	 * @return string
	 */
	public static function version(): string {
		return self::classify()['version'];
	}

	/**
	 * Whether the stored schema is below this build's: a version step is still
	 * to run. False for a newer release's stamp, which reads as itself.
	 *
	 * @return bool
	 */
	public static function is_below_build(): bool {
		return version_compare( self::version(), DPMA_DB_VERSION, '<' );
	}

	/**
	 * Whether a newer release migrated this database (the site was rolled back).
	 *
	 * @return bool
	 */
	public static function is_newer(): bool {
		return self::NEWER === self::classify()['kind'];
	}
}
