/**
 * Changelog Editor Module.
 *
 * Handles inline editing and deletion of changelog entries on document edit
 * screens: in the classic editor's Version & Changelog box, and (FREE-L11) in
 * the block editor's Version history modal, whose body is the same
 * server-rendered markup. `init( root, options )` binds one root: the classic
 * box's page binds `document` at load; the modal binds its body, with the user
 * choices the history route returns. Everything a row needs (post id, nonce,
 * column headers, the notice slot) is looked up in the row's own
 * `.dpma-changelog-list`, never page-wide.
 *
 * @module @dpma/admin-changelog
 * @package
 */

import { getConfig } from 'dpma-config';
import { errorText, postFormData } from 'dpma-fetch-helpers';
import { replaceAndRestore } from 'dpma-dom-update';
import {
	announceToScreenReader,
	formatPositional,
	runExclusive,
	sanitizeServerFragment,
} from 'dpma-utils';
import { inlineConfirm, removeRow } from 'dpma-row-list';

/**
 * Module state.
 */
let i18n = {};
let ajaxUrl = '';

/** Roots already bound by init() (a root is bound once). */
const boundRoots = new WeakSet();

/** User choices given to init() per root (else the page's JSON island). */
const rootChoices = new WeakMap();

/** A row's display cells while the row is in edit mode (restoreRow() puts them back). */
const originalChildren = new WeakMap();

/**
 * The Version History list a row belongs to (holds its post id, nonce, column
 * headers and notice slot).
 *
 * @param {HTMLElement} row - Table row element.
 * @return {HTMLElement|null} The list.
 */
function listOf(row) {
	return row.closest('.dpma-changelog-list');
}

/**
 * Submit an admin-ajax request through the shared fetch chokepoint.
 *
 * JS26-F2-14: this re-implemented postFormData() by hand and never checked
 * `response.ok`. The chokepoint adds the nonce-presence check, rejects a non-2xx
 * response (carrying the server's message and status), validates the JSON
 * shape and bounds the request with a deadline.
 *
 * @param {Object} data - Form data as key-value pairs (must include `nonce`).
 * @return {Promise<Object>} Parsed JSON response.
 */
function submitAjax(data) {
	if (!ajaxUrl) {
		return Promise.reject(new Error('Missing ajaxUrl in config.'));
	}
	return postFormData(ajaxUrl, data);
}

/**
 * The one notice currently shown by this module, if any.
 *
 * @type {HTMLElement|null}
 */
let activeNotice = null;

/**
 * Show the outcome of a changelog save or delete next to the table.
 *
 * JS26-F2-08: the notice used to be inserted after `.wrap h1`. The document
 * CPT is edited in the block editor, which has no `.wrap h1`, so the selector
 * missed and nothing was shown — a failed save or delete just reset its button.
 * The notice now goes inside the Version History section, where the author
 * acted, which exists in both the block and the classic editor (`inline` keeps
 * wp-admin's common.js from relocating it to the top of the screen).
 *
 * One notice at a time. A success notice clears itself; an error stays until
 * the next outcome replaces it, so it cannot vanish before it has been read.
 *
 * @param {string}           type    - 'success' or 'error'.
 * @param {string}           message - Notice message.
 * @param {HTMLElement|null} list    - The row's `.dpma-changelog-list`.
 */
function showNotice(type, message, list) {
	const text = String(message || '');

	const notice = document.createElement('div');
	/* `is-dismissible` is deliberately NOT applied. wp-admin/js/common.js only
	   wires the dismiss button for notices present at DOM-ready, so on a
	   dynamically-injected notice the class promises a control that never
	   appears (audit 2026-08-12, JS-B-02). */
	notice.className = `notice notice-${type} inline dpma-changelog-notice`;

	const msg = document.createElement('p');
	msg.textContent = text;
	notice.appendChild(msg);

	if (activeNotice) {
		activeNotice.remove();
	}

	const section =
		list ||
		document.querySelector('.dpma-changelog-list') ||
		document.querySelector('.dpma-changelog-section');
	const table = section?.querySelector('.dpma-changelog-table');
	if (table) {
		table.before(notice);
	} else if (section) {
		section.prepend(notice);
	}
	activeNotice = notice.isConnected ? notice : null;

	/* Every save and delete outcome — including "Update failed." and "AJAX
	   request failed." — was invisible to a screen reader, because this markup
	   is copied from WordPress's STATIC admin notice, which is announced only
	   by virtue of being in the page at load. An injected copy announces
	   nothing. Route through the shared managed live region instead of adding
	   aria-live here: a region created and destroyed within seconds is exactly
	   the shape AT handles least reliably. */
	announceToScreenReader(text, 'error' === type ? 'assertive' : 'polite');

	if ('error' !== type) {
		setTimeout(() => {
			notice.remove();
			if (activeNotice === notice) {
				activeNotice = null;
			}
		}, 4000);
	}
}

