<?php
/**
 * Role lists stored as private taxonomy terms (D-8).
 *
 * A document's audience (who may view it) and its acknowledgement roles (who
 * must acknowledge it) were each one serialized array in post meta, so every
 * membership test was a substring LIKE. They move to two private taxonomies
 * whose term slug is the role key:
 *
 * - `dpma_audience_role` on documents and FAQs. "No Target Audience roles" is
 *   the sentinel term `dpma-any-signed-in` (the slug predates FREE-H3: the gate
 *   reads it as every signed-in user on Internal Use or unclassified content,
 *   and as editors only on Restricted or Confidential content —
 *   Visibility::empty_audience_admits()), so a post with no audience term at
 *   all is missing state, which the visibility gate treats as hidden.
 * - `dpma_ack_role` on documents. No terms means no role targeting.
 *
 * No core path can assign these terms: every taxonomy capability is
 * `do_not_allow`, which WP_User::has_cap() refuses for every user, super admins
 * included, so `tax_input` (wp_insert_post(), edit_post(), bulk edit), XML-RPC
 * term assignment and edit-tags.php all drop or refuse them. Only the stores'
 * set() writes them. Who may change a role list is still decided by the meta
 * key's own `edit_post_meta` check (user_can_set()).
 *
 * The terms are the record and the visibility gate reads them. The meta key
 * stays as a shim (the meta seam imports and REST use): a read of it answers
 * from the terms, and a write goes to the terms first and then to the meta row,
 * which is kept as a shadow of the last list asked for. Code that must reach
 * the real row runs inside raw().
 *
 * Neither taxonomy is attached to a post type (D-8b): get_object_taxonomies()
 * never names them, so nothing that walks a post type's taxonomies (term
 * caches, the_taxonomies(), exports, REST) sees them. What core no longer does
 * for them the stores do: prime() fills their relationship cache, and a deleted
 * post's relationships are deleted here.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Shared store for a role list kept as private taxonomy terms.
 *
 * Subclasses set TAXONOMY, META_KEY and (for the audience) SENTINEL.
 */
abstract class Role_Terms {

	/**
	 * Taxonomy key. Set by each store.
	 */
	public const TAXONOMY = '';

	/**
	 * Post meta key the list was stored under, and whose edit_post_meta check
	 * still authorises a change.
	 */
	public const META_KEY = '';

	/**
	 * Term slug meaning "no role restriction". Empty when the list has none.
	 */
	public const SENTINEL = '';

	/**
	 * Stores whose hooks are registered, by taxonomy.
	 *
	 * @var array<string, true>
	 */
	private static array $registered = array();

	/**
	 * Per-request term lookups, by taxonomy: the term_taxonomy_ids of a slug list
	 * (tt_ids_for()), and under {@see self::TERM_ID_KEY} the term_id of a single
	 * slug (ensure_term()). Both go together when a term is created, edited or
	 * deleted (forget_tt_ids()).
	 *
	 * @var array<string, array<string, int[]|array<string, int>>>
	 */
	private static array $tt_memo = array();

	/**
	 * The sub-key of {@see self::$tt_memo} holding slug => term_id. sanitize_key()
	 * never returns a '#', so no slug list can spell it.
	 */
	private const TERM_ID_KEY = '#term_id';

	/**
	 * Whether the shim stands aside, so the meta API reaches the real row (the
	 * shadow write). See raw().
	 *
	 * @var bool
	 */
	private static bool $bypass = false;

	/**
	 * Posts a query returned whose terms are loaded together on the first
	 * read of any of them, by taxonomy (see queue_lazy_prime()).
	 *
	 * @var array<string, array<int, true>>
	 */
	private static array $lazy = array();

	/**
	 * Keys a store write is storing as given, so their sanitize callbacks keep
	 * the list (see writing_verbatim()).
	 *
	 * @var array<string, true>
	 */
	private static array $verbatim = array();

	/**
	 * Post types the taxonomy is registered for.
	 *
	 * @return string[]
	 */
	abstract public static function object_types(): array;

	/**
	 * Taxonomy labels.
	 *
	 * @return array<string, string>
	 */
	abstract protected static function labels(): array;

	/**
	 * Whether a failed write clears the post's terms instead of leaving them.
	 *
	 * The audience clears them, so the post reads as missing state (hidden)
	 * rather than keeping a list that may be wider than the one asked for.
	 */
	abstract protected static function clears_on_failure(): bool;

	/**
	 * Register the taxonomy and the meta-key shim. Idempotent.
	 */
	public static function register(): void {
		if ( isset( self::$registered[ static::TAXONOMY ] ) ) {
			return;
		}
		self::$registered[ static::TAXONOMY ] = true;

		add_action( 'init', array( static::class, 'register_taxonomy_type' ), 5 );

		foreach ( array( 'created_', 'edited_', 'delete_' ) as $event ) {
			add_action( $event . static::TAXONOMY, array( static::class, 'forget_tt_ids' ) );
		}
		// Term IDs belong to one site.
		add_action( 'switch_blog', array( static::class, 'forget_tt_ids' ) );

		// D-8b: core deletes only get_object_taxonomies( $post_type ) relationships.
		add_action( 'deleted_post', array( static::class, 'delete_post_relationships' ), 10, 2 );
		// D-8b: the WordPress Importer's meta write would drop unregistered roles.
		add_action( 'import_post_meta', array( static::class, 'import_post_meta' ), 10, 3 );

		// The shim on the meta key. Early, so the terms answer before any
		// filter that would answer from a copy of the row.
		add_filter( 'get_post_metadata', array( static::class, 'shim_get' ), 5, 5 );
		add_filter( 'update_post_metadata', array( static::class, 'shim_update' ), 5, 5 );
		add_filter( 'add_post_metadata', array( static::class, 'shim_add' ), 5, 5 );
		add_filter( 'delete_post_metadata', array( static::class, 'shim_delete' ), 5, 5 );

		static::register_store_hooks();
	}

