/**
 * Search Module.
 *
 * Debounced real-time search with caching, AbortController, and REST API integration.
 *
 * @module @dpma/frontend-search
 * @package
 */

import {
	announceToScreenReader,
	fillTokens,
	meetsMinSearchLength,
	pluralText,
	runExclusive,
	safeHref,
} from 'dpma-utils';
import { getCache, setCache } from 'dpma-search-cache';
import { failureKind, fetchJSON, restEndpoint } from 'dpma-fetch-helpers';
import { replaceAndRestore } from 'dpma-dom-update';
import {
	createHighlightedFragment,
	derivePortalUrl,
	renderResultItems,
	resultHref,
} from 'dpma-search-render';

/**
 * State attribute search.js sets on a results container while its panel floats
 * over the page (frontend.css keys the positioning on it).
 *
 * @type {string}
 */
const FLOAT_ATTR = 'data-dpma-float';

/**
 * Containers whose NEXT render must hand keyboard focus back, because the user
 * activated a control inside them (Load more, a "Did you mean" suggestion).
 *
 * A flag rather than a read of `document.activeElement` at render time: the
 * Load More button is disabled the moment it is pressed, and some browsers move
 * focus off a control that becomes disabled — so by the time the response
 * arrives there may be nothing left to read. Consumed (deleted) by the render
 * that honours it, so a typed query never has focus pulled out of the input.
 *
 * @type {WeakMap<HTMLElement, boolean>}
 */
const pendingFocus = new WeakMap();

/**
 * Portal base URL per results container (from the form's
 * `data-dpma-portal-base`). Read at RENDER time so each result link is built
 * with its final portal href, rather than rewritten by a click handler.
 *
 * @type {WeakMap<HTMLElement, string>}
 */
const portalBases = new WeakMap();

/**
 * How many results this module has rendered into each results container —
 * the `shownSoFar` a Load more request continues from.
 *
 * Module state, not a count of `.dpma-search-result-item` nodes: the container
 * can hold result items this module did not render, so count what this module
 * rendered, not the DOM. A DOM count overstated what the search had shown and
 * skewed both the "Showing X of Y" line and the next page's offset (F-S7-05).
 *
 * @type {WeakMap<HTMLElement, number>}
 */
const shownCounts = new WeakMap();

/**
 * Resolve a focus target inside a results container, falling back to the
 * container itself so focus always lands on the thing that changed.
 *
 * @param {HTMLElement} container - The results container.
 * @param {string}      selector  - Preferred target.
 * @return {HTMLElement} The element to focus.
 */
function focusTargetOrContainer(container, selector) {
	const target = container.querySelector(selector);
	if (target) {
		return target;
	}
	// A programmatic-focus target needs tabindex="-1".
	if (!container.hasAttribute('tabindex')) {
		container.setAttribute('tabindex', '-1');
	}
	return container;
}

/**
 * Build a DocumentFragment containing skeleton placeholder elements.
 *
 * @param {number} count   - Number of skeleton items to render.
 * @param {string} [label] - Translated accessible name for the list.
 * @return {DocumentFragment} Fragment containing the skeleton list.
 */
function buildSkeletonFragment(count, label) {
	const list = document.createElement('div');
	list.className = 'dpma-search-results-list';
	list.setAttribute('role', 'list');
	// No empty aria-label: skip the attribute when the island carries no label.
	if (label) {
		list.setAttribute('aria-label', label);
	}

	for (let i = 0; i < count; i++) {
		const item = document.createElement('div');
		item.className = 'dpma-skeleton-result';
		item.setAttribute('role', 'listitem');
		item.setAttribute('aria-hidden', 'true');

		const title = document.createElement('div');
		title.className = 'dpma-skeleton dpma-skeleton-title';

		const textLong = document.createElement('div');
		textLong.className =
			'dpma-skeleton dpma-skeleton-text dpma-skeleton-text--long';

		const textMedium = document.createElement('div');
		textMedium.className =
			'dpma-skeleton dpma-skeleton-text dpma-skeleton-text--medium';

		item.appendChild(title);
		item.appendChild(textLong);
		item.appendChild(textMedium);
		list.appendChild(item);
	}

	const fragment = document.createDocumentFragment();
	fragment.appendChild(list);
	return fragment;
}

/**
 * Render search results into a container using DOM APIs.
 *
 * @param {Object}      data      - Search results data.
 * @param {HTMLElement} container - Container element.
 * @param {string}      query     - The original search query (for highlighting).
 * @param {Object}      i18n      - Frontend i18n strings. Passed in, never read
 *                                from `data`: `data` is what the search cache
 *                                stores, and the bag is the same for every entry.
 */
