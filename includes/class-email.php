<?php
/**
 * Email Manager
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-approver-rule.php';
require_once __DIR__ . '/class-atomic.php';

/**
 * Class Email
 *
 * Handles all email notifications for the plugin.
 */
class Email {

	/**
	 * Singleton instance
	 *
	 * @var Email|null
	 */
	private static ?Email $instance = null;

	/**
	 * Option holding the pending re-acknowledgement mail jobs, keyed by document ID (one job per document).
	 *
	 * Each job is `array( document_id, new_version, after, tries )`: `after` is the
	 * highest user ID already mailed (the drain resumes after it), `tries` counts
	 * attempts at the current position.
	 */
	private const QUEUE_OPTION = 'dpma_ack_invalidation_queue';

	/**
	 * Name of the plugin mutex ({@see Atomic}) that serialises queue read-modify-writes.
	 */
	private const QUEUE_LOCK_NAME = 'ack_invalidation_queue';

	/**
	 * Seconds after which a held queue lock is treated as abandoned.
	 */
	private const QUEUE_LOCK_TTL = 30;

	/**
	 * Milliseconds to wait for the queue lock before proceeding unlocked.
	 */
	private const QUEUE_LOCK_WAIT_MS = 250;

	/**
	 * Name of the plugin mutex ({@see Atomic}) that makes one drain run exclusive.
	 *
	 * The queue lock above serialises single writes to the queue; it cannot stop two
	 * overlapping cron runs reading the same cursor and mailing the same batch.
	 */
	private const DRAIN_LEASE_NAME = 'ack_invalidation_drain';

	/**
	 * Seconds after which a held drain lease is treated as abandoned: well past a
	 * run, which stops at the tick deadline ({@see Bulk_Reminder_Queue::tick_seconds()})
	 * plus the one mail in hand, so a live run is not taken over, while a run that
	 * died without releasing frees the queue for the next one.
	 */
	private const DRAIN_LEASE_TTL = 300;

	/**
	 * Most recipients mailed per drain run; the run also stops at the tick deadline.
	 * The drain reschedules itself while work remains, so one run never turns into a
	 * request-length mail blast.
	 */
	private const DRAIN_BATCH_SIZE = 100;

	/**
	 * Mails between saves of a job's cursor: a killed run mails at most this many
	 * people a second time.
	 */
	private const DRAIN_CHECKPOINT_EVERY = 10;

	/**
	 * Attempts at one queue position before the job is abandoned, so a recipient
	 * that kills the process every time cannot loop the drain forever.
	 */
	private const DRAIN_MAX_TRIES = 3;

	/**
	 * Get singleton instance
	 *
	 * @return Email
	 */
	public static function instance(): Email {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		add_action( 'dpma_acknowledgement_recorded', array( $this, 'send_acknowledgement_confirmation' ), 10, 3 );
		add_action( 'dpma_acknowledgements_invalidated', array( $this, 'notify_acknowledgements_invalidated' ), 10, 2 );
		add_action( 'dpma_drain_ack_invalidations', array( $this, 'drain_invalidation_queue' ) );
		add_action( 'dpma_suggestion_approved', array( $this, 'send_suggestion_approved_notification' ), 10, 3 );
		add_action( 'dpma_suggestion_rejected', array( $this, 'send_suggestion_rejected_notification' ), 10, 3 );

		// Version approval workflow emails.
		// F-S25-01 — a held version's approval request is queued here, and sent by
		// the mail queue, which mints its link and fires dpma_version_pending_approval.
		add_action( 'dpma_version_held', array( $this, 'queue_version_approval_request' ), 10, 2 );
		add_action( 'dpma_version_pending_approval', array( $this, 'send_version_approval_request' ), 10, 3 );
		add_action( 'dpma_version_rejected', array( $this, 'send_version_rejected_notification' ), 10, 3 );

		// D0078 — a link is bound to whoever may sign, so a change of owner kills it
		// silently: the new owner, or the next rung, is sent a fresh one. The daily
		// pass catches what no write announces, such as an owner's role changing.
		add_action( 'add_option_dpma_document_owner_assignments', array( $this, 'on_owner_assignments_added' ), 10, 2 );
		add_action( 'update_option_dpma_document_owner_assignments', array( $this, 'on_owner_assignments_updated' ), 10, 2 );
		add_action( 'added_post_meta', array( $this, 'on_post_meta_written' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'on_post_meta_written' ), 10, 3 );
		add_action( 'deleted_post_meta', array( $this, 'on_post_meta_written' ), 10, 3 );
		add_action( 'dpma_daily_review_check', array( $this, 'check_stalled_approvals' ) );

		// B-L4 — per-user reminder-email opt-out, surfaced on the user's own
		// profile screen (and, for an admin editing someone else, the same
		// screen with an object-level authorization check on save).
		add_action( 'show_user_profile', array( $this, 'render_reminder_optout_field' ) );
		add_action( 'edit_user_profile', array( $this, 'render_reminder_optout_field' ) );
		add_action( 'personal_options_update', array( $this, 'save_reminder_optout_field' ) );
		add_action( 'edit_user_profile_update', array( $this, 'save_reminder_optout_field' ) );
	}

	/**
	 * Get from name
	 *
	 * `get_option()`'s default only covers an ABSENT option; a cleared field is
	 * saved as '' and would leave the header as `From:  <address>`. A blank name
	 * falls back to the site name. Both are decoded to plain text: the header is
	 * not HTML (F15-08).
	 *
	 * @return string
	 */
	private function get_from_name(): string {
		$name = trim( (string) get_option( 'dpma_email_from_name', '' ) );
		if ( '' === $name ) {
			$name = (string) get_bloginfo( 'name' );
		}

		return wp_specialchars_decode( $name, ENT_QUOTES );
	}

	/**
	 * Get from email
	 *
	 * A cleared or invalid address makes no From header at all (see
	 * get_headers()): PHPMailer::setFrom() throws on an invalid address, and the
	 * site administrator's own address is not borrowed as a fallback, so
	 * wp_mail() applies WordPress's default sender instead (PV-F-S15-03).
	 *
	 * @return string A valid address, or '' for "use the WordPress default".
	 */
	private function get_from_email(): string {
		$address = (string) get_option( 'dpma_email_from_address', '' );

		return is_email( $address ) ? $address : '';
	}

	/**
	 * Set email headers
	 *
	 * The plugin's From header is sent only when the site administrator set a
	 * valid sender address. Otherwise it is omitted and wp_mail() uses core's
	 * default (`wordpress@` plus the site host), so nothing here exposes a
	 * personal mailbox.
	 *
	 * @return array
	 */
	private function get_headers(): array {
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );

		$from_email = $this->get_from_email();
		if ( '' !== $from_email ) {
			$headers[] = sprintf( 'From: %s <%s>', $this->get_from_name(), $from_email );
		}

