<?php
/**
 * Saved Items shortcodes ([dpma_bookmarks], [dpma_saved_searches]).
 *
 * Per-user bookmarks and saved searches for logged-in visitors. Storage and
 * AJAX live in {@see \Dpma\Saved_Items}; these renderers produce the read-side
 * views. For logged-out users both shortcodes show the shared login gate by
 * default (F-GATE-VOICES); a site can opt back into empty output (e.g. for a
 * public, hub-embedded instance) via the `dpma_saved_items_login_prompt`
 * filter — see
 * {@see Shortcodes_Saved_Items_Trait::saved_items_logged_out_markup()}.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Trait Shortcodes_Saved_Items_Trait
 */
trait Shortcodes_Saved_Items_Trait {

	/**
	 * Hard ceiling on bookmarked documents one render lists (F-S37-03).
	 *
	 * The list is already bounded where it is written (`dpma_bookmarks_limit`,
	 * default 20), and the query is sized from the list itself. The ceiling only
	 * matters for a site that sets that filter to 0 (unlimited): the query stays
	 * bounded and the view says it is showing the first N, never a silent cut.
	 */
	private const BOOKMARKS_DISPLAY_MAX = 500;

	/**
	 * Build the current front-end URL to use as a login redirect target.
	 *
	 * Starts from `$wp->request` (the parsed, rewritten path) rather than
	 * trusting `$_SERVER` values directly, then re-attaches the request's query
	 * string through the plugin's sanitising reader. `$wp->request` carries
	 * no query string, so without it a plain-permalink page (`?page_id=12`,
	 * empty path) came back as the home page and a shortcode's own arguments
	 * (`dpma_search`) were lost. The result is validated against the allowed
	 * redirect hosts, so it cannot become an open redirect.
	 *
	 * @return string Absolute current URL, unescaped — callers escape at output.
	 */
	private function current_frontend_url(): string {
		global $wp;

		if ( isset( $wp->request ) ) {
			$base  = home_url( '' !== $wp->request ? user_trailingslashit( $wp->request ) : '/' );
			$query = Request::request_query_string();
			$url   = '' === $query ? $base : $base . '?' . $query;

			return wp_validate_redirect( $url, home_url( '/' ) );
		}

		return home_url( '/' );
	}

	/**
	 * Shared gate for LOGGED-OUT visitors (F-GATE-VOICES).
	 *
	 * Every frontend shortcode's `! is_user_logged_in()` guard renders this
	 * instead of its own ad-hoc markup, so wording is consistent AND the
	 * visitor always gets a real way to log back in — never a dead end.
	 * Does not change what a shortcode is gated on; only standardises the
	 * OUTPUT of an already-failed guard.
	 *
	 * @param string $message Optional shortcode-specific context sentence,
	 *                        e.g. "Please log in to view your acknowledgements.".
	 *                        Falls back to a generic message when empty.
	 * @return string Escaped HTML notice with a login link.
	 */
	protected function render_login_gate( string $message = '' ): string {
		if ( '' === $message ) {
			$message = __( 'Please log in to view this content.', 'dantian-policy-management' );
		}

		$login_url = wp_login_url( $this->current_frontend_url() );

		// 2E-004 / journey F-2: a login prompt is an expected state, not an
		// error — carry the neutral/informational modifier (styled in
		// frontend.css) on this shared gate, which serves every personal
		// surface (bookmarks, saved searches, my-acks, pending approvals…).
		return '<p class="dpma-access-denied dpma-access-denied--login">'
			. esc_html( $message )
			. ' <a class="dpma-access-denied__login-link" href="' . esc_url( $login_url ) . '">'
			. esc_html__( 'Log in', 'dantian-policy-management' )
			. '</a></p>';
	}

