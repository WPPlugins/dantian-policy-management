/**
 * Acknowledgement form gate state — the one owner.
 *
 * Several modules cooperate on a single acknowledgement form: the
 * acknowledgement module owns the submit gate and the comprehension quiz, the
 * capture module owns the dwell and reach tracker, and another module may
 * contribute a gate predicate.
 *
 * This module is the contract. State lives in a WeakMap keyed by the form (it
 * goes away with the element), and every participant imports the accessors
 * below, so a rename is a build-time failure instead of a silent no-op.
 *
 * Exports:
 *  - ensureAckGate(form, checkbox, submitBtn) — create the composite submit
 *    gate once; returns it. Predicates are AND-ed; the checkbox is the base one.
 *  - getAckGate(form) — the gate, or null before the acknowledgement module has
 *    initialised the form. `{ addPredicate(fn, reasonEl?), evaluate() }`.
 *    A predicate may name the element that tells the reader why it is failing
 *    (its "reason"); see ensureAckGate().
 *  - getComprehension(form) / setComprehension(form, state) — the G8 quiz
 *    state `{ active, token, questionIds, answers }`.
 *  - comprehensionBlocksSubmit(form) — the G8 submit guard: true when the quiz
 *    is active but its token or answers are not complete.
 *  - getReadtimeTracker(form) / setReadtimeTracker(form, tracker) — the
 *    dwell and reach capture tracker.
 *  - toggleDescribedBy(control, id, present) — re-export of the dpma-utils
 *    helper that adds or removes one `aria-describedby` token, preserving the
 *    others.
 *
 * @module @dpma/ack-gate
 * @package
 */

import { isBusy, toggleDescribedBy } from 'dpma-utils';

/* One shared implementation lives in dpma-utils; re-exported so existing
   importers of this module keep working. */
export { toggleDescribedBy };

/** @type {WeakMap<HTMLFormElement, Object>} */
const states = new WeakMap();

/**
 * The state record for a form, created on first use.
 *
 * @param {HTMLFormElement} form - The acknowledgement form.
 * @return {Object} State record.
 */
function stateOf(form) {
	let state = states.get(form);
	if (!state) {
		state = {
			gate: null,
			comprehension: null,
			readtime: null,
		};
		states.set(form, state);
	}
	return state;
}

/**
 * Create the composite submit gate on a form (once) and return it.
 *
 * The acknowledge button is enabled only when *every* registered predicate
 * returns true. Each independent gate — the confirmation checkbox, the
 * comprehension quiz — contributes one predicate and never needs to know about
 * the others, so another module can attach a gate without coordinating attach
 * order.
 *
 * The gate is the single source of truth for the button's disabled + ARIA
 * state. It composes with the in-flight state owned by runExclusive(): the
 * button stays `aria-disabled` while a request is running, whatever the gate
 * says, which keeps keyboard focus on the button.
 *
 * Each predicate may carry a *reason* element: `addPredicate(fn, reasonEl)`.
 * evaluate() runs every predicate and, for each reason, shows it and adds it to
 * the button's `aria-describedby` while its predicate fails, then hides it and
 * drops it from the description once the predicate passes. The button is
 * therefore described by what is blocking it NOW, not by a hint written for the
 * checkbox while the quiz or another module's predicate is what is actually in
 * the way.
 * A reason with no text is neither shown nor referenced. The one-argument form
 * contributes no description. A reason marked `data-ack-reason-keep` keeps its
 * own `hidden` state (its owner reserves the space and swaps the text, to avoid
 * a layout shift); the gate still adds and removes its description token.
 *
 * @param {HTMLFormElement}   form      - The acknowledgement form.
 * @param {HTMLInputElement}  checkbox  - Confirmation checkbox.
 * @param {HTMLButtonElement} submitBtn - Submit button to gate.
 * @return {{addPredicate: Function, evaluate: Function}} The gate.
 */
