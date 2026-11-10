/**
 * Frontend Entry Point.
 *
 * Imports all frontend feature modules and initializes them.
 * Reads configuration from inline JSON block output by PHP.
 *
 * @module @dpma/frontend
 * @package
 */

import { getConfig } from 'dpma-config';

/**
 * Selectors that mean a page has FAQ markup to wire. `.dpma-faq-feedback` is
 * rendered on single documents too (outside `.dpma-faqs`), and the FAQ module
 * handles its votes by document-level delegation, so it counts.
 */
const FAQ_SELECTOR = '.dpma-faqs, .dpma-faq-search-input, .dpma-faq-feedback';

/**
 * Selectors for every control saved-searches.js wires: the save button and
 * save form on the hub and document-list search forms, and the apply / remove
 * buttons of the `[dpma_saved_searches]` list. All are server-rendered, so a page
 * without one has nothing for the module to do. Keep in step with the
 * `initSavedSearches()` queries.
 */
const SAVED_SEARCH_SELECTOR =
	'.dpma-save-search-btn, .dpma-save-search-form, .dpma-saved-search-apply, .dpma-saved-search-remove';

/**
 * Name of the IndexedDB database search-cache.js stores results in. Mirrors
 * `DB_NAME` there (a unit test pins the two together); duplicated because
 * importing the module just to read it is the cost this avoids.
 */
const SEARCH_CACHE_DB = 'dpma_search_cache';

/**
 * Whether the search cache database may already exist in this browser.
 *
 * The cache module's job on a plugin page is to purge rows another user left
 * behind. With no database there is nothing to purge, and loading the module
 * would only create an empty one. `indexedDB.databases()` lists databases
 * without creating any. Where it is missing or fails, answer yes: the purge is a
 * shared-device guarantee and runs whenever it cannot be ruled out.
 *
 * @return {Promise<boolean>} False only when IndexedDB is unavailable or reports
 *                            no `SEARCH_CACHE_DB` database.
 */
function searchCacheDatabaseMayExist() {
	if (typeof indexedDB === 'undefined') {
		return Promise.resolve(false);
	}
	if (typeof indexedDB.databases !== 'function') {
		return Promise.resolve(true);
	}
	return indexedDB.databases().then(
		function (list) {
			return (
				!Array.isArray(list) ||
				list.some(function (info) {
					return info && info.name === SEARCH_CACHE_DB;
				})
			);
		},
		function () {
			return true;
		}
	);
}

/**
 * Load a feature module only when the page has the markup it wires.
 *
 * The acknowledgement, FAQ and search modules are large and most frontend pages
 * lack the markup of at least one of them, so they are not imported statically
 * (that would have every page fetch them). Declared `'import' => 'dynamic'` in
 * the PHP module registry; the renderers of a search form additionally enqueue
 * `dpma-search`, so WordPress modulepreloads it on exactly those pages.
 *
 * @param {string}   selector - DOM selector that means the module has work to do.
 * @param {Function} loader   - Dynamic import function returning a module.
 * @param {string}   fnName   - Exported init function name.
 * @param {Object}   config   - Frontend config object.
 * @param {Function} [onFail] - Called when the module itself fails to load (not
 *                            when its init function throws).
 */
function loadWhenPresent(selector, loader, fnName, config, onFail) {
	if (!document.querySelector(selector)) {
		return;
	}
	loader().then(
		function (m) {
			if (typeof m[fnName] === 'function') {
				try {
					m[fnName](config);
				} catch (err) {
					// A state set up for the module must be undone here too.
					if (typeof onFail === 'function') {
						onFail();
					}
					throw err;
				}
			}
		},
		function () {
			// Module LOAD failure (stale file, blocked by CSP): the feature
			// degrades to a no-op, as loadWhenIdle() does. Passed as the second
			// then() argument so an error thrown by the init function itself is
			// not swallowed too. A failed dynamic import() fires no error event
			// on any element, so this is the only signal a caller has that a
			// state it set up for the module must be undone.
			if (typeof onFail === 'function') {
				onFail();
			}
		}
	);
}

/**
 * Lazily load a non-critical module when the browser is idle, and only where
 * the page has the markup it wires.
 *
 * A module that self-guards on its DOM avoids an error but not the request, so
 * the presence check happens here, before the module is fetched at all.
 *
 * @param {string}   selector - DOM selector that means the module has work to do.
 * @param {Function} loader   - Dynamic import function returning a module.
 * @param {string}   fnName   - Exported init function name.
 * @param {Object}   config   - Frontend config object.
 */
