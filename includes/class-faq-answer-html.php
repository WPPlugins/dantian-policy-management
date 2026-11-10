<?php
/**
 * Single sanitiser for FAQ answer HTML.
 *
 * Every surface that emits a FAQ answer (the `[dpma_faqs]`-family shortcode
 * renderers and the REST `fullAnswer` field) goes through
 * FAQ_Answer_Html::sanitize(), so an allow-listed video or document embed
 * (YouTube, Vimeo, Google, Microsoft, Termageddon, etc.) survives on every
 * path or on none of them. Before R101-32 the REST path ran wp_kses() with an
 * iframe-permitting allowlist plus a host filter, while the shortcode
 * renderers used bare wp_kses_post(), which strips <iframe> — so the same FAQ
 * showed its embed over REST and silently lost it when rendered by a shortcode.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Sanitises FAQ answer HTML: a kses allowlist (post tags plus iframes), then a
 * parser-based iframe host allowlist.
 */
final class FAQ_Answer_Html {

	/**
	 * What sanitize() returned last, and the tag allowlist it used (F-S47-04).
	 *
	 * @var string
	 */
	private static string $last_sanitised = '';

	/**
	 * The allowlist the last sanitize() ran under.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private static array $last_allowed = array();

	/**
	 * The (filterable) tag allowlist for FAQ answers and for document bodies shown
	 * by shortcodes: the wp_kses_post() set plus iframes, so oEmbed content survives,
	 * and the responsive-image attributes (`srcset`, `sizes`, `decoding`) that
	 * `the_content` gave each image.
	 *
	 * Shared by sanitize() and by every echo site, which escapes with
	 * `wp_kses( FAQ_Answer_Html::sanitize( $html ), FAQ_Answer_Html::allowed_html() )`
	 * so the output is escaped at the echo with the same allowlist that
	 * sanitised it (WP-B1).
	 *
	 * @return array<string, array<string, bool>>
	 */
	public static function allowed_html(): array {
		/**
		 * Filters the HTML tags allowed in full FAQ answers and in document bodies.
		 *
		 * Applies to every FAQ answer surface (REST API and shortcodes) and to the
		 * document bodies shortcodes display.
		 * Extend this to allow additional tags (e.g. extra iframe origins, audio/video).
		 * The default allowlist includes wp_kses_post tags plus iframes so that
		 * oEmbed content (YouTube, Vimeo, Termageddon, etc.) is preserved.
		 *
		 * @param array $allowed_html Allowed tags and attributes.
		 */
		return (array) apply_filters( 'dpma_faq_full_answer_allowed_html', self::base_allowed_html() );
	}

	/**
	 * The unfiltered base allowlist, built once per request.
	 *
	 * The allowed_html() method runs twice per rendered answer (sanitize() and the echo-site
	 * wp_kses()), and each run used to rebuild this array. Only this unfiltered
	 * base is memoised: the `dpma_faq_full_answer_allowed_html` filter is still
	 * applied on every call, so a filter added late (or per test) takes effect.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function base_allowed_html(): array {
		static $base = null;

		if ( null === $base ) {
			$core = wp_kses_allowed_html( 'post' );

			// The reader body is echoed after `the_content`, whose wp_filter_content_tags() has
			// already decided each image's responsive set and decoding. Core's `img` rule drops
			// them, so a phone would fetch the full-size file. An `img` rule a filter removed
			// stays removed. `fetchpriority` is not added here: see Content_Gate::body_allowed_html().
			if ( isset( $core['img'] ) && is_array( $core['img'] ) ) {
				$core['img'] = array_merge(
					$core['img'],
					array(
						'srcset'   => true,
						'sizes'    => true,
						'decoding' => true,
					)
				);
			}

			$base = array_merge(
				$core,
				array(
					'iframe' => array(
						'src'             => true,
						'width'           => true,
						'height'          => true,
						'frameborder'     => true,
						'allowfullscreen' => true,
						'allow'           => true,
						'loading'         => true,
						'class'           => true,
						'id'              => true,
						'style'           => true,
						'title'           => true, // WCAG: iframe must have a title.
						'name'            => true,
						'referrerpolicy'  => true,
						'sandbox'         => true,
					),
				)
			);
		}

		return $base;
	}

	/**
	 * Sanitise FAQ answer HTML for output.
	 *
	 * Runs wp_kses() with allowed_html() — the wp_kses_post() tag set plus
	 * iframes so oEmbed content is preserved — then drops every iframe whose src
	 * host is not on the host allowlist.
	 *
	 * @param string $html FAQ answer HTML, already passed through the_content.
	 * @return string Sanitised HTML.
	 */
	public static function sanitize( string $html ): string {
		$allowed = self::allowed_html();

		// A string this method has just returned is its own fixed point: handing it
		// back in would only repeat the same wp_kses() over text that already went
		// through it. The REST /faqs route sanitises an answer for `fullAnswer` and
		// passes the result to the item renderer, whose template sanitises it once
		// more before its echo-time wp_kses() (F-S47-04). One slot is enough: the
		// render follows the sanitise straight away. It answers only under the same
		// tag allowlist, and never for markup holding an iframe, whose host vetting
		// follows a filter that may have changed between the two calls.
		if ( '' !== $html && self::$last_sanitised === $html && self::$last_allowed === $allowed && false === stripos( $html, '<iframe' ) ) {
			return $html;
		}

		self::$last_sanitised = self::restrict_iframe_hosts( wp_kses( $html, $allowed ) );
		self::$last_allowed   = $allowed;

		return self::$last_sanitised;
	}