/**
 * Read a `{ value, label }[]` choice list from the `dpma-changelog-choices`
 * island the version metabox prints. Anything that is not a well-formed choice
 * is dropped, so a malformed island degrades to "current value only" instead
 * of throwing inside the edit handler.
 *
 * The choices init() was given for the row's root (the Version history
 * modal) win over the island.
 *
 * @param {string}      key - List name in the island (`approvers`, `authors`).
 * @param {HTMLElement} row - The row being edited.
 * @return {Array<{value: string, label: string}>} Choices.
 */
function readChoices(key, row) {
	let given = null;
	for (let node = row; node && !given; node = node.parentElement) {
		given = rootChoices.get(node) || null;
	}
	const list = (given || getConfig('dpma-changelog-choices'))[key];
	if (!Array.isArray(list)) {
		return [];
	}
	return list
		.filter(
			(choice) =>
				choice &&
				'object' === typeof choice &&
				null !== choice.value &&
				undefined !== choice.value
		)
		.map((choice) => ({
			value: String(choice.value),
			label: String(choice.label ?? choice.value),
		}));
}

/**
 * Build a user `<select>` for the inline editor from island data.
 *
 * JS26-F2-01: this used to CLONE the add form's #dpma_new_approved_by. PHP
 * renders that id as a <select>, a hidden <input>, or nothing, depending on
 * site configuration; on a fresh install it is the hidden input, the clone
 * had no `.options`, and Edit threw. Building from data has one shape.
 *
 * The row's current value is always offered — selected — even when it is not
 * in the list (a legacy free-text approver, or a user who has since lost the
 * approver role), so opening the editor never silently changes it.
 *
 * @param {string} className     - CSS class for the select.
 * @param {Array}  choices       - `{ value, label }` choices.
 * @param {string} selectedValue - Current value.
 * @param {string} selectedLabel - Display label for the current value.
 * @return {HTMLSelectElement} The select.
 */
function renderUserDropdown(
	className,
	choices,
	selectedValue,
	selectedLabel = ''
) {
	const select = document.createElement('select');
	select.className = className;

	const value = String(selectedValue || '0');

	choices.forEach((choice) => {
		const opt = document.createElement('option');
		opt.value = choice.value;
		opt.textContent = choice.label;
		select.appendChild(opt);
	});

	if (!choices.some((choice) => choice.value === value)) {
		const opt = document.createElement('option');
		opt.value = value;
		opt.textContent = selectedLabel || value;
		select.appendChild(opt);
	}

	select.value = value;
	return select;
}

/**
 * The cells of a server-rendered changelog row.
 *
 * The save response carries the row exactly as the server renders it (the page's
 * own row renderer). There is one server renderer, so the saved row matches what a
 * reload shows, whatever the Changes cell holds. Parsed into an inert document,
 * reduced to the table/list allowlist of sanitizeServerFragment() and only then
 * adopted. A `<tr>` is not valid inside `<body>`, so it is parsed inside a table.
 *
 * The allowlist never keeps a `<button>`, so the actions cell comes out of it with
 * its Edit and Delete controls gone. handleSave() puts the live row's own actions
 * cell back (keepActionsCell()) rather than widening the allowlist.
 *
 * @param {string} html - The `<tr>` markup from the save response.
 * @return {Node[]} The row's cells, or an empty list when there is no row.
 */
