/**
 * Settings Fields Module.
 *
 * Handles interactive settings-page fields:
 * – Role-visibility multi-select mutex (selecting "All"/"None" clears others)
 * – Acknowledgement schedule add / remove rows
 * – Colour picker hex display + reset (moved from settings-tabs.js, which is
 *   the tab shell — JS26-F3-16)
 * – Hub-page picker: a type-to-search box over the bounded page list (F-S22-02)
 *
 * Dynamic data is read from data-* attributes on the relevant HTML elements
 * rather than being PHP-interpolated into this script.
 *
 * A Script Module (`dpma-settings-fields`, registered in
 * Plugin::register_script_modules()): both repeaters take their row indices
 * from the shared never-reuse allocator in `dpma-row-list`, so the rule that
 * stops a new row overwriting a saved one lives in one place.
 *
 * @module @dpma/settings-fields
 * @package
 */

import { fetchJSON } from 'dpma-fetch-helpers';
import {
	announceToScreenReader,
	debounce,
	formatPositional,
	markDisclosureReady,
} from 'dpma-utils';
import { createIndexAllocator, fillIndexPlaceholder } from 'dpma-row-list';

/**
 * Write a form control's `checked` / `value` and tell the page about it.
 *
 * A programmatic write fires no events, so every listener that depends on them
 * (the unsaved-changes guard, the colour hex mirror, the header-toggle sync)
 * misses it. The comparison runs after assignment, since a control may
 * normalise what it is given (a colour input lower-cases a hex): a write that
 * changes nothing must not mark the form dirty. On a real change the same
 * bubbling `input` + `change` a user edit would raise are dispatched, so one
 * path handles both.
 *
 * @param {HTMLInputElement} control - Control to write.
 * @param {string}           prop    - 'checked' or 'value'.
 * @param {boolean|string}   value   - Value to assign.
 * @return {boolean} Whether the control's state changed.
 */
function setControlState(control, prop, value) {
	const before = control[prop];
	control[prop] = value;
	if (control[prop] === before) {
		return false;
	}
	control.dispatchEvent(new Event('input', { bubbles: true }));
	control.dispatchEvent(new Event('change', { bubbles: true }));
	return true;
}

/**
 * Tell the unsaved-changes guard that a repeater row is about to be removed.
 *
 * Removing a row deletes its named inputs, and a deleted node fires neither
 * `input` nor `change`, so the guard (which listens for those on the form)
 * would never see the edit. A bubbling `change` from one of the row's named
 * controls, sent while the row is still attached, reaches the form the same
 * way a typed edit does, so the guard keeps its single definition of "dirty".
 * Call it before `row.remove()`.
 *
 * @param {HTMLElement} row - The repeater row about to be removed.
 */
function notifyRowRemoval(row) {
	const control = row.querySelector('[name]');
	if (control) {
		control.dispatchEvent(new Event('change', { bubbles: true }));
	}
}

// Meta-fields table — column select/deselect-all toggles.
// Each thead checkbox (.dpma-col-toggle) checks/unchecks all body checkboxes
// (.dpma-col-cb) with the matching data-col value. Body checkboxes
// reciprocally update the header toggle when changed individually.
(function () {
	const table = document.querySelector('.dpma-meta-fields-table');
	if (!table) {
		return;
	}

	function bodyCheckboxes(col) {
		return Array.prototype.slice.call(
			table.querySelectorAll('tbody .dpma-col-cb[data-col="' + col + '"]')
		);
	}

	function syncHeaderToggle(toggle) {
		const col = toggle.getAttribute('data-col');
		const cbs = bodyCheckboxes(col);
		toggle.checked = cbs.length > 0 && cbs.every(function (cb) { return cb.checked; });
		toggle.indeterminate = !toggle.checked && cbs.some(function (cb) { return cb.checked; });
	}

	// Header toggle → set all body checkboxes in the column.
	table.querySelectorAll('thead .dpma-col-toggle').forEach(function (toggle) {
		toggle.addEventListener('change', function () {
			const col = toggle.getAttribute('data-col');
			/* F-S5-01: a script-set `checked` fires no events, so the
			   unsaved-changes guard never saw the "All" toggle (the toggle
			   itself has no name and is ignored). Each body box that really
			   changes announces itself; its change also re-syncs the header, so
			   the target is read once, before the first write can move it. */
			const checked = toggle.checked;
			bodyCheckboxes(col).forEach(function (cb) {
				setControlState(cb, 'checked', checked);
			});
		});
	});

	// Body checkbox → update header toggle state.
	table.addEventListener('change', function (e) {
		const cb = e.target;
		if (!cb.classList.contains('dpma-col-cb')) {
			return;
		}
		const col = cb.getAttribute('data-col');
		const toggle = table.querySelector('thead .dpma-col-toggle[data-col="' + col + '"]');
		if (toggle) {
			syncHeaderToggle(toggle);
		}
	});

	// Initialise header toggle states on page load.
	table.querySelectorAll('thead .dpma-col-toggle').forEach(syncHeaderToggle);
})();