function loadWhenIdle(selector, loader, fnName, config) {
	if (!document.querySelector(selector)) {
		return;
	}

	const run = function () {
		loader().then(
			function (m) {
				if (typeof m[fnName] === 'function') {
					m[fnName](config);
				}
			},
			function () {
				// Module LOAD failure (stale file, blocked by CSP): the
				// non-critical feature degrades to a no-op, as the sibling
				// dpma-search-cache import below already does. Passed as the
				// second then() argument, not a trailing catch, so an error
				// thrown by the init function itself is not swallowed too.
			}
		);
	};

	if (typeof requestIdleCallback === 'function') {
		requestIdleCallback(run, { timeout: 2000 });
	} else {
		setTimeout(run, 200);
	}
}

/**
 * Main initialization function.
 */
function init() {
	const config = getConfig('dpma-frontend-config');

	// JS1 remediation (2026-05-18): bind the IDB search cache to the
	// current user namespace BEFORE any search call. Idempotent and
	// safe to run on every page load: it deletes every stored entry
	// outside the current namespace (e.g. after logout / login on a
	// shared device). It remembers no user key between loads — nothing
	// identifying is kept in the browser beyond the cached results.
	/* Unconditional for any string, including the empty one — which binds the
	   non-persisting "unknown user" namespace inside setUserKey() (NOT 'guest':
	   only a key the server positively sent as 'guest' may be written to disk).
	   The old `!== ''` guard meant a page that emitted no key never bound at
	   all, so the logout purge never ran there either (JS-A-10, the scope-A
	   sibling of JS-C-06). */
	if (config && typeof config.userKey === 'string') {
		/* The NAMESPACE binding no longer depends on this call — search-cache.js
		   reads the island synchronously at module evaluation (JS-C-07), so no
		   read or write can precede it. What this still does is trigger the
		   cross-user PURGE, which is genuinely async and safe to defer. The
		   previous comment here claimed the worst case was a cache miss; that
		   was true of reads only, and a write landing in the window went to the
		   shared 'guest' bucket. The import is skipped when the browser has no
		   search cache database (nothing to purge, and the module would create
		   one); a browser that cannot say still imports. */
		searchCacheDatabaseMayExist()
			.then(function (mayExist) {
				if (!mayExist) {
					return null;
				}
				return import('dpma-search-cache').then(function (mod) {
					if (typeof mod.setUserKey === 'function') {
						mod.setUserKey(config.userKey);
					}
				});
			})
			.catch(function () {
				// Module load failure: cache is dormant. Searches still
				// work; they just go straight to the network every time.
			});
	}

	// Tabs migrated to the Interactivity API store (dpma/tabs); it
	// self-registers on import and is enqueued by the hub shortcode — no
	// imperative init call here.
	// Search, acknowledgement and FAQ modules load only where their markup
	// exists. Search is still wired as soon as the page has a form: it is
	// preloaded there (see loadWhenPresent()), and a page without a form has
	// nothing to fetch.
	loadWhenPresent(
		'.dpma-search-form',
		function () {
			return import('dpma-search');
		},
		'initSearch',
		config
	);
	loadWhenPresent(
		'.dpma-ack-form',
		function () {
			return import('dpma-acknowledgement');
		},
		'initAcknowledgement',
		config
	);
	// S5-01: frontend-faq.css hides a search-only list from the first frame
	// under `html.dpma-faq-js` (set by the head marker, assets/js/frontend/
	// faq-marker.js). The marker withdraws itself at `load` unless the page is
	// marked ready, and import() below does not delay `load`, so the ready state
	// is set here, by this static module, BEFORE the import starts. If the import
	// is rejected the marker is removed, so the list and the Search button show.
	const root = document.documentElement;
	if (document.querySelector(FAQ_SELECTOR)) {
		root.classList.add('dpma-faq-js', 'dpma-faq-ready');
	}
	loadWhenPresent(
		FAQ_SELECTOR,
		function () {
			return import('dpma-faqs');
		},
		'initFAQs',
		config,
		function () {
			root.classList.remove('dpma-faq-js');
		}
	);

	// Non-critical — user-initiated features, loaded when idle and only on a
	// page that renders their controls (the save / apply / remove buttons are
	// server-rendered, and only for logged-in users, so a logged-out page
	// never fetches the module).
	// Suggest-edit migrated to the dpma/suggest Interactivity store
	// (server-rendered modal; self-registers on import; enqueued by the
	// suggest content filter).

	// Bookmarks migrated to the dpma/bookmarks Interactivity store
	// (self-registers on import; enqueued by the document template).

	loadWhenIdle(
		SAVED_SEARCH_SELECTOR,
		function () {
			return import('dpma-saved-searches');
		},
		'initSavedSearches',
		config
	);
}

// ES modules are deferred, so DOM is ready when this executes.
// But guard for edge cases.
if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', init);
} else {
	init();
}
