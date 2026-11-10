<?php
/**
 * FAQ Feedback Manager
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-atomic.php';
require_once __DIR__ . '/class-rate-limit.php';
require_once __DIR__ . '/class-view-throttle.php';

/**
 * Class FAQ_Feedback
 *
 * Handles FAQ view tracking and helpful/not-helpful feedback.
 */
class FAQ_Feedback {

	/**
	 * Singleton instance
	 *
	 * @var FAQ_Feedback|null
	 */
	private static ?FAQ_Feedback $instance = null;

	/**
	 * Feedback table name
	 *
	 * @var string
	 */
	private string $table_name;

	/**
	 * Comment counts for the FAQs on the current list-table screen, keyed by FAQ ID.
	 *
	 * Null until the Feedback column first needs a count (see prime_comment_counts()).
	 *
	 * @var array<int,int>|null
	 */
	private ?array $comment_counts = null;

	/**
	 * Get singleton instance
	 *
	 * @return FAQ_Feedback
	 */
	public static function instance(): FAQ_Feedback {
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
		$this->table_name = $wpdb->prefix . 'dpma_faq_feedback';

		add_action( 'wp_ajax_dpma_track_faq_view', array( $this, 'ajax_track_view' ) );
		add_action( 'wp_ajax_nopriv_dpma_track_faq_view', array( $this, 'ajax_track_view' ) );
		add_action( 'wp_ajax_dpma_submit_faq_feedback', array( $this, 'ajax_submit_feedback' ) );
		add_action( 'wp_ajax_nopriv_dpma_submit_faq_feedback', array( $this, 'ajax_submit_feedback' ) );
		// The same submission as a plain form post, for a reader without
		// JavaScript: the feedback widget is a real form that the frontend module
		// takes over when it runs (F-S6-18).
		add_action( 'admin_post_dpma_submit_faq_feedback', array( $this, 'post_submit_feedback' ) );
		add_action( 'admin_post_nopriv_dpma_submit_faq_feedback', array( $this, 'post_submit_feedback' ) );

		// Admin: feedback column on FAQ list table.
		$faq_cpt = Content_Keys::faq();
		add_filter( "manage_{$faq_cpt}_posts_columns", array( $this, 'add_feedback_column' ) );
		add_action( "manage_{$faq_cpt}_posts_custom_column", array( $this, 'render_feedback_column' ), 10, 2 );

		// Admin: feedback meta box on FAQ edit screen.
		add_action( 'add_meta_boxes', array( $this, 'add_feedback_meta_box' ) );
	}

