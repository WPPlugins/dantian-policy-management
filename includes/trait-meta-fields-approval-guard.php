<?php
/**
 * Meta Fields — approval authority at the write layer (C-01).
 *
 * The version-approval hold used to be a property of a UI path (the metabox
 * save, then one wp_insert_post_data filter keyed on a published row). The
 * inputs the hold depends on (the document owner, and any an extension adds), the
 * records it produces (the changelog, the current version) and the status
 * change that puts a document in front of readers were ordinary data, writable
 * at edit_post through REST meta, the Custom Fields box, the classic save, the
 * changelog AJAX handlers and any extension's own controls.
 *
 * This trait is the one predicate and the one approval-sensitive set every
 * writer crosses:
 *  - approval_sensitive_meta_keys() — the inputs/records a held user may not
 *    change on a governed document (extensions extend it by filter);
 *  - user_has_approval_authority() — who may change them;
 *  - document_is_governed() — when the rule applies (approval on and the
 *    document has gone live);
 *  - authorize_meta_write() — the auth_callback every document/FAQ meta key is
 *    registered with, so REST, the Custom Fields box (map_meta_cap
 *    edit_post_meta) and `current_user_can( 'edit_post_meta', … )` callers all
 *    get the same answer.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

trait Meta_Fields_Approval_Guard_Trait {

	/**
	 * Approval-sensitive document meta: the hold's inputs and its records.
	 *
	 * `dpma_ack_required` decides who is asked to acknowledge the document, so a
	 * user whose changes are held may not flip it on any path, the classic box
	 * and REST alike.
	 *
	 * Extend through the `dpma_approval_sensitive_meta_keys` filter.
	 *
	 * @var string[]
	 */
	public const APPROVAL_SENSITIVE_META = array( 'dpma_current_version', 'dpma_changelog', 'dpma_document_owner', 'dpma_ack_required' );

	/**
	 * Approval records only server code writes (update_post_meta() does not
	 * consult capabilities). No user, administrators included, writes them
	 * through a capability-checked surface.
	 *
	 * The scheduled-version payload (F-S26-01, D-01) is one of them: it carries
	 * go-live authority — whether KSES may be skipped and who approved — that
	 * the no-user cron worker acts on (Versioning::apply_scheduled_version()).
	 *
	 * @var string[]
	 */
	public const SERVER_MANAGED_META = array( 'dpma_current_version', 'dpma_changelog', Privacy_Registry::META_PENDING_VERSION_SCHEDULED );

	/**
	 * F-S46-01 — a FAQ's gate keys. A FAQ's confidentiality and audience are its
	 * source document's, copied by sync_faq_visibility_from_source() with
	 * update_post_meta() and the audience store (D0055/D0059), so on a FAQ only
	 * server code writes them: no user, administrators included, sets them
	 * through a capability-checked surface (the Custom Fields box, XML-RPC
	 * `custom_fields`). On a document they are ordinary editor keys.
	 *
	 * @var string[]
	 */
	public const FAQ_SERVER_MANAGED_META = array( 'dpma_confidentiality', 'dpma_audience' );

	/**
	 * Document meta the block editor's sidebar panels read and write over REST
	 * (edit context only). Everything else registered on the document CPT is
	 * kept out of `wp/v2` — the allow-list replaces a one-key deny-list.
	 *
	 * The Governance panel's keys (GOVERNANCE_META_KEYS) plus the
	 * Acknowledgement panel's. A key added here may be `_`-prefixed: the
	 * allow-list is consulted before the "`_` keys are server-only" rule.
	 *
	 * @var string[]
	 */
	public const REST_EDITOR_META_KEYS = array(
		...self::GOVERNANCE_META_KEYS,
		'dpma_ack_required',
		'dpma_ack_target_roles',
		'dpma_ack_target_user_lists',
		'dpma_ack_expiry_type',
		'dpma_ack_renewal_days',
		'dpma_ack_expiry_date',
		'dpma_ack_expiry_schedule',
		// FREE-L11 — the acknowledgement intro and statement, written by the
		// block editor's Ack content & quiz modal. Not approval-sensitive (Q2).
		'dpma_ack_intro_text',
		'dpma_ack_custom_text',
		// The Related documents panel. `_`-prefixed (protected
		// from the Custom Fields box), editor-writable through this list.
		Related_Documents::META_KEY,
	);

	/**
	 * The approval-sensitive meta keys.
	 *
	 * @return string[]
	 */
	public function approval_sensitive_meta_keys(): array {
		/**
		 * Filters the approval-sensitive document meta keys: values a user whose
		 * changes are held for approval may not change on a governed document.
		 *
		 * @param string[] $keys Meta keys.
		 */
		$keys = apply_filters( 'dpma_approval_sensitive_meta_keys', self::APPROVAL_SENSITIVE_META );
		return array_values( array_filter( array_map( 'strval', (array) $keys ) ) );
	}

	/**
	 * Whether a change to $post_id by $user_id must be held for approval.
	 *
	 * The same decision as requires_approval_hold(), for any user.
	 *
	 * @param int $post_id Document ID.
	 * @param int $user_id User ID (0 = nobody).
	 * @return bool
	 */
	public function requires_approval_hold_for( int $post_id, int $user_id ): bool {
		return 'hold' === $this->approval_disposition_for( $post_id, $user_id );
	}

	/**
	 * Whether $user_id holds approval authority over $post_id.
	 *
	 * Administrators (`manage_options`, the same rule user_can_decide_pending()
	 * applies) always do; otherwise anyone whose change would not be held —
	 * with approval off, everyone with edit rights; with no approver
	 * configured, nobody is held (the F-APPROVAL fail-open-on-function
	 * bootstrap). User 0 never does.
	 *
	 * @param int $post_id Document ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function user_has_approval_authority( int $post_id, int $user_id ): bool {
		return $user_id > 0
			&& ( user_can( $user_id, 'manage_options' ) || ! $this->requires_approval_hold_for( $post_id, $user_id ) );
	}

	/**
	 * Whether the approval rule governs $post_id: versioning and version
	 * approval are on, and the document has gone live or is awaiting approval
	 * to go live for the first time.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public function document_is_governed( int $post_id ): bool {
		return (bool) get_option( 'dpma_enable_versioning', true )
			&& (bool) get_option( 'dpma_enable_version_approval', false )
			// S1-1 — once submitted for first publish, the approval inputs lock
			// too: the owner cannot be swapped after the request went out.
			&& ( $this->has_gone_live( $post_id ) || $this->is_initial_candidate( $post_id ) );
	}

	/**
	 * Whether $post_id has ever been in front of readers.
	 *
	 * Published now, or carries the `_dpma_went_live` marker
	 * (mark_went_live()). The marker is the record, so a never-published draft
	 * with an author-set date is judged exactly.
	 *
	 * Not "has a changelog": documents created before FREE-M4 were seeded
	 * with a 1.0.0 entry on insert, so a never-published draft may have one.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public function has_gone_live( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return false;
		}
		if ( 'publish' === $post->post_status || get_post_meta( $post_id, '_dpma_went_live', true ) ) {
			return true;
		}
		return false;
	}

	/**
	 * FREE-M4 / Q4 — whether $post_id is a document whose first version is still
	 * to be recorded: it has no history and has never gone live.
	 *
	 * Its 1.0.0 entry is recorded when it is first published, so there is no
	 * changelog entry to add: the Version box shows no entry form, and a Version
	 * Intent sent for it is ignored for versioning (DECISIONS 2026-10-25 FREE-L11).
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public function awaiting_first_publish( int $post_id ): bool {
		$changelog = get_post_meta( $post_id, 'dpma_changelog', true );

		return empty( $changelog ) && ! $this->has_gone_live( $post_id );
	}

	/**
	 * `transition_post_status` — record that a document went live.
	 *
	 * Never deleted: unpublishing does not undo that readers saw it. The key
	 * is `_`-prefixed, unregistered and server-only.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public function mark_went_live( $new_status, $old_status, $post ): void {
		if ( 'publish' !== $new_status || ! ( $post instanceof \WP_Post ) || $post->post_type !== $this->document_cpt ) {
			return;
		}
		if ( ! get_post_meta( $post->ID, '_dpma_went_live', true ) ) {
			update_post_meta( $post->ID, '_dpma_went_live', 1 );
		}
	}

	/**
	 * The single auth_callback for document and FAQ meta.
	 *
	 * - Server-managed approval records: nobody (server code writes them with
	 *   update_post_meta(), which does not consult capabilities).
	 * - A FAQ's gate keys (FAQ_SERVER_MANAGED_META): nobody, as above.
	 * - Other approval-sensitive keys: an editor, and — on a governed document
	 *   — only one with approval authority.
	 * - Keys on the REST editor allow-list: an editor.
	 * - Other `_`-prefixed keys: nobody (server-only, core's protected-meta
	 *   rule restored).
	 * - Everything else: an editor.
	 *
	 * Judges the user WordPress passes, not the current user.
	 *
	 * Post 0 is a create: a document's pre-insert checks
	 * (refuse_unauthorised_authority_input(), the role fields) ask before the
	 * row exists. It is judged as a new document (meta_write_allowed() for the
	 * document type), never through get_post( 0 ) / get_post_type( 0 ), which
	 * fall back to the global `$post` (OOS-33).
	 *
	 * @param bool   $allowed   Whether the user can write the meta (core's default).
	 * @param string $meta_key  Meta key.
	 * @param int    $object_id Post ID (0: a new document).
	 * @param int    $user_id   User ID.
	 * @return bool
	 */
	public function authorize_meta_write( $allowed, $meta_key, $object_id = 0, $user_id = 0 ): bool {
		unset( $allowed );
		$meta_key  = (string) $meta_key;
		$object_id = (int) $object_id;
		$user_id   = (int) $user_id;

		if ( $object_id <= 0 ) {
			return $this->meta_write_allowed( $meta_key, $this->document_cpt, 0, $user_id );
		}
		$post_type = get_post_type( $object_id );

		return $this->meta_write_allowed( $meta_key, is_string( $post_type ) ? $post_type : '', $object_id, $user_id );
	}

	/**
	 * The rule authorize_meta_write() applies, for a post of $post_type.
	 *
	 * $object_id 0 is a new post of that type: it has no row, so nothing
	 * governs it yet.
	 *
	 * @param string $meta_key  Meta key.
	 * @param string $post_type The post's type.
	 * @param int    $object_id Post ID (0: a new post).
	 * @param int    $user_id   User ID.
	 * @return bool
	 */
	private function meta_write_allowed( string $meta_key, string $post_type, int $object_id, int $user_id ): bool {
		if ( in_array( $meta_key, self::SERVER_MANAGED_META, true ) ) {
			return false;
		}

		// F-S39-01 — the object's own authoring capability (DECISIONS 2026-10-19):
		// a FAQ is judged by the FAQ type's primitive, anything else by the document's.
		$type = Content_Keys::faq() === $post_type ? Visibility::CONTENT_FAQ : Visibility::CONTENT_DOCUMENT;
		if ( Visibility::CONTENT_FAQ === $type && in_array( $meta_key, self::FAQ_SERVER_MANAGED_META, true ) ) {
			return false;
		}
		$can_edit = $user_id > 0 && user_can( $user_id, Visibility::authoring_capability( $type ) );

		if ( in_array( $meta_key, $this->approval_sensitive_meta_keys(), true ) ) {
			return $can_edit
				&& ( $object_id <= 0 || ! $this->document_is_governed( $object_id ) || $this->user_has_approval_authority( $object_id, $user_id ) );
		}

		if ( in_array( $meta_key, self::REST_EDITOR_META_KEYS, true ) ) {
			return $can_edit;
		}

		if ( str_starts_with( $meta_key, '_' ) ) {
			return false;
		}

		return $can_edit;
	}

	/**
	 * `is_protected_meta` — keep approval-sensitive and server-managed keys out
	 * of the Custom Fields box. The auth_callback still decides every write
	 * (map_meta_cap applies it after is_protected_meta()).
	 *
	 * The filter carries no object, so this applies to the keys on any post
	 * type. The approval keys are only ever stored on documents. A FAQ's gate
	 * keys (F-S46-01) are hidden on documents too, which set both in their own
	 * boxes.
	 *
	 * @param bool   $is_protected Whether the key is protected.
	 * @param string $meta_key     Meta key.
	 * @param string $meta_type    Object type.
	 * @return bool
	 */
	public function protect_approval_sensitive_meta( $is_protected, $meta_key, $meta_type = '' ): bool {
		if ( 'post' === $meta_type
			&& ( in_array( (string) $meta_key, self::SERVER_MANAGED_META, true )
				|| in_array( (string) $meta_key, self::FAQ_SERVER_MANAGED_META, true )
				|| in_array( (string) $meta_key, $this->approval_sensitive_meta_keys(), true ) ) ) {
			return true;
		}
		return (bool) $is_protected;
	}
}
