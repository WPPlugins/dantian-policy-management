/**
 * Page Gating Admin Module.
 *
 * Manages the page gating rules table and modal on the settings page.
 * Extracted from class-settings.php inline script and converted from jQuery.
 *
 * @module @dpma/page-gating
 * @package
 */

import { getConfig } from 'dpma-config';
import { fetchJSON } from 'dpma-fetch-helpers';
import {
	announceToScreenReader,
	debounce,
	fillTokens,
	formatPositional,
	pluralText,
	toggleDescribedBy,
} from 'dpma-utils';
import { openModal } from 'dpma-modal';
import { inlineConfirm, removeRow } from 'dpma-row-list';

let config = {};
let i18n = {};
let editingIndex = -1;
// Handle returned by openModal(). Its cleanup() is the single lifecycle exit:
// it releases the focus trap, un-inerts the background, hides the modal and
// restores focus to the trigger. This module used to re-implement all of that
// locally (audit 2026-08-12, JS-C-02); do not reintroduce it here.
let gatingModalHandle = null;
// The element that opened the modal (Add rule / Edit button), so focus can be
// restored to it on close (WCAG 2.4.3).
let gatingTriggerElement = null;
// Tracks staged-but-unsaved rule changes. The modal stages rules into the
// form's hidden inputs client-side; nothing persists until the page's "Save
// Changes" submit. Without this guard a user who adds a rule and navigates
// away loses it silently — and believes the page is gated when it is not.
let dirty = false;
// Controller of the in-flight page-list request. A type change starts a new
// request while an older one may still be running; the older one is aborted
// and, as a second line of defence, its late result is discarded by identity
// (audit 2026-10-06, JS26-F3-06).
let pagesController = null;
// Matches listed so far by the current page / post search (for the status line).
let pageSearchShown = 0;
// Document picker (F05-09). `initialDocs` is the pre-rendered list (the first
// 200 documents plus every document a stored rule requires); a search replaces
// the list with matches and clearing the box puts this list back.
// `docSearchController` is the in-flight search; a newer search aborts it and
// its late result is dropped by identity, as for the page list above.
let initialDocs = [];
let docSearchController = null;
let docSearchShown = 0;

/* =========================================================================
   Unsaved-changes guard
   ========================================================================= */

function gatingForm() {
	const table = document.getElementById('dpma-gating-table');
	return table ? table.closest('form') : null;
}

function markDirty() {
	dirty = true;
	const banner = document.getElementById('dpma-gating-unsaved');
	if (banner) {
		banner.hidden = false;
		return;
	}
	const form = gatingForm();
	if (!form) {
		return;
	}
	const notice = document.createElement('p');
	notice.id = 'dpma-gating-unsaved';
	notice.className = 'notice notice-warning dpma-gating-unsaved';
	notice.setAttribute('role', 'status');
	notice.textContent =
		i18n.unsavedChanges || '';
	const submit = form.querySelector('p.submit, #submit');
	if (submit && submit.parentNode) {
		submit.parentNode.insertBefore(
			notice,
			submit.closest('p.submit') || submit
		);
	} else {
		form.appendChild(notice);
	}
}

function clearDirty() {
	dirty = false;
	const banner = document.getElementById('dpma-gating-unsaved');
	if (banner) {
		banner.hidden = true;
	}
}

/* =========================================================================
   Helpers
   ========================================================================= */

function nextIndex() {
	let max = -1;
	document
		.querySelectorAll('#dpma-gating-table tbody .dpma-gating-row')
		.forEach(function (row) {
			const idx = parseInt(row.dataset.index, 10);
			if (idx > max) {
				max = idx;
			}
		});
	return max + 1;
}

function rebuildHiddenInputs() {
	const container = document.getElementById('dpma-gating-hidden-inputs');
	if (!container) {
		return;
	}
	container.replaceChildren();

	const rows = document.querySelectorAll(
		'#dpma-gating-table tbody .dpma-gating-row'
	);

	rows.forEach(function (row, seq) {
		const pt = row.dataset.pageType;
		const pid = row.dataset.pageId;
		let docs = row.dataset.requiredDocs;

		try {
			docs = JSON.parse(docs);
		} catch {
			docs = [];
		}

		const optionName = config.optionName;

		const ptInput = document.createElement('input');
		ptInput.type = 'hidden';
		ptInput.name = optionName + '[' + seq + '][page_type]';
		ptInput.value = pt;
		container.appendChild(ptInput);

		const pidInput = document.createElement('input');
		pidInput.type = 'hidden';
		pidInput.name = optionName + '[' + seq + '][page_id]';
		pidInput.value = pid;
		container.appendChild(pidInput);

		if (Array.isArray(docs)) {
			docs.forEach(function (did) {
				const docInput = document.createElement('input');
				docInput.type = 'hidden';
				docInput.name =
					optionName + '[' + seq + '][required_documents][]';
				docInput.value = did;
				container.appendChild(docInput);
			});
		}
	});

	const tbody = document.querySelector('#dpma-gating-table tbody');
	if (!tbody) {
		return;
	}

	if (rows.length === 0) {
		if (!tbody.querySelector('.dpma-gating-empty-row')) {
			const emptyRow = document.createElement('tr');
			emptyRow.className = 'dpma-gating-empty-row';
			const emptyTd = document.createElement('td');
			emptyTd.colSpan = 4;
			const emptyEm = document.createElement('em');
			emptyEm.textContent =
				i18n.emptyRow || '';
			emptyTd.appendChild(emptyEm);
			emptyRow.appendChild(emptyTd);
			tbody.appendChild(emptyRow);
		}
	} else {
		const emptyRow = tbody.querySelector('.dpma-gating-empty-row');
		if (emptyRow) {
			emptyRow.remove();
		}
	}
}

