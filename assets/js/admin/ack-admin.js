/**
 * Acknowledgement Admin Module.
 *
 * Handles the pending-users modal, single and bulk reminders, tab navigation
 * and the campaign blast.
 *
 * @module @dpma/ack-admin
 * @package
 */

import { getConfig } from 'dpma-config';
import { openModal } from 'dpma-modal';
import { errorText, postFormData } from 'dpma-fetch-helpers';
import { inlineConfirm } from 'dpma-row-list';
import {
	announceToScreenReader,
	fillTokens,
	getFocusableElements,
	isBusy,
	pluralText,
	runExclusive,
} from 'dpma-utils';

/**
 * The failed answer a thrown request stands for.
 *
 * A refusal answers with its true 4xx status (Obs C-O1), which postFormData()
 * throws with the server's message attached. Keep that message for the
 * caller's `success: false` branch, as the HTTP 200 refusal used to carry it;
 * a failure with no server message leaves the caller's own fallback.
 *
 * @param {Error} err The rejection from postFormData().
 * @return {{success: false, data: Object}} A failed result.
 */
function failedResult(err) {
	return {
		success: false,
		data: true === err?.serverMessage ? { message: err.message } : {},
	};
}

/**
 * Module state.
 */
const state = {
	modal: null,
	modalContent: null,
	modalActions: null,
	bulkButton: null,
	bulkStatus: null,
	scheduleButton: null,
	schedulePanel: null,
	scheduleDatetime: null,
	confirmScheduleButton: null,
	cancelScheduleButton: null,
	currentDocumentId: null,
	triggerElement: null,
	modalHandle: null,
	loadController: null,
	/* Dialog-session counter, bumped each time the dialog closes. A request that
	   writes to this module's selection, status or pending total captures the
	   value when it starts and discards its result if it has changed, so a
	   response that outlives its dialog cannot write into the next one
	   (audit 2026-10-18, S1-03). */
	session: 0,
	/* The open "send to N selected?" prompt (the handle inlineConfirm()
	   returned), or null. updateBulkButton() leaves the bulk button alone while
	   one is open, and any change to the selection withdraws it. */
	bulkPrompt: null,
	/* Selection model for the pending-users dialog (PF-F05-1). The dialog shows
	   one page at a time, so the checked boxes in the DOM are only ever a page.
	   Selection therefore lives here: either an explicit set of ticked user IDs,
	   or "every pending user" (selectAllPending) minus the IDs un-ticked since.
	   "Select all" is resolved by the server, never from the DOM. */
	selected: new Set(),
	excluded: new Set(),
	selectAllPending: false,
	pendingTotal: 0,
	/* Pending "clear the status line" timer (see setBulkStatus()). */
	bulkStatusTimer: null,
};

let config = {};
let i18n = {};

/* =========================================================================
   Helpers
   ========================================================================= */

/**
 * Express a success/error outcome as a state class; colour lives in
 * admin-acks.css. Any other type clears the state.
 *
 * @param {HTMLElement} el   - Status element.
 * @param {string}      type - 'success', 'error' or '' to clear.
 */
function setStatusState(el, type) {
	el.classList.toggle('is-error', type === 'error');
	el.classList.toggle('is-success', type === 'success');
}

/**
 * Write the bulk status line.
 *
 * The line has one pending "clear it" timer at a time: every write cancels the
 * previous one, so a newer message is never erased by an older message's timer.
 *
 * @param {string} message              - Status text, or '' to clear.
 * @param {string} type                 - 'success', 'error' or ''.
 * @param {Object} [options]            - Options.
 * @param {number} [options.clearAfter] - Clear the line after this many ms.
 */
function setBulkStatus(message, type, { clearAfter = 0 } = {}) {
	clearTimeout(state.bulkStatusTimer);
	state.bulkStatusTimer = null;
	if (!state.bulkStatus) {
		return;
	}
	state.bulkStatus.textContent = message;
	setStatusState(state.bulkStatus, type);
	if (clearAfter > 0) {
		state.bulkStatusTimer = setTimeout(
			() => setBulkStatus('', ''),
			clearAfter
		);
	}
}

function resetBulkStatus() {
	setBulkStatus('', '');
}

/* =========================================================================
   Selection (state, not DOM)
   ========================================================================= */

function resetSelection() {
	state.selected.clear();
	state.excluded.clear();
	state.selectAllPending = false;
	state.pendingTotal = 0;
}

function selectedCount() {
	return state.selectAllPending
		? Math.max(0, state.pendingTotal - state.excluded.size)
		: state.selected.size;
}

function isUserSelected(userId) {
	return state.selectAllPending
		? !state.excluded.has(userId)
		: state.selected.has(userId);
}

/**
 * Add the current selection to a bulk request.
 *
 * "Select all" is sent as a flag (plus the IDs un-ticked since) and resolved by
 * the server, so it covers every pending user and not just the visible page.
 *
 * @param {URLSearchParams} params - Request body to extend.
 */
function appendSelection(params) {
	if (state.selectAllPending) {
		params.append('all_pending', '1');
		state.excluded.forEach((id) => params.append('excluded_user_ids[]', id));
		return;
	}
	state.selected.forEach((id) => params.append('user_ids[]', id));
}

/**
 * Untick everything after a successful bulk action.
 */
function clearSelection() {
	resetSelection();
	if (state.modalContent) {
		state.modalContent
			.querySelectorAll('.dpma-user-checkbox, #dpma-select-all-users')
			.forEach((input) => (input.checked = false));
	}
}

/**
 * Take a user out of the client selection model once they have left the pending
 * set (acknowledged on their behalf).
 *
 * The server has already dropped them from the pending set, so the model that
 * mirrors it follows: the id leaves `selected` / `excluded`, the total falls by
 * one, and the bulk button and header checkbox are re-rendered. The id is NOT
 * added to `excluded` — under "select all" that would subtract them twice.
 *
 * @param {string} userId - ID of the user who left the pending set.
 */
function retirePendingUser(userId) {
	/* The count an open bulk confirmation was asked on has just changed. */
	cancelBulkPrompt();
	state.selected.delete(userId);
	state.excluded.delete(userId);
	state.pendingTotal = Math.max(0, state.pendingTotal - 1);
	updateBulkButton();
	syncSelectAllCheckbox();
}