	/**
	 * Shared gate for LOGGED-IN but unauthorised visitors (F-GATE-VOICES).
	 *
	 * Used by capability/visibility guards where the visitor is already
	 * authenticated, so no login link is offered — it would be misleading
	 * (logging in again grants nothing they don't already have). Does not
	 * change what a shortcode is gated on; only standardises the OUTPUT of
	 * an already-failed guard.
	 *
	 * 2E-007: a denial with nowhere to go is a dead end. When the caller has
	 * a genuine onward destination the visitor CAN see (e.g. their own
	 * acknowledgements), pass $onward_url/$onward_label to append a link.
	 * Callers must only pass a URL that actually resolves (see
	 * {@see resolve_my_acknowledgements_page_url()}) — never invent one; a
	 * wrong link is worse than no link.
	 *
	 * @param string $message      Optional shortcode-specific context sentence.
	 *                             Falls back to a generic message when empty.
	 * @param string $onward_url   Optional URL to a surface the visitor CAN
	 *                             see. Omit (default '') when no resolvable
	 *                             target exists — no link is rendered.
	 * @param string $onward_label Optional label for the onward link. Falls
	 *                             back to a generic label when $onward_url is
	 *                             set but no label is given.
	 * @return string Escaped HTML notice.
	 */
	protected function render_permission_gate( string $message = '', string $onward_url = '', string $onward_label = '' ): string {
		if ( '' === $message ) {
			$message = __( 'You do not have permission to view this content.', 'dantian-policy-management' );
		}

		$html = '<p class="dpma-access-denied">' . esc_html( $message );

		if ( '' !== $onward_url ) {
			if ( '' === $onward_label ) {
				$onward_label = __( 'View your own acknowledgements', 'dantian-policy-management' );
			}

			$html .= ' <a class="dpma-access-denied__onward-link" href="' . esc_url( $onward_url ) . '">'
				. esc_html( $onward_label )
				. '</a>';
		}

		$html .= '</p>';

		return $html;
	}

	/**
	 * Resolve the "My Acknowledgements" page URL, if one is known (2E-007).
	 *
	 * Unlike the Document Hub (`dpma_hub_page` — a dedicated Settings field
	 * an admin can point at any existing page, see
	 * {@see resolve_hub_page_url()}), this plugin has no general settings
	 * field for the My Acknowledgements page. The only tracked source is the
	 * Setup Wizard's `dpma_wizard_page_my_acks` option, written when the
	 * wizard creates that page. Degrades to '' (no link rendered by callers)
	 * when the wizard was never run, that page wasn't created, or it has since
	 * been trashed or deleted — a wrong guess would be worse than no link.
	 *
	 * @return string Absolute URL, or '' when no page is known.
	 */
	private function resolve_my_acknowledgements_page_url(): string {
		$page_id = \Dpma\Wizard_Pages::live_page_id( 'my_acks' );

		if ( ! $page_id ) {
			return '';
		}

		$permalink = get_permalink( $page_id );

		return $permalink ? $permalink : '';
	}

	/**
	 * Build the logged-out markup for the saved-items shortcodes.
	 *
	 * Saved items are per-user features with no public equivalent. By
	 * default a logged-out visitor now sees the shared login gate
	 * (F-GATE-VOICES) so they always have a way to log in rather than a
	 * silent dead end. A site that deliberately embeds these shortcodes on
	 * a public, anonymous-heavy page (e.g. the public Hub) and prefers no
	 * login-prompt noise can opt back into the old blank-output behaviour
	 * by returning false from the filter below.
	 *
	 * @param string $context Which shortcode is rendering: 'bookmarks' | 'saved_searches'.
	 * @return string Login-gate markup by default, or an empty string when
	 *                the site has opted out via the filter.
	 */
	private function saved_items_logged_out_markup( string $context ): string {
		/**
		 * Filter whether logged-out visitors see a login prompt for saved items.
		 *
		 * Defaults to true: the [dpma_bookmarks] and [dpma_saved_searches]
		 * shortcodes show the shared `dpma-access-denied` login gate to
		 * logged-out visitors so they always have a way to log in instead of
		 * a silent blank page (F-GATE-VOICES). Return false to render nothing
		 * instead — e.g. when embedding on a public hub page where most
		 * visitors are anonymous and a login prompt would be noise.
		 *
		 * @param bool   $show_prompt Whether to show the login prompt. Default true.
		 * @param string $context     Which shortcode is rendering: 'bookmarks' | 'saved_searches'.
		 */
		if ( ! apply_filters( 'dpma_saved_items_login_prompt', true, $context ) ) {
			return '';
		}

		return $this->render_login_gate( __( 'Please log in to view your saved items.', 'dantian-policy-management' ) );
	}

