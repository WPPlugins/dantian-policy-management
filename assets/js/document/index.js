/**
 * Document Single View Entry Point.
 *
 * @module @dpma/document
 * @package
 */

import { initReadingProgress } from 'dpma-reading-progress';

function init() {
	// TOC migrated to the dpma/toc Interactivity store (self-registers on
	// import, enqueued by the document template) — no imperative init here.
	initReadingProgress();

	/* The highlighter only has work on a search arrival, so it is fetched on
	   demand rather than shipped as a static dependency of every document view.
	   The condition is the one initSearchHighlight() itself tests first, so a
	   page without a slot (a theme that skips the render slot, a cached page)
	   still highlights; the server preloads the module only for these requests. */
	const highlight = new URLSearchParams(window.location.search).get(
		'highlight'
	);
	if (highlight && highlight.trim()) {
		import('dpma-search-highlight').then(
			function (m) {
				m.initSearchHighlight();
			},
			function () {}
		);
	}
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', init);
} else {
	init();
}