function cellsFromRowHtml(html) {
	if ('string' !== typeof html || '' === html.trim()) {
		return [];
	}
	const doc = new DOMParser().parseFromString(
		`<table><tbody>${html}</tbody></table>`,
		'text/html'
	);
	sanitizeServerFragment(doc.body);
	const parsed = doc.querySelector('tr.dpma-changelog-row');
	if (!parsed) {
		return [];
	}
	/* Snapshot the cells BEFORE adopting any. `parsed.children` is a live
	   collection and `adoptNode()` removes a node from its parent, so mapping
	   over it directly (Array.from(children, adopt)) skips every second cell:
	   the saved row kept its version, date and author and lost the type,
	   changes and approver. */
	return Array.from(parsed.children).map((cell) =>
		document.adoptNode(cell)
	);
}

/**
 * Put the row's own Edit and Delete controls back into a saved row.
 *
 * The sanitised fragment has no buttons (see cellsFromRowHtml()), so the actions
 * cell of the saved row is replaced with the one the row had before it entered
 * edit mode; the click handlers are delegated from the list, so the restored
 * buttons work as they did. Their accessible names carry the version, which an
 * edit can change, so they are renamed from the server's labels.
 *
 * @param {Node[]}      cells  - The saved row's cells (cellsFromRowHtml()).
 * @param {HTMLElement} row    - Table row element, still in edit mode.
 * @param {Object}      labels - The response's `action_labels` ({edit, delete}).
 * @return {Node[]} The cells with the original actions cell in place of the sanitised one.
 */
function keepActionsCell(cells, row, labels) {
	const isActions = (node) =>
		node.classList && node.classList.contains('dpma-actions');
	const original = (originalChildren.get(row) || []).find(isActions);
	if (!original) {
		return cells;
	}
	const rename = (selector, text) => {
		const button = original.querySelector(selector);
		if (button && 'string' === typeof text && '' !== text) {
			button.setAttribute('aria-label', text);
		}
	};
	rename('.dpma-edit-entry', labels?.edit);
	rename('.dpma-delete-entry', labels?.delete);
	return cells.map((cell) => (isActions(cell) ? original : cell));
}

/**
 * Build the actions `<td>` for the edit row (Save + Cancel buttons).
 */
function buildEditActionsCell() {
	const td = document.createElement('td');
	td.className = 'dpma-actions';
	const saveBtn = document.createElement('button');
	saveBtn.type = 'button';
	saveBtn.className = 'button button-small button-primary dpma-save-entry';
	saveBtn.textContent = i18n.save || '';
	const cancelBtn = document.createElement('button');
	cancelBtn.type = 'button';
	cancelBtn.className = 'button button-small dpma-cancel-entry';
	cancelBtn.textContent = i18n.cancel || '';
	td.appendChild(saveBtn);
	td.appendChild(document.createTextNode(' '));
	td.appendChild(cancelBtn);
	return td;
}

/**
 * Restore a row from its saved children. Prior to 1.0.0 this was stored
 * as serialised innerHTML — now we capture the children directly so the
 * round-trip never goes through HTML parsing.
 *
 * @param {HTMLElement} row - Table row element.
 */
function restoreRow(row) {
	const cached = originalChildren.get(row);
	if (!cached || !cached.length) {
		return;
	}

	/* Cancelling destroys the Cancel button the user just activated. Without
	   this, focus fell to <body> and a keyboard user was returned to the top
	   of the document mid-task (WCAG 2.4.3 — audit 2026-08-12, JS-B-01).
	   Focus goes back to the row's regenerated Edit button, which is where
	   the user was before they entered edit mode. */
	replaceAndRestore(
		row,
		() => {
			row.replaceChildren(...cached);
			row.classList.remove('dpma-editing');
			originalChildren.delete(row);
		},
		{
			focusTarget: () => row.querySelector('.dpma-edit-entry'),
			announce: i18n.editCancelled || '',
		}
	);
}

/**
 * Update a row's display after a successful save.
 *
 * @param {HTMLElement} row   - Table row element.
 * @param {Node[]}      cells - The saved row's cells (cellsFromRowHtml()).
 */
function updateRowDisplay(row, cells) {
	/* Saving destroys the Save button the user just activated (JS-B-01).
	   Focus returns to the row's regenerated Edit button, and the outcome is
	   announced — the 'dpma-updated' flash below is a purely visual
	   confirmation that a screen-reader user never received. */
	replaceAndRestore(
		row,
		() => {
			row.replaceChildren(...cells);

			row.classList.remove('dpma-editing');
			row.classList.add('dpma-updated');
			setTimeout(() => row.classList.remove('dpma-updated'), 2000);
		},
		{
			/* No `announce` here: the caller's showNotice() reports this
			   outcome, visibly and through the live region. Announcing it here
			   as well read the one outcome twice, the second message racing
			   or overwriting the first (JS26-F2-23). */
			focusTarget: () => row.querySelector('.dpma-edit-entry'),
			/* The save completes asynchronously: a user who has moved on to
			   another field while it ran is not pulled back (R-03). */
			focusTargetWhen: 'retained',
		}
	);
}

