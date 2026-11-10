<?php
/**
 * Moderation Page
 *
 * @package Dpma
 */

namespace Dpma\Admin;

use Dpma\Content_Keys;
use Dpma\Redirect_Notice;
use Dpma\Refusal;
use Dpma\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-atomic.php';
require_once dirname( __DIR__ ) . '/class-refusal.php';

// NonceVerification: this file carries NO suppression. Each write handler verifies an
// object-scoped nonce + capability before any state change. The one read that has to come
// first — the object id the nonce action is built from — is made in the handler itself,
// beside its nonce check, exactly as core builds 'delete-post_' . $id;
// every other input is read AFTER the verify. The $_GET render reads are read-only admin-view
// params read through Request. A future unguarded write added to this class would therefore
// be flagged, not silently covered.

/**
 * Class Moderation
 *
 * Handles the edit suggestions moderation queue.
 *
 * @phpstan-consistent-constructor
 */
class Moderation {

	/**
	 * Singleton instance. Protected for late-static-binding inheritance.
	 *
	 * @var static|null
	 */
	protected static ?Moderation $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return static
	 * @since 1.0.0
	 */
	public static function instance(): static {
		if ( null === static::$instance ) {
			static::$instance = new static();
		}
		return static::$instance;
	}

	/**
	 * Outcome of submit_suggestion_as_is() when the suggestion is no longer
	 * actionable by the time its claim is held: another request is applying it,
	 * or decided it since the caller read it (F-S18-01). Nothing was written.
	 * Distinct from every Meta_Fields::SUBMIT_* value.
	 */
	public const APPLY_NOT_ACTIONABLE = 'not_actionable';

	/**
	 * Seconds after which an apply's suggestion claim counts as abandoned. A
	 * commit can run the re-acknowledgement and notification hooks, so this is
	 * well above a normal apply; a crashed holder blocks the suggestion no longer.
	 */
	private const APPLY_CLAIM_TTL = 120;

	/**
	 * Outcome recorded for the notice when a reviewer saved after their apply's
	 * hour had passed (F-S6-01): the save was an ordinary edit and the suggestion
	 * is still pending. Distinct from every Meta_Fields::SUBMIT_* value.
	 */
	private const APPLY_LAPSED = 'apply_lapsed';

	/**
	 * Milliseconds the block-editor completion waits for a concurrent apply of
	 * the same suggestion. It waits rather than skips: core has already written
	 * the save's content, so the save must still be versioned.
	 */
	private const COMPLETION_CLAIM_WAIT_MS = 10000;

	/**
	 * The moderation page's view names: one per status tab, plus "all". Any
	 * other `view` value reads as the default, so the page never carries a name
	 * it does not render.
	 */
	protected const VIEWS = array( 'pending', 'approved', 'rejected', 'all' );

	/**
	 * Suggestions shown on one page of the list (F-S5-01).
	 */
	protected const LIST_PER_PAGE = 20;

	/**
	 * Id of the footer form the meta box's Cancel button submits.
	 */
	private const CANCEL_FORM_ID = 'dpma-cancel-suggestion-form';

	/**
	 * Constructor. Protected so subclasses can call parent::__construct().
	 *
	 * @since 1.0.0
	 */
	protected function __construct() {
		add_action( 'admin_post_dpma_approve_suggestion', array( $this, 'handle_approve' ) );
		add_action( 'admin_post_dpma_reject_suggestion', array( $this, 'handle_reject' ) );
		add_action( 'admin_post_dpma_apply_suggestion', array( $this, 'handle_apply_suggestion' ) );
		add_action( 'admin_post_dpma_cancel_suggestion', array( $this, 'handle_cancel_suggestion' ) );

		// Hook into save_post to complete suggestion application
		add_action( 'save_post', array( $this, 'complete_suggestion_application' ), 20, 2 );

		// Add meta box to show suggested content in block editor
		add_action( 'add_meta_boxes', array( $this, 'add_suggestion_meta_box' ) );

		// Admin notices
		add_action( 'admin_notices', array( $this, 'show_suggestion_applied_notice' ) );
	}

	/**
	 * F3-01 — require object-level edit rights on a suggestion's target document.
	 *
	 * `dpma_approve_edits` answers "who may moderate suggestions?"; it does not
	 * answer "who may edit THIS document?". The suggestion row supplies the
	 * target id, so the object needs a permission check of its own or the
	 * handlers are BOLA-shaped (broken object-level authorization: a user who
	 * may moderate in general acts on a document they may not edit).
	 *
	 * `edit_post` is a meta capability: map_meta_cap resolves it against the
	 * specific post, honouring ownership, post status and any third-party
	 * capability filter. A bare class check sees none of that.
	 *
	 * The document type carries its own capability type
	 * ({@see \Dpma\CPT_Manager::DOCUMENT_CAPABILITY_TYPE}), so `edit_post`
	 * resolves through `map_meta_cap` to `edit_dpma_documents` (and, for another
	 * author's document, `edit_others_dpma_documents`). The activator's ledger
	 * grants those to the `editor` role, so this changes nothing for the
	 * default roles. It closes the gap that opens the moment
	 * `dpma_approve_edits` is delegated to a lower-privilege reviewer role —
	 * which is precisely what that capability exists for.
	 *
	 * A null suggestion returns without dying: there is no object to authorise,
	 * no write can follow (the approve/reject calls fail on the same missing
	 * row), and each caller already has its own not-found handling — dying here
	 * would turn a graceful "couldn't do that" redirect into a hard error page
	 * when a second moderator gets there first.
	 *
	 * @param object|null $suggestion Suggestion row, or null when not found.
	 */
	protected function require_can_edit_suggestion_target( ?object $suggestion ): void {
		if ( ! $suggestion ) {
			return;
		}

		$document_id = (int) ( $suggestion->document_id ?? 0 );

		if ( ! $document_id || ! current_user_can( 'edit_post', $document_id ) ) {
			wp_die( esc_html__( 'You do not have permission to edit this document.', 'dantian-policy-management' ), 403 );
		}
	}

	/**
	 * Whether a moderator can act on a suggestion right now.
	 *
	 * F03-02 — the review screen draws the Apply / Approve / Reject forms only for
	 * a suggestion that is pending and not awaiting its owner, but nothing else
	 * enforced that. A replayed or stale form (browser back, a second moderator
	 * with the page already open, a request inside the 24-hour nonce life) could
	 * therefore re-apply a closed suggestion's content to the live document, or
	 * approve/reject one the owner has yet to decide. The write handlers call this
	 * before they change anything.
	 *
	 * @param object $suggestion Suggestion row (status, id, document_id).
	 * @return bool
	 */
	protected function suggestion_is_actionable( object $suggestion ): bool {
		return 'pending' === ( $suggestion->status ?? '' )
			&& ! \Dpma\Edit_Suggestions::instance()->is_awaiting_owner( $suggestion );
	}