function renderSearchResults(data, container, query, i18n = {}) {
	const fragment = document.createDocumentFragment();

	/* Swap through replaceAndRestore(): replaceChildren() destroys the focused
	   control (a "Did you mean" suggestion), and focus falls to <body> so the
	   next Tab starts at the top of the page (JS26-F6-04). Focus is only moved
	   when the user activated a control in the container; a typed query keeps
	   focus in the input. */
	const wantsFocus = pendingFocus.delete(container);
	const commit = function (selector) {
		replaceAndRestore(container, fragment, {
			focusTarget: wantsFocus
				? function (c) {
						return focusTargetOrContainer(c, selector);
				  }
				: undefined,
		});
	};

	if (!data.results || data.results.length === 0) {
		const noResultsP = document.createElement('p');
		noResultsP.className = 'dpma-no-results';
		noResultsP.textContent =
			i18n.noResultsTryDifferent || '';
		fragment.appendChild(noResultsP);
		const noResultsCut = buildSimilarityTruncatedEl(data, i18n);
		if (noResultsCut) {
			fragment.appendChild(noResultsCut);
		}

		// A4: "Did you mean…" suggestions.
		if (data.suggestions && data.suggestions.length > 0) {
			fragment.appendChild(buildSuggestionsEl(data.suggestions, i18n));
		}

		shownCounts.set(container, 0);
		commit('.dpma-suggestion-btn');
		return;
	}

	// A3: fuzzy match notice.
	if (data.fuzzyMatch) {
		const fuzzyP = document.createElement('p');
		fuzzyP.className = 'dpma-fuzzy-match-notice';
		fuzzyP.setAttribute('role', 'status');
		fuzzyP.textContent =
			i18n.fuzzyMatchNotice || '';
		fragment.appendChild(fuzzyP);
	}

	const resultsList = document.createElement('div');
	resultsList.className = 'dpma-search-results-list';
	resultsList.setAttribute('role', 'list');
	resultsList.setAttribute(
		'aria-label',
		i18n.searchResultsLabel || ''
	);
	resultsList.appendChild(
		renderResultItems(data.results, {
			query,
			portalBase: portalBases.get(container),
		})
	);
	fragment.appendChild(resultsList);
	const resultsCut = buildSimilarityTruncatedEl(data, i18n);
	if (resultsCut) {
		fragment.appendChild(resultsCut);
	}

	// Show result count summary and "Load More" when more pages exist.
	const totalResults = data.total || data.results.length;
	const currentPage = data.currentPage || 1;
	const totalPages = data.pages || 1;

	fragment.appendChild(
		buildPaginationEl(
			data.results.length,
			totalResults,
			currentPage,
			totalPages,
			i18n
		)
	);

	// A4: Show suggestions even with sparse results.
	if (data.suggestions && data.suggestions.length > 0) {
		fragment.appendChild(buildSuggestionsEl(data.suggestions, i18n));
	}

	shownCounts.set(container, data.results.length);
	commit('.dpma-search-result-title');

	// The form comes from the island's plural table: "{count} results found"
	// with 1 reads "1 results found", and plural rules differ per locale (some
	// have three to six forms), so the server ships every form its locale has
	// and pluralText() selects one for the count.
	announceToScreenReader(
		fillTokens(
			pluralText(
				i18n.resultsFoundPlural,
				totalResults,
				'',
				''
			),
			{ count: totalResults }
		)
	);
}

/**
 * The hint shown when the similarity search compared only the newest documents
 * (`similarityTruncated`, O-6): a "no results" or a short list on a very large
 * library must not read as "no other document is similar".
 *
 * @param {Object} data - Search response data.
 * @param {Object} i18n - Frontend i18n strings.
 * @return {HTMLElement|null} The notice, or null when the search was not cut short.
 */
function buildSimilarityTruncatedEl(data, i18n) {
	if (
		!data ||
		true !== data.similarityTruncated ||
		!i18n.similarityTruncatedNotice
	) {
		return null;
	}
	const note = document.createElement('p');
	note.className = 'dpma-similarity-truncated-notice';
	note.setAttribute('role', 'status');
	note.textContent = i18n.similarityTruncatedNotice;
	return note;
}

/**
 * Build a suggestions region element.
 *
 * @param {Array}  suggestions - Suggestion strings.
 * @param {Object} i18n        - i18n strings.
 * @return {HTMLElement} Suggestions region div.
 */
