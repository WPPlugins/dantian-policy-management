<?php
/**
 * Document Template Handler
 *
 * Renders single document views with:
 * - Two-column layout (sidebar + content)
 * - Sticky table of contents
 * - Version info block
 * - Changelog section
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Document_Template class
 */
class Document_Template {

	/**
	 * Single instance.
	 *
	 * @var Document_Template|null
	 */
	private static ?Document_Template $instance = null;

	/**
	 * Transient key prefix for the per-document acknowledgement aggregate.
	 *
	 * PERF-F23. Keyed per document and DELETED on the acknowledgement events
	 * below, rather than swept with a `LIKE '_transient_dpma_%'` pattern —
	 * F5-02 established that an unindexed trailing-wildcard DELETE over
	 * wp_options is itself the defect, and both events already carry the exact
	 * document ID, so nothing has to be guessed.
	 */
	private const ACK_AGGREGATE_CACHE_PREFIX = 'dpma_ack_agg_';

	/**
	 * Slug of the seeded "Form" document type (Cpt_Manager's default types).
	 * The display name is translated and may be renamed; the slug is not, so
	 * Form handling keys on it ({@see self::is_form_type()}).
	 */
	public const FORM_TYPE_SLUG = 'form';

	/**
	 * Namespace of the plugin's registered block templates (the part of a
	 * template name before `//`).
	 *
	 * @var string
	 */
	private const TEMPLATE_NAMESPACE = 'dantian-policy-management';

	/**
	 * TTL for the acknowledgement aggregate, matching the admin twin
	 * (Compliance_Overview::CACHE_TTL). It bounds the one input the event
	 * hooks do not cover — a change to the document's AUDIENCE, which moves
	 * the denominator without recording or invalidating an acknowledgement.
	 */
	private const ACK_AGGREGATE_CACHE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Object-cache group for values derived from a document body (F-S31-02).
	 *
	 * @var string
	 */
	private const RENDER_CACHE_GROUP = 'dpma_render';

	/**
	 * How long a body's derived TOC, and its scroll-region wrapping, are kept in the
	 * object cache, in seconds.
	 *
	 * @var int
	 */
	private const RENDER_CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * Default for the `dpma_changelog_desc_visibility` option, which gates staff
	 * details (change descriptions and the names of owners, authors and
	 * approvers) on document pages and in PDFs. The setting's registration, its
	 * field and viewer_may_see_staff_details() all read this one value.
	 *
	 * @var string
	 */
	public const STAFF_DETAILS_VISIBILITY_DEFAULT = 'logged_in';

	/**
	 * Pending version data when in preview mode.
	 *
	 * @var array|null
	 */
	private ?array $preview_pending = null;

	/**
	 * Post ID for the active preview.
	 *
	 * @var int|null
	 */
	private ?int $preview_post_id = null;

	/**
	 * Document IDs whose template has already been built in this request.
	 *
	 * The re-entrancy guard for render_document_template(): `the_content` is
	 * re-applied by themes, SEO plugins and page builders, sometimes to output
	 * this class already wrapped. Keyed by post ID so the guard asks a question
	 * about the post, not about the text the post happens to contain.
	 *
	 * @var array<int,bool>
	 */
	private array $rendered_post_ids = array();

	/**
	 * FAQ posts whose own page was built this request (re-entrancy guard).
	 *
	 * @var array<int,bool>
	 */
	private array $rendered_faq_ids = array();

	/**
	 * Get instance.
	 *
	 * @return Document_Template
	 */
	public static function get_instance(): Document_Template {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		// F-PENDING-CONTENT-ORDER: the staged-version substitution runs
		// at priority 1 — BEFORE core's content pipeline — so the staged string is
		// processed identically to published content. See
		// substitute_staged_preview_content() for the full ordering rationale.
		add_filter( 'the_content', array( $this, 'substitute_staged_preview_content' ), 1 );
		add_filter( 'the_content', array( $this, 'render_document_template' ), 20 );
		// A FAQ's own page: the plugin renders the question, answer, source and
		// feedback, so it reads the same on a block theme and a classic one.
		add_filter( 'the_content', array( $this, 'render_faq_single' ), 20 );
		add_filter( 'the_title', array( $this, 'suppress_theme_title' ), 10, 2 );
		add_filter( 'body_class', array( $this, 'add_document_singular_body_class' ) );
		add_filter( 'post_class', array( $this, 'add_document_entry_post_class' ), 10, 3 );
		add_filter( 'next_post_link', array( $this, 'suppress_document_post_navigation' ) );
		add_filter( 'previous_post_link', array( $this, 'suppress_document_post_navigation' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'template_redirect', array( $this, 'init_preview_mode' ) );

		// R12/F-CHROME-LEAK: on a block theme, register a dedicated
		// single-{cpt} block template so the document renders without the
		// theme's blog chrome (byline, post navigation, "more posts")
		// instead of trying to strip it back out after the fact.
		// See register_single_document_block_template().
		add_action( 'init', array( $this, 'register_single_document_block_template' ) );
		add_filter( 'single_template_hierarchy', array( $this, 'add_single_document_template_to_hierarchy' ) );

		// PERF-F23: keep the member-facing aggregate honest. Both hooks pass the
		// document ID as their first argument, so this deletes one known key —
		// the same signal Compliance_Overview already invalidates its KPI
		// transient on, so the two surfaces move together.
		add_action( 'dpma_acknowledgement_recorded', array( $this, 'invalidate_ack_aggregate_cache' ) );
		add_action( 'dpma_acknowledgements_invalidated', array( $this, 'invalidate_ack_aggregate_cache' ) );

		// Free fills its own render slot: the search-highlight bar prints at priority
		// 20 on the before-body action, after any extension block at the default 10.
		add_action( 'dpma_document_before_body', array( $this, 'render_highlight_bar_slot' ), 20 );

		// Ahead of everything else in the slot: it is what the reader came here to do.
		add_action( 'dpma_document_before_body', array( $this, 'render_decision_panel' ), 5 );

		// F-4 — directly after it, what the decision changes: the live text against the staged text.
		add_action( 'dpma_document_before_body', array( $this, 'render_compare_panel' ), 6 );
	}

	/**
	 * Detect and validate version-preview query parameters.
	 *
	 * Sets preview state when a valid token is present on a single document view.
	 *
	 * @return void
	 */
	public function init_preview_mode(): void {
		// `dpma_preview_version` is a public query var Visibility registers.
		$flag = get_query_var( 'dpma_preview_version' );
		if ( ! is_string( $flag ) || '1' !== $flag ) {
			return;
		}

		$cpt = Content_Keys::document();
		if ( ! is_singular( $cpt ) ) {
			return;
		}

		$post_id = get_queried_object_id();
		if ( ! $post_id ) {
			return;
		}

		// Preview is granted to an authenticated editor of this document, to a
		// signed-in reader named on it or able to decide its change (D0078: an
		// approver reads what they sign, and being able to view the live document
		// is not this), OR to a bearer of the valid preview token for it (F4) —
		// derived one-way from the approval token emailed only to the document
		// owner, so the owner's one-click review link works without a login wall
		// and opens nothing else.
		if ( ! current_user_can( 'edit_post', $post_id )
			&& ! current_user_can( Approver_Rule::CAP_READ_NAMED, $post_id )
			&& ! current_user_can( Meta_Fields::CAP_DECIDE_PENDING, $post_id )
			&& ! Visibility::instance()->has_valid_preview_token( $post_id ) ) {
			return;
		}

		$pending = get_post_meta( $post_id, '_dpma_pending_version', true );
		if ( empty( $pending ) || ! is_array( $pending ) ) {
			return;
		}

		$this->preview_pending = $pending;
		$this->preview_post_id = $post_id;

		// F14-03 — this response carries a pending version that has not been
		// approved, on the same public URL as the live document. A full-page cache
		// or CDN that drops the unknown query parameter from its cache key would
		// store it and serve unapproved text to everyone. nocache_headers() covers
		// shared caches that honour headers; DONOTCACHEPAGE is the signal the
		// page-cache plugins read instead.
		//
		// Why the define stays (decision 2026-10-20): the constant is the page-cache
		// plugins' own fixed contract (WP Super Cache, W3 Total Cache, Batcache and
		// others read it; nocache_headers() does not set it), so it cannot carry a
		// plugin prefix and nocache_headers() cannot replace it. Those caches key on
		// the full URL, preview token included, and many ignore response headers, so
		// without it an unapproved version viewed through a token link could be
		// stored and outlive the token's expiry or revocation. It is guarded by
		// defined() and set only on this preview response.
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- DONOTCACHEPAGE is the page-cache plugins' own contract constant (Batcache, WP Super Cache, W3TC); the name is fixed by them, so prefixing it would make the signal inert. Guarded by defined() above, and the only global constant in this plugin that is not DPMA_*.
			define( 'DONOTCACHEPAGE', true );
		}
		nocache_headers();

		// F22-07 — a token preview's URL is a credential. No Referer header, so the
		// token is not handed to a third-party image, font or link that this page
		// loads or the reader follows.
		if ( ! headers_sent() ) {
			header( 'Referrer-Policy: no-referrer' );
		}
	}

	/**
	 * Check if the given post is being shown in preview mode.
	 *
	 * The one answer to "is this response showing a staged, unapproved version
	 * of this document". Set by init_preview_mode() on template_redirect, before
	 * any `the_content` runs, so every renderer on the page can ask it — the
	 * acknowledgement banner (Acknowledgements::maybe_show_ack_banner()) does, so
	 * that no acknowledgement of the live version is offered beside a body the
	 * viewer is not reading.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function is_previewing( int $post_id ): bool {
		return null !== $this->preview_pending && $this->preview_post_id === $post_id;
	}

	/**
	 * The signed-in preview's Approve / Reject (D0078).
	 *
	 * For an approver who cannot edit, this page is "in admin": they cannot open
	 * post.php, and the approvals screen needs `dpma_manage_settings`. A token
	 * bearer has no account to decide with, and their mail has the links. A password
	 * still in force means the text is withheld, and nobody signs what they
	 * cannot read.
	 *
	 * @param mixed $post The document being rendered (the action's argument).
	 * @return void
	 */
	public function render_decision_panel( $post ): void {
		if ( ! $post instanceof \WP_Post || ! is_user_logged_in()
			|| ! $this->is_previewing( (int) $post->ID ) || $this->password_gate_applies( $post ) ) {
			return;
		}

		Shortcodes::instance()->print_decision_panel( $post );
	}

	/**
	 * The live version compared with the staged one, on the preview (F-4).
	 *
	 * The preview swaps in the staged text and shows only that, so an approver saw the new
	 * document but never what differs from the live one. This prints the difference above the
	 * body, open, because it is the evidence the decision rests on. No sign-in is asked: a token
	 * bearer signs from the mail and needs it too. The guards are the decision panel's: only on
	 * a preview, and not while a password still withholds the body (the diff carries body text).
	 * Plain `<details>`, so it needs no script. Its stylesheet is enqueued here, only when the panel prints.
	 *
	 * @param mixed $post The document being rendered (the action's argument).
	 * @return void
	 */
	public function render_compare_panel( $post ): void {
		if ( ! $post instanceof \WP_Post || ! $this->is_previewing( (int) $post->ID ) || $this->password_gate_applies( $post ) ) {
			return;
		}

		$diff = Versioning::instance()->pending_diff_html( (int) $post->ID, (array) $this->preview_pending );
		if ( '' === $diff ) {
			return;
		}

		// Its rules are not in document.css: only an approver previewing a pending version needs them.
		wp_enqueue_style( 'dpma-frontend-document-compare' );
		?>
		<details id="dpma-compare" class="dpma-preview-compare" open>
			<summary><?php esc_html_e( 'Compare with live version', 'dantian-policy-management' ); ?></summary>
			<?php echo wp_kses_post( $diff ); ?>
		</details>
		<?php
	}

	/**
	 * Register a dedicated `single-{cpt}` block template so a governed
	 * document renders in the plugin's own layout instead of the active
	 * block theme's generic "Single Posts" template (R12 / F-CHROME-LEAK).
	 *
	 * The same chrome-free template is registered a second time for the FAQ
	 * type ("Single FAQ"), whose page would otherwise be the theme's "Single
	 * Posts" layout with a byline, a "More posts" loop and no route back. Every
	 * statement below about `single-{cpt}` holds for each of the two types.
	 *
	 * WordPress's own template hierarchy for a singular CPT view (see
	 * get_single_template(), wp-includes/template.php) resolves, in order:
	 * `single-{post_type}-{slug}`, `single-{post_type}`, `single`. A block
	 * theme's generic `single.html` composes blog-specific chrome that does
	 * not belong on a governed document — a "written by … in …" byline
	 * pattern (`core/post-author-name` + `core/post-terms`), a "Post
	 * navigation" (next/previous) pattern, and a "More posts" Query Loop of
	 * blog `post`s underneath the content. None of that is reachable via
	 * the classic `next_post_link`/`previous_post_link` filters or CSS —
	 * it is rendered by the theme's block template, not by classic
	 * template tags.
	 *
	 * Registering a template at slug `single-{cpt}` via
	 * register_block_template() (WP 6.7+) is resolved with higher priority
	 * than the theme's generic `single.html` for this post type only —
	 * WP_Block_Templates_Registry entries are merged into
	 * get_block_templates() and matched purely by slug against the
	 * hierarchy above (see resolve_block_template()) — while every other
	 * post type's single view is untouched, and a theme that ships its own
	 * `single-{cpt}.html` always wins (a theme file with the same slug is
	 * preferred over a plugin-registered one — see get_block_templates()).
	 * The template contains only `core/post-content` (which still fires the
	 * `the_content` filter this class hooks — render_document_template()
	 * builds the entire document layout there); the theme's own header and
	 * footer template parts are reused via the same `slug` convention every
	 * default WordPress theme (and this theme's own single.html) uses.
	 *
	 * The plugin floor is WP 6.7 (Requires at least: 6.7), so
	 * register_block_template() is always available; the function_exists
	 * guard is retained as defence-in-depth. On classic (non-block) themes
	 * the next_post_link / previous_post_link filter suppression in the
	 * constructor remains the mitigation.
	 *
	 * The `core/post-content` block is given `"align":"wide"` (core support:
	 * `"align": [ "wide", "full" ]`, see wp-includes/blocks/post-content/block.json)
	 * so it escapes the theme's `contentSize` and renders at `wideSize`
	 * instead — `.is-layout-constrained > .alignwide { max-width: var(
	 * --wp--style--global--wide-size ) }`, applied because post-content is
	 * the direct child of the `main` group above, which is itself the
	 * `is-layout-constrained` container. Without this, a governed document
	 * is capped at the theme's narrow reading-post width (e.g. Twenty
	 * Twenty-Five's 645px contentSize) and the plugin's own `.dpma-document
	 * { max-width: 1200px }` (assets/css/document.css) can never be reached
	 * — confirmed against Twenty Twenty-Five's theme.json, wideSize is
	 * 1340px, comfortably above the plugin's 1200px cap, so `alignwide`
	 * (not the more aggressive full-bleed `alignfull`) is sufficient and
	 * keeps the document centred rather than edge-to-edge (2E-002/F-UXR-01).
	 *
	 * OOS-PHP-01 — the registry only accepts a name matching
	 * `^[a-z0-9-]+//[a-z0-9-]+$` (WP_Block_Templates_Registry::register(),
	 * WP 6.7), so a post type key with an underscore (the default
	 * `dpma_document`) cannot be registered as `single-{cpt}`: the template
	 * was refused with a _doing_it_wrong() notice and never applied. It is
	 * registered under {@see self::single_document_template_slug()} instead
	 * (underscores become hyphens), and
	 * {@see self::add_single_document_template_to_hierarchy()} puts that slug
	 * into the document's hierarchy right after `single-{cpt}`, so a theme's
	 * own `single-{cpt}.html` still wins.
	 *
	 * Source: developer.wordpress.org/reference/functions/register_block_template/ (@since 6.7.0)
	 * Source: developer.wordpress.org/reference/functions/wp_is_block_theme/ (@since 5.9.0)
	 * Source: developer.wordpress.org/block-editor/reference-guides/theme-json-reference/theme-json-living/ (settings.layout.wideSize)
	 *
	 * @return void
	 */
	public function register_single_document_block_template(): void {
		if ( ! function_exists( 'register_block_template' ) || ! wp_is_block_theme() ) {
			return;
		}

		// The same chrome-free layout for the two governed types a reader opens on
		// their own: a document, and a FAQ (whose theme `single` template would
		// otherwise bring the byline, the "More posts" loop and no route back).
		$templates = array(
			array(
				'key'         => Content_Keys::document(),
				'slug'        => self::single_document_template_slug(),
				'title'       => __( 'Single Document', 'dantian-policy-management' ),
				'description' => __( 'Governed document layout without theme blog chrome (byline, post navigation, related posts).', 'dantian-policy-management' ),
			),
			array(
				'key'         => Content_Keys::faq(),
				'slug'        => self::single_faq_template_slug(),
				'title'       => __( 'Single FAQ', 'dantian-policy-management' ),
				'description' => __( 'FAQ page without theme blog chrome (byline, post navigation, related posts), with a way back to the hub.', 'dantian-policy-management' ),
			),
		);

		foreach ( $templates as $template ) {
			$cpt  = sanitize_key( $template['key'] );
			$slug = $template['slug'];
			if ( '' === $cpt || '' === $slug ) {
				continue;
			}

			$template_name = self::TEMPLATE_NAMESPACE . '//' . $slug;
			if ( \WP_Block_Templates_Registry::get_instance()->is_registered( $template_name ) ) {
				continue;
			}

			register_block_template(
				$template_name,
				array(
					'title'       => $template['title'],
					'description' => $template['description'],
					'post_types'  => array( $cpt ),
					'content'     => '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->'
						. '<!-- wp:group {"tagName":"main","layout":{"type":"constrained"}} -->'
						. '<main class="wp-block-group"><!-- wp:post-content {"align":"wide","layout":{"type":"constrained"}} /--></main>'
						. '<!-- /wp:group -->'
						. '<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->',
				)
			);
		}
	}

	/**
	 * The slug the Single Document block template is registered under:
	 * `single-{cpt}` with underscores turned into hyphens, the only form the
	 * template registry accepts (OOS-PHP-01). '' when no document type key
	 * resolves.
	 *
	 * Public so a caller (or a test) names the template the same way.
	 *
	 * @return string
	 */
	public static function single_document_template_slug(): string {
		return self::single_template_slug_for( Content_Keys::document() );
	}

	/**
	 * The slug the Single FAQ block template is registered under, by the same
	 * rule as {@see self::single_document_template_slug()}. '' when no FAQ type
	 * key resolves.
	 *
	 * @return string
	 */
	public static function single_faq_template_slug(): string {
		return self::single_template_slug_for( Content_Keys::faq() );
	}

	/**
	 * `single-{key}` with underscores turned into hyphens (OOS-PHP-01).
	 *
	 * @param string $key A post type key.
	 * @return string '' when the key sanitises to nothing.
	 */
	private static function single_template_slug_for( string $key ): string {
		$cpt = sanitize_key( $key );
		return '' === $cpt ? '' : 'single-' . str_replace( '_', '-', $cpt );
	}