	/**
	 * Hooks only one store needs.
	 */
	protected static function register_store_hooks(): void {
	}

	/**
	 * Register the private taxonomy, attached to no post type (D-8b).
	 *
	 * The functions wp_set_object_terms(), WP_Tax_Query and the visibility SQL do not depend
	 * on the attachment. Leaving it out keeps the terms out of every path that
	 * walks a post type's taxonomies (get_object_taxonomies()); the stores
	 * prime the cache and clean up on deletion themselves. object_types() still
	 * decides which posts a store writes.
	 */
	public static function register_taxonomy_type(): void {
		register_taxonomy(
			static::TAXONOMY,
			array(),
			array(
				'labels'                => static::labels(),
				'public'                => false,
				'publicly_queryable'    => false,
				'show_ui'               => false,
				'show_in_menu'          => false,
				'show_in_nav_menus'     => false,
				'show_tagcloud'         => false,
				'show_in_quick_edit'    => false,
				'show_admin_column'     => false,
				// In REST the term IDs would show on wp/v2 documents in the view
				// context, exposing governance data to readers, and core's term
				// assignment would 403 every save against do_not_allow.
				'show_in_rest'          => false,
				'meta_box_cb'           => false,
				'hierarchical'          => false,
				'query_var'             => false,
				'rewrite'               => false,
				'update_count_callback' => '_update_generic_term_count',
				'capabilities'          => array(
					'manage_terms' => 'do_not_allow',
					'edit_terms'   => 'do_not_allow',
					'delete_terms' => 'do_not_allow',
					'assign_terms' => 'do_not_allow',
				),
			)
		);
	}

	/**
	 * Whether the store applies to a post.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function applies_to( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}
		$type = get_post_type( $post_id );

		return is_string( $type ) && in_array( $type, static::object_types(), true );
	}

	/**
	 * The stored state of a post's list.
	 *
	 * `roles` when role terms are present (a sentinel beside them is ignored:
	 * the restriction wins), `any` when only the sentinel is, `missing` when
	 * there is no term, the lookup failed, or the taxonomy is not registered.
	 *
	 * A site filter (filter_roles()) may narrow the list, never widen it: of a
	 * stored role list only the stored roles it returns are kept, so a role it
	 * adds is ignored. An empty answer is `any` only for a post stored as `any`.
	 * A stored list the filter empties is `missing` (hidden), because "no role
	 * left" is not "unrestricted"; a filter that adds roles to an `any` post
	 * gives `roles`, which restricts it.
	 *
	 * @param int $post_id Post ID.
	 * @return array{state: string, roles: string[]}
	 */
	public static function read( int $post_id ): array {
		$stored  = static::stored_state( $post_id );
		$missing = array(
			'state' => 'missing',
			'roles' => array(),
		);
		if ( 'missing' === $stored['state'] ) {
			return $stored;
		}

		$roles = static::filter_roles( $stored['roles'], $post_id );
		if ( null === $roles ) {
			return $missing;
		}
		if ( 'roles' === $stored['state'] ) {
			$roles = array_values( array_intersect( $roles, $stored['roles'] ) );
		}
		if ( array() === $roles ) {
			return 'any' === $stored['state'] ? $stored : $missing;
		}

		return array(
			'state' => 'roles',
			'roles' => $roles,
		);
	}

	/**
	 * The terms' state as stored, before any site filter (see read()).
	 *
	 * @param int $post_id Post ID.
	 * @return array{state: string, roles: string[]}
	 */
	protected static function stored_state( int $post_id ): array {
		$missing = array(
			'state' => 'missing',
			'roles' => array(),
		);
		$slugs   = static::stored_slugs( $post_id );
		if ( null === $slugs ) {
			return $missing;
		}

		$roles = '' === static::SENTINEL ? $slugs : array_values( array_diff( $slugs, array( static::SENTINEL ) ) );
		if ( array() === $roles && ( '' === static::SENTINEL || ! in_array( static::SENTINEL, $slugs, true ) ) ) {
			return $missing;
		}

		return array(
			'state' => array() === $roles ? 'any' : 'roles',
			'roles' => $roles,
		);
	}

	/**
	 * A post's list as the terms hold it, unfiltered.
	 *
	 * @param int $post_id Post ID.
	 * @return array{state: string, roles: string[]}
	 */
	public static function state( int $post_id ): array {
		return static::stored_state( $post_id );
	}

	/**
	 * The list an editor is shown and saves back (the classic box, the REST
	 * field): state()'s roles, unfiltered. A post in missing state shows the
	 * shadow row, the last list asked for, so that reading it as "no role" and
	 * saving it back can never open it.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	public static function editable( int $post_id ): array {
		$state = static::state( $post_id );
		if ( 'missing' !== $state['state'] ) {
			return $state['roles'];
		}

		return static::listed( static::raw_row( $post_id ) );
	}

	/**
	 * Reduce a value to a list of role entries: keys dropped, empty and
	 * non-string entries dropped (the gate ignores them), de-duplicated.
	 * Entries are not checked against wp_roles(): a deleted role stays listed,
	 * and so restricted.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	public static function listed( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		$list = array();
		foreach ( $value as $entry ) {
			if ( is_string( $entry ) && ! empty( $entry ) ) {
				$list[] = $entry;
			}
		}

		return array_values( array_unique( $list ) );
	}

	/**
	 * A list for the key's registered sanitize callback to keep during a store
	 * write: listed(), each entry reduced to a role key. Entries are still not
	 * checked against wp_roles(), so a deleted role stays listed; only what
	 * cannot be part of a role key goes, as Audience::sanitize_role_list() does.
	 *
	 * @param mixed $value Raw value.
	 * @return string[]
	 */
	public static function sanitized_listed( $value ): array {
		return array_values( array_unique( array_filter( array_map( 'sanitize_key', static::listed( $value ) ) ) ) );
	}

