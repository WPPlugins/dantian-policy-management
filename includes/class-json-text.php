<?php
/**
 * Stored display strings → plain text for JSON text contracts.
 *
 * WordPress stores several display strings HTML-ready: a post title passes
 * through kses on save (`A &amp; B`), `get_the_title()` adds wptexturize
 * entities (`Staff&#8217;s`), and a user's display_name is entity-encoded by
 * the `pre_user_display_name` filter (`O&#039;Brien`). That form is right for an
 * HTML boundary, where esc_html() leaves existing entities alone. It is wrong
 * for a JSON payload whose client writes the value with `textContent`: the
 * entities are shown literally.
 *
 * Every such payload decodes through this one helper, so the encoding decision
 * sits at the JSON boundary, in one place. The client stays on `textContent`, so
 * a decoded `<` is still printed as text and never parsed as markup. Do not
 * decode at storage, and do not use this for a value that is written as HTML.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Converts stored, entity-encoded display strings to plain text for JSON.
 */
class Json_Text {

	/**
	 * Decode a stored display string for a JSON field the client renders as text.
	 *
	 * Decodes every named and numeric entity (ENT_QUOTES | ENT_HTML5), not only
	 * the five wp_specialchars_decode() handles, so texturized characters
	 * (`&#8217;`) become the real character. Tags are not stripped: the HTML
	 * renders of the same strings use esc_html(), which shows a tag as text, and
	 * `textContent` does the same with the decoded value.
	 *
	 * @param string $stored Stored or HTML-context string (title, display name, term name).
	 * @return string The string as plain text.
	 */
	public static function plain( string $stored ): string {
		// No ampersand means no entity: nothing to decode.
		if ( false === strpos( $stored, '&' ) ) {
			return $stored;
		}

		return html_entity_decode( $stored, ENT_QUOTES | ENT_HTML5, (string) get_bloginfo( 'charset' ) );
	}
}
