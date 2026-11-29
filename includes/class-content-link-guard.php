<?php
/**
 * Links in content to documents and FAQs the reader may not open.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Content_Link_Guard
 *
 * F-3 (the 2026-11-16 PDF/feeds investigation). A public document often links
 * to an internal one by its address, and that address names the document (its
 * slug), for every visitor, in the page, the REST API, feeds and the PDF.
 * Scrapers collect those addresses. The owner's ruling (2026-11-17), for a
 * link to a document or FAQ the current reader may not open:
 *
 * - signed out: the link keeps working but no longer names the document. Its
 *   address becomes `?post_type=<type>&p=<id>`, which shows the same neutral
 *   sign-in prompt the real address does ({@see Visibility::check_access()});
 *   a member who signs in is taken on to the document by core's canonical
 *   redirect. Whether a signed-out visitor could open it after signing in
 *   cannot be known, so every signed-out visitor gets this form.
 * - signed in and outside the audience: there is nothing to follow, so the
 *   link is taken away and its words are kept (every attribute is removed; an
 *   `<a>` without href is not a link).
 *
 * In both cases the `title` and `aria-label` attributes, which often carry
 * the document's title, are removed. The link's words are the editor's own
 * text and are left as they are. A reader who may open the target sees the
 * link unchanged.
 *
 * Only links to this site are looked at (its `www.` form included). The
 * target and the reader test are Visibility's own, the ones the target page
 * applies: {@see Visibility::gated_item_for_link()} resolves the address
 * (memoised per request, whatever the target's status), and
 * {@see Visibility::viewer_may_know()} decides, so a named approver who may
 * open a document keeps its link.
 *
 * Runs on `the_content` at 19: after Pro's interlinks (15) and shortcodes
 * (11), before the document and FAQ templates wrap the body (20). Feeds, the
 * REST `content.rendered` and the PDF body pass through `the_content`. Manual
 * excerpts, Text, Custom HTML and block widgets, and comments are filtered
 * too. Navigation menus are not content and are not changed here.
 */
final class Content_Link_Guard {

	/**
	 * The `the_content` priority.
	 */
	public const PRIORITY = 19;

	/**
	 * Hook the content filter.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'the_content', array( __CLASS__, 'filter_content' ), self::PRIORITY );
		foreach ( array( 'the_excerpt', 'widget_text_content', 'widget_block_content', 'comment_text' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'filter_content' ), 99 );
		}
	}

	/**
	 * Nothing is memoised here; kept for the tests' set-up.
	 *
	 * @return void
	 */
	public static function flush(): void {}

	/**
	 * `the_content`: rewrite or take away each link the reader may not follow.
	 *
	 * @param mixed $content Post content; a non-string is handed back untouched.
	 * @return mixed
	 */
	public static function filter_content( $content ) {
		if ( ! is_string( $content ) || false === stripos( $content, '<a' ) ) {
			return $content;
		}

		$links = self::guarded_links( $content, null );
		if ( array() === $links ) {
			return $content;
		}

		$signed_in = is_user_logged_in();
		$processor = new \WP_HTML_Tag_Processor( $content );
		$index     = -1;
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			if ( $processor->is_tag_closer() ) {
				continue;
			}
			++$index;
			if ( ! isset( $links[ $index ] ) ) {
				continue;
			}
			if ( $signed_in ) {
				foreach ( (array) $processor->get_attribute_names_with_prefix( '' ) as $name ) {
					$processor->remove_attribute( $name );
				}
				continue;
			}
			$processor->set_attribute( 'href', Visibility::instance()->slugless_link( $links[ $index ] ) );
			$processor->remove_attribute( 'title' );
			$processor->remove_attribute( 'aria-label' );
		}

		return $processor->get_updated_html();
	}

	/**
	 * Whether the content links to a document or FAQ a signed-out visitor may
	 * not open, so its rendering depends on who reads it (the PDF render cache
	 * asks: {@see PDF_Manager}).
	 *
	 * @param string $content Raw or rendered content.
	 * @return bool
	 */
	public static function has_guarded_links( string $content ): bool {
		return false !== stripos( $content, '<a' ) && array() !== self::guarded_links( $content, 0 );
	}

	/**
	 * The documents and FAQs the content links to that the current viewer may
	 * not open, sorted: part of the identity of a cached PDF of that content,
	 * so a render whose links were judged differently is never reused.
	 *
	 * @param string $content Raw content.
	 * @return int[]
	 */
	public static function guarded_targets( string $content ): array {
		if ( false === stripos( $content, '<a' ) ) {
			return array();
		}
		$ids = array_values( array_unique( self::guarded_links( $content, null ) ) );
		sort( $ids );
		return $ids;
	}

	/**
	 * The links of the content the given reader may not follow, by their
	 * position among the content's `<a>` tags, as position => target ID.
	 *
	 * @param string   $content Content.
	 * @param int|null $user_id Reader (0 = signed out), or null for the current viewer.
	 * @return array<int,int>
	 */
	private static function guarded_links( string $content, ?int $user_id ): array {
		$targets   = array();
		$processor = new \WP_HTML_Tag_Processor( $content );
		$index     = -1;
		while ( $processor->next_tag( array( 'tag_name' => 'A' ) ) ) {
			if ( $processor->is_tag_closer() ) {
				continue;
			}
			++$index;
			$href = $processor->get_attribute( 'href' );
			if ( ! is_string( $href ) || '' === $href ) {
				continue;
			}
			$id = Visibility::instance()->gated_item_for_link( $href );
			if ( $id > 0 ) {
				$targets[ $index ] = $id;
			}
		}
		if ( array() === $targets ) {
			return array();
		}

		$visibility = Visibility::instance();
		$gates      = array();
		foreach ( $targets as $index => $target ) {
			$gates[ $index ] = $visibility->link_gate( $target );
		}
		$visibility->prime_gate_meta( array_values( array_unique( array_filter( $gates ) ) ) );
		$guarded = array();
		foreach ( $targets as $index => $target ) {
			// An attachment of a gated item is judged by that item (B1R-4).
			$id = $gates[ $index ];
			if ( $id <= 0 ) {
				continue;
			}
			// The test the target page applies: the current viewer through
			// viewer_may_know() (named approvers and preview tokens included);
			// another reader through user_can_read_document().
			$may = null === $user_id ? $visibility->viewer_may_know( $id ) : $visibility->user_can_read_document( $id, $user_id );
			// A scheduled, draft, pending or private target opens only for a
			// reader core lets read it, whatever its audience says.
			if ( $may && 'publish' !== get_post_status( $id ) ) {
				$may = null === $user_id ? current_user_can( 'read_post', $id ) : ( $user_id > 0 && user_can( $user_id, 'read_post', $id ) );
			}
			if ( ! $may ) {
				$guarded[ $index ] = $target;
			}
		}
		return $guarded;
	}
}