function typeLabel(pt) {
	return pt === config.docCpt
		? i18n.document || ''
		: i18n.page || '';
}

function docTitles(ids) {
	const docMap = config.docMap || {};
	const out = [];
	if (Array.isArray(ids)) {
		ids.forEach(function (id) {
			if (docMap[id]) {
				out.push(docMap[id]);
			}
		});
	}
	return out.length ? out.join(', ') : '—';
}

/**
 * Whether a rule's documents include one that is deleted or trashed.
 *
 * The server lists the gone documents in `config.goneDocs`, so a row rebuilt
 * after an edit keeps the warning it was printed with for as long as it still
 * names one of them.
 *
 * @param {Array} docs - Document IDs on the rule.
 * @return {boolean} True when any of them is gone.
 */
function rowNamesGoneDocument(docs) {
	const gone = Array.isArray(config.goneDocs)
		? config.goneDocs.map(String)
		: [];
	return (
		Array.isArray(docs) &&
		docs.some(function (id) {
			return gone.includes(String(id));
		})
	);
}

/**
 * Build the inline warning the server prints under a rule that is held on a
 * deleted document. The text comes from PHP, the same string as the printed row.
 *
 * @return {HTMLElement} The notice.
 */
function goneRuleWarning() {
	const notice = document.createElement('div');
	notice.className = 'notice notice-warning inline';
	const text = document.createElement('p');
	text.textContent = i18n.goneRuleWarning || '';
	notice.appendChild(text);
	return notice;
}

function buildRow(idx, pt, pid, pageTitle, docs) {
	const tr = document.createElement('tr');
	tr.className = 'dpma-gating-row';
	tr.dataset.index = idx;
	tr.dataset.pageType = pt;
	tr.dataset.pageId = pid;
	tr.dataset.requiredDocs = JSON.stringify(docs);

	const td1 = document.createElement('td');
	td1.textContent = typeLabel(pt);
	tr.appendChild(td1);

	const td2 = document.createElement('td');
	td2.textContent = pageTitle;
	tr.appendChild(td2);

	const td3 = document.createElement('td');
	td3.textContent = docTitles(docs);
	if (rowNamesGoneDocument(docs)) {
		td3.appendChild(goneRuleWarning());
	}
	tr.appendChild(td3);

	const td4 = document.createElement('td');

	/* These two buttons are icon-only, so `title` is not an accessible name for
	   assistive tech — the PHP renderer gives each a row-specific
	   aria-label ("Edit gating rule for %s"). The JS renderer produced only
	   `title="Edit"` + an empty dashicon span, so after a user added or edited a
	   rule the row's buttons became a pair of unnamed controls, indistinguishable
	   from every other row's (audit 2026-08-12, JS-B-08). Same strings, same
	   shape, so both renderers now name rows identically. */
	const editBtn = document.createElement('button');
	editBtn.type = 'button';
	editBtn.className = 'button button-small dpma-gating-edit';
	editBtn.title = i18n.edit || '';
	editBtn.setAttribute(
		'aria-label',
		formatPositional(i18n.editRuleFor || '', pageTitle)
	);
	const editIcon = document.createElement('span');
	editIcon.className = 'dashicons dashicons-edit';
	editBtn.appendChild(editIcon);
	td4.appendChild(editBtn);
	td4.append(' ');

	const deleteBtn = document.createElement('button');
	deleteBtn.type = 'button';
	deleteBtn.className =
		'button button-small button-link-delete dpma-gating-delete';
	deleteBtn.title = i18n.delete || '';
	deleteBtn.setAttribute(
		'aria-label',
		formatPositional(i18n.deleteRuleFor || '', pageTitle)
	);
	const deleteIcon = document.createElement('span');
	deleteIcon.className = 'dashicons dashicons-trash';
	deleteBtn.appendChild(deleteIcon);
	td4.appendChild(deleteBtn);

	tr.appendChild(td4);
	return tr;
}

/* =========================================================================
   AJAX — Load Pages
   ========================================================================= */

/**
 * Reset the page select to a single "— Select —" option.
 *
 * @param {HTMLSelectElement} sel - The page select.
 */