function buildSuggestionsEl(suggestions, i18n) {
	const suggestDiv = document.createElement('div');
	suggestDiv.className = 'dpma-search-suggestions';
	suggestDiv.setAttribute('role', 'region');
	suggestDiv.setAttribute(
		'aria-label',
		i18n.searchSuggestionsLabel || ''
	);

	const label = document.createElement('p');
	label.className = 'dpma-search-suggestions__label';
	label.textContent = i18n.didYouMean || '';
	suggestDiv.appendChild(label);

	const list = document.createElement('ul');
	list.className = 'dpma-search-suggestions__list';
	suggestions.forEach(function (suggestion) {
		const li = document.createElement('li');
		const btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'dpma-suggestion-btn';
		btn.textContent = suggestion;
		li.appendChild(btn);
		list.appendChild(li);
	});
	suggestDiv.appendChild(list);
	return suggestDiv;
}

/**
 * Build a pagination section element.
 *
 * @param {number} shown       - Number of results currently shown.
 * @param {number} total       - Total results available.
 * @param {number} currentPage - Current page number.
 * @param {number} totalPages  - Total pages available.
 * @param {Object} i18n        - i18n strings.
 * @return {HTMLElement} Pagination div.
 */
function buildPaginationEl(shown, total, currentPage, totalPages, i18n) {
	const paginationDiv = document.createElement('div');
	paginationDiv.className = 'dpma-search-pagination';

	const countP = document.createElement('p');
	countP.className = 'dpma-search-results-count';
	// No aria-live here or on the results container: each render and each
	// Load more is announced once, by its caller, through
	// announceToScreenReader(). A second live channel made screen readers
	// re-read the whole list on every render (F-S7-03).
	// The form follows the total ("Showing 3 of 1 result" would be wrong).
	countP.textContent = fillTokens(
		pluralText(
			i18n.showingXofYPlural,
			total,
			'',
			''
		),
		{ shown, total }
	);
	paginationDiv.appendChild(countP);

	if (currentPage < totalPages) {
		const loadMoreBtn = document.createElement('button');
		loadMoreBtn.type = 'button';
		loadMoreBtn.className = 'dpma-load-more-btn';
		loadMoreBtn.dataset.page = String(currentPage + 1);
		loadMoreBtn.textContent = i18n.loadMore || '';
		paginationDiv.appendChild(loadMoreBtn);
	}

	return paginationDiv;
}

/**
 * Append additional page results to existing container using DOM APIs.
 *
 * @param {Object}      data       - Search results data for the new page.
 * @param {HTMLElement} container  - Container element.
 * @param {string}      query      - The original search query.
 * @param {number}      totalShown - Total items now shown.
 * @param {Object}      i18n       - Frontend i18n strings (see renderSearchResults()).
 */
function appendSearchResults(data, container, query, totalShown, i18n = {}) {
	// The module's own list is a direct child of the container; any other list
	// sits deeper and must never receive these.
	const list = container.querySelector(
		':scope > .dpma-search-results-list'
	);
	const items = renderResultItems(data.results, {
		query,
		portalBase: portalBases.get(container),
	});
	const firstNewLink = items.querySelector('a');

	const totalResults = data.total || totalShown;
	const currentPage = data.currentPage || 1;
	const totalPages = data.pages || 1;
	const wantsFocus = pendingFocus.delete(container);

	/* The pagination block is REPLACED, and it holds the Load More button the
	   keyboard user just pressed — so the swap goes through replaceAndRestore()
	   and focus moves to the first newly appended result, where reading
	   continues (JS26-F6-04). Without it focus drops to <body>. */
	replaceAndRestore(
		container,
		function () {
			if (list) {
				list.appendChild(items);
				shownCounts.set(container, totalShown);
			}
			const paginationEl = container.querySelector(
				'.dpma-search-pagination'
			);
			if (paginationEl) {
				paginationEl.replaceWith(
					buildPaginationEl(
						totalShown,
						totalResults,
						currentPage,
						totalPages,
						i18n
					)
				);
			}
		},
		{
			focusTarget: wantsFocus
				? function (c) {
						return firstNewLink && firstNewLink.isConnected
							? firstNewLink
							: focusTargetOrContainer(c, '.dpma-load-more-btn');
				  }
				: undefined,
		}
	);

	announceToScreenReader(
		fillTokens(
			pluralText(
				i18n.moreResultsLoadedPlural,
				data.results.length,
				'',
				''
			),
			{ count: data.results.length }
		)
	);
}

/**
 * Announce a completed results render.
 *
 * The search module's own post-render bookkeeping (clearing the busy and
 * hidden states of the container) listens for `dpma:search-results-rendered`
 * — see onResultsRendered(). The event carries the container alone: anything
 * else a listener needs (the query, the rendered list and its links) is on the
 * page. Listeners never modify the rendered list.
 *
 * @param {HTMLElement} resultsContainer - Container the results rendered into.
 */
