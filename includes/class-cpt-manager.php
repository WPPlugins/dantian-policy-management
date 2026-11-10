<?php
/**
 * Custom Post Type Manager
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CPT_Manager
 *
 * Handles registration and configuration of custom post types and taxonomies.
 * Supports config-first integration with existing CPTs.
 *
 * The post type and taxonomy keys come from {@see Content_Keys}: each one is held
 * in an identity option and defaults to a `dpma_`-prefixed key (dpma_document,
 * dpma_faq, dpma_document_type, and so on). Public URLs do not follow the key,
 * because each registration writes its own `rewrite.slug` (document, faq,
 * document-type, and so on). The keys stay configurable per site, and a key
 * WordPress already knows is adopted instead of registered. That adoption is why
 * nothing may assume the plugin owns the type behind a configured key; see
 * {@see self::registered_by_plugin()}.
 */
class CPT_Manager {

	/**
	 * Capability type of the Document type when this plugin registers it.
	 *
	 * F-S15-01: with `'post'` here every holder of core's post primitives (an
	 * Author, a Contributor, any custom role with `edit_posts`) could create and
	 * publish governance documents, while the plugin's own authoring capability
	 * gated only the meta. With `map_meta_cap`, edit_post / delete_post /
	 * read_post on a document now resolve to `edit_dpma_documents`,
	 * `publish_dpma_documents` and the rest of {@see self::content_capabilities()}.
	 * The generated names are used as they are: overriding them through
	 * `capabilities` with a name that is also a meta capability is the
	 * map_meta_cap recursion trap. An adopted type keeps its owner's model.
	 *
	 * @var string[]
	 */
	public const DOCUMENT_CAPABILITY_TYPE = array( 'dpma_document', 'dpma_documents' );

	/**
	 * Capability type of the FAQ type when this plugin registers it (F-S15-01).
	 *
	 * @var string[]
	 */
	public const FAQ_CAPABILITY_TYPE = array( 'dpma_faq', 'dpma_faqs' );

	/**
	 * Singleton instance
	 *
	 * @var CPT_Manager|null
	 */
	private static ?CPT_Manager $instance = null;

	/**
	 * Internal escape hatch for the document_type term-creation blocker.
	 *
	 * The `block_document_type_creation` pre_insert_term filter prevents
	 * ad-hoc term creation outside Settings → Content Management → Manage Document Types. That same
	 * filter would also block a trusted internal insert, such as the
	 * Activator's default-types seeding (Policy / Procedure / Guide / Form,
	 * {@see Activator::seed_default_terms()}), because it runs without the
	 * admin POST context the filter looks for. Setting this flag to true
	 * tells the filter that an internal, trusted call is in progress and the
	 * insert should be allowed.
	 *
	 * Only set through while_allowing_document_type_creation(), whose
	 * try/finally closes the gate again.
	 *
	 * @var bool
	 */
	private static bool $allow_internal_term_creation = false;

	/**
	 * The post type and taxonomy objects this plugin registered itself in this process.
	 *
	 * Registration is config-first: a configured slug that WordPress already knows
	 * (core, the theme, another plugin) is adopted, not registered, so the option
	 * holding a slug does not prove the plugin owns that type. uninstall.php uses
	 * {@see self::registered_by_plugin()} to tell its own types from adopted ones
	 * before it deletes anything.
	 *
	 * The object register_post_type() / register_taxonomy() returned is kept, not
	 * a flag (F-S22-01): WordPress silently replaces the object when a later
	 * registrant (init priority 10, say) registers the same key, so ownership is
	 * the identity of the kept object with the live one, checked when asked.
	 *
	 * @var array{post_type: array<string,object>, taxonomy: array<string,object>}
	 */
	private static array $registered_here = array(
		'post_type' => array(),
		'taxonomy'  => array(),
	);

	/**
	 * Document CPT slug
	 *
	 * @var string
	 */
	private string $document_cpt;

	/**
	 * FAQ CPT slug
	 *
	 * @var string
	 */
	private string $faq_cpt;

