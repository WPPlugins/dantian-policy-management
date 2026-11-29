<?php
/**
 * Dompdf renderer — HTML/CSS → PDF engine wrapper.
 *
 * The plugin's PDF engine: renders an HTML string, with an optional author
 * stylesheet, to PDF bytes (string mode) or straight to the browser.
 *
 * @package DantianPolicyManagement
 */

namespace Dpma;

use Dpma\Vendor\Dompdf\Css\Stylesheet;
use Dpma\Vendor\Dompdf\Dompdf;
use Dpma\Vendor\Dompdf\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Thin, WordPress-aware wrapper around Dompdf.
 *
 * Design notes:
 * - Default font is DejaVu Sans: full Latin + diacritic coverage, so Te Reo Māori
 *   macrons (ā ē ī ō ū) render correctly — the standard core-14 PDF font set could not encode them.
 * - Remote access is disabled (SSRF surface) and inline PHP is disabled (template safety).
 * - Temp + font cache live under the uploads directory, never inside the plugin folder
 *   (which is wiped on upgrade and may be read-only on managed hosts).
 */
class Dompdf_Renderer {

	/**
	 * Cached absolute path to the renderer's working directory (uploads subfolder).
	 *
	 * @var string|null
	 */
	private ?string $cache_dir = null;

	/**
	 * Whether the Dompdf library is loadable and has a private folder to write to.
	 *
	 * Without the plugin's uploads folder Dompdf's temp, font and font-cache paths
	 * would have to sit somewhere else (or in its vendor tree), so no PDF renders.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return dpma_load_vendor() && class_exists( '\\Dpma\\Vendor\\Dompdf\\Dompdf' ) && '' !== $this->get_cache_dir();
	}

	/**
	 * Resolve (and create) the uploads-based working directory for temp + font cache.
	 *
	 * Private_Storage::dir() creates it under the plugin's own uploads root and
	 * writes the guard files (Apache defence-in-depth only — the font-metric
	 * cache holds no sensitive data and is never served by URL).
	 *
	 * @return string Absolute path with trailing slash, or '' when the uploads
	 *                directory is unavailable.
	 */
	private function get_cache_dir(): string {
		if ( null !== $this->cache_dir ) {
			return $this->cache_dir;
		}

		$dir = Private_Storage::dir( 'pdf-cache' );
		if ( '' === $dir ) {
			return '';
		}

		$this->cache_dir = $dir;
		return $this->cache_dir;
	}

	/**
	 * Base styling applied when rendering a bare HTML fragment (see generate_pdf()).
	 * DejaVu Sans for Latin + macron coverage (Te Reo Māori ā ē ī ō ū).
	 *
	 * @var string
	 */
	private const BASE_CSS = 'body{font-family:"DejaVu Sans",sans-serif;font-size:10pt;color:#1e1e1e;}table{border-collapse:collapse;}';

