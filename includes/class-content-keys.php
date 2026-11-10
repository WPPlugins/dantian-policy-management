<?php
/**
 * The keys the plugin registers its post types and taxonomies under.
 *
 * The plugin registers two post types and five taxonomies. Each key is held in an
 * identity option, so an operator can rename it. This class is the one place that
 * knows which options exist and what each defaults to. Every reader in the plugin asks it for a key
 * and none writes an identity option name next to a default of its own.
 *
 * The defaults carry the `dpma_` prefix, so nothing the plugin registers shares a
 * name with another plugin or with a theme. Public URLs are not affected: each
 * object's `rewrite.slug` is written out in the registration and does not follow
 * the key.
 *
 * The class has no dependencies beyond get_option(), sanitize_key() and __() (and
 * wp_trigger_error() when it exists), so the uninstaller and the test bootstraps
 * can load it directly. The write-time checks (sanitize(), rejection_reason())
 * also ask post_type_exists() / taxonomy_exists() and, when it is loaded,
 * CPT_Manager; they run only inside WordPress.
 *
 * @package Dpma
 * @since   1.0.0
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Resolver for the post type and taxonomy keys.
 */
final class Content_Keys {

	/**
	 * Kind of an option that names a post type.
	 */
	public const KIND_POST_TYPE = 'post_type';

	/**
	 * Kind of an option that names a taxonomy.
	 */
	public const KIND_TAXONOMY = 'taxonomy';

	/**
	 * Longest key WordPress accepts, by kind (register_post_type() and register_taxonomy()).
	 *
	 * @var array<string,int>
	 */
	public const MAX_LENGTH = array(
		'post_type' => 20,
		'taxonomy'  => 32,
	);

	/**
	 * Every identity option: option name => array( kind, default key ).
	 *
	 * The only place the defaults are written.
	 *
	 * @var array<string,array{0:string,1:string}>
	 */
	public const KEYS = array(
		'dpma_document_cpt'             => array( 'post_type', 'dpma_document' ),
		'dpma_faq_cpt'                  => array( 'post_type', 'dpma_faq' ),
		'dpma_document_type_tax'        => array( 'taxonomy', 'dpma_document_type' ),
		'dpma_document_category_tax'    => array( 'taxonomy', 'dpma_document_category' ),
		'dpma_document_tag_tax'         => array( 'taxonomy', 'dpma_document_tag' ),
		'dpma_faq_category_tax'         => array( 'taxonomy', 'dpma_faq_category' ),
		'dpma_regulatory_framework_tax' => array( 'taxonomy', 'dpma_regulatory_framework' ),
	);

	/**
	 * Keys WordPress reserves for its own post types and taxonomies.
	 *
	 * Core does not refuse these. `register_post_type()` returns WP_Error only for
	 * an empty key or one over 20 characters (`register_taxonomy()`: 32); any other
	 * call with a key core already uses replaces core's type with this plugin's
	 * arguments. Registration here is config-first, so a key that already exists
	 * when the plugin registers (most core types do by then) is adopted instead:
	 * the plugin would treat core's pages, menu items or categories as its own
	 * documents and terms. Either way this list is the only guard.
	 *
	 * Core's own taxonomies are listed too. A slug is checked without knowing which
	 * kind of object it will name, so one list guards the post-type and taxonomy
	 * options alike, and a configuration can never point the plugin at a taxonomy
	 * WordPress itself owns (category, post_tag, and so on) and treat it as its own.
	 *
	 * Source: register_post_type() reserved post types; core post types from
	 * create_initial_post_types() (wp_font_family / wp_font_face since 6.5); core
	 * taxonomy names from create_initial_taxonomies().
	 * https://developer.wordpress.org/reference/functions/register_post_type/
	 *
	 * @var string[]
	 */
	public const RESERVED = array(
		'post',
		'page',
		'attachment',
		'revision',
		'nav_menu_item',
		'custom_css',
		'customize_changeset',
		'oembed_cache',
		'user_request',
		'wp_block',
		'wp_template',
		'wp_template_part',
		'wp_global_styles',
		'wp_navigation',
		'wp_font_family',
		'wp_font_face',
		'action',
		'author',
		'order',
		'theme',
		'category',
		'post_tag',
		'nav_menu',
		'link_category',
		'post_format',
		'wp_theme',
		'wp_template_part_area',
		'wp_pattern_category',
	);

