/**
 * Shared utility functions for the plugin's Script Modules: URL sanitising,
 * screen-reader announcements, i18n and plural lookup, token filling, debouncing, busy-state guards, search-term highlighting and
 * active-content stripping.
 *
 * @module dpma-utils
 * @package
 */

/**
 * Return a URL only if it uses a safe http(s) scheme, else a harmless fallback.
 *
 * HTML-escaping a URL makes it attribute-safe but does NOT neutralise a
 * `javascript:` / `data:` / `vbscript:` scheme — those still execute on click
 * even when HTML-escaped. Validate the scheme before assigning to `href` or
 * passing to `window.open`. Relative URLs resolve against the current origin
 * and are allowed.
 *
 * @param {string} url        - Candidate URL (absolute or relative).
 * @param {string} [fallback] - Returned when the scheme is not http/https. Default '#'.
 * @return {string} A URL safe for href / window.open.
 */
export function safeHref(url, fallback = '#') {
	try {
		const parsed = new URL(String(url), window.location.origin);
		if (parsed.protocol === 'http:' || parsed.protocol === 'https:') {
			return parsed.href;
		}
	} catch (e) {
		// Unparseable — fall through to the fallback.
	}

	return fallback;
}

/**
 * Add or remove one token in a control's `aria-describedby`, keeping any
 * tokens already there (e.g. a static hint or another description the control
 * carries). The attribute is dropped only when no token is left.
 *
 * This is the one implementation of the contract: no module defines its own.
 *
 * @param {HTMLElement} control - Element to update.
 * @param {string}      id      - Id token to add or remove.
 * @param {boolean}     present - True to add, false to remove.
 */
export function toggleDescribedBy(control, id, present) {
	const current = (control.getAttribute('aria-describedby') || '')
		.split(/\s+/)
		.filter(Boolean);
	// Already in the wanted state: write nothing, so a gate that re-evaluates on
	// a timer causes no attribute mutation and no reorder of the tokens.
	if (current.includes(id) === present) {
		return;
	}
	const tokens = current.filter((token) => token !== id);
	if (present) {
		tokens.push(id);
	}
	if (tokens.length) {
		control.setAttribute('aria-describedby', tokens.join(' '));
	} else {
		control.removeAttribute('aria-describedby');
	}
}

/**
 * Tell the admin disclosure marker (assets/js/admin/disclosure-marker.js) that
 * the screen's owning module has taken over every block the server printed
 * with `dpma-pre-collapsed`.
 *
 * The marker hides those blocks from the first frame and withdraws its class at
 * `load` unless this ready class is on <html>, so a module that failed leaves
 * them visible and reachable. Call it once, after the module has set each
 * block's own collapsed state and removed `dpma-pre-collapsed` from it. Only the
 * ready class is set: the blocks are owned by the module from here on, and a
 * module that runs after the marker withdrew must not hide anything again.
 */
export function markDisclosureReady() {
	document.documentElement.classList.add('dpma-admin-disclosure-ready');
}

/**
 * Create a debounced version of a function.
 *
 * @param {Function} fn    - Function to debounce.
 * @param {number}   delay - Delay in milliseconds.
 * @return {Function} Debounced function with .cancel() method.
 */
export function debounce(fn, delay) {
	let timer;

	const debounced = function (...args) {
		clearTimeout(timer);
		timer = setTimeout(() => fn.apply(this, args), delay);
	};

	debounced.cancel = function () {
		clearTimeout(timer);
	};

	return debounced;
}

/**
 * Candidate selector for focusable elements. This is only the first pass:
 * `getFocusableElements()` then keeps the elements the browser would really
 * put in the Tab sequence (`el.tabIndex >= 0`), which handles
 * `<button tabindex="-1">` and friends that a selector alone cannot exclude.
 *
 * @type {string}
 */
const FOCUSABLE_SELECTOR =
	'button, [href], input, select, textarea, summary, iframe, audio[controls], video[controls], [contenteditable]:not([contenteditable="false"]), [tabindex]';