function resetPageSelect(sel) {
	sel.replaceChildren();
	const selectOpt = document.createElement('option');
	selectOpt.value = '0';
	selectOpt.textContent = i18n.select || '';
	sel.appendChild(selectOpt);
}

/**
 * Show or hide a "Load more" button after a page of matches arrived.
 *
 * The button that was just pressed holds focus; hiding it would drop focus to
 * <body> and send a keyboard user back to the top of the admin page (WCAG
 * 2.4.3). When it is about to hide while focused, focus moves to the list the
 * new options were added to first.
 *
 * @param {HTMLElement|null} more     - The "Load more" button.
 * @param {boolean}          hasMore  - Whether more matches remain.
 * @param {number}           next     - Page the button will load next.
 * @param {HTMLElement}      list     - The select the matches were added to.
 * @param {string}           [cursor] - Opaque position the server gave to continue after ('' when it gave none).
 */
function updateMoreButton(more, hasMore, next, list, cursor = '') {
	if (!more) {
		return;
	}
	if (!hasMore && more.ownerDocument.activeElement === more) {
		list.focus();
	}
	more.hidden = !hasMore;
	more.dataset.page = String(next);
	if (cursor) {
		more.dataset.cursor = cursor;
	} else {
		delete more.dataset.cursor;
	}
}

function pageStatus(message) {
	const el = document.getElementById('dpma-gating-m-page-status');
	if (el) {
		el.textContent = message;
	}
}

function pageMoreButton() {
	return document.getElementById('dpma-gating-m-page-more');
}

/**
 * The page / post currently chosen in the select, or null when none is.
 *
 * @param {HTMLSelectElement} sel - The page select.
 * @return {{id:string,title:string}|null} The choice.
 */
function currentPageChoice(sel) {
	const opt = sel.selectedOptions[0];
	return opt && opt.value !== '0'
		? { id: opt.value, title: opt.textContent }
		: null;
}

/**
 * Show one page of the page / post list for a content type.
 *
 * Page 1 replaces the list (keeping `keep` selected); later pages add to it.
 * The server returns 20 matches at a time, alphabetically, so a site with any
 * number of pages can reach every one of them through the search box (this list
 * used to be a single request capped at 200 posts).
 *
 * @param {string}                        postType - Content type.
 * @param {string}                        term     - Search text ('' lists alphabetically).
 * @param {number}                        page     - 1-based page.
 * @param {{id:string,title:string}|null} keep     - Choice to keep selected on page 1.
 * @param {number}                        [skips]  - Empty pages already skipped in a row.
 * @param {string}                        [cursor] - Position the previous page ended at; continues after it instead of re-reading from the top.
 */
function fetchPages(postType, term, page, keep, skips = 0, cursor = '') {
	const sel = document.getElementById('dpma-gating-m-page');
	if (!sel) {
		return;
	}

	if (pagesController) {
		pagesController.abort();
	}
	const controller = new AbortController();
	pagesController = controller;

	clearValidationErrors();
	if (page === 1) {
		pageSearchShown = 0;
		if (term === '') {
			sel.replaceChildren();
			const loadingOpt = document.createElement('option');
			loadingOpt.value = '0';
			loadingOpt.disabled = true;
			loadingOpt.selected = true;
			loadingOpt.textContent = i18n.loading || '';
			sel.appendChild(loadingOpt);
			/* The rule's current page is part of the loading state, not only of
			   the result: Save reads the select, so a Save pressed while the list
			   is still loading must post the rule's real page, not the
			   placeholder's 0 ("Select a page"). */
			if (keep) {
				addDocOption(sel, keep.id, keep.title, true);
			}
			pageStatus('');
		} else {
			pageStatus(i18n.pageSearching || '');
		}
	}

	const params = new URLSearchParams({
		action: 'dpma_search_gating_pages',
		post_type: postType,
		search: term,
		nonce: config.nonce,
	});
	/* A cursor continues after the last match shown, so a deep page costs what
	   the first did; without one (the first page) the server starts at the top. */
	if (cursor) {
		params.set('cursor', cursor);
	} else {
		params.set('paged', String(page));
	}

	/* fetchJSON() rejects on a non-2xx status (an expired nonce answers 403 with
	   `-1`) and on a non-object body, so every failure lands in the single
	   .catch() below. Previously only a success-shaped body was handled and
	   anything else left the select on "— Loading… —" for good, with no message
	   (audit 2026-10-06, JS26-F3-01). */
	fetchJSON(config.ajaxUrl + '?' + params.toString(), {
		signal: controller.signal,
	})
		.then(function (resp) {
			if (controller !== pagesController) {
				return;
			}
			if (
				!resp.success ||
				!resp.data ||
				!Array.isArray(resp.data.items)
			) {
				throw new Error('Page list request was not successful');
			}

			const items = resp.data.items.filter(function (item) {
				return item && item.id && typeof item.title === 'string';
			});
			if (page === 1) {
				resetPageSelect(sel);
				if (keep) {
					addDocOption(sel, keep.id, keep.title, true);
				}
			}
			items.forEach(function (item) {
				addDocOption(sel, item.id, item.title, false);
			});
			pageSearchShown += items.length;

			const hasMore = Boolean(resp.data.has_more);

			/* The server reads candidates up to a fixed scan budget (2000) and
			   keeps only those this user may pick, so a page can come back empty
			   when the budget ran out while more matches exist. */
			const nextCursor =
				typeof resp.data.cursor === 'string' ? resp.data.cursor : '';
			if (!items.length && hasMore && skips < 3) {
				fetchPages(
					postType,
					term,
					page + 1,
					keep,
					skips + 1,
					nextCursor
				);
				return;
			}

			updateMoreButton(
				pageMoreButton(),
				hasMore,
				page + 1,
				sel,
				nextCursor
			);
			pagesController = null;
			if (term === '') {
				pageStatus('');
			} else {
				pageStatus(
					pageSearchShown
						? fillTokens(
								pluralText(
									i18n.pagesShownPlural,
									pageSearchShown,
									'',
									''
								),
								{ count: pageSearchShown }
						  )
						: i18n.pageSearchNone || ''
				);
			}
		})
		.catch(function () {
			// A superseded (aborted) request must not touch the select.
			if (controller !== pagesController) {
				return;
			}
			pagesController = null;
			if (term === '' && page === 1) {
				resetPageSelect(sel);
				if (keep) {
					addDocOption(sel, keep.id, keep.title, true);
				}
				showValidationError(
					'dpma-gating-m-page',
					i18n.loadPagesFailed || '',
					{ focus: false, invalid: false }
				);
			} else {
				pageStatus(
					i18n.pageSearchFailed || ''
				);
			}
		});
}

