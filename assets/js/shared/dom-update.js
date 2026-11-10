/**
 * Shared dynamic-DOM-update primitive.
 *
 * The single most common accessibility defect in this codebase was one missing
 * primitive, repeated: a handler fires, the module replaces a chunk of DOM (a
 * row, a card, a list, a control), the element that had focus is destroyed,
 * focus falls to <body>, and the outcome is never announced. A keyboard user is
 * dropped to the top of the page on every action; a screen-reader user gets
 * silence. The 2026-08-12 JS audit found this same shape 25 times across all six
 * audit scopes (a11y.focus-management ×14, a11y.live-region ×11).
 *
 * `replaceAndRestore()` owns that contract so no caller has to re-derive it.
 * Any code path that swaps out DOM a user may be focused inside must go through
 * it rather than mutating the container directly.
 *
 * @module dpma-dom-update
 * @package
 */

import { announceToScreenReader, getFocusableElements } from 'dpma-utils';

/**
 * Describe the currently focused element well enough to find it again after
 * the container's contents have been replaced.
 *
 * Resolution is attempted most-stable-first. `index` is the deliberate
 * last resort: it is correct for a re-render that preserves control order
 * (the common case — a row redrawn with new values) and merely imprecise
 * otherwise, which still beats dropping focus to <body>.
 *
 * @param {HTMLElement} container - The container about to be mutated.
 * @return {Object|null} An opaque descriptor, or null if focus was elsewhere.
 */
function captureFocus(container) {
	const doc = container.ownerDocument || document;
	const active = doc.activeElement;

	if (!active || !(active instanceof HTMLElement)) {
		return null;
	}
	if (active === container || !container.contains(active)) {
		return null;
	}

	const focusable = getFocusableElements(container);

	return {
		id: active.id || null,
		name: active.getAttribute('name'),
		tag: active.tagName,
		index: focusable.indexOf(active),
		/* Preserve caret/selection for text entry, so restoring focus mid-typing
		   does not silently move the cursor to position 0. */
		selectionStart:
			typeof active.selectionStart === 'number'
				? active.selectionStart
				: null,
		selectionEnd:
			typeof active.selectionEnd === 'number'
				? active.selectionEnd
				: null,
	};
}

/**
 * Focus the first candidate that actually takes focus.
 *
 * A candidate only counts if `focus()` took: a disabled or hidden element
 * silently ignores it, and focus would stay on `<body>`, which is the defect
 * this primitive exists to prevent. The container is the last resort, so the
 * user lands at the thing that changed rather than at the top of the document;
 * it needs tabindex="-1" to be a programmatic-focus target.
 *
 * @param {Array<HTMLElement|null>} candidates - Elements in preference order.
 * @param {HTMLElement}             container  - The container (the last resort).
 * @return {HTMLElement|null} The element that now holds focus, or null.
 */
export function focusFirstThatTakes(candidates, container) {
	for (const candidate of candidates) {
		if (!candidate || !candidate.isConnected) {
			continue;
		}
		if (
			candidate === container &&
			!container.hasAttribute('tabindex')
		) {
			container.setAttribute('tabindex', '-1');
		}
		candidate.focus();
		if ((candidate.ownerDocument || document).activeElement === candidate) {
			return candidate;
		}
	}
	return null;
}

/**
 * Re-focus the element described by a capture, inside the rebuilt container.
 *
 * @param {HTMLElement}      container - The container, after mutation.
 * @param {Object|null}      capture   - Descriptor from captureFocus().
 * @param {HTMLElement|null} [leading] - An explicitly requested target, tried
 *                                     first. With one, focus is placed even
 *                                     when nothing inside the container held
 *                                     it before the update.
 * @return {boolean} True if focus was placed somewhere deliberate.
 */
function restoreFocus(container, capture, leading = null) {
	if (!capture && !leading) {
		return false;
	}

	let target = null;

	if (capture) {
		if (capture.id) {
			target = container.querySelector(`#${CSS.escape(capture.id)}`);
		}
		if (!target && capture.name) {
			target = container.querySelector(
				`${capture.tag}[name="${CSS.escape(capture.name)}"]`
			);
		}
		if (!target && capture.index >= 0) {
			target = getFocusableElements(container)[capture.index] || null;
		}
	}

	/* Candidates in preference order; the first that takes focus wins. */
	target = focusFirstThatTakes([leading, target, container], container);

	if (!target) {
		return false;
	}

	if (
		capture &&
		target !== leading &&
		capture.selectionStart !== null &&
		typeof target.setSelectionRange === 'function'
	) {
		try {
			target.setSelectionRange(
				capture.selectionStart,
				capture.selectionEnd
			);
		} catch (err) {
			/* setSelectionRange throws on input types that do not support
			   selection (email, number). Focus is already restored; the caret
			   position is a nicety, not a requirement. */
		}
	}

	return true;
}

