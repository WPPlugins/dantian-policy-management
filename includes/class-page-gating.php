<?php
/**
 * Page Gating Manager
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Page_Gating
 *
 * Handles page and post access gating based on document acknowledgment requirements.
 *
 * Logged-in visitors who have not met a page's requirements are shown an
 * informative intercept page listing the outstanding documents, rather than
 * being silently redirected. Logged-out visitors cannot acknowledge anything,
 * so they are sent to the login screen with a return-to for the gated page.
 */
class Page_Gating {

	/**
	 * Singleton instance
	 *
	 * @var Page_Gating|null
	 */
	private static ?Page_Gating $instance = null;

	/**
	 * Query arg carrying the gated page ID from the intercept to a document
	 * (R101-26). An integer ID, never a URL: the return link is rebuilt from
	 * the page's own permalink after validation, so no request-controlled
	 * redirect target exists.
	 */
	public const RETURN_PARAM = 'dpma_gate_return';

	/**
	 * Cached gating rules (avoid repeated get_option calls in the same request).
	 *
	 * @var array|null
	 */
	private ?array $rules_cache = null;

	/**
	 * Cached lookup of gated page IDs for fast is-this-page-gated checks.
	 * Keyed by "{type}:{id}".
	 *
	 * @var array|null
	 */
	private ?array $gated_ids_cache = null;

	/**
	 * Gated post IDs the current visitor still owes documents for, memoised per
	 * request and keyed by user id (see gated_posts_pending_for_current_visitor()).
	 *
	 * @var array<int,int[]>
	 */
	private array $pending_gated_memo = array();

	/**
	 * Whether gated_posts_pending_for_current_visitor() is mid-computation, so a
	 * query the computation itself runs cannot re-enter the query guards.
	 *
	 * @var bool
	 */
	private bool $resolving_pending = false;

	/**
	 * Per-request answers of document_is_gone(), keyed by document ID. A missing
	 * post is not negative-cached, so without this every rule asking about it
	 * would read the database again.
	 *
	 * @var array<int,bool>
	 */
	private array $gone_documents = array();

	/**
	 * Get singleton instance
	 *
	 * @return Page_Gating
	 */
	public static function instance(): Page_Gating {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		add_action( 'template_redirect', array( $this, 'check_page_gating' ), 5 );

		// F17-01 — template_redirect only guards the page's own URL. The same
		// requirements also guard the content wherever it is served WITHOUT that
		// template: the REST API, and every place the text is output for a post
		// that is not the visitor's own singular view of it (feeds, search,
		// archives, the blog index, Query Loop and Latest Posts blocks, AJAX).
		add_action( 'rest_api_init', array( $this, 'register_rest_guards' ) );
		add_filter( 'the_content', array( $this, 'filter_gated_content' ), 1 );
		add_filter( 'get_the_excerpt', array( $this, 'filter_gated_excerpt' ), 1, 2 );

		// F-S31-01 — the comments attached to a gated post are served by the comment
		// feeds, wp/v2/comments and the Recent Comments widget without ever reaching
		// the post's template. Attached on init, once the stored rules are readable.
		add_action( 'init', array( $this, 'register_query_guards' ) );

		// F-2 — a rule on a deleted document keeps its page blocked, so the people
		// who can fix it are told wherever they are likely to be working.
		add_action( 'admin_notices', array( $this, 'maybe_show_broken_rule_notice' ) );
	}

	/*
	───────────────────────────────────────────────────────────
	 *  Core check (template_redirect)
	 * ─────────────────────────────────────────────────────────── */

	/**
	 * Check if the current page/post requires document acknowledgments.
	 *
	 * Applies to logged-out visitors as well as logged-in ones: a gate that
	 * exempted anonymous traffic would be a no-op for exactly the audience it
	 * exists to cover. The logged-in/logged-out decision is therefore deferred
	 * until the request is already known to hit a gated page with outstanding
	 * requirements — see step 7.
	 *
	 * Performance notes:
	 *  - Exits immediately for admin screens and administrator roles.
	 *  - Anonymous requests still short-circuit on the first cheap miss: the
	 *    feature flag, an empty rule set, or the keyed gated-page lookup.
	 *  - The option read is auto-cached by WP after the first load.
	 *  - A fast keyed lookup prevents iterating all rules for every page.
	 */
	public function check_page_gating(): void {
		// 0. Feature gate — page gating is opt-in. When disabled, never enforce
		// (rules may still be stored, but they are inert until re-enabled).
		if ( ! Feature_Flags::is_page_gating_enabled() ) {
			return;
		}

		// 1. Cheapest checks first. Deliberately NOT short-circuiting on
		// is_user_logged_in() — anonymous requests must be evaluated too, and
		// their auth state is handled at step 7 once the page is known to be
		// gated. Bailing here is what made gating a no-op for logged-out
		// traffic.
		if ( is_admin() || current_user_can( 'manage_options' ) ) {
			return;
		}

		// 2. Load rules (cached for the request)
		$rules = $this->get_rules();

		if ( empty( $rules ) ) {
			return;
		}

		// 3. Identify the queried post. Only a post can be gated: on an author
		// archive the queried object is a WP_User, whose ->ID is a user id and
		// must never be looked up as a post id (F17-05). WP_Post rather than
		// is_singular(), so the static posts page (is_home) stays gateable.
		$queried = get_queried_object();

		if ( ! $queried instanceof \WP_Post ) {
			return;
		}

		$current_id = (int) $queried->ID;
		$user_id    = get_current_user_id();

		// 4-6. Is this page gated, and which required documents are outstanding?
		$pending = $this->pending_documents( $current_id, (string) get_post_type( $current_id ), $user_id );

		if ( empty( $pending ) ) {
			return; // Not gated, or all acknowledged — allow access.
		}

		// 6b. A feed carries the post's comments to a client that can neither log
		// in nor acknowledge anything — for any visitor, signed in or not. Refuse
		// it outright, as core does for a password-protected post's comment feed.
		if ( is_feed() ) {
			$this->deny_feed();
			return;
		}

		// 7. The page is gated and its requirements are unmet. Only now does auth
		// state matter: a logged-out visitor has no identity to record an
		// acknowledgment against, so the intercept page would be a dead end.
		// Send them to log in first and return them here afterwards, at which
		// point the logged-in path below takes over.
		if ( 0 === $user_id ) {
			$this->redirect_to_login( $current_id );
			return;
		}

		// 8. The intercept's document links carry this page's ID
		// (document_link()); after acknowledging, the document's banner offers
		// a way back (gate_return_target()) — R101-26.

		// 9. Show an intercept page explaining the block
		$this->render_gating_intercept( $queried, $pending );
	}

