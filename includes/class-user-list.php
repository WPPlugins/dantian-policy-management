<?php
/**
 * User List CPT — saved-selector distribution lists for ack assignment.
 *
 * Implements G15 from the strategic positioning audit: an admin-managed
 * named list of user IDs (e.g. "FY26 Onboarding Cohort") that can be
 * targeted by per-document acknowledgement settings alongside WP roles.
 *
 * Architecture (per AID-1 / AID-2 in DECISIONS 2026-04-30):
 *  - Stored as a CPT (`dpma_user_list`) — first-class admin surface, no
 *    new tables. The CPT is not exposed in REST (`show_in_rest` is false):
 *    the member set is written only by the editor screen's own save handler.
 *  - Members stored as a sanitised int array in post meta
 *    `dpma_user_list_members`.
 *  - Capabilities are the ones WordPress derives from the CPT's
 *    `capability_type` (`edit_dpma_user_list(s)`, `delete_dpma_user_list(s)`,
 *    `publish_dpma_user_lists` …), granted to administrators; the auditor
 *    role gets the read-only subset (`read_dpma_user_list`,
 *    `read_private_dpma_user_lists`). See {@see User_List::get_full_caps()}
 *    and {@see User_List::get_read_caps()}.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Class User_List
 */
class User_List {

	public const CPT             = 'dpma_user_list';
	public const META_MEMBERS    = Privacy_Registry::META_USER_LIST_MEMBERS; // A personal-data store: see the registry.
	// CAP_MANAGE_ANY is the plural primitive for general "can this user manage
	// user lists at all" checks with no post in hand (e.g. a Settings section
	// header). The singular per-post meta caps (edit_dpma_user_list and
	// read_dpma_user_list) are resolved by map_meta_cap against a specific post
	// id, so check them only where a post is in scope, with the literal cap
	// name: checking one without a post id triggers a map_meta_cap
	// _doing_it_wrong notice ("edit_post must be checked against a post").
	public const CAP_MANAGE_ANY  = 'edit_dpma_user_lists';
	public const NONCE_ACTION    = 'dpma_user_list_save';
	public const NONCE_FIELD     = 'dpma_user_list_nonce';

	/**
	 * The one hidden form field that carries the whole member set as a JSON
	 * array of user IDs. The table rows are display only: a list of thousands of
	 * members would otherwise POST thousands of form variables and silently lose
	 * the tail past PHP's max_input_vars.
	 */
	public const MEMBERS_FIELD = 'dpma_user_list_members_json';

	/**
	 * The search box's form name: the no-JS add path. Without JavaScript the
	 * box takes comma-separated usernames or email addresses, each resolved by
	 * an exact match on save. user-list.js removes the name when it takes over,
	 * so search text is never submitted as an add.
	 */
	public const ADD_FIELD = 'dpma_user_list_add';

	/**
	 * Each server-rendered row's Remove submit button: the no-JS remove path.
	 * Only the clicked button is submitted, so the field is one user ID.
	 * user-list.js prevents the submit and removes the row client-side.
	 */
	public const REMOVE_FIELD = 'dpma_user_list_remove';

	/**
	 * Member rows printed in the editor. Members past this are kept (they are in
	 * the JSON field) and counted in a visible note.
	 */
	public const MEMBER_DISPLAY_LIMIT = 200;

	/**
	 * Redirect_Notice screen prefix for the editor of one list (the list's post ID follows).
	 */
	public const NOTICE_SCREEN_PREFIX = 'user_list_members_';

	/**
	 * Redirect_Notice code: additions were left out of a save because the editor lacks `list_users`.
	 */
	public const NOTICE_ADD_DENIED = 'add_denied';

	/**
	 * Most user lists the ack panel offers; the panel says when there are more.
	 */
	public const LIST_LIMIT = 200;

	/**
	 * Singleton instance.
	 *
	 * @var User_List|null
	 */
	private static ?User_List $instance = null;

	public static function instance(): User_List {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'save_post_' . self::CPT, array( $this, 'save_members' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'edit_form_top', array( $this, 'render_settings_return_link' ) );
	}

