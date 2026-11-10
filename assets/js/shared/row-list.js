/**
 * Shared row-identity and confirm-then-mutate primitives for admin row lists.
 *
 * Row identity — repeaters whose rows submit as `option[<index>][field]`:
 *
 *   - `createIndexAllocator()` hands out indices that are NEVER reused: seeded
 *     above the highest index already rendered, then monotonic. A count of the
 *     current rows is not monotonic — after a removal the next added row reused
 *     a saved row's index and, because PHP keeps the later of two duplicate form
 *     keys, overwrote that saved row on submit (JS26-F2-03, JS26-F3-04).
 *   - `fillIndexPlaceholder()` stamps a fresh index into a cloned template row.
 *   - `reindexRows()` renumbers positional rows in DOM order from their
 *     `data-name-template`, for lists the server reads by position.
 *
 * Admin screens in this plugin repeatedly hand-rolled the same small flow: an
 * author activates a destructive control on one row, an inline "Are you sure?"
 * prompt replaces or follows it, and confirming fires a request that removes
 * the row. Every copy re-derived (and several got wrong) the same contract:
 *
 *   - one prompt per trigger, never a stack of them;
 *   - a prompt that is a named group, so focus entering it reads the question;
 *   - focus placed on a control inside the prompt, and returned to a deliberate
 *     target when it closes, never dropped to <body>;
 *   - Escape cancels;
 *   - while the confirmed request is in flight, a second activation is IGNORED.
 *     A double click or a repeated Enter used to send the destructive request
 *     twice, and a positional delete then removed the neighbouring row too
 *     (audit 2026-10-06, JS26-F2-02).
 *
 * `inlineConfirm()` owns that contract and `runExclusive()` is the in-flight
 * guard it is built on. The guard itself (`runExclusive()`, `isBusy()`) is
 * implemented in `dpma-utils`. Row IDENTITY (which row a request means) is the caller's half: send
 * a key the server can check, not only a position.
 *
 * @module dpma-row-list
 * @package
 */

import {
	replaceAndRestore,
	announceOutcome,
	focusFirstThatTakes,
} from 'dpma-dom-update';
import { runExclusive, isBusy } from 'dpma-utils';

/**
 * Placeholder a row template carries where its index belongs.
 *
 * @type {string}
 */
const INDEX_PLACEHOLDER = '__INDEX__';

/**
 * Matches the row index in a repeater field name: `option[3][slug]` → 3.
 *
 * @type {RegExp}
 */
const ROW_INDEX_IN_NAME = /\[(\d+)\]\[[^\]]+\]$/;

/**
 * Create an index allocator that never hands out an index twice.
 *
 * Seeded one above the highest index found in the `name` of `fields` (the
 * already-rendered rows), then strictly increasing — so an index freed by a
 * removal is never reused for a new row in the same page view.
 *
 * @param {Iterable<HTMLElement>} fields    - Named fields of the rendered rows.
 * @param {RegExp}                [pattern] - Captures the row index (group 1) in a name.
 * @return {Function} Returns the next free index on each call.
 */
export function createIndexAllocator(fields, pattern = ROW_INDEX_IN_NAME) {
	let next = 0;
	Array.from(fields || []).forEach((field) => {
		const match = pattern.exec(field.getAttribute('name') || '');
		if (match) {
			next = Math.max(next, parseInt(match[1], 10) + 1);
		}
	});
	return () => {
		const index = next;
		next += 1;
		return index;
	};
}

/**
 * Replace the index placeholder in a cloned row's attributes.
 *
 * @param {Element|DocumentFragment} root                 - Cloned row or template fragment.
 * @param {number}                   index                - Index to stamp.
 * @param {Object}                   [options]            - Options.
 * @param {string[]}                 [options.attributes] - Attributes to rewrite.
 */
export function fillIndexPlaceholder(
	root,
	index,
	{ attributes = ['name', 'id', 'for'] } = {}
) {
	attributes.forEach((attr) => {
		root.querySelectorAll(`[${attr}*="${INDEX_PLACEHOLDER}"]`).forEach((el) => {
			el.setAttribute(
				attr,
				el.getAttribute(attr).split(INDEX_PLACEHOLDER).join(String(index))
			);
		});
	});
}