	/**
	 * The documents a visitor still has to acknowledge before they may read a post.
	 *
	 * The one definition of "this post is held closed for this visitor", shared by
	 * the template gate (check_page_gating) and the data-layer guards (REST, feed
	 * and search), so the content cannot be reachable on a route the gate does not
	 * cover (F17-01). Callers own the "should the gate apply to this request"
	 * decisions — feature flag, administrators, request context.
	 *
	 * @param int    $post_id   Post being read.
	 * @param string $post_type Its post type.
	 * @param int    $user_id   Visitor (0 = logged out).
	 * @return int[] Outstanding document IDs; empty when the post is not gated or
	 *               every requirement is met.
	 */
	private function pending_documents( int $post_id, string $post_type, int $user_id ): array {
		$rules = $this->get_rules();

		// Fast lookup — is this page even gated?
		if ( empty( $rules ) || ! $this->is_page_gated( $post_id, $post_type ) ) {
			return array();
		}

		// Gather required documents for this page.
		$required_docs = $this->get_required_documents( $post_id, $post_type, $rules );

		if ( empty( $required_docs ) ) {
			return array();
		}

		// A logged-out visitor cannot hold an acknowledgement, so every required
		// document is outstanding for them — exactly what the loop below would
		// conclude after a guaranteed-miss lookup per document. The caller sends
		// them to log in; their eligibility is not judged here (F5-09 below).
		if ( 0 === $user_id ) {
			return $required_docs;
		}

		// Check acknowledgment status for each document.
		$ack_manager = Acknowledgements::instance();
		// One load of what the lookups below read, per kind: the post rows, the
		// document meta the obligation predicate reads, the acknowledgement-role and
		// audience terms (neither the post nor the meta prime loads those), and this
		// user's acknowledgement rows. The per-document reads are then cache hits.
		// Every step skips what is already warm, so the walk's bulk prime makes the
		// repeat per rule cost PHP only.
		$ack_manager->prime_obligation_batch( $required_docs, $user_id );
		$pending = array(); // Documents the user still needs to acknowledge.

		// F5-09 — a document can only hold the gate closed if the user is
		// actually able to open it.
		//
		// The gate used to block on has_valid_acknowledgement() alone, while the
		// acknowledgement banner — the ONLY way to satisfy it — renders solely
		// when user_must_acknowledge() and user_can_view() both pass, and
		// handle_acknowledgement() refuses the AJAX submit on the same two.
		// So a user outside the document's audience, or unable to view it at
		// all, was served a 403 intercept naming a document they could not
		// acknowledge, linking to a page that renders "Access Restricted". There
		// was no escape short of an administrator editing the rule.
		//
		// Requiring the same two predicates here makes the gate satisfiable by
		// construction: anything that can block is something the user can act on.
		// A logged-out visitor (user_id 0) is excluded from this filtering —
		// they have no audience membership yet, and the caller sends them to
		// log in rather than judging their eligibility (handled above).
		$visibility = Visibility::instance();

		foreach ( $required_docs as $doc_id ) {
			// F-2 — a deleted or trashed document fails closed, and the F5-09 rule
			// above does not release it: the visitor cannot act on it, but neither
			// can the requirement be met, and the rule is the administrator's to
			// change. First in the loop, because an old acknowledgement row must not
			// count: with the post gone, the version it is checked against is only
			// the fallback.
			if ( $this->document_is_gone( $doc_id ) ) {
				$pending[] = $doc_id;
				continue;
			}

			if ( $ack_manager->has_valid_acknowledgement( $doc_id, $user_id ) ) {
				continue;
			}

			if ( ! $ack_manager->user_must_acknowledge( $doc_id, $user_id ) ) {
				continue;
			}

			if ( ! $visibility->user_can_view_as( $doc_id, $user_id ) ) {
				continue;
			}

			$pending[] = $doc_id;
		}

		return $pending;
	}

	/**
	 * Whether a required document no longer exists for anyone to acknowledge: its
	 * post is missing, in the trash, or has since become another post type.
	 *
	 * A draft or private document is not gone: it is still there to publish.
	 *
	 * @param int $doc_id Document ID.
	 * @return bool
	 */
	private function document_is_gone( int $doc_id ): bool {
		if ( ! isset( $this->gone_documents[ $doc_id ] ) ) {
			$document = get_post( $doc_id );

			$this->gone_documents[ $doc_id ] = ! $document
				|| 'trash' === $document->post_status
				|| Content_Keys::document() !== $document->post_type;
		}

		return $this->gone_documents[ $doc_id ];
	}