function announceResultsRendered(resultsContainer) {
	document.dispatchEvent(
		new CustomEvent('dpma:search-results-rendered', {
			detail: { resultsContainer },
		})
	);
}

/**
 * `dpma:search-results-rendered` — the render is complete: the container is
 * no longer busy, and is shown.
 *
 * @param {CustomEvent} event - Render event.
 */
function onResultsRendered(event) {
	const container = event && event.detail && event.detail.resultsContainer;
	if (container) {
		container.removeAttribute('aria-busy');
		container.removeAttribute('hidden');
	}
}

document.addEventListener('dpma:search-results-rendered', onResultsRendered);

/**
 * Perform AJAX search with caching and abort support.
 *
 * Renders the results, then announces the render via
 * dpma:search-results-rendered.
 *
 * @param {string}      query            - The search query.
 * @param {HTMLElement} resultsContainer - Container for results.
 * @param {Function}    setController    - Callback that registers this search's abort controller.
 * @param {Object}      config           - Configuration with restUrl and nonce.
 * @param {number}      page             - Page to fetch (default 1).
 * @param {number}      shownSoFar       - Items already rendered (for append mode).
 * @param {string}      tagScope         - Optional comma-separated tag slugs to scope the REST search to.
 * @param {string}      typeScope        - Optional comma-separated doc type slugs (e.g. "guide").
 * @return {Promise<boolean|undefined>} Resolves false when the request failed
 *                                      (not when it was superseded), so a caller
 *                                      holding a control busy can free it for a
 *                                      retry; any other outcome resolves to
 *                                      undefined.
 */
