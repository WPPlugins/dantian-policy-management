<?php
/**
 * Shortcodes Manager
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-shortcodes-hub.php';
require_once __DIR__ . '/trait-shortcodes-documents.php';
require_once __DIR__ . '/trait-shortcodes-faqs.php';
require_once __DIR__ . '/trait-shortcodes-acknowledgements.php';
require_once __DIR__ . '/trait-shortcodes-user-views.php';
require_once __DIR__ . '/trait-shortcodes-approvals.php';
require_once __DIR__ . '/trait-shortcodes-saved-items.php';
require_once __DIR__ . '/trait-shortcodes-docsite.php';

/**
 * Class Shortcodes
 *
 * Registers and handles all frontend shortcodes.
 */
class Shortcodes {


	use Shortcodes_Hub_Trait;
	use Shortcodes_Documents_Trait;
	use Shortcodes_Faqs_Trait;
	use Shortcodes_Acknowledgements_Trait;
	use Shortcodes_User_Views_Trait;
	use Shortcodes_Approvals_Trait;
	use Shortcodes_Saved_Items_Trait;
	use Shortcodes_Docsite_Trait;

	/**
	 * Singleton instance
	 *
	 * @var Shortcodes|null
	 */
	private static ?Shortcodes $instance = null;

	/**
	 * Option name storing the hub-cache version int. Bumped by
	 * invalidate_hub_count_cache() to invalidate all hub transients in
	 * O(1) instead of `LIKE`-DELETE table scans (M-4, perf audit
	 * 2026-05-06).
	 */
	private const HUB_CACHE_VERSION_OPTION = 'dpma_hub_cache_version';

