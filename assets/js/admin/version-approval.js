/**
 * Version Approval – Admin Meta-Box Interactions.
 *
 * Handles approve/reject AJAX calls from the pending-version notice
 * inside the versioning meta-box on document edit screens. The buttons are
 * named submit buttons: without JavaScript they post to the server's
 * `admin_action_editpost` router (a server-rendered confirm step, then the same
 * decision); this module intercepts the click and decides inline instead.
 *
 * @module @dpma/admin-version-approval
 * @package
 */

import { getConfig } from 'dpma-config';
import { errorText, postFormData } from 'dpma-fetch-helpers';
import { inlineConfirm } from 'dpma-row-list';
import { announceToScreenReader, getI18n, safeHref } from 'dpma-utils';

let config = {};
let i18n = {};

/**
 * Delay between announcing a successful decision and following the redirect.
 *
 * A live-region announcement is lost if the document unloads in the same task,
 * so the confirmation gets a moment to be read out and seen before the editor
 * is rebuilt.
 */
const REDIRECT_DELAY_MS = 600;

/**
 * Show a WordPress-style inline notice above the meta-box content.
 *
 * Neither type is auto-dismissed on a timer. A success notice is followed by a
 * page navigation (see decide()), which removes it. An error stays until the
 * next attempt replaces it, because a message that vanishes after a fixed
 * delay fails WCAG 2.2.1 for anyone who has not finished reading it. No
 * `is-dismissible` class: WP's common.js only wires the dismiss button for
 * notices present at load, so the class would advertise something absent.
 *
 * @param {HTMLElement} container - The notice parent.
 * @param {string}      type      - 'success' | 'error'.
 * @param {string}      message   - Message text.
 * @param {string}      [reload]  - Target of a "Reload" link in a success notice.
 */
function showNotice(container, type, message, reload) {
	container
		.querySelectorAll('.dpma-version-approval-notice')
		.forEach(function (stale) {
			stale.remove();
		});

	const notice = document.createElement('div');
	notice.className =
		'notice notice-' + type + ' inline dpma-version-approval-notice dpma-version-approval__notice';
	const text = document.createElement('p');
	text.textContent = message;
	if (reload) {
		// The page navigates away after a success, but core's unsaved-changes
		// prompt can keep it here. The confirmation prompt stays busy until the
		// redirect lands, so give the user a live control that does not depend
		// on it.
		const link = document.createElement('a');
		link.href = reload;
		link.textContent = getI18n(i18n, 'reload', '');
		text.append(' ', link);
	}
	notice.appendChild(text);
	container.prepend(notice);
	announceToScreenReader(message, type === 'error' ? 'assertive' : 'polite');
}

/**
 * Send an approve/reject decision and settle the page afterwards.
 *
 * One post-decision contract, shared with the block-editor sidebar panel
 * (version-panel.js): on success follow the server's `redirect` (the edit
 * link) so the editor is rebuilt from the post as it now is. The decision
 * rewrites the live row, and this editor still holds the text it opened with —
 * saving it would write that stale content over the approved version
 * (JS26-F4-01).
 *
 * The confirmation prompt (dpma-row-list `inlineConfirm`) owns the busy state
 * and focus: it replaces the whole Preview/Approve/Reject row, so only one
 * decision can be open or in flight, and it keeps focus on Confirm while the
 * request runs. This returns the promise `inlineConfirm` waits on: `false` on
 * failure (the prompt stays open with its buttons live, so the owner can retry
 * or cancel), anything else on success (the prompt stays busy until the
 * redirect lands).
 *
 * @param {Object}      args
 * @param {HTMLElement} args.container The pending-version notice.
 * @param {string}      args.action    WordPress AJAX action name.
 * @param {Object}      args.fields    Extra request fields (nonce included).
 * @param {string}      args.busyKey   i18n key for the "working" announcement.
 * @param {string}      args.doneKey   i18n key for the success message (when the server sends none).
 * @param {string}      args.failKey   i18n key for the generic failure message.
 * @return {Promise<boolean>} False when the decision failed.
 */
