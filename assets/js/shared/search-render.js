/**
 * Search result rendering.
 *
 * The one implementation of a search result item: the highlighted title and
 * excerpt, and the result link (portal-context URL when the search sits in a
 * portal, the permalink otherwise, carrying the highlight term). The keyword
 * search renders every result through it.
 *
 * Built from DOM nodes and text nodes only — no HTML strings.
 *
 * @module dpma-search-render
 * @package
 */

import { highlightPattern, highlightTerms, safeHref } from 'dpma-utils';

/**
 * Build a DocumentFragment containing highlighted text nodes and <mark> elements.
 *
 * Operates on raw (unescaped) text — no prior HTML escaping needed. Terms and
 * matching come from highlightTerms() / highlightPattern(), the rule the
 * document-page highlighter shares.
 *
 * @param {string} text  - Plain text to display.
 * @param {string} query - Raw search query.
 * @return {DocumentFragment} Fragment with text nodes and <mark> elements.
 */
export function createHighlightedFragment(text, query) {
	const fragment = document.createDocumentFragment();
	const value = String(text || '');
	if (!value) {
		return fragment;
	}

	const words = highlightTerms(query);

	if (!words.length) {
		fragment.appendChild(document.createTextNode(value));
		return fragment;
	}

	const pattern = highlightPattern(words);

	let lastIndex = 0;
	let match;
	while ((match = pattern.exec(value)) !== null) {
		const start = match.index + match[1].length;
		if (start > lastIndex) {
			fragment.appendChild(
				document.createTextNode(value.slice(lastIndex, start))
			);
		}
		const mark = document.createElement('mark');
		mark.textContent = match[2];
		fragment.appendChild(mark);
		lastIndex = start + match[2].length;
	}
	if (lastIndex < value.length) {
		fragment.appendChild(document.createTextNode(value.slice(lastIndex)));
	}
	return fragment;
}

/**
 * Query keys that mark a permalink as non-pretty: the post is named in the query.
 * Kept in step with Search_Results::portal_url().
 */
const NON_PRETTY_PERMALINK_KEYS = [
	'p',
	'page_id',
	'attachment_id',
	'post_type',
	'name',
	'pagename',
];

/**
 * Derive the portal-context URL for a search result, or null when it cannot be
 * derived.
 *
 * Returning null rather than a best-effort guess is the point: a caller deciding
 * whether to cancel the browser's own navigation needs "cannot derive" to be
 * expressible (JS-A-06).
 *
 * The slug is NOT pattern-validated: valid WordPress slugs may contain uppercase
 * letters, underscores or percent-encoded non-ASCII. The last path segment of a
 * same-origin permalink IS the slug; the checks that remain are the ones that
 * actually distinguish derivable from not.
 *
 * @param {string} href       - The result's permalink.
 * @param {string} portalBase - Portal base URL from data-dpma-portal-base.
 * @return {string|null} Portal URL, or null when it cannot be derived.
 */
export function derivePortalUrl(href, portalBase) {
	let parsed;
	try {
		parsed = new URL(String(href), window.location.origin);
	} catch (e) {
		return null;
	}

	// Off-site links are never ours to rewrite.
	if (parsed.origin !== window.location.origin) {
		return null;
	}

	/* A portal base with a query string (`…?page_id=5/`) cannot take a slug
	   path: portal document URLs exist only as rewrite rules. */
	if (String(portalBase || '').includes('?')) {
		return null;
	}

	/* A non-pretty permalink (`/?p=123`, `/sub/?page_id=7`) names its post in
	   the query, so its path has no slug segment to lift: the last segment is
	   the install's directory, or absent. Mirrors Search_Results::portal_url().
	   Other query parameters (`?lang=fr`) do not change the path, so they are
	   left alone. */
	for (const key of NON_PRETTY_PERMALINK_KEYS) {
		if (parsed.searchParams.has(key)) {
			return null;
		}
	}

	const segments = parsed.pathname.split('/').filter(Boolean);
	const slug = segments.pop();
	if (!slug) {
		return null;
	}

	const target = safeHref(
		String(portalBase || '').replace(/\/$/, '') + '/' + slug + '/'
	);
	return '#' === target ? null : target;
}

/**
 * Compose a result link: the portal-context URL when a portal base is given and
 * one can be derived, the permalink otherwise, carrying the highlight term.
 *
 * Built with the URL API rather than string concatenation. A permalink under
 * NON-PRETTY permalinks is already `…/?p=123`, so appending '?highlight=…'
 * produced `…/?p=123?highlight=foo`, a malformed URL whose highlight value the
 * document page never parses (JS-A-09).
 *
 * @param {string} url          - The result permalink.
 * @param {string} query        - Search query to highlight, may be empty.
 * @param {string} [portalBase] - Portal base URL, or ''.
 * @return {string} A safe href, or '#' when the URL is not http(s).
 */
export function resultHref(url, query, portalBase) {
	const raw = String(url || '');
	if ('#' === safeHref(raw)) {
		return '#';
	}
	const portal = portalBase ? derivePortalUrl(raw, portalBase) : null;
	const target = portal || raw;
	const term = String(query || '').trim();
	if (!term) {
		return target;
	}
	try {
		const parsed = new URL(target, window.location.origin);
		parsed.searchParams.set('highlight', term);
		return safeHref(parsed.href);
	} catch (e) {
		// Unparseable despite passing safeHref — return it unhighlighted
		// rather than corrupting it.
		return target;
	}
}

/**
 * Render search result items.
 *
 * Each item is a `role="listitem"` with the result's highlighted title link and
 * excerpt. The caller supplies the `role="list"` container.
 *
 * Portal context is resolved HERE, at render time, so each link carries its real
 * destination (and the highlight term): modifier-clicks, middle-click and "open
 * in new tab" work natively, with no click interception (JS26-F6-13).
 *
 * @param {Array}  items             - Result items ({ title, url, excerpt }).
 * @param {Object} [opts]            - Render options.
 * @param {string} [opts.query]      - Query used for highlighting and the link's highlight term.
 * @param {string} [opts.portalBase] - Portal base URL, or ''. When set, each link points at its portal-context URL.
 * @return {DocumentFragment} Fragment of result items.
 */
export function renderResultItems(items, opts) {
	const query = (opts && opts.query) || '';
	const portalBase = (opts && opts.portalBase) || '';
	const fragment = document.createDocumentFragment();

	(items || []).forEach(function (item) {
		if (!item) {
			return;
		}
		const div = document.createElement('div');
		div.className = 'dpma-search-result-item';
		div.setAttribute('role', 'listitem');

		const a = document.createElement('a');
		a.href = resultHref(item.url, query, portalBase);
		if (portalBase) {
			// Marks the link as already resolved against the portal base, so a
			// click fallback for unresolved links leaves it alone.
			a.dataset.dpmaPortalResolved = '1';
		}
		a.className = 'dpma-search-result-title';
		a.appendChild(createHighlightedFragment(item.title || '', query));
		div.appendChild(a);

		if (item.excerpt) {
			const p = document.createElement('p');
			p.className = 'dpma-search-result-excerpt';
			p.appendChild(createHighlightedFragment(item.excerpt, query));
			div.appendChild(p);
		}

		fragment.appendChild(div);
	});

	return fragment;
}