/**
 * Keep the header checkbox true to the selection: ticked only when every
 * pending user (not merely every visible row) is selected.
 */
function syncSelectAllCheckbox() {
	const selectAllCb = document.getElementById('dpma-select-all-users');
	if (selectAllCb) {
		selectAllCb.checked =
			state.pendingTotal > 0 && selectedCount() === state.pendingTotal;
	}
}

/* =========================================================================
   Modal
   ========================================================================= */

/* The dialog contract (ARIA state, focus trap, background inertness, focus
   return) lives entirely in `dpma-modal`. This module used to re-implement it
   locally, as did two other callers, and the copies drifted from the shared
   file and from each other (audit 2026-08-12, JS-C-02). Do not reintroduce
   any of those steps here — extend openModal() instead. */
function showModal() {
	if (!state.modal) {
		return;
	}

	state.modalHandle = openModal(state.modal, {
		onClose: closeModal,
		returnFocus: state.triggerElement || undefined,
	});
}

function closeModal() {
	if (!state.modal) {
		return;
	}

	/* Everything started under this dialog is now stale: bulk, schedule and
	   delegate requests are not aborted (the server may already be acting on
	   them) but their results are no longer applied to module state. */
	state.session += 1;

	/* A pending-users request still in flight belongs to the dialog being
	   closed; abort it so a late response cannot fill a later dialog. */
	if (state.loadController) {
		state.loadController.abort();
		state.loadController = null;
	}

	/* The prompt belongs to a selection that is about to be discarded, and to
	   a dialog that is closing — withdraw it even while its request runs. */
	cancelBulkPrompt({ force: true });

	state.modalContent.replaceChildren();
	resetSelection();

	if (state.modalActions) {
		state.modalActions.hidden = true;
	}

	resetBulkStatus();

	/* Collapse the schedule disclosure so the next open starts clean. Focus is
	   left to the modal's own return below, not pulled to the trigger inside a
	   dialog that is closing. */
	toggleSchedulePanel(false, { restoreFocus: false });

	/* cleanup() is the single exit — it releases the trap, un-inerts the
	   background, hides the modal, and restores focus to the trigger. */
	if (state.modalHandle) {
		state.modalHandle.cleanup();
		state.modalHandle = null;
	}

	state.triggerElement = null;
}

/* =========================================================================
   Actions
   ========================================================================= */

/**
 * Fill the single `%s` of a translated sentence with a name.
 *
 * The island keeps the original `%s` msgids so existing translations still
 * match. A replacer function stops `$&`-style sequences in a display name from
 * being expanded.
 *
 * @param {string} template - Translated sentence holding one `%s`.
 * @param {string} name     - Value to insert.
 * @return {string} The filled sentence.
 */
function fillName(template, name) {
	return String(template).replace('%s', () => name);
}

/**
 * Create an element with optional class and text content.
 *
 * @param {string} tag       - Element name.
 * @param {string} className - Class list, or '' for none.
 * @param {string} text      - Text content, or '' for none.
 * @return {HTMLElement} The new element.
 */
function makeEl(tag, className, text) {
	const el = document.createElement(tag);
	if (className) {
		el.className = className;
	}
	if (text) {
		el.textContent = text;
	}
	return el;
}

/**
 * Build one row of the pending-users table.
 *
 * @param {Object}  row        - { id, name, email, roles } from the endpoint.
 * @param {string}  documentId - Document the dialog is open for.
 * @param {boolean} proxy      - Whether "acknowledge on behalf" is enabled.
 * @return {HTMLTableRowElement} The row.
 */
function buildPendingRow(row, documentId, proxy) {
	const userId = String(row.id);
	const name = String(row.name);
	const tr = document.createElement('tr');

	const checkCell = document.createElement('td');
	const checkbox = makeEl('input', 'dpma-user-checkbox', '');
	checkbox.type = 'checkbox';
	checkbox.value = userId;
	checkbox.setAttribute('aria-label', fillName(i18n.selectUser, name));
	checkCell.appendChild(checkbox);

	const actions = document.createElement('td');
	const reminder = makeEl('button', 'button dpma-send-reminder', '');
	reminder.type = 'button';
	reminder.dataset.userId = userId;
	reminder.dataset.documentId = documentId;
	reminder.setAttribute('aria-label', fillName(i18n.sendReminderTo, name));
	reminder.textContent = i18n.rowSendReminder;
	actions.appendChild(reminder);

	if (proxy) {
		const delegate = makeEl('button', 'button dpma-delegate-ack', '');
		delegate.type = 'button';
		delegate.dataset.userId = userId;
		delegate.dataset.userName = name;
		delegate.dataset.documentId = documentId;
		delegate.setAttribute(
			'aria-label',
			fillName(i18n.acknowledgeOnBehalfOf, name)
		);
		delegate.textContent = i18n.rowAcknowledgeOnBehalf;
		actions.appendChild(delegate);
	}

	tr.append(
		checkCell,
		makeEl('td', '', name),
		makeEl('td', '', String(row.email)),
		makeEl('td', '', String(row.roles)),
		actions
	);
	return tr;
}

/**
 * Build the pending-users list (table region + pager) from the endpoint data.
 *
 * Same classes, ids, roles and ARIA the delegated handlers and the stylesheet
 * key on; every string is set through textContent / setAttribute.
 *
 * @param {Object} data       - { rows, total, page, pages, summary, proxy }.
 * @param {string} documentId - Document the dialog is open for.
 * @return {DocumentFragment} The list, ready to insert.
 */