	/**
	 * The post's meta row value, read past the shim (null: no row).
	 *
	 * @param int $post_id Post ID.
	 * @return mixed
	 */
	protected static function raw_row( int $post_id ) {
		$key = static::META_KEY;

		return self::raw(
			static function () use ( $post_id, $key ) {
				return metadata_exists( 'post', $post_id, $key ) ? get_post_meta( $post_id, $key, true ) : null;
			}
		);
	}

	/**
	 * Let a site adjust a stored list as it is read. The base stores none.
	 *
	 * Missing state is never offered to it: no list is stored, so there is
	 * nothing to adjust, and it stays hidden.
	 *
	 * @param string[] $roles   Stored role keys (empty: the sentinel).
	 * @param int      $post_id Post ID.
	 * @return string[]|null The list to use, or null for missing state.
	 */
	protected static function filter_roles( array $roles, int $post_id ): ?array {
		unset( $post_id );

		return $roles;
	}

	/**
	 * The role keys a post's list holds, as readers see them: the terms,
	 * through read(), so a site filter applies.
	 *
	 * An empty list does not say whether the post is unrestricted or has no
	 * state at all; a caller that gates on it must use read(), and one that
	 * copies or edits the list must use state() or editable().
	 *
	 * @param int $post_id Post ID.
	 * @return string[]
	 */
	public static function get( int $post_id ): array {
		return static::read( $post_id )['roles'];
	}

	/**
	 * Whether a store write (save(), copy_state()) of this key is in progress, so
	 * the key's registered sanitize callback keeps the list as the store was
	 * given it instead of dropping roles that are not registered.
	 */
	public static function writing_verbatim(): bool {
		return isset( self::$verbatim[ static::META_KEY ] );
	}

	/**
	 * Replace a post's list: the terms, then the shadow row.
	 *
	 * The entries are kept as given (listed()), roles that are not registered
	 * included, so a list naming only a deleted role stays restricted. The
	 * caller validates input (Audience::sanitize_role_list(), plus the roles
	 * the post already lists) and authorises the change (user_can_set());
	 * like update_post_meta(), this checks no capability.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $roles   Role keys.
	 * @return true|\WP_Error
	 */
	public static function save( int $post_id, $roles ) {
		if ( ! static::applies_to( $post_id ) ) {
			return new \WP_Error( 'dpma_role_terms_object', __( 'Role terms cannot be stored on this post.', 'dantian-policy-management' ) );
		}
		$list = static::listed( $roles );

		return static::with_verbatim(
			static function () use ( $post_id, $list ) {
				return static::write_through( $post_id, $list )
					? true
					: new \WP_Error( 'dpma_role_terms_refused', __( 'The role list could not be stored.', 'dantian-policy-management' ) );
			}
		);
	}

	/**
	 * Copy one post's list onto another, state included: a restricted list
	 * (roles that are not registered included), the unrestricted state, or
	 * missing state. Missing state stays missing (hidden) on
	 * the copy, which keeps the source's shadow row; it never becomes an empty
	 * list, which would read as unrestricted.
	 *
	 * Checks no capability.
	 *
	 * @param int $from_id Post the list is read from.
	 * @param int $to_id   Post the list is written to.
	 * @return true|\WP_Error
	 */
	public static function copy_state( int $from_id, int $to_id ) {
		$state = static::state( $from_id );
		if ( 'missing' !== $state['state'] ) {
			return static::save( $to_id, $state['roles'] );
		}

		return static::write_missing( $to_id, static::raw_row( $from_id ) );
	}

	/**
	 * Put a post into missing state (hidden): no term, and no shadow row.
	 *
	 * The named way to write the state, for a caller that must fail closed
	 * (a FAQ with no source document, a mirror that could not be written).
	 * save( $id, array() ) is not it: an empty list is the unrestricted state.
	 *
	 * Checks no capability.
	 *
	 * @param int $post_id Post ID.
	 * @return true|\WP_Error
	 */
	public static function clear_to_missing( int $post_id ) {
		return static::write_missing( $post_id, null );
	}

	/**
	 * Store missing state on a post: drop its terms and set the shadow row to
	 * the one given (null: no row).
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $shadow  The shadow row's value, or null for none.
	 * @return true|\WP_Error
	 */
	protected static function write_missing( int $post_id, $shadow ) {
		if ( ! static::applies_to( $post_id ) ) {
			return new \WP_Error( 'dpma_role_terms_object', __( 'Role terms cannot be stored on this post.', 'dantian-policy-management' ) );
		}
		if ( ! taxonomy_exists( static::TAXONOMY ) ) {
			return new \WP_Error( 'dpma_role_terms_unregistered', __( 'The role taxonomy is not registered yet.', 'dantian-policy-management' ) );
		}

		wp_delete_object_term_relationships( $post_id, static::TAXONOMY );
		static::with_verbatim(
			static function () use ( $post_id, $shadow ) {
				return self::raw(
					static function () use ( $post_id, $shadow ) {
						return null === $shadow
							? delete_post_meta( $post_id, static::META_KEY )
							: update_post_meta( $post_id, static::META_KEY, wp_slash( static::listed( $shadow ) ) );
					}
				);
			}
		);

		return true;
	}