/**
 * Re-derive every row's `data-index` from the DOM after a deletion.
 *
 * The table lists the changelog newest-first, so a row's position in the
 * stored array is `rows - 1 - its DOM position`. Deriving it (rather than
 * decrementing each survivor per success, as this did) cannot drift: a second
 * success used to decrement the survivors twice (JS26-F2-02).
 *
 * @param {HTMLElement} tbody - The changelog table body.
 */
function reindexChangelogRows(tbody) {
	if (!tbody) {
		return;
	}
	const rows = Array.from(tbody.querySelectorAll('.dpma-changelog-row'));
	rows.forEach((row, position) => {
		row.dataset.index = String(rows.length - 1 - position);
	});
}

/**
 * Switch a row into edit mode.
 *
 * @param {HTMLElement} row - Table row element.
 */
function handleEdit(row) {
	if (row.classList.contains('dpma-editing')) {
		return;
	}

	/* Rows save independently, so several may be open at once. Opening another
	   row used to silently restore (discard) every open editor, throwing away
	   unsaved input; no module-level "current row" state exists to protect. */
	const version =
		row.querySelector('.dpma-version')?.dataset.value ||
		row.querySelector('.dpma-version')?.textContent ||
		'';
	const type = row.querySelector('.dpma-type')?.dataset.value || 'minor';
	const date = row.querySelector('.dpma-date')?.dataset.value || '';
	const changes = row.querySelector('.dpma-changes')?.dataset.value || '';
	const authorId = row.querySelector('.dpma-author')?.dataset.value || '';
	const approvedBy = row.querySelector('.dpma-approved')?.dataset.value || '';
	const authorLabel =
		row.querySelector('.dpma-author')?.textContent?.trim() || '';
	const approvedByLabel =
		row.querySelector('.dpma-approved')?.textContent?.trim() || '';

	// Build edit cells via DOM API. Every cell is built BEFORE the row is
	// flagged as editing: a throw while building used to leave the row marked
	// "editing" with no fields, and every later Edit click then returned early
	// above (JS26-F2-01).
	/* The version cell keeps its class and value while the row is edited: the
	   row stays identifiable by the version it shows (the Version history
	   modal finds a row by it, FREE-L11). */
	const versionTd = document.createElement('td');
	versionTd.className = 'dpma-version';
	versionTd.dataset.value = String(version || '');
	const versionInput = document.createElement('input');
	versionInput.type = 'text';
	versionInput.className = 'dpma-edit-version';
	versionInput.value = String(version || '');
	versionInput.setAttribute('size', '8');
	versionTd.appendChild(versionInput);

	const typeTd = document.createElement('td');
	const typeSelect = document.createElement('select');
	typeSelect.className = 'dpma-edit-type';
	[
		['patch', i18n.typePatch || ''],
		['minor', i18n.typeMinor || ''],
		['major', i18n.typeMajor || ''],
	].forEach(([value, label]) => {
		const opt = document.createElement('option');
		opt.value = value;
		opt.textContent = label;
		if (type === value) {
			opt.selected = true;
		}
		typeSelect.appendChild(opt);
	});
	typeTd.appendChild(typeSelect);

	const dateTd = document.createElement('td');
	const dateInput = document.createElement('input');
	dateInput.type = 'date';
	dateInput.className = 'dpma-edit-date';
	dateInput.value = String(date || '');
	dateTd.appendChild(dateInput);

	const changesTd = document.createElement('td');
	const changesArea = document.createElement('textarea');
	changesArea.className = 'dpma-edit-changes';
	changesArea.rows = 2;
	changesArea.value = String(changes || '');
	changesTd.appendChild(changesArea);

	/* Separate lists (JS26-F2-24): anyone who can edit documents may be the
	   author; only users the server accepts as approvers may approve. */
	const authorTd = document.createElement('td');
	authorTd.appendChild(
		renderUserDropdown(
			'dpma-edit-author',
			readChoices('authors', row),
			authorId,
			authorLabel
		)
	);

	const approvedTd = document.createElement('td');
	approvedTd.appendChild(
		renderUserDropdown(
			'dpma-edit-approved',
			readChoices('approvers', row),
			approvedBy,
			approvedByLabel
		)
	);

	/* JS26-F2-06: every edit control is named by its column header, the same
	   translated text a sighted user reads above it. The headers carry ids
	   (render_versioning_meta_box()); without a name each field was announced
	   as an unnamed "edit text" / "combo box". */
	[
		[versionInput, 'version'],
		[typeSelect, 'type'],
		[dateInput, 'date'],
		[changesArea, 'changes'],
		[authorTd.firstElementChild, 'author'],
		[approvedTd.firstElementChild, 'approved'],
	].forEach(([control, column]) => {
		const headerId = `dpma-changelog-col-${column}`;
		if (control && listOf(row)?.querySelector(`#${headerId}`)) {
			control.setAttribute('aria-labelledby', headerId);
		}
	});

	// Capture the existing children directly — no HTML round-trip — so
	// restoreRow() can put them back without re-parsing serialised HTML.
	originalChildren.set(row, Array.from(row.childNodes));
	row.classList.add('dpma-editing');

	/* Entering edit destroys the Edit button the user just activated (JS-B-01).
	   The user asked to edit, so focus belongs in the first edit field rather
	   than back where it was. */
	replaceAndRestore(
		row,
		() => {
			row.replaceChildren(
				versionTd,
				typeTd,
				dateTd,
				changesTd,
				authorTd,
				approvedTd,
				buildEditActionsCell()
			);
		},
		{
			focusTarget: () => row.querySelector('.dpma-edit-version'),
			announce: i18n.editingEntry || '',
		}
	);
}

