/**
 * Confirm-with-reason dialog.
 *
 * Replaces inline `onclick="var r=prompt(...);if(r===null)return false;..."`
 * destructive row actions with a properly-styled accessible dialog. Used
 * by the Pending Approvals admin page for the Reject row
 * action; the same module hooks any element marked
 * `data-dpma-confirm-reason="..."`.
 *
 * Markup contract (PHP-side): a submit button of a POST form, which may live
 * outside it through the `form` attribute.
 *
 *   <button type="submit" form="…"
 *           class="button button-small dpma-reject-btn"
 *           data-dpma-confirm-reason="prompt-string"
 *           data-dpma-confirm-reason-required="0|1">
 *     Reject
 *   </button>
 *
 * A link (`<a href>`) is not a supported trigger. A link is a GET, and the
 * reason is free text: carried in a URL it would land in browser history, server
 * access logs and the Referer header, and the action it confirms would sit on a
 * safe method. The module refuses an anchor trigger rather than navigating.
 *
 * `data-dpma-confirm-reason-mode="confirm"` switches the dialog to a plain
 * confirmation: the prompt, Cancel and Confirm only — no textarea, and no
 * `reason` is sent. Use it for actions whose handler does not read a reason
 * (Approve), so the UI never collects text it then discards.
 *
 * On click:
 *   1. preventDefault on the underlying button.
 *   2. Open a `<dialog>` with the prompt string + a textarea + Cancel/Confirm
 *      (no textarea in "confirm" mode).
 *   3. On Confirm: write `confirmed=1` and the reason to hidden fields of the
 *      form, then re-submit it (in "confirm" mode: `confirmed=1` only — the
 *      server decides nothing without it and draws its own confirm step). The
 *      trigger stays busy (aria-disabled) until the page unloads, so a second
 *      activation does nothing.
 *   4. On Cancel: dismiss, do nothing.
 *
 * Accessibility:
 *   - A native `<dialog>` opened through the shared `dpma-modal` primitive
 *     (`openModal()` → `showModal()`): modal semantics, background inertness,
 *     ESC dismiss via the native `cancel` event, and `dpma-modal-open`.
 *   - Focus moves to the textarea on open (to Cancel in "confirm" mode, the
 *     safe choice); back to the trigger on close.
 *   - The textarea is labelled by the dialog heading (the per-trigger prompt).
 *     A required-but-empty submit sets aria-invalid, shows an error message
 *     tied to the textarea with aria-describedby, and announces it.
 *   - Forced-colors mode inherits the WP admin colour scheme (no inline
 *     colour overrides).
 *
 * @module @dpma/admin-confirm-reason-dialog
 * @package
 */

import { getConfig } from 'dpma-config';
import { openModal } from 'dpma-modal';
import { isBusy, runExclusive } from 'dpma-utils';

// i18n: dialog-chrome strings (heading default, button labels, textarea
// aria-label, fallback prompt) come from the PHP-emitted
// `dpma-confirm-reason-dialog-config` data island (Plugin::print_admin_config()),
// not from window.wp.i18n — a Script Module cannot depend on the classic
// wp-i18n script. Per-trigger prompt text still arrives via the
// data-dpma-confirm-reason attribute (see class-pending-approvals-list-table.php).
const i18n = getConfig('dpma-confirm-reason-dialog-config').i18n || {};

/**
 * Build (once) the dialog skeleton and append to <body>. Returns the
 * dialog element + its key children.
 */
function buildDialog() {
	const existing = document.getElementById('dpma-confirm-reason-dialog');
	if (existing) {
		return {
			dialog: existing,
			heading: existing.querySelector('h2'),
			textarea: existing.querySelector('textarea'),
			errorEl: existing.querySelector('[data-dpma-error]'),
			confirmBtn: existing.querySelector('[data-dpma-confirm]'),
			cancelBtn: existing.querySelector('[data-dpma-cancel]'),
		};
	}

	const dialog = document.createElement('dialog');
	dialog.id = 'dpma-confirm-reason-dialog';
	dialog.className = 'dpma-confirm-reason-dialog dpma-admin-root';
	dialog.setAttribute('aria-labelledby', 'dpma-confirm-reason-heading');

	const form = document.createElement('form');
	form.method = 'dialog';

	const heading = document.createElement('h2');
	heading.id = 'dpma-confirm-reason-heading';
	heading.className = 'dpma-confirm-reason-dialog__heading';
	// Default text — overridden when shown.
	heading.textContent = i18n.defaultPrompt || '';

	const textarea = document.createElement('textarea');
	textarea.rows = 4;
	textarea.className = 'dpma-confirm-reason-dialog__input';
	// Labelled by the heading, which carries the per-trigger prompt text
	// ("Reason for rejection (optional):").
	textarea.setAttribute('aria-labelledby', 'dpma-confirm-reason-heading');

	// Validation message for the required-reason mode. A persistent alert
	// region whose text is set on demand, so each failed attempt is announced.
	const errorEl = document.createElement('p');
	errorEl.id = 'dpma-confirm-reason-error';
	errorEl.dataset.dpmaError = '1';
	errorEl.setAttribute('role', 'alert');
	errorEl.hidden = true;
	errorEl.className = 'dpma-confirm-reason-error';

	const actions = document.createElement('div');
	actions.className = 'dpma-confirm-reason-dialog__actions';

	const cancelBtn = document.createElement('button');
	cancelBtn.type = 'button';
	cancelBtn.className = 'button';
	cancelBtn.dataset.dpmaCancel = '1';
	cancelBtn.textContent = i18n.cancelButton || '';

	const confirmBtn = document.createElement('button');
	confirmBtn.type = 'submit';
	confirmBtn.className = 'button button-primary';
	confirmBtn.dataset.dpmaConfirm = '1';
	confirmBtn.textContent = i18n.confirmButton || '';

	actions.appendChild(cancelBtn);
	actions.appendChild(confirmBtn);

	form.appendChild(heading);
	form.appendChild(textarea);
	form.appendChild(errorEl);
	form.appendChild(actions);
	dialog.appendChild(form);

	document.body.appendChild(dialog);

	return { dialog, heading, textarea, errorEl, confirmBtn, cancelBtn };
}