// Role-visibility multi-select mutex.
// "None" and "All" are sentinels that cannot be combined with anything else.
// F-S4-08: the mutex compares the selection with the previous one, so it acts
// on what the admin just ADDED. Picking a sentinel clears everything else;
// Ctrl/Cmd-adding a specific role while a sentinel is on clears the sentinel.
// (It used to look only at the current selection and always resolved to the
// sentinel, so a role added to "All" snapped straight back to "All".) Whatever
// was cleared is announced, because the change happens to options the admin
// did not touch. The messages are rendered translated on the table.
(function () {
	const SENTINELS = ['none', 'all'];
	const table = document.querySelector('.dpma-meta-fields-table');

	function message(sentinel, cleared) {
		if (!table) {
			return '';
		}
		const key = cleared ? 'announceCleared' : 'announceSelected';
		return (
			table.dataset[key + (sentinel === 'all' ? 'All' : 'None')] || ''
		);
	}

	function selectedValues(sel) {
		return new Set(
			Array.from(sel.selectedOptions).map(function (o) {
				return o.value;
			})
		);
	}

	document.querySelectorAll('.dpma-meta-role-select').forEach(function (sel) {
		let previous = selectedValues(sel);

		sel.addEventListener('change', function () {
			const now = selectedValues(sel);
			const added = Array.from(now).filter(function (v) {
				return !previous.has(v);
			});
			const addedSentinel = SENTINELS.find(function (s) {
				return added.includes(s);
			});
			let announcement = '';

			if (addedSentinel && now.size > 1) {
				// A sentinel was just picked: it replaces every other choice.
				Array.from(sel.options).forEach(function (o) {
					o.selected = o.value === addedSentinel;
				});
				announcement = message(addedSentinel, false);
			} else if (!addedSentinel) {
				// A specific role was added while a sentinel was on: the role
				// wins and the sentinel goes.
				const staleSentinel = SENTINELS.find(function (s) {
					return now.has(s);
				});
				if (staleSentinel && now.size > 1) {
					Array.from(sel.options).forEach(function (o) {
						if (SENTINELS.includes(o.value)) {
							o.selected = false;
						}
					});
					announcement = message(staleSentinel, true);
				}
			}

			previous = selectedValues(sel);
			if (announcement) {
				announceToScreenReader(announcement);
			}
		});
	});
})();

