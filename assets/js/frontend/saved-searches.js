/**
 * Saved Searches (frontend).
 *
 * Wires up three actions on the search UI:
 *   1. `.dpma-save-search-btn`         — POST current query to
 *      `dpma_save_search` (admin-ajax.php), show inline message + toast.
 *      `.dpma-save-search-form` (the no-JS "Save the search" form printed
 *      beside server-rendered results) is taken over the same way.
 *   2. `.dpma-saved-search-remove`     — POST query to
 *      `dpma_delete_saved_search`, remove the list item.
 *   3. `.dpma-saved-search-apply`      — copy a saved query into the
 *      target search input and dispatch an `input` event so the search UI
 *      re-runs.
 *
 * Each control is a working server path without JavaScript (F-S8-01): the
 * save and remove forms post to admin-post.php, and apply is a link carrying
 * `?dpma_search=`. This module prevents those defaults only when it does the
 * same job in place.
 *
 * Loaded lazily by `frontend/index.js` when the page is idle. The module
 * self-guards: it returns early when the frontend config lacks the AJAX URL or
 * nonce, and each control is wired only if the page renders it.
 *
 * @module @dpma/frontend-saved-searches
 * @package
 */

import { getI18n, runExclusive } from 'dpma-utils';
import { errorText, postFormData } from 'dpma-fetch-helpers';
import { showToast } from 'dpma-toast';
import { removeRow } from 'dpma-row-list';

/**
 * Render an inline status message inside a `.dpma-search` block.
 *
 * @param {HTMLElement} searchBlock - The `.dpma-search` container.
 * @param {string}      message     - Text to display.
 * @param {string}      [tone]      - 'success' | 'error' | undefined.
 * @return {boolean} True when a message region exists and now holds the text.
 *                   That region is `role="status"`, so the caller can skip a
 *                   second announcement of the same outcome (JS26-F5-10).
 */
function setSearchMessage(searchBlock, message, tone) {
	if (!searchBlock) {
		return false;
	}
	const messageEl = searchBlock.querySelector('.dpma-search-message');
	if (!messageEl) {
		return false;
	}
	messageEl.textContent = message;
	messageEl.classList.remove('dpma-message-success', 'dpma-message-error');
	if (tone === 'success') {
		messageEl.classList.add('dpma-message-success');
	} else if (tone === 'error') {
		messageEl.classList.add('dpma-message-error');
	}
	return true;
}

/**
 * Resolve the search input a saved query should be applied to.
 *
 * Order of preference: the id configured on the apply control
 * (`data-target`), the hub's own search box (`.dpma-hub-search-input` — the
 * `[dpma_saved_searches]` default id `dpma-search-input` does not exist on a
 * hub page), then the first `[dpma_search]` input on the page. The hub box is
 * found by its stable class: its id is minted per hub render (F-S8-08) so two
 * hubs on one page do not share it.
 *
 * @param {string} targetId - Configured `data-target` element id (may be '').
 * @return {HTMLInputElement|null} The input to fill, or null when none shares the page.
 */
function resolveSearchInput(targetId) {
	const candidates = [
		targetId ? document.getElementById(targetId) : null,
		document.querySelector('.dpma-hub-search-input'),
		document.querySelector('.dpma-search-input'),
	];
	return candidates.find(Boolean) || null;
}

/**
 * When `item` is the last saved search, replace the whole list with the
 * server-rendered empty-state guidance.
 *
 * The guidance is translated and hub-linked on the server only, so the list
 * ships it inert in a `<template class="dpma-saved-searches-empty">` right after
 * the `<ul>`. Removing the last item otherwise left an empty `<ul>` (and focus
 * on it) where a fresh page load shows "No saved searches yet. …".
 *
 * @param {HTMLElement} item - The saved-search `<li>` about to be removed.
 * @return {HTMLElement|null} The focusable guidance paragraph now in the DOM, or
 *                            null when `item` is not the last one or the page
 *                            carries no template.
 */
