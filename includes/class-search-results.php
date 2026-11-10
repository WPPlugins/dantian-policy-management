<?php
/**
 * Server-rendered search results for the `?dpma_search=` GET contract.
 *
 * Every search box (the `[dpma_search]` shortcode, the hub, the portal and the
 * single-document template) is a `<form method="get">` whose input is named
 * `dpma_search`. The search module intercepts the submit and searches in place,
 * but without JavaScript (or when the module fails to load) the submit reloads the
 * page with `?dpma_search=` and, before this class, nothing read it: the visitor
 * got the same empty page back (F-S7-01).
 *
 * This class is that page's results. It runs the search through the REST route
 * itself (`rest_do_request()` on `GET /dpma/v1/search`), so the server render gets
 * the same permission check, argument sanitising, anonymous rate limit,
 * visibility and password gating, fuzzy fallback and suggestions as the
 * module's request. There is one search, not a second query that could drift
 * from it.
 *
 * Without JavaScript, "Load more" is a link to the same page with
 * `dpma_search_page=N`; the page renders pages 1..N at once (one request of
 * `20 × N` results, capped at the route's 100), so earlier results stay on
 * screen as they do with the module. With JavaScript, the search module adopts
 * the region instead of fetching again: see `adoptServerResults()` in
 * `assets/js/frontend/search.js`, which reads the `data-dpma-server-*`
 * attributes this class writes.
 *
 * With no `dpma_search` in the request, the region is the empty, hidden
 * container it always was, and nothing else is printed.
 *
 * @package Dpma
 * @since   1.0.0
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Server-rendered search results.
 */
final class Search_Results {

	/**
	 * The search box's input name: the query parameter a submitted form carries.
	 */
	public const QUERY_VAR = 'dpma_search';

	/**
	 * How many pages of results the no-JavaScript "Load more" link has reached.
	 */
	public const PAGE_VAR = 'dpma_search_page';

	/**
	 * Results per page. The same page size the search module requests, so a
	 * page it loads after adopting the region continues where the server stopped.
	 */
	public const PER_PAGE = 20;

	/**
	 * The route's own `per_page` ceiling (`min( per_page, 100 )` in the handler).
	 */
	private const MAX_RESULTS = 100;

	/**
	 * Route responses already fetched in this request, keyed by query, scope and
	 * page count, so a page with several boxes of the same scope searches once.
	 *
	 * @var array<string, array{status:int,data:array}>
	 */
	private static array $responses = array();

	/**
	 * The submitted search, as the route will search for it.
	 *
	 * Sanitised the way the route sanitises `q` (sanitize_text_field()), so the
	 * query this page shows is exactly the one the results are for.
	 *
	 * @since 1.0.0
	 *
	 * @return string '' when no search was submitted.
	 */
	public static function query(): string {
		return trim( Request::public_text( self::QUERY_VAR ) );
	}

	/**
	 * Keep `?dpma_search=` pages out of search indexes.
	 *
	 * The no-JS contract makes every submitted search a crawlable URL, and each
	 * one runs the search and writes a search-log row (which also feeds the
	 * suggestion pool). Core does the same for its own `?s=` pages with
	 * `wp_robots_no_robots()`; this is that, for this plugin's query var. Hooked
	 * on `wp_robots` at boot (Plugin), because the shortcode renders inside post
	 * content, after `wp_head` on a classic theme, so a hook added while
	 * rendering would be too late.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string, bool|string> $robots Robots directives so far.
	 * @return array<string, bool|string>
	 */
	public static function robots( array $robots ): array {
		if ( '' === self::query() ) {
			return $robots;
		}
		return wp_robots_no_robots( $robots );
	}

