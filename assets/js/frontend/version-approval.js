/**
 * Version Approval – Frontend Shortcode Interactions.
 *
 * Enhances the [dpma_pending_approvals] shortcode on the frontend. Each
 * Approve/Reject control is server-rendered as a real form post to
 * admin-post.php, so the decision works without JavaScript; this module
 * intercepts the submit, confirms inline and sends the decision over AJAX, so
 * the page does not reload.
 *
 * @module @dpma/frontend-version-approval
 * @package
 */

import { getConfig } from 'dpma-config';
import { postFormData } from 'dpma-fetch-helpers';
import { getI18n, formatPositional } from 'dpma-utils';
import { replaceAndRestore, announceOutcome } from 'dpma-dom-update';
import { inlineConfirm, removeRow } from 'dpma-row-list';

let config = {};
let ajaxUrl = '';
let nonce = '';
let i18n = {};

/**
 * Submit an AJAX action through the shared fetch chokepoint.
 *
 * `postFormData` refuses a POST without a nonce field, applies the request
 * deadline, rejects non-2xx responses and guarantees a plain-object body.
 *
 * @param {string} action WordPress AJAX action name.
 * @param {Object} data   Key-value pairs to send.
 * @return {Promise<Object>} Parsed JSON response payload.
 */
function ajaxPost(action, data) {
	return postFormData(ajaxUrl, { action, nonce, ...data });
}

/**
 * Resolve the reserved notice slot of a pending-approvals wrapper.
 *
 * The slot is server-rendered as the wrapper's first child with a reserved
 * height, so writing a notice into it never moves the table. A page served from
 * a cache that predates the slot gets one created in the same position. It is
 * deliberately NOT a live region: showNotice() announces each outcome once
 * through the shared announcer, and the notice's Dismiss button must not be
 * read out as part of the message.
 *
 * @param {HTMLElement} wrapper - The `.dpma-pending-approvals` wrapper.
 * @return {HTMLElement} The notice slot.
 */
function getNoticeSlot(wrapper) {
	let slot = wrapper.querySelector('.dpma-notice-slot');
	if (!slot) {
		slot = document.createElement('div');
		slot.className = 'dpma-notice-slot';
		wrapper.insertBefore(slot, wrapper.firstChild);
	}
	return slot;
}

/**
 * Show a notice in the reserved slot above the pending approvals table.
 *
 * @param {HTMLElement} table   - The `.dpma-pending-approvals` wrapper that owns the notice.
 * @param {string}      type    - 'success' | 'error'.
 * @param {string}      message - Message text.
 */
function showNotice(table, type, message) {
	if (!table) {
		return;
	}

	const slot = getNoticeSlot(table);

	const notice = document.createElement('div');
	notice.className = 'dpma-notice dpma-notice-' + type;

	const text = document.createElement('span');
	text.className = 'dpma-notice-text';
	text.textContent = message;
	notice.appendChild(text);

	const dismiss = document.createElement('button');
	dismiss.type = 'button';
	dismiss.className = 'dpma-notice-dismiss';
	dismiss.textContent = '×';
	dismiss.setAttribute('aria-label', getI18n(i18n, 'dismiss', ''));
	dismiss.addEventListener('click', function () {
		// Empty the slot rather than removing it: its reserved height stays, so
		// dismissing does not shift the table back up. The Dismiss button holds
		// focus and is removed with the notice, which would drop a keyboard user
		// to <body> (WCAG 2.4.3), so focus moves to a deliberate control as part
		// of the swap. Focus held elsewhere on the page is left where it is
		// ('retained').
		replaceAndRestore(slot, () => slot.replaceChildren(), {
			focusTarget: () =>
				table.querySelector('.dpma-pending-actions button') ||
				makeFocusable(table),
			focusTargetWhen: 'retained',
		});
	});
	notice.appendChild(dismiss);

	// A new outcome supersedes the previous one. Errors persist until dismissed
	// or superseded by the next action (WCAG 2.2.1 — a slow reader must not lose
	// the message to a timer). Announced exactly once, through the shared
	// announcer: errors interrupt, successes wait their turn.
	slot.replaceChildren(notice);
	announceOutcome(message, 'error' === type ? 'assertive' : 'polite');
}

/**
 * Build the visible confirmation naming the document and version just actioned.
 *
 * @param {HTMLElement} row   - The pending-approval row.
 * @param {string}      key   - i18n key ('approved_named' | 'rejected_named').
 * @param {string}      plain - Fallback message without names.
 * @return {string} Confirmation text.
 */
