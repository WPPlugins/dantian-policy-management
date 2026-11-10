/**
 * Shared modal utilities.
 *
 * Provides accessible modal open/close/focus-trap functionality, and is the
 * single implementation of the dialog contract for both variants: ARIA state,
 * focus trapping, background inertness, and focus restoration on dismissal.
 *
 * Callers must not re-implement any part of this contract locally. Three Free
 * callers and two extension dialog primitives previously did, and they drifted apart
 * (audit 2026-08-12, JS-C-02 / JS-C-03 / JS-C-04 / JS-C-05 / JS-D-04 / JS-D-11).
 *
 * @module dpma-modal
 * @package
 */

import { getFocusableElements } from 'dpma-utils';

/**
 * Roles that make an element a dialog in its own right.
 *
 * @type {string}
 */
const DIALOG_ROLE_SELECTOR = '[role="dialog"], [role="alertdialog"]';

/**
 * Cleanup handles of the modals currently open, keyed by modal element, so
 * opening an already-open modal returns its existing handle.
 *
 * @type {WeakMap<HTMLElement, Function>}
 */
const openHandles = new WeakMap();

/**
 * The dialog layers currently open, oldest first. A layer is pushed by
 * `openModal()` (through `trapFocus()`, or directly for a native `<dialog>`)
 * and removed by its own cleanup.
 *
 * Only the top layer acts on document-level keys. Without a stack every open
 * modal's Tab trap and Escape handler acted globally, so a modal opened from
 * inside another one fought the lower trap and one Escape closed both; and the
 * lower modal's cleanup-or-not decided `dpma-modal-open` for both
 * (refactor js 2026-10-26, F-S9-01).
 *
 * @type {Array<{el: HTMLElement, inerted: HTMLElement[]}>}
 */
const layers = [];

/**
 * Push a layer onto the stack.
 *
 * @param {HTMLElement} el - The modal element.
 * @return {Object} The layer entry.
 */
function pushLayer(el) {
	const entry = { el, inerted: [] };
	layers.push(entry);
	return entry;
}

/**
 * Remove a layer from the stack, wherever it sits.
 *
 * @param {Object} entry - Entry from pushLayer().
 */
function popLayer(entry) {
	const index = layers.indexOf(entry);
	if (index !== -1) {
		layers.splice(index, 1);
	}
}

/**
 * Whether an open `showModal()` dialog the primitive does not manage sits
 * above a modal (a dialog that contains the modal is below it, not above).
 *
 * `:modal` is Baseline 2022 (Chrome 105, Firefox 103, Safari 15.6); an engine
 * without it throws on the selector, and then only the stack decides.
 *
 * @param {HTMLElement} el - The modal element.
 * @return {boolean} True when a foreign modal dialog is open over it.
 */
function foreignModalDialogAbove(el) {
	const doc = el.ownerDocument || document;
	let open;
	try {
		open = doc.querySelectorAll('dialog:modal');
	} catch (err) {
		return false;
	}
	return Array.from(open).some(
		(dlg) =>
			!dlg.contains(el) && !layers.some((layer) => layer.el === dlg)
	);
}

/**
 * Whether a modal is the active (top-most) layer, so its document-level Tab
 * trap and Escape handling may act.
 *
 * @param {HTMLElement} el - The modal element.
 * @return {boolean} True for the top layer with no foreign modal dialog above it.
 */
function isActiveLayer(el) {
	const top = layers[layers.length - 1];
	return Boolean(top) && top.el === el && !foreignModalDialogAbove(el);
}

/**
 * Remove `dpma-modal-open` once no modal opened by `openModal()` is left.
 *
 * @param {Document} doc - The owning document.
 */
function releaseBodyClass(doc) {
	if (layers.length === 0) {
		doc.body.classList.remove('dpma-modal-open');
	}
}

/**
 * Mark everything outside the modal inert, so `aria-modal="true"` is true.
 *
 * `aria-modal` is a promise to assistive tech that the background is
 * unreachable; without this the promise is a lie — background controls stay
 * operable by mouse and present in the accessibility tree. Walks from the
 * modal up to <body> and inerts each ancestor's other children.
 *
 * Only elements this function actually changed are recorded, so releasing
 * never clears an `inert` some other component set.
 *
 * A modal opened over another one may itself sit in the background the lower
 * modal inerted (two body-level modals in the markup). Its own ancestor chain
 * is then made interactive again for as long as it is open, and handed back
 * on release only to a lower layer that is still open and still owns it.
 *
 * @param {HTMLElement} modal - The modal element.
 * @param {Object}      layer - The modal's stack entry; records what was inerted.
 * @return {Function} Release function restoring the previous state.
 */
