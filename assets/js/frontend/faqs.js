/**
 * FAQ Module.
 *
 * Handles FAQ accordion, search, feedback, and view tracking.
 *
 * @module @dpma/frontend-faqs
 * @package
 */

import {
	announceToScreenReader,
	debounce,
	fillTokens,
	getI18n,
	isBusy,
	meetsMinSearchLength,
	pluralText,
	runExclusive,
	stripActiveContent,
} from 'dpma-utils';
import { fetchJSON, postMultipart } from 'dpma-fetch-helpers';

/**
 * Build the translated "N FAQs found" announcement.
 *
 * One whole-sentence message per plural form the locale has, selected for the
 * count, so a translation controls both the plural form and the word order
 * (JS26-F5-06, F19-03).
 *
 * @param {number} count  - Number of FAQs found.
 * @param {Object} config - Configuration with i18n strings.
 * @return {string} Announcement text.
 */
function faqsFoundMessage(count, config) {
	return fillTokens(
		pluralText(
			config?.i18n?.faqsFoundPlural,
			count,
			'',
			''
		),
		{ count }
	);
}

/**
 * When each FAQ's view beacon was last sent from this page, in ms (performance
 * clock). Module scope: one page, one reader.
 *
 * @type {Map<string, number>}
 */
const lastViewSentAt = new Map();

/**
 * Track FAQ view (increment view count).
 *
 * A re-open inside the server's own throttle window is skipped here: the server
 * would drop it after a full admin-ajax bootstrap, a get_post() and a visibility
 * check. The window is the server's filtered value (`faqViewThrottleSeconds` in
 * the config island), so a re-read after the window still counts exactly as it
 * did. With no value in the island (an older cached page) nothing is deduped on
 * the client and the server stays the sole authority.
 *
 * @param {string} faqId  - FAQ post ID.
 * @param {Object} config - Configuration with ajaxUrl, frontendNonce and
 *                        faqViewThrottleSeconds.
 */
function trackFAQView(faqId, config) {
	if (!config.ajaxUrl) {
		return;
	}

	const windowMs = (Number(config.faqViewThrottleSeconds) || 0) * 1000;
	const now = performance.now();
	const last = lastViewSentAt.get(faqId);
	if (windowMs > 0 && last !== undefined && now - last < windowMs) {
		return;
	}
	lastViewSentAt.set(faqId, now);

	const formData = new FormData();
	formData.append('action', 'dpma_track_faq_view');
	formData.append('faq_id', faqId);
	formData.append('nonce', config.frontendNonce || '');

	postMultipart(config.ajaxUrl, formData).catch(function () {
		/* Silent fail for analytics tracking. postMultipart() additionally
		   rejects on a non-2xx response and on a missing nonce, both of which
		   land here — previously a 500 was silently treated as a send. A send
		   that failed is not a send: forget it so the next open tries again. */
		lastViewSentAt.delete(faqId);
	});
}

/**
 * Submit FAQ or document feedback. The server files it under the post's real type.
 *
 * @param {string}  faqId        - FAQ or document post ID.
 * @param {boolean} isHelpful    - Whether the content was helpful.
 * @param {string}  feedbackText - Optional comment text.
 * @param {Object}  config       - Configuration with ajaxUrl and frontendNonce.
 * @return {Promise<boolean>} Whether the server accepted the feedback; never rejects.
 */
function submitFAQFeedback(faqId, isHelpful, feedbackText, config) {
	if (!config.ajaxUrl) {
		return Promise.resolve(false);
	}

	const formData = new FormData();
	formData.append('action', 'dpma_submit_faq_feedback');
	formData.append('faq_id', faqId);
	formData.append('is_helpful', isHelpful ? '1' : '0');
	formData.append('feedback_text', feedbackText);
	formData.append('nonce', config.frontendNonce || '');

	return postMultipart(config.ajaxUrl, formData)
		.then(function (data) {
			return (
				!!data &&
				typeof data === 'object' &&
				!Array.isArray(data) &&
				data.success === true
			);
		})
		.catch(function () {
			return false;
		});
}

/**
 * Keys that move focus between accordion summaries (`Down`/`Up` are the legacy
 * IE/Edge names). Checked before any sibling scan so ordinary typing in a
 * summary costs nothing.
 */
const NAV_KEYS = new Set([
	'ArrowDown',
	'Down',
	'ArrowUp',
	'Up',
	'Home',
	'End',
]);

/**
 * Initialize FAQ accordion keyboard navigation and view tracking.
 *
 * Both are delegated from the `.dpma-faqs` container rather than bound per
 * item: the list's contents are appended to by lazy load and replaced by server
 * search (and by restoring the original markup), so per-item listeners were
 * lost on every one of those items (JS26-F5-04). Sibling summaries are resolved
 * from the live DOM at event time, never from a list captured at init.
 *
 * @param {Object} config - Configuration with ajaxUrl and frontendNonce.
 */
function initFAQAccordion(config) {
	const faqContainers = document.querySelectorAll('.dpma-faqs');

	faqContainers.forEach(function (container) {
		container.addEventListener('keydown', function (e) {
			if (!NAV_KEYS.has(e.key)) {
				return;
			}

			const summary =
				e.target instanceof Element
					? e.target.closest('.dpma-faq-accordion-summary')
					: null;
			if (!summary) {
				return;
			}

			// Skip items a client-side search is currently hiding.
			const summaries = Array.from(
				container.querySelectorAll('.dpma-faq-accordion-summary')
			).filter(function (el) {
				const item = el.closest('.dpma-faq-accordion-item');
				return ! item || ! item.hidden;
			});
			const index = summaries.indexOf(summary);
			if (index === -1) {
				return;
			}

			let targetSummary = null;

			if (e.key === 'ArrowDown' || e.key === 'Down') {
				e.preventDefault();
				targetSummary = summaries[(index + 1) % summaries.length];
			} else if (e.key === 'ArrowUp' || e.key === 'Up') {
				e.preventDefault();
				targetSummary =
					summaries[(index - 1 + summaries.length) % summaries.length];
			} else if (e.key === 'Home') {
				e.preventDefault();
				targetSummary = summaries[0];
			} else if (e.key === 'End') {
				e.preventDefault();
				targetSummary = summaries[summaries.length - 1];
			}

			if (targetSummary) {
				targetSummary.focus();
			}
		});

		/* `toggle` does not bubble, so a bubbling listener on the container
		   would never see it; the capture phase does reach an ancestor. */
		container.addEventListener(
			'toggle',
			function (e) {
				const item = e.target;
				if (
					item instanceof Element &&
					item.matches('.dpma-faq-accordion-item') &&
					item.open
				) {
					const faqId = item.getAttribute('data-faq-id');
					if (faqId) {
						trackFAQView(faqId, config);
					}
				}
			},
			true
		);
	});
}