function buildPendingList(data, documentId) {
	const fragment = document.createDocumentFragment();

	if (data.rows.length === 0) {
		fragment.appendChild(makeEl('p', '', i18n.noPending));
		return fragment;
	}

	const scroll = makeEl('div', 'dpma-table-scroll', '');
	scroll.tabIndex = 0;
	scroll.setAttribute('role', 'region');
	scroll.setAttribute('aria-label', i18n.pendingUsersRegion);

	const table = makeEl('table', 'widefat striped', '');
	const headRow = document.createElement('tr');

	const selectAllCell = makeEl('th', 'dpma-u-w-30', '');
	const selectAll = document.createElement('input');
	selectAll.type = 'checkbox';
	selectAll.id = 'dpma-select-all-users';
	selectAll.title = i18n.selectAllTitle;
	selectAll.setAttribute('aria-label', i18n.selectAllUsers);
	selectAllCell.appendChild(selectAll);

	headRow.append(
		selectAllCell,
		makeEl('th', '', i18n.colUser),
		makeEl('th', '', i18n.colEmail),
		makeEl('th', '', i18n.colRole),
		makeEl('th', '', i18n.colActions)
	);
	const thead = document.createElement('thead');
	thead.appendChild(headRow);

	const proxy = data.proxy === true;
	const tbody = document.createElement('tbody');
	data.rows.forEach((row) => {
		tbody.appendChild(buildPendingRow(row, documentId, proxy));
	});

	table.append(thead, tbody);
	scroll.appendChild(table);

	const pager = makeEl('div', 'dpma-pending-pager', '');
	pager.appendChild(
		makeEl('span', 'dpma-pending-range', String(data.summary || ''))
	);

	const page = Number(data.page) || 1;
	const pages = Number(data.pages) || 1;
	if (pages > 1) {
		const previous = makeEl('button', 'button dpma-pending-page', '');
		previous.type = 'button';
		previous.dataset.page = String(page - 1);
		previous.disabled = page <= 1;
		previous.textContent = i18n.previous;

		const next = makeEl('button', 'button dpma-pending-page', '');
		next.type = 'button';
		next.dataset.page = String(page + 1);
		next.disabled = page >= pages;
		next.textContent = i18n.next;

		pager.append(previous, next);
	}

	fragment.append(scroll, pager);
	return fragment;
}

function loadPendingUsers(documentId, page = 1) {
	/* One request in flight per dialog: a newer load supersedes the previous
	   one, and a superseded response is dropped (see the signal check below). */
	if (state.loadController) {
		state.loadController.abort();
	}
	const controller = new AbortController();
	state.loadController = controller;

	/* True when this load was triggered from inside the list (a paging button),
	   which the "Loading…" swap below is about to remove from the page. */
	const focusWasInList = state.modalContent.contains(
		state.modalContent.ownerDocument.activeElement
	);

	const loadingP = document.createElement('p');
	loadingP.textContent = i18n.loading;
	state.modalContent.replaceChildren(loadingP);
	/* The swap just removed the control that held focus. Park focus on the dialog
	   content now, while it is lost, so it is inside the dialog whichever way the
	   request ends (success, an error response, or a thrown failure). */
	if (focusWasInList) {
		if (!state.modalContent.hasAttribute('tabindex')) {
			state.modalContent.setAttribute('tabindex', '-1');
		}
		state.modalContent.focus();
	}
	/* The dialog opens on a single "Loading…" paragraph, then its ENTIRE body and
	   its available controls are replaced asynchronously. aria-busy marks the
	   region as updating so AT does not read a half-swapped table; the outcome is
	   announced below (audit 2026-08-12, JS-B-10). */
	state.modalContent.setAttribute('aria-busy', 'true');
	if (state.modalActions) {
		state.modalActions.hidden = true;
	}

	const params = new URLSearchParams({
		action: 'dpma_get_pending_users',
		nonce: config.nonce,
		document_id: documentId,
		page,
	});

	postFormData(config.ajaxUrl, params, { signal: controller.signal })
		.then((result) => {
			/* Ignore a response that is no longer this dialog's: aborted, or the
			   dialog has since been (re)opened for another document. Bulk send
			   posts the checked user IDs against state.currentDocumentId, so a
			   stale list would target the wrong document. */
			if (
				controller.signal.aborted ||
				state.loadController !== controller ||
				String(state.currentDocumentId) !== String(documentId)
			) {
				return;
			}
			state.loadController = null;
			state.modalContent.removeAttribute('aria-busy');

			if (result.success && Array.isArray(result.data?.rows)) {
				/* The endpoint returns rows, not markup: the list is built here from
				   createElement()/textContent, so no server string is parsed as HTML.
				   The "Loading…" swap above already parked focus on the dialog
				   content (a paging click), so a plain replaceChildren() is enough. */
				state.modalContent.replaceChildren(
					buildPendingList(result.data, documentId)
				);

				/* The server pages the list; `total` is the whole pending set
				   and the rows below are just this page. Restore each row's
				   tick from the selection state (one pass over <= one page). */
				const userCount = Number(result.data.total) || 0;
				if (userCount !== state.pendingTotal) {
					/* "Select all" resolves against the total, so a changed total
					   changes the count an open bulk prompt was confirmed on. */
					cancelBulkPrompt();
				}
				state.pendingTotal = userCount;
				const rows = state.modalContent.querySelectorAll(
					'.dpma-user-checkbox'
				);
				rows.forEach((cb) => {
					cb.checked = isUserSelected(cb.value);
				});
				updateBulkButton();
				syncSelectAllCheckbox();

				if (rows.length > 0 && state.modalActions) {
					state.modalActions.hidden = false;
				}

				/* Announce the count, not just "loaded": the number of pending
				   users is the whole point of opening this dialog, and whether
				   the bulk toolbar appeared depends on it. */
				announceToScreenReader(
					fillTokens(
						pluralText(i18n.pendingUsersLoaded, userCount, '', ''),
						{ count: userCount }
					)
				);
			} else {
				const message =
					result.data?.message ??
					i18n.error;
				const errP = document.createElement('p');
				errP.className = 'error';
				// Failures were equally silent — a plain <p> with no role.
				errP.setAttribute('role', 'alert');
				errP.textContent = message;
				state.modalContent.replaceChildren(errP);
				announceToScreenReader(message, 'assertive');
			}
		})
		.catch((err) => {
			if (
				controller.signal.aborted ||
				state.loadController !== controller
			) {
				return;
			}
			state.loadController = null;
			state.modalContent.removeAttribute('aria-busy');
			const message = errorText(err, i18n.error);
			const catchP = document.createElement('p');
			catchP.className = 'error';
			catchP.setAttribute('role', 'alert');
			catchP.textContent = message;
			state.modalContent.replaceChildren(catchP);
			announceToScreenReader(message, 'assertive');
		});
}

