/**
 * Search Term Highlighter for Document Body.
 *
 * Reads `?highlight=` from the URL, wraps matched terms in <mark>,
 * scrolls to the first match, and announces the result count to
 * screen readers.
 *
 * @module @dpma/document-search-highlight
 * @package
 */

import {
	announceToScreenReader,
	fillTokens,
	formatPositional,
	highlightPattern,
	highlightTerms,
	pluralText,
} from 'dpma-utils';
import { getConfig } from 'dpma-config';

/**
 * Bounds on the `?highlight=` URL parameter. It is attacker- or typo-supplied
 * input that drives both what the bar echoes and a main-thread regular
 * expression over the whole document, so it is capped once, up front.
 */
const MAX_QUERY_LENGTH = 100;
const MAX_TERMS = 10;

/**
 * Elements whose text is never highlighted: already-highlighted text, code that
 * must stay verbatim, interactive or non-rendered content, and foreign-namespace
 * roots (`svg`, `math`) where an HTML <mark> does not render, so wrapping a
 * match there would make the text vanish rather than highlight it.
 */
const EXCLUDED_SELECTOR =
	'mark, script, style, template, noscript, textarea, input, select, code, pre, svg, math';

/**
 * Tree-walker filter: prune an excluded element's whole subtree in one decision
 * (FILTER_REJECT), descend into every other element without yielding it
 * (FILTER_SKIP), and yield text nodes. This replaces a closest() ancestor walk
 * per text node, so the exclusion cost is one selector test per element.
 */
const highlightFilter = {
	acceptNode(node) {
		if (node.nodeType === Node.ELEMENT_NODE) {
			return node.matches(EXCLUDED_SELECTOR)
				? NodeFilter.FILTER_REJECT
				: NodeFilter.FILTER_SKIP;
		}
		return NodeFilter.FILTER_ACCEPT;
	},
};

/**
 * Walk text nodes inside a container and wrap matches in <mark>.
 *
 * @param {HTMLElement} container - Element to search within.
 * @param {RegExp}      pattern   - Compiled regex for the search terms.
 * @return {number} Total number of matches highlighted.
 */
function highlightTextNodes(container, pattern) {
	/* The walker never filters its root, so a container that itself sits inside
	   an excluded element is checked once here. */
	if (container.closest(EXCLUDED_SELECTOR)) {
		return 0;
	}

	const walker = document.createTreeWalker(
		container,
		/* The two flags are disjoint bits, so their sum is their union. */
		NodeFilter.SHOW_ELEMENT + NodeFilter.SHOW_TEXT,
		highlightFilter
	);
	const matches = [];
	let count = 0;
	let node;

	/* Read pass: walk, test, and COUNT occurrences without touching the DOM.
	   Counting here rather than while replacing is what lets the write pass be
	   deferred — the notice bar needs an accurate total immediately, and the
	   caller uses it synchronously. Excluded elements (see highlightFilter) are
	   never entered. */
	while ((node = walker.nextNode())) {
		pattern.lastIndex = 0;
		const occurrences = (node.nodeValue.match(pattern) || []).length;
		if (occurrences > 0) {
			matches.push(node);
			count += occurrences;
		}
		pattern.lastIndex = 0;
	}

	/**
	 * Replace one text node with a fragment carrying <mark> around each match.
	 *
	 * @param {Text} textNode - The node to rewrite.
	 */
	function markNode(textNode) {
		if (!textNode.parentNode) {
			return;
		}
		const frag = document.createDocumentFragment();
		const value = textNode.nodeValue;
		let lastIndex = 0;
		let match;

		/* The pattern's group 1 is the boundary character before the word and
		   group 2 the word itself (see highlightPattern()), so the mark covers
		   the word only and the boundary stays in the surrounding text. */
		pattern.lastIndex = 0;
		while ((match = pattern.exec(value)) !== null) {
			const start = match.index + match[1].length;
			if (start > lastIndex) {
				frag.appendChild(
					document.createTextNode(value.slice(lastIndex, start))
				);
			}
			const mark = document.createElement('mark');
			mark.className = 'dpma-search-highlight';
			mark.textContent = match[2];
			frag.appendChild(mark);
			lastIndex = start + match[2].length;
		}
		pattern.lastIndex = 0;

		if (lastIndex < value.length) {
			frag.appendChild(document.createTextNode(value.slice(lastIndex)));
		}

		textNode.parentNode.replaceChild(frag, textNode);
	}

	/* The FIRST node is rewritten synchronously so the caller's
	   scrollIntoView() has a target, and so the match the reader came for is
	   visible at first paint. */
	if (matches.length > 0) {
		markNode(matches[0]);
	}

	/* The remainder is chunked and yielded between batches. This whole pass
	   used to run synchronously inside module init — a TreeWalker over every
	   text node in the body plus a replaceChild() per match, on the long
	   policy documents this plugin exists to manage, landing in the load
	   window and competing with LCP and the first interaction (audit
	   2026-08-12, JS-A-15). Highlighting is a progressive enhancement; it does
	   not need to be complete at first paint. */
	if (matches.length > 1) {
		const CHUNK = 25;
		let i = 1;
		const schedule =
			typeof window.requestIdleCallback === 'function'
				? window.requestIdleCallback
				: function (cb) {
						return setTimeout(cb, 0);
					};

		const processChunk = function () {
			const stop = Math.min(i + CHUNK, matches.length);
			for (; i < stop; i++) {
				markNode(matches[i]);
			}
			if (i < matches.length) {
				schedule(processChunk);
			}
		};

		schedule(processChunk);
	}

	return count;
}

/**
 * Initialize search term highlighting on the document body.
 */
