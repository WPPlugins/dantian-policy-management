/**
 * Compliance Overview — inline reminder action.
 *
 * Per-row "Send reminder" button on Expiring soon + Already expired tables.
 * Reuses the existing `dpma_send_bulk_reminders` AJAX endpoint with a single
 * user_id payload — no new server endpoint required.
 *
 * UX review 2026-05-19 Pass 4 — finding 2E-004.
 *
 * A Script Module (F-S4-10): the request goes through the shared
 * postFormData(), which carries the deadline, the nonce check and the non-2xx
 * rejection, instead of the local fetch twin this file carried as a classic
 * script. Config — nonce, admin-ajax URL and strings — comes from the
 * `dpma-overview-config` JSON island (views/compliance-overview.php), which is
 * printed only for a user who may send reminders.
 *
 * @module admin/overview
 */
import { getConfig } from 'dpma-config';
import { errorText, failureKind, postFormData } from 'dpma-fetch-helpers';
import { announceToScreenReader, runExclusive } from 'dpma-utils';

const CONFIG_ID = 'dpma-overview-config';

/**
 * Wire the reminder buttons.
 */
function init() {
	// The island is the feature gate: it is printed only for a user who holds
	// the manage cap, on the Overview page.
	if (!document.getElementById(CONFIG_ID)) {
		return;
	}

	const config = getConfig(CONFIG_ID);
	const nonce = config.nonce || '';
	const ajaxUrl = config.ajaxUrl || '';
	const i18n = config.i18n || {};

	if (!nonce || !ajaxUrl) {
		return;
	}

	/**
	 * The element holding the button's visible label.
	 *
	 * The button also carries a visually-hidden "to <user> for <document>"
	 * tail that makes each row's accessible name distinct (F-S4-07). Only the
	 * visible label is rewritten, so the name keeps that tail and still starts
	 * with the text on screen (WCAG 2.5.3). A button without the label span
	 * (older markup) falls back to the button itself.
	 *
	 * @param {HTMLElement} btn - The reminder button.
	 * @return {HTMLElement} The label element.
	 */
	function labelOf(btn) {
		return btn.querySelector('.dpma-reminder-label') || btn;
	}

	/**
	 * Set the button's visible label.
	 *
	 * The inactive state is `aria-disabled`, NOT the `disabled` attribute (set
	 * by runExclusive()): the button is the control the user just activated
	 * and holds keyboard focus, and a focused element that becomes `disabled`
	 * loses focus to <body>.
	 *
	 * @param {HTMLElement} btn   - The reminder button.
	 * @param {string}      label - New visible label.
	 */
	function setButtonLabel(btn, label) {
		labelOf(btn).textContent = label;
	}

	/**
	 * Remove the inline error beside a reminder button, if any.
	 *
	 * @param {HTMLElement} btn - The reminder button.
	 */
	function clearError(btn) {
		const existing = btn.parentNode.querySelector(
			'.dpma-overview-reminder-error'
		);
		if (existing) {
			existing.remove();
		}
	}

	/**
	 * Show an inline error beside a reminder button.
	 *
	 * It persists until the next attempt on this row (cleared when a send
	 * starts and on success) or the next error replaces it — an error state is
	 * not a toast, so it must not vanish on a timer before a slow reader has
	 * found it. The span is plain visible text: the shared announcer speaks it
	 * (a `role="alert"` node inserted already carrying its text is announced
	 * unreliably, and a repeat of the same message would not be).
	 *
	 * @param {HTMLElement} btn     - The reminder button.
	 * @param {string}      message - Error text.
	 */
	function announceError(btn, message) {
		clearError(btn);
		const span = document.createElement('span');
		span.className = 'dpma-overview-reminder-error';
		span.textContent = ' ' + message;
		btn.parentNode.appendChild(span);
		announceToScreenReader(message, 'assertive');
	}

	/**
	 * The text for a request that rejected.
	 *
	 * @param {*} error - The rejection.
	 * @return {string} Text for the inline error.
	 */
	function rejectionText(error) {
		const kind = failureKind(error);
		if ('session' === kind) {
			return i18n.sessionExpired || '';
		}
		if ('network' === kind) {
			return i18n.networkError || '';
		}
		return errorText(error, i18n.reminderFailed || '');
	}

	/**
	 * Send one reminder. Resolves to false on any failure, so runExclusive()
	 * re-enables the button; a sent reminder keeps it inactive.
	 *
	 * @param {HTMLElement} btn - The reminder button.
	 * @return {Promise<boolean>} Whether the reminder was accepted.
	 */
	async function sendReminder(btn) {
		const userId = btn.getAttribute('data-user-id');
		const documentId = btn.getAttribute('data-document-id');
		const originalLabel = labelOf(btn).textContent;

		clearError(btn);
		setButtonLabel(btn, i18n.sending || '');

		const params = new URLSearchParams();
		params.append('action', 'dpma_send_bulk_reminders');
		params.append('nonce', nonce);
		params.append('document_id', documentId);
		params.append('user_ids[]', userId);

		let res;
		try {
			// postFormData() rejects a non-2xx reply (proxy error page, fatal,
			// a refused nonce) rather than parsing whatever body came back.
			// admin-ajax answers wp_send_json_error() with HTTP 200, so a
			// genuine refusal still reaches the `success: false` branch below.
			res = await postFormData(ajaxUrl, params);
		} catch (error) {
			setButtonLabel(btn, originalLabel);
			announceError(btn, rejectionText(error));
			return false;
		}

		if (!res.success) {
			const message =
				(res.data && res.data.message) || i18n.reminderFailed || '';
			setButtonLabel(btn, originalLabel);
			announceError(btn, message);
			return false;
		}

		// One recipient per request is always sent inline (the server's inline
		// threshold is at least 1), so `success` means the mail was handed over.
		const sentLabel = i18n.reminderSent;
		clearError(btn);
		setButtonLabel(btn, sentLabel || '');
		btn.classList.add('is-sent');
		// The shared announcer clears and re-sets its region, so a second
		// "Reminder sent" (another user) is spoken as well as the first.
		announceToScreenReader(sentLabel || '');
		return true;
	}

	document.addEventListener('click', (e) => {
		const btn = e.target.closest('.dpma-overview-send-reminder');
		if (!btn) {
			return;
		}
		e.preventDefault();
		// aria-disabled (in flight, or already sent) keeps focus on the button
		// but must still refuse the action.
		if (btn.disabled || btn.getAttribute('aria-disabled') === 'true') {
			return;
		}
		if (!btn.getAttribute('data-user-id') || !btn.getAttribute('data-document-id')) {
			return;
		}
		const run = runExclusive(btn, () => sendReminder(btn));
		if (run) {
			run.catch(() => {});
		}
	});
}

init();