async function performSearch(
	query,
	resultsContainer,
	setController,
	config,
	page,
	shownSoFar,
	tagScope,
	typeScope
) {
	if (!config.restUrl) {
		return false;
	}

	page = page || 1;
	shownSoFar = shownSoFar || 0;

	/* A search this module runs floats its results over the page, so the
	   skeleton and a short response resize the panel rather than the content
	   below it. Marked here, before the cache leg, so a cached render floats
	   too. The server-rendered
	   ?dpma_search= region is never marked until the visitor searches again. */
	if (resultsContainer && page === 1) {
		resultsContainer.setAttribute(FLOAT_ATTR, '');
	}

	/* One supersession model for the whole search, cache leg included: the
	   controller is registered BEFORE the first await, so a newer keystroke (or
	   the query dropping below the minimum) aborts a search still reading the
	   cache, not only one already on the network. Registered only after the
	   cache miss, a slow IndexedDB read let "policy" render its cached results
	   under an input that had since been cleared to "p" (F-S7-04). Every render
	   and announcement below checks it first. */
	const controller = new AbortController();
	if (typeof setController === 'function') {
		setController(controller);
	}

	// Cache suffix includes tag + type scope so scoped and unscoped results
	// never collide in the client-side cache.
	const cacheSuffix = [
		tagScope ? 'tag:' + tagScope : '',
		typeScope ? 'type:' + typeScope : '',
	]
		.filter(Boolean)
		.join('|');

	// Only use cache for page 1 (initial search).
	if (page === 1) {
		const cached = await getCache(query, cacheSuffix);
		if (controller.signal.aborted) {
			return;
		}
		if (cached) {
			if (resultsContainer) {
				renderSearchResults(
					cached,
					resultsContainer,
					query,
					config.i18n || {}
				);
			}

			// Same render announcement as a network response (it also
			// completes the render — onResultsRendered()).
			announceResultsRendered(resultsContainer);
			return;
		}
	}

	// D6: Show skeleton placeholders while loading (page 1 only). A "load
	// more" fetch (page 2+) keeps the rendered results in place and marks the
	// region busy; the pressed button carries its own disabled "Loading…" state
	// (set by the click handler, restored on error, replaced on success).
	if (page === 1 && resultsContainer) {
		// Through the primitive: if a suggestion button had focus, it is
		// destroyed here, and focus must land on the container, not <body>.
		replaceAndRestore(
			resultsContainer,
			buildSkeletonFragment(
				3,
				config.i18n && config.i18n.loadingResults
			)
		);
		resultsContainer.removeAttribute('hidden');
		resultsContainer.setAttribute('aria-busy', 'true');
	} else if (resultsContainer) {
		resultsContainer.setAttribute('aria-busy', 'true');
	}

	const searchParams = {
		q: query,
		per_page: 20,
		page,
	};
	if (tagScope) {
		searchParams.tag = tagScope;
	}
	if (typeScope) {
		searchParams.type = typeScope;
	}

	// Built by the shared helper, not concatenated: under plain permalinks the
	// base is `…/?rest_route=/`, and appending `dpma/v1/search?q=…` to it puts
	// the query INSIDE the route, which 404s every search (JS26-F6-01).
	const url = restEndpoint(config.restUrl, 'dpma/v1/search', searchParams);

	/* fetchJSON(), not a bare fetch(): this request used to have an
	   AbortController that fired only on supersession, so a hung upstream or a
	   captive portal left the skeleton rendered with aria-busy="true" forever and
	   Load More disabled on "Loading…" (JS26-F6-03). The helper composes OUR
	   signal (supersession → AbortError, ignored below) with its own deadline
	   (→ TimeoutError, shown as the generic error), sends the nonce, rejects a
	   non-2xx status with `error.status` set (the RF-07 401 branch relies on it)
	   and rejects a body that is not a JSON object. */
	return fetchJSON(url, { nonce: config.nonce, signal: controller.signal })
		.then(function (data) {
			// Superseded after the body arrived: a newer search owns the
			// container now.
			if (controller.signal.aborted) {
				return;
			}
			// fetchJSON() guarantees a JSON object; the field every renderer
			// iterates is validated here, so a malformed body fails once, as a
			// search error, rather than by accident inside a render (JS26-F6-24).
			if (!Array.isArray(data.results)) {
				throw new Error(
					(config.i18n && config.i18n.searchFailed) || ''
				);
			}
			if (page === 1) {
				setCache(query, data, cacheSuffix);
			}

			if (resultsContainer) {
				if (page > 1 && shownSoFar > 0) {
					appendSearchResults(
						data,
						resultsContainer,
						query,
						shownSoFar + data.results.length,
						config.i18n || {}
					);
				} else {
					renderSearchResults(
						data,
						resultsContainer,
						query,
						config.i18n || {}
					);
				}
			}

			// Completes the render (busy/hidden state — onResultsRendered()).
			announceResultsRendered(resultsContainer);
		})
		.catch(function (error) {
			const kind = failureKind(error);
			if ('aborted' === kind || controller.signal.aborted) {
				return;
			}
			// RF-07: the secure default (dpma_rest_allow_anonymous=false)
			// correctly 401s an anonymous request — but the generic error
			// message left the visitor with no next step. Show a distinct
			// "log in to search" message + link instead.
			const isLoginRequired = 'auth' === kind;
			// A refused nonce (a page left open past its lifetime) cannot be
			// retried: say to reload, not "try again" (F-S8-07).
			let errorMessage = (config.i18n && config.i18n.error) || '';
			if (isLoginRequired) {
				errorMessage =
					(config.i18n && config.i18n.loginRequired) || '';
			} else if ('session' === kind && config.i18n?.sessionExpired) {
				errorMessage = config.i18n.sessionExpired;
			}
			if (resultsContainer) {
				resultsContainer.removeAttribute('aria-busy');
				const wantsFocus = pendingFocus.delete(resultsContainer);
				if (page === 1) {
					const errP = document.createElement('p');
					errP.className = 'dpma-no-results';
					errP.textContent = errorMessage;
					// An unlabelled link would be an empty control: no label, no link.
					if (
						isLoginRequired &&
						config.loginUrl &&
						config.i18n?.logIn
					) {
						errP.appendChild(document.createTextNode(' '));
						const loginLink = document.createElement('a');
						loginLink.className = 'dpma-search-login-link';
						loginLink.href = safeHref(config.loginUrl);
						loginLink.textContent = config.i18n.logIn;
						errP.appendChild(loginLink);
					}
					replaceAndRestore(resultsContainer, errP, {
						focusTarget: wantsFocus
							? function (c) {
									return focusTargetOrContainer(
										c,
										'.dpma-search-login-link'
									);
							  }
							: undefined,
					});
				} else {
					// Failed "Load More" — restore the button so the user can
					// retry instead of leaving it stuck disabled on "Loading…".
					const loadMoreBtn = resultsContainer.querySelector(
						'.dpma-load-more-btn'
					);
					if (loadMoreBtn) {
						// Still held busy: returning false below is what frees it
						// (runExclusive() in the Load More click handler).
						if (config.i18n?.loadMore) {
							loadMoreBtn.textContent = config.i18n.loadMore;
						}
						if (wantsFocus) {
							loadMoreBtn.focus();
						}
					}
				}
				resultsContainer.removeAttribute('hidden');
			}
			announceToScreenReader(errorMessage, 'assertive');
			return false;
		});
}