/**
 * Start the page / post list for a content type: clear the search and show the
 * first matches, keeping the rule's current page selected.
 *
 * @param {string}        postType        - Content type.
 * @param {string|number} selectedId      - Page the rule already points at (0 for none).
 * @param {string}        [selectedTitle] - Its title, for when it is not in the first matches.
 */
function loadPages(postType, selectedId, selectedTitle = '') {
	const input = document.getElementById('dpma-gating-m-page-search');
	if (input) {
		input.value = '';
	}
	onPageSearchInput.cancel();
	const more = pageMoreButton();
	if (more) {
		more.hidden = true;
		delete more.dataset.page;
		delete more.dataset.cursor;
	}
	const keep =
		Number(selectedId) > 0
			? { id: String(selectedId), title: selectedTitle || '#' + selectedId }
			: null;
	fetchPages(postType, '', 1, keep);
}

function runPageSearch(input) {
	const sel = document.getElementById('dpma-gating-m-page');
	const typeSelect = document.getElementById('dpma-gating-m-type');
	if (!sel || !typeSelect) {
		return;
	}
	fetchPages(
		typeSelect.value,
		input.value.trim(),
		1,
		currentPageChoice(sel)
	);
}

const onPageSearchInput = debounce(runPageSearch, 300);

/* =========================================================================
   Document picker — search beyond the pre-rendered list (F05-09)
   ========================================================================= */

/**
 * Add an option to the required-documents select unless it is already there.
 *
 * @param {HTMLSelectElement} sel      - The documents select.
 * @param {string|number}     id       - Document id.
 * @param {string}            title    - Option text.
 * @param {boolean}           selected - Whether to mark it selected.
 */
function addDocOption(sel, id, title, selected) {
	if (sel.querySelector('option[value="' + id + '"]')) {
		return;
	}
	sel.appendChild(createDocOption(id, title, selected));
}

/**
 * Build one documents-select option (not yet in the DOM).
 *
 * @param {string|number} id       - Document id.
 * @param {string}        title    - Option text.
 * @param {boolean}       selected - Whether to mark it selected.
 * @return {HTMLOptionElement} The option.
 */
function createDocOption(id, title, selected) {
	const opt = document.createElement('option');
	opt.value = String(id);
	opt.textContent = title;
	opt.selected = selected;
	return opt;
}

/**
 * Append the documents not already in the select, in one insertion.
 *
 * De-duplicates by an id set instead of a DOM query per item, and adds the new
 * options through a fragment so the live select is touched once.
 *
 * @param {HTMLSelectElement}               sel   - The documents select.
 * @param {Array<{id:number,title:string}>} items - Documents to add.
 */
function appendDocOptions(sel, items) {
	const placed = new Set(
		Array.from(sel.options, function (opt) {
			return opt.value;
		})
	);
	const fragment = document.createDocumentFragment();
	items.forEach(function (item) {
		const key = String(item.id);
		if (placed.has(key)) {
			return;
		}
		placed.add(key);
		fragment.appendChild(createDocOption(key, item.title, false));
	});
	sel.appendChild(fragment);
}

/**
 * Remember a document's title so a rule row can show it after the picker's
 * list has changed (rows read titles from `config.docMap`).
 *
 * @param {Array<{id:number,title:string}>} items - Documents.
 */