	/**
	 * Register the User List custom post type.
	 *
	 * Visible only to users holding the CPT's own capabilities. It has no menu
	 * entry of its own (`show_in_menu` is false): the lists are reached from
	 * Settings → User Management, which links to the standard list and edit
	 * screens. Not exposed in REST.
	 */
	public function register_post_type(): void {
		$labels = array(
			'name'               => _x( 'User Lists', 'post type general name', 'dantian-policy-management' ),
			'singular_name'      => _x( 'User List', 'post type singular name', 'dantian-policy-management' ),
			'menu_name'          => __( 'User Lists', 'dantian-policy-management' ),
			'add_new'            => __( 'Add New', 'dantian-policy-management' ),
			'add_new_item'       => __( 'Add New User List', 'dantian-policy-management' ),
			'edit_item'          => __( 'Edit User List', 'dantian-policy-management' ),
			'new_item'           => __( 'New User List', 'dantian-policy-management' ),
			'view_item'          => __( 'View User List', 'dantian-policy-management' ),
			'search_items'       => __( 'Search User Lists', 'dantian-policy-management' ),
			'not_found'          => __( 'No user lists found', 'dantian-policy-management' ),
			'not_found_in_trash' => __( 'No user lists in trash', 'dantian-policy-management' ),
		);

		// Auto-generated CPT cap pattern (no custom `capabilities` map).
		// `capability_type` derives the per-CPT primitive caps WP will
		// check at the menu / list / edit / delete points; we grant
		// those caps to roles in {@see Activator::create_capabilities()}.
		// We deliberately avoid naming a custom cap that collides with
		// any cap_type-mapped value — collisions cause WP's
		// map_meta_cap() to recurse to `do_not_allow` (verified during
		// G15 implementation).
		//
		// `show_in_menu = false` hides the CPT's auto-submenu under the
		// Dantian Policy Management top-level. Discovery + entry happens through the
		// "User Lists" section in Policy Management → Settings → User Management
		// (see Settings::render_user_lists_section()); that section
		// links to `edit.php?post_type=dpma_user_list` and `post-new.php?
		// post_type=dpma_user_list` so the standard CPT edit/list screens
		// remain the underlying CRUD surface.
		register_post_type(
			self::CPT,
			array(
				'labels'              => $labels,
				'public'              => false,
				'show_ui'             => true,
				'show_in_menu'        => false,
				'show_in_rest'        => false,
				'capability_type'     => array( 'dpma_user_list', 'dpma_user_lists' ),
				'map_meta_cap'        => true,
				'supports'            => array( 'title' ),
				'has_archive'         => false,
				'rewrite'             => false,
				'exclude_from_search' => true,
			)
		);
	}

	/**
	 * The full primitive cap set generated by WP for the
	 * `dpma_user_list` / `dpma_user_lists` capability_type. Granted en
	 * masse to admin in {@see Activator::create_capabilities()}; a
	 * read-only subset goes to the auditor role.
	 *
	 * @return string[]
	 */
	public static function get_full_caps(): array {
		return array(
			'edit_dpma_user_list',
			'read_dpma_user_list',
			'delete_dpma_user_list',
			'edit_dpma_user_lists',
			'edit_others_dpma_user_lists',
			'publish_dpma_user_lists',
			'read_private_dpma_user_lists',
			'delete_dpma_user_lists',
			'delete_private_dpma_user_lists',
			'delete_published_dpma_user_lists',
			'delete_others_dpma_user_lists',
			'edit_private_dpma_user_lists',
			'edit_published_dpma_user_lists',
		);
	}

	/**
	 * Read-only subset for the auditor role.
	 *
	 * @return string[]
	 */
	public static function get_read_caps(): array {
		return array(
			'read_dpma_user_list',
			'read_private_dpma_user_lists',
		);
	}

	/**
	 * Show a "← Back to Settings → User Management" link at the top of the
	 * User List add/edit screen. `edit_form_top` fires for the classic
	 * editor of every post type, so scope to this CPT before rendering
	 * (@see wp-admin/edit-form-advanced.php `do_action( 'edit_form_top', $post )`).
	 *
	 * RF-10: the "Add New User List" link from Settings → User Management
	 * had no route back to the tab it was launched from.
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_settings_return_link( \WP_Post $post ): void {
		if ( self::CPT !== $post->post_type ) {
			return;
		}
		printf(
			'<p class="dpma-user-list-return-link dpma-admin-root"><a href="%1$s">%2$s</a></p>',
			esc_url( admin_url( 'admin.php?page=dpma-settings&tab=users' ) ),
			esc_html__( '← Back to Settings → User Management', 'dantian-policy-management' )
		);
	}

	/**
	 * Register the Members meta box on the User List edit screen.
	 */
	public function register_meta_box(): void {
		add_meta_box(
			'dpma_user_list_members_box',
			__( 'Members', 'dantian-policy-management' ),
			array( $this, 'render_members_meta_box' ),
			self::CPT,
			'normal',
			'high'
		);
	}