	/**
	 * Mark each iframe that sets no `loading` as lazy, for an answer that starts hidden.
	 *
	 * A closed FAQ accordion item holds its answer in a `<details>` the reader has not
	 * opened, yet its embed would still be fetched with the page. `loading="lazy"` defers
	 * that fetch until the item is shown. A `loading` the author wrote is kept.
	 *
	 * Only the accordion renderer calls this, on the output of sanitize(). It is not part
	 * of sanitize(): the list and grid styles, the single-FAQ shortcode and the REST
	 * `fullAnswer` field show their answer at once, and an embed there is on screen.
	 *
	 * @param string $html Sanitised answer HTML.
	 * @return string The same HTML with `loading="lazy"` added where none was set.
	 */
	public static function lazy_embeds( string $html ): string {
		if ( false === stripos( $html, '<iframe' ) ) {
			return $html;
		}

		$processor = new \WP_HTML_Tag_Processor( $html );
		$changed   = false;

		while ( $processor->next_tag( array( 'tag_name' => 'IFRAME' ) ) ) {
			if ( null === $processor->get_attribute( 'loading' ) ) {
				$processor->set_attribute( 'loading', 'lazy' );
				$changed = true;
			}
		}

		return $changed ? $processor->get_updated_html() : $html;
	}

	/**
	 * The host a browser will load for an iframe src — or '' when it cannot be
	 * stated with certainty, which the caller treats as "not allowed".
	 *
	 * PHP-B07 — wp_parse_url() and a browser's (WHATWG) URL parser disagree on
	 * some inputs: in `https://evil.example\@www.youtube.com/` PHP reads the host
	 * after the `@`, while a browser treats `\` as `/` and loads evil.example. So
	 * only the unambiguous shape is vetted: http(s), no userinfo, and no
	 * backslash, whitespace or control character anywhere once the value is
	 * trimmed (browsers trim surrounding whitespace the same way). Legitimate
	 * embed URLs never need any of those.
	 *
	 * @param string $src Decoded src attribute value.
	 * @return string Lower-cased host, or '' when the src is not vettable.
	 */
	private static function vettable_host( string $src ): string {
		$src = trim( $src );
		if ( '' === $src || 1 === preg_match( '/[\\\\\x00-\x20\x7F]/', $src ) ) {
			return '';
		}

		$parts = wp_parse_url( $src );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return '';
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'https' !== $scheme && 'http' !== $scheme ) {
			return '';
		}

