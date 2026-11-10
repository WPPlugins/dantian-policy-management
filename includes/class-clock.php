<?php
/**
 * The one reader of the plugin's UTC timestamp columns.
 *
 * Every plugin-owned DATETIME column is stored on the UTC clock (A-M2).
 * The column type carries no zone, so the basis
 * is a contract between writers and readers — and every timestamp defect this
 * plugin has shipped was a reader re-deciding that basis on its own:
 * `mysql2date()` and `date_create( $v, wp_timezone() )` both read their input
 * as SITE-LOCAL, so on a UTC column they shift the value by the site offset a
 * second time (12–13 hours on this plugin's primary market).
 *
 * This class is that contract in one place:
 *
 * - {@see Clock::parse_utc()} parses with an explicit UTC zone, so it does not
 *   depend on WordPress pinning PHP's default zone to UTC.
 * - {@see Clock::format_utc_for_site()} is THE UTC→display helper.
 * - {@see Clock::utc_to_iso8601()} is THE UTC→evidence (ISO 8601) helper.
 * - {@see Clock::local_day_bounds_utc()} turns admin-typed site-local calendar
 *   days into UTC bounds for SQL against a UTC column.
 * - {@see Clock::format_local_date()}, {@see Clock::today()},
 *   {@see Clock::local_wall_time_ts()}, {@see Clock::local_days_between()} and
 *   {@see Clock::stored_instant()} are
 *   the site-LOCAL calendar side: a
 *   stored `Y-m-d` is a day on the site's calendar, not a UTC instant, so it is
 *   parsed in the site zone and never shifted.
 *
 * An extension should reach these behind a capability check (is_callable()),
 * so it keeps working on a build that predates this class.
 *
 * WP APIs used: wp_date() @since 5.3, wp_timezone() @since 5.3,
 * current_datetime() @since 5.3, get_gmt_from_date() @since 1.2.0 — all well
 * within this plugin's WP 6.7 floor.
 * Source: https://developer.wordpress.org/reference/functions/wp_date/
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * UTC column parsing and site-zone presentation.
 */
final class Clock {

	/**
	 * The MySQL DATETIME shape every plugin-owned column is stored in.
	 */
	private const MYSQL_FORMAT = 'Y-m-d H:i:s';

	/**
	 * Parse a stored UTC DATETIME string.
	 *
	 * Strict on shape: a stored column value is always `Y-m-d H:i:s`, and a
	 * permissive parser would turn a corrupt or relative string ("now",
	 * "tomorrow") into a plausible-looking timestamp on an evidentiary artefact.
	 * Out-of-range parts (`2026-02-30`) are rejected rather than rolled over.
	 *
	 * @param string $mysql Stored value.
	 * @return \DateTimeImmutable|null Instant in UTC, or null for '', the zero
	 *                                 date, or anything unparseable.
	 */
	public static function parse_utc( string $mysql ): ?\DateTimeImmutable {
		$mysql = trim( $mysql );
		if ( '' === $mysql || '0000-00-00 00:00:00' === $mysql ) {
			return null;
		}

		$dt = \DateTimeImmutable::createFromFormat( '!' . self::MYSQL_FORMAT, $mysql, new \DateTimeZone( 'UTC' ) );
		if ( false === $dt ) {
			return null;
		}

		// PHP 8.2+: false when there were no warnings; an array otherwise.
		$errors = \DateTimeImmutable::getLastErrors();
		if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
			return null;
		}