/**
 * The `data-value` a row's display cell carried before the row entered edit
 * mode (the edit cells replace it; the originals are kept for restoreRow()).
 *
 * @param {HTMLElement} row       - Table row element.
 * @param {string}      className - Display cell class, e.g. `dpma-version`.
 * @return {string} The original value, or '' when unknown.
 */
function originalCellValue(row, className) {
	const cell = (originalChildren.get(row) || []).find(
		(node) => node.classList && node.classList.contains(className)
	);
	return cell?.dataset?.value ?? '';
}

/**
 * Save an edited row.
 *
 * @param {HTMLElement} row    - Table row element.
 * @param {HTMLElement} button - The save button.
 */
function handleSave(row, button) {
	const list = listOf(row);
	const notify = (type, message) => showNotice(type, message, list);
	const postId = list?.querySelector('#dpma-post-id')?.value;
	const nonce = list?.querySelector('#dpma-ajax-nonce')?.value;

	if (!postId || !nonce) {
		notify('error', i18n.missingMetadata || '');
		return;
	}

	const data = {
		action: 'dpma_update_changelog_entry',
		nonce,
		post_id: postId,
		index: row.dataset.index,
		version: row.querySelector('.dpma-edit-version')?.value || '',
		type: row.querySelector('.dpma-edit-type')?.value || 'minor',
		date: row.querySelector('.dpma-edit-date')?.value || '',
		changes: row.querySelector('.dpma-edit-changes')?.value || '',
		author: row.querySelector('.dpma-edit-author')?.value || '',
		approved_by: row.querySelector('.dpma-edit-approved')?.value || '',
		/* XD-php-015: the index is positional; the version and date the row
		   showed travel with it so the server refuses (409) to rewrite a
		   different entry. Read from the row's original cells, kept on the
		   row while it is in edit mode. */
		expect_version: originalCellValue(row, 'dpma-version'),
		expect_date: originalCellValue(row, 'dpma-date'),
	};

	/* `runExclusive` marks the button aria-disabled for the request, not
	   `disabled`: the native attribute blurs the focused Save button and focus
	   falls to <body> when the save fails. It also refuses a second activation
	   while the request is in flight, and re-enables the button when the task
	   resolves `false`. On success the row is rebuilt, so the button is left
	   alone. */
	const originalText = button.textContent;
	runExclusive(button, () => {
		button.textContent = i18n.saving || '';

		return submitAjax(data)
			.then((response) => {
				if (response.success) {
					const message =
						// `||`, not `??`: an empty server message must fall back
						// rather than show (and announce) a blank notice.
						response.data?.message ||
						i18n.entryUpdated ||
						i18n.updated ||
						'';
					const cells = cellsFromRowHtml(response.data?.row_html);
					if (!cells.length) {
						/* Saved, but no row came back to show it: the editor
						   stays open on what was saved, and the button is freed. */
						notify('success', message);
						return false;
					}
					updateRowDisplay(
						row,
						keepActionsCell(cells, row, response.data?.action_labels)
					);
					notify('success', message);
					return true;
				}
				notify(
					'error',
					response.data?.message ||
						i18n.updateFailed || ''
				);
				return false;
			})
			.catch((err) => {
				notify(
					'error',
					errorText(
						err,
						i18n.ajaxFailed || ''
					)
				);
				return false;
			})
			.then((saved) => {
				if (!saved) {
					button.textContent = originalText;
				}
				return saved;
			});
	});
}

