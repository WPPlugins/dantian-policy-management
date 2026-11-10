<?php
/**
 * REST API — version token approval
 *
 * Extracted from class-rest-api.php (S5 god-class split). Renamed from
 * trait-rest-ai.php (2026-06-01) to reflect its actual responsibility:
 * email-token version approval.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-approver-rule.php';

trait REST_API_Version_Approval_Trait {
	/**
	 * FREE-L11 — permission for `GET dpma/v1/documents/{id}/version-history`:
	 * a document the current user can edit.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return true|\WP_Error
	 */
	public function check_version_history_permission( \WP_REST_Request $request ) {
		$post_id = (int) $request->get_param( 'id' );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post || Content_Keys::document() !== $post->post_type ) {
			return new \WP_Error( 'rest_post_invalid_id', __( 'Invalid document ID.', 'dantian-policy-management' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new \WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to view this document\'s version history.', 'dantian-policy-management' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * FREE-L11 — `GET dpma/v1/documents/{id}/version-history`: the Version
	 * History / snapshots fragment the block editor's Version history modal
	 * shows, with the inline editor's user choices and the rollback
	 * configuration as data (Meta_Fields::version_history_payload()).
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function get_version_history( \WP_REST_Request $request ): \WP_REST_Response {
		$post     = get_post( (int) $request->get_param( 'id' ) );
		$response = rest_ensure_response( $post instanceof \WP_Post ? Meta_Fields::instance()->version_history_payload( $post ) : array() );
		// Per-user markup and nonces: never cached by an intermediary.
		$response->header( 'Cache-Control', 'no-store' );

		return $response;
	}

	/**
	 * Approve a pending version via email token.
	 *
	 * This endpoint is publicly accessible — the token acts as the credential.
	 * GET renders a confirmation form and mutates nothing; the form's POST
	 * approves and shows a public confirmation page.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function approve_version_by_token( \WP_REST_Request $request ) {
		$post_id = (int) $request->get_param( 'post_id' );
		$token   = (string) $request->get_param( 'token' );

		$valid = $this->validate_pending_version_token( $post_id, $token );
		if ( $valid instanceof \WP_Error ) {
			return $valid;
		}

		// F26-01 — the emailed one-time token IS the credential, so there is no
		// nonce/capability gate to lean on, and a GET link is exactly what
		// corporate mail gateways and "link safety" scanners fetch (some render the
		// page and follow the links on it) before the recipient ever opens the
		// message. A GET therefore renders a confirmation form and mutates nothing;
		// only that form's POST approves — the same shape as the reject route
		// (R101-19, D-6), and safe-method semantics are what scanners rely on.
		if ( 'POST' !== $request->get_method() ) {
			$this->render_approve_version_confirm_page( $post_id, $token );
			// F26-02 — wp_die() ends the request, but through filterable handlers
			// (wp_die_handler, a test harness, a headless runner) it can return.
			// The no-mutation branch must end here by construction, not because
			// of a side effect of the render call.
			return new \WP_REST_Response( null, 200 );
		}

		// The link signs for one person, when it signs for anyone.
		$meta_fields = Meta_Fields::instance();
		$approved_by = Approver_Rule::link_signer( $post_id );

		// S1-1 / F25-01 — read before approval consumes the entry: approving a
		// document awaiting approval to go live PUBLISHES it.
		$was_go_live = $meta_fields->is_go_live_candidate( $post_id );

		// FREE-L4 — likewise read what is being approved: the decision consumes the
		// pending entry, and the confirmation names it.
		$summary = $meta_fields->public_pending_summary( $post_id );

		// The one decision chokepoint (F-S32-01), through its emailed-link entry
		// point: with no signer resolved (0) the entry records `via` instead of a
		// bare approver of 0 (F-S44-04). No fingerprint: the emailed token is this
		// route's binding — it is voided whenever the change is re-staged, so a
		// valid token always names the change that was mailed.
		$outcome = $meta_fields->decide_pending_by_link( $post_id, 'approve', null, $approved_by );

		// F-S32-03 — another decision on this document is being recorded.
		if ( Meta_Fields::DECISION_BUSY === $outcome ) {
			return new \WP_Error( 'decision_in_progress', Meta_Fields::busy_decision_message(), array( 'status' => 409 ) );
		}

		if ( Meta_Fields::DECISION_DECIDED !== $outcome ) {
			return new \WP_Error(
				'approval_failed',
				__( 'Failed to apply the pending version.', 'dantian-policy-management' ),
				array( 'status' => 500 )
			);
		}

		// Public, self-contained confirmation. Every request on this route is
		// anonymous — the emailed link carries no REST nonce, so core treats the
		// cookie as absent — and an anonymous reader must not be sent into
		// wp-admin, where they would see only the login screen (PHP-B09 removed a
		// logged-in redirect branch that could never run).
		// No admin/edit URLs are exposed here — only the public permalink, and
		// only when the document is actually publicly viewable.
		$message = '';
		if ( null !== $summary ) {
			$message .= '<p>' . sprintf(
				/* translators: 1: document title, 2: version number, 3: change type (Major / Minor / Patch). */
				esc_html__( 'Approved “%1$s” version %2$s (%3$s).', 'dantian-policy-management' ),
				esc_html( $summary['title'] ),
				esc_html( $summary['version'] ),
				esc_html( $summary['type_label'] )
			) . '</p>';
		}
		if ( $was_go_live && 'future' === get_post_status( $post_id ) ) {
			$message .= '<p>' . esc_html__( 'Approved. The document will be published at its scheduled time.', 'dantian-policy-management' ) . '</p>';
		} elseif ( $was_go_live ) {
			$message .= '<p>' . esc_html__( 'Approved. The document is now published.', 'dantian-policy-management' ) . '</p>';
		} else {
			$message .= '<p>' . esc_html__( 'Version approved. The new version is now live.', 'dantian-policy-management' ) . '</p>';
		}

		if ( 'publish' === get_post_status( $post_id ) ) {
			$permalink = get_permalink( $post_id );
			if ( $permalink ) {
				$message .= '<p><a href="' . esc_url( $permalink ) . '">' . esc_html__( 'View document', 'dantian-policy-management' ) . '</a></p>';
			}
		}

		wp_die(
			wp_kses_post( $message ),
			esc_html__( 'Version Approved', 'dantian-policy-management' ),
			array( 'response' => 200 )
		);
	}

	/**
	 * Render the confirmation form for the public token approval link.
	 *
	 * Terminates the request via wp_die() — no mutation happens on this render.
	 * The form POSTs back to the approve route carrying the token forward, which
	 * is the only request that approves (see the guard in
	 * approve_version_by_token()).
	 *
	 * @param int    $post_id Document post ID.
	 * @param string $token   Raw (already-sanitized) approval token from the query string.
	 * @return void
	 */
	private function render_approve_version_confirm_page( int $post_id, string $token ): void {
		// Escape-late, as in render_reject_version_form_page(): static markup
		// literals plus context-appropriate esc_*() where each dynamic value is
		// emitted; wp_kses_post() would strip the form controls.
		$summary = Meta_Fields::instance()->public_pending_summary( $post_id );
		wp_die(
			wp_kses_post( $this->pending_change_summary_markup( $summary, 'approve' ) )
			. '<p>' . esc_html__( 'Click below to finish approving this version.', 'dantian-policy-management' ) . '</p>'
			. '<form method="post" action="' . esc_url( rest_url( $this->namespace . '/approve-version' ) ) . '">'
			. '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />'
			. '<input type="hidden" name="token" value="' . esc_attr( $token ) . '" />'
			. '<p><button type="submit">' . esc_html__( 'Confirm approval', 'dantian-policy-management' ) . '</button></p>'
			. '</form>'
			. wp_kses_post( $this->compare_with_live_link_markup( $post_id, $token ) )
			. wp_kses_post( $this->suggest_edits_link_markup( $post_id ) ),
			esc_html__( 'Confirm Version Approval', 'dantian-policy-management' ),
			array( 'response' => 200 )
		);
	}

	/**
	 * Validate a pending-version approval/rejection token.
	 *
	 * The one validator for the emailed approve and reject links. It is the body of
	 * the routes' permission callback (check_approve_version_token(), which adds
	 * the rate limit) and is re-run by each handler as defence in depth: feature
	 * parameters, document exists and is the document CPT, a pending version
	 * exists, the token matches the stored hash, the token still belongs to the
	 * person it signs for (Approver_Rule::link_signer()), and it has not expired
	 * (an expired token is cleaned up).
	 *
	 * @param int    $post_id Document post ID.
	 * @param string $token   Raw (already-sanitized) token from the emailed link.
	 * @return true|\WP_Error True when the token is valid, WP_Error otherwise.
	 */
	private function validate_pending_version_token( int $post_id, string $token ) {
		if ( ! $post_id || ! $token ) {
			return new \WP_Error(
				'missing_params',
				__( 'Missing required parameters.', 'dantian-policy-management' ),
				array( 'status' => 400 )
			);
		}

		// Validate post exists and is the correct type.
		$post         = get_post( $post_id );
		$document_cpt = Content_Keys::document();
		if ( ! $post || $document_cpt !== $post->post_type ) {
			return new \WP_Error(
				'invalid_document',
				__( 'Invalid document.', 'dantian-policy-management' ),
				array( 'status' => 404 )
			);
		}

		// Check that a pending version exists.
		$pending = get_post_meta( $post_id, '_dpma_pending_version', true );
		if ( empty( $pending ) ) {
			return new \WP_Error(
				'no_pending',
				__( 'No pending version found for this document.', 'dantian-policy-management' ),
				array( 'status' => 404 )
			);
		}

		// Validate token.
		$stored_token = (string) get_post_meta( $post_id, '_dpma_pending_token', true );
		// P-4: stored value is wp_hash( token ); hash the provided token to compare.
		// A cleared token (consumed, expired) can match nothing.
		if ( '' === $stored_token || ! hash_equals( $stored_token, wp_hash( $token ) ) ) {
			return new \WP_Error(
				'invalid_token',
				__( 'Invalid or expired approval token.', 'dantian-policy-management' ),
				array( 'status' => 403 )
			);
		}

		// S1-NEW-2 — the link belongs to the person it signs for: a document that has
		// changed hands since, or an owner who may no longer sign, is refused.
		if ( ! Meta_Fields::approval_token_matches_owner( $post_id, $token, Approver_Rule::link_signer( $post_id ) ) ) {
			return new \WP_Error(
				'invalid_token',
				__( 'Invalid or expired approval token.', 'dantian-policy-management' ),
				array( 'status' => 403 )
			);
		}

		// Check token expiry. S1-2: the expiry is an integer epoch; anything else reads as 0.
		$expiry_epoch = (int) get_post_meta( $post_id, '_dpma_pending_token_expiry', true );
		// F25-07 — fail closed: a missing or non-epoch expiry (a partial write, an
		// import, a hand-edited meta row) is an expired token, not an eternal one.
		if ( $expiry_epoch <= 0 || time() > $expiry_epoch ) {
			// Clean up expired token.
			delete_post_meta( $post_id, '_dpma_pending_token' );
			delete_post_meta( $post_id, '_dpma_pending_token_expiry' );
			return new \WP_Error(
				'token_expired',
				__( 'This link has expired. Sign in and open the document to approve or reject the pending version.', 'dantian-policy-management' ),
				array( 'status' => 410 )
			);
		}

		return true;
	}

	/**
	 * Words and sign-in link for a refused approve/reject email link.
	 *
	 * The sentence comes from the error code. Only a code that is reachable after the
	 * token's hash matched proves the visitor holds the real link; those, and only
	 * those, send the reader to the document preview. Every other page is neutral:
	 * it carries no title, slug, permalink or post-derived text (D0055, D0056, D0067)
	 * and signs in to the approvals queue.
	 *
	 * Terminates the request via wp_die() at the error's own status.
	 *
	 * @param string $code    REST error code.
	 * @param string $message The error's own message.
	 * @param int    $post_id Document ID from the link.
	 * @param int    $status  HTTP status of the refusal, kept as it was.
	 * @return void
	 */
	private function send_decision_link_failure_page( string $code, string $message, int $post_id, int $status ): void {
		$proven = in_array( $code, array( 'token_expired', 'decision_in_progress', 'approval_failed', 'rejection_failed' ), true );

		switch ( $code ) {
			case 'no_pending':
				$sentence = __( 'This change has already been decided or withdrawn, so there is nothing left to do on this link.', 'dantian-policy-management' );
				break;
			case 'token_expired':
			case 'too_many_requests':
			case 'decision_in_progress':
				$sentence = '' !== $message ? $message : __( 'This link cannot be used right now.', 'dantian-policy-management' );
				break;
			case 'approval_failed':
			case 'rejection_failed':
				$sentence = __( 'Nothing was changed. Please try again.', 'dantian-policy-management' );
				break;
			default:
				// invalid_token, invalid_document, missing_params and core's own
				// parameter errors, which describe a mangled link.
				$sentence = __( 'This link is not valid, or a newer one has replaced it.', 'dantian-policy-management' );
		}

		$redirect = '';
		if ( $proven && $post_id > 0 ) {
			$permalink = get_permalink( $post_id );
			if ( $permalink ) {
				$redirect = add_query_arg( array( 'dpma_preview_version' => '1' ), (string) $permalink );
			}
		}
		if ( '' === $redirect ) {
			$queue    = \Dpma\Admin\Pending_Approvals::instance()->get_frontend_queue_url();
			$redirect = '' !== $queue ? $queue : admin_url( 'admin.php?page=dpma-pending-approvals' );
		}

		wp_die(
			'<p>' . esc_html( $sentence ) . '</p>'
			. '<p><a href="' . esc_url( wp_login_url( $redirect ) ) . '">' . esc_html__( 'Sign in to review it', 'dantian-policy-management' ) . '</a></p>',
			esc_html__( 'This approval link cannot be used', 'dantian-policy-management' ),
			array( 'response' => absint( $status ) )
		);
	}

	/**
	 * Reject a pending version via email token.
	 *
	 * R101-19 (owner decision D-6): the approval email offers Reject beside
	 * Approve, so an owner without edit access can decline as well as approve.
	 * The emailed one-time token is the credential (same gate as
	 * approve_version_by_token()).
	 *
	 * GET renders a reason form and mutates nothing — mail gateways and link-safety
	 * scanners prefetch GET links, and a prefetch must not consume the one-time
	 * token (same F1-003 rationale as the approve interstitial). Only the form's
	 * POST rejects: it discards the pending version, consumes the token, and fires
	 * `dpma_version_rejected` with the owner's reason, which emails the author. A
	 * POST with no reason (D0078) gets the form again, and the token stays good.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function reject_version_by_token( \WP_REST_Request $request ) {
		$post_id = (int) $request->get_param( 'post_id' );
		$token   = (string) $request->get_param( 'token' );

		$valid = $this->validate_pending_version_token( $post_id, $token );
		if ( $valid instanceof \WP_Error ) {
			return $valid;
		}

		if ( 'POST' !== $request->get_method() ) {
			$this->render_reject_version_form_page( $post_id, $token );
			// F26-02 — see approve_version_by_token(): wp_die() may return.
			return new \WP_REST_Response( null, 200 );
		}

		$reason = sanitize_textarea_field( (string) $request->get_param( 'reason' ) );
		if ( Meta_Fields::rejection_reason_refused( $reason ) ) {
			$this->render_reject_version_form_page( $post_id, $token, true );
			// F26-02 — see approve_version_by_token(): wp_die() may return.
			return new \WP_REST_Response( null, 400 );
		}

		// F15-01 — this request is anonymous, so the decision is attributed to the
		// link's signer (validate_pending_version_token() has just checked the token
		// still belongs to them).
		$meta_fields = Meta_Fields::instance();
		// FREE-L4 — read before the decision consumes the pending entry.
		$summary = $meta_fields->public_pending_summary( $post_id );
		// The one decision chokepoint (F-S32-01), through its emailed-link entry
		// point (F-S44-04: no signer = the rejection records `via`); the token is
		// the binding.
		$outcome = $meta_fields->decide_pending_by_link( $post_id, 'reject', null, Approver_Rule::link_signer( $post_id ), $reason );

		// F-S32-03 — another decision on this document is being recorded.
		if ( Meta_Fields::DECISION_BUSY === $outcome ) {
			return new \WP_Error( 'decision_in_progress', Meta_Fields::busy_decision_message(), array( 'status' => 409 ) );
		}

		if ( Meta_Fields::DECISION_DECIDED !== $outcome ) {
			return new \WP_Error(
				'rejection_failed',
				__( 'Failed to reject the pending version.', 'dantian-policy-management' ),
				array( 'status' => 500 )
			);
		}

		// Public confirmation — the reject form, like the emailed link, sends no
		// REST nonce, so this request is always anonymous (PHP-B09).
		$message = '';
		if ( null !== $summary ) {
			$message .= '<p>' . sprintf(
				/* translators: 1: document title, 2: version number. */
				esc_html__( 'Rejected “%1$s” version %2$s.', 'dantian-policy-management' ),
				esc_html( $summary['title'] ),
				esc_html( $summary['version'] )
			) . '</p>';
		}
		$message .= '<p>' . esc_html__( 'Version rejected. The author has been notified.', 'dantian-policy-management' ) . '</p>';
		wp_die(
			wp_kses_post( $message ),
			esc_html__( 'Version Rejected', 'dantian-policy-management' ),
			array( 'response' => 200 )
		);
	}

	/**
	 * Render the reason form for the public token rejection link.
	 *
	 * Terminates the request via wp_die() — no mutation happens on this render.
	 * The form POSTs back to the reject route carrying the token forward.
	 *
	 * @param int    $post_id        Document post ID.
	 * @param string $token          Raw (already-sanitized) token from the query string.
	 * @param bool   $reason_refused Whether a post came back for want of a reason.
	 * @return void
	 */
	private function render_reject_version_form_page( int $post_id, string $token, bool $reason_refused = false ): void {
		// Escape-late: static markup literals plus context-appropriate esc_*() at the
		// point each dynamic value is emitted. wp_kses_post() would strip the form
		// controls, and a custom wp_kses() allowlist would only be a second layer
		// over values that are already escaped here.
		$summary = Meta_Fields::instance()->public_pending_summary( $post_id );
		wp_die(
			wp_kses_post( $this->pending_change_summary_markup( $summary, 'reject' ) )
			. ( $reason_refused ? '<p role="alert">' . esc_html( Meta_Fields::reason_required_message() ) . '</p>' : '' )
			. '<form method="post" action="' . esc_url( rest_url( $this->namespace . '/reject-version' ) ) . '">'
			. '<input type="hidden" name="post_id" value="' . esc_attr( (string) $post_id ) . '" />'
			. '<input type="hidden" name="token" value="' . esc_attr( $token ) . '" />'
			. '<p><label for="dpma-reject-reason">' . esc_html__( 'Reason (sent to the author)', 'dantian-policy-management' ) . '</label></p>'
			. '<p><textarea id="dpma-reject-reason" name="reason" rows="5" cols="50" required></textarea></p>'
			. '<p><button type="submit">' . esc_html__( 'Reject version', 'dantian-policy-management' ) . '</button></p>'
			. '</form>'
			. wp_kses_post( $this->compare_with_live_link_markup( $post_id, $token ) )
			. wp_kses_post( $this->suggest_edits_link_markup( $post_id ) ),
			esc_html__( 'Reject Version', 'dantian-policy-management' ),
			array( 'response' => $reason_refused ? 400 : 200 )
		);
	}

	/**
	 * The way from an emailed decision page to what the version changes (F-4).
	 *
	 * Printed on the approve and reject pages only, whose token has just been validated and
	 * never on a failure page. The link opens the preview carrying the preview token derived
	 * from the approval token (F22-07): the approval token itself, which authorises the
	 * decision, never appears in a link. The preview shows the comparison to its token bearer
	 * unless a password still withholds the body.
	 *
	 * @param int    $post_id Document post ID.
	 * @param string $token   Raw (already validated) approval token.
	 * @return string HTML (already escaped); '' when the version holds nothing to compare.
	 */
	private function compare_with_live_link_markup( int $post_id, string $token ): string {
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( ! is_array( $pending ) || ! Versioning::pending_comparable( $pending ) ) {
			return '';
		}

		$url = add_query_arg(
			array(
				'dpma_preview_version' => '1',
				'dpma_preview_token'   => Visibility::preview_token_for( $token ),
			),
			(string) get_permalink( $post_id )
		) . '#dpma-compare';

		return '<p><a href="' . esc_url( $url ) . '" rel="noreferrer">' . esc_html__( 'Compare with live version', 'dantian-policy-management' ) . '</a></p>';
	}

	/**
	 * The way from an emailed decision page to suggesting edits (D0078).
	 *
	 * Nothing is written on the token: a suggestion needs a named account, and the
	 * link may have no identity (F-S44-04). So this goes through sign-in to the
	 * preview, which carries the suggest button. It rides on the slug, but the page
	 * it sits on has already named the document to this token's holder.
	 *
	 * @param int $post_id Document post ID.
	 * @return string HTML (already escaped); '' when the document takes no suggestion.
	 */
	private function suggest_edits_link_markup( int $post_id ): string {
		if ( ! Feature_Flags::is_suggestions_enabled() || Document_Template::is_form_type( $post_id ) ) {
			return '';
		}

		$preview = add_query_arg( array( 'dpma_preview_version' => '1' ), (string) get_permalink( $post_id ) );

		return '<p><a href="' . esc_url( wp_login_url( $preview ) ) . '">' . esc_html__( 'Suggest edits (you will need to sign in)', 'dantian-policy-management' ) . '</a></p>';
	}

	/**
	 * FREE-L4 — the change an emailed approve / reject page asks the owner to decide.
	 *
	 * Heading plus a definition list of the proposed version, change type,
	 * submitter, submission date and the description. Every value is escaped
	 * where it is emitted. The title is the real one, not the neutral label of
	 * D0067: the approval email carries the decision links only to a recipient who
	 * may view the document (being named reads it: D0078), and it
	 * carries these same fields, so the page names the document to the people the
	 * mail named it to.
	 *
	 * @param array{title: string, version: string, type_label: string, author_name: string, submitted: string, description: string}|null $summary Pending-change summary, null when none.
	 * @param string                                                                                                                      $action  'approve' | 'reject'.
	 * @return string HTML (already escaped); '' when there is nothing to show.
	 */
	private function pending_change_summary_markup( ?array $summary, string $action ): string {
		if ( null === $summary ) {
			return '';
		}

		if ( 'reject' === $action ) {
			/* translators: %s: document title. */
			$heading = sprintf( esc_html__( 'Reject “%s”?', 'dantian-policy-management' ), esc_html( $summary['title'] ) );
		} else {
			/* translators: %s: document title. */
			$heading = sprintf( esc_html__( 'Approve “%s”?', 'dantian-policy-management' ), esc_html( $summary['title'] ) );
		}

		$html  = '<h2>' . $heading . '</h2><dl>';
		$html .= '<dt>' . esc_html__( 'Proposed version', 'dantian-policy-management' ) . '</dt><dd>' . esc_html( $summary['version'] ) . '</dd>';
		$html .= '<dt>' . esc_html__( 'Change type', 'dantian-policy-management' ) . '</dt><dd>' . esc_html( $summary['type_label'] ) . '</dd>';
		if ( '' !== $summary['author_name'] ) {
			$html .= '<dt>' . esc_html__( 'Submitted by', 'dantian-policy-management' ) . '</dt><dd>' . esc_html( $summary['author_name'] ) . '</dd>';
		}
		if ( '' !== $summary['submitted'] ) {
			$html .= '<dt>' . esc_html__( 'Submitted', 'dantian-policy-management' ) . '</dt><dd>' . esc_html( (string) mysql2date( (string) get_option( 'date_format' ), $summary['submitted'] ) ) . '</dd>';
		}
		if ( '' !== $summary['description'] ) {
			$html .= '<dt>' . esc_html__( 'What changed', 'dantian-policy-management' ) . '</dt><dd>' . wp_kses_post( wpautop( esc_html( $summary['description'] ) ) ) . '</dd>';
		}

		return $html . '</dl>';
	}
}