	/**
	 * AJAX handler: Track FAQ view
	 */
	public function ajax_track_view(): void {
		check_ajax_referer( 'dpma_frontend', 'nonce' );

		// Obs C-O1 — a missing, unpublished or gated item answers one 404, so a
		// gated ID stays indistinguishable from a missing one (D0056).

		$faq_id = isset( $_POST['faq_id'] ) ? absint( wp_unslash( $_POST['faq_id'] ) ) : 0;

		if ( ! $faq_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid item.', 'dantian-policy-management' ) ), 404 );
		}

		// Ensure the target is a published document or FAQ — prevents metrics
		// being recorded against drafts, other CPTs, or non-existent post IDs.
		$allowed_cpts = array(
			Content_Keys::faq(),
			Content_Keys::document(),
		);
		$post         = get_post( $faq_id );
		if ( ! $post || 'publish' !== $post->post_status || ! in_array( $post->post_type, $allowed_cpts, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid item.', 'dantian-policy-management' ) ), 404 );
		}

		// F2-004 — this route is nopriv (anonymous-reachable): confidentiality-
		// gate the view counter too, not just the content. No content is ever
		// disclosed here either way, but a confidential/internal/restricted
		// document's counters should not be inflatable by a caller who cannot
		// see it. Folded into the same generic "invalid" branch as the
		// checks above so a confidential ID stays indistinguishable from a
		// missing one.
		if ( ! Visibility::instance()->user_can_view( $faq_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid item.', 'dantian-policy-management' ) ), 404 );
		}

		// Rate-limit anonymous view tracking to prevent metric inflation.
		if ( ! $this->check_view_throttle( $faq_id ) ) {
			// Return success so the client isn't aware of throttling —
			// the view is silently dropped rather than triggering a retry loop.
			// wp_send_json_success() terminates, so no return is reachable.
			wp_send_json_success( array( 'message' => __( 'View tracked.', 'dantian-policy-management' ) ) );
		}

		$this->increment_view_count( $faq_id );

		wp_send_json_success( array( 'message' => __( 'View tracked.', 'dantian-policy-management' ) ) );
	}

	/**
	 * The repeat-view throttle window in seconds, after the
	 * `dpma_view_throttle_seconds` filter. 0 means every view counts.
	 *
	 * The window is View_Throttle's (F-S36-08): the frontend config island reads
	 * it here, so the browser can skip a view beacon the server would drop
	 * anyway (F-S12-04) without the two ever disagreeing about a filtered value.
	 *
	 * @return int Window in seconds, never negative.
	 */
	public static function view_throttle_seconds(): int {
		return View_Throttle::view_seconds();
	}

	/**
	 * Per-source repeat-view throttle for FAQ view tracking.
	 *
	 * Shorter window than check_feedback_throttle() (10 s vs 60 s) so genuine
	 * repeat views are still counted while scripted spam is silently dropped.
	 * Returns true if the view should be counted.
	 *
	 * PF-F27-3 / D-9 — no transient: the window is claimed through
	 * View_Throttle::claim() (an object-cache add or one upsert). This route may
	 * fall back to the opaque throttle cookie when no address resolves; the
	 * document page hook, which full-page caches serve, may not.
	 *
	 * @param int $faq_id Target FAQ post ID.
	 * @return bool True if view should be counted; false if throttled.
	 */
	private function check_view_throttle( int $faq_id ): bool {
		$throttle_seconds = self::view_throttle_seconds();

		if ( $throttle_seconds <= 0 ) {
			return true;
		}

		return View_Throttle::claim( 'view', $faq_id, $throttle_seconds, true, true );
	}

	/**
	 * Delete repeat-view throttle rows whose window ended over a minute ago.
	 *
	 * Runs on the hourly `dpma_flush_view_buffer` event (wired in Cron); the
	 * store is View_Throttle's.
	 *
	 * @return void
	 */
	public static function purge_view_throttle(): void {
		View_Throttle::purge();
	}

	/**
	 * Maximum stored feedback comment length, in characters.
	 *
	 * The one length of the input contract: the textarea's `maxlength`, the
	 * server cap and the documentation ("up to 500 characters") all follow it.
	 * Truncation runs after sanitisation and counts characters, so multi-byte
	 * UTF-8 input is preserved up to this cap. The TEXT column accepts much
	 * more, but a hard cap removes the obvious spam-blob vector and keeps
	 * moderation queues readable.
	 */
	private const FEEDBACK_TEXT_MAX_LENGTH = 500;

	/**
	 * Default per-source throttle window for feedback submissions, in seconds.
	 *
	 * Filterable via `dpma_faq_feedback_throttle_seconds`. Set to 0 to
	 * disable throttling (not recommended for public sites).
	 */
	private const DEFAULT_THROTTLE_SECONDS = 60;

	/**
	 * Default hourly ceiling on anonymous feedback submissions per FAQ or document.
	 *
	 * Filterable via `dpma_faq_feedback_anon_hourly_cap`; 0 or less turns the
	 * ceiling off. It bounds the anonymous write path across every source, which
	 * the per-source window cannot do on its own.
	 */
	private const DEFAULT_ANON_HOURLY_CAP = 30;

	/**
	 * Query parameter carrying a form-post submission's outcome back to the page.
	 */
	public const RESULT_PARAM = 'dpma_feedback';

	/**
	 * Query parameter naming the post a returned outcome belongs to.
	 */
	public const RESULT_FOR_PARAM = 'dpma_feedback_for';

	/**
	 * Outcome codes a submission can end in, and the only values RESULT_PARAM is read as.
	 */
	private const RESULT_CODES = array( 'thanks', 'invalid', 'throttled', 'expired', 'error' );

	/**
	 * A signed-in reader's outcomes already taken this request, by "user:post".
	 *
	 * Taking is destructive and the same post can render more than once per page.
	 *
	 * @var array<string, array{code:string,message:string}|null>
	 */
	private static array $taken_results = array();

	/**
	 * Allowlist for the hidden inputs form_fields() returns, applied where they are echoed.
	 */
	public const FORM_FIELDS_HTML = array(
		'input' => array(
			'type'  => true,
			'name'  => true,
			'value' => true,
		),
	);

	/**
	 * Allowlist for a summary stat in the feedback meta box: the escaped phrase
	 * with its number wrapped in <strong>, applied where the stat is echoed.
	 */
	private const STAT_ALLOWED_HTML = array(
		'strong' => array(),
	);

	/**
	 * Posts whose feedback widget has already taken the page anchor this request.
	 *
	 * @var array<int,true>
	 */
	private static array $anchored = array();

	/**
	 * AJAX handler: Submit FAQ feedback.
	 *
	 * The work is record_submission(), shared with the form-post handler: a hard
	 * length cap on the free-form text (L-6), a published-and-visible target, then
	 * two throttles. The per-source window is claimed with View_Throttle::claim()
	 * on a keyed one-way hash of the user ID or the request address, so a raw
	 * address is never part of a key; with neither, the submission is refused
	 * (fail closed). A logged-out submission also counts against the hourly
	 * ceiling for the post, filterable with `dpma_faq_feedback_anon_hourly_cap`.
	 * Either refusal answers HTTP 429.
	 */
	public function ajax_submit_feedback(): void {
		check_ajax_referer( 'dpma_frontend', 'nonce' );

		$faq_id        = isset( $_POST['faq_id'] ) ? absint( wp_unslash( $_POST['faq_id'] ) ) : 0;
		$is_helpful    = isset( $_POST['is_helpful'] ) && '1' === sanitize_key( wp_unslash( $_POST['is_helpful'] ) );
		$feedback_text = isset( $_POST['feedback_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['feedback_text'] ) ) : '';

		$result = $this->record_submission( $faq_id, $is_helpful, $feedback_text );

		if ( 'thanks' === $result['code'] ) {
			wp_send_json_success( array( 'message' => $result['message'] ) );
		}
		wp_send_json_error( array( 'message' => $result['message'] ), 'throttled' === $result['code'] ? 429 : null );
	}

	/**
	 * Form-post handler (admin-post.php): Submit FAQ or document feedback.
	 *
	 * The no-JavaScript path of the same submission as ajax_submit_feedback(),
	 * through the same record_submission(): same nonce, same validation, same
	 * throttle. The outcome goes back to the page the form was on and the widget
	 * renders it as a server-side notice: kept on the server for a signed-in
	 * reader, a query code for an anonymous visitor.
	 *
	 * F-S26-07 — the widget is an anonymous, page-cacheable form, so its nonce can
	 * outlive the cached page. The nonce is verified here rather than with
	 * check_admin_referer(), whose failure is core's bare "link expired" die
	 * page: a stale one returns to the widget with an `expired` notice instead.
	 */
	public function post_submit_feedback(): void {
		// Assigned directly so Plugin Check's VerifyNonce sniff sees the result checked; an absent field verifies '' (always false).
		$nonce_ok = wp_verify_nonce( isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '', 'dpma_frontend' );

		// Only names the anchor and the notice's target on the way back; absint() keeps it a number.
		$faq_id = isset( $_POST['faq_id'] ) ? absint( wp_unslash( $_POST['faq_id'] ) ) : 0;

		if ( $nonce_ok ) {
			$is_helpful    = isset( $_POST['is_helpful'] ) && '1' === sanitize_key( wp_unslash( $_POST['is_helpful'] ) );
			$feedback_text = isset( $_POST['feedback_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['feedback_text'] ) ) : '';
			$result        = $this->record_submission( $faq_id, $is_helpful, $feedback_text );
		} else {
			$result = self::result( 'expired' );
		}

		// wp_get_referer() only returns an allowed-host URL; anything else goes home.
		$back = wp_get_referer();
		if ( ! $back ) {
			$back = home_url( '/' );
		}
		$back = remove_query_arg( array( self::RESULT_PARAM, self::RESULT_FOR_PARAM ), $back );

		// F-S40-04 — a signed-in reader's outcome waits on the server and is read once
		// when the widget renders, so a link cannot make the widget print one. Only an
		// anonymous visitor, who has no user to keep it for, gets the query code. That
		// code is the residual: it is cosmetic, limited to RESULT_CODES, escaped where
		// it is printed, and it writes nothing.
		if ( is_user_logged_in() ) {
			Redirect_Notice::queue( self::notice_screen( $faq_id ), $result['code'] );
		} else {
			$back = add_query_arg(
				array(
					self::RESULT_PARAM     => $result['code'],
					self::RESULT_FOR_PARAM => $faq_id,
				),
				$back
			);
		}

		wp_safe_redirect( $back . '#' . self::anchor_id( $faq_id ) );
		exit;
	}

	/**
	 * Validate, throttle and save one feedback submission.
	 *
	 * The single implementation behind both the AJAX and the form-post
	 * handler; each verifies its own nonce and reads its own fields first.
	 *
	 * @param int    $faq_id        FAQ or document post ID.
	 * @param bool   $is_helpful    Whether the content was helpful.
	 * @param string $feedback_text Sanitised comment text.
	 * @return array{code:string,message:string} Outcome code (one of RESULT_CODES) and its translated message.
	 */
	private function record_submission( int $faq_id, bool $is_helpful, string $feedback_text ): array {
		// Hard cap after sanitisation so multi-byte input is truncated cleanly.
		// Counted in characters (not bytes), matching the textarea's maxlength.
		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $feedback_text ) > self::FEEDBACK_TEXT_MAX_LENGTH ) {
				$feedback_text = mb_substr( $feedback_text, 0, self::FEEDBACK_TEXT_MAX_LENGTH );
			}
		} elseif ( strlen( $feedback_text ) > self::FEEDBACK_TEXT_MAX_LENGTH ) {
			$feedback_text = substr( $feedback_text, 0, self::FEEDBACK_TEXT_MAX_LENGTH );
		}

		if ( ! $faq_id ) {
			return self::result( 'invalid' );
		}

		// Ensure the target is a published document or FAQ — prevents feedback
		// being recorded against drafts, other CPTs, or non-existent post IDs.
		$allowed_cpts = array(
			Content_Keys::faq(),
			Content_Keys::document(),
		);
		$post         = get_post( $faq_id );
		if ( ! $post || 'publish' !== $post->post_status || ! in_array( $post->post_type, $allowed_cpts, true ) ) {
			return self::result( 'invalid' );
		}

		// F2-004 — this route is nopriv (anonymous-reachable): confidentiality-
		// gate feedback submission too. No content is disclosed either way, but
		// a confidential/internal/restricted document's feedback counters
		// should not be writable by a caller who cannot see it. Folded into the
		// same generic "invalid" branch as the checks above so a
		// confidential ID stays indistinguishable from a missing one.
		if ( ! Visibility::instance()->user_can_view( $faq_id ) ) {
			return self::result( 'invalid' );
		}

		// F16-07 — the content type is a fact the server already holds, not a client
		// hint. A posted `content_type=faq` against a document ID wrote FAQ counter
		// meta onto the document, and `content_type=document` against an FAQ kept
		// its feedback out of the FAQ counters. The posted field is ignored. The
		// row is read back in the feedback box on the FAQ or document edit screen.
		$content_type = Content_Keys::document() === $post->post_type ? 'document' : 'faq';

		// Throttle anonymous spam without persisting raw IPs.
		if ( ! $this->check_feedback_throttle( $faq_id ) ) {
			return self::result( 'throttled' );
		}

		// F-S26-01 — and a ceiling across all anonymous sources for this post.
		if ( $this->anonymous_cap_reached( $faq_id ) ) {
			return self::result( 'throttled' );
		}

		return self::result( $this->save_feedback( $faq_id, $is_helpful, $feedback_text, $content_type ) ? 'thanks' : 'error' );
	}

	/**
	 * An outcome code with its translated message.
	 *
	 * @param string $code One of RESULT_CODES.
	 * @return array{code:string,message:string}
	 */
	private static function result( string $code ): array {
		switch ( $code ) {
			case 'thanks':
				$message = __( 'Thank you for your feedback!', 'dantian-policy-management' );
				break;
			case 'invalid':
				// Content-neutral: this outcome serves documents as well as FAQs, and
				// stays one generic refusal for every reason (F2-004).
				$message = __( 'This feedback could not be recorded.', 'dantian-policy-management' );
				break;
			case 'throttled':
				$message = __( 'Please wait a moment before submitting more feedback.', 'dantian-policy-management' );
				break;
			case 'expired':
				$message = __( 'This page was open too long. Reload it and try again.', 'dantian-policy-management' );
				break;
			default:
				$code    = 'error';
				$message = __( 'Error saving feedback.', 'dantian-policy-management' );
		}

		return array(
			'code'    => $code,
			'message' => $message,
		);
	}

	/**
	 * The outcome of a form-post submission for this post, when this request is
	 * the redirect back from one.
	 *
	 * It selects which notice the widget shows. A signed-in reader's outcome is the
	 * one the handler queued for them (read once, then kept for the rest of the
	 * request because the same post can render twice); the URL is not consulted.
	 * An anonymous visitor's is the query code, limited to RESULT_CODES. The message
	 * comes from the server, never from the URL.
	 *
	 * @param int $post_id FAQ or document post ID the widget is for.
	 * @return array{code:string,message:string}|null Null when there is no outcome for this post.
	 */
	public static function returned_result( int $post_id ): ?array {
		if ( is_user_logged_in() ) {
			$memo_key = get_current_user_id() . ':' . $post_id;
			if ( ! array_key_exists( $memo_key, self::$taken_results ) ) {
				$notice                           = Redirect_Notice::take( self::notice_screen( $post_id ) );
				$code                             = null !== $notice ? sanitize_key( $notice['code'] ) : '';
				self::$taken_results[ $memo_key ] = in_array( $code, self::RESULT_CODES, true ) ? self::result( $code ) : null;
			}
			return self::$taken_results[ $memo_key ];
		}

		$code = Request::public_key( self::RESULT_PARAM, self::RESULT_CODES );
		if ( '' === $code || Request::public_id( self::RESULT_FOR_PARAM ) !== $post_id ) {
			return null;
		}
		return self::result( $code );
	}

	/**
	 * The Redirect_Notice screen a post's feedback outcome is queued under.
	 *
	 * @param int $post_id FAQ or document post ID.
	 * @return string Screen identifier.
	 */
	private static function notice_screen( int $post_id ): string {
		return 'faq_feedback_' . $post_id;
	}

	/**
	 * The page anchor a post's feedback widget carries, so a form post can
	 * return the reader to it.
	 *
	 * @param int $post_id FAQ or document post ID.
	 * @return string Element id.
	 */
	public static function anchor_id( int $post_id ): string {
		return 'dpma-feedback-' . $post_id;
	}

	/**
	 * The anchor id for this widget if it is the first one for the post on this
	 * request, '' otherwise, so the same FAQ rendered twice never carries a
	 * duplicate id.
	 *
	 * @param int $post_id FAQ or document post ID.
	 * @return string Element id, or ''.
	 */
	public static function claim_anchor_id( int $post_id ): string {
		if ( isset( self::$anchored[ $post_id ] ) ) {
			return '';
		}
		self::$anchored[ $post_id ] = true;
		return self::anchor_id( $post_id );
	}

	/**
	 * Hidden fields that make a feedback widget a working form post.
	 *
	 * The nonce is the one the AJAX path verifies (`dpma_frontend`, field
	 * `nonce`), built as a plain input rather than with wp_nonce_field(), whose
	 * fixed `id="nonce"` would repeat on every widget on the page. The page to
	 * return to is left to the browser's Referer except on a REST render, which
	 * has no page URL of its own.
	 *
	 * @param int $post_id FAQ or document post ID.
	 * @return string Hidden input markup.
	 */
	public static function form_fields( int $post_id ): string {
		$fields  = '<input type="hidden" name="action" value="dpma_submit_faq_feedback">';
		$fields .= '<input type="hidden" name="faq_id" value="' . esc_attr( (string) $post_id ) . '">';
		$fields .= '<input type="hidden" name="nonce" value="' . esc_attr( wp_create_nonce( 'dpma_frontend' ) ) . '">';
		if ( ! wp_is_serving_rest_request() ) {
			$fields .= wp_referer_field( false );
		}
		return $fields;
	}

	/**
	 * Per-source throttle for FAQ feedback submissions.
	 *
	 * Keyed on a salted one-way hash of (logged-in user id | IP, an IPv6 address
	 * as its /64) plus the FAQ id, so raw IPs are never stored and the key cannot
	 * be reversed by enumerating addresses. A caller with neither is refused: the
	 * cookie fallback is for view tracking only. Returns true if the request may
	 * proceed; false if the throttle window is still open. The window is claimed
	 * in the shared throttle store (see View_Throttle::claim()), so of
	 * concurrent submissions only one wins and nothing is written to `wp_options`.
	 *
	 * @param int $faq_id Target FAQ post ID (per-FAQ throttle scope).
	 * @return bool
	 */
	private function check_feedback_throttle( int $faq_id ): bool {
		/**
		 * Filter the per-source FAQ feedback throttle window (seconds).
		 *
		 * Default: 60. Return 0 to disable throttling entirely.
		 *
		 * @param int $seconds Throttle window in seconds.
		 */
		$throttle_seconds = (int) apply_filters(
			'dpma_faq_feedback_throttle_seconds',
			self::DEFAULT_THROTTLE_SECONDS
		);

		if ( $throttle_seconds <= 0 ) {
			return true;
		}

		// F-S19-02 — claimed atomically (one request of a concurrent burst wins),
		// and F-S33-01 — in the shared throttle store, not as a transient pair
		// behind an options-row mutex.
		return View_Throttle::claim( 'feedback', $faq_id, $throttle_seconds, false );
	}

	/**
	 * Whether anonymous feedback on a post has used its hourly allowance.
	 *
	 * The per-source window limits one source; this limits all logged-out sources
	 * together, so rotating sources cannot make the anonymous write path
	 * unbounded. Counted with Atomic::reserve() (a fixed one-hour window under a
	 * mutex), one unit per submission that passed the per-source window. Signed-in
	 * users are not counted: they are accountable through their account. A cap of
	 * zero or less switches the ceiling off, and a counter that cannot be checked
	 * refuses (Atomic::reserve() does not grant what it cannot count).
	 *
	 * @param int $faq_id Target FAQ or document post ID.
	 * @return bool True when this submission must be refused.
	 */
	private function anonymous_cap_reached( int $faq_id ): bool {
		if ( is_user_logged_in() ) {
			return false;
		}

		/**
		 * Filter the hourly ceiling on anonymous feedback submissions per FAQ or document.
		 *
		 * Default: 30. Return 0 to disable the ceiling.
		 *
		 * @param int $cap Submissions allowed per post per hour from logged-out visitors.
		 */
		$cap = (int) apply_filters( 'dpma_faq_feedback_anon_hourly_cap', self::DEFAULT_ANON_HOURLY_CAP );

		if ( $cap <= 0 ) {
			return false;
		}

		return ! Atomic::reserve( 'dpma_fb_cap_' . $faq_id, 1, $cap, HOUR_IN_SECONDS );
	}

	/**
	 * Increment the FAQ view count through View_Counter.
	 *
	 * View_Counter::buffer_increment() counts the view atomically (one
	 * counter UPDATE per object, or an object-cache increment drained by the
	 * hourly flush on hosts with a persistent cache) and writes no analytics
	 * row, so this route never changes the Analytics view numbers.
	 *
	 * @param int $faq_id FAQ post ID.
	 */
	public function increment_view_count( int $faq_id ): void {
		View_Counter::instance()->buffer_increment( $faq_id );
	}

	/**
	 * Save FAQ or document feedback.
	 *
	 * @param int    $faq_id        FAQ or document post ID.
	 * @param bool   $is_helpful    Whether the content was helpful.
	 * @param string $feedback_text Optional feedback text.
	 * @param string $content_type  Content type: 'faq' or 'document'.
	 * @return bool Success status.
	 */
	public function save_feedback( int $faq_id, bool $is_helpful, string $feedback_text = '', string $content_type = 'faq' ): bool {
		global $wpdb;

		$user_id = is_user_logged_in() ? get_current_user_id() : null;

		// IP address storage is opt-in (GDPR-safe default). Admins who need it for
		// abuse/moderation can enable "Store FAQ Feedback IP Address"
		// (dpma_faq_feedback_store_ip) under Settings → Access & Privacy →
		// Analytics & Data Retention.
		// "No address" is NULL — the one encoding the schema (`ip_address ...
		// DEFAULT NULL`), the eraser and the acknowledgement table use — never a
		// fabricated address that reads as a recorded one.
		$ip_address = self::stores_ip() ? View_Throttle::client_ip() : '';
		$ip_address = '' !== $ip_address ? $ip_address : null;

		$content_type = in_array( $content_type, array( 'faq', 'document' ), true ) ? $content_type : 'faq';

		$data = array(
			'faq_id'        => $faq_id,
			'content_type'  => $content_type,
			'user_id'       => $user_id,
			'ip_address'    => $ip_address,
			'is_helpful'    => $is_helpful ? 1 : 0,
			'feedback_text' => $feedback_text,
			'created_at'    => current_time( 'mysql', true ),
		);

		// Formats in the key order of $data: the integer columns bind as integers
		// (a NULL user_id / ip_address is still written as NULL, whatever its format).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Direct read/write of plugin-owned custom table {$wpdb->prefix}dpma_faq_feedback; custom tables have no core object-cache layer; values bound via $wpdb->prepare()/format specifiers.
		$result = $wpdb->insert( $this->table_name, $data, array( '%d', '%s', '%d', '%s', '%d', '%s', '%s' ) );

		// The feedback box on the FAQ and document edit screens reads these counters.
		$this->update_feedback_counts( $faq_id, $content_type );

		return $result !== false;
	}

	/**
	 * Whether a feedback submission stores the submitter's IP address.
	 *
	 * Opt-in (GDPR-safe default). The one decision behind both the insert in
	 * save_feedback() and the notice shown beside the feedback controls, so the
	 * notice cannot claim a collection that does not happen or omit one that does.
	 *
	 * @return bool
	 */
	private static function stores_ip(): bool {
		return (bool) get_option( 'dpma_faq_feedback_store_ip', false );
	}

	/**
	 * The notice shown beside the feedback controls (PRIV-21).
	 *
	 * A "Was this helpful?" answer and any comment are personal data the moment
	 * they are saved with an account or an address, so the visitor is told what is
	 * stored at the point of collection. It is built from the same predicates
	 * save_feedback() uses: the user account is saved when the visitor is logged
	 * in, and the IP address only when the `dpma_faq_feedback_store_ip` setting is on.
	 *
	 * @return string Plain-text notice (escaped by the caller at output).
	 */
	public static function collection_notice(): string {
		if ( is_user_logged_in() ) {
			$notice = __( 'Your answer and any comment are saved with your user account and the date, so the team can follow them up. Please do not include personal details in a comment.', 'dantian-policy-management' );
		} else {
			$notice = __( 'Your answer and any comment are saved with the date, but not with your name or account. Please do not include personal details in a comment.', 'dantian-policy-management' );
		}

		if ( self::stores_ip() ) {
			$notice .= ' ' . __( 'Your IP address is also saved.', 'dantian-policy-management' );
		}

		return $notice;
	}

	/**
	 * Update the feedback counts kept in post meta for an FAQ or a document.
	 *
	 * @param int    $faq_id       FAQ or document post ID.
	 * @param string $content_type Type of the rows to count: 'faq' or 'document'.
	 */
	private function update_feedback_counts( int $faq_id, string $content_type ): void {
		global $wpdb;

		// The table identifier binds via %i, so this query is an
		// entirely literal string through one prepare() and needs no PreparedSQL
		// suppression at all.
		$counts = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Aggregate over the plugin-owned dpma_faq_feedback table for one FAQ, read after a write to recount it; no core API reads a custom table, and a cached count would be the stale one being replaced.
			$wpdb->prepare(
				'SELECT
                SUM(CASE WHEN is_helpful = 1 THEN 1 ELSE 0 END) as helpful_count,
                SUM(CASE WHEN is_helpful = 0 THEN 1 ELSE 0 END) as not_helpful_count
            FROM %i
            WHERE faq_id = %d AND content_type = %s',
				$this->table_name,
				$faq_id,
				$content_type
			)
		);

		if ( $counts ) {
			update_post_meta( $faq_id, 'dpma_faq_helpful_count', absint( $counts->helpful_count ) );
			update_post_meta( $faq_id, 'dpma_faq_not_helpful_count', absint( $counts->not_helpful_count ) );
		}
	}

	/**
	 * Get FAQ feedback statistics
	 *
	 * @param int $faq_id FAQ post ID.
	 * @return array Feedback statistics.
	 */
	public function get_feedback_stats( int $faq_id ): array {
		$helpful_count     = self::counter_meta( $faq_id, 'dpma_faq_helpful_count' );
		$not_helpful_count = self::counter_meta( $faq_id, 'dpma_faq_not_helpful_count' );
		$total_feedback    = $helpful_count + $not_helpful_count;

		$helpful_percentage = $total_feedback > 0 ? ( $helpful_count / $total_feedback ) * 100 : 0;

		return array(
			'helpful_count'      => $helpful_count,
			'not_helpful_count'  => $not_helpful_count,
			'total_feedback'     => $total_feedback,
			'helpful_percentage' => round( $helpful_percentage, 2 ),
		);
	}

	/**
	 * One feedback counter, cast at the read (F-S28-06).
	 *
	 * The counters are written with absint(), so a non-numeric or array value is
	 * corrupt meta and reads as zero rather than failing the sum in the caller.
	 *
	 * @param int    $faq_id   FAQ post ID.
	 * @param string $meta_key Counter meta key.
	 * @return int The counter, never negative.
	 */
	private static function counter_meta( int $faq_id, string $meta_key ): int {
		$value = get_post_meta( $faq_id, $meta_key, true );
		return is_scalar( $value ) ? absint( $value ) : 0;
	}

	/**
	 * Newest written comments for an FAQ, for the edit-screen meta box.
	 *
	 * The limit is applied to the comment rows themselves. Filtering the newest
	 * feedback rows afterwards let a run of vote-only rows push every comment out of
	 * the window, so the box said there was no written feedback. Only the columns the
	 * box shows are read, so the stored address never leaves the table.
	 *
	 * @param int $faq_id FAQ post ID.
	 * @param int $limit  Maximum number of comments.
	 * @return array<int, array<string, mixed>> Comment rows (user_id, feedback_text, created_at).
	 */
	protected function get_comment_entries( int $faq_id, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct read/write of plugin-owned custom table {$wpdb->prefix}dpma_faq_feedback; custom tables have no core object-cache layer; values bound via $wpdb->prepare()/format specifiers.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT user_id, feedback_text, created_at FROM %i
            WHERE faq_id = %d AND feedback_text IS NOT NULL AND feedback_text != \'\'
            ORDER BY created_at DESC
            LIMIT %d',
				$this->table_name,
				$faq_id,
				$limit
			),
			ARRAY_A
		);

		return $results ?: array();
	}