function rememberDocTitles(items) {
	if (!config.docMap || typeof config.docMap !== 'object') {
		config.docMap = {};
	}
	items.forEach(function (item) {
		config.docMap[item.id] = item.title;
	});
}

/**
 * Replace the list with `items` but keep every selected document.
 *
 * Save reads the select's selected options, so a document picked from an
 * earlier search must stay in the list (selected) when the search changes —
 * otherwise changing the search would silently drop it from the rule.
 *
 * @param {HTMLSelectElement}               sel   - The documents select.
 * @param {Array<{id:number,title:string}>} items - Documents to list.
 */
function setDocOptions(sel, items) {
	const keep = Array.from(sel.selectedOptions).map(function (opt) {
		return { id: opt.value, title: opt.textContent };
	});
	const placed = new Set();
	const fragment = document.createDocumentFragment();
	keep.forEach(function (doc) {
		const key = String(doc.id);
		if (placed.has(key)) {
			return;
		}
		placed.add(key);
		fragment.appendChild(createDocOption(key, doc.title, true));
	});
	items.forEach(function (item) {
		const key = String(item.id);
		if (placed.has(key)) {
			return;
		}
		placed.add(key);
		fragment.appendChild(createDocOption(key, item.title, false));
	});
	sel.replaceChildren(fragment);
}

function docStatus(message) {
	const el = document.getElementById('dpma-gating-m-doc-status');
	if (el) {
		el.textContent = message;
	}
}

function docMoreButton() {
	return document.getElementById('dpma-gating-m-doc-more');
}

/**
 * Put the pre-rendered list back and clear the search UI.
 *
 * @param {boolean} announce - Say that the list was restored.
 */
function resetDocSearch(announce) {
	if (docSearchController) {
		docSearchController.abort();
		docSearchController = null;
	}
	docSearchShown = 0;

	const input = document.getElementById('dpma-gating-m-doc-search');
	if (input) {
		input.value = '';
	}
	const more = docMoreButton();
	if (more) {
		more.hidden = true;
		delete more.dataset.page;
		delete more.dataset.cursor;
	}

	const sel = document.getElementById('dpma-gating-m-docs');
	if (sel) {
		setDocOptions(sel, initialDocs);
	}
	docStatus(
		announce ? i18n.docSearchCleared || '' : ''
	);
}

/**
 * Search documents by title and list the matches (page 1 replaces the list,
 * later pages add to it).
 *
 * @param {string} term     - Search text (non-empty).
 * @param {number} page     - 1-based page of matches.
 * @param {number} [skips]  - Empty pages already skipped in a row.
 * @param {string} [cursor] - Position the previous page ended at; continues after it instead of re-reading from the top.
 */
function searchDocuments(term, page, skips = 0, cursor = '') {
	const sel = document.getElementById('dpma-gating-m-docs');
	if (!sel) {
		return;
	}

	if (docSearchController) {
		docSearchController.abort();
	}
	const controller = new AbortController();
	docSearchController = controller;

	if (page === 1) {
		docSearchShown = 0;
	}
	docStatus(i18n.docSearching || '');

	const params = new URLSearchParams({
		action: 'dpma_search_gating_documents',
		search: term,
		nonce: config.nonce,
	});
	if (cursor) {
		params.set('cursor', cursor);
	} else {
		params.set('paged', String(page));
	}

	fetchJSON(config.ajaxUrl + '?' + params.toString(), {
		signal: controller.signal,
	})
		.then(function (resp) {
			if (controller !== docSearchController) {
				return;
			}
			if (
				!resp.success ||
				!resp.data ||
				!Array.isArray(resp.data.items)
			) {
				throw new Error('Document search was not successful');
			}

			const items = resp.data.items.filter(function (item) {
				return item && item.id && typeof item.title === 'string';
			});
			rememberDocTitles(items);
			if (page === 1) {
				setDocOptions(sel, items);
			} else {
				appendDocOptions(sel, items);
			}
			docSearchShown += items.length;

			const hasMore = Boolean(resp.data.has_more);

			/* The server reads candidates up to a fixed scan budget (2000) and
			   keeps only those this user may pick, so a page can come back empty
			   when the budget ran out while more matches exist. Look at a few
			   more pages before telling the reader nothing matched. */
			const nextCursor =
				typeof resp.data.cursor === 'string' ? resp.data.cursor : '';
			if (!items.length && hasMore && skips < 3) {
				searchDocuments(term, page + 1, skips + 1, nextCursor);
				return;
			}

			updateMoreButton(
				docMoreButton(),
				hasMore,
				page + 1,
				sel,
				nextCursor
			);
			docSearchController = null;
			docStatus(
				docSearchShown
					? fillTokens(
							pluralText(
								i18n.docsShownPlural,
								docSearchShown,
								'',
								''
							),
							{ count: docSearchShown }
					  )
					: i18n.docSearchNone || ''
			);
		})
		.catch(function () {
			// A superseded (aborted) search must not touch the list or status.
			if (controller !== docSearchController) {
				return;
			}
			docSearchController = null;
			docStatus(
				i18n.docSearchFailed || ''
			);
		});
}

