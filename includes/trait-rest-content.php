<?php
/**
 * REST API — Document, FAQ, and type content endpoints
 *
 * Extracted from class-rest-api.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

trait REST_API_Content_Trait {

	/**
	 * Object-cache group for formatted GET dpma/v1/faqs responses (PF-F36-2).
	 *
	 * @var string
	 */
	private const FAQ_RESPONSE_CACHE_GROUP = 'dpma_faq_rest';

	/**
	 * Object-cache group for GET dpma/v1/search result lists (F-S47-03).
	 *
	 * @var string
	 */
	private const SEARCH_RESPONSE_CACHE_GROUP = 'dpma_search_response';

	/**
	 * Abuse guard for public collection routes (G2).
	 *
	 * Anonymous callers only: authenticated members are accountable and are never
	 * throttled, so normal hub/portal browsing is unaffected no matter how fast a
	 * logged-in user clicks. The ceiling is deliberately generous — this stops
	 * scripted enumeration of the visible corpus, not people.
	 *
	 * Named rather than inlined so the policy has one definition and one place to
	 * tune; the per-route key keeps buckets independent so a burst on one endpoint
	 * cannot exhaust another's allowance.
	 *
	 * @param string $route   Short route identifier, used in the transient key.
	 * @param string $message Optional route-specific 429 copy; falls back to generic.
	 * @return \WP_REST_Response|null 429 response when over the limit, else null.
	 */
	private function rate_limit_anonymous( string $route, string $message = '' ): ?\WP_REST_Response {
		// F2-04 — counting lives in Rate_Limit; this method keeps only the REST
		// response shape. Rate_Limit::anonymous_exceeded() owns the counter and its
		// key, which is salted (wp_hash()) rather than a bare hash of the address;
		// see Rate_Limit::exceeded() for the key shape.
		if ( ! Rate_Limit::anonymous_exceeded( $route ) ) {
			return null;
		}

		return new \WP_REST_Response(
			array(
				'code'    => 'too_many_requests',
				'message' => '' !== $message
					? $message
					: __( 'Too many requests. Please slow down and try again shortly.', 'dantian-policy-management' ),
			),
			429
		);
	}

	/**
	 * Search endpoint with server-side caching.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function search( \WP_REST_Request $request ): \WP_REST_Response {
		// F1-002: abuse guard on the public search route. With anonymous REST
		// enabled, logged-out visitors can hammer the fuzzy→similarity→did-you-mean
		// fallback + the per-request log_search() INSERT. Anonymous callers only —
		// authenticated users are accountable, so member search-as-you-type is never
		// throttled. Shares rate_limit_anonymous() with the other public collection
		// routes; the 'search' key and 60/min ceiling are unchanged from the inline
		// implementation this replaced.
		$rate_limited = $this->rate_limit_anonymous(
			'search',
			__( 'Too many searches. Please slow down and try again shortly.', 'dantian-policy-management' )
		);
		if ( null !== $rate_limited ) {
			return $rate_limited;
		}

		$query     = $request->get_param( 'q' );
		$type      = $request->get_param( 'type' ) ?? '';
		$category  = $request->get_param( 'category' ) ?? '';
		$tag_scope = sanitize_text_field( $request->get_param( 'tag' ) ?? '' );
		$page      = $request->get_param( 'page' );
		$per_page  = min( $request->get_param( 'per_page' ), 100 );
		$user_id   = get_current_user_id();

		// Check the cache first. Tag scope is in the key so portal-scoped searches
		// are cached independently.
		//
		// F-S47-03 — the result list is cached in the OBJECT cache, and only when
		// it is persistent, as the FAQ route's response is. It used to be a
		// transient, which on a host without a persistent object cache is two
		// wp_options rows per viewer and query (value and timeout) written on
		// every miss and rarely hit inside its two minutes. There the route now
		// runs uncached and builds no key (the key reads the version option); the
		// client-side cache in search.js absorbs repeats.
		$cache_key     = '';
		$cached_result = false;
		if ( wp_using_ext_object_cache() ) {
			$cache_key     = $this->get_search_cache_key( $query, $type, $category, $page, $per_page, $user_id, $tag_scope );
			$cached_result = wp_cache_get( $cache_key, self::SEARCH_RESPONSE_CACHE_GROUP );
		}

		if ( is_array( $cached_result ) ) {
			// Log search even for cached results (for analytics)
			$this->log_search( $query, $cached_result['total'], (int) $page );

			$cached_result = $this->append_search_suggestions( $cached_result, $query );

			return new \WP_REST_Response( $cached_result );
		}

		$document_cpt = Content_Keys::document();
		$faq_cpt      = Content_Keys::faq();
		$type_tax     = Content_Keys::document_type();
		$category_tax = Content_Keys::document_category();

		$args = array(
			'post_type'                    => array( $document_cpt, $faq_cpt ),
			'post_status'                  => 'publish',
			's'                            => $query,
			'posts_per_page'               => $per_page,
			'paged'                        => $page,
			// Opt in to SQL-level visibility filtering so found_posts reflects
			// only documents the current user is allowed to see — prevents the
			// total count from leaking the existence of restricted documents.
			'dpma_apply_visibility'  => true,
		);

		// F25-02 / F-S33-04 — password-protected bodies are not full-text probeable:
		// the viewer-dependent exclusion is written once (viewer_search_scope()) and
		// shared with the "Did you mean" visibility probe.
		$args = array_merge( $args, $this->viewer_search_scope() );

		$tax_query = array();

		if ( $type ) {
			// Comma-separated type slugs are supported (e.g. "guide,procedure" from portal search).
			$type_slugs = array_values(
				array_filter( array_map( 'sanitize_title', explode( ',', $type ) ) )
			);
			if ( ! empty( $type_slugs ) ) {
				$tax_query[] = array(
					'taxonomy' => $type_tax,
					'field'    => 'slug',
					'terms'    => $type_slugs,
					'operator' => 'IN',
				);
			}
		}

		if ( $category ) {
			$tax_query[] = array(
				'taxonomy' => $category_tax,
				'field'    => 'slug',
				'terms'    => $category,
			);
		}

		if ( '' !== $tag_scope ) {
			$tag_tax   = Content_Keys::document_tag();
			$tag_slugs = array_filter( array_map( 'sanitize_title', explode( ',', $tag_scope ) ) );
			if ( ! empty( $tag_slugs ) ) {
				$tax_query[] = array(
					'taxonomy' => $tag_tax,
					'field'    => 'slug',
					'terms'    => $tag_slugs,
					'operator' => 'AND',
				);
			}
		}

		if ( ! empty( $tax_query ) ) {
			$args = Query_Args::with_tax_query( $args, $tax_query );
		}

		$search_query = new \WP_Query( $args );
		$results      = array();
		$visibility   = Visibility::instance();
		$fuzzy_match  = false;
		// F-S49-03 — raised when the similarity step scored only the newest documents.
		$similarity_truncated = false;

		foreach ( $search_query->posts as $post ) {
			if ( ! $visibility->user_can_view( $post->ID ) ) {
				continue;
			}

			$results[] = $this->format_post_result( $post );
		}

		// A3: Fuzzy fallback — when exact search returns 0 visible results,
		// try partial word matching with OR logic.
		if ( empty( $results ) && get_option( 'dpma_search_fuzzy_match', true ) ) {
			$fuzzy_results = $this->fuzzy_search_fallback( $query, $args, $visibility, $similarity_truncated );
			if ( ! empty( $fuzzy_results ) ) {
				$results     = $fuzzy_results;
				$fuzzy_match = true;
			}
		}

		$response_data = array(
			'results'     => $results,
			// found_posts is now accurate because SQL-level visibility filtering
			// was applied via dpma_apply_visibility. For fuzzy results
			// (which use a separate query without SQL filtering) we fall back
			// to the PHP-filtered count.
			'total'       => $fuzzy_match ? count( $results ) : $search_query->found_posts,
			'pages'       => $fuzzy_match ? 1 : $search_query->max_num_pages,
			'currentPage' => $page,
		);

		if ( $fuzzy_match ) {
			$response_data['fuzzyMatch'] = true;
		}

		// Said explicitly, so a "no results" on a very large library is not read as
		// "no document is similar": the oldest documents were not compared.
		if ( $similarity_truncated ) {
			$response_data['similarityTruncated'] = true;
		}

		// Cache the results. Only the results: the suggestions are added after
		// this, on every response (see append_search_suggestions()).
		if ( '' !== $cache_key ) {
			wp_cache_set( $cache_key, $response_data, self::SEARCH_RESPONSE_CACHE_GROUP, self::SEARCH_CACHE_TTL );
		}

		// F-S49-05 — the response's `total`, the field the cache-hit path logs from
		// the cached copy of this same array, so result_count does not depend on
		// whether the object cache was hit.
		$this->log_search( $query, (int) $response_data['total'], (int) $page );

		$response_data = $this->append_search_suggestions( $response_data, $query );

		return new \WP_REST_Response( $response_data );
	}

	/**
	 * Add "Did you mean…" suggestions to a sparse search response (A4).
	 *
	 * The suggestions are other people's logged query text, so they are never
	 * stored with the cached copy of the results, which lives in the object
	 * cache and is not salted by anything an erasure or a log purge changes.
	 * They are taken on every response from the candidate pool instead, which
	 * the purge and the eraser drop (forget_search_suggestion_pool(): its cache
	 * salt and its stored option), so erased text stops being suggested at once
	 * (F-S33-01). The pool is read from that stored option, precomputed by the
	 * weekly search-log event, so a sparse search does not aggregate the log
	 * (F-S47-01).
	 *
	 * @param array  $response_data  Search response payload (cached or fresh).
	 * @param string $original_query Query as submitted.
	 * @return array The payload, with `suggestions` when there are any.
	 */
	private function append_search_suggestions( array $response_data, string $original_query ): array {
		$results = isset( $response_data['results'] ) && is_array( $response_data['results'] ) ? $response_data['results'] : array();
		if ( count( $results ) >= 3 || ! get_option( 'dpma_search_did_you_mean', true ) ) {
			return $response_data;
		}

		$suggestions = $this->get_search_suggestions( $original_query );
		if ( ! empty( $suggestions ) ) {
			$response_data['suggestions'] = $suggestions;
		}

		return $response_data;
	}

	/**
	 * Get documents endpoint
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function get_documents( \WP_REST_Request $request ): \WP_REST_Response {
		// G2: abuse guard on this public collection route. With anonymous REST
		// enabled, logged-out visitors can page through the whole visible corpus at
		// per_page=100 with no cost ceiling. Cap requests per IP for anonymous
		// callers only — authenticated members browsing the hub are never throttled.
		// Generous ceiling (abuse, not humans); mirrors the sibling search() guard.
		$rate_limited = $this->rate_limit_anonymous( 'documents' );
		if ( null !== $rate_limited ) {
			return $rate_limited;
		}

		$type     = $request->get_param( 'type' );
		$category = $request->get_param( 'category' );
		$page     = $request->get_param( 'page' );
		$per_page = min( $request->get_param( 'per_page' ), 100 );

		$document_cpt = Content_Keys::document();
		$type_tax     = Content_Keys::document_type();
		$category_tax = Content_Keys::document_category();

		$args = array(
			'post_type'                   => $document_cpt,
			'post_status'                 => 'publish',
			'posts_per_page'              => $per_page,
			'paged'                       => $page,
			'orderby'                     => 'title',
			'order'                       => 'ASC',
			'dpma_apply_visibility' => true,
		);

		$tax_query = array();

		if ( $type ) {
			$tax_query[] = array(
				'taxonomy' => $type_tax,
				'field'    => 'slug',
				'terms'    => $type,
			);
		}

		if ( $category ) {
			$tax_query[] = array(
				'taxonomy' => $category_tax,
				'field'    => 'slug',
				'terms'    => $category,
			);
		}

		if ( ! empty( $tax_query ) ) {
			$args = Query_Args::with_tax_query( $args, $tax_query );
		}

		$query      = new \WP_Query( $args );
		$results    = array();
		$visibility = Visibility::instance();

		foreach ( $query->posts as $post ) {
			if ( ! $visibility->user_can_view( $post->ID ) ) {
				continue;
			}

			$results[] = $this->format_post_result( $post );
		}

		return new \WP_REST_Response(
			array(
				'documents'   => $results,
				'total'       => $query->found_posts,
				'pages'       => $query->max_num_pages,
				'currentPage' => $page,
			)
		);
	}

	/**
	 * Get FAQs endpoint
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function get_faqs( \WP_REST_Request $request ): \WP_REST_Response {
		// G2: abuse guard on this public collection route — see get_documents().
		$rate_limited = $this->rate_limit_anonymous( 'faqs' );
		if ( null !== $rate_limited ) {
			return $rate_limited;
		}

		$category = $request->get_param( 'category' );
		$search   = $request->get_param( 'search' );
		$page     = $request->get_param( 'page' ) ?: 1;
		$per_page = min( $request->get_param( 'per_page' ) ?: 10, 100 );
		$orderby  = $request->get_param( 'orderby' ) ?: 'order';
		$order    = strtoupper( $request->get_param( 'order' ) ?: 'ASC' );

		// Display options for the item markup (JS26-F5-05). The client forwards
		// the container's data-style / data-heading-level so a loaded item is
		// rendered the way the page's own items were. Both are clamped here:
		// style only selects a template, and the heading must be h2-h6.
		$item_style = sanitize_key( (string) $request->get_param( 'style' ) );
		if ( '' === $item_style ) {
			$item_style = 'accordion';
		}
		$item_heading = strtolower( (string) $request->get_param( 'heading_level' ) );
		if ( ! in_array( $item_heading, array( 'h2', 'h3', 'h4', 'h5', 'h6' ), true ) ) {
			$item_heading = 'h3';
		}

		// S15-03: `html` is the two fields the first-party client reads (the item
		// markup and its id); the default `full` is the complete payload every
		// other caller gets. Clamped here as the route's enum is, and part of the
		// cache key below so neither view is ever served as the other.
		$view      = 'html' === sanitize_key( (string) $request->get_param( 'view' ) ) ? 'html' : 'full';
		$html_view = 'html' === $view;

		// PF-F36-2: a search-as-you-type client sends one request per keystroke and
		// each one rendered the_content plus the item markup for up to 100 FAQs. The
		// formatted payload is served from the object cache instead, keyed like
		// search() (shared version counter, bumped on FAQ and document save/delete,
		// and the viewer, for visibility). Persistent object cache only: on a
		// cacheless host this would be a wp_options row of rendered FAQs per viewer
		// and query, so there the route stays uncached.
		$cache_key = '';
		if ( wp_using_ext_object_cache() ) {
			$cache_key = $this->get_faq_response_cache_key(
				array(
					'category'      => $category,
					'search'        => $search,
					'page'          => $page,
					'per_page'      => $per_page,
					'orderby'       => $orderby,
					'order'         => $order,
					'style'         => $item_style,
					'heading_level' => $item_heading,
					'view'          => $view,
				)
			);
			$cached    = wp_cache_get( $cache_key, self::FAQ_RESPONSE_CACHE_GROUP );

			if ( is_array( $cached ) ) {
				return new \WP_REST_Response( $cached );
			}
		}

		$faq_category_tax = Content_Keys::faq_category();

		// F-S47-01 — the list-defining arguments (post type, category, sort,
		// the visibility seam) are the ones `[dpma_faqs]` built its first page
		// from, so a "Load more" page lists the same FAQs. A value outside the
		// route's enum keeps the route's own default sort.
		$sort = in_array( $orderby, array( 'order', 'title', 'date', 'views' ), true ) ? $orderby : 'order';
		$args = array_merge(
			array(
				'posts_per_page' => $per_page,
				'paged'          => $page,
			),
			Shortcodes::faq_list_query_args( $sort, $order, (string) $category )
		);

		// Add search filter if specified. F-S62-01 — a locked FAQ's body is not
		// full-text probeable here either: the rule is Visibility's, as it is for
		// search().
		if ( $search ) {
			$args['s'] = $search;
			$args      = array_merge( $args, Visibility::search_scope() );
		}

		$query      = new \WP_Query( $args );
		$results    = array();
		$visibility = Visibility::instance();
		$shortcodes = Shortcodes::instance();

		// PF-F39-2: the item markup links each FAQ's source document; prime those
		// documents for the page once, not per item.
		$shortcodes->prime_faq_source_documents( array_map( static fn( $faq ): int => (int) $faq->ID, $query->posts ) );

		foreach ( $query->posts as $post ) {
			// Apply visibility filter
			if ( ! $visibility->user_can_view( $post->ID ) ) {
				continue;
			}

			// FAQs use post_title for the question and the gated body for the answer.
			// F25-02 — through the shared content gate: a locked
			// password-protected FAQ yields core's password form (for the item
			// markup) and no answer text at all.
			// F-S44-05 — the gate is the only body path. An empty body is its
			// answer (re-entrancy guard, or a the_content filter withholding the
			// body), never a reason to read the unfiltered post_content.
			$locked = ! Content_Gate::may_render_body( $post );
			$answer = Content_Gate::body_html( $post );

			// F-S47-04 — one sanitise per answer. The result is the `fullAnswer` field and
			// is also what the item renderer is handed: its template runs
			// FAQ_Answer_Html::sanitize() on the answer again before its echo-time
			// wp_kses(), and that call returns an already-sanitised string as is. A
			// locked FAQ has nothing to sanitise; its item takes the renderer's own
			// password-form branch, which needs the raw (core form) markup.
			$safe_answer = $locked ? '' : FAQ_Answer_Html::sanitize( $answer );

			// S15-03 — the html view is the gate, the one sanitise and the item
			// render (the only things its caller reads), then the next FAQ: no
			// excerpt, terms, meta, permalink or date. The gated body path above is
			// common to both views, and the item is rendered once, here, for both.
			$item_html = $shortcodes->render_faq_item_html( (int) $post->ID, get_the_title( $post ), $locked ? (string) $answer : $safe_answer, $item_style, $item_heading );
			if ( $html_view ) {
				$results[] = array(
					'id'   => $post->ID,
					'html' => $item_html,
				);
				continue;
			}

			$question   = Json_Text::plain( $post->post_title );
			$order      = get_post_meta( $post->ID, 'dpma_faq_order', true ) ?: 0;
			$view_count = get_post_meta( $post->ID, '_dpma_view_count', true ) ?: 0;

			// Get categories
			$categories = array();
			$terms      = get_the_terms( $post->ID, $faq_category_tax );
			if ( $terms && ! is_wp_error( $terms ) ) {
				foreach ( $terms as $term ) {
					$categories[] = array(
						'id'   => $term->term_id,
						'name' => Json_Text::plain( (string) $term->name ),
						'slug' => $term->slug,
					);
				}
			}

			// F-S44-05 — the summary follows the gate's answer. The shared excerpt
			// reads the stored excerpt/content, so when body_html() withholds the
			// body ('') the summary is withheld too; otherwise its first words
			// would go out beside an empty fullAnswer.
			$withheld = $locked || '' === trim( (string) $answer );

			$results[] = array(
				'id'         => $post->ID,
				'question'   => $question,
				// F-S17-03 — the shared excerpt (no shortcode text; '' when locked
				// or when the gate withheld the body).
				'answer'     => $withheld ? '' : Content_Gate::excerpt_text( $post, 50 ),
				// R101-32: one sanitiser for every FAQ answer surface (REST + shortcodes).
				// XD-php-005: $answer is already the_content-filtered above; reuse it
				// rather than re-applying the filter, which double-ran
				// wpautop/embed/shortcode processing (can double-wrap embeds) per FAQ per request.
				'fullAnswer' => $safe_answer,
				// Mirrors WP_REST_Posts_Controller's content.protected.
				'protected'  => $locked,
				// JS26-F5-05: the item rendered by the same renderer [dpma_faqs] uses
				// (answer, source link and feedback widget), so a client-built list
				// cannot drift from the server one (title via get_the_title(), as
				// the shortcode does). Escaped where built; see
				// Shortcodes::render_faq_item_html().
				'html'       => $item_html,
				'url'        => get_permalink( $post->ID ),
				'categories' => $categories,
				'order'      => (int) $order,
				'viewCount'  => (int) $view_count,
				'date'       => get_the_date( 'c', $post->ID ),
			);
		}

		$payload = array(
			'faqs'        => $results,
			'total'       => $query->found_posts,
			'pages'       => $query->max_num_pages,
			'currentPage' => (int) $page,
		);

		if ( '' !== $cache_key && $this->faq_response_is_cacheable( $query->posts ) ) {
			wp_cache_set( $cache_key, $payload, self::FAQ_RESPONSE_CACHE_GROUP, self::SEARCH_CACHE_TTL );
		}

		return new \WP_REST_Response( $payload );
	}

	/**
	 * Object-cache key for one formatted GET dpma/v1/faqs response.
	 *
	 * Carries the shared search-cache version (bumped by invalidate_search_cache() on
	 * FAQ and document save/delete), the viewer (visibility is per user) and the
	 * visibility cache's own invalidation inputs (viewer_cache_inputs()), plus every
	 * request parameter the payload depends on.
	 *
	 * @param array<string,mixed> $params Normalised request parameters.
	 * @return string Cache key.
	 */
	private function get_faq_response_cache_key( array $params ): string {
		$params['v']   = get_option( 'dpma_search_cache_version', 1 );
		$params['u']   = get_current_user_id();
		$params['vis'] = $this->viewer_cache_inputs(); // F-S49-04.

		return 'dpma_faqs_' . md5( (string) wp_json_encode( $params ) );
	}

	/**
	 * Whether a FAQ response may be stored for other requests.
	 *
	 * A password-protected FAQ's answer depends on the visitor's post-password
	 * cookie, not on who they are, and every anonymous visitor shares viewer ID 0, so
	 * a response that includes one (unlocked or not) is never stored.
	 *
	 * @param array<int,object> $posts The FAQs the query returned.
	 * @return bool
	 */
	private function faq_response_is_cacheable( array $posts ): bool {
		foreach ( $posts as $post ) {
			if ( '' !== (string) ( $post->post_password ?? '' ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Format post result for API response
	 *
	 * @param \WP_Post $post Post object.
	 * @return array
	 */
	private function format_post_result( \WP_Post $post ): array {
		$type_tax     = Content_Keys::document_type();
		$category_tax = Content_Keys::document_category();

		// Get search display settings
		$excerpt_length = get_option( 'dpma_search_excerpt_length', 30 );
		$title_only     = get_option( 'dpma_search_title_only', false );

		// get_the_terms() reads the object-term cache already primed by the
		// WP_Query that produced $post, avoiding the extra DB query that
		// wp_get_post_terms() always issues (PERF-N3). Unlike
		// wp_get_post_terms(), it returns false (not an empty array) when the
		// post has no terms, so both consumers below explicitly guard for
		// empty/false in addition to WP_Error.
		$types      = get_the_terms( $post->ID, $type_tax );
		$categories = get_the_terms( $post->ID, $category_tax );

		$type_data = ! is_wp_error( $types ) && ! empty( $types ) ? array(
			'name' => Json_Text::plain( (string) $types[0]->name ),
			'slug' => $types[0]->slug,
		) : null;

		$category_data = ( ! is_wp_error( $categories ) && ! empty( $categories ) ) ? array_map(
			function ( $cat ) {
				return array(
					'name' => Json_Text::plain( (string) $cat->name ),
					'slug' => $cat->slug,
				);
			},
			$categories
		) : array();

		$result = array(
			'id'         => $post->ID,
			'title'      => Json_Text::plain( $post->post_title ),
			'url'        => get_permalink( $post->ID ),
			'postType'   => $post->post_type,
			'type'       => $type_data,
			'categories' => $category_data,
			'version'    => Meta_Fields::current_version( $post->ID ),
			'modified'   => get_the_modified_date( 'c', $post->ID ),
		);

		// F25-02 — a locked password-protected document yields no excerpt
		// (manual or derived) and is flagged, as WP_REST_Posts_Controller does.
		$locked              = ! Content_Gate::may_render_body( $post );
		$result['protected'] = $locked;

		// Only include excerpt if not in title-only mode. F-S17-03 — the shared
		// excerpt serialiser (manual excerpt first, blocks and shortcodes
		// stripped, block boundaries kept as spaces, literal "…" for the JS's
		// textContent rendering).
		if ( $locked && ! $title_only ) {
			$result['excerpt'] = '';
		} elseif ( ! $title_only ) {
			$result['excerpt'] = Content_Gate::excerpt_text( $post, absint( $excerpt_length ) );
		}

		return $result;
	}
}