/**
 * One state object per `.dpma-faqs` container, shared by server search and lazy
 * load.
 *
 * Both write to the container's `.dpma-faq-list`, and they used to do it with no
 * shared state: a lazy page requested before a search began still landed in the
 * search results (non-matching items beside the matches), advanced the cursor,
 * and was then thrown away by the restore when the box was cleared — so that
 * page never appeared again. The list now has one owner of its mode, and the
 * in-flight lazy request is cancellable by the search that supersedes it.
 *
 *   mode            'browse' (lazy load may append) or 'search' (it may not).
 *   lazyController  AbortController of the in-flight lazy page, or null.
 *   serverQuery     The search the server rendered the list for (from
 *                   data-server-query), adopted on load; '' once the list is the
 *                   unfiltered browse list. Lazy load pages through its matches.
 *   shownQuery      The query the list shows or is being fetched for (seeded from
 *                   serverQuery); '' when the list is not a search's. A search for
 *                   it again sends nothing (S15-04). Cleared when a request fails,
 *                   so the same query can be asked for again.
 *   searchQuery     The live search whose first page has landed and whose cursor
 *                   lazy load now holds; '' until then, and once the box is cleared.
 *                   Lazy load pages through its matches in 'search' mode (S15-02).
 *   reloadBrowse    Set by lazy load: replaces an adopted server search with the
 *                   unfiltered list, which was never on the page (F-S7-01).
 *   adoptSearch     Set by lazy load: hands it a live search's first page so the
 *                   "Load more FAQs" link pages the matches ({query, total, shown}).
 *   restoreBrowseCursor
 *                   Set by lazy load: puts the browse list's cursor back when the
 *                   box is cleared and the browse nodes return.
 *   flush           Set by server search: runs the search for the box now (Enter),
 *                   skipping the debounce.
 *
 * @type {WeakMap<Element, {mode: string, lazyController: (AbortController|null), serverQuery: string, shownQuery: string, searchQuery: string, reloadBrowse: (Function|null), adoptSearch: (Function|null), restoreBrowseCursor: (Function|null), flush: (Function|null)}>}
 */
const listStates = new WeakMap();

/**
 * Get (creating on first use) the shared list state for a container.
 *
 * @param {Element} container - The .dpma-faqs container.
 * @return {{mode: string, lazyController: (AbortController|null), serverQuery: string, shownQuery: string, searchQuery: string, reloadBrowse: (Function|null), adoptSearch: (Function|null), restoreBrowseCursor: (Function|null), flush: (Function|null)}} State.
 */
function getListState(container) {
	let state = listStates.get(container);
	if (!state) {
		const serverQuery = container.getAttribute('data-server-query') || '';
		state = {
			mode: 'browse',
			lazyController: null,
			serverQuery,
			shownQuery: serverQuery,
			searchQuery: '',
			reloadBrowse: null,
			adoptSearch: null,
			restoreBrowseCursor: null,
			flush: null,
		};
		listStates.set(container, state);
	}
	return state;
}

/**
 * Drop this list's search parameter (and its page) from the address bar.
 *
 * Called when the reader clears a search the server rendered, so a reload or a
 * shared link shows the list the reader is now looking at.
 *
 * @param {Element} container - The .dpma-faqs container.
 */
function forgetServerQuery(container) {
	const searchParam = container.getAttribute('data-search-param');
	if (!searchParam || !window.history || !window.history.replaceState) {
		return;
	}
	const url = new URL(window.location.href);
	url.searchParams.delete(searchParam);
	const pageParam = container.getAttribute('data-page-param');
	if (pageParam) {
		url.searchParams.delete(pageParam);
	}
	window.history.replaceState(window.history.state, '', url.toString());
}

/**
 * Initialize FAQ search functionality.
 *
 * For small FAQ sets (≤20, no data-total-count), filters client-side.
 * For large paginated sets, delegates to the REST API.
 *
 * @param {Object} config - Configuration with restUrl and nonce.
 */
function initFAQSearch(config) {
	const searchInputs = document.querySelectorAll('.dpma-faq-search-input');

	searchInputs.forEach(function (input) {
		const container = input.closest('.dpma-faqs');
		if (!container) {
			return;
		}

		const isSearchOnly =
			container.getAttribute('data-search-only') === 'true';
		const totalCount = parseInt(
			container.getAttribute('data-total-count') || '0',
			10
		);
		const useServerSearch = totalCount > 0;

		/* The box is a GET form for readers without JavaScript (F-S7-01). Here
		   the search runs in place as the reader types, so the submit (Enter)
		   stays on the page and runs the search now. A server search owns that
		   (it skips the debounce and sends nothing for the query already shown);
		   the in-page filter re-runs on an input event. */
		const form = input.closest('form');
		if (form) {
			form.addEventListener('submit', function (event) {
				event.preventDefault();
				const state = listStates.get(container);
				if (state && state.flush) {
					state.flush();
					return;
				}
				input.dispatchEvent(new Event('input'));
			});
		}

		/* From here the module owns the list: search-only hides it until a
		   search, and the no-JS submit button is not shown. */
		container.classList.add('dpma-faqs--enhanced');

		if (useServerSearch) {
			initServerSearch(input, container, isSearchOnly, config);
		} else {
			initClientSearch(input, container, isSearchOnly, config);
		}
	});
}