export function ensureAckGate(form, checkbox, submitBtn) {
	const state = stateOf(form);
	if (state.gate) {
		return state.gate;
	}

	function setSubmitDisabled(disabled) {
		// Write only on change: the gate is re-evaluated on every checkbox,
		// answer or predicate change, and an unchanged write is still a DOM
		// mutation.
		if (submitBtn.disabled !== disabled) {
			submitBtn.disabled = disabled;
		}
		if (disabled || isBusy(submitBtn)) {
			if ('true' !== submitBtn.getAttribute('aria-disabled')) {
				submitBtn.setAttribute('aria-disabled', 'true');
			}
		} else if (submitBtn.hasAttribute('aria-disabled')) {
			submitBtn.removeAttribute('aria-disabled');
		}
	}

	/**
	 * Show or hide one predicate's reason and join it to, or drop it from, the
	 * button's description. Token-preserving, so an inline error or an
	 * extension's own hint stays referenced.
	 *
	 * @param {HTMLElement} reasonEl - The reason element.
	 * @param {boolean}     passes   - Whether its predicate currently passes.
	 */
	function applyReason(reasonEl, passes) {
		const hasText = '' !== (reasonEl.textContent || '').trim();
		if (!reasonEl.hasAttribute('data-ack-reason-keep')) {
			const hide = passes || !hasText;
			if (reasonEl.hidden !== hide) {
				reasonEl.hidden = hide;
			}
		}
		if (reasonEl.id) {
			toggleDescribedBy(
				submitBtn,
				reasonEl.id,
				!passes && !reasonEl.hidden && hasText
			);
		}
	}

	/** @type {Map<Function, HTMLElement|null>} predicate => its reason. */
	const predicates = new Map();

	function evaluate() {
		let ok = true;
		predicates.forEach(function (reasonEl, fn) {
			const passes = !!fn();
			if (!passes) {
				ok = false;
			}
			if (reasonEl) {
				applyReason(reasonEl, passes);
			}
		});
		setSubmitDisabled(!ok);
	}

	state.gate = {
		addPredicate(fn, reasonEl) {
			predicates.set(fn, reasonEl || null);
			evaluate();
		},
		evaluate,
	};

	// Base gate: the confirmation checkbox must be checked. The server-rendered
	// static hint is its reason.
	state.gate.addPredicate(function () {
		return checkbox.checked;
	}, form.querySelector('[data-ack-static-hint]'));
	checkbox.addEventListener('change', evaluate);

	return state.gate;
}

/**
 * The composite submit gate for a form.
 *
 * @param {HTMLFormElement} form - The acknowledgement form.
 * @return {Object|null} The gate, or null until the form has been initialised.
 */
export function getAckGate(form) {
	const state = form ? states.get(form) : null;
	return state ? state.gate : null;
}

/**
 * The comprehension-quiz (G8) state for a form.
 *
 * @param {HTMLFormElement} form - The acknowledgement form.
 * @return {Object|null} `{ active, token, questionIds, answers }`, or null.
 */
export function getComprehension(form) {
	const state = form ? states.get(form) : null;
	return state ? state.comprehension : null;
}

/**
 * Replace the comprehension-quiz (G8) state for a form.
 *
 * @param {HTMLFormElement} form          - The acknowledgement form.
 * @param {Object}          comprehension - `{ active, token, questionIds, answers }`.
 * @return {Object} The state stored.
 */
export function setComprehension(form, comprehension) {
	stateOf(form).comprehension = comprehension;
	return comprehension;
}

/**
 * G8 submit guard: whether an active comprehension quiz is not yet complete.
 * True when the quiz is active but its token is missing, no questions were
 * issued, or fewer answers than questions were given — the submit must stop
 * before any UI mutation rather than be sent without a token.
 *
 * @param {HTMLFormElement} form - The acknowledgement form.
 * @return {boolean} True when the submit must be refused.
 */
export function comprehensionBlocksSubmit(form) {
	const cq = getComprehension(form);
	if (!cq || !cq.active) {
		return false;
	}
	const expected = (cq.questionIds || []).length;
	const answered = cq.answers ? Object.keys(cq.answers).length : 0;
	return !cq.token || 0 === expected || answered < expected;
}

/**
 * The read-time capture tracker for a form.
 *
 * @param {HTMLFormElement} form - The acknowledgement form.
 * @return {Object|null} The tracker, or null when capture is not installed.
 */
export function getReadtimeTracker(form) {
	const state = form ? states.get(form) : null;
	return state ? state.readtime : null;
}

/**
 * Register the read-time capture tracker for a form.
 *
 * @param {HTMLFormElement} form    - The acknowledgement form.
 * @param {Object}          tracker - The capture tracker.
 * @return {Object} The tracker stored.
 */
export function setReadtimeTracker(form, tracker) {
	stateOf(form).readtime = tracker;
	return tracker;
}