function swapInEmptyState(item) {
	const list = item.parentElement;
	if (
		!list ||
		list.querySelectorAll('.dpma-saved-search-item').length > 1
	) {
		return null;
	}
	const template = list.nextElementSibling;
	if (
		!template ||
		!template.matches('template.dpma-saved-searches-empty')
	) {
		return null;
	}
	const guidance = template.content.cloneNode(true);
	const notice = guidance.firstElementChild;
	if (!notice) {
		return null;
	}
	// A paragraph is not focusable by default; make it a programmatic target
	// only (kses on the server would strip the attribute from the markup).
	notice.setAttribute('tabindex', '-1');
	list.replaceWith(guidance);
	template.remove();
	return notice;
}

/**
 * Initialise saved-searches UI on the page.
 *
 * @param {Object} config               - Frontend config.
 * @param {string} config.ajaxUrl       - admin-ajax.php URL.
 * @param {string} config.frontendNonce - WP nonce.
 * @param {Object} [config.i18n]        - Translation strings.
 */
export function initSavedSearches(config) {
	if (!config.ajaxUrl || !config.frontendNonce) {
		return;
	}

	const saveButtons = document.querySelectorAll('.dpma-save-search-btn');
	const saveForms = document.querySelectorAll('.dpma-save-search-form');
	const removeButtons = document.querySelectorAll(
		'.dpma-saved-search-remove'
	);
	const applyButtons = document.querySelectorAll('.dpma-saved-search-apply');

	/**
	 * Save one query through the AJAX route and report the outcome in the
	 * search block's status line and a toast.
	 *
	 * @param {string}            query       - The query to save.
	 * @param {HTMLElement|null}  searchBlock - The `.dpma-search` container.
	 * @param {HTMLButtonElement} button      - The control that started it.
	 */
	function saveQuery(query, searchBlock, button) {
		if (query.length < 1) {
			setSearchMessage(
				searchBlock,
				getI18n(config.i18n, 'saveSearchEmpty', ''),
				'error'
			);
			return;
		}

		// Held busy (aria-disabled, focus stays) for the length of the request:
		// a double click returns null here and sends nothing, and the status
		// line is left alone. The button outlives the request, so it is
		// released whatever the outcome.
		runExclusive(
			button,
			function () {
				setSearchMessage(
					searchBlock,
					getI18n(config.i18n, 'saveSearchLoading', '')
				);

				const body = new URLSearchParams({
					action: 'dpma_save_search',
					nonce: config.frontendNonce,
					query,
				});

				return postFormData(config.ajaxUrl, body)
					.then(function (result) {
						if (result.success) {
							const successMsg =
								result.data?.message ||
								getI18n(config.i18n, 'saveSearchSuccess', '');
							/* The status region above already speaks this outcome;
							   the toast is then visual-only so it is not read twice. */
							const spoken = setSearchMessage(
								searchBlock,
								successMsg,
								'success'
							);
							showToast(successMsg, {
								type: 'success',
								announce: !spoken,
							});
						} else {
							const errorMsg =
								result.data?.message ||
								getI18n(config.i18n, 'saveSearchError', '');
							const spoken = setSearchMessage(
								searchBlock,
								errorMsg,
								'error'
							);
							/* The server's own message (e.g. the list is full and which
							   action frees a slot) beats the generic one. */
							showToast(errorMsg, {
								type: 'error',
								announce: !spoken,
							});
						}
					})
					.catch(function (err) {
						const errorMsg = errorText(
							err,
							getI18n(config.i18n, 'saveSearchError', '')
						);
						const spoken = setSearchMessage(
							searchBlock,
							errorMsg,
							'error'
						);
						showToast(errorMsg, {
							type: 'error',
							announce: !spoken,
						});
					});
			},
			{ releaseOnSuccess: true }
		);
	}

	// Save current query.
	saveButtons.forEach(function (button) {
		button.addEventListener('click', function () {
			const searchBlock = button.closest('.dpma-search');
			const input = searchBlock
				? searchBlock.querySelector('.dpma-search-input')
				: null;
			if (!input) {
				return;
			}
			saveQuery(input.value.trim(), searchBlock, button);
		});
	});

	// The no-JS "Save the search" form beside server-rendered results: save the
	// query it names in place instead of posting the page away.
	saveForms.forEach(function (form) {
		form.addEventListener('submit', function (event) {
			const button = form.querySelector('button[type="submit"]');
			const field = form.querySelector('input[name="query"]');
			if (!button || !field) {
				return;
			}
			event.preventDefault();
			saveQuery(field.value.trim(), form.closest('.dpma-search'), button);
		});
	});

	/**
	 * Options for the shared `removeRow()` when a saved-search row goes.
	 *
	 * The clicked remove button lives inside the row, so `removeRow()` moves focus to
	 * a survivor before detaching it (audit 2026-08-12, JS-A-04): the next (else
	 * previous) row's apply control, else — when it was the last row — the
	 * server-rendered empty-state guidance, else the list itself. It announces the
	 * outcome once the row is gone.
	 *
	 * @param {HTMLElement} button - The remove control inside the row going away.
	 * @return {Object} Options for `removeRow()`.
	 */
	function removalOptions(button) {
		const item = button.closest('.dpma-saved-search-item');
		const list = item?.parentElement;
		return {
			rowSelector: '.dpma-saved-search-item',
			focusSelector: '.dpma-saved-search-apply',
			fallback: () => (item && swapInEmptyState(item)) || list,
			announce: getI18n(config.i18n, 'savedSearchRemoved', ''),
		};
	}

	/**
	 * Report a removal that did not happen: the server's own reason when it
	 * gave one, else the generic translated message.
	 *
	 * @param {string} [serverMessage] - The server's message, if any.
	 */
	function showRemoveError(serverMessage) {
		const message =
			serverMessage || getI18n(config.i18n, 'savedSearchRemoveError', '');
		if (message) {
			showToast(message, { type: 'error' });
		}
	}

	// Remove a saved search.
	removeButtons.forEach(function (button) {
		button.addEventListener('click', function (event) {
			const query = button.dataset.query || '';
			if (!query) {
				return;
			}
			// The button submits a no-JS removal form (admin-post.php, with a
			// server-rendered confirm step); here the row is removed in place.
			event.preventDefault();

			const body = new URLSearchParams({
				action: 'dpma_delete_saved_search',
				nonce: config.frontendNonce,
				query,
			});

			// Held busy (aria-disabled, focus stays) while the request runs; a
			// double click returns null and sends nothing. The row goes on
			// success, so the button stays busy; only a failure (false) frees
			// it for a retry.
			runExclusive(button, function () {
				return postFormData(config.ajaxUrl, body)
					.then(function (result) {
						/* Already gone (removed in another tab, or by an earlier
						   request whose answer was lost): the delete is idempotent,
						   so drop the row instead of failing on every retry. */
						if (
							result.success ||
							'saved_search_not_found' === result.data?.code
						) {
							removeRow(
								button.closest('.dpma-saved-search-item'),
								removalOptions(button)
							);
							return true;
						}
						showRemoveError(result.data?.message);
						return false;
					})
					.catch(function (err) {
						showRemoveError(errorText(err, ''));
						return false;
					});
			});
		});
	});

	// Apply a saved query to a search input that shares the page (the
	// configured target, else the hub's search box, else any `[dpma_search]`
	// input). With none on the page the control is a plain link — to the hub
	// (or this page) carrying the query as `?dpma_search=`, which the server
	// renders and `search.js` auto-runs — so it is left to navigate.
	applyButtons.forEach(function (button) {
		button.addEventListener('click', function (event) {
			const query = button.dataset.query || '';
			const targetId = button.dataset.target || '';
			if (!query) {
				return;
			}
			const target = resolveSearchInput(targetId);
			if (!target) {
				return;
			}
			event.preventDefault();
			target.value = query;
			target.dispatchEvent(new Event('input', { bubbles: true }));
			target.focus();
		});
	});
}
