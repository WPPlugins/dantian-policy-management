<?php
/**
 * Response body — the one place raw download bytes leave the plugin.
 *
 * @package DantianPolicyManagement
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Writes the raw bytes of a non-HTML download (CSV, PDF), or streams a file, to the response.
 *
 * The bytes go through PHP's output layer (`php://output`), so output
 * buffering and compression still apply exactly as they would for an `echo`;
 * a stream that must not be held calls {@see self::discard_output_buffers()} first.
 * Callers set the Content-Type / Content-Disposition headers themselves
 * (the latter built by {@see self::content_disposition()}); this class only
 * emits the body. HTML escaping does not apply: the content is a
 * file, not markup, and altering a byte would change a signed or binary body.
 */
final class Response_Body {

	/**
	 * Write raw bytes to the response body.
	 *
	 * @param string $bytes The bytes to send, unmodified.
	 * @return void
	 */
	public static function write( string $bytes ): void {
		file_put_contents( 'php://output', $bytes );
	}

	/**
	 * Stream a file to the response body without loading it into memory.
	 *
	 * The caller has already confined the path and sent the headers.
	 *
	 * @param string $path Absolute path of the file to send.
	 * @return void
	 */
	public static function stream_file( string $path ): void {
		( new \SplFileObject( $path, 'rb' ) )->fpassthru();
	}

	/**
	 * Discard every active output buffer so a streamed download is not held in
	 * memory or prefixed with stray bytes.
	 *
	 * A stream calls this before its first header, as flush() does not empty a
	 * user-level buffer. Stops at the first buffer that refuses to be removed
	 * rather than looping forever on a non-removable one.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function discard_output_buffers(): void {
		while ( ob_get_level() > 0 ) {
			if ( ! ob_end_clean() ) {
				break;
			}
		}
	}

	/**
	 * The value of a Content-Disposition header that names a file (RFC 6266).
	 *
	 * Sent as an ASCII `filename="…"` fallback (accents folded with
	 * remove_accents(), anything outside `A-Za-z0-9._-` dropped, spaces to hyphens)
	 * beside `filename*=UTF-8''…` (RFC 5987), which carries the real name
	 * percent-encoded, so a macron in a Te Reo Maori title downloads intact and no
	 * raw UTF-8 byte, quote or line break reaches the header. A name with nothing
	 * usable left becomes `document` (keeping its extension).
	 *
	 * @since 1.0.0
	 *
	 * @param string $type 'inline' or 'attachment' (anything else is an attachment).
	 * @param string $name Suggested file name (a name, never a path).
	 * @return string Header value, without the `Content-Disposition: ` prefix.
	 */
	public static function content_disposition( string $type, string $name ): string {
		$type = 'inline' === $type ? 'inline' : 'attachment';
		$name = (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $name );

		$ascii = static fn( string $part ): string => trim(
			(string) preg_replace( '/[^A-Za-z0-9._-]/', '', (string) preg_replace( '/\s+/', '-', remove_accents( $part ) ) ),
			'.'
		);

		$base = $ascii( pathinfo( $name, PATHINFO_FILENAME ) );
		$ext  = $ascii( pathinfo( $name, PATHINFO_EXTENSION ) );

		return $type
			. '; filename="' . ( '' !== $base ? $base : 'document' ) . ( '' !== $ext ? '.' . $ext : '' ) . '"'
			. "; filename*=UTF-8''" . rawurlencode( $name );
	}
}