/**
 * Client-side FAQ search for small sets.
 *
 * @param {HTMLInputElement} input        - Search input element.
 * @param {HTMLElement}      container    - The .dpma-faqs container.
 * @param {boolean}          isSearchOnly - Whether FAQs are hidden until searched.
 * @param {Object}           config       - Configuration with i18n strings.
 */
/* FAQ item containers. The feedback buttons, textarea and Send button inside an
   item also carry data-faq-id, so a bare [data-faq-id] query over-matches: it
   would hide a reader's rating controls during search and over-count loaded
   items for load-more. */
const FAQ_ITEM_SELECTOR =
	'.dpma-faq-accordion-item[data-faq-id], .dpma-faq-list-item[data-faq-id], .dpma-faq-grid-item[data-faq-id]';

function initClientSearch(input, container, isSearchOnly, config) {
	const faqItems = container.querySelectorAll(FAQ_ITEM_SELECTOR);

	/* Item text is server-rendered and static on this path, so it is read once
	   here rather than re-read from the DOM on every keystroke — which is what
	   interleaved reads with the display writes in the loop below. */
	const searchable = Array.from(faqItems).map(function (item) {
		const questionEl = item.querySelector(
			'.dpma-faq-question, .dpma-faq-question-text'
		);
		const answerEl = item.querySelector('.dpma-faq-answer');

		return (
			(questionEl ? questionEl.textContent : '') +
			' ' +
			(answerEl ? answerEl.textContent : '')
		).toLowerCase();
	});

	/* Only the announcement is debounced, never the filtering: the filter is a
	   handful of `hidden` toggles and must stay instant, but announceToScreenReader()
	   clears the live region and re-schedules the text on a 50 ms timer, so
	   announcing per keystroke queues one overlapping message per character —
	   the screen reader then chatters or drops the final, correct count
	   (JS-A-07). 300 ms matches the server-search sibling below. */
	const announceCount = debounce(function (visibleCount) {
		announceToScreenReader(faqsFoundMessage(visibleCount, config));
	}, 300);
	/* The server-rendered "No results found." line, shared with the server
	   search path and the no-JS search (F-S7-07): shown while a query matches
	   nothing, hidden otherwise. */
	const noResultsEl = container.querySelector(':scope > .dpma-no-faqs');

	function filter() {
		const query = input.value.toLowerCase().trim();

		if (noResultsEl) {
			noResultsEl.hidden = true;
		}

		if (isSearchOnly && query.length > 0) {
			container.classList.add('dpma-search-active');
		} else if (isSearchOnly && query.length === 0) {
			container.classList.remove('dpma-search-active');
		}

		if (query === '') {
			// Otherwise a count queued before the box was cleared still fires.
			announceCount.cancel();
			if (!isSearchOnly) {
				faqItems.forEach(function (item) {
					item.hidden = false;
				});
			}
			if (container.hasAttribute('data-server-query')) {
				container.removeAttribute('data-server-query');
				forgetServerQuery(container);
			}
			return;
		}

		let visibleCount = 0;

		faqItems.forEach(function (item, i) {
			const isMatch = searchable[i].includes(query);
			item.hidden = ! isMatch;
			if (isMatch) {
				visibleCount++;
			}
		});

		if (noResultsEl) {
			noResultsEl.hidden = visibleCount !== 0;
		}

		return visibleCount;
	}

	input.addEventListener('input', function () {
		const visibleCount = filter();
		if (typeof visibleCount === 'number') {
			announceCount(visibleCount);
		}
	});

	/* The server rendered a search (a no-JS submit, or a shared link): the
	   items it did not match arrive hidden and the box holds the query. Adopt
	   that state as it is; the next keystroke filters in the page. */
	if (isSearchOnly && input.value.trim() !== '') {
		container.classList.add('dpma-search-active');
	}
}

/**
 * Server-side FAQ search for large paginated sets.
 *
 * @param {HTMLInputElement} input        - Search input element.
 * @param {HTMLElement}      container    - The .dpma-faqs container.
 * @param {boolean}          isSearchOnly - Whether FAQs are hidden until searched.
 * @param {Object}           config       - Configuration with restUrl and nonce.
 */