// Acknowledgement schedule add / remove rows.
// The option-name prefix and placeholder strings are embedded as data-*
// attributes on the #dpma-ack-schedules table and #dpma-add-schedule button.
(function () {
	const table = document.getElementById('dpma-ack-schedules');
	const addBtn = document.getElementById('dpma-add-schedule');

	if (!table || !addBtn) {
		return;
	}

	const optionName = table.getAttribute('data-option-name') || '';
	const phName = addBtn.getAttribute('data-placeholder-name') || '';
	const phDates = addBtn.getAttribute('data-placeholder-dates') || '';
	const labelRemove = addBtn.getAttribute('data-label-remove') || '';

	const tbody = table.tBodies[0];
	if (!tbody) {
		return;
	}

	/* JS26-F3-04: a MONOTONIC index, seeded above the highest index already
	   rendered. It used to be the current row count, which is not monotonic:
	   after a removal the next added row reused a saved row's index and, since
	   PHP keeps the later of two duplicate form keys, overwrote that saved
	   schedule on submit. (The count was also taken with an element-scoped
	   `tbody tr`, which matched the table's own header row through the
	   settings form-table's outer <tbody>.) Same rule as the Owner Roles
	   repeater below. The index only groups one row's fields in the POST:
	   a schedule's identity is the stable id its saved row carries in a
	   hidden input (F-S1-18); an added row posts none and the server gives
	   it a fresh one. */
	const getNextIndex = createIndexAllocator(
		tbody.querySelectorAll('input[name]')
	);

	// Build the row with DOM APIs (createElement + property assignment) rather
	// than insertAdjacentHTML string concatenation, so the localised option-name
	// and placeholder strings can never break out of their attribute context.
	function makeInputCell(suffix, placeholder) {
		const td = document.createElement('td');
		const input = document.createElement('input');
		input.type = 'text';
		input.className = 'regular-text';
		input.value = '';
		input.placeholder = placeholder;
		/* JS26-F3-12: named by its column header, as the server-rendered rows
		   are; a placeholder is not an accessible name. */
		const headerId = 'dpma-ack-schedules-col-' + suffix;
		if (document.getElementById(headerId)) {
			input.setAttribute('aria-labelledby', headerId);
		}
		// nameForIndex is set by the caller via the returned input.
		td.appendChild(input);
		return { td, input, suffix };
	}

	/**
	 * Name a row's Remove button after the schedule it removes, so a
	 * screen-reader user does not hear an identical "Remove" on every row
	 * (JS26-F3-12). Falls back to the plain label while the name is empty.
	 *
	 * @param {HTMLTableRowElement} row Schedule row.
	 */
	function updateRemoveLabel(row) {
		const removeBtn = row.querySelector('.dpma-remove-schedule');
		if (!removeBtn) {
			return;
		}
		const nameInput = row.querySelector('input[type="text"]');
		const scheduleName = nameInput ? nameInput.value.trim() : '';
		const labelRemovePattern = addBtn.getAttribute(
			'data-label-remove-pattern'
		);
		if (scheduleName && labelRemovePattern) {
			removeBtn.setAttribute(
				'aria-label',
				formatPositional(labelRemovePattern, scheduleName)
			);
		} else {
			removeBtn.removeAttribute('aria-label');
		}
	}

	addBtn.addEventListener('click', function () {
		const idx = getNextIndex();
		const row = document.createElement('tr');

		['name', 'dates'].forEach(function (suffix) {
			const cell = makeInputCell(
				suffix,
				suffix === 'name' ? phName : phDates
			);
			cell.input.name = optionName + '[' + idx + '][' + suffix + ']';
			row.appendChild(cell.td);
		});

		const actionsTd = document.createElement('td');
		actionsTd.className = 'dpma-schedule-actions';
		const removeBtn = document.createElement('button');
		removeBtn.type = 'button';
		removeBtn.className = 'button dpma-remove-schedule';
		removeBtn.textContent = labelRemove;
		actionsTd.appendChild(removeBtn);
		row.appendChild(actionsTd);

		tbody.appendChild(row);

		// JS26-F3-12: focus moves into the new row, as the Owner Roles
		// repeater does; it used to stay on the Add button.
		const firstInput = row.querySelector('input');
		if (firstInput) {
			firstInput.focus();
		}
	});

	table.addEventListener('click', function (e) {
		const removeBtn = e.target.closest('.dpma-remove-schedule');
		if (!removeBtn) {
			return;
		}
		const row = removeBtn.closest('tr');
		if (!row) {
			return;
		}
		/* JS26-F3-12: the activated Remove button is inside the row being
		   removed. Move focus to a survivor first — the next row's first
		   input, else the previous row's, else the Add button — or it falls
		   to <body>. A saved row's first input is its hidden schedule id
		   (F-S1-18), which cannot take focus, so look for a visible one. */
		const focusable = 'input:not([type="hidden"])';
		const survivor =
			row.nextElementSibling?.querySelector(focusable) ||
			row.previousElementSibling?.querySelector(focusable) ||
			addBtn;
		survivor.focus();
		notifyRowRemoval(row);
		row.remove();
	});

	table.addEventListener('input', function (e) {
		const row = e.target.closest('tr');
		if (row && row.parentNode === tbody) {
			updateRemoveLabel(row);
		}
	});
})();

