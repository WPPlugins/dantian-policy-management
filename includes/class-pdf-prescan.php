<?php
/**
 * PDF pre-scan — estimates the memory the bundled PDF parser needs for a file.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Streaming estimate of smalot/pdfparser's peak memory for one PDF, without parsing it.
 *
 * The parser has no lazy or per-page mode. parseFile() reads the whole file,
 * builds every object and decodes every stream before the first page is read, and
 * PHP cannot catch the out-of-memory error when that does not fit. Measured on
 * smalot/pdfparser 2.13.1, PHP 8.5 (peak of parseFile() + getPages() + getText()
 * on up to 150 pages; F-S38-01):
 *
 *     PDF                                          file       peak
 *     Flate-compressed text, 7458 pages            10.2 MB    100.9 MB
 *     Uncompressed text                            10.0 MB     30.0 MB
 *     200 link annotations per page                10.7 MB    246   MB
 *     200 highly compressible streams of 1.2 MB     0.73 MB   232   MB
 *
 *     Flate text, 1 page of 23.7 MB decoded content   0.07 MB   245   MB
 *     Flate text, 5 pages of 11.4 MB each              0.17 MB   170   MB
 *     Flate text, 20 pages of 2.85 MB each             0.18 MB    88.4 MB
 *
 * File size predicts none of these. The peak fits
 *
 *     OBJECT_BYTES × objects + decoded stream bytes + file bytes
 *       + CONTENT_STREAM_FACTOR × the largest decoded content stream
 *
 * (107, 31, 250, 253, 261, 173 and 88.4 MB against the measured 101, 30, 246, 232,
 * 245, 170 and 88.4 MB): the parsed document holds every decoded stream, and
 * reading the text of one page tokenises its content stream into about ten times
 * its size. So the scan counts objects and decoded stream bytes, and remembers the
 * largest stream that may be page content. It reads the file in chunks, and
 * inflates each Flate stream in small slices, keeping only the running count, so
 * it holds neither the file nor a decoded stream. It stops as soon as the estimate
 * passes the caller's limit.
 *
 * What it counts:
 *  - one object per `N G obj` header, plus the /N objects an object stream holds;
 *  - a stream at the most its whole /Filter chain can decode to, filter by
 *    filter, as the parser decodes every filter in the chain (see stream_cost()):
 *     - a first FlateDecode at its decoded size, capped at the parser's
 *       per-stream decode limit (the parser cuts a stream off there). A stream
 *       that stops inflating part-way counts what it decoded plus the most the
 *       failed slice could have decoded (see feed());
 *     - FlateDecode anywhere else, and LZWDecode, at the decode limit (the scan
 *       does not decode them; the parser cuts each off there), LZWDecode plus the
 *       working memory the parser's decoder takes per input byte. An LZWDecode
 *       whose input is over LZW_MAX_INPUT_BYTES counts as unbounded: the
 *       parser's decoder is quadratic in time, not only costly in memory;
 *     - RunLengthDecode at 64 times its input, up to the decode limit;
 *     - ASCII85Decode at four times its input (a first one: its stored size plus
 *       three bytes per `z`), ASCIIHexDecode and filters the parser does not
 *       decode at their input;
 *     - a /Filter it cannot read, such as one given by reference or one in a
 *       dictionary longer than the text it keeps, as unbounded;
 *    the abbreviated names counting as the filters they abbreviate;
 *  - a stream without a filter at its stored size;
 *  - a stream as possible page content unless its dictionary names it something
 *    else: an image, an object or cross-reference stream, metadata, an embedded
 *    file or a font program (content streams carry no /Type or /Subtype; a form
 *    XObject, which may hold text, still counts).
 */
final class PDF_Prescan {

	/**
	 * Peak parser memory per PDF object (bytes), from the measurements above.
	 *
	 * @var int
	 */
	public const OBJECT_BYTES = 3584;

	/**
	 * Peak memory of reading one page's text, per byte of its decoded content
	 * stream, from the measurements above.
	 *
	 * @var int
	 */
	public const CONTENT_STREAM_FACTOR = 10;