function initServerSearch(input, container, isSearchOnly, config) {
	const faqList = container.querySelector('.dpma-faq-list');
	const loadMoreEl = container.querySelector('.dpma-faq-load-more');
	const restUrl = container.getAttribute('data-rest-url');
	const category = container.getAttribute('data-category') || '';
	const style = container.getAttribute('data-style') || 'accordion';
	const headingLevel = container.getAttribute('data-heading-level') || 'h3';
	const listState = getListState(container);
	/* The list's own page size and sort, which the "Load more FAQs" link pages
	   with: the search is paged and ordered the same way. */
	const perPage = Math.max(
		parseInt(container.getAttribute('data-per-page') || '20', 10) || 20,
		1
	);
	const orderby = container.getAttribute('data-orderby') || 'order';
	const order = container.getAttribute('data-order') || 'ASC';
	let debounceTimer = null;
	/* The browse list's own nodes, held while a search shows its results.
	   Nodes, not an HTML string: re-parsing the markup on restore built new
	   `<details open>` elements, whose `toggle` re-counted a view of every FAQ
	   the reader had open, and it lost embed and form state. Re-inserting the
	   same elements fires no toggle and keeps that state. */
	let savedNodes = null;
	/* One in-flight search per container. The debounce only cancels the pending
	   timer, never a request already sent, so without this a response for a
	   superseded query (or one that lands after the box was cleared) would
	   overwrite the newer list (JS26-F5-02). */
	let searchController = null;
	let errorEl = null;
	const noResultsEl = container.querySelector(':scope > .dpma-no-faqs');

	/* A search the server rendered (F-S7-01) is adopted as it stands: the box
	   already holds its query and the list its matches. */
	if (isSearchOnly && listState.serverQuery !== '') {
		container.classList.add('dpma-search-active');
	}

	function showSearchError(message) {
		if (!faqList) {
			return;
		}
		if (!errorEl) {
			errorEl = document.createElement('p');
			errorEl.className = 'dpma-faq-search-error';
			faqList.insertAdjacentElement('beforebegin', errorEl);
		}
		errorEl.textContent = message;
		announceToScreenReader(message);
	}

	/**
	 * Search for a query, now: the list becomes the search's and its first page
	 * is requested.
	 *
	 * @param {string} query - Trimmed query at or above the search floor.
	 */
	function runSearch(query) {
		/* The list is the search's now. Cancel a lazy page still in flight:
		   it belongs to the browse list and must neither land among the
		   results nor advance the cursor. The previous search's cursor stops
		   paging until this one's first page has landed. */
		listState.mode = 'search';
		listState.searchQuery = '';
		listState.shownQuery = query;
		if (listState.lazyController) {
			listState.lazyController.abort();
			listState.lazyController = null;
		}

		/* Keep the browse list's nodes on first search; the results
		   replaceChildren() below detaches them without discarding them.
		   An adopted server search is not the browse list, so it is not
		   kept: clearing the box reloads the browse list instead. */
		if (savedNodes === null && faqList && listState.serverQuery === '') {
			savedNodes = Array.from(faqList.childNodes);
		}

		// The "Load more FAQs" control pages the list; it returns with the results.
		if (loadMoreEl) {
			loadMoreEl.hidden = true;
		}

		const url = new URL(restUrl, window.location.origin);
		url.searchParams.set('search', query);
		/* One page, in the list's own sort, as the "Load more FAQs" link pages
		   it: a larger page rendered up to 100 items per query and stopped there,
		   and a different sort would repeat or skip FAQs between its pages. */
		url.searchParams.set('per_page', String(perPage));
		url.searchParams.set('orderby', orderby);
		url.searchParams.set('order', order);
		url.searchParams.set('style', style);
		url.searchParams.set('heading_level', headingLevel);
		/* `faqs` is the items, `total` and `pages` size the paging. Core's
		   _fields filter matches top-level keys and object keys, never the
		   members of a list: a nested path such as `faqs.html` returns `faqs` as
		   [] (F-S10-01). Name it whole. */
		url.searchParams.set('_fields', 'faqs,total,pages');
		/* Only each item's `html` is used: the html view skips the rest. */
		url.searchParams.set('view', 'html');
		if (category) {
			url.searchParams.set('category', category);
		}

		const controller = new AbortController();
		searchController = controller;

		/* A request that gave no list leaves the previous one in place, so the
		   query is not "shown": asking for it again (Enter) must send it. */
		function forgetShown() {
			if (listState.shownQuery === query) {
				listState.shownQuery = '';
			}
		}

		fetchJSON(url.toString(), {
			nonce: config.nonce,
			signal: controller.signal,
		})
			.then(function (data) {
				if (controller.signal.aborted) {
					return;
				}
				if (!faqList || !data || !Array.isArray(data.faqs)) {
					forgetShown();
					return;
				}
				faqList.replaceChildren(...buildFaqItems(data.faqs));
				// The one empty-state line, as on the client path (F-S7-07).
				if (noResultsEl) {
					noResultsEl.hidden = data.faqs.length !== 0;
				}

				/* The route's total is the matches the viewer can see (the SQL
				   visibility gate), not this page's length. */
				const pages = parseInt(data.pages, 10) || 1;
				const total = Math.max(
					parseInt(data.total, 10) || 0,
					data.faqs.length
				);
				const shown = pages <= 1 ? total : data.faqs.length;
				if (listState.adoptSearch) {
					listState.adoptSearch({ query, total, shown });
				}

				announceToScreenReader(
					faqsFoundMessage(data.faqs.length === 0 ? 0 : total, config)
				);
			})
			.catch(function () {
				// A superseded query or a cleared box aborts its own request:
				// expected, not a failure.
				if (!controller.signal.aborted) {
					forgetShown();
					// Leave the list untouched, but say so: it may still be the
					// previous query's results, which would otherwise read as
					// the answer to this one (JS26-F5-14). Shown for sighted
					// readers and announced for screen readers.
					showSearchError(getI18n(config?.i18n, 'searchFailed', ''));
				}
			});
	}

	/**
	 * React to the box: restore the browse list below the search floor, do
	 * nothing for the query already shown, otherwise search (after the debounce,
	 * or at once for Enter).
	 *
	 * @param {boolean} immediate - Skip the debounce.
	 */
	function handleQueryChange(immediate) {
		const query = input.value.trim();
		/* A query below the shared floor sends no request: it matches most of
		   the corpus and would cost a server render of a page of items per
		   keystroke. It is handled like a cleared box, so the browse list comes
		   back rather than the previous query's results lingering under an input
		   that no longer says so. */
		const searchable = meetsMinSearchLength(query);

		clearTimeout(debounceTimer);

		/* The list already shows this query, or its request is in flight (Enter
		   on a finished search, or typing back to it inside the debounce): leave
		   the list, an open FAQ and the request alone. */
		if (searchable && query === listState.shownQuery) {
			return;
		}

		if (errorEl) {
			errorEl.textContent = '';
		}
		if (noResultsEl) {
			noResultsEl.hidden = true;
		}
		if (searchController) {
			searchController.abort();
			searchController = null;
			/* That request was for shownQuery and will never render: typing back
			   to it must search again, not take the early return above. */
			listState.shownQuery = '';
		}

		if (isSearchOnly && searchable) {
			container.classList.add('dpma-search-active');
		} else if (isSearchOnly) {
			container.classList.remove('dpma-search-active');
		}

		if (!searchable) {
			listState.shownQuery = '';
			listState.searchQuery = '';
			// Put the browse list's own nodes back.
			if (savedNodes !== null && faqList) {
				faqList.replaceChildren(...savedNodes);
				savedNodes = null;
			}
			if (loadMoreEl) {
				loadMoreEl.hidden = false;
			}
			/* The list came from a server-rendered search, so the unfiltered
			   list was never on the page: lazy load fetches it afresh. */
			if (listState.serverQuery !== '') {
				listState.serverQuery = '';
				container.removeAttribute('data-server-query');
				forgetServerQuery(container);
				listState.mode = 'browse';
				if (listState.reloadBrowse) {
					listState.reloadBrowse();
				}
				return;
			}
			/* Hand the list back to lazy load, at the cursor it held. A page the
			   search cancelled is not lost: the "Load more FAQs" link still
			   points at it. */
			listState.mode = 'browse';
			if (listState.restoreBrowseCursor) {
				listState.restoreBrowseCursor();
			}
			return;
		}

		if (immediate) {
			runSearch(query);
			return;
		}
		debounceTimer = setTimeout(function () {
			runSearch(query);
		}, 300);
	}

	input.addEventListener('input', function () {
		handleQueryChange(false);
	});
	listState.flush = function () {
		handleQueryChange(true);
	};
}