// Document Owner Roles repeater — add / remove role rows.
// Each row is two text inputs (slug, display name) named
// `<option>[<index>][slug]` / `[<index>][label]`, plus, for an admin who may
// pick, the row's assignee select named `<assignments option>[rows][<index>]`
// with the same index, so the server pairs a new or renamed title with its
// assignee in one save. "Add role" clones the
// container's inert <template> row and rewrites every __INDEX__ placeholder
// (in name/id/for attributes, the select's included) to a fresh,
// collision-free index. "Remove"
// deletes a row, re-adding a single empty row if that was the last one so
// the control never submits as completely empty.
(function () {
	const repeaters = document.querySelectorAll('.dpma-owner-roles-repeater[data-repeater]');
	if (!repeaters.length) {
		return;
	}

	repeaters.forEach(function (repeater) {
		const rowsContainer = repeater.querySelector('.dpma-owner-roles-repeater__rows');
		const template = repeater.querySelector('.dpma-owner-roles-repeater__template');
		const addBtn = repeater.querySelector('.dpma-owner-roles-repeater__add');

		if (!rowsContainer || !template || !addBtn) {
			return;
		}

		// OOS-3: PHP renders every row's remove button with the same generic
		// aria-label ("Remove role") — a screen-reader user tabbing a
		// multi-row repeater hears it identically on every row. Read the
		// translated fallback + %s pattern PHP already emits as data
		// attributes (same mechanism as the ack-schedule rows' data-label-
		// remove above) and keep each row's remove-button name in sync with
		// that row's own label (or slug, if the label is empty) as the admin
		// types.
		const removeLabelFallback =
			repeater.getAttribute('data-remove-label') || '';
		const removeLabelPattern = repeater.getAttribute(
			'data-remove-label-pattern'
		);

		function rowIdentifier(row) {
			const labelInput = row.querySelector(
				'.dpma-owner-roles-repeater__label'
			);
			const slugInput = row.querySelector(
				'.dpma-owner-roles-repeater__slug'
			);
			const labelVal = labelInput ? labelInput.value.trim() : '';
			const slugVal = slugInput ? slugInput.value.trim() : '';
			return labelVal || slugVal;
		}

		function updateRemoveLabel(row) {
			const removeBtn = row
				? row.querySelector('.dpma-owner-roles-repeater__remove')
				: null;
			if (!removeBtn) {
				return;
			}
			const identifier = rowIdentifier(row);
			if (identifier && removeLabelPattern) {
				removeBtn.setAttribute(
					'aria-label',
					formatPositional(removeLabelPattern, identifier)
				);
			} else {
				removeBtn.setAttribute('aria-label', removeLabelFallback);
			}
		}

		// Never-reuse index, seeded above the highest index rendered, so a
		// freshly added row never collides with an existing (or previously
		// added, then removed) row.
		const getNextIndex = createIndexAllocator(
			rowsContainer.querySelectorAll('[name]')
		);

		function addRow() {
			const fragment = template.content.cloneNode(true);
			fillIndexPlaceholder(fragment, getNextIndex());

			rowsContainer.appendChild(fragment);

			const addedRow = rowsContainer.lastElementChild;
			updateRemoveLabel(addedRow);
			const firstInput = addedRow ? addedRow.querySelector('.dpma-owner-roles-repeater__slug') : null;
			if (firstInput) {
				firstInput.focus();
			}
		}

		function ensureAtLeastOneRow() {
			if (!rowsContainer.querySelector('.dpma-owner-roles-repeater__row')) {
				addRow();
			}
		}

		addBtn.addEventListener('click', addRow);

		repeater.addEventListener('click', function (e) {
			const removeBtn = e.target.closest('.dpma-owner-roles-repeater__remove');
			if (!removeBtn) {
				return;
			}
			const row = removeBtn.closest('.dpma-owner-roles-repeater__row');
			if (row) {
				/* JS26-F3-12: the activated button is inside the row being
				   removed; move focus to the next row's slug input, else the
				   previous row's, else the Add button, before removing it.
				   (When the last row goes, ensureAtLeastOneRow() adds a fresh
				   one and focuses its slug input.) */
				const survivor =
					row.nextElementSibling?.querySelector(
						'.dpma-owner-roles-repeater__slug'
					) ||
					row.previousElementSibling?.querySelector(
						'.dpma-owner-roles-repeater__slug'
					) ||
					addBtn;
				survivor.focus();
				notifyRowRemoval(row);
				row.remove();
			}
			ensureAtLeastOneRow();
		});

		// Keep the remove-button name in sync as the admin edits the row's
		// slug/label. F-S4-07: on `change` (fires when the edit is committed),
		// not a debounced `input`: one debounce per repeater kept only the LAST
		// row's call, so editing row A then quickly row B dropped A's update.
		// The name only matters once focus reaches Remove, which is after the
		// field has blurred and `change` has fired.
		repeater.addEventListener('change', function (e) {
			if (
				!e.target.matches(
					'.dpma-owner-roles-repeater__slug, .dpma-owner-roles-repeater__label'
				)
			) {
				return;
			}
			const row = e.target.closest('.dpma-owner-roles-repeater__row');
			if (row) {
				updateRemoveLabel(row);
			}
		});

		// Sync every already-rendered row (existing saved roles) on init —
		// PHP renders the generic fallback for all of them regardless of
		// their real slug/label.
		rowsContainer
			.querySelectorAll('.dpma-owner-roles-repeater__row')
			.forEach(updateRemoveLabel);
	});
})();

