<?php
/**
 * Shortcodes — Hub rendering
 *
 * Extracted from class-shortcodes.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

// The one reader of `dpma_document_list_max` (F-S52-02); loaded here so a host of this trait finds it.
require_once __DIR__ . '/class-document-list-ceiling.php';

trait Shortcodes_Hub_Trait {
	/**
	 * Flush hub document-count transients for any post of the document CPT.
	 *
	 * @param int $post_id Post ID.
	 */
	public function invalidate_hub_count_cache( int $post_id ): void {
		$document_cpt = Content_Keys::document();
		if ( get_post_type( $post_id ) !== $document_cpt ) {
			return;
		}

		// 2026-05-07 perf refactor (M-4): replaced two `LIKE`-DELETE
		// queries against the wp_options table with a version-bump
		// pattern that mirrors the `dpma_search_cache_version`
		// precedent in class-rest-api.php. Readers prefix every hub
		// transient key with the version int; bumping the int strands
		// every previously-stored transient (it expires naturally on
		// its TTL or is reaped by WP). Old `LIKE`-DELETE was a full
		// wp_options table scan twice per document save; the version
		// bump is a single options write.
		self::bump_hub_cache_version();
	}

	/**
	 * Drop the hub, KB and portal caches after a document write, but only when the write
	 * can change what a visitor sees (S56-01).
	 *
	 * Every cached reader lists `post_status => publish`, so saving a draft, an auto-draft
	 * or an autosave changes nothing they hold. The bump runs when the document is
	 * published after the write, or WAS published before it (publish to draft, pending,
	 * private or trash), which is what stops an unpublished document staying listed.
	 * Hooked to `wp_after_insert_post`, which fires after the terms and meta are saved,
	 * for REST, the classic editor and `wp_publish_post()` alike.
	 *
	 * @param int           $post_id     Post ID.
	 * @param \WP_Post      $post        Post after the write.
	 * @param bool          $update      Whether this updated an existing post.
	 * @param \WP_Post|null $post_before Post before the write, null on a fresh insert.
	 * @return void
	 */
	public function invalidate_caches_after_insert( int $post_id, \WP_Post $post, bool $update, ?\WP_Post $post_before = null ): void {
		if ( Content_Keys::document() !== $post->post_type ) {
			return;
		}

		if ( 'publish' !== $post->post_status && ! ( $post_before instanceof \WP_Post && 'publish' === $post_before->post_status ) ) {
			return;
		}

		self::bump_hub_cache_version();
		self::bump_portal_type_version();
	}

	/**
	 * Drop the hub caches after a published document is deleted outright.
	 *
	 * A delete leaves `publish` with no status transition, so neither
	 * `wp_after_insert_post` nor `trashed_post` sees it: `wp_trash_post()` falls
	 * through to a force delete when EMPTY_TRASH_DAYS is 0, and REST `force=true`
	 * and WP-CLI reach it too. The cached document map would keep naming the ID, and
	 * an administrator's box would print its heading with no row under it.
	 *
	 * Hooked to `deleted_post`, not `before_delete_post`: a render between the two
	 * would re-cache the ID under the new version. The post is handed over by the
	 * hook, because the row is gone by now.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    The post as it was deleted.
	 * @return void
	 */
	public function invalidate_hub_after_delete( $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && Content_Keys::document() === $post->post_type && 'publish' === $post->post_status ) {
			self::bump_hub_cache_version();
		}
	}

	/**
	 * Drop the hub caches when a document category or type term is deleted.
	 *
	 * The cached document map buckets documents under term IDs, and the hub plan
	 * skips a bucket whose term the per-request order map lacks. Without this bump,
	 * a deleted category's documents appear nowhere for the map's lifetime, and the
	 * tab goes with it when that was the type's only category; deleting a type does
	 * the same to the untyped tab. Other taxonomies, tags included, are not listed
	 * by the hub.
	 *
	 * Hooked to `delete_term` (term ID, term taxonomy ID, taxonomy).
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return void
	 */
	public function invalidate_hub_on_listing_term_delete( $term_id, $tt_id, $taxonomy ): void {
		if ( Content_Keys::document_category() === $taxonomy || Content_Keys::document_type() === $taxonomy ) {
			self::bump_hub_cache_version();
		}
	}

	/**
	 * Increment the hub-cache version, invalidating every previously-
	 * stored hub transient at once. Called from wp_after_insert_post /
	 * trashed_post / deleted_post / delete_term via invalidate_caches_after_insert(),
	 * invalidate_hub_count_cache(), invalidate_hub_after_delete() and
	 * invalidate_hub_on_listing_term_delete().
	 *
	 * @return void
	 */
	public static function bump_hub_cache_version(): void {
		$current = (int) get_option( self::HUB_CACHE_VERSION_OPTION, 1 );
		update_option( self::HUB_CACHE_VERSION_OPTION, $current + 1, false );
	}

	/**
	 * Get the current hub-cache version (read-side companion to the
	 * bump in invalidate_hub_count_cache). Cache keys are prefixed with
	 * this so a bump renders every prior transient unreachable.
	 *
	 * @return int
	 */
	public static function get_hub_cache_version(): int {
		return (int) get_option( self::HUB_CACHE_VERSION_OPTION, 1 );
	}

	/**
	 * Render the Document Hub
	 *
	 * Structure: Search > Tabs (by document type) > Category boxes (by child category) > Documents
	 * Matches the existing GenerateBlocks layout but is fully independent.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_hub( array $atts = array() ): string {
		// F-2: batch-prime the page-scoped option reads below (get_hub_cache_version,
		// render_popular_documents, should_track_view_user_id) in one query instead of
		// one uncached SELECT per key. WP 6.4+ (plugin floor is 6.7).
		wp_prime_option_caches(
			array(
				'dpma_hub_cache_version',
				'dpma_popular_exclude_ack_required',
				'dpma_view_log_user_id',
			)
		);

		$atts = shortcode_atts(
			array(
				'show_obligations'     => 'true', // 2E-001 / FREE #4: viewer's outstanding-acknowledgements band, leads the hub.
				'show_search'          => 'true',
				'show_tabs'            => 'true',
				'show_recent'          => 'true',
				'show_popular'         => 'true',
				'show_recently_viewed' => 'true',
				'popular_count'        => 5,
				'recent_count'         => 5,
				'initial_show'         => 5, // Rows per category box before its "View all" link (PERF-F3); 0 = heading + link only.
				// RF-03: document_type term slugs, selecting + ordering the hub TABS
				// (order matters). Tabs used to be keyed on document_category PARENT
				// terms; re-keyed to document_type so a typed-but-uncategorised
				// document still has a tab to live in. The legacy default below is
				// tolerated against document_type's singular default slugs (policy,
				// procedure, guide, form — see
				// Activator::seed_default_terms()) via
				// match_hub_type_terms()'s slug/singular/name matching. Any attr
				// entry that matches no document_type term is ignored; if NOTHING
				// matches, every visible document_type term is shown instead (name
				// ASC) so this attr can never yield an empty hub.
				'doc_types'            => 'policies,procedures,guides,forms',
				'tag'                  => '', // Optional comma-separated tag slugs — constrains search to docs with ALL listed tags.
			),
			$atts,
			'dpma_hub'
		);

		// Sanitize tag scope for the search form (R-4 restoration).
		$hub_tag_scope = '';
		if ( '' !== $atts['tag'] ) {
			$hub_tag_parts = array_filter( array_map( 'sanitize_title', array_map( 'trim', explode( ',', (string) $atts['tag'] ) ) ) );
			$hub_tag_scope = implode( ',', $hub_tag_parts );
		}

		// Enqueue the Document Hub assets
		$this->enqueue_hub_assets();

		// F-S8-08: the hub is a shortcode, so a page can hold more than one. Every
		// id it prints (search input + hint, tabs, panels, the recently-viewed box)
		// derives from this one per-render prefix; fixed ids made a second hub's
		// aria-controls / aria-labelledby / label[for] resolve to the first hub.
		$hub_id = wp_unique_id( 'dpma-hub-' );

		// Get category taxonomy - grouping WITHIN each type tab (RF-03), not the tabs themselves.
		//
		// E3: only the configured key is probed. Bare legacy names are never
		// registered once the content keys are prefixed, so there is no fallback list.
		$category_tax = Content_Keys::document_category();

		if ( ! taxonomy_exists( $category_tax ) ) {
			return '<p>' . esc_html__( 'Document category taxonomy not found.', 'dantian-policy-management' ) . '</p>';
		}

		// RF-03: document_type is what drives the hub TABS now (re-keyed from
		// document_category parent terms — see the `doc_types` comment above and
		// match_hub_type_terms()) so a typed-but-uncategorised document always has
		// a tab to sit under.
		$type_tax = Content_Keys::document_type();

		if ( ! taxonomy_exists( $type_tax ) ) {
			return '<p>' . esc_html__( 'Document type taxonomy not found.', 'dantian-policy-management' ) . '</p>';
		}

		// S71-02: the type terms, the tab candidates and the panels only feed the tab
		// strip, so `show_tabs="false"` skips them (and the document walk inside
		// render_hub_panels()). The missing-taxonomy messages above print either way.
		$hub_panels = array();
		if ( 'true' === $atts['show_tabs'] ) {
			$all_type_terms = get_terms(
				array(
					'taxonomy'   => $type_tax,
					'hide_empty' => false,
				)
			);
			if ( is_wp_error( $all_type_terms ) ) {
				$all_type_terms = array();
			}

			// Respect the same tab-hiding term meta the category tabs used to honour,
			// now read on document_type terms.
			$all_type_terms = array_values(
				array_filter(
					$all_type_terms,
					function ( $term ) {
						return ! get_term_meta( $term->term_id, '_dpma_hub_tab_hidden', true );
					}
				)
			);

			// Resolve `doc_types` into ordered document_type terms, tolerating the
			// legacy document_category-style slugs the shortcode's own default carries.
			$type_slugs      = array_filter( array_map( 'trim', explode( ',', $atts['doc_types'] ) ) );
			$candidate_types = $this->match_hub_type_terms( $type_slugs, $all_type_terms );

			// RF-03 (formerly F-DUALITY approach B, now keyed on document_type instead
			// of document_category): a published+visible document that carries no
			// document_type term at all has no type tab to live in — it was only
			// findable via search. Append a single synthetic "Other (no type)"
			// candidate tab — kept below only when its panel actually produces
			// content (see render_hub_panels()) — so nothing published and visible
			// is ever unbrowsable.
			//
			// F-4 (UXR-02): not labelled "Uncategorised", so it reads distinctly from
			// the in-tab "No category" box (render_hub_type_uncategorised_box()) —
			// both used the same literal "Uncategorised" label though they mean
			// different things (no type at all, vs typed-but-no-category). FREE-L12
			// (C3): the label is the shared untyped-bucket label, the same one the
			// Documents list's type filter and the suggestion role matrix show. The
			// internal slug/property names below stay `uncategorised` — they are
			// identifiers, never shown to a visitor.
			$uncategorised_tab                     = new \stdClass();
			$uncategorised_tab->term_id            = 0;
			$uncategorised_tab->slug               = 'dpma-uncategorised';
			$uncategorised_tab->name               = Content_Keys::untyped_label();
			$uncategorised_tab->dpma_uncategorised = true;
			$candidate_types[]                     = $uncategorised_tab;

			// PERF-F1: render panels first, derive the tab strip from what actually
			// produced content. A type's own visible-document query already answers
			// "does it have anything to show", so the separate existence probe this
			// used to run first (type_has_visible_documents() / has_visible_untyped_
			// documents() — a 20-doc sample query plus 2 wp_options transient writes,
			// per type, per role, on every cold render) is redundant with the panel
			// render itself and has been removed. Rendered markup/DOM order is
			// unchanged below — only the order in which it is computed.
			$hub_panels = $this->render_hub_panels( $candidate_types, $type_tax, $category_tax, max( 0, (int) $atts['initial_show'] ) );
		}
		$tab_types = array_column( $hub_panels, 'type' );

		$popular_range = $this->get_popular_range();

		ob_start();

		// XD-php-008 — progressive enhancement. The type panels and the "extra"
		// document rows are rendered VISIBLE, so a reader without JavaScript (or
		// before the script has run) can reach every document. The page is marked
		// JS-capable by assets/js/hub/js-marker.js (handle dpma-hub-js-marker),
		// inlined in <head> on a src-less handle by Plugin::enqueue_head_marker()
		// so it runs before first paint: hub.css then hides the inactive panels
		// and extra rows from the first frame, and the hub scripts take over after
		// hydration. Without JavaScript the classes are never set and nothing is
		// hidden. The file also revokes each class unless its module has marked
		// the page ready by `load` (at once on a failed module fetch), so a module
		// that never loads leaves every row and panel reachable. It is enqueued by the enqueue-time
		// shortcode pass and, for a programmatic do_shortcode(), by
		// enqueue_hub_assets().
		?>
		<div class="dpma-hub" role="region" aria-label="<?php esc_attr_e( 'Document Hub', 'dantian-policy-management' ); ?>">

			<?php if ( $atts['show_obligations'] === 'true' ) : ?>
				<?php echo wp_kses( $this->render_hub_obligation_band(), dpma_kses_allowed() ); ?>
			<?php endif; ?>

			<?php if ( $atts['show_search'] === 'true' ) : ?>
				<?php echo wp_kses( $this->render_hub_search( $hub_tag_scope, $hub_id ), dpma_kses_allowed() ); ?>
			<?php endif; ?>

			<?php
				// UXR-010: when the only tab that produced content is the
				// synthetic "Other (no type)" bucket (see the RF-03/F-4
				// comment above), a tab strip is not real navigation — it is
				// one unlabelled destination masquerading as a choice. Render
				// that panel's content directly, with no tab chrome and no
				// Interactivity store, instead of a single-tab strip. The
				// bucket's label itself stays exactly as resolved by F-4 and
				// FREE-L12 — only the strip is suppressed here.
				$dpma_single_synthetic_tab = ( 1 === count( $tab_types )
					&& isset( $tab_types[0]->dpma_uncategorised )
					&& $tab_types[0]->dpma_uncategorised );
			?>
			<?php if ( $atts['show_tabs'] === 'true' && $dpma_single_synthetic_tab ) : ?>
				<?php $dpma_single_panel = reset( $hub_panels ); ?>
				<div class="dpma-tabs-container">
					<?php echo wp_kses( $dpma_single_panel['html'], dpma_kses_allowed() ); ?>
				</div>
			<?php elseif ( $atts['show_tabs'] === 'true' && ! empty( $tab_types ) ) : ?>
				<?php
				// Tabs are an Interactivity API store (dpma/tabs, assets/js/frontend/tabs.js): the
				// region holds the active panel id; each tab/panel derives its state by comparing
				// the inherited activeId to its own panelId. Enqueue the store and seed the initial
				// activeId to the first panel (matches the SSR aria-selected).
				Plugin::enqueue_module( 'dpma-tabs' );
				$dpma_first_type    = reset( $tab_types );
				$dpma_initial_panel = $hub_id . '-panel-' . $dpma_first_type->slug;
				?>
				<div class="dpma-tabs-container" data-opened-tab="1" data-wp-interactive="dpma/tabs" data-wp-context="<?php echo esc_attr( wp_json_encode( array( 'activeId' => $dpma_initial_panel ) ) ); ?>">
					<?php echo wp_kses( $this->render_hub_tabs_menu( $tab_types, $hub_id ), dpma_kses_allowed() ); ?>
					<?php echo wp_kses( $this->render_hub_tabs_content_by_type( $hub_panels, $hub_id ), dpma_kses_allowed() ); ?>
				</div>
			<?php elseif ( $atts['show_tabs'] === 'true' && empty( $tab_types ) && ! is_user_logged_in() ) : ?>
				<?php
				// F-3: with no type tabs resolved (nothing visible to an
				// anonymous visitor), the hub used to render empty chrome with
				// no explanation. Reuse the shared F-GATE-VOICES login gate
				// (render_login_gate() — defined in Shortcodes_Saved_Items_Trait,
				// composed onto the same Shortcodes class as this trait) so the
				// state matches every other frontend shortcode's logged-out
				// messaging instead of inventing new copy. A logged-in visitor
				// with genuinely no visible documents is unaffected — $tab_types
				// being empty for them still falls through to no tabs rendering,
				// which is the pre-existing (unchanged) behaviour for that case.
				?>
				<?php echo wp_kses( $this->render_login_gate( __( 'Please log in to view documents available to you.', 'dantian-policy-management' ) ), dpma_kses_allowed() ); ?>
			<?php endif; ?>

			<div class="dpma-hub-sidebar-grid">
				<?php if ( $atts['show_popular'] === 'true' ) : ?>
					<?php echo wp_kses( $this->render_popular_documents( (int) $atts['popular_count'], $popular_range ), dpma_kses_allowed() ); ?>
				<?php endif; ?>

				<?php if ( $atts['show_recent'] === 'true' ) : ?>
					<?php echo wp_kses( $this->render_recent_documents( (int) $atts['recent_count'] ), dpma_kses_allowed() ); ?>
				<?php endif; ?>

				<?php if ( $atts['show_recently_viewed'] === 'true' && $this->recently_viewed_available() ) : ?>
					<div class="dpma-hub-recently-viewed" id="<?php echo esc_attr( $hub_id . '-recently-viewed' ); ?>" aria-label="<?php esc_attr_e( 'Recently Viewed Documents', 'dantian-policy-management' ); ?>">
						<h2>
							<?php dpma_icon( 'visibility' ); ?>
							<?php esc_html_e( 'Recently Viewed', 'dantian-policy-management' ); ?>
						</h2>
						<?php // PF-F10-3: the box reserves five entry rows in hub.css; the skeleton fills them and "Loading…" is spoken, not drawn, so the placeholder is exactly the reserved height. ?>
						<p class="dpma-recently-viewed-loading screen-reader-text"><?php esc_html_e( 'Loading…', 'dantian-policy-management' ); ?></p>
						<div class="dpma-recently-viewed-skeleton" aria-hidden="true">
							<div class="dpma-skeleton dpma-skeleton-text dpma-skeleton-text--long"></div>
							<div class="dpma-skeleton dpma-skeleton-text dpma-skeleton-text--medium"></div>
							<div class="dpma-skeleton dpma-skeleton-text dpma-skeleton-text--long"></div>
							<div class="dpma-skeleton dpma-skeleton-text dpma-skeleton-text--medium"></div>
							<div class="dpma-skeleton dpma-skeleton-text dpma-skeleton-text--long"></div>
						</div>
					</div>
				<?php endif; ?>
			</div>

		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Resolve the `doc_types` attr into an ordered, deduped list of document_type
	 * terms (RF-03). Historically `doc_types` held document_category PARENT
	 * slugs (the legacy default `policies,procedures,guides,forms`); tabs are now
	 * keyed to document_type terms, whose shipped defaults are singular
	 * (`policy`, `procedure`, `guide`, `form` — see
	 * Activator::seed_default_terms()). Existing installs/content
	 * still pass the old plural slugs, so each attr entry is matched, in order:
	 *   1. an exact slug match against a document_type term,
	 *   2. a naive-singular slug match (`policies` → `policy`, `guides` → `guide`
	 *      — see naive_singular_slug()),
	 *   3. a case-insensitive name match against the raw or singularised value.
	 * Matched terms render in attr order; any remaining unmatched visible type
	 * term is appended afterwards (name ASC). If NOTHING in the attr matches any
	 * term, every term in $all_type_terms is returned instead (name ASC) so the
	 * legacy default attr can never yield an empty hub.
	 *
	 * @param string[]   $type_slugs     Raw `doc_types` attr entries, trimmed.
	 * @param \WP_Term[] $all_type_terms Visible, non-hidden document_type terms.
	 * @return \WP_Term[] Ordered, deduped list — every term in $all_type_terms exactly once.
	 */
	private function match_hub_type_terms( array $type_slugs, array $all_type_terms ): array {
		if ( empty( $all_type_terms ) ) {
			return array();
		}

		$by_slug       = array();
		$by_name_lower = array();
		foreach ( $all_type_terms as $term ) {
			$by_slug[ $term->slug ]                    = $term;
			$by_name_lower[ strtolower( $term->name ) ] = $term;
		}

		$matched  = array();
		$used_ids = array();

		foreach ( $type_slugs as $slug ) {
			if ( '' === $slug ) {
				continue;
			}

			$slug_lower = strtolower( $slug );
			$singular   = $this->naive_singular_slug( $slug_lower );

			$candidate = null;
			if ( isset( $by_slug[ $slug ] ) ) {
				$candidate = $by_slug[ $slug ];
			} elseif ( isset( $by_slug[ $singular ] ) ) {
				$candidate = $by_slug[ $singular ];
			} elseif ( isset( $by_name_lower[ $slug_lower ] ) ) {
				$candidate = $by_name_lower[ $slug_lower ];
			} elseif ( isset( $by_name_lower[ $singular ] ) ) {
				$candidate = $by_name_lower[ $singular ];
			}

			if ( $candidate && ! isset( $used_ids[ $candidate->term_id ] ) ) {
				$matched[]                       = $candidate;
				$used_ids[ $candidate->term_id ] = true;
			}
		}

		// Nothing in the attr matched anything — fall back to ALL visible types
		// (name ASC) so the legacy default attr can never yield an empty hub.
		if ( empty( $matched ) ) {
			$fallback = $all_type_terms;
			usort(
				$fallback,
				function ( $a, $b ) {
					return strcasecmp( $a->name, $b->name );
				}
			);
			return $fallback;
		}

		// Append any remaining unmatched visible types, name ASC.
		$remaining = array_values(
			array_filter(
				$all_type_terms,
				function ( $term ) use ( $used_ids ) {
					return ! isset( $used_ids[ $term->term_id ] );
				}
			)
		);
		usort(
			$remaining,
			function ( $a, $b ) {
				return strcasecmp( $a->name, $b->name );
			}
		);

		return array_merge( $matched, $remaining );
	}

	/**
	 * Naive English singularisation for legacy `doc_types` slug matching
	 * (RF-03) — handles the two pluralisation patterns the shortcode's own
	 * legacy default relies on: `-ies` → `-y` (`policies` → `policy`) and a
	 * bare trailing `-s` (`procedures` → `procedure`, `guides` → `guide`,
	 * `forms` → `form`). Deliberately narrow — not a general English
	 * singulariser, only the patterns document-type slugs actually use.
	 *
	 * @param string $slug Lowercase slug fragment.
	 * @return string Singularised candidate ($slug unchanged if neither pattern applies).
	 */
	private function naive_singular_slug( string $slug ): string {
		if ( strlen( $slug ) > 3 && 'ies' === substr( $slug, -3 ) ) {
			return substr( $slug, 0, -3 ) . 'y';
		}
		if ( strlen( $slug ) > 1 && 's' === substr( $slug, -1 ) ) {
			return substr( $slug, 0, -1 );
		}
		return $slug;
	}

	/**
	 * Whether the "Recently Viewed" panel can populate for the current user.
	 *
	 * 2E-001: the /recently-viewed endpoint filters view logs by the current
	 * user's ID, but View_Counter anonymises every view to user_id=0 unless the
	 * `dpma_view_log_user_id` identity-tracking option is on (default off). With
	 * identity tracking off the panel can therefore never populate — it renders a
	 * permanent "No recently viewed documents." to a user who just viewed two.
	 * Suppress the panel server-side rather than ship a dead-by-default feature.
	 *
	 * OOS-PHP-20: View_Counter writes no view-log row at all while view logging
	 * (`dpma_enable_view_logging`, default on — the same default it reads) is off,
	 * so the panel needs that switch too, or it shows a list frozen at whatever
	 * was logged before logging was switched off.
	 *
	 * @return bool
	 */
	private function recently_viewed_available(): bool {
		return is_user_logged_in()
			&& (bool) get_option( 'dpma_enable_view_logging', true )
			&& (bool) get_option( 'dpma_view_log_user_id', false );
	}

	/**
	 * Render the obligation band — the viewer's outstanding acknowledgements,
	 * leading every discovery band in the hub (FREE #4: the hub is the staff
	 * member's daily entry point into a compliance product, and had no
	 * acknowledgement surface at all).
	 *
	 * Data access goes through Acknowledgements::get_outstanding_summary_for_user()
	 * — the bounded read [dpma_my_acknowledgements] and the cron reminder sweep
	 * share. It carries the identical outstanding/overdue definition (same ack-required
	 * universe, same audience test, same has_valid_acknowledgement() predicate,
	 * and the same overdue rule Shortcodes_Approvals_Trait::render_compliance_progress()
	 * applies — a record exists and its expires_at has passed) but hydrates only
	 * the rows this band renders.
	 *
	 * PERF-F14 (perf audit 2026-08-12): this band originally read a whole-list
	 * enumeration whose posts_per_page was the size of the whole ack-required
	 * library. Query count was flat at ~6 and the docblock argued
	 * safety on exactly that basis — but the cost is hydration volume, not
	 * queries, so memory tracked the size of the ack-required universe rather
	 * than the size of the result (measured 252 KB for 1 row vs 263 KB for 3).
	 * On the page every member lands on, that is O(library) on server render
	 * time. Query count is the wrong instrument for this class of defect.
	 *
	 * Styling: the band uses the shared .dpma-status badge vocabulary, which
	 * lives in frontend.css (the base every plugin page already loads) rather
	 * than in frontend-reports.css. It used to enqueue the whole 5.8 KB reports
	 * bundle for two badge classes — no duplicated CSS, but an unbudgeted 5.8 KB
	 * on the page every member lands on (PERF-F16 step 3). No enqueue is needed
	 * here now.
	 *
	 * Logged-out visitors: this is a personal, user-scoped band, so it is
	 * simply omitted (return '') rather than shown behind a login gate — the
	 * same choice this file already makes for `recently_viewed_available()`
	 * above (an anonymous visitor has no personal state to gate; there is
	 * nothing to log in and see).
	 *
	 * @return string
	 */
	private function render_hub_obligation_band(): string {
		if ( ! is_user_logged_in() ) {
			return '';
		}

		$user_id          = get_current_user_id();
		$acknowledgements = Acknowledgements::instance();

		// The band is a bounded summary, so it asks for a bounded summary. The
		// max-items filter therefore has to resolve BEFORE the read rather than
		// slicing an already-materialised full list afterwards.
		$max_items = (int) apply_filters( 'dpma_hub_obligation_max_items', 5 );
		$summary   = $acknowledgements->get_outstanding_summary_for_user( $user_id, max( 0, $max_items ) );

		if ( 0 === (int) $summary['total'] ) {
			ob_start();
			?>
			<div class="dpma-hub-obligation dpma-hub-obligation--clear">
				<p class="dpma-hub-obligation-headline">
					<?php dpma_icon( 'yes-alt' ); ?>
					<?php esc_html_e( "You're up to date — no outstanding acknowledgements.", 'dantian-policy-management' ); ?>
				</p>
			</div>
			<?php
			return ob_get_clean();
		}

		// Counts span the WHOLE outstanding set; items are the bounded, overdue-first
		// slice. The full list is always reachable via [dpma_my_acknowledgements].
		$total_count   = (int) $summary['total'];
		$overdue_count = (int) $summary['overdue'];
		$visible       = $summary['items'];
		$overflow      = $total_count - count( $visible );

		$band_class = 'dpma-hub-obligation dpma-hub-obligation--outstanding';
		if ( $overdue_count > 0 ) {
			$band_class .= ' dpma-hub-obligation--has-overdue';
		}

		if ( $overdue_count > 0 ) {
			$headline = sprintf(
				/* translators: 1: number of documents to acknowledge, 2: number of those overdue */
				_n(
					'%1$d document to acknowledge · %2$d overdue',
					'%1$d documents to acknowledge · %2$d overdue',
					$total_count,
					'dantian-policy-management'
				),
				(int) $total_count,
				(int) $overdue_count
			);
		} else {
			$headline = sprintf(
				/* translators: %d: number of documents to acknowledge */
				_n( '%d document to acknowledge', '%d documents to acknowledge', $total_count, 'dantian-policy-management' ),
				(int) $total_count
			);
		}

		$overflow_label = '';
		if ( $overflow > 0 ) {
			$overflow_label = sprintf(
				/* translators: %d: number of additional outstanding documents not listed above */
				_n( '+%d more document to acknowledge', '+%d more documents to acknowledge', $overflow, 'dantian-policy-management' ),
				(int) $overflow
			);
		}

		ob_start();
		?>
		<div class="<?php echo esc_attr( $band_class ); ?>">
			<p class="dpma-hub-obligation-headline">
				<?php dpma_icon( 'warning' ); ?>
				<?php echo esc_html( $headline ); ?>
			</p>
			<ul class="dpma-hub-obligation-list">
				<?php foreach ( $visible as $item ) : ?>
					<li class="dpma-hub-obligation-item<?php echo esc_attr( $item->overdue ? ' dpma-hub-obligation-item--overdue' : '' ); ?>">
						<?php if ( $item->overdue ) : ?>
							<span class="dpma-status dpma-status-expired"><?php esc_html_e( 'Overdue', 'dantian-policy-management' ); ?></span>
						<?php else : ?>
							<span class="dpma-status dpma-status-pending"><?php esc_html_e( 'Pending', 'dantian-policy-management' ); ?></span>
						<?php endif; ?>
						<a href="<?php echo esc_url( $item->document_url ); ?>"><?php echo esc_html( $item->document_title ); ?></a>
					</li>
				<?php endforeach; ?>
				<?php if ( '' !== $overflow_label ) : ?>
					<li class="dpma-hub-obligation-item dpma-hub-obligation-item--more">
						<?php echo esc_html( $overflow_label ); ?>
					</li>
				<?php endif; ?>
			</ul>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Enqueue Document Hub CSS and JS
	 */
	private function enqueue_hub_assets(): void {
		// PERF-F20: enqueue by handle only. The style is registered in
		// Plugin::register_frontend_assets() with its real dependency
		// ( 'dpma-frontend' ) and DPMA_VERSION, exactly as every sibling
		// sub-bundle is — which is what gives hub.css a DECLARED cascade order
		// relative to the base it overrides. Re-passing $src/$deps here used to
		// register it with array() as its dependency list, so the ordering held
		// only because dpma-frontend happened to be enqueued first.
		//
		// This call stays as the fallback path for a programmatic
		// do_shortcode() from a widget, block, or template part, where the
		// shortcode is not in $post->post_content and the enqueue-time gate
		// cannot see it. Re-enqueueing an enqueued handle is a no-op.
		//
		// Same convention, and the same reason, as the module enqueue below.
		wp_enqueue_style( 'dpma-hub-styles' );

		// The JS-capable marker is an inline head script. On a programmatic
		// do_shortcode() after wp_head it prints in the footer: the content stays
		// visible and collapses after a brief flash, but never breaks.
		Plugin::enqueue_head_marker( 'dpma-hub-js-marker' );

		// Enqueue by id only: the module is registered in
		// Plugin::register_script_modules() (pri 4) with its real dep graph
		// (@wordpress/interactivity, dpma-config), which runs before this
		// render-time enqueue. Re-passing $src/$deps here is redundant and
		// breaks the convention every other frontend enqueue follows.
		Plugin::enqueue_module( 'dpma-hub-scripts' );

		// F2-16 — one named callback registered once, not a fresh closure per
		// render.
		//
		// This used to be add_action( …, function () { static $printed = …; } )
		// called from the render path, so two [dpma_hub] shortcodes on one page
		// registered two distinct closure objects. Whether they shared that
		// `static` is a detail of PHP's closure-static semantics that nobody
		// should have to know to read this — and if they do not share it, the
		// page gets two elements with the same id="dpma-hub-config", which is
		// invalid HTML and makes getElementById a coin flip.
		//
		// A named method has a stable callable identity, so add_action()
		// deduplicates it for free: register it N times, it runs once.
		add_action( 'wp_print_footer_scripts', array( $this, 'print_hub_config_island' ), 5 );

		// The hub's search box is driven by the entry module; style + module in one call.
		Plugin::enqueue_frontend_entry();
	}

	/**
	 * Print the hub config island once per request.
	 *
	 * Hooked by name (see F2-16 above) so add_action()'s own duplicate check
	 * does the deduplication — the previous closure-plus-static arrangement had
	 * to reimplement it, and only worked by accident when a page carried more
	 * than one hub shortcode.
	 *
	 * @return void
	 */
	public function print_hub_config_island(): void {
		Json_Island::print(
			'dpma-hub-config',
			array(
				'restUrl' => esc_url_raw( rest_url( 'dpma/v1/' ) ),
				'nonce'   => wp_create_nonce( 'wp_rest' ),
				'i18n'    => array(
					'noRecentlyViewed'    => __( 'No recently viewed documents.', 'dantian-policy-management' ),
					// JS26-F6-15: a failed load is not an empty history.
					'recentlyViewedError' => __( 'Couldn’t load recently viewed documents.', 'dantian-policy-management' ),
				),
			)
		);
	}

	/**
	 * Render the hub search form (AJAX-powered, documents only)
	 *
	 * @param string $tag_scope Comma-separated tag slugs the search is scoped to.
	 * @param string $hub_id    This hub render's id prefix (render_hub()); minted
	 *                          here when the form is rendered on its own.
	 * @return string
	 */
	private function render_hub_search( string $tag_scope = '', string $hub_id = '' ): string {
		if ( '' === $hub_id ) {
			$hub_id = wp_unique_id( 'dpma-hub-' );
		}
		$input_id = $hub_id . '-search-input';
		$hint_id  = $hub_id . '-search-hint';

		// The form below is wired by dpma-search, which the entry module loads by
		// import(); enqueuing it here has WordPress preload it on this page only.
		Plugin::enqueue_module( 'dpma-search' );

		// PRIV-31 — say, before the visitor types, that Free records their searches.
		$pre_submit = Search_Notice::resolve( $input_id );

		ob_start();
		?>
		<div class="dpma-search dpma-hub-search" role="search">
			<form class="dpma-search-form" action="" method="get" data-dpma-tag="<?php echo esc_attr( $tag_scope ); ?>">
				<label for="<?php echo esc_attr( $input_id ); ?>" class="screen-reader-text">
					<?php esc_html_e( 'Search documents', 'dantian-policy-management' ); ?>
				</label>
				<div class="dpma-search-input-wrapper">
					<input type="search" id="<?php echo esc_attr( $input_id ); ?>" class="dpma-search-input dpma-hub-search-input" name="dpma_search" value="<?php echo esc_attr( Search_Results::query() ); ?>" placeholder="<?php esc_attr_e( 'Search documents...', 'dantian-policy-management' ); ?>" autocomplete="off" aria-describedby="<?php echo esc_attr( Search_Notice::describedby( $hint_id, $pre_submit ) ); ?>">
					<button type="submit" class="dpma-search-button" aria-label="<?php esc_attr_e( 'Search', 'dantian-policy-management' ); ?>">
						<span class="screen-reader-text"><?php esc_html_e( 'Search', 'dantian-policy-management' ); ?></span>
						<svg aria-hidden="true" width="20" height="20" viewBox="0 0 20 20" fill="currentColor">
							<path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd"/>
						</svg>
					</button>
				</div>
				<?php if ( is_user_logged_in() ) : ?>
					<?php /* no-js-path: admin-post dpma_save_search — once the search is submitted, Search_Results::render_save_search_form() prints a "Save the search" form that posts it. */ ?>
					<button type="button" class="dpma-save-search-btn" data-target="<?php echo esc_attr( $input_id ); ?>">
						<?php esc_html_e( 'Save Search', 'dantian-policy-management' ); ?>
					</button>
				<?php endif; ?>
			<?php Search_Results::render_query_fields(); ?>
			<?php Search_Notice::render( $pre_submit, 'hub', $input_id ); ?></form>
			<p class="dpma-search-message" role="status" aria-live="polite"></p>
			<p id="<?php echo esc_attr( $hint_id ); ?>" class="screen-reader-text">
				<?php esc_html_e( 'Type to search documents. Results will appear below.', 'dantian-policy-management' ); ?>
			</p>
			<?php Search_Results::render_save_search_form(); ?>
			<?php Search_Results::render( $tag_scope ); ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render the tabs menu
	 *
	 * @param array  $types  Array of document type terms.
	 * @param string $hub_id This hub render's id prefix (render_hub()).
	 * @return string
	 */
	private function render_hub_tabs_menu( array $types, string $hub_id ): string {
		ob_start();
		?>
		<div class="dpma-tabs__menu" role="tablist" aria-label="<?php esc_attr_e( 'Document types', 'dantian-policy-management' ); ?>">
			<?php $first = true; ?>
			<?php foreach ( $types as $type ) : ?>
				<?php /* no-js-exempt: tab switcher — without JS hub.css never shows the strip and every panel renders visible under its own heading. */ ?>
				<button
					type="button"
					tabindex="<?php echo esc_attr( $first ? '0' : '-1' ); ?>"
					class="dpma-tabs__menu-item <?php echo esc_attr( $first ? 'dpma-tab-active' : '' ); ?>"
					role="tab"
					id="<?php echo esc_attr( $hub_id . '-tab-' . $type->slug ); ?>"
					aria-selected="<?php echo esc_attr( $first ? 'true' : 'false' ); ?>"
					aria-controls="<?php echo esc_attr( $hub_id . '-panel-' . $type->slug ); ?>"
					data-type="<?php echo esc_attr( $type->slug ); ?>"
					data-wp-context="<?php echo esc_attr( wp_json_encode( array( 'panelId' => $hub_id . '-panel-' . $type->slug ) ) ); ?>"
					data-wp-on--click="actions.activate"
					data-wp-on--keydown="actions.onKeydown"
					data-wp-bind--aria-selected="state.isSelected"
					data-wp-bind--tabindex="state.tabIndex"
					data-wp-class--dpma-tab-active="state.isSelected"
				>
					<span class="dpma-tabs__menu-item-text"><?php echo esc_html( $type->name ); ?></span>
				</button>
				<?php $first = false; ?>
			<?php endforeach; ?>
		</div>
		<?php
		return ob_get_clean();
	}
	/**
	 * Fetch every published document the SQL gate lets through, ONCE, as a stable
	 * paginated walk. Only hub_document_map() calls it, on a cache miss.
	 *
	 * PERF-F15. The hub used to run one get_posts() per document_type tab, so
	 * query count was linear in type count and each tab primed meta + every
	 * taxonomy over an overlapping slice of the same library. This replaces all
	 * of that with a single walk whose result hub_document_map() buckets in PHP.
	 *
	 * WHY A PAGINATED WALK RATHER THAN ONE BIG QUERY. The obvious collapse — one
	 * get_posts() with the existing `posts_per_page => dpma_document_list_max`
	 * (default 2000) — quietly changes what that ceiling MEANS. Today it bounds
	 * each tab; a single query makes it bound the whole hub, so a library with
	 * more than 2000 visible documents would silently stop showing some of them
	 * on the member-facing page. The same trade was shipped once and undone:
	 * Accreditation_Survey records that trading per-control caps for "a single
	 * 2000-total union cap … was a real regression on a large union, caught in
	 * review", which is why its document fetch is a paginated, uncapped ID walk
	 * too. Same defect, same fix.
	 *
	 * ORDER IS `title ASC, ID ASC`, and the ID tiebreaker is load-bearing, not
	 * decoration. Paging with OFFSET over a non-unique sort key is unstable —
	 * two documents sharing a title straddling a page boundary can be dropped or
	 * duplicated. This project has already been bitten by exactly that
	 * (F7-03: an OFFSET walk over a non-unique DATETIME dropping rows from a
	 * subject-access export). A unique tiebreaker is what makes the walk sound.
	 *
	 * `dpma_document_list_max` is still honoured, but only when a site has
	 * actively filtered it. Default installs walk uncapped; a site that
	 * deliberately bounded its hub keeps that bound. Silently removing a limit
	 * an operator chose would be as wrong as silently imposing one.
	 *
	 * IDS, NOT ROWS (PERF-F3). The walk used to hydrate every visible document
	 * as a full WP_Post with every meta row (changelog blobs included), to read
	 * a title, a permalink and two taxonomies. It now pages over IDs and, per
	 * batch, primes the one thing the next step reads: the object-term cache
	 * (bucketing). The rows the hub prints are hydrated once, from a narrow
	 * projection, by hydrate_hub_documents().
	 *
	 * NO PER-POST GATE HERE (S71-01). The result is shared by everyone with this
	 * listing identity, and an extension may tighten user_can_view() for one
	 * person, so a gate in this walk would hand that person's denials to their
	 * peers. The gate runs per request on the rows about to print:
	 * gate_hub_type_documents().
	 *
	 * @param int $ceiling Most documents to return, 0 for no bound.
	 * @return int[] SQL-visible document IDs, title ASC, ID ASC.
	 */
	private function fetch_hub_documents( int $ceiling ): array {
		$document_cpt = Content_Keys::document();
		$page_size    = max( 1, (int) apply_filters( 'dpma_hub_document_page_size', 500 ) );

		$visible = array();
		$paged   = 1;

		do {
			$batch = array_map(
				'intval',
				get_posts(
					array(
						'post_type'              => $document_cpt,
						'suppress_filters'       => false,
						'post_status'            => 'publish',
						'posts_per_page'         => $page_size,
						'paged'                  => $paged,
						'dpma_apply_visibility'  => true, // S3-1: SQL visibility filter.
						'orderby'                => array(
							'title' => 'ASC',
							'ID'    => 'ASC', // Unique tiebreaker — see docblock.
						),
						'no_found_rows'          => true,
						// IDs only: a `fields => ids` query primes no caches at all, so
						// the two the steps below read are primed explicitly.
						'fields'                 => 'ids',
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
					)
				)
			);

			$batch_size = count( $batch );

			if ( $batch_size > 0 ) {
				// Bucketing reads BOTH taxonomies from this cache.
				update_object_term_cache( $batch, $document_cpt );
				$visible = array_merge( $visible, $batch );
			}

			if ( $ceiling > 0 && count( $visible ) >= $ceiling ) {
				$visible = array_slice( $visible, 0, $ceiling );
				break;
			}

			++$paged;
			// $batch_size is hoisted out of the condition: PHPCS forbids
			// count() in a loop condition (it re-counts every iteration).
		} while ( $batch_size === $page_size );

		return $visible;
	}

	/**
	 * The hub's document map for this viewer's listing identity (S71-01).
	 *
	 * The hub repeated its whole-library walk on every render, for every member.
	 * This keeps the result for five minutes, the way get_kb_document_buckets()
	 * keeps the knowledge base's. The key is fixed per identity and the versions
	 * travel inside the value (PF-F39-5), so a bump rewrites the row in place
	 * rather than stranding one more wp_options row.
	 *
	 * The map is the output of the SQL gate only, which is why it can be shared:
	 * listing_identity() holds exactly that gate's inputs. It is NOT an access
	 * decision. Every row printed from it goes through user_can_view() for this
	 * request's viewer first, see gate_hub_type_documents().
	 *
	 * A miss is a mismatch on any of:
	 * - the hub version: a document was published, edited, unpublished or trashed,
	 *   or the guest setting changed;
	 * - the visibility version: a write changed who sees what;
	 * - the ceiling: a site bounded or unbounded the walk.
	 *
	 * What only the TTL catches, by the owner's ruling of 2026-11-04: a change nobody
	 * saved, such as an effective date arriving or a category moved under a new
	 * parent. "View all N" and whether a tab shows can lag by up to five minutes.
	 * Printed rows cannot: they are gated.
	 *
	 * It holds no title and no term object, only IDs and counts, and nothing
	 * decided at render time: `doc_types` and `initial_show` are applied to it, and
	 * the category order map stays per request.
	 *
	 * @param string $type_tax     Document type taxonomy slug.
	 * @param string $category_tax Document category taxonomy slug.
	 * @return array<int,array{buckets:array<int,int[]>,deep:array<int,int>,uncategorised:int[]}>
	 *         Type term_id => its grouped documents, key 0 for the untyped ones.
	 */
	private function hub_document_map( string $type_tax, string $category_tax ): array {
		$visibility = Visibility::instance();
		// The identity is 'guest' or 32 characters, so the name is at most 45,
		// inside the 172-character transient ceiling.
		$map_key = 'dpma_hub_map_' . $visibility->listing_identity();
		// Read before the walk: a bump during it leaves this entry already stale.
		$hub_version        = self::get_hub_cache_version();
		$visibility_version = $visibility->cache_version();
		// 0 means "no total ceiling". Only a site that has actually hooked the
		// filter gets one — see fetch_hub_documents(). F-S52-02: Document_List_Ceiling::read()
		// is the one reader of that filter; the KB and the acknowledgements list read it too.
		$ceiling = Document_List_Ceiling::read();

		$cached = get_transient( $map_key );
		if (
			is_array( $cached )
			&& isset( $cached['v'], $cached['vv'], $cached['c'], $cached['m'] )
			&& is_array( $cached['m'] )
			&& (int) $cached['v'] === $hub_version
			&& (int) $cached['vv'] === $visibility_version
			&& (int) $cached['c'] === $ceiling
		) {
			return $cached['m'];
		}

		// PERF-F15: ONE document walk and ONE bucketing pass for the whole hub,
		// instead of a get_posts() per tab.
		$map = array();
		foreach ( $this->bucket_hub_documents_by_type( $this->fetch_hub_documents( $ceiling ), $type_tax ) as $term_id => $ids ) {
			// Bucket 0 is the "no type" tab, one flat box whatever categories its documents carry.
			$map[ $term_id ] = 0 === $term_id
				? array(
					'buckets'       => array(),
					'deep'          => array(),
					'uncategorised' => $ids,
				)
				: $this->group_hub_type_documents( $ids, $category_tax );
		}

		set_transient(
			$map_key,
			array(
				'v'  => $hub_version,
				'vv' => $visibility_version,
				'c'  => $ceiling,
				'm'  => $map,
			),
			5 * MINUTE_IN_SECONDS
		);

		return $map;
	}

	/**
	 * One tab's entry in the hub map.
	 *
	 * @param array<int,array{buckets:array<int,int[]>,deep:array<int,int>,uncategorised:int[]}> $map  From hub_document_map().
	 * @param object                                                                             $type Tab candidate.
	 * @return array{buckets:array<int,int[]>,deep:array<int,int>,uncategorised:int[]}
	 */
	private function hub_map_entry( array $map, object $type ): array {
		// RF-03: the synthetic "Uncategorised" candidate (appended in render_hub())
		// is not a real type term. Its documents are the ones with NO document_type
		// term at all: bucket 0.
		$bucket_key = empty( $type->dpma_uncategorised ) ? (int) $type->term_id : 0;

		return $map[ $bucket_key ] ?? array(
			'buckets'       => array(),
			'deep'          => array(),
			'uncategorised' => array(),
		);
	}

	/**
	 * Prime the gate meta for the rows the hub expects to print, in one call.
	 *
	 * These are the first `initial_show` of each category box and every row of the
	 * uncategorised boxes, for the tabs this render shows and no others. A replaced
	 * row primes its own batch, in pick_hub_rows().
	 *
	 * @param array<int,array{buckets:array<int,int[]>,deep:array<int,int>,uncategorised:int[]}> $map             From hub_document_map().
	 * @param array                                                                              $candidate_types Tab candidates.
	 * @param int                                                                                $rows            Rows each category box is after.
	 * @return void
	 */
	private function prime_hub_candidate_rows( array $map, array $candidate_types, int $rows ): void {
		$candidates = array();

		foreach ( $candidate_types as $type ) {
			$entry        = $this->hub_map_entry( $map, $type );
			$candidates[] = $entry['uncategorised'];
			foreach ( $entry['buckets'] as $ids ) {
				$candidates[] = array_slice( $ids, 0, $rows );
			}
		}

		$candidates = array_values( array_unique( array_merge( array(), ...$candidates ) ) );
		if ( array() !== $candidates ) {
			Visibility::instance()->prime_gate_meta( $candidates );
		}
	}

	/**
	 * Run this viewer's gate over one tab's entry, and keep only what may print.
	 *
	 * The per-post PHP gate stays IN ADDITION to the SQL filter (a pinned
	 * care-point): the SQL filter is a role-scoped pre-filter, and an extension may
	 * tighten user_can_view() beyond it. It runs here, per request, on the rows the
	 * hub is about to print, never in the shared map.
	 *
	 * A category box keeps the first $initial_show rows that pass, taken from further
	 * down its own title-ordered bucket when a row fails. A box where nothing passes
	 * is removed, so a type with no surviving row plans to null and its tab is
	 * dropped. Each row that failed comes off the box's count: the rows the hub has
	 * looked at are known not to be on the archive for this viewer. A row it has not
	 * looked at stays counted, which is the lag the owner ruled on.
	 *
	 * With $initial_show 0 a box prints no row but still shows a heading and a link,
	 * so it looks for one passing row, or a refused category would be announced.
	 * The uncategorised boxes print every row, so all of those are gated.
	 *
	 * @param array{buckets:array<int,int[]>,deep:array<int,int>,uncategorised:int[]} $entry        One tab's map entry.
	 * @param int                                                                     $initial_show Rows each category box shows.
	 * @return array{buckets:array<int,int[]>,deep:array<int,int>,uncategorised:int[]}
	 *         The entry, each bucket cut down to the rows that passed.
	 */
	private function gate_hub_type_documents( array $entry, int $initial_show ): array {
		$visibility = Visibility::instance();
		$rows       = max( 1, $initial_show );

		foreach ( $entry['buckets'] as $term_id => $ids ) {
			$picked = $this->pick_hub_rows( $ids, $rows );

			if ( array() === $picked['ids'] ) {
				unset( $entry['buckets'][ $term_id ] );
				continue;
			}

			$entry['buckets'][ $term_id ] = $picked['ids'];
			$entry['deep'][ $term_id ]    = max( 0, ( $entry['deep'][ $term_id ] ?? 0 ) - $picked['refused'] );
		}

		$passed = array();
		foreach ( $entry['uncategorised'] as $post_id ) {
			if ( $visibility->user_can_view( (int) $post_id ) ) {
				$passed[] = $post_id;
			}
		}
		$entry['uncategorised'] = $passed;

		return $entry;
	}

	/**
	 * The first $rows documents of an ordered list that pass this viewer's gate.
	 *
	 * @param int[] $ids  Document IDs, in display order. The first $rows are primed
	 *                    by prime_hub_candidate_rows().
	 * @param int   $rows Rows wanted.
	 * @return array{ids:int[],refused:int} The rows that passed, and how many failed on the way.
	 */
	private function pick_hub_rows( array $ids, int $rows ): array {
		$visibility = Visibility::instance();
		$primed_to  = $rows;
		// A row past the primed ones means a viewer the map over-lists. Prime ahead in
		// a batch, so a run of failures does not become one meta query per row.
		$batch   = 50;
		$kept    = array();
		$refused = 0;

		foreach ( $ids as $position => $post_id ) {
			if ( $position >= $primed_to ) {
				$visibility->prime_gate_meta( array_slice( $ids, $position, $batch ) );
				$primed_to = $position + $batch;
			}

			if ( ! $visibility->user_can_view( (int) $post_id ) ) {
				++$refused;
				continue;
			}

			$kept[] = $post_id;
			if ( count( $kept ) >= $rows ) {
				break;
			}
		}

		return array(
			'ids'     => $kept,
			'refused' => $refused,
		);
	}

	/**
	 * Bucket the walked documents by document_type term.
	 *
	 * PERF-F15. Replaces the per-tab `tax_query`. Reads the object-term cache
	 * fetch_hub_documents() primed for the whole result set, so this costs no
	 * queries at all. get_object_term_cache() is read directly: get_the_terms()
	 * with an ID calls get_post() first, a full-row query per document when only
	 * IDs were walked.
	 *
	 * ANCESTORS ARE EXPANDED, and this is the subtle half. The per-type query
	 * this replaces used `include_children => true` on `document_type`, which is
	 * registered hierarchical — so a document assigned only to a CHILD type
	 * appeared under its parent's tab as well. `get_the_terms()` returns only
	 * DIRECTLY assigned terms, so bucketing on it alone would silently drop
	 * those documents out of the parent tab: a behaviour change disguised as an
	 * optimisation, and invisible on any site that does not nest its types.
	 *
	 * @param int[]  $post_ids Document IDs from fetch_hub_documents().
	 * @param string $type_tax Document type taxonomy slug.
	 * @return array<int,int[]> term_id => document IDs, plus key 0 for documents
	 *                          carrying no type term at all.
	 */
	private function bucket_hub_documents_by_type( array $post_ids, string $type_tax ): array {
		$buckets   = array();
		$ancestors = array(); // term_id => int[] — memoised per render.

		foreach ( $post_ids as $post_id ) {
			$terms = $this->get_hub_document_terms( $post_id, $type_tax );

			if ( empty( $terms ) ) {
				$buckets[0][] = $post_id; // No type at all — the synthetic tab.
				continue;
			}

			$target_ids = array();
			foreach ( $terms as $term ) {
				$tid                = (int) $term->term_id;
				$target_ids[ $tid ] = true;

				if ( ! isset( $ancestors[ $tid ] ) ) {
					$ancestors[ $tid ] = array_map( 'intval', (array) get_ancestors( $tid, $type_tax, 'taxonomy' ) );
				}
				foreach ( $ancestors[ $tid ] as $ancestor_id ) {
					$target_ids[ $ancestor_id ] = true;
				}
			}

			foreach ( array_keys( $target_ids ) as $tid ) {
				$buckets[ $tid ][] = $post_id;
			}
		}

		return $buckets;
	}

	/**
	 * One document's terms in one taxonomy, from the primed relationship cache.
	 *
	 * Reads get_object_term_cache() directly and falls back to get_the_terms()
	 * only on a miss — the same read as get_kb_document_buckets(). With an ID
	 * walk the post cache is cold, so get_the_terms( $id ) on the hot path would
	 * be a full-row query per document before it reached the same cache.
	 *
	 * @param int    $post_id  Document ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @return \WP_Term[] Terms, or an empty array.
	 */
	private function get_hub_document_terms( int $post_id, string $taxonomy ): array {
		$terms = get_object_term_cache( $post_id, $taxonomy );
		if ( false === $terms ) {
			$terms = get_the_terms( $post_id, $taxonomy );
		}

		return is_array( $terms ) ? $terms : array();
	}

	/**
	 * Hydrate the documents the hub prints, from one narrow projection.
	 *
	 * PERF-F3. The rows are read through fetch_portal_nav_rows() — the portal's
	 * prepared, object-cached projection of the post columns a permalink and a
	 * title need (no post_content, no meta) — and wrapped in WP_Post, so
	 * get_permalink() receives a complete object and never re-fetches the row.
	 * Chunked so the IN() list stays bounded on a library of any size. A
	 * document that is no longer published since the walk simply does not come
	 * back.
	 *
	 * @param int[] $ids Visible document IDs.
	 * @return array<int,\WP_Post> Documents keyed by ID.
	 */
	private function hydrate_hub_documents( array $ids ): array {
		$ids  = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		$docs = array();

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			foreach ( $this->fetch_portal_nav_rows( $chunk ) as $row ) {
				$docs[ (int) $row->ID ] = new \WP_Post( $row );
			}
		}

		return $docs;
	}

	/**
	 * Map an ordered ID list to hydrated documents, keeping the order.
	 *
	 * @param int[]               $ids  Document IDs, in display order.
	 * @param array<int,\WP_Post> $docs Hydrated documents keyed by ID.
	 * @return \WP_Post[]
	 */
	private function map_hub_documents( array $ids, array $docs ): array {
		$posts = array();
		foreach ( $ids as $id ) {
			if ( isset( $docs[ $id ] ) ) {
				$posts[] = $docs[ $id ];
			}
		}

		return $posts;
	}

	/**
	 * Render every candidate hub tab panel and keep only the ones that
	 * actually produced content (PERF-F1). Replaces the standalone existence
	 * probe (type_has_visible_documents() / has_visible_untyped_documents(),
	 * removed) with the render itself: a type's own visible-document query
	 * already answers "does it have anything to show" for free, so a second,
	 * sampled query to answer the same question first was pure overhead.
	 *
	 * @param array  $candidate_types Ordered document_type terms to attempt,
	 *                                plus the synthetic "Other (no type)"
	 *                                candidate appended by render_hub().
	 * @param string $type_tax        Document type taxonomy slug.
	 * @param string $category_tax    Document category taxonomy slug.
	 * @param int    $initial_show    Number of documents to show initially.
	 * @return array<string,array{type:object,html:string}> Ordered map of
	 *                                slug => {type, html}, containing only the
	 *                                candidates whose panel resolved non-empty.
	 */
	private function render_hub_panels( array $candidate_types, string $type_tax, string $category_tax, int $initial_show ): array {
		// RF-03: ONE get_terms() call for category ordering metadata (Portal
		// order), shared by every tab panel below instead of re-fetched per tab.
		$category_order = $this->get_hub_category_order_map( $category_tax );

		// S71-01: the per-audience map, walked and bucketed only on a cache miss.
		// Query count is flat in document_type count and, on a hit, in library
		// size; the loops below are pure formatters over pre-resolved arrays.
		$map = $this->hub_document_map( $type_tax, $category_tax );

		// One gate prime for the rows every tab below is about to ask about.
		$this->prime_hub_candidate_rows( $map, $candidate_types, max( 1, $initial_show ) );

		// PERF-F3: plan every tab first, so the hub knows exactly which rows it
		// will print — the first `initial_show` of each category box, and every
		// row of the two uncategorised boxes (they have no archive to link to) —
		// before it hydrates anything.
		$plans     = array();
		$print_ids = array();

		foreach ( $candidate_types as $type ) {
			// The gate comes first: nothing below sees a row this viewer may not.
			$entry = $this->gate_hub_type_documents( $this->hub_map_entry( $map, $type ), $initial_show );

			// RF-03: the synthetic "Uncategorised" candidate (appended in
			// render_hub()) holds documents with NO document_type term at all,
			// so it is not a real type term and cannot go through
			// render_type_category_grid()'s type-term path — route it to its own
			// renderer instead (adapted from the F-DUALITY approach B renderer
			// to test type-absence). Since PERF-F15 the distinction is which
			// BUCKET the documents came from, not which query ran.
			if ( ! empty( $type->dpma_uncategorised ) ) {
				$plan        = array( 'untyped' => $entry['uncategorised'] );
				$print_ids[] = $entry['uncategorised'];
			} else {
				$plan = $this->plan_type_category_grid( $type, $type_tax, $initial_show, $category_order, $entry );
				if ( null !== $plan ) {
					foreach ( $plan['boxes'] as $box ) {
						$print_ids[] = $box['ids_shown'];
					}
					$print_ids[] = $plan['uncategorised'];
				}
			}

			$plans[] = array(
				'type' => $type,
				'plan' => $plan,
			);
		}

		// ONE projection read for every row the whole hub prints.
		$documents = $this->hydrate_hub_documents( array_merge( array(), ...$print_ids ) );

		$panels = array();

		foreach ( $plans as $entry ) {
			$type = $entry['type'];
			$plan = $entry['plan'];

			if ( null === $plan ) {
				$dpma_panel_html = '';
			} elseif ( isset( $plan['untyped'] ) ) {
				$dpma_panel_html = $this->render_uncategorised_documents( $this->map_hub_documents( $plan['untyped'], $documents ), $initial_show );
			} else {
				$dpma_panel_html = $this->render_type_category_grid( $plan, $type, $documents, $initial_show );
			}

			if ( '' === $dpma_panel_html ) {
				// PERF-F1: no documents of this type visible to the current
				// user/role — skip the tab and panel entirely. S71-01: decided
				// from the rows that passed this viewer's gate, so a tab can
				// show late by the map's TTL but never empty.
				continue;
			}

			$panels[ $type->slug ] = array(
				'type' => $type,
				'html' => $dpma_panel_html,
			);
		}

		return $panels;
	}

	/**
	 * Render the tabs content panels from already-resolved panel HTML
	 * (PERF-F1). render_hub_panels() decides membership and ordering; this
	 * method only wraps each surviving panel in its tabpanel markup.
	 *
	 * @param array<string,array{type:object,html:string}> $panels Ordered map
	 *                             of slug => {type, html} — see
	 *                             render_hub_panels().
	 * @param string                                       $hub_id This hub
	 *                             render's id prefix (render_hub()).
	 * @return string
	 */
	private function render_hub_tabs_content_by_type( array $panels, string $hub_id ): string {
		// F-S53-03: concatenated, not echoed. Each value is escaped where it is
		// interpolated, `$panel['html']` was escaped by the leaf renderers that
		// built it, and render_hub() runs the one wp_kses() pass over the lot.
		$html  = '<div class="dpma-tabs__items">';
		$first = true;
		foreach ( $panels as $panel ) {
			$type     = $panel['type'];
			$panel_id = $hub_id . '-panel-' . $type->slug;

			$html .= '<div class="dpma-tabs__item ' . esc_attr( $first ? 'dpma-tabs__item-open' : '' ) . '"'
				. ' role="tabpanel"'
				. ' id="' . esc_attr( $panel_id ) . '"'
				. ' aria-labelledby="' . esc_attr( $hub_id . '-tab-' . $type->slug ) . '"'
				. ' data-wp-context="' . esc_attr( wp_json_encode( array( 'panelId' => $panel_id ) ) ) . '"'
				. ' data-wp-bind--hidden="state.isHidden"'
				. ' data-wp-class--dpma-tabs__item-open="state.isSelected">';
			// Without JavaScript there is no tab strip, so each panel names its own type (hub.css hides this once the script has run).
			$html .= '<h2 class="dpma-tabs__item-heading">' . esc_html( $type->name ) . '</h2>';
			$html .= $panel['html'];
			$html .= '</div>';
			$first = false;
		}
		$html .= '</div>';

		return $html;
	}

	/**
	 * Plan the category-box grid for one document_type tab (RF-03, PERF-F3).
	 *
	 * No query and no term read: $grouped arrives from the hub map, already
	 * SQL-visibility-filtered, title ASC and bucketed to this type (ancestors
	 * included, matching the include_children => true the removed tax_query used),
	 * and gate_hub_type_documents() has already cut it to the rows this viewer may
	 * see.
	 *
	 * BOUNDED. Each box shows its first
	 * `initial_show` documents and, when there are more, links to the category's
	 * term archive narrowed to this type with the type taxonomy's query var
	 * (both taxonomies are query_var => true, so WordPress ANDs them). That
	 * archive applies the same visibility as this walk — the SQL filter applies
	 * to the front-end main query (Visibility::evaluate_filter_query()), with
	 * the same effective-date and inactive-status clauses. One known
	 * difference: core's main query also lists `private` documents to a user
	 * with read_private_posts, so a privileged user may find more there than N.
	 *
	 * N ("View all N") is what that archive lists: the distinct documents of
	 * this type whose category set, ancestor-expanded, contains the box's term —
	 * the archive includes child categories, the box lists direct ones only, so
	 * on a nested site the link can appear on a box showing fewer than
	 * `initial_show` rows. When a site has hooked `dpma_document_list_max`, the
	 * walk stops at that ceiling and N can be truncated there. S71-01: N comes from
	 * the hub map, so it can lag the archive by the map's TTL (hub_document_map()).
	 *
	 * The "No category" box has no archive (the document post type registers
	 * has_archive => false), so it keeps every row and the JavaScript toggle.
	 *
	 * @param \WP_Term                                                                $type           Document type term (tab).
	 * @param string                                                                  $type_tax       Document type taxonomy slug.
	 * @param int                                                                     $initial_show   Rows each category box shows.
	 * @param array<int,array{term:\WP_Term,order:int}>                               $category_order Ordering metadata for every category
	 *                                                                                               term (one get_terms() call for the
	 *                                                                                               whole hub render — see
	 *                                                                                               get_hub_category_order_map()).
	 * @param array{buckets:array<int,int[]>,deep:array<int,int>,uncategorised:int[]} $grouped        This type's documents, from
	 *                                                                                               group_hub_type_documents().
	 * @return array{boxes:array<int,array{term:\WP_Term,ids_shown:int[],total:int,link:string,url:string}>,uncategorised:int[]}|null
	 *         Ordered boxes plus the "No category" IDs, or null when the type
	 *         has no document to show.
	 */
	private function plan_type_category_grid( \WP_Term $type, string $type_tax, int $initial_show, array $category_order, array $grouped ): ?array {
		$buckets       = $grouped['buckets'];
		$deep_counts   = $grouped['deep'];
		$uncategorised = $grouped['uncategorised'];

		// Order boxes by the existing category "Portal order" term meta, then
		// name — mirrors Shortcodes_Docsite_Trait's dpma_portal_order convention
		// (save_portal_order_meta()) so the two document-category-driven surfaces
		// sort consistently.
		$ordered_term_ids = array_keys( $buckets );
		usort(
			$ordered_term_ids,
			function ( $a, $b ) use ( $category_order ) {
				$order_a = isset( $category_order[ $a ] ) ? $category_order[ $a ]['order'] : 0;
				$order_b = isset( $category_order[ $b ] ) ? $category_order[ $b ]['order'] : 0;
				if ( $order_a !== $order_b ) {
					return $order_a <=> $order_b;
				}
				$name_a = isset( $category_order[ $a ] ) ? $category_order[ $a ]['term']->name : '';
				$name_b = isset( $category_order[ $b ] ) ? $category_order[ $b ]['term']->name : '';
				return strcasecmp( $name_a, $name_b );
			}
		);

		$boxes = array();
		foreach ( $ordered_term_ids as $tid ) {
			if ( ! isset( $category_order[ $tid ] ) ) {
				continue;
			}

			$category = $category_order[ $tid ]['term'];
			$shown    = array_slice( $buckets[ $tid ], 0, $initial_show );
			$total    = max( count( $buckets[ $tid ] ), $deep_counts[ $tid ] ?? 0 );
			// S1-05: one destination per box. The heading and the view-all row both
			// go to the category archive narrowed to this type, so the heading no
			// longer lands on a list whose size contradicts "View all N".
			$link = $this->get_hub_view_all_url( $category, $type, $type_tax );

			$boxes[] = array(
				'term'      => $category,
				'ids_shown' => $shown,
				'total'     => $total,
				// The box heading's target ('' = unlinked heading).
				'link'      => $link,
				// The view-all row: only when there is something left to link to.
				'url'       => $total > count( $shown ) ? $link : '',
			);
		}

		if ( empty( $boxes ) && empty( $uncategorised ) ) {
			// PERF-F1: nothing visible of this type — render_hub_panels() skips
			// the tab and panel.
			return null;
		}

		return array(
			'boxes'         => $boxes,
			'uncategorised' => $uncategorised,
		);
	}

	/**
	 * Group one type's documents by category, for the hub map.
	 *
	 * Boxes group by EVERY document_category term a document carries (a document
	 * with two category terms appears in both boxes); a document with no category
	 * term goes to the in-tab "No category" box. Grouping is by direct term, not
	 * a parent/child tree — RF-03 removed the child-category-tree concept (see
	 * get_hub_category_order_map()). Terms are read from the object-term cache the
	 * walk primed.
	 *
	 * `deep` is the count "View all N" reads: the distinct documents whose category
	 * set, ancestor-expanded, contains the term.
	 *
	 * @param int[]  $ids          This type's document IDs, title ASC.
	 * @param string $category_tax Document category taxonomy slug.
	 * @return array{buckets:array<int,int[]>,deep:array<int,int>,uncategorised:int[]}
	 */
	private function group_hub_type_documents( array $ids, string $category_tax ): array {
		$buckets       = array(); // term_id => direct document IDs.
		$deep_counts   = array(); // term_id => documents in the term or a descendant.
		$ancestors     = array(); // term_id => int[] — memoised per type.
		$uncategorised = array();

		foreach ( $ids as $post_id ) {
			$terms = $this->get_hub_document_terms( (int) $post_id, $category_tax );
			if ( empty( $terms ) ) {
				$uncategorised[] = $post_id;
				continue;
			}

			$expanded = array();
			foreach ( $terms as $term ) {
				$tid               = (int) $term->term_id;
				$buckets[ $tid ][] = $post_id;
				$expanded[ $tid ]  = true;

				if ( ! isset( $ancestors[ $tid ] ) ) {
					$ancestors[ $tid ] = array_map( 'intval', (array) get_ancestors( $tid, $category_tax, 'taxonomy' ) );
				}
				foreach ( $ancestors[ $tid ] as $ancestor_id ) {
					$expanded[ $ancestor_id ] = true;
				}
			}

			// A set, so a document counts once per term however it got there.
			foreach ( array_keys( $expanded ) as $tid ) {
				$deep_counts[ $tid ] = ( $deep_counts[ $tid ] ?? 0 ) + 1;
			}
		}

		return array(
			'buckets'       => $buckets,
			'deep'          => $deep_counts,
			'uncategorised' => $uncategorised,
		);
	}

	/**
	 * The one destination of a category box (heading and "View all" row): the
	 * category's term archive, narrowed to the box's document type.
	 *
	 * @param \WP_Term $category Document category term.
	 * @param \WP_Term $type     Document type term (the tab).
	 * @param string   $type_tax Document type taxonomy slug.
	 * @return string URL, or '' when the term link cannot be resolved.
	 */
	private function get_hub_view_all_url( \WP_Term $category, \WP_Term $type, string $type_tax ): string {
		// F2-15 — get_term_link() returns WP_Error when the term or taxonomy
		// cannot be resolved; no URL means no link, never a fatal.
		$link = get_term_link( $category );
		if ( is_wp_error( $link ) || ! is_string( $link ) || '' === $link ) {
			return '';
		}

		$taxonomy = get_taxonomy( $type_tax );
		if ( is_object( $taxonomy ) && is_string( $taxonomy->query_var ) && '' !== $taxonomy->query_var ) {
			return add_query_arg( $taxonomy->query_var, $type->slug, $link );
		}

		return $link;
	}

	/**
	 * Render the category-box grid for one document_type tab from its plan.
	 *
	 * @param array               $plan         From plan_type_category_grid() (non-null).
	 * @param \WP_Term            $type         Document type term (tab).
	 * @param array<int,\WP_Post> $documents    Rows hydrated once by render_hub_panels().
	 * @param int                 $initial_show Rows the "No category" box shows before its toggle.
	 * @return string
	 */
	private function render_type_category_grid( array $plan, \WP_Term $type, array $documents, int $initial_show ): string {
		// F-S53-03: concatenated leaf output (each box escapes its own values);
		// render_hub() runs the one wp_kses() pass over the finished panel.
		$html = '<div class="dpma-hub-grid">';
		foreach ( $plan['boxes'] as $box ) {
			$html .= $this->render_category_box_simple( $box['term'], $this->map_hub_documents( $box['ids_shown'], $documents ), $box['total'], $box['link'], $box['url'] );
		}
		$html .= $this->render_hub_type_uncategorised_box( $this->map_hub_documents( $plan['uncategorised'], $documents ), $type, $initial_show );
		$html .= '</div>';

		return $html;
	}

	/**
	 * Fetch every document_category term once and rank it for in-tab box
	 * ordering (RF-03 helper). Boxes within a type tab are ordered by the
	 * existing per-category "Portal order" term meta (dpma_portal_order — see
	 * Shortcodes_Docsite_Trait::save_portal_order_meta()), then name ASC.
	 *
	 * Replaces get_hub_children_by_parent()'s parent/child tree fetch — RF-03
	 * groups boxes by ANY category term a document carries, not by hierarchy, so
	 * only ordering + term-object metadata is needed here, still in ONE
	 * get_terms() call for the whole hub render (not per tab).
	 *
	 * @param string $category_tax Document category taxonomy slug.
	 * @return array<int,array{term:\WP_Term,order:int}> Map of term_id => {term, order}.
	 */
	private function get_hub_category_order_map( string $category_tax ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => $category_tax,
				'hide_empty' => false, // Ordering/term-object metadata only; box existence is decided by the per-tab document bucket, not hide_empty.
			)
		);

		$map = array();
		if ( is_wp_error( $terms ) ) {
			return $map;
		}
		foreach ( $terms as $term ) {
			$map[ (int) $term->term_id ] = array(
				'term'  => $term,
				'order' => (int) get_term_meta( $term->term_id, 'dpma_portal_order', true ),
			);
		}
		return $map;
	}

	/**
	 * Render the "Uncategorised" tab contents (RF-03; formerly F-DUALITY
	 * approach B): published, visible documents that hold NO document_type
	 * term at all. Mirrors render_hub_type_uncategorised_box()'s single-box
	 * layout (same markup/classes, so no new CSS or JS is needed and the
	 * existing generic dpma/hub toggleShowMore store handles this box too); the
	 * membership test is taxonomy ABSENCE rather than a term match.
	 *
	 * @param \WP_Post[] $visible_posts Untyped, visible documents (bucket 0).
	 * @param int        $initial_show  Number of documents to show initially.
	 * @return string
	 */
	private function render_uncategorised_documents( array $visible_posts, int $initial_show ): string {
		// PERF-F15: no query here any more. The untyped documents arrive as
		// bucket 0 of render_hub_panels()'s single walk — the taxonomy-ABSENCE
		// test the removed `NOT EXISTS` tax_query performed is now simply
		// "get_the_terms() returned nothing", decided once during bucketing.
		// Already visibility-filtered and already title ASC.
		if ( empty( $visible_posts ) ) {
			// PERF-F1: nothing untyped and visible — render_hub_panels() treats
			// '' as "skip", so the synthetic tab is not appended.
			return '';
		}

		// F-S8-08 follow-on: a per-render id, not one derived from the term. The
		// -label id, the show-more class and its toggle target all hang off this,
		// so two hubs on one page used to share (and cross-toggle) them.
		$unique_id     = wp_unique_id( 'dpma-cat-uncategorised-' );
		$total_visible = count( $visible_posts );

		ob_start();
		?>
		<div class="dpma-hub-category dpma-hub-category--single">
			<ul class="dpma-hub-doc-list">
				<?php $count = 0; ?>
				<?php foreach ( $visible_posts as $post ) : ?>
					<?php
					$is_hidden  = ( $count >= $initial_show );
					// F2-13 — build raw; the echo below escapes. Escaping here too
					// means esc_attr() runs on already-escaped text.
					$item_class = $is_hidden ? 'dpma-hub-extra ' . $unique_id : '';
					?>
					<li class="<?php echo esc_attr( $item_class ); ?>">
						<a href="<?php echo esc_url( get_permalink( $post ) ); ?>"><?php echo esc_html( $post->post_title ); ?></a>
					</li>
					<?php ++$count; ?>
				<?php endforeach; ?>

				<?php if ( $total_visible > $initial_show ) : ?>
					<?php
						$remaining       = $total_visible - $initial_show;
						// RF-4: the uncategorised/synthetic boxes have no useful name
						// to interpolate ("Show Remaining Other (no type) (1)" reads
						// as garbled copy), so use a name-free, pluralised label.
						$dpma_show_label = sprintf(
							/* translators: %d: number of additional documents */
							_n( 'Show %d more document', 'Show %d more documents', (int) $remaining, 'dantian-policy-management' ),
							(int) $remaining
						);
						$dpma_hide_label = __( 'Hide extra documents', 'dantian-policy-management' );
						$dpma_toggle_ctx = array(
							'expanded'  => false,
							'target'    => $unique_id,
							'showLabel' => $dpma_show_label,
							'hideLabel' => $dpma_hide_label,
						);
						?>
					<li class="dpma-hub-show-more-wrap">
						<?php /* no-js-exempt: progressive disclosure — every row renders visible without JS; this control stays hidden until the hub module runs. */ ?>
						<button type="button"
							class="dpma-hub-show-more"
							aria-expanded="false"
							data-wp-interactive="dpma/hub"
							data-wp-context="<?php echo esc_attr( wp_json_encode( $dpma_toggle_ctx ) ); ?>"
							data-wp-on--click="actions.toggleShowMore"
							data-wp-bind--aria-expanded="context.expanded"
							data-wp-text="state.showMoreLabel"
						>
							<?php echo esc_html( $dpma_show_label ); ?>
						</button>
					</li>
				<?php endif; ?>
			</ul>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render the "Uncategorised" box WITHIN a type tab (RF-03): documents that
	 * carry $type but no document_category term at all. The visible/ordered
	 * document set is handed in already resolved by render_type_category_grid()
	 * from the hub's documents, bucketed per tab from the object term cache —
	 * this method does no querying of its own, mirroring
	 * render_category_box_simple()'s no-query contract.
	 *
	 * Reuses render_uncategorised_documents()'s --single layout (no term to
	 * link to) rather than render_category_box_simple(), which is built around
	 * a real category term (its box and view-all URLs are handed in from one)
	 * and has no term to offer here.
	 *
	 * @param \WP_Post[] $visible_posts Documents in $type with no category term,
	 *                                  already visibility-filtered and title-ASC ordered.
	 * @param \WP_Term   $type          The type term (tab) these documents belong to.
	 * @param int        $initial_show  Number of documents to show initially.
	 * @return string
	 */
	private function render_hub_type_uncategorised_box( array $visible_posts, \WP_Term $type, int $initial_show ): string {
		if ( empty( $visible_posts ) ) {
			return '';
		}

		// F-S8-08 follow-on: a per-render id, not one derived from the term. The
		// -label id, the show-more class and its toggle target all hang off this,
		// so two hubs on one page used to share (and cross-toggle) them.
		$unique_id     = wp_unique_id( 'dpma-cat-uncategorised-' );
		// F-4 (UXR-02): labelled "No category" — distinct from the synthetic
		// "Other (no type)" TAB (render_hub()/render_uncategorised_documents())
		// so a visitor can tell "this document has no type at all" apart from
		// "this document has a type but no category within it" instead of both
		// surfacing the same literal "Uncategorised" text.
		$label         = __( 'No category', 'dantian-policy-management' );
		$total_visible = count( $visible_posts );

		ob_start();
		?>
		<div class="dpma-hub-category dpma-hub-category--single" aria-labelledby="<?php echo esc_attr( $unique_id ); ?>-label">
			<h2 class="dpma-hub-category-title" id="<?php echo esc_attr( $unique_id ); ?>-label">
				<?php dpma_icon( 'book-alt', 'dpma-hub-category-icon' ); ?> <?php echo esc_html( $label ); ?>
			</h2>
			<hr class="dpma-hub-category-divider">
			<ul class="dpma-hub-doc-list">
				<?php $count = 0; ?>
				<?php foreach ( $visible_posts as $post ) : ?>
					<?php
					$is_hidden  = ( $count >= $initial_show );
					// F2-13 — build raw; the echo below escapes. Escaping here too
					// means esc_attr() runs on already-escaped text.
					$item_class = $is_hidden ? 'dpma-hub-extra ' . $unique_id : '';
					?>
					<li class="<?php echo esc_attr( $item_class ); ?>">
						<a href="<?php echo esc_url( get_permalink( $post ) ); ?>"><?php echo esc_html( $post->post_title ); ?></a>
					</li>
					<?php ++$count; ?>
				<?php endforeach; ?>

				<?php if ( $total_visible > $initial_show ) : ?>
					<?php
						$remaining       = $total_visible - $initial_show;
						// RF-4: the uncategorised/synthetic boxes have no useful name
						// to interpolate ("Show Remaining Other (no type) (1)" reads
						// as garbled copy), so use a name-free, pluralised label.
						$dpma_show_label = sprintf(
							/* translators: %d: number of additional documents */
							_n( 'Show %d more document', 'Show %d more documents', (int) $remaining, 'dantian-policy-management' ),
							(int) $remaining
						);
						$dpma_hide_label = __( 'Hide extra documents', 'dantian-policy-management' );
						$dpma_toggle_ctx = array(
							'expanded'  => false,
							'target'    => $unique_id,
							'showLabel' => $dpma_show_label,
							'hideLabel' => $dpma_hide_label,
						);
						?>
					<li class="dpma-hub-show-more-wrap">
						<?php /* no-js-exempt: progressive disclosure — every row renders visible without JS; this control stays hidden until the hub module runs. */ ?>
						<button type="button"
							class="dpma-hub-show-more"
							aria-expanded="false"
							data-wp-interactive="dpma/hub"
							data-wp-context="<?php echo esc_attr( wp_json_encode( $dpma_toggle_ctx ) ); ?>"
							data-wp-on--click="actions.toggleShowMore"
							data-wp-bind--aria-expanded="context.expanded"
							data-wp-text="state.showMoreLabel"
						>
							<?php echo esc_html( $dpma_show_label ); ?>
						</button>
					</li>
				<?php endif; ?>
			</ul>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render a category box for a document_category term from its plan.
	 *
	 * The box is planned by plan_type_category_grid() out of the hub's single
	 * walk and its rows hydrated once by render_hub_panels(), so this method runs
	 * no query of its own (no per-box N+1).
	 *
	 * PERF-F3: it prints only the rows it shows — at most `initial_show` — and,
	 * when the category holds more, a "View all N documents in {category}" link to
	 * the term archive narrowed to this type. The link is plain markup, so it
	 * works without JavaScript, for a logged-out visitor and for a crawler; it is
	 * not inside `.dpma-hub-show-more-wrap`, which is hidden until the script runs.
	 *
	 * @param \WP_Term   $category     Document category term.
	 * @param \WP_Post[] $shown_posts  The rows to print, title-ASC, already
	 *                                 visibility-gated.
	 * @param int        $total        Documents the view-all target lists (N).
	 * @param string     $box_url      The box's one destination, shared by the
	 *                                 heading (S1-05): get_hub_view_all_url(), or
	 *                                 '' when the term link cannot be resolved
	 *                                 (the heading then renders unlinked, F2-15).
	 * @param string     $view_all_url View-all target, or '' for no link.
	 * @return string
	 */
	private function render_category_box_simple( \WP_Term $category, array $shown_posts, int $total, string $box_url, string $view_all_url ): string {
		if ( $total < 1 ) {
			return '';
		}

		// F-S8-08 follow-on: a per-render id, not one derived from the term. The
		// -label id, the show-more class and its toggle target all hang off this,
		// so two hubs on one page used to share (and cross-toggle) them.
		$unique_id     = wp_unique_id( 'dpma-cat-' );
		$category_link = $box_url;

		$view_all_label = '';
		if ( '' !== $view_all_url ) {
			$view_all_label = sprintf(
				/* translators: 1: number of documents, 2: category name */
				_n( 'View all %1$s document in %2$s', 'View all %1$s documents in %2$s', $total, 'dantian-policy-management' ),
				number_format_i18n( $total ),
				$category->name
			);
		}

		ob_start();
		?>
		<div class="dpma-hub-category" aria-labelledby="<?php echo esc_attr( $unique_id ); ?>-label">
			<h2 class="dpma-hub-category-title" id="<?php echo esc_attr( $unique_id ); ?>-label">
				<?php if ( '' !== $category_link ) : ?>
					<a href="<?php echo esc_url( $category_link ); ?>">
						<?php dpma_icon( 'book-alt', 'dpma-hub-category-icon' ); ?> <?php echo esc_html( $category->name ); ?>
					</a>
				<?php else : ?>
					<?php dpma_icon( 'book-alt', 'dpma-hub-category-icon' ); ?> <?php echo esc_html( $category->name ); ?>
				<?php endif; ?>
			</h2>
			<hr class="dpma-hub-category-divider">
			<?php if ( ! empty( $shown_posts ) || '' !== $view_all_url ) : ?>
				<ul class="dpma-hub-doc-list">
					<?php foreach ( $shown_posts as $post ) : ?>
						<li><a href="<?php echo esc_url( get_permalink( $post ) ); ?>"><?php echo esc_html( $post->post_title ); ?></a></li>
					<?php endforeach; ?>
					<?php if ( '' !== $view_all_url ) : ?>
						<li class="dpma-hub-view-all"><a href="<?php echo esc_url( $view_all_url ); ?>"><?php echo esc_html( $view_all_label ); ?></a></li>
					<?php endif; ?>
				</ul>
			<?php endif; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render recently updated documents
	 *
	 * @param int $count Number of documents to show (clamped to 1-50).
	 * @return string
	 */
	private function render_recent_documents( int $count ): string {
		$document_cpt = Content_Keys::document();

		// The count comes from a shortcode attribute: bound it, so `-1` or a huge
		// value cannot load and print the whole library on every hub render (the
		// popular list clamps its query limit the same way).
		$count = max( 1, min( 50, absint( $count ) ) );

		// F-S66-02 — the SQL gate (S3-1 seam) is a pre-filter: it keeps the query
		// small, and the rows it admits still answer to user_can_view() below, so a
		// title the viewer may not see is never printed. A denied row is dropped,
		// not replaced: the list fails closed by running short.
		$args = array(
			'post_type'             => $document_cpt,
			'post_status'           => 'publish',
			'posts_per_page'        => $count,
			'orderby'               => 'modified',
			'order'                 => 'DESC',
			'dpma_apply_visibility' => true, // S3-1: SQL visibility filter.
			'no_found_rows'         => true, // Nothing reads found_posts; drops the FOUND_ROWS() query.
			// The loop reads the permalink, title and modified time only, off the row.
			// S71-03: the gate's own keys are primed below (prime_gate_meta()), so no
			// other meta is; a filter that reads a key falls back to core's per-post fetch.
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);

		$query = new \WP_Query( $args );

		if ( array() === $query->posts ) {
			return '';
		}

		// At most 50 rows: one batch for the gate, not a meta and term read per row.
		$visibility = Visibility::instance();
		$visibility->prime_gate_meta( array_map( static fn( $recent_post ): int => (int) $recent_post->ID, $query->posts ) );

		$recent_posts = array_filter(
			$query->posts,
			static fn( $recent_post ): bool => $visibility->user_can_view( (int) $recent_post->ID )
		);

		if ( array() === $recent_posts ) {
			return '';
		}

		ob_start();
		?>
		<div class="dpma-hub-recent">
			<h2><?php esc_html_e( 'Recently Updated Documents', 'dantian-policy-management' ); ?></h2>
			<?php
			// F-S52-04: each post is passed explicitly. The loop never writes the
			// global post, so the page embedding the shortcode keeps its own.
			foreach ( $recent_posts as $recent_post ) :
				?>
				<div class="dpma-hub-doc-entry">
					<a href="<?php echo esc_url( get_permalink( $recent_post ) ); ?>"><?php echo esc_html( get_the_title( $recent_post ) ); ?></a>
					<?php
					// UXR-008: a "Recently Updated" list with no dates doesn't
					// evidence recency. get_post_modified_time( 'U', true )
					// returns a real GMT Unix timestamp, matching the UTC
					// default human_time_diff() falls back to for $to when
					// omitted — both sides of the diff are epoch time.
					$dpma_modified_gmt = get_post_modified_time( 'U', true, $recent_post );
					?>
					<?php if ( false !== $dpma_modified_gmt ) : ?>
						<span class="dpma-hub-doc-entry-date">
							<?php
							/* translators: %s: human-readable time difference, e.g. "2 days". */
							echo esc_html( sprintf( __( '%s ago', 'dantian-policy-management' ), human_time_diff( (int) $dpma_modified_gmt ) ) );
							?>
						</span>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render popular documents based on view counts
	 *
	 * @param int    $count Number of documents to show.
	 * @param string $range Popularity range: `7d` or `all`.
	 * @return string
	 */
	private function render_popular_documents( int $count, string $range = '7d' ): string {
		// F-S66-01 — OBS-1 keeps every document, Public ones included, out of
		// anonymous listings. This list leaves the SQL gate (its cache is shared
		// across viewers) and user_can_view() answers only "may this visitor open
		// this one document", so the listing asks the setting itself, before any read.
		if ( Visibility::instance()->guests_see_no_documents() ) {
			return '';
		}

		$exclude_ack_required = (bool) get_option( 'dpma_popular_exclude_ack_required', false );
		$popular_entries      = $this->get_popular_documents_data( $count, $range, $exclude_ack_required );
		$visibility           = Visibility::instance();
		$display_rows         = array();

		// The cached list holds bare post IDs, so the loop below would read each
		// post and its meta (visibility, permalink, title) on its own. Prime them
		// together first: one posts query and one meta query for whatever is not
		// already cached (PF-F40-1). Meta stays on: the loop reads more than the
		// gate keys (Document_Status::is_actionable() and the render). The audience
		// (D-8) is a term list core's primer does not reach, so the gate gets its
		// own batch after the post prime (the gate meta then reads core's warm
		// cache): one term query for the list, not one per non-public candidate.
		// Bounded by the popular query limit (<= 80).
		$popular_ids = array_filter( array_map( 'absint', array_column( $popular_entries, 'post_id' ) ) );
		if ( array() !== $popular_ids ) {
			_prime_post_caches( array_values( $popular_ids ), false, true );
			$visibility->prime_gate_meta( array_values( $popular_ids ) );
		}

		foreach ( $popular_entries as $entry ) {
			$post_id = isset( $entry['post_id'] ) ? absint( $entry['post_id'] ) : 0;
			if ( ! $post_id || ! $visibility->user_can_view( $post_id ) ) {
				continue;
			}

			// F-S37-01 — a document retired (or unpublished) since the cached list
			// was built is not popular reading. Reads the post and meta primed above.
			if ( ! Document_Status::is_actionable( $post_id ) ) {
				continue;
			}

			$permalink = get_permalink( $post_id );
			$title     = get_the_title( $post_id );

			if ( ! $permalink || '' === $title ) {
				continue;
			}

			$display_rows[] = array(
				'post_id'    => $post_id,
				'title'      => $title,
				'permalink'  => $permalink,
				'view_count' => isset( $entry['views'] ) ? absint( $entry['views'] ) : 0,
			);

			if ( count( $display_rows ) >= $count ) {
				break;
			}
		}

		if ( empty( $display_rows ) ) {
			return '';
		}

		$range_7d_url  = add_query_arg( 'dpma_popular_range', '7d' );
		$range_all_url = add_query_arg( 'dpma_popular_range', 'all' );

		ob_start();
		?>
		<div class="dpma-hub-popular">
			<h2>
				<?php dpma_icon( 'star-filled' ); ?>
				<?php esc_html_e( 'Popular Documents', 'dantian-policy-management' ); ?>
			</h2>
			<div class="dpma-popular-range-toggle" role="group" aria-label="<?php esc_attr_e( 'Popular documents time range', 'dantian-policy-management' ); ?>">
				<a href="<?php echo esc_url( $range_7d_url ); ?>" class="dpma-popular-range-option<?php echo esc_attr( '7d' === $range ? ' is-active' : '' ); ?>" aria-current="<?php echo esc_attr( '7d' === $range ? 'page' : 'false' ); ?>">
					<?php esc_html_e( 'Last 7 days', 'dantian-policy-management' ); ?>
				</a>
				<a href="<?php echo esc_url( $range_all_url ); ?>" class="dpma-popular-range-option<?php echo esc_attr( 'all' === $range ? ' is-active' : '' ); ?>" aria-current="<?php echo esc_attr( 'all' === $range ? 'page' : 'false' ); ?>">
					<?php esc_html_e( 'All time', 'dantian-policy-management' ); ?>
				</a>
			</div>
			<?php foreach ( $display_rows as $row ) : ?>
				<div class="dpma-hub-doc-entry">
					<a href="<?php echo esc_url( $row['permalink'] ); ?>"><?php echo esc_html( $row['title'] ); ?></a>
					<span class="dpma-hub-view-count">
						<?php
						$views = absint( $row['view_count'] );
						printf(
							/* translators: %s: formatted view count number */
							esc_html( _n( '%s view', '%s views', $views, 'dantian-policy-management' ) ),
							esc_html( number_format_i18n( $views ) )
						);
						?>
					</span>
				</div>
			<?php endforeach; ?>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Get selected popular range from query parameter.
	 *
	 * @return string
	 */
	private function get_popular_range(): string {
		return Request::public_key( 'dpma_popular_range', array( '7d', 'all' ), '7d' );
	}

	/**
	 * Get popular document IDs and view counts for the selected range.
	 *
	 * @param int    $count Number of records to target.
	 * @param string $range Popularity range.
	 * @param bool   $exclude_ack_required Exclude acknowledgement-required documents.
	 * @return array<int, array{post_id:int, views:int}>
	 */
	private function get_popular_documents_data( int $count, string $range, bool $exclude_ack_required ): array {
		$document_cpt = Content_Keys::document();
		$safe_count   = max( 1, absint( $count ) );
		$query_limit  = min( max( $safe_count * 4, 12 ), 80 );
		$cache_key    = sprintf(
			'dpma_hub_popular_v%d_%s_%d_%d_%s',
			self::get_hub_cache_version(),
			$range,
			$query_limit,
			$exclude_ack_required ? 1 : 0,
			sanitize_key( $document_cpt )
		);

		$cached_entries = get_transient( $cache_key );
		if ( is_array( $cached_entries ) ) {
			return $cached_entries;
		}

		$entries = array();

		if ( 'all' === $range ) {
			// Named so the query orders by it (CAST AS SIGNED for NUMERIC): no
			// separate meta_key, and one postmeta join fewer.
			$meta_query = array(
				'views' => array(
					'key'     => View_Counter::POST_META_KEY,
					'value'   => 0,
					'compare' => '>',
					'type'    => 'NUMERIC',
				),
			);

			if ( $exclude_ack_required ) {
				$meta_query[] = array(
					'relation' => 'OR',
					array(
						'key'     => 'dpma_ack_required',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => 'dpma_ack_required',
						'value'   => '1',
						'compare' => '!=',
					),
				);
			}

			$query = new \WP_Query(
				array(
					'post_type'              => $document_cpt,
					'dpma_apply_visibility'  => false, // Shared transient across viewers; the caller applies visibility.
					'post_status'            => 'publish',
					'posts_per_page'         => $query_limit,
					'orderby'                => array( 'views' => 'DESC' ),
					'meta_query'             => $meta_query, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- meta_value ordering is unindexed; bounded at posts_per_page <= 80 (fields=ids) and cached 5 minutes by transient.
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);

			// fields=>ids queries never prime caches, so batch-warm the meta
			// cache once before the per-id reads below — otherwise each
			// get_post_meta() is its own round-trip (PERF-02, deep-audit
			// 2026-07-05). Bounded by $query_limit and behind the 5-min
			// transient, so the cost was minor but free to remove.
			if ( ! empty( $query->posts ) ) {
				update_meta_cache( 'post', array_map( 'intval', $query->posts ) );
			}

			foreach ( $query->posts as $post_id ) {
				$entries[] = array(
					'post_id' => absint( $post_id ),
					'views'   => absint( get_post_meta( $post_id, View_Counter::POST_META_KEY, true ) ),
				);
			}
		} else {
			global $wpdb;

			// No esc_sql(): the name is bound through the %i identifier
			// placeholder below, which quotes and escapes the identifier
			// itself. esc_sql() applies VALUE escaping rules first, so the two
			// together double-process the same string — and leaving it here
			// tells the next reader that esc_sql() is what protects the query.
			$table_name      = $wpdb->prefix . 'dpma_view_logs';
			$since           = gmdate( 'Y-m-d H:i:s', strtotime( '-7 days' ) );
			// This query used to interpolate three identifiers and a
			// conditional fragment, and was assigned to a variable before being run —
			// which cost it InterpolatedNotPrepared, NotPrepared and
			// UnescapedDBParameter suppressions between them. Now:
			// - the table identifiers bind via %i,
			// - the optional ack filter is a BOUND FLAG inside static SQL rather
			// than a spliced fragment ( %d = 0 short-circuits the branch, and
			// prepare() inlines the literal so MySQL constant-folds it away ),
			// - the ack filter is a NOT EXISTS subquery, not a LEFT JOIN: a join
			// against postmeta multiplies every view-log row by the number of
			// matching meta rows, which double-counts views for a document that
			// carries duplicate dpma_ack_required rows,
			// - the literal is passed straight to get_results( prepare( … ) ),
			// because WPCS reports NotPrepared when prepare()'s result is read
			// back out of a variable.
			// The only interpolation left in the SQL string is the generated run of
			// `%s` placeholders for the status list; every value binds through
			// prepare().
			//
			// F-S37-01 — a raw query never reaches Document_Status's posts_where
			// gate, so the retired (archived/superseded) rule is its own NOT
			// EXISTS here, ranked out before the LIMIT so a retired document
			// neither lists nor takes the place of an in-force one. The IN list is
			// one %s per status, built from the count exactly as the shared gate builds
			// it (Document_Status::add_active_status_where()), and the statuses are
			// merged into the bound values, so a new status is excluded here as there
			// (F-S48-04). The values go as one array because PHP does not allow a
			// positional argument after a spread.
			$exclude_ack_flag = $exclude_ack_required ? 1 : 0;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- 7-day aggregate over the plugin-owned view log joined to posts; fully prepared; result transient-cached 5 min below.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT view_logs.post_id, COUNT(*) AS views
                FROM %i view_logs
                INNER JOIN %i posts ON posts.ID = view_logs.post_id
                WHERE posts.post_type = %s
                AND posts.post_status = \'publish\'
                AND view_logs.viewed_at >= %s
                AND ( %d = 0 OR NOT EXISTS (
                    SELECT 1 FROM %i pm
                    WHERE pm.post_id = view_logs.post_id AND pm.meta_key = %s AND pm.meta_value = \'1\'
                ) )
                AND NOT EXISTS (
                    SELECT 1 FROM %i sm
                    WHERE sm.post_id = view_logs.post_id AND sm.meta_key = %s AND sm.meta_value IN ( ' . implode( ', ', array_fill( 0, count( Document_Status::INACTIVE_STATUSES ), '%s' ) ) . ' )
                )
                GROUP BY view_logs.post_id
                ORDER BY views DESC
                LIMIT %d',
					array_merge(
						array(
							$table_name,
							$wpdb->posts,
							$document_cpt,
							$since,
							$exclude_ack_flag,
							$wpdb->postmeta,
							'dpma_ack_required',
							$wpdb->postmeta,
							'dpma_document_status',
						),
						Document_Status::INACTIVE_STATUSES,
						array( $query_limit )
					)
				),
				ARRAY_A
			);
			if ( is_array( $rows ) ) {
				foreach ( $rows as $row ) {
					$entries[] = array(
						'post_id' => isset( $row['post_id'] ) ? absint( $row['post_id'] ) : 0,
						'views'   => isset( $row['views'] ) ? absint( $row['views'] ) : 0,
					);
				}
			}
		}

		set_transient( $cache_key, $entries, 5 * MINUTE_IN_SECONDS );

		return $entries;
	}
}