function updateBulkButton() {
	if (!state.bulkButton) {
		return;
	}
	const checkedCount = selectedCount();
	/* The bulk button's enabled state and label have one writer at a time: this
	   renderer while the button is idle, and sendBulkReminders() while its
	   confirmation is open or its request is in flight. Without that, a tick
	   re-enabled the button and overwrote "Loading…" mid-send. */
	const bulkLocked = isBusy(state.bulkButton) || null !== state.bulkPrompt;
	if (checkedCount > 0) {
		if (!bulkLocked) {
			state.bulkButton.disabled = false;
			state.bulkButton.textContent = fillTokens(
				pluralText(i18n.sendToSelected, checkedCount, '', ''),
				{ count: checkedCount }
			);
		}
		if (state.scheduleButton) {
			state.scheduleButton.disabled = false;
			state.scheduleButton.textContent = fillTokens(
				pluralText(i18n.scheduleToSelected, checkedCount, '', ''),
				{ count: checkedCount }
			);
		}
	} else {
		if (!bulkLocked) {
			// shared-primitive-exempt: selection gating (nothing ticked), not a busy state
			state.bulkButton.disabled = true;
			state.bulkButton.textContent =
				i18n.sendReminder;
		}
		if (state.scheduleButton) {
			// shared-primitive-exempt: selection gating (nothing ticked), not a busy state
			state.scheduleButton.disabled = true;
			state.scheduleButton.textContent = i18n.schedule;
		}
	}
}

/**
 * Labels for the shared inline confirm prompt.
 *
 * @return {{confirmLabel: string, cancelLabel: string}} Button labels.
 */
function confirmLabels() {
	return {
		confirmLabel: i18n.confirm,
		cancelLabel: i18n.cancel,
	};
}

/**
 * Withdraw an open bulk confirmation without moving focus.
 *
 * Called when the selection it was confirmed on changes (or is discarded), so
 * the set the user agreed to can never differ from the set that is sent. Focus
 * stays where the user is: it is on the control that changed the selection.
 * A prompt whose request is already in flight is left to finish — that request
 * carries the snapshot the user confirmed — unless `force` is set because the
 * dialog itself is closing.
 *
 * @param {Object}  [options]       - Options.
 * @param {boolean} [options.force] - Withdraw it even while its request runs.
 */
function cancelBulkPrompt({ force = false } = {}) {
	const prompt = state.bulkPrompt;
	if (!prompt || (!force && isBusy(prompt.confirmButton))) {
		return;
	}
	state.bulkPrompt = null;
	prompt.close(false);
}

/**
 * Post the bulk reminder request and report the outcome in the status line.
 *
 * @param {URLSearchParams} params  - The request built when the prompt opened.
 * @param {number}          session - Dialog session the request belongs to.
 * @return {Promise<boolean>} True when the reminders were queued.
 */
async function postBulkReminders(params, session) {
	setBulkStatus('', '');
	try {
		const result = await postFormData(config.ajaxUrl, params);

		/* The dialog closed while this ran: report the outcome, touch nothing. */
		if (session !== state.session) {
			return true === result.success;
		}

		if (result.success) {
			setBulkStatus(
				`✓ ${result.data?.message ?? i18n.queued}`,
				'success',
				{ clearAfter: 3000 }
			);
			clearSelection();
			return true;
		}
		setBulkStatus(
			result.data?.message ?? i18n.error,
			'error'
		);
	} catch (err) {
		if (session === state.session) {
			setBulkStatus(errorText(err, i18n.error), 'error');
		}
	}
	return false;
}

function sendBulkReminders() {
	const count = selectedCount();
	if (count === 0 || isBusy(state.bulkButton)) {
		return;
	}
	if (state.bulkPrompt) {
		// Re-activating the trigger returns to the open prompt.
		state.bulkPrompt.focusDefault();
		return;
	}

	/* Snapshot the request from the selection the confirmation is about. It is
	   built here, before the prompt, not when Confirm is pressed: the live
	   selection can differ by then ("Select all" turns a confirmed 3 into every
	   pending user). */
	const session = state.session;
	const params = new URLSearchParams();
	params.append('action', 'dpma_send_bulk_reminders');
	params.append('nonce', config.nonce);
	params.append('document_id', state.currentDocumentId);
	appendSelection(params);

	const message = fillTokens(
		pluralText(i18n.confirmBulkReminder, count, '', ''),
		{ count }
	);

	/* The request runs inside the prompt's confirm, so its Confirm/Cancel stay
	   busy until it settles and the prompt closes only on success; the bulk
	   button is held busy too (runExclusive), which is what keeps
	   updateBulkButton() from relabelling it mid-send. */
	state.bulkPrompt = inlineConfirm({
		host: state.bulkButton,
		message,
		...confirmLabels(),
		returnFocus: () => state.bulkButton,
		onCancel: () => {
			state.bulkPrompt = null;
			updateBulkButton();
		},
		onConfirm: async (handle) => {
			const label = state.bulkButton.textContent;
			state.bulkButton.textContent = i18n.loading;
			const sent = await runExclusive(
				state.bulkButton,
				() => postBulkReminders(params, session),
				{ releaseOnSuccess: true }
			);
			/* The dialog this prompt belonged to is gone (and its prompt was
			   withdrawn on close); the button now serves another dialog. */
			if (session !== state.session) {
				/* Put back the label the in-flight request replaced. */
				updateBulkButton();
				return true === sent;
			}
			if (true !== sent) {
				state.bulkButton.textContent = label;
				return false;
			}
			if (state.bulkPrompt === handle) {
				state.bulkPrompt = null;
			}
			const doc = handle.prompt.ownerDocument;
			const hadFocus = handle.prompt.contains(doc.activeElement);
			if (handle.prompt.isConnected) {
				handle.close(false);
			}
			/* The cleared selection disables the bulk button; returnFocusTo()
			   then keeps focus in the dialog instead of on a dead control. */
			updateBulkButton();
			if (hadFocus) {
				returnFocusTo(state.bulkButton);
			}
			return true;
		},
	});
}