/**
 * Turn a REST /faqs response into the DOM nodes for its items.
 *
 * Each FAQ's `html` is the item exactly as the server renders it for the
 * shortcode (same PHP renderer): question, answer, source link and the
 * "Was this helpful?" widget. The item template therefore lives in one place;
 * a JS-side copy drifted from it once already and lost the widget (JS26-F5-05).
 *
 * Trust boundary: `html` comes from our own REST route, built by
 * Shortcodes::render_faq_item_html(). Every dynamic value is escaped there and
 * the answer goes through wp_kses() on one of two branches: an open answer with
 * FAQ_Answer_Html's allowlist (post tags plus allow-listed-host iframes), a
 * password-locked answer (core's password form) with `dpma_kses_allowed()`.
 * Those server allowlists are the first barrier;
 * stripActiveContent() is the second, applied here so a gap in the first cannot
 * become script in the visitor's browser. The HTML is parsed with DOMParser
 * rather than assigned to innerHTML: the parsed document is inert, so nothing in
 * it runs or loads until the nodes are adopted. It is hardened while still
 * inert, once per parse, before any node is adopted.
 *
 * @param {Array} faqs - `faqs` array from the REST response.
 * @return {Node[]} Item elements, in order. FAQs without `html` are skipped.
 */
function buildFaqItems(faqs) {
	/* One parse for the whole response, not one document per item. Each item is
	   wrapped in a sentinel element so a malformed item cannot run into its
	   neighbour, and so the per-item id rewrite below keeps its per-item scope. */
	const markup = faqs
		.filter(function (faq) {
			return faq && typeof faq.html === 'string' && faq.html !== '';
		})
		.map(function (faq) {
			return '<div data-dpma-faq-chunk>' + faq.html + '</div>';
		})
		.join('');
	if (markup === '') {
		return [];
	}

	const doc = new DOMParser().parseFromString(markup, 'text/html');
	stripActiveContent(doc.body);
	const nodes = [];

	Array.from(doc.body.children).forEach(function (chunk) {
		/* A chunk's children are the item roots. Anything else at the top level
		   (an item that closed its own wrapper early) is kept as an item rather
		   than dropped. */
		const roots = chunk.hasAttribute('data-dpma-faq-chunk')
			? Array.from(chunk.children)
			: [chunk];
		roots.forEach(function (node) {
			uniquifyItemIds(node);
			nodes.push(document.adoptNode(node));
		});
	});

	return nodes;
}

/**
 * Attributes whose value is one or more ids (space-separated) of elements in
 * the same item.
 */
const ID_LIST_ATTRIBUTES = [
	'aria-controls',
	'aria-labelledby',
	'aria-describedby',
	'aria-owns',
	'aria-details',
	'aria-errormessage',
	'aria-activedescendant',
	'for',
	'headers',
];

/** Page-wide counter for the per-item id suffix; module scope, never reset. */
let itemIdSequence = 0;

/**
 * Give every id inside a REST-rendered FAQ item a page-unique value.
 *
 * The server mints these ids with wp_unique_id(), whose counter restarts in
 * every REST request, and the payload is object-cached, so the same FAQ loaded
 * into two blocks (or onto page 1 of one block and a lazy-loaded page of
 * another) arrives with identical ids. aria-controls / aria-labelledby / the
 * label `for` would then resolve to the first match on the page. This is the
 * only place that knows the whole page, so each adopted item is re-keyed with
 * a suffix from a page-wide counter and every reference to those ids inside the
 * item is rewritten to match.
 *
 * @param {Element} item - Item root, still inert (not yet adopted).
 */
function uniquifyItemIds(item) {
	const withIds = Array.from(item.querySelectorAll('[id]'));
	if (item.id) {
		withIds.unshift(item);
	}
	if (withIds.length === 0) {
		return;
	}

	itemIdSequence += 1;
	const suffix = '-r' + itemIdSequence;
	const renamed = new Map();

	withIds.forEach(function (el) {
		const next = el.id + suffix;
		renamed.set(el.id, next);
		el.id = next;
	});

	const referrers = [item, ...item.querySelectorAll('*')];
	referrers.forEach(function (el) {
		ID_LIST_ATTRIBUTES.forEach(function (attr) {
			const value = el.getAttribute(attr);
			if (!value) {
				return;
			}
			el.setAttribute(
				attr,
				value
					.split(/\s+/)
					.map(function (token) {
						return renamed.get(token) || token;
					})
					.join(' ')
			);
		});

		const href = el.localName === 'a' ? el.getAttribute('href') : null;
		if (href && href.charAt(0) === '#' && renamed.has(href.slice(1))) {
			el.setAttribute('href', '#' + renamed.get(href.slice(1)));
		}
	});
}