	/**
	 * WordPress's Reserved Terms: the public query variables a key must not shadow.
	 *
	 * Every post type and taxonomy this plugin registers has `query_var => true`, so
	 * its key becomes a query variable. A key equal to one of core's (`name`, `year`,
	 * `type`, `s`, `paged`, `feed`, and so on) would collide with core's own request
	 * parsing. Unlike RESERVED, this list is enforced on save only (see
	 * is_reserved_term()); get() never sets a stored key aside for it, because
	 * falling back would re-key content an install already holds.
	 *
	 * is_reserved_term() unions this with the defaults of WP::$public_query_vars and
	 * WP::$private_query_vars, so the list follows core when core adds a variable.
	 *
	 * Source: https://developer.wordpress.org/reference/functions/register_taxonomy/#reserved-terms
	 *
	 * @var string[]
	 */
	public const RESERVED_QUERY_VARS = array(
		'attachment',
		'attachment_id',
		'author',
		'author_name',
		'calendar',
		'cat',
		'category',
		'category__and',
		'category__in',
		'category__not_in',
		'category_name',
		'comments_per_page',
		'comments_popup',
		'cpage',
		'custom',
		'customize_messenger_channel',
		'customized',
		'day',
		'debug',
		'embed',
		'error',
		'exact',
		'feed',
		'fields',
		'hour',
		'link_category',
		'm',
		'minute',
		'monthnum',
		'more',
		'name',
		'nav_menu',
		'nav_menu_item',
		'nopaging',
		'offset',
		'order',
		'orderby',
		'p',
		'page',
		'page_id',
		'paged',
		'pagename',
		'pb',
		'perm',
		'post',
		'post__in',
		'post__not_in',
		'post_format',
		'post_mime_type',
		'post_status',
		'post_tag',
		'post_type',
		'posts',
		'posts_per_archive_page',
		'posts_per_page',
		'preview',
		'robots',
		's',
		'search',
		'second',
		'sentence',
		'showposts',
		'static',
		'status',
		'subpost',
		'subpost_id',
		'tag',
		'tag__and',
		'tag__in',
		'tag__not_in',
		'tag_id',
		'tag_slug__and',
		'tag_slug__in',
		'taxonomy',
		'term',
		'terms',
		'theme',
		'themes',
		'title',
		'type',
		'types',
		'w',
		'withcomments',
		'withoutcomments',
		'year',
	);

	/**
	 * Keys get() has resolved in this request, by option and the stored values they were resolved from.
	 *
	 * @var array<string,string>
	 */
	private static array $resolved = array();

	/**
	 * Stored keys get() has already reported as unusable in this request, as "option|key" => true.
	 *
	 * @var array<string,bool>
	 */
	private static array $reported = array();