	/**
	 * Run a store write with the key's sanitize callback keeping the list as
	 * given (writing_verbatim()).
	 *
	 * @param callable $callback Callback.
	 * @return mixed What the callback returns.
	 */
	protected static function with_verbatim( callable $callback ) {
		$key    = static::META_KEY;
		$nested = isset( self::$verbatim[ $key ] );
		self::$verbatim[ $key ] = true;
		try {
			return $callback();
		} finally {
			if ( ! $nested ) {
				unset( self::$verbatim[ $key ] );
			}
		}
	}

	/**
	 * WordPress Importer (`import_post_meta`): the list in a WXR file is
	 * stored again through save() once the importer has added it.
	 *
	 * The taxonomies are attached to no post type (D-8b), so an export carries
	 * no terms for them; the list travels as the key's meta row (the shadow,
	 * which every store write keeps current). The importer adds it with
	 * add_post_meta(), whose registered sanitizer drops roles this site does
	 * not have, so a document restricted to such a role would arrive open.
	 * save() stores the imported list as it is, so it arrives restricted.
	 *
	 * @param int    $post_id Imported post ID.
	 * @param string $key     Meta key.
	 * @param mixed  $value   The value the importer read (unserialized, unslashed).
	 */
	public static function import_post_meta( $post_id, $key = '', $value = null ): void {
		if ( static::META_KEY !== $key || ! static::applies_to( (int) $post_id ) ) {
			return;
		}
		static::save( (int) $post_id, $value );
	}

	/**
	 * Replace a post's list.
	 *
	 * Checks no capability, like update_post_meta(): the caller authorises the
	 * change (user_can_set()). Entries are kept, not validated against
	 * wp_roles(), so a list naming a role that does not exist stays restricted.
	 * An empty list stores the sentinel where the store has one.
	 *
	 * Fails closed. A list whose entries cannot be stored as role terms (not a
	 * sanitize_key()-clean string, or the sentinel slug itself) is refused when
	 * nothing storable is left, because dropping the entries would turn a
	 * restricted list into an unrestricted one. On a refused or failed write
	 * the audience store clears the post's terms (missing state, hidden).
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $roles   Role keys.
	 * @return true|\WP_Error
	 */
	public static function set( int $post_id, $roles ) {
		if ( ! static::applies_to( $post_id ) ) {
			return new \WP_Error( 'dpma_role_terms_object', __( 'Role terms cannot be stored on this post.', 'dantian-policy-management' ) );
		}
		if ( ! taxonomy_exists( static::TAXONOMY ) ) {
			return new \WP_Error( 'dpma_role_terms_unregistered', __( 'The role taxonomy is not registered yet.', 'dantian-policy-management' ) );
		}

		$slugs = static::normalise( is_array( $roles ) ? $roles : array() );
		if ( null === $slugs ) {
			return static::refuse( $post_id, new \WP_Error( 'dpma_role_terms_unrepresentable', __( 'The role list holds no role that can be stored.', 'dantian-policy-management' ) ) );
		}
		if ( array() === $slugs && '' !== static::SENTINEL ) {
			$slugs = array( static::SENTINEL );
		}

		$current = static::stored_slugs( $post_id );
		if ( null !== $current ) {
			$wanted = $slugs;
			sort( $wanted );
			sort( $current );
			if ( $wanted === $current ) {
				return true;
			}
		}

		$term_ids = array();
		foreach ( $slugs as $slug ) {
			$term_id = static::ensure_term( $slug );
			if ( is_wp_error( $term_id ) ) {
				return static::refuse( $post_id, $term_id );
			}
			$term_ids[] = $term_id;
		}

		$result = wp_set_object_terms( $post_id, $term_ids, static::TAXONOMY, false );
		if ( is_wp_error( $result ) ) {
			return static::refuse( $post_id, $result );
		}

		return true;
	}

	/**
	 * Whether a user may change a post's list: the meta key's own check.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User ID.
	 */
	public static function user_can_set( int $post_id, int $user_id ): bool {
		return user_can( $user_id, 'edit_post_meta', $post_id, static::META_KEY );
	}

	/**
	 * Fill the relationship cache for many posts with one query.
	 *
	 * The same cache shape as core's update_object_term_cache(), limited to
	 * this taxonomy: a list of term IDs per post, an empty list for a post with
	 * none. A post already cached is not read again.
	 *
	 * @param int[] $post_ids Post IDs.
	 */
	public static function prime( array $post_ids ): void {
		$post_ids = array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
		if ( array() === $post_ids || ! taxonomy_exists( static::TAXONOMY ) ) {
			return;
		}

		$group   = static::TAXONOMY . '_relationships';
		$missing = array();
		foreach ( wp_cache_get_multiple( $post_ids, $group ) as $id => $cached ) {
			if ( false === $cached ) {
				$missing[] = (int) $id;
			}
		}
		if ( array() === $missing ) {
			return;
		}

		$terms = wp_get_object_terms(
			$missing,
			static::TAXONOMY,
			array(
				'fields'                 => 'all_with_object_id',
				'orderby'                => 'none',
				'update_term_meta_cache' => false,
			)
		);
		if ( is_wp_error( $terms ) ) {
			return;
		}

		// all_with_object_id adds object_id to each term, which WP_Term does not
		// declare; pluck both fields by row.
		$by_post    = array_fill_keys( $missing, array() );
		$object_ids = wp_list_pluck( $terms, 'object_id' );
		$term_ids   = wp_list_pluck( $terms, 'term_id' );
		foreach ( $object_ids as $row => $object_id ) {
			if ( isset( $by_post[ (int) $object_id ], $term_ids[ $row ] ) ) {
				$by_post[ (int) $object_id ][] = (int) $term_ids[ $row ];
			}
		}
		foreach ( $by_post as $id => $post_term_ids ) {
			wp_cache_add( $id, $post_term_ids, $group );
		}
	}