/**
 * Enhance the "Load more FAQs" link: load the next page in place.
 *
 * The link is the server's own route to the next page (F-S6-18) and stays the
 * control (F-S7-08): a click fetches that page through REST, appends it, points
 * the link at the page after (or removes it after the last one) and moves focus
 * to the first new FAQ. Pages load when the reader asks for them, never on
 * scroll.
 *
 * @param {Object} config - Configuration with nonce and i18n strings.
 */
function initLazyLoad(config) {
	const containers = document.querySelectorAll(
		'.dpma-faqs[data-total-count]'
	);

	containers.forEach(function (container) {
		const region = container.querySelector('.dpma-faq-load-more');
		const faqList = container.querySelector('.dpma-faq-list');
		if (!region || !faqList) {
			return;
		}

		const listState = getListState(container);
		const browseTotal = parseInt(
			container.getAttribute('data-total-count') || '0',
			10
		);
		/* An adopted server search (F-S7-01) pages through its matches. */
		let totalCount =
			listState.serverQuery !== ''
				? parseInt(
						container.getAttribute('data-server-total') || '0',
						10
				  )
				: browseTotal;

		/* The link may have brought the reader here with several pages already
		   rendered; carry on from the last of them. */
		let currentPage =
			parseInt(container.getAttribute('data-current-page') || '1', 10) ||
			1;
		let loadedCount = faqList.querySelectorAll(FAQ_ITEM_SELECTOR).length;
		let loading = false;
		/* The browse list's cursor, held while a live search owns it: the search
		   pages its own matches from page 1, and clearing the box puts the
		   browse list back where it was. Null when the browse list holds it. */
		let browseCursor = null;

		const restUrl = container.getAttribute('data-rest-url');
		const category = container.getAttribute('data-category') || '';
		const style = container.getAttribute('data-style') || 'accordion';
		const headingLevel =
			container.getAttribute('data-heading-level') || 'h3';
		const orderby = container.getAttribute('data-orderby') || 'order';
		const order = container.getAttribute('data-order') || 'ASC';
		const perPage = parseInt(
			container.getAttribute('data-per-page') || '20',
			10
		);
		const pageParam = container.getAttribute('data-page-param') || '';
		const searchParam = container.getAttribute('data-search-param') || '';
		const listKey = container.getAttribute('data-list-key') || '';
		const statusEl = region.querySelector('.dpma-faq-load-status');
		let link = region.querySelector('.dpma-faq-load-more-link');
		/* Visible failure text beside the link (F-S7-06). Not a live region:
		   the status line announces the failure, this shows it. */
		let errorEl = null;

		/**
		 * Show or clear the failure state: the visible message beside the link,
		 * and the link's label, "Retry loading FAQs" after a failure.
		 *
		 * @param {string} message - Failure text, or '' to clear.
		 */
		function setLoadError(message) {
			if (message !== '' && !errorEl) {
				errorEl = document.createElement('p');
				errorEl.className = 'dpma-faq-load-error';
				region.insertBefore(errorEl, link);
			}
			if (errorEl) {
				errorEl.textContent = message;
				errorEl.hidden = message === '';
			}
			if (link) {
				link.textContent = getI18n(
					config?.i18n,
					message === '' ? 'faqLoadMore' : 'faqLoadRetry',
					link.textContent
				);
			}
		}

		/**
		 * The search the list is paged through: the live search whose first page
		 * has landed ('' until then) in 'search' mode, else the search the server
		 * rendered, else none (the browse list).
		 *
		 * @return {string} Query.
		 */
		function activeQuery() {
			return listState.mode === 'search'
				? listState.searchQuery
				: listState.serverQuery;
		}

		/**
		 * The no-JS URL of a page of this list, as the server builds it.
		 *
		 * @param {number} page - Page number.
		 * @return {string} URL.
		 */
		function pageHref(page) {
			const url = new URL(link ? link.href : window.location.href);
			if (pageParam) {
				url.searchParams.set(pageParam, String(page));
			}
			if (searchParam) {
				const query = activeQuery();
				if (query !== '') {
					url.searchParams.set(searchParam, query);
				} else {
					url.searchParams.delete(searchParam);
				}
			}
			if (listKey) {
				url.hash = listKey + '-p' + page;
			}
			return url.toString();
		}

		/* Point the link at the page after the last one shown, creating it
		   when a reloaded list needs one, or remove it once all are shown. */
		function syncLink() {
			if (loadedCount >= totalCount) {
				if (link) {
					link.remove();
					link = null;
				}
				return;
			}
			if (!link) {
				link = document.createElement('a');
				link.className = 'dpma-faq-load-more-link';
				link.textContent = getI18n(config?.i18n, 'faqLoadMore', '');
				link.href = window.location.href;
				region.appendChild(link);
			}
			link.href = pageHref(currentPage + 1);
		}

		/**
		 * Report a page that did not arrive: announce it, keep the link as the
		 * control and relabel it to retry.
		 */
		function reportLoadFailure() {
			const failure = getI18n(config?.i18n, 'error', '');
			if (statusEl) {
				statusEl.textContent = failure;
			} else {
				announceToScreenReader(failure);
			}
			syncLink();
			setLoadError(failure);
		}

		/**
		 * Fetch the next page and append it.
		 *
		 * @param {boolean} moveFocus - Move focus to the first new FAQ.
		 * @return {Promise<boolean>} Whether a page was added.
		 */
		function loadMore(moveFocus) {
			const mode = listState.mode;
			const query = activeQuery();
			/* A live search pages its own matches, but only once its first page
			   has landed (searchQuery); until then there is nothing to page. */
			if (loading || (mode === 'search' && query === '')) {
				return Promise.resolve(false);
			}
			loading = true;
			/* The cursor only advances once the page has actually arrived: moving
			   it first meant a failed page 2 was skipped for good and the next
			   request asked for page 3. */
			const nextPage = currentPage + 1;

			/* The status line is the load-more region's one live region: it
			   reports progress and failure alike. Emptied as each request
			   starts, so a repeated failure is a change and is announced again
			   rather than swallowed as identical text. */
			if (statusEl) {
				statusEl.textContent = '';
			}

			const url = new URL(restUrl, window.location.origin);
			url.searchParams.set('page', String(nextPage));
			url.searchParams.set('per_page', String(perPage));
			url.searchParams.set('orderby', orderby);
			url.searchParams.set('order', order);
			url.searchParams.set('style', style);
			url.searchParams.set('heading_level', headingLevel);
			// The items and the page count, `faqs` whole (see the search request).
			url.searchParams.set('_fields', 'faqs,pages');
			url.searchParams.set('view', 'html');
			if (category) {
				url.searchParams.set('category', category);
			}
			if (query !== '') {
				url.searchParams.set('search', query);
			}

			const controller = new AbortController();
			listState.lazyController = controller;

			return fetchJSON(url.toString(), {
				nonce: config.nonce,
				signal: controller.signal,
			})
				.then(function (data) {
					if (listState.lazyController === controller) {
						listState.lazyController = null;
					}
					loading = false;
					/* A search took the list over (or replaced the search it pages)
					   while this page was in flight: drop the page and leave the
					   cursor where it was; the link is there to ask for it again
					   once the browse list is back. */
					if (
						controller.signal.aborted ||
						listState.mode !== mode ||
						activeQuery() !== query
					) {
						return false;
					}
					if (!data || !Array.isArray(data.faqs)) {
						reportLoadFailure();
						return false;
					}
					/* An empty page ends the list only past the server's page
					   count (items removed since the page was built). Within it,
					   the page went missing: a failure with the retry, not a list
					   silently cut short (F-S10-02). */
					if (data.faqs.length === 0) {
						if (!(nextPage > data.pages)) {
							reportLoadFailure();
							return false;
						}
						loadedCount = totalCount;
						syncLink();
						return false;
					}

					/* The list ends at its total (LEAD-9): the shortcode's `limit`,
					   or the per-render cap, set data-total-count, but the route
					   pages the whole library. A page is trimmed to what is left,
					   and nothing is added once the total is shown. */
					const remaining = Math.max(totalCount - loadedCount, 0);
					if (remaining === 0) {
						loadedCount = totalCount;
						syncLink();
						return false;
					}
					const pageFaqs = data.faqs.slice(0, remaining);

					const items = buildFaqItems(pageFaqs);
					faqList.append(...items);
					setLoadError('');

					currentPage = nextPage;
					loadedCount += pageFaqs.length;
					if (currentPage >= data.pages) {
						loadedCount = Math.max(loadedCount, totalCount);
					}
					syncLink();

					// The form follows the total, as in "3 of 1 FAQ".
					if (statusEl) {
						statusEl.textContent = fillTokens(
							pluralText(
								config?.i18n?.faqsLoadedPlural,
								totalCount,
								'',
								''
							),
							{
								shown: Math.min(loadedCount, totalCount),
								total: totalCount,
							}
						);
					}

					/* The link the reader activated has moved on, or is gone after
					   the last page: take focus to the first FAQ that arrived. */
					const first = items.find(function (node) {
						return node instanceof Element;
					});
					if (moveFocus && first) {
						const target =
							first.querySelector('.dpma-faq-accordion-summary') ||
							first;
						if (target === first) {
							first.setAttribute('tabindex', '-1');
						}
						target.focus();
					}
					return true;
				})
				.catch(function () {
					if (listState.lazyController === controller) {
						listState.lazyController = null;
					}
					loading = false;
					// Cancelled by a search: expected, not a failure to report.
					if (controller.signal.aborted) {
						return false;
					}
					reportLoadFailure();
					return false;
				});
		}

		/* The link survives a reloaded list (syncLink() may recreate it), so
		   the click is delegated from the region. */
		region.addEventListener('click', function (event) {
			const target =
				event.target instanceof Element
					? event.target.closest('.dpma-faq-load-more-link')
					: null;
			if (!target) {
				return;
			}
			event.preventDefault();
			runExclusive(
				target,
				function () {
					return loadMore(true);
				},
				{ releaseOnSuccess: true }
			);
		});

		/* Called by server search when the reader clears a search the server
		   rendered: the list held only its matches, so the unfiltered list is
		   loaded from its first page. */
		listState.reloadBrowse = function () {
			if (listState.lazyController) {
				listState.lazyController.abort();
				listState.lazyController = null;
			}
			faqList.replaceChildren();
			currentPage = 0;
			loadedCount = 0;
			totalCount = browseTotal;
			browseCursor = null;
			listState.searchQuery = '';
			loading = false;
			loadMore(false);
		};

		/* Called by server search with a live search's first page: the link now
		   pages the matches, from page 2, under the search's own total. The
		   browse cursor is kept (once) for when the box is cleared. A search
		   over an adopted server search keeps none: that list's browse cursor
		   was never on the page, and clearing reloads it. */
		listState.adoptSearch = function (search) {
			if (browseCursor === null && listState.serverQuery === '') {
				browseCursor = { currentPage, loadedCount, totalCount };
			}
			listState.searchQuery = search.query;
			totalCount = search.total;
			currentPage = 1;
			loadedCount = search.shown;
			loading = false;
			if (statusEl) {
				statusEl.textContent = '';
			}
			setLoadError('');
			region.hidden = false;
			syncLink();
		};

		/* Called by server search when the box is cleared and the browse list's
		   nodes are back: the cursor goes back with them. */
		listState.restoreBrowseCursor = function () {
			if (browseCursor === null) {
				return;
			}
			currentPage = browseCursor.currentPage;
			loadedCount = browseCursor.loadedCount;
			totalCount = browseCursor.totalCount;
			browseCursor = null;
			if (statusEl) {
				statusEl.textContent = '';
			}
			setLoadError('');
			syncLink();
		};

		syncLink();
	});
}