// UX-002 — client-side progressive disclosure.
// Every settings field is always rendered (so the single form is always
// complete and options.php is never handed a null). Rows tagged
// `dpma-conditional dpma-when--<option>` are shown only while every listed
// master-toggle checkbox is checked. This replaces the old server-side
// conditional rendering that dropped fields from the form (root cause of the
// settings null-save bug).
// The server guesses the starting state from the saved options and tags a row
// it expects to be collapsed `dpma-pre-collapsed`; the admin
// disclosure marker (disclosure-marker.js) hides the tag from the first frame,
// so the page never paints those rows open and then collapses them. This block
// owns the state from here: apply() sets `hidden` from the live checkboxes and
// drops the tag, so a wrong guess is corrected, never trusted. If this module
// fails the marker withdraws and every row stays visible and in the form.
(function () {
	const conditionals = Array.prototype.slice.call(
		document.querySelectorAll('.dpma-conditional')
	);
	if (!conditionals.length) {
		markDisclosureReady();
		return;
	}

	// Collect the option names carried by `dpma-<prefix>--<option>` classes.
	function optionsFor(el, prefix) {
		const opts = [];
		el.classList.forEach(function (cls) {
			if (cls.indexOf(prefix) === 0) {
				opts.push(cls.slice(prefix.length));
			}
		});
		return opts;
	}

	function requiredOptions(el) {
		return optionsFor(el, 'dpma-when--');
	}

	function toggleFor(option) {
		return document.querySelector(
			'input[type="checkbox"][name="' + option + '"]'
		);
	}

	function apply() {
		conditionals.forEach(function (el) {
			el.hidden = !requiredOptions(el).every(function (opt) {
				const cb = toggleFor(opt);
				return cb ? cb.checked : false;
			});
			el.classList.remove('dpma-pre-collapsed');
		});
	}

	// Re-evaluate whenever any controlling toggle changes.
	const watched = new Set();
	conditionals.forEach(function (el) {
		requiredOptions(el).forEach(function (opt) {
			watched.add(opt);
		});
	});
	watched.forEach(function (opt) {
		const cb = toggleFor(opt);
		if (cb) {
			cb.addEventListener('change', apply);
		}
	});

	apply();
	markDisclosureReady();
})();