function runDocSearch(input) {
	const term = input.value.trim();
	if (term === '') {
		resetDocSearch(true);
		return;
	}
	searchDocuments(term, 1);
}

const onDocSearchInput = debounce(runDocSearch, 300);

/* =========================================================================
   Modal
   ========================================================================= */

function openGatingModal(title, pt, pid, docs, triggerEl, pageTitle = '') {
	const modal = document.getElementById('dpma-gating-modal');

	if (!modal) {
		return;
	}

	gatingTriggerElement =
		triggerEl && typeof triggerEl.focus === 'function'
			? triggerEl
			: modal.ownerDocument.activeElement;

	const titleEl = document.getElementById('dpma-gating-modal-title');
	const typeSelect = document.getElementById('dpma-gating-m-type');
	const docsSelect = document.getElementById('dpma-gating-m-docs');

	if (titleEl) {
		titleEl.textContent = title;
	}
	if (typeSelect) {
		typeSelect.value = pt;
	}

	loadPages(pt, pid, pageTitle);

	if (docsSelect) {
		// Back to the pre-rendered list with nothing selected; a previous
		// search may have replaced the options.
		Array.from(docsSelect.options).forEach(function (opt) {
			opt.selected = false;
		});
		onDocSearchInput.cancel();
		resetDocSearch(false);
		if (Array.isArray(docs)) {
			// One lookup of the options already in the list, and one insertion
			// for the ones that are missing.
			const byValue = new Map(
				Array.from(docsSelect.options, function (opt) {
					return [opt.value, opt];
				})
			);
			const missing = document.createDocumentFragment();
			docs.forEach(function (d) {
				const key = String(d);
				let opt = byValue.get(key);
				if (!opt) {
					// A document picked from a search last time is not in the
					// pre-rendered list; give it an option so the rule keeps it.
					const known = config.docMap ? config.docMap[d] : '';
					opt = createDocOption(key, known || '#' + d, false);
					byValue.set(key, opt);
					missing.appendChild(opt);
				}
				opt.selected = true;
			});
			docsSelect.appendChild(missing);
		}
	}

	gatingModalHandle = openModal(modal, {
		onClose: closeGatingModal,
		returnFocus: gatingTriggerElement || undefined,
	});
}

function closeGatingModal() {
	editingIndex = -1;

	// The handle owns the element, so no lookup is needed here any more.
	if (gatingModalHandle) {
		gatingModalHandle.cleanup();
		gatingModalHandle = null;
	}

	gatingTriggerElement = null;
}

/* =========================================================================
   Inline Validation (replaces alert())
   ========================================================================= */

/**
 * Show an inline error under a modal field.
 *
 * @param {string}  fieldId           - Id of the field the error belongs to.
 * @param {string}  message           - Error text.
 * @param {Object}  [options]         - Options.
 * @param {boolean} [options.focus]   - Move focus to the field (default true).
 * @param {boolean} [options.invalid] - Mark the field aria-invalid (default true).
 */
function showValidationError(fieldId, message, options = {}) {
	const { focus = true, invalid = true } = options;
	clearValidationErrors();

	const field = document.getElementById(fieldId);
	if (!field) {
		return;
	}

	const error = document.createElement('span');
	error.className = 'dpma-gating-validation-error';
	error.dataset.field = fieldId;
	error.setAttribute('role', 'alert');
	/* The alert fires once. Without aria-describedby the field thereafter
	   announces only "invalid", with no way to re-read WHY — so a user who tabs
	   away and back, or re-reads the form, gets the state but never the reason
	   (audit 2026-08-12, JS-B-09). The id ties the two together permanently. */
	error.id = `${fieldId}-error`;
	error.textContent = message;

	field.parentNode.appendChild(error);
	if (invalid) {
		field.setAttribute('aria-invalid', 'true');
	}
	toggleDescribedBy(field, error.id, true);
	if (focus) {
		field.focus();
	}
}

/**
 * Remove this module's inline errors and undo exactly what they added.
 *
 * Scoped to the gating modal and to the error ids this module created: the
 * settings screen holds many other fields, and a document-wide
 * `[aria-invalid]` sweep used to strip their state and any pre-existing
 * description association too (audit 2026-10-06, JS26-F3-08).
 */
function clearValidationErrors() {
	const modal = document.getElementById('dpma-gating-modal');
	if (!modal) {
		return;
	}
	modal
		.querySelectorAll('.dpma-gating-validation-error')
		.forEach(function (el) {
			const field = el.dataset.field
				? document.getElementById(el.dataset.field)
				: null;
			if (field) {
				field.removeAttribute('aria-invalid');
				// Drop only our pointer, or the field keeps describing an error
				// node that has just been removed from the DOM.
				toggleDescribedBy(field, el.id, false);
			}
			el.remove();
		});
}

/* =========================================================================
   Event Handlers (Delegated)
   ========================================================================= */