/**
 * Get all visible, enabled focusable elements within a container, in DOM order.
 *
 * The single focusability predicate for both variants: the `dpma-modal` focus
 * trap and the `dpma-dom-update` focus capture/restore both use it, so "what
 * can hold focus" means the same thing everywhere (F-S9-06).
 *
 * Visibility is tested with getClientRects() + computed `visibility`, not
 * `offsetParent`. `offsetParent` is null for a `position:fixed` element even
 * when it is visible (wrongly excluding a fixed focusable child) and non-null
 * for a `visibility:hidden` element (wrongly including one). getClientRects()
 * is empty for display:none/disconnected nodes and closed `<details>` content,
 * and non-empty for fixed visible nodes; the computed-`visibility` check then
 * drops `visibility:hidden`. Disabled controls are excluded: `focus()` on one
 * is a silent no-op. Universally supported — no Element.checkVisibility()
 * browser-floor dependency.
 *
 * @param {HTMLElement} container - Container to search within.
 * @return {HTMLElement[]} Array of focusable elements.
 */
export function getFocusableElements(container) {
	const view = container.ownerDocument.defaultView || window;
	return Array.from(container.querySelectorAll(FOCUSABLE_SELECTOR)).filter(
		(el) =>
			!el.matches(':disabled') &&
			el.tabIndex >= 0 &&
			el.getClientRects().length > 0 &&
			view.getComputedStyle(el).visibility !== 'hidden'
	);
}

/**
 * Persistent live-region singletons, created lazily on first use and kept in
 * the DOM for the life of the page. A live region must already exist in the
 * accessibility tree BEFORE its content changes — creating a fresh element
 * with its text pre-set (the old behaviour) is skipped or announced
 * inconsistently by common SR/browser pairs (NVDA/Chrome, VoiceOver/Safari).
 *
 * @type {{polite: ?HTMLElement, assertive: ?HTMLElement}}
 */
const liveRegions = {
	polite: null,
	assertive: null,
};

/**
 * Live regions created inside open modal dialogs, per dialog. A WeakMap, so a
 * dialog removed from the page takes its regions with it.
 *
 * @type {WeakMap<HTMLDialogElement, {polite: ?HTMLElement, assertive: ?HTMLElement}>}
 */
const dialogLiveRegions = new WeakMap();

/**
 * Build a live region for a priority (not yet attached).
 *
 * @param {string} key - 'polite' or 'assertive'.
 * @return {HTMLElement} The region element.
 */
function createLiveRegion(key) {
	const region = document.createElement('div');
	/* `role="status"` has an implicit aria-live of "polite" — pairing it
	   with aria-live="assertive" is a contradiction some AT resolves in
	   favour of the role, silently downgrading urgent messages. Use the
	   role whose implicit politeness matches. */
	region.setAttribute('role', key === 'assertive' ? 'alert' : 'status');
	region.setAttribute('aria-live', key);
	/* Explicit rather than inherited. `role="status"` implies
	   aria-atomic="true", so this changed nothing while the role was
	   always "status" — but the assertive region is now role="alert",
	   which does NOT imply it, so the two regions would otherwise
	   re-read differently for the same call (JS-C-10). */
	region.setAttribute('aria-atomic', 'true');
	/* Marks this element as exempt from the modal background-inerting in
	   `dpma-modal` — an announcement raised while a dialog is open must
	   still reach the screen reader. */
	region.setAttribute('data-dpma-live-region', '');
	region.className = 'screen-reader-text';
	return region;
}

/**
 * The open modal `<dialog>` an announcement should be made inside, if any:
 * the one holding focus, else the last one in document order.
 *
 * `showModal()` makes everything outside the dialog inert, and top-layer
 * inertness cannot be lifted for one element, so a region on `<body>` is not
 * announced while a native modal dialog is open (F-S9-02). `:modal` is
 * Baseline 2022 (Chrome 105, Firefox 103, Safari 15.6); an engine without it
 * throws on the selector, and then the body region is used as before.
 *
 * @return {HTMLDialogElement|null} The dialog, or null when none is open modally.
 */
function openModalDialog() {
	let open;
	try {
		open = Array.from(document.querySelectorAll('dialog:modal'));
	} catch (err) {
		return null;
	}
	if (!open.length) {
		return null;
	}
	const active = open[0].ownerDocument.activeElement;
	const holder = active
		? open.find(function (dialog) {
				return dialog.contains(active);
		  })
		: null;
	return holder || open[open.length - 1];
}

/**
 * Get (creating on first use) the persistent live region for a priority.
 *
 * The region follows the modal context: while a native modal `<dialog>` is
 * open it is a region inside that dialog, otherwise the page-level region on
 * `<body>`. Every caller of announceToScreenReader() inherits this, including
 * dialogs opened outside `dpma-modal`.
 *
 * @param {string} priority - 'polite' or 'assertive'.
 * @return {HTMLElement} The live region element for that priority.
 */