/* Pending "back to the row label" timers, one per Send Reminder button. */
const flashTimers = new WeakMap();

/**
 * Cancel a Send Reminder button's pending "back to its label" timer.
 *
 * @param {HTMLElement} button - The row's Send Reminder button.
 */
function clearFlash(button) {
	clearTimeout(flashTimers.get(button));
	flashTimers.delete(button);
}

/**
 * Put a Send Reminder button back on the label the row was built with.
 *
 * The label is the island's `rowSendReminder`, never whatever the button reads
 * now: that can be a transient "Loading…" or the success text of an earlier
 * send.
 *
 * @param {HTMLElement} button - The row's Send Reminder button.
 */
function restoreReminderLabel(button) {
	clearFlash(button);
	button.textContent = i18n.rowSendReminder;
	button.classList.remove('button-primary');
}

/**
 * Show the success text on a Send Reminder button for a moment, then restore it.
 *
 * @param {HTMLElement} button - The row's Send Reminder button.
 * @param {string}      text   - The success text.
 * @param {number}      ms     - How long to show it.
 */
function flashReminderSent(button, text, ms) {
	clearFlash(button);
	button.textContent = text;
	button.classList.add('button-primary');
	flashTimers.set(
		button,
		setTimeout(() => restoreReminderLabel(button), ms)
	);
}

function sendReminder(userId, documentId, button) {
	inlineConfirm({
		host: button,
		message: i18n.confirmSingleReminder,
		...confirmLabels(),
		onConfirm: async (handle) => {
			/* A second send inside the previous one's 2 s flash must not leave
			   the first timer to overwrite this one's label. */
			clearFlash(button);
			clearInlineStatus(button);
			button.classList.remove('button-primary');
			button.textContent = i18n.loading;

			const params = new URLSearchParams({
				action: 'dpma_send_reminder',
				nonce: config.nonce,
				user_id: userId,
				document_id: documentId,
			});

			let result = null;
			try {
				result = await postFormData(config.ajaxUrl, params);
			} catch (err) {
				result = failedResult(err);
			}

			if (result && result.success) {
				handle.close(button);
				/* The label swap is silent behind the button's aria-label:
				   announce the outcome through the shared live region. */
				flashReminderSent(button, i18n.sent, 2000);
				announceToScreenReader(i18n.sent);
				return true;
			}

			restoreReminderLabel(button);
			showInlineStatus(
				button,
				result?.data?.message ?? i18n.error,
				'error'
			);
			return false;
		},
	});
}

/**
 * Return keyboard focus to a control after an inline confirmation resolves.
 *
 * Removing the prompt (which held focus) drops focus to <body>; the modal's
 * trap only recovers on the next Tab, so a screen-reader user loses their place
 * (WCAG 2.4.3). Focus goes back to the invoking control when it is still
 * operable, otherwise to the open dialog's content region.
 *
 * @param {HTMLElement} el - The control that opened the prompt.
 */
function returnFocusTo(el) {
	if (el && el.isConnected && !el.disabled) {
		el.focus();
		return;
	}
	if (
		state.modalContent &&
		state.modalContent.isConnected &&
		state.modal &&
		!state.modal.hidden
	) {
		if (!state.modalContent.hasAttribute('tabindex')) {
			state.modalContent.setAttribute('tabindex', '-1');
		}
		state.modalContent.focus();
	}
}

/**
 * Remove the inline status that follows an element, if any.
 *
 * An error stays on screen until the next action on its row, so each new action
 * (and each new status) clears the previous one here rather than on a timer.
 *
 * @param {HTMLElement} el - Reference element.
 */
function clearInlineStatus(el) {
	const next = el && el.nextElementSibling;
	if (next && next.classList.contains('dpma-inline-status')) {
		next.remove();
	}
}

/**
 * Show an inline status near an element.
 *
 * A success is brief and retires itself after 3 s, unless the caller passes
 * `persist`: a status that is the only written account of a state that outlives
 * the toast (a retired row) stays. An error is not a toast: it is the only
 * visible account of what went wrong, so it persists until the next action on
 * that row (WCAG 3.3.1 / 2.2.1).
 *
 * @param {HTMLElement} el                - Reference element.
 * @param {string}      message           - Status message.
 * @param {string}      type              - 'error' or 'success'.
 * @param {Object}      [options]         - Options.
 * @param {boolean}     [options.persist] - Keep a success status in place.
 */
function showInlineStatus(el, message, type, { persist = false } = {}) {
	clearInlineStatus(el);
	const status = document.createElement('span');
	status.className = 'dpma-inline-status dpma-inline-status-' + type;
	/* No role here: the shared live region below is the one announcement, and a
	   role on this node would make assistive tech read the message twice. */
	status.textContent = message;
	setStatusState(status, type === 'error' ? 'error' : 'success');
	el.parentNode.insertBefore(status, el.nextSibling);
	announceToScreenReader(message, type === 'error' ? 'assertive' : 'polite');
	if (type !== 'error') {
		if (!persist) {
			setTimeout(() => status.remove(), 3000);
		}
	}
}

function toggleSchedulePanel(show, { restoreFocus = true } = {}) {
	if (!state.schedulePanel) {
		return;
	}
	/* Hiding the panel removes Cancel / Confirm (which sit inside it) from the
	   page. If one of them holds focus, hand it back to the disclosure's trigger
	   — or the dialog when the trigger is no longer operable — rather than let
	   it fall to <body> (WCAG 2.4.3). */
	const panelHadFocus =
		restoreFocus &&
		!show &&
		state.schedulePanel.contains(state.schedulePanel.ownerDocument.activeElement);
	// Use the `hidden` attribute as the source of truth — markup now ships
	// with `hidden` instead of inline `style="display:none"`. Keep the
	// trigger button's `aria-expanded` in sync so AT announces the state.
	// UX review 2026-05-19 Pass 4 — 2E-006 / 2E-D9.
	state.schedulePanel.hidden = !show;
	if (state.scheduleButton) {
		state.scheduleButton.setAttribute(
			'aria-expanded',
			show ? 'true' : 'false'
		);
	}
	if (show && state.scheduleDatetime) {
		/* The default (tomorrow 09:00) and the earliest time (now) are rendered by
		   the server in the site timezone, the zone the schedule is read back in.
		   Opening the panel only returns the field to that default; the browser's
		   own clock and zone are never consulted. */
		state.scheduleDatetime.value = state.scheduleDatetime.defaultValue;
		state.scheduleDatetime.focus();
	}
	if (panelHadFocus) {
		returnFocusTo(state.scheduleButton);
	}
}