/**
 * Whether focus currently belongs to a container: held inside it or by it, or
 * lost (nothing focused, or `<body>`).
 *
 * @param {HTMLElement} container - The container.
 * @return {boolean} True when moving focus within the container would not take it from the user.
 */
function focusBelongsTo(container) {
	const doc = container.ownerDocument || document;
	const active = doc.activeElement;
	return !active || active === doc.body || container.contains(active);
}

/**
 * Replace a container's contents without destroying focus or staying silent.
 *
 * The mutation itself is supplied by the caller, deliberately: this primitive
 * never assigns `innerHTML`, so adopting it can never introduce an XSS sink.
 * Pass either a Node/DocumentFragment to swap in, or a function that performs
 * whatever mutation is needed.
 *
 * @param {HTMLElement}                    container                 - Element whose contents change.
 * @param {Node|DocumentFragment|Function} update                    - New content, or a mutator function.
 * @param {Object}                         [options]                 - Options.
 * @param {string}                         [options.announce]        - Message announced after the update.
 * @param {string}                         [options.politeness]      - 'polite' (default) or 'assertive'.
 * @param {HTMLElement|Function}           [options.focusTarget]     - Element to focus afterwards, or a
 *                                                                   function returning one (resolved after the
 *                                                                   mutation, so it may be newly-created markup).
 *                                                                   Overrides restoration of the prior focus; if it
 *                                                                   will not take focus, focus falls back to the prior
 *                                                                   element, then the container.
 * @param {string}                         [options.focusTargetWhen] - When `focusTarget` applies:
 *                                                                   'always' (default) — whatever held focus;
 *                                                                   'retained' — only when focus was inside the
 *                                                                   container or nowhere (`<body>`) at the time of
 *                                                                   the update. Use 'retained' for an update that
 *                                                                   completes asynchronously, so a user who has moved
 *                                                                   on is not pulled back (R-03).
 * @return {*} Whatever `update` returned, when it is a function.
 */
export function replaceAndRestore(container, update, options = {}) {
	if (!container) {
		return undefined;
	}

	const capture = captureFocus(container);
	/* Read before the mutation: whether focus belonged here (inside the
	   container, on it, or lost to <body>) when the update was applied. */
	const focusWasHere = focusBelongsTo(container);
	let result;

	if (typeof update === 'function') {
		result = update(container);
	} else if (update instanceof Node) {
		container.replaceChildren(update);
	}

	/* Resolved AFTER the mutation, and callable, because the element a caller
	   wants focused is usually one the mutation just created (the regenerated
	   Edit button, the first field of a freshly-rendered edit row) and so
	   cannot be passed in beforehand. */
	const honourTarget =
		options.focusTargetWhen !== 'retained' || focusWasHere;
	let explicit = null;
	if (honourTarget) {
		explicit =
			typeof options.focusTarget === 'function'
				? options.focusTarget(container)
				: options.focusTarget;
	}

	/* An explicit target goes through the same verified chain as a restored
	   one: if it will not take focus (disabled, hidden, detached) focus falls
	   back to the previously focused element, then the container, rather than
	   being left on <body>. */
	restoreFocus(container, capture, explicit || null);

	if (options.announce) {
		announceToScreenReader(
			options.announce,
			options.politeness === 'assertive' ? 'assertive' : 'polite'
		);
	}

	return result;
}

/**
 * Announce the outcome of an action that did not replace any DOM.
 *
 * A thin, intention-revealing alias so call sites that only need the
 * announcement half of the contract do not reach past this module into
 * `dpma-utils` and re-introduce two ways of doing one thing.
 *
 * @param {string} message               - Message to announce.
 * @param {string} [politeness='polite'] - 'polite' or 'assertive'.
 */
export function announceOutcome(message, politeness = 'polite') {
	announceToScreenReader(
		message,
		politeness === 'assertive' ? 'assertive' : 'polite'
	);
}