function getLiveRegion(priority) {
	const key = priority === 'assertive' ? 'assertive' : 'polite';

	const dialog = openModalDialog();
	if (dialog) {
		let regions = dialogLiveRegions.get(dialog);
		if (!regions) {
			regions = { polite: null, assertive: null };
			dialogLiveRegions.set(dialog, regions);
		}
		if (!regions[key] || !dialog.contains(regions[key])) {
			regions[key] = createLiveRegion(key);
			dialog.appendChild(regions[key]);
		}
		return regions[key];
	}

	if (!liveRegions[key] || !liveRegions[key].isConnected) {
		liveRegions[key] = createLiveRegion(key);
		document.body.appendChild(liveRegions[key]);
	}

	return liveRegions[key];
}

/**
 * Announce a message to screen readers via a persistent live region.
 *
 * Clears the region first, then sets the new message on the next tick so
 * the mutation is observed as a change to an already-present live region
 * (this also re-announces a message identical to the previous one). The region
 * is resolved again when the text is written, so a modal dialog opened or closed
 * in between decides where the message lands.
 *
 * @param {string} message             - Message to announce.
 * @param {string} [priority='polite'] - 'polite' or 'assertive'.
 */
export function announceToScreenReader(message, priority = 'polite') {
	getLiveRegion(priority).textContent = '';

	setTimeout(function () {
		// Resolve the region NOW, not at call time: the usual order is announce
		// the outcome, then close the modal <dialog>, and a region chosen at call
		// time would be the closed dialog's, where nothing is spoken.
		const announcer = getLiveRegion(priority);
		announcer.textContent = '';
		announcer.textContent = message;
	}, 50);
}

/**
 * Get an i18n string from a config object with fallback.
 *
 * @param {Object} i18nObj  - The i18n strings object.
 * @param {string} key      - The key to look up.
 * @param {string} fallback - Fallback string if key not found.
 * @return {string} Localized string value or fallback text.
 */
export function getI18n(i18nObj, key, fallback) {
	return i18nObj && i18nObj[key] ? i18nObj[key] : fallback;
}

/**
 * Pick the translated plural form for a count.
 *
 * `table` is the `{ forms, map }` object `Dpma\Plural_Forms::table()` prints in
 * the i18n islands: `forms` holds the distinct translated strings and `map` has
 * one digit per count (0 to 199) naming that count's form. Counts of 200 and
 * above share the slot of the same last two digits (100 to 199), which holds for
 * every plural rule in the WordPress locale set. This is what lets a locale with
 * three to six plural forms (Polish, Russian, Arabic, …) show the right one for
 * 5 or 22, where a one/other pair cannot (audit 2026-10-06, F19-03).
 *
 * When the island supplied no table (an older cached island, or an extension
 * that filtered it away) the English pair is used.
 *
 * @param {{forms: string[], map: string}|undefined} table     - Plural table from the island.
 * @param {number}                                   count     - The count the message is about.
 * @param {string}                                   fallback1 - English text for exactly 1.
 * @param {string}                                   fallbackN - English text for any other count.
 * @return {string} The plural form, tokens still in place.
 */
export function pluralText(table, count, fallback1, fallbackN) {
	const n = Math.floor(Math.abs(Number(count)));
	if (
		table &&
		Array.isArray(table.forms) &&
		typeof table.map === 'string' &&
		Number.isFinite(n)
	) {
		const slot = n < 200 ? n : 100 + (n % 100);
		const form = table.forms[parseInt(table.map.charAt(slot), 10)];
		if (typeof form === 'string' && form !== '') {
			return form;
		}
	}
	return n === 1 ? fallback1 : fallbackN;
}

/**
 * Fill `{token}` placeholders in a translated message.
 *
 * Only the tokens named in `values` are replaced and each value goes in as plain
 * text, so a translator controls the word order and a value that itself holds a
 * `{token}` is not expanded a second time.
 *
 * @param {string}                       template - Message holding `{name}` tokens.
 * @param {Object<string,string|number>} values   - Token values.
 * @return {string} The filled message.
 */
export function fillTokens(template, values) {
	return String(template).replace(/\{(\w+)\}/g, function (match, name) {
		return Object.prototype.hasOwnProperty.call(values, name)
			? String(values[name])
			: match;
	});
}