	/**
	 * The term_taxonomy_ids of the given slugs, memoised for the request.
	 *
	 * A slug with no term is left out, so an empty result means none exists.
	 * Only an exact role key is looked up: an entry sanitize_key() would change
	 * (a role keyed `Editor`) is dropped rather than rewritten, because the
	 * rewritten key (`editor`) is another role's term. The view predicate
	 * compares the keys exactly, and the SQL must match it.
	 *
	 * @param string[] $slugs Term slugs.
	 * @return int[]
	 */
	public static function tt_ids_for( array $slugs ): array {
		$slugs = array_values(
			array_unique(
				array_filter(
					$slugs,
					static function ( $slug ): bool {
						return is_string( $slug ) && '' !== $slug && sanitize_key( $slug ) === $slug;
					}
				)
			)
		);
		if ( array() === $slugs ) {
			return array();
		}
		sort( $slugs );
		$key = implode( ',', $slugs );
		if ( isset( self::$tt_memo[ static::TAXONOMY ][ $key ] ) ) {
			return self::$tt_memo[ static::TAXONOMY ][ $key ];
		}

		$ids = get_terms(
			array(
				'taxonomy'               => static::TAXONOMY,
				'slug'                   => $slugs,
				'fields'                 => 'tt_ids',
				'hide_empty'             => false,
				'update_term_meta_cache' => false,
			)
		);
		if ( ! is_array( $ids ) ) {
			return array();
		}

		self::$tt_memo[ static::TAXONOMY ][ $key ] = array_values( array_map( 'intval', $ids ) );

		return self::$tt_memo[ static::TAXONOMY ][ $key ];
	}

	/**
	 * Drop the term lookup memos (term_taxonomy_ids and slug => term_id) when a
	 * term is created, edited or deleted.
	 */
	public static function forget_tt_ids(): void {
		unset( self::$tt_memo[ static::TAXONOMY ] );
	}

