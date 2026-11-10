/**
 * FAQ source picker: a title search over the bounded "Related Document" list.
 *
 * The server renders a <select> holding the first documents by title, and prints
 * this module's config island only when that list was cut. This adds a search box
 * that replaces the list with matches from `dpma_search_faq_sources` (20 per
 * request), so a document past the cut can be chosen. Without this script the
 * bounded list is the whole control and a <noscript> note says so.
 *
 * The same control as the hub-page picker in settings-fields.js. The <select>
 * stays the submitted control and the document chosen stays in it while results
 * change, so a search never clears the selection. The search box has no `name`,
 * so it is never submitted. Titles are written with textContent.
 *
 * @module dpma-faq-source-picker
 * @package
 */

import { getConfig } from 'dpma-config';
import { fetchJSON } from 'dpma-fetch-helpers';
import { debounce } from 'dpma-utils';

const CONFIG_ID = 'dpma-faq-source-picker-config';
const SELECT_ID = '_dpma_faq_source_document_id';
const SEARCH_DEBOUNCE_MS = 250;

function makeOption(value, label, selected) {
	const opt = document.createElement('option');
	opt.value = String(value);
	opt.textContent = label;
	opt.selected = selected;
	return opt;
}

function initPicker(select, config) {
	const i18n = config.i18n || {};

	const input = document.createElement('input');
	input.type = 'search';
	input.id = select.id + '-search';
	input.className = 'widefat';
	input.autocomplete = 'off';
	input.placeholder = i18n.placeholder || '';

	// A visible label names the box, as on the hub-page picker (F-S5-06).
	const label = document.createElement('label');
	label.htmlFor = input.id;
	label.textContent = i18n.label || '';

	const status = document.createElement('p');
	status.id = select.id + '-search-status';
	status.className = 'description';
	status.setAttribute('role', 'status');
	status.textContent = i18n.first || '';
	input.setAttribute('aria-describedby', status.id);

	/* The search comes first, so the select keeps its own label directly above it. */
	const field = select.closest('.dpma-source-field');
	const selectLabel = field.querySelector('label[for="' + select.id + '"]');
	field.insertBefore(label, selectLabel);
	field.insertBefore(input, selectLabel);
	select.after(status);

	/* "Only the first N are listed" stops being true once the search can reach
	   the rest; the status line says what the list holds now. */
	const hint = field.querySelector('.dpma-source-list-truncated');
	if (hint) {
		hint.hidden = true;
	}

	// The server-rendered list, put back when the search box is cleared.
	const initialOptions = Array.from(select.options).map(function (opt) {
		return { value: opt.value, label: opt.text };
	});
	let controller = null;

	function setStatus(message) {
		status.textContent = message;
	}

	/* Replace the list, keeping the current choice selected so a search never
	   changes what will be saved. */
	function showOptions(entries) {
		const current = select.value;
		const currentLabel = select.selectedOptions[0]
			? select.selectedOptions[0].text
			: '';
		const fragment = document.createDocumentFragment();
		fragment.appendChild(
			makeOption('0', initialOptions[0].label, '0' === current)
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
			setStatus(i18n.first || '');
			return;
		}

		const request = new AbortController();
		controller = request;
		setStatus(i18n.searching || '');

		const params = new URLSearchParams({
			action: config.action,
			search: term,
			nonce: config.nonce,
		});

		/* fetchJSON() rejects on a non-2xx status (an expired nonce answers 403),
		   on a non-object body and on its deadline, so every failure reaches the
		   single catch handler below. */
		fetchJSON(config.ajaxUrl + '?' + params.toString(), {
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
					throw new Error('Document search was not successful');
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
					setStatus(
						(body.data.has_more ? i18n.narrow : i18n.none) || ''
					);
				} else if (body.data.has_more) {
					setStatus(i18n.more || '');
				} else {
					setStatus(i18n.matches || '');
				}
			})
			.catch(function () {
				// An aborted (superseded) request must not touch the list.
				if (request !== controller) {
					return;
				}
				controller = null;
				setStatus(i18n.failed || '');
			});
	}

	const debouncedSearch = debounce(function () {
		search(input.value.trim());
	}, SEARCH_DEBOUNCE_MS);
	input.addEventListener('input', debouncedSearch);

	// Enter in the search box must not submit the post form.
	input.addEventListener('keydown', function (event) {
		if ('Enter' === event.key) {
			event.preventDefault();
			debouncedSearch.cancel();
			search(input.value.trim());
		}
	});
}

/* The island is the feature gate: getConfig() answers {} for a missing island,
   so presence is tested explicitly. It prints only for a cut list. */
const select = document.getElementById(SELECT_ID);
if (select && document.getElementById(CONFIG_ID)) {
	const config = getConfig(CONFIG_ID);
	if (config.ajaxUrl && config.action && config.nonce) {
		initPicker(select, config);
	}
}
