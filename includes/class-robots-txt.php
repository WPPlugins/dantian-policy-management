<?php
/**
 * The robots.txt rule for document PDF downloads.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Robots_Txt
 *
 * F-6 (the 2026-11-16 PDF/feeds investigation). Every visit to a document's
 * "Download PDF" link renders a PDF (or reads it from the render cache), and
 * search crawlers were following those links on the live site. The PDF is a
 * copy of a page that is already indexed, so the robots.txt WordPress
 * generates asks crawlers to skip the download URLs. Signed-in members and
 * visitors are not affected: robots.txt only speaks to crawlers.
 *
 * WordPress builds robots.txt in do_robots() and passes it through the
 * `robots_txt` filter (since 3.0.0,
 * https://developer.wordpress.org/reference/hooks/robots_txt/). A physical
 * robots.txt in the site root is served by the web server instead, and no
 * filter sees it, so Site Health says when that file lacks the rule
 * ({@see Admin\Site_Health::test_robots_txt()}).
 *
 * Slim SEO filters robots.txt at 9999, and in its editable mode replaces the
 * whole text with the one saved in its settings; the rule is added after it
 * (priority 10000), so it survives that mode too. An SEO plugin that writes a
 * physical robots.txt is the physical-file case.
 */
final class Robots_Txt {

	/**
	 * The query variable every document PDF download URL carries.
	 */
	public const QUERY_VAR = 'dpma_download_pdf';

	/**
	 * Register the filter.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'robots_txt', array( __CLASS__, 'add_rules' ), 10000, 2 );
	}

	/**
	 * The Disallow lines, one for the variable first in the query string and one
	 * for it after another variable (plain permalinks put `?post_type=…&p=…` first).
	 *
	 * @return string[]
	 */
	public static function rules(): array {
		return array(
			'Disallow: /*?' . self::QUERY_VAR . '=',
			'Disallow: /*&' . self::QUERY_VAR . '=',
		);
	}

	/**
	 * Whether a robots.txt text already asks crawlers to skip the PDF downloads.
	 *
	 * @param string $text robots.txt text.
	 * @return bool
	 */
	public static function has_rules( string $text ): bool {
		foreach ( self::rules() as $rule ) {
			if ( 1 !== preg_match( '/^\s*' . preg_quote( $rule, '/' ) . '\s*$/mi', $text ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Add the rules to the `User-agent: *` group, or a group of their own when
	 * there is none, without repeating a rule already there.
	 *
	 * @param mixed $output    robots.txt text.
	 * @param mixed $is_public Whether the site is visible to search engines.
	 * @return mixed
	 */
	public static function add_rules( $output, $is_public = true ) {
		if ( ! is_string( $output ) || ! $is_public ) {
			// A site that asks search engines to stay away already disallows everything.
			return $output;
		}

		$missing = array_values(
			array_filter(
				self::rules(),
				static function ( string $rule ) use ( $output ): bool {
					return 1 !== preg_match( '/^\s*' . preg_quote( $rule, '/' ) . '\s*$/mi', $output );
				}
			)
		);
		if ( array() === $missing ) {
			return $output;
		}

		$lines = preg_split( '/\r\n|\n|\r/', $output );
		$lines = false === $lines ? array() : $lines;
		foreach ( $lines as $i => $line ) {
			if ( 1 === preg_match( '/^\s*User-agent:\s*\*\s*$/i', $line ) ) {
				array_splice( $lines, $i + 1, 0, $missing );
				return implode( "\n", $lines );
			}
		}

		$output = rtrim( $output );
		return ( '' === $output ? '' : $output . "\n\n" ) . "User-agent: *\n" . implode( "\n", $missing ) . "\n";
	}
}