/**
 * Delete a changelog row with inline confirmation.
 *
 * @param {HTMLElement} row - Table row element.
 */
function handleDelete(row) {
	const list = listOf(row);
	const notify = (type, message) => showNotice(type, message, list);
	const version =
		row.querySelector('.dpma-version')?.textContent?.trim() || '';

	// Use inline confirmation instead of blocking confirm()
	const actionsCell = row.querySelector('.dpma-actions');
	if (!actionsCell) {
		return;
	}

	/* JS26-F2-07: the prompt goes through the shared confirm primitive. It
	   used to replace the Delete button with a bare replaceChildren(), so the
	   control the keyboard user had just activated vanished, focus fell to
	   <body> and the question was never announced. The primitive mounts it
	   through replaceAndRestore(), focuses "No" (the safe choice) inside a group
	   named by the question, cancels on Escape, puts the original Delete/Edit
	   nodes back on No, and holds Yes/No busy while the delete is in flight
	   (JS26-F2-02). */
	inlineConfirm({
		host: actionsCell,
		placement: 'replace',
		className: 'dpma-confirm-prompt',
		/* A row with no version gets its own translated sentence: splicing an
		   English noun into the versioned format string cannot be translated. */
		message: version
			? formatPositional(i18n.deletePrompt || '', version)
			: i18n.deletePromptNoVersion ?? '',
		confirmLabel: i18n.confirmYes || '',
		cancelLabel: i18n.confirmNo || '',
		confirmClass:
			'button button-small button-link-delete dpma-confirm-delete-yes',
		cancelClass: 'button button-small dpma-confirm-delete-no',
		initialFocus: 'cancel',
		returnFocus: () => actionsCell.querySelector('.dpma-delete-entry'),
		cancelAnnounce: i18n.deleteCancelled || '',
		onConfirm: () => {
			const postId = list?.querySelector('#dpma-post-id')?.value;
			const nonce = list?.querySelector('#dpma-ajax-nonce')?.value;

			if (!postId || !nonce) {
				notify(
					'error',
					i18n.missingMetadata || ''
				);
				return false;
			}

			/* JS26-F2-02: one request per confirmation. A double click or a
			   second Enter used to send two deletes for the same positional
			   index, and the server removed the entry that had moved into that
			   slot as well. inlineConfirm() holds Yes/No busy until this
			   settles and re-enables them only on failure (false). The row's
			   displayed version and date travel with the index so the server
			   refuses (409) to delete anything else. */
			row.classList.add('dpma-deleting');

			return submitAjax({
				action: 'dpma_delete_changelog_entry',
				nonce,
				post_id: postId,
				index: row.dataset.index,
				expect_version:
					row.querySelector('.dpma-version')?.dataset.value ?? '',
				expect_date: row.querySelector('.dpma-date')?.dataset.value ?? '',
				// Server requires an explicit confirmation flag on this
				// destructive action (rules/php -> Destructive Admin Actions);
				// the inline Yes/No prompt above is the user-facing
				// confirmation this flag reports back.
				confirm: '1',
			})
				.then((response) => {
					if (!response.success) {
						row.classList.remove('dpma-deleting');
						notify(
							'error',
							response.data?.message ||
								i18n.deleteFailed || ''
						);
						return false;
					}

					const tbody = row.parentElement;

					/* Focus is on the Yes button inside the row about to be
					   removed; removeRow() moves it to the next (else the
					   previous) row's Edit button BEFORE the row goes, or to
					   the table itself when it empties (JS-B-01). */
					removeRow(row, {
						rowSelector: 'tr',
						focusSelector: '.dpma-edit-entry',
						fallback: (r) => r.closest('table'),
					});
					reindexChangelogRows(tbody);
					notify(
						'success',
						response.data?.message || i18n.deleted || ''
					);
					return true;
				})
				.catch((err) => {
					row.classList.remove('dpma-deleting');
					notify(
						'error',
						errorText(
							err,
							i18n.ajaxFailed || ''
						)
					);
					return false;
				});
		},
	});
}

