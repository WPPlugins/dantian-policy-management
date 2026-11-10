<?php
/**
 * Edit Suggestions Manager
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Edit_Suggestions
 *
 * Handles the moderated edit suggestion system.
 */
class Edit_Suggestions {

	/**
	 * `source_type` of a suggestion a person wrote (the column default).
	 *
	 * @var string
	 */
	public const SOURCE_USER = 'user';

	/**
	 * Suggestion-matrix key of the "Other (no type)" row (C3, 2026-10-25).
	 *
	 * A document with no Document Type is its own bucket of the
	 * `dpma_doctype_suggestion_roles` matrix: the roles on this row may suggest on
	 * untyped documents, and only this row decides for them. Declared on
	 * Content_Keys, which the settings sanitizer and the wizard also read; its
	 * label is Content_Keys::untyped_label().
	 *
	 * @var string
	 */
	public const UNTYPED_KEY = Content_Keys::UNTYPED_DOCUMENT_TYPE;

	/**
	 * Admin-ajax and admin-post action of the suggestion form (F-S8-03).
	 *
	 * The store posts the form to admin-ajax under this action; without
	 * JavaScript the same form posts to admin-post.php under it.
	 *
	 * @var string
	 */
	public const SUBMIT_ACTION = 'dpma_submit_suggestion';

	/**
	 * Query var that renders the suggestion form inline and open (F-S8-03).
	 *
	 * The "Suggest an Edit" trigger is a link to the document with this var set,
	 * so without JavaScript following it shows the form on the page; the store
	 * cancels the navigation and opens the dialog instead.
	 *
	 * @var string
	 */
	public const FORM_QUERY_VAR = 'dpma_suggest';

	/**
	 * How long an editor-mode apply stays completable after it was staged, in
	 * seconds (F-S5-04): the reviewer has this long to integrate the suggestion
	 * and save.
	 *
	 * @since 1.0.0
	 */
	public const STAGED_APPLY_LIFETIME = 3600;

	/**
	 * Singleton instance
	 *
	 * @var Edit_Suggestions|null
	 */
	private static ?Edit_Suggestions $instance = null;

	/**
	 * Database table name
	 *
	 * @var string
	 */
	private string $table_name;

	/**
	 * Get singleton instance
	 *
	 * @return Edit_Suggestions
	 */
	public static function instance(): Edit_Suggestions {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		global $wpdb;
		$this->table_name = $wpdb->prefix . 'dpma_edit_suggestions';

		if ( Feature_Flags::is_suggestions_enabled() ) {
			add_action( 'wp_ajax_dpma_submit_suggestion', array( $this, 'handle_submit_suggestion' ) );
			// F-S8-03 — the no-JS post of the same form, and a session that ended
			// between rendering the form and sending it.
			add_action( 'admin_post_dpma_submit_suggestion', array( $this, 'handle_submit_suggestion_post' ) );
			add_action( 'admin_post_nopriv_dpma_submit_suggestion', array( $this, 'handle_submit_suggestion_logged_out' ) );
			add_filter( 'query_vars', array( $this, 'register_query_vars' ) );
			add_action( 'admin_notices', array( $this, 'maybe_render_empty_role_matrix_notice' ) );
		}

		// Note: approval fires the dpma_suggestion_approved action (see
		// approve_suggestion()). It is a NOTIFICATION, fired after the change is
		// live (or the suggestion was approved without a content change) — it
		// must never commit content: the change has already been committed
		// through Meta_Fields::submit_version(), and a listener that commits
		// again records the version twice (C-02).

		// PHP-B15 — a suggestion applied while its change waits for the owner
		// stays pending until the owner decides. Registered regardless of the
		// suggestions toggle: a held suggestion must still be finalised if the
		// feature is switched off in the meantime.
		add_action( 'dpma_version_approved', array( $this, 'finalise_on_version_approved' ), 10, 2 );
		add_action( 'dpma_version_rejected', array( $this, 'finalise_on_version_rejected' ), 10, 3 );

		// PV-F-S13-01 — a decided suggestion takes its staged copy with it, however
		// it was decided. Registered regardless of the suggestions toggle, like the
		// two above.
		add_action( 'dpma_suggestion_approved', array( __CLASS__, 'forget_decided_copy' ), 10, 2 );
		add_action( 'dpma_suggestion_rejected', array( __CLASS__, 'forget_decided_copy' ), 10, 2 );

		// F-S17-01 — each user's cached menu-bubble count is keyed on a generation:
		// a suggestion created or decided makes every one stale. Fired right after
		// the global count is dropped in create / approve / reject, so a decision
		// reaches the cache however it was made. Registered regardless of the
		// suggestions toggle: a decision while the feature is off still moves the
		// count.
		foreach ( array( 'dpma_suggestion_created', 'dpma_suggestion_approved', 'dpma_suggestion_rejected' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'flush_viewer_counts' ), 10, 0 );
		}