	/**
	 * `single_template_hierarchy` — add the Single Document (or Single FAQ)
	 * block template's slug to that type's hierarchy, right after
	 * `single-{cpt}` (OOS-PHP-01).
	 *
	 * Block-template resolution (resolve_block_template()) matches registered
	 * templates by slug against this hierarchy, and the registered slug no
	 * longer equals `single-{cpt}` when the key holds an underscore. Placed
	 * after `single-{cpt}` so a theme's or user's `single-{cpt}` template keeps
	 * the precedence it has always had, and before `single`, so the theme's
	 * blog template no longer wins. Added only while the plugin template is
	 * registered (a block theme), so a classic theme's PHP hierarchy is
	 * unchanged; a no-op for any other post type and when the slug already
	 * matches `single-{cpt}` (a key without an underscore).
	 *
	 * Source: developer.wordpress.org/reference/hooks/type_template_hierarchy/ (@since 4.7.0)
	 *
	 * @param mixed $templates Template file names, most specific first.
	 * @return mixed
	 */
	public function add_single_document_template_to_hierarchy( $templates ) {
		if ( ! is_array( $templates ) || ! class_exists( 'WP_Block_Templates_Registry' ) ) {
			return $templates;
		}

		// A hierarchy belongs to one post type, so at most one of these matches.
		foreach ( array(
			array( Content_Keys::document(), self::single_document_template_slug() ),
			array( Content_Keys::faq(), self::single_faq_template_slug() ),
		) as $pair ) {
			$cpt  = sanitize_key( $pair[0] );
			$slug = $pair[1];
			if ( '' === $cpt || '' === $slug ) {
				continue;
			}

			$position = array_search( 'single-' . $cpt . '.php', $templates, true );
			if ( false === $position || in_array( $slug . '.php', $templates, true ) ) {
				continue;
			}
			if ( ! \WP_Block_Templates_Registry::get_instance()->is_registered( self::TEMPLATE_NAMESPACE . '//' . $slug ) ) {
				continue;
			}

			array_splice( $templates, (int) $position + 1, 0, array( $slug . '.php' ) );
		}

		return $templates;
	}

	/**
	 * Enqueue frontend assets for single document view.
	 *
	 * @return void
	 */
	public function enqueue_assets(): void {
		// Get CPT slug from settings
		$cpt = Content_Keys::document();

		if ( ! is_singular( $cpt ) ) {
			return;
		}

		// document.css reads custom properties (z-index, colour tokens) that
		// frontend.css defines, so it declares that dependency instead of relying
		// on enqueue order (XD-php-019). 'dpma-frontend' is registered on
		// wp_enqueue_scripts priority 5, before this runs.
		wp_enqueue_style(
			'dpma-document',
			Plugin::asset_url( 'assets/css/document.css' ),
			array( 'dpma-frontend' ),
			DPMA_VERSION
		);
		// The template's meta-row, PDF-button and related-item icons are inline SVG
		// (dpma_icon()), so the page asks for no icon font: core loads dashicons on the
		// front end only for the admin bar, and a 59 KB render-blocking font is not
		// worth a handful of decorative glyphs.

		// Pre-registered with its dependency graph in
		// Plugin::register_frontend_script_modules(); enqueue by id only.
		Plugin::enqueue_module( 'dpma-document' );

		// The highlighter is a dynamic dependency of the entry (fetched with
		// import() on a search arrival), so it is preloaded only for a request that
		// carries ?highlight=; every other view skips the fetch. It exports and does
		// not self-initialise, so enqueuing it eagerly has no side effect.
		if ( '' !== Request::public_text( 'highlight' ) ) {
			Plugin::enqueue_module( 'dpma-search-highlight' );
		}

		// Each store below is enqueued only where the markup that binds to it is rendered:
		// an access-denied page and a password-gated one are returned without the
		// template, and the bookmark toggle is drawn for logged-in users only
		// (get_bookmark_button_html()). The TOC store (dpma/toc) is not decided here:
		// whether a TOC exists is known only once the body is parsed, so render_toc()
		// loads it. The password test is the render path's own, so a previewing
		// editor is treated the same way in both places.
		$document_id      = (int) get_queried_object_id();
		$document         = get_post( $document_id );
		$template_renders = ! Visibility::instance()->is_access_denied()
			&& $document instanceof \WP_Post
			&& ! $this->password_gate_applies( $document );

		// F-S3-01: the pre-paint marker lets document.css collapse the narrow
		// TOC from the first frame instead of after hydration. It must print in
		// <head>, so it is decided here, before the body is parsed.
		if ( $template_renders && $this->should_have_sidebar( $document_id ) ) {
			Plugin::enqueue_head_marker( 'dpma-toc-js-marker' );
		}

		// Bookmark toggle is an Interactivity API store (dpma/bookmarks),
		// rendered in the document view for logged-in users.
		if ( $template_renders && is_user_logged_in() ) {
			Plugin::enqueue_module( 'dpma-bookmarks' );
			if ( function_exists( 'wp_interactivity_state' ) ) {
				wp_interactivity_state( 'dpma/bookmarks', array() );
			}
		}

		// The sidebar search is driven by the entry module; style + module in one call.
		Plugin::enqueue_frontend_entry();
	}