/**
 * Adopt a results region the server already rendered for `?dpma_search=`.
 *
 * A submitted search box reloads the page with `?dpma_search=` when this module
 * is not running, and the server renders the results into the region
 * (Search_Results, which runs the same REST route). When the module IS running
 * on such a page (a deep link, the saved-search fallback), fetching again would
 * repeat the search, wipe the rendered results under the reader and announce
 * them a second time. So the module takes over what is there instead:
 *
 * - highlights the query in each title and excerpt (the server prints plain text);
 * - swaps the server's "Load more" link for the module's button, and the "Did
 *   you mean" links for its suggestion buttons, so both act in place;
 * - records how many results are shown, so Load more continues from the right
 *   page (the server renders whole pages of the same size the module requests);
 * - completes the render with `dpma:search-results-rendered`, as a fetched
 *   render does.
 *
 * Nothing is announced: the results are part of the page that loaded, not a
 * change to it.
 *
 * @param {HTMLElement} container - Results region carrying `data-dpma-server-*`.
 * @param {string}      query     - The search the region shows.
 * @param {Object}      config    - Configuration with i18n.
 */
function adoptServerResults(container, query, config) {
	const i18n = config.i18n || {};
	const data = container.dataset;
	const shown = parseInt(data.dpmaServerShown, 10) || 0;
	const total = parseInt(data.dpmaServerTotal, 10) || shown;
	const currentPage = parseInt(data.dpmaServerPage, 10) || 1;
	const totalPages = parseInt(data.dpmaServerPages, 10) || 1;
	const items = container.querySelectorAll(
		':scope > .dpma-search-results-list > .dpma-search-result-item'
	);

	replaceAndRestore(container, function () {
		items.forEach(function (item) {
			item
				.querySelectorAll(
					'.dpma-search-result-title, .dpma-search-result-excerpt'
				)
				.forEach(function (el) {
					el.replaceChildren(
						createHighlightedFragment(el.textContent, query)
					);
				});
		});

		const pagination = container.querySelector(
			':scope > .dpma-search-pagination'
		);
		if (pagination) {
			pagination.replaceWith(
				buildPaginationEl(shown, total, currentPage, totalPages, i18n)
			);
		}

		const suggestions = container.querySelector(
			':scope > .dpma-search-suggestions'
		);
		if (suggestions) {
			const words = Array.prototype.map
				.call(
					suggestions.querySelectorAll('.dpma-suggestion-btn'),
					function (el) {
						return el.textContent.trim();
					}
				)
				.filter(Boolean);
			if (words.length) {
				suggestions.replaceWith(buildSuggestionsEl(words, i18n));
			}
		}

		// The region is the module's from here on; stale server state must not
		// be mistaken for the next render's.
		delete data.dpmaServerQuery;
		delete data.dpmaServerShown;
		delete data.dpmaServerTotal;
		delete data.dpmaServerPage;
		delete data.dpmaServerPages;
	});

	shownCounts.set(container, shown);

	announceResultsRendered(container);
}

/**
 * Let the notice's info popover close like one: Escape (focus back on its
 * toggle) or a click anywhere outside it. Without this script it is still a
 * plain `<details>` that opens and closes from its own line.
 *
 * @param {HTMLFormElement} form - Search form that may carry the notice.
 */
function initNoticeToggle(form) {
	const details = form.querySelector('.dpma-search-notice__details');
	if (!details) {
		return;
	}

	details.addEventListener('keydown', function (e) {
		if (e.key === 'Escape' && details.open) {
			// Claimed, so the results panel's own Escape (initFloatingResults)
			// leaves the results open on the keypress that closed this popover.
			e.preventDefault();
			details.open = false;
			details.querySelector('summary').focus();
		}
	});

	document.addEventListener('click', function (e) {
		if (details.open && !details.contains(e.target)) {
			details.open = false;
		}
	});
}

/**
 * Make a floating results panel dismissible.
 *
 * The panel (frontend.css, `[data-dpma-float]`) overlays the page below the
 * search box, so it closes on Escape (focus returns to the input when it was
 * inside the panel; the typed text is kept), on a click outside the search
 * block, and when focus moves out of the block. A panel that is not floating
 * (the server-rendered `?dpma_search=` region, or no script) is never touched.
 *
 * @param {HTMLFormElement}  form             - The search form.
 * @param {HTMLInputElement} input            - The form's search input.
 * @param {?HTMLElement}     resultsContainer - The results panel, if any.
 * @param {Function}         onClose          - Cancels the pending timer, the request in flight and the displayed query.
 */