/**
 * Fill printf-style positional placeholders in a translated message.
 *
 * Named formatPositional() rather than sprintf() so it is never mistaken for
 * `@wordpress/i18n`'s sprintf (which `@wordpress/valid-sprintf` lints against
 * literal templates); this one fills a template that arrives at runtime from a
 * data island.
 *
 * The JavaScript half of the WordPress translator convention: a msgid such as
 * `'%1$d questions · pass %2$d%%'` keeps its `%` placeholders so existing
 * translations still match, and a translation may reorder them.
 *
 *   - `%1$s` / `%2$d` take the value at that position (1-based), whatever the
 *     order they appear in;
 *   - bare `%s` / `%d` take the next value in sequence;
 *   - `%%` is a literal `%`.
 *
 * All three are resolved in ONE pass, so a value that itself contains `%%` or
 * `%s` is inserted as-is and never expanded a second time. Values go in as
 * plain text (`String(value)`, for `%d` too: the caller formats the number); a
 * placeholder with no value becomes the empty string.
 *
 * @param {string}             template - Translated message.
 * @param {...(string|number)} values   - Values, in placeholder order.
 * @return {string} The filled message.
 */
export function formatPositional(template, ...values) {
	let next = 0;
	return String(template).replace(
		/%%|%(?:(\d+)\$)?[sd]/g,
		function (match, position) {
			if ('%%' === match) {
				return '%';
			}
			const index = position ? parseInt(position, 10) - 1 : next++;
			return index >= 0 && index < values.length
				? String(values[index])
				: '';
		}
	);
}

/**
 * Controls whose task is in flight. A WeakSet so a removed row's buttons are
 * collected with it.
 *
 * @type {WeakSet<HTMLElement>}
 */
const inFlight = new WeakSet();

/**
 * Mark controls busy. `aria-disabled` rather than `disabled`: disabling the
 * focused button blurs it in Chromium and focus falls to <body>, which is the
 * defect this module exists to prevent. The in-flight set is what actually
 * refuses a second activation.
 *
 * @param {HTMLElement[]} controls - Controls to mark.
 * @param {boolean}       busy     - Busy state.
 */
function setBusy(controls, busy) {
	controls.forEach((el) => {
		if (busy) {
			inFlight.add(el);
			el.setAttribute('aria-disabled', 'true');
		} else {
			inFlight.delete(el);
			el.removeAttribute('aria-disabled');
		}
	});
}

/**
 * Run `task` at most once at a time for a set of controls.
 *
 * While the task is in flight every control is marked `aria-disabled` and any
 * further call naming one of them returns `null` without running anything — a
 * double click or a repeated Enter cannot send the request twice.
 *
 * The controls are re-enabled only when the task FAILS: it rejects, throws, or
 * resolves to exactly `false`. Any other outcome is success, and the controls
 * stay disabled because the caller is about to remove or replace them; a
 * success that leaves them in place would otherwise let the same action fire
 * again against a row that no longer means what it did.
 *
 * A control that survives its own task (a toolbar button that sends and then
 * stays on screen) passes `releaseOnSuccess` so it is re-enabled whatever the
 * outcome; the in-flight guard still covers the whole request.
 *
 * @param {HTMLElement|HTMLElement[]} controls                   - Controls that start the task.
 * @param {Function}                  task                       - Returns a value or a promise.
 * @param {Object}                    [options]                  - Options.
 * @param {boolean}                   [options.releaseOnSuccess] - Re-enable the controls after a successful task too.
 * @return {Promise<*>|null} The task's outcome, or null when the call was ignored.
 */
export function runExclusive(controls, task, options = {}) {
	const list = (Array.isArray(controls) ? controls : [controls]).filter(
		Boolean
	);

	if (!list.length || list.some((el) => inFlight.has(el))) {
		return null;
	}

	setBusy(list, true);

	let outcome;
	try {
		outcome = Promise.resolve(task());
	} catch (err) {
		setBusy(list, false);
		return Promise.reject(err);
	}

	const releaseOnSuccess = Boolean(options && options.releaseOnSuccess);

	return outcome.then(
		(value) => {
			if (releaseOnSuccess || false === value) {
				setBusy(list, false);
			}
			return value;
		},
		(err) => {
			setBusy(list, false);
			throw err;
		}
	);
}

