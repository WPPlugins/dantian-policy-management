<?php
/**
 * SEO plugin head output on a refused document or FAQ page.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Seo_Denied_Page
 *
 * F-1/F-2 (the 2026-11-16 PDF/feeds investigation). On a page that refuses a
 * document or FAQ, the plugin shows a sign-in or access notice, names the item
 * neutrally and keeps it out of search indexes ({@see Visibility::check_access()}).
 * An SEO plugin builds its own head from the queried object, which is the real
 * item, so with it active the head gave the item away to anyone who asked by
 * slug or by `?p=<id>`: the opening of the body (meta, Open Graph and JSON-LD
 * descriptions), the title, the slug (canonical, og:url, schema ids), the
 * dates, and an "index" robots tag. Measured signed out against Yoast SEO 28.8,
 * Rank Math 1.0.282, All in One SEO 5.0.5.1, SEOPress 10.4, The SEO Framework
 * 5.2.1 and Slim SEO 4.11.6; SmartCrawl 3.17.1 was added after the same check.
 *
 * On a refused page each plugin is switched off for that page through its own
 * hooks (names read from the source of those versions), and what is left is
 * core's head with the plugin's own denial filters: the neutral title, no
 * canonical, no shortlink, noindex. Each SEO plugin keeps doing its job on
 * every page that is not refused. A plugin that is not active never fires
 * these hooks, so nothing here runs for it.
 */
final class Seo_Denied_Page {

	/**
	 * Per-request memo of the refused post ID (null until `wp` has fired).
	 *
	 * @var int|null
	 */
	private static ?int $denied = null;

