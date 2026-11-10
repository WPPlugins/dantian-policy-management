<?php
/**
 * CSV formula-injection defence.
 *
 * Cells beginning with =, +, -, @, tab, or carriage return are treated as
 * formulas (or used to smuggle them) by Excel, Google Sheets, and LibreOffice.
 * Prefixing such a cell with a single quote (') forces spreadsheet apps to
 * treat the value as plain text and prevents formula execution on open.
 *
 * Usage: write every row that carries a user/author-controlled value through
 * the escaping writer:
 *   CSV_Safe::write_row( $fh, $row );
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Neutralises spreadsheet formula-injection in exported CSV cells.
 */
class CSV_Safe {

	/**
	 * Characters that trigger (or smuggle) formula evaluation in spreadsheet
	 * apps when they appear as the first character of a cell value.
	 */
	private const FORMULA_TRIGGERS = array( '=', '+', '-', '@', "\t", "\r" );

	/**
	 * Escape a single cell value against formula injection.
	 *
	 * @param mixed $value Cell value (already sanitised). Non-strings are cast.
	 * @return string Safe value.
	 */
	public static function escape_cell( $value ): string {
		if ( ! is_string( $value ) ) {
			return (string) $value;
		}

		if ( '' === $value ) {
			return $value;
		}

		if ( in_array( $value[0], self::FORMULA_TRIGGERS, true ) ) {
			return "'" . $value;
		}

		return $value;
	}

	/**
	 * Undo escape_cell() on a value read back from a CSV this plugin exported.
	 *
	 * The export prefixes a leading `=`, `+`, `-`, `@`, tab or carriage return
	 * with a single quote (escape_cell()). The prefix is removed only where the
	 * escape would have added it, so an export-then-import round trip returns the original
	 * value and a value that starts with a quote for any other reason (`'twas`)
	 * is left exactly as it was. The one input that cannot be told apart is a
	 * quote an author typed in front of a formula character (`'=1`): it reads as
	 * an escaped `=1`, as it would in any spreadsheet.
	 *
	 * @param mixed $value Cell value as read from the CSV. Non-strings are cast.
	 * @return string The original value.
	 */
	public static function unescape_cell( $value ): string {
		$value = (string) $value;
		if ( '' === $value || "'" !== $value[0] ) {
			return $value;
		}

		$unescaped = substr( $value, 1 );

		return self::escape_cell( $unescaped ) === $value ? $unescaped : $value;
	}

	/**
	 * PHP's CSV separator, enclosure and escape, declared in ONE place.
	 *
	 * PHP 8.4 deprecates relying on the default `$escape`, so every call site
	 * has to pass it. Passing it at ~40 call sites is a patch that has to be
	 * repeated the next time PHP moves; declaring it here is the fix.
	 *
	 * The value is the RFC-4180 empty string, NOT PHP's legacy backslash default.
	 * With a backslash escape, `fputcsv()` does not double a `"` that follows a
	 * backslash, so a cell such as `abc\",=1+1` is written as `"abc\",=1+1"` and an
	 * RFC-4180 reader (Excel, Sheets, LibreOffice) closes the field at `\"`, leaving
	 * `=1+1"` as a new cell that starts with `=` and never went through
	 * escape_cell(). With no escape character every `"` is doubled and nothing can
	 * break out of its field.
	 */
	private const SEPARATOR = ',';
	private const ENCLOSURE = '"';
	private const ESCAPE    = '';

	/**
	 * Write one CSV row, formula-escaped and with an explicit `$escape`.
	 *
	 * Replaces `fputcsv( $fh, array_map( [ CSV_Safe::class, 'escape_cell' ], $row ) )`
	 * — the pattern this class's own docblock used to prescribe — so the
	 * escaping cannot be forgotten at one call site and the deprecation is
	 * handled for every writer at once.
	 *
	 * @param \SplFileObject          $handle The file to write to.
	 * @param array<int|string,mixed> $row    Row values (escaped here).
	 * @return int|false Bytes written, or false (passes through SplFileObject::fputcsv()).
	 */
	public static function write_row( \SplFileObject $handle, array $row ) {
		return self::put( $handle, array_map( array( self::class, 'escape_cell' ), $row ) );
	}

	/**
	 * Write a row of values that are already escaped or literal (column headers,
	 * cells passed through escape_cell() by the caller).
	 *
	 * Separate from write_row() so the distinction is explicit at the call
	 * site: this one adds no escaping of its own. Both pass `$escape`.
	 *
	 * @param \SplFileObject    $handle The file to write to.
	 * @param array<int,string> $row    Values already escaped or literal.
	 * @return int|false
	 */
	public static function write_literal_row( \SplFileObject $handle, array $row ) {
		return self::put( $handle, $row );
	}

	/**
	 * Write one row with the declared dialect to an SplFileObject.
	 *
	 * @param \SplFileObject          $handle The file to write to.
	 * @param array<int|string,mixed> $row    Row values, written as given.
	 * @return int|false Bytes written, or false.
	 */
	private static function put( \SplFileObject $handle, array $row ) {
		return $handle->fputcsv( $row, self::SEPARATOR, self::ENCLOSURE, self::ESCAPE );
	}

	/**
	 * Read one CSV row with an explicit `$escape`.
	 *
	 * An SplFileObject yields one extra `array( null )` pseudo-row after the final
	 * newline; that row consumed nothing, so it is reported as false here and the
	 * caller's loop ends at end of file. A genuine blank line still comes back as
	 * `array( null )`.
	 *
	 * @param \SplFileObject $handle The file to read from.
	 * @return array<int,string|null>|false
	 */
	public static function read_row( \SplFileObject $handle ) {
		$at  = $handle->ftell();
		$row = $handle->fgetcsv( self::SEPARATOR, self::ENCLOSURE, self::ESCAPE );

		if ( ! is_array( $row ) || ( array( null ) === $row && $handle->ftell() === $at ) ) {
			return false;
		}

		return $row;
	}

	/**
	 * Parse CSV text into rows, tracking quote state across lines (RFC 4180).
	 *
	 * Reads through an in-memory SplTempFileObject so no stream resource is
	 * opened by this plugin, one {@see read_row()} at a time. The READ_CSV/SKIP_EMPTY
	 * flags are deliberately not set: a blank line comes back as `array( null )` and
	 * the caller skips it. This is the one reader for CSV text, including a single
	 * line: str_getcsv() cannot see a quoted field that spans lines (F4-08).
	 *
	 * @param string $contents CSV text.
	 * @return array<int,array<int,string|null>>
	 */
	public static function read_rows( string $contents ): array {
		$file = new \SplTempFileObject();
		$file->fwrite( $contents );
		$file->rewind();

		$rows = array();

		while ( ! $file->eof() ) {
			// One reader for the dialect: read_row() answers false at the end of the text
			// (and for the documented false-on-error), which ends the loop.
			$row = self::read_row( $file );
			if ( false === $row ) {
				break;
			}

			$rows[] = $row;
		}

		return $rows;
	}
}