async function confirmSchedule() {
	if (selectedCount() === 0 || !state.scheduleDatetime) {
		return;
	}

	const scheduledAt = state.scheduleDatetime.value;
	if (!scheduledAt) {
		setBulkStatus(
			i18n.scheduleFuture,
			'error'
		);
		return;
	}

	/* Built from the selection as it stands at the click, before any await. */
	const session = state.session;
	const params = new URLSearchParams();
	params.append('action', 'dpma_schedule_bulk_reminders');
	params.append('nonce', config.nonce);
	params.append('document_id', state.currentDocumentId);
	params.append('scheduled_at', scheduledAt);
	appendSelection(params);

	/* aria-disabled, not disabled: the focused Confirm button must keep focus so
	   the panel's close path can hand it back to the trigger. */
	await runExclusive(
		state.confirmScheduleButton,
		async () => {
			setBulkStatus('', '');

			try {
				const result = await postFormData(config.ajaxUrl, params);

				/* The dialog closed while this ran: apply nothing to the next. */
				if (session !== state.session) {
					return;
				}

				if (result.success) {
					setBulkStatus(
						`✓ ${result.data?.message ?? i18n.scheduled}`,
						'success',
						{ clearAfter: 5000 }
					);
					/* Clear the selection first: it disables the Schedule button,
					   and the panel's focus return must see that and fall back to
					   the dialog instead of a disabled trigger. */
					clearSelection();
					updateBulkButton();
					toggleSchedulePanel(false);
				} else {
					setBulkStatus(
						result.data?.message ??
							i18n.error,
						'error'
					);
				}
			} catch (err) {
				if (session === state.session) {
					setBulkStatus(errorText(err, i18n.error), 'error');
				}
			}
		},
		{ releaseOnSuccess: true }
	);
}

/**
 * Find the nearest control that can still take focus after a row was retired.
 *
 * Walks forward, then backward, over the sibling rows and skips any row already
 * marked inert by an earlier delegation (focus() on an inert subtree is a
 * silent no-op that drops focus to <body>).
 *
 * @param {HTMLElement} row - The row that was just made inert.
 * @return {HTMLElement|null} The first focusable control found, or null.
 */
function findOperableTarget(row) {
	for (const direction of ['nextElementSibling', 'previousElementSibling']) {
		for (let el = row[direction]; el; el = el[direction]) {
			if (el.inert) {
				continue;
			}
			const [first] = getFocusableElements(el);
			if (first) {
				return first;
			}
		}
	}
	return null;
}

/**
 * Where focus goes once a row has been retired: the nearest operable control,
 * else the dialog's content region.
 *
 * @param {HTMLElement|null} row - The retired row.
 * @return {HTMLElement|null} The element to focus.
 */
function focusAfterRetire(row) {
	const nextTarget = row ? findOperableTarget(row) : null;
	if (nextTarget) {
		return nextTarget;
	}
	if (state.modalContent) {
		if (!state.modalContent.hasAttribute('tabindex')) {
			state.modalContent.setAttribute('tabindex', '-1');
		}
		return state.modalContent;
	}
	return null;
}

function delegateAcknowledgement(userId, userName, documentId, button) {
	const message = fillTokens(
		i18n.delegateConfirm,
		{ name: userName }
	);
	inlineConfirm({
		host: button,
		message,
		...confirmLabels(),
		initialFocus: 'field',
		field: {
			label: i18n.delegateReason,
			multiline: true,
			required: true,
			requiredMessage: i18n.delegateReasonRequired,
		},
		onConfirm: async (handle) => {
			const originalText = button.textContent;
			const session = state.session;
			clearInlineStatus(button);
			button.textContent = i18n.loading;

			const params = new URLSearchParams({
				action: 'dpma_delegate_acknowledgement',
				nonce: config.nonce,
				user_id: userId,
				document_id: documentId,
				reason: handle.fieldValue(),
			});

			let result = null;
			try {
				result = await postFormData(config.ajaxUrl, params);
			} catch (err) {
				result = failedResult(err);
			}

			/* The request has finished either way: the label must not keep
			   reading "Loading…". */
			button.textContent = originalText;

			/* The dialog closed while this ran. The button, its row and the
			   prompt left the page with it; the pending total and selection now
			   belong to whichever dialog is open, so retire nothing from them. */
			if (session !== state.session) {
				return Boolean(result && result.success);
			}

			if (!result || !result.success) {
				showInlineStatus(
					button,
					result?.data?.message ?? i18n.error,
					'error'
				);
				return false;
			}

			// Mark the row done and take it out of service.
			const row = button.closest('tr');
			if (row) {
				row.classList.add('dpma-row-done');

				/* `pointer-events: none` suppresses the MOUSE only. Every button
				   in the row stayed focusable and activatable by keyboard, so a
				   keyboard user could Tab into a row the UI presents as
				   completed and re-fire "Send Reminder" or "Acknowledge on
				   Behalf" — generating a duplicate audit-trail event on a
				   compliance record (audit 2026-08-12, JS-B-11).

				   `inert` is the property that actually matches the intent: it
				   removes the subtree from the tab order AND the accessibility
				   tree, so the row stops being operable by any input method
				   rather than just looking that way. pointer-events is kept as
				   a belt-and-braces mouse guard (.dpma-row-done sets it from the
				   stylesheet); the success tint and the persistent status below
				   are the visual cue. The row is never dimmed: element opacity
				   would take its text below 4.5:1. */
				row.inert = true;
				row.querySelectorAll('.dpma-user-checkbox').forEach((input) => {
					input.checked = false;
					// shared-primitive-exempt: permanent retirement of a delegated row, not a busy state
					input.disabled = true;
				});
				/* The state is written, not only tinted: the buttons take the house
				   unavailable look (aria-disabled, styled in admin-core.css) and the
				   persistent status below names what happened (WCAG 1.4.1). */
				row.querySelectorAll('.button').forEach((control) => {
					control.setAttribute('aria-disabled', 'true');
				});
			}
			retirePendingUser(String(userId));

			/* showInlineStatus announces through the shared live region, which is
			   the one announcement: its own node sits inside the row that was just
			   inerted, so AT never reads it a second time. The text persists so a
			   sighted user still reads the outcome after the 3 s toast would have
			   gone. The prompt closes onto a control that is still operable. */
			showInlineStatus(
				button,
				`✓ ${result.data?.message ?? i18n.delegated}`,
				'success',
				{ persist: true }
			);
			handle.close(() => focusAfterRetire(row));
			return true;
		},
	});
}