	/**
	 * Register the hooks. Every one is inert unless the request refuses an item.
	 *
	 * @return void
	 */
	public static function register(): void {
		// Yoast SEO: keep only its title and robots tags, with a neutral title and noindex.
		add_filter( 'wpseo_frontend_presenters', array( __CLASS__, 'yoast_presenters' ), 99 );
		add_filter( 'wpseo_title', array( __CLASS__, 'neutral_title' ), 99 );
		add_filter( 'wpseo_robots', array( __CLASS__, 'yoast_robots' ), 99 );

		// Rank Math: its whole head is the `rank_math/head` action (see strip_head()).
		add_filter( 'rank_math/frontend/title', array( __CLASS__, 'neutral_title' ), 99 );

		// All in One SEO: its own switch for "no AIOSEO output on this page".
		add_filter( 'aioseo_disable', array( __CLASS__, 'disable_when_denied' ), 99 );

		// The SEO Framework: its own switch for "this query has no SEO".
		add_filter( 'the_seo_framework_query_supports_seo', array( __CLASS__, 'supports_seo' ), 99 );

		// Slim SEO: its whole head is the `slim_seo_head` action (see strip_head());
		// the title and robots are filtered on their own.
		add_filter( 'slim_seo_meta_title', array( __CLASS__, 'slim_seo_title' ), 99, 2 );
		add_filter( 'slim_seo_robots_index', array( __CLASS__, 'slim_seo_robots_index' ), 99, 2 );

		// SmartCrawl: its own switch for "no on-page processing" (title, meta,
		// canonical, robots); its social and schema printers are taken away in
		// strip_head().
		add_filter( 'smartcrawl_onpage_skip_processing', array( __CLASS__, 'disable_when_denied' ), 99 );

		// SEOPress and the head actions above, before any of them prints.
		add_action( 'wp_head', array( __CLASS__, 'strip_head' ), -1000 );
		// All in One SEO clears every wp_robots filter on wp_head -1, even when it is
		// disabled: the noindex goes back on before core prints the tag at 1.
		add_action( 'wp_head', array( __CLASS__, 'restore_noindex' ), 0 );

		// The public REST routes that hand out an SEO plugin's head or metadata for
		// any post by ID or address: Yoast's get_head, Rank Math's getHead (headless
		// support on) and SEOPress's posts/<id> and posts/by-url. They answer as if
		// the post were public, so a refused item is answered as missing there too.
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'gate_head_routes' ), 10, 3 );
		// An attachment of a refused item is answered as missing (B1R-4,
		// Visibility::check_access()). Rank Math (on `wp`, before that check) and
		// All in One SEO (template_redirect 1) redirect an attachment page to its
		// parent's address or its file, which names the refused item: no redirect
		// for such an attachment.
		add_filter( 'rank_math/frontend/attachment/redirect_url', array( __CLASS__, 'attachment_redirect' ), 99 );
		add_filter( 'wp_redirect', array( __CLASS__, 'attachment_redirect' ), 99 );

		// Rank Math's getHead runs wp() inside the request, and core lets the REST
		// request's own query arguments (`&post_type=…&p=<id>`) pick the queried
		// object over the `url` path: judge the object the route resolved too.
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'gate_head_route_result' ), 10, 3 );
	}

	/**
	 * The refused post ID for this request, or 0.
	 *
	 * @return int
	 */
	public static function denied_id(): int {
		if ( null !== self::$denied ) {
			return self::$denied;
		}
		if ( ! did_action( 'wp' ) ) {
			return 0;
		}
		self::$denied = Visibility::instance()->denied_singular_id();
		return self::$denied;
	}

	/**
	 * Forget the memo (tests).
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$denied = null;
	}

	/**
	 * The neutral document title: the item's neutral label and the site name.
	 *
	 * @param mixed $title The SEO plugin's title.
	 * @return mixed The neutral title on a refused page, otherwise $title.
	 */
	public static function neutral_title( $title = '' ) {
		$id = self::denied_id();
		if ( 0 === $id ) {
			return $title;
		}
		// Core's default separator. The theme's `document_title_separator` is not
		// read here (a plugin may not call an unprefixed hook without a
		// suppression); each SEO plugin uses its own separator setting anyway.
		$parts = array_filter( array( Visibility::instance()->denied_label( $id ), (string) get_bloginfo( 'name', 'display' ) ) );
		return implode( ' - ', $parts );
	}

	/**
	 * Yoast SEO: only the title and robots presenters on a refused page.
	 *
	 * @param mixed $presenters Presenter instances.
	 * @return mixed
	 */
	public static function yoast_presenters( $presenters ) {
		if ( 0 === self::denied_id() || ! is_array( $presenters ) ) {
			return $presenters;
		}
		return array_values(
			array_filter(
				$presenters,
				static function ( $presenter ): bool {
					return is_a( $presenter, 'Yoast\\WP\\SEO\\Presenters\\Title_Presenter' )
						|| is_a( $presenter, 'Yoast\\WP\\SEO\\Presenters\\Robots_Presenter' );
				}
			)
		);
	}

	/**
	 * Yoast SEO: noindex on a refused page.
	 *
	 * @param mixed $robots Yoast's robots value.
	 * @return mixed
	 */
	public static function yoast_robots( $robots ) {
		return 0 === self::denied_id() ? $robots : 'noindex, nofollow';
	}

	/**
	 * All in One SEO: disabled on a refused page.
	 *
	 * @param mixed $disabled Whether AIOSEO is disabled for this request.
	 * @return mixed
	 */
	public static function disable_when_denied( $disabled ) {
		return 0 === self::denied_id() ? $disabled : true;
	}

	/**
	 * The SEO Framework: no SEO for the query of a refused page.
	 *
	 * @param mixed $supported Whether the query supports SEO.
	 * @return mixed
	 */
	public static function supports_seo( $supported ) {
		return 0 === self::denied_id() ? $supported : false;
	}

	/**
	 * Slim SEO: the neutral title for the refused item.
	 *
	 * @param mixed $title   Slim SEO's title.
	 * @param mixed $post_id The object the title is for.
	 * @return mixed
	 */
	public static function slim_seo_title( $title = '', $post_id = 0 ) {
		$id = self::denied_id();
		if ( 0 === $id || absint( $post_id ) !== $id ) {
			return $title;
		}
		return self::neutral_title( $title );
	}

	/**
	 * Slim SEO: noindex for the refused item.
	 *
	 * @param mixed $index   Whether Slim SEO would let the page be indexed.
	 * @param mixed $post_id The object the value is for.
	 * @return mixed
	 */
	public static function slim_seo_robots_index( $index = true, $post_id = 0 ) {
		$id = self::denied_id();
		if ( 0 === $id || absint( $post_id ) !== $id ) {
			return $index;
		}
		return false;
	}

	/**
	 * On a refused page, before any head output: take away the head actions of
	 * the SEO plugins whose output is one action (Rank Math, Slim SEO) or is
	 * loaded on `wp_head` (SEOPress), keep core's title tag, and make sure core
	 * prints its noindex robots tag even where a plugin took it away.
	 *
	 * @return void
	 */
	public static function strip_head(): void {
		if ( 0 === self::denied_id() ) {
			return;
		}

		// Rank Math moves core's title tag into `rank_math/head`; put it back there.
		if ( has_action( 'rank_math/head' ) ) {
			remove_all_actions( 'rank_math/head' );
			add_action( 'rank_math/head', '_wp_render_title_tag', 1 );
		}

		remove_all_actions( 'slim_seo_head' );

		// SEOPress registers its title, description, robots, canonical, social and
		// date tags from these two loaders on wp_head 0.
		remove_action( 'wp_head', 'seopress_load_titles_options', 0 );
		remove_action( 'wp_head', 'seopress_load_social_options', 0 );

		// SmartCrawl prints Open Graph, Twitter, Pinterest and schema tags from
		// objects hooked on wp_head 50 (namespaces read from SmartCrawl 3.17.1).
		self::remove_head_callbacks_of( array( 'SmartCrawl\\Social\\', 'SmartCrawl\\Schema\\' ) );

		self::ensure_noindex();
	}

	/**
	 * Take away every wp_head callback that is a method of a class in one of
	 * the given namespaces.
	 *
	 * @param string[] $prefixes Namespace prefixes, with the trailing backslash.
	 * @return void
	 */
	private static function remove_head_callbacks_of( array $prefixes ): void {
		global $wp_filter;
		if ( ! isset( $wp_filter['wp_head'] ) || ! $wp_filter['wp_head'] instanceof \WP_Hook ) {
			return;
		}
		foreach ( $wp_filter['wp_head']->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$function = $callback['function'];
				if ( ! is_array( $function ) || ! is_object( $function[0] ) ) {
					continue;
				}
				$class = get_class( $function[0] );
				foreach ( $prefixes as $prefix ) {
					if ( 0 === strpos( $class, $prefix ) ) {
						remove_action( 'wp_head', $function, $priority );
						break;
					}
				}
			}
		}
	}

	/**
	 * On a refused page, put the noindex back after a plugin cleared the
	 * wp_robots filters (All in One SEO does so on wp_head -1).
	 *
	 * @return void
	 */
	public static function restore_noindex(): void {
		if ( 0 !== self::denied_id() ) {
			self::ensure_noindex();
		}
	}

	/**
	 * Core's robots tag is hooked, and says noindex.
	 *
	 * @return void
	 */
	private static function ensure_noindex(): void {
		if ( function_exists( 'wp_robots' ) && false === has_action( 'wp_head', 'wp_robots' ) ) {
			add_action( 'wp_head', 'wp_robots', 1 );
		}
		add_filter( 'wp_robots', 'wp_robots_no_robots', 99 );
	}

	/**
	 * The post a public SEO head route was asked about, or 0 when the route is
	 * not one of them.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return int
	 */
	public static function head_route_post_id( \WP_REST_Request $request ): int {
		$route = untrailingslashit( (string) $request->get_route() );
		if ( 1 === preg_match( '#^/seopress/v1/posts/(\d+)$#', $route, $m ) ) {
			return absint( $m[1] );
		}
		if ( self::is_head_route( $request ) ) {
			$url = $request->get_param( 'url' );
			return is_string( $url ) && '' !== $url ? self::url_post_id( $url ) : 0;
		}
		return 0;
	}

	/**
	 * No redirect away from the page of an attachment whose parent is a refused
	 * item: the target (the parent's permalink, or the file) names it.
	 *
	 * @param mixed $location The redirect target.
	 * @return mixed '' on such an attachment page, otherwise $location.
	 */
	public static function attachment_redirect( $location ) {
		if ( ! did_action( 'wp' ) || is_admin() || ! is_attachment() ) {
			return $location;
		}
		$post_id = (int) get_queried_object_id();
		return $post_id > 0 && ! Visibility::instance()->viewer_may_know_item( $post_id ) ? '' : $location;
	}

	/**
	 * Whether the request is one of the public SEO head routes.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return bool
	 */
	private static function is_head_route( \WP_REST_Request $request ): bool {
		$route = untrailingslashit( (string) $request->get_route() );
		return in_array( $route, array( '/yoast/v1/get_head', '/rankmath/v1/getHead', '/seopress/v1/posts/by-url' ), true )
			|| 1 === preg_match( '#^/seopress/v1/posts/\d+$#', $route );
	}

	/**
	 * After a public SEO head route ran: when it made a document or FAQ, or an
	 * attachment of one, the queried object (Rank Math's getHead calls wp()),
	 * answer as missing if the viewer may not know that item, whatever address
	 * the request named.
	 *
	 * @param mixed            $response The route's response.
	 * @param mixed            $handler  Route handler.
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public static function gate_head_route_result( $response, $handler, $request ) {
		if ( ! $request instanceof \WP_REST_Request || ! self::is_head_route( $request ) ) {
			return $response;
		}
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || ! $wp_query->is_singular() ) {
			return $response;
		}
		$post_id = (int) $wp_query->get_queried_object_id();
		if ( $post_id > 0 && ! Visibility::instance()->viewer_may_know_item( $post_id ) ) {
			return new \WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'dantian-policy-management' ), array( 'status' => 404 ) );
		}
		return $response;
	}

	/**
	 * The document or FAQ an address names: any form url_to_postid() reads
	 * (pretty permalinks, `?p=<id>`), and the plain-permalink `?<query var>=<slug>`
	 * form, which it does not.
	 *
	 * @param string $url The address.
	 * @return int
	 */
	private static function url_post_id( string $url ): int {
		$post_id = url_to_postid( $url );
		if ( $post_id > 0 ) {
			return $post_id;
		}
		$query = wp_parse_url( $url, PHP_URL_QUERY );
		if ( ! is_string( $query ) || '' === $query ) {
			return 0;
		}
		wp_parse_str( $query, $vars );
		foreach ( array( Content_Keys::document(), Content_Keys::faq() ) as $post_type ) {
			$object = get_post_type_object( $post_type );
			$var    = null !== $object && is_string( $object->query_var ) ? $object->query_var : '';
			if ( '' !== $var && isset( $vars[ $var ] ) && is_string( $vars[ $var ] ) ) {
				$post = get_page_by_path( sanitize_title( $vars[ $var ] ), OBJECT, $post_type );
				return $post instanceof \WP_Post ? (int) $post->ID : 0;
			}
		}
		return 0;
	}

	/**
	 * Answer a public SEO head route about a refused item as a missing one.
	 *
	 * @param mixed            $response Response so far (null to go on).
	 * @param mixed            $handler  Route handler.
	 * @param \WP_REST_Request $request  The request.
	 * @return mixed
	 */
	public static function gate_head_routes( $response, $handler, $request ) {
		if ( null !== $response || ! $request instanceof \WP_REST_Request ) {
			return $response;
		}
		$post_id = self::head_route_post_id( $request );
		if ( $post_id > 0 && ! Visibility::instance()->viewer_may_know_item( $post_id ) ) {
			return new \WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'dantian-policy-management' ), array( 'status' => 404 ) );
		}
		return $response;
	}
}