	/**
	 * Build a configured Dompdf instance.
	 *
	 * @param string $orientation Page orientation: 'portrait' or 'landscape'.
	 * @param string $css         Author CSS to register via the Stylesheet API. Dompdf's
	 *                            render() adds the UA default sheet to this same Stylesheet
	 *                            object (Dompdf::processHtml() appends, never resets,
	 *                            $this->css), so ordinary rules cascade as an embedded
	 *                            style block would. One exception: `@page` bodies are
	 *                            merged last-wins regardless of origin, and the UA sheet
	 *                            loads after this CSS, so its `@page{margin:1.2cm}` beats
	 *                            an author page margin unless that margin is `!important`
	 *                            (see PDF_Manager::page_box_css()).
	 * @return Dompdf
	 */
	private function make_instance( string $orientation = 'portrait', string $css = '' ): Dompdf {
		// Callers normally probe is_available() first; load here too so a direct
		// render never meets an unloaded Dompdf (the autoloader is not boot-loaded).
		dpma_load_vendor();

		$cache = $this->get_cache_dir();

		// Restrict file:// asset resolution to the files THIS render embeds (the
		// logo PDF_Manager resolved, declared with with_local_files()), not the
		// whole uploads tree, which holds the private storage roots, or the whole
		// plugin folder. Dompdf adds its own root (its bundled DejaVu fonts and
		// installed-fonts.dist.json) to the check itself, and a filter on
		// dpma_dompdf_options can add more (another module may append its font folder).
		$chroot = array_values( array_filter( $this->local_files ) );

		$options = new Options();
		$options->set( 'isRemoteEnabled', false );        // No outbound fetches (SSRF guard).
		$options->set( 'isPhpEnabled', false );           // No inline PHP execution in templates.
		$options->set( 'isHtml5ParserEnabled', true );
		$options->set( 'defaultFont', 'DejaVu Sans' );    // Latin + macron coverage.
		// Every path Dompdf writes to is the plugin's private uploads folder (RC-9).
		// Its fontDir default is vendor-prefixed/dompdf/dompdf/lib/fonts, where a stylesheet's
		// @font-face registration writes installed-fonts.json and font copies: a live
		// site would write into its plugin folder, and a build would ship the build
		// machine's copies with absolute paths. The bundled fonts still load from
		// Dompdf's own root (installed-fonts.dist.json). is_available() refuses a
		// render when that folder cannot be created, so $cache is never empty here.
		$options->set( 'tempDir', $cache );
		$options->set( 'fontDir', $cache );
		$options->set( 'fontCache', $cache );
		$options->set( 'chroot', $chroot );

		/**
		 * Filter the Dompdf options before instantiation.
		 *
		 * A callback must return the Options object it was given (modified or not).
		 * Anything else is refused and the object it was given is used, so a faulty
		 * callback cannot drop the private paths set above.
		 *
		 * Inline PHP and the PDF backend are not filterable: both are set again after
		 * this filter, whatever a callback did. Remote fetching stays filterable.
		 *
		 * @since 1.0.0 Anything other than a \Dpma\Vendor\Dompdf\Options return value is refused.
		 * @since 1.0.0 isPhpEnabled and pdfBackend are no longer filterable.
		 * @since 1.0.0 The object is \Dpma\Vendor\Dompdf\Options, from the plugin's namespaced
		 *              copy of Dompdf. A callback typed \Dompdf\Options must change its type.
		 *
		 * @param \Dpma\Vendor\Dompdf\Options $options The configured options object.
		 */
		$filtered = apply_filters( 'dpma_dompdf_options', $options );
		if ( $filtered instanceof Options ) {
			$options = $filtered;
		} else {
			_doing_it_wrong(
				__METHOD__,
				esc_html__( 'The dpma_dompdf_options filter must return the Dpma\Vendor\Dompdf\Options object it was given.', 'dantian-policy-management' ),
				'1.0.0'
			);
		}

		// The sandbox boundary, set here so that no callback can move it: a callback
		// holds this same object, so even a refused return may have changed it. The
		// pinned backend keeps the PDFLib adapter, which CanvasFactory would otherwise
		// pick where that extension is loaded, out of every render.
		$options->set( 'isPhpEnabled', false );
		$options->set( 'pdfBackend', 'CPDF' );

		$dompdf = new Dompdf( $options );
		$dompdf->setPaper( 'A4', 'landscape' === $orientation ? 'landscape' : 'portrait' );

		if ( '' !== $css ) {
			$dompdf->getCss()->load_css( $css, Stylesheet::ORIG_AUTHOR );
		}

		return $dompdf;
	}

	/**
	 * Token the templates emit where the total page count is printed.
	 *
	 * @var string
	 */
	private const PAGES_TOKEN = '{{DPMA_PAGES}}';

	/**
	 * How long a remembered page count is kept. The count is a pure function of the
	 * input, so this only bounds how long an unread entry lingers on a host with no
	 * persistent object cache (where transients are non-autoloaded option rows).
	 *
	 * @var int
	 */
	private const PAGE_COUNT_TTL = DAY_IN_SECONDS;

	/**
	 * Local files this render may read (a logo): the only file:// paths Dompdf's chroot allows.
	 *
	 * @var string[]
	 */
	private array $local_files = array();