	/**
	 * The key stored in an identity option, or its default when the option is absent or empty.
	 *
	 * An unknown option name returns an empty string.
	 *
	 * F-S19-06: the stored key is held to the rules sanitize() enforces on write,
	 * because not every write passes through it: `sanitize_option` runs only where
	 * register_setting() has run, so WP-CLI, a migration or a database import can
	 * store anything. A stored key that is not a sanitised key, is over the limit for
	 * its kind, is reserved by WordPress, or is already held by an earlier option of
	 * the same kind (the order of KEYS decides, so one of the two keeps it) resolves
	 * to the default instead, and the fallback is reported once per request.
	 *
	 * The answer is memoised per request under the stored values it depends on (this
	 * option and the earlier ones of its kind, all autoloaded), so a write in the same
	 * request is validated again with no explicit invalidation.
	 *
	 * @param string $option Identity option name.
	 * @return string
	 */
	public static function get( string $option ): string {
		if ( ! isset( self::KEYS[ $option ] ) ) {
			return '';
		}

		$kind   = self::KEYS[ $option ][0];
		$stored = array();
		foreach ( self::KEYS as $name => $row ) {
			if ( $row[0] !== $kind ) {
				continue;
			}
			$value           = get_option( $name );
			$stored[ $name ] = is_string( $value ) ? $value : '';
			if ( $name === $option ) {
				break;
			}
		}

		$memo = $option . '|' . implode( '|', $stored );
		if ( isset( self::$resolved[ $memo ] ) ) {
			return self::$resolved[ $memo ];
		}

		// Resolve the kind's options in order up to this one, so each earlier
		// option's key is taken before this one is checked against it.
		$taken = array();
		$key   = '';
		foreach ( $stored as $name => $value ) {
			$key = self::KEYS[ $name ][1];
			if ( '' !== $value ) {
				if ( self::is_usable( $name, $value ) && ! in_array( $value, $taken, true ) ) {
					$key = $value;
				} else {
					self::report_unusable( $name, $value );
				}
			}
			$taken[] = $key;
		}

		self::$resolved[ $memo ] = $key;
		return $key;
	}

	/**
	 * Whether a stored key meets the rules a key is held to on write: a sanitised
	 * key, within the limit for the option's kind, and not reserved by WordPress.
	 *
	 * "A sanitised key" is tested as the alphabet sanitize_key() leaves (lowercase
	 * letters, digits, `_` and `-`) rather than by calling it: get() runs this for
	 * every identity read, and sanitize_key() runs a filter each time.
	 *
	 * @param string $option Identity option name.
	 * @param string $key    Stored key.
	 * @return bool
	 */
	private static function is_usable( string $option, string $key ): bool {
		return 1 === preg_match( '/^[a-z0-9_\-]+\z/', $key )
			&& strlen( $key ) <= self::MAX_LENGTH[ self::kind_of( $option ) ]
			&& ! in_array( $key, self::RESERVED, true );
	}