/**
 * Whether a control's task is currently in flight.
 *
 * @param {HTMLElement} control - Control.
 * @return {boolean} True while busy.
 */
export function isBusy(control) {
	return Boolean(control) && inFlight.has(control);
}

/**
 * Mark an Interactivity API store action as needing synchronous event access,
 * when the running WordPress supports it.
 *
 * An action that calls `event.preventDefault()`, `stopPropagation()` or reads
 * `event.currentTarget` must be wrapped in `withSyncEvent()` (WP 6.8+): the
 * Interactivity API is moving actions to asynchronous dispatch, and an unwrapped
 * action's `preventDefault()` would then run after the browser had already
 * acted on the event. A named `import { withSyncEvent }` is a link-time error on
 * WP 6.7 (the plugin's floor), which would stop the whole module loading, so
 * the caller passes its `import * as interactivity` namespace and the export is
 * feature-detected here. Without it, actions are always dispatched
 * synchronously and the bare action is correct.
 *
 * This module deliberately does not import `@wordpress/interactivity` itself,
 * so admin pages that use dpma-utils do not pull in the Interactivity runtime.
 *
 * @param {Object}   interactivityNs - The caller's `@wordpress/interactivity` module namespace.
 * @param {Function} action          - The store action that reads its event.
 * @return {Function} The action, marked sync-event-aware where supported.
 */
export function withSyncEventIfAvailable(interactivityNs, action) {
	if (interactivityNs && typeof interactivityNs.withSyncEvent === 'function') {
		return interactivityNs.withSyncEvent(action);
	}

	return action;
}

/**
 * Common English stop words to exclude from highlighting.
 *
 * @type {Set<string>}
 */
const STOP_WORDS = new Set([
	'a',
	'an',
	'the',
	'and',
	'or',
	'but',
	'in',
	'on',
	'at',
	'to',
	'for',
	'of',
	'with',
	'by',
	'from',
	'is',
	'it',
	'as',
	'be',
	'was',
	'are',
	'do',
	'does',
	'did',
	'has',
	'have',
	'had',
	'not',
	'no',
	'so',
	'if',
	'i',
	'me',
	'my',
	'we',
	'our',
	'you',
	'your',
	'he',
	'she',
	'his',
	'her',
	'its',
	'they',
	'them',
	'this',
	'that',
	'what',
	'how',
	'who',
	'which',
	'when',
	'where',
	'can',
	'will',
	'am',
	'been',
	'being',
	'about',
	'up',
	'out',
	'all',
	'just',
	'get',
	'got',
]);

/**
 * Characters that make up a word, for highlight boundaries: letters (any
 * script), combining marks and digits.
 *
 * @type {string}
 */
const WORD_CHARS = '\\p{L}\\p{M}\\p{N}';

/**
 * Leading or trailing non-word characters on a query word ("policy?", "(fire").
 *
 * @type {RegExp}
 */
const EDGE_PUNCTUATION = /^[^\p{L}\p{M}\p{N}]+|[^\p{L}\p{M}\p{N}]+$/gu;

/**
 * The shortest Latin-script query, in characters, worth searching for or highlighting.
 *
 * One rule for every search surface: the highlight term filter below drops
 * shorter words, the FAQ server search sends no request for a shorter query,
 * and the document search shows no results for one (a 1-2 character term
 * matches most of the corpus and is a per-keystroke render of up to 100 items).
 * Counted in code points, not UTF-16 units, so an astral-plane character is one
 * character. CJK text is the exception, see CJK_CHARACTER.
 *
 * @type {number}
 */
const MIN_SEARCH_TERM_LENGTH = 3;

/**
 * One ideograph, kana or hangul character. Those scripts write a whole word in
 * one or two characters and do not separate words with spaces, so a single such
 * character is already a selective search term. Unicode script property escapes
 * are ES2018, inside the es2019 build target.
 */
const CJK_CHARACTER = /[\p{Script=Han}\p{Script=Hiragana}\p{Script=Katakana}\p{Script=Hangul}]/u;

/**
 * Whether a query is long enough to search for.
 *
 * @param {string} query - Raw or trimmed query text.
 * @return {boolean} True when it has at least MIN_SEARCH_TERM_LENGTH characters, or contains a CJK character.
 */
export function meetsMinSearchLength(query) {
	const text = String(query || '');
	return CJK_CHARACTER.test(text) || Array.from(text).length >= MIN_SEARCH_TERM_LENGTH;
}