/**
 * Renumber positional rows in DOM order.
 *
 * For each row, `prepare(row, index)` runs first (to renumber nested lists or
 * labels, or adjust a field's template), then every descendant carrying the
 * template attribute gets `name` = template with the placeholder replaced by
 * the row's position. Every row — saved or added — must carry the placeholder
 * in its template; a row that bakes in a literal index is never renumbered.
 *
 * @param {Iterable<HTMLElement>} rows                        - Rows in DOM order.
 * @param {Object}                [options]                   - Options.
 * @param {string}                [options.templateAttribute] - Attribute holding the name template.
 * @param {Function}              [options.prepare]           - Called with (row, index) before the names are rewritten.
 */
export function reindexRows(
	rows,
	{ templateAttribute = 'data-name-template', prepare } = {}
) {
	Array.from(rows || []).forEach((row, index) => {
		if ('function' === typeof prepare) {
			prepare(row, index);
		}
		row.querySelectorAll(`[${templateAttribute}]`).forEach((el) => {
			el.setAttribute(
				'name',
				el
					.getAttribute(templateAttribute)
					.split(INDEX_PLACEHOLDER)
					.join(String(index))
			);
		});
	});
}

/**
 * Open prompt per host element — the single-instance guard.
 *
 * @type {WeakMap<HTMLElement, Object>}
 */
const openPrompts = new WeakMap();

/**
 * Monotonic counter for unique prompt-label ids.
 *
 * @type {number}
 */
let promptSeq = 0;

/**
 * Build a button.
 *
 * @param {string} label     - Visible label.
 * @param {string} className - Class list.
 * @return {HTMLButtonElement} Button.
 */
function makeButton(label, className) {
	const btn = document.createElement('button');
	btn.type = 'button';
	btn.className = className;
	btn.textContent = label;
	return btn;
}

/**
 * Show an inline confirmation prompt for a row action.
 *
 * Two placements:
 *   - `after`   (default) — the prompt is inserted right after `host`, which
 *               is the trigger itself; cancelling returns focus to it.
 *   - `replace` — the prompt replaces `host`'s children (e.g. a row's actions
 *               cell); cancelling puts the original nodes back (same nodes, so
 *               listeners survive) and focuses `returnFocus()`.
 *
 * An optional `field` adds one labelled text input inside the group (a reason
 * that travels with the action, say). Its trimmed value is read from
 * `handle.fieldValue()`, and Enter in it confirms — the same activation as the
 * confirm button, so the in-flight guard covers it too. `multiline` makes it a
 * <textarea> (Enter is then a new line, not a confirm). `required` refuses an
 * empty value BEFORE anything runs: the field is marked `aria-invalid`, the
 * `requiredMessage` is shown and linked through `aria-describedby` (so it can
 * be re-read, not only heard once), and focus moves to the field.
 *
 * Confirming runs `onConfirm(handle)` under runExclusive(), so the prompt's two
 * buttons cannot start it twice. Resolve `false` or reject to report failure —
 * the prompt stays open with its buttons re-enabled, so the author can retry or
 * cancel. On success the caller decides what happens next (usually removing the
 * row through `removeRow()`, or calling `handle.close()`).
 *
 * @param {Object}      options                         - Options.
 * @param {HTMLElement} options.host                    - Trigger (`after`) or container (`replace`).
 * @param {string}      [options.placement]             - 'after' (default) or 'replace'.
 * @param {string}      options.message                 - The question; names the prompt group.
 * @param {string}      options.confirmLabel            - Confirm button label.
 * @param {string}      options.cancelLabel             - Cancel button label.
 * @param {string}      [options.className]             - Extra class on the prompt.
 * @param {string}      [options.confirmClass]          - Confirm button classes.
 * @param {string}      [options.cancelClass]           - Cancel button classes.
 * @param {string}      [options.initialFocus]          - 'cancel' (default — the safe choice), 'confirm',
 *                                                      or 'field' (the field, when there is one).
 * @param {Function}    options.onConfirm               - Called with the handle; may return a promise.
 * @param {Function}    [options.onCancel]              - Called after the prompt closes on cancel.
 * @param {Function}    [options.returnFocus]           - Returns the element to focus on cancel.
 * @param {string}      [options.cancelAnnounce]        - Announced when the prompt is cancelled.
 * @param {Object}      [options.field]                 - Optional text field inside the prompt.
 * @param {string}      options.field.label             - Visible label of the field.
 * @param {string}      [options.field.placeholder]     - Placeholder hint.
 * @param {string}      [options.field.name]            - `name` attribute.
 * @param {string}      [options.field.className]       - Extra class on the input.
 * @param {boolean}     [options.field.multiline]       - Render a <textarea> instead of a text input.
 * @param {boolean}     [options.field.required]        - Refuse to confirm while the field is empty.
 * @param {string}      [options.field.requiredMessage] - Error shown when a required field is empty.
 * @return {Object|null} Handle `{ prompt, confirmButton, cancelButton, field,
 *                       fieldValue, focusDefault, close }`, or null when a
 *                       prompt is already open for `host`. `close(false)`
 *                       closes without moving focus (for a caller withdrawing
 *                       a prompt while focus is elsewhere).
 */