	/**
	 * Get singleton instance
	 *
	 * @return Shortcodes
	 */
	public static function instance(): Shortcodes {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		// Every shortcode is registered through one wrapper, so each output is
		// exactly one plugin surface (wrap_surface()). The opt-in dark layer
		// keys off that single class instead of a hand-kept list of roots,
		// which used to miss the early-return fragments (a bare
		// `p.dpma-no-results`, a login gate) and left them on the host page.
		$shortcodes = array(
			'dpma_hub'                   => 'render_hub',
			'dpma_search'                => 'render_search',
			'dpma_documents'             => 'render_documents',
			'dpma_kb'                    => 'render_kb',
			'dpma_faqs'                  => 'render_faqs',
			'dpma_faq'                   => 'render_single_faq',
			'dpma_my_acknowledgements'   => 'render_my_acknowledgements',
			'dpma_compliance_report'     => 'render_compliance_report',
			'dpma_user_acknowledgements' => 'render_user_acknowledgements',
			'dpma_pending_approvals'     => 'render_pending_approvals',
			'dpma_compliance_progress'   => 'render_compliance_progress',
			'dpma_bookmarks'             => 'render_bookmarks',
			'dpma_saved_searches'        => 'render_saved_searches',
			'dpma_docs'                  => 'render_docs',
		);
		foreach ( $shortcodes as $tag => $method ) {
			add_shortcode(
				$tag,
				// Every render_*() takes only the attribute array. WordPress passes
				// `''` (not an array) for a bare `[tag]`, which the typed renderers
				// would reject with a TypeError, so normalise it here once.
				function ( $atts = array() ) use ( $method ): string {
					$atts = is_array( $atts ) ? $atts : array();
					return self::wrap_surface( (string) $this->{$method}( $atts ) );
				}
			);
		}

		// AJAX handler for loading user acknowledgements
		add_action( 'wp_ajax_dpma_load_user_acknowledgements', array( $this, 'ajax_load_user_acknowledgements' ) );

		// AJAX handlers for frontend pending approval actions.
		add_action( 'wp_ajax_dpma_frontend_approve_version', array( $this, 'ajax_frontend_approve_version' ) );
		add_action( 'wp_ajax_dpma_frontend_reject_version', array( $this, 'ajax_frontend_reject_version' ) );
		// F-S8-05: the same decisions as real form posts, so approving works without JavaScript.
		add_action( 'admin_post_dpma_frontend_approve_version', array( $this, 'post_frontend_approve_version' ) );
		add_action( 'admin_post_dpma_frontend_reject_version', array( $this, 'post_frontend_reject_version' ) );

		// Invalidate the hub, KB and portal caches when a document is published, edited while
		// published, unpublished or trashed. S56-01: wp_after_insert_post, not save_post: it runs
		// after the terms and meta are written, and it hands over the previous status, so a draft,
		// auto-draft or autosave stops stranding every cached listing (every cached reader is
		// `post_status => publish`) while publish to draft still does.
		add_action( 'wp_after_insert_post', array( $this, 'invalidate_caches_after_insert' ), 10, 4 );
		add_action( 'trashed_post', array( $this, 'invalidate_hub_count_cache' ), 10, 1 );
		// A document deleted outright leaves 'publish' with no transition, and a deleted category
		// or type leaves the cached document map naming a term the hub no longer has. deleted_post,
		// not before_delete_post: a render in between would re-cache the ID under the new version.
		add_action( 'deleted_post', array( $this, 'invalidate_hub_after_delete' ), 10, 2 );
		add_action( 'delete_term', array( $this, 'invalidate_hub_on_listing_term_delete' ), 10, 3 );

		// F28-05b — the hub/KB caches hold guest buckets built under the OBS-1
		// setting; turning it on (first save is add_option, later ones are
		// update_option) must strand them, or guests keep the cached listing.
		add_action( 'add_option_dpma_hide_documents_from_guests', array( __CLASS__, 'bump_hub_cache_version' ), 10, 0 );
		add_action( 'update_option_dpma_hide_documents_from_guests', array( __CLASS__, 'bump_hub_cache_version' ), 10, 0 );

		// 2E-006: tell the author about misconfigured required-attribute
		// shortcodes ([dpma_docs] without tag=, [dpma_faq] without id=) at
		// authoring time, instead of a visitor finding a blank published
		// page. Meta-only — never rewrites the post, so this cannot re-enter
		// save_post (see trait-shortcodes-docsite.php::check_required_shortcode_attributes()).
		add_action( 'save_post', array( $this, 'check_required_shortcode_attributes' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'maybe_show_shortcode_config_notice' ) );

		// Invalidate portal nav caches when documents are saved or their tags change.
		//
		// F2-01 — a save hook alone was not enough coverage.
		// wp_trash_post() does NOT fire save_post, so a trashed document's
		// cached snapshot kept serving its full body at the portal URL for up
		// to the 12-hour TTL. untrashed_post and deleted_post have the mirror
		// problem. The hub cache next door already hooks both save and trash
		// (:95-96); the portal only ever hooked save. S56-01: the save is now the shared
		// wp_after_insert_post binding above, which bumps the portal version too.
		add_action( 'trashed_post', array( $this, 'invalidate_portal_cache' ), 10, 1 );
		add_action( 'untrashed_post', array( $this, 'invalidate_portal_cache' ), 10, 1 );
		// before_delete_post, not deleted_post: invalidate_portal_cache()
		// resolves the post to confirm it is a document, and by deleted_post
		// the row is gone so get_post() returns null and the guard bails.
		add_action( 'before_delete_post', array( $this, 'invalidate_portal_cache' ), 10, 1 );
		add_action( 'set_object_terms', array( $this, 'invalidate_portal_cache_on_term_change' ), 10, 6 );

		// F4-05 — bind portal-type invalidation to the DATA, not to handlers.
		//
		// `[dpma_docs]` membership is filtered by the `_dpma_docs_type` term
		// meta, and the portal transients are keyed by dpma_portal_type_version.
		// Only handle_edit_document_type() bumped that version:
		// handle_add_document_type() writes _dpma_docs_type = '1' without
		// bumping, and handle_delete_document_type() removes a type without
		// bumping. So ticking "Show in Docs Portal" on a NEW type, or deleting
		// one, left the portal serving stale membership until the 12-hour TTL
		// expired.
		//
		// Hooking the meta and term events instead of adding a third manual call
		// closes it for every writer — the settings screen, the native taxonomy
		// screen, WP-CLI, a bulk import — rather than only the three handlers
		// that exist today. Same key-guarded meta-hook pattern the plugin
		// already uses for the dpma_ack_required cache (DECISIONS 2026-06-14).
		//
		// F-S21-02 — the premise above no longer holds for the TERM events: the portal
		// transient holds an ID list per tag slug and the type filter runs per request
		// after it, so invalidate_portal_cache_on_type_term() now answers for the tag
		// taxonomy only. The events stay bound (a tag term is a tag term).
		add_action( 'added_term_meta', array( $this, 'invalidate_portal_cache_on_type_meta' ), 10, 4 );
		add_action( 'updated_term_meta', array( $this, 'invalidate_portal_cache_on_type_meta' ), 10, 4 );
		add_action( 'deleted_term_meta', array( $this, 'invalidate_portal_cache_on_type_meta' ), 10, 4 );
		add_action( 'created_term', array( $this, 'invalidate_portal_cache_on_type_term' ), 10, 3 );
		add_action( 'delete_term', array( $this, 'invalidate_portal_cache_on_type_term' ), 10, 3 );
		// F-S46-02 — the same handler answers for the portal TAG taxonomy: a slug edit changes the
		// portal URL key, and a tag removed from a document without saving it (a term screen,
		// WP-CLI) is a relationship removal, which none of the hooks above sees.
		add_action( 'edited_term', array( $this, 'invalidate_portal_cache_on_type_term' ), 10, 3 );
		add_action( 'deleted_term_relationships', array( $this, 'invalidate_portal_cache_on_type_term' ), 10, 3 );

		// Portal rewrite rules: register query var, add rules on init, flush when map changes.
		add_filter( 'query_vars', array( $this, 'register_portal_query_vars' ) );
		add_action( 'init', array( $this, 'register_portal_rewrite_rules' ) );
		add_action( 'init', array( $this, 'maybe_flush_portal_rewrite_rules' ), 20 );

		// Rebuild portal page map when a page containing [dpma_docs] is saved.
		add_action( 'save_post_page', array( $this, 'update_portal_page_map_on_save' ), 10, 1 );

		// Keep the portal map in sync with a page's publish status even when it
		// changes outside a normal save (scheduled publish, trash, quick edit) —
		// the load-bearing replacement for the per-`init` post_status check
		// removed from register_portal_rewrite_rules() (perf fix).
		add_action( 'transition_post_status', array( $this, 'handle_portal_page_status_transition' ), 10, 3 );

		// Set browser tab title to document title when viewing a portal document.
		add_filter( 'pre_get_document_title', array( $this, 'portal_document_title' ) );

		// Admin: portal category ordering field on the document category taxonomy screen.
		if ( is_admin() ) {
			$this->register_portal_category_order_admin_hooks();
		}
	}

	/**
	 * Mark one shortcode output as a plugin surface.
	 *
	 * The opt-in dark layer (assets/css/frontend-dark-mode.css) remaps its
	 * colour tokens, paints its ground and applies its link/heading ink only
	 * inside `.dpma-surface`, so every branch of every shortcode — populated
	 * views and early-return fragments alike — is covered by construction.
	 * Empty output stays empty, so no painted box appears where a shortcode
	 * prints nothing. In light mode the wrapper is an unstyled block.
	 *
	 * @param string $html Shortcode output.
	 * @return string The output wrapped in one surface element, or '' unchanged.
	 */
	private static function wrap_surface( string $html ): string {
		return '' === trim( $html ) ? $html : '<div class="dpma-surface">' . $html . '</div>';
	}
}
