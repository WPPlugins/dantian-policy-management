<?php
/**
 * The one reader of request parameters the plugin does not act on as a write.
 *
 * Three kinds of read live here, and only here, so the justification is written
 * once instead of once per call site:
 *
 * - **Admin parameters** ({@see Request::get_key()}, {@see Request::get_text()},
 *   {@see Request::get_id()}, {@see Request::has_get()}). A list screen's `orderby`, a settings tab, the
 *   post being edited, a notice code, on a screen a capability already guards.
 *   Every one is sanitised by type on the way out, and a caller that has a
 *   fixed set of valid values passes it as the allow-list. A write handler
 *   may use them only after it has verified its nonce
 *   (`Ack_Campaigns::handle_toggle_archive()`, `File_Import::handle_clear_review()`).
 * - **Public parameters** ({@see Request::public_key()},
 *   {@see Request::public_text()}, {@see Request::public_slug()},
 *   {@see Request::public_id()}, {@see Request::public_has()}). What a visitor's
 *   URL carries to a page anyone can load: a search, a page number, a PDF
 *   download. They are named in {@see Request::PUBLIC_PARAMS} and arrive through
 *   WordPress's own request parser, never from a superglobal. They can have
 *   effects a screen's parameters cannot: a search leaves a search-log row, and
 *   a download renders a PDF. So each such route carries its own limit (the
 *   same-origin check, visibility, the rate limit) rather than relying on the
 *   parameter being harmless.
 * - **Core-verified form fields** ({@see Request::term_form_field()},
 *   {@see Request::is_inline_edit_save()}). A hook that fires after core
 *   processed a form is handed no nonce and no values, so the reader checks the
 *   nonce core's own form carried before it returns anything. Nothing is read
 *   on trust that "core already checked".
 *
 * {@see Request::request_query_string()} and
 * {@see Request::is_same_origin_navigation()} read single `$_SERVER` keys for
 * either kind of page.
 *
 * Otherwise a write handler reads its own fields, in the function that verifies
 * its nonce. An `admin-post.php` route is never parsed, so it has no public
 * parameters. One that a visitor's link reaches uses the admin readers, and
 * proves its own token or sign-in before it acts on what they return.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Sanitising request reader.
 */
final class Request {

	/**
	 * The parameters a public page reads, by their fixed names.
	 *
	 * The numbered names of later FAQ lists on a page are added by
	 * {@see Request::public_names()}.
	 */
	public const PUBLIC_PARAMS = array(
		'dpma_search',
		'dpma_search_page',
		'highlight',
		'dpma_popular_range',
		'dpma_confirm',
		'dpma_version',
		'dpma_fingerprint',
		'dpma_ack_user',
		'dpma_section',
		'docs',
		'dpma_feedback',
		'dpma_feedback_for',
		'dpma_gate_return',
		'dpma_download_pdf',
		'dpma_pdf_post',
		'dpma_faq_q',
		'dpma_faq_page',
	);

	/**
	 * FAQ lists on one page whose search and page parameters are registered.
	 *
	 * WordPress only parses names it was told about, so the numbered names need
	 * a limit. A list past it still renders and its script still pages it; only
	 * its no-JavaScript search and paging read nothing.
	 */
	public const MAX_FAQ_LISTS = 20;

	/**
	 * This request's public parameters, as WordPress parsed them (slashed).
	 *
	 * @var array<string, mixed>
	 */
	private static array $public_vars = array();

	/**
	 * Public names something else on the site also registered.
	 *
	 * @var string[]
	 */
	private static array $shared_vars = array();

	/**
	 * Every public parameter name, the numbered FAQ names included.
	 *
	 * @return string[]
	 */
	private static function public_names(): array {
		$names = self::PUBLIC_PARAMS;
		for ( $list = 2; $list <= self::MAX_FAQ_LISTS; $list++ ) {
			$names[] = 'dpma_faq_q_' . $list;
			$names[] = 'dpma_faq_page_' . $list;
		}
		return $names;
	}

	/**
	 * Tell WordPress to parse the public parameters.
	 *
	 * Hooked to `query_vars` late, so a name another plugin already registered
	 * is seen here. `docs` and `highlight` are ordinary words, and a post type
	 * called `docs` has that query var: such a name is remembered as shared.
	 *
	 * @param string[] $vars Registered public query vars.
	 * @return string[]
	 */
	public static function register_public_vars( array $vars ): array {
		$names             = self::public_names();
		self::$shared_vars = array_values( array_intersect( $names, $vars ) );

		return array_values( array_unique( array_merge( $vars, $names ) ) );
	}