export function inlineConfirm(options) {
	const {
		host,
		placement = 'after',
		message,
		confirmLabel,
		cancelLabel,
		className = '',
		confirmClass = 'button button-small button-primary',
		cancelClass = 'button button-small',
		initialFocus = 'cancel',
		onConfirm,
		onCancel,
		returnFocus,
		cancelAnnounce = '',
		field = null,
	} = options || {};

	const replace = 'replace' === placement;

	if (!host || (!replace && !host.parentNode)) {
		return null;
	}

	const existing = openPrompts.get(host);
	if (existing && existing.prompt.isConnected) {
		// Single instance: re-activating the trigger goes back to the open
		// prompt instead of stacking a second one.
		existing.focusDefault();
		return null;
	}

	promptSeq += 1;

	const multiline = Boolean(field && field.multiline);

	const prompt = document.createElement('span');
	prompt.className = [
		'dpma-inline-confirm',
		multiline ? 'dpma-inline-confirm--stacked' : '',
		className,
	]
		.filter(Boolean)
		.join(' ');
	prompt.setAttribute('role', 'group');

	const label = document.createElement('span');
	label.className = 'dpma-inline-confirm__message';
	label.id = `dpma-inline-confirm-${promptSeq}`;
	label.textContent = String(message || '');
	prompt.setAttribute('aria-labelledby', label.id);

	const confirmButton = makeButton(confirmLabel, confirmClass);
	const cancelButton = makeButton(cancelLabel, cancelClass);

	prompt.append(label, document.createTextNode(' '));

	/* The field gets a real <label for>: a placeholder is not a label, and it
	   vanishes as soon as the author types. */
	let input = null;
	let fieldError = null;
	if (field) {
		if (multiline) {
			input = document.createElement('textarea');
			input.rows = 2;
		} else {
			input = document.createElement('input');
			input.type = 'text';
		}
		input.id = `${label.id}-field`;
		input.className = ['dpma-inline-confirm__field', field.className]
			.filter(Boolean)
			.join(' ');
		if (field.name) {
			input.name = field.name;
		}
		if (field.placeholder) {
			input.placeholder = field.placeholder;
		}

		const fieldLabel = document.createElement('label');
		fieldLabel.className = 'dpma-inline-confirm__field-label';
		fieldLabel.htmlFor = input.id;
		fieldLabel.textContent = String(field.label || '');

		if (!multiline) {
			input.addEventListener('keydown', (event) => {
				/* The Enter that commits an IME composition (keyCode 229 on
				   browsers that do not set isComposing on that keydown) is
				   part of typing the reason, not a decision to confirm. */
				if (
					'Enter' === event.key &&
					!event.isComposing &&
					229 !== event.keyCode
				) {
					event.preventDefault();
					confirmButton.click();
				}
			});
		}

		prompt.append(fieldLabel, document.createTextNode(' '), input);

		if (field.required) {
			input.setAttribute('aria-required', 'true');

			/* role="alert" announces the message once when it appears; the
			   aria-describedby link set on refusal is what lets the author
			   re-read it from the field afterwards. */
			fieldError = document.createElement('span');
			fieldError.className = 'dpma-inline-confirm__error';
			fieldError.id = `${label.id}-error`;
			fieldError.setAttribute('role', 'alert');
			fieldError.hidden = true;
			prompt.append(document.createTextNode(' '), fieldError);

			input.addEventListener('input', () => {
				if ('' !== input.value.trim()) {
					input.removeAttribute('aria-invalid');
					input.removeAttribute('aria-describedby');
					fieldError.hidden = true;
				}
			});
		}

		prompt.append(document.createTextNode(' '));
	}

	prompt.append(confirmButton, document.createTextNode(' '), cancelButton);

	const savedChildren = replace ? Array.from(host.childNodes) : [];

	const defaultControl = () => {
		if ('field' === initialFocus && input) {
			return input;
		}
		return 'confirm' === initialFocus ? confirmButton : cancelButton;
	};

	const handle = {
		prompt,
		confirmButton,
		cancelButton,
		field: input,
		fieldValue: () => (input ? input.value.trim() : ''),
		focusDefault: () => defaultControl().focus(),
		/**
		 * Close the prompt without running anything.
		 *
		 * @param {HTMLElement|Function|false} [focusTarget] - Where focus goes;
		 *                                                   `false` leaves it alone.
		 * @param {string}                     [announce]    - Message to announce.
		 */
		close(focusTarget, announce) {
			openPrompts.delete(host);
			if (false === focusTarget) {
				if (replace) {
					host.replaceChildren(...savedChildren);
				} else {
					prompt.remove();
				}
				if (announce) {
					announceOutcome(announce);
				}
				return;
			}
			const resolveTarget = () =>
				'function' === typeof focusTarget ? focusTarget() : focusTarget;

			if (replace) {
				replaceAndRestore(
					host,
					() => host.replaceChildren(...savedChildren),
					{ focusTarget: resolveTarget, announce }
				);
				return;
			}

			prompt.remove();
			const target = resolveTarget() || host;
			if (target && target.isConnected) {
				target.focus();
			}
			if (announce) {
				announceOutcome(announce);
			}
		},
	};

	const cancel = () => {
		if (isBusy(confirmButton)) {
			return;
		}
		handle.close(
			() => ('function' === typeof returnFocus ? returnFocus() : host),
			cancelAnnounce
		);
		if ('function' === typeof onCancel) {
			onCancel();
		}
	};

	cancelButton.addEventListener('click', cancel);

	prompt.addEventListener('keydown', (event) => {
		/* An Escape an inner widget already handled (`preventDefault()` — a
		   combobox closing its list) belongs to that widget, and an Escape
		   during IME composition cancels the composition; neither cancels the
		   prompt (same predicate as dpma-modal's handleEsc, F-S8-12). */
		if ('Escape' !== event.key || event.isComposing || event.defaultPrevented) {
			return;
		}
		event.preventDefault();
		event.stopPropagation();
		cancel();
	});

	/**
	 * Refuse a confirm whose required field is empty, before anything runs.
	 *
	 * @return {boolean} True when the prompt may confirm.
	 */
	const fieldIsSatisfied = () => {
		if (!fieldError || '' !== input.value.trim()) {
			return true;
		}
		fieldError.textContent = String(field.requiredMessage || '');
		fieldError.hidden = false;
		input.setAttribute('aria-invalid', 'true');
		input.setAttribute('aria-describedby', fieldError.id);
		input.focus();
		return false;
	};

	confirmButton.addEventListener('click', () => {
		if (isBusy(confirmButton) || !fieldIsSatisfied()) {
			return;
		}
		const run = runExclusive([confirmButton, cancelButton], () =>
			onConfirm(handle)
		);
		if (run) {
			prompt.setAttribute('aria-busy', 'true');
			run.catch(() => false).then((value) => {
				if (false === value || !prompt.isConnected) {
					prompt.removeAttribute('aria-busy');
				}
			});
		}
	});

	openPrompts.set(host, handle);

	/* Mounting destroys nothing the user is on in `after` mode, but in
	   `replace` mode it removes the very control that was just activated —
	   route it through the shared focus primitive so focus lands on the
	   prompt's safe choice instead of <body> (JS26-F2-07). Focus entering a
	   group named by the question is what announces it. */
	if (replace) {
		replaceAndRestore(host, () => host.replaceChildren(prompt), {
			focusTarget: defaultControl,
		});
	} else {
		host.after(prompt);
		defaultControl().focus();
	}

	return handle;
}