// UX-002 companion — unsaved-changes guard. Because the settings page uses
// instant client-side tabs and one Save saves every tab at once, warn before a
// real navigation/reload would discard unsaved edits. Tab switching does not
// navigate, so it never triggers this; submitting a guarded form clears its
// own dirty flag.
// Every guarded form is tracked independently: a Set of currently-dirty forms
// means one form's submit only clears that form's own flag.
// F-S4-05: "dirty" means a SUBMITTABLE control changed — one with a name, not
// disabled, owned by this form. Unnamed helpers (search boxes, pickers that JS
// later serialises into named hidden inputs) never reach the server, so editing
// them is not an unsaved change. A form whose feature tracks its own staged
// changes declares `data-dpma-dirty-guard="custom"` and owns its guard alone,
// so each form has exactly one source of truth for "dirty".
(function () {
	const forms = document.querySelectorAll(
		'form[data-dpma-dirty-guard]:not([data-dpma-dirty-guard="custom"])'
	);
	if (!forms.length) {
		return;
	}
	const dirtyForms = new Set();
	forms.forEach(function (form) {
		const markDirty = function (e) {
			const control = e.target;
			if (!control.name || control.disabled || control.form !== form) {
				return;
			}
			dirtyForms.add(form);
		};
		form.addEventListener('input', markDirty);
		form.addEventListener('change', markDirty);
		form.addEventListener('submit', function () {
			dirtyForms.delete(form);
		});
	});
	window.addEventListener('beforeunload', function (e) {
		if (dirtyForms.size > 0) {
			e.preventDefault();
			e.returnValue = '';
		}
	});
})();

// Colour picker inputs: sync the hex display on input, restore the default on
// reset. Replaces per-field inline <script> tags; delegated, so it works for
// any number of colour fields without per-option IDs at init time.
// (Moved here from settings-tabs.js — field behaviour, not tab switching;
// JS26-F3-16.)
(function () {
	document.addEventListener('input', function (event) {
		const input = event.target.closest('.dpma-color-input');
		if (!input) {
			return;
		}
		const hex = document.querySelector(
			'[data-color-for="' + CSS.escape(input.id) + '"]'
		);
		if (hex) {
			hex.textContent = input.value;
		}
	});

	document.addEventListener('click', function (event) {
		const btn = event.target.closest('.dpma-color-reset');
		if (!btn) {
			return;
		}
		const targetId = btn.getAttribute('data-target');
		const defaultVal = btn.getAttribute('data-default');
		if (!targetId || !defaultVal) {
			return;
		}
		const input = document.getElementById(targetId);
		if (!input) {
			return;
		}
		/* F-S4-06: the reset must raise the same input + change a user edit
		   would (unsaved-changes guard, hex mirror); setControlState does so
		   only when the value really changed. */
		setControlState(input, 'value', defaultVal);
	});
})();