	/**
	 * Working memory of the parser's LZWDecode per byte of its input (bytes): it
	 * spells the input out as a string of eight characters per byte, copies that
	 * string as it reads each code, and keeps a dictionary entry per code. Measured
	 * 38 to 48 on smalot/pdfparser 2.13.1, PHP 8.5 (F-S33-01).
	 *
	 * @var int
	 */
	public const LZW_BYTES_PER_INPUT_BYTE = 64;

	/**
	 * Most bytes of input the scan lets an LZWDecode filter take (bytes).
	 *
	 * The parser's LZWDecode is quadratic in its input: it copies its growing
	 * output string as it reads each code. Measured on smalot/pdfparser 2.13.1,
	 * PHP 8.5, a 256 KB stream took 2.9 s. Time grows with the square of the
	 * input, so 100 KB (102400 bytes) costs about 2.9 s x (100 / 256)^2, which
	 * is 0.44 s: under the half second one stream may take. Real LZW streams
	 * in PDFs are small (the filter is long obsolete); a stream above the bound
	 * is refused as one the scan cannot bound, before the parser runs.
	 *
	 * @var int
	 */
	public const LZW_MAX_INPUT_BYTES = 102400;

	/**
	 * Most bytes RunLengthDecode yields per byte of its input: a two-byte run
	 * decodes to at most 128.
	 *
	 * @var int
	 */
	private const MAX_RUN_LENGTH_RATIO = 64;

	/**
	 * Most bytes ASCII85Decode yields per byte of its input: `z` decodes to four.
	 *
	 * @var int
	 */
	private const MAX_ASCII85_RATIO = 4;

	/**
	 * The full name of each filter abbreviation.
	 *
	 * @var array<string, string>
	 */
	private const FILTER_ABBREVIATIONS = array(
		'AHx' => 'ASCIIHexDecode',
		'A85' => 'ASCII85Decode',
		'LZW' => 'LZWDecode',
		'Fl'  => 'FlateDecode',
		'RL'  => 'RunLengthDecode',
	);

	/**
	 * A /Filter entry and its value: a name, an array, or (unmatched) anything else.
	 *
	 * @var string
	 */
	private const FILTER_ENTRY = '/\/Filter(?![^\x00\x09\x0a\x0b\x0c\x0d\x20()<>\[\]{}\/%])[\x00\x09\x0a\x0c\x0d\x20]*(?:\/([^\x00\x09\x0a\x0b\x0c\x0d\x20()<>\[\]{}\/%]*)|\[([^\]]*)\])?/';

	/**
	 * A name in a /Filter array.
	 *
	 * @var string
	 */
	private const FILTER_NAME = '/\/([^\x00\x09\x0a\x0b\x0c\x0d\x20()<>\[\]{}\/%]*)/';

	/**
	 * A stream dictionary entry that marks a stream as not page content.
	 *
	 * @var string
	 */
	private const NOT_CONTENT = '/\/(?:Type[\x00\x09\x0a\x0c\x0d\x20]*\/(?:ObjStm|XRef|Metadata|EmbeddedFile)|Subtype[\x00\x09\x0a\x0c\x0d\x20]*\/(?:Image|Type1C|CIDFontType0C|OpenType|XML)|Length[123])(?![A-Za-z])/';

	/**
	 * Bytes read from the file at a time.
	 *
	 * @var int
	 */
	private const CHUNK_BYTES = 65536;

	/**
	 * Stored bytes inflated at a time. One slice decodes to at most
	 * MAX_DEFLATE_RATIO times its size (about 66 KB), which is also the most a
	 * slice that fails to inflate can add to the estimate.
	 *
	 * @var int
	 */
	private const INFLATE_SLICE_BYTES = 64;

	/**
	 * Largest expansion of deflate data (decoded bytes per stored byte): a
	 * 258-byte match costs at least two bits.
	 *
	 * @var int
	 */
	private const MAX_DEFLATE_RATIO = 1032;