/**
 * Yield the candidate controls in the surviving sibling rows, nearest first.
 *
 * Walks forward, then backward, over the siblings that match `rowSelector`,
 * skipping inert rows, and yields the enabled control each of `focusSelectors`
 * finds in each row, in priority order. Lazy: a caller that stops at the first
 * candidate that takes focus never queries the rest of a long list. A candidate
 * is only a candidate: `.disabled` does not catch a hidden control or one
 * inside a closed <details>, so the caller must verify that focus actually took.
 *
 * @param {HTMLElement} row            - The row about to be removed.
 * @param {string}      rowSelector    - Selector a sibling must match to count as a row.
 * @param {string[]}    focusSelectors - Control selectors, most preferred first.
 * @yield {HTMLElement} Candidate controls, nearest row first; nothing when no row survives.
 */
function* neighbourControls(row, rowSelector, focusSelectors) {
	for (const direction of ['nextElementSibling', 'previousElementSibling']) {
		for (let el = row[direction]; el; el = el[direction]) {
			if (el.inert || (rowSelector && !el.matches(rowSelector))) {
				continue;
			}
			for (const selector of focusSelectors) {
				const control = el.querySelector(selector);
				if (control && !control.disabled) {
					yield control;
				}
			}
		}
	}
}

/**
 * Remove a row after a confirmed delete, without dropping focus to <body>.
 *
 * The success half of the confirm-then-mutate contract `inlineConfirm()` owns:
 * focus is usually on the prompt's confirm button INSIDE the row, so it must
 * move to a stable target BEFORE the row is removed — afterwards there is
 * nothing to move it from (WCAG 2.4.3). The target is the preferred control of
 * the next surviving row, else the previous one, else `fallback` (the list's
 * Add button, or the table itself); a fallback that is not focusable on its
 * own is given `tabindex="-1"`. Each candidate is verified to have taken focus
 * (a hidden control, or one in a closed <details>, silently refuses it) and the
 * next is tried when it did not. Post-removal work (renumbering, notices,
 * dirty state) stays with the caller.
 *
 * @param {HTMLElement}               row                     - Row to remove.
 * @param {Object}                    [options]               - Options.
 * @param {string}                    [options.rowSelector]   - Selector a sibling must match to count as a row.
 * @param {string|string[]}           [options.focusSelector] - Control(s) to focus in the neighbour row, most preferred first.
 * @param {HTMLElement|Function|null} [options.fallback]      - Target when no row survives, or a function returning one (called before removal).
 * @param {string}                    [options.announce]      - Message announced once the row is gone.
 * @return {HTMLElement|null} The element that received focus, or null.
 */
export function removeRow(
	row,
	{ rowSelector = '', focusSelector = [], fallback = null, announce = '' } = {}
) {
	if (!row) {
		return null;
	}

	const selectors = (
		Array.isArray(focusSelector) ? focusSelector : [focusSelector]
	).filter(Boolean);

	let target = selectors.length
		? focusFirstThatTakes(
				neighbourControls(row, rowSelector, selectors),
				row
		  )
		: null;

	if (!target) {
		const fallbackTarget =
			'function' === typeof fallback ? fallback(row) : fallback;
		if (
			fallbackTarget &&
			fallbackTarget.tabIndex < 0 &&
			!fallbackTarget.hasAttribute('tabindex')
		) {
			fallbackTarget.setAttribute('tabindex', '-1');
		}
		target = fallbackTarget && !row.contains(fallbackTarget)
			? focusFirstThatTakes([fallbackTarget], row)
			: null;
	}

	row.remove();

	if (announce) {
		announceOutcome(announce);
	}

	return target;
}
