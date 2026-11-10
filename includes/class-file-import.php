<?php
/**
 * File Import — ZIP of files → draft documents.
 *
 * Bulk migration tool. Accepts a ZIP archive of .docx/.pdf/.txt/.md
 * files and creates one draft document per file. Content is extracted in-process
 * (no external service calls) using DOMDocument for DOCX, the bundled pure-PHP
 * parser for PDF, and direct read for plain text. Two-step UX: upload → dry-run
 * preview → commit.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-pdf-prescan.php';
require_once __DIR__ . '/class-refusal.php';

/**
 * File_Import class.
 */
class File_Import {

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Maximum files per ZIP (filterable).
	 *
	 * @var int
	 */
	private const MAX_FILES = 500;

	/**
	 * Entries of one ZIP that the preview lists as skipped; the rest are only counted.
	 *
	 * @var int
	 */
	private const MAX_LISTED_SKIPPED = 100;

	/**
	 * Floor of the ZIP entry-count ceiling (the ceiling is the larger of this and
	 * ten times the file cap).
	 *
	 * @var int
	 */
	private const MIN_ENTRY_CEILING = 1000;

	/**
	 * Maximum individual file size (bytes) — 10 MB.
	 *
	 * @var int
	 */
	private const MAX_FILE_BYTES = 10 * 1024 * 1024;

	/**
	 * Maximum total uncompressed bytes inside the ZIP — 200 MB. Zip-bomb defence.
	 *
	 * @var int
	 */
	private const MAX_TOTAL_BYTES = 200 * 1024 * 1024;

	/**
	 * Maximum bytes read from one XML part inside a .docx — 20 MB. A .docx is itself
	 * a ZIP, so a small upload can hold a highly compressible document.xml that
	 * inflates to gigabytes; the part is read with this cap, never whole.
	 *
	 * @var int
	 */
	private const MAX_XML_BYTES = 20 * 1024 * 1024;

	/**
	 * Allowed extensions (lowercase, no leading dot).
	 *
	 * @var string[]
	 */
	private const ALLOWED_EXTENSIONS = array( 'pdf', 'docx', 'txt', 'md' );

	/**
	 * Word threshold below which PDF extraction is treated as low confidence
	 * and routed to the `media_attachment` fallback (the original is kept in
	 * private storage and linked from the draft).
	 *
	 * @var int
	 */
	private const PDF_MIN_WORDS = 50;

	/**
	 * Most pages the native PDF parser reads. It bounds text-extraction time; a
	 * longer PDF is read up to this page and the dry run says so.
	 *
	 * @var int
	 */
	private const PDF_PAGE_CAP = 150;

	/**
	 * Transient TTL for preview state (seconds).
	 *
	 * @var int
	 */
	private const PREVIEW_TTL = 900; // 15 minutes.

	/**
	 * Transient prefix for preview state.
	 *
	 * @var string
	 */
	private const PREVIEW_KEY = 'dpma_file_import_preview_';

	/**
	 * Transient prefix for commit results.
	 *
	 * @var string
	 */
	private const RESULT_KEY = 'dpma_file_import_result_';

	/**
	 * Transient prefix for a pending error notice (per user, consumed on first view).
	 *
	 * The text lives here, not in the redirect URL: a URL anyone can craft must not be
	 * able to print its own words in the plugin's error notice.
	 *
	 * @var string
	 */
	private const ERROR_KEY = 'dpma_file_import_error_';

	/**
	 * Post meta: where the original of an imported PDF whose text could not be
	 * read is kept (PRIV-24) — a path relative to the private root it rests in,
	 * always `imports/<token>.pdf`. The file is served only through
	 * {@see handle_pdf_download()}; read it with {@see imported_pdf_path()}.
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const PDF_PATH_META = '_dpma_imported_pdf_path';

	/**
	 * Private_Storage subdirectory holding imported PDFs.
	 *
	 * @var string
	 */
	private const PDF_SUBDIR = 'imports';

	/**
	 * Most originals the daily sweep moves out of uploads.
	 *
	 * @var int
	 */
	private const GC_MOVE_BATCH = 50;

	/**
	 * The admin-post action that downloads an imported PDF.
	 *
	 * @var string
	 */
	private const PDF_DOWNLOAD_ACTION = 'dpma_imported_pdf';

	/**
	 * Id of the background job that commits a preview (D-4, PF-F27-1).
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const COMMIT_JOB_TYPE = 'dpma.file_import_commit';

	/**
	 * Id of the background job that analyses an uploaded ZIP (the dry run, F-S34-01).
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const ANALYSE_JOB_TYPE = 'dpma.file_import_analyse';

	/**
	 * Name of the uploaded archive inside its sandbox while it is analysed. A
	 * dotfile, so no ZIP entry can collide with it (dotfiles are skipped).
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const UPLOAD_ARCHIVE = '.dpma-upload.zip';

	/**
	 * Post meta stamped on a draft the commit job creates: "{job id}:{unit}".
	 * A job step re-run after a crash skips a file whose draft already carries
	 * its origin, so no file is imported twice. The job GC deletes the stamps with
	 * the job (Job_Store::ORIGIN_META is the same key; a test pins the two equal).
	 *
	 * @since 1.0.0
	 *
	 * @var string
	 */
	public const JOB_ORIGIN_META = '_dpma_job_origin';

	/**
	 * Suffix of the sidecar the dry run writes next to each extracted file: the
	 * file's post_content form and effective extraction method, so the commit
	 * does not run the extractor a second time (PF-F27-1).
	 *
	 * @var string
	 */
	private const SIDECAR_SUFFIX = '.dpma-commit.json';

	/**
	 * Largest sidecar read back (bytes). A sidecar holds at most the HTML of one
	 * file, itself capped at MAX_FILE_BYTES of source; the margin covers markup
	 * and JSON escaping.
	 *
	 * @var int
	 */
	private const MAX_SIDECAR_BYTES = 4 * self::MAX_FILE_BYTES;

	/**
	 * Largest decoded size of one PDF stream (bytes). The parser decodes every
	 * compressed stream in full and its default limit is none, so a small crafted
	 * PDF could otherwise inflate a stream until the request runs out of memory.
	 * A source file is capped at MAX_FILE_BYTES; ordinary text streams decode to
	 * a few times their compressed size, well under this cap.
	 *
	 * @var int
	 */
	private const PDF_STREAM_DECODE_LIMIT = 4 * self::MAX_FILE_BYTES;

	/**
	 * Share of the request's memory headroom a PDF parse may be estimated to use.
	 * The margin covers the estimate's error (within about 6% of every measured
	 * peak above 10 MB; see PDF_Prescan) and the text extracted after the parse.
	 * A DOCX read is held to the same share (see docx_parse_fits_in_memory()).
	 *
	 * @var float
	 */
	private const PDF_MEMORY_SHARE = 0.8;

	/**
	 * PHP memory a DOCX read needs per byte of its XML parts, on top of the parts
	 * themselves. libxml builds the tree outside PHP's memory limit; what counts
	 * against it is the walk: the node objects, the block arrays and the HTML and
	 * plain text built from them. Measured on 1-20 MB document.xml parts of
	 * plain, run-dense, bold, list and table content: at most 2.8 bytes per
	 * source byte. Rounded up; PDF_MEMORY_SHARE keeps the rest as margin.
	 *
	 * @var int
	 */
	private const DOCX_WALK_FACTOR = 3;

	/**
	 * PHP memory a TXT or MD read needs per byte of the text, on top of the text
	 * itself: the converted copy, the escaped copy and the HTML built from it, or
	 * Parsedown's line and block arrays. Measured on 10 MB files: about 13 to 15
	 * bytes per source byte (130 MB escaped, 158 MB through Parsedown). Rounded
	 * up; PDF_MEMORY_SHARE keeps the rest as margin.
	 *
	 * @var int
	 */
	private const TEXT_WALK_FACTOR = 16;

	/**
	 * Most lines of Markdown handed to Parsedown. Its list handling is quadratic
	 * in the length of a block (a loose list as much as a tight one), and the
	 * import step's deadline is only tested between files, so one long list could
	 * outlast the whole analysis. About 800 printed pages; over it the file is
	 * imported as escaped plain text, which is linear.
	 *
	 * @var int
	 */
	private const MD_LINE_LIMIT = 40000;

	/**
	 * File, inside a claimed sandbox, listing the files the commit job imports.
	 *
	 * @var string
	 */
	private const JOB_MANIFEST = '.dpma-import.json';

	/**
	 * The post_content form of the last file extract_text_for() read as DOCX,
	 * TXT or MD — the HTML it reduces to plain text. Read by detect_and_count()
	 * to write the commit sidecar without extracting the file twice.
	 *
	 * @var string
	 */
	private string $last_commit_html = '';

	/**
	 * Whether the last extract_text_for() call had to convert legacy-encoded
	 * (non-UTF-8) text to UTF-8, so the dry run can tell the operator.
	 *
	 * @var bool
	 */
	private bool $last_text_converted = false;

	/**
	 * Number of block-level DOCX elements the last extract_docx_text() call did
	 * not understand and left out, so the dry run can tell the operator.
	 *
	 * @var int
	 */
	private int $last_docx_skipped = 0;

	/**
	 * Whether the last extract_docx_text() call did not read the document because
	 * reading it would not fit in the memory the request had left.
	 *
	 * @var bool
	 */
	private bool $last_docx_too_large = false;

	/**
	 * Whether the last extract_pdf_native() call stopped at PDF_PAGE_CAP with pages
	 * left unread, so the dry run can tell the operator the text is incomplete.
	 *
	 * @var bool
	 */
	private bool $last_pdf_truncated = false;

	/**
	 * Why the last extract_text_file() call did not read a TXT or MD file the usual
	 * way: '' for nothing left out, 'memory' when the text would not fit in the
	 * memory the request had left (nothing is extracted), 'lines' when a Markdown
	 * file had too many lines for Parsedown (it is imported as plain text).
	 *
	 * @var string
	 */
	private string $last_text_skipped = '';

	/**
	 * Singleton accessor.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Public extraction facade — single entry point for any consumer that
	 * needs plain-text content from a `.pdf`, `.docx`, `.txt`, or `.md`
	 * file already living on disk. Dispatches to the same private
	 * extractors used by the file-import flow (PDF: bundled pure-PHP
	 * parser → media-attachment fallback, the docx ZipArchive parser,
	 * and the plain-text reader), then
	 * normalises the output to plain text by stripping any HTML the
	 * underlying methods produce for `post_content` use.
	 *
	 * Returns:
	 *   text   - extracted plain text (may be empty)
	 *   method - extractor branch that produced the text:
	 *              'pdf_native' | 'media_attachment' | 'docx' | 'txt' | 'md'
	 *              | 'unsupported'
	 *   note   - human-readable caveat, or empty string when no caveat applies
	 *
	 * The importer's own dry-run inspection (detect_and_count()) reads files
	 * through this facade, so the dry run and the commit share one extraction
	 * cascade.
	 *
	 * @param string $abs_path Absolute filesystem path to the file.
	 * @param string $ext      Lowercased file extension without leading dot.
	 * @return array{text:string,method:string,note:string}
	 */
	public function extract_text_for( string $abs_path, string $ext ): array {
		$ext = strtolower( ltrim( $ext, '.' ) );

		$this->last_commit_html    = '';
		$this->last_text_converted = false;
		$this->last_text_skipped   = '';
		$this->last_docx_skipped   = 0;
		$this->last_docx_too_large = false;
		$this->last_pdf_truncated  = false;

		switch ( $ext ) {
			case 'pdf':
				// extract_pdf_text already returns [text, method, note] and
				// already plain text from either extraction branch.
				list( $text, $method, $note ) = $this->extract_pdf_text( $abs_path );
				$note                         = (string) $note;
				$truncated                    = 'pdf_native' === $method ? $this->pdf_truncated_note() : '';
				if ( '' !== $truncated ) {
					$note = '' === $note ? $truncated : $note . ' ' . $truncated;
				}
				return array(
					'text'   => (string) $text,
					'method' => (string) $method,
					'note'   => $this->with_encoding_note( $note ),
				);

			case 'docx':
				$html                   = $this->extract_docx_text( $abs_path );
				$this->last_commit_html = $html;
				return array(
					'text'   => $this->html_to_plain( $html ),
					'method' => 'docx',
					'note'   => $this->docx_skipped_note(),
				);

			case 'txt':
			case 'md':
				$html                   = $this->extract_text_file( $abs_path, $ext );
				$this->last_commit_html = $html;
				return array(
					'text'   => $this->html_to_plain( $html ),
					'method' => $ext,
					'note'   => $this->with_encoding_note( '' ),
				);

			default:
				return array(
					'text'   => '',
					'method' => 'unsupported',
					'note'   => __( 'Unsupported file type.', 'dantian-policy-management' ),
				);
		}
	}

	/**
	 * Append the legacy-encoding caveat to a dry-run note when the last
	 * extraction converted text to UTF-8.
	 *
	 * @param string $note Existing note ('' for none).
	 * @return string
	 */
	private function with_encoding_note( string $note ): string {
		$skipped = $this->text_skipped_note();
		if ( '' !== $skipped ) {
			$note = '' === $note ? $skipped : $note . ' ' . $skipped;
		}
		if ( ! $this->last_text_converted ) {
			return $note;
		}
		$caveat = __( 'Text was converted from a legacy encoding — check special characters.', 'dantian-policy-management' );
		return '' === $note ? $caveat : $note . ' ' . $caveat;
	}

	/**
	 * Dry-run caveat for a TXT or MD file the extractor did not read the usual way.
	 *
	 * @return string '' when nothing was left out.
	 */
	private function text_skipped_note(): string {
		if ( 'memory' === $this->last_text_skipped ) {
			return $this->too_large_note();
		}
		if ( 'lines' === $this->last_text_skipped ) {
			return __( 'Markdown formatting was not applied — this file has too many lines to convert safely, so it was imported as plain text.', 'dantian-policy-management' );
		}
		return '';
	}

	/**
	 * Dry-run caveat for a document the extractor did not read because it would
	 * not fit in the memory the request had left.
	 *
	 * @return string
	 */
	private function too_large_note(): string {
		return __( 'Text was not extracted — reading this document would need more memory than this server allows. Split it into smaller documents, or import it where the memory limit is higher.', 'dantian-policy-management' );
	}

	/**
	 * Dry-run caveat for a PDF read only up to the page cap.
	 *
	 * @return string '' when every page was read.
	 */
	private function pdf_truncated_note(): string {
		if ( ! $this->last_pdf_truncated ) {
			return '';
		}
		return sprintf(
			/* translators: %d: number of pages read from the start of the PDF. */
			__( 'Only the first %d pages were read — the rest of this PDF was left out. Compare the draft with the original.', 'dantian-policy-management' ),
			self::PDF_PAGE_CAP
		);
	}

	/**
	 * Dry-run caveat for a DOCX the extractor did not read, or for block elements
	 * it could not read.
	 *
	 * @return string '' when nothing was left out.
	 */
	private function docx_skipped_note(): string {
		if ( $this->last_docx_too_large ) {
			return $this->too_large_note();
		}

		$count = $this->last_docx_skipped;
		if ( $count < 1 ) {
			return '';
		}
		return sprintf(
			/* translators: %d: number of unsupported content blocks left out of the imported draft. */
			_n(
				'%d unsupported content block was left out — compare the draft with the original.',
				'%d unsupported content blocks were left out — compare the draft with the original.',
				$count,
				'dantian-policy-management'
			),
			$count
		);
	}

	/**
	 * Bring extracted text to valid UTF-8 before it is escaped or counted.
	 *
	 * Core's esc_html() returns an empty string for a whole string that holds
	 * one invalid UTF-8 byte, so legacy-encoded text (Notepad and Word on Windows
	 * save Windows-1252) used to become an empty draft body. A leading UTF-8
	 * byte-order mark is stripped. Text that is not valid UTF-8 is read as
	 * Windows-1252, which agrees with ISO-8859-1 for every printable character
	 * ISO-8859-1 defines.
	 *
	 * @param string $raw Bytes as read from the file.
	 * @return array{0: string, 1: bool} [UTF-8 text, whether a conversion was needed]
	 */
	private function normalise_utf8( string $raw ): array {
		if ( str_starts_with( $raw, "\xEF\xBB\xBF" ) ) {
			$raw = substr( $raw, 3 );
		}
		if ( mb_check_encoding( $raw, 'UTF-8' ) ) {
			return array( $raw, false );
		}
		return array( mb_convert_encoding( $raw, 'UTF-8', 'Windows-1252' ), true );
	}