	/**
	 * Get singleton instance
	 *
	 * @return CPT_Manager
	 */
	public static function instance(): CPT_Manager {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Whether the given post type or taxonomy is, right now, the one this plugin registered.
	 *
	 * False for a type WordPress, the theme or another plugin registered first, for
	 * a key another registrant took over after this plugin registered it (F-S22-01:
	 * WordPress replaces the object on re-registration, so the registry no longer
	 * holds the plugin's object), and for any type when this plugin has not run in
	 * the current process. Uninstall runs with the plugin deactivated, so a type
	 * that exists at that point belongs to someone else; the exception is a
	 * same-process deactivate-and-uninstall (WP-CLI), where this answers for the
	 * types the plugin itself registered.
	 *
	 * @param string $kind 'post_type' or 'taxonomy'.
	 * @param string $slug Registered key.
	 * @return bool
	 */
	public static function registered_by_plugin( string $kind, string $slug ): bool {
		$mine = self::$registered_here[ $kind ][ $slug ] ?? null;
		if ( ! is_object( $mine ) ) {
			return false;
		}

		$live = 'taxonomy' === $kind ? get_taxonomy( $slug ) : get_post_type_object( $slug );
		return $mine === $live;
	}

	/**
	 * Every primitive capability map_meta_cap can require for the plugin-owned
	 * Document and FAQ types.
	 *
	 * Activator grants these to Administrator and Editor; `create_posts` is
	 * `edit_{plural}` and `read` stays core's own, so neither is listed. Singular
	 * names (`edit_dpma_document`) are meta capabilities and are never granted. The
	 * list is declared in {@see Capability_Registry}, which uninstall reads without
	 * this class.
	 *
	 * @return string[]
	 */
	public static function content_capabilities(): array {
		return Capability_Registry::content();
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		$this->document_cpt = Content_Keys::document();
		$this->faq_cpt      = Content_Keys::faq();

		add_action( 'init', array( $this, 'register_post_types' ), 5 );
		add_action( 'init', array( $this, 'register_taxonomies' ), 5 );

		// Force disable comments on the document CPT (fixes external CPT registrations with
		// comments enabled) and on the FAQ CPT while this plugin is the one that registered it.
		add_filter( 'comments_open', array( $this, 'disable_document_comments' ), 20, 2 );
		add_filter( 'pings_open', array( $this, 'disable_document_comments' ), 20, 2 );
		add_action( 'init', array( $this, 'remove_comments_support' ), 100 );

		// Bulk-action notices ("3 posts updated") say what the rows are.
		add_filter( 'bulk_post_updated_messages', array( $this, 'bulk_updated_messages' ), 10, 2 );

		// PV-F-S23-01: core treats every published row in a show_in_rest type as public
		// authorship. Documents and FAQs are gated by the plugin's visibility model, not by
		// post_status, so they must not make their authors enumerable through /wp/v2/users.
		add_filter( 'rest_user_query', array( $this, 'restrict_rest_user_query' ) );
		add_filter( 'get_usernumposts', array( $this, 'restrict_rest_user_post_count' ), 10, 4 );
		// F-S20-02 / PV-F-S29-01: core's users sitemap counts the same published rows as
		// public authorship, so it lists document and FAQ authors too.
		add_filter( 'wp_sitemaps_users_query_args', array( $this, 'restrict_sitemap_user_query' ) );

		// Block term creation for document_type outside Settings page.
		add_filter( 'pre_insert_term', array( $this, 'block_document_type_creation' ), 10, 2 );
		// F-S20-05: and renaming or deleting one (term screen, quick edit, REST).
		add_filter( 'map_meta_cap', array( $this, 'restrict_document_type_term_changes' ), 10, 4 );
		// Hide "Add New" in Block Editor taxonomy panel.
		add_action( 'enqueue_block_editor_assets', array( $this, 'hide_document_type_add_new' ) );
		// FREE-L11 — the stylesheet of the block editor's content & quiz and
		// Version history modals, on its own callback (OOS-02).
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_modal_styles' ) );

		// F-DUALITY: document_category groups documents into category boxes inside
		// each [dpma_hub]/[dpma_kb] type tab. A published document with no
		// document_category term is listed under "No category" in its type's tab,
		// apart from related documents. Nudge the author on the edit screen — never
		// auto-assign a category, that is unsafe for a governance document.
		add_action( 'admin_notices', array( $this, 'maybe_show_missing_category_notice' ) );

		// OOS-05: WordPress replaces a post type or taxonomy without a word when a later
		// registrant takes the same key. Tell an administrator, where they will look.
		add_action( 'admin_notices', array( $this, 'maybe_show_overwritten_type_notice' ) );

		// Note: Document portal order field (menu_order) is rendered inside the
		// existing Document Settings meta box (trait-meta-fields-metaboxes.php)
		// and saved by save_document_settings() — no standalone meta box needed.
	}

	/**
	 * Post types whose published rows must not count as public authorship.
	 *
	 * @return string[]
	 */
	private function authorship_hidden_types(): array {
		return array( $this->document_cpt, $this->faq_cpt );
	}

	/**
	 * Keep document and FAQ authors out of the anonymous REST user list (PV-F-S23-01).
	 *
	 * Without `list_users`, core's users controller limits the list to users with a
	 * published post in any show_in_rest type, which counts a published Internal,
	 * Confidential or Restricted document as public authorship. The plugin's own types
	 * are removed from that set. When nothing else is left the query is made to match
	 * nobody: an empty `has_published_posts` is falsy in WP_User_Query and would drop the
	 * filter altogether, listing every user.
	 *
	 * @param array<string, mixed> $prepared_args WP_User_Query arguments built by the REST controller.
	 * @return array<string, mixed>
	 */
	public function restrict_rest_user_query( $prepared_args ) {
		if ( current_user_can( 'list_users' ) ) {
			return $prepared_args;
		}
		return $this->without_hidden_authorship( $prepared_args );
	}

	/**
	 * Keep document and FAQ authors out of core's users sitemap (F-S20-02, PV-F-S29-01).
	 *
	 * `WP_Sitemaps_Users` lists every user with a published post in a public type, the
	 * same published-equals-public assumption as the REST user list
	 * ({@see self::restrict_rest_user_query()}). A sitemap is a public artefact, so there
	 * is no `list_users` bypass here.
	 *
	 * @param array<string, mixed> $args WP_User_Query arguments built by the users sitemap provider.
	 * @return array<string, mixed>
	 */
	public function restrict_sitemap_user_query( $args ) {
		return $this->without_hidden_authorship( $args );
	}

	/**
	 * A WP_User_Query whose `has_published_posts` no longer counts the plugin's types as
	 * public authorship. When nothing else is left the query is made to match nobody: an
	 * empty `has_published_posts` is falsy in WP_User_Query and would drop the filter
	 * altogether, listing every user. A query without the argument is returned as it is.
	 *
	 * @param mixed $args WP_User_Query arguments.
	 * @return mixed
	 */
	private function without_hidden_authorship( $args ) {
		if ( ! is_array( $args ) || empty( $args['has_published_posts'] ) || ! is_array( $args['has_published_posts'] ) ) {
			return $args;
		}

		$remaining                   = array_values( array_diff( $args['has_published_posts'], $this->authorship_hidden_types() ) );
		$args['has_published_posts'] = $remaining;
		if ( array() === $remaining ) {
			$args['include'] = array( 0 );
		}
		return $args;
	}

	/**
	 * Recount a REST-viewed user's posts without the document and FAQ types (PV-F-S23-01).
	 *
	 * Core lets anyone read /wp/v2/users/<id> for a user who has a published post in a
	 * show_in_rest type. This is the same published-equals-public assumption as
	 * {@see self::restrict_rest_user_query()}, and the single-user route is closed the same
	 * way: the count a viewer without `list_users` sees leaves the plugin's types out.
	 *
	 * @param string|int      $count       The user's post count.
	 * @param int             $user_id     User ID.
	 * @param string|string[] $post_type   Post type or types counted.
	 * @param bool            $public_only Whether only public posts are counted.
	 * @return string|int
	 */
	public function restrict_rest_user_post_count( $count, $user_id, $post_type, $public_only ) {
		if ( ! is_array( $post_type ) || ! wp_is_serving_rest_request() || current_user_can( 'list_users' ) ) {
			return $count;
		}

		$hidden = $this->authorship_hidden_types();
		if ( array() === array_intersect( $post_type, $hidden ) ) {
			return $count;
		}

		// F-S31-02 — core has no pre-count seam on this route, so the recount runs
		// after core's count. Dropping types can only lower it: zero stays zero,
		// and the second COUNT(*) is skipped.
		if ( 0 === (int) $count ) {
			return $count;
		}

		$remaining = array_values( array_diff( $post_type, $hidden ) );
		if ( array() === $remaining ) {
			return '0';
		}
		// The nested call re-enters this filter with a set that no longer holds the plugin's types.
		return count_user_posts( (int) $user_id, $remaining, (bool) $public_only );
	}

	/**
	 * `bulk_post_updated_messages` — the notice after a bulk action on the Documents
	 * or FAQs list says "documents" / "FAQs", not core's "posts".
	 *
	 * Core formats each message with the count, so the plural is chosen here and the
	 * count is substituted into `%s` by core. A set another plugin already registered
	 * for either type is left alone.
	 *
	 * @param mixed $bulk_messages Messages by post type, each keyed updated/locked/deleted/trashed/untrashed.
	 * @param mixed $bulk_counts   Counts keyed the same way.
	 * @return array<string, array<string, string>>
	 */
	public function bulk_updated_messages( $bulk_messages, $bulk_counts ): array {
		$bulk_messages = is_array( $bulk_messages ) ? $bulk_messages : array();
		$bulk_counts   = is_array( $bulk_counts ) ? $bulk_counts : array();
		$count         = static fn( string $key ): int => isset( $bulk_counts[ $key ] ) ? (int) $bulk_counts[ $key ] : 0;

		if ( ! isset( $bulk_messages[ $this->document_cpt ] ) ) {
			$bulk_messages[ $this->document_cpt ] = array(
				/* translators: %s: number of documents. */
				'updated'   => _n( '%s document updated.', '%s documents updated.', $count( 'updated' ), 'dantian-policy-management' ),
				/* translators: %s: number of documents. */
				'locked'    => _n( '%s document not updated, somebody is editing it.', '%s documents not updated, somebody is editing them.', $count( 'locked' ), 'dantian-policy-management' ),
				/* translators: %s: number of documents. */
				'deleted'   => _n( '%s document permanently deleted.', '%s documents permanently deleted.', $count( 'deleted' ), 'dantian-policy-management' ),
				/* translators: %s: number of documents. */
				'trashed'   => _n( '%s document moved to the Trash.', '%s documents moved to the Trash.', $count( 'trashed' ), 'dantian-policy-management' ),
				/* translators: %s: number of documents. */
				'untrashed' => _n( '%s document restored from the Trash.', '%s documents restored from the Trash.', $count( 'untrashed' ), 'dantian-policy-management' ),
			);
		}
		if ( ! isset( $bulk_messages[ $this->faq_cpt ] ) ) {
			$bulk_messages[ $this->faq_cpt ] = array(
				/* translators: %s: number of FAQs. */
				'updated'   => _n( '%s FAQ updated.', '%s FAQs updated.', $count( 'updated' ), 'dantian-policy-management' ),
				/* translators: %s: number of FAQs. */
				'locked'    => _n( '%s FAQ not updated, somebody is editing it.', '%s FAQs not updated, somebody is editing them.', $count( 'locked' ), 'dantian-policy-management' ),
				/* translators: %s: number of FAQs. */
				'deleted'   => _n( '%s FAQ permanently deleted.', '%s FAQs permanently deleted.', $count( 'deleted' ), 'dantian-policy-management' ),
				/* translators: %s: number of FAQs. */
				'trashed'   => _n( '%s FAQ moved to the Trash.', '%s FAQs moved to the Trash.', $count( 'trashed' ), 'dantian-policy-management' ),
				/* translators: %s: number of FAQs. */
				'untrashed' => _n( '%s FAQ restored from the Trash.', '%s FAQs restored from the Trash.', $count( 'untrashed' ), 'dantian-policy-management' ),
			);
		}
		return $bulk_messages;
	}

	/**
	 * The post types whose comments and pings this plugin keeps closed.
	 *
	 * The document type always (external registrations of it may enable comments).
	 * The FAQ type only while this plugin is the one that registered it
	 * ({@see self::registered_by_plugin()}): a FAQ type another plugin or the theme
	 * registered is theirs, and its comment support is not ours to change.
	 *
	 * @return string[]
	 */
	private function comment_closed_types(): array {
		$types = array( $this->document_cpt );
		if ( self::registered_by_plugin( 'post_type', $this->faq_cpt ) ) {
			$types[] = $this->faq_cpt;
		}
		return $types;
	}

	/**
	 * Disable comments on the document post type and on the FAQ type this plugin registered.
	 *
	 * The parameters are deliberately untyped: this runs at priority 20 on the
	 * comments_open / pings_open filter chains, so an earlier callback from another
	 * plugin may hand over null or a string ID, and a typed user-defined function
	 * throws a TypeError on those (PHP never coerces null for one) on every
	 * comment-template render.
	 *
	 * @param mixed $open    Whether comments are open.
	 * @param mixed $post_id Post ID.
	 * @return bool Always false for those post types.
	 */
	public function disable_document_comments( $open, $post_id ): bool {
		if ( in_array( get_post_type( (int) $post_id ), $this->comment_closed_types(), true ) ) {
			return false;
		}
		return (bool) $open;
	}

	/**
	 * Remove comments and trackback support from the document type and the FAQ type this plugin registered.
	 *
	 * Runs late to override external CPT registrations.
	 *
	 * @return void
	 */
	public function remove_comments_support(): void {
		foreach ( $this->comment_closed_types() as $type ) {
			foreach ( array( 'comments', 'trackbacks' ) as $feature ) {
				if ( post_type_supports( $type, $feature ) ) {
					remove_post_type_support( $type, $feature );
				}
			}
		}
	}

	/**
	 * Register custom post types if they don't exist
	 */
	public function register_post_types(): void {
		if ( ! post_type_exists( $this->document_cpt ) ) {
			$this->register_document_cpt();
		}

		if ( ! post_type_exists( $this->faq_cpt ) ) {
			$this->register_faq_cpt();
		}
	}

	/**
	 * Register document post type
	 */
	private function register_document_cpt(): void {
		$labels = array(
			'name'                     => _x( 'Documents', 'Post type general name', 'dantian-policy-management' ),
			'singular_name'            => _x( 'Document', 'Post type singular name', 'dantian-policy-management' ),
			'menu_name'                => _x( 'Documents', 'Admin Menu text', 'dantian-policy-management' ),
			'name_admin_bar'           => _x( 'Document', 'Add New on Toolbar', 'dantian-policy-management' ),
			'add_new'                  => __( 'Add New', 'dantian-policy-management' ),
			'add_new_item'             => __( 'Add New Document', 'dantian-policy-management' ),
			'new_item'                 => __( 'New Document', 'dantian-policy-management' ),
			'edit_item'                => __( 'Edit Document', 'dantian-policy-management' ),
			'view_item'                => __( 'View Document', 'dantian-policy-management' ),
			'all_items'                => __( 'All Documents', 'dantian-policy-management' ),
			'search_items'             => __( 'Search Documents', 'dantian-policy-management' ),
			'parent_item_colon'        => __( 'Parent Documents:', 'dantian-policy-management' ),
			'not_found'                => __( 'No documents found.', 'dantian-policy-management' ),
			'not_found_in_trash'       => __( 'No documents found in Trash.', 'dantian-policy-management' ),
			'archives'                 => __( 'Document Archives', 'dantian-policy-management' ),
			'filter_items_list'        => __( 'Filter documents list', 'dantian-policy-management' ),
			'items_list_navigation'    => __( 'Documents list navigation', 'dantian-policy-management' ),
			'items_list'               => __( 'Documents list', 'dantian-policy-management' ),
			'view_items'               => __( 'View Documents', 'dantian-policy-management' ),
			'attributes'               => __( 'Document Attributes', 'dantian-policy-management' ),
			'insert_into_item'         => __( 'Insert into document', 'dantian-policy-management' ),
			'uploaded_to_this_item'    => __( 'Uploaded to this document', 'dantian-policy-management' ),
			'item_published'           => __( 'Document published.', 'dantian-policy-management' ),
			'item_published_privately' => __( 'Document published privately.', 'dantian-policy-management' ),
			'item_reverted_to_draft'   => __( 'Document reverted to draft.', 'dantian-policy-management' ),
			'item_trashed'             => __( 'Document trashed.', 'dantian-policy-management' ),
			'item_scheduled'           => __( 'Document scheduled.', 'dantian-policy-management' ),
			'item_updated'             => __( 'Document updated.', 'dantian-policy-management' ),
			'item_link'                => __( 'Document Link', 'dantian-policy-management' ),
			'item_link_description'    => __( 'A link to a document.', 'dantian-policy-management' ),
		);

		$args = array(
			'labels'             => $labels,
			'public'             => true,
			'publicly_queryable' => true,
			'show_ui'            => true,
			'show_in_menu'       => true,
			'query_var'          => true,
			'rewrite'            => array(
				'slug'       => 'document',
				'with_front' => false,
			),
			'capability_type'    => self::DOCUMENT_CAPABILITY_TYPE,
			'map_meta_cap'       => true,
			'has_archive'        => false,
			'hierarchical'       => false,
			// No fixed menu_position: a hard-coded slot (20 is core's Pages) collides
			// with core and other plugins; WordPress places the menu itself.
			'menu_icon'          => 'dashicons-media-document',
			'supports'           => array( 'title', 'editor', 'author', 'thumbnail', 'excerpt', 'revisions', 'custom-fields', 'page-attributes' ),
			'show_in_rest'       => true,
		);

		$this->note_registered( 'post_type', $this->document_cpt, register_post_type( $this->document_cpt, $args ) );
	}

	/**
	 * Register FAQ post type
	 */
	private function register_faq_cpt(): void {
		$labels = array(
			'name'                     => _x( 'FAQs', 'Post type general name', 'dantian-policy-management' ),
			'singular_name'            => _x( 'FAQ', 'Post type singular name', 'dantian-policy-management' ),
			'menu_name'                => _x( 'FAQs', 'Admin Menu text', 'dantian-policy-management' ),
			'name_admin_bar'           => _x( 'FAQ', 'Add New on Toolbar', 'dantian-policy-management' ),
			'add_new'                  => __( 'Add New', 'dantian-policy-management' ),
			'add_new_item'             => __( 'Add New FAQ', 'dantian-policy-management' ),
			'new_item'                 => __( 'New FAQ', 'dantian-policy-management' ),
			'edit_item'                => __( 'Edit FAQ', 'dantian-policy-management' ),
			'view_item'                => __( 'View FAQ', 'dantian-policy-management' ),
			'all_items'                => __( 'All FAQs', 'dantian-policy-management' ),
			'search_items'             => __( 'Search FAQs', 'dantian-policy-management' ),
			'not_found'                => __( 'No FAQs found. Use “Add New” above to create one.', 'dantian-policy-management' ),
			'not_found_in_trash'       => __( 'No FAQs found in Trash.', 'dantian-policy-management' ),
			'view_items'               => __( 'View FAQs', 'dantian-policy-management' ),
			'archives'                 => __( 'FAQ Archives', 'dantian-policy-management' ),
			'filter_items_list'        => __( 'Filter FAQs list', 'dantian-policy-management' ),
			'items_list_navigation'    => __( 'FAQs list navigation', 'dantian-policy-management' ),
			'items_list'               => __( 'FAQs list', 'dantian-policy-management' ),
			'insert_into_item'         => __( 'Insert into FAQ', 'dantian-policy-management' ),
			'uploaded_to_this_item'    => __( 'Uploaded to this FAQ', 'dantian-policy-management' ),
			'item_published'           => __( 'FAQ published.', 'dantian-policy-management' ),
			'item_published_privately' => __( 'FAQ published privately.', 'dantian-policy-management' ),
			'item_reverted_to_draft'   => __( 'FAQ reverted to draft.', 'dantian-policy-management' ),
			'item_trashed'             => __( 'FAQ trashed.', 'dantian-policy-management' ),
			'item_scheduled'           => __( 'FAQ scheduled.', 'dantian-policy-management' ),
			'item_updated'             => __( 'FAQ updated.', 'dantian-policy-management' ),
			'item_link'                => __( 'FAQ Link', 'dantian-policy-management' ),
			'item_link_description'    => __( 'A link to an FAQ.', 'dantian-policy-management' ),
		);

		$args = array(
			'labels'             => $labels,
			'public'             => true,
			'publicly_queryable' => true,
			'show_ui'            => true,
			'show_in_menu'       => true,
			'query_var'          => true,
			'rewrite'            => array(
				'slug'       => 'faq',
				'with_front' => false,
			),
			'capability_type'    => self::FAQ_CAPABILITY_TYPE,
			'map_meta_cap'       => true,
			'has_archive'        => false,
			'hierarchical'       => false,
			'menu_icon'          => 'dashicons-editor-help',
			'supports'           => array( 'title', 'editor', 'author', 'excerpt', 'custom-fields' ),
			'show_in_rest'       => true,
		);

		$this->note_registered( 'post_type', $this->faq_cpt, register_post_type( $this->faq_cpt, $args ) );
	}

	/**
	 * Register taxonomies.
	 *
	 * Reads each resolved taxonomy slug from its autoloaded option (with the canonical
	 * slug as the default), so this runs with zero added DB queries on every request.
	 *
	 * The historical hyphen↔underscore slug-drift self-heal (a per-request
	 * wp_term_taxonomy scan) was removed once the legacy data was migrated to canonical
	 * slugs: no publicly released version ever shipped hyphen slugs, so a clean install
	 * is canonical by construction, and the one upgraded site was migrated. Admins can
	 * still override a slug via the mapping option; only the automatic scan is gone.
	 */
	public function register_taxonomies(): void {
		$type_tax         = Content_Keys::document_type();
		$category_tax     = Content_Keys::document_category();
		$tag_tax          = Content_Keys::document_tag();
		$faq_category_tax = Content_Keys::faq_category();

		if ( ! taxonomy_exists( $type_tax ) ) {
			$this->register_document_type_taxonomy( $type_tax );
		}

		if ( ! taxonomy_exists( $category_tax ) ) {
			$this->register_document_category_taxonomy( $category_tax );
		}

		if ( ! taxonomy_exists( $tag_tax ) ) {
			$this->register_document_tag_taxonomy( $tag_tax );
		}

		// Tag-role guard rail: document_tag plays a dual role in [dpma_docs]
		// (membership via tag=, section via facet=). Surface that on its term
		// screen so authors aren't left to infer it (document-hub-portal.md).
		add_action( $tag_tax . '_pre_add_form', array( $this, 'render_tag_role_guidance' ) );

		if ( ! taxonomy_exists( $faq_category_tax ) ) {
			$this->register_faq_category_taxonomy( $faq_category_tax );
		}

		// Regulatory Framework taxonomy — opt-in Free setting (`dpma_enable_regulatory_frameworks`), off by default.
		if ( Feature_Flags::is_regulatory_frameworks_enabled() ) {
			$framework_tax = Content_Keys::regulatory_framework();

			if ( ! taxonomy_exists( $framework_tax ) ) {
				$this->register_regulatory_framework_taxonomy( $framework_tax );
			}
		}
	}

	/**
	 * Keep the object of a type this plugin registered, when WordPress accepted it.
	 *
	 * The object, not a flag, so {@see self::registered_by_plugin()} can tell when
	 * a later registration has replaced it (F-S22-01).
	 *
	 * @param string                               $kind   'post_type' or 'taxonomy'.
	 * @param string                               $slug   Registered key.
	 * @param \WP_Post_Type|\WP_Taxonomy|\WP_Error $result Return value of register_post_type() / register_taxonomy().
	 */
	private function note_registered( string $kind, string $slug, $result ): void {
		if ( is_object( $result ) && ! is_wp_error( $result ) ) {
			self::$registered_here[ $kind ][ $slug ] = $result;
		}
	}

	/**
	 * The `capabilities` of a content taxonomy this plugin registers (F-S20-03).
	 *
	 * Without them core gives a taxonomy its post defaults: `manage_categories`
	 * to manage, edit and delete terms and `edit_posts` to assign them. Those
	 * belong to a different capability model from the one the Document and FAQ
	 * types use since F-S15-01, so a role holding `manage_categories` and no
	 * document capability could restructure the governance taxonomies, while a
	 * document author without `edit_posts` could not classify their own document.
	 *
	 * Terms are managed with the content type's `edit_others_posts` primitive
	 * (`edit_others_dpma_documents` / `edit_others_dpma_faqs` for a type this
	 * plugin registers): the authority to restructure a vocabulary every item of
	 * the type shares. They are assigned with the type's authoring capability.
	 * Both are read off the registered type, so an adopted type keeps its owner's
	 * model, and both are primitives Activator already grants, so no role needs a
	 * new capability.
	 *
	 * @param string $content    Visibility::CONTENT_DOCUMENT or Visibility::CONTENT_FAQ.
	 * @param string $manage_cap Capability that manages, edits and deletes terms instead of the
	 *                           type's `edit_others_posts`, for a taxonomy another surface owns.
	 * @return array<string,string>
	 */
	private function taxonomy_capabilities( string $content, string $manage_cap = '' ): array {
		if ( '' === $manage_cap ) {
			$post_type  = Visibility::CONTENT_FAQ === $content ? $this->faq_cpt : $this->document_cpt;
			$object     = get_post_type_object( $post_type );
			$manage_cap = $object && isset( $object->cap->edit_others_posts ) && '' !== (string) $object->cap->edit_others_posts
				? (string) $object->cap->edit_others_posts
				: 'edit_others_posts';
		}

		return array(
			'manage_terms' => $manage_cap,
			'edit_terms'   => $manage_cap,
			'delete_terms' => $manage_cap,
			'assign_terms' => Visibility::authoring_capability( $content ),
		);
	}

	/**
	 * Register document type taxonomy
	 *
	 * @param string $taxonomy Taxonomy slug.
	 */
	private function register_document_type_taxonomy( string $taxonomy ): void {
		$labels = array(
			'name'                     => _x( 'Document Types', 'taxonomy general name', 'dantian-policy-management' ),
			'singular_name'            => _x( 'Document Type', 'taxonomy singular name', 'dantian-policy-management' ),
			'search_items'             => __( 'Search Document Types', 'dantian-policy-management' ),
			'all_items'                => __( 'All Document Types', 'dantian-policy-management' ),
			'parent_item'              => __( 'Parent Document Type', 'dantian-policy-management' ),
			'parent_item_colon'        => __( 'Parent Document Type:', 'dantian-policy-management' ),
			'edit_item'                => __( 'Edit Document Type', 'dantian-policy-management' ),
			'update_item'              => __( 'Update Document Type', 'dantian-policy-management' ),
			'add_new_item'             => __( 'Add New Document Type', 'dantian-policy-management' ),
			'new_item_name'            => __( 'New Document Type Name', 'dantian-policy-management' ),
			'menu_name'                => __( 'Document Types', 'dantian-policy-management' ),
			'view_item'                => __( 'View Document Type', 'dantian-policy-management' ),
			'parent_field_description' => __( 'Optional. Choose a parent to nest this type under another in the list.', 'dantian-policy-management' ),
			'items_list'               => __( 'Document Types list', 'dantian-policy-management' ),
			'items_list_navigation'    => __( 'Document Types list navigation', 'dantian-policy-management' ),
			'filter_by_item'           => __( 'Filter by document type', 'dantian-policy-management' ),
			'not_found'                => __( 'No document types found.', 'dantian-policy-management' ),
			'no_terms'                 => __( 'No document types', 'dantian-policy-management' ),
			'item_link'                => __( 'Document Type Link', 'dantian-policy-management' ),
			'item_link_description'    => __( 'A link to a document type.', 'dantian-policy-management' ),
		);

		$args = array(
			'hierarchical'      => true,
			'labels'            => $labels,
			'show_ui'           => true,
			'show_in_menu'      => false,
			'meta_box_cb'       => array( $this, 'document_type_meta_box' ),
			'show_admin_column' => true,
			'query_var'         => true,
			'rewrite'           => array( 'slug' => 'document-type' ),
			'show_in_rest'      => true,
			// Document types are owned by Settings → Content Management, whose
			// handlers already demand dpma_manage_settings.
			'capabilities'      => $this->taxonomy_capabilities( Visibility::CONTENT_DOCUMENT, 'dpma_manage_settings' ),
		);

		$this->note_registered( 'taxonomy', $taxonomy, register_taxonomy( $taxonomy, array( $this->document_cpt ), $args ) );
	}

	/**
	 * Register document category taxonomy
	 *
	 * @param string $taxonomy Taxonomy slug.
	 */
	private function register_document_category_taxonomy( string $taxonomy ): void {
		$labels = array(
			'name'                     => _x( 'Document Categories', 'taxonomy general name', 'dantian-policy-management' ),
			'singular_name'            => _x( 'Document Category', 'taxonomy singular name', 'dantian-policy-management' ),
			'search_items'             => __( 'Search Document Categories', 'dantian-policy-management' ),
			'all_items'                => __( 'All Document Categories', 'dantian-policy-management' ),
			'parent_item'              => __( 'Parent Document Category', 'dantian-policy-management' ),
			'parent_item_colon'        => __( 'Parent Document Category:', 'dantian-policy-management' ),
			'edit_item'                => __( 'Edit Document Category', 'dantian-policy-management' ),
			'update_item'              => __( 'Update Document Category', 'dantian-policy-management' ),
			'add_new_item'             => __( 'Add New Document Category', 'dantian-policy-management' ),
			'new_item_name'            => __( 'New Document Category Name', 'dantian-policy-management' ),
			'menu_name'                => __( 'Categories', 'dantian-policy-management' ),
			'view_item'                => __( 'View Document Category', 'dantian-policy-management' ),
			'parent_field_description' => __( 'Optional. Choose a parent to nest this document category under another in the list.', 'dantian-policy-management' ),
			'items_list'               => __( 'Document Categories list', 'dantian-policy-management' ),
			'items_list_navigation'    => __( 'Document Categories list navigation', 'dantian-policy-management' ),
			'filter_by_item'           => __( 'Filter by document category', 'dantian-policy-management' ),
			'not_found'                => __( 'No document categories found.', 'dantian-policy-management' ),
			'no_terms'                 => __( 'No document categories', 'dantian-policy-management' ),
			'item_link'                => __( 'Document Category Link', 'dantian-policy-management' ),
			'item_link_description'    => __( 'A link to a document category.', 'dantian-policy-management' ),
		);

		$args = array(
			'hierarchical'      => true,
			'labels'            => $labels,
			'show_ui'           => true,
			'show_admin_column' => true,
			'query_var'         => true,
			'rewrite'           => array( 'slug' => 'document-category' ),
			'show_in_rest'      => true,
			'capabilities'      => $this->taxonomy_capabilities( Visibility::CONTENT_DOCUMENT ),
		);

		$this->note_registered( 'taxonomy', $taxonomy, register_taxonomy( $taxonomy, array( $this->document_cpt ), $args ) );
	}

	/**
	 * Register document tag taxonomy
	 *
	 * @param string $taxonomy Taxonomy slug.
	 */
	private function register_document_tag_taxonomy( string $taxonomy ): void {
		$labels = array(
			'name'                       => _x( 'Document Tags', 'taxonomy general name', 'dantian-policy-management' ),
			'singular_name'              => _x( 'Document Tag', 'taxonomy singular name', 'dantian-policy-management' ),
			'search_items'               => __( 'Search Document Tags', 'dantian-policy-management' ),
			'popular_items'              => __( 'Popular Document Tags', 'dantian-policy-management' ),
			'all_items'                  => __( 'All Document Tags', 'dantian-policy-management' ),
			'edit_item'                  => __( 'Edit Document Tag', 'dantian-policy-management' ),
			'update_item'                => __( 'Update Document Tag', 'dantian-policy-management' ),
			'add_new_item'               => __( 'Add New Document Tag', 'dantian-policy-management' ),
			'new_item_name'              => __( 'New Document Tag Name', 'dantian-policy-management' ),
			'separate_items_with_commas' => __( 'Separate tags with commas', 'dantian-policy-management' ),
			'add_or_remove_items'        => __( 'Add or remove tags', 'dantian-policy-management' ),
			'choose_from_most_used'      => __( 'Choose from the most used tags', 'dantian-policy-management' ),
			'not_found'                  => __( 'No tags found.', 'dantian-policy-management' ),
			'menu_name'                  => __( 'Tags', 'dantian-policy-management' ),
			'view_item'                  => __( 'View Document Tag', 'dantian-policy-management' ),
			'items_list'                 => __( 'Document Tags list', 'dantian-policy-management' ),
			'items_list_navigation'      => __( 'Document Tags list navigation', 'dantian-policy-management' ),
			'filter_by_item'             => __( 'Filter by document tag', 'dantian-policy-management' ),
			'no_terms'                   => __( 'No document tags', 'dantian-policy-management' ),
			'item_link'                  => __( 'Document Tag Link', 'dantian-policy-management' ),
			'item_link_description'      => __( 'A link to a document tag.', 'dantian-policy-management' ),
		);

		$args = array(
			'hierarchical'          => false,
			'labels'                => $labels,
			'show_ui'               => true,
			'show_admin_column'     => true,
			'update_count_callback' => '_update_post_term_count',
			'query_var'             => true,
			'rewrite'               => array( 'slug' => 'document-tag' ),
			'show_in_rest'          => true,
			'capabilities'          => $this->taxonomy_capabilities( Visibility::CONTENT_DOCUMENT ),
		);

		$this->note_registered( 'taxonomy', $taxonomy, register_taxonomy( $taxonomy, array( $this->document_cpt ), $args ) );
	}

	/**
	 * Admin guidance on the Document Tags term screen (tag-role guard rail).
	 *
	 * Document tags play a dual role in the [dpma_docs] portal, decided by the
	 * shortcode and not by a separate taxonomy: tag="X" sets portal membership;
	 * listing tags in facet="Y,Z" promotes them to top-level sections. Authors
	 * were left to infer this; surface it inline on the term screen.
	 *
	 * @return void
	 */
	public function render_tag_role_guidance(): void {
		$allowed = array(
			'strong' => array(),
			'code'   => array(),
		);
		echo '<div class="notice notice-info inline"><p>';
		echo wp_kses(
			__( 'These tags drive the <code>[dpma_docs]</code> portal in two ways, chosen by the shortcode (not by a separate taxonomy): <code>tag="…"</code> sets a document\'s portal <strong>membership</strong>; listing tags in <code>facet="…"</code> promotes them to top-level <strong>sections</strong>. A tag becomes a facet only when named in <code>facet=</code>, and a document needs both its membership tag and a facet tag to appear in a section (otherwise it lands in the always-first General section).', 'dantian-policy-management' ),
			$allowed
		);
		echo '</p></div>';
	}

	/**
	 * Register FAQ category taxonomy
	 *
	 * @param string $taxonomy Taxonomy slug.
	 */
	private function register_faq_category_taxonomy( string $taxonomy ): void {
		$labels = array(
			'name'                     => _x( 'FAQ Categories', 'taxonomy general name', 'dantian-policy-management' ),
			'singular_name'            => _x( 'FAQ Category', 'taxonomy singular name', 'dantian-policy-management' ),
			'search_items'             => __( 'Search FAQ Categories', 'dantian-policy-management' ),
			'all_items'                => __( 'All FAQ Categories', 'dantian-policy-management' ),
			'parent_item'              => __( 'Parent FAQ Category', 'dantian-policy-management' ),
			'parent_item_colon'        => __( 'Parent FAQ Category:', 'dantian-policy-management' ),
			'edit_item'                => __( 'Edit FAQ Category', 'dantian-policy-management' ),
			'update_item'              => __( 'Update FAQ Category', 'dantian-policy-management' ),
			'add_new_item'             => __( 'Add New FAQ Category', 'dantian-policy-management' ),
			'new_item_name'            => __( 'New FAQ Category Name', 'dantian-policy-management' ),
			'menu_name'                => __( 'Categories', 'dantian-policy-management' ),
			'view_item'                => __( 'View FAQ Category', 'dantian-policy-management' ),
			'parent_field_description' => __( 'Optional. Choose a parent to nest this FAQ category under another in the list.', 'dantian-policy-management' ),
			'items_list'               => __( 'FAQ Categories list', 'dantian-policy-management' ),
			'items_list_navigation'    => __( 'FAQ Categories list navigation', 'dantian-policy-management' ),
			'filter_by_item'           => __( 'Filter by FAQ category', 'dantian-policy-management' ),
			'not_found'                => __( 'No FAQ categories found.', 'dantian-policy-management' ),
			'no_terms'                 => __( 'No FAQ categories', 'dantian-policy-management' ),
			'item_link'                => __( 'FAQ Category Link', 'dantian-policy-management' ),
			'item_link_description'    => __( 'A link to a FAQ category.', 'dantian-policy-management' ),
		);

		$args = array(
			'hierarchical'      => true,
			'labels'            => $labels,
			'show_ui'           => true,
			'show_admin_column' => true,
			'query_var'         => true,
			'rewrite'           => array( 'slug' => 'faq-category' ),
			'show_in_rest'      => true,
			'capabilities'      => $this->taxonomy_capabilities( Visibility::CONTENT_FAQ ),
		);

		$this->note_registered( 'taxonomy', $taxonomy, register_taxonomy( $taxonomy, array( $this->faq_cpt ), $args ) );
	}

	/**
	 * Register regulatory framework taxonomy.
	 *
	 * Hierarchical taxonomy for mapping documents to regulatory/legal frameworks.
	 * Supports up to 3 levels: Framework → Section → Standard.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 */
	private function register_regulatory_framework_taxonomy( string $taxonomy ): void {
		$labels = array(
			'name'                     => _x( 'Regulatory Frameworks', 'taxonomy general name', 'dantian-policy-management' ),
			'singular_name'            => _x( 'Regulatory Framework', 'taxonomy singular name', 'dantian-policy-management' ),
			'search_items'             => __( 'Search Regulatory Frameworks', 'dantian-policy-management' ),
			'all_items'                => __( 'All Regulatory Frameworks', 'dantian-policy-management' ),
			'parent_item'              => __( 'Parent Framework', 'dantian-policy-management' ),
			'parent_item_colon'        => __( 'Parent Framework:', 'dantian-policy-management' ),
			'edit_item'                => __( 'Edit Framework', 'dantian-policy-management' ),
			'update_item'              => __( 'Update Framework', 'dantian-policy-management' ),
			'add_new_item'             => __( 'Add New Framework', 'dantian-policy-management' ),
			'new_item_name'            => __( 'New Framework Name', 'dantian-policy-management' ),
			'menu_name'                => __( 'Regulatory Frameworks', 'dantian-policy-management' ),
			'back_to_items'            => __( 'Back to Regulatory Frameworks', 'dantian-policy-management' ),
			'view_item'                => __( 'View Regulatory Framework', 'dantian-policy-management' ),
			'parent_field_description' => __( 'Optional. Frameworks can nest several levels: choose a parent to place this under a framework or section.', 'dantian-policy-management' ),
			'items_list'               => __( 'Regulatory Frameworks list', 'dantian-policy-management' ),
			'items_list_navigation'    => __( 'Regulatory Frameworks list navigation', 'dantian-policy-management' ),
			'filter_by_item'           => __( 'Filter by regulatory framework', 'dantian-policy-management' ),
			'not_found'                => __( 'No regulatory frameworks found.', 'dantian-policy-management' ),
			'no_terms'                 => __( 'No regulatory frameworks', 'dantian-policy-management' ),
			'item_link'                => __( 'Regulatory Framework Link', 'dantian-policy-management' ),
			'item_link_description'    => __( 'A link to a regulatory framework.', 'dantian-policy-management' ),
		);

		$args = array(
			'hierarchical'      => true,
			'labels'            => $labels,
			'show_ui'           => true,
			'show_admin_column' => true,
			'query_var'         => true,
			'rewrite'           => array( 'slug' => 'regulatory-framework' ),
			'show_in_rest'      => true,
			'capabilities'      => $this->taxonomy_capabilities( Visibility::CONTENT_DOCUMENT ),
		);

		$this->note_registered( 'taxonomy', $taxonomy, register_taxonomy( $taxonomy, array( $this->document_cpt ), $args ) );
	}

	/**
	 * Run a callback during which a trusted caller may create Document Type terms.
	 *
	 * The `block_document_type_creation` filter refuses every Document Type insert
	 * that does not come from the Settings handlers. A trusted internal caller (the
	 * default-types seeder, an importer, a migration) declares itself by running its
	 * inserts inside this callback. The gate is closed again, restoring whatever it
	 * was before, even when the callback throws, so it cannot stay open for the
	 * rest of the request.
	 *
	 * This opens the gate and nothing else, and `wp_insert_term()` checks no
	 * capability of its own. A caller acting for a user (a request) must already
	 * have checked that the user may manage terms in the taxonomy. A system
	 * context (activation, a migration, cron) acts for no user and has nothing
	 * to check.
	 *
	 * @since 1.0.0
	 *
	 * @param callable $callback Does the term inserts; its return value is passed back.
	 * @return mixed Whatever the callback returned.
	 */
	public static function while_allowing_document_type_creation( callable $callback ) {
		$previous                           = self::$allow_internal_term_creation;
		self::$allow_internal_term_creation = true;
		try {
			return $callback();
		} finally {
			self::$allow_internal_term_creation = $previous;
		}
	}

	/**
	 * Custom meta box for document type taxonomy (no "Add New" link).
	 *
	 * New types are created via Settings → Content Management → Manage Document Types only.
	 *
	 * @param \WP_Post $post    Post object.
	 * @param array    $box     Meta box arguments including 'args' with taxonomy info.
	 */
	public function document_type_meta_box( \WP_Post $post, array $box ): void {
		$defaults = array( 'taxonomy' => Content_Keys::document_type() );
		if ( ! isset( $box['args'] ) || ! is_array( $box['args'] ) ) {
			$args = array();
		} else {
			$args = $box['args'];
		}
		$parsed_args = wp_parse_args( $args, $defaults );
		$tax_name    = $parsed_args['taxonomy'];
		?>
		<div id="taxonomy-<?php echo esc_attr( $tax_name ); ?>" class="categorydiv">
			<?php
			// Core's post_categories_meta_box() prints this sentinel so an empty
			// selection is still submitted. Without it, unchecking every type
			// omits tax_input[] from the POST, edit_post() leaves the terms in
			// place, and the last type can never be removed. The 0 is ignored as
			// an invalid term ID.
			?>
			<input type="hidden" name="tax_input[<?php echo esc_attr( $tax_name ); ?>][]" value="0" />
			<ul id="<?php echo esc_attr( $tax_name ); ?>checklist" data-wp-lists="list:<?php echo esc_attr( $tax_name ); ?>" class="categorychecklist form-no-clear">
				<?php
				wp_terms_checklist(
					$post->ID,
					array(
						'taxonomy'      => $tax_name,
						'popular_cats'  => array(),
						'checked_ontop' => false,
					)
				);
				?>
			</ul>
			<p class="description dpma-field-note dpma-admin-root">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: link to the Settings page */
						esc_html__( 'Manage document types in %s.', 'dantian-policy-management' ),
						sprintf(
							'<a href="%1$s">%2$s</a>',
							esc_url( admin_url( 'admin.php?page=dpma-settings&tab=content' ) ),
							esc_html__( 'Settings', 'dantian-policy-management' )
						)
					),
					array( 'a' => array( 'href' => array() ) )
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Block term creation for document_type taxonomy outside Settings.
	 *
	 * New types must be created via Settings → Content Management → Manage Document Types.
	 *
	 * @param string|\WP_Error $term     The term name to add, or WP_Error.
	 * @param string           $taxonomy Taxonomy slug.
	 * @return string|\WP_Error Term name or error if blocked.
	 */
	public function block_document_type_creation( $term, $taxonomy ) {
		// If already an error, pass through.
		if ( is_wp_error( $term ) ) {
			return $term;
		}

		// Resolved the way register_taxonomies() resolves it, so a legacy '' stored in
		// the option cannot turn this guard off for the taxonomy that is registered.
		if ( $taxonomy !== Content_Keys::document_type() ) {
			return $term;
		}

		// Allow trusted internal callers (the default-types seeder, an importer,
		// a migration) to insert. The flag is open only while a
		// while_allowing_document_type_creation() callback runs, and is a static,
		// so it holds for this request alone and no request can set it. It opens
		// the gate and checks nothing: a caller of that helper acting for a user must
		// check the taxonomy's term capability itself before it inserts; a system
		// context (activation, a migration, cron) acts for no user.
		if ( self::$allow_internal_term_creation ) {
			return $term;
		}

		// Allow creation from our Settings page: only while one of its admin-post
		// handlers is executing. That is the hook actually running, which a request
		// cannot forge; a request field such as $_POST['action'] can be sent along
		// with a REST or form post by anyone who holds the taxonomy's term capability.
		// The handlers verify their nonce and capability before inserting.
		if ( doing_action( 'admin_post_dpma_add_document_type' ) || doing_action( 'admin_post_dpma_edit_document_type' ) ) {
			return $term;
		}

		return new \WP_Error(
			'term_creation_blocked',
			__( 'Document types can only be created via Settings → Content Management.', 'dantian-policy-management' )
		);
	}

	/**
	 * Refuse `edit_term` / `delete_term` on a Document Type outside the Settings handlers (F-S20-05).
	 *
	 * Document Types belong to Settings → Content Management, whose delete also
	 * removes the type's hub category tree and records the deletion. The insert is
	 * held there by {@see self::block_document_type_creation()}; this holds rename
	 * and delete there too, at the capability layer, so the core term screen, quick
	 * edit and the REST terms routes (which all ask these meta capabilities) refuse
	 * them. `assign_term` is left alone: authors still classify documents.
	 *
	 * @param string[] $caps    Primitive capabilities the meta capability maps to.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User being checked.
	 * @param array    $args    Context; for a term capability, the term ID first.
	 * @return string[]
	 */
	public function restrict_document_type_term_changes( $caps, $cap, $user_id, $args ) {
		if ( 'edit_term' !== $cap && 'delete_term' !== $cap ) {
			return $caps;
		}

		$term = get_term( (int) ( $args[0] ?? 0 ) );
		if ( ! $term instanceof \WP_Term || Content_Keys::document_type() !== $term->taxonomy ) {
			return $caps;
		}

		// The Settings handlers themselves pass: the hook actually running, which a
		// request cannot forge (as in block_document_type_creation()). Each verifies
		// its nonce and the taxonomy's capability before it writes.
		if ( doing_action( 'admin_post_dpma_add_document_type' )
			|| doing_action( 'admin_post_dpma_edit_document_type' )
			|| doing_action( 'admin_post_dpma_delete_document_type' ) ) {
			return $caps;
		}

		return array( 'do_not_allow' );
	}

	/**
	 * Enqueue the block editor modals' stylesheet on the document edit screen.
	 *
	 * FREE-L11 — the content & quiz and Version history modals. Kept apart from
	 * {@see self::hide_document_type_add_new()} so an edit to the panels there
	 * cannot drop the sheet (OOS-02); same screen test.
	 */
	public function enqueue_editor_modal_styles(): void {
		$screen = get_current_screen();
		if ( ! $screen || $screen->post_type !== $this->document_cpt ) {
			return;
		}

		wp_enqueue_style(
			'dpma-admin-editor-modals',
			Plugin::asset_url( 'assets/css/admin-editor-modals.css' ),
			array( 'wp-components', 'dpma-admin-core' ),
			DPMA_VERSION
		);
	}

	/**
	 * Enqueue custom Document Type panel for Block Editor.
	 *
	 * Replaces default taxonomy panel with custom one (no "Add New" button).
	 */
	public function hide_document_type_add_new(): void {
		$screen = get_current_screen();
		if ( ! $screen || $screen->post_type !== $this->document_cpt ) {
			return;
		}

		$doc_type_tax       = Content_Keys::document_type();
		$doc_type_object    = get_taxonomy( $doc_type_tax );
		$doc_type_rest_base = ( $doc_type_object instanceof \WP_Taxonomy && is_string( $doc_type_object->rest_base ) && '' !== $doc_type_object->rest_base )
			? $doc_type_object->rest_base
			: $doc_type_tax;

		// document-type-panel.js is an ES module (imports shared/config.js) that
		// also relies on the classic block-editor packages (wp.plugins, wp.data,
		// …). Script modules cannot declare classic scripts as dependencies, so
		// the editor packages are pulled in via a data-only classic handle and
		// the panel itself is loaded via the Script Modules API (WP 6.5+).
		wp_register_script(
			'dpma-document-type-panel-editor-deps',
			false,
			array( 'wp-plugins', 'wp-edit-post', 'wp-editor', 'wp-element', 'wp-components', 'wp-data', 'wp-i18n', 'wp-api-fetch', 'wp-url', 'wp-html-entities', 'wp-dom-ready' ),
			DPMA_VERSION,
			true
		);
		wp_enqueue_script( 'dpma-document-type-panel-editor-deps' );
		// Enqueue by id only — the module graph (min-swapped src + the
		// dpma-config dependency) is registered centrally in
		// Plugin::register_script_modules(), which now also runs on
		// enqueue_block_editor_assets at priority 1 (earlier than this method's
		// default priority 10) so the registration is guaranteed to exist by the
		// time this fires. Re-passing $src/$deps here would clobber that graph
		// with a raw source URL and an empty dependency array.
		Plugin::enqueue_module( 'dpma-document-type-panel' );

		// F-S5-01: the document post type is a runtime option (dpma_document_cpt).
		// Every editor panel (version, acknowledgement, governance, document-type)
		// reads it from this ONE island instead of a literal 'document' or a copy
		// in each panel's own island, so a renamed document CPT keeps them all alive.
		add_action(
			'admin_print_footer_scripts',
			function (): void {
				Json_Island::print( 'dpma-editor-context', array( 'postType' => $this->document_cpt ) );
			},
			5
		);

		// Governance sidebar panel (R-03): owner, confidentiality, audience,
		// portal order, risk, review schedule and status — the fields the
		// classic "Document Settings" / "Compliance & Status" boxes held, which
		// the block editor buried in its collapsed bottom metabox drawer. Those
		// boxes are now classic-editor only. Config island printed below.
		Plugin::enqueue_module( 'dpma-governance-panel' );

		// Acknowledgement sidebar panel (first-run R-1): surfaces the
		// "Require acknowledgement" toggle in the always-visible Settings
		// sidebar instead of only in the easily-missed collapsed metabox. Reuses
		// the editor-deps classic handle enqueued above for its wp.* globals.
		//
		// The panel offers acknowledgement settings that cron, the document
		// template and the acknowledgements screen all ignore while the system is
		// off, and the content & quiz it edits (and the classic box) are not
		// offered then (trait-meta-fields-metaboxes.php). The same option gates all of
		// them, decided here on the server: the module and its config island are
		// not sent at all while it is off. The module also carries the unrelated
		// version-approval prompt for administrators, so it still loads for that
		// alone, with `ackEnabled` false so it renders only that prompt.
		$ack_enabled = Feature_Flags::is_ack_system_enabled();

		// NV-1: version-approval discoverability prompt for the block-editor sidebar.
		// The classic prompt in the Version & Changelog metabox (trait-meta-fields-metaboxes.php) is correct but
		// lives inside the classic "Version & Changelog" metabox, which the block editor
		// collapses into the bottom "Meta Boxes" accordion — invisible on first paint.
		// Ship the same state (is the feature on? does THIS document have a stranded
		// pending version?) through this island, gated the same way the classic prompt
		// is (current_user_can( 'manage_options' )) — a non-admin must not receive the
		// prompt or the settings link, so the key itself is omitted for non-admins
		// rather than shipped disabled.
		$version_approval = null;
		if ( current_user_can( 'manage_options' ) ) {
			$dpma_va_post    = get_post();
			$dpma_va_pending = $dpma_va_post ? get_post_meta( $dpma_va_post->ID, '_dpma_pending_version', true ) : array();

			$version_approval = array(
				'enabled'     => (bool) get_option( 'dpma_enable_version_approval', false ),
				'stranded'    => ! empty( $dpma_va_pending ) && is_array( $dpma_va_pending ),
				'settingsUrl' => esc_url_raw( admin_url( 'admin.php?page=dpma-settings&tab=features' ) ),
			);
		}

		$ack_panel_needed = self::ack_panel_needed( $ack_enabled, $version_approval );
		if ( $ack_panel_needed ) {
			Plugin::enqueue_module( 'dpma-acknowledgement-panel' );
		}
		if ( $ack_enabled ) {
			// FREE-L11 — the Acknowledgement content & quiz modal edits the intro
			// in core's classic editor (TinyMCE, Q3). The block editor already
			// loads it for the Classic block; asked for explicitly because the
			// modal depends on it. The modal's island (its strings and the site
			// quiz defaults) is built when it is printed.
			wp_enqueue_editor();
			add_action(
				'admin_print_footer_scripts',
				static function (): void {
					Json_Island::print( 'dpma-ack-content-modal-config', self::ack_content_modal_config() );
				},
				5
			);
		}

		// Version & Changelog sidebar panel (first-run M-2 / RF-2; FREE-L11): the
		// block editor's home for the changelog entry, the effective date and
		// scheduling (sent with the REST save as `dpma_version_intent`) and the
		// Version history modal. The version arithmetic stays server-side; the
		// panel only previews it. Only meaningful when versioning is enabled.
		if ( (bool) get_option( 'dpma_enable_versioning', true ) ) {
			Plugin::enqueue_module( 'dpma-version-panel' );

			$editing_post    = get_post();
			$current_version = $editing_post
				? (string) ( get_post_meta( $editing_post->ID, 'dpma_current_version', true ) ?: '' )
				: '';
			// R-08 / R-10 / R-13 — what the panel needs to act on the approval
			// state. The state itself (pending change, lock, last outcome) is the
			// document's `dpma_review_state` REST field, which the editor preloads
			// and receives again from every save.
			$editing_id    = $editing_post ? (int) $editing_post->ID : 0;
			$can_decide    = $editing_id > 0 && Meta_Fields::instance()->user_can_decide_pending( $editing_id );
			$approvals_url = '';
			if ( $can_decide ) {
				// Same destination as the admin-bar "Approvals" node.
				if ( current_user_can( 'dpma_manage_settings' ) ) {
					$approvals_url = admin_url( 'admin.php?page=dpma-pending-approvals' );
				} else {
					$approvals_url = \Dpma\Admin\Pending_Approvals::instance()->get_frontend_queue_url();
				}
			}
			// FREE-L11 — the Version panel's entry form: who may be named as
			// approver (approval off: the ids validate_approver_id() accepts,
			// get_approver_choices()), and whether this user may approve their
			// own save immediately (administrator override, approval on).
			$approval_on      = (bool) get_option( 'dpma_enable_version_approval', false );
			$approver_choices = array();
			if ( ! $approval_on && $editing_id > 0 ) {
				$choice_ids = Meta_Fields::instance()->get_approver_choices( $editing_id );
				// F-S31-01 — up to 201 choices: one users + one usermeta query for
				// all of them, as the classic box does, not two lookups per row.
				cache_users( $choice_ids );
				foreach ( $choice_ids as $approver_id ) {
					$approver = get_userdata( $approver_id );
					if ( $approver ) {
						$approver_choices[] = array(
							'value' => (int) $approver_id,
							'label' => Json_Text::plain( (string) $approver->display_name ),
						);
					}
				}
			}
			$version_config = array(
				'enabled'         => true,
				'currentVersion'  => $current_version,
				'postId'          => $editing_id,
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'canApprove'      => $can_decide,
				'approvalOn'      => $approval_on,
				'approverChoices' => $approver_choices,
				'canOverride'     => $approval_on && current_user_can( 'manage_options' ),
				'historyPath'     => $editing_id > 0 ? '/dpma/v1/documents/' . $editing_id . '/version-history' : '',
				// Nonces of the existing approve / reject AJAX actions; only for
				// users those handlers accept.
				'approveNonce'   => $can_decide ? wp_create_nonce( 'dpma_approve_pending' ) : '',
				'rejectNonce'    => $can_decide ? wp_create_nonce( 'dpma_reject_pending' ) : '',
				'seenNonce'      => $editing_id > 0 ? wp_create_nonce( 'dpma_review_outcome_seen' ) : '',
				'approvalsUrl'   => $approvals_url,
				'i18n'           => array(
					'panelTitle'        => __( 'Version & Changelog', 'dantian-policy-management' ),
					/* translators: %s: the document's current version number. */
					'currentLabel'      => __( 'Current version: %s', 'dantian-policy-management' ),
					'help'              => __( 'New versions are recorded with a changelog entry, which sets the version number and can invalidate acknowledgements.', 'dantian-policy-management' ),
					// FREE-L11 — the entry form (the classic box's wording).
					'changeTypeLabel'   => __( 'Change type', 'dantian-policy-management' ),
					'typePatch'         => __( 'Patch (typos, minor fixes) — +0.0.1', 'dantian-policy-management' ),
					'typeMinor'         => __( 'Minor (content updates) — +0.1.0', 'dantian-policy-management' ),
					'typeMajor'         => __( 'Major (significant changes, invalidates acknowledgements) — +1.0.0', 'dantian-policy-management' ),
					'whatChangedLabel'  => __( 'What changed', 'dantian-policy-management' ),
					'whatChangedHelp'   => __( 'Recorded as this version\'s changelog entry when you update the document. The change type sets the new version number.', 'dantian-policy-management' ),
					'whatChangedPlaceholder' => __( 'Describe what changed in this version...', 'dantian-policy-management' ),
					/* translators: %s: the version number this update will record. */
					'nextVersion'       => __( 'New version: %s', 'dantian-policy-management' ),
					'approvedByLabel'   => __( 'Approved by', 'dantian-policy-management' ),
					'approverNone'      => __( '— Select Approver —', 'dantian-policy-management' ),
					'overrideLabel'     => __( 'Approve immediately (administrator override — bypasses owner approval)', 'dantian-policy-management' ),
					/* translators: %s: the version number the document starts at, e.g. 1.0.0. */
					'firstPublish'      => __( 'Version %s will be recorded when you publish.', 'dantian-policy-management' ),
					'effectiveLabel'    => __( 'Effective from', 'dantian-policy-management' ),
					'effectiveHelp'     => __( 'Date this version becomes effective. Future-dated documents are hidden from non-editors until the date is reached.', 'dantian-policy-management' ),
					/* translators: %s: effective date (YYYY-MM-DD). */
					'effectiveFuture'   => __( 'Heads up: this document is dated to take effect on %s, so non-editors cannot see it until then.', 'dantian-policy-management' ),
					'scheduleLabel'     => __( 'Schedule this update — keep the current version live until that date, then publish these changes automatically', 'dantian-policy-management' ),
					'scheduleHelp'      => __( 'Needs a future Effective From date on an already-published document. Without scheduling, a future date hides the whole document until the date is reached.', 'dantian-policy-management' ),
					/* translators: %s: scheduled effective date. */
					'scheduledNotice'   => __( 'An update is scheduled to go live on %s. The current version stays live until then. Leave "Schedule this update" ticked to keep the schedule; untick it and update to cancel.', 'dantian-policy-management' ),
					/* translators: %s: scheduled effective date. */
					'scheduledConflict' => __( 'The update scheduled for %s did not go live: the live document was changed after the update was scheduled, and publishing it would have overwritten that change. The scheduled update is kept but will not publish automatically. Untick "Schedule this update" and update to cancel it, then make the changes again on the current version.', 'dantian-policy-management' ),
					/* translators: %s: scheduled effective date. */
					'scheduledUnsealed' => __( 'The update scheduled for %s did not go live: it could not be verified as the update that was scheduled. The scheduled update is kept but will not publish automatically. Untick "Schedule this update" and update to cancel it, then schedule it again.', 'dantian-policy-management' ),
					'historyButton'     => __( 'Version history', 'dantian-policy-management' ),
					'historyTitle'      => __( 'Version history', 'dantian-policy-management' ),
					'historyLoading'    => __( 'Loading the version history…', 'dantian-policy-management' ),
					'historyFailed'     => __( 'The version history could not be loaded.', 'dantian-policy-management' ),
					'historyRetry'      => __( 'Try again', 'dantian-policy-management' ),
					// PHP-B02 — shown to the author of a held change, in place of
					// core's misleading "Post updated." meaning.
					'pendingApproval'   => __( 'Your change is waiting for approval. Readers keep seeing the approved version until it is approved; you are editing your pending version.', 'dantian-policy-management' ),
					// R-10 — the pending change as panel state. Its status sentence
					// comes from the server (pending_change_summary()).
					/* translators: %s: display name of the author of the pending change. */
					'pendingBy'         => __( 'Submitted by %s', 'dantian-policy-management' ),
					'pendingPreview'    => __( 'Preview pending change', 'dantian-policy-management' ),
					'opensNewTab'       => __( '(opens in a new tab)', 'dantian-policy-management' ),
					'approve'           => __( 'Approve', 'dantian-policy-management' ),
					'reject'            => __( 'Reject', 'dantian-policy-management' ),
					'cancel'            => __( 'Cancel', 'dantian-policy-management' ),
					'approveTitle'      => __( 'Approve this change?', 'dantian-policy-management' ),
					/* translators: %s: pending version number. */
					'approveConfirm'    => __( 'Version %s goes live for readers as soon as you approve it.', 'dantian-policy-management' ),
					'rejectTitle'       => __( 'Reject this change?', 'dantian-policy-management' ),
					'rejectReason'      => __( 'Reason (sent to the author)', 'dantian-policy-management' ),
					'working'           => __( 'Saving…', 'dantian-policy-management' ),
					'decisionFailed'    => __( 'The decision could not be saved. Please try again.', 'dantian-policy-management' ),
					'decisionRejected'  => __( 'Pending version rejected.', 'dantian-policy-management' ),
					'decisionApproved'  => __( 'Version approved and published.', 'dantian-policy-management' ),
					'reloadEditor'      => __( 'Reload the editor', 'dantian-policy-management' ),
					// R-08 — another author's change blocks content saves.
					/* translators: 1: display name of the author of the pending change, 2: pending version number, 3: date it was submitted. */
					'lockedReason'      => __( '%1$s\'s change (v%2$s, submitted %3$s) is awaiting approval. Content changes cannot be saved until it is approved or rejected.', 'dantian-policy-management' ),
					/* translators: 1: display name of the author of the pending change, 2: pending version number, 3: date it was submitted. */
					'conflictNotice'    => __( 'Not saved: %1$s\'s change (v%2$s, submitted %3$s) is already awaiting approval. Your text is still in the editor; save it once that change is approved or rejected.', 'dantian-policy-management' ),
					'anotherAuthor'     => __( 'Another author', 'dantian-policy-management' ),
					'openApprovals'     => __( 'Open approvals queue', 'dantian-policy-management' ),
					// R-11 — one snackbar for a held save, in place of "Post updated."
					/* translators: %s: display name of the document owner. */
					'heldSnackbar'      => __( 'Change sent to %s for approval', 'dantian-policy-management' ),
					'heldSnackbarNoOne' => __( 'Change sent for approval', 'dantian-policy-management' ),
					'viewApproved'      => __( 'View approved version', 'dantian-policy-management' ),
					// R-13 — the owner's decision, told once to the change's author.
					/* translators: 1: version number, 2: display name of who rejected it, 3: rejection reason. */
					'outcomeRejected'   => __( 'Your change v%1$s was rejected by %2$s. Reason: %3$s', 'dantian-policy-management' ),
					/* translators: 1: version number, 2: display name of who rejected it. */
					'outcomeRejectedNR' => __( 'Your change v%1$s was rejected by %2$s.', 'dantian-policy-management' ),
					/* translators: 1: version number, 2: display name of who rejected it, 3: rejection reason. */
					'outcomeRejectedPreserved'   => __( 'Your change v%1$s was rejected by %2$s. Reason: %3$s Your text is preserved in revisions.', 'dantian-policy-management' ),
					/* translators: 1: version number, 2: display name of who rejected it. */
					'outcomeRejectedNRPreserved' => __( 'Your change v%1$s was rejected by %2$s. Your text is preserved in revisions.', 'dantian-policy-management' ),
					'openRevisions'     => __( 'Open revisions', 'dantian-policy-management' ),
					/* translators: 1: version number, 2: display name of who approved it. */
					'outcomeApproved'   => __( 'Your change v%1$s was approved by %2$s and is now live.', 'dantian-policy-management' ),
					/* translators: 1: version number, 2: display name of who rejected it, 3: date. */
					'lastRejected'      => __( 'Last review: v%1$s rejected by %2$s on %3$s', 'dantian-policy-management' ),
					/* translators: 1: version number, 2: display name of who approved it, 3: date. */
					'lastApproved'      => __( 'Last review: v%1$s approved by %2$s on %3$s', 'dantian-policy-management' ),
					/* translators: %s: rejection reason. */
					'lastReason'        => __( 'Reason: %s', 'dantian-policy-management' ),
					'theOwner'          => __( 'the owner', 'dantian-policy-management' ),
					// S1-1 / F25-01 — publishing a document that is not live sends it for approval.
					'prePublishTitle'   => __( 'Approval required', 'dantian-policy-management' ),
					/* translators: %s: display name of the document owner, or "an approver". */
					'prePublishBody'    => __( 'Publishing sends this document to %s for approval. It goes live when approved.', 'dantian-policy-management' ),
					'anApprover'        => __( 'an approver', 'dantian-policy-management' ),
					/* translators: %s: display name of the document owner. */
					'heldGoLive'        => __( 'Sent to %s for approval — not published yet', 'dantian-policy-management' ),
					'heldGoLiveNoOne'   => __( 'Sent for approval — not published yet', 'dantian-policy-management' ),
				),
			);
			add_action(
				'admin_print_footer_scripts',
				static function () use ( $version_config ) {
					Json_Island::print( 'dpma-version-panel-config', $version_config );
				},
				5
			);
		}

		// Config island read by the module via getConfig('dpma-document-type-config').
		// wp_add_inline_script() does not attach to script modules, so the island
		// is printed independently on the admin footer hook.
		$config = array(
			'taxonomy' => $doc_type_tax,
			'restBase' => $doc_type_rest_base,
			// XD-php-001: strings previously read via window.wp.i18n in the module —
			// a Script Module can't depend on the classic wp-i18n handle, so they are
			// translated here and passed as data.
			'i18n'     => array(
				'panelTitle'      => __( 'Document Type', 'dantian-policy-management' ),
				'noTypesFound'    => __( 'No document types found.', 'dantian-policy-management' ),
				'manageTypesHelp' => __( 'Manage types in Settings → Content Management → Manage Document Types.', 'dantian-policy-management' ),
				// JS26-F2-11: a failed load is not an empty taxonomy.
				'loadFailed'      => __( 'Document types could not be loaded. Check your connection and try again.', 'dantian-policy-management' ),
				'retry'           => __( 'Try again', 'dantian-policy-management' ),
				/* translators: shown in the Document Type panel when the term list was cut off at the page limit. */
				'listIncomplete'  => __( 'This list is incomplete: only the first terms are shown. Narrow it in Settings → Content Management → Manage Document Types.', 'dantian-policy-management' ),
			),
		);
		add_action(
			'admin_print_footer_scripts',
			static function () use ( $config ) {
				Json_Island::print( 'dpma-document-type-config', $config );
			},
			5
		);

		// F-UXR-02 Stage 2b: data island for the acknowledgement panel (editable governance + read-only content status).
		// The panel is a Script Module and cannot read PHP data or translate
		// strings itself, so it consumes label maps (role slug→display name,
		// user-list id→title, ordered schedule {id, name}) plus PHP-translated i18n
		// strings from this JSON island via getConfig(). The panel writes governance meta over REST (editPost) and renders
		// its editable role/list checkboxes + schedule select, plus a read-only content/quiz status view.
		$ack_roles_map = array();
		foreach ( wp_roles()->roles as $role_slug => $role_data ) {
			$ack_roles_map[ $role_slug ] = translate_user_role( $role_data['name'] );
		}

		// The island is built where it is printed, so a screen that does not send
		// the panel (acknowledgements off, nothing for the approval prompt to say)
		// pays for none of it: not the user-list query, the schedules or the
		// translated strings (F-S29-01).
		if ( $ack_panel_needed ) {
			add_action(
				'admin_print_footer_scripts',
				static function () use ( $ack_roles_map, $ack_enabled, $version_approval ) {
					Json_Island::print( 'dpma-acknowledgement-panel-config', self::ack_panel_config( $ack_roles_map, $ack_enabled, $version_approval, (int) get_the_ID() ) );
				},
				5
			);
		}

		$this->print_governance_panel_config( $ack_roles_map );
	}

	/**
	 * The acknowledgement panel's JSON island.
	 *
	 * The panel is a Script Module and cannot read PHP data or translate strings
	 * itself, so it consumes label maps (role slug to display name, user-list id to
	 * title, ordered schedule {id, name}) plus PHP-translated i18n strings. With the
	 * acknowledgement system off the module renders only the version-approval
	 * prompt, which reads none of the audience data, so the user lists, the
	 * schedules and the default audience are not resolved then (F-S29-01) and ship
	 * as empty arrays, the shapes the module already defaults to.
	 *
	 * @param array<string,string>     $roles_map        Role slug => translated display name.
	 * @param bool                     $ack_enabled      Whether `dpma_enable_ack_system` is on.
	 * @param array<string,mixed>|null $version_approval The version-approval prompt state; null for a user who cannot act on it.
	 * @param int                      $post_id          The document being edited (0 = none); its stored target lists are always labelled.
	 * @return array<string,mixed>
	 */
	private static function ack_panel_config( array $roles_map, bool $ack_enabled, ?array $version_approval, int $post_id = 0 ): array {
		$ack_user_lists    = array();
		$ack_lists_cut     = false;
		$ack_lists_off     = array();
		$ack_schedules     = array();
		$default_ack_roles = array();

		if ( $ack_enabled ) {
			// Bounded (User_List::LIST_LIMIT) id→title map; the document's stored
			// target lists are always included, and the panel is told when the cap
			// left lists out — see User_List::get_list_labels().
			$stored_lists = $post_id > 0 ? get_post_meta( $post_id, Audience::META_TARGET_USER_LISTS, true ) : array();
			$list_labels  = User_List::instance()->get_list_labels( is_array( $stored_lists ) ? $stored_lists : array() );
			foreach ( $list_labels['lists'] as $list_id => $list_title ) {
				$ack_user_lists[ (string) $list_id ] = $list_title;
			}
			$ack_lists_cut = $list_labels['truncated'];
			$ack_lists_off = self::unpublished_target_lists( is_array( $stored_lists ) ? $stored_lists : array(), $list_labels['lists'] );

			// F-S1-18: an ordered list of { id, name }. The id is the schedule's
			// stable id — the value `dpma_ack_expiry_schedule` holds — and a list
			// keeps the settings order (an id-keyed object would be re-sorted by key).
			foreach ( Acknowledgements::get_expiry_schedules() as $schedule ) {
				$ack_schedules[] = array(
					'id'   => $schedule['id'],
					'name' => $schedule['name'],
				);
			}

			// F-1: ship the resolved site-wide default ack roles so the panel can model
			// the same audience-resolution rule as Meta_Fields_Save_Trait::sync_ack_audience()
			// (its R2 fallback) — a document with empty per-document
			// ack roles/lists still gets this default audience on save.
			$default_ack_roles = get_option( 'dpma_default_ack_target_roles', array() );
			$default_ack_roles = is_array( $default_ack_roles )
				? array_values( array_map( 'sanitize_text_field', $default_ack_roles ) )
				: array();
		}

		return array(
			'roles'              => $roles_map,
			'userLists'          => $ack_user_lists,
			'userListsTruncated' => $ack_lists_cut,
			// F-S19-01 (D0070) — the document's stored lists that are not published,
			// [{ id, title, status }]: kept on the document, but binding no one.
			'userListsUnpublished' => $ack_lists_off,
			'schedules'          => $ack_schedules,
			'defaultAckRoles'    => $default_ack_roles,
			// FREE-H3 — the coverage warning applies the visibility rule too.
			'failClosedLevels'   => Visibility::FAIL_CLOSED_LEVELS,
			'ackEnabled'         => $ack_enabled,
			'versionApproval'    => $version_approval,
			'i18n'               => array(
				'panelTitle'             => __( 'Acknowledgement', 'dantian-policy-management' ),
				'toggleLabel'            => __( 'Require acknowledgement', 'dantian-policy-management' ),
				'toggleHelpOn'           => __( 'Staff in the target roles must read and acknowledge this document.', 'dantian-policy-management' ),
				'toggleHelpOff'          => __( 'Turn on to require staff to formally acknowledge this document.', 'dantian-policy-management' ),
				'warnNoAudience'         => __( '⚠ No audience set — no one will be asked to acknowledge.', 'dantian-policy-management' ),
				'warnQuizNoQuestions'    => __( '⚠ Comprehension: on, but no questions added yet.', 'dantian-policy-management' ),
				/* translators: %s: comma-separated site-default role names. */
				'defaultAudienceApplies' => __( 'No audience set on this document — the site default audience will apply on save: %s', 'dantian-policy-management' ),
				'whoHeading'             => __( 'Who must acknowledge', 'dantian-policy-management' ),
				/* translators: %s: key of a user role that has been deleted from the site but is still on this document. */
				'deletedRole'            => __( '%s (deleted role)', 'dantian-policy-management' ),
				'rolesLegend'            => __( 'Target roles', 'dantian-policy-management' ),
				'listsLegend'            => __( 'Target user lists', 'dantian-policy-management' ),
				'noLists'                => __( 'No user lists created yet.', 'dantian-policy-management' ),
				/* translators: %d: the most user lists the panel shows (200). */
				'listsTruncated'         => sprintf( __( 'Showing the first %d user lists, plus any already selected for this document.', 'dantian-policy-management' ), User_List::LIST_LIMIT ),
				/* translators: %s: name of a user list that is in the Trash but still selected for this document. */
				'listTrashedOption'      => __( '%s (in the Trash)', 'dantian-policy-management' ),
				/* translators: %s: name of a user list that is not published but still selected for this document. */
				'listUnpublishedOption'  => __( '%s (not published)', 'dantian-policy-management' ),
				/* translators: %s: name of a user list that is in the Trash. */
				'warnListTrashed'        => __( '⚠ The user list %s is in the Trash, so it does not count toward this audience. Restore and publish it to count its members again.', 'dantian-policy-management' ),
				/* translators: %s: name of a user list that is not published. */
				'warnListUnpublished'    => __( '⚠ The user list %s is not published, so it does not count toward this audience. Publish it to count its members.', 'dantian-policy-management' ),
				// FREE-H3 — this note names who must ACKNOWLEDGE; it never said
				// who can open the document (that is the Target Audience).
				/* translators: %s: comma-separated role or list names. */
				'mustAcknowledge'          => __( 'Must acknowledge: %s', 'dantian-policy-management' ),
				// The count is the number of selected user lists, known only in the
				// browser, so every plural form ships and acknowledgement-panel.js picks one.
				'mustAcknowledgeWithLists' => Plural_Forms::table(
					'ack_panel_must_ack_lists',
					static function ( int $count ): string {
						/* translators: 1: comma-separated role names; 2: comma-separated user-list names. */
						return _n( 'Must acknowledge: %1$s (+ %2$s list)', 'Must acknowledge: %1$s (+ %2$s lists)', $count, 'dantian-policy-management' );
					}
				),
				'coverageNobody'           => __( '⚠ Nobody who must acknowledge can open this document — set a Target Audience in the Governance panel.', 'dantian-policy-management' ),
				/* translators: %s: comma-separated role names. */
				'coverageMissing'          => __( '⚠ These roles must acknowledge but cannot open this document: %s. Add them to the Target Audience in the Governance panel.', 'dantian-policy-management' ),
				'coverageLists'            => __( 'People in user lists can open this document only if their role is in the Target Audience.', 'dantian-policy-management' ),
				'timingHeading'          => __( 'Timing', 'dantian-policy-management' ),
				'expiryModeLabel'        => __( 'Expiry', 'dantian-policy-management' ),
				'expiryModeDays'         => __( 'Rolling days', 'dantian-policy-management' ),
				'expiryModeDate'         => __( 'Annual date', 'dantian-policy-management' ),
				'expiryModeSchedule'     => __( 'Period schedule', 'dantian-policy-management' ),
				'renewalLabel'           => __( 'Renewal period (days)', 'dantian-policy-management' ),
				'expiryDateLabel'        => __( 'Annual expiry date', 'dantian-policy-management' ),
				'expiryDateHelp'         => __( 'Format MM-DD, e.g. 01-31.', 'dantian-policy-management' ),
				/* translators: Format hint shown inside the empty annual-expiry-date input: month then day, e.g. MM-DD. Keep it the same shape as the format the help text asks for. */
				'expiryDatePlaceholder'  => __( 'MM-DD', 'dantian-policy-management' ),
				// JS26-F1-15: inline validation of the timing fields.
				'renewalInvalid'         => __( 'Enter a whole number of days from 1 to 3650.', 'dantian-policy-management' ),
				'expiryDateInvalid'      => __( 'Use the format MM-DD, e.g. 01-31.', 'dantian-policy-management' ),
				'scheduleLabel'          => __( 'Period schedule', 'dantian-policy-management' ),
				// F-S1-18: the document names a schedule that has since been deleted.
				'scheduleMissingOption'  => __( '(Schedule missing)', 'dantian-policy-management' ),
				'warnScheduleMissing'    => __( '⚠ Period schedule: the schedule this document used no longer exists, so acknowledgements expire after the rolling-days period until you choose another.', 'dantian-policy-management' ),
				'contentHeading'         => __( 'Content & quiz', 'dantian-policy-management' ),
				'statementCustom'        => __( 'Statement: custom', 'dantian-policy-management' ),
				'statementDefault'       => __( 'Statement: default', 'dantian-policy-management' ),
				'comprehensionOff'       => __( 'Comprehension: off', 'dantian-policy-management' ),
				// Every plural form the locale has; acknowledgement-panel.js selects one for the question count.
				'comprehensionOn'        => Plural_Forms::table(
					'ack_panel_comprehension_on',
					static function ( int $count ): string {
						/* translators: %1$d: number of questions; %2$d: passing percentage. */
						return _n( 'Comprehension: %1$d question · pass %2$d%%', 'Comprehension: %1$d questions · pass %2$d%%', $count, 'dantian-policy-management' );
					}
				),
				'editButton'             => __( 'Edit content & quiz', 'dantian-policy-management' ),
				'modalLoadFailed'        => __( 'The content & quiz editor could not be loaded. Check your connection and try again.', 'dantian-policy-management' ),
				// NV-1: version-approval discoverability prompt strings.
				'versionApprovalTitle'   => __( 'Version approval', 'dantian-policy-management' ),
				'versionApprovalOff'     => __( 'Version approval is off — new versions publish immediately.', 'dantian-policy-management' ),
				'versionApprovalEnable'  => __( 'Enable it in Settings → Features → Enable Version Approval', 'dantian-policy-management' ),
				'versionApprovalPending' => __( 'One earlier version is still awaiting sign-off — see the Version & Changelog panel.', 'dantian-policy-management' ),
			),
		);
	}

	/**
	 * F-S19-01 (D0070) — the document's stored target lists that are user lists
	 * but not published.
	 *
	 * Only a published list binds the acknowledgement audience
	 * ({@see Audience::get_user_list_member_ids()}); the document keeps the others
	 * so publishing them again restores their members. The panel shows them, ticked,
	 * with a notice that they do not count. One primed lookup of the stored IDs the
	 * label map does not already hold (the published ones); no per-list query.
	 *
	 * @param array<int|string,mixed> $stored_ids The document's stored target-list IDs.
	 * @param array<int,string>       $published  The published lists already labelled, id => title.
	 * @return array<int,array{id:int,title:string,status:string}>
	 */
	private static function unpublished_target_lists( array $stored_ids, array $published ): array {
		$ids = array_values( array_diff( array_unique( array_filter( array_map( 'absint', $stored_ids ) ) ), array_keys( $published ) ) );
		if ( array() === $ids ) {
			return array();
		}
		_prime_post_caches( $ids, false, false );

		$out = array();
		foreach ( $ids as $list_id ) {
			$list = get_post( $list_id );
			if ( ! $list instanceof \WP_Post || User_List::CPT !== $list->post_type || 'publish' === $list->post_status ) {
				continue;
			}
			$title = get_the_title( $list );
			$out[] = array(
				'id'     => (int) $list_id,
				/* translators: %d: ID of a user list that has no title. */
				'title'  => '' !== $title ? $title : sprintf( __( 'User list #%d', 'dantian-policy-management' ), $list_id ),
				'status' => 'trash' === $list->post_status ? 'trash' : 'unpublished',
			);
		}

		return $out;
	}

	/**
	 * FREE-L11 — the Acknowledgement content & quiz modal's island
	 * (`dpma-ack-content-modal-config`): the site-default quiz count and pass
	 * mark (placeholders) and its strings, the same wording as the classic box.
	 *
	 * @return array<string, mixed>
	 */
	private static function ack_content_modal_config(): array {
		$global_show    = (int) get_option( 'dpma_comprehension_show_count', Comprehension::DEFAULT_SHOW_COUNT );
		$global_passing = (int) get_option( 'dpma_comprehension_passing_pct', Comprehension::DEFAULT_PASSING_PCT );

		return array(
			'defaultShowCount'  => $global_show,
			'defaultPassingPct' => $global_passing,
			'i18n'              => array(
				'title'               => __( 'Acknowledgement content & quiz', 'dantian-policy-management' ),
				'done'                => __( 'Done', 'dantian-policy-management' ),
				'savedOnUpdate'       => __( 'Changes are saved when you update the document.', 'dantian-policy-management' ),
				'introLabel'          => __( 'Introduction/Explanatory Text', 'dantian-policy-management' ),
				'introHelp'           => __( 'Explanatory text displayed above the acknowledgement form. Supports basic HTML formatting (bold, italic, lists, links). Leave blank for default message.', 'dantian-policy-management' ),
				'statementLabel'      => __( 'Checkbox Statement Text', 'dantian-policy-management' ),
				'statementHelp'       => __( 'Custom text displayed next to the acknowledgement checkbox. Leave blank to use the default "I have read and understood this document".', 'dantian-policy-management' ),
				'quizHeading'         => __( 'Comprehension quiz', 'dantian-policy-management' ),
				'quizIntro'           => __( 'Optional. Require staff to pass a short quiz before they can acknowledge this document.', 'dantian-policy-management' ),
				'quizEnable'          => __( 'Require a passing comprehension quiz before acknowledgement', 'dantian-policy-management' ),
				'quizEnableHelp'      => __( 'When enabled, users must answer a randomised subset of the questions below correctly before the acknowledge button unlocks. Acknowledgement records will store the questions presented and the answers given.', 'dantian-policy-management' ),
				'showCountLabel'      => __( 'Questions to show per attempt', 'dantian-policy-management' ),
				/* translators: %d: site default */
				'showCountHelp'       => sprintf( __( 'Leave blank to use the site default (%d).', 'dantian-policy-management' ), $global_show ),
				'passingLabel'        => __( 'Passing score (%)', 'dantian-policy-management' ),
				/* translators: %d: site default percent */
				'passingHelp'         => sprintf( __( 'Leave blank to use the site default (%d%%).', 'dantian-policy-management' ), $global_passing ),
				'noQuestions'         => __( 'No questions yet. Add at least one question with 2–6 answer options (True/False questions have 2) and mark the correct answer.', 'dantian-policy-management' ),
				'addQuestion'         => __( 'Add question', 'dantian-policy-management' ),
				'removeQuestion'      => __( 'Remove question', 'dantian-policy-management' ),
				/* translators: {number} is replaced with the question's position in the quiz; keep the token as written. */
				'questionHeading'     => __( 'Question {number}', 'dantian-policy-management' ),
				/* translators: {number} is replaced with the question's position in the quiz; keep the token as written. */
				'questionLabel'       => __( 'Question {number} text', 'dantian-policy-management' ),
				'questionPlaceholder' => __( 'e.g. Within how many days must an incident be reported?', 'dantian-policy-management' ),
				'questionAdded'       => __( 'Question added.', 'dantian-policy-management' ),
				'questionRemoved'     => __( 'Question removed.', 'dantian-policy-management' ),
				'incompleteQuestion'  => __( 'This question is not complete yet and will not be saved: it needs question text, 2–6 options with text, and a correct answer.', 'dantian-policy-management' ),
				'typeLabel'           => __( 'Question type', 'dantian-policy-management' ),
				'typeSingle'          => __( 'Single choice', 'dantian-policy-management' ),
				'typeTrueFalse'       => __( 'True / False', 'dantian-policy-management' ),
				'typeMulti'           => __( 'Multiple correct', 'dantian-policy-management' ),
				'optionLabel'         => Meta_Fields::option_label_template(),
				'optionCorrectLabel'  => Meta_Fields::option_correct_label_template(),
				'optionPlaceholder'   => __( 'Option text', 'dantian-policy-management' ),
				'optionTrue'          => _x( 'True', 'comprehension quiz answer option', 'dantian-policy-management' ),
				'optionFalse'         => _x( 'False', 'comprehension quiz answer option', 'dantian-policy-management' ),
				'addOption'           => __( 'Add option', 'dantian-policy-management' ),
				'removeOption'        => Meta_Fields::remove_option_label_template(),
				'hintTrueFalse'       => __( 'Two predefined options. Select the correct one.', 'dantian-policy-management' ),
				'hintMultiChoice'     => __( 'Check every option that is correct. Use Add option or × to adjust options (2–6).', 'dantian-policy-management' ),
				'hintSingleChoice'    => __( 'Select the radio next to the correct answer. Use Add option or × to adjust options (2–6).', 'dantian-policy-management' ),
			),
		);
	}

	/**
	 * Whether the acknowledgement sidebar module has anything to show.
	 *
	 * It shows the acknowledgement panel while the acknowledgement system is on,
	 * and the version-approval prompt to an administrator while version approval
	 * is still off (the prompt is data-less for everyone else, so there is
	 * nothing to load it for).
	 *
	 * @param bool                     $ack_enabled      Whether `dpma_enable_ack_system` is on.
	 * @param array<string,mixed>|null $version_approval The version-approval prompt state; null when the user cannot act on it.
	 * @return bool
	 */
	private static function ack_panel_needed( bool $ack_enabled, ?array $version_approval ): bool {
		return $ack_enabled || ( null !== $version_approval && empty( $version_approval['enabled'] ) );
	}

	/**
	 * Queue the JSON data island for the Governance sidebar panel (R-03).
	 *
	 * The panel is a Script Module: it cannot read PHP data or translate
	 * strings itself, so option lists (owner titles + the users assigned to
	 * them, audience roles, confidentiality / risk / status options, documents
	 * that can supersede this one), the risk → review-cycle matrix and the
	 * PHP-translated strings — the same labels as the classic boxes — are
	 * shipped here and read via getConfig( 'dpma-governance-panel-config' ).
	 *
	 * @param array<string,string> $roles Role slug => translated role name.
	 */
	private function print_governance_panel_config( array $roles ): void {
		$editing_post = get_post();
		$meta_fields  = Meta_Fields::instance();

		$owner_titles      = array();
		$owner_roles       = get_option( 'dpma_document_owner_roles', array() );
		$owner_assignments = get_option( 'dpma_document_owner_assignments', array() );
		if ( is_array( $owner_roles ) ) {
			// One users query for every assignee instead of one get_userdata() per owner title.
			if ( is_array( $owner_assignments ) && array() !== $owner_assignments ) {
				cache_users( array_values( array_unique( array_filter( array_map( 'absint', $owner_assignments ) ) ) ) );
			}
			foreach ( $owner_roles as $owner_slug => $owner_label ) {
				$assigned_id    = ( is_array( $owner_assignments ) && isset( $owner_assignments[ $owner_slug ] ) ) ? absint( $owner_assignments[ $owner_slug ] ) : 0;
				$assigned_user  = $assigned_id ? get_userdata( $assigned_id ) : false;
				$owner_titles[] = array(
					'value'    => (string) $owner_slug,
					'label'    => (string) $owner_label,
					// XD-php-015 — display_name is stored entity-encoded; the panel writes textContent.
					'assignee' => $assigned_user ? Json_Text::plain( (string) $assigned_user->display_name ) : '',
				);
			}
		}

		// A list, not an id-keyed object: JSON object integer keys are
		// re-ordered numerically by JS engines, losing the title order.
		$supersede_candidates = array();
		if ( $editing_post ) {
			foreach ( $meta_fields->supersede_candidates( (int) $editing_post->ID ) as $doc_id => $doc_title ) {
				$supersede_candidates[] = array(
					'value' => (int) $doc_id,
					'label' => $doc_title,
				);
			}
		}

		// The stored Superseded By link when the candidate list lacks it (capped,
		// published-only): without an option the select would show blank (F-S40-01).
		$superseded_known = array();
		if ( $editing_post ) {
			foreach ( $meta_fields->supersede_linked_outside_candidates( (int) $editing_post->ID ) as $doc_id => $doc_title ) {
				$superseded_known[] = array(
					'value' => (int) $doc_id,
					'label' => $doc_title,
				);
			}
		}

		$related_known = array();
		if ( $editing_post ) {
			$candidate_ids = array_column( $supersede_candidates, 'value' );
			$outside_ids   = array_diff( Related_Documents::get_ids( (int) $editing_post->ID ), $candidate_ids );
			// D-2 (F-S20-04) — a linked document the viewer may not see keeps its
			// row (dropping it would unlink it on the next save) with a masked
			// title; titles are plain text for the panel's textContent.
			foreach ( Visibility::instance()->titles_for_viewer( $outside_ids ) as $related_id => $related_title ) {
				$related_known[] = array(
					'value' => $related_id,
					'label' => $related_title,
				);
			}
		}

		// Value => label map to the {value, label} list SelectControl takes.
		$to_options = static function ( array $map ): array {
			$options = array();
			foreach ( $map as $value => $label ) {
				$options[] = array(
					'value' => (string) $value,
					'label' => $label,
				);
			}
			return $options;
		};

		$governance_config = array(
			'roles'               => $roles,
			// FREE-H3 — the levels on which an empty Target Audience means "editors only".
			'failClosedLevels'    => Visibility::FAIL_CLOSED_LEVELS,
			// The Version & Changelog panel (the "Effective date & scheduling" target)
			// is enqueued only when versioning is on: same option, same default.
			'versioningEnabled'   => (bool) get_option( 'dpma_enable_versioning', true ),
			'ownerTitles'         => $owner_titles,
			'ownerSettingsUrl'    => esc_url_raw( admin_url( 'admin.php?page=dpma-settings&tab=users' ) ),
			'riskCycleMatrix'     => $meta_fields->risk_review_cycle_matrix(),
			'supersedeCandidates' => $supersede_candidates,
			'supersededKnown'     => $superseded_known,
			// The Superseded By list is capped: say so under the select.
			'supersedeTruncated'  => $editing_post ? $meta_fields->supersede_candidates_truncated( (int) $editing_post->ID ) : false,
			// Related documents panel: cap, and titles for linked
			// documents outside the candidate list (so they are not "#ID").
			'relatedMax'          => Related_Documents::MAX,
			'relatedKnown'        => $related_known,
			'confidentialityOptions' => $to_options(
				array(
					''             => __( '— Unclassified —', 'dantian-policy-management' ),
					'public'       => __( 'Public', 'dantian-policy-management' ),
					'internal'     => __( 'Internal Use', 'dantian-policy-management' ),
					'confidential' => __( 'Confidential', 'dantian-policy-management' ),
					'restricted'   => __( 'Restricted', 'dantian-policy-management' ),
				)
			),
			'riskOptions'         => $to_options(
				array(
					''         => __( '— Unrated —', 'dantian-policy-management' ),
					'low'      => __( 'Low', 'dantian-policy-management' ),
					'medium'   => __( 'Medium', 'dantian-policy-management' ),
					'high'     => __( 'High', 'dantian-policy-management' ),
					'critical' => __( 'Critical', 'dantian-policy-management' ),
				)
			),
			'statusOptions'       => $to_options(
				array(
					'active'     => __( 'Active', 'dantian-policy-management' ),
					'superseded' => __( 'Superseded (replaced by a newer document)', 'dantian-policy-management' ),
					'archived'   => __( 'Archived (retired, no replacement)', 'dantian-policy-management' ),
				)
			),
			'i18n'                => array(
				'panelTitle'                 => __( 'Governance', 'dantian-policy-management' ),
				'ownerLabel'                 => __( 'Document Owner', 'dantian-policy-management' ),
				'ownerPlaceholder'           => __( '— Select Owner —', 'dantian-policy-management' ),
				/* translators: %s: display name of the user assigned to the selected owner title. */
				'ownerAssignedTo'            => __( 'Assigned to: %s', 'dantian-policy-management' ),
				'ownerLocked'                => __( 'Only the document owner or an administrator can change the owner: it decides who approves changes, and your changes need approval.', 'dantian-policy-management' ),
				'noOwnerTitles'              => __( 'No owner titles configured.', 'dantian-policy-management' ),
				'addOwnerTitles'             => __( 'Add them under User Management', 'dantian-policy-management' ),
				'confidentialityLabel'       => __( 'Confidentiality', 'dantian-policy-management' ),
				'confidentialityHelp'        => __( 'Public: anyone. Internal and Unclassified: every signed-in user. Restricted and Confidential: only the Target Audience roles, plus administrators, auditors and people who can edit it; with no Target Audience, only those people.', 'dantian-policy-management' ),
				'audienceLabel'              => __( 'Target Audience (Roles)', 'dantian-policy-management' ),
				// FREE-H3 — the effective-viewer readout under the Target Audience,
				// computed by the rule Visibility::empty_audience_admits() applies.
				'visibleEveryone'            => __( 'Visible to: everyone, signed in or not', 'dantian-policy-management' ),
				'visibleSignedIn'            => __( 'Visible to: every signed-in user', 'dantian-policy-management' ),
				'visibleEditorsOnly'         => __( 'Visible to: administrators, auditors and editors of this document only — no Target Audience set', 'dantian-policy-management' ),
				/* translators: %s: list of role names, already joined in the reader's language. */
				'visibleRoles'               => __( 'Visible to: %s, plus administrators, auditors and editors of this document', 'dantian-policy-management' ),
				'visibilitySaveWarning'      => __( 'This Restricted or Confidential document has no Target Audience, so only administrators, auditors and the people who can edit it can open it. Choose Target Audience roles in the Governance panel to let staff read it.', 'dantian-policy-management' ),
				'visibilityPrePublishTitle'  => __( 'Who can open this document', 'dantian-policy-management' ),
				/* translators: %s: key of a user role that has been deleted from the site but is still on this document. */
				'deletedRole'                => __( '%s (deleted role)', 'dantian-policy-management' ),
				'riskLabel'                  => __( 'Risk Rating', 'dantian-policy-management' ),
				'riskHelp'                   => __( 'Risk classification for this document. Suggests the review cycle below and groups compliance reporting by tier.', 'dantian-policy-management' ),
				'reviewCycleLabel'           => __( 'Review Cycle (days)', 'dantian-policy-management' ),
				// Every plural form the locale has; governance-panel.js selects one for the suggested cycle.
				'riskCycleHintPlural'        => Plural_Forms::table(
					'governanceRiskCycleHint',
					static function ( int $count ): string {
						/* translators: {count} is replaced client-side with the suggested review-cycle length in days; keep the token as written. */
						return _n( '(suggested by risk: {count} day)', '(suggested by risk: {count} days)', $count, 'dantian-policy-management' );
					}
				),
				'nextReviewLabel'            => __( 'Next Review Date', 'dantian-policy-management' ),
				'nextReviewHelp'             => __( 'When set, periodic review reminders are sent to the assigned owner before this date.', 'dantian-policy-management' ),
				'statusLabel'                => __( 'Lifecycle', 'dantian-policy-management' ),
				'statusHelp'                 => __( 'Superseded and Archived documents leave active compliance: they are removed from the default hub and search, stop generating acknowledgement requirements, no longer gate pages, and are excluded from compliance KPIs. They stay reachable by direct link with a status banner.', 'dantian-policy-management' ),
				'supersededNeedsReplacement' => __( 'Superseded requires a replacing document — choose one under "Superseded By" below, or use Archived if nothing replaces this document.', 'dantian-policy-management' ),
				'supersededDateLabel'        => __( 'Superseded Date', 'dantian-policy-management' ),
				'supersededByLabel'          => __( 'Superseded By', 'dantian-policy-management' ),
				'supersededByPlaceholder'    => __( '— Select Document —', 'dantian-policy-management' ),
				'supersededByHelp'           => __( 'Link to the document that replaces this one.', 'dantian-policy-management' ),
				'supersededByTruncated'      => $meta_fields->supersede_truncated_notice(),
				'portalOrderLabel'           => __( 'Portal order', 'dantian-policy-management' ),
				'portalOrderHelp'            => __( 'Controls the reading order within the Docs Portal ([dpma_docs]). Use steps of 10 (0, 10, 20…) to leave room for new documents.', 'dantian-policy-management' ),
				'effectiveNote'              => __( 'Effective From and update scheduling are set in the Version & Changelog panel.', 'dantian-policy-management' ),
				'effectiveButton'            => __( 'Effective date & scheduling', 'dantian-policy-management' ),
				'effectiveUnavailable'       => __( 'You cannot change the effective date of this document.', 'dantian-policy-management' ),
				'relatedPanelTitle'          => __( 'Related documents', 'dantian-policy-management' ),
				'relatedHelp'                => __( 'Published documents readers should see next. Readers see them below the document and in its PDF, filtered to what each reader may see.', 'dantian-policy-management' ),
				'relatedEmpty'               => __( 'No related documents yet.', 'dantian-policy-management' ),
				'relatedAddLabel'            => __( 'Add a related document', 'dantian-policy-management' ),
				// The cap is the server constant Related_Documents::MAX, so the sentence is formed here
				// with the right plural form and the script prints it as it arrives.
				'relatedMaxReached'          => sprintf(
					/* translators: %d: maximum number of related documents. */
					_n( 'This document already lists the maximum of %d related document.', 'This document already lists the maximum of %d related documents.', Related_Documents::MAX, 'dantian-policy-management' ),
					Related_Documents::MAX
				),
				'relatedTruncated'           => $meta_fields->related_truncated_notice(),
				'relatedRemove'              => __( 'Remove', 'dantian-policy-management' ),
				/* translators: %s: title of a related document. */
				'relatedRemoveLabel'         => __( 'Remove %s', 'dantian-policy-management' ),
				/* translators: %s: title of a related document. */
				'relatedAdded'               => __( '%s added to related documents.', 'dantian-policy-management' ),
				/* translators: %s: title of a related document. */
				'relatedRemoved'             => __( '%s removed from related documents.', 'dantian-policy-management' ),
				/* translators: %d: document ID. */
				'relatedUnknown'             => __( 'Document #%d', 'dantian-policy-management' ),
			),
		);

		add_action(
			'admin_print_footer_scripts',
			static function () use ( $governance_config ) {
				Json_Island::print( 'dpma-governance-panel-config', $governance_config );
			},
			5
		);
	}

	/**
	 * F-DUALITY editor nudge: warn on the document edit screen when the
	 * current document has no term in the document_category taxonomy.
	 *
	 * `[dpma_hub]` / `[dpma_kb]` group each type tab's documents into
	 * document_category boxes (see Shortcodes_Hub_Trait::render_hub()); a
	 * document with no category term is listed under "No category" in its
	 * type's tab, and a category groups it with related documents. This is
	 * read-only: it never auto-assigns a category, which would be an unsafe
	 * mutation of a governance document's classification.
	 */
	public function maybe_show_missing_category_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base || $screen->post_type !== $this->document_cpt ) {
			return;
		}

		$post_id = Request::get_id( 'post' );
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post || ! in_array( $post->post_status, array( 'publish', 'pending' ), true ) ) {
			return;
		}