	/**
	 * Resolve the configured Document Hub page URL, if one is set.
	 *
	 * Mirrors the `dpma_hub_page` option resolution used elsewhere in the
	 * plugin (e.g. {@see Document_Template} breadcrumb rendering) so the
	 * saved-items empty states can link back to the hub when its URL is
	 * known, and degrade to plain text when no hub page is configured yet.
	 *
	 * @return string Absolute hub URL, or '' when no hub page is configured.
	 */
	private function resolve_hub_page_url(): string {
		$hub_page_id = absint( get_option( 'dpma_hub_page', 0 ) );

		if ( ! $hub_page_id ) {
			return '';
		}

		$permalink = get_permalink( $hub_page_id );

		return $permalink ? $permalink : '';
	}

	/**
	 * Render the [dpma_bookmarks] shortcode.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_bookmarks( array $atts = array() ): string {
		// Logged-out users get the shared login gate by default (F-GATE-VOICES)
		// — bookmarks are a per-user feature with no public equivalent. A site
		// embedding this on a public, anonymous-heavy page (e.g. the Hub) can
		// opt back into empty output via the `dpma_saved_items_login_prompt`
		// filter (see saved_items_logged_out_markup()).
		if ( ! is_user_logged_in() ) {
			return $this->saved_items_logged_out_markup( 'bookmarks' );
		}

		// Per-render tag scope: the explicit `tag="…"` attribute, a comma-separated
		// list of tag slugs that a document must ALL carry. There is no implicit
		// scope from the request.
		$tag_attr  = isset( $atts['tag'] ) ? (string) $atts['tag'] : '';
		$tag_scope = self::parse_tag_scope( $tag_attr );

		/**
		 * Filter the H2 section heading label for the [dpma_bookmarks] shortcode.
		 *
		 * Return an empty string to suppress the heading entirely.
		 *
		 * @param string $label Default heading text.
		 */
		$heading_label = (string) apply_filters( 'dpma_bookmarks_heading', __( 'Bookmarked Documents', 'dantian-policy-management' ) );
		$heading_html  = ( '' !== $heading_label )
			? '<h2 class="dpma-section-heading dpma-bookmarks-heading">' . esc_html( $heading_label ) . '</h2>'
			: '';

		$saved_items = Saved_Items::instance();
		$bookmarks   = $saved_items->get_bookmarks( get_current_user_id() );

		if ( empty( $bookmarks ) ) {
			$hub_url    = $this->resolve_hub_page_url();
			$hub_phrase = $hub_url
				? '<a href="' . esc_url( $hub_url ) . '">' . esc_html__( 'document hub', 'dantian-policy-management' ) . '</a>'
				: esc_html__( 'document hub', 'dantian-policy-management' );

			$cta = '<p class="dpma-no-results dpma-no-results--cta">'
				. esc_html__( 'You have no bookmarked documents yet.', 'dantian-policy-management' )
				. ' '
				. sprintf(
					/* translators: 1: "document hub" phrase, linked to the hub page when one is configured. 2: bookmark star icon. */
					esc_html__( 'Browse the %1$s, open a document, and use the bookmark icon %2$s on the document page to save it here.', 'dantian-policy-management' ),
					$hub_phrase,
					'<span aria-hidden="true">&#9734;</span>'
				)
				. '</p>';
			return $heading_html . $cta;
		}

		$document_cpt = Content_Keys::document();
		$query_args   = array(
			'post_type'      => $document_cpt,
			'dpma_apply_visibility' => true, // Viewer listing: SQL pre-filter; the per-item check below stays the backstop.
			'post_status'    => 'publish',
			'posts_per_page' => min( count( $bookmarks ), self::BOOKMARKS_DISPLAY_MAX ),
			'no_found_rows'  => true, // PERF-F5-R: found_posts/max_num_pages never read here.
			// F-S51-01: the list prints a title and a permalink and asks the visibility gate; none of that reads a term.
			'update_post_term_cache' => false,
			// S71-03: nor meta. The gate's own keys are primed per id by get_bookmarks() (Visibility::prime_gate_meta()); a third-party read falls back to core's per-post fetch.
			'update_post_meta_cache' => false,
			'post__in'       => $bookmarks,
			'orderby'        => 'post__in',
		);

