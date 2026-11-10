<?php
/**
 * Contrast arithmetic for the admin-chosen brand colour.
 *
 * The primary colour the admin picks is used two ways: as a FILL or border
 * (buttons, badges, focus rings) and as TEXT (links, tabs, the active portal
 * navigation entry) on the light page and its tints. A free-form picker value is
 * only guaranteed to work as the first. `#1f7a8c`, for example, is 4.33:1 on the
 * `#e8f0fc` tint the portal's active link sits on — below the 4.5:1 WCAG 2.2 AA
 * minimum (1.4.3) — and nothing told the admin (audit 2026-10-06, A11Y-10).
 *
 * This class measures the colour against the surfaces the plugin sets text on and,
 * when it falls short, derives a darker shade of the SAME hue for text. The
 * stylesheet reads that shade as `--dpma-color-primary-text`; fills keep the
 * colour the admin chose. A fill also has a duty of its own: the label set on it.
 * White is the default; when the fill is too light for a white label, label_on_fill()
 * names the dark label the stylesheet reads as `--dpma-color-text-on-primary`. The
 * hover/focus fill (the secondary colour, `--dpma-color-primary-dark`) is a second
 * fill with its own label, `--dpma-color-text-on-primary-dark`, measured the same
 * way. The Settings screen uses the same measurements to warn at save time: about a
 * colour too light to read as text, and about a fill that neither label reaches
 * 4.5:1 on (the mid-luminance band, where white and the dark label both fall
 * short; the colour is kept, because it is the brand and the admin's to change).
 *
 * @package Dpma
 * @since   1.0.0
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * WCAG contrast helpers for the brand colour.
 */
final class Brand_Contrast {

	/**
	 * Minimum contrast for normal-size text (WCAG 2.2 SC 1.4.3, AA).
	 */
	public const MIN_TEXT_RATIO = 4.5;

	/**
	 * Light surfaces brand-coloured text is set on in the frontend stylesheets:
	 * the page (`--dpma-color-bg`), the alternate and hover surfaces, the neutral
	 * tint #f0f0f1 (its token was retired with the portal feedback hand-copy, S8-08;
	 * kept here as a conservative bound) and the primary tint
	 * (`--dpma-color-primary-light`). Mirror assets/css/frontend.css.
	 */
	public const TEXT_SURFACES = array( '#ffffff', '#f8f9fa', '#f5f5f5', '#f0f0f1', '#e8f0fc' );

	/**
	 * Labels set on the brand fill (buttons, badges, the search button): white by
	 * default, near-black when the fill is too light for white.
	 */
	public const LABEL_LIGHT = '#ffffff';
	public const LABEL_DARK  = '#121212';

	/**
	 * The primary wash (`--dpma-color-primary-wash`) is 8% of WordPress blue over
	 * the page unless a theme remaps it; text on it is measured against that
	 * surface as well as against the same wash of the chosen colour.
	 */
	private const WASH_BASE_RGB = array( 0, 115, 170 ); // #0073aa.
	private const WASH_ALPHA    = 0.08;

