<?php
/**
 * Shortcodes — Documentation portal
 *
 * Renders [dpma_docs] as both a portal landing page and, via a WordPress
 * rewrite rule, individual document views at clean URLs.
 *
 * URL structure (no query string visible to visitors):
 *   /guides/            → portal landing (document index)
 *   /guides/doc-slug/   → portal document view (embedded content)
 *
 * WordPress internally maps /guides/doc-slug/ to:
 *   ?page_id=<portal_page_id>&dpma_doc=doc-slug
 *
 * The rewrite rule is registered on every `init` (cheap — add_rewrite_rule()
 * only changes the in-memory rule set for that request; the rules reach the
 * database only when flush_rewrite_rules() runs). Rules are flushed whenever
 * a portal page is created or its slug changes.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

trait Shortcodes_Docsite_Trait {

	/**
	 * Query argument that carries the reader's chosen docs-portal section.
	 */
	private const PORTAL_FACET_QUERY_ARG = 'dpma_section';

	/**
	 * Option key: maps portal tag slug → ['page_id' => int].
	 * Written by register_portal_page_map(); read by register_portal_rewrite_rules()
	 * and portal_doc_url().
	 */
	private const PORTAL_PAGE_MAP_OPTION = 'dpma_portal_page_map';

	/**
	 * Option key: boolean flag requesting a rewrite-rules flush on the next init.
	 * Set whenever the page map changes; cleared immediately after flushing.
	 */
	private const PORTAL_REWRITE_FLUSH_OPTION = 'dpma_rewrite_flush_needed';

	/**
	 * Option key: throttle timestamp for the G-1 self-heal flush path — bounds
	 * how often maybe_flush_portal_rewrite_rules() re-flushes when the expected
	 * rules still don't appear after a flush (e.g. permalinks set to Plain, so
	 * WordPress stores no rewrite_rules at all). Mirrors dpma_cron_bootstrapped
	 * (see Cron::maybe_schedule_once()).
	 */
	private const PORTAL_REWRITE_SELFHEAL_THROTTLE_OPTION = 'dpma_rewrite_selfheal_throttle';

	/**
	 * Transient TTL for portal document lists (12 hours).
	 */
	private const PORTAL_CACHE_TTL = 43200;

	/**
	 * F2-21 — ceiling on documents in one portal.
	 *
	 * 500 is the value the 2026-06-13 unbounded-query policy assigns to the
	 * "naturally small governed-document universe", and the same ceiling the
	 * acknowledgement surfaces already use.
	 *
	 * Unlike the audience ceiling (DECISIONS 2026-08-15), capping here is safe:
	 * a document past the ceiling is missing from a NAVIGATION listing, not
	 * from anyone's compliance obligation. It remains reachable by its own URL
	 * (render_portal_document_view() looks a slug up past the ceiling through
	 * portal_document_by_slug(), so it opens in the portal, with no prev/next),
	 * by search, and by the hub. Nothing goes unacknowledged because a portal
	 * page did not list it.
	 */
	private const PORTAL_MAX_DOCUMENTS = 500;

	/**
	 * Object-cache group for the portal's navigation projection (PF-F38-1).
	 */
	private const PORTAL_NAV_CACHE_GROUP = 'dpma_portal';

	/**
	 * Ordered facet tag slugs from the current shortcode's `facet=` attribute.
	 *
	 * Empty when no facet bar is configured (the portal then behaves exactly as
	 * before — single flat category nav, no bar). Set per-request in render_docs().
	 *
	 * @var string[]
	 */
	private array $portal_facets = array();

	/**
	 * The resolved active facet slug for the current request, or '' for none.
	 *
	 * Drives apply_facet_scope() so every renderer (landing, sidebar, prev/next)
	 * shows only the active facet's documents.
	 *
	 * @var string
	 */
	private string $portal_active_facet = '';

	/**
	 * Document count per configured facet for the current request (slug → int).
	 *
	 * Used to auto-hide empty facets in the bar and to default the active facet
	 * to the first non-empty one. Computed once from the raw membership set.
	 *
	 * @var array<string,int>
	 */
	private array $portal_facet_counts = array();

	/**
	 * Per-request memo of document_tag slugs by post ID, so the facet loops
	 * don't recompute a document's tags once per configured facet.
	 *
	 * @var array<int,string[]>
	 */
	private array $doc_facet_slugs_memo = array();

	/**
	 * Display names of the configured facets, by document_tag slug (F-S57-04).
	 *
	 * Filled from the term objects doc_facet_slugs() already holds, so the facet bar
	 * prints its labels with no term lookup of its own. Same lifetime as
	 * $doc_facet_slugs_memo (per request): a name is viewer-neutral, and a label that
	 * outlived its slug memo would send the bar back to the database.
	 *
	 * @var array<string,string>
	 */
	private array $portal_facet_labels = array();

	/**
	 * Per-request memo of the by-slug fallback lookup (portal_document_by_slug()), keyed
	 * by viewer and slug. The browser tab title and the render entry's facet
	 * pre-resolution both resolve the same slug before the view does, so a document
	 * past PORTAL_MAX_DOCUMENTS costs one query per request, not three. A miss is
	 * memoised too (null), so an unknown slug is not re-queried.
	 *
	 * @var array<string,\WP_Post|null>
	 */
	private array $portal_slug_lookup_memo = array();

	/**
	 * The navigation projections built this request, by document ID.
	 *
	 * The facet and type helpers hand get_the_terms() the projection object
	 * rather than a bare ID: get_the_terms() calls get_post() first, and for an ID
	 * whose post is not in the post cache that is one query per document.
	 *
	 * @var array<int,\WP_Post>
	 */
	private array $portal_doc_objects = array();

	/**
	 * Category taxonomies whose terms (and their term meta) were bulk-loaded
	 * this render. Keyed by taxonomy slug.
	 *
	 * @var array<string,bool>
	 */
	private array $portal_category_terms_primed = array();

	/**
	 * Each document's term_order-sorted category terms, by taxonomy then document
	 * ID, so the traversal sort, the landing tiles and the sidebar share one
	 * lookup instead of repeating it per renderer. It lives for the request, not
	 * the render: the document-title hook fills it one stage before the render,
	 * and two portals on one page share it. Its rows are term data by document
	 * ID, the same for every viewer, and a failed lookup is never stored.
	 *
	 * @var array<string,array<int,\WP_Term[]>>
	 */
	private array $portal_doc_categories_memo = array();

	/**
	 * The permalink of each portal page built this render, by page ID.
	 *
	 * Core's permalink builder runs the page-URI walk and the page_link filter chain on
	 * every call, and a portal prints a link per document from sidebar and tile loops. The
	 * permalink is viewer-neutral, so one value per page serves the whole render. It is
	 * keyed on the page ID, so a map entry repointed mid-request cannot serve the
	 * previous page's URL, and cleared at the start of each portal render.
	 *
	 * @var array<int,string|false>
	 */
	private array $portal_page_permalink_memo = array();

	/**
	 * Each portal's base for document links, resolved once per render (F-S57-02).
	 *
	 * Reading the page map and the permalink mode per link costs an option read and an
	 * unserialise of the whole map each time, and a portal prints a link per document.
	 * Both are viewer-neutral per-portal constants, so one entry per tag slug serves the
	 * render: the page URL, and whether the site uses plain permalinks. A tag with no
	 * map entry memoises null. Keyed on the tag slug so a request rendering two portals
	 * cannot cross them over; cleared at the start of each portal render and whenever
	 * this trait writes the map.
	 *
	 * @var array<string,array{page_url:string,plain:bool}|null>
	 */
	private array $portal_base_memo = array();

	/**
	 * Whether the current request's `?dpma_section=` value named a facet that could
	 * NOT be resolved (unknown slug, or a configured facet with nothing
	 * currently visible). resolve_landing_active_facet() falls back to the
	 * default facet in this case; this flag lets render_portal_landing() say
	 * so instead of silently swapping in different content with no
	 * explanation (R11).
	 *
	 * @var bool
	 */
	private bool $portal_facet_request_unresolved = false;

	// =========================================================================
	// Faceting helpers (facet="Y,Z" — generic tag-driven top-level sections)
	// =========================================================================

	/**
	 * Parse a `facet="Y,Z"` attribute into an ordered, de-duplicated slug list.
	 *
	 * @param string $raw Raw attribute value.
	 * @return string[] Ordered facet slugs (empties removed, order preserved).
	 */
	private function parse_facets( string $raw ): array {
		$slugs = array();
		foreach ( explode( ',', $raw ) as $part ) {
			$slug = sanitize_title( trim( $part ) );
			if ( '' !== $slug && ! in_array( $slug, $slugs, true ) ) {
				$slugs[] = $slug;
			}
		}
		return $slugs;
	}

	/**
	 * Make sure every facet in the list has a display name.
	 *
	 * A facet with a count was seen on a document, so doc_facet_slugs() recorded its
	 * name when the counts were computed and this does nothing. It only queries for a bar
	 * rendered before the counts: ONE batched get_terms() for the names still missing,
	 * never one lookup per facet. A slug with no term is labelled with the slug itself.
	 *
	 * @param string[] $facets Facet slugs about to be printed.
	 * @return void
	 */
	private function ensure_portal_facet_labels( array $facets ): void {
		$missing = array_values( array_diff( $facets, array_keys( $this->portal_facet_labels ) ) );
		if ( empty( $missing ) ) {
			return;
		}

		$terms = get_terms(
			array(
				'taxonomy'               => Content_Keys::document_tag(),
				'slug'                   => $missing,
				'hide_empty'             => false,
				'update_term_meta_cache' => false,
			)
		);

		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$this->portal_facet_labels[ (string) $term->slug ] = (string) $term->name;
		}
		foreach ( $missing as $facet ) {
			$this->portal_facet_labels[ $facet ] ??= $facet;
		}
	}

	/**
	 * Does a document carry the given facet (document_tag) slug?
	 *
	 * @param int    $post_id    Document ID.
	 * @param string $facet_slug Facet tag slug.
	 * @return bool
	 */
	private function doc_has_facet( int $post_id, string $facet_slug ): bool {
		return in_array( $facet_slug, $this->doc_facet_slugs( $post_id ), true );
	}

	/**
	 * Facet (document_tag) slugs for a document, read through the object-term
	 * cache (get_the_terms) and memoised per request. get_portal_documents_raw()
	 * already primes that cache for the whole set (hydrate_portal_documents()
	 * calls update_object_term_cache()), so these are cache hits — and the term
	 * read is handed the projection object, so it needs no get_post() either. The old
	 * wp_get_post_terms() here bypassed the cache and ran one query per
	 * (doc x facet) across compute_facet_counts/apply_facet_scope/
	 * get_portal_general_docs (OOS-perf-001).
	 *
	 * @param int $post_id Document ID.
	 * @return string[] Tag slugs (empty when none / on error).
	 */
	private function doc_facet_slugs( int $post_id ): array {
		if ( isset( $this->doc_facet_slugs_memo[ $post_id ] ) ) {
			return $this->doc_facet_slugs_memo[ $post_id ];
		}
		$tag_tax = Content_Keys::document_tag();
		$terms   = get_the_terms( $this->portal_doc_objects[ $post_id ] ?? $post_id, $tag_tax );
		$slugs   = is_array( $terms ) ? wp_list_pluck( $terms, 'slug' ) : array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			// The term objects carry their names: keep the configured facets' for the facet bar.
			if ( in_array( $term->slug, $this->portal_facets, true ) ) {
				$this->portal_facet_labels[ $term->slug ] = (string) $term->name;
			}
		}
		$this->doc_facet_slugs_memo[ $post_id ] = $slugs;
		return $slugs;
	}

	/**
	 * Is a document "General" — carrying none of the configured facet tags?
	 *
	 * @param int $post_id Document post ID.
	 * @return bool
	 */
	private function doc_is_general( int $post_id ): bool {
		foreach ( $this->portal_facets as $facet ) {
			if ( $this->doc_has_facet( $post_id, $facet ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Count documents carrying each configured facet tag.
	 *
	 * @param \WP_Post[] $docs Raw membership document set.
	 * @return array<string,int> facet slug → document count.
	 */
	private function compute_facet_counts( array $docs ): array {
		$counts = array_fill_keys( $this->portal_facets, 0 );
		foreach ( $docs as $doc ) {
			foreach ( $this->portal_facets as $facet ) {
				if ( $this->doc_has_facet( (int) $doc->ID, $facet ) ) {
					++$counts[ $facet ];
				}
			}
		}
		return $counts;
	}

	/**
	 * The first configured facet that has at least one document, or ''.
	 *
	 * @return string
	 */
	private function first_nonempty_facet(): string {
		foreach ( $this->portal_facets as $facet ) {
			if ( ( $this->portal_facet_counts[ $facet ] ?? 0 ) > 0 ) {
				return $facet;
			}
		}
		return '';
	}

	/**
	 * The facet slug named by the request's `?dpma_section=` parameter, or ''.
	 *
	 * Sanitised but NOT validated against the configured facets — callers
	 * decide whether it names a usable section.
	 *
	 * @return string
	 */
	private function requested_facet(): string {
		return Request::public_slug( self::PORTAL_FACET_QUERY_ARG );
	}

	/**
	 * Resolve the active facet for the landing page.
	 *
	 * Honours `?dpma_section=` when it names a configured, non-empty facet; otherwise
	 * falls back to the first non-empty facet.
	 *
	 * @return string
	 */
	private function resolve_landing_active_facet(): string {
		$requested = $this->requested_facet();
		if (
			'' !== $requested
			&& in_array( $requested, $this->portal_facets, true )
			&& ( $this->portal_facet_counts[ $requested ] ?? 0 ) > 0
		) {
			return $requested;
		}

		// A `?dpma_section=` value was supplied but didn't resolve to a visible
		// section (unknown slug, stale/removed facet, or nothing currently
		// visible under it) — flag it so the landing page can say so instead
		// of silently substituting a different section (R11).
		$this->portal_facet_request_unresolved = ( '' !== $requested );

		return $this->first_nonempty_facet();
	}

	/**
	 * Resolve the active facet for a single document view.
	 *
	 * The reader's chosen section (`?dpma_section=`) wins when it is configured and the
	 * document can be read under it: either the document carries that facet, or
	 * it is a "General" document (no configured facet tag) which is reachable
	 * from every section. Otherwise — no `?dpma_section=`, an unknown or stale slug, or
	 * a document that lacks the requested facet (a document opened under a
	 * section it does not belong to) — falls back to facet_for_doc().
	 *
	 * @param \WP_Post $doc Target document.
	 * @return string
	 */
	private function resolve_document_active_facet( \WP_Post $doc ): string {
		$requested = $this->requested_facet();

		if ( '' !== $requested && in_array( $requested, $this->portal_facets, true ) ) {
			$post_id = (int) $doc->ID;

			if ( $this->doc_has_facet( $post_id, $requested ) ) {
				return $requested;
			}

			if ( $this->doc_is_general( $post_id ) && ( $this->portal_facet_counts[ $requested ] ?? 0 ) > 0 ) {
				return $requested;
			}
		}

		return $this->facet_for_doc( $doc );
	}

	/**
	 * Fallback active facet for a single document view.
	 *
	 * Uses the first configured facet the document carries; for a "General"
	 * document (no facet tag) falls back to the first non-empty facet so the
	 * sidebar and bar stay coherent. This is the DEFAULT resolution — the
	 * reader's own `?dpma_section=` choice is applied first by
	 * resolve_document_active_facet().
	 *
	 * @param \WP_Post $doc Target document.
	 * @return string
	 */
	private function facet_for_doc( \WP_Post $doc ): string {
		foreach ( $this->portal_facets as $facet ) {
			if ( $this->doc_has_facet( (int) $doc->ID, $facet ) ) {
				return $facet;
			}
		}
		return $this->first_nonempty_facet();
	}

	/**
	 * Narrow a document set to the active facet.
	 *
	 * Returns the set unchanged when no facet is configured/active (backward
	 * compatible). When a facet is active, returns only documents carrying that
	 * facet tag — which excludes "General" (no-facet) docs by design; those are
	 * rendered in their own lead section.
	 *
	 * @param \WP_Post[] $docs Raw membership set (already visibility/type filtered + sorted).
	 * @return \WP_Post[]
	 */
	private function apply_facet_scope( array $docs ): array {
		if ( empty( $this->portal_facets ) || '' === $this->portal_active_facet ) {
			return $docs;
		}
		$facet = $this->portal_active_facet;
		return array_values(
			array_filter(
				$docs,
				function ( \WP_Post $doc ) use ( $facet ): bool {
					return $this->doc_has_facet( (int) $doc->ID, $facet );
				}
			)
		);
	}

	/**
	 * The "General" documents — carry the membership tag but none of the
	 * configured facet tags. Always surfaced in a lead section so they are never
	 * orphaned. Empty when no facets are configured.
	 *
	 * @param \WP_Post[] $docs Raw membership set.
	 * @return \WP_Post[]
	 */
	private function get_portal_general_docs( array $docs ): array {
		if ( empty( $this->portal_facets ) ) {
			return array();
		}
		return array_values(
			array_filter(
				$docs,
				function ( \WP_Post $doc ): bool {
					return $this->doc_is_general( (int) $doc->ID );
				}
			)
		);
	}

	/**
	 * Print the facet bar — a server-rendered filtered-link bar (NOT a tablist).
	 *
	 * Each non-empty configured facet is a link with `?dpma_section={facet}`; the active
	 * facet is marked `aria-current="page"`. Empty facets are omitted. Prints nothing
	 * when fewer than two facets would show.
	 *
	 * Every variable is escaped as it is printed, so the bar prints into the caller's
	 * open buffer rather than returning a string for a second kses pass (O-3, F-S57-03).
	 *
	 * On the landing (`$doc_id` = 0) every link targets the portal landing. On a
	 * document view (`$doc_id` > 0) a facet the document carries switches the
	 * SAME document in place (so the reader keeps their place when moving between
	 * sections); a facet the document lacks links to that facet's landing,
	 * since the document is not part of that section.
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @param int    $doc_id   Document being viewed (0 on the landing).
	 * @return void
	 */
	private function output_portal_facet_bar( string $tag_slug, int $doc_id = 0 ): void {
		if ( empty( $this->portal_facets ) ) {
			return;
		}

		$base = $this->get_portal_page_url( $tag_slug );
		if ( '' === $base ) {
			return;
		}

		// Clean document URL WITHOUT the active-facet param: each link below sets
		// its own explicit `dpma_section` value (including the default facet, which must
		// override an inherited non-default one).
		$doc_url = ( $doc_id > 0 ) ? $this->portal_doc_url_raw( $doc_id, $tag_slug ) : '';

		$shown = array();
		foreach ( $this->portal_facets as $facet ) {
			if ( ( $this->portal_facet_counts[ $facet ] ?? 0 ) >= 1 ) { // Auto-hide empty facets.
				$shown[] = $facet;
			}
		}
		$this->ensure_portal_facet_labels( $shown );

		$visible = array();
		foreach ( $shown as $facet ) {
			$visible[ $facet ] = $this->portal_facet_labels[ $facet ] ?? $facet;
		}

		// Nothing to switch between → no bar.
		if ( count( $visible ) < 2 ) {
			return;
		}

		?>
		<nav class="dpma-portal-facets" aria-label="<?php esc_attr_e( 'Documentation sections', 'dantian-policy-management' ); ?>">
			<ul class="dpma-portal-facets__list">
				<?php foreach ( $visible as $facet => $label ) : ?>
					<?php
					$is_active = ( $facet === $this->portal_active_facet );
					// F2-13 — build raw, escape once at the echo below. esc_url()
					// is NOT idempotent: on a URL that already carries a query
					// string (a site on Plain permalinks, or any page URL with an
					// existing parameter) the first pass encodes & to &#038; and a
					// second pass re-encodes the & inside that entity, producing a
					// link that drops the `dpma_section` parameter entirely.
					$target = ( '' !== $doc_url && $this->doc_has_facet( $doc_id, $facet ) ) ? $doc_url : $base;
					$href   = add_query_arg( self::PORTAL_FACET_QUERY_ARG, $facet, $target );
					?>
					<li class="dpma-portal-facets__item">
						<a
							class="dpma-portal-facets__link<?php echo esc_attr( $is_active ? ' is-active' : '' ); ?>"
							href="<?php echo esc_url( $href ); ?>"
							<?php if ( $is_active ) : ?>
								aria-current="page"
							<?php endif; ?>
						><?php echo esc_html( $label ); ?></a>
					</li>
				<?php endforeach; ?>
			</ul>
		</nav>
		<?php
	}

	/**
	 * Render the "General" lead section (shared, tier-agnostic docs).
	 *
	 * Rendered above the facet-scoped content on the landing and sidebar so
	 * orphan/shared documents are always reachable. Prints nothing when empty.
	 *
	 * Prints into the caller's buffer, escaping every variable at its own echo, so the
	 * caller does not run the finished markup through kses again.
	 *
	 * @param \WP_Post[] $general_docs General documents.
	 * @param string     $tag_slug     Portal tag slug.
	 * @return void
	 */
	private function output_portal_general_section( array $general_docs, string $tag_slug ): void {
		if ( empty( $general_docs ) ) {
			return;
		}

		?>
		<section class="dpma-portal-general" aria-label="<?php esc_attr_e( 'General documentation', 'dantian-policy-management' ); ?>">
			<h2 class="dpma-portal-general__title"><?php esc_html_e( 'General', 'dantian-policy-management' ); ?></h2>
			<ul class="dpma-portal-general__list">
				<?php foreach ( $general_docs as $doc ) : ?>
					<li class="dpma-portal-general__item">
						<a class="dpma-portal-general__link" href="<?php echo esc_url( $this->portal_doc_url( (int) $doc->ID, $tag_slug ) ); ?>">
							<?php echo esc_html( $doc->post_title ); ?>
						</a>
					</li>
				<?php endforeach; ?>
			</ul>
		</section>
		<?php
	}

	// =========================================================================
	// Shortcode entry point
	// =========================================================================

	/**
	 * Render [dpma_docs] shortcode.
	 *
	 * On the portal landing page (/guides/): renders the document index.
	 * On a portal document URL (/guides/doc-slug/): renders the document content
	 * in a 3-column portal layout. WordPress routes the document URL to this same
	 * page via a custom rewrite rule, with `dpma_doc` set to the doc slug.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_docs( array $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'tag'         => '',
				'facet'       => '',
				'show_search' => 'true',
				'title'       => '',
			),
			$atts,
			'dpma_docs'
		);

		$tag_slug = sanitize_title( trim( (string) $atts['tag'] ) );

		if ( '' === $tag_slug ) {
			if ( ! current_user_can( 'edit_pages' ) ) {
				return '';
			}
			return '<p class="dpma-shortcode-hint">' . esc_html__( 'Documentation portal requires a tag attribute. Example: [dpma_docs tag="my-product"]', 'dantian-policy-management' ) . '</p>';
		}

		// Optional faceting: facet="Y,Z" adds a generic, tag-driven top-level
		// section bar. Empty = today's flat behaviour (no bar).
		$this->portal_facets                   = $this->parse_facets( (string) $atts['facet'] );
		$this->portal_active_facet             = '';
		$this->portal_facet_counts             = array();
		$this->portal_facet_request_unresolved = false;
		$this->portal_category_terms_primed    = array();
		$this->portal_page_permalink_memo      = array();
		$this->portal_base_memo                = array();

		// Backfill this portal page into the persistent map when it has no entry
		// yet. The save/transition hooks own the map; see backfill_portal_page_map()
		// for why a render may only fill a gap, never repoint an entry.
		$this->backfill_portal_page_map( $tag_slug );

		// The portal search is driven by the entry module; queue style + module here so
		// a render outside post_content is not a dead search box (XD-php-039).
		Plugin::enqueue_frontend_entry();
		// The document feedback widget's styles. The portal sheet declares them as a
		// dependency, so they print first in the head; this enqueue is the fallback for a
		// do_shortcode() call the head scan cannot see. The portal's spacing overrides
		// win by specificity (.dpma-document-grid--portal .dpma-document-feedback), not
		// by source order.
		wp_enqueue_style( 'dpma-frontend-feedback' );
		wp_enqueue_style( 'dpma-frontend-docsite' );

		// Route: if dpma_doc query var is set, render the specific document.
		$doc_slug = $this->requested_doc_slug();

		// Resolve the active facet up-front so every renderer scopes to it.
		if ( ! empty( $this->portal_facets ) ) {
			$raw                       = $this->get_portal_documents_raw( $tag_slug );
			$this->portal_facet_counts = $this->compute_facet_counts( $raw );

			if ( '' !== $doc_slug ) {
				// Through the by-slug lookup, so a document past the navigation cap
				// resolves its own facet rather than the first non-empty one.
				$target                    = $this->portal_document_by_slug( $tag_slug, $doc_slug );
				$this->portal_active_facet = $target ? $this->resolve_document_active_facet( $target ) : $this->first_nonempty_facet();
			} else {
				$this->portal_active_facet = $this->resolve_landing_active_facet();
			}
		}

		if ( '' !== $doc_slug ) {
			return $this->render_portal_document_view( $tag_slug, $doc_slug );
		}

		return $this->render_portal_landing( $tag_slug, $atts );
	}

	// =========================================================================
	// Portal landing page (document index)
	// =========================================================================

	/**
	 * Render the portal landing page — document index with categorised nav.
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @param array  $atts     Shortcode attributes.
	 * @return string
	 */
	private function render_portal_landing( string $tag_slug, array $atts ): string {
		$docs      = $this->get_portal_documents( $tag_slug ); // Active-facet scoped.
		$general   = $this->get_portal_general_docs( $this->get_portal_documents_raw( $tag_slug ) );
		$show_srch = 'false' !== strtolower( (string) $atts['show_search'] );

		ob_start();
		?>
		<div class="dpma-portal-landing">
			<?php if ( '' !== $atts['title'] ) : ?>
				<h1 class="dpma-portal-landing__title"><?php echo esc_html( $atts['title'] ); ?></h1>
			<?php endif; ?>

			<?php if ( $this->portal_facet_request_unresolved ) : ?>
				<p class="dpma-shortcode-hint"><?php esc_html_e( 'The documentation section you linked to is no longer available. Showing the default section instead.', 'dantian-policy-management' ); ?></p>
			<?php endif; ?>

			<?php if ( $show_srch ) : ?>
				<?php $this->output_portal_search_box( $tag_slug ); ?>
			<?php endif; ?>

			<?php $this->output_portal_facet_bar( $tag_slug ); ?>

			<?php $this->output_portal_general_section( $general, $tag_slug ); ?>

			<?php if ( empty( $docs ) && empty( $general ) ) : ?>
				<?php if ( ! is_user_logged_in() ) : ?>
					<?php
					/**
					 * F11: this list is visibility-filtered upstream
					 * (filter_portal_docs_by_visibility()) so an empty result can
					 * mean "nothing exists" or "you're not signed in to see it".
					 * A logged-out visitor gets a sign-in prompt instead of a
					 * false "empty library" claim; a logged-in visitor with
					 * nothing visible keeps the neutral message below — naming
					 * that hidden documents exist would disclose restricted
					 * content to someone already denied access.
					 */
					echo wp_kses( $this->render_login_gate( __( 'Please log in to view documents available to you.', 'dantian-policy-management' ) ), dpma_kses_allowed() );
					?>
				<?php else : ?>
					<p class="dpma-portal-landing__empty"><?php esc_html_e( 'No documents found.', 'dantian-policy-management' ); ?></p>
					<?php echo wp_kses( $this->portal_empty_state_hint( $tag_slug ), dpma_kses_allowed() ); ?>
				<?php endif; ?>
			<?php elseif ( ! empty( $docs ) ) : ?>
				<?php $this->output_portal_category_cards( $docs, $tag_slug ); ?>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Explain an empty Docs Portal to people who can fix it.
	 *
	 * Cold-start causes are usually configuration, not content: only some
	 * document types are enabled for the hub, or nothing carries the tag.
	 * Editors get that explanation; everyone else gets '' so the neutral
	 * "No documents found." discloses nothing about restricted content.
	 *
	 * @param string $tag_slug Portal tag slug the page filters on.
	 * @return string Escaped hint markup, or '' for non-editors.
	 */
	private function portal_empty_state_hint( string $tag_slug ): string {
		// Same capability as the missing-tag editor hint in render_docs().
		if ( ! current_user_can( 'edit_pages' ) ) {
			return '';
		}

		// Same rule the portal query applies — never re-implemented here. F-S51-02: null
		// (no type filter applies) and an empty array (every type switched off) both read
		// "none enabled" in this hint; only the second one empties the portal.
		$slugs = $this->get_docs_enabled_type_slugs() ?? array();
		$names = array();

		if ( ! empty( $slugs ) ) {
			$terms = get_terms(
				array(
					'taxonomy'   => Content_Keys::document_type(),
					'slug'       => $slugs,
					'hide_empty' => false,
					'number'     => 100,
				)
			);

			if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					$names[] = (string) $term->name;
				}
			}
		}

		$types = empty( $names )
			/* translators: the word shown after "Enabled types:" when no document type is enabled for the Docs Portal. */
			? _x( 'none', 'no document types are enabled for the Docs Portal', 'dantian-policy-management' )
			: wp_sprintf_l( '%l', $names );

		$message = sprintf(
			/* translators: 1: tag slug, 2: comma-separated list of document type names (or "none"). */
			__( 'No documents tagged "%1$s" are in a document type enabled for the Docs Portal. Enabled types: %2$s.', 'dantian-policy-management' ),
			$tag_slug,
			$types
		);

		// The hint is for editors (edit_pages), but the settings screen needs
		// dpma_manage_settings — only link it to someone who can open it.
		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			return '<p class="dpma-shortcode-hint">' . esc_html( $message ) . ' '
				. esc_html__( 'Ask a site administrator to enable this type for the Docs Portal.', 'dantian-policy-management' ) . '</p>';
		}

		// Lands on the Document Types panel, not the top of the Content tab. The fragment
		// must match the panel id in trait-settings-document-types.php (guarded by a test).
		$settings_url = add_query_arg(
			array(
				'page' => 'dpma-settings',
				'tab'  => 'content',
			),
			admin_url( 'admin.php' )
		) . '#dpma-tab-panel-document_types';

		return '<p class="dpma-shortcode-hint">' . esc_html( $message ) . ' <a href="' . esc_url( $settings_url ) . '">'
			. esc_html__( 'Choose which types show in the Docs Portal', 'dantian-policy-management' ) . '</a></p>';
	}

	/**
	 * Walk up the category tree to find the root ancestor (parent = 0).
	 *
	 * @param \WP_Term $term     Starting term.
	 * @param string   $taxonomy Taxonomy slug.
	 * @return \WP_Term Root ancestor term.
	 */
	private function get_root_term( \WP_Term $term, string $taxonomy ): \WP_Term {
		if ( 0 === (int) $term->parent ) {
			return $term;
		}

		$parent = get_term( $term->parent, $taxonomy );

		if ( ! $parent || is_wp_error( $parent ) ) {
			return $term;
		}

		return $this->get_root_term( $parent, $taxonomy );
	}

	/**
	 * Find the ancestor of $term that is a direct child of $parent_id.
	 *
	 * Used to group docs at "one level below" a shared root so the landing page
	 * shows the first meaningful branching point rather than a single root tile.
	 *
	 * Example: Chronic Disease Guides → Administration → Guides (root, id=$parent_id)
	 * Returns: Administration (direct child of Guides).
	 *
	 * @param \WP_Term $term      Starting term (doc's primary category).
	 * @param int      $parent_id Term ID of the ancestor to use as the "ceiling".
	 * @param string   $taxonomy  Taxonomy slug.
	 * @return \WP_Term The direct child of $parent_id in $term's ancestor chain,
	 *                  or $term itself if it is already that direct child.
	 */
	private function get_child_of( \WP_Term $term, int $parent_id, string $taxonomy ): \WP_Term {
		// Already a direct child of the target parent.
		if ( (int) $term->parent === $parent_id ) {
			return $term;
		}

		// Walk ancestors from closest to furthest.
		$ancestors = get_ancestors( $term->term_id, $taxonomy, 'taxonomy' );
		$prev      = $term;

		foreach ( $ancestors as $anc_id ) {
			$anc = get_term( $anc_id, $taxonomy );
			if ( ! $anc || is_wp_error( $anc ) ) {
				continue;
			}
			if ( (int) $anc->term_id === $parent_id ) {
				// $prev is the direct child of $parent_id in this ancestor chain.
				return $prev;
			}
			$prev = $anc;
		}

		return $term;
	}

	/**
	 * Batch-fetch category terms (term_order sorted) for a set of documents.
	 *
	 * Replaces N per-document wp_get_post_terms() calls — each a fresh,
	 * uncached query because term_order sorting is a distinct cache key from
	 * the default-order object term cache primed elsewhere — with a single
	 * wp_get_object_terms() query covering the whole render (PERF-N2). The
	 * global ORDER BY term_order sort is still correct per-document: relative
	 * order among any one document's own rows is unaffected by other
	 * documents' rows being interleaved in the same result set.
	 *
	 * @param int[]  $doc_ids Document post IDs.
	 * @param string $cat_tax Category taxonomy slug.
	 * @return array<int, \WP_Term[]> Map of doc_id → WP_Term[], term_order ASC.
	 */
	private function get_portal_doc_categories_map( array $doc_ids, string $cat_tax ): array {
		$map = array_fill_keys( $doc_ids, array() );

		if ( empty( $doc_ids ) ) {
			return $map;
		}

		// The sort, the landing tiles and the sidebar all ask for (subsets of) the
		// same documents in one render. Query only those not already looked up
		// (PF-F38-2); a document with no categories is remembered as such too.
		$known   = $this->portal_doc_categories_memo[ $cat_tax ] ?? array();
		$missing = array_values( array_diff( $doc_ids, array_keys( $known ) ) );

		if ( ! empty( $missing ) ) {
			$rows = wp_get_object_terms(
				$missing,
				$cat_tax,
				array(
					'orderby' => 'term_order',
					'order'   => 'ASC',
					'fields'  => 'all_with_object_id',
				)
			);

			// A failed lookup is not remembered, so a later renderer retries it.
			if ( ! is_wp_error( $rows ) ) {
				$fresh = array_fill_keys( $missing, array() );

				foreach ( (array) $rows as $row ) {
					// wp_get_object_terms() with 'all_with_object_id' adds a runtime object_id
					// property that WP_Term does not declare; read it via get_object_vars() so
					// static analysis stays clean without a suppression.
					$row_vars = get_object_vars( $row );
					$obj_id   = isset( $row_vars['object_id'] ) ? (int) $row_vars['object_id'] : 0;

					$fresh[ $obj_id ][] = $row;
				}

				$known = $known + $fresh;
				$this->portal_doc_categories_memo[ $cat_tax ] = $known;
			}
		}

		foreach ( $doc_ids as $doc_id ) {
			$map[ $doc_id ] = $known[ $doc_id ] ?? array();
		}

		return $map;
	}

	/**
	 * Bulk-load the category taxonomy's terms and their term meta, once per render.
	 *
	 * The traversal sort, the landing tiles and the sidebar all walk ancestor
	 * chains (get_ancestors() / get_term() per ancestor) and compare terms by their
	 * `dpma_portal_order` meta (get_term_meta() per comparison). Without this each
	 * of those is a query of its own: only the terms a document is ASSIGNED to
	 * arrive with the document query, never their ancestors, and term meta is not
	 * loaded with them at all. One get_terms() call primes every term object and
	 * the whole taxonomy's term meta in two queries, so all of those reads become
	 * cache hits (PF-F38-2). A governed-document category tree is naturally small.
	 *
	 * @param string $cat_tax Category taxonomy slug.
	 * @return void
	 */
	private function prime_portal_category_terms( string $cat_tax ): void {
		if ( isset( $this->portal_category_terms_primed[ $cat_tax ] ) ) {
			return;
		}

		$this->portal_category_terms_primed[ $cat_tax ] = true;

		// The return value is deliberately unused: the call is made for the cache
		// priming it performs (term objects + term meta).
		get_terms(
			array(
				'taxonomy'               => $cat_tax,
				'hide_empty'             => false,
				'update_term_meta_cache' => true,
			)
		);
	}

	/**
	 * Render the portal landing page as category tiles.
	 *
	 * When docs span multiple root (parent=0) categories, each root gets a tile.
	 * When all docs share one root, tiles are shown for the root's direct children
	 * (the first meaningful divergence point) so visitors see several sections
	 * rather than one single tile.
	 *
	 * Each tile links to the first document in that category's subtree via a
	 * "Start reading →" link. Tiles are sorted by dpma_portal_order then name.
	 *
	 * Prints into the caller's buffer, escaping every variable at its own echo, so the
	 * caller does not run the finished markup through kses again.
	 *
	 * @param \WP_Post[] $docs     All portal documents (visibility + type filtered).
	 * @param string     $tag_slug Portal tag slug.
	 * @return void
	 */
	private function output_portal_category_cards( array $docs, string $tag_slug ): void {
		$cat_tax = Content_Keys::document_category();

		// Pass 1: find primary category + root ancestor for each doc.
		$primary_cats  = array(); // term_id → WP_Term
		$roots         = array(); // root_id  → WP_Term
		$doc_primary   = array(); // doc_id   → primary WP_Term
		$uncategorised = array();

		// Batch-fetch every doc's category terms (term_order sorted) in one query
		// instead of one wp_get_post_terms() call per document (PERF-N2), and load
		// the ancestor terms + order meta they lead to in bulk (PF-F38-2).
		$this->prime_portal_category_terms( $cat_tax );
		$terms_map = $this->get_portal_doc_categories_map( wp_list_pluck( $docs, 'ID' ), $cat_tax );

		foreach ( $docs as $doc ) {
			$terms = $terms_map[ $doc->ID ] ?? array();

			if ( empty( $terms ) ) {
				$uncategorised[] = $doc;
				continue;
			}

			$primary = $terms[0];
			$root    = $this->get_root_term( $primary, $cat_tax );

			$primary_cats[ $primary->term_id ] = $primary;
			$roots[ $root->term_id ]           = $root;
			$doc_primary[ $doc->ID ]           = $primary;
		}

		// Determine display level:
		// • Multiple roots → use roots as tile groupings.
		// • Single root    → use the root's direct children so visitors see
		// individual sections, not one big tile.
		$display_groups = array(); // Keyed by display term ID; each entry holds the term and its documents.

		if ( count( $roots ) > 1 ) {
			// Group by root.
			foreach ( $docs as $doc ) {
				if ( ! isset( $doc_primary[ $doc->ID ] ) ) {
					continue;
				}
				$root = $this->get_root_term( $doc_primary[ $doc->ID ], $cat_tax );
				if ( ! isset( $display_groups[ $root->term_id ] ) ) {
					$display_groups[ $root->term_id ] = array(
						'term' => $root,
						'docs' => array(),
					);
				}
				$display_groups[ $root->term_id ]['docs'][] = $doc;
			}
		} else {
			// Single root — group by the root's direct children.
			$single_root    = reset( $roots );
			$single_root_id = $single_root ? (int) $single_root->term_id : 0;

			foreach ( $docs as $doc ) {
				if ( ! isset( $doc_primary[ $doc->ID ] ) ) {
					continue;
				}

				$primary = $doc_primary[ $doc->ID ];

				// If the primary category IS the root itself, keep it at root level.
				if ( (int) $primary->term_id === $single_root_id ) {
					$display_term = $primary;
				} else {
					$display_term = $this->get_child_of( $primary, $single_root_id, $cat_tax );
				}

				if ( ! isset( $display_groups[ $display_term->term_id ] ) ) {
					$display_groups[ $display_term->term_id ] = array(
						'term' => $display_term,
						'docs' => array(),
					);
				}
				$display_groups[ $display_term->term_id ]['docs'][] = $doc;
			}
		}

		// Sort display groups by dpma_portal_order then alphabetically.
		uasort(
			$display_groups,
			function ( array $a, array $b ): int {
				$order_a = (int) get_term_meta( $a['term']->term_id, 'dpma_portal_order', true );
				$order_b = (int) get_term_meta( $b['term']->term_id, 'dpma_portal_order', true );

				if ( $order_a !== $order_b ) {
					return $order_a <=> $order_b;
				}

				return strcmp( $a['term']->name, $b['term']->name );
			}
		);

		// Re-alias for the template loop.
		$root_groups = $display_groups;

		?>
		<div class="dpma-portal-categories">
			<?php foreach ( $root_groups as $group ) : ?>
				<?php
				$term     = $group['term'];
				$group_docs = $group['docs'];
				$count    = count( $group_docs );
				$first    = $group_docs[0] ?? null;
				$card_url = $first ? $this->portal_doc_url( $first->ID, $tag_slug ) : '';
				?>
				<div class="dpma-portal-category-card">
					<h2 class="dpma-portal-category-card__title">
						<?php if ( $card_url ) : ?>
							<a href="<?php echo esc_url( $card_url ); ?>"><?php echo esc_html( $term->name ); ?></a>
						<?php else : ?>
							<?php echo esc_html( $term->name ); ?>
						<?php endif; ?>
					</h2>

					<?php if ( ! empty( $term->description ) ) : ?>
						<p class="dpma-portal-category-card__desc"><?php echo esc_html( $term->description ); ?></p>
					<?php endif; ?>

					<p class="dpma-portal-category-card__count">
						<?php
						printf(
							/* translators: %d: number of documents */
							esc_html( _n( '%d article', '%d articles', $count, 'dantian-policy-management' ) ),
							(int) $count
						);
						?>
					</p>

					<?php if ( $card_url ) : ?>
						<a href="<?php echo esc_url( $card_url ); ?>" class="dpma-portal-category-card__cta">
							<?php esc_html_e( 'Start reading', 'dantian-policy-management' ); ?> <span aria-hidden="true">&rarr;</span>
						</a>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>

			<?php if ( ! empty( $uncategorised ) ) : ?>
				<?php
				$first_unc    = $uncategorised[0];
				$unc_card_url = $this->portal_doc_url( $first_unc->ID, $tag_slug );
				$unc_count    = count( $uncategorised );
				?>
				<div class="dpma-portal-category-card">
					<h2 class="dpma-portal-category-card__title">
						<a href="<?php echo esc_url( $unc_card_url ); ?>"><?php esc_html_e( 'General', 'dantian-policy-management' ); ?></a>
					</h2>
					<p class="dpma-portal-category-card__count">
						<?php
						printf(
							/* translators: %d: number of documents */
							esc_html( _n( '%d article', '%d articles', $unc_count, 'dantian-policy-management' ) ),
							(int) $unc_count
						);
						?>
					</p>
					<a href="<?php echo esc_url( $unc_card_url ); ?>" class="dpma-portal-category-card__cta">
						<?php esc_html_e( 'Start reading', 'dantian-policy-management' ); ?> <span aria-hidden="true">&rarr;</span>
					</a>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	// =========================================================================
	// Portal document view (3-column layout)
	// =========================================================================

	/**
	 * Resolve a portal document by its slug.
	 *
	 * Scans the (visibility- and type-filtered) navigation set first. That set is
	 * capped at PORTAL_MAX_DOCUMENTS, and membership of a NAVIGATION listing is not
	 * reachability: search results and the JS portal-URL derivation link to
	 * `<portal>/<slug>/` for any document, so a miss falls back to one bounded
	 * lookup by slug (F-S46-01). It must hold the same rules as the set: the
	 * document carries the portal tag, its type is enabled for the Document Hub,
	 * and the current viewer may see it. A document found that way is not in the
	 * navigation set, so the view shows no prev/next for it.
	 *
	 * F-S66-01 — this opens one document; it is not a listing. A guest under OBS-1
	 * has an empty navigation set and a listing gate that matches nothing, so for
	 * that viewer the lookup leaves the SQL gate and user_can_view() below decides,
	 * as it does on the document's own URL: the setting hides lists, not access.
	 *
	 * The browser tab title and the render entry's facet pre-resolution resolve the
	 * document through here too, so each tells a past-the-cap document apart from the
	 * page; the fallback query runs once per request and viewer (OOS-PHP-39).
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @param string $doc_slug Document post_name (slug).
	 * @return \WP_Post|null The document, or null when it is not a viewable portal document.
	 */
	private function portal_document_by_slug( string $tag_slug, string $doc_slug ): ?\WP_Post {
		foreach ( $this->get_portal_documents_raw( $tag_slug ) as $doc ) {
			if ( $doc->post_name === $doc_slug ) {
				return $doc;
			}
		}

		if ( '' === $doc_slug ) {
			return null;
		}

		// One row by slug, on a miss only. The portal tag is checked on the loaded row
		// (has_term() reads the term cache the query primed) rather than joined in SQL,
		// so no tax_query is needed for a single-row lookup.
		// The SQL visibility filter is viewer-dependent, so the memo is keyed by viewer too.
		$memo_key = get_current_user_id() . '|' . $doc_slug;
		if ( ! array_key_exists( $memo_key, $this->portal_slug_lookup_memo ) ) {
			$listing_gate = ! Visibility::instance()->guests_see_no_documents();

			$query = new \WP_Query(
				array(
					'post_type'             => Content_Keys::document(),
					'post_status'           => 'publish',
					'name'                  => $doc_slug,
					'posts_per_page'        => 1,
					'no_found_rows'         => true,
					'suppress_filters'      => false,
					'dpma_apply_visibility' => $listing_gate, // S3-1: SQL visibility filter.
				)
			);

			$this->portal_slug_lookup_memo[ $memo_key ] = $query->posts[0] ?? null;
		}

		$post = $this->portal_slug_lookup_memo[ $memo_key ];
		if ( ! $post instanceof \WP_Post || ! has_term( $tag_slug, Content_Keys::document_tag(), $post ) ) {
			return null;
		}

		// The same type rule the navigation set applies, and the same viewer gate.
		if ( array() === $this->filter_portal_docs_by_type( array( $post ) ) ) {
			return null;
		}
		if ( ! Visibility::instance()->user_can_view( $post->ID ) ) {
			return null;
		}

		return $post;
	}

	/**
	 * Render a specific document within the portal layout.
	 *
	 * Triggered when ?dpma_doc=<slug> is present — i.e., the visitor arrived
	 * via a clean URL like /guides/installation-guide/.
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @param string $doc_slug Document post_name (slug).
	 * @return string
	 */
	private function render_portal_document_view( string $tag_slug, string $doc_slug ): string {
		// Look the target up in the FULL (raw) set so General/no-facet docs open too, and
		// past the navigation ceiling by slug (F-S46-01).
		$target = $this->portal_document_by_slug( $tag_slug, $doc_slug );

		if ( ! $target ) {
			return '<p class="dpma-error">' . esc_html__( 'Document not found.', 'dantian-policy-management' ) . '</p>';
		}

		// F27-01 / F27-03 — the body comes from the shared content gate: core's
		// password form for a locked password-protected document (so the TOC
		// below finds no headings), the filtered body otherwise, with the post
		// context set for content filters and a guard against a body that embeds
		// this portal again.
		//
		// F-S35-02 — the body is printed under the FAQ answer embed contract: an
		// iframe from an allowlisted host (YouTube, Vimeo, ...) survives, any other
		// is removed, and the echo below escapes with the matching allowlist. The
		// password prompt keeps the plugin's frontend allowlist, which carries the
		// <form> and <input> the bare post ruleset strips.
		$post_obj     = get_post( $target->ID );
		$content      = $post_obj instanceof \WP_Post ? Content_Gate::body_html_for_display( $post_obj ) : '';
		$body_allowed = $post_obj instanceof \WP_Post ? Content_Gate::body_allowed_html( $post_obj ) : dpma_kses_allowed();

		// F-S51-01 — a locked password-protected document shows core's password form
		// and nothing derived from the withheld body: no reading time (counted from the
		// raw text), version, owner, dates or view count, and no feedback widget. This is
		// the AI-H3 rule the single template applies (password_gate_applies()). The portal
		// has no preview-token path, so post_password_required() is the whole predicate.
		// The title and the prev/next links stay, as in core.
		$locked = $post_obj instanceof \WP_Post && post_password_required( $post_obj );

		$prev_next = $this->get_portal_prev_next( $tag_slug, $target->ID );
		// Build the TOC and inject matching ids onto the body headings in a
		// single pass so the "On this page" anchors always resolve (F-1).
		$portal_toc = $this->build_portal_toc( $content );
		$content    = $portal_toc['content'];
		$headings   = $portal_toc['headings'];

		// The "On this page" TOC is an Interactivity API store (dpma/toc):
		// scroll-spy active-link highlighting, smooth scroll, and the mobile
		// toggle bind here. Enqueue the store module and bootstrap its namespace
		// so the runtime defers hydration until the store registers — mirroring
		// the single-document template path (class-document-template.php). Without
		// this the portal TOC degrades to plain anchors with no active state.
		// Its pre-paint marker (dpma-toc-js-marker, F-S3-01) is not enqueued
		// here: this runs after wp_head, and the marker must print in <head> to
		// collapse the narrow list from the first frame. The [dpma_docs] pass in
		// Plugin::enqueue_frontend_assets() enqueues it.
		if ( ! empty( $headings ) ) {
			Plugin::enqueue_module( 'dpma-toc' );
			if ( function_exists( 'wp_interactivity_state' ) ) {
				wp_interactivity_state( 'dpma/toc', array() );
			}
		}

		ob_start();
		?>
		<a href="#dpma-document-content" class="dpma-skip-link screen-reader-text">
			<?php esc_html_e( 'Skip to document content', 'dantian-policy-management' ); ?>
		</a>

		<?php $this->output_portal_facet_bar( $tag_slug, (int) $target->ID ); ?>

		<div class="dpma-document dpma-document-grid dpma-document-grid--portal">

			<aside class="dpma-portal-nav-sidebar" aria-label="<?php esc_attr_e( 'Documentation navigation', 'dantian-policy-management' ); ?>">
				<?php $this->output_portal_search_box( $tag_slug ); ?>
				<?php $this->output_portal_sidebar( $tag_slug, $target->ID ); ?>
			</aside>

			<?php
			/*
			 * The TOC aside sits BEFORE the article in source order. On a wide grid it is
			 * pinned to the third column (frontend-docsite.css), so the layout is unchanged;
			 * when the grid narrows it collapses to an "On this page" disclosure above the
			 * article, and reading and focus order then match what is drawn (WCAG 1.3.2 / 2.4.3).
			 */
			?>
			<?php if ( ! empty( $headings ) ) : ?>
				<aside class="dpma-document-toc-sidebar" aria-label="<?php esc_attr_e( 'Table of contents', 'dantian-policy-management' ); ?>">
					<?php Document_Template::render_toc_chrome( $headings ); ?>
				</aside>
			<?php endif; ?>

			<div class="dpma-document-content" id="dpma-document-content">
				<header class="dpma-document-header dpma-document-header--portal">
					<h1 class="dpma-document-title"><?php echo esc_html( $target->post_title ); ?></h1>
					<?php
					// Render the portal's meta fields (reading time, last updated, etc.),
					// controlled by the "Docs Portal ([dpma_docs])" column of the meta-field grid.
					$portal_fields = $locked ? array() : Document_Template::get_instance()->get_fields_for_context( 'document_hub' );
					if ( ! empty( $portal_fields ) ) {
						echo wp_kses( Document_Template::get_instance()->render_compact_meta( $target->ID, $portal_fields ), dpma_kses_allowed() );
					}
					?>
				</header>

				<div class="dpma-document-body">
					<?php echo wp_kses( $content, $body_allowed ); ?>
				</div>

				<?php $this->render_portal_prev_next_links( $prev_next, $tag_slug ); ?>

				<?php if ( ! $locked ) : ?>
					<?php echo wp_kses( FAQ_Feedback::render_buttons( $target->ID, true ), dpma_kses_allowed() ); ?>
				<?php endif; ?>
			</div>
		</div>
		<?php
		return ob_get_clean();
	}

	// =========================================================================
	// Portal sidebar nav
	// =========================================================================

	/**
	 * Print the portal navigation sidebar into the caller's buffer.
	 *
	 * Escaping happens at each echo, so the portal views do not run the finished
	 * markup through kses again.
	 *
	 * @param string $tag_slug       Portal tag slug.
	 * @param int    $active_post_id Currently-viewing post ID (0 on landing).
	 * @return void
	 */
	private function output_portal_sidebar( string $tag_slug, int $active_post_id = 0 ): void {
		$docs = $this->get_portal_documents( $tag_slug );

		// Shared (no-facet) docs render as a lead block above the facet nav so
		// they stay reachable from every facet's document view.
		$general_docs = $this->get_portal_general_docs( $this->get_portal_documents_raw( $tag_slug ) );

		if ( empty( $docs ) ) {
			// Still surface the shared docs even if the active facet has none.
			$this->output_portal_general_section( $general_docs, $tag_slug );
			return;
		}

		// "All docs" returns to the landing of the section the reader is in.
		$portal_url    = $this->with_active_facet( $this->get_portal_page_url( $tag_slug ) );
		$cat_tax       = Content_Keys::document_category();
		$uncategorised = array();

		// Map: term_id → WP_Term (all categories touched by these docs, plus ancestors).
		$all_terms = array();
		// Map: term_id → WP_Post[] (docs whose primary category is this term).
		$docs_by_cat = array();

		// Batch-fetch every doc's category terms (term_order sorted) in one query
		// instead of one wp_get_post_terms() call per document (PERF-N2), and load
		// the ancestor terms + order meta they lead to in bulk (PF-F38-2).
		$this->prime_portal_category_terms( $cat_tax );
		$terms_map = $this->get_portal_doc_categories_map( wp_list_pluck( $docs, 'ID' ), $cat_tax );

		foreach ( $docs as $doc ) {
			$terms = $terms_map[ $doc->ID ] ?? array();

			if ( empty( $terms ) ) {
				$uncategorised[] = $doc;
				continue;
			}

			// Use the first assigned term as the doc's primary category.
			$primary                       = $terms[0];
			$all_terms[ $primary->term_id ] = $primary;
			$docs_by_cat[ $primary->term_id ][] = $doc;

			// Load ancestors so the tree can be built from root level down.
			if ( $primary->parent > 0 ) {
				$ancestors = get_ancestors( $primary->term_id, $cat_tax, 'taxonomy' );
				foreach ( $ancestors as $ancestor_id ) {
					if ( ! isset( $all_terms[ $ancestor_id ] ) ) {
						$ancestor = get_term( $ancestor_id, $cat_tax );
						if ( $ancestor && ! is_wp_error( $ancestor ) ) {
							$all_terms[ $ancestor_id ] = $ancestor;
						}
					}
				}
			}
		}

		// Build parent → children term_id map.
		$children = array();
		foreach ( $all_terms as $tid => $term ) {
			$parent_id                = (int) $term->parent;
			$children[ $parent_id ][] = $tid;
		}

		// Root term_ids (parent = 0, in our set).
		$root_ids = isset( $children[0] ) ? $children[0] : array();

		// Sort helper: returns a new sorted array (avoids PHP by-reference subtleties).
		$sort_by_order = function ( array $term_ids ) use ( $all_terms ): array {
			usort(
				$term_ids,
				function ( int $a, int $b ) use ( $all_terms ): int {
					$ta      = $all_terms[ $a ] ?? null;
					$tb      = $all_terms[ $b ] ?? null;
					$order_a = $ta ? (int) get_term_meta( $ta->term_id, 'dpma_portal_order', true ) : 0;
					$order_b = $tb ? (int) get_term_meta( $tb->term_id, 'dpma_portal_order', true ) : 0;

					if ( $order_a !== $order_b ) {
						return $order_a <=> $order_b;
					}

					return strcmp( $ta ? $ta->name : '', $tb ? $tb->name : '' );
				}
			);
			return $term_ids;
		};

		$root_ids = $sort_by_order( $root_ids );

		$this->output_portal_general_section( $general_docs, $tag_slug );
		?>
		<nav class="dpma-portal-nav" aria-label="<?php esc_attr_e( 'Documentation navigation', 'dantian-policy-management' ); ?>">
			<?php if ( $active_post_id > 0 && '' !== $portal_url ) : ?>
				<div class="dpma-portal-nav__header">
					<a href="<?php echo esc_url( $portal_url ); ?>" class="dpma-portal-nav__home">
						&#8592; <?php esc_html_e( 'All docs', 'dantian-policy-management' ); ?>
					</a>
				</div>
			<?php endif; ?>

			<ul class="dpma-portal-nav__chapters" role="list">
				<?php
				// Recursive render from root ids.
				$this->render_portal_nav_tree(
					$root_ids,
					$all_terms,
					$children,
					$docs_by_cat,
					$sort_by_order,
					$tag_slug,
					$active_post_id,
					0
				);
				?>

				<?php if ( ! empty( $uncategorised ) ) : ?>
					<li class="dpma-portal-nav__chapter">
						<details open>
							<summary class="dpma-portal-nav__chapter-toggle">
								<?php esc_html_e( 'General', 'dantian-policy-management' ); ?>
							</summary>
							<ul class="dpma-portal-nav__docs" role="list">
								<?php foreach ( $uncategorised as $unc_doc ) : ?>
									<?php $is_active = ( $active_post_id > 0 && (int) $unc_doc->ID === $active_post_id ); ?>
									<li class="dpma-portal-nav__doc<?php echo esc_attr( $is_active ? ' dpma-portal-nav__doc--active' : '' ); ?>">
										<a
											href="<?php echo esc_url( $this->portal_doc_url( $unc_doc->ID, $tag_slug ) ); ?>"
											<?php if ( $is_active ) : ?>
												aria-current="page"
											<?php endif; ?>
										>
											<?php echo esc_html( $unc_doc->post_title ); ?>
										</a>
									</li>
								<?php endforeach; ?>
							</ul>
						</details>
					</li>
				<?php endif; ?>
			</ul>
		</nav>
		<?php
	}

	/**
	 * Recursively render one level of the portal category tree.
	 *
	 * Each category renders its direct docs, then its child categories (which
	 * each render their docs, and so on). Portal order sorting is applied
	 * independently at each level — a child's order numbers are relative to
	 * sibling children, not to their parent or the root.
	 *
	 * @param int[]        $term_ids     IDs of terms to render at this level.
	 * @param \WP_Term[]   $all_terms    Map of term_id → WP_Term for all involved terms.
	 * @param int[][]      $children     Map of parent_id → [child_id, ...].
	 * @param \WP_Post[][] $docs_by_cat  Map of term_id → docs.
	 * @param callable     $sort_by_order Sorts an array of term_ids by portal order + name.
	 * @param string       $tag_slug     Portal tag slug (for URL generation).
	 * @param int          $active_post_id Active document ID (0 if none).
	 * @param int          $depth        Current nesting depth (0 = root).
	 * @return void
	 */
	private function render_portal_nav_tree(
		array $term_ids,
		array $all_terms,
		array $children,
		array $docs_by_cat,
		callable $sort_by_order,
		string $tag_slug,
		int $active_post_id,
		int $depth
	): void {
		foreach ( $term_ids as $tid ) {
			$term = $all_terms[ $tid ] ?? null;
			if ( ! $term ) {
				continue;
			}

			$local_docs    = $docs_by_cat[ $tid ] ?? array();
			$child_ids     = $sort_by_order( $children[ $tid ] ?? array() );

			// Is the active document directly in this category or any descendant?
			$branch_has_active = false;
			if ( $active_post_id > 0 ) {
				foreach ( $local_docs as $d ) {
					if ( (int) $d->ID === $active_post_id ) {
						$branch_has_active = true;
						break;
					}
				}
				if ( ! $branch_has_active ) {
					// Check descendant categories recursively via a DFS.
					$branch_has_active = $this->category_branch_has_active(
						$child_ids,
						$children,
						$docs_by_cat,
						$active_post_id
					);
				}
			}

			$depth_class = $depth > 0 ? ' dpma-portal-nav__chapter--depth-' . $depth : '';
			?>
			<li class="dpma-portal-nav__chapter<?php echo esc_attr( $depth_class ); ?>">
				<details
					<?php if ( $branch_has_active ) : ?>
						open
					<?php endif; ?>
				>
					<summary class="dpma-portal-nav__chapter-toggle">
						<?php echo esc_html( $term->name ); ?>
					</summary>
					<?php if ( ! empty( $local_docs ) ) : ?>
						<ul class="dpma-portal-nav__docs" role="list">
							<?php foreach ( $local_docs as $cat_doc ) : ?>
								<?php $is_active = ( $active_post_id > 0 && (int) $cat_doc->ID === $active_post_id ); ?>
								<li class="dpma-portal-nav__doc<?php echo esc_attr( $is_active ? ' dpma-portal-nav__doc--active' : '' ); ?>">
									<a
										href="<?php echo esc_url( $this->portal_doc_url( $cat_doc->ID, $tag_slug ) ); ?>"
										<?php if ( $is_active ) : ?>
											aria-current="page"
										<?php endif; ?>
									>
										<?php echo esc_html( $cat_doc->post_title ); ?>
									</a>
								</li>
							<?php endforeach; ?>
						</ul>
					<?php endif; ?>
					<?php if ( ! empty( $child_ids ) ) : ?>
						<ul class="dpma-portal-nav__chapters dpma-portal-nav__children" role="list">
							<?php
							$this->render_portal_nav_tree(
								$child_ids,
								$all_terms,
								$children,
								$docs_by_cat,
								$sort_by_order,
								$tag_slug,
								$active_post_id,
								$depth + 1
							);
							?>
						</ul>
					<?php endif; ?>
				</details>
			</li>
			<?php
		}
	}

	/**
	 * Check if any document in a category branch (this category or any descendant)
	 * is the active document.
	 *
	 * @param int[]        $term_ids    Category IDs to check.
	 * @param int[][]      $children    Parent → children map.
	 * @param \WP_Post[][] $docs_by_cat Term → docs map.
	 * @param int          $active_id   Active post ID.
	 * @return bool
	 */
	private function category_branch_has_active( array $term_ids, array $children, array $docs_by_cat, int $active_id ): bool {
		foreach ( $term_ids as $tid ) {
			$docs = $docs_by_cat[ $tid ] ?? array();
			foreach ( $docs as $doc ) {
				if ( (int) $doc->ID === $active_id ) {
					return true;
				}
			}
			$child_ids = $children[ $tid ] ?? array();
			if ( ! empty( $child_ids ) && $this->category_branch_has_active( $child_ids, $children, $docs_by_cat, $active_id ) ) {
				return true;
			}
		}
		return false;
	}

	// =========================================================================
	// Document list
	// =========================================================================

	/**
	 * Get all published documents with the given portal tag.
	 *
	 * Transient-cached per tag. Visibility filtering applied at render time
	 * (cache holds all published docs; filter runs per-request).
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @return \WP_Post[]
	 */
	public function get_portal_documents( string $tag_slug ): array {
		return $this->apply_facet_scope( $this->get_portal_documents_raw( $tag_slug ) );
	}

	/**
	 * Get the full portal document set for a tag, BEFORE facet scoping.
	 *
	 * This is the cached, visibility/type-filtered, category-sorted membership
	 * superset. Facet scoping is a cheap per-request PHP pass applied on top by
	 * {@see get_portal_documents()}, so the transient stays facet-agnostic and
	 * valid regardless of the active facet.
	 *
	 * Request-memoised by $tag_slug: the portal render calls this — directly
	 * and via get_portal_documents() — many times per page view for the same
	 * tag, so repeat calls in the same request are free (PERF-N2). Read-only;
	 * never memoised across a write.
	 *
	 * F-S35-03 — the memo holds the viewer-NEUTRAL set (hydrated, type-filtered,
	 * sorted) and the visibility filter runs on every return, so the memo cannot
	 * hand one viewer's result to another if the current user changes within
	 * the request. Filtering after the sort keeps the order: the sort is a
	 * function of each document's own category and order, and a filter keeps
	 * relative order. user_can_view() is itself memoised per post and user.
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @return \WP_Post[]
	 */
	public function get_portal_documents_raw( string $tag_slug ): array {
		static $memo = array();

		if ( ! array_key_exists( $tag_slug, $memo ) ) {
			$memo[ $tag_slug ] = $this->load_portal_documents_unfiltered( $tag_slug );
		}

		return $this->filter_portal_docs_by_visibility( $memo[ $tag_slug ] );
	}

	/**
	 * The portal set for a tag before the per-viewer visibility filter:
	 * hydrated from the shared ID transient (or the query that refills it),
	 * type-filtered and sorted in category-traversal order.
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @return \WP_Post[]
	 */
	private function load_portal_documents_unfiltered( string $tag_slug ): array {

		$type_version = (int) get_option( 'dpma_portal_type_version', 1 );
		// F-S35-04 — hash the slug: sanitize_key() is lossy (percent-encoded slugs
		// collide with plain ones) and the slug is unbounded, while a transient
		// name over 172 characters overflows option_name and is never cached. The
		// dpma_ prefix is kept so uninstall's prefix sweep still removes it.
		$cache_key    = 'dpma_portal_docs_' . md5( $tag_slug ) . '_tv' . $type_version;
		$cached       = get_transient( $cache_key );

		// F2-21 — the transient now holds an ID LIST, not post objects.
		//
		// It used to serialise every full WP_Post for the portal tag into an
		// option row for 12 hours. The 2026-06-13 unbounded-query policy's rule
		// 2 covers this exactly: a result that is an ID/post list which gets
		// iterated takes a bounded ceiling. And this one is iterated hard —
		// facet counting, facet scoping, category bucketing, prev/next, sidebar
		// tree, title lookup. The one sanctioned `-1` carve-out in that policy
		// fetches IDs only; this fetched bodies.
		//
		// Caching IDs and hydrating per request also removes the F2-01
		// staleness hazard: a cached post BODY served edited content from the
		// transient for up to the full TTL.
		//
		// Old caches hold WP_Post objects. Rather than version the key, detect
		// the shape and treat the legacy form as a miss — it expires naturally
		// and costs one extra query once per portal tag.
		if ( false !== $cached && is_array( $cached ) && ! empty( $cached ) ) {
			$cached_ids = array_values( array_filter( array_map( 'intval', $cached ) ) );

			// A legacy object cache maps to all-zero ints; count mismatch = wrong shape.
			if ( count( $cached_ids ) === count( $cached ) ) {
				$docs = $this->hydrate_portal_documents( $cached_ids );

				if ( ! empty( $docs ) ) {
					return $this->sort_docs_by_category_traversal(
						$this->filter_portal_docs_by_type( $docs )
					);
				}
			}
		}

		$document_cpt = Content_Keys::document();
		$tag_tax      = Content_Keys::document_tag();

		// Use WP_Query directly (not get_posts) so suppress_filters stays false
		// and all pre_get_posts hooks run. get_posts() sets suppress_filters=true
		// which still allows pre_get_posts to fire but can cause other query
		// modifications to be silently ignored.
		$query = new \WP_Query(
			Query_Args::with_tax_query(
				array(
					'post_type'              => $document_cpt,
					'dpma_apply_visibility'  => false, // Shared transient across viewers; visibility is applied per request.
					'post_status'            => 'publish',
					// F2-21 — IDs only, under a bounded ceiling. `fields => ids`
					// also makes update_post_*_cache moot here; the hydration query
					// primes both.
					'fields'                 => 'ids',
					'posts_per_page'         => self::PORTAL_MAX_DOCUMENTS,
					'no_found_rows'          => true,
					'orderby'                => array(
						'menu_order' => 'ASC',
						'title'      => 'ASC',
					),
				),
				array(
					array(
						'taxonomy' => $tag_tax,
						'field'    => 'slug',
						'terms'    => $tag_slug,
					),
				)
			)
		);

		$doc_ids = array_map( 'intval', (array) $query->posts );

		// Only cache non-empty results so setup mismatches (wrong tag slug,
		// unpublished docs) don't lock the portal into a permanent empty state.
		// The cached value is the ordered ID list — never post bodies.
		if ( ! empty( $doc_ids ) ) {
			set_transient( $cache_key, $doc_ids, self::PORTAL_CACHE_TTL );
		}

		$docs = $this->hydrate_portal_documents( $doc_ids );

		// Re-sort in category-traversal order so prev/next matches the sidebar nav.
		return $this->sort_docs_by_category_traversal(
			$this->filter_portal_docs_by_type( $docs )
		);
	}



	/**
	 * Turn the ordered portal ID list into navigation documents for this request.
	 *
	 * The portal transient holds IDs; this turns them back into `WP_Post`s at
	 * render time, in the cached order (menu_order then title) — without that the
	 * sidebar, facet counts and prev/next would disagree between requests.
	 *
	 * PF-F38-1 — the objects are a NAVIGATION PROJECTION, not full posts. Every
	 * consumer of this list reads only the ID, slug, title, password and order of
	 * a document (links, sidebar, cards, facets, prev/next), but the old
	 * `WP_Query` hydration loaded the whole row — `post_content` included — for up
	 * to 500 documents on every view, then primed meta and terms on top. The body
	 * of the ONE document being read is loaded separately by
	 * render_portal_document_view() via get_post().
	 *
	 * What the consumers do still need is primed in bulk, one query each:
	 *  - the three post meta keys Visibility::user_can_view() — which stays the
	 *    predicate, never re-implemented here — reads (effective date,
	 *    confidentiality, audience), through Visibility::prime_gate_meta(). Priming
	 *    core's whole post-meta cache instead would load every other meta row of up
	 *    to 500 documents, changelog blobs included, that nothing here reads;
	 *  - the object-term cache for the document post type, because the type
	 *    filter, the facet helpers and the category map read terms from it.
	 *
	 * The projection objects are NOT added to the global post cache: a partial row
	 * there would be served to every other get_post() caller as if it were whole.
	 *
	 * IDs that no longer resolve — unpublished or deleted since the transient
	 * was written — simply do not come back, which is the intended behaviour and
	 * strictly better than the old cache, which kept serving a deleted
	 * document's stored body for up to 12 hours (F2-01).
	 *
	 * @param int[] $ids Ordered document IDs.
	 * @return \WP_Post[] Navigation projections in the given order (no post_content).
	 */
	private function hydrate_portal_documents( array $ids ): array {
		$ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
		if ( empty( $ids ) ) {
			return array();
		}

		// Defensive re-cap: a transient written before the ceiling existed, or
		// by a future caller, must not reintroduce an unbounded hydration.
		if ( count( $ids ) > self::PORTAL_MAX_DOCUMENTS ) {
			$ids = array_slice( $ids, 0, self::PORTAL_MAX_DOCUMENTS );
		}

		$document_cpt = Content_Keys::document();

		// One query each for what the consumers read (see above).
		Visibility::instance()->prime_gate_meta( $ids );
		update_object_term_cache( $ids, $document_cpt );

		$docs = array();
		foreach ( $this->fetch_portal_nav_rows( $ids ) as $row ) {
			$doc                                       = new \WP_Post( $row );
			$this->portal_doc_objects[ (int) $row->ID ] = $doc;
			$docs[]                                    = $doc;
		}

		return $docs;
	}

	/**
	 * Read the navigation columns of published portal documents, in ID-list order.
	 *
	 * Core has no narrow-projection API for posts — WP_Query and get_posts() both
	 * return whole rows and fill the shared post cache with them — so this is a
	 * direct, prepared read of the handful of columns navigation needs. The result
	 * goes through the object cache, salted with the posts `last_changed` stamp, so
	 * any post write (edit, trash, delete) is a miss and a persistent-cache host
	 * never serves a stale title or a deleted document. Nothing is written to
	 * wp_options.
	 *
	 * @param int[] $ids Document IDs, already de-duplicated and capped, in display order.
	 * @return object[] Rows (ID, slug, title, password, order, …) in `$ids` order.
	 */
	private function fetch_portal_nav_rows( array $ids ): array {
		global $wpdb;

		$document_cpt = Content_Keys::document();
		$cache_key    = 'nav_' . md5( $document_cpt . '|' . implode( ',', $ids ) . '|' . wp_cache_get_last_changed( 'posts' ) );
		$cached       = wp_cache_get( $cache_key, self::PORTAL_NAV_CACHE_GROUP );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- Narrow column projection of core posts (no post_content); core offers no such API. Cached via wp_cache_* below. The identifier is bound via %i and every value via %d/%s.
		$found = (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT ID, post_author, post_date, post_date_gmt, post_modified, post_modified_gmt, post_title, post_name, post_password, post_parent, menu_order, post_status, post_type FROM %i WHERE ID IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ") AND post_type = %s AND post_status = 'publish'",
				array_merge( array( $wpdb->posts ), $ids, array( $document_cpt ) )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery

		// The database is free to return rows in any order; the cached ID list
		// owns the display order.
		$by_id = array();
		foreach ( $found as $row ) {
			// Same shape WP_Post::get_instance() gives a raw row: the integer
			// columns cast, the filter marked raw (so get_post() hands the
			// object straight back instead of re-fetching it).
			$row->ID          = (int) $row->ID;
			$row->post_parent = (int) $row->post_parent;
			$row->menu_order  = (int) $row->menu_order;
			$row->filter      = 'raw';

			$by_id[ $row->ID ] = $row;
		}

		$rows = array();
		foreach ( $ids as $id ) {
			if ( isset( $by_id[ $id ] ) ) {
				$rows[] = $by_id[ $id ];
			}
		}

		wp_cache_set( $cache_key, $rows, self::PORTAL_NAV_CACHE_GROUP, HOUR_IN_SECONDS );

		return $rows;
	}

	/**
	 * Sort a document list in category-traversal order.
	 *
	 * The order mirrors the portal sidebar nav exactly:
	 *   1. Categories sorted by dpma_portal_order (ascending), then name
	 *   2. Within each category, documents sorted by menu_order, then title
	 *   3. Recurse into sub-categories before moving to the next sibling category
	 *   4. Uncategorised documents appended last
	 *
	 * This ensures prev/next navigation follows the same logical sequence the
	 * user sees in the left sidebar.
	 *
	 * @param \WP_Post[] $docs Documents to sort.
	 * @return \WP_Post[]
	 */
	private function sort_docs_by_category_traversal( array $docs ): array {
		if ( empty( $docs ) ) {
			return $docs;
		}

		$cat_tax       = Content_Keys::document_category();
		$all_terms     = array();
		$children      = array();
		$docs_by_cat   = array();
		$uncategorised = array();

		// Batch-fetch every doc's category terms (term_order sorted) in one query
		// instead of one wp_get_post_terms() call per document (PERF-N2), and load
		// the ancestor terms + order meta they lead to in bulk (PF-F38-2).
		$this->prime_portal_category_terms( $cat_tax );
		$terms_map = $this->get_portal_doc_categories_map( wp_list_pluck( $docs, 'ID' ), $cat_tax );

		foreach ( $docs as $doc ) {
			$terms = $terms_map[ $doc->ID ] ?? array();

			if ( empty( $terms ) ) {
				$uncategorised[] = $doc;
				continue;
			}

			$primary = $terms[0];
			$all_terms[ $primary->term_id ] = $primary;
			$docs_by_cat[ $primary->term_id ][] = $doc;

			if ( $primary->parent > 0 ) {
				$ancestors = get_ancestors( $primary->term_id, $cat_tax, 'taxonomy' );
				foreach ( $ancestors as $anc_id ) {
					if ( ! isset( $all_terms[ $anc_id ] ) ) {
						$anc = get_term( $anc_id, $cat_tax );
						if ( $anc && ! is_wp_error( $anc ) ) {
							$all_terms[ $anc_id ] = $anc;
						}
					}
				}
			}
		}

		foreach ( $all_terms as $tid => $term ) {
			$children[ (int) $term->parent ][] = $tid;
		}

		$sort_ids = function ( array $ids ) use ( $all_terms ): array {
			usort(
				$ids,
				function ( int $a, int $b ) use ( $all_terms ): int {
					$ta      = $all_terms[ $a ] ?? null;
					$tb      = $all_terms[ $b ] ?? null;
					$order_a = $ta ? (int) get_term_meta( $ta->term_id, 'dpma_portal_order', true ) : 0;
					$order_b = $tb ? (int) get_term_meta( $tb->term_id, 'dpma_portal_order', true ) : 0;
					if ( $order_a !== $order_b ) {
						return $order_a <=> $order_b;
					}
					return strcmp( $ta ? $ta->name : '', $tb ? $tb->name : '' );
				}
			);
			return $ids;
		};

		$result   = array();
		$root_ids = $sort_ids( $children[0] ?? array() );

		$traverse = function ( array $term_ids ) use ( &$traverse, &$result, $children, $docs_by_cat, $sort_ids ): void {
			foreach ( $term_ids as $tid ) {
				// Direct docs in this category, already ordered by menu_order from the WP_Query.
				foreach ( $docs_by_cat[ $tid ] ?? array() as $doc ) {
					$result[] = $doc;
				}
				// Recurse into children.
				$child_ids = $sort_ids( $children[ $tid ] ?? array() );
				$traverse( $child_ids );
			}
		};

		$traverse( $root_ids );

		foreach ( $uncategorised as $doc ) {
			$result[] = $doc;
		}

		return $result;
	}

	/**
	 * Bump the portal type cache version, invalidating all portal doc transients.
	 * Called when Document Hub type settings change.
	 *
	 * @return void
	 */
	public static function bump_portal_type_version(): void {
		$current = (int) get_option( 'dpma_portal_type_version', 1 );
		// autoload=false: read only inside portal rendering, not on every request.
		update_option( 'dpma_portal_type_version', $current + 1, false );
	}

	/**
	 * Filter a document list to only those whose type is enabled for Document Hub.
	 *
	 * Applied in PHP (not SQL) so the transient cache remains valid across
	 * type-setting changes without needing a flush.
	 *
	 * @param \WP_Post[] $docs Documents to filter.
	 * @return \WP_Post[]
	 */
	private function filter_portal_docs_by_type( array $docs ): array {
		if ( empty( $docs ) ) {
			return $docs;
		}

		$enabled  = $this->get_docs_enabled_type_slugs();
		$type_tax = Content_Keys::document_type();

		// No type taxonomy, or no type filter applies (never configured) → pass all docs through.
		if ( null === $enabled || ! taxonomy_exists( $type_tax ) ) {
			return $docs;
		}

		// F-S51-02 — the admin configured the types and turned every one off: the hub
		// lists nothing (the editor-only empty-state hint explains why), not every tag.
		if ( array() === $enabled ) {
			return array();
		}

		$filtered = array_values(
			array_filter(
				$docs,
				function ( \WP_Post $doc ) use ( $enabled, $type_tax ): bool {
					// get_the_terms() reads the primed object term cache instead of
					// issuing its own per-doc query (PERF-N2); safe here because no
					// custom ordering is needed, only the set of assigned slugs.
					// Handed the document object, not its ID, so it skips the
					// get_post() lookup an ID would cost (PF-F38-1).
					$terms = get_the_terms( $doc, $type_tax );
					// On WP_Error or no type assigned: fail open — include the doc
					// rather than hide it.
					if ( is_wp_error( $terms ) || empty( $terms ) ) {
						return true;
					}
					// Has a type: only include if it matches an enabled type.
					return ! empty( array_intersect( $enabled, wp_list_pluck( $terms, 'slug' ) ) );
				}
			)
		);

		// An empty result is the admin's own type selection, not a data error:
		// return it as is so the editor-only empty-state hint
		// (portal_empty_state_hint()) can explain it, instead of listing exactly
		// the types the admin excluded from the hub.
		return $filtered;
	}

	/**
	 * Get the document type slugs that are enabled for the Document Hub.
	 *
	 * Reads _dpma_docs_type term meta from every document type term.
	 * If NO type has been explicitly configured (fresh install), defaults
	 * to ['guide'] so the portal works out of the box.
	 *
	 * F-S51-02 — three states, not two. `null` is "no type filter applies": the
	 * taxonomy has no terms, or no term carries an explicit `_dpma_docs_type` choice
	 * and there is no `guide` term to default on (a site nobody has configured). An
	 * empty array is the admin's own selection with every type switched off, and it
	 * lists nothing. A non-empty array is the enabled slugs. One return value for the
	 * first two made an all-off hub list every tagged document.
	 *
	 * @return string[]|null Enabled document type slugs; an empty array when the admin
	 *                       configured types and turned every one off; null when no
	 *                       type filter applies.
	 */
	private function get_docs_enabled_type_slugs(): ?array {
		$type_tax = Content_Keys::document_type();
		$terms    = get_terms(
			array(
				'taxonomy'   => $type_tax,
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return null;
		}

		$enabled    = array();
		$configured = false;

		foreach ( $terms as $term ) {
			$meta = get_term_meta( $term->term_id, '_dpma_docs_type', true );

			if ( '' !== $meta ) {
				$configured = true;
			}

			if ( '' === $meta ) {
				// No meta saved: default on for 'guide', off for everything else.
				if ( 'guide' === $term->slug ) {
					$enabled[] = $term->slug;
				}
			} elseif ( '1' === $meta ) {
				$enabled[] = $term->slug;
			}
		}

		// Nothing on: the admin's "none" when they configured types, otherwise a site
		// that was never configured (no filter).
		if ( array() === $enabled && ! $configured ) {
			return null;
		}

		return $enabled;
	}

	/**
	 * Filter a document list to only those visible to the current user.
	 *
	 * F-S66-01 — the set behind this filter leaves the SQL gate, and
	 * user_can_view() answers only "may this visitor open this one document"
	 * (yes, for a Public one). Every portal list rests on this filter, so it asks
	 * the OBS-1 listing setting itself.
	 *
	 * @param \WP_Post[] $docs All published docs for the portal tag.
	 * @return \WP_Post[]
	 */
	private function filter_portal_docs_by_visibility( array $docs ): array {
		$visibility = Visibility::instance();

		if ( $visibility->guests_see_no_documents() ) {
			return array();
		}

		return array_values(
			array_filter(
				$docs,
				function ( \WP_Post $doc ) use ( $visibility ): bool {
					return $visibility->user_can_view( $doc->ID );
				}
			)
		);
	}

	// =========================================================================
	// Prev / Next navigation
	// =========================================================================

	/**
	 * Get prev/next documents within the ordered portal set.
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @param int    $post_id  Current document post ID.
	 * @return array{ prev: \WP_Post|null, next: \WP_Post|null }
	 */
	public function get_portal_prev_next( string $tag_slug, int $post_id ): array {
		// A locked password-protected neighbour is not linked: the
		// link would open onto a password form mid-sequence. The current
		// document itself stays in the list so its position can be found.
		$docs = array_values(
			array_filter(
				$this->get_portal_documents( $tag_slug ),
				static function ( \WP_Post $doc ) use ( $post_id ): bool {
					return (int) $doc->ID === $post_id || ! post_password_required( $doc );
				}
			)
		);

		$prev = null;
		$next = null;

		foreach ( $docs as $index => $doc ) {
			if ( (int) $doc->ID !== $post_id ) {
				continue;
			}

			if ( $index > 0 ) {
				$prev = $docs[ $index - 1 ];
			}

			if ( $index < count( $docs ) - 1 ) {
				$next = $docs[ $index + 1 ];
			}

			break;
		}

		return array(
			'prev' => $prev,
			'next' => $next,
		);
	}

	/**
	 * Render prev/next navigation using clean portal URLs.
	 *
	 * @param array  $prev_next Associative array with 'prev' and 'next' WP_Post or null values.
	 * @param string $tag_slug  Portal tag slug.
	 * @return void
	 */
	private function render_portal_prev_next_links( array $prev_next, string $tag_slug ): void {
		$prev = $prev_next['prev'] ?? null;
		$next = $prev_next['next'] ?? null;

		if ( ! $prev && ! $next ) {
			return;
		}
		?>
		<nav class="dpma-portal-prev-next" aria-label="<?php esc_attr_e( 'Page navigation', 'dantian-policy-management' ); ?>">
			<?php if ( $prev ) : ?>
				<a href="<?php echo esc_url( $this->portal_doc_url( $prev->ID, $tag_slug ) ); ?>" class="dpma-portal-prev-next__prev" rel="prev">
					<span class="dpma-portal-prev-next__label"><span aria-hidden="true">&larr;</span> <?php esc_html_e( 'Previous', 'dantian-policy-management' ); ?></span>
					<span class="dpma-portal-prev-next__title"><?php echo esc_html( $prev->post_title ); ?></span>
				</a>
			<?php endif; ?>
			<?php if ( $next ) : ?>
				<a href="<?php echo esc_url( $this->portal_doc_url( $next->ID, $tag_slug ) ); ?>" class="dpma-portal-prev-next__next" rel="next">
					<span class="dpma-portal-prev-next__label"><?php esc_html_e( 'Next', 'dantian-policy-management' ); ?> <span aria-hidden="true">&rarr;</span></span>
					<span class="dpma-portal-prev-next__title"><?php echo esc_html( $next->post_title ); ?></span>
				</a>
			<?php endif; ?>
		</nav>
		<?php
	}

	// =========================================================================
	// URL generation (clean URLs via rewrite rule)
	// =========================================================================

	/**
	 * Generate a clean portal document URL.
	 *
	 * Uses the rewrite rule URL structure (/guides/doc-slug/) when the portal
	 * page is in the page map; on Plain permalinks, where no rewrite rule exists,
	 * the portal page URL carries the `dpma_doc` query variable instead. Falls
	 * back to the document's own permalink if the map is missing (e.g. before the
	 * first portal page load).
	 *
	 * When the portal is faceted (`facet="Y,Z"`) and the reader is in a
	 * non-default section, the URL carries `?dpma_section={facet}` so the choice
	 * survives navigation (tiles, sidebar, prev/next, "All docs"). The default
	 * section — and any portal without facets — yields the clean URL.
	 *
	 * @param int    $post_id  Document post ID.
	 * @param string $tag_slug Portal tag slug.
	 * @return string
	 */
	public function portal_doc_url( int $post_id, string $tag_slug ): string {
		return $this->with_active_facet( $this->portal_doc_url_raw( $post_id, $tag_slug ) );
	}

	/**
	 * Append the active facet (`?dpma_section=`) to a portal URL when it is needed.
	 *
	 * Only a faceted portal whose active facet differs from the default
	 * (first non-empty) facet carries the param; otherwise the URL is returned
	 * unchanged so default-section and facet-less portals stay clean. Built raw
	 * — escape once at output.
	 *
	 * @param string $url Portal landing or document URL ('' is passed through).
	 * @return string
	 */
	private function with_active_facet( string $url ): string {
		if ( '' === $url || empty( $this->portal_facets ) || '' === $this->portal_active_facet ) {
			return $url;
		}

		if ( $this->portal_active_facet === $this->first_nonempty_facet() ) {
			return $url;
		}

		return add_query_arg( self::PORTAL_FACET_QUERY_ARG, $this->portal_active_facet, $url );
	}

	/**
	 * Portal document URL with no facet param (the "raw" builder).
	 *
	 * Same URL structure and permalink fallback as portal_doc_url(), but never
	 * carries `?dpma_section=`. Used by the facet bar, which sets an explicit
	 * `dpma_section` value per link.
	 *
	 * @param int    $post_id  Document post ID.
	 * @param string $tag_slug Portal tag slug.
	 * @return string
	 */
	private function portal_doc_url_raw( int $post_id, string $tag_slug ): string {
		$base = $this->portal_base( $tag_slug );

		// PERF-S1-02: the navigation projection is deliberately kept out of the post
		// cache, so get_post( $post_id ) on a portal document is one uncached
		// SELECT of the whole row per link. Use the projection already in hand;
		// only an ID outside the portal list falls back to the post lookup.
		$doc = $this->portal_doc_objects[ $post_id ] ?? null;

		if ( null !== $base ) {
			$doc = $doc ?? get_post( $post_id );
			if ( $doc ) {
				// Plain permalinks have no path to append to: `?page_id=5` plus
				// `slug/` would give `?page_id=5/slug/`, a broken link. The
				// document rides the `dpma_doc` query variable instead.
				if ( $base['plain'] ) {
					return add_query_arg( 'dpma_doc', $doc->post_name, $base['page_url'] );
				}

				return trailingslashit( $base['page_url'] ) . $doc->post_name . '/';
			}
		}

		// Fallback: plain document permalink (portal layout won't apply). Handing
		// get_permalink() the projection spares it the same get_post() lookup.
		return get_permalink( $doc instanceof \WP_Post ? $doc : $post_id );
	}

	/**
	 * Get the portal landing page URL for a given tag.
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @return string URL, or empty string if not found.
	 */
	private function get_portal_page_url( string $tag_slug ): string {
		return $this->portal_base( $tag_slug )['page_url'] ?? '';
	}

	/**
	 * A portal's base for document links, resolved once per tag per render.
	 *
	 * Map entry, then the page's permalink ({@see portal_page_permalink()}), then the
	 * permalink mode, so N links cost one map read and one mode read instead of N of each.
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @return array{page_url:string,plain:bool}|null Null when the tag has no map entry
	 *         with a page; `page_url` is '' for a page that has no permalink.
	 */
	private function portal_base( string $tag_slug ): ?array {
		if ( array_key_exists( $tag_slug, $this->portal_base_memo ) ) {
			return $this->portal_base_memo[ $tag_slug ];
		}

		$map         = get_option( self::PORTAL_PAGE_MAP_OPTION, array() );
		$portal_data = $map[ $tag_slug ] ?? null;
		$base        = null;

		if ( $portal_data && ! empty( $portal_data['page_id'] ) ) {
			$page_url = $this->portal_page_permalink( (int) $portal_data['page_id'] );
			$page_url = is_string( $page_url ) ? $page_url : '';
			$base     = array(
				'page_url' => $page_url,
				'plain'    => '' !== $page_url && '' === get_option( 'permalink_structure' ),
			);
		}

		$this->portal_base_memo[ $tag_slug ] = $base;

		return $base;
	}

	/**
	 * A portal page's permalink, derived once per render.
	 *
	 * @param int $page_id Portal page ID.
	 * @return string|false The permalink, or false when the page has none.
	 */
	private function portal_page_permalink( int $page_id ) {
		if ( ! array_key_exists( $page_id, $this->portal_page_permalink_memo ) ) {
			$this->portal_page_permalink_memo[ $page_id ] = get_permalink( $page_id );
		}

		return $this->portal_page_permalink_memo[ $page_id ];
	}

	// =========================================================================
	// Rewrite rule management
	// =========================================================================

	/**
	 * The portal document this request names, from the `dpma_doc` query var.
	 *
	 * The var has to stay in the main query for its rewrite rule, so it is not one
	 * of Request's public parameters. It is still a public URL: core keeps the
	 * array `?dpma_doc[]=x` parses to, and an array names no document.
	 *
	 * @return string The sanitised slug; '' when absent or not a scalar.
	 */
	private function requested_doc_slug(): string {
		$slug = get_query_var( 'dpma_doc', '' );

		return is_scalar( $slug ) ? sanitize_title( (string) $slug ) : '';
	}

	/**
	 * Add 'dpma_doc' to WordPress's public query vars.
	 * Hooked to 'query_vars'.
	 *
	 * @param array $vars Existing query vars.
	 * @return array
	 */
	public function register_portal_query_vars( array $vars ): array {
		$vars[] = 'dpma_doc';
		return $vars;
	}

	/**
	 * Derive a portal page's REWRITE-MATCH path (no scheme, host or home path).
	 *
	 * WP::parse_request() strips the home path (e.g. '/blog' on a subdirectory
	 * install or a multisite subdirectory subsite) before matching rewrite rules,
	 * so the cached value must be the page's URI, not its permalink path —
	 * get_page_uri() is hierarchical and carries no home prefix. This runs only at
	 * map-write time (shortcode render, page save, or a status transition), never
	 * on `init`. See portal_rewrite_rule_for_path() for the pure, post-lookup-free
	 * derivation of the rewrite rule from the cached result.
	 *
	 * A static front page returns '' (no rule): its permalink is the site root, so
	 * a `{page-uri}/{doc-slug}/` rule would match nothing the link builder emits.
	 * The empty value is cached on purpose: a present page_path, even '', is the
	 * cached answer.
	 *
	 * @param int $page_id WordPress page post ID.
	 * @return string Page path with a trailing slash (e.g. 'guides/'), or '' when unusable.
	 */
	private function derive_portal_page_path( int $page_id ): string {
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) === $page_id ) {
			return '';
		}

		$page_uri = trim( (string) get_page_uri( $page_id ), '/' );

		return '' === $page_uri ? '' : trailingslashit( $page_uri );
	}

	/**
	 * Pure derivation of a portal rewrite rule from an already-known page id
	 * and page path — no get_post(), no get_permalink(), no option reads.
	 *
	 * Rule pattern:  ^{portal-page-path}{doc-slug}[/]?$
	 * Rule target:   index.php?page_id={page_id}&dpma_doc=$matches[1]
	 *
	 * Using page_id (not pagename) ensures the rule works correctly for nested
	 * pages (e.g. /company/guides/) without having to reconstruct the full
	 * pagename hierarchy.
	 *
	 * @param int    $page_id   WordPress page post ID.
	 * @param string $page_path Cached page path (trailing slash, no leading slash).
	 * @return array{pattern?:string,target?:string} Empty when unusable — a bare
	 *                '^([^/]+)/?$' pattern would hijack every top-level URL, and a
	 *                slash-led path (a stale pre-fix permalink path) matches nothing.
	 */
	public static function portal_rewrite_rule_for_path( int $page_id, string $page_path ): array {
		$page_path = trim( $page_path );

		if ( $page_id < 1 || '' === $page_path || str_starts_with( $page_path, '/' ) ) {
			return array();
		}

		return array(
			'pattern' => '^' . preg_quote( $page_path, '#' ) . '([^/]+)/?$',
			'target'  => 'index.php?page_id=' . $page_id . '&dpma_doc=$matches[1]',
		);
	}

	/**
	 * Register a custom rewrite rule for each known portal page.
	 *
	 * Called on 'init' (every request). WordPress caches the compiled rule set
	 * in the database; add_rewrite_rule() only adds to the in-memory rule set for
	 * this request, and only a flush persists it. Safe to call on every request.
	 *
	 * Registers a rule for every entry portal_expected_rules() derives —
	 * the same helper maybe_flush_portal_rewrite_rules() consults for its G-1
	 * live-rule-set comparison, so the registered set and the "expected" set
	 * can never drift apart.
	 *
	 * @return void
	 */
	public function register_portal_rewrite_rules(): void {
		foreach ( $this->portal_expected_rules() as $pattern => $target ) {
			// Register the rule at 'top' priority so it is checked before
			// WordPress's built-in page rules. This prevents a child page named
			// identically to a document slug from shadowing the portal document.
			add_rewrite_rule( $pattern, $target, 'top' );
		}
	}

	/**
	 * Derive the expected `pattern => target` rewrite-rule set from the portal
	 * page map. Shared by register_portal_rewrite_rules() (to actually register
	 * the rules) and maybe_flush_portal_rewrite_rules() (to compare against
	 * what WordPress actually has stored, per G-1) so the two can never drift
	 * apart — the pattern/target format itself stays sourced from
	 * portal_rewrite_rule_for_path() alone; this method does not duplicate it.
	 *
	 * Every map writer caches page_path with the page id, so no post lookup is
	 * paid here; an entry without one yields no rule.
	 *
	 * @return array<string,string> pattern => target.
	 */
	private function portal_expected_rules(): array {
		$map   = get_option( self::PORTAL_PAGE_MAP_OPTION, array() );
		$rules = array();

		foreach ( $map as $portal_data ) {
			if ( empty( $portal_data['page_id'] ) ) {
				continue;
			}

			$page_id   = (int) $portal_data['page_id'];
			$page_path = isset( $portal_data['page_path'] ) ? (string) $portal_data['page_path'] : '';
			$rule      = self::portal_rewrite_rule_for_path( $page_id, $page_path );

			if ( empty( $rule ) ) {
				continue;
			}

			$rules[ $rule['pattern'] ] = $rule['target'];
		}

		return $rules;
	}

	/**
	 * Pure comparison: does the expected portal rewrite-rule set have any
	 * pattern missing from — or present with a different target than — the
	 * live rule set WordPress actually has stored?
	 *
	 * A present pattern with a drifted target (page renamed, page_id changed)
	 * is just as broken as an absent one. An empty $expected_rules set (no
	 * portal pages configured) always returns false — flushing on every init
	 * when there is nothing to satisfy would be a serious performance
	 * regression, not a self-heal.
	 *
	 * Pure by design (no get_option, no globals, no side effects) so the
	 * detection logic can be unit-tested in isolation. See G-1.
	 *
	 * @param array<string,string> $expected_rules pattern => target the portal map expects.
	 * @param array<string,string> $live_rules     pattern => target WordPress actually has stored.
	 * @return bool True when the live set does not satisfy the expected set.
	 */
	public static function portal_rules_missing( array $expected_rules, array $live_rules ): bool {
		if ( empty( $expected_rules ) ) {
			return false;
		}

		foreach ( $expected_rules as $pattern => $target ) {
			if ( ! isset( $live_rules[ $pattern ] ) || $live_rules[ $pattern ] !== $target ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Flush rewrite rules if the portal page map changed since the last flush,
	 * OR if the live `rewrite_rules` option doesn't actually satisfy what the
	 * portal map expects (G-1). Hooked to 'init' at priority 20 (after
	 * register_portal_rewrite_rules). Uses a soft flush (no hard DB write) —
	 * sufficient for production.
	 *
	 * `dpma_rewrite_flush_needed` is a one-shot flag armed ONLY when the
	 * portal page map changes (register_portal_page_map(), update_portal_page_map_on_save(),
	 * handle_portal_page_status_transition()). A provisioning path that writes
	 * the map and flushes within the same request persists a rule set built
	 * from an `init` that ran BEFORE the map existed — the resulting state
	 * (map correct, flag 0, rule absent) is self-consistent and terminal,
	 * because nothing ever re-arms the flag: `/<portal-page>/<doc-slug>/` 301s
	 * to `/document/<slug>/` forever and only a manual Settings → Permalinks →
	 * Save recovers it. So the flag alone is insufficient — on a fast-path
	 * miss, compare the expected rules against what WordPress actually has
	 * stored in the autoloaded `rewrite_rules` option; reading it here costs
	 * no extra query.
	 *
	 * @return void
	 */
	public function maybe_flush_portal_rewrite_rules(): void {
		// Plain permalinks store no rewrite rules at all, so no portal rule can
		// exist and a flush could never help: stop before reading or writing
		// anything else. Portal document links use the `dpma_doc` query variable
		// there (portal_doc_url_raw()). Moving to a pretty structure flushes the
		// rules in core, and the next init clears any flag still pending. The
		// option is autoloaded, so this guard costs no query.
		if ( '' === get_option( 'permalink_structure' ) ) {
			return;
		}

		// Read on every init (front + admin). Keep the flag a persistent, autoloaded
		// 0/1 value (default 0) rather than deleting it after a flush — an absent
		// option is a per-request DB miss, whereas an autoloaded 0 rides the
		// alloptions bootstrap query for free.
		$flag_set = (bool) get_option( self::PORTAL_REWRITE_FLUSH_OPTION, 0 );

		$self_healing = false;

		if ( ! $flag_set ) {
			$expected = $this->portal_expected_rules();
			$live     = (array) get_option( 'rewrite_rules', array() );

			if ( ! self::portal_rules_missing( $expected, $live ) ) {
				return;
			}

			// Throttle the self-heal path: if the expected rules are still
			// unsatisfiable after a flush, this must not flush on every single
			// init forever. Mirrors Cron::maybe_schedule_once()
			// (class-cron.php) — an autoloaded timestamp, re-checked at
			// most once per hour.
			$last = (int) get_option( self::PORTAL_REWRITE_SELFHEAL_THROTTLE_OPTION, 0 );
			if ( $last && ( time() - $last ) < HOUR_IN_SECONDS ) {
				return;
			}

			$self_healing = true;
		}

		update_option( self::PORTAL_REWRITE_FLUSH_OPTION, 0 );
		flush_rewrite_rules( false );

		// G-1 residual — throttle on the OUTCOME, not on the attempt.
		//
		// The throttle timestamp used to be written BEFORE the flush, which
		// conflated two cases it needs to tell apart:
		//
		// (a) The rules are UNSATISFIABLE — whatever the cause, flushing can
		// never help. Backing off for an hour is correct.
		//
		// (b) The rules WERE satisfied and something re-broke them — a
		// provisioning script, an import, a staging clone, or anything else
		// that writes the portal map and flushes in one request. Flushing fixes
		// this immediately, and backing off instead strands every portal
		// permalink on a 301 for up to an hour.
		//
		// Re-reading after the flush distinguishes them, because a soft flush
		// updates the `rewrite_rules` option in place: if the expected rules
		// are now present the heal worked, so clear the throttle and stay
		// responsive to the next break; if they are still absent, this really
		// is case (a) and the hourly back-off engages.
		//
		// The Playwright seeder re-breaks the rules on every globalSetup, so from
		// the second run within an hour the self-heal was throttled out and the
		// portal document view 301'd away with no way back.
		if ( $self_healing ) {
			$healed = ! self::portal_rules_missing(
				$this->portal_expected_rules(),
				(array) get_option( 'rewrite_rules', array() )
			);

			if ( $healed ) {
				// Autoloaded 0 rather than a delete: an absent option is a
				// per-request DB miss, whereas 0 rides the alloptions
				// bootstrap query for free (same reasoning as the flag above).
				update_option( self::PORTAL_REWRITE_SELFHEAL_THROTTLE_OPTION, 0, true );
			} else {
				update_option( self::PORTAL_REWRITE_SELFHEAL_THROTTLE_OPTION, time(), true );
			}
		}
	}

	// =========================================================================
	// Portal page map — persistent registration
	// =========================================================================

	/**
	 * Fill a missing portal page map entry from a front-end render.
	 *
	 * The map is global state (an autoloaded option plus a rewrite flush), and
	 * `update_portal_page_map_on_save()` / `handle_portal_page_status_transition()`
	 * are its authoritative writers: they only act on published pages. A render is
	 * read-only, so it may only backfill a gap (a page published before the plugin
	 * was active, or a map that was cleared) and only from the published page that
	 * is the main queried object. A shortcode inside a post, a draft or a preview,
	 * a widget, or a portal document's own body (where get_the_ID() is the
	 * document) must never repoint the tag, and an entry for a different page that
	 * is still published is never overwritten.
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @return void
	 */
	private function backfill_portal_page_map( string $tag_slug ): void {
		$page_id = (int) get_the_ID();

		if ( $page_id < 1
			|| ! is_main_query()
			|| is_preview()
			|| get_queried_object_id() !== $page_id
			|| 'page' !== get_post_type( $page_id )
			|| 'publish' !== get_post_status( $page_id )
		) {
			return;
		}

		$map         = get_option( self::PORTAL_PAGE_MAP_OPTION, array() );
		$existing_id = is_array( $map ) ? (int) ( $map[ $tag_slug ]['page_id'] ?? 0 ) : 0;

		if ( $existing_id > 0 && $existing_id !== $page_id && 'publish' === get_post_status( $existing_id ) ) {
			return;
		}

		$this->register_portal_page_map( $tag_slug, $page_id );
	}

	/**
	 * Store the association between a portal tag and the WordPress page that
	 * hosts the [dpma_docs] shortcode.
	 *
	 * Called from backfill_portal_page_map() (gated). Writes to options only when
	 * the map actually changes (no write on every render).
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @param int    $page_id  WordPress page post ID.
	 * @return void
	 */
	private function register_portal_page_map( string $tag_slug, int $page_id ): void {
		$map           = get_option( self::PORTAL_PAGE_MAP_OPTION, array() );
		$existing      = $map[ $tag_slug ] ?? array();
		$existing_path = $existing['page_path'] ?? null;
		$page_path     = $this->derive_portal_page_path( $page_id );

		if ( (int) ( $existing['page_id'] ?? 0 ) === $page_id && $existing_path === $page_path ) {
			return; // No change (including an already-cached path) — skip the write.
		}

		$map[ $tag_slug ] = array(
			'page_id'   => $page_id,
			'page_path' => $page_path,
		);
		// Both options are read in register_portal_rewrite_rules() /
		// maybe_flush_portal_rewrite_rules() on every `init`, so they are
		// intentionally autoloaded (default) — forcing autoload=false would add
		// an uncached query per request. Only dpma_portal_type_version (read just
		// inside portal rendering) is set autoload=false.
		update_option( self::PORTAL_PAGE_MAP_OPTION, $map );
		$this->portal_base_memo = array();
		update_option( self::PORTAL_REWRITE_FLUSH_OPTION, true );
	}

	/**
	 * Update the portal page map when a page is saved.
	 * Hooked to 'save_post_page'.
	 *
	 * Adds/updates the map when a page gains [dpma_docs]. Removes the entry
	 * and schedules a rewrite flush when a page loses the shortcode.
	 *
	 * @param int $post_id WordPress page post ID.
	 * @return void
	 */
	public function update_portal_page_map_on_save( int $post_id ): void {
		// Skip autosaves, revisions, and non-published pages.
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		$page = get_post( $post_id );

		if ( ! $page || 'publish' !== $page->post_status ) {
			return;
		}

		$map     = get_option( self::PORTAL_PAGE_MAP_OPTION, array() );
		$changed = false;

		if ( has_shortcode( $page->post_content, 'dpma_docs' ) ) {
			// F2-09 — WordPress's own parser, so an unquoted tag= is seen too.
			foreach ( $this->extract_docs_shortcode_tags( $page->post_content ) as $tag_slug ) {

				$existing      = $map[ $tag_slug ] ?? array();
				$existing_id   = (int) ( $existing['page_id'] ?? 0 );
				$existing_path = $existing['page_path'] ?? null;
				$page_path     = $this->derive_portal_page_path( $post_id );

				if ( $existing_id === $post_id && $existing_path === $page_path ) {
					continue; // No change (including an already-cached path) — skip the write.
				}

				$map[ $tag_slug ] = array(
					'page_id'   => $post_id,
					'page_path' => $page_path,
				);
				$changed          = true;
			}
		} else {
			// Page no longer contains [dpma_docs] — remove any entries for it.
			foreach ( $map as $tag_slug => $data ) {
				if ( (int) ( $data['page_id'] ?? 0 ) === $post_id ) {
					unset( $map[ $tag_slug ] );
					$changed = true;
				}
			}
		}

		if ( $changed ) {
			update_option( self::PORTAL_PAGE_MAP_OPTION, $map );
			$this->portal_base_memo = array();
			update_option( self::PORTAL_REWRITE_FLUSH_OPTION, true );
		}
	}

	/**
	 * Keep the portal page map in sync with a page's publish status.
	 *
	 * Hooked to `transition_post_status` for post_type=page. This is the
	 * load-bearing replacement for the per-request `'publish' !== $page->
	 * post_status` check formerly done inside register_portal_rewrite_rules()
	 * on every `init`: since that method now reads only the cached map (no
	 * post lookup), something has to actively remove a page's entry the moment
	 * it leaves 'publish' — update_portal_page_map_on_save() cannot do this
	 * because it early-returns for any non-publish post_status, so it never
	 * observes (and never prunes for) that transition. A transition back INTO
	 * 'publish' re-adds the entry (with a freshly cached path) the same way
	 * update_portal_page_map_on_save() would, covering status changes that
	 * don't fire `save_post_page` at all (e.g. a scheduled/cron auto-publish).
	 *
	 * @param string   $new_status New post status.
	 * @param string   $old_status Previous post status.
	 * @param \WP_Post $post       The post transitioning status.
	 * @return void
	 */
	public function handle_portal_page_status_transition( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( 'page' !== $post->post_type || $new_status === $old_status ) {
			return;
		}

		$map     = get_option( self::PORTAL_PAGE_MAP_OPTION, array() );
		$changed = false;

		if ( 'publish' === $new_status ) {
			if ( has_shortcode( $post->post_content, 'dpma_docs' ) ) {
				// F2-09 — see update_portal_page_map_on_save().
				foreach ( $this->extract_docs_shortcode_tags( $post->post_content ) as $tag_slug ) {

					$existing      = $map[ $tag_slug ] ?? array();
					$existing_id   = (int) ( $existing['page_id'] ?? 0 );
					$existing_path = $existing['page_path'] ?? null;
					$page_path     = $this->derive_portal_page_path( $post->ID );

					if ( $existing_id === $post->ID && $existing_path === $page_path ) {
						continue;
					}

					$map[ $tag_slug ] = array(
						'page_id'   => $post->ID,
						'page_path' => $page_path,
					);
					$changed          = true;
				}
			}
		} elseif ( 'publish' === $old_status ) {
			// Transitioned out of 'publish' (draft, trash, private, …) — drop
			// any map entries pointing at this page so the cached-path read in
			// register_portal_rewrite_rules() stops registering its rule.
			foreach ( $map as $tag_slug => $data ) {
				if ( (int) ( $data['page_id'] ?? 0 ) === $post->ID ) {
					unset( $map[ $tag_slug ] );
					$changed = true;
				}
			}
		}

		if ( $changed ) {
			update_option( self::PORTAL_PAGE_MAP_OPTION, $map );
			$this->portal_base_memo = array();
			update_option( self::PORTAL_REWRITE_FLUSH_OPTION, true );
		}
	}

	// =========================================================================
	// Browser tab title
	// =========================================================================

	/**
	 * Set the browser tab title to the document title when viewing a portal doc.
	 * Hooked to 'pre_get_document_title'.
	 *
	 * @param string $title Current page title.
	 * @return string
	 */
	public function portal_document_title( string $title ): string {
		$doc_slug = $this->requested_doc_slug();

		if ( '' === $doc_slug ) {
			return $title;
		}

		// Identify which portal tag applies to the current page.
		$page_id = get_queried_object_id();
		$map     = get_option( self::PORTAL_PAGE_MAP_OPTION, array() );
		$tag_slug = '';

		foreach ( $map as $t => $data ) {
			if ( (int) ( $data['page_id'] ?? 0 ) === $page_id ) {
				$tag_slug = $t;
				break;
			}
		}

		if ( '' === $tag_slug ) {
			return $title;
		}

		// The by-slug lookup, not the capped navigation set: a document past
		// PORTAL_MAX_DOCUMENTS opens in the portal and needs its own tab title.
		$doc = $this->portal_document_by_slug( $tag_slug, $doc_slug );

		if ( $doc instanceof \WP_Post ) {
			// Core returns a non-empty pre_get_document_title value as-is and
			// _wp_render_title_tag() echoes it, so this callback owns the
			// escaping that wp_get_document_title() would otherwise do.
			return esc_html( wp_strip_all_tags( $doc->post_title ) );
		}

		return $title;
	}

	// =========================================================================
	// Cache invalidation
	// =========================================================================

	/**
	 * Invalidate portal document caches when a document is trashed, untrashed or
	 * deleted, or its tags change while it is published. A document save is handled by
	 * invalidate_caches_after_insert() on 'wp_after_insert_post'.
	 * Hooked to 'trashed_post', 'untrashed_post' and 'before_delete_post'.
	 *
	 * @param int $post_id Post ID.
	 * @return void
	 */
	public function invalidate_portal_cache( int $post_id ): void {
		$document_cpt = Content_Keys::document();
		$post         = get_post( $post_id );

		if ( ! $post || $post->post_type !== $document_cpt ) {
			return;
		}

		// F2-01 — bump the version counter instead of rebuilding delete keys.
		//
		// This loop used to delete 'dpma_portal_docs_' . $tag_slug, but the
		// write site stores '…_tv' . $type_version
		// (load_portal_documents_unfiltered()). The keys never
		// matched, so NOTHING was ever invalidated and every portal transient
		// lived its full 12-hour TTL. The suffix was added to the write when
		// Document-Hub type-version busting landed; both delete sites were
		// written against the pre-suffix format and never updated. The failure
		// is silent — the portal keeps rendering, just stale.
		//
		// Consequences, worst first: render_portal_document_view() serves
		// $target->post_content from the cached snapshot, and
		// filter_portal_docs_by_visibility() gates on user_can_view(), which
		// reads meta and never checks post_status — so a TRASHED document's
		// full body stayed readable at its portal URL for up to 12 hours. An
		// edited policy served its superseded body while the site reported it
		// as current, and a newly published one took up to 12h to appear.
		//
		// Bumping the counter strands every prior transient at once (they
		// expire on their own TTL) and makes key drift structurally
		// impossible: there is one key format, used only by the writer. Same
		// pattern the hub next door already uses
		// (Shortcodes_Hub_Trait::bump_hub_cache_version).
		self::bump_portal_type_version();
	}

	/**
	 * F4-05 — bump the portal type version when a `_dpma_docs_type` term meta
	 * value is added, changed or removed.
	 *
	 * That meta is what decides whether a document type appears in
	 * `[dpma_docs]`, so any write to it changes portal membership and must
	 * invalidate the cached document sets. Guarded on the meta key so the
	 * hook is a no-op for every other term meta on the site.
	 *
	 * @param int|array $meta_id  Meta ID (array on the deleted_* hook).
	 * @param int       $term_id  Term ID.
	 * @param string    $meta_key Meta key.
	 * @param mixed     $meta_value Meta value.
	 * @return void
	 */
	public function invalidate_portal_cache_on_type_meta( $meta_id, $term_id, $meta_key, $meta_value ): void {
		if ( '_dpma_docs_type' !== $meta_key ) {
			return;
		}

		self::bump_portal_type_version();
	}

	/**
	 * F-S46-02 / F-S21-02 — bump the portal type version when a portal-tag term
	 * is created, edited or deleted, or a document is taken out of one.
	 *
	 * The cached ID list is keyed by the tag slug, so deleting a portal tag term,
	 * editing its slug (the portal URL key), or removing the tag from a document by
	 * a path that does not save the document would otherwise be served for the full
	 * TTL. The document-type taxonomy is not part of that list: the type filter
	 * ({@see self::filter_portal_docs_by_type()}) runs per request after the cache, so a
	 * type created, renamed or deleted needs no rebuild and no longer bumps.
	 * Guarded on the tag taxonomy so unrelated ones never trigger a bump.
	 * (The method name predates this and is kept: it is part of the public surface.)
	 *
	 * Bound to `created_term`, `edited_term` and `delete_term` (term ID, term
	 * taxonomy ID, taxonomy) and to `deleted_term_relationships` (object ID, term
	 * taxonomy IDs, taxonomy): the third argument is the taxonomy on all four.
	 *
	 * @param int       $term_id  Term ID (the object ID on `deleted_term_relationships`).
	 * @param int|int[] $tt_id    Term taxonomy ID (the IDs on `deleted_term_relationships`).
	 * @param string    $taxonomy Taxonomy slug.
	 * @return void
	 */
	public function invalidate_portal_cache_on_type_term( $term_id, $tt_id, $taxonomy ): void {
		if ( Content_Keys::document_tag() !== $taxonomy ) {
			return;
		}

		self::bump_portal_type_version();
	}

	/**
	 * Invalidate portal caches when a published document's tags change.
	 * Hooked to 'set_object_terms'.
	 *
	 * S56-01: only a published document is in the cached lists, so tagging a draft
	 * leaves them alone; the save that publishes it bumps them on 'wp_after_insert_post'.
	 *
	 * @param int    $object_id  Post ID.
	 * @param array  $terms      New term IDs.
	 * @param array  $tt_ids     Term taxonomy IDs.
	 * @param string $taxonomy   Taxonomy slug.
	 * @param bool   $append     Whether terms were appended.
	 * @param array  $old_tt_ids Previous term taxonomy IDs.
	 * @return void
	 */
	public function invalidate_portal_cache_on_term_change( int $object_id, array $terms, array $tt_ids, string $taxonomy, bool $append, array $old_tt_ids ): void {
		$tag_tax = Content_Keys::document_tag();

		if ( $tag_tax !== $taxonomy || 'publish' !== get_post_status( $object_id ) ) {
			return;
		}

		$this->invalidate_portal_cache( $object_id );
	}

	// =========================================================================
	// Helpers (private)
	// =========================================================================

	/**
	 * The base a portal search builds its result links on, or '' when result links must stay permalinks.
	 *
	 * Portal document URLs (`/guides/doc-slug/`) exist only as rewrite rules
	 * (register_portal_rewrite_rules()). Under plain permalinks the portal page's
	 * URL is `/?page_id=N`, so a result link built as `<base><slug>/` is
	 * `…?page_id=N/slug/`, which WordPress does not route. The base is therefore
	 * emitted only when permalinks are pretty and the portal page URL carries no
	 * query string; with no base, both the search module (data-dpma-portal-base)
	 * and Search_Results::render() leave each result on its own permalink.
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @return string Base URL with a trailing slash, or ''.
	 */
	private function portal_search_base( string $tag_slug ): string {
		if ( '' === (string) get_option( 'permalink_structure', '' ) ) {
			return '';
		}

		$url = $this->get_portal_page_url( $tag_slug );
		if ( '' === $url || false !== strpos( $url, '?' ) ) {
			return '';
		}

		return trailingslashit( $url );
	}

	/**
	 * Print a portal-scoped search box.
	 *
	 * Escaped at every echo (and Search_Results::render() likewise), so it prints into the
	 * caller's open buffer instead of returning a string for a second kses pass (O-3,
	 * F-S57-03). The `dpma_search_form_after_notice` slot inside prints what its listener
	 * authored, as it does in the document and `[dpma_search]` boxes.
	 *
	 * Passes two data attributes to the search JS:
	 *  - data-dpma-tag  → restricts results to documents with the portal tag
	 *  - data-dpma-type → restricts results to the Document Hub-enabled types
	 *                     (e.g. "guide") so policies and procedures don't appear
	 *
	 * Prints nothing when the admin switched every type off (F-S51-02): the portal lists
	 * no document then, and an unscoped box would search the whole library.
	 *
	 * @param string $tag_slug Portal tag slug.
	 * @return void
	 */
	private function output_portal_search_box( string $tag_slug ): void {
		$types = $this->get_docs_enabled_type_slugs();

		// F-S51-02 — every type is switched off for the hub, so the portal lists
		// nothing and a search box scoped to "no type" would search the whole library.
		if ( array() === $types ) {
			return;
		}

		// The form below is wired by dpma-search, which the entry module loads by
		// import(); enqueuing it here has WordPress preload it on this page only.
		Plugin::enqueue_module( 'dpma-search' );

		$input_id      = wp_unique_id( 'dpma-portal-search-' );
		$enabled_types = implode( ',', $types ?? array() );
		$portal_url    = $this->portal_search_base( $tag_slug );

		// PRIV-31 — say, before the visitor types, that Free records their searches.
		$pre_submit = Search_Notice::resolve( $input_id );

		?>
		<div class="dpma-document-search dpma-search" role="search">
			<form
				class="dpma-search-form"
				action=""
				method="get"
				data-dpma-tag="<?php echo esc_attr( $tag_slug ); ?>"
				<?php if ( '' !== $enabled_types ) : ?>
					data-dpma-type="<?php echo esc_attr( $enabled_types ); ?>"
				<?php endif; ?>
				<?php if ( '' !== $portal_url ) : ?>
					data-dpma-portal-base="<?php echo esc_attr( $portal_url ); ?>"
				<?php endif; ?>
			>
				<label for="<?php echo esc_attr( $input_id ); ?>" class="screen-reader-text">
					<?php esc_html_e( 'Search documentation', 'dantian-policy-management' ); ?>
				</label>
				<div class="dpma-search-input-wrapper">
					<input
						type="search"
						id="<?php echo esc_attr( $input_id ); ?>"
						name="dpma_search"
						value="<?php echo esc_attr( Search_Results::query() ); ?>"
						class="dpma-search-input"
						placeholder="<?php esc_attr_e( 'Search documentation...', 'dantian-policy-management' ); ?>"
						autocomplete="off"
						aria-describedby="<?php echo esc_attr( Search_Notice::describedby( $input_id . '-hint', $pre_submit ) ); ?>"
					/>
					<button type="submit" class="dpma-search-button" aria-label="<?php esc_attr_e( 'Search', 'dantian-policy-management' ); ?>">
						<svg width="20" height="20" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
							<path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/>
						</svg>
					</button>
				</div>
			<?php Search_Results::render_query_fields(); ?>
			<?php Search_Notice::render( $pre_submit, 'docsite', $input_id ); ?></form>
			<p id="<?php echo esc_attr( $input_id ); ?>-hint" class="screen-reader-text">
				<?php esc_html_e( 'Type to search. Results will appear below.', 'dantian-policy-management' ); ?>
			</p>
			<?php Search_Results::render( $tag_slug, $enabled_types, $portal_url ); ?>
		</div>
		<?php
	}

	/**
	 * Build the right-sidebar TOC and inject matching ids onto the body H2/H3
	 * headings in a single parse pass.
	 *
	 * Previously the TOC derived anchor slugs that were never written back onto
	 * the rendered headings, so every "On this page" link pointed at a
	 * non-existent id (WCAG 2.4.1, finding F-1). Building both from one pass
	 * guarantees the TOC href and the heading id agree. Headings that already
	 * carry an id keep it; derived slugs are de-duplicated (-2, -3, …). The pass
	 * itself is Document_Template::build_toc(), shared with the single template.
	 *
	 * @param string $content Rendered post content.
	 * @return array{content: string, headings: array<int, array{level: int, id: string, text: string}>}
	 */
	private function build_portal_toc( string $content ): array {
		// One derivation for both surfaces: it reserves every author-set id before
		// deriving any (so a derived slug cannot duplicate a later author id), skips
		// a body with no h2/h3, and holds the result in the object cache.
		return Document_Template::build_toc( $content );
	}

	// =========================================================================
	// Admin: portal category ordering field
	// =========================================================================

	/**
	 * Register admin hooks for the portal category Order field.
	 *
	 * @return void
	 */
	public function register_portal_category_order_admin_hooks(): void {
		$cat_tax = Content_Keys::document_category();

		add_action( "{$cat_tax}_add_form_fields", array( $this, 'render_portal_order_add_field' ) );
		add_action( "{$cat_tax}_edit_form_fields", array( $this, 'render_portal_order_edit_field' ), 10, 2 );
		add_action( "create_{$cat_tax}", array( $this, 'save_portal_order_meta' ) );
		add_action( "edited_{$cat_tax}", array( $this, 'save_portal_order_meta' ) );
		add_filter( "manage_edit-{$cat_tax}_columns", array( $this, 'add_portal_order_column' ) );
		add_filter( "manage_{$cat_tax}_custom_column", array( $this, 'render_portal_order_column' ), 10, 3 );
		add_filter( "manage_edit-{$cat_tax}_sortable_columns", array( $this, 'add_portal_order_sortable_column' ) );
		add_action( 'pre_get_terms', array( $this, 'order_terms_by_portal_order' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_portal_order_admin_script' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_portal_order_admin_style' ) );
		add_action( 'wp_ajax_dpma_save_category_portal_order', array( $this, 'ajax_save_category_portal_order' ) );
	}

	/**
	 * Render the Order field on the "Add new category" form.
	 *
	 * @return void
	 */
	public function render_portal_order_add_field(): void {
		?>
		<div class="form-field">
			<label for="dpma-portal-order"><?php esc_html_e( 'Portal order', 'dantian-policy-management' ); ?></label>
			<input type="number" name="dpma_portal_order" id="dpma-portal-order" value="0" min="0" step="1" class="dpma-portal-order-field" />
			<p><?php esc_html_e( 'Controls the display order of this category in the documentation portal sidebar. Lower numbers appear first. Leave at 0 to sort alphabetically.', 'dantian-policy-management' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render the Order field on the "Edit category" form.
	 *
	 * @param \WP_Term $term     Current term.
	 * @param string   $taxonomy Taxonomy slug.
	 * @return void
	 */
	public function render_portal_order_edit_field( \WP_Term $term, string $taxonomy ): void {
		$order = (int) get_term_meta( $term->term_id, 'dpma_portal_order', true );
		?>
		<tr class="form-field">
			<th scope="row">
				<label for="dpma-portal-order"><?php esc_html_e( 'Portal order', 'dantian-policy-management' ); ?></label>
			</th>
			<td>
				<input type="number" name="dpma_portal_order" id="dpma-portal-order" value="<?php echo esc_attr( $order ); ?>" min="0" step="1" class="dpma-portal-order-field" />
				<p class="description"><?php esc_html_e( 'Controls the display order of this category in the documentation portal sidebar. Lower numbers appear first. Leave at 0 to sort alphabetically.', 'dantian-policy-management' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Whether the current user holds the configured category taxonomy's edit_terms capability.
	 *
	 * @return bool
	 */
	private function can_edit_category_terms(): bool {
		$taxonomy = get_taxonomy( Content_Keys::document_category() );

		if ( false === $taxonomy ) {
			return false;
		}

		return current_user_can( $taxonomy->cap->edit_terms );
	}

	/**
	 * Save the portal order term meta.
	 *
	 * @param int $term_id Term ID.
	 * @return void
	 */
	public function save_portal_order_meta( int $term_id ): void {
		// The category taxonomy is configurable, so the gate is the configured
		// taxonomy's own edit_terms capability (the one core applied to the term
		// screen), not an assumed default 'manage_categories'.
		if ( ! $this->can_edit_category_terms() ) {
			return;
		}

		// The create_/edited_{$tax} hooks carry no nonce and no values. The field is
		// read through the reader that checks the nonce core's own Add / Edit Term
		// form carried (add-tag, or update-tag_{term_id}) before it returns anything.
		$order = Request::term_form_field( $term_id, 'dpma_portal_order' );
		if ( null === $order ) {
			return;
		}

		update_term_meta( $term_id, 'dpma_portal_order', absint( $order ) );
	}

	/**
	 * Add the Portal Order column to the category list table.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function add_portal_order_column( array $columns ): array {
		$columns['dpma_portal_order'] = __( 'Portal order', 'dantian-policy-management' );
		return $columns;
	}

	/**
	 * Make the Portal Order column sortable on the category list table (F-S4-05).
	 *
	 * The client re-sorts only the default view into the portal hierarchy; a
	 * header sort is the server's, so offering Portal order here lets the admin
	 * ask for that order through the same mechanism as Name or Count.
	 *
	 * @param array $columns Sortable columns (column => orderby).
	 * @return array
	 */
	public function add_portal_order_sortable_column( array $columns ): array {
		$columns['dpma_portal_order'] = 'dpma_portal_order';
		return $columns;
	}

	/**
	 * Map `orderby=dpma_portal_order` on the category taxonomy to the term meta.
	 *
	 * Hooked to pre_get_terms. The ordering clause is paired with a NOT EXISTS
	 * clause so a category that was never given a portal order (the portal reads
	 * it as 0) stays in the list instead of being dropped by the meta join.
	 *
	 * @param \WP_Term_Query $query The term query about to run.
	 * @return void
	 */
	public function order_terms_by_portal_order( \WP_Term_Query $query ): void {
		if ( 'dpma_portal_order' !== ( $query->query_vars['orderby'] ?? '' ) ) {
			return;
		}

		$taxonomies = (array) ( $query->query_vars['taxonomy'] ?? array() );
		if ( array( Content_Keys::document_category() ) !== array_values( $taxonomies ) ) {
			return;
		}

		$meta_query = $query->query_vars['meta_query'] ?? array();
		$meta_query = is_array( $meta_query ) ? $meta_query : array();

		$meta_query[] = array(
			'relation'                => 'OR',
			'dpma_portal_order_value' => array(
				'key'  => 'dpma_portal_order',
				'type' => 'UNSIGNED',
			),
			'dpma_portal_order_unset' => array(
				'key'     => 'dpma_portal_order',
				'compare' => 'NOT EXISTS',
			),
		);

		$query->query_vars['meta_query'] = $meta_query; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Term-meta ORDER BY for one taxonomy's admin list, only when that list is sorted by portal order.
		$query->query_vars['orderby']    = 'dpma_portal_order_value';
	}

	/**
	 * Render the Portal Order column as an inline-editable number input.
	 * Changes are saved via AJAX on blur/change without a page reload.
	 *
	 * @param string $content Column content.
	 * @param string $column  Column name.
	 * @param int    $term_id Term ID.
	 * @return string
	 */
	public function render_portal_order_column( string $content, string $column, int $term_id ): string {
		if ( 'dpma_portal_order' !== $column ) {
			return $content;
		}

		$order = (int) get_term_meta( $term_id, 'dpma_portal_order', true );
		$nonce = wp_create_nonce( 'dpma_save_portal_order_' . $term_id );

		// F-S4-08 — every row's input is named for its category, not just
		// "Portal order", so a screen-reader user tabbing down the column knows
		// which one they are in. The list table has already loaded the term.
		$name = get_term_field( 'name', $term_id, Content_Keys::document_category() );
		$name = is_string( $name ) ? $name : '';

		// no-js-path: GET the term's edit screen, where the same dpma_portal_order is a named field saved by the edit-term form (save_portal_order_meta).
		return sprintf(
			'<input type="number" class="dpma-portal-order-input" data-term-id="%1$d" data-nonce="%2$s" value="%3$d" min="0" step="1" aria-label="%4$s"> <span class="dpma-portal-order-status" aria-live="polite"></span>',
			$term_id,
			esc_attr( $nonce ),
			$order,
			esc_attr(
				'' !== $name
					/* translators: %s: document category name */
					? sprintf( __( 'Portal order for %s', 'dantian-policy-management' ), $name )
					: __( 'Portal order', 'dantian-policy-management' )
			)
		);
	}

	/**
	 * AJAX handler: save portal order for a category term.
	 * Hooked to wp_ajax_dpma_save_category_portal_order.
	 *
	 * @return void
	 */
	public function ajax_save_category_portal_order(): void {
		// Only the term id is read ahead of the nonce, because the nonce action
		// is scoped to it. Every other field is read after the checks below.
		$term_id = isset( $_POST['term_id'] ) && is_scalar( $_POST['term_id'] ) ? absint( wp_unslash( $_POST['term_id'] ) ) : 0;

		// Nonce before the term-id early return: with the order reversed, a
		// missing term id answered differently from a bad nonce, so an
		// unauthenticated probe could tell the two apart.
		check_ajax_referer( 'dpma_save_portal_order_' . $term_id, 'nonce' );

		if ( ! $this->can_edit_category_terms() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		// Object-level check, not just the capability class. The term-form path
		// this mirrors gets its term already resolved by core before
		// `edited_{$tax}` fires — the AJAX path has no such guarantee, so
		// without this a user who legitimately manages one taxonomy could write
		// plugin meta onto terms in any other. `edit_term` is the meta cap that
		// resolves through the term's own taxonomy capabilities.
		$term = $term_id ? get_term( $term_id, Content_Keys::document_category() ) : null;

		if ( ! $term instanceof \WP_Term ) {
			wp_send_json_error( array( 'message' => __( 'Invalid term.', 'dantian-policy-management' ) ) );
		}

		if ( ! current_user_can( 'edit_term', $term_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		if ( ! isset( $_POST['order'] ) || ! is_scalar( $_POST['order'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid order.', 'dantian-policy-management' ) ) );
		}

		$order = absint( wp_unslash( $_POST['order'] ) );

		update_term_meta( $term_id, 'dpma_portal_order', $order );

		wp_send_json_success( array( 'order' => $order ) );
	}

	/**
	 * Enqueue the inline-edit JS for the portal order column on the category admin list.
	 * Hooked to admin_enqueue_scripts.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_portal_order_admin_script( string $hook ): void {
		if ( 'edit-tags.php' !== $hook ) {
			return;
		}

		$taxonomy = Request::get_key( 'taxonomy' );
		$cat_tax  = Content_Keys::document_category();

		if ( $taxonomy !== $cat_tax ) {
			return;
		}

		// F2-10 — the ~100-line JS program that used to be composed here as a PHP
		// string now lives in assets/js/admin/portal-order.js.
		//
		// wp_add_inline_script() was the correct API (not a raw <script>
		// literal), but the consequences were real: ESLint never saw the code,
		// so the project's JS standards went unenforced on the single largest
		// body of JS in the plugin — moving it surfaced 30 violations
		// immediately, including a nested ternary that also mis-sorted accented
		// category names. It was invisible to build-modules, and it used
		// esc_js()-interpolated translations rather than the config-object
		// pattern every other DPMA script uses.
		//
		// A Script Module since F-S4-10, registered in
		// Plugin::register_script_modules(), so it imports the shared fetch
		// helper instead of carrying a classic-script twin of withDeadline().
		Plugin::enqueue_module( 'dpma-portal-order-admin' );

		// Config travels as a JSON data island (read by id), not a
		// wp_localize_script() global — the same contract every other DPMA
		// script reads (audit 2026-10-06, JS26-F3-13). Printed in the footer,
		// ahead of the module tags (priority 1), and modules run deferred.
		add_action(
			'admin_print_footer_scripts',
			static function () {
				if ( ! Plugin::module_enqueued( 'dpma-portal-order-admin' ) ) {
					return;
				}
				Json_Island::print(
					'dpma-portal-order-config',
					array(
						'ajaxUrl' => admin_url( 'admin-ajax.php' ),
						'i18n'    => array(
							'saving' => __( 'Saving…', 'dantian-policy-management' ),
							'saved'  => __( 'Saved ✓', 'dantian-policy-management' ),
							'error'  => __( 'Error', 'dantian-policy-management' ),
							'sessionExpired' => __( 'Your session has expired. Reload the page and try again.', 'dantian-policy-management' ),
						),
					)
				);
			},
			1
		);
	}

	/**
	 * Enqueue the inline CSS for the portal Order fields on the category screens.
	 * Hooked to admin_enqueue_scripts.
	 *
	 * Runs on the term list/add screen (the inline-edit column and the add-form
	 * field) AND the term edit screen, which carries the same number field but
	 * not the script — so the style cannot live in the script method, which
	 * returns early off the list screen (F-S35-06).
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue_portal_order_admin_style( string $hook ): void {
		if ( 'edit-tags.php' !== $hook && 'term.php' !== $hook ) {
			return;
		}

		$taxonomy = Request::get_key( 'taxonomy' );
		$cat_tax  = Content_Keys::document_category();

		if ( $taxonomy !== $cat_tax ) {
			return;
		}

		// OOS-CSS-03 — routed here from `/refactor css` (2026-08-14) because it
		// is PHP-coupled, not merely out of scope for that pass: these classes
		// are styled in no stylesheet, and no CSS bundle is guaranteed on the
		// term-edit screen, so moving the rules to a stylesheet without an
		// enqueue would have deleted the styling outright.
		//
		// A registered handle with no src is the documented WP way to ship
		// inline CSS without a raw <style> tag.
		//
		// The status text also moves 11px -> 12px: sub-12px contradicts this
		// codebase's own documented floor (CSS audit L-3), and it is
		// text a screen reader announces via aria-live but a low-vision user
		// has to read.
		$portal_order_css = '.dpma-portal-order-input{width:55px;text-align:center}'
			. '.dpma-portal-order-status{font-size:12px}'
			. '.dpma-portal-order-field{inline-size:60px}';

		wp_register_style( 'dpma-portal-order-admin', false, array(), DPMA_VERSION );
		wp_enqueue_style( 'dpma-portal-order-admin' );
		wp_add_inline_style( 'dpma-portal-order-admin', $portal_order_css );
	}

	// =========================================================================
	// Shortcode configuration validation (2E-006)
	// =========================================================================

	/**
	 * Meta key storing the shortcode config warnings found on this post's
	 * last save (2E-006) — read back by maybe_show_shortcode_config_notice()
	 * to render an editor-only admin notice. Never used to rewrite the post.
	 */
	private const SHORTCODE_CONFIG_WARNINGS_META = '_dpma_shortcode_config_warnings';

	/**
	 * Hooked on `save_post` (registered in class-shortcodes.php constructor):
	 * scan the saved content for [dpma_docs] / [dpma_faq] usages missing a
	 * required attribute and tell the author now, instead of the visitor
	 * discovering a blank published page (2E-006).
	 *
	 * Read-only with respect to the post itself: findings are recorded via
	 * update_post_meta()/delete_post_meta(), never wp_update_post(), so this
	 * cannot re-enter save_post — see wordpress.md "Hooked Write Handlers —
	 * Guard Against Re-Entry".
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @return void
	 */
	public function check_required_shortcode_attributes( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		$content  = (string) $post->post_content;
		$warnings = array_merge(
			$this->find_docs_shortcode_warnings( $content ),
			$this->find_faq_shortcode_warnings( $content )
		);

		if ( empty( $warnings ) ) {
			delete_post_meta( $post_id, self::SHORTCODE_CONFIG_WARNINGS_META );
			return;
		}

		update_post_meta( $post_id, self::SHORTCODE_CONFIG_WARNINGS_META, $warnings );
	}

	/**
	 * F2-09 — the ONE parser for `tag=` on `[dpma_docs]`.
	 *
	 * The two map-maintenance paths used a hand-rolled pattern that REQUIRED
	 * the value to be quoted. WordPress's own parser accepts
	 * `[dpma_docs tag=guides]` unquoted and `do_shortcode()` renders it
	 * perfectly — so an author using that form got a working portal landing
	 * page whose map entry was never written. portal_expected_rules() then
	 * produced no rule, register_portal_rewrite_rules() registered nothing, and
	 * every clean document URL fell through to the plain permalink or 404'd.
	 * Because portal_doc_url() degrades silently to get_permalink(), the
	 * symptom is "the portal layout randomly stops applying", not an error.
	 *
	 * This file already parsed it correctly about 40 lines further down, in
	 * find_docs_shortcode_warnings(). Two ways to do one thing in one file is
	 * how they drift; now there is one and all three callers use it.
	 *
	 * @param string $content Post content to scan.
	 * @return array<int,string> Sanitised tag slugs, document order, de-duplicated.
	 */
	private function extract_docs_shortcode_tags( string $content ): array {
		if ( '' === $content || ! has_shortcode( $content, 'dpma_docs' ) ) {
			return array();
		}

		$tags    = array();
		$pattern = '/' . get_shortcode_regex( array( 'dpma_docs' ) ) . '/';

		if ( preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$atts = shortcode_parse_atts( $match[3] );
				$raw  = is_array( $atts ) ? (string) ( $atts['tag'] ?? '' ) : '';
				$slug = sanitize_title( $raw );

				if ( '' !== $slug ) {
					$tags[ $slug ] = $slug;
				}
			}
		}

		return array_values( $tags );
	}

	/**
	 * Find [dpma_docs] usages in $content missing the required "tag" attribute.
	 *
	 * Uses WordPress's own shortcode parser (get_shortcode_regex() +
	 * shortcode_parse_atts()) rather than a hand-rolled pattern, so nested
	 * quoting / attribute order is parsed exactly as do_shortcode() itself
	 * would parse it.
	 *
	 * Returns warning codes, not text: the result is persisted in post meta and
	 * shown later to whichever editor opens the post, so the text is translated in
	 * the viewer's locale at render time (see shortcode_warning_message()).
	 *
	 * @param string $content Post content.
	 * @return string[] One warning code per misconfigured [dpma_docs] usage.
	 */
	private function find_docs_shortcode_warnings( string $content ): array {
		if ( ! has_shortcode( $content, 'dpma_docs' ) ) {
			return array();
		}

		$warnings = array();
		$pattern  = '/' . get_shortcode_regex( array( 'dpma_docs' ) ) . '/';

		if ( preg_match_all( $pattern, $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$shortcode_atts = shortcode_parse_atts( $match[3] );
				$tag            = is_array( $shortcode_atts ) ? (string) ( $shortcode_atts['tag'] ?? '' ) : '';

				if ( '' === trim( $tag ) ) {
					$warnings[] = 'docs_missing_tag';
				}
			}
		}

		return $warnings;
	}

	/**
	 * Render an editor-only admin notice enumerating shortcode config
	 * warnings stored on the post currently being edited (2E-006). Read-only
	 * — never touches post_content.
	 *
	 * @return void
	 */
	public function maybe_show_shortcode_config_notice(): void {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base ) {
			return;
		}

		$post_id = Request::get_id( 'post' );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$warnings = get_post_meta( $post_id, self::SHORTCODE_CONFIG_WARNINGS_META, true );
		if ( empty( $warnings ) || ! is_array( $warnings ) ) {
			return;
		}

		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Dantian Policy Management — shortcode configuration:', 'dantian-policy-management' ) . '</strong></p><ul>';
		foreach ( $warnings as $warning ) {
			echo '<li>' . esc_html( $this->shortcode_warning_message( (string) $warning ) ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Translate a stored shortcode config warning into the viewer's language.
	 *
	 * Warnings are stored as codes. A value that is not a known code is text a
	 * producer stored and is shown as it was saved.
	 *
	 * @param string $warning Stored warning code or text.
	 * @return string
	 */
	private function shortcode_warning_message( string $warning ): string {
		switch ( $warning ) {
			case 'docs_missing_tag':
				return __( '[dpma_docs] is missing its required "tag" attribute, e.g. [dpma_docs tag="my-product"] — visitors who are not editors will see a blank page.', 'dantian-policy-management' );
			case 'faq_missing_id':
				return __( '[dpma_faq] is missing its required "id" attribute, e.g. [dpma_faq id="123"] — visitors who are not editors will see a blank page.', 'dantian-policy-management' );
			default:
				return $warning;
		}
	}
}