/* =========================================================================
   Event Handlers
   ========================================================================= */

function handleClick(event) {
	const viewPending = event.target.closest('.dpma-view-pending');
	if (viewPending) {
		/* "View pending" is a real link to the server-rendered pending list
		   (F-S1-17). A modified or non-primary click keeps its native meaning
		   (open the list in a new tab or window); a plain click opens the
		   dialog instead. */
		if (
			event.button !== 0 ||
			event.metaKey ||
			event.ctrlKey ||
			event.shiftKey ||
			event.altKey
		) {
			return;
		}
		event.preventDefault();
		const documentId = viewPending.dataset.documentId;
		if (documentId) {
			state.currentDocumentId = documentId;
			state.triggerElement = viewPending;
			resetSelection();
			/* Load first, then open: the synchronous "Loading…" swap gives the
			   dialog its initial content before openModal() picks a focus
			   target. Opening lives here, not in loadPendingUsers(), which a
			   pager click calls again on the already-open dialog — that path
			   only swaps content (F-S1-01). */
			loadPendingUsers(documentId);
			showModal();
		}
		return;
	}

	const pagerButton = event.target.closest('.dpma-pending-page');
	if (pagerButton) {
		event.preventDefault();
		const targetPage = Number(pagerButton.dataset.page);
		if (state.currentDocumentId && targetPage > 0) {
			loadPendingUsers(state.currentDocumentId, targetPage);
		}
		return;
	}

	const closeButton = event.target.closest('.dpma-modal-close');
	if (closeButton) {
		closeModal();
		return;
	}

	const reminderButton = event.target.closest('.dpma-send-reminder');
	if (reminderButton) {
		event.preventDefault();
		const userId = reminderButton.dataset.userId;
		const documentId = reminderButton.dataset.documentId;
		if (userId && documentId) {
			sendReminder(userId, documentId, reminderButton);
		}
		return;
	}

	const bulkButton = event.target.closest('#dpma-bulk-send-reminder');
	if (bulkButton) {
		event.preventDefault();
		sendBulkReminders();
		return;
	}

	const scheduleBtn = event.target.closest('#dpma-schedule-reminder');
	if (scheduleBtn) {
		event.preventDefault();
		toggleSchedulePanel(true);
		return;
	}

	const confirmScheduleBtn = event.target.closest('#dpma-confirm-schedule');
	if (confirmScheduleBtn) {
		event.preventDefault();
		confirmSchedule();
		return;
	}

	const cancelScheduleBtn = event.target.closest('#dpma-cancel-schedule');
	if (cancelScheduleBtn) {
		event.preventDefault();
		toggleSchedulePanel(false);
		return;
	}

	const delegateBtn = event.target.closest('.dpma-delegate-ack');
	if (delegateBtn) {
		event.preventDefault();
		const userId = delegateBtn.dataset.userId;
		const userName = delegateBtn.dataset.userName;
		const documentId = delegateBtn.dataset.documentId;
		if (userId && documentId) {
			delegateAcknowledgement(userId, userName, documentId, delegateBtn);
		}
	}
}

function handleChange(event) {
	const selectAll = event.target.closest('#dpma-select-all-users');
	if (selectAll) {
		/* "Select all" means every pending user, not the rows on this page: the
		   server resolves the set, so only the flag is held here. */
		cancelBulkPrompt();
		state.selected.clear();
		state.excluded.clear();
		state.selectAllPending = selectAll.checked;
		state.modalContent
			.querySelectorAll('.dpma-user-checkbox')
			.forEach((cb) => {
				cb.checked = selectAll.checked;
			});
		updateBulkButton();
		return;
	}

	const checkbox = event.target.closest('.dpma-user-checkbox');
	if (checkbox) {
		const userId = checkbox.value;
		cancelBulkPrompt();
		if (state.selectAllPending) {
			if (checkbox.checked) {
				state.excluded.delete(userId);
			} else {
				state.excluded.add(userId);
			}
		} else if (checkbox.checked) {
			state.selected.add(userId);
		} else {
			state.selected.delete(userId);
		}
		updateBulkButton();
		syncSelectAllCheckbox();
	}
}

/* =========================================================================
   Tab navigation
   ========================================================================= */

/**
 * Enhance the tab strip (progressive enhancement).
 *
 * The server renders only the active tab's content (PF-F12-1), and each tab is
 * a real link to `?tab=…`, so navigation works with no JavaScript at all. This
 * adds the WAI-ARIA tabs keyboard model on top: a roving tabindex, arrows/Home/End
 * to move focus along the tablist, and Space to follow the focused tab (Enter
 * already follows a link natively). The tabindex is set here rather than in the
 * markup because a server-rendered tabindex="-1" link would be unreachable by
 * keyboard when this script does not run. The shared client-side tab switcher
 * deliberately does not bind to this screen.
 */