function inertBackground(modal, layer) {
	const doc = modal.ownerDocument || document;
	const changed = layer.inerted;
	const revived = [];

	for (
		let el = modal;
		el && el !== doc.body;
		el = el.parentElement
	) {
		if (
			el.inert &&
			layers.some((other) => other !== layer && other.inerted.includes(el))
		) {
			el.inert = false;
			revived.push(el);
		}
	}

	let node = modal;
	while (node && node.parentElement && node !== doc.body) {
		for (const sibling of Array.from(node.parentElement.children)) {
			if (sibling === node || sibling.inert) {
				continue;
			}
			/* Never inert live regions or the toast stack — a status message
			   announced while the dialog is open must still reach the screen
			   reader, and a toast raised meanwhile must stay dismissable. Both
			   carry `data-dpma-live-region`. */
			if (sibling.hasAttribute('data-dpma-live-region')) {
				continue;
			}
			sibling.inert = true;
			changed.push(sibling);
		}
		node = node.parentElement;
	}

	return function release() {
		for (const el of changed) {
			el.inert = false;
		}
		changed.length = 0;
		for (const el of revived) {
			if (
				layers.some(
					(other) => other !== layer && other.inerted.includes(el)
				)
			) {
				el.inert = true;
			}
		}
		revived.length = 0;
	};
}

/**
 * Resolve the element that carries a modal's dialog semantics: the wrapper
 * itself when it declares a dialog role, else a descendant that does, else
 * the wrapper (to which `openModal()` then stamps the role).
 *
 * @param {HTMLElement} modal - The modal wrapper.
 * @return {HTMLElement} The dialog element.
 */
function findDialog(modal) {
	return modal.matches(DIALOG_ROLE_SELECTOR)
		? modal
		: modal.querySelector(DIALOG_ROLE_SELECTOR) || modal;
}

/**
 * Focus a dialog element itself, making it a programmatic-focus target if it
 * is not one already (WAI-ARIA APG: a dialog with nothing focusable takes
 * focus on the dialog).
 *
 * @param {HTMLElement} el - The dialog element.
 */
function focusContainer(el) {
	if (!el.hasAttribute('tabindex')) {
		el.setAttribute('tabindex', '-1');
	}
	el.focus();
}

/**
 * Set up focus trapping within a modal element.
 *
 * The `keydown` listener binds to the owning **document**, not the modal. A
 * modal-scoped listener only fires while focus is already inside the modal, so
 * a single click on background content silently ended the trap and subsequent
 * Tab presses walked the page behind the dialog (audit 2026-08-12, JS-C-03).
 * Binding on the document lets the trap also *recover* focus that has escaped.
 *
 * Only the top-most layer's trap acts: while a modal (or a `showModal()`
 * dialog the primitive does not manage) is open above this one, the trap
 * stands down, and it is live again once that layer closes (F-S9-01).
 *
 * @param {HTMLElement} modal - The modal element to trap focus within.
 * @return {Function} Cleanup function to remove the trap.
 */
function trapFocus(modal) {
	const ownerDoc = modal.ownerDocument || document;
	const layer = pushLayer(modal);

	function handleKeydown(e) {
		if (e.key !== 'Tab' || !isActiveLayer(modal)) {
			return;
		}

		const focusable = getFocusableElements(modal);
		if (focusable.length === 0) {
			/* Nothing to tab to: keep focus on the dialog itself rather than
			   letting it walk off into the (inert) page. */
			e.preventDefault();
			focusContainer(findDialog(modal));
			return;
		}

		const first = focusable[0];
		const last = focusable[focusable.length - 1];
		const active = ownerDoc.activeElement;

		/* Focus has escaped the dialog (background click, programmatic move).
		   Pull it back rather than letting Tab continue through the page. */
		if (!modal.contains(active)) {
			e.preventDefault();
			(e.shiftKey ? last : first).focus();
			return;
		}

		if (e.shiftKey) {
			if (active === first) {
				e.preventDefault();
				last.focus();
			}
		} else if (active === last) {
			e.preventDefault();
			first.focus();
		}
	}

	ownerDoc.addEventListener('keydown', handleKeydown);

	return function cleanup() {
		ownerDoc.removeEventListener('keydown', handleKeydown);
		popLayer(layer);
	};
}

/**
 * Whether an element is a native `<dialog>`, tested against its own realm's
 * constructor so an element from another frame is still recognised.
 *
 * @param {HTMLElement} el - Candidate element.
 * @return {boolean} True for an HTMLDialogElement.
 */
function isNativeDialog(el) {
	const view = (el.ownerDocument && el.ownerDocument.defaultView) || window;
	return (
		typeof view.HTMLDialogElement === 'function' &&
		el instanceof view.HTMLDialogElement
	);
}

