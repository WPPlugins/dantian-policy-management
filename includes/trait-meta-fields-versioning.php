<?php
/**
 * Meta Fields — Version approval workflow
 *
 * Extracted from class-meta-fields.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-approver-rule.php';
require_once __DIR__ . '/class-option-lock.php';

trait Meta_Fields_Versioning_Trait {
	/**
	 * Outcome of submit_version(): the change is live and its version recorded.
	 */
	public const SUBMIT_COMMITTED = 'committed';

	/**
	 * Outcome of submit_version(): the change is waiting for approval (the live
	 * document is unchanged).
	 */
	public const SUBMIT_HELD = 'held';

	/**
	 * Outcome of submit_version(): refused — another author's change to this
	 * document is awaiting approval (PHP-B04). Nothing was written.
	 */
	public const SUBMIT_REFUSED = 'refused';

	/**
	 * Outcome of submit_version(): the content write failed. Nothing was recorded.
	 */
	public const SUBMIT_FAILED = 'failed';

	/**
	 * Outcome of submit_version(): versioning is off — the content was written
	 * with no version recorded.
	 */
	public const SUBMIT_UNVERSIONED = 'unversioned';

	/**
	 * Outcome of decide_pending(): the decision was recorded.
	 */
	public const DECISION_DECIDED = 'decided';

	/**
	 * Outcome of decide_pending(): the pending change is not the one the
	 * approver reviewed (it was re-staged or edited since). Nothing was changed.
	 */
	public const DECISION_STALE = 'stale';

	/**
	 * Outcome of decide_pending(): nothing is pending.
	 */
	public const DECISION_NONE = 'none';

	/**
	 * Outcome of decide_pending(): the decision's write failed; the pending
	 * change is kept (F25-04).
	 */
	public const DECISION_FAILED = 'failed';

	/**
	 * Outcome of decide_pending(): another decision on this document is being
	 * recorded right now (F-S32-03). Nothing was changed.
	 */
	public const DECISION_BUSY = 'busy';

	/**
	 * F-S44-04 — how a decision was made, when nobody can be named for it: from
	 * the emailed approve/reject link. Recorded as `via` on the changelog entry
	 * (approval) or the rejected pending entry. A fixed value, not personal data.
	 */
	public const DECISION_VIA_EMAILED_LINK = 'emailed_link';

	/**
	 * F-S48-03 — how a go-live candidate went live when nobody with approval
	 * authority published it: a status change that bypassed the write gate
	 * (wp_publish_post(), WP-CLI, cron, extension code). Recorded as `via` on
	 * the changelog entry, which then names no approver. A fixed value, not
	 * personal data.
	 */
	public const DECISION_VIA_UNAPPROVED_PUBLISH = 'unapproved_publish';

	/**
	 * F-03 — why a change that went live names no approver: approval is on but
	 * nobody is configured who could approve it ('auto_no_approver'). Recorded as
	 * `via` on the changelog entry, with `applied_by`, the user who applied it
	 * (auto_approval_stamp()). A fixed value, not personal data.
	 */
	public const DECISION_VIA_NO_APPROVER = 'no_approver';

	/**
	 * Seconds after which a decision claim (decide_pending()) counts as
	 * abandoned by a request that died holding it. Generous: a decision
	 * promotes content and fires the approval listeners (notices, the
	 * re-acknowledgement campaign) inside the claim.
	 */
	private const DECISION_CLAIM_TTL = 300;

	/**
	 * Pending-entry claims this request holds, by document ID (see
	 * claim_pending_entry()).
	 *
	 * @var array<int, array{token: string, depth: int}>
	 */
	private static $pending_claims = array();

	/**
	 * F-S44-04 — the channel of the decision in flight, by document ID. Set only
	 * by decide_pending_by_link() around its decide_pending() call, so it is read
	 * under that decision's claim (commit_version(), reject_pending_version()),
	 * and by on_candidate_status_transition() around the record of a publish
	 * nobody with authority made (F-S48-03).
	 *
	 * @var array<int, string>
	 */
	private static $decision_channels = array();

	public function resolve_document_owner( int $post_id ): int {
		return Approver_Rule::document_owner( $post_id );
	}

	/**
	 * Whether the current user is assigned as an owner (a value of the
	 * `dpma_document_owner_assignments` map).
	 *
	 * Identity only: resolve_document_owner() can return nothing but a value of
	 * that map, so a user who is not in it owns no document. A surface uses this
	 * to tell, before paying for a per-document scan, whether the owner arm can
	 * apply at all, as current_user_holds_approver_role() does for the approver
	 * arm. It is never a decision on one document.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function current_user_is_assigned_owner(): bool {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}

		$assignments = get_option( 'dpma_document_owner_assignments', array() );
		if ( ! is_array( $assignments ) ) {
			return false;
		}

		return in_array( $user_id, array_map( 'absint', $assignments ), true );
	}

	/**
	 * Document whose approved version is being written live right now.
	 *
	 * Set only around the promotion write (promote_content() — every approved
	 * version, scheduled go-live and go-live candidate), which the write gate must let
	 * through: an emailed approval runs with no user, who would otherwise be
	 * "held" like any other writer.
	 *
	 * @var int|null
	 */
	private static $promoting_post_id = null;

	/**
	 * Approver of the promotion in flight (0 = unknown). See promoting_approver().
	 *
	 * @var int
	 */
	private static $promoting_approver = 0;

	/**
	 * Documents whose write in THIS request was held by the write gate (the row
	 * kept its approved values), keyed by post ID: 'staged' when the change was
	 * kept for approval, 'refused' when it was turned away because another
	 * author's change is already pending (see write_hold_outcome()).
	 *
	 * @var array<int, string>
	 */
	private static $held_writes = array();

	/**
	 * Revisions kept in THIS request of refused changes (OOS-04), keyed by post
	 * ID. One change can be refused twice in a request — by the write gate, then
	 * by the save_post hold, which finds the row already restored and has no
	 * text of its own to keep — and the notice must still link the first.
	 *
	 * @var array<int, int>
	 */
	private static $refused_revisions = array();

	/**
	 * Document the write gate is holding right now, while it stages the change
	 * (set by hold_unapproved_write() around stage_content_for_approval()).
	 *
	 * A hold made from inside a post write, outside REST, has the rest of that
	 * write still to run: the classic editor's save_post re-holds the change
	 * with the author's changelog entry in the SAME request. Its notice waits
	 * for the end of the request (R-01).
	 *
	 * @var int|null
	 */
	private static $gate_hold_post_id = null;

	/**
	 * Go-live transitions the write gate held in THIS request, keyed by post ID:
	 * the status and dates the writer asked for (see hold_go_live_write()).
	 * submit_go_live_candidate_after_write() turns each into the candidate's
	 * pending entry once the row is written.
	 *
	 * @var array<int, array{status: string, date: string, date_gmt: string, initial: bool}>
	 */
	private static $go_live_holds = array();

	/**
	 * Inserts the write gate held in THIS request (S1-1): a new document
	 * written straight into publish/future by a user who needs approval. A
	 * stack — a save_post handler can insert while an insert is in flight — of
	 * what is needed to claim the new row in wp_after_insert_post.
	 *
	 * An entry is claimed by the row that matches its type, title and slug
	 * (LEAD-8: the slug is computed before the write, so it tells a held row
	 * from a later pending insert of the same title, which has none).
	 *
	 * @var array<int, array{post_type: string, post_title: string, post_name: string, status: string, date: string, date_gmt: string}>
	 */
	private static $held_inserts = array();

	/**
	 * Changelog description (and type) the classic metabox posted for a go-live
	 * hold in THIS request, keyed by post ID. save_post runs before
	 * wp_after_insert_post, where the candidate entry is created, so the
	 * metabox save leaves its text here for it.
	 *
	 * @var array<int, array{description: string, type: string, system?: array<string, string>}>
	 */
	private static $candidate_metabox_entries = array();

	/**
	 * Document whose candidate is being rejected right now (its pending→draft
	 * transition is the rejection's, not a withdrawal).
	 *
	 * @var int|null
	 */
	private static $rejecting_post_id = null;

	/**
	 * Documents whose approval notice is owed at the end of THIS request,
	 * keyed by post ID (see defer_owed_notice_to_request_end()).
	 *
	 * @var array<int, bool>
	 */
	private static $notices_owed_this_request = array();

	/**
	 * Whether the write gate has held ANY write on this document in this request.
	 *
	 * For callers that write content and report the outcome (an importer, an
	 * add-on): wp_update_post() succeeds either way, so ask this before saying
	 * "updated" — the change may be waiting for approval (or refused because
	 * another author's change is pending) instead.
	 *
	 * It describes the document's LAST gated write in the request: each write the
	 * gate judges (a change to a live document's text, a move into publish or
	 * future) starts from a clean flag, so a second write that is not held is not
	 * reported as held because an earlier one was (P-S8-04). A write the gate does
	 * not judge — metadata only, a promotion — leaves the flag as it was, so a
	 * caller that makes several writes to one document and reports each
	 * separately still reads the row back after each (the Imported Drafts batch
	 * save compares the column it wrote) as well as asking this.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public static function write_was_held( int $post_id ): bool {
		return '' !== self::write_hold_outcome( $post_id );
	}

	/**
	 * P-S30-02 — what the write gate did with this document's write in this
	 * request, for a caller that has to word the answer.
	 *
	 * The yes/no write_was_held() is true for two different outcomes, and a caller that says
	 * "sent for approval" for both tells an author their change is waiting when
	 * it was turned away:
	 *  - 'staged'  — the change is kept as a pending version awaiting approval;
	 *  - 'refused' — another author's change is already pending, so this one was
	 *                not kept (its text is filed as a revision, not staged);
	 *  - ''        — the gate held nothing.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Document ID.
	 * @return string 'staged', 'refused' or ''.
	 */
	public static function write_hold_outcome( int $post_id ): string {
		$outcome = self::$held_writes[ $post_id ] ?? '';
		if ( 'refused' === $outcome ) {
			return 'refused';
		}
		return empty( $outcome ) ? '' : 'staged';
	}

	/**
	 * The pending version's staged fields when $user_id is its author.
	 *
	 * The one place that answers "is this user working on their own staged
	 * text?" — the editor's pending view, the write gate's base for a field the
	 * writer left alone, and working_content() all read it.
	 *
	 * @param int $post_id Document ID.
	 * @param int $user_id User ID.
	 * @return array<string, mixed>|null The staged fields, or null when $user_id owns no staged pending version.
	 */
	private static function own_staged_content( int $post_id, int $user_id ): ?array {
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( ! is_array( $pending ) || empty( $pending['staged_content'] ) || ! is_array( $pending['staged_content'] )
			|| (int) ( $pending['author'] ?? 0 ) !== $user_id ) {
			return null;
		}
		return $pending['staged_content'];
	}

	/**
	 * P-S30-01 — the title, content and excerpt $user_id is working on.
	 *
	 * When the user owns a staged pending version it is THAT text — what the
	 * editor shows them (show_pending_to_its_author()) and what the write gate
	 * keeps for a field they leave alone — otherwise the stored row. A caller
	 * that rewrites the body for a user (an importer, a bulk rewrite) must build on
	 * this, not on the row: the gate takes a changed column as the writer's
	 * explicit value, so a rewrite of the frozen row would replace the user's
	 * own pending text with it.
	 *
	 * Reads only; it never widens who sees unapproved text — another author's
	 * pending version is not returned for $user_id.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Document ID.
	 * @param int $user_id User ID.
	 * @return array{title: string, content: string, excerpt: string, pending: bool} `pending` is true when the text is the user's own staged version.
	 */
	public static function working_content( int $post_id, int $user_id ): array {
		$post = get_post( $post_id );
		$out  = array(
			'title'   => $post instanceof \WP_Post ? (string) $post->post_title : '',
			'content' => $post instanceof \WP_Post ? (string) $post->post_content : '',
			'excerpt' => $post instanceof \WP_Post ? (string) $post->post_excerpt : '',
			'pending' => false,
		);

		$staged = self::own_staged_content( $post_id, $user_id );
		if ( null === $staged ) {
			return $out;
		}
		foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
			if ( isset( $staged[ $field ] ) ) {
				$out[ $field ] = (string) $staged[ $field ];
			}
		}
		$out['pending'] = true;

		return $out;
	}

	/**
	 * Mark the start of a promotion write for $post_id (see $promoting_post_id).
	 *
	 * @param int $post_id Document ID.
	 */
	public static function begin_promotion( int $post_id, int $approved_by = 0 ): void {
		self::$promoting_post_id  = $post_id;
		self::$promoting_approver = $approved_by;
	}

	/**
	 * The approver of the promotion in flight for $post_id, else 0.
	 *
	 * The promotion write can run on an unauthenticated request (token email
	 * approval), where get_current_user_id() is 0; the snapshot writer uses this
	 * to attribute the snapshot to the person who approved.
	 *
	 * @param int $post_id Document ID.
	 * @return int User ID, or 0 when $post_id is not being promoted.
	 */
	public static function promoting_approver( int $post_id ): int {
		return self::$promoting_post_id === $post_id ? self::$promoting_approver : 0;
	}

	/**
	 * Mark the end of a promotion write.
	 */
	public static function end_promotion(): void {
		self::$promoting_post_id  = null;
		self::$promoting_approver = 0;
	}

	/**
	 * C-02 — THE write that puts approved content live.
	 *
	 * Every promotion (an approved pending version, a scheduled go-live, a
	 * go-live candidate's publish) goes through here, so each gets the same
	 * guarantees: the write passes the approval gate (begin_promotion(), PHP-B02),
	 * its fields are slashed for wp_update_post() (PHP-B05), content staged by an
	 * `unfiltered_html` user is not re-filtered as whoever approves (F5-08), a
	 * go-live candidate's row — proven by its hash to be the reviewed text, which
	 * core already filtered as its writer — is re-written verbatim, not
	 * re-filtered as the approver (F-S48-01), and
	 * KSES and the gate are restored in a `finally` — a listener that throws must
	 * not leave the rest of the request unfiltered or the gate open (F25-05).
	 * KSES is restored with kses_init(): the current user's own filter state,
	 * never kses_init_filters() (which forces it on for an unfiltered_html user).
	 *
	 * @internal Approval has already been decided. Never call this from an
	 *           interactive request — use submit_version().
	 *
	 * @param int                  $post_id     Document ID.
	 * @param array<string, mixed> $content     Columns to write — any of `title`,
	 *                                          `content`, `excerpt`, `status`,
	 *                                          `date`, `date_gmt` — plus
	 *                                          `unfiltered_html` (bool): the
	 *                                          capability the content was judged by,
	 *                                          or true for text already stored through
	 *                                          core's pipeline and proven unchanged
	 *                                          (commit_go_live_candidate()).
	 * @param int                  $approved_by Approver, for snapshot attribution (0 = none).
	 * @return bool Whether the row was written.
	 */
	public static function promote_content( int $post_id, array $content, int $approved_by = 0 ): bool {
		$columns = array(
			'title'    => 'post_title',
			'content'  => 'post_content',
			'excerpt'  => 'post_excerpt',
			'status'   => 'post_status',
			'date'     => 'post_date',
			'date_gmt' => 'post_date_gmt',
		);
		$update  = array( 'ID' => $post_id );
		foreach ( $columns as $key => $column ) {
			if ( array_key_exists( $key, $content ) ) {
				$update[ $column ] = (string) $content[ $key ];
			}
		}
		if ( isset( $update['post_date'] ) ) {
			$update['edit_date'] = true;
		}

		$may_bypass = ! empty( $content['unfiltered_html'] );
		$result     = 0;
		try {
			if ( $may_bypass ) {
				kses_remove_filters();
			}
			self::begin_promotion( $post_id, $approved_by );
			// wp_insert_post() unslashes its input: pass slashed fields, or a
			// backslash in the promoted content is lost.
			$result = wp_update_post( wp_slash( $update ), true );
		} finally {
			self::end_promotion();
			if ( $may_bypass ) {
				kses_init();
			}
		}

		return ! ( $result instanceof \WP_Error ) && (int) $result > 0;
	}

	/**
	 * PHP-B02 — the approval hold at the content WRITE, for every writer.
	 *
	 * A late `wp_insert_post_data` filter. On an update of a PUBLISHED document
	 * by a user whose changes need approval (requires_approval_hold()), a
	 * title/content/excerpt change the writer actually asked for is staged as a
	 * pending version and the row keeps the approved values — whether the write
	 * came from the block editor's REST save, another REST client, Quick Edit, an
	 * importer or WP-CLI. Before this the hold ran only inside the editor's
	 * metabox save, so every other writer changed live content unapproved.
	 *
	 * "Asked for" is judged on the UNSANITIZED input: a save that leaves a field
	 * alone but has core re-run its save filters over the stored value is not a
	 * change to hold (no phantom pending versions on metadata-only saves).
	 *
	 * The staged entry carries the changelog text of the save's Version Intent
	 * when it has one (FREE-L11); the version save on save_post re-holds the
	 * same change with it in the same request. The owner's notice is therefore
	 * not sent from this hold: it is owed, and sent once from the final entry
	 * (R-01, create_pending_version()).
	 *
	 * A row that is not live is handled by hold_go_live_write(): the transition
	 * into `publish`/`future` is what is held there (F25-01).
	 *
	 * @param array $data                Slashed post data about to be written.
	 * @param array $postarr             Sanitized post array.
	 * @param array $unsanitized_postarr Raw post array as the writer passed it.
	 * @param bool  $update              Whether this is an update.
	 * @return array
	 */
	public function hold_unapproved_write( $data, $postarr, $unsanitized_postarr = array(), $update = false ) {
		$post_id = isset( $postarr['ID'] ) ? (int) $postarr['ID'] : 0;
		if ( ! $update && is_array( $data ) ) {
			return $this->hold_go_live_insert( $data );
		}
		if ( ! $update || $post_id <= 0 || ! is_array( $data ) || self::$promoting_post_id === $post_id ) {
			return $data;
		}

		if ( ( $data['post_type'] ?? '' ) !== Content_Keys::document()
			|| ! (bool) get_option( 'dpma_enable_versioning', true ) ) {
			return $data;
		}

		$current = get_post( $post_id );
		if ( ! $current ) {
			return $data;
		}

		// F25-01 / S1 D4 (HD-2) — a stored row that is not live (draft, pending,
		// scheduled, private) is not in front of readers, so its content is not
		// held; what is held is the transition that would PUT it in front of
		// readers. See hold_go_live_write().
		if ( 'publish' !== $current->post_status ) {
			return $this->hold_go_live_write( $data, $current, $unsanitized_postarr );
		}

		// P-S8-04 — write_was_held() describes the LAST gated write to this
		// document. This write is being judged now; whatever an earlier write in
		// the request left behind must not be read as its outcome.
		unset( self::$held_writes[ $post_id ] );

		$fields = array(
			'title'   => 'post_title',
			'content' => 'post_content',
			'excerpt' => 'post_excerpt',
		);

		$asked_for_change = false;
		foreach ( $fields as $column ) {
			$raw = array_key_exists( $column, $unsanitized_postarr )
				? $unsanitized_postarr[ $column ]
				: ( $data[ $column ] ?? '' );
			if ( (string) wp_unslash( $raw ) !== (string) $current->{$column} ) {
				$asked_for_change = true;
				break;
			}
		}

		if ( ! $asked_for_change || ! $this->requires_approval_hold( $post_id ) ) {
			return $data;
		}

		// A field the writer did not ask to change comes from THEIR OWN pending
		// version when they have one, not from the live row: the block editor
		// sends only changed fields and core fills the rest from the row, so a
		// title fix after a held content edit would otherwise discard that edit.
		$base = array();
		$own  = self::own_staged_content( $post_id, get_current_user_id() );
		foreach ( $fields as $key => $column ) {
			$base[ $key ] = null !== $own && isset( $own[ $key ] )
				? (string) $own[ $key ]
				: (string) $current->{$column};
		}

		$new = array();
		foreach ( $fields as $key => $column ) {
			$raw         = array_key_exists( $column, $unsanitized_postarr )
				? $unsanitized_postarr[ $column ]
				: ( $data[ $column ] ?? '' );
			$new[ $key ] = (string) wp_unslash( $raw ) !== (string) $current->{$column}
				? (string) wp_unslash( $data[ $column ] ?? '' )
				: $base[ $key ];
		}

		// FREE-L11 — the entry this save's Version Intent asks for (the block
		// editor's REST save carries it in the same request); otherwise the
		// automatic one. save_post re-holds with the same entry.
		// F-S36-06 — the automatic description is stored in the site's language,
		// with its code, not in the saving user's.
		$default           = Versioning::system_entry( Versioning::SYSTEM_NO_DESCRIPTION );
		$entry_type        = 'patch';
		$entry_description = $default['description'];
		$entry_system      = $default['system'];
		$intent            = Version_Intent::for_post( $post_id );
		if ( null !== $intent && $intent->has_changelog() && '' !== trim( $intent->description() ) ) {
			$entry_description = $intent->description();
			$entry_system      = array();
			$entry_type        = '' !== $intent->type() ? $intent->type() : 'patch';
		}

		// Staged (or refused because another author's change is pending — the
		// refusal sets its own notice). Either way the row keeps approved content.
		self::$gate_hold_post_id = $post_id;
		try {
			$held = $this->stage_content_for_approval(
				$post_id,
				array(
					'version'     => $this->compute_next_version( $post_id, $entry_type ),
					'type'        => $entry_type,
					'date'        => Clock::today(),
					'description' => $entry_description,
					'author'      => get_current_user_id(),
					'approved_by' => 0,
				) + ( array() !== $entry_system ? array( 'system' => $entry_system ) : array() ),
				$new
			);
		} finally {
			self::$gate_hold_post_id = null;
		}
		if ( $held ) {
			set_transient( 'dpma_change_held_' . get_current_user_id(), $post_id, 5 * MINUTE_IN_SECONDS );
		}
		self::$held_writes[ $post_id ] = $held ? 'staged' : 'refused';

		foreach ( $fields as $column ) {
			$data[ $column ] = wp_slash( (string) $current->{$column} );
		}

		// R-22 — a held write changed nothing visible, so it must not bump "Last
		// Modified". Only when the held columns were the writer's sole change.
		if ( property_exists( $current, 'post_modified' ) && property_exists( $current, 'post_modified_gmt' )
			&& $this->only_held_columns_differ( $data, $current, array_values( $fields ) ) ) {
			$data['post_modified']     = $current->post_modified;
			$data['post_modified_gmt'] = $current->post_modified_gmt;
		}

		return $data;
	}

	/**
	 * R-22 — whether every column in $data other than the modified dates already
	 * equals the stored row (the held columns having been restored by the caller).
	 *
	 * @param array    $data    Slashed post data about to be written.
	 * @param \WP_Post $current The stored row.
	 * @param string[] $held    Columns the hold restored (title/content/excerpt).
	 * @return bool True when the write changed nothing beyond the held columns.
	 */
	private function only_held_columns_differ( array $data, $current, array $held ): bool {
		$ignore = array_merge( $held, array( 'post_modified', 'post_modified_gmt' ) );
		foreach ( $data as $column => $value ) {
			if ( in_array( $column, $ignore, true ) || ! is_scalar( $value ) || ! property_exists( $current, $column ) ) {
				continue;
			}
			if ( (string) wp_unslash( $value ) !== (string) $current->{$column} ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether $user_id's move of $post_id into `publish`/`future` must wait for
	 * approval (the go-live gate's predicate).
	 *
	 * Versioning and version approval on, and the user does not hold approval
	 * authority (user_has_approval_authority(): administrators, the document's
	 * owner, approver roles; user 0 — WP-CLI, cron — never does).
	 *
	 * @param int  $post_id       Document ID (0 on insert: owner not known yet).
	 * @param int  $user_id       User making the write.
	 * @param bool $first_publish The document has never been live.
	 * @return bool
	 */
	public function held_for_go_live( int $post_id, int $user_id, bool $first_publish = false ): bool {
		if ( ! (bool) get_option( 'dpma_enable_versioning', true ) || ! (bool) get_option( 'dpma_enable_version_approval', false ) ) {
			return false;
		}
		if ( ! $this->user_has_approval_authority( $post_id, $user_id ) ) {
			return true;
		}
		// HD-1 — "nobody is configured to approve this document" (no owner, no
		// approver role: auto_no_approver) lets a LIVE document's edits commit,
		// the F-APPROVAL fail-open-on-function rule. It must not let a NEW
		// document skip approval: approval is on, so an approver exists
		// somewhere (can_enable_version_approval()) and administrators decide
		// it. Administrators themselves publish.
		return $first_publish
			&& ! user_can( $user_id, 'manage_options' )
			&& ! $this->has_configured_approver( $post_id );
	}

	/**
	 * Whether anyone is configured to approve $post_id's changes: its owner
	 * resolves to a user, or approver roles are set (the `auto_no_approver`
	 * case of approval_disposition() is the negation).
	 *
	 * @param int $post_id Document ID (0 = not known yet: approver roles only).
	 * @return bool
	 */
	public function has_configured_approver( int $post_id ): bool {
		$approver_roles = get_option( 'dpma_approver_roles', array() );
		return ( $post_id > 0 && $this->resolve_document_owner( $post_id ) > 0 )
			|| ( is_array( $approver_roles ) && ! empty( $approver_roles ) );
	}

	/**
	 * Whether $post_id is a go-live candidate: a document held in core
	 * `pending` whose pending entry publishes it on approval.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public function is_go_live_candidate( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post || 'pending' !== $post->post_status ) {
			return false;
		}
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		return is_array( $pending ) && ! empty( $pending['publish_on_approval'] );
	}

	/**
	 * Whether $post_id is a pending INITIAL version (S1-1): a never-published
	 * document held in `pending` for approval to publish it the first time.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public function is_initial_candidate( int $post_id ): bool {
		if ( ! $this->is_go_live_candidate( $post_id ) ) {
			return false;
		}
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		return is_array( $pending ) && ! empty( $pending['initial'] );
	}

	/**
	 * F25-01 / S1 D4 — hold the transition of a not-live document into
	 * `publish`/`future` by a user who needs approval.
	 *
	 * The rule (HD-2): a pending change never takes an approved version off the
	 * front end. A LIVE document's changes are held against the live row
	 * (hold_unapproved_write(), PHP-B02) — its content and `publish` status stay
	 * served. A document that is NOT live (never published, or taken offline)
	 * has nothing on the front end to protect, so the row itself becomes the
	 * candidate: its status goes to core `pending` (never `publish`/`future`,
	 * which cron's wp_publish_post() would make live unfiltered), the requested
	 * status and date are kept in the pending entry, and the author's text stays
	 * in the row. Approval publishes it (commit_go_live_candidate()); any later
	 * change to the row re-opens review (submit_go_live_candidate_after_write()).
	 *
	 * Taking a document offline (draft, private, trash) stays ungated.
	 *
	 * @param array    $data                Slashed post data about to be written.
	 * @param \WP_Post $current             The stored row.
	 * @param array    $unsanitized_postarr Raw post array as the writer passed it.
	 * @return array
	 */
	private function hold_go_live_write( array $data, \WP_Post $current, array $unsanitized_postarr ): array {
		$post_id = (int) $current->ID;
		$target  = (string) ( $data['post_status'] ?? $current->post_status );
		if ( ! in_array( $target, array( 'publish', 'future' ), true ) ) {
			return $data;
		}

		// P-S8-04 — a go-live is being judged: see hold_unapproved_write().
		unset( self::$held_writes[ $post_id ] );

		// A row an authority holder scheduled stays scheduled through a
		// metadata-only write; a change to what (or when) it publishes is a new
		// candidate (cron's wp_publish_post() would publish it unfiltered).
		if ( 'future' === $current->post_status && 'future' === $target
			&& ! $this->write_changes_columns( $data, $current, $unsanitized_postarr, array( 'post_title', 'post_content', 'post_excerpt', 'post_date', 'post_date_gmt' ) ) ) {
			return $data;
		}

		// S1-1 — never live (or already a pending first publish): the
		// first-publish gate. Otherwise the once-live path (F25-01).
		$first_publish = ! $this->has_gone_live( $post_id ) || $this->is_initial_candidate( $post_id );

		if ( ! $this->held_for_go_live( $post_id, get_current_user_id(), $first_publish ) ) {
			return $data;
		}

		return $this->hold_as_candidate( $data, $current, $unsanitized_postarr, $target, $first_publish );
	}

	/**
	 * Whether a write changes any of $columns from the stored row, judged on
	 * what the writer asked for (the unsanitized input when it carries the
	 * column).
	 *
	 * @param array    $data                Slashed post data about to be written.
	 * @param \WP_Post $current             The stored row.
	 * @param array    $unsanitized_postarr Raw post array as the writer passed it.
	 * @param string[] $columns             Columns to compare.
	 * @return bool
	 */
	private function write_changes_columns( array $data, \WP_Post $current, array $unsanitized_postarr, array $columns ): bool {
		foreach ( $columns as $column ) {
			$raw = array_key_exists( $column, $unsanitized_postarr ) ? $unsanitized_postarr[ $column ] : ( $data[ $column ] ?? '' );
			if ( (string) wp_unslash( $raw ) !== (string) ( $current->{$column} ?? '' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * S1-1 — hold a new document written straight into publish/future
	 * (`wp_insert_post()`: an importer, WP-CLI) by a user who needs approval.
	 *
	 * The owner is not known at insert time, so only administrators and
	 * approver roles pass (held_for_go_live() on post 0). The row is written
	 * as a date-floating `pending`; the requested status and date are claimed
	 * by submit_go_live_candidate_after_write() once the row exists.
	 *
	 * @param array $data Slashed post data about to be inserted.
	 * @return array
	 */
	private function hold_go_live_insert( array $data ): array {
		$target = (string) ( $data['post_status'] ?? '' );
		if ( ! in_array( $target, array( 'publish', 'future' ), true )
			|| ( $data['post_type'] ?? '' ) !== Content_Keys::document()
			|| ! $this->held_for_go_live( 0, get_current_user_id(), true ) ) {
			return $data;
		}

		self::$held_inserts[] = array(
			'post_type'  => (string) $data['post_type'],
			'post_title' => (string) wp_unslash( (string) ( $data['post_title'] ?? '' ) ),
			'post_name'  => (string) wp_unslash( (string) ( $data['post_name'] ?? '' ) ),
			'status'     => $target,
			'date'       => 'future' === $target ? (string) ( $data['post_date'] ?? '' ) : '',
			'date_gmt'   => 'future' === $target ? (string) ( $data['post_date_gmt'] ?? '' ) : '',
		);

		$data['post_status']   = 'pending';
		$data['post_date_gmt'] = '0000-00-00 00:00:00';
		return $data;
	}

	/**
	 * Rewrite a go-live write into a `pending` candidate (see hold_go_live_write()).
	 *
	 * @param array    $data                Slashed post data about to be written.
	 * @param \WP_Post $current             The stored row.
	 * @param array    $unsanitized_postarr Raw post array as the writer passed it.
	 * @param string   $target              Requested status: 'publish' or 'future'.
	 * @param bool     $initial             A first publish (S1-1).
	 * @return array
	 */
	private function hold_as_candidate( array $data, \WP_Post $current, array $unsanitized_postarr, string $target, bool $initial = false ): array {
		$post_id = (int) $current->ID;
		$user_id = get_current_user_id();

		// One change at a time (PHP-B04): another author's staged change must be
		// decided first. The transition is refused — the row keeps its status —
		// and the author is told (REST is refused earlier with a 409).
		if ( $this->has_pending_change_by_another( $post_id, $user_id ) ) {
			$data['post_status'] = $current->post_status;
			foreach ( array( 'post_date', 'post_date_gmt' ) as $column ) {
				$data[ $column ] = $current->{$column};
			}
			set_transient(
				'dpma_hold_conflict_' . $user_id,
				array(
					'post_id'  => $post_id,
					'revision' => 0,
				),
				5 * MINUTE_IN_SECONDS
			);
			self::$held_writes[ $post_id ] = 'refused';
			return $data;
		}

		// The author's own change staged while the document was live (an
		// unpublish that carried an edit) is not lost: it becomes the candidate.
		// The row is not reader-facing, so it may take the staged text; a field
		// this write changes takes the write's value instead.
		$existing = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( is_array( $existing ) && ! empty( $existing['staged_content'] ) && is_array( $existing['staged_content'] )
			&& (int) ( $existing['author'] ?? 0 ) === $user_id ) {
			$columns = array(
				'title'   => 'post_title',
				'content' => 'post_content',
				'excerpt' => 'post_excerpt',
			);
			foreach ( $columns as $key => $column ) {
				$raw = array_key_exists( $column, $unsanitized_postarr )
					? $unsanitized_postarr[ $column ]
					: ( $data[ $column ] ?? '' );
				if ( (string) wp_unslash( $raw ) === (string) $current->{$column} && isset( $existing['staged_content'][ $key ] ) ) {
					$data[ $column ] = wp_slash( (string) $existing['staged_content'][ $key ] );
				}
			}
		}

		self::$go_live_holds[ $post_id ] = array(
			'status'   => $target,
			'date'     => 'future' === $target ? (string) ( $data['post_date'] ?? '' ) : '',
			'date_gmt' => 'future' === $target ? (string) ( $data['post_date_gmt'] ?? '' ) : '',
			'initial'  => $initial,
		);

		$data['post_status'] = 'pending';
		// The row keeps its own dates: a never-published row stays date-floating,
		// and the requested schedule travels in the entry, not on a row cron could publish.
		$data['post_date']     = $current->post_date;
		$data['post_date_gmt'] = $current->post_date_gmt;
		if ( $initial ) {
			// A first publish stays date-floating even when it was a scheduled
			// row (its schedule now lives in the entry), so a withdrawal leaves
			// a never-live draft.
			$data['post_date_gmt'] = '0000-00-00 00:00:00';
		}

		self::$held_writes[ $post_id ] = 'staged';
		set_transient(
			'dpma_change_held_' . $user_id,
			array(
				'post_id' => $post_id,
				'go_live' => true,
				'initial' => $initial,
			),
			5 * MINUTE_IN_SECONDS
		);

		return $data;
	}

	/**
	 * Content hash of a candidate: the stored row under the entry's version.
	 *
	 * @param string   $version Entry version.
	 * @param \WP_Post $post    The row.
	 * @return string
	 */
	private function candidate_hash( string $version, \WP_Post $post ): string {
		return Versioning::compute_content_hash( $version, (string) $post->post_title, (string) $post->post_content, (string) $post->post_excerpt );
	}

	/**
	 * `wp_after_insert_post` (priority 5) — turn a held go-live write into the
	 * candidate's pending entry, and re-open review when a candidate changes.
	 *
	 * Runs after the row, meta and terms are written (and after save_post, so a
	 * classic metabox description is already known), for wp_insert_post(),
	 * wp_update_post() and wp_publish_post().
	 *
	 * - A go-live hold in this request: the entry is built from the STORED row
	 *   (its hash is of what is actually there) and submitted through
	 *   create_pending_version() — the PHP-B04 / R-01 notice machinery as is.
	 * - An existing candidate whose title/content/excerpt changed: the hash and
	 *   date are refreshed, the emailed link is voided and the owner notified
	 *   again. Unchanged text is a no-op (the block editor's metabox follow-up).
	 *
	 * @param int           $post_id     Post ID.
	 * @param \WP_Post      $post        Post as written.
	 * @param bool          $update      Whether this was an update.
	 * @param \WP_Post|null $post_before Post before the write (null on insert).
	 */
	public function submit_go_live_candidate_after_write( $post_id, $post, $update, $post_before = null ): void {
		$post_id = (int) $post_id;
		if ( ! ( $post instanceof \WP_Post ) || $post->post_type !== $this->document_cpt || self::$promoting_post_id === $post_id ) {
			return;
		}

		if ( isset( self::$go_live_holds[ $post_id ] ) ) {
			$target = self::$go_live_holds[ $post_id ];
			unset( self::$go_live_holds[ $post_id ] );
			if ( 'pending' === $post->post_status ) {
				$this->submit_candidate( $post, $target, true, ! empty( $target['initial'] ) );
			}
			return;
		}

		// S1-1 — a held insert: claim the newest held insert of this type,
		// title and slug (a stack: an insert made from a save_post handler of
		// another insert finishes first).
		if ( ! $update ) {
			$top = end( self::$held_inserts );
			if ( 'pending' === $post->post_status && is_array( $top )
				&& $top['post_type'] === $post->post_type && $top['post_title'] === (string) $post->post_title
				&& $top['post_name'] === (string) $post->post_name ) {
				array_pop( self::$held_inserts );
				$this->submit_candidate(
					$post,
					array(
						'status'   => $top['status'],
						'date'     => $top['date'],
						'date_gmt' => $top['date_gmt'],
					),
					true,
					true
				);
			}
			return;
		}

		if ( ! ( $post_before instanceof \WP_Post ) || ! $this->is_go_live_candidate( $post_id ) ) {
			return;
		}

		foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $column ) {
			if ( (string) $post_before->{$column} !== (string) $post->{$column} ) {
				$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
				$this->submit_candidate(
					$post,
					array(
						'status'   => (string) ( $pending['publish_status'] ?? 'publish' ),
						'date'     => (string) ( $pending['publish_date'] ?? '' ),
						'date_gmt' => (string) ( $pending['publish_date_gmt'] ?? '' ),
					),
					false,
					! empty( $pending['initial'] )
				);
				return;
			}
		}
	}

	/**
	 * Build (or refresh) a candidate's pending entry and submit it.
	 *
	 * @param \WP_Post                                              $post    The stored row.
	 * @param array{status: string, date: string, date_gmt: string} $target  Requested go-live status and dates.
	 * @param bool                                                  $fresh   A new hold in this request (else a resubmission).
	 * @param bool                                                  $initial A first publish: the entry is the seeded version, not a bump.
	 */
	private function submit_candidate( \WP_Post $post, array $target, bool $fresh, bool $initial = false ): void {
		$post_id  = (int) $post->ID;
		$user_id  = get_current_user_id();
		$existing = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		$existing = is_array( $existing ) ? $existing : array();
		$metabox  = self::$candidate_metabox_entries[ $post_id ] ?? array();
		unset( self::$candidate_metabox_entries[ $post_id ] );

		if ( $initial ) {
			// A first publish is the document's seeded version (1.0.0), stamped
			// at approval — not a bump.
			$type    = 'major';
			$version = self::first_publish_version( $post_id );
			$default = __( 'Initial Version', 'dantian-policy-management' );
			$system  = array();
		} else {
			$type    = in_array( $metabox['type'] ?? '', array( 'major', 'minor', 'patch' ), true )
				? $metabox['type']
				: ( ! empty( $existing['publish_on_approval'] ) ? (string) ( $existing['type'] ?? 'patch' ) : 'patch' );
			$version = $this->compute_next_version( $post_id, $type );
			// F-S36-06 — the automatic description is stored in the site's
			// language, with its code, not in the acting user's.
			$auto    = Versioning::system_entry( Versioning::SYSTEM_NO_DESCRIPTION );
			$default = $auto['description'];
			$system  = $auto['system'];
		}

		// Whichever description wins keeps its own code: a typed one has none, a
		// resubmission keeps the code of the entry it continues.
		if ( '' !== (string) ( $metabox['description'] ?? '' ) ) {
			$system = is_array( $metabox['system'] ?? null ) ? $metabox['system'] : array();
		} elseif ( ! empty( $existing['publish_on_approval'] ) && '' !== (string) ( $existing['description'] ?? '' ) ) {
			$system = is_array( $existing['system'] ?? null ) ? $existing['system'] : array();
		}

		$entry = array(
			'version'             => $version,
			'type'                => $type,
			'date'                => Clock::today(),
			'description'         => '' !== (string) ( $metabox['description'] ?? '' )
				? (string) $metabox['description']
				: ( ! empty( $existing['publish_on_approval'] ) && '' !== (string) ( $existing['description'] ?? '' )
					? (string) $existing['description']
					: $default ),
			// A resubmission by someone who is not held (an approver tidying the
			// candidate) keeps the original author.
			'author'              => ( $fresh || $this->held_for_go_live( $post_id, $user_id, $initial ) || empty( $existing['author'] ) )
				? $user_id
				: (int) $existing['author'],
			// CR-F-03: the row text was core-filtered as the user saving it now,
			// so the first go-live preview judges that user's right, not the
			// author's right at preview time.
			'unfiltered_html'     => current_user_can( 'unfiltered_html' ),
			'approved_by'         => 0,
			'publish_on_approval' => true,
			'publish_status'      => 'future' === $target['status'] ? 'future' : 'publish',
			'publish_date'        => 'future' === $target['status'] ? (string) $target['date'] : '',
			'publish_date_gmt'    => 'future' === $target['status'] ? (string) $target['date_gmt'] : '',
		);
		if ( array() !== $system ) {
			$entry['system'] = $system;
		}
		if ( $initial ) {
			$entry['initial'] = true;
		}
		$entry['candidate_hash'] = $this->candidate_hash( $entry['version'], $post );

		// The same candidate submitted again (Publish clicked twice, the block
		// editor's metabox follow-up): one change, one email. Only a new
		// description is taken; the emailed link stays valid.
		if ( self::is_same_candidate( $existing, $entry ) ) {
			if ( (string) ( $existing['description'] ?? '' ) !== $entry['description'] ) {
				$this->rewrite_pending_entry(
					$post_id,
					static function ( array $held ) use ( $entry ): ?array {
						if ( ! self::is_same_candidate( $held, $entry ) ) {
							return null;
						}
						$held['description'] = $entry['description'];
						return $held;
					}
				);
			}
			return;
		}

		if ( ! $fresh ) {
			// Resubmission: the owner was shown other text — void the link.
			$this->void_pending_link( $post_id, 'resubmitted' );
		}

		$this->create_pending_version( $post_id, $entry, false );
	}

	/**
	 * Whether a stored entry is the candidate $entry describes: same content, same
	 * go-live target.
	 *
	 * @param array<string, mixed> $stored The stored pending entry.
	 * @param array<string, mixed> $entry  The candidate entry just built.
	 * @return bool
	 */
	private static function is_same_candidate( array $stored, array $entry ): bool {
		return ! empty( $stored['publish_on_approval'] )
			&& (string) ( $stored['candidate_hash'] ?? '' ) === $entry['candidate_hash']
			&& (string) ( $stored['publish_status'] ?? '' ) === $entry['publish_status']
			&& (string) ( $stored['publish_date_gmt'] ?? '' ) === $entry['publish_date_gmt'];
	}

	/**
	 * Change a candidate's pending entry in place, under the entry's claim.
	 *
	 * The entry is read again under the claim: a decision that just finished has
	 * cleared it, and writing back an earlier read would undo that clear. While
	 * another request holds the claim nothing is written and the author is told,
	 * as a hold refused for the same reason is (refuse_hold()). The row needs no
	 * revert here: only the entry's text was on its way in.
	 *
	 * @param int      $post_id Document ID.
	 * @param callable $change  Given the entry read under the claim: the entry to store, or null to leave it.
	 * @return void
	 */
	private function rewrite_pending_entry( int $post_id, callable $change ): void {
		if ( ! self::claim_pending_entry( $post_id, true ) ) {
			set_transient(
				'dpma_hold_conflict_' . get_current_user_id(),
				array(
					'post_id'  => $post_id,
					'revision' => 0,
				),
				5 * MINUTE_IN_SECONDS
			);
			return;
		}

		try {
			wp_cache_delete( $post_id, 'post_meta' );
			$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
			$changed = is_array( $pending ) && array() !== $pending ? $change( $pending ) : null;
			if ( null !== $changed ) {
				update_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, wp_slash( $changed ) );
			}
		} finally {
			self::release_pending_entry( $post_id );
		}
	}

	/**
	 * Fold the classic / block-editor metabox's Version & Changelog input into
	 * a go-live candidate instead of holding the row's content (save_post).
	 *
	 * A candidate's row IS the change: the save_post hold
	 * (hold_saved_content_for_approval()) would compare it with the last
	 * snapshot and revert it. In the request that made the hold the entry does
	 * not exist yet (it is created on wp_after_insert_post), so the input is
	 * left for submit_candidate(); on a later request (the block editor's
	 * metabox save) it updates the entry and sends a notice still owed.
	 *
	 * @param int    $post_id     Document ID.
	 * @param string $description The change description of this save's Version Intent.
	 * @param string $type        The change type of this save's Version Intent ('major' | 'minor' | 'patch', or '').
	 * @return bool True when the save was a candidate's (the caller stops).
	 */
	private function fold_metabox_entry_into_candidate( int $post_id, string $description, string $type ): bool {
		if ( ! isset( self::$go_live_holds[ $post_id ] ) && ! $this->is_go_live_candidate( $post_id ) ) {
			return false;
		}

		if ( isset( self::$go_live_holds[ $post_id ] ) ) {
			if ( '' !== $description ) {
				self::$candidate_metabox_entries[ $post_id ] = array(
					'description' => $description,
					'type'        => $type,
				);
			}
			return true;
		}

		if ( '' !== $description ) {
			$this->rewrite_pending_entry(
				$post_id,
				function ( array $pending ) use ( $post_id, $description, $type ): ?array {
					if ( empty( $pending['publish_on_approval'] ) ) {
						return null;
					}
					$pending['description'] = $description;
					if ( '' !== $type && empty( $pending['initial'] ) && $type !== ( $pending['type'] ?? '' ) ) {
						$pending['type']    = $type;
						$pending['version'] = $this->compute_next_version( $post_id, $type );
						$post               = get_post( $post_id );
						if ( $post ) {
							$pending['candidate_hash'] = $this->candidate_hash( $pending['version'], $post );
						}
					}
					return $pending;
				}
			);
		}

		$this->send_owed_approval_notice( $post_id );
		return true;
	}

	/**
	 * Approve a go-live candidate: publish the row it holds.
	 *
	 * THE call site for promoting a candidate: the status write goes through
	 * promote_content(), the version through commit_version(). Preconditions: the row is still `pending` and its hash
	 * equals the candidate's — else nothing is written and false is returned (a
	 * withdrawn or changed candidate; callers report "could not approve").
	 *
	 * @param int                  $post_id     Document ID.
	 * @param array<string, mixed> $pending     The pending entry.
	 * @param int                  $approved_by Approver (0 = none resolved: an emailed link with no signer).
	 * @return bool
	 */
	private function commit_go_live_candidate( int $post_id, array $pending, int $approved_by ): bool {
		$post = get_post( $post_id );
		if ( ! $post || 'pending' !== $post->post_status || ! $this->candidate_row_is_reviewed( $pending, $post ) ) {
			return false;
		}

		$status = 'future' === ( $pending['publish_status'] ?? '' ) ? 'future' : 'publish';
		// F-S48-01 — the row is the reviewed text (its hash, just checked), which
		// core filtered as its writer when it was stored. A status-only write
		// would re-run KSES over it as the approver (or, for the emailed link and
		// cron, as nobody) and could only alter it: an unfiltered-HTML author's
		// embed would be stripped and what goes live would differ from what was
		// reviewed. It is re-written verbatim.
		$fields = array(
			'status'          => $status,
			'unfiltered_html' => true,
		);
		if ( 'future' === $status && '' !== (string) ( $pending['publish_date'] ?? '' ) ) {
			$fields['date']     = (string) $pending['publish_date'];
			$fields['date_gmt'] = (string) ( $pending['publish_date_gmt'] ?? '' );
		}

		// The approved version goes live through the write gate (PHP-B02); the
		// row already holds the candidate's text, so only its status is written.
		// F25-04 — a failed write leaves the candidate pending.
		if ( ! self::promote_content( $post_id, $fields, $approved_by ) ) {
			return false;
		}

		return $this->finalise_candidate( $post_id, $pending, $approved_by );
	}

	/**
	 * Whether a go-live candidate's row still holds the text that was submitted
	 * for review: its hash equals the entry's `candidate_hash`.
	 *
	 * @param array<string, mixed> $pending The pending entry.
	 * @param \WP_Post             $post    The stored row.
	 * @return bool
	 */
	private function candidate_row_is_reviewed( array $pending, \WP_Post $post ): bool {
		return hash_equals( (string) ( $pending['candidate_hash'] ?? '' ), $this->candidate_hash( (string) ( $pending['version'] ?? '' ), $post ) );
	}

	/**
	 * A pending entry without the go-live and stall bookkeeping, as a changelog record.
	 *
	 * @param array<string, mixed> $entry Pending entry.
	 * @return array<string, mixed>
	 */
	private function strip_candidate_keys( array $entry ): array {
		unset( $entry['staged_content'], $entry['publish_on_approval'], $entry['publish_status'], $entry['publish_date'], $entry['publish_date_gmt'], $entry['candidate_hash'], $entry['initial'], $entry['stall_flagged'] );
		return $entry;
	}

	/**
	 * Delete a document's pending-version meta and any notice still owed.
	 *
	 * @param int $post_id Document ID.
	 */
	private function clear_pending_meta( int $post_id ): void {
		delete_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW );
		delete_post_meta( $post_id, '_dpma_pending_token' );
		delete_post_meta( $post_id, '_dpma_pending_token_expiry' );
		// R-01 — resolved before its notice went out: nothing is owed any more.
		if ( get_post_meta( $post_id, '_dpma_pending_notify_owed', true ) ) {
			$this->clear_owed_notice( $post_id );
		}
	}

	/**
	 * `transition_post_status` — a candidate leaving `pending` other than by
	 * approval or rejection.
	 *
	 * - Into `publish`/`future`: someone with approval authority published it
	 *   (the gate let them). Their publish is the approval: the version is
	 *   recorded with them as approver (0 when approval is off).
	 *   F-S48-03 — a status change can bypass the gate (wp_publish_post() is a
	 *   direct row update; WP-CLI and cron run as nobody), so authority is
	 *   checked here, not inferred: with approval on and a publisher without
	 *   authority, the version is recorded with no approver and `via` =
	 *   DECISION_VIA_UNAPPROVED_PUBLISH, and a warning is logged. The publish
	 *   itself is not reverted (a status transition cannot safely undo itself).
	 * - Into `draft`/`private`/`trash`: the candidate was withdrawn — the pending
	 *   entry and its link are dropped, `dpma_pending_version_withdrawn` fires.
	 *   No author email.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public function on_candidate_status_transition( $new_status, $old_status, $post ): void {
		if ( 'pending' !== $old_status || 'pending' === $new_status || ! ( $post instanceof \WP_Post ) || $post->post_type !== $this->document_cpt ) {
			return;
		}
		$post_id = (int) $post->ID;
		if ( self::$promoting_post_id === $post_id || self::$rejecting_post_id === $post_id ) {
			return;
		}
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( ! is_array( $pending ) || empty( $pending['publish_on_approval'] ) ) {
			return;
		}

		if ( in_array( $new_status, array( 'publish', 'future' ), true ) ) {
			if ( ! (bool) get_option( 'dpma_enable_version_approval', false ) ) {
				$this->finalise_candidate( $post_id, $pending, 0 );
				return;
			}

			$publisher = get_current_user_id();
			if ( $this->user_has_approval_authority( $post_id, $publisher ) ) {
				$this->finalise_candidate( $post_id, $pending, $publisher );
				return;
			}

			Event_Log::warning(
				'candidate_published_unapproved',
				array(
					'document_id' => $post_id,
					'version'     => (string) ( $pending['version'] ?? '' ),
					'new_status'  => $new_status,
				)
			);
			self::$decision_channels[ $post_id ] = self::DECISION_VIA_UNAPPROVED_PUBLISH;
			try {
				$this->finalise_candidate( $post_id, $pending, 0 );
			} finally {
				unset( self::$decision_channels[ $post_id ] );
			}
			return;
		}

		$this->clear_pending_meta( $post_id );
		/**
		 * Fires when a document awaiting approval to go live is withdrawn
		 * (switched back to draft, made private or trashed) before a decision.
		 *
		 * @param int   $post_id Document ID.
		 * @param array $entry   The withdrawn pending entry.
		 */
		do_action( 'dpma_pending_version_withdrawn', $post_id, $pending );
	}

	/**
	 * Record a published candidate's version (it is live: approved through
	 * commit_go_live_candidate(), or published directly by someone with
	 * authority).
	 *
	 * S1-1 — a FIRST publish records the document's 1.0.0 version instead of
	 * bumping (see commit_version()'s `initial` argument).
	 * Otherwise the version is computed now, against the version live at
	 * approval.
	 *
	 * @param int                  $post_id  Document ID.
	 * @param array<string, mixed> $pending  The pending entry.
	 * @param int                  $approver Approver to record (0 = none).
	 * @return bool
	 */
	private function finalise_candidate( int $post_id, array $pending, int $approver ): bool {
		$initial = ! empty( $pending['initial'] );
		if ( ! $initial ) {
			$pending['type'] = in_array( $pending['type'] ?? '', array( 'major', 'minor', 'patch' ), true ) ? (string) $pending['type'] : 'patch';
			unset( $pending['version'] );
		}
		return $this->commit_version(
			$post_id,
			$pending,
			array(
				'approved_by'  => $approver,
				'from_pending' => true,
				'initial'      => $initial,
			)
		);
	}

	/**
	 * PHP-B02 / PHP-B04 — refuse a REST write that would collide with another
	 * author's pending change, BEFORE anything is written.
	 *
	 * The write gate cannot fail a write (wp_insert_post_data has no error path),
	 * so for REST — which includes the block editor's own save — the collision is
	 * caught on `rest_pre_insert_{cpt}`: the editor shows the error and the
	 * author's text stays in the editor instead of being discarded.
	 *
	 * @param \stdClass|\WP_Error   $prepared_post Post about to be inserted.
	 * @param \WP_REST_Request|null $request       Request (unused).
	 * @return \stdClass|\WP_Error
	 */
	public function refuse_conflicting_rest_write( $prepared_post, $request = null ) {
		if ( ! is_object( $prepared_post ) || is_wp_error( $prepared_post ) || empty( $prepared_post->ID ) ) {
			return $prepared_post;
		}

		$post_id = (int) $prepared_post->ID;
		$current = get_post( $post_id );
		if ( ! $current ) {
			return $prepared_post;
		}

		if ( 'publish' === $current->post_status ) {
			$changes = false;
			foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $column ) {
				if ( isset( $prepared_post->{$column} ) && (string) $prepared_post->{$column} !== (string) $current->{$column} ) {
					$changes = true;
					break;
				}
			}
			$conflict = $changes && $this->requires_approval_hold( $post_id );
		} else {
			// F25-01 — the go-live gate refuses a not-live document's transition
			// into publish/future while another author's change is pending
			// (hold_as_candidate()); refuse it here first so the editor keeps
			// the text and shows why.
			$target   = (string) ( $prepared_post->post_status ?? '' );
			$conflict = in_array( $target, array( 'publish', 'future' ), true )
				&& $this->has_gone_live( $post_id )
				&& $this->held_for_go_live( $post_id, get_current_user_id() );
		}

		if ( $conflict && $this->has_pending_change_by_another( $post_id, get_current_user_id() ) ) {
			// R-08 — say whose change is pending, which version, since when and
			// where to see it, so the editor can render a useful locked state
			// instead of a bare sentence the author keeps re-triggering.
			$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
			$summary = $this->pending_change_summary( $post_id, is_array( $pending ) ? $pending : array() );
			$data    = array(
				'status'          => 409,
				'pending_author'  => $summary['author_name'],
				'pending_version' => $summary['version'],
				'submitted'       => $summary['submitted'],
				'preview_url'     => $summary['preview_url'],
				'pending_status'  => $summary['status'],
			);
			// F-S7-03 — the editor's locked state offers Approve / Reject on this
			// change, and both are bound to its fingerprint. Hand the fingerprint
			// (and whether Approve is open) only to a user who may decide it; the
			// panel offers neither decision without it.
			if ( $this->user_can_decide_pending( $post_id ) ) {
				$data['fingerprint'] = $summary['fingerprint'];
				$data['can_approve'] = $this->user_can_approve_pending( $post_id );
				// Why Approve is withheld, in words, when it is ('' when it is open).
				$data['approve_withheld_note'] = $this->approve_withheld_note( $post_id );
			}
			return new \WP_Error(
				'dpma_pending_change_exists',
				__( 'Another change to this document is already awaiting approval. It must be approved or rejected before you can save changes to the content.', 'dantian-policy-management' ),
				$data
			);
		}

		return $prepared_post;
	}

	/**
	 * C-01 / F23-02 — refuse a REST write that changes an approval input the
	 * writer has no authority over, BEFORE anything is written.
	 *
	 * The meta auth_callback (authorize_meta_write()) refuses the meta write,
	 * but core writes the post row first and the meta after it, so on its own
	 * it would leave a half-applied save (content saved, owner refused, error
	 * shown). Checked on `rest_pre_insert_{cpt}` for every approval-sensitive
	 * key the request carries that REST exposes: a value that differs from the
	 * stored one (after the key's own sanitizer) and is not authorised fails
	 * the whole request with 403. Unchanged values pass — the block editor
	 * re-sends the whole meta object on every save.
	 *
	 * An unchanged key the user may not write also leaves the request: core only
	 * skips the auth_callback for a value equal to an existing row, so a key with
	 * no row would be refused after the post row is written, for a value that
	 * changes nothing.
	 *
	 * @param \stdClass|\WP_Error $prepared_post Post about to be inserted.
	 * @param \ArrayAccess|null   $request       REST request.
	 * @return \stdClass|\WP_Error
	 */
	public function refuse_unauthorised_authority_input( $prepared_post, $request = null ) {
		if ( ! is_object( $prepared_post ) || $prepared_post instanceof \WP_Error || ! ( $request instanceof \ArrayAccess ) ) {
			return $prepared_post;
		}

		$meta = $request['meta'] ?? null;
		if ( ! is_array( $meta ) || array() === $meta ) {
			return $prepared_post;
		}

		$post_id = (int) ( $prepared_post->ID ?? 0 );
		$user_id = get_current_user_id();
		$keys    = array_intersect( $this->approval_sensitive_meta_keys(), self::REST_EDITOR_META_KEYS, array_keys( $meta ) );

		foreach ( $keys as $key ) {
			$submitted = sanitize_meta( $key, $meta[ $key ], 'post', $this->document_cpt );
			$stored    = $post_id > 0 ? get_post_meta( $post_id, $key, true ) : '';
			$unchanged = self::meta_storage_form( $submitted ) === self::meta_storage_form( $stored );
			$permitted = $this->authorize_meta_write( true, $key, $post_id, $user_id );
			if ( $unchanged && ! $permitted ) {
				unset( $meta[ $key ] );
			}
			if ( ! $unchanged && ! $permitted ) {
				// F-S43-04 — whole sentences, never the raw meta key: only the owner
				// decides who approves; any other key an extension marked sensitive
				// is named generically (the key stays in the error data below).
				$message = 'dpma_document_owner' === $key
					? __( 'You cannot change the document owner on this document: it decides who approves changes, and your changes need approval. Ask the document owner or an administrator.', 'dantian-policy-management' )
					: __( 'You cannot change this approval setting on this document: changes to it need approval, and your changes need approval. Ask the document owner or an administrator.', 'dantian-policy-management' );
				return new \WP_Error(
					'dpma_approval_input_locked',
					$message,
					array(
						'status' => 403,
						'field'  => $key,
					)
				);
			}
		}

		$request['meta'] = $meta;

		return $prepared_post;
	}

	/**
	 * A meta value as the database row would hold it, so a sanitised value and a
	 * read one compare like with like.
	 *
	 * Core stores a scalar as a string: a sanitised true is the row's '1', and a
	 * false is the row's ''. A key with no row reads as its registered default,
	 * the boolean itself, so both sides go through here. Neither side is
	 * sanitised again: a stored value the sanitiser would alter must stay itself,
	 * or every value it rejects would read as unchanged.
	 *
	 * @param mixed $value Meta value.
	 * @return mixed
	 */
	private static function meta_storage_form( $value ) {
		return is_scalar( $value ) ? (string) $value : maybe_serialize( $value );
	}

	/**
	 * R-08 / R-10 — what the editor shows about a pending change.
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $pending The pending entry (as stored).
	 * @return array{version: string, submitted: string, author: int, author_name: string, description: string, preview_url: string, fingerprint: string, go_live: string, status: string}
	 */
	private function pending_change_summary( int $post_id, array $pending ): array {
		$author = (int) ( $pending['author'] ?? 0 );
		return array(
			'version'     => (string) ( $pending['version'] ?? '' ),
			'submitted'   => (string) ( $pending['date'] ?? '' ),
			'author'      => $author,
			'author_name' => $this->user_display_name( $author ),
			'description' => (string) ( $pending['description'] ?? '' ),
			// The same pending-version preview the metabox, the approvals queue
			// and the approval email link to (Document_Template::init_preview_mode()
			// grants it to anyone who can edit the document, to the owner and
			// approvers named on it, to anyone who may decide the change, and to a
			// bearer of the derived preview token, which only the email's link carries).
			'preview_url' => (string) add_query_arg( array( 'dpma_preview_version' => '1' ), get_permalink( $post_id ) ),
			// F-S32-01 — what an Approve / Reject from this view is bound to.
			'fingerprint' => self::fingerprint_of_pending( $pending ),
			// LEAD-8 — and when it goes live (bound by the fingerprint).
			'go_live'     => self::pending_go_live_label( $pending ),
			// The sentence the panel prints for where the change stands.
			'status'      => self::pending_status_text( $post_id, $pending ),
		);
	}

	/**
	 * The sentence the Version & Changelog panel prints for a pending change.
	 *
	 * Finished text, built on the server so the panel branches on nothing: a
	 * go-live candidate (the document itself waits in `pending`) reads
	 * "Awaiting approval to publish"; any other change reads "Pending approval".
	 * It names no owner, because the deciders are the approvers (D0078) and a
	 * document may have none named.
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $pending The pending entry (as stored).
	 * @return string Plain text; the panel escapes it at output.
	 */
	private static function pending_status_text( int $post_id, array $pending ): string {
		$version   = (string) ( $pending['version'] ?? '' );
		$submitted = (string) ( $pending['date'] ?? '' );
		$post = get_post( $post_id );
		if ( $post instanceof \WP_Post && 'pending' === $post->post_status ) {
			/* translators: 1: pending version number, 2: date the change was submitted. */
			$format = __( 'Awaiting approval to publish — v%1$s · submitted %2$s', 'dantian-policy-management' );
		} else {
			/* translators: 1: pending version number, 2: date the change was submitted. */
			$format = __( 'Pending approval — v%1$s · submitted %2$s', 'dantian-policy-management' );
		}
		$text = sprintf( $format, $version, $submitted );

		/**
		 * Filters the sentence the Version & Changelog panel prints for the
		 * change awaiting approval.
		 *
		 * @since 1.0.0
		 *
		 * @param string               $text    The finished sentence, version and date filled in.
		 * @param int                  $post_id Document ID.
		 * @param array<string, mixed> $pending The pending entry (as stored).
		 */
		$filtered = apply_filters( 'dpma_pending_status_text', $text, $post_id, $pending );
		return is_string( $filtered ) && '' !== $filtered ? $filtered : $text;
	}

	/**
	 * FREE-L4 — what the emailed approve / reject pages say about the pending change.
	 *
	 * A public, slimmer sibling of pending_change_summary(), for the token pages,
	 * which must name the change they ask an owner to decide. The values are raw:
	 * the caller escapes at output. Left out on purpose: `fingerprint`, and
	 * `preview_url`: that URL carries no token, so it serves only a signed-in viewer
	 * who can edit the document, is named on it or may decide the change
	 * (Document_Template::init_preview_mode()), and the token page's visitor need
	 * not be signed in. Such a visitor previews through the approval email's own
	 * link, which carries the derived preview token to the owner or, with no owner,
	 * to the administrator account or every holder of an eligible role.
	 *
	 * The title is the real one, with no neutral label (D0067): the request mail
	 * carries the decision links only to a recipient who may view the document
	 * (Email::send_version_approval_request()), and being named reads it (D0078):
	 * the owner the link is bound to (Approver_Rule::link_signer()), or the holders
	 * of an eligible role while the change waits on them. The page names the
	 * document to the same people the mail did.
	 *
	 * @param int $post_id Document ID.
	 * @return array{title: string, version: string, type_label: string, author_name: string, submitted: string, description: string}|null Null when nothing is pending.
	 */
	public function public_pending_summary( int $post_id ): ?array {
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( ! is_array( $pending ) || array() === $pending ) {
			return null;
		}
		$post = get_post( $post_id );
		return array(
			'title'       => $post ? (string) $post->post_title : '',
			'version'     => (string) ( $pending['version'] ?? '' ),
			'type_label'  => Document_Template::version_type_badge( (string) ( $pending['type'] ?? 'minor' ) )['label'],
			'author_name' => $this->user_display_name( (int) ( $pending['author'] ?? 0 ) ),
			'submitted'   => (string) ( $pending['date'] ?? '' ),
			'description' => (string) ( $pending['description'] ?? '' ),
		);
	}

	/**
	 * LEAD-8 — when a go-live candidate is asked to go live, in the site's
	 * timezone: the scheduled time of a candidate submitted as `future`, else ''
	 * (it goes live on approval, or the entry is not a go-live candidate).
	 *
	 * The schedule is part of what an approver decides (fingerprint_of_pending()
	 * binds it), so every surface offering the decision shows it.
	 *
	 * @param array<string, mixed> $pending Pending entry as stored.
	 * @return string The formatted site-local date and time, or ''.
	 */
	public static function pending_go_live_time( array $pending ): string {
		if ( empty( $pending['publish_on_approval'] ) || 'future' !== ( $pending['publish_status'] ?? '' ) ) {
			return '';
		}
		return Clock::format_utc_for_site( (string) ( $pending['publish_date_gmt'] ?? '' ) );
	}

	/**
	 * LEAD-8 — the line a decision surface shows for a go-live candidate's
	 * requested go-live: scheduled for a time, or immediately on approval.
	 *
	 * @param array<string, mixed> $pending Pending entry as stored.
	 * @return string The translated line, or '' when the entry is not a go-live candidate.
	 */
	public static function pending_go_live_label( array $pending ): string {
		if ( empty( $pending['publish_on_approval'] ) ) {
			return '';
		}
		$when = self::pending_go_live_time( $pending );
		if ( '' === $when ) {
			return __( 'Goes live immediately on approval', 'dantian-policy-management' );
		}
		/* translators: %s: date and time the document is scheduled to go live, in the site's timezone */
		return sprintf( __( 'Scheduled to go live on %s', 'dantian-policy-management' ), $when );
	}

	/**
	 * F-S32-01 — fingerprint of the change pending on $post_id, '' when none.
	 *
	 * Every surface that offers Approve / Reject renders it, and posts it back
	 * with the decision, so decide_pending() can tell whether the change being
	 * decided is the one the approver was shown.
	 *
	 * @param int $post_id Document ID.
	 * @return string 64-char hex, or ''.
	 */
	public function pending_fingerprint( int $post_id ): string {
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		return is_array( $pending ) && array() !== $pending ? self::fingerprint_of_pending( $pending ) : '';
	}

	/**
	 * F-S32-01 — the fingerprint of a pending entry.
	 *
	 * Covers everything an approver judges: the version and change type, the
	 * changelog text, who submitted it and when, the staged content (with the
	 * capability it was judged by) and, for a document held on its way to going
	 * live, the hash of the row that is the change and when it is to go live
	 * (LEAD-8: the requested status and UTC date, which approval applies). Each
	 * part is length-prefixed, so no two different entries share a canonical
	 * form. A change to the canonical form bumps its tag (`dpma_pending/N`):
	 * a fingerprint rendered under the old form then reads as stale once.
	 *
	 * @param array<string, mixed> $pending Pending entry as stored.
	 * @return string 64-char hex.
	 */
	private static function fingerprint_of_pending( array $pending ): string {
		$staged = is_array( $pending['staged_content'] ?? null ) ? $pending['staged_content'] : array();
		$parts  = array(
			'dpma_pending/2',
			(string) ( $pending['version'] ?? '' ),
			(string) ( $pending['type'] ?? '' ),
			(string) ( $pending['description'] ?? '' ),
			(string) (int) ( $pending['author'] ?? 0 ),
			(string) ( $pending['date'] ?? '' ),
			(string) ( $staged['title'] ?? '' ),
			(string) ( $staged['content'] ?? '' ),
			(string) ( $staged['excerpt'] ?? '' ),
			empty( $staged['unfiltered_html'] ) ? '0' : '1',
			(string) ( $pending['candidate_hash'] ?? '' ),
			empty( $pending['publish_on_approval'] ) ? '0' : '1',
			(string) ( $pending['publish_status'] ?? '' ),
			(string) ( $pending['publish_date_gmt'] ?? '' ),
		);

		$canonical = '';
		foreach ( $parts as $part ) {
			$canonical .= strlen( $part ) . ':' . $part . ';';
		}

		return hash( 'sha256', $canonical );
	}

	/**
	 * F-S32-01 — THE decision on a pending change: approve or reject it.
	 *
	 * Every interactive decision path (the editor panel and metabox AJAX, the
	 * approvals queue, the [dpma_pending_approvals] shortcode) calls this with
	 * the fingerprint of the change the approver was shown
	 * (pending_fingerprint(), rendered with the buttons). A change re-staged or
	 * edited since then is refused as DECISION_STALE and left untouched: the
	 * approver reviews it again rather than publishing — or discarding — text
	 * nobody reviewed. The emailed-token routes pass null: their token is voided
	 * whenever the change is re-staged, so the token is the binding.
	 *
	 * Authorisation is the caller's (user_can_decide_pending(), or the token).
	 *
	 * F-S32-03 — the decision is claimed: a per-document Option_Lock (INSERT
	 * IGNORE, atomic; never add_option()) is taken BEFORE the entry is read, the
	 * entry is read and checked under it, and the claim is released in a
	 * `finally`. Read, promote, stamp and clear are not atomic on their own, so
	 * two concurrent decisions (two approvers, a double click, the emailed link
	 * and the queue) would otherwise both commit the change — a duplicate
	 * changelog entry, a second `dpma_version_approved`, a second
	 * re-acknowledgement campaign. The second one is answered DECISION_BUSY.
	 *
	 * @param int         $post_id              Document ID.
	 * @param string      $decision             `approve` or `reject`.
	 * @param string|null $expected_fingerprint The reviewed change's fingerprint
	 *                                          ('' = not sent: stale), or null
	 *                                          when the caller is bound otherwise.
	 * @param int         $by                   Who decided (0 = reject_pending_version()'s default).
	 * @param string      $reason               Rejection reason (reject only).
	 * @return string One of the DECISION_* outcomes.
	 */
	public function decide_pending( int $post_id, string $decision, ?string $expected_fingerprint, int $by = 0, string $reason = '' ): string {
		if ( ! in_array( $decision, array( 'approve', 'reject' ), true ) ) {
			return self::DECISION_FAILED;
		}

		if ( ! self::claim_pending_entry( $post_id ) ) {
			return self::DECISION_BUSY;
		}

		try {
			return $this->decide_pending_claimed( $post_id, $decision, $expected_fingerprint, $by, $reason );
		} finally {
			self::release_pending_entry( $post_id );
		}
	}

	/**
	 * F-S44-04 — decide_pending() for the emailed approve/reject link.
	 *
	 * The link's token is document-scoped: with no owner it goes to the
	 * administrator account when it may decide the change, else to every holder of
	 * an eligible role (else the admin address), so the redemption cannot know who
	 * clicked. The decision then records HOW it was made — `via` =
	 * DECISION_VIA_EMAILED_LINK on the committed changelog entry, or on the
	 * rejected entry `dpma_version_rejected` carries — instead of a bare 0. No
	 * approver is invented and no recipient list is stored. An approver who does
	 * resolve (the owner) is recorded as before, with no `via`.
	 *
	 * @param int         $post_id              Document ID.
	 * @param string      $decision             `approve` or `reject`.
	 * @param string|null $expected_fingerprint See decide_pending().
	 * @param int         $by                   Who decided (0 = unresolved).
	 * @param string      $reason               Rejection reason (reject only).
	 * @return string One of the DECISION_* outcomes.
	 */
	public function decide_pending_by_link( int $post_id, string $decision, ?string $expected_fingerprint, int $by = 0, string $reason = '' ): string {
		self::$decision_channels[ $post_id ] = self::DECISION_VIA_EMAILED_LINK;
		try {
			return $this->decide_pending( $post_id, $decision, $expected_fingerprint, $by, $reason );
		} finally {
			unset( self::$decision_channels[ $post_id ] );
		}
	}

	/**
	 * F-S44-04 — stamp the in-flight decision's channel on its record when no
	 * decider was resolved.
	 *
	 * @param int                  $post_id    Document ID.
	 * @param array<string, mixed> $record     Changelog entry or pending entry.
	 * @param bool                 $unresolved Whether nobody is recorded as the decider.
	 * @return array<string, mixed>
	 */
	private static function with_decision_channel( int $post_id, array $record, bool $unresolved ): array {
		$via = self::$decision_channels[ $post_id ] ?? '';
		if ( '' !== $via && $unresolved ) {
			$record['via'] = $via;
		}
		return $record;
	}

	/**
	 * D0079 / D0080 — record on a committed entry that its author approved it.
	 *
	 * Here, in the one version writer, so no commit path can forget: a scheduled
	 * version, whose entry is rebuilt from a fixed field list, is marked as it goes
	 * live. A never-held save only takes the mark. A held change its author signed
	 * also says whether anyone else could have, and when nobody could, that is the
	 * D0079 exception and is logged.
	 *
	 * With approval switched off nothing waited on anyone, so the field is a note
	 * and is left alone.
	 *
	 * @param int                  $post_id      Document ID.
	 * @param array<string, mixed> $record       Changelog entry.
	 * @param bool                 $from_pending Whether the entry was the pending version.
	 * @return array<string, mixed>
	 */
	private static function with_self_approval( int $post_id, array $record, bool $from_pending ): array {
		$approver = $record['approved_by'] ?? 0;
		if ( ! is_numeric( $approver ) || (int) $approver <= 0 || (int) ( $record['author'] ?? 0 ) !== (int) $approver ) {
			return $record;
		}
		if ( ! $from_pending && ! get_option( 'dpma_enable_version_approval', false ) ) {
			return $record;
		}

		$record['self_approved'] = true;
		if ( $from_pending && ! Approver_Rule::another_eligible_exists( $post_id, (int) $approver ) ) {
			$record['no_other_approver'] = true;
			Event_Log::warning(
				'approval_self_approved',
				array(
					'document_id' => $post_id,
					'approved_by' => (int) $approver,
				)
			);
		}

		return $record;
	}

	/**
	 * F-03 — the keys that say why a change went live with no approver: approval
	 * is on and nobody is configured who could approve it ('auto_no_approver').
	 * `applied_by` is the current user, who applied the change. Owner ruling F2
	 * (2026-11-09): `approved_by` stays 0.
	 *
	 * @return array{via:string,applied_by:int}
	 */
	protected static function no_approver_reason(): array {
		return array(
			'via'        => self::DECISION_VIA_NO_APPROVER,
			'applied_by' => get_current_user_id(),
		);
	}

	/**
	 * F-S44-04 — the line a version history shows for an approval nobody can be
	 * named for: its channel. Names no one. F-S48-03 — or that the version went
	 * live without an approval. D0079 / D0080 — or that its author approved it.
	 * F-03 — or that no approver is configured, with who applied the change (a
	 * name: a caller shows this label only where it may show staff names).
	 *
	 * @param array<string, mixed> $entry Changelog entry.
	 * @return string The translated label, or '' when the entry names an
	 *                independent approver or records no known channel.
	 */
	public static function decision_channel_label( array $entry ): string {
		if ( ! empty( $entry['self_approved'] ) ) {
			return ! empty( $entry['no_other_approver'] )
				? __( 'Self-approved: no other approver was available', 'dantian-policy-management' )
				: __( 'Self-approved', 'dantian-policy-management' );
		}
		if ( ! empty( $entry['approved_by'] ) ) {
			return '';
		}
		switch ( $entry['via'] ?? '' ) {
			case self::DECISION_VIA_EMAILED_LINK:
				return __( 'Approved via emailed link', 'dantian-policy-management' );
			case self::DECISION_VIA_UNAPPROVED_PUBLISH:
				return __( 'Published without approval', 'dantian-policy-management' );
			case self::DECISION_VIA_NO_APPROVER:
				$applier = is_numeric( $entry['applied_by'] ?? null ) && (int) $entry['applied_by'] > 0
					? get_userdata( (int) $entry['applied_by'] )
					: false;
				return $applier
					/* translators: %s: name of the person who applied the change. */
					? sprintf( __( 'No approver configured: applied by %s', 'dantian-policy-management' ), $applier->display_name )
					: __( 'No approver configured', 'dantian-policy-management' );
			default:
				return '';
		}
	}

	/**
	 * The body of decide_pending(), for a caller that already holds the
	 * document's pending-entry claim (claim_pending_entry()).
	 *
	 * The entry is read here, under the claim: a decision that just finished
	 * has cleared it.
	 *
	 * @param int         $post_id              Document ID.
	 * @param string      $decision             `approve` or `reject`.
	 * @param string|null $expected_fingerprint See decide_pending().
	 * @param int         $by                   Who decided.
	 * @param string      $reason               Rejection reason (reject only).
	 * @return string One of the DECISION_* outcomes.
	 */
	private function decide_pending_claimed( int $post_id, string $decision, ?string $expected_fingerprint, int $by = 0, string $reason = '' ): string {
		if ( ! in_array( $decision, array( 'approve', 'reject' ), true ) ) {
			return self::DECISION_FAILED;
		}

		wp_cache_delete( $post_id, 'post_meta' );
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( ! is_array( $pending ) || array() === $pending ) {
			return self::DECISION_NONE;
		}

		if ( null !== $expected_fingerprint && ! hash_equals( self::fingerprint_of_pending( $pending ), $expected_fingerprint ) ) {
			return self::DECISION_STALE;
		}

		$recorded = 'approve' === $decision
			? $this->apply_pending_version( $post_id, $by )
			: $this->reject_pending_version( $post_id, $reason, $by );

		return $recorded ? self::DECISION_DECIDED : self::DECISION_FAILED;
	}

	/**
	 * F-S32-03 / F-S42-02 / F-S43-03 — take the document's pending-entry claim.
	 *
	 * One per-document claim (an Option_Lock row, INSERT IGNORE; never
	 * add_option()) serialises everything that reads and then rewrites or
	 * clears the pending entry: every decision (decide_pending()), the
	 * author's own promotion of a held change (promote_own_gate_held_change()),
	 * every hold (create_pending_version()) and every in-place change to a
	 * candidate's entry (rewrite_pending_entry()).
	 *
	 * Between requests it is exclusive. Within one request a decision is never
	 * nested in another (a decision taken from inside a decision's own writes
	 * would commit the same entry twice: it is refused as busy), but a hold
	 * or a candidate's rewrite reached from inside the claim holder's writes may
	 * pass ($reentrant): it runs inside that holder's claim, which only the
	 * outermost release frees.
	 *
	 * @param int  $post_id   Document ID.
	 * @param bool $reentrant Whether this request's own claim lets the caller through.
	 * @return bool False when the claim is held elsewhere (nothing taken).
	 */
	private static function claim_pending_entry( int $post_id, bool $reentrant = false ): bool {
		if ( isset( self::$pending_claims[ $post_id ] ) ) {
			if ( ! $reentrant ) {
				return false;
			}
			++self::$pending_claims[ $post_id ]['depth'];
			return true;
		}

		$token = Option_Lock::acquire( self::pending_claim_name( $post_id ), self::DECISION_CLAIM_TTL );
		if ( null === $token ) {
			return false;
		}

		self::$pending_claims[ $post_id ] = array(
			'token' => $token,
			'depth' => 1,
		);
		return true;
	}

	/**
	 * Release a claim taken with claim_pending_entry() (the outermost release
	 * deletes the lock row). Call it in a `finally`.
	 *
	 * @param int $post_id Document ID.
	 * @return void
	 */
	private static function release_pending_entry( int $post_id ): void {
		if ( ! isset( self::$pending_claims[ $post_id ] ) ) {
			return;
		}

		if ( --self::$pending_claims[ $post_id ]['depth'] > 0 ) {
			return;
		}

		$token = self::$pending_claims[ $post_id ]['token'];
		unset( self::$pending_claims[ $post_id ] );
		Option_Lock::release( self::pending_claim_name( $post_id ), $token );
	}

	/**
	 * Option name of a document's pending-entry claim.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	private static function pending_claim_name( int $post_id ): string {
		return 'dpma_decide_' . $post_id;
	}

	/**
	 * F-S32-03 — the message for a decision refused because another one on the
	 * same document is being recorded.
	 *
	 * @return string
	 */
	public static function busy_decision_message(): string {
		return __( 'Another decision on this change is being recorded right now. Reload the page to see its outcome.', 'dantian-policy-management' );
	}

	/**
	 * Whether a rejection must be refused for want of a reason (D0078).
	 *
	 * The author is told why their change was discarded. Every route that takes a
	 * person's rejection asks this before it decides; the reason is already
	 * sanitised, so nothing but white space counts as none.
	 *
	 * @since 1.0.0
	 *
	 * @param string $reason Sanitised rejection reason.
	 * @return bool
	 */
	public static function rejection_reason_refused( string $reason ): bool {
		return '' === trim( $reason );
	}

	/**
	 * What a person is told when rejection_reason_refused() refuses them.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function reason_required_message(): string {
		return __( 'Give a reason for rejecting this version. It is sent to the author.', 'dantian-policy-management' );
	}

	/**
	 * F-S32-01 — the message for a decision refused as stale.
	 *
	 * @return string
	 */
	public static function stale_decision_message(): string {
		return __( 'This change was updated after you opened it. Review the current version, then approve or reject it again.', 'dantian-policy-management' );
	}

	/**
	 * Display name of a user, or '' when there is none.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private function user_display_name( int $user_id ): string {
		if ( $user_id <= 0 ) {
			return '';
		}
		$user = get_userdata( $user_id );
		return $user ? (string) $user->display_name : '';
	}

	/**
	 * Whether the current user may approve or reject this document's pending
	 * change.
	 *
	 * THE approval rule (D0078): CAP_DECIDE_PENDING, which maps to
	 * Approver_Rule::may_decide(), so `map_meta_cap` can narrow it. Approvers do
	 * not edit, so it asks for no edit right. Deciding publishes or discards
	 * governed content, so eligibility guards it in place of `edit_post` (F1-04).
	 *
	 * Every interactive surface asks this one method: the editor's Version &
	 * Changelog panel and metabox, the approve/reject AJAX handlers, the
	 * approvals queue and the [dpma_pending_approvals] shortcode. The emailed
	 * approval link is the exception by design: possession of the mailed,
	 * owner-bound token is its credential.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public function user_can_decide_pending( int $post_id ): bool {
		return current_user_can( Meta_Fields::CAP_DECIDE_PENDING, $post_id );
	}

	/**
	 * Whether the current user may approve $post_id's pending change directly.
	 *
	 * The one question behind every surface that offers Approve (the editor's
	 * Version & Changelog panel and metabox, the approvals queue, the
	 * [dpma_pending_approvals] shortcode) and every handler that records a direct
	 * approval. It is user_can_decide_pending(), CAP_APPROVE_PENDING and
	 * Approver_Rule::author_may_sign(), so Reject stays open to someone refused
	 * Approve. The owner's emailed approval link is not a direct approval.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public function user_can_approve_pending( int $post_id ): bool {
		return $this->user_can_decide_pending( $post_id )
			&& current_user_can( Meta_Fields::CAP_APPROVE_PENDING, $post_id )
			&& Approver_Rule::author_may_sign( $post_id, get_current_user_id() );
	}

	/**
	 * Why Free withholds Approve from the current user on $post_id's pending change.
	 *
	 * The sentence every surface that drops Approve prints beside Reject, for the one
	 * refusal Free itself makes: the D0079 author rule. The author of the change is told
	 * someone else must approve it, and which roles can. '' for everyone else: someone
	 * who cannot decide the change sees no decision controls, someone who may approve
	 * needs no note, and a refusal Free does not make (an extension narrowing the approve
	 * capability) is not explained by Free.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Document ID.
	 * @return string Plain text, translated; '' when the author rule is not what withholds Approve.
	 */
	public function approve_withheld_note( int $post_id ): string {
		if ( ! $this->user_can_decide_pending( $post_id ) || Approver_Rule::author_may_sign( $post_id, get_current_user_id() ) ) {
			return '';
		}

		$role_names = wp_roles()->get_names();
		$labels     = array();
		foreach ( Approver_Rule::eligible_roles() as $slug ) {
			if ( isset( $role_names[ $slug ] ) ) {
				$labels[] = translate_user_role( (string) $role_names[ $slug ] );
			}
		}

		if ( array() === $labels ) {
			return __( 'You submitted this change, so someone else must approve it. You can still reject it.', 'dantian-policy-management' );
		}

		return sprintf(
			/* translators: %s: the roles that can approve, as a list such as "Administrator, Editor, and Compliance Officer". */
			__( 'You submitted this change, so someone else must approve it. These roles can: %s. You can still reject it.', 'dantian-policy-management' ),
			wp_sprintf_l( '%l', $labels )
		);
	}

	/**
	 * Filter: map_meta_cap — CAP_DECIDE_PENDING is Approver_Rule::may_decide().
	 *
	 * `exist` always passes and `do_not_allow` also stops a super admin.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $caps    Primitive capabilities required so far.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User being checked.
	 * @param array    $args    Capability arguments; the document ID first.
	 * @return string[]
	 */
	public function map_decide_pending_cap( $caps, $cap, $user_id, $args ) {
		if ( Meta_Fields::CAP_DECIDE_PENDING !== $cap ) {
			return $caps;
		}

		$post_id = (int) ( $args[0] ?? 0 );
		return $post_id > 0 && Approver_Rule::may_decide( $post_id, (int) $user_id ) ? array( 'exist' ) : array( 'do_not_allow' );
	}

	/**
	 * Filter: map_meta_cap — a decider holds CAP_APPROVE_PENDING; anyone else needs
	 * `edit_post` on the document.
	 *
	 * The `edit_post` arm is for one caller: a save may promote its author's held
	 * change with approval switched off, when they are no decider
	 * (promote_own_gate_held_change()). For the same reason the author test stays
	 * out of this capability: that promotion is always the author's.
	 *
	 * @since 1.0.0
	 *
	 * @param string[] $caps    Primitive capabilities required so far.
	 * @param string   $cap     Capability being checked.
	 * @param int      $user_id User being checked.
	 * @param array    $args    Capability arguments; the document ID first.
	 * @return string[]
	 */
	public function map_approve_pending_cap( $caps, $cap, $user_id, $args ) {
		if ( Meta_Fields::CAP_APPROVE_PENDING !== $cap ) {
			return $caps;
		}

		$post_id = (int) ( $args[0] ?? 0 );
		if ( $post_id <= 0 ) {
			return array( 'do_not_allow' );
		}

		return Approver_Rule::may_decide( $post_id, (int) $user_id ) ? array( 'exist' ) : map_meta_cap( 'edit_post', (int) $user_id, $post_id );
	}

	/**
	 * Whether the current user holds a role that may approve
	 * (Approver_Rule::eligible_roles()).
	 *
	 * Identity only: it is one arm of the document rule, never a decision on
	 * its own. Public so a surface can tell, before paying for a
	 * per-document scan, whether this arm can apply at all (LEAD-1, the
	 * approver's admin-bar route in Pending_Approvals).
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function current_user_holds_approver_role(): bool {
		return ! empty( array_intersect( Approver_Rule::eligible_roles(), (array) wp_get_current_user()->roles ) );
	}

	/**
	 * R-08 / R-10 / R-11 / R-13 — register `dpma_review_state` on the document
	 * REST response (edit context only).
	 *
	 * The block editor preloads the document in edit context and receives it
	 * again from every save, so this one field gives the Version & Changelog
	 * panel the approval state on load and refreshes it after each save, with
	 * no extra request and no polling.
	 */
	public function register_review_state_field(): void {
		register_rest_field(
			$this->document_cpt,
			'dpma_review_state',
			array(
				'get_callback' => array( $this, 'get_review_state_for_rest' ),
				'schema'       => array(
					'description' => __( 'Version approval state of the document for its editor.', 'dantian-policy-management' ),
					'type'        => array( 'object', 'null' ),
					'context'     => array( 'edit' ),
					'readonly'    => true,
				),
			)
		);

		// OOS-PHP-24 — "Nothing was scheduled", told with the save response.
		register_rest_field(
			$this->document_cpt,
			'dpma_schedule_held',
			array(
				'get_callback' => array( $this, 'get_schedule_held_for_rest' ),
				'schema'       => array(
					'description' => __( 'Why a ticked "Schedule this update" scheduled nothing, on the save that refused it.', 'dantian-policy-management' ),
					'type'        => array( 'object', 'null' ),
					'context'     => array( 'edit' ),
					'readonly'    => true,
					'properties'  => array(
						'reason'  => array( 'type' => 'string' ),
						'message' => array( 'type' => 'string' ),
					),
				),
			)
		);
	}

	/**
	 * REST get_callback for `dpma_schedule_held` (OOS-PHP-24).
	 *
	 * The reason a ticked "Schedule this update" scheduled nothing, read and
	 * consumed (Versioning::take_schedule_held_for_editor()) on the write that
	 * refused it so the block editor can raise a notice at once and the next
	 * admin load does not repeat it. A read (the editor's preload) returns null
	 * and consumes nothing: only the save that set the hold may take it.
	 *
	 * @param array<string, mixed>  $post_arr   Prepared post data (needs `id`).
	 * @param string                $field_name Field name (unused).
	 * @param \WP_REST_Request|null $request    The request being answered.
	 * @return array{reason: string, message: string}|null
	 */
	public function get_schedule_held_for_rest( $post_arr, $field_name = '', $request = null ) {
		$post_id = is_array( $post_arr ) ? (int) ( $post_arr['id'] ?? 0 ) : 0;
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}
		if ( ! $request instanceof \WP_REST_Request || ! in_array( $request->get_method(), array( 'POST', 'PUT', 'PATCH' ), true ) ) {
			return null;
		}

		return Versioning::instance()->take_schedule_held_for_editor( $post_id );
	}

	/**
	 * REST get_callback for `dpma_review_state`.
	 *
	 * - pending: the change awaiting approval (null when none);
	 * - locked:  the current user cannot save content changes until it is
	 *            decided (the condition refuse_conflicting_rest_write() refuses on);
	 * - held:    the write in THIS request was held for approval (R-11);
	 * - owner_name: who the change goes to;
	 * - outcome: the owner's last decision (R-13), null when none;
	 * - current_version: the approved version (`dpma_current_version` is not
	 *            in `wp/v2` meta — see get_rest_schema_for_meta());
	 * - can_change_authority: whether the current user may change the
	 *            approval inputs (the owner) — C-01, authorize_meta_write();
	 * - first_publish_needs_approval: publishing this never-live document
	 *            sends it for approval (S1-1);
	 * - initial_pending: a pending initial version exists (S1-1);
	 * - awaiting_first_publish, first_version: no history yet, never live —
	 *            the Version panel shows no entry form, only the version the
	 *            first publish records (FREE-L11 Q4 / FREE-M4);
	 * - effective_from, scheduled ({effective_from, conflict, unsealed} or null),
	 *            can_set_effective: the Version panel's effective date and
	 *            "Schedule this update" (FREE-L11 Q1), as the classic box
	 *            showed them.
	 *
	 * @param array<string, mixed> $post_arr Prepared post data (needs `id`).
	 * @return array<string, mixed>|null
	 */
	public function get_review_state_for_rest( $post_arr ) {
		$post_id = is_array( $post_arr ) ? (int) ( $post_arr['id'] ?? 0 ) : 0;
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}

		$user_id = get_current_user_id();
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		$summary = null;
		if ( is_array( $pending ) && ! empty( $pending['version'] ) ) {
			$summary             = $this->pending_change_summary( $post_id, $pending );
			$summary['is_yours'] = $summary['author'] === $user_id;
			unset( $summary['author'] );
			// Whether Approve is offered to this user.
			$summary['can_approve'] = $this->user_can_approve_pending( $post_id );
			// The same sentence the other surfaces print where Approve is withheld.
			$summary['approve_withheld_note'] = $this->approve_withheld_note( $post_id );
		}

		return array(
			'pending'              => $summary,
			'locked'               => null !== $summary
				&& $this->has_pending_change_by_another( $post_id, $user_id )
				&& $this->requires_approval_hold( $post_id ),
			'held'                 => self::write_was_held( $post_id ),
			'owner_name'           => $this->user_display_name( $this->resolve_document_owner( $post_id ) ),
			'outcome'              => $this->review_outcome_for_display( $post_id, $user_id ),
			'current_version'      => self::current_version( $post_id ),
			'can_change_authority' => $this->authorize_meta_write( true, 'dpma_document_owner', $post_id, $user_id ),
			// S1-1 — before the click: publishing this never-live document
			// sends it for approval; after it: it is awaiting approval.
			'first_publish_needs_approval' => ! $this->has_gone_live( $post_id )
				&& $this->held_for_go_live( $post_id, $user_id, true ),
			'initial_pending'      => $this->is_initial_candidate( $post_id ),
			'awaiting_first_publish' => $this->awaiting_first_publish( $post_id ),
			// The version the first publish records (FREE-M4), for that copy.
			'first_version'        => self::first_publish_version( $post_id ),
			'effective_from'       => (string) get_post_meta( $post_id, 'dpma_effective_from', true ),
			'scheduled'            => $this->scheduled_version_for_display( $post_id ),
			'can_set_effective'    => current_user_can( 'edit_post_meta', $post_id, 'dpma_effective_from' ),
		);
	}

	/**
	 * FREE-L11 — the scheduled update the Version panel names (WS6-C): its
	 * effective date and whether its go-live was refused (F-S26-03, F-S51-02).
	 *
	 * @param int $post_id Document ID.
	 * @return array{effective_from: string, conflict: bool, unsealed: bool}|null
	 */
	private function scheduled_version_for_display( int $post_id ): ?array {
		$scheduled = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, true );
		if ( ! is_array( $scheduled ) || empty( $scheduled['effective_from'] ) ) {
			return null;
		}

		return array(
			'effective_from' => (string) $scheduled['effective_from'],
			'conflict'       => ! empty( $scheduled['conflict'] ),
			'unsealed'       => ! empty( $scheduled['unsealed'] ),
		);
	}

	/**
	 * R-13 — the owner's last decision on a held change, as the editor shows it.
	 *
	 * @param int $post_id Document ID.
	 * @param int $user_id Current user.
	 * @return array<string, mixed>|null
	 */
	private function review_outcome_for_display( int $post_id, int $user_id ): ?array {
		$outcome = get_post_meta( $post_id, Privacy_Registry::META_REVIEW_OUTCOME, true );
		if ( ! is_array( $outcome ) || ! in_array( $outcome['outcome'] ?? '', array( 'approved', 'rejected' ), true ) ) {
			return null;
		}

		$revision_id = (int) ( $outcome['revision'] ?? 0 );
		$date        = (string) ( $outcome['date'] ?? '' );

		return array(
			'outcome'      => (string) $outcome['outcome'],
			'version'      => (string) ( $outcome['version'] ?? '' ),
			'by_name'      => $this->user_display_name( (int) ( $outcome['by'] ?? 0 ) ),
			'reason'       => (string) ( $outcome['reason'] ?? '' ),
			'date'         => Clock::format_utc_for_site( $date, (string) get_option( 'date_format', 'Y-m-d' ), '' ),
			'is_yours'     => $user_id > 0 && (int) ( $outcome['author'] ?? 0 ) === $user_id,
			'seen'         => ! empty( $outcome['seen'] ),
			'revision_url' => $revision_id > 0 ? admin_url( 'revision.php?revision=' . $revision_id ) : '',
		);
	}

	/**
	 * R-13 — record the owner's decision on a held change on the document.
	 *
	 * The hold had a start signal (the held notice) but no end signal: the
	 * author learned nothing in the product when the owner decided. The outcome
	 * is shown once to the change's author, then kept as a line in the editor's
	 * Version & Changelog panel until the document is next saved.
	 *
	 * @param int                  $post_id  Document ID.
	 * @param string               $outcome  'approved' or 'rejected'.
	 * @param array<string, mixed> $pending  The decided pending entry.
	 * @param int                  $by       Who decided (0 = unknown).
	 * @param string               $reason   Rejection reason.
	 * @param int                  $revision Revision preserving rejected text (0 = none).
	 */
	private function record_review_outcome( int $post_id, string $outcome, array $pending, int $by, string $reason = '', int $revision = 0 ): void {
		// update_post_meta() unslashes its value: slash it, or a backslash in the
		// reason is lost.
		update_post_meta(
			$post_id,
			Privacy_Registry::META_REVIEW_OUTCOME,
			wp_slash(
				array(
					'outcome'  => 'approved' === $outcome ? 'approved' : 'rejected',
					'by'       => $by,
					// Only a rejection carries a reason.
					'reason'   => 'rejected' === $outcome ? sanitize_textarea_field( $reason ) : '',
					'date'     => gmdate( 'Y-m-d H:i:s' ), // The same UTC MySQL datetime that current_time() returns in GMT mode.
					'author'   => (int) ( $pending['author'] ?? 0 ),
					'version'  => (string) ( $pending['version'] ?? '' ),
					'revision' => $revision,
					'seen'     => false,
				)
			)
		);
	}

	/**
	 * Keep held text as a revision of the document, attributed to its author.
	 *
	 * The write gate keeps held text off the posts row, so core never makes a
	 * revision of it. Text that is about to be discarded — a change the owner
	 * rejected (R-13), or a change refused because another author's change is
	 * already awaiting approval (OOS-04) — would otherwise be gone. Filing it as
	 * a revision puts it where WordPress keeps earlier text: the revisions screen
	 * can compare and restore it, and a restore goes through the write gate like
	 * any write.
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $staged  Staged fields: title, content, excerpt, unfiltered_html.
	 * @param int                  $author  The text's author.
	 * @return int Revision ID, or 0 when there is no text or revisions are off.
	 */
	private function keep_text_as_revision( int $post_id, array $staged, int $author ): int {
		if ( array() === $staged ) {
			return 0;
		}

		$post = get_post( $post_id );
		if ( ! $post || ! wp_revisions_enabled( $post ) ) {
			return 0;
		}

		// PHP-B05 — keep exactly what was staged (judged against the STAGER's
		// unfiltered_html), as promote_content() does — including restoring KSES in
		// a `finally`, so a listener that throws inside the insert cannot leave the
		// rest of the request unfiltered (F-S32-02, F25-05).
		$may_bypass  = ! empty( $staged['unfiltered_html'] );
		$revision_id = 0;
		try {
			if ( $may_bypass ) {
				kses_remove_filters();
			}
			// wp_insert_post() unslashes its input: pass slashed fields.
			$revision_id = wp_insert_post(
				wp_slash(
					array(
						'post_type'    => 'revision',
						'post_status'  => 'inherit',
						'post_parent'  => $post_id,
						'post_name'    => $post_id . '-revision-v1',
						'post_author'  => $author,
						'post_title'   => (string) ( $staged['title'] ?? '' ),
						'post_content' => (string) ( $staged['content'] ?? '' ),
						'post_excerpt' => (string) ( $staged['excerpt'] ?? '' ),
					)
				)
			);
		} finally {
			if ( $may_bypass ) {
				kses_init();
			}
		}

		if ( ! is_int( $revision_id ) || $revision_id <= 0 ) {
			return 0;
		}

		// PV-F-S40-01 — a kept revision is otherwise indistinguishable from one
		// of core's own, and only the latest rejection on a document keeps a
		// pointer to it (a refused change keeps none), so mark it: the privacy
		// eraser finds the author's kept revisions by this marker. add_metadata()
		// directly, because the post-meta wrappers write a revision's meta onto
		// its parent document.
		add_metadata( 'post', $revision_id, Privacy_Registry::META_KEPT_REVIEW_TEXT, 1, true );

		return $revision_id;
	}

	/**
	 * R-13 — AJAX: the author has been shown the owner's decision.
	 */
	public function ajax_mark_review_outcome_seen(): void {
		if ( ! check_ajax_referer( 'dpma_review_outcome_seen', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'dantian-policy-management' ) ), 403 );
		}

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		$outcome = get_post_meta( $post_id, Privacy_Registry::META_REVIEW_OUTCOME, true );
		if ( is_array( $outcome ) && (int) ( $outcome['author'] ?? 0 ) === get_current_user_id() && empty( $outcome['seen'] ) ) {
			$outcome['seen'] = true;
			update_post_meta( $post_id, Privacy_Registry::META_REVIEW_OUTCOME, wp_slash( $outcome ) );
		}

		wp_send_json_success();
	}

	/**
	 * R-13 — the outcome line lasts until the document is next saved, once its
	 * author has seen it (an unseen outcome waits for its author).
	 *
	 * @param int $post_id Document ID.
	 */
	public function clear_seen_review_outcome( int $post_id ): void {
		$outcome = get_post_meta( $post_id, Privacy_Registry::META_REVIEW_OUTCOME, true );
		if ( is_array( $outcome ) && ! empty( $outcome['seen'] ) ) {
			delete_post_meta( $post_id, Privacy_Registry::META_REVIEW_OUTCOME );
		}
	}

	/**
	 * PHP-B02 — in the editor, the author of a pending change sees THAT version.
	 *
	 * A `rest_prepare_{cpt}` filter, edit context only. Without it the block
	 * editor shows the approved row after a held save (and on reload), and the
	 * author's next edit builds on the approved text — overwriting their own
	 * pending change without knowing. Only the author: anyone else either cannot
	 * save over it (another author is refused) or is an approver, who is never
	 * held — showing an approver unapproved text they could save live would be
	 * an approval bypass. Readers and every other context see the row.
	 *
	 * @param \WP_REST_Response $response Response.
	 * @param \WP_Post          $post     Post.
	 * @param \WP_REST_Request  $request  Request.
	 * @return \WP_REST_Response
	 */
	public function show_pending_to_its_author( $response, $post, $request ) {
		if ( ! ( $response instanceof \WP_REST_Response ) || ! ( $post instanceof \WP_Post )
			|| ! ( $request instanceof \WP_REST_Request ) || 'edit' !== $request->get_param( 'context' ) ) {
			return $response;
		}

		$working = self::working_content( (int) $post->ID, get_current_user_id() );
		if ( ! $working['pending'] ) {
			return $response;
		}

		$staged = self::own_staged_content( (int) $post->ID, get_current_user_id() );
		$data   = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}

		foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
			if ( isset( $data[ $field ] ) && is_array( $data[ $field ] ) && isset( $staged[ $field ] ) ) {
				$data[ $field ]['raw'] = $working[ $field ];
			}
		}
		$data['dpma_pending_approval'] = true;

		$response->set_data( $data );
		return $response;
	}

	/**
	 * Whether a content change saved by the CURRENT user on this document must
	 * wait for the owner's approval instead of going live.
	 *
	 * True only when the version-approval workflow is on, an approver exists
	 * (document owner or approver role) and the current user is neither one
	 * nor holds the admin override. This is the single decision every path
	 * that changes document content consults (editor save, snapshot restore,
	 * Edit Suggestions), so none of them can disagree about it.
	 *
	 * @param int $post_id Document ID.
	 * @return bool True when the change must be held for approval.
	 */
	public function requires_approval_hold( int $post_id ): bool {
		return 'hold' === $this->approval_disposition( $post_id );
	}

	/**
	 * Hold content that has ALREADY been saved to the posts row.
	 *
	 * For callers running inside a save_post handler (the editor save, the
	 * Edit Suggestions block-editor completion): the row currently holds the
	 * new content and snapshot[0] is the previously-approved version. The new
	 * content is stashed into the pending entry and the live row is reverted to
	 * the approved version, so readers keep seeing approved content until the
	 * owner approves. When the row already equals the approved version (a
	 * metadata-only save) only the version label is held.
	 *
	 * Do not call this from outside save_post — use stage_content_for_approval().
	 *
	 * @param int   $post_id Document ID.
	 * @param array $entry   Pending changelog entry (version, type, date, description, author, approved_by).
	 * @return bool False when refused because another author's change awaits approval.
	 */
	public function hold_saved_content_for_approval( int $post_id, array $entry ): bool {
		return $this->create_pending_version( $post_id, $entry, true );
	}

	/**
	 * Hold content that has NOT been written to the posts row.
	 *
	 * For callers outside save_post that hold a change before making it
	 * (snapshot restore, Apply As-Is): the supplied content is stashed into the
	 * pending entry and the live row is left untouched. It is promoted by
	 * apply_pending_version() on approval and discarded by
	 * reject_pending_version().
	 *
	 * @param int   $post_id Document ID.
	 * @param array $entry   Pending changelog entry (version, type, date, description, author, approved_by).
	 * @param array $content The title/content/excerpt to publish on approval (keys: title, content, excerpt).
	 * @return bool False when refused because another author's change awaits approval.
	 */
	public function stage_content_for_approval( int $post_id, array $entry, array $content ): bool {
		return $this->stage_content_judged_by( $post_id, $entry, $content, current_user_can( 'unfiltered_html' ) );
	}

	/**
	 * F-S36-04 — stage a snapshot restore for approval.
	 *
	 * A restore re-applies text that was already live, so a snapshot row
	 * proven to be what the plugin stored (Versioning::snapshot_is_intact()) is
	 * staged verbatim — the right the text already had, not the restoring
	 * user's. Any other row is judged by the current user, as
	 * stage_content_for_approval() does. The right is derived here from the
	 * row's own stored hash, never from a caller's flag.
	 *
	 * @internal For Versioning::rollback_to_snapshot(); pass the row exactly as
	 *           Versioning::get_snapshot() read it.
	 *
	 * @param int                  $post_id  Document ID.
	 * @param array<string, mixed> $entry    Pending changelog entry.
	 * @param array<string, mixed> $snapshot The snapshot to restore (Versioning::get_snapshot() shape).
	 * @return bool False when refused because another author's change awaits approval.
	 */
	public function stage_snapshot_restore_for_approval( int $post_id, array $entry, array $snapshot ): bool {
		return $this->stage_content_judged_by(
			$post_id,
			$entry,
			array(
				'title'   => (string) ( $snapshot['title'] ?? '' ),
				'content' => (string) ( $snapshot['content'] ?? '' ),
				'excerpt' => (string) ( $snapshot['excerpt'] ?? '' ),
			),
			Versioning::snapshot_is_intact( $snapshot ) || current_user_can( 'unfiltered_html' )
		);
	}

	/**
	 * Stage content for approval, judged by a given `unfiltered_html` right.
	 *
	 * Private on purpose: the public stage_content_for_approval() always judges
	 * by the current user. Only stage_snapshot_restore_for_approval() reaches
	 * this with another user's right, and only the one a hash-verified snapshot
	 * row carries (F-S36-04).
	 *
	 * @param int                  $post_id    Document ID.
	 * @param array<string, mixed> $entry      Pending changelog entry.
	 * @param array<string, mixed> $content    title/content/excerpt to publish on approval.
	 * @param bool                 $unfiltered Whether the content's author may save unfiltered HTML.
	 * @return bool False when refused because another author's change awaits approval.
	 */
	private function stage_content_judged_by( int $post_id, array $entry, array $content, bool $unfiltered ): bool {
		$entry['staged_content'] = array(
			'title'           => $this->stageable_text( (string) ( $content['title'] ?? '' ), $unfiltered ),
			'content'         => $this->stageable_content( (string) ( $content['content'] ?? '' ), $unfiltered ),
			'excerpt'         => $this->stageable_text( (string) ( $content['excerpt'] ?? '' ), $unfiltered ),
			// PHP-B05 — the capability stageable_content() just judged by, so the
			// promotion honours it whoever approves (F5-08 for this path).
			'unfiltered_html' => $unfiltered,
		);

		return $this->create_pending_version( $post_id, $entry, false );
	}

	/**
	 * Whether a change by someone other than $author is already awaiting approval.
	 *
	 * One pending change at a time (PHP-B04): a staged change by another author
	 * must be approved or rejected before a new one can be held, or the new hold
	 * would silently discard it and void its emailed approval link. The author of
	 * the pending change may still revise it.
	 *
	 * @param int $post_id Document ID.
	 * @param int $author  Author of the change about to be held.
	 * @return bool
	 */
	public function has_pending_change_by_another( int $post_id, int $author ): bool {
		$existing = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		return is_array( $existing )
			&& ! empty( $existing['staged_content'] )
			&& (int) ( $existing['author'] ?? 0 ) !== $author;
	}

	/**
	 * Public facade for computing the next version string.
	 * Used by extension features that need to build a changelog entry.
	 *
	 * @param int    $post_id     Post ID (reads current version from meta).
	 * @param string $change_type 'major', 'minor', or 'patch'.
	 * @return string New version string (e.g. "1.3.0").
	 */
	public function compute_next_version( int $post_id, string $change_type = 'patch' ): string {
		$current = self::current_version( $post_id );
		return $this->calculate_next_version( $current, $change_type );
	}

	/**
	 * F-PENDING-CONTENT — pure decision: should the just-saved content be
	 * staged (held) rather than left live?
	 *
	 * Stage only when there is a genuine change over a real previous version:
	 * never stage a first version (no previous content — would blank the
	 * document), and never double-handle a row that already equals the
	 * previous version (no real change, or the WS6 scheduled-supersession
	 * path already reverted it at save_post priority 9).
	 *
	 * Pure — no $this, no WordPress calls — so it is directly unit-testable
	 * (see tests/php/unit/StageContentGuardTest.php).
	 *
	 * @param string $current  The post_content currently in the posts row.
	 * @param string $previous The previously-approved version's content
	 *                         (the latest version snapshot), or '' if none.
	 * @return bool True if the current content should be staged and the live
	 *              row reverted to $previous.
	 */
	public static function should_stage_content( string $current, string $previous ): bool {
		return '' !== $previous && $current !== $previous;
	}

	/**
	 * The live-row / approved-snapshot pair a save_post hold would stage, or null
	 * when there is nothing to stage.
	 *
	 * Stage only a genuine, in-flight change over a real previous version:
	 * should_stage_content() rules out a first version and a row that already
	 * equals the previous version. The version match then confirms snapshot[0] is
	 * the OUTGOING content of the CURRENT version — i.e. the row was overwritten
	 * after that version was stamped, which is what an unapproved edit looks like.
	 * Once an approved version is live the current version has moved past
	 * snapshot[0] (apply_pending_version() snapshots the outgoing content under
	 * the old version, then stamps the new one), so a later metadata-only save —
	 * where the row legitimately differs from snapshot[0] — is not mistaken for a
	 * content edit and rolled back to older content.
	 *
	 * @param int $post_id Document ID.
	 * @return array{post: \WP_Post, prev: array}|null
	 */
	private function unapproved_content_in_row( int $post_id ): ?array {
		$post = get_post( $post_id );
		// The newest snapshot is the previously-approved version's content
		// (captured on pre_post_update, before this save overwrote the row — see
		// Versioning::maybe_store_snapshot()). Read it alone, not via the list.
		$prev = Versioning::instance()->get_latest_snapshot( $post_id );

		if ( ! $post || ! is_array( $prev )
			|| ! self::should_stage_content( (string) $post->post_content, (string) ( $prev['content'] ?? '' ) ) ) {
			return null;
		}

		// An identity compare with the snapshot's stamped version: the label the
		// snapshots already carry for a document with none (F-S47-08).
		$current_version = (string) ( get_post_meta( $post_id, 'dpma_current_version', true ) ?: self::LEGACY_FALLBACK_VERSION );
		if ( (string) ( $prev['version'] ?? '' ) !== $current_version ) {
			return null;
		}

		return array(
			'post' => $post,
			'prev' => $prev,
		);
	}

	/**
	 * Whether the row just saved carries a content edit that is not yet approved.
	 *
	 * Used by save_versioning() to decide whether a save with no changelog entry
	 * still has content to hold. Meaningful only inside save_post.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	private function has_unapproved_content_edit( int $post_id ): bool {
		return null !== $this->unapproved_content_in_row( $post_id );
	}

	/**
	 * Content as it is stored in a pending entry.
	 *
	 * Assert core's own content trust boundary on the staged copy.
	 * Content saved through the editor has already been through the save
	 * pipeline — including `content_save_pre` -> wp_filter_post_kses() for any
	 * user without `unfiltered_html` — so for those users this is a no-op that
	 * simply re-states the guarantee at the point the content leaves post_content
	 * for post meta (meta carries no such filter of its own). Users WITH
	 * `unfiltered_html` are passed through unchanged, exactly as core would store
	 * their post content: kses'ing them here would strip legitimate author markup
	 * (embeds, forms, iframes) from the staged copy, and because that copy is what
	 * gets promoted to the live row on approval, it would silently corrupt the
	 * published document — not merely the preview.
	 *
	 * @param string    $content    Content to stage.
	 * @param bool|null $unfiltered Whether the content's author may save unfiltered HTML
	 *                              (null = the current user).
	 * @return string
	 */
	private function stageable_content( string $content, ?bool $unfiltered = null ): string {
		return ( $unfiltered ?? current_user_can( 'unfiltered_html' ) ) ? $content : wp_kses_post( $content );
	}

	/**
	 * A title or excerpt as it is stored in a pending entry (F-S43-02).
	 *
	 * The same trust boundary as stageable_content(), for the two fields core
	 * filters with `title_save_pre` / `excerpt_save_pre` -> wp_filter_kses() when
	 * the author lacks `unfiltered_html`. Without it, promotion would leave the
	 * fields to the APPROVER's KSES state, and an approver who holds
	 * `unfiltered_html` (or an emailed-link approval) has none to apply. For the
	 * editor's own save this re-states what the pipeline already did; for a
	 * caller of the public staging API it is the only filter. wp_kses_data() is
	 * the unslashed equivalent of wp_filter_kses().
	 *
	 * @param string    $text       Title or excerpt to stage.
	 * @param bool|null $unfiltered Whether the author may save unfiltered HTML
	 *                              (null = the current user).
	 * @return string
	 */
	private function stageable_text( string $text, ?bool $unfiltered = null ): string {
		return ( $unfiltered ?? current_user_can( 'unfiltered_html' ) ) ? $text : wp_kses_data( $text );
	}

	/**
	 * The just-saved row's title/content/excerpt as a staged-content entry.
	 *
	 * Meaningful only inside save_post, where the row holds the new content (see
	 * unapproved_content_in_row()).
	 *
	 * @param \WP_Post $post The just-saved row.
	 * @return array{title: string, content: string, excerpt: string, unfiltered_html: bool}
	 */
	private function staged_from_row( $post ): array {
		return array(
			'title'           => $this->stageable_text( (string) $post->post_title ),
			'content'         => $this->stageable_content( (string) $post->post_content ),
			'excerpt'         => $this->stageable_text( (string) $post->post_excerpt ),
			// PHP-B05 — see stage_content_for_approval().
			'unfiltered_html' => current_user_can( 'unfiltered_html' ),
		);
	}

	/**
	 * Store a pending version and notify the owner.
	 *
	 * Callers choose how the content is held:
	 *  - `$stage_live_content = true` (hold_saved_content_for_approval()) — the
	 *    save_post path: the posts row holds the new content, snapshot[0] is the
	 *    approved version. The row's content is stashed into the entry and the
	 *    row reverted (F-PENDING-CONTENT). Mirrors the proven WS6
	 *    scheduled-supersession mechanism (Versioning::maybe_schedule_pending_version()).
	 *  - `$new_entry['staged_content']` pre-populated, `$stage_live_content = false`
	 *    (stage_content_for_approval()) — a caller holding content it has not
	 *    written; the row is untouched. The stash+revert is only correct when
	 *    the invariant "the row holds the NEW content and snapshot[0] is the
	 *    version to keep live" holds, which is guaranteed on the save_post path
	 *    but NOT for a caller outside save_post; reverting there could roll a
	 *    live document back to an older snapshot.
	 *
	 * The owner's notice (R-01). A hold records that a notice is owed; the
	 * notice is requested once, from the entry that is pending when it is
	 * requested (send_owed_approval_notice()), and the mail queue sends it — the
	 * token is minted and `dpma_version_pending_approval` fired by the queue run
	 * (deliver_approval_request(), F-S25-01). It is requested:
	 *  - outside REST and outside the write gate (snapshot restore, Apply As-Is,
	 *    a save_post hold with fresh content, WP-CLI calling this API): straight
	 *    away;
	 *  - from the write gate outside REST (classic editor, Quick Edit, a
	 *    wp_update_post() caller): at the end of the request, after save_post
	 *    has had the chance to re-hold the change with the author's changelog;
	 *  - while serving a REST save whose Version Intent was captured (every
	 *    REST update of an existing document, FREE-L11): at the end of the
	 *    request — the version save on save_post re-holds the change with its
	 *    entry (the typed one, or the automatic one) in the same request;
	 *  - while serving REST with no captured intent (a write that did not go
	 *    through the posts controller's update): not yet; a fallback event
	 *    sends it from whatever entry is pending then.
	 * A re-hold of the same change once the notice has been requested updates
	 * the entry but keeps the request (and any emailed token) and requests
	 * nothing more (one change, one email); the queued request is sent from the
	 * entry pending when the queue runs.
	 *
	 * F-S43-03 — the check and the write are one step: the hold takes the
	 * document's pending-entry claim (claim_pending_entry(), the one every
	 * decision takes) around them, so two holds cannot both pass the PHP-B04
	 * check, and a hold cannot land between a decision's read and its clear.
	 * While another request holds the claim, the hold is refused exactly as
	 * the conflict is (refuse_hold()). A hold reached inside this request's own
	 * claim (from a decision's writes) runs within it.
	 *
	 * @param int   $post_id            Post ID.
	 * @param array $new_entry          The proposed changelog entry.
	 * @param bool  $stage_live_content True on the save_post path (see above).
	 * @return bool True when held; false when refused (another author's change
	 *              awaits approval, or the pending entry is being decided or held
	 *              by another request).
	 */
	private function create_pending_version( int $post_id, array $new_entry, bool $stage_live_content = false ): bool {
		$author = (int) ( $new_entry['author'] ?? get_current_user_id() );
		if ( ! self::claim_pending_entry( $post_id, true ) ) {
			return $this->refuse_hold( $post_id, $new_entry, $stage_live_content, $author );
		}

		try {
			// Read under the claim: a decision that just finished has cleared it.
			wp_cache_delete( $post_id, 'post_meta' );

			// PHP-B04 — never replace another author's change that is awaiting
			// approval. Refuse the new hold instead; an editor-save hold still
			// takes the unapproved content off the live row, and the author is
			// told why.
			if ( $this->has_pending_change_by_another( $post_id, $author ) ) {
				return $this->refuse_hold( $post_id, $new_entry, $stage_live_content, $author );
			}

			return $this->write_pending_version( $post_id, $new_entry, $stage_live_content );
		} finally {
			self::release_pending_entry( $post_id );
		}
	}

	/**
	 * Refuse a hold (PHP-B04 conflict, or the pending entry claimed elsewhere,
	 * F-S43-03): the refused text is kept as the author's revision, an
	 * editor-save hold still takes it off the live row, and the author is told.
	 *
	 * @param int   $post_id            Post ID.
	 * @param array $new_entry          The refused entry.
	 * @param bool  $stage_live_content True on the save_post path.
	 * @param int   $author             Author of the refused change.
	 * @return false
	 */
	private function refuse_hold( int $post_id, array $new_entry, bool $stage_live_content, int $author ): bool {
		// OOS-04 — the refused text is staged nowhere, and core's update
		// revision cannot hold it either: it is taken on wp_after_insert_post
		// (priority 9), after both the write gate and save_post have put the
		// approved text back on the row. Keep it as the author's revision.
		$refused = is_array( $new_entry['staged_content'] ?? null ) ? $new_entry['staged_content'] : array();
		$held    = $stage_live_content ? $this->unapproved_content_in_row( $post_id ) : null;
		if ( null !== $held ) {
			$refused = $this->staged_from_row( $held['post'] );
		}
		$revision_id = $this->keep_text_as_revision( $post_id, $refused, $author );
		if ( null !== $held ) {
			$this->revert_row_to( $post_id, $held['prev'] );
		}
		if ( $revision_id > 0 ) {
			self::$refused_revisions[ $post_id ] = $revision_id;
		}

		set_transient(
			'dpma_hold_conflict_' . get_current_user_id(),
			array(
				'post_id'  => $post_id,
				'revision' => self::$refused_revisions[ $post_id ] ?? 0,
			),
			5 * MINUTE_IN_SECONDS
		);
		return false;
	}

	/**
	 * The write half of create_pending_version(), under its claim: store the
	 * pending version and owe or request the owner's notice.
	 *
	 * @param int   $post_id            Post ID.
	 * @param array $new_entry          The proposed changelog entry.
	 * @param bool  $stage_live_content True on the save_post path.
	 * @return bool True (held).
	 */
	private function write_pending_version( int $post_id, array $new_entry, bool $stage_live_content ): bool {
		if ( $stage_live_content ) {
			$held = $this->unapproved_content_in_row( $post_id );

			if ( null !== $held ) {
				$new_entry['staged_content'] = $this->staged_from_row( $held['post'] );

				// Revert the live row to the previously-approved version.
				$this->revert_row_to( $post_id, $held['prev'] );
			} else {
				// Nothing fresh to stage (the row already equals the approved
				// version, e.g. a second handler in the same save_post run, or a
				// metadata-only re-save). Re-holding must never discard content an
				// earlier hold already staged: carry it into the replacement entry.
				$existing = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
				if ( is_array( $existing ) && ! empty( $existing['staged_content'] ) && is_array( $existing['staged_content'] ) ) {
					$new_entry['staged_content'] = $existing['staged_content'];

					// Same change, held again (the editor's metabox request after the
					// write gate staged its REST save, or a metadata-only re-save):
					// take the new entry — it carries the author's changelog text.
					// Only a different author is refused, above.
					update_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, wp_slash( $new_entry ) );
					// R-01 — a notice still owed (the first hold was the block
					// editor's REST save) goes out now, from this final entry. Once
					// it has gone out, keep the emailed token valid and do not
					// notify twice (PHP-B02).
					if ( get_post_meta( $post_id, '_dpma_pending_notify_owed', true ) ) {
						$this->send_owed_approval_notice( $post_id );
					}
					return true;
				}
			}
		}

		// update_post_meta() unslashes its value: slash the entry, or every
		// backslash in the staged content is lost before approval (PHP-B05).
		update_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, wp_slash( $new_entry ) );

		$serving_rest = wp_is_serving_rest_request();
		if ( $serving_rest || self::$gate_hold_post_id === $post_id ) {
			// R-01 — the change is not final yet (see the method doc). Void the
			// link a previous notice for this document carried — it would approve
			// content the owner has not been shown — and owe a notice instead.
			$this->void_pending_link( $post_id, 'restaged' );
			update_post_meta( $post_id, '_dpma_pending_notify_owed', 1 );

			if ( $serving_rest && ! $this->rest_save_carries_entry( $post_id ) ) {
				// The follow-up request is not guaranteed (any REST client may
				// write a document): fall back to sending from whatever entry is
				// pending once it has had time to arrive.
				if ( ! wp_next_scheduled( 'dpma_send_owed_approval_notice', array( $post_id ) ) ) {
					wp_schedule_single_event( time() + 2 * MINUTE_IN_SECONDS, 'dpma_send_owed_approval_notice', array( $post_id ) );
				}
			} else {
				// Outside REST, or a REST save that carried its Version Intent
				// (FREE-L11): the entry is final within this request.
				$this->defer_owed_notice_to_request_end( $post_id );
			}

			return true;
		}

		// Final as held: notify now. A notice an earlier REST hold still owed
		// is superseded by this one (and its fallback cleared).
		if ( get_post_meta( $post_id, '_dpma_pending_notify_owed', true ) ) {
			$this->clear_owed_notice( $post_id );
		}
		$this->request_approval_notice( $post_id, $new_entry );

		return true;
	}

	/**
	 * FREE-L11 — whether this request's REST save of $post_id carries its
	 * changelog part (every captured REST intent does since the classic box
	 * left the block editor), so the entry it holds is final within the
	 * request and no follow-up request is waited for.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	private function rest_save_carries_entry( int $post_id ): bool {
		$intent = Version_Intent::for_post( $post_id );

		return null !== $intent && 'rest' === $intent->source() && $intent->has_changelog();
	}

	/**
	 * R-01 — request the owner's approval notice a hold still owes, from the
	 * entry pending NOW (the mail queue sends it: request_approval_notice()).
	 *
	 * Called by the re-hold that follows a block-editor REST save (the final
	 * entry, with the author's Version & Changelog input), at the end of a
	 * request whose write gate held a change, and by the
	 * `dpma_send_owed_approval_notice` fallback event. Does nothing when no
	 * notice is owed (already requested, or the pending version was resolved)
	 * or nothing is pending, so a late fallback never requests a second notice.
	 *
	 * @param int $post_id Document ID.
	 */
	public function send_owed_approval_notice( int $post_id ): void {
		if ( ! get_post_meta( $post_id, '_dpma_pending_notify_owed', true ) ) {
			return;
		}

		$this->clear_owed_notice( $post_id );

		// As stored: get_post_meta() returns the entry update_post_meta() unslashed.
		$entry = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( ! is_array( $entry ) || array() === $entry ) {
			return;
		}

		$this->request_approval_notice( $post_id, $entry );
	}

	/**
	 * R-01 — send the owed notices a write-gate hold deferred to the end of this
	 * request (a `shutdown` callback; see defer_owed_notice_to_request_end()).
	 */
	public function send_notices_owed_this_request(): void {
		$post_ids                        = array_keys( self::$notices_owed_this_request );
		self::$notices_owed_this_request = array();
		foreach ( $post_ids as $post_id ) {
			$this->send_owed_approval_notice( (int) $post_id );
		}
	}

	/**
	 * R-01 — send this document's owed notice once the current request is done.
	 *
	 * A write-gate hold outside REST runs inside wp_insert_post_data: save_post
	 * (the classic editor's Version & Changelog save) can still re-hold the
	 * change in this request, and sends the owed notice itself when it does.
	 * `shutdown` always runs — whether or not the write completes, and on a
	 * redirect — so a hold that is not re-held still notifies, from its own entry.
	 *
	 * @param int $post_id Document ID.
	 */
	private function defer_owed_notice_to_request_end( int $post_id ): void {
		if ( array() === self::$notices_owed_this_request ) {
			add_action( 'shutdown', array( $this, 'send_notices_owed_this_request' ) );
		}
		self::$notices_owed_this_request[ $post_id ] = true;
	}

	/**
	 * R-01 — forget an owed notice: drop the marker and its fallback event.
	 *
	 * @param int $post_id Document ID.
	 */
	private function clear_owed_notice( int $post_id ): void {
		delete_post_meta( $post_id, '_dpma_pending_notify_owed' );
		wp_clear_scheduled_hook( 'dpma_send_owed_approval_notice', array( $post_id ) );
	}

	/**
	 * Length of the random part of an approval token. What follows it is the
	 * owner binding.
	 */
	private const APPROVAL_TOKEN_RANDOM_LENGTH = 40;

	/**
	 * Length of the owner binding appended to the random part.
	 */
	private const APPROVAL_TOKEN_BINDING_LENGTH = 16;

	/**
	 * Bind an approval token to the document and the owner it is mailed to.
	 *
	 * The emailed link is a bearer credential, and an owner reassigned while a
	 * change is pending (the document's owner role, or the person assigned to that
	 * role) must not keep the authority the link carried. The token is the random
	 * part plus a keyed hash of (document, owner, random part). Nothing extra is
	 * stored — the stored value stays wp_hash( token ), so the preview link and
	 * every existing verifier keep working — and at redemption the binding is
	 * recomputed from whoever owns the document NOW, so a reassignment kills the
	 * old link without a hook for each way ownership can change.
	 *
	 * @param int    $post_id  Document ID.
	 * @param string $random   Random token part.
	 * @param int    $owner_id User the notice goes to; 0 when the document has no owner.
	 * @return string The token to email and to store the hash of.
	 */
	public static function bind_approval_token( int $post_id, string $random, int $owner_id ): string {
		return $random . self::approval_token_binding( $post_id, $random, $owner_id );
	}

	/**
	 * Whether an approval token still belongs to the document's current owner.
	 *
	 * Called AFTER the token matched its stored hash, so it only ever sees a
	 * token this plugin issued. Every token must carry its owner binding: one
	 * that does not is refused; the change can still be decided in the admin.
	 *
	 * @param int    $post_id  Document ID.
	 * @param string $token    Token from the link.
	 * @param int    $owner_id The document's owner now (0 = none).
	 * @return bool
	 */
	public static function approval_token_matches_owner( int $post_id, string $token, int $owner_id ): bool {
		if ( strlen( $token ) !== self::APPROVAL_TOKEN_RANDOM_LENGTH + self::APPROVAL_TOKEN_BINDING_LENGTH ) {
			return false;
		}

		$random = substr( $token, 0, self::APPROVAL_TOKEN_RANDOM_LENGTH );

		return hash_equals( self::approval_token_binding( $post_id, $random, $owner_id ), substr( $token, self::APPROVAL_TOKEN_RANDOM_LENGTH ) );
	}

	/**
	 * Keyed hash tying a random token part to a document and an owner.
	 *
	 * @param int    $post_id  Document ID.
	 * @param string $random   Random token part.
	 * @param int    $owner_id Owner user ID (0 = none).
	 * @return string
	 */
	private static function approval_token_binding( int $post_id, string $random, int $owner_id ): string {
		return substr( wp_hash( 'dpma_approval_token|' . $post_id . '|' . $owner_id . '|' . $random ), 0, self::APPROVAL_TOKEN_BINDING_LENGTH );
	}

	/**
	 * Void the approval link of a pending version whose content has just been
	 * replaced, and announce it.
	 *
	 * The owner's link would approve content they have not been shown, so the
	 * token goes; the notice for the replacement is owed (or sent at once). Anything
	 * else keyed to the old content (state an extension keeps for it) must go
	 * too, and had no signal to do it from.
	 *
	 * @param int    $post_id Document ID.
	 * @param string $reason Why: 'restaged' (new content staged over a held change) or
	 *                       'resubmitted' (a go-live candidate submitted again, changed).
	 */
	private function void_pending_link( int $post_id, string $reason ): void {
		delete_post_meta( $post_id, '_dpma_pending_token' );
		delete_post_meta( $post_id, '_dpma_pending_token_expiry' );

		/**
		 * Fires when a document's pending version has been replaced or re-staged and
		 * its approval link voided, whether or not a link existed. Anything that was
		 * started for the old content is stale.
		 * A new hold follows ({@see 'dpma_version_held'} fires when its notice is issued).
		 *
		 * @since 1.0.0
		 *
		 * @param int    $post_id Document ID.
		 * @param string $reason  'restaged' or 'resubmitted'.
		 */
		do_action( 'dpma_version_pending_voided', $post_id, $reason );
	}

	/**
	 * Announce a held version whose entry is final, and request its approval.
	 *
	 * F-S25-01 — the approval request is not mailed from here. This runs in the
	 * request that held the change (an editor save, Quick Edit, an import), and
	 * the request used to go out from it: one wp_mail() per recipient, so a
	 * document with no owner whose approver roles hold many people mailed every
	 * one of them while the author waited. Email queues the request on
	 * `dpma_version_held` (Email::queue_version_approval_request()) and the mail
	 * queue sends it ({@see deliver_approval_request()}), minting the link then.
	 * The link cannot be minted here and queued: the token is a bearer credential
	 * stored only as its hash (P-4), and a queue row holding it in clear would
	 * undo that.
	 *
	 * A link an earlier notice carried is voided here: it would approve this
	 * entry, which its recipients were not shown. Nothing replaces it until the
	 * queue sends the new request.
	 *
	 * @param int   $post_id Document ID.
	 * @param array $entry   The pending entry the notice describes.
	 */
	private function request_approval_notice( int $post_id, array $entry ): void {
		if ( '' !== (string) get_post_meta( $post_id, '_dpma_pending_token', true ) ) {
			delete_post_meta( $post_id, '_dpma_pending_token' );
			delete_post_meta( $post_id, '_dpma_pending_token_expiry' );
		}

		/**
		 * Fires when a held version's approval is requested of its approver(s): the
		 * pending entry is final. It fires whether or not approval emails are
		 * switched on (`dpma_approval_notify_email`), unlike
		 * {@see 'dpma_version_pending_approval'}, so an extension that runs its own
		 * approval flow does not depend on an email setting to start. It carries no
		 * token: none exists yet — the approval email, when it is on, is queued
		 * from this hook and its link minted when the queue sends it. Any earlier
		 * hold's flow is stale: {@see 'dpma_version_pending_voided'} fires when
		 * pending content is replaced.
		 *
		 * @since 1.0.0
		 *
		 * @param int   $post_id Document ID.
		 * @param array $entry   The pending entry awaiting approval.
		 */
		do_action( 'dpma_version_held', $post_id, $entry );
	}

	/**
	 * Send a queued approval request: mint its link and announce it (the mail
	 * queue's send step, F-S25-01).
	 *
	 * Re-checks current state, because the queue runs later than the hold. Sends
	 * nothing when approval emails have been switched off, when nothing is
	 * pending (the change was decided), when a newer hold still owes its own
	 * notice (that hold queues its request once its entry is final), or when a
	 * link was already issued for this hold (a duplicate request: one change,
	 * one email). Otherwise the request goes out from the entry pending now.
	 *
	 * @param int $post_id Document ID.
	 */
	public function deliver_approval_request( int $post_id ): void {
		if ( $post_id <= 0 || ! get_option( 'dpma_approval_notify_email', true ) ) {
			return;
		}

		// As stored: get_post_meta() returns the entry update_post_meta() unslashed.
		$entry = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( ! is_array( $entry ) || array() === $entry ) {
			return;
		}

		if ( get_post_meta( $post_id, '_dpma_pending_notify_owed', true ) || '' !== (string) get_post_meta( $post_id, '_dpma_pending_token', true ) ) {
			return;
		}

		$this->issue_approval_notice( $post_id, $entry );
	}

	/**
	 * Mint the approval link for the pending entry, store it, and fire the
	 * approval email.
	 *
	 * Runs in the mail queue ({@see deliver_approval_request()}), so the raw token
	 * exists only in this run's memory: one shared link, minted once, mailed to
	 * every recipient by the `dpma_version_pending_approval` listener in the same
	 * run, and stored only as its hash.
	 *
	 * @param int   $post_id Document ID.
	 * @param array $entry   The pending entry the notice describes.
	 */
	private function issue_approval_notice( int $post_id, array $entry ): void {
		if ( ! get_option( 'dpma_approval_notify_email', true ) ) {
			return;
		}

		// Asked before the token exists: a suppressed request mints nothing.
		if ( ! self::approval_request_wanted( $post_id, $entry ) ) {
			return;
		}

		// Generate a secure approval token, bound to whoever the link signs for
		// (S1-NEW-2): it stops working if the document changes hands or that
		// person may no longer sign.
		$token = self::bind_approval_token( $post_id, wp_generate_password( self::APPROVAL_TOKEN_RANDOM_LENGTH, false ), Approver_Rule::link_signer( $post_id ) );

		$expiry_days = absint( get_option( 'dpma_approval_token_expiry_days', 30 ) );
		// A stored 0 (import, REST, wp-cli — the field's min=1 is HTML-only) means
		// the 30-day default, not "expired on arrival" (PHP-B16).
		if ( $expiry_days < 1 ) {
			$expiry_days = 30;
		}
		// S1-2: store as integer epoch (not a datetime string) so the comparison in
		// check_approve_version_token() is timezone-immune. See ApprovalTokenExpiryTest.
		$expiry = time() + ( $expiry_days * DAY_IN_SECONDS );

		// P-4: store the token HASHED at rest (bearer credential — a DB read / SQLi
		// must not yield a usable approval token). The raw $token travels only to
		// the approval email via the action below; every verifier hashes the
		// provided token and compares with hash_equals().
		update_post_meta( $post_id, '_dpma_pending_token', wp_hash( $token ) );
		update_post_meta( $post_id, '_dpma_pending_token_expiry', $expiry );

		/**
		 * Fires when a held version's approval link has been minted and stored, to
		 * email it. Fired from the mail queue's run, after `dpma_version_held`.
		 *
		 * @param int    $post_id Document ID.
		 * @param array  $entry   The pending entry awaiting approval.
		 * @param string $token   The approval token (raw; only its hash is stored).
		 */
		do_action( 'dpma_version_pending_approval', $post_id, $entry, $token );

		// After the mail: the next rung is asked first, then told why.
		$this->flag_stalled_approval( $post_id );
	}

	/**
	 * Whether this document's approval is requested by email from here, rather than
	 * by an extension that requests it its own way.
	 *
	 * @param int   $post_id Document ID.
	 * @param array $entry   The pending entry.
	 * @return bool
	 */
	private static function approval_request_wanted( int $post_id, array $entry ): bool {
		/**
		 * Filters whether the approval request email is sent for a document.
		 *
		 * The per-document seam for an extension that requests approval of a
		 * document its own way and sends its own messages: return false to suppress
		 * this email for that document only. Nothing is removed from the hook table,
		 * so other documents in the same request are unaffected. A suppressed
		 * request stores no link at all, so the single-stage approval endpoint has
		 * nothing to accept beside the extension's own flow, and a stalled approval
		 * of that document is the extension's to report.
		 *
		 * @since 1.0.0
		 *
		 * @param bool  $send        Whether to send. Default true.
		 * @param int   $document_id Document ID.
		 * @param array $pending     The pending changelog entry.
		 */
		return (bool) apply_filters( 'dpma_send_version_approval_email', true, $post_id, $entry );
	}

	/**
	 * D0078 — whether a held change waits on an owner who can no longer sign it: one
	 * resolves, and they are not eligible.
	 *
	 * Not the author rule. An owner who may merely not sign their own change is
	 * eligible, and the approval request goes to the next rung as it should.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public function pending_stalled( int $post_id ): bool {
		$entry = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( ! is_array( $entry ) || array() === $entry ) {
			return false;
		}

		$owner = $this->resolve_document_owner( $post_id );

		return $owner > 0 && ! Approver_Rule::is_eligible( $owner ) && self::approval_request_wanted( $post_id, $entry );
	}

	/**
	 * Flag a stalled change to the administrator and the owner, once per pending
	 * entry: a new entry is a new episode, and the mark goes with the old one.
	 *
	 * The mark is on the entry, outside its fingerprint, so a reviewer's open form
	 * still decides this change. It is written under the entry's claim, so a decision
	 * in flight is not overwritten; a claim that is busy leaves it to the next pass.
	 *
	 * @param int $post_id Document ID.
	 * @return bool Whether this call flagged it.
	 */
	public function flag_stalled_approval( int $post_id ): bool {
		if ( ! $this->pending_stalled( $post_id ) || ! self::claim_pending_entry( $post_id ) ) {
			return false;
		}

		try {
			$entry = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
			if ( ! is_array( $entry ) || array() === $entry || ! empty( $entry['stall_flagged'] ) ) {
				return false;
			}

			$entry['stall_flagged'] = true;
			update_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, wp_slash( $entry ) );
		} finally {
			self::release_pending_entry( $post_id );
		}

		Event_Log::warning( 'approval_stalled', array( 'document_id' => $post_id ) );
		Email::instance()->send_approval_blocked_notice( $post_id, $entry );

		return true;
	}

	/**
	 * The daily pass: flag what stalled since the last one, and ask the next rung.
	 *
	 * A change stalled at its hold was flagged when its link was minted, so an
	 * unflagged one lost its owner after that. The link it carries is bound to them
	 * and is dead, so the request goes out again.
	 */
	public function check_stalled_approvals(): void {
		if ( ! get_option( 'dpma_enable_version_approval', false ) ) {
			return;
		}

		$ids = Admin\Pending_Approvals::pending_document_ids( $this->document_cpt );
		if ( array() === $ids ) {
			return;
		}

		update_meta_cache( 'post', $ids );

		foreach ( $ids as $post_id ) {
			if ( $this->flag_stalled_approval( $post_id ) ) {
				$this->resend_approval_request( $post_id );
			}
		}
	}

	/**
	 * Send a fresh approval link for the documents whose owner title moved.
	 *
	 * @param array $old_assignments Owner title => user ID, before.
	 * @param array $new_assignments Owner title => user ID, now.
	 */
	public function reissue_after_assignment_change( array $old_assignments, array $new_assignments ): void {
		$moved = array();
		foreach ( array_keys( $old_assignments + $new_assignments ) as $title ) {
			if ( absint( $old_assignments[ $title ] ?? 0 ) !== absint( $new_assignments[ $title ] ?? 0 ) ) {
				$moved[] = (string) $title;
			}
		}
		if ( array() === $moved ) {
			return;
		}

		$ids = Admin\Pending_Approvals::pending_document_ids( $this->document_cpt );
		if ( array() === $ids ) {
			return;
		}

		update_meta_cache( 'post', $ids );

		foreach ( $ids as $post_id ) {
			if ( in_array( (string) get_post_meta( $post_id, 'dpma_document_owner', true ), $moved, true ) ) {
				$this->reissue_approval_request( $post_id );
			}
		}
	}

	/**
	 * D0078 — the way a stall is put right in Free: the document changed hands, so
	 * whoever may sign now is sent a fresh link. Starts a new stall episode, so an
	 * owner who cannot sign either is flagged in turn.
	 *
	 * @param int $post_id Document ID.
	 */
	public function reissue_approval_request( int $post_id ): void {
		$entry = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( ! is_array( $entry ) || array() === $entry ) {
			return;
		}

		if ( ! empty( $entry['stall_flagged'] ) && self::claim_pending_entry( $post_id ) ) {
			try {
				$entry = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
				if ( is_array( $entry ) && array() !== $entry ) {
					unset( $entry['stall_flagged'] );
					update_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, wp_slash( $entry ) );
				}
			} finally {
				self::release_pending_entry( $post_id );
			}
		}

		$this->resend_approval_request( $post_id );
	}

	/**
	 * Void a pending change's link and queue its request again.
	 *
	 * The queue refuses a change that already has a link ({@see deliver_approval_request()}),
	 * and this one is bound to someone who can no longer use it.
	 *
	 * @param int $post_id Document ID.
	 */
	private function resend_approval_request( int $post_id ): void {
		delete_post_meta( $post_id, '_dpma_pending_token' );
		delete_post_meta( $post_id, '_dpma_pending_token_expiry' );

		Email::instance()->queue_version_approval_request( $post_id );
	}

	/**
	 * R-02 — show a held change on the document's own list row.
	 *
	 * Quick Edit re-renders the row over AJAX, which never prints admin_notices,
	 * so the held outcome is carried as row state (`display_post_states`). During
	 * the Quick Edit save the page-notice transients are consumed, because the row
	 * now says it and the next page must not repeat it.
	 *
	 * @param array<string, string> $states Post states.
	 * @param \WP_Post              $post   Post being listed.
	 * @return array<string, string>
	 */
	public function add_pending_post_state( array $states, \WP_Post $post ): array {
		if ( Content_Keys::document() !== $post->post_type ) {
			return $states;
		}

		$pending = get_post_meta( $post->ID, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( ! is_array( $pending ) || empty( $pending['version'] ) ) {
			return $states;
		}

		if ( Request::is_inline_edit_save() ) {
			$uid = get_current_user_id();
			delete_transient( 'dpma_change_held_' . $uid );
			// The conflict notice is the only surface linking a saved revision (OOS-04); keep it then.
			$conflict = get_transient( 'dpma_hold_conflict_' . $uid );
			if ( ! is_array( $conflict ) || (int) ( $conflict['revision'] ?? 0 ) <= 0 ) {
				delete_transient( 'dpma_hold_conflict_' . $uid );
			}
		}

		if ( $this->pending_stalled( $post->ID ) ) {
			$states['dpma_approval_blocked'] = esc_html__( 'Approval blocked', 'dantian-policy-management' );
		}

		$version = (string) $pending['version'];
		$author  = (int) ( $pending['author'] ?? 0 );

		// S1-1 / F25-01 — a document waiting to go live is not "a change": it is
		// not published at all until approved.
		if ( ! empty( $pending['publish_on_approval'] ) && 'pending' === $post->post_status ) {
			/* translators: %s: version number awaiting approval. */
			$states['dpma_pending_approval'] = esc_html( sprintf( __( 'Awaiting approval to publish (v%s)', 'dantian-policy-management' ), $version ) );
			return $states;
		}

		if ( $author && get_current_user_id() !== $author ) {
			$user = get_userdata( $author );
			if ( $user ) {
				/* translators: 1: pending version number, 2: display name of the author who made the change. */
				$states['dpma_pending_approval'] = esc_html( sprintf( __( 'Change awaiting approval (v%1$s, by %2$s)', 'dantian-policy-management' ), $version, $user->display_name ) );
				return $states;
			}
		}

		/* translators: %s: pending version number. */
		$states['dpma_pending_approval'] = esc_html( sprintf( __( 'Change awaiting approval (v%s)', 'dantian-policy-management' ), $version ) );
		return $states;
	}

	/**
	 * `post_updated_messages` — the document and FAQ types get their own message
	 * sets instead of core's "Post …" wording.
	 *
	 * Index 8 on the document type is not core's "submitted": it says the document
	 * was submitted for approval and is not published (S1-1). A set another plugin
	 * already registered for either type is left alone.
	 *
	 * @param array<string, array<int, string|false>> $messages Messages by post type.
	 * @return array<string, array<int, string|false>>
	 */
	public function document_updated_messages( $messages ): array {
		$messages = is_array( $messages ) ? $messages : array();
		$post     = isset( $GLOBALS['post'] ) && $GLOBALS['post'] instanceof \WP_Post ? $GLOBALS['post'] : null;

		if ( ! isset( $messages[ $this->document_cpt ] ) ) {
			$set    = $this->updated_message_set( $post, false );
			$set[8] = esc_html__( 'Document submitted for approval — not published yet.', 'dantian-policy-management' );

			$messages[ $this->document_cpt ] = $set;
		}
		if ( ! isset( $messages[ $this->faq_cpt ] ) ) {
			$messages[ $this->faq_cpt ] = $this->updated_message_set( $post, true );
		}
		return $messages;
	}

	/**
	 * The classic-editor notice set (indexes as core numbers them) for one type.
	 *
	 * Same shape as core's `post` set: the view and preview links appear only when
	 * the post being edited is of the type and has a permalink to show.
	 *
	 * @param \WP_Post|null $post Post being edited, when it is of this request.
	 * @param bool          $faq  True for the FAQ type, false for the document type.
	 * @return array<int, string|false>
	 */
	private function updated_message_set( ?\WP_Post $post, bool $faq ): array {
		$cpt  = $faq ? $this->faq_cpt : $this->document_cpt;
		$post = null !== $post && $cpt === $post->post_type ? $post : null;

		$view_link    = '';
		$preview_link = '';
		if ( null !== $post && is_post_type_viewable( $cpt ) ) {
			$view_label    = $faq ? __( 'View FAQ', 'dantian-policy-management' ) : __( 'View document', 'dantian-policy-management' );
			$preview_label = $faq ? __( 'Preview FAQ', 'dantian-policy-management' ) : __( 'Preview document', 'dantian-policy-management' );
			$view_link     = sprintf( ' <a href="%s">%s</a>', esc_url( get_permalink( $post->ID ) ), esc_html( $view_label ) );
			$preview_link  = sprintf( ' <a target="_blank" href="%s">%s</a>', esc_url( get_preview_post_link( $post ) ), esc_html( $preview_label ) );
		}

		/* translators: %s: title of the revision the post was restored to. */
		$restored = $faq ? __( 'FAQ restored to revision from %s.', 'dantian-policy-management' ) : __( 'Document restored to revision from %s.', 'dantian-policy-management' );
		$revision = Request::get_id( 'revision' );

		/* translators: %s: scheduled publish date and time. */
		$scheduled = $faq ? __( 'FAQ scheduled for: %s.', 'dantian-policy-management' ) : __( 'Document scheduled for: %s.', 'dantian-policy-management' );
		// get_post_datetime() reads post_date in the site's zone; wp_date() then
		// formats that real instant without re-applying the offset (date_i18n()
		// on strtotime() of a stored local date double-applies it).
		$publish_at = null !== $post ? get_post_datetime( $post ) : false;
		if ( false !== $publish_at ) {
			$scheduled = sprintf( $scheduled, '<strong>' . esc_html( (string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $publish_at->getTimestamp() ) ) . '</strong>' );
		} else {
			$scheduled = $faq ? __( 'FAQ scheduled.', 'dantian-policy-management' ) : __( 'Document scheduled.', 'dantian-policy-management' );
		}

		return array(
			0  => '', // Unused. Messages start at index 1.
			1  => ( $faq ? __( 'FAQ updated.', 'dantian-policy-management' ) : __( 'Document updated.', 'dantian-policy-management' ) ) . $view_link,
			2  => __( 'Custom field updated.', 'dantian-policy-management' ),
			3  => __( 'Custom field deleted.', 'dantian-policy-management' ),
			4  => $faq ? __( 'FAQ updated.', 'dantian-policy-management' ) : __( 'Document updated.', 'dantian-policy-management' ),
			5  => $revision > 0 ? sprintf( $restored, wp_post_revision_title( $revision, false ) ) : false,
			6  => ( $faq ? __( 'FAQ published.', 'dantian-policy-management' ) : __( 'Document published.', 'dantian-policy-management' ) ) . $view_link,
			7  => $faq ? __( 'FAQ saved.', 'dantian-policy-management' ) : __( 'Document saved.', 'dantian-policy-management' ),
			8  => ( $faq ? __( 'FAQ submitted.', 'dantian-policy-management' ) : __( 'Document submitted.', 'dantian-policy-management' ) ) . $preview_link,
			9  => $scheduled . $preview_link,
			10 => ( $faq ? __( 'FAQ draft updated.', 'dantian-policy-management' ) : __( 'Document draft updated.', 'dantian-policy-management' ) ) . $preview_link,
		);
	}

	/**
	 * `redirect_post_location` — after a classic-editor Publish/Schedule the
	 * gate turned into a candidate, show message 8 instead of core's
	 * "published" (6) / "scheduled" (9).
	 *
	 * @param string $location Redirect URL.
	 * @param int    $post_id  Post ID.
	 * @return string
	 */
	public function say_submitted_on_redirect( $location, $post_id = 0 ): string {
		$location = (string) $location;
		$post_id  = (int) $post_id;
		if ( $post_id <= 0 || ! self::write_was_held( $post_id ) || ! $this->is_go_live_candidate( $post_id ) ) {
			return $location;
		}
		if ( ! preg_match( '/[?&]message=(6|9)(&|$)/', $location ) ) {
			return $location;
		}
		return (string) add_query_arg( 'message', 8, $location );
	}

	/**
	 * PHP-B04 — tell an editor once that their change was not held because
	 * another author's change is already awaiting approval, and link the
	 * revision their refused text was kept as (OOS-04).
	 */
	public function maybe_show_hold_conflict_notice(): void {
		$key      = 'dpma_hold_conflict_' . get_current_user_id();
		$conflict = get_transient( $key );
		if ( ! $conflict ) {
			return;
		}
		delete_transient( $key );

		// A notice set before OOS-04 holds only the document ID.
		$revision_id = is_array( $conflict ) ? (int) ( $conflict['revision'] ?? 0 ) : 0;

		echo '<div class="notice notice-error is-dismissible"><p>';
		echo esc_html__( 'Your change was not saved: another change to this document is already awaiting approval. Once it is approved or rejected, make your change again.', 'dantian-policy-management' );
		if ( $revision_id > 0 ) {
			printf(
				' <a href="%1$s">%2$s</a>',
				esc_url( admin_url( 'revision.php?revision=' . $revision_id ) ),
				esc_html__( 'Your text was saved as a revision — restore or copy it.', 'dantian-policy-management' )
			);
		}
		echo '</p></div>';
	}

	/**
	 * PHP-B02 — tell an editor once that their change is waiting for approval
	 * (Quick Edit, importers and other writers outside the document editor).
	 */
	public function maybe_show_change_held_notice(): void {
		$key  = 'dpma_change_held_' . get_current_user_id();
		$held = get_transient( $key );
		if ( ! $held ) {
			return;
		}
		delete_transient( $key );

		// A go-live hold (F25-01): the document is not live, so there is no
		// approved version on the front end — say what happens instead. The
		// scalar form (a post ID) is a live document's held change.
		if ( is_array( $held ) && ! empty( $held['go_live'] ) ) {
			$owner   = $this->user_display_name( $this->resolve_document_owner( (int) ( $held['post_id'] ?? 0 ) ) );
			$message = sprintf(
				/* translators: %s: who approves — the document owner's name, or "an approver". */
				__( 'Submitted for approval. This document is not published; it goes live when %s approves it.', 'dantian-policy-management' ),
				'' !== $owner ? $owner : __( 'an approver', 'dantian-policy-management' )
			);
		} elseif ( is_array( $held ) && is_string( $held['notice'] ?? null ) && '' !== trim( $held['notice'] ) ) {
			// F-S42-02 — a save that could not approve its author's own held
			// change says why (an extension's refusal, or a decision in progress).
			$message = $held['notice'];
		} else {
			$message = __( 'Your change to this document is waiting for approval. Readers keep seeing the approved version until it is approved.', 'dantian-policy-management' );
		}
		printf(
			'<div class="notice notice-info is-dismissible"><p>%s</p></div>',
			esc_html( $message )
		);
	}

	/**
	 * D0078 — on a document's edit screen, tell the administrator and its owner that
	 * its held change is blocked. Asked on every load, so it clears itself the
	 * moment the document has an owner who can sign.
	 */
	public function maybe_show_stalled_approval_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || $this->document_cpt !== $screen->post_type ) {
			return;
		}

		$post = get_post();
		if ( ! ( $post instanceof \WP_Post ) || ! $this->pending_stalled( $post->ID ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) && $this->resolve_document_owner( $post->ID ) !== get_current_user_id() ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html__( 'Approval blocked: this document\'s owner can no longer approve changes, so their approval link has stopped working. Anyone else who can approve has been asked. To put it right, assign the owner title to someone who can approve; they are sent a fresh link.', 'dantian-policy-management' )
		);
	}

	/**
	 * Scheduled documents a user who now needs approval scheduled before the
	 * first-publish gate existed (HD-3). Cron publishes `future` rows with
	 * wp_publish_post(), which no filter can stop, so these go live unapproved
	 * unless someone reviews them — no migration, they are listed instead.
	 *
	 * @return int[] Document IDs.
	 */
	public function legacy_unapproved_schedules(): array {
		if ( ! (bool) get_option( 'dpma_enable_versioning', true ) || ! (bool) get_option( 'dpma_enable_version_approval', false ) ) {
			return array();
		}

		// F-S43-01 — a compliance list is not capped. Page through every scheduled
		// document, soonest to publish first (the most urgent). Each page is primed
		// and probed once (F-S32-04), so the cost stays a few queries per 100
		// documents; the pending-version check below reads the primed meta.
		$per_page = 100;
		$page     = 1;
		$found    = array();
		$more     = true;
		do {
			$ids = get_posts(
				array(
					'post_type'             => $this->document_cpt,
					'dpma_apply_visibility' => false, // System query: covers every document.
					'post_status'           => 'future',
					'fields'                => 'ids',
					'posts_per_page'        => $per_page,
					'paged'                 => $page,
					'orderby'               => array(
						'post_date' => 'ASC',
						'ID'        => 'ASC',
					),
					'no_found_rows'         => true,
					'suppress_filters'      => false,
				)
			);

			$ids = array_map( 'intval', (array) $ids );
			if ( array() === $ids ) {
				break;
			}

			// F-S32-04 — this runs on every dashboard and documents-list load for an
			// administrator. Read the post rows and their meta in two queries,
			// instead of several queries per document.
			_prime_post_caches( $ids, false, true );

			foreach ( $ids as $id ) {
				if ( is_array( get_post_meta( $id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true ) ) ) {
					continue;
				}
				$post      = get_post( $id );
				$scheduler = (int) get_post_meta( $id, '_edit_last', true );
				if ( $scheduler <= 0 && $post ) {
					$scheduler = (int) $post->post_author;
				}
				if ( $this->held_for_go_live( $id, $scheduler, ! $this->has_gone_live( $id ) ) ) {
					$found[] = $id;
				}
			}

			$more = count( $ids ) >= $per_page;
			++$page;
		} while ( $more );

		return $found;
	}

	/**
	 * HD-3 — list legacy unapproved schedules for administrators on the
	 * documents list and the dashboard.
	 */
	public function maybe_show_legacy_scheduled_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ( 'dashboard' !== $screen->id && 'edit-' . $this->document_cpt !== $screen->id ) ) {
			return;
		}

		$ids = $this->legacy_unapproved_schedules();
		if ( array() === $ids ) {
			return;
		}

		echo '<div class="notice notice-warning"><p>';
		echo esc_html__( 'These documents were scheduled to publish by someone whose changes now need approval, before first publication required it. They will go live at their scheduled time unless you review them (approve by leaving them scheduled, or switch them to draft):', 'dantian-policy-management' );
		echo '</p><ul>';
		foreach ( $ids as $id ) {
			printf(
				'<li><a href="%1$s">%2$s</a></li>',
				esc_url( (string) get_edit_post_link( $id ) ),
				esc_html( get_the_title( $id ) )
			);
		}
		echo '</ul></div>';
	}

	/**
	 * Put the previously-approved title/content/excerpt back on the live row.
	 *
	 * Delegates to {@see Versioning::revert_live_row()}, the one write the
	 * scheduling path shares: a direct row update that must not re-fire
	 * save_post, with the post cache cleared beside it.
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $prev    Approved version: title, content, excerpt.
	 */
	private function revert_row_to( int $post_id, array $prev ): void {
		Versioning::revert_live_row( $post_id, $prev );
	}

	/**
	 * The version label a new document starts at.
	 *
	 * The same X.Y.Z format calculate_next_version() emits, so a label reads
	 * "1.0.0" from creation through every bump ("1.1.0", "2.0.0") rather than
	 * jumping from "1.0" to "1.1.0". Single-sourced so the label seeded on
	 * creation and the 1.0.0 entry recorded at first publish cannot diverge.
	 * Public so the seed and the first-publish entry share it (F-S48-05). It
	 * is not a reader's fallback: a label-less document reads as
	 * LEGACY_FALLBACK_VERSION (OOS-PHP-25).
	 *
	 * @since 1.0.0
	 */
	public const INITIAL_VERSION = '1.0.0';

	/**
	 * The label a document with no stored `dpma_current_version` carries in
	 * acknowledgement records and snapshots (F-S47-08).
	 *
	 * Those records were stamped '1.0' before the 1.0.0 seed existed, and an
	 * acknowledgement is valid only against an equal or compatible label, so the
	 * readers that compare with them or stamp into them keep this value. It is
	 * also the registered `dpma_current_version` default, so get_post_meta()
	 * already returns it for a label-less document and current_version() falls
	 * back to it too (OOS-PHP-25). No backfill: re-stamping the meta would mark
	 * existing acknowledgements Outdated.
	 *
	 * @since 1.0.0
	 */
	public const LEGACY_FALLBACK_VERSION = '1.0';

	/**
	 * A document's current version label.
	 *
	 * The `dpma_current_version` meta, or LEGACY_FALLBACK_VERSION for a document
	 * that has none. That fallback equals the meta's registered default, which
	 * get_post_meta() already returns for a label-less document, so the accessor
	 * answers the same under a unit double as on a live site (OOS-PHP-25). New
	 * documents are seeded INITIAL_VERSION explicitly ({@see on_post_created()});
	 * a writer that needs the seed uses first_publish_version(), never this.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 * @since 1.0.0
	 */
	public static function current_version( int $post_id ): string {
		$version = get_post_meta( $post_id, 'dpma_current_version', true );

		return is_string( $version ) && '' !== $version ? $version : self::LEGACY_FALLBACK_VERSION;
	}

	/**
	 * The version a document's first publish records: its STORED label, or
	 * INITIAL_VERSION while none is stored.
	 *
	 * Not current_version(): the registered '1.0' default (and that accessor's
	 * legacy fallback) would record a document published before its label is
	 * seeded as "1.0" while the seed and its snapshots say 1.0.0.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	private static function first_publish_version( int $post_id ): string {
		$label = metadata_exists( 'post', $post_id, 'dpma_current_version' )
			? get_post_meta( $post_id, 'dpma_current_version', true )
			: '';

		return is_string( $label ) && '' !== $label ? $label : self::INITIAL_VERSION;
	}

	/**
	 * `wp_after_insert_post` — seed a new document's version label.
	 *
	 * FREE-M4 — only the label (`dpma_current_version`): it is not a governance
	 * claim, and its readers default to "1.0" when it is absent. The 1.0.0
	 * HISTORY entry is not written here: opening Add New or saving a draft
	 * approves nothing. It is recorded when the document is first published
	 * (record_initial_version_on_first_publish()).
	 *
	 * The editor's `auto-draft` is skipped; the label is seeded by the write
	 * that makes the document real — an insert of any other status, or the
	 * first save of the auto-draft (an update whose row was an auto-draft).
	 *
	 * @param int           $post_id     Post ID.
	 * @param \WP_Post      $post        Post object.
	 * @param bool          $update      Whether this is an update (true) or new insert (false).
	 * @param \WP_Post|null $post_before Post object before the update, or null for new posts.
	 */
	public function on_post_created( int $post_id, \WP_Post $post, bool $update, $post_before ): void {
		if ( $post->post_type !== $this->document_cpt || 'auto-draft' === $post->post_status ) {
			return;
		}

		$created = ! $update || ( $post_before instanceof \WP_Post && 'auto-draft' === $post_before->post_status );
		if ( ! $created || metadata_exists( 'post', $post_id, 'dpma_current_version' ) ) {
			return;
		}

		update_post_meta( $post_id, 'dpma_current_version', self::INITIAL_VERSION );
	}

	/**
	 * `transition_post_status` (priority 5) — record version 1.0.0 when a
	 * document goes live for the first time WITHOUT approval being held.
	 *
	 * FREE-M4 — the "Initial Version" entry is written at first publish (into
	 * `publish`, or `future` when it is scheduled: the decision to go live, as
	 * on_candidate_status_transition() treats it), dated then and credited to
	 * the publisher:
	 * - under version approval, the publisher passed the go-live gate
	 *   (held_for_go_live()), so their publish is the approval;
	 * - otherwise they are recorded only when they could approve
	 *   (validate_approver_id(): an eligible owner or eligible role), else 0.
	 *
	 * Not here: a go-live candidate (its pending entry publishes on approval —
	 * on_candidate_status_transition() / commit_go_live_candidate() record it
	 * through finalise_candidate(), so the version is recorded once), a
	 * promotion write, a document that already has history, and one that has
	 * gone live before. Priority 5 runs ahead of mark_went_live() (10), so an
	 * absent `_dpma_went_live` still means "never live" in this transition.
	 *
	 * The entry goes through commit_version(), THE version writer (C-02).
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public function record_initial_version_on_first_publish( $new_status, $old_status, $post ): void {
		if ( ! in_array( $new_status, array( 'publish', 'future' ), true ) || $new_status === $old_status
			|| ! ( $post instanceof \WP_Post ) || $post->post_type !== $this->document_cpt ) {
			return;
		}
		$post_id = (int) $post->ID;
		if ( self::$promoting_post_id === $post_id
			|| metadata_exists( 'post', $post_id, 'dpma_changelog' )
			|| get_post_meta( $post_id, '_dpma_went_live', true ) ) {
			return;
		}
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( is_array( $pending ) && ! empty( $pending['publish_on_approval'] ) ) {
			return;
		}

		$user_id = get_current_user_id();
		$gated   = (bool) get_option( 'dpma_enable_versioning', true ) && (bool) get_option( 'dpma_enable_version_approval', false );
		if ( $gated ) {
			$approver = $user_id;
		} else {
			$approver = $this->validate_approver_id( $user_id, $post_id );
		}

		$this->commit_version(
			$post_id,
			array(
				'version'     => self::INITIAL_VERSION,
				'type'        => 'major',
				'date'        => Clock::today(),
				'description' => __( 'Initial Version', 'dantian-policy-management' ),
				'author'      => $user_id > 0 ? $user_id : (int) $post->post_author,
				'approved_by' => $approver,
			),
			array(
				'approved_by' => $approver,
				'initial'     => true,
			)
		);
	}

	/**
	 * C-02 — THE writer of a committed version: appends the changelog entry,
	 * stamps `dpma_current_version` and fires the governance bundle.
	 *
	 * Every way a version is committed — an approved pending version, a go-live
	 * candidate, an authorised editor save, a scheduled go-live, a restore —
	 * comes through here, so none of them can drop a step. Order (load-bearing):
	 *
	 *  1. `content` given → promote_content(). It runs BEFORE the stamp:
	 *     wp_update_post() fires pre_post_update, on which
	 *     Versioning::maybe_store_snapshot() files the OUTGOING content under
	 *     `dpma_current_version` as it stands at that instant — the old version.
	 *     Bumping first would label the old text with the new number (ACC-2).
	 *     A failed write commits nothing (F25-04).
	 *  2. The entry is normalised: version computed when absent, staging and
	 *     go-live bookkeeping keys dropped (a changelog entry is metadata, never
	 *     the document's HTML).
	 *  3. Changelog appended, version stamped, `meta` written.
	 *  4. `from_pending`: the pending entry, its token and any owed notice are
	 *     cleared and the review outcome recorded — before the events, so no
	 *     listener sees a stale pending entry.
	 *  5. `dpma_major_version_change` (when the change type warrants
	 *     re-acknowledgement), then `dpma_version_approved`.
	 *
	 * `initial` (S1-1, a first publish): the 1.0.0 entry is appended (FREE-M4:
	 * drafts carry no history), or — for a draft created before FREE-M4, which
	 * was seeded with one on insert — that seeded entry is stamped with the
	 * approver, date and description; the version does not change, and nothing
	 * was live, so no acknowledgements are invalidated. `dpma_version_approved`
	 * carries `initial => true`.
	 *
	 * @internal Approval has already been decided. Never call this from an
	 *           interactive request — use submit_version().
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $entry   Changelog entry (type, description, author, approved_by[, version, suggestion_id]).
	 * @param array<string, mixed> $args    Optional: `content` (?array, promote_content() keys; absent = already
	 *                                      live), `approved_by` (int, 0 = keep the entry's), `meta` (key => value
	 *                                      written after the stamp, before the events), `from_pending` (bool, the
	 *                                      entry was the document's pending version), `initial` (bool, see above).
	 * @return bool False when the promotion write failed (nothing was recorded).
	 */
	public function commit_version( int $post_id, array $entry, array $args = array() ): bool {
		$approved_by  = (int) ( $args['approved_by'] ?? 0 );
		$initial      = ! empty( $args['initial'] );
		$from_pending = ! empty( $args['from_pending'] );

		if ( isset( $args['content'] ) && is_array( $args['content'] )
			&& ! self::promote_content( $post_id, $args['content'], $approved_by ) ) {
			return false;
		}

		$entry = $this->strip_candidate_keys( $entry );
		if ( $approved_by ) {
			$entry['approved_by'] = $approved_by;
		}

		// Read the changelog after the promotion, so nothing written during
		// wp_update_post() is clobbered.
		$changelog = get_post_meta( $post_id, 'dpma_changelog', true );
		$changelog = is_array( $changelog ) ? $changelog : array();

		// A first publish keeps the version: it stamps a pre-FREE-M4 seed entry,
		// else appends the entry (and writes the version, for a document with
		// no label).
		$stamp = ! $initial;
		if ( $initial ) {
			// Only a STORED label: `dpma_current_version` is registered with a
			// '1.0' default, which get_post_meta() returns while no label is
			// stored yet — a document published in the request that creates it
			// (the label is seeded on wp_after_insert_post, after this) recorded
			// its first entry as "1.0" while its label and snapshots said 1.0.0.
			$label   = metadata_exists( 'post', $post_id, 'dpma_current_version' ) ? (string) get_post_meta( $post_id, 'dpma_current_version', true ) : '';
			$version = '' !== $label ? $label : (string) ( $entry['version'] ?? self::INITIAL_VERSION );
			$record  = null;
			foreach ( $changelog as $i => $seeded ) {
				if ( is_array( $seeded ) && (string) ( $seeded['version'] ?? '' ) === $version ) {
					$changelog[ $i ]['approved_by'] = $approved_by;
					$changelog[ $i ]['date']        = Clock::today();
					if ( '' !== (string) ( $entry['description'] ?? '' ) ) {
						$changelog[ $i ]['description'] = (string) $entry['description'];
					}
					$changelog[ $i ] = self::with_decision_channel( $post_id, $changelog[ $i ], ! $approved_by );
					$changelog[ $i ] = self::with_self_approval( $post_id, $changelog[ $i ], $from_pending );
					$record          = $changelog[ $i ];
					break;
				}
			}
			if ( null === $record ) {
				$record                = $entry;
				$record['version']     = $version;
				$record['approved_by'] = $approved_by;
				$record                = self::with_decision_channel( $post_id, $record, ! $approved_by );
				$record                = self::with_self_approval( $post_id, $record, $from_pending );
				$changelog[]           = $record;
				$stamp                 = '' === $label;
			}
			$entry = $record;
		} else {
			$type        = (string) ( $entry['type'] ?? 'patch' );
			$entry       = array( 'version' => (string) ( $entry['version'] ?? $this->compute_next_version( $post_id, $type ) ) ) + $entry;
			$entry       = self::with_decision_channel( $post_id, $entry, empty( $entry['approved_by'] ) );
			$entry       = self::with_self_approval( $post_id, $entry, $from_pending );
			$changelog[] = $entry;
		}

		// update_post_meta() unslashes its value: slash it, or every backslash in
		// a description is lost (F25-06).
		update_post_meta( $post_id, 'dpma_changelog', wp_slash( $changelog ) );
		if ( $stamp ) {
			update_post_meta( $post_id, 'dpma_current_version', (string) $entry['version'] );
		}

		foreach ( (array) ( $args['meta'] ?? array() ) as $key => $value ) {
			update_post_meta( $post_id, (string) $key, wp_slash( $value ) );
		}

		if ( $from_pending ) {
			$this->clear_pending_meta( $post_id );
			// R-13 — the author's end signal. After the promotion write: that write
			// fires save_post, which clears an outcome already seen.
			$this->record_review_outcome( $post_id, 'approved', $entry, $approved_by ? $approved_by : get_current_user_id() );
		}

		if ( $initial ) {
			do_action( 'dpma_version_approved', $post_id, array( 'initial' => true ) + $entry );
			return true;
		}

		// Trigger re-acknowledgement if warranted.
		if ( Feature_Flags::is_ack_system_enabled() && $this->should_trigger_reack( (string) ( $entry['type'] ?? 'patch' ) ) ) {
			do_action( 'dpma_major_version_change', $post_id, $entry['version'] );
		}

		/**
		 * Fires once a version is committed: its content is live and its
		 * changelog entry recorded. The one event for every commit path.
		 *
		 * @param int   $post_id Document ID.
		 * @param array $entry   The committed changelog entry.
		 */
		do_action( 'dpma_version_approved', $post_id, $entry );

		return true;
	}

	/**
	 * C-02 — THE entry point for an interactive change to a document's content
	 * and version (Apply As-Is, the block-editor suggestion completion, an
	 * extension acting for a user in a request).
	 *
	 * Applies the whole rule set so no caller can forget part of it:
	 *  1. Versioning off: the content is written as an ordinary (gated) write;
	 *     no version is recorded. A write the gate turns away answers
	 *     SUBMIT_REFUSED, one it stages answers SUBMIT_HELD.
	 *  2. Another author's change is awaiting approval → refused (PHP-B04).
	 *  3. A go-live candidate (S1-1 / F25-01: a document held in `pending` on
	 *     its way to going live): the row IS the change, so the content is
	 *     written into it through the write gate, which re-opens the
	 *     candidate's review under the same rule as any other write to it —
	 *     one rule, not two. The change waits with the candidate.
	 *  4. The change needs approval (approval_disposition() = hold) → staged
	 *     for the owner; the live document is unchanged.
	 *  5. Otherwise committed now through commit_version(): promotion, version,
	 *     re-acknowledgement, `dpma_version_approved`. The approver recorded is
	 *     decided here (auto_approver_id()), never by the caller, and the content
	 *     is filtered as the CURRENT user (a caller-supplied `unfiltered_html`
	 *     is ignored).
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $change  `type` (major|minor|patch, default patch), `description`
	 *                                      (string), `author` (int, default the current user),
	 *                                      `suggestion_id` (int, optional), `content` (?array of
	 *                                      title/content/excerpt; absent = already in the row —
	 *                                      save_post callers only).
	 * @return string One of the SUBMIT_* constants.
	 */
	public function submit_version( int $post_id, array $change ): string {
		// XD-php-022 — a submit is one write: its answer describes that write
		// only, not a hold left by an earlier write to this document in the
		// request. The gate resets the flag itself for the writes it judges; with
		// versioning off it judges none, so a stale flag would answer for this one.
		// The gate's own carry-over across writes it does not judge is unchanged.
		unset( self::$held_writes[ $post_id ] );

		$author  = (int) ( $change['author'] ?? get_current_user_id() );
		$type    = in_array( $change['type'] ?? '', array( 'major', 'minor', 'patch' ), true ) ? (string) $change['type'] : 'patch';
		$content = null;
		if ( isset( $change['content'] ) && is_array( $change['content'] ) ) {
			$content = array(
				'title'   => (string) ( $change['content']['title'] ?? '' ),
				'content' => (string) ( $change['content']['content'] ?? '' ),
				'excerpt' => (string) ( $change['content']['excerpt'] ?? '' ),
			);
		}
		$description = trim( (string) ( $change['description'] ?? '' ) );
		$system      = array();
		if ( '' === $description ) {
			// F-S36-06 — stored in the site's language, with its code.
			$default     = Versioning::system_entry( Versioning::SYSTEM_NO_DESCRIPTION );
			$description = $default['description'];
			$system      = $default['system'];
		}

		// P-S4-01 — the branch comes from submit_route(), the same answer
		// submit_disposition() gives a caller before it asks, so the prediction
		// and the act cannot follow different rules.
		$route = $this->submit_route( $post_id, $author );

		if ( 'unversioned' === $route ) {
			if ( null === $content ) {
				return self::SUBMIT_UNVERSIONED;
			}
			$written = $this->write_through_gate( $post_id, $content );
			if ( ! $written ) {
				return self::SUBMIT_FAILED;
			}
			// F-S61-03 — the gate can turn the write away (another author's
			// change is pending): that is a refusal, not a change held for approval.
			$outcome = self::write_hold_outcome( $post_id );
			if ( 'refused' === $outcome ) {
				return self::SUBMIT_REFUSED;
			}
			return '' !== $outcome ? self::SUBMIT_HELD : self::SUBMIT_UNVERSIONED;
		}

		if ( 'refused' === $route ) {
			return self::SUBMIT_REFUSED;
		}

		if ( 'candidate' === $route ) {
			if ( null === $content ) {
				return self::SUBMIT_HELD;
			}
			// The resubmission takes this change's description (and type).
			self::$candidate_metabox_entries[ $post_id ] = array(
				'description' => $description,
				'type'        => $type,
				'system'      => $system,
			);
			$written = $this->write_through_gate( $post_id, $content );
			unset( self::$candidate_metabox_entries[ $post_id ] );
			if ( ! $written ) {
				return self::SUBMIT_FAILED;
			}
			// The gate refuses a candidate's write while another author's change
			// is pending: nothing waits with the candidate then.
			return 'refused' === self::write_hold_outcome( $post_id ) ? self::SUBMIT_REFUSED : self::SUBMIT_HELD;
		}

		$entry = array(
			'type'        => $type,
			'date'        => Clock::today(),
			'description' => $description,
			'author'      => $author,
			'approved_by' => 0,
		);
		if ( array() !== $system ) {
			$entry['system'] = $system;
		}
		if ( ! empty( $change['suggestion_id'] ) ) {
			// PHP-B15 — links the version to the suggestion it applies.
			$entry['suggestion_id'] = (int) $change['suggestion_id'];
		}

		if ( 'hold' === $route ) {
			$entry = array( 'version' => $this->compute_next_version( $post_id, $type ) ) + $entry;
			if ( null === $content ) {
				$held = $this->hold_saved_content_for_approval( $post_id, $entry );
			} else {
				$held = $this->stage_content_for_approval( $post_id, $entry, $content );
			}
			return $held ? self::SUBMIT_HELD : self::SUBMIT_REFUSED;
		}

		$entry['approved_by'] = $this->auto_approver_id( $post_id );
		if ( 0 === $entry['approved_by'] && 'auto_no_approver' === $this->approval_disposition( $post_id ) ) {
			// F-03 — nobody could approve it: say so, and who applied it.
			$entry += self::no_approver_reason();
		}
		if ( null !== $content ) {
			$content['unfiltered_html'] = current_user_can( 'unfiltered_html' );
		}

		return $this->commit_version( $post_id, $entry, array( 'content' => $content ) )
			? self::SUBMIT_COMMITTED
			: self::SUBMIT_FAILED;
	}

	/**
	 * P-S4-01 — what submit_version() would do with a change to $post_id by
	 * $author, decided BEFORE anything is written.
	 *
	 * For a caller that has to refuse, or ask the user's consent, before it writes
	 * (Moderation's "Apply in editor" refuses a document that has another author's
	 * pending change): the answer must describe the outcome, and the outcome is
	 * decided here.
	 * submit_version() branches on the same private answer (submit_route()), so
	 * the two can never disagree about which rule applies:
	 *  - SUBMIT_UNVERSIONED — versioning is off: the content is written as an
	 *                         ordinary write and no version is recorded;
	 *  - SUBMIT_REFUSED     — another author's change is awaiting approval;
	 *  - SUBMIT_HELD        — a go-live candidate, or the change needs the
	 *                         owner's approval: the live document is unchanged;
	 *  - SUBMIT_COMMITTED   — the change goes live now as a new version.
	 *
	 * The act can still end SUBMIT_FAILED (a write that did not happen); that is
	 * an outcome, not a route, and is never predicted.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Document ID.
	 * @param int $author  Author of the change (0 = the current user).
	 * @return string One of SUBMIT_UNVERSIONED, SUBMIT_REFUSED, SUBMIT_HELD, SUBMIT_COMMITTED.
	 */
	public function submit_disposition( int $post_id, int $author = 0 ): string {
		$route = $this->submit_route( $post_id, $author > 0 ? $author : get_current_user_id() );

		switch ( $route ) {
			case 'unversioned':
				return self::SUBMIT_UNVERSIONED;
			case 'refused':
				return self::SUBMIT_REFUSED;
			case 'candidate':
			case 'hold':
				return self::SUBMIT_HELD;
			default:
				return self::SUBMIT_COMMITTED;
		}
	}

	/**
	 * The branch submit_version() takes for a change to $post_id by $author —
	 * the C-02 rule order, in one place (see submit_version()'s docblock).
	 *
	 * Versioning off is 'unversioned' whoever writes: the write gate holds
	 * nothing while versioning is off (hold_unapproved_write() returns early).
	 *
	 * @param int $post_id Document ID.
	 * @param int $author  Author of the change.
	 * @return string 'unversioned' | 'refused' | 'candidate' | 'hold' | 'commit'.
	 */
	private function submit_route( int $post_id, int $author ): string {
		if ( ! (bool) get_option( 'dpma_enable_versioning', true ) ) {
			return 'unversioned';
		}
		if ( $this->has_pending_change_by_another( $post_id, $author ) ) {
			return 'refused';
		}
		if ( $this->is_go_live_candidate( $post_id ) ) {
			return 'candidate';
		}
		if ( 'hold' === $this->approval_disposition( $post_id ) ) {
			return 'hold';
		}
		return 'commit';
	}

	/**
	 * An ordinary content write — NOT a promotion, so the write gate judges it
	 * like any other writer's.
	 *
	 * @param int                   $post_id Document ID.
	 * @param array<string, string> $content title/content/excerpt.
	 * @return bool Whether the write succeeded.
	 */
	private function write_through_gate( int $post_id, array $content ): bool {
		// wp_insert_post() unslashes its input: pass slashed fields.
		$result = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_title'   => $content['title'],
					'post_content' => $content['content'],
					'post_excerpt' => $content['excerpt'],
				)
			),
			true
		);
		return ! ( $result instanceof \WP_Error ) && (int) $result > 0;
	}

	/**
	 * Apply a pending version — promote it to the live changelog.
	 *
	 * @param int $post_id     Post ID.
	 * @param int $approved_by User ID who approved.
	 * @return bool False when nothing is pending, or the promotion write failed
	 *              (the pending version is kept for a retry).
	 */
	public function apply_pending_version( int $post_id, int $approved_by = 0 ): bool {
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( empty( $pending ) || ! is_array( $pending ) ) {
			return false;
		}

		// F25-01 / S1-1 — a candidate held on its way to going live: the row is
		// the change, approval publishes it.
		if ( ! empty( $pending['publish_on_approval'] ) ) {
			return $this->commit_go_live_candidate( $post_id, $pending, $approved_by );
		}

		// F-PENDING-CONTENT: the staged content (held since the save that created
		// this pending version — see create_pending_version()) goes live first,
		// then the version is stamped (commit_version()'s order, ACC-2). Absent
		// for pre-fix pending versions and for holds where staging never
		// occurred: the version still moves.
		//
		// PHP-B05 — publish exactly what was staged. The content was judged at
		// stage time against the STAGER's unfiltered_html; re-running KSES here
		// would judge it as the approver — or as nobody, on an emailed link — and
		// strip markup the author was entitled to save. An entry with no
		// flag stays filtered (safe default).
		$content = null;
		if ( ! empty( $pending['staged_content'] ) && is_array( $pending['staged_content'] ) ) {
			$content = array(
				'title'           => (string) ( $pending['staged_content']['title'] ?? '' ),
				'content'         => (string) ( $pending['staged_content']['content'] ?? '' ),
				'excerpt'         => (string) ( $pending['staged_content']['excerpt'] ?? '' ),
				'unfiltered_html' => ! empty( $pending['staged_content']['unfiltered_html'] ),
			);
		}

		return $this->commit_version(
			$post_id,
			$pending,
			array(
				'content'      => $content,
				'approved_by'  => $approved_by,
				'from_pending' => true,
			)
		);
	}

	/**
	 * Reject a pending version — discard it and optionally notify author.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $reason      Rejection reason (optional).
	 * @param int    $rejected_by User ID who rejected. 0 = the current user, then the
	 *                            link's signer — the emailed-link route runs with no
	 *                            user, and the decision there is the signer's. Stored on
	 *                            the entry (`rejected_by`) that `dpma_version_rejected`
	 *                            carries, the way `approved_by` is on the approve side.
	 * @return bool
	 */
	public function reject_pending_version( int $post_id, string $reason = '', int $rejected_by = 0 ): bool {
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( empty( $pending ) || ! is_array( $pending ) ) {
			return false;
		}

		// F15-01 — who decided. Resolved before anything is discarded.
		if ( $rejected_by <= 0 ) {
			$rejected_by = get_current_user_id();
		}
		if ( $rejected_by <= 0 ) {
			$rejected_by = Approver_Rule::link_signer( $post_id );
		}
		$pending['rejected_by'] = $rejected_by;
		// F-S44-04 — nobody resolved: record how the rejection was made.
		$pending = self::with_decision_channel( $post_id, $pending, $rejected_by <= 0 );

		// Clean up pending meta.
		delete_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW );
		delete_post_meta( $post_id, '_dpma_pending_token' );
		delete_post_meta( $post_id, '_dpma_pending_token_expiry' );
		// R-01 — resolved before its notice went out: nothing is owed any more.
		if ( get_post_meta( $post_id, '_dpma_pending_notify_owed', true ) ) {
			$this->clear_owed_notice( $post_id );
		}

		// R-13 — keep the rejected text and tell its author what happened.
		$this->record_review_outcome(
			$post_id,
			'rejected',
			$pending,
			$rejected_by,
			$reason,
			is_array( $pending['staged_content'] ?? null )
				? $this->keep_text_as_revision( $post_id, $pending['staged_content'], (int) ( $pending['author'] ?? 0 ) )
				: 0
		);

		// A rejected go-live candidate goes back to draft (not go-live, so the
		// gate lets it through); its text stays in the row, so no revision is
		// kept. The transition is the rejection's, not a withdrawal.
		// F-S48-01 — a row that is still the submitted text (its hash) is
		// re-written verbatim, as approval writes it: re-running KSES over it as
		// the rejecter would strip an unfiltered-HTML author's markup from their
		// own draft. A row that changed since is written as before.
		if ( ! empty( $pending['publish_on_approval'] ) ) {
			$post = get_post( $post_id );
			if ( $post && 'pending' === $post->post_status ) {
				$verbatim                = $this->candidate_row_is_reviewed( $pending, $post );
				self::$rejecting_post_id = $post_id;
				try {
					if ( $verbatim ) {
						kses_remove_filters();
					}
					wp_update_post(
						array(
							'ID'          => $post_id,
							'post_status' => 'draft',
						)
					);
				} finally {
					self::$rejecting_post_id = null;
					if ( $verbatim ) {
						kses_init();
					}
				}
			}
		}

		do_action( 'dpma_version_rejected', $post_id, $pending, $reason );

		return true;
	}

	/**
	 * AJAX handler: approve a pending version.
	 */
	public function ajax_approve_pending_version(): void {
		if ( ! check_ajax_referer( 'dpma_approve_pending', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'dantian-policy-management' ) ), 403 );
		}

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		if ( ! $post_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid document.', 'dantian-policy-management' ) ), 400 );
		}

		// The one approval rule: see user_can_approve_pending().
		if ( ! $this->user_can_approve_pending( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		// F-S32-01 — bound to the change the approver was shown.
		$fingerprint = isset( $_POST['fingerprint'] ) ? sanitize_key( wp_unslash( $_POST['fingerprint'] ) ) : '';
		$outcome     = $this->decide_pending( $post_id, 'approve', $fingerprint, get_current_user_id() );

		if ( self::DECISION_STALE === $outcome ) {
			wp_send_json_error(
				array(
					'message' => self::stale_decision_message(),
					'stale'   => true,
				),
				409
			);
		}

		if ( self::DECISION_BUSY === $outcome ) {
			wp_send_json_error( array( 'message' => self::busy_decision_message() ), 409 );
		}

		if ( self::DECISION_DECIDED !== $outcome ) {
			// F25-04 — the entry is still there when its promotion write failed.
			wp_send_json_error(
				array(
					'message' => self::DECISION_FAILED === $outcome
						? __( 'The version could not be published. Nothing was changed — please try again.', 'dantian-policy-management' )
						: __( 'No pending version found.', 'dantian-policy-management' ),
				),
				self::DECISION_FAILED === $outcome ? 500 : 404
			);
		}

		wp_send_json_success(
			array(
				'message'  => __( 'Version approved and published.', 'dantian-policy-management' ),
				'redirect' => get_edit_post_link( $post_id, 'raw' ),
			)
		);
	}

	/**
	 * AJAX handler: reject a pending version.
	 */
	public function ajax_reject_pending_version(): void {
		if ( ! check_ajax_referer( 'dpma_reject_pending', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'dantian-policy-management' ) ), 403 );
		}

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		$reason  = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';

		if ( ! $post_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid document.', 'dantian-policy-management' ) ), 400 );
		}

		if ( ! $this->user_can_decide_pending( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		if ( self::rejection_reason_refused( $reason ) ) {
			wp_send_json_error( array( 'message' => self::reason_required_message() ), 400 );
		}

		// F-S32-01 — bound to the change the approver was shown.
		$fingerprint = isset( $_POST['fingerprint'] ) ? sanitize_key( wp_unslash( $_POST['fingerprint'] ) ) : '';
		$outcome     = $this->decide_pending( $post_id, 'reject', $fingerprint, 0, $reason );

		if ( self::DECISION_STALE === $outcome ) {
			wp_send_json_error(
				array(
					'message' => self::stale_decision_message(),
					'stale'   => true,
				),
				409
			);
		}

		if ( self::DECISION_BUSY === $outcome ) {
			wp_send_json_error( array( 'message' => self::busy_decision_message() ), 409 );
		}

		if ( self::DECISION_DECIDED !== $outcome ) {
			wp_send_json_error( array( 'message' => __( 'No pending version found.', 'dantian-policy-management' ) ), 404 );
		}

		wp_send_json_success(
			array(
				'message'  => __( 'Pending version rejected.', 'dantian-policy-management' ),
				'redirect' => get_edit_post_link( $post_id, 'raw' ),
			)
		);
	}

	/**
	 * Parse version string into components.
	 *
	 * @param string $version Version string (e.g., "1.2.3" or "1.2").
	 * @return array{major: int, minor: int, patch: int}
	 */
	private function parse_version( string $version ): array {
		$parts = array_map( 'intval', explode( '.', $version ) );
		return array(
			'major' => $parts[0] ?? 1,
			'minor' => $parts[1] ?? 0,
			'patch' => $parts[2] ?? 0,
		);
	}

	/**
	 * Calculate the next version based on change type.
	 *
	 * @param string $current_version Current version string.
	 * @param string $change_type     Change type: major, minor, or patch.
	 * @return string New version string.
	 */
	private function calculate_next_version( string $current_version, string $change_type ): string {
		$parts = $this->parse_version( $current_version );

		switch ( $change_type ) {
			case 'major':
				++$parts['major'];
				$parts['minor'] = 0;
				$parts['patch'] = 0;
				break;
			case 'minor':
				++$parts['minor'];
				$parts['patch'] = 0;
				break;
			case 'patch':
			default:
				++$parts['patch'];
				break;
		}

		return sprintf( '%d.%d.%d', $parts['major'], $parts['minor'], $parts['patch'] );
	}

	/**
	 * Determine if change type should trigger re-acknowledgement.
	 *
	 * @param string $change_type The change type: major, minor, or patch.
	 * @return bool True if re-acknowledgement should be triggered.
	 */
	private function should_trigger_reack( string $change_type ): bool {
		$trigger_level = get_option( 'dpma_reack_trigger_level', 'major' );

		// Define severity order (higher index = more severe)
		$levels = array(
			'patch' => 1,
			'minor' => 2,
			'major' => 3,
		);

		$change_severity  = $levels[ $change_type ] ?? 0;
		$trigger_severity = $levels[ $trigger_level ] ?? 3;

		// Trigger if change severity meets or exceeds the configured trigger level
		return $change_severity >= $trigger_severity;
	}
}