export function initSearchHighlight() {
	const cfg = getConfig('dpma-frontend-config');
	const i18n = (cfg && cfg.i18n) || {};
	const params = new URLSearchParams(window.location.search);
	const rawQuery = (params.get('highlight') || '').trim();

	if (!rawQuery) {
		return;
	}

	/* What the bar echoes: the bounded query, marked when it was cut. */
	const query =
		rawQuery.length > MAX_QUERY_LENGTH
			? rawQuery.slice(0, MAX_QUERY_LENGTH).trim() + '\u2026'
			: rawQuery;

	const body = document.querySelector('.dpma-document-body');
	if (!body) {
		return;
	}

	/* Terms come from the results page's own rule (highlightTerms()), so the
	   document highlights exactly what the list that linked here did. Only the
	   bounds on this URL parameter are applied here. */
	const words = highlightTerms(rawQuery.slice(0, MAX_QUERY_LENGTH)).slice(
		0,
		MAX_TERMS
	);

	/* An all-filtered query (stop words, or terms under 3 characters such as
	   "HR") has nothing to highlight, but it is still a search the reader made:
	   it falls through to the zero-match branch below so the reserved slot
	   says so, rather than returning here and leaving it blank. */
	let count = 0;
	if (words.length) {
		const pattern = highlightPattern(words);

		count = highlightTextNodes(body, pattern);
	}

	/* PERF-F21 (CLS): the bar is NOT created here any more. The document
	   template emits it as an empty, height-reserved slot whenever the request
	   carries ?highlight=, so filling it causes no layout shift. Inserting an
	   element above the article after first paint moved everything below it
	   down — a single ~40px displacement of the whole article region, which the
	   subsequent scrollIntoView() masked visually without preventing it being
	   recorded.

	   The fallback path matters: [dpma_docs] renders documents through a
	   different template that has no slot, and a cached page predating this
	   change will not have one either. When the slot is absent we create and
	   insert as before — a shift is worse than nothing, but nothing is worse
	   than a missing control. */
	const slot = document.querySelector('[data-dpma-highlight-slot]');

	/* ONE announcement channel (F4-13). The server-reserved slot carries an
	   empty `role="status"` text span: a live region that already exists
	   before it is filled, which is the reliable way to get a result
	   announced, so filling it IS the announcement. Also calling
	   announceToScreenReader() spoke every result twice. The live region is
	   the text span only — the toggle button is appended to the bar beside
	   it, because a control inside a live region is re-read with every
	   update. The fallback bar has no live-region role (it is created and
	   inserted after the fact, which assistive technology does not reliably
	   announce), so it is the one path that announces explicitly.

	   A cached page from before the live region moved to the span has a slot
	   without one; create the span there so the text still has a home (that
	   older slot is itself the live region, so the fill still announces). */
	let slotText = slot
		? slot.querySelector('.dpma-highlight-bar__text')
		: null;
	if (slot && !slotText) {
		slotText = document.createElement('span');
		slotText.className = 'dpma-highlight-bar__text';
		slot.appendChild(slotText);
	}

	if (count === 0) {
		/* Zero matches now SAYS so rather than leaving the reserved slot blank.
		   The reader followed a search result expecting a highlight; silence is
		   the most confusing possible response, and collapsing the slot would
		   reintroduce the shift in exactly that case. Only meaningful when the
		   server reserved a slot — without one there is nothing to fill and
		   inserting a bar to report a negative would be noise. */
		if (slotText) {
			slotText.textContent = formatPositional(
				i18n.highlightNoMatchesFor || '',
				query
			);
		}
		return;
	}

	if (count > 0) {
		const bar = slot || document.createElement('div');
		if (!slot) {
			bar.className = 'dpma-highlight-bar';
		}

		const text = slotText || document.createElement('span');
		text.className = 'dpma-highlight-bar__text';
		/* The plural form comes from the server's table for the site language
		   (few/many locales included); with no table the text is empty. */
		text.textContent = fillTokens(
			pluralText( i18n.highlightResultPlural, count, '', '' ),
			{ count, query }
		);

		const btn = document.createElement('button');
		btn.type = 'button';
		btn.className = 'dpma-highlight-bar__toggle';
		btn.textContent = i18n.hideHighlights || '';

		btn.addEventListener('click', function () {
			const isOff = body.classList.toggle('dpma-highlights-off');
			btn.textContent = isOff
				? i18n.showHighlights || ''
				: i18n.hideHighlights || '';
			/* The control is an action button whose name always says what the
			   next press does (Hide / Show highlights). It carries no separate
			   pressed state: one alongside a name that already flips states the
			   same fact twice, with opposite polarity. With the
			   server slot, the button sits outside the live region and its name
			   change is conveyed to the focused user directly; the fallback
			   path keeps its explicit announcement as before. */
			if (!slot) {
				announceToScreenReader(
					isOff
						? i18n.highlightsHidden || ''
						: i18n.highlightsVisible || ''
				);
			}
		});

		if (!slotText) {
			bar.appendChild(text);
		}
		bar.appendChild(btn);

		/* Only insert when the server did not reserve a slot — appending to the
		   existing one is what makes this shift-free. */
		if (!slot) {
			body.parentNode.insertBefore(bar, body);
		}

		// Scroll to first match. Respect prefers-reduced-motion (M-F-7).
		const firstMark = body.querySelector('.dpma-search-highlight');
		if (firstMark) {
			const prefersReduced = window.matchMedia(
				'(prefers-reduced-motion: reduce)'
			).matches;
			firstMark.scrollIntoView({
				behavior: prefersReduced ? 'auto' : 'smooth',
				block: 'center',
			});
		}

		if (!slot) {
			announceToScreenReader(text.textContent);
		}
	}
}
