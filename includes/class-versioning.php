<?php
/**
 * Versioning Manager
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// FREE-L11 — the scheduler and the snapshot writer read this save's input from it.
require_once __DIR__ . '/class-version-intent.php';

/**
 * Class Versioning
 *
 * Handles document version tracking, changelog management, and rollback functionality.
 */
class Versioning {

	/**
	 * Outcome of rollback_to_snapshot(): the snapshot content is live.
	 */
	public const ROLLBACK_APPLIED = 'applied';

	/**
	 * Outcome of rollback_to_snapshot(): the restore is staged for owner approval;
	 * the live document is unchanged until the owner approves it.
	 */
	public const ROLLBACK_HELD = 'held';

	/**
	 * Nonce action shared by the rollback AJAX calls and the classic box's no-JS
	 * submit buttons (read by {@see Versioning::maybe_handle_classic_rollback_post()}).
	 */
	public const NONCE_ACTION = 'dpma_rollback_nonce';

	/**
	 * Documents per page in the daily scheduled-version reconciliation, which
	 * pages to completion (F-S36-03).
	 */
	private const RECONCILE_PAGE_SIZE = 100;

	/**
	 * System-written changelog descriptions (F-S36-06). The code is stored beside
	 * the description so a renderer can translate it for its own viewer; the
	 * description is the site-language fallback exports, PDFs and extensions read.
	 */
	public const SYSTEM_ROLLBACK        = 'rollback';
	public const SYSTEM_RESTORE_REQUEST = 'restore_request';
	public const SYSTEM_NO_DESCRIPTION  = 'no_description';

	/**
	 * Stored form of the note on the snapshot taken before a rollback:
	 * `rollback_backup:<restored version>`, translated by describe_note() when read.
	 */
	private const NOTE_ROLLBACK_BACKUP = 'rollback_backup:';

	/**
	 * Classic Version box, no JavaScript — the form fields its buttons post. The
	 * box sits inside core's post form (`action=editpost`), so the buttons are
	 * named submit buttons answered by one `admin_action_editpost` router rather
	 * than a separate admin-post form.
	 */
	public const FIELD_NONCE             = 'dpma_rollback_nonce';
	public const FIELD_RESTORE           = 'dpma_rollback_restore';
	public const FIELD_RESTORE_CONFIRMED = 'dpma_rollback_restore_confirmed';
	public const FIELD_VIEW              = 'dpma_rollback_view';
	public const FIELD_MODE              = 'dpma_rollback_mode';
	public const FIELD_OPEN              = 'dpma_rollback_open';
	public const FIELD_MODE_NOW          = 'dpma_rollback_mode_now';

	/**
	 * Classic Version box, no JavaScript — the edit-screen query arguments the router
	 * redirects to (display state only: nothing is written because of them).
	 */
	public const ARG_DIFF    = 'dpma_rollback_diff';
	public const ARG_MODE    = 'dpma_diff_mode';
	public const ARG_CONFIRM = 'dpma_rollback_confirm';

	/**
	 * Default for the Version Snapshot Limit setting (dpma_version_snapshot_limit):
	 * the maximum snapshots kept per document, 0 = keep all. Snapshots carry the
	 * content hashes that verify past acknowledgements, so nothing is deleted
	 * unless a site owner deliberately saves a limit. Read by get_snapshot_limit()
	 * and used as the register_setting() default so the two cannot drift.
	 */
	public const DEFAULT_SNAPSHOT_LIMIT = 0;

	/**
	 * F-S36-01 — reasons a ticked "Schedule this update" scheduled nothing,
	 * carried by the `dpma_schedule_held_` notice: the save changed no text,
	 * or the version it replaced could not be recorded.
	 */
	private const SCHEDULE_UNCHANGED    = 'unchanged';
	private const SCHEDULE_NOT_RECORDED = 'not_recorded';

	/**
	 * Singleton instance
	 *
	 * @var Versioning|null
	 */
	private static ?Versioning $instance = null;

	/**
	 * Documents whose save in THIS request scheduled a future version, keyed by
	 * post ID (F21-02). The editor's version save that follows on the same
	 * save_post hands its changelog entry to the schedule instead of recording
	 * it now — see is_scheduling().
	 *
	 * @var array<int, bool>
	 */
	private static array $scheduling = array();

	/**
	 * F-S36-01 — what each document's save in THIS request did to its live
	 * version, keyed by post ID. Written by maybe_store_snapshot() on
	 * pre_post_update and forgotten at the end of that save's save_post
	 * (forget_outgoing_snapshot()), so a schedule can only revert the live row
	 * to the snapshot THIS save filed — never to whichever older snapshot
	 * happens to be newest.
	 *
	 *  - `was_live`  the document was published before this save;
	 *  - `snapshot`  the id of the snapshot this save filed of the outgoing
	 *                version (0 = none: the text did not change, the version
	 *                was not live, or the insert failed);
	 *  - `changed`   this save changed the title, content or excerpt;
	 *  - `successor` the content hash of the row this save writes, so a row
	 *                that moved on before the schedule ran is not matched.
	 *
	 * @var array<int, array{was_live: bool, snapshot: int, changed: bool, successor: string}>
	 */
	private static array $outgoing = array();

	/**
	 * A system-written description in the site's language, for THIS request, keyed
	 * `locale|code|version` (site_language_text()). It holds site-language text
	 * only — never a viewer's — so it is the same for every viewer.
	 *
	 * @var array<string, string>
	 */
	private static array $site_text_memo = array();

	/**
	 * Get singleton instance
	 *
	 * @return Versioning
	 */
	public static function instance(): Versioning {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		// Store content snapshot before save
		add_action( 'pre_post_update', array( $this, 'maybe_store_snapshot' ), 10, 2 );

		// AJAX handler for rollback
		add_action( 'wp_ajax_dpma_rollback_version', array( $this, 'ajax_rollback_version' ) );

		// AJAX handler for snapshot diffs
		add_action( 'wp_ajax_dpma_get_snapshot_diff', array( $this, 'ajax_get_snapshot_diff' ) );

		// WS6-C — scheduled supersession. Priority 9: runs BEFORE the meta save
		// (Meta_Fields::save_meta at 10) so it can pin the live document's
		// stored effective date back into $_POST while the new (future) date
		// travels with the pending version instead.
		add_action( 'save_post', array( $this, 'maybe_schedule_pending_version' ), 9, 2 );
		// F-S36-01 — last on the save: a later save of the same document in the
		// same request must not reuse this save's outgoing snapshot.
		add_action( 'save_post', array( $this, 'forget_outgoing_snapshot' ), PHP_INT_MAX, 1 );
		add_action( 'dpma_apply_scheduled_version', array( $this, 'apply_scheduled_version' ) );
		// F-S39-02 — trashing a document cancels its scheduled version.
		add_action( 'trashed_post', array( $this, 'cancel_schedule_on_trash' ), 10, 1 );
		add_action( 'admin_notices', array( $this, 'maybe_show_schedule_held_notice' ) );
		// F-S5-03 — the outcome of a restore, kept on the server for the edit screen it lands on.
		add_action( 'admin_notices', array( $this, 'maybe_show_rollback_notice' ) );
		// The classic Version box's Restore / View Changes / diff-mode buttons without JavaScript.
		// admin.php fires this before post.php saves anything, so the router can answer and
		// stop without the post save running.
		add_action( 'admin_action_editpost', array( $this, 'maybe_handle_classic_rollback_post' ), 1 );
		// Belt-and-braces reconciliation on the existing daily review check —
		// applies any pending version whose date has passed if the single
		// event was missed (site dormant over the boundary, cron cleared).
		add_action( 'dpma_daily_review_check', array( $this, 'reconcile_pending_versions' ) );
	}

	/**
	 * WS6-C — hold a future-dated update as a pending version.
	 *
	 * When the author ticks "Schedule this update" with a future Effective
	 * From date on a published document, the just-saved content/title/excerpt
	 * are stashed into `dpma_pending_version`, the live row is reverted to the
	 * previous snapshot (the current in-force version stays live and visible),
	 * and a single cron event applies the swap on the effective date. Without
	 * this, a future effective date hides the WHOLE document from non-editors
	 * (G11) — there was previously no way to keep v1.0 live until v1.1's date.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object (already updated in the DB).
	 */
	public function maybe_schedule_pending_version( int $post_id, \WP_Post $post ): void {
		// FREE-L11 — the effective date and "Schedule this update" of this save
		// arrive as its Version Intent (the classic form's adapter verifies the
		// metabox nonce). A save whose intent has no schedule part — cron, a bare
		// REST write, another plugin's metabox request — leaves any schedule as it
		// is (R-03 (1): not rendered is not "unticked").
		$intent = Version_Intent::for_post( $post_id );
		if ( null === $intent || ! $intent->has_schedule() ) {
			return;
		}

		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}

		$document_cpt = Content_Keys::document();
		if ( $post->post_type !== $document_cpt || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// Scheduled supersession is a version-control feature: it holds the new
		// version, keeps the old live, and swaps on a date — meaningless without
		// versioning, so it is gated on the same toggle as the rest of it.
		if ( ! self::versioning_enabled() ) {
			return;
		}

		$schedule_requested = $intent->schedule_requested();
		$new_date           = $intent->effective_from();
		$has_pending        = (bool) get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, true );

