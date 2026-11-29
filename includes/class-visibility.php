<?php
/**
 * Visibility Manager
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Visibility
 *
 * Handles role-based document visibility.
 */
class Visibility {

	/**
	 * Singleton instance
	 *
	 * @var Visibility|null
	 */
	private static ?Visibility $instance = null;

	/**
	 * Whether current request was denied
	 *
	 * @var bool
	 */
	private bool $access_denied = false;

	/**
	 * Effective-from date (Y-m-d) when the current denial is due to a
	 * future effective date; empty otherwise. Drives the dedicated
	 * "not yet effective" notice (F10).
	 *
	 * @var string
	 */
	private string $pending_effective_from = '';

	/**
	 * FREE-B1 — the document/FAQ the current singular request was denied, whose
	 * title and canonical URL the denial-branch filters replace; 0 otherwise.
	 *
	 * @var int
	 */
	private int $denied_post_id = 0;

	/**
	 * FREE-B1 — the post wp_old_slug_redirect() resolved an old slug to, noted
	 * by its `old_slug_redirect_post_id` filter for the `old_slug_redirect_url`
	 * filter that follows it (which is passed the link alone).
	 *
	 * @var int
	 */
	private int $old_slug_target = 0;

	/**
	 * Cached CPT/taxonomy slugs (loaded once per request).
	 *
	 * @var array<string,string>|null
	 */
	private ?array $slug_cache = null;

	/**
	 * Per-query cache for should_filter_query(), keyed by the query object.
	 *
	 * A WeakMap, not an array keyed by spl_object_id(): PHP hands a freed
	 * object's id to the next object it allocates, so an id-keyed entry
	 * outlived its query and the next WP_Query inherited its decision — an
	 * explicit listing after a freed opt-out query ran unfiltered. A WeakMap
	 * entry dies with its query. Created lazily.
	 *
	 * @var \WeakMap<\WP_Query,bool>|null
	 */
	private ?\WeakMap $query_filter_cache = null;

	/**
	 * PF-F33-1 — per-query effective-date gate decision, written by
	 * add_effective_date_where() and read by add_effective_date_join().
	 *
	 * WP_Query::get_posts() applies posts_where before posts_join, so the
	 * WHERE callback decides afresh on every execution and the JOIN callback
	 * follows it; a reused query object never reads an earlier run's answer.
	 * A WeakMap for the reason given on $query_filter_cache.
	 *
	 * @var \WeakMap<\WP_Query,bool>|null
	 */
	private ?\WeakMap $effective_gate_cache = null;

	/**
	 * Per-request memo for {@see current_user_bypasses_audience()}.
	 *
	 * Reset on `set_current_user` to handle role switching mid-request.
	 *
	 * @var bool|null
	 */
	private static ?bool $bypass_memo = null;

	/**
	 * Per-request memo for {@see user_can_view()}, keyed `post_id|user_id`, and
	 * for {@see user_can_view_as()}, keyed `post_id|user_id|as`.
	 *
	 * @var array<string,bool>
	 */
	private static array $can_view_memo = array();

	/**
	 * Per-request memo for {@see get_accessible_object_ids()}, keyed by post type.
	 *
	 * @var array<string,int[]>
	 */
	private array $accessible_object_ids = array();

	/**
	 * PF-F33-3 — per-request memo of requester-visible term counts, keyed
	 * `object_cpt|taxonomy`, each a `term_id => count` map.
	 *
	 * @var array<string,array<int,int>>
	 */
	private array $accessible_term_counts = array();

	/**
	 * F-S48-04 — per-request memo of {@see gated_item_for_url()}: URL => the
	 * document/FAQ it addresses, or 0. Holds no verdict.
	 *
	 * @var array<string,int>
	 */
	private array $url_item_memo = array();

	/**
	 * The posts `last_changed` value $url_item_memo was filled under.
	 *
	 * @var string
	 */
	private string $url_item_salt = '';

	/**
	 * Option holding the visibility-cache version int.
	 *
	 * Every cache key embeds it, so bumping it invalidates every bucket in
	 * O(1) — no LIKE scan, and (unlike a wp_options DELETE) it works under a
	 * persistent object cache. Same mechanism the hub cache uses
	 * (`dpma_hub_cache_version`, M-4).
	 */
	private const CACHE_VERSION_OPTION = 'dpma_visibility_cache_version';

	/**
	 * F-S48-02 — object-cache group of the media gate's parent list
	 * ({@see gated_parents_with_attachments()}).
	 */
	private const MEDIA_PARENTS_CACHE_GROUP = 'dpma_media_gate';

	/**
	 * The gate post meta keys, the audience's shadow row included (a write to
	 * any of them invalidates the cached visible-ID set). The predicate reads
	 * {@see gate_meta_keys()}, the two still in meta.
	 *
	 * {@see prime_gate_meta()} loads exactly {@see gate_meta_keys()}; the
	 * predicate reads them only through {@see gate_meta()}, so the two cannot
	 * drift apart unnoticed (VisibilityGateMetaPrimeTest pins it).
	 */
	private const GATE_META_KEYS = array( 'dpma_effective_from', 'dpma_confidentiality', 'dpma_audience' );

	/**
	 * The audience's shadow meta key: the audience is read from Audience_Store.
	 */
	private const AUDIENCE_META_KEY = 'dpma_audience';

	/**
	 * Post statuses no cross-request visibility cache lists.
	 *
	 * Every cache keyed on the visibility version reads `post_status => publish`
	 * only (the visible-ID scan, the hub, the search and FAQ REST responses), so a
	 * gate-input write to a post in one of these statuses cannot change what any
	 * of them holds. See {@see post_gate_inputs_changed()}.
	 */
	private const UNLISTED_STATUSES = array( 'auto-draft', 'draft', 'pending', 'future', 'private', 'trash' );

	/**
	 * FREE-H3 (D-2) — the confidentiality levels on which an empty Target
	 * Audience fails closed: visible only to users who can edit the item
	 * ({@see can_edit_item()}). Internal Use and Unclassified keep "every
	 * signed-in user". The listing
	 * SQL ({@see add_visibility_where()}, {@see audience_terms_where()}) and
	 * {@see empty_audience_admits()} both read this list.
	 */
	public const FAIL_CLOSED_LEVELS = array( 'restricted', 'confidential' );

	/**
	 * FREE-H3 — the Documents list Target Audience filter value that lists the
	 * documents {@see editors_only_clauses()} matches.
	 */
	public const EDITORS_ONLY_FILTER = '__editors_only__';

	/**
	 * Query var: this scan asks {@see user_can_read_document()} of every row, so the
	 * future-effective-date exclusion and the archived/superseded exclusion
	 * ({@see Document_Status}) both stay out of it. Those exclusions serve the view
	 * rule; a future date refuses no reader named on the document (D0078), and a
	 * retired document with a change waiting stays in the approvals queue.
	 *
	 * Set in code only: it is not a public query var, so no request can set it. It
	 * goes beside `dpma_apply_visibility => false`, which leaves those exclusions on.
	 */
	public const ROW_CHECKED_SCAN = 'dpma_row_checked_scan';

	/**
	 * F-S48-01 — per-request memo of the meta {@see prime_meta_keys()} loaded,
	 * `post_id => [ meta_key => value ]`, holding only the keys that have a row
	 * (the first by meta_id, which is what get_post_meta( $id, $key, true )
	 * returns; any later rows are in {@see self::$keyed_meta_extra}). A key the
	 * post was primed for but lacks is answered by get_metadata_default().
	 * Dropped per post and key on a write.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private static array $keyed_meta_memo = array();

	/**
	 * S42-01 — the rows after the first of a primed key, in meta_id order,
	 * `post_id => [ meta_key => later values ]`, so an all-values read such as
	 * {@see Document_Status::is_active()} is answered in full. Held only for a key
	 * with more than one row, and dropped wherever {@see self::$keyed_meta_memo} is.
	 *
	 * @var array<int,array<string,array<int,mixed>>>
	 */
	private static array $keyed_meta_extra = array();

	/**
	 * The keys each post was primed for, `post_id => [ meta_key => true ]`: the
	 * only reads {@see answer_primed_meta()} answers.
	 *
	 * @var array<int,array<string,bool>>
	 */
	private static array $keyed_meta_primed = array();

	/**
	 * Post type of each post {@see prime_meta_keys()} or {@see prime_post_columns()}
	 * read, `post_id => post_type`.
	 *
	 * @var array<int,string>
	 */
	private static array $keyed_meta_type = array();

	/**
	 * F-S48-01 — author of each post in {@see self::$keyed_meta_type},
	 * `post_id => post_author`, read by the same SELECT as its type, so the
	 * edit arm of the predicate ({@see can_edit_item()}) needs no post object
	 * for a primed post. Dropped with the rest of the post's prime on
	 * `clean_post_cache` ({@see forget_primed_post()}) and on a site switch.
	 *
	 * @var array<int,int>
	 */
	private static array $keyed_meta_author = array();

	/**
	 * F-S48-01 — per-request memo of {@see edit_reach()}, keyed
	 * `user_id|post_type`: the user's editing primitives, which every item of a
	 * batch asks again. Reset on `set_current_user` and on a site switch, like
	 * {@see self::$bypass_memo}.
	 *
	 * @var array<string,string>
	 */
	private static array $edit_reach_memo = array();

	/**
	 * S59-01 — per-request memo of {@see stored_roles()}, `bucket => [ user_id =>
	 * roles ]`: each account's registered roles in stored order, or false for an
	 * account with no `{prefix}capabilities` row, so an absent user is not read
	 * again. The bucket is the set of registered role keys, so a role registered
	 * mid-request misses. It holds roles, never an answer: every document still
	 * asks its own audience.
	 *
	 * The role arm only admits, so a stale entry could only be a stale admit. Every
	 * role write goes through the user's capabilities meta, and those writes drop
	 * the user ({@see forget_stored_roles_on_meta_write()}, {@see forget_stored_roles()});
	 * a site switch drops everything ({@see flush_site_memos()}).
	 *
	 * @var array<string,array<int,string[]|false>>
	 */
	private static array $stored_roles_memo = array();

	/**
	 * Absent-key defaults, `post_type => [ meta_key => [ form => default ] ]`,
	 * resolved once per post type, key and read form: form 1 is the single read's
	 * value, form 0 the all-values read's list (see {@see answer_primed_meta()},
	 * OOS-PERFD-03).
	 *
	 * @var array<string,array<string,array<int,mixed>>>
	 */
	private static array $keyed_default_memo = array();

	/**
	 * F5-04 — request-scoped dirty flag, flushed once on `shutdown`.
	 *
	 * The meta hooks fire per meta ROW. Every document save writes both
	 * dpma_audience and dpma_confidentiality, so an editor save invalidated
	 * 2–4 times and a bulk import of N documents invalidated 2N–4N times,
	 * inside the import request. Each hook sets this flag instead of bumping
	 * the version; flush_pending_cache_invalidation() bumps it once on
	 * `shutdown`, so a request pays for one write however many rows changed.
	 *
	 * @var bool
	 */
	private bool $cache_invalidation_pending = false;

	/**
	 * Get singleton instance
	 *
	 * @return Visibility
	 */
	public static function instance(): Visibility {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		// Check access early in template_redirect
		add_action( 'template_redirect', array( $this, 'check_access' ), 1 );

		// D0078 — being named on a document reads it. Registered here because
		// user_can_read_document() is what asks, on every request type.
		add_filter( 'map_meta_cap', array( Approver_Rule::class, 'map_read_named_cap' ), 10, 4 );

		// FREE-B1 — a gated document's or FAQ's title, and the slug derived from
		// it, are classified metadata. These carriers run outside the singular
		// denial branch of check_access() (an oEmbed request is a REST request, a
		// bare `?p=` on a custom post type is a 404 query, and an old-slug
		// redirect fires on a 404), so each asks the view predicate itself.
		add_filter( 'oembed_request_post_id', array( $this, 'filter_oembed_request_post_id' ), 10, 2 );
		add_filter( 'oembed_discovery_links', array( $this, 'filter_oembed_discovery_links' ) );
		add_filter( 'embed_oembed_html', array( $this, 'filter_cached_embed_html' ), 10, 2 );
		add_filter( 'redirect_canonical', array( $this, 'filter_redirect_canonical' ), 10, 2 );
		add_filter( 'old_slug_redirect_post_id', array( $this, 'note_old_slug_target' ) );
		add_filter( 'old_slug_redirect_url', array( $this, 'filter_old_slug_redirect_url' ) );
		// B1R-4 — media attached to a gated item is gated with it: its pretty
		// link nests under the parent's slug.
		add_filter( 'attachment_link', array( $this, 'filter_attachment_link' ), 10, 2 );
		// OOS-26 — the admin-ajax attachment grid (Media Library, media modal)
		// is gated by the rule the REST media collection's edit context uses.
		add_filter( 'ajax_query_attachments_args', array( $this, 'filter_ajax_query_attachments_args' ) );
		// F-S53-02 — so are core's two post pickers, the classic link dialog and
		// the Attach dialog: both run with suppress_filters, past the SQL gate.
		add_filter( 'wp_link_query_args', array( $this, 'gate_link_dialog_query' ) );
		add_action( 'pre_get_posts', array( $this, 'gate_find_posts_query' ) );

		// FREE-H3 — existing installs: documents saved with no Target Audience
		// under the old "every signed-in user" reading are hidden from staff on
		// upgrade, so the Documents list says how many and links to them.
		add_action( 'admin_notices', array( $this, 'maybe_show_editors_only_notice' ) );

		// Add visibility filters globally - they will check internally if they should apply
		add_filter( 'posts_join', array( $this, 'add_visibility_join' ), 10, 2 );
		add_filter( 'posts_where', array( $this, 'add_visibility_where' ), 10, 2 );

		// G11 — effective-date enforcement: hide future-dated docs from non-editors.
		// PF-F33-1 — decided at clause time, beside the confidentiality gate,
		// when every pre_get_posts callback has finished shaping the query: a
		// theme callback registered after this one that widens a home or
		// archive main query to the document CPT is gated too. The SQL is a
		// keyed 1:1 join, not a meta_query (whose OR/NOT EXISTS shape costs an
		// unkeyed postmeta join and a GROUP BY on every in-scope query).
		add_filter( 'posts_where', array( $this, 'add_effective_date_where' ), 10, 2 );
		add_filter( 'posts_join', array( $this, 'add_effective_date_join' ), 10, 2 );
		// …and a query run with suppress_filters (get_posts()) never reaches
		// those filters, so it keeps the meta_query form, added here.
		add_action( 'pre_get_posts', array( $this, 'filter_future_effective_documents' ) );

		// S1-1 — the owner's emailed preview link of a document awaiting
		// approval to publish (core `pending`) must resolve for its token holder.
		add_action( 'pre_get_posts', array( $this, 'admit_initial_candidate_preview' ) );
		// The emailed preview link's two args are registered public query vars,
		// so they are read through the query (get_query_var() / WP_Query::get())
		// rather than from the superglobal.
		add_filter( 'query_vars', array( $this, 'register_preview_query_vars' ) );

		// ADV-C1 — gate the core WP REST API for document/faq CPTs. Without this,
		// `show_in_rest => true` exposes audience-gated documents in full to any
		// unauthenticated request (e.g. /wp-json/wp/v2/document), bypassing the
		// frontend visibility layer entirely. Registered on rest_api_init so the
		// CPT slugs are resolved against options.
		add_action( 'rest_api_init', array( $this, 'register_rest_visibility' ) );

		// C-1 — core's WP_Sitemaps_Posts provider builds its OWN secondary
		// WP_Query for wp-sitemap-posts-<cpt>-N.xml. It is never the main
		// query and never sets dpma_apply_visibility, so
		// evaluate_filter_query()'s `! $query->is_main_query()` bail skips it
		// entirely — every published document/faq title + canonical URL,
		// including confidential/audience-restricted ones, was listed to
		// anonymous requesters. Opt the sitemap query into the same
		// dpma_apply_visibility seam every other secondary query already uses.
		add_filter( 'wp_sitemaps_posts_query_args', array( __CLASS__, 'sitemap_query_args' ), 10, 2 );
		// F-S20-01 (D-3) — the taxonomy sitemap lists a term only when a
		// requester-visible object carries it, the rule the REST term routes
		// apply; terms attached only to gated documents named them.
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( $this, 'filter_sitemap_terms_query' ), 10, 2 );
		// D-3 — a core sitemap is a public, cacheable artefact, so every
		// provider builds it as a signed-out visitor, whoever requests it. Before
		// core renders it on template_redirect (priority 10).
		add_action( 'template_redirect', array( $this, 'build_sitemaps_as_visitor' ), 0 );
		// SM-1/SM-2 — Slim SEO removes core's sitemap server and serves its own
		// (`ss_sitemap`), so none of the three core hooks above runs there. The
		// same gates are applied through Slim SEO's own hooks; nothing fires
		// them when Slim SEO is inactive.
		add_action( 'slim_seo_sitemap_before_output', array( $this, 'build_slim_seo_sitemap_as_visitor' ) );
		add_filter( 'slim_seo_sitemap_post_type_query_args', array( __CLASS__, 'slim_seo_sitemap_post_type_query_args' ) );
		add_filter( 'slim_seo_taxonomy_query_args', array( $this, 'slim_seo_sitemap_terms_query' ) );

		// Clear visibility cache when document visibility settings change
		add_action( 'updated_post_meta', array( $this, 'maybe_clear_cache_on_meta_update' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'maybe_clear_cache_on_meta_update' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'maybe_clear_cache_on_meta_update' ), 10, 4 );
		// F-S48-01 — reads of keys a batch caller primed with prime_meta_keys() are
		// answered from its request memo, whoever asks (the predicate readers call
		// get_post_meta() and have no reason to know about the prime).
		add_filter( 'get_post_metadata', array( $this, 'answer_primed_meta' ), 10, 5 );
		// F-S48-01 — the prime holds the post's type and author too, so a write to
		// the post itself (which core announces by cleaning its cache) drops it.
		add_action( 'clean_post_cache', array( __CLASS__, 'forget_primed_post' ), 10, 1 );
		add_action( 'transition_post_status', array( $this, 'maybe_clear_cache_on_status_transition' ), 10, 3 );
		// D-8 — the audience is a term list, so a change to it
		// is a term write, not a meta write.
		add_action( 'set_object_terms', array( $this, 'maybe_clear_cache_on_audience_terms' ), 10, 6 );
		add_action( 'deleted_term_relationships', array( $this, 'maybe_clear_cache_on_audience_terms_removed' ), 10, 3 );
		// …and, the taxonomy being attached to no post type (D-8b), core's term
		// cache priming of a query's posts no longer covers it.
		add_filter( 'the_posts', array( $this, 'prime_audience_terms_for_posts' ), 10, 2 );

		// Reset the per-request audience-bypass memo on any current-user change.
		add_action( 'set_current_user', array( __CLASS__, 'reset_bypass_memo' ) );

		// S59-01 — a role change is a write to the user's capabilities meta, so
		// these drop the user's stored roles from the request memo.
		add_action( 'added_user_meta', array( __CLASS__, 'forget_stored_roles_on_meta_write' ), 10, 3 );
		add_action( 'updated_user_meta', array( __CLASS__, 'forget_stored_roles_on_meta_write' ), 10, 3 );
		add_action( 'deleted_user_meta', array( __CLASS__, 'forget_stored_roles_on_meta_write' ), 10, 3 );
		add_action( 'clean_user_cache', array( __CLASS__, 'forget_stored_roles' ), 10, 1 );

		// PHP close S1-01 — every per-post and per-type memo holds one site's
		// answers. switch_to_blog() and restore_current_blog() both fire this.
		add_action( 'switch_blog', array( __CLASS__, 'flush_site_memos' ) );