		return strtolower( (string) $parts['host'] );
	}

	/**
	 * Remove <iframe> elements whose src host is not on the allowlist.
	 *
	 * The FAQ full-answer kses allowlist permits `iframe` so admin-authored
	 * oEmbed content (YouTube, Vimeo, Google, Microsoft, etc.) survives. kses
	 * cannot allowlist by host, so this post-pass drops any iframe whose src
	 * host is not explicitly trusted. The value reaches visitors as the `html`
	 * field of the FAQ REST response, which assets/js/frontend/faqs.js parses and
	 * inserts, and a document body is echoed through the same rule, so this
	 * narrows the embed surface to known providers.
	 *
	 * An iframe that passes is also hardened (PV-F-S27-04): an `http:` src becomes
	 * `https:`, YouTube's `/embed/` player is served from youtube-nocookie.com, a Vimeo
	 * player embed gets `dnt=1`, and `referrerpolicy="strict-origin-when-cross-origin"` is
	 * added when the author set none.
	 *
	 * Extend the host list with the `dpma_faq_allowed_iframe_hosts` filter if
	 * your site embeds from a provider not covered by the defaults. It governs FAQ
	 * answers and document bodies in shortcodes alike. Returning an empty array
	 * disables host filtering (allows any kses-permitted iframe). Only string
	 * entries count: a non-empty list with no usable host entry allows no iframe
	 * at all.
	 *
	 * @param string $html kses-sanitised HTML.
	 * @return string HTML with disallowed iframes removed.
	 */
	public static function restrict_iframe_hosts( string $html ): string {
		if ( false === stripos( $html, '<iframe' ) ) {
			return $html;
		}

		/**
		 * Filters the set of host suffixes whose iframes are allowed in FAQ answers
		 * and in document bodies shown by shortcodes.
		 *
		 * Hosts are matched case-insensitively as exact or subdomain matches
		 * (e.g. "youtube.com" allows "www.youtube.com"). Return an empty array
		 * to disable host filtering entirely.
		 *
		 * @param string[] $hosts Allowed host suffixes.
		 */
		$allowed_hosts = apply_filters(
			'dpma_faq_allowed_iframe_hosts',
			array(
				'youtube.com',
				'youtube-nocookie.com',
				'youtu.be',
				'vimeo.com',
				'player.vimeo.com',
				// F15-07 — embed hosts only. A bare provider domain (google.com,
				// microsoft.com, office.com, sharepoint.com, canva.com) also serves
				// arbitrary user-authored pages (sites.google.com, script.google.com,
				// any tenant's sharepoint.com), so a FAQ author could frame a page of
				// their own inside the hub. A SharePoint tenant host cannot be listed
				// here: add it with this filter.
				'docs.google.com',
				'drive.google.com',
				'calendar.google.com',
				'forms.office.com',
				'sway.office.com',
				'sway.com',
				'view.officeapps.live.com',
				'termageddon.com',
				'loom.com',
				'www.canva.com',
				'slideshare.net',
				'spotify.com',
				'soundcloud.com',
			)
		);

		// Empty allowlist = host filtering disabled (opt-out via the filter). Decided
		// on the raw filter value, before normalising.
		if ( empty( $allowed_hosts ) ) {
			return $html;
		}

		// F-S25-06 — the filter is third-party code: keep the string entries only. A
		// non-string element used to reach strtolower() and fatal every FAQ render on
		// PHP 8. A non-empty value that normalises to no host (a list of non-strings,
		// or a non-array) allows nothing; it must not read as "filtering off".
		$allowed_hosts = is_array( $allowed_hosts )
			? array_values(
				array_filter(
					array_map(
						static fn( $host ): string => is_string( $host ) ? strtolower( trim( $host ) ) : '',
						$allowed_hosts
					),
					static fn( string $host ): bool => '' !== $host
				)
			)
			: array();

		return self::drop_disallowed_iframes( $html, $allowed_hosts, false );
	}

	/**
	 * The vetting pass behind restrict_iframe_hosts(): mark, harden and remove.
	 *
	 * OOS-PHP-23 — every iframe in the returned markup has been vetted. Two shapes used
	 * to escape that:
	 *
	 * - An iframe with no `</iframe>` after it. The HTML API reads it as an incomplete
	 *   token, so next_tag() never stops on it and it came back unvetted — while a
	 *   browser still builds the element (its raw text runs to the end of the input)
	 *   and loads its src. Such an iframe is closed where the browser closes it, at the
	 *   end of the answer, and the pass starts again. A token still incomplete after
	 *   that (a tag cut off mid-attribute, say) cannot be vetted, and an unvetted tail
	 *   would merge with whatever markup follows the answer on the page, so the answer
	 *   fails closed.
	 * - An opener inside a blocked iframe's raw text. The removal stops short of
	 *   another `<iframe` (F15-06), so removing the blocked opener turns that text into
	 *   markup the pass never vetted. Whenever something was removed, the result is
	 *   vetted again. Each repeat removes at least one opener, so it ends.
	 *
	 * @param string   $html          Markup to vet.
	 * @param string[] $allowed_hosts Normalised, non-empty host allowlist.
	 * @param bool     $closer_added  Whether this chain already closed an unclosed iframe.
	 * @return string Markup whose every iframe was vetted, or '' when it cannot be.
	 */
	private static function drop_disallowed_iframes( string $html, array $allowed_hosts, bool $closer_added ): string {
		// F1-08 — the DECISION is made by the HTML API, not by a regex over
		// untrusted markup.
		//
		// The rule ("use the WP HTML API, never regex on markup") exists because
		// a regex cannot be parser-correct on malformed input, unusual attribute
		// ordering, or comments. WP_HTML_Tag_Processor is a real HTML parser and
		// gives the src back already decoded, so host extraction is exact.
		//
		// This was not theoretical. The old src regex required a QUOTED value,
		// so `<iframe src=https://youtu.be/ok>` matched nothing and fell into
		// the "no src — drop it" branch: a legitimate embed, silently stripped
		// from FAQ answers. tests/faq-iframe-allowlist-guard.php fails on
		// exactly that case when the old implementation is restored.
		//
		// What the API cannot do (as of WP 6.7) is REMOVE an element — it edits
		// attributes and text, not structure. So disallowed iframes are marked
		// with a sentinel attribute the processor writes itself, and one narrow
		// removal keys on that sentinel. The distinction matters: that regex
		// matches a token WE generated, whose spelling and quoting are
		// guaranteed by the HTML API's own serializer, rather than trying to
		// recognise attacker-influenced markup.
		//
		// F15-06 — the sentinel is unique to this call. A fixed name could be
		// spelled by the author inside an attribute of an allowed iframe, and the
		// removal pattern would then take that iframe out too.
		$marker    = 'data-dpma-blocked-' . bin2hex( random_bytes( 8 ) );
		$processor = new \WP_HTML_Tag_Processor( $html );
		$marked    = false;
		$changed   = false;

		while ( $processor->next_tag( array( 'tag_name' => 'IFRAME' ) ) ) {
			$src = $processor->get_attribute( 'src' );

			// No src, or a non-string (a boolean attribute) — nothing to vet.
			$host = is_string( $src ) ? self::vettable_host( $src ) : '';

			// An empty host means relative, protocol-relative, or a
			// javascript:/data: scheme. None of those can be host-checked, so
			// none of them are allowed.
			$allowed = false;

			if ( '' !== $host ) {
				$host = strtolower( $host );

				foreach ( $allowed_hosts as $allowed_host ) {
					if ( $host === $allowed_host || str_ends_with( $host, '.' . $allowed_host ) ) {
						$allowed = true;
						break;
					}
				}
			}

			if ( ! $allowed ) {
				$processor->set_attribute( $marker, '1' );
				$marked = true;
				continue;
			}

			// PV-F-S27-04 — the host check says which site may load; this hardens HOW it
			// loads. The src goes over https, YouTube's /embed/ player is served from its
			// no-cookie host, and an origin-only referrer is the default. Runs at render, so
			// it also covers answers stored before it existed.
			$hardened = self::harden_embed_src( (string) $src );
			if ( $hardened !== trim( (string) $src ) ) {
				$processor->set_attribute( 'src', $hardened );
				$changed = true;
			}
			if ( null === $processor->get_attribute( 'referrerpolicy' ) ) {
				$processor->set_attribute( 'referrerpolicy', 'strict-origin-when-cross-origin' );
				$changed = true;
			}

			// F15-07 — an allowed embed may still only ask for the features an
			// embed needs; never camera, microphone, clipboard-read, etc.
			$permissions = $processor->get_attribute( 'allow' );
			if ( is_string( $permissions ) ) {
				$safe = self::safe_permissions( $permissions );

				if ( $safe !== $permissions ) {
					if ( '' === $safe ) {
						$processor->remove_attribute( 'allow' );
					} else {
						$processor->set_attribute( 'allow', $safe );
					}
					$changed = true;
				}
			}
		}

		// OOS-PHP-23 — the scan stopped on a token it could not finish, so everything
		// from there to the end went unvetted. The edits made so far are discarded with
		// this processor: the pass restarts on the closed markup.
		if ( $processor->paused_at_incomplete_token() ) {
			return $closer_added ? '' : self::drop_disallowed_iframes( $html . '</iframe>', $allowed_hosts, true );
		}

		if ( ! $marked ) {
			return $changed ? $processor->get_updated_html() : $html;
		}

		// Remove the marked elements. The pattern is anchored on the sentinel,
		// so it can only match tags this method just wrote.
		//
		// F15-06 — the tail up to the closing tag may not cross another
		// `<iframe`: kses does not balance tags, so an unclosed blocked iframe
		// would otherwise run on to the NEXT `</iframe>` and delete the text in
		// between and an allowed embed. The opening tag is matched attribute-aware
		// (a quoted `>` does not end it).
		$attrs = '(?:"[^"]*"|\'[^\']*\'|[^>"\'])*';

		$updated = $processor->get_updated_html();
		$removed = preg_replace(
			'#<iframe\b' . $attrs . '?\s' . preg_quote( $marker, '#' ) . '="1"' . $attrs . '>(?:(?:(?!<iframe\b).)*?</iframe>)?#is',
			'',
			$updated
		);

		if ( null === $removed ) {
			// F-S25-05 — a PCRE failure (backtrack or JIT stack limit on a very large
			// answer) returns null, and casting that to a string would empty the whole
			// answer. Fall back to a pass that only drops the marked opening tags: it has
			// no tail, so it cannot hit the limit that failed above. Text a blocked
			// iframe held stays as inert fallback text and the answer survives; only
			// when this pass fails too does the answer fail closed.
			self::report_strip_failure( preg_last_error_msg() );

			$removed = preg_replace(
				'#<iframe\b' . $attrs . '?\s' . preg_quote( $marker, '#' ) . '="1"' . $attrs . '>#i',
				'',
				$updated
			);
		}

		// A marked opener that survived the removal would ship a blocked iframe; it
		// would also keep the repeat below from shrinking the markup.
		if ( null === $removed || false !== strpos( $removed, $marker ) ) {
			return '';
		}

		// OOS-PHP-23 — a removal that stopped short of another `<iframe` has turned the
		// blocked iframe's raw text into markup: vet the result again. Every removed
		// opener takes one `<iframe` with it, so the repeats end.
		return false === stripos( $removed, '<iframe' ) ? $removed : self::drop_disallowed_iframes( $removed, $allowed_hosts, $closer_added );
	}

	/**
	 * Log a regex failure while removing blocked iframes, once per request.
	 *
	 * @param string $reason The PCRE error message.
	 */
	private static function report_strip_failure( string $reason ): void {
		static $reported = false;

		if ( $reported ) {
			return;
		}
		$reported = true;

		Event_Log::warning( 'faq_iframe_strip_regex_failed', array( 'error' => $reason ) );
	}

	/**
	 * Harden an allowlisted embed's src (PV-F-S27-04).
	 *
	 * The value has already passed vettable_host(), so it is a plain http(s) URL with
	 * no userinfo, backslash or whitespace. Two rewrites: `http:` becomes `https:` (an
	 * embed must not load over an unencrypted connection, nor be blocked as mixed
	 * content), and YouTube's `/embed/` player moves to youtube-nocookie.com, which
	 * sets no tracking cookie until the visitor plays the video. A Vimeo player URL
	 * (player.vimeo.com/video/…) gets `dnt=1` unless the author already set a `dnt`.
	 * Watch URLs and youtu.be links are left alone.
	 *
	 * @param string $src Decoded src attribute value.
	 * @return string The trimmed src, hardened.
	 */
	private static function harden_embed_src( string $src ): string {
		$src = (string) preg_replace( '#^http://#i', 'https://', trim( $src ) );

		$src = (string) preg_replace( '#^https://(?:www\.)?youtube\.com(?=/embed/)#i', 'https://www.youtube-nocookie.com', $src );

		// PV-F-S34-03 — Vimeo's counterpart of no-cookie: `dnt=1` asks the player not to
		// track the viewer. Only the player path, and only when the author set no `dnt`.
		$parts = wp_parse_url( $src );
		if (
			is_array( $parts )
			&& 'player.vimeo.com' === strtolower( (string) ( $parts['host'] ?? '' ) )
			&& str_starts_with( (string) ( $parts['path'] ?? '' ), '/video/' )
			&& 1 !== preg_match( '/(?:^|&)dnt=/i', (string) ( $parts['query'] ?? '' ) )
		) {
			$fragment = isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';
			$base     = '' !== $fragment ? substr( $src, 0, -strlen( $fragment ) ) : $src;
			$joiner   = false === strpos( $base, '?' ) ? '?' : ( str_ends_with( $base, '?' ) ? '' : '&' );

			$src = $base . $joiner . 'dnt=1' . $fragment;
		}

		return $src;
	}

	/**
	 * Cut an iframe `allow` (Permissions Policy) value down to the features an
	 * embed legitimately needs.
	 *
	 * @param string $allow Original attribute value.
	 * @return string Directives whose feature is on the safe list, joined with "; ";
	 *                '' when none remain.
	 */
	private static function safe_permissions( string $allow ): string {
		$safe_features = array(
			'accelerometer',
			'autoplay',
			'clipboard-write',
			'encrypted-media',
			'fullscreen',
			'gyroscope',
			'picture-in-picture',
			'web-share',
		);

		$kept = array();

		foreach ( explode( ';', $allow ) as $directive ) {
			$directive = trim( $directive );
			$feature   = strtolower( (string) strtok( $directive, " \t\n\r\f" ) );

			if ( '' !== $feature && in_array( $feature, $safe_features, true ) ) {
				$kept[] = $directive;
			}
		}

		return implode( '; ', $kept );
	}
}
