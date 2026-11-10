<?php
/**
 * Document Review Attestation — completes the existing review-cycle workflow.
 *
 * The plugin already has a review-cycle system: each document has a
 * `dpma_review_cycle` (days) and a `dpma_next_review_date`
 * (the deadline); a daily cron sends multi-lead-day reminder emails
 * via `Email::send_document_review_reminder()` when the deadline
 * approaches. What it lacked was the *action* — there was no way for
 * the owner to formally record "I have reviewed this document and it
 * is still current." The review date sat as a static field that
 * incremented only when the admin manually edited it.
 *
 * This module adds the action layer: a meta-box on the document edit
 * screen with a "Mark reviewed and current" button visible to whoever may
 * sign the document off (its resolved owner, a settings administrator or a
 * delegated sign-off role); on attest, the history array gets a new entry AND the
 * canonical `dpma_next_review_date` is pushed forward by the
 * document's configured `dpma_review_cycle`. The existing review
 * KPI and existing review reminder email then track this for free.
 *
 * Storage: per-document `_dpma_owner_attestations` post meta —
 * an array of `{user_id, attested_at, note}` entries (newest last,
 * capped at MAX_HISTORY: the oldest is dropped when a new one is recorded).
 *
 * Reminder emails: handled entirely by the existing review-cycle cron
 * (`dpma_daily_review_check` → `Email::send_document_review_reminder()`).
 * This module does not register its own cron or send its own emails.
 *
 * KPI: surfaced via the existing "Documents past review cycle" card on
 * the Compliance Overview, since both the review system and this
 * attestation system write the same canonical `dpma_next_review_date`.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-atomic.php';

/**
 * Class Owner_Attestation
 */
class Owner_Attestation {

	/**
	 * Singleton instance
	 *
	 * @var Owner_Attestation|null
	 */
	private static ?Owner_Attestation $instance = null;

	/**
	 * Documents this request already signed off through the no-JS path.
	 *
	 * @var array<int,true>
	 */
	private array $classic_attested = array();

	/**
	 * Per-document post-meta key holding the attestation history array.
	 * Declared in the personal-data registry, which exports and erases it.
	 */
	public const META_KEY = Privacy_Registry::META_OWNER_ATTESTATIONS;

	/**
	 * Milliseconds a sign-off waits for another one on the same document to
	 * finish appending (F-S21-03). An append takes milliseconds; past this the
	 * sign-off is refused rather than written unserialised.
	 */
	private const HISTORY_LOCK_WAIT_MS = 3000;

	/**
	 * Seconds within which the same owner's identical sign-off is the same one
	 * submitted twice (a double click), and is recorded once.
	 */
	private const REPEAT_WINDOW = 10;

	/**
	 * How many sign-offs a document keeps. The history is capped, so recording
	 * one beyond this drops the oldest; the privacy disclosures say the same.
	 */
	public const MAX_HISTORY = 50;

	/**
	 * Name of the "Mark reviewed" submit button (no-JS path).
	 */
	public const FIELD_SUBMIT = 'dpma_owner_attest';

	/**
	 * Name of the review-note textarea (no-JS path).
	 */
	public const FIELD_NOTE = 'dpma_attest_note';

	/**
	 * Name of the nonce field the box prints (action `dpma_owner_attest`).
	 */
	public const FIELD_NONCE = 'dpma_attest_nonce';

	/**
	 * Default cycle length in days when a document has no
	 * dpma_review_cycle meta set. Mirrors the default from
	 * Meta_Fields::render_versioning_meta_box() so behaviour is
	 * consistent with the existing review-cycle UI.
	 */
	private const DEFAULT_CYCLE_DAYS = 365;

