<?php
/**
 * Plural forms for the JSON i18n islands.
 *
 * The Script Modules have no `wp.i18n` and no translation file of their own, and
 * a count-bearing message ("3 results found") cannot be translated as a
 * singular/plural pair: Polish, Russian, Arabic and other locales have three to
 * six forms, so a script that picks "one" for 1 and "other" for everything else
 * shows the wrong form for counts such as 5 or 22 (audit 2026-10-06, F19-03 /
 * F05-07).
 *
 * The server already knows the locale's plural rule — `_n()` applies it. This
 * class asks `_n()` for the translated string at every count from 0 to 199 and
 * ships the DISTINCT strings plus a one-character-per-count index into them, so
 * the browser can select the right form for any count without a parser for the
 * rule itself. Counts of 200 and above reuse the slot of the same last two
 * digits (100 to 199): every plural rule in the WordPress locale set depends
 * only on the last two digits once a count is past 100.
 *
 * Each call site passes a closure that calls `_n()` with literal strings, so the
 * strings are still extracted for translation.
 *
 * Building a table costs SLOTS gettext lookups and a page can print a dozen, so a
 * built table is also kept across requests: every table of a locale is bundled in
 * ONE expiring transient (one read per page, one write after a change). A stored
 * table is trusted only after PROBES counts, chosen to reach every plural form
 * any WordPress locale has, give today's translation again, so a translation or
 * source-string update rebuilds the table instead of serving the old one.
 *
 * @package Dpma
 * @since   1.0.0
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the {forms, map} table assets/js/shared/utils.js reads.
 */
final class Plural_Forms {

	/**
	 * Counts that get their own slot (0 to SLOTS - 1). Counts at or above this
	 * share a slot with the count that has the same last two digits.
	 */
	public const SLOTS = 200;

	/**
	 * Counts a stored table is re-checked against the live translations with: 0 to
	 * 14, then 21, 22, 100, 101 and 111. Between them they land in every plural
	 * form of every locale WordPress ships (Welsh and Irish need 6 and 7, Scottish
	 * Gaelic needs 11 to 13 and 21, Arabic needs 100 to 102 and 3 to 11).
	 */
	private const PROBES = array( 0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 21, 22, 100, 101, 111 );

	/**
	 * How long a locale's bundle is kept. Always set: an expiring transient is a
	 * non-autoloaded row, so the bundle is never read into every request's options.
	 */
	private const TTL = WEEK_IN_SECONDS;

	/**
	 * Tables built or loaded this request, keyed by caller key and locale.
	 *
	 * @var array<string,array{forms:array<int,string>,map:string}>
	 */
	private static array $cache = array();

	/**
	 * The stored bundle per locale (only its usable tables), loaded on first use.
	 *
	 * @var array<string,array<string,array{forms:array<int,string>,map:string}>>
	 */
	private static array $stored = array();

	/**
	 * Locales whose bundle gained a table this request and must be written back.
	 *
	 * @var array<string,true>
	 */
	private static array $fresh = array();

	/**
	 * Whether the write-back is already hooked to `shutdown`.
	 *
	 * @var bool
	 */
	private static bool $flush_scheduled = false;

	/**
	 * Build the plural table for one message.
	 *
	 * @param string   $key       Stable name for the message (cache key).
	 * @param callable $translate Receives an int count and returns the translated
	 *                            string for it: `fn ( int $n ) => _n( '…', '…', $n, 'dantian-policy-management' )`.
	 * @return array{forms:array<int,string>,map:string} `forms` is the list of distinct
	 *         translated strings; `map` has one digit per count (0 to 199) giving the
	 *         index of that count's form in `forms`.
	 */
	public static function table( string $key, callable $translate ): array {
		$locale    = (string) determine_locale();
		$cache_key = $key . '|' . $locale;
		if ( isset( self::$cache[ $cache_key ] ) ) {
			return self::$cache[ $cache_key ];
		}

		$stored = self::stored( $locale );
		if ( isset( $stored[ $key ] ) && self::still_translates_the_same( $stored[ $key ], $translate ) ) {
			self::$cache[ $cache_key ] = $stored[ $key ];
			return self::$cache[ $cache_key ];
		}

		$table                          = self::build( $translate );
		self::$cache[ $cache_key ]      = $table;
		self::$stored[ $locale ][ $key ] = $table;
		self::$fresh[ $locale ]         = true;

		if ( ! self::$flush_scheduled ) {
			self::$flush_scheduled = true;
			add_action( 'shutdown', array( __CLASS__, 'flush' ) );
		}

		return $table;
	}