/**
 * Mark the reason textarea invalid and show the error message beside it.
 *
 * @param {HTMLTextAreaElement} textarea - Reason field.
 * @param {HTMLElement}         errorEl  - Alert region for the message.
 * @param {string}              message  - Translated error text.
 */
function showError(textarea, errorEl, message) {
	textarea.setAttribute('aria-invalid', 'true');
	textarea.setAttribute('aria-describedby', errorEl.id);
	// Re-set the text so a repeated failed attempt is announced again.
	errorEl.textContent = '';
	errorEl.hidden = false;
	errorEl.textContent = message;
}

/**
 * Clear the invalid state set by showError().
 *
 * @param {HTMLTextAreaElement} textarea - Reason field.
 * @param {HTMLElement}         errorEl  - Alert region for the message.
 */
function clearError(textarea, errorEl) {
	textarea.removeAttribute('aria-invalid');
	textarea.removeAttribute('aria-describedby');
	errorEl.textContent = '';
	errorEl.hidden = true;
}

/**
 * Show the dialog. Returns a Promise that resolves to either the
 * reason string (Confirm) or `null` (Cancel).
 *
 * @param {Object}      opts
 * @param {string}      opts.prompt        - Heading / prompt text.
 * @param {boolean}     [opts.required]    - When true, an empty reason blocks Confirm. Default false
 *                                         (matches the legacy `prompt()` behaviour where an empty
 *                                         string was a valid response).
 * @param {boolean}     [opts.confirmOnly] - When true, no reason is collected: the dialog is a plain
 *                                         confirmation and Confirm resolves with an empty string.
 * @param {HTMLElement} [opts.trigger]     - Element that opened the dialog; focus returns to it.
 */
function showDialog(opts) {
	const { dialog, heading, textarea, errorEl, confirmBtn, cancelBtn } =
		buildDialog();
	heading.textContent = opts.prompt || i18n.defaultPrompt || '';
	textarea.value = '';
	const confirmOnly = Boolean(opts.confirmOnly);
	const required = Boolean(opts.required) && !confirmOnly;

	// The dialog element is reused across triggers: reset every per-use state.
	textarea.hidden = confirmOnly;
	clearError(textarea, errorEl);

	return new Promise((resolve) => {
		let resolved = false;
		let handle = null;

		/* The single exit: unbind this use's listeners, then hand the dialog
		   back to dpma-modal's cleanup(), which closes it, clears
		   dpma-modal-open and returns focus to the trigger. */
		function finish(result) {
			if (resolved) {
				return;
			}
			resolved = true;
			cancelBtn.removeEventListener('click', onCancel);
			confirmBtn.removeEventListener('click', onConfirm);
			textarea.removeEventListener('input', onInput);
			if (handle) {
				handle.cleanup();
			}
			resolve(result);
		}

		function onCancel(e) {
			e.preventDefault();
			finish(null);
		}
		function onConfirm(e) {
			e.preventDefault();
			const value = confirmOnly ? '' : textarea.value;
			if (required && value.trim() === '') {
				showError(
					textarea,
					errorEl,
					i18n.reasonRequired || ''
				);
				textarea.focus();
				return;
			}
			finish(value);
		}
		function onInput() {
			clearError(textarea, errorEl);
		}

		cancelBtn.addEventListener('click', onCancel);
		confirmBtn.addEventListener('click', onConfirm);
		textarea.addEventListener('input', onInput);

		/* dpma-modal owns the dialog contract: showModal(), Escape (the
		   native `cancel`) routed to onClose, dpma-modal-open, and focus
		   back to the trigger — passed explicitly because Safari does not
		   focus a clicked button. */
		handle = openModal(dialog, {
			labelledBy: 'dpma-confirm-reason-heading',
			/* The reason textarea; in confirm-only mode the safe choice,
			   Cancel — never Confirm, so a stray or repeated Enter cannot
			   carry out an action like "Approve: goes live immediately"
			   (F-S2-02). */
			focusFirst: confirmOnly ? cancelBtn : textarea,
			onClose: () => finish(null),
			returnFocus: opts.trigger,
		});
	});
}