function namedMessage(row, key, plain) {
	const cells = row ? row.querySelectorAll('td') : [];
	const title = cells[0] ? cells[0].textContent.trim() : '';
	const version = cells[1] ? cells[1].textContent.trim() : '';
	const template = getI18n(i18n, key, '');
	if (!template || !title) {
		return plain;
	}
	// `formatPositional` fills both placeholders in one pass with function
	// replacers, so `$&` / `$'` inside a document title stay literal (JS26-F6-17).
	return formatPositional(template, version, title);
}

function renderNoPending(wrapper) {
	if (!wrapper) {
		return;
	}

	// Keep the notice slot (and any confirmation in it); only clear the table
	// markup.
	Array.from(wrapper.children).forEach(function (child) {
		if (!child.classList.contains('dpma-notice-slot')) {
			child.remove();
		}
	});
	const empty = document.createElement('p');
	empty.className = 'dpma-no-results';
	empty.textContent = getI18n(i18n, 'no_pending', '');
	wrapper.appendChild(empty);
}

/**
 * Make the shortcode wrapper a programmatic focus landing place.
 *
 * The table may be empty or the notice gone, so the wrapper is the nearest
 * meaningful fallback; `tabindex="-1"` lets script focus it without adding it to
 * the tab order.
 *
 * @param {HTMLElement} wrapper - The `.dpma-pending-approvals` wrapper.
 * @return {HTMLElement} The same wrapper.
 */
function makeFocusable(wrapper) {
	if (!wrapper.hasAttribute('tabindex')) {
		wrapper.setAttribute('tabindex', '-1');
	}
	return wrapper;
}

/**
 * Per-decision settings: the request, the prompt and the confirmation copy.
 *
 * Approve and Reject are one flow with different words, so they share one
 * implementation rather than two pasted copies of it.
 *
 * @type {Object<string, Object>}
 */
const DECISIONS = {
	approve: {
		ajaxAction: 'dpma_frontend_approve_version',
		messageKey: 'approve_confirm',
		confirmKey: 'approve',
		confirmClass: 'dpma-button dpma-button-primary',
		namedKey: 'approved_named',
		plainKey: 'approved',
		withReason: false,
	},
	reject: {
		ajaxAction: 'dpma_frontend_reject_version',
		messageKey: 'reject_confirm',
		confirmKey: 'reject',
		confirmClass: 'dpma-button dpma-button-danger',
		namedKey: 'rejected_named',
		plainKey: 'rejected',
		withReason: true,
	},
};

/**
 * Send one confirmed decision and update the table.
 *
 * Resolves `false` on any failure, which keeps the prompt open with its buttons
 * re-enabled so the reviewer can retry or cancel. Only the request is inside the
 * failure branch: once the server has recorded the decision, a fault in the
 * table update must not be reported as "try again" (the decision is already
 * made, and retrying it would act on a version that is no longer pending).
 *
 * @param {HTMLElement} wrapper  - The `.dpma-pending-approvals` wrapper.
 * @param {HTMLElement} row      - The pending-approval row.
 * @param {Object}      decision - Entry from DECISIONS.
 * @param {Object}      fields   - `{ post_id, fingerprint }`, read from the form at submit.
 * @param {Object}      handle   - The `inlineConfirm()` handle.
 * @return {Promise<boolean>} Whether the decision was recorded.
 */
async function sendDecision(wrapper, row, decision, fields, handle) {
	// F-S32-01: the decision is bound to the pending change the row showed when
	// the form was submitted. The fingerprint travels in `fields` because the
	// prompt replaces the actions cell, which detaches the form and its hidden
	// input from the row; querying the row here would find nothing.
	const data = { ...fields };
	if (decision.withReason) {
		data.reason = handle.fieldValue();
	}

	let resp;
	try {
		resp = await ajaxPost(decision.ajaxAction, data);
	} catch (err) {
		// A refusal the server worded (no permission, not a document) arrives
		// as a 4xx carrying its message (Obs C-O1), shown as it is. A refused
		// nonce is a bare 403 with no message: retrying cannot succeed until the
		// page (and its nonce) is reloaded, so say that instead.
		let message = getI18n(i18n, 'error', '');
		if (err?.serverMessage) {
			message = err.message;
		} else if (403 === err?.status) {
			message = getI18n(i18n, 'sessionExpired', message);
		}
		showNotice(wrapper, 'error', message);
		return false;
	}

	if (!resp?.success) {
		showNotice(
			wrapper,
			'error',
			resp?.data?.message || getI18n(i18n, 'error', '')
		);
		return false;
	}

	showNotice(
		wrapper,
		'success',
		namedMessage(
			row,
			decision.namedKey,
			resp.data?.message || getI18n(i18n, decision.plainKey, '')
		)
	);
	// The confirm button the user just activated lives inside `row`: removeRow()
	// moves focus to the next (else previous) row's action BEFORE detaching it,
	// falling back to the wrapper, so a keyboard user is not dropped to <body>
	// (audit 2026-08-12, JS-A-04).
	removeRow(row, {
		rowSelector: 'tr',
		focusSelector: ['.dpma-pending-actions button', 'a[href]'],
		fallback: () => makeFocusable(wrapper),
	});
	// If the table is now empty, show a no-results message.
	const tbody = wrapper.querySelector('tbody');
	if (tbody && !tbody.children.length) {
		renderNoPending(wrapper);
	}
	return true;
}