function decide({ container, action, fields, busyKey, doneKey, failKey }) {
	const fail = function (message) {
		showNotice(container, 'error', message);
		return false;
	};

	if (!config.ajaxUrl) {
		return Promise.resolve(fail(getI18n(i18n, 'missingAjaxUrl', '')));
	}

	announceToScreenReader(getI18n(i18n, busyKey, ''));

	return postFormData(config.ajaxUrl, { action, ...fields })
		.then(function (resp) {
			if (resp.success) {
				const target = safeHref(
					resp.data?.redirect,
					window.location.href
				);
				showNotice(
					container,
					'success',
					resp.data?.message ?? getI18n(i18n, doneKey, ''),
					target
				);
				setTimeout(function () {
					window.location.assign(target);
				}, REDIRECT_DELAY_MS);
				return true;
			}
			return fail(resp.data?.message ?? getI18n(i18n, failKey, ''));
		})
		.catch(function (error) {
			// A refusal is an HTTP 4xx/5xx (403 permission, 409 stale or busy,
			// ...): postFormData() rejects with the server's own words, which
			// say why; a network failure has none, so the generic text stands.
			return fail(errorText(error, getI18n(i18n, failKey, '')));
		});
}

/**
 * Open the confirmation for one decision button.
 *
 * `host` is the action row, replaced by the prompt (placement `replace`) so
 * Approve and Reject cannot both be started; cancelling restores the row and
 * returns focus to the button that opened it.
 *
 * @param {HTMLElement} btn               Approve/Reject button.
 * @param {Object}      opts
 * @param {string}      opts.message      Question that names the prompt group.
 * @param {string}      opts.confirmLabel Confirm button label.
 * @param {Object}      [opts.field]      Optional reason field (see inlineConfirm).
 * @param {Function}    opts.send         Called with the reason; returns the decide() promise.
 */
function openDecision(btn, opts) {
	const container = btn.closest('.dpma-pending-version-notice');
	const host = container
		? container.querySelector('.dpma-pending-version-actions')
		: null;
	if (!host) {
		return;
	}

	inlineConfirm({
		host,
		placement: 'replace',
		message: opts.message,
		confirmLabel: opts.confirmLabel,
		cancelLabel: getI18n(i18n, 'cancel', ''),
		confirmClass: 'button button-primary',
		cancelClass: 'button',
		initialFocus: opts.field ? 'field' : 'cancel',
		field: opts.field,
		returnFocus: () => btn,
		onConfirm: (prompt) => opts.send(container, prompt.fieldValue()),
	});
}

function init() {
	config = getConfig('dpma-admin-version-approval-config');
	i18n = config.i18n || {};

	// Approve button.
	document
		.querySelectorAll('.dpma-approve-pending-btn')
		.forEach(function (btn) {
			btn.addEventListener('click', function (event) {
				// A named submit inside the post form: without this the click
				// would post the form to the no-JS router (the server-rendered
				// confirm step) as well as opening the inline prompt.
				event.preventDefault();
				openDecision(btn, {
					message: getI18n(i18n, 'approveConfirm', ''),
					confirmLabel: getI18n(i18n, 'approve', ''),
					send(container) {
						return decide({
							container,
							action: 'dpma_approve_pending_version',
							fields: {
								post_id: btn.getAttribute('data-post-id'),
								nonce: btn.getAttribute('data-nonce'),
								// F-S32-01: bound to the change shown in the box.
								fingerprint:
									btn.getAttribute('data-fingerprint') || '',
							},
							busyKey: 'approving',
							doneKey: 'approved',
							failKey: 'approvalFailed',
						});
					},
				});
			});
		});

	// Reject button.
	document
		.querySelectorAll('.dpma-reject-pending-btn')
		.forEach(function (btn) {
			btn.addEventListener('click', function (event) {
				// A named submit inside the post form: without this the click
				// would post the form to the no-JS router (the server-rendered
				// confirm step) as well as opening the inline prompt.
				event.preventDefault();
				openDecision(btn, {
					message: getI18n(i18n, 'rejectConfirm', ''),
					confirmLabel: getI18n(i18n, 'reject', ''),
					field: {
						label: getI18n(i18n, 'rejectReason', ''),
						placeholder: getI18n(i18n, 'rejectReasonPlaceholder', ''),
						className: 'regular-text',
					},
					send(container, reason) {
						return decide({
							container,
							action: 'dpma_reject_pending_version',
							fields: {
								post_id: btn.getAttribute('data-post-id'),
								nonce: btn.getAttribute('data-nonce'),
								fingerprint:
									btn.getAttribute('data-fingerprint') || '',
								reason,
							},
							busyKey: 'rejecting',
							doneKey: 'rejected',
							failKey: 'rejectionFailed',
						});
					},
				});
			});
		});
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', init);
} else {
	init();
}