/**
 * The words of a search query worth highlighting.
 *
 * The one place the rule lives: the results list (createHighlightedFragment())
 * and the document page's `?highlight=` highlighter (search-highlight.js) both
 * take their terms from here, so a query that highlights in the list highlights
 * in the document it opens. Each word is trimmed of edge punctuation
 * ("policy?" -> "policy"); words below the shared floor (meetsMinSearchLength()), stop words and
 * case-insensitive repeats are dropped.
 *
 * @param {string} query - Raw search query.
 * @return {string[]} Terms to highlight, in query order.
 */
export function highlightTerms(query) {
	const seen = new Set();
	return String(query || '')
		.trim()
		.split(/\s+/)
		.map(function (w) {
			return w.replace(EDGE_PUNCTUATION, '');
		})
		.filter(function (w) {
			const key = w.toLowerCase();
			if (!meetsMinSearchLength(w) || STOP_WORDS.has(key) || seen.has(key)) {
				return false;
			}
			seen.add(key);
			return true;
		});
}

/**
 * Compile highlight terms into one case-insensitive pattern: whole-word for
 * Latin-script terms, substring for CJK terms.
 *
 * Word boundaries are Unicode-aware. The ASCII `\b` this replaced treats every
 * non-ASCII letter as a boundary, so "über" never matched "Über alles". The
 * leading boundary is a captured prefix rather than a lookbehind, which keeps
 * the pattern within every browser that runs ES modules (Safari < 16.4 has
 * modules but no lookbehind). Group 1 is the boundary before the word (start of
 * text or a non-word character), group 2 the word; the trailing boundary is a
 * lookahead, so it is left for the next match's prefix.
 *
 * A term containing a CJK character (CJK_CHARACTER, the same rule
 * meetsMinSearchLength() accepts it by) is matched without word boundaries:
 * those scripts do not separate words, so "安全" sits inside "学校安全政策" with
 * a word character on each side and a whole-word match would never highlight
 * it (F-S10-03). For such a match group 1 may be empty — the extra empty
 * alternative only succeeds where a CJK term follows — so Latin matching is
 * exactly as before, and group 2 is never empty.
 *
 * @param {string[]} words - Terms from highlightTerms(); must not be empty.
 * @return {RegExp} Global pattern; a match's prefix is group 1 and its word group 2.
 */
export function highlightPattern(words) {
	const escape = function (w) {
		return w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
	};
	const latin = [];
	const cjk = [];
	words.forEach(function (w) {
		(CJK_CHARACTER.test(w) ? cjk : latin).push(escape(w));
	});

	const latinWord =
		'(?:' + latin.join('|') + ')(?=[^' + WORD_CHARS + ']|$)';
	const cjkWord = '(?:' + cjk.join('|') + ')';

	if (!cjk.length) {
		return new RegExp('(^|[^' + WORD_CHARS + '])(' + latinWord + ')', 'giu');
	}
	if (!latin.length) {
		return new RegExp('()(' + cjkWord + ')', 'giu');
	}
	return new RegExp(
		'(^|[^' +
			WORD_CHARS +
			']|(?=' +
			cjkWord +
			'))(' +
			latinWord +
			'|' +
			cjkWord +
			')',
		'giu'
	);
}

/**
 * Elements that can run script, redirect or reach out, removed by stripActiveContent().
 *
 * The SVG animation elements can rewrite a link's `href` to a script URL after
 * sanitising (`<animate attributeName="href" values="javascript:…">`), and
 * `foreignObject` re-enters HTML inside SVG. In an HTML document a type selector
 * matches an SVG element case-sensitively against its adjusted localName, so
 * `animateMotion` and `animateTransform` must keep their camelCase.
 */
const ACTIVE_CONTENT_ELEMENTS =
	'script, noscript, base, meta, link, object, embed, frame, frameset, animate, set, animateMotion, animateTransform, foreignObject';

/** Animation targets that would turn an animation into a URL write, as normalised `attributeName` values. */
const URL_ANIMATION_TARGETS = ['href', 'xlink:href'];

/** Attributes holding a URL, checked for a script scheme by stripActiveContent(). */
const URL_ATTRIBUTES = ['href', 'src', 'xlink:href', 'action'];