	/**
	 * `the_posts` — queue the store's posts a query returned, so the first
	 * read of any one of them loads all their terms in one query (core's
	 * metadata lazy-loader pattern). The taxonomy is attached to no post type
	 * (D-8b), so WP_Query primes nothing for it, and a loop that reads the
	 * list of each post it lists (the documents list table, an outstanding-
	 * acknowledgements loop) would cost a query per post. Nothing is loaded
	 * unless a list is read.
	 *
	 * @param mixed $posts Posts the query returned.
	 * @return mixed The posts, unchanged.
	 */
	public static function queue_lazy_prime( $posts ) {
		if ( ! is_array( $posts ) || array() === $posts ) {
			return $posts;
		}
		$types = static::object_types();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && in_array( $post->post_type, $types, true ) ) {
				self::$lazy[ static::TAXONOMY ][ (int) $post->ID ] = true;
			}
		}

		return $posts;
	}

	/**
	 * The posts to load with a post's terms: the post, plus every post queued
	 * by queue_lazy_prime() when it is one of them. The queue is emptied.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	protected static function lazy_batch( int $post_id ): array {
		$queued = self::$lazy[ static::TAXONOMY ] ?? array();
		if ( ! isset( $queued[ $post_id ] ) ) {
			return array( $post_id );
		}
		unset( self::$lazy[ static::TAXONOMY ] );

		return array_keys( $queued );
	}

	/**
	 * Forget the lazy-load queue: post IDs belong to one site.
	 */
	public static function forget_lazy(): void {
		unset( self::$lazy[ static::TAXONOMY ] );
	}

	/**
	 * A tax_query clause matching posts whose list holds a role.
	 *
	 * @param string $role Role key.
	 * @return array<string, mixed>
	 */
	public static function role_clause( string $role ): array {
		return array(
			'taxonomy'         => static::TAXONOMY,
			'field'            => 'slug',
			'terms'            => array( sanitize_key( $role ) ),
			'include_children' => false,
		);
	}

	/**
	 * Set a post's terms from its meta row, read the way the gate reads it:
	 * no row or a non-array value is an empty list.
	 *
	 * The row is read raw: the shim would answer from the very terms being set (an empty list for missing state, which would store the
	 * unrestricted sentinel over a refused write).
	 *
	 * @param int $post_id Post ID.
	 * @return true|\WP_Error
	 */
	public static function sync_from_meta( int $post_id ) {
		$key   = static::META_KEY;
		$value = self::raw(
			static function () use ( $post_id, $key ) {
				return metadata_exists( 'post', $post_id, $key ) ? get_post_meta( $post_id, $key, true ) : array();
			}
		);

		return static::set( $post_id, is_array( $value ) ? $value : array() );
	}

	/**
	 * Run a callback with the shim standing aside, so the meta API
	 * reads and writes the real row.
	 *
	 * @param callable $callback Callback.
	 * @return mixed What the callback returns.
	 */
	public static function raw( callable $callback ) {
		$was          = self::$bypass;
		self::$bypass = true;
		try {
			return $callback();
		} finally {
			self::$bypass = $was;
		}
	}

	/**
	 * Delete a post's relationships in this taxonomy once the post is deleted.
	 *
	 * Core's wp_delete_post() deletes only the relationships of the taxonomies
	 * attached to the post type, and these are attached to none (D-8b).
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    The deleted post.
	 */
	public static function delete_post_relationships( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || ! taxonomy_exists( static::TAXONOMY ) ) {
			return;
		}
		$type = $post instanceof \WP_Post ? $post->post_type : get_post_type( $post_id );
		if ( ! is_string( $type ) || ! in_array( $type, static::object_types(), true ) ) {
			return;
		}
		wp_delete_object_term_relationships( $post_id, static::TAXONOMY );
	}

	/**
	 * Whether the shim answers for a meta call.
	 *
	 * @param mixed $object_id Post ID.
	 * @param mixed $meta_key  Meta key.
	 */
	protected static function shims( $object_id, $meta_key ): bool {
		return static::META_KEY === $meta_key
			&& ! self::$bypass
			&& static::applies_to( (int) $object_id );
	}

	/**
	 * A read of the meta key answers from the terms.
	 *
	 * Missing state is left to the row (the shim returns null): the row holds
	 * the last list asked for, which a reader that copies it (the FAQ mirror)
	 * then copies restricted, where an empty answer would read as unrestricted.
	 *
	 * @param mixed  $check     Answer so far.
	 * @param int    $object_id Post ID.
	 * @param string $meta_key  Meta key.
	 * @param bool   $single    Single value wanted.
	 * @param string $meta_type Meta type.
	 * @return mixed
	 */
	public static function shim_get( $check, $object_id = 0, $meta_key = '', $single = false, $meta_type = 'post' ) {
		unset( $single, $meta_type );
		if ( null !== $check || ! static::shims( $object_id, $meta_key ) ) {
			return $check;
		}
		$read = static::read( (int) $object_id );
		if ( 'missing' === $read['state'] ) {
			return $check;
		}

		// One value, the list: core unwraps it for a single read.
		return array( $read['roles'] );
	}

	/**
	 * An update of the meta key writes the terms, then the shadow row.
	 *
	 * @param mixed  $check      Answer so far.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Value (already sanitized by core).
	 * @param mixed  $prev_value Only update when the current value is this.
	 * @return mixed
	 */
	public static function shim_update( $check, $object_id = 0, $meta_key = '', $meta_value = '', $prev_value = '' ) {
		if ( null !== $check || ! static::shims( $object_id, $meta_key ) ) {
			return $check;
		}
		if ( ! static::current_is( (int) $object_id, $prev_value ) ) {
			return false;
		}

		return static::write_through( (int) $object_id, $meta_value );
	}

	/**
	 * An add of the meta key is a write of the one list.
	 *
	 * @param mixed  $check      Answer so far.
	 * @param int    $object_id  Post ID.
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Value (already sanitized by core).
	 * @param bool   $unique     Refuse when the post already has the key.
	 * @return mixed
	 */
	public static function shim_add( $check, $object_id = 0, $meta_key = '', $meta_value = '', $unique = false ) {
		if ( null !== $check || ! static::shims( $object_id, $meta_key ) ) {
			return $check;
		}
		$object_id = (int) $object_id;
		$key       = static::META_KEY;
		if ( $unique && self::raw( static fn(): bool => metadata_exists( 'post', $object_id, $key ) ) ) {
			return false;
		}

		return static::write_through( $object_id, $meta_value );
	}

	/**
	 * A delete of the meta key empties the list (as no row did), and a
	 * delete of the key from every post is refused.
	 *
	 * @param mixed  $check      Answer so far.
	 * @param int    $object_id  Post ID (0 with delete_all).
	 * @param string $meta_key   Meta key.
	 * @param mixed  $meta_value Only delete when the current value is this.
	 * @param bool   $delete_all Delete the key from every object.
	 * @return mixed
	 */
	public static function shim_delete( $check, $object_id = 0, $meta_key = '', $meta_value = '', $delete_all = false ) {
		if ( null !== $check || static::META_KEY !== $meta_key || self::$bypass ) {
			return $check;
		}
		if ( $delete_all ) {
			_doing_it_wrong(
				__METHOD__,
				esc_html__( 'The role list is stored as terms; it cannot be deleted from every post at once through the meta API.', 'dantian-policy-management' ),
				'1.0.0'
			);

			return false;
		}
		if ( ! static::shims( $object_id, $meta_key ) ) {
			return $check;
		}
		$object_id = (int) $object_id;
		if ( ! static::current_is( $object_id, $meta_value ) ) {
			return false;
		}
		if ( ! taxonomy_exists( static::TAXONOMY ) ) {
			return false;
		}

		$result = static::set( $object_id, array() );
		self::raw( static fn() => delete_post_meta( $object_id, static::META_KEY ) );

		return true === $result;
	}

	/**
	 * Whether the key's current value is the one a conditional write names.
	 * No condition (core's '' default) always matches.
	 *
	 * @param int   $post_id  Post ID.
	 * @param mixed $expected Value named by the caller.
	 */
	protected static function current_is( int $post_id, $expected ): bool {
		if ( '' === $expected || null === $expected || false === $expected ) {
			return true;
		}

		return maybe_serialize( get_post_meta( $post_id, static::META_KEY, true ) ) === maybe_serialize( $expected );
	}

	/**
	 * The write: the terms, then the shadow row.
	 *
	 * The shadow always holds the list asked for, so older code (after a
	 * downgrade) and the FAQ mirror read what was meant even when the terms
	 * refused it; a refused audience leaves the terms in missing state
	 * (hidden), so both read as restricted. With the taxonomy not registered
	 * nothing is written at all: the terms could neither be set nor cleared.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $value   Sanitized value.
	 * @return bool Whether the terms hold the list.
	 */
	protected static function write_through( int $post_id, $value ): bool {
		if ( ! taxonomy_exists( static::TAXONOMY ) ) {
			return false;
		}
		$result = static::set( $post_id, is_array( $value ) ? $value : array() );
		self::raw( static fn() => update_post_meta( $post_id, static::META_KEY, wp_slash( $value ) ) );

		return true === $result;
	}

	/**
	 * The slugs of a post's terms, or null when they cannot be read.
	 *
	 * @param int $post_id Post ID.
	 * @return string[]|null
	 */
	protected static function stored_slugs( int $post_id ): ?array {
		$terms = static::stored_terms( $post_id );
		if ( null === $terms ) {
			return null;
		}

		return array_values( array_unique( wp_list_pluck( $terms, 'slug' ) ) );
	}

	/**
	 * A post's terms in this taxonomy, or null when they cannot be read.
	 *
	 * @param int $post_id Post ID.
	 * @return \WP_Term[]|null
	 */
	protected static function stored_terms( int $post_id ): ?array {
		if ( $post_id <= 0 || ! taxonomy_exists( static::TAXONOMY ) ) {
			return null;
		}
		static::prime( static::lazy_batch( $post_id ) );
		$terms = get_object_term_cache( $post_id, static::TAXONOMY );
		if ( false === $terms ) {
			$terms = wp_get_object_terms( $post_id, static::TAXONOMY );
		}
		if ( ! is_array( $terms ) ) {
			return null;
		}

		return array_values(
			array_filter(
				$terms,
				static function ( $term ): bool {
					return $term instanceof \WP_Term;
				}
			)
		);
	}

	/**
	 * Reduce a raw list to storable role slugs.
	 *
	 * Empty entries are no restriction (the gate drops them too). An entry
	 * that cannot be a role term is dropped, and if that leaves nothing the
	 * list is refused (null): storing it as unrestricted would widen it.
	 *
	 * @param array<mixed> $raw Raw list.
	 * @return string[]|null
	 */
	protected static function normalise( array $raw ): ?array {
		$slugs           = array();
		$unrepresentable = false;
		foreach ( $raw as $entry ) {
			if ( empty( $entry ) ) {
				continue;
			}
			if ( is_string( $entry ) && sanitize_key( $entry ) === $entry && ( '' === static::SENTINEL || static::SENTINEL !== $entry ) ) {
				$slugs[] = $entry;
				continue;
			}
			$unrepresentable = true;
		}
		$slugs = array_values( array_unique( $slugs ) );

		return ( $unrepresentable && array() === $slugs ) ? null : $slugs;
	}

	/**
	 * The term ID for a slug, creating the term on first use.
	 *
	 * A concurrent request may create it between the lookup and the insert;
	 * core then answers `term_exists` with the existing term's ID, or removes
	 * its own duplicate and returns the older one.
	 *
	 * @param string $slug Term slug (a role key or the sentinel).
	 * @return int|\WP_Error
	 */
	protected static function ensure_term( string $slug ) {
		// The role set is small and stable, but core's terms cache is invalidated by
		// every term-relationship write, so each changing write (and each post of a
		// migration batch) would look every slug up again. Answered from the request
		// memo, which forget_tt_ids() drops on any term create, edit or delete.
		if ( isset( self::$tt_memo[ static::TAXONOMY ][ self::TERM_ID_KEY ][ $slug ] ) ) {
			return self::$tt_memo[ static::TAXONOMY ][ self::TERM_ID_KEY ][ $slug ];
		}

		$term = get_term_by( 'slug', $slug, static::TAXONOMY );
		if ( $term instanceof \WP_Term ) {
			self::$tt_memo[ static::TAXONOMY ][ self::TERM_ID_KEY ][ $slug ] = (int) $term->term_id;
			return (int) $term->term_id;
		}

		$inserted = wp_insert_term( $slug, static::TAXONOMY, array( 'slug' => $slug ) );
		if ( is_wp_error( $inserted ) ) {
			if ( 'term_exists' !== $inserted->get_error_code() ) {
				return $inserted;
			}
			$term_id = (int) $inserted->get_error_data( 'term_exists' );
		} else {
			$term_id = (int) $inserted['term_id'];
		}

		// A sanitize_title filter could store the term under another slug, and
		// a term found by name could carry one: only an exact slug is the role.
		$term = $term_id > 0 ? get_term( $term_id, static::TAXONOMY ) : null;
		if ( ! $term instanceof \WP_Term || $term->slug !== $slug ) {
			return new \WP_Error( 'dpma_role_terms_slug', __( 'The role term could not be stored under its role key.', 'dantian-policy-management' ) );
		}
		static::forget_tt_ids();
		// After the forget: the insert moved the taxonomy's memo, this term is the one
		// answer known to be current.
		self::$tt_memo[ static::TAXONOMY ][ self::TERM_ID_KEY ][ $slug ] = $term_id;

		return $term_id;
	}

	/**
	 * Report a refused or failed write, clearing the post's terms first where
	 * the store fails closed that way.
	 *
	 * @param int       $post_id Post ID.
	 * @param \WP_Error $error   Why.
	 */
	protected static function refuse( int $post_id, \WP_Error $error ): \WP_Error {
		if ( static::clears_on_failure() ) {
			wp_delete_object_term_relationships( $post_id, static::TAXONOMY );
		}

		return $error;
	}
}