	/**
	 * Add feedback column to FAQ list table.
	 *
	 * @param array $columns Existing columns.
	 * @return array Modified columns.
	 */
	public function add_feedback_column( array $columns ): array {
		$result = array();
		foreach ( $columns as $key => $label ) {
			if ( 'date' === $key ) {
				$result['dpma_feedback'] = __( 'Feedback', 'dantian-policy-management' );
			}
			$result[ $key ] = $label;
		}

		if ( ! isset( $result['dpma_feedback'] ) ) {
			$result['dpma_feedback'] = __( 'Feedback', 'dantian-policy-management' );
		}

		return $result;
	}

	/**
	 * Render feedback column value.
	 *
	 * @param string $column  Column name.
	 * @param int    $post_id Post ID.
	 */
	public function render_feedback_column( string $column, int $post_id ): void {
		if ( 'dpma_feedback' !== $column ) {
			return;
		}

		$stats = $this->get_feedback_stats( $post_id );

		if ( 0 === $stats['total_feedback'] ) {
			echo '<span class="dpma-feedback-none" aria-label="' . esc_attr__( 'No feedback', 'dantian-policy-management' ) . '">—</span>';
			return;
		}

		$has_comments = $this->get_comment_count( $post_id );

		// F-S26-03 — one plural-aware phrase per count, joined as a translatable list.
		$helpful     = (int) $stats['helpful_count'];
		$not_helpful = (int) $stats['not_helpful_count'];
		$summary     = array(
			sprintf(
				/* translators: %s: number of readers who found the item helpful. */
				_n( '%s helpful', '%s helpful', $helpful, 'dantian-policy-management' ),
				number_format_i18n( $helpful )
			),
			sprintf(
				/* translators: %s: number of readers who found the item not helpful. */
				_n( '%s not helpful', '%s not helpful', $not_helpful, 'dantian-policy-management' ),
				number_format_i18n( $not_helpful )
			),
			sprintf(
				/* translators: %s: number of feedback comments. */
				_n( '%s comment', '%s comments', $has_comments, 'dantian-policy-management' ),
				number_format_i18n( $has_comments )
			),
		);

		printf(
			'<span class="dpma-feedback-stats" title="%s">',
			esc_attr( wp_sprintf( '%l', $summary ) )
		);

		printf(
			'<span class="dpma-feedback-stat dpma-feedback-stat--helpful">&#x1F44D; %s</span> / <span class="dpma-feedback-stat dpma-feedback-stat--not-helpful">&#x1F44E; %s</span>',
			esc_html( number_format_i18n( $stats['helpful_count'] ) ),
			esc_html( number_format_i18n( $stats['not_helpful_count'] ) )
		);

		if ( $has_comments > 0 ) {
			printf(
				' <span class="dpma-feedback-stat dpma-feedback-stat--comments" title="%s">&#x1F4AC; %s</span>',
				esc_attr__( 'Feedback comments', 'dantian-policy-management' ),
				esc_html( number_format_i18n( $has_comments ) )
			);
		}

		echo '</span>';
	}

