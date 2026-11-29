<?php
/**
 * PDF Manager
 *
 * Routes the plugin's HTML PDF surfaces through the Dompdf renderer and owns
 * the branded single-document assembly (cover, masthead, body, chrome).
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-private-storage.php';

/**
 * Class PDF_Manager
 *
 * Branded document assembly and the document PDF download, over the Dompdf renderer.
 *
 * @phpstan-consistent-constructor
 */
class PDF_Manager {

	/**
	 * F2-04 (residual) — output-cache version. Every cache key embeds it, so
	 * invalidation is one update_option() rather than a directory sweep.
	 */
	private const PDF_CACHE_VERSION_OPTION = 'dpma_pdf_cache_version';

	/**
	 * Dynamic core blocks whose render callback reads nothing about the viewer.
	 *
	 * Core renders these at request time only to rewrite their own markup, so "dynamic"
	 * does not mean "for this viewer" here. A signed-in reader may be served a file
	 * another reader's request rendered on the strength of this list, so a block joins
	 * it only after its callback has been read, and there is deliberately no filter.
	 * Blocks that pull in other content or read the request (core/block,
	 * core/shortcode, core/query, core/post-*) stay out, as does every third-party block.
	 */
	private const VIEWER_NEUTRAL_BLOCKS = array(
		'core/heading',
		'core/list',
		'core/image',
		'core/file',
		'core/gallery',
		'core/video',
		'core/cover',
		'core/button',
	);

	/**
	 * Width a logo needs to print at 300 dpi in the largest box any template gives it
	 * (70 mm). Dompdf has no use for more.
	 */
	private const PDF_LOGO_PRINT_PX = 830;

	/**
	 * Per-document post meta a PDF prints, keyed by value in {@see self::pdf_cache_path()}.
	 *
	 * Meta has no update_option_* list to hook, and several writers change it without a
	 * post save, so the render depends on the values rather than on a save having
	 * happened. dpma_current_version and dpma_confidentiality are printed too, and are
	 * already in the key as its version and tier parts.
	 */
	private const RENDERED_META_KEYS = array(
		'dpma_effective_from',
		'dpma_next_review_date',
		'dpma_document_owner',
		'dpma_changelog',
	);

	/**
	 * Singleton instance
	 *
	 * @var static|null
	 */
	private static ?PDF_Manager $instance = null;

	/**
	 * Whether a change this request has moved the PDF cache version without it
	 * being written yet (see bump_pdf_cache_version()).
	 *
	 * @var bool
	 */
	private static bool $cache_version_dirty = false;

	/**
	 * Whether the dpma_pdf_downloads table exists (null until probed once per request).
	 *
	 * @var bool|null
	 */
	private static ?bool $downloads_table_exists = null;

	/**
	 * Download stamps declared to a renderer and not yet printed, keyed by document and
	 * reader (RAPERF-S1-03). {@see self::document_renderer()} sets one; the body that
	 * render embeds takes it, so the renderer is told the exact text the page carries.
	 *
	 * @var array<string,string>
	 */
	private array $declared_stamps = array();

	/**
	 * Get singleton instance
	 *
	 * Late static binding, so a subclass boots through this method and there is one
	 * holder for the base class and its subclasses alike. The first call builds the
	 * object and later calls return it, whichever class they name. The native return
	 * type stays the base class for that reason: a call naming a subclass after the
	 * base class was built gets the base object.
	 *
	 * @return static
	 */
	public static function instance(): PDF_Manager {
		if ( null === self::$instance ) {
			self::$instance = new static();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 *
	 * Protected, so instance() stays the only way to build a manager and a subclass
	 * inherits every hook registered below through parent::__construct().
	 */
	protected function __construct() {
		// F2-04 (residual) — invalidate the output cache when anything that
		// changes a rendered PDF changes. Bumping a version the key embeds is
		// one write and cannot half-fail, unlike deleting files.
		// F-S40-01 — keyed on the status transition, not save_post_{cpt}: a save
		// hook cannot see the post status, so every auto-draft insert and draft
		// autosave flushed every cached PDF. Only published documents are rendered
		// or listed in another document's appendix.
		add_action( 'transition_post_status', array( __CLASS__, 'bump_on_document_transition' ), 10, 3 );

		// 2026-08-21 — this list had drifted from what the renderer actually reads,
		// which a cache makes user-visible: a setting changes, the hook never fires,
		// and the stale PDF is served for up to the retention window.
		// 'dpma_org_legal_name' was WRONG: the renderer reads
		// 'dpma_pdf_org_legal_name', so that hook could never fire at all. And
		// header/footer content, the regulatory id and its label, and the
		// version-history mode are all rendered into every PDF yet were in no list.
		// Surfaced while making a subclass extend this class. A subclass calls
		// parent::__construct() instead of copying this list, so this is the
		// single owner.
		// PdfCacheInvalidationCoverageGuardTest derives the required set from the
		// get_option() calls and Content_Keys accessors in this file, so the list
		// cannot drift from the renderer either. That includes the options the document body, the
		// metadata rows, the owner line, the appendices and the dates read — not
		// only the branding ones — and the core date/time formats. The inputs read
		// through core accessors (get_bloginfo() name and url, get_permalink(), the
		// locale) are in the list too, though no get_option() call names them
		// (RENDERED_VIA_HELPERS in the guard).
		//
		// Both hooks, not just update_option_*: the first save of an option that
		// has no row yet runs add_option(), which fires add_option_* and never
		// update_option_*, so a setting saved for the first time would otherwise
		// leave every cached PDF stale.
		foreach ( array( 'dpma_pdf_cover_page', 'dpma_pdf_header_image', 'dpma_pdf_boilerplate', 'dpma_pdf_header_content', 'dpma_pdf_footer_content', 'dpma_pdf_org_legal_name', 'dpma_pdf_regulatory_id', 'dpma_pdf_regulatory_id_label', 'dpma_pdf_version_history_mode', 'dpma_changelog_desc_visibility', 'dpma_brand_colour_primary', 'dpma_brand_colour_secondary', 'dpma_frontend_document_meta_fields', 'dpma_document_owner_roles', 'dpma_document_owner_assignments', 'dpma_enable_regulatory_frameworks', 'dpma_regulatory_framework_tax', 'dpma_document_type_tax', 'date_format', 'time_format', 'blogname', 'home', 'WPLANG', 'permalink_structure' ) as $dpma_pdf_option ) {
			add_action( 'update_option_' . $dpma_pdf_option, array( __CLASS__, 'bump_pdf_cache_version' ) );
			add_action( 'add_option_' . $dpma_pdf_option, array( __CLASS__, 'bump_pdf_cache_version' ) );
		}

		// Inputs that are not plugin options. The logo falls back to the theme's
		// custom logo (a theme mod, stored in the active theme's mods option); the
		// framework and document-type names come from terms; the owner and approver
		// names are user display names. Both option hooks, as for the options above:
		// the theme's first custom_logo save runs add_option().
		add_action( 'update_option_theme_mods_' . get_option( 'stylesheet' ), array( __CLASS__, 'bump_pdf_cache_version' ) );
		add_action( 'add_option_theme_mods_' . get_option( 'stylesheet' ), array( __CLASS__, 'bump_pdf_cache_version' ) );
		add_action( 'after_switch_theme', array( __CLASS__, 'bump_pdf_cache_version' ) );
		add_action( 'edited_term', array( __CLASS__, 'bump_on_term_change' ), 10, 3 );
		add_action( 'delete_term', array( __CLASS__, 'bump_on_term_change' ), 10, 3 );
		add_action( 'set_object_terms', array( __CLASS__, 'bump_on_object_terms' ), 10, 6 );
		add_action( 'profile_update', array( __CLASS__, 'bump_on_profile_update' ), 10, 2 );
		// PV-F-S30-03 — a render names owners and approvers. Deleting an account
		// and erasing a person change those names through paths that fire none
		// of the hooks above (post meta rewritten in place, a user row gone).
		add_action( 'deleted_user', array( __CLASS__, 'bump_pdf_cache_version' ) );
		add_action( 'dpma_personal_data_erased', array( __CLASS__, 'flush_after_erasure' ), 10, 2 );
		// PV-F-S38-02 — the plugin hook above reports user 0 both for a purge or
		// sweep and for an erasure found by email address with no account, and a
		// listener cannot tell them apart. Core's request-completed hook fires once,
		// for an individual erasure request only, with or without an account.
		add_action( 'wp_privacy_personal_data_erased', array( __CLASS__, 'flush_after_privacy_request' ) );

		// Eviction rides an existing daily cron rather than adding a hook.
		add_action( 'dpma_daily_review_check', array( __CLASS__, 'gc_pdf_cache' ) );

		// Its parameters come through WordPress's parser, so it cannot run on `init`.
		// First on template_redirect, so a denied or gated download gets this route's
		// own answer and not the page's redirect, and before any template output.
		add_action( 'template_redirect', array( $this, 'maybe_download_document_pdf' ), 0 );
		// Note: the admin_post_dpma_pdf_template_sample handler is registered in
		// Plugin::init_components() (not here), so the preview endpoint works even
		// when the active renderer is a handler that does not extend this class and
		// so never runs this constructor.

		// Add a "Download PDF" link to the document CPT row actions in wp-admin.
		add_filter( 'post_row_actions', array( $this, 'add_pdf_row_action' ), 10, 2 );
	}

	/**
	 * Add a "Download PDF" link to the document CPT row actions in wp-admin.
	 *
	 * Re-uses {@see get_document_pdf_url()} for URL+nonce. Hidden when the
	 * post is not published (the PDF endpoint refuses non-publish posts) or
	 * when the current user cannot edit the post (mirrors the visibility
	 * gate of the existing Edit / Trash row actions).
	 *
	 * @param array<string,string> $actions Existing row actions.
	 * @param \WP_Post             $post    Current row post.
	 * @return array<string,string>
	 */
	public function add_pdf_row_action( array $actions, \WP_Post $post ): array {
		$document_cpt = Content_Keys::document();
		if ( $post->post_type !== $document_cpt ) {
			return $actions;
		}

		// PDF endpoint only serves published posts; suppress the link
		// elsewhere to avoid presenting a broken action.
		if ( 'publish' !== $post->post_status ) {
			return $actions;
		}

		// A form has no PDF: the endpoint answers "not found" for it
		// (download_denial_status()), so the action would be a dead link.
		if ( Document_Template::is_form_type( (int) $post->ID ) ) {
			return $actions;
		}

		// Mirror the cap gate WordPress applies to the standard Edit action.
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}

		$url = $this->get_document_pdf_url( (int) $post->ID );

		$actions['dpma_download_pdf'] = sprintf(
			'<a href="%1$s" target="_blank" rel="noopener" aria-label="%2$s">%3$s</a>',
			esc_url( $url ),
			esc_attr(
				sprintf(
					/* translators: %s: document title */
					__( 'Download PDF for "%s"', 'dantian-policy-management' ),
					wp_strip_all_tags( get_the_title( $post ) )
				)
			),
			esc_html__( 'Download PDF', 'dantian-policy-management' )
		);

		return $actions;
	}

	/**
	 * Stream a sample PDF rendered with the active template, used by the
	 * "Preview PDF" link on the PDF Template settings card.
	 *
	 * Picks the first published document the current user can view and renders
	 * it with the cover page and full version history forced on for this single
	 * request — the saved settings are not modified.
	 *
	 * Output streams to the browser inline.
	 */
	public function handle_template_sample(): void {
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'dpma_pdf_template_sample' ) ) {
			wp_die( esc_html__( 'Invalid sample request.', 'dantian-policy-management' ), '', array( 'response' => 403 ) );
		}