/**
 * Show the thank-you state and hide buttons.
 *
 * @param {HTMLElement} feedbackSection - The .dpma-faq-feedback container.
 * @param {Object}      config          - Configuration with i18n strings.
 */
function showFeedbackSuccess(feedbackSection, config) {
	const thanksMessage = feedbackSection.querySelector(
		'.dpma-faq-feedback-thanks'
	);

	/* The thanks line shows at once in the cell the buttons were in, and the
	   buttons and comment form leave the page without giving up their space
	   (visibility, in the stylesheet), so nothing below the widget moves. */
	if (thanksMessage) {
		thanksMessage.hidden = false;
	}
	feedbackSection.classList.add('dpma-faq-feedback-done');

	if (thanksMessage) {
		/* The vote button that holds focus has just been hidden, which would
		   drop focus to <body>. Hand it to the confirmation instead; moving focus
		   there is what announces it, so the live region is only the fallback
		   (JS26-F5-09). */
		thanksMessage.setAttribute('tabindex', '-1');
		thanksMessage.focus();
	} else {
		announceToScreenReader(
			config?.i18n?.faqFeedbackThanksSr || ''
		);
	}
}

let feedbackDelegationBound = false;

/**
 * Initialize FAQ feedback buttons via a single delegated click listener.
 *
 * Event delegation: one document-level listener handles every feedback button
 * (vote + submit), including FAQs added later by lazy load — O(1) listeners
 * instead of one per button.
 *
 * @param {Object} config - Configuration with ajaxUrl and frontendNonce.
 */