	/**
	 * Strip HTML produced by the post_content-flavoured extractors back to
	 * plain text, decoding entities and normalising whitespace. Preserves
	 * paragraph breaks so the text keeps its structure.
	 *
	 * @param string $html HTML output from extract_docx_text / extract_text_file.
	 * @return string
	 */
	private function html_to_plain( string $html ): string {
		if ( '' === $html ) {
			return '';
		}
		// Convert paragraph + line-break boundaries to newlines BEFORE
		// stripping tags so we don't collapse all blocks onto one line.
		$with_breaks = preg_replace( '#</p>\s*<p[^>]*>#i', "\n\n", $html ) ?? $html;
		$with_breaks = preg_replace( '#<br\s*/?>#i', "\n", $with_breaks ) ?? $with_breaks;
		$with_breaks = preg_replace( '#</li>\s*<li[^>]*>#i', "\n", $with_breaks ) ?? $with_breaks;
		$with_breaks = preg_replace( '#</li>#i', "\n", $with_breaks ) ?? $with_breaks;
		// Table cells and rows, so a table's text is not run together.
		$with_breaks = preg_replace( '#</td>\s*<td[^>]*>#i', "\t", $with_breaks ) ?? $with_breaks;
		$with_breaks = preg_replace( '#</tr>#i', "\n", $with_breaks ) ?? $with_breaks;

		$text = wp_strip_all_tags( $with_breaks );
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, get_bloginfo( 'charset' ) );
		// Collapse runs of more than two newlines to exactly two (paragraph break).
		$text = preg_replace( "/\n{3,}/", "\n\n", $text ) ?? $text;
		return trim( $text );
	}

	/**
	 * Hook registration.
	 */
	private function __construct() {
		add_filter( 'dpma_tools_tabs', array( $this, 'register_tab' ) );
		add_action( 'dpma_tools_render_tab_content', array( $this, 'maybe_render_tab' ) );
		add_action( 'admin_post_dpma_file_import_preview', array( $this, 'handle_preview' ) );
		add_action( 'admin_post_dpma_file_import_commit', array( $this, 'handle_commit' ) );
		add_action( 'admin_post_dpma_file_import_cancel', array( $this, 'handle_cancel' ) );
		add_action( 'admin_notices', array( $this, 'render_imported_draft_notice' ) );
		add_action( 'add_meta_boxes', array( $this, 'register_source_pdf_box' ), 10, 2 );
		add_action( 'admin_post_dpma_file_import_clear_review', array( $this, 'handle_clear_review' ) );
		add_action( 'admin_post_' . self::PDF_DOWNLOAD_ACTION, array( $this, 'handle_pdf_download' ) );
		add_filter( 'dpma_job_status_return_link', array( $this, 'job_return_link' ), 10, 2 );
	}

	/**
	 * Register the File Import tab on the Tools page.
	 *
	 * @param array<string, string|array{label:string,group:string,lazy?:bool}> $tabs Existing tab map.
	 * @return array<string, string|array{label:string,group:string,lazy?:bool}>
	 */
	public function register_tab( array $tabs ): array {
		// Import band: a ZIP-of-files import flow, kept contiguous with the other
		// importers so the rail shows a single IMPORT group. Placed by group, never
		// by naming a sibling tab: before the first import-group tab, otherwise
		// after the last settings-group tab, otherwise last.
		$insert = array(
			'file-import' => array(
				'label' => __( 'Import documents from ZIP', 'dantian-policy-management' ),
				'group' => 'import',
				// Lazy-tab contract: the panel reads three transients (one consumes a
				// finished import's results) and enqueues the importer and job runner,
				// so it is built only while this is the open tab (`?tab=file-import`).
				'lazy'  => true,
			),
		);

		$first_import  = null;
		$last_settings = null;
		foreach ( $tabs as $id => $definition ) {
			if ( ! is_array( $definition ) || ! isset( $definition['group'] ) ) {
				continue;
			}
			if ( 'import' === $definition['group'] && null === $first_import ) {
				$first_import = $id;
			} elseif ( 'settings' === $definition['group'] ) {
				$last_settings = $id;
			}
		}

		$out = array();
		if ( null !== $first_import ) {
			foreach ( $tabs as $id => $definition ) {
				if ( $id === $first_import ) {
					$out += $insert;
				}
				$out[ $id ] = $definition;
			}
			return $out;
		}

		foreach ( $tabs as $id => $definition ) {
			$out[ $id ] = $definition;
			if ( null !== $last_settings && $id === $last_settings ) {
				$out += $insert;
			}
		}
		if ( ! isset( $out['file-import'] ) ) {
			$out += $insert;
		}
		return $out;
	}

	/**
	 * Render the tab content when the dispatcher targets us.
	 *
	 * @param string $tab_id Tab id being rendered.
	 */
	public function maybe_render_tab( string $tab_id ): void {
		if ( 'file-import' !== $tab_id ) {
			return;
		}

		if ( ! $this->can_import() ) {
			echo '<p>' . esc_html__( 'You do not have permission to access this tool.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		$user_id   = get_current_user_id();
		$preview   = get_transient( self::PREVIEW_KEY . $user_id );
		$results   = get_transient( self::RESULT_KEY . $user_id );

		// The error text (redirect_with_error()) and the cancelled notice
		// (handle_cancel(), via Redirect_Notice) are kept server-side; nothing
		// travels in the URL. Each is shown once.
		$error_msg = get_transient( self::ERROR_KEY . $user_id );
		$error_msg = is_string( $error_msg ) ? $error_msg : '';
		if ( '' !== $error_msg ) {
			delete_transient( self::ERROR_KEY . $user_id );
		}

		$notice = Redirect_Notice::take( 'dpma-tools' );

		$status = '';
		if ( '' !== $error_msg ) {
			$status = 'error';
		} elseif ( null !== $notice && 'file_import_cancelled' === $notice['code'] ) {
			$status = 'cancelled';
		}

		// Clear results transient after read so it does not persist beyond first view.
		if ( is_array( $results ) ) {
			delete_transient( self::RESULT_KEY . $user_id );
		}

		// The results table links each created row through get_edit_post_link(),
		// which loads the post and checks the viewer's capability on it. This
		// request is not the one that created the drafts, so their post cache is
		// cold: prime every linked post in one query rather than one per row
		// (F-S25-02). The view reads neither terms nor meta.
		if ( is_array( $results ) && ! empty( $results['rows'] ) && is_array( $results['rows'] ) ) {
			$linked_ids = array();
			foreach ( $results['rows'] as $result_row ) {
				if ( is_array( $result_row ) && 'created' === ( $result_row['status'] ?? '' ) && (int) ( $result_row['post_id'] ?? 0 ) > 0 ) {
					$linked_ids[] = (int) $result_row['post_id'];
				}
			}
			if ( array() !== $linked_ids ) {
				_prime_post_caches( array_values( array_unique( $linked_ids ) ), false, false );
			}
		}

		// The commit form disables its button on submit so a double click cannot
		// send the import twice (F16-03). With the background commit available,
		// the same module runs the commit as a job instead, and resumes the
		// progress of a commit still running after a reload.
		$async_commit = self::async_commit_enabled();
		if ( $async_commit || ( is_array( $preview ) && ! empty( $preview['files'] ) ) ) {
			Plugin::enqueue_module( 'dpma-file-import' );
		}
		if ( $async_commit ) {
			Jobs\Jobs_Rest::enqueue_runner();
		}

		// The upload form's copy states the limits the importer enforces, filtered
		// file count included, so it cannot drift from them (F-S14-06).
		$import_limits = array(
			'files'       => self::effective_max_files(),
			'file_bytes'  => self::MAX_FILE_BYTES,
			'total_bytes' => self::MAX_TOTAL_BYTES,
		);

		// The view reads the preview, results, status, error_msg and import_limits variables set above.
		include DPMA_PLUGIN_DIR . 'includes/admin/views/file-import.php';

		if ( $async_commit ) {
			$this->render_commit_job_region();
		}
	}

	/**
	 * The most files an archive may hold, after the `dpma_import_max_files` filter.
	 *
	 * A filtered value that is not a positive integer falls back to the built-in cap.
	 * The upload handler enforces this value and the upload form prints it.
	 *
	 * @return int
	 */
	private static function effective_max_files(): int {
		$max_files = (int) apply_filters( 'dpma_import_max_files', self::MAX_FILES );
		return $max_files > 0 ? $max_files : self::MAX_FILES;
	}

	/**
	 * Whether the import commit runs as a background job (PF-F27-1).
	 *
	 * Needs the commit job type to be registered. Without Async_Jobs the
	 * synchronous handle_commit() path runs the commit instead.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function async_commit_enabled(): bool {
		return class_exists( Async_Jobs::class, false ) && null !== Async_Jobs::type( self::COMMIT_JOB_TYPE );
	}

	/**
	 * Register the commit job type (`dpma_register_job_types`).
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register_job_type(): void {
		Async_Jobs::register( new Jobs\File_Import_Commit_Job() );
		Async_Jobs::register( new Jobs\File_Import_Analyse_Job() );
	}

	/**
	 * Print the commit job's progress region and its JSON island: the job type,
	 * the File Import result URLs and the importer's progress strings.
	 *
	 * @return void
	 */
	private function render_commit_job_region(): void {
		$tab = $this->tab_url();

		$config = array(
			'type'       => self::COMMIT_JOB_TYPE,
			'regionId'   => 'dpma-file-import-job-region',
			'resultUrls' => array(
				'success' => $tab,
				'partial' => $tab,
				'error'   => $tab,
			),
			'i18n'       => array(
				'queued'         => __( 'Preparing the import…', 'dantian-policy-management' ),
				/* translators: 1: files imported so far, 2: files in the import. */
				'importing'      => __( 'Files imported: %1$s of %2$s', 'dantian-policy-management' ),
				'completeNoFile' => __( 'Import finished. Loading the results…', 'dantian-policy-management' ),
				'cancel'         => __( 'Stop import', 'dantian-policy-management' ),
				'cancelled'      => __( 'Import stopped. Drafts already created are kept; reload this tab to see them.', 'dantian-policy-management' ),
			),
		);

		Json_Island::defer( 'dpma-file-import-job', $config );
		?>
		<div class="dpma-job" id="dpma-file-import-job-region" data-dpma-job-region data-dpma-job-type="<?php echo esc_attr( self::COMMIT_JOB_TYPE ); ?>" data-dpma-job-config="dpma-file-import-job" hidden>
			<progress max="100" value="0" aria-label="<?php esc_attr_e( 'Import progress', 'dantian-policy-management' ); ?>"></progress>
			<p role="status" aria-live="polite" aria-atomic="true"></p>
			<p role="alert" hidden></p>
			<?php /* no-js-exempt: the stop button sits in a region that stays hidden until the job runner reveals it, so it never renders without JavaScript */ ?>
			<button type="button" class="button" data-dpma-job-cancel><?php esc_html_e( 'Stop import', 'dantian-policy-management' ); ?></button>
		</div>
		<?php
	}

	/**
	 * Handle the upload + analysis (preview) step.
	 */
	public function handle_preview(): void {
		check_admin_referer( 'dpma_file_import', '_dpma_file_import_upload_nonce' );

		if ( ! $this->can_import() ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		$user_id  = get_current_user_id();
		$redirect = $this->tab_url();

		// F-0 — the same gate as a job: nothing is written where a URL could reach it.
		Private_Storage::measure_if_unsettled();
		if ( ! Private_Storage::jobs_may_start() ) {
			$this->redirect_with_error( $redirect, Private_Storage::unsafe_storage_error()->get_error_message() );
		}

		// Clear any prior preview before starting fresh.
		self::purge_preview( $user_id );

		if ( ! isset( $_FILES['dpma_file_import_zip'] )
			|| ! isset( $_FILES['dpma_file_import_zip']['error'] )
			|| UPLOAD_ERR_OK !== (int) $_FILES['dpma_file_import_zip']['error'] ) {
			$this->redirect_with_error( $redirect, __( 'Upload failed. Check the file size limit on your server.', 'dantian-policy-management' ) );
		}

		// F-S9-03: $_FILES is never slashed, so the path is read without wp_unslash() (that would
		// strip a Windows path's backslashes); is_uploaded_file() proves PHP received it in this request.
		$tmp_name = isset( $_FILES['dpma_file_import_zip']['tmp_name'] ) && is_string( $_FILES['dpma_file_import_zip']['tmp_name'] ) ? sanitize_text_field( $_FILES['dpma_file_import_zip']['tmp_name'] ) : '';

		if ( '' === $tmp_name || ! is_uploaded_file( $tmp_name ) ) {
			$this->redirect_with_error( $redirect, __( 'Invalid upload.', 'dantian-policy-management' ) );
		}

		$original_name = isset( $_FILES['dpma_file_import_zip']['name'] )
			? sanitize_file_name( wp_unslash( $_FILES['dpma_file_import_zip']['name'] ) )
			: 'upload.zip';

		// Validate extension and MIME via wp_check_filetype_and_ext to block non-ZIP uploads.
		$check = wp_check_filetype_and_ext( $tmp_name, $original_name, array( 'zip' => 'application/zip' ) );
		if ( empty( $check['ext'] ) || 'zip' !== strtolower( (string) $check['ext'] ) ) {
			$this->redirect_with_error( $redirect, __( 'Only ZIP archives are accepted.', 'dantian-policy-management' ) );
		}

		$max_files = self::effective_max_files();

		$extract_dir = $this->prepare_extract_dir();
		if ( '' === $extract_dir ) {
			$this->redirect_with_error( $redirect, __( 'Could not prepare temporary import folder.', 'dantian-policy-management' ) );
		}

		// The request only stores the archive; extraction is the analyse job's work.
		// Core's upload handler moves it, into the sandbox folder under a fixed name.
		if ( ! function_exists( 'wp_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$sandbox_dir = static function ( array $dirs ) use ( $extract_dir ): array {
			$dir = untrailingslashit( $extract_dir );
			return array_merge(
				$dirs,
				array(
					'path'    => $dir,
					'basedir' => $dir,
					'subdir'  => '',
					'url'     => '',
					'baseurl' => '',
					'error'   => false,
				)
			);
		};
		add_filter( 'upload_dir', $sandbox_dir );
		try {
			$upload = array(
				'name'     => $original_name,
				'type'     => 'application/zip',
				'tmp_name' => $tmp_name,
				'error'    => UPLOAD_ERR_OK,
				'size'     => (int) filesize( $tmp_name ),
			);
			$stored = wp_handle_upload(
				$upload,
				array(
					'test_form'                => false,
					'mimes'                    => array( 'zip' => 'application/zip' ),
					'unique_filename_callback' => static fn(): string => self::UPLOAD_ARCHIVE,
				)
			);
		} finally {
			remove_filter( 'upload_dir', $sandbox_dir );
		}
		if ( ! is_array( $stored ) || isset( $stored['error'] ) ) {
			self::cleanup_dir( $extract_dir );
			$this->redirect_with_error( $redirect, __( 'Could not prepare temporary import folder.', 'dantian-policy-management' ) );
		}

		$this->begin_analysis( $user_id, $redirect, $extract_dir, $original_name, $max_files );
	}

	/**
	 * Whether the dry run runs as a background job: the job type is registered.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	private static function async_analyse_enabled(): bool {
		return class_exists( Async_Jobs::class, false ) && null !== Async_Jobs::type( self::ANALYSE_JOB_TYPE );
	}

	/**
	 * Analyse a stored upload and end the request: cheap checks on what the
	 * archive declares here, then the extraction as a `dpma.file_import_analyse`
	 * job (a status page without JavaScript refreshes itself and links on to the
	 * preview) — or, with the job type not registered, in this request.
	 *
	 * @param int    $user_id      Importing user.
	 * @param string $redirect     File Import tab URL.
	 * @param string $extract_dir  Sandbox holding the archive (trailing slash).
	 * @param string $archive_name Original upload name.
	 * @param int    $max_files    File cap.
	 * @return void
	 */
	private function begin_analysis( int $user_id, string $redirect, string $extract_dir, string $archive_name, int $max_files ): void {
		$archive   = $extract_dir . self::UPLOAD_ARCHIVE;
		$preflight = $this->zip_preflight( $archive, $max_files );
		if ( '' !== $preflight['fatal'] ) {
			self::cleanup_dir( $extract_dir );
			$this->redirect_with_error( $redirect, $preflight['fatal'] );
		}

		$session_id = $this->generate_session_id();

		if ( ! self::async_analyse_enabled() ) {
			$analysis = $this->analyse_zip( $archive, $extract_dir, $max_files, $preflight );
			if ( '' !== $analysis['fatal'] ) {
				self::cleanup_dir( $extract_dir );
				$this->redirect_with_error( $redirect, $analysis['fatal'] );
			}
			if ( empty( $analysis['files'] ) ) {
				self::cleanup_dir( $extract_dir );
				$this->redirect_with_error( $redirect, __( 'The ZIP contained no importable files.', 'dantian-policy-management' ) );
			}
			$this->finish_analysis(
				$user_id,
				array(
					'sandbox'      => $extract_dir,
					'archive_name' => $archive_name,
					'session_id'   => $session_id,
				),
				$analysis
			);
			wp_safe_redirect( $redirect );
			exit;
		}

		// The pending upload the job's start claims. It has no files, so the tab
		// shows no preview for it.
		set_transient(
			self::PREVIEW_KEY . $user_id,
			array(
				'analysing'    => true,
				'session_id'   => $session_id,
				'extract_dir'  => $extract_dir,
				'archive_name' => $archive_name,
				'created_at'   => time(),
				'max_files'    => $max_files,
				'entries'      => $preflight['entries'],
				'files'        => array(),
			),
			self::PREVIEW_TTL
		);

		$job = Async_Jobs::start( self::ANALYSE_JOB_TYPE, array(), $user_id );
		if ( $job instanceof \WP_Error ) {
			self::purge_preview( $user_id );
			$this->redirect_with_error( $redirect, $job->get_error_message() );
			return;
		}
		wp_safe_redirect( Async_Jobs::status_url( $job->id ) );
		exit;
	}

	/**
	 * Claim the user's pending upload for the analyse job: check that it is
	 * still there and in a sandbox, and take it with the same delete_transient()
	 * claim as a commit, so an upload is analysed once however many requests try.
	 * Nothing about the upload comes from the request that starts the job.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User who uploaded.
	 * @return array<string,mixed>|\WP_Error The job's arguments.
	 */
	public function claim_upload( int $user_id ): array|\WP_Error {
		$state   = get_transient( self::PREVIEW_KEY . $user_id );
		$sandbox = is_array( $state ) && ! empty( $state['analysing'] ) && ! empty( $state['extract_dir'] ) ? self::sandbox_path( (string) $state['extract_dir'] ) : '';
		$fs      = self::filesystem();
		if ( '' === $sandbox || null === $fs || ! $fs->exists( $sandbox . '/' . self::UPLOAD_ARCHIVE ) ) {
			return new \WP_Error( 'dpma_file_import_expired', __( 'The upload expired. Please upload the ZIP file again.', 'dantian-policy-management' ), array( 'status' => 409 ) );
		}
		if ( ! delete_transient( self::PREVIEW_KEY . $user_id ) ) {
			return new \WP_Error( 'dpma_file_import_claimed', __( 'This upload is already being analysed.', 'dantian-policy-management' ), array( 'status' => 409 ) );
		}

		return array(
			'sandbox'      => $sandbox,
			'archive_name' => (string) ( $state['archive_name'] ?? '' ),
			'session_id'   => (string) ( $state['session_id'] ?? '' ),
			'max_files'    => max( 1, (int) ( $state['max_files'] ?? self::MAX_FILES ) ),
			'entries'      => max( 0, (int) ( $state['entries'] ?? 0 ) ),
		);
	}

	/**
	 * A fresh analysis cursor, or the given one made safe to use.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $raw Stored cursor (may be empty).
	 * @return array{next: int, processed: int, read: int, skipped: int, truncated: bool}
	 */
	public static function analysis_cursor( array $raw = array() ): array {
		return array(
			'next'      => max( 0, (int) ( $raw['next'] ?? 0 ) ),
			'processed' => max( 0, (int) ( $raw['processed'] ?? 0 ) ),
			'read'      => max( 0, (int) ( $raw['read'] ?? 0 ) ),
			'skipped'   => max( 0, (int) ( $raw['skipped'] ?? 0 ) ),
			'truncated' => ! empty( $raw['truncated'] ),
		);
	}

	/**
	 * Analyse the next entries of a stored upload until the deadline (the first
	 * file of a call always runs).
	 *
	 * @since 1.0.0
	 *
	 * @param string              $sandbox   Sandbox holding the archive.
	 * @param int                 $max_files File cap.
	 * @param array<string,mixed> $cursor    Cursor from the previous call (see analysis_cursor()).
	 * @param float               $deadline  Unix time (microtime) to stop starting files at.
	 * @return array{records: array<int, array<string,mixed>>, cursor: array{next: int, processed: int, read: int, skipped: int, truncated: bool}, finished: bool, fatal: string}
	 */
	public function analyse_step( string $sandbox, int $max_files, array $cursor, float $deadline ): array {
		$real   = self::sandbox_path( $sandbox );
		$cursor = self::analysis_cursor( $cursor );
		if ( '' === $real ) {
			return array(
				'records'  => array(),
				'cursor'   => $cursor,
				'finished' => false,
				'fatal'    => __( 'The uploaded files for this import are no longer available. Please upload the ZIP file again.', 'dantian-policy-management' ),
			);
		}
		return $this->analyse_batch( $real . '/' . self::UPLOAD_ARCHIVE, $real . '/', $max_files, $cursor, $deadline );
	}

	/**
	 * The analysis the preview shows, from the records of every entry analysed
	 * (by ZIP index) and the final cursor.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int, array<string,mixed>>                                            $records Records by ZIP index.
	 * @param array{next: int, processed: int, read: int, skipped: int, truncated: bool} $cursor  Final cursor.
	 * @return array{files: array<int, array<string, mixed>>, skipped: array<int, array<string, string>>, skipped_more: int, truncated: bool, fatal: string}
	 */
	public static function assemble_analysis( array $records, array $cursor ): array {
		ksort( $records );
		$out = array(
			'files'        => array(),
			'skipped'      => array(),
			'skipped_more' => 0,
			'truncated'    => ! empty( $cursor['truncated'] ),
			'fatal'        => '',
		);
		foreach ( $records as $record ) {
			if ( isset( $record['file'] ) && is_array( $record['file'] ) ) {
				$out['files'][] = $record['file'];
			} elseif ( isset( $record['skip'] ) && is_array( $record['skip'] ) ) {
				$out['skipped'][] = array(
					'name'   => (string) ( $record['skip']['name'] ?? '' ),
					'reason' => (string) ( $record['skip']['reason'] ?? '' ),
				);
			}
		}
		$out['skipped_more'] = max( 0, (int) $cursor['skipped'] - count( $out['skipped'] ) );
		return $out;
	}

	/**
	 * Keep an analysis as the user's preview (the tab shows it) and remove the
	 * uploaded archive from its sandbox.
	 *
	 * @since 1.0.0
	 *
	 * @param int                 $user_id  Importing user.
	 * @param array<string,mixed> $args     {sandbox, archive_name, session_id}.
	 * @param array<string,mixed> $analysis As assemble_analysis() returns it.
	 * @return void
	 */
	public function finish_analysis( int $user_id, array $args, array $analysis ): void {
		$sandbox = (string) ( $args['sandbox'] ?? '' );
		$fs      = self::filesystem();
		if ( null !== $fs && '' !== $sandbox ) {
			$fs->delete( rtrim( $sandbox, '/' ) . '/' . self::UPLOAD_ARCHIVE );
		}

		set_transient(
			self::PREVIEW_KEY . $user_id,
			array(
				'session_id'   => (string) ( $args['session_id'] ?? '' ),
				'extract_dir'  => $sandbox,
				'archive_name' => (string) ( $args['archive_name'] ?? '' ),
				'created_at'   => time(),
				'files'        => $analysis['files'],
				'skipped'      => $analysis['skipped'],
				'skipped_more' => (int) $analysis['skipped_more'],
				'truncated'    => ! empty( $analysis['truncated'] ),
			),
			self::PREVIEW_TTL
		);
	}

	/**
	 * Delete an analysis sandbox (a stopped analyse job).
	 *
	 * @since 1.0.0
	 *
	 * @param string $sandbox Sandbox directory.
	 * @return void
	 */
	public function discard_sandbox( string $sandbox ): void {
		self::cleanup_dir( $sandbox );
	}

	/**
	 * Handle the commit step — turn analysed files into draft documents.
	 *
	 * With the background commit available (async_commit_enabled()), a commit
	 * submitted without JavaScript starts the same `dpma.file_import_commit`
	 * job the script starts and redirects to its status page. Otherwise (no
	 * Async_Jobs) the commit runs here, synchronously.
	 */
	public function handle_commit(): void {
		check_admin_referer( 'dpma_file_import', '_dpma_import_commit_nonce' );

		if ( ! $this->can_import() ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		$user_id = get_current_user_id();
		$redir   = $this->tab_url();

		if ( self::async_commit_enabled() ) {
			$this->start_commit_job( $user_id, $redir );
			return;
		}

		$state = get_transient( self::PREVIEW_KEY . $user_id );

		if ( ! is_array( $state ) || empty( $state['files'] ) || empty( $state['extract_dir'] ) ) {
			$this->redirect_with_error( $redir, __( 'Preview expired. Please re-upload the ZIP file.', 'dantian-policy-management' ) );
		}

		// The sandbox must still be a real import sandbox (not a vanished or foreign
		// directory) before the commit claims the preview, as claim_preview() requires.
		$sandbox = self::sandbox_path( (string) $state['extract_dir'] );
		if ( '' === $sandbox ) {
			$this->redirect_with_error( $redir, __( 'Preview expired. Please re-upload the ZIP file.', 'dantian-policy-management' ) );
		}

		// Claim the session before doing any work. Two requests that read the same
		// preview (a double click, or a browser retry on a slow commit) would each
		// import every file, and the title check does not stop it: the second copy
		// just gets the "(imported)" suffix. delete_transient() reports whether THIS
		// call removed the row, so exactly one of the requests proceeds.
		if ( ! delete_transient( self::PREVIEW_KEY . $user_id ) ) {
			$this->redirect_with_error( $redir, __( 'This import was already submitted. Reload this tab to see its result.', 'dantian-policy-management' ) );
		}

		// Only files directly in the sandbox are imported (see confine_to_sandbox()).
		$state['files'] = self::confine_to_sandbox( (array) $state['files'], $sandbox );

		$results = $this->create_drafts( $state );

		// Always clean up the temp dir after commit, success or failure.
		self::cleanup_dir( (string) $state['extract_dir'] );

		$this->store_import_result( $user_id, $results );

		wp_safe_redirect( $redir );
		exit;
	}

	/**
	 * Start the background commit for a submit without JavaScript, with the
	 * same arguments and checks as the script's REST start, and redirect to the
	 * job's status page. A commit that cannot start (preview expired or already
	 * claimed, the per-user job limit) returns to the tab with the reason.
	 *
	 * @param int    $user_id User committing.
	 * @param string $redir   File Import tab URL.
	 * @return void
	 */
	private function start_commit_job( int $user_id, string $redir ): void {
		$job = Async_Jobs::start( self::COMMIT_JOB_TYPE, array(), $user_id );
		if ( $job instanceof \WP_Error ) {
			$this->redirect_with_error( $redir, $job->get_error_message() );
			return;
		}
		wp_safe_redirect( Async_Jobs::status_url( $job->id ) );
		exit;
	}

	/**
	 * The job status page of a background commit links on to the File Import
	 * tab: with the import's result once it is complete, back to the tab
	 * otherwise (a stopped import keeps the drafts it made, shown there). The
	 * analyse job's page links on to the preview.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed    $link {url, label}.
	 * @param Jobs\Job $job  The job shown.
	 * @return mixed
	 */
	public function job_return_link( $link, $job ) {
		if ( ! $job instanceof Jobs\Job || ! in_array( $job->type, array( self::COMMIT_JOB_TYPE, self::ANALYSE_JOB_TYPE ), true ) ) {
			return $link;
		}
		$tab = $this->tab_url();
		if ( self::ANALYSE_JOB_TYPE === $job->type ) {
			// A finished analysis is the preview on the tab; a stopped one has nothing to show.
			if ( Jobs\Job::COMPLETE === $job->status && 'preview_ready' === (string) ( $job->result['status'] ?? '' ) ) {
				return array(
					'url'   => $tab,
					'label' => __( 'Review the preview', 'dantian-policy-management' ),
				);
			}
			return array(
				'url'   => $tab,
				'label' => __( 'Back to Import documents from ZIP', 'dantian-policy-management' ),
			);
		}
		$status = (string) ( $job->result['status'] ?? '' );
		if ( Jobs\Job::COMPLETE === $job->status && in_array( $status, array( 'success', 'partial', 'error' ), true ) ) {
			return array(
				'url'   => $tab,
				'label' => __( 'View the import results', 'dantian-policy-management' ),
			);
		}
		return array(
			'url'   => $tab,
			'label' => __( 'Back to Import documents from ZIP', 'dantian-policy-management' ),
		);
	}

	/**
	 * Keep a commit's result for the File Import tab (shown once) and return
	 * its status: 'success', 'partial' or 'error'.
	 *
	 * @since 1.0.0
	 *
	 * @param int                 $user_id User who ran the import.
	 * @param array<string,mixed> $results Result as create_drafts() returns it.
	 * @return string
	 */
	public function store_import_result( int $user_id, array $results ): string {
		set_transient( self::RESULT_KEY . $user_id, $results, 300 );

		$created = (int) ( $results['created_count'] ?? 0 );
		$errors  = (int) ( $results['error_count'] ?? 0 );
		if ( $errors > 0 && $created > 0 ) {
			return 'partial';
		}
		return $errors > 0 ? 'error' : 'success';
	}

	/**
	 * Remove a commit's stored result for a user (the counterpart of
	 * store_import_result()).
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User who ran the import.
	 * @return void
	 */
	public function discard_import_result( int $user_id ): void {
		delete_transient( self::RESULT_KEY . $user_id );
	}

	/**
	 * Claim the user's preview for a background commit: check it, list its
	 * files in a manifest inside its sandbox, and take it with the same
	 * delete_transient() claim as handle_commit(), so a preview is committed
	 * once however many requests try.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User committing.
	 * @return array<string,mixed>|\WP_Error The job's arguments.
	 */
	public function claim_preview( int $user_id ): array|\WP_Error {
		$state = get_transient( self::PREVIEW_KEY . $user_id );
		if ( ! is_array( $state ) || empty( $state['files'] ) || empty( $state['extract_dir'] ) ) {
			return new \WP_Error( 'dpma_file_import_expired', __( 'Preview expired. Please re-upload the ZIP file.', 'dantian-policy-management' ), array( 'status' => 409 ) );
		}

		$sandbox = self::sandbox_path( (string) $state['extract_dir'] );
		if ( '' === $sandbox ) {
			return new \WP_Error( 'dpma_file_import_expired', __( 'Preview expired. Please re-upload the ZIP file.', 'dantian-policy-management' ), array( 'status' => 409 ) );
		}

		$files = array();
		foreach ( self::confine_to_sandbox( (array) $state['files'], $sandbox ) as $file ) {
			$path = (string) $file['path'];
			// A file that is not directly in this preview's sandbox has no path left
			// and becomes the "missing at commit time" row, as in create_drafts().
			$files[] = array(
				'name'     => '' === $path ? '' : basename( $path ),
				'original' => isset( $file['original'] ) ? (string) $file['original'] : '',
				'ext'      => isset( $file['ext'] ) ? (string) $file['ext'] : '',
				'method'   => isset( $file['method'] ) ? (string) $file['method'] : '',
			);
		}

		$manifest = array(
			'v'          => 1,
			'session_id' => isset( $state['session_id'] ) ? (string) $state['session_id'] : $this->generate_session_id(),
			'files'      => $files,
		);
		if ( ! Private_Storage::put_private( $sandbox . '/' . self::JOB_MANIFEST, (string) wp_json_encode( $manifest ) ) ) {
			return new \WP_Error( 'dpma_file_import_storage', __( 'Could not prepare temporary import folder.', 'dantian-policy-management' ), array( 'status' => 500 ) );
		}

		if ( ! delete_transient( self::PREVIEW_KEY . $user_id ) ) {
			return new \WP_Error( 'dpma_file_import_claimed', __( 'This import was already submitted. Reload this tab to see its result.', 'dantian-policy-management' ), array( 'status' => 409 ) );
		}

		return array(
			'sandbox'    => $sandbox,
			'session_id' => $manifest['session_id'],
			'files'      => count( $files ),
		);
	}

	/**
	 * Move a claimed preview sandbox to $destination (inside the commit job's
	 * private work directory). The sandbox must be a directory inside an import
	 * sandbox base, never the base itself.
	 *
	 * @since 1.0.0
	 *
	 * @param string $sandbox     Sandbox path from the job's arguments.
	 * @param string $destination Absolute destination directory (must not exist).
	 * @return bool
	 */
	public static function adopt_sandbox( string $sandbox, string $destination ): bool {
		$real = self::sandbox_path( $sandbox );
		$fs   = self::filesystem();
		if ( '' === $real || '' === $destination || null === $fs || file_exists( $destination ) ) {
			return false;
		}
		if ( $fs->move( $real, $destination ) ) {
			return true;
		}

		// A rename can fail across mounts; copy the tree, then drop the source.
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( ! wp_mkdir_p( $destination ) || true !== copy_dir( $real, $destination ) ) {
			return false;
		}
		// $real is a proven sandbox directory (sandbox_path()), never a base.
		$fs->delete( $real, true );
		return true;
	}

	/**
	 * Confine a preview's files to its sandbox: a file that is not directly in
	 * the sandbox directory loses its path, so the commit reports it as missing
	 * instead of reading it.
	 *
	 * The preview state is a server transient, but the commit still must not
	 * trust a path it holds: the rule is applied where the state enters the
	 * commit (handle_commit() and claim_preview()), not inside create_drafts(),
	 * which the background job also calls with paths it rebuilt from the sandbox.
	 *
	 * @param array<int,mixed> $files   Preview file records (each with a `path`).
	 * @param string           $sandbox Real path of the preview's sandbox.
	 * @return array<int,array<string,mixed>> The records, each with a string `path` ('' when refused).
	 */
	private static function confine_to_sandbox( array $files, string $sandbox ): array {
		$confined = array();
		foreach ( $files as $file ) {
			$file = is_array( $file ) ? $file : array();
			$path = isset( $file['path'] ) ? (string) $file['path'] : '';
			$dir  = '' === $path ? false : realpath( dirname( $path ) );

			$file['path'] = ( false !== $dir && $dir === $sandbox ) ? $path : '';
			$confined[]   = $file;
		}
		return $confined;
	}

	/**
	 * Real path of a preview sandbox inside one of the import sandbox bases
	 * (never a base itself), or '' when it is anything else.
	 *
	 * @param string $dir Sandbox directory.
	 * @return string
	 */
	private static function sandbox_path( string $dir ): string {
		$real = '' === $dir ? false : realpath( $dir );
		if ( false === $real || ! is_dir( $real ) ) {
			return '';
		}
		foreach ( self::sandbox_bases() as $base_r ) {
			if ( $real !== $base_r && self::is_path_within( $real, $base_r ) ) {
				return $real;
			}
		}
		return '';
	}

	/**
	 * The commit manifest in a directory of imported files, or null when it is
	 * missing or malformed.
	 *
	 * @since 1.0.0
	 *
	 * @param string $dir Directory holding the files (trailing slash).
	 * @return array{session_id: string, files: array<int, array{name: string, original: string, ext: string, method: string}>}|null
	 */
	public function import_manifest( string $dir ): ?array {
		$fs   = self::filesystem();
		$file = $dir . self::JOB_MANIFEST;
		if ( null === $fs || ! $fs->exists( $file ) ) {
			return null;
		}
		$data = json_decode( (string) $fs->get_contents( $file ), true );
		if ( ! is_array( $data ) || 1 !== ( $data['v'] ?? null ) || ! isset( $data['session_id'], $data['files'] ) || ! is_array( $data['files'] ) ) {
			return null;
		}

		$files = array();
		foreach ( $data['files'] as $file_row ) {
			$file_row = is_array( $file_row ) ? $file_row : array();
			$name     = (string) ( $file_row['name'] ?? '' );
			$files[]  = array(
				// A bare file name only: the manifest never names another directory.
				'name'     => basename( $name ) === $name && '.' !== $name && '..' !== $name ? $name : '',
				'original' => (string) ( $file_row['original'] ?? '' ),
				'ext'      => (string) ( $file_row['ext'] ?? '' ),
				'method'   => (string) ( $file_row['method'] ?? '' ),
			);
		}

		return array(
			'session_id' => (string) $data['session_id'],
			'files'      => $files,
		);
	}

	/**
	 * Create drafts for a batch of a commit job's files.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $state {session_id, files, deadline?} — see create_drafts().
	 * @return array{total: int, created_count: int, error_count: int, rows: array<int, array<string, string>>, session_id: string}
	 */
	public function import_files( array $state ): array {
		return $this->create_drafts( $state );
	}

	/**
	 * The drafts a commit job already created, by origin, in one query.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $origins "{job id}:{unit}" values.
	 * @return array<string,int> Origin => post ID.
	 */
	public static function drafts_by_origin( array $origins ): array {
		$origins = array_values( array_unique( array_filter( array_map( 'strval', $origins ) ) ) );
		if ( array() === $origins ) {
			return array();
		}

		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed meta_key lookup per job step (the step's crash-replay check), which must see rows written moments ago, so it is not cached; WP_Query would run the plugin's own pre_get_posts visibility filters over it.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT post_id, meta_value FROM %i WHERE meta_key = %s AND meta_value IN (' . implode( ', ', array_fill( 0, count( $origins ), '%s' ) ) . ')',
				array_merge( array( $wpdb->postmeta, self::JOB_ORIGIN_META ), $origins )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (string) $row['meta_value'] ] = (int) $row['post_id'];
		}
		return $out;
	}

	/**
	 * The result row of a draft an earlier run of a job step already created.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $post_id  Draft.
	 * @param string $original Original file name.
	 * @return array<string,string>
	 */
	public function existing_draft_row( int $post_id, string $original ): array {
		return array(
			'name'    => $original,
			'status'  => 'created',
			'note'    => $this->method_label( (string) get_post_meta( $post_id, '_dpma_import_extraction_method', true ) ),
			'post_id' => (string) $post_id,
		);
	}

	/**
	 * Handle cancel — discard preview state and temp files.
	 */
	public function handle_cancel(): void {
		check_admin_referer( 'dpma_file_import', '_dpma_import_cancel_nonce' );

		if ( ! $this->can_import() ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		$user_id = get_current_user_id();
		self::purge_preview( $user_id );

		Redirect_Notice::queue( 'dpma-tools', 'file_import_cancelled' );
		wp_safe_redirect( $this->tab_url() );
		exit;
	}

	/**
	 * Render a persistent oversight notice on every document edit screen for
	 * drafts created via the file importer until the operator confirms review.
	 *
	 * The notice surfaces the original filename and extraction method so the
	 * editor can judge how much of the draft body to trust. Dismissing the
	 * notice unsets `_dpma_import_session` and `_dpma_import_extraction_method` —
	 * the draft otherwise behaves like any other.
	 */
	public function render_imported_draft_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base ) {
			return;
		}

		$cpt = Content_Keys::document();
		if ( $screen->post_type !== $cpt ) {
			return;
		}

		$post_id = Request::get_id( 'post' );
		if ( $post_id <= 0 ) {
			return;
		}

		$session = (string) get_post_meta( $post_id, '_dpma_import_session', true );
		if ( '' === $session ) {
			return;
		}

		$filename = (string) get_post_meta( $post_id, '_dpma_imported_filename', true );
		$method   = (string) get_post_meta( $post_id, '_dpma_import_extraction_method', true );
		$method_label = '' !== $method ? $this->method_label( $method ) : '';

		$clear_url = wp_nonce_url(
			add_query_arg(
				array(
					'action'  => 'dpma_file_import_clear_review',
					'post_id' => $post_id,
				),
				admin_url( 'admin-post.php' )
			),
			'dpma_file_import_clear_review_' . $post_id
		);

		echo '<div class="notice notice-warning"><p>';
		echo '<strong>' . esc_html__( 'Imported draft — review required.', 'dantian-policy-management' ) . '</strong> ';
		esc_html_e( 'This document was created automatically by Tools → Import documents from ZIP. Verify the heading hierarchy, body content, governance metadata (owner, audience, effective date) and confidentiality before publishing.', 'dantian-policy-management' );
		echo '<br><small>';
		if ( '' !== $filename ) {
			printf(
				/* translators: 1: original filename, 2: extraction method label */
				esc_html__( 'Source: %1$s · Extraction: %2$s', 'dantian-policy-management' ),
				esc_html( $filename ),
				esc_html( $method_label )
			);
		}
		echo '</small> &nbsp; ';
		echo '<a href="' . esc_url( $clear_url ) . '" class="button button-small">' . esc_html__( 'Mark reviewed', 'dantian-policy-management' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * Register the "Source PDF" box on the edit screen of a draft that has a
	 * privately stored PDF (`add_meta_boxes`).
	 *
	 * The file's only other route is a link in the draft body, which an editor
	 * can remove. Access is therefore tied to the stored file, not to the body or to
	 * the review notice (which "Mark reviewed" removes).
	 *
	 * @since 1.0.0
	 *
	 * @param string        $post_type Post type of the screen.
	 * @param \WP_Post|null $post      Post being edited.
	 * @return void
	 */
	public function register_source_pdf_box( $post_type, $post = null ): void {
		if ( ! $post instanceof \WP_Post || (string) $post_type !== Content_Keys::document() ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) || '' === self::imported_pdf_path( (int) $post->ID ) ) {
			return;
		}

		add_meta_box(
			'dpma-imported-source-pdf',
			__( 'Source PDF', 'dantian-policy-management' ),
			array( $this, 'render_source_pdf_box' ),
			(string) $post_type,
			'side',
			'default'
		);
	}

	/**
	 * Render the "Source PDF" box: the permission-checked download of the
	 * original file.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post $post Post being edited.
	 * @return void
	 */
	public function render_source_pdf_box( $post ): void {
		$post_id  = (int) $post->ID;
		$filename = (string) get_post_meta( $post_id, '_dpma_imported_filename', true );
		$label    = '' !== $filename
			? sprintf(
				/* translators: %s: the imported PDF's original file name. */
				__( 'Download the original PDF (%s)', 'dantian-policy-management' ),
				wp_strip_all_tags( $filename )
			)
			: __( 'Download the original PDF', 'dantian-policy-management' );

		echo '<p><a href="' . esc_url( self::pdf_download_url( $post_id ) ) . '">' . esc_html( $label ) . '</a></p>';
		echo '<p class="description">' . esc_html__( 'Stored privately. Only people who can edit this document can download it.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Clear the import-tracking meta on a draft once the operator confirms review.
	 *
	 * @return void
	 */
	public function handle_clear_review(): void {
		// The ID only names the nonce action checked on the next line.
		$post_id = Request::get_id( 'post_id' );
		check_admin_referer( 'dpma_file_import_clear_review_' . $post_id );

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			Refusal::deny( __( 'You do not have permission to edit this document.', 'dantian-policy-management' ) );
		}

		delete_post_meta( $post_id, '_dpma_import_session' );
		delete_post_meta( $post_id, '_dpma_import_extraction_method' );
		// Keep `_dpma_imported_filename` and the imported PDF's location — they're useful audit trail and don't drive the notice.

		$redirect = get_edit_post_link( $post_id, 'url' );
		if ( ! is_string( $redirect ) || '' === $redirect ) {
			$redirect = admin_url( 'edit.php?post_type=' . Content_Keys::document() );
		}
		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Discard preview transient + extracted dir for a user.
	 *
	 * @param int $user_id User ID.
	 * @return bool Whether a preview transient was deleted.
	 */
	private static function purge_preview( int $user_id ): bool {
		$state = get_transient( self::PREVIEW_KEY . $user_id );
		if ( is_array( $state ) && ! empty( $state['extract_dir'] ) ) {
			self::cleanup_dir( (string) $state['extract_dir'] );
		}
		return delete_transient( self::PREVIEW_KEY . $user_id );
	}

	/**
	 * Erase a person's file import session (Privacy_Registry store
	 * `file_import_session`): the preview with its extracted upload, the
	 * import result and the one-time error, all keyed by their user ID.
	 *
	 * An import already claimed by a background job is not here: its preview
	 * was deleted when the job took it, and the job and its folder go with the
	 * async_jobs and async_job_files erasers, which run first.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id The person's user ID.
	 * @return int Number of entries deleted.
	 */
	public static function erase_user_session( int $user_id ): int {
		if ( $user_id <= 0 ) {
			return 0;
		}
		$count = self::purge_preview( $user_id ) ? 1 : 0;
		foreach ( array( self::RESULT_KEY, self::ERROR_KEY ) as $prefix ) {
			if ( delete_transient( $prefix . $user_id ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * Whether the current user may run the importer.
	 *
	 * The tool capability alone is not enough: the importer creates posts of the
	 * document type and stores uploaded files (for a PDF it cannot read, the
	 * original is kept with the draft). A site
	 * that grants `dpma_manage_settings` to a settings-manager role without document
	 * authoring rights would otherwise hand that role up to 500 drafts per run. The
	 * object capabilities are read from the post type, so a remapped type is honoured;
	 * a type that is not registered fails closed.
	 *
	 * @return bool
	 */
	private function can_import(): bool {
		return self::import_rights( 'current_user_can' );
	}

	/**
	 * Whether a given user may run the importer — can_import() for a user other
	 * than the current one (a background commit re-checks its owner).
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id User.
	 * @return bool
	 */
	public static function user_can_import( int $user_id ): bool {
		return $user_id > 0 && self::import_rights( static fn( string $cap ): bool => user_can( $user_id, $cap ) );
	}

	/**
	 * The importer's capability test, against a capability checker.
	 *
	 * @param callable(string):bool $can Capability checker.
	 * @return bool
	 */
	private static function import_rights( callable $can ): bool {
		if ( ! $can( 'dpma_manage_settings' ) || ! $can( 'upload_files' ) ) {
			return false;
		}

		$type = get_post_type_object( Content_Keys::document() );

		return is_object( $type ) && isset( $type->cap->create_posts ) && $can( (string) $type->cap->create_posts );
	}

	/**
	 * Build the URL to the File Import tab.
	 *
	 * The tab is lazy, so the URL names it (`tab=file-import`): that is what makes the
	 * Tools page build its panel. The fragment keeps the panel in view.
	 *
	 * @return string
	 */
	private function tab_url(): string {
		return admin_url( 'admin.php?page=dpma-tools&tab=file-import' ) . '#dpma-tab-panel-file-import';
	}

	/**
	 * Redirect with an error notice attached.
	 *
	 * The message is stored for the current user and shown once by
	 * {@see maybe_render_tab()}; nothing about it travels in the URL.
	 *
	 * @param string $url     Redirect URL.
	 * @param string $message Translated error message.
	 */
	private function redirect_with_error( string $url, string $message ): void {
		set_transient( self::ERROR_KEY . get_current_user_id(), $message, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Create the temporary extraction directory.
	 *
	 * Sandbox lives in Private_Storage's `import-tmp` folder, outside the web root
	 * wherever a safe place exists, and inherits that folder's mode.
	 *
	 * @return string Absolute path with trailing slash, or empty on failure.
	 */
	private function prepare_extract_dir(): string {
		// C-1: Private_Storage::dir() creates the base and writes the
		// index.php/index.html/.htaccess defence-in-depth guard files. The real
		// protection is the unguessable per-import subdirectory name below —
		// direct-URL access is not relied upon (the base is never served).
		$base = Private_Storage::dir( 'import-tmp' );
		if ( '' === $base ) {
			return '';
		}

		$dir = $base . Private_Storage::token() . '/';
		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}

		return $dir;
	}

	/**
	 * Initialise WP_Filesystem and return success.
	 *
	 * @return bool
	 */
	private static function ensure_filesystem(): bool {
		global $wp_filesystem;
		if ( $wp_filesystem ) {
			return true;
		}
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return WP_Filesystem();
	}

	/**
	 * Recursively delete a directory.
	 *
	 * @param string $dir Absolute directory path.
	 */
	private static function cleanup_dir( string $dir ): void {
		if ( '' === $dir ) {
			return;
		}
		// Hard guardrail: only allow cleanup inside a sandbox base.
		// Prefix match must include a trailing slash, otherwise a sibling
		// directory named with the same prefix (e.g. import-tmp-evil/)
		// would satisfy a naive strpos===0 check and be deleted. See
		// LEARNING-LOG S1-6 for the historical bug class.
		$real = realpath( $dir );
		if ( false === $real ) {
			return;
		}
		$contained = false;
		foreach ( self::sandbox_bases() as $base_r ) {
			if ( $real !== $base_r && self::is_path_within( $real, $base_r ) ) {
				$contained = true;
				break;
			}
		}
		if ( ! $contained ) {
			return;
		}

		if ( ! self::ensure_filesystem() ) {
			return;
		}
		global $wp_filesystem;
		$wp_filesystem->delete( $dir, true );
	}

	/**
	 * Real paths of every directory an import sandbox may live in.
	 *
	 * The current base, plus the `import-tmp/` under uploads while the base is
	 * outside the web root: a preview started before the move holds its sandbox's
	 * absolute path in a 15-minute transient, so it can still be claimed, and the
	 * daily sweep empties it.
	 *
	 * @return string[] Existing bases (realpath, no trailing separator).
	 */
	private static function sandbox_bases(): array {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return array();
		}
		$root    = Private_Storage::base_dir();
		$current = Private_Storage::path_for( 'import-tmp' );

		return array_values(
			array_unique(
				array_filter(
					array(
						'' === $current ? false : realpath( $current ),
						'' === $root ? false : realpath( $root . 'import-tmp' ),
					)
				)
			)
		);
	}

	/**
	 * Garbage-collect orphaned import sandboxes (cron: dpma_import_job_gc).
	 *
	 * The per-import sandbox in Private_Storage's `import-tmp` folder (or, until
	 * drained, its old place under uploads) is normally removed
	 * inline by cleanup_dir() after commit/cancel. A fatal or timeout between
	 * extraction and that call orphans the directory permanently. This daily
	 * sweep deletes any sandbox subdirectory whose mtime is older than the TTL
	 * (default 24h; filter dpma_import_tmp_ttl_seconds) — or, for a sandbox no
	 * commit ever claimed (no JOB_MANIFEST), older than the preview window plus an
	 * hour — leaves index.html, and
	 * confines every delete to the sandbox base via realpath + is_path_within
	 * (the same guard cleanup_dir() uses).
	 *
	 * @return void
	 */
	public static function gc_stale_extract_dirs(): void {
		// A site can reach the outside rung after its layout step ran, and the root
		// can change after that (a new DPMA_PRIVATE_DIR).
		Private_Storage::move_uploads_imports( self::GC_MOVE_BATCH );
		Private_Storage::move_prior_imports( self::GC_MOVE_BATCH );

		$bases = self::sandbox_bases();
		if ( array() === $bases ) {
			return;
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! WP_Filesystem() ) {
			return;
		}
		global $wp_filesystem;

		$ttl    = (int) apply_filters( 'dpma_import_tmp_ttl_seconds', DAY_IN_SECONDS );
		$cutoff = time() - max( HOUR_IN_SECONDS, $ttl );
		// A sandbox with no commit manifest was never claimed by a commit: once its
		// 15-minute preview has expired nothing can reach it, so it goes sooner (the
		// preview window plus an hour of margin for a slow analysis). A claimed
		// sandbox keeps the full TTL so a running commit job is never swept.
		$unclaimed_cutoff = max( $cutoff, time() - ( self::PREVIEW_TTL + HOUR_IN_SECONDS ) );

		foreach ( $bases as $base_r ) {
			$entries = $wp_filesystem->dirlist( $base_r );
			if ( ! is_array( $entries ) ) {
				continue;
			}

			foreach ( $entries as $name => $meta ) {
				if ( ! is_array( $meta ) || ! isset( $meta['type'] ) || 'd' !== $meta['type'] ) {
					continue; // Only sweep sandbox directories; leave index.html.
				}
				$dir  = trailingslashit( $base_r ) . $name;
				$real = realpath( $dir );
				if ( false === $real || $real === $base_r || ! self::is_path_within( $real, $base_r ) ) {
					continue;
				}
				$mtime = isset( $meta['lastmodunix'] ) ? (int) $meta['lastmodunix'] : (int) $wp_filesystem->mtime( $dir );
				if ( $mtime <= 0 || $mtime >= $unclaimed_cutoff ) {
					continue;
				}
				if ( $mtime < $cutoff || ! $wp_filesystem->exists( trailingslashit( $dir ) . self::JOB_MANIFEST ) ) {
					$wp_filesystem->delete( $dir, true );
				}
			}
		}
	}

	/**
	 * Cheap refusals on a ZIP before any entry is read: the extension, the
	 * archive opening, the entry-count ceiling and the sizes it DECLARES.
	 *
	 * @param string $zip_path  Absolute path to the ZIP.
	 * @param int    $max_files Hard file count cap.
	 * @return array{fatal: string, entries: int}
	 */
	private function zip_preflight( string $zip_path, int $max_files ): array {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return array(
				'fatal'   => __( 'ZipArchive PHP extension is not available on this server.', 'dantian-policy-management' ),
				'entries' => 0,
			);
		}

		$zip    = new \ZipArchive();
		$opened = $zip->open( $zip_path );
		if ( true !== $opened ) {
			return array(
				'fatal'   => __( 'Could not read the ZIP archive.', 'dantian-policy-management' ),
				'entries' => 0,
			);
		}

		$count = $zip->numFiles;

		// The file cap bounds what is imported; this bounds what is walked and
		// reported on. An archive of hundreds of thousands of empty entries is
		// refused before any of them is read.
		if ( $count > max( 10 * $max_files, self::MIN_ENTRY_CEILING ) ) {
			$zip->close();
			return array(
				'fatal'   => __( 'The ZIP holds too many entries. Split it into smaller archives.', 'dantian-policy-management' ),
				'entries' => $count,
			);
		}

		// A cheap early refusal on the sizes the archive DECLARES. Those are the
		// uploader's claim, so the entry loop enforces the same limits on the
		// bytes actually read.
		$total_uncompressed = 0;
		for ( $i = 0; $i < $count; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! is_array( $stat ) ) {
				continue;
			}
			$total_uncompressed += isset( $stat['size'] ) ? (int) $stat['size'] : 0;
			if ( $total_uncompressed > self::MAX_TOTAL_BYTES ) {
				$zip->close();
				return array(
					'fatal'   => __( 'ZIP exceeds the maximum total uncompressed size (200 MB).', 'dantian-policy-management' ),
					'entries' => $count,
				);
			}
		}

		$zip->close();
		return array(
			'fatal'   => '',
			'entries' => $count,
		);
	}

	/**
	 * Analyse a ZIP archive in one go — extract members, route by type, count words.
	 *
	 * The whole dry run, for a server where the analyse job type is not
	 * registered; the job runs the same analyse_batch() in bounded steps.
	 * Returns an array of file descriptors plus skipped entries. Does NOT
	 * create posts — that happens in {@see create_drafts()}.
	 *
	 * The archive is preflighted here unless the caller already did it for the
	 * same archive and cap and passes that result (F-S38-04), so a request runs
	 * zip_preflight() once.
	 *
	 * @param string                                  $zip_path    Absolute path to uploaded ZIP.
	 * @param string                                  $extract_dir Pre-prepared destination dir.
	 * @param int                                     $max_files   Hard file count cap.
	 * @param array{fatal: string, entries: int}|null $preflight   zip_preflight() of this archive and cap, when the caller has it.
	 * @return array{files: array<int, array<string, mixed>>, skipped: array<int, array<string, string>>, skipped_more: int, truncated: bool, fatal: string}
	 */
	private function analyse_zip( string $zip_path, string $extract_dir, int $max_files, ?array $preflight = null ): array {
		$out       = self::assemble_analysis( array(), self::analysis_cursor() );
		$preflight = $preflight ?? $this->zip_preflight( $zip_path, $max_files );
		if ( '' !== $preflight['fatal'] ) {
			$out['fatal'] = $preflight['fatal'];
			return $out;
		}

		$cursor  = self::analysis_cursor();
		$records = array();
		do {
			$batch   = $this->analyse_batch( $zip_path, $extract_dir, $max_files, $cursor, INF );
			$cursor  = $batch['cursor'];
			$records = $records + $batch['records'];
			if ( '' !== $batch['fatal'] ) {
				$out['fatal'] = $batch['fatal'];
				return $out;
			}
		} while ( ! $batch['finished'] );

		return self::assemble_analysis( $records, $cursor );
	}

	/**
	 * Extract and inspect the entries of a ZIP from the cursor on, until the
	 * archive ends, the file cap is hit or the deadline passes. The first file
	 * of a call always runs, so a call always makes progress; entries that cost
	 * nothing (directories, dotfiles, disallowed types) never stop it.
	 *
	 * A record is kept for every analysed file and for the first
	 * MAX_LISTED_SKIPPED skipped entries; later skips are only counted in the
	 * cursor, so what a job persists stays bounded.
	 *
	 * @param string                                                                     $zip_path    Absolute path to the ZIP.
	 * @param string                                                                     $extract_dir Destination dir (trailing slash).
	 * @param int                                                                        $max_files   Hard file count cap.
	 * @param array{next: int, processed: int, read: int, skipped: int, truncated: bool} $cursor      Where the previous call stopped.
	 * @param float                                                                      $deadline    microtime() after which no further file is started.
	 * @return array{records: array<int, array<string,mixed>>, cursor: array{next: int, processed: int, read: int, skipped: int, truncated: bool}, finished: bool, fatal: string}
	 */
	private function analyse_batch( string $zip_path, string $extract_dir, int $max_files, array $cursor, float $deadline ): array {
		$out = array(
			'records'  => array(),
			'cursor'   => $cursor,
			'finished' => false,
			'fatal'    => '',
		);

		if ( ! class_exists( 'ZipArchive' ) ) {
			$out['fatal'] = __( 'ZipArchive PHP extension is not available on this server.', 'dantian-policy-management' );
			return $out;
		}

		$zip    = new \ZipArchive();
		$opened = $zip->open( $zip_path );
		if ( true !== $opened ) {
			$out['fatal'] = __( 'Could not read the ZIP archive.', 'dantian-policy-management' );
			return $out;
		}

		$total_read = $cursor['read'];
		$processed  = $cursor['processed'];
		$skipped    = $cursor['skipped'];
		$truncated  = $cursor['truncated'];
		$count      = $zip->numFiles;
		$started    = 0;

		// A skipped entry: listed (as a record) up to MAX_LISTED_SKIPPED, then only counted.
		$skip = static function ( int $index, string $name, string $reason ) use ( &$out, &$skipped ): void {
			if ( $skipped < self::MAX_LISTED_SKIPPED ) {
				$out['records'][ $index ] = array(
					'skip' => array(
						'name'   => $name,
						'reason' => $reason,
					),
				);
			}
			++$skipped;
		};

		for ( $i = $cursor['next']; $i < $count; $i++ ) {
			$stat = $zip->statIndex( $i );
			if ( ! is_array( $stat ) || empty( $stat['name'] ) ) {
				continue;
			}

			$entry_name = (string) $stat['name'];

			// Skip directory entries.
			if ( '/' === substr( $entry_name, -1 ) ) {
				continue;
			}

			// Skip macOS resource forks and dotfiles.
			$basename = basename( $entry_name );
			if ( '' === $basename || '.' === $basename[0] || str_starts_with( $entry_name, '__MACOSX/' ) ) {
				continue;
			}

			$ext = strtolower( pathinfo( $basename, PATHINFO_EXTENSION ) );
			if ( ! in_array( $ext, self::ALLOWED_EXTENSIONS, true ) ) {
				$skip( $i, $basename, __( 'Disallowed file type — only PDF, DOCX, TXT, MD are imported.', 'dantian-policy-management' ) );
				continue;
			}

			if ( isset( $stat['size'] ) && (int) $stat['size'] > self::MAX_FILE_BYTES ) {
				$skip( $i, $basename, __( 'File exceeds 10 MB limit.', 'dantian-policy-management' ) );
				continue;
			}

			if ( $processed >= $max_files ) {
				$truncated = true;
				break;
			}

			// Out of time: leave this file for the next call. Never before the
			// first file, so every call makes progress.
			if ( $started > 0 && microtime( true ) >= $deadline ) {
				break;
			}
			++$processed;
			++$started;

			// Path-traversal guard: extract individual entry to a safe filename inside our dir.
			$safe_name   = wp_unique_filename( $extract_dir, sanitize_file_name( $basename ) );
			$target_path = $extract_dir . $safe_name;

			// Read the entry into memory, capped at one byte past its DECLARED size
			// (already refused above the per-file cap), so an entry whose header
			// understates its size is refused instead of silently truncated, and a
			// small entry does not reserve the whole cap: getFromIndex() allocates
			// its length argument before it reads (see read_docx_part()). The
			// declared size is the uploader's claim; the read length is the defence.
			// The bytes are then written via WP_Filesystem.
			$declared = (int) ( $stat['size'] ?? self::MAX_FILE_BYTES );
			$contents = $zip->getFromIndex( $i, $declared + 1 );
			if ( false === $contents || strlen( $contents ) > $declared ) {
				$skip( $i, $basename, __( 'Could not read entry from ZIP.', 'dantian-policy-management' ) );
				continue;
			}

			if ( strlen( $contents ) > self::MAX_FILE_BYTES ) {
				$skip( $i, $basename, __( 'File exceeds 10 MB limit.', 'dantian-policy-management' ) );
				continue;
			}

			// The archive-wide cap on what was actually inflated, checked before the
			// entry reaches the disk: 500 entries of up to 10 MB each must not add up
			// past it however small their headers claim to be.
			$total_read += strlen( $contents );
			if ( $total_read > self::MAX_TOTAL_BYTES ) {
				$zip->close();
				$out['fatal'] = __( 'ZIP exceeds the maximum total uncompressed size (200 MB).', 'dantian-policy-management' );
				return $out;
			}

			if ( self::ensure_filesystem() ) {
				// The extracted file is the document's text: it is written at the private
				// file mode from the start (OOS-11, CR-F-04) — never at the site's mode and
				// chmodded after — and a write that cannot be put in place leaves no file.
				if ( ! Private_Storage::put_private( $target_path, $contents ) ) {
					// A failed write is not a containment failure: say what happened.
					$skip( $i, $basename, __( 'Could not write the extracted file.', 'dantian-policy-management' ) );
					continue;
				}
				// The bytes are on disk: release them before the parse below.
				unset( $contents );
			} else {
				$skip( $i, $basename, __( 'Filesystem unavailable for write.', 'dantian-policy-management' ) );
				continue;
			}

			// Containment check: realpath must fall inside extract_dir.
			// Use trailing-slash-aware prefix match so a sibling dir like
			// `<extract_dir>-evil/` cannot satisfy a naive strpos===0
			// check. See LEARNING-LOG S1-6.
			$real_target = realpath( $target_path );
			$real_dir    = realpath( $extract_dir );
			if ( false === $real_target || false === $real_dir || ! self::is_path_within( $real_target, $real_dir ) ) {
				if ( $real_target && file_exists( $real_target ) ) {
					global $wp_filesystem;
					$wp_filesystem->delete( $real_target );
				}
				$skip( $i, $basename, __( 'Path traversal blocked.', 'dantian-policy-management' ) );
				continue;
			}

			$out['records'][ $i ] = array( 'file' => $this->detect_and_count( $real_target, $basename, $ext, true ) );
		}

		$zip->close();

		$out['cursor']   = array(
			'next'      => $i,
			'processed' => $processed,
			'read'      => $total_read,
			'skipped'   => $skipped,
			'truncated' => $truncated,
		);
		$out['finished'] = $truncated || $i >= $count;
		return $out;
	}

	/**
	 * Inspect a single extracted file: detect parser, count words, surface issues.
	 *
	 * Creates no posts or attachments. With $write_sidecar, keeps what the
	 * commit needs from this one extraction — the file's post_content form and
	 * its effective method — in a sidecar next to the file (PF-F27-1), so the
	 * commit does not extract the file again.
	 *
	 * @param string $path          Absolute path to extracted file.
	 * @param string $original      Original entry name from the ZIP (for display).
	 * @param string $ext           Lowercased extension.
	 * @param bool   $write_sidecar Whether to write the commit sidecar.
	 * @return array<string, mixed>
	 */
	private function detect_and_count( string $path, string $original, string $ext, bool $write_sidecar = false ): array {
		$descriptor = array(
			'path'       => $path,
			'original'   => $original,
			'ext'        => $ext,
			'method'     => '',
			'words'      => 0,
			'note'       => '',
			'confidence' => 'low',
		);

		if ( in_array( $ext, array( 'docx', 'pdf', 'txt', 'md' ), true ) ) {
			$extracted = $this->extract_text_for( $path, $ext );
			$text      = $extracted['text'];

			// The facade names plain-text files by extension; the import UI and
			// the draft meta use 'text' / 'markdown'.
			$method_names         = array(
				'txt' => 'text',
				'md'  => 'markdown',
			);
			$descriptor['method'] = $method_names[ $extracted['method'] ] ?? $extracted['method'];
			$descriptor['words']  = $this->count_words( $text );
			$descriptor['note']   = $extracted['note'];
			if ( 'docx' === $ext && '' === $text ) {
				$descriptor['note'] = __( 'No text extracted — review manually.', 'dantian-policy-management' );
			}

			if ( $write_sidecar ) {
				// The commit's form of the content: a PDF's text wrapped in
				// paragraphs (none when it falls back to the stored original), the
				// other types' HTML as the facade read it.
				$html = 'pdf' === $ext
					? ( 'media_attachment' === $extracted['method'] ? '' : $this->wrap_paragraphs( $text ) )
					: $this->last_commit_html;
				$this->write_sidecar( $path, (string) $descriptor['method'], $html );
			}
		}

		$descriptor['confidence'] = $this->score_confidence( $descriptor['method'], $descriptor['words'] );

		// Two-column layout downgrade: the native PDF parser outputs columns
		// line by line, interleaving unrelated sentences. The text passes the
		// fragmentation gate but is structurally scrambled, so the dry-run badge
		// drops to 'low' and the note tells the operator to review the content.
		if (
			isset( $text )
			&& 'pdf_native' === $descriptor['method']
			&& $this->pdf_text_looks_column_layout( $text )
		) {
			$descriptor['confidence'] = 'low';
			$layout_note              = __( 'Possible two-column layout — sentences may be interleaved. Review content.', 'dantian-policy-management' );
			$descriptor['note']       = '' === $descriptor['note'] ? $layout_note : $descriptor['note'] . ' ' . $layout_note;
		}

		return $descriptor;
	}

	/**
	 * Derive a confidence level from extraction method and word count.
	 *
	 * Values: 'good' | 'ok' | 'low' | 'fallback'
	 *
	 * - good    : DOCX/text with content
	 * - ok      : the native PDF parser with >= PDF_MIN_WORDS words
	 * - low     : any method with below-threshold word count
	 * - fallback: media_attachment — no body text, needs manual action
	 *
	 * @param string $method Extraction method slug.
	 * @param int    $words  Word count of extracted text.
	 * @return string Confidence level slug.
	 */
	private function score_confidence( string $method, int $words ): string {
		if ( 'media_attachment' === $method ) {
			return 'fallback';
		}
		if ( in_array( $method, array( 'docx', 'text', 'markdown' ), true ) ) {
			return $words > 0 ? 'good' : 'low';
		}
		return $words >= self::PDF_MIN_WORDS ? 'ok' : 'low';
	}

	/**
	 * Write a file's commit sidecar: its post_content form and extraction method.
	 * A failed write only costs the commit a second extraction of the file.
	 *
	 * @param string $path   Extracted file.
	 * @param string $method Extraction method.
	 * @param string $html   post_content form.
	 * @return void
	 */
	private function write_sidecar( string $path, string $method, string $html ): void {
		$json = wp_json_encode(
			array(
				'v'      => 1,
				'method' => $method,
				'html'   => $html,
			)
		);
		if ( is_string( $json ) ) {
			Private_Storage::put_private( $path . self::SIDECAR_SUFFIX, $json );
		}
	}

	/**
	 * A file's commit sidecar, or null when it is missing, too large or not one.
	 *
	 * @param string $path Extracted file.
	 * @return array{method: string, html: string}|null
	 */
	private function read_sidecar( string $path ): ?array {
		$fs   = self::filesystem();
		$file = $path . self::SIDECAR_SUFFIX;
		if ( null === $fs || ! $fs->exists( $file ) || (int) $fs->size( $file ) > self::MAX_SIDECAR_BYTES ) {
			return null;
		}
		$raw  = $fs->get_contents( $file );
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || 1 !== ( $data['v'] ?? null ) || ! isset( $data['method'], $data['html'] ) || ! is_string( $data['method'] ) || ! is_string( $data['html'] ) || '' === $data['method'] ) {
			return null;
		}
		return array(
			'method' => $data['method'],
			'html'   => $data['html'],
		);
	}

	/**
	 * The post_content of a file's draft and its effective extraction method:
	 * from the dry run's sidecar, or by extracting the file when there is none.
	 *
	 * @param string $path   Extracted file.
	 * @param string $ext    Lowercased extension.
	 * @param string $method Method the dry run recorded.
	 * @return array{0: string, 1: string} [html, method]
	 */
	private function commit_content( string $path, string $ext, string $method ): array {
		$sidecar = $this->read_sidecar( $path );
		if ( null !== $sidecar ) {
			// Only a PDF's method can differ between files of one type; the
			// sidecar holds the one its dry run settled on.
			return array( $sidecar['html'], 'pdf' === $ext ? $sidecar['method'] : $method );
		}

		$content_html = '';
		switch ( $ext ) {
			case 'docx':
				$content_html = $this->extract_docx_text( $path );
				break;
			case 'pdf':
				list( $text, $effective_method ) = $this->extract_pdf_text( $path );
				$method                          = $effective_method;
				$content_html                    = 'media_attachment' === $effective_method ? '' : $this->wrap_paragraphs( $text );
				break;
			case 'txt':
			case 'md':
				$content_html = $this->extract_text_file( $path, $ext );
				break;
		}
		return array( $content_html, $method );
	}

	/**
	 * Convert per-file descriptors into draft documents.
	 *
	 * Each file's content comes from its dry-run sidecar (extracted again only
	 * when the sidecar is missing). Term counts are deferred for the batch. A
	 * background commit passes a batch of its files with an `origin` per file
	 * (stamped as JOB_ORIGIN_META) and a `deadline` (microtime) after which no
	 * further file is started — the first file always runs; `total` says how
	 * many were processed.
	 *
	 * @param array{files: array<int, array<string, mixed>>, session_id?: string, deadline?: float} $state Preview state, or a commit job batch.
	 * @return array{total: int, created_count: int, error_count: int, rows: array<int, array<string, string>>, session_id: string}
	 */
	private function create_drafts( array $state ): array {
		$cpt        = Content_Keys::document();
		$session_id = isset( $state['session_id'] ) ? (string) $state['session_id'] : $this->generate_session_id();
		$deadline   = isset( $state['deadline'] ) ? (float) $state['deadline'] : 0.0;
		$results    = array(
			'total'         => 0,
			'created_count' => 0,
			'error_count'   => 0,
			'rows'          => array(),
			'session_id'    => $session_id,
		);

		// Titles already taken, fetched once for the whole batch (not one query
		// per file). Each draft inserted below is added to the set, so two files
		// in one batch that derive the same title are still told apart.
		$batch_titles = array();
		foreach ( (array) $state['files'] as $file ) {
			if ( is_array( $file ) && isset( $file['original'] ) ) {
				$batch_titles[] = $this->derive_title( (string) $file['original'] );
			}
		}
		$taken_titles = $this->existing_titles( $batch_titles, $cpt );

		// One recount per batch instead of one per draft. A caller's deferral is
		// left in place, not released (OOS-06): releasing it would flush and end
		// the caller's batching for the rest of the request.
		$was_deferred = (bool) wp_defer_term_counting();
		wp_defer_term_counting( true );
		try {
			foreach ( (array) $state['files'] as $file ) {
				if ( $deadline > 0 && $results['total'] > 0 && microtime( true ) >= $deadline ) {
					break;
				}
				++$results['total'];

				$path     = isset( $file['path'] ) ? (string) $file['path'] : '';
				$original = isset( $file['original'] ) ? (string) $file['original'] : '';
				$ext      = isset( $file['ext'] ) ? (string) $file['ext'] : '';
				$method   = isset( $file['method'] ) ? (string) $file['method'] : '';
				$origin   = isset( $file['origin'] ) ? (string) $file['origin'] : '';

				if ( '' === $path || ! file_exists( $path ) ) {
					++$results['error_count'];
					$results['rows'][] = array(
						'name'   => $original,
						'status' => 'error',
						'note'   => __( 'Extracted file missing at commit time.', 'dantian-policy-management' ),
					);
					continue;
				}

				$pdf_store_failed               = false;
				list( $content_html, $method ) = $this->commit_content( $path, $ext, $method );

				$post_title = $this->derive_title( $original );

				if ( isset( $taken_titles[ self::title_key( $post_title ) ] ) ) {
					$post_title = $this->duplicate_title( $post_title );
				}

				$postarr = array(
					'post_title'   => sanitize_text_field( $post_title ),
					'post_content' => $content_html,
					'post_status'  => 'draft',
					'post_type'    => $cpt,
				);
				if ( '' !== $origin ) {
					// Written with the post, so a step re-run after a crash finds it.
					$postarr['meta_input'] = array( self::JOB_ORIGIN_META => $origin );
				}
				// The title and body come from files, not from the request, and
				// wp_insert_post() unslashes its input: slash it so a backslash in a
				// UNC or Windows path in the text or the file name is kept.
				$post_id = wp_insert_post( wp_slash( $postarr ), true );

				if ( is_wp_error( $post_id ) ) {
					++$results['error_count'];
					$results['rows'][] = array(
						'name'   => $original,
						'status' => 'error',
						'note'   => $post_id->get_error_message(),
					);
					continue;
				}

				$taken_titles[ self::title_key( $post_title ) ]                 = true;
				$taken_titles[ self::title_key( sanitize_text_field( $post_title ) ) ] = true;

				// FREE-H3 / D-4 — the draft's Target Audience is the site's Default
				// Target Audience, seeded by Meta_Fields::seed_new_document_defaults()
				// on the wp_insert_post() above. Without one, a Restricted or
				// Confidential draft is visible only to people who can edit
				// documents until its Target Audience is set. The version label is
				// seeded the same way (Meta_Fields::on_post_created()).
				$default_confidentiality = (string) get_option( 'dpma_default_confidentiality_level', 'restricted' );
				update_post_meta( $post_id, 'dpma_confidentiality', $default_confidentiality );
				update_post_meta( $post_id, '_dpma_imported_filename', sanitize_file_name( $original ) );
				update_post_meta( $post_id, '_dpma_import_session', $session_id );
				update_post_meta( $post_id, '_dpma_import_extraction_method', sanitize_key( $method ) );

				// PDF fallback (PRIV-24): keep the original in private storage, never
				// the media library — a document is role-gated and `restricted` by
				// default, and an uploads URL is readable by anyone who has it. Done
				// AFTER insert so the body can link the draft's own download.
				if ( 'pdf' === $ext && 'media_attachment' === $method ) {
					$relative = self::store_pdf_privately( $path );
					if ( '' !== $relative ) {
						update_post_meta( $post_id, self::PDF_PATH_META, $relative );
						$content_html = self::private_pdf_intro_block() . "\n" . self::private_pdf_link_block( (int) $post_id, $original );
						// F-S38-03 — the link needs the post ID, so the body is written after
						// the insert. The draft was created moments ago in this step, so a
						// second wp_update_post() would only rerun the whole save cascade
						// (revision, every save_post handler) for the same body. $wpdb->update()
						// does not unslash, so the file name in the label is written unslashed.
						global $wpdb;
						// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Writes the plugin-built, escaped link body into the draft this step just inserted; wp_update_post() would rerun the save cascade for it. The post cache is cleared below.
						$wpdb->update( $wpdb->posts, array( 'post_content' => $content_html ), array( 'ID' => (int) $post_id ), array( '%s' ), array( '%d' ) );
						clean_post_cache( (int) $post_id );
					} else {
						$pdf_store_failed = true;
					}
				}

				++$results['created_count'];
				$row_note = $this->method_label( $method );
				if ( $pdf_store_failed ) {
					$row_note = __( 'PDF — the original could not be stored; draft created with empty body.', 'dantian-policy-management' );
				}
				$results['rows'][] = array(
					'name'    => $original,
					'status'  => 'created',
					'note'    => $row_note,
					'post_id' => (string) $post_id,
				);
			}
		} finally {
			if ( ! $was_deferred ) {
				wp_defer_term_counting( false );
			}
		}

		return $results;
	}

	/**
	 * Copy an imported PDF into private storage (PRIV-24).
	 *
	 * The file gets an unguessable name under Private_Storage's `imports`
	 * folder; it is never registered as a media attachment, so it has no public
	 * URL and is reachable only through {@see handle_pdf_download()}.
	 *
	 * @param string $source Absolute path of the PDF to copy.
	 * @return string Path relative to its private root, or '' on failure.
	 */
	private static function store_pdf_privately( string $source ): string {
		$dir = Private_Storage::dir( self::PDF_SUBDIR );
		$fs  = self::filesystem();
		if ( '' === $dir || null === $fs || ! is_file( $source ) ) {
			return '';
		}

		$name = Private_Storage::token() . '.pdf';
		if ( ! $fs->copy( $source, $dir . $name, false, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 ) ) {
			return '';
		}
		// The original PDF is a policy document: private mode (OOS-11).
		if ( ! Private_Storage::restrict( $dir . $name ) ) {
			$fs->delete( $dir . $name );
			return '';
		}

		return self::PDF_SUBDIR . '/' . $name;
	}

	/**
	 * Absolute path of a draft's privately stored source PDF, or ''.
	 *
	 * The stored location is data, so it is held to the one shape the importer
	 * writes (`imports/<token>.pdf`) and must resolve to a real file inside
	 * Private_Storage's `imports` folder: a value pointing anywhere else —
	 * another private folder, a traversal — is not an imported PDF. Never hand
	 * the path, or a URL derived from it, to a user: the draft links the
	 * permission-checked download.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Draft document ID.
	 * @return string Absolute path of a readable file, or ''.
	 */
	public static function imported_pdf_path( int $post_id ): string {
		$relative = get_post_meta( $post_id, self::PDF_PATH_META, true );
		if ( ! is_string( $relative ) || 1 !== preg_match( '#^' . self::PDF_SUBDIR . '/[A-Za-z0-9]+\.pdf$#', $relative ) ) {
			return '';
		}

		$path = Private_Storage::located_path( $relative );
		return '' !== $path && Private_Storage::is_private_path( $path ) && is_file( $path ) ? $path : '';
	}

	/**
	 * URL of the permission-checked download for a draft's imported PDF.
	 *
	 * Carries no nonce: it is stored in the draft body, where a nonce — bound
	 * to one user and expired within a day — would break the link for every
	 * other editor. The download changes nothing, so there is no request to
	 * forge; {@see handle_pdf_download()} authorises every request by
	 * capability instead.
	 *
	 * @param int $post_id Draft document ID.
	 * @return string Unescaped URL.
	 */
	private static function pdf_download_url( int $post_id ): string {
		return add_query_arg(
			array(
				'action'  => self::PDF_DOWNLOAD_ACTION,
				'post_id' => $post_id,
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * The paragraph that opens the body of a draft whose PDF could not be read.
	 *
	 * @return string Block markup.
	 */
	private static function private_pdf_intro_block(): string {
		return '<!-- wp:paragraph -->'
			. '<p>' . esc_html__( 'Text could not be extracted automatically. The original PDF is stored privately: only people who can edit this document can download it, from the link below. Replace these paragraphs with the policy content you want to govern.', 'dantian-policy-management' ) . '</p>'
			. '<!-- /wp:paragraph -->';
	}

	/**
	 * The paragraph linking a draft's privately stored PDF.
	 *
	 * A plain paragraph block, not `core/file`: that block describes a media
	 * attachment, which this file deliberately is not.
	 *
	 * @param int    $post_id  Draft document ID.
	 * @param string $filename Original filename (display only).
	 * @return string Block markup.
	 */
	private static function private_pdf_link_block( int $post_id, string $filename ): string {
		$label = sprintf(
			/* translators: %s: the imported PDF's original file name. */
			__( 'Download the original PDF (%s)', 'dantian-policy-management' ),
			wp_strip_all_tags( $filename )
		);

		return '<!-- wp:paragraph -->'
			. '<p><a href="' . esc_url( self::pdf_download_url( $post_id ) ) . '">' . esc_html( $label ) . '</a></p>'
			. '<!-- /wp:paragraph -->';
	}

	/**
	 * Download a draft's imported PDF (admin-post `dpma_imported_pdf`).
	 *
	 * Authorised by `edit_post` on the draft — the people who can act on the
	 * file's content. Refused with a 403 before anything is looked up, so a
	 * refusal says nothing about whether the draft or its file exists; a 404
	 * for an editor when there is no stored file. The file streams through
	 * Private_Storage::serve() as an attachment, under its original name; the
	 * storage path never leaves the server.
	 *
	 * @return void
	 */
	public function handle_pdf_download(): void {
		$post_id = Request::get_id( 'post_id' );

		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You are not allowed to access this file.', 'dantian-policy-management' ), '', array( 'response' => 403 ) );
		}

		$path = self::imported_pdf_path( $post_id );
		if ( '' === $path ) {
			wp_die( esc_html__( 'File not found.', 'dantian-policy-management' ), '', array( 'response' => 404 ) );
		}

		$filename = (string) get_post_meta( $post_id, '_dpma_imported_filename', true );

		Private_Storage::serve(
			$path,
			static function () use ( $post_id ): bool {
				return current_user_can( 'edit_post', $post_id );
			},
			array(
				'filename' => '' !== $filename ? $filename : 'imported.pdf',
				'type'     => 'application/pdf',
			)
		);
	}

	/**
	 * Delete a draft's privately stored PDF when the draft itself is deleted
	 * (`before_delete_post`). Without it the file would outlive the only thing
	 * that can authorise a download of it.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post being deleted.
	 * @return void
	 */
	public static function delete_private_pdf( $post_id ): void {
		$post_id = (int) $post_id;
		$path    = self::imported_pdf_path( $post_id );
		if ( '' === $path ) {
			return;
		}

		// A duplicate-post plugin can copy this draft's underscore meta, leaving
		// two drafts that name one file. The file goes only with its last owner.
		if ( self::pdf_path_is_shared( $post_id, (string) get_post_meta( $post_id, self::PDF_PATH_META, true ) ) ) {
			return;
		}

		$fs = self::filesystem();
		if ( null !== $fs ) {
			$fs->delete( $path );
		}
	}

	/**
	 * Whether any post other than this one also names the same private PDF.
	 *
	 * Counts every post status (trash included): a trashed copy can still be
	 * restored and linked to the file.
	 *
	 * @param int    $post_id  Post being deleted.
	 * @param string $relative Its PDF_PATH_META value (`imports/<token>.pdf`).
	 * @return bool
	 */
	private static function pdf_path_is_shared( int $post_id, string $relative ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One indexed meta_key lookup at delete time, which must see every post status and the rows other plugins wrote moments ago, so it is not cached; WP_Query would run the plugin's own pre_get_posts visibility filters over it and could hide the other owner.
		$others = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i WHERE meta_key = %s AND meta_value = %s AND post_id <> %d',
				$wpdb->postmeta,
				self::PDF_PATH_META,
				$relative,
				$post_id
			)
		);

		return (int) $others > 0;
	}

	/**
	 * WP_Filesystem instance, or null when it cannot be initialised.
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	private static function filesystem(): ?\WP_Filesystem_Base {
		return Private_Storage::filesystem();
	}

	/**
	 * Parse one WordprocessingML part of an uploaded .docx.
	 *
	 * Real WordprocessingML never carries a DOCTYPE, so a part that has one is
	 * refused (null). Callers treat null as "no text" / "no list map".
	 *
	 * The refusal is decided on the parsed tree, not on the raw bytes: libxml
	 * decodes the BOM-detected or declared encoding (OOXML parts may be UTF-16)
	 * before it parses, so a byte search for `<!DOCTYPE` cannot see one in a
	 * UTF-16 part.
	 *
	 * @param string $xml Contents of a part inside the .docx.
	 * @return \DOMDocument|null Parsed document, or null when refused or malformed.
	 */
	private function load_docx_part( string $xml ): ?\DOMDocument {
		// Fast path only: refuses an ASCII-compatible part without parsing it. The
		// check on the parsed tree below is the refusal that holds in every encoding.
		if ( false !== stripos( $xml, '<!DOCTYPE' ) ) {
			return null;
		}

		$prev = libxml_use_internal_errors( true );
		$dom  = new \DOMDocument();
		// Explicit flags, not defaults. LIBXML_NONET forbids network fetches for
		// any external reference; NOERROR/NOWARNING keep libxml quiet (errors are
		// already captured via libxml_use_internal_errors above).
		//
		// LIBXML_NOENT MUST NEVER BE ADDED HERE. This XML comes out of an
		// attacker-supplied .docx ZIP. Without it libxml loads no external entity,
		// which is what keeps XXE out; libxml's own amplification limit bounds
		// billion-laughs. Those flags are the defence in depth. Internal entities
		// are still expanded during the parse, so the doctype refusal below is what
		// keeps entity content out of the imported text. Stating the flags
		// explicitly stops a future maintainer from 'fixing' entity handling by
		// adding the one flag that reopens it.
		$loaded = $dom->loadXML( $xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		if ( ! $loaded || null !== $dom->doctype ) {
			return null;
		}

		return $dom;
	}

	/**
	 * Read one inner OOXML part, bounded by MAX_XML_BYTES.
	 *
	 * ZipArchive::getFromName() allocates its whole length argument before it
	 * reads, so the cap itself must not be passed: that reserved MAX_XML_BYTES
	 * for every part however small it was. The entry's declared size is read
	 * first and refused above the cap; the read then asks for one byte more than
	 * that size, so an entry that inflates past what it declared is detected and
	 * refused rather than truncated. The declared size is the uploader's claim;
	 * the read length is the defence, and it never exceeds the cap.
	 *
	 * @param \ZipArchive $zip  Open archive.
	 * @param string      $name Entry name.
	 * @return string|null Part bytes ('' for an empty part); null when the part is absent, unreadable, over the cap, or larger than it declared.
	 */
	private function read_docx_part( \ZipArchive $zip, string $name ): ?string {
		$stat = $zip->statName( $name );
		if ( ! is_array( $stat ) || ! isset( $stat['size'] ) ) {
			return null;
		}
		$size = (int) $stat['size'];
		if ( $size > self::MAX_XML_BYTES ) {
			return null;
		}
		if ( $size <= 0 ) {
			// A zero length would mean "the whole entry" to getFromName().
			return '';
		}
		$bytes = $zip->getFromName( $name, $size + 1 );
		if ( ! is_string( $bytes ) || strlen( $bytes ) > $size ) {
			return null;
		}
		return $bytes;
	}

	/**
	 * Extract text from a DOCX file using DOMDocument on word/document.xml.
	 *
	 * Maps `w:pStyle` heading values (Heading1..Heading6, Title, Subtitle) to
	 * `<h1>..<h6>`, walks each paragraph's `w:r` runs to preserve bold/italic,
	 * emits list items grouped by `w:numPr/w:numId` as `<ul>`/`<ol>`, and reads
	 * tables, content controls and tracked insertions through the OOXML block
	 * and inline content model (see docx_blocks() / docx_paragraph_runs()).
	 *
	 * @param string $file_path Absolute DOCX path.
	 * @return string HTML (paragraphs / headings / lists) — empty string on failure.
	 */
	private function extract_docx_text( string $file_path ): string {
		$this->last_docx_skipped   = 0;
		$this->last_docx_too_large = false;

		if ( ! class_exists( 'ZipArchive' ) ) {
			return '';
		}

		$docx   = new \ZipArchive();
		$opened = $docx->open( $file_path );
		if ( true !== $opened ) {
			return '';
		}
		$xml     = $this->read_docx_part( $docx, 'word/document.xml' );
		$num_xml = $this->read_docx_part( $docx, 'word/numbering.xml' );
		$docx->close();

		if ( ! is_string( $xml ) || '' === $xml ) {
			return '';
		}
		// The list-type map is optional; an absent or refused part leaves lists as bullets.
		if ( ! is_string( $num_xml ) ) {
			$num_xml = false;
		}

		$part_bytes = strlen( $xml ) + ( is_string( $num_xml ) ? strlen( $num_xml ) : 0 );
		if ( ! $this->docx_parse_fits_in_memory( $part_bytes ) ) {
			$this->last_docx_too_large = true;
			return '';
		}

		$dom = $this->load_docx_part( $xml );
		if ( null === $dom ) {
			return '';
		}

		$ns_w     = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
		$xpath    = new \DOMXPath( $dom );
		$xpath->registerNamespace( 'w', $ns_w );

		// Build numId → list type map from numbering.xml when present.
		$list_types = $this->build_docx_list_types( $num_xml );

		$body = $dom->getElementsByTagNameNS( $ns_w, 'body' )->item( 0 );
		if ( ! $body ) {
			return '';
		}

		$skipped                 = 0;
		$blocks                  = $this->docx_blocks( $body, $xpath, $ns_w, $list_types, false, $skipped );
		$this->last_docx_skipped = $skipped;

		return implode( "\n", $blocks );
	}

	/**
	 * Whether a block-level WordprocessingML element carries no content to import.
	 *
	 * Section properties, bookmarks, proofing and permission markers, comment
	 * anchors and deleted or moved-away text are structure or intentional
	 * removals, not lost content. Anything else the walker does not understand
	 * is counted so the dry run can say so.
	 *
	 * @param string $name Local element name.
	 * @return bool
	 */
	private function docx_is_ignorable_block( string $name ): bool {
		if ( in_array( $name, array( 'sectPr', 'proofErr', 'del', 'moveFrom' ), true ) ) {
			return true;
		}
		return 1 === preg_match( '/^(?:bookmark|perm|commentRange|moveFromRange|moveToRange|customXml(?:Ins|Del|MoveFrom|MoveTo)Range)(?:Start|End)$/', $name );
	}

	/**
	 * Walk the block-level children of a body, table cell, content control or
	 * custom-XML wrapper and return their HTML blocks.
	 *
	 * The OOXML block content model is paragraphs (`w:p`), tables (`w:tbl`) and
	 * the wrappers that hold more of both (`w:sdt/w:sdtContent`, `w:customXml`).
	 * A list in progress is closed by anything that is not a list item, and at
	 * the end of the container. Nesting depth is bounded by libxml's own parse
	 * depth limit.
	 *
	 * @param \DOMElement       $container  Body, `w:tc`, `w:sdtContent` or `w:customXml`.
	 * @param \DOMXPath         $xpath      Pre-bound XPath helper.
	 * @param string            $ns_w       WordprocessingML namespace URI.
	 * @param array<int,string> $list_types numId => 'ul' | 'ol'.
	 * @param bool              $in_cell    True inside a table cell (no bold-line heading guess there).
	 * @param int               $skipped    Running count of block elements that were not understood.
	 * @return string[] HTML blocks.
	 */
	private function docx_blocks( \DOMElement $container, \DOMXPath $xpath, string $ns_w, array $list_types, bool $in_cell, int &$skipped ): array {
		$blocks       = array();
		$current_list = null; // Null when no list is open; otherwise the buffered list, its type (ul or ol) and its item strings.

		foreach ( $container->childNodes as $child ) {
			if ( ! ( $child instanceof \DOMElement ) ) {
				continue;
			}
			if ( $ns_w !== $child->namespaceURI ) {
				// Foreign-namespace block content (maths, alternate content).
				++$skipped;
				continue;
			}

			$name = $child->localName;

			if ( 'p' === $name ) {
				$style  = $this->docx_paragraph_style( $child, $xpath );
				$num_id = $this->docx_numpr_id( $child, $xpath );
				$inner  = $this->docx_paragraph_inner_html( $child, $ns_w );

				if ( '' === trim( wp_strip_all_tags( $inner ) ) ) {
					// Empty paragraph closes any open list.
					if ( null !== $current_list ) {
						$blocks[]     = $this->render_docx_list( $current_list );
						$current_list = null;
					}
					continue;
				}

				if ( null !== $num_id ) {
					$type = $list_types[ $num_id ] ?? 'ul';
					if ( null === $current_list || $current_list['type'] !== $type ) {
						if ( null !== $current_list ) {
							$blocks[] = $this->render_docx_list( $current_list );
						}
						$current_list = array(
							'type'  => $type,
							'items' => array(),
						);
					}
					$current_list['items'][] = $inner;
					continue;
				}

				// Non-list paragraph closes any open list.
				if ( null !== $current_list ) {
					$blocks[]     = $this->render_docx_list( $current_list );
					$current_list = null;
				}

				$tag = $this->docx_style_to_tag( $style );
				if ( 'p' === $tag && ! $in_cell && $this->docx_paragraph_is_heading_like( $child, $ns_w ) ) {
					$tag = 'h3';
				}
				$blocks[] = '<' . $tag . '>' . $inner . '</' . $tag . '>';
				continue;
			}

			if ( $this->docx_is_ignorable_block( $name ) ) {
				continue;
			}

			// Everything below is a non-list block: it closes any open list.
			if ( null !== $current_list ) {
				$blocks[]     = $this->render_docx_list( $current_list );
				$current_list = null;
			}

			if ( 'tbl' === $name ) {
				$table = $this->docx_table_html( $child, $xpath, $ns_w, $list_types, $skipped );
				if ( '' !== $table ) {
					$blocks[] = $table;
				}
				continue;
			}

			if ( 'sdt' === $name ) {
				// A content control: its content sits in w:sdtContent (w:sdtPr is settings).
				$content = null;
				foreach ( $child->childNodes as $sub ) {
					if ( $sub instanceof \DOMElement && $ns_w === $sub->namespaceURI && 'sdtContent' === $sub->localName ) {
						$content = $sub;
						break;
					}
				}
				if ( null === $content ) {
					++$skipped;
					continue;
				}
				foreach ( $this->docx_blocks( $content, $xpath, $ns_w, $list_types, $in_cell, $skipped ) as $inner_block ) {
					$blocks[] = $inner_block;
				}
				continue;
			}

			if ( 'customXml' === $name ) {
				foreach ( $this->docx_blocks( $child, $xpath, $ns_w, $list_types, $in_cell, $skipped ) as $inner_block ) {
					$blocks[] = $inner_block;
				}
				continue;
			}

			++$skipped;
		}

		if ( null !== $current_list ) {
			$blocks[] = $this->render_docx_list( $current_list );
		}

		return $blocks;
	}

	/**
	 * Render a `w:tbl` as `<table><tbody>`; each cell holds the cell's own blocks.
	 *
	 * @param \DOMElement       $tbl        Table node.
	 * @param \DOMXPath         $xpath      Pre-bound XPath helper.
	 * @param string            $ns_w       WordprocessingML namespace URI.
	 * @param array<int,string> $list_types numId => 'ul' | 'ol'.
	 * @param int               $skipped    Running count of block elements that were not understood.
	 * @return string Table HTML, or '' when the table has no rows.
	 */
	private function docx_table_html( \DOMElement $tbl, \DOMXPath $xpath, string $ns_w, array $list_types, int &$skipped ): string {
		$rows = '';
		foreach ( $tbl->childNodes as $tr ) {
			if ( ! ( $tr instanceof \DOMElement ) || $ns_w !== $tr->namespaceURI || 'tr' !== $tr->localName ) {
				continue;
			}
			$cells = '';
			foreach ( $tr->childNodes as $tc ) {
				if ( ! ( $tc instanceof \DOMElement ) || $ns_w !== $tc->namespaceURI || 'tc' !== $tc->localName ) {
					continue;
				}
				$span  = $xpath->query( './w:tcPr/w:gridSpan/@w:val', $tc );
				$cols  = ( $span && $span->length > 0 ) ? (int) $span->item( 0 )->nodeValue : 1;
				$attr  = ( $cols > 1 && $cols <= 63 ) ? ' colspan="' . $cols . '"' : '';
				$inner = implode( "\n", $this->docx_blocks( $tc, $xpath, $ns_w, $list_types, true, $skipped ) );

				$cells .= '<td' . $attr . '>' . $inner . '</td>';
			}
			if ( '' !== $cells ) {
				$rows .= '<tr>' . $cells . '</tr>';
			}
		}

		return '' === $rows ? '' : '<table><tbody>' . $rows . '</tbody></table>';
	}

	/**
	 * Resolve the paragraph style id from a `w:p` element.
	 *
	 * @param \DOMElement $p     Paragraph node.
	 * @param \DOMXPath   $xpath Pre-bound XPath helper.
	 * @return string Lowercased style id, e.g. 'heading1', 'title', or '' for default.
	 */
	private function docx_paragraph_style( \DOMElement $p, \DOMXPath $xpath ): string {
		$nodes = $xpath->query( './w:pPr/w:pStyle/@w:val', $p );
		if ( ! $nodes || 0 === $nodes->length ) {
			return '';
		}
		return strtolower( (string) $nodes->item( 0 )->nodeValue );
	}

	/**
	 * Resolve the numPr/numId on a `w:p` element when it's a list item.
	 *
	 * @param \DOMElement $p     Paragraph node.
	 * @param \DOMXPath   $xpath Pre-bound XPath helper.
	 * @return int|null numId, or null when the paragraph isn't a list item.
	 */
	private function docx_numpr_id( \DOMElement $p, \DOMXPath $xpath ): ?int {
		$nodes = $xpath->query( './w:pPr/w:numPr/w:numId/@w:val', $p );
		if ( ! $nodes || 0 === $nodes->length ) {
			return null;
		}
		return (int) $nodes->item( 0 )->nodeValue;
	}

	/**
	 * Map a DOCX paragraph style id to an output HTML tag.
	 *
	 * Falls back to name-pattern matching for custom styles ("AHPRASubheading",
	 * "BodyTitle", etc.) since real-world authoring tools rarely use the bare
	 * "Heading1"/"Heading2" style names.
	 *
	 * @param string $style Lowercased style id.
	 * @return string Tag name (without angle brackets).
	 */
	private function docx_style_to_tag( string $style ): string {
		if ( '' === $style ) {
			return 'p';
		}

		if ( 'title' === $style ) {
			return 'h1';
		}
		if ( 'subtitle' === $style ) {
			return 'h2';
		}

		// Standard "Heading1"..."Heading6" / "heading 1" forms.
		if ( preg_match( '/^heading\s*([1-6])$/i', $style, $m ) ) {
			return 'h' . (int) $m[1];
		}

		// Fragmentary heading style names — the most common patterns in
		// the wild are custom corporate styles whose ID embeds the word
		// "heading", "subhead", or "title" plus an optional level digit.
		if ( preg_match( '/heading\s*([1-6])/i', $style, $m ) ) {
			return 'h' . (int) $m[1];
		}
		if ( false !== stripos( $style, 'subheading' ) || false !== stripos( $style, 'subhead' ) ) {
			return 'h3';
		}
		if ( false !== stripos( $style, 'heading' ) ) {
			return 'h2';
		}
		// "Title" anywhere in the name (avoid "subtitle" double-match — already handled above).
		if ( false !== stripos( $style, 'title' ) ) {
			return 'h1';
		}

		return 'p';
	}

	/**
	 * Heuristic: a paragraph styled as "p" but composed entirely of bold runs
	 * with short text is almost always a section header. We promote those to
	 * `<h3>` so the document hierarchy survives the import even when the
	 * source DOCX uses ad-hoc bolding instead of named heading styles.
	 *
	 * @param \DOMElement $p    Paragraph node.
	 * @param string      $ns_w WordprocessingML namespace URI.
	 * @return bool
	 */
	private function docx_paragraph_is_heading_like( \DOMElement $p, string $ns_w ): bool {
		$total_text = '';
		$has_run    = false;
		$all_bold   = true;

		foreach ( $this->docx_paragraph_runs( $p, $ns_w ) as $run ) {
			$has_run = true;

			$bold     = false;
			$run_text = '';
			foreach ( $run->childNodes as $sub ) {
				if ( ! ( $sub instanceof \DOMElement ) || $ns_w !== $sub->namespaceURI ) {
					continue;
				}
				if ( 'rPr' === $sub->localName ) {
					foreach ( $sub->childNodes as $prop ) {
						if ( $prop instanceof \DOMElement && $ns_w === $prop->namespaceURI && 'b' === $prop->localName ) {
							$bold = $this->docx_toggle_is_on( $prop, $ns_w );
						}
					}
				} elseif ( 't' === $sub->localName ) {
					$run_text .= (string) $sub->textContent;
				}
			}

			// Judge each run on its OWN text. A run with no visible text (a trailing
			// tab, space or break) says nothing about boldness, and the paragraph's
			// running text must not make it count against an earlier bold run.
			if ( '' !== trim( $run_text ) && ! $bold ) {
				$all_bold = false;
			}
			$total_text .= $run_text;
		}

		if ( ! $has_run || ! $all_bold ) {
			return false;
		}

		$total_text = trim( preg_replace( '/\s+/', ' ', (string) $total_text ) ?? '' );
		if ( '' === $total_text ) {
			return false;
		}

		// Heading guess: ≤ 12 words AND ≤ 90 characters.
		$word_count = count( preg_split( '/\s+/', $total_text ) );
		return $word_count <= 12 && strlen( $total_text ) <= 90;
	}

	/**
	 * Collect a paragraph's runs in document order.
	 *
	 * One inline walker feeds both rendering and heading detection, so they see
	 * the same runs. Runs are read through the inline wrappers WordprocessingML
	 * allows around them: hyperlinks, tracked insertions and moved-in text, smart
	 * tags, simple fields, content controls (`w:sdt/w:sdtContent`), custom XML,
	 * and direction/override wrappers. Deleted and moved-away text is skipped:
	 * it is not part of the document as it now reads.
	 *
	 * @param \DOMElement $node  Paragraph, or an inline wrapper inside one.
	 * @param string      $ns_w  WordprocessingML namespace URI.
	 * @return \DOMElement[] Run (`w:r`) nodes.
	 */
	private function docx_paragraph_runs( \DOMElement $node, string $ns_w ): array {
		$runs = array();
		foreach ( $node->childNodes as $child ) {
			if ( ! ( $child instanceof \DOMElement ) || $ns_w !== $child->namespaceURI ) {
				continue;
			}

			switch ( $child->localName ) {
				case 'r':
					$runs[] = $child;
					break;

				case 'hyperlink': // Rendered as plain inline: relationships are not resolved here.
				case 'ins':
				case 'moveTo':
				case 'smartTag':
				case 'fldSimple':
				case 'customXml':
				case 'dir':
				case 'bdo':
					foreach ( $this->docx_paragraph_runs( $child, $ns_w ) as $inner_run ) {
						$runs[] = $inner_run;
					}
					break;

				case 'sdt':
					foreach ( $child->childNodes as $sub ) {
						if ( $sub instanceof \DOMElement && $ns_w === $sub->namespaceURI && 'sdtContent' === $sub->localName ) {
							foreach ( $this->docx_paragraph_runs( $sub, $ns_w ) as $inner_run ) {
								$runs[] = $inner_run;
							}
						}
					}
					break;
			}
		}
		return $runs;
	}

	/**
	 * Render a paragraph's runs into inline HTML preserving bold/italic.
	 *
	 * @param \DOMElement $p    Paragraph node.
	 * @param string      $ns_w WordprocessingML namespace URI.
	 * @return string Escaped, run-formatted inline HTML (no outer tag).
	 */
	private function docx_paragraph_inner_html( \DOMElement $p, string $ns_w ): string {
		$out = '';
		foreach ( $this->docx_paragraph_runs( $p, $ns_w ) as $run ) {
			$out .= $this->docx_render_run( $run, $ns_w );
		}

		// Collapse runs of internal whitespace introduced by joining text fragments.
		$out = preg_replace( '/[ \t]+/', ' ', $out );
		return trim( (string) $out );
	}

	/**
	 * Whether a run-property toggle (`w:b`, `w:i`) is switched on.
	 *
	 * The element alone means on; its `w:val` is an ST_OnOff, which allows
	 * `true`, `false`, `on`, `off`, `1` and `0`.
	 *
	 * @param \DOMElement $prop Toggle element.
	 * @param string      $ns_w WordprocessingML namespace URI.
	 * @return bool
	 */
	private function docx_toggle_is_on( \DOMElement $prop, string $ns_w ): bool {
		$val = strtolower( trim( $prop->getAttributeNS( $ns_w, 'val' ) ) );
		return ! in_array( $val, array( '0', 'false', 'off' ), true );
	}

	/**
	 * Render a single `w:r` run honouring bold/italic/underline.
	 *
	 * @param \DOMElement $r    Run node.
	 * @param string      $ns_w WordprocessingML namespace URI.
	 * @return string Inline HTML fragment (already escaped).
	 */
	private function docx_render_run( \DOMElement $r, string $ns_w ): string {
		$bold      = false;
		$italic    = false;
		$underline = false;
		$texts     = array();

		foreach ( $r->childNodes as $sub ) {
			if ( ! ( $sub instanceof \DOMElement ) || $ns_w !== $sub->namespaceURI ) {
				continue;
			}
			switch ( $sub->localName ) {
				case 'rPr':
					foreach ( $sub->childNodes as $prop ) {
						if ( ! ( $prop instanceof \DOMElement ) || $ns_w !== $prop->namespaceURI ) {
							continue;
						}
						if ( 'b' === $prop->localName ) {
							$bold = $this->docx_toggle_is_on( $prop, $ns_w );
						} elseif ( 'i' === $prop->localName ) {
							$italic = $this->docx_toggle_is_on( $prop, $ns_w );
						} elseif ( 'u' === $prop->localName ) {
							$val       = $prop->getAttributeNS( $ns_w, 'val' );
							$underline = ( '' !== $val && 'none' !== $val && '0' !== $val );
						}
					}
					break;

				case 't':
					$texts[] = (string) $sub->textContent;
					break;

				case 'tab':
					$texts[] = ' ';
					break;

				case 'br':
					$texts[] = '<br />';
					break;
			}
		}

		$content = '';
		foreach ( $texts as $segment ) {
			if ( '<br />' === $segment ) {
				$content .= '<br />';
			} else {
				$content .= esc_html( $segment );
			}
		}
		if ( '' === trim( wp_strip_all_tags( $content ) ) ) {
			return $content;
		}

		if ( $italic ) {
			$content = '<em>' . $content . '</em>';
		}
		if ( $bold ) {
			$content = '<strong>' . $content . '</strong>';
		}
		if ( $underline ) {
			$content = '<u>' . $content . '</u>';
		}
		return $content;
	}

	/**
	 * Render a buffered DOCX list block as `<ul>` / `<ol>`.
	 *
	 * @param array{ type: string, items: string[] } $docx_list Buffered list.
	 * @return string
	 */
	private function render_docx_list( array $docx_list ): string {
		$tag = ( 'ol' === $docx_list['type'] ) ? 'ol' : 'ul';
		$out = '<' . $tag . '>';
		foreach ( $docx_list['items'] as $item ) {
			$out .= '<li>' . $item . '</li>';
		}
		$out .= '</' . $tag . '>';
		return $out;
	}

	/**
	 * Build a numId → list type map from `word/numbering.xml`.
	 *
	 * Walks `w:num` definitions, resolves their `w:abstractNumId`, and inspects
	 * `w:lvl[w:ilvl=0]/w:numFmt/@w:val` to decide whether the list is ordered
	 * (`decimal`, `lowerRoman`, etc.) or unordered (`bullet`, `none`, default).
	 *
	 * @param string|false $num_xml Numbering XML payload, or false when absent.
	 * @return array<int, string> numId → 'ul' | 'ol'
	 */
	private function build_docx_list_types( $num_xml ): array {
		$out = array();
		if ( ! is_string( $num_xml ) || '' === $num_xml ) {
			return $out;
		}

		$dom = $this->load_docx_part( $num_xml );
		if ( null === $dom ) {
			return $out;
		}

		$ns_w  = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
		$xpath = new \DOMXPath( $dom );
		$xpath->registerNamespace( 'w', $ns_w );

		// Build abstractNumId → fmt map.
		$abstract_map = array();
		$abstract_nodes = $xpath->query( '//w:abstractNum' );
		if ( $abstract_nodes ) {
			foreach ( $abstract_nodes as $abs ) {
				/** @var \DOMElement $abs XPath element query always returns DOMElement nodes. */
				$id_attr = $abs->getAttributeNS( $ns_w, 'abstractNumId' );
				if ( '' === $id_attr ) {
					continue;
				}
				$fmt_node = $xpath->query( './w:lvl[1]/w:numFmt/@w:val', $abs );
				$fmt      = ( $fmt_node && $fmt_node->length ) ? strtolower( (string) $fmt_node->item( 0 )->nodeValue ) : '';
				$abstract_map[ (int) $id_attr ] = $fmt;
			}
		}

		// Walk w:num and resolve to list type.
		$num_nodes = $xpath->query( '//w:num' );
		if ( $num_nodes ) {
			foreach ( $num_nodes as $num ) {
				/** @var \DOMElement $num XPath element query always returns DOMElement nodes. */
				$num_id    = (int) $num->getAttributeNS( $ns_w, 'numId' );
				$ref_node  = $xpath->query( './w:abstractNumId/@w:val', $num );
				$abs_id    = ( $ref_node && $ref_node->length ) ? (int) $ref_node->item( 0 )->nodeValue : -1;
				$fmt       = $abstract_map[ $abs_id ] ?? '';
				$ordered   = in_array( $fmt, array( 'decimal', 'decimalzero', 'lowerletter', 'upperletter', 'lowerroman', 'upperroman', 'ordinal', 'cardinaltext', 'ordinaltext' ), true );
				$out[ $num_id ] = $ordered ? 'ol' : 'ul';
			}
		}

		return $out;
	}

	/**
	 * PDF extraction — built-in pure-PHP parser, then a media-attachment fallback.
	 *
	 * Word count alone is not a sufficient confidence gate for the native parser,
	 * which happily emits glyph-id soup or letter-spaced fragments, so the result
	 * is also passed through a fragmentation check before being accepted.
	 *
	 * Order (highest to lowest fidelity):
	 *  1. native PHP — bundled pure-PHP parser, no external service, no system binary
	 *  2. media_attachment fallback — PDF stored, body empty, for manual review
	 *
	 * The plugin invokes no external binaries; scanned/image-only PDFs that the
	 * pure-PHP parser cannot read fall through to the media-attachment fallback.
	 *
	 * A PDF whose parse would not fit in the memory this request has left is not
	 * parsed at all (see pdf_parse_fits_in_memory()): it takes the same fallback,
	 * with a note that says why.
	 *
	 * @param string $file_path Absolute PDF path.
	 * @return array{0: string, 1: string, 2: string} [text, method, note]
	 */
	private function extract_pdf_text( string $file_path ): array {
		if ( ! $this->pdf_parse_fits_in_memory( $file_path ) ) {
			return array( '', 'media_attachment', __( 'Text was not extracted — reading this PDF would need more memory than this server allows. The PDF is kept privately with the draft for manual review.', 'dantian-policy-management' ) );
		}

		// The only text extractor: the bundled pure-PHP parser.
		$native_text = $this->extract_pdf_native( $file_path );
		if ( $this->count_words( $native_text ) >= self::PDF_MIN_WORDS && ! $this->pdf_text_looks_fragmented( $native_text ) ) {
			return array( $native_text, 'pdf_native', __( 'Native parser — review for layout issues.', 'dantian-policy-management' ) );
		}

		return array( '', 'media_attachment', __( 'Text could not be extracted — the PDF is kept privately with the draft for manual review.', 'dantian-policy-management' ) );
	}

	/**
	 * Whether the parser's peak memory for a PDF fits in what this request has left.
	 *
	 * The parser builds the whole document before it reads a page, and PHP cannot
	 * catch the out-of-memory error when that does not fit: the request (or the
	 * analyse job's step, on every retry) dies. PDF_Prescan estimates the peak
	 * from the file without parsing it and stops as soon as the estimate passes
	 * PDF_MEMORY_SHARE of the headroom. Without a memory limit nothing is refused.
	 *
	 * @param string $file_path PDF path.
	 * @return bool
	 */
	private function pdf_parse_fits_in_memory( string $file_path ): bool {
		$headroom = PDF_Prescan::headroom();
		if ( $headroom < 0 ) {
			return true;
		}

		$budget = (int) floor( self::PDF_MEMORY_SHARE * $headroom );
		return ( new PDF_Prescan( self::PDF_STREAM_DECODE_LIMIT ) )->estimate( $file_path, $budget ) <= $budget;
	}

	/**
	 * Whether reading a DOCX's XML parts fits in what this request has left.
	 *
	 * The byte cap (MAX_XML_BYTES) bounds each part's size, not the cost of
	 * reading it, and PHP cannot catch the out-of-memory error when that cost does
	 * not fit: the request (or the analyse job's step, on every retry) dies. The
	 * parts are already in memory when this runs, so the headroom has paid for
	 * them; what is left must hold DOCX_WALK_FACTOR bytes per part byte, within
	 * PDF_MEMORY_SHARE of the headroom. Without a memory limit nothing is refused.
	 *
	 * @param int $bytes Total size of the parts to read (document.xml plus numbering.xml).
	 * @return bool
	 */
	private function docx_parse_fits_in_memory( int $bytes ): bool {
		$headroom = PDF_Prescan::headroom();
		if ( $headroom < 0 ) {
			return true;
		}

		return self::DOCX_WALK_FACTOR * $bytes <= (int) floor( self::PDF_MEMORY_SHARE * $headroom );
	}

	/**
	 * Whether reading a TXT or MD file's text fits in what this request has left.
	 *
	 * The text is already in memory when this runs, so the headroom has paid for
	 * it; what is left must hold TEXT_WALK_FACTOR bytes per byte of text, within
	 * PDF_MEMORY_SHARE of the headroom. The escaped-text path costs nearly as much
	 * as Parsedown, so falling back to it does not rescue a file that fails this.
	 * Without a memory limit nothing is refused.
	 *
	 * @param int $bytes Size of the text.
	 * @return bool
	 */
	private function text_parse_fits_in_memory( int $bytes ): bool {
		$headroom = PDF_Prescan::headroom();
		if ( $headroom < 0 ) {
			return true;
		}

		return self::TEXT_WALK_FACTOR * $bytes <= (int) floor( self::PDF_MEMORY_SHARE * $headroom );
	}

	/**
	 * Smalot PdfParser: pure-PHP PDF text extraction.
	 *
	 * Replaces the former hand-rolled BT/ET stream parser. Handles FlateDecode
	 * and other compression types, multiple font encodings, and basic reading
	 * order without requiring any system binaries. Returns empty string on any
	 * parse failure so the caller falls through to the media-attachment
	 * fallback.
	 *
	 * Memory on untrusted uploads is bounded before and during the parse. Before:
	 * extract_pdf_text() runs the parser only when PDF_Prescan's estimate of its
	 * peak fits in the memory left. During: each compressed stream decodes to at
	 * most PDF_STREAM_DECODE_LIMIT bytes (a decompression bomb is cut off or
	 * rejected inside the parser; a rejection lands in the catch below). The
	 * page cap (PDF_PAGE_CAP) bounds text-extraction time, not parse memory: the
	 * parser builds every page before the first is read. A PDF past the cap sets
	 * last_pdf_truncated so the dry run says the later pages were left out.
	 *
	 * @param string $file_path PDF path.
	 * @return string Extracted plain text — newlines preserved between pages.
	 */
	private function extract_pdf_native( string $file_path ): string {
		if ( ! dpma_load_vendor() || ! class_exists( '\\Dpma\\Vendor\\Smalot\\PdfParser\\Parser' ) ) {
			return '';
		}

		try {
			$config = new \Dpma\Vendor\Smalot\PdfParser\Config();
			$config->setRetainImageContent( false );
			$config->setDecodeMemoryLimit( self::PDF_STREAM_DECODE_LIMIT );

			$parser = new \Dpma\Vendor\Smalot\PdfParser\Parser( array(), $config );
			$pdf    = $parser->parseFile( $file_path );
			$pages  = $pdf->getPages();

			$parts      = array();
			$page_count = 0;

			foreach ( $pages as $page ) {
				if ( ++$page_count > self::PDF_PAGE_CAP ) {
					$this->last_pdf_truncated = true;
					break;
				}
				$page_text = $page->getText();
				if ( '' !== trim( $page_text ) ) {
					$parts[] = $page_text;
				}
			}

			$text = implode( "\n\n", $parts );

		} catch ( \Throwable $e ) {
			// Throwable, not Exception: a malformed PDF can make the parser raise an
			// Error (TypeError, ValueError), which an Exception catch lets fatal the
			// request. No text here sends the file to the media-attachment fallback.
			return '';
		}

		// Strip null and other low control bytes as a safety net.
		$text = str_replace( array( "\x00", "\x01", "\x02", "\x03", "\x04", "\x05", "\x06", "\x07", "\x08", "\x0B", "\x0C", "\x0E", "\x0F", "\x10", "\x11", "\x12", "\x13", "\x14", "\x15", "\x16", "\x17", "\x18", "\x19", "\x1A", "\x1B", "\x1C", "\x1D", "\x1E", "\x1F", "\x7F" ), '', $text );

		// Bring the text to valid UTF-8 before it is counted, escaped or matched
		// with /u — a stray legacy byte would otherwise empty the draft body.
		list( $text, $converted )  = $this->normalise_utf8( $text );
		$this->last_text_converted = $this->last_text_converted || $converted;

		// Normalise Unicode whitespace (NBSP, narrow NBSP, figure space, etc.)
		// to regular ASCII spaces. Guard the assignment — preg_replace with /u
		// returns null on invalid UTF-8, which would silently empty the result.
		$normalised = preg_replace( '/[\x{00A0}\x{1680}\x{2000}-\x{200B}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]/u', ' ', $text );
		if ( is_string( $normalised ) ) {
			$text = $normalised;
		}

		// Collapse runs of spaces but preserve newlines.
		$text = preg_replace( '/[ \t]+/', ' ', $text );
		$text = preg_replace( "/\n{2,}/", "\n\n", $text );

		return trim( (string) $text );
	}

	/**
	 * Detect output that's been fragmented at the glyph level — typical when
	 * the source PDF letter-spaced its text via repeated Tj calls per glyph or
	 * encoded glyphs through a custom CID map we don't decode.
	 *
	 * The measures are in characters, not bytes, and "readable" is defined by
	 * Unicode category rather than an ASCII list, so CJK, Cyrillic, Greek and
	 * Arabic prose (2-3 bytes per character) is not mistaken for glyph soup.
	 *
	 * @param string $text Extracted plain text.
	 * @return bool true when output looks broken and the caller should fall back.
	 */
	private function pdf_text_looks_fragmented( string $text ): bool {
		$text = trim( $text );
		if ( '' === $text ) {
			return true;
		}

		// Bytes that are not UTF-8 are broken output. A /u regex returns false on
		// them rather than a count, which the ratio checks below would skip, so
		// refuse them here instead of letting the gate pass silently.
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return true;
		}
		$len = mb_strlen( $text, 'UTF-8' );

		// Reject if more than 5% of characters are non-printable controls (CID glyph soup).
		$controls = preg_match_all( '/[\x00-\x08\x0B-\x1F\x7F]/', $text );
		if ( false !== $controls && $len > 0 && ( $controls / $len ) > 0.05 ) {
			return true;
		}

		// Reject if too few "readable" characters. CID-encoded PDFs whose font map
		// we can't decode produce output with normal whitespace counts but a high
		// proportion of characters that are not text. Readable is: the basic ASCII
		// letters, digits and prose punctuation, or any non-ASCII letter, mark,
		// number, punctuation or separator. Private-use (Co) and the replacement
		// character U+FFFD are deliberately not readable, so font-map soup still
		// fails. Threshold of 70% catches typical glyph-id soup without rejecting
		// prose in any script.
		$letters = preg_match_all( '/[A-Za-z0-9 .,;:!?\'"()\-]|(?![\x00-\x7F])[\p{L}\p{M}\p{N}\p{P}\p{Z}]/u', $text );
		if ( false !== $letters && $len > 0 && ( $letters / $len ) < 0.70 ) {
			return true;
		}

		// Whitespace ratio: normal English prose runs ~15-20% whitespace.
		// Letter-spaced output ("C h i n e s e") runs 50%+ whitespace.
		$ws = preg_match_all( '/\s/', $text );
		if ( false !== $ws && $len > 0 && ( $ws / $len ) > 0.40 ) {
			return true;
		}

		$tokens = preg_split( '/\s+/', $text );
		if ( ! is_array( $tokens ) || count( $tokens ) < 20 ) {
			return false;
		}

		// Single-character alphabetic token ratio — letter-spacing detector.
		$single = 0;
		// Digit-only token ratio — CID glyph-id soup detector. PDFs that
		// encode glyph IDs as integers produce streams like "37 36 35 34 33"
		// after the parser strips the leading slash; they slip through the
		// whitespace and letter-count gates because individual ASCII digits
		// look "common-language."
		$digit_only = 0;
		foreach ( $tokens as $t ) {
			$t = (string) $t;
			if ( '' === $t ) {
				continue;
			}
			if ( 1 === mb_strlen( $t ) && ctype_alpha( $t ) ) {
				++$single;
			}
			if ( ctype_digit( $t ) ) {
				++$digit_only;
			}
		}
		$count = count( $tokens );
		if ( ( $single / $count ) > 0.30 ) {
			return true;
		}
		if ( ( $digit_only / $count ) > 0.40 ) {
			return true;
		}

		return false;
	}

	/**
	 * Heuristic: does this text look like it came from a two-column PDF?
	 *
	 * Text-based PDF extraction outputs two-column content line by line,
	 * interleaving sentences from the left and right columns. The result is
	 * readable (passes the fragmentation gate) but semantically scrambled.
	 *
	 * Signature: short average line length. Single-column A4 body text runs
	 * ~70–90 chars/line after wrapping. Two-column A4 extracted this way runs
	 * ~30–55 chars/line. We flag as column-interleaved when ≥60% of
	 * non-trivial lines (≥ 8 chars) are ≤ 55 chars AND there are at least
	 * 30 such lines — enough sample to avoid false-positives on documents
	 * that are legitimately short-lined (numbered lists, legal clauses).
	 *
	 * This is intentionally a soft check (returns `true` only when clearly
	 * two-column) to avoid penalising legitimate short-form documents.
	 *
	 * @param string $text Extracted plain text.
	 * @return bool true when text shows column-interleave signatures.
	 */
	private function pdf_text_looks_column_layout( string $text ): bool {
		$lines = preg_split( '/\r?\n/', $text );
		if ( ! is_array( $lines ) ) {
			return false;
		}

		$qualifying = 0; // Lines with ≥ 8 chars.
		$short      = 0; // Qualifying lines with ≤ 55 chars.

		foreach ( $lines as $line ) {
			$trimmed = trim( $line );
			$len     = strlen( $trimmed );
			if ( $len < 8 ) {
				continue;
			}
			++$qualifying;
			if ( $len <= 55 ) {
				++$short;
			}
		}

		if ( $qualifying < 30 ) {
			return false;
		}

		return ( $short / $qualifying ) >= 0.60;
	}

	/**
	 * Read a TXT or MD file and return safe HTML.
	 *
	 * @param string $file_path Absolute path.
	 * @param string $ext       'txt' or 'md'.
	 * @return string
	 */
	private function extract_text_file( string $file_path, string $ext ): string {
		$this->last_text_skipped = '';

		if ( ! self::ensure_filesystem() ) {
			return '';
		}
		global $wp_filesystem;
		$raw = $wp_filesystem->get_contents( $file_path );
		if ( ! is_string( $raw ) ) {
			return '';
		}
		// Hard cap on text content — same per-file ceiling as the file itself.
		// mb_strcut() cuts on a character boundary, so the cap never leaves a
		// half character that would make valid UTF-8 look like a legacy encoding.
		if ( strlen( $raw ) > self::MAX_FILE_BYTES ) {
			$raw = mb_strcut( $raw, 0, self::MAX_FILE_BYTES, 'UTF-8' );
		}

		// PHP cannot catch the out-of-memory error, so a text the request has no
		// room to convert is left unread rather than killing the request (or the
		// analyse job's step, on every retry). The empty result is reported as no
		// text, with the reason in the note.
		if ( ! $this->text_parse_fits_in_memory( strlen( $raw ) ) ) {
			$this->last_text_skipped = 'memory';
			return '';
		}

		list( $raw, $converted )   = $this->normalise_utf8( $raw );
		$this->last_text_converted = $this->last_text_converted || $converted;

		// Parsedown's cost grows with the square of a block's length, so a Markdown
		// file with more lines than MD_LINE_LIMIT is taken as plain text. Lines are
		// counted as Parsedown splits them: \r\n, \r and \n each end one.
		$over_lines = false;
		if ( 'md' === $ext ) {
			$lines      = substr_count( $raw, "\n" ) + substr_count( $raw, "\r" ) - substr_count( $raw, "\r\n" );
			$over_lines = $lines > self::MD_LINE_LIMIT;
			if ( $over_lines ) {
				$this->last_text_skipped = 'lines';
			}
		}

		if ( 'md' === $ext && ! $over_lines ) {
			$parsedown = dpma_parsedown();
			$parsedown->setSafeMode( true );
			return wp_kses_post( $parsedown->text( $raw ) );
		}

		return wp_kses_post( wpautop( esc_html( $raw ) ) );
	}

	/**
	 * Wrap plaintext into <p> blocks split on blank lines.
	 *
	 * @param string $text Plain text (post-extraction).
	 * @return string
	 */
	private function wrap_paragraphs( string $text ): string {
		$text = trim( $text );
		if ( '' === $text ) {
			return '';
		}
		$blocks = preg_split( "/\n\s*\n/", $text );
		if ( ! is_array( $blocks ) ) {
			$blocks = array( $text );
		}
		$parts = array();
		foreach ( $blocks as $block ) {
			$block = trim( $block );
			if ( '' === $block ) {
				continue;
			}
			$parts[] = '<p>' . esc_html( $block ) . '</p>';
		}
		return implode( "\n", $parts );
	}

	/**
	 * Word count helper — strip HTML, count whitespace-delimited tokens.
	 *
	 * Han, Hiragana, Katakana and Hangul are written without spaces between
	 * words, so each such character counts as one word (the way core's
	 * wp_word_count "characters" mode counts them). Without that, an unspaced
	 * Chinese or Japanese paragraph is a single token and never clears the
	 * PDF word-count gate.
	 *
	 * @param string $text Source text.
	 * @return int
	 */
	private function count_words( string $text ): int {
		$text = trim( wp_strip_all_tags( $text ) );
		if ( '' === $text ) {
			return 0;
		}

		$ideographic = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u';
		$characters  = preg_match_all( $ideographic, $text );
		$spaced      = preg_replace( $ideographic, ' ', $text );
		// Invalid UTF-8 makes /u return false/null: count the whole text as spaced words.
		if ( false === $characters || ! is_string( $spaced ) ) {
			$characters = 0;
			$spaced     = $text;
		}

		$spaced = trim( $spaced );
		$words  = '' === $spaced ? array() : preg_split( '/\s+/', $spaced );

		return (int) $characters + ( is_array( $words ) ? count( $words ) : 0 );
	}

	/**
	 * Generate a session id (timestamp + random suffix).
	 *
	 * @return string
	 */
	private function generate_session_id(): string {
		return gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false, false );
	}

	/**
	 * Derive a post title from a filename.
	 *
	 * @param string $filename Original filename.
	 * @return string
	 */
	private function derive_title( string $filename ): string {
		$base = pathinfo( $filename, PATHINFO_FILENAME );
		$base = str_replace( array( '_', '-' ), ' ', (string) $base );
		$base = wp_strip_all_tags( $base );
		$base = preg_replace( '/\s+/', ' ', (string) $base );
		$base = trim( (string) $base );
		if ( '' === $base ) {
			$base = __( 'Imported document', 'dantian-policy-management' );
		}
		return ucwords( $base );
	}

	/**
	 * The title for a draft whose title is already taken.
	 *
	 * One translatable sentence with a placeholder, not a fragment glued around the
	 * title, so a locale can reorder the words and change the brackets.
	 *
	 * @param string $title Title that already exists.
	 * @return string
	 */
	private function duplicate_title( string $title ): string {
		return sprintf(
			/* translators: %s: the original document title. */
			__( '%s (imported)', 'dantian-policy-management' ),
			$title
		);
	}

	/**
	 * Which of these titles already belong to a document.
	 *
	 * One prepared query per 500 titles for the whole batch, replacing a WP_Query
	 * per imported file (WP_Query has no `title__in`). The database compares titles
	 * under the column's case- and accent-insensitive collation; {@see title_key()}
	 * folds titles the same way, so the PHP-side lookup agrees with it.
	 *
	 * @param string[] $titles Candidate titles.
	 * @param string   $cpt    Document CPT slug.
	 * @return array<string, true> Set keyed by {@see title_key()}.
	 */
	private function existing_titles( array $titles, string $cpt ): array {
		global $wpdb;

		$titles = array_values( array_unique( array_filter( $titles, static fn( $t ) => '' !== $t ) ) );
		$taken  = array();
		if ( array() === $titles ) {
			return $taken;
		}

		$statuses = array( 'publish', 'draft', 'pending', 'private', 'future' );

		foreach ( array_chunk( $titles, 500 ) as $chunk ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One batched title lookup per import batch (replaces a WP_Query per file); it must see drafts created moments ago, so it is not cached.
			$found = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT post_title FROM %i WHERE post_type = %s AND post_status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' ) AND post_title IN ( ' . implode( ', ', array_fill( 0, count( $chunk ), '%s' ) ) . ' )',
					array_merge( array( $wpdb->posts, $cpt ), $statuses, $chunk )
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			foreach ( (array) $found as $found_title ) {
				$taken[ self::title_key( (string) $found_title ) ] = true;
			}
		}

		return $taken;
	}

	/**
	 * Fold a title the way the posts table compares it.
	 *
	 * @param string $title A document title.
	 * @return string
	 */
	private static function title_key( string $title ): string {
		return remove_accents( mb_strtolower( rtrim( $title ), 'UTF-8' ) );
	}

	/**
	 * Friendly label for an extraction method.
	 *
	 * @param string $method Method key.
	 * @return string
	 */
	public function method_label( string $method ): string {
		$labels = array(
			'docx'             => __( 'DOCX (text)', 'dantian-policy-management' ),
			'pdf_native'       => __( 'PDF — native parser', 'dantian-policy-management' ),
			'media_attachment' => __( 'PDF — text not extracted; original stored privately (manual content required)', 'dantian-policy-management' ),
			'markdown'         => __( 'Markdown', 'dantian-policy-management' ),
			'text'             => __( 'Plain text', 'dantian-policy-management' ),
		);

		/**
		 * Filters the label shown for a draft's extraction method.
		 *
		 * An extension that extracts content with its own method (by updating a
		 * draft later) labels it here. Unknown methods default to the method slug.
		 *
		 * @since 1.0.0
		 *
		 * @param string $label  Label (Free's own, or the slug).
		 * @param string $method Extraction method slug.
		 */
		return (string) apply_filters( 'dpma_import_method_label', $labels[ $method ] ?? $method, $method );
	}

	/**
	 * Trailing-slash-aware path containment check.
	 *
	 * Returns true iff `$candidate` is `$base` itself or a path strictly
	 * inside `$base`. Both inputs MUST be canonical absolute paths from
	 * realpath() — symlinks and `..` segments are NOT resolved here.
	 *
	 * The trailing-slash discipline is the entire point: a naive
	 * `strpos($candidate, $base) === 0` accepts `/tmp/foo-evil/...`
	 * when `$base = /tmp/foo`. This implementation normalises `$base`
	 * with a trailing directory separator before matching, so siblings
	 * cannot satisfy the predicate.
	 *
	 * @param string $candidate Absolute realpath of the path under test.
	 * @param string $base      Absolute realpath of the containing directory.
	 * @return bool True if $candidate equals $base or is a descendant.
	 */
	private static function is_path_within( string $candidate, string $base ): bool {
		if ( '' === $candidate || '' === $base ) {
			return false;
		}
		if ( $candidate === $base ) {
			return true;
		}
		$base_with_sep = rtrim( $base, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
		return str_starts_with( $candidate, $base_with_sep );
	}
}