		// FREE-H2 — a permanently deleted document takes its suggestions with it,
		// so none outlives the document as an orphan the counts include and the
		// list cannot show. before_delete_post, not deleted_post: the post type is
		// read from the live row. Trash does not cascade (it is reversible).
		// Registered regardless of the suggestions toggle: a document deleted
		// while the feature is off must not leave rows behind.
		add_action( 'before_delete_post', array( __CLASS__, 'delete_document_suggestions' ), 10, 2 );
	}

	/**
	 * Delete every suggestion (all statuses) on a document being permanently deleted.
	 *
	 * The document's changelog and snapshots go with it, so a suggestion on it
	 * serves no governance purpose and only keeps user-authored content and a
	 * dead title (data minimisation). Its staged copy is post meta and goes with
	 * the post. Hooked to `before_delete_post`.
	 *
	 * @since 1.0.0
	 *
	 * @param int|string    $post_id Post ID.
	 * @param \WP_Post|null $post    Post being deleted (passed since WP 5.5).
	 * @return void
	 */
	public static function delete_document_suggestions( $post_id, $post = null ): void {
		$post_id = (int) $post_id;
		$type    = $post instanceof \WP_Post ? $post->post_type : get_post_type( $post_id );
		if ( $post_id <= 0 || Content_Keys::document() !== $type ) {
			return;
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write on a plugin-owned custom table (document_status_idx prefix); the cached counts it changes are dropped below.
		$wpdb->delete( $wpdb->prefix . 'dpma_edit_suggestions', array( 'document_id' => $post_id ), array( '%d' ) );

		self::clear_staged_apply_record( $post_id );
		self::flush_counts();
	}

	/**
	 * Drop the cached pending counts: the global menu-bubble count and every
	 * reviewer's per-viewer count.
	 *
	 * @return void
	 */
	private static function flush_counts(): void {
		delete_transient( 'dpma_pending_suggestion_count' );
		self::flush_viewer_counts();
	}

	/**
	 * A version that came from a suggestion was approved: approve the suggestion.
	 *
	 * F-03 — the suggestion's review is the moderator's who applied it, recorded on
	 * the row before the version was submitted (record_moderation()), on the
	 * immediate commit (this runs inside submit_version()) and on the owner's later
	 * decision alike. The version's approver stays on its changelog entry; it
	 * stands in as the reviewer only for a row that records none.
	 *
	 * @param int   $post_id Document ID.
	 * @param array $entry   The approved changelog entry.
	 */
	public function finalise_on_version_approved( $post_id, $entry ): void {
		$suggestion_id = is_array( $entry ) ? (int) ( $entry['suggestion_id'] ?? 0 ) : 0;
		if ( $suggestion_id <= 0 ) {
			return;
		}

		$row      = $this->get_suggestion( $suggestion_id );
		$reviewer = $row ? (int) ( $row->reviewed_by ?? 0 ) : 0;
		$this->approve_suggestion(
			$suggestion_id,
			$reviewer > 0 ? $reviewer : (int) ( $entry['approved_by'] ?? 0 ),
			$row ? (string) ( $row->review_note ?? '' ) : ''
		);
	}

	/**
	 * The owner rejected a version that came from a suggestion: reject it, with
	 * the owner's reason, so the suggester hears the real outcome once.
	 *
	 * @param int    $post_id Document ID.
	 * @param array  $entry   The rejected pending entry.
	 * @param string $reason  Rejection reason.
	 */
	public function finalise_on_version_rejected( $post_id, $entry, $reason = '' ): void {
		$suggestion_id = is_array( $entry ) ? (int) ( $entry['suggestion_id'] ?? 0 ) : 0;
		if ( $suggestion_id > 0 ) {
			// F15-01 — an emailed-link rejection runs with no user; the entry names
			// who decided.
			$reviewer = (int) ( $entry['rejected_by'] ?? 0 );
			$this->reject_suggestion( $suggestion_id, $reviewer > 0 ? $reviewer : get_current_user_id(), (string) $reason );
		}
	}

	/**
	 * Whether a pending suggestion has been applied and is waiting for the
	 * document owner — derived from the document's pending version, so no new
	 * status value is needed (PHP-B15).
	 *
	 * @param object $suggestion Suggestion row (id, document_id, status).
	 * @return bool
	 */
	public function is_awaiting_owner( object $suggestion ): bool {
		if ( 'pending' !== ( $suggestion->status ?? '' ) ) {
			return false;
		}
		$pending = get_post_meta( (int) ( $suggestion->document_id ?? 0 ), '_dpma_pending_version', true );
		return is_array( $pending ) && (int) ( $pending['suggestion_id'] ?? 0 ) === (int) ( $suggestion->id ?? 0 );
	}

	/**
	 * R5: Edit Suggestions is enabled but no per-document-type role matrix has
	 * been configured — user_can_suggest() then allows only administrators,
	 * silently, with no cue to the staff who were told they could suggest.
	 * Setup_Wizard::save_step_features() now seeds the matrix from the
	 * wizard's Audience selection when both are available, but that can't
	 * cover every path: the Audience step may have had no roles selected, or
	 * the feature may have been switched on later via Settings → Features
	 * without the wizard ever running. Warn the admin so the gap is visible.
	 */
	public function maybe_render_empty_role_matrix_notice(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// W2 — scope to the screens where the gap is actually fixable: the
		// plugin's own Settings screen and the document edit screen. Without
		// this, the warning rendered on every wp-admin page indefinitely — it was
		// the only one of Free's nine admin_notices callbacks with no screen gate.
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}

		$document_cpt            = Content_Keys::document();
		$is_document_edit_screen = $document_cpt === $screen->post_type;
		$is_settings_screen      = Plugin::is_admin_page( $screen->id, 'dpma-settings' );

		if ( ! $is_document_edit_screen && ! $is_settings_screen ) {
			return;
		}

		if ( ! empty( get_option( 'dpma_doctype_suggestion_roles', array() ) ) ) {
			return;
		}

		if ( get_user_meta( get_current_user_id(), Privacy_Registry::USER_META_DISMISSED_NOTICE_PREFIX . Privacy_Registry::site_scoped_notice_key( 'suggestion_roles' ), true ) ) {
			return;
		}

		// This notice prints on every screen of the documents post type (the list
		// and taxonomy screens as well as the editor), but the handler that saves its
		// dismissal (initNoticeDismiss() in dpma-admin) is otherwise enqueued only on
		// the editor and the plugin's own screens. Load it wherever the notice itself
		// prints, so a click on the dismiss button is always persisted.
		Plugin::enqueue_module( 'dpma-admin' );

		$location = self::roles_settings_location();
		// no-js-exempt: core's common.js adds the dismiss button to an is-dismissible notice; without JS there is no dismiss control and the notice stays until its link's setting is filled.
		printf(
			'<div class="notice notice-warning is-dismissible" data-dpma-dismiss-key="suggestion_roles" data-nonce="%s"><p>%s</p></div>',
			esc_attr( wp_create_nonce( 'dpma_dismiss_notice' ) ),
			wp_kses_post(
				sprintf(
					/* translators: %s: link to the Settings screen where the suggestion roles are configured (by default "Settings → Features") */
					__( 'Edit Suggestions is enabled, but no roles are configured for any document type — only administrators can currently suggest edits. Choose which roles can suggest under %s.', 'dantian-policy-management' ),
					'<a href="' . esc_url( $location['url'] ) . '">' . esc_html( $location['label'] ) . '</a>'
				)
			)
		);
	}

	/**
	 * Where the per-document-type suggestion roles grid is configured.
	 *
	 * The grid renders on Settings → Features, so the "no suggestion roles
	 * configured" notice links there.
	 *
	 * @return array{url:string,label:string} Link target and visible link text.
	 */
	public static function roles_settings_location(): array {
		return array(
			'url'   => admin_url( 'admin.php?page=dpma-settings&tab=features' ),
			'label' => __( 'Settings → Features', 'dantian-policy-management' ),
		);
	}

	/**
	 * Handle suggestion submission (admin-ajax, from the dpma/suggest store).
	 *
	 * Checks the nonce, then runs {@see submit_gate()} and {@see file_reserved()},
	 * the implementation the no-JS post ({@see handle_submit_suggestion_post()})
	 * shares. The checks run cheapest first (F-S24-03, F-S26-01): the gate decides
	 * sign-in, permission, a coarse bound on the posted body and the sender's rate
	 * without touching the content, and only a request that clears it has its
	 * content read, and so pays for the wp_kses_post() parse. An oversized or
	 * flooding sender cannot make the server parse what it will refuse.
	 */
	public function handle_submit_suggestion(): void {
		if ( ! check_ajax_referer( 'dpma_suggestion_nonce', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'dantian-policy-management' ) ), 403 );
		}

		$document_id = isset( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;

		$code = $this->submit_gate( $document_id, self::posted_bytes() > self::max_posted_bytes() );
		if ( '' === $code ) {
			// Sanitised at the read (wporg D1), and read only past the gate.
			$content = isset( $_POST['content'] ) && is_string( $_POST['content'] ) ? wp_kses_post( wp_unslash( $_POST['content'] ) ) : '';
			$note    = isset( $_POST['note'] ) && is_string( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
			$result  = $this->file_reserved( $document_id, $content, $note );
		} else {
			$result = self::submit_outcome( $code );
		}

		if ( $result['ok'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		}

		wp_send_json_error( array( 'message' => $result['message'] ), self::refusal_status( $result['code'] ) );
	}

	/**
	 * The HTTP status a refused AJAX submission answers with (Obs C-O1,
	 * 2026-11-09 advanced-smoke fix review).
	 *
	 * `denied` stays one status for every reason the gate refuses a document
	 * (a draft, a Form, another type, one the user may not view), as it is one
	 * message. A code not listed (a failed write) keeps the default.
	 *
	 * @param string $code submit_gate() / file_reserved() code.
	 * @return int|null
	 */
	private static function refusal_status( string $code ): ?int {
		$statuses = array(
			'logged_out'     => 403,
			'denied'         => 403,
			'missing'        => 400,
			'too_large'      => 413,
			'note_too_large' => 413,
			'rate_limited'   => 429,
		);

		return $statuses[ $code ] ?? null;
	}

	/**
	 * Handle the suggestion form posted without JavaScript (admin-post, F-S8-03).
	 *
	 * Same nonce, same {@see submit_gate()} and {@see file_reserved()} as the
	 * admin-ajax path, in the same order (the content is read past the gate). The outcome
	 * is kept as a server-side notice code ({@see Redirect_Notice}) for the
	 * document's form, which prints it on the next render; a refused or failed
	 * suggestion returns to the form shown inline, a filed one to the document.
	 */
	public function handle_submit_suggestion_post(): void {
		check_admin_referer( 'dpma_suggestion_nonce', 'nonce' );

		$document_id = isset( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;

		$code    = $this->submit_gate( $document_id, self::posted_bytes() > self::max_posted_bytes() );
		$content = '';
		$note    = '';
		// Sanitised at the read (wporg D1), and read only past the gate — or for a
		// rate-limited reader, whose draft is kept so it can be sent again once the
		// window ends (S1-07). That body is already bounded: the size gate runs
		// before the rate gate.
		if ( '' === $code || 'rate_limited' === $code ) {
			$content = isset( $_POST['content'] ) && is_string( $_POST['content'] ) ? wp_kses_post( wp_unslash( $_POST['content'] ) ) : '';
			$note    = isset( $_POST['note'] ) && is_string( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '';
		}
		$result = '' === $code ? $this->file_reserved( $document_id, $content, $note ) : self::submit_outcome( $code );

		if ( $document_id > 0 ) {
			Redirect_Notice::queue(
				self::notice_screen( $document_id ),
				$result['code'],
				$result['ok'] ? array() : self::draft_args( $content, $note, $result['code'] )
			);
		}

		$back = wp_get_referer();
		if ( ! $back && $this->may_suggest_on( $document_id ) ) {
			$back = get_permalink( $document_id );
			// The preview sends no Referer (F22-07), and an approver's form came from it.
			if ( $this->is_approver_of_waiting_change( $document_id ) ) {
				$back = add_query_arg( 'dpma_preview_version', '1', (string) $back );
			}
		}
		if ( ! $back ) {
			$back = home_url( '/' );
		}

		$back = remove_query_arg( self::FORM_QUERY_VAR, $back );
		if ( ! $result['ok'] ) {
			$back = add_query_arg( self::FORM_QUERY_VAR, '1', $back );
		}

		wp_safe_redirect( $back . '#dpma-suggest-result' );
		exit;
	}

	/**
	 * The no-JS form posted after the session ended: send the visitor to log in,
	 * then back to the page they posted from. Nothing is written.
	 */
	public function handle_submit_suggestion_logged_out(): void {
		$back = wp_get_referer();
		wp_safe_redirect( wp_login_url( $back ? $back : home_url( '/' ) ) );
		exit;
	}

	/**
	 * Register {@see self::FORM_QUERY_VAR} so the render reads it through
	 * get_query_var() (F-S8-03).
	 *
	 * @param mixed $vars Public query vars.
	 * @return mixed
	 */
	public function register_query_vars( $vars ) {
		if ( is_array( $vars ) ) {
			$vars[] = self::FORM_QUERY_VAR;
		}
		return $vars;
	}

	/**
	 * The checks a submission passes before its content is looked at, cheapest
	 * first; the last one reserves the sender's rate unit.
	 *
	 * @param int  $document_id Document the suggestion is for.
	 * @param bool $too_large   Whether the request is already known to be over the size cap.
	 * @return string Refusal code, or '' when the request may go on (a unit is then reserved).
	 */
	private function submit_gate( int $document_id, bool $too_large ): string {
		if ( ! is_user_logged_in() ) {
			return 'logged_out';
		}

		if ( $document_id <= 0 ) {
			return 'missing';
		}

		// F6-RESIDUAL: authorise against the submitted document, not `global $post`
		// (which is null on admin-ajax.php and previously denied every non-admin).
		// F-S18-02: with the affordance's own rule — an in-force document of the
		// configured type, not a Form, that the user may view (F2-001) and holds a
		// suggestion role for. One generic refusal for every case, so the endpoint
		// cannot be used to learn which IDs are drafts, Forms or other types.
		if ( ! $this->may_suggest_on( $document_id ) ) {
			return 'denied';
		}

		if ( $too_large ) {
			return 'too_large';
		}

		// F2-002 — abuse guard: cap suggestions per user per window so a
		// role-holder cannot flood the suggestions table / moderation queue.
		// F-S24-03: a Dpma\Atomic fixed-window counter (the check-and-count is one
		// step under a mutex; the window never slides), the same primitive the
		// reminder and notification caps use. Generous cap — this is abuse
		// prevention, not a limit on normal use.
		return Atomic::reserve( self::rate_key(), 1, 20, 10 * MINUTE_IN_SECONDS ) ? '' : 'rate_limited';
	}

	/**
	 * File a suggestion that has passed {@see submit_gate()}: the checks on the
	 * text that would be stored, then the insert. The rate unit the gate reserved
	 * is given back when nothing is filed.
	 *
	 * @param int    $document_id Document the suggestion is for.
	 * @param string $content     Filtered content.
	 * @param string $note        Sanitised note.
	 * @return array{ok: bool, code: string, message: string}
	 */
	private function file_reserved( int $document_id, string $content, string $note ): array {
		if ( '' === $content ) {
			$code = 'missing';
		} elseif ( strlen( $content ) > self::max_content_bytes() ) {
			// S3-4: hard size cap on suggestion content (B8-5). A 5MB suggestion
			// bloats the custom table and strains the moderation UI. Checked on the
			// filtered text: kses can grow it (entity normalisation).
			$code = 'too_large';
		} elseif ( strlen( $note ) > self::max_note_bytes() ) {
			// F-S26-03: the note has its own cap, checked on the sanitised note, so
			// it neither fails the insert nor bloats the no-JS draft.
			$code = 'note_too_large';
		} else {
			$code = $this->create_suggestion( $document_id, get_current_user_id(), $content, $note ) ? 'submitted' : 'failed';
		}

		// A unit reserved for a request that filed nothing is not a suggestion made.
		if ( 'submitted' !== $code ) {
			Atomic::give_back( self::rate_key(), 1 );
		}

		return self::submit_outcome( $code );
	}

	/**
	 * Size of the request body as the client declared it, in bytes (0 when it
	 * declared none, as a chunked request does; post_max_size then stays the cap).
	 *
	 * @return int
	 */
	private static function posted_bytes(): int {
		return isset( $_SERVER['CONTENT_LENGTH'] ) ? absint( wp_unslash( $_SERVER['CONTENT_LENGTH'] ) ) : 0;
	}

	/**
	 * Largest request body the submit handlers read, in bytes: a coarse bound
	 * that refuses an oversized post before its content is parsed. URL encoding
	 * can triple every byte, and the other fields need room, so it is three times
	 * the content and note caps plus slack; the exact caps are checked on the
	 * filtered text.
	 *
	 * @return int
	 */
	private static function max_posted_bytes(): int {
		return 3 * ( self::max_content_bytes() + self::max_note_bytes() ) + 8192;
	}

	/**
	 * Transient key of the current user's suggestion rate counter.
	 *
	 * @return string
	 */
	private static function rate_key(): string {
		return 'dpma_sugg_rl_' . get_current_user_id();
	}

	/**
	 * The outcome array for a code.
	 *
	 * @param string $code Outcome code.
	 * @return array{ok: bool, code: string, message: string}
	 */
	private static function submit_outcome( string $code ): array {
		return array(
			'ok'      => 'submitted' === $code,
			'code'    => $code,
			'message' => self::submit_message( $code ),
		);
	}

	/**
	 * Largest suggestion accepted, in bytes (filterable).
	 *
	 * @return int
	 */
	private static function max_content_bytes(): int {
		return (int) apply_filters( 'dpma_suggestion_max_content_bytes', 65536 );
	}

	/**
	 * Largest suggestion note accepted, in bytes (filterable).
	 *
	 * The form also prints it as the note textarea's maxlength. That is a client
	 * hint only (it counts characters, the cap counts bytes): the server checks
	 * the cap on the sanitised note.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	private static function max_note_bytes(): int {
		/**
		 * Filters the largest suggestion note accepted, in bytes.
		 *
		 * @since 1.0.0
		 *
		 * @param int $bytes Cap in bytes. Default 4096.
		 */
		return (int) apply_filters( 'dpma_suggestion_max_note_bytes', 4096 );
	}

	/**
	 * Wording of a submit outcome — the allow-list of codes the submit handlers
	 * answer with and the no-JS notice prints. An unknown code reads as ''.
	 *
	 * @param string $code Outcome code.
	 * @return string
	 */
	private static function submit_message( string $code ): string {
		switch ( $code ) {
			case 'submitted':
				return __( 'Your suggestion has been submitted for review.', 'dantian-policy-management' );
			case 'logged_out':
				return __( 'You must be logged in to submit suggestions.', 'dantian-policy-management' );
			case 'missing':
				return __( 'Document ID and content are required.', 'dantian-policy-management' );
			case 'denied':
				return __( 'You do not have permission to submit suggestions.', 'dantian-policy-management' );
			case 'too_large':
				return sprintf(
					/* translators: %d: max size in KB */
					__( 'Suggestion content exceeds the maximum size of %d KB. Please trim your changes and submit in smaller sections.', 'dantian-policy-management' ),
					self::max_content_bytes() / 1024
				);
			case 'note_too_large':
				return sprintf(
					/* translators: %d: max size in KB */
					__( 'The note exceeds the maximum size of %d KB. Please shorten it.', 'dantian-policy-management' ),
					self::max_note_bytes() / 1024
				);
			case 'rate_limited':
				return __( 'You are submitting suggestions too quickly. Please wait a few minutes and try again.', 'dantian-policy-management' );
			case 'failed':
				return __( 'Failed to submit suggestion.', 'dantian-policy-management' );
		}

		return '';
	}

	/**
	 * What to carry back to the form when a no-JS submission is refused.
	 *
	 * The form re-renders after the redirect, and an empty textarea would throw
	 * away a long suggestion the reader cannot get back. The draft is the reader's
	 * own text, handed back to the same reader through their {@see Redirect_Notice}
	 * row: held for the notice's five minutes, read once, erased with the user.
	 * Nothing is kept for a refusal the reader cannot fix by editing (signed out,
	 * not permitted), for an empty form, or for a draft whose content or note is
	 * beyond twice its size cap (the row rides along with the user's meta).
	 *
	 * @param string $content Suggestion content as read (escaped when printed back).
	 * @param string $note    Sanitised note.
	 * @param string $code    Refusal code, one of {@see submit_message()}'s.
	 * @return array<string, mixed> Notice args: `draft` => array( content, note ), or none.
	 */
	private static function draft_args( string $content, string $note, string $code ): array {
		if ( in_array( $code, array( 'logged_out', 'denied' ), true ) ) {
			return array();
		}
		if ( ( '' === $content && '' === $note ) || strlen( $content ) > 2 * self::max_content_bytes() || strlen( $note ) > 2 * self::max_note_bytes() ) {
			return array();
		}

		return array(
			'draft' => array(
				'content' => $content,
				'note'    => $note,
			),
		);
	}

	/**
	 * The draft a returned notice carries, as the two textarea values.
	 *
	 * @param array<string, mixed> $args Args of the notice taken from {@see Redirect_Notice::take()}.
	 * @return array{content: string, note: string}
	 */
	private static function draft_from_args( array $args ): array {
		$draft = is_array( $args['draft'] ?? null ) ? $args['draft'] : array();

		return array(
			'content' => isset( $draft['content'] ) && is_string( $draft['content'] ) ? $draft['content'] : '',
			'note'    => isset( $draft['note'] ) && is_string( $draft['note'] ) ? $draft['note'] : '',
		);
	}

	/**
	 * Redirect_Notice screen of a document's suggestion form.
	 *
	 * @param int $document_id Document ID.
	 * @return string
	 */
	private static function notice_screen( int $document_id ): string {
		return 'suggest_' . $document_id;
	}

	/**
	 * Create a new suggestion
	 *
	 * The one write path for the suggestions table: it inserts the row, drops the
	 * pending-count cache and fires `dpma_suggestion_created`.
	 *
	 * @param int    $document_id Document ID.
	 * @param int    $user_id     User ID.
	 * @param string $content     Suggested content.
	 * @param string $note        Suggestion note.
	 * @return int|false
	 */
	public function create_suggestion( int $document_id, int $user_id, string $content, string $note = '' ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Direct insert into a plugin-owned custom table; nothing to cache on a write.
		$result = $wpdb->insert(
			$this->table_name,
			array(
				'document_id'       => $document_id,
				'user_id'           => $user_id,
				'suggested_content' => $content,
				'suggestion_note'   => $note,
				'status'            => 'pending',
				'created_at'        => current_time( 'mysql', true ),
				'source_type'       => self::SOURCE_USER,
			),
			array( '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		if ( $result ) {
			$suggestion_id = $wpdb->insert_id;
			// PERF-01: a new pending suggestion invalidates the get_pending_count() cache.
			delete_transient( 'dpma_pending_suggestion_count' );
			do_action( 'dpma_suggestion_created', $suggestion_id, $document_id, $user_id );
			return $suggestion_id;
		}

		return false;
	}

	/**
	 * Get suggestion by ID
	 *
	 * @param int $suggestion_id Suggestion ID.
	 * @return object|null
	 */
	public function get_suggestion( int $suggestion_id ): ?object {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on plugin-owned custom table; not object-cacheable.
		$result = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT s.*, u.display_name as user_name, u.user_email, p.post_title as document_title
                FROM %i s
                LEFT JOIN %i u ON s.user_id = u.ID
                LEFT JOIN %i p ON s.document_id = p.ID
                WHERE s.id = %d',
				$this->table_name,
				$wpdb->users,
				$wpdb->posts,
				$suggestion_id
			)
		);

		return $result ?: null;
	}

	/**
	 * The pending suggestions of several documents in one query, grouped by document.
	 *
	 * For a batch reader such as the staged-copy retention sweep: only the columns
	 * that decide whether a staged copy still belongs to a pending suggestion, and
	 * no users JOIN. A document with no pending suggestion has no key.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $document_ids Document IDs.
	 * @return array<int, object[]> Rows (id, document_id, suggested_content) keyed by document ID.
	 */
	public function get_pending_by_documents( array $document_ids ): array {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $document_ids ) ) ) );
		if ( array() === $ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table; table via %i, status and document IDs bound via prepare() placeholders. Not object-cacheable: read once per page of a daily sweep.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, document_id, suggested_content FROM %i WHERE status = %s AND document_id IN ( ' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' )',
				array_merge( array( $this->table_name, 'pending' ), $ids )
			)
		);

		$by_document = array();
		foreach ( (array) $rows as $row ) {
			$by_document[ (int) $row->document_id ][] = $row;
		}
		return $by_document;
	}

	/**
	 * Name of the per-suggestion claim (a Dpma\Atomic mutex) held while a
	 * suggestion's content is applied, so two concurrent applies cannot both
	 * write the document (F-S18-01).
	 *
	 * @since 1.0.0
	 *
	 * @param int $suggestion_id Suggestion ID.
	 * @return string
	 */
	public static function claim_name( int $suggestion_id ): string {
		return 'suggestion|' . $suggestion_id;
	}

	/**
	 * Delete the copy of a suggestion staged on a document for the editor.
	 *
	 * Applying a suggestion in the editor copies its text, its note and its ID
	 * onto the document (Admin\Moderation::handle_apply_suggestion()); this is
	 * the one place that copy is removed, so every path removes all of it.
	 *
	 * @since 1.0.0
	 *
	 * @param int $document_id Document ID.
	 */
	public static function delete_staged_copy( int $document_id ): void {
		delete_post_meta( $document_id, Privacy_Registry::META_PENDING_SUGGESTION );
		delete_post_meta( $document_id, Privacy_Registry::META_PENDING_SUGGESTION_NOTE );
		delete_post_meta( $document_id, Privacy_Registry::META_PENDING_SUGGESTION_ID );
		self::clear_staged_apply_record( $document_id );
	}

	/**
	 * The record of an editor-mode apply staged on a document, while it is live.
	 *
	 * F-S6-01 — the record (which suggestion, which reviewer, their changelog entry,
	 * version type and review note) is what the save completes. It is post meta, not
	 * a transient: an object cache may evict a transient at any time, which silently
	 * turned the reviewer's save into an ordinary edit. The one-hour lifetime
	 * (STAGED_APPLY_LIFETIME) is enforced here, from the time it was staged, and the
	 * daily retention sweep deletes a lapsed record (Cron::reap_lapsed_apply_records()).
	 *
	 * F-S6-02 — the one guarded reader: every caller gets the same shape, with the
	 * IDs as integers, whatever was stored.
	 *
	 * @since 1.0.0
	 *
	 * @param int $document_id Document ID.
	 * @return array{suggestion_id:int,document_id:int,user_id:int,changelog_entry:string,version_type:string,review_note:string}|null
	 *         Null when there is none, or it has lapsed.
	 */
	public static function staged_apply_record( int $document_id ): ?array {
		if ( $document_id <= 0 ) {
			return null;
		}

		$stored = get_post_meta( $document_id, Privacy_Registry::META_PENDING_APPLY, true );
		if ( ! is_array( $stored ) ) {
			return null;
		}

		return self::apply_record_lapsed( $stored ) ? null : self::shape_apply_record( $stored );
	}

	/**
	 * Whether a user's apply on a document lapsed before they saved it.
	 *
	 * The record is still stored (the daily sweep has not reached it) but is past its
	 * lifetime, so the save was not completed as the suggestion's: the editor is told.
	 *
	 * @since 1.0.0
	 *
	 * @param int $document_id Document ID.
	 * @param int $user_id     User who would have staged it.
	 * @return bool
	 */
	public static function staged_apply_lapsed_for( int $document_id, int $user_id ): bool {
		if ( $document_id <= 0 || $user_id <= 0 ) {
			return false;
		}

		$stored = get_post_meta( $document_id, Privacy_Registry::META_PENDING_APPLY, true );
		return is_array( $stored )
			&& self::apply_record_lapsed( $stored )
			&& $user_id === self::shape_apply_record( $stored )['user_id'];
	}

	/**
	 * Stage (or refresh) the apply record on a document.
	 *
	 * Every write restarts the lifetime, as re-setting the transient did.
	 *
	 * @since 1.0.0
	 *
	 * @param int                  $document_id Document ID.
	 * @param array<string, mixed> $record      suggestion_id, user_id, changelog_entry, version_type, review_note.
	 * @return void
	 */
	public static function save_staged_apply_record( int $document_id, array $record ): void {
		if ( $document_id <= 0 ) {
			return;
		}

		$value                = self::shape_apply_record( $record );
		$value['document_id'] = $document_id;
		$value['staged_at']   = time();

		// update_post_meta() unslashes what it is given; the changelog and note are
		// already unslashed, so they are slashed on the way in to keep their backslashes.
		update_post_meta( $document_id, Privacy_Registry::META_PENDING_APPLY, wp_slash( $value ) );
	}

	/**
	 * Remove the apply record from a document.
	 *
	 * @since 1.0.0
	 *
	 * @param int $document_id Document ID.
	 * @return void
	 */
	public static function clear_staged_apply_record( int $document_id ): void {
		if ( $document_id <= 0 ) {
			return;
		}

		delete_post_meta( $document_id, Privacy_Registry::META_PENDING_APPLY );
	}

	/**
	 * Whether a stored apply record is past its lifetime.
	 *
	 * A record without a usable `staged_at` cannot show it is live, so it has lapsed.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $stored The stored post-meta value.
	 * @return bool
	 */
	public static function apply_record_lapsed( mixed $stored ): bool {
		if ( ! is_array( $stored ) || ! isset( $stored['staged_at'] ) || ! is_numeric( $stored['staged_at'] ) ) {
			return true;
		}

		$age = time() - (int) $stored['staged_at'];
		return $age < 0 || $age >= self::STAGED_APPLY_LIFETIME;
	}

	/**
	 * The apply record in its one shape: IDs as integers, text as strings.
	 *
	 * @param array<mixed> $raw Stored record.
	 * @return array{suggestion_id:int,document_id:int,user_id:int,changelog_entry:string,version_type:string,review_note:string}
	 */
	private static function shape_apply_record( array $raw ): array {
		$text = static fn( string $key, string $fallback = '' ): string => isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : $fallback;
		$id   = static fn( string $key ): int => isset( $raw[ $key ] ) && is_numeric( $raw[ $key ] ) ? (int) $raw[ $key ] : 0;

		return array(
			'suggestion_id'   => $id( 'suggestion_id' ),
			'document_id'     => $id( 'document_id' ),
			'user_id'         => $id( 'user_id' ),
			'changelog_entry' => $text( 'changelog_entry' ),
			'version_type'    => $text( 'version_type', 'patch' ),
			'review_note'     => $text( 'review_note' ),
		);
	}

	/**
	 * Whether the copy staged on a document belongs to a suggestion.
	 *
	 * Matched by the suggestion ID stored with the copy; a copy with no ID
	 * belongs to no suggestion.
	 *
	 * @since 1.0.0
	 *
	 * @param int $document_id   Document ID.
	 * @param int $suggestion_id Suggestion ID.
	 * @return bool
	 */
	public static function staged_copy_is( int $document_id, int $suggestion_id ): bool {
		$staged_id = (int) get_post_meta( $document_id, Privacy_Registry::META_PENDING_SUGGESTION_ID, true );
		return $staged_id > 0 && $staged_id === $suggestion_id;
	}

	/**
	 * Actions: dpma_suggestion_approved, dpma_suggestion_rejected. PV-F-S13-01 —
	 * a suggestion was decided: remove its staged copy, and the editor apply in
	 * progress that would finish it.
	 *
	 * The copy's lifetime is the suggestion's, not the editor session's. Another
	 * suggestion staged on the same document is left alone.
	 *
	 * @since 1.0.0
	 *
	 * @param int|mixed    $suggestion_id Suggestion ID.
	 * @param object|mixed $suggestion    Suggestion row (document_id, suggested_content).
	 */
	public static function forget_decided_copy( $suggestion_id, $suggestion = null ): void {
		$suggestion_id = (int) $suggestion_id;
		$document_id   = is_object( $suggestion ) ? (int) ( $suggestion->document_id ?? 0 ) : 0;
		if ( $suggestion_id <= 0 || $document_id <= 0 ) {
			return;
		}
		$pending_edit = self::staged_apply_record( $document_id );
		if ( null !== $pending_edit && $pending_edit['suggestion_id'] === $suggestion_id ) {
			self::clear_staged_apply_record( $document_id );
		}

		if ( self::staged_copy_is( $document_id, $suggestion_id ) ) {
			self::delete_staged_copy( $document_id );
		}
	}

	/**
	 * Move one suggestion row out of 'pending' to `$status`.
	 *
	 * F-S18-01 — the transition is guarded by the write: the WHERE names
	 * status 'pending', so only the request whose UPDATE moves the row decided
	 * it. A second request updates 0 rows.
	 *
	 * @param int    $suggestion_id Suggestion ID.
	 * @param string $status        'approved' or 'rejected'.
	 * @param int    $reviewer_id   Reviewer user ID.
	 * @param string $note          Review note.
	 * @return int|false Rows changed, or false on a database error.
	 */
	private function decide_pending_row( int $suggestion_id, string $status, int $reviewer_id, string $note ) {
		return $this->update_pending_row(
			$suggestion_id,
			array(
				'status'      => $status,
				'reviewed_at' => current_time( 'mysql', true ),
				'reviewed_by' => $reviewer_id,
				'review_note' => $note,
			),
			array( '%s', '%s', '%d', '%s' )
		);
	}

	/**
	 * Record who is applying a pending suggestion, and their note, before its
	 * version is submitted (F-03).
	 *
	 * The suggestion is not decided by this: it stays `pending` and `reviewed_at`
	 * stays empty, which is what marks it undecided (status is the decision flag).
	 * The version's approval then finalises it with this review
	 * (finalise_on_version_approved()), whether that happens inside the submit or
	 * when the document owner decides a held change later. A reviewer of 0 clears
	 * the record, for an apply that wrote nothing.
	 *
	 * @param int    $suggestion_id Suggestion ID.
	 * @param int    $reviewer_id   The moderator applying it (0 = none).
	 * @param string $note          Their review note.
	 * @return bool Whether a pending row was updated.
	 */
	public function record_moderation( int $suggestion_id, int $reviewer_id, string $note ): bool {
		$data = $reviewer_id > 0
			? array(
				'reviewed_by' => $reviewer_id,
				'review_note' => $note,
			)
			: array(
				'reviewed_by' => null,
				'review_note' => null,
			);

		return 1 === $this->update_pending_row( $suggestion_id, $data, array( '%d', '%s' ) );
	}

	/**
	 * Update one suggestion row while it is still 'pending'.
	 *
	 * The WHERE names status 'pending', so a row another request has decided is
	 * left alone (F-S18-01).
	 *
	 * @param int                  $suggestion_id Suggestion ID.
	 * @param array<string, mixed> $data          Columns to write (a null value writes NULL).
	 * @param string[]             $format        Formats of $data, in order.
	 * @return int|false Rows changed, or false on a database error.
	 */
	private function update_pending_row( int $suggestion_id, array $data, array $format ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Conditional update of one row of the plugin-owned dpma_edit_suggestions table (the WHERE is the pending-state guard); no core API writes a custom table, and a write has nothing to cache.
		return $wpdb->update(
			$this->table_name,
			$data,
			array(
				'id'     => $suggestion_id,
				'status' => 'pending',
			),
			$format,
			array( '%d', '%s' )
		);
	}

	/**
	 * Approve a suggestion
	 *
	 * Returns true only for the request that moved the row out of 'pending'.
	 *
	 * @param int    $suggestion_id Suggestion ID.
	 * @param int    $reviewer_id   Reviewer user ID.
	 * @param string $note          Review note.
	 * @return bool
	 */
	public function approve_suggestion( int $suggestion_id, int $reviewer_id, string $note = '' ): bool {
		$suggestion = $this->get_suggestion( $suggestion_id );
		if ( ! $suggestion || $suggestion->status !== 'pending' ) {
			return false;
		}

		$result = $this->decide_pending_row( $suggestion_id, 'approved', $reviewer_id, $note );

		// 0 rows changed = another request decided it first: report failure
		// and fire nothing (no second email, no approved → rejected flip).
		if ( 1 === $result ) {
			// Attach updated fields so the decision hook sees the reviewer note.
			$suggestion->status      = 'approved';
			$suggestion->reviewed_by = $reviewer_id;
			$suggestion->review_note = $note;
			// PERF-01: an approved suggestion leaves the pending set; invalidate the count cache.
			delete_transient( 'dpma_pending_suggestion_count' );
			/**
			 * Fires after a suggestion is approved. A notification only: when the
			 * approval applied content, that change is already live (or held for
			 * the owner) and its version recorded — never commit content from
			 * this hook.
			 *
			 * @param int    $suggestion_id Suggestion ID.
			 * @param object $suggestion    Suggestion row (status, reviewer and note updated).
			 * @param int    $reviewer_id   Reviewer user ID.
			 */
			do_action( 'dpma_suggestion_approved', $suggestion_id, $suggestion, $reviewer_id );
			return true;
		}

		return false;
	}

	/**
	 * Reject a suggestion
	 *
	 * Returns true only for the request that moved the row out of 'pending'.
	 *
	 * @param int    $suggestion_id Suggestion ID.
	 * @param int    $reviewer_id   Reviewer user ID.
	 * @param string $note          Review note.
	 * @return bool
	 */
	public function reject_suggestion( int $suggestion_id, int $reviewer_id, string $note = '' ): bool {
		$suggestion = $this->get_suggestion( $suggestion_id );
		if ( ! $suggestion || $suggestion->status !== 'pending' ) {
			return false;
		}

		$result = $this->decide_pending_row( $suggestion_id, 'rejected', $reviewer_id, $note );

		// 0 rows changed = another request decided it first: report failure
		// and fire nothing (no second email, no approved → rejected flip).
		if ( 1 === $result ) {
			// Attach updated fields so the decision hook sees the reviewer note.
			$suggestion->status      = 'rejected';
			$suggestion->reviewed_by = $reviewer_id;
			$suggestion->review_note = $note;
			// PERF-01: a rejected suggestion leaves the pending set; invalidate the count cache.
			delete_transient( 'dpma_pending_suggestion_count' );
			do_action( 'dpma_suggestion_rejected', $suggestion_id, $suggestion, $reviewer_id );
			return true;
		}

		return false;
	}

	/**
	 * Get pending count
	 *
	 * PERF-01: this drives the "awaiting-mod" menu bubble rendered in
	 * Admin::add_menu_pages() on the admin_menu hook — i.e. on EVERY wp-admin
	 * page load, not just Moderation screens. Cache it in a short-lived
	 * transient (same shape as the RF-P1-fixed sibling,
	 * Pending_Approvals::get_pending_count()) so the COUNT(*) does not fire on
	 * unrelated admin screens. Invalidated on create/approve/reject above.
	 *
	 * @return int
	 */
	public function get_pending_count(): int {
		global $wpdb;

		$cached = get_transient( 'dpma_pending_suggestion_count' );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		// This count is cached in a transient, read above and written below. The NoCaching
		// sniff looks only for wp_cache_get() and wp_cache_set(), so it still reports the line.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table; the result IS cached in the dpma_pending_suggestion_count transient read above and written below. Plugin Check's NoCaching check only recognises wp_cache_*, hence the suppression.
		$count = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT COUNT(*) FROM %i s INNER JOIN %i p ON p.ID = s.document_id WHERE s.status = %s', $this->table_name, $wpdb->posts, 'pending' )
		);

		set_transient( 'dpma_pending_suggestion_count', $count, 5 * MINUTE_IN_SECONDS );

		return $count;
	}

	/**
	 * Per-request cache of the viewer-scoped scans, keyed by the status filter ('' = every status).
	 *
	 * @var array<string,array{counts:array<string,int>,documents:array<int,int>}>
	 */
	private array $viewer_scans = array();

	/**
	 * Option holding the viewer-count generation (an integer).
	 *
	 * Every user's cached bubble count records the generation it was computed
	 * under, so one write by flush_viewer_counts() makes all of them stale
	 * without listing users.
	 *
	 * @var string
	 */
	private const VIEWER_COUNT_GEN_OPTION = 'dpma_sugg_viewer_gen';

	/**
	 * Transient name prefix of a user's cached bubble count; the user ID follows
	 * (see viewer_count_key()).
	 *
	 * @var string
	 */
	private const VIEWER_COUNT_PREFIX = 'dpma_sugg_viewer_count_';

	/**
	 * How long a user's cached bubble count is kept, in seconds.
	 *
	 * @var int
	 */
	private const VIEWER_COUNT_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * This request's bubble count for the current user, once known.
	 *
	 * @var int|null
	 */
	private ?int $viewer_pending_count = null;

	/**
	 * The transient name of a user's cached bubble count.
	 *
	 * One fixed row per user (F-S35-02). The generation is in the value, not the
	 * name: a bump makes the stored value a miss and the next recompute overwrites
	 * the same row, so no row is orphaned however many bumps pass between a
	 * reviewer's visits, and the name can be primed in a batch before the
	 * generation is known.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private static function viewer_count_key( int $user_id ): string {
		return self::VIEWER_COUNT_PREFIX . $user_id;
	}

	/**
	 * The cached bubble count of a user, when it was computed under $generation.
	 *
	 * @param int $user_id    User ID.
	 * @param int $generation Current viewer-count generation.
	 * @return int|null The count, or null on a miss or a superseded generation.
	 */
	private static function read_cached_viewer_count( int $user_id, int $generation ): ?int {
		$cached = get_transient( self::viewer_count_key( $user_id ) );

		if ( is_array( $cached ) && isset( $cached['g'], $cached['n'] ) && (int) $cached['g'] === $generation ) {
			return (int) $cached['n'];
		}

		return null;
	}

	/**
	 * Make every user's cached bubble count stale.
	 *
	 * Runs wherever the pending set changes: hooked to dpma_suggestion_created,
	 * dpma_suggestion_approved and dpma_suggestion_rejected, which fire right after
	 * the global count is dropped.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function flush_viewer_counts(): void {
		// Not autoloaded: written on every suggestion event, read only when the
		// menu bubble is computed.
		update_option( self::VIEWER_COUNT_GEN_OPTION, (int) get_option( self::VIEWER_COUNT_GEN_OPTION, 0 ) + 1, false );
	}

	/**
	 * Drop one user's cached bubble count.
	 *
	 * The count depends on what the user may edit, so a role change makes it
	 * stale. Hooked to set_user_role / add_user_role / remove_user_role.
	 *
	 * @since 1.0.0
	 *
	 * @param int|string $user_id User ID.
	 * @return void
	 */
	public static function forget_viewer_count( $user_id ): void {
		delete_transient( self::viewer_count_key( (int) $user_id ) );
	}

	/**
	 * Drop a user's cached bubble count when their personal data is erased.
	 *
	 * The cached row has the user ID in its name, so it goes with the person
	 * (PV-F-S33-02). Hooked to `dpma_personal_data_erased`, which passes the store
	 * and the user ID; user ID 0 is a purge or a retention sweep that names nobody.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $store_id Store id (unused).
	 * @param mixed $user_id  The person whose data was erased, or 0.
	 * @return void
	 */
	public static function forget_erased_viewer_count( $store_id, $user_id = 0 ): void {
		if ( (int) $user_id > 0 ) {
			self::forget_viewer_count( (int) $user_id );
		}
	}

	/**
	 * Whether the current user may read a suggestion (and so see it counted or listed).
	 *
	 * F03-04 — a suggestion row discloses its document's title and, when opened,
	 * the document's full current content, so reading it is gated no more loosely
	 * than editing the document: `edit_post` on the target, through
	 * map_meta_cap. The one rule behind the moderation list and single view
	 * ({@see \Dpma\Admin\Moderation::user_can_read_suggestion()}) and the menu
	 * bubble's count ({@see self::get_pending_count_for_viewer()}), so they
	 * cannot disagree.
	 *
	 * @since 1.0.0
	 *
	 * @param object $suggestion Suggestion row (document_id).
	 * @return bool
	 */
	public static function viewer_can_read( object $suggestion ): bool {
		$document_id = (int) ( $suggestion->document_id ?? 0 );

		return $document_id > 0 && current_user_can( 'edit_post', $document_id );
	}

	/**
	 * Pending-suggestion count the way the moderation list shows it to the current user.
	 *
	 * The "Edit Suggestions" menu bubble used the global count, so a reviewer
	 * holding `dpma_approve_edits` who may edit none of the suggested documents
	 * (and so sees an empty list) was told how many suggestions were waiting on
	 * other people's documents. An administrator sees the whole list and gets
	 * the global, cached count; anyone else gets the number of pending
	 * suggestions that pass the list's own read rule.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public function get_pending_count_for_viewer(): int {
		if ( current_user_can( 'manage_options' ) ) {
			return $this->get_pending_count();
		}

		if ( null === $this->viewer_pending_count ) {
			// A viewer's count is a subset of the global one, so an empty queue is empty
			// for them too: answer without the per-document scan or a stored value.
			if ( 0 === $this->get_pending_count() ) {
				return 0;
			}

			// F-S17-01 — the bubble is computed on every admin page, and this scan
			// reads every document that has a suggestion; hold the result per user.
			// Only this count is held: the moderation screen scans fresh.
			// The generation is read before the scan and stored with its result, so a
			// bump that lands during the scan leaves a value the next read treats as
			// stale (F-S35-02).
			$user_id    = get_current_user_id();
			$generation = (int) get_option( self::VIEWER_COUNT_GEN_OPTION, 0 );
			$cached     = self::read_cached_viewer_count( $user_id, $generation );
			if ( null !== $cached ) {
				$this->viewer_pending_count = $cached;
				return $this->viewer_pending_count;
			}

			$this->viewer_pending_count = $this->scan_for_viewer( 'pending' )['counts']['pending'];
			set_transient(
				self::viewer_count_key( $user_id ),
				array(
					'g' => $generation,
					'n' => $this->viewer_pending_count,
				),
				self::VIEWER_COUNT_TTL
			);
		}

		return $this->viewer_pending_count;
	}

	/**
	 * Suggestion counts per status the way the moderation list shows them to the current user.
	 *
	 * The Moderation tabs counted every suggestion on the site while the list under
	 * them, and the menu bubble, showed only the ones on documents the viewer may
	 * read (F-S5-02). An administrator sees everything and gets the global grouped
	 * count; anyone else gets the counts of the suggestions that pass
	 * {@see self::viewer_can_read()}.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string,int> Status => count; pending, approved and rejected are always present.
	 */
	public function get_counts_by_status_for_viewer(): array {
		if ( current_user_can( 'manage_options' ) ) {
			return $this->get_counts_by_status();
		}

		return $this->scan_for_viewer( '' )['counts'];
	}

	/**
	 * The documents whose suggestions the current user may read, for scoping a list query.
	 *
	 * Reading a suggestion is decided per document ({@see self::viewer_can_read()}),
	 * so the list asks the database only for those documents instead of fetching a
	 * page and discarding rows afterwards, which hid a reviewer's own suggestions
	 * behind newer ones on other people's documents (F-S5-01).
	 *
	 * @since 1.0.0
	 *
	 * @return array<int,int>|null Document IDs that have at least one suggestion and
	 *                             that the user may read; null for an administrator
	 *                             (no scope, the whole table).
	 */
	public function get_readable_document_ids_for_viewer(): ?array {
		if ( current_user_can( 'manage_options' ) ) {
			return null;
		}

		return $this->scan_for_viewer( '' )['documents'];
	}

	/**
	 * Count suggestions per status on the documents the current user may read.
	 *
	 * One aggregate row per (document, status), so the numbers are exact however
	 * long the backlog is (the read rule decides per document, not per suggestion)
	 * and the result is bounded by the number of documents that have a suggestion.
	 * Memoised per request, per status filter.
	 *
	 * @param string $status 'pending' | 'approved' | 'rejected' to scan one status; '' for all.
	 * @return array{counts:array<string,int>,documents:array<int,int>}
	 */
	private function scan_for_viewer( string $status ): array {
		if ( isset( $this->viewer_scans[ $status ] ) ) {
			return $this->viewer_scans[ $status ];
		}

		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Static prepare() string, table via %i, the optional status bound; plugin-owned custom table. The result is viewer-dependent, so it is memoised per request in $viewer_scans rather than in a shared cache.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.document_id, s.status, COUNT(*) AS n FROM %i s INNER JOIN %i p ON p.ID = s.document_id WHERE ( '' = %s OR s.status = %s ) GROUP BY s.document_id, s.status",
				$this->table_name,
				$wpdb->posts,
				$status,
				$status
			)
		);

		$per_document = array();
		foreach ( (array) $rows as $row ) {
			$document_id = (int) ( $row->document_id ?? 0 );
			if ( $document_id > 0 ) {
				$per_document[ $document_id ][ (string) ( $row->status ?? '' ) ] = (int) ( $row->n ?? 0 );
			}
		}

		// edit_post maps through each document's author, status and type: load
		// the distinct documents in one query, not one per row.
		if ( array() !== $per_document ) {
			_prime_post_caches( array_keys( $per_document ), false, false );
		}

		$counts    = array(
			'pending'  => 0,
			'approved' => 0,
			'rejected' => 0,
		);
		$documents = array();
		foreach ( $per_document as $document_id => $by_status ) {
			if ( ! self::viewer_can_read( (object) array( 'document_id' => $document_id ) ) ) {
				continue;
			}
			$documents[] = $document_id;
			foreach ( $by_status as $row_status => $n ) {
				$counts[ $row_status ] = ( $counts[ $row_status ] ?? 0 ) + $n;
			}
		}

		$this->viewer_scans[ $status ] = array(
			'counts'    => $counts,
			'documents' => $documents,
		);

		return $this->viewer_scans[ $status ];
	}

	/**
	 * Get suggestions by status
	 *
	 * The rows are list rows: every short column plus the user, document and
	 * reviewer names, but not `suggested_content` (a LONGTEXT body the list never
	 * shows). Read one suggestion's body through {@see self::get_suggestion()}.
	 *
	 * @param string              $status       Status filter (pending, approved, rejected, all).
	 * @param int                 $limit        Limit results (the page size).
	 * @param int                 $offset       Rows to skip (the start of the page).
	 * @param array<int,int>|null $document_ids Only suggestions on these documents; null for no scope.
	 *                                          An empty array reads nothing. Applied before the LIMIT, so a
	 *                                          viewer's page is made of rows they may read (F-S5-01).
	 * @return array
	 */
	public function get_suggestions_by_status( string $status = 'all', int $limit = 50, int $offset = 0, ?array $document_ids = null ): array {
		global $wpdb;

		if ( array() === $document_ids ) {
			return array();
		}

		// An unknown status reads as 'all', as it always has.
		if ( ! in_array( $status, array( 'pending', 'approved', 'rejected' ), true ) ) {
			$status = 'all';
		}

		// One statement for every shape: the status test and the document scope are
		// switched by a bound flag, so an unscoped call carries a single dummy slot.
		// The posts INNER JOIN is the scope every count shares: a row whose document
		// is gone is neither listed nor counted (FREE-H2).
		$scoped = null !== $document_ids;
		$ids    = $scoped ? array_values( array_map( 'intval', $document_ids ) ) : array( 0 );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table; not object-cacheable.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.id, s.document_id, s.user_id, s.status, s.suggestion_note, s.review_note,
                        s.reviewed_by, s.created_at,
                        u.display_name as user_name, p.post_title as document_title,
                        r.display_name as reviewer_name
                FROM %i s
                LEFT JOIN %i u ON s.user_id = u.ID
                INNER JOIN %i p ON p.ID = s.document_id
                LEFT JOIN %i r ON s.reviewed_by = r.ID
                WHERE ( 'all' = %s OR s.status = %s )
                AND ( 0 = %d OR s.document_id IN ( " . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ' ) )
                ORDER BY s.created_at DESC
                LIMIT %d OFFSET %d',
				...array_merge(
					array( $this->table_name, $wpdb->users, $wpdb->posts, $wpdb->users, $status, $status, $scoped ? 1 : 0 ),
					$ids,
					array( $limit, $offset )
				)
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$results = $results ?: array();

		// is_awaiting_owner() reads each row's document `_dpma_pending_version` (up
		// to three times per row on the Moderation list). The JOIN above only carries
		// the title, so prime the distinct documents' post meta in one query and every
		// per-row read is a cache hit, for any renderer of that list alike.
		$document_ids = array_values(
			array_unique(
				array_filter(
					array_map( static fn( $row ): int => (int) ( $row->document_id ?? 0 ), $results )
				)
			)
		);
		if ( array() !== $document_ids ) {
			update_meta_cache( 'post', $document_ids );
		}

		return $results;
	}

	/**
	 * Suggestion counts for every status in one grouped query.
	 *
	 * The moderation tabs show a count per status; counting one status at a time
	 * was a COUNT(*) per tab. This reads them together (status_idx covers the
	 * GROUP BY) and always returns the three known statuses, 0 where there is no row.
	 * Like every count here it INNER JOINs the posts table, the list's own scope, so
	 * a suggestion whose document is gone is never counted without being listed
	 * (FREE-H2).
	 *
	 * @since 1.0.0
	 * @return array<string,int> Status => count; pending, approved and rejected are always present.
	 */
	public function get_counts_by_status(): array {
		global $wpdb;

		$counts = array(
			'pending'  => 0,
			'approved' => 0,
			'rejected' => 0,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Static prepare() string, table via %i; plugin-owned custom table, read once per moderation page view.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT s.status, COUNT(*) AS total FROM %i s INNER JOIN %i p ON p.ID = s.document_id GROUP BY s.status', $this->table_name, $wpdb->posts )
		);

		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row->status ] = (int) $row->total;
		}

		return $counts;
	}

	/**
	 * Whether the suggest-edit affordance can render for the current visitor on a document.
	 *
	 * The single predicate behind both the card (render_suggest_card(), built while
	 * the document template renders) and the stylesheet enqueue
	 * (Plugin::enqueue_frontend_assets(), in `<head>`, long before the template
	 * renders). The request-shape guards that only exist inside the content loop
	 * (main query, in the loop, the queried post is the one being filtered) stay
	 * with the document template; everything about WHO sees a card lives here, so
	 * the two can never disagree.
	 *
	 * Assumes the feature is switched on: the template asks for the card only when
	 * `dpma_enable_suggestions` is, so callers outside it check the option
	 * themselves.
	 *
	 * @since 1.0.0
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	public function can_render_suggest( int $post_id ): bool {
		if ( $post_id <= 0 || ! is_user_logged_in() ) {
			return false;
		}

		return $this->may_suggest_on( $post_id );
	}

	/**
	 * Whether the current user may suggest an edit to this post — the one
	 * "who may suggest on what" rule behind the affordance
	 * ({@see can_render_suggest()}) and the write
	 * ({@see handle_submit_suggestion()}), so the two cannot disagree (F-S18-02).
	 *
	 * The target must be an actionable document — published, of the configured
	 * type, in force and in effect (Document_Status::is_actionable()) — that is
	 * not a Form; the user must be able to view it and hold a suggestion role for
	 * its type, or on the "Other (no type)" row when it has none (administrators
	 * always do).
	 *
	 * An approver of a waiting change skips those tests, Forms apart (D0078): a
	 * first publish is not in force yet, and being asked to sign is the role.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public function may_suggest_on( int $post_id ): bool {
		if ( $post_id <= 0 ) {
			return false;
		}

		// Forms are filled in, not edited (the Form display has no edit ability).
		// Keyed on the type's slug, not its translatable name.
		if ( Document_Template::is_form_type( $post_id ) ) {
			return false;
		}

		if ( $this->is_approver_of_waiting_change( $post_id ) ) {
			return true;
		}

		if ( ! Document_Status::is_actionable( $post_id ) ) {
			return false;
		}

		// F5-13 / F2-001 — a document the user may not read is neither advertised
		// (Visibility::render_access_denied() replaces the content before the
		// document template builds a card) nor open to suggestions.
		if ( ! Visibility::instance()->user_can_read_document( $post_id, get_current_user_id() ) ) {
			return false;
		}

		// Does the user have one of the allowed suggestion roles for this document type?
		return $this->user_can_suggest( $post_id );
	}

	/**
	 * Whether the current user has a part in deciding a document's waiting change.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private function is_approver_of_waiting_change( int $post_id ): bool {
		$pending = get_post_meta( $post_id, '_dpma_pending_version', true );
		if ( empty( $pending ) || ! is_array( $pending ) ) {
			return false;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || Content_Keys::document() !== $post->post_type ) {
			return false;
		}

		return current_user_can( Approver_Rule::CAP_READ_NAMED, $post_id )
			|| current_user_can( Meta_Fields::CAP_DECIDE_PENDING, $post_id );
	}

	/**
	 * The suggest-an-edit card for a document, as a built string.
	 *
	 * Called by Document_Template::render_full_template(), which prints it as the
	 * last child of the document root. It is not a `the_content` filter: appended
	 * after the template closed `.dpma-document` it became a direct child of the
	 * theme's constrained post-content block, and the theme's content-size rule
	 * narrowed it. The request-shape guards (singular, main query, in the loop,
	 * the queried post, password, access denied) are the template's own and have
	 * already run; this asks only WHO may see a card.
	 *
	 * @since 1.0.0
	 * @param \WP_Post $post The document being rendered.
	 * @return string The card markup, escaped as it is built; '' when the viewer gets none.
	 */
	public function render_suggest_card( \WP_Post $post ): string {
		// Visibility, Form-type and role-matrix gates: the shared predicate, which
		// the stylesheet enqueue also asks so the modal CSS loads only for a viewer
		// who will actually be given a card.
		if ( ! $this->can_render_suggest( $post->ID ) ) {
			return '';
		}

		$nonce = wp_create_nonce( 'dpma_suggestion_nonce' );

		// dpma/suggest Interactivity store: enqueue + bootstrap its namespace.
		// The modal is now server-rendered (below) inside the .dpma-suggest-edit
		// region; the store drives open/close + status + submit state declaratively.
		Plugin::enqueue_module( 'dpma-suggest-edit' );
		// The modal stylesheet is normally enqueued in <head> by
		// Plugin::enqueue_frontend_assets() (gated on can_render_suggest()). This
		// render-time enqueue is the fallback for a document rendered outside that
		// path (a block or widget that renders the document); enqueueing a handle already enqueued is a no-op.
		wp_enqueue_style( 'dpma-frontend-modal' );
		if ( function_exists( 'wp_interactivity_state' ) ) {
			wp_interactivity_state( 'dpma/suggest', array() );
		}

		// F-S8-03 — without JavaScript the trigger is a link to this document with
		// FORM_QUERY_VAR set, which renders the form here inline and open rather
		// than as the hidden dialog. With JavaScript the store cancels the link and
		// opens the dialog. A no-JS post comes back with its outcome as a
		// server-side notice code (never text from the URL), printed above the
		// trigger and taken once.
		// A public query var: `?dpma_suggest[]=1` makes get_query_var() an array, which
		// a string cast would turn into a warning. The strict comparison is false for it.
		$inline      = '1' === get_query_var( self::FORM_QUERY_VAR );
		$permalink   = (string) get_permalink( $post );
		// A preview stays one: a waiting first publish has no live page to come back to.
		if ( Document_Template::get_instance()->is_previewing( (int) $post->ID ) ) {
			$permalink = add_query_arg( 'dpma_preview_version', '1', $permalink );
		}
		$suggest_url = add_query_arg( self::FORM_QUERY_VAR, '1', $permalink ) . '#dpma-suggest-modal';
		$returned    = Redirect_Notice::take( self::notice_screen( (int) $post->ID ) );
		$result_code = null !== $returned ? (string) $returned['code'] : '';
		$result_text = self::submit_message( $result_code );
		$result_tone = 'submitted' === $result_code ? 'dpma-suggest-status-success' : 'dpma-suggest-status-error';
		// A refused no-JS post comes back with what the reader typed, once.
		$draft = self::draft_from_args( null !== $returned && 'submitted' !== $result_code ? $returned['args'] : array() );

		// All strings precomputed + translated into the region context (no in-JS i18n).
		$suggest_context = wp_json_encode(
			array(
				'isOpen'          => $inline,
				'inline'          => $inline,
				// F-S8-04 — the store posts here; carried in the region's own context
				// so it does not depend on the frontend entry's page-global island.
				'ajaxUrl'         => admin_url( 'admin-ajax.php' ),
				'busy'            => false,
				'status'          => '',
				'statusType'      => '',
				'submitText'      => __( 'Submit Suggestion', 'dantian-policy-management' ),
				'submittingText'  => __( 'Submitting…', 'dantian-policy-management' ),
				'successFallback' => __( 'Your suggestion has been submitted for review.', 'dantian-policy-management' ),
				'errorFallback'   => __( 'An error occurred. Please try again.', 'dantian-policy-management' ),
				'submittedSr'     => __( 'Suggestion submitted successfully', 'dantian-policy-management' ),
				'openedSr'        => __( 'Suggestion form opened', 'dantian-policy-management' ),
			)
		);

		// PV-F-S7-02 — point-of-collection notice for the free text the form stores
		// against the user's account. Tied to both textareas below; '' (a site that
		// hides it) hides the line and leaves the textareas without a description.
		$privacy_notice = $this->suggestion_privacy_notice( (int) $post->ID );

		// Built as one string, every dynamic value escaped as it is bound, so the
		// value handed to the document template is escaped where it is made rather than
		// echoed through an output buffer. The markup carries a form, a textarea and
		// Interactivity directives, which wp_kses_post() would strip, so it is
		// escaped at the point of interpolation instead. The format is split only
		// where a control carries its no-JS marker. The status line in the form is
		// visible text, not a live region: the store announces each outcome once,
		// through the toast or the shared announcer (F-S8-05).
		$button = sprintf(
			'<div class="dpma-suggest-edit" data-wp-interactive="dpma/suggest" data-wp-context="%1$s">
				<p id="dpma-suggest-result" class="dpma-suggest-status %14$s" tabindex="-1">%15$s</p>
				<a href="%13$s" class="dpma-button dpma-button-secondary dpma-suggest-trigger" data-wp-on--click="actions.open">
					<span class="dpma-suggest-icon" aria-hidden="true">&#x270E;</span>
					%4$s
				</a>

				'
			// no-js-path: GET ?dpma_suggest=1 (the trigger link) renders this dialog inline and open; backdrop and Esc only close the JS overlay.
			. '<div id="dpma-suggest-modal" class="dpma-suggest-modal" role="dialog" aria-modal="true" aria-labelledby="dpma-suggest-modal-title" hidden data-wp-bind--hidden="state.isClosed" data-wp-bind--aria-modal="state.ariaModal" data-wp-class--dpma-suggest-modal-inline="context.inline" data-wp-on--click="actions.backdropClick" data-wp-on--keydown="actions.onKeydown">
					<div class="dpma-suggest-modal-content">
						<div class="dpma-suggest-modal-header">
							<h2 id="dpma-suggest-modal-title">%4$s</h2>
							'
			// no-js-exempt: closes the JS overlay dialog; without JS the dialog is hidden, or rendered inline with this button hidden.
			. '<button type="button" class="dpma-suggest-modal-close" aria-label="%5$s" data-wp-bind--hidden="context.inline" data-wp-on--click="actions.close">&times;</button>
						</div>
						<form class="dpma-suggest-form" method="post" action="%16$s" data-wp-on--submit="actions.submit">
							<input type="hidden" name="action" value="%17$s">
							<input type="hidden" name="document_id" value="%2$s">
							<input type="hidden" name="nonce" value="%3$s">
							<div class="dpma-suggest-form-group">
								<label for="dpma-suggest-content">%6$s</label>
								<textarea id="dpma-suggest-content" name="content" rows="8" required placeholder="%7$s"></textarea>
							</div>
							<div class="dpma-suggest-form-group">
								<label for="dpma-suggest-note">%8$s</label>
								<textarea id="dpma-suggest-note" name="note" rows="3" maxlength="%18$s" placeholder="%9$s"></textarea>
							</div>
							<p id="dpma-suggest-privacy-notice" class="dpma-suggest-privacy-notice">%12$s</p>
							<div class="dpma-suggest-status" hidden data-wp-bind--hidden="state.statusHidden" data-wp-text="context.status" data-wp-class--dpma-suggest-status-success="state.statusSuccess" data-wp-class--dpma-suggest-status-error="state.statusError"></div>
							<div class="dpma-suggest-form-actions">
								'
			// no-js-exempt: closes the JS overlay dialog; without JS the dialog is hidden, or rendered inline with this button hidden.
			. '<button type="button" class="dpma-button dpma-button-secondary dpma-suggest-cancel" data-wp-bind--hidden="context.inline" data-wp-on--click="actions.close">%10$s</button>
								<button type="submit" class="dpma-button dpma-button-primary dpma-suggest-submit" data-wp-bind--aria-disabled="context.busy" data-wp-text="state.submitLabel">%11$s</button>
							</div>
						</form>
					</div>
				</div>
			</div>',
			esc_attr( (string) $suggest_context ),
			esc_attr( (string) $post->ID ),
			esc_attr( $nonce ),
			esc_html__( 'Suggest an Edit', 'dantian-policy-management' ),
			esc_attr__( 'Close', 'dantian-policy-management' ),
			esc_html__( 'Your Suggested Edit', 'dantian-policy-management' ),
			esc_attr__( 'Describe your suggested changes to this document...', 'dantian-policy-management' ),
			esc_html__( 'Additional Notes (optional)', 'dantian-policy-management' ),
			esc_attr__( 'Any context or reasoning for your suggestion...', 'dantian-policy-management' ),
			esc_html__( 'Cancel', 'dantian-policy-management' ),
			esc_html__( 'Submit Suggestion', 'dantian-policy-management' ),
			esc_html( $privacy_notice ),
			esc_url( $suggest_url ),
			esc_attr( $result_tone ),
			esc_html( $result_text ),
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_attr( self::SUBMIT_ACTION ),
			esc_attr( (string) self::max_note_bytes() )
		);

		// The notice line is always in the template. Without a notice it is hidden and
		// the textareas carry no description; with one, both textareas point at it. The
		// tag processor escapes the attribute value it writes. It also puts a refused
		// post's draft back in the textareas, hides the returned-outcome line when
		// there is none, and, for the inline (no-JS) form, shows the dialog in the
		// page flow — not modal — with its close buttons hidden.
		$processor = new \WP_HTML_Tag_Processor( $button );
		while ( $processor->next_tag() ) {
			$tag = $processor->get_tag();
			$id  = (string) $processor->get_attribute( 'id' );
			if ( '' === $privacy_notice && 'P' === $tag && 'dpma-suggest-privacy-notice' === $id ) {
				$processor->set_attribute( 'hidden', true );
			} elseif ( '' === $result_text && 'P' === $tag && 'dpma-suggest-result' === $id ) {
				$processor->set_attribute( 'hidden', true );
			} elseif ( 'TEXTAREA' === $tag ) {
				// A refused no-JS post comes back with what the reader typed; the
				// processor encodes the text it writes into the textarea.
				$draft_text = 'dpma-suggest-note' === $id ? $draft['note'] : $draft['content'];
				if ( '' !== $draft_text ) {
					$processor->set_modifiable_text( $draft_text );
				}
				if ( '' !== $privacy_notice ) {
					$processor->set_attribute( 'aria-describedby', 'dpma-suggest-privacy-notice' );
				}
			} elseif ( $inline && 'DIV' === $tag && 'dpma-suggest-modal' === $id ) {
				$processor->remove_attribute( 'hidden' );
				$processor->remove_attribute( 'aria-modal' );
				$processor->add_class( 'dpma-suggest-modal-inline' );
			} elseif ( $inline && 'BUTTON' === $tag && ( $processor->has_class( 'dpma-suggest-modal-close' ) || $processor->has_class( 'dpma-suggest-cancel' ) ) ) {
				$processor->set_attribute( 'hidden', true );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * The point-of-collection notice for the suggestion form (PV-F-S7-02).
	 *
	 * A suggestion and its note are free text stored against the user's account in the
	 * suggestions table, shown to the people who review them, and deleted on the
	 * registry store's retention window (Cron::retention_days(), the same value the
	 * policy text reads). With no window the criterion is stated instead of a period.
	 * Plain text, escaped by the caller.
	 *
	 * @param int $document_id Document ID the form is rendered for.
	 * @return string The notice; '' hides it (via the filter).
	 */
	private function suggestion_privacy_notice( int $document_id ): string {
		$days = Cron::retention_days( 'dpma_edit_suggestions_retention_days' );

		if ( $days > 0 ) {
			$default = sprintf(
				/* translators: %s: number of days, formatted for the site locale. */
				_n( 'Your suggestion and note are saved with your account and shown to the people who review it. They are deleted %s day after you send it.', 'Your suggestion and note are saved with your account and shown to the people who review it. They are deleted %s days after you send it.', $days, 'dantian-policy-management' ),
				number_format_i18n( $days )
			);
		} else {
			$default = __( 'Your suggestion and note are saved with your account and shown to the people who review it. They are kept until a site administrator deletes them.', 'dantian-policy-management' );
		}

		/**
		 * Filters the notice shown inside the suggestion form, above its buttons.
		 *
		 * Plain text, escaped on output. Return an empty string to hide it.
		 *
		 * @since 1.0.0
		 *
		 * @param string $notice      The notice.
		 * @param int    $document_id Document the form is rendered for.
		 */
		return (string) apply_filters(
			'dpma_suggestion_privacy_notice',
			$default,
			$document_id
		);
	}

	/**
	 * Check if current user can suggest edits for a document.
	 *
	 * Uses the per-document-type suggestion roles setting to determine if the
	 * user's role is allowed to suggest edits for this document's type.
	 *
	 * F6-RESIDUAL: the document is resolved from an explicit ID, NOT `global
	 * $post`. The button render path passes the queried post, but the AJAX
	 * submit handler runs on admin-ajax.php where `global $post` is null — so
	 * relying on it denied every non-admin at submit time even with the role
	 * matrix correctly configured. The handler now passes `$_POST['document_id']`.
	 *
	 * @param int $document_id Document ID; 0 falls back to the queried post.
	 * @return bool
	 */
	private function user_can_suggest( int $document_id = 0 ): bool {
		if ( $document_id <= 0 ) {
			$document_id = (int) get_the_ID();
		}

		// Administrators can always suggest — checked before the empty-roles gate
		// so the feature is reachable on a cold install (F6). The per-doctype role
		// matrix (Settings → Features) grants access to other roles.
		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		if ( $document_id <= 0 ) {
			return false;
		}

		$doctype_suggestion_roles = get_option( 'dpma_doctype_suggestion_roles', array() );

		// If no roles configured for any document type, only admins (handled
		// above) can suggest until the matrix is populated.
		if ( empty( $doctype_suggestion_roles ) ) {
			return false;
		}

		// Get the document's type
		$document_type_tax = Content_Keys::document_type();
		$terms             = get_the_terms( $document_id, $document_type_tax );

		if ( is_wp_error( $terms ) ) {
			return false;
		}

		// FREE-M3 (C3) — a document with no type is the "Other (no type)" bucket:
		// its own matrix row decides, with no inheritance from the typed rows.
		$row_keys = $terms
			? array_map( static fn( $term ) => (string) $term->slug, $terms )
			: array( self::UNTYPED_KEY );

		$user       = wp_get_current_user();
		$user_roles = (array) $user->roles;

		// Check if user's role is allowed for any of this document's rows.
		foreach ( $row_keys as $row_key ) {
			if ( isset( $doctype_suggestion_roles[ $row_key ] ) ) {
				$allowed_roles = (array) $doctype_suggestion_roles[ $row_key ];
				if ( ! empty( array_intersect( $user_roles, $allowed_roles ) ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