/** URL schemes that execute script when followed, as the part before the colon. */
const SCRIPT_URL_SCHEMES = ['javascript', 'vbscript'];

/**
 * Normalise an attribute value the way a browser reads a URL scheme: control
 * characters and whitespace are ignored, case is not significant.
 *
 * @param {string} value - Raw attribute value.
 * @return {string} Lower-cased value without control characters or whitespace.
 */
function normaliseUrlValue(value) {
	return Array.from(String(value))
		.filter(function (char) {
			return char.charCodeAt(0) > 32 && !/\s/.test(char);
		})
		.join('')
		.toLowerCase();
}

/**
 * Remove active content from a parsed, still inert HTML tree.
 *
 * Defence in depth for server-rendered HTML that is parsed with DOMParser and
 * then adopted into the live page: the server's wp_kses() allowlist is the
 * first barrier, this is the second, so a gap there cannot become script
 * execution in the visitor's browser. Run it on the inert tree, before any node
 * is adopted or inserted. Removes:
 *
 * - script, noscript, base, meta, link, object, embed, frame and frameset
 *   elements, and the SVG `animate`, `set`, `animateMotion`, `animateTransform`
 *   and `foreignObject` elements;
 * - every `on*` event-handler attribute, plus `srcdoc` and `formaction`;
 * - an `attributeName` that targets `href` / `xlink:href`;
 * - `href` / `src` / `xlink:href` / `action` values using a script scheme
 *   (`javascript`, `vbscript`), or `data:` on any element other than `img`.
 *
 * The root element itself is scrubbed as well as its descendants, and so is the
 * content of every `<template>` in the tree, which `querySelectorAll()` does not
 * reach and which becomes live the moment a script clones it.
 *
 * `iframe` is kept: embeds are limited to allow-listed hosts on the server.
 *
 * @param {Element|DocumentFragment} root - Root of the inert tree; modified in place.
 * @return {Element|DocumentFragment} The same root, for chaining.
 */
export function stripActiveContent(root) {
	root.querySelectorAll(ACTIVE_CONTENT_ELEMENTS).forEach(function (el) {
		el.remove();
	});

	const elements = Array.from(root.querySelectorAll('*'));
	if (root.nodeType === 1) {
		elements.unshift(root);
	}

	elements.forEach(function (el) {
		const isImage = el.localName === 'img';

		if (el.localName === 'template' && el.content) {
			stripActiveContent(el.content);
		}

		Array.from(el.attributes).forEach(function (attr) {
			const name = attr.name.toLowerCase();

			if (
				name.startsWith('on') ||
				name === 'srcdoc' ||
				name === 'formaction'
			) {
				el.removeAttribute(attr.name);
				return;
			}

			if (
				name === 'attributename' &&
				URL_ANIMATION_TARGETS.includes(normaliseUrlValue(attr.value))
			) {
				el.removeAttribute(attr.name);
				return;
			}

			if (!URL_ATTRIBUTES.includes(name)) {
				return;
			}

			const scheme = /^([a-z][a-z0-9+.-]*):/.exec(
				normaliseUrlValue(attr.value)
			);
			const urlScheme = scheme ? scheme[1] : '';
			if (
				SCRIPT_URL_SCHEMES.includes(urlScheme) ||
				(urlScheme === 'data' && !isImage)
			) {
				el.removeAttribute(attr.name);
			}
		});
	});

	return root;
}

/** HTML namespace: an element in any other namespace (SVG, MathML) is not table or list content. */
const HTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';

/** The element set of a server-rendered table or list fragment: structure, text-level phrasing, headings and links. */
const FRAGMENT_ELEMENTS = [
	'a',
	'abbr',
	'b',
	'br',
	'caption',
	'code',
	'col',
	'colgroup',
	'dd',
	'div',
	'dl',
	'dt',
	'em',
	'h1',
	'h2',
	'h3',
	'h4',
	'h5',
	'h6',
	'i',
	'li',
	'ol',
	'p',
	'small',
	'span',
	'strong',
	'sub',
	'sup',
	'table',
	'tbody',
	'td',
	'tfoot',
	'th',
	'thead',
	'time',
	'tr',
	'ul',
];

/** Attributes kept on any allowed element, besides `data-*` and `aria-*` (and `href` on `a`, below). */
const FRAGMENT_ATTRIBUTES = [
	'class',
	'colspan',
	'datetime',
	'dir',
	'headers',
	'lang',
	'role',
	'rowspan',
	'scope',
	'title',
];