/**
 * Delegated click handler for the entire document.
 *
 * @param {Event} event - Click event.
 */
function handleDocumentClick(event) {
	const editTrigger = event.target.closest('.dpma-edit-entry');
	if (editTrigger) {
		event.preventDefault();
		const row = editTrigger.closest('tr');
		if (row) {
			handleEdit(row);
		}
		return;
	}

	const cancelTrigger = event.target.closest('.dpma-cancel-entry');
	if (cancelTrigger) {
		event.preventDefault();
		const row = cancelTrigger.closest('tr');
		if (row) {
			restoreRow(row);
		}
		return;
	}

	const saveTrigger = event.target.closest('.dpma-save-entry');
	if (saveTrigger) {
		event.preventDefault();
		const row = saveTrigger.closest('tr');
		if (row) {
			handleSave(row, saveTrigger);
		}
		return;
	}

	const deleteTrigger = event.target.closest('.dpma-delete-entry');
	if (deleteTrigger) {
		event.preventDefault();
		const row = deleteTrigger.closest('tr');
		if (row) {
			handleDelete(row);
		}
	}
}

/**
 * Delegated keydown handler: Escape cancels the edit the focus is in.
 *
 * Only Escape is handled. The old Tab handler (removed, audit 2026-08-12,
 * JS-B-18) forced focus transitions identical to the native order and is how
 * keyboard traps get built; a focus-order problem belongs in DOM order, not in
 * a key handler. Escape is the standard way out of an inline editor
 * (WCAG 2.1.2 — it never traps; the cancel restores focus to the row's Edit
 * button through restoreRow()).
 *
 * @param {KeyboardEvent} event - Keydown event.
 */
function handleDocumentKeydown(event) {
	if (
		'Escape' !== event.key ||
		event.defaultPrevented ||
		event.isComposing ||
		!(event.target instanceof Element)
	) {
		return;
	}

	const row = event.target.closest('tr.dpma-editing');
	if (!row) {
		return;
	}

	// Escape belongs to an open confirm prompt (it cancels that), and a save in
	// flight must not have its row swapped out from under it.
	if (
		event.target.closest('.dpma-confirm-prompt') ||
		row.querySelector('.dpma-save-entry[aria-disabled="true"]')
	) {
		return;
	}

	event.preventDefault();
	restoreRow(row);
}

/**
 * Bind the changelog editor to a root: the page (the classic box) or the
 * Version history modal's body. Binding the same root twice is a no-op.
 *
 * @param {Document|HTMLElement} [root]            - Root to bind (default: the page).
 * @param {Object}               [options]         - Options.
 * @param {Object}               [options.choices] - `{ approvers, authors }` user choices for
 *                                                 this root (the modal's REST payload); the
 *                                                 page's `dpma-changelog-choices` island otherwise.
 */
export function init(root = document, options = {}) {
	const config = getConfig('dpma-changelog-config');
	if (!config || !root || boundRoots.has(root)) {
		return;
	}
	i18n = config.i18n || {};
	ajaxUrl = config.ajaxUrl || '';
	if (options.choices && 'object' === typeof options.choices) {
		rootChoices.set(root, options.choices);
	}
	boundRoots.add(root);

	root.addEventListener('click', handleDocumentClick);
	root.addEventListener('keydown', handleDocumentKeydown);
}

/**
 * The classic editor's Version & Changelog box is in the page: bind it. (In
 * the block editor the box is classic-only and the modal binds its own body.)
 */
function initPage() {
	if (document.querySelector('.dpma-changelog-list')) {
		init(document);
	}
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', initPage);
} else {
	initPage();
}