function handleClick(event) {
	// Add rule button
	const addBtn = event.target.closest('#dpma-gating-add-rule');
	if (addBtn) {
		event.preventDefault();
		editingIndex = -1;
		openGatingModal(
			i18n.addRule || '',
			'page',
			0,
			[],
			addBtn
		);
		return;
	}

	// Edit row
	const editBtn = event.target.closest('.dpma-gating-edit');
	if (editBtn) {
		event.preventDefault();
		const row = editBtn.closest('.dpma-gating-row');
		if (!row) {
			return;
		}
		editingIndex = parseInt(row.dataset.index, 10);
		const pt = row.dataset.pageType;
		const pid = row.dataset.pageId;
		let docs = row.dataset.requiredDocs;
		try {
			docs = JSON.parse(docs);
		} catch {
			docs = [];
		}
		openGatingModal(
			i18n.editRule || '',
			pt,
			pid,
			docs,
			editBtn,
			// The rule's page title as the row shows it, so the select can
			// offer the page even when it is not among the first matches.
			row.cells[1] ? row.cells[1].textContent.trim() : ''
		);
		return;
	}

	// Delete row — two-step inline confirmation (no window.confirm).
	const deleteBtn = event.target.closest('.dpma-gating-delete');
	if (deleteBtn) {
		event.preventDefault();
		const row = deleteBtn.closest('.dpma-gating-row');
		if (!row) {
			return;
		}

		/* The shared inline confirm (JS26-F3-16) owns the prompt contract:
		   one prompt per cell (re-activation returns to it), a group named by
		   the question, Escape cancels, and on cancel the ORIGINAL buttons are
		   put back and focus returns to Delete (JS26-F3-03). */
		const cell = deleteBtn.closest('td');
		inlineConfirm({
			host: cell,
			placement: 'replace',
			message: i18n.confirmDelete || '',
			confirmLabel: i18n.delete || '',
			cancelLabel: i18n.cancel || '',
			className: 'dpma-gating-delete-confirm',
			confirmClass: 'button button-small button-link-delete',
			returnFocus: () => cell.querySelector('.dpma-gating-delete'),
			onConfirm() {
				/* removeRow() moves focus BEFORE the row (and the prompt in
				   it) is destroyed, or it would fall to <body> and a keyboard
				   user restart from the top of the admin page (WCAG 2.4.3,
				   JS26-F3-03): the next row, the previous row, or the Add
				   button when this was the last rule. */
				removeRow(row, {
					rowSelector: '.dpma-gating-row',
					focusSelector: ['.dpma-gating-delete', '.dpma-gating-edit'],
					fallback: () =>
						document.getElementById('dpma-gating-add-rule'),
				});
				rebuildHiddenInputs();
				markDirty();
				announceToScreenReader(
					i18n.ruleDeleted || ''
				);
			},
		});

		return;
	}

	// Modal cancel / close / overlay
	const cancelBtn = event.target.closest(
		'#dpma-gating-modal-cancel, .dpma-gating-modal__close'
	);
	if (cancelBtn) {
		closeGatingModal();
		return;
	}

	const overlay = event.target.closest('.dpma-gating-modal__overlay');
	if (overlay) {
		closeGatingModal();
		return;
	}

	// More matches for the page / post list.
	const morePages = event.target.closest('#dpma-gating-m-page-more');
	if (morePages) {
		event.preventDefault();
		const input = document.getElementById('dpma-gating-m-page-search');
		const typeSelect = document.getElementById('dpma-gating-m-type');
		if (typeSelect) {
			fetchPages(
				typeSelect.value,
				input ? input.value.trim() : '',
				parseInt(morePages.dataset.page, 10) || 2,
				null,
				0,
				morePages.dataset.cursor || ''
			);
		}
		return;
	}

	// More matches for the current document search.
	const moreDocs = event.target.closest('#dpma-gating-m-doc-more');
	if (moreDocs) {
		event.preventDefault();
		const input = document.getElementById('dpma-gating-m-doc-search');
		const term = input ? input.value.trim() : '';
		if (term) {
			searchDocuments(
				term,
				parseInt(moreDocs.dataset.page, 10) || 2,
				0,
				moreDocs.dataset.cursor || ''
			);
		}
		return;
	}

	// Modal save
	const saveBtn = event.target.closest('#dpma-gating-modal-save');
	if (saveBtn) {
		event.preventDefault();
		clearValidationErrors();

		const typeSelect = document.getElementById('dpma-gating-m-type');
		const pageSelect = document.getElementById('dpma-gating-m-page');
		const docsSelect = document.getElementById('dpma-gating-m-docs');

		const pt = typeSelect ? typeSelect.value : 'page';
		const pid = pageSelect ? parseInt(pageSelect.value, 10) : 0;
		const docs = docsSelect
			? Array.from(docsSelect.selectedOptions).map(function (opt) {
					return Number(opt.value);
				})
			: [];
		const pageTitle = pageSelect
			? pageSelect.options[pageSelect.selectedIndex]?.text || ''
			: '';

		if (!pid) {
			showValidationError(
				'dpma-gating-m-page',
				i18n.selectPage || ''
			);
			return;
		}

		if (docs.length === 0) {
			showValidationError(
				'dpma-gating-m-docs',
				i18n.selectDocument || ''
			);
			return;
		}

		const tbody = document.querySelector('#dpma-gating-table tbody');
		if (!tbody) {
			return;
		}

		// Captured now: closeGatingModal() resets editingIndex.
		const wasEditing = editingIndex >= 0;
		let restoreFocusTo = null;

		if (wasEditing) {
			const existing = tbody.querySelector(
				'.dpma-gating-row[data-index="' + editingIndex + '"]'
			);
			if (existing) {
				const newRow = buildRow(editingIndex, pt, pid, pageTitle, docs);
				existing.replaceWith(newRow);
				// The Edit button that opened the modal was just replaced, so
				// the modal's own return-focus target is detached. Hand focus
				// to the replacement instead (WCAG 2.4.3, audit 2026-10-06,
				// JS26-F3-02).
				restoreFocusTo = newRow.querySelector('.dpma-gating-edit');
			}
		} else {
			const idx = nextIndex();
			const newRow = buildRow(idx, pt, pid, pageTitle, docs);
			const emptyRow = tbody.querySelector('.dpma-gating-empty-row');
			if (emptyRow) {
				emptyRow.remove();
			}
			tbody.appendChild(newRow);
		}

		rebuildHiddenInputs();
		markDirty();
		closeGatingModal();
		if (restoreFocusTo) {
			restoreFocusTo.focus();
		}
		// An edit is announced as an edit, not as a new rule (audit
		// 2026-10-06, JS26-F3-05).
		announceToScreenReader(
			wasEditing
				? i18n.ruleUpdatedStaged || ''
				: i18n.ruleStaged || ''
		);
	}
}