	/**
	 * Take the public parameters out of the query before WP_Query sees them.
	 *
	 * Hooked to `request`, which runs after WordPress has read them and before
	 * the main query is built. WP_Query treats a home request as the static
	 * front page only when the query holds nothing but paging arguments, so a
	 * `dpma_search` left in place would turn a hub on the front page into the
	 * blog index. A shared name is read and left where it is, because the query
	 * belongs to whatever else registered it.
	 *
	 * @param array<string, mixed> $vars Parsed query vars.
	 * @return array<string, mixed> The query vars without this plugin's parameters.
	 */
	public static function capture_public_vars( array $vars ): array {
		self::$public_vars = array();
		foreach ( self::public_names() as $name ) {
			if ( ! array_key_exists( $name, $vars ) ) {
				continue;
			}

			self::$public_vars[ $name ] = $vars[ $name ];
			if ( ! in_array( $name, self::$shared_vars, true ) ) {
				unset( $vars[ $name ] );
			}
		}
		return $vars;
	}

	/**
	 * A public parameter's unslashed value, or null when absent or not a scalar.
	 *
	 * @param string $name Parameter name.
	 * @return string|null
	 */
	private static function public_value( string $name ): ?string {
		if ( ! isset( self::$public_vars[ $name ] ) || ! is_scalar( self::$public_vars[ $name ] ) ) {
			return null;
		}
		return wp_unslash( (string) self::$public_vars[ $name ] );
	}

	/**
	 * A key-like public parameter, optionally limited to a fixed set.
	 *
	 * @param string   $name     Parameter name.
	 * @param string[] $allowed  Valid values. Empty means any value that survives sanitize_key().
	 * @param string   $fallback Returned when the parameter is absent, not a scalar, or not allowed.
	 * @return string
	 */
	public static function public_key( string $name, array $allowed = array(), string $fallback = '' ): string {
		$value = self::public_value( $name );
		if ( null === $value ) {
			return $fallback;
		}

		$key = sanitize_key( $value );
		if ( array() !== $allowed && ! in_array( $key, $allowed, true ) ) {
			return $fallback;
		}
		return $key;
	}

	/**
	 * A free-text public parameter (a search box).
	 *
	 * @param string $name     Parameter name.
	 * @param string $fallback Returned when the parameter is absent or not a scalar.
	 * @return string Sanitised with sanitize_text_field(); the caller escapes it for its output context.
	 */
	public static function public_text( string $name, string $fallback = '' ): string {
		$value = self::public_value( $name );
		return null === $value ? $fallback : sanitize_text_field( $value );
	}

	/**
	 * A slug-like public parameter.
	 *
	 * @param string $name Parameter name.
	 * @return string Sanitised with sanitize_title(); '' when absent.
	 */
	public static function public_slug( string $name ): string {
		$value = self::public_value( $name );
		return null === $value ? '' : sanitize_title( $value );
	}

	/**
	 * A numeric ID public parameter (a post, a user, a page number).
	 *
	 * @param string $name Parameter name.
	 * @return int Non-negative integer; 0 when absent or not a scalar.
	 */
	public static function public_id( string $name ): int {
		$value = self::public_value( $name );
		return null === $value ? 0 : absint( $value );
	}

	/**
	 * Whether a public parameter is present as a single value.
	 *
	 * @param string $name Parameter name.
	 * @return bool
	 */
	public static function public_has( string $name ): bool {
		return null !== self::public_value( $name );
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- The one justification for every capability-gated admin read in the plugin: each is made on a screen a capability guards, by a write handler after it verified its nonce, or by an admin-post route that proves its own token or sign-in before it acts, and each reader sanitises by type as it reads. Public pages use the public_* readers above, which read no superglobal.

	/**
	 * A key-like query parameter (page, tab, status code), optionally limited to a fixed set.
	 *
	 * @param string   $name     Query parameter name.
	 * @param string[] $allowed  Valid values. Empty means any value that survives sanitize_key().
	 * @param string   $fallback Returned when the parameter is absent, not a scalar, or not allowed.
	 * @return string
	 */
	public static function get_key( string $name, array $allowed = array(), string $fallback = '' ): string {
		if ( ! isset( $_GET[ $name ] ) || ! is_scalar( $_GET[ $name ] ) ) {
			return $fallback;
		}

		$key = sanitize_key( wp_unslash( (string) $_GET[ $name ] ) );
		if ( array() !== $allowed && ! in_array( $key, $allowed, true ) ) {
			return $fallback;
		}
		return $key;
	}

	/**
	 * A free-text query parameter (a search box, a name filter).
	 *
	 * @param string $name     Query parameter name.
	 * @param string $fallback Returned when the parameter is absent or not a scalar.
	 * @return string Sanitised with sanitize_text_field(); the caller escapes it for its output context.
	 */
	public static function get_text( string $name, string $fallback = '' ): string {
		if ( ! isset( $_GET[ $name ] ) || ! is_scalar( $_GET[ $name ] ) ) {
			return $fallback;
		}
		return sanitize_text_field( wp_unslash( (string) $_GET[ $name ] ) );
	}

	/**
	 * A numeric ID query parameter (a post, a term, a user).
	 *
	 * @param string $name Query parameter name.
	 * @return int Non-negative integer; 0 when absent or not a scalar.
	 */
	public static function get_id( string $name ): int {
		if ( ! isset( $_GET[ $name ] ) || ! is_scalar( $_GET[ $name ] ) ) {
			return 0;
		}
		return absint( wp_unslash( (string) $_GET[ $name ] ) );
	}

	/**
	 * Whether a query parameter is present as a single value.
	 *
	 * An array parameter (`?tab[]=x`) is not a value any caller expects, so it
	 * reads as absent rather than being coerced.
	 *
	 * @param string $name Query parameter name.
	 * @return bool
	 */
	public static function has_get( string $name ): bool {
		return isset( $_GET[ $name ] ) && is_scalar( $_GET[ $name ] );
	}

	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	/**
	 * The query string of the current request, for rebuilding its URL (a login return link).
	 *
	 * Reads the single `REQUEST_URI` server key (never a whole superglobal) and
	 * sanitises it as a URL; only the part after the first `?` is returned, so
	 * the caller supplies the path itself and a crafted `//host/` prefix is never
	 * used. The caller has no fixed list of names to ask for: the page may carry
	 * `page_id`, a shortcode's own `dpma_search`, anything.
	 *
	 * @return string Sanitised query string without the leading `?`; empty when there is none.
	 */
	public static function request_query_string(): string {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) || ! is_string( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}

		$uri = esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		$pos = strpos( $uri, '?' );
		if ( false === $pos ) {
			return '';
		}

		// A fragment never reaches the server, but strip one a malformed URI carries.
		return (string) strtok( substr( $uri, $pos + 1 ), '#' );
	}