		$category_tax = Content_Keys::document_category();
		if ( ! taxonomy_exists( $category_tax ) || has_term( '', $category_tax, $post_id ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html__( 'This document has no Category, so the Document Hub lists it under “No category” in its type\'s tab. Assign a Category to group it with related documents.', 'dantian-policy-management' )
		);
	}

	/**
	 * OOS-05: name a content key another plugin or theme re-registered over this plugin's.
	 *
	 * WordPress replaces the object for a key without a word when a later
	 * register_post_type() / register_taxonomy() call reuses it, so the capabilities, visibility rules and menu this plugin registered for
	 * it may stop applying. {@see self::registered_by_plugin()} answers from the live
	 * object, so a key the plugin recorded but no longer holds is exactly that case.
	 * Shown to administrators on the Plugins screen, the plugin's own admin pages and
	 * its content types' screens only; computed per request, nothing is stored.
	 */
	public function maybe_show_overwritten_type_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || ! $this->is_overwrite_notice_screen( $screen->id, $screen->post_type ) ) {
			return;
		}

		foreach ( self::$registered_here as $kind => $keys ) {
			foreach ( array_keys( $keys ) as $slug ) {
				$slug = (string) $slug;
				if ( self::registered_by_plugin( $kind, $slug ) ) {
					continue;
				}

				printf(
					'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
					esc_html(
						sprintf(
							/* translators: %s: content type or taxonomy key, for example dpma_document. */
							__( '“%s” was registered again by another plugin or theme, so this plugin\'s capabilities and visibility rules may not apply to it.', 'dantian-policy-management' ),
							$slug
						)
					)
				);
			}
		}
	}

	/**
	 * Whether the admin screen is one where the overwritten-type notice belongs.
	 *
	 * @param string $screen_id Current screen id.
	 * @param string $post_type Current screen post type ('' for none).
	 * @return bool
	 */
	private function is_overwrite_notice_screen( string $screen_id, string $post_type ): bool {
		return 'plugins' === $screen_id
			|| str_contains( $screen_id, 'page_dpma-' )
			|| in_array( $post_type, array( $this->document_cpt, $this->faq_cpt ), true );
	}
}