	/**
	 * The moderation page's URL, optionally on one suggestion's review screen.
	 *
	 * @param int $suggestion_id Suggestion ID, or 0 for the list.
	 * @return string
	 */
	protected function moderation_url( int $suggestion_id = 0 ): string {
		$args = array( 'page' => 'dpma-moderation' );
		if ( $suggestion_id > 0 ) {
			$args['suggestion'] = $suggestion_id;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Redirect to a moderation URL, carrying the outcome server-side.
	 *
	 * The outcome is a short code the moderation screen maps to its own wording
	 * (see render_admin_notices()), kept in the reviewer's own one-shot notice and
	 * not in the URL: a link cannot put a message on the screen, and a reload or a
	 * bookmark does not repeat it.
	 *
	 * @param string               $url  Where to send the reviewer; a plain moderation URL.
	 * @param string               $code Outcome code.
	 * @param string               $type 'success' | 'error' | 'info'.
	 * @param array<string, mixed> $args Small values the notice needs (the suggestion id).
	 */
	protected function redirect_with_notice( string $url, string $code, string $type, array $args = array() ): never {
		Redirect_Notice::queue( 'dpma-moderation', $code, array( 'type' => $type ) + $args );

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Whether the current user may read a suggestion's document content.
	 *
	 * F03-04 — the write handlers prove `edit_post` on the target document
	 * (F3-01); the read views only proved the class capability
	 * `dpma_approve_edits`. Hand that capability to a reviewer role without
	 * `edit_others_posts` (which is what it exists for) and the reviewer could
	 * open any suggestion and read the target document's full current content,
	 * private, draft or confidential, plus the submitter's email. Reading must be
	 * gated no more loosely than writing.
	 *
	 * The one read rule for this screen: the list filter
	 * (render_suggestions_list()) and the detail view (render_single_suggestion())
	 * both ask it, and a view that replaces either should too. It delegates to
	 * {@see \Dpma\Edit_Suggestions::viewer_can_read()}, which the menu bubble's
	 * count applies as well, so the list and the bubble cannot drift apart.
	 *
	 * @since 1.0.0 Public.
	 *
	 * @param object $suggestion Suggestion row (document_id).
	 * @return bool
	 */
	public function user_can_read_suggestion( object $suggestion ): bool {
		return \Dpma\Edit_Suggestions::viewer_can_read( $suggestion );
	}

	/**
	 * Send the moderator back to the review screen: the suggestion has moved on.
	 *
	 * @param int $suggestion_id Suggestion ID.
	 */
	protected function bounce_not_actionable( int $suggestion_id ): never {
		$this->redirect_with_notice( $this->moderation_url( $suggestion_id ), 'not_actionable', 'error', array( 'suggestion' => $suggestion_id ) );
	}

	/**
	 * Run a decision on a suggestion under its claim.
	 *
	 * F-S6-02 — Apply As-Is takes the suggestion's claim, re-reads the row under it and
	 * writes the document and the approval. A plain approve or reject that skipped the
	 * claim could land between that re-read and the commit, leaving a committed document
	 * linked to a suggestion recorded as rejected. Taking the same claim (no wait) makes
	 * every decision on a suggestion ordered with every other: the loser, or a request
	 * that finds the row already decided under the claim, is sent back with the
	 * "already decided" notice and writes nothing.
	 *
	 * The claim is released before the bounce: `exit` skips `finally`, and a leaked
	 * claim would block the suggestion until it expires.
	 *
	 * Not re-entrant (Dpma\Atomic claims are not): never call it while holding the claim.
	 *
	 * @param int      $suggestion_id Suggestion ID.
	 * @param callable $decide        Runs the decision; returns whether it was recorded.
	 * @return bool Whether the decision was recorded (a lost race never returns: it bounces).
	 */
	protected function decide_under_claim( int $suggestion_id, callable $decide ): bool {
		$decided = false;
		$ran     = false;
		$claim   = \Dpma\Atomic::acquire( \Dpma\Edit_Suggestions::claim_name( $suggestion_id ), 0, self::APPLY_CLAIM_TTL );

		if ( null !== $claim ) {
			try {
				// Re-read under the claim: the caller's row may predate a decision. A row
				// that is gone is left to the decision itself, which reports the error.
				$current = \Dpma\Edit_Suggestions::instance()->get_suggestion( $suggestion_id );
				if ( ! $current || $this->suggestion_is_actionable( $current ) ) {
					$ran     = true;
					$decided = (bool) $decide();
				}
			} finally {
				\Dpma\Atomic::release( \Dpma\Edit_Suggestions::claim_name( $suggestion_id ), $claim );
			}
		}

		if ( ! $ran ) {
			$this->bounce_not_actionable( $suggestion_id );
		}

		return $decided;
	}

	/**
	 * Cancel a document's pending suggestion (POST from the edit-screen meta box).
	 *
	 * Cancelling deletes the suggestion's content, so it is a POST, not a link:
	 * a state change must not ride a safe method, where the admin's own browser
	 * (a prefetcher, an "open all in tabs", an email preview) supplies the nonce
	 * just by following the URL — the rule the pending-approvals queue applies
	 * (F5). The object id is read from POST only, so a GET request, valid nonce or
	 * not, names no document and is refused by the nonce check below.
	 */
	public function handle_cancel_suggestion(): void {
		// Read only the object id needed to build the object-scoped nonce action; the nonce is
		// verified on the next line before any input is used or any state changes.
		$post_id = isset( $_POST['post_id'] ) && is_scalar( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		check_admin_referer( 'dpma_cancel_suggestion_' . $post_id );

		if ( ! $post_id || ! current_user_can( 'dpma_approve_edits' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		// F3-01 — object-level authorization. `dpma_approve_edits` is a
		// capability *class*; $post_id arrives from the request, so it must
		// also be proven the caller may edit THIS document. `edit_post` runs
		// through map_meta_cap, so it honours ownership, post status and any
		// third-party capability filter — none of which a bare class check
		// can see.
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_die( esc_html__( 'You do not have permission to edit this document.', 'dantian-policy-management' ), 403 );
		}

		// The staged copy and the apply record go together.
		\Dpma\Edit_Suggestions::delete_staged_copy( $post_id );

		$this->redirect_with_notice( $this->moderation_url(), 'suggestion_cancelled', 'success' );
	}

	/**
	 * Whether a suggestion staged on a document can still be completed.
	 *
	 * The staged copy (post meta) is a reference for the editor; the apply itself
	 * (which suggestion, which reviewer, the changelog entry) is the apply record
	 * (Edit_Suggestions::staged_apply_record()) that complete_suggestion_application()
	 * reads on save. The copy is live only while that record is: present and within
	 * its hour, naming a suggestion, and not the spent completion marker a
	 * block-editor save left behind (F-S5-04).
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	protected function has_live_staged_suggestion( int $post_id ): bool {
		return null !== $this->live_staged_edit( $post_id );
	}

	/**
	 * The apply record of a suggestion staged on a document, while it is live.
	 *
	 * @param int $post_id Document ID.
	 * @return array{suggestion_id:int,document_id:int,user_id:int,changelog_entry:string,version_type:string,review_note:string}|null
	 *         The apply record, or null when there is none (or it has lapsed) or it
	 *         names no suggestion.
	 */
	private function live_staged_edit( int $post_id ): ?array {
		$pending_edit = \Dpma\Edit_Suggestions::staged_apply_record( $post_id );

		return null !== $pending_edit
			&& $pending_edit['suggestion_id'] > 0
			? $pending_edit
			: null;
	}

	/**
	 * Add meta box to show pending suggestion content in sidebar
	 *
	 * @since 1.0.0
	 */
	public function add_suggestion_meta_box(): void {
		$document_cpt = Content_Keys::document();

		// Only show if there's a pending suggestion being applied
		global $post;
		if ( ! $post ) {
			return;
		}

		$pending_suggestion = get_post_meta( $post->ID, \Dpma\Privacy_Registry::META_PENDING_SUGGESTION, true );
		if ( ! $pending_suggestion ) {
			return;
		}

		// F-S5-04 — the copy is only worth showing while the apply that staged it can still
		// be completed. Once that record has lapsed the copy is an orphan: drop it, so the
		// panel does not keep asking every editor to integrate a suggestion nothing will
		// finish. (The suggestion itself stays pending; it can be applied again.)
		if ( ! $this->has_live_staged_suggestion( (int) $post->ID ) ) {
			\Dpma\Edit_Suggestions::delete_staged_copy( (int) $post->ID );
			return;
		}

		// Add to sidebar with highest priority
		add_meta_box(
			'dpma_pending_suggestion',
			__( 'Suggestion to Integrate', 'dantian-policy-management' ),
			array( $this, 'render_suggestion_meta_box' ),
			$document_cpt,
			'side',
			'high'
		);
	}

	/**
	 * Render the suggestion meta box (sidebar format)
	 *
	 * @param \WP_Post $post Post object.
	 * @since 1.0.0
	 */
	public function render_suggestion_meta_box( \WP_Post $post ): void {
		$suggested_content = get_post_meta( $post->ID, \Dpma\Privacy_Registry::META_PENDING_SUGGESTION, true );
		$suggestion_note   = get_post_meta( $post->ID, \Dpma\Privacy_Registry::META_PENDING_SUGGESTION_NOTE, true );
		$pending_edit      = \Dpma\Edit_Suggestions::staged_apply_record( (int) $post->ID );
		$changelog_entry   = null !== $pending_edit ? $pending_edit['changelog_entry'] : '';
		$version_type      = null !== $pending_edit ? $pending_edit['version_type'] : 'patch';

		$version_labels = array(
			'patch' => __( 'Patch', 'dantian-policy-management' ),
			'minor' => __( 'Minor', 'dantian-policy-management' ),
			'major' => __( 'Major', 'dantian-policy-management' ),
		);
		?>
		<div class="dpma-suggestion-sidebar dpma-admin-root">
			<p class="dpma-attention-callout">
				<strong><?php esc_html_e( 'Integrate the suggested changes below, then save.', 'dantian-policy-management' ); ?></strong>
			</p>
			
			<?php if ( $changelog_entry ) : ?>
				<p class="dpma-u-mb-8">
					<strong><?php esc_html_e( 'Changelog:', 'dantian-policy-management' ); ?></strong><br>
					<em><?php echo esc_html( $changelog_entry ); ?></em>
				</p>
				<p class="dpma-u-mb-12">
					<strong><?php esc_html_e( 'Version Bump:', 'dantian-policy-management' ); ?></strong>
					<span class="dpma-badge dpma-badge-<?php echo esc_attr( $version_type ); ?> dpma-badge-compact">
						<?php echo esc_html( $version_labels[ $version_type ] ?? $version_type ); ?>
					</span>
				</p>
			<?php endif; ?>
			
			<?php if ( $suggestion_note ) : ?>
				<p class="dpma-u-mb-8"><strong><?php esc_html_e( 'Submitter\'s Note:', 'dantian-policy-management' ); ?></strong><br>
				<?php echo esc_html( $suggestion_note ); ?></p>
			<?php endif; ?>
			
			<details open class="dpma-u-mb-12">
				<summary class="dpma-suggestion-summary">
					<?php esc_html_e( 'Suggested Content', 'dantian-policy-management' ); ?>
				</summary>
				<div class="dpma-suggested-content dpma-scroll-region" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Suggested Content', 'dantian-policy-management' ); ?>">
					<?php echo wp_kses_post( $suggested_content ); ?>
				</div>
			</details>
			
			<?php
			// F-S5-04 — the panel is shown to anyone editing the document, but
			// handle_cancel_suggestion() needs dpma_approve_edits: offer the button
			// only to a user it will not end in a permission error for.
			if ( current_user_can( 'dpma_approve_edits' ) ) :
				$this->queue_cancel_suggestion_form( (int) $post->ID );
				?>
			<p class="dpma-u-m-0">
				<?php // The button submits the form printed in the footer: this meta box sits inside the post-edit <form>, and forms cannot nest. ?>
				<button type="submit" form="<?php echo esc_attr( self::CANCEL_FORM_ID ); ?>" class="button button-small dpma-button-fullwidth-center">
					<?php esc_html_e( 'Cancel', 'dantian-policy-management' ); ?>
				</button>
			</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Print the Cancel form in the admin footer, outside the post-edit form.
	 *
	 * POST, with an object-scoped nonce and the document id as hidden fields. The
	 * nonce is a bare hidden input rather than wp_nonce_field(): that prints an
	 * `id` of `_wpnonce`, which the post-edit form already uses (A11Y-09).
	 * Queued once per request.
	 *
	 * @param int $post_id Document whose pending suggestion the form cancels.
	 */
	private function queue_cancel_suggestion_form( int $post_id ): void {
		static $queued = false;
		if ( $queued ) {
			return;
		}
		$queued = true;

		add_action(
			'admin_footer',
			static function () use ( $post_id ): void {
				?>
				<form id="<?php echo esc_attr( self::CANCEL_FORM_ID ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" hidden>
					<input type="hidden" name="action" value="dpma_cancel_suggestion">
					<input type="hidden" name="post_id" value="<?php echo esc_attr( (string) $post_id ); ?>">
					<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'dpma_cancel_suggestion_' . $post_id ) ); ?>">
				</form>
				<?php
			}
		);
	}

	/**
	 * Show admin notice after suggestion is applied
	 *
	 * @since 1.0.0
	 */
	public function show_suggestion_applied_notice(): void {
		// This notice only ever appears in two places: the document CPT edit
		// screen (the "editor" apply-suggestion path redirects the reviewer
		// there after save_post sets the transient — see
		// complete_suggestion_application()) and the moderation page itself.
		// Scope the transient read to those screens so admin_notices does not
		// run a wp_options query on every unrelated wp-admin page load.
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		$document_cpt            = Content_Keys::document();
		$is_document_edit_screen = $document_cpt === $screen->post_type;
		$is_moderation_screen    = \Dpma\Plugin::is_admin_page( $screen->id, 'dpma-moderation' );

		if ( ! $is_document_edit_screen && ! $is_moderation_screen ) {
			return;
		}

		$stored = get_transient( 'dpma_suggestion_applied_' . get_current_user_id() );
		if ( false === $stored ) {
			return;
		}

		delete_transient( 'dpma_suggestion_applied_' . get_current_user_id() );

		$notice = $this->suggestion_applied_notice( $stored );
		if ( null === $notice ) {
			return;
		}

		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $notice['class'] ),
			esc_html( $notice['message'] )
		);
	}

	/**
	 * The wording and notice class for what the editor-path completion did.
	 *
	 * F-S6-01 — the completion stores its outcome (`outcome`: the Meta_Fields::SUBMIT_*
	 * result; `linked`: whether the suggestion was still open and so linked to the
	 * version), and the notice says that, rather than "approved" for every save: a
	 * change held for the owner is not an approval, and a suggestion decided in the
	 * meantime was not approved by this save.
	 *
	 * @param mixed $stored The `dpma_suggestion_applied_*` transient value.
	 * @return array{message:string,class:string}|null Null when the value is not a recorded outcome.
	 */
	protected function suggestion_applied_notice( mixed $stored ): ?array {
		if ( ! is_array( $stored ) || ! isset( $stored['outcome'] ) || ! is_string( $stored['outcome'] ) ) {
			return null;
		}

		if ( self::APPLY_LAPSED === $stored['outcome'] ) {
			return array(
				'class'   => 'notice-warning',
				'message' => __( 'Your changes were saved as an ordinary edit. The suggestion you were applying was staged more than an hour ago, so this save did not approve it. It is still pending and can be applied again.', 'dantian-policy-management' ),
			);
		}

		if ( empty( $stored['linked'] ) ) {
			return array(
				'class'   => 'notice-warning',
				'message' => __( 'Your changes were saved as an ordinary edit. The suggestion had already been decided, or you can no longer decide it, so it was not approved by this save.', 'dantian-policy-management' ),
			);
		}

		if ( \Dpma\Meta_Fields::SUBMIT_HELD === $stored['outcome'] ) {
			return array(
				'class'   => 'notice-success',
				'message' => $this->suggestion_applied_pending_text(),
			);
		}

		if ( \Dpma\Meta_Fields::SUBMIT_UNVERSIONED === $stored['outcome'] ) {
			return array(
				'class'   => 'notice-success',
				'message' => __( 'Suggestion has been approved. No changelog entry was given, so no new version was recorded.', 'dantian-policy-management' ),
			);
		}

		return array(
			'class'   => 'notice-success',
			'message' => __( 'Suggestion has been approved and the changelog has been updated.', 'dantian-policy-management' ),
		);
	}

	/**
	 * The notice for a suggestion applied and held for the document owner.
	 *
	 * @return string
	 */
	private function suggestion_applied_pending_text(): string {
		return __( 'Suggestion applied and sent to the document owner or an approver. The change goes live — and the suggestion is marked approved — only when it is approved; it appears in the Pending Approvals queue.', 'dantian-policy-management' );
	}

	/**
	 * Handle suggestion approval
	 *
	 * @since 1.0.0
	 */
	public function handle_approve(): void {
		// Read only the object id needed to build the object-scoped nonce action; the nonce is
		// verified on the next lines before any input is used or any state changes.
		$suggestion_id = isset( $_POST['suggestion_id'] ) && is_scalar( $_POST['suggestion_id'] ) ? absint( wp_unslash( $_POST['suggestion_id'] ) ) : 0;
		$nonce         = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		// Nonce first (proves the request is intentional), then capability (proves authority).
		if ( ! wp_verify_nonce( $nonce, 'dpma_moderate_' . $suggestion_id ) ) {
			Refusal::deny( __( 'Security check failed.', 'dantian-policy-management' ) );
		}

		if ( ! current_user_can( 'dpma_approve_edits' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		$suggestions = \Dpma\Edit_Suggestions::instance();
		$suggestion  = $suggestions->get_suggestion( $suggestion_id );
		$this->require_can_edit_suggestion_target( $suggestion );

		// F03-02 — the state the review screen enforced, enforced here too.
		if ( $suggestion && ! $this->suggestion_is_actionable( $suggestion ) ) {
			$this->bounce_not_actionable( $suggestion_id );
		}

		// Verified: now safe to read the remaining request inputs.
		$note = isset( $_POST['review_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['review_note'] ) ) : '';

		$result = $this->decide_under_claim(
			$suggestion_id,
			static fn(): bool => $suggestions->approve_suggestion( $suggestion_id, get_current_user_id(), $note )
		);

		$this->redirect_with_notice( $this->moderation_url(), $result ? 'suggestion_approved' : 'error', $result ? 'success' : 'error' );
	}

	/**
	 * Handle suggestion rejection
	 *
	 * @since 1.0.0
	 */
	public function handle_reject(): void {
		// Read only the object id needed to build the object-scoped nonce action; the nonce is
		// verified on the next lines before any input is used or any state changes.
		$suggestion_id = isset( $_POST['suggestion_id'] ) && is_scalar( $_POST['suggestion_id'] ) ? absint( wp_unslash( $_POST['suggestion_id'] ) ) : 0;
		$nonce         = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		// Nonce first (proves the request is intentional), then capability (proves authority).
		if ( ! wp_verify_nonce( $nonce, 'dpma_moderate_' . $suggestion_id ) ) {
			Refusal::deny( __( 'Security check failed.', 'dantian-policy-management' ) );
		}

		if ( ! current_user_can( 'dpma_approve_edits' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		$suggestions = \Dpma\Edit_Suggestions::instance();
		$suggestion  = $suggestions->get_suggestion( $suggestion_id );
		$this->require_can_edit_suggestion_target( $suggestion );

		// F03-02 — the state the review screen enforced, enforced here too.
		if ( $suggestion && ! $this->suggestion_is_actionable( $suggestion ) ) {
			$this->bounce_not_actionable( $suggestion_id );
		}

		// Verified: now safe to read the remaining request inputs.
		$note = isset( $_POST['review_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['review_note'] ) ) : '';

		$result = $this->decide_under_claim(
			$suggestion_id,
			static fn(): bool => $suggestions->reject_suggestion( $suggestion_id, get_current_user_id(), $note )
		);

		$this->redirect_with_notice( $this->moderation_url(), $result ? 'suggestion_rejected' : 'error', $result ? 'success' : 'error' );
	}

	/**
	 * Handle preparing suggestion for editing in block editor
	 *
	 * @since 1.0.0
	 */
	public function handle_apply_suggestion(): void {
		// Read only the object id needed to build the object-scoped nonce action; the nonce is
		// verified on the next lines before any input is used or any state changes.
		$suggestion_id = isset( $_POST['suggestion_id'] ) && is_scalar( $_POST['suggestion_id'] ) ? absint( wp_unslash( $_POST['suggestion_id'] ) ) : 0;
		$nonce         = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		// Nonce first (proves the request is intentional), then capability (proves authority).
		if ( ! wp_verify_nonce( $nonce, 'dpma_apply_' . $suggestion_id ) ) {
			Refusal::deny( __( 'Security check failed.', 'dantian-policy-management' ) );
		}

		if ( ! current_user_can( 'dpma_approve_edits' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		// Verified: now safe to read the remaining request inputs.
		$changelog_entry = isset( $_POST['changelog_entry'] ) ? sanitize_textarea_field( wp_unslash( $_POST['changelog_entry'] ) ) : '';
		$version_type    = isset( $_POST['version_type'] ) ? sanitize_text_field( wp_unslash( $_POST['version_type'] ) ) : 'patch';
		$review_note     = isset( $_POST['review_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['review_note'] ) ) : '';
		// Which submit button was used: 'asis' (one-click apply the suggested
		// content verbatim + version + owner approval) or 'editor' (open the block
		// editor to integrate the change by hand). Default to the editor path so a
		// missing value is the conservative choice.
		$apply_mode = isset( $_POST['apply_mode'] ) ? sanitize_key( wp_unslash( $_POST['apply_mode'] ) ) : 'editor';

		if ( ! in_array( $version_type, array( 'major', 'minor', 'patch' ), true ) ) {
			$version_type = 'patch';
		}

		$suggestions = \Dpma\Edit_Suggestions::instance();
		$suggestion  = $suggestions->get_suggestion( $suggestion_id );

		if ( ! $suggestion ) {
			Refusal::deny( __( 'Suggestion not found.', 'dantian-policy-management' ), 404 );
		}

		$this->require_can_edit_suggestion_target( $suggestion );

		// F03-02 — refuse before ANYTHING is written. Both modes act on the
		// suggestion's content (As-Is overwrites post_content, the editor path
		// stages the content for the metabox), so a closed suggestion, or one
		// already applied and waiting for its owner, must not reach either. This
		// has to sit ahead of submit_suggestion_as_is(), which writes before
		// approve_suggestion() gets a chance to refuse the non-pending row.
		if ( ! $this->suggestion_is_actionable( $suggestion ) ) {
			$this->bounce_not_actionable( $suggestion_id );
		}

		// One-click "Apply As-Is & Approve": apply the suggested content to the
		// document verbatim and create the version, and mark the suggestion
		// approved — no block-editor round-trip. When the owner-approval workflow
		// is enabled and an owner is set, the content and the version are held
		// together for the owner instead of going live. This is the documented
		// primary "Approve" behaviour.
		if ( 'asis' === $apply_mode ) {
			// Apply As-Is overwrites the whole document, so require the explicit
			// "I understand…" confirmation server-side (the checkbox is also
			// JS-gated for UX, but enforce it here so a replayed request can't
			// silently wipe content).
			$confirmed = isset( $_POST['confirm_overwrite'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['confirm_overwrite'] ) );
			if ( ! $confirmed ) {
				$this->redirect_with_notice( $this->moderation_url( $suggestion_id ), 'confirm_overwrite_required', 'error', array( 'suggestion' => $suggestion_id ) );
			}

			// PHP-B04 — one pending change at a time. Applying (held or live) while
			// another author's change awaits approval would discard it; refuse
			// before anything — including the suggestion's own status — changes.
			if ( \Dpma\Meta_Fields::instance()->has_pending_change_by_another( (int) $suggestion->document_id, (int) $suggestion->user_id ) ) {
				$this->redirect_with_notice( $this->moderation_url( $suggestion_id ), 'pending_change_exists', 'error', array( 'suggestion' => $suggestion_id ) );
			}

			$result = $this->submit_suggestion_as_is( $suggestion, $changelog_entry, $version_type, $review_note );

			// F03-08 — say what actually happened: held for the owner, refused
			// (another author's change arrived after the check above), failed, or live.
			$outcomes = array(
				\Dpma\Meta_Fields::SUBMIT_HELD    => array( 'suggestion_applied_pending', 'success' ),
				\Dpma\Meta_Fields::SUBMIT_REFUSED => array( 'pending_change_exists', 'error' ),
				\Dpma\Meta_Fields::SUBMIT_FAILED  => array( 'error', 'error' ),
				self::APPLY_NOT_ACTIONABLE        => array( 'not_actionable', 'error' ),
			);
			$outcome  = $outcomes[ $result ] ?? array( 'suggestion_applied', 'success' );
			$failed   = 'success' !== $outcome[1];

			// A refusal returns to the suggestion's own screen; a success to the list.
			$this->redirect_with_notice(
				$this->moderation_url( $failed ? $suggestion_id : 0 ),
				$outcome[0],
				$outcome[1],
				$failed ? array( 'suggestion' => $suggestion_id ) : array()
			);
		}

		// F-S6-04 — the editor-mode stage is keyed by document, so a second apply would
		// silently replace the first reviewer's (and their changelog entry and note). A live
		// stage is refused unless it is this reviewer re-staging this same suggestion, which
		// refreshes it.
		$live_stage = $this->live_staged_edit( (int) $suggestion->document_id );
		if ( null !== $live_stage
			&& ( $live_stage['suggestion_id'] !== $suggestion_id || $live_stage['user_id'] !== get_current_user_id() ) ) {
			$this->redirect_with_notice( $this->moderation_url( $suggestion_id ), 'staged_apply_in_progress', 'error', array( 'suggestion' => $suggestion_id ) );
		}

		// PHP-B04 — the save that completes this apply is versioned as this reviewer's
		// change, so a pending change by another author refuses it then (the check
		// in complete_suggestion_application() stays: one can arrive between the
		// stage and the save). Say so now, before the editor is opened and anything
		// is staged, when the save would be versioned at all.
		if ( $this->completion_submits_version( $changelog_entry )
			&& \Dpma\Meta_Fields::SUBMIT_REFUSED === \Dpma\Meta_Fields::instance()->submit_disposition( (int) $suggestion->document_id ) ) {
			$this->redirect_with_notice( $this->moderation_url( $suggestion_id ), 'pending_change_exists', 'error', array( 'suggestion' => $suggestion_id ) );
		}

		// F-S6-01 — the apply record the save completes, kept on the document for its
		// hour (Edit_Suggestions::staged_apply_record()), not in a cache that may drop it.
		\Dpma\Edit_Suggestions::save_staged_apply_record(
			(int) $suggestion->document_id,
			array(
				'suggestion_id'   => $suggestion_id,
				'changelog_entry' => $changelog_entry,
				'version_type'    => $version_type,
				'review_note'     => $review_note,
				'user_id'         => get_current_user_id(),
			)
		);

		// Also store the suggested content for reference in a meta box. PV-F-S13-01 —
		// with the suggestion's ID: the copy lives as long as the suggestion is
		// pending, so deciding it elsewhere, the retention sweep and the eraser find
		// the copy by that ID (Edit_Suggestions::staged_copy_is()).
		// F-S6-03 — update_post_meta() unslashes what it is given and these values come
		// from the stored row (already unslashed), so they are slashed on the way in: the
		// copy keeps its backslashes and still matches the row (staged_copy_is(), the eraser).
		update_post_meta( $suggestion->document_id, \Dpma\Privacy_Registry::META_PENDING_SUGGESTION, wp_slash( (string) $suggestion->suggested_content ) );
		update_post_meta( $suggestion->document_id, \Dpma\Privacy_Registry::META_PENDING_SUGGESTION_NOTE, wp_slash( (string) $suggestion->suggestion_note ) );
		update_post_meta( $suggestion->document_id, \Dpma\Privacy_Registry::META_PENDING_SUGGESTION_ID, (int) $suggestion_id );

		// Redirect to the block editor
		wp_safe_redirect( get_edit_post_link( $suggestion->document_id, 'raw' ) );
		exit;
	}

	/**
	 * Whether the save that completes an editor-mode apply is versioned.
	 *
	 * A reviewer's changelog entry versions the save; with the version-approval
	 * workflow on every content change is versioned, so an empty entry gets the
	 * automatic one (R101-17). Otherwise the save is an ordinary edit and records
	 * no version.
	 *
	 * @param string $changelog_entry The reviewer's changelog entry.
	 * @return bool
	 */
	private function completion_submits_version( string $changelog_entry ): bool {
		return '' !== trim( $changelog_entry )
			|| ( (bool) get_option( 'dpma_enable_versioning', true ) && (bool) get_option( 'dpma_enable_version_approval', false ) );
	}

	/**
	 * Complete suggestion application after document is saved
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @since 1.0.0
	 */
	public function complete_suggestion_application( int $post_id, \WP_Post $post ): void {
		// Re-entrancy guard — canonical static pattern (matches the F1 fix in
		// trait-meta-fields-save.php). Any inner write that re-fires save_post
		// on this post must not re-run this handler. Robust regardless of when
		// the apply record is deleted, so it cannot regress if the
		// cleanup order changes.
		static $applying = array();
		if ( isset( $applying[ $post_id ] ) ) {
			return;
		}

		// PF-F14-7 — save_post is global: only a document can carry a pending edit
		// (it is keyed on the suggestion's document id), so every other post type
		// leaves before paying a meta read. The CPT slug is an option, so the
		// generic hook stays; the option is autoloaded.
		if ( Content_Keys::document() !== $post->post_type ) {
			return;
		}

		// F03-08 — an autosave or a revision is not the reviewer's save: it must
		// not version the document or consume the pending edit.
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) ) {
			return;
		}

		// F-S6-02 — read through the one guarded reader: an array with integer IDs, or null.
		$pending_edit = \Dpma\Edit_Suggestions::staged_apply_record( $post_id );
		if ( null === $pending_edit ) {
			$this->tell_reviewer_apply_lapsed( $post_id );
			return;
		}

		// Verify user
		if ( $pending_edit['user_id'] !== get_current_user_id() ) {
			return;
		}

		$applying[ $post_id ] = true;

		// F-S18-01 — two saves completing the same suggestion (a double click on
		// Update, two tabs) are serialised on the suggestion's claim, so the
		// second one's submit_version() sees the version the first recorded and
		// approve_suggestion() decides once. Wait, never skip: core has already
		// written this save's content, and the metabox save left its versioning
		// to this handler, so on a timeout it proceeds unclaimed as before.
		$claim = \Dpma\Atomic::acquire( \Dpma\Edit_Suggestions::claim_name( $pending_edit['suggestion_id'] ), self::COMPLETION_CLAIM_WAIT_MS, self::APPLY_CLAIM_TTL );
		try {
			// F-S5-03 — this is the deferred write of a decision made up to an hour
			// ago, and the suggestion may have moved on since: rejected or approved
			// from the list, held for its owner by a save in another tab, or erased.
			// Every request handler re-reads it before it writes (suggestion_is_actionable());
			// so does this, under the claim, where a competing save's outcome is
			// visible. A suggestion that is no longer actionable is not linked to the
			// version and not approved again. The save itself is still versioned:
			// save_versioning() left it to this handler, and the reviewer's content is
			// already in the row.
			$suggestion       = \Dpma\Edit_Suggestions::instance()->get_suggestion( $pending_edit['suggestion_id'] );
			//
			// F-S6-05 — authority is checked here too, not only when the apply began: the
			// capability that let this reviewer decide suggestions, or edit this document,
			// may have been revoked since. A reviewer who no longer holds both has the save
			// versioned as an ordinary edit, which neither links nor approves the suggestion.
			$still_actionable = null !== $suggestion
				&& current_user_can( 'dpma_approve_edits' )
				&& current_user_can( 'edit_post', $post_id )
				&& $this->suggestion_is_actionable( $suggestion );

			// C-02 / F03-01 — the reviewer's saved edit is versioned through the
			// one promotion entry point, which decides hold / refuse / commit
			// with the same rule as every other edit (R101-18) and fires
			// re-acknowledgement and `dpma_version_approved` on a commit. The
			// content is already in the row (this is save_post).
			//
			// R101-17 — with the version-approval workflow on, every content
			// change is versioned, so an empty changelog gets the automatic
			// entry. Without it an empty changelog records no version, as for
			// any other edit.
			$changelog_entry = trim( $pending_edit['changelog_entry'] );
			$result          = \Dpma\Meta_Fields::SUBMIT_UNVERSIONED;
			if ( $this->completion_submits_version( $changelog_entry ) ) {
				$change = array(
					'type'        => $pending_edit['version_type'],
					'description' => '' !== $changelog_entry
						? $changelog_entry
						// F-S36-06 — an empty description is filled in by submit_version()
						// in the site's language, with its code, not the reviewer's.
						: ( $still_actionable
							? __( 'Applied an approved edit suggestion.', 'dantian-policy-management' )
							: '' ),
				);
				// PHP-B15 — a held version's owner decision finalises the suggestion.
				// F-S5-03 — only a suggestion that is still open is linked to the version.
				if ( $still_actionable ) {
					$change['suggestion_id'] = $pending_edit['suggestion_id'];
					// F-03 — the reviewer's review goes on the row before the
					// version that decides the suggestion is submitted.
					\Dpma\Edit_Suggestions::instance()->record_moderation( $pending_edit['suggestion_id'], get_current_user_id(), $pending_edit['review_note'] );
				}
				$result = \Dpma\Meta_Fields::instance()->submit_version( $post_id, $change );
			}

			if ( \Dpma\Meta_Fields::SUBMIT_REFUSED === $result || \Dpma\Meta_Fields::SUBMIT_FAILED === $result ) {
				if ( $still_actionable ) {
					// Nothing was applied: the suggestion is back to unreviewed.
					\Dpma\Edit_Suggestions::instance()->record_moderation( $pending_edit['suggestion_id'], 0, '' );
				}
				// PHP-B04 — another author's change is awaiting approval, so this
				// one was refused (the row is back to the approved version; the
				// editor sees why). The suggestion stays pending, not approved.
				// The staged copy and the apply record go together.
				\Dpma\Edit_Suggestions::delete_staged_copy( $post_id );
				return;
			}

			// Mark the suggestion approved only when its change went live; a held
			// change leaves it pending until the owner decides (PHP-B15).
			if ( $still_actionable && \Dpma\Meta_Fields::SUBMIT_HELD !== $result ) {
				\Dpma\Edit_Suggestions::instance()->approve_suggestion( $pending_edit['suggestion_id'], get_current_user_id(), $pending_edit['review_note'] );
			}

			// Cleanup. P29 — every editor now saves in ONE request (FREE-L11: the
			// block editor's REST save carries the Version Intent, and no metabox
			// POST follows it), so this save is the whole save and the pending edit
			// is spent here. A marker left behind would swallow the reviewer's next
			// ordinary save (save_versioning() would read it as this completion's).
			// The staged copy and the apply record go together.
			\Dpma\Edit_Suggestions::delete_staged_copy( $post_id );

			// Admin notice for the next page load. F-S6-01 — it records what happened (the
			// outcome and whether the suggestion was linked), so the notice does not say
			// "approved" for a change held for its owner or a suggestion decided elsewhere.
			set_transient(
				'dpma_suggestion_applied_' . get_current_user_id(),
				array(
					'outcome' => $result,
					'linked'  => $still_actionable,
				),
				60
			);
		} finally {
			unset( $applying[ $post_id ] );
			if ( null !== $claim ) {
				\Dpma\Atomic::release( \Dpma\Edit_Suggestions::claim_name( $pending_edit['suggestion_id'] ), $claim );
			}
		}
	}

	/**
	 * Tell a reviewer whose apply lapsed before they saved (F-S6-01).
	 *
	 * The apply record is honoured for an hour from staging. A save after that is
	 * versioned as an ordinary edit (save_versioning() no longer leaves it to the
	 * completion), so the reviewer is told the suggestion was not approved by it. The
	 * stage can no longer be completed: its copy and record are removed, and the
	 * suggestion stays pending. Another editor's save leaves the stage alone.
	 *
	 * @param int $post_id Document ID.
	 * @return void
	 */
	private function tell_reviewer_apply_lapsed( int $post_id ): void {
		$user_id = get_current_user_id();
		if ( ! \Dpma\Edit_Suggestions::staged_apply_lapsed_for( $post_id, $user_id ) ) {
			return;
		}

		\Dpma\Edit_Suggestions::delete_staged_copy( $post_id );
		set_transient(
			'dpma_suggestion_applied_' . $user_id,
			array(
				'outcome' => self::APPLY_LAPSED,
				'linked'  => false,
			),
			60
		);
	}

	/**
	 * Apply a suggestion's content verbatim, through the one promotion entry
	 * point (Meta_Fields::submit_version()), and approve the suggestion when the
	 * change went live.
	 *
	 * The seam decides: with the version-approval workflow on and the
	 * reviewer unable to approve, NOTHING goes live — the suggested content is
	 * staged into a pending version for the owner (the suggestion stays pending
	 * until the owner decides, PHP-B15); otherwise it is committed now with its
	 * version, re-acknowledgement and `dpma_version_approved`. With versioning
	 * off the content is written with no version.
	 *
	 * F-S18-01 — the write happens under the suggestion's claim, after the
	 * stored row is re-read and found still actionable, so of two concurrent
	 * applies (a double click, two moderators) exactly one writes the document;
	 * the other gets self::APPLY_NOT_ACTIONABLE and writes nothing.
	 *
	 * @param object $suggestion      Suggestion row.
	 * @param string $changelog_entry Changelog description (falls back to the suggestion note).
	 * @param string $version_type    'major' | 'minor' | 'patch'.
	 * @param string $review_note     Reviewer note stored on the suggestion.
	 * @return string A Meta_Fields::SUBMIT_* outcome or self::APPLY_NOT_ACTIONABLE.
	 */
	protected function submit_suggestion_as_is( object $suggestion, string $changelog_entry, string $version_type, string $review_note ): string {
		// F3-01 — re-check here, not only in the caller. This method replaces
		// the whole post_content and stamps the compliance audit trail, and it
		// is reachable from a Moderation subclass on a path that never
		// passed through handle_apply_suggestion(). Authorization belongs with
		// the write, not only with the request that usually precedes it.
		// current_user_can() is memoised per request, so the duplicate check is
		// free.
		$this->require_can_edit_suggestion_target( $suggestion );

		$suggestion_id = (int) $suggestion->id;
		$claim         = \Dpma\Atomic::acquire( \Dpma\Edit_Suggestions::claim_name( $suggestion_id ), 0, self::APPLY_CLAIM_TTL );
		if ( null === $claim ) {
			return self::APPLY_NOT_ACTIONABLE; // Another request is applying it now.
		}

		try {
			// Re-read under the claim: the caller's row may predate a decision.
			$current = \Dpma\Edit_Suggestions::instance()->get_suggestion( $suggestion_id );
			if ( ! $current || ! $this->suggestion_is_actionable( $current ) ) {
				return self::APPLY_NOT_ACTIONABLE;
			}

			return $this->write_suggestion_as_is( $suggestion, $changelog_entry, $version_type, $review_note );
		} finally {
			\Dpma\Atomic::release( \Dpma\Edit_Suggestions::claim_name( $suggestion_id ), $claim );
		}
	}

	/**
	 * The write half of submit_suggestion_as_is(), run while its claim is held.
	 *
	 * @param object $suggestion      Suggestion row.
	 * @param string $changelog_entry Changelog description (falls back to the suggestion note).
	 * @param string $version_type    'major' | 'minor' | 'patch'.
	 * @param string $review_note     Reviewer note stored on the suggestion.
	 * @return string A Meta_Fields::SUBMIT_* outcome.
	 */
	private function write_suggestion_as_is( object $suggestion, string $changelog_entry, string $version_type, string $review_note ): string {
		$post_id = (int) $suggestion->document_id;
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return \Dpma\Meta_Fields::SUBMIT_FAILED;
		}

		$description = '' !== trim( $changelog_entry )
			? $changelog_entry
			: (string) $suggestion->suggestion_note;
		if ( '' === trim( $description ) ) {
			$description = __( 'Applied an approved edit suggestion.', 'dantian-policy-management' );
		}

		// F-03 — the moderator's review goes on the row first: a commit decides the
		// suggestion inside submit_version() (its `dpma_version_approved`), and a
		// held change is decided by the owner in a later request.
		$suggestions = \Dpma\Edit_Suggestions::instance();
		$suggestions->record_moderation( (int) $suggestion->id, get_current_user_id(), $review_note );

		$result = \Dpma\Meta_Fields::instance()->submit_version(
			$post_id,
			array(
				'type'          => $version_type,
				'description'   => $description,
				'author'        => (int) $suggestion->user_id,
				// PHP-B15 — links the version to the suggestion, so the owner's
				// decision finalises it (Edit_Suggestions::finalise_on_version_*).
				'suggestion_id' => (int) $suggestion->id,
				'content'       => array(
					'title'   => (string) $post->post_title,
					'content' => (string) $suggestion->suggested_content,
					'excerpt' => (string) $post->post_excerpt,
				),
			)
		);

		// Mark the suggestion approved only when the change actually went live.
		// dpma_suggestion_approved is a notification: the content is already
		// committed, and no listener may commit it again. A held change leaves
		// the suggestion pending until the owner decides (PHP-B15).
		if ( \Dpma\Meta_Fields::SUBMIT_COMMITTED === $result || \Dpma\Meta_Fields::SUBMIT_UNVERSIONED === $result ) {
			$suggestions->approve_suggestion( (int) $suggestion->id, get_current_user_id(), $review_note );
		} elseif ( \Dpma\Meta_Fields::SUBMIT_REFUSED === $result || \Dpma\Meta_Fields::SUBMIT_FAILED === $result ) {
			// Nothing was applied: the suggestion is back to unreviewed.
			$suggestions->record_moderation( (int) $suggestion->id, 0, '' );
		}

		return $result;
	}

	/**
	 * Render moderation page
	 *
	 * @since 1.0.0
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'dpma_approve_edits' ) ) {
			Refusal::deny( __( 'You do not have permission to access this page.', 'dantian-policy-management' ) );
		}

		$suggestions   = \Dpma\Edit_Suggestions::instance();
		$view          = Request::get_key( 'view', self::VIEWS, 'pending' );
		$suggestion_id = Request::get_id( 'suggestion' );

		// Handle admin notices
		$this->render_admin_notices();

		if ( $suggestion_id ) {
			$this->render_single_suggestion( $suggestion_id );
			return;
		}

		// PF-F14-8 — one grouped query instead of a COUNT(*) per tab. F-S5-02 — scoped
		// to the viewer, like the list under the tabs and the menu bubble: a delegated
		// reviewer is not told how many suggestions wait on documents they cannot open.
		$status_counts  = $suggestions->get_counts_by_status_for_viewer();
		$pending_count  = $status_counts['pending'];
		$approved_count = $status_counts['approved'];
		$rejected_count = $status_counts['rejected'];
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Edit Suggestions', 'dantian-policy-management' ); ?></h1>

			<ul class="subsubsub">
				<li>
					<a href="<?php echo esc_url( add_query_arg( 'view', 'pending', admin_url( 'admin.php?page=dpma-moderation' ) ) ); ?>" class="<?php echo esc_attr( 'pending' === $view ? 'current' : '' ); ?>" aria-current="<?php echo esc_attr( 'pending' === $view ? 'page' : 'false' ); ?>">
						<?php esc_html_e( 'Pending', 'dantian-policy-management' ); ?>
						<span class="count">(<?php echo esc_html( $pending_count ); ?>)</span>
					</a> |
				</li>
				<li>
					<a href="<?php echo esc_url( add_query_arg( 'view', 'approved', admin_url( 'admin.php?page=dpma-moderation' ) ) ); ?>" class="<?php echo esc_attr( 'approved' === $view ? 'current' : '' ); ?>" aria-current="<?php echo esc_attr( 'approved' === $view ? 'page' : 'false' ); ?>">
						<?php esc_html_e( 'Approved', 'dantian-policy-management' ); ?>
						<span class="count">(<?php echo esc_html( $approved_count ); ?>)</span>
					</a> |
				</li>
				<li>
					<a href="<?php echo esc_url( add_query_arg( 'view', 'rejected', admin_url( 'admin.php?page=dpma-moderation' ) ) ); ?>" class="<?php echo esc_attr( 'rejected' === $view ? 'current' : '' ); ?>" aria-current="<?php echo esc_attr( 'rejected' === $view ? 'page' : 'false' ); ?>">
						<?php esc_html_e( 'Rejected', 'dantian-policy-management' ); ?>
						<span class="count">(<?php echo esc_html( $rejected_count ); ?>)</span>
					</a> |
				</li>
				<li>
					<a href="<?php echo esc_url( add_query_arg( 'view', 'all', admin_url( 'admin.php?page=dpma-moderation' ) ) ); ?>" class="<?php echo esc_attr( 'all' === $view ? 'current' : '' ); ?>" aria-current="<?php echo esc_attr( 'all' === $view ? 'page' : 'false' ); ?>">
						<?php esc_html_e( 'All', 'dantian-policy-management' ); ?>
					</a>
				</li>
			</ul>

			<br class="clear">

			<?php $this->render_suggestions_list( $view, $status_counts ); ?>
		</div>
		<?php
	}

	/**
	 * Render admin notices
	 *
	 * @since 1.0.0
	 */
	protected function render_admin_notices(): void {
		$messages = array(
			'suggestion_approved'         => __( 'Suggestion has been approved.', 'dantian-policy-management' ),
			'suggestion_rejected'         => __( 'Suggestion has been rejected.', 'dantian-policy-management' ),
			'suggestion_applied'          => __( 'Suggestion has been applied and the document updated to a new version.', 'dantian-policy-management' ),
			'suggestion_applied_pending'  => $this->suggestion_applied_pending_text(),
			'confirm_overwrite_required'  => __( 'Please tick the confirmation box before using Apply As-Is — it replaces the entire document content.', 'dantian-policy-management' ),
			'pending_change_exists'       => __( 'Another change to this document is already awaiting approval. It must be approved or rejected before this suggestion can be applied.', 'dantian-policy-management' ),
			'not_actionable'              => __( 'This suggestion has already been decided, or is waiting for approval, so it can no longer be applied, approved or rejected.', 'dantian-policy-management' ),
			'staged_apply_in_progress'    => __( 'A suggestion is already being applied to this document in the editor. Finish it, or cancel it from the document\'s edit screen, before applying another.', 'dantian-policy-management' ),
			'error'                       => __( 'An error occurred. Please try again.', 'dantian-policy-management' ),
		);

		// Take only the outcomes this page renders; an unknown code is left to
		// expire (F3-12: it renders nothing).
		$notice = Redirect_Notice::take( 'dpma-moderation', array_keys( $messages ) );
		if ( null === $notice ) {
			return;
		}

		$message = $notice['code'];
		$type    = is_string( $notice['args']['type'] ?? null ) ? $notice['args']['type'] : 'info';

		// F3-12 — an unknown code must render NOTHING, not itself. The outcome now
		// travels in the reviewer's own one-shot notice rather than the URL, so no
		// link can put prose on the screen; the allow-list below still decides the
		// wording and drops a code it does not know.
		if ( ! isset( $messages[ $message ] ) ) {
			return;
		}

		$class = 'success' === $type ? 'notice-success' : ( 'error' === $type ? 'notice-error' : 'notice-info' );

		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $class ),
			esc_html( $messages[ $message ] )
		);
	}

	/**
	 * Render suggestions list
	 *
	 * @param string                 $view   Current view filter.
	 * @param array<string,int>|null $counts The viewer's counts per status when the caller has read them
	 *                                       (render_page() does, for its tabs), so the grouped query runs once
	 *                                       per request; null reads them here.
	 * @since 1.0.0
	 */
	protected function render_suggestions_list( string $view, ?array $counts = null ): void {
		$suggestions = \Dpma\Edit_Suggestions::instance();

		// Map view to status
		$status = $view === 'all' ? 'all' : $view;

		// F-S5-01 — page through the whole backlog, and scope the query to the
		// documents this viewer may read BEFORE the page is cut: filtering after a
		// fixed LIMIT hid a reviewer's own suggestions behind newer ones on other
		// people's documents. The totals are the viewer's own counts, so the pager
		// agrees with the tabs above it.
		$counts    ??= $suggestions->get_counts_by_status_for_viewer();
		$total       = 'all' === $status ? array_sum( $counts ) : (int) ( $counts[ $status ] ?? 0 );
		$total_pages = max( 1, (int) ceil( $total / self::LIST_PER_PAGE ) );
		$page        = min( max( 1, Request::get_id( 'paged' ) ), $total_pages );
		$items       = $suggestions->get_suggestions_by_status(
			$status,
			self::LIST_PER_PAGE,
			( $page - 1 ) * self::LIST_PER_PAGE,
			$suggestions->get_readable_document_ids_for_viewer()
		);

		// PF-F14-6 — the rows come from a raw JOIN that warms no post cache, yet each
		// row reads its document again (the edit_post check below, get_permalink(),
		// and up to three _dpma_pending_version reads). Prime the K distinct
		// documents once — posts + meta, no terms — instead of K x several queries.
		$dpma_document_ids = array_values(
			array_unique(
				array_filter(
					array_map( 'intval', wp_list_pluck( $items, 'document_id' ) )
				)
			)
		);
		if ( ! empty( $dpma_document_ids ) ) {
			_prime_post_caches( $dpma_document_ids, false, true );
		}

		// F03-04 — list only what the user could also open: the row shows the
		// document title and the submitter, so it is a read of the same object.
		// The query is already scoped (F-S5-01); this stays as the second line of defence.
		$items = array_values(
			array_filter(
				$items,
				fn( $item ) => $this->user_can_read_suggestion( $item )
			)
		);

		if ( empty( $items ) ) {
			$empty_messages = array(
				// UXR-013: name the feeder so the empty state teaches, not just
				// states. F-5: the audience was previously "Visitors", but
				// submission requires an authenticated user — only
				// wp_ajax_dpma_submit_suggestion is registered (no
				// wp_ajax_nopriv_ counterpart) and the control itself checks
				// is_user_logged_in() (class-edit-suggestions.php). The real
				// gate is user_can_suggest(): manage_options, OR a role the
				// admin has enabled for that document type. Wording matches
				// the existing "no roles configured" admin notice
				// (class-edit-suggestions.php
				// maybe_render_empty_role_matrix_notice()).
				// This is the feature-on-nothing-pending state; the page is
				// not reachable while the feature is off, so turning it on
				// happens in Settings.
				'pending'  => __( 'No pending suggestions. Administrators, or users whose role you\'ve enabled for suggestions on that document type, submit these using "Suggest an Edit" on document pages.', 'dantian-policy-management' ),
				'approved' => __( 'No approved suggestions.', 'dantian-policy-management' ),
				'rejected' => __( 'No rejected suggestions.', 'dantian-policy-management' ),
				'all'      => __( 'No suggestions found.', 'dantian-policy-management' ),
			);
			echo '<p>' . esc_html( $empty_messages[ $view ] ?? $empty_messages['all'] ) . '</p>';
			return;
		}
		?>
		<div class="dpma-admin-root">
		<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Edit suggestions', 'dantian-policy-management' ); ?>">
		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Submitted By', 'dantian-policy-management' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Date', 'dantian-policy-management' ); ?></th>
					<?php if ( $view !== 'pending' ) : ?>
						<th scope="col"><?php esc_html_e( 'Status', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Reviewed By', 'dantian-policy-management' ); ?></th>
					<?php endif; ?>
					<th scope="col"><?php esc_html_e( 'Note', 'dantian-policy-management' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'dantian-policy-management' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $items as $item ) : ?>
					<?php
					$dpma_row_awaiting = \Dpma\Edit_Suggestions::instance()->is_awaiting_owner( $item );
					$dpma_row_url      = add_query_arg(
						array(
							'page'       => 'dpma-moderation',
							'suggestion' => $item->id,
						),
						admin_url( 'admin.php' )
					);
					?>
					<tr>
						<td>
							<a href="<?php echo esc_url( get_permalink( $item->document_id ) ); ?>" target="_blank">
								<?php echo esc_html( $item->document_title ); ?>
							</a>
							<?php if ( $dpma_row_awaiting && 'pending' === $view ) : ?>
								<br><span class="dpma-status-badge dpma-status-pending dpma-status-awaiting-owner"><?php echo esc_html( $this->row_status_label( $item ) ); ?></span>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( $item->user_name ); ?></td>
						<td>
						<?php
							// created_at is stored UTC; render it in the site zone.
							echo esc_html( \Dpma\Clock::format_utc_for_site( (string) $item->created_at, '', (string) $item->created_at ) );
						?>
						</td>
						<?php if ( $view !== 'pending' ) : ?>
							<td>
								<span class="dpma-status-badge dpma-status-<?php echo esc_attr( $item->status ); ?><?php echo esc_attr( $dpma_row_awaiting ? ' dpma-status-awaiting-owner' : '' ); ?>">
									<?php echo esc_html( $this->row_status_label( $item ) ); ?>
								</span>
							</td>
							<td><?php echo esc_html( $item->reviewer_name ?: '—' ); ?></td>
						<?php endif; ?>
						<td><?php echo esc_html( wp_trim_words( $item->suggestion_note ?: $item->review_note, 10 ) ); ?></td>
						<td>
							<a href="<?php echo esc_url( $dpma_row_url ); ?>" class="button button-small">
								<?php echo esc_html( $this->row_action_label( $item ) ); ?>
							</a>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		</div>
		<?php
		$this->render_list_pagination( $view, $page, $total_pages, $total );
	}

	/**
	 * Core-style pagination under the suggestions list.
	 *
	 * Prints nothing for a single page. The links keep the current view, and the
	 * page number is read back through Request, which clamps it.
	 *
	 * @param string $view        Current view filter.
	 * @param int    $page        Current page (1-based).
	 * @param int    $total_pages Number of pages.
	 * @param int    $total       Number of suggestions in this view for the viewer.
	 */
	private function render_list_pagination( string $view, int $page, int $total_pages, int $total ): void {
		if ( $total_pages < 2 ) {
			return;
		}

		$links = paginate_links(
			array(
				'base'      => add_query_arg(
					array(
						'page'  => 'dpma-moderation',
						'view'  => $view,
						'paged' => '%#%',
					),
					admin_url( 'admin.php' )
				),
				'format'    => '',
				'current'   => $page,
				'total'     => $total_pages,
				'prev_text' => __( '&laquo; Previous', 'dantian-policy-management' ),
				'next_text' => __( 'Next &raquo;', 'dantian-policy-management' ),
			)
		);
		if ( ! is_string( $links ) || '' === $links ) {
			return;
		}
		?>
		<div class="tablenav bottom">
			<div class="tablenav-pages">
				<span class="displaying-num">
					<?php
					printf(
						/* translators: %s: number of suggestions in the list. */
						esc_html( _n( '%s suggestion', '%s suggestions', $total, 'dantian-policy-management' ) ),
						esc_html( number_format_i18n( $total ) )
					);
					?>
				</span>
				<?php echo wp_kses_post( $links ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Status label for a list row; matches the detail view (R-14).
	 *
	 * @param object $item Suggestion row.
	 * @return string
	 */
	public function row_status_label( object $item ): string {
		if ( \Dpma\Edit_Suggestions::instance()->is_awaiting_owner( $item ) ) {
			return __( 'Awaiting approval', 'dantian-policy-management' );
		}
		switch ( (string) $item->status ) {
			case 'pending':
				return __( 'Pending', 'dantian-policy-management' );
			case 'approved':
				return __( 'Approved', 'dantian-policy-management' );
			case 'rejected':
				return __( 'Rejected', 'dantian-policy-management' );
			default:
				// The column is ENUM('pending','approved','rejected'): any other value is invalid data.
				return __( 'Unknown', 'dantian-policy-management' );
		}
	}

	/**
	 * Row action label: "Review" only when the moderator can act (R-14).
	 *
	 * @param object $item Suggestion row.
	 * @return string
	 */
	public function row_action_label( object $item ): string {
		if ( 'pending' === $item->status && ! \Dpma\Edit_Suggestions::instance()->is_awaiting_owner( $item ) ) {
			return __( 'Review', 'dantian-policy-management' );
		}
		return __( 'View', 'dantian-policy-management' );
	}

	/**
	 * Render single suggestion for review
	 *
	 * @param int $suggestion_id Suggestion ID.
	 * @since 1.0.0
	 */
	protected function render_single_suggestion( int $suggestion_id ): void {
		$suggestions = \Dpma\Edit_Suggestions::instance();
		$suggestion  = $suggestions->get_suggestion( $suggestion_id );

		// F03-04 — the same answer for "missing" and "not yours to read", so the
		// screen is not an oracle for which suggestion IDs exist.
		if ( ! $suggestion || ! $this->user_can_read_suggestion( $suggestion ) ) {
			echo '<div class="wrap"><p>' . esc_html__( 'Suggestion not found.', 'dantian-policy-management' ) . '</p></div>';
			return;
		}

		$document         = get_post( $suggestion->document_id );
		$original_content = $document ? $document->post_content : '';
		$current_view     = Request::get_key( 'view', self::VIEWS, 'pending' );
		$back_url         = add_query_arg(
			array(
				'page' => 'dpma-moderation',
				'view' => $current_view,
			),
			admin_url( 'admin.php' )
		);
		?>
		<div class="wrap">
			<h1>
				<?php echo $suggestion->status === 'pending' ? esc_html__( 'Review Suggestion', 'dantian-policy-management' ) : esc_html__( 'View Suggestion', 'dantian-policy-management' ); ?>
				<a href="<?php echo esc_url( $back_url ); ?>" class="page-title-action">
					<?php esc_html_e( 'Back to List', 'dantian-policy-management' ); ?>
				</a>
			</h1>

			<div class="dpma-suggestion-meta dpma-admin-root">
				<p>
					<strong><?php esc_html_e( 'Document:', 'dantian-policy-management' ); ?></strong>
					<a href="<?php echo esc_url( get_permalink( $suggestion->document_id ) ); ?>" target="_blank">
						<?php echo esc_html( $suggestion->document_title ); ?>
					</a>
					|
					<a href="<?php echo esc_url( get_edit_post_link( $suggestion->document_id ) ); ?>">
						<?php esc_html_e( 'Edit Document', 'dantian-policy-management' ); ?>
					</a>
				</p>
				<p>
					<strong><?php esc_html_e( 'Submitted By:', 'dantian-policy-management' ); ?></strong>
					<?php echo esc_html( $suggestion->user_name ); ?> (<?php echo esc_html( $suggestion->user_email ); ?>)
				</p>
				<p>
					<strong><?php esc_html_e( 'Date:', 'dantian-policy-management' ); ?></strong>
					<?php
					echo esc_html( \Dpma\Clock::format_utc_for_site( (string) $suggestion->created_at, '', (string) $suggestion->created_at ) );
					?>
				</p>
				<?php if ( $suggestion->suggestion_note ) : ?>
					<p>
						<strong><?php esc_html_e( 'Submitter Note:', 'dantian-policy-management' ); ?></strong>
						<?php echo esc_html( $suggestion->suggestion_note ); ?>
					</p>
				<?php endif; ?>
				<?php
				// PHP-B15 — applied, and waiting for the document owner: not
				// actionable here, and not yet approved.
				$dpma_awaiting_owner = \Dpma\Edit_Suggestions::instance()->is_awaiting_owner( $suggestion );
				?>
				<p>
					<strong><?php esc_html_e( 'Status:', 'dantian-policy-management' ); ?></strong>
					<span class="dpma-status-badge dpma-status-<?php echo esc_attr( $suggestion->status ); ?>">
						<?php echo esc_html( $this->row_status_label( $suggestion ) ); ?>
					</span>
				</p>
				<?php
				/**
				 * Fires after the details of a suggestion on its review screen.
				 *
				 * Lets an extension add its own details about the suggestion (where
				 * it came from, what it was based on) beneath the document,
				 * submitter, date, note and status. Output is printed inside the
				 * details block; a listener escapes its own output.
				 *
				 * @since 1.0.0
				 *
				 * @param object $suggestion Suggestion row (id, document_id, user_id,
				 *                           status, suggested_content, ...).
				 */
				do_action( 'dpma_moderation_suggestion_details', $suggestion );
				?>
			</div>

			<?php if ( $suggestion->status === 'pending' && ! $dpma_awaiting_owner ) : ?>
				<!-- Comparison view for pending suggestions -->
				<div class="dpma-suggestion-compare dpma-admin-root">
					<div class="dpma-compare-column">
						<h3><?php esc_html_e( 'Current Content', 'dantian-policy-management' ); ?></h3>
						<div class="dpma-content-preview dpma-scroll-region" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Current Content', 'dantian-policy-management' ); ?>">
							<?php echo wp_kses_post( $original_content ); ?>
						</div>
					</div>
					<div class="dpma-compare-column">
						<h3><?php esc_html_e( 'Suggested Content', 'dantian-policy-management' ); ?></h3>
						<div class="dpma-content-preview dpma-scroll-region" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Suggested Content', 'dantian-policy-management' ); ?>">
							<?php echo wp_kses_post( $suggestion->suggested_content ); ?>
						</div>
					</div>
				</div>

				<?php $dpma_versioning_on = (bool) get_option( 'dpma_enable_versioning', true ); ?>
				<div class="dpma-moderation-actions dpma-admin-root">
					<h3><?php esc_html_e( 'Apply & Approve Suggestion', 'dantian-policy-management' ); ?></h3>
					<p class="description">
						<?php
						if ( $dpma_versioning_on ) {
							esc_html_e( 'Apply As-Is & Approve replaces the document content with the suggested content and records a new version. If the version-approval workflow is enabled and the document has an owner, the owner is asked to approve the new version before it is finalised. Choose Edit in Block Editor First to integrate the change by hand instead — the suggestion stays on screen in a panel for reference.', 'dantian-policy-management' );
						} else {
							esc_html_e( 'Apply As-Is & Approve replaces the document content with the suggested content. Versioning is turned off, so no version entry is recorded. Choose Edit in Block Editor First to integrate the change by hand instead — the suggestion stays on screen in a panel for reference.', 'dantian-policy-management' );
						}
						?>
					</p>

					<div class="dpma-apply-warning">
						<p>
							<span class="dashicons dashicons-warning" aria-hidden="true"></span>
							<strong><?php esc_html_e( 'Apply As-Is overwrites the whole document.', 'dantian-policy-management' ); ?></strong>
							<?php esc_html_e( 'The entire document content is replaced by the suggested content. If this suggestion is a partial edit, addition, or comment — not a complete replacement — choose “Edit in Block Editor First” and integrate it by hand instead.', 'dantian-policy-management' ); ?>
						</p>
					</div>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-apply-form">
						<input type="hidden" name="action" value="dpma_apply_suggestion">
						<input type="hidden" name="suggestion_id" value="<?php echo esc_attr( $suggestion->id ); ?>">
						<?php wp_nonce_field( 'dpma_apply_' . $suggestion->id ); ?>

						<?php if ( $dpma_versioning_on ) : ?>
						<div class="dpma-form-field">
							<label for="changelog_entry"><strong><?php esc_html_e( 'Changelog Entry:', 'dantian-policy-management' ); ?></strong></label>
							<textarea name="changelog_entry" id="changelog_entry" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'e.g., Updated section X based on user suggestion', 'dantian-policy-management' ); ?>"></textarea>
							<p class="description"><?php esc_html_e( 'Describe the change for the document changelog. This will be saved when you update the document.', 'dantian-policy-management' ); ?></p>
						</div>

						<div class="dpma-form-field">
							<label><strong><?php esc_html_e( 'Version Bump:', 'dantian-policy-management' ); ?></strong></label>
							<fieldset class="dpma-version-type-options">
								<label>
									<input type="radio" name="version_type" value="patch" checked>
									<?php esc_html_e( 'Patch', 'dantian-policy-management' ); ?>
									<span class="description"> — <?php esc_html_e( 'Small fixes, typos (e.g., 1.0.0 → 1.0.1)', 'dantian-policy-management' ); ?></span>
								</label><br>
								<label>
									<input type="radio" name="version_type" value="minor">
									<?php esc_html_e( 'Minor', 'dantian-policy-management' ); ?>
									<span class="description"> — <?php esc_html_e( 'New sections, updates (e.g., 1.0.0 → 1.1.0)', 'dantian-policy-management' ); ?></span>
								</label><br>
								<label>
									<input type="radio" name="version_type" value="major">
									<?php esc_html_e( 'Major', 'dantian-policy-management' ); ?>
									<span class="description"> — <?php esc_html_e( 'Rewrites, policy changes (e.g., 1.0.0 → 2.0.0)', 'dantian-policy-management' ); ?></span>
								</label>
							</fieldset>
						</div>
						<?php else : ?>
						<p class="description dpma-versioning-off-note">
							<?php esc_html_e( 'Versioning is turned off, so no changelog entry or version bump is recorded for this change.', 'dantian-policy-management' ); ?>
						</p>
						<?php endif; ?>

						<div class="dpma-form-field">
							<label for="apply_note"><strong><?php esc_html_e( 'Review Note (optional):', 'dantian-policy-management' ); ?></strong></label>
							<textarea name="review_note" id="apply_note" rows="2" class="large-text"></textarea>
						</div>

						<label class="dpma-apply-confirm">
							<input type="checkbox" name="confirm_overwrite" id="dpma-apply-confirm-asis" value="1">
							<?php esc_html_e( 'I understand that Apply As-Is replaces the entire document content with the suggested content.', 'dantian-policy-management' ); ?>
						</label>

						<button type="submit" name="apply_mode" value="asis" class="button button-primary button-large dpma-btn-icon" data-dpma-requires-confirm="dpma-apply-confirm-asis">
							<span class="dashicons dashicons-yes" aria-hidden="true"></span>
							<?php esc_html_e( 'Apply As-Is & Approve', 'dantian-policy-management' ); ?>
						</button>
						<button type="submit" name="apply_mode" value="editor" class="button button-secondary button-large dpma-btn-icon">
							<span class="dashicons dashicons-edit" aria-hidden="true"></span>
							<?php esc_html_e( 'Edit in Block Editor First…', 'dantian-policy-management' ); ?>
						</button>
					</form>

					<hr class="dpma-u-my-32">

					<h3><?php esc_html_e( 'Or Take Other Action', 'dantian-policy-management' ); ?></h3>
					
					<div class="dpma-action-forms">
						<?php $this->render_approve_only_form( $suggestion ); ?>

						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-reject-form">
							<input type="hidden" name="action" value="dpma_reject_suggestion">
							<input type="hidden" name="suggestion_id" value="<?php echo esc_attr( $suggestion->id ); ?>">
							<?php wp_nonce_field( 'dpma_moderate_' . $suggestion->id ); ?>
							
							<label for="reject_note"><?php esc_html_e( 'Reason for rejection:', 'dantian-policy-management' ); ?></label>
							<textarea name="review_note" id="reject_note" rows="2" class="large-text"></textarea>
							
							<button type="submit" class="button">
								<?php esc_html_e( 'Reject', 'dantian-policy-management' ); ?>
							</button>
						</form>
					</div>
				</div>
			<?php else : ?>
				<?php if ( $dpma_awaiting_owner ) : ?>
					<div class="notice notice-info inline"><p><?php esc_html_e( 'This suggestion has been applied and is waiting for approval. It goes live, and is marked approved, when the new version is approved; if it is rejected, it is marked rejected with the reason given.', 'dantian-policy-management' ); ?></p></div>
				<?php endif; ?>
				<!-- Read-only view for processed suggestions -->
				<div class="dpma-suggestion-compare dpma-admin-root">
					<div class="dpma-compare-column">
						<h3><?php esc_html_e( 'Current Content', 'dantian-policy-management' ); ?></h3>
						<div class="dpma-content-preview dpma-scroll-region" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Current Content', 'dantian-policy-management' ); ?>">
							<?php echo wp_kses_post( $original_content ); ?>
						</div>
					</div>
					<div class="dpma-compare-column">
						<h3><?php esc_html_e( 'Suggested Content', 'dantian-policy-management' ); ?></h3>
						<div class="dpma-content-preview dpma-scroll-region" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Suggested Content', 'dantian-policy-management' ); ?>">
							<?php echo wp_kses_post( $suggestion->suggested_content ); ?>
						</div>
					</div>
				</div>

				<div class="dpma-suggestion-status-details dpma-admin-root">
					<h3><?php esc_html_e( 'Review Details', 'dantian-policy-management' ); ?></h3>
					<?php if ( $suggestion->reviewed_at ) : ?>
						<p>
							<strong><?php esc_html_e( 'Reviewed:', 'dantian-policy-management' ); ?></strong>
							<?php
							echo esc_html( \Dpma\Clock::format_utc_for_site( (string) $suggestion->reviewed_at, '', (string) $suggestion->reviewed_at ) );
							?>
						</p>
					<?php endif; ?>
					<?php
					if ( $suggestion->reviewed_by ) :
						$reviewer = get_userdata( $suggestion->reviewed_by );
						?>
						<p>
							<strong><?php esc_html_e( 'Reviewed By:', 'dantian-policy-management' ); ?></strong>
							<?php echo esc_html( $reviewer ? $reviewer->display_name : __( 'Unknown', 'dantian-policy-management' ) ); ?>
						</p>
					<?php endif; ?>
					<?php if ( $suggestion->review_note ) : ?>
						<p>
							<strong><?php esc_html_e( 'Review Note:', 'dantian-policy-management' ); ?></strong>
							<?php echo esc_html( $suggestion->review_note ); ?>
						</p>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the "Approve Only (No Content Change)" form of the review screen.
	 *
	 * @since 1.0.0
	 *
	 * @param object $suggestion Suggestion row.
	 */
	protected function render_approve_only_form( object $suggestion ): void {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-approve-form">
			<input type="hidden" name="action" value="dpma_approve_suggestion">
			<input type="hidden" name="suggestion_id" value="<?php echo esc_attr( $suggestion->id ); ?>">
			<?php wp_nonce_field( 'dpma_moderate_' . $suggestion->id ); ?>

			<label for="approve_note"><?php esc_html_e( 'Note (optional):', 'dantian-policy-management' ); ?></label>
			<textarea name="review_note" id="approve_note" rows="2" class="large-text"></textarea>

			<button type="submit" class="button button-secondary">
				<?php esc_html_e( 'Approve Only (No Content Change)', 'dantian-policy-management' ); ?>
			</button>
		</form>
		<?php
	}
}