	/**
	 * Parse a #rgb / #rrggbb colour.
	 *
	 * @param string $hex Colour.
	 * @return array{0:int,1:int,2:int}|null RGB 0-255, or null when it is not a hex colour.
	 */
	private static function rgb( string $hex ): ?array {
		$hex = trim( $hex );
		if ( '#' !== substr( $hex, 0, 1 ) ) {
			return null;
		}
		$hex = substr( $hex, 1 );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 1 !== preg_match( '/^[0-9a-fA-F]{6}$/', $hex ) ) {
			return null;
		}
		return array( (int) hexdec( substr( $hex, 0, 2 ) ), (int) hexdec( substr( $hex, 2, 2 ) ), (int) hexdec( substr( $hex, 4, 2 ) ) );
	}

	/**
	 * Format RGB as #rrggbb.
	 *
	 * @param array{0:int,1:int,2:int} $rgb RGB 0-255.
	 * @return string
	 */
	private static function hex( array $rgb ): string {
		return sprintf( '#%02x%02x%02x', $rgb[0], $rgb[1], $rgb[2] );
	}

	/**
	 * Relative luminance (WCAG 2.x definition).
	 *
	 * @param array{0:int,1:int,2:int} $rgb RGB 0-255.
	 * @return float 0 (black) to 1 (white).
	 */
	private static function luminance( array $rgb ): float {
		$linear = array_map(
			static function ( int $channel ): float {
				$c = $channel / 255;
				return $c <= 0.03928 ? $c / 12.92 : ( ( $c + 0.055 ) / 1.055 ) ** 2.4;
			},
			$rgb
		);
		return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
	}

	/**
	 * Blend one colour toward another.
	 *
	 * @param array{0:int,1:int,2:int} $from   Starting colour.
	 * @param array{0:int,1:int,2:int} $to     Colour blended in.
	 * @param float                    $amount 0 keeps $from; 1 gives $to.
	 * @return array{0:int,1:int,2:int}
	 */
	private static function mix( array $from, array $to, float $amount ): array {
		return array(
			(int) round( $from[0] + ( $to[0] - $from[0] ) * $amount ),
			(int) round( $from[1] + ( $to[1] - $from[1] ) * $amount ),
			(int) round( $from[2] + ( $to[2] - $from[2] ) * $amount ),
		);
	}

	/**
	 * Contrast ratio between two colours.
	 *
	 * @param string $foreground Colour (#rgb or #rrggbb).
	 * @param string $background Colour (#rgb or #rrggbb).
	 * @return float 1.0 (identical) to 21.0; 1.0 when either colour is unreadable.
	 */
	public static function ratio( string $foreground, string $background ): float {
		$fg = self::rgb( $foreground );
		$bg = self::rgb( $background );
		if ( null === $fg || null === $bg ) {
			return 1.0;
		}
		$l1 = self::luminance( $fg );
		$l2 = self::luminance( $bg );
		return ( max( $l1, $l2 ) + 0.05 ) / ( min( $l1, $l2 ) + 0.05 );
	}

	/**
	 * The surfaces text in $colour is set on.
	 *
	 * @param array{0:int,1:int,2:int} $colour Parsed brand colour.
	 * @return array<int,string>
	 */
	private static function surfaces( array $colour ): array {
		$white    = array( 255, 255, 255 );
		$surfaces = self::TEXT_SURFACES;

		$surfaces[] = self::hex( self::mix( $white, self::WASH_BASE_RGB, self::WASH_ALPHA ) );
		$surfaces[] = self::hex( self::mix( $white, $colour, self::WASH_ALPHA ) );

		return $surfaces;
	}

	/**
	 * Lowest contrast $colour reaches on any surface text is set on.
	 *
	 * @param string $colour Brand colour (#rgb or #rrggbb).
	 * @return float The worst-case ratio; 1.0 when the colour is unreadable.
	 */
	public static function lowest_text_ratio( string $colour ): float {
		$rgb = self::rgb( $colour );
		if ( null === $rgb ) {
			return 1.0;
		}

		$lowest = INF;
		foreach ( self::surfaces( $rgb ) as $surface ) {
			$lowest = min( $lowest, self::ratio( $colour, $surface ) );
		}
		return (float) $lowest;
	}

	/**
	 * Whether the colour can be used as text on every surface as it is.
	 *
	 * @param string $colour Brand colour.
	 * @return bool
	 */
	public static function is_readable_as_text( string $colour ): bool {
		return self::lowest_text_ratio( $colour ) >= self::MIN_TEXT_RATIO;
	}

	/**
	 * A text-safe shade of the colour: itself when it already reads, otherwise the
	 * same hue blended toward black in 2% steps until it reaches 4.5:1 on every
	 * surface (black always does).
	 *
	 * @param string $colour Brand colour (#rgb or #rrggbb).
	 * @return string A colour that already reads is returned exactly as given (so
	 *                `#rgb` stays `#rgb`); a darker shade is `#rrggbb`. The input
	 *                is also returned unchanged when it is not a hex colour.
	 */
	public static function text_shade( string $colour ): string {
		$rgb = self::rgb( $colour );
		if ( null === $rgb ) {
			return $colour;
		}
		if ( self::is_readable_as_text( $colour ) ) {
			return $colour;
		}

		$black = array( 0, 0, 0 );
		for ( $step = 1; $step <= 50; $step++ ) {
			$candidate = self::hex( self::mix( $rgb, $black, $step * 0.02 ) );
			if ( self::is_readable_as_text( $candidate ) ) {
				return $candidate;
			}
		}
		return '#000000';
	}

	/**
	 * The label colour for text set ON the brand colour as a fill: white unless
	 * the dark label reads better, so a light brand does not end up with a
	 * white-on-light button (WCAG 1.4.3).
	 *
	 * @param string $colour Brand colour (#rgb or #rrggbb).
	 * @return string #rrggbb; white when the colour is not a hex colour.
	 */
	public static function label_on_fill( string $colour ): string {
		if ( null === self::rgb( $colour ) ) {
			return self::LABEL_LIGHT;
		}
		return self::ratio( self::LABEL_DARK, $colour ) > self::ratio( self::LABEL_LIGHT, $colour )
			? self::LABEL_DARK
			: self::LABEL_LIGHT;
	}

	/**
	 * The contrast the better of the two labels reaches on a fill.
	 *
	 * The ratio of {@see label_on_fill()}'s choice. Below {@see MIN_TEXT_RATIO}
	 * neither label reads: the two cross at a relative luminance of about 0.19,
	 * where each is near 4.3:1.
	 *
	 * @param string $colour Fill colour (#rgb or #rrggbb).
	 * @return float The ratio of the winning label; 1.0 when the colour is not a hex colour.
	 */
	public static function best_label_ratio( string $colour ): float {
		if ( null === self::rgb( $colour ) ) {
			return 1.0;
		}

		return self::ratio( self::label_on_fill( $colour ), $colour );
	}

	/**
	 * The admin-facing warning for a primary colour that is too light to read as text.
	 *
	 * One sentence, shared by the Settings screen (a settings error at save time)
	 * and the setup wizard's branding step (the warning its save response carries),
	 * so the two surfaces say the same thing and translators see it once.
	 *
	 * @param string $colour Brand colour (#rgb or #rrggbb).
	 * @return string The warning, or '' when the colour reads as text as it is (or is not a hex colour).
	 */
	public static function warning_message( string $colour ): string {
		if ( null === self::rgb( $colour ) || self::is_readable_as_text( $colour ) ) {
			return '';
		}

		$message = sprintf(
			/* translators: 1: the chosen colour, e.g. #1f7a8c. 2: its contrast ratio as text on the plugin's light surfaces, e.g. 4.34. 3: the darker shade used for text, e.g. #1e7586. */
			__( 'The primary colour %1$s reads at %2$s:1 as text on the light page tints, below the 4.5:1 minimum for readable text (WCAG AA). Links, tabs and other text use a darker shade, %3$s, instead; buttons, badges and borders keep %1$s.', 'dantian-policy-management' ),
			$colour,
			number_format_i18n( self::lowest_text_ratio( $colour ), 2 ),
			self::text_shade( $colour )
		);

		$label_warning = self::label_warning_message( $colour );
		if ( '' !== $label_warning ) {
			$message .= ' ' . $label_warning;
		}

		return $message;
	}

	/**
	 * The admin-facing note for a fill colour no label reads well on.
	 *
	 * Part of warning_message() for the primary; on its own it covers a fill
	 * that is never used as text, such as the secondary colour the buttons
	 * switch to on hover and focus.
	 *
	 * Two cases: a fill so light that the dark label wins (the label switches, and
	 * the note says so), and one in the middle, where even the winning label is
	 * below 4.5:1 (the note says so; the fill is the admin's brand and is kept).
	 *
	 * @param string $colour Fill colour (#rgb or #rrggbb).
	 * @return string The note, or '' when the label chosen reads on it as white (or it is not a hex colour).
	 */
	public static function label_warning_message( string $colour ): string {
		if ( null === self::rgb( $colour ) ) {
			return '';
		}

		$best = self::best_label_ratio( $colour );
		if ( $best < self::MIN_TEXT_RATIO ) {
			return sprintf(
				/* translators: 1: the chosen colour, e.g. #7a7a7a. 2: the best contrast a white or dark label reaches on it, e.g. 4.36. */
				__( 'Neither a white nor a dark label reaches 4.5:1 on %1$s (best %2$s:1); buttons and badges in this colour will be hard to read.', 'dantian-policy-management' ),
				$colour,
				number_format_i18n( $best, 2 )
			);
		}

		$label = self::label_on_fill( $colour );
		if ( self::LABEL_LIGHT === $label ) {
			return '';
		}

		return sprintf(
			/* translators: 1: the chosen colour, e.g. #4ab0d9. 2: the dark label colour, e.g. #121212. */
			__( 'White labels would be hard to read on %1$s, so text on buttons and badges in that colour uses %2$s.', 'dantian-policy-management' ),
			$colour,
			$label
		);
	}
}