function initTabNavigation() {
	const tablist = document.querySelector('#dpma-ack-tabs [role="tablist"]');
	if (!tablist) {
		return;
	}

	const tabs = Array.from(tablist.querySelectorAll('[role="tab"]'));
	if (!tabs.length) {
		return;
	}

	function setRoving(active) {
		tabs.forEach((tab) => {
			tab.setAttribute('tabindex', tab === active ? '0' : '-1');
		});
	}

	function focusTab(index) {
		const next = tabs[(index + tabs.length) % tabs.length];
		setRoving(next);
		next.focus();
	}

	setRoving(tabs.find((tab) => tab.getAttribute('aria-selected') === 'true') || tabs[0]);

	tabs.forEach((tab, index) => {
		// The current tab's link is a reload; keep the page where it is.
		tab.addEventListener('click', (event) => {
			if (tab.getAttribute('aria-selected') === 'true') {
				event.preventDefault();
			}
		});

		tab.addEventListener('keydown', (event) => {
			const moves = {
				ArrowRight: () => focusTab(index + 1),
				ArrowLeft: () => focusTab(index - 1),
				Home: () => focusTab(0),
				End: () => focusTab(tabs.length - 1),
				' ': () => tab.click(),
			};
			if (moves[event.key]) {
				event.preventDefault();
				moves[event.key]();
			}
		});
	});
}

/* =========================================================================
   Campaign blast
   ========================================================================= */

/**
 * Enhance the campaign blast form.
 *
 * The button submits a real admin-post form, so the blast works without
 * JavaScript (F-S1-17). Here the submit is intercepted: an inline confirm, then
 * the same fields go to the AJAX twin of that handler and the outcome is shown
 * in place. i18n strings are embedded as data-i18n-* attributes on the button so
 * no PHP-interpolated inline script is required.
 */
function initCampaignBlast() {
	const btn = document.getElementById('dpma-campaign-blast-btn');
	const form = btn ? btn.form : null;
	if (!form) {
		return;
	}

	const resultEl = document.getElementById('dpma-campaign-blast-result');

	form.addEventListener('submit', function (event) {
		/* Synchronously, before any await: the native post must not go out. */
		event.preventDefault();

		/* A sent blast leaves the button busy; a click on it must not open a
		   second confirmation that could never run. */
		if (isBusy(btn)) {
			return;
		}

		/* Was window.confirm() behind an eslint-disable (audit 2026-08-12,
		   JS-B-12); it is the shared inline confirm, like every sibling action,
		   so nothing on this screen blocks (WCAG 2.1 AA). Re-submitting while
		   the prompt is open returns to it instead of stacking a second one. */
		inlineConfirm({
			host: btn,
			message: btn.getAttribute('data-i18n-confirm') || '',
			...confirmLabels(),
			onConfirm: (handle) => sendCampaignBlast(handle),
		});
	});

	/**
	 * Send the blast once confirmed.
	 *
	 * Busy through runExclusive (aria-disabled), not `disabled`: disabling the
	 * focused button blurred it to <body>. It also gives the success path its
	 * right ending for a one-shot send — the button stays busy and takes focus
	 * back from the closing prompt. Only a failure (the task returns false)
	 * re-enables it, and the prompt stays open so the send can be retried.
	 *
	 * @param {Object} handle - The open prompt's handle.
	 * @return {Promise<boolean>} True when the blast was sent.
	 */
	async function sendCampaignBlast(handle) {
		const sent = await runExclusive(btn, async function () {
			/* The label the server rendered ("Send reminders to 12 pending
			   users"), put back on a failure: there is no generic string to
			   fall back to that is true for this count. */
			const label = btn.textContent;
			btn.textContent = btn.getAttribute('data-i18n-sending') || '…';

			try {
				/* The form's own fields (action, campaign_id, nonce): one
				   request shape for both the admin-post and the AJAX handler. */
				const res = await postFormData(
					config.ajaxUrl,
					new URLSearchParams(new FormData(form))
				);
				if (!res || typeof res !== 'object' || Array.isArray(res)) {
					throw new Error('Unexpected response shape');
				}
				if (res.success) {
					btn.textContent = btn.getAttribute('data-i18n-sent') || '✔';
					const sentText =
						res.data?.message ??
						(btn.getAttribute('data-i18n-sent') || '✔');
					if (resultEl) {
						resultEl.textContent = sentText;
						resultEl.classList.add('dpma-campaign-blast-result');
						setStatusState(resultEl, 'success');
					}
					/* #dpma-campaign-blast-result is a plain <span>: announce via
					   the shared region (the one live region) rather than adding
					   role="status", which would announce a second time. */
					announceToScreenReader(sentText);
					handle.close(btn);
					return true;
				}

				btn.textContent = label;
				const failText = res.data?.message
					? res.data.message
					: btn.getAttribute('data-i18n-error') || '';
				if (resultEl) {
					resultEl.textContent = failText;
					resultEl.classList.add('dpma-campaign-blast-result');
					setStatusState(resultEl, 'error');
				}
				announceToScreenReader(failText, 'assertive');
			} catch (err) {
				btn.textContent = label;
				const errText = errorText(
					err,
					btn.getAttribute('data-i18n-error') || ''
				);
				if (resultEl) {
					resultEl.textContent = errText;
					resultEl.classList.add('dpma-campaign-blast-result');
					setStatusState(resultEl, 'error');
				}
				announceToScreenReader(errText, 'assertive');
			}
			return false;
		});
		return true === sent;
	}
}

/* =========================================================================
   Init
   ========================================================================= */

function init() {
	config = getConfig('dpma-ack-admin-config');
	i18n = config.i18n || {};

	initTabNavigation();

	if (!config.ajaxUrl) {
		return;
	}

	state.modal = document.getElementById('dpma-pending-modal');
	state.modalContent = document.getElementById('dpma-pending-users-list');
	state.modalActions = document.querySelector('.dpma-modal-actions');
	state.bulkButton = document.getElementById('dpma-bulk-send-reminder');
	state.bulkStatus = document.getElementById('dpma-bulk-status');
	state.scheduleButton = document.getElementById('dpma-schedule-reminder');
	state.schedulePanel = document.getElementById('dpma-schedule-panel');
	state.scheduleDatetime = document.getElementById('dpma-schedule-datetime');
	state.confirmScheduleButton = document.getElementById(
		'dpma-confirm-schedule'
	);
	state.cancelScheduleButton = document.getElementById(
		'dpma-cancel-schedule'
	);

	/* The "View pending" links open the dialog once this module runs. */
	document.querySelectorAll('.dpma-view-pending').forEach((link) => {
		link.setAttribute('aria-haspopup', 'dialog');
	});

	document.addEventListener('click', handleClick);
	document.addEventListener('change', handleChange);

	initCampaignBlast();
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', init);
} else {
	init();
}