		return $dt;
	}

	/**
	 * Render a stored UTC value in the site's timezone.
	 *
	 * @param string $mysql    Stored UTC value.
	 * @param string $format   PHP date format; '' = the site's date_format + ' ' + time_format.
	 * @param string $fallback Returned when the value is empty or unparseable.
	 * @return string
	 */
	public static function format_utc_for_site( string $mysql, string $format = '', string $fallback = '' ): string {
		$dt = self::parse_utc( $mysql );
		if ( null === $dt ) {
			return $fallback;
		}

		if ( '' === $format ) {
			$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		}

		$out = wp_date( $format, $dt->getTimestamp() );

		return false === $out ? $fallback : (string) $out;
	}

	/**
	 * Format a stored UTC value as ISO 8601 (`2026-10-06T00:30:00+00:00`).
	 *
	 * A format normalisation only — never a timezone conversion.
	 *
	 * @param string $mysql Stored UTC value.
	 * @return string ISO 8601 in UTC, or '' when empty/unparseable.
	 */
	public static function utc_to_iso8601( string $mysql ): string {
		$dt = self::parse_utc( $mysql );

		return null === $dt ? '' : $dt->format( 'c' );
	}

	/**
	 * Parse a SITE-LOCAL calendar day (`Y-m-d`) into midnight of that day in the site zone.
	 *
	 * The one strict reader of the "real site-local Y-m-d" contract: the shape is
	 * exactly four-two-two digits and the day must exist, so `2026-02-30` is
	 * refused rather than rolled over to 2 March and `0000-00-00` or `junk` do not
	 * become a 1970 bound.
	 *
	 * @param string $ymd Candidate `Y-m-d` day (surrounding whitespace is ignored).
	 * @return \DateTimeImmutable|null Midnight of that day in wp_timezone(), or null when it is not a real day.
	 */
	public static function parse_local_day( string $ymd ): ?\DateTimeImmutable {
		$ymd = trim( $ymd );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $ymd ) ) {
			return null;
		}

		$dt = \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, wp_timezone() );
		if ( false === $dt ) {
			return null;
		}

		// PHP 8.2+: false when there were no warnings; an array otherwise.
		$errors = \DateTimeImmutable::getLastErrors();
		if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
			return null;
		}

		return $dt;
	}

	/**
	 * Whether a value is a real `MM-DD` calendar day (a recurring annual date).
	 *
	 * The shape is exactly two-two digits and the day must exist in some year:
	 * `02-29` is accepted (it recurs and is resolved against the year it falls in,
	 * {@see Clock::month_day_in_year()}), while `02-30`, `04-31` and `13-01` are not.
	 * The single validator for every stored annual date, so a format-only regex
	 * cannot admit a day that strtotime() would roll into the next month.
	 *
	 * @param string $mmdd Candidate `MM-DD`.
	 * @return bool
	 */
	public static function is_month_day( string $mmdd ): bool {
		if ( 1 !== preg_match( '/^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/D', $mmdd, $m ) ) {
			return false;
		}

		// 2024: a leap year, so 02-29 stays valid.
		return checkdate( (int) $m[1], (int) $m[2], 2024 );
	}

	/**
	 * Resolve a recurring `MM-DD` date to midnight of that day in a given year, in the site zone.
	 *
	 * 29 February falls on 28 February in a year without one, so an annual date
	 * never rolls into March.
	 *
	 * @param string $mmdd `MM-DD`.
	 * @param int    $year Four-digit year.
	 * @return \DateTimeImmutable|null Null when `$mmdd` is not a real month-day.
	 */
	public static function month_day_in_year( string $mmdd, int $year ): ?\DateTimeImmutable {
		if ( ! self::is_month_day( $mmdd ) ) {
			return null;
		}

		$month = (int) substr( $mmdd, 0, 2 );
		$day   = (int) substr( $mmdd, 3, 2 );
		if ( 2 === $month && 29 === $day && ! checkdate( 2, 29, $year ) ) {
			$day = 28;
		}

		return self::parse_local_day( sprintf( '%04d-%02d-%02d', $year, $month, $day ) );
	}

	/**
	 * Whole SITE-LOCAL calendar days from one `Y-m-d` day to another.
	 *
	 * A calendar difference, not an instant difference divided by a day length:
	 * a DST change inside the range makes one day 23 or 25 hours long, and the
	 * count must not move. Both days go through the strict
	 * {@see Clock::parse_local_day()} reader, so a day that does not exist is
	 * refused rather than rolled over.
	 *
	 * @param string $from_ymd Start day, `Y-m-d`.
	 * @param string $to_ymd   End day, `Y-m-d`.
	 * @return int|null Days from `$from_ymd` to `$to_ymd` (negative when the end is earlier), or null when either is not a real day.
	 */
	public static function local_days_between( string $from_ymd, string $to_ymd ): ?int {
		$from = self::parse_local_day( $from_ymd );
		$to   = self::parse_local_day( $to_ymd );
		if ( null === $from || null === $to ) {
			return null;
		}

		// Compare the calendar dates on a zone without transitions, so the
		// difference is pure day arithmetic whatever the site's DST rules.
		$utc  = new \DateTimeZone( 'UTC' );
		$from = new \DateTimeImmutable( $from->format( 'Y-m-d' ), $utc );
		$to   = new \DateTimeImmutable( $to->format( 'Y-m-d' ), $utc );
		$days = (int) $from->diff( $to )->days;

		return $to < $from ? -$days : $days;
	}

	/**
	 * Convert an inclusive range of SITE-LOCAL calendar days to UTC bounds.
	 *
	 * Admin date pickers mean the site's day ("up to 30 June" is the site's
	 * 30 June); a UTC column must be bound against that day's UTC start and
	 * end, or an export silently gains or drops a boundary day.
	 *
	 * A bound that is not a real calendar day ({@see Clock::parse_local_day()})
	 * is open ('') rather than rolled over to the next month or read as 1970.
	 *
	 * @param string $from_ymd First day, `Y-m-d`, or '' for open.
	 * @param string $to_ymd   Last day, `Y-m-d`, or '' for open.
	 * @return array{0:string,1:string} UTC `Y-m-d H:i:s` bounds; '' where open or not a real day.
	 */
	public static function local_day_bounds_utc( string $from_ymd, string $to_ymd ): array {
		$from_day = self::parse_local_day( $from_ymd );
		$to_day   = self::parse_local_day( $to_ymd );

		$from = null !== $from_day ? (string) get_gmt_from_date( $from_day->format( 'Y-m-d' ) . ' 00:00:00' ) : '';
		$to   = null !== $to_day ? (string) get_gmt_from_date( $to_day->format( 'Y-m-d' ) . ' 23:59:59' ) : '';

		return array( $from, $to );
	}

	/**
	 * Render a stored site-LOCAL calendar day (`Y-m-d`) without shifting it.
	 *
	 * A date-only value (an effective-from or next-review date typed into a date
	 * picker) names a day on the site's calendar. Read as UTC midnight it renders
	 * as the previous day on any site west of UTC; here it is anchored to
	 * midnight in the site zone and formatted in that same zone, so the day
	 * survives whatever the offset or DST rule. Strict on shape: only a real
	 * `Y-m-d` is accepted (`2026-02-30` is refused, not rolled over).
	 *
	 * @param string $ymd      Stored `Y-m-d` day.
	 * @param string $format   PHP date format; '' = the site's date_format.
	 * @param string $fallback Returned when the value is not a real `Y-m-d` day.
	 * @return string
	 */
	public static function format_local_date( string $ymd, string $format = '', string $fallback = '' ): string {
		$dt = self::parse_local_day( $ymd );
		if ( null === $dt ) {
			return $fallback;
		}

		if ( '' === $format ) {
			$format = (string) get_option( 'date_format' );
		}

		$out = wp_date( $format, $dt->getTimestamp(), $dt->getTimezone() );

		return false === $out ? $fallback : (string) $out;
	}

	/**
	 * Render a stored pending-queue date: a site-LOCAL `Y-m-d` day, or a legacy datetime.
	 *
	 * The ONE rule behind both pending-approval renderers (the admin table and the
	 * `[dpma_pending_approvals]` shortcode). A bare `Y-m-d` is written with
	 * `wp_date( 'Y-m-d' )`, so it names a day on the site's calendar and goes
	 * through {@see Clock::format_local_date()} (never shifted, no invented time of
	 * day). Anything else is read as a stored UTC `Y-m-d H:i:s` datetime and shown with
	 * its time of day unless the caller names a format; any other shape is not guessed
	 * at and gives the fallback.
	 *
	 * @param string $raw      Stored value.
	 * @param string $format   PHP date format; '' = the site's date_format for a day,
	 *                         date_format + time_format for a datetime.
	 * @param string $fallback Returned when the value is empty or unparseable.
	 * @return string
	 */
	public static function format_stored_day_or_datetime( string $raw, string $format = '', string $fallback = '' ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return $fallback;
		}

		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
			return self::format_local_date( $raw, $format, $fallback );
		}

		// The class's own strict UTC reader, as stored_instant() uses: strtotime()
		// would also accept relative phrases and zoned strings as plausible dates.
		$utc = self::parse_utc( $raw );
		if ( null === $utc ) {
			return $fallback;
		}

		if ( '' === $format ) {
			$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		}

		$out = wp_date( $format, $utc->getTimestamp() );

		return false === $out ? $fallback : (string) $out;
	}

	/**
	 * The instant a stored day-or-datetime names, for ordering and comparing.
	 *
	 * A stored date comes in one of two shapes that mean different clocks. A bare
	 * `Y-m-d` is written with wp_date() and names a day on the SITE's calendar, so
	 * it is read as the start of that day in the site zone. A `Y-m-d H:i:s` is a
	 * UTC instant and is read through {@see Clock::parse_utc()}. strtotime() reads
	 * both as UTC, which west of UTC puts a site-day entry hours too early.
	 *
	 * @param string $raw Stored value.
	 * @return int|null Unix timestamp, or null when the value is empty or unparseable.
	 */
	public static function stored_instant( string $raw ): ?int {
		$raw = trim( $raw );

		if ( 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m ) ) {
			if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
				return null;
			}
			$ts = self::local_wall_time_ts( $raw . ' 00:00:00' );
			return 0 === $ts ? null : $ts;
		}

		$utc = self::parse_utc( $raw );

		return null === $utc ? null : $utc->getTimestamp();
	}

	/**
	 * Today's date on the SITE's calendar (`Y-m-d`).
	 *
	 * `gmdate()` / `date( 'Y-m-d' )` name the UTC day, which is already
	 * tomorrow (or still yesterday) for the site for hours each day.
	 *
	 * @return string
	 */
	public static function today(): string {
		return current_datetime()->format( 'Y-m-d' );
	}

	/**
	 * Timestamp of a wall-clock string read in the SITE's timezone.
	 *
	 * `strtotime()` reads naive strings in PHP's default zone (UTC under
	 * WordPress), so "2026-10-06 00:00:00" or "+1 day" lands hours off the site's
	 * midnight. Relative formats resolve against the site zone's "now".
	 *
	 * @param string $rel Wall-clock or relative date/time string.
	 * @return int Unix timestamp, or 0 when the string cannot be parsed.
	 */
	public static function local_wall_time_ts( string $rel ): int {
		try {
			return ( new \DateTimeImmutable( $rel, wp_timezone() ) )->getTimestamp();
		} catch ( \Exception $e ) {
			return 0;
		}
	}
}