function handleInput(event) {
	const pageSearch = event.target.closest('#dpma-gating-m-page-search');
	if (pageSearch) {
		onPageSearchInput(pageSearch);
		return;
	}
	const search = event.target.closest('#dpma-gating-m-doc-search');
	if (search) {
		onDocSearchInput(search);
	}
}

/**
 * Enter in a search box searches now instead of waiting out the debounce.
 *
 * The modal is rendered outside the options form (F-S4-01), so Enter can no
 * longer submit the page; this only makes the key do what a reader expects of
 * a search box.
 *
 * @param {KeyboardEvent} event - The keydown event.
 */
function handleKeydown(event) {
	if (event.key !== 'Enter' || event.isComposing) {
		return;
	}
	const pageSearch = event.target.closest('#dpma-gating-m-page-search');
	if (pageSearch) {
		event.preventDefault();
		onPageSearchInput.cancel();
		runPageSearch(pageSearch);
		return;
	}
	const docSearch = event.target.closest('#dpma-gating-m-doc-search');
	if (docSearch) {
		event.preventDefault();
		onDocSearchInput.cancel();
		runDocSearch(docSearch);
	}
}

function handleChange(event) {
	// Content type change inside modal → reload page list
	const typeSelect = event.target.closest('#dpma-gating-m-type');
	if (typeSelect) {
		loadPages(typeSelect.value, 0);
	}
}

/* =========================================================================
   Init
   ========================================================================= */

/**
 * Take over from the server-rendered no-JS controls (F-S4-11).
 *
 * The server renders a working baseline: an "add a rule" fieldset and per-row
 * Delete buttons that post to admin-post.php. Once this module is running, the
 * modal replaces them: they are removed (not just hidden, so none of them can
 * be submitted or focused) and the field is marked enhanced, which reveals the
 * Add / Edit / Delete controls the modal uses.
 */
function enhanceField() {
	const field = document.querySelector('.dpma-page-gating-field');
	if (!field) {
		return;
	}
	document
		.querySelectorAll('.dpma-gating-nojs, .dpma-gating-nojs-form')
		.forEach(function (el) {
			el.remove();
		});
	field.classList.add('is-enhanced');
}

function init() {
	config = getConfig('dpma-page-gating-config');
	i18n = config.i18n || {};

	if (!config.optionName) {
		return;
	}

	enhanceField();

	document.addEventListener('click', handleClick);
	document.addEventListener('change', handleChange);
	document.addEventListener('input', handleInput);
	document.addEventListener('keydown', handleKeydown);

	// The list the server rendered, kept so clearing the search restores it.
	const docsSelect = document.getElementById('dpma-gating-m-docs');
	if (docsSelect) {
		initialDocs = Array.from(docsSelect.options).map(function (opt) {
			return { id: opt.value, title: opt.textContent };
		});
	}

	// Clear the guard on a genuine submit so the real "Save Changes" does not
	// trigger the unsaved warning; warn on navigation while changes are staged.
	const form = gatingForm();
	if (form) {
		form.addEventListener('submit', clearDirty);
	}
	window.addEventListener('beforeunload', function (event) {
		if (dirty) {
			event.preventDefault();
			event.returnValue = '';
		}
	});
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', init);
} else {
	init();
}
