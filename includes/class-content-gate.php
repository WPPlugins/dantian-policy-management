<?php
/**
 * Content gate — the one predicate and renderer for document/FAQ bodies.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Content_Gate
 *
 * C-05 — every surface that emits a document's or FAQ's body, excerpt or any
 * text derived from the body (an FAQ answer, a table of contents) asks this class.
 *
 * The audience model ({@see Visibility::user_can_view()}) was written as a
 * replacement for core's access control and never modelled core's per-post
 * password, so each surface that re-serialised `post_content`/`post_excerpt`
 * itself skipped the password that core's own `get_the_content()` enforces.
 * Titles stay governed by `user_can_view()` alone, as core lists the titles
 * of protected posts.
 *
 * Static, no hooks: nothing to boot.
 */
class Content_Gate {

	/**
	 * Post IDs whose body is being rendered right now (re-entrancy guard).
	 *
	 * @var array<int,true>
	 */
	private static array $rendering = array();

	/**
	 * The loop globals core's setup_postdata() writes besides the global post.
	 *
	 * @var string[]
	 */
	private const POSTDATA_GLOBALS = array( 'id', 'authordata', 'currentday', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages' );

	/**
	 * Whether the current viewer may receive this post's body, excerpt or any
	 * text derived from the body.
	 *
	 * Three conditions, all required: the post's status is publicly viewable (or
	 * the viewer may read it anyway — an editor previewing a draft or private
	 * item), {@see Visibility::user_can_view()} allows it, and no unmet post
	 * password. The status test is here, not only in the callers, because this is
	 * called with bare IDs that nothing has filtered to published posts
	 * (F-S19-02).
	 *
	 * @param int|\WP_Post $post Post or post ID.
	 * @return bool
	 */
	public static function may_render_body( $post ): bool {
		$post = get_post( $post );
		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		return self::viewer_may_see( $post ) && ! post_password_required( $post );
	}

	/**
	 * Whether the current viewer may see the post at all, before any password:
	 * its status is publicly viewable or the viewer may read it, and the
	 * visibility rules allow it.
	 *
	 * Visibility::user_can_view() is memoised per post and viewer, so asking again
	 * after a list has been filtered through it costs nothing.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private static function viewer_may_see( \WP_Post $post ): bool {
		// Both content types register map_meta_cap, so read_post resolves to the
		// type's own primitives (own draft, read_private_*, edit_others_*).
		if ( ! is_post_status_viewable( $post->post_status ) && ! current_user_can( 'read_post', $post->ID ) ) {
			return false;
		}

		return Visibility::instance()->user_can_view( (int) $post->ID );
	}

	/**
	 * A plain-text excerpt of the post for the current viewer, or `''` when the
	 * viewer may not receive its body.
	 *
	 * F-S17-03 — the one serialiser for list excerpts (related FAQs, the FAQ REST
	 * answer, search results). Like core's get_the_excerpt(), a manual excerpt
	 * wins; otherwise the body is prepared as wp_trim_excerpt() prepares it:
	 * excerpt_remove_blocks() (dynamic blocks dropped) and strip_shortcodes()
	 * (no `[shortcode]` text), then the `the_content` filters, then
	 * wp_trim_words(), which strips the tags. Like wp_trim_excerpt(), the
	 * `the_content` pass runs without wp_filter_content_tags() and do_blocks(),
	 * which only shape markup that wp_trim_words() strips (image attributes, an
	 * attachment-meta lookup per image, the rendering of blocks). The
	 * `the_content` pass is what
	 * keeps the excerpt from showing text the rendered body would not: a filter
	 * that redacts part of the body redacts the excerpt too (OOS-PHP-08). It
	 * runs in the same post context and re-entrancy guard as body_html(), so a
	 * filter that asks for this post's excerpt again gets `''` on the inner pass.
	 * A space is put after each block-level closing tag first, because tag
	 * stripping inserts no whitespace and heading-structured documents
	 * ("Purpose" / "Scope") would otherwise fuse into one word. The ellipsis is
	 * a literal "…": these excerpts are rendered as text (escaped, or
	 * textContent in the scripts), where an entity would show verbatim.
	 *
	 * @param \WP_Post $post  Post.
	 * @param int      $words Most words to keep.
	 * @return string Plain text (not escaped).
	 */
	public static function excerpt_text( \WP_Post $post, int $words ): string {
		if ( ! self::may_render_body( $post ) ) {
			return '';
		}

		if ( '' !== trim( (string) $post->post_excerpt ) ) {
			$source = (string) $post->post_excerpt;
		} else {
			$source = self::filter_content( $post, strip_shortcodes( excerpt_remove_blocks( (string) $post->post_content ) ), true );
		}
		$source = (string) preg_replace( '#</(h[1-6]|p|li|div|blockquote|tr|td|th|section|article)>#i', '$0 ', $source );

		return wp_trim_words( $source, max( 1, $words ), '…' );
	}

	/**
	 * The post's body through the `the_content` pipeline, or core's password
	 * form when the post is password-protected and the viewer has not entered
	 * the password.
	 *
	 * The raw `post_content` is filtered (after the explicit password gate)
	 * rather than `get_the_content()`, because outside the post's own singular
	 * view core truncates at `<!--more-->` and serves only the first
	 * `<!--nextpage-->` page, and a document rendered in place (portal, FAQ
	 * list) must show the whole body.
	 *
	 * A body that embeds a shortcode rendering the same post again (a portal
	 * or FAQ shortcode pointing at itself) gets `''` on the inner pass instead
	 * of recursing until the request dies.
	 *
	 * The global post is swapped for the duration so content filters that read
	 * `get_post()` see this post, and the caller's post is restored afterwards
	 * (also inside a nested loop, where wp_reset_postdata() would wrongly reset
	 * to the main query's post). When the caller had no post (REST, cron) the
	 * loop globals setup_postdata() writes are put back as found, or unset.
	 *
	 * Fails closed (F-S19-03): a viewer who may not see the post gets `''` — not
	 * the body, and not the password form either, which would confirm the post
	 * exists. Only a viewer who may see it and has not entered the password gets
	 * the form. Callers still filter their lists first; this is the backstop for
	 * the one that forgets.
	 *
	 * @param \WP_Post $post Post.
	 * @return string HTML.
	 */
	public static function body_html( \WP_Post $post ): string {
		if ( ! self::viewer_may_see( $post ) ) {
			return '';
		}

		if ( post_password_required( $post ) ) {
			return get_the_password_form( $post );
		}

		return self::filter_content( $post, (string) $post->post_content );
	}

	/**
	 * Markup from the post through the `the_content` filters, in the post's own
	 * context, or `''` when this post is already being filtered further up the
	 * stack (a body or excerpt that embeds itself).
	 *
	 * The caller gates the viewer first; this only renders.
	 *
	 * For an excerpt (`$for_excerpt`) the pass leaves out wp_filter_content_tags() and
	 * do_blocks(), as core's wp_trim_excerpt() does: the text kept is the same, and the
	 * image-tag filter would look up attachment meta for images that are then stripped.
	 * Each is put back only if this pass removed it, so a pass nested inside another
	 * (the related-FAQ list runs inside an outer `the_content`) restores nothing and the
	 * outer pass restores both, also when a filter throws.
	 *
	 * @param \WP_Post $post        Post whose context the filters run in.
	 * @param string   $content     Markup to filter.
	 * @param bool     $for_excerpt Whether the result is only trimmed to plain text.
	 * @return string HTML.
	 */
	private static function filter_content( \WP_Post $post, string $content, bool $for_excerpt = false ): string {
		$id = (int) $post->ID;
		if ( isset( self::$rendering[ $id ] ) ) {
			return '';
		}

		self::$rendering[ $id ] = true;
		$previous               = $GLOBALS['post'] ?? null;

		// setup_postdata() writes more than the global post: the loop globals below too. They are
		// captured as found (absent is a state, distinct from null) so they can be put back, or
		// unset again, whether or not the caller had a post (F-S15-05).
		$postdata = array();
		foreach ( self::POSTDATA_GLOBALS as $name ) {
			$postdata[ $name ] = array_key_exists( $name, $GLOBALS ) ? array( $GLOBALS[ $name ] ) : null;
		}
		$had_post = array_key_exists( 'post', $GLOBALS );

		$image_tags_removed = false;
		$blocks_removed     = false;

		try {
			if ( $for_excerpt ) {
				$image_tags_removed = remove_filter( 'the_content', 'wp_filter_content_tags', 12 );
				$blocks_removed     = remove_filter( 'the_content', 'do_blocks', 9 );
			}

			$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- swapped for the content filters and restored in finally.
			setup_postdata( $post );

			return (string) apply_filters( 'the_content', $content ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core content filter.
		} finally {
			if ( $image_tags_removed ) {
				add_filter( 'the_content', 'wp_filter_content_tags', 12 );
			}
			if ( $blocks_removed ) {
				add_filter( 'the_content', 'do_blocks', 9 );
			}
			if ( $had_post ) {
				$GLOBALS['post'] = $previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restoring the caller's post.
			} else {
				unset( $GLOBALS['post'] );
			}
			if ( $previous instanceof \WP_Post ) {
				setup_postdata( $previous );
			} else {
				foreach ( $postdata as $name => $found ) {
					if ( null === $found ) {
						unset( $GLOBALS[ $name ] );
					} else {
						$GLOBALS[ $name ] = $found[0]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- restores the core loop globals saved above to their prior values; it defines no new global.
					}
				}
			}
			unset( self::$rendering[ $id ] );
		}
	}

	/**
	 * The post body ready to print inside a shortcode: body_html() with every
	 * iframe whose host is not on the embed allowlist removed.
	 *
	 * A document body reaches the page under the same embed rule as an FAQ
	 * answer (F-S35-02): a YouTube, Vimeo or Google Slides iframe an editor
	 * embedded survives, one from another host does not. Pair it with
	 * body_allowed_html() at the echo. A password form has no iframe, so it
	 * passes through untouched.
	 *
	 * @param \WP_Post $post Post.
	 * @return string HTML.
	 */
	public static function body_html_for_display( \WP_Post $post ): string {
		return FAQ_Answer_Html::restrict_iframe_hosts( self::body_html( $post ) );
	}

	/**
	 * The kses allowlist for echoing body_html_for_display().
	 *
	 * Core's post ruleset has no `iframe`, which stripped every oEmbed from the
	 * docs portal view, so an open body takes the FAQ answer allowlist (post
	 * tags plus iframes, host-restricted by body_html_for_display()). A locked
	 * password-protected post keeps the plugin's frontend allowlist, which
	 * carries the <form> and <input> core's password prompt needs.
	 *
	 * An open body also keeps `fetchpriority` on its images, so the first one core
	 * marked high priority stays the page's LCP candidate. That attribute is not in
	 * the shared FAQ allowlist on purpose: a FAQ answer runs a nested `the_content`,
	 * which marks the first image of every answer, including the one in a closed
	 * accordion item. It is added after the filter, and only when the allowlist
	 * still permits `img`.
	 *
	 * @param \WP_Post $post Post.
	 * @return array<string, mixed> wp_kses allowlist.
	 */
	public static function body_allowed_html( \WP_Post $post ): array {
		if ( post_password_required( $post ) ) {
			return dpma_kses_allowed();
		}

		$allowed = FAQ_Answer_Html::allowed_html();
		if ( isset( $allowed['img'] ) && is_array( $allowed['img'] ) ) {
			$allowed['img']['fetchpriority'] = true;
		}

		return $allowed;
	}
}