	/**
	 * Get count of feedback entries with comments for an FAQ.
	 *
	 * Served from the screen-wide map built by prime_comment_counts() when the FAQ
	 * is on the current list-table page; any other FAQ falls back to its own
	 * COUNT query.
	 *
	 * @param int $faq_id FAQ post ID.
	 * @return int Comment count.
	 */
	private function get_comment_count( int $faq_id ): int {
		global $wpdb;

		$this->prime_comment_counts();
		if ( isset( $this->comment_counts[ $faq_id ] ) ) {
			return $this->comment_counts[ $faq_id ];
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct read/write of plugin-owned custom table {$wpdb->prefix}dpma_faq_feedback; custom tables have no core object-cache layer; values bound via $wpdb->prepare()/format specifiers.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM %i
            WHERE faq_id = %d AND feedback_text IS NOT NULL AND feedback_text != \'\'',
				$this->table_name,
				$faq_id
			)
		);
	}

	/**
	 * Count the feedback comments of every FAQ on the current list-table screen in one query.
	 *
	 * The Feedback column used to run a COUNT(*) per row. The IDs on the screen are
	 * the main query's posts (already limited to one page), so a single grouped
	 * query answers all of them; an FAQ with no comments is recorded as 0 so it
	 * needs no fallback query. Runs once per request, on the first row that has
	 * feedback. When there is no list query (an inline-edit row refresh) the map is
	 * left empty and get_comment_count() uses its single-row query.
	 */
	private function prime_comment_counts(): void {
		if ( null !== $this->comment_counts ) {
			return;
		}

		global $wpdb, $wp_query;

		$this->comment_counts = array();

		$ids = array();
		foreach ( ( isset( $wp_query->posts ) && is_array( $wp_query->posts ) ) ? $wp_query->posts : array() as $screen_post ) {
			$id = is_object( $screen_post ) ? (int) ( $screen_post->ID ?? 0 ) : (int) $screen_post;
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		if ( array() === $ids ) {
			return;
		}

		$ids = array_values( $ids );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned custom table (no core object-cache layer). The table is bound via %i and every ID via %d, passed as one array because the count is only known at runtime.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT faq_id, COUNT(*) AS total FROM %i WHERE faq_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ") AND feedback_text IS NOT NULL AND feedback_text != '' GROUP BY faq_id",
				array_merge( array( $this->table_name ), $ids )
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$this->comment_counts = array_fill_keys( $ids, 0 );
		foreach ( (array) $rows as $row ) {
			$this->comment_counts[ (int) $row->faq_id ] = (int) $row->total;
		}
	}

	/**
	 * Register the feedback meta box on the FAQ and document edit screens.
	 */
	public function add_feedback_meta_box(): void {
		add_meta_box(
			'dpma_faq_feedback',
			__( 'User Feedback', 'dantian-policy-management' ),
			array( $this, 'render_feedback_meta_box' ),
			array( Content_Keys::faq(), Content_Keys::document() ),
			'normal',
			'default'
		);
	}

	/**
	 * Render the "Was this helpful?" widget for an FAQ or a document.
	 *
	 * The one renderer behind every feedback widget, so an accessibility fix lands
	 * in all of them at once (it used to exist twice and drift).
	 *
	 * @param int  $post_id     FAQ or document post ID.
	 * @param bool $is_document Whether the target is a document (adds the portal modifier class).
	 * @return string
	 */
	public static function render_buttons( int $post_id, bool $is_document = false ): string {
		// The same post can render more than once per page (e.g. hub + category
		// listing). wp_unique_id() ensures the question heading and comment
		// textarea carry page-unique IDs, so aria-labelledby and <label for>
		// resolve correctly and no duplicate-id violations are emitted.
		$question_id = wp_unique_id( 'dpma-faq-feedback-q-' . $post_id . '-' );
		$comment_id  = wp_unique_id( 'dpma-faq-comment-' . $post_id . '-' );
		// The "No" button discloses the comment block, so it needs the block's id
		// (aria-controls) and an initial collapsed state (aria-expanded).
		$comment_block_id = $comment_id . '-block';
		$notice_id        = $comment_id . '-notice';
		$anchor_id        = self::claim_anchor_id( $post_id );
		$returned         = self::returned_result( $post_id );
		$thanked          = null !== $returned && 'thanks' === $returned['code'];
		$form_class       = $is_document ? 'dpma-faq-feedback dpma-document-feedback' : 'dpma-faq-feedback';

		// A real form post (admin-post.php) so the widget works without
		// JavaScript; the frontend module takes the submit over when it runs
		// (F-S6-18). Without JavaScript "No" records the vote straight away: the
		// comment block it would reveal stays hidden.
		ob_start();
		?>
		<form class="<?php echo esc_attr( $form_class ); ?>" role="group" aria-labelledby="<?php echo esc_attr( $question_id ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"<?php echo '' !== $anchor_id ? ' id="' . esc_attr( $anchor_id ) . '"' : ''; ?>>
			<?php echo wp_kses( self::form_fields( $post_id ), self::FORM_FIELDS_HTML ); ?>
			<p class="dpma-faq-feedback-question" id="<?php echo esc_attr( $question_id ); ?>"><?php esc_html_e( 'Was this helpful?', 'dantian-policy-management' ); ?></p>
			<div class="dpma-faq-feedback-buttons"<?php echo $thanked ? ' hidden' : ''; ?>>
				<button type="submit" name="is_helpful" value="1" class="dpma-faq-feedback-btn dpma-faq-feedback-yes" data-faq-id="<?php echo esc_attr( (string) $post_id ); ?>" data-helpful="1" aria-label="<?php esc_attr_e( 'Yes, this was helpful', 'dantian-policy-management' ); ?>">
					<?php esc_html_e( 'Yes', 'dantian-policy-management' ); ?>
				</button>
				<button type="submit" name="is_helpful" value="0" class="dpma-faq-feedback-btn dpma-faq-feedback-no" data-faq-id="<?php echo esc_attr( (string) $post_id ); ?>" data-helpful="0" aria-label="<?php esc_attr_e( 'No, this was not helpful', 'dantian-policy-management' ); ?>" aria-expanded="false" aria-controls="<?php echo esc_attr( $comment_block_id ); ?>">
					<?php esc_html_e( 'No', 'dantian-policy-management' ); ?>
				</button>
			</div>
			<p class="dpma-faq-feedback-notice" id="<?php echo esc_attr( $notice_id ); ?>"><?php echo esc_html( self::collection_notice() ); ?></p>
			<div class="dpma-faq-feedback-comment" id="<?php echo esc_attr( $comment_block_id ); ?>" hidden>
				<label for="<?php echo esc_attr( $comment_id ); ?>" class="dpma-faq-feedback-comment-label"><?php esc_html_e( 'How could this be improved?', 'dantian-policy-management' ); ?></label>
				<textarea id="<?php echo esc_attr( $comment_id ); ?>" name="feedback_text" class="dpma-faq-feedback-text" rows="3" maxlength="<?php echo (int) self::FEEDBACK_TEXT_MAX_LENGTH; ?>" aria-describedby="<?php echo esc_attr( $notice_id ); ?>" data-faq-id="<?php echo esc_attr( (string) $post_id ); ?>"></textarea>
				<button type="submit" name="is_helpful" value="0" class="dpma-faq-feedback-submit" data-faq-id="<?php echo esc_attr( (string) $post_id ); ?>"><?php esc_html_e( 'Send Feedback', 'dantian-policy-management' ); ?></button>
			</div>
			<?php if ( null !== $returned && ! $thanked ) : ?>
				<p class="dpma-faq-feedback-error" role="alert"><?php echo esc_html( $returned['message'] ); ?></p>
			<?php endif; ?>
			<p class="dpma-faq-feedback-thanks"<?php echo $thanked ? '' : ' hidden'; ?>><?php esc_html_e( 'Thank you for your feedback!', 'dantian-policy-management' ); ?></p>
		</form>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Whether the current user may see which account wrote each feedback comment.
	 *
	 * The meta box appears for anyone who can edit the FAQ or document, which includes
	 * an Author on their own post; the submitters' names are only for those who may
	 * edit other people's posts of that type. The counts and the comments themselves
	 * are not gated.
	 *
	 * @param \WP_Post $post The FAQ or document being edited.
	 * @return bool
	 */
	private static function viewer_may_see_commenters( \WP_Post $post ): bool {
		$type_object = get_post_type_object( $post->post_type );
		$default_cap = ( is_object( $type_object ) && isset( $type_object->cap->edit_others_posts ) )
			? (string) $type_object->cap->edit_others_posts
			: 'edit_others_posts';

		/**
		 * Filters the capability needed to see who wrote each feedback comment.
		 *
		 * Defaults to the `edit_others_posts` capability of the edited post's type
		 * (an FAQ or a document). A user
		 * without it still sees the helpful counts and the comments, with the User
		 * column shown as an em dash.
		 *
		 * @since 1.0.0
		 *
		 * @param string   $capability Capability required to see commenter names.
		 * @param \WP_Post $post       The FAQ or document being edited.
		 */
		$cap = (string) apply_filters( 'dpma_faq_feedback_identity_cap', $default_cap, $post );

		return current_user_can( $cap );
	}

	/**
	 * Render the feedback meta box.
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_feedback_meta_box( \WP_Post $post ): void {
		$comment_limit = 20;
		$stats         = $this->get_feedback_stats( $post->ID );
		$comments      = $this->get_comment_entries( $post->ID, $comment_limit );

		// Summary row. Each stat is one translatable phrase (F-S28-04): the phrase is
		// escaped as a format, and the escaped number is wrapped in <strong> as the
		// argument, so a locale can place the number and write its own percent sign.
		$helpful     = (int) $stats['helpful_count'];
		$not_helpful = (int) $stats['not_helpful_count'];

		echo '<div class="dpma-feedback-summary-row dpma-admin-root">';
		echo '<div>' . wp_kses(
			sprintf(
				/* translators: %s: number of readers who found the item helpful. */
				esc_html( _n( '%s helpful', '%s helpful', $helpful, 'dantian-policy-management' ) ),
				'<strong>' . esc_html( number_format_i18n( $helpful ) ) . '</strong>'
			),
			self::STAT_ALLOWED_HTML
		) . '</div>';
		echo '<div>' . wp_kses(
			sprintf(
				/* translators: %s: number of readers who found the item not helpful. */
				esc_html( _n( '%s not helpful', '%s not helpful', $not_helpful, 'dantian-policy-management' ) ),
				'<strong>' . esc_html( number_format_i18n( $not_helpful ) ) . '</strong>'
			),
			self::STAT_ALLOWED_HTML
		) . '</div>';

		if ( $stats['total_feedback'] > 0 ) {
			$percentage = sprintf(
				/* translators: %s: a whole-number percentage, e.g. 75. */
				_x( '%s%%', 'percentage', 'dantian-policy-management' ),
				number_format_i18n( $stats['helpful_percentage'], 0 )
			);
			echo '<div>' . wp_kses(
				sprintf(
					/* translators: %s: percentage of readers who found the item helpful, e.g. 75%. */
					esc_html__( '%s positive', 'dantian-policy-management' ),
					'<strong>' . esc_html( $percentage ) . '</strong>'
				),
				self::STAT_ALLOWED_HTML
			) . '</div>';
		}
		echo '</div>';

		if ( empty( $comments ) ) {
			echo '<p class="dpma-feedback-empty">' . esc_html__( 'No written feedback yet.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		// A full window may be only the newest part of the comments. The total is
		// counted only then, so the common case costs no extra query.
		if ( count( $comments ) >= $comment_limit ) {
			$total_comments = $this->get_comment_count( $post->ID );
			if ( $total_comments > $comment_limit ) {
				printf(
					'<p class="dpma-feedback-truncated">%s</p>',
					esc_html(
						sprintf(
							/* translators: 1: number of comments shown, 2: total number of comments. */
							_n( 'Showing the latest %1$s of %2$s comment.', 'Showing the latest %1$s of %2$s comments.', $total_comments, 'dantian-policy-management' ),
							number_format_i18n( $comment_limit ),
							number_format_i18n( $total_comments )
						)
					)
				);
			}
		}

		echo '<div class="dpma-admin-root"><div class="dpma-table-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Feedback comments', 'dantian-policy-management' ) . '">';
		echo '<table class="widefat striped dpma-feedback-table">';
		echo '<thead><tr>';
		echo '<th>' . esc_html__( 'Date', 'dantian-policy-management' ) . '</th>';
		echo '<th>' . esc_html__( 'User', 'dantian-policy-management' ) . '</th>';
		echo '<th>' . esc_html__( 'Comment', 'dantian-policy-management' ) . '</th>';
		echo '</tr></thead><tbody>';

		$show_identity = self::viewer_may_see_commenters( $post );

		// Load every commenter in one query so the per-row get_userdata() below
		// reads the user cache instead of querying once per comment. Nothing is
		// loaded for a viewer who will not see the names.
		$commenter_ids = array_values( array_unique( array_filter( array_map( 'intval', array_column( $comments, 'user_id' ) ) ) ) );
		if ( $show_identity && array() !== $commenter_ids ) {
			cache_users( $commenter_ids );
		}

		foreach ( $comments as $entry ) {
			// Who wrote a comment is not shown to someone who can merely edit this post.
			$user_display = '—';
			if ( $show_identity ) {
				$user_display = __( 'Anonymous', 'dantian-policy-management' );
				if ( ! empty( $entry['user_id'] ) ) {
					$user = get_userdata( (int) $entry['user_id'] );
					if ( $user ) {
						$user_display = $user->display_name;
					}
				}
			}

			echo '<tr>';
			printf( '<td class="dpma-feedback-date">%s</td>', esc_html( Clock::format_utc_for_site( (string) $entry['created_at'], (string) get_option( 'date_format' ), '—' ) ) );
			printf( '<td>%s</td>', esc_html( $user_display ) );
			printf( '<td>%s</td>', esc_html( $entry['feedback_text'] ) );
			echo '</tr>';
		}

		echo '</tbody></table></div></div>';
	}
}