	/**
	 * Declare the local files the document embeds, so the chroot is exactly those.
	 *
	 * An image in the HTML is read from disk only if its path is declared here (or
	 * is under Dompdf's own root, which holds the bundled fonts). Empty strings are
	 * ignored, so a caller can pass a setting that may be unset. A separate method
	 * rather than a trailing generate_pdf() argument so that no subclass overriding
	 * generate_pdf() is broken by a signature change. Chainable.
	 *
	 * @since 1.0.0
	 *
	 * @param string ...$paths Absolute file paths.
	 * @return static
	 */
	public function with_local_files( string ...$paths ): static {
		$this->local_files = array_values( array_unique( array_merge( $this->local_files, array_filter( $paths ) ) ) );
		return $this;
	}

	/**
	 * Text that differs on every render without changing the layout, kept out of the page-total key.
	 *
	 * @var string[]
	 */
	private array $volatile_text = array();

	/**
	 * Declare text that changes per render but rarely the layout (the export date and
	 * time, the download stamp).
	 *
	 * The remembered page total is keyed on the document, and a footer that prints
	 * "Exported <date and time>" made every render a new key, so the remembered
	 * total was written each time and never found again (F-S32-01). Text declared
	 * here is replaced by a fixed placeholder when the key is taken and nowhere
	 * else: the document that is laid out still carries the real text, so output
	 * is unchanged, and a page break that the different text does move is caught by
	 * the corrective pass in {@see self::render_with_page_total()}. The text is kept
	 * longest first, because the key replaces each in turn and one declared text can
	 * contain another: the stamp prints the same time as the footer, and replacing the
	 * time first would leave the rest of the stamp, the reader's name, in the key.
	 * Chainable.
	 *
	 * @since 1.0.0
	 *
	 * @param string ...$text Strings as they appear in the document (before escaping).
	 * @return static
	 */
	public function with_volatile_text( string ...$text ): static {
		foreach ( $text as $item ) {
			if ( '' !== trim( $item ) ) {
				$this->volatile_text[] = $item;
				$this->volatile_text[] = htmlspecialchars( $item, ENT_QUOTES, 'UTF-8' );
			}
		}
		$this->volatile_text = array_values( array_unique( $this->volatile_text ) );
		usort( $this->volatile_text, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		return $this;
	}

	/**
	 * The transient name under which a document's page total is remembered.
	 *
	 * @param string $doc         Full HTML document.
	 * @param string $css         Author CSS.
	 * @param string $orientation Page orientation.
	 * @return string
	 */
	private function page_total_key( string $doc, string $css, string $orientation ): string {
		if ( array() !== $this->volatile_text ) {
			$doc = str_replace( $this->volatile_text, "\0volatile\0", $doc );
		}

		return 'dpma_pc_' . md5( $orientation . "\0" . $doc . "\0" . $css );
	}

	/**
	 * Lay a document out once and return the rendered Dompdf instance.
	 *
	 * @param string $doc         Full HTML document.
	 * @param string $css         Author CSS.
	 * @param string $orientation Page orientation.
	 * @return Dompdf Rendered instance.
	 */
	private function render_pass( string $doc, string $css, string $orientation ): Dompdf {
		$dompdf = $this->make_instance( $orientation, $css );
		$dompdf->loadHtml( $doc, 'UTF-8' );
		$dompdf->render();
		return $dompdf;
	}

	/**
	 * Render a document that prints its total page count.
	 *
	 * Dompdf's CSS counter(pages) does not resolve without isPhpEnabled (kept off
	 * for template safety), so the {{DPMA_PAGES}} token is replaced with the real
	 * total before layout. The total depends only on the input, so it is
	 * remembered: a repeat render substitutes the remembered count up front, lays
	 * out ONCE and checks the laid-out count agrees. Only an input with no
	 * remembered count (its first render) or a stale one costs a second pass, so
	 * the output bytes are the same as the old always-two-pass flow.
	 *
	 * The key leaves out text declared with {@see self::with_volatile_text()} (the
	 * export date and time, the download stamp), so a repeat render a minute later,
	 * or the next reader's, still finds its total. A key that leaves text out can
	 * find a total that text has made wrong, which is the stale case above.
	 *
	 * @param string $doc         Full HTML document.
	 * @param string $css         Author CSS.
	 * @param string $orientation Page orientation.
	 * @return Dompdf Rendered instance carrying the correct total.
	 */
	private function render_with_page_total( string $doc, string $css, string $orientation ): Dompdf {
		$key   = $this->page_total_key( $doc, $css, $orientation );
		$known = get_transient( $key );
		$count = is_numeric( $known ) ? (int) $known : 0;

		// No remembered total: probe with the token left in place to learn it.
		$from_cache = $count >= 1;
		if ( ! $from_cache ) {
			$count = max( 1, $this->render_pass( $doc, $css, $orientation )->getCanvas()->get_page_count() );
		}

		$dompdf = $this->render_pass(
			str_replace( self::PAGES_TOKEN, (string) $count, $doc ),
			str_replace( self::PAGES_TOKEN, (string) $count, $css ),
			$orientation
		);
		$actual = max( 1, $dompdf->getCanvas()->get_page_count() );

		// A remembered total that no longer matches the layout is corrected once.
		if ( $from_cache && $actual !== $count ) {
			$count  = $actual;
			$dompdf = $this->render_pass(
				str_replace( self::PAGES_TOKEN, (string) $count, $doc ),
				str_replace( self::PAGES_TOKEN, (string) $count, $css ),
				$orientation
			);
			$actual = max( 1, $dompdf->getCanvas()->get_page_count() );
		}

		if ( $actual !== (int) $known ) {
			set_transient( $key, $actual, self::PAGE_COUNT_TTL );
		}

		return $dompdf;
	}

	/**
	 * Render HTML to a PDF and deliver it per the requested output mode.
	 *
	 * Output modes:
	 *  - 'S' returns the raw PDF bytes (used to embed in a ZIP, e-mail, etc.).
	 *  - 'D' streams the PDF as a download and terminates the request.
	 *  - 'I' streams the PDF inline and terminates the request.
	 *
	 * There is deliberately no mode that writes to a caller-supplied path: the
	 * legacy facade's 'F' mode handed `$filename` straight to the filesystem with
	 * no confinement, an unguarded write primitive on a public method. A caller
	 * that needs a file takes the 'S' bytes and writes them where it chooses.
	 *
	 * @param string $html        Full or fragment HTML to render.
	 * @param string $filename    Download filename (a name, never a path).
	 * @param string $title       Document title metadata.
	 * @param string $output      Output mode: I, D, or S.
	 * @param string $orientation Page orientation: 'portrait' or 'landscape'.
	 * @param string $css         Author stylesheet for the document, loaded via Dompdf's
	 *                            Stylesheet API (not embedded as an inline style block in the HTML).
	 * @param array  $info        Optional PDF Info-dictionary entries (label => value) —
	 *                            standard keys (Author, Subject, …) or custom DPMA_* keys.
	 *                            Empty values are skipped; Cpdf escapes the values it writes.
	 * @return string|null PDF bytes ('S'), or null (streamed/unavailable).
	 */
	public function generate_pdf( string $html, string $filename, string $title = '', string $output = 'D', string $orientation = 'portrait', string $css = '', array $info = array() ) {
		if ( ! $this->is_available() ) {
			return null;
		}

		// A bare fragment gets the base document styling; a full document brings
		// its own stylesheet via $css. Both load through Stylesheet::load_css()
		// below — the CSS is never spliced into the HTML as an inline style block.
		if ( false === stripos( $html, '<html' ) ) {
			$css = self::BASE_CSS . $css;
		}

		$doc = $this->wrap_document( $html, $title );

		if ( false === strpos( $doc . $css, self::PAGES_TOKEN ) ) {
			$dompdf = $this->render_pass( $doc, $css, $orientation );
		} else {
			$dompdf = $this->render_with_page_total( $doc, $css, $orientation );
		}

		// Info-dictionary metadata is applied AFTER the (final) render — Dompdf's
		// addInfo() writes to the canvas, which only exists post-render, and a
		// corrective pass replaces the instance.
		foreach ( $info as $label => $value ) {
			$value = (string) $value;
			if ( is_string( $label ) && '' !== $label && '' !== $value ) {
				$dompdf->addInfo( $label, $value );
			}
		}

		$bytes = (string) $dompdf->output();

		// Preview surfaces (e.g. the template-sample button) opt into inline
		// display instead of forcing a download, so the PDF opens in the browser.
		if ( 'D' === $output && (bool) apply_filters( 'dpma_pdf_preview_inline', false ) ) {
			$output = 'I';
		}

		switch ( $output ) {
			case 'S':
				return $bytes;

			case 'I':
				$this->stream( $bytes, $filename, 'inline' );
				return null;

			case 'D':
			default:
				$this->stream( $bytes, $filename, 'attachment' );
				return null;
		}
	}

	/**
	 * Ensure the HTML is a complete UTF-8 document.
	 *
	 * A bare fragment is wrapped; an existing full document is returned unchanged.
	 * Styling is NOT embedded here — all CSS (the fragment base styles and any
	 * caller-supplied stylesheet) is registered through Dompdf's Stylesheet API
	 * in make_instance(), so no inline-style markup is ever built in PHP.
	 *
	 * @param string $html  HTML content.
	 * @param string $title Document title.
	 * @return string
	 */
	private function wrap_document( string $html, string $title ): string {
		if ( false !== stripos( $html, '<html' ) ) {
			return $html;
		}

		return '<!DOCTYPE html><html><head><meta charset="utf-8"><title>'
			. esc_html( $title )
			. '</title></head><body>'
			. $html
			. '</body></html>';
	}

	/**
	 * Stream already-rendered bytes through the same response path a fresh
	 * render uses.
	 *
	 * Exists so the F2-04 output cache cannot grow a second set of download
	 * headers. A cache hit and a cache miss must be byte-identical to the
	 * client, including the nosniff header — one implementation is how that
	 * stays true.
	 *
	 * @param string $bytes       PDF bytes.
	 * @param string $filename    Suggested filename.
	 * @param string $disposition 'attachment' or 'inline'.
	 */
	public function stream_bytes( string $bytes, string $filename, string $disposition = 'attachment' ): void {
		$this->stream( $bytes, $filename, $disposition );
	}

	/**
	 * Stream PDF bytes to the browser and terminate.
	 *
	 * @param string $bytes       PDF bytes.
	 * @param string $filename    Suggested filename.
	 * @param string $disposition 'attachment' or 'inline'.
	 * @return void
	 */
	private function stream( string $bytes, string $filename, string $disposition ): void {
		// Output has already started (a notice, a theme echo): header() would be
		// refused and the PDF bytes would follow the HTML. Send nothing.
		if ( headers_sent() ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html__( 'A PDF cannot be streamed after output has started, so nothing was sent.', 'dantian-policy-management' ),
				'1.0.0'
			);
			return;
		}

		$safe_name = sanitize_file_name( $filename );
		if ( '' === $safe_name ) {
			$safe_name = 'document.pdf';
		}

		nocache_headers();
		header( 'Content-Type: application/pdf' );
		// F2-17 — nosniff matters most on the `inline` disposition, where the
		// browser renders the response in the tab rather than saving it: without
		// it a UA is free to content-sniff past the declared application/pdf and
		// treat the bytes as something scriptable.
		header( 'X-Content-Type-Options: nosniff' );
		// F-5 (2026-11-16 PDF/feeds investigation) — a document's PDF is a copy of
		// its page, not a page of its own: search engines index the page, never
		// the PDF, whose URL also carries a nonce for a member.
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Content-Disposition: ' . Response_Body::content_disposition( $disposition, $safe_name ) );
		header( 'Content-Length: ' . strlen( $bytes ) );

		Response_Body::write( $bytes );
		exit;
	}
}
