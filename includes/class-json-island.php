<?php
/**
 * Shared printer for JSON data islands.
 *
 * A data island is a non-executing `<script type="application/json">` block a
 * script module reads with `getConfig()`. The body sits inside an HTML script
 * element, so `<`, `>` and `&` must never reach it raw: `</script>` would end the
 * block early, and `<!-- <script>` flips the HTML parser into the double-escaped
 * state. WordPress 6.7 prints the body verbatim and later cores refuse such a body
 * and print nothing. Hex-escaping the three characters keeps the block inert on
 * both, and `JSON.parse()` reads back the same values.
 *
 * Every island goes through here, so the flags and the tag are chosen once.
 *
 * @package Dpma
 */

declare( strict_types=1 );

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Encodes and prints JSON data islands.
 */
final class Json_Island {

	/**
	 * Encoder flags for a script-embedded JSON body.
	 *
	 * @var int
	 */
	public const FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES;

	/**
	 * Islands waiting for the footer, keyed by element id.
	 *
	 * @var array<string,mixed>
	 */
	private static array $deferred = array();

	/**
	 * Encode a value for an island body.
	 *
	 * @param mixed $data        Value to encode.
	 * @param int   $extra_flags Flags added to FLAGS.
	 * @return string JSON text safe inside a script element; empty when encoding fails.
	 */
	public static function encode( $data, int $extra_flags = 0 ): string {
		return (string) wp_json_encode( $data, self::FLAGS | $extra_flags );
	}

	/**
	 * Print an island now. For code already running on a footer hook.
	 *
	 * @param string $id   Element id the consuming module reads.
	 * @param mixed  $data Value to encode.
	 * @return void
	 */
	public static function print( string $id, $data ): void {
		$json = self::encode( $data );
		if ( '' === $json ) {
			return;
		}

		wp_print_inline_script_tag(
			$json,
			array(
				'type' => 'application/json',
				'id'   => $id,
			)
		);
	}

	/**
	 * Queue an island for the footer. For code running during a render, so the block
	 * stays out of the markup being built.
	 *
	 * Keyed by id, so a page never carries the same id twice: a later call wins.
	 *
	 * @param string $id   Element id the consuming module reads.
	 * @param mixed  $data Value to encode.
	 * @return void
	 */
	public static function defer( string $id, $data ): void {
		self::$deferred[ $id ] = $data;
	}

	/**
	 * Print the queued islands and empty the queue.
	 *
	 * Runs on `wp_print_footer_scripts` and `admin_print_footer_scripts`. Every reader
	 * is a script module, which runs after parsing, so a footer island is in the DOM first.
	 *
	 * @return void
	 */
	public static function print_deferred(): void {
		$deferred       = self::$deferred;
		self::$deferred = array();

		foreach ( $deferred as $id => $data ) {
			self::print( (string) $id, $data );
		}
	}

	/**
	 * Print a JSON-LD structured-data block.
	 *
	 * Readable output for anyone viewing the source: pretty-printed, Unicode unescaped.
	 *
	 * @param mixed $data Value to encode.
	 * @return void
	 */
	public static function print_ld_json( $data ): void {
		$json = self::encode( $data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT );
		if ( '' === $json ) {
			return;
		}

		wp_print_inline_script_tag( $json, array( 'type' => 'application/ld+json' ) );
	}
}