	/**
	 * Whether this request is the visitor navigating on this site themselves, not a link from elsewhere.
	 *
	 * A GET carries the visitor's SameSite=Lax cookie when it follows a link from
	 * another site, so a GET alone does not show the visitor meant it. The browser
	 * says so in `Sec-Fetch-Site`, which a page cannot set: `same-origin` (a link or
	 * form on this site) and `none` (typed address, bookmark) are the visitor's own;
	 * `same-site` (a sibling subdomain) and `cross-site` are not. A client that
	 * sends no fetch metadata is judged by its referer instead, which counts only
	 * when it is on this host (wp_get_referer() validates the host); no referer, or
	 * one that was stripped, is not a yes.
	 *
	 * For deciding whether a read-only request may leave a record (the search log),
	 * not as an authorisation: nothing here substitutes for a nonce on a write.
	 *
	 * @return bool
	 */
	public static function is_same_origin_navigation(): bool {
		if ( isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) {
			if ( ! is_string( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) {
				return false;
			}

			return in_array( sanitize_key( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ), array( 'same-origin', 'none' ), true );
		}

		return false !== wp_get_referer();
	}

	/**
	 * A field of the add/edit term form, read only if core's form nonce checks out.
	 *
	 * `created_{taxonomy}` and `edited_{taxonomy}` fire after core has processed
	 * the Add Term / Edit Term form, and pass the hook only the term ID. This
	 * checks the nonce that form carried (`add-tag` for the Add form, whose field
	 * is `_wpnonce_add-tag`; `update-tag_{term_id}` for the Edit form, whose field
	 * is `_wpnonce`), so a request that did not come from one of those forms, or
	 * names another term, yields nothing. Quick Edit and programmatic term
	 * updates carry neither nonce and read nothing.
	 *
	 * @param int    $term_id Term the hook fired for.
	 * @param string $field   Form field name.
	 * @return string|null Sanitised text, or null when the nonce is invalid or the field absent.
	 */
	public static function term_form_field( int $term_id, string $field ): ?string {
		// Each result is assigned directly so Plugin Check's VerifyNonce sniff sees it
		// checked; an absent or non-string field verifies '' (always false).
		$add_nonce  = wp_verify_nonce(
			isset( $_POST['_wpnonce_add-tag'] ) && is_string( $_POST['_wpnonce_add-tag'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce_add-tag'] ) ) : '',
			'add-tag'
		);
		$edit_nonce = wp_verify_nonce(
			isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '',
			'update-tag_' . $term_id
		);
		if ( ! $add_nonce && ! $edit_nonce ) {
			return null;
		}

		if ( ! isset( $_POST[ $field ] ) || ! is_scalar( $_POST[ $field ] ) ) {
			return null;
		}
		return sanitize_text_field( wp_unslash( (string) $_POST[ $field ] ) );
	}

	/**
	 * Whether this is the list table's Quick Edit save (`admin-ajax.php?action=inline-save`, always a POST).
	 *
	 * Checks the nonce core's own handler checks (`inlineeditnonce`, field
	 * `_inline_edit`), so a request that merely names the action reads as false.
	 *
	 * @return bool
	 */
	public static function is_inline_edit_save(): bool {
		if ( ! wp_doing_ajax() || ! isset( $_POST['action'], $_POST['_inline_edit'] ) || ! is_string( $_POST['_inline_edit'] ) ) {
			return false;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_inline_edit'] ) ), 'inlineeditnonce' ) ) {
			return false;
		}
		return is_string( $_POST['action'] ) && 'inline-save' === sanitize_key( wp_unslash( $_POST['action'] ) );
	}
}
