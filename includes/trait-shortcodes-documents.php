<?php
/**
 * Shortcodes — Document listing and search
 *
 * Extracted from class-shortcodes.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

// The one reader of `dpma_document_list_max` (F-S52-02); loaded here so a host of this trait finds it.
require_once __DIR__ . '/class-document-list-ceiling.php';

trait Shortcodes_Documents_Trait {
	/**
	 * PF-F39-1 — extra batches [dpma_documents] may scan beyond the ones an
	 * entirely-visible list would need, to top up rows the per-post
	 * user_can_view() check dropped.
	 *
	 * The query opts into the SQL visibility gate, so such drops are the residual
	 * disagreements between that gate and the PHP predicate (saved-selector
	 * audiences, password rules) — a handful, not a library's worth. Four spare
	 * batches absorb them; past that the viewer simply sees a shorter list than
	 * `limit` rather than the loop paging every full post in the library.
	 */
	private const VISIBLE_SCAN_EXTRA_BATCHES = 4;

	/**
	 * PERF-F3 — how many documents the `[dpma_kb]` bucket walk reads when no one has
	 * hooked `dpma_document_list_max`. A hooked value replaces it, and a hooked 0 lifts
	 * it (F-S52-02): see Document_List_Ceiling::read().
	 */
	private const KB_BUCKET_MAX = 2000;

	/**
	 * F-S52-03 — the most documents `[dpma_documents limit="…"]` will list when no one has
	 * hooked `dpma_document_list_max`. The attribute is author-controlled and drove how
	 * many rows were read with no upper bound; a hooked value replaces this, and a hooked 0
	 * lifts it (Document_List_Ceiling::read()).
	 */
	private const DOCUMENTS_LIMIT_MAX = 500;

	/**
	 * Render the document and FAQ search box shortcode.
	 *
	 * Usage: [dpma_search]. Attributes: `placeholder` (input placeholder text) and
	 * `tag` (comma-separated document tag slugs; the client constrains search
	 * calls to documents carrying ALL of them). Each instance gets its own element
	 * ids, so several can share a page.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_search( array $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'placeholder' => __( 'Search documents and FAQs...', 'dantian-policy-management' ),
				'tag'         => '',
			),
			$atts,
			'dpma_search'
		);

		// The search box is driven by the entry module. Queue it here as well as at
		// enqueue time so a render outside post_content (widget, block template,
		// page builder, do_shortcode()) is not a dead input (XD-php-039).
		Plugin::enqueue_frontend_entry();
		// The form is wired by dpma-search, which the entry module loads by
		// import(); enqueuing it here has WordPress preload it on this page only.
		Plugin::enqueue_module( 'dpma-search' );

		// Sanitize tag scope: comma-separated tag slugs. The JS layer reads
		// data-dpma-tag and constrains REST search calls to docs carrying
		// ALL the listed tags (AND).
		$tag_scope = '';
		if ( '' !== $atts['tag'] ) {
			$tag_parts = array_filter( array_map( 'sanitize_title', array_map( 'trim', explode( ',', (string) $atts['tag'] ) ) ) );
			$tag_scope = implode( ',', $tag_parts );
		}

		// F28-08 — ids unique per instance, as [dpma_faqs] already does: with two
		// [dpma_search] blocks on a page the fixed ids made `label for`,
		// `aria-describedby` and the Save Search `data-target` resolve to the first
		// block only (WCAG 4.1.1 / 1.3.1). The scripts find the input by class within
		// the block, not by this id.
		$input_id = wp_unique_id( 'dpma-search-input-' );
		$hint_id  = wp_unique_id( 'dpma-search-hint-' );

		// PRIV-31 — say, before the visitor types, that Free records their searches.
		$pre_submit = Search_Notice::resolve( $input_id );

		ob_start();
		?>
		<div class="dpma-search" role="search">
			<form class="dpma-search-form" action="" method="get" data-dpma-tag="<?php echo esc_attr( $tag_scope ); ?>">
				<label for="<?php echo esc_attr( $input_id ); ?>" class="screen-reader-text">
					<?php esc_html_e( 'Search', 'dantian-policy-management' ); ?>
				</label>
				<input type="search" id="<?php echo esc_attr( $input_id ); ?>" class="dpma-search-input" name="dpma_search" value="<?php echo esc_attr( Search_Results::query() ); ?>" placeholder="<?php echo esc_attr( $atts['placeholder'] ); ?>" autocomplete="off" aria-describedby="<?php echo esc_attr( Search_Notice::describedby( $hint_id, $pre_submit ) ); ?>">
				<button type="submit" class="dpma-search-button">
					<span class="screen-reader-text"><?php esc_html_e( 'Search', 'dantian-policy-management' ); ?></span>
					<svg aria-hidden="true" width="20" height="20" viewBox="0 0 20 20" fill="currentColor">
						<path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/>
					</svg>
				</button>
				<?php if ( is_user_logged_in() ) : ?>
					<?php /* no-js-path: admin-post dpma_save_search — once the search is submitted, Search_Results::render_save_search_form() prints a "Save the search" form that posts it. */ ?>
					<button type="button" class="dpma-save-search-btn" data-target="<?php echo esc_attr( $input_id ); ?>">
						<?php esc_html_e( 'Save Search', 'dantian-policy-management' ); ?>
					</button>
				<?php endif; ?>
			<?php Search_Results::render_query_fields(); ?>
			<?php Search_Notice::render( $pre_submit, 'search', $input_id ); ?></form>
			<p class="dpma-search-message" role="status" aria-live="polite"></p>
			<p id="<?php echo esc_attr( $hint_id ); ?>" class="screen-reader-text">
				<?php esc_html_e( 'Type to search. Results will appear below.', 'dantian-policy-management' ); ?>
			</p>
			<?php Search_Results::render_save_search_form(); ?>
			<?php Search_Results::render( $tag_scope ); ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Most batches the [dpma_documents] top-up loop may fetch (PF-F39-1).
	 *
	 * Always enough for a fully-visible list to fill — ceil( limit / batch ) —
	 * plus VISIBLE_SCAN_EXTRA_BATCHES for rows the per-post visibility check
	 * drops, and never below one batch.
	 *
	 * @param int $visible_limit Documents the shortcode will show at most.
	 * @param int $batch_size    Posts fetched per batch.
	 * @return int
	 */
	private function visible_scan_batch_ceiling( int $visible_limit, int $batch_size ): int {
		$needed = $batch_size > 0 ? (int) ceil( $visible_limit / $batch_size ) : 1;

		return max( 1, $needed ) + self::VISIBLE_SCAN_EXTRA_BATCHES;
	}

	/**
	 * Render documents list
	 *
	 * Supported attributes: `type` (document type slug), `category` (category slug),
	 * `tag` (comma-separated document tag slugs — a document matching ANY listed tag
	 * is included), `limit` (maximum documents shown) and `columns`. When several of
	 * type/category/tag are given, a document must satisfy all of them.
	 *
	 * F-S52-03 — `limit` is clamped to DOCUMENTS_LIMIT_MAX (a hooked `dpma_document_list_max`
	 * replaces it, 0 lifting it) and the list says so when the clamp cut documents off.
	 * The scan walks IDs only: the batches carry no post rows, no meta and no terms, the
	 * visibility gate runs on those IDs, and only the documents actually printed are
	 * hydrated, in one query, as render_kb() does.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_documents( array $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'type'     => '',
				'category' => '',
				'tag'      => '',
				'limit'    => 20,
				'columns'  => 1,
			),
			$atts,
			'dpma_documents'
		);

		// The base sheet first, before any branch can return markup: the gates and
		// "no results" notices use its classes too, and outside post_content this
		// is the only enqueue (OOS-F1-A). No entry module: nothing here drives it.
		wp_enqueue_style( 'dpma-frontend' );

		// F28-01 — OBS-1 keeps every document, Public ones included, out of
		// anonymous listings. user_can_view() answers "may this visitor open
		// this one document" (yes, for a Public one) and is not that question,
		// so the listing asks the governance setting itself, and says why it is
		// empty in the same voice [dpma_faqs] does.
		$visibility = Visibility::instance();
		if ( $visibility->guests_see_no_documents() ) {
			return $this->render_login_gate( __( 'Please log in to view these documents.', 'dantian-policy-management' ) );
		}

		$requested     = max( 1, absint( $atts['limit'] ) );
		$ceiling       = Document_List_Ceiling::read( self::DOCUMENTS_LIMIT_MAX );
		$visible_limit = $ceiling > 0 ? min( $requested, $ceiling ) : $requested;
		// When the clamp bit, look for one more visible document than will print: only
		// finding it proves the list was cut, rather than merely asked-for-too-many.
		$scan_target = $visible_limit < $requested ? $visible_limit + 1 : $visible_limit;

		$document_cpt = Content_Keys::document();
		$type_tax     = Content_Keys::document_type();
		$category_tax = Content_Keys::document_category();
		$tag_tax      = Content_Keys::document_tag();

		$base_args = array(
			'post_type'             => $document_cpt,
			'post_status'           => 'publish',
			'orderby'               => 'title',
			'order'                 => 'ASC',
			// SQL-level gate first (whole batches of rows this visitor cannot
			// see are never fetched); the per-item user_can_view() below stays
			// as the backstop.
			'dpma_apply_visibility' => true,
		);

		$tax_query = array();

		// sanitize_title() before the query, matching render_kb() and
		// render_docs(). Not an injection fix — WP_Tax_Query resolves
		// field => 'slug' through get_terms(), which prepares its own SQL — but
		// shortcode attributes are required to be sanitised before use, and this
		// was the one of the three list shortcodes that never was.
		$type_slug     = '' !== (string) $atts['type'] ? sanitize_title( (string) $atts['type'] ) : '';
		$category_slug = '' !== (string) $atts['category'] ? sanitize_title( (string) $atts['category'] ) : '';

		if ( '' !== $type_slug ) {
			$tax_query[] = array(
				'taxonomy' => $type_tax,
				'field'    => 'slug',
				'terms'    => $type_slug,
			);
		}

		if ( '' !== $category_slug ) {
			$tax_query[] = array(
				'taxonomy' => $category_tax,
				'field'    => 'slug',
				'terms'    => $category_slug,
			);
		}

		// tag= takes a comma-separated list of tag slugs; a document carrying ANY of
		// them matches (the default IN operator). It ANDs with type/category.
		$tag_slugs = array_values(
			array_filter(
				array_map( 'sanitize_title', array_map( 'trim', explode( ',', (string) $atts['tag'] ) ) ),
				static function ( $slug ): bool {
					return '' !== $slug;
				}
			)
		);

		if ( ! empty( $tag_slugs ) ) {
			$tax_query[] = array(
				'taxonomy' => $tag_tax,
				'field'    => 'slug',
				'terms'    => $tag_slugs,
			);
		}

		if ( ! empty( $tax_query ) ) {
			$base_args = Query_Args::with_tax_query( $base_args, $tax_query );
		}

		// IDs only (F-S52-03): no post rows, no meta and no term rows for the batches.
		$base_args['fields']                 = 'ids';
		$base_args['update_post_meta_cache'] = false;
		$base_args['update_post_term_cache'] = false;

		$visible_ids   = array();
		$visible_count = 0;
		$paged         = 1;
		$batch_size    = max( 20, min( 100, $scan_target ) );
		$max_batches   = $this->visible_scan_batch_ceiling( $scan_target, $batch_size );

		while ( $visible_count < $scan_target && $paged <= $max_batches ) {
			$query_args                   = $base_args;
			$query_args['posts_per_page'] = $batch_size;
			$query_args['paged']          = $paged;
			$query_args['no_found_rows']  = true;

			$query     = new \WP_Query( $query_args );
			$batch_ids = array_map( 'intval', (array) $query->posts );

			if ( empty( $batch_ids ) ) {
				break;
			}

			// One narrow query for the three meta keys the gate reads, then the
			// (memoised) per-post predicate.
			$visibility->prime_gate_meta( $batch_ids );

			foreach ( $batch_ids as $batch_id ) {
				if ( ! $visibility->user_can_view( $batch_id ) ) {
					continue;
				}

				$visible_ids[] = $batch_id;
				++$visible_count;

				if ( $visible_count >= $scan_target ) {
					break;
				}
			}

			if ( count( $batch_ids ) < $batch_size ) {
				break;
			}

			++$paged;
		}

		$truncated = $visible_count > $visible_limit;
		if ( $truncated ) {
			$visible_ids = array_slice( $visible_ids, 0, $visible_limit );
		}

		// Hydrate only the documents that print, in one query, in the scan's order.
		$post_map      = $this->get_kb_posts_by_id( $visible_ids );
		$visible_posts = array();
		foreach ( $visible_ids as $visible_id ) {
			if ( isset( $post_map[ $visible_id ] ) ) {
				$visible_posts[] = $post_map[ $visible_id ];
			}
		}

		if ( empty( $visible_posts ) ) {
			// F11: a logged-out visitor may simply be gated out of everything —
			// tell them to sign in rather than claiming the library is empty. A
			// logged-in visitor with nothing visible keeps the neutral message;
			// naming that hidden documents exist would disclose restricted
			// content to someone already denied access.
			if ( ! is_user_logged_in() ) {
				return $this->render_login_gate( __( 'Please log in to view documents available to you.', 'dantian-policy-management' ) );
			}

			return '<p class="dpma-no-results">' . esc_html__( 'No documents found.', 'dantian-policy-management' ) . '</p>';
		}

		// frontend.css styles two and three columns; a larger value would print a class with no rule.
		$columns      = min( 3, absint( $atts['columns'] ) );
		$column_class = $columns > 1 ? 'dpma-columns-' . $columns : '';

		if ( is_user_logged_in() ) {
			Acknowledgements::instance()->prewarm_user_acknowledgements(
				get_current_user_id(),
				wp_list_pluck( $visible_posts, 'ID' )
			);
		}

		ob_start();
		?>
		<ul class="dpma-document-list <?php echo esc_attr( $column_class ); ?>" role="list">
			<?php foreach ( $visible_posts as $document ) : ?>
				<li class="dpma-document-item">
					<?php echo wp_kses_post( $this->render_document_card( $document ) ); ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php if ( $truncated ) : ?>
			<?php // F-S52-03 — the clamp cut the list: say so rather than show a shorter list as the whole answer. ?>
			<p class="dpma-shortcode-hint">
				<?php
				printf(
					/* translators: %s: number of documents the list shows. */
					esc_html__( 'Only the first %s documents are listed here.', 'dantian-policy-management' ),
					esc_html( number_format_i18n( $visible_limit ) )
				);
				?>
			</p>
		<?php endif; ?>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render the knowledge-base shortcode — documents grouped by category with an optional filter nav.
	 *
	 * PERF-F2: this used to call render_category_section() once per term, each
	 * owning its own `new \WP_Query` (query count linear in taxonomy
	 * cardinality — 3 queries per category, no plateau). It now runs ONE
	 * SQL-visibility-filtered query for the whole KB via
	 * get_kb_document_buckets() and buckets in PHP, mirroring the PERF-3
	 * discipline `render_type_category_grid()` already applies to the Hub
	 * (trait-shortcodes-hub.php).
	 *
	 * BOUNDED. Each category section
	 * prints its first `initial_show` cards (default 10; 0 = heading and link
	 * only) and, when the category holds more, a "View all N documents in
	 * {category}" link to the category archive, narrowed to `type` when set.
	 * N is the visible documents in the category and its descendants, which is
	 * what the archive lists; the bucket walk stops at KB_BUCKET_MAX documents
	 * (2000), or at the `dpma_document_list_max` a site hooked (0 = no limit), so N
	 * can be truncated there; a truncated KB says so (F-S52-02). Visibility is
	 * resolved on IDs before anything is hydrated, so only the printed cards are
	 * fetched and prewarmed. "Uncategorised" has no archive and stays unbounded.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_kb( array $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'type'         => '',
				'category'     => '',
				'show_filter'  => 'false',
				'initial_show' => 10, // PERF-F3: cards per category section before its "View all" link.
			),
			$atts,
			'dpma_kb'
		);

		$initial_show = max( 0, (int) $atts['initial_show'] );

		wp_enqueue_style( 'dpma-frontend' );

		// F-S36-01 — OBS-1, decided before any listing data is read, as
		// render_documents() does (F28-01): a guest who may see no documents gets
		// the login gate, never a cached map.
		if ( Visibility::instance()->guests_see_no_documents() ) {
			return $this->render_login_gate( __( 'Please log in to view documents available to you.', 'dantian-policy-management' ) );
		}

		$category_tax = Content_Keys::document_category();

		$term_args = array(
			'taxonomy'   => $category_tax,
			'hide_empty' => true,
			'orderby'    => 'name',
			'order'      => 'ASC',
		);

		if ( '' !== $atts['category'] ) {
			$term_args['slug'] = sanitize_title( $atts['category'] );
		}

		$categories = get_terms( $term_args );

		if ( is_wp_error( $categories ) ) {
			$categories = array();
		}

		$type_slug   = '' !== $atts['type'] ? sanitize_title( $atts['type'] ) : '';
		$show_filter = 'true' === $atts['show_filter'];

		// A category-scoped view (category="…") has nothing "uncategorised" to add;
		// only surface the catch-all section on an unscoped, full-taxonomy browse.
		$show_uncategorised = '' === $atts['category'];

		// ONE bucketed fetch for the whole KB (candidate IDs only — see
		// get_kb_document_buckets() for the caching/security contract) instead
		// of one query per category/uncategorised section.
		$buckets = $this->get_kb_document_buckets( $category_tax, $type_slug );

		// Union of every candidate ID this render will actually consider,
		// respecting category scoping: each category's documents and its
		// descendants' (the view-all count reads those), plus the uncategorised
		// bucket.
		$candidate_ids = array();
		foreach ( $categories as $category ) {
			foreach ( $buckets['by_term_deep'][ $category->term_id ] ?? $buckets['by_term'][ $category->term_id ] ?? array() as $post_id ) {
				$candidate_ids[] = $post_id;
			}
		}
		if ( $show_uncategorised ) {
			foreach ( $buckets['uncategorised'] as $post_id ) {
				$candidate_ids[] = $post_id;
			}
		}
		$candidate_ids = array_values( array_unique( array_map( 'intval', $candidate_ids ), SORT_NUMERIC ) );

		// PERF-F3: gate every candidate on its ID BEFORE hydrating anything —
		// one narrow query for the three meta keys the gate reads, then the
		// (memoised) per-post predicate — so the sections below know exactly
		// which cards they print and the view-all count is of visible documents.
		$visibility = Visibility::instance();
		$visibility->prime_gate_meta( $candidate_ids );
		$visible = array();
		foreach ( $candidate_ids as $post_id ) {
			if ( $visibility->user_can_view( $post_id ) ) {
				$visible[ $post_id ] = true;
			}
		}

		$plans      = array();
		$render_ids = array();
		foreach ( $categories as $category ) {
			$direct = $this->filter_kb_visible_ids( $buckets['by_term'][ $category->term_id ] ?? array(), $visible );
			$deep   = $this->filter_kb_visible_ids( $buckets['by_term_deep'][ $category->term_id ] ?? array(), $visible );

			// F-S36-02 — a category-scoped view lists only that term (its children are
			// not sections of their own), so a term whose documents are all assigned to
			// child categories is a heading plus the "View all" link to the archive
			// that lists them, not an empty KB. An unscoped browse renders each child
			// as its own section, so a parent with no direct documents is still skipped.
			$subtree_only = empty( $direct ) && ! empty( $deep ) && '' !== $atts['category'];

			if ( empty( $direct ) && ! $subtree_only ) {
				continue; // F28-05: nothing visible here, so no heading and no nav entry.
			}

			$shown = array_slice( $direct, 0, $initial_show );
			$total = max( count( $direct ), count( $deep ) );

			$plans[] = array(
				'category' => $category,
				'shown'    => $shown,
				'total'    => $total,
				'url'      => $total > count( $shown ) ? $this->get_kb_view_all_url( $category, $type_slug ) : '',
			);
			foreach ( $shown as $post_id ) {
				$render_ids[] = $post_id;
			}
		}

		$uncategorised_ids = $show_uncategorised ? $this->filter_kb_visible_ids( $buckets['uncategorised'], $visible ) : array();
		foreach ( $uncategorised_ids as $post_id ) {
			$render_ids[] = $post_id;
		}
		$render_ids = array_values( array_unique( $render_ids, SORT_NUMERIC ) );

		// Post objects are never cached (CARE-POINT — only the ID map is); fetch
		// them fresh, in ONE bounded query, every request — and only the ones
		// this page prints.
		$post_map = $this->get_kb_posts_by_id( $render_ids );

		// PERF-F7: prewarm exactly ONCE for the whole page, not once per section,
		// and only for the printed cards (PERF-F3).
		if ( is_user_logged_in() && ! empty( $render_ids ) ) {
			Acknowledgements::instance()->prewarm_user_acknowledgements(
				get_current_user_id(),
				$render_ids
			);
		}

		// F-S47-07 — element ids name this render, not the data: the same category
		// in a second KB (or one rendered twice) would repeat an id (WCAG 4.1.1),
		// and a term slugged "uncategorised" would share the catch-all's. The
		// `-cat-` / `-uncategorised` infixes keep the two sets apart for any slug.
		$kb_id = wp_unique_id( 'dpma-kb-' );

		$uncategorised_html = $show_uncategorised
			? $this->render_kb_bucket_section(
				$kb_id . '-uncategorised',
				__( 'Uncategorised', 'dantian-policy-management' ),
				'',
				$this->map_kb_bucket_posts( $uncategorised_ids, $post_map )
			)
			: '';

		// A11Y-03 — build the nav from the OUTPUT set, not the input set.
		//
		// The filter nav used to be rendered from $categories (every term)
		// while the sections were rendered from $buckets['by_term'], where
		// render_kb_bucket_section() returns '' for an empty bucket. Because
		// visibility gating is per-document, a category can be non-empty as a
		// term and still produce no section — so the nav emitted anchors to
		// ids that were never in the DOM. Runtime-confirmed on /policy-library/:
		// 13 filter links against 4 matching ids when authenticated (9 dead),
		// and 13 against 0 anonymously — a 13-item nav followed by nothing.
		//
		// Activating a dead anchor moves no focus and announces nothing, so a
		// keyboard or screen-reader user cannot tell whether the control
		// failed or the category is empty. WCAG 2.4.1. It is equally a
		// functional defect, not only an a11y one.
		//
		// Rendering sections into a buffer first and collecting what actually
		// produced output makes the nav unable to reference a missing target
		// BY CONSTRUCTION. It also fixes the count gate below, which counted
		// terms rather than rendered sections and so could render a
		// single-item (or zero-item) filter nav.
		$sections_html      = '';
		$rendered_sections  = array();

		foreach ( $plans as $plan ) {
			$category      = $plan['category'];
			$section_posts = $this->map_kb_bucket_posts( $plan['shown'], $post_map );
			$section_id    = $kb_id . '-cat-' . $category->slug;
			$section_html  = $this->render_kb_bucket_section( $section_id, $category->name, $category->description, $section_posts, $plan['total'], $plan['url'] );

			if ( '' === $section_html ) {
				continue;
			}

			$sections_html      .= $section_html;
			$rendered_sections[] = array(
				'id'   => $section_id,
				'name' => $category->name,
			);
		}

		// F28-02 — the empty state is decided on the OUTPUT, like the nav above. It
		// used to test the input set (`$categories`, every populated term), and a
		// term is populated whatever its documents' visibility, so a logged-out
		// visitor to an all-internal library, or any guest while guests are
		// hidden from documents, got an empty `<div class="dpma-kb">` and no
		// message. F11: a logged-out visitor may simply be gated out of everything,
		// so they are told to sign in; a logged-in visitor with nothing visible
		// keeps the neutral message (naming that hidden documents exist would
		// disclose restricted content to someone already denied access).
		if ( '' === $sections_html && '' === $uncategorised_html ) {
			if ( ! is_user_logged_in() ) {
				return $this->render_login_gate( __( 'Please log in to view documents available to you.', 'dantian-policy-management' ) );
			}

			return '<p class="dpma-no-results">' . esc_html__( 'No documents found.', 'dantian-policy-management' ) . '</p>';
		}

		ob_start();
		?>
		<div class="dpma-kb">
			<?php if ( ! empty( $buckets['truncated'] ) ) : ?>
				<?php // F-S52-02 — the walk stopped at its ceiling, so some documents are not listed. Say so, rather than showing a shorter KB as the whole library. ?>
				<p class="dpma-shortcode-hint">
					<?php
					printf(
						/* translators: %s: number of documents the knowledge base lists. */
						esc_html__( 'Only the first %s documents are listed here.', 'dantian-policy-management' ),
						esc_html( number_format_i18n( Document_List_Ceiling::read( self::KB_BUCKET_MAX ) ) )
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( $show_filter && count( $rendered_sections ) > 1 ) : ?>
				<nav class="dpma-kb-filter" aria-label="<?php esc_attr_e( 'Browse by category', 'dantian-policy-management' ); ?>">
					<ul class="dpma-kb-filter__list" role="list">
						<?php foreach ( $rendered_sections as $section ) : ?>
							<li class="dpma-kb-filter__item">
								<a href="<?php echo esc_url( '#' . $section['id'] ); ?>" class="dpma-kb-filter__link">
									<?php echo esc_html( $section['name'] ); ?>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				</nav>
			<?php endif; ?>
			<?php
			echo wp_kses_post( $sections_html );
			echo wp_kses_post( $uncategorised_html );
			?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Keep the IDs the visitor may see, in their original (title ASC) order.
	 *
	 * @param int[]           $ids     Candidate IDs.
	 * @param array<int,true> $visible Visible IDs, as keys.
	 * @return int[]
	 */
	private function filter_kb_visible_ids( array $ids, array $visible ): array {
		$out = array();
		foreach ( $ids as $id ) {
			if ( isset( $visible[ (int) $id ] ) ) {
				$out[] = (int) $id;
			}
		}
		return $out;
	}

	/**
	 * The "View all" target for a KB section: the category's term archive,
	 * narrowed to the shortcode's document type when one is set.
	 *
	 * @param object $category  Document category term.
	 * @param string $type_slug Sanitised document_type slug, or ''.
	 * @return string URL, or '' when the term link cannot be resolved.
	 */
	private function get_kb_view_all_url( $category, string $type_slug ): string {
		// F2-15 — get_term_link() returns WP_Error for a term or taxonomy that
		// cannot be resolved; no URL means no link, never a fatal.
		$link = get_term_link( $category );
		if ( is_wp_error( $link ) || ! is_string( $link ) || '' === $link ) {
			return '';
		}

		if ( '' === $type_slug ) {
			return $link;
		}

		$taxonomy = get_taxonomy( Content_Keys::document_type() );
		if ( is_object( $taxonomy ) && is_string( $taxonomy->query_var ) && '' !== $taxonomy->query_var ) {
			return add_query_arg( $taxonomy->query_var, $type_slug, $link );
		}

		return $link;
	}

	/**
	 * Fetch (or return from cache) the bucketed candidate-ID map for the KB
	 * view: document_category term_id => ordered (title ASC) candidate post
	 * IDs, plus an 'uncategorised' bucket for documents carrying no category
	 * term at all.
	 *
	 * PERF-F2 root cause: render_kb() used to run one `new \WP_Query` PER
	 * category section (query count linear in taxonomy cardinality). This
	 * runs ONE SQL-visibility-filtered query for the whole KB (`fields => ids`)
	 * and buckets in PHP from the object term cache: one
	 * update_object_term_cache() call primes every taxonomy relationship of the
	 * result set, and the bucketing then reads it with get_object_term_cache()
	 * (get_the_terms() only if a post's entry was not primed). That is a cache
	 * read, not a query. `update_post_term_cache` would not do it, because
	 * WP_Query skips cache priming for an IDs-only query.
	 *
	 * SECURITY (binding CARE-POINT): only the candidate ID map is cached —
	 * never a visibility outcome and never a post object. The map is built
	 * from the SQL pre-filter (`dpma_apply_visibility`) and is cached per
	 * Visibility::listing_identity() accordingly, but that is a performance pre-filter only;
	 * every caller MUST still run Visibility::user_can_view() per post, per
	 * request, before rendering — see render_kb_bucket_section(), which does
	 * so unconditionally regardless of whether this map came from cache.
	 *
	 * PERF-F5: `no_found_rows => true` — nothing here reads found_posts or
	 * paginates.
	 *
	 * Cache invalidation reuses Shortcodes_Hub_Trait::get_hub_cache_version()
	 * rather than adding a second version counter/hook: a document save or
	 * trash already bumps it (invalidate_caches_after_insert() and
	 * invalidate_hub_count_cache(), wired to wp_after_insert_post/trashed_post in
	 * class-shortcodes.php), so this map is
	 * invalidated through that existing hook with no extra wiring.
	 *
	 * PERF-F3: `by_term_deep` maps each category to its documents AND its
	 * descendants' (ancestor-expanded), for the view-all count. A cached map
	 * without it is a miss, so entries from before it existed are rebuilt.
	 *
	 * F-S52-02: the walk is bounded by Document_List_Ceiling::read( KB_BUCKET_MAX ):
	 * the PERF-F3 default of 2000 when no one hooked `dpma_document_list_max`, the hooked
	 * value otherwise, and no bound at all for a hooked 0. It asks for one more document
	 * than the bound, so `truncated` is exact rather than a guess at "exactly full". A
	 * cached map without `truncated` is a miss, so entries from before it are rebuilt.
	 *
	 * @param string $category_tax Document category taxonomy slug.
	 * @param string $type_slug    Optional document_type slug filter.
	 * @return array{by_term: array<int, int[]>, by_term_deep: array<int, int[]>, uncategorised: int[], truncated: bool}
	 */
	private function get_kb_document_buckets( string $category_tax, string $type_slug ): array {
		// F-S36-01 — the map is the output of the SQL visibility pre-filter
		// (dpma_apply_visibility → add_visibility_where()), which reads every
		// role the user holds, whether they are logged in at all, the audience
		// bypass and edit_posts. The cache is keyed on that same identity
		// (Visibility::listing_identity(), shared with the visible-ID cache),
		// not on the role set alone: a logged-in user with no role used to
		// write their map under the guest key, and a per-user bypass holder
		// theirs under their peers'.
		$identity = Visibility::instance()->listing_identity();
		// PF-F39-5 — the key is FIXED per (type, role set); the hub cache version
		// travels inside the value. A key that embedded the version left one more
		// non-autoloaded wp_options row per (version x type x role set) on every
		// bump, and on a host with no persistent object cache nothing ever deleted
		// them. Now a version mismatch is a miss and the same row is rewritten in
		// place.
		// F-S47-06 — the type segment is a digest of the slug, not sanitize_key() of
		// it: that is lossy (non-ASCII slugs strip to the same ASCII, so two types
		// shared one map) and unbounded (a long slug pushed the name past the
		// 172-character transient ceiling, where it is silently never stored).
		// 'all' is the no-filter segment; a digest is 32 hex characters, so no slug
		// can spell it. The segments are 'all' or 32 characters and the identity is
		// 'guest' or 32, so the name is at most 16 + 32 + 1 + 32 = 81 characters.
		$cache_key = sprintf(
			'dpma_kb_buckets_%s_%s',
			'' !== $type_slug ? md5( $type_slug ) : 'all',
			$identity
		);
		$version   = self::get_hub_cache_version();

		$cached = get_transient( $cache_key );
		if (
			is_array( $cached )
			&& isset( $cached['v'], $cached['b']['by_term'], $cached['b']['by_term_deep'], $cached['b']['uncategorised'], $cached['b']['truncated'] )
			&& (int) $cached['v'] === $version
		) {
			return $cached['b'];
		}

		$document_cpt = Content_Keys::document();

		// F-3 / F-S52-02: a defensive ceiling (the result set is already SQL-visibility-filtered
		// to the current user, so it only bounds the pathological large-install case). 0 is
		// the hooked "no limit"; -1 is safe unbounded here because the query returns IDs only.
		$bound = Document_List_Ceiling::read( self::KB_BUCKET_MAX );

		$args = array(
			'post_type'              => $document_cpt,
			'post_status'            => 'publish',
			'posts_per_page'         => $bound > 0 ? $bound + 1 : -1,
			'dpma_apply_visibility'  => true, // S3-1: SQL visibility filter (role-scoped pre-filter; per-post user_can_view() still runs at render time).
			'orderby'                => 'title',
			'order'                  => 'ASC',
			'no_found_rows'          => true, // PERF-F5: nothing here reads found_posts / paginates.
			// PF-F39-4 — the map below needs each document's ID and category terms,
			// nothing else. IDs only: no post rows and no meta rows loaded for up to
			// 2,000 documents (the terms are primed in one query below).
			// get_kb_posts_by_id() stays the single place a post is hydrated.
			'fields'                 => 'ids',
			'update_post_meta_cache' => false,
		);

		if ( '' !== $type_slug ) {
			$args = Query_Args::with_tax_query(
				$args,
				array(
					array(
						'taxonomy' => Content_Keys::document_type(),
						'field'    => 'slug',
						'terms'    => $type_slug,
					),
				)
			);
		}

		$query    = new \WP_Query( $args );
		$post_ids = array_map( 'intval', (array) $query->posts );

		// The extra row is the proof there are more documents than the bound allows.
		$truncated = $bound > 0 && count( $post_ids ) > $bound;
		if ( $truncated ) {
			$post_ids = array_slice( $post_ids, 0, $bound );
		}

		// One query for every category (and other taxonomy) relationship of the set,
		// so the reads below are cache hits. update_post_term_cache would not do it:
		// WP_Query skips all cache priming for a `fields => ids` query.
		if ( ! empty( $post_ids ) ) {
			update_object_term_cache( $post_ids, $document_cpt );
		}

		$buckets              = $this->bucket_kb_document_ids( $post_ids, $category_tax );
		$buckets['truncated'] = $truncated;

		set_transient(
			$cache_key,
			array(
				'v' => $version,
				'b' => $buckets,
			),
			5 * MINUTE_IN_SECONDS
		);

		return $buckets;
	}

	/**
	 * Bucket document IDs by category term, direct and ancestor-expanded.
	 *
	 * Reads the primed relationship cache directly. get_the_terms() would call
	 * get_post() first — a full-row query per document here, since only IDs were
	 * fetched — before it reached the same cache.
	 *
	 * @param int[]  $post_ids     Document IDs, title ASC.
	 * @param string $category_tax Document category taxonomy slug.
	 * @return array{by_term: array<int, int[]>, by_term_deep: array<int, int[]>, uncategorised: int[]}
	 */
	private function bucket_kb_document_ids( array $post_ids, string $category_tax ): array {
		$by_term       = array();
		$by_term_deep  = array();
		$uncategorised = array();
		$ancestors     = array(); // term_id => int[] — memoised per build.

		foreach ( $post_ids as $post_id ) {
			$terms = get_object_term_cache( $post_id, $category_tax );
			if ( false === $terms ) {
				$terms = get_the_terms( $post_id, $category_tax );
			}
			if ( ! is_array( $terms ) || empty( $terms ) ) {
				$uncategorised[] = $post_id;
				continue;
			}

			$expanded = array();
			foreach ( $terms as $term ) {
				$term_id               = (int) $term->term_id;
				$by_term[ $term_id ][] = $post_id;
				$expanded[ $term_id ]  = true;

				if ( ! isset( $ancestors[ $term_id ] ) ) {
					$ancestors[ $term_id ] = array_map( 'intval', (array) get_ancestors( $term_id, $category_tax, 'taxonomy' ) );
				}
				foreach ( $ancestors[ $term_id ] as $ancestor_id ) {
					$expanded[ $ancestor_id ] = true;
				}
			}

			// A set, so a document is listed once per term however it got there.
			foreach ( array_keys( $expanded ) as $term_id ) {
				$by_term_deep[ $term_id ][] = $post_id;
			}
		}

		return array(
			'by_term'       => $by_term,
			'by_term_deep'  => $by_term_deep,
			'uncategorised' => $uncategorised,
		);
	}

	/**
	 * Fetch full post objects for a set of candidate IDs in ONE bounded query.
	 *
	 * Post objects are never cached (CARE-POINT — only get_kb_document_buckets()'s
	 * ID map is), so this runs fresh every request; it stays a single query
	 * regardless of taxonomy cardinality because $ids is already bounded by
	 * the same ceiling used to build the bucket map (Document_List_Ceiling::read()).
	 *
	 * @param int[] $ids Candidate post IDs.
	 * @return array<int,\WP_Post> Post objects keyed by post ID.
	 */
	private function get_kb_posts_by_id( array $ids ): array {
		if ( empty( $ids ) ) {
			return array();
		}

		$document_cpt = Content_Keys::document();

		$posts = get_posts(
			array(
				'post_type'      => $document_cpt,
				'suppress_filters' => false, // Reader-facing: run the SQL visibility gate on the hydrated KB posts.
				'dpma_apply_visibility' => true, // In every context, as get_kb_document_buckets() does.
				'post_status'    => 'publish',
				'post__in'       => $ids,
				'posts_per_page' => count( $ids ),
				'no_found_rows'  => true,
			)
		);

		$map = array();
		foreach ( $posts as $post ) {
			$map[ (int) $post->ID ] = $post;
		}
		return $map;
	}

	/**
	 * Re-order a bucket's candidate ID list (already title-ASC from
	 * get_kb_document_buckets()) into WP_Post objects via the fetched ID map,
	 * dropping any ID that didn't come back (e.g. status changed since the
	 * bucket map was cached).
	 *
	 * @param int[]               $ids      Candidate post IDs for this bucket.
	 * @param array<int,\WP_Post> $post_map Post objects keyed by post ID (see get_kb_posts_by_id()).
	 * @return \WP_Post[]
	 */
	private function map_kb_bucket_posts( array $ids, array $post_map ): array {
		$posts = array();
		foreach ( $ids as $id ) {
			if ( isset( $post_map[ $id ] ) ) {
				$posts[] = $post_map[ $id ];
			}
		}
		return $posts;
	}

	/**
	 * Render one KB section (a document_category term, or the synthetic
	 * "Uncategorised" bucket) from its candidate post objects.
	 *
	 * SECURITY (binding CARE-POINT): re-runs Visibility::user_can_view() per
	 * post, per request — unconditionally, regardless of whether $candidates
	 * came from the cached bucket map or a fresh one. Visibility is never
	 * itself cached across users.
	 *
	 * The section (heading + list) renders only when at least one candidate is
	 * VISIBLE to this visitor. The SQL pre-filter can be wider than
	 * user_can_view() (an extension may tighten the latter), so a bucket with
	 * candidates and no visible document would otherwise print its category name
	 * and description above an empty list, and the filter nav would link to it
	 * (F28-05). Visibility is therefore resolved first, and a bucket with nothing
	 * visible returns '' like an empty one.
	 *
	 * PERF-F3: $candidates are the cards to print (at most `initial_show` for a
	 * category section). When $view_all_url is set the section ends with a
	 * "View all N documents in {title}" link; with `initial_show` 0 that link is
	 * the section's only content.
	 *
	 * @param string     $section_id   DOM id for the section heading.
	 * @param string     $title        Section heading text (already translated where applicable).
	 * @param string     $description  Optional term description (category sections only).
	 * @param \WP_Post[] $candidates   Candidate post objects to print, title-ASC ordered.
	 * @param int        $total        Documents the view-all target lists (N).
	 * @param string     $view_all_url View-all target, or '' for no link.
	 * @return string
	 */
	private function render_kb_bucket_section( string $section_id, string $title, string $description, array $candidates, int $total = 0, string $view_all_url = '' ): string {
		if ( empty( $candidates ) && '' === $view_all_url ) {
			return '';
		}

		$visibility = Visibility::instance();

		$visible = array();
		foreach ( $candidates as $document ) {
			if ( $visibility->user_can_view( $document->ID ) ) {
				$visible[] = $document;
			}
		}

		if ( empty( $visible ) && '' === $view_all_url ) {
			return '';
		}

		ob_start();
		?>
		<section class="dpma-category-section" aria-labelledby="<?php echo esc_attr( $section_id ); ?>">
			<h2 id="<?php echo esc_attr( $section_id ); ?>" class="dpma-category-title">
				<?php echo esc_html( $title ); ?>
				<?php if ( $description ) : ?>
					<span class="dpma-category-description"><?php echo esc_html( $description ); ?></span>
				<?php endif; ?>
			</h2>
			<?php if ( ! empty( $visible ) ) : ?>
				<ul class="dpma-document-list" role="list">
					<?php foreach ( $visible as $document ) : ?>
						<li class="dpma-document-item">
							<?php echo wp_kses_post( $this->render_document_card( $document ) ); ?>
						</li>
					<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php if ( '' !== $view_all_url ) : ?>
				<p class="dpma-kb-view-all">
					<a href="<?php echo esc_url( $view_all_url ); ?>">
						<?php
						echo esc_html(
							sprintf(
								/* translators: 1: number of documents, 2: category name */
								_n( 'View all %1$s document in %2$s', 'View all %1$s documents in %2$s', $total, 'dantian-policy-management' ),
								number_format_i18n( $total ),
								$title
							)
						);
						?>
					</a>
				</p>
			<?php endif; ?>
		</section>
		<?php
		return ob_get_clean();
	}



	/**
	 * Render document card
	 *
	 * @param \WP_Post $post Post object.
	 * @return string
	 */
	private function render_document_card( \WP_Post $post ): string {
		$type_tax   = Content_Keys::document_type();
		$type_terms = get_the_terms( $post->ID, $type_tax );
		$type_name  = ! is_wp_error( $type_terms ) && ! empty( $type_terms ) ? $type_terms[0]->name : '';

		$version      = Meta_Fields::current_version( $post->ID );
		$ack_required = get_post_meta( $post->ID, 'dpma_ack_required', true );

		$needs_ack = false;
		if ( $ack_required && is_user_logged_in() ) {
			$acknowledgements = Acknowledgements::instance();
			$user_id          = get_current_user_id();
			if ( $acknowledgements->user_must_acknowledge( $post->ID, $user_id ) ) {
				$needs_ack = ! $acknowledgements->has_valid_acknowledgement( $post->ID, $user_id );
			}
		}

		ob_start();
		?>
		<article class="dpma-document-card <?php echo esc_attr( $needs_ack ? 'dpma-needs-ack' : '' ); ?>">
			<a href="<?php echo esc_url( get_permalink( $post->ID ) ); ?>" class="dpma-document-link">
				<header class="dpma-document-header">
					<?php if ( $type_name ) : ?>
						<span class="dpma-document-type dpma-badge"><?php echo esc_html( $type_name ); ?></span>
					<?php endif; ?>
					<h2 class="dpma-document-title"><?php echo esc_html( $post->post_title ); ?></h2>
				</header>
				<?php if ( $post->post_excerpt && Content_Gate::may_render_body( $post ) ) : ?>
					<p class="dpma-document-excerpt"><?php echo esc_html( $post->post_excerpt ); ?></p>
				<?php endif; ?>
				<footer class="dpma-document-footer">
					<span class="dpma-document-version">
						<?php
						/* translators: %s: document version number */
						echo esc_html( sprintf( __( 'v%s', 'dantian-policy-management' ), $version ) );
						?>
					</span>
					<span class="dpma-document-date">
						<?php echo esc_html( get_the_modified_date( '', $post->ID ) ); ?>
					</span>
					<?php if ( $needs_ack ) : ?>
						<span class="dpma-ack-badge" aria-label="<?php esc_attr_e( 'Acknowledgement required', 'dantian-policy-management' ); ?>">
							<?php esc_html_e( 'Action Required', 'dantian-policy-management' ); ?>
						</span>
					<?php endif; ?>
				</footer>
			</a>
		</article>
		<?php
		return ob_get_clean();
	}
}