/**
 * The native-`<dialog>` branch of `openModal()`.
 *
 * `showModal()` already gives the dialog modal semantics, makes the rest of
 * the document inert and keeps focus inside, so the role/`aria-modal` stamp,
 * `inertBackground()` and `trapFocus()` are not applied — layering them on
 * top would duplicate (and fight) the browser's own top-layer handling.
 *
 * Escape arrives as the dialog's `cancel` event, not through the document
 * keydown handler. The primitive prevents the browser's own close and hands
 * the request to `options.onClose`, so dismissal stays a caller decision and
 * every exit runs through `cleanup()`. A close the primitive did not make
 * (`form[method=dialog]`, a script calling `close()`, a browser that refuses
 * a repeated `cancel` prevention) is reported to `onClose` the same way and
 * then cleaned up, so the bookkeeping never outlives the open dialog.
 *
 * @param {HTMLDialogElement} dialog            - The dialog element.
 * @param {Object}            options           - `openModal()` options.
 * @param {HTMLElement|null}  previouslyFocused - Focus target for the exit.
 * @return {{ cleanup: Function }} Object with cleanup function.
 */
function openNativeDialog(dialog, options, previouslyFocused) {
	const ownerDoc = dialog.ownerDocument || document;

	if (options.labelledBy) {
		dialog.setAttribute('aria-labelledby', options.labelledBy);
	}

	ownerDoc.body.classList.add('dpma-modal-open');
	const layer = pushLayer(dialog);

	/* A dialog left open non-modally by show() cannot be promoted in place —
	   showModal() throws InvalidStateError on an open dialog. */
	if (dialog.open) {
		dialog.close();
	}
	dialog.showModal();

	/* showModal() runs the dialog focusing steps (autofocus, else the first
	   focusable descendant); an explicit target overrides them. */
	if (options.focusFirst) {
		options.focusFirst.focus();
	}

	let closed = false;

	function handleCancel(e) {
		e.preventDefault();
		/* A layer opened above this dialog (a div-modal inside it) owns the
		   Escape that raised this close request. */
		if (!isActiveLayer(dialog)) {
			return;
		}
		if (options.onClose) {
			options.onClose();
		}
	}

	function handleNativeClose() {
		/* `close` is dispatched from a queued task: one still pending from the
		   pre-open close() above reaches this listener while the dialog is
		   open again, and must not tear the new open down. */
		if (closed || dialog.open) {
			return;
		}
		if (options.onClose) {
			options.onClose();
		}
		cleanup();
	}

	function cleanup() {
		if (closed) {
			return;
		}
		closed = true;

		dialog.removeEventListener('cancel', handleCancel);
		dialog.removeEventListener('close', handleNativeClose);
		popLayer(layer);
		releaseBodyClass(ownerDoc);

		if (dialog.open) {
			dialog.close();
		}
		if (openHandles.get(dialog) === cleanup) {
			openHandles.delete(dialog);
		}

		if (previouslyFocused && previouslyFocused.isConnected) {
			previouslyFocused.focus();
		}
	}

	dialog.addEventListener('cancel', handleCancel);
	dialog.addEventListener('close', handleNativeClose);

	openHandles.set(dialog, cleanup);

	return { cleanup };
}

/**
 * Open a modal with proper ARIA attributes and focus management.
 *
 * The returned `cleanup()` is the **single** lifecycle exit: it releases the
 * trap and the background inertness, hides the modal, and restores focus to
 * whatever held it when the modal opened. Callers must not re-implement any of
 * these steps.
 *
 * Opening is idempotent per element: calling `openModal()` on a modal that is
 * already open returns that open's existing handle (the same `cleanup`) and
 * does nothing else — no re-focus, no second background-inert pass, no second
 * Tab trap or Escape listener. The new `options` are ignored; the first open's
 * `onClose`, `returnFocus` and label stay in force. A second open used to bind
 * a second trap and overwrite the first handle, and because the second
 * `inertBackground()` pass skips already-inert siblings its release list was
 * empty — so closing left the whole page inert (refactor js 2026-10-18, F-S1-01).
 *
 * A native `<dialog>` is opened with `showModal()` and closed with `close()`
 * (see `openNativeDialog()`); the browser then supplies the modal semantics,
 * the background inertness and the focus containment, and the primitive keeps
 * ownership of dismissal, `dpma-modal-open` and focus return.
 *
 * Modals stack. A modal opened while another is open becomes the top layer:
 * only it traps Tab and takes Escape, the lower one's handlers stand down until
 * it closes, and `dpma-modal-open` stays on `<body>` until the last modal
 * opened through this function has closed (F-S9-01).
 *
 * @param {HTMLElement} modal                 - The modal element.
 * @param {Object}      [options]             - Options.
 * @param {string}      [options.labelledBy]  - ID of the element that labels the modal.
 * @param {HTMLElement} [options.focusFirst]  - Element to focus first (defaults to first focusable).
 * @param {Function}    [options.onClose]     - Callback invoked when ESC is pressed (for a
 *                                            native `<dialog>`: on its `cancel` event).
 * @param {HTMLElement} [options.returnFocus] - Element to focus on close. Defaults to
 *                                            whatever was focused when the modal opened.
 * @return {{ cleanup: Function }} Object with cleanup function.
 */