/**
 * Elements removed WITH their content, and attributes removed outright, whatever
 * a caller's `allow` says: the allowance can widen the table/list set, never
 * reach active, embedded, form or styling content.
 */
const FRAGMENT_NEVER_ELEMENTS = [
	'script',
	'style',
	'iframe',
	'frame',
	'frameset',
	'object',
	'embed',
	'applet',
	'form',
	'input',
	'button',
	'select',
	'textarea',
	'template',
	'noscript',
	'base',
	'meta',
	'link',
	'title',
	'svg',
	'math',
];
const FRAGMENT_NEVER_ATTRIBUTES = [
	'style',
	'srcdoc',
	'formaction',
	'target',
	'src',
	'action',
];

/**
 * Reduce a parsed, still inert server-rendered table or list fragment to an
 * allowlist, in place.
 *
 * For views that have ONE server renderer (the no-JS page and the AJAX refresh
 * print the same markup) and that the client parses and adopts instead of
 * rebuilding. The server escapes every value at output; this is the second
 * barrier, and it is an allowlist so an element or attribute nobody planned
 * for is dropped, not kept. Run it on the inert tree, before any node is
 * adopted. It:
 *
 * - keeps only table, list, heading, text-level and link elements
 *   (FRAGMENT_ELEMENTS, plus `allow.elements`); an unlisted element is unwrapped
 *   (its text stays), and an active, embedded, form, styling, SVG or MathML
 *   element is removed with its content;
 * - keeps only `class`, `role`, `title`, `lang`, `dir`, the table-cell
 *   attributes, `data-*` and `aria-*` (plus `allow.attributes`); `style`,
 *   `on*`, `target`, `src`, `srcdoc` and `formaction` never survive;
 * - passes a link's `href` through safeHref() (http, https or relative only) and
 *   drops `href` everywhere else;
 * - removes comments and processing instructions.
 *
 * The root itself is kept and its attributes are scrubbed; only its descendants
 * are filtered by element.
 *
 * @param {Element|DocumentFragment} root      - Root of the inert tree; modified in place.
 * @param {Object}                   [options] - Options: `allow: { elements?: string[], attributes?: string[] }`
 *                                             adds lower-case element and attribute names to keep.
 * @return {Element|DocumentFragment} The same root, for chaining.
 */
export function sanitizeServerFragment(root, options = {}) {
	const allow = options.allow || {};
	const keepElements = FRAGMENT_ELEMENTS.concat(allow.elements || []);
	const keepAttributes = FRAGMENT_ATTRIBUTES.concat(allow.attributes || []);

	const scrubAttributes = function (el) {
		Array.from(el.attributes).forEach(function (attr) {
			const name = attr.name.toLowerCase();

			if (name === 'href') {
				const safe =
					el.localName === 'a' && attr.value.trim() !== ''
						? safeHref(attr.value, '')
						: '';
				if (safe) {
					el.setAttribute(attr.name, safe);
				} else {
					el.removeAttribute(attr.name);
				}
				return;
			}

			const allowed =
				!FRAGMENT_NEVER_ATTRIBUTES.includes(name) &&
				!name.startsWith('on') &&
				(keepAttributes.includes(name) ||
					name.startsWith('data-') ||
					name.startsWith('aria-'));
			if (!allowed) {
				el.removeAttribute(attr.name);
			}
		});
	};

	if (root.nodeType === 1) {
		scrubAttributes(root);
	}

	Array.from(root.querySelectorAll('*')).forEach(function (el) {
		const name = el.localName;

		if (
			el.namespaceURI !== HTML_NAMESPACE ||
			FRAGMENT_NEVER_ELEMENTS.includes(name)
		) {
			el.remove();
			return;
		}

		if (!keepElements.includes(name)) {
			el.replaceWith(...Array.from(el.childNodes));
			return;
		}

		scrubAttributes(el);
	});

	const walker = root.ownerDocument.createTreeWalker(
		root,
		NodeFilter.SHOW_ALL
	);
	const stale = [];
	while (walker.nextNode()) {
		// Comment (8) and processing instruction (7) nodes.
		if (walker.currentNode.nodeType === 8 || walker.currentNode.nodeType === 7) {
			stale.push(walker.currentNode);
		}
	}
	stale.forEach(function (node) {
		node.remove();
	});

	return root;
}