// Hub-page picker. The server renders a <select> holding
// the first 200 pages plus the saved page; when the site has more pages it marks
// the wrapper `data-truncated="1"`. This adds a title search box that replaces
// the list with matches from the existing `dpma_search_gating_pages` handler
// (20 per request, the same nonce and capability as the page-gating modal), so a
// site with thousands of pages can still reach every one. Without this script
// the bounded list is the whole control and a <noscript> note says so.
//
// The <select> stays the submitted control and the page the admin has chosen
// stays in it while results change, so a search never clears the selection.
// The search box has no `name`, so it is never submitted and typing in it does
// not mark the form dirty (F-S4-05). Titles are written with textContent.
(function () {
	const SEARCH_DEBOUNCE_MS = 250;

	function makeOption(value, label, selected) {
		const opt = document.createElement('option');
		opt.value = String(value);
		opt.textContent = label;
		opt.selected = selected;
		return opt;
	}

	function initPagePicker(wrap) {
		const select = wrap.querySelector('select');
		const text = wrap.dataset;
		if (!select || !text.ajaxUrl || !text.nonce) {
			return;
		}

		const input = document.createElement('input');
		input.type = 'search';
		input.id = select.id + '-search';
		input.className = 'dpma-page-picker__search';
		input.autocomplete = 'off';
		input.placeholder = text.textPlaceholder || '';

		/* F-S5-06: a visible <label> names the box (a placeholder or a bare
		   aria-label gives sighted users nothing once they type, and WCAG 2.5.3
		   wants the visible text to be the accessible name). */
		const label = document.createElement('label');
		label.className = 'dpma-page-picker__label';
		label.htmlFor = input.id;
		label.textContent = text.textLabel || '';

		const status = document.createElement('p');
		status.id = select.id + '-search-status';
		status.className = 'description dpma-page-picker__status';
		status.setAttribute('role', 'status');
		status.textContent = text.textFirst || '';
		input.setAttribute('aria-describedby', status.id);

		wrap.insertBefore(label, select);
		wrap.insertBefore(input, select);
		wrap.appendChild(status);

		// The server-rendered list, put back when the search box is cleared.
		const initialOptions = Array.from(select.options).map(function (opt) {
			return { value: opt.value, label: opt.textContent };
		});
		let controller = null;

		function setStatus(message) {
			status.textContent = message;
		}

		/* Replace the list, keeping the current choice selected so a search
		   never changes what will be saved. */
		function showOptions(entries) {
			const current = select.value;
			const currentLabel = select.selectedOptions[0]
				? select.selectedOptions[0].textContent
				: '';
			const none = entries.find(function (entry) {
				return entry.value === '0';
			});
			const fragment = document.createDocumentFragment();
			fragment.appendChild(
				makeOption(
					'0',
					none ? none.label : initialOptions[0].label,
					'0' === current
				)
			);
			if ('0' !== current) {
				fragment.appendChild(makeOption(current, currentLabel, true));
			}
			entries.forEach(function (entry) {
				if (entry.value === '0' || entry.value === current) {
					return;
				}
				fragment.appendChild(makeOption(entry.value, entry.label, false));
			});
			select.replaceChildren(fragment);
		}

		function search(term) {
			if (controller) {
				controller.abort();
			}

			if ('' === term) {
				controller = null;
				showOptions(initialOptions);
				setStatus(text.textFirst || '');
				return;
			}

			const request = new AbortController();
			controller = request;
			setStatus(text.textSearching || '');

			const params = new URLSearchParams({
				action: 'dpma_search_gating_pages',
				post_type: 'page',
				search: term,
				paged: '1',
				nonce: text.nonce,
			});

			/* fetchJSON() rejects on a non-2xx status (an expired nonce answers
			   403), on a non-object body and on its deadline, so every failure
			   reaches the one .catch() below. */
			fetchJSON(text.ajaxUrl + '?' + params.toString(), {
				signal: request.signal,
			})
				.then(function (body) {
					// A newer search superseded this one: drop the late answer.
					if (request !== controller) {
						return;
					}
					if (
						!body ||
						!body.success ||
						!body.data ||
						!Array.isArray(body.data.items)
					) {
						throw new Error('Page search was not successful');
					}
					controller = null;

					const entries = body.data.items
						.filter(function (item) {
							return item && item.id && 'string' === typeof item.title;
						})
						.map(function (item) {
							return { value: String(item.id), label: item.title };
						});
					showOptions(entries);

					if (!entries.length) {
						setStatus(text.textNone || '');
					} else if (body.data.has_more) {
						setStatus(text.textMore || '');
					} else {
						setStatus(text.textMatches || '');
					}
				})
				.catch(function () {
					// An aborted (superseded) request must not touch the list.
					if (request !== controller) {
						return;
					}
					controller = null;
					setStatus(text.textFailed || '');
				});
		}

		const debouncedSearch = debounce(function () {
			search(input.value.trim());
		}, SEARCH_DEBOUNCE_MS);
		input.addEventListener('input', debouncedSearch);

		// Enter in the search box must not submit the settings form.
		input.addEventListener('keydown', function (event) {
			if ('Enter' === event.key) {
				event.preventDefault();
				debouncedSearch.cancel();
				search(input.value.trim());
			}
		});
	}

	document
		.querySelectorAll('[data-dpma-page-picker][data-truncated="1"]')
		.forEach(initPagePicker);
})();