	/**
	 * Bytes of zlib header before the deflate data.
	 *
	 * @var int
	 */
	private const ZLIB_HEADER_BYTES = 2;

	/**
	 * Text kept before a `stream` keyword to read the stream's dictionary from.
	 *
	 * @var int
	 */
	private const DICT_WINDOW_BYTES = 8192;

	/**
	 * Bytes at the end of a chunk left for the next read, so a header or keyword
	 * split across two reads is still matched once.
	 *
	 * @var int
	 */
	private const TAIL_BYTES = 64;

	/**
	 * An indirect-object header: `12 0 obj`.
	 *
	 * @var string
	 */
	private const OBJECT_HEADER = '/(?<![0-9])[0-9]+[\x00\x09\x0a\x0c\x0d\x20]+[0-9]+[\x00\x09\x0a\x0c\x0d\x20]+obj(?![A-Za-z])/';

	/**
	 * The end of a stream dictionary and the `stream` keyword with its line end.
	 *
	 * @var string
	 */
	private const STREAM_START = '/>>[\x00\x09\x0a\x0c\x0d\x20]*stream(?:\r\n|\n|\r)/';

	/**
	 * Most objects counted for one object stream's /N (a larger claim is already
	 * over any memory limit).
	 *
	 * @var int
	 */
	private const MAX_OBJSTM_OBJECTS = 16777216;

	/**
	 * Largest decoded size the parser keeps of one stream (bytes).
	 *
	 * @var int
	 */
	private int $stream_cap;

	/**
	 * Estimate at which the scan stops.
	 *
	 * @var int
	 */
	private int $stop_above = PHP_INT_MAX;

	/**
	 * Bytes counted so far: file size, objects and finished streams.
	 *
	 * @var int
	 */
	private int $counted = 0;

	/**
	 * Inflate context of the open stream, or null when it is not inflated.
	 *
	 * @var \InflateContext|null
	 */
	private ?\InflateContext $inflate = null;

	/**
	 * Stored bytes of the open stream.
	 *
	 * @var int
	 */
	private int $stream_stored = 0;

	/**
	 * Decoded bytes of the open stream.
	 *
	 * @var int
	 */
	private int $stream_decoded = 0;

	/**
	 * Filters of the open stream in the order the parser decodes them (full
	 * names), or null when its /Filter cannot be read.
	 *
	 * @var string[]|null
	 */
	private ?array $stream_filters = array();

	/**
	 * `z` bytes in the open stream's stored data, counted when its first filter is
	 * ASCII85Decode.
	 *
	 * @var int
	 */
	private int $stream_zeros = 0;

	/**
	 * Whether the open stream is inflated (its first filter is FlateDecode and it inflates).
	 *
	 * @var bool
	 */
	private bool $stream_inflated = false;

	/**
	 * Whether the open stream may be page content.
	 *
	 * @var bool
	 */
	private bool $stream_is_content = false;

	/**
	 * Header bytes of the open stream still to skip before its deflate data.
	 *
	 * @var int
	 */
	private int $stream_skip = 0;

	/**
	 * Whether inflate_add() is running for inflate_slice().
	 *
	 * @var bool
	 */
	private bool $inflating = false;

	/**
	 * Whether the running inflate_add() raised a warning.
	 *
	 * @var bool
	 */
	private bool $inflate_failed = false;

	/**
	 * Bytes of the largest finished stream that may be page content.
	 *
	 * @var int
	 */
	private int $largest_content = 0;

	/**
	 * Constructor.
	 *
	 * @param int $stream_cap Largest decoded size the parser keeps of one stream (bytes).
	 */
	public function __construct( int $stream_cap ) {
		$this->stream_cap = max( 0, $stream_cap );
	}