		// F-S32-01 — the capability the settings page that prints the sample link
		// is gated on (D0036: the handler enforces the gate the UI shows). The
		// sample is a document this user can view, or the synthetic demo post
		// ({@see find_sample_document()}).
		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to generate sample PDFs.', 'dantian-policy-management' ), '', array( 'response' => 403 ) );
		}

		// Find a published document the user can view. When there is none
		// (a fresh install, or every document is gated away from this user),
		// a fully synthetic demo post is used instead so the template can
		// still be previewed without showing a document they may not see.
		$post = $this->find_sample_document();

		// Force cover page on and full version history, scoped to the sample
		// render via pre_option filters so the user's saved settings are
		// unaffected. Download tracking is not forced here: a pre_option filter
		// returning false is core's "no override" value, so it could not turn
		// tracking off. The preview is served with recording off instead (below).
		$cover_on = function () {
			return '1';
		};
		$full_hist = function () {
			return 'full';
		};
		add_filter( 'pre_option_dpma_pdf_cover_page', $cover_on, 99 );
		add_filter( 'pre_option_dpma_pdf_version_history_mode', $full_hist, 99 );

		// This is a preview, not a download — stream the sample inline so it
		// opens in the browser tab rather than downloading a file.
		add_filter( 'dpma_pdf_preview_inline', '__return_true' );

		// Never read or write the shared output cache. The forced cover and history
		// mode and the synthetic body above are not part of the cache key, and
		// this admin is logged in, so a public or internal document counts as
		// unattributed: a preview render would be stored under the real document's
		// key and then served to every reader, or a cached real render would be
		// served here instead of the preview. With the cache off, the render also
		// takes the uncached branch, which honours the inline disposition above.
		add_filter( 'dpma_pdf_output_cache_enabled', '__return_false' );

		if ( $post instanceof \WP_Post ) {
			// Real base document: substitute synthetic body content so the sample
			// reliably demonstrates h1/h2/h3 styling, lists, tables, and a
			// multi-page flow — independent of how rich the picked document is.
			// The post ID stays real so version, owner, regulatory frameworks,
			// and other metadata-driven sections reflect the user's config.
			$post = $this->build_sample_post( $post );
		} else {
			// No document this user can view — render a fully synthetic demo post.
			// Its metadata and taxonomy terms are supplied by scoped filters so
			// the cover, version history, and appendices all populate; branding
			// (logo, colours, org name) still comes from the user's settings.
			$post = $this->build_demo_post();
		}

		// A preview is not a download: serve it without writing an audit row.
		$this->serve_document_pdf( $post, false );
	}

	/**
	 * Clone the picked document for preview. The real title and content are kept
	 * so the sample reflects the user's own document in the selected template;
	 * only when the document has effectively no body is rich synthetic sample
	 * HTML substituted (so the preview still exercises cover, running
	 * header/footer, H1/H2/H3, lists, tables, and appendix sections).
	 *
	 * @param \WP_Post $base Base document supplying title, content, and metadata.
	 * @return \WP_Post Cloned post for the preview render.
	 */
	private function build_sample_post( \WP_Post $base ): \WP_Post {
		$sample = clone $base;

		// Preview the real document as-is — its actual title and content rendered
		// in the selected template, so the sample reflects the user's own output.
		// Only when the picked document has effectively no body do we substitute
		// the synthetic sample content, so the preview still demonstrates the
		// template's layout (headings, tables, lists, appendix) instead of a
		// near-empty page.
		if ( '' === trim( wp_strip_all_tags( (string) $sample->post_content ) ) ) {
			$sample->post_title   = __( 'Sample Policy Document', 'dantian-policy-management' );
			$sample->post_excerpt = __( 'Generated to preview the selected PDF template.', 'dantian-policy-management' );
			$sample->post_content = $this->get_sample_body_html();
		}

		return $sample;
	}

	/**
	 * Build a fully synthetic demo document for previewing a template on a
	 * site with no documents yet. The post is in-memory only (a sentinel ID
	 * far above any real post); its governance metadata and taxonomy terms are
	 * provided by request-scoped filters via {@see register_demo_data_filters()}
	 * so the cover, version history, and appendices populate. Branding (logo,
	 * colours, org name) still comes from the user's saved settings.
	 *
	 * @return \WP_Post
	 */
	private function build_demo_post(): \WP_Post {
		$demo_id = 2000000000;
		$post    = new \WP_Post(
			(object) array(
				'ID'           => $demo_id,
				'post_title'   => __( 'Sample Policy Document', 'dantian-policy-management' ),
				'post_excerpt' => __( 'Generated to preview the selected PDF template.', 'dantian-policy-management' ),
				'post_content' => $this->get_sample_body_html(),
				'post_status'  => 'publish',
				// F2-19 — the configured slug, not the literal. The demo post's
				// type must match the real one or get_the_terms() below resolves
				// against a post type that doesn't exist on a remapped install.
				'post_type'    => Content_Keys::document(),
				'filter'       => 'raw',
			)
		);
		// The sentinel id never hits the database: get_the_terms() accepts
		// int|WP_Post and opens with get_post( $post ), which returns a
		// WP_Post argument straight back without touching the cache
		// (@since 2.5.0). Every render-path call site already holds this
		// $post object, so passing it through resolves the synthetic post
		// with no cache write of any kind. The get_the_terms and
		// get_post_metadata filters registered below supply its data by
		// keying off this sentinel id.
		$this->register_demo_data_filters( $demo_id );
		return $post;
	}

	/**
	 * Register request-scoped filters that supply synthetic metadata and
	 * taxonomy terms for the demo post id. Returning a non-null value from the
	 * metadata filter short-circuits the database lookup for the (non-existent)
	 * sentinel id. The sample render streams and exits, so the filters live
	 * only for this request.
	 *
	 * @param int $demo_id Sentinel post id used by {@see build_demo_post()}.
	 */
	private function register_demo_data_filters( int $demo_id ): void {
		// An approver is a user ID: the sample names the person previewing it.
		$approver = get_current_user_id();
		$meta     = array(
			'dpma_current_version'  => '2.1',
			'dpma_effective_from'   => '2026-01-15',
			'dpma_next_review_date' => '2027-01-15',
			'dpma_document_owner'   => __( 'Chief Information Security Officer', 'dantian-policy-management' ),
			'dpma_confidentiality'  => 'confidential',
			'dpma_changelog'        => array(
				array(
					'version'     => '2.1',
					'date'        => '2026-01-15',
					'type'        => __( 'Minor', 'dantian-policy-management' ),
					'description' => __( 'Annual review; clarified access-control responsibilities.', 'dantian-policy-management' ),
					'approved_by' => $approver,
				),
				array(
					'version'     => '2.0',
					'date'        => '2025-02-01',
					'type'        => __( 'Major', 'dantian-policy-management' ),
					'description' => __( 'Full rewrite aligned to the current control framework.', 'dantian-policy-management' ),
					'approved_by' => $approver,
				),
				array(
					'version'     => '1.0',
					'date'        => '2023-03-10',
					'type'        => __( 'Major', 'dantian-policy-management' ),
					'description' => __( 'Initial issue.', 'dantian-policy-management' ),
					'approved_by' => $approver,
				),
			),
		);

		add_filter(
			'get_post_metadata',
			static function ( $value, $object_id, $meta_key, $single ) use ( $demo_id, $meta ) {
				if ( (int) $object_id !== $demo_id ) {
					return $value;
				}
				if ( ! array_key_exists( $meta_key, $meta ) ) {
					return $single ? '' : array();
				}
				// Always wrap in a single-element array: get_metadata_raw() returns
				// $check[0] when $single is true, so this yields the real value back
				// for both scalars and array values (e.g. the changelog array).
				return array( $meta[ $meta_key ] );
			},
			10,
			4
		);

		add_filter(
			'get_the_terms',
			static function ( $terms, $object_id, $taxonomy ) use ( $demo_id ) {
				if ( (int) $object_id !== $demo_id ) {
					return $terms;
				}
				$make = static function ( string $name, string $tax ): \WP_Term {
					return new \WP_Term(
						(object) array(
							'term_id'  => 0,
							'name'     => $name,
							'slug'     => sanitize_title( $name ),
							'taxonomy' => $tax,
							'parent'   => 0,
							'count'    => 0,
						)
					);
				};
				if ( $taxonomy === Content_Keys::document_type() ) {
					return array( $make( __( 'Policy', 'dantian-policy-management' ), $taxonomy ) );
				}
				if ( $taxonomy === Content_Keys::regulatory_framework() ) {
					return array(
						$make( 'ISO/IEC 27001:2022', $taxonomy ),
						$make( __( 'A.5.15 — Access control', 'dantian-policy-management' ), $taxonomy ),
						$make( __( 'A.5.12 — Classification of information', 'dantian-policy-management' ), $taxonomy ),
					);
				}
				return $terms;
			},
			10,
			3
		);
	}

	/**
	 * Sample body markup. Designed to spill onto two body pages so the
	 * user sees the running header/footer, plus an Appendix-A style
	 * table to demonstrate appendix typography.
	 */
	private function get_sample_body_html(): string {
		// Trusted strings — output via esc_html_e() / esc_html() so PHPCS
		// and reviewers can see the escape boundary at every echo.
		$intro = __(
			'This sample document is generated from the Dantian Policy Management settings page so you can preview how the selected template renders a typical policy. Page chrome — header band, footer line, cover layout — is governed by the template; governance metadata such as version, effective date, owner, and regulatory identifiers comes from your saved settings and the sample document used as a base.',
			'dantian-policy-management'
		);
		$scope_text = __(
			'This sample applies to every member of staff, contractor, and authorised third party who interacts with organisational systems and information assets. It demonstrates the multi-page flow you can expect from longer published documents: where the cover page sits, how the running header and footer behave on body pages, and how appendix material is presented after the main content.',
			'dantian-policy-management'
		);
		$principle = __(
			'Policies should be discoverable, accessible to the people they apply to, and presented consistently across formats. The PDF export honours your branding and regulatory identifiers, includes per-version metadata, and produces an auditor-ready footer line on every page.',
			'dantian-policy-management'
		);
		$exceptions = __(
			'Where the rendering pipeline cannot honour a setting (for example an unsupported logo image format), the export degrades gracefully without raising errors. Export-time validation is always preferred over runtime fallbacks.',
			'dantian-policy-management'
		);
		$role_owner_p = __(
			'Maintains the document, schedules review cycles, and signs off on changes before publication.',
			'dantian-policy-management'
		);
		$role_approver_p = __(
			'Provides the formal approval that triggers a new effective date and a new version snapshot in the change history.',
			'dantian-policy-management'
		);
		$role_users_p = __(
			'Read, acknowledge, and apply the policy in the course of their work. Acknowledgement is recorded against the version they read.',
			'dantian-policy-management'
		);
		$compliance_p = __(
			'This policy is reviewed at least annually, on a major change to the underlying regulatory framework, or in response to an incident that exposes a control gap. Records of acknowledgement, version approvals, and content hashes are retained for the period required by the applicable framework.',
			'dantian-policy-management'
		);

		ob_start();
		?>
		<h1><?php esc_html_e( 'Purpose', 'dantian-policy-management' ); ?></h1>
		<p><?php echo esc_html( $intro ); ?></p>

		<h1><?php esc_html_e( 'Scope', 'dantian-policy-management' ); ?></h1>
		<p><?php echo esc_html( $scope_text ); ?></p>

		<h1><?php esc_html_e( 'Definitions', 'dantian-policy-management' ); ?></h1>
		<table>
			<tr>
				<th><?php esc_html_e( 'Term', 'dantian-policy-management' ); ?></th>
				<th><?php esc_html_e( 'Meaning', 'dantian-policy-management' ); ?></th>
			</tr>
			<tr>
				<td><?php esc_html_e( 'Policy', 'dantian-policy-management' ); ?></td>
				<td><?php esc_html_e( 'A formal statement of intent issued by senior leadership.', 'dantian-policy-management' ); ?></td>
			</tr>
			<tr>
				<td><?php esc_html_e( 'Procedure', 'dantian-policy-management' ); ?></td>
				<td><?php esc_html_e( 'A documented sequence of steps that operationalises a policy.', 'dantian-policy-management' ); ?></td>
			</tr>
			<tr>
				<td><?php esc_html_e( 'Standard', 'dantian-policy-management' ); ?></td>
				<td><?php esc_html_e( 'A mandatory configuration, level of performance, or expected outcome.', 'dantian-policy-management' ); ?></td>
			</tr>
		</table>

		<h1><?php esc_html_e( 'Policy Statement', 'dantian-policy-management' ); ?></h1>

		<h2><?php esc_html_e( 'Principle', 'dantian-policy-management' ); ?></h2>
		<p><?php echo esc_html( $principle ); ?></p>

		<h2><?php esc_html_e( 'Requirements', 'dantian-policy-management' ); ?></h2>
		<ul>
			<li><?php esc_html_e( 'Documents are published only after passing the version-approval workflow.', 'dantian-policy-management' ); ?></li>
			<li><?php esc_html_e( 'Acknowledgement is required for documents marked as governed content.', 'dantian-policy-management' ); ?></li>
			<li><?php esc_html_e( 'A signed PDF and a content hash are produced at version snapshot time.', 'dantian-policy-management' ); ?></li>
		</ul>

		<h2><?php esc_html_e( 'Exceptions', 'dantian-policy-management' ); ?></h2>
		<p><?php echo esc_html( $exceptions ); ?></p>

		<h1><?php esc_html_e( 'Roles and Responsibilities', 'dantian-policy-management' ); ?></h1>

		<h2><?php esc_html_e( 'Document Owner', 'dantian-policy-management' ); ?></h2>
		<p><?php echo esc_html( $role_owner_p ); ?></p>

		<h2><?php esc_html_e( 'Approver', 'dantian-policy-management' ); ?></h2>
		<p><?php echo esc_html( $role_approver_p ); ?></p>

		<h2><?php esc_html_e( 'End Users', 'dantian-policy-management' ); ?></h2>
		<p><?php echo esc_html( $role_users_p ); ?></p>

		<h1><?php esc_html_e( 'Compliance and Review', 'dantian-policy-management' ); ?></h1>
		<p><?php echo esc_html( $compliance_p ); ?></p>

		<div class="appendix-separator"><?php esc_html_e( 'Appendix A — Reference Documents', 'dantian-policy-management' ); ?></div>
		<table>
			<tr>
				<th><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></th>
				<th><?php esc_html_e( 'Reference', 'dantian-policy-management' ); ?></th>
			</tr>
			<tr>
				<td><?php esc_html_e( 'Information Security Policy', 'dantian-policy-management' ); ?></td>
				<td>POL-IT-001</td>
			</tr>
			<tr>
				<td><?php esc_html_e( 'Code of Conduct', 'dantian-policy-management' ); ?></td>
				<td>POL-HR-001</td>
			</tr>
			<tr>
				<td><?php esc_html_e( 'Data Privacy Procedure', 'dantian-policy-management' ); ?></td>
				<td>PROC-DP-001</td>
			</tr>
		</table>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Pick a document to render the sample PDF for.
	 *
	 * The most-recent published `document` the current user can view, or
	 * null when they can view none of the newest few — the caller then
	 * renders the synthetic demo post. Never a document the user cannot view.
	 *
	 * @return \WP_Post|null
	 */
	private function find_sample_document(): ?\WP_Post {
		$candidates = get_posts(
			array(
				// F2-19 — on an install that remapped the CPT slug this literal
				// matched nothing, so the template preview silently fell back to
				// the synthetic demo instead of the user's own document, which is
				// the entire point of the preview.
				'post_type'   => Content_Keys::document(),
				'dpma_apply_visibility' => false, // System query: a sample for the template preview.
				'post_status' => 'publish',
				'numberposts' => 10,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);
		if ( empty( $candidates ) ) {
			return null;
		}
		if ( class_exists( __NAMESPACE__ . '\\Visibility' ) ) {
			$visibility = Visibility::instance();
			foreach ( $candidates as $candidate ) {
				if ( $visibility->user_can_view( $candidate->ID ) ) {
					return $candidate;
				}
			}
		}
		// F-S32-02 — no fallback to a document the user cannot view, not even for
		// an administrator: the site decides whether admins bypass audiences
		// (dpma_user_bypasses_audience), and a fallback would print the gated
		// document's real title and metadata in the preview. With nothing
		// viewable the caller renders the synthetic demo post.
		return null;
	}

	/**
	 * Whether the PDF engine (Dompdf) is available.
	 *
	 * Dompdf is bundled via Composer and materialised at build time, so this is
	 * effectively always true on a correctly packaged install. It returns false
	 * only when the vendor directory is missing (the guardrail behind the C1
	 * empty-vendor lesson), letting calling surfaces degrade gracefully instead
	 * of fatalling.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		return class_exists( '\\Dpma\\Dompdf_Renderer' ) && ( new \Dpma\Dompdf_Renderer() )->is_available();
	}

	/**
	 * Whether the PDF engine's files are shipped, without loading them.
	 *
	 * For a surface that only decides whether to OFFER a PDF (the sidebar link on
	 * every document view). {@see self::is_available()} answers "can I render?" and
	 * pays for it: it loads Composer's autoloader and Dompdf, the cost the lazy
	 * vendor loading exists to avoid. A caller that goes on to render keeps
	 * is_available(); if the files are present but the class still fails to load,
	 * the download handler refuses through is_available() as it always has.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function is_installed(): bool {
		static $installed = null;

		if ( null === $installed ) {
			$installed = file_exists( DPMA_PLUGIN_DIR . 'vendor-prefixed/autoload.php' )
				&& file_exists( DPMA_PLUGIN_DIR . 'vendor-prefixed/dompdf/dompdf/src/Dompdf.php' );
		}

		return $installed;
	}

	/**
	 * Handle document PDF download requests
	 *
	 * F-S32-04 — a visitor's request carries no nonce. The link is printed on
	 * every document view, which a page cache stores and serves to everyone; a
	 * nonce for user 0 has no session token, so it was the same for every
	 * visitor, protected none of them, and broke every cached link once it
	 * expired. The download is a read: the route parameters only pick which
	 * document to render, and visibility plus the rate limit gate it. A
	 * signed-in member's link carries a nonce (see {@see get_document_pdf_url()}),
	 * verified before anything is served, because their download is attributed
	 * to them in the audit trail.
	 *
	 * @return void
	 */
	public function maybe_download_document_pdf(): void {
		if ( ! Request::public_has( 'dpma_download_pdf' ) ) {
			return;
		}

		$post_id = Request::public_id( 'dpma_pdf_post' );
		if ( 0 === $post_id ) {
			return;
		}

		if ( is_user_logged_in() ) {
			$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';
			if ( ! wp_verify_nonce( $nonce, 'dpma_download_pdf_' . $post_id ) ) {
				wp_die( esc_html__( 'Invalid download request.', 'dantian-policy-management' ), '', array( 'response' => 403 ) );
			}
		}

		$post = get_post( $post_id );
		$this->die_if_download_denied( $post instanceof \WP_Post ? $this->download_denial_status( $post ) : 404 );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		// F2-04 — abuse guard, AFTER the cheap checks so a throttled caller has
		// still had its permissions (and a member's nonce) verified, and BEFORE
		// the expensive one.
		//
		// Why this endpoint needs one: for a `public`-confidentiality document
		// user_can_view() returns true anonymously, and a visitor's link carries
		// no nonce (F-S32-04), so one URL is valid for EVERY anonymous client.
		// Each hit then runs the full Dompdf pipeline, in up to two layout
		// passes: the first render of an input
		// probes its page total and only repeats lay out once (see
		// {@see Dompdf_Renderer::render_with_page_total()}). The cache and the
		// remembered total do not protect this endpoint, because an attacker can
		// vary the input, and every new input costs both passes. That is an
		// unauthenticated, cheaply-triggered, CPU- and memory-heavy endpoint: a
		// trivial loop saturates PHP workers.
		//
		// Scoped per document as well as per IP, so throttling one document
		// cannot deny the rest of the corpus. Tighter than the browsing default
		// because each request is expensive; a human clicking Download does not
		// approach 10 in five minutes.
		//
		// F-S22-04 — signed-in members are limited too, under their own per-user
		// bucket. They used to be exempt on the grounds that the
		// dpma_pdf_downloads audit trail made them accountable, but that trail is
		// off by default (dpma_enable_pdf_download_tracking), and a member's
		// render costs the server exactly what a visitor's does. Their ceiling is
		// looser — 30 per document per five minutes is far beyond anyone reading
		// — and is checked for every download, cached or not, so the limit does
		// not depend on how the render cache treats members.
		$over_limit = is_user_logged_in()
			? Rate_Limit::exceeded( 'pdf', (string) $post_id, 30, 5 * MINUTE_IN_SECONDS )
			: Rate_Limit::anonymous_exceeded( 'pdf', (string) $post_id, 10, 5 * MINUTE_IN_SECONDS );
		if ( $over_limit ) {
			wp_die(
				esc_html__( 'Too many download requests. Please wait a few minutes and try again.', 'dantian-policy-management' ),
				'',
				array( 'response' => 429 )
			);
		}

		// Generate and serve PDF. The gate above has already run, so serve
		// directly rather than evaluating it a second time.
		$this->serve_document_pdf( $post, true );
	}

	/**
	 * End the request with the HTTP error for a denied download.
	 *
	 * @param int $denial Status from {@see download_denial_status()}: 0 allows the download.
	 * @return void
	 */
	private function die_if_download_denied( int $denial ): void {
		if ( 404 === $denial ) {
			wp_die( esc_html__( 'Document not found.', 'dantian-policy-management' ), '', array( 'response' => 404 ) );
		}
		if ( 403 === $denial ) {
			wp_die( esc_html__( 'You do not have permission to download this document.', 'dantian-policy-management' ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * F18-02 — the document's related documents the current viewer may see,
	 * in the author's order: published documents passing
	 * {@see Visibility::user_can_view()}.
	 *
	 * The one reader for Appendix A and its render-cache key, so the bytes and
	 * the key cannot disagree.
	 *
	 * @param \WP_Post $post Document.
	 * @return int[]
	 */
	private function visible_related_ids( \WP_Post $post ): array {
		return Related_Documents::visible_ids( (int) $post->ID );
	}

	/**
	 * F18-06 — whether the current viewer may download this post as a PDF.
	 *
	 * The download URL carries any post ID, so the post itself must be a
	 * published document (any other published post or page is "not found"),
	 * the viewer must be able to read it, and a password-protected document
	 * must have been unlocked — the PDF is the whole body, which core's
	 * password withholds. A form-type document has no PDF (its page offers no
	 * Download PDF button, {@see Document_Template::is_form_type()}), so a
	 * viewer who may read it gets "not found"; one who may not still gets 403,
	 * so the answer never tells an outsider the document is a form.
	 *
	 * @param \WP_Post $post Requested post.
	 * @return int 0 when the download may proceed, else the HTTP status to deny with.
	 */
	public function download_denial_status( \WP_Post $post ): int {
		$document_cpt = Content_Keys::document();
		if ( 'publish' !== $post->post_status || $document_cpt !== $post->post_type ) {
			return 404;
		}

		if ( ! Visibility::instance()->user_can_view( (int) $post->ID ) || post_password_required( $post ) ) {
			return 403;
		}

		if ( Document_Template::is_form_type( (int) $post->ID ) ) {
			return 404;
		}

		return 0;
	}

	/**
	 * Render and stream a document PDF, then exit.
	 *
	 * Whether the render is recorded as a download is a parameter of the render,
	 * not a global switch: a real download is logged (when tracking is on), a
	 * template-sample preview is not.
	 *
	 * Private: the caller has already run the access gate
	 * ({@see download_denial_status()}). The admin template preview is the one
	 * deliberate bypass.
	 *
	 * @param \WP_Post $post   The document post.
	 * @param bool     $record Whether to log this render as a download.
	 * @return void
	 */
	private function serve_document_pdf( \WP_Post $post, bool $record ): void {
		if ( ! $this->is_available() ) {
			wp_die( esc_html__( 'PDF generation is not available. Please contact the site administrator.', 'dantian-policy-management' ), '', array( 'response' => 503 ) );
		}

		$s        = $this->get_export_settings();
		$version  = $this->get_document_version( $post->ID );
		$title    = $post->post_title . ( $version ? " {$version}" : '' );
		$filename = $this->build_pdf_filename( $post, $version );

		// Branded single-document render via Dompdf: the active template supplies
		// its running header/footer (and cover, when requested) as HTML/CSS chrome
		// around the document body assembled by build_document_html().
		// F2-04 (residual) — serve a cached render when this one carries no
		// per-user attribution. A branded render takes up to two Dompdf layout
		// passes (the first render of an input probes its page total; see
		// {@see Dompdf_Renderer::render_with_page_total()}), and a hit skips the
		// render entirely. The download is still logged: the cache changes how
		// the bytes are produced, never whether the access is recorded.
		$renderer   = $this->document_renderer( $s, $post->ID );
		$cache_path = $this->pdf_cache_path( $post, (string) ( $s['template_id'] ?? '' ), (string) $version );
		$cached     = '' !== $cache_path ? self::read_cached_pdf( $cache_path ) : null;

		if ( null !== $cached ) {
			if ( $record ) {
				$this->log_download( $post->ID );
			}

			// The footer's "Exported …" line was fixed when these bytes were
			// rendered, so the filename takes its date from the same moment.
			// Naming a days-old render with today's date made one file state
			// two different dates about when it was produced.
			$renderer->stream_bytes( $cached['bytes'], $this->build_pdf_filename( $post, $version, $cached['rendered_at'] ), 'attachment' );
			exit;
		}

		if ( $record ) {
			$this->log_download( $post->ID );
		}

		// F-S40-02 — each branch builds the branded HTML once and renders once. A render
		// that fails is not retried in the same request: the second pass would run the
		// same layout under the same memory and time limits.
		if ( '' !== $cache_path ) {
			// Cacheable: render to bytes through the public string renderer (the same
			// helper and renderer recipe; its body gate repeats this endpoint's, cheaply),
			// persist, then stream through the same path the uncached branch uses, so the
			// response headers cannot diverge. The download endpoint is that method's
			// own Free caller (H-A2).
			$bytes = $this->generate_document_pdf_string( $post );

			if ( null === $bytes || '' === $bytes ) {
				wp_die( esc_html__( 'PDF generation is not available. Please contact the site administrator.', 'dantian-policy-management' ), '', array( 'response' => 503 ) );
			}

			// pdf_cache_path() resolved the directory through Private_Storage::dir(),
			// which created and guarded it.
			self::write_cached_pdf( $cache_path, $bytes );
			$renderer->stream_bytes( $bytes, $filename, 'attachment' );
			exit;
		}

		// Uncacheable (attributed) render — stream directly.
		$doc = $this->build_branded_pdf_html( $post, $s );
		$renderer->generate_pdf( $doc['html'], $filename, $title, 'D', 'portrait', $doc['css'], self::build_download_info( $post->ID ) );
		exit;
	}

	/**
	 * Assemble the full branded PDF as a single HTML document for Dompdf.
	 *
	 * The body — masthead, metadata, content, version history, appendices — comes
	 * from build_document_html(). This method adds the running header and footer
	 * that the legacy engine drew imperatively, expressed as Dompdf
	 * position:fixed chrome repeated on every page, plus @page margins and the
	 * CSS page counters.
	 *
	 * @param \WP_Post $post The document post.
	 * @param array    $s    Resolved export settings from get_export_settings().
	 * @return array{html: string, css: string} Complete HTML document + its author stylesheet.
	 */
	private function build_branded_pdf_html( \WP_Post $post, array $s ): array {
		$template = $this->active_template();

		// Each template supplies its own running header/footer (and, when a cover
		// page is requested, its cover) as HTML/CSS via get_dompdf_chrome().
		$meta = array(
			'title'           => $post->post_title,
			'version'         => $this->get_document_version( $post->ID ),
			'logo_path'       => (string) ( $s['header_image_path'] ?? '' ),
			'org_legal_name'  => (string) ( $s['org_legal_name'] ?? '' ),
			'reg_id_label'    => (string) ( $s['reg_id_label'] ?? '' ),
			'reg_id'          => (string) ( $s['reg_id'] ?? '' ),
			'confidentiality' => $this->get_document_confidentiality( $post->ID ),
			'brand'           => sanitize_hex_color( (string) ( $s['brand_primary'] ?? '' ) ) ?: '#0073aa',
			'export_datetime' => (string) ( $s['export_datetime'] ?? '' ),
			'site_name'       => (string) ( $s['site_name'] ?? '' ),
			'site_url'        => (string) ( $s['site_url'] ?? '' ),
		);

		// When a cover page is requested, prepare its data here (the only place
		// with both $post and resolved settings) and hand it to the template via
		// $meta['cover']. The template owns the cover's visual design and returns
		// it as $chrome['cover']; templates stay pure presentation (no DB reads).
		if ( ! empty( $s['cover_page'] ) ) {
			$meta['cover'] = $this->build_cover_data( $post, $s );
		}

		$chrome = $template->get_dompdf_chrome( $meta );
		// Suppress the body masthead when a cover page carries the title + metadata.
		$body = $this->build_document_html( $post, get_option( 'dpma_pdf_header_content', '' ), ! empty( $s['cover_page'] ) );

		// Shared chrome: page box, default body font, and the per-page counter that
		// the renderer's page total ({{DPMA_PAGES}}, resolved by
		// {@see Dompdf_Renderer::render_with_page_total()}) pairs with. The template
		// supplies its own header/footer markup, styling and page margins. The
		// document body stylesheet loads AFTER the chrome CSS, preserving the
		// cascade order the old head-style/body-style layout produced.
		$margin = isset( $chrome['page_margin'] ) ? (string) $chrome['page_margin'] : Default_Template::PAGE_MARGIN;

		// F-S22-03 — the saved per-document footer is one more running block, below
		// the template's own chrome in the markup and above its footer on the page.
		// It is not a template slot: the block is template-independent, so it
		// reaches every template, extension templates included.
		$doc_footer = self::build_document_footer(
			(string) get_option( 'dpma_pdf_footer_content', '' ),
			array(
				'title'   => $post->post_title,
				'version' => (string) $meta['version'],
				'date'    => (string) $meta['export_datetime'],
				'site'    => (string) $meta['site_name'],
			)
		);

		$css = self::page_box_css( $margin )
			. ( isset( $chrome['css'] ) ? (string) $chrome['css'] : '' )
			. $doc_footer['css']
			. $this->get_document_css();

		// The cover (when present) is an absolutely-positioned, high-z-index block
		// that paints over the fixed header/footer on page 1 (it carries its own
		// zero-height page break to send the body to page 2). Margins stay uniform
		// so the running chrome survives on pages 2+.
		//
		// No inline-style markup is built here: the CSS above travels alongside the
		// HTML and is registered through Dompdf's Stylesheet API by the renderer
		// (Dompdf_Renderer::make_instance() → Stylesheet::load_css()).
		$html = '<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>'
			. ( isset( $chrome['header'] ) ? (string) $chrome['header'] : '' )
			. ( isset( $chrome['footer'] ) ? (string) $chrome['footer'] : '' )
			. $doc_footer['html']
			. ( isset( $chrome['cover'] ) ? (string) $chrome['cover'] : '' )
			. $body . '</body></html>';

		return array(
			'html' => $html,
			'css'  => $css,
		);
	}

	/**
	 * The saved "PDF Footer Content" as a running block repeated on every page.
	 *
	 * The saved HTML is sanitised with the post allowlist minus `<img>` (as the
	 * header is: the engine fetches no remote images), then the placeholders the
	 * setting documents are substituted. `{page}` is the per-page CSS counter and
	 * `{pages}` the token {@see Dompdf_Renderer} replaces with the real total. The
	 * other values are text and are escaped; their `{` is written as an entity so a
	 * value (a document title is user input) can neither forge the page-total token
	 * nor spell a placeholder. The substitution is one strtr() pass, so a value is
	 * never itself scanned for placeholders.
	 *
	 * The block is positioned by the stylesheet (no inline style): fixed in the
	 * bottom margin, its lower edge at the top of the template footer's band, so it
	 * stacks above the template's footer rather than over it.
	 *
	 * @param string               $raw  The saved footer HTML.
	 * @param array<string,string> $vars Values for {title}, {version}, {date}, {site}.
	 * @return array{html: string, css: string} Both empty when the footer has no content.
	 */
	private static function build_document_footer( string $raw, array $vars ): array {
		$allowed = wp_kses_allowed_html( 'post' );
		unset( $allowed['img'] );
		$clean = trim( wp_kses( $raw, $allowed ) );

		if ( '' === trim( wp_strip_all_tags( $clean ) ) ) {
			return array(
				'html' => '',
				'css'  => '',
			);
		}

		$pairs = array(
			'{page}'  => '<span class="dpma-pageno"></span>',
			'{pages}' => '{{DPMA_PAGES}}',
		);
		foreach ( array( 'title', 'version', 'date', 'site' ) as $name ) {
			$pairs[ '{' . $name . '}' ] = str_replace( '{', '&#123;', esc_html( (string) ( $vars[ $name ] ?? '' ) ) );
		}

		return array(
			'html' => '<div id="dpma-df">' . strtr( $clean, $pairs ) . '</div>',
			'css'  => '#dpma-df{position:fixed;bottom:-9mm;left:0;right:0;max-height:8mm;overflow:hidden;font-size:7pt;line-height:1.2;color:#666666;text-align:center;}'
				. '#dpma-df p{margin:0;padding:0;}',
		);
	}

	/**
	 * Shared page-box CSS for a branded PDF: the template's page margin, the
	 * default body font and the per-page counter.
	 *
	 * The margin is declared `!important` because of how Dompdf builds the page
	 * rule. This CSS is registered through Stylesheet::load_css() before
	 * render(), and render() then loads Dompdf's user-agent sheet, whose
	 * `@page{margin:1.2cm}` is merged into the same page rule last-wins with no
	 * regard to origin. A normal author declaration therefore loses to the UA
	 * default and every template lays out at 12 mm; `!important` is the cascade's
	 * own way for an author rule to beat it. PdfPageMarginWinsTest renders this
	 * and checks the margin lands.
	 *
	 * The margin comes from {@see PDF_Template_Interface::get_dompdf_chrome()}, a
	 * public contract extensions implement, so it is validated here where it is spliced
	 * into CSS: only 1-4 space-separated lengths (non-negative number + mm, cm, in, pt
	 * or px) are accepted. Anything else (`20mm !important` would void the
	 * declaration and silently restore the 12 mm default; a `;` or `}` would break out
	 * of the block) is replaced by the default template's margin and reported.
	 *
	 * @param string $margin The template's `@page` margin shorthand.
	 * @return string CSS.
	 */
	private static function page_box_css( string $margin ): string {
		$margin = trim( $margin );
		if ( ! preg_match( '/^\d+(?:\.\d+)?(?:mm|cm|in|pt|px)(?:\s+\d+(?:\.\d+)?(?:mm|cm|in|pt|px)){0,3}$/', $margin ) ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html( sprintf( 'PDF template page_margin "%s" is not 1-4 CSS lengths (mm, cm, in, pt, px); the default margin was used.', $margin ) ),
				'1.0.0'
			);
			$margin = Default_Template::PAGE_MARGIN;
		}
		$margin = (string) preg_replace( '/\s+/', ' ', $margin );

		return '@page{margin:' . $margin . ' !important;}'
			. 'body{font-family:"DejaVu Sans",sans-serif;}'
			. '.dpma-pageno:after{content:counter(page);}';
	}

	/**
	 * Document-body stylesheet for the PDF, as plain CSS.
	 *
	 * Interpolates only the two sanitize_hex_color()-validated brand colours.
	 * Registered via Dompdf's Stylesheet API by the renderer — never emitted
	 * as an inline style block.
	 *
	 * @return string
	 */
	private function get_document_css(): string {
		$brand_primary   = sanitize_hex_color( get_option( 'dpma_brand_colour_primary', '#0073aa' ) ) ?: '#0073aa';
		$brand_secondary = sanitize_hex_color( get_option( 'dpma_brand_colour_secondary', '#005a87' ) ) ?: '#005a87';

		return $this->get_document_pdf_stylesheet( $brand_primary, $brand_secondary );
	}

	/**
	 * Whether the field table ticks a field for the PDF.
	 *
	 * The one question both the cover and the body's metadata block ask. A legacy
	 * flat-array configuration, or none at all, exports every field.
	 *
	 * @param array<mixed> $meta_config The `dpma_frontend_document_meta_fields` option.
	 * @param string       $field_key   Field key, such as 'owner' or 'version_history'.
	 * @return bool
	 */
	private function field_exported( array $meta_config, string $field_key ): bool {
		if ( empty( $meta_config ) || ( isset( $meta_config[0] ) || array_values( $meta_config ) === $meta_config ) ) {
			return true;
		}
		return ! empty( $meta_config[ $field_key ]['pdf_export'] );
	}

	/**
	 * Assemble cover-page data for the Dompdf branded path.
	 *
	 * Returns the document-type label, the governance metadata rows, and the
	 * resolved boilerplate statement — the same fields the legacy cover
	 * drew imperatively. Templates lay these out in their own visual style via
	 * $meta['cover'] in get_dompdf_chrome(); this keeps the data sourcing in one
	 * place and out of the presentation layer.
	 *
	 * @param \WP_Post $post Document being exported.
	 * @param array    $s    Resolved export settings.
	 * @return array{doc_type:string,rows:array<int,array{0:string,1:string}>,boilerplate:string}
	 */
	private function build_cover_data( \WP_Post $post, array $s ): array {
		$type_tax = Content_Keys::document_type();
		$doc_type = '';
		if ( taxonomy_exists( $type_tax ) ) {
			$terms = get_the_terms( $post, $type_tax );
			if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
				$doc_type = $terms[0]->name;
			}
		}

		$version = $this->get_document_version( $post->ID );

		$status = self::status_label( (string) $post->post_status );

		$effective   = get_post_meta( $post->ID, 'dpma_effective_from', true );
		$next_review = get_post_meta( $post->ID, 'dpma_next_review_date', true );
		$owner_slug  = sanitize_text_field( (string) get_post_meta( $post->ID, 'dpma_document_owner', true ) );

		$owner_display = '';
		if ( $owner_slug ) {
			$owner_roles   = get_option( 'dpma_document_owner_roles', array() );
			$owner_display = isset( $owner_roles[ $owner_slug ] ) ? $owner_roles[ $owner_slug ] : $owner_slug;
		}

		// Approved By + Approval Date from the most recent changelog entry. The
		// approver is a person, so the name is shown only to viewers who may see
		// staff details — the same gate as the document page (SP-22); the row is
		// omitted otherwise. The approval date is not a person and always shows.
		$staff_visible    = Document_Template::viewer_may_see_staff_details();
		$approved_display = '';
		$approved_note    = '';
		$approved_date    = '';
		$changelog        = get_post_meta( $post->ID, 'dpma_changelog', true );
		if ( is_array( $changelog ) && ! empty( $changelog ) ) {
			usort( $changelog, array( self::class, 'compare_changelog_newest_first' ) );
			$latest = $changelog[0];
			if ( $staff_visible ) {
				if ( ! empty( $latest['approved_by'] ) && is_numeric( $latest['approved_by'] ) ) {
					$u = get_userdata( (int) $latest['approved_by'] );
					if ( $u ) {
						$approved_display = $u->display_name;
					}
				}
				// D0079 — a self-approval reads as one here too. F-03 — a version
				// that names no approver says why (no approver configured, the
				// emailed link, published without approval), as the history does.
				$approved_note = Meta_Fields::decision_channel_label( (array) $latest );
				if ( '' === $approved_display && '' !== $approved_note ) {
					$approved_display = $approved_note;
					$approved_note    = '';
				}
			}
			if ( ! empty( $latest['date'] ) ) {
				$approved_date = dpma_format_stored_date( $latest['date'] );
			}
		}

		$confidentiality = $this->get_document_confidentiality( $post->ID );

		// The field table's "PDF Export" column decides which governance rows the cover
		// draws, as it does for the body. Approved By and Approval Date have no field of
		// their own: they are the newest version-history entry, so they follow it.
		$meta_config     = get_option( 'dpma_frontend_document_meta_fields', array() );
		$meta_config     = is_array( $meta_config ) ? $meta_config : array();
		$exports_history = $this->field_exported( $meta_config, 'version_history' );

		$rows = array();
		if ( $version && $this->field_exported( $meta_config, 'version' ) ) {
			$rows[] = array( __( 'Version', 'dantian-policy-management' ), $version );
		}
		$rows[] = array( __( 'Status', 'dantian-policy-management' ), $status );
		if ( $effective && $this->field_exported( $meta_config, 'effective_from' ) ) {
			$rows[] = array( __( 'Effective Date', 'dantian-policy-management' ), dpma_format_stored_date( $effective ) );
		}
		if ( $next_review && $this->field_exported( $meta_config, 'next_review' ) ) {
			$rows[] = array( __( 'Review Date', 'dantian-policy-management' ), dpma_format_stored_date( $next_review ) );
		}
		if ( $owner_display && $this->field_exported( $meta_config, 'owner' ) ) {
			$rows[] = array( __( 'Document Owner', 'dantian-policy-management' ), $owner_display );
		}
		if ( $approved_display && $exports_history ) {
			if ( '' !== $approved_note ) {
				$approved_display = sprintf(
					/* translators: 1: name of the approver, 2: how it was approved, such as "Self-approved". */
					__( '%1$s (%2$s)', 'dantian-policy-management' ),
					$approved_display,
					$approved_note
				);
			}
			$rows[] = array( __( 'Approved By', 'dantian-policy-management' ), $approved_display );
		}
		if ( $approved_date && $exports_history ) {
			$rows[] = array( __( 'Approval Date', 'dantian-policy-management' ), $approved_date );
		}
		if ( $confidentiality ) {
			$rows[] = array( __( 'Confidentiality', 'dantian-policy-management' ), $confidentiality );
		}

		$boilerplate = '';
		if ( ! empty( $s['boilerplate'] ) ) {
			$org         = ( $s['org_legal_name'] ?? '' ) ?: ( $s['site_name'] ?? '' );
			$boilerplate = wp_strip_all_tags( str_replace( '{org_name}', $org, (string) $s['boilerplate'] ) );
		}

		return array(
			'doc_type'    => $doc_type,
			'rows'        => $rows,
			'boilerplate' => $boilerplate,
		);
	}

	/**
	 * The reader-facing label for a document's post status, for the cover.
	 *
	 * The plugin's own wording for the common statuses; any other status takes core's
	 * translated label. An unknown slug is shown as it is, never capitalised into
	 * English text that no translation can reach.
	 *
	 * @param string $status Post status slug.
	 * @return string
	 */
	private static function status_label( string $status ): string {
		$map = array(
			'publish' => __( 'Active', 'dantian-policy-management' ),
			'draft'   => __( 'Draft', 'dantian-policy-management' ),
			'pending' => __( 'Pending Review', 'dantian-policy-management' ),
			'private' => __( 'Private', 'dantian-policy-management' ),
		);
		if ( isset( $map[ $status ] ) ) {
			return $map[ $status ];
		}

		$object = get_post_status_object( $status );

		return ( is_object( $object ) && '' !== (string) $object->label ) ? (string) $object->label : $status;
	}

	/**
	 * The reader-facing label for a version-history change type.
	 *
	 * The same translated labels the on-page version history shows, from one map:
	 * major, minor, patch, and 'rollback' as "Restored"; anything else reads as minor.
	 *
	 * @param string $type Stored change type.
	 * @return string
	 */
	private static function version_type_label( string $type ): string {
		return Document_Template::version_type_badge( $type )['label'];
	}

	/**
	 * Comparator for usort(): changelog entries newest first, by their stored date.
	 *
	 * The one ordering the cover (whose Approved By / Approval Date come from the
	 * newest entry) and the Version History section share. Entries from the same
	 * instant (two versions approved on one day) order by version, newest version
	 * first, as the version history on the document page does.
	 *
	 * @param array $a Changelog entry.
	 * @param array $b Changelog entry.
	 * @return int
	 */
	private static function compare_changelog_newest_first( array $a, array $b ): int {
		$by_date = self::changelog_entry_timestamp( $b ) <=> self::changelog_entry_timestamp( $a );
		if ( 0 !== $by_date ) {
			return $by_date;
		}

		return version_compare( (string) ( $b['version'] ?? '0' ), (string) ( $a['version'] ?? '0' ) );
	}

	/**
	 * The instant a changelog entry's stored date names, for ordering.
	 *
	 * The entry's `date` goes through {@see Clock::stored_instant()}, the one rule
	 * for a stored day or datetime.
	 * Anything unparseable sorts as the oldest.
	 *
	 * @param array $entry Changelog entry.
	 * @return int Unix timestamp, or 0 when the date is missing or unparseable.
	 */
	private static function changelog_entry_timestamp( array $entry ): int {
		return Clock::stored_instant( (string) ( $entry['date'] ?? '' ) ) ?? 0;
	}

	/**
	 * Build HTML for document PDF
	 *
	 * @param \WP_Post $post The document post.
	 * @return string HTML content.
	 */
	private function build_document_html( \WP_Post $post, string $header_content_override = '', bool $skip_masthead = false ): string {
		// F-S22-02 — the one body renderer: the content filters see this post as
		// the global post, a body that embeds itself cannot recurse, and a locked
		// body yields core's password form, never the content.
		$content = Content_Gate::body_html( $post );
		$version = $this->get_document_version( $post->ID );

		// Get custom header. The per-document footer is not part of the body: it is
		// a running block, drawn by build_branded_pdf_html() on every page.
		$header_content = $header_content_override !== ''
			? $header_content_override
			: get_option( 'dpma_pdf_header_content', '' );

		// Sanitize header HTML, then strip inline images (rendered logo comes from the template chrome)
		if ( ! empty( $header_content ) ) {
			// Sanitise and strip every <img> in one parser-correct pass (F4-002):
			// wp_kses with the post allowlist minus 'img' removes all image tags —
			// the PDF engine can't embed SVG and must not fetch remote images —
			// instead of regex-on-markup.
			$allowed_header_html = wp_kses_allowed_html( 'post' );
			unset( $allowed_header_html['img'] );
			$header_content = wp_kses( $header_content, $allowed_header_html );
		}

		// Get metadata using proper dpma_ prefixed keys.
		$meta_config = get_option( 'dpma_frontend_document_meta_fields', array() );
		$meta_config = is_array( $meta_config ) ? $meta_config : array();

		// Build exportable meta rows.
		$pdf_meta_rows = array();

		if ( $this->field_exported( $meta_config, 'version' ) && $version ) {
			$pdf_meta_rows[] = array(
				'label' => __( 'Version:', 'dantian-policy-management' ),
				'value' => $version,
			);
		}

		$effective_from = get_post_meta( $post->ID, 'dpma_effective_from', true );
		if ( $this->field_exported( $meta_config, 'effective_from' ) && $effective_from ) {
			$pdf_meta_rows[] = array(
				'label' => __( 'Effective Date:', 'dantian-policy-management' ),
				'value' => dpma_format_stored_date( $effective_from ),
			);
		}

		$next_review = get_post_meta( $post->ID, 'dpma_next_review_date', true );
		if ( $this->field_exported( $meta_config, 'next_review' ) && $next_review ) {
			$pdf_meta_rows[] = array(
				'label' => __( 'Next Review:', 'dantian-policy-management' ),
				'value' => dpma_format_stored_date( $next_review ),
			);
		}

		$owner_slug = get_post_meta( $post->ID, 'dpma_document_owner', true );
		if ( $this->field_exported( $meta_config, 'owner' ) && $owner_slug ) {
			$owner_roles   = get_option( 'dpma_document_owner_roles', array() );
			$owner_display = isset( $owner_roles[ $owner_slug ] ) ? $owner_roles[ $owner_slug ] : $owner_slug;
			$assignments   = get_option( 'dpma_document_owner_assignments', array() );
			$owner_user_id = isset( $assignments[ $owner_slug ] ) ? absint( $assignments[ $owner_slug ] ) : 0;
			// The role label always shows; the person's name only to viewers who
			// may see staff details, as on the document page (SP-22).
			if ( $owner_user_id && Document_Template::viewer_may_see_staff_details() ) {
				$owner_user = get_userdata( $owner_user_id );
				if ( $owner_user ) {
					$owner_display = sprintf(
						/* translators: 1: a person's display name, 2: the document owner role label */
						_x( '%1$s (%2$s)', 'document owner: name and role', 'dantian-policy-management' ),
						$owner_user->display_name,
						$owner_display
					);
				}
			}
			$pdf_meta_rows[] = array(
				'label' => __( 'Document Owner:', 'dantian-policy-management' ),
				'value' => $owner_display,
			);
		}

		// Regulatory frameworks are rendered as Appendix B — collected here for use later.
		$framework_terms_for_appendix = array();
		$framework_tax               = '';
		if ( $this->field_exported( $meta_config, 'regulatory_frameworks' ) && get_option( 'dpma_enable_regulatory_frameworks', false ) ) {
			$framework_tax = Content_Keys::regulatory_framework();
			if ( taxonomy_exists( $framework_tax ) ) {
				$fw_terms = get_the_terms( $post, $framework_tax );
				if ( ! is_wp_error( $fw_terms ) && ! empty( $fw_terms ) ) {
					$framework_terms_for_appendix = $fw_terms;
				}
			}
		}

		// The document stylesheet is NOT embedded here — build_branded_pdf_html()
		// carries it (get_document_css()) alongside the HTML, and the renderer
		// registers it via Dompdf's Stylesheet API. This buffer is body markup only.
		ob_start();
		?>

		<?php if ( ! empty( $header_content ) ) : ?>
		<div class="pdf-header">
			<?php
			// $header_content is admin-authored HTML, already run through wp_kses()
			// with <img> removed near the top of this method. wp_kses_post() here is
			// the escape at the point of output.
			echo wp_kses_post( $header_content );
			?>
		</div>
		<?php endif; ?>

		<?php
		// When a cover page is rendered (branded Dompdf path) it already carries the
		// title and the full governance metadata, so the body's leading title band
		// and meta summary are suppressed to avoid repeating them on the first body
		// page. Without a cover, the masthead is the document's header — keep it.
		if ( ! $skip_masthead ) :
			?>
		<h1><?php echo esc_html( $post->post_title ); ?></h1>

			<?php if ( ! empty( $pdf_meta_rows ) ) : ?>
		<table class="pdf-meta-table">
			<tr>
				<td>
					<?php foreach ( $pdf_meta_rows as $row ) : ?>
						<div class="meta-row">
							<strong><?php echo esc_html( $row['label'] ); ?></strong>
							<?php echo esc_html( $row['value'] ); ?>
						</div>
					<?php endforeach; ?>
				</td>
			</tr>
		</table>
				<?php
			endif;
		endif;
		?>

		<br>

		<div class="content-body">
			<?php
			// $content is document body HTML from Content_Gate::body_html() (the
			// the_content chain) at the top of this method. That filter chain does
			// not escape it: the wp_kses_post() call below is the escape at the
			// point of output.
			echo wp_kses_post( $content );
			?>
		</div>

		<?php
		// Version History section.
		if ( $this->field_exported( $meta_config, 'version_history' ) ) :
			$changelog = get_post_meta( $post->ID, 'dpma_changelog', true );
			if ( is_array( $changelog ) && ! empty( $changelog ) ) :
				// Sort by date descending.
				usort( $changelog, array( self::class, 'compare_changelog_newest_first' ) );
				// Respect version history mode: 'current' shows only the latest entry.
				$history_mode     = get_option( 'dpma_pdf_version_history_mode', 'full' );
				$changelog_to_show = 'current' === $history_mode ? array( $changelog[0] ) : $changelog;
				// Change descriptions are shown only to viewers who may see staff
				// details; for everyone else the cell is left empty, matching the
				// document page (SP-22).
				$descriptions_visible = Document_Template::viewer_may_see_staff_details();
				?>
				<h2><?php echo esc_html__( 'Version History', 'dantian-policy-management' ); ?></h2>
				<table>
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Version', 'dantian-policy-management' ); ?></th>
							<th><?php echo esc_html__( 'Date', 'dantian-policy-management' ); ?></th>
							<th><?php echo esc_html__( 'Type', 'dantian-policy-management' ); ?></th>
							<th><?php echo esc_html__( 'Description', 'dantian-policy-management' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $changelog_to_show as $entry ) : ?>
							<tr>
								<td><?php echo esc_html( $entry['version'] ?? '1.0' ); ?></td>
								<td><?php echo ! empty( $entry['date'] ) ? esc_html( dpma_format_stored_date( $entry['date'] ) ) : ''; ?></td>
								<td><?php echo esc_html( self::version_type_label( (string) ( $entry['type'] ?? 'minor' ) ) ); ?></td>
								<td>
									<?php echo $descriptions_visible ? esc_html( $entry['description'] ?? '' ) : ''; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		<?php endif; ?>

		<?php
		// Related Documents — Appendix A.
		if ( $this->field_exported( $meta_config, 'related_documents' ) ) :
			// F18-02 — only the related documents this viewer may see, the same
			// set the HTML template lists and the one the render cache is keyed
			// on (pdf_cache_path()).
			$related_posts = Related_Documents::visible_posts( (int) $post->ID );
			if ( ! empty( $related_posts ) ) :
				// Each row prints its version label: one keyed read of that meta key for the
				// whole list, not a meta query per related document.
				Visibility::instance()->prime_meta_keys( wp_list_pluck( $related_posts, 'ID' ), array( 'dpma_current_version' ) );
				?>
				<div class="appendix-separator"><?php echo esc_html__( 'Appendix A — Related Documents', 'dantian-policy-management' ); ?></div>
				<table>
					<thead>
						<tr>
							<th><?php echo esc_html__( 'Document Title', 'dantian-policy-management' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $related_posts as $related_post ) : ?>
							<?php
							$rel_ver  = $this->get_document_version( $related_post->ID );
							$rel_link = '<a href="' . esc_url( get_permalink( $related_post->ID ) ) . '">' . esc_html( $related_post->post_title ) . '</a>';
							// One format for the whole cell, so a translation can reorder the
							// title and the version (right-to-left languages). Both parts are
							// escaped above; wp_kses() on output keeps a translated format to a link.
							$rel_cell = '' !== $rel_ver
								? sprintf(
									/* translators: 1: linked related document title, 2: its version number */
									_x( '%1$s (%2$s)', 'related document: title and version', 'dantian-policy-management' ),
									$rel_link,
									esc_html( $rel_ver )
								)
								: $rel_link;
							?>
							<tr>
								<td>
									<?php echo wp_kses( $rel_cell, array( 'a' => array( 'href' => array() ) ) ); ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		<?php endif; ?>

		<?php if ( ! empty( $framework_terms_for_appendix ) ) : ?>
			<div class="appendix-separator"><?php echo esc_html__( 'Appendix B — Regulatory Frameworks', 'dantian-policy-management' ); ?></div>
			<ul>
				<?php foreach ( $framework_terms_for_appendix as $fw_term ) : ?>
					<?php
					/*
					 * Build the full ancestor chain for hierarchical taxonomies so the
					 * appendix shows the complete path from root to the assigned term.
					 * Example: "ISO 27001 — A.9 Access Control — A.9.1 Business
					 * Requirements — A.9.1.2 Access to Networks". Top-level terms
					 * (parent = 0) render as their bare name. Falls back gracefully
					 * to the bare term name if any ancestor lookup fails.
					 */
					$fw_display = $fw_term->name;
					if ( $fw_term->parent > 0 ) {
						$ancestor_ids = get_ancestors( $fw_term->term_id, $framework_tax, 'taxonomy' );
						if ( ! empty( $ancestor_ids ) ) {
							// get_ancestors() returns [immediate-parent, grandparent, …, root].
							// Reverse so we render root-first.
							$ancestor_ids = array_reverse( $ancestor_ids );
							$chain        = array();
							foreach ( $ancestor_ids as $ancestor_id ) {
								$ancestor_term = get_term( $ancestor_id, $framework_tax );
								if ( $ancestor_term && ! is_wp_error( $ancestor_term ) ) {
									$chain[] = $ancestor_term->name;
								}
							}
							$chain[]    = $fw_term->name;
							$fw_display = implode( ' — ', $chain );
						}
					}
					?>
					<li><?php echo esc_html( $fw_display ); ?></li>
				<?php endforeach; ?>
			</ul>
		<?php endif; ?>

		<?php
		$html = ob_get_clean();

		// F2-09/F2-05 — the h2 brand bar is now CSS, not a markup rewrite.
		//
		// This used to run preg_replace_callback( '/<h2[^>]*>(.*?)<\/h2>/si' )
		// over the assembled body and splice each heading into a hand-built
		// two-cell table. That is the pattern the project rules prohibit
		// outright, and the failure modes are concrete rather than theoretical:
		// `[^>]*` stops at the first `>` inside an attribute value, so
		// `<h2 data-x="a>b">` came out mangled; `(.*?)` with /s mis-pairs on
		// nested or unclosed headings; and any `<h2>` inside a `<pre>`/`<code>`
		// block in admin-authored policy content was silently converted into a
		// table. The same file had already been converted away from regex twice
		// (F4-001, F4-002) — this site was simply missed, because that sweep was
		// scoped by symptom rather than by grepping the file for preg_* on markup.
		//
		// WP_HTML_Tag_Processor cannot insert nodes, so the splice could not be
		// ported directly. Styling the heading in the stylesheet removes the
		// need to: see get_document_pdf_stylesheet(), which registers through
		// Dompdf's Stylesheet API. It also makes the bar template-overridable,
		// which the splice actively prevented.

		$html .= $this->take_declared_stamp( $post->ID );

		return $html;
	}

	/**
	 * Build the downloader-attribution stamp for confidential/restricted documents.
	 *
	 * Appended to the end of the PDF document body at generation time so a
	 * file shared onward identifies who downloaded it and when. Deterrence
	 * and source attribution only — the stamp is croppable; the
	 * dpma_pdf_downloads log remains the authoritative record.
	 *
	 * No stamp is produced when there is no logged-in user (cron/CLI/guest
	 * generation has no downloader identity) or when the document's
	 * effective confidentiality tier is below 'confidential'. Unset meta
	 * inherits the site default level, matching the editor metabox.
	 *
	 * Public static so an extension's PDF builder can reuse it. The markup is
	 * class-based; a builder with its own stylesheet appends
	 * download_stamp_css() to it.
	 *
	 * @param int $post_id Document post ID.
	 * @return string Stamp HTML, or '' when no stamp applies.
	 */
	public static function build_download_stamp( int $post_id ): string {
		$user_id = get_current_user_id();
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		// Still resolved: the dpma_pdf_download_stamp filter passes $tier to its
		// consumers, so it is part of a published contract even though the gate
		// below now asks render_is_attributed() rather than testing it inline.
		$tier    = self::resolve_effective_tier( $post_id );
		$html    = '';

		if ( self::render_is_attributed( $post_id ) && $user ) {
			// Display name only — deliberately NOT user_login (half a credential
			// pair that must not travel in files) and NOT the numeric ID (meaningless
			// to readers, adds no deterrence). Machine resolution lives in the
			// DPMA_DownloadedById Info-dictionary entry and the download log.
			$stamp = sprintf(
				/* translators: 1: user display name, 2: download date and time. */
				__( 'Downloaded by %1$s on %2$s.', 'dantian-policy-management' ),
				$user->display_name,
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) )
			);

			// Class only: its rule is download_stamp_css(), carried by the
			// document stylesheet (BL-SBF-2).
			$html = '<div class="dpma-download-stamp">' . esc_html( $stamp ) . '</div>';
		}

		/**
		 * Filter the downloader-attribution stamp appended to document PDF bodies.
		 *
		 * Fires for every document PDF render, including tiers the built-in
		 * gate skips ($html is '' there), so a site can broaden stamping to
		 * all non-public tiers or disable it entirely by returning ''.
		 *
		 * @param string $html    Stamp markup, '' when no stamp applies.
		 * @param int    $post_id Document post ID.
		 * @param int    $user_id Downloading user ID (0 = none).
		 * @param string $tier    Effective confidentiality tier.
		 */
		return wp_kses_post( apply_filters( 'dpma_pdf_download_stamp', $html, $post_id, $user_id, $tier ) );
	}

	/**
	 * The stylesheet rule for the markup build_download_stamp() returns.
	 *
	 * The stamp carries a class, not a style attribute: Dompdf has no
	 * WordPress enqueue API, so a PDF's CSS travels beside its HTML and is
	 * registered through Dompdf's Stylesheet API (Dompdf_Renderer). Free's
	 * document stylesheet includes this rule; a builder that appends the stamp
	 * to a document styled by its own stylesheet appends this rule to that
	 * stylesheet, so the stamp looks the same in every PDF.
	 *
	 * @since 1.0.0
	 *
	 * @return string Plain CSS — no markup.
	 */
	public static function download_stamp_css(): string {
		return '.dpma-download-stamp{margin-top:18px;padding-top:6px;border-top:1px solid #cccccc;font-size:8pt;color:#888888;}';
	}

	/**
	 * Build the PDF Info-dictionary provenance entries for a document render.
	 *
	 * Companion to build_download_stamp(): the visible stamp survives printing
	 * but dies with a cropped last page; Info-dictionary metadata survives the
	 * crop but dies on print or a deliberate scrub — together they raise the
	 * effort needed to launder a leaked file. Same confidentiality gate as the
	 * stamp for the personal keys, but this channel additionally carries the
	 * numeric user ID: it is the unambiguous machine key for duplicate display
	 * names, and it is display-noise the visible stamp deliberately omits.
	 * user_login never appears in either channel. The non-personal document
	 * keys (version, tier) are embedded for every render as currency checks;
	 * cron/CLI renders (no user) get those document keys only.
	 *
	 * Public static so an extension's PDF builder can reuse it.
	 *
	 * @param int $post_id Document post ID.
	 * @return array<string,string> Info entries (label => value) for
	 *                              Dompdf_Renderer::generate_pdf()'s $info.
	 */
	public static function build_download_info( int $post_id ): array {
		$user_id = get_current_user_id();
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		$tier    = self::resolve_effective_tier( $post_id );

		$info = array(
			'DPMA_DocumentVersion' => (string) get_post_meta( $post_id, 'dpma_current_version', true ),
			'DPMA_Confidentiality' => $tier,
		);

		if ( self::render_is_attributed( $post_id ) && $user ) {
			$info['DPMA_DownloadedBy']   = (string) $user->display_name;
			$info['DPMA_DownloadedById'] = (string) $user_id;
			$info['DPMA_DownloadedAt']   = gmdate( 'c' ); // UTC ISO 8601 — machine key; the visible stamp carries site-local time.
		}

		/**
		 * Filter the PDF Info-dictionary provenance entries for a document render.
		 *
		 * Return an empty array to embed nothing, or add/remove entries.
		 * Empty values are skipped by the renderer.
		 *
		 * @param array  $info    Info entries (label => value).
		 * @param int    $post_id Document post ID.
		 * @param int    $user_id Downloading user ID (0 = none).
		 * @param string $tier    Effective confidentiality tier.
		 */
		$info = apply_filters( 'dpma_pdf_download_info', $info, $post_id, $user_id, $tier );

		return is_array( $info ) ? $info : array();
	}

	/**
	 * Whether this render will carry per-user attribution.
	 *
	 * The visible download stamp and the `DPMA_DownloadedBy*` Info-dictionary
	 * entries are gated on the same condition, and the output cache below has to
	 * respect exactly the same one — so it is stated once here rather than
	 * repeated three times and left to drift.
	 *
	 * An attributed render is unique to one user at one moment and must NEVER be
	 * cached: doing so would hand User B a PDF stamped with User A's name and
	 * download time, which is both a disclosure and a corruption of the evidence
	 * the stamp exists to provide.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	private static function render_is_attributed( int $post_id ): bool {
		if ( get_current_user_id() <= 0 ) {
			return false;
		}

		return in_array(
			self::resolve_effective_tier( $post_id ),
			array( 'confidential', 'restricted' ),
			true
		);
	}

	/**
	 * The filesystem the render cache is read and written through.
	 *
	 * @return \WP_Filesystem_Base|null Null when WP_Filesystem cannot be initialised;
	 *                                  the render is then simply not cached.
	 */
	private static function cache_fs(): ?\WP_Filesystem_Base {
		global $wp_filesystem;

		if ( ! ( $wp_filesystem instanceof \WP_Filesystem_Base ) ) {
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			WP_Filesystem();
		}

		return $wp_filesystem instanceof \WP_Filesystem_Base ? $wp_filesystem : null;
	}

	/**
	 * Read a cached render.
	 *
	 * A file that does not end in the PDF end-of-file marker was cut short (by an
	 * earlier, non-atomic writer or a full disk) and is treated as a miss, so a
	 * truncated PDF is never served to every later reader.
	 *
	 * @param string $path Absolute cache path from pdf_cache_path().
	 * @return array{bytes:string,rendered_at:int}|null Null on a miss.
	 */
	private static function read_cached_pdf( string $path ): ?array {
		$fs = self::cache_fs();
		if ( null === $fs || ! $fs->is_file( $path ) ) {
			return null;
		}

		$bytes = $fs->get_contents( $path );
		if ( ! is_string( $bytes ) || '' === $bytes || false === strpos( substr( $bytes, -1024 ), '%%EOF' ) ) {
			return null;
		}

		return array(
			'bytes'       => $bytes,
			'rendered_at' => (int) $fs->mtime( $path ),
		);
	}

	/**
	 * Write a render into the cache atomically.
	 *
	 * Written to a temporary sibling, then renamed over the target: a concurrent
	 * reader sees the old file, no file, or the whole new one, never half of it.
	 * Two requests that miss together write identical bytes for the same key, so
	 * whichever rename lands last is correct.
	 *
	 * @param string $path  Absolute cache path from pdf_cache_path().
	 * @param string $bytes Rendered PDF bytes.
	 */
	private static function write_cached_pdf( string $path, string $bytes ): void {
		if ( null === self::cache_fs() ) {
			return;
		}

		// The render of a gated document is as private as the document; the staging
		// name is per request, so two requests that miss together do not share one.
		Private_Storage::put_private( $path, $bytes, $path . '.' . wp_generate_password( 8, false ) . '.tmp' );
	}

	/**
	 * Whether the filtered stamp and Info entries leave a render viewer-independent.
	 *
	 * A non-empty stamp is viewer-specific by default (the built-in stamp is empty
	 * unless it names the downloader, and only a filter can make it otherwise). Info
	 * is checked against an allowlist of the document-level keys the built-in builder
	 * emits for every render; any other key (the downloader keys, or one a filter
	 * added such as Author) is treated as viewer-specific. Fail closed: an unknown key
	 * costs a cache hit, never a disclosure.
	 *
	 * @param string              $stamp Filtered stamp markup.
	 * @param array<string,mixed> $info  Filtered Info-dictionary entries.
	 * @return bool
	 */
	private static function is_cacheable_after_filters( string $stamp, array $info ): bool {
		if ( '' !== $stamp ) {
			return false;
		}

		return array() === array_diff( array_keys( $info ), array( 'DPMA_DocumentVersion', 'DPMA_Confidentiality' ) );
	}

	/**
	 * F-S22-01 — whether the document body renders the same for every viewer.
	 *
	 * False when the body contains a registered shortcode (the scan core's own
	 * shortcode parser matches), a block with bindings (they resolve at render, from
	 * a source that can read the viewer, on a static block too), or a dynamic block
	 * (one with a render callback, which runs at request time) that is not in
	 * {@see self::VIEWER_NEUTRAL_BLOCKS}. Fail closed: a dynamic block nobody has
	 * reviewed costs a fresh render, never another viewer's bytes. Inner blocks are
	 * always walked, so an allowlisted parent does not vouch for what it holds.
	 * Bracketed prose that names no registered shortcode, and static blocks, stay
	 * neutral.
	 *
	 * @param \WP_Post $post Document.
	 * @return bool
	 */
	private static function body_is_viewer_neutral( \WP_Post $post ): bool {
		global $shortcode_tags;

		$content = (string) $post->post_content;

		// A link to a document or FAQ a signed-out visitor may not open renders
		// per reader ({@see Content_Link_Guard}): a member's copy keeps the real
		// address, which must not reach the next (anonymous) reader.
		if ( Content_Link_Guard::has_guarded_links( $content ) ) {
			return false;
		}

		if ( ! empty( $shortcode_tags ) && false !== strpos( $content, '[' )
			&& 1 === preg_match( '/' . get_shortcode_regex() . '/', $content ) ) {
			return false;
		}

		if ( ! has_blocks( $content ) ) {
			return true;
		}

		$registry = \WP_Block_Type_Registry::get_instance();
		$pending  = parse_blocks( $content );
		while ( array() !== $pending ) {
			$block = array_pop( $pending );
			if ( ! empty( $block['attrs']['metadata']['bindings'] ) ) {
				return false;
			}
			$name = $block['blockName'] ?? null;
			if ( is_string( $name ) && ! in_array( $name, self::VIEWER_NEUTRAL_BLOCKS, true ) ) {
				$type = $registry->get_registered( $name );
				if ( $type instanceof \WP_Block_Type && $type->is_dynamic() ) {
					return false;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				array_push( $pending, ...$block['innerBlocks'] );
			}
		}

		return true;
	}

	/**
	 * F2-04 (residual) — absolute path for a cacheable render, or '' when the
	 * render must not be cached.
	 *
	 * **The finding proposed keying on (post_id, template_id, version). That key
	 * is not safe on its own**, because it does not capture the reader: a
	 * confidential or restricted document rendered for a logged-in user embeds
	 * that user's display name and download time in the body AND the PDF
	 * metadata. Caching on the proposed key alone would serve one person's
	 * attribution stamp to the next. Attributed renders are therefore excluded
	 * entirely rather than keyed per-user — a per-user cache of a
	 * per-*timestamp* artefact would never hit anyway.
	 *
	 * What remains is precisely the traffic worth caching: anonymous and
	 * unclassified/internal downloads, which are the repeat, cheaply-triggered,
	 * expensive-to-render case the F2-04 throttle was added to survive. Each of
	 * those renders takes up to two Dompdf layout passes: the first render of an
	 * input probes its page total for `{{DPMA_PAGES}}`, and repeats lay out once
	 * ({@see Dompdf_Renderer::render_with_page_total()}).
	 *
	 * The key includes the cache-version int, so invalidation is one
	 * `update_option()` — the M-4 pattern used by the hub and visibility caches —
	 * and stale files simply become unreachable rather than needing a sweep to
	 * be correct.
	 *
	 * @param \WP_Post $post        Document.
	 * @param string   $template_id Active template id.
	 * @param string   $version     Document version string.
	 * @return string Absolute path, or '' when this render is not cacheable.
	 */
	private function pdf_cache_path( \WP_Post $post, string $template_id, string $version ): string {
		if ( self::render_is_attributed( $post->ID ) ) {
			return '';
		}

		// F18-06 — a password-protected document is never written to the shared
		// render cache: its bytes are for whoever unlocked it, not for every
		// later request that reaches this path.
		if ( '' !== (string) $post->post_password ) {
			return '';
		}

		if ( ! (bool) apply_filters( 'dpma_pdf_output_cache_enabled', true, $post->ID ) ) {
			return '';
		}

		// F-S22-01 — the key below names every input the plugin itself renders,
		// but the body goes through `the_content`, and a shortcode, a bound block or
		// an unreviewed dynamic block in it can render for the CURRENT viewer
		// ([dpma_my_acknowledgements] lists this user's records). A logged-in render
		// of such a body is that viewer's, so it is rendered fresh rather than
		// cached. Anonymous renders stay cacheable: every anonymous visitor is
		// the same viewer, and they are the cheaply-triggered traffic the cache
		// exists for (F2-04). The
		// user ID is deliberately NOT added to the key: a per-user cache would
		// almost never hit and would still trust filters the key cannot see.
		if ( get_current_user_id() > 0 && ! self::body_is_viewer_neutral( $post ) ) {
			return '';
		}

		// The built-in tier gate above cannot see the attribution FILTERS: a site that
		// broadens stamping to internal documents (the documented use of
		// dpma_pdf_download_stamp) would otherwise have "Downloaded by Alice" cached
		// and served to the next reader. Decide on what the render will actually
		// carry, after the filters have run.
		if ( ! self::is_cacheable_after_filters( self::build_download_stamp( $post->ID ), self::build_download_info( $post->ID ) ) ) {
			return '';
		}

		$dir = Private_Storage::dir( 'pdf-cache' );
		if ( '' === $dir ) {
			return '';
		}

		// A change made earlier in this request moves the version before it is keyed.
		self::flush_pdf_cache_version();

		$key = implode(
			'|',
			array(
				(int) get_option( self::PDF_CACHE_VERSION_OPTION, 1 ),
				(int) $post->ID,
				$template_id,
				$version,
				// Tier affects the visible confidentiality marking (F2-06), so it
				// is part of the identity of the bytes even when unattributed.
				self::resolve_effective_tier( $post->ID ),
				// The cover page and the version-history mode change the bytes
				// as much as the template does. Keyed as well as bumped on
				// change, so a render made under different settings (a preview,
				// say) can never be mistaken for this one.
				(int) (bool) get_option( 'dpma_pdf_cover_page', false ),
				(string) get_option( 'dpma_pdf_version_history_mode', 'full' ),
				// F-S22-03 — the per-document footer is drawn on every page. Keyed
				// as well as bumped on change, so a PDF cached before the footer
				// was drawn at all is never served in place of this render.
				'footer:' . hash( 'sha256', (string) get_option( 'dpma_pdf_footer_content', '' ) ),
				// F18-02 — Appendix A lists only the related documents this
				// viewer may see, so that set is part of the bytes too. Keyed on
				// the rendered input, not on the viewer's role: peers who see the
				// same set share one file. (No inner hash: the whole key is
				// HMAC'd below.)
				'rel:' . implode( ',', $this->visible_related_ids( $post ) ),
				// F-3 — the body's links to documents this viewer may not open are
				// rewritten for them, so that set is part of the bytes: a link
				// whose target becomes restricted later renders afresh.
				'links:' . implode( ',', Content_Link_Guard::guarded_targets( (string) $post->post_content ) ),
				// SP-22 — staff names and change descriptions are rendered only
				// for viewers who may see staff details, so whether this render
				// carries them is part of the bytes. Keyed on the predicate's
				// result, like the related set above: an anonymous request is
				// never served a logged-in render, or the reverse.
				'staff:' . (int) Document_Template::viewer_may_see_staff_details(),
				// S50-03 — the dates, owner and version log printed on the page. Keyed
				// on the values, so a write outside a post save (owner attestation,
				// a bulk import) cannot leave a superseded date in a cached file.
				'meta:' . hash(
					'sha256',
					(string) wp_json_encode(
						array_map(
							static fn( string $meta_key ) => get_post_meta( $post->ID, $meta_key, true ),
							self::RENDERED_META_KEYS
						)
					)
				),
			)
		);

		// C-1 (Blocker): every component above is a small integer or a
		// finite-vocabulary slug and no secret was mixed in, so a plain hash of
		// $key was DERIVABLE by anyone who could enumerate post IDs — on nginx/
		// IIS, which ignore the Apache .htaccess in this directory, that made a
		// governed PDF fetchable by computing its path. Private_Storage's own
		// unguessable-name invariant is what makes that .htaccess acceptable at
		// all; keying the hash with the site salt restores it here: the path
		// stays O(1)-derivable on-site (no lookup table, no schema change) but
		// is uncomputable off-site without wp_salt().
		return $dir . hash_hmac( 'sha256', $key, wp_salt( 'nonce' ) ) . '.pdf';
	}

	/**
	 * Invalidate every cached PDF in O(1).
	 *
	 * Hooked to published-document changes and to the settings that change how a PDF renders
	 * (branding, template, cover, boilerplate). Bumping a version the cache key
	 * embeds beats deleting files: it is one write, it cannot half-fail, and the
	 * orphans are unreachable immediately rather than after a sweep.
	 *
	 * The bump is recorded here and written once per request, at shutdown
	 * (flush_pdf_cache_version()): an import, a bulk edit or a settings save fires
	 * this once per document, term or option, and one write moves the version
	 * exactly as far as the many did. The key reader flushes first, so nothing in
	 * the request that made a change can read the version from before it.
	 */
	public static function bump_pdf_cache_version(): void {
		self::$cache_version_dirty = true;

		// Shutdown has begun: a callback added now may not run, so write now.
		if ( did_action( 'shutdown' ) ) {
			self::flush_pdf_cache_version();
			return;
		}

		if ( ! has_action( 'shutdown', array( __CLASS__, 'flush_pdf_cache_version' ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'flush_pdf_cache_version' ) );
		}
	}

	/**
	 * Write the cache version if a change this request moved it.
	 *
	 * Runs at shutdown; also called wherever the version is read or the cached
	 * files are about to be deleted, so those never see the version from before
	 * the change. Does nothing when no change is pending.
	 *
	 * @return void
	 */
	public static function flush_pdf_cache_version(): void {
		if ( ! self::$cache_version_dirty ) {
			return;
		}
		self::$cache_version_dirty = false;

		$version = (int) get_option( self::PDF_CACHE_VERSION_OPTION, 1 );
		// Not autoloaded (PF-F29-2): this is rewritten on every document save,
		// profile edit and rendered-option change, and read only when a PDF is
		// served. An autoloaded row rode in alloptions on every request, and each
		// write invalidated that whole blob.
		update_option( self::PDF_CACHE_VERSION_OPTION, $version + 1, false );
	}

	/**
	 * Drop every cached PDF after a person's data was erased.
	 *
	 * A cached render can show the person's name (as a document owner or a
	 * version's approver). The version bump makes every cached file
	 * unreachable at once; the files themselves are deleted too, so the name
	 * does not stay on disk until gc_pdf_cache()'s retention window ends. A
	 * purge or retention sweep (user ID 0) removes log rows no PDF renders, so
	 * it leaves the cache alone. An erasure with no account also reports user 0;
	 * {@see flush_after_privacy_request()} covers that one.
	 *
	 * Hooked to `dpma_personal_data_erased`.
	 *
	 * @since 1.0.0
	 *
	 * @param string $store_id Store whose records were erased (unused).
	 * @param int    $user_id  The person erased (0 for a purge or sweep).
	 * @return void
	 */
	public static function flush_after_erasure( $store_id = '', $user_id = 0 ): void {
		unset( $store_id );
		if ( (int) $user_id <= 0 ) {
			return;
		}
		self::purge_cache_after_erasure();
	}

	/**
	 * Drop every cached PDF once a personal-data erasure request has finished.
	 *
	 * Core fires `wp_privacy_personal_data_erased` once per completed individual
	 * erasure request (Tools > Erase Personal Data), whether or not the person had
	 * an account, and never for a bulk purge. That makes it the signal for an
	 * email-only erasure, which the plugin's own `dpma_personal_data_erased` hook
	 * reports as user 0 and so cannot distinguish from a purge.
	 *
	 * @since 1.0.0
	 *
	 * @param int $request_id The privacy request post ID (unused).
	 * @return void
	 */
	public static function flush_after_privacy_request( $request_id = 0 ): void {
		unset( $request_id );
		self::purge_cache_after_erasure();
	}

	/**
	 * Make every cached render unreachable and delete the files.
	 *
	 * Written now, not at shutdown: the files are deleted right away.
	 *
	 * @return void
	 */
	private static function purge_cache_after_erasure(): void {
		self::bump_pdf_cache_version();
		self::flush_pdf_cache_version();
		self::delete_cached_files( PHP_INT_MAX );
	}

	/**
	 * Delete cached renders (and leftover temporary files) last written before a time.
	 *
	 * Scoped to `*.pdf` and `*.tmp`, so the directory's guard files
	 * (index.php/index.html/.htaccess) are untouched.
	 *
	 * @param int $before Unix time; files modified before it are deleted.
	 * @return void
	 */
	private static function delete_cached_files( int $before ): void {
		$dir = Private_Storage::dir( 'pdf-cache' );
		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}

		// `.tmp` too: a request killed between writing and renaming leaves its
		// temporary file behind.
		foreach ( array_merge( (array) glob( $dir . '*.pdf' ), (array) glob( $dir . '*.tmp' ) ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) && filemtime( $file ) < $before ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Whether a taxonomy is one the PDF renders (document type, regulatory framework).
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return bool
	 */
	private static function is_rendered_taxonomy( string $taxonomy ): bool {
		return in_array(
			$taxonomy,
			array(
				Content_Keys::document_type(),
				Content_Keys::regulatory_framework(),
			),
			true
		);
	}

	/**
	 * Invalidate the cache when a term of a rendered taxonomy is renamed or deleted.
	 *
	 * Hooked to `edited_term` and `delete_term`. Term names appear on the cover and in
	 * Appendix B; neither change touches a document, so save_post never fires.
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $tt_id    Term taxonomy ID.
	 * @param mixed $taxonomy Taxonomy slug.
	 */
	public static function bump_on_term_change( $term_id = 0, $tt_id = 0, $taxonomy = '' ): void {
		if ( is_string( $taxonomy ) && self::is_rendered_taxonomy( $taxonomy ) ) {
			self::bump_pdf_cache_version();
		}
	}

	/**
	 * Invalidate the cache when a document is published, edited while published,
	 * or leaves publish.
	 *
	 * Hooked to `transition_post_status`, which core fires on every post update
	 * including publish to publish. Drafts, auto-drafts and pending or private
	 * saves are never rendered, so they change no cached PDF. A document leaving
	 * publish still bumps: it drops out of other documents' appendices.
	 *
	 * @param mixed $new_status New post status.
	 * @param mixed $old_status Old post status.
	 * @param mixed $post       Post object.
	 */
	public static function bump_on_document_transition( $new_status = '', $old_status = '', $post = null ): void {
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}
		if ( is_object( $post ) && isset( $post->post_type ) && Content_Keys::document() === $post->post_type ) {
			self::bump_pdf_cache_version();
		}
	}

	/**
	 * Invalidate the cache when a published document's terms are assigned outside a post save.
	 *
	 * Hooked to `set_object_terms`, which also covers REST and programmatic assignment.
	 * A draft's terms are not rendered, and its later publish bumps through
	 * {@see bump_on_document_transition()}; the new status is already written when
	 * core sets terms during a save.
	 *
	 * F-S22-02 — a write that leaves the document's terms as they were is ignored:
	 * block-editor and REST saves re-set unchanged terms on every save. The previous
	 * set arrives as `$old_tt_ids`; when a caller omits it the change is assumed.
	 *
	 * @param mixed $object_id  Object ID.
	 * @param mixed $terms      Terms as passed by the caller.
	 * @param mixed $tt_ids     Term taxonomy IDs.
	 * @param mixed $taxonomy   Taxonomy slug.
	 * @param mixed $append     Whether the terms were appended to the existing ones.
	 * @param mixed $old_tt_ids Term taxonomy IDs before the write, or null when unknown.
	 */
	public static function bump_on_object_terms( $object_id = 0, $terms = array(), $tt_ids = array(), $taxonomy = '', $append = false, $old_tt_ids = null ): void {
		if ( ! is_string( $taxonomy ) || ! self::is_rendered_taxonomy( $taxonomy ) ) {
			return;
		}

		if ( is_array( $tt_ids ) && is_array( $old_tt_ids ) ) {
			$new_ids = array_map( 'intval', $tt_ids );
			$old_ids = array_map( 'intval', $old_tt_ids );
			if ( $append ) {
				// An append changes the set only by the terms it adds.
				if ( array() === array_diff( $new_ids, $old_ids ) ) {
					return;
				}
			} else {
				sort( $new_ids );
				sort( $old_ids );
				if ( $new_ids === $old_ids ) {
					return;
				}
			}
		}

		if ( 'publish' === get_post_status( (int) $object_id ) ) {
			self::bump_pdf_cache_version();
		}
	}

	/**
	 * Invalidate the cache when a user's display name changes.
	 *
	 * Hooked to `profile_update`. The cover prints the owner's and the approver's
	 * display name; a rename touches no document. Other profile edits are ignored.
	 *
	 * @param mixed $user_id       User ID.
	 * @param mixed $old_user_data The user as it was before the update.
	 */
	public static function bump_on_profile_update( $user_id = 0, $old_user_data = null ): void {
		$user = get_userdata( (int) $user_id );
		if ( ! $user || ! is_object( $old_user_data ) ) {
			return;
		}

		if ( (string) $user->display_name !== (string) ( $old_user_data->display_name ?? '' ) ) {
			self::bump_pdf_cache_version();
		}
	}

	/**
	 * Delete cached renders older than the retention window.
	 *
	 * Version bumps make stale files unreachable but do not reclaim their disk,
	 * so this is the eviction half. Hooked to an existing daily cron rather than
	 * a new one.
	 */
	public static function gc_pdf_cache(): void {
		/**
		 * Filter how long a cached PDF is retained.
		 *
		 * @param int $seconds Retention window.
		 */
		$max_age = (int) apply_filters( 'dpma_pdf_cache_max_age', 7 * DAY_IN_SECONDS );

		self::delete_cached_files( time() - max( HOUR_IN_SECONDS, $max_age ) );
	}

	/**
	 * Resolve a document's effective confidentiality tier key.
	 *
	 * Unset meta inherits the site default level, matching the editor metabox
	 * default — conservative for governance: an unclassified document on a
	 * restricted-default site is treated as restricted. Returns the tier KEY
	 * ('public'|'internal'|'confidential'|'restricted'); the display LABEL
	 * lives in get_document_confidentiality().
	 *
	 * @param int $post_id Document post ID.
	 * @return string Effective tier key.
	 */
	private static function resolve_effective_tier( int $post_id ): string {
		$tier = sanitize_key( (string) get_post_meta( $post_id, 'dpma_confidentiality', true ) );
		if ( '' === $tier ) {
			$tier = sanitize_key( (string) get_option( 'dpma_default_confidentiality_level', 'restricted' ) );
		}
		return $tier;
	}

	/**
	 * Build the structured PDF filename for a document.
	 *
	 * Format: {OrgLegalName}_{OrgCode}_{DocType}_{DocTitle}_v{Version}_{YYYYMMDD}.pdf
	 * Sections whose source option is empty are omitted.
	 *
	 * @param \WP_Post $post      Document post.
	 * @param string   $version   Resolved version string (e.g. 'v1.2').
	 * @param int      $timestamp Unix time the served bytes were rendered; 0 = now. A cached
	 *                            render passes its own time so the filename and the
	 *                            footer's export line name the same moment.
	 * @return string Filename with .pdf extension.
	 */
	protected function build_pdf_filename( \WP_Post $post, string $version, int $timestamp = 0 ): string {
		$s     = $this->get_export_settings();
		$parts = array();

		if ( ! empty( $s['org_legal_name'] ) ) {
			$parts[] = $s['org_legal_name'];
		}
		if ( ! empty( $s['reg_id'] ) ) {
			$parts[] = $s['reg_id'];
		}

		$type_tax   = Content_Keys::document_type();
		$type_terms = get_the_terms( $post, $type_tax );
		if ( $type_terms && ! is_wp_error( $type_terms ) ) {
			$parts[] = $type_terms[0]->name;
		}

		$parts[] = $post->post_title;

		if ( ! empty( $version ) ) {
			$parts[] = ( 'v' === substr( $version, 0, 1 ) ) ? $version : 'v' . $version;
		}

		$parts[] = self::filename_date( $timestamp );

		return sanitize_file_name( implode( '_', $parts ) ) . '.pdf';
	}

	/**
	 * The date segment of a PDF filename.
	 *
	 * The SITE's calendar date, the same clock as the footer's "Exported …" line: the
	 * UTC date put a different day in the name than in the footer for hours either
	 * side of midnight on any site away from UTC.
	 *
	 * @param int $timestamp Unix time the bytes were rendered; 0 = now.
	 * @return string Date as YYYYMMDD.
	 */
	private static function filename_date( int $timestamp ): string {
		return (string) wp_date( 'Ymd', $timestamp > 0 ? $timestamp : time() );
	}

	/**
	 * Get document version
	 *
	 * @param int $post_id Post ID.
	 * @return string Version string or empty.
	 */
	protected function get_document_version( int $post_id ): string {
		// dpma_current_version is the canonical version string maintained by
		// the versioning system whenever a changelog entry is saved or a rollback
		// occurs. Reading it directly avoids any key/sort ambiguity in the log.
		$version = get_post_meta( $post_id, 'dpma_current_version', true );
		if ( ! is_string( $version ) || '' === $version ) {
			return '';
		}
		$ver = preg_replace( '/[^0-9\.]/', '', $version );
		return $ver ? 'v' . $ver : '';
	}

	/**
	 * Get PDF download URL for a document
	 *
	 * @param int $post_id Post ID.
	 * @return string Download URL.
	 */
	public function get_document_pdf_url( int $post_id ): string {
		$args = array(
			'dpma_download_pdf' => '1',
			'dpma_pdf_post'     => $post_id,
		);
		// F-S32-04 — only a signed-in member's link is signed. A visitor's copy is
		// printed into a page that a cache serves to everyone, where a nonce
		// protects no one and goes stale ({@see maybe_download_document_pdf()}).
		if ( is_user_logged_in() ) {
			$args['_wpnonce'] = wp_create_nonce( 'dpma_download_pdf_' . $post_id );
		}
		return add_query_arg( $args, get_permalink( $post_id ) );
	}

	/**
	 * Generate a document PDF and return it as a string (not streamed).
	 *
	 * Reuses the same rendering pipeline as maybe_download_document_pdf() but
	 * returns the raw PDF bytes (Dompdf 'S' mode) through
	 * {@see render_document_bytes()}. The download endpoint's cacheable branch
	 * calls this method too, so both renders share one recipe.
	 *
	 * @param \WP_Post $post The document post.
	 * @return string|null Raw PDF bytes, or null on failure or when the current
	 *                     user may not read the body ({@see Content_Gate::may_render_body()}).
	 */
	public function generate_document_pdf_string( \WP_Post $post ): ?string {
		// F-S22-02 — this method is public; it asks the body predicate itself
		// rather than relying on the download endpoint's gate (download_denial_status()). A document the
		// current user may not read, or a password-protected one they have not
		// unlocked, is not rendered: null, as for any document that cannot be.
		if ( ! Content_Gate::may_render_body( $post ) ) {
			return null;
		}

		// Branded single-document render via Dompdf. The body (masthead, metadata,
		// content, version history, appendices) is HTML from build_document_html();
		// the active template's running header/footer (and cover, when requested)
		// become Dompdf fixed-position chrome.
		if ( ! $this->is_available() ) {
			return null;
		}

		$s = $this->get_export_settings();

		// The renderer first: it builds the download stamp the body then prints.
		$renderer = $this->document_renderer( $s, $post->ID );
		$doc      = $this->build_branded_pdf_html( $post, $s );
		$version  = $this->get_document_version( $post->ID );
		$title    = $post->post_title . ( $version ? " {$version}" : '' );
		$filename = $this->build_pdf_filename( $post, $version );

		return $this->render_document_bytes( $post, $doc, $filename, $title, $renderer );
	}

	/**
	 * The renderer for a branded document, set up for that document's render.
	 *
	 * The footer's "Exported …" time and the download stamp differ between renders but
	 * rarely change the layout, so both are declared volatile and the remembered page
	 * total is found again: by a repeat render a minute later (F-S32-01) and by the next
	 * reader of an attributed document (S50-02). The stamp is what made an attributed
	 * render look one-off; without it the document is the same for every reader. Only an
	 * integer is shared, and a stamp that does move a page break costs the renderer's
	 * corrective pass, so each reader's output is unchanged. A stamp built in a later
	 * minute than the body's would not match, so the stamp is built once, here, and the
	 * body prints that same string ({@see self::take_declared_stamp()}); a render that
	 * crosses a minute still declares what the page carries and leaves no key behind
	 * that nothing reads (RAPERF-S1-03). Call this before the body is built.
	 *
	 * The logo is the one local file the page embeds; the renderer's chroot is that file.
	 *
	 * @param array<string,mixed> $s       Resolved export settings from get_export_settings().
	 * @param int                 $post_id Document post ID.
	 * @return \Dpma\Dompdf_Renderer
	 */
	private function document_renderer( array $s, int $post_id ): \Dpma\Dompdf_Renderer {
		$stamp = self::build_download_stamp( $post_id );

		$this->declared_stamps[ $this->stamp_key( $post_id ) ] = $stamp;

		return ( new \Dpma\Dompdf_Renderer() )
			->with_volatile_text( (string) ( $s['export_datetime'] ?? '' ), $stamp )
			->with_local_files( (string) ( $s['header_image_path'] ?? '' ) );
	}

	/**
	 * The stamp the body of a document should print: the one {@see self::document_renderer()}
	 * declared for this reader, used once, or a fresh one when none was declared (a body
	 * built with no renderer, as a test or an extension may).
	 *
	 * @param int $post_id Document post ID.
	 * @return string Stamp HTML, or '' when no stamp applies.
	 */
	private function take_declared_stamp( int $post_id ): string {
		$key = $this->stamp_key( $post_id );

		if ( ! isset( $this->declared_stamps[ $key ] ) ) {
			return self::build_download_stamp( $post_id );
		}

		$stamp = $this->declared_stamps[ $key ];
		unset( $this->declared_stamps[ $key ] );

		return $stamp;
	}

	/**
	 * Key a declared stamp by what decides its text: the document and the reader.
	 *
	 * @param int $post_id Document post ID.
	 * @return string
	 */
	private function stamp_key( int $post_id ): string {
		return $post_id . '|' . get_current_user_id();
	}

	/**
	 * Render an already-built branded document to PDF bytes (Dompdf 'S' mode).
	 *
	 * The one place a document is rendered to a string. Its only caller is the
	 * public {@see generate_document_pdf_string()}, which keeps the body gate and
	 * is itself called by the download endpoint's cacheable branch once the
	 * download gate has passed.
	 *
	 * @param \WP_Post              $post     The document post.
	 * @param array                 $doc      Result of build_branded_pdf_html(): html + css.
	 * @param string                $filename Download filename (PDF metadata only in 'S' mode).
	 * @param string                $title    Document title metadata.
	 * @param \Dpma\Dompdf_Renderer $renderer Renderer already configured for this render.
	 * @return string|null Raw PDF bytes, or null when the renderer produced nothing.
	 */
	private function render_document_bytes( \WP_Post $post, array $doc, string $filename, string $title, \Dpma\Dompdf_Renderer $renderer ): ?string {
		return $renderer->generate_pdf( $doc['html'], $filename, $title, 'S', 'portrait', $doc['css'], self::build_download_info( $post->ID ) );
	}

	/**
	 * Log a PDF download event.
	 *
	 * Respects the dpma_enable_pdf_download_tracking option (off unless enabled).
	 * Writes a row to the dpma_pdf_downloads table when tracking is enabled.
	 *
	 * @param int $post_id Post ID of the downloaded document.
	 */
	protected function log_download( int $post_id ): void {
		if ( ! get_option( 'dpma_enable_pdf_download_tracking', false ) ) {
			return;
		}

		global $wpdb;

		$table = $wpdb->prefix . 'dpma_pdf_downloads';

		// Guard: table may not exist if upgrade has not run yet.
		if ( null === self::$downloads_table_exists ) {
			// Table-existence probe on the plugin-owned dpma_pdf_downloads custom table; memoized in a request-scoped static.
			self::$downloads_table_exists = dpma_owned_table_exists( $table );
		}

		if ( ! self::$downloads_table_exists ) {
			return;
		}

		$user = wp_get_current_user();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert into the plugin-owned dpma_pdf_downloads custom table via $wpdb->insert() (values parameterized by WP). No Core API for custom tables.
		$wpdb->insert(
			$table,
			array(
				'post_id'       => $post_id,
				'user_id'       => $user->ID,
				'user_role'     => View_Counter::primary_role( $user ),
				'downloaded_at' => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s' )
		);
	}

	/**
	 * The PDF template the branded render draws with.
	 *
	 * Public because the PDF Template settings card reads it to show what is in
	 * use. The render calls it on `$this`, so a subclass answers for it.
	 *
	 * @return PDF_Template_Interface
	 */
	public function active_template(): PDF_Template_Interface {
		return new Default_Template();
	}

	/**
	 * Resolve and cache all PDF export settings for this request.
	 *
	 * @return array<string,mixed>
	 */
	private function get_export_settings(): array {
		static $settings = null;
		if ( null !== $settings ) {
			return $settings;
		}

		// The active template. Its id is part of the render cache key, so a change
		// of template never serves a render made with another.
		$resolved_template = $this->active_template();

		// Branding is the site owner's data and is resolved for every template.
		$brand_primary = sanitize_hex_color( get_option( 'dpma_brand_colour_primary', '#0073aa' ) ) ?: '#0073aa';

		$header_image_id   = absint( get_option( 'dpma_pdf_header_image', 0 ) );
		$header_image_path = $header_image_id ? self::logo_print_path( $header_image_id ) : '';
		if ( empty( $header_image_path ) ) {
			$logo_id = (int) get_theme_mod( 'custom_logo' );
			if ( $logo_id ) {
				$header_image_path = self::logo_print_path( $logo_id );
			}
		}
		$org_legal_name = sanitize_text_field( (string) get_option( 'dpma_pdf_org_legal_name', '' ) );

		$settings = array(
			'brand_primary'           => $brand_primary,
			'header_image_path'       => $header_image_path,
			'org_legal_name'          => $org_legal_name,
			'reg_id_label'            => sanitize_text_field( (string) get_option( 'dpma_pdf_regulatory_id_label', '' ) ),
			'reg_id'                  => sanitize_text_field( (string) get_option( 'dpma_pdf_regulatory_id', '' ) ),
			'boilerplate'             => sanitize_textarea_field( (string) get_option( 'dpma_pdf_boilerplate', '' ) ),
			'cover_page'              => (bool) get_option( 'dpma_pdf_cover_page', false ),
			'template_id'             => $resolved_template->get_id(),
			'site_name'               => get_bloginfo( 'name' ),
			'site_url'                => get_bloginfo( 'url' ),
			// F2-03 — the footer's export timestamp. build_branded_pdf_html()
			// has always read $s['export_datetime'], but this array never set
			// it, so `?? ''` swallowed the gap and EVERY exported PDF's running
			// footer read "Exported  from Acme — https://acme.test" with a blank
			// date, on every page, whichever template rendered it.
			// The sample copy advertises an "auditor-ready footer line on every
			// page"; a compliance PDF that cannot evidence when it was produced
			// is not that.
			//
			// Site-local by design, unlike the stored timestamps: this is
			// human-facing display text rendered onto the page, read by whoever
			// holds the document, not a value anything compares or prunes
			// against (contrast F2-07).
			'export_datetime'         => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
		);

		return $settings;
	}

	/**
	 * The file to embed for a logo: the smallest sub-size that still prints sharply.
	 *
	 * Dompdf processes every source pixel on each cold render, whatever box the image
	 * lands in, so a full-size upload costs time and memory for detail no page shows. A
	 * sub-size is used only when the reader sees the same picture: at least
	 * {@see self::PDF_LOGO_PRINT_PX} wide, the original's format (WordPress can emit WebP
	 * sub-sizes, which Dompdf may not read) and the original's shape (a theme's size can
	 * be hard-cropped). Anything else keeps the original: an SVG, no metadata, an already
	 * small image, or offloaded media with no local sub-size.
	 *
	 * @param int $attachment_id Logo attachment ID.
	 * @return string Absolute path, or '' when the attachment has no file.
	 */
	private static function logo_print_path( int $attachment_id ): string {
		$original = (string) ( get_attached_file( $attachment_id ) ?: '' );
		if ( '' === $original ) {
			return '';
		}

		$metadata = wp_get_attachment_metadata( $attachment_id );
		if ( ! is_array( $metadata ) || empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) ) {
			return $original;
		}

		$original_width  = (int) ( $metadata['width'] ?? 0 );
		$original_height = (int) ( $metadata['height'] ?? 0 );
		if ( $original_width < 1 || $original_height < 1 ) {
			return $original;
		}

		$mime   = (string) get_post_mime_type( $attachment_id );
		$chosen = '';
		$least  = $original_width;
		foreach ( $metadata['sizes'] as $size ) {
			$width  = (int) ( $size['width'] ?? 0 );
			$height = (int) ( $size['height'] ?? 0 );
			if ( $width < self::PDF_LOGO_PRINT_PX || $width >= $least || $height < 1 || empty( $size['file'] ) ) {
				continue;
			}
			if ( $mime === ( $size['mime-type'] ?? '' ) && wp_image_matches_ratio( $original_width, $original_height, $width, $height ) ) {
				$chosen = (string) $size['file'];
				$least  = $width;
			}
		}

		if ( '' === $chosen ) {
			return $original;
		}

		// Sub-sizes sit beside the original, so only the stored name is taken.
		$path = path_join( dirname( $original ), wp_basename( $chosen ) );

		return file_exists( $path ) ? $path : $original;
	}

	/**
	 * Determine the confidentiality marking printed on a document's PDF.
	 *
	 * Resolves the tier through resolve_effective_tier() — unset meta inherits the
	 * site default level — and maps it to the translated marking. The public tier
	 * prints no marking.
	 *
	 * @param int $post_id Document post ID.
	 * @return string Marking label, or empty string for the public tier.
	 */
	private function get_document_confidentiality( int $post_id ): string {
		// F2-06 — resolve the tier through the SAME function the stamp and the
		// PDF Info dictionary use, so the visible marking cannot contradict the
		// invisible one.
		//
		// This used to read the meta directly and return '' when unset, with no
		// site-default fallback, while resolve_effective_tier() (added later for
		// the downloader stamp) did inherit dpma_default_confidentiality_level.
		// On the SHIPPED default — that option is 'restricted' — a document with
		// unset confidentiality therefore exported stamped as a restricted
		// download, carrying `DPMA_Confidentiality: restricted` in its metadata,
		// and with no classification marking on any page or on the cover. The
		// one marking a human reader would actually rely on was the one missing.
		//
		// 'public' maps to '' explicitly rather than by falling off the end of
		// the map: a genuinely public document should render no marking, and
		// that is a decision, not an accident of lookup.
		$tier = self::resolve_effective_tier( $post_id );

		$labels = array(
			'public'       => '',
			'internal'     => __( 'INTERNAL USE', 'dantian-policy-management' ),
			'confidential' => __( 'CONFIDENTIAL', 'dantian-policy-management' ),
			'restricted'   => __( 'RESTRICTED', 'dantian-policy-management' ),
		);

		return $labels[ $tier ] ?? '';
	}

	/**
	 * CSS for the document PDF template.
	 *
	 * Returns plain CSS — no HTML tags. The renderer registers it through
	 * Dompdf's Stylesheet API; it is never emitted as a style element and never
	 * sent to a browser. Brand colours are pre-validated by sanitize_hex_color()
	 * at the call site.
	 *
	 * @param string $brand_primary   Hex colour, e.g. "#0073aa".
	 * @param string $brand_secondary Hex colour, e.g. "#005a87".
	 * @return string
	 */
	private function get_document_pdf_stylesheet( string $brand_primary, string $brand_secondary ): string {
		return '
			h1 {
				font-size: 18px;
				margin: 14px 0 8px 0;
				padding: 6px 10px;
				background-color: ' . $brand_primary . ';
				color: #ffffff;
			}
			h2 {
				font-size: 15px;
				margin-top: 16px;
				margin-bottom: 8px;
				color: #1a1a1a;
				/* F2-05 — the brand bar, formerly spliced in as a two-cell
				   <table> by a regex over the rendered markup. h3 below already
				   proves padding-left renders correctly in this engine. */
				border-left: 4px solid ' . $brand_primary . ';
				padding-left: 12px;
			}
			h3 {
				font-size: 13px;
				margin-top: 12px;
				margin-bottom: 6px;
				padding-left: 14px;
				font-weight: bold;
				color: #333333;
			}
			p {
				margin: 0 0 8px 0;
				line-height: 1.6;
				font-size: 11px;
			}
			table {
				width: 100%;
				border-collapse: collapse;
				margin: 10px 0;
			}
			th, td {
				border: 1px solid #e0e0e0;
				padding: 5px 8px;
				text-align: left;
				font-size: 10px;
			}
			th {
				background-color: ' . $brand_primary . ';
				color: #ffffff;
				font-weight: bold;
			}
			tr:nth-child(even) td {
				background-color: #f5f8fc;
			}
			.pdf-header {
				background-color: #f9f9f9;
				padding: 10px;
				margin-bottom: 15px;
				border-bottom: 2px solid ' . $brand_primary . ';
				font-size: 10px;
			}
			.meta-info {
				background-color: #f9f9f9;
				padding: 10px;
				margin: 15px 0;
			}
			/* BL-SBF-2 — the metadata box in the body masthead, formerly inline
			   style attributes. Class selectors out-rank the table, th/td
			   rules above, as the inline declarations did. */
			.pdf-meta-table {
				width: 100%;
				border-collapse: collapse;
				border: none;
				margin: 15px 0;
			}
			.pdf-meta-table td {
				background-color: #f9f9f9;
				padding: 10px;
				border: none;
			}
			.meta-row {
				margin: 5px 0;
				font-size: 10px;
				line-height: 1.4;
			}
			.meta-row strong {
				color: ' . $brand_secondary . ';
				display: inline-block;
				min-width: 100px;
			}
			.appendix-separator {
				background-color: ' . $brand_primary . ';
				color: #ffffff;
				padding: 8px 10px;
				font-size: 14px;
				font-weight: bold;
				margin: 0;
				page-break-before: always;
			}
			ul, ol {
				margin: 8px 0 8px 15px;
			}
			li {
				margin-bottom: 4px;
				line-height: 1.5;
				font-size: 11px;
			}
		' . self::download_stamp_css();
	}
}