		// F22-03 — an excerpt is derived text; a viewer who may not receive a
		// document's/FAQ's body gets no excerpt of it either, in any loop (an
		// archive, a Query Loop excerpt block, a theme template). Late, after
		// core's wp_trim_excerpt() (priority 10), which turns an empty excerpt
		// into one generated from the body.
		add_filter( 'get_the_excerpt', array( $this, 'filter_excerpt' ), 99, 2 );
	}

	/**
	 * F22-03 — empty the excerpt of a document/FAQ the viewer may not read.
	 *
	 * Untyped on purpose, like the other public filter callbacks here: the
	 * argument list belongs to every caller of apply_filters().
	 *
	 * @param mixed $excerpt Excerpt.
	 * @param mixed $post    Post the excerpt belongs to (core passes it since 4.5).
	 * @return string
	 */
	public function filter_excerpt( $excerpt = '', $post = null ): string {
		$excerpt = is_scalar( $excerpt ) ? (string) $excerpt : '';
		$post    = get_post( $post );
		if ( ! $post instanceof \WP_Post ) {
			return $excerpt;
		}

		$slugs = $this->get_slugs();
		if ( ! in_array( $post->post_type, array( $slugs['document_cpt'], $slugs['faq_cpt'] ), true ) ) {
			return $excerpt;
		}

		return Content_Gate::may_render_body( $post ) ? $excerpt : '';
	}

	/**
	 * Centralised audience-filter bypass policy.
	 *
	 * Returns true when the current user holds a capability that should
	 * cause every audience-driven visibility check to short-circuit and
	 * grant access. By default that is `manage_options` (administrators)
	 * or `dpma_view_all_documents` (the auditor role). Filterable via
	 * `dpma_user_bypasses_audience` so other plugins can extend
	 * the policy.
	 *
	 * Note: this controls VISIBILITY only — whether the user can see the
	 * document, see its custom fields, and see it in listings/hub. It does
	 * NOT bypass acknowledgement targeting (`Audience::user_is_targeted()`).
	 * Administrators may legitimately need to acknowledge a policy as a user
	 * (governance: the policy applies to them too). If a future requirement
	 * needs admins to also skip the ack flow, gate that on a separate
	 * capability check at the ack-flow call site rather than here.
	 *
	 * @return bool
	 */
	public static function current_user_bypasses_audience(): bool {
		if ( null !== self::$bypass_memo ) {
			return self::$bypass_memo;
		}

		$bypass = current_user_can( 'manage_options' )
			|| current_user_can( 'dpma_view_all_documents' );

		/**
		 * Filter whether the current user bypasses audience-based visibility.
		 *
		 * @param bool $bypass Whether the user bypasses audience filtering.
		 */
		$bypass = (bool) apply_filters( 'dpma_user_bypasses_audience', $bypass );

		self::$bypass_memo = $bypass;
		return $bypass;
	}

	/**
	 * Content kinds {@see self::authoring_capability()} resolves: the
	 * configured Document type and the configured FAQ type. Kinds, not post
	 * type slugs — each resolves its slug from its option.
	 */
	public const CONTENT_DOCUMENT = 'document';
	public const CONTENT_FAQ      = 'faq';

	/**
	 * The primitive capability that lets a user author the plugin's documents
	 * or FAQs (OOS-PHP-05).
	 *
	 * D-04 (F-S15-01) gave both types their own capability type, so core's
	 * `edit_posts` (held by Authors and Contributors) no longer authors them.
	 * Every check that means "may author or preview this content" asks this
	 * instead: the configured type's own `cap->edit_posts`, which is
	 * `edit_dpma_documents` / `edit_dpma_faqs` for a plugin-registered type
	 * and the owner's model for an adopted one. A type that is not registered
	 * falls back to `edit_posts`, the rule its content would have under core.
	 *
	 * Public: every surface that decides who may author asks this one rule.
	 *
	 * @param string $type self::CONTENT_DOCUMENT (default) or self::CONTENT_FAQ.
	 * @return string
	 */
	public static function authoring_capability( string $type = self::CONTENT_DOCUMENT ): string {
		$post_type = self::CONTENT_FAQ === $type
			? Content_Keys::faq()
			: Content_Keys::document();
		return self::edit_capability_for( $post_type );
	}

	/**
	 * Whether the current user may author the plugin's documents or FAQs.
	 *
	 * @see self::authoring_capability()
	 *
	 * @param string $type self::CONTENT_DOCUMENT (default) or self::CONTENT_FAQ.
	 * @return bool
	 */
	public static function current_user_can_author( string $type = self::CONTENT_DOCUMENT ): bool {
		return current_user_can( self::authoring_capability( $type ) );
	}

	/**
	 * The WP_Query args that keep a full-text search off bodies this viewer
	 * cannot read: leave out posts behind a password.
	 *
	 * F25-02 — a match on a protected body would confirm its words to a caller
	 * who does not hold the password. Stricter than core, which hides protected
	 * posts from logged-out search only: search routes can admit anonymous
	 * callers (dpma_rest_allow_anonymous), and a signed-in viewer is not rate
	 * limited. Content editors keep them; they can read the bodies in wp-admin anyway.
	 * OOS-PHP-05: a "content editor" holds both types' own authoring primitives
	 * (the search spans documents and FAQs), not core's edit_posts, which an
	 * Author holds.
	 *
	 * The one copy of that rule. Every `s` query over documents or FAQs merges
	 * it in: the REST search and its "Did you mean" probe (F-S33-04), and the
	 * FAQ route and the FAQ list's no-JS search (F-S62-01).
	 *
	 * @return array{has_password?:false}
	 */
	public static function search_scope(): array {
		if ( self::current_user_can_author( self::CONTENT_DOCUMENT ) && self::current_user_can_author( self::CONTENT_FAQ ) ) {
			return array();
		}

		return array( 'has_password' => false );
	}

	/**
	 * A post type's `edit_posts` primitive, or `edit_posts` when the type is
	 * not registered.
	 *
	 * @param string $post_type Post type slug.
	 * @return string
	 */
	private static function edit_capability_for( string $post_type ): string {
		$object = '' === $post_type ? null : get_post_type_object( $post_type );
		if ( $object && isset( $object->cap->edit_posts ) && '' !== (string) $object->cap->edit_posts ) {
			return (string) $object->cap->edit_posts;
		}
		return 'edit_posts';
	}

	/**
	 * B1R-6/7 — a post type's two editing primitives: `edit_posts` (edit one's
	 * own) and `edit_others_posts`, from the type's own capability map, or
	 * core's when the type is not registered.
	 *
	 * @param string $post_type Post type slug.
	 * @return array{edit:string,others:string}
	 */
	private static function edit_primitives_for( string $post_type ): array {
		$object = '' === $post_type ? null : get_post_type_object( $post_type );
		$others = $object && isset( $object->cap->edit_others_posts ) && '' !== (string) $object->cap->edit_others_posts
			? (string) $object->cap->edit_others_posts
			: 'edit_others_posts';
		return array(
			'edit'   => self::edit_capability_for( $post_type ),
			'others' => $others,
		);
	}

	/**
	 * B1R-6/7 — how far a user's editing primitives reach for one post type:
	 * 'others' (every item of the type), 'own' (the items they wrote) or ''.
	 *
	 * @param string   $post_type Post type slug.
	 * @param callable $has_cap   (string $cap): bool — whether the user holds a primitive.
	 * @return string
	 */
	private static function edit_reach( string $post_type, callable $has_cap ): string {
		$caps = self::edit_primitives_for( $post_type );
		if ( $has_cap( $caps['others'] ) ) {
			return 'others';
		}
		return $has_cap( $caps['edit'] ) ? 'own' : '';
	}

	/**
	 * Whether a user can edit THIS document or
	 * FAQ, the users who always see it whatever its Target Audience: they hold
	 * the item's own type's `edit_others_posts` primitive, or they are its
	 * author and hold that type's `edit_posts` primitive. An FAQ asks the FAQ
	 * type's capabilities, a document the Document type's.
	 *
	 * Primitives, not the `edit_post` meta capability: the listing SQL
	 * ({@see add_visibility_where()}, {@see audience_terms_where()}) states the
	 * same two arms as switches and a `post_author` test, and
	 * {@see listing_identity()} hashes the same inputs, so the predicate, the
	 * listing and its caches agree. The post is read only for a user who holds
	 * an editing primitive of either type, so a batch over staff without one
	 * loads no post objects.
	 *
	 * @param int      $post_id Post ID.
	 * @param int      $user_id User ID (0 = signed out: never).
	 * @param callable $has_cap (string $cap): bool — whether the user holds a primitive.
	 * @return bool
	 */
	private static function can_edit_item( int $post_id, int $user_id, callable $has_cap ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		// F-S48-01 — the reach is the user's, not the item's: computed once per
		// user and type for the request, whichever callable asks (current_user_can()
		// and user_can() answer alike for one user).
		$reach = array();
		foreach ( array( Content_Keys::document(), Content_Keys::faq() ) as $type ) {
			$key = $user_id . '|' . $type;
			if ( ! isset( self::$edit_reach_memo[ $key ] ) ) {
				self::$edit_reach_memo[ $key ] = self::edit_reach( $type, $has_cap );
			}
			$reach[ $type ] = self::$edit_reach_memo[ $key ];
		}
		if ( array() === array_filter( $reach ) ) {
			return false;
		}
		$columns = self::post_columns( $post_id );
		if ( '' === ( $reach[ $columns['type'] ] ?? '' ) ) {
			return false;
		}
		return 'others' === $reach[ $columns['type'] ] || $columns['author'] === $user_id;
	}

	/**
	 * F-S48-01 — the type and author of a post for {@see can_edit_item()}.
	 *
	 * A post {@see prime_meta_keys()} or {@see prime_post_columns()} read is
	 * answered from the columns that SELECT returned, so an ids-only batch loads no post objects;
	 * any other post is read through core as before (one get_post(), shared by
	 * both reads). The memo is dropped on `clean_post_cache`, so a write to the
	 * post in the request is never answered from the old author.
	 *
	 * @param int $post_id Post ID.
	 * @return array{type:string,author:int}
	 */
	private static function post_columns( int $post_id ): array {
		if ( isset( self::$keyed_meta_type[ $post_id ], self::$keyed_meta_author[ $post_id ] ) ) {
			return array(
				'type'   => self::$keyed_meta_type[ $post_id ],
				'author' => self::$keyed_meta_author[ $post_id ],
			);
		}
		return array(
			'type'   => (string) get_post_type( $post_id ),
			'author' => (int) get_post_field( 'post_author', $post_id ),
		);
	}

	/**
	 * S63-01 — a post's type: the column a batch already read, else core's.
	 *
	 * The memo holds what the post is, never what a viewer may see of it, so it is
	 * the same for every viewer, and it is dropped on `clean_post_cache`
	 * ({@see forget_primed_post()}) and on a site switch.
	 *
	 * @param int $post_id Post ID.
	 * @return string Post type; '' when there is no such post.
	 */
	private static function post_type_of( int $post_id ): string {
		return self::$keyed_meta_type[ $post_id ] ?? (string) get_post_type( $post_id );
	}

	/**
	 * Reset the per-request bypass memo. Hooked to `set_current_user`.
	 *
	 * F-S48-01 — and the editing reach memo: a capability change comes with a
	 * user switch as often as not.
	 */
	public static function reset_bypass_memo(): void {
		self::$bypass_memo     = null;
		self::$edit_reach_memo = array();
	}

	/**
	 * F-S48-01 — forget everything {@see prime_meta_keys()} holds for one post,
	 * and the answers derived from it. Hooked to `clean_post_cache`, which core
	 * fires on every write to the post (its author and type included) and which
	 * also drops core's own copy of the post and its meta, so the next read of
	 * either goes to the database.
	 *
	 * @param int|mixed $post_id Post ID.
	 * @return void
	 */
	public static function forget_primed_post( $post_id ): void {
		$post_id = (int) $post_id;
		unset( self::$keyed_meta_memo[ $post_id ], self::$keyed_meta_extra[ $post_id ], self::$keyed_meta_primed[ $post_id ], self::$keyed_meta_type[ $post_id ], self::$keyed_meta_author[ $post_id ] );

		// The derived `post|user` and `post|user|as` answers for that post.
		$prefix = $post_id . '|';
		foreach ( array_keys( self::$can_view_memo ) as $key ) {
			if ( str_starts_with( (string) $key, $prefix ) ) {
				unset( self::$can_view_memo[ $key ] );
			}
		}
	}

	/**
	 * S59-01 — forget one user's stored roles, in every role bucket. Hooked to
	 * `clean_user_cache`, which core fires when a user is written or deleted.
	 *
	 * @param int|mixed $user_id User ID.
	 * @return void
	 */
	public static function forget_stored_roles( $user_id ): void {
		$user_id = (int) $user_id;
		foreach ( array_keys( self::$stored_roles_memo ) as $bucket ) {
			unset( self::$stored_roles_memo[ $bucket ][ $user_id ] );
		}
	}

	/**
	 * S59-01 — a write to this site's `{prefix}capabilities` user meta drops that
	 * user's stored roles: WP_User::add_role(), set_role() and remove_role() all
	 * write through it. Hooked to `added_`, `updated_` and `deleted_user_meta`.
	 *
	 * With `$delete_all`, delete_metadata() hands the hook the id it was given,
	 * usually 0, rather than the users it reached, so that drops every user.
	 *
	 * @param int|int[]|mixed $meta_id  Meta ID, or IDs for a delete. Unused.
	 * @param int|mixed       $user_id  User ID.
	 * @param string|mixed    $meta_key Meta key.
	 * @return void
	 */
	public static function forget_stored_roles_on_meta_write( $meta_id, $user_id, $meta_key ): void {
		global $wpdb;

		if ( array() === self::$stored_roles_memo || $wpdb->get_blog_prefix() . 'capabilities' !== $meta_key ) {
			return;
		}

		if ( (int) $user_id <= 0 ) {
			self::$stored_roles_memo = array();
			return;
		}
		self::forget_stored_roles( $user_id );
	}

	/**
	 * Forget every per-request visibility memo and the current request's
	 * singular denial state.
	 *
	 * The memos are correct inside one request, where the viewer and the
	 * documents' visibility meta are fixed. A process that changes either
	 * between queries (an integration test, a long-running CLI job that
	 * switches users) calls this so the next answer is computed afresh.
	 *
	 * @return void
	 */
	public static function flush_request_memo(): void {
		self::flush_site_memos();
		if ( null !== self::$instance ) {
			self::$instance->query_filter_cache     = null;
			self::$instance->effective_gate_cache   = null;
			self::$instance->access_denied          = false;
			self::$instance->pending_effective_from = '';
			self::$instance->denied_post_id         = 0;
			self::$instance->old_slug_target        = 0;
		}
	}

	/**
	 * PHP close S1-01 — forget every memo that holds one site's answers.
	 * Hooked to `switch_blog`.
	 *
	 * The memos are keyed by post id, post type or nothing at all, and a post
	 * id, a post type's documents and the current user's capabilities all
	 * belong to one site. After switch_to_blog() the same numeric id is
	 * another site's post, so an answer memoised before the switch would hand
	 * that site the first site's audience, confidentiality and effective date.
	 * Dropping them on the switch (and on the restore) keeps each answer to
	 * the site it was read on; on a single site the action never fires.
	 *
	 * The current request's singular denial state is not touched: it belongs
	 * to the main query of the site the request is for.
	 *
	 * @return void
	 */
	public static function flush_site_memos(): void {
		self::$bypass_memo       = null;
		self::$can_view_memo     = array();
		self::$keyed_meta_memo    = array();
		self::$keyed_meta_extra   = array();
		self::$keyed_meta_primed  = array();
		self::$keyed_meta_type    = array();
		self::$keyed_meta_author  = array();
		self::$keyed_default_memo = array();
		self::$edit_reach_memo    = array();
		self::$stored_roles_memo  = array();
		if ( null !== self::$instance ) {
			self::$instance->accessible_object_ids  = array();
			self::$instance->accessible_term_counts = array();
			self::$instance->url_item_memo          = array();
			// The slugs are read from this site's options (Content_Keys), so they are one site's answer too.
			self::$instance->slug_cache             = null;
		}
		// The audience SQL's term_taxonomy_ids belong to one site too.
		if ( class_exists( Audience_Store::class, false ) ) {
			Audience_Store::forget_tt_ids();
		}
	}

	/**
	 * Clear visibility cache when relevant meta keys are updated.
	 *
	 * @param int    $meta_id    Meta ID.
	 * @param int    $post_id    Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Meta value.
	 */
	public function maybe_clear_cache_on_meta_update( $meta_id, $post_id, $meta_key, $meta_value ): void {
		// A write to a key a batch caller primed (the gate keys included, see
		// prime_gate_meta()) drops the primed copy of it, so the next answer for
		// that post reads the new value. delete_metadata() with delete_all hands
		// this hook the id it was given, usually 0, and not the rows it deleted,
		// so a write with no real id drops the key from every primed post.
		if ( array() !== self::$keyed_meta_primed ) {
			$object_ids = array_filter( array_map( 'intval', (array) $post_id ) );
			if ( array() === $object_ids ) {
				$object_ids = array_keys( self::$keyed_meta_primed );
			}
			foreach ( $object_ids as $object_id ) {
				unset( self::$keyed_meta_memo[ (int) $object_id ][ (string) $meta_key ], self::$keyed_meta_extra[ (int) $object_id ][ (string) $meta_key ], self::$keyed_meta_primed[ (int) $object_id ][ (string) $meta_key ] );
			}
		}

		// F-S27-02 — and every key the cached visible-ID set depends on
		// invalidates it: the effective date as well as audience and
		// confidentiality.
		if ( in_array( $meta_key, self::GATE_META_KEYS, true ) ) {
			$this->post_gate_inputs_changed( is_array( $post_id ) ? 0 : (int) $post_id );
		}
	}

	/**
	 * D-8 — a write to a post's audience terms invalidates what was derived
	 * from them, as a write to the audience meta did.
	 *
	 * @param int    $object_id  Object ID.
	 * @param array  $terms      Terms passed in.
	 * @param array  $tt_ids     Term taxonomy IDs now set.
	 * @param string $taxonomy   Taxonomy.
	 * @param bool   $append     Whether the terms were appended.
	 * @param array  $old_tt_ids Term taxonomy IDs before.
	 */
	public function maybe_clear_cache_on_audience_terms( $object_id, $terms = array(), $tt_ids = array(), $taxonomy = '', $append = false, $old_tt_ids = array() ): void {
		unset( $terms, $append );
		if ( ! self::is_audience_taxonomy( $taxonomy ) ) {
			return;
		}
		$new = array_map( 'intval', (array) $tt_ids );
		$old = array_map( 'intval', (array) $old_tt_ids );
		sort( $new );
		sort( $old );
		if ( $new === $old ) {
			return;
		}
		$this->post_gate_inputs_changed( (int) $object_id );
	}

	/**
	 * D-8 — removed audience terms (a replace, a removal, a post deletion).
	 *
	 * @param int    $object_id Object ID.
	 * @param array  $tt_ids    Term taxonomy IDs removed.
	 * @param string $taxonomy  Taxonomy.
	 */
	public function maybe_clear_cache_on_audience_terms_removed( $object_id, $tt_ids = array(), $taxonomy = '' ): void {
		unset( $tt_ids );
		if ( self::is_audience_taxonomy( $taxonomy ) ) {
			$this->post_gate_inputs_changed( (int) $object_id );
		}
	}

	/**
	 * Whether a taxonomy is the audience store's.
	 *
	 * @param mixed $taxonomy Taxonomy.
	 */
	private static function is_audience_taxonomy( $taxonomy ): bool {
		return class_exists( Audience_Store::class, false ) && Audience_Store::TAXONOMY === $taxonomy;
	}

	/**
	 * D-8 — queue the documents and FAQs a query returns, so the first read of
	 * any one of their audiences loads all of them in one term query, before
	 * anything asks user_can_view() about each (a REST collection's per-item
	 * gate, an excerpt, a template).
	 *
	 * The audience taxonomy is attached to no post type (D-8b), so core's
	 * update_post_term_cache step does not cover it. This is the lazy-load
	 * queue the acknowledgement roles use (Role_Terms::queue_lazy_prime()):
	 * queueing costs nothing, and the load happens only when somebody reads an
	 * audience, so a query whose rows no gate looks at (a bypass user, an admin
	 * list) pays no term query, and `update_post_term_cache => false` needs no
	 * special case.
	 *
	 * @param mixed $posts Posts the query returns.
	 * @param mixed $query The query (unused: the queue is filtered by post type).
	 * @return mixed The posts, unchanged.
	 */
	public function prime_audience_terms_for_posts( $posts, $query = null ) {
		unset( $query );
		Audience_Store::queue_lazy_prime( $posts );

		return $posts;
	}

	/**
	 * The gate meta keys the predicate reads: the effective date and the
	 * confidentiality (D-8: the audience is read from Audience_Store).
	 *
	 * @return string[]
	 */
	private static function gate_meta_keys(): array {
		return array_values( array_diff( self::GATE_META_KEYS, array( self::AUDIENCE_META_KEY ) ) );
	}

	/**
	 * F-S27-03 — one place that answers "an input to who-can-see-what moved".
	 *
	 * The predicate's answers are memoised in layers: the raw gate meta (dropped
	 * per object by {@see maybe_clear_cache_on_meta_update()}), the derived
	 * `post|user` answer, this instance's accessible-ID and term-count sets, and
	 * the cross-request visible-ID cache. A gate-meta write or a publish
	 * transition invalidates every layer above the raw meta here, so a
	 * read-write-read inside one request cannot answer from the old value.
	 *
	 * @return void
	 */
	private function gate_inputs_changed(): void {
		$this->forget_request_answers();
		$this->clear_visibility_cache();
	}

	/**
	 * A gate input of one post moved: drop this request's answers, and the
	 * cross-request caches only while the post can be in them.
	 *
	 * The cached sets list published posts only (UNLISTED_STATUSES), and the move
	 * into or out of `publish` invalidates them on its own
	 * ({@see maybe_clear_cache_on_status_transition()}), so a write to an
	 * unpublished post leaves them standing. Opening Add New seeds the default
	 * confidentiality and audience onto the auto-draft, and this used to empty
	 * every visitor's cached visible-ID set on each visit (wpgate 2026-11-09
	 * W-2). A post that cannot be resolved (id 0 from a delete-all meta write, a
	 * row already gone) still invalidates everything.
	 *
	 * @param int $post_id Post ID; 0 when the write names no single post.
	 * @return void
	 */
	private function post_gate_inputs_changed( int $post_id ): void {
		$status = $post_id > 0 ? get_post_status( $post_id ) : false;
		if ( is_string( $status ) && in_array( $status, self::UNLISTED_STATUSES, true ) ) {
			$this->forget_request_answers();
			return;
		}

		$this->gate_inputs_changed();
	}

	/**
	 * Drop the memoised answers derived from the gate inputs in this request:
	 * the `post|user` answers and this instance's accessible-ID and term-count sets.
	 *
	 * @return void
	 */
	private function forget_request_answers(): void {
		self::$can_view_memo          = array();
		$this->accessible_object_ids  = array();
		$this->accessible_term_counts = array();
	}

	/**
	 * F-S27-02 — invalidate the visible-ID cache when a document or FAQ is
	 * published or leaves `publish`: the cached set holds published posts only,
	 * so a newly published post (whose gate meta was written while it was a
	 * draft, before this cache could matter) is otherwise missing until the TTL.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public function maybe_clear_cache_on_status_transition( $new_status, $old_status, $post ): void {
		if ( $new_status === $old_status || ( 'publish' !== $new_status && 'publish' !== $old_status ) ) {
			return;
		}

		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$slugs = $this->get_slugs();
		if ( in_array( $post->post_type, array( $slugs['document_cpt'], $slugs['faq_cpt'] ), true ) ) {
			$this->gate_inputs_changed();
		}
	}

	/**
	 * Check if current user can access the document
	 */
	public function check_access(): void {
		$slugs      = $this->get_slugs();
		$attachment = is_attachment();

		// F-S20-01 (D-3) — a term archive prints its term's name even when the
		// gated main query found nothing (core's handle_404() keeps a tax archive
		// whose term exists). One of the plugin's term archives, or its feed,
		// that shows the viewer no document is answered as a missing page. The
		// main query's own result decides (child terms included, the SQL gate
		// applied), so the 404 matches exactly what the page would show; an
		// empty term is a 404 too, or "empty" and "gated-only" would differ.
		$term_taxonomies = array_keys( $this->taxonomy_object_map() );
		if ( ! $attachment && array() !== $term_taxonomies && is_tax( $term_taxonomies ) ) {
			global $wp_query;
			if ( 0 === (int) $wp_query->post_count && ! self::current_user_bypasses_audience() ) {
				$this->answer_as_missing();
			}
			return;
		}

		if ( ! $attachment && ! is_singular( array( $slugs['document_cpt'], $slugs['faq_cpt'] ) ) ) {
			return;
		}

		global $post;

		if ( ! $post ) {
			return;
		}

		// F4 — a valid preview token grants read-only preview of this one
		// document, so the owner's one-click review link in the approval email
		// works without a login wall. The token is derived one-way from the
		// stored approval-token hash, so it opens the preview and nothing else.
		// This request's denial state is decided here, once.
		$this->access_denied          = false;
		$this->pending_effective_from = '';
		$this->denied_post_id         = 0;

		// B1R-4 — an attachment page names its file and, in most themes, links
		// back to its parent by title. One whose parent is a gated item the
		// viewer may not know is answered as a missing page.
		if ( $attachment ) {
			$parent = (int) $post->post_parent;
			if ( $this->is_gated_item( $parent ) && ! $this->viewer_may_know( $parent ) ) {
				$this->access_denied = true;
				$this->answer_as_missing();
			}
			return;
		}

		if ( ! $this->viewer_may_know( (int) $post->ID ) ) {
			$this->access_denied = true;

			// FREE-B1 — the `/embed/` view prints the title in its <title> and its
			// card, so a denied embed is answered as a missing one (D-1: an embed
			// is a 404 for every denied viewer). The query is reset so the embed
			// template has no post to print, and keeps its embed flag so core
			// renders its own embed-404 card rather than the theme's 404 page.
			// B1R-3 — the item's comments feed (`…&feed=rss2`) prints the title
			// ("Comments on: …") and the slug permalink in <link>, so a denied
			// feed is a 404 too, rendered as the theme's 404 page: the feed flag
			// goes with the reset query.
			if ( is_embed() || is_feed() ) {
				$this->answer_as_missing();
				return;
			}

			// F10 — when the denial is specifically because the document is not
			// yet effective, show a dedicated "available from <date>" notice
			// rather than the generic "Access Restricted", which read as a bug.
			$this->pending_effective_from = $this->get_pending_effective_date( $post->ID );
			if ( '' !== $this->pending_effective_from ) {
				add_filter( 'the_content', array( $this, 'render_not_yet_effective' ), 5 );
			} else {
				// Hook into the_content to replace with access denied message
				add_filter( 'the_content', array( $this, 'render_access_denied' ), 5 );

				// D-1 — a signed-in viewer outside the audience is refused (403);
				// a signed-out one is shown the sign-in prompt, so staff who follow
				// an emailed link while signed out can still reach it.
				if ( is_user_logged_in() ) {
					status_header( 403 );
				}
			}

			// F22-03 — the denial covers every rendering of the body: the
			// theme's excerpt (meta description, og:description, a summary
			// block) gives nothing, and the denial page is kept out of search
			// indexes, where a crawler would otherwise file the notice under
			// the document's title.
			add_filter( 'get_the_excerpt', '__return_empty_string', 99 );
			add_filter( 'wp_robots', 'wp_robots_no_robots' );
			// F-1 (2026-11-16 PDF/feeds investigation) — an SEO plugin may take the
			// robots meta tag over and print "index" for this page (All in One SEO
			// does). The header says noindex whatever prints the tag.
			if ( ! headers_sent() ) {
				header( 'X-Robots-Tag: noindex, nofollow' );
			}

			// FREE-B1 — the title is classified metadata too: a confidential
			// document's title, or an FAQ's question, is often the sensitive part.
			// The <title> (single_post_title), the theme's or block theme's
			// heading (the_title, matched on the post id so the_title_attribute()
			// and widgets are covered as well), and the rel=canonical link (whose
			// slug is derived from the title) all name the item neutrally. These
			// filters are added only here, for a request already denied.
			$this->denied_post_id = (int) $post->ID;
			add_filter( 'single_post_title', array( $this, 'filter_denied_title' ), 99, 2 );
			add_filter( 'the_title', array( $this, 'filter_denied_title' ), 99, 2 );
			add_filter( 'get_canonical_url', array( $this, 'filter_denied_canonical_url' ), 99, 2 );
			// F-4 — no shortlink (`?p=<id>`) in the head or the Link header: it
			// confirms the id belongs to a gated item.
			add_filter( 'pre_get_shortlink', array( $this, 'filter_denied_shortlink' ), 99, 3 );
			// B1R-2 — no REST alternate (wp_head <link> or Link header) for the
			// denied item: its route answers 401/403, but advertising it here
			// confirms the id is one of ours.
			add_filter( 'rest_queried_resource_route', '__return_empty_string', 99 );

			// B1R-5 — the theme renders the denial from the main loop, and every
			// template tag and block it prints reads the post it is handed: the
			// author name and archive link, the dates, the term lists, post_class()'s
			// term classes. The gated post is taken away from the loop instead of
			// filtering each tag: the loop holds a neutral stand-in with no id,
			// author, dates or terms, so classic templates and block templates
			// (whose post blocks take their postId from the loop) have nothing
			// of it to print. The queried object stays, so the template hierarchy,
			// the denial filters above and the singular conditionals are unchanged;
			// a term lookup that names the gated id directly gets nothing either.
			$this->take_denied_post_from_loop( $post );
			add_filter( 'get_the_terms', array( $this, 'filter_denied_terms' ), 99, 2 );
		}
	}

	/**
	 * B1R-5 — replace the gated post in the main loop (and the global `$post`)
	 * with a neutral stand-in: id 0, no author, no dates, no slug, no body,
	 * comments and pings closed, the neutral title and the gated item's post
	 * type (so the denial names a document or an FAQ, and type-keyed templates
	 * still apply). The loop keeps one post, so a block template still renders
	 * its singular branch, around the denial notice the_content() prints.
	 *
	 * @param \WP_Post $gated The denied post.
	 * @return void
	 */
	private function take_denied_post_from_loop( \WP_Post $gated ): void {
		global $wp_query;
		$never       = '0000-00-00 00:00:00';
		$placeholder = new \WP_Post(
			(object) array(
				'ID'                => 0,
				'post_author'       => 0,
				'post_date'         => $never,
				'post_date_gmt'     => $never,
				'post_modified'     => $never,
				'post_modified_gmt' => $never,
				'post_title'        => $this->filter_denied_title( (string) $gated->post_title, $gated ),
				'post_content'      => '',
				'post_excerpt'      => '',
				'post_status'       => 'publish',
				'comment_status'    => 'closed',
				'ping_status'       => 'closed',
				'post_password'     => '',
				'post_name'         => '',
				'post_parent'       => 0,
				'post_type'         => (string) $gated->post_type,
				'comment_count'     => 0,
				'filter'            => 'raw',
			)
		);

		$wp_query->posts      = array( $placeholder );
		$wp_query->post       = $placeholder;
		$wp_query->post_count = 1;
		$wp_query->rewind_posts();
		$GLOBALS['post'] = $placeholder; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the loop's current post is the stand-in, as the_post() would set it.
	}

	/**
	 * B1R-5 — no terms of the denied item, on the denied request, wherever a
	 * template asks for them by its id.
	 *
	 * @param mixed $terms   Terms, false or WP_Error.
	 * @param mixed $post_id Post ID.
	 * @return mixed
	 */
	public function filter_denied_terms( $terms = false, $post_id = 0 ) {
		if ( 0 !== $this->denied_post_id && absint( $post_id ) === $this->denied_post_id ) {
			return false;
		}
		return $terms;
	}

	/**
	 * FREE-B1 / B1R-3 / B1R-4 — answer the current request as a missing one: the
	 * main query is reset so no template has the gated item to print, and set
	 * to a 404 (status and no-cache headers too). An embed keeps its embed
	 * flag, so core renders its own embed-404 card; anything else (a feed, an
	 * attachment page) gets the theme's 404 page.
	 *
	 * @return void
	 */
	private function answer_as_missing(): void {
		global $wp_query;
		$embed = is_embed();
		$wp_query->init();
		$wp_query->is_embed = $embed;
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * B1R-4 — the gated document or FAQ a post stands for: itself, or the
	 * parent of an attachment, or 0 when neither is one of ours.
	 *
	 * @param int $post_id Post ID.
	 * @return int
	 */
	private function gating_item( int $post_id ): int {
		if ( $this->is_gated_item( $post_id ) ) {
			return $post_id;
		}
		if ( $post_id > 0 && 'attachment' === get_post_type( $post_id ) ) {
			$parent = (int) wp_get_post_parent_id( $post_id );
			return $this->is_gated_item( $parent ) ? $parent : 0;
		}
		return 0;
	}

	/**
	 * B1R-4 — an attachment of a gated item the viewer may not know links to
	 * its slug-less address (`?attachment_id=<id>`), not under the parent's
	 * slug. That address resolves as the attachment page, which check_access()
	 * answers as missing for that viewer.
	 *
	 * @param mixed $link    Attachment link.
	 * @param mixed $post_id Attachment ID.
	 * @return mixed
	 */
	public function filter_attachment_link( $link = '', $post_id = 0 ) {
		$post_id = absint( $post_id );
		$parent  = $this->gating_item( $post_id );
		if ( $parent > 0 && $parent !== $post_id && ! $this->viewer_may_know( $parent ) ) {
			return add_query_arg( 'attachment_id', $post_id, home_url( '/' ) );
		}
		return $link;
	}

	/**
	 * Whether the viewer may know an item: a gated document or FAQ, or an
	 * attachment of one (judged by its parent, as check_access() does, B1R-4).
	 * Any other post: true.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function viewer_may_know_item( int $post_id ): bool {
		$gating = $this->gating_item( $post_id );
		return 0 === $gating || $this->viewer_may_know( $gating );
	}

	/**
	 * FREE-B1 — whether the current viewer may learn that a post exists under
	 * its title: true for anything that is not one of our documents or FAQs,
	 * otherwise the predicate check_access() applies — the viewer may read it
	 * ({@see user_can_read_document()}), or holds a valid preview token for it.
	 * An attachment is judged by its parent through {@see viewer_may_know_item()}.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function viewer_may_know( int $post_id ): bool {
		if ( ! $this->is_gated_item( $post_id ) ) {
			return true;
		}
		return $this->viewer_may_read( $post_id ) || $this->has_valid_preview_token( $post_id );
	}

	/**
	 * {@see user_can_read_document()} for the current viewer.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function viewer_may_read( int $post_id ): bool {
		return $this->user_can_read_document( $post_id, get_current_user_id() );
	}

	/**
	 * Whether a post is one of our documents or FAQs.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function is_gated_item( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}
		$slugs = $this->get_slugs();
		return in_array( self::post_type_of( $post_id ), array( $slugs['document_cpt'], $slugs['faq_cpt'] ), true );
	}

	/**
	 * FREE-B1 — whether a document/FAQ may act as an oEmbed provider: it opens
	 * for a signed-out visitor, and for the requester.
	 *
	 * The signed-out condition matters because an embed is a copy: an editor
	 * who embeds a restricted document into a public page has its title card
	 * cached into that page and served to everyone who opens it.
	 *
	 * @param int $post_id Document or FAQ ID.
	 * @return bool
	 */
	private function is_embeddable( int $post_id ): bool {
		return $this->user_can_view_as( $post_id, 0 ) && $this->user_can_view( $post_id );
	}

	/**
	 * The address of an item that carries no slug: `?post_type=<type>&p=<id>`.
	 * It resolves as the item's singular view, where check_access() answers a
	 * denied viewer (D-1), and canonicalises to the permalink for one who may
	 * view it.
	 *
	 * @param int $post_id Document or FAQ ID.
	 * @return string
	 */
	private function slugless_url( int $post_id ): string {
		return add_query_arg(
			array(
				'post_type' => (string) get_post_type( $post_id ),
				'p'         => $post_id,
			),
			home_url( '/' )
		);
	}

	/**
	 * F-3 — the document or FAQ a link in content addresses, or 0, whatever its
	 * status ({@see Content_Link_Guard}).
	 *
	 * The href is made comparable first: the fragment is dropped, a
	 * protocol-relative or root-relative address takes the site's scheme and
	 * host (a root-relative path already carries any subdirectory), a
	 * query-only one is read against the home page, and the `www.` form of the
	 * site's host counts as the site. Other hosts, and relative paths, are not
	 * the site's. Then {@see gated_item_for_url()} resolves it (memoised). A
	 * scheduled, draft, pending or private item is not found by url_to_postid()
	 * for a viewer who may not read it, so its pretty permalink is also matched
	 * on the post type's rewrite slug.
	 *
	 * @param string $href Link address as written.
	 * @return int
	 */
	public function gated_item_for_link( string $href ): int {
		$href = trim( $href );
		$hash = strpos( $href, '#' );
		if ( false !== $hash ) {
			$href = substr( $href, 0, $hash );
		}
		if ( '' === $href ) {
			return 0;
		}
		$home_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$home_port = wp_parse_url( home_url(), PHP_URL_PORT );
		$authority = $home_host . ( is_int( $home_port ) ? ':' . $home_port : '' );
		$scheme    = (string) wp_parse_url( home_url(), PHP_URL_SCHEME );
		if ( str_starts_with( $href, '//' ) ) {
			$href = $scheme . ':' . $href;
		} elseif ( str_starts_with( $href, '/' ) ) {
			$href = $scheme . '://' . $authority . $href;
		} elseif ( str_starts_with( $href, '?' ) ) {
			$href = home_url( '/' ) . $href;
		}
		$host = wp_parse_url( $href, PHP_URL_HOST );
		if ( ! is_string( $host ) || '' === $host ) {
			return 0;
		}
		$bare = static fn( string $h ): string => str_starts_with( $h, 'www.' ) ? substr( $h, 4 ) : $h;
		if ( $bare( strtolower( $host ) ) !== $bare( $home_host ) ) {
			return 0;
		}
		// Address the site's own host, so url_to_postid() compares like with like.
		$href = (string) preg_replace( '#^([a-z][a-z0-9+.-]*://)[^/?]+#i', '${1}' . $authority, $href );

		$post_id = $this->gated_item_for_url( $href );
		if ( $post_id > 0 ) {
			return $post_id;
		}
		// B1R-4 — the slug-less attachment address of a gated item's file.
		$args = array();
		wp_parse_str( (string) wp_parse_url( $href, PHP_URL_QUERY ), $args );
		if ( isset( $args['attachment_id'] ) && is_string( $args['attachment_id'] ) ) {
			$attachment = absint( $args['attachment_id'] );
			return $this->gating_item( $attachment ) > 0 ? $attachment : 0;
		}
		return $this->gated_item_for_unpublished_path( $href );
	}

	/**
	 * F-3 — the gated document or FAQ a link target stands for: the target
	 * itself, or the parent of an attachment of one ({@see gating_item()}).
	 *
	 * @param int $post_id Target from {@see gated_item_for_link()}.
	 * @return int
	 */
	public function link_gate( int $post_id ): int {
		return $this->gating_item( $post_id );
	}

	/**
	 * A not-yet-public (or no-longer-public) document or FAQ by its pretty
	 * permalink: `<home path>/<rewrite slug>/<name>/`, or 0. A path one level
	 * deeper (`<name>/<file>/`) is the attachment page of a file uploaded to
	 * it, which url_to_postid() resolves to the attachment: that attachment is
	 * returned when its parent is gated ({@see link_gate()} judges it).
	 *
	 * @param string $url Same-site URL.
	 * @return int
	 */
	private function gated_item_for_unpublished_path( string $url ): int {
		$path      = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$home_path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		if ( '' !== $home_path ) {
			if ( ! str_starts_with( $path . '/', $home_path . '/' ) ) {
				return 0;
			}
			$path = trim( substr( $path, strlen( $home_path ) ), '/' );
		}
		if ( '' === $path ) {
			return 0;
		}
		$slugs = $this->get_slugs();
		foreach ( array( $slugs['document_cpt'], $slugs['faq_cpt'] ) as $type ) {
			$object = get_post_type_object( $type );
			$base   = $object && is_array( $object->rewrite ) && isset( $object->rewrite['slug'] ) ? trim( (string) $object->rewrite['slug'], '/' ) : '';
			if ( '' === $base || ! str_starts_with( $path, $base . '/' ) ) {
				continue;
			}
			$name  = substr( $path, strlen( $base ) + 1 );
			// get_page_by_path() also matches attachments, by their full path
			// under the parent.
			$found = '' !== $name ? get_page_by_path( $name, OBJECT, $type ) : null;
			if ( ! $found instanceof \WP_Post || 'trash' === $found->post_status ) {
				return 0;
			}
			if ( 'attachment' === $found->post_type ) {
				return $this->gating_item( (int) $found->ID ) > 0 ? (int) $found->ID : 0;
			}
			return $type === $found->post_type ? (int) $found->ID : 0;
		}
		return 0;
	}

	/**
	 * F-3 — {@see slugless_url()} for {@see Content_Link_Guard}; an attachment
	 * gets its `?attachment_id=<id>` address (B1R-4).
	 *
	 * @param int $post_id Document or FAQ ID.
	 * @return string
	 */
	public function slugless_link( int $post_id ): string {
		if ( 'attachment' === get_post_type( $post_id ) ) {
			return add_query_arg( 'attachment_id', $post_id, home_url( '/' ) );
		}
		return $this->slugless_url( $post_id );
	}

	/**
	 * FREE-B1 — the document/FAQ a same-site URL addresses, or 0.
	 *
	 * Resolved by url_to_postid() first (pretty permalinks, `?p=`), then by the
	 * post types' own query vars (`?<query_var>=<slug>`), which url_to_postid() does not
	 * resolve under plain permalinks.
	 *
	 * @param string $url URL.
	 * @return int
	 */
	private function gated_item_for_url( string $url ): int {
		if ( '' === $url ) {
			return 0;
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( is_string( $host ) && strtolower( $host ) !== strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ) {
			return 0;
		}

		// F-S48-04 — a URL embedded more than once in a request is resolved once.
		// The memo holds which item a URL addresses, never whether the viewer may
		// see it, and is tied to the posts `last_changed` value, which core moves
		// on every post write, so an item created, renamed or retyped mid-request
		// is resolved afresh.
		$salt = (string) wp_cache_get_last_changed( 'posts' );
		if ( $salt !== $this->url_item_salt ) {
			$this->url_item_memo = array();
			$this->url_item_salt = $salt;
		}
		if ( ! array_key_exists( $url, $this->url_item_memo ) ) {
			$this->url_item_memo[ $url ] = $this->resolve_gated_item_for_url( $url );
		}
		return $this->url_item_memo[ $url ];
	}

	/**
	 * {@see gated_item_for_url()} without the memo: the document/FAQ a same-site
	 * URL addresses, or 0.
	 *
	 * @param string $url Same-site URL.
	 * @return int
	 */
	private function resolve_gated_item_for_url( string $url ): int {
		$post_id = (int) url_to_postid( $url );
		if ( 0 === $post_id ) {
			$args = array();
			wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
			$slugs = $this->get_slugs();
			foreach ( array( $slugs['document_cpt'], $slugs['faq_cpt'] ) as $type ) {
				$object = get_post_type_object( $type );
				$var    = $object && is_string( $object->query_var ) ? $object->query_var : '';
				if ( '' !== $var && isset( $args[ $var ] ) && is_string( $args[ $var ] ) && '' !== $args[ $var ] ) {
					$found   = get_page_by_path( sanitize_title( $args[ $var ] ), OBJECT, $type );
					$post_id = $found instanceof \WP_Post ? (int) $found->ID : 0;
					break;
				}
			}
		}

		return $this->is_gated_item( $post_id ) ? $post_id : 0;
	}

	/**
	 * FREE-B1 — a gated document or FAQ is never an oEmbed provider unless it
	 * is open to a signed-out visitor and to the requester. 0 makes core's
	 * provider answer false and its REST route `/oembed/1.0/embed` a 404 that
	 * names nothing.
	 *
	 * Untyped on purpose, like the other public filter callbacks here.
	 *
	 * @param mixed $post_id Post ID the URL resolved to.
	 * @param mixed $url     Requested URL.
	 * @return int
	 */
	public function filter_oembed_request_post_id( $post_id = 0, $url = '' ): int {
		$post_id = absint( $post_id );
		if ( 0 === $post_id && is_string( $url ) ) {
			// Under plain permalinks url_to_postid() does not resolve a post
			// type's own `?<query_var>=<slug>` address; an open item is still a
			// provider there.
			$post_id = $this->gated_item_for_url( $url );
		}
		if ( $this->is_gated_item( $post_id ) && ! $this->is_embeddable( $post_id ) ) {
			return 0;
		}
		return $post_id;
	}

	/**
	 * FREE-B1 — no oEmbed discovery links (whose `url=` is the slug permalink)
	 * on the singular view of an item that is not an oEmbed provider.
	 *
	 * @param mixed $output Discovery link markup.
	 * @return string
	 */
	public function filter_oembed_discovery_links( $output = '' ): string {
		$output = is_scalar( $output ) ? (string) $output : '';
		if ( ! is_singular() ) {
			return $output;
		}
		$item    = get_post();
		$post_id = $item instanceof \WP_Post ? (int) $item->ID : (int) get_queried_object_id();
		if ( $this->is_gated_item( $post_id ) && ! $this->is_embeddable( $post_id ) ) {
			return '';
		}
		return $output;
	}

	/**
	 * FREE-B1 — an embed of a gated item cached into a page before it stopped
	 * being an oEmbed provider (core keeps a cached card when a refresh fails)
	 * renders as the plain link core prints for a URL it cannot embed, never
	 * as the cached title card.
	 *
	 * @param mixed $html Cached embed HTML.
	 * @param mixed $url  Embedded URL.
	 * @return mixed
	 */
	public function filter_cached_embed_html( $html = '', $url = '' ) {
		$url     = is_string( $url ) ? $url : '';
		$post_id = $this->gated_item_for_url( $url );
		if ( $post_id > 0 && ! $this->is_embeddable( $post_id ) ) {
			return sprintf( '<a href="%1$s">%2$s</a>', esc_url( $url ), esc_html( $url ) );
		}
		return $html;
	}

	/**
	 * FREE-B1 — core's canonical redirect never sends a viewer who may not see
	 * a document or FAQ to its slug.
	 *
	 * `?p=<id>` on a custom post type is a 404 query, so it never reaches
	 * check_access(): core's redirect_canonical() resolves the id and 301s to
	 * get_permalink(). Such a request is sent to the item's slug-less address
	 * instead, where check_access() answers it (D-1); the denied singular view
	 * itself is answered in place.
	 *
	 * B1R-1 — core's 404 name guess (redirect_guess_404_permalink()) matches
	 * `post_name LIKE '<name>%'`. Any redirect for a gated candidate, wherever
	 * it points, against a plain 404 for no candidate, is an oracle that
	 * rebuilds the slug one character at a time. A guessed gated candidate is
	 * therefore answered exactly as no candidate is: no redirect, the 404 stands.
	 *
	 * @param mixed $redirect_url  Redirect target.
	 * @param mixed $requested_url Requested URL (unused).
	 * @return mixed
	 */
	public function filter_redirect_canonical( $redirect_url = '', $requested_url = '' ) {
		unset( $requested_url );
		if ( ! is_string( $redirect_url ) || '' === $redirect_url ) {
			return $redirect_url;
		}

		$queried = is_singular() ? (int) get_queried_object_id() : 0;
		$by_id   = max( absint( get_query_var( 'p' ) ), absint( get_query_var( 'page_id' ) ) );
		// The guess runs on a 404 that named a slug and no id: the requester
		// supplied only a prefix, so the candidate is core's, not theirs.
		$guessed    = is_404() && 0 === $by_id && '' !== (string) get_query_var( 'name' );
		$candidates = array(
			$this->gated_item_for_url( $redirect_url ),
			$by_id,
			$queried,
		);
		foreach ( array_unique( array_filter( $candidates ) ) as $post_id ) {
			if ( $this->viewer_may_know( (int) $post_id ) ) {
				continue;
			}
			if ( $guessed || $queried === (int) $post_id ) {
				return false;
			}
			return $this->slugless_url( (int) $post_id );
		}

		return $redirect_url;
	}

	/**
	 * FREE-B1 — note the post an old slug resolved to, for
	 * {@see filter_old_slug_redirect_url()}. Returns it unchanged.
	 *
	 * @param mixed $post_id Post ID.
	 * @return mixed
	 */
	public function note_old_slug_target( $post_id = 0 ) {
		$this->old_slug_target = absint( $post_id );
		return $post_id;
	}

	/**
	 * FREE-B1 — a renamed document's old slug never 301s a viewer who may not
	 * see it to its current, title-derived permalink; they are sent to its
	 * slug-less address, where check_access() answers them (D-1).
	 *
	 * @param mixed $link Redirect target.
	 * @return mixed
	 */
	public function filter_old_slug_redirect_url( $link = '' ) {
		$post_id               = $this->old_slug_target;
		$this->old_slug_target = 0;
		if ( $post_id > 0 && ! $this->viewer_may_know( $post_id ) ) {
			return $this->slugless_url( $post_id );
		}
		return $link;
	}

	/**
	 * FREE-B1 — the neutral title of the denied item, on the denied request.
	 *
	 * Hooked to `single_post_title` (passes the post) and `the_title` (passes
	 * the id). An empty title stays empty: the document template already hides
	 * the theme's heading on a document view.
	 *
	 * @param mixed $title Title.
	 * @param mixed $post  Post object or ID.
	 * @return string
	 */
	public function filter_denied_title( $title = '', $post = 0 ): string {
		$title   = is_scalar( $title ) ? (string) $title : '';
		$post_id = $post instanceof \WP_Post ? (int) $post->ID : absint( $post );
		if ( '' === $title || 0 === $this->denied_post_id || $post_id !== $this->denied_post_id ) {
			return $title;
		}
		return $this->denied_label( $post_id );
	}

	/**
	 * FREE-B1 — no canonical URL (the slug permalink) for the denied item:
	 * rel_canonical() prints nothing for an empty one.
	 *
	 * @param mixed $canonical_url Canonical URL.
	 * @param mixed $post          Post.
	 * @return string
	 */
	public function filter_denied_canonical_url( $canonical_url = '', $post = null ): string {
		$canonical_url = is_string( $canonical_url ) ? $canonical_url : '';
		$post_id       = $post instanceof \WP_Post ? (int) $post->ID : absint( $post );
		if ( 0 !== $this->denied_post_id && $post_id === $this->denied_post_id ) {
			return '';
		}
		return $canonical_url;
	}

	/**
	 * F-4 — no shortlink for the denied item. wp_shortlink_wp_head() and
	 * wp_shortlink_header() ask for the queried object (id 0, context `query`);
	 * any other caller names the id.
	 *
	 * @param mixed $shortlink Short-circuit value (false to let core build it).
	 * @param mixed $id        Post ID, or 0 for the queried object.
	 * @param mixed $context   'post' or 'query'.
	 * @return mixed '' for the denied item, otherwise $shortlink unchanged.
	 */
	public function filter_denied_shortlink( $shortlink = false, $id = 0, $context = 'post' ) {
		if ( 0 === $this->denied_post_id ) {
			return $shortlink;
		}
		$id = absint( $id );
		if ( $id === $this->denied_post_id || ( 0 === $id && 'query' === $context ) ) {
			return '';
		}
		return $shortlink;
	}

	/**
	 * F-1 — the document or FAQ this request is refused, decided by the rule
	 * check_access() applies, or 0. SEO plugins build their head from the
	 * queried object, and some do so on `wp`, before check_access() runs on
	 * `template_redirect`, so this answers from `wp` on. An attachment, embed or
	 * feed of a gated item is answered as missing instead, so it is not one.
	 *
	 * @return int The refused post ID, or 0.
	 */
	public function denied_singular_id(): int {
		if ( 0 !== $this->denied_post_id ) {
			return $this->denied_post_id;
		}
		if ( ! did_action( 'wp' ) || is_admin() || is_attachment() || is_embed() || is_feed() ) {
			return 0;
		}
		$slugs = $this->get_slugs();
		if ( ! is_singular( array( $slugs['document_cpt'], $slugs['faq_cpt'] ) ) ) {
			return 0;
		}
		$post_id = (int) get_queried_object_id();
		return ( $post_id > 0 && ! $this->viewer_may_know( $post_id ) ) ? $post_id : 0;
	}

	/**
	 * F-1 — the neutral label a refused item goes by ("Restricted document" or
	 * "Restricted FAQ"), for SEO plugins that write their own titles.
	 *
	 * @param int $post_id The refused post ID.
	 * @return string
	 */
	public function denied_label( int $post_id ): string {
		return get_post_type( $post_id ) === $this->get_slugs()['faq_cpt']
			? __( 'Restricted FAQ', 'dantian-policy-management' )
			: __( 'Restricted document', 'dantian-policy-management' );
	}

	/**
	 * F10 — Return the future effective date (Y-m-d) blocking a non-privileged
	 * viewer, or '' when the denial is not effective-date related.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	private function get_pending_effective_date( int $post_id ): string {
		if ( self::current_user_bypasses_audience() || self::current_user_can_author() ) {
			return '';
		}
		$effective_from = (string) get_post_meta( $post_id, 'dpma_effective_from', true );
		if ( ! self::is_future_effective_date( $effective_from ) ) {
			return '';
		}
		// OOS-V1-3 — the notice confirms the document exists and promises it
		// "will be available to read then", so it is shown only to a viewer the
		// rest of the rule (confidentiality and audience) admits. Anyone else
		// gets the ordinary denial.
		$admitted = $this->evaluate_audience(
			$post_id,
			static fn(): bool => is_user_logged_in(),
			static fn(): bool => self::can_edit_item( $post_id, get_current_user_id(), 'current_user_can' ),
			static fn(): array => (array) wp_get_current_user()->roles
		);
		return $admitted ? $effective_from : '';
	}

	/**
	 * F10 — Render the "not yet effective" notice for a future-dated document.
	 *
	 * @param string $content Original content.
	 * @return string
	 */
	public function render_not_yet_effective( $content = '' ): string {
		// F6-06 — untyped on purpose: this is a PUBLIC filter callback and the
		// argument list belongs to every caller of apply_filters(), not to core.
		// `the_content` is among the most re-applied filters in the wild, and a
		// caller passing one argument or a non-string produced an uncatchable
		// TypeError — a white screen attributed to this plugin. Coerce here; the
		// return type stays, because that we do control.
		$content = is_scalar( $content ) ? (string) $content : '';
		// A stored Y-m-d is a day on the SITE's calendar: render it without shifting it
		// (strtotime() would take it as UTC midnight, one day early west of UTC); a value
		// that is not a real day prints as stored.
		$date_label = Clock::format_local_date(
			$this->pending_effective_from,
			(string) get_option( 'date_format', 'F j, Y' ),
			$this->pending_effective_from
		);

		$title   = __( 'Not Yet Effective', 'dantian-policy-management' );
		$message = sprintf(
			/* translators: %s: date the document becomes effective. */
			__( 'This document is not yet in effect. It becomes effective on %s and will be available to read then.', 'dantian-policy-management' ),
			$date_label
		);

		return sprintf(
			'<div class="dpma-access-denied dpma-surface dpma-not-yet-effective" role="status">
				<h2>%s</h2>
				<p>%s</p>
			</div>',
			esc_html( $title ),
			esc_html( $message )
		);
	}

	/**
	 * S1-1 — admit a document awaiting approval to go live to the owner's
	 * token preview, and to a signed-in reader named on it.
	 *
	 * A `pending` document's permalink is `?post_type=…&p=ID`, and WP_Query
	 * returns nothing for a non-public singular to an anonymous reader unless
	 * its status was requested. On the front-end main query only, for a
	 * `dpma_preview_version` request on a go-live candidate whose token is valid
	 * for THIS document, or whose viewer is named on it, `pending` is requested.
	 * Nothing else is widened, and no status is rewritten in memory. The named
	 * arm is the capability alone: being able to view a document's audience
	 * reaches nothing that is not published yet.
	 *
	 * @param \WP_Query $query Query.
	 */
	public function admit_initial_candidate_preview( $query ): void {
		if ( ! ( $query instanceof \WP_Query ) || is_admin() || ! $query->is_main_query() ) {
			return;
		}
		if ( '1' !== self::preview_version_from_request( $query ) ) {
			return;
		}

		$has_token = '' !== self::preview_token_from_request( $query );
		$post_id   = (int) $query->get( 'p' );
		$cpt     = Content_Keys::document();
		if ( $post_id <= 0 || get_post_type( $post_id ) !== $cpt ) {
			return;
		}

		if ( ! $this->is_go_live_candidate( $post_id ) ) {
			return;
		}

		if ( ! ( $has_token && $this->has_valid_preview_token( $post_id ) ) && ! current_user_can( Approver_Rule::CAP_READ_NAMED, $post_id ) ) {
			return;
		}

		$query->set( 'post_status', array( 'pending' ) );
	}

	/**
	 * Register the emailed preview link's args as public query vars.
	 *
	 * The link is opened without a session, so its args are read through the
	 * query like any other public query var. The token they carry is the
	 * credential and is verified by {@see self::has_valid_preview_token()}.
	 *
	 * @param array<int,string> $vars Public query vars.
	 * @return array<int,string>
	 */
	public function register_preview_query_vars( $vars ): array {
		$vars   = is_array( $vars ) ? $vars : array();
		$vars[] = 'dpma_preview_version';
		$vars[] = 'dpma_preview_token';
		return $vars;
	}

	/**
	 * A preview query var's value, sanitised.
	 *
	 * @param string         $name  Query var name.
	 * @param \WP_Query|null $query The query being parsed, or null for the main query.
	 * @return string '' when absent or not a string.
	 */
	private static function preview_query_var( string $name, ?\WP_Query $query ): string {
		$value = null !== $query ? $query->get( $name ) : get_query_var( $name );
		if ( ! is_string( $value ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $value ) );
	}

	/**
	 * The `dpma_preview_version` flag of the current request.
	 *
	 * @param \WP_Query|null $query The query being parsed, or null for the main query.
	 * @return string
	 */
	private static function preview_version_from_request( ?\WP_Query $query = null ): string {
		return self::preview_query_var( 'dpma_preview_version', $query );
	}

	/**
	 * The `dpma_preview_token` of the current request.
	 *
	 * @param \WP_Query|null $query The query being parsed, or null for the main query.
	 * @return string
	 */
	private static function preview_token_from_request( ?\WP_Query $query = null ): string {
		return self::preview_query_var( 'dpma_preview_token', $query );
	}

	/**
	 * Whether $post_id is awaiting approval to go live (Meta_Fields).
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	protected function is_go_live_candidate( int $post_id ): bool {
		return Meta_Fields::instance()->is_go_live_candidate( $post_id );
	}

	/**
	 * The read-only preview token for a pending-approval link.
	 *
	 * F22-07 — the emailed preview link used to carry the raw approval token, the
	 * same secret that authorises the approve and reject routes, so a preview URL
	 * left in a server log, a proxy log or browser history could approve a
	 * version. The preview link now carries this derived value instead: a keyed
	 * one-way hash of the STORED approval-token hash (which is all the server
	 * keeps), so it cannot be turned back into the approval token and the
	 * approval routes reject it (they hash what they are given and compare it to
	 * the stored hash).
	 *
	 * @param string $approval_token The raw approval token (what the email carries
	 *                               to the approve and reject routes).
	 * @return string
	 */
	public static function preview_token_for( string $approval_token ): string {
		return self::preview_token_from_stored_hash( wp_hash( $approval_token ) );
	}

	/**
	 * The preview token derived from a stored approval-token hash.
	 *
	 * @param string $stored_hash The `_dpma_pending_token` value (wp_hash of the raw token).
	 * @return string
	 */
	private static function preview_token_from_stored_hash( string $stored_hash ): string {
		return wp_hash( $stored_hash . '|preview' );
	}

	/**
	 * F4 — Validate a pending-approval preview token for a single document.
	 *
	 * The token is the credential here, so it is compared with hash_equals()
	 * against the stored per-document token and checked against its stored epoch
	 * expiry. Scope is intentionally narrow: it grants read-only preview of the
	 * one document whose token matches, on the front-end singular view only.
	 *
	 * Only the derived preview token the approval email carries is accepted
	 * (see {@see self::preview_token_for()}), read from the registered
	 * `dpma_preview_token` query var. The raw approval token never opens the
	 * preview: it reaches the approval routes only.
	 *
	 * The vars are read from the main query: every caller runs for the main
	 * request (template_redirect, the_content, or pre_get_posts on the main
	 * query, which is the global query at that point).
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public function has_valid_preview_token( int $post_id ): bool {
		if ( '1' !== self::preview_version_from_request() ) {
			return false;
		}

		$token = self::preview_token_from_request();
		if ( '' === $token ) {
			return false;
		}

		$stored = (string) get_post_meta( $post_id, '_dpma_pending_token', true );
		// The stored value is wp_hash( approval token ); the preview token is
		// derived one-way from that stored hash.
		if ( '' === $stored || ! hash_equals( self::preview_token_from_stored_hash( $stored ), $token ) ) {
			return false;
		}

		$expiry = (int) get_post_meta( $post_id, '_dpma_pending_token_expiry', true );
		return $expiry > 0 && time() <= $expiry;
	}

	/**
	 * D-2 (2026-10-26) — whether the current viewer may be shown a post's title.
	 *
	 * A document's or FAQ's title is classified metadata: every list, picker,
	 * CSV, JSON island and AJAX response that names one follows the view rule
	 * ({@see user_can_view()}), which already admits the audience bypass and a
	 * user who can edit the item, plus the reader named on it
	 * ({@see user_can_read_document()}), so their queues and mail name what they
	 * were named on. There are no in-code opt-outs. A post that is not one of the
	 * plugin's documents or FAQs is not gated here.
	 *
	 * Public: the listing, export and mail surfaces share this rule.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function user_can_see_title( int $post_id ): bool {
		if ( $post_id <= 0 || self::current_user_bypasses_audience() || ! $this->is_gated_item( $post_id ) ) {
			return true;
		}
		return $this->viewer_may_read( $post_id );
	}

	/**
	 * D-2 — the neutral label shown in place of a title the viewer may not see.
	 *
	 * It names the ID, not the title, so a surface that must keep the item (a
	 * linked relation, a ranked row) still tells it apart from the others and
	 * a save never drops it silently.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Document or FAQ ID.
	 * @return string Translated plain text (escape at output).
	 */
	public function masked_title( int $post_id ): string {
		if ( self::post_type_of( $post_id ) === $this->get_slugs()['faq_cpt'] ) {
			/* translators: %d: FAQ ID. */
			return sprintf( __( 'Restricted FAQ #%d', 'dantian-policy-management' ), $post_id );
		}
		/* translators: %d: document ID. */
		return sprintf( __( 'Restricted document #%d', 'dantian-policy-management' ), $post_id );
	}

	/**
	 * D0093 — the neutral label for a document that no longer exists.
	 *
	 * In the viewer's language, at render: a stored label would fix one language
	 * into the evidence and read as a recovered title.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Document ID.
	 * @return string Translated plain text (escape at output).
	 */
	public function deleted_title( int $id ): string {
		/* translators: %d: document ID. */
		return sprintf( __( 'Deleted document (ID %d)', 'dantian-policy-management' ), $id );
	}

	/**
	 * D0093 — what to print for each stored record that names a document.
	 *
	 * A title stored on a record is a new carrier of the document's name, so it goes
	 * out only through here, and being stored grants nothing:
	 *
	 * 1. The post exists (a trashed one included): the view rule decides
	 *    ({@see user_can_see_title()}, or {@see user_can_see_title_as()} for
	 *    `$user_id`). Refused, the mask, and the stored title is never returned.
	 *    Allowed, the stored title, or the live one when none is stored.
	 * 2. The post is gone: nothing is left to ask, and {@see user_can_see_title()}
	 *    would call it not gated, so the rule fails closed (D0055). The stored title
	 *    goes only to the current viewer's audience bypass. Anyone else, every
	 *    `$user_id` call, and a record with no stored title get
	 *    {@see deleted_title()}.
	 *
	 * The caller prints no permalink when `masked` or `deleted` is set: the slug is
	 * derived from the title (D0056), and a gone post has none.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int|string, array{document_id:int, title:?string}> $records Records, with the title each stores (raw), null for none.
	 * @param int|null                                                 $user_id User the title is shown to; null for the current viewer.
	 * @return array<int|string, array{title:string, masked:bool, deleted:bool}> By the records' keys: plain text (escape at output).
	 */
	public function record_titles( array $records, ?int $user_id = null ): array {
		$ids = array_values( array_unique( array_filter( array_map( static fn( array $record ): int => (int) $record['document_id'], $records ), static fn( int $id ): bool => $id > 0 ) ) );

		$live   = self::stored_titles_for( $ids );
		$viewer = null === $user_id;
		// Primes what the view rule reads, for every record below.
		$live_titles = $viewer ? $this->titles_for_viewer( array_keys( $live ), $live ) : array();

		$visible = array();
		$answers = array();
		foreach ( $records as $key => $record ) {
			$id     = (int) $record['document_id'];
			$stored = (string) ( $record['title'] ?? '' );

			if ( ! array_key_exists( $id, $live ) ) {
				$named           = '' !== $stored && $viewer && self::current_user_bypasses_audience();
				$answers[ $key ] = array(
					'title'   => $named ? self::plain_title( $stored ) : $this->deleted_title( $id ),
					'masked'  => ! $named,
					'deleted' => true,
				);
				continue;
			}

			if ( ! isset( $visible[ $id ] ) ) {
				$visible[ $id ] = $viewer ? $this->user_can_see_title( $id ) : $this->user_can_see_title_as( $id, (int) $user_id );
			}
			if ( ! $visible[ $id ] ) {
				$answers[ $key ] = array(
					'title'   => $this->masked_title( $id ),
					'masked'  => true,
					'deleted' => false,
				);
				continue;
			}

			if ( '' !== $stored ) {
				$title = self::plain_title( $stored );
			} else {
				$title = $viewer ? $live_titles[ $id ] : $this->title_for_user( $id, (int) $user_id );
			}
			$answers[ $key ] = array(
				'title'   => $title,
				'masked'  => false,
				'deleted' => false,
			);
		}

		return $answers;
	}

	/**
	 * D-2 — a post's title for the current viewer, as plain text.
	 *
	 * The stored title, stripped of tags and entity-decoded through the one
	 * JSON-text decoder, {@see Json_Text} (XD-php-015): correct for a JSON field the
	 * client writes with `textContent`, a CSV cell and a canvas label, and for
	 * HTML once the caller escapes it. A title the viewer may not see
	 * ({@see user_can_see_title()}) is {@see masked_title()} instead. An
	 * untitled post returns ''; the caller picks its own fallback.
	 *
	 * Public: the listing, export and admin surfaces share this rule. A caller naming
	 * many posts uses {@see titles_for_viewer()}, which primes what this reads.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID.
	 * @return string Plain text (escape at output).
	 */
	public function title_for_viewer( int $post_id ): string {
		if ( ! $this->user_can_see_title( $post_id ) ) {
			return $this->masked_title( $post_id );
		}
		return self::plain_title( (string) get_post_field( 'post_title', $post_id ) );
	}

	/**
	 * D0067 — a post's title for a given user, as plain text: the answer
	 * {@see title_for_viewer()} gives, asked on that user's behalf.
	 *
	 * For a surface that names a document or FAQ to someone other than the
	 * requester — a mail's recipient, a privacy export's data subject — so the
	 * title follows what THEY may read ({@see user_can_read_document()}), never
	 * what the sender, the cron run or the exporting admin may. A gated item they
	 * may not read is {@see masked_title()}; a post that is not one of the plugin's
	 * documents or FAQs is not gated. For the current user it is
	 * title_for_viewer() itself, so the `dpma_user_bypasses_audience` filter
	 * applies exactly as there.
	 *
	 * Public: the privacy export and mail surfaces name a document through it.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID (0 = a signed-out visitor).
	 * @return string Plain text (escape at output).
	 */
	public function title_for_user( int $post_id, int $user_id ): string {
		if ( get_current_user_id() === $user_id ) {
			return $this->title_for_viewer( $post_id );
		}
		if ( ! $this->user_can_see_title_as( $post_id, $user_id ) ) {
			return $this->masked_title( $post_id );
		}
		return self::plain_title( (string) get_post_field( 'post_title', $post_id ) );
	}

	/**
	 * D0067 — whether a given user may be shown a post's title: the answer
	 * {@see user_can_see_title()} gives, asked on that user's behalf, and the
	 * rule {@see title_for_user()} applies.
	 *
	 * For a surface that prints a title it holds itself rather than the post's
	 * current one — a privacy export's stored historical titles (a version
	 * snapshot's, a kept revision's) — so it masks them exactly when the live
	 * title would be. A post that is not one of the plugin's documents or FAQs
	 * is not gated; for the current user it is user_can_see_title() itself.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID (0 = a signed-out visitor).
	 * @return bool
	 */
	public function user_can_see_title_as( int $post_id, int $user_id ): bool {
		if ( get_current_user_id() === $user_id ) {
			return $this->user_can_see_title( $post_id );
		}
		return ! $this->is_gated_item( $post_id ) || $this->user_can_read_document( $post_id, $user_id );
	}

	/**
	 * A stored title as plain text: tags stripped, entities decoded through {@see Json_Text}.
	 *
	 * @param string $title Title as displayed (after the `post_title` filters).
	 * @return string
	 */
	private static function plain_title( string $title ): string {
		return Json_Text::plain( wp_strip_all_tags( $title ) );
	}

	/**
	 * Stored `post_title` for posts a caller's own query already chose.
	 *
	 * F-S51-01 / S19-02 — the title projection {@see titles_for_viewer()} takes as
	 * `$known_titles`, for a list that needs titles and not whole post rows. It
	 * reads what the IDs name and decides nothing: the helper still applies the view
	 * rule and the `post_title` display filters to what it is given. An ID with no
	 * post row is left out.
	 *
	 * Not API: Free's ids-only lists share it.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int,string> Post ID => stored title (raw).
	 */
	public static function stored_titles_for( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads only (ID, post_title) for IDs a query just returned, which WP_Query cannot project without hydrating full rows; the callers memoise the answer for the request.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ID, post_title FROM %i WHERE ID IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')',
				array_merge( array( $wpdb->posts ), $ids )
			),
			ARRAY_A
		);

		$titles = array();
		foreach ( (array) $rows as $row ) {
			$titles[ (int) $row['ID'] ] = (string) $row['post_title'];
		}
		return $titles;
	}

	/**
	 * D-2 — {@see title_for_viewer()} for many posts.
	 *
	 * Loads the post rows not yet cached in one query and, for a viewer the
	 * audience bypass does not cover, the gate meta in one more
	 * ({@see prime_gate_meta()}), so each answer reads memory. Every ID is kept:
	 * a hidden one is masked, never dropped.
	 *
	 * F-S51-01 / S63-01 — a caller that already holds the stored titles (it ran an
	 * ids-only candidate query and read `ID, post_title` for them, rather than
	 * hydrating every full post row) passes them as `$known_titles`, and those posts
	 * are not loaded, for any viewer. They must be the titles as stored now: a copy
	 * from a cache can outlive the post, and a formatted one would be formatted twice.
	 * Being known grants nothing. For a viewer the audience bypass does not cover,
	 * the gate still decides each ID, on the gate meta and on the type and author
	 * read for it ({@see prime_post_columns()}), and a hidden post is masked. A title
	 * is still read through the `post_title` display filters and {@see Json_Text}, so
	 * the answer is the one {@see title_for_viewer()} gives.
	 *
	 * @since 1.0.0
	 *
	 * @param int[]                  $post_ids     Post IDs, in display order.
	 * @param array<int,string>|null $known_titles Stored `post_title` by post ID, when the caller already read them.
	 * @return array<int,string> Post ID => plain-text title or mask, in the given order (duplicates and non-positive IDs dropped).
	 */
	public function titles_for_viewer( array $post_ids, ?array $known_titles = null ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $ids ) {
			return array();
		}

		$bypass = self::current_user_bypasses_audience();
		$known  = $known_titles ?? array();

		$unread = array_values( array_filter( $ids, static fn( int $id ): bool => ! array_key_exists( $id, $known ) ) );
		if ( array() !== $unread ) {
			_prime_post_caches( $unread, false, false );
		}
		if ( ! $bypass ) {
			$this->prime_gate_meta( $ids );
			// After the gate meta, whose SELECT already brought most of these columns.
			$this->prime_post_columns( array_values( array_diff( $ids, $unread ) ) );
		}

		$titles = array();
		foreach ( $ids as $id ) {
			if ( array_key_exists( $id, $known ) && $this->user_can_see_title( $id ) ) {
				$titles[ $id ] = self::plain_title( (string) sanitize_post_field( 'post_title', $known[ $id ], $id, 'display' ) );
				continue;
			}
			$titles[ $id ] = $this->title_for_viewer( $id );
		}
		return $titles;
	}

	/**
	 * D0067 — {@see titles_for_viewer()} in the order a list prints them, each
	 * with whether it is the mask.
	 *
	 * The one owner of the rule that keeps a masked entry's position from leaking:
	 * masked entries come after the visible ones, by ID, because in an A-Z list
	 * their place would otherwise say where the hidden title sorts. Every ID is
	 * kept. A surface may also need `masked` to drop a permalink, whose slug is
	 * derived from the title (D0056).
	 *
	 * @since 1.0.0
	 *
	 * @param int[]                  $post_ids     Post IDs, in display order.
	 * @param array<int,string>|null $known_titles Stored titles by ID the caller already holds ({@see titles_for_viewer()}).
	 * @return array<int, array{title:string, masked:bool}> Post ID => plain-text title or mask, and whether it is the mask.
	 */
	public function titles_masked_last( array $post_ids, ?array $known_titles = null ): array {
		$shown  = array();
		$masked = array();

		foreach ( $this->titles_for_viewer( $post_ids, $known_titles ) as $id => $title ) {
			if ( $this->user_can_see_title( (int) $id ) ) {
				$shown[ (int) $id ] = array(
					'title'  => $title,
					'masked' => false,
				);
			} else {
				$masked[ (int) $id ] = array(
					'title'  => $title,
					'masked' => true,
				);
			}
		}
		ksort( $masked );

		return $shown + $masked;
	}

	/**
	 * Check if user can view a specific document.
	 *
	 * Per-request memoised, keyed by post_id AND the current user id, so a
	 * code path that switches the current user mid-request (e.g. via
	 * wp_set_current_user()) still gets a fresh answer for that user rather
	 * than a stale result cached under a different user. Eliminates
	 * redundant meta reads when the cold-cache visibility fallback loops
	 * over many documents for the same user.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function user_can_view( int $post_id ): bool {
		$key = $post_id . '|' . get_current_user_id();
		if ( ! array_key_exists( $key, self::$can_view_memo ) ) {
			self::$can_view_memo[ $key ] = $this->resolve_user_can_view( $post_id );
		}
		return self::$can_view_memo[ $key ];
	}

	/**
	 * Whether a given user — not necessarily the current one — may view a
	 * document (F-S12-02).
	 *
	 * The same rule as {@see user_can_view()}, evaluated with the user's own
	 * roles and capabilities, so a path that runs for someone other than the
	 * requester (cron reminders, the batch outstanding lists, the obligation
	 * predicate {@see Acknowledgements::user_must_acknowledge()}) can ask what
	 * that user would be shown. For the current user it is user_can_view()
	 * itself.
	 *
	 * The `dpma_user_bypasses_audience` filter is applied only for the current
	 * user: it carries no user argument, and a callback that asks
	 * current_user_can() would answer for the requester (in cron, nobody), not
	 * for this user. Another user bypasses on the capabilities the filter's
	 * default is built from, `manage_options` or `dpma_view_all_documents`.
	 *
	 * Batch callers prime the gate meta first ({@see prime_gate_meta()}) and
	 * the users (cache_users()), so each answer reads memory; a caller that
	 * narrows a whole audience uses {@see filter_viewers()}.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID (0 = a signed-out visitor).
	 * @return bool
	 */
	public function user_can_view_as( int $post_id, int $user_id ): bool {
		if ( get_current_user_id() === $user_id ) {
			return $this->user_can_view( $post_id );
		}

		$key = $post_id . '|' . $user_id . '|as';
		if ( ! array_key_exists( $key, self::$can_view_memo ) ) {
			self::$can_view_memo[ $key ] = $this->resolve_user_can_view_as( $post_id, $user_id );
		}
		return self::$can_view_memo[ $key ];
	}

	/**
	 * Whether a user may read ONE document: the view rule, or being named on it
	 * ({@see Approver_Rule::CAP_READ_NAMED}), so nobody is asked to sign what they
	 * cannot read (D0078).
	 *
	 * For single-document surfaces only: the document's own page and REST item, the
	 * title that names it, and a decision on it. The view rule itself stays as it
	 * is, because {@see filter_viewers()} sizes acknowledgement audiences and the
	 * KPIs, and the listing SQL must agree with it, so being named adds no
	 * obligation and no row to a list or a search. The approvals queue is not a
	 * listing: it scans with {@see self::ROW_CHECKED_SCAN} and asks this of each row.
	 *
	 * An OR, so a future effective date does not refuse a named reader. The named
	 * arm runs only for users the view rule refused, and has no memo: a change to
	 * who is named needs no invalidation here. It grants reading alone: nothing
	 * maps it to `edit_post`.
	 *
	 * Public: the surfaces that name a recipient share this rule.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID (0 = a signed-out visitor).
	 * @return bool
	 */
	public function user_can_read_document( int $post_id, int $user_id ): bool {
		return $this->user_can_view_as( $post_id, $user_id )
			|| ( $user_id > 0 && user_can( $user_id, Approver_Rule::CAP_READ_NAMED, $post_id ) );
	}

	/**
	 * The users among $user_ids who may view a document — the set form of
	 * {@see user_can_view_as()} (F-S12-02).
	 *
	 * The obligation surfaces that size an audience at once (the required
	 * audience behind the compliance KPIs, the outstanding lists and the
	 * reminder recipients) narrow it here, so they apply the same view rule
	 * as {@see Acknowledgements::user_must_acknowledge()}.
	 *
	 * The rule only ever widens with sign-in, authoring and roles, so the
	 * document is first asked once on behalf of the least-privileged account
	 * (signed in, no role, cannot author). When that account may view it — a
	 * public document in effect, or an Internal Use or unclassified one with no
	 * audience roles — every account
	 * may, and no user is loaded.
	 *
	 * Otherwise the members the document's Target Audience admits by role are
	 * found from their stored roles alone ({@see admitted_by_stored_roles()}):
	 * the role arm only ever admits, so a member it admits is shown the document
	 * whatever their capabilities, and is never loaded (P-S26-01). Every other
	 * member is answered exactly as {@see user_can_view_as()} answers, by their
	 * capabilities — a user granted access only through a `user_has_cap` or
	 * `map_meta_cap` filter still counts. Those users alone are primed, in one
	 * cache_users() call, and each is answered from memory without a per-pair
	 * memo entry, so a large audience does not grow the request memo.
	 *
	 * A caller looping over many documents primes their meta first
	 * (update_meta_cache(), as Audience::get_target_user_ids_bulk() does, or
	 * {@see prime_gate_meta()}).
	 *
	 * @param int   $post_id  Post ID.
	 * @param int[] $user_ids IDs of existing accounts.
	 * @return int[] The IDs of those who may view it, in the given order.
	 */
	public function filter_viewers( int $post_id, array $user_ids ): array {
		$user_ids = array_values( array_map( 'intval', $user_ids ) );
		if ( array() === $user_ids ) {
			return array();
		}

		if ( $this->evaluate_view(
			$post_id,
			static fn(): bool => true,
			static fn(): bool => false,
			static fn(): array => array(),
			static fn(): bool => false
		) ) {
			return $user_ids;
		}

		$admitted  = $this->admitted_by_stored_roles( $post_id, $user_ids );
		$remainder = array();
		foreach ( $user_ids as $user_id ) {
			if ( ! isset( $admitted[ $user_id ] ) ) {
				$remainder[ $user_id ] = $user_id;
			}
		}
		if ( array() !== $remainder ) {
			cache_users( array_values( $remainder ) );
		}

		$current = get_current_user_id();
		$viewers = array();
		foreach ( $user_ids as $user_id ) {
			if ( isset( $admitted[ $user_id ] ) ) {
				$can_view = true;
			} elseif ( $current === $user_id ) {
				$can_view = $this->user_can_view( $post_id );
			} else {
				$can_view = $this->resolve_user_can_view_as( $post_id, $user_id );
			}
			if ( $can_view ) {
				$viewers[] = $user_id;
			}
		}
		return $viewers;
	}

	/**
	 * P-S26-01 — the members of $user_ids whom a document's Target Audience
	 * admits by role, found from their stored roles without loading them.
	 *
	 * For an existing account other than the current user,
	 * {@see resolve_user_can_view_as()} is: the audience bypass, OR (once the
	 * document is in effect) the Target Audience admitting the account's roles,
	 * OR the account being able to edit the item. The middle arm alone already
	 * answers "yes", and it reads nothing but the roles, so a member it admits
	 * is a viewer whatever their capabilities, dynamic ones included. The roles
	 * are derived as WP_User::get_role_caps() derives them: the keys of the
	 * site's `{prefix}capabilities` user meta (its first row, as
	 * get_user_meta( $id, $key, true ) returns) that are registered roles. They
	 * are read in one narrow SELECT per chunk, joined to the users table so a
	 * stray meta row of a deleted account admits no one, and the audience rule
	 * itself ({@see target_audience_admits()}) is asked once per distinct role
	 * set. Nobody is ever refused here: a member not admitted is answered by
	 * the exact per-user path.
	 *
	 * Nobody is admitted, and nothing is read, when the document is not yet in
	 * effect (the rule then asks an authoring capability first), when no role
	 * at all could be admitted (missing audience state, or a fail-closed level
	 * with no audience roles), or when a `get_user_metadata` filter is hooked,
	 * because the stored row is then not necessarily what WP_User would read.
	 * The current user is left to {@see user_can_view()}.
	 *
	 * @param int   $post_id  Post ID.
	 * @param int[] $user_ids User IDs.
	 * @return array<int,true> The admitted IDs, as keys.
	 */
	private function admitted_by_stored_roles( int $post_id, array $user_ids ): array {
		if ( self::is_future_effective_date( (string) $this->gate_meta( $post_id, 'dpma_effective_from' ) ) ) {
			return array();
		}

		// A hooked get_user_metadata may change what a stored-role read returns, so
		// the per-user path answers for everyone (checked before any role lookup).
		if ( has_filter( 'get_user_metadata' ) ) {
			return array();
		}

		// Whether any role set at all could be admitted: the rule is asked once
		// with every registered role, which it reads only for an audience of roles.
		$confidentiality = (string) $this->gate_meta( $post_id, 'dpma_confidentiality' );
		$could_admit     = $this->target_audience_admits(
			$post_id,
			$confidentiality,
			static fn(): bool => true,
			static fn(): array => array_map( 'strval', array_keys( (array) wp_roles()->role_names ) )
		);
		if ( ! $could_admit ) {
			return array();
		}

		$role_names = (array) wp_roles()->role_names;

		$current  = get_current_user_id();
		$verdicts = array();
		$admitted = array();
		foreach ( self::stored_roles( array_diff( $user_ids, array( $current ) ), $role_names ) as $user_id => $roles ) {
			sort( $roles );
			$signature = implode( ',', $roles );
			if ( ! isset( $verdicts[ $signature ] ) ) {
				$verdicts[ $signature ] = $this->target_audience_admits(
					$post_id,
					$confidentiality,
					static fn(): bool => true,
					static fn(): array => $roles
				);
			}
			if ( $verdicts[ $signature ] ) {
				$admitted[ $user_id ] = true;
			}
		}
		return $admitted;
	}

	/**
	 * S22-03 — each account's primary role on the current site: the first of its
	 * stored roles, as `reset( WP_User::$roles )` gives it, without loading the
	 * account.
	 *
	 * Read through {@see stored_roles()}, so the order is the stored order (never
	 * sorted) and a repeated read in the request is a memo hit. An account with no
	 * role, no `{prefix}capabilities` row, or no users row is absent: the caller
	 * names it. Returns null, and reads nothing, when a `get_user_metadata` filter
	 * is hooked, because the stored row is then not necessarily what WP_User would
	 * read; the caller falls back to loading the accounts.
	 *
	 * @param int[] $user_ids User IDs.
	 * @return array<int,string>|null user_id => primary role key, or null to stand down.
	 */
	public static function primary_roles( array $user_ids ): ?array {
		if ( has_filter( 'get_user_metadata' ) ) {
			return null;
		}

		$primary = array();
		foreach ( self::stored_roles( $user_ids, (array) wp_roles()->role_names ) as $user_id => $roles ) {
			if ( array() !== $roles ) {
				$primary[ $user_id ] = (string) reset( $roles );
			}
		}
		return $primary;
	}

	/**
	 * P-S26-01 — each existing account's roles on the current site, from its
	 * `{prefix}capabilities` user meta alone: no users row beyond the join, no
	 * other meta, no user cache.
	 *
	 * An account with no such row (no role on this site) is absent from the
	 * result; one whose row is not an array has no roles, as in WP_User.
	 *
	 * S59-01 — held for the request ({@see self::$stored_roles_memo}): only the
	 * accounts not yet held are read, so a loop over documents with one audience
	 * reads it once.
	 *
	 * @param int[]                $user_ids   User IDs.
	 * @param array<string,string> $role_names The registered roles, `role => name` (WP_Roles::$role_names).
	 * @return array<int,string[]> user_id => role keys, in stored order.
	 */
	private static function stored_roles( array $user_ids, array $role_names ): array {
		global $wpdb;

		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( array() === $user_ids ) {
			return array();
		}

		$bucket  = md5( implode( ',', array_keys( $role_names ) ) );
		$missing = array_keys( array_diff_key( array_flip( $user_ids ), self::$stored_roles_memo[ $bucket ] ?? array() ) );

		$cap_key = $wpdb->get_blog_prefix() . 'capabilities';
		$read    = array();
		foreach ( array_chunk( $missing, 1000 ) as $chunk ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One meta key of the given accounts; core can only prime every meta row of a user. Held in a request memo, dropped on a capabilities write.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT m.user_id, m.meta_value FROM %i AS m INNER JOIN %i AS u ON u.ID = m.user_id WHERE m.meta_key = %s AND m.user_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY m.umeta_id ASC',
					array_merge( array( $wpdb->usermeta, $wpdb->users, $cap_key ), $chunk )
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			foreach ( $rows as $row ) {
				$user_id = (int) $row->user_id;
				if ( isset( $read[ $user_id ] ) ) {
					continue;
				}
				$caps             = maybe_unserialize( $row->meta_value );
				$read[ $user_id ] = array();
				if ( ! is_array( $caps ) ) {
					continue;
				}
				foreach ( array_keys( $caps ) as $cap ) {
					if ( isset( $role_names[ $cap ] ) ) {
						$read[ $user_id ][] = (string) $cap;
					}
				}
			}
		}

		foreach ( $missing as $user_id ) {
			self::$stored_roles_memo[ $bucket ][ $user_id ] = $read[ $user_id ] ?? false;
		}

		$roles = array();
		foreach ( $user_ids as $user_id ) {
			$held = self::$stored_roles_memo[ $bucket ][ $user_id ];
			if ( false !== $held ) {
				$roles[ $user_id ] = $held;
			}
		}
		return $roles;
	}

	/**
	 * OOS-PERF-16 — load the meta the access predicate reads for many documents
	 * in one narrow query, instead of priming core's whole post-meta cache.
	 *
	 * Core's meta cache is all-keys-per-object, so priming it for the portal's
	 * 500 documents so that {@see resolve_user_can_view()} can read three keys
	 * also loaded every other row (the changelog blobs included). This primes
	 * {@see gate_meta_keys()} into the keyed request memo instead
	 * ({@see prime_meta_keys()}): one prepared SELECT for the ids not yet primed.
	 * The predicate reads them through get_post_meta() ({@see gate_meta()}), and
	 * core's `get_post_metadata` short-circuit hands the read to
	 * {@see answer_primed_meta()}, so an earlier filter on that hook still wins
	 * and a post or key outside the prime is core's, as before.
	 *
	 * D-8 — the audience is a term list: its relationship cache
	 * is primed for every id ({@see Audience_Store::prime()}), and the meta read
	 * narrows to the two keys still in meta, so the audience key of these posts is
	 * never marked primed and a read of it stays with core.
	 *
	 * Public: the listing and shortcode surfaces call it before they ask the predicate.
	 *
	 * @param int[] $ids Post IDs the predicate is about to be asked about.
	 * @return void
	 */
	public function prime_gate_meta( array $ids ): void {
		Audience_Store::prime( array_map( 'intval', $ids ) );

		$this->prime_meta_keys( $ids, self::gate_meta_keys() );
	}

	/**
	 * F-S48-01 — {@see prime_gate_meta()} for any set of keys, for the batch
	 * callers whose predicate reads other meta than the three gate keys (the
	 * acknowledgement obligation: {@see Acknowledgements::ACK_PREDICATE_META_KEYS}).
	 *
	 * The same narrow SELECT, with the same rules about a warm core cache and a
	 * persistent object cache, into a separate request memo. The memo is consulted
	 * through the `get_post_metadata` short-circuit ({@see answer_primed_meta()}),
	 * so the code that reads these keys keeps calling get_post_meta() and is
	 * answered from the memo for a primed post and key, in either read form, and
	 * by core for anything else. A key outside the set, a post outside the batch,
	 * or a read of every key of a post is core's, uncached as before: missing a key
	 * costs a query, it never answers wrongly. The memo is dropped per post and key
	 * on a write, and entirely on a site switch.
	 *
	 * @param int[]    $ids  Post IDs the batch is about to ask about.
	 * @param string[] $keys Meta keys the batch reads.
	 * @return void
	 */
	public function prime_meta_keys( array $ids, array $keys ): void {
		$keys = array_values( array_unique( array_filter( array_map( 'strval', $keys ), static fn( string $key ): bool => '' !== $key ) ) );
		if ( array() === $keys ) {
			return;
		}

		$candidates = array();
		foreach ( $ids as $id ) {
			$id = (int) $id;
			if ( $id <= 0 ) {
				continue;
			}
			foreach ( $keys as $key ) {
				if ( ! isset( self::$keyed_meta_primed[ $id ][ $key ] ) ) {
					$candidates[ $id ] = $id;
					break;
				}
			}
		}

		foreach ( $this->read_keyed_meta( array_values( $candidates ), $keys ) as $post_id => $read ) {
			foreach ( $keys as $key ) {
				unset( self::$keyed_meta_memo[ $post_id ][ $key ], self::$keyed_meta_extra[ $post_id ][ $key ] );
				if ( array_key_exists( $key, $read['values'] ) ) {
					self::$keyed_meta_memo[ $post_id ][ $key ] = $read['values'][ $key ];
				}
				if ( isset( $read['extra'][ $key ] ) ) {
					self::$keyed_meta_extra[ $post_id ][ $key ] = $read['extra'][ $key ];
				}
				self::$keyed_meta_primed[ $post_id ][ $key ] = true;
			}
			self::$keyed_meta_type[ $post_id ]   = $read['type'];
			self::$keyed_meta_author[ $post_id ] = $read['author'];
		}
	}

	/**
	 * S63-01 — read the type and author of the posts no prime has read yet, so the
	 * gate needs no post row for them ({@see post_type_of()}, {@see post_columns()}).
	 *
	 * {@see prime_meta_keys()} fills the same memos, but {@see read_keyed_meta()}
	 * leaves a post whose meta core already holds to core, and such a post would
	 * then load its full row for the two columns. Only the columns are kept: core
	 * stays the source of that post's meta. An ID with no post row is not memoised,
	 * so it reads through core as before.
	 *
	 * @param int[] $ids Post IDs.
	 * @return void
	 */
	private function prime_post_columns( array $ids ): void {
		$unread = array_values( array_filter( $ids, static fn( int $id ): bool => ! isset( self::$keyed_meta_type[ $id ] ) ) );

		foreach ( $this->select_keyed_meta( $unread, self::gate_meta_keys() ) as $post_id => $read ) {
			self::$keyed_meta_type[ $post_id ]   = $read['type'];
			self::$keyed_meta_author[ $post_id ] = $read['author'];
		}
	}

	/**
	 * The `get_post_metadata` short-circuit: answer a read of a key
	 * {@see prime_meta_keys()} loaded for that post from the memo.
	 *
	 * Core calls it before it touches its meta cache, with `$check` null. For a
	 * single read a non-null answer is core's to unwrap, so a value is returned in
	 * an array (an array-valued meta must be wrapped once more, or core would hand
	 * back its first element). For an all-values read core returns the answer as
	 * given, so it is the plain list of rows. An earlier filter's answer stands.
	 *
	 * @param mixed  $check     Answer so far; null when no filter has one.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Meta key ('' for all keys).
	 * @param bool   $single    Whether one value is wanted.
	 * @param string $meta_type Object type ('post' for this filter).
	 * @return mixed
	 */
	public function answer_primed_meta( $check, $object_id = 0, $meta_key = '', $single = false, $meta_type = 'post' ) {
		if ( null !== $check || array() === self::$keyed_meta_primed || 'post' !== $meta_type ) {
			return $check;
		}

		$object_id = (int) $object_id;
		$meta_key  = (string) $meta_key;
		if ( ! isset( self::$keyed_meta_primed[ $object_id ][ $meta_key ] ) ) {
			return $check;
		}

		if ( array_key_exists( $meta_key, self::$keyed_meta_memo[ $object_id ] ?? array() ) ) {
			$first = self::$keyed_meta_memo[ $object_id ][ $meta_key ];
			return $single ? array( $first ) : array( $first, ...( self::$keyed_meta_extra[ $object_id ][ $meta_key ] ?? array() ) );
		}

		// No row: what core answers, resolved once per post type, key and form. An
		// all-values read is not simply empty: a registered default comes back as a list.
		$type = self::$keyed_meta_type[ $object_id ] ?? '';
		$form = $single ? 1 : 0;
		if ( ! array_key_exists( $form, self::$keyed_default_memo[ $type ][ $meta_key ] ?? array() ) ) {
			self::$keyed_default_memo[ $type ][ $meta_key ][ $form ] = get_metadata_default( 'post', $object_id, $meta_key, $single );
		}
		$default = self::$keyed_default_memo[ $type ][ $meta_key ][ $form ];
		return $single ? array( $default ) : $default;
	}

	/**
	 * One narrow SELECT of each post's type, author and the given meta keys, for the posts
	 * whose core meta cache does not already hold them.
	 *
	 * A post core's meta cache already holds is left to core, so the two sources
	 * cannot disagree. One multi-get, not a get per id. Without a persistent object
	 * cache this is a read of the request's own memory; with one it would pull each
	 * warm post's FULL meta arrays across the wire, so that host skips the probe and
	 * the narrow query answers every id. An id with no post row is not returned, so
	 * it reads through get_post_meta() as before. Every row is kept in meta_id
	 * order, as {@see select_keyed_meta()} returns it.
	 *
	 * @param int[]    $ids  Post IDs, already filtered to those still to read.
	 * @param string[] $keys Meta keys.
	 * @return array<int,array{type:string,author:int,values:array<string,mixed>,extra:array<string,array<int,mixed>>}> See select_keyed_meta().
	 */
	private function read_keyed_meta( array $ids, array $keys ): array {
		if ( array() === $ids ) {
			return array();
		}

		$wanted = array();
		if ( wp_using_ext_object_cache() ) {
			$wanted = array_combine( $ids, $ids );
		} else {
			foreach ( wp_cache_get_multiple( $ids, 'post_meta' ) as $id => $cached ) {
				if ( false === $cached ) {
					$wanted[ (int) $id ] = (int) $id;
				}
			}
		}

		return $this->select_keyed_meta( array_values( $wanted ), $keys );
	}

	/**
	 * The narrow SELECT itself: each post's type and author, and its rows of the
	 * given keys, in chunks.
	 *
	 * Every row is kept in meta_id order: the first per key in `values`, what
	 * get_post_meta( $id, $key, true ) returns, and any later ones in `extra`, so a
	 * key with one row costs no more. An id with no post row is not returned.
	 *
	 * @param int[]    $ids  Post IDs.
	 * @param string[] $keys Meta keys, at least one.
	 * @return array<int,array{type:string,author:int,values:array<string,mixed>,extra:array<string,array<int,mixed>>}> Per post: its type, its author, the keys that have a row and the later rows of those with several.
	 */
	private function select_keyed_meta( array $ids, array $keys ): array {
		global $wpdb;

		$result = array();

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Post type and author + the given keys of the given posts; core cannot prime a subset of a post's meta. Held in a request memo by the caller.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT p.ID AS post_id, p.post_type, p.post_author, m.meta_key, m.meta_value FROM %i AS p LEFT JOIN %i AS m ON m.post_id = p.ID AND m.meta_key IN (' . implode( ', ', array_fill( 0, count( $keys ), '%s' ) ) . ') WHERE p.ID IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ') ORDER BY m.meta_id ASC',
					array_merge( array( $wpdb->posts, $wpdb->postmeta ), $keys, $chunk )
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			$in_chunk = array_flip( $chunk );
			foreach ( $rows as $row ) {
				$post_id = (int) $row->post_id;
				if ( ! isset( $in_chunk[ $post_id ] ) ) {
					continue;
				}
				if ( ! isset( $result[ $post_id ] ) ) {
					$result[ $post_id ] = array(
						'type'   => (string) $row->post_type,
						'author' => (int) $row->post_author,
						'values' => array(),
						'extra'  => array(),
					);
				}
				// A post with none of the keys comes back once, with NULL meta columns.
				$meta_key = (string) ( $row->meta_key ?? '' );
				if ( ! in_array( $meta_key, $keys, true ) ) {
					continue;
				}
				$value = maybe_unserialize( $row->meta_value );
				if ( array_key_exists( $meta_key, $result[ $post_id ]['values'] ) ) {
					$result[ $post_id ]['extra'][ $meta_key ][] = $value;
				} else {
					$result[ $post_id ]['values'][ $meta_key ] = $value;
				}
			}
		}

		return $result;
	}

	/**
	 * One gate meta value: what get_post_meta( $post_id, $key, true ) returns.
	 *
	 * The single read path for the predicate's meta, so the keys it reads and the
	 * keys {@see prime_gate_meta()} loads cannot drift apart unnoticed. For a post
	 * that was primed, core's `get_post_metadata` short-circuit is answered from
	 * the keyed memo by {@see answer_primed_meta()}.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     One of {@see self::GATE_META_KEYS}.
	 * @return mixed
	 */
	private function gate_meta( int $post_id, string $key ) {
		return get_post_meta( $post_id, $key, true );
	}

	/**
	 * Compute visibility for a document — called once per post_id per request.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function resolve_user_can_view( int $post_id ): bool {
		// Administrators (manage_options) and auditors (dpma_view_all_documents)
		// always see every document. Centralised in {@see current_user_bypasses_audience()}
		// so the policy stays grep-able and consistent across visibility surfaces.
		if ( self::current_user_bypasses_audience() ) {
			return true;
		}

		return $this->evaluate_view(
			$post_id,
			static fn(): bool => is_user_logged_in(),
			static fn(): bool => self::current_user_can_author(),
			static fn(): array => (array) wp_get_current_user()->roles,
			static fn(): bool => self::can_edit_item( $post_id, get_current_user_id(), 'current_user_can' )
		);
	}

	/**
	 * Compute {@see user_can_view_as()} for a user other than the current one,
	 * unmemoised.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID (0 = a signed-out visitor).
	 * @return bool
	 */
	private function resolve_user_can_view_as( int $post_id, int $user_id ): bool {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			// No such account: what a signed-out visitor is shown.
			return $this->evaluate_view(
				$post_id,
				static fn(): bool => false,
				static fn(): bool => false,
				static fn(): array => array(),
				static fn(): bool => false
			);
		}
		if ( user_can( $user, 'manage_options' ) || user_can( $user, 'dpma_view_all_documents' ) ) {
			return true;
		}
		return $this->evaluate_view(
			$post_id,
			static fn(): bool => true,
			static fn(): bool => user_can( $user, self::authoring_capability() ),
			static fn(): array => (array) $user->roles,
			static fn(): bool => self::can_edit_item( $post_id, $user_id, static fn( string $cap ): bool => user_can( $user, $cap ) )
		);
	}

	/**
	 * G11 — whether a stored `dpma_effective_from` date (site-local `Y-m-d`)
	 * is still ahead, i.e. the document is not yet in effect. An empty value
	 * means "in effect since publication".
	 *
	 * The one copy of the date rule: the view predicate and
	 * {@see Document_Status::is_actionable()} both ask it.
	 *
	 * @param string $effective_from Stored effective-from date.
	 * @return bool
	 */
	public static function is_future_effective_date( string $effective_from ): bool {
		return '' !== $effective_from && $effective_from > wp_date( 'Y-m-d' );
	}

	/**
	 * The view rule for a viewer who does not bypass the audience: the
	 * effective date, the confidentiality and the audience roles.
	 *
	 * The viewer is described by three callables, each called only when the
	 * rule reaches it, so {@see resolve_user_can_view()} (the current user)
	 * and {@see user_can_view_as()} (any user) apply one rule.
	 *
	 * @param int      $post_id    Post ID.
	 * @param callable $logged_in  (): bool — whether the viewer is signed in.
	 * @param callable $can_author (): bool — whether the viewer authors documents.
	 * @param callable $roles      (): string[] — the viewer's roles.
	 * @param callable $can_edit   (): bool — whether the viewer can edit this item ({@see can_edit_item()}).
	 * @return bool
	 */
	private function evaluate_view( int $post_id, callable $logged_in, callable $can_author, callable $roles, callable $can_edit ): bool {
		// G11 — effective-date enforcement. Published documents with a future
		// effective date are treated as "not yet live" for non-editors.
		$effective_from = (string) $this->gate_meta( $post_id, 'dpma_effective_from' );
		if ( self::is_future_effective_date( $effective_from ) ) {
			// Document authors may preview future-dated documents; fall
			// through to the normal audience check if they hold the Document
			// type's primitive (OOS-PHP-05: not core's edit_posts, which an
			// Author holds and which no longer authors documents under D-04).
			if ( ! $can_author() ) {
				return false;
			}
		}

		return $this->evaluate_audience( $post_id, $logged_in, $can_edit, $roles );
	}

	/**
	 * The confidentiality and audience part of {@see evaluate_view()}: the
	 * rule without its effective-date step, so the "not yet effective" notice
	 * (OOS-V1-3) asks exactly what the reader would be asked once the date
	 * has passed.
	 *
	 * B1R-6/7 — a viewer who can edit this item ({@see can_edit_item()}) sees
	 * it whatever its Target Audience; everyone else is decided by the level
	 * and the Target Audience alone.
	 *
	 * @param int      $post_id   Post ID.
	 * @param callable $logged_in (): bool — whether the viewer is signed in.
	 * @param callable $can_edit  (): bool — whether the viewer can edit this item.
	 * @param callable $roles     (): string[] — the viewer's roles.
	 * @return bool
	 */
	private function evaluate_audience( int $post_id, callable $logged_in, callable $can_edit, callable $roles ): bool {
		// Check if publicly visible — derived from confidentiality. The
		// `dpma_confidentiality` slug is the single source of truth for
		// privacy state; only `public` opens access without login. For FAQs
		// the value is mirrored from the linked source document via
		// {@see Meta_Fields::sync_faq_visibility_from_source()}.
		$confidentiality = $this->gate_meta( $post_id, 'dpma_confidentiality' );
		if ( 'public' === $confidentiality ) {
			return true;
		}

		// Asked second, so a viewer the audience admits costs no capability
		// check or post read.
		return $this->target_audience_admits( $post_id, (string) $confidentiality, $logged_in, $roles )
			|| $can_edit();
	}

	/**
	 * The Target Audience part of {@see evaluate_audience()}, for a non-public
	 * level: whom the level and the audience roles alone admit.
	 *
	 * @param int      $post_id         Post ID.
	 * @param string   $confidentiality The stored level ('' when unclassified).
	 * @param callable $logged_in       (): bool — whether the viewer is signed in.
	 * @param callable $roles           (): string[] — the viewer's roles.
	 * @return bool
	 */
	private function target_audience_admits( int $post_id, string $confidentiality, callable $logged_in, callable $roles ): bool {
		// D-8 — the audience is the post's term list. No list at all is missing
		// state, which fails closed (J1): a viewer who bypasses the audience
		// never reaches this rule.
		$stored = Audience_Store::read( $post_id );
		if ( 'any' === $stored['state'] ) {
			return $this->empty_audience_admits( $confidentiality, $logged_in );
		}
		if ( 'roles' !== $stored['state'] || ! $logged_in() ) {
			return false;
		}
		return array() !== array_intersect( $stored['roles'], $roles() );
	}

	/**
	 * FREE-H3 (DECISIONS 2026-10-25, D-2) — whom a non-public document or FAQ
	 * with no Target Audience roles admits.
	 *
	 * Internal Use and Unclassified: every signed-in user, the "all staff"
	 * tier. Restricted and Confidential ({@see self::FAIL_CLOSED_LEVELS}):
	 * nobody — only the users who can edit the item ({@see can_edit_item()},
	 * admitted before this rule) and the audience bypass, which never reaches
	 * it — because "no roles named" on a level that promises named roles must
	 * not read as "everyone". The acknowledgement audience grants nothing
	 * here: who must acknowledge and who may read stay separate.
	 *
	 * B1R-6/7 — this used to admit anyone holding the Document type's edit
	 * primitive, on FAQs too: a writer saw every other writer's documents and
	 * every FAQ. The per-item editing rule replaced that shortcut.
	 *
	 * @param string   $confidentiality The stored level ('' when unclassified).
	 * @param callable $logged_in       (): bool — whether the viewer is signed in.
	 * @return bool
	 */
	private function empty_audience_admits( string $confidentiality, callable $logged_in ): bool {
		if ( ! $logged_in() ) {
			return false;
		}
		return ! self::is_fail_closed_level( $confidentiality );
	}

	/**
	 * FREE-H3 — whether a confidentiality level hides a document with no
	 * Target Audience from everyone but the users who can edit it (D-2).
	 *
	 * Public so the editor readouts, the Documents list and Site Health state
	 * the same rule.
	 *
	 * @param string $confidentiality Stored `dpma_confidentiality` value.
	 * @return bool
	 */
	public static function is_fail_closed_level( string $confidentiality ): bool {
		return in_array( $confidentiality, self::FAIL_CLOSED_LEVELS, true );
	}

	/**
	 * FREE-H3 — the "Visible to: …" readout for a document's saved level and
	 * Target Audience roles, the server-rendered twin of the block editor's
	 * governance-panel readout (the classic Document Settings box, the
	 * Documents list). Same rule as {@see empty_audience_admits()}.
	 *
	 * @param string   $confidentiality Stored level ('' when unclassified).
	 * @param string[] $roles           Target Audience role keys.
	 * @return array{text:string,editors_only:bool}
	 */
	public static function effective_audience_label( string $confidentiality, array $roles ): array {
		if ( 'public' === $confidentiality ) {
			return array(
				'text'         => __( 'Visible to: everyone, signed in or not', 'dantian-policy-management' ),
				'editors_only' => false,
			);
		}
		$roles = array_values( array_filter( array_map( 'strval', $roles ) ) );
		if ( array() !== $roles ) {
			$names = wp_roles()->get_names();
			$label = array();
			foreach ( $roles as $role ) {
				$label[] = isset( $names[ $role ] ) ? translate_user_role( $names[ $role ] ) : $role;
			}
			return array(
				/* translators: %s: comma-separated role names. */
				'text'         => sprintf( __( 'Visible to: %s, plus administrators, auditors and editors of this document', 'dantian-policy-management' ), implode( ', ', $label ) ),
				'editors_only' => false,
			);
		}
		if ( self::is_fail_closed_level( $confidentiality ) ) {
			return array(
				'text'         => __( 'Visible to: administrators, auditors and editors of this document only — no Target Audience set', 'dantian-policy-management' ),
				'editors_only' => true,
			);
		}
		return array(
			'text'         => __( 'Visible to: every signed-in user', 'dantian-policy-management' ),
			'editors_only' => false,
		);
	}

	/**
	 * FREE-H3 — WP_Query clauses matching documents that are visible to their
	 * editors only: a Restricted or Confidential level and no Target Audience
	 * roles (the sentinel). The Documents list's "No Target Audience (editors only)"
	 * filter and {@see maybe_show_editors_only_notice()} share them.
	 *
	 * @return array{meta_query:array<int|string,mixed>,tax_query:array<int|string,mixed>}
	 */
	public static function editors_only_clauses(): array {
		$meta_query = array(
			array(
				'key'     => 'dpma_confidentiality',
				'value'   => self::FAIL_CLOSED_LEVELS,
				'compare' => 'IN',
			),
		);
		$tax_query  = array( Audience_Store::role_clause( Audience_Store::SENTINEL ) );
		return array(
			'meta_query' => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Clause builder only; both callers (the editors-only notice and the Documents list filter) are admin-side and already scoped to one post type.
			'tax_query'  => $tax_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Clause builder only; both callers (the editors-only notice and the Documents list filter) are admin-side and already scoped to one post type.
		);
	}

	/**
	 * FREE-H3 — on the Documents list, tell an editor how many Restricted or
	 * Confidential documents have no Target Audience and so are visible to
	 * editors only, with a link to them. It disappears once each has a Target
	 * Audience (or a lower level); it is not dismissible because it describes
	 * documents staff cannot open.
	 *
	 * F-S41-04 — it counts only the documents the viewer can act on: every one
	 * for a user whose editing reach is 'others', their own for an own-reach
	 * author ({@see edit_reach()}). Other people's editors-only documents are
	 * ones that author cannot open, so counting them disclosed their existence
	 * and gave advice they could not follow.
	 *
	 * @return void
	 */
	public function maybe_show_editors_only_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$cpt    = $this->get_slugs()['document_cpt'];
		if ( ! $screen || 'edit' !== $screen->base || $cpt !== $screen->post_type ) {
			return;
		}
		$reach = self::edit_reach( $cpt, 'current_user_can' );
		if ( '' === $reach ) {
			return;
		}

		$clauses = self::editors_only_clauses();
		// The meta_query and tax_query come from the clause builder, which holds
		// their annotations: an admin-only count probe of one id-only row.
		$probe   = array_merge(
			array(
				'post_type'              => $cpt,
				'post_status'            => array( 'publish', 'future', 'draft', 'pending', 'private' ),
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'dpma_apply_visibility'  => false,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			),
			$clauses
		);
		if ( 'own' === $reach ) {
			$probe['author'] = get_current_user_id();
		}
		$query = new \WP_Query( $probe );
		$count   = (int) $query->found_posts;
		if ( $count <= 0 ) {
			return;
		}

		$link = add_query_arg(
			array(
				'post_type'            => $cpt,
				'dpma_filter_audience' => self::EDITORS_ONLY_FILTER,
			),
			admin_url( 'edit.php' )
		);
		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of documents. */
					_n(
						'%d Restricted or Confidential document has no Target Audience, so only administrators, auditors and the people who can edit it can open it. Choose its Target Audience roles to let staff read it.',
						'%d Restricted or Confidential documents have no Target Audience, so only administrators, auditors and the people who can edit them can open them. Choose their Target Audience roles to let staff read them.',
						$count,
						'dantian-policy-management'
					),
					$count
				)
			),
			esc_url( $link ),
			esc_html__( 'Show them', 'dantian-policy-management' )
		);
	}

	/**
	 * The item a denial notice is about: the denied post of this request
	 * (the loop holds a stand-in, B1R-5), else the current post.
	 *
	 * @return \WP_Post|null
	 */
	private function denied_item(): ?\WP_Post {
		$item = $this->denied_post_id > 0 ? get_post( $this->denied_post_id ) : get_post();
		return $item instanceof \WP_Post ? $item : null;
	}

	/**
	 * Render access denied message
	 *
	 * @param string $content Original content.
	 * @return string
	 */
	public function render_access_denied( $content = '' ): string {
		// F6-06 — untyped on purpose: this is a PUBLIC filter callback and the
		// argument list belongs to every caller of apply_filters(), not to core.
		// `the_content` is among the most re-applied filters in the wild, and a
		// caller passing one argument or a non-string produced an uncatchable
		// TypeError — a white screen attributed to this plugin. Coerce here; the
		// return type stays, because that we do control.
		$content = is_scalar( $content ) ? (string) $content : '';
		// No title here: a denied item is named neutrally (FREE-B1).

		if ( ! is_user_logged_in() ) {
			// FREE-B1 — the sign-in link returns to the item's slug-less address,
			// never to get_permalink(): a visitor who came by `?p=` or an id URL
			// would otherwise read the title-derived slug in `redirect_to`. After
			// sign-in, core canonicalises it to the permalink for a viewer who
			// may open it.
			$item      = $this->denied_item();
			$return_to = $item instanceof \WP_Post && $this->is_gated_item( (int) $item->ID )
				? $this->slugless_url( (int) $item->ID )
				: home_url( '/' );
			$login_url = wp_login_url( $return_to );

			// The configured title; an emptied field means "use the default".
			$notice_title = get_option( 'dpma_access_denied_login_title', '' );
			if ( empty( $notice_title ) ) {
				$notice_title = self::access_message_default( 'dpma_access_denied_login_title' );
			}

			$message = self::access_message( 'login', $item instanceof \WP_Post && $item->post_type === $this->get_slugs()['faq_cpt'] );

			// 2E-004: "Log in required" is an expected, non-error state — not
			// a genuine access failure — so it gets its own modifier class
			// (`dpma-access-denied--login`, styled neutral/informational in
			// frontend.css) instead of the shared red error styling below,
			// and role="status" (polite) rather than role="alert" (which
			// implies an urgent/error condition).
			return sprintf(
				'<div class="dpma-access-denied dpma-surface dpma-access-denied--login" role="status">
                    <h2>%s</h2>
                    <p>%s</p>
                    <p><a href="%s" class="dpma-button">%s</a></p>
                </div>',
				esc_html( $notice_title ),
				esc_html( $message ),
				esc_url( $login_url ),
				esc_html__( 'Log in', 'dantian-policy-management' )
			);
		}

		// The configured title; an emptied field means "use the default".
		$notice_title = get_option( 'dpma_access_denied_restricted_title', '' );
		if ( empty( $notice_title ) ) {
			$notice_title = self::access_message_default( 'dpma_access_denied_restricted_title' );
		}

		$item    = $this->denied_item();
		$message = self::access_message( 'restricted', $item instanceof \WP_Post && $item->post_type === $this->get_slugs()['faq_cpt'] );

		return sprintf(
			'<div class="dpma-access-denied dpma-surface" role="alert">
                <h2>%s</h2>
                <p>%s</p>
            </div>',
			esc_html( $notice_title ),
			esc_html( $message )
		);
	}

	/**
	 * FREE-L14 — the access-denied message for a denied document or FAQ.
	 *
	 * A message the site configured is shown as typed, on both types. With
	 * none, the shipped default names what was asked for, "this FAQ" on an FAQ:
	 * distinct strings per type, because a substituted noun cannot be
	 * translated. A stored value identical to the document default reads as
	 * none, so an FAQ never says "this document".
	 *
	 * Public so every surface that denies a document or FAQ (the denied notice,
	 * the [dpma_faq] gate) reads the same wording from one place.
	 *
	 * @param string $kind 'login' (signed out) or 'restricted' (signed in).
	 * @param bool   $faq  Whether the denied item is an FAQ.
	 * @return string
	 */
	public static function access_message( string $kind, bool $faq = false ): string {
		$login  = 'login' === $kind;
		$stored = trim( (string) get_option( $login ? 'dpma_access_denied_login_message' : 'dpma_access_denied_restricted_message', '' ) );

		$default = self::access_message_default( $login ? 'dpma_access_denied_login_message' : 'dpma_access_denied_restricted_message' );
		if ( '' !== $stored && $stored !== $default ) {
			return $stored;
		}

		return self::access_message_default(
			$login ? 'dpma_access_denied_login_message' : 'dpma_access_denied_restricted_message',
			$faq
		);
	}

	/**
	 * FREE-L8 — the shipped default for an access-denied title or message.
	 *
	 * The one source of these strings: the denied notice falls back to it when
	 * the option is empty, the settings register the titles' defaults from it,
	 * and the settings fields show it as their placeholder, so the empty field
	 * shows exactly what a denied visitor reads.
	 *
	 * @param string $option dpma_access_denied_{login|restricted}_{title|message}.
	 * @param bool   $faq    Whether the denied item is an FAQ (messages name what
	 *                       was opened; titles are the same for both types).
	 * @return string Translated default, or '' for an unknown option.
	 */
	public static function access_message_default( string $option, bool $faq = false ): string {
		switch ( $option ) {
			case 'dpma_access_denied_login_title':
				return __( 'Login Required', 'dantian-policy-management' );
			case 'dpma_access_denied_restricted_title':
				return __( 'Access Restricted', 'dantian-policy-management' );
			case 'dpma_access_denied_login_message':
				return $faq
					? __( 'Please log in to view this FAQ.', 'dantian-policy-management' )
					: __( 'Please log in to view this document.', 'dantian-policy-management' );
			case 'dpma_access_denied_restricted_message':
				return $faq
					? __( 'You do not have permission to view this FAQ. Please contact your administrator if you believe you should have access.', 'dantian-policy-management' )
					: __( 'You do not have permission to view this document. Please contact your administrator if you believe you should have access.', 'dantian-policy-management' );
		}
		return '';
	}

	/**
	 * Get cached CPT/taxonomy slugs (loaded once per request).
	 *
	 * @return array{document_cpt: string, faq_cpt: string, cat_tax: string, tag_tax: string, type_tax: string}
	 */
	private function get_slugs(): array {
		if ( null === $this->slug_cache ) {
			$this->slug_cache = array(
				'document_cpt' => Content_Keys::document(),
				'faq_cpt'      => Content_Keys::faq(),
				'cat_tax'      => Content_Keys::document_category(),
				'tag_tax'      => Content_Keys::document_tag(),
				'type_tax'     => Content_Keys::document_type(),
			);
		}
		return $this->slug_cache;
	}

	/**
	 * F5-05/F5-06 — The single "does this query reach our content?" test.
	 *
	 * Three filters need this answer and, before this method existed, each
	 * answered it differently. `evaluate_filter_query()` normalised the
	 * post_type list and default-denied undeclared queries (SEC-1);
	 * `filter_future_effective_documents()` and
	 * `Document_Status::filter_inactive_documents()` used a bare
	 * `in_array( $cpt, (array) $query->get( 'post_type' ), true )`, which is
	 * false for core search, the search feed and `wp/v2/search` — those
	 * resolve post types with no `post_type` query var, so `(array) ''` is
	 * `array( '' )`, not an empty array. The confidentiality WHERE clause was
	 * applied to those surfaces and the effective-date and status clauses were
	 * not, which listed future-dated and retired documents in site search.
	 *
	 * `$allow_default_deny` exists because the two meta filters run on every
	 * frontend query, not only the main one. Treating an undeclared post_type
	 * as in scope is right for the main query (that is the search/feed case)
	 * but wrong for an unrelated secondary query — a theme's recent-posts
	 * widget declares no post_type either, and must not collect a meta JOIN it
	 * has no use for. Callers pass `true` only for the main query or the
	 * explicit `dpma_apply_visibility` opt-in.
	 *
	 * @param \WP_Query     $query              Query object.
	 * @param array<string> $post_types         Our post types this caller gates.
	 * @param bool          $allow_default_deny Treat an undeclared/`any` post_type as in scope.
	 * @return bool
	 */
	public function query_in_scope( \WP_Query $query, array $post_types, bool $allow_default_deny = true ): bool {
		// SEC-1 normalisation: a query with no explicit post_type resolves
		// $query->get('post_type') to '' (WP_Query::get()'s own default), so
		// (array) '' is array( '' ) — a stray empty string, NOT "no post_type
		// declared". Filtering it out is what makes empty() below mean what
		// it reads as.
		$declared = array_filter(
			(array) $query->get( 'post_type' ),
			static function ( $post_type ) {
				return '' !== (string) $post_type;
			}
		);

		if ( ! empty( array_intersect( $declared, $post_types ) ) ) {
			return true;
		}

		// A query filtered by one of our taxonomies is a query for our
		// content, whatever it declares as its post type. Read from the parsed
		// tax query AND the raw query var: in pre_get_posts (the two meta
		// filters) the parsed object predates any handler's change to the var.
		$slugs = $this->get_slugs();
		if ( array_intersect( $this->queried_taxonomies( $query ), array( $slugs['cat_tax'], $slugs['tag_tax'], $slugs['type_tax'] ) ) ) {
			return true;
		}

		if ( ! $allow_default_deny ) {
			return false;
		}

		// SEC-1 default-deny, scoped by the post types the query will actually
		// fetch (PF-F33-1). A query that declares no post_type, or 'any', can
		// still return our content — core search (/?s=), the search feed,
		// wp/v2/search and our taxonomy archives resolve their post types that
		// way — so it stays in scope whenever WordPress itself would resolve it
		// to one of ours. A home, category, tag, date or author main query
		// resolves to `post` and is not; it no longer collects the visibility
		// joins and the meta_query joins of both meta filters for content it
		// cannot return.
		return (bool) array_intersect( $this->resolved_post_types( $query ), $post_types );
	}

	/**
	 * PF-F33-1 — the post types a query will fetch, resolved the way
	 * WP_Query::get_posts() resolves them.
	 *
	 * - A declared post_type wins; `any` is the searchable set
	 *   (`exclude_from_search => false`).
	 * - Undeclared: a search resolves to the searchable set; a custom-taxonomy
	 *   query to the searchable types that carry one of the queried
	 *   taxonomies (the searchable set when none does); an attachment or page
	 *   request to that type; anything else — home, category, tag, date,
	 *   author, a plain feed — to `post`.
	 *
	 * @param \WP_Query $query Query object.
	 * @return string[]
	 */
	private function resolved_post_types( \WP_Query $query ): array {
		$declared = array_values(
			array_filter(
				array_map( 'strval', (array) $query->get( 'post_type' ) ),
				static function ( string $post_type ): bool {
					return '' !== $post_type;
				}
			)
		);

		$searchable = array_values( get_post_types( array( 'exclude_from_search' => false ) ) );

		if ( array() !== $declared ) {
			return in_array( 'any', $declared, true ) ? $searchable : $declared;
		}

		if ( $query->is_search() ) {
			return $searchable;
		}

		if ( $query->is_tax() ) {
			$taxonomies = $this->queried_taxonomies( $query );
			$resolved   = array();
			foreach ( $searchable as $post_type ) {
				$object_taxonomies = 'attachment' === $post_type ? get_taxonomies_for_attachments() : get_object_taxonomies( $post_type );
				if ( array_intersect( $taxonomies, $object_taxonomies ) ) {
					$resolved[] = $post_type;
				}
			}
			return array() !== $resolved ? $resolved : $searchable;
		}

		if ( $query->is_attachment() ) {
			return array( 'attachment' );
		}

		if ( $query->is_page() ) {
			return array( 'page' );
		}

		return array( 'post' );
	}

	/**
	 * Taxonomies a query filters on: the parsed tax query (its queried terms
	 * and clauses) plus the raw `tax_query`/`taxonomy` query vars.
	 *
	 * @param \WP_Query $query Query object.
	 * @return string[]
	 */
	private function queried_taxonomies( \WP_Query $query ): array {
		$taxonomies = array();

		$parsed = $query->tax_query;
		if ( $parsed instanceof \WP_Tax_Query ) {
			$taxonomies = array_keys( $parsed->queried_terms );
			foreach ( $parsed->queries as $clause ) {
				if ( is_array( $clause ) && isset( $clause['taxonomy'] ) ) {
					$taxonomies[] = (string) $clause['taxonomy'];
				}
			}
		}

		$raw = $query->get( 'tax_query' );
		if ( is_array( $raw ) ) {
			array_walk_recursive(
				$raw,
				static function ( $value, $key ) use ( &$taxonomies ): void {
					if ( 'taxonomy' === $key && is_string( $value ) ) {
						$taxonomies[] = $value;
					}
				}
			);
		}

		$var = (string) $query->get( 'taxonomy' );
		if ( '' !== $var ) {
			$taxonomies[] = $var;
		}

		return array_values( array_unique( $taxonomies ) );
	}

	/**
	 * Check if a query should have visibility filtering applied.
	 *
	 * Results are cached per WP_Query instance so the JOIN and WHERE
	 * callbacks share a single evaluation.
	 *
	 * @param \WP_Query $query Query object.
	 * @return bool
	 */
	private function should_filter_query( \WP_Query $query ): bool {
		$this->query_filter_cache ??= new \WeakMap();
		if ( isset( $this->query_filter_cache[ $query ] ) ) {
			return $this->query_filter_cache[ $query ];
		}

		$result                             = $this->evaluate_filter_query( $query );
		$this->query_filter_cache[ $query ] = $result;
		return $result;
	}

	/**
	 * G11 — whether a query gets the future-effective-date exclusion.
	 *
	 * Front end only (admin screens show everything), not singular (direct
	 * access is check_access() → user_can_view()), only a query that can
	 * return documents, and not for viewers who may preview future-dated
	 * documents: the audience bypass (admins, auditors) and document authors
	 * ({@see self::current_user_can_author()}). A scan that asks the read rule of
	 * each row is left to it ({@see self::ROW_CHECKED_SCAN}).
	 *
	 * F5-05 — the default-deny branch of the scope test is enabled for the
	 * main query and the explicit opt-in only: those are the surfaces (core
	 * search, the search feed, wp/v2/search, sitemaps) that resolve post types
	 * without naming them. See query_in_scope() for why a bare in_array() test
	 * missed every one of them.
	 *
	 * @param \WP_Query $query Query.
	 * @return bool
	 */
	private function effective_date_gate_applies( \WP_Query $query ): bool {
		if ( is_admin() || $query->is_singular() || $query->get( self::ROW_CHECKED_SCAN ) ) {
			return false;
		}

		$slugs = $this->get_slugs();
		if ( ! $this->query_in_scope(
			$query,
			array( $slugs['document_cpt'] ),
			$query->is_main_query() || (bool) $query->get( 'dpma_apply_visibility' )
		) ) {
			return false;
		}

		return ! ( self::current_user_bypasses_audience() || self::current_user_can_author() );
	}

	/**
	 * G11 / PF-F33-1 — the effective-date exclusion's WHERE condition.
	 *
	 * A document passes when it has no `dpma_effective_from`, an empty one, or
	 * one on or before today (site timezone). Scoped by post type like the
	 * confidentiality condition, so the posts and pages a search also returns
	 * pass through untouched. Decided here, at clause time, with the query's
	 * final post types.
	 *
	 * @param string    $where WHERE clause.
	 * @param \WP_Query $query Query object.
	 * @return string
	 */
	public function add_effective_date_where( string $where, \WP_Query $query ): string {
		$this->effective_gate_cache ??= new \WeakMap();

		$applies                              = $this->effective_date_gate_applies( $query );
		$this->effective_gate_cache[ $query ] = $applies;
		if ( ! $applies ) {
			return $where;
		}

		global $wpdb;

		return $where . $wpdb->prepare(
			" AND ( %i.post_type <> %s OR dpma_eff.meta_value IS NULL OR dpma_eff.meta_value = '' OR CAST( dpma_eff.meta_value AS DATE ) <= %s )",
			$wpdb->posts,
			$this->get_slugs()['document_cpt'],
			wp_date( 'Y-m-d' )
		);
	}

	/**
	 * G11 / PF-F33-1 — the effective-date exclusion's JOIN: one keyed row per
	 * post (the `post_id, meta_key` index), so no GROUP BY is needed.
	 *
	 * @param string    $join  JOIN clause.
	 * @param \WP_Query $query Query object.
	 * @return string
	 */
	public function add_effective_date_join( string $join, \WP_Query $query ): string {
		$applies = ( null !== $this->effective_gate_cache && isset( $this->effective_gate_cache[ $query ] ) )
			? $this->effective_gate_cache[ $query ]
			: $this->effective_date_gate_applies( $query );
		if ( ! $applies ) {
			return $join;
		}

		global $wpdb;

		return $join . $wpdb->prepare(
			' LEFT JOIN %i AS dpma_eff ON (%i.ID = dpma_eff.post_id AND dpma_eff.meta_key = %s)',
			$wpdb->postmeta,
			$wpdb->posts,
			'dpma_effective_from'
		);
	}

	/**
	 * G11 — the effective-date exclusion for a query run with
	 * `suppress_filters` (get_posts() sets it), which never reaches
	 * add_effective_date_where()/add_effective_date_join(). Every other query
	 * is gated at clause time instead, and is left alone here.
	 *
	 * Adds an AND-composed meta_query: no `dpma_effective_from`, an empty one,
	 * or one on or before today.
	 *
	 * @param \WP_Query $query Current query.
	 */
	public function filter_future_effective_documents( \WP_Query $query ): void {
		if ( ! $query->get( 'suppress_filters' ) ) {
			return;
		}

		if ( ! $this->effective_date_gate_applies( $query ) ) {
			return;
		}

		self::and_meta_clause(
			$query,
			array(
				'relation' => 'OR',
				array(
					'key'     => 'dpma_effective_from',
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => 'dpma_effective_from',
					'value'   => '',
					'compare' => '=',
				),
				array(
					'key'     => 'dpma_effective_from',
					'value'   => wp_date( 'Y-m-d' ),
					'compare' => '<=',
					'type'    => 'DATE',
				),
			)
		);
	}

	/**
	 * S4-N1 — add a gate to a query's meta_query so that it can only narrow it.
	 *
	 * Appending with `$meta_query[] = $clause` is wrong whenever the caller's
	 * meta_query carries a top-level `'relation' => 'OR'`: the gate becomes one
	 * more OR branch and every row the caller's clauses match passes it. The
	 * caller's whole meta_query is nested instead, as one operand of an AND
	 * whose other operand is the gate, whatever relation the caller chose.
	 *
	 * An unset meta_query is '' and must not be cast with `(array)`, which
	 * would nest a stray empty-string clause (the F5-05 coercion trap).
	 *
	 * @param \WP_Query               $query  Query being prepared (pre_get_posts).
	 * @param array<int|string,mixed> $clause Gate clause or clause group.
	 * @return void
	 */
	public static function and_meta_clause( \WP_Query $query, array $clause ): void {
		$existing = $query->get( 'meta_query' );

		$meta_query = array( 'relation' => 'AND' );
		if ( is_array( $existing ) && array() !== $existing ) {
			$meta_query[] = $existing;
		}
		$meta_query[] = $clause;

		$query->set( 'meta_query', $meta_query );
	}

	/**
	 * C-1 — Opt the core XML sitemap's per-post-type query into the
	 * visibility layer for the document/faq CPTs.
	 *
	 * `WP_Sitemaps_Posts::get_url_list()` / `get_max_num_pages()` build their
	 * own secondary `WP_Query` from these args — never the main query — so
	 * without this the plugin's posts_join/posts_where gate never runs and
	 * every published document/faq (including confidential/audience-
	 * restricted ones) is enumerable via `wp-sitemap-posts-<cpt>-N.xml`.
	 * Setting `dpma_apply_visibility` routes it through the same seam every
	 * other secondary query in this class already uses. A served sitemap is
	 * built as a signed-out visitor ({@see build_sitemaps_as_visitor()}), so
	 * the gate's capability bypass ({@see current_user_bypasses_audience()})
	 * applies only to a provider called directly (WP-CLI, tests). Any other
	 * post type's sitemap args pass through unchanged — this is not the
	 * plugin's business.
	 *
	 * Static + option-only (no constructor dependency) so it is directly
	 * callable/testable and safe to hook standalone.
	 *
	 * @param array<string,mixed> $args      WP_Query args core will run for this sitemap page.
	 * @param string              $post_type Post type the sitemap page is for.
	 * @return array<string,mixed>
	 */
	public static function sitemap_query_args( array $args, string $post_type ): array {
		$document_cpt = Content_Keys::document();
		$faq_cpt      = Content_Keys::faq();

		if ( $post_type !== $document_cpt && $post_type !== $faq_cpt ) {
			return $args;
		}

		$args['dpma_apply_visibility'] = true;

		return $args;
	}

	/**
	 * D-3 — build a core sitemap request as a signed-out visitor.
	 *
	 * A sitemap is published for crawlers and kept by page caches, so what it
	 * lists must not depend on who fetched it: an administrator's or auditor's
	 * visit would otherwise list every gated document, term and author (their
	 * audience bypass), and a cache could serve that copy to anyone. Every
	 * provider (posts, taxonomies, users) is then judged by the one visitor
	 * rule. The request renders the sitemap and exits, so nothing else in it
	 * runs as the switched user; the session itself is left alone. The
	 * per-request memos are dropped with the switch, since some (the visible
	 * object sets) are not keyed by user.
	 *
	 * A sitemap request is told by its `sitemap` query var, the test core's own
	 * WP_Sitemaps::render_sitemaps() makes (`is_sitemap()` is WP 7.1+, above the
	 * plugin's floor).
	 *
	 * @return void
	 */
	public function build_sitemaps_as_visitor(): void {
		if ( get_query_var( 'sitemap' ) && 0 !== get_current_user_id() ) {
			wp_set_current_user( 0 );
			self::flush_request_memo();
		}
	}

	/**
	 * SM-1 — build a Slim SEO sitemap as a signed-out visitor, for the reason
	 * {@see build_sitemaps_as_visitor()} gives for core's.
	 *
	 * Slim SEO disables core's sitemap server and renders its own on
	 * `template_redirect` priority 0, so neither the `sitemap` query var nor a
	 * priority-0 switch can be relied on. `slim_seo_sitemap_before_output` fires
	 * only for a Slim SEO sitemap request (`SlimSEO\Sitemaps\Manager::output()`,
	 * after its `ss_sitemap` check, before any provider runs), and the request
	 * exits once the sitemap is printed.
	 *
	 * @return void
	 */
	public function build_slim_seo_sitemap_as_visitor(): void {
		if ( 0 !== get_current_user_id() ) {
			wp_set_current_user( 0 );
			self::flush_request_memo();
		}
	}

	/**
	 * SM-1 — opt Slim SEO's post-type sitemap query into the visibility layer,
	 * the gate {@see sitemap_query_args()} gives core's.
	 *
	 * `SlimSEO\Sitemaps\PostType::get_query_args()` filters its merged args,
	 * `post_type` included, for both the sitemap page and the index's page
	 * count, so both follow the visitor-visible set.
	 *
	 * @param array<string,mixed> $args WP_Query args Slim SEO will run.
	 * @return array<string,mixed>
	 */
	public static function slim_seo_sitemap_post_type_query_args( $args ) {
		if ( ! is_array( $args ) || ! isset( $args['post_type'] ) || ! is_string( $args['post_type'] ) ) {
			return $args;
		}

		return self::sitemap_query_args( $args, $args['post_type'] );
	}

	/**
	 * SM-2 — Slim SEO's taxonomy sitemap lists only terms carried by a
	 * document or FAQ the visitor can view, the rule
	 * {@see filter_sitemap_terms_query()} applies to core's. A term carried only
	 * by gated documents would be listed and then answered as missing by
	 * {@see check_access()}, and its slug would name a gated subject.
	 *
	 * `SlimSEO\Sitemaps\Taxonomy::get_query_args()` passes `taxonomy` in the
	 * merged args on the sitemap page. The index's page count
	 * (`Index::output_taxonomy_sitemap()`) sets the taxonomy after the filter,
	 * so those args carry none and pass through unchanged.
	 *
	 * @param array<string,mixed> $args WP_Term_Query args Slim SEO will run.
	 * @return array<string,mixed>
	 */
	public function slim_seo_sitemap_terms_query( $args ) {
		if ( ! is_array( $args ) || ! isset( $args['taxonomy'] ) || ! is_string( $args['taxonomy'] ) ) {
			return $args;
		}

		return $this->filter_sitemap_terms_query( $args, $args['taxonomy'] );
	}

	/**
	 * F-S20-01 (D-3) — the core taxonomy sitemap lists only terms carried by
	 * an object the requester can view, the rule {@see filter_rest_terms_query()}
	 * applies to the REST term routes.
	 *
	 * `WP_Sitemaps_Taxonomies` builds both its URL list and its page count
	 * (`wp_count_terms()`) from these args, so a term attached only to gated
	 * documents is neither listed nor counted. The object set is the cached
	 * requester-visible one ({@see get_accessible_object_ids()}). A served
	 * sitemap is built as a signed-out visitor ({@see build_sitemaps_as_visitor()});
	 * the audience bypass applies only to a provider called directly. Any
	 * other taxonomy's args pass through unchanged.
	 *
	 * @param array<string,mixed> $args     WP_Term_Query args core will run.
	 * @param string              $taxonomy Taxonomy the sitemap page is for.
	 * @return array<string,mixed>
	 */
	public function filter_sitemap_terms_query( array $args, string $taxonomy ): array {
		$map = $this->taxonomy_object_map();
		if ( ! isset( $map[ $taxonomy ] ) || self::current_user_bypasses_audience() ) {
			return $args;
		}

		$accessible = $this->get_accessible_object_ids( $map[ $taxonomy ] );

		// array( 0 ) matches nothing: an empty object_ids is no constraint.
		$args['object_ids'] = array() === $accessible ? array( 0 ) : $accessible;
		$args['hide_empty'] = true;

		return $args;
	}

	/**
	 * The plugin's taxonomies mapped to the post type whose visibility decides
	 * what each term may disclose ({@see taxonomy_object_map()}), for the
	 * third-party sitemap adapters ({@see Seo_Sitemaps}).
	 *
	 * @return array<string,string> Taxonomy => object post type.
	 */
	public function sitemap_taxonomy_object_map(): array {
		return $this->taxonomy_object_map();
	}

	/**
	 * The plugin's taxonomies, each mapped to the post type whose visibility
	 * decides what its terms may disclose: one map for every term carrier (the
	 * REST term routes, the taxonomy sitemap, the term archives). An
	 * unconfigured key is left out.
	 *
	 * @return array<string,string> Taxonomy => object post type.
	 */
	private function taxonomy_object_map(): array {
		$slugs = $this->get_slugs();
		$map   = array(
			Content_Keys::document_category()    => (string) $slugs['document_cpt'],
			Content_Keys::document_type()        => (string) $slugs['document_cpt'],
			Content_Keys::document_tag()         => (string) $slugs['document_cpt'],
			Content_Keys::regulatory_framework() => (string) $slugs['document_cpt'],
			Content_Keys::faq_category()         => (string) $slugs['faq_cpt'],
		);

		return array_filter(
			$map,
			static fn( string $object_cpt, $taxonomy ): bool => '' !== (string) $taxonomy && '' !== $object_cpt,
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * ADV-C1 — Register core-REST visibility gating for the document/faq CPTs.
	 *
	 * The CPTs are registered `show_in_rest => true` so the block editor works,
	 * but that also opens `/wp-json/wp/v2/<cpt>` to anonymous reads. These two
	 * filters re-apply the audience/confidentiality/effective-date gate on the
	 * REST read surface:
	 *
	 *  - `rest_{cpt}_query`   — forces SQL-level visibility filtering on the
	 *                           collection (so non-viewable items never appear,
	 *                           and pagination totals stay correct).
	 *  - `rest_prepare_{cpt}` — belt-and-suspenders per-item gate; a non-viewable
	 *                           single-item request returns 401/403. It does not
	 *                           drop rows: core's collection controller appends
	 *                           whatever prepare returns, so a non-viewable row
	 *                           reaching a collection is a `{code,message,data}`
	 *                           element in place of the item. That is why the
	 *                           read-context collection is gated in SQL.
	 *
	 * A `context=edit` item is skipped only for a user who may edit that item
	 * (F-S28-01, {@see is_rest_edit_by_editor()}): gating it would break editing
	 * for non-audience editors, and the per-item test means no gate depends on
	 * whether the running core checks each collection item itself. An
	 * edit-context collection is left ungated in SQL only for a user who may
	 * edit every item of the type (OOS-PHP-09); for anyone else the gate's edit
	 * arm keeps their own items listed. The media collection follows the same
	 * rule (F-S41-02): its edit context is left alone only for a user who may
	 * edit every document and every FAQ.
	 *
	 * @return void
	 */
	public function register_rest_visibility(): void {
		$slugs = $this->get_slugs();

		foreach ( array( $slugs['document_cpt'], $slugs['faq_cpt'] ) as $cpt ) {
			if ( '' === (string) $cpt ) {
				continue;
			}
			add_filter( "rest_{$cpt}_query", array( $this, 'filter_rest_collection_query' ), 10, 2 );
			add_filter( "rest_prepare_{$cpt}", array( $this, 'filter_rest_prepare_item' ), 10, 3 );
		}
		// B1R-2 — the single-item route is refused before its callback runs.
		add_filter( 'rest_request_before_callbacks', array( $this, 'refuse_denied_rest_item' ), 10, 3 );
		// F-S53-01 — so is a single term no viewable object carries.
		add_filter( 'rest_request_before_callbacks', array( $this, 'refuse_hidden_rest_term' ), 10, 3 );
		// F-S37-01 — a denial never names the item's permalink, whichever path
		// produced it.
		add_filter( 'rest_post_dispatch', array( $this, 'strip_denied_alternate' ), 10, 3 );
		// B1R-4 — the media collection leaves out attachments of gated items the
		// requester may not view, and (F-S37-01) a single media item of one is
		// denied at prepare time too.
		add_filter( 'rest_attachment_query', array( $this, 'filter_rest_media_query' ), 10, 2 );
		add_filter( 'rest_prepare_attachment', array( $this, 'filter_rest_prepare_attachment' ), 10, 3 );

		// SEC-1 — the core multi-type search endpoint (`wp/v2/search`,
		// WP_REST_Search_Controller / WP_REST_Post_Search_Handler) builds its
		// own secondary WP_Query that is never is_main_query(), so it never
		// reaches the post_type logic in evaluate_filter_query() — that
		// context gate is intentionally load-bearing and is not weakened
		// here. Instead this opts the search query into the same
		// dpma_apply_visibility seam every other secondary query in this
		// class already uses. `rest_post_search_query` is core since WP 5.1
		// (developer.wordpress.org/reference/hooks/rest_post_search_query/;
		// confirmed against wp-includes/rest-api/search/class-wp-rest-post-search-handler.php),
		// comfortably below this plugin's WP 6.7 floor.
		add_filter( 'rest_post_search_query', array( $this, 'force_visibility_on_rest_search' ), 10, 2 );
		// F-S53-01 — `wp/v2/search?type=term` runs its own term query, past the
		// taxonomy query filters below. `rest_term_search_query` is core since
		// WP 5.6 (wp-includes/rest-api/search/class-wp-rest-term-search-handler.php).
		add_filter( 'rest_term_search_query', array( $this, 'filter_rest_term_search_query' ), 10, 2 );

		// Term routes need the same gate: the plugin taxonomies are
		// show_in_rest (the editor sidebar requires it), and core's terms
		// controller otherwise lists every term — including terms attached
		// only to documents the requester cannot view — with counts derived
		// from all published posts. Constrain each taxonomy's term listing to
		// terms on requester-accessible objects, and re-derive each returned
		// term's count from those objects so restricted-set sizes don't leak.
		foreach ( $this->taxonomy_object_map() as $taxonomy => $object_cpt ) {
			add_filter(
				"rest_{$taxonomy}_query",
				function ( $args, $request ) use ( $object_cpt ) {
					return $this->filter_rest_terms_query( (array) $args, $request, (string) $object_cpt );
				},
				10,
				2
			);
			add_filter(
				"rest_prepare_{$taxonomy}",
				function ( $response, $term, $request ) use ( $object_cpt ) {
					return $this->filter_rest_prepare_term( $response, $term, $request, (string) $object_cpt );
				},
				10,
				3
			);
		}
	}

	/**
	 * SEC-1 — Force SQL-level visibility filtering on the core `wp/v2/search`
	 * post search query.
	 *
	 * `WP_REST_Post_Search_Handler::search_items()` builds its own `WP_Query`
	 * that is never the main query, so `evaluate_filter_query()`'s context
	 * gate would otherwise skip it entirely regardless of post_type. Setting
	 * the existing `dpma_apply_visibility` opt-in query var routes it through
	 * the same gate every other secondary query in this class already uses;
	 * the capability bypass ({@see current_user_bypasses_audience()}) inside
	 * that gate still applies, so admins/auditors are unaffected.
	 *
	 * F-S41-01 — every context is gated, `edit` included. The context is a
	 * parameter the requester supplies, and the search controller's permission
	 * check does not depend on it, so it is no authority to skip the gate. The
	 * gate itself admits whoever may see more: the audience bypass, and the
	 * edit arm ({@see edit_arm_args()}) for the requester's own items.
	 *
	 * @param array            $query_args WP_Query args the search handler will run.
	 * @param \WP_REST_Request $request    REST request (unused: no context opts out).
	 * @return array
	 */
	public function force_visibility_on_rest_search( array $query_args, $request ): array {
		$query_args['dpma_apply_visibility'] = true;
		return $query_args;
	}

	/**
	 * Whether a REST request may see the unfiltered term surface.
	 *
	 * Edit-context requests (the block editor sidebar, quick edit) and users
	 * who can author the content the taxonomy attaches to need the complete
	 * term list to do their job; the visibility gate is for the read surface.
	 * OOS-PHP-05: "can author" is the attached type's own primitive, not core's
	 * edit_posts.
	 *
	 * @param \WP_REST_Request $request    REST request.
	 * @param string           $object_cpt Post type the taxonomy attaches to.
	 * @return bool
	 */
	private function rest_terms_request_is_privileged( $request, string $object_cpt ): bool {
		if ( 'edit' === (string) $request['context'] ) {
			return true;
		}
		return self::current_user_sees_every_term( $object_cpt );
	}

	/**
	 * Whether the current user may see every term of a taxonomy, by who they are
	 * rather than by anything the request says: an audience bypass, or a user who
	 * can author the type the taxonomy attaches to.
	 *
	 * @param string $object_cpt Post type the taxonomy attaches to.
	 * @return bool
	 */
	private static function current_user_sees_every_term( string $object_cpt ): bool {
		return self::current_user_bypasses_audience() || current_user_can( self::edit_capability_for( $object_cpt ) );
	}

	/**
	 * F-S37-03 — whether a REST request may see a term's stored, corpus-wide
	 * `count`.
	 *
	 * A different question from {@see rest_terms_request_is_privileged()}:
	 * an author who may edit only their own items (B1R-6/7 'own' reach) needs
	 * the complete term list to author, but cannot view others' gated items,
	 * so the stored count would disclose how many restricted items carry the
	 * term. Only the edit context (core requires the taxonomy's `edit_terms`),
	 * an audience bypass, or an editor of every item of the type sees it raw.
	 *
	 * @param \WP_REST_Request $request    REST request.
	 * @param string           $object_cpt Post type the taxonomy attaches to.
	 * @return bool
	 */
	private function rest_term_counts_are_privileged( $request, string $object_cpt ): bool {
		if ( 'edit' === (string) $request['context'] ) {
			return true;
		}
		return self::current_user_bypasses_audience() || 'others' === self::edit_reach( $object_cpt, 'current_user_can' );
	}

	/**
	 * Constrain a core-REST term listing to terms attached to objects the
	 * requester can view (read context).
	 *
	 * F-S53-01 — `?post=<id>` is folded into the same object set. Core reads a
	 * surviving `post` argument in preference to `object_ids`, which named the
	 * terms of a document the requester cannot view.
	 *
	 * @param array            $args       WP_Term_Query args the controller will run.
	 * @param \WP_REST_Request $request    REST request.
	 * @param string           $object_cpt Post type the taxonomy attaches to.
	 * @return array
	 */
	public function filter_rest_terms_query( array $args, $request, string $object_cpt ): array {
		if ( $this->rest_terms_request_is_privileged( $request, $object_cpt ) ) {
			return $args;
		}

		$accessible = $this->get_accessible_object_ids( $object_cpt );

		if ( ! empty( $args['post'] ) ) {
			$accessible = array_intersect( $accessible, array( (int) $args['post'] ) );
			unset( $args['post'] );
		}

		// object_ids restricts the term query to terms assigned to these
		// objects; array(0) matches nothing, so no term leaks when the
		// requester can view no objects at all.
		$args['object_ids'] = empty( $accessible ) ? array( 0 ) : array_values( $accessible );
		$args['hide_empty'] = true;

		return $args;
	}

	/**
	 * F-S53-01 — `wp/v2/search?type=term` leaves out every term no object the
	 * requester can view carries, the rule {@see filter_rest_terms_query()}
	 * applies to the term listings.
	 *
	 * One search spans several taxonomies, so the gate is an ID list rather than
	 * `object_ids`, which would also narrow the taxonomies it has no say over.
	 * Core ignores `exclude` once `include` is set, so an include is narrowed
	 * too. One left empty must end as a query for nothing, and neither form of
	 * include says that: an empty one is no restriction, and on WP 6.7 so is
	 * array( 0 ), whose imploded '0' core reads as empty after it has dropped
	 * `exclude`. An `object_ids` of array( 0 ) does, on every supported core.
	 *
	 * Asks who the requester is, never {@see rest_terms_request_is_privileged()}:
	 * its `edit` arm trusts a parameter the requester supplies, and this route's
	 * permission check does not depend on it (F-S41-01).
	 *
	 * @param array            $args    WP_Term_Query args the search handler will run.
	 * @param \WP_REST_Request $request REST request (unused: no parameter opts out).
	 * @return array
	 */
	public function filter_rest_term_search_query( array $args, $request ): array {
		$searched = (array) ( $args['taxonomy'] ?? array() );
		$hidden   = array();
		foreach ( $this->taxonomy_object_map() as $taxonomy => $object_cpt ) {
			if ( in_array( $taxonomy, $searched, true ) && ! self::current_user_sees_every_term( $object_cpt ) ) {
				$hidden = array_merge( $hidden, $this->hidden_term_ids( $object_cpt, $taxonomy ) );
			}
		}

		if ( array() === $hidden ) {
			return $args;
		}

		if ( ! empty( $args['include'] ) ) {
			$args['include'] = array_values( array_diff( wp_parse_id_list( $args['include'] ), $hidden ) );
			if ( array() === $args['include'] ) {
				$args['object_ids'] = array( 0 );
			}
		}
		// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Access control on a term query, not a post listing: excludes the terms no object this viewer can see carries; the list is bounded by that hidden term set and must reach get_terms() before it counts or pages.
		$args['exclude'] = array_values( array_unique( array_merge( wp_parse_id_list( $args['exclude'] ?? array() ), $hidden ) ) );

		return $args;
	}

	/**
	 * The terms of a taxonomy no object the requester can view carries.
	 *
	 * @param string $object_cpt Post type the taxonomy attaches to.
	 * @param string $taxonomy   Taxonomy.
	 * @return int[]
	 */
	private function hidden_term_ids( string $object_cpt, string $taxonomy ): array {
		$terms = get_terms(
			array(
				'taxonomy'               => $taxonomy,
				'fields'                 => 'ids',
				'hide_empty'             => false,
				'update_term_meta_cache' => false,
			)
		);
		// Only an unregistered taxonomy errors here, and the search it came from
		// answers nothing for one.
		if ( ! is_array( $terms ) ) {
			return array();
		}

		return array_values(
			array_diff(
				array_map( 'intval', $terms ),
				array_keys( $this->get_accessible_term_counts( $object_cpt, $taxonomy ) )
			)
		);
	}

	/**
	 * Re-derive a term's count from requester-accessible objects (read context).
	 *
	 * The stored term count spans all published posts, so even a term that
	 * survives the object_ids constraint would otherwise disclose how many
	 * restricted documents carry it. Own-reach authors see the full list
	 * but this re-derived count ({@see rest_term_counts_are_privileged()}).
	 *
	 * @param \WP_REST_Response $response   Prepared term response.
	 * @param \WP_Term          $term       Term object.
	 * @param \WP_REST_Request  $request    REST request.
	 * @param string            $object_cpt Post type the taxonomy attaches to.
	 * @return \WP_REST_Response
	 */
	public function filter_rest_prepare_term( $response, $term, $request, string $object_cpt ) {
		if ( $this->rest_term_counts_are_privileged( $request, $object_cpt ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( ! is_array( $data ) || ! array_key_exists( 'count', $data ) ) {
			return $response;
		}

		$counts        = $this->get_accessible_term_counts( $object_cpt, (string) $term->taxonomy );
		$data['count'] = $counts[ (int) $term->term_id ] ?? 0;
		$response->set_data( $data );

		return $response;
	}

	/**
	 * PF-F33-3 — how many requester-visible objects carry each term of a
	 * taxonomy, computed once per request for the whole term listing rather
	 * than one get_objects_in_term() query per prepared term.
	 *
	 * One `all_with_object_id` term query over the accessible IDs returns a
	 * row per (object, term) pair, so tallying the rows by term_id gives each
	 * term's visible count. The ID list is chunked to keep the IN() bounded on
	 * a large library; every chunk is read, so nothing is dropped.
	 *
	 * @param string $object_cpt Post type the taxonomy attaches to.
	 * @param string $taxonomy   Taxonomy.
	 * @return array<int,int> term_id => visible object count.
	 */
	private function get_accessible_term_counts( string $object_cpt, string $taxonomy ): array {
		$key = $object_cpt . '|' . $taxonomy;
		if ( isset( $this->accessible_term_counts[ $key ] ) ) {
			return $this->accessible_term_counts[ $key ];
		}

		$counts = array();
		foreach ( array_chunk( $this->get_accessible_object_ids( $object_cpt ), 1000 ) as $chunk ) {
			$terms = wp_get_object_terms(
				$chunk,
				$taxonomy,
				array(
					'fields'                 => 'all_with_object_id',
					'update_term_meta_cache' => false,
				)
			);
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			foreach ( $terms as $object_term ) {
				$term_id            = (int) $object_term->term_id;
				$counts[ $term_id ] = ( $counts[ $term_id ] ?? 0 ) + 1;
			}
		}

		$this->accessible_term_counts[ $key ] = $counts;
		return $counts;
	}

	/**
	 * Published, requester-viewable object IDs for a post type
	 * (request-memoized; the document list additionally rides the
	 * visible-IDs transient inside get_accessible_document_ids()).
	 *
	 * @param string $object_cpt Post type.
	 * @return int[]
	 */
	private function get_accessible_object_ids( string $object_cpt ): array {
		if ( isset( $this->accessible_object_ids[ $object_cpt ] ) ) {
			return $this->accessible_object_ids[ $object_cpt ];
		}

		if ( $object_cpt === $this->get_slugs()['document_cpt'] ) {
			$ids = $this->get_accessible_document_ids();
		} else {
			// F22-05 — FAQ (and any future) CPT: published items the requester
			// can view, through the SQL listing gate (so the OBS-1 guest setting
			// applies here as it does to every listing) in bounded batches with
			// no overall ceiling — a 500-row cap silently dropped terms whose
			// only FAQs sat past it. FAQ visibility mirrors the source
			// document's level, so user_can_view() stays as the backstop.
			// F-S41-02 — the scanned set rides the same versioned transient as
			// the document list (under its own post-type segment), so a term
			// request after the first no longer rescans every FAQ.
			$ids = $this->get_cached_scan_ids( $object_cpt );
		}

		$this->accessible_object_ids[ $object_cpt ] = $ids;
		return $ids;
	}


	/**
	 * PF-F33-5 — the requester's visible document IDs, without hydrating the
	 * documents.
	 *
	 * The REST term listings' document set (through get_accessible_object_ids()).
	 * On a cache hit the cached set is re-read as IDs only — still through the
	 * SQL listing gate and the publish status, so a stale entry cannot
	 * over-list — with no post objects, meta or term caches built. On a miss
	 * the ID scan runs (F-S41-01:
	 * it primes just the three gate keys user_can_view() reads, and hydrates no
	 * documents) and caches the set.
	 *
	 * @return int[]
	 */
	private function get_accessible_document_ids(): array {
		if ( $this->guests_see_no_documents() ) {
			return array();
		}

		return $this->get_cached_scan_ids( $this->get_slugs()['document_cpt'] );
	}

	/**
	 * A post type's requester-visible IDs: the versioned transient when it holds
	 * the set, otherwise one scan ({@see scan_visible_ids()}) whose result is
	 * cached for the next request.
	 *
	 * On a hit the cached set is re-read as IDs only — still through the SQL
	 * listing gate and the publish status, so a stale entry cannot over-list —
	 * with no post objects, meta or term caches built (PF-F33-5).
	 *
	 * @param string $object_cpt Post type.
	 * @return int[]
	 */
	private function get_cached_scan_ids( string $object_cpt ): array {
		$cached_ids = $this->get_cached_visible_ids( $object_cpt );
		if ( false === $cached_ids ) {
			$ids = $this->scan_visible_ids( $object_cpt );
			$this->cache_visible_ids( $ids, $object_cpt );
			return $ids;
		}

		$ids = array_map( 'intval', $cached_ids );
		// An empty post__in means "no restriction" to WP_Query.
		if ( array() === $ids ) {
			return array();
		}

		$query = new \WP_Query(
			array(
				'post_type'              => $object_cpt,
				'post_status'            => 'publish',
				'post__in'               => $ids,
				'orderby'                => 'none',
				'posts_per_page'         => count( $ids ),
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'dpma_apply_visibility'  => true,
			)
		);

		return array_map( 'intval', (array) $query->posts );
	}

	/**
	 * Scan a post type's published items for the ones the requester can view.
	 *
	 * Bounded batches through the SQL listing gate with no overall ceiling (a
	 * 500-row cap silently dropped terms whose only items sat past it), IDs only:
	 * no post objects, meta or term caches are built. Each batch primes the three
	 * gate keys the predicate reads ({@see prime_gate_meta()}) instead of every
	 * meta row, and {@see user_can_view()} stays the backstop (the effective-date
	 * rule, the F22-08 residual). The result is a set: no consumer reads its order,
	 * so the cached set is re-read unordered ({@see get_cached_scan_ids()}).
	 *
	 * @param string $object_cpt Post type.
	 * @return int[]
	 */
	private function scan_visible_ids( string $object_cpt ): array {
		/**
		 * Filter how many posts each visible-ID scan query reads.
		 *
		 * A site-tuning knob: smaller batches bound each query's memory, larger
		 * ones run fewer queries. The scan has no overall ceiling, so the
		 * batch size never changes which items are found. Coerced to an
		 * integer of at least 1.
		 *
		 * @param int $batch Posts per scan query. Default 500.
		 */
		$batch = max( 1, (int) apply_filters( 'dpma_visibility_scan_batch', 500 ) );
		$ids   = array();
		$paged = 1;
		do {
			$query     = new \WP_Query(
				array(
					'post_type'              => $object_cpt,
					'post_status'            => 'publish',
					'posts_per_page'         => $batch,
					'paged'                  => $paged,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					'dpma_apply_visibility'  => true,
				)
			);
			$batch_ids = array_map( 'intval', (array) $query->posts );
			if ( array() !== $batch_ids ) {
				$this->prime_gate_meta( $batch_ids );
			}
			foreach ( $batch_ids as $post_id ) {
				if ( $this->user_can_view( $post_id ) ) {
					$ids[] = $post_id;
				}
			}
			$fetched = count( $batch_ids );
			++$paged;
		} while ( $fetched === $batch );

		return $ids;
	}

	/**
	 * Force visibility filtering on a core-REST collection query.
	 *
	 * Read context is always gated in SQL. OOS-PHP-09 — so is the edit
	 * context, unless the requester may edit every item of the type (its
	 * `edit_others_posts` primitive): core's get_items() appends whatever
	 * {@see filter_rest_prepare_item()} returns, so a row left to that gate
	 * reached the collection as a refusal element and `X-WP-Total` still
	 * counted it. The gate's edit arm ({@see edit_arm_args()}) admits the
	 * requester's own items whatever their audience, the superset of what
	 * {@see is_rest_edit_by_editor()} lets through, and an audience bypass
	 * (admin, auditor) is applied inside the gate itself. The prepare-time
	 * gate stays the per-item backstop.
	 *
	 * @param array            $args    WP_Query args the controller will run.
	 * @param \WP_REST_Request $request REST request.
	 * @return array
	 */
	public function filter_rest_collection_query( array $args, $request ): array {
		$post_type = $args['post_type'] ?? '';
		if ( 'edit' === (string) $request['context'] && is_string( $post_type )
			&& 'others' === self::edit_reach( $post_type, 'current_user_can' ) ) {
			$args['dpma_apply_visibility'] = false;
			return $args;
		}
		$args['dpma_apply_visibility'] = true;
		return $args;
	}

	/**
	 * B1R-4 — `GET /wp/v2/media` leaves out every attachment whose parent is a
	 * document or FAQ the requester may not view: each item carries the
	 * parent's id (`post`) and a link nested under its slug.
	 *
	 * F-S41-02 (LEAD-16) — the edit context is gated too. The route's
	 * permission check is class-level (`edit_posts`, held by Authors and
	 * Contributors), not per item, so leaving it to that check let the item set
	 * and `X-WP-Total` disclose the attachments of gated items. The rule is
	 * {@see denied_media_parents()}; a parent the requester may edit stays
	 * listed, because the view predicate admits its editors.
	 *
	 * @param array            $args    WP_Query args the controller will run.
	 * @param \WP_REST_Request $request REST request.
	 * @return array
	 */
	public function filter_rest_media_query( array $args, $request ): array {
		return self::exclude_parents( $args, $this->denied_media_parents( 'edit' === (string) $request['context'] ) );
	}

	/**
	 * OOS-26 — the admin-ajax `query-attachments` grid (the Media Library and
	 * the media modal) leaves out the attachments of documents and FAQs the
	 * requester may not view.
	 *
	 * Core checks only `upload_files` there, a class-level capability that
	 * Authors hold, so the grid listed the attachments of gated items, and
	 * each one carries its parent's id and title. It is an editing surface,
	 * gated by the rule the REST media collection's edit context uses
	 * ({@see denied_media_parents()}).
	 *
	 * @param array $query WP_Query args for the attachment grid.
	 * @return array
	 */
	public function filter_ajax_query_attachments_args( $query ): array {
		return self::exclude_parents( (array) $query, $this->denied_media_parents( true ) );
	}

	/**
	 * F-S53-02 — the classic link dialog (`wp-link-ajax`) leaves out the documents
	 * and FAQs the requester may not view.
	 *
	 * `_WP_Editors::wp_link_query()` runs with `suppress_filters`, so anyone with
	 * the dialog could search every gated title and read its permalink. wp-admin
	 * is no viewer context, so the query is opted into the SQL gate rather than its
	 * rows dropped from `wp_link_query`: a page of 20 denied rows would come back
	 * empty, which the dialog takes for the last page. The gate's edit arm keeps
	 * the requester's own items. An audience bypass keeps core's query as it was.
	 *
	 * @param array $query WP_Query args for the link dialog.
	 * @return array
	 */
	public function gate_link_dialog_query( $query ): array {
		$query = (array) $query;
		if ( self::current_user_bypasses_audience() ) {
			return $query;
		}
		$query['suppress_filters']      = false;
		$query['dpma_apply_visibility'] = true;
		return $query;
	}

	/**
	 * F-S53-02 — the Attach dialog (`find-posts`) leaves out the documents and
	 * FAQs the requester may not view, by the rule of
	 * {@see gate_link_dialog_query()}.
	 *
	 * Core offers no filter on this query, a get_posts() in every status, so the
	 * opt-in is made here: WP_Query reads `suppress_filters` again after
	 * `pre_get_posts`. A query inside the action that declared itself a system
	 * computation (`dpma_apply_visibility => false`) stays one.
	 *
	 * @param \WP_Query $query Query being prepared.
	 * @return void
	 */
	public function gate_find_posts_query( \WP_Query $query ): void {
		if ( ! doing_action( 'wp_ajax_find-posts' ) || false === $query->get( 'dpma_apply_visibility', null ) ) {
			return;
		}
		if ( self::current_user_bypasses_audience() ) {
			return;
		}
		$query->set( 'suppress_filters', false );
		$query->set( 'dpma_apply_visibility', true );
	}

	/**
	 * Add parents to a query's `post_parent__not_in`, keeping any it holds.
	 *
	 * @param array $args   WP_Query args.
	 * @param int[] $denied Parent IDs to leave out.
	 * @return array
	 */
	private static function exclude_parents( array $args, array $denied ): array {
		if ( array() === $denied ) {
			return $args;
		}
		$existing                    = isset( $args['post_parent__not_in'] ) ? array_map( 'intval', (array) $args['post_parent__not_in'] ) : array();
		$args['post_parent__not_in'] = array_values( array_unique( array_merge( $existing, $denied ) ) );
		return $args;
	}

	/**
	 * The documents and FAQs with attachments that the requester may not view,
	 * for the media gates ({@see filter_rest_media_query()},
	 * {@see filter_ajax_query_attachments_args()}).
	 *
	 * The parents are the gated items that have attachments at all, found in
	 * one query and decided by the view predicate itself ({@see user_can_view()},
	 * meta primed in one read), so drafts and every audience rule are judged
	 * exactly as on the item's own page. Nothing is denied to an audience
	 * bypass (admin, auditor), nor, in an editing context, to a user who may
	 * edit every document and every FAQ ({@see edits_every_gated_item()}): they
	 * can view them all, so the parent scan is skipped.
	 *
	 * @param bool $edit_context Whether the request is an editing one (REST `context=edit`).
	 * @return int[]
	 */
	private function denied_media_parents( bool $edit_context ): array {
		if ( self::current_user_bypasses_audience() || ( $edit_context && $this->edits_every_gated_item() ) ) {
			return array();
		}

		$parents = $this->gated_parents_with_attachments();
		if ( array() === $parents ) {
			return array();
		}

		$this->prime_gate_meta( $parents );
		$denied = array();
		foreach ( $parents as $parent ) {
			if ( ! $this->user_can_view( $parent ) ) {
				$denied[] = $parent;
			}
		}
		return $denied;
	}

	/**
	 * Whether the current user's editing reach is 'others' for both the
	 * document type and the FAQ type, so they may edit (and so view) every
	 * gated item. A type that is not configured asks nothing.
	 *
	 * @return bool
	 */
	private function edits_every_gated_item(): bool {
		$slugs = $this->get_slugs();
		foreach ( array( $slugs['document_cpt'], $slugs['faq_cpt'] ) as $cpt ) {
			if ( '' !== (string) $cpt && 'others' !== self::edit_reach( (string) $cpt, 'current_user_can' ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * F-S48-02 — the documents and FAQs that have attachments, for the media
	 * gate ({@see filter_rest_media_query()}).
	 *
	 * Viewer-independent, so it is cached in the object cache and tagged with
	 * the posts `last_changed` value: core moves that value through
	 * clean_post_cache() on every post or attachment insert, update, delete,
	 * attach and detach, and on every post meta write, so a cached list is
	 * never read after the posts it was built from changed. Only the list is
	 * cached; which of these items the requester may view is decided per
	 * request. Without a persistent object cache this is a per-request memo.
	 *
	 * @return int[]
	 */
	private function gated_parents_with_attachments(): array {
		global $wpdb;
		$slugs   = $this->get_slugs();
		$key     = 'media_parents_' . md5( $slugs['document_cpt'] . '|' . $slugs['faq_cpt'] );
		$version = (string) wp_cache_get_last_changed( 'posts' );
		$cached  = wp_cache_get( $key, self::MEDIA_PARENTS_CACHE_GROUP );

		// A miss is false; a stale version is a miss.
		if ( is_array( $cached ) && isset( $cached['v'], $cached['p'] ) && $version === $cached['v'] && is_array( $cached['p'] ) ) {
			return array_map( 'intval', $cached['p'] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Distinct parents of attachments: core has no API for it short of loading every attachment. Cached just below, tagged with the posts last_changed value.
		$parents = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT a.post_parent FROM %i AS a INNER JOIN %i AS p ON p.ID = a.post_parent WHERE a.post_type = %s AND p.post_type IN ( %s, %s )',
				$wpdb->posts,
				$wpdb->posts,
				'attachment',
				$slugs['document_cpt'],
				$slugs['faq_cpt']
			)
		);
		$parents = array_map( 'intval', (array) $parents );

		wp_cache_set(
			$key,
			array(
				'v' => $version,
				'p' => $parents,
			),
			self::MEDIA_PARENTS_CACHE_GROUP
		);

		return $parents;
	}

	/**
	 * B1R-2 — refuse `GET /wp/v2/<type>/<id>` for a gated document or FAQ the
	 * requester may not view (or `GET /wp/v2/media/<id>` for an attachment of
	 * one, B1R-4), before the controller runs.
	 *
	 * Gating the prepared item ({@see filter_rest_prepare_item()}) is too late
	 * for this route: core's get_item() adds `Link: <permalink>; rel="alternate"`
	 * to whatever the prepare filter returned, so a denied response still named
	 * the slug. The refusal carries the same code and status as the prepare-time
	 * denial. The edit context is left to an editor of the item (F-S28-01); a reader
	 * named on the document passes here and the controller's `edit_post` refuses it.
	 *
	 * F-S37-01 — the request is recognised by the handler core actually matched
	 * ({@see is_own_item_handler()}), never by the route text: core matches
	 * routes case-insensitively and casts the id, so `/wp/v2/Document/<id>` and
	 * `/wp/v2/document/0<id>` reach the same get_item() and a string compare
	 * skipped them. Another type's controller (`/wp/v2/posts/<doc-id>`) is left
	 * to answer core's 404, so the refusal adds no existence oracle.
	 *
	 * Untyped on purpose, like the other public filter callbacks here.
	 *
	 * @param mixed $response Result so far (null unless an earlier filter answered).
	 * @param mixed $handler  Matched route handler.
	 * @param mixed $request  REST request.
	 * @return mixed
	 */
	public function refuse_denied_rest_item( $response, $handler = array(), $request = null ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}
		if ( ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return $response;
		}
		$params  = $request->get_url_params();
		$post_id = isset( $params['id'] ) ? absint( $params['id'] ) : 0;
		if ( ! $this->is_own_item_handler( $handler, $post_id ) || self::is_rest_edit_by_editor( $request, $post_id ) ) {
			return $response;
		}
		// B1R-4 — `/wp/v2/media/<id>` of an attachment of a gated item too: its
		// `post` field is the parent's id and its alternate the parent's slug.
		$gate_id = $this->gating_item( $post_id );
		if ( 0 === $gate_id || $this->viewer_may_read( $gate_id ) ) {
			return $response;
		}
		return new \WP_Error(
			'dpma_rest_forbidden',
			__( 'You are not permitted to view this item.', 'dantian-policy-management' ),
			array( 'status' => is_user_logged_in() ? 403 : 401 )
		);
	}

	/**
	 * F-S53-01 — refuse `GET /wp/v2/<taxonomy>/<id>` for a term no object the
	 * requester can view carries, before the controller runs.
	 *
	 * The route never fires the taxonomy query filter, so the term's name,
	 * description and slug reached anyone who asked for its ID. Refused here, not
	 * in {@see filter_rest_prepare_term()}: that filter also runs inside core's
	 * term writes, and core's delete_item() reads the prepared value as a
	 * response. Whatever the requester may not see answers as a term that does
	 * not exist, with core's code, status and English text, and so does an ID
	 * that really does not exist, so the two cannot be told apart. That includes
	 * an empty term, as the listing's `hide_empty` does.
	 *
	 * The term judged is `$request['id']`, the one core's get_item() reads, and a
	 * query parameter outranks the URL parameter there: judging the URL's ID would
	 * let `/<public-term>?id=<hidden-term>` through. The edit context is left to
	 * core's `edit_term` check, which runs after this filter.
	 *
	 * @param mixed $response Result so far (null unless an earlier filter answered).
	 * @param mixed $handler  Matched route handler.
	 * @param mixed $request  REST request.
	 * @return mixed
	 */
	public function refuse_hidden_rest_term( $response, $handler = array(), $request = null ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}
		if ( ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return $response;
		}
		$taxonomy = $this->handled_term_taxonomy( $handler );
		if ( '' === $taxonomy ) {
			return $response;
		}
		$object_cpt = $this->taxonomy_object_map()[ $taxonomy ];
		if ( $this->rest_terms_request_is_privileged( $request, $object_cpt ) ) {
			return $response;
		}
		if ( isset( $this->get_accessible_term_counts( $object_cpt, $taxonomy )[ (int) $request['id'] ] ) ) {
			return $response;
		}
		return new \WP_Error(
			'rest_term_invalid',
			__( 'Term does not exist.', 'dantian-policy-management' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * F-S53-01 — the plugin taxonomy whose single-term read a handler is: its
	 * callback is get_item() on the controller instance the taxonomy serves its
	 * routes with, the identity test of {@see is_own_item_handler()}.
	 *
	 * WP_Taxonomy::get_rest_controller() caches one controller per taxonomy, and
	 * create_initial_rest_routes() registers the routes with that same instance.
	 *
	 * @param mixed $handler Matched route handler.
	 * @return string Taxonomy, or '' for any other handler.
	 */
	private function handled_term_taxonomy( $handler ): string {
		$controller = self::get_item_controller( $handler );
		if ( null === $controller ) {
			return '';
		}
		foreach ( array_keys( $this->taxonomy_object_map() ) as $taxonomy ) {
			$object = get_taxonomy( $taxonomy );
			if ( false !== $object && $controller === $object->get_rest_controller() ) {
				return $taxonomy;
			}
		}
		return '';
	}

	/**
	 * The controller whose get_item() a matched route handler calls.
	 *
	 * @param mixed $handler Matched route handler.
	 * @return object|null Null for any other handler.
	 */
	public static function get_item_controller( $handler ): ?object {
		if ( ! is_array( $handler ) || ! isset( $handler['callback'] ) || ! is_array( $handler['callback'] ) ) {
			return null;
		}
		$callback = array_values( $handler['callback'] );
		if ( 2 !== count( $callback ) || ! is_object( $callback[0] ) || 'get_item' !== $callback[1] ) {
			return null;
		}
		return $callback[0];
	}

	/**
	 * F-S28-01 — whether a REST request is the edit context asked by a user who
	 * may edit this item.
	 *
	 * `context=edit` is a request parameter anyone can send, not proof of
	 * authority. The edit-context shortcuts ask edit_post for the item itself,
	 * so none relies on the running core refusing the edit context per item.
	 *
	 * @param mixed $request REST request.
	 * @param int   $post_id Item.
	 * @return bool
	 */
	private static function is_rest_edit_by_editor( $request, int $post_id ): bool {
		return $request instanceof \WP_REST_Request
			&& 'edit' === (string) $request['context']
			&& $post_id > 0
			&& current_user_can( 'edit_post', $post_id );
	}

	/**
	 * F-S37-01 — whether the matched handler is the single-item read of this
	 * post's own type: its callback is get_item() on the controller instance
	 * the type serves its routes with.
	 *
	 * WP_Post_Type::get_rest_controller() caches one controller per type, and
	 * create_initial_rest_routes() registers the type's routes with that same
	 * instance, so the identity compare is exact whatever the rest_base,
	 * namespace, route case or id spelling.
	 *
	 * @param mixed $handler Matched route handler.
	 * @param int   $post_id Post ID resolved from the URL.
	 * @return bool
	 */
	private function is_own_item_handler( $handler, int $post_id ): bool {
		$item_controller = self::get_item_controller( $handler );
		if ( $post_id <= 0 || null === $item_controller ) {
			return false;
		}
		// F-S48-05 — only a controller of a type this gate refuses for (document,
		// FAQ, attachment) can be the match below, so any other controller
		// (`/wp/v2/users/<id>`, `/wp/v2/comments/<id>`) is answered before the
		// post its id names is loaded. The identity compare after it is unchanged.
		if ( ! $this->is_gated_type_controller( $item_controller ) ) {
			return false;
		}
		$type = get_post_type( $post_id );
		if ( ! is_string( $type ) ) {
			return false;
		}
		$controller = get_post_type_object( $type )?->get_rest_controller();
		return null !== $controller && $item_controller === $controller;
	}

	/**
	 * F-S48-05 — whether an object is the REST controller instance of the
	 * document type, the FAQ type or attachments: the only types whose
	 * single-item read {@see refuse_denied_rest_item()} can refuse
	 * ({@see gating_item()}).
	 *
	 * Reads no post: WP_Post_Type::get_rest_controller() returns the one
	 * instance each type serves its routes with.
	 *
	 * @param object $controller Matched handler's object.
	 * @return bool
	 */
	private function is_gated_type_controller( object $controller ): bool {
		$slugs = $this->get_slugs();
		foreach ( array( $slugs['document_cpt'], $slugs['faq_cpt'], 'attachment' ) as $type ) {
			if ( get_post_type_object( $type )?->get_rest_controller() === $controller ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * F-S37-01 — a denied REST response never carries the item's permalink.
	 *
	 * Core's get_item() adds `Link: <permalink>; rel="alternate"` to whatever the
	 * prepare filters returned, so a prepare-time denial
	 * ({@see filter_rest_prepare_item()}, {@see filter_rest_prepare_attachment()})
	 * still named the slug. Every other Link relation and header is kept.
	 *
	 * @param mixed $result  Response about to be served.
	 * @param mixed $server  REST server (unused).
	 * @param mixed $request REST request (unused).
	 * @return mixed
	 */
	public function strip_denied_alternate( $result, $server = null, $request = null ) {
		unset( $server, $request );
		if ( ! $result instanceof \WP_REST_Response ) {
			return $result;
		}
		$data = $result->get_data();
		if ( ! is_array( $data ) || 'dpma_rest_forbidden' !== ( $data['code'] ?? null ) ) {
			return $result;
		}
		$headers = $result->get_headers();
		if ( ! isset( $headers['Link'] ) ) {
			return $result;
		}
		$kept = array();
		foreach ( (array) $headers['Link'] as $value ) {
			// One header value holds several `<uri>; params` entries joined by commas
			// (WP_HTTP_Response::header() with $replace false); a URI can hold a
			// comma, so split only where the next entry opens.
			foreach ( (array) preg_split( '/,\s*(?=<)/', (string) $value ) as $entry ) {
				if ( '' !== trim( (string) $entry ) && ! self::link_entry_is_alternate( (string) $entry ) ) {
					$kept[] = trim( (string) $entry );
				}
			}
		}
		if ( array() === $kept ) {
			unset( $headers['Link'] );
		} else {
			$headers['Link'] = implode( ', ', $kept );
		}
		$result->set_headers( $headers );
		return $result;
	}

	/**
	 * Whether one `<uri>; params` Link entry carries the `alternate` relation
	 * (RFC 8288: `rel` is a space-separated list, quoted or not).
	 *
	 * @param string $entry Link entry.
	 * @return bool
	 */
	private static function link_entry_is_alternate( string $entry ): bool {
		$params = (string) preg_replace( '/^\s*<[^>]*>/', '', $entry );
		if ( ! preg_match( '/;\s*rel\s*=\s*(?:"([^"]*)"|([^\s;,]+))/i', $params, $match ) ) {
			return false;
		}
		$rels = preg_split( '/\s+/', strtolower( trim( '' !== $match[1] ? $match[1] : ( $match[2] ?? '' ) ) ) );
		return in_array( 'alternate', (array) $rels, true );
	}

	/**
	 * The forbidden response a prepare-time denial returns (read context).
	 *
	 * A RESPONSE, not a WP_Error: core's single-item controller calls
	 * $response->link_header() on the prepared result, which WP_Error lacks
	 * (Call to undefined method WP_Error::link_header() → 500).
	 *
	 * @return \WP_REST_Response
	 */
	private function forbidden_rest_response(): \WP_REST_Response {
		$status = is_user_logged_in() ? 403 : 401;
		return new \WP_REST_Response(
			array(
				'code'    => 'dpma_rest_forbidden',
				'message' => __( 'You are not permitted to view this item.', 'dantian-policy-management' ),
				'data'    => array( 'status' => $status ),
			),
			$status
		);
	}

	/**
	 * Gate a single core-REST item by the same rule as the frontend (read context).
	 *
	 * The prepare-time backstop. The item's own route is refused before its
	 * callbacks run ({@see refuse_denied_rest_item()}); this catches a route or
	 * controller variant that gets past that refusal, and answers 401/403 with
	 * {@see forbidden_rest_response()} (a response, never a WP_Error: core calls
	 * link_header() on the prepared result). {@see strip_denied_alternate()}
	 * then drops the alternate Link that would name the item's slug.
	 *
	 * It does not control a collection: core's get_items() appends whatever
	 * this returns, so a denied row reaching a collection would appear as a
	 * mis-shaped `{code,message,data}` element. The read-context collection is
	 * gated in SQL by {@see filter_rest_collection_query()}, and the two gates
	 * must agree.
	 *
	 * @param \WP_REST_Response $response Prepared response.
	 * @param \WP_Post          $post     Post object.
	 * @param \WP_REST_Request  $request  REST request.
	 * @return \WP_REST_Response
	 */
	public function filter_rest_prepare_item( $response, $post, $request ) {
		if ( self::is_rest_edit_by_editor( $request, (int) $post->ID ) ) {
			return $response;
		}

		if ( $this->viewer_may_read( (int) $post->ID ) ) {
			return $response;
		}

		// Deny. The collection is gated in SQL by filter_rest_collection_query()
		// (edit context too, unless the requester may edit every item of the
		// type), so a denied row reaches this only on a single-item route the
		// refusal missed.
		return $this->forbidden_rest_response();
	}

	/**
	 * F-S37-01 — gate a single core-REST media item whose parent is a gated
	 * document or FAQ the requester may not view (read context).
	 *
	 * The before-callbacks refusal ({@see refuse_denied_rest_item()}) answers the
	 * media item route first; this is the prepare-time backstop behind it, so a
	 * route or controller variant that gets past the refusal still hands out no
	 * parent id, title or file URL. It asks what the refusal asks, so the two agree.
	 * The collection is narrowed by {@see filter_rest_media_query()}. user_can_view()
	 * applies the audience bypass itself.
	 *
	 * @param mixed $response Prepared response.
	 * @param mixed $post     Attachment.
	 * @param mixed $request  REST request.
	 * @return mixed
	 */
	public function filter_rest_prepare_attachment( $response, $post, $request ) {
		if ( ! $post instanceof \WP_Post || self::is_rest_edit_by_editor( $request, (int) $post->ID ) ) {
			return $response;
		}
		$attachment_id = (int) $post->ID;
		$parent        = $this->gating_item( $attachment_id );
		if ( 0 === $parent || $parent === $attachment_id || $this->viewer_may_read( $parent ) ) {
			return $response;
		}
		return $this->forbidden_rest_response();
	}

	/**
	 * Evaluate whether a query needs visibility filtering (uncached).
	 *
	 * `dpma_apply_visibility => true` always opts a query in (REST routes,
	 * sitemaps, first-party listings); `=> false` always opts it out (system
	 * computations). Without the var, the front-end main query and any
	 * secondary query in a viewer render context are in. Capability bypasses
	 * (admin, auditor) still apply.
	 *
	 * @param \WP_Query $query Query object.
	 * @return bool
	 */
	private function evaluate_filter_query( \WP_Query $query ): bool {
		// Explicit system opt-out: a query that declares
		// `dpma_apply_visibility => false` is a computation over every document
		// (acknowledgement obligations, cron, exports, shared caches), never a
		// listing for the current viewer.
		if ( false === $query->get( 'dpma_apply_visibility', null ) ) {
			return false;
		}

		$forced = (bool) $query->get( 'dpma_apply_visibility' );

		// Context gate. An explicit opt-in is always filtered. Otherwise a
		// singular request is gated by check_access(), not here, and the gate
		// applies to the front-end main query and — F22-01 — to any secondary
		// query in a viewer render context: a core Query Loop block, a widget
		// or a theme template that names our CPTs gets the default the plugin's
		// own listings opt into. Not a viewer render context: wp-admin, cron
		// and WP-CLI have no viewer; REST is gated explicitly per route (the
		// core-REST pair registered in register_rest_visibility(), ADV-C1), and
		// editor tools that run over REST must keep seeing every
		// document. First-party system queries declare the opt-out above.
		if ( ! $forced ) {
			if ( $query->is_singular() ) {
				return false;
			}
			$main_front_end = ! is_admin() && $query->is_main_query();
			if ( ! $main_front_end && ! $this->is_viewer_render_context() ) {
				return false;
			}
		}

		// Admins and auditors always see every document, regardless of how
		// the filter was triggered. Centralised in {@see current_user_bypasses_audience()}.
		if ( self::current_user_bypasses_audience() ) {
			return false;
		}

		$slugs = $this->get_slugs();

		// SEC-1 scope test — normalisation, taxonomy check and default-deny
		// all live in query_in_scope(). The default-deny is safe to enable
		// unconditionally here because the context gate above has already
		// restricted this method to an explicit opt-in, the main query or a
		// viewer render context, and it is resolved-type exact (PF-F33-1): a
		// theme's recent-posts widget resolves to `post` and stays out of
		// scope. See the matching SEC-1 comment in add_visibility_where(),
		// which scopes the resulting SQL condition to our post types so the
		// default-deny doesn't strip every ordinary post/page from search
		// results.
		return $this->query_in_scope(
			$query,
			array( $slugs['document_cpt'], $slugs['faq_cpt'] ),
			true
		);
	}

	/**
	 * F22-01 — whether this request renders for a viewer: not wp-admin, not
	 * cron, not a REST request, not WP-CLI.
	 *
	 * @return bool
	 */
	private function is_viewer_render_context(): bool {
		return ! is_admin()
			&& ! wp_doing_cron()
			&& ! wp_is_serving_rest_request()
			&& ! ( defined( 'WP_CLI' ) && WP_CLI );
	}

	/**
	 * Add visibility JOIN clause
	 *
	 * @param string    $join  JOIN clause.
	 * @param \WP_Query $query Query object.
	 * @return string
	 */
	public function add_visibility_join( string $join, \WP_Query $query ): string {
		if ( ! $this->should_filter_query( $query ) ) {
			return $join;
		}

		global $wpdb;

		// Privacy gate uses `dpma_confidentiality` as the single source
		// of truth — `public` slug opens access without login; anything else
		// (or unset) is role-gated via the audience check below. For FAQs
		// the confidentiality value is mirrored from the linked source
		// document on every save so the JOIN works uniformly across CPTs.
		$join .= $wpdb->prepare(
			' LEFT JOIN %i AS dpma_visibility ON (%i.ID = dpma_visibility.post_id AND dpma_visibility.meta_key = %s)',
			$wpdb->postmeta,
			$wpdb->posts,
			'dpma_confidentiality'
		);
		// D-8 — the audience is matched on term relationships in the WHERE
		// clause (add_visibility_where()), with no meta join.

		return $join;
	}

	/**
	 * Add visibility WHERE clause.
	 *
	 * The whole clause is ONE `$wpdb->prepare()` with a fixed
	 * format, appended to `$where` once. Every value is a replacement
	 * argument, including the audience-role LIKE patterns: their `%`
	 * wildcards are only ever arguments, never part of a format, so prepare()
	 * quotes and placeholder-escapes them like any core `LIKE %s` query. (The
	 * old reason for concatenating per-role prepared fragments — a prepared
	 * fragment's `%` would corrupt a second prepare() used as a format — is
	 * gone with the second prepare().) The branches are selected by `%d`
	 * switches the optimiser folds, not by different formats.
	 *
	 * SEC-1: should_filter_query() also filters queries that declare no
	 * post_type, `any`, or a mixed list (core search, feeds, wp/v2/search),
	 * which are NOT limited to our CPTs. The clause therefore only constrains
	 * our documents/FAQs: every other post type (posts, pages, other plugins'
	 * CPTs, which carry no dpma_confidentiality row, so the column is NULL)
	 * passes through the `post_type NOT IN` escape.
	 *
	 * For our posts:
	 *  - `dpma_confidentiality = 'public'` opens access without login;
	 *  - otherwise a logged-in viewer passes when the audience is unrestricted
	 *    (no audience role) or names one of the viewer's roles.
	 *    FREE-H3: an unrestricted audience on a Restricted or Confidential post
	 *    admits nobody through this arm;
	 *  - B1R-6/7: whatever the audience, a logged-in viewer passes on a post
	 *    they can edit — the type's edit-others switch, or its edit switch and
	 *    `post_author` = the viewer ({@see edit_arm_args()}, the SQL form of
	 *    {@see can_edit_item()});
	 *  - OBS-1 ({@see guests_see_no_documents()}): the governance option that
	 *    keeps ALL documents/FAQs, Public ones included, out of anonymous
	 *    discovery sets switches the whole branch off (`allow = 0`). Every
	 *    surface that reaches this builder gets it for free — core search,
	 *    the feed, wp/v2/search, taxonomy queries and the plugin's own
	 *    listings — the same seam SEC-1 hardened, not a second narrower gate.
	 *    Direct access (a permalink, a REST single item) is governed by
	 *    user_can_view() alone: this controls discoverability, not access.
	 *
	 * D-8 — the audience branch reads the `dpma_audience_role` relationships, in
	 * one prepare(); see {@see audience_terms_where()}.
	 *
	 * @param string    $where WHERE clause.
	 * @param \WP_Query $query Query object.
	 * @return string
	 */
	public function add_visibility_where( string $where, \WP_Query $query ): string {
		if ( ! $this->should_filter_query( $query ) ) {
			return $where;
		}

		global $wpdb;

		$slugs     = $this->get_slugs();
		$logged_in = is_user_logged_in();
		// 0 = OBS-1 guest: no document/FAQ row may match.
		$allow = $this->guests_see_no_documents() ? 0 : 1;
		// B1R-6/7 — the users who can edit an item see it, whatever its audience.
		$edit_args = $this->edit_arm_args( $slugs );

		return $where . $this->audience_terms_where( $slugs, $logged_in, $allow, $edit_args );
	}

	/**
	 * B1R-6/7 — the arguments of the listing form of {@see can_edit_item()},
	 * the edit arm both WHERE forms open their signed-in branch with:
	 * `( ( posts.post_type = <document> AND ( <others> = 1 OR ( <own> = 1 AND
	 * posts.post_author = <viewer> ) ) ) OR ( …the same for the FAQ type… ) )`.
	 * The switches are `%d` constants the optimiser folds, so a viewer with no
	 * editing primitive pays nothing.
	 *
	 * @param array<string,string> $slugs The document and FAQ post types.
	 * @return array<int,mixed> Always twelve values, six per type, in clause order.
	 */
	private function edit_arm_args( array $slugs ): array {
		global $wpdb;
		$user_id = get_current_user_id();
		$args    = array();
		foreach ( array( $slugs['document_cpt'], $slugs['faq_cpt'] ) as $type ) {
			$reach = $user_id > 0 ? self::edit_reach( (string) $type, 'current_user_can' ) : '';
			array_push(
				$args,
				$wpdb->posts,
				(string) $type,
				'others' === $reach ? 1 : 0,
				'own' === $reach ? 1 : 0,
				$wpdb->posts,
				$user_id
			);
		}
		return $args;
	}

	/**
	 * D-8 — the visibility WHERE clause once the audience is a term list.
	 *
	 * The SEC-1 escape, the OBS-1 switch and the `public` branch come first. A logged-in viewer then passes when the post holds one of
	 * the viewer's role terms, or holds the sentinel and no other audience
	 * term (the SQL keeps the restriction-wins invariant itself, whatever the
	 * stored rows) — never on a Restricted or Confidential post (FREE-H3,
	 * {@see empty_audience_admits()}). B1R-6/7: the users who can edit the post
	 * pass first, whatever its audience ({@see edit_arm_args()}). Each
	 * subquery is a primary-key lookup on term_relationships (object_id,
	 * term_taxonomy_id).
	 *
	 * Fails closed: the viewer's role and the sentinel term_taxonomy_ids are
	 * resolved in PHP ({@see Role_Terms::tt_ids_for()}); a list that resolves to
	 * nothing is `IN ( 0 )` and an unresolved sentinel is `0`, which match no
	 * row. A post with no audience term matches neither EXISTS and is hidden,
	 * as {@see evaluate_view()} hides it. Guests never reach the branch (the
	 * logged-in switch is 0) and need no lookup.
	 *
	 * @param array<string,string> $slugs       The document and FAQ post types.
	 * @param bool                 $logged_in   Whether the viewer is signed in.
	 * @param int                  $allow       0 when OBS-1 hides every document from this guest.
	 * @param array<int,mixed>     $edit_args   The edit arm's arguments ({@see edit_arm_args()}).
	 * @return string
	 */
	private function audience_terms_where( array $slugs, bool $logged_in, int $allow, array $edit_args ): string {
		global $wpdb;

		$role_tt     = array();
		$sentinel_tt = 0;
		if ( $logged_in ) {
			$role_tt     = Audience_Store::tt_ids_for( array_map( 'strval', (array) wp_get_current_user()->roles ) );
			$sentinel    = Audience_Store::tt_ids_for( array( Audience_Store::SENTINEL ) );
			$sentinel_tt = (int) ( $sentinel[0] ?? 0 );
		}
		$role_tt = array_values( array_filter( array_map( 'intval', $role_tt ) ) );
		if ( array() === $role_tt ) {
			// Matches no relationship (term_taxonomy_id is never 0).
			$role_tt = array( 0 );
		}

		// The viewer's role term_taxonomy_ids go LAST. The
		// values travel as one array (prepare() accepts that form), the shape
		// PHPCS recognises for a dynamic IN list.
		return $wpdb->prepare(
			' AND ( %i.post_type NOT IN ( %s, %s )
				OR ( %d = 1 AND (
					dpma_visibility.meta_value = %s
					OR ( %d = 1 AND (
						( ( %i.post_type = %s AND ( %d = 1 OR ( %d = 1 AND %i.post_author = %d ) ) ) OR ( %i.post_type = %s AND ( %d = 1 OR ( %d = 1 AND %i.post_author = %d ) ) ) )
						OR ( EXISTS ( SELECT 1 FROM %i AS dpma_aud_s WHERE dpma_aud_s.object_id = %i.ID AND dpma_aud_s.term_taxonomy_id = %d )
							AND NOT EXISTS ( SELECT 1 FROM %i AS dpma_aud_o INNER JOIN %i AS dpma_aud_x ON dpma_aud_x.term_taxonomy_id = dpma_aud_o.term_taxonomy_id WHERE dpma_aud_o.object_id = %i.ID AND dpma_aud_x.taxonomy = %s AND dpma_aud_o.term_taxonomy_id <> %d )
							AND ( dpma_visibility.meta_value IS NULL OR dpma_visibility.meta_value NOT IN ( %s, %s ) ) )
						OR EXISTS ( SELECT 1 FROM %i AS dpma_aud_r WHERE dpma_aud_r.object_id = %i.ID AND dpma_aud_r.term_taxonomy_id IN ( ' . implode( ', ', array_fill( 0, count( $role_tt ), '%d' ) ) . ' ) )
					) )
				) ) )',
			array_merge(
				array(
					$wpdb->posts,
					$slugs['document_cpt'],
					$slugs['faq_cpt'],
					$allow,
					'public',
					$logged_in ? 1 : 0,
				),
				$edit_args,
				array(
					$wpdb->term_relationships,
					$wpdb->posts,
					$sentinel_tt,
					$wpdb->term_relationships,
					$wpdb->term_taxonomy,
					$wpdb->posts,
					Audience_Store::TAXONOMY,
					$sentinel_tt,
					self::FAIL_CLOSED_LEVELS[0],
					self::FAIL_CLOSED_LEVELS[1],
					$wpdb->term_relationships,
					$wpdb->posts,
				),
				$role_tt
			)
		);
	}

	/**
	 * OBS-1 — whether the current (anonymous) visitor should see NO
	 * documents/FAQs at all in filtered discovery result sets, per the
	 * `dpma_hide_documents_from_guests` governance setting. The option name
	 * states what it does — documents are excluded entirely, not merely
	 * title-redacted — so it cannot be mistaken for a lighter-touch toggle.
	 *
	 * Single source of truth consumed by {@see self::add_visibility_where()}
	 * (the SQL-level gate every listing goes through) and answered early by
	 * {@see self::get_accessible_document_ids()}, so a guest under the setting
	 * costs no scan at all.
	 *
	 * Public so listing surfaces that are not SQL-gated end to end (the
	 * `[dpma_documents]` shortcode) can show the login gate instead of an empty
	 * or partial list (F28-01).
	 *
	 * @return bool
	 */
	public function guests_see_no_documents(): bool {
		return (bool) get_option( 'dpma_hide_documents_from_guests', false ) && ! is_user_logged_in();
	}

	/**
	 * The identity a cached, visibility-filtered listing is shared under: the
	 * inputs the visibility predicate (and its SQL form, add_visibility_where())
	 * actually reads. `'guest'` for a logged-out visitor, otherwise a hash of
	 * the role set, the audience bypass, the document-author capability and,
	 * per type, how far the viewer's editing primitives reach (B1R-6/7) — with
	 * the user id when they edit only their own items. The hash is keyed with the
	 * site's salt (wp_hash()), so the user id cannot be read back out of a cache key.
	 *
	 * Public so every per-viewer listing cache (the visible-ID cache here, the
	 * KB bucket map) keys on the SAME identity as the predicate it caches
	 * (F-S36-01): a cache keyed on roles alone put a logged-in roleless user's
	 * map under the guest entry, and gave a per-user bypass holder's map to
	 * every peer.
	 *
	 * @return string
	 */
	public function listing_identity(): string {
		if ( ! is_user_logged_in() ) {
			return 'guest';
		}

		$user = wp_get_current_user();

		// F5-02 — identity must be the CAPABILITIES the predicate actually
		// reads, not the role set the docs describe.
		//
		// resolve_user_can_view() decides with current_user_bypasses_audience()
		// (manage_options / dpma_view_all_documents, plus anything the
		// dpma_user_bypasses_audience filter adds) and current_user_can_author()
		// (the Document type's own primitive — OOS-PHP-05). WordPress supports
		// per-user capability grants and membership plugins use them
		// routinely — so a single subscriber granted dpma_view_all_documents
		// ran the cold-cache scan, had every published document pass
		// user_can_view(), and wrote that complete ID list under
		// md5( 'subscriber' ). Every other subscriber then read the
		// full corpus — titles, links, hub listings — straight from cache, with
		// no per-user check between the cache read and the post__in fetch.
		//
		// Hashing the three decision inputs alongside the roles keeps peers
		// sharing a bucket while splitting anyone the predicate treats
		// differently. It is intentionally the PREDICATE's inputs, not "all
		// capabilities": a key derived from the full capability map would
		// fragment per-user on any site using granular caps and turn a shared
		// cache into a per-user one.
		$roles = array_map( 'strval', (array) $user->roles );
		sort( $roles );

		// B1R-6/7 — the per-item editing rule reads, per type, whether the
		// viewer edits others' items (a shared bucket) or only their own (the
		// set then depends on who they are, so the user id is part of it).
		$edits = array();
		$slugs = $this->get_slugs();
		foreach ( array( $slugs['document_cpt'], $slugs['faq_cpt'] ) as $type ) {
			$reach          = self::edit_reach( (string) $type, 'current_user_can' );
			$edits[ $type ] = 'own' === $reach ? 'own:' . (int) $user->ID : $reach;
		}

		$identity = array(
			'roles'  => $roles,
			'bypass' => self::current_user_bypasses_audience(),
			'editor' => self::current_user_can_author(),
			'edits'  => $edits,
		);

		// PV-F-S56-01 — a keyed hash (the site's salt), not a bare md5(): the
		// identity carries the user ID for an editor who edits only their own
		// items, and an unkeyed digest of {roles, flags, ID} can be reversed to it
		// by trying IDs. wp_hash() is still 32 hex characters, so the transient
		// name stays inside the 172-character ceiling, and it is stable across
		// requests, so peers still share a bucket.
		return wp_hash( (string) wp_json_encode( $identity ), 'nonce' );
	}

	/**
	 * The visibility cache version: the counter clear_visibility_cache() bumps on
	 * every write that can change who sees what.
	 *
	 * Public so a cache of visibility-filtered output that outlives a request (the
	 * search and FAQ REST responses, F-S49-04) can carry the counter in its key and
	 * be orphaned by the same writes that invalidate the visibility caches, rather
	 * than only by a post save.
	 *
	 * @return int
	 */
	public function cache_version(): int {
		return (int) get_option( self::CACHE_VERSION_OPTION, 1 );
	}

	/**
	 * Get cache key for current user's visibility context.
	 *
	 * @param string $object_cpt Post type; '' (or the document type) for the document list.
	 * @return string
	 */
	private function get_visibility_cache_key( string $object_cpt = '' ): string {
		// F5-03/F5-04 — every key carries the cache version, so invalidation is
		// one update_option() rather than a LIKE-DELETE over wp_options. See
		// bump_visibility_cache_version(). Same O(1) pattern the hub cache
		// adopted in M-4 (perf audit 2026-05-06) and this cache never did.
		$version = (int) get_option( self::CACHE_VERSION_OPTION, 1 );

		// F-S27-02 — the effective-date gate compares with today's site date, so
		// the visible set changes at site midnight with no write to invalidate
		// it. The day is part of the bucket; yesterday's buckets expire on the TTL.
		// F-S41-02 — the document list keeps its key as it was. Any other post type
		// (the FAQ scan) adds a suffix of its own under the same registered
		// `dpma_visible_docs_v` prefix, and carries the guests-see-no-documents
		// setting: that setting reaches such a listing only through the SQL gate and
		// toggling it moves no version, so a set cached while it was on must not be
		// served after it is turned off.
		$suffix = '';
		if ( '' !== $object_cpt && $object_cpt !== $this->get_slugs()['document_cpt'] ) {
			$suffix = '_cpt_' . sanitize_key( $object_cpt ) . ( $this->guests_see_no_documents() ? '_gh' : '' );
		}

		return 'dpma_visible_docs_v' . $version . '_' . wp_date( 'Y-m-d' ) . '_' . $this->listing_identity() . $suffix;
	}

	/**
	 * Invalidate every visibility cache in O(1).
	 *
	 * Bumping a version that every key embeds replaces the previous
	 * `DELETE … WHERE option_name LIKE '_transient_dpma_visible_docs_%'`, which
	 * had two problems:
	 *
	 * - It was a **no-op under a persistent object cache** (F5-03). With Redis
	 *   or Memcached installed, set_transient() writes no `_transient_*` row to
	 *   wp_options at all, so both DELETEs matched zero rows and every stale
	 *   per-role list survived until the 5-minute TTL. A role removed from a
	 *   document's audience kept seeing it for up to five minutes — on the
	 *   configurations most likely to be a production site.
	 * - It ran twice per meta write (F5-04). Every document save writes
	 *   dpma_audience and dpma_confidentiality, so an ordinary editor save cost
	 *   2–4 unindexed LIKE scans over wp_options — one of the hottest tables on
	 *   a WordPress site — and a bulk import cost 2N–4N inside the request.
	 *
	 * Orphaned old-version transients are left to expire on their own 5-minute
	 * TTL; they are unreachable the moment the version moves.
	 */
	private function bump_visibility_cache_version(): void {
		$version = (int) get_option( self::CACHE_VERSION_OPTION, 1 );

		// Autoloaded: read on every request that builds a cache key, so it must
		// ride the alloptions bootstrap query rather than cost a lookup each time.
		update_option( self::CACHE_VERSION_OPTION, $version + 1, true );
	}

	/**
	 * Get cached visible document IDs for current user.
	 *
	 * Returns array of post IDs the user can access, or false if not cached.
	 *
	 * @param string $object_cpt Post type; '' for the document list.
	 * @return array|false
	 */
	private function get_cached_visible_ids( string $object_cpt = '' ) {
		$cache_key = $this->get_visibility_cache_key( $object_cpt );
		$cached    = get_transient( $cache_key );

		if ( false !== $cached && is_array( $cached ) ) {
			return $cached;
		}

		return false;
	}

	/**
	 * Cache visible document IDs for current user.
	 *
	 * @param array  $ids        Array of accessible post IDs.
	 * @param string $object_cpt Post type; '' for the document list.
	 */
	private function cache_visible_ids( array $ids, string $object_cpt = '' ): void {
		$cache_key = $this->get_visibility_cache_key( $object_cpt );

		/**
		 * Filter the cache duration for visibility results.
		 *
		 * F-S41-06 — coerced to an integer; zero or less means "do not cache"
		 * (each request rescans), never "cache forever", which is what
		 * set_transient() makes of an expiration of 0.
		 *
		 * @param int $duration Cache duration in seconds. Default 5 minutes.
		 */
		$duration = (int) apply_filters( 'dpma_visibility_cache_duration', 5 * MINUTE_IN_SECONDS );
		if ( $duration <= 0 ) {
			return;
		}

		set_transient( $cache_key, $ids, $duration );
	}

	/**
	 * Clear visibility cache for a specific role or all roles.
	 *
	 * Call this when audience settings change on a document.
	 *
	 * @param string|null $role Specific role to clear, or null for all.
	 */
	public function clear_visibility_cache( ?string $role = null ): void {
		// F5-02/F5-03/F5-04 — one version bump invalidates every bucket.
		//
		// The $role argument is now advisory. It cannot be honoured precisely
		// any more and should not be: keys are derived from the predicate's
		// capability inputs (F5-02), not from a role slug, so "the transient
		// for role X" is no longer a single addressable entry. Invalidating
		// everything is both correct and O(1), where the old targeted branch
		// was correct-but-narrow and the bulk branch was broken outright under
		// an object cache. Signature kept — it is public and an extension may call it.
		unset( $role );

		// F5-04 — coalesce to one write per request. Register the flush lazily
		// so a request that never touches visibility meta adds no hook.
		if ( $this->cache_invalidation_pending ) {
			// A flush is already owed. Before shutdown it is registered; during
			// shutdown a pending flag means its priority-5 slot has not run yet
			// (that flush clears the flag), so it still covers this call.
			return;
		}

		$this->cache_invalidation_pending = true;

		// OOS-01 — once shutdown has begun, a deferred flush cannot be relied
		// on: WP_Hook skips a callback added during a hook's drain at a priority
		// the drain has already passed, so a first call from a priority-10
		// shutdown callback would set the flag and never bump. Flush now.
		if ( did_action( 'shutdown' ) ) {
			$this->flush_pending_cache_invalidation();
			return;
		}

		add_action( 'shutdown', array( $this, 'flush_pending_cache_invalidation' ), 5 );
	}

	/**
	 * F5-04 — perform the coalesced invalidation once, on shutdown.
	 *
	 * Public because it is a hook callback. Idempotent: the flag is cleared
	 * first, so a second shutdown pass (or a direct call) cannot double-bump.
	 */
	public function flush_pending_cache_invalidation(): void {
		if ( ! $this->cache_invalidation_pending ) {
			return;
		}

		$this->cache_invalidation_pending = false;
		$this->bump_visibility_cache_version();
		// SP-1 — the sitemaps SEO plugins cache were built from the old sets.
		// Loaded with the plugin; a standalone load of this class has none.
		if ( class_exists( Seo_Sitemaps::class ) ) {
			Seo_Sitemaps::purge_caches();
		}
	}

	/**
	 * Check if access was denied for current request
	 *
	 * @return bool
	 */
	public function is_access_denied(): bool {
		return $this->access_denied;
	}
}