	/**
	 * Render the member-management meta box.
	 *
	 * Shows current members (the first MEMBER_DISPLAY_LIMIT, with a note
	 * counting the rest) with remove buttons + a search input that adds users
	 * via REST `wp/v2/users?search=`. A single hidden JSON field carries the
	 * full member set for form submission. Without JavaScript the search input
	 * takes usernames or emails to add (ADD_FIELD) and each Remove button
	 * submits the form with its member's ID (REMOVE_FIELD); save_members()
	 * applies both to the JSON set.
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_members_meta_box( \WP_Post $post ): void {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		$members = $this->get_members( $post->ID );
		$shown   = array_slice( $members, 0, self::MEMBER_DISPLAY_LIMIT );
		$hidden  = count( $members ) - count( $shown );
		$notice  = Redirect_Notice::take( self::NOTICE_SCREEN_PREFIX . $post->ID, array( self::NOTICE_ADD_DENIED ) );
		?>
		<div class="dpma-user-list-members dpma-admin-root" data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>" data-hidden-count="<?php echo esc_attr( (string) $hidden ); ?>">
			<?php if ( null !== $notice ) : ?>
				<?php $refused = max( 1, absint( $notice['args']['count'] ?? 1 ) ); ?>
				<div class="notice notice-warning inline dpma-user-list-notice" role="status">
					<p>
						<?php
						printf(
							/* translators: %s: number of users that were left out of the saved list. */
							esc_html( _n( '%s user was not added: adding members needs permission to list users. Members already on this list were kept.', '%s users were not added: adding members needs permission to list users. Members already on this list were kept.', $refused, 'dantian-policy-management' ) ),
							esc_html( number_format_i18n( $refused ) )
						);
						?>
					</p>
				</div>
			<?php endif; ?>
			<?php
			/*
			 * The member set travels in this one field (rewritten by user-list.js on
			 * add/remove), pre-filled with every stored ID so a save without JavaScript
			 * round-trips the list unchanged. autocomplete="off" stops a browser
			 * restoring a stale value over the server-rendered rows on reload.
			 */
			?>
			<input type="hidden" id="dpma-user-list-members-json" name="<?php echo esc_attr( self::MEMBERS_FIELD ); ?>" value="<?php echo esc_attr( (string) wp_json_encode( $members ) ); ?>" autocomplete="off" />
			<p class="description">
				<?php esc_html_e( 'Add or remove users from this list. Lists can be assigned to documents in the document editor (Acknowledgement panel → Who must acknowledge → Target user lists) alongside WordPress roles.', 'dantian-policy-management' ); ?>
			</p>

			<div class="dpma-user-list-search dpma-user-list-search-row">
				<label for="dpma-user-list-search-input" class="screen-reader-text">
					<?php esc_html_e( 'Search users', 'dantian-policy-management' ); ?>
				</label>
				<input
					type="search"
					id="dpma-user-list-search-input"
					name="<?php echo esc_attr( self::ADD_FIELD ); ?>"
					placeholder="<?php esc_attr_e( 'Search users by name, login, or email…', 'dantian-policy-management' ); ?>"
					autocomplete="off"
					class="dpma-user-list-search-input"
				/>
				<?php
				/*
				 * Deliberately NOT role="listbox": renderResults() fills this with
				 * paragraphs, a <ul> of <li>, and buttons — none of which are valid
				 * listbox children (which must be `option`/`group`). AT that honours
				 * the role reported a malformed listbox and could hide the add
				 * buttons entirely. It is a plain results container, deliberately not a
				 * live region (the list of buttons would be re-read on every search):
				 * user-list.js announces only the count, "no results" or the error
				 * through the shared status region. role="listbox" would only be
				 * correct alongside a full combobox implementation this UI does not
				 * need (audit 2026-08-12, JS-C-09).
				 *
				 * role="group" is the container role that permits a name: a bare div
				 * drops its aria-label, so the results region was unnamed to AT. group
				 * is not live, so it does not re-read the buttons on each search.
				 */
				?>
				<div id="dpma-user-list-search-results" role="group" aria-label="<?php esc_attr_e( 'Search results', 'dantian-policy-management' ); ?>" class="dpma-user-list-search-results"></div>
			</div>

			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Members', 'dantian-policy-management' ); ?>">
			<table class="widefat striped" id="dpma-user-list-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'User', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Email', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Role(s)', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-user-list-action-col"><?php esc_html_e( 'Action', 'dantian-policy-management' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					if ( empty( $shown ) ) :
						?>
						<tr class="dpma-user-list-empty">
							<td colspan="4">
								<em><?php esc_html_e( 'No members yet. Search for users above to add them.', 'dantian-policy-management' ); ?></em>
							</td>
						</tr>
						<?php
					else :
						// One query for every member's user row, instead of
						// get_userdata() fetching each one singly below.
						cache_users( $shown );
						foreach ( $shown as $user_id ) :
							$user = get_userdata( $user_id );
							if ( ! $user ) {
								continue;
							}
							$this->render_member_row( $user );
						endforeach;
					endif;
					?>
				</tbody>
			</table>
			</div>

			<?php if ( $hidden > 0 ) : ?>
				<p class="description dpma-user-list-more" id="dpma-user-list-more">
					<?php
					printf(
						/* translators: %s: number of list members that are saved but not shown in the table. */
						esc_html( _n( 'and %s more member (saved with the list, not shown here)', 'and %s more members (saved with the list, not shown here)', $hidden, 'dantian-policy-management' ) ),
						esc_html( number_format_i18n( $hidden ) )
					);
					?>
				</p>
			<?php endif; ?>

			<noscript>
				<p class="notice notice-warning">
					<?php esc_html_e( 'To add members, type their usernames or email addresses in the search box, separated by commas, then save the list. To remove a member, use the Remove button in their row; this also saves the list.', 'dantian-policy-management' ); ?>
				</p>
			</noscript>
		</div>
		<?php
	}

	/**
	 * Render a single member row. Display only: the member set is submitted in
	 * the single JSON field, not one input per row. The Remove button is a
	 * submit button carrying this member's ID, which only reaches the server
	 * when it is the button that submitted the form (the no-JS remove path).
	 *
	 * @param \WP_User $user Member to render.
	 */
	private function render_member_row( \WP_User $user ): void {
		$role_names = array_map(
			function ( $slug ) {
				$roles = wp_roles()->roles;
				return isset( $roles[ $slug ]['name'] ) ? translate_user_role( $roles[ $slug ]['name'] ) : $slug;
			},
			(array) $user->roles
		);
		?>
		<tr data-user-id="<?php echo esc_attr( (string) $user->ID ); ?>">
			<td>
				<strong><?php echo esc_html( $user->display_name ); ?></strong>
				<br>
				<span class="description"><?php echo esc_html( $user->user_login ); ?></span>
			</td>
			<td><?php echo esc_html( $user->user_email ); ?></td>
			<td><?php echo esc_html( implode( ', ', $role_names ) ); ?></td>
			<td>
				<?php
				/* translators: %s: user display name */
				$aria_label = sprintf( __( 'Remove %s from list', 'dantian-policy-management' ), $user->display_name );
				?>
				<button
					type="submit"
					name="<?php echo esc_attr( self::REMOVE_FIELD ); ?>"
					value="<?php echo esc_attr( (string) $user->ID ); ?>"
					class="button button-small dpma-user-list-remove"
					aria-label="<?php echo esc_attr( $aria_label ); ?>"
				>
					<?php esc_html_e( 'Remove', 'dantian-policy-management' ); ?>
				</button>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save member IDs from the form POST.
	 *
	 * Members arrive as one JSON array of user IDs in `dpma_user_list_members_json`
	 * (pre-filled by the server, rewritten by user-list.js). The save handler
	 * validates the nonce, keeps only integer entries, and verifies each ID
	 * corresponds to a real user before persisting. An absent or undecodable
	 * field leaves the stored list alone — a truncated or foreign POST must never
	 * wipe an audience; clearing the list takes an explicit `[]`.
	 *
	 * The no-JS paths are applied to that set here, after the same nonce and
	 * capability checks: the submitting Remove button's ID (REMOVE_FIELD) is
	 * taken out, and the usernames / emails typed into the search box
	 * (ADD_FIELD) are added. Adds resolve by exact match only and require
	 * `list_users`, the capability the REST user search behind the JS add path
	 * requires, so the field is not a user-lookup oracle for anyone else.
	 *
	 * The `list_users` gate covers every add, whichever field carries it: the
	 * meta box prints each member's name, login and email, so a user the editor
	 * cannot list must not become a member through a crafted JSON array either.
	 * An ID in the JSON that the list does not already hold is dropped when the
	 * editor lacks `list_users`, and a notice on the editor screen says so;
	 * removals and the unchanged round-trip stay ungated, and the rest of the
	 * save goes through.
	 *
	 * @param int      $post_id Saved post ID.
	 * @param \WP_Post $post    Saved post object.
	 */
	public function save_members( int $post_id, \WP_Post $post ): void {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) ) {
			return;
		}
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return;
		}
		// `edit_post` resolves through map_meta_cap to the CPT-specific
		// primitive (`edit_dpma_user_list`) for this post id.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// A missing or non-string field is not "an empty list".
		if ( ! isset( $_POST[ self::MEMBERS_FIELD ] ) || ! is_string( $_POST[ self::MEMBERS_FIELD ] ) ) {
			return;
		}
		$decoded = json_decode( sanitize_text_field( wp_unslash( $_POST[ self::MEMBERS_FIELD ] ) ), true );
		if ( ! is_array( $decoded ) ) {
			return;
		}

		// Only integer entries survive (absint() would turn an array or `true`
		// into user 1), then sanitize_member_array() drops non-existent users.
		$ids = array();
		foreach ( $decoded as $entry ) {
			if ( is_int( $entry ) || ( is_string( $entry ) && ctype_digit( $entry ) ) ) {
				$ids[] = (int) $entry;
			}
		}

		if ( array() !== $ids && ! current_user_can( 'list_users' ) ) {
			$added = array_diff( $ids, $this->get_members( $post_id ) );
			if ( array() !== $added ) {
				$ids = array_values( array_diff( $ids, $added ) );
				Redirect_Notice::queue( self::NOTICE_SCREEN_PREFIX . $post_id, self::NOTICE_ADD_DENIED, array( 'count' => count( array_unique( $added ) ) ) );
			}
		}

		if ( isset( $_POST[ self::REMOVE_FIELD ] ) && is_string( $_POST[ self::REMOVE_FIELD ] ) ) {
			$remove = sanitize_text_field( wp_unslash( $_POST[ self::REMOVE_FIELD ] ) );
			if ( ctype_digit( $remove ) ) {
				$remove_id = (int) $remove;
				$ids       = array_values( array_filter( $ids, static fn( int $id ): bool => $id !== $remove_id ) );
			}
		}

		if ( isset( $_POST[ self::ADD_FIELD ] ) && is_string( $_POST[ self::ADD_FIELD ] ) && current_user_can( 'list_users' ) ) {
			$ids = array_merge( $ids, $this->resolve_user_refs( sanitize_text_field( wp_unslash( $_POST[ self::ADD_FIELD ] ) ) ) );
		}

		update_post_meta( $post_id, self::META_MEMBERS, $this->sanitize_member_array( $ids ) );
	}

	/**
	 * Resolve comma-separated usernames / email addresses to user IDs.
	 *
	 * Exact matches only (get_user_by(), never a search). A reference that
	 * matches no user is skipped. On multisite a user must belong to this site,
	 * as with the REST search the JS add path uses.
	 *
	 * @param string $raw Comma-separated usernames or email addresses.
	 * @return int[]
	 */
	private function resolve_user_refs( string $raw ): array {
		$ids = array();
		foreach ( explode( ',', $raw ) as $ref ) {
			$ref = trim( $ref );
			if ( '' === $ref ) {
				continue;
			}
			$user = is_email( $ref ) ? get_user_by( 'email', $ref ) : false;
			if ( ! $user instanceof \WP_User ) {
				$user = get_user_by( 'login', $ref );
			}
			if ( ! $user instanceof \WP_User ) {
				continue;
			}
			if ( is_multisite() && ! is_user_member_of_blog( (int) $user->ID ) ) {
				continue;
			}
			$ids[] = (int) $user->ID;
		}
		return $ids;
	}

	/**
	 * Sanitise a raw member array: cast each entry to a positive int,
	 * drop entries that don't correspond to a real user, deduplicate.
	 *
	 * @param array $raw Raw member-id input from POST.
	 * @return int[]
	 */
	public function sanitize_member_array( array $raw ): array {
		$wanted = array();
		foreach ( $raw as $id ) {
			$uid = absint( $id );
			if ( $uid > 0 ) {
				$wanted[ $uid ] = $uid;
			}
		}
		if ( array() === $wanted ) {
			return array();
		}

		// One query confirms which of the IDs are real users of THIS site:
		// get_users() scopes to the current site by default (on multisite it
		// joins the site's capabilities meta), the same membership rule
		// resolve_user_refs() applies to the no-JS add field.
		$found = get_users(
			array(
				'include'     => array_values( $wanted ),
				'fields'      => 'ID',
				'number'      => count( $wanted ),
				'count_total' => false,
			)
		);
		$found = array_map( 'intval', $found );

		// Keep only the real users, in the order they were submitted.
		return array_values( array_intersect( $wanted, $found ) );
	}

	/**
	 * Get a list's member IDs.
	 *
	 * @param int $list_id User-list post ID.
	 * @return int[]
	 */
	public function get_members( int $list_id ): array {
		$members = get_post_meta( $list_id, self::META_MEMBERS, true );
		if ( ! is_array( $members ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'absint', $members ) ) );
	}

	/**
	 * The published user lists (id => title, by title) for the ack panel, and
	 * whether more exist than were returned.
	 *
	 * PERF PHP-12: bounded at LIST_LIMIT. One extra row is requested to learn
	 * whether anything was left out — a ceiling with no "more exist" channel
	 * silently hides lists. When the cap did cut lists off, the lists the editing
	 * document already targets ($include_ids) are resolved too (one primed
	 * lookup, no per-list query) so a selected list always has its label; they are
	 * appended after the title-ordered ones. Only published user lists are
	 * offered, as before.
	 *
	 * @param int[] $include_ids User-list IDs the editing document targets.
	 * @return array{lists: array<int,string>, truncated: bool}
	 */
	public function get_list_labels( array $include_ids = array() ): array {
		$posts = get_posts(
			array(
				'post_type'              => self::CPT,
				'post_status'            => 'publish',
				'posts_per_page'         => self::LIST_LIMIT + 1,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				// Full posts, not 'ids': the titles come off the same query rather
				// than one post load per list. Meta and terms are not read here.
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'no_found_rows'          => true,
			)
		);

		$truncated = count( $posts ) > self::LIST_LIMIT;
		$out       = array();
		foreach ( array_slice( $posts, 0, self::LIST_LIMIT ) as $post ) {
			$out[ (int) $post->ID ] = get_the_title( $post );
		}

		if ( $truncated ) {
			$missing = array_values( array_diff( array_unique( array_filter( array_map( 'absint', $include_ids ) ) ), array_keys( $out ) ) );
			if ( array() !== $missing ) {
				_prime_post_caches( $missing, false, false );
				$extra = array();
				foreach ( $missing as $list_id ) {
					$list = get_post( $list_id );
					if ( $list instanceof \WP_Post && self::CPT === $list->post_type && 'publish' === $list->post_status ) {
						$extra[ $list_id ] = get_the_title( $list );
					}
				}
				uasort( $extra, 'strnatcasecmp' );
				$out += $extra;
			}
		}

		return array(
			'lists'     => $out,
			'truncated' => $truncated,
		);
	}

	/**
	 * Enqueue the small admin script that powers the search / add /
	 * remove behaviour on the User List edit screen.
	 *
	 * Only loads on the User List edit screen; other admin pages are
	 * unaffected.
	 *
	 * @param string $hook_suffix Current admin page suffix.
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::CPT !== $screen->post_type ) {
			return;
		}

		$handle  = 'dpma-user-list-admin';
		$path    = 'assets/js/admin/user-list.js';
		$abspath = DPMA_PLUGIN_DIR . $path;
		if ( ! file_exists( $abspath ) ) {
			return;
		}
		// user-list.js is an ES module that needs the classic wp.apiFetch
		// package. Script modules cannot declare classic scripts as
		// dependencies, so apiFetch is pulled in through a data-only classic
		// handle and the script itself is loaded by id through the Script
		// Modules API (WP 6.5+); its graph (min-swapped src, dpma-config and
		// dpma-utils dependencies) is registered centrally in
		// Plugin::register_script_modules().
		$deps_handle = $handle . '-deps';
		wp_register_script(
			$deps_handle,
			false,
			array( 'wp-api-fetch' ),
			defined( 'DPMA_VERSION' ) ? DPMA_VERSION : '1.0',
			true
		);
		wp_enqueue_script( $deps_handle );
		Plugin::enqueue_module( $handle );
		// Defer config emit to admin_print_footer_scripts via the
		// canonical inline-JSON pattern. Replaces window.pbUserListAdmin.
		add_action(
			'admin_print_footer_scripts',
			static function () use ( $handle, $deps_handle ) {
				if ( ! Plugin::module_enqueued( $handle ) || ! wp_script_is( $deps_handle, 'enqueued' ) ) {
					return;
				}
				Json_Island::print(
					'dpma-user-list-admin-config',
					array(
						// No REST nonce: core's wp-api-fetch inline script registers
						// the nonce middleware (refreshed by heartbeat).
						// Role slug => translated name, for the Role cell of a member
						// the script adds client-side (the REST user answers with
						// slugs only); the server-rendered rows use the same source.
						'roleLabels' => array_map( 'translate_user_role', wp_roles()->get_names() ),
						'i18n'       => array(
							'noResults'   => __( 'No matching users.', 'dantian-policy-management' ),
							// Tooltip on the disabled "+" button.
							'alreadyIn'   => __( '(already in list)', 'dantian-policy-management' ),
							/* translators: {name} is replaced client-side with the user's display name; keep the token as written. */
							'alreadyInNamed' => __( '{name} (already in list)', 'dantian-policy-management' ),
							'searchError' => __( 'Search failed. Try again.', 'dantian-policy-management' ),
							// XD-php-001: replaces the dead window.wp.i18n.__() read.
							'remove'      => __( 'Remove', 'dantian-policy-management' ),
							// XD-php-002 (WCAG 4.1.2): accessible name for the '+' add
							// buttons, which previously carried no aria-label.
							/* translators: {name} is replaced client-side with the display name of the user this button adds to the list; keep the token as written. */
							'addLabel'    => __( 'Add {name}', 'dantian-policy-management' ),
							// XD-php-002: result-count announcement, spoken through the
							// shared live region (the results container is not live). A
							// plural table (every count's form from _n()) so locales with
							// more than two forms read right.
							'resultsCount' => Plural_Forms::table(
								'userListResultsCount',
								static function ( int $n ): string {
									/* translators: {count} is replaced client-side with the number of matching users found; keep the token as written. */
									return _n( '{count} result found.', '{count} results found.', $n, 'dantian-policy-management' );
								}
							),
							/* translators: {count} is the number of users shown and {total} the number of matching users; keep the tokens as written. */
							'resultsPartial' => __( 'Showing the first {count} of {total} matching users. Type more to narrow the search.', 'dantian-policy-management' ),
							/* translators: {name} is replaced client-side with the display name of the list member this button removes; keep the token as written. */
							'removeLabel'  => __( 'Remove {name} from list', 'dantian-policy-management' ),
							/* translators: {name} is replaced client-side with the display name of the user just added to the list; keep the token as written. */
							'memberAdded'   => __( '{name} added to the list.', 'dantian-policy-management' ),
							/* translators: {name} is replaced client-side with the display name of the user just removed from the list; keep the token as written. */
							'memberRemoved' => __( '{name} removed from the list.', 'dantian-policy-management' ),
							// JS26-F4-12: empty state after the last member is removed.
							'noMembers'    => __( 'No members yet. Search for users above to add them.', 'dantian-policy-management' ),
						),
					)
				);
			},
			1
		);
	}
}