/**
 * Write a value into a form's hidden field, creating the field when absent.
 *
 * @param {HTMLFormElement} form  - Form to submit.
 * @param {string}          name  - Field name.
 * @param {string}          value - Field value.
 */
function setHiddenField(form, name, value) {
	let hidden = form.querySelector(`input[type="hidden"][name="${name}"]`);
	if (!hidden) {
		hidden = document.createElement('input');
		hidden.type = 'hidden';
		hidden.name = name;
		form.appendChild(hidden);
	}
	hidden.value = value;
}

/**
 * Carry out the confirmed action: submit the button's form with `confirmed=1`
 * and the reason in hidden fields.
 *
 * `requestSubmit(trigger)` rather than `submit()`: it runs constraint
 * validation, fires `submit` listeners and sends the submitter, the same as a
 * real click. It does not dispatch a click, so it cannot re-enter
 * onBodyClick().
 *
 * @param {HTMLElement} trigger     - The confirmed button.
 * @param {string}      reason      - Collected reason ('' in confirm mode).
 * @param {boolean}     confirmOnly - Whether no reason is sent.
 * @return {boolean} True when the form was submitted.
 */
function proceed(trigger, reason, confirmOnly) {
	// A link is a GET and the reason is free text: refuse rather than put it in a
	// URL. An anchor inside a form must not fall through to that form either.
	if ('A' === trigger.tagName) {
		return false;
	}

	// Write to a hidden field and submit.
	const form = trigger.form || trigger.closest('form');
	if (!form) {
		return false;
	}
	/* The server decides only a post carrying `confirmed=1` (F-S3-02): without
	   it the handler draws its own no-JS confirm step instead. This dialog is
	   that confirmation, so say so in both modes. */
	setHiddenField(form, 'confirmed', '1');
	if (!confirmOnly) {
		setHiddenField(form, 'reason', reason);
	}

	/* The submit event is dispatched synchronously inside requestSubmit(), so
	   once it returns we know whether the form really went: an invalid form
	   fires no event, and a listener may have cancelled it. */
	let submitEvent = null;
	const observe = (e) => {
		submitEvent = e;
	};
	form.addEventListener('submit', observe);
	form.requestSubmit(
		'submit' === trigger.type && trigger.form === form ? trigger : undefined
	);
	form.removeEventListener('submit', observe);

	return Boolean(submitEvent) && !submitEvent.defaultPrevented;
}

/**
 * Click-handler bound to <body> so dynamically-rendered list-table
 * rows are picked up without re-binding.
 * @param {MouseEvent} event Click event.
 */
function onBodyClick(event) {
	const trigger = event.target.closest('[data-dpma-confirm-reason]');
	if (!trigger) {
		return;
	}

	// PHP emits `data-dpma-confirm-reason="…"` (see class-pending-approvals-list-table.php).
	const promptText =
		trigger.dataset.dpmaConfirmReason || i18n.fallbackPrompt || '';
	const required = trigger.dataset.dpmaConfirmReasonRequired === '1';
	const confirmOnly = trigger.dataset.dpmaConfirmReasonMode === 'confirm';

	event.preventDefault();
	event.stopPropagation();

	/* A confirmed action is already on its way: a further activation neither
	   re-opens the dialog nor sends the request again (F-S2-04). */
	if (isBusy(trigger)) {
		return;
	}

	showDialog({ prompt: promptText, required, confirmOnly, trigger }).then(
		(reason) => {
			if (reason === null) {
				return;
			} // Cancelled.

			/* The trigger stays busy (aria-disabled, focus kept) from Confirm
			   until the page unloads. If nothing was sent it is released at
			   once; a back/forward-cache restore brings the page back without
			   an unload, so it is released then too. */
			runExclusive(
				trigger,
				() =>
					new Promise((settle) => {
						if (!proceed(trigger, reason, confirmOnly)) {
							settle(false);
							return;
						}
						const onPageShow = (e) => {
							if (e.persisted) {
								window.removeEventListener('pageshow', onPageShow);
								settle(false);
							}
						};
						window.addEventListener('pageshow', onPageShow);
					})
			);
		}
	);
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', () => {
		document.body.addEventListener('click', onBodyClick);
	});
} else {
	document.body.addEventListener('click', onBodyClick);
}