	/**
	 * Whether a candidate key is one of WordPress's reserved query-var terms, for a save.
	 *
	 * The documented Reserved Terms plus the defaults of the WP class's public and
	 * private query vars (read from the class, so no `$wp` instance is needed and it
	 * works before `init`). A key the option already stores is not refused: saving
	 * the settings unchanged must not swap it for the default, which would re-key the
	 * content filed under it. The read side never asks this (see RESERVED_QUERY_VARS).
	 *
	 * @param string $option Identity option name.
	 * @param string $key    Candidate key, already sanitised.
	 * @return bool
	 */
	private static function is_reserved_term( string $option, string $key ): bool {
		$stored = get_option( $option );
		if ( is_string( $stored ) && $stored === $key ) {
			return false;
		}

		if ( in_array( $key, self::RESERVED_QUERY_VARS, true ) ) {
			return true;
		}

		if ( ! class_exists( 'WP', false ) ) {
			return false;
		}

		$defaults = get_class_vars( 'WP' );
		foreach ( array( 'public_query_vars', 'private_query_vars' ) as $property ) {
			if ( isset( $defaults[ $property ] ) && is_array( $defaults[ $property ] ) && in_array( $key, $defaults[ $property ], true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Report, once per request, that a stored key was set aside for the default.
	 *
	 * Through wp_trigger_error(), which reaches the debug log when WP_DEBUG is on.
	 * Not the event log: this runs on `init` for every request, front end included,
	 * so a row per request would be a database write on every page view for as long
	 * as the key stays wrong. The check for the function keeps the class loadable
	 * without WordPress, as the test bootstraps load it.
	 *
	 * @param string $option Identity option name.
	 * @param string $key    The stored key that was set aside.
	 */
	private static function report_unusable( string $option, string $key ): void {
		if ( isset( self::$reported[ $option . '|' . $key ] ) ) {
			return;
		}
		self::$reported[ $option . '|' . $key ] = true;

		if ( function_exists( 'wp_trigger_error' ) ) {
			wp_trigger_error(
				__METHOD__,
				sprintf(
					'The key "%1$s" stored in %2$s is reserved, invalid, too long or already used by another content type, so "%3$s" is registered instead. Save a different key in the plugin settings.',
					$key,
					$option,
					self::KEYS[ $option ][1]
				),
				E_USER_WARNING
			);
		}
	}

	/**
	 * The document post type key.
	 *
	 * @return string
	 */
	public static function document(): string {
		return self::get( 'dpma_document_cpt' );
	}

	/**
	 * The FAQ post type key.
	 *
	 * @return string
	 */
	public static function faq(): string {
		return self::get( 'dpma_faq_cpt' );
	}

	/**
	 * The document type taxonomy key.
	 *
	 * @return string
	 */
	public static function document_type(): string {
		return self::get( 'dpma_document_type_tax' );
	}

	/**
	 * Key that stands for "no Document Type" in a store keyed by document-type slug.
	 *
	 * C3 (2026-10-25): a document with no Document Type is a modelled bucket,
	 * "Other (no type)", not a dead end. The Edit Suggestion role matrix
	 * (`dpma_doctype_suggestion_roles`) keeps that bucket's roles under this key
	 * (Edit_Suggestions::UNTYPED_KEY). The leading underscores keep it apart from
	 * any slug core generates for a term, and it survives sanitize_key(). It is
	 * declared here, in the leaf class, because the settings sanitizer and the
	 * setup wizard read it as well as Edit_Suggestions.
	 *
	 * @var string
	 */
	public const UNTYPED_DOCUMENT_TYPE = '__untyped';

	/**
	 * The label of the "no Document Type" bucket (C3, 2026-10-25).
	 *
	 * One source for every surface that names the untyped state: the Document
	 * Hub's synthetic tab, the Documents list's type filter and the Edit
	 * Suggestion role matrix row. It reads apart from the hub's in-tab
	 * "No category" box, which means typed but uncategorised.
	 *
	 * @return string Translated label.
	 */
	public static function untyped_label(): string {
		return __( 'Other (no type)', 'dantian-policy-management' );
	}

	/**
	 * The document category taxonomy key.
	 *
	 * @return string
	 */
	public static function document_category(): string {
		return self::get( 'dpma_document_category_tax' );
	}

	/**
	 * The document tag taxonomy key.
	 *
	 * @return string
	 */
	public static function document_tag(): string {
		return self::get( 'dpma_document_tag_tax' );
	}

	/**
	 * The FAQ category taxonomy key.
	 *
	 * @return string
	 */
	public static function faq_category(): string {
		return self::get( 'dpma_faq_category_tax' );
	}

	/**
	 * The regulatory framework taxonomy key.
	 *
	 * @return string
	 */
	public static function regulatory_framework(): string {
		return self::get( 'dpma_regulatory_framework_tax' );
	}

	/**
	 * The default (prefixed) key for an identity option.
	 *
	 * @param string $option Identity option name.
	 * @return string Empty string for an unknown option.
	 */
	public static function default_for( string $option ): string {
		return self::KEYS[ $option ][1] ?? '';
	}

	/**
	 * Whether an identity option names a post type or a taxonomy.
	 *
	 * @param string $option Identity option name.
	 * @return string One of the KIND_* constants, or an empty string for an unknown option.
	 */
	public static function kind_of( string $option ): string {
		return self::KEYS[ $option ][0] ?? '';
	}

	/**
	 * The user meta keys core stores a post type's or taxonomy's screen options under.
	 *
	 * The list and term screens (screen id `edit-{key}`) keep the per-page count
	 * and the hidden columns; the post editor (screen id `{key}`) also keeps the
	 * hidden, closed and ordered meta boxes and the column layout. The names carry
	 * the key, not the dpma_ prefix, so uninstall removes them by name.
	 * Source: WP_Screen::render_per_page_options() / get_hidden_columns() /
	 * get_hidden_meta_boxes(), and the closed-postboxes / meta-box-order AJAX
	 * handlers in wp-admin/includes/ajax-actions.php.
	 *
	 * @param string $kind self::KIND_POST_TYPE or self::KIND_TAXONOMY.
	 * @param string $key  Post type or taxonomy key.
	 * @return string[]
	 */
	public static function screen_option_keys( string $kind, string $key ): array {
		// render_per_page_options() names the per-page row after the screen id with its hyphens turned to underscores.
		$names = array( 'edit_' . str_replace( '-', '_', $key ) . '_per_page', 'manageedit-' . $key . 'columnshidden' );
		if ( self::KIND_POST_TYPE === $kind ) {
			$names = array_merge(
				$names,
				array( 'metaboxhidden_' . $key, 'closedpostboxes_' . $key, 'meta-box-order_' . $key, 'screen_layout_' . $key )
			);
		}
		return $names;
	}

	/**
	 * Every identity option name, post types first.
	 *
	 * @return string[]
	 */
	public static function options(): array {
		return array_keys( self::KEYS );
	}

	/**
	 * The other identity option of the same kind whose key equals a candidate, or ''.
	 *
	 * Post types share one registry and taxonomies another. Two options of one kind
	 * holding the same key make the second register_*() call silently replace the
	 * first: documents and FAQs merge into one type, or two taxonomies into one.
	 *
	 * Each other option counts at its effective key: the pending value when the
	 * caller is about to write one for it, else what get() resolves (the stored key,
	 * or the default when nothing is stored).
	 *
	 * @param string               $option  Identity option the candidate is for.
	 * @param string               $key     Candidate key, already sanitised.
	 * @param array<string,string> $pending Keys about to be written, by option name.
	 * @return string The option that holds the key, or '' when none does.
	 */
	public static function conflicting_option( string $option, string $key, array $pending = array() ): string {
		$kind = self::kind_of( $option );
		if ( '' === $kind || '' === $key ) {
			return '';
		}

		foreach ( self::KEYS as $other => $row ) {
			if ( $other === $option || $row[0] !== $kind ) {
				continue;
			}
			$effective = isset( $pending[ $other ] ) ? (string) $pending[ $other ] : self::get( $other );
			if ( $effective === $key ) {
				return $other;
			}
		}

		return '';
	}

	/**
	 * Sanitize a key submitted for an identity option.
	 *
	 * A bare `sanitize_key()` lets an operator store an empty string. Once stored,
	 * the option exists as '', which defeats the registered default (it applies only
	 * when the option is absent). A value that sanitises to nothing, exceeds the
	 * limit for the option's kind, or is reserved by WordPress (a reserved post type
	 * or taxonomy, or a reserved query-var term; F-S21-01) falls back to the
	 * option's default instead of being stored. Returning the default is deliberate:
	 * storing a key that registers nothing leaves a site whose whole document
	 * surface has vanished with no error to explain it.
	 *
	 * A key another option of the same kind already holds ({@see self::conflicting_option()}),
	 * or one another owner already registered ({@see self::is_owned_elsewhere()}),
	 * keeps the option's current key instead: the default is no safe fallback there,
	 * because it may be the very key the other option holds. This runs on every
	 * write through `sanitize_option`, so it also covers the setup wizard's own
	 * writes. Options are written one at a time, so a swap of two keys in one
	 * request (A takes B's key while B takes A's) is refused for both: each write
	 * meets the other option's key still stored. Change one to a free key first.
	 *
	 * Usable as a `register_setting()` sanitize_callback through a closure.
	 *
	 * @param string $option Identity option name.
	 * @param mixed  $value  Raw submitted value.
	 * @return string The sanitised key, or the option's default.
	 */
	public static function sanitize( string $option, $value ): string {
		$default = self::default_for( $option );
		if ( '' === $default ) {
			return '';
		}

		$sanitized = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';

		if ( '' === $sanitized ) {
			return $default;
		}

		if ( strlen( $sanitized ) > self::MAX_LENGTH[ self::kind_of( $option ) ] ) {
			return $default;
		}

		if ( in_array( $sanitized, self::RESERVED, true ) || self::is_reserved_term( $option, $sanitized ) ) {
			return $default;
		}

		if ( self::is_owned_elsewhere( $option, $sanitized ) || '' !== self::conflicting_option( $option, $sanitized ) ) {
			return self::get( $option );
		}

		return $sanitized;
	}

	/**
	 * Whether a candidate key names a post type or taxonomy that something other
	 * than this plugin registered: WordPress, the theme or another plugin (F-S13-01).
	 *
	 * Registration is config-first, so a key that already exists is adopted, not
	 * registered: storing it would make the plugin, and its visibility gate, treat
	 * another owner's live content as its documents or terms. That adoption is kept
	 * for the key the option already stores (a site whose stored key is "adopted"
	 * re-saves its settings unchanged) and refused for any new key.
	 *
	 * A key this plugin registered in this request is its own. When CPT_Manager is
	 * not loaded the plugin registered nothing here, so an existing key is foreign.
	 *
	 * @param string $option Identity option name.
	 * @param string $key    Candidate key, already sanitised.
	 * @return bool
	 */
	private static function is_owned_elsewhere( string $option, string $key ): bool {
		$stored = get_option( $option );
		if ( is_string( $stored ) && $stored === $key ) {
			return false;
		}

		$kind   = self::kind_of( $option );
		$exists = self::KIND_POST_TYPE === $kind ? post_type_exists( $key ) : taxonomy_exists( $key );
		if ( ! $exists ) {
			return false;
		}

		return ! ( class_exists( CPT_Manager::class, false ) && CPT_Manager::registered_by_plugin( $kind, $key ) );
	}

	/**
	 * Why a candidate key is unacceptable for an identity option, or '' when it is fine.
	 *
	 * Lets the setup wizard and the settings screen tell the operator what was wrong
	 * instead of silently substituting the default, which keeps the site working but
	 * on its own looks like the field ignored the input.
	 *
	 * @param string               $option  Identity option name.
	 * @param string               $value   Candidate key (raw).
	 * @param array<string,string> $pending Keys about to be written for other options, by option
	 *                                      name; see {@see self::conflicting_option()}.
	 * @return string Human-readable reason, or '' when acceptable.
	 */
	public static function rejection_reason( string $option, string $value, array $pending = array() ): string {
		$sanitized = sanitize_key( $value );

		if ( '' === $sanitized ) {
			return __( 'Enter a slug using lowercase letters, numbers, hyphens or underscores.', 'dantian-policy-management' );
		}

		$limit = self::MAX_LENGTH[ self::kind_of( $option ) ] ?? self::MAX_LENGTH[ self::KIND_POST_TYPE ];
		if ( strlen( $sanitized ) > $limit ) {
			return sprintf(
				/* translators: %d: maximum slug length */
				__( 'That slug is too long. WordPress accepts at most %d characters.', 'dantian-policy-management' ),
				$limit
			);
		}

		if ( in_array( $sanitized, self::RESERVED, true ) || self::is_reserved_term( $option, $sanitized ) ) {
			return sprintf(
				/* translators: %s: the reserved slug the operator entered */
				__( '"%s" is reserved by WordPress and cannot be used as a slug.', 'dantian-policy-management' ),
				$sanitized
			);
		}

		if ( self::is_owned_elsewhere( $option, $sanitized ) ) {
			return sprintf(
				/* translators: %s: the slug the operator entered */
				__( '"%s" is already registered by WordPress, the theme or another plugin. Choose a slug no other content type uses.', 'dantian-policy-management' ),
				$sanitized
			);
		}

		if ( '' !== self::conflicting_option( $option, $sanitized, $pending ) ) {
			return __( 'That slug is already used for another content type. Choose a different one.', 'dantian-policy-management' );
		}

		return '';
	}
}