/**
 * Who may view a document or FAQ.
 */
final class Audience_Store extends Role_Terms {

	public const TAXONOMY = 'dpma_audience_role';

	public const META_KEY = 'dpma_audience';

	public const SENTINEL = 'dpma-any-signed-in';

	/**
	 * Documents and FAQs.
	 *
	 * @return string[]
	 */
	public static function object_types(): array {
		return array_values(
			array_unique(
				array(
					Content_Keys::document(),
					Content_Keys::faq(),
				)
			)
		);
	}

	/**
	 * Labels.
	 *
	 * @return array<string, string>
	 */
	protected static function labels(): array {
		return array(
			'name'          => __( 'Audience roles', 'dantian-policy-management' ),
			'singular_name' => __( 'Audience role', 'dantian-policy-management' ),
		);
	}

	/**
	 * A failed audience write leaves the post hidden, never wider.
	 */
	protected static function clears_on_failure(): bool {
		return true;
	}

	/**
	 * The `dpma_audience_roles` filter: the replacement, once the terms are the
	 * record, for a get_post_metadata filter on `dpma_audience` (which the
	 * gate honoured while it read the meta, S1-02).
	 *
	 * It is applied where the predicate reads the list (user_can_view()), not
	 * in the listing SQL, which reads the stored terms; a site that narrows
	 * the list here sees it narrowed on every single view and every backstop
	 * check, as with the meta filter before. A value that is not an array is
	 * missing state (hidden), and so is a stored role list the filter empties
	 * (read() fails closed: emptying a restriction never makes it
	 * unrestricted). An empty answer stays unrestricted only for a post stored
	 * with no Target Audience roles.
	 *
	 * @param string[] $roles   Stored role keys (empty: no Target Audience roles — see
	 *                          Visibility::empty_audience_admits()).
	 * @param int      $post_id Post ID.
	 * @return string[]|null
	 */
	protected static function filter_roles( array $roles, int $post_id ): ?array {
		/**
		 * Filter the roles that may view a document or FAQ, as read from its
		 * stored audience. An empty list means no Target Audience roles:
		 * every signed-in user on Internal Use or unclassified content, editors
		 * only on Restricted or Confidential content.
		 *
		 * The filter narrows; it cannot widen. A role it adds to a document
		 * stored with roles is ignored. Returning an empty list (or only
		 * empty / non-string entries, or no stored role) for such a document
		 * hides it rather than opening it to everyone. Returning roles for a
		 * document stored with none restricts it to them. A value that is not
		 * an array hides the document.
		 *
		 * @since 1.0.0
		 *
		 * @param string[] $roles   Role keys.
		 * @param int      $post_id Post ID.
		 */
		$filtered = apply_filters( 'dpma_audience_roles', $roles, $post_id );
		if ( ! is_array( $filtered ) ) {
			return null;
		}

		return array_values(
			array_unique(
				array_filter(
					$filtered,
					static function ( $role ): bool {
						return is_string( $role ) && '' !== $role;
					}
				)
			)
		);
	}