		if ( ! $schedule_requested ) {
			// Box unticked: cancel any existing schedule. The content the author
			// just saved is live (normal save semantics resume).
			if ( $has_pending ) {
				delete_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED );
				wp_clear_scheduled_hook( 'dpma_apply_scheduled_version', array( $post_id ) );
			}
			return;
		}

		// OOS-PHP-06 — a schedule sets the document's go-live date, so creating
		// or re-dating one is held to the same per-key rule the Effective From
		// field is (F-S31-03: the classic box, the Governance panel and REST all
		// ask it). A user it refuses sees that field read-only; their save leaves
		// any existing schedule as it is. Unticking (above) still cancels: the
		// box is shown to every editor and its absence means "cancel".
		if ( ! current_user_can( 'edit_post_meta', $post_id, 'dpma_effective_from' ) ) {
			return;
		}

		// Scheduling needs a future date and a published document.
		//
		// F21-06 — and a REAL day. A value such as `x` sorts after today, passed the
		// comparison and threw from the DateTimeImmutable below AFTER the content had
		// been stashed and the live row reverted, stranding the version with no event.
		// Checked before anything is written; the meta save sanitises the same field.
		if ( '' === $new_date || ! $this->is_real_calendar_day( $new_date ) || $new_date <= Clock::today() || 'publish' !== $post->post_status ) {
			return;
		}

		// PHP-B01 — a schedule is a go-live decision. When this user's changes
		// need the owner's approval, scheduling would put unapproved content live
		// on its date (the hold at priority 10 would then see an unchanged row and
		// hold nothing). Refuse it: leave the row for the editor save to hold as
		// usual, pin the live date so the requested future date cannot hide the
		// approved version, and tell the author why nothing was scheduled.
		if ( Meta_Fields::instance()->requires_approval_hold( $post_id ) ) {
			$this->pin_live_effective_from( $post_id );
			set_transient( 'dpma_schedule_held_' . get_current_user_id(), $post_id, 5 * MINUTE_IN_SECONDS );
			return;
		}

		// F-S26-02 — a save that leaves the live row exactly as the schedule left
		// it (its sealed `base_hash`) changed nothing: the box was simply still
		// ticked, perhaps with a new date. Stashing the row would replace the
		// scheduled version with the live one, so only the date moves.
		if ( $has_pending && $this->reschedule_unchanged( $post_id, $new_date ) ) {
			return;
		}

		// F-S36-01 — the version kept live is the one THIS save replaced: the
		// snapshot maybe_store_snapshot() filed on this save's pre_post_update,
		// never simply the newest snapshot (an unchanged save files none, and
		// the newest is then an OLDER version). A document that was not live
		// before this save (a first publish) has nothing older to keep live;
		// normal G11 future-dating applies.
		$outgoing = self::$outgoing[ $post_id ] ?? null;
		if ( null === $outgoing || ! $outgoing['was_live'] ) {
			return;
		}

		$previous = $this->outgoing_snapshot_for_this_save( $post_id, $post );
		if ( null === $previous ) {
			// No new version to hold: the save changed no text, or its outgoing
			// version could not be recorded. Nothing is stashed or reverted (an
			// existing payload is left as it is); the live date is pinned so the
			// requested future date cannot hide the version in force, and the
			// author is told nothing was scheduled.
			$this->pin_live_effective_from( $post_id );
			set_transient(
				'dpma_schedule_held_' . get_current_user_id(),
				array(
					'post_id' => $post_id,
					'reason'  => $outgoing['changed'] ? self::SCHEDULE_NOT_RECORDED : self::SCHEDULE_UNCHANGED,
				),
				5 * MINUTE_IN_SECONDS
			);
			return;
		}
		if ( empty( $previous['content'] ) ) {
			return;
		}

		// F-S26-03 — the live version this schedule leaves in place, as the
		// content hash of the row after the revert below. The go-live refuses to
		// overwrite a live row that no longer matches it (a change that reached
		// the row after scheduling — REST, Quick Edit, an importer, an approval).
		$base_hash = self::compute_content_hash(
			(string) ( get_post_meta( $post_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION ),
			(string) $previous['title'],
			(string) $previous['content'],
			(string) ( $previous['excerpt'] ?? '' )
		);

		// Stash the NEW version (currently in the posts row) as pending. Slashed:
		// update_post_meta() unslashes, which would strip every backslash from
		// the scheduled content (PHP-B05).
		update_post_meta(
			$post_id,
			Privacy_Registry::META_PENDING_VERSION_SCHEDULED,
			wp_slash(
				self::seal_schedule(
					$post_id,
					array(
						'title'           => (string) $post->post_title,
						'content'         => (string) $post->post_content,
						'excerpt'         => (string) $post->post_excerpt,
						'effective_from'  => $new_date,
						'created'         => time(),
						'author'          => get_current_user_id(),
						// F5-08 — record whether the author was permitted unfiltered HTML
						// AT CAPTURE TIME. The scheduled re-apply runs in cron, where
						// nobody is logged in and KSES is therefore active; without this
						// the content the author legitimately saved is silently stripped
						// on its go-live date. Storing the decision here (rather than
						// re-deriving it later) means the re-apply preserves exactly the
						// authorisation the content already had — which is why the
						// payload is sealed (F-S26-01).
						'unfiltered_html' => current_user_can( 'unfiltered_html' ),
						'base_hash'       => $base_hash,
					)
				)
			)
		);

		// Revert the live row to the previous version.
		self::revert_live_row( $post_id, $previous );

		// The future date belongs to the PENDING version, not the live one.
		$this->pin_live_effective_from( $post_id );

		$this->schedule_go_live( $post_id, $new_date );

		self::$scheduling[ $post_id ] = true;
	}

	/**
	 * Put a previous title, content and excerpt back on a document's live row.
	 *
	 * The one write both revert paths share: the scheduling path above and the
	 * editor's approval-hold path (Meta_Fields_Versioning_Trait::revert_row_to()).
	 * A direct row update, NOT wp_update_post(): both callers run inside a
	 * save_post handler, and re-calling the write that fires save_post there is
	 * the re-entrancy class this codebase guards against (the F1 save_post
	 * recursion incident). The post cache is cleared straight after the write,
	 * so nothing stale is left; keep the two together.
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $prev    Version to restore: title, content, excerpt.
	 */
	public static function revert_live_row( int $post_id, array $prev ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Three-column write to one wp_posts row that must not re-fire save_post (core's only API for it is wp_update_post()); clean_post_cache() follows.
		$wpdb->update(
			$wpdb->posts,
			array(
				'post_title'   => (string) ( $prev['title'] ?? '' ),
				'post_content' => (string) ( $prev['content'] ?? '' ),
				'post_excerpt' => (string) ( $prev['excerpt'] ?? '' ),
			),
			array( 'ID' => $post_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
		clean_post_cache( $post_id );
	}

	/**
	 * F-S36-01 — the snapshot of the version this save replaced.
	 *
	 * Only the snapshot maybe_store_snapshot() filed on THIS save's
	 * pre_post_update counts, and only while the row is still what that save
	 * wrote (same version label, title, content and excerpt).
	 *
	 * @param int      $post_id Document ID.
	 * @param \WP_Post $post    The row as saved.
	 * @return array|null The outgoing snapshot, or null when this save filed none.
	 */
	private function outgoing_snapshot_for_this_save( int $post_id, \WP_Post $post ): ?array {
		$outgoing = self::$outgoing[ $post_id ] ?? null;
		if ( null === $outgoing || $outgoing['snapshot'] <= 0 ) {
			return null;
		}

		$saved = self::compute_content_hash(
			(string) ( get_post_meta( $post_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION ),
			(string) $post->post_title,
			(string) $post->post_content,
			(string) $post->post_excerpt
		);
		if ( ! hash_equals( $outgoing['successor'], $saved ) ) {
			return null;
		}

		return $this->get_snapshot( $post_id, $outgoing['snapshot'] );
	}

	/**
	 * F-S36-01 — forget what this save filed, once its save_post has run.
	 *
	 * @param int $post_id Post ID.
	 */
	public function forget_outgoing_snapshot( $post_id ): void {
		unset( self::$outgoing[ (int) $post_id ] );
	}

	/**
	 * F-S26-02 — move an existing schedule to a new date when this save left
	 * the live row as the schedule left it.
	 *
	 * The live row matching the payload's `base_hash` means nothing was edited
	 * since the version was scheduled (the block editor's metabox request, or a
	 * classic save with the box still ticked). The scheduled content, its
	 * authority and its entry are kept; only `effective_from` changes, and the
	 * payload is re-sealed. Only a validly sealed payload is moved: a base the
	 * server did not seal proves nothing about the live row, so such a payload
	 * takes the normal path.
	 *
	 * Not a new scheduling of content: this save's content is the live version,
	 * so the version save that follows treats it like any other save.
	 *
	 * @param int    $post_id  Document ID.
	 * @param string $new_date Validated future `Y-m-d` effective date.
	 * @return bool True when the schedule was moved (the caller stops).
	 */
	private function reschedule_unchanged( int $post_id, string $new_date ): bool {
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, true );
		if ( ! is_array( $pending )
			|| empty( $pending['content'] )
			|| empty( $pending['base_hash'] )
			|| ! self::schedule_is_sealed( $post_id, $pending )
			|| $this->live_row_moved_on( $post_id, $pending ) ) {
			return false;
		}

		$pending['effective_from'] = $new_date;
		// The live row is the schedule's base again, so a conflict recorded by
		// an earlier go-live no longer holds (the go-live re-checks it anyway).
		// Likewise a "not live" hold (F-S39-02): rescheduling needs a published
		// document; and an "unsealed" hold (F-S51-02): the seal proved again above.
		unset( $pending['conflict'], $pending['not_live'], $pending['unsealed'] );
		// update_post_meta() unslashes its value (PHP-B05).
		update_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, wp_slash( self::seal_schedule( $post_id, $pending ) ) );

		// The future date belongs to the scheduled version, not the live one.
		$this->pin_live_effective_from( $post_id );
		$this->schedule_go_live( $post_id, $new_date );

		return true;
	}

	/**
	 * (Re)schedule a document's go-live for local midnight on its date.
	 *
	 * @param int    $post_id  Document ID.
	 * @param string $new_date Validated `Y-m-d` effective date.
	 */
	private function schedule_go_live( int $post_id, string $new_date ): void {
		wp_clear_scheduled_hook( 'dpma_apply_scheduled_version', array( $post_id ) );
		$timestamp = ( new \DateTimeImmutable( $new_date . ' 00:00:00', wp_timezone() ) )->getTimestamp();
		wp_schedule_single_event( $timestamp, 'dpma_apply_scheduled_version', array( $post_id ) );
	}

	/**
	 * Whether a string is a real calendar day written as `Y-m-d`.
	 *
	 * Round-trips through the site timezone so impossible days such as
	 * `2026-02-31` (which DateTimeImmutable would roll over) are refused.
	 *
	 * @param string $day Candidate day.
	 * @return bool
	 */
	private function is_real_calendar_day( string $day ): bool {
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $day, wp_timezone() );

		return false !== $parsed && $parsed->format( 'Y-m-d' ) === $day;
	}

	/**
	 * F21-02 — whether this request's save of $post_id scheduled a future
	 * version (maybe_schedule_pending_version(), save_post priority 9).
	 *
	 * The content just saved is NOT live — it waits for its date — so the
	 * version save that follows (priority 10) must not stamp a version, append
	 * the changelog or fire the approval events now. It attaches its entry to
	 * the schedule (attach_entry_to_schedule()) and the go-live commits it.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public static function is_scheduling( int $post_id ): bool {
		return ! empty( self::$scheduling[ $post_id ] );
	}

	/**
	 * F21-02 — attach the changelog entry of a save that scheduled a version to
	 * its scheduled payload. The version number is NOT stored: it is computed at
	 * go-live, against the version live then.
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $entry   The entry (type, description, author, approved_by).
	 */
	public static function attach_entry_to_schedule( int $post_id, array $entry ): void {
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, true );
		if ( ! is_array( $pending ) || empty( $pending['content'] ) ) {
			return;
		}
		// F-S26-01 — re-seal only a payload the server sealed. Sealing one that
		// carries no valid seal (not written by this class, or altered since)
		// would turn whatever authority it claims into proven authority.
		$was_sealed       = self::schedule_is_sealed( $post_id, $pending );
		$pending['entry'] = array(
			'type'        => in_array( $entry['type'] ?? '', array( 'major', 'minor', 'patch' ), true ) ? (string) $entry['type'] : 'patch',
			'description' => (string) ( $entry['description'] ?? '' ),
			'author'      => (int) ( $entry['author'] ?? 0 ),
			'approved_by' => (int) ( $entry['approved_by'] ?? 0 ),
		);
		// F-S36-06 — the code of a system-written description travels with it. It
		// is display metadata, so it stays outside the seal's material.
		if ( isset( $entry['system'] ) && is_array( $entry['system'] ) ) {
			$pending['entry']['system'] = array_map( 'strval', array_filter( $entry['system'], 'is_scalar' ) );
		}
		// F-03 — so does why no approver is named, and who applied the change: they
		// grant no authority (the seal covers `approved_by`, which stays 0).
		$pending['entry'] += self::no_approver_keys( $entry );
		$pending = $was_sealed ? self::seal_schedule( $post_id, $pending ) : $pending;
		// update_post_meta() unslashes its value: slash it, or every backslash in
		// the scheduled content is lost (PHP-B05).
		update_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, wp_slash( $pending ) );
	}

	/**
	 * F-03 — the "No approver configured" keys of a changelog entry, when it
	 * carries them (Meta_Fields::auto_approval_stamp()): `via` and `applied_by`.
	 *
	 * @param array<string, mixed> $entry Changelog entry.
	 * @return array<string, mixed> The two keys, or none.
	 */
	private static function no_approver_keys( array $entry ): array {
		if ( Meta_Fields::DECISION_VIA_NO_APPROVER !== ( $entry['via'] ?? '' ) ) {
			return array();
		}
		return array(
			'via'        => Meta_Fields::DECISION_VIA_NO_APPROVER,
			'applied_by' => is_numeric( $entry['applied_by'] ?? null ) ? (int) $entry['applied_by'] : 0,
		);
	}

	/**
	 * F-S26-01 (D-01) — seal a scheduled-version payload as the server writes it.
	 *
	 * The payload carries go-live authority the no-user cron worker acts on
	 * (`unfiltered_html`, the entry's approver). The key is
	 * server-managed (Meta_Fields::SERVER_MANAGED_META), and the seal is the
	 * second layer: a keyed hash (wp_hash(), the site's auth salt) over every
	 * field that decides what goes live and on whose authority, bound to the
	 * document. Only this class holds the means to produce it.
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $payload Payload (any existing seal is replaced).
	 * @return array<string, mixed> The payload with its `seal`.
	 */
	private static function seal_schedule( int $post_id, array $payload ): array {
		unset( $payload['seal'] );
		$material = self::schedule_seal_material( $post_id, $payload );
		if ( '' !== $material ) {
			$payload['seal'] = wp_hash( $material, 'auth' );
		}
		return $payload;
	}

	/**
	 * RA-PRIV-S1-01 — re-seal a scheduled payload the personal-data eraser has
	 * anonymised (DECISIONS 2026-10-11: a writer of a sealed field re-seals).
	 *
	 * The eraser clears the people a payload names (`author`, `entry.author`,
	 * `entry.approved_by`). Those fields are sealed, so without
	 * this the go-live would read the anonymised payload as tampered and hold
	 * it, logging seal_mismatch, instead of publishing it on its date.
	 *
	 * Re-seals only when $before carried a valid seal AND $after differs from it
	 * in nothing the seal covers except people cleared to 0. Any other change,
	 * or a payload that was not validly sealed, is returned as given (unsealed),
	 * so the seam cannot turn an unproven payload into proven authority.
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $before  Payload as stored before erasure.
	 * @param array<string, mixed> $after   The anonymised payload.
	 * @return array<string, mixed> $after, re-sealed when the change is an erasure.
	 */
	public static function reseal_after_erasure( int $post_id, array $before, array $after ): array {
		if ( ! self::schedule_is_sealed( $post_id, $before ) ) {
			return $after;
		}

		// Restore each cleared person to its pre-erasure value: if nothing else
		// changed, the restored payload seals to exactly the original material.
		$restored = $after;
		$was = (int) ( $before['author'] ?? 0 );
		$now = (int) ( $after['author'] ?? 0 );
		if ( $now !== $was ) {
			if ( 0 !== $now ) {
				return $after;
			}
			$restored['author'] = $before['author'];
		}
		foreach ( array( 'author', 'approved_by' ) as $field ) {
			if ( is_array( $before['entry'] ?? null ) && is_array( $after['entry'] ?? null ) ) {
				$was = (int) ( $before['entry'][ $field ] ?? 0 );
				$now = (int) ( $after['entry'][ $field ] ?? 0 );
				if ( $now !== $was ) {
					if ( 0 !== $now ) {
						return $after;
					}
					$restored['entry'][ $field ] = $before['entry'][ $field ];
				}
			}
		}

		if ( ! hash_equals( self::schedule_seal_material( $post_id, $before ), self::schedule_seal_material( $post_id, $restored ) ) ) {
			return $after;
		}

		return self::seal_schedule( $post_id, $after );
	}

	/**
	 * F-S26-01 — whether a payload carries a valid seal for $post_id.
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $payload Stored payload.
	 * @return bool
	 */
	private static function schedule_is_sealed( int $post_id, array $payload ): bool {
		if ( ! isset( $payload['seal'] ) || ! is_string( $payload['seal'] ) || '' === $payload['seal'] ) {
			return false;
		}
		$material = self::schedule_seal_material( $post_id, $payload );

		return '' !== $material && hash_equals( wp_hash( $material, 'auth' ), $payload['seal'] );
	}

	/**
	 * F-S26-01 — the canonical string a scheduled payload's seal covers.
	 *
	 * Fixed field order and types, so the same payload always yields the same
	 * string; a field that is absent is sealed as its empty value. Bookkeeping
	 * the server adds later (`created`, the `conflict`, `not_live` and
	 * `unsealed` markers, the seal itself) is not covered. An encoding failure
	 * yields '', which never verifies.
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $payload Payload.
	 * @return string
	 */
	private static function schedule_seal_material( int $post_id, array $payload ): string {
		$entry = null;
		if ( isset( $payload['entry'] ) && is_array( $payload['entry'] ) ) {
			$entry = array(
				'type'        => (string) ( $payload['entry']['type'] ?? '' ),
				'description' => (string) ( $payload['entry']['description'] ?? '' ),
				'author'      => (int) ( $payload['entry']['author'] ?? 0 ),
				'approved_by' => (int) ( $payload['entry']['approved_by'] ?? 0 ),
			);
		}

		$material = wp_json_encode(
			array(
				'scheme'          => 'dpma_pending_version/1',
				'post_id'         => $post_id,
				'title'           => (string) ( $payload['title'] ?? '' ),
				'content'         => (string) ( $payload['content'] ?? '' ),
				'excerpt'         => (string) ( $payload['excerpt'] ?? '' ),
				'effective_from'  => (string) ( $payload['effective_from'] ?? '' ),
				'author'          => (int) ( $payload['author'] ?? 0 ),
				'unfiltered_html' => ! empty( $payload['unfiltered_html'] ),
				'entry'           => $entry,
				'base_hash'       => (string) ( $payload['base_hash'] ?? '' ),
			)
		);

		return is_string( $material ) ? $material : '';
	}

	/**
	 * Keep the live document's effective date through this save.
	 *
	 * Overrides the value the meta save (priority 10, trait-meta-fields-save) is
	 * about to write for dpma_effective_from with the date already stored —
	 * otherwise G11 would hide the whole live document behind a future date that
	 * belongs to a version which is not live. Request-scoped and post-keyed,
	 * rather than mutating $_POST.
	 *
	 * @param int $post_id Document ID.
	 */
	private function pin_live_effective_from( int $post_id ): void {
		$pinned_effective_from = (string) get_post_meta( $post_id, 'dpma_effective_from', true );
		add_filter(
			'dpma_save_effective_from',
			static function ( $value, $filter_post_id ) use ( $post_id, $pinned_effective_from ) {
				return ( (int) $filter_post_id === (int) $post_id ) ? $pinned_effective_from : $value;
			},
			10,
			2
		);
	}

	/**
	 * PHP-B01 — tell the author once why their schedule was not set.
	 */
	public function maybe_show_schedule_held_notice(): void {
		$key  = 'dpma_schedule_held_' . get_current_user_id();
		$held = get_transient( $key );
		if ( ! $held ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html( self::schedule_held_message( self::schedule_held_reason( $held ) ) )
		);
	}

	/**
	 * OOS-PHP-24 — hand the block editor the "nothing was scheduled" notice with
	 * the save response, instead of leaving it for the next admin load.
	 *
	 * Reads and consumes the current user's `dpma_schedule_held_` transient when it
	 * names this document, so the `admin_notices` path (which stays for the classic
	 * screens) does not repeat it. A hold that names another document is left alone
	 * for its own screen. The approval hold stores the bare post ID; the other
	 * reasons store `array( post_id, reason )`.
	 *
	 * @param int $post_id Document the editor just saved.
	 * @return array{reason: string, message: string}|null Null when nothing is held for it.
	 */
	public function take_schedule_held_for_editor( int $post_id ): ?array {
		$key  = 'dpma_schedule_held_' . get_current_user_id();
		$held = get_transient( $key );
		if ( ! $held ) {
			return null;
		}

		$held_post_id = is_array( $held ) ? (int) ( $held['post_id'] ?? 0 ) : (int) $held;
		if ( $held_post_id !== $post_id ) {
			return null;
		}

		delete_transient( $key );
		$reason = self::schedule_held_reason( $held );

		return array(
			'reason'  => '' === $reason ? 'approval' : $reason,
			'message' => self::schedule_held_message( $reason ),
		);
	}

	/**
	 * F-S36-01 — the reason a stored hold carries. A schedule refused because there
	 * was nothing to schedule names it; the approval hold stores the bare post ID.
	 *
	 * @param mixed $held The `dpma_schedule_held_` transient value.
	 * @return string One of the SCHEDULE_* reasons, or '' for the approval hold.
	 */
	private static function schedule_held_reason( $held ): string {
		return is_array( $held ) ? (string) ( $held['reason'] ?? '' ) : '';
	}

	/**
	 * The sentence that tells the author why their schedule was not set.
	 *
	 * @param string $reason A SCHEDULE_* reason, or '' for the approval hold.
	 * @return string Translated, plain text (escape at output).
	 */
	private static function schedule_held_message( string $reason ): string {
		if ( self::SCHEDULE_UNCHANGED === $reason ) {
			return __( 'Nothing was scheduled: this save did not change the document\'s text, so there is no new version to hold for its date. The current version stays live with its effective date.', 'dantian-policy-management' );
		}
		if ( self::SCHEDULE_NOT_RECORDED === $reason ) {
			return __( 'Nothing was scheduled: the version this save replaced could not be recorded, so your change was saved live. The effective date was kept.', 'dantian-policy-management' );
		}
		return __( 'This change needs the document owner\'s approval, so it was not scheduled. It has been sent for approval — once it is approved you can schedule the next version.', 'dantian-policy-management' );
	}

	/**
	 * WS6-C — apply a pending version: promote it into the live post.
	 *
	 * Runs from the single cron event (or daily reconciliation). The
	 * wp_update_post() call fires pre_post_update, so the outgoing content is
	 * snapshotted by the normal versioning path before being replaced; the
	 * meta-save handlers all bail (no nonce in cron context).
	 *
	 * @param int $post_id Document ID.
	 */
	public function apply_scheduled_version( int $post_id ): void {
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, true );
		if ( empty( $pending['content'] ) ) {
			return;
		}
		$pending = (array) $pending;

		// F-S39-02 — a schedule is armed only on a published document, and the
		// go-live must find it still published: promoting into a draft or a
		// trashed row would bump the version, invalidate acknowledgements and
		// fire `dpma_version_approved` for text nobody can read. The payload is
		// held (it goes live once the document is published again — the daily
		// reconcile pages published documents only), recorded once, and logged.
		if ( ! $this->is_live_document( $post_id ) ) {
			if ( empty( $pending['not_live'] ) ) {
				$pending['not_live'] = time();
				// The marker is not sealed: the seal stays valid.
				update_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, wp_slash( $pending ) );
				Event_Log::warning(
					'scheduled_version_not_live',
					array(
						'post_id'        => $post_id,
						'post_status'    => (string) get_post_status( $post_id ),
						'effective_from' => (string) ( $pending['effective_from'] ?? '' ),
					)
				);
			}
			return;
		}
		if ( ! empty( $pending['not_live'] ) ) {
			// Published again: the hold is over, so a later unpublish is recorded anew.
			unset( $pending['not_live'] );
			update_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, wp_slash( $pending ) );
		}

		// F-S51-02 — the payload carries the go-live's authority, so only a payload
		// the server's seal proves goes live. Any other (altered since, not
		// written by this class, or sealed under auth salts rotated since) is held: it stays for the editor to cancel and schedule
		// again (the meta box and the panel tell them), recorded once, and the
		// daily reconcile skips it. Nothing is re-derived from it: its author is
		// as unproven as the rest of it.
		if ( ! self::schedule_is_sealed( $post_id, $pending ) ) {
			if ( empty( $pending['unsealed'] ) ) {
				$reason              = isset( $pending['seal'] ) ? 'seal_mismatch' : 'seal_missing';
				$pending['unsealed'] = time();
				update_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, wp_slash( $pending ) );
				Event_Log::warning(
					'scheduled_version_unsealed',
					array(
						'post_id' => $post_id,
						'reason'  => $reason,
					)
				);
			}
			return;
		}

		// F5-08 — WP-Cron runs as an unauthenticated loopback request, so
		// kses_init() sees current_user_can( 'unfiltered_html' ) === false and
		// installs wp_filter_post_kses on content_save_pre. The stored content
		// is then KSES-filtered on the way back IN, even though it passed
		// through unfiltered when the administrator saved it. iframe embeds,
		// style blocks and some data-* attributes vanish from the live policy
		// document on its go-live date, with no notice to anyone — in a product
		// whose whole job is that the published text is the approved text.
		//
		// The bypass is scoped to this one write and is NOT a blanket grant:
		// it applies only when the capturing author actually held
		// unfiltered_html, which the seal (F-S26-01, D-01) proves the server
		// recorded, as it does the approvers.
		$may_bypass        = ! empty( $pending['unfiltered_html'] );
		$entry_approved_by = is_array( $pending['entry'] ?? null ) ? (int) ( $pending['entry']['approved_by'] ?? 0 ) : 0;

		// F-S26-03 — never overwrite a live change made after scheduling. The
		// payload stays (the meta box tells the editor), the conflict is recorded
		// once, and the daily retry promotes nothing while the live row differs.
		// A payload without a base is held the same way: nothing shows the live
		// row is the one it was scheduled against.
		if ( $this->live_row_moved_on( $post_id, $pending ) ) {
			if ( empty( $pending['conflict'] ) ) {
				$pending['conflict'] = time();
				// The conflict marker is not sealed: the seal stays valid.
				update_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, wp_slash( $pending ) );
				Event_Log::warning(
					'scheduled_version_conflict',
					array(
						'post_id'        => $post_id,
						'effective_from' => (string) ( $pending['effective_from'] ?? '' ),
					)
				);
			}
			return;
		}

		// The scheduled version was approved when it was scheduled — it goes
		// live through the promotion write (PHP-B02 gate, slashing, and KSES
		// restored immediately afterwards even on failure: a cron request runs
		// several callbacks, and leaving KSES off would let an unrelated write
		// escape filtering it should have had).
		$content = array(
			'title'           => (string) $pending['title'],
			'content'         => (string) $pending['content'],
			'excerpt'         => (string) ( $pending['excerpt'] ?? '' ),
			'unfiltered_html' => $may_bypass,
		);
		// The scheduled date becomes the live document's effective date (today
		// or past, so G11 no longer hides it).
		$effective_from = (string) $pending['effective_from'];

		if ( ! empty( $pending['entry'] ) && is_array( $pending['entry'] ) ) {
			// F21-02 — the save that scheduled this version attached its entry:
			// commit it now that the content goes live (promote, then stamp, then
			// re-acknowledgement and `dpma_version_approved`).
			$entry    = $pending['entry'];
			$promoted = Meta_Fields::instance()->commit_version(
				$post_id,
				array(
					'type'        => (string) ( $entry['type'] ?? 'patch' ),
					'date'        => Clock::today(),
					'description' => (string) ( $entry['description'] ?? '' ),
					'author'      => (int) ( $entry['author'] ?? 0 ),
					'approved_by' => $entry_approved_by,
				) + ( is_array( $entry['system'] ?? null ) ? array( 'system' => $entry['system'] ) : array() )
					+ ( 0 === $entry_approved_by ? self::no_approver_keys( $entry ) : array() ),
				array(
					'content'     => $content,
					'approved_by' => $entry_approved_by,
					'meta'        => array( 'dpma_effective_from' => $effective_from ),
				)
			);
		} else {
			// No entry: a content-only go-live (a schedule saved without a changelog),
			// so no approver to attribute the snapshot to.
			$promoted = Meta_Fields::promote_content( $post_id, $content, 0 );
			if ( $promoted ) {
				update_post_meta( $post_id, 'dpma_effective_from', $effective_from );
			}
		}

		// F25-04 — a payload that did not go live is kept: the daily
		// reconcile_pending_versions() retries it.
		if ( ! $promoted ) {
			return;
		}

		delete_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED );
		wp_clear_scheduled_hook( 'dpma_apply_scheduled_version', array( $post_id ) );
	}

	/**
	 * F-S39-02 — whether $post_id is a published document, the only row a
	 * scheduled version may go live into.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function is_live_document( int $post_id ): bool {
		$post = get_post( $post_id );

		return $post instanceof \WP_Post
			&& Content_Keys::document() === $post->post_type
			&& 'publish' === $post->post_status;
	}

	/**
	 * F-S39-02 — trashing a document withdraws it, so its scheduled version is
	 * cancelled: the payload and its single go-live event are dropped. Hooked on
	 * `trashed_post`. An unpublish (publish → draft) is NOT a cancel: the
	 * schedule is held and goes live only once the document is published again.
	 *
	 * @param int $post_id Post ID.
	 */
	public function cancel_schedule_on_trash( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0 || Content_Keys::document() !== get_post_type( $post_id ) ) {
			return;
		}

		delete_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_SCHEDULED );
		wp_clear_scheduled_hook( 'dpma_apply_scheduled_version', array( $post_id ) );
	}

	/**
	 * F-S26-03 — whether the live row differs from the version a schedule was
	 * made against (its `base_hash`). True for a payload without a base: the
	 * writer always records one, so its absence proves nothing is safe (F-S51-02).
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $pending Scheduled payload.
	 * @return bool
	 */
	private function live_row_moved_on( int $post_id, array $pending ): bool {
		$base = isset( $pending['base_hash'] ) && is_string( $pending['base_hash'] ) ? $pending['base_hash'] : '';
		if ( '' === $base ) {
			return true;
		}
		$live = get_post( $post_id );
		if ( ! $live instanceof \WP_Post ) {
			return true;
		}
		$live_hash = self::compute_content_hash(
			(string) ( get_post_meta( $post_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION ),
			(string) $live->post_title,
			(string) $live->post_content,
			(string) $live->post_excerpt
		);

		return ! hash_equals( $base, $live_hash );
	}

	/**
	 * WS6-C — daily reconciliation: apply any pending version whose date has
	 * passed (covers a missed single event). Hooked on dpma_daily_review_check.
	 *
	 * F-S36-03 — pages through EVERY pending document with an ID keyset cursor.
	 * A fixed first page of 100 let future-dated and conflicted payloads hold
	 * every slot, so a past-due schedule behind them was never reached and
	 * silently never went live. A payload carrying a `conflict` marker is not
	 * re-applied (the editor is told in the meta box); the run counts them and
	 * logs one `scheduled_versions_conflicted` warning so a stuck conflict is
	 * visible. F-S51-02 — a payload carrying an `unsealed` marker is treated the
	 * same way, with one `scheduled_versions_unsealed` warning.
	 */
	public function reconcile_pending_versions(): void {
		$today      = Clock::today();
		$after_id   = 0;
		$conflicted = 0;
		$unsealed   = 0;
		$more       = true;

		while ( $more ) {
			$ids = $this->pending_version_page( $after_id );
			if ( array() === $ids ) {
				break;
			}
			// A short page is the last one.
			$more = count( $ids ) >= self::RECONCILE_PAGE_SIZE;

			// A 'fields' => 'ids' query never primes post meta; load it for the
			// page in one query before the per-document reads below.
			update_meta_cache( 'post', $ids );

			foreach ( $ids as $pid ) {
				$after_id = max( $after_id, $pid );
				$pending  = get_post_meta( $pid, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, true );
				if ( ! is_array( $pending ) ) {
					continue;
				}
				if ( ! empty( $pending['unsealed'] ) ) {
					++$unsealed;
					continue;
				}
				if ( ! empty( $pending['conflict'] ) ) {
					++$conflicted;
					continue;
				}
				if ( ! empty( $pending['effective_from'] ) && $pending['effective_from'] <= $today ) {
					$this->apply_scheduled_version( $pid );
				}
			}
		}

		if ( $conflicted > 0 ) {
			Event_Log::warning( 'scheduled_versions_conflicted', array( 'count' => $conflicted ) );
		}
		if ( $unsealed > 0 ) {
			Event_Log::warning( 'scheduled_versions_unsealed', array( 'count' => $unsealed ) );
		}
	}

	/**
	 * One page of documents holding a scheduled payload, in ID order, starting
	 * strictly after $after_id (keyset paging: applying a payload deletes its
	 * meta, which would shift an OFFSET window and skip the next document).
	 *
	 * @param int $after_id Last document ID already seen (0 for the first page).
	 * @return int[] Up to RECONCILE_PAGE_SIZE document IDs, ascending.
	 */
	protected function pending_version_page( int $after_id ): array {
		$cursor = static function ( $where ) use ( $after_id ): string {
			global $wpdb;

			return (string) $where . $wpdb->prepare( ' AND %i.ID > %d', $wpdb->posts, $after_id );
		};

		add_filter( 'posts_where', $cursor );
		try {
			$query = new \WP_Query(
				array(
					'post_type'             => Content_Keys::document(),
					'dpma_apply_visibility' => false, // System query: reconciliation covers every document.
					'post_status'           => 'publish',
					'posts_per_page'        => self::RECONCILE_PAGE_SIZE,
					'orderby'               => 'ID',
					'order'                 => 'ASC',
					'fields'                => 'ids',
					'no_found_rows'         => true,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded daily cron pass over an indexed plugin meta key.
					'meta_query'            => array(
						array(
							'key'     => Privacy_Registry::META_PENDING_VERSION_SCHEDULED,
							'compare' => 'EXISTS',
						),
					),
				)
			);
		} finally {
			remove_filter( 'posts_where', $cursor );
		}

		return array_map( 'intval', (array) $query->posts );
	}

	/**
	 * Maybe store a content snapshot before updating
	 *
	 * @param int   $post_id Post ID.
	 * @param array $data    Post data about to be saved.
	 */
	public function maybe_store_snapshot( int $post_id, array $data ): void {
		$document_cpt = Content_Keys::document();
		$post         = get_post( $post_id );

		// F-S36-01 — a new save of this document: whatever an earlier save in
		// this request filed is not this save's outgoing version.
		unset( self::$outgoing[ $post_id ] );

		if ( ! $post || $post->post_type !== $document_cpt ) {
			return;
		}

		$current_version = (string) ( get_post_meta( $post_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION );
		$new_title       = (string) ( $data['post_title'] ?? $post->post_title );
		$new_content     = (string) ( $data['post_content'] ?? $post->post_content );
		$new_excerpt     = (string) ( $data['post_excerpt'] ?? $post->post_excerpt );
		$changed         = ! ( (string) $post->post_title === $new_title
			&& (string) $post->post_content === $new_content
			&& (string) $post->post_excerpt === $new_excerpt );

		// F-S36-01 — what this save does to the live version, for a schedule
		// on its save_post (maybe_schedule_pending_version()). `snapshot` is set
		// below only once the outgoing version is actually filed.
		self::$outgoing[ $post_id ] = array(
			'was_live'  => 'publish' === $post->post_status,
			'snapshot'  => 0,
			'changed'   => $changed,
			'successor' => self::compute_content_hash( $current_version, $new_title, $new_content, $new_excerpt ),
		);

		// Only store if the version changed. F-S26-02 — a version is its title,
		// content AND excerpt (what compute_content_hash() covers and what a
		// scheduled save reverts), so a change to any of them files the outgoing
		// version. A schedule reverts to the snapshot filed HERE, by this save
		// (F-S36-01): the block editor's schedule rides the same REST request as
		// its content (FREE-L11), so the snapshot and the schedule meet in one
		// save.
		if ( ! $changed ) {
			return;
		}

		// Check if a new changelog entry is being added (indicates intentional
		// version change). This runs on pre_post_update, fired from inside
		// wp_update_post(); the entry comes from this save's Version Intent
		// (FREE-L11), whose classic adapter verifies the metabox nonce itself.
		$intent          = Version_Intent::for_post( $post_id );
		$new_description = null !== $intent ? $intent->description() : '';

		// Also check if this is a published post being updated (not a draft being
		// created). F-S36-07 — the OLD status decides: readers had this text
		// while the row was published, whatever status the save moves it to. An
		// edit that also unpublishes the document still files what was live (a
		// status-only change returned above, as nothing changed).
		$is_update = ( 'publish' === $post->post_status );

		// Create snapshot if:
		// 1. A changelog entry is being added (explicit version change), OR
		// 2. This is an update to published content (implicit version change)
		if ( empty( $new_description ) && ! $is_update ) {
			return;
		}

		$snapshot_id = self::insert_snapshot(
			$post_id,
			$current_version,
			$post,
			(int) ( Meta_Fields::promoting_approver( $post_id ) ?: get_current_user_id() ),
			''
		);
		// F-S36-01 — a failed insert files nothing, so a schedule on this save
		// has no outgoing version to keep live and schedules nothing.
		if ( $snapshot_id > 0 ) {
			self::$outgoing[ $post_id ]['snapshot'] = $snapshot_id;
		}
		Event_Log::info(
			'snapshot_written_to_table',
			array(
				'post_id' => $post_id,
				'version' => $current_version,
			)
		);
		$this->trim_snapshot_table( $post_id );
	}

	/**
	 * File one snapshot row: the post's text as it stands, under `$version`.
	 *
	 * The one insert both the save-time snapshot and the pre-rollback backup
	 * use. Each caller keeps its own answer to a failure.
	 *
	 * @param int      $post_id Document ID.
	 * @param string   $version Version label the text is filed under.
	 * @param \WP_Post $post    The post whose text is filed.
	 * @param int      $author  User credited with the row.
	 * @param string   $note    Row note ('' for an ordinary snapshot).
	 * @return int The new row ID, or 0 when the insert failed.
	 */
	private static function insert_snapshot( int $post_id, string $version, \WP_Post $post, int $author, string $note ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert into the plugin-owned dpma_version_snapshots table via $wpdb->insert() (values bound by its formats); no core API writes a custom table, and a write has nothing to cache.
		$inserted = $wpdb->insert(
			$wpdb->prefix . 'dpma_version_snapshots',
			array(
				'post_id'      => $post_id,
				'version'      => $version,
				'title'        => $post->post_title,
				'content'      => $post->post_content,
				'excerpt'      => $post->post_excerpt,
				'content_hash' => self::compute_content_hash(
					$version,
					$post->post_title,
					$post->post_content,
					$post->post_excerpt
				),
				'author'       => $author,
				'note'         => $note,
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		return false === $inserted ? 0 : max( 0, (int) $wpdb->insert_id );
	}

	/**
	 * Compute a deterministic SHA-256 content hash for a version snapshot.
	 *
	 * The hash is computed over a canonicalised string built from the snapshot's
	 * version, title, content, and excerpt. Used as tamper-evidence in
	 * acknowledgement records and attestation exports (G1/G2 in ROADMAP).
	 *
	 * Canonicalisation:
	 *  - Trim each component
	 *  - Normalise CRLF to LF in content/excerpt
	 *  - Join with NUL bytes (cannot collide with normal text)
	 *
	 * @param string $version Version string (e.g. "1.4").
	 * @param string $title   Post title at snapshot time.
	 * @param string $content Post content at snapshot time.
	 * @param string $excerpt Post excerpt at snapshot time.
	 * @return string 64-char lowercase hex SHA-256.
	 */
	public static function compute_content_hash( string $version, string $title, string $content, string $excerpt ): string {
		$canonical = implode(
			"\0",
			array(
				'v=' . trim( $version ),
				't=' . trim( $title ),
				'c=' . str_replace( "\r\n", "\n", trim( $content ) ),
				'e=' . str_replace( "\r\n", "\n", trim( $excerpt ) ),
			)
		);

		return hash( 'sha256', $canonical );
	}

	/**
	 * F-S36-04 — whether a snapshot row is exactly what the plugin stored.
	 *
	 * True only when the row's stored `content_hash` matches the hash of its
	 * own version, title, content and excerpt. A legacy row with no hash, or a
	 * row altered since it was written, is not intact. The hash is unkeyed, so
	 * this proves the row was not changed by anything short of a database
	 * writer — which already owns the site.
	 *
	 * @param array<string, mixed> $snapshot A snapshot (get_snapshot() shape).
	 * @return bool
	 */
	public static function snapshot_is_intact( array $snapshot ): bool {
		$stored = (string) ( $snapshot['content_hash'] ?? '' );
		if ( '' === $stored ) {
			return false;
		}

		return hash_equals(
			$stored,
			self::compute_content_hash(
				(string) ( $snapshot['version'] ?? '' ),
				(string) ( $snapshot['title'] ?? '' ),
				(string) ( $snapshot['content'] ?? '' ),
				(string) ( $snapshot['excerpt'] ?? '' )
			)
		);
	}

	/**
	 * Get snapshot metadata for the rollback table, newest first.
	 *
	 * The versioning meta box lists id, version, date, author and content hash and
	 * fetches the content of ONE snapshot by id ({@see get_snapshot()}) when a diff
	 * or restore is asked for, so the list carries no document bodies.
	 *
	 * Each row carries its table `id`. Callers that need to act on ONE snapshot
	 * (restore, diff) must address it by that id, never by its position in this
	 * list: the list shifts whenever a save adds a row, and a position chosen when
	 * the page loaded then names a different version (F21-03).
	 *
	 * @param int $post_id Post ID.
	 * @param int $limit   Most rows to return (the meta box shows 50).
	 * @return array<int,array<string,mixed>> Snapshot rows (`id`, `version`, `content_hash`, `author`, `date`, `note`).
	 */
	public function get_snapshot_summaries( int $post_id, int $limit = 50 ): array {
		if ( $post_id <= 0 || $limit <= 0 ) {
			return array();
		}

		global $wpdb;
		$table = $wpdb->prefix . 'dpma_version_snapshots';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $table bound via the %i identifier placeholder; direct query on a plugin-owned custom table (no Core API).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// `id DESC` breaks ties between snapshots written in the same second.
				'SELECT id, version, content_hash, author, created_at, note FROM %i WHERE post_id = %d ORDER BY created_at DESC, id DESC LIMIT %d',
				$table,
				$post_id,
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( ! is_array( $rows ) ) {
			return array();
		}
		return array_map( array( self::class, 'shape_snapshot_summary_row' ), $rows );
	}

	/**
	 * Get the newest snapshot of a document.
	 *
	 * A point lookup: callers that only need the most recent snapshot (the
	 * previously-approved version) read one row, not the list. Newest first by
	 * `created_at`, with `id DESC` as the tie-breaker for same-second snapshots.
	 *
	 * @param int $post_id Post ID.
	 * @return array|null The newest snapshot (same shape as get_snapshot() rows), or null when there is none.
	 */
	public function get_latest_snapshot( int $post_id ): ?array {
		if ( $post_id <= 0 ) {
			return null;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'dpma_version_snapshots';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $table bound via the %i identifier placeholder; direct query on a plugin-owned custom table (no Core API).
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE post_id = %d ORDER BY created_at DESC, id DESC LIMIT 1',
				$table,
				$post_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? self::shape_snapshot_row( $row ) : null;
	}

	/**
	 * Get one snapshot of a document by its table id.
	 *
	 * The post id is part of the lookup, so an id belonging to another document
	 * is "not found" rather than a way to restore or read that document's content.
	 *
	 * @param int $post_id     Post ID.
	 * @param int $snapshot_id Snapshot row id (`id` from get_snapshot_summaries()).
	 * @return array|null The snapshot, or null when there is no such snapshot of this post.
	 */
	public function get_snapshot( int $post_id, int $snapshot_id ): ?array {
		if ( $post_id <= 0 || $snapshot_id <= 0 ) {
			return null;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'dpma_version_snapshots';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $table bound via the %i identifier placeholder; direct query on a plugin-owned custom table (no Core API).
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE id = %d AND post_id = %d',
				$table,
				$snapshot_id,
				$post_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return is_array( $row ) ? self::shape_snapshot_row( $row ) : null;
	}

	/**
	 * Map a snapshot table row to the shape callers read.
	 *
	 * @param array $row Table row.
	 * @return array
	 */
	private static function shape_snapshot_row( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'version'      => $row['version'],
			'title'        => $row['title'],
			'content'      => $row['content'],
			'excerpt'      => $row['excerpt'],
			'content_hash' => $row['content_hash'],
			'author'       => (int) $row['author'],
			'date'         => $row['created_at'],
			'note'         => self::describe_note( (string) ( $row['note'] ?? '' ) ),
		);
	}

	/**
	 * Map a snapshot metadata row (no body columns) to the shape callers read,
	 * without `title`, `content` and `excerpt`.
	 *
	 * @param array $row Table row from get_snapshot_summaries().
	 * @return array
	 */
	private static function shape_snapshot_summary_row( array $row ): array {
		return array(
			'id'           => (int) $row['id'],
			'version'      => $row['version'],
			'content_hash' => $row['content_hash'],
			'author'       => (int) $row['author'],
			'date'         => $row['created_at'],
			'note'         => self::describe_note( (string) ( $row['note'] ?? '' ) ),
		);
	}

	/**
	 * F-S36-06 — a snapshot note as text, in the viewer's language.
	 *
	 * Notes the plugin writes are stored as codes (`rollback_backup:<version>`),
	 * not as the acting user's translation. A note that is not a known code (one
	 * stored before codes, or any other text) is returned as it was stored.
	 *
	 * @param string $stored The stored note.
	 * @return string
	 */
	public static function describe_note( string $stored ): string {
		if ( 0 === strpos( $stored, self::NOTE_ROLLBACK_BACKUP ) ) {
			$version = substr( $stored, strlen( self::NOTE_ROLLBACK_BACKUP ) );
			if ( '' !== $version ) {
				/* translators: %s: version number being rolled back to */
				return sprintf( __( 'Auto-saved before rollback to v%s', 'dantian-policy-management' ), $version );
			}
		}

		return $stored;
	}

	/**
	 * F-S36-06 — a system-written changelog description, in the current locale.
	 *
	 * For a renderer that translates the stored code for its own viewer. Returns
	 * an empty string for a code this class does not write.
	 *
	 * @param string $code    One of the SYSTEM_* codes.
	 * @param string $version The version the entry names (rollback, restore_request).
	 * @return string
	 */
	public static function system_text( string $code, string $version = '' ): string {
		switch ( $code ) {
			case self::SYSTEM_ROLLBACK:
				/* translators: %s: version number being restored */
				return sprintf( __( 'Rolled back to version %s', 'dantian-policy-management' ), $version );
			case self::SYSTEM_RESTORE_REQUEST:
				/* translators: %s: version number being restored */
				return sprintf( __( 'Restore version %s', 'dantian-policy-management' ), $version );
			case self::SYSTEM_NO_DESCRIPTION:
				return __( 'Content updated (no changelog entry provided).', 'dantian-policy-management' );
		}

		return '';
	}

	/**
	 * F-S39-07 — a changelog entry's description as a screen shows it to its viewer.
	 *
	 * A system-written entry (system_entry()) stores its description in the site's
	 * language with its code; a screen prints it in the viewer's language. The code
	 * answers only while the stored description is still the text the system wrote
	 * for it (in the site's language): an entry whose description a person has since
	 * edited prints what they wrote. Exports and PDFs print the stored text, not this.
	 *
	 * @param array<string, mixed> $entry A changelog entry.
	 * @return string Plain text (escape at output).
	 */
	public static function entry_description( array $entry ): string {
		$stored = (string) ( $entry['description'] ?? '' );
		$system = isset( $entry['system'] ) && is_array( $entry['system'] ) ? $entry['system'] : array();
		$code   = isset( $system['code'] ) && is_string( $system['code'] ) ? $system['code'] : '';
		if ( '' === $code ) {
			return $stored;
		}

		$version = isset( $system['version'] ) && is_scalar( $system['version'] ) ? (string) $system['version'] : '';
		$viewer  = self::system_text( $code, $version );
		if ( '' === $viewer || $viewer === $stored ) {
			return $stored;
		}

		return self::system_entry( $code, $version )['description'] === $stored ? $viewer : $stored;
	}

	/**
	 * F-S36-06 — the changelog fields for a system-written entry.
	 *
	 * `description` is stored in the SITE's language, not the acting user's: it
	 * is the text exports, PDFs and extensions print, and a changelog that mixes
	 * the languages of whoever happened to click is unreadable. `system` carries
	 * the code (and version) so a screen can translate it for its own viewer.
	 *
	 * @param string $code    One of the SYSTEM_* codes.
	 * @param string $version The version the entry names (rollback, restore_request).
	 * @return array{description: string, system: array<string, string>}
	 */
	public static function system_entry( string $code, string $version = '' ): array {
		$description = self::site_language_text( $code, $version );

		$system = array( 'code' => $code );
		if ( '' !== $version ) {
			$system['version'] = $version;
		}

		return array(
			'description' => $description,
			'system'      => $system,
		);
	}

	/**
	 * A system-written description in the SITE's language, remembered per request.
	 *
	 * The text depends only on the site locale, the code and the version, so a
	 * changelog that prints many entries of one code switches locale once, not
	 * twice per row (entry_description() asks for it on every system-written row).
	 * Keyed on the locale too, so a mid-request locale change gets its own text.
	 *
	 * @param string $code    One of the SYSTEM_* codes.
	 * @param string $version The version the entry names.
	 * @return string
	 */
	private static function site_language_text( string $code, string $version ): string {
		$site_locale = get_locale();
		$key         = $site_locale . '|' . $code . '|' . $version;
		if ( isset( self::$site_text_memo[ $key ] ) ) {
			return self::$site_text_memo[ $key ];
		}

		$switched = switch_to_locale( $site_locale );
		try {
			$description = self::system_text( $code, $version );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}

		self::$site_text_memo[ $key ] = $description;

		return $description;
	}

	/**
	 * F-S39-08 — whether version history is on (`dpma_enable_versioning`, default
	 * on). The one reader every versioning handler in this class asks.
	 *
	 * @return bool
	 */
	private static function versioning_enabled(): bool {
		return (bool) get_option( 'dpma_enable_versioning', true );
	}

	/**
	 * F-S39-08 — the neutral answer a versioning handler gives while it is off.
	 *
	 * @return string Translated, plain text.
	 */
	private static function versioning_off_message(): string {
		return __( 'Version history is turned off.', 'dantian-policy-management' );
	}

	/**
	 * Get the snapshot limit from settings.
	 *
	 * @return int 0 means keep every snapshot (the default).
	 */
	private function get_snapshot_limit(): int {
		return absint( get_option( 'dpma_version_snapshot_limit', self::DEFAULT_SNAPSHOT_LIMIT ) );
	}

	/**
	 * Trim the snapshot table to the configured retention limit for a document.
	 * Keeps the newest $limit rows; deletes the rest.
	 *
	 * @param int $post_id Post ID.
	 */
	private function trim_snapshot_table( int $post_id ): void {
		$limit = $this->get_snapshot_limit();
		if ( $limit <= 0 ) {
			return; // 0 = keep all (default).
		}
		global $wpdb;
		$table = $wpdb->prefix . 'dpma_version_snapshots';
		// Double-subquery required: MySQL disallows deleting from a table
		// referenced in the WHERE subquery without the extra nesting.
		// F-S39-03 — `id DESC` breaks ties between snapshots written in the same
		// second (as every reader orders them), so the newest row is the one kept.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- trimming plugin-owned table; no Core API.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i
				 WHERE post_id = %d
				   AND id NOT IN (
				       SELECT id FROM (
				           SELECT id FROM %i WHERE post_id = %d ORDER BY created_at DESC, id DESC LIMIT %d
				       ) AS keep_rows
				   )',
				$table,
				$post_id,
				$table,
				$post_id,
				$limit
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Rollback to a specific snapshot.
	 *
	 * With the version-approval workflow on, a restore by a user who cannot
	 * approve it is a content change like any other: the snapshot is staged as a
	 * pending version for the owner and the live document is left untouched
	 * (R101-17). On approval, apply_pending_version() promotes it and the
	 * outgoing content is snapshotted by the normal pre_post_update path.
	 *
	 * @param int $post_id     Post ID.
	 * @param int $snapshot_id Snapshot row id (`id` from get_snapshot_summaries()) to restore.
	 * @return string|\WP_Error self::ROLLBACK_APPLIED when restored live,
	 *                          self::ROLLBACK_HELD when held for owner approval,
	 *                          or a WP_Error.
	 */
	public function rollback_to_snapshot( int $post_id, int $snapshot_id ) {
		$snapshot = $this->get_snapshot( $post_id, $snapshot_id );

		if ( null === $snapshot ) {
			return new \WP_Error( 'invalid_snapshot', __( 'Snapshot not found.', 'dantian-policy-management' ) );
		}

		// F-S36-04 — a restore re-applies text that was already live: it was
		// written to the posts row through core's save filters under its own
		// writer's authority, and copied here verbatim. A row whose stored hash
		// still matches it is that text, so it is restored as it was — not
		// re-filtered as if the restoring user had just written it. A row that
		// does not match (legacy, unhashed, altered) proves nothing and is
		// judged by the restoring user's own right, as any new content is.
		$intact = self::snapshot_is_intact( $snapshot );
		if ( ! $intact && ! current_user_can( 'unfiltered_html' ) ) {
			Event_Log::warning(
				'rollback_restored_filtered',
				array(
					'post_id'     => $post_id,
					'snapshot_id' => $snapshot_id,
					'version'     => (string) $snapshot['version'],
				)
			);
		}

		$meta_fields = Meta_Fields::instance();
		if ( $meta_fields->requires_approval_hold( $post_id ) ) {
			if ( ! $meta_fields->stage_snapshot_restore_for_approval(
				$post_id,
				array(
					'version'     => (string) $snapshot['version'],
					'type'        => 'rollback',
					'date'        => Clock::today(),
					'author'      => get_current_user_id(),
					'approved_by' => 0,
				) + self::system_entry( self::SYSTEM_RESTORE_REQUEST, (string) $snapshot['version'] ),
				$snapshot
			) ) {
				// PHP-B04 — one pending change at a time.
				return new \WP_Error( 'dpma_pending_change_exists', __( 'Another change to this document is already awaiting approval. It must be approved or rejected before a version can be restored.', 'dantian-policy-management' ) );
			}

			return self::ROLLBACK_HELD;
		}

		// Store current state as a new snapshot before rollback
		$post            = get_post( $post_id );
		$current_version = get_post_meta( $post_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION;

		$backup_id = $post instanceof \WP_Post ? self::insert_snapshot(
			$post_id,
			(string) $current_version,
			$post,
			get_current_user_id(),
			self::NOTE_ROLLBACK_BACKUP . (string) $snapshot['version']
		) : 0;
		if ( $backup_id <= 0 ) {
			// F-S36-05 — the outgoing text is about to be overwritten; without
			// its snapshot a restore would lose it, so refuse.
			return new \WP_Error( 'dpma_rollback_failed', __( 'The version could not be restored. Nothing was changed — please try again.', 'dantian-policy-management' ) );
		}

		// S2-2 — a restore is a promotion: it is committed through the one
		// version writer (promotion write, changelog, version, re-acknowledgement
		// decision, `dpma_version_approved`). The restored version keeps its own
		// label. The pre_post_update snapshot is suspended for the write: the
		// outgoing content was just stored above, with its rollback note.
		remove_action( 'pre_post_update', array( $this, 'maybe_store_snapshot' ), 10 );
		try {
			$committed = $meta_fields->commit_version(
				$post_id,
				array(
					'version'     => (string) $snapshot['version'],
					'type'        => 'rollback',
					'date'        => Clock::today(),
					'author'      => get_current_user_id(),
				) + $meta_fields->auto_approval_stamp( $post_id ) + self::system_entry( self::SYSTEM_ROLLBACK, (string) $snapshot['version'] ),
				array(
					'content' => array(
						'title'           => (string) $snapshot['title'],
						'content'         => (string) $snapshot['content'],
						'excerpt'         => (string) ( $snapshot['excerpt'] ?? '' ),
						// F-S36-04 — verbatim only for a row proven to be what
						// the plugin stored; otherwise the restoring user's own
						// KSES state applies, as for any save.
						'unfiltered_html' => $intact,
					),
				)
			);
		} finally {
			add_action( 'pre_post_update', array( $this, 'maybe_store_snapshot' ), 10, 2 );
		}

		if ( ! $committed ) {
			// F-S36-05 — "Nothing was changed" must be true: take back the
			// snapshot inserted above (the live text it holds is unchanged).
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Compensating delete of the row inserted above, in the plugin-owned snapshot table; no Core API.
			$wpdb->delete( $wpdb->prefix . 'dpma_version_snapshots', array( 'id' => $backup_id ), array( '%d' ) );

			return new \WP_Error( 'dpma_rollback_failed', __( 'The version could not be restored. Nothing was changed — please try again.', 'dantian-policy-management' ) );
		}

		// Retention is trimmed only now: the trim deletes older evidence, which
		// is justified only by a restore that actually happened.
		$this->trim_snapshot_table( $post_id );

		// Log the rollback
		do_action( 'dpma_version_rollback', $post_id, $snapshot['version'], get_current_user_id() );

		return self::ROLLBACK_APPLIED;
	}

	/**
	 * AJAX handler for snapshot diff
	 */
	public function ajax_get_snapshot_diff(): void {
		if ( ! check_ajax_referer( 'dpma_rollback_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'dantian-policy-management' ) ), 403 );
		}
		// F-S39-08 — the toggle that hides the Version box also closes its handlers.
		if ( ! self::versioning_enabled() ) {
			wp_send_json_error( array( 'message' => self::versioning_off_message() ), 403 );
		}

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		// A snapshot is addressed by its table id.
		$snapshot_id = isset( $_POST['snapshot_id'] ) ? absint( wp_unslash( $_POST['snapshot_id'] ) ) : 0;
		$mode        = ( isset( $_POST['diff_mode'] ) && 'inline' === sanitize_key( wp_unslash( $_POST['diff_mode'] ) ) ) ? 'inline' : 'side-by-side';

		if ( ! $post_id || $snapshot_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		$snapshot = $this->get_snapshot( $post_id, $snapshot_id );
		if ( null === $snapshot ) {
			wp_send_json_error( array( 'message' => __( 'Snapshot not found.', 'dantian-policy-management' ) ) );
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			wp_send_json_error( array( 'message' => __( 'Document not found.', 'dantian-policy-management' ) ) );
		}

		$diff = $this->build_snapshot_diff( $snapshot, $post, $mode );

		wp_send_json_success(
			array(
				'html' => $diff,
				'mode' => $mode,
			)
		);
	}

	/**
	 * Build a diff between a snapshot and the current document.
	 *
	 * @param array    $snapshot Snapshot data.
	 * @param \WP_Post $post     Current post.
	 * @param string   $mode     Diff display mode: 'side-by-side' or 'inline'.
	 * @return string
	 */
	private function build_snapshot_diff( array $snapshot, \WP_Post $post, string $mode = 'side-by-side' ): string {
		if ( 'inline' === $mode ) {
			return $this->build_inline_diff( $snapshot, $post );
		}

		$sections = array();

		$title_diff   = wp_text_diff( $snapshot['title'] ?? '', $post->post_title, array( 'title' => __( 'Title changes', 'dantian-policy-management' ) ) );
		$content_diff = wp_text_diff( $this->diff_text( (string) ( $snapshot['content'] ?? '' ) ), $this->diff_text( $post->post_content ), array( 'title' => __( 'Content changes', 'dantian-policy-management' ) ) );
		$excerpt_diff = wp_text_diff( $snapshot['excerpt'] ?? '', $post->post_excerpt, array( 'title' => __( 'Excerpt changes', 'dantian-policy-management' ) ) );

		if ( $title_diff ) {
			$sections[] = $title_diff;
		}

		if ( $content_diff ) {
			$sections[] = $content_diff;
		} elseif ( ( $snapshot['content'] ?? '' ) !== $post->post_content ) {
			// Only block delimiters differ (an attribute, a reordered class): nothing in the wording.
			$sections[] = '<h3>' . esc_html__( 'Content changes', 'dantian-policy-management' ) . '</h3><p>' . esc_html( $this->formatting_only_note( false ) ) . '</p>';
		}

		if ( $excerpt_diff ) {
			$sections[] = $excerpt_diff;
		}

		if ( empty( $sections ) ) {
			return '<p>' . esc_html__( 'No differences found between this snapshot and the current document.', 'dantian-policy-management' ) . '</p>';
		}

		return '<div class="dpma-version-diff">' . wp_kses_post( implode( '', $sections ) ) . '</div>';
	}

	/**
	 * Content as the side-by-side diff compares it: block delimiters removed.
	 *
	 * A reader of a diff reads wording, and `<!-- wp:paragraph -->` is storage, not text. The
	 * inline mode already strips every tag; this removes only the delimiters so the side-by-side
	 * keeps the markup of the text itself.
	 *
	 * @param string $content Stored post content.
	 * @return string
	 */
	private function diff_text( string $content ): string {
		return preg_replace( '/<!--\s*\/?wp:.*?-->\R?/s', '', $content ) ?? $content;
	}

	/**
	 * The sentence for content whose wording is unchanged while its markup differs.
	 *
	 * @param bool $against_live True when comparing the live row with a staged version.
	 * @return string
	 */
	private function formatting_only_note( bool $against_live ): string {
		return $against_live
			? __( 'No wording has changed. Formatting, links or images may differ.', 'dantian-policy-management' )
			: __( 'Only block formatting changed.', 'dantian-policy-management' );
	}

	/**
	 * Build an inline (unified) word-level diff between a snapshot and the current document.
	 *
	 * @param array    $snapshot     Snapshot data.
	 * @param \WP_Post $post         Current post.
	 * @param bool     $against_live True when $snapshot is the live row and $post the staged text (F-4),
	 *                               so the sentences name those, not a snapshot.
	 * @return string
	 */
	private function build_inline_diff( array $snapshot, \WP_Post $post, bool $against_live = false ): string {
		$fields = array(
			'title'   => array(
				'label' => __( 'Title changes', 'dantian-policy-management' ),
				'old'   => $snapshot['title'] ?? '',
				'new'   => $post->post_title,
			),
			'content' => array(
				'label' => __( 'Content changes', 'dantian-policy-management' ),
				'old'   => $snapshot['content'] ?? '',
				'new'   => $post->post_content,
			),
			'excerpt' => array(
				'label' => __( 'Excerpt changes', 'dantian-policy-management' ),
				'old'   => $snapshot['excerpt'] ?? '',
				'new'   => $post->post_excerpt,
			),
		);

		$sections = array();

		foreach ( $fields as $key => $field ) {
			$old = wp_strip_all_tags( $field['old'] );
			$new = wp_strip_all_tags( $field['new'] );

			if ( $old === $new ) {
				// The strip hides a change only to block markup; say so rather than nothing.
				if ( 'content' === $key && $field['old'] !== $field['new'] ) {
					$sections[] = '<div class="dpma-inline-diff-section">'
						. '<h4 class="dpma-inline-diff-heading">' . esc_html( $field['label'] ) . '</h4>'
						. '<div class="dpma-inline-diff-body">' . esc_html( $this->formatting_only_note( $against_live ) ) . '</div>'
						. '</div>';
				}
				continue;
			}

			$inline_html = $this->word_level_diff( $old, $new );
			$sections[]  = '<div class="dpma-inline-diff-section">'
				. '<h4 class="dpma-inline-diff-heading">' . esc_html( $field['label'] ) . '</h4>'
				. '<div class="dpma-inline-diff-body">' . $inline_html . '</div>'
				. '</div>';
		}

		if ( empty( $sections ) ) {
			return '<p>' . ( $against_live
				? esc_html__( 'No differences found between the live version and this version.', 'dantian-policy-management' )
				: esc_html__( 'No differences found between this snapshot and the current document.', 'dantian-policy-management' ) ) . '</p>';
		}

		return '<div class="dpma-version-diff dpma-version-diff--inline">' . wp_kses_post( implode( '', $sections ) ) . '</div>';
	}

	/**
	 * Generate a word-level inline diff between two plain-text strings.
	 *
	 * Uses a longest-common-subsequence approach on word tokens. A pair too large for the table
	 * is compared on what lies between its shared start and end; a rewrite still too large for
	 * that falls back to line level.
	 *
	 * @param string $old_text Old text.
	 * @param string $new_text New text.
	 * @return string HTML with <del> and <ins> tags.
	 */
	private function word_level_diff( string $old_text, string $new_text ): string {
		$old_words = preg_split( '/(\s+)/u', $old_text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$new_words = preg_split( '/(\s+)/u', $new_text, -1, PREG_SPLIT_DELIM_CAPTURE );

		if ( false === $old_words ) {
			$old_words = array();
		}
		if ( false === $new_words ) {
			$new_words = array();
		}

		$old_len = count( $old_words );
		$new_len = count( $new_words );

		// Tokens both sides share at the start and end are unchanged. They are only stripped
		// when the whole pair would trip the guard, so a pair the table can hold keeps its
		// alignment byte for byte.
		$prefix = '';
		$suffix = '';

		// For very large documents the O(n*m) table is too big: compare only what changed.
		if ( $old_len * $new_len > 500000 ) {
			$shared = min( $old_len, $new_len );
			$head   = 0;
			while ( $head < $shared && $old_words[ $head ] === $new_words[ $head ] ) {
				$prefix .= $old_words[ $head ];
				++$head;
			}

			$tail = 0;
			while ( $tail < $shared - $head && $old_words[ $old_len - 1 - $tail ] === $new_words[ $new_len - 1 - $tail ] ) {
				$suffix = $old_words[ $old_len - 1 - $tail ] . $suffix;
				++$tail;
			}

			$old_words = array_slice( $old_words, $head, $old_len - $head - $tail );
			$new_words = array_slice( $new_words, $head, $new_len - $head - $tail );
			$old_len   = count( $old_words );
			$new_len   = count( $new_words );

			// A rewrite with no large unchanged run still falls back to line level.
			if ( $old_len * $new_len > 500000 ) {
				return $this->line_level_diff( $old_text, $new_text );
			}
		}

		// Build LCS table.
		$lcs = array();
		for ( $i = 0; $i <= $old_len; $i++ ) {
			$lcs[ $i ] = array_fill( 0, $new_len + 1, 0 );
		}

		for ( $i = 1; $i <= $old_len; $i++ ) {
			for ( $j = 1; $j <= $new_len; $j++ ) {
				if ( $old_words[ $i - 1 ] === $new_words[ $j - 1 ] ) {
					$lcs[ $i ][ $j ] = $lcs[ $i - 1 ][ $j - 1 ] + 1;
				} else {
					$lcs[ $i ][ $j ] = max( $lcs[ $i - 1 ][ $j ], $lcs[ $i ][ $j - 1 ] );
				}
			}
		}

		// Backtrack from the end, appending, then reverse once.
		$result = array();
		$i      = $old_len;
		$j      = $new_len;

		if ( '' !== $suffix ) {
			$result[] = array( 'eq', $suffix );
		}

		while ( $i > 0 || $j > 0 ) {
			if ( $i > 0 && $j > 0 && $old_words[ $i - 1 ] === $new_words[ $j - 1 ] ) {
				$result[] = array( 'eq', $old_words[ $i - 1 ] );
				--$i;
				--$j;
			} elseif ( $j > 0 && ( 0 === $i || $lcs[ $i ][ $j - 1 ] >= $lcs[ $i - 1 ][ $j ] ) ) {
				$result[] = array( 'ins', $new_words[ $j - 1 ] );
				--$j;
			} else {
				$result[] = array( 'del', $old_words[ $i - 1 ] );
				--$i;
			}
		}

		if ( '' !== $prefix ) {
			$result[] = array( 'eq', $prefix );
		}

		$result = array_reverse( $result );

		// Merge consecutive operations of the same type.
		$html         = '';
		$current_op   = '';
		$current_text = '';

		foreach ( $result as $item ) {
			[ $op, $text ] = $item;

			if ( $op === $current_op ) {
				$current_text .= $text;
			} else {
				$html        .= $this->flush_diff_segment( $current_op, $current_text );
				$current_op   = $op;
				$current_text = $text;
			}
		}
		$html .= $this->flush_diff_segment( $current_op, $current_text );

		return $html;
	}

	/**
	 * Flush a diff segment into its HTML tag.
	 *
	 * @param string $op   Operation: 'eq', 'ins', or 'del'.
	 * @param string $text Text content.
	 * @return string
	 */
	private function flush_diff_segment( string $op, string $text ): string {
		if ( '' === $text ) {
			return '';
		}

		$escaped = esc_html( $text );

		switch ( $op ) {
			case 'ins':
				return '<ins>' . $escaped . '</ins>';
			case 'del':
				return '<del>' . $escaped . '</del>';
			default:
				return $escaped;
		}
	}

	/**
	 * Fallback line-level diff for very large documents.
	 *
	 * @param string $old_text Old text.
	 * @param string $new_text New text.
	 * @return string
	 */
	private function line_level_diff( string $old_text, string $new_text ): string {
		$diff = wp_text_diff( $old_text, $new_text, array( 'title' => '' ) );
		return $diff ?: '<p>' . esc_html__( 'No differences found.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * The Redirect_Notice screen id for one document's restore outcome.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	public static function rollback_notice_screen( int $post_id ): string {
		return 'dpma-rollback-' . $post_id;
	}

	/**
	 * The restore outcomes the edit screen may print, by notice code.
	 *
	 * The code travels through Redirect_Notice; the wording lives here, so a code
	 * this list does not know prints nothing.
	 *
	 * @return array<string, array{type: string, message: string}>
	 */
	private static function rollback_notice_catalogue(): array {
		return array(
			'rolled_back'      => array(
				'type'    => 'success',
				'message' => __( 'Document rolled back successfully.', 'dantian-policy-management' ),
			),
			'rollback_held'    => array(
				'type'    => 'info',
				'message' => __( 'Restore submitted for owner approval.', 'dantian-policy-management' ),
			),
			'rollback_missing' => array(
				'type'    => 'error',
				'message' => __( 'Snapshot not found.', 'dantian-policy-management' ),
			),
			'rollback_pending' => array(
				'type'    => 'error',
				'message' => __( 'Another change to this document is already awaiting approval. It must be approved or rejected before a version can be restored.', 'dantian-policy-management' ),
			),
			'rollback_failed'  => array(
				'type'    => 'error',
				'message' => __( 'The version could not be restored. Nothing was changed — please try again.', 'dantian-policy-management' ),
			),
		);
	}

	/**
	 * Carry out one restore request: the single implementation behind the AJAX handler and the
	 * classic box's no-JS router. The caller has already checked the nonce and the capability.
	 *
	 * @param int $post_id     Document ID.
	 * @param int $snapshot_id Snapshot row id.
	 * @return array{status: string, message: string, notice: string} `status` is 'applied', 'held' or 'error';
	 *                                                                  `message` is the AJAX wording; `notice` is the
	 *                                                                  Redirect_Notice code the edit screen prints.
	 */
	private function restore_request( int $post_id, int $snapshot_id ): array {
		$result = $this->rollback_to_snapshot( $post_id, $snapshot_id );

		if ( is_wp_error( $result ) ) {
			$notice = array(
				'invalid_snapshot'           => 'rollback_missing',
				'dpma_pending_change_exists' => 'rollback_pending',
			);
			return array(
				'status'  => 'error',
				'message' => $result->get_error_message(),
				'notice'  => $notice[ $result->get_error_code() ] ?? 'rollback_failed',
			);
		}

		if ( self::ROLLBACK_HELD === $result ) {
			return array(
				'status'  => 'held',
				'message' => __( 'Restore submitted for owner approval.', 'dantian-policy-management' ),
				'notice'  => 'rollback_held',
			);
		}

		return array(
			'status'  => 'applied',
			'message' => __( 'Document rolled back successfully.', 'dantian-policy-management' ),
			'notice'  => 'rolled_back',
		);
	}

	/**
	 * The diff between one snapshot and the current document, as the markup the AJAX diff
	 * returns — for the classic box to print server-side when its View Changes button is used
	 * without JavaScript.
	 *
	 * @param int    $post_id     Document ID.
	 * @param int    $snapshot_id Snapshot row id.
	 * @param string $mode        'side-by-side' or 'inline'.
	 * @return string Empty when the snapshot or document does not exist.
	 */
	public function snapshot_diff_html( int $post_id, int $snapshot_id, string $mode ): string {
		$snapshot = $this->get_snapshot( $post_id, $snapshot_id );
		$post     = get_post( $post_id );
		if ( null === $snapshot || ! $post ) {
			return '';
		}
		return $this->build_snapshot_diff( $snapshot, $post, 'inline' === $mode ? 'inline' : 'side-by-side' );
	}

	/**
	 * Whether a pending entry holds staged text a decider can compare with the live row.
	 *
	 * A first go-live candidate never stages (its row is the text approval publishes) and has
	 * no live version to compare; an entry written before content staging carries no staged
	 * text. The preview swaps in the staged body by the same test, so the comparison and the
	 * body it sits beside always describe the same text.
	 *
	 * @param array<string, mixed> $pending Pending entry as stored.
	 * @return bool
	 */
	public static function pending_comparable( array $pending ): bool {
		if ( ! empty( $pending['publish_on_approval'] ) || ! empty( $pending['initial'] ) ) {
			return false;
		}

		$staged = $pending['staged_content'] ?? null;

		return is_array( $staged ) && is_string( $staged['content'] ?? null ) && '' !== $staged['content'];
	}

	/**
	 * The live document compared with the text a pending version would publish, as the inline
	 * word-level diff, for the surfaces that offer the decision (F-4).
	 *
	 * Tags and block delimiters are stripped before the comparison: an approver reads wording.
	 * A change only to markup, a link or an image therefore reads as no change in wording, and
	 * the sentence says so.
	 *
	 * @param int                  $post_id Document ID.
	 * @param array<string, mixed> $pending Pending entry as stored.
	 * @return string Markup already escaped; empty when there is nothing to compare.
	 */
	public function pending_diff_html( int $post_id, array $pending ): string {
		if ( ! self::pending_comparable( $pending ) ) {
			return '';
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}

		$staged = is_array( $pending['staged_content'] ?? null ) ? $pending['staged_content'] : array();

		$staged_post               = clone $post;
		$staged_post->post_title   = is_string( $staged['title'] ?? null ) ? $staged['title'] : $post->post_title;
		$staged_post->post_content = (string) $staged['content'];
		$staged_post->post_excerpt = is_string( $staged['excerpt'] ?? null ) ? $staged['excerpt'] : $post->post_excerpt;

		return $this->build_inline_diff(
			array(
				'title'   => $post->post_title,
				'content' => $post->post_content,
				'excerpt' => $post->post_excerpt,
			),
			$staged_post,
			true
		);
	}

	/**
	 * Router for the classic Version box's buttons when JavaScript is off (or has not loaded).
	 *
	 * The box sits inside core's post form, which posts `action=editpost`, so its buttons are
	 * named submit buttons and are answered here, on `admin_action_editpost`, before the post
	 * save runs. Every request ends in a redirect back to the edit screen; nothing here saves
	 * the post.
	 *
	 * - Restore posts without confirmation, so it only returns to the screen with a confirm step
	 *   drawn; the confirm step's own button (a different field) is what restores.
	 * - View Changes and the diff-mode buttons are read paths: they redirect with the diff and
	 *   mode in the query string, which the box renders.
	 *
	 * Same nonce, capability and restore implementation as ajax_rollback_version().
	 *
	 * @return void
	 */
	public function maybe_handle_classic_rollback_post(): void {
		$restore   = isset( $_POST[ self::FIELD_RESTORE ] );
		$confirmed = isset( $_POST[ self::FIELD_RESTORE_CONFIRMED ] );
		$view      = isset( $_POST[ self::FIELD_VIEW ] );
		$mode      = isset( $_POST[ self::FIELD_MODE ] );
		// F-S39-08 — with versioning off the Version box is not drawn, so its fields
		// are stray: post.php saves the post as usual and nothing is restored.
		if ( ( ! $restore && ! $confirmed && ! $view && ! $mode ) || ! self::versioning_enabled() ) {
			return;
		}

		check_admin_referer( self::NONCE_ACTION, self::FIELD_NONCE );

		$post_id = isset( $_POST['post_ID'] ) && is_scalar( $_POST['post_ID'] ) ? absint( wp_unslash( (string) $_POST['post_ID'] ) ) : 0;
		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'Permission denied.', 'dantian-policy-management' ), 403 );
		}

		$edit_url = (string) get_edit_post_link( $post_id, 'raw' );
		$field    = $confirmed ? self::FIELD_RESTORE_CONFIRMED : ( $restore ? self::FIELD_RESTORE : ( $view ? self::FIELD_VIEW : self::FIELD_OPEN ) );
		$id       = isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ? absint( wp_unslash( (string) $_POST[ $field ] ) ) : 0;

		if ( $restore || $confirmed ) {
			if ( $id <= 0 ) {
				wp_safe_redirect( $edit_url );
				exit;
			}

			if ( ! $confirmed ) {
				wp_safe_redirect( add_query_arg( self::ARG_CONFIRM, $id, $edit_url ) . '#dpma-rollback-confirm' );
				exit;
			}

			$outcome = $this->restore_request( $post_id, $id );
			Redirect_Notice::queue( self::rollback_notice_screen( $post_id ), $outcome['notice'] );
			wp_safe_redirect( $edit_url );
			exit;
		}

		// Read paths: keep the open diff and the chosen mode in the query string.
		$now  = isset( $_POST[ self::FIELD_MODE_NOW ] ) && is_scalar( $_POST[ self::FIELD_MODE_NOW ] ) ? sanitize_key( wp_unslash( (string) $_POST[ self::FIELD_MODE_NOW ] ) ) : '';
		$pick = isset( $_POST[ self::FIELD_MODE ] ) && is_scalar( $_POST[ self::FIELD_MODE ] ) ? sanitize_key( wp_unslash( (string) $_POST[ self::FIELD_MODE ] ) ) : $now;
		$pick = in_array( $pick, array( 'side-by-side', 'inline' ), true ) ? $pick : 'side-by-side';
		$open = isset( $_POST[ self::FIELD_OPEN ] ) && is_scalar( $_POST[ self::FIELD_OPEN ] ) ? absint( wp_unslash( (string) $_POST[ self::FIELD_OPEN ] ) ) : 0;
		if ( $view ) {
			// View Changes on the row that is already open closes it.
			$open = ( $id === $open ) ? 0 : $id;
		}

		$args = array( self::ARG_MODE => $pick );
		if ( $open > 0 ) {
			$args[ self::ARG_DIFF ] = $open;
		}
		$anchor = $open > 0 ? '#dpma-rollback-diff-' . $open : '#dpma-rollback-section';
		wp_safe_redirect( add_query_arg( $args, $edit_url ) . $anchor );
		exit;
	}

	/**
	 * Print the restore outcome the last restore left for this document's edit screen, once.
	 *
	 * Hooked on admin_notices. A reload or a bookmark shows nothing: Redirect_Notice::take()
	 * spends the entry.
	 *
	 * @return void
	 */
	public function maybe_show_rollback_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base ) {
			return;
		}

		$post = get_post();
		if ( ! $post ) {
			return;
		}

		$notice = Redirect_Notice::take( self::rollback_notice_screen( (int) $post->ID ) );
		if ( null === $notice ) {
			return;
		}

		$catalogue = self::rollback_notice_catalogue();
		if ( ! isset( $catalogue[ $notice['code'] ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $catalogue[ $notice['code'] ]['type'] ),
			esc_html( $catalogue[ $notice['code'] ]['message'] )
		);
	}

	/**
	 * AJAX handler for version rollback
	 */
	public function ajax_rollback_version(): void {
		// Obs C-O1 — a refusal answers with its true status (403), as the
		// versioning-off refusal below does; rollback.js shows a 4xx server message.
		if ( ! check_ajax_referer( 'dpma_rollback_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'dantian-policy-management' ) ), 403 );
		}
		// F-S39-08 — the toggle that hides the Version box also closes its handlers.
		if ( ! self::versioning_enabled() ) {
			wp_send_json_error( array( 'message' => self::versioning_off_message() ), 403 );
		}

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		// A snapshot is addressed by its table id.
		$snapshot_id = isset( $_POST['snapshot_id'] ) ? absint( wp_unslash( $_POST['snapshot_id'] ) ) : 0;

		if ( ! $post_id || ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		$outcome = $this->restore_request( $post_id, $snapshot_id );

		if ( 'error' === $outcome['status'] ) {
			wp_send_json_error( array( 'message' => $outcome['message'] ) );
		}

		$held = ( 'held' === $outcome['status'] );

		// F-S5-03 — a completed restore reloads the edit screen, so the outcome has to
		// outlive the navigation: it is queued for that screen (one-shot, by code, never
		// prose). A held restore changes nothing on screen, so the client keeps its inline
		// notice and navigates nowhere; nothing is queued for it.
		if ( ! $held ) {
			Redirect_Notice::queue( self::rollback_notice_screen( $post_id ), $outcome['notice'] );
		}

		wp_send_json_success(
			array(
				'message'  => $outcome['message'],
				'held'     => $held,
				'redirect' => get_edit_post_link( $post_id, 'raw' ),
			)
		);
	}

	/**
	 * Get version history for a document
	 *
	 * @param int $post_id Post ID.
	 * @return array
	 */
	public function get_version_history( int $post_id ): array {
		$changelog = get_post_meta( $post_id, 'dpma_changelog', true );
		return is_array( $changelog ) ? $changelog : array();
	}

	/**
	 * The content hash of a document version.
	 *
	 * Used by acknowledgement capture (acknowledgements, an extension's accreditation
	 * survey) and attestation export, so the hash recorded against an ack is
	 * the hash of the text the user actually saw.
	 *
	 * SF-4 / F21-01 — the CURRENT version is hashed from the live content.
	 * Snapshots are written whenever published content is replaced, filed under
	 * the label that was live at that moment, so after an edit that kept the
	 * label (no changelog entry) the newest snapshot under the current label is
	 * the OUTGOING text, not what readers see now. A snapshot answers only for a
	 * version that is no longer live: its hash is of the content as it was when
	 * it stopped being live under that label.
	 *
	 * Snapshots predating G2 (ROADMAP 2026-04-29) lack a hash — a superseded
	 * version found only in those returns null ("legacy / unhashed"); never
	 * recompute a superseded version from live content.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $version Version string to look up (e.g. "1.4").
	 * @return string|null 64-char hex hash, or null if no hash is available.
	 */
	public function get_snapshot_hash_for_version( int $post_id, string $version ): ?string {
		$version = trim( $version );
		if ( '' === $version ) {
			return null;
		}

		if ( trim( (string) ( get_post_meta( $post_id, 'dpma_current_version', true ) ?: Meta_Fields::LEGACY_FALLBACK_VERSION ) ) === $version ) {
			$post = get_post( $post_id );
			return $post instanceof \WP_Post
				? self::compute_content_hash( $version, (string) $post->post_title, (string) $post->post_content, (string) $post->post_excerpt )
				: null;
		}

		// F21-05 — asked of the table directly. This used to scan the display list, which is
		// capped at the newest 50 rows, so a version older than the 50 newest
		// snapshots read as "legacy / unhashed" while its hash was stored.
		// The newest snapshot of that version answers — correct for rollback and
		// re-snapshot cases — and `id DESC` makes same-second rows deterministic.
		global $wpdb;
		$table = $wpdb->prefix . 'dpma_version_snapshots';
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- $table bound via the %i identifier placeholder; direct query on a plugin-owned custom table (no Core API).
		$hash = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT content_hash FROM %i WHERE post_id = %d AND version = %s ORDER BY created_at DESC, id DESC LIMIT 1',
				$table,
				$post_id,
				$version
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return ( is_string( $hash ) && '' !== $hash ) ? $hash : null;
	}
}