	/**
	 * Echo hidden inputs for the public query vars already in the URL.
	 *
	 * The boxes are GET forms with `action=""`, and a browser drops the action
	 * URL's own query string when it submits a GET form. On a site with plain
	 * permalinks the page itself is identified by its query string (`?page_id=5`,
	 * `?p=12`), so without these the search landed on the front page. Only
	 * WordPress's public query vars are carried, which are exactly the ones that
	 * select the page; this class's own parameters are left for the form to set,
	 * and the version-preview args are never copied, so a search box on a
	 * preview page cannot carry the preview token into further URLs.
	 *
	 * Meant to sit inside the search `<form>`.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function render_query_fields(): void {
		global $wp;

		if ( ! ( $wp instanceof \WP ) || ! is_array( $wp->public_query_vars ) ) {
			return;
		}

		// Only what this URL's own query string asked for: a rewrite rule's vars are
		// in the path already. Request has taken this plugin's parameters out of the
		// query by now, so a form carries the page's address and not its state.
		$asked = array();
		wp_parse_str( Request::request_query_string(), $asked );

		foreach ( $wp->public_query_vars as $var ) {
			$var = (string) $var;
			if ( in_array( $var, array( self::QUERY_VAR, self::PAGE_VAR, 'dpma_preview_version', 'dpma_preview_token' ), true ) || ! isset( $asked[ $var ], $wp->query_vars[ $var ] ) || ! is_scalar( $wp->query_vars[ $var ] ) ) {
				continue;
			}

			$value = sanitize_text_field( wp_unslash( (string) $wp->query_vars[ $var ] ) );
			if ( '' === $value ) {
				continue;
			}
			?>
				<input type="hidden" name="<?php echo esc_attr( $var ); ?>" value="<?php echo esc_attr( $value ); ?>">
			<?php
		}
	}

	/**
	 * Echo the no-JavaScript "Save this search" form for a submitted search.
	 *
	 * The search boxes are GET forms, so their Save Search button cannot post a
	 * nonce without putting it in the search URL; it is a module-wired button.
	 * This is its server path (F-S8-01): once a search has been submitted, a
	 * signed-in visitor gets a small POST form naming that search, posting to
	 * `admin-post.php?action=dpma_save_search`, which runs the same save as the
	 * AJAX route (Saved_Items::post_save_search()). With JavaScript the saved-
	 * searches module takes the form's submit and saves in place instead.
	 *
	 * Also prints, once, the outcome of the last such post (an allowlisted code
	 * read through Redirect_Notice, never text from the URL).
	 *
	 * Meant to sit after render() inside a search box that offers saving.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function render_save_search_form(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$result = Saved_Items::saved_search_result( Saved_Items::SAVE_SEARCH_SCREEN );
		if ( null !== $result ) {
			$tone = 'saved' === $result['code'] ? 'dpma-message-success' : 'dpma-message-error';
			?>
			<p id="dpma-saved-search-notice" class="dpma-saved-search-notice <?php echo esc_attr( $tone ); ?>" role="status"><?php echo esc_html( $result['message'] ); ?></p>
			<?php
		}

		$query = self::query();
		if ( '' === $query ) {
			return;
		}
		?>
		<form class="dpma-save-search-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="dpma_save_search">
			<input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( 'dpma_frontend' ) ); ?>">
			<input type="hidden" name="query" value="<?php echo esc_attr( $query ); ?>">
			<button type="submit" class="dpma-button dpma-button-secondary dpma-save-search-submit">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: the submitted search query. */
						__( 'Save the search “%s”', 'dantian-policy-management' ),
						$query
					)
				);
				?>
			</button>
		</form>
		<?php
	}

	/**
	 * Echo a search box's results region.
	 *
	 * With no search submitted, this is the empty, hidden container the search
	 * module renders into. With one, it is the results, rendered with the same
	 * markup the module produces.
	 *
	 * @since 1.0.0
	 *
	 * @param string $tag_scope   Comma-separated tag slugs the box is scoped to (all must match).
	 * @param string $type_scope  Comma-separated document type slugs the box is scoped to.
	 * @param string $portal_base Portal base URL. When set, result links point into the portal.
	 * @return void
	 */
	public static function render( string $tag_scope = '', string $type_scope = '', string $portal_base = '' ): void {
		$query = self::query();

		if ( '' === $query ) {
			?>
			<div class="dpma-search-results" role="region" aria-label="<?php esc_attr_e( 'Search results', 'dantian-policy-management' ); ?>" hidden></div>
			<?php
			return;
		}

		$max_pages = (int) ( self::MAX_RESULTS / self::PER_PAGE );
		$pages     = min( max( 1, Request::public_id( self::PAGE_VAR ) ), $max_pages );
		$response  = self::fetch( $query, $tag_scope, $type_scope, $pages );
		$region_id = wp_unique_id( 'dpma-search-results-' );

		if ( 200 !== $response['status'] || ! isset( $response['data']['results'] ) || ! is_array( $response['data']['results'] ) ) {
			?>
			<div id="<?php echo esc_attr( $region_id ); ?>" class="dpma-search-results" role="region" aria-label="<?php esc_attr_e( 'Search results', 'dantian-policy-management' ); ?>" data-dpma-server-query="<?php echo esc_attr( $query ); ?>" data-dpma-server-page="1" data-dpma-server-pages="1" data-dpma-server-total="0" data-dpma-server-shown="0">
				<?php self::render_error( $response ); ?>
			</div>
			<?php
			return;
		}

		$data        = $response['data'];
		$results     = array_values( array_filter( $data['results'], 'is_array' ) );
		$shown       = count( $results );
		$fuzzy       = ! empty( $data['fuzzyMatch'] );
		$total       = $fuzzy ? $shown : max( $shown, (int) ( $data['total'] ?? 0 ) );
		$total_pages = $fuzzy ? 1 : max( 1, (int) ceil( $total / self::PER_PAGE ) );
		// The pages actually shown: a request for page 4 of a 30-result search shows two.
		$current     = $fuzzy ? 1 : max( 1, min( $pages, $total_pages ) );
		$suggestions = self::suggestions( $data['suggestions'] ?? null );
		?>
		<div id="<?php echo esc_attr( $region_id ); ?>" class="dpma-search-results" role="region" aria-label="<?php esc_attr_e( 'Search results', 'dantian-policy-management' ); ?>" data-dpma-server-query="<?php echo esc_attr( $query ); ?>" data-dpma-server-page="<?php echo esc_attr( (string) $current ); ?>" data-dpma-server-pages="<?php echo esc_attr( (string) $total_pages ); ?>" data-dpma-server-total="<?php echo esc_attr( (string) $total ); ?>" data-dpma-server-shown="<?php echo esc_attr( (string) $shown ); ?>">
			<?php if ( 0 === $shown ) : ?>
				<p class="dpma-no-results"><?php esc_html_e( 'No results found. Try different keywords.', 'dantian-policy-management' ); ?></p>
				<?php self::render_suggestions( $suggestions ); ?>
			<?php else : ?>
				<?php if ( $fuzzy ) : ?>
					<p class="dpma-fuzzy-match-notice" role="status"><?php esc_html_e( 'Showing approximate matches for your search.', 'dantian-policy-management' ); ?></p>
				<?php endif; ?>
				<div class="dpma-search-results-list" role="list" aria-label="<?php esc_attr_e( 'Search results', 'dantian-policy-management' ); ?>">
					<?php foreach ( $results as $item ) : ?>
						<?php self::render_item( $item, $query, $portal_base ); ?>
					<?php endforeach; ?>
				</div>
				<div class="dpma-search-pagination">
					<p class="dpma-search-results-count"><?php echo esc_html( self::count_text( $shown, $total ) ); ?></p>
					<?php if ( $current < $total_pages && $current < $max_pages ) : ?>
						<a class="dpma-load-more-btn" rel="nofollow" href="<?php echo esc_url( add_query_arg( self::PAGE_VAR, $current + 1 ) . '#' . $region_id ); ?>"><?php esc_html_e( 'Load more results', 'dantian-policy-management' ); ?></a>
					<?php endif; ?>
				</div>
				<?php self::render_suggestions( $suggestions ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * The route's "Did you mean" suggestions as non-empty strings.
	 *
	 * @param mixed $raw The response's `suggestions` value, if any.
	 * @return string[]
	 */
	private static function suggestions( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$suggestions = array();
		foreach ( $raw as $suggestion ) {
			if ( is_scalar( $suggestion ) && '' !== (string) $suggestion ) {
				$suggestions[] = (string) $suggestion;
			}
		}
		return $suggestions;
	}

	/**
	 * "Showing {shown} of {total} results", in the form the total takes.
	 *
	 * The same message the search module's island ships (showingXofYPlural), so
	 * one translation serves both.
	 *
	 * @param int $shown Results shown.
	 * @param int $total Results in all.
	 * @return string Unescaped.
	 */
	private static function count_text( int $shown, int $total ): string {
		return strtr(
			/* translators: {shown} is replaced with the number of results shown, {total} with the total; keep both tokens as written. */
			_n( 'Showing {shown} of {total} result', 'Showing {shown} of {total} results', $total, 'dantian-policy-management' ),
			array(
				'{shown}' => number_format_i18n( $shown ),
				'{total}' => number_format_i18n( $total ),
			)
		);
	}

	/**
	 * Run the search through the REST route, once per query, scope and page count.
	 *
	 * @param string $query      Search query.
	 * @param string $tag_scope  Tag scope.
	 * @param string $type_scope Type scope.
	 * @param int    $pages      How many pages of PER_PAGE results to fetch.
	 * @return array{status:int,data:array}
	 */
	private static function fetch( string $query, string $tag_scope, string $type_scope, int $pages ): array {
		$key = md5( wp_json_encode( array( $query, $tag_scope, $type_scope, $pages, get_current_user_id() ) ) );
		if ( isset( self::$responses[ $key ] ) ) {
			return self::$responses[ $key ];
		}

		$params = array(
			'q'        => $query,
			'page'     => 1,
			'per_page' => self::PER_PAGE * $pages,
		);
		if ( '' !== $tag_scope ) {
			$params['tag'] = $tag_scope;
		}
		if ( '' !== $type_scope ) {
			$params['type'] = $type_scope;
		}

		$request = new \WP_REST_Request( 'GET', '/dpma/v1/search' );
		$request->set_query_params( $params );

		// PV-F-S44-01 — the first render of a search is the search; the no-JS "Load
		// more" reload (more than one page of results) runs it again for the same
		// visitor, so that fetch is not logged a second time.
		// F-S38-01 — rest_do_request() skips the REST cookie nonce check, so a link from
		// another site would otherwise log its text against the signed-in visitor. A
		// search the visitor did not navigate to themselves still runs, but is not logged.
		$unlogged = $pages > 1 || ! Request::is_same_origin_navigation();
		$response = $unlogged
			? REST_API::without_search_logging( static fn() => rest_do_request( $request ) )
			: rest_do_request( $request );
		$data     = $response->get_data();

		self::$responses[ $key ] = array(
			'status' => (int) $response->get_status(),
			'data'   => is_array( $data ) ? $data : array(),
		);

		return self::$responses[ $key ];
	}

	/**
	 * Echo one result, with the markup the search module's renderResultItems() in dpma-search-render produces.
	 *
	 * @param array  $item        One entry of the route's `results`.
	 * @param string $query       The search, carried to the document as `highlight`.
	 * @param string $portal_base Portal base URL, or ''.
	 * @return void
	 */
	private static function render_item( array $item, string $query, string $portal_base ): void {
		$url     = isset( $item['url'] ) && is_string( $item['url'] ) ? $item['url'] : '';
		$portal  = '' !== $portal_base ? self::portal_url( $url, $portal_base ) : '';
		$target  = '' !== $portal ? $portal : $url;
		$href    = '' !== $target ? add_query_arg( 'highlight', rawurlencode( $query ), $target ) : '';
		$title   = isset( $item['title'] ) && is_scalar( $item['title'] ) ? (string) $item['title'] : '';
		$excerpt = isset( $item['excerpt'] ) && is_scalar( $item['excerpt'] ) ? (string) $item['excerpt'] : '';
		?>
					<div class="dpma-search-result-item" role="listitem">
						<a href="<?php echo esc_url( '' !== $href ? $href : '#' ); ?>"
						<?php
						if ( '' !== $portal_base ) :
							?>
							data-dpma-portal-resolved="1"
						<?php endif; ?> class="dpma-search-result-title"><?php echo esc_html( $title ); ?></a>
						<?php if ( '' !== $excerpt ) : ?>
							<p class="dpma-search-result-excerpt"><?php echo esc_html( $excerpt ); ?></p>
						<?php endif; ?>
					</div>
		<?php
	}

	/**
	 * The portal URL for a result, or '' when it cannot be derived.
	 *
	 * Mirrors the search module's derivePortalUrl(): a same-site permalink's last
	 * path segment is the slug; a permalink with no path segment (plain permalinks,
	 * `/?p=123`), a non-pretty permalink (`/sub/?p=123`, whose last path segment is
	 * the install's directory, not a slug) or one on another host keeps its own URL.
	 * A portal base that carries a query string (`…?page_id=5/`) cannot take a slug
	 * path, so it derives nothing either.
	 *
	 * @param string $url         The result's permalink.
	 * @param string $portal_base Portal base URL.
	 * @return string
	 */
	private static function portal_url( string $url, string $portal_base ): string {
		if ( false !== strpos( $portal_base, '?' ) ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) || ! is_array( $home ) ) {
			return '';
		}

		// A query-shaped permalink names its post in the query, so its path has no slug to lift.
		if ( isset( $parts['query'] ) ) {
			parse_str( (string) $parts['query'], $query_args );
			if ( array_intersect_key( $query_args, array_flip( array( 'p', 'page_id', 'attachment_id', 'post_type', 'name', 'pagename' ) ) ) ) {
				return '';
			}
		}

		$host = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
		if ( '' !== $host && strtolower( (string) ( $home['host'] ?? '' ) ) !== $host ) {
			return '';
		}

		$segments = array_values(
			array_filter(
				explode( '/', (string) ( $parts['path'] ?? '' ) ),
				static function ( string $segment ): bool {
					return '' !== $segment;
				}
			)
		);
		$slug     = (string) end( $segments );
		if ( '' === $slug ) {
			return '';
		}

		return trailingslashit( untrailingslashit( $portal_base ) . '/' . $slug );
	}

	/**
	 * Echo "Did you mean" suggestions as links that search again.
	 *
	 * The search module swaps them for its buttons when it adopts the region.
	 *
	 * @param string[] $suggestions Suggested queries.
	 * @return void
	 */
	private static function render_suggestions( array $suggestions ): void {
		if ( array() === $suggestions ) {
			return;
		}
		?>
				<div class="dpma-search-suggestions" role="region" aria-label="<?php esc_attr_e( 'Search suggestions', 'dantian-policy-management' ); ?>">
					<p class="dpma-search-suggestions__label"><?php esc_html_e( 'Did you mean:', 'dantian-policy-management' ); ?></p>
					<ul class="dpma-search-suggestions__list">
						<?php foreach ( $suggestions as $suggestion ) : ?>
							<li><a class="dpma-suggestion-btn" rel="nofollow" href="<?php echo esc_url( remove_query_arg( self::PAGE_VAR, add_query_arg( self::QUERY_VAR, rawurlencode( $suggestion ) ) ) ); ?>"><?php echo esc_html( $suggestion ); ?></a></li>
						<?php endforeach; ?>
					</ul>
				</div>
		<?php
	}

	/**
	 * Echo the message for a search the route refused or failed.
	 *
	 * A 401 is the secure default refusing an anonymous visitor (RF-07): they get
	 * a way to log in, not a generic error. A refusal with its own message (the
	 * anonymous rate limit) shows that message.
	 *
	 * @param array{status:int,data:array} $response What fetch() returned.
	 * @return void
	 */
	private static function render_error( array $response ): void {
		if ( 401 === $response['status'] ) {
			?>
				<p class="dpma-no-results"><?php esc_html_e( 'Please log in to search.', 'dantian-policy-management' ); ?> <a class="dpma-search-login-link" href="<?php echo esc_url( wp_login_url( add_query_arg( array() ) ) ); ?>"><?php esc_html_e( 'Log in', 'dantian-policy-management' ); ?></a></p>
			<?php
			return;
		}

		$message = isset( $response['data']['message'] ) && is_string( $response['data']['message'] ) && 429 === $response['status']
			? $response['data']['message']
			: __( 'An error occurred. Please try again.', 'dantian-policy-management' );
		?>
				<p class="dpma-no-results"><?php echo esc_html( $message ); ?></p>
		<?php
	}
}