		return $headers;
	}

	/**
	 * Build a subject line, using a custom template from settings if available.
	 *
	 * @param string $template_key Key matching get_email_template_keys() (e.g. 'ack_confirmation').
	 * @param string $fallback     Default subject text (without site prefix).
	 * @param string $title        Document title to substitute for {title} placeholder.
	 * @return string Fully prefixed subject line.
	 */
	private function build_subject( string $template_key, string $fallback, string $title = '' ): string {
		$custom = get_option( 'dpma_email_subject_' . $template_key, '' );
		$text   = ! empty( $custom ) ? $custom : $fallback;

		if ( '' !== $title ) {
			$text = str_replace( '{title}', $title, $text );
		}

		// The subject is a plain-text header: the site name and titles are HTML-context
		// strings (`&amp;`, `&#039;`), so decode them as core's own emails do (F15-08).
		return sprintf(
			'[%s] %s',
			wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			wp_specialchars_decode( $text, ENT_QUOTES )
		);
	}

	/**
	 * D0067 — how a mail names a document to the person it is addressed to.
	 *
	 * Asked on the RECIPIENT's behalf ({@see Visibility::user_can_see_title_as()}),
	 * never the sender's, the cron run's or the acting admin's: a document they may
	 * not view is named with {@see Visibility::masked_title()} and its link is ''
	 * (a permalink carries the title-derived slug), so the template drops the
	 * button. The mail itself still goes: the obligation it reports stands, and
	 * D0067 names a hidden document neutrally rather than leaving it out.
	 *
	 * @param int    $document_id  Document ID.
	 * @param int    $recipient_id Recipient's user ID (0 = an address with no account).
	 * @param string $url          The link the mail carries for a recipient who may view the document.
	 * @return array{title:string,url:string,visible:bool} Plain-text title or mask, the link ('' when masked), and whether the recipient may see the title.
	 */
	private function document_for_recipient( int $document_id, int $recipient_id, string $url ): array {
		$visibility = Visibility::instance();
		$visible    = $visibility->user_can_see_title_as( $document_id, $recipient_id );

		return array(
			'title'   => $visible ? $visibility->title_for_user( $document_id, $recipient_id ) : $visibility->masked_title( $document_id ),
			'url'     => $visible ? $url : '',
			'visible' => $visible,
		);
	}

	/**
	 * {@see document_for_recipient()} for a multi-document mail's rows.
	 *
	 * Each row that names a `document_id` is copied with its `document_title` and
	 * `document_url` resolved for this recipient: a caller's descriptor (one built
	 * once per document and shared across recipients) is never trusted for the
	 * title, nor rewritten. A row without a `document_id` is the caller's own
	 * text and is kept as given. The gate meta of every document is primed first.
	 *
	 * @param array<int,mixed> $rows         Outstanding-document rows (objects).
	 * @param int              $recipient_id Recipient's user ID.
	 * @return array<int,mixed> The rows, in the given order.
	 */
	private function documents_for_recipient( array $rows, int $recipient_id ): array {
		$ids = array();
		foreach ( $rows as $row ) {
			if ( is_object( $row ) && ! empty( $row->document_id ) ) {
				$ids[] = (int) $row->document_id;
			}
		}
		if ( array() === $ids ) {
			return $rows;
		}
		Visibility::instance()->prime_gate_meta( $ids );

		$named_rows = array();
		foreach ( $rows as $row ) {
			if ( is_object( $row ) && ! empty( $row->document_id ) ) {
				$row                 = clone $row;
				$named               = $this->document_for_recipient( (int) $row->document_id, $recipient_id, (string) get_permalink( (int) $row->document_id ) );
				$row->document_title = $named['title'];
				$row->document_url   = $named['url'];
			}
			$named_rows[] = $row;
		}
		return $named_rows;
	}

	/**
	 * Acknowledgement confirmation: hook callback of `dpma_acknowledgement_recorded`.
	 *
	 * F-S32-03 — the mail is queued, not sent inside the member's acknowledge
	 * request (or the proxy-acknowledge AJAX): one transport round-trip is latency on
	 * the plugin's main member action. It goes onto the same background queue as the
	 * other reminder mail, which sends it within about a minute, and carries the
	 * moment of acknowledgement so the email states that time, not the send time.
	 * The method keeps its name and signature, so a site that unhooks it from the
	 * action still switches the confirmation off.
	 *
	 * @param int    $document_id Document ID.
	 * @param int    $user_id     User ID.
	 * @param string $version     Version acknowledged.
	 */
	public function send_acknowledgement_confirmation( int $document_id, int $user_id, string $version ): void {
		$acknowledged_at = time();

		Bulk_Reminder_Queue::enqueue_items(
			Bulk_Reminder_Queue::KIND_ACK_CONFIRMATION,
			array(
				array(
					'key'             => sprintf( 'ackc_%d_%d_%d', $document_id, $user_id, $acknowledged_at ),
					'user_id'         => $user_id,
					'document_id'     => $document_id,
					'version'         => $version,
					'acknowledged_at' => $acknowledged_at,
				),
			)
		);
	}

	/**
	 * Send an acknowledgement confirmation now (the queue's send step).
	 *
	 * @param int    $document_id     Document ID.
	 * @param int    $user_id         User ID.
	 * @param string $version         Version acknowledged.
	 * @param int    $acknowledged_at Unix time of the acknowledgement; 0 = now.
	 */
	public function deliver_acknowledgement_confirmation( int $document_id, int $user_id, string $version, int $acknowledged_at = 0 ): void {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return;
		}

		$document = get_post( $document_id );
		if ( ! $document ) {
			return;
		}

		$named = $this->document_for_recipient( $document_id, $user_id, (string) get_permalink( $document_id ) );

		$subject = $this->build_subject(
			'ack_confirmation',
			/* translators: {title} is replaced with the document title; do not translate it. */
			__( 'Acknowledgement Confirmed: {title}', 'dantian-policy-management' ),
			$named['title']
		);

		$message = $this->render_template(
			'acknowledgement-confirmation',
			array(
				'user_name'           => $user->display_name,
				'document_title'      => $named['title'],
				'document_url'        => $named['url'],
				'document_restricted' => ! $named['visible'],
				'version'             => $version,
				'date'                => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $acknowledged_at > 0 ? $acknowledged_at : time() ),
				'site_name'           => get_bloginfo( 'name' ),
			)
		);

		wp_mail( $user->user_email, $subject, $message, $this->get_headers() );
	}

	/**
	 * Send acknowledgement reminder
	 *
	 * @param object $ack  Acknowledgement record.
	 * @param int    $days Days until expiry.
	 */
	public function send_acknowledgement_reminder( object $ack, int $days ): void {
		$user = get_userdata( $ack->user_id );
		if ( ! $user ) {
			return;
		}

		// B-L4 — per-user opt-out for REMINDER emails (scheduled reminders,
		// overdue follow-ups, campaign reminders and queued manual
		// reminders). Every other compliance-required email, such as the
		// acknowledgement confirmation, always sends regardless of this
		// preference; opting out changes delivery of reminders, not whether
		// the acknowledgement is required or how it is counted. No personal
		// data is logged here — this is the entire gate.
		if ( (bool) get_user_meta( $ack->user_id, '_dpma_ack_reminder_optout', true ) ) {
			return;
		}

		$document = get_post( $ack->document_id );
		if ( ! $document ) {
			return;
		}

		$named = $this->document_for_recipient( (int) $ack->document_id, (int) $ack->user_id, (string) get_permalink( $ack->document_id ) );

		$subject = $this->build_subject(
			'ack_reminder',
			/* translators: {title} is replaced with the document title; do not translate it. */
			__( 'Acknowledgement Expiring Soon: {title}', 'dantian-policy-management' ),
			$named['title']
		);

		$message = $this->render_template(
			'acknowledgement-reminder',
			array(
				'user_name'           => $user->display_name,
				'document_title'      => $named['title'],
				'document_url'        => $named['url'],
				'document_restricted' => ! $named['visible'],
				'days_remaining'      => $days,
				// `expires_at` is a UTC column instant (calculate_expiry_date() writes it
				// with gmdate()): parse it as UTC and show it in the site zone.
				'expires_at'          => Clock::format_utc_for_site( (string) $ack->expires_at, (string) get_option( 'date_format' ) ),
				'site_name'           => get_bloginfo( 'name' ),
			)
		);

		wp_mail( $user->user_email, $subject, $message, $this->get_headers() );
	}

	/**
	 * WS6-B1 — overdue acknowledgement follow-up (repeat-after-due).
	 *
	 * Sent by Cron::dispatch_overdue_reminders() when an acknowledgement is
	 * past its expiry and the document's risk tier sets an overdue repeat
	 * interval. Mirrors send_acknowledgement_reminder() with overdue wording.
	 *
	 * @param object $ack          Acknowledgement row (joined with user + post).
	 * @param int    $days_overdue Whole days past the expiry date.
	 * @param bool   $repeats      Whether further follow-ups come after this one. False
	 *                             for the single follow-up of an unrated document.
	 */
	public function send_overdue_acknowledgement_reminder( object $ack, int $days_overdue, bool $repeats = false ): void {
		$user = get_userdata( $ack->user_id );
		if ( ! $user ) {
			return;
		}

		// B-L4 — this is a repeat REMINDER (the overdue follow-up cadence), so
		// it is in scope for the same reminder opt-out as
		// send_acknowledgement_reminder(). Acknowledgement is still
		// required.
		if ( (bool) get_user_meta( $ack->user_id, '_dpma_ack_reminder_optout', true ) ) {
			return;
		}

		$document = get_post( $ack->document_id );
		if ( ! $document ) {
			return;
		}

		// R-05b — a row invalidated by a version bump is not "expired": a new
		// version requires re-acknowledgement. Either way `expires_at` is a UTC
		// column instant (the invalidation moment, or the date-expiry boundary
		// written with gmdate()), shown below in the site zone.
		$is_version = isset( $ack->reason ) && 'version' === $ack->reason;
		$named      = $this->document_for_recipient( (int) $ack->document_id, (int) $ack->user_id, (string) get_permalink( $ack->document_id ) );

		if ( $is_version ) {
			$subject = $this->build_subject(
				'ack_overdue',
				/* translators: {title} is replaced with the document title; do not translate it. */
				__( 'New Version Requires Acknowledgement: {title}', 'dantian-policy-management' ),
				$named['title']
			);
		} else {
			$subject = $this->build_subject(
				'ack_overdue',
				/* translators: {title} is replaced with the document title; do not translate it. */
				__( 'Acknowledgement Overdue: {title}', 'dantian-policy-management' ),
				$named['title']
			);
		}

		$message = $this->render_template(
			'acknowledgement-overdue',
			array(
				'user_name'           => $user->display_name,
				'document_title'      => $named['title'],
				'document_url'        => $named['url'],
				'document_restricted' => ! $named['visible'],
				'days_overdue'        => $days_overdue,
				'repeats'             => $repeats,
				'expired_at'          => Clock::format_utc_for_site( (string) $ack->expires_at, (string) get_option( 'date_format' ) ),
				'site_name'           => get_bloginfo( 'name' ),
				'reason'              => $is_version ? 'version' : 'expired',
				'version'             => $is_version ? (string) get_post_meta( (int) $ack->document_id, 'dpma_current_version', true ) : '',
			)
		);

		wp_mail( $user->user_email, $subject, $message, $this->get_headers() );
	}

	/**
	 * Send document review reminder to owner.
	 *
	 * F-S27-01 (D0067) — the owner gets no title bypass: an owner outside the
	 * document's audience is sent the reminder with the neutral label and no
	 * link ({@see document_for_recipient()}), and the masked send is logged with
	 * the document ID so a misassigned owner surfaces.
	 *
	 * @param int    $document_id   Document ID.
	 * @param int    $owner_user_id Owner user ID.
	 * @param int    $days_until    Days until review is due.
	 * @param string $review_date   Review date (Y-m-d), a day on the site's calendar.
	 */
	public function send_document_review_reminder( int $document_id, int $owner_user_id, int $days_until, string $review_date ): void {
		$owner = get_userdata( $owner_user_id );
		if ( ! $owner ) {
			return;
		}

		$document = get_post( $document_id );
		if ( ! $document ) {
			return;
		}

		$named = $this->document_for_recipient( $document_id, $owner_user_id, (string) get_permalink( $document_id ) );
		if ( ! $named['visible'] ) {
			// The owner is not in the document's audience: the review obligation
			// stands, so the reminder still goes, but the assignment wants a look.
			Event_Log::warning( 'review_reminder_masked', array( 'document_id' => $document_id ) );
		}

		$subject = $this->build_subject(
			'review_reminder',
			$days_until < 0
				/* translators: {title} is replaced with the document title; do not translate it. */
				? __( 'Review Overdue: {title}', 'dantian-policy-management' )
				/* translators: {title} is replaced with the document title; do not translate it. */
				: __( 'Review Due: {title}', 'dantian-policy-management' ),
			$named['title']
		);

		$message = $this->render_template(
			'document-review-reminder',
			array(
				'user_name'      => $owner->display_name,
				'document_title' => $named['title'],
				'document_url'   => $named['url'],
				'days_remaining' => $days_until,
				// A review date is a day on the site's calendar, not a UTC instant.
				'review_date'    => Clock::format_local_date( $review_date, (string) get_option( 'date_format' ) ),
				'site_name'      => get_bloginfo( 'name' ),
			)
		);

		wp_mail( $owner->user_email, $subject, $message, $this->get_headers() );
	}

	/**
	 * Queue the approval request for a held version (F-S25-01).
	 *
	 * Hooked to `dpma_version_held`, which fires in the request that held the
	 * change. The request is not mailed there: it goes on the one background mail
	 * queue as the document id alone, and the queue's run mints the link and
	 * mails it (Meta_Fields::deliver_approval_request()). One queued request per
	 * document: a second hold before the queue runs adds nothing, and the run
	 * sends from the entry pending then.
	 *
	 * @param int   $document_id Document ID.
	 * @param array $pending     The pending entry (unused: the queue reads the entry pending when it runs).
	 */
	public function queue_version_approval_request( int $document_id, array $pending = array() ): void {
		unset( $pending );
		if ( $document_id <= 0 || ! get_option( 'dpma_approval_notify_email', true ) ) {
			return;
		}

		Bulk_Reminder_Queue::enqueue_items(
			Bulk_Reminder_Queue::KIND_APPROVAL_REQUEST,
			array(
				array(
					'key'         => 'apr_' . $document_id,
					'document_id' => $document_id,
				),
			)
		);
	}

	/**
	 * Send the version approval request email to its recipients, now.
	 *
	 * The mail queue's send step: hooked to `dpma_version_pending_approval`,
	 * which Meta_Fields fires from the queue's run once the link is minted and
	 * stored (whether the request goes out at all is decided there, by the
	 * `dpma_send_version_approval_email` filter). Every recipient gets the same
	 * link, in this run.
	 *
	 * @param int    $document_id Document ID.
	 * @param array  $pending     The proposed changelog entry.
	 * @param string $token       Approval token.
	 */
	public function send_version_approval_request( int $document_id, array $pending, string $token ): void {
		$document = get_post( $document_id );
		if ( ! $document ) {
			return;
		}

		// S1-1 — a first publish: the document is new and not yet published.
		$initial = ! empty( $pending['initial'] );

		$recipients = $this->resolve_approval_recipients( $document_id );
		if ( empty( $recipients ) ) {
			return;
		}

		$author      = get_userdata( $pending['author'] ?? 0 );
		$author_name = $author ? $author->display_name : __( 'Unknown', 'dantian-policy-management' );

		$approve_url = add_query_arg(
			array(
				'rest_route' => '/dpma/v1/approve-version',
				'token'      => $token,
				'post_id'    => $document_id,
			),
			home_url( '/' )
		);

		// R101-19 (owner decision D-6): the owner can reject from the email as well as
		// approve. Same one-time token; the reject route renders a reason form on GET
		// and only mutates on that form's POST (mail scanners prefetch GET links).
		$reject_url = add_query_arg(
			array(
				'rest_route' => '/dpma/v1/reject-version',
				'token'      => $token,
				'post_id'    => $document_id,
			),
			home_url( '/' )
		);

		// F22-07 — the preview link carries a derived read-only token, never the
		// approval token that the two links above authorise a decision with.
		$preview_url = add_query_arg(
			array(
				'dpma_preview_version' => '1',
				'dpma_preview_token'   => Visibility::preview_token_for( $token ),
			),
			get_permalink( $document_id )
		);
		// D0078 — an approver need not edit, so this goes to the signed-in preview and
		// its decision panel, not the editor. No token: it asks them to sign in.
		$decide_url = wp_login_url( add_query_arg( array( 'dpma_preview_version' => '1' ), (string) get_permalink( $document_id ) ) );

		// One load of every recipient for the view check below, which reads the user and
		// their meta. The administrator fallback may be an address with no account (0).
		cache_users( array_values( array_filter( array_map( 'intval', array_column( $recipients, 'user_id' ) ) ) ) );

		foreach ( $recipients as $recipient ) {
			// D0067 — named for each recipient. One who may not view the document gets
			// the neutral label, and neither the preview (it rides on the permalink's
			// slug) nor the change description, which may quote the document.
			$named = $this->document_for_recipient( $document_id, (int) ( $recipient['user_id'] ?? 0 ), $decide_url );

			$subject = $initial
				? $this->build_subject(
					'version_approval_initial',
					/* translators: {title} is replaced with the document title; do not translate it. */
					__( 'Approval required to publish: {title}', 'dantian-policy-management' ),
					$named['title']
				)
				: $this->build_subject(
					'version_approval',
					/* translators: {title} is replaced with the document title; do not translate it. */
					__( 'Version Approval Required: {title}', 'dantian-policy-management' ),
					$named['title']
				);

			$message = $this->render_template(
				'version-approval-request',
				array(
					'is_initial'          => $initial,
					'user_name'           => $recipient['name'],
					'document_title'      => $named['title'],
					'document_url'        => $named['url'],
					'document_restricted' => ! $named['visible'],
					'version'             => $pending['version'] ?? '',
					'change_type'         => $pending['type'] ?? 'patch',
					'description'         => $named['visible'] ? ( $pending['description'] ?? '' ) : '',
					'author_name'         => $author_name,
					// F-S30-02 — everyone the rule asks is named, so reads the document
					// (D0078). What stays masked is an address no such account holds,
					// such as `admin_email` with no account: nobody there can sign, so
					// the mail carries neither decision link, nor the token they ride
					// on, and the template says who can act.
					'approve_url'         => $named['visible'] ? $approve_url : '',
					'reject_url'          => $named['visible'] ? $reject_url : '',
					'preview_url'         => $named['visible'] ? $preview_url : '',
					'site_name'           => get_bloginfo( 'name' ),
				)
			);

			wp_mail( $recipient['email'], $subject, $message, $this->get_headers() );
		}
	}

	/**
	 * Who is asked to approve a held change to $document_id.
	 *
	 * The person the link signs for (Approver_Rule::link_signer()), so an owner who
	 * may not sign is never mailed a link; otherwise the account holding the
	 * `admin_email` address, when it may decide this change, so a site with no owner
	 * gets one mail rather than one per Editor; otherwise the users holding an
	 * eligible role (read through the Audience ceiling, so a broad role cannot
	 * materialise the whole user table); otherwise the `admin_email` address itself.
	 * A held change must reach someone, or it waits silently.
	 *
	 * Below the first rung the link has no name on it, so whoever holds it can use
	 * it: every rung leaves out an author who may not sign (D0079), or they could
	 * approve their own change with nothing on the record to say so.
	 *
	 * Each recipient carries the user ID the mail names the document for
	 * (D0067); the administrator fallback is the account that holds the
	 * `admin_email` address, or 0 when none does.
	 *
	 * @param int $document_id Document ID.
	 * @return array<int,array{name:string,email:string,user_id:int}> Recipients, deduplicated by address.
	 */
	protected function resolve_approval_recipients( int $document_id ): array {
		$owner_id = Approver_Rule::link_signer( $document_id );
		$owner    = $owner_id ? get_userdata( $owner_id ) : null;

		if ( $owner && '' !== (string) $owner->user_email ) {
			return array(
				array(
					'name'    => (string) $owner->display_name,
					'email'   => (string) $owner->user_email,
					'user_id' => $owner_id,
				),
			);
		}

		$admin_email = (string) get_option( 'admin_email', '' );
		$admin       = '' !== $admin_email ? get_user_by( 'email', $admin_email ) : false;
		$admin_id    = $admin ? (int) $admin->ID : 0;
		$admin_row   = array(
			array(
				'name'    => __( 'Administrator', 'dantian-policy-management' ),
				'email'   => $admin_email,
				'user_id' => $admin_id,
			),
		);

		$admin_may_sign = 0 === $admin_id || Approver_Rule::author_may_sign( $document_id, $admin_id );
		if ( $admin_id > 0 && $admin_may_sign && Approver_Rule::is_eligible( $admin_id ) ) {
			return $admin_row;
		}

		$recipients = $this->eligible_role_recipients( $document_id );
		if ( ! empty( $recipients ) ) {
			return $recipients;
		}

		return '' !== $admin_email && $admin_may_sign ? $admin_row : array();
	}

	/**
	 * The holders of an eligible role, as approval-request recipients, less an
	 * author who may not sign.
	 *
	 * @param int $document_id Document ID.
	 * @return array<int,array{name:string,email:string,user_id:int}> Recipients, deduplicated by address.
	 */
	private function eligible_role_recipients( int $document_id ): array {
		$approver_ids = array_map( 'intval', Audience::get_user_ids_for_roles( Approver_Rule::eligible_roles() ) );
		$approver_ids = array_values(
			array_filter(
				$approver_ids,
				static fn( int $user_id ): bool => Approver_Rule::author_may_sign( $document_id, $user_id )
			)
		);
		if ( empty( $approver_ids ) ) {
			return array();
		}

		// One users query for every approver (the three columns the address list
		// needs) rather than get_userdata() each. Sending loads the people it mails
		// in one go for the D0067 view check ({@see send_version_approval_request()}).
		// Walked in the role query's order, so the first address wins as before.
		$approvers = array();
		$rows      = get_users(
			array(
				'include' => $approver_ids,
				'fields'  => array( 'ID', 'user_email', 'display_name' ),
			)
		);
		foreach ( $rows as $row ) {
			$approvers[ (int) $row->ID ] = $row;
		}

		$recipients = array();
		foreach ( $approver_ids as $user_id ) {
			$approver = $approvers[ $user_id ] ?? null;
			$address  = $approver ? (string) $approver->user_email : '';
			if ( '' !== $address ) {
				$recipients[ strtolower( $address ) ] = array(
					'name'    => (string) $approver->display_name,
					'email'   => $address,
					'user_id' => (int) $user_id,
				);
			}
		}

		return array_values( $recipients );
	}

	/**
	 * Tell the administrator and the document's owner that a held change is blocked:
	 * its owner can no longer approve it (D0078).
	 *
	 * Meta_Fields::flag_stalled_approval() calls this once per pending entry. It
	 * carries no decision link: the people who can sign are asked separately, by the
	 * approval request. An owner who lost the right to see the document gets the
	 * neutral label, like any other recipient (D0067).
	 *
	 * @param int   $document_id Document ID.
	 * @param array $pending     The pending changelog entry.
	 */
	public function send_approval_blocked_notice( int $document_id, array $pending ): void {
		if ( ! get_option( 'dpma_approval_notify_email', true ) ) {
			return;
		}

		$recipients  = array();
		$admin_email = (string) get_option( 'admin_email', '' );
		if ( '' !== $admin_email ) {
			$admin = get_user_by( 'email', $admin_email );

			$recipients[ strtolower( $admin_email ) ] = array(
				'name'    => __( 'Administrator', 'dantian-policy-management' ),
				'email'   => $admin_email,
				'user_id' => $admin ? (int) $admin->ID : 0,
			);
		}

		$owner_id = Approver_Rule::document_owner( $document_id );
		$owner    = $owner_id > 0 ? get_userdata( $owner_id ) : false;
		if ( $owner && '' !== (string) $owner->user_email ) {
			$recipients[ strtolower( (string) $owner->user_email ) ] = array(
				'name'    => (string) $owner->display_name,
				'email'   => (string) $owner->user_email,
				'user_id' => $owner_id,
			);
		}

		$url = (string) ( get_edit_post_link( $document_id, 'raw' ) ?: get_permalink( $document_id ) );

		foreach ( $recipients as $recipient ) {
			$named = $this->document_for_recipient( $document_id, (int) $recipient['user_id'], $url );

			$subject = $this->build_subject(
				'approval_blocked',
				/* translators: {title} is replaced with the document title; do not translate it. */
				__( 'Approval blocked: {title}', 'dantian-policy-management' ),
				$named['title']
			);

			$message = $this->render_template(
				'approval-blocked',
				array(
					'user_name'      => $recipient['name'],
					'document_title' => $named['title'],
					'document_url'   => $named['url'],
					'version'        => $pending['version'] ?? '',
					'site_name'      => get_bloginfo( 'name' ),
				)
			);

			wp_mail( $recipient['email'], $subject, $message, $this->get_headers() );
		}
	}

	/**
	 * `add_option_dpma_document_owner_assignments` — the first assignments saved.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  The assignments.
	 */
	public function on_owner_assignments_added( $option, $value ): void {
		unset( $option );
		Meta_Fields::instance()->reissue_after_assignment_change( array(), (array) $value );
	}

	/**
	 * `update_option_dpma_document_owner_assignments` — owner titles moved.
	 *
	 * @param mixed $old_value The assignments before.
	 * @param mixed $value     The assignments now.
	 */
	public function on_owner_assignments_updated( $old_value, $value ): void {
		Meta_Fields::instance()->reissue_after_assignment_change( (array) $old_value, (array) $value );
	}

	/**
	 * `added_post_meta`, `updated_post_meta`, `deleted_post_meta` — a document given
	 * another owner title.
	 *
	 * @param mixed  $meta_id   Meta ID, or IDs on a delete (unused).
	 * @param mixed  $object_id Post ID.
	 * @param string $meta_key  Meta key.
	 */
	public function on_post_meta_written( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );
		if ( 'dpma_document_owner' === $meta_key ) {
			Meta_Fields::instance()->reissue_approval_request( (int) $object_id );
		}
	}

	/**
	 * `dpma_daily_review_check` — find the held changes that stalled since the last pass.
	 */
	public function check_stalled_approvals(): void {
		Meta_Fields::instance()->check_stalled_approvals();
	}

	/**
	 * Send notification to the author when their version is rejected.
	 *
	 * @param int    $document_id Document ID.
	 * @param array  $pending     The rejected changelog entry.
	 * @param string $reason      Rejection reason.
	 */
	public function send_version_rejected_notification( int $document_id, array $pending, string $reason ): void {
		$document = get_post( $document_id );
		if ( ! $document ) {
			return;
		}

		$author = get_userdata( $pending['author'] ?? 0 );
		if ( ! $author ) {
			return;
		}

		// D0067 — an author who may no longer view the document gets the neutral
		// label, and neither the change description nor the reason (both may quote it).
		$named = $this->document_for_recipient( $document_id, (int) $author->ID, (string) ( get_edit_post_link( $document_id, 'raw' ) ?: get_permalink( $document_id ) ) );

		$subject = $this->build_subject(
			'version_rejected',
			/* translators: {title} is replaced with the document title; do not translate it. */
			__( 'Version Change Rejected: {title}', 'dantian-policy-management' ),
			$named['title']
		);

		$message = $this->render_template(
			'version-rejected',
			array(
				'user_name'           => $author->display_name,
				'document_title'      => $named['title'],
				'document_url'        => $named['url'],
				'document_restricted' => ! $named['visible'],
				'version'             => $pending['version'] ?? '',
				'description'         => $named['visible'] ? ( $pending['description'] ?? '' ) : '',
				'reason'              => $named['visible'] ? $reason : '',
				'site_name'           => get_bloginfo( 'name' ),
			)
		);

		wp_mail( $author->user_email, $subject, $message, $this->get_headers() );
	}

	/**
	 * Queue re-acknowledgement notifications when acknowledgements are invalidated.
	 *
	 * Sending happens off-request via {@see self::drain_invalidation_queue()} so that
	 * a large audience never turns the triggering save/approve request into a
	 * synchronous mail blast (no external HTTP on the render path).
	 *
	 * @param int    $document_id Document ID.
	 * @param string $new_version New version number.
	 */
	public function notify_acknowledgements_invalidated( int $document_id, string $new_version ): void {
		$document = get_post( $document_id );
		if ( ! $document ) {
			return;
		}

		// One job per document: the audience is resolved per document at drain time, so
		// a second version of the same document replaces the version the job names
		// rather than queueing another full mailing. The cursor is kept: people already
		// told to re-acknowledge are not mailed again, and their link opens the current
		// version.
		$key = (string) $document_id;

		// Read-modify-write under the queue lock: two invalidations at once (a bulk
		// approve, two editors) must both keep their job.
		$this->update_queue(
			function ( array $queue ) use ( $key, $document_id, $new_version ): array {
				$after = isset( $queue[ $key ]['after'] ) ? (int) $queue[ $key ]['after'] : 0;

				$queue[ $key ] = array(
					'document_id' => $document_id,
					'new_version' => $new_version,
					'after'       => $after,
					'tries'       => 0,
				);
				return $queue;
			}
		);

		$this->arm_drain();
	}

	/**
	 * Make sure a drain event is pending, one minute out.
	 *
	 * @return void
	 */
	private function arm_drain(): void {
		if ( ! wp_next_scheduled( 'dpma_drain_ack_invalidations' ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'dpma_drain_ack_invalidations' );
		}
	}

	/**
	 * Drain the re-acknowledgement invalidation queue, sending the actual emails.
	 *
	 * Runs in cron context (via `dpma_drain_ack_invalidations`), not on the
	 * editor save/approve request. Re-resolves each document's outstanding
	 * audience at drain time so the send reflects the current state: the target
	 * audience is read as IDs and cut at the job's cursor, and only the people
	 * after it are put through the obligation (view) test, a chunk at a time until
	 * the batch is full ({@see Cron::get_users_needing_acknowledgement()}), so a
	 * run costs its batch rather than the whole audience (F-S32-02).
	 *
	 * Bounded and loss-free: a run mails at most DRAIN_BATCH_SIZE recipients and
	 * stops at the mail queue's tick deadline, though at least one mail goes; a job
	 * leaves the queue only once its last recipient has been mailed, and its position
	 * is saved every DRAIN_CHECKPOINT_EVERY mails and when the run stops, so a timeout
	 * or fatal part-way through resumes at the last checkpoint rather than dropping
	 * the rest. The queue is never cleared up front — jobs enqueued meanwhile are
	 * kept — and the next run is armed before any mail goes, because a killed run
	 * never reaches its last line.
	 *
	 * One run at a time: a run that finds another holding the drain lease mails
	 * nobody. It keeps a drain pending for a non-empty queue: the holder may be dead,
	 * in which case its armed event fires inside the lease and lands here.
	 */
	public function drain_invalidation_queue(): void {
		$lease = Atomic::acquire( self::DRAIN_LEASE_NAME, 0, self::DRAIN_LEASE_TTL );
		if ( null === $lease ) {
			if ( ! empty( $this->read_queue() ) ) {
				$this->arm_drain();
			}
			return;
		}

		try {
			$this->drain_invalidation_queue_locked();
		} finally {
			Atomic::release( self::DRAIN_LEASE_NAME, $lease );
		}
	}

	/**
	 * The drain run itself, called with the drain lease held.
	 *
	 * @return void
	 */
	private function drain_invalidation_queue_locked(): void {
		$queue = $this->read_queue();
		if ( empty( $queue ) ) {
			return;
		}

		$budget      = self::DRAIN_BATCH_SIZE;
		$deadline    = microtime( true ) + Bulk_Reminder_Queue::tick_seconds();
		$out_of_time = false;

		foreach ( $queue as $key => $job ) {
			if ( $budget <= 0 || $out_of_time ) {
				break;
			}

			$document_id = isset( $job['document_id'] ) ? (int) $job['document_id'] : 0;
			$new_version = isset( $job['new_version'] ) ? (string) $job['new_version'] : '';
			$after       = isset( $job['after'] ) ? (int) $job['after'] : 0;
			$tries       = isset( $job['tries'] ) ? (int) $job['tries'] : 0;

			$document = $document_id ? get_post( $document_id ) : null;
			if ( ! $document ) {
				// Nothing left to tell anyone about.
				$this->update_queued_job( (string) $key, null );
				continue;
			}

			if ( $tries >= self::DRAIN_MAX_TRIES ) {
				// A re-acknowledgement mailing that stops part-way is compliance-relevant,
				// so the give-up leaves a record. The cursor is a user ID, so it is not logged.
				Event_Log::warning(
					'ack_invalidation_mail_abandoned',
					array(
						'document_id' => $document_id,
						'new_version' => $new_version,
						'tries'       => $tries,
					)
				);
				$this->update_queued_job( (string) $key, null );
				continue;
			}

			// The window after the cursor, one past the budget to learn whether more
			// remains. Only the audience's IDs are read whole; the obligation (view)
			// test, the hydration and the mail are bounded by the batch (F-S32-02).
			$users = array_values(
				array_filter(
					$this->get_users_needing_reacknowledgement( $document_id, $after, $budget + 1 ),
					static fn( $user ): bool => (int) $user->ID > $after
				)
			);
			usort( $users, static fn( $a, $b ): int => (int) $a->ID <=> (int) $b->ID );

			$batch = array_slice( $users, 0, $budget );
			if ( empty( $batch ) ) {
				$this->update_queued_job( (string) $key, null );
				continue;
			}

			// Count the attempt BEFORE mailing: if this batch kills the process, the
			// next run sees it and gives up after DRAIN_MAX_TRIES instead of retrying forever.
			$job['tries'] = $tries + 1;
			$this->update_queued_job( (string) $key, $job );

			// Armed BEFORE mailing, and so outside the long run: a process killed below
			// never reaches the end of this method. On an emptied queue the event reads
			// one option and returns.
			$this->arm_drain();

			// The D0067 view check in each mail reads the user and their meta, which the
			// audience rows (three columns) do not bring: one load for the batch.
			cache_users( array_map( 'intval', array_column( $batch, 'ID' ) ) );

			$sent = 0;
			foreach ( $batch as $user ) {
				$this->deliver_reacknowledgement( $user, $document, $new_version );
				++$sent;
				$job['after'] = (int) $user->ID;

				// Checked after the mail, so a run always gets one out.
				$out_of_time = microtime( true ) >= $deadline;
				if ( $out_of_time ) {
					break;
				}

				// A recipient that kills the process is never passed by a checkpoint, so
				// `tries` still climbs to DRAIN_MAX_TRIES from the cursor before them.
				if ( 0 === $sent % self::DRAIN_CHECKPOINT_EVERY && $sent < count( $batch ) ) {
					$job['tries'] = 0;
					$this->update_queued_job( (string) $key, $job );
				}
			}
			$budget -= $sent;

			if ( $sent < count( $batch ) || count( $users ) > count( $batch ) ) {
				$job['tries'] = 0;
				$this->update_queued_job( (string) $key, $job );
			} else {
				$this->update_queued_job( (string) $key, null );
			}
		}

		if ( ! empty( $this->read_queue() ) ) {
			$this->arm_drain();
		}
	}

	/**
	 * Send one re-acknowledgement notice so that a failing send costs only its
	 * own recipient (seam for tests).
	 *
	 * Obs B-O1 (2026-11-09 advanced-smoke, fix review) — a send that threw (a mail
	 * plugin, a pre_wp_mail filter, a TypeError in either) used to end the drain.
	 * The same recipient threw on every retry, the recipients before them since
	 * the last checkpoint were mailed again each time, and after DRAIN_MAX_TRIES
	 * the rest of the audience was dropped. Through
	 * Bulk_Reminder_Queue::send_isolated() the throw is logged
	 * (`queued_mail_send_failed`, kind `reacknowledgement`) and the cursor moves
	 * past that one recipient. A real process death (out of memory, the time
	 * limit) is not a Throwable and never reaches a catch: the tries/checkpoint
	 * logic in the drain is what recovers from it.
	 *
	 * @param object   $user        Recipient row (ID, user_email, display_name).
	 * @param \WP_Post $document    Document.
	 * @param string   $new_version Version that invalidated the acknowledgement.
	 * @return void
	 */
	protected function deliver_reacknowledgement( object $user, \WP_Post $document, string $new_version ): void {
		Bulk_Reminder_Queue::send_isolated(
			fn() => $this->send_reacknowledgement_required( $user, $document, $new_version ),
			'reacknowledgement',
			(int) $user->ID,
			(int) $document->ID
		);
	}

	/**
	 * Users who still have to acknowledge a document (seam for tests).
	 *
	 * @param int      $document_id Document ID.
	 * @param int      $after       Only users with an ID above this.
	 * @param int|null $limit       At most this many users (null: all).
	 * @return object[] Users with ID, user_email and display_name, ordered by ID.
	 */
	protected function get_users_needing_reacknowledgement( int $document_id, int $after = 0, ?int $limit = null ): array {
		return Cron::instance()->get_users_needing_acknowledgement( $document_id, $after, $limit );
	}

	/**
	 * Set or remove one queued job, keeping every other job as it is on disk now.
	 *
	 * @param string                   $key Queue key.
	 * @param array<string,mixed>|null $job New job state, or null to remove it.
	 */
	private function update_queued_job( string $key, ?array $job ): void {
		$this->update_queue(
			static function ( array $queue ) use ( $key, $job ): array {
				if ( null === $job ) {
					unset( $queue[ $key ] );
				} elseif ( isset( $queue[ $key ] ) && is_array( $queue[ $key ] ) ) {
					// Only the drain's progress is written back: a newer version enqueued
					// while this run was mailing keeps the version it set.
					$queue[ $key ] = array_merge( $queue[ $key ], array_intersect_key( $job, array_flip( array( 'after', 'tries' ) ) ) );
				}
				return $queue;
			}
		);
	}

	/**
	 * Read-modify-write the queue option while holding the queue lock.
	 *
	 * `get_option` then `update_option` is not atomic: two requests doing it at once
	 * overwrite each other's change. The plugin mutex ({@see Atomic}) serialises them.
	 *
	 * @param callable $mutate Receives the current queue array, returns the new one.
	 */
	private function update_queue( callable $mutate ): void {
		// If the lock cannot be taken the holder died within the TTL (a live holder
		// finishes in milliseconds): proceed rather than drop the job.
		$token = Atomic::acquire( self::QUEUE_LOCK_NAME, self::QUEUE_LOCK_WAIT_MS, self::QUEUE_LOCK_TTL );

		try {
			update_option( self::QUEUE_OPTION, $mutate( $this->read_queue() ), false );
		} finally {
			if ( null !== $token ) {
				Atomic::release( self::QUEUE_LOCK_NAME, $token );
			}
		}
	}

	/**
	 * The queue as stored now, read past this process's cached copy.
	 *
	 * The queue lock serialises writers, but get_option() answers from the entry this
	 * process filled when it last read the option, and a drain run outlives the jobs
	 * other requests queue while it mails. Writing back from that copy would drop them.
	 *
	 * @return array<int|string,mixed> The queue option; empty when absent or malformed.
	 */
	private function read_queue(): array {
		Option_Lock::forget_cached( self::QUEUE_OPTION );

		$queue = get_option( self::QUEUE_OPTION, array() );

		return is_array( $queue ) ? $queue : array();
	}

	/**
	 * Send re-acknowledgement required notification
	 *
	 * @param object   $user        User object.
	 * @param \WP_Post $document    Document post.
	 * @param string   $new_version New version number.
	 */
	private function send_reacknowledgement_required( object $user, \WP_Post $document, string $new_version ): void {
		$named = $this->document_for_recipient( (int) $document->ID, (int) $user->ID, (string) get_permalink( $document->ID ) );

		$subject = $this->build_subject(
			'reack_required',
			/* translators: {title} is replaced with the document title; do not translate it. */
			__( 'Updated Document Requires Acknowledgement: {title}', 'dantian-policy-management' ),
			$named['title']
		);

		$message = $this->render_template(
			'reacknowledgement-required',
			array(
				'user_name'           => $user->display_name,
				'document_title'      => $named['title'],
				'document_url'        => $named['url'],
				'document_restricted' => ! $named['visible'],
				'version'             => $new_version,
				'site_name'           => get_bloginfo( 'name' ),
			)
		);

		wp_mail( $user->user_email, $subject, $message, $this->get_headers() );
	}

	/**
	 * Send consolidated compliance reminder to a user
	 *
	 * Sends a single email listing all outstanding acknowledgements for the user.
	 *
	 * @param int    $user_id           User ID.
	 * @param array  $outstanding_docs  Array of outstanding document objects. A row's title and link are
	 *                                  resolved here for this recipient from its `document_id` (D0067).
	 * @param int    $days_remaining    Days until the deadline (ignored when there is no deadline).
	 * @param string $compliance_date   The deadline as a full Y-m-d date, or '' when there is no deadline to state.
	 *                                  Anything that is not a real Y-m-d calendar date is treated as no deadline;
	 *                                  the email then names no deadline and omits the days-remaining box.
	 * @return bool True when the message was handed to wp_mail() and accepted; false when
	 *              nothing was sent (no such user, nothing outstanding, the user opted
	 *              out of reminders) or the mail transport refused it. Callers count
	 *              and record only a true.
	 */
	public function send_consolidated_compliance_reminder( int $user_id, array $outstanding_docs, int $days_remaining, string $compliance_date ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user || empty( $outstanding_docs ) ) {
			return false;
		}

		// B-L4 — this is a REMINDER (a rollup of outstanding acknowledgements),
		// so it is in scope for the same opt-out as
		// send_acknowledgement_reminder(). Acknowledgement is still required
		// and this consolidated nudge is the only thing suppressed.
		if ( (bool) get_user_meta( $user_id, '_dpma_ack_reminder_optout', true ) ) {
			return false;
		}

		// Format the deadline for display. The caller supplies the exact date (a campaign
		// Due Date, or the annual date already rolled to the next occurrence), so it is
		// formatted as given; no year is inferred. No valid date means no deadline.
		$formatted_date = '';
		if ( 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $compliance_date, $date_parts )
			&& checkdate( (int) $date_parts[2], (int) $date_parts[3], (int) $date_parts[1] )
		) {
			$formatted_date = Clock::format_local_date( $compliance_date, (string) get_option( 'date_format' ) );
		}

		$outstanding_docs  = $this->documents_for_recipient( $outstanding_docs, $user_id );
		$outstanding_count = count( $outstanding_docs );
		$subject           = $this->build_subject(
			'consolidated_compliance',
			sprintf(
				/* translators: %d: number of outstanding documents */
				_n(
					'Action Required: %d Document Awaiting Your Acknowledgement',
					'Action Required: %d Documents Awaiting Your Acknowledgement',
					$outstanding_count,
					'dantian-policy-management'
				),
				$outstanding_count
			)
		);

		$message = $this->render_template(
			'consolidated-compliance-reminder',
			array(
				'user_name'       => $user->display_name,
				'documents'       => $outstanding_docs,
				'document_count'  => count( $outstanding_docs ),
				'days_remaining'  => $days_remaining,
				'compliance_date' => $formatted_date,
				'site_name'       => get_bloginfo( 'name' ),
			)
		);

		return (bool) wp_mail( $user->user_email, $subject, $message, $this->get_headers() );
	}

	/**
	 * Suggestion approved: hook callback of `dpma_suggestion_approved`.
	 *
	 * S23-02 — the notice is queued, not sent: this action fires inside the moderator's
	 * request, while it holds the suggestion's claim. The method keeps its name and
	 * signature, so a site that unhooks it from the action still switches the mail off.
	 *
	 * @param int    $suggestion_id Suggestion ID.
	 * @param object $suggestion    Suggestion object.
	 * @param int    $reviewer_id   Reviewer user ID (unused: the send step reads the stored row).
	 */
	public function send_suggestion_approved_notification( int $suggestion_id, object $suggestion, int $reviewer_id ): void {
		unset( $reviewer_id );
		$this->queue_suggestion_decision( $suggestion_id, $suggestion, 'approved' );
	}

	/**
	 * Suggestion rejected: hook callback of `dpma_suggestion_rejected`.
	 *
	 * Queued, as {@see send_suggestion_approved_notification()} is.
	 *
	 * @param int    $suggestion_id Suggestion ID.
	 * @param object $suggestion    Suggestion object.
	 * @param int    $reviewer_id   Reviewer user ID (unused: the send step reads the stored row).
	 */
	public function send_suggestion_rejected_notification( int $suggestion_id, object $suggestion, int $reviewer_id ): void {
		unset( $reviewer_id );
		$this->queue_suggestion_decision( $suggestion_id, $suggestion, 'rejected' );
	}

	/**
	 * Put a decision notice on the background mail queue.
	 *
	 * The item names the suggester and no one else: `user_id` is what the eraser
	 * matches, so a reviewer's ID stays out of it and is read from the row at send.
	 *
	 * @param int    $suggestion_id Suggestion ID.
	 * @param object $suggestion    Suggestion object.
	 * @param string $decision      'approved' or 'rejected'.
	 */
	private function queue_suggestion_decision( int $suggestion_id, object $suggestion, string $decision ): void {
		Bulk_Reminder_Queue::enqueue_items(
			Bulk_Reminder_Queue::KIND_SUGGESTION_DECISION,
			array(
				array(
					'key'           => sprintf( 'sugg_%d_%s', $suggestion_id, $decision ),
					'user_id'       => (int) $suggestion->user_id,
					'suggestion_id' => $suggestion_id,
					'decision'      => $decision,
				),
			)
		);
	}

	/**
	 * Send a suggestion's decision notice now (the queue's send step).
	 *
	 * The row is read here, not carried in the item, so a suggestion, suggester or
	 * document that has gone since the decision sends nothing.
	 *
	 * @param int    $suggestion_id Suggestion ID.
	 * @param string $decision      'approved' or 'rejected'.
	 */
	public function deliver_suggestion_decision( int $suggestion_id, string $decision ): void {
		$approved = 'approved' === $decision;
		if ( ! $approved && 'rejected' !== $decision ) {
			return;
		}

		$suggestion = Edit_Suggestions::instance()->get_suggestion( $suggestion_id );
		if ( ! $suggestion ) {
			return;
		}

		$user = get_userdata( (int) $suggestion->user_id );
		if ( ! $user ) {
			return;
		}

		$document = get_post( (int) $suggestion->document_id );
		if ( ! $document ) {
			return;
		}

		$reviewer = get_userdata( (int) $suggestion->reviewed_by );

		// F-S27-02 (D0067) — the suggester's view right is asked now, not assumed
		// from when they suggested. A document they can no longer view is named
		// neutrally, with no link and without the review note, which may quote it.
		$named = $this->document_for_recipient( (int) $document->ID, (int) $suggestion->user_id, (string) get_permalink( $document->ID ) );

		$subject = $approved
			? $this->build_subject(
				'suggestion_approved',
				/* translators: {title} is replaced with the document title; do not translate it. */
				__( 'Your Edit Suggestion Was Approved: {title}', 'dantian-policy-management' ),
				$named['title']
			)
			: $this->build_subject(
				'suggestion_rejected',
				/* translators: {title} is replaced with the document title; do not translate it. */
				__( 'Your Edit Suggestion Was Not Accepted: {title}', 'dantian-policy-management' ),
				$named['title']
			);

		$message = $this->render_template(
			$approved ? 'suggestion-approved' : 'suggestion-rejected',
			array(
				'user_name'           => $user->display_name,
				'document_title'      => $named['title'],
				'document_url'        => $named['url'],
				'document_restricted' => ! $named['visible'],
				'reviewer_name'       => $reviewer ? $reviewer->display_name : __( 'A moderator', 'dantian-policy-management' ),
				'review_note'         => $named['visible'] ? ( $suggestion->review_note ?? '' ) : '',
				'site_name'           => get_bloginfo( 'name' ),
			)
		);

		wp_mail( $user->user_email, $subject, $message, $this->get_headers() );
	}

	/**
	 * Send an admin-initiated acknowledgement reminder.
	 *
	 * Called by the Ack Admin AJAX handlers. Uses the same HTML pipeline as
	 * every other plugin email so FluentSMTP / mail plugins render it correctly.
	 *
	 * B-L4 — deliberately NOT gated by `_dpma_ack_reminder_optout`. Every
	 * other reminder in this class is a system-scheduled nudge to the
	 * subject about their own outstanding acknowledgement, so the subject's
	 * preference governs it. This one is different: a named administrator is
	 * choosing, in the moment, to personally chase a specific outstanding
	 * acknowledgement (Ack Admin screen). Letting the subject's own
	 * preference silently swallow a deliberate admin action would defeat
	 * the point of the feature existing — an admin who clicks "send
	 * reminder" needs to know it actually sent.
	 *
	 * @param int $user_id     User ID.
	 * @param int $document_id Document ID.
	 * @return bool Whether wp_mail succeeded.
	 */
	public function send_admin_reminder( int $user_id, int $document_id ): bool {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return false;
		}

		$document = get_post( $document_id );
		if ( ! $document ) {
			return false;
		}

		// Days until the recipient's current acknowledgement expires; 0 when there
		// is no unexpired acknowledgement to count down to. F-1 — a recipient who
		// holds a valid acknowledgement (the Overview's "Expiring soon" path) is
		// told it expires, never that it is still required.
		$days_remaining = self::days_until_utc( $this->get_acknowledgement_expiry_utc( $document_id, $user_id ), time() );

		$subject = $this->build_subject(
			'admin_reminder',
			$days_remaining > 0
				? __( 'Reminder: Document Acknowledgement Expiring Soon', 'dantian-policy-management' )
				: __( 'Reminder: Document Acknowledgement Required', 'dantian-policy-management' )
		);

		// Allow admins to customise the plain-text body via Settings → Email.
		// The render_template pipeline wraps it in branded HTML.
		$custom_body = get_option( 'dpma_ack_reminder_body', '' );

		$named = $this->document_for_recipient( $document_id, $user_id, (string) get_permalink( $document ) );

		$message = $this->render_template(
			'admin-reminder',
			array(
				'user_name'           => $user->display_name,
				'document_title'      => $named['title'],
				'document_url'        => $named['url'],
				'document_restricted' => ! $named['visible'],
				'custom_body'         => $custom_body,
				// Fills the {days_remaining} placeholder (left empty at 0) and picks
				// the default layout's expiring wording.
				'days_remaining'      => $days_remaining,
				'site_name'           => get_bloginfo( 'name' ),
			)
		);

		return wp_mail( $user->user_email, $subject, $message, $this->get_headers() );
	}

	/**
	 * The stored expiry (UTC `Y-m-d H:i:s`) of a user's acknowledgement of a
	 * document, when that acknowledgement still counts (seam for tests).
	 *
	 * F-1 — only a VALID acknowledgement has days left to count down. A record
	 * that is still within its date but no longer covers the document's current
	 * version (status `outdated`) is owed now: counting down to its date would
	 * tell the person "your acknowledgement will expire in N days" when they
	 * already owe a new one. The one validity rule is
	 * Acknowledgements::has_valid_acknowledgement(), which the reminder
	 * recipient filters use too.
	 *
	 * @param int $document_id Document ID.
	 * @param int $user_id     User ID.
	 * @return string The expiry, or '' when there is no valid acknowledgement or it never expires.
	 */
	protected function get_acknowledgement_expiry_utc( int $document_id, int $user_id ): string {
		$acknowledgements = Acknowledgements::instance();
		if ( ! $acknowledgements->has_valid_acknowledgement( $document_id, $user_id ) ) {
			return '';
		}
		$ack = $acknowledgements->get_user_acknowledgement( $document_id, $user_id );

		return $ack && ! empty( $ack->expires_at ) ? (string) $ack->expires_at : '';
	}

	/**
	 * Whole days from $now until a stored UTC instant, rounded up so "expires in
	 * three hours" reads as one day rather than none.
	 *
	 * @param string $utc Stored UTC `Y-m-d H:i:s`.
	 * @param int    $now Current Unix timestamp.
	 * @return int Days (>= 1), or 0 when the value is empty, unparseable or already past.
	 */
	private static function days_until_utc( string $utc, int $now ): int {
		$expires = Clock::parse_utc( $utc );
		if ( null === $expires || $expires->getTimestamp() <= $now ) {
			return 0;
		}

		return (int) ceil( ( $expires->getTimestamp() - $now ) / DAY_IN_SECONDS );
	}

	/**
	 * B-L4 — render the acknowledgement-reminder opt-out checkbox on a
	 * user's own profile screen (`show_user_profile`) and on the profile
	 * screen an admin uses to edit someone else (`edit_user_profile`).
	 *
	 * Scope is deliberately narrow: the preference governs the reminders the
	 * plugin sends the subject on its own schedule about their own outstanding
	 * acknowledgement — {@see self::send_acknowledgement_reminder()},
	 * {@see self::send_overdue_acknowledgement_reminder()} and
	 * {@see self::send_consolidated_compliance_reminder()} (which the campaign
	 * and queued manual reminders also go through). The initial acknowledgement
	 * request still sends, the acknowledgement is still required, and compliance
	 * figures are unaffected. A reminder an administrator sends to one person
	 * from the Ack Admin screen ({@see self::send_admin_reminder()}) is
	 * deliberately NOT gated (B-L4). The field description states both limits
	 * explicitly so the choice is informed.
	 *
	 * @param \WP_User $user User whose profile is being rendered.
	 */
	public function render_reminder_optout_field( \WP_User $user ): void {
		$optout = (bool) get_user_meta( $user->ID, '_dpma_ack_reminder_optout', true );
		wp_nonce_field( 'dpma_save_reminder_optout_' . $user->ID, 'dpma_reminder_optout_nonce' );
		?>
		<h2><?php esc_html_e( 'Document Acknowledgement Notifications', 'dantian-policy-management' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="dpma_ack_reminder_optout"><?php esc_html_e( 'Reminder Emails', 'dantian-policy-management' ); ?></label>
				</th>
				<td>
					<label>
						<input type="checkbox" name="dpma_ack_reminder_optout" id="dpma_ack_reminder_optout" value="1" <?php checked( $optout ); ?>>
						<?php esc_html_e( 'Do not send me repeat reminder emails for outstanding document acknowledgements.', 'dantian-policy-management' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Stops scheduled reminders, overdue follow-ups, campaign reminders and queued manual reminders. An administrator can still send you an individual reminder. Acknowledgement is still required and compliance reporting is unaffected.', 'dantian-policy-management' ); ?>
					</p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * B-L4 — persist the reminder opt-out checkbox from either
	 * `personal_options_update` (editing your own profile) or
	 * `edit_user_profile_update` (an admin editing someone else's
	 * profile — an object-level authorization boundary, not just a
	 * capability class, since holding `edit_users` does not by itself
	 * mean this admin may edit THIS specific user).
	 *
	 * @param int $user_id User ID being saved.
	 */
	public function save_reminder_optout_field( int $user_id ): void {
		if ( ! isset( $_POST['dpma_reminder_optout_nonce'] )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dpma_reminder_optout_nonce'] ) ), 'dpma_save_reminder_optout_' . $user_id )
		) {
			return;
		}

		if ( ! current_user_can( 'edit_user', $user_id ) ) {
			return;
		}

		$optout = isset( $_POST['dpma_ack_reminder_optout'] )
			&& '1' === sanitize_text_field( wp_unslash( $_POST['dpma_ack_reminder_optout'] ) );

		update_user_meta( $user_id, '_dpma_ack_reminder_optout', $optout );
	}

	/**
	 * Whether a filtered template path is a .php file inside a known code root.
	 *
	 * The `dpma_email_template_path` filter result is `include`d, so it must name
	 * an existing .php file under the plugin, plugins, mu-plugins or themes
	 * directory. The wider wp-content directory is not a root: it holds the
	 * uploads folder, which holds files a visitor may have supplied. Paths are
	 * resolved first, so `..` segments and symlinks cannot walk out of those
	 * roots.
	 *
	 * @param string $path Filtered template path.
	 * @return bool
	 */
	private static function is_allowed_template( string $path ): bool {
		$real = realpath( $path );
		if ( false === $real || '.php' !== strtolower( substr( $real, -4 ) ) ) {
			return false;
		}
		$real = wp_normalize_path( $real );

		$roots = array();
		foreach ( array( 'DPMA_PLUGIN_DIR', 'WP_PLUGIN_DIR', 'WPMU_PLUGIN_DIR' ) as $constant ) {
			if ( defined( $constant ) ) {
				$roots[] = (string) constant( $constant );
			}
		}

		foreach ( $roots as $root ) {
			if ( self::path_is_inside( $real, $root ) ) {
				return true;
			}
		}

		return self::path_is_inside( $real, (string) get_theme_root() );
	}

	/**
	 * Whether a resolved, normalised file path lies inside a directory.
	 *
	 * @param string $real Normalised realpath of the file.
	 * @param string $root Directory to test against (need not be resolved yet).
	 * @return bool
	 */
	private static function path_is_inside( string $real, string $root ): bool {
		// realpath( '' ) is the working directory, which is not a root to trust.
		$resolved = '' === $root ? false : realpath( $root );
		if ( false === $resolved ) {
			return false;
		}

		return 0 === strpos( $real, rtrim( wp_normalize_path( $resolved ), '/' ) . '/' );
	}

	/**
	 * Render an email template by key.
	 *
	 * Templates live in `templates/emails/{key}.php` (plugin-shipped). Theme
	 * override is intentionally NOT supported via locate_template(); the
	 * `dpma_email_template_path` filter is the single extension point so
	 * overrides are explicit and auditable.
	 *
	 * Every translatable string lives inside the .php template — this method
	 * only resolves the path and exposes scoped variables. If the resolved
	 * path is missing, fall back to a translated plain notice and (in
	 * development only) `wp_die` so the regression surfaces immediately.
	 *
	 * @param string $template Template key (file basename without .php).
	 * @param array  $vars     Template variables.
	 * @return string Rendered HTML.
	 */
	private function render_template( string $template, array $vars ): string {
		$default_path = DPMA_PLUGIN_DIR . 'templates/emails/' . $template . '.php';

		/**
		 * Filter the resolved email-template file path.
		 *
		 * Allows a theme or another plugin to substitute a fully custom
		 * template without copying the entire `templates/emails/` directory.
		 * The returned path must be a readable .php file inside the plugin,
		 * plugins, mu-plugins or themes directory (never the uploads folder);
		 * if not, the plugin falls back to its own template.
		 *
		 * @param string $default_path Absolute path to the plugin-shipped template.
		 * @param string $template     Template key.
		 * @param array  $vars         Template variables.
		 */
		$template_path = (string) apply_filters(
			'dpma_email_template_path',
			$default_path,
			$template,
			$vars
		);

		if ( $template_path !== $default_path && ( ! self::is_allowed_template( $template_path ) || ! is_readable( $template_path ) ) ) {
			$template_path = $default_path;
		}

		if ( ! is_readable( $template_path ) ) {
			// In WP_DEBUG environments, surface the regression loudly so a
			// missing template does not silently degrade to an empty body.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				wp_die(
					esc_html(
						sprintf(
							/* translators: %s: template key */
							__( 'Dantian Policy Management email template missing: %s', 'dantian-policy-management' ),
							$template
						)
					)
				);
			}

			return esc_html(
				sprintf(
					/* translators: %s: site name */
					__( 'Notification from %s', 'dantian-policy-management' ),
					get_bloginfo( 'name' )
				)
			);
		}

		// Variables exposed to every template. Each template documents the
		// subset it actually uses; missing keys default to safe empty values.
		$user_name      = $vars['user_name'] ?? '';
		$document_title = $vars['document_title'] ?? '';
		$document_url   = $vars['document_url'] ?? '';
		$site_name      = $vars['site_name'] ?? get_bloginfo( 'name' );
		$version        = $vars['version'] ?? '';
		$date           = $vars['date'] ?? '';
		$expires_at     = $vars['expires_at'] ?? '';
		$expired_at     = $vars['expired_at'] ?? '';
		$review_date    = $vars['review_date'] ?? '';
		$days_remaining = isset( $vars['days_remaining'] ) ? (int) $vars['days_remaining'] : 0;
		$days_overdue   = isset( $vars['days_overdue'] ) ? (int) $vars['days_overdue'] : 0;
		$custom_body    = $vars['custom_body'] ?? '';
		$reviewer_name  = $vars['reviewer_name'] ?? '';
		$review_note    = $vars['review_note'] ?? '';
		$change_type    = $vars['change_type'] ?? '';
		$author_name    = $vars['author_name'] ?? '';
		$description    = $vars['description'] ?? '';
		$reason         = $vars['reason'] ?? '';
		$approve_url    = $vars['approve_url'] ?? '';
		$reject_url     = $vars['reject_url'] ?? '';
		$preview_url    = $vars['preview_url'] ?? '';
		$is_initial     = ! empty( $vars['is_initial'] );
		$repeats        = ! empty( $vars['repeats'] );
		// D0067 — the recipient may not view the document: $document_title is the
		// neutral label and $document_url ''. A template keeps text that could
		// quote the document out of a restricted mail.
		$document_restricted = ! empty( $vars['document_restricted'] );
		$documents      = $vars['documents'] ?? array();
		$document_count = isset( $vars['document_count'] ) ? (int) $vars['document_count'] : 0;
		$compliance_date = $vars['compliance_date'] ?? '';

		$brand_primary = sanitize_hex_color( get_option( 'dpma_brand_colour_primary', '#0073aa' ) ) ?: '#0073aa';

		ob_start();
		include $template_path;
		return (string) ob_get_clean();
	}
}