	/**
	 * Write back every locale bundle that gained a table this request (`shutdown`).
	 *
	 * @return void
	 */
	public static function flush(): void {
		foreach ( array_keys( self::$fresh ) as $locale ) {
			set_transient( self::transient_name( (string) $locale ), self::$stored[ $locale ] ?? array(), self::TTL );
		}
		self::$fresh = array();
	}

	/**
	 * Ask gettext at every slot and collapse the answers into distinct forms plus a map.
	 *
	 * @param callable $translate The call site's closure.
	 * @return array{forms:array<int,string>,map:string}
	 */
	private static function build( callable $translate ): array {
		$forms = array();
		$map   = '';
		for ( $count = 0; $count < self::SLOTS; $count++ ) {
			$text  = (string) $translate( $count );
			$index = array_search( $text, $forms, true );
			if ( false === $index ) {
				$forms[] = $text;
				$index   = count( $forms ) - 1;
			}
			// No locale has more than six forms; a single digit is enough.
			$map .= (string) min( 9, (int) $index );
		}

		return array(
			'forms' => $forms,
			'map'   => $map,
		);
	}

	/**
	 * The transient holding one locale's bundle.
	 *
	 * Public so Meta_Fields::prime_editor_option_caches() primes the same row.
	 *
	 * @param string $locale Locale, e.g. `pl_PL`.
	 * @return string
	 */
	public static function transient_name( string $locale ): string {
		return 'dpma_plural_' . sanitize_key( $locale );
	}

	/**
	 * The usable stored tables for a locale, read once per request.
	 *
	 * The row comes from the database, so nothing in it is trusted until it has the
	 * shape of a table this class builds.
	 *
	 * @param string $locale Locale.
	 * @return array<string,array{forms:array<int,string>,map:string}>
	 */
	private static function stored( string $locale ): array {
		if ( isset( self::$stored[ $locale ] ) ) {
			return self::$stored[ $locale ];
		}

		$raw    = get_transient( self::transient_name( $locale ) );
		$tables = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $key => $table ) {
				if ( is_string( $key ) && self::is_table( $table ) ) {
					$tables[ $key ] = $table;
				}
			}
		}

		self::$stored[ $locale ] = $tables;
		return $tables;
	}

	/**
	 * Whether a value has the shape of a table this class builds.
	 *
	 * @param mixed $table Candidate.
	 * @return bool
	 */
	private static function is_table( $table ): bool {
		if ( ! is_array( $table ) || ! isset( $table['forms'], $table['map'] ) || ! is_array( $table['forms'] ) || ! is_string( $table['map'] ) ) {
			return false;
		}
		if ( self::SLOTS !== strlen( $table['map'] ) || 1 !== preg_match( '/^\d+$/', $table['map'] ) ) {
			return false;
		}
		foreach ( $table['forms'] as $form ) {
			if ( ! is_string( $form ) ) {
				return false;
			}
		}
		// Every map digit must name a form that exists.
		return (int) max( str_split( $table['map'] ) ) < count( $table['forms'] );
	}

	/**
	 * Whether a stored table still agrees with the live translations at the probe counts.
	 *
	 * @param array{forms:array<int,string>,map:string} $table     Stored table.
	 * @param callable                                  $translate The call site's closure.
	 * @return bool
	 */
	private static function still_translates_the_same( array $table, callable $translate ): bool {
		foreach ( self::PROBES as $count ) {
			if ( ( $table['forms'][ (int) $table['map'][ $count ] ] ?? null ) !== (string) $translate( $count ) ) {
				return false;
			}
		}
		return true;
	}
}