function initFloatingResults(form, input, resultsContainer, onClose) {
	const block = form.parentElement;
	if (!block || !resultsContainer) {
		return;
	}

	function isOpen() {
		return (
			resultsContainer.hasAttribute(FLOAT_ATTR) &&
			!resultsContainer.hasAttribute('hidden')
		);
	}

	function close() {
		onClose();
		pendingFocus.delete(resultsContainer);
		resultsContainer.removeAttribute('aria-busy');
		resultsContainer.setAttribute('hidden', '');
	}

	block.addEventListener('keydown', function (e) {
		if ('Escape' !== e.key || e.defaultPrevented || !isOpen()) {
			return;
		}
		// Chrome clears a type=search field on Escape: keep what was typed.
		e.preventDefault();
		if (resultsContainer.contains(resultsContainer.ownerDocument.activeElement)) {
			input.focus();
		}
		close();
	});

	document.addEventListener('click', function (e) {
		if (isOpen() && !e.composedPath().includes(block)) {
			close();
		}
	});

	block.addEventListener('focusout', function (e) {
		// A null relatedTarget is a re-render or the window losing focus, not
		// focus travelling to another control.
		if (isOpen() && e.relatedTarget && !block.contains(e.relatedTarget)) {
			close();
		}
	});
}

/**
 * Initialize search with debounced AJAX and caching.
 *
 * @param {Object} config - Configuration with restUrl and nonce.
 */