	/**
	 * Get singleton instance.
	 *
	 * @return Owner_Attestation
	 */
	public static function instance(): Owner_Attestation {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor — registers admin meta box + AJAX handler. No cron hook:
	 * email reminders are handled by the existing review-cycle cron in
	 * class-cron.php.
	 */
	private function __construct() {
		add_action( 'add_meta_boxes', array( $this, 'register_meta_box' ) );
		add_action( 'wp_ajax_dpma_owner_attest', array( $this, 'handle_attestation_request' ) );
		// F-S4-03 — the no-JS path: the button is a named submit inside core's post
		// form, answered once the post save has finished (so the save cannot write
		// the stale posted review date over the one the sign-off sets).
		add_action( 'wp_after_insert_post', array( $this, 'maybe_attest_on_classic_save' ), 10, 1 );
		add_action( 'admin_notices', array( $this, 'maybe_show_attestation_notice' ) );
	}

	/**
	 * Whether the document-review-attestation feature is enabled site-wide.
	 * Toggling this off hides the meta box; the underlying review-cycle
	 * date and reminder system continue to work independently.
	 *
	 * @return bool
	 */
	public static function is_enabled(): bool {
		return (bool) get_option( 'dpma_owner_attestation_enabled', false );
	}

	/**
	 * Resolve the cycle length for a specific document. Reads the
	 * per-document `dpma_review_cycle` meta (the same value the
	 * existing Meta_Fields review-cycle UI reads/writes), falling back
	 * to the constant default if unset.
	 *
	 * @param int $document_id Document ID.
	 * @return int Cycle in days.
	 */
	public static function get_cycle_days( int $document_id = 0 ): int {
		if ( $document_id > 0 ) {
			$per_doc = (int) get_post_meta( $document_id, 'dpma_review_cycle', true );
			if ( $per_doc > 0 ) {
				return $per_doc;
			}
		}
		return self::DEFAULT_CYCLE_DAYS;
	}

	/**
	 * Record an attestation for a document. Appends to the history and
	 * pushes the canonical `dpma_next_review_date` forward by the
	 * document's configured review cycle — the existing review cron
	 * + KPI then track this attestation as fulfilment of the review.
	 * Only the newest MAX_HISTORY entries are kept.
	 *
	 * F-S21-03 — the history is one serialized meta value, so the append is a
	 * read-modify-write: two concurrent sign-offs both read the same history and
	 * the later write dropped the earlier entry. It now runs under a
	 * per-document Dpma\Atomic mutex, re-reading the history inside it. The same
	 * owner's identical sign-off within REPEAT_WINDOW seconds (a double click) is
	 * answered true without a second entry or notification.
	 *
	 * @param int    $document_id Document ID.
	 * @param int    $user_id     Attesting user ID.
	 * @param string $note        Optional note from the owner.
	 * @return bool True on successful write (or when this sign-off was just recorded).
	 */
	public static function record_attestation( int $document_id, int $user_id, string $note = '' ): bool {
		if ( $document_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		$note     = sanitize_textarea_field( $note );
		$ok       = false;
		$appended = false;
		$ran      = Atomic::locked(
			'attestation|' . $document_id,
			static function () use ( $document_id, $user_id, $note, &$ok, &$appended ): void {
				// Read under the mutex, past the object cache's per-request copy,
				// which can predate the append that just released the mutex.
				wp_cache_delete( $document_id, 'post_meta' );
				$history = get_post_meta( $document_id, self::META_KEY, true );
				if ( ! is_array( $history ) ) {
					$history = array();
				}

				if ( self::repeats_last_entry( $history, $user_id, $note ) ) {
					$ok = true;
					return;
				}

				$history[] = array(
					'user_id'     => $user_id,
					'attested_at' => current_time( 'mysql', true ),
					'note'        => $note,
				);

				// Cap history size to defend against runaway growth: keep the newest
				// MAX_HISTORY. The readme and the privacy-policy text say so.
				if ( count( $history ) > self::MAX_HISTORY ) {
					$history = array_slice( $history, -self::MAX_HISTORY );
				}

				// update_post_meta() unslashes its value, so a backslash in a note would
				// be lost and the repeat check above would no longer match it.
				$ok       = (bool) update_post_meta( $document_id, self::META_KEY, wp_slash( $history ) );
				$appended = $ok;
			},
			self::HISTORY_LOCK_WAIT_MS
		);

		if ( ! $ran ) {
			return false; // Another sign-off kept the history busy; nothing written.
		}

		if ( $appended ) {
			// Push the canonical review date forward by the document's
			// configured cycle. The existing review-cycle reminder cron
			// will pick this up — no separate scheduling required.
			//
			// F17-03 — a calendar day on the SITE's clock, like the editor field that
			// shares this key and the review-cycle comparisons. gmdate() named the UTC
			// day, a day early on a site ahead of UTC.
			$cycle = self::get_cycle_days( $document_id );
			update_post_meta(
				$document_id,
				'dpma_next_review_date',
				wp_date( 'Y-m-d', Clock::local_wall_time_ts( '+' . $cycle . ' days' ) )
			);

			// If the signer is themselves bound by this policy, their sign-off
			// satisfies their own acknowledgement — record it rather than nag
			// them to click "acknowledge" on a document they just approved.
			self::maybe_record_owner_acknowledgement( $document_id, $user_id );

			/**
			 * Fires after an owner review attestation is recorded.
			 *
			 * @param int    $document_id Document ID.
			 * @param int    $user_id     User who attested.
			 * @param string $note        Optional note.
			 */
			do_action( 'dpma_owner_attestation_recorded', $document_id, $user_id, $note );
		}

		return $ok;
	}

	/**
	 * Whether a sign-off repeats the newest history entry: same owner, same
	 * note, recorded within REPEAT_WINDOW seconds — one click submitted twice.
	 *
	 * @param array  $history Attestation history (newest last).
	 * @param int    $user_id Attesting user ID.
	 * @param string $note    Sanitised note.
	 * @return bool
	 */
	private static function repeats_last_entry( array $history, int $user_id, string $note ): bool {
		$last = end( $history );
		if ( ! is_array( $last ) || (int) ( $last['user_id'] ?? 0 ) !== $user_id || (string) ( $last['note'] ?? '' ) !== $note ) {
			return false;
		}

		$at = Clock::parse_utc( (string) ( $last['attested_at'] ?? '' ) );

		return null !== $at && abs( time() - $at->getTimestamp() ) < self::REPEAT_WINDOW;
	}

	/**
	 * When an owner signs off a document they are themselves bound by, record
	 * their own acknowledgement automatically. Their approval of the final text
	 * is stronger engagement than a reader's click, so we *satisfy* (never
	 * excuse) their acknowledgement and avoid double-asking. Industry norm for
	 * document-control / GRC tooling.
	 *
	 * No-ops when:
	 *  - the operator requires a separate acknowledgement for everyone
	 *    (strict regimes — `dpma_owner_attestation_require_separate_ack`);
	 *  - the document does not require acknowledgement at all;
	 *  - the signer is not in the document's acknowledgement audience (nothing
	 *    binds them — e.g. a quality lead who owns a policy that applies only to
	 *    clinical staff);
	 *  - a `dpma_user_must_acknowledge` callback excuses the signer;
	 *  - the document gates its acknowledgement behind a comprehension quiz
	 *    (F-S28-03): signing off the text does not prove the signer understood
	 *    it, so they take the quiz like everyone else.
	 *
	 * @param int $document_id Document ID.
	 * @param int $user_id     User who signed off.
	 * @return void
	 */
	private static function maybe_record_owner_acknowledgement( int $document_id, int $user_id ): void {
		// Operator opted every signer into a separate, explicit acknowledgement.
		if ( (bool) get_option( 'dpma_owner_attestation_require_separate_ack', false ) ) {
			return;
		}

		if ( ! class_exists( Acknowledgements::class ) ) {
			return;
		}

		// A quiz-gated document is acknowledged through the quiz, which
		// Acknowledgements enforces for every other source. A sign-off must not
		// bypass it (F-S28-03).
		if ( Comprehension::is_enabled_for_document( $document_id ) ) {
			return;
		}

		// The document must require acknowledgement AND the signer must be bound
		// by it. One single-user predicate, not the whole audience: user_must_
		// acknowledge() reads `dpma_ack_required`, asks "is this user targeted?"
		// without enumerating up to the audience ceiling, and honours the
		// `dpma_user_must_acknowledge` filter, so an owner a callback has
		// excused is not given an acknowledgement they were excused from (D-12).
		if ( ! Acknowledgements::instance()->user_must_acknowledge( $document_id, $user_id ) ) {
			return;
		}

		// record_acknowledgement() is a no-op when a current-version ack already
		// exists, so this is safe to call unconditionally.
		Acknowledgements::instance()->record_acknowledgement( $document_id, $user_id, 'attestation' );
	}

	/**
	 * Get the latest attestation entry for a document, or null if none.
	 *
	 * @param int $document_id Document ID.
	 * @return array{user_id:int,attested_at:string,note:string}|null
	 */
	public static function get_latest_attestation( int $document_id ): ?array {
		$history = get_post_meta( $document_id, self::META_KEY, true );
		if ( ! is_array( $history ) || empty( $history ) ) {
			return null;
		}
		$last = end( $history );
		if ( ! is_array( $last ) || ! isset( $last['user_id'], $last['attested_at'] ) ) {
			return null;
		}
		return array(
			'user_id'     => (int) $last['user_id'],
			'attested_at' => (string) $last['attested_at'],
			'note'        => (string) ( $last['note'] ?? '' ),
		);
	}

	/**
	 * Resolve the document's owner user ID via the assignments map.
	 * Mirrors `Cron::get_document_owner_user_id()` (private there).
	 *
	 * @param int $document_id Document ID.
	 * @return int 0 if no owner assigned.
	 */
	public static function resolve_owner_user_id( int $document_id ): int {
		$slug = get_post_meta( $document_id, 'dpma_document_owner', true );
		if ( ! $slug ) {
			return 0;
		}
		$assignments = get_option( 'dpma_document_owner_assignments', array() );
		return isset( $assignments[ $slug ] ) ? absint( $assignments[ $slug ] ) : 0;
	}

	/**
	 * Register the Document Review meta box on the document edit screen.
	 *
	 * Registered only while the review-attestation action layer is enabled
	 * (`dpma_owner_attestation_enabled`). The cycle days and next-review-date
	 * inputs live in the Compliance & Status box, so with the layer off this
	 * box would hold nothing; with it on it holds the sign-off button and the
	 * history.
	 */
	public function register_meta_box(): void {
		// WS6-B1 follow-up: the review cycle/date fields moved to the
		// Compliance & Status box, so with the attestation action layer off
		// this box would render as an empty shell. Only register it when
		// attestation is enabled (it then holds the sign-off UI/history).
		if ( ! self::is_enabled() ) {
			return;
		}

		$cpt = Content_Keys::document();
		add_meta_box(
			'dpma_owner_attestation',
			__( 'Document Review', 'dantian-policy-management' ),
			array( $this, 'render_meta_box' ),
			$cpt,
			'side',
			// Not 'high': the sign-off button is a named submit, and a 'high' side box prints
			// above Publish. Without JavaScript, Enter in a single-line field of the post form
			// submits the form's FIRST submit button in tree order, so the sign-off must come
			// after Publish's.
			'default'
		);
	}

	/**
	 * Whether a user may sign off (attest) a document. The resolved owner can
	 * always attest their own document; site admins (`dpma_manage_settings`)
	 * keep their existing override; and any user assigned to an owner title listed
	 * in the `dpma_owner_attestation_signoff_roles` option (e.g. Director of
	 * Quality) may sign off any document they can read. The sign-off control is
	 * the meta box on the document's edit screen, so in practice that is any
	 * document they can open in the editor.
	 *
	 * F-S21-02 — and only a document that is actionable: published, in force
	 * and in effect (Document_Status::is_actionable(), the rule the
	 * acknowledgement write gate and the reminders share). A sign-off attests
	 * the in-force version and, through maybe_record_owner_acknowledgement(),
	 * records the signer's acknowledgement of it; on a draft, a scheduled,
	 * private or trashed document, or a retired one, there is none. Any other
	 * caller that signs off on a user's behalf must ask this predicate too.
	 *
	 * @param int $document_id Document post ID.
	 * @param int $user_id     User ID (0 = current user).
	 * @return bool
	 */
	public static function can_attest( int $document_id, int $user_id = 0 ): bool {
		if ( ! Document_Status::is_actionable( $document_id ) ) {
			return false;
		}
		return self::may_sign_off( $document_id, $user_id );
	}

	/**
	 * Whether a user holds the right to sign off a document — the owner, a site
	 * admin or a delegated sign-off role — whatever state the document is in.
	 * {@see can_attest()} adds the document-state rule; the meta box uses this
	 * alone to tell a signer why the button is withheld.
	 *
	 * F-S30-02 — every grant needs read access to THIS document first
	 * ({@see Visibility::user_can_read_document()}). A sign-off attests the text and
	 * records the signer's acknowledgement of it, so it is never recorded on a
	 * document the signer is not shown. An owner eligible to approve reads what they
	 * are named on (D0078), so they can sign it off; no other branch bypasses the
	 * audience: an owner title elsewhere and `dpma_manage_settings` are not read
	 * grants (D0067). A user who can edit the document sees it, so editors keep
	 * their sign-off.
	 *
	 * @param int $document_id Document post ID.
	 * @param int $user_id     User ID (0 = current user).
	 * @return bool
	 */
	private static function may_sign_off( int $document_id, int $user_id = 0 ): bool {
		if ( $user_id <= 0 ) {
			$user_id = get_current_user_id();
		}
		if ( $user_id <= 0 ) {
			return false;
		}
		// F5-01 / P08-01 — "may attest a document" means a DOCUMENT. The object type
		// is checked before every grant below, not only the delegated one: the owner
		// and site-admin branches previously answered true for any post id (a page, a
		// FAQ, another plugin's CPT), so record_attestation() could stamp a review
		// date and an acknowledgement row on an object that is not a governed
		// document. handle_attestation_request() checks the type too; this keeps the
		// predicate correct for every other caller.
		if ( get_post_type( $document_id ) !== Content_Keys::document() ) {
			return false;
		}
		if ( ! Visibility::instance()->user_can_read_document( $document_id, $user_id ) ) {
			return false;
		}
		if ( self::resolve_owner_user_id( $document_id ) === $user_id ) {
			return true;
		}
		if ( user_can( $user_id, 'dpma_manage_settings' ) ) {
			return true;
		}
		// Delegated sign-off: the user assigned to an owner-role that is flagged
		// "can sign off any document" may attest any document they can view.
		//
		// Deliberately NOT gated on current_user_can( 'edit_post', $document_id ):
		// the grant is the owner title, not the edit right, so an editor who is
		// not the document's owner gains sign-off through the option. They still
		// need to see the document (checked above). There is no separate
		// delegated-signer screen: the sign-off is reached from the document's
		// edit screen, whose meta-box nonce the AJAX route and the no-JS submit
		// both check, so a signer who cannot open that screen has no control here.
		$signoff_roles = (array) get_option( 'dpma_owner_attestation_signoff_roles', array() );
		if ( empty( $signoff_roles ) ) {
			return false;
		}
		$assignments = (array) get_option( 'dpma_document_owner_assignments', array() );
		foreach ( $signoff_roles as $role_slug ) {
			if ( isset( $assignments[ $role_slug ] ) && absint( $assignments[ $role_slug ] ) === $user_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Render the meta-box UI. Shows: latest attestation summary, next due
	 * date, and (for the owner or a delegated sign-off role) the attest button.
	 *
	 * @param \WP_Post $post Current post.
	 */
	public function render_meta_box( \WP_Post $post ): void {
		$latest        = self::get_latest_attestation( $post->ID );
		$owner_user_id = self::resolve_owner_user_id( $post->ID );
		$current_user  = get_current_user_id();
		$is_owner      = ( $owner_user_id > 0 && $owner_user_id === $current_user );
		$can_override  = self::can_attest( $post->ID, $current_user );
		// F-S21-02 — a signer looking at a document that cannot be signed off
		// (not published, retired, not yet in effect) is told why.
		$not_in_force  = ! $can_override && ( $is_owner || self::may_sign_off( $post->ID, $current_user ) ) && ! Document_Status::is_actionable( $post );

		?>
		<div class="dpma-owner-attestation dpma-admin-root">

			<?php
			// WS6-B1 (2026-06-12): the Review Cycle and Next Review Date inputs
			// moved to the Compliance & Status meta box (under Risk Rating) so
			// the compliance metadata lives together. This box keeps the
			// attestation action layer. POST keys are unchanged; the existing
			// save path picks the fields up from their new box.
			?>
			<div class="dpma-attest-section">
				<?php if ( null === $latest ) : ?>
					<p class="dpma-attest-text">
						<em><?php esc_html_e( 'No review recorded yet.', 'dantian-policy-management' ); ?></em>
					</p>
				<?php else : ?>
					<?php
					$user        = get_userdata( $latest['user_id'] );
					$user_name   = $user ? $user->display_name : sprintf( '#%d', $latest['user_id'] );
					$attested_at = Clock::format_utc_for_site( (string) $latest['attested_at'], (string) get_option( 'date_format' ), '—' );
					?>
					<p class="dpma-attest-text">
						<strong><?php esc_html_e( 'Last reviewed:', 'dantian-policy-management' ); ?></strong><br>
						<?php
						printf(
							/* translators: 1: date, 2: user display name */
							esc_html__( '%1$s by %2$s', 'dantian-policy-management' ),
							esc_html( $attested_at ),
							esc_html( $user_name )
						);
						?>
					</p>
					<?php if ( '' !== $latest['note'] ) : ?>
						<p class="dpma-attest-meta">
							"<?php echo esc_html( $latest['note'] ); ?>"
						</p>
					<?php endif; ?>
				<?php endif; ?>

				<?php if ( $can_override ) : ?>
					<div class="dpma-attest-form dpma-field-note">
						<label for="dpma-attest-note" class="dpma-attest-note-label">
							<?php esc_html_e( 'Review note (optional)', 'dantian-policy-management' ); ?>
						</label>
						<textarea id="dpma-attest-note" name="<?php echo esc_attr( self::FIELD_NOTE ); ?>" rows="3" class="dpma-owner-attest-note" placeholder="<?php esc_attr_e( 'e.g. Reviewed against current standards — no changes needed.', 'dantian-policy-management' ); ?>"></textarea>
						<?php
						// F-S4-03 — a named submit inside core's post form: without JavaScript it
						// saves the post and maybe_attest_on_classic_save() records the sign-off;
						// meta-fields.js turns it into a plain button and signs off over AJAX.
						?>
						<button type="submit" name="<?php echo esc_attr( self::FIELD_SUBMIT ); ?>" value="1" id="dpma-attest-submit" class="button button-primary dpma-field-note">
							<?php esc_html_e( 'Mark reviewed and current', 'dantian-policy-management' ); ?>
						</button>
						<span id="dpma-attest-status" class="dpma-attest-status"></span>
						<input type="hidden" id="dpma-attest-nonce" name="<?php echo esc_attr( self::FIELD_NONCE ); ?>" value="<?php echo esc_attr( wp_create_nonce( 'dpma_owner_attest' ) ); ?>">
						<input type="hidden" id="dpma-attest-document-id" value="<?php echo esc_attr( $post->ID ); ?>">
					</div>
				<?php elseif ( $not_in_force ) : ?>
					<p class="dpma-attest-footnote">
						<?php esc_html_e( 'Only a published document that is in force can be signed off.', 'dantian-policy-management' ); ?>
					</p>
				<?php else : ?>
					<p class="dpma-attest-footnote">
						<?php esc_html_e( 'Only the document owner, a settings administrator or a delegated sign-off role can record a review.', 'dantian-policy-management' ); ?>
					</p>
				<?php endif; ?>
			</div>
		</div>

		<?php
	}

	/**
	 * The attest button's status messages, for the `dpma-meta-fields-config`
	 * island. The handler itself lives in meta-fields.js (initOwnerAttestation());
	 * the msgids stay here, beside the AJAX handler whose outcomes they report.
	 *
	 * @return array<string,string> Keyed by the island's i18n keys.
	 */
	public static function client_strings(): array {
		return array(
			'attestRecording'    => __( 'Recording…', 'dantian-policy-management' ),
			'attestRecorded'     => __( 'Review recorded. Reload to see updated status.', 'dantian-policy-management' ),
			'attestFailed'       => __( 'Failed.', 'dantian-policy-management' ),
			'attestNetworkError' => __( 'Network error.', 'dantian-policy-management' ),
		);
	}

	/**
	 * Record a sign-off for a user — THE implementation behind both the AJAX
	 * button and the no-JS form submit, so the two paths share one set of checks
	 * in one order and one write. The caller has verified its own nonce.
	 *
	 * @param int    $document_id Document ID.
	 * @param int    $user_id     Signing user (the current user).
	 * @param string $note        Review note (sanitised here).
	 * @return array{ok:bool,code:string,message:string} `code` is a key of outcome_messages().
	 */
	public static function attest( int $document_id, int $user_id, string $note ): array {
		$code = self::attest_refusal( $document_id, $user_id );
		if ( '' === $code ) {
			$code = self::record_attestation( $document_id, $user_id, sanitize_textarea_field( $note ) ) ? 'recorded' : 'failed';
		}

		return array(
			'ok'      => 'recorded' === $code,
			'code'    => $code,
			'message' => self::outcome_messages()[ $code ],
		);
	}

	/**
	 * Why a user may not sign off a document now, or '' when they may.
	 *
	 * @param int $document_id Document ID.
	 * @param int $user_id     Signing user.
	 * @return string Refusal code (a key of outcome_messages()), or ''.
	 */
	private static function attest_refusal( int $document_id, int $user_id ): string {
		if ( $user_id <= 0 ) {
			return 'not_logged_in';
		}
		if ( ! self::is_enabled() ) {
			return 'disabled';
		}

		if ( $document_id <= 0 ) {
			return 'invalid_document';
		}

		// F5-01 — validate the object before authorising against it. A missing
		// object check in can_attest() would otherwise have no backstop: a
		// non-document target cannot reach record_attestation().
		//
		// F-S30-02 — and one neutral refusal for every target the user may not
		// sign off: a non-document, a document they cannot read, or one they
		// hold no sign-off right over. A separate code for a non-document
		// would tell a caller which IDs are gated documents.
		if ( get_post_type( $document_id ) !== Content_Keys::document() || ! self::may_sign_off( $document_id, $user_id ) ) {
			return 'not_permitted';
		}

		// F-S21-02 — an entitled signer whose document cannot be signed off (not
		// published, retired, not yet in effect) is told so; can_attest() stays
		// the gate in front of the write.
		if ( ! self::can_attest( $document_id, $user_id ) ) {
			return 'not_in_force';
		}

		return '';
	}

	/**
	 * What each attest() outcome says. One table for the AJAX reply and the
	 * no-JS notice, so the two paths word the same outcome the same way.
	 *
	 * @return array<string,string>
	 */
	private static function outcome_messages(): array {
		return array(
			'recorded'         => __( 'Review recorded.', 'dantian-policy-management' ),
			'not_logged_in'    => __( 'You must be logged in.', 'dantian-policy-management' ),
			'disabled'         => __( 'Document review is disabled.', 'dantian-policy-management' ),
			'invalid_document' => __( 'Invalid document.', 'dantian-policy-management' ),
			'not_permitted'    => __( 'You are not permitted to sign off this document.', 'dantian-policy-management' ),
			'not_in_force'     => __( 'Only a published document that is in force can be signed off.', 'dantian-policy-management' ),
			'failed'           => __( 'Could not record review.', 'dantian-policy-management' ),
		);
	}

	/**
	 * Obs C-O1 — the HTTP status of an attest() outcome that was not recorded.
	 *
	 * A refusal answers with its true status, as the other AJAX handlers do:
	 * 403 for "you may not" (signed out, the feature off, no sign-off right
	 * over this target), 400 for a request with no document. A document that
	 * cannot be signed off yet, or a write that failed, keeps the default.
	 *
	 * @param string $code A key of outcome_messages().
	 * @return int|null Status, or null for the default (200).
	 */
	private static function refusal_status( string $code ): ?int {
		$statuses = array(
			'not_logged_in'    => 403,
			'disabled'         => 403,
			'not_permitted'    => 403,
			'invalid_document' => 400,
		);

		return $statuses[ $code ] ?? null;
	}

	/**
	 * AJAX handler for the attest button.
	 */
	public function handle_attestation_request(): void {
		if ( ! check_ajax_referer( 'dpma_owner_attest', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'dantian-policy-management' ) ), 403 );
		}

		$document_id = isset( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;
		$note        = isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';

		$result = self::attest( $document_id, get_current_user_id(), $note );
		if ( ! $result['ok'] ) {
			wp_send_json_error( array( 'message' => $result['message'] ), self::refusal_status( $result['code'] ) );
		}

		wp_send_json_success(
			array(
				'message'          => $result['message'],
				// F17-02 — the open edit screen still holds the previous date in its
				// form; the script copies this one into it so a later Update does not
				// post the stale value back over the new canonical date.
				'next_review_date' => (string) get_post_meta( $document_id, 'dpma_next_review_date', true ),
			)
		);
	}

	/**
	 * F-S4-03 — the "Mark reviewed and current" button without JavaScript.
	 *
	 * The box sits inside core's post form, which posts `action=editpost`, so the
	 * button is a named submit that saves the post too. This runs on
	 * wp_after_insert_post — after every save_post handler, the Compliance &
	 * Status box's write of the posted (stale) review date included — and signs
	 * off through attest(), the AJAX path's implementation, so the date it sets
	 * is the one that stays. The outcome is queued for the edit screen the save
	 * redirects to.
	 *
	 * @param int $post_id Post just written.
	 * @return void
	 */
	public function maybe_attest_on_classic_save( int $post_id ): void {
		if ( ! isset( $_POST[ self::FIELD_SUBMIT ] ) ) {
			return;
		}

		check_admin_referer( 'dpma_owner_attest', self::FIELD_NONCE );

		// Only the edited document itself: its revision is written in the same
		// request and reaches this hook first.
		$posted_id = isset( $_POST['post_ID'] ) && is_scalar( $_POST['post_ID'] ) ? absint( wp_unslash( (string) $_POST['post_ID'] ) ) : 0;
		if ( $posted_id <= 0 || $post_id !== $posted_id || isset( $this->classic_attested[ $post_id ] ) ) {
			return;
		}
		// A save can re-enter wp_insert_post for the same document; sign off once.
		$this->classic_attested[ $post_id ] = true;

		$note   = isset( $_POST[ self::FIELD_NOTE ] ) && is_scalar( $_POST[ self::FIELD_NOTE ] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST[ self::FIELD_NOTE ] ) ) : '';
		$result = self::attest( $post_id, get_current_user_id(), $note );

		Redirect_Notice::queue( self::notice_screen( $post_id ), $result['code'] );
	}

	/**
	 * Redirect_Notice screen for one document's sign-off outcome.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	private static function notice_screen( int $post_id ): string {
		return 'dpma-attest-' . $post_id;
	}

	/**
	 * Print, once, the outcome of a no-JS sign-off on the document's edit screen.
	 * Hooked on admin_notices; Redirect_Notice::take() spends it, so a reload
	 * shows nothing. Only codes from outcome_messages() print.
	 *
	 * @return void
	 */
	public function maybe_show_attestation_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || Content_Keys::document() !== $screen->post_type ) {
			return;
		}
		$post = get_post();
		if ( ! $post ) {
			return;
		}

		$messages = self::outcome_messages();
		$notice   = Redirect_Notice::take( self::notice_screen( (int) $post->ID ), array_keys( $messages ) );
		if ( null === $notice || ! isset( $messages[ $notice['code'] ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( 'recorded' === $notice['code'] ? 'success' : 'error' ),
			esc_html( $messages[ $notice['code'] ] )
		);
	}
}