function initFAQFeedback(config) {
	if (feedbackDelegationBound) {
		return;
	}
	feedbackDelegationBound = true;

	/* The widget is a real form that posts to admin-post.php for readers
	   without JavaScript. Here the module owns the submission, so the native
	   post is cancelled and the same request goes through admin-ajax. */
	document.addEventListener('click', function (event) {
		if (!(event.target instanceof Element)) {
			return;
		}
		const voteBtn = event.target.closest('.dpma-faq-feedback-btn');
		if (voteBtn) {
			event.preventDefault();
			handleFeedbackVote(voteBtn, config);
			return;
		}
		const submitBtn = event.target.closest('.dpma-faq-feedback-submit');
		if (submitBtn) {
			event.preventDefault();
			handleFeedbackSubmit(submitBtn, config);
		}
	});

	// Any other way the form could submit (none today) stays on this page too.
	document.addEventListener('submit', function (event) {
		if (
			event.target instanceof Element &&
			event.target.matches('form.dpma-faq-feedback')
		) {
			event.preventDefault();
		}
	});
}

/**
 * Handle a helpful / not-helpful vote button click.
 *
 * @param {HTMLElement} button - The clicked feedback button.
 * @param {Object}      config - Configuration with ajaxUrl and frontendNonce.
 */
function handleFeedbackVote(button, config) {
	const faqId = button.getAttribute('data-faq-id');
	const isHelpful = button.getAttribute('data-helpful') === '1';

	/* A vote in flight holds every vote button busy (aria-disabled, so the
	   focused one keeps focus); the other answer cannot be given meanwhile. */
	if (!faqId || isBusy(button)) {
		return;
	}

	const feedbackSection = button.closest('.dpma-faq-feedback');
	const allButtons = Array.from(
		feedbackSection.querySelectorAll('.dpma-faq-feedback-btn')
	);

	if (isHelpful) {
		// "Yes" — submit immediately with no comment. Busy until it lands; on
		// success the buttons stay busy and are hidden by the thank-you state.
		runExclusive(allButtons, function () {
			return submitFAQFeedback(faqId, true, '', config).then(
				function (success) {
					if (success) {
						showFeedbackSuccess(feedbackSection, config);
						return true;
					}
					announceToScreenReader(
						getI18n(config?.i18n, 'faqFeedbackError', '')
					);
					return false;
				}
			);
		});
	} else {
		// "No" — show comment textarea.
		const commentBlock = feedbackSection.querySelector(
			'.dpma-faq-feedback-comment'
		);
		if (commentBlock) {
			commentBlock.hidden = false;
			const textarea = commentBlock.querySelector('.dpma-faq-feedback-text');
			/* Expose the disclosure state on the button that reveals the block.
			   The block carries no id in the markup, so one is derived from the
			   textarea's page-unique id. */
			if (textarea && textarea.id && !commentBlock.id) {
				commentBlock.id = textarea.id + '-block';
			}
			if (commentBlock.id) {
				button.setAttribute('aria-controls', commentBlock.id);
			}
			button.setAttribute('aria-expanded', 'true');
			if (textarea) {
				textarea.focus();
			}
		}
	}
}

/**
 * Handle a "Send Feedback" comment submit button click.
 *
 * @param {HTMLElement} submitBtn - The clicked submit button.
 * @param {Object}      config    - Configuration with ajaxUrl and frontendNonce.
 */
function handleFeedbackSubmit(submitBtn, config) {
	const faqId = submitBtn.getAttribute('data-faq-id');
	if (!faqId) {
		return;
	}

	const feedbackSection = submitBtn.closest('.dpma-faq-feedback');
	const textarea = feedbackSection.querySelector('.dpma-faq-feedback-text');
	const feedbackText = textarea ? textarea.value.trim() : '';
	const allButtons = Array.from(
		feedbackSection.querySelectorAll('.dpma-faq-feedback-btn')
	);

	// Busy until it lands (aria-disabled: Send keeps focus); released on failure.
	runExclusive([...allButtons, submitBtn], function () {
		return submitFAQFeedback(faqId, false, feedbackText, config).then(
			function (success) {
				if (success) {
					showFeedbackSuccess(feedbackSection, config);
					return true;
				}
				announceToScreenReader(
					getI18n(config?.i18n, 'faqFeedbackError', '')
				);
				return false;
			}
		);
	});
}

/**
 * Initialize all FAQ functionality.
 *
 * @param {Object} config - Configuration with ajaxUrl and frontendNonce.
 */
export function initFAQs(config) {
	initFAQAccordion(config);
	initFAQSearch(config);
	initFAQFeedback(config);
	initLazyLoad(config);
}