export function initSearch(config) {
	const searchForms = document.querySelectorAll('.dpma-search-form');

	searchForms.forEach(function (form) {
		const input = form.querySelector('.dpma-search-input');

		if (!input) {
			return;
		}

		const resultsContainer = form.parentElement.querySelector(
			'.dpma-search-results'
		);

		initNoticeToggle(form);

		// Tag scope: comma-separated tag slugs read from the form's data attribute.
		// When present, every REST search call from this form is constrained to
		// docs carrying ALL the listed tags (AND). Set by [dpma_hub tag="…"] or
		// [dpma_search tag="…"] on the server side (data-dpma-tag attribute).
		const tagScope = form.dataset.dpmaTag || '';

		// Type scope: comma-separated document type slugs (e.g. "guide").
		// Set by the portal search box so results are constrained to the
		// Document Hub-enabled types and don't include policies/procedures.
		const typeScope = form.dataset.dpmaType || '';

		// Portal base URL: when set, search result links are rewritten to
		// the portal format (/guides/doc-slug/) so users stay in the portal
		// context rather than landing on the standard document permalink.
		const portalBase = form.dataset.dpmaPortalBase || '';

		let debounceTimer;
		let lastQuery = '';
		let abortController = null;

		function abortActiveSearch() {
			if (abortController) {
				abortController.abort();
			}
		}

		/* The controller callback every performSearch() call below passes:
		   registering a search aborts the one it replaces, so supersession is
		   owned by construction rather than by each call site remembering to
		   abort first. Load more and the deep-link search used to omit the abort,
		   so a slow page-2 response could append old-query rows under a newer
		   query (F-S8-06). */
		function supersede(controller) {
			abortActiveSearch();
			abortController = controller;
		}

		/* Floating results (see FLOAT_ATTR) cover whatever sits below the search
		   box, so the panel must be dismissible and must not stay up over the
		   control that keyboard focus moves to. It closes on Escape, a click
		   outside the search block, and focus leaving the block (a Tab past the
		   last result lands on a control the panel would hide: WCAG 2.4.11).
		   Closing aborts the search in flight and forgets the displayed query,
		   so the same text searched again reopens the panel. */
		initFloatingResults(form, input, resultsContainer, function () {
			clearTimeout(debounceTimer);
			abortActiveSearch();
			lastQuery = '';
		});

		input.addEventListener('input', function () {
			clearTimeout(debounceTimer);
			if (resultsContainer) {
				pendingFocus.delete(resultsContainer);
			}

			const query = input.value.trim();

			if (!meetsMinSearchLength(query)) {
				/* Below the minimum the results are hidden, so two things must
				   follow (JS26-F6-05). (a) Abort anything in flight: otherwise
				   "policy" -> backspace to "p" lets the old request resolve and
				   re-reveal "policy" results under an input reading "p". (b)
				   Forget the displayed query: `lastQuery` means "what the container
				   currently shows", and it now shows nothing — left set, retyping
				   "licy" hit the `query === lastQuery` early return below and left
				   valid results hidden. */
				abortActiveSearch();
				lastQuery = '';
				if (resultsContainer) {
					resultsContainer.removeAttribute('aria-busy');
					resultsContainer.setAttribute('hidden', '');
				}
				return;
			}

			/* The query the container already shows (or is loading): nothing to
			   do, and nothing to abort. Aborting here, before this early return,
			   cancelled the search `lastQuery` still names, so typing "x" and
			   Backspacing inside the debounce left the skeleton (or the Load More
			   button's "Loading…") up with no request to replace it. */
			if (query === lastQuery) {
				return;
			}

			/* No abort here: the search this one replaces is aborted by
			   supersede() the moment the timer below runs performSearch(), which
			   registers its controller before its first await. Until then the old
			   response may still land and is replaced 350 ms later. */
			debounceTimer = setTimeout(function () {
				lastQuery = query;
				performSearch(
					query,
					resultsContainer,
					supersede,
					config,
					1,
					0,
					tagScope,
					typeScope
				);
			}, 350);
		});

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			clearTimeout(debounceTimer);
			if (resultsContainer) {
				pendingFocus.delete(resultsContainer);
			}

			const query = input.value.trim();
			if (query.length >= 1) {
				lastQuery = query;
				performSearch(
					query,
					resultsContainer,
					supersede,
					config,
					1,
					0,
					tagScope,
					typeScope
				);
			}
		});

		// Delegate "Load More" and "Did you mean" clicks from the results
		// container.
		if (resultsContainer) {
			portalBases.set(resultsContainer, portalBase);
			resultsContainer.addEventListener('click', function (e) {
				/* Links rendered with a portal base already point at the portal
				   URL and carry data-dpma-portal-resolved, so nothing is
				   intercepted for them. This fallback exists only for result
				   links in the container that were not resolved against the
				   portal base — and it steps aside for modifier / non-primary
				   clicks so "open in new tab" keeps working (JS26-F6-13). */
				if (portalBase && !e.defaultPrevented && 0 === e.button) {
					const resultLink = e.target.closest(
						'a.dpma-search-result-title:not([data-dpma-portal-resolved])'
					);
					if (
						resultLink &&
						!(e.metaKey || e.ctrlKey || e.shiftKey || e.altKey)
					) {
						const target = derivePortalUrl(
							resultLink.href,
							portalBase
						);
						if (target) {
							e.preventDefault();
							window.location.href = resultHref(target, lastQuery);
							return;
						}
					}
				}

				// Load More button.
				const loadMoreBtn = e.target.closest('.dpma-load-more-btn');
				if (loadMoreBtn) {
					e.preventDefault();
					const nextPage = parseInt(
						loadMoreBtn.getAttribute('data-page'),
						10
					);
					if (!nextPage || !lastQuery) {
						return;
					}
					const shownItems = shownCounts.get(resultsContainer) || 0;
					// Held busy (aria-disabled, focus stays) until the page lands: a
					// repeat click returns null and fetches nothing. A render replaces
					// the button; a failed request resolves false and frees it.
					runExclusive(loadMoreBtn, function () {
						// The user is on this button: hand focus back after the render.
						pendingFocus.set(resultsContainer, true);
						// The island ships the label; with none, the button keeps its own.
						if (config.i18n && config.i18n.loading) {
							loadMoreBtn.textContent = config.i18n.loading;
						}
						return performSearch(
							lastQuery,
							resultsContainer,
							supersede,
							config,
							nextPage,
							shownItems,
							tagScope,
							typeScope
						);
					});
					return;
				}

				// A4: "Did you mean…" suggestion button.
				const suggestionBtn = e.target.closest('.dpma-suggestion-btn');
				if (suggestionBtn) {
					e.preventDefault();
					const suggested = suggestionBtn.textContent.trim();
					if (suggested && input) {
						input.value = suggested;
						lastQuery = suggested;
						// The user is on this button: hand focus back after the render.
						pendingFocus.set(resultsContainer, true);
						// A pending debounced search for the text the user typed
						// would otherwise fire after this one and replace it.
						clearTimeout(debounceTimer);
						performSearch(
							suggested,
							resultsContainer,
							supersede,
							config,
							1,
							0,
							tagScope,
							typeScope
						);
					}
				}
			});
		}

		// Auto-search when dpma_search URL parameter is present (e.g. from analytics deep-link).
		const urlQuery = new URLSearchParams(window.location.search).get(
			'dpma_search'
		);
		if (urlQuery && urlQuery.trim().length >= 1) {
			// The server has usually rendered this search already (F-S7-01):
			// adopt it rather than search again. It carries the query as the
			// route sanitised it, which is the one its results are for.
			const serverQuery =
				resultsContainer &&
				resultsContainer.dataset.dpmaServerQuery !== undefined
					? resultsContainer.dataset.dpmaServerQuery
					: '';
			if (serverQuery) {
				input.value = serverQuery;
				lastQuery = serverQuery;
				adoptServerResults(resultsContainer, serverQuery, config);
				return;
			}
			input.value = urlQuery.trim();
			lastQuery = urlQuery.trim();
			performSearch(
				lastQuery,
				resultsContainer,
				supersede,
				config,
				1,
				0,
				tagScope,
				typeScope
			);
		}
	});
}
