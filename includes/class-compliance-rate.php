<?php
/**
 * One compliance rate: the percentage every admin screen prints for "acknowledged
 * of required".
 *
 * Every screen that shows a compliance figure (the Compliance Overview, the
 * Acknowledgements reports, the CSV export) asks this class for it, so the
 * screens cannot disagree about the same counts.
 *
 * Zero required is NO DATA. A campaign with no documents, or a document whose
 * audience resolves to nobody, has measured nothing: percent() returns null and
 * the caller renders a neutral "—", never 100% (a false all-clear) and never 0%.
 *
 * The percentage floors to one decimal with integer arithmetic. Rounding turned
 * 1999 of 2000 into "100.0%" beside one outstanding acknowledgement; flooring can
 * only print 100.0 when every required person has acknowledged.
 *
 * @package Dpma
 * @since   1.0.0
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Compliance percentage over (acknowledged, required) counts.
 */
final class Compliance_Rate {

	/**
	 * The "on target" floor, in percent: at or above it is the good band.
	 */
	public const GOOD = 90;

	/**
	 * The "below target" floor, in percent: below it is well below target.
	 */
	public const WARN = 70;

	/**
	 * The markup badge_html() and chip_html() emit, for wp_kses() at the echo site.
	 */
	public const ALLOWED_HTML = array(
		'span' => array(
			'class'       => array(),
			'aria-hidden' => array(),
		),
	);

	/**
	 * The percentage of $required that $acked covers, floored to one decimal.
	 *
	 * @param int $acked    Acknowledged (user, document) pairs.
	 * @param int $required Required (user, document) pairs.
	 * @return float|null Null when nothing is required (no data).
	 */
	public static function percent( int $acked, int $required ): ?float {
		if ( $required <= 0 ) {
			return null;
		}

		$acked = max( 0, min( $acked, $required ) );

		// Tenths of a percent, floored in integer arithmetic: no float can round up.
		return intdiv( $acked * 1000, $required ) / 10.0;
	}

	/**
	 * The status band of (acknowledged, required), judged on the counts.
	 *
	 * Never on a displayed or rounded percentage: "complete" means every required
	 * pair is acknowledged, and the thresholds compare the exact ratio
	 * ($acked / $required >= GOOD / 100, cross-multiplied so no float is involved).
	 *
	 * @param int $acked    Acknowledged (user, document) pairs.
	 * @param int $required Required (user, document) pairs.
	 * @return string 'none' (nothing required) | 'complete' | 'good' | 'warn' | 'bad'.
	 */
	public static function band( int $acked, int $required ): string {
		if ( $required <= 0 ) {
			return 'none';
		}

		$acked = max( 0, min( $acked, $required ) );

		if ( $acked === $required ) {
			return 'complete';
		}
		if ( $acked * 100 >= self::GOOD * $required ) {
			return 'good';
		}
		if ( $acked * 100 >= self::WARN * $required ) {
			return 'warn';
		}
		return 'bad';
	}

	/**
	 * A band in words, so the status is never carried by colour and glyph alone.
	 *
	 * @param string $band A value from band().
	 * @return string Translated plain text; escape at output.
	 */
	public static function label( string $band ): string {
		switch ( $band ) {
			case 'complete':
				return __( 'Complete', 'dantian-policy-management' );
			case 'good':
				return __( 'On target', 'dantian-policy-management' );
			case 'warn':
				return __( 'Below target', 'dantian-policy-management' );
			case 'bad':
				return __( 'Well below target', 'dantian-policy-management' );
			default:
				return __( 'No data', 'dantian-policy-management' );
		}
	}

	/**
	 * The percentage of (acknowledged, required) in its band, for a table cell.
	 *
	 * One vocabulary on every screen (admin-core.css .dpma-rate-band--*): ✓ only when
	 * complete, no glyph when on target, ▲ below target, ! well below, and a neutral
	 * dash for no data. The band's words are carried for screen readers.
	 *
	 * @param int  $acked    Acknowledged (user, document) pairs.
	 * @param int  $required Required (user, document) pairs.
	 * @param bool $chip     True for the tinted pill (dpma-rate-chip) instead of tinted text.
	 * @return string Escaped markup; echo through wp_kses( …, self::ALLOWED_HTML ).
	 */
	public static function badge_html( int $acked, int $required, bool $chip = false ): string {
		$band  = self::band( $acked, $required );
		$class = 'dpma-rate-band dpma-rate-band--' . $band . ( $chip ? ' dpma-rate-chip' : '' );

		if ( 'none' === $band ) {
			return sprintf(
				'<span class="%1$s"><span aria-hidden="true">&mdash;</span><span class="screen-reader-text">%2$s</span></span>',
				esc_attr( $class ),
				esc_html( self::label( $band ) )
			);
		}

		return sprintf(
			'<span class="%1$s">%2$s<span class="screen-reader-text"> (%3$s)</span></span>',
			esc_attr( $class ),
			esc_html( self::format( self::percent( $acked, $required ) ) ),
			esc_html( self::label( $band ) )
		);
	}

	/**
	 * The band as a labelled status chip ("▲ Below target"), for beside a figure
	 * that is too large to carry a glyph of its own (the Overview headline).
	 *
	 * @param int $acked    Acknowledged (user, document) pairs.
	 * @param int $required Required (user, document) pairs.
	 * @return string Escaped markup, or '' when there is no data (the figure says so);
	 *                echo through wp_kses( …, self::ALLOWED_HTML ).
	 */
	public static function chip_html( int $acked, int $required ): string {
		$band = self::band( $acked, $required );
		if ( 'none' === $band ) {
			return '';
		}

		return sprintf(
			'<span class="%1$s">%2$s</span>',
			esc_attr( 'dpma-rate-band dpma-rate-band--' . $band . ' dpma-rate-chip' ),
			esc_html( self::label( $band ) )
		);
	}

	/**
	 * Order two percentages for a "worst first" sort: no data sorts before any
	 * figure, because a measure that resolves to nobody needs attention too.
	 *
	 * @param float|null $a First percentage.
	 * @param float|null $b Second percentage.
	 * @return int
	 */
	public static function compare( ?float $a, ?float $b ): int {
		if ( null === $a || null === $b ) {
			return ( null === $a ? 0 : 1 ) <=> ( null === $b ? 0 : 1 );
		}
		return $a <=> $b;
	}

	/**
	 * A percentage as the screens print it: "87.5%", or an em dash for no data.
	 *
	 * @param float|null $percent A value from percent().
	 * @return string Plain text; escape at output.
	 */
	public static function format( ?float $percent ): string {
		if ( null === $percent ) {
			return '—';
		}
		/* translators: %s: a percentage figure, e.g. 87.5. */
		return sprintf( __( '%s%%', 'dantian-policy-management' ), number_format_i18n( $percent, 1 ) );
	}
}