		// Constrain bookmark display to the tag scope (intersection of the
		// bookmarked docs with the scope tag set). The user's underlying
		// bookmark list is not narrowed — only this rendered view is filtered.
		if ( array() !== $tag_scope ) {
			$tag_tax = Content_Keys::document_tag();
			if ( taxonomy_exists( $tag_tax ) ) {
				$query_args = Query_Args::with_tax_query(
					$query_args,
					array(
						array(
							'taxonomy' => $tag_tax,
							'field'    => 'slug',
							'terms'    => $tag_scope,
							'operator' => 'AND',
						),
					)
				);
			}
		}

		$query      = new \WP_Query( $query_args );
		$visibility = Visibility::instance();

		// F-S53-04 / F-S52-04: walk the fetched rows directly (no the_post(), so no
		// global $post to restore) and count what is actually printed — tag scope
		// and the per-item gate both narrow it below the query's row count.
		$items   = '';
		$printed = 0;
		foreach ( $query->posts as $post ) {
			if ( ! $visibility->user_can_view( $post->ID ) ) {
				continue;
			}
			$items .= '<li class="dpma-document-item">'
				. '<a class="dpma-document-item__link" href="' . esc_url( get_permalink( $post ) ) . '">' . esc_html( get_the_title( $post ) ) . '</a>'
				. '</li>';
			++$printed;
		}

		if ( 0 === $printed ) {
			return $heading_html . '<p class="dpma-no-results">' . esc_html__( 'No bookmarked documents available.', 'dantian-policy-management' ) . '</p>';
		}