/**
 * Ask for confirmation of one row's decision, then send it.
 *
 * The prompt is the shared `inlineConfirm()` contract: a group named by the
 * question, one prompt per row, Escape cancels, initial focus on Cancel (both
 * decisions change what the audience sees, so neither is the safe default), an
 * in-flight guard, and focus returned to the control that opened it.
 *
 * @param {HTMLElement} wrapper - The `.dpma-pending-approvals` wrapper.
 * @param {HTMLElement} row     - The pending-approval row.
 * @param {string}      action  - 'approve' | 'reject'.
 * @param {Object}      fields  - `{ post_id, fingerprint }`, read from the form before the swap.
 */
function confirmDecision(wrapper, row, action, fields) {
	const decision = DECISIONS[action];
	const actionsCell = row.querySelector('.dpma-pending-actions');
	if (!decision || !actionsCell) {
		return;
	}

	inlineConfirm({
		host: actionsCell,
		placement: 'replace',
		message: getI18n(i18n, decision.messageKey, ''),
		confirmLabel: getI18n(i18n, decision.confirmKey, ''),
		cancelLabel: getI18n(i18n, 'cancel', ''),
		confirmClass: decision.confirmClass,
		cancelClass: 'dpma-button dpma-button-secondary',
		field: decision.withReason
			? {
					label: getI18n(i18n, 'reject_reason', ''),
					placeholder: getI18n(i18n, 'rejectReasonPlaceholder', ''),
					name: 'reason',
				}
			: null,
		// Back to the control that opened the prompt, not the first button.
		returnFocus: () =>
			actionsCell.querySelector('[data-action="' + action + '"]'),
		onConfirm(handle) {
			// The busy label goes on the control the user is on; the original
			// Approve/Reject button was detached when the prompt replaced it.
			const label = handle.confirmButton.textContent;
			handle.confirmButton.textContent = getI18n(i18n, 'processing', label);
			return sendDecision(wrapper, row, decision, fields, handle).then(
				(ok) => {
					if (false === ok) {
						handle.confirmButton.textContent = label;
					}
					return ok;
				}
			);
		},
	});
}

function init() {
	config = getConfig('dpma-version-approval-config');
	ajaxUrl = config.ajaxUrl || '';
	nonce = config.nonce || '';
	i18n = config.i18n || {};

	// Every shortcode instance on the page gets its own handler and its own
	// notices (JS26-F6-19).
	document.querySelectorAll('.dpma-pending-approvals').forEach(bindWrapper);
}

/**
 * Wire one `[dpma_pending_approvals]` wrapper.
 *
 * @param {HTMLElement} wrapper - The `.dpma-pending-approvals` element.
 */
function bindWrapper(wrapper) {
	// `submit` rather than `click`: it is the one event every way of sending
	// the form raises (pointer, Enter, Space), and cancelling it is what keeps
	// the no-JS form post from also happening. It is cancelled only once this
	// module can finish the job (AJAX config present, row found); otherwise the
	// form posts natively to its admin-post handler, which still works.
	wrapper.addEventListener('submit', function (e) {
		const form = e.target;
		if (!form.classList?.contains('dpma-pending-action-form')) {
			return;
		}
		if (!ajaxUrl || !nonce) {
			return;
		}
		const btn = form.querySelector('[data-action]');
		if (!btn) {
			return;
		}

		// Read the decision's state now: the inline prompt swaps the actions cell
		// out, detaching this form. A form with no fingerprint cannot be bound to
		// a reviewed version, so it posts natively instead of sending ''.
		const fingerprint = form.elements.fingerprint?.value || '';
		if (!fingerprint) {
			return;
		}

		const postId = btn.getAttribute('data-post-id');
		const row =
			btn.closest('tr') ||
			document.getElementById('dpma-pending-row-' + postId);
		if (!row) {
			return;
		}
		e.preventDefault();

		confirmDecision(wrapper, row, btn.getAttribute('data-action'), {
			post_id: postId,
			fingerprint,
		});
	});
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', init);
} else {
	init();
}