	/**
	 * Memory this request can still allocate (bytes), or -1 when PHP has no limit.
	 *
	 * @return int
	 */
	public static function headroom(): int {
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit <= 0 ) {
			return -1;
		}
		return max( 0, $limit - memory_get_usage( true ) );
	}

	/**
	 * Estimate the parser's peak memory for a PDF (bytes).
	 *
	 * @param string $path       PDF path.
	 * @param int    $stop_above Stop once the estimate is above this; the value
	 *                           returned is then above it too, but not the full estimate.
	 * @return int Estimate; 0 when the file cannot be read (the parser cannot read it either).
	 */
	public function estimate( string $path, int $stop_above ): int {
		$this->stop_above      = $stop_above;
		$this->counted         = 0;
		$this->largest_content = 0;
		$this->close_stream();

		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return 0;
		}

		try {
			$file = new \SplFileObject( $path, 'rb' );
		} catch ( \RuntimeException $e ) {
			return 0;
		}

		$this->add( (int) $file->getSize() );

		$buffer    = '';
		$in_stream = false;
		$from      = 0;

		// A stream that does not inflate is an expected answer for an uploaded file:
		// inflate_slice() reads the flag instead of letting its warning surface.
		// Any other warning goes to PHP's own handling.
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- An E_WARNING handler around the stream read loop, restored after it; it swallows a warning only while $this->inflating is set (inflate_add() on untrusted upload bytes) and returns false otherwise, so PHP handles every other warning. `@` is banned and a corrupt stream is an expected answer, not a fault.
		set_error_handler(
			function (): bool {
				if ( ! $this->inflating ) {
					return false;
				}
				$this->inflate_failed = true;
				return true;
			},
			E_WARNING
		);
		try {
			while ( ! $this->over() ) {
				$chunk = $file->eof() ? '' : $file->fread( self::CHUNK_BYTES );
				$eof   = ! is_string( $chunk ) || '' === $chunk;
				if ( ! $eof ) {
					$buffer .= $chunk;
				}
				$this->scan( $buffer, $in_stream, $from, $eof );
				if ( $eof ) {
					break;
				}
			}
		} finally {
			restore_error_handler();
		}

		$total = $this->total();
		$this->close_stream();
		return $total;
	}

	/**
	 * Count what the buffer holds, leaving only the bytes the next read still needs.
	 *
	 * @param string $buffer    Unscanned bytes (by reference).
	 * @param bool   $in_stream Whether the buffer starts inside stream data (by reference).
	 * @param int    $from      Offset below which object headers are already counted (by reference).
	 * @param bool   $eof       Whether the file is fully read.
	 * @return void
	 */
	private function scan( string &$buffer, bool &$in_stream, int &$from, bool $eof ): void {
		while ( ! $this->over() ) {
			if ( $in_stream ) {
				$end = strpos( $buffer, 'endstream' );
				if ( false === $end ) {
					// Keep a split `endstream` and the line end before it for the next read.
					$keep = $eof ? 0 : min( strlen( $buffer ), strlen( 'endstream' ) + 1 );
					$this->feed( substr( $buffer, 0, strlen( $buffer ) - $keep ) );
					$buffer = substr( $buffer, strlen( $buffer ) - $keep );
					if ( $eof ) {
						$this->finish_stream();
					}
					return;
				}
				// The line end before `endstream` is not stream data. It is still fed:
				// inflating ends at the deflate data's own end, and a data byte that
				// looks like a line end must reach it.
				$this->feed( substr( $buffer, 0, $end ) );
				$tail                 = substr( $buffer, max( 0, $end - 2 ), min( 2, $end ) );
				$this->stream_stored -= str_ends_with( $tail, "\r\n" ) ? 2 : (int) ( str_ends_with( $tail, "\n" ) || str_ends_with( $tail, "\r" ) );
				$this->finish_stream();
				$buffer    = substr( $buffer, $end + strlen( 'endstream' ) );
				$in_stream = false;
				$from      = 0;
				continue;
			}

			$length = strlen( $buffer );
			$start  = preg_match( self::STREAM_START, $buffer, $match, PREG_OFFSET_CAPTURE ) ? $match[0] : null;
			$limit  = null !== $start ? (int) $start[1] : ( $eof ? $length : max( $from, $length - self::TAIL_BYTES ) );

			$this->count_objects( $buffer, $from, $limit );

			if ( null !== $start ) {
				$window = max( 0, $limit - self::DICT_WINDOW_BYTES );
				$this->open_stream( substr( $buffer, $window, $limit - $window ) );
				$buffer    = substr( $buffer, $limit + strlen( (string) $start[0] ) );
				$in_stream = true;
				continue;
			}

			// Keep the dictionary window (and the unscanned tail) for the next read.
			$keep_from = max( 0, $length - self::DICT_WINDOW_BYTES );
			$buffer    = substr( $buffer, $keep_from );
			$from      = $limit - $keep_from;
			return;
		}
	}

	/**
	 * Count the object headers that start in [$from, $limit) of the buffer.
	 *
	 * @param string $buffer Bytes outside stream data.
	 * @param int    $from   First offset not yet counted.
	 * @param int    $limit  Offset to count up to.
	 * @return void
	 */
	private function count_objects( string $buffer, int $from, int $limit ): void {
		// Match only the range, once per call: the subject stops TAIL_BYTES past
		// the limit (room for the whitespace inside a header that starts before it)
		// and matching starts at $from, not at a sliced front, so the lookbehind
		// still sees the byte before $from and a header cannot match mid-number.
		// Scanning the whole buffer here cost a pass over it for every stream.
		if ( $limit <= $from || ! preg_match_all( self::OBJECT_HEADER, substr( $buffer, 0, $limit + self::TAIL_BYTES ), $matches, PREG_OFFSET_CAPTURE, $from ) ) {
			return;
		}
		$objects = 0;
		foreach ( $matches[0] as $header ) {
			if ( $header[1] >= $from && $header[1] < $limit ) {
				++$objects;
			}
		}
		$this->add_objects( $objects );
	}

	/**
	 * Start counting a stream from the text before its `stream` keyword.
	 *
	 * @param string $before Up to DICT_WINDOW_BYTES of text before the keyword.
	 * @return void
	 */
	private function open_stream( string $before ): void {
		// The dictionary is what follows the last object header in the window. With
		// no header there, the window may have cut off the start of the dictionary,
		// and with it a /Filter entry.
		$dict     = $before;
		$complete = false;
		if ( preg_match_all( self::OBJECT_HEADER, $before, $headers, PREG_OFFSET_CAPTURE ) ) {
			$last     = end( $headers[0] );
			$dict     = substr( $before, (int) $last[1] );
			$complete = true;
		}

		if ( preg_match( '/\/Type[\x00\x09\x0a\x0c\x0d\x20]*\/ObjStm(?![A-Za-z])/', $dict ) && preg_match( '/\/N[\x00\x09\x0a\x0c\x0d\x20]+([0-9]+)/', $dict, $n ) ) {
			$this->add_objects( (int) min( self::MAX_OBJSTM_OBJECTS, (float) $n[1] ) );
		}

		$this->stream_stored     = 0;
		$this->stream_decoded    = 0;
		$this->stream_zeros      = 0;
		$this->stream_inflated   = false;
		$this->stream_skip       = 0;
		$this->stream_is_content = ! preg_match( self::NOT_CONTENT, $dict );
		$this->stream_filters    = $complete || strlen( $before ) < self::DICT_WINDOW_BYTES ? self::filters( $dict ) : null;
		$this->inflate           = null;
		if ( function_exists( 'inflate_init' ) && 'FlateDecode' === ( $this->stream_filters[0] ?? '' ) ) {
			$context = inflate_init( ZLIB_ENCODING_RAW );
			if ( false !== $context ) {
				$this->inflate         = $context;
				$this->stream_inflated = true;
				$this->stream_skip     = self::ZLIB_HEADER_BYTES;
			}
		}
	}

	/**
	 * The filters a stream dictionary names, in the order the parser decodes them.
	 *
	 * Like the parser, reads every /Filter entry, takes a single name or the names
	 * in an array, and keeps the parser's order. A value that is neither (a
	 * reference to another object, or a dictionary cut off by the window) cannot
	 * be read without parsing, so it returns null.
	 *
	 * @param string $dict Stream dictionary text.
	 * @return string[]|null Full filter names, or null when a /Filter cannot be read.
	 */
	private static function filters( string $dict ): ?array {
		if ( ! preg_match_all( self::FILTER_ENTRY, $dict, $entries, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL ) ) {
			return array();
		}
		$names = array();
		foreach ( $entries as $entry ) {
			if ( isset( $entry[1] ) ) {
				$names[] = $entry[1];
			} elseif ( isset( $entry[2] ) ) {
				preg_match_all( self::FILTER_NAME, $entry[2], $in_array );
				array_push( $names, ...$in_array[1] );
			} else {
				return null;
			}
		}
		return array_map( static fn( string $name ): string => self::FILTER_ABBREVIATIONS[ $name ] ?? $name, $names );
	}

	/**
	 * Count a run of the open stream's stored bytes, inflating them in slices.
	 *
	 * Mirrors the parser's FlateDecode, which tries gzuncompress() and, when that
	 * fails, reads the data after its two-byte zlib header as raw deflate (it
	 * prepends a gzip header two bytes short). Raw deflate after those two bytes
	 * decodes what either path yields: a valid stream in full, a stream with a
	 * broken checksum or a bogus header as far as the fallback reads it. A slice
	 * that fails to inflate loses its output, so it counts at the most it could
	 * have decoded.
	 *
	 * @param string $data Stored bytes.
	 * @return void
	 */
	private function feed( string $data ): void {
		$length               = strlen( $data );
		$this->stream_stored += $length;
		if ( 'ASCII85Decode' === ( $this->stream_filters[0] ?? '' ) ) {
			$this->stream_zeros += substr_count( $data, 'z' );
		}

		$offset             = min( $length, $this->stream_skip );
		$this->stream_skip -= $offset;

		while ( null !== $this->inflate && $offset < $length && ! $this->over() ) {
			$slice   = substr( $data, $offset, self::INFLATE_SLICE_BYTES );
			$offset += self::INFLATE_SLICE_BYTES;
			$out     = $this->inflate_slice( $slice );

			if ( false === $out ) {
				$this->stream_decoded += self::MAX_DEFLATE_RATIO * strlen( $slice );
				$this->inflate         = null;
				break;
			}
			$this->stream_decoded += strlen( $out );
			if ( ZLIB_STREAM_END === inflate_get_status( $this->inflate ) || $this->stream_decoded >= $this->stream_cap ) {
				$this->inflate = null;
			}
		}
	}

	/**
	 * Inflate one slice of untrusted data.
	 *
	 * Corrupt or encrypted data makes inflate_add() raise a warning and return
	 * false. For an uploaded file that is an expected answer, not a fault:
	 * estimate() handles the warning (the project forbids `@` silencing, and every
	 * zlib API reports bad data this way) and this returns false.
	 *
	 * @param string $slice Stored bytes.
	 * @return string|false Decoded bytes, or false when the data does not inflate.
	 */
	private function inflate_slice( string $slice ) {
		if ( null === $this->inflate ) {
			return false;
		}
		$this->inflating = true;
		try {
			$out = inflate_add( $this->inflate, $slice, ZLIB_SYNC_FLUSH );
		} finally {
			$this->inflating = false;
		}
		return $this->take_inflate_failure() || ! is_string( $out ) ? false : $out;
	}

	/**
	 * Whether the last inflate_add() raised a warning; clears the flag.
	 *
	 * @return bool
	 */
	private function take_inflate_failure(): bool {
		$failed               = $this->inflate_failed;
		$this->inflate_failed = false;
		return $failed;
	}

	/**
	 * Add the finished stream to the count.
	 *
	 * @return void
	 */
	private function finish_stream(): void {
		list( $bytes, $work ) = $this->stream_cost();
		$this->add( $bytes );
		$this->add( $work );
		if ( $this->stream_is_content ) {
			$this->largest_content = max( $this->largest_content, $bytes );
		}
		$this->close_stream();
	}

	/**
	 * Forget the open stream.
	 *
	 * @return void
	 */
	private function close_stream(): void {
		$this->inflate           = null;
		$this->stream_stored     = 0;
		$this->stream_decoded    = 0;
		$this->stream_zeros      = 0;
		$this->stream_filters    = array();
		$this->stream_inflated   = false;
		$this->stream_skip       = 0;
		$this->stream_is_content = false;
	}

	/**
	 * What the open stream counts for so far: the most it decodes to, and the most
	 * working memory its decoding takes on top (bytes).
	 *
	 * Walks the filters in the parser's order, from what the scan measured (the
	 * stored size, or what a first FlateDecode inflated to) through the most each
	 * filter can yield from its input. The parser stops FlateDecode, LZWDecode and
	 * RunLengthDecode at the decode limit, and a filter that fails leaves its
	 * input as it was, so neither can exceed the larger of the two.
	 *
	 * @return int[] Decoded bytes and working bytes.
	 */
	private function stream_cost(): array {
		if ( null === $this->stream_filters ) {
			return array( PHP_INT_MAX, 0 );
		}

		$cap     = (float) $this->stream_cap;
		$filters = $this->stream_filters;
		$size    = (float) $this->stream_stored;
		$work    = 0.0;
		if ( $this->stream_inflated ) {
			$size = (float) min( $this->stream_decoded, $this->stream_cap );
			array_shift( $filters );
		} elseif ( 'ASCII85Decode' === ( $filters[0] ?? '' ) ) {
			$size += ( self::MAX_ASCII85_RATIO - 1 ) * $this->stream_zeros;
			array_shift( $filters );
		}

		foreach ( $filters as $filter ) {
			switch ( $filter ) {
				case 'LZWDecode':
					if ( $size > self::LZW_MAX_INPUT_BYTES ) {
						// Too slow to decode (see LZW_MAX_INPUT_BYTES): the estimate passes any limit.
						return array( PHP_INT_MAX, 0 );
					}
					$work += self::LZW_BYTES_PER_INPUT_BYTE * $size;
					$size  = max( $size, $cap );
					break;
				case 'FlateDecode':
					$size = max( $size, $cap );
					break;
				case 'RunLengthDecode':
					$size = max( $size, min( self::MAX_RUN_LENGTH_RATIO * $size, $cap ) );
					break;
				case 'ASCII85Decode':
					$size *= self::MAX_ASCII85_RATIO;
					break;
			}
		}

		return array( self::saturate( $size ), self::saturate( $work ) );
	}

	/**
	 * A byte count as an int, saturating at PHP_INT_MAX.
	 *
	 * @param float $bytes Bytes.
	 * @return int
	 */
	private static function saturate( float $bytes ): int {
		return $bytes >= PHP_INT_MAX ? PHP_INT_MAX : (int) $bytes;
	}

	/**
	 * Add objects to the count.
	 *
	 * @param int $objects Objects.
	 * @return void
	 */
	private function add_objects( int $objects ): void {
		$this->add( $objects > intdiv( PHP_INT_MAX, self::OBJECT_BYTES ) ? PHP_INT_MAX : $objects * self::OBJECT_BYTES );
	}

	/**
	 * Add bytes to the count, saturating at PHP_INT_MAX.
	 *
	 * @param int $bytes Bytes.
	 * @return void
	 */
	private function add( int $bytes ): void {
		$this->counted = $bytes > PHP_INT_MAX - $this->counted ? PHP_INT_MAX : $this->counted + $bytes;
	}

	/**
	 * The estimate so far, the open stream included.
	 *
	 * @return int
	 */
	private function total(): int {
		list( $open, $work ) = $this->stream_cost();
		$content             = $this->stream_is_content ? max( $this->largest_content, $open ) : $this->largest_content;
		return self::saturate( (float) $this->counted + $open + $work + self::CONTENT_STREAM_FACTOR * $content );
	}

	/**
	 * Whether the estimate has passed the stop limit.
	 *
	 * @return bool
	 */
	private function over(): bool {
		return $this->total() > $this->stop_above;
	}
}