export function openModal(modal, options = {}) {
	const existing = openHandles.get(modal);
	if (existing) {
		return { cleanup: existing };
	}

	const ownerDoc = modal.ownerDocument || document;

	/* Captured at open time so the natural `openModal()` → `cleanup()` pairing
	   restores focus without the caller having to remember the trigger
	   (WCAG 2.4.3 Focus Order — audit 2026-08-12, JS-C-04). */
	const previouslyFocused =
		options.returnFocus ||
		(ownerDoc.activeElement instanceof HTMLElement
			? ownerDoc.activeElement
			: null);

	if (isNativeDialog(modal)) {
		return openNativeDialog(modal, options, previouslyFocused);
	}

	modal.removeAttribute('hidden');

	/* Respect a dialog the markup already declares, on the wrapper OR on a
	   child (the common `wrapper > .inner[role=dialog]` shape). Stamping
	   `role="dialog"` on the wrapper in that case produced a second, unnamed
	   dialog around the real one (audit 2026-08-12 JS-D-04; still open on the
	   2026-10-06 reconciliation because only the wrapper was inspected).
	   `dialog` is the element that carries the dialog semantics from here on:
	   `aria-modal`, the label and the no-focusable-child fallback focus. */
	const dialog = findDialog(modal);
	if (dialog === modal && !modal.hasAttribute('role')) {
		modal.setAttribute('role', 'dialog');
	}
	dialog.setAttribute('aria-modal', 'true');
	modal.removeAttribute('aria-hidden');

	if (options.labelledBy) {
		dialog.setAttribute('aria-labelledby', options.labelledBy);
	}

	ownerDoc.body.classList.add('dpma-modal-open');

	/* The one focus trap pushes this modal's layer; `openModal()` takes it
	   (the top entry the call just pushed) so the layer counts toward
	   `dpma-modal-open` and records what the background pass inerts. */
	const removeTrap = trapFocus(modal);
	const layer = layers[layers.length - 1];
	const releaseInert = inertBackground(modal, layer);

	// Focus first focusable element.
	if (options.focusFirst) {
		options.focusFirst.focus();
	} else {
		const focusable = getFocusableElements(modal);
		if (focusable.length > 0) {
			focusable[0].focus();
		} else {
			/* Nothing focusable yet (content-only or loading state). Without
			   this, focus stays on the trigger, which is now inert. */
			focusContainer(dialog);
		}
	}

	/* ESC key handler, acting only while this modal is the top layer (a
	   modal opened above it takes its own Escape — F-S9-01). An Escape an
	   inner widget already handled (`preventDefault()` — a combobox closing
	   its list, an inline prompt cancelling itself) belongs to that widget,
	   and an Escape during IME composition cancels the composition; neither
	   closes the dialog (F-S8-12). */
	function handleEsc(e) {
		if (
			'Escape' !== e.key ||
			e.defaultPrevented ||
			e.isComposing ||
			!isActiveLayer(modal)
		) {
			return;
		}
		if (options.onClose) {
			options.onClose();
		}
	}

	ownerDoc.addEventListener('keydown', handleEsc);

	let closed = false;

	function cleanup() {
		if (closed) {
			return;
		}
		closed = true;

		/* The trap's cleanup also pops this modal's layer. */
		removeTrap();
		releaseInert();
		ownerDoc.removeEventListener('keydown', handleEsc);
		releaseBodyClass(ownerDoc);

		modal.setAttribute('hidden', '');
		modal.removeAttribute('aria-modal');
		dialog.removeAttribute('aria-modal');
		if (openHandles.get(modal) === cleanup) {
			openHandles.delete(modal);
		}

		/* Restore focus last, after the modal is hidden — focusing an element
		   while a still-visible dialog holds `aria-modal` confuses AT. */
		if (previouslyFocused && previouslyFocused.isConnected) {
			previouslyFocused.focus();
		}
	}

	openHandles.set(modal, cleanup);

	return { cleanup };
}