	/**
	 * The sentinel-XOR-roles invariant and the new-post state; the lazy-load
	 * queue (filled by Visibility::prime_audience_terms_for_posts()) is dropped
	 * on a blog switch, as post IDs belong to one site.
	 */
	protected static function register_store_hooks(): void {
		add_action( 'set_object_terms', array( self::class, 'enforce_invariant' ), 10, 4 );
		add_action( 'wp_after_insert_post', array( self::class, 'ensure_state' ), 10, 2 );
		add_action( 'switch_blog', array( self::class, 'forget_lazy' ) );
	}

	/**
	 * A post holds the sentinel alone or roles alone. When a write leaves both
	 * (a raw wp_set_object_terms() append), the restriction wins.
	 *
	 * @param int    $object_id Object ID.
	 * @param array  $terms     Terms passed in.
	 * @param array  $tt_ids    Term taxonomy IDs set.
	 * @param string $taxonomy  Taxonomy.
	 */
	public static function enforce_invariant( $object_id, $terms, $tt_ids, $taxonomy ): void {
		unset( $terms, $tt_ids );
		if ( self::TAXONOMY !== $taxonomy ) {
			return;
		}
		$stored = self::stored_terms( (int) $object_id );
		if ( null === $stored ) {
			return;
		}
		$sentinel = array();
		$roles    = 0;
		foreach ( $stored as $term ) {
			if ( self::SENTINEL === $term->slug ) {
				$sentinel[] = (int) $term->term_id;
			} else {
				++$roles;
			}
		}
		if ( $roles > 0 && array() !== $sentinel ) {
			wp_remove_object_terms( (int) $object_id, $sentinel, self::TAXONOMY );
		}
	}

	/**
	 * A document or FAQ saved with no audience term gets its state from the
	 * meta row (no row: the sentinel), so a third-party wp_insert_post() gets
	 * "no Target Audience roles", read by the confidentiality level
	 * (Visibility::empty_audience_admits()), not missing state.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public static function ensure_state( $post_id, $post ): void {
		$post_id = (int) $post_id;
		if ( ! $post instanceof \WP_Post || 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( ! self::applies_to( $post_id ) || 'missing' !== self::read( $post_id )['state'] ) {
			return;
		}
		self::sync_from_meta( $post_id );
	}
}

/**
 * Who must acknowledge a document.
 */
final class Ack_Role_Store extends Role_Terms {

	public const TAXONOMY = 'dpma_ack_role';

	public const META_KEY = 'dpma_ack_target_roles';

	/**
	 * Documents.
	 *
	 * @return string[]
	 */
	public static function object_types(): array {
		return array( Content_Keys::document() );
	}

	/**
	 * The lists of a query's documents load together on first read. (The
	 * audience is queued the same way for every query, by
	 * Visibility::prime_audience_terms_for_posts().)
	 */
	protected static function register_store_hooks(): void {
		add_filter( 'the_posts', array( self::class, 'queue_lazy_prime' ) );
		add_action( 'switch_blog', array( self::class, 'forget_lazy' ) );
	}

	/**
	 * Labels.
	 *
	 * @return array<string, string>
	 */
	protected static function labels(): array {
		return array(
			'name'          => __( 'Acknowledgement roles', 'dantian-policy-management' ),
			'singular_name' => __( 'Acknowledgement role', 'dantian-policy-management' ),
		);
	}

	/**
	 * The terms are the record, so a failed write clears them (no role
	 * targeted), as the list asked for (which names no storable role) targets
	 * nobody.
	 */
	protected static function clears_on_failure(): bool {
		return true;
	}
}