	/**
	 * The rules a deleted or trashed document is holding closed (F-2).
	 *
	 * A document retired before it was trashed is left out: get_required_documents()
	 * drops it, so it blocks nothing and there is nothing to warn about.
	 *
	 * @return array<int,int[]> Gone document IDs, keyed by gated page ID.
	 */
	public function broken_rules(): array {
		$documents = $this->rule_targets()['documents'];

		if ( array() === $documents ) {
			return array();
		}

		_prime_post_caches( $documents, false, false );

		$broken = array();

		foreach ( $this->get_rules() as $rule ) {
			if ( ! is_array( $rule ) || ! isset( $rule['page_id'], $rule['page_type'] ) ) {
				continue;
			}

			$page_id = absint( $rule['page_id'] );

			if ( $page_id <= 0 ) {
				continue;
			}

			foreach ( (array) ( $rule['required_documents'] ?? array() ) as $document_id ) {
				$document_id = absint( $document_id );

				if ( $document_id > 0 && $this->document_is_gone( $document_id ) && Document_Status::is_active( $document_id ) ) {
					$broken[ $page_id ][ $document_id ] = $document_id;
				}
			}
		}

		return array_map( 'array_values', $broken );
	}

	/**
	 * Tell an administrator that a rule is blocking a page on a deleted document (F-2).
	 *
	 * Only an administrator can change the rules, so only they see it. It shows on
	 * the Dashboard, the plugin's own screens and the Documents list, where deleting
	 * a document happens, and stays until the rule is fixed: it is not dismissible
	 * because the page is blocked for as long as it shows.
	 *
	 * @return void
	 */
	public function maybe_show_broken_rule_notice(): void {
		if ( ! Feature_Flags::is_page_gating_enabled() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen ) {
			return;
		}

		$is_documents_list = 'edit' === $screen->base && Content_Keys::document() === $screen->post_type;

		if ( 'dashboard' !== $screen->id && ! str_contains( $screen->id, '_page_dpma-' ) && ! $is_documents_list ) {
			return;
		}

		$count = count( $this->broken_rules() );

		if ( 0 === $count ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of page gating rules. */
					_n(
						'%d page gating rule requires a deleted document, so its page stays blocked for everyone except administrators.',
						'%d page gating rules require a deleted document, so their pages stay blocked for everyone except administrators.',
						$count,
						'dantian-policy-management'
					),
					$count
				)
			),
			esc_url( add_query_arg( array( 'page' => 'dpma-page-gating' ), admin_url( 'admin.php' ) ) ),
			esc_html__( 'Review the page gating rules', 'dantian-policy-management' )
		);
	}

	/**
	 * Whether the data-layer guards apply to this request at all.
	 *
	 * Mirrors the front-end gate's own exemptions: feature off, admin screens,
	 * administrators. admin-ajax.php runs with is_admin() true but serves
	 * visitors (load-more and live-search handlers), so it is not an exempt
	 * admin screen.
	 *
	 * @return bool
	 */
	private function data_guard_applies(): bool {
		return Feature_Flags::is_page_gating_enabled()
			&& ! ( is_admin() && ! wp_doing_ajax() )
			&& ! current_user_can( 'manage_options' );
	}

	/**
	 * Refuse a feed of a gated post whose requirements are unmet (F-S31-01).
	 *
	 * An empty 403: a feed reader cannot act on an intercept page, and nothing
	 * about the post's comments may be served to it.
	 */
	private function deny_feed(): void {
		status_header( 403 );
		nocache_headers();
		exit;
	}

	/**
	 * Attach the query guards, only when page gating is on and rules exist.
	 *
	 * `pre_get_comments` covers the `wp/v2/comments` collection and the Recent
	 * Comments widget (both build a WP_Comment_Query). The comment feeds do not:
	 * WP_Query writes their SQL itself, so `comment_feed_where` covers them. Nor
	 * does `wp/v2/comments/<id>`, which reads get_comment(), so
	 * `rest_request_before_callbacks` covers that. `pre_get_posts` covers
	 * every search that builds a WP_Query (front-end `?s=`, `wp/v2/{type}?search=`,
	 * `wp/v2/search`).
	 */
	public function register_query_guards(): void {
		if ( ! Feature_Flags::is_page_gating_enabled() || array() === $this->get_rules() ) {
			return;
		}

		add_action( 'pre_get_comments', array( $this, 'guard_comment_query' ) );
		add_filter( 'comment_feed_where', array( $this, 'guard_comment_feed_where' ) );
		add_filter( 'rest_request_before_callbacks', array( $this, 'refuse_gated_rest_comment' ), 10, 3 );
		add_action( 'pre_get_posts', array( $this, 'guard_search_query' ) );
	}

	/**
	 * The gated posts whose requirements the current visitor has not met.
	 *
	 * One answer per request and visitor, shared by every query guard, so a page
	 * of comment or search queries costs one evaluation of the rule set (every
	 * stored rule: the set is not capped, so its pages and documents are primed in
	 * bulk before the first is judged). Callers own the "should the gate apply to this request" decision
	 * ({@see data_guard_applies()}).
	 *
	 * @return int[] Post IDs.
	 */
	private function gated_posts_pending_for_current_visitor(): array {
		$user_id = get_current_user_id();

		if ( isset( $this->pending_gated_memo[ $user_id ] ) ) {
			return $this->pending_gated_memo[ $user_id ];
		}

		// Evaluating the rules reads documents and acknowledgements; if any of that
		// runs a query of its own, it must not re-enter the guards.
		if ( $this->resolving_pending ) {
			return array();
		}

		$this->resolving_pending = true;
		$pending_ids             = array();

		try {
			$this->prime_rule_targets( $user_id );

			$seen = array();

			foreach ( $this->get_rules() as $rule ) {
				if ( ! is_array( $rule ) || ! isset( $rule['page_id'], $rule['page_type'] ) ) {
					continue;
				}

				$page_id   = absint( $rule['page_id'] );
				$page_type = (string) $rule['page_type'];
				$key       = $page_type . ':' . $page_id;

				// A rule gates a post only of the type it names (as the template gate sees it).
				if ( $page_id <= 0 || isset( $seen[ $key ] ) || get_post_type( $page_id ) !== $page_type ) {
					continue;
				}
				$seen[ $key ] = true;

				if ( array() !== $this->pending_documents( $page_id, $page_type, $user_id ) ) {
					$pending_ids[] = $page_id;
				}
			}
		} finally {
			$this->resolving_pending = false;
		}

		$this->pending_gated_memo[ $user_id ] = $pending_ids;

		return $pending_ids;
	}

	/**
	 * The post IDs a comment query is restricted to by `post_id` or `post__in`.
	 *
	 * `wp/v2/comments?post=` maps to `post__in`, the singular comment feed to
	 * `post_id`. Core ANDs each into the WHERE clause, so the results lie within
	 * the scope. Empty when the query names no post (or only zeros): an unscoped
	 * query, which the caller treats as reaching every post.
	 *
	 * @param \WP_Comment_Query $query Query about to run.
	 * @return int[]
	 */
	private function comment_query_scope( \WP_Comment_Query $query ): array {
		$post_id = isset( $query->query_vars['post_id'] ) ? absint( $query->query_vars['post_id'] ) : 0;

		if ( $post_id > 0 ) {
			return array( $post_id );
		}

		if ( empty( $query->query_vars['post__in'] ) ) {
			return array();
		}

		return array_values( array_filter( wp_parse_id_list( $query->query_vars['post__in'] ) ) );
	}

	/**
	 * The pages and required documents every stored rule names.
	 *
	 * @return array{pages: int[], documents: int[]} Distinct IDs, zeros dropped.
	 */
	private function rule_targets(): array {
		$pages     = array();
		$documents = array();

		foreach ( $this->get_rules() as $rule ) {
			if ( ! is_array( $rule ) || ! isset( $rule['page_id'], $rule['page_type'] ) ) {
				continue;
			}

			$page_id = absint( $rule['page_id'] );

			if ( $page_id <= 0 ) {
				continue;
			}

			$pages[ $page_id ] = $page_id;

			foreach ( (array) ( $rule['required_documents'] ?? array() ) as $document_id ) {
				$document_id = absint( $document_id );

				if ( $document_id > 0 ) {
					$documents[ $document_id ] = $document_id;
				}
			}
		}

		return array(
			'pages'     => array_values( $pages ),
			'documents' => array_values( $documents ),
		);
	}

	/**
	 * Load, in bulk, what judging every rule reads, so the per-rule evaluation in
	 * {@see gated_posts_pending_for_current_visitor()} is cache hits instead of a
	 * query set apiece.
	 *
	 * Fills caches only: whatever a prime misses is read as before, so it changes
	 * what the walk costs and never its answer.
	 *
	 * @param int $user_id Visitor the walk answers for (0 = logged out).
	 */
	private function prime_rule_targets( int $user_id ): void {
		$targets = $this->rule_targets();

		if ( array() !== $targets['pages'] ) {
			// get_post_type() reads the post row; no terms or meta are read for a page.
			_prime_post_caches( $targets['pages'], false, false );
		}

		if ( array() === $targets['documents'] ) {
			return;
		}

		if ( $user_id > 0 ) {
			// Posts, the keys the obligation predicate reads, the role and audience
			// terms and this visitor's acknowledgement rows, one query per kind.
			Acknowledgements::instance()->prime_obligation_batch( $targets['documents'], $user_id );
			return;
		}

		// A logged-out visitor is held by every active requirement: only the status
		// read of get_required_documents() remains.
		_prime_post_caches( $targets['documents'], false, false );
		Visibility::instance()->prime_meta_keys( $targets['documents'], Document_Status::PREDICATE_META_KEYS );
	}

	/**
	 * Keep the comments of a gated post out of a comment query while the visitor's
	 * requirements are unmet (F-S31-01).
	 *
	 * The body is withheld everywhere (F17-01); its comments were not, and
	 * `wp/v2/comments?post=` serves them to anyone. The gated posts the visitor still owes are added to `post__not_in`.
	 *
	 * A post the visitor may edit stays in (F-S43-04), as it does in
	 * guard_rest_response(): the block editor loads a post's comments and Notes
	 * through that route, so an editor who still owes the requirements would see
	 * them missing. The exclusion is per post, so editing one gated post earns
	 * nothing on another. This query carries no request context to ask about, and
	 * `edit_post` is the authority either way.
	 *
	 * @param \WP_Comment_Query $query Query about to run (pre_get_comments).
	 */
	public function guard_comment_query( $query ): void {
		if ( ! $query instanceof \WP_Comment_Query || ! $this->data_guard_applies() ) {
			return;
		}

		// A query that names the posts it can return is judged on those posts: core
		// ANDs `post_id` / `post__in` into the WHERE, so a post outside the scope
		// cannot appear in its results and needs no exclusion. Only a scope that
		// holds no gated page may skip the rule walk; any other query (no scope, an
		// empty one, or one that reaches a gated page) takes the full answer.
		$scope = $this->comment_query_scope( $query );

		if ( array() !== $scope && array() === array_intersect( $scope, $this->rule_targets()['pages'] ) ) {
			return;
		}

		// Filtered here, not in the shared answer: the feed and search guards read it too.
		$gated = array_filter(
			$this->gated_posts_pending_for_current_visitor(),
			static fn( int $post_id ): bool => ! current_user_can( 'edit_post', $post_id )
		);

		if ( array() === $gated ) {
			return;
		}

		$existing = isset( $query->query_vars['post__not_in'] ) ? (array) $query->query_vars['post__not_in'] : array();

		// phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- Access control, not a listing filter: excludes the gated posts this visitor has not unlocked, a set bounded by the gated pages; it must stay in query_vars, which key the comment query cache, so it cannot be filtered out in PHP afterwards.
		$query->query_vars['post__not_in'] = array_values( array_unique( array_merge( array_map( 'intval', $existing ), $gated ) ) );
	}

	/**
	 * Keep the comments of a gated post out of a comment feed while the visitor's
	 * requirements are unmet (F-S43-01).
	 *
	 * WP_Query writes the comment feed SQL itself, without a WP_Comment_Query, and
	 * a site-wide or archive feed has no gated queried post for
	 * check_page_gating() to refuse.
	 *
	 * @param string $where WHERE clause of the comment feed query (comment_feed_where).
	 * @return string
	 */
	public function guard_comment_feed_where( $where ) {
		if ( ! $this->data_guard_applies() ) {
			return $where;
		}

		$gated = $this->gated_posts_pending_for_current_visitor();

		if ( array() === $gated ) {
			return $where;
		}

		global $wpdb;

		return (string) $where . $wpdb->prepare(
			' AND %i.comment_post_ID NOT IN (' . implode( ', ', array_fill( 0, count( $gated ), '%d' ) ) . ')',
			array_merge( array( $wpdb->comments ), $gated )
		);
	}

	/**
	 * Refuse `GET /wp/v2/comments/<id>` for a comment on a gated post while the
	 * visitor's requirements are unmet (F-S43-02).
	 *
	 * The item route reads get_comment(), so it never reaches
	 * guard_comment_query(). Refused here, before the controller runs, and not in
	 * `rest_prepare_comment`: that filter also runs inside core's comment writes,
	 * which read the prepared value as a response, so a WP_Error there would be
	 * fatal after the comment was stored.
	 *
	 * The comment judged is `$request['id']`, the one core's get_item() reads: a
	 * query parameter outranks the URL parameter there. The answer is the one core
	 * gives for a comment the requester may not read.
	 *
	 * @param mixed $response Result so far (null unless an earlier filter answered).
	 * @param mixed $handler  Matched route handler.
	 * @param mixed $request  REST request.
	 * @return mixed
	 */
	public function refuse_gated_rest_comment( $response, $handler = array(), $request = null ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}

		if ( ! in_array( $request->get_method(), array( 'GET', 'HEAD' ), true ) ) {
			return $response;
		}

		if ( ! Visibility::get_item_controller( $handler ) instanceof \WP_REST_Comments_Controller || ! $this->data_guard_applies() ) {
			return $response;
		}

		// get_comment() reads the global comment when handed an empty ID.
		$comment_id = (int) $request['id'];
		$comment    = $comment_id > 0 ? get_comment( $comment_id ) : null;

		if ( ! $comment instanceof \WP_Comment ) {
			return $response;
		}

		$post_id = (int) $comment->comment_post_ID;

		if ( ! in_array( $post_id, $this->gated_posts_pending_for_current_visitor(), true ) ) {
			return $response;
		}

		// The same rule as guard_rest_response(): the edit context is a request
		// parameter, not proof of authority (F-S28-01).
		if ( 'edit' === $request['context'] && current_user_can( 'edit_post', $post_id ) ) {
			return $response;
		}

		return new \WP_Error(
			'rest_cannot_read',
			__( 'Sorry, you are not allowed to read this comment.', 'dantian-policy-management' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Keep a gated post out of search results while the visitor's requirements
	 * are unmet (F-S31-02).
	 *
	 * Search matches `post_content` in SQL, before text_is_withheld() ever sees
	 * the row, so whether a term occurs in a withheld body was observable from
	 * which results came back. Excluding the post from the query closes that
	 * oracle; its title and existence stay public elsewhere. Runs alongside
	 * Visibility's own pre_get_posts search scoping (SEC-1): that narrows by
	 * audience and effective date and never touches `post__in` or `post__not_in`,
	 * so the two compose in either order.
	 *
	 * The exclusion is written where core will honour it (F-S43-03). `page_id`,
	 * `attachment_id` and `p` outrank `post__in`, which outranks `post__not_in`,
	 * and core ignores the lower arms. A gated ID var is cleared, not only
	 * outvoted: on a query that finds nothing, redirect_canonical() reads those
	 * vars and would send the visitor on to the post. `name`, `pagename` and the
	 * like AND with `post__not_in`, so they need no branch.
	 *
	 * @param \WP_Query $query Query being prepared (pre_get_posts).
	 */
	public function guard_search_query( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $this->data_guard_applies() ) {
			return;
		}

		if ( ! $query->is_search() && '' === trim( (string) $query->get( 's' ) ) ) {
			return;
		}

		$gated = $this->gated_posts_pending_for_current_visitor();

		if ( array() === $gated ) {
			return;
		}

		$named_gated = false;

		foreach ( array( 'page_id', 'attachment_id', 'p' ) as $id_var ) {
			if ( in_array( absint( $query->get( $id_var ) ), $gated, true ) ) {
				$query->set( $id_var, 0 );
				$named_gated = true;
			}
		}

		if ( $named_gated ) {
			$query->set( 'post__in', array( 0 ) );
			return;
		}

		$post_in = array_filter( array_map( 'intval', (array) $query->get( 'post__in', array() ) ) );

		if ( array() !== $post_in ) {
			$kept = array_values( array_diff( $post_in, $gated ) );
			$query->set( 'post__in', array() === $kept ? array( 0 ) : $kept );
			return;
		}

		$existing = $query->get( 'post__not_in' );
		$existing = is_array( $existing ) ? $existing : array();

		$query->set( 'post__not_in', array_values( array_unique( array_merge( array_map( 'intval', $existing ), $gated ) ) ) );
	}

	/**
	 * Hook the REST guard onto every post type that carries a gating rule.
	 *
	 * The types are only known from the stored rules, so the per-type
	 * `rest_prepare_{$type}` filters are attached here, once the REST API boots.
	 */
	public function register_rest_guards(): void {
		if ( ! Feature_Flags::is_page_gating_enabled() ) {
			return;
		}

		$types = array();
		foreach ( $this->get_rules() as $rule ) {
			if ( isset( $rule['page_type'] ) && is_string( $rule['page_type'] ) && '' !== $rule['page_type'] ) {
				$types[ sanitize_key( $rule['page_type'] ) ] = true;
			}
		}

		foreach ( array_keys( $types ) as $type ) {
			add_filter( "rest_prepare_{$type}", array( $this, 'guard_rest_response' ), 10, 3 );
		}
	}

	/**
	 * Withhold the body of a gated post from a REST response while the visitor's
	 * requirements are unmet (F17-01).
	 *
	 * Core serves `content.rendered` and `excerpt.rendered` of any published post
	 * to anyone, which made a "locked" page readable at `wp/v2/pages/{id}`. The
	 * response keeps its shape and the title (so a client can say what is locked)
	 * and is flagged `protected`, exactly as core marks a password-protected post.
	 *
	 * @param \WP_REST_Response $response Prepared response.
	 * @param \WP_Post          $post     The post.
	 * @param \WP_REST_Request  $request  The request.
	 * @return \WP_REST_Response
	 */
	public function guard_rest_response( $response, $post, $request ) {
		if ( ! $response instanceof \WP_REST_Response || ! $post instanceof \WP_Post || ! $this->data_guard_applies() ) {
			return $response;
		}

		// The block editor needs the body to open the post. F-S28-01: the edit
		// context is a request parameter, not proof of authority, so the body is
		// served only to a user who may edit this post, whatever the running core
		// checks per collection item.
		if ( $request instanceof \WP_REST_Request && 'edit' === $request->get_param( 'context' ) && current_user_can( 'edit_post', (int) $post->ID ) ) {
			return $response;
		}

		if ( empty( $this->pending_documents( (int) $post->ID, (string) $post->post_type, get_current_user_id() ) ) ) {
			return $response;
		}

		$data = $response->get_data();

		if ( ! is_array( $data ) ) {
			return $response;
		}

		foreach ( array( 'content', 'excerpt' ) as $field ) {
			if ( isset( $data[ $field ] ) && is_array( $data[ $field ] ) ) {
				$data[ $field ]['rendered']  = '';
				$data[ $field ]['protected'] = true;
				// The edit context also carries the unrendered source.
				if ( array_key_exists( 'raw', $data[ $field ] ) ) {
					$data[ $field ]['raw'] = '';
				}
			}
		}

		$response->set_data( $data );

		return $response;
	}

	/**
	 * Whether a gated post's text is about to be output outside its own page.
	 *
	 * The data-layer rule is about the content, not the context: a gated post's
	 * body and excerpt are withheld from a visitor with unmet requirements
	 * everywhere EXCEPT the one place check_page_gating() already admitted them —
	 * the post's own singular main-query view. That covers feeds (which never
	 * reach the intercept), search, archives, the blog index, Query Loop and
	 * Latest Posts blocks, and AJAX load-more handlers, without naming each.
	 *
	 * @param int $post_id Post whose text is being output.
	 * @return bool
	 */
	private function text_is_withheld( int $post_id ): bool {
		if ( $post_id <= 0 || ! $this->data_guard_applies() ) {
			return false;
		}

		// The post's own singular view: the template gate has already decided it.
		if ( is_singular() && get_queried_object_id() === $post_id && is_main_query() && in_the_loop() ) {
			return false;
		}

		return ! empty( $this->pending_documents( $post_id, (string) get_post_type( $post_id ), get_current_user_id() ) );
	}

	/**
	 * Replace a gated post's content with a notice outside its own page.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public function filter_gated_content( $content ) {
		if ( ! $this->text_is_withheld( (int) get_the_ID() ) ) {
			return $content;
		}

		return '<p class="dpma-gated-notice">' . $this->withheld_notice() . '</p>';
	}

	/**
	 * Replace a gated post's excerpt with a notice outside its own page.
	 *
	 * @param string        $excerpt Post excerpt.
	 * @param \WP_Post|null $post    The post.
	 * @return string
	 */
	public function filter_gated_excerpt( $excerpt, $post = null ) {
		$post_id = $post instanceof \WP_Post ? (int) $post->ID : (int) get_the_ID();

		if ( ! $this->text_is_withheld( $post_id ) ) {
			return $excerpt;
		}

		return $this->withheld_notice();
	}

	/**
	 * Text shown in place of withheld content.
	 *
	 * @return string
	 */
	private function withheld_notice(): string {
		return esc_html__( 'This content is available once you have read and acknowledged the required document(s).', 'dantian-policy-management' );
	}

	/**
	 * Send a logged-out visitor to the login screen, returning them to the gated
	 * page once authenticated.
	 *
	 * The destination is derived from the gated post's own permalink, never from
	 * $_SERVER['REQUEST_URI'] or a query argument, so no request-controlled data
	 * can reach the redirect target. wp_safe_redirect() additionally constrains
	 * the destination to allowed hosts.
	 *
	 * @param int $page_id The gated page the visitor requested.
	 */
	private function redirect_to_login( int $page_id ): void {
		// Contexts where a redirect is meaningless or actively harmful: the
		// login screen itself (redirect loop) and machine-readable endpoints,
		// whose clients cannot follow a login flow. template_redirect does not
		// fire for REST/AJAX/cron and wp-login.php never loads the template
		// hierarchy, so these are defence in depth, not the primary protection.
		if ( wp_doing_ajax() || wp_doing_cron() || is_feed() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return;
		}

		if ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) {
			return;
		}

		$return_to = get_permalink( $page_id );

		if ( ! is_string( $return_to ) || '' === $return_to ) {
			$return_to = home_url( '/' );
		}

		wp_safe_redirect( wp_login_url( $return_to ) );
		exit;
	}

	/**
	 * Link to a required document from a gate's intercept, carrying the gated
	 * page ID so the document can offer a way back (R101-26).
	 *
	 * @param int $doc_id  Required document.
	 * @param int $page_id Gated page.
	 * @return string URL ('' when the document has no permalink).
	 */
	public static function document_link( int $doc_id, int $page_id ): string {
		$url = get_permalink( $doc_id );
		if ( ! is_string( $url ) || '' === $url ) {
			return '';
		}
		return add_query_arg( self::RETURN_PARAM, $page_id, $url );
	}

	/**
	 * Validate a "return to gated page" target for a document (R101-26).
	 *
	 * Only a published page that is gated AND lists this document among its
	 * requirements qualifies; the URL returned is that page's own permalink. The
	 * target comes from the query string and may be a document, so the current
	 * viewer must also be someone who may know it under its title (F-S8-01): the
	 * rule alone says nothing about who is asking.
	 *
	 * @param int $doc_id  Document being acknowledged.
	 * @param int $page_id Claimed gated page ID (from the query string).
	 * @return array{url:string,title:string}|null
	 */
	public function gate_return_target( int $doc_id, int $page_id ): ?array {
		if ( $doc_id <= 0 || $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			return null;
		}

		$page_type = (string) get_post_type( $page_id );
		if ( ! $this->is_page_gated( $page_id, $page_type ) ) {
			return null;
		}

		if ( ! in_array( $doc_id, $this->get_required_documents( $page_id, $page_type, $this->get_rules() ), true ) ) {
			return null;
		}

		if ( ! Visibility::instance()->viewer_may_know( $page_id ) ) {
			return null;
		}

		$url = get_permalink( $page_id );
		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}

		return array(
			'url'   => $url,
			'title' => (string) get_the_title( $page_id ),
		);
	}

	/*
	───────────────────────────────────────────────────────────
	 *  Intercept page
	 * ─────────────────────────────────────────────────────────── */

	/**
	 * Render an informative intercept page.
	 *
	 * Uses wp_die() with custom HTML so that:
	 *  - The requested URL stays in the browser address bar (no redirect).
	 *  - The user understands exactly why they cannot access the page.
	 *  - Links to each required policy are provided inline.
	 *  - Screen-reader users get proper heading hierarchy and role="alert".
	 *
	 * A deleted or trashed document cannot be listed: there is nothing to open, and
	 * its title and ID are not the visitor's to see (D0056). It is covered by one
	 * neutral line instead (F-2).
	 *
	 * @param \WP_Post $page    The gated page object.
	 * @param int[]    $pending IDs of un-acknowledged documents.
	 */
	private function render_gating_intercept( $page, array $pending ): void {
		$page_title = get_the_title( $page->ID );
		$actionable = array_filter( $pending, fn( $doc_id ): bool => ! $this->document_is_gone( (int) $doc_id ) );
		$blocked    = count( $actionable ) < count( $pending );

		// Build the document list HTML
		$list_items = '';
		foreach ( $actionable as $doc_id ) {
			$doc_title = get_the_title( $doc_id );
			$doc_url   = self::document_link( (int) $doc_id, (int) $page->ID );

			if ( $doc_title && $doc_url ) {
				$list_items .= sprintf(
					'<li><a href="%s">%s</a></li>',
					esc_url( $doc_url ),
					esc_html( $doc_title )
				);
			}
		}

		$count = count( $actionable );

		$heading = sprintf(
			/* translators: %s: page title */
			esc_html__( 'Action Required Before Accessing "%s"', 'dantian-policy-management' ),
			esc_html( $page_title )
		);

		$explanation = esc_html(
			_n(
				'You must read and acknowledge the following document before you can access this page:',
				'You must read and acknowledge the following documents before you can access this page:',
				$count,
				'dantian-policy-management'
			)
		);

		$back_url = wp_get_referer();
		if ( ! is_string( $back_url ) || '' === $back_url ) {
			$back_url = home_url( '/' );
		}
		$back_url = esc_url( $back_url );

		// The arrow is decorative: markup beside the msgid, hidden from screen readers.
		$back_label = '<span aria-hidden="true">&larr;</span> ' . esc_html__( 'Go Back', 'dantian-policy-management' );

		// The intercept HTML is composed with sprintf() and explicit numbered
		// placeholders rather than a heredoc, so every interpolation stays visible
		// and is escaped where its variable is assigned above:
		// - $heading, $explanation and $back_label are esc_html__() / esc_html()
		// output;
		// - $list_items is built from esc_url() + esc_html() chunks, one per item;
		// - $back_url is esc_url();
		// - $help_text is rendered by get_help_text(), which escapes internally;
		// - $unavailable is esc_html__() output.
		// wp_kses_post() at the wp_die() call below is the final net.
		$requirements = '';
		if ( array() !== $actionable ) {
			$requirements = sprintf(
				'<p>%1$s</p><ol>%2$s</ol><p>%3$s</p>',
				$explanation,
				$list_items,
				$this->get_help_text( ! $blocked )
			);
		}

		$unavailable = '';
		if ( $blocked ) {
			$unavailable = sprintf(
				'<p>%s</p>',
				esc_html__( 'This page is unavailable because a document it requires is no longer available. Please contact your site administrator.', 'dantian-policy-management' )
			);
		}

		$html = sprintf(
			'<div class="dpma-gating-intercept" role="alert">' .
				'<h1>%1$s</h1>' .
				'%2$s' .
				'%3$s' .
				'<p><a href="%4$s">%5$s</a></p>' .
			'</div>',
			$heading,
			$requirements,
			$unavailable,
			$back_url,
			$back_label
		);

		wp_die(
			wp_kses_post( $html ),
			esc_html__( 'Acknowledgement Required', 'dantian-policy-management' ),
			array(
				'response'  => 403,
				'back_link' => false,
			)
		);
	}

	/**
	 * Return the explanatory help text for the intercept page.
	 *
	 * @param bool $opens_page Whether acknowledging the listed documents opens the
	 *                         page; not when a deleted document is holding it closed.
	 * @return string Escaped HTML.
	 */
	private function get_help_text( bool $opens_page ): string {
		if ( ! $opens_page ) {
			return esc_html__(
				'Click each document link above, review the content, and complete the acknowledgement form at the bottom of the page.',
				'dantian-policy-management'
			);
		}

		return esc_html__(
			'Click each document link above, review the content, and complete the acknowledgement form at the bottom of the page. Once all required documents have been acknowledged, you will be able to access this page.',
			'dantian-policy-management'
		);
	}

	/*
	───────────────────────────────────────────────────────────
	 *  Rule helpers
	 * ─────────────────────────────────────────────────────────── */

	/**
	 * Get gating rules with per-request caching.
	 *
	 * @return array
	 */
	private function get_rules(): array {
		if ( null === $this->rules_cache ) {
			$this->rules_cache = get_option( 'dpma_page_gating_rules', array() );

			if ( ! is_array( $this->rules_cache ) ) {
				$this->rules_cache = array();
			}
		}

		return $this->rules_cache;
	}

	/**
	 * Fast check: is this page/type combination present in any rule?
	 *
	 * Builds a keyed lookup on first call so that subsequent calls are O(1).
	 *
	 * @param int    $page_id   Post ID.
	 * @param string $page_type Post type.
	 * @return bool
	 */
	private function is_page_gated( int $page_id, string $page_type ): bool {
		if ( null === $this->gated_ids_cache ) {
			$this->gated_ids_cache = array();

			foreach ( $this->get_rules() as $rule ) {
				if ( isset( $rule['page_id'], $rule['page_type'] ) ) {
					$key                           = $rule['page_type'] . ':' . absint( $rule['page_id'] );
					$this->gated_ids_cache[ $key ] = true;
				}
			}
		}

		return isset( $this->gated_ids_cache[ $page_type . ':' . $page_id ] );
	}

	/**
	 * Get required documents for a specific page/post.
	 *
	 * @param int    $page_id      Page/post ID.
	 * @param string $page_type    Post type.
	 * @param array  $gating_rules All gating rules.
	 * @return int[] Array of required document IDs.
	 */
	private function get_required_documents( int $page_id, string $page_type, array $gating_rules ): array {
		$required = array();

		foreach ( $gating_rules as $rule ) {
			if ( isset( $rule['page_id'], $rule['page_type'], $rule['required_documents'] ) &&
				absint( $rule['page_id'] ) === $page_id &&
				$rule['page_type'] === $page_type ) {

				$required = array_merge( $required, (array) $rule['required_documents'] );
			}
		}

		$required = array_unique( array_filter( array_map( 'absint', $required ) ) );

		// One posts query and one keyed meta query for every required document, so
		// the is_active() status read below is a hit instead of a lookup apiece.
		// The meta is the status keys alone, not every row of every document (core's
		// full prime would load changelog and staged-version blobs); the later reads
		// of a pending document are its title and permalink, and the signed-in
		// obligation predicate is primed by prime_obligation_batch(). A key the memo
		// misses is read as before. Warm after the walk's bulk prime, so a rule
		// repeats neither.
		if ( array() !== $required ) {
			$required_ids = array_values( $required );

			_prime_post_caches( $required_ids, false, false );
			Visibility::instance()->prime_meta_keys( $required_ids, Document_Status::PREDICATE_META_KEYS );
		}

		// WS6-A — a retired (archived/superseded) document can no longer gate a
		// page: it is not in-force policy, so requiring its acknowledgement
		// would block access on a requirement nobody should have to meet.
		return array_values( array_filter( $required, array( Document_Status::class, 'is_active' ) ) );
	}
}
