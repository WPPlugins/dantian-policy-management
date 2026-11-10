<?php
/**
 * Shortcodes — FAQ shortcodes
 *
 * Extracted from class-shortcodes.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

trait Shortcodes_Faqs_Trait {
	/**
	 * The display styles a FAQ item renders in. The first is the default.
	 *
	 * The one allow-list: `[dpma_faqs]` normalises its attribute against it and
	 * so does the item renderer, which is public and takes the style as given.
	 */
	private const FAQ_STYLES = array( 'accordion', 'list', 'grid' );

	/**
	 * The heading elements a list or grid FAQ question may use; h3 is the default.
	 * A FAQ list never owns the page's h1, so h1 is not one of them.
	 */
	private const FAQ_HEADING_TAGS = array( 'h2', 'h3', 'h4', 'h5', 'h6' );

	/**
	 * Paginated-capable `[dpma_faqs]` lists rendered so far on this request.
	 *
	 * Numbers each list so its page parameter and anchors are its own.
	 *
	 * @var int
	 */
	private static int $faq_list_instances = 0;

	/**
	 * Render the FAQ list shortcode.
	 *
	 * Usage: [dpma_faqs]. Attributes: `category` (FAQ category slug), `limit`
	 * (maximum FAQs shown, never above the per-render cap), `style` (accordion, list or grid),
	 * `show_search`, `search_only`, `orderby` (title, order, date or views),
	 * `order` (ASC or DESC) and `heading_level` (2-6) for list and grid questions.
	 * Only FAQs the visitor may view are shown. When none are, a guest is asked to
	 * log in and a signed-in viewer sees a neutral "No FAQs found.". A library
	 * larger than the per-render cap (the `dpma_faqs_max_per_render` filter) shows
	 * its first FAQs and says so; search still reaches the rest.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_faqs( array $atts = array() ): string {
		// Whether the author passed a limit of their own: only then is a short list
		// intended. Without one, a list cut at the cap is the cap's doing, not theirs.
		$author_limit = isset( $atts['limit'] ) ? (int) $atts['limit'] : 0;

		$atts = shortcode_atts(
			array(
				'category'      => '',          // FAQ category slug
				// F1-02: bounded default, not -1. This is a public frontend
				// surface; -1 hydrated full WP_Post objects for EVERY published
				// FAQ on the site on every render, then filtered visibility in
				// PHP and sliced to 20 anyway. Whatever limit="…" asks for is
				// held to the per-render cap below; only the
				// dpma_faqs_max_per_render filter raises that.
				'limit'         => 200,
				'style'         => 'accordion', // Accordion, list or grid.
				'show_search'   => 'false',     // Whether to show the search box.
				'search_only'   => 'false',     // Whether to hide the FAQs until a search is run.
				'orderby'       => 'title',     // Sorted by the FAQ title unless set to order, date or views.
				'order'         => 'ASC',       // Ascending or descending (ASC or DESC).
				'heading_level' => '3',         // Heading level for list/grid item questions (h2–h6; anything else is h3).
			),
			$atts,
			'dpma_faqs'
		);

		// Normalise the sort to the vocabulary both surfaces share. The server
		// render already tolerated a typo via its switch default, but the
		// container's data-orderby is forwarded verbatim to /faqs by faqs.js —
		// and that route now declares an enum (F1-09). Without this, a
		// mistyped orderby="" would render fine and then 400 on "load more":
		// worse than either behaviour alone. Clamped here so the shortcode and
		// the route cannot disagree about what is valid.
		$allowed_orderby   = array( 'order', 'title', 'date', 'views' );
		$atts['orderby']   = in_array( (string) $atts['orderby'], $allowed_orderby, true ) ? (string) $atts['orderby'] : 'title';
		$atts['order']     = 'DESC' === strtoupper( (string) $atts['order'] ) ? 'DESC' : 'ASC';

		// F-S47-02 — the category is a slug. Derived once and used for the query,
		// the empty-state probe and the data-category the load-more request carries,
		// so a category given by name filters the same term on every page.
		$category_slug = sanitize_title( (string) $atts['category'] );

		// F28-07 — normalise the other two attributes the same way.
		$display          = $this->normalise_faq_display( $atts['style'], $atts['heading_level'] );
		$atts['style']    = $display['style'];
		$item_heading_tag = $display['heading_tag'];

		$faq_cpt          = Content_Keys::faq();
		$faq_category_tax = Content_Keys::faq_category();

		// Build query args
		// F1-02 — clamp the operator-supplied limit and opt into the SQL
		// visibility seam.
		//
		// `limit="-1"` from a shortcode attribute would restore the unbounded
		// query the default no longer has, so -1 (and anything below 1) is
		// mapped to the bounded default rather than honoured, and so is a limit
		// above the cap. The cap is filterable for a site that has genuinely
		// outgrown it. The query asks for one more than it shows, so a library
		// the cap cut (and not the author's own limit) can be told so (F-S52-01).
		//
		// dpma_apply_visibility (set by faq_list_query_args(), with the post
		// type, category and sort) makes the SQL exclude what the PHP
		// user_can_view() pass below would have dropped, instead of fetching it
		// first. That pass still runs, so the seam is never the only gate.
		/**
		 * Filter the maximum number of FAQs `[dpma_faqs]` will fetch in one render.
		 *
		 * @param int $max Maximum posts per render. Default 200.
		 */
		$faq_max   = max( 1, (int) apply_filters( 'dpma_faqs_max_per_render', 200 ) );
		$faq_limit = (int) $atts['limit'];
		$faq_limit = ( $faq_limit < 1 || $faq_limit > $faq_max ) ? $faq_max : $faq_limit;
		$by_author = $author_limit >= 1 && $author_limit <= $faq_max;

		$args = array(
			'posts_per_page'         => $faq_limit + 1,
			'no_found_rows'          => true, // PERF-F5-R: found_posts/max_num_pages never read; pagination is a separate PHP-side/REST pass.
			// F-S50-02: the query decides WHICH FAQs are visible and in what order, so
			// it selects IDs. Up to 200 full rows and their whole meta were hydrated
			// to print one page of 20; the gate meta is primed narrowly for the IDs
			// and the page being drawn is hydrated afterwards (load_faq_page()).
			// PF-F39-3: the render never reads a FAQ's terms, so none are primed.
			'fields'                 => 'ids',
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		// F-S47-01: the list-defining arguments (post type, category, sort, the
		// visibility seam) come from the one builder the /faqs route also uses.
		$args = array_merge(
			$args,
			self::faq_list_query_args( (string) $atts['orderby'], (string) $atts['order'], $category_slug )
		);

		$query      = new \WP_Query( $args );
		$visibility = Visibility::instance();
		$faq_ids    = array_map( 'intval', (array) $query->posts );

		// The extra ID is only the proof that more exist. The cap cutting the list is
		// announced under it; the author's own limit is not.
		$truncated = ! $by_author && count( $faq_ids ) > $faq_limit;
		$faq_ids   = array_slice( $faq_ids, 0, $faq_limit );

		if ( array() === $faq_ids ) {
			// R5 — an empty result set has TWO very different causes and they must
			// not share a message for a guest. Visibility is enforced in
			// `posts_where` (SEC-1), so for a logged-out visitor a fully gated
			// library is filtered out at the QUERY level: have_posts() is false and
			// this branch fires before the visibility handling further down ever
			// runs. The visitor was told "Check back soon — FAQs will appear here
			// once published" about FAQs that are already published and simply not
			// theirs to see, with no hint that logging in would show them.
			//
			// So a guest is probed: directly rather than through WP_Query, which
			// would be filtered by the very mechanism being compensated for. The
			// probe returns a bounded boolean and no content, so it discloses only
			// what the login prompt discloses anyway.
			//
			// A signed-in viewer is never probed (F-S47-04, F-S65-03): a listing never
			// confirms hidden items to someone already denied them, as
			// `[dpma_documents]` gives (F11). Unless they author FAQs, they read the
			// one neutral line whether the library is empty or only hidden from them.
			// OOS-PHP-05 — authoring is the FAQ type's own primitive, not core's edit_posts.
			$can_author = Visibility::current_user_can_author( Visibility::CONTENT_FAQ );
			if ( ! is_user_logged_in() ) {
				if ( $this->published_faqs_exist( $faq_cpt, $faq_category_tax, $category_slug ) ) {
					return $this->render_login_gate( __( 'Please log in to view these FAQs.', 'dantian-policy-management' ) );
				}
			} elseif ( ! $can_author ) {
				return $this->render_no_faqs_found();
			}

			$no_faqs  = '<p class="dpma-no-faqs">' . esc_html__( 'No FAQs found.', 'dantian-policy-management' );
			// The prompt points at FAQs → Add New, which needs that same primitive.
			$no_faqs .= ' ' . ( $can_author
				? esc_html__( 'Add your first FAQ under FAQs → Add New.', 'dantian-policy-management' )
				: esc_html__( 'Check back soon — FAQs will appear here once published.', 'dantian-policy-management' ) );
			$no_faqs .= '</p>';
			return $no_faqs;
		}

		// Enqueue FAQ styles and scripts (uses registered handles from class-plugin.php)
		Plugin::enqueue_frontend_entry();
		wp_enqueue_style( 'dpma-frontend-faq' );

		// Count visible FAQs to decide whether to paginate.
		$visible_ids   = $this->filter_visible_faq_ids( $faq_ids, $visibility );
		$total_visible = count( $visible_ids );

		// FAQs exist but none are visible to this visitor (visibility-gated
		// content) — surface a clear state instead of silently rendering an
		// empty container (R11). Mirrors the F-GATE-VOICES pattern already
		// used by render_single_faq() and the other frontend shortcodes.
		if ( 0 === $total_visible ) {
			if ( ! is_user_logged_in() ) {
				return $this->render_login_gate( __( 'Please log in to view these FAQs.', 'dantian-policy-management' ) );
			}
			return $this->render_no_faqs_found();
		}

		// A list is going to print, so its module is enqueued (S15-06): WordPress then
		// preloads it, instead of the browser finding it only once the entry has run and
		// import()ed it. After the gate and the empty state above, which print no markup
		// for it to wire. The entry still loads it on demand, and initFAQs() runs from
		// there, so an early enqueue has no side effect. Idempotent beside the head pass.
		Plugin::enqueue_module( 'dpma-faqs' );

		// A list the cap cut is paginated whatever it shows: the library is larger
		// than the page, so the script pages and searches it through REST.
		$per_page     = 20;
		$is_paginated = $total_visible > $per_page || $truncated;

		// F-S6-18 — the no-JS path to later pages. Each paginated list reads its
		// own query parameter (the Nth list on a page uses `dpma_faq_page_N`), so
		// two lists never page each other. Page N shows the first N pages, the
		// same list faqs.js builds by appending, so a script-enhanced load of
		// that URL carries on from page N+1. A display read: it selects what is
		// shown and writes nothing.
		++self::$faq_list_instances;
		$list_key   = 1 === self::$faq_list_instances ? 'dpma-faqs' : 'dpma-faqs-' . self::$faq_list_instances;
		$page_param = 1 === self::$faq_list_instances ? 'dpma_faq_page' : 'dpma_faq_page_' . self::$faq_list_instances;

		// F-S7-01 — the no-JS search. The box is a GET form that submits its own
		// instance-scoped parameter (`dpma_faq_q`, `dpma_faq_q_N` for the Nth
		// list), and the list is filtered here. The search narrows the IDs this
		// visitor may already view (see search_faq_ids()), so it carries the same
		// visibility gate as the browse list, and every item still renders through
		// Content_Gate. A display read: it selects what is shown and writes nothing.
		$has_search   = 'true' === $atts['show_search'] || 'true' === $atts['search_only'];
		$search_param = 1 === self::$faq_list_instances ? 'dpma_faq_q' : 'dpma_faq_q_' . self::$faq_list_instances;
		$search_query = $has_search ? trim( Request::public_text( $search_param ) ) : '';
		if ( '' === $search_query ) {
			$matched_ids = $visible_ids;
		} elseif ( $truncated ) {
			// The browse list is the cap's first FAQs; the search must reach the rest,
			// as the script's REST search does (F-S52-01).
			$matched_ids = $this->search_faq_library( $search_query, (string) $atts['orderby'], (string) $atts['order'], $category_slug, $faq_max, $visibility );
		} else {
			$matched_ids = $this->search_faq_ids( $visible_ids, $search_query );
		}

		// Whether the list is paginated (and so whether faqs.js searches through
		// REST or in the page) follows the whole list, never the current search,
		// so the module's mode does not change with the URL. A paginated list
		// shows the matches, paged; a list small enough to filter in the page
		// renders every FAQ and hides the ones the search did not match, so the
		// module can bring them back when the box is cleared.
		$shown_ids  = $is_paginated ? $matched_ids : $visible_ids;
		$page_count = max( 1, (int) ceil( count( $shown_ids ) / $per_page ) );
		$page       = $is_paginated ? min( max( 1, Request::public_id( $page_param ) ), $page_count ) : 1;
		$hidden_ids = ( ! $is_paginated && '' !== $search_query ) ? array_diff( $visible_ids, $matched_ids ) : array();

		$initial_ids   = $is_paginated ? array_slice( $shown_ids, 0, $page * $per_page ) : $shown_ids;
		$initial_posts = $this->load_faq_page( $initial_ids );

		// PF-F39-2: each rendered item links its source document. Prime those
		// documents (posts + meta) once for the page being drawn, instead of a post
		// query and a meta query per FAQ inside the loop.
		$this->prime_faq_source_documents( $initial_ids );

		// Single-pass: build JSON-LD schema data during the HTML render loop.
		$schema_faqs = array();

		// Generate a unique ID per shortcode instance so multiple [dpma_faqs] blocks
		// on the same page do not produce duplicate element IDs (WCAG 4.1.1).
		$instance_id     = wp_unique_id( 'dpma-faq-search-input-' );

		// Build data attributes for the container.
		$container_attrs = array(
			'data-search-only'  => $atts['search_only'],
		);
		// Heading element for JS-injected FAQ items (H-6c): the same tag as above.
		$container_attrs['data-heading-level'] = $item_heading_tag;
		if ( $is_paginated ) {
			$container_attrs['data-total-count'] = (string) $total_visible;
			$container_attrs['data-per-page']    = (string) $per_page;
			$container_attrs['data-current-page'] = (string) $page;
			// The link's own page parameter and anchor stem, so faqs.js can point
			// the link at each following page as it loads them (F-S7-08).
			$container_attrs['data-page-param'] = $page_param;
			$container_attrs['data-list-key']   = $list_key;
			$container_attrs['data-rest-url']    = esc_url_raw( rest_url( 'dpma/v1/faqs' ) );
			$container_attrs['data-category']    = $category_slug;
			$container_attrs['data-style']       = $atts['style'];
			$container_attrs['data-orderby']     = $atts['orderby'];
			$container_attrs['data-order']       = strtoupper( $atts['order'] );
		}
		if ( $has_search ) {
			$container_attrs['data-search-param'] = $search_param;
		}
		if ( '' !== $search_query ) {
			// The search the server rendered, for the module to adopt; on a
			// paginated list it pages through the matches, of which there are
			// data-server-total.
			$container_attrs['data-server-query'] = $search_query;
			if ( $is_paginated ) {
				$container_attrs['data-server-total'] = (string) count( $matched_ids );
			}
		}

		// A search the server rendered shows its matches, so a search-only list must
		// not be hidden by the pre-paint rule (S5-01) before faqs.js adopts the query.
		// The class does nothing without that marker, and faqs.js sets it itself too.
		$container_class = 'dpma-faqs dpma-faqs-' . $atts['style'] . ( '' !== $search_query ? ' dpma-search-active' : '' );

		ob_start();
		?>

		<div class="<?php echo esc_attr( $container_class ); ?>"
			<?php foreach ( $container_attrs as $attr_name => $attr_value ) : ?>
				<?php printf( ' %1$s="%2$s"', esc_attr( (string) $attr_name ), esc_attr( (string) $attr_value ) ); ?>
			<?php endforeach; ?>
		>
			<?php if ( $has_search ) : ?>
				<?php
				// A GET form, so the search works without JavaScript; faqs.js
				// cancels the submit and filters in place. The hidden fields keep
				// a plain-permalink page (`?page_id=`) as the form's target.
				?>
				<form class="dpma-faq-search" role="search" method="get">
					<label for="<?php echo esc_attr( $instance_id ); ?>" class="screen-reader-text">
						<?php esc_html_e( 'Search FAQs', 'dantian-policy-management' ); ?>
					</label>
					<input type="search" id="<?php echo esc_attr( $instance_id ); ?>" class="dpma-faq-search-input" name="<?php echo esc_attr( $search_param ); ?>" value="<?php echo esc_attr( $search_query ); ?>" placeholder="<?php esc_attr_e( 'Search FAQs...', 'dantian-policy-management' ); ?>">
					<?php Search_Results::render_query_fields(); ?>
					<button type="submit" class="dpma-faq-search-submit"><?php esc_html_e( 'Search', 'dantian-policy-management' ); ?></button>
				</form>
			<?php endif; ?>

			<?php if ( $atts['search_only'] === 'true' ) : ?>
				<div class="dpma-faq-search-empty">
					<?php esc_html_e( 'Start typing to search FAQs...', 'dantian-policy-management' ); ?>
				</div>
			<?php endif; ?>

			<div class="dpma-faq-list dpma-faq-<?php echo esc_attr( $atts['style'] ); ?>">
				<?php
				$item_index = 0;
				// F-S52-04: each post is passed explicitly. The loop never writes the
				// global post, so a custom loop around the shortcode keeps its own.
				foreach ( $initial_posts as $post ) :
					// The first item of each later page is the target the
					// "Load more FAQs" link returns the reader to.
					$item_anchor = ( $item_index > 0 && 0 === $item_index % $per_page )
						? $list_key . '-p' . ( intdiv( $item_index, $per_page ) + 1 )
						: '';
					++$item_index;

					$question = get_the_title( $post );

					// C-05 / F28-04 — through the shared content gate: core's
					// password form for a locked FAQ, otherwise the filtered body
					// (guarded against an answer that embeds this list again).
					$answer_html = Content_Gate::body_html( $post );

					// Collect schema data during the same pass. A locked FAQ has
					// no answer this visitor may receive, so it gets no entry.
					if ( ! post_password_required( $post ) ) {
						$schema_faqs[ (int) $post->ID ] = self::faq_schema_entry( $question, $answer_html );
					}

					// $answer_html, not $answer. The raw post_content was being
					// rendered here while [dpma_faq] and the REST /faqs endpoint
					// both render the_content-filtered output — so one FAQ read
					// three different ways depending on surface, with
					// shortcodes, oEmbeds, wpautop paragraphs and block
					// rendering all silently absent from the list view.
					$this->output_faq_item( $post->ID, $question, $answer_html, (string) $atts['style'], $item_heading_tag, $item_anchor, in_array( (int) $post->ID, $hidden_ids, true ) );
				endforeach;
				?>
			</div>

			<?php if ( $truncated && '' === $search_query ) : ?>
				<?php
				// The per-render cap cut this list (F-S52-01): say so, and where the
				// rest is. The author's own limit never reaches here.
				?>
				<p class="dpma-faq-cap-notice" role="status">
					<?php
					echo esc_html(
						$has_search
							? sprintf(
								/* translators: %s: number of FAQs shown. */
								__( 'Showing the first %s FAQs. Use search to find others.', 'dantian-policy-management' ),
								number_format_i18n( $faq_limit )
							)
							: sprintf(
								/* translators: %s: number of FAQs shown. */
								__( 'Showing the first %s FAQs.', 'dantian-policy-management' ),
								number_format_i18n( $faq_limit )
							)
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( $has_search ) : ?>
				<?php
				// The list's one empty-state line, for the no-JS search and for
				// both of faqs.js's search paths, which toggle it (F-S7-07). Shown
				// when a server-rendered search matched nothing.
				?>
				<p class="dpma-no-faqs"
					<?php if ( '' === $search_query || array() !== $matched_ids ) : ?>
						hidden
					<?php endif; ?>
				><?php esc_html_e( 'No results found.', 'dantian-policy-management' ); ?></p>
			<?php endif; ?>

			<?php if ( $is_paginated ) : ?>
				<?php
				// The live region is the status line only, never the container:
				// the "Load more FAQs" link lives in the container, and a control
				// inside a live region is read out as content when it appears.
				?>
				<div class="dpma-faq-load-more">
					<p class="dpma-faq-load-status screen-reader-text" role="status"></p>
					<?php if ( $page < $page_count ) : ?>
						<?php
						// The route to the next page. Without JavaScript it loads
						// the page; with it, faqs.js loads the next page in place
						// and points the link at the one after.
						$next_url = add_query_arg(
							$page_param,
							$page + 1,
							remove_query_arg( array( FAQ_Feedback::RESULT_PARAM, FAQ_Feedback::RESULT_FOR_PARAM ) )
						) . '#' . $list_key . '-p' . ( $page + 1 );
						?>
						<a class="dpma-faq-load-more-link" href="<?php echo esc_url( $next_url ); ?>"><?php esc_html_e( 'Load more FAQs', 'dantian-policy-management' ); ?></a>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>

		<?php
		// Hand the FAQs to the page's single FAQPage block (printed in the footer).
		// Nothing is queued when every rendered FAQ is password-locked: an FAQPage
		// with no questions is invalid structured data, so none is emitted.
		if ( array() !== $schema_faqs ) {
			self::queue_faq_schema( $schema_faqs );
		}
		return ob_get_clean();
	}

	/**
	 * The list-defining WP_Query arguments of a FAQ list (F-S47-01).
	 *
	 * ONE builder for `[dpma_faqs]` and the GET dpma/v1/faqs route that its
	 * "Load more" pages come from, so both list the same FAQs in the same order.
	 * They were written separately: the shortcode kept a FAQ with no sort meta
	 * through an EXISTS-OR-NOT-EXISTS meta_query, while the route used `meta_key`,
	 * an INNER JOIN that drops it, so such a FAQ listed on page 1 and vanished
	 * from every later page. Both meta sorts now ride on Meta_Sort's
	 * `dpma_meta_sort` query var (S58-02): no meta join, a FAQ with no value sorts
	 * as 0, and every FAQ stays listed.
	 *
	 * The caller adds its own paging (`posts_per_page`, `paged`, `fields`, cache
	 * flags) and any search. `order` and `views` ignore `$order`: menu order runs
	 * ascending and view count descending, as they always have.
	 *
	 * @param string $orderby       One of order, title, date, views; anything else sorts by title.
	 * @param string $order         ASC or DESC (anything else is ASC); used by title and date.
	 * @param string $category_slug FAQ category slug; '' for every category.
	 * @return array<string,mixed>
	 */
	public static function faq_list_query_args( string $orderby, string $order, string $category_slug = '' ): array {
		$direction = 'DESC' === strtoupper( $order ) ? 'DESC' : 'ASC';
		$args      = array(
			'post_type'             => Content_Keys::faq(),
			'post_status'           => 'publish',
			'dpma_apply_visibility' => true,
		);

		if ( '' !== $category_slug ) {
			$args = Query_Args::with_tax_query(
				$args,
				array(
					array(
						'taxonomy' => Content_Keys::faq_category(),
						'field'    => 'slug',
						'terms'    => $category_slug,
					),
				)
			);
		}

		switch ( $orderby ) {
			case 'order':
				// S58-02: menu order, a FAQ with none counts as 0 (as the editor and
				// the REST field read it); title breaks ties. No meta join.
				$args[ Meta_Sort::QUERY_VAR ] = array(
					'key'   => 'dpma_faq_order',
					'order' => 'ASC',
					'then'  => 'post_title ASC',
				);
				break;
			case 'date':
				$args['orderby'] = 'date';
				$args['order']   = $direction;
				break;
			case 'views':
				// S58-02: most viewed first, a never-viewed FAQ counts as 0. ID is the
				// stable tie-break, so a "Load more" page never repeats or skips a row.
				$args[ Meta_Sort::QUERY_VAR ] = array(
					'key'   => '_dpma_view_count',
					'order' => 'DESC',
					'then'  => 'ID ASC',
				);
				break;
			default:
				$args['orderby'] = 'title';
				$args['order']   = 'title' === $orderby ? $direction : 'ASC';
		}

		return $args;
	}

	/**
	 * The neutral empty line of a FAQ list: no FAQs are visible to this viewer.
	 *
	 * Says nothing about whether any exist, so a signed-in viewer without FAQ
	 * authoring rights is never told that FAQs they cannot see are there, and
	 * reads the same line for an empty library (F-S47-04, F-S65-03).
	 *
	 * @return string
	 */
	private function render_no_faqs_found(): string {
		return '<p class="dpma-no-faqs">' . esc_html__( 'No FAQs found.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * The FAQ IDs this visitor may view, in the query's order (F-S50-02).
	 *
	 * The gate meta of every candidate is loaded in one narrow query, then the
	 * unchanged predicate, Visibility::user_can_view(), answers each from memory.
	 *
	 * @param int[]      $faq_ids    Candidate FAQ IDs, in display order.
	 * @param Visibility $visibility The access predicate.
	 * @return int[]
	 */
	private function filter_visible_faq_ids( array $faq_ids, Visibility $visibility ): array {
		$visibility->prime_gate_meta( $faq_ids );

		$visible = array();
		foreach ( $faq_ids as $faq_id ) {
			if ( $visibility->user_can_view( $faq_id ) ) {
				$visible[] = $faq_id;
			}
		}

		return $visible;
	}

	/**
	 * The FAQs among $faq_ids that match a search, in $faq_ids' order (F-S7-01).
	 *
	 * The no-JS search of `[dpma_faqs]`. It searches only the IDs the visitor
	 * may already view, and keeps the listing's visibility seam on, so it can
	 * never reveal a FAQ the browse list would not. The match itself is core's
	 * `s` search, the same one the REST /faqs route runs for the module's
	 * search, so a search reads the same with or without JavaScript, and it keeps
	 * that route's scope: a locked FAQ cannot be found by its body words
	 * (Visibility::search_scope(), F-S62-01).
	 *
	 * @param int[]  $faq_ids Visible FAQ IDs, in display order.
	 * @param string $search  The search text (sanitised).
	 * @return int[]
	 */
	private function search_faq_ids( array $faq_ids, string $search ): array {
		if ( array() === $faq_ids || '' === $search ) {
			return $faq_ids;
		}

		$query = new \WP_Query(
			array_merge(
				array(
					'post_type'              => Content_Keys::faq(),
					'post_status'            => 'publish',
					'post__in'               => $faq_ids,
					's'                      => $search,
					'posts_per_page'         => count( $faq_ids ),
					'dpma_apply_visibility'  => true,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				),
				Visibility::search_scope()
			)
		);

		$matched = array_map( 'intval', (array) $query->posts );

		return array_values( array_intersect( $faq_ids, $matched ) );
	}

	/**
	 * The visible FAQs of the whole library that match a search, in list order (F-S52-01).
	 *
	 * The no-JS search of a list the per-render cap cut. It is the query the REST
	 * /faqs route runs for the script's search: the shared list arguments plus core's
	 * `s` and Visibility::search_scope(), IDs only, bounded by the same cap, with the
	 * visibility seam on and the unchanged per-FAQ predicate applied to what comes back.
	 *
	 * @param string     $search        The search text (sanitised).
	 * @param string     $orderby       The list's sort.
	 * @param string     $order         ASC or DESC.
	 * @param string     $category_slug FAQ category slug; '' for every category.
	 * @param int        $max           Most IDs the search may return.
	 * @param Visibility $visibility    The access predicate.
	 * @return int[]
	 */
	private function search_faq_library( string $search, string $orderby, string $order, string $category_slug, int $max, Visibility $visibility ): array {
		$query = new \WP_Query(
			array_merge(
				array(
					's'                      => $search,
					'posts_per_page'         => $max,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				),
				self::faq_list_query_args( $orderby, $order, $category_slug ),
				Visibility::search_scope()
			)
		);

		return $this->filter_visible_faq_ids( array_map( 'intval', (array) $query->posts ), $visibility );
	}

	/**
	 * Hydrate the FAQs of the page being drawn, in the given order (F-S50-02).
	 *
	 * Posts and meta are primed for exactly these IDs in one pass each (the item and
	 * its source link read FAQ meta); terms are not read.
	 *
	 * @param int[] $faq_ids FAQ IDs of the page about to be rendered.
	 * @return \WP_Post[]
	 */
	private function load_faq_page( array $faq_ids ): array {
		if ( array() === $faq_ids ) {
			return array();
		}

		_prime_post_caches( $faq_ids, false, true );

		$posts = array();
		foreach ( $faq_ids as $faq_id ) {
			$post = get_post( $faq_id );
			if ( $post instanceof \WP_Post ) {
				$posts[] = $post;
			}
		}

		return $posts;
	}

	/**
	 * Normalise the display attributes of `[dpma_faqs]` (F28-07).
	 *
	 * `style` only selects a template, but an unknown value was printed into the
	 * class name and forwarded verbatim as data-style to the load-more request, so
	 * page 2 could render differently from page 1. It is allow-listed here.
	 *
	 * The heading is ONE tag for the whole list, from one clamp. It is printed by
	 * the server render AND forwarded as data-heading-level, so the items the
	 * client loads later use the same element. The /faqs route that renders those
	 * items accepts h2-h6 only (a FAQ list never owns the page's h1), so h1 is not
	 * a valid choice here either: it falls to the default, as it does there.
	 *
	 * @param mixed $style         Raw `style` attribute.
	 * @param mixed $heading_level Raw `heading_level` attribute.
	 * @return array{style:string,heading_tag:string}
	 */
	private function normalise_faq_display( $style, $heading_level ): array {
		return array(
			'style'       => self::faq_style( (string) $style ),
			'heading_tag' => self::faq_heading_tag( $this->clamp_heading_tag( $heading_level, 3 ) ),
		);
	}

	/**
	 * A FAQ item display style from the allow-list; anything else is the default.
	 *
	 * @param string $style Candidate style.
	 * @return string One of self::FAQ_STYLES.
	 */
	private static function faq_style( string $style ): string {
		return in_array( $style, self::FAQ_STYLES, true ) ? $style : self::FAQ_STYLES[0];
	}

	/**
	 * A FAQ question heading element from the allow-list; anything else is the default.
	 *
	 * @param string $tag Candidate element name.
	 * @return string One of self::FAQ_HEADING_TAGS.
	 */
	private static function faq_heading_tag( string $tag ): string {
		return in_array( $tag, self::FAQ_HEADING_TAGS, true ) ? $tag : 'h3';
	}

	/**
	 * A11Y-04 — clamp a `heading_level` shortcode attribute to a valid tag.
	 *
	 * Shared by every shortcode that exposes the attribute, so the clamp is
	 * written once rather than re-rolled per shortcode (the pattern this
	 * codebase already had at `render_faqs()`, which was simply never
	 * propagated to its siblings).
	 *
	 * The default is **2**, not 3: a shortcode dropped into an ordinary page
	 * sits directly under that page's `<h1>`, so `<h2>` is the correct
	 * default and `<h3>` is the exception an author opts into. Several
	 * shortcodes previously hard-coded `<h3>` as their FIRST heading, which
	 * skips a level and breaks heading-order navigation (WCAG 1.3.1) — axe
	 * confirmed it on four URLs.
	 *
	 * @param mixed $level    Raw attribute value.
	 * @param int   $fallback Level to use when the value is not 1-6.
	 * @return string A heading tag name, e.g. 'h2'.
	 */
	protected function clamp_heading_tag( $level, int $fallback = 2 ): string {
		$allowed = array( '1', '2', '3', '4', '5', '6' );

		return in_array( (string) $level, $allowed, true )
			? 'h' . (string) $level
			: 'h' . $fallback;
	}

	/**
	 * Render single FAQ shortcode
	 *
	 * Usage: [dpma_faq id="123"]. Attributes: `id` (required FAQ post ID) and
	 * `heading_level` (1-6, default 2).
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_single_faq( array $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'id'            => 0,   // FAQ post ID (required)
				// A11Y-04: the list/grid sibling [dpma_faqs] has always exposed
				// this; the single-FAQ shortcode in the same file never got it.
				'heading_level' => '2',
			),
			$atts,
			'dpma_faq'
		);

		$faq_id = (int) $atts['id'];

		if ( ! $faq_id ) {
			if ( ! Visibility::current_user_can_author( Visibility::CONTENT_FAQ ) ) {
				return '';
			}
			return '<p class="dpma-shortcode-hint">' . esc_html__( 'Add a FAQ ID to display a FAQ, for example [dpma_faq id="123"]. You can find each FAQ\'s ID in the FAQs list in the admin.', 'dantian-policy-management' ) . '</p>';
		}

		$faq     = get_post( $faq_id );
		$faq_cpt = Content_Keys::faq();

		if ( ! $faq || $faq->post_type !== $faq_cpt || $faq->post_status !== 'publish' ) {
			return '<p class="dpma-error">' . esc_html__( 'FAQ not found.', 'dantian-policy-management' ) . '</p>';
		}

		// Check visibility. F-GATE-VOICES: logged-out visitors get the shared
		// login gate (render_login_gate(), from Shortcodes_Saved_Items_Trait) —
		// "you are not logged in" — while a logged-in but unauthorised visitor
		// keeps the permission gate (render_permission_gate()) — "you are
		// forbidden". These are two distinct states; do not collapse them.
		// The wording is Visibility::access_message(): the message the site
		// configured, else the shipped FAQ default — not a copy kept here.
		$visibility = Visibility::instance();
		if ( ! $visibility->user_can_view( $faq_id ) ) {
			return is_user_logged_in()
				? $this->render_permission_gate( Visibility::access_message( 'restricted', true ) )
				: $this->render_login_gate( Visibility::access_message( 'login', true ) );
		}

		// FAQs use post_title for question, post_content for answer — through
		// the shared content gate (password form when locked; one render when
		// the answer embeds [dpma_faq] for itself).
		$question = $faq->post_title;
		$answer   = Content_Gate::body_html( $faq );

		// Enqueue FAQ styles (uses registered handle from class-plugin.php)
		Plugin::enqueue_frontend_entry();
		wp_enqueue_style( 'dpma-frontend-faq' );

		$heading_tag = $this->clamp_heading_tag( $atts['heading_level'] );

		ob_start();
		?>
		<div class="dpma-single-faq">
			<<?php echo esc_html( $heading_tag ); ?> class="dpma-faq-question"><?php echo esc_html( $question ); ?></<?php echo esc_html( $heading_tag ); ?>>
			<div class="dpma-faq-answer">
				<?php if ( post_password_required( $faq_id ) ) : ?>
					<?php // A locked FAQ's answer is core's password form; the frontend allowlist keeps its field. ?>
					<?php echo wp_kses( $answer, dpma_kses_allowed() ); ?>
				<?php else : ?>
					<?php echo wp_kses( FAQ_Answer_Html::sanitize( $answer ), FAQ_Answer_Html::allowed_html() ); ?>
				<?php endif; ?>
			</div>
			<?php echo wp_kses( FAQ_Feedback::render_buttons( $faq_id ), dpma_kses_allowed() ); ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Echo one FAQ item in the requested display style.
	 *
	 * The single dispatch behind both the [dpma_faqs] render loop and
	 * render_faq_item_html() (the REST /faqs payload), so an item loaded by
	 * lazy-load or server search is the same markup, feedback widget and source
	 * link included, as one rendered with the page (JS26-F5-05).
	 *
	 * @param int    $faq_id      FAQ post ID.
	 * @param string $question    FAQ question.
	 * @param string $answer      FAQ answer (the_content-filtered HTML).
	 * @param string $style       Display style: accordion, list or grid; anything else renders as accordion.
	 * @param string $heading_tag Heading element for list/grid questions, h2 to h6; anything else is h3.
	 * @param string $anchor_id   Optional id for the item, the target of a no-JS "Load more FAQs" link.
	 * @param bool   $hidden      Whether the item renders hidden: a no-JS search did not match it.
	 */
	private function output_faq_item( int $faq_id, string $question, string $answer, string $style, string $heading_tag, string $anchor_id = '', bool $hidden = false ): void {
		// F-S47-03 — the boundary of the public renderer: the callers clamp these
		// too, but render_faq_item_html() takes them as given, and the heading is
		// printed as an element name, so each is checked against its allow-list here.
		$style       = self::faq_style( $style );
		$heading_tag = self::faq_heading_tag( strtolower( $heading_tag ) );

		if ( 'accordion' === $style ) {
			$this->render_faq_accordion_item( $faq_id, $question, $answer, $anchor_id, $hidden );
		} elseif ( 'list' === $style ) {
			$this->render_faq_list_item( $faq_id, $question, $answer, $heading_tag, $anchor_id, $hidden );
		} else {
			$this->render_faq_grid_item( $faq_id, $question, $answer, $heading_tag, $anchor_id, $hidden );
		}
	}

	/**
	 * Render one FAQ item to a string: the renderer the REST /faqs payload uses.
	 *
	 * The style and heading element are checked against their allow-lists here, and the
	 * rest is escaped where it is built (esc_html/esc_attr/esc_url/tag_escape in the
	 * item templates, the answer through wp_kses() with FAQ_Answer_Html's
	 * allowlist), so the string is safe for the client to insert as-is.
	 *
	 * @param int    $faq_id      FAQ post ID.
	 * @param string $question    FAQ question.
	 * @param string $answer      FAQ answer (the_content-filtered HTML).
	 * @param string $style       Display style: accordion, list or grid; anything else renders as accordion.
	 * @param string $heading_tag Heading element for list/grid questions, h2 to h6; anything else is h3.
	 * @return string Item HTML.
	 */
	public function render_faq_item_html( int $faq_id, string $question, string $answer, string $style = 'accordion', string $heading_tag = 'h3' ): string {
		ob_start();
		$this->output_faq_item( $faq_id, $question, $answer, $style, $heading_tag );
		return (string) ob_get_clean();
	}

	/**
	 * Render FAQ accordion item
	 *
	 * @param int    $faq_id  FAQ post ID.
	 * @param string $question FAQ question.
	 * @param string $answer   FAQ answer.
	 * @param string $anchor_id Optional element id (page anchor).
	 * @param bool   $hidden    Whether the item renders hidden (a no-JS search did not match it).
	 */
	private function render_faq_accordion_item( int $faq_id, string $question, string $answer, string $anchor_id = '', bool $hidden = false ): void {
		// Open when the reader is coming back from this FAQ's feedback form post,
		// so the outcome notice inside it is visible.
		?>
		<details class="dpma-faq-accordion-item" data-faq-id="<?php echo esc_attr( $faq_id ); ?>"
			<?php if ( '' !== $anchor_id ) : ?>
				id="<?php echo esc_attr( $anchor_id ); ?>"
			<?php endif; ?>
			<?php if ( null !== FAQ_Feedback::returned_result( $faq_id ) ) : ?>
				open
			<?php endif; ?>
			<?php if ( $hidden ) : ?>
				hidden
			<?php endif; ?>
		>
			<summary class="dpma-faq-accordion-summary">
				<span class="dpma-faq-question-text"><?php echo esc_html( $question ); ?></span>
				<span class="dpma-faq-icon" aria-hidden="true"></span>
			</summary>
			<div class="dpma-faq-accordion-content">
				<div class="dpma-faq-answer">
					<?php if ( post_password_required( $faq_id ) ) : ?>
						<?php // A locked FAQ's answer is core's password form; the frontend allowlist keeps its field. ?>
						<?php echo wp_kses( $answer, dpma_kses_allowed() ); ?>
					<?php else : ?>
						<?php // The item starts closed, so an embed in it waits until it is opened (S45-04). ?>
						<?php echo wp_kses( FAQ_Answer_Html::lazy_embeds( FAQ_Answer_Html::sanitize( $answer ) ), FAQ_Answer_Html::allowed_html() ); ?>
					<?php endif; ?>
				</div>
				<?php $this->render_faq_source_link( $faq_id ); ?>
				<?php echo wp_kses( FAQ_Feedback::render_buttons( $faq_id ), dpma_kses_allowed() ); ?>
			</div>
		</details>
		<?php
	}

	/**
	 * Render FAQ list item
	 *
	 * @param int    $faq_id      FAQ post ID.
	 * @param string $question    FAQ question.
	 * @param string $answer      FAQ answer.
	 * @param string $heading_tag HTML heading element to use, e.g. 'h3'. Defaults to 'h3'.
	 * @param string $anchor_id   Optional element id (page anchor).
	 * @param bool   $hidden      Whether the item renders hidden (a no-JS search did not match it).
	 */
	private function render_faq_list_item( int $faq_id, string $question, string $answer, string $heading_tag = 'h3', string $anchor_id = '', bool $hidden = false ): void {
		?>
		<div class="dpma-faq-list-item" data-faq-id="<?php echo esc_attr( $faq_id ); ?>"
			<?php if ( '' !== $anchor_id ) : ?>
				id="<?php echo esc_attr( $anchor_id ); ?>"
			<?php endif; ?>
			<?php if ( $hidden ) : ?>
				hidden
			<?php endif; ?>
		>
			<<?php echo tag_escape( $heading_tag ); ?> class="dpma-faq-question"><?php echo esc_html( $question ); ?></<?php echo tag_escape( $heading_tag ); ?>>
			<div class="dpma-faq-answer">
				<?php if ( post_password_required( $faq_id ) ) : ?>
					<?php // A locked FAQ's answer is core's password form; the frontend allowlist keeps its field. ?>
					<?php echo wp_kses( $answer, dpma_kses_allowed() ); ?>
				<?php else : ?>
					<?php echo wp_kses( FAQ_Answer_Html::sanitize( $answer ), FAQ_Answer_Html::allowed_html() ); ?>
				<?php endif; ?>
			</div>
			<?php $this->render_faq_source_link( $faq_id ); ?>
			<?php echo wp_kses( FAQ_Feedback::render_buttons( $faq_id ), dpma_kses_allowed() ); ?>
		</div>
		<?php
	}

	/**
	 * Render FAQ grid item
	 *
	 * @param int    $faq_id      FAQ post ID.
	 * @param string $question    FAQ question.
	 * @param string $answer      FAQ answer.
	 * @param string $heading_tag HTML heading element to use, e.g. 'h3'. Defaults to 'h3'.
	 * @param string $anchor_id   Optional element id (page anchor).
	 * @param bool   $hidden      Whether the item renders hidden (a no-JS search did not match it).
	 */
	private function render_faq_grid_item( int $faq_id, string $question, string $answer, string $heading_tag = 'h3', string $anchor_id = '', bool $hidden = false ): void {
		?>
		<div class="dpma-faq-grid-item" data-faq-id="<?php echo absint( $faq_id ); ?>"
			<?php if ( '' !== $anchor_id ) : ?>
				id="<?php echo esc_attr( $anchor_id ); ?>"
			<?php endif; ?>
			<?php if ( $hidden ) : ?>
				hidden
			<?php endif; ?>
		>
			<div class="dpma-faq-grid-inner">
				<<?php echo tag_escape( $heading_tag ); ?> class="dpma-faq-question"><?php echo esc_html( $question ); ?></<?php echo tag_escape( $heading_tag ); ?>>
				<div class="dpma-faq-answer">
					<?php if ( post_password_required( $faq_id ) ) : ?>
						<?php // A locked FAQ's answer is core's password form; the frontend allowlist keeps its field. ?>
						<?php echo wp_kses( $answer, dpma_kses_allowed() ); ?>
					<?php else : ?>
						<?php echo wp_kses( FAQ_Answer_Html::sanitize( $answer ), FAQ_Answer_Html::allowed_html() ); ?>
					<?php endif; ?>
				</div>
				<?php $this->render_faq_source_link( $faq_id ); ?>
				<?php echo wp_kses( FAQ_Feedback::render_buttons( $faq_id ), dpma_kses_allowed() ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Warm the caches of the documents a set of FAQs link to.
	 *
	 * The FAQs' own meta is primed by the list query, but the documents their
	 * "Source:" links point at are a second entity set nothing primes: each item
	 * would otherwise cost get_post() plus the visibility gate's reads (the gate
	 * meta and, after the D-8 stamp, the audience terms, which core's primer does
	 * not reach). Public because the REST /faqs route renders the same items
	 * through render_faq_item_html().
	 *
	 * @param array<int,int> $faq_ids FAQ post IDs about to be rendered.
	 */
	public function prime_faq_source_documents( array $faq_ids ): void {
		$source_ids = array();
		foreach ( $faq_ids as $faq_id ) {
			$source_id = (int) get_post_meta( (int) $faq_id, '_dpma_faq_source_document_id', true );
			if ( $source_id > 0 ) {
				$source_ids[ $source_id ] = $source_id;
			}
		}

		if ( array() === $source_ids ) {
			return;
		}

		// The link reads the post row (status, title, permalink) and asks the
		// visibility gate: the rows are primed without terms or the all-keys meta,
		// and the gate gets its own batch (the audience terms and the gate meta
		// keys), not a term query per restricted source document.
		$source_ids = array_values( $source_ids );
		_prime_post_caches( $source_ids, false, false );
		Visibility::instance()->prime_gate_meta( $source_ids );
	}

	/**
	 * The document a FAQ was written from, when the viewer may be pointed at it.
	 *
	 * The one rule behind the "Source:" link and the FAQ page's breadcrumb: the
	 * source must be published and one the viewer may open, or neither names it.
	 *
	 * @since 1.0.0
	 * @param int $faq_id FAQ post ID.
	 * @return \WP_Post|null The source document, or null when there is none to show.
	 */
	public static function faq_source_document( int $faq_id ): ?\WP_Post {
		$source_id = (int) get_post_meta( $faq_id, '_dpma_faq_source_document_id', true );
		if ( ! $source_id ) {
			return null;
		}

		$source = get_post( $source_id );
		if ( ! $source instanceof \WP_Post || 'publish' !== $source->post_status ) {
			return null;
		}

		if ( ! Visibility::instance()->user_can_view( $source_id ) ) {
			return null;
		}

		return $source;
	}

	/**
	 * The source document link for a FAQ, as one escaped string.
	 *
	 * Every dynamic value is escaped as it is bound. The document glyph is inline,
	 * so the page needs no icon font for it (S5-02); its fill follows the text
	 * colour, forced-colours included.
	 *
	 * @since 1.0.0
	 * @param int $faq_id FAQ post ID.
	 * @return string The markup, or '' when there is no source to show.
	 */
	public static function faq_source_link_html( int $faq_id ): string {
		$source = self::faq_source_document( $faq_id );
		if ( null === $source ) {
			return '';
		}

		return sprintf(
			'<p class="dpma-faq-source-link"><svg class="dpma-faq-source-icon" aria-hidden="true" focusable="false" width="14" height="14" viewBox="0 0 20 20" fill="currentColor"><path d="M12 2l4 4v12H4V2h8zM5 3v1h6V3H5zm7 3h3l-3-3v3zM5 5v1h6V5H5zm10 3V7H5v1h10zM5 9v1h4V9H5zm10 3V9h-5v3h5zM5 11v1h4v-1H5zm10 3v-1H5v1h10zm-3 2v-1H5v1h7z"/></svg> <span class="dpma-faq-source-label">%1$s</span> <a href="%2$s">%3$s</a></p>',
			esc_html__( 'Source:', 'dantian-policy-management' ),
			esc_url( (string) get_permalink( $source ) ),
			esc_html( $source->post_title )
		);
	}

	/**
	 * Render source document link for an FAQ item.
	 *
	 * @param int $faq_id FAQ post ID.
	 */
	private function render_faq_source_link( int $faq_id ): void {
		echo wp_kses( self::faq_source_link_html( $faq_id ), dpma_kses_allowed() );
	}

	/**
	 * FAQPage questions collected from every `[dpma_faqs]` on this request, by FAQ ID.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private static array $faq_schema_entries = array();

	/**
	 * Whether the footer printer is already registered for this request.
	 *
	 * @var bool
	 */
	private static bool $faq_schema_hooked = false;

	/**
	 * One FAQPage `Question` entry from a FAQ's HTML-context title and answer.
	 *
	 * `get_the_title()` is texturised (`Don&#8217;t`) and the filtered body is
	 * markup. The JSON-LD payload is plain text, so tags are stripped first and
	 * the remaining entities are decoded (F-S47-05), through the shared
	 * Json_Text helper, so a decoded `<` can reach the payload. The defence is at
	 * print time, see print_faq_schema().
	 *
	 * @param string $question    Question, as get_the_title() returns it.
	 * @param string $answer_html Answer, as the content gate returns it.
	 * @return array<string,mixed>
	 */
	private static function faq_schema_entry( string $question, string $answer_html ): array {
		return array(
			'@type'          => 'Question',
			'name'           => Json_Text::plain( wp_strip_all_tags( $question ) ),
			'acceptedAnswer' => array(
				'@type' => 'Answer',
				'text'  => Json_Text::plain( wp_strip_all_tags( $answer_html ) ),
			),
		);
	}

	/**
	 * Collect FAQs for the page's FAQPage structured data and make sure it prints.
	 *
	 * The block used to be queued on `wp_head` from inside the shortcode render.
	 * A shortcode runs during `the_content`, which on a classic (PHP-template)
	 * theme is AFTER `wp_head()` has already fired in header.php, so the callback
	 * was registered too late and the structured data was silently missing; it
	 * only worked on block themes. `wp_footer` fires after the content on both,
	 * and a page with several `[dpma_faqs]` now gets ONE FAQPage (several FAQPage
	 * entities for a URL is an error to search engines), each FAQ counted once.
	 *
	 * @param array<int,array<string,mixed>> $entries Question entries keyed by FAQ ID.
	 * @return void
	 */
	private static function queue_faq_schema( array $entries ): void {
		foreach ( $entries as $faq_id => $entry ) {
			self::$faq_schema_entries[ (int) $faq_id ] = $entry;
		}

		if ( self::$faq_schema_hooked ) {
			return;
		}

		self::$faq_schema_hooked = true;
		add_action(
			'wp_footer',
			static function () {
				self::print_faq_schema();
			}
		);
	}

	/**
	 * Print the collected FAQPage block, once, and reset for the next render.
	 *
	 * An entry can hold a literal `<script` or `</script>` once its entities are
	 * decoded. Json_Island::print_ld_json() hex-escapes `<`, `>` and `&`, so the block
	 * cannot close its own tag, and core has nothing to refuse: current core prints
	 * nothing at all for such a payload in a type it does not recognise.
	 *
	 * @return void
	 */
	private static function print_faq_schema(): void {
		$entries = array_values( self::$faq_schema_entries );

		self::$faq_schema_entries = array();
		self::$faq_schema_hooked  = false;

		if ( array() === $entries ) {
			return;
		}

		Json_Island::print_ld_json(
			array(
				'@context'   => 'https://schema.org',
				'@type'      => 'FAQPage',
				'mainEntity' => $entries,
			)
		);
	}

	/**
	 * Find [dpma_faq] usages in $content missing the required "id" attribute
	 * (2E-006). Uses WordPress's own shortcode parser rather than a
	 * hand-rolled pattern — see find_docs_shortcode_warnings() in
	 * trait-shortcodes-docsite.php for the shared rationale; both are called
	 * together from check_required_shortcode_attributes() (docsite trait,
	 * hooked on `save_post` in class-shortcodes.php).
	 *
	 * @param string $content Post content.
	 * @return string[] One warning string per misconfigured [dpma_faq] usage.
	 */
	private function find_faq_shortcode_warnings( string $content ): array {
		if ( ! has_shortcode( $content, 'dpma_faq' ) ) {
			return array();
		}

		$warnings = array();
		$pattern  = '/' . get_shortcode_regex( array( 'dpma_faq' ) ) . '/';

		if ( preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$shortcode_atts = shortcode_parse_atts( $match[3] );
				$faq_id         = is_array( $shortcode_atts ) ? absint( $shortcode_atts['id'] ?? 0 ) : 0;

				if ( ! $faq_id ) {
					$warnings[] = __( '[dpma_faq] is missing its required "id" attribute, e.g. [dpma_faq id="123"] — visitors who are not editors will see a blank page.', 'dantian-policy-management' );
				}
			}
		}

		return $warnings;
	}

	/**
	 * R5 — does at least one published FAQ exist, ignoring visibility?
	 *
	 * The probe has to see past the listing gate (Visibility::add_visibility_where()),
	 * which is what the explicit `dpma_apply_visibility => false` opt-out is for:
	 * a system question, not a listing (S4-N5 — this used to be raw SQL for that
	 * reason alone). One ID at most, no count query; it returns a boolean and
	 * never any content.
	 *
	 * It asks the same question the listing asked. When the shortcode is scoped
	 * to a category, the probe is scoped to it too: an empty or misspelled
	 * `category="…"` has no FAQs to hide, and answering for the whole site told
	 * an administrator they lacked permission, and a guest to log in, when the
	 * category was simply empty (F28-06).
	 *
	 * @param string $faq_cpt      FAQ post type slug.
	 * @param string $category_tax FAQ category taxonomy slug.
	 * @param string $category     Category slug the shortcode is scoped to, or '' for none.
	 * @return bool
	 */
	private function published_faqs_exist( string $faq_cpt, string $category_tax = '', string $category = '' ): bool {
		$args = array(
			'post_type'              => $faq_cpt,
			'post_status'            => 'publish',
			'posts_per_page'         => 1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'dpma_apply_visibility'  => false,
		);

		if ( '' !== $category && '' !== $category_tax ) {
			$args = Query_Args::with_tax_query(
				$args,
				array(
					array(
						'taxonomy' => $category_tax,
						'field'    => 'slug',
						'terms'    => $category,
					),
				)
			);
		}

		$probe = new \WP_Query( $args );

		return array() !== $probe->posts;
	}
}
