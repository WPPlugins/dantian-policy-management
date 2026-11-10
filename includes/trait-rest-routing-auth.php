<?php
/**
 * REST API — Routing, cache, auth, readtime progress
 *
 * Extracted from class-rest-api.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

trait REST_API_Routing_Trait {
	/**
	 * Invalidate search cache when relevant content changes.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object (optional).
	 */
	public function invalidate_search_cache( int $post_id, $post = null ): void {
		if ( null === $post ) {
			$post = get_post( $post_id );
		}

		if ( ! $post ) {
			return;
		}

		$document_cpt = Content_Keys::document();
		$faq_cpt      = Content_Keys::faq();

		if ( ! in_array( $post->post_type, array( $document_cpt, $faq_cpt ), true ) ) {
			return;
		}

		// An auto-draft (the save Add New makes on every visit) has never been
		// published, and the search and FAQ responses list published posts only, so
		// there is nothing of it to orphan (wpgate 2026-11-09 W-2).
		if ( 'auto-draft' === $post->post_status ) {
			return;
		}

		// Orphan every cached search and FAQ response (object cache entries keyed
		// by this version) by incrementing it.
		//
		// PF-F36-4: autoload false. This counter is rewritten on every FAQ and
		// document save/delete, and each write to an autoloaded option invalidates
		// the whole `alloptions` entry for every request that follows. It is read
		// on the search/FAQ routes only, where a single cached lookup is cheaper
		// than that.
		$cache_version = (int) get_option( 'dpma_search_cache_version', 1 );
		update_option( 'dpma_search_cache_version', $cache_version + 1, false );
	}

	/**
	 * Generate cache key for search query.
	 *
	 * @param string $query    Search query.
	 * @param string $type     Document type filter.
	 * @param string $category Category filter.
	 * @param int    $page     Page number.
	 * @param int    $per_page Results per page.
	 * @param int    $user_id  Current user ID (for visibility context).
	 * @param string $tag      Tag scope (portal-scoped search).
	 * @return string Cache key.
	 */
	private function get_search_cache_key( string $query, string $type, string $category, int $page, int $per_page, int $user_id, string $tag = '' ): string {
		$cache_version = get_option( 'dpma_search_cache_version', 1 );
		$key_data      = array(
			'v'   => $cache_version,
			'q'   => $query,
			't'   => $type,
			'c'   => $category,
			'p'   => $page,
			'pp'  => $per_page,
			'u'   => $user_id, // The gate admits a user's own items.
			'tag' => $tag, // Tag scope for portal-scoped search
			// F-S49-04 — the display options format_post_result() reads.
			'to'  => (bool) get_option( 'dpma_search_title_only', false ),
			'el'  => (int) get_option( 'dpma_search_excerpt_length', 30 ),
			'vis' => $this->viewer_cache_inputs(),
		);
		return 'dpma_search_' . md5( wp_json_encode( $key_data ) );
	}

	/**
	 * What a cached, visibility-filtered REST response depends on besides the
	 * viewer's ID (F-S49-04).
	 *
	 * The user ID alone misses a role or capability change, the effective-date day
	 * boundary and a visibility-only write (a term or meta change outside a post
	 * save), so a response stayed servable for its whole TTL after the viewer could
	 * no longer see it. These are the visibility cache's own invalidation inputs:
	 * the identity its listings are shared under (the predicate's roles and
	 * capability inputs), the counter every visibility-relevant write bumps, and the
	 * site's date, which the effective-date gate compares with.
	 *
	 * @return array<string,mixed>
	 */
	private function viewer_cache_inputs(): array {
		$visibility = Visibility::instance();

		return array(
			'id'  => $visibility->listing_identity(),
			'ver' => $visibility->cache_version(),
			'day' => wp_date( 'Y-m-d' ),
		);
	}

	/**
	 * Check if anonymous REST access is allowed.
	 *
	 * Provides a filter for sites requiring stricter access controls.
	 *
	 * @param \WP_REST_Request $request The current request object.
	 * @return bool|\WP_Error True if allowed, false or WP_Error if denied.
	 */
	public function check_public_access( \WP_REST_Request $request ) {
		// Anonymous REST access defaults to denied (S1-5, permanently on).
		// Existing installs without an explicit option value get the secure default.
		// Administrators opt in via Settings → Access & Privacy → "Public REST API Access"
		// (the add_settings_field on dpma_rest_allow_anonymous, added 2026-07-22),
		// or programmatically via the dpma_rest_allow_anonymous_access filter below.
		$allow_anonymous = get_option( 'dpma_rest_allow_anonymous', false );

		/**
		 * Filter whether anonymous access to public REST endpoints is allowed.
		 *
		 * @param bool             $allow_anonymous Whether anonymous access is allowed.
		 * @param \WP_REST_Request $request         The current request object.
		 */
		$allow_anonymous = apply_filters( 'dpma_rest_allow_anonymous_access', $allow_anonymous, $request );

		// If anonymous access disabled, require logged-in user
		if ( ! $allow_anonymous && ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Authentication required to access this endpoint.', 'dantian-policy-management' ),
				array( 'status' => 401 )
			);
		}

		return true;
	}

	/**
	 * Register REST routes
	 */
	public function register_routes(): void {
		// The approve and reject routes are opened from an email, so a refusal on them
		// is read by a person: serve it as a page, not as REST JSON. Only the output
		// changes; the permission layer still returns WP_Error (and the rate limit with it).
		add_filter( 'rest_pre_serve_request', array( $this, 'serve_decision_link_failure' ), 10, 3 );

		register_rest_route(
			$this->namespace,
			'/search',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'search' ),
				'permission_callback' => array( $this, 'check_public_access' ),
				'args'                => array(
					'q'        => array(
						'required'          => true,
						'type'              => 'string',
						'maxLength'         => 200,
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'type'     => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'category' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'page'     => array(
						'required'          => false,
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'per_page' => array(
						'required'          => false,
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'tag'      => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		// UX review 2026-05-19 Tier-3 Bundle C — 2E-022: returns the logged-in
		// user's outstanding ack list so the ack success state can offer a
		// "next document" handoff without a page reload.
		register_rest_route(
			$this->namespace,
			'/my-outstanding-acknowledgements',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_my_outstanding' ),
				'permission_callback' => static function () {
					return is_user_logged_in();
				},
			)
		);

		register_rest_route(
			$this->namespace,
			'/documents',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_documents' ),
				'permission_callback' => array( $this, 'check_public_access' ),
				'args'                => array(
					'type'     => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'category' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'page'     => array(
						'required'          => false,
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'per_page' => array(
						'required'          => false,
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/faqs',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_faqs' ),
				'permission_callback' => array( $this, 'check_public_access' ),
				'args'                => array(
					// F-S47-02: a slug, as the shortcode filters on one. The
					// container forwards its category and the first page matched
					// sanitize_title() of it, so a name given as typed would find
					// no term here and every later page would come back empty.
					'category' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_title',
					),
					'search'   => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'page'     => array(
						'required'          => false,
						'type'              => 'integer',
						'default'           => 1,
						'minimum'           => 1,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'per_page' => array(
						'required'          => false,
						'type'              => 'integer',
						'default'           => 20,
						'minimum'           => 1,
						'maximum'           => 100,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
					// F1-09 — get_faqs() reads both of these, and neither was
					// declared. WP_REST_Request::get_param() returns any
					// parameter present in the request whether or not it is
					// registered, so both reached WP_Query with no
					// sanitize_callback and no validate_callback. Nothing was
					// exploitable — orderby hits a switch with a safe default and
					// WP_Query::parse_order() normalises order — but that is the
					// callee defending itself, not the route validating its
					// input, and it left the route's own self-description
					// (schema, OPTIONS, docs) wrong about what it accepts.
					//
					// The enum and defaults mirror get_faqs()'s switch EXACTLY —
					// 'order' (the FAQ menu-order sort) is the default there, not
					// 'date', and ASC is the default direction. Declaring the
					// tidier-looking 'date'/'DESC' here would silently reorder
					// every existing FAQ list, because a declared default is
					// returned by get_param() and the callback's `?:` fallback
					// would then never run.
					//
					// OOS-13 — each carries rest_validate_request_arg: an explicit
					// sanitize_callback turns off core's schema validation, so
					// without it the enum below was decoration, not a check.
					'orderby'  => array(
						'required'          => false,
						'type'              => 'string',
						'default'           => 'order',
						'enum'              => array( 'order', 'title', 'date', 'views' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'order'    => array(
						'required'          => false,
						'type'              => 'string',
						'default'           => 'ASC',
						'enum'              => array( 'ASC', 'DESC', 'asc', 'desc' ),
						'sanitize_callback' => 'sanitize_text_field',
						'validate_callback' => 'rest_validate_request_arg',
					),
					// XD-php-017 — the item display options get_faqs() reads for
					// JS-built items (JS26-F5-05). get_faqs() clamps both itself; they
					// are declared here so the route describes what it accepts.
					// The enums and defaults are get_faqs()'s clamp exactly: 'style'
					// is [dpma_faqs]'s accordion/list/grid, and the heading is an
					// h2-h6 tag (the shortcode renders no h1).
					'style'         => array(
						'required'          => false,
						'type'              => 'string',
						'default'           => 'accordion',
						'enum'              => array( 'accordion', 'list', 'grid' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					'heading_level' => array(
						'required'          => false,
						'type'              => 'string',
						'default'           => 'h3',
						'enum'              => array( 'h2', 'h3', 'h4', 'h5', 'h6' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
					// S15-03 — which payload to build. `html` returns each FAQ as
					// its id and the rendered item only (what faqs.js reads);
					// `full` is the complete payload and the default, so a caller
					// that sends nothing gets exactly what it always did.
					'view'          => array(
						'required'          => false,
						'type'              => 'string',
						'default'           => 'full',
						'enum'              => array( 'full', 'html' ),
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);

		// The former /document-types and /categories term-listing routes were
		// removed: they had no consumer in this plugin or any
		// add-on, and their unfiltered get_terms() output disclosed term names
		// and counts derived from non-public documents. Taxonomy data is
		// available through the core wp/v2 term routes, which are visibility-
		// filtered in Visibility::register_rest_visibility().

		// Version approval via email token.
		// The one-time HMAC token in the approval email IS the credential — there is
		// no logged-in user to check. permission_callback validates the token before
		// the callback runs so unauthenticated bad-token traffic is rejected with 401/403
		// at the permission layer (not __return_true followed by an in-callback reject).
		// GET renders a confirmation form and mutates nothing; the form POSTs back to
		// this same route to approve. Mail gateways and link-safety scanners fetch (and
		// may follow) GET links, so a GET must stay safe (RFC 9110 section 9.2.1) —
		// the same shape as /reject-version below (F26-01).
		register_rest_route(
			$this->namespace,
			'/approve-version',
			array(
				'methods'             => \WP_REST_Server::READABLE . ', ' . \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'approve_version_by_token' ),
				'permission_callback' => array( $this, 'check_approve_version_token' ),
				'args'                => array(
					'token'   => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'post_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// Version rejection via the same email token (R101-19, owner decision D-6).
		// GET renders a reason form and mutates nothing; the form POSTs back to this
		// same route to reject. The mutation is POST-only because mail gateways and
		// link-safety scanners prefetch GET links (same F1-003 rationale as the
		// approve interstitial), and the token gate + rate limit are shared with
		// /approve-version via check_approve_version_token().
		register_rest_route(
			$this->namespace,
			'/reject-version',
			array(
				'methods'             => \WP_REST_Server::READABLE . ', ' . \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'reject_version_by_token' ),
				'permission_callback' => array( $this, 'check_approve_version_token' ),
				'args'                => array(
					'token'   => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'post_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
					'reason'  => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_textarea_field',
					),
				),
			)
		);

		// FREE-L11 — the block editor's Version history modal: the document's
		// Version History, snapshots and rollback, server-rendered by the
		// renderer the classic Version & Changelog box uses. Editors of the
		// document only (it names staff and links every version).
		register_rest_route(
			$this->namespace,
			'/documents/(?P<id>\d+)/version-history',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_version_history' ),
				'permission_callback' => array( $this, 'check_version_history_permission' ),
				'args'                => array(
					'id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// Recently viewed documents (logged-in users only).
		register_rest_route(
			$this->namespace,
			'/recently-viewed',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_recently_viewed' ),
				'permission_callback' => function () {
					return is_user_logged_in();
				},
				'args'                => array(
					'count' => array(
						'required'          => false,
						'type'              => 'integer',
						'default'           => 5,
						'minimum'           => 1,
						'maximum'           => 20,
						'sanitize_callback' => 'absint',
						'validate_callback' => 'rest_validate_request_arg',
					),
				),
			)
		);

		// G8 — comprehension quiz issuance. POST issues a randomised
		// subset of the document's question pool to the caller and mints
		// a signed token binding (user, document, version, question_ids)
		// so the answers verified at ack-submit time match exactly the
		// quiz this endpoint issued.
		register_rest_route(
			$this->namespace,
			'/comprehension-quiz',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'issue_comprehension_quiz' ),
				'permission_callback' => array( $this, 'check_comprehension_permission' ),
				'args'                => array(
					'document_id' => array(
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					),
				),
			)
		);
	}

	/**
	 * Permission callback for the comprehension quiz endpoint. Logged-in
	 * user only — caller must also have read access to the document and
	 * must be required to acknowledge it.
	 *
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return bool|\WP_Error
	 */
	public function check_comprehension_permission( \WP_REST_Request $request ) {
		if ( ! is_user_logged_in() ) {
			return new \WP_Error(
				'rest_not_logged_in',
				__( 'You must be logged in to start the comprehension quiz.', 'dantian-policy-management' ),
				array( 'status' => 401 )
			);
		}

		$document_id = (int) $request->get_param( 'document_id' );
		if ( $document_id <= 0 ) {
			return new \WP_Error(
				'rest_invalid_document',
				__( 'Invalid document.', 'dantian-policy-management' ),
				array( 'status' => 400 )
			);
		}

		$post = get_post( $document_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return new \WP_Error(
				'rest_document_unavailable',
				__( 'This document is not available.', 'dantian-policy-management' ),
				array( 'status' => 404 )
			);
		}

		// F-04 — object-level authorization: a login alone is not enough. The
		// caller must be allowed to VIEW this specific document (role/audience/
		// effective-date gating) before they can take its comprehension quiz.
		// F-S15-02 — and to read its body: the quiz questions are text derived from
		// the document, so a password-protected document stays closed until the
		// caller has entered the password. Content_Gate::may_render_body() is the one
		// body predicate (view rule AND not post_password_required()); the password
		// only picks the message, offered to a viewer who could read it once unlocked.
		// F-S44-02 — authorisation is decided BEFORE the quiz configuration is
		// disclosed, and a caller who may not view the document is answered as if it
		// did not exist (the same 404 as a missing ID), so neither the document's
		// existence nor whether it carries a quiz can be probed.
		if ( ! Content_Gate::may_render_body( $post ) ) {
			if ( post_password_required( $post ) && Visibility::instance()->user_can_view( $document_id ) ) {
				return new \WP_Error(
					'rest_document_locked',
					__( 'Enter the document\'s password first.', 'dantian-policy-management' ),
					array( 'status' => 403 )
				);
			}

			return new \WP_Error(
				'rest_document_unavailable',
				__( 'This document is not available.', 'dantian-policy-management' ),
				array( 'status' => 404 )
			);
		}

		if ( ! Comprehension::is_enabled_for_document( $document_id ) ) {
			return new \WP_Error(
				'rest_comprehension_disabled',
				__( 'Comprehension questions are not configured for this document.', 'dantian-policy-management' ),
				array( 'status' => 403 )
			);
		}

		// The quiz exists to gate an acknowledgement, so only a user
		// who is actually required to acknowledge THIS document may be issued
		// one. Acknowledgements::submit_acknowledgement() already refuses a
		// submission from a non-targeted user, so a token minted here for such a
		// user was unredeemable; issuing it was a bug, not a permission hole.
		// Checked at the permission layer so the endpoint refuses up front
		// rather than handing back a quiz that can never be submitted.
		if ( ! Acknowledgements::instance()->user_must_acknowledge( $document_id, get_current_user_id() ) ) {
			return new \WP_Error(
				'rest_ack_not_required',
				__( 'You are not required to acknowledge this document.', 'dantian-policy-management' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * POST /comprehension-quiz — issue a randomised quiz to the caller.
	 *
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response
	 */
	public function issue_comprehension_quiz( \WP_REST_Request $request ): \WP_REST_Response {
		$user_id     = get_current_user_id();
		$document_id = (int) $request->get_param( 'document_id' );

		if ( Comprehension::is_in_cooldown( $user_id, $document_id ) ) {
			return new \WP_REST_Response(
				array(
					'error'           => 'cooldown',
					'message'         => __( 'You have reached the maximum number of attempts. Please try again later.', 'dantian-policy-management' ),
					'cooldown_hours'  => Comprehension::get_cooldown_hours(),
				),
				429
			);
		}

		// F-S44-03 — the subset is bound to this user, version and failed-attempt
		// count, so asking again returns the same questions instead of a re-roll.
		$version = (string) ( get_post_meta( $document_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION );
		$sample  = Comprehension::sample_quiz( $document_id, $user_id, $version );
		if ( empty( $sample['quiz'] ) ) {
			return new \WP_REST_Response(
				array(
					'error'   => 'pool_empty',
					'message' => __( 'No comprehension questions are available for this document.', 'dantian-policy-management' ),
				),
				404
			);
		}

		$token = Comprehension::mint_token( $user_id, $document_id, $version, $sample['question_ids'] );

		return new \WP_REST_Response(
			array(
				'document_id'     => $document_id,
				'version'         => $version,
				'questions'       => $sample['quiz'],
				'token'           => $token,
				'attempts_used'   => Comprehension::get_failed_attempts( $user_id, $document_id ),
				'retry_limit'     => Comprehension::get_retry_limit(),
				'passing_pct'     => Comprehension::get_passing_pct( $document_id ),
			),
			200
		);
	}

	/**
	 * Permission gate for the tokenised version-approval and rejection endpoints.
	 *
	 * The HMAC token in the approval email is the credential — there is no
	 * logged-in user. Bad, expired and mis-bound tokens are rejected here, at the
	 * permission layer, so automated tooling (and reviewers) see the endpoint as
	 * gated rather than `__return_true`. This method adds only what belongs to the
	 * gate itself — the abuse guard; every check on the token is
	 * validate_pending_version_token(), the one validator the handlers re-run as
	 * well. (A second copy here once drifted from it, and left the expiry cleanup
	 * in the handler unreachable behind this gate's earlier refusal.) That shared
	 * validator removes an expired token, which only a request carrying the
	 * genuine token can reach.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return bool|\WP_Error True if the token is valid, WP_Error otherwise.
	 */
	public function check_approve_version_token( \WP_REST_Request $request ) {
		$post_id = (int) $request->get_param( 'post_id' );
		$token   = (string) $request->get_param( 'token' );

		// F-03 — abuse guard on this public, token-gated endpoint: cap attempts
		// per document+IP so the HMAC token cannot be brute-forced at speed.
		// Deliberately far tighter than the browsing default (10 per 5 minutes,
		// not 60 per minute): this endpoint is guess-shaped, not browse-shaped.
		// A visitor's key shape is unchanged ('dpma_rl_approve_<wp_hash(post|ip)>').
		// A request with no document or token has nothing to guess and nothing
		// to key on; the validator refuses it.
		//
		// F-S24-02 / F-S33-03 — exceeded(), not anonymous_exceeded(): a guess is
		// a guess whoever sends it, so a signed-in caller is counted too (under
		// their own user ID). The browse-shaped limiter's login exemption had
		// let any account guess tokens without limit.
		if ( $post_id > 0 && '' !== $token && \Dpma\Rate_Limit::exceeded( 'approve', (string) $post_id, 10, 5 * MINUTE_IN_SECONDS ) ) {
			return new \WP_Error(
				'too_many_requests',
				__( 'Too many attempts. Please try again later.', 'dantian-policy-management' ),
				array( 'status' => 429 )
			);
		}

		return $this->validate_pending_version_token( $post_id, $token );
	}

	/**
	 * Serve a refused approve/reject email link as a page a person can read.
	 *
	 * Runs on `rest_pre_serve_request`, which fires only when the server is about to
	 * write a real HTTP response, so an internal rest_do_request() and the tests still
	 * receive the WP_Error. A client that asks for JSON still gets JSON, and every
	 * other route is left alone. The original status code is kept.
	 *
	 * @param bool                                $served  Whether the request has already been served.
	 * @param \WP_HTTP_Response|\WP_REST_Response $result  Result the server is about to send.
	 * @param \WP_REST_Request                    $request Request used to generate the response.
	 * @return bool True once the page has been sent, else $served unchanged.
	 */
	public function serve_decision_link_failure( $served, $result, $request ) {
		if ( $served || ! $result instanceof \WP_REST_Response || ! $request instanceof \WP_REST_Request ) {
			return $served;
		}

		$routes = array( '/' . $this->namespace . '/approve-version', '/' . $this->namespace . '/reject-version' );
		if ( ! in_array( $request->get_route(), $routes, true ) || ! $result->is_error() || wp_is_json_request() ) {
			return $served;
		}

		// The REST error shape: code, message, data. Anything else is not ours to rewrite.
		$error = $result->get_data();
		if ( ! is_array( $error ) || ! isset( $error['code'] ) ) {
			return $served;
		}

		// wp_die() ends the request, but through filterable handlers it can return (F26-02).
		$this->send_decision_link_failure_page( (string) $error['code'], (string) ( $error['message'] ?? '' ), (int) $request->get_param( 'post_id' ), $result->get_status() );
		return true;
	}

	/**
	 * REST handler: GET dpma/v1/my-outstanding-acknowledgements
	 *
	 * Returns the next 1–3 documents the current user still needs to
	 * acknowledge. Called from the ack success state to surface the
	 * "next required document" handoff (UX review 2026-05-19 — 2E-022).
	 *
	 * @return \WP_REST_Response
	 */
	public function get_my_outstanding(): \WP_REST_Response {
		$user_id = get_current_user_id();

		// The route returns at most three documents and the whole-set total, so it reads
		// the bounded summary (PF-F21-4) rather than enumerating the whole ack-required
		// library. The summary hydrates only the three
		// rendered documents and lists overdue ones first (operator decision D-8).
		$summary = Acknowledgements::instance()->get_outstanding_summary_for_user( $user_id, 3 );

		// Summary items are stdClass rows keyed by document_id / document_title /
		// document_url (NOT WP_Post objects), so map those fields directly — reading
		// $post->ID here yielded id:0/title:""/permalink:false.
		$items = array();
		foreach ( $summary['items'] as $doc ) {
			$items[] = array(
				'id'        => (int) $doc->document_id,
				'title'     => Json_Text::plain( (string) $doc->document_title ),
				'permalink' => $doc->document_url,
			);
		}

		return new \WP_REST_Response(
			array(
				'outstanding' => $items,
				'total'       => (int) $summary['total'],
			),
			200
		);
	}
}