		return $heading_html
			. '<ul class="dpma-document-list dpma-bookmarks-list" role="list">' . $items . '</ul>'
			. $this->bookmarks_truncation_note( $printed, count( $bookmarks ), self::BOOKMARKS_DISPLAY_MAX );
	}

	/**
	 * The notice shown when the bookmark list is longer than one render lists.
	 *
	 * States how many rows this render printed (after tag scope and visibility)
	 * against how many bookmarks the user has, never the query ceiling.
	 *
	 * @param int $printed     Rows this render printed.
	 * @param int $total       Bookmarks the user has.
	 * @param int $display_max Most one render lists.
	 * @return string Escaped markup, or '' when everything is listed.
	 */
	private function bookmarks_truncation_note( int $printed, int $total, int $display_max ): string {
		if ( $total <= $display_max ) {
			return '';
		}

		return '<p class="dpma-bookmarks-note">' . esc_html(
			sprintf(
				/* translators: 1: number of bookmarked documents listed, 2: total number of bookmarks. */
				_n( 'Showing %1$s of your %2$s bookmarked document.', 'Showing %1$s of your %2$s bookmarked documents.', $total, 'dantian-policy-management' ),
				number_format_i18n( $printed ),
				number_format_i18n( $total )
			)
		) . '</p>';
	}

	/**
	 * Split a comma-separated tag scope into sanitized slugs.
	 *
	 * WP_Tax_Query reads a string `terms` value as ONE slug, so "hr,finance"
	 * would match no term and empty the list; the scope has to be an array of
	 * slugs before it reaches the query.
	 *
	 * @param string $scope Comma-separated tag slugs.
	 * @return string[] Sanitized slugs, no empties, no duplicates; empty when unscoped.
	 */
	private static function parse_tag_scope( string $scope ): array {
		return array_values(
			array_unique(
				array_filter(
					array_map( 'sanitize_title', array_map( 'trim', explode( ',', $scope ) ) ),
					static function ( $slug ) {
						return '' !== $slug;
					}
				)
			)
		);
	}

	/**
	 * Render the [dpma_saved_searches] shortcode.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_saved_searches( array $atts = array() ): string {
		// Logged-out users get the shared login gate by default (F-GATE-VOICES)
		// — saved searches are a per-user feature with no public equivalent. A
		// site embedding this on a public, anonymous-heavy page (e.g. the Hub)
		// can opt back into empty output via the `dpma_saved_items_login_prompt`
		// filter (see saved_items_logged_out_markup()).
		if ( ! is_user_logged_in() ) {
			return $this->saved_items_logged_out_markup( 'saved_searches' );
		}

		$atts = shortcode_atts(
			array(
				'target' => 'dpma-search-input',
			),
			$atts,
			'dpma_saved_searches'
		);

		// F-S48-03 — `target` is an element id the module passes to getElementById(),
		// so it is canonicalised to the id shape here, where the attribute is read:
		// sanitize_html_class() keeps [A-Za-z0-9_-] and falls back to the default
		// when nothing is left. Escaping at the echo is not a substitute for this.
		$atts['target'] = sanitize_html_class( (string) $atts['target'], 'dpma-search-input' );

		// The apply and remove buttons are wired by the entry module, and the list is
		// styled by the base sheet that module's enqueue brings (frontend.css); the
		// reports sheet holds none of its rules (S5-04). Queue them here so a render
		// outside post_content (widget, block template, page builder, do_shortcode())
		// is not a dead list (XD-php-039). The list's glyphs are inline SVG, so no icon
		// font is requested.
		Plugin::enqueue_frontend_entry();

		/**
		 * Filter the H2 section heading label for the [dpma_saved_searches] shortcode.
		 *
		 * Return an empty string to suppress the heading entirely.
		 *
		 * @param string $label Default heading text.
		 */
		$heading_label = (string) apply_filters( 'dpma_saved_searches_heading', __( 'Saved Searches', 'dantian-policy-management' ) );
		$heading_html  = ( '' !== $heading_label )
			? '<h2 class="dpma-section-heading dpma-saved-searches-heading">' . esc_html( $heading_label ) . '</h2>'
			: '';

		$saved_items    = Saved_Items::instance();
		$saved_searches = $saved_items->get_saved_searches( get_current_user_id() );

		// F-S8-01: the outcome of a no-JS removal, shown once above the list — or
		// the confirm step that removal asked for, naming the row to confirm.
		$notice_html = '';
		$confirm_key = '';
		$notice      = Saved_Items::saved_search_result( Saved_Items::DELETE_SEARCH_SCREEN );
		if ( null !== $notice && 'confirm' === $notice['code'] ) {
			$confirm_key = $notice['key'];
		} elseif ( null !== $notice ) {
			$notice_html = '<p id="dpma-saved-search-notice" class="dpma-saved-search-notice '
				. esc_attr( 'removed' === $notice['code'] ? 'dpma-message-success' : 'dpma-message-error' )
				. '" role="status">' . esc_html( $notice['message'] ) . '</p>';
		}

		if ( empty( $saved_searches ) ) {
			return $heading_html . $notice_html . $this->render_saved_searches_empty_state( $this->resolve_hub_page_url() );
		}

		// F-S8-01: apply is a real link — the hub (else this page) carrying the
		// query as `?dpma_search=`, which Search_Results renders server-side and
		// search.js auto-runs. With JavaScript the module fills a same-page search
		// box instead when one exists, and otherwise lets the link navigate.
		$hub_url    = $this->resolve_hub_page_url();
		$apply_base = '' !== $hub_url
			? $hub_url
			: remove_query_arg( array( Search_Results::QUERY_VAR, Search_Results::PAGE_VAR ) );

		// Remove is a POST form to admin-post.php (the same removal as the AJAX
		// route). Destructive, so without JavaScript the first post only asks: it
		// comes back here with a confirm step naming the row (above), and that row
		// draws its confirm form. Cancel is simply this page again.
		$post_url   = admin_url( 'admin-post.php' );
		$nonce      = wp_create_nonce( 'dpma_frontend' );
		$cancel_url = remove_query_arg( array( Search_Results::PAGE_VAR ) );

		ob_start();
		echo wp_kses_post( $heading_html . $notice_html );
		?>
		<ul class="dpma-saved-searches-list" role="list">
			<?php foreach ( $saved_searches as $search ) : ?>
				<?php $confirming = '' !== $confirm_key && hash_equals( $saved_items->saved_search_key( (string) $search['query'] ), $confirm_key ); ?>
				<li class="dpma-saved-search-item">
					<a class="dpma-saved-search-apply" href="<?php echo esc_url( add_query_arg( Search_Results::QUERY_VAR, rawurlencode( (string) $search['query'] ), $apply_base ) ); ?>" data-query="<?php echo esc_attr( $search['query'] ); ?>" data-target="<?php echo esc_attr( $atts['target'] ); ?>">
						<?php dpma_icon( 'search' ); ?>
						<span class="dpma-saved-search-query"><?php echo esc_html( $search['query'] ); ?></span>
					</a>
					<?php if ( $confirming ) : ?>
						<form id="dpma-saved-search-confirm" class="dpma-saved-search-confirm" method="post" action="<?php echo esc_url( $post_url ); ?>">
							<input type="hidden" name="action" value="dpma_delete_saved_search">
							<input type="hidden" name="nonce" value="<?php echo esc_attr( $nonce ); ?>">
							<input type="hidden" name="query" value="<?php echo esc_attr( $search['query'] ); ?>">
							<input type="hidden" name="confirmed" value="1">
							<span class="dpma-saved-search-confirm__text"><?php echo esc_html( sprintf( /* translators: %s: the saved search query. */ __( 'Remove saved search “%s”?', 'dantian-policy-management' ), $search['query'] ) ); ?></span>
							<button type="submit" class="dpma-button dpma-button-secondary"><?php esc_html_e( 'Remove', 'dantian-policy-management' ); ?></button>
							<a class="dpma-saved-search-confirm__cancel" href="<?php echo esc_url( $cancel_url ); ?>"><?php esc_html_e( 'Cancel', 'dantian-policy-management' ); ?></a>
						</form>
					<?php else : ?>
						<form class="dpma-saved-search-remove-form" method="post" action="<?php echo esc_url( $post_url ); ?>">
							<input type="hidden" name="action" value="dpma_delete_saved_search">
							<input type="hidden" name="nonce" value="<?php echo esc_attr( $nonce ); ?>">
							<input type="hidden" name="query" value="<?php echo esc_attr( $search['query'] ); ?>">
							<button type="submit" class="dpma-saved-search-remove" data-query="<?php echo esc_attr( $search['query'] ); ?>">
								<?php dpma_icon( 'no-alt' ); ?>
								<?php // XD-php-041 — a per-row accessible name; the old shared `title` read identically on every button. ?>
								<span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: the saved search query. */ __( 'Remove saved search “%s”', 'dantian-policy-management' ), $search['query'] ) ); ?></span>
							</button>
						</form>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>
		<?php
		// The empty-state guidance, ready for the client to swap in when the last
		// saved search is removed (saved-searches.js). The copy is translated and
		// hub-linked on the server only, so it is shipped inert in a <template>
		// built by the same method as the empty branch above: the two cannot drift.
		?>
		<template class="dpma-saved-searches-empty"><?php echo wp_kses_post( $this->render_saved_searches_empty_state( $hub_url ) ); ?></template>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The "no saved searches yet" guidance paragraph for [dpma_saved_searches].
	 *
	 * Rendered when the user has none, and also shipped in a <template> beside a
	 * populated list so the client can show it when the last item is removed.
	 *
	 * @param string $hub_url The hub page URL, or '' when none is configured.
	 * @return string Escaped HTML for the paragraph.
	 */
	private function render_saved_searches_empty_state( string $hub_url ): string {
		$hub_phrase = $hub_url
			? '<a href="' . esc_url( $hub_url ) . '">' . esc_html__( 'policy hub', 'dantian-policy-management' ) . '</a>'
			: esc_html__( 'policy hub', 'dantian-policy-management' );

		return '<p class="dpma-no-results dpma-no-results--cta">'
			. esc_html__( 'No saved searches yet.', 'dantian-policy-management' )
			. ' '
			. sprintf(
				/* translators: 1: "policy hub" phrase, linked to the hub page when one is configured. 2: the "Save Search" button label. */
				esc_html__( 'Run a search in the %1$s, then click %2$s to find it here quickly later.', 'dantian-policy-management' ),
				$hub_phrase,
				'<em>' . esc_html__( 'Save Search', 'dantian-policy-management' ) . '</em>'
			)
			. '</p>';
	}
}