	/**
	 * Render document template wrapper around content.
	 *
	 * @param string $content The post content.
	 * @return string Modified content with document template structure.
	 */
	public function render_document_template( $content = '' ): string {
		// F6-06 — no scalar type declarations on this signature. It is a PUBLIC
		// filter callback, and the argument list is controlled by every caller of
		// apply_filters(), not by core alone. `the_title` and `the_content` are
		// among the most re-applied filters in the wild; a plugin calling
		// apply_filters( 'the_title', $title ) with one argument, or passing null
		// for the ID, produced an uncatchable ArgumentCountError/TypeError — a
		// white screen attributed to THIS plugin. Coerce in the body instead; the
		// return type stays, because that we do control.
		$content = is_scalar( $content ) ? (string) $content : '';
		$cpt = Content_Keys::document();

		if ( ! is_singular( $cpt ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		// Check if access was denied - don't wrap access denied message in template
		$visibility = Visibility::instance();
		if ( $visibility->is_access_denied() ) {
			return $content;
		}

		$post = get_post();
		if ( ! $post ) {
			return $content;
		}

		// Only the document being read gets the template. A nested the_content pass
		// over another post (a related FAQ excerpt, a shortcode that renders a post)
		// swaps the global post but is still inside the main loop, so is_main_query()
		// and in_the_loop() cannot tell it apart. Without this the nested post got a
		// whole template of its own, and its access-denied path too. It sits before
		// the password and view checks so a nested post never reaches them.
		if ( (int) $post->ID !== (int) get_queried_object_id() ) {
			return $content;
		}

		// AI-H3 — a password-protected document the viewer has not unlocked:
		// core has already replaced the body with its password form, and that
		// form is the whole output. Wrapping it in the template would render the
		// FAQ excerpts, version info, PDF button and related
		// documents from meta, around a body core is withholding.
		if ( $this->password_gate_applies( $post ) ) {
			return $content;
		}

		// Double-check access at render time (defensive - catches edge cases).
		// F4-RESIDUAL: honour a valid pending-approval preview token here too, so
		// the owner's one-click email preview is not overridden by this second
		// gate (check_access() already allows it; this render path must agree),
		// and it asks what check_access() asks, so a named reader passes too.
		if ( ! $visibility->user_can_read_document( $post->ID, get_current_user_id() ) && ! $visibility->has_valid_preview_token( $post->ID ) ) {
			return $visibility->render_access_denied( $content );
		}

		// Build the template once per document per request (F14-06). The guard
		// is a per-post flag rather than a search of $content for the class name:
		// the plugin's own shortcodes emit "dpma-document…" markup, as would any
		// article that quotes it, and that false positive dropped the whole
		// layout — including the Preview Mode banner. The flag is set BEFORE
		// rendering so a nested the_content pass over the same post (a shortcode
		// that re-applies the filter) cannot recurse into a second template.
		if ( isset( $this->rendered_post_ids[ $post->ID ] ) ) {
			return $content;
		}
		$this->rendered_post_ids[ $post->ID ] = true;

		return $this->render_full_template( $post, $content );
	}

	/**
	 * The FAQ whose own page the plugin is drawing right now, or null.
	 *
	 * The one set of guards behind both the page body (render_faq_single()) and
	 * the theme-title suppression (should_hide_document_title()), so the theme's
	 * title is hidden exactly when the plugin prints the question as the page's
	 * heading, and never when it passes the content through (a password form, a
	 * FAQ the viewer cannot see). Does not read the once-per-request flag: the
	 * theme prints its title before the content filter runs.
	 *
	 * @return \WP_Post|null
	 */
	private function faq_view_post(): ?\WP_Post {
		if ( ! is_singular( Content_Keys::faq() ) || ! in_the_loop() || ! is_main_query() ) {
			return null;
		}

		$visibility = Visibility::instance();
		if ( $visibility->is_access_denied() ) {
			return null;
		}

		$post = get_post();
		if ( ! $post instanceof \WP_Post || (int) $post->ID !== (int) get_queried_object_id() ) {
			return null;
		}

		// Core has replaced the body with its password form; that form is the whole
		// output, and a card around it would frame a body core is withholding.
		if ( post_password_required( $post ) ) {
			return null;
		}

		if ( ! $visibility->user_can_view( (int) $post->ID ) ) {
			return null;
		}

		return $post;
	}

	/**
	 * A FAQ's own page: breadcrumb, question, answer, source, feedback, way back.
	 *
	 * `the_content` at priority 20. The FAQ type had no layout of its own: a
	 * block theme gave it the generic "Single Posts" template and a classic theme
	 * its `single.php`, neither with a route back, a feedback widget or the
	 * document the answer comes from. The `[dpma_faq]` shortcode is untouched; this
	 * is the page for the FAQ itself.
	 *
	 * Wraps the already-filtered `$content` (the answer as core's pipeline left
	 * it), so it never re-enters `the_content` through Content_Gate::body_html().
	 * The same guards as render_document_template(): only the FAQ being read, in
	 * the main loop, once per request; a password form, and any call this is not
	 * the page for, pass through untouched. Visibility answers before this runs: a
	 * FAQ the viewer may not see already has its content replaced, so it is
	 * returned as it is. Returned as one string built from parts that are each
	 * escaped or run through their own allow-list as they are made.
	 *
	 * @since 1.0.0
	 * @param mixed $content The filtered post content.
	 * @return string
	 */
	public function render_faq_single( $content = '' ): string {
		// F6-06 — untyped on purpose; see render_document_template().
		$content = is_scalar( $content ) ? (string) $content : '';

		$post = $this->faq_view_post();
		if ( null === $post ) {
			return $content;
		}

		// Once per FAQ per request: set before building, so a nested the_content
		// pass over the same post (a shortcode in the answer) cannot recurse.
		if ( isset( $this->rendered_faq_ids[ $post->ID ] ) ) {
			return $content;
		}
		$this->rendered_faq_ids[ $post->ID ] = true;

		// The FAQ sheets normally load in <head> on a FAQ singular; this is the
		// fallback for a page that reached here late.
		Plugin::enqueue_frontend_entry();
		wp_enqueue_style( 'dpma-frontend-faq' );
		wp_enqueue_style( 'dpma-frontend-faq-single' );

		$hub = self::hub_root_crumb();

		// Hub root, then the document the answer comes from (only when the viewer may
		// open it), then this question.
		$crumbs = array();
		if ( null !== $hub ) {
			$crumbs[] = $hub;
		}
		$source = Shortcodes::faq_source_document( (int) $post->ID );
		if ( null !== $source ) {
			$crumbs[] = array(
				'label' => (string) $source->post_title,
				'url'   => (string) get_permalink( $source ),
			);
		}
		$crumbs[] = array(
			'label' => (string) $post->post_title,
			'url'   => '',
		);

		$back = '';
		if ( null !== $hub ) {
			$back = sprintf(
				'<p class="dpma-faq-single-back"><a href="%1$s">%2$s</a></p>',
				esc_url( $hub['url'] ),
				esc_html__( 'Back to the Document Hub', 'dantian-policy-management' )
			);
		}

		return sprintf(
			'<div class="dpma-faq-single dpma-surface">%1$s<h1 class="dpma-faq-question">%2$s</h1><div class="dpma-faq-answer">%3$s</div>%4$s%5$s%6$s</div>',
			self::breadcrumb_html( $crumbs ),
			esc_html( $post->post_title ),
			wp_kses( FAQ_Answer_Html::sanitize( $content ), FAQ_Answer_Html::allowed_html() ),
			Shortcodes::faq_source_link_html( (int) $post->ID ),
			wp_kses( FAQ_Feedback::render_buttons( (int) $post->ID ), dpma_kses_allowed() ),
			$back
		);
	}

	/**
	 * Substitute the staged (pending-approval) content for the live content, at
	 * the START of the_content so core's own pipeline processes it.
	 *
	 * Why priority 1. The live row holds the previously-approved
	 * content while a new version awaits approval — the new text is stashed in
	 * `_dpma_pending_version['staged_content']` (see
	 * Meta_Fields::create_pending_version()). This substitution used to happen
	 * inside render_full_template() at priority 20, i.e. AFTER every core content
	 * filter had already run against the OLD string. Core's the_content order is:
	 *
	 *   do_blocks (9) -> wptexturize / wpautop / shortcode_unautop /
	 *   wp_filter_content_tags (10) -> do_shortcode (11) -> convert_smilies (20)
	 *
	 * so a late swap meant the staged text was emitted with NONE of them applied:
	 * block markup surfaced as raw `<!-- wp:… -->` comments, paragraphs were not
	 * wrapped, and shortcodes (a Fluent Forms embed in a policy, say) rendered as
	 * literal `[shortcode]` text. Substituting here instead lets the staged string
	 * travel the exact same pipeline as published content, so the preview shows
	 * what approval will actually publish.
	 *
	 * Ordering is also what makes this safe: Visibility::render_access_denied()
	 * is hooked at priority 5 (class-visibility.php), so when access is denied it
	 * still runs AFTER this and replaces the whole string — a denial can never be
	 * overwritten by staged content. Preview state itself is only ever set by
	 * init_preview_mode(), which requires `edit_post` on this document, being named
	 * on it, deciding it, or a valid pending-approval token, so reaching this method already
	 * implies authorisation.
	 *
	 * F-S25-01 / OOS-10 — the preview is filtered exactly as approval will
	 * publish, so the approver reviews the text that goes live:
	 *
	 *  - a staged version is kses-filtered with wp_kses_post() unless
	 *    `staged_content['unfiltered_html']` records that its stager held
	 *    `unfiltered_html`. That is the right promotion honours, whoever
	 *    approves (Meta_Fields::promote_content()): such a version goes live
	 *    verbatim, so it is shown verbatim, as core's own revision preview shows
	 *    an `unfiltered_html` author's markup.
	 *  - a first go-live candidate has no staged copy; approval publishes the
	 *    document row, which core's `content_save_pre` filtered for its author
	 *    when it was saved. It is judged by the same right: kses-filtered unless
	 *    the pending entry's `unfiltered_html` flag (the stager's right when the
	 *    entry was written) is set. An entry stored before the flag existed falls
	 *    back to whether its author holds `unfiltered_html` now, and is filtered
	 *    when no author is recorded.
	 *
	 * For a stager without the right, the read-time filter is in addition to the
	 * write-time boundary, kept as defence in depth: every writer of
	 * `staged_content['content']` passes through Meta_Fields::stageable_content(),
	 * which kses-filters for any stager without `unfiltered_html` and passes the
	 * content through unchanged for one who has it (as core would store it):
	 *
	 *  - editor save (hold_saved_content_for_approval()) — the post row after
	 *    core's save pipeline, `content_save_pre` kses included;
	 *  - snapshot restore (Versioning::rollback_to_snapshot()) — a version that
	 *    was itself saved through that pipeline;
	 *  - Edit Suggestions Apply As-Is (Moderation) — suggestion text that was
	 *    `wp_kses_post()`ed at submission (Edit_Suggestions);
	 *  - any other caller of stage_content_for_approval().
	 *
	 * wp_kses_post() keeps block comments, shortcodes and the post-content
	 * allow-list, so the downstream the_content pipeline still runs on it.
	 *
	 * @param string $content The post content, unfiltered by core at this priority.
	 * @return string Staged content when previewing a pending version, else unchanged.
	 */
	public function substitute_staged_preview_content( $content = '' ): string {
		// F6-06 — no scalar type declarations on this signature. It is a PUBLIC
		// filter callback, and the argument list is controlled by every caller of
		// apply_filters(), not by core alone. `the_title` and `the_content` are
		// among the most re-applied filters in the wild; a plugin calling
		// apply_filters( 'the_title', $title ) with one argument, or passing null
		// for the ID, produced an uncatchable ArgumentCountError/TypeError — a
		// white screen attributed to THIS plugin. Coerce in the body instead; the
		// return type stays, because that we do control.
		$content = is_scalar( $content ) ? (string) $content : '';
		$cpt = Content_Keys::document();

		if ( ! is_singular( $cpt ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$post = get_post();
		if ( ! $post || ! $this->is_previewing( $post->ID ) ) {
			return $content;
		}

		// S4-N3 — at this priority $content is core's password form when the
		// document is password-protected and still locked. Replacing it with
		// the staged text would hand a token bearer the body without the
		// password. Only an editor of the document (who can read the body in
		// wp-admin anyway) previews past it; everyone else unlocks it first.
		if ( $this->password_gate_applies( $post ) ) {
			return $content;
		}
		$unlocked_past_password = post_password_required( $post );

		// Falls back to the document row when no staged copy exists (pending
		// versions created before content staging, and first-version holds, which
		// never stage — see Meta_Fields::should_stage_content()). For an editor
		// previewing a still-locked document that is the raw body, not $content,
		// which holds core's password form.
		if ( empty( $this->preview_pending['staged_content']['content'] )
			|| ! is_string( $this->preview_pending['staged_content']['content'] ) ) {
			$row = $unlocked_past_password ? (string) $post->post_content : $content;

			// OOS-10 — a first go-live candidate: the row IS the text approval
			// publishes, so it is judged by the rule below, as its stager. CR-F-03 —
			// the right recorded when the entry was written is the one approval
			// honours; only an entry stored before the flag existed falls back to
			// the author's capability today.
			if ( ! empty( $this->preview_pending['publish_on_approval'] ) ) {
				if ( array_key_exists( 'unfiltered_html', $this->preview_pending ) ) {
					$unfiltered = (bool) $this->preview_pending['unfiltered_html'];
				} else {
					$author     = (int) ( $this->preview_pending['author'] ?? 0 );
					$unfiltered = $author > 0 && user_can( $author, 'unfiltered_html' );
				}
				return $unfiltered ? $row : wp_kses_post( $row );
			}

			return $row;
		}

		$staged = (string) $this->preview_pending['staged_content']['content'];

		// F-S25-01 — the right recorded when the text was staged is the one
		// promotion honours, whoever approves.
		return empty( $this->preview_pending['staged_content']['unfiltered_html'] ) ? wp_kses_post( $staged ) : $staged;
	}

	/**
	 * The raw body this response renders for a document, before `the_content`.
	 *
	 * On a version preview that is the staged text (the body
	 * substitute_staged_preview_content() swaps in); otherwise, and when no staged
	 * copy exists, the live `post_content`. F-S23-04 — anything measured from the
	 * body (the reading time) reads it from here, so a preview does not report the
	 * live version's figures beside the staged text.
	 *
	 * @param \WP_Post $post Document.
	 * @return string Unfiltered content; not for output.
	 */
	private function rendered_source_content( \WP_Post $post ): string {
		if ( $this->is_previewing( (int) $post->ID ) ) {
			$staged = $this->preview_pending['staged_content']['content'] ?? null;
			// The same test the body swap applies, so both read the same body.
			if ( ! empty( $staged ) && is_string( $staged ) ) {
				return $staged;
			}
		}

		return (string) $post->post_content;
	}

	/**
	 * Whether core's post password still withholds this document's body from
	 * the current viewer.
	 *
	 * False once the viewer has entered the password (core's cookie), and for
	 * an editor of the document previewing a pending version: that viewer is
	 * an authorised previewer who can read the body in wp-admin anyway. A
	 * preview-token bearer is not exempt — the emailed link proves who it was
	 * sent to, not that they hold the document's password.
	 *
	 * @param \WP_Post $post Document.
	 * @return bool
	 */
	private function password_gate_applies( \WP_Post $post ): bool {
		if ( ! post_password_required( $post ) ) {
			return false;
		}

		return ! ( $this->is_previewing( (int) $post->ID ) && current_user_can( 'edit_post', $post->ID ) );
	}

	/**
	 * Hide the theme output title for single documents, and for a FAQ's own page
	 * while the plugin prints the question as its heading.
	 *
	 * @param string $title   The original title.
	 * @param int    $post_id The post ID being filtered.
	 * @return string
	 */
	public function suppress_theme_title( $title = '', $post_id = 0 ): string {
		// F6-06 — no scalar type declarations on this signature. It is a PUBLIC
		// filter callback, and the argument list is controlled by every caller of
		// apply_filters(), not by core alone. `the_title` and `the_content` are
		// among the most re-applied filters in the wild; a plugin calling
		// apply_filters( 'the_title', $title ) with one argument, or passing null
		// for the ID, produced an uncatchable ArgumentCountError/TypeError — a
		// white screen attributed to THIS plugin. Coerce in the body instead; the
		// return type stays, because that we do control.
		$title   = is_scalar( $title ) ? (string) $title : '';
		$post_id = absint( $post_id );
		if ( $this->should_hide_document_title( $post_id ) ) {
			return '';
		}

		return $title;
	}

	/**
	 * Add a dedicated body class on the document CPT singular view so
	 * frontend CSS can scope suppression of leaked theme post chrome
	 * (byline, entry meta, post navigation) without depending on the
	 * configurable CPT slug or on core's own body-class internals
	 * (F-CHROME-LEAK).
	 *
	 * @param string[] $classes Body classes.
	 * @return string[] Filtered body classes.
	 */
	public function add_document_singular_body_class( $classes = array() ): array {
		// F6-06 — untyped on purpose; see the note on the_content callbacks.
		// `body_class` is re-applied by themes and page builders, sometimes with a
		// non-array first argument.
		$classes = is_array( $classes ) ? $classes : array();
		$cpt = Content_Keys::document();
		if ( is_singular( $cpt ) ) {
			$classes[] = 'dpma-document-singular';
		}
		return $classes;
	}

	/**
	 * Mark the theme's own article wrapper for the queried document, so the
	 * theme-chrome suppression in document.css reaches that entry's byline and
	 * meta only. The body class alone would also hide the same elements inside a
	 * widget area or a related-posts loop on the page (F-CHROME-LEAK).
	 *
	 * Hooked on core's `post_class` filter (since 2.7.0), which themes reach
	 * through post_class() on the entry wrapper. Only the queried document gets
	 * the class: the post ID must equal the queried object, so another post in a
	 * secondary loop does not.
	 *
	 * @param string[] $classes Post classes.
	 * @param string[] $css_class Extra classes passed to post_class(). Unused.
	 * @param int      $post_id Post ID the classes are for.
	 * @return string[] Filtered post classes.
	 */
	public function add_document_entry_post_class( $classes = array(), $css_class = array(), $post_id = 0 ): array {
		// F6-06 — untyped on purpose; `post_class` is re-applied by themes and
		// page builders with varying arguments.
		$classes = is_array( $classes ) ? $classes : array();
		$post_id = absint( $post_id );
		if ( $post_id > 0 && is_singular( Content_Keys::document() ) && get_queried_object_id() === $post_id ) {
			$classes[] = 'dpma-document-entry';
		}
		return $classes;
	}

	/**
	 * Suppress core/theme post-to-post navigation ("Next"/"Previous post"
	 * links) on the document CPT singular view. A governed document is not
	 * a blog post — chaining to "the next post" (which may be an unrelated
	 * entry) is leaked blog chrome, not a feature (F-CHROME-LEAK).
	 *
	 * Hooked on the core `next_post_link` / `previous_post_link` filters
	 * (wp-includes/link-template.php, since 2.6.0 — see
	 * get_adjacent_post_link()) that both get_next_post_link() /
	 * get_previous_post_link() and the higher-level the_post_navigation() /
	 * get_the_post_navigation() route through, so this covers any theme
	 * using WP core's own post-navigation template tags.
	 * Source: developer.wordpress.org/reference/functions/get_adjacent_post_link/
	 *
	 * @param string $output The adjacent post link markup.
	 * @return string Empty string on a document or FAQ singular view, unmodified otherwise.
	 */
	public function suppress_document_post_navigation( $output = '' ): string {
		// F6-06 — no scalar type declarations on this signature. It is a PUBLIC
		// filter callback, and the argument list is controlled by every caller of
		// apply_filters(), not by core alone. `the_title` and `the_content` are
		// among the most re-applied filters in the wild; a plugin calling
		// apply_filters( 'the_title', $title ) with one argument, or passing null
		// for the ID, produced an uncatchable ArgumentCountError/TypeError — a
		// white screen attributed to THIS plugin. Coerce in the body instead; the
		// return type stays, because that we do control.
		$output = is_scalar( $output ) ? (string) $output : '';
		// F22-02 — FAQs are governed content too: a neighbouring FAQ link is
		// blog chrome, and on an FAQ the adjacent-post query is not
		// visibility-gated, so it could name a restricted FAQ's title.
		$cpt = Content_Keys::document();
		$faq = Content_Keys::faq();
		if ( is_singular( array( $cpt, $faq ) ) ) {
			return '';
		}
		return $output;
	}

	/**
	 * Determine whether the title should be hidden for the current document.
	 *
	 * @param int $post_id The post ID being filtered.
	 * @return bool
	 */
	private function should_hide_document_title( int $post_id ): bool {
		if ( is_admin() ) {
			return false;
		}

		// A FAQ's page prints the question as its own h1 (render_faq_single()), so the
		// theme's title would be a second one on a classic theme, or in a block
		// theme's own `single-{faq}` template: the same rule as a document, applied
		// only while the plugin is drawing that page.
		if ( is_singular( Content_Keys::faq() ) ) {
			$faq = $this->faq_view_post();
			return null !== $faq && (int) $faq->ID === $post_id;
		}

		$cpt = Content_Keys::document();
		if ( ! is_singular( $cpt ) || ! in_the_loop() || ! is_main_query() ) {
			return false;
		}

		$post = get_post( $post_id );
		if ( ! $post || $post->post_type !== $cpt ) {
			return false;
		}

		return true;
	}

	/**
	 * Check if document type should have sidebar/TOC.
	 *
	 * @param int $post_id The post ID.
	 * @return bool True if should have sidebar, false otherwise.
	 */
	private function should_have_sidebar( int $post_id ): bool {
		// Forms should not have sidebar
		return ! self::is_form_type( $post_id );
	}

	/**
	 * Check if document is a Form type.
	 *
	 * Forms have simplified display: no sidebar, no meta, no version info,
	 * no changelog, and no edit ability. The bookmark/favourite control is
	 * still rendered (in a compact form-specific container) because users
	 * frequently need quick access to the forms they use most often.
	 *
	 * @param int $post_id The post ID.
	 * @return bool True if document is a Form type.
	 */
	private function is_form_document( int $post_id ): bool {
		return self::is_form_type( $post_id );
	}

	/**
	 * Build the full document template around the post content.
	 *
	 * Standard the_content filter contract: the plugin-rendered layout is
	 * buffered as a BEFORE segment and an AFTER segment (both built entirely
	 * from escaped plugin markup), and the post content is returned between
	 * them by concatenation rather than echoed. That content is the filtered
	 * `the_content` string. The plugin changes it in two ways only, both through
	 * the HTML API: build_toc() adds ids to its headings (when the sidebar shows)
	 * and wrap_scroll_regions() wraps wide tables and code blocks in scroll
	 * regions. Otherwise it passes through as core's pipeline left it.
	 *
	 * @param \WP_Post $post    The document post.
	 * @param string   $content The post content (filtered, pre-banner-split).
	 * @return string The decorated content.
	 */
	private function render_full_template( \WP_Post $post, string $content ): string {
		// The ack banner is appended to $content by Acknowledgements::maybe_show_ack_banner()
		// (same priority 20, registered before this class). It is plugin markup, not
		// document text, so it is split off here, before the TOC and scroll-region passes
		// rewrite the body: neither pass ever sees it. It is output after the body.
		// F6-18 — take the exact string Acknowledgements appended, rather than
		// searching the content for a class name. The old strpos() on
		// '<div class="dpma-ack-banner' truncated the body of any document that
		// merely CONTAINED that text — a code sample, a support article about
		// this plugin — and broke silently if the class name ever changed.
		$ack_banner_html = Acknowledgements::consume_appended_banner( $post->ID );

		if ( '' !== $ack_banner_html ) {
			if ( str_ends_with( $content, $ack_banner_html ) ) {
				$content = substr( $content, 0, -strlen( $ack_banner_html ) );
			} else {
				// Another the_content filter altered the tail after the banner
				// was appended, so it is no longer a clean suffix. Leave the
				// content whole and do not re-emit: showing the banner twice, or
				// cutting the body at a guessed offset, are both worse than
				// letting the already-present banner stand where it is.
				$ack_banner_html = '';
			}
		}

		$document_type = $this->get_document_type( $post->ID );
		// The changelog is read and sorted once; the metadata builder reuses it.
		$changelog     = $this->get_changelog( $post->ID );
		$meta          = $this->get_document_meta( $post->ID, $changelog );
		$has_sidebar   = $this->should_have_sidebar( $post->ID );
		$is_form       = $this->is_form_document( $post->ID );
		$is_preview    = $this->is_previewing( $post->ID );

		// What this viewer owes is worked out once: the callout, the PDF button's
		// weight and the status band all read it, so none re-resolves the audience.
		$ack_obligation = $this->viewer_ack_obligation( $post->ID );

		// In preview mode, overlay the pending version on meta and changelog.
		if ( $is_preview ) {
			$meta['version'] = $this->preview_pending['version'] ?? $meta['version'];
			$preview_entry   = array_merge( $this->preview_pending, array( 'preview' => true ) );
			array_unshift( $changelog, $preview_entry );

			// F-PENDING-CONTENT: the staged-content swap itself no longer happens
			// here. It moved to substitute_staged_preview_content() on the_content
			// priority 1 so the staged string is processed by core's
			// do_blocks / wpautop / do_shortcode pipeline instead of bypassing it.
			// By the time this method runs, $content IS the fully-filtered staged
			// content — which also means the ack-banner extraction above and the
			// TOC parse below now operate on the previewed version, as they should.
		}

		// The TOC and the body headings' ids come from ONE pass, so a TOC link
		// can never point at an id the body does not carry. The client no
		// longer invents ids (JS26-F4-02).
		$toc_headings = array();
		if ( $has_sidebar ) {
			$toc          = self::build_toc( $content );
			$content      = $toc['content'];
			$toc_headings = $toc['headings'];
		}

		// Wide tables and code blocks scroll inside a focusable, named region.
		// Independent of the sidebar: a document with no TOC still has them.
		$content = $this->wrap_scroll_regions( $content );

		$root_class = $is_preview ? 'dpma-document dpma-surface dpma-document--preview' : 'dpma-document dpma-surface';
		$grid_class = $has_sidebar ? 'dpma-document-grid dpma-document-grid--single' : 'dpma-document-grid dpma-document-grid--single dpma-document-grid--no-sidebar';

		ob_start();
		?>
		<a href="#dpma-document-content" class="dpma-skip-link"><?php esc_html_e( 'Skip to document content', 'dantian-policy-management' ); ?></a>

		<?php // The root is a plugin surface (the dark layer keys off .dpma-surface); the skip link above stays outside it and reads always-defined tokens. ?>
		<div class="<?php echo esc_attr( $root_class ); ?>">
			<?php if ( $is_preview ) : ?>
				<?php $this->render_preview_banner( $post ); ?>
			<?php endif; ?>
			<?php $this->render_breadcrumb( $post->ID ); ?>

			<div class="dpma-document-wrapper">
				<div class="<?php echo esc_attr( $grid_class ); ?>">
					<?php
					// DOM order is reading order: the title block first, then the
					// rail (search, contents, PDF), then the main column. Stacked,
					// the title is the first thing a reader meets and a keyboard user
					// reaches the rail after it; wide, the stylesheet places the rail
					// beside both, so nothing above the title in either layout.
					?>
					<div class="dpma-document-content" id="dpma-document-content">
						<?php $this->render_ack_obligation( $ack_obligation ); ?>

						<?php $this->render_header( $post, $document_type, $meta, $is_form, $changelog ); ?>

						<?php if ( ! $is_form ) : ?>
							<?php $this->render_version_info( $meta ); ?>
						<?php endif; ?>
					</div>

					<?php if ( $has_sidebar ) : ?>
						<aside class="dpma-document-sidebar" aria-label="<?php esc_attr_e( 'Document navigation', 'dantian-policy-management' ); ?>">
							<?php $this->render_toc( $toc_headings ); ?>
							<?php $this->render_sidebar_pdf_button( $post, null !== $ack_obligation ); ?>
						</aside>
					<?php endif; ?>

					<div class="dpma-document-main">
						<?php
						/**
						 * Fires above the document body, inside the main column.
						 *
						 * A render slot. Free prints its search-highlight bar here at
						 * priority 20; an extension may print a block that belongs between
						 * the version line and the body at the default priority 10, so it
						 * lands above the highlight bar. Output must be escaped by the
						 * callback.
						 *
						 * @since 1.0.0
						 *
						 * @param \WP_Post $post The document being rendered.
						 */
						do_action( 'dpma_document_before_body', $post );
						?>

						<div class="dpma-document-body">
						<?php
						// BEFORE-segment boundary: the filtered post content is not
						// echoed here — it is concatenated between the two buffered
						// segments in the return below, per the the_content filter
						// contract (a filter decorates and passes content through).
						$before = ob_get_clean();
						ob_start();
						?>
						</div>

						<?php
						// The acknowledgement follows the body directly (read, then confirm),
						// ahead of the history and related lists, which a reader who owes it
						// would otherwise scroll past to reach it. It stays AFTER the body:
						// the read-time and comprehension gates assume the reading came first.
						$this->render_ack_status_band( $post->ID, $ack_obligation );

						// MIDDLE-segment boundary: the acknowledgement banner is not echoed
						// here. It is plugin markup, built from escaped parts that each pass
						// their own allow-list (which keeps the <noscript> wrappers of the
						// no-JS controls). A second pass through the shared list would strip
						// those wrappers and leave the no-JS quiz live for every browser, so
						// it is concatenated between the buffered segments in the return.
						$middle = ob_get_clean();
						ob_start();

						$visible_fields = $this->get_visible_frontend_meta_fields();
						if ( ! $is_form && ! empty( $changelog ) && in_array( 'version_history', $visible_fields, true ) ) :
							?>
							<?php $this->render_changelog( $changelog ); ?>
						<?php endif; ?>

						<?php if ( in_array( 'related_documents', $visible_fields, true ) ) : ?>
							<?php $this->render_related_documents( $post->ID ); ?>
						<?php endif; ?>
						<?php $this->render_related_faqs( $post->ID ); ?>
					</div>
				</div>
			</div>
		<?php
		// AFTER-WRAPPER boundary: the root is still open. The suggest-an-edit card is
		// the last child of the root, outside the wrapper (whose inline-size
		// containment would make it the containing block of the fixed dialog), and
		// inside it, so a theme's content-column rule never narrows it.
		$after_wrapper = ob_get_clean();

		// Built by Edit_Suggestions, escaped as it is made, and concatenated like the
		// acknowledgement banner: its form and Interactivity directives would not
		// survive a pass through the shared allow-list. The feature switch is read
		// here because the card is no longer behind a filter that is only registered
		// when it is on.
		$suggest_html = Feature_Flags::is_suggestions_enabled() ? Edit_Suggestions::instance()->render_suggest_card( $post ) : '';

		return $before . $content . $middle . $ack_banner_html . $after_wrapper . $suggest_html . '</div>';
	}

	/**
	 * What the current viewer still owes on this document.
	 *
	 * The single answer to "must this viewer acknowledge, and have they not yet":
	 * the layout reads it to lead with the obligation, to demote the PDF button and
	 * to skip a second resolution in the status band. Null when nothing is owed
	 * (acknowledgements off, logged out, not required, not in the audience, or
	 * already validly acknowledged) — and on a version preview, which shows a
	 * staged body the viewer is not being asked to acknowledge (F-S23-01).
	 *
	 * @param int $post_id The document post ID.
	 * @return array{version: string}|null The version to acknowledge, or null.
	 */
	private function viewer_ack_obligation( int $post_id ): ?array {
		if ( $this->is_previewing( $post_id ) ) {
			return null;
		}

		if ( ! Feature_Flags::is_ack_system_enabled() || ! is_user_logged_in() ) {
			return null;
		}

		if ( ! get_post_meta( $post_id, 'dpma_ack_required', true ) ) {
			return null;
		}

		$acknowledgements = Acknowledgements::instance();
		$user_id          = get_current_user_id();
		if ( ! $acknowledgements->user_must_acknowledge( $post_id, $user_id ) || $acknowledgements->has_valid_acknowledgement( $post_id, $user_id ) ) {
			return null;
		}

		return array(
			// The version the reader is about to acknowledge: the label acknowledgement
			// records already carry for a document with none (F-S47-08).
			'version' => (string) ( get_post_meta( $post_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION ),
		);
	}

	/**
	 * Render the obligation callout that leads the content column.
	 *
	 * Names the job before the reader starts: read, then confirm at the end. Its link
	 * carries no aria-label, so the accessible name is the visible text (WCAG 2.5.3).
	 * Not sticky, by decision: a fixed bar would cover content at 320px and 400% zoom.
	 *
	 * @param array{version: string}|null $obligation From viewer_ack_obligation().
	 * @return void
	 */
	private function render_ack_obligation( ?array $obligation ): void {
		if ( null === $obligation ) {
			return;
		}
		?>
		<div class="dpma-ack-obligation" role="note">
			<?php dpma_icon( 'warning' ); ?>
			<p class="dpma-ack-obligation__text">
				<?php
				printf(
					/* translators: %s: document version the viewer must acknowledge */
					esc_html__( 'You need to acknowledge version %s. Read the document, then confirm at the end.', 'dantian-policy-management' ),
					esc_html( $obligation['version'] )
				);
				?>
				<a class="dpma-ack-obligation__link" href="#dpma-acknowledgement-section"><?php esc_html_e( 'Go to acknowledgement', 'dantian-policy-management' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Render the acknowledgement status band above the acknowledge form/banner.
	 *
	 * Surfaces two pieces of governance context that were previously invisible
	 * on the front end:
	 *  - the CURRENT user's own acknowledgement, once they HAVE acknowledged
	 *    (a completion confirmation shown nowhere else on the page);
	 *  - an aggregate "N of M acknowledged / N pending" summary for THIS
	 *    document, shown only to users holding the same capability the
	 *    acknowledgements admin report is gated on.
	 *
	 * 2E-005: this band previously also rendered a "required — not yet
	 * acknowledged" line for the pending case, immediately after the Version
	 * History section. That was a third, weakest-weight restatement of the
	 * same "acknowledgement required" state already carried by the top-of-page
	 * callout (render_ack_obligation()) and the full acknowledgement panel/form
	 * just below this band — and it read as if filed under Version History. Removed;
	 * the pending state is not this band's job.
	 *
	 * Renders nothing when the acknowledgement system is disabled, the document
	 * does not require acknowledgement, the visitor is not logged in, or the page
	 * is a version preview: the band reports on the live version, not the staged
	 * one the preview shows (F-S23-01).
	 *
	 * @param int                         $document_id The document post ID.
	 * @param array{version: string}|null $obligation  What the viewer still owes (viewer_ack_obligation()); null when nothing.
	 * @return void
	 */
	private function render_ack_status_band( int $document_id, ?array $obligation = null ): void {
		if ( $this->is_previewing( $document_id ) ) {
			return;
		}

		if ( ! Feature_Flags::is_ack_system_enabled() ) {
			return;
		}

		if ( ! get_post_meta( $document_id, 'dpma_ack_required', true ) ) {
			return;
		}

		if ( ! is_user_logged_in() ) {
			return;
		}

		$acknowledgements = Acknowledgements::instance();
		$user_id          = get_current_user_id();
		// A viewer who still owes the acknowledgement has none of their own to show, so
		// the audience and acknowledgement reads already made for the obligation are not repeated.
		$own_ack  = null;
		$show_own = false;
		if ( null === $obligation ) {
			$is_targeted   = $acknowledgements->user_must_acknowledge( $document_id, $user_id );
			$has_valid_ack = $is_targeted && $acknowledgements->has_valid_acknowledgement( $document_id, $user_id );
			$own_ack       = $has_valid_ack ? $acknowledgements->get_user_acknowledgement( $document_id, $user_id ) : null;
			$show_own      = $has_valid_ack && $own_ack;
		}

		// Same capability gate as the admin Policy Acknowledgement Report
		// (Acknowledgements_Admin — dpma_manage_acknowledgements /
		// dpma_view_acknowledgements) so this aggregate is only offered to
		// users who can already see the equivalent admin report.
		$can_view_aggregate = current_user_can( 'dpma_manage_acknowledgements' ) || current_user_can( 'dpma_view_acknowledgements' );
		$aggregate          = $can_view_aggregate ? $this->get_ack_aggregate( $document_id ) : null;

		if ( ! $show_own && null === $aggregate ) {
			return;
		}
		?>
		<div class="dpma-ack-status" role="status">
			<?php if ( $show_own ) : ?>
				<p class="dpma-ack-status__own dpma-ack-status__own--done">
					<span class="dpma-ack-status__dot dpma-ack-status__dot--done" aria-hidden="true"></span>
					<?php
					printf(
						/* translators: 1: date of acknowledgement, 2: acknowledged document version */
						esc_html__( 'You acknowledged this document on %1$s (version %2$s).', 'dantian-policy-management' ),
						esc_html( Acknowledgements::format_acknowledged_at( $own_ack ) ),
						esc_html( $own_ack->version )
					);
					// An acknowledgement of an earlier version that is still valid
					// (e.g. after a minor bump) should say that it still counts.
					$ack_current_version = (string) ( get_post_meta( $document_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION );
					if ( (string) $own_ack->version !== $ack_current_version && $acknowledgements->is_acknowledgement_version_valid( (string) $own_ack->version, $ack_current_version ) ) {
						echo ' ' . esc_html__( 'Your acknowledgement remains valid for the current version.', 'dantian-policy-management' );
					}
					?>
				</p>
			<?php endif; ?>

			<?php if ( null !== $aggregate ) : ?>
				<p class="dpma-ack-status__aggregate">
					<?php
					// Each count is pluralised on its own (a language with plural forms
					// cannot inflect three counts packed in one msgid); the two fragments
					// are joined by a translatable separator. The first is keyed on the
					// total, the number the noun "users required" agrees with.
					$ack_part     = sprintf(
						/* translators: 1: number of users who have acknowledged this document, 2: total number of users required to acknowledge it */
						_n( '%1$d of %2$d acknowledged', '%1$d of %2$d acknowledged', (int) $aggregate['total'], 'dantian-policy-management' ),
						(int) $aggregate['acknowledged'],
						(int) $aggregate['total']
					);
					$pending_part = sprintf(
						/* translators: %d: number of users who have not yet acknowledged this document */
						_n( '%d pending', '%d pending', (int) $aggregate['pending'], 'dantian-policy-management' ),
						(int) $aggregate['pending']
					);
					echo esc_html(
						sprintf(
							/* translators: 1: "N of M acknowledged" fragment, 2: "N pending" fragment */
							__( '%1$s · %2$s', 'dantian-policy-management' ),
							$ack_part,
							$pending_part
						)
					);
					?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Compute the "N of M acknowledged" aggregate for a document's configured
	 * audience.
	 *
	 * Uses the same primitives as the Compliance Overview and the admin
	 * Acknowledgements screen, so the figures cannot drift: the denominator is
	 * the REQUIRED audience (`Acknowledgements::get_required_user_ids()` over
	 * `Audience::get_target_user_ids()` — waived users excluded), and the
	 * numerator is that audience intersected with the document's valid
	 * acknowledgements from `Acknowledgements::get_valid_ack_user_ids_by_doc()`,
	 * the bulk twin of `has_valid_acknowledgement()`. A cache miss is one
	 * audience resolution and one acknowledgement read, whatever the audience
	 * size; no user is loaded or queried one by one (PF-F25-1).
	 *
	 * @param int $document_id The document post ID.
	 * @return array{total:int,acknowledged:int,pending:int}|null Null when the
	 *              document requires no acknowledgement, has no configured target
	 *              audience, or nobody in it is currently required to acknowledge.
	 */
	private function get_ack_aggregate( int $document_id ): ?array {
		// PERF-F23: cached because this is a WHOLE-AUDIENCE compute on a
		// member-facing page render, and its admin twin caches the identical
		// compute in its caller (Compliance_Overview::get_kpis()).
		//
		// A null result is cached as an empty array so "no audience" — the
		// common case on a document nobody is required to acknowledge — is a
		// cache hit too, rather than re-running the audience work every view.
		$cache_key = self::ACK_AGGREGATE_CACHE_PREFIX . $document_id;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return array() === $cached ? null : $cached;
		}

		// Nobody must acknowledge a document that does not require it — the same
		// first test user_must_acknowledge() applies.
		if ( ! get_post_meta( $document_id, 'dpma_ack_required', true ) ) {
			set_transient( $cache_key, array(), self::ACK_AGGREGATE_CACHE_TTL );
			return null;
		}

		$acknowledgements = Acknowledgements::instance();
		$required         = $acknowledgements->get_required_user_ids( $document_id, Audience::get_target_user_ids( $document_id ) );
		if ( empty( $required ) ) {
			set_transient( $cache_key, array(), self::ACK_AGGREGATE_CACHE_TTL );
			return null;
		}

		$valid        = $acknowledgements->get_valid_ack_user_ids_by_doc( array( $document_id ) )[ $document_id ] ?? array();
		$total        = count( $required );
		$acknowledged = 0;
		foreach ( $required as $user_id ) {
			if ( isset( $valid[ (int) $user_id ] ) ) {
				++$acknowledged;
			}
		}

		$aggregate = array(
			'total'        => $total,
			'acknowledged' => $acknowledged,
			'pending'      => $total - $acknowledged,
		);

		set_transient( $cache_key, $aggregate, self::ACK_AGGREGATE_CACHE_TTL );

		return $aggregate;
	}

	/**
	 * Drop one document's cached acknowledgement aggregate.
	 *
	 * Hooked to `dpma_acknowledgement_recorded` and
	 * `dpma_acknowledgements_invalidated`, both of which pass the document ID
	 * first. The figure is compliance evidence shown to managers, so it must
	 * move the moment an acknowledgement does — waiting out a TTL would show a
	 * stale count on a page whose entire purpose is to report the current one.
	 *
	 * The capability gate stays OUTSIDE the cache: the aggregate is
	 * user-independent by construction, so it is cached once per document and
	 * never per user.
	 *
	 * @param int $document_id Document post ID, from the action's first argument.
	 * @return void
	 */
	public function invalidate_ack_aggregate_cache( $document_id ): void {
		$document_id = (int) $document_id;
		if ( $document_id > 0 ) {
			delete_transient( self::ACK_AGGREGATE_CACHE_PREFIX . $document_id );
		}
	}

	/**
	 * Reserve the search-highlight bar's space server-side.
	 *
	 * PERF-F21 (perf audit 2026-08-12) — the CLS half.
	 *
	 * `search-highlight.js` used to CREATE this bar and `insertBefore()` it above
	 * `.dpma-document-body` after first paint, with no space reserved. Everything
	 * below shifted down by the bar's height — a single ~40px displacement of the
	 * entire article region, which on a short viewport can approach the 0.1 CLS
	 * threshold on its own. The subsequent `scrollIntoView()` masked it visually
	 * without preventing it being recorded.
	 *
	 * The server already knows the request carries `?highlight=`, so it can emit
	 * the slot in the initial HTML and let JS fill its text. That is the whole
	 * fix: no element is inserted after paint, so there is nothing to shift.
	 *
	 * The bar renders EMPTY and is filled by JS — including when there are zero
	 * matches, where it says "No matches for X" rather than collapsing. Collapsing
	 * would reintroduce the shift in exactly the case the reader is most confused
	 * by (they followed a search result and see no highlight), so the honest
	 * message is both the better UX and the one with no layout cost. Decided
	 * 2026-08-19; see DECISIONS.
	 *
	 * The live region is the inner text span, marked `role="status"` (not the bar
	 * itself, which also holds the Hide/Show toggle that JS appends). The span is
	 * emitted empty so the region exists before JS fills it, which makes the fill
	 * announce reliably. The toggle button announces its own state changes via
	 * `announceToScreenReader()`.
	 *
	 * Nonce: none needed. This reads a display-only GET parameter and emits no
	 * user-supplied text — the query string is rendered by JS from
	 * `window.location`, escaped there, never echoed from PHP.
	 *
	 * Hooked to `dpma_document_before_body` at priority 20, so Free prints its
	 * search-highlight bar here after anything an extension prints at the default
	 * priority 10. The action also passes the document being rendered; the bar
	 * does not need it, so the callback takes no parameters.
	 *
	 * @return void
	 */
	public function render_highlight_bar_slot(): void {
		$highlight = Request::public_text( 'highlight' );

		if ( '' === $highlight ) {
			return;
		}

		// Emitted EMPTY but NOT hidden. `hidden` would be self-defeating: a
		// hidden element occupies no space, so un-hiding it after paint is the
		// same layout shift under a different name. The slot holds its final
		// height from first paint via .dpma-highlight-bar--reserved's
		// min-height, and JS fills its text in place.
		//
		// The live region is the inner text span, not the bar: JS appends the
		// Hide/Show highlights toggle to the bar, and a control inside a
		// role="status" region is re-read with every announcement. The span is
		// emitted empty so the live region exists before JS fills it, which is
		// what makes the fill announce reliably.
		//
		// Nothing user-supplied is echoed here — the query string is rendered
		// by JS from window.location, escaped there. Keeping PHP out of that
		// entirely means there is no escaping question to get wrong.
		echo '<div class="dpma-highlight-bar dpma-highlight-bar--reserved" data-dpma-highlight-slot="1"><span class="dpma-highlight-bar__text" role="status"></span></div>';
	}

	/**
	 * Render breadcrumb navigation.
	 *
	 * @param int $post_id The post ID.
	 * @return void
	 */
	private function render_breadcrumb( int $post_id ): void {
		// RF-3: an uncategorised document has an empty term hierarchy, but it
		// still needs a route back to the hub. Only the term links are
		// conditional (the loop below no-ops on an empty hierarchy) — the
		// current-title crumb always renders, and so does the hub-root link
		// whenever a hub page is configured.
		$hierarchy = $this->get_breadcrumb_hierarchy( $post_id );

		$current_post  = get_post( $post_id );
		$current_title = $current_post
			? $current_post->post_title
			: ( get_post_field( 'post_title', $post_id, 'raw' ) ?? '' );

		$crumbs = array();
		$hub    = self::hub_root_crumb();
		if ( null !== $hub ) {
			$crumbs[] = $hub;
		}

		foreach ( $hierarchy as $term ) {
			// F-S23-06 — get_term_link() returns WP_Error for a term it cannot
			// link (taxonomy gone, a filter refusing it). Leave that crumb and its
			// separator out rather than hand the error to esc_url().
			$term_link = get_term_link( $term );
			if ( is_wp_error( $term_link ) ) {
				continue;
			}
			$crumbs[] = array(
				'label' => (string) $term->name,
				'url'   => (string) $term_link,
			);
		}

		$crumbs[] = array(
			'label' => (string) $current_title,
			'url'   => '',
		);

		echo wp_kses( self::breadcrumb_html( $crumbs ), dpma_kses_allowed() );
	}

	/**
	 * The Document Hub root crumb, or null when the hub is not to be linked.
	 *
	 * Shared by the document and the FAQ breadcrumbs, and by the FAQ's way-back
	 * link, so all three apply one rule. With no hub page configured, or one that
	 * has since been deleted, there is no crumb rather than a link to an invented
	 * slug: the document type has no public archive to fall back to, and a link
	 * that 404s on a fresh install is worse than none (F14-11).
	 *
	 * F-S12-05 — the saved ID was a page when it was chosen, but the page can
	 * since have been made private, drafted or password-protected. Its title and
	 * permalink would then be printed to every viewer, so the crumb is also left
	 * out unless the page is publicly viewable.
	 *
	 * @return array{label:string,url:string}|null
	 */
	private static function hub_root_crumb(): ?array {
		$hub_page_id = (int) get_option( 'dpma_hub_page', 0 );
		$hub_listed  = $hub_page_id > 0 && is_post_publicly_viewable( $hub_page_id ) && ! post_password_required( $hub_page_id );
		$hub_url     = $hub_listed ? get_permalink( $hub_page_id ) : false;
		if ( ! $hub_url ) {
			return null;
		}

		$hub_title = (string) get_the_title( $hub_page_id );
		if ( '' === $hub_title ) {
			$hub_title = __( 'Document Hub', 'dantian-policy-management' );
		}

		return array(
			'label' => $hub_title,
			'url'   => (string) $hub_url,
		);
	}

	/**
	 * The breadcrumb `<nav>` for a trail, as one escaped string.
	 *
	 * Every crumb but the last is a link followed by a separator; the last (an
	 * empty `url`) is the current page. Both views, the document's and the FAQ's,
	 * build their trail and hand it here.
	 *
	 * @param array<int,array{label:string,url:string}> $crumbs Trail, root first.
	 * @return string
	 */
	private static function breadcrumb_html( array $crumbs ): string {
		$items = '';
		foreach ( $crumbs as $crumb ) {
			if ( '' !== $crumb['url'] ) {
				$items .= sprintf(
					'<a href="%1$s">%2$s</a><span class="dpma-breadcrumb-separator" aria-hidden="true">&gt;</span>',
					esc_url( $crumb['url'] ),
					esc_html( $crumb['label'] )
				);
			} else {
				$items .= sprintf(
					'<span class="dpma-breadcrumb-current" aria-current="page">%s</span>',
					esc_html( $crumb['label'] )
				);
			}
		}

		return sprintf(
			'<nav class="dpma-breadcrumb" aria-label="%1$s">%2$s</nav>',
			esc_attr__( 'Breadcrumb', 'dantian-policy-management' ),
			$items
		);
	}

	/**
	 * Get the breadcrumb hierarchy for a post.
	 *
	 * Computed from the term caches core already keeps — the object-term cache
	 * the singular main query primed (get_the_terms()) and the term cache
	 * (ancestors, primed one level per query) — so a repeat view costs no query
	 * and nothing is stored in wp_options. A transient, a version option and a
	 * LIKE-DELETE sweep used to sit in front of an uncached wp_get_post_terms()
	 * to hide its cost (PF-F25-4).
	 *
	 * @param int $post_id The post ID.
	 * @return array Ordered hierarchical terms (may be empty).
	 */
	private function get_breadcrumb_hierarchy( int $post_id ): array {
		$cat_tax    = Content_Keys::document_category();
		$categories = get_the_terms( $post_id, $cat_tax );

		// get_the_terms() reports "none assigned" as false and a failure as WP_Error.
		if ( ! is_array( $categories ) || empty( $categories ) ) {
			return array();
		}

		// wp_get_post_terms( 'orderby' => 'parent' ) sorted at the database; the
		// cached read carries no order, so sort here. usort() is stable (PHP 8.0+),
		// so terms sharing a parent keep the order get_the_terms() returned.
		usort(
			$categories,
			static fn( $a, $b ): int => (int) $a->parent <=> (int) $b->parent
		);

		// Prime the ancestors a level at a time (one query per level of depth, none
		// for a level already cached) so get_ancestors() below reads only the cache.
		// $update_meta_cache is false: nothing here reads term meta.
		$level = array_unique( array_filter( array_map( static fn( $t ): int => (int) $t->parent, $categories ) ) );
		$walk  = array();
		while ( $level ) {
			_prime_term_caches( array_values( $level ), false );
			$next = array();
			foreach ( $level as $term_id ) {
				$walk[ $term_id ] = true;
				$ancestor         = get_term( $term_id, $cat_tax );
				if ( $ancestor && ! is_wp_error( $ancestor ) && (int) $ancestor->parent > 0 && ! isset( $walk[ (int) $ancestor->parent ] ) ) {
					$next[ (int) $ancestor->parent ] = (int) $ancestor->parent;
				}
			}
			$level = $next;
		}

		// Resolve the full ancestor chain for each assigned term so the breadcrumb
		// renders correctly even when only a child category is selected on the document.
		$all_terms = $categories;
		$seen_ids  = array_flip( array_column( $categories, 'term_id' ) );

		foreach ( $categories as $term ) {
			if ( $term->parent > 0 ) {
				$ancestors = get_ancestors( $term->term_id, $cat_tax, 'taxonomy' );
				foreach ( $ancestors as $ancestor_id ) {
					if ( ! isset( $seen_ids[ $ancestor_id ] ) ) {
						$ancestor = get_term( $ancestor_id, $cat_tax );
						if ( $ancestor && ! is_wp_error( $ancestor ) ) {
							$all_terms[]              = $ancestor;
							$seen_ids[ $ancestor_id ] = true;
						}
					}
				}
			}
		}

		return $this->build_term_hierarchy( $all_terms );
	}

	/**
	 * Build hierarchical term list from flat array.
	 *
	 * @param array $terms Array of term objects.
	 * @return array Ordered hierarchical terms.
	 */
	private function build_term_hierarchy( array $terms ): array {
		$hierarchy  = array();
		$term_map   = array();
		$root_terms = array();

		// Build term map
		foreach ( $terms as $term ) {
			$term_map[ $term->term_id ] = $term;
			if ( 0 === $term->parent ) {
				$root_terms[] = $term;
			}
		}

		// Build hierarchy starting from root
		foreach ( $root_terms as $root ) {
			$hierarchy[] = $root;
			$this->add_children_to_hierarchy( $root, $terms, $hierarchy );
		}

		return $hierarchy;
	}

	/**
	 * Recursively add child terms to hierarchy.
	 *
	 * @param \WP_Term $parent_term Parent term.
	 * @param array    $all_terms   All terms.
	 * @param array    $hierarchy   Reference to hierarchy array.
	 * @return void
	 */
	private function add_children_to_hierarchy( \WP_Term $parent_term, array $all_terms, array &$hierarchy ): void {
		foreach ( $all_terms as $term ) {
			if ( $term->parent === $parent_term->term_id && ! in_array( $term, $hierarchy, true ) ) {
				$hierarchy[] = $term;
				$this->add_children_to_hierarchy( $term, $all_terms, $hierarchy );
			}
		}
	}

	/**
	 * Load the TOC Interactivity store (dpma/toc) for a TOC that is about to print.
	 *
	 * Called from render_toc(), not enqueue_assets(), because only once the body
	 * is parsed is it known that a TOC exists. It is not in render_toc_chrome():
	 * the docs portal prints that chrome too and must not start the reading tracker.
	 *
	 * @param array $headings Heading data from build_toc().
	 * @return void
	 */
	private function enqueue_toc_store( array $headings ): void {
		if ( array() === $headings ) {
			return;
		}

		// Enqueue the store module and bootstrap its namespace so the runtime defers
		// hydration until the store registers (the active-link highlighting binds here).
		Plugin::enqueue_module( 'dpma-toc' );
		if ( function_exists( 'wp_interactivity_state' ) ) {
			// trackReading: the reading-reach tracker runs on this page when the
			// ack form carries data-readtime-active="1", which the same setting
			// decides (Acknowledgements form render). The store imports the
			// tracker only then, so a page where nothing starts it (the docs
			// portal sets no flag) fetches none of it. With the setting on,
			// dpma-readtime-capture is enqueued on every document view and
			// has the tracker as a static dependency, so it is preloaded
			// without a further request; the progress bar loads it the same way.
			wp_interactivity_state(
				'dpma/toc',
				array( 'trackReading' => (bool) get_option( 'dpma_readtime_telemetry_enabled', false ) )
			);
		}
	}

	/**
	 * Render table of contents.
	 *
	 * @param array $headings Heading data from build_toc().
	 * @return void
	 */
	private function render_toc( array $headings ): void {
		$this->render_search_box();
		$this->enqueue_toc_store( $headings );
		self::render_toc_chrome( $headings );
	}

	/**
	 * Print the "On this page" table of contents: wrapper, title, toggle and list.
	 *
	 * F-S25-04 — the one copy of this chrome. The single-document template
	 * (render_toc()) and the docs portal (Shortcodes_Docsite_Trait) both print it
	 * from here, so the markup toc.js and the `.dpma-toc-*` styles read cannot
	 * drift between the two surfaces (JS-A-14). Each caller prints its own
	 * surroundings: the search box, the portal's `<aside>`. Prints nothing when
	 * there are no headings.
	 *
	 * @param array $headings Heading data from the TOC builders: level, id, text.
	 * @return void
	 */
	public static function render_toc_chrome( array $headings ): void {
		if ( empty( $headings ) ) {
			return;
		}
		?>
		<div class="dpma-toc-wrapper" role="navigation" aria-label="<?php esc_attr_e( 'Table of Contents', 'dantian-policy-management' ); ?>"
			data-wp-interactive="dpma/toc"
			data-wp-context='{ "activeId": "" }'
			data-wp-init="callbacks.init">
			<h2 class="dpma-toc-title">
				<span class="dpma-toc-title-text" id="dpma-toc-title"><?php esc_html_e( 'On this page', 'dantian-policy-management' ); ?></span>
				<?php
				/*
				 * A real button, not `role="button"` on the heading: overwriting the
				 * implicit heading role removed the TOC from screen-reader heading
				 * navigation at exactly the width where it matters, and orphaned the
				 * list's aria-labelledby onto something reported as a button.
				 * Emitted `hidden`: the button exists only while toc.js reports the
				 * collapsible layout (it clears `hidden` from the same sentinel that
				 * gates the toggle behaviour). Its presence must not depend on a
				 * stylesheet — the docs portal view does not load document.css — and
				 * with no JS there is nothing for it to toggle.
				 */
				?>
				<?php /* no-js-exempt: emitted `hidden` and revealed only by toc.js on the collapsible layout; without JS the contents list below it is always visible. */ ?>
				<button type="button" class="dpma-toc-toggle" hidden aria-expanded="false" aria-controls="dpma-toc-list" aria-label="<?php esc_attr_e( 'Toggle table of contents', 'dantian-policy-management' ); ?>"></button>
			</h2>
			<ul class="dpma-toc-list" id="dpma-toc-list" aria-labelledby="dpma-toc-title">
				<?php self::render_toc_list( $headings ); ?>
			</ul>
		</div>
		<?php
	}

	/**
	 * Derive a heading anchor id from the heading's text.
	 *
	 * Used by build_toc(), which the document template and the docs portal both
	 * call, so the two surfaces derive ids by one rule. `sanitize_title()` is a URL-path slug function: it
	 * folds accents, lowercases and dashes the text, but percent-encodes every
	 * non-Latin character ("日本語" -> `%e6%97%a5%e6%9c%ac%e8%aa%9e`). That is
	 * valid in a permalink but a poor HTML id: a fragment typed or pasted as
	 * `#日本語` never matches it. HTML5 ids may hold any non-whitespace character,
	 * so the percent-encoded remainder is decoded back to UTF-8. Latin text is
	 * unchanged (no `%` to decode), so existing anchors keep working.
	 *
	 * @param string $text Heading text.
	 * @return string The id, or '' when the text yields no usable id.
	 */
	public static function heading_id_from_text( string $text ): string {
		$slug = sanitize_title( $text );
		if ( '' === $slug || false === strpos( $slug, '%' ) ) {
			return $slug;
		}

		$decoded = rawurldecode( $slug );
		$is_utf8 = mb_check_encoding( $decoded, 'UTF-8' );
		if ( ! $is_utf8 ) {
			// Cannot be a clean id; keep the encoded (still valid) slug.
			return $slug;
		}

		// An id may not contain whitespace. sanitize_title() leaves some Unicode
		// separators (e.g. the ideographic space) percent-encoded; dash them the
		// way it dashes an ASCII space.
		$decoded = preg_replace( '/[\s\p{Z}]+/u', '-', $decoded );
		if ( ! is_string( $decoded ) ) {
			return $slug;
		}

		return trim( $decoded, '-' );
	}

	/**
	 * Build the TOC heading list AND write matching ids onto the body headings,
	 * in one parse pass.
	 *
	 * The server is the single source of heading ids. The TOC links are
	 * `sanitize_title()` slugs, and the body headings used to get a different,
	 * client-side slug at runtime. The two disagreed on accented letters
	 * ("Whānau" -> `whanau` vs `whnau`), non-Latin text and duplicate headings,
	 * so those TOC links led nowhere. Here the id is derived once, de-duplicated
	 * once, and written onto the heading; the script only reads ids.
	 *
	 * An id the author already set is kept as-is. A derived slug that would
	 * collide with any heading id on the page gets a numeric suffix (-2, -3, …).
	 * A heading with no usable slug (e.g. image-only) is left out of the TOC and
	 * given no id.
	 *
	 * Static, and shared by the single template and the docs portal, so the two
	 * surfaces derive ids by one rule and share one cache entry per body.
	 *
	 * @param string $content The post content.
	 * @return array{content: string, headings: array<int, array{level: int, id: string, text: string}>}
	 */
	public static function build_toc( string $content ): array {
		// A body with no h2/h3 has nothing to derive or write: skip the parse, the
		// cache round trip and the hash. A false positive (an "<h2x" tag) only
		// falls through to the full path.
		if ( false === stripos( $content, '<h2' ) && false === stripos( $content, '<h3' ) ) {
			return array(
				'content'  => $content,
				'headings' => array(),
			);
		}

		// F-S31-02 — pass 1 below is a tree-building parse of the whole body, about
		// 0.4 ms per KB, on every view of every document with a sidebar. What it
		// derives (the heading list and the ids to write) is a pure function of the
		// body, so it is held in the object cache keyed on the whole body: another
		// viewer's differently-filtered body hashes differently, and nothing but
		// heading text is stored. The locale is in the key because the slug rules
		// (remove_accents) vary with it. Only a persistent object cache keeps this
		// across requests; without one it still saves a repeat render in a request.
		$cache_key = 'toc:' . md5( $content ) . ':' . get_locale();
		$derived   = wp_cache_get( $cache_key, self::RENDER_CACHE_GROUP, false, $found );
		if ( ! $found || ! is_array( $derived ) || ! isset( $derived['headings'], $derived['ids_by_index'] ) ) {
			$derived = self::derive_toc( $content );
			if ( null === $derived ) {
				return array(
					'content'  => $content,
					'headings' => array(),
				);
			}
			wp_cache_set( $cache_key, $derived, self::RENDER_CACHE_GROUP, self::RENDER_CACHE_TTL );
		}

		$headings     = $derived['headings'];
		$ids_by_index = $derived['ids_by_index'];

		// Pass 2 (attribute writer): inject the derived ids. set_attribute()
		// escapes and quotes the value.
		if ( ! empty( $ids_by_index ) ) {
			$writer = new \WP_HTML_Tag_Processor( $content );
			$index  = -1;
			while ( $writer->next_tag() ) {
				$tag = $writer->get_tag();
				if ( 'H2' !== $tag && 'H3' !== $tag ) {
					continue;
				}
				++$index;
				if ( isset( $ids_by_index[ $index ] ) ) {
					$writer->set_attribute( 'id', $ids_by_index[ $index ] );
				}
			}
			$content = $writer->get_updated_html();
		}

		return array(
			'content'  => $content,
			'headings' => $headings,
		);
	}

	/**
	 * Derive a body's TOC headings and the ids to write onto it (pass 1 of build_toc()).
	 *
	 * @param string $content The post content.
	 * @return array{headings: array<int, array{level: int, id: string, text: string}>, ids_by_index: array<int,string>}|null
	 *         Null when the HTML API cannot parse the fragment.
	 */
	private static function derive_toc( string $content ): ?array {
		$processor = \WP_HTML_Processor::create_fragment( $content );
		if ( null === $processor ) {
			return null;
		}

		// Pass 1 (balanced parser): read each h2/h3's text and existing id.
		// Walk with the HTML API (F4-003); reading the real `id` attribute means an
		// author-set anchor is honoured. Inner text is collected from child text
		// nodes.
		$found = array();
		$index = -1;
		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();
			if ( 'H2' !== $tag && 'H3' !== $tag ) {
				continue;
			}
			++$index;
			$existing_id = $processor->get_attribute( 'id' );

			$text = '';
			while ( $processor->next_token() ) {
				if ( '#text' === $processor->get_token_type() ) {
					$text .= $processor->get_modifiable_text();
				} elseif ( $processor->get_tag() === $tag && $processor->is_tag_closer() ) {
					break;
				}
			}

			$found[ $index ] = array(
				'level' => ( 'H2' === $tag ) ? 2 : 3,
				'text'  => trim( $text ),
				'id'    => ( is_string( $existing_id ) && '' !== $existing_id ) ? $existing_id : '',
			);
		}

		// Reserve every id the author set before deriving any, so a derived slug
		// can never take an id a LATER heading already owns.
		$used = array();
		foreach ( $found as $item ) {
			if ( '' !== $item['id'] ) {
				$used[ $item['id'] ] = true;
			}
		}

		// Derive the missing ids, de-duplicating against the reserved set.
		$headings     = array();
		$ids_by_index = array();
		foreach ( $found as $position => $item ) {
			$id = $item['id'];
			if ( '' === $id ) {
				$base = self::heading_id_from_text( $item['text'] );
				if ( '' === $base ) {
					continue;
				}
				$id      = $base;
				$counter = 2;
				while ( isset( $used[ $id ] ) ) {
					$id = $base . '-' . $counter;
					++$counter;
				}
				$used[ $id ]               = true;
				$ids_by_index[ $position ] = $id;
			}

			$headings[] = array(
				'level' => $item['level'],
				'id'    => $id,
				'text'  => $item['text'],
			);
		}

		return array(
			'headings'     => $headings,
			'ids_by_index' => $ids_by_index,
		);
	}

	/**
	 * Wrap each wide author block (table, preformatted text) in a keyboard-focusable,
	 * named scroll region.
	 *
	 * A table or code block wider than its column scrolls horizontally (WCAG 1.4.10
	 * Reflow). A scroll container a keyboard user cannot focus is unusable (WCAG
	 * 2.1.1), and the CSS used to make the table/pre element itself the scroll
	 * container, which cannot carry a role without losing its own semantics. The
	 * convention the admin tables already use is a wrapper:
	 * `<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="…">`.
	 *
	 * Core's HTML API (floor: WordPress 6.7) can read and edit attributes but has no
	 * way to insert a wrapper element, so the elements are located with the
	 * balanced HTML Processor, tagged with a transient attribute, and the wrapper
	 * is spliced at that tag's position in the updated markup. The result is then
	 * re-parsed and every wrapper checked to contain exactly its one element; on any
	 * doubt (unsupported markup, an implied end tag, a mismatch) the content is
	 * returned UNCHANGED, which the stylesheet still scrolls, just without the
	 * focusable region. Only the outermost table/pre is wrapped, and one already
	 * inside a `dpma-table-scroll` wrapper is left alone.
	 *
	 * @param string $content Filtered document body HTML.
	 * @return string The body with wrappers, or $content unchanged.
	 */
	private function wrap_scroll_regions( string $content ): string {
		if ( false === stripos( $content, '<table' ) && false === stripos( $content, '<pre' ) ) {
			return $content;
		}

		// F-S34-01 — the pass below is two full HTML-API parses of the body (the
		// locating walk, then the verification re-parse), run on every view of every
		// document that holds a table or a code block. Its result is a pure function
		// of the body and the locale (the default region labels are translated), so
		// the FINAL string is kept in the object cache keyed on the whole body:
		// another viewer's differently-filtered body hashes differently. An
		// unchanged verdict (markup that could not be placed safely) is stored too,
		// so a malformed body is not re-parsed on every view. Unlike the TOC cache,
		// this holds the complete rendered body HTML, which is already filtered for
		// the viewer who triggered it; the key being a hash of that same body is
		// what keeps it from reaching a viewer whose body differs. Only a persistent
		// object cache keeps it across requests.
		$cache_key = 'scroll:' . md5( $content ) . ':' . get_locale();
		$cached    = wp_cache_get( $cache_key, self::RENDER_CACHE_GROUP, false, $found );
		if ( $found && is_string( $cached ) ) {
			return $cached;
		}

		$wrapped = $this->build_scroll_regions( $content );
		wp_cache_set( $cache_key, $wrapped, self::RENDER_CACHE_GROUP, self::RENDER_CACHE_TTL );

		return $wrapped;
	}

	/**
	 * Compute the scroll-region wrapping for a body that holds a table or pre.
	 *
	 * The uncached half of {@see self::wrap_scroll_regions()}, which documents the
	 * approach and the fall-back to the unchanged body.
	 *
	 * @param string $content Filtered document body HTML containing a table or pre.
	 * @return string The body with wrappers, or $content unchanged.
	 */
	private function build_scroll_regions( string $content ): string {
		$processor = \WP_HTML_Processor::create_fragment( $content );
		if ( null === $processor ) {
			return $content;
		}

		// Pass 1: find the outermost table/pre elements (not already wrapped) and
		// tag each opener.
		$targets      = array();
		$open         = null; // Index in $targets of the element being read.
		$level        = 0;    // Same-name nesting level inside that element.
		$in_caption   = false;
		$wrapper_open = 0;    // >0 while inside an existing scroll wrapper.
		$tables       = 0;
		$blocks       = 0;

		while ( $processor->next_token() ) {
			if ( '#text' === $processor->get_token_type() ) {
				if ( $in_caption && null !== $open ) {
					$targets[ $open ]['caption'] .= $processor->get_modifiable_text();
				}
				continue;
			}
			if ( '#tag' !== $processor->get_token_type() ) {
				continue;
			}

			$tag    = (string) $processor->get_tag();
			$closer = $processor->is_tag_closer();

			if ( null !== $open ) {
				if ( $tag === $targets[ $open ]['tag'] ) {
					if ( $closer ) {
						--$level;
						if ( 0 === $level ) {
							$open       = null;
							$in_caption = false;
						}
					} else {
						++$level;
						++$targets[ $open ]['nested'];
					}
				} elseif ( 'CAPTION' === $tag && 1 === $level ) {
					$in_caption = ! $closer;
				}
				continue;
			}

			if ( 'DIV' === $tag ) {
				if ( $wrapper_open > 0 ) {
					$wrapper_open += $closer ? -1 : 1;
				} elseif ( ! $closer && $processor->has_class( 'dpma-table-scroll' ) ) {
					$wrapper_open = 1;
				}
				continue;
			}

			if ( $closer || $wrapper_open > 0 || ( 'TABLE' !== $tag && 'PRE' !== $tag ) ) {
				continue;
			}

			$index   = count( $targets );
			$is_pre  = 'PRE' === $tag;
			$ordinal = $is_pre ? ++$blocks : ++$tables;
			$processor->set_attribute( 'data-dpma-sr', (string) $index );

			$targets[ $index ] = array(
				'tag'     => $tag,
				'nested'  => 0,
				'caption' => '',
				'default' => $is_pre
					/* translators: %d: position of the code block in the document, e.g. "Code block 2". */
					? sprintf( __( 'Code block %d', 'dantian-policy-management' ), $ordinal )
					/* translators: %d: position of the table in the document, e.g. "Table 2". */
					: sprintf( __( 'Table %d', 'dantian-policy-management' ), $ordinal ),
			);
			$open  = $index;
			$level = 1;
		}

		if ( null !== $processor->get_last_error() || null !== $open || array() === $targets ) {
			return $content;
		}

		$marked = $processor->get_updated_html();

		// Pass 2: splice a wrapper around each tagged element. $with_marker keeps a
		// transient attribute on the wrapper so the verification pass can find it.
		$splice = static function ( bool $with_marker ) use ( $marked, $targets ): ?string {
			$out    = '';
			$cursor = 0;

			foreach ( $targets as $index => $target ) {
				$marker = ' data-dpma-sr="' . $index . '"';
				$at     = strpos( $marked, $marker, $cursor );
				if ( false === $at ) {
					return null;
				}

				// set_attribute() places a new attribute straight after the tag name.
				$name_len = strlen( $target['tag'] );
				$start    = $at - $name_len - 1;
				if (
					$start < $cursor
					|| '<' !== $marked[ $start ]
					|| 0 !== strcasecmp( substr( $marked, $start + 1, $name_len ), $target['tag'] )
				) {
					return null;
				}

				// The closer is the (nested + 1)th `</tag` after the opener.
				$close_end = $at;
				for ( $i = 0; $i <= $target['nested']; ++$i ) {
					$close_at = stripos( $marked, '</' . $target['tag'], $close_end );
					if ( false === $close_at ) {
						return null;
					}
					$after = $marked[ $close_at + 2 + $name_len ] ?? '';
					if ( '>' !== $after && '/' !== $after && ! ctype_space( $after ) ) {
						return null;
					}
					$close_end = $close_at + 1;
				}
				$close_end = strpos( $marked, '>', $close_end );
				if ( false === $close_end ) {
					return null;
				}
				++$close_end;

				$name  = trim( (string) preg_replace( '/\s+/u', ' ', $target['caption'] ) );
				$label = '' !== $name ? $name : $target['default'];

				$out   .= substr( $marked, $cursor, $start - $cursor )
					. '<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="' . esc_attr( $label ) . '"'
					. ( $with_marker ? ' data-dpma-sr="w"' : '' ) . '>'
					. substr( $marked, $start, $at - $start )
					. substr( $marked, $at + strlen( $marker ), $close_end - $at - strlen( $marker ) )
					. '</div>';
				$cursor = $close_end;
			}

			return $out . substr( $marked, $cursor );
		};

		$probe = $splice( true );
		if ( null === $probe || ! self::scroll_regions_are_well_formed( $probe, count( $targets ) ) ) {
			return $content;
		}

		return $splice( false ) ?? $content;
	}

	/**
	 * Whether every transient scroll wrapper in $html holds exactly one table/pre.
	 *
	 * The verification half of {@see self::wrap_scroll_regions()}: a wrapper opener
	 * must be followed directly by a table or pre opener, and that element's closer
	 * directly by the wrapper's own closer.
	 *
	 * @param string $html     HTML carrying `data-dpma-sr="w"` on each new wrapper.
	 * @param int    $expected Number of wrappers that were inserted.
	 * @return bool
	 */
	private static function scroll_regions_are_well_formed( string $html, int $expected ): bool {
		$check = \WP_HTML_Processor::create_fragment( $html );
		if ( null === $check ) {
			return false;
		}

		$found = 0;
		while ( true ) {
			$token = self::advance_html_token( $check );
			if ( null === $token ) {
				break;
			}

			if (
				'#tag' !== $token['type']
				|| $token['closer']
				|| 'DIV' !== $token['tag']
				|| 'w' !== $check->get_attribute( 'data-dpma-sr' )
			) {
				continue;
			}

			// The wrapper opener must be followed directly by a TABLE or PRE opener.
			$inner = self::advance_html_token( $check );
			if ( null === $inner || '#tag' !== $inner['type'] || $inner['closer'] ) {
				return false;
			}
			$tag = $inner['tag'];
			if ( 'TABLE' !== $tag && 'PRE' !== $tag ) {
				return false;
			}

			// Walk to the matching closer of that element.
			$level = 1;
			while ( $level > 0 ) {
				$step = self::advance_html_token( $check );
				if ( null === $step ) {
					break;
				}
				if ( '#tag' === $step['type'] && $step['tag'] === $tag ) {
					$level += $step['closer'] ? -1 : 1;
				}
			}
			if ( 0 !== $level ) {
				return false;
			}

			// ...and that closer must be followed directly by the wrapper's own closer.
			$outer = self::advance_html_token( $check );
			if ( null === $outer || '#tag' !== $outer['type'] || ! $outer['closer'] || 'DIV' !== $outer['tag'] ) {
				return false;
			}
			++$found;
		}

		return $found === $expected && null === $check->get_last_error();
	}

	/**
	 * Advance an HTML processor one token and describe the token it landed on.
	 *
	 * Reading the type, tag and closer flag in one place, after the advance, keeps
	 * every caller on a fresh read rather than a value remembered from before it.
	 *
	 * @param \WP_HTML_Processor $processor Processor to advance.
	 * @return array{type: string, tag: string, closer: bool}|null Null when no token remains.
	 */
	private static function advance_html_token( \WP_HTML_Processor $processor ): ?array {
		if ( ! $processor->next_token() ) {
			return null;
		}

		return array(
			'type'   => $processor->get_token_type() ?? '',
			'tag'    => $processor->get_tag() ?? '',
			'closer' => $processor->is_tag_closer(),
		);
	}

	/**
	 * Render TOC items with proper nesting.
	 *
	 * F-S23-05 — nesting follows a stack of open list levels, not a counter, and
	 * the base level is the first heading's, not an assumed H2. A deeper heading
	 * opens one sub-list inside the still-open item (however many levels it
	 * skips); a shallower one closes every sub-list it climbs out of; anything
	 * between a parent and the current level is a sibling. The counter version
	 * opened a stray `<ul>` directly in the root list when the first heading was an
	 * H3, left an item unclosed on every return to the top level, and printed a
	 * stray `</li>` for an empty list — markup from which screen readers announce
	 * the wrong depth. The caller prints the root `<ul>`.
	 *
	 * @param array $headings Array of heading data.
	 * @return void
	 */
	private function render_toc_items( array $headings ): void {
		// Levels of the lists currently open, root first; the last is the one items go into.
		$levels = array();
		$depth  = 0; // Number of open lists, i.e. count( $levels ).

		foreach ( $headings as $heading ) {
			$level = (int) $heading['level'];

			if ( 0 === $depth ) {
				$levels[] = $level;
				$depth    = 1;
			} else {
				// Climb out of every sub-list this heading is not deeper than the parent of.
				while ( $depth > 1 && $level <= $levels[ $depth - 2 ] ) {
					echo '</li></ul>';
					array_pop( $levels );
					--$depth;
				}

				if ( $level > $levels[ $depth - 1 ] ) {
					// Deeper: a sub-list inside the item still open above.
					echo '<ul>';
					$levels[] = $level;
					++$depth;
				} else {
					// Same depth (or between the parent and this list): a sibling.
					echo '</li>';
					$levels[ $depth - 1 ] = $level;
				}
			}

			// The trailing span is empty on purpose: dpma/toc fills it with the
			// translated ", read" suffix once the entry's section has been read
			// (the check beside it is CSS decoration), so without JavaScript or
			// without the reading tracker the link reads exactly as before.
			printf(
				'<li><a href="#%1$s" data-wp-context="%2$s" data-wp-class--active="state.isActive" data-wp-bind--aria-current="state.ariaCurrent" data-wp-class--is-read="state.isRead">%3$s<span class="screen-reader-text dpma-toc-read-label" data-wp-text="state.readText"></span></a>',
				esc_attr( $heading['id'] ),
				esc_attr( wp_json_encode( array( 'linkId' => $heading['id'] ) ) ),
				esc_html( $heading['text'] )
			);
		}

		if ( 0 === $depth ) {
			return;
		}

		// Close the last item, then every sub-list (and the item that holds it).
		echo '</li>';
		for ( ; $depth > 1; --$depth ) {
			echo '</ul></li>';
		}
	}

	/**
	 * Print the items of a table-of-contents list with proper nesting.
	 *
	 * OOS-PHP-14 — the public entry to the one nested renderer, so the docs portal
	 * shares the single-document template's list markup instead of a flat loop that
	 * drew every H3 as a sibling of its H2. Both surfaces now reach it through
	 * render_toc_chrome(), which prints the root `<ul>`.
	 *
	 * @param array $headings Heading data from the TOC builders: level, id, text.
	 * @return void
	 */
	public static function render_toc_list( array $headings ): void {
		self::get_instance()->render_toc_items( $headings );
	}

	/**
	 * Render document header.
	 *
	 * @param \WP_Post    $post          The document post.
	 * @param string|null $document_type Document type name.
	 * @param array       $meta          Document metadata.
	 * @param bool        $is_form       Whether document is a Form type (simplified display).
	 * @param array       $changelog     Document changelog entries.
	 * @return void
	 */
	private function render_header( \WP_Post $post, ?string $document_type, array $meta, bool $is_form = false, array $changelog = array() ): void {
		$visible_meta_fields = $this->get_visible_frontend_meta_fields();
		$show_reading_time   = in_array( 'reading_time', $visible_meta_fields, true );
		$show_view_count     = in_array( 'view_count', $visible_meta_fields, true );
		?>
		<header class="dpma-document-header dpma-document-header--single">
			
			<?php if ( $document_type ) : ?>
				<span class="dpma-document-type-badge dpma-document-type-badge--<?php echo esc_attr( sanitize_title( $document_type ) ); ?>">
					<?php echo esc_html( $document_type ); ?>
				</span>
			<?php endif; ?>
			
			<h1 class="dpma-document-title dpma-document-title--single"><?php echo esc_html( $post->post_title ); ?></h1>
			
			<?php if ( ! $is_form ) : ?>
				<?php
				$view_count   = $show_view_count ? View_Counter::get_view_count( $post->ID ) : 0;
				$view_label   = sprintf(
					/* translators: %s: formatted view count number */
					_n( '%s view', '%s views', $view_count, 'dantian-policy-management' ),
					number_format_i18n( $view_count )
				);
				$reading_time = $this->calculate_reading_time( $this->rendered_source_content( $post ) );
				?>
			<div class="dpma-document-meta">
				<?php if ( $show_reading_time ) : ?>
					<span class="dpma-document-reading-time">
						<?php dpma_icon( 'clock' ); ?>
						<span><?php echo esc_html( $reading_time ); ?></span>
					</span>
				<?php endif; ?>

				<?php if ( $show_view_count ) : ?>
					<span class="dpma-document-views">
						<?php dpma_icon( 'visibility' ); ?>
						<span><?php echo esc_html( $view_label ); ?></span>
					</span>
				<?php endif; ?>
				
				<?php
				// Values are pre-escaped inside get_bookmark_button_html().
				echo wp_kses( $this->get_bookmark_button_html( $post ), dpma_kses_allowed() );
				?>
			</div>
			<?php else : ?>
				<?php
				// Forms suppress the meta block entirely (no reading time, view
				// count, etc.), but the bookmark control is still useful for
				// quick re-access to frequently-used forms. Render it in a
				// compact form-only action row.
				$bookmark_html = $this->get_bookmark_button_html( $post );
				if ( '' !== $bookmark_html ) :
					?>
					<div class="dpma-document-form-actions">
						<?php
						// The plugin's allowlist, as for the non-form button: core's data-*
						// wildcard rejected the double-hyphen Interactivity directives on
						// older cores, which would strip the click handler (F14-08).
						echo wp_kses( $bookmark_html, dpma_kses_allowed() );
						?>
					</div>
					<?php
				endif;
				?>
			<?php endif; ?>
		</header>
		<?php
	}

	/**
	 * Build the bookmark toggle HTML, or an empty string for a visitor who is
	 * not logged in. All interpolations are escaped at construction time, and
	 * the caller still passes the result through wp_kses() with the plugin's
	 * allowlist.
	 *
	 * The button is the submit button of a real admin-post form
	 * (Saved_Items::post_toggle_bookmark()), so a reader without JavaScript can
	 * bookmark too; the dpma/bookmarks store prevents that submit and toggles
	 * over AJAX instead. On the redirect back from a form post the outcome is
	 * rendered as a status notice beside the button.
	 *
	 * Used in two places:
	 *  - Inside the `.dpma-document-meta` block for non-form documents (next to
	 *    reading time and view count).
	 *  - Inside a dedicated `.dpma-document-form-actions` block for form
	 *    documents, which suppress the meta block entirely.
	 *
	 * @param \WP_Post $post Document post.
	 * @return string Escaped HTML or empty string.
	 */
	private function get_bookmark_button_html( \WP_Post $post ): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}

		$is_bookmarked = Saved_Items::instance()->is_bookmarked( get_current_user_id(), $post->ID );

		$add_label      = __( 'Add bookmark', 'dantian-policy-management' );
		$remove_label   = __( 'Remove bookmark', 'dantian-policy-management' );
		$bookmark_label = $is_bookmarked ? $remove_label : $add_label;
		$state_attr     = $is_bookmarked ? 'true' : 'false';

		// Interactivity API toggle (dpma/bookmarks). Both translated labels +
		// toast strings are precomputed into context (no in-JS i18n); the
		// button derives aria-label/title/disabled declaratively from the
		// `bookmarked` boolean. Both star glyphs are printed as inline SVG and
		// frontend.css shows the one that matches the bound `data-bookmarked`
		// attribute, so the toggle needs no icon font and no class directive. The
		// fetch + toast stay imperative in the action.
		$bookmark_context = wp_json_encode(
			array(
				'bookmarked'   => $is_bookmarked,
				'busy'         => false,
				'postId'       => (int) $post->ID,
				'addLabel'     => $add_label,
				'removeLabel'  => $remove_label,
				'addedToast'   => __( 'Bookmark added', 'dantian-policy-management' ),
				'removedToast' => __( 'Bookmark removed', 'dantian-policy-management' ),
			)
		);

		$button = sprintf(
			'<button type="submit" class="dpma-bookmark-toggle" data-post-id="%1$s" data-bookmarked="%2$s" title="%3$s" aria-label="%3$s" data-wp-interactive="dpma/bookmarks" data-wp-context="%6$s" data-wp-on--click="actions.toggle" data-wp-bind--aria-label="state.label" data-wp-bind--title="state.label" data-wp-bind--aria-disabled="context.busy" data-wp-bind--data-bookmarked="context.bookmarked">%4$s%5$s</button>',
			esc_attr( (string) $post->ID ),
			esc_attr( $state_attr ),
			esc_attr( $bookmark_label ),
			dpma_icon_svg( 'star-empty' ),
			dpma_icon_svg( 'star-filled' ),
			esc_attr( $bookmark_context )
		);

		// The no-JS outcome notice: the code is allowlisted and the message is
		// queued server-side, never read from the URL.
		$returned = Saved_Items::returned_result( (int) $post->ID );
		$notice   = null === $returned
			? ''
			: sprintf(
				'<span class="dpma-bookmark-notice dpma-bookmark-notice--%1$s" role="status">%2$s</span>',
				esc_attr( $returned['code'] ),
				esc_html( $returned['message'] )
			);

		// The nonce is the one the AJAX path verifies (`dpma_frontend`, field
		// `nonce`), built as a plain input rather than with wp_nonce_field(),
		// whose fixed `id="nonce"` could repeat another widget's on the page.
		return sprintf(
			'<form class="dpma-bookmark-form" id="%1$s" method="post" action="%2$s"><input type="hidden" name="action" value="dpma_toggle_bookmark"><input type="hidden" name="document_id" value="%3$s"><input type="hidden" name="nonce" value="%4$s">%5$s%6$s%7$s</form>',
			esc_attr( Saved_Items::anchor_id( (int) $post->ID ) ),
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( (string) $post->ID ),
			esc_attr( wp_create_nonce( 'dpma_frontend' ) ),
			wp_referer_field( false ),
			$button,
			$notice
		);
	}

	/**
	 * Render the preview-mode banner.
	 *
	 * @param \WP_Post $post The document post.
	 * @return void
	 */
	private function render_preview_banner( \WP_Post $post ): void {
		$pending     = $this->preview_pending;
		// The one translated change-type label (version history, changelog) — never the raw slug.
		$type_label  = self::version_type_badge( (string) ( $pending['type'] ?? 'patch' ) )['label'];
		$is_major    = ( $pending['type'] ?? '' ) === 'major';
		// F6-04 — `dpma_ack_required` is the key the plugin actually writes and
		// reads everywhere (registration, save/sync, list columns, header badge).
		// `dpma_acknowledgement_required` is written NOWHERE, so this was
		// permanently false and the `$is_major && $ack_enabled` branch below —
		// "this major version change will require all users to re-acknowledge" —
		// was dead. An approver previewing a major version was never told that
		// approving it invalidates every existing acknowledgement, which is the
		// single most consequential side effect in the product.
		$ack_enabled = (bool) get_post_meta( $post->ID, 'dpma_ack_required', true );
		?>
		<div class="dpma-preview-banner" role="status">
			<div class="dpma-preview-banner__inner">
				<strong><?php esc_html_e( 'Preview Mode', 'dantian-policy-management' ); ?></strong>
				<p>
					<?php
					printf(
						/* translators: 1: version number, 2: change type */
						esc_html__( 'Showing how this document will appear after Version %1$s (%2$s) is approved.', 'dantian-policy-management' ),
						esc_html( $pending['version'] ?? '' ),
						esc_html( $type_label )
					);
					?>
				</p>
				<?php if ( $is_major && $ack_enabled ) : ?>
					<p class="dpma-preview-banner__reack">
						<?php esc_html_e( 'This major version change will require all users to re-acknowledge this document.', 'dantian-policy-management' ); ?>
					</p>
				<?php endif; ?>
				<?php
				// F-S23-01 — no acknowledgement is offered on a preview: what it would
				// record is the live version, which is not the body shown here.
				if ( $ack_enabled ) :
					?>
					<p class="dpma-preview-banner__ack">
						<?php esc_html_e( 'Acknowledgement is not available in preview.', 'dantian-policy-management' ); ?>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render version info block.
	 *
	 * @param array $meta Document metadata.
	 * @return void
	 */
	private function render_version_info( array $meta ): void {
		$visible_meta_fields = $this->get_visible_frontend_meta_fields();
		$show_status         = in_array( 'document_status', $visible_meta_fields, true );
		$show_version        = in_array( 'version', $visible_meta_fields, true );
		$show_modified_date  = in_array( 'modified_date', $visible_meta_fields, true );
		$show_effective      = in_array( 'effective_from', $visible_meta_fields, true );
		$show_last_reviewed  = in_array( 'last_reviewed', $visible_meta_fields, true );
		$show_review_cycle   = in_array( 'review_cycle', $visible_meta_fields, true );
		$show_next_review    = in_array( 'next_review', $visible_meta_fields, true );
		$show_owner          = in_array( 'owner', $visible_meta_fields, true );
		$show_frameworks     = in_array( 'regulatory_frameworks', $visible_meta_fields, true );

		$has_status_row = $show_status && ! empty( $meta['document_status'] ) && $meta['document_status'] !== 'active';
		$has_data_row   = ( $show_version && ! empty( $meta['version'] ) )
			|| ( $show_modified_date && ! empty( $meta['modified_date'] ) )
			|| ( $show_effective && ! empty( $meta['effective_from'] ) )
			|| ( $show_last_reviewed && ! empty( $meta['last_reviewed'] ) )
			|| ( $show_review_cycle && ! empty( $meta['review_cycle'] ) )
			|| ( $show_next_review && ! empty( $meta['next_review'] ) )
			|| ( $show_owner && ! empty( $meta['owner'] ) )
			|| ( $show_frameworks && ! empty( $meta['regulatory_frameworks'] ) );

		if ( ! $has_status_row && ! $has_data_row ) {
			return;
		}

		$status_labels  = array(
			'active'     => __( 'Active', 'dantian-policy-management' ),
			'superseded' => __( 'Superseded', 'dantian-policy-management' ),
			'archived'   => __( 'Archived', 'dantian-policy-management' ),
		);
		$status_classes = array(
			'active'     => 'dpma-status-active',
			'superseded' => 'dpma-status-superseded',
			'archived'   => 'dpma-status-archived',
		);
		?>
		<div class="dpma-version-info">
			<?php if ( $show_status && ! empty( $meta['document_status'] ) && $meta['document_status'] !== 'active' ) : ?>
				<div class="dpma-version-info-row dpma-status-banner <?php echo esc_attr( $status_classes[ $meta['document_status'] ] ?? '' ); ?>">
					<div class="dpma-version-info-label"><?php esc_html_e( 'Status', 'dantian-policy-management' ); ?></div>
					<div class="dpma-version-info-value">
						<span class="dpma-status-badge"><?php echo esc_html( $status_labels[ $meta['document_status'] ] ?? $meta['document_status'] ); ?></span>
						<?php if ( $meta['document_status'] === 'superseded' && ! empty( $meta['superseded_by'] ) ) : ?>
							<?php
							// F14-07 — name the replacement only when this viewer may open
							// it. A draft, private or audience-restricted replacement would
							// otherwise leak its title (and a dead link); the status badge
							// above still tells the reader the document is superseded.
							$replacement = get_post( $meta['superseded_by'] );
							$can_link    = $replacement
								&& 'publish' === $replacement->post_status
								&& Visibility::instance()->user_can_view( (int) $replacement->ID );
							?>
							<?php if ( $can_link ) : ?>
								<span class="dpma-superseded-link">
									→ <a href="<?php echo esc_url( get_permalink( $replacement->ID ) ); ?>"><?php echo esc_html( $replacement->post_title ); ?></a>
								</span>
							<?php endif; ?>
						<?php endif; ?>
					</div>
				</div>
			<?php endif; ?>

			<?php if ( $show_version && ! empty( $meta['version'] ) ) : ?>
				<div class="dpma-version-info-row">
					<div class="dpma-version-info-label"><?php esc_html_e( 'Version', 'dantian-policy-management' ); ?></div>
					<div class="dpma-version-info-value"><?php echo esc_html( $meta['version'] ); ?></div>
				</div>
			<?php endif; ?>

			<?php if ( $show_modified_date && ! empty( $meta['modified_date'] ) ) : ?>
				<div class="dpma-version-info-row">
					<div class="dpma-version-info-label"><?php esc_html_e( 'Last Version Update', 'dantian-policy-management' ); ?></div>
					<div class="dpma-version-info-value"><?php echo esc_html( $meta['modified_date'] ); ?></div>
				</div>
			<?php endif; ?>

			<?php if ( $show_effective && ! empty( $meta['effective_from'] ) ) : ?>
				<div class="dpma-version-info-row">
					<div class="dpma-version-info-label"><?php esc_html_e( 'Effective From', 'dantian-policy-management' ); ?></div>
					<div class="dpma-version-info-value"><?php echo esc_html( $meta['effective_from'] ); ?></div>
				</div>
			<?php endif; ?>
			
			<?php if ( $show_last_reviewed && ! empty( $meta['last_reviewed'] ) ) : ?>
				<div class="dpma-version-info-row">
					<div class="dpma-version-info-label"><?php esc_html_e( 'Last Reviewed', 'dantian-policy-management' ); ?></div>
					<div class="dpma-version-info-value"><?php echo esc_html( $meta['last_reviewed'] ); ?></div>
				</div>
			<?php endif; ?>
			
			<?php if ( $show_review_cycle && ! empty( $meta['review_cycle'] ) ) : ?>
				<div class="dpma-version-info-row">
					<div class="dpma-version-info-label"><?php esc_html_e( 'Review Cycle', 'dantian-policy-management' ); ?></div>
					<div class="dpma-version-info-value"><?php echo esc_html( $meta['review_cycle'] ); ?></div>
				</div>
			<?php endif; ?>
			
			<?php if ( $show_next_review && ! empty( $meta['next_review'] ) ) : ?>
				<div class="dpma-version-info-row">
					<div class="dpma-version-info-label"><?php esc_html_e( 'Next Review Due', 'dantian-policy-management' ); ?></div>
					<div class="dpma-version-info-value"><?php echo esc_html( $meta['next_review'] ); ?></div>
				</div>
			<?php endif; ?>

			<?php if ( $show_owner && ! empty( $meta['owner'] ) ) : ?>
				<div class="dpma-version-info-row">
					<div class="dpma-version-info-label"><?php esc_html_e( 'Owner', 'dantian-policy-management' ); ?></div>
					<div class="dpma-version-info-value"><?php echo esc_html( $meta['owner'] ); ?></div>
				</div>
			<?php endif; ?>

			<?php if ( $show_frameworks && ! empty( $meta['regulatory_frameworks'] ) ) : ?>
				<div class="dpma-version-info-row">
					<div class="dpma-version-info-label"><?php esc_html_e( 'Regulatory Frameworks', 'dantian-policy-management' ); ?></div>
					<div class="dpma-version-info-value"><?php echo esc_html( $meta['regulatory_frameworks'] ); ?></div>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the PDF download button in the sidebar footer.
	 *
	 * While the viewer owes an acknowledgement the button is a secondary (outline)
	 * action so it does not outrank the obligation; otherwise it stays the filled one.
	 *
	 * @param \WP_Post $post     The document post.
	 * @param bool     $ack_owed Whether the viewer still owes an acknowledgement here.
	 * @return void
	 */
	private function render_sidebar_pdf_button( \WP_Post $post, bool $ack_owed = false ): void {
		// Only whether to offer the link is decided here: is_installed() reads the
		// filesystem, where is_available() would load the vendor tree on every view.
		$pdf_manager = PDF_Manager::instance();
		if ( ! $pdf_manager->is_installed() ) {
			return;
		}

		if ( self::is_form_type( $post->ID ) ) {
			return;
		}

		$pdf_url   = $pdf_manager->get_document_pdf_url( $post->ID );
		$pdf_class = $ack_owed ? 'dpma-pdf-download dpma-pdf-download--secondary' : 'dpma-pdf-download';

		// F6-05 — this aria-label is the ONLY accessible name a screen reader
		// gets for this control, so an English literal gave every non-English
		// site an English-only label. Built here rather than inline so the
		// attribute value carries no stray whitespace, and with a placeholder
		// rather than concatenation so the title can be positioned per locale.
		$pdf_aria_label = sprintf(
			/* translators: %s: document title */
			__( 'Download PDF of "%s"', 'dantian-policy-management' ),
			$post->post_title
		);
		?>
		<div class="dpma-document-sidebar-footer">
			<a href="<?php echo esc_url( $pdf_url ); ?>"
				class="<?php echo esc_attr( $pdf_class ); ?>"
				target="_blank"
				<?php // F-5 — crawlers are not to follow the download: each visit renders a PDF. ?>
				rel="nofollow noopener noreferrer"
				aria-label="<?php echo esc_attr( $pdf_aria_label ); ?>">
				<?php dpma_icon( 'pdf' ); ?>
				<?php esc_html_e( 'Download PDF', 'dantian-policy-management' ); ?>
			</a>
		</div>
		<?php
	}

	/**
	 * Map a version-history change type to its badge CSS class and reader-facing label.
	 *
	 * Major, minor and patch each get their own label; a restore ('rollback') is shown
	 * as "Restored" (reusing the patch badge style). Any unrecognised type falls back
	 * to minor.
	 *
	 * @param string $type Change type: 'major', 'minor', 'patch', 'rollback' or other.
	 * @return array{class: string, label: string} Badge CSS class and translated label.
	 */
	public static function version_type_badge( string $type ): array {
		switch ( $type ) {
			case 'major':
				return array(
					'class' => 'dpma-badge-major',
					'label' => __( 'Major', 'dantian-policy-management' ),
				);
			case 'patch':
				return array(
					'class' => 'dpma-badge-patch',
					'label' => __( 'Patch', 'dantian-policy-management' ),
				);
			case 'rollback':
				return array(
					'class' => 'dpma-badge-patch',
					'label' => __( 'Restored', 'dantian-policy-management' ),
				);
			default:
				return array(
					'class' => 'dpma-badge-minor',
					'label' => __( 'Minor', 'dantian-policy-management' ),
				);
		}
	}

	/**
	 * Whether this viewer may see changelog descriptions and staff names.
	 *
	 * One gate, the `dpma_changelog_desc_visibility` option (default
	 * STAFF_DETAILS_VISIBILITY_DEFAULT), for everything that describes people or
	 * their reasoning: the entry description, the author and approver names, and
	 * the document owner's name. Before F14-12 only the description was gated, so
	 * with no saved configuration the names of staff were published to logged-out
	 * visitors. An unrecognised value fails closed.
	 *
	 * Public and static because the document page is not the only renderer: the
	 * PDF export (PDF_Manager) builds the same metadata for a download that may be
	 * anonymous, and must apply the same gate (SP-22).
	 *
	 * The `editors` level means the people who may author documents, asked through
	 * Visibility::current_user_can_author() (the document type's `edit_posts`
	 * primitive), which a custom author role holds too (F-S23-03).
	 *
	 * @return bool
	 */
	public static function viewer_may_see_staff_details(): bool {
		$visibility = get_option( 'dpma_changelog_desc_visibility', self::STAFF_DETAILS_VISIBILITY_DEFAULT );

		return 'all' === $visibility
			|| ( 'logged_in' === $visibility && is_user_logged_in() )
			|| ( 'editors' === $visibility && Visibility::current_user_can_author() );
	}

	/**
	 * Render changelog section.
	 *
	 * @param array $changelog Array of changelog entries.
	 * @return void
	 */
	private function render_changelog( array $changelog ): void {
		if ( empty( $changelog ) ) {
			return;
		}
		$details_visible = self::viewer_may_see_staff_details();

		// Author and approver names are printed only to viewers who may see staff details,
		// so for everyone else they are never looked up. For those who may, every user the
		// entries name is loaded in one query before the loop instead of one per entry.
		if ( $details_visible ) {
			$named_user_ids = array();
			foreach ( $changelog as $entry ) {
				if ( empty( $entry['author_name'] ) && ! empty( $entry['author'] ) && is_numeric( $entry['author'] ) ) {
					$named_user_ids[] = (int) $entry['author'];
				}
				if ( ! empty( $entry['approved_by'] ) && is_numeric( $entry['approved_by'] ) ) {
					$named_user_ids[] = (int) $entry['approved_by'];
				}
			}
			$named_user_ids = array_values( array_unique( array_filter( $named_user_ids, static fn ( int $id ): bool => $id > 0 ) ) );
			if ( $named_user_ids ) {
				cache_users( $named_user_ids );
			}
		}
		?>
		<section class="dpma-version-history" aria-labelledby="dpma-version-history-title">
			<h2 class="dpma-version-history-title" id="dpma-version-history-title">
				<?php esc_html_e( 'Version History', 'dantian-policy-management' ); ?>
			</h2>
			<div class="dpma-version-history-list">
				<?php
				foreach ( $changelog as $entry ) :
					$is_preview_entry = ! empty( $entry['preview'] );
					$entry_class      = 'dpma-version-entry';
					if ( $is_preview_entry ) {
						$entry_class .= ' dpma-version-entry--preview';
					}
					?>
					<div class="<?php echo esc_attr( $entry_class ); ?>">
						<div class="dpma-version-entry-header">
							<span class="dpma-version-number">
								<?php
								if ( $is_preview_entry ) {
									printf(
										/* translators: %s: version number */
										esc_html__( 'Version %s (Pending)', 'dantian-policy-management' ),
										esc_html( $entry['version'] ?? '1.0' )
									);
								} else {
									printf(
										/* translators: %s: document version number */
										esc_html__( 'Version %s', 'dantian-policy-management' ),
										esc_html( $entry['version'] ?? '1.0' )
									);
								}
								?>
							</span>
							<?php
							$type_badge = self::version_type_badge( (string) ( $entry['type'] ?? 'minor' ) );
							?>
							<span class="dpma-version-type dpma-badge <?php echo esc_attr( $type_badge['class'] ); ?>">
								<?php echo esc_html( $type_badge['label'] ); ?>
							</span>
							<?php
							$entry_ts = $this->changelog_entry_timestamp( (string) ( $entry['date'] ?? '' ) );
							if ( $entry_ts > 0 ) :
								?>
								<span class="dpma-version-date">
									<?php echo esc_html( wp_date( get_option( 'date_format' ), $entry_ts ) ); ?>
								</span>
							<?php endif; ?>
						</div>
						
						<?php
						// F-S39-07 — a system-written entry in the reader's language.
						$entry_description = Versioning::entry_description( (array) $entry );
						$show_description  = ! empty( $entry_description ) && $details_visible;
						?>
						<?php if ( $show_description ) : ?>
							<div class="dpma-version-summary">
								<?php echo esc_html( $entry_description ); ?>
							</div>
						<?php endif; ?>
						
						<div class="dpma-version-meta">
							<?php
							// Get author name - check author_name first, then resolve from author ID
							$author_name = '';
							// Not printed to a viewer without staff-detail access, so nothing is resolved for them.
							if ( $details_visible ) {
								if ( ! empty( $entry['author_name'] ) ) {
									$author_name = $entry['author_name'];
								} elseif ( ! empty( $entry['author'] ) ) {
									$author_id = is_numeric( $entry['author'] ) ? (int) $entry['author'] : 0;
									if ( $author_id > 0 ) {
										$user = get_userdata( $author_id );
										if ( $user ) {
											$author_name = $user->display_name;
										}
									}
								}
							}

							if ( $author_name && $details_visible ) :
								?>
								<span class="dpma-version-author">
									<?php
									printf(
										/* translators: %s: document author display name */
										esc_html__( 'Author: %s', 'dantian-policy-management' ),
										esc_html( $author_name )
									);
									?>
								</span>
							<?php endif; ?>
							
							<?php
							// The approver is a user ID.
							$approved_by = '';
							if ( $details_visible && ! empty( $entry['approved_by'] ) && is_numeric( $entry['approved_by'] ) ) {
								$approved_user = get_userdata( (int) $entry['approved_by'] );
								if ( $approved_user ) {
									$approved_by = $approved_user->display_name;
								}
							}
							// F-S44-04 — approved from the emailed link with no
							// approver to name: the channel, never a name.
							// D0079 — a self-approval shows beside the name.
							$approved_channel = $details_visible ? Meta_Fields::decision_channel_label( (array) $entry ) : '';

							if ( $approved_by && $details_visible ) :
								?>
								<span class="dpma-version-approved">
									<?php
									printf(
										/* translators: %s: name of the person who approved the version */
										esc_html__( 'Approved by: %s', 'dantian-policy-management' ),
										esc_html( $approved_by )
									);
									?>
								</span>
							<?php endif; ?>
							<?php if ( '' !== $approved_channel ) : ?>
								<span class="dpma-version-approved"><?php echo esc_html( $approved_channel ); ?></span>
							<?php endif; ?>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		</section>
		<?php
	}

	/**
	 * Render related documents section.
	 *
	 * @param int $post_id The post ID.
	 * @return void
	 */
	private function render_related_documents( int $post_id ): void {
		// One read path for the page and the PDF: published, in the editor's
		// order, filtered to what this viewer may see.
		$related_posts = Related_Documents::visible_posts( $post_id );
		if ( array() === $related_posts ) {
			return;
		}
		?>
		<section class="dpma-related-documents" aria-labelledby="dpma-related-title">
			<h2 class="dpma-related-documents-title" id="dpma-related-title"><?php esc_html_e( 'Related Documents', 'dantian-policy-management' ); ?></h2>
			<ul class="dpma-related-documents-list">
				<?php foreach ( $related_posts as $related_post ) : ?>
					<li>
						<a href="<?php echo esc_url( get_permalink( $related_post ) ); ?>">
							<?php dpma_icon( 'media-document' ); ?>
							<?php echo esc_html( $related_post->post_title ); ?>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	/**
	 * Render FAQs linked to this document via _dpma_faq_source_document_id.
	 *
	 * @param int $post_id The document post ID.
	 */
	private function render_related_faqs( int $post_id ): void {
		$faq_cpt = Content_Keys::faq();

		$faqs = get_posts(
			array(
				'post_type'      => $faq_cpt,
				'dpma_apply_visibility' => true, // Viewer listing: SQL pre-filter; the per-item check below stays the backstop.
				'suppress_filters' => false,
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				// Every row matched holds the same value, so the old meta_value_num
				// ordering was title order in effect; it is now stated as such.
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- meta_key is indexed and holds one row per FAQ; the NUMERIC value match is unindexed but runs only over that keyed set; 20 rows, no_found_rows.
					array(
						'key'   => '_dpma_faq_source_document_id',
						'value' => (string) $post_id,
						'type'  => 'NUMERIC',
					),
				),
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);

		if ( empty( $faqs ) ) {
			return;
		}

		// Filter by visibility, and drop password-locked FAQs: the list shows
		// an excerpt of each answer, which a locked FAQ may not give this viewer
		// (C-05). Content_Gate::may_render_body() is both checks in one.
		$faqs = array_filter(
			$faqs,
			static function ( $faq ) {
				return Content_Gate::may_render_body( $faq );
			}
		);

		if ( empty( $faqs ) ) {
			return;
		}
		?>
		<section class="dpma-related-faqs" aria-labelledby="dpma-related-faqs-title">
			<h2 class="dpma-related-faqs-title" id="dpma-related-faqs-title">
				<?php esc_html_e( 'Related FAQs', 'dantian-policy-management' ); ?>
			</h2>
			<dl class="dpma-related-faqs-list">
				<?php foreach ( $faqs as $faq ) : ?>
					<div class="dpma-related-faq-item">
						<dt>
							<a href="<?php echo esc_url( get_permalink( $faq ) ); ?>">
								<?php dpma_icon( 'editor-help' ); ?>
								<?php echo esc_html( $faq->post_title ); ?>
							</a>
						</dt>
						<dd><?php echo esc_html( Content_Gate::excerpt_text( $faq, 20 ) ); ?></dd>
					</div>
				<?php endforeach; ?>
			</dl>
		</section>
		<?php
	}

	/**
	 * Render audience-filtered search box (AJAX-powered).
	 *
	 * @return void
	 */
	private function render_search_box(): void {
		// The form below is wired by dpma-search, which the entry module loads by
		// import(); enqueuing it here has WordPress preload it on this page only.
		Plugin::enqueue_module( 'dpma-search' );

		// PRIV-31 — say, before the visitor types, that Free records their searches.
		$pre_submit = Search_Notice::resolve( 'dpma-doc-search' );
		?>
		<div class="dpma-document-search dpma-search" role="search">
			<form class="dpma-search-form" action="" method="get">
				<label for="dpma-doc-search" class="screen-reader-text">
					<?php esc_html_e( 'Search all documents', 'dantian-policy-management' ); ?>
				</label>
				<div class="dpma-search-input-wrapper">
					<input
						type="search"
						id="dpma-doc-search"
						name="dpma_search"
						value="<?php echo esc_attr( Search_Results::query() ); ?>"
						class="dpma-search-input"
						placeholder="<?php esc_attr_e( 'Search all documents...', 'dantian-policy-management' ); ?>"
						autocomplete="off"
						aria-describedby="<?php echo esc_attr( Search_Notice::describedby( 'dpma-doc-search-hint', $pre_submit ) ); ?>"
					/>
					<button type="submit" class="dpma-search-button" aria-label="<?php esc_attr_e( 'Search', 'dantian-policy-management' ); ?>">
						<svg width="20" height="20" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
							<path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/>
						</svg>
					</button>
				</div>
			<?php Search_Results::render_query_fields(); ?>
			<?php Search_Notice::render( $pre_submit, 'document', 'dpma-doc-search' ); ?></form>
			<p id="dpma-doc-search-hint" class="screen-reader-text">
				<?php esc_html_e( 'Type to search. Results will appear below.', 'dantian-policy-management' ); ?>
			</p>
			<?php Search_Results::render(); ?>
		</div>
		<?php
	}

	/**
	 * Get document type name.
	 *
	 * @param int $post_id The post ID.
	 * @return string|null Document type name or null.
	 */
	private function get_document_type( int $post_id ): ?string {
		$type_terms = self::document_type_terms( $post_id );

		return array() === $type_terms ? null : $type_terms[0]->name;
	}

	/**
	 * Whether a document is of the Form type — any of its document types has
	 * the seeded Form slug (F-S18-02).
	 *
	 * The one Form test: the template's simplified Form display and edit
	 * suggestions both ask it. Keyed on the term slug, not the display name,
	 * which is translated ("Formulaire") and may be renamed.
	 *
	 * @param int $post_id The post ID.
	 * @return bool
	 */
	public static function is_form_type( int $post_id ): bool {
		foreach ( self::document_type_terms( $post_id ) as $term ) {
			if ( self::FORM_TYPE_SLUG === (string) ( $term->slug ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A document's document-type terms, from the first type taxonomy that has
	 * any for it.
	 *
	 * @param int $post_id The post ID.
	 * @return array<int,object> Terms (WP_Term), or an empty array.
	 */
	private static function document_type_terms( int $post_id ): array {
		// Only the configured key is read: the legacy bare names are never
		// registered once the defaults are prefixed.
		$type_terms = get_the_terms( $post_id, Content_Keys::document_type() );

		if ( ! is_wp_error( $type_terms ) && ! empty( $type_terms ) ) {
			return array_values( (array) $type_terms );
		}

		return array();
	}

	/**
	 * Get document metadata.
	 *
	 * @param int        $post_id   The post ID.
	 * @param array|null $changelog Sorted changelog the caller already holds; read from post meta when null.
	 * @return array Document metadata.
	 */
	private function get_document_meta( int $post_id, ?array $changelog = null ): array {
		$meta = array(
			'version'         => get_post_meta( $post_id, 'dpma_current_version', true ),
			'modified_date'   => '',
			'last_reviewed'   => '',
			'review_cycle'    => '',
			'next_review'     => '',
			'owner'           => '',
			'effective_from'  => '',
			'document_status' => get_post_meta( $post_id, 'dpma_document_status', true ) ?: 'active',
			'superseded_by'   => 0,
		);

		// Last version update date (computed from changelog).
		$post = get_post( $post_id );
		if ( $post ) {
			$changelog             = $changelog ?? $this->get_changelog( $post_id );
			$meta['modified_date'] = $this->get_last_version_update_date( $post, $changelog );
		}

		// Last reviewed: the most recent owner review sign-off (F14-05). The
		// attestation timestamp is a UTC column, so it is converted to the site's
		// calendar day rather than printed as stored.
		$latest_review = Owner_Attestation::get_latest_attestation( $post_id );
		if ( null !== $latest_review ) {
			$meta['last_reviewed'] = Clock::format_utc_for_site( $latest_review['attested_at'], (string) get_option( 'date_format' ) );
		}

		// Effective from date
		$effective_from = get_post_meta( $post_id, 'dpma_effective_from', true );
		if ( $effective_from ) {
			$meta['effective_from'] = dpma_format_stored_date( $effective_from );
		}

		// Superseded by document
		if ( $meta['document_status'] === 'superseded' ) {
			$meta['superseded_by'] = get_post_meta( $post_id, 'dpma_superseded_by', true );
		}

		// Review cycle (stored as days)
		$review_cycle = get_post_meta( $post_id, 'dpma_review_cycle', true );
		if ( $review_cycle ) {
			$days = absint( $review_cycle );
			if ( $days <= 90 ) {
				$meta['review_cycle'] = __( 'Quarterly', 'dantian-policy-management' );
			} elseif ( $days <= 180 ) {
				$meta['review_cycle'] = __( 'Bi-Annual', 'dantian-policy-management' );
			} elseif ( $days <= 365 ) {
				$meta['review_cycle'] = __( 'Annual', 'dantian-policy-management' );
			} elseif ( $days <= 730 ) {
				$meta['review_cycle'] = __( 'Biennial', 'dantian-policy-management' );
			} elseif ( $days <= 1095 ) {
				$meta['review_cycle'] = __( 'Triennial', 'dantian-policy-management' );
			} else {
				/* translators: %d: number of days in the document review cycle */
				$meta['review_cycle'] = sprintf( __( 'Every %d days', 'dantian-policy-management' ), $days );
			}
		}

		// Next review date
		$next_review = get_post_meta( $post_id, 'dpma_next_review_date', true );
		if ( $next_review ) {
			$meta['next_review'] = dpma_format_stored_date( $next_review, 'F Y' );
		}

		// Document owner (slug from owner roles)
		$owner_slug = get_post_meta( $post_id, 'dpma_document_owner', true );
		if ( $owner_slug ) {
			// Get the human-readable label from owner roles option
			$owner_roles   = get_option( 'dpma_document_owner_roles', array() );
			$owner_label   = isset( $owner_roles[ $owner_slug ] ) ? $owner_roles[ $owner_slug ] : $owner_slug;
			$meta['owner'] = $owner_label;

			$assignments   = get_option( 'dpma_document_owner_assignments', array() );
			$owner_user_id = isset( $assignments[ $owner_slug ] ) ? absint( $assignments[ $owner_slug ] ) : 0;
			if ( $owner_user_id ) {
				$owner_user = self::viewer_may_see_staff_details() ? get_userdata( $owner_user_id ) : false;
				if ( $owner_user ) {
					$meta['owner'] = sprintf( '%s (%s)', $owner_user->display_name, $owner_label );
				}
			}
		}

		// Regulatory frameworks (taxonomy terms).
		$meta['regulatory_frameworks'] = '';
		if ( get_option( 'dpma_enable_regulatory_frameworks', false ) ) {
			$framework_tax = Content_Keys::regulatory_framework();
			if ( taxonomy_exists( $framework_tax ) ) {
				$terms = get_the_terms( $post_id, $framework_tax );
				if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
					$labels = array();
					foreach ( $terms as $term ) {
						$labels[] = $term->name;
					}
					$meta['regulatory_frameworks'] = implode( ', ', $labels );
				}
			}
		}

		return $meta;
	}

	/**
	 * Resolve a changelog entry's stored date to a Unix timestamp.
	 *
	 * The field holds two shapes. Most writers store `wp_date( 'Y-m-d' )`, a day
	 * on the SITE's calendar; reading that through strtotime() takes it as
	 * midnight UTC, so wp_date() then shows the previous day on any site west of
	 * UTC (F14-04). A full `Y-m-d H:i:s` value is a UTC instant and is converted,
	 * not re-read as site-local. Anything else (a migrated free-text date) is read
	 * in the site zone, the same place a person typed it.
	 *
	 * @param string $date Stored changelog date.
	 * @return int Unix timestamp, or 0 when the value is empty or unparseable.
	 */
	private function changelog_entry_timestamp( string $date ): int {
		$date = trim( $date );
		if ( '' === $date ) {
			return 0;
		}

		if ( 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return Clock::local_wall_time_ts( $date . ' 00:00:00' );
		}

		$utc = Clock::parse_utc( $date );
		if ( null !== $utc ) {
			return $utc->getTimestamp();
		}

		return Clock::local_wall_time_ts( $date );
	}

	/**
	 * Get the display date for the last version update.
	 *
	 * Uses the current version entry in changelog when available.
	 * Falls back to the latest changelog date, then to post modified date.
	 *
	 * @param \WP_Post $post      The document post.
	 * @param array    $changelog  Changelog entries.
	 * @return string
	 */
	private function get_last_version_update_date( \WP_Post $post, array $changelog ): string {
		$current_version = (string) get_post_meta( $post->ID, 'dpma_current_version', true );
		$latest_ts       = 0;

		if ( ! empty( $current_version ) ) {
			foreach ( $changelog as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}

				if ( (string) ( $entry['version'] ?? '' ) !== $current_version ) {
					continue;
				}

				$timestamp = $this->changelog_entry_timestamp( (string) ( $entry['date'] ?? '' ) );
				if ( $timestamp > $latest_ts ) {
					$latest_ts = $timestamp;
				}
			}
		}

		if ( 0 === $latest_ts ) {
			foreach ( $changelog as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}

				$timestamp = $this->changelog_entry_timestamp( (string) ( $entry['date'] ?? '' ) );
				if ( $timestamp > $latest_ts ) {
					$latest_ts = $timestamp;
				}
			}
		}

		if ( $latest_ts > 0 ) {
			return wp_date( get_option( 'date_format' ), $latest_ts );
		}

		return get_the_modified_date( get_option( 'date_format' ), $post );
	}

	/**
	 * Every frontend metadata field key, less the ones a global switch has turned off.
	 *
	 * The one list both resolvers (get_visible_frontend_meta_fields() for the
	 * document page, get_fields_for_context() for the docs portal) filter by role
	 * and context. F-S23-02 — the Show View Counts setting is applied here, so a
	 * renderer reading either list cannot print a view count the setting hides; it
	 * used to be honoured by the single-document header alone.
	 *
	 * @return string[]
	 */
	private function frontend_meta_field_keys(): array {
		$keys = array(
			'modified_date',
			'reading_time',
			'view_count',
			'owner',
			'document_status',
			'version',
			'effective_from',
			'last_reviewed',
			'review_cycle',
			'next_review',
			'regulatory_frameworks',
			'version_history',
			'related_documents',
		);

		if ( ! get_option( 'dpma_show_view_counts', true ) ) {
			$keys = array_values( array_diff( $keys, array( 'view_count' ) ) );
		}

		return $keys;
	}

	/**
	 * Get the list of frontend metadata fields visible to the current user.
	 *
	 * Reads the new associative config format. Each field has a 'roles' array
	 * which can contain 'all' (everyone incl. logged-out), specific role slugs,
	 * or be empty (hidden from all).
	 *
	 * @return string[]
	 */
	private function get_visible_frontend_meta_fields(): array {
		$all_field_keys = $this->frontend_meta_field_keys();

		$stored = get_option( 'dpma_frontend_document_meta_fields', null );

		// No value stored — defaults (all fields visible to all).
		if ( null === $stored || ! is_array( $stored ) ) {
			return $all_field_keys;
		}

		// Administrators and auditors see every custom field regardless of
		// per-field role gating — same audience-bypass policy as document
		// visibility (see Visibility::current_user_bypasses_audience()).
		if ( Visibility::current_user_bypasses_audience() ) {
			return $all_field_keys;
		}

		// New associative format — filter by current user's roles AND the
		// Document Hub column. A field with knowledge_hub=false is hidden
		// from document pages regardless of role. Defaults to true (visible)
		// when not explicitly set, preserving backwards compatibility.
		$current_user = wp_get_current_user();
		$user_roles   = is_user_logged_in() ? (array) $current_user->roles : array();
		$visible      = array();

		foreach ( $all_field_keys as $key ) {
			if ( ! isset( $stored[ $key ] ) || ! is_array( $stored[ $key ] ) ) {
				continue;
			}

			// Document Hub column: when explicitly false, skip regardless of roles.
			$hub_on = isset( $stored[ $key ]['knowledge_hub'] )
				? (bool) $stored[ $key ]['knowledge_hub']
				: true; // default on for backwards compatibility
			if ( ! $hub_on ) {
				continue;
			}

			$field_roles = $stored[ $key ]['roles'] ?? array();
			if ( ! is_array( $field_roles ) || empty( $field_roles ) ) {
				continue;
			}

			// 'all' means visible to everyone including logged-out users.
			if ( in_array( 'all', $field_roles, true ) ) {
				$visible[] = $key;
				continue;
			}

			// Check if any of the user's roles match.
			if ( ! empty( array_intersect( $user_roles, $field_roles ) ) ) {
				$visible[] = $key;
			}
		}

		return $visible;
	}

	/**
	 * Get changelog entries.
	 *
	 * @param int $post_id The post ID.
	 * @return array Array of changelog entries.
	 */
	private function get_changelog( int $post_id ): array {
		// dpma_changelog is stored as a serialized array, not JSON
		$changelog = get_post_meta( $post_id, 'dpma_changelog', true );

		if ( empty( $changelog ) || ! is_array( $changelog ) ) {
			return array();
		}

		// Sort by version descending (newest first)
		usort(
			$changelog,
			function ( $a, $b ) {
				return version_compare( $b['version'] ?? '0', $a['version'] ?? '0' );
			}
		);

		return $changelog;
	}

	/**
	 * Calculate estimated reading time for content.
	 *
	 * Uses average reading speed of 200 words per minute for technical content.
	 *
	 * @param string $content The content to analyze.
	 * @return string Formatted reading time (e.g., "5 min read").
	 */
	private function calculate_reading_time( string $content ): string {
		// Strip HTML tags and shortcodes
		$clean_content = wp_strip_all_tags( strip_shortcodes( $content ) );

		// str_word_count() counts ASCII/locale letters only, so a document in
		// Chinese, Japanese, Korean, Arabic, Hebrew, Greek or Cyrillic returned
		// 0 or a nonsense count and the estimate collapsed to the 1-minute
		// floor — "1 min read" on a 40-page policy. For a plugin that ships
		// translations that is an i18n correctness bug, and it surfaces twice
		// (here and in the portal's compact meta bar).
		//
		// Two buckets, because they are not the same unit. CJK scripts do not
		// delimit words with whitespace, so a whole sentence would count as one
		// "word"; each CJK character is counted individually and read at a
		// characters-per-minute rate instead.
		$cjk_pattern = '/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u';

		$cjk_characters = (int) preg_match_all( $cjk_pattern, $clean_content );
		$remaining      = (string) preg_replace( $cjk_pattern, ' ', $clean_content );
		$word_count     = (int) preg_match_all( '/[\p{L}\p{N}]+/u', $remaining );

		// Average reading speed for technical/policy content (slower than casual reading).
		$words_per_minute      = 200;
		$cjk_characters_minute = 500;

		$minutes = max(
			1,
			(int) ceil( ( $word_count / $words_per_minute ) + ( $cjk_characters / $cjk_characters_minute ) )
		);

		return sprintf(
			/* translators: %d: estimated reading time in minutes */
			_n( '%d min read', '%d min read', $minutes, 'dantian-policy-management' ),
			$minutes
		);
	}

	// =========================================================================
	// Context-filtered meta — used by the Docs Portal ([dpma_docs])
	// =========================================================================

	/**
	 * Return field keys that are both role-accessible and enabled for a context.
	 *
	 * @param string $context 'document_hub' or 'knowledge_hub'.
	 * @return string[]
	 */
	public function get_fields_for_context( string $context ): array {
		$all_field_keys = $this->frontend_meta_field_keys();

		$stored = get_option( 'dpma_frontend_document_meta_fields', null );

		if ( null === $stored || ! is_array( $stored ) ) {
			return array();
		}

		$current_user = wp_get_current_user();
		$user_roles   = is_user_logged_in() ? (array) $current_user->roles : array();
		$visible      = array();

		foreach ( $all_field_keys as $key ) {
			if ( ! isset( $stored[ $key ] ) || ! is_array( $stored[ $key ] ) ) {
				continue;
			}

			// Context column must be explicitly enabled (defaults to false for new contexts).
			$context_on = isset( $stored[ $key ][ $context ] ) && (bool) $stored[ $key ][ $context ];
			if ( ! $context_on ) {
				continue;
			}

			// Admins and auditors bypass role gating.
			if ( Visibility::current_user_bypasses_audience() ) {
				$visible[] = $key;
				continue;
			}

			$field_roles = $stored[ $key ]['roles'] ?? array();
			if ( ! is_array( $field_roles ) || empty( $field_roles ) ) {
				continue;
			}

			if ( in_array( 'all', $field_roles, true ) ) {
				$visible[] = $key;
				continue;
			}

			if ( ! empty( array_intersect( $user_roles, $field_roles ) ) ) {
				$visible[] = $key;
			}
		}

		return $visible;
	}

	/**
	 * Render a compact meta bar for portal document views.
	 *
	 * Only fields included in $field_keys are rendered. Produces a slim
	 * one-line strip of metadata (reading time, last updated, etc.) styled
	 * for the portal's simplified document header.
	 *
	 * @param int      $post_id    Document post ID.
	 * @param string[] $field_keys Field keys returned by get_fields_for_context().
	 * @return string
	 */
	public function render_compact_meta( int $post_id, array $field_keys ): string {
		if ( empty( $field_keys ) ) {
			return '';
		}

		$post  = get_post( $post_id );
		$meta  = $this->get_document_meta( $post_id );
		$items = array();

		foreach ( $field_keys as $key ) {
			switch ( $key ) {
				case 'reading_time':
					if ( $post ) {
						$rt = $this->calculate_reading_time( $this->rendered_source_content( $post ) );
						if ( $rt ) {
							$items[] = '<span class="dpma-portal-meta__item dpma-portal-meta__item--reading-time">'
								. esc_html( $rt )
								. '</span>';
						}
					}
					break;

				case 'modified_date':
					if ( ! empty( $meta['modified_date'] ) ) {
						$items[] = '<span class="dpma-portal-meta__item">'
							/* translators: %s: formatted date */
							. sprintf( esc_html__( 'Updated %s', 'dantian-policy-management' ), esc_html( $meta['modified_date'] ) )
							. '</span>';
					}
					break;

				case 'version':
					if ( ! empty( $meta['version'] ) ) {
						$items[] = '<span class="dpma-portal-meta__item">'
							/* translators: %s: version number */
							. sprintf( esc_html__( 'v%s', 'dantian-policy-management' ), esc_html( $meta['version'] ) )
							. '</span>';
					}
					break;

				case 'view_count':
					$count = View_Counter::get_view_count( $post_id );
					if ( $count > 0 ) {
						$items[] = '<span class="dpma-portal-meta__item">'
							. esc_html(
								sprintf(
									/* translators: %s: formatted view count */
									_n( '%s view', '%s views', $count, 'dantian-policy-management' ),
									number_format_i18n( $count )
								)
							)
							. '</span>';
					}
					break;

				case 'effective_from':
					if ( ! empty( $meta['effective_from'] ) ) {
						$items[] = '<span class="dpma-portal-meta__item">'
							/* translators: %s: formatted date */
							. sprintf( esc_html__( 'Effective %s', 'dantian-policy-management' ), esc_html( $meta['effective_from'] ) )
							. '</span>';
					}
					break;

				case 'last_reviewed':
					if ( ! empty( $meta['last_reviewed'] ) ) {
						$items[] = '<span class="dpma-portal-meta__item">'
							/* translators: %s: formatted date */
							. sprintf( esc_html__( 'Reviewed %s', 'dantian-policy-management' ), esc_html( $meta['last_reviewed'] ) )
							. '</span>';
					}
					break;

				case 'owner':
					if ( ! empty( $meta['owner'] ) ) {
						$items[] = '<span class="dpma-portal-meta__item">'
							. esc_html( $meta['owner'] )
							. '</span>';
					}
					break;
			}
		}

		if ( empty( $items ) ) {
			return '';
		}

		return '<div class="dpma-portal-meta">' . implode( '<span class="dpma-portal-meta__sep" aria-hidden="true">·</span>', $items ) . '</div>';
	}
}
