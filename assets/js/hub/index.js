/**
 * Knowledge Hub Module.
 *
 * Two concerns:
 *   1. "Show more" disclosure — an Interactivity API store (dpma/hub).
 *      Category boxes link: they print their first rows and a "View all N"
 *      link to the category archive, with no toggle (PERF-F3). Uncategorised
 *      boxes toggle: they have no archive to link to, so they print every row
 *      and this store reveals the rows beyond the initial count. The server
 *      renders those rows visible (a reader without JavaScript can reach them)
 *      and this module collapses them once it has loaded (XD-php-008); hub.css
 *      hides them from the first paint on a JS-capable page, so there is no
 *      flash. The button's own state (aria-expanded + label) is declarative;
 *      the cross-DOM reveal (toggling `hidden` on items matched by class) stays
 *      imperative inside the action — the same boundary tabs uses for keyboard
 *      roving-focus.
 *   2. "Recently viewed" — a REST fetch that client-renders a list. That is a
 *      client-render concern (not server-rendered state), so it stays imperative.
 *
 * Hub document-type TABS were removed from this module: they are owned by the
 * dpma/tabs Interactivity store (assets/js/frontend/tabs.js), which binds the
 * same `.dpma-tabs-container`. This module previously carried a duplicate
 * imperative tab implementation; both ran on the hub and only agreed by luck.
 *
 * @module @dpma/hub
 * @package
 */

import * as interactivity from '@wordpress/interactivity';
import { getConfig } from 'dpma-config';
import { safeHref, withSyncEventIfAvailable } from 'dpma-utils';
import { fetchJSON, restEndpoint } from 'dpma-fetch-helpers';

const { store, getContext, getElement } = interactivity;

store( 'dpma/hub', {
	state: {
		/**
		 * The show-more button label for its current state. Both fully
		 * translated labels are precomputed server-side into the element's
		 * context, so there is no in-JS i18n.
		 *
		 * @return {string} The label to display.
		 */
		get showMoreLabel() {
			const ctx = getContext();
			return ctx.expanded ? ctx.hideLabel : ctx.showLabel;
		},
	},

	actions: {
		/**
		 * Toggle a "show remaining" group: flip the button's expanded state
		 * (drives aria-expanded + label declaratively) and reveal/hide the
		 * server-rendered items matched by the group's target class. Wrapped
		 * so its `preventDefault()` runs during dispatch.
		 *
		 * @param {Event} event - The click event.
		 */
		toggleShowMore: withSyncEventIfAvailable( interactivity, function ( event ) {
			event.preventDefault();
			const ctx = getContext();
			ctx.expanded = ! ctx.expanded;
			if ( ! ctx.target ) {
				return;
			}
			// Scoped to THIS button's own category box. The target class is not
			// unique per hub (the "uncategorised" box is always
			// `dpma-cat-uncategorised`), so a document-wide lookup let one hub's
			// button reveal another hub's items on a page with two [dpma_hub]
			// shortcodes (JS26-F6-14). CSS.escape(): the class comes from the
			// server's context and must not be able to break the selector.
			const { ref } = getElement();
			const scope = ref.closest( '.dpma-hub-category' ) || document;
			const selector = '.' + CSS.escape( ctx.target );
			scope.querySelectorAll( selector ).forEach( function ( item ) {
				item.hidden = ! ctx.expanded;
				item.classList.toggle( 'is-open', ctx.expanded );
			} );

			// The revealed rows sit BEFORE the toggle in DOM order (the control
			// conventionally follows the list), so the next Tab from the button
			// would skip past them. On expand, move focus to the first newly
			// revealed link — the same "focus the first new item" convention as
			// the search load-more. Collapse keeps focus on the button.
			if ( ctx.expanded ) {
				const firstRevealed = scope.querySelector( selector + ' a' );
				if ( firstRevealed ) {
					firstRevealed.focus();
				}
			}
		} ),
	},
} );

/**
 * Load the "Recently Viewed" section via REST API. Client-rendered from a fetch
 * — intentionally imperative (not an Interactivity surface).
 *
 * A page can hold more than one hub, and each prints its own box with a
 * per-render id (F-S8-08), so every box is found by class and filled from ONE
 * shared request — the list is the viewer's, not the hub's. A single id lookup
 * filled only the first box and left the second's skeleton, and its spoken
 * "Loading…", in place for good.
 *
 * The box is the last item of the sidebar grid, below the document tabs, so the
 * request waits until a box is within 300px of the viewport (S16-01): a reader
 * who never scrolls that far costs the server nothing. One IntersectionObserver
 * watches every box and disconnects on the first hit, so the shared request is
 * still sent once. Where IntersectionObserver is missing the request is sent at
 * once, as before.
 *
 * @param {Object} config - Hub config with restUrl, nonce, and i18n.
 */
function initRecentlyViewed( config ) {
	const containers = Array.from(
		document.querySelectorAll( '.dpma-hub-recently-viewed' )
	);
	if ( ! containers.length || ! config.restUrl || ! config.nonce ) {
		return;
	}

	if ( 'function' !== typeof window.IntersectionObserver ) {
		loadRecentlyViewed( containers, config );
		return;
	}

	const observer = new window.IntersectionObserver(
		function ( entries ) {
			if (
				! entries.some( function ( entry ) {
					return entry.isIntersecting;
				} )
			) {
				return;
			}
			observer.disconnect();
			loadRecentlyViewed( containers, config );
		},
		{ rootMargin: '300px 0px' }
	);
	containers.forEach( function ( container ) {
		observer.observe( container );
	} );
}

/**
 * Fetch the viewer's recently viewed documents once and fill every box.
 *
 * @param {HTMLElement[]} containers - Every `.dpma-hub-recently-viewed` box.
 * @param {Object}        config     - Hub config with restUrl, nonce, and i18n.
 */
function loadRecentlyViewed( containers, config ) {
	const i18n = config.i18n || {};

	// PERF-F24: fetch has THREE outcomes, not two — resolve, reject, and never
	// settle. A hung upstream, a captive portal intercept or a sleeping mobile
	// connection used to leave the skeleton in the DOM animating forever and the
	// "Loading…" string announced to a screen reader indefinitely. fetchJSON()
	// bounds the request with a deadline (kept at the original 8 s rather than
	// the helper's 60 s default — this is a decorative list, not an admin
	// operation) and rejects on a non-2xx status or a non-object body, so the
	// existing .catch() clears the skeleton exactly as it does for an error.
	//
	// restEndpoint(), not concatenation: under plain permalinks `restUrl` is
	// `…/?rest_route=/dpma/v1/`, and `+ 'recently-viewed?count=5'` would put the
	// query inside the route and 404 (JS26-F6-02).
	fetchJSON( restEndpoint( config.restUrl, 'recently-viewed', { count: 5 } ), {
		nonce: config.nonce,
		timeout: 8000,
	} )
		.then( function ( data ) {
			const docs = data.documents || [];
			containers.forEach( function ( container ) {
				clearRecentlyViewedPlaceholder( container );

				if ( ! docs.length ) {
					appendRecentlyViewedNote(
						container,
						'dpma-recently-viewed-empty',
						i18n.noRecentlyViewed || ''
					);
					return;
				}

				docs.forEach( function ( doc ) {
					const entry = document.createElement( 'div' );
					entry.className = 'dpma-hub-doc-entry';

					const link = document.createElement( 'a' );
					// REST-provided URL — scheme-validate (JS-01).
					link.href = safeHref( doc.url );
					link.textContent = doc.title;
					entry.appendChild( link );

					container.appendChild( entry );
				} );
			} );
		} )
		.catch( function () {
			// Say so, rather than leave a heading over a blank box with no
			// explanation (JS26-F6-15).
			containers.forEach( function ( container ) {
				clearRecentlyViewedPlaceholder( container );
				appendRecentlyViewedNote(
					container,
					'dpma-recently-viewed-empty dpma-recently-viewed-error',
					i18n.recentlyViewedError || ''
				);
			} );
		} );
}

/**
 * Clear a recently-viewed box's placeholder (the spoken "Loading…" line and the
 * reserved-height skeleton) before it is filled.
 *
 * @param {HTMLElement} container - One `.dpma-hub-recently-viewed` box.
 */
function clearRecentlyViewedPlaceholder( container ) {
	container
		.querySelectorAll(
			'.dpma-recently-viewed-loading, .dpma-recently-viewed-skeleton'
		)
		.forEach( function ( node ) {
			node.remove();
		} );
}

/**
 * Append a one-line note (empty or error) to a recently-viewed box.
 *
 * @param {HTMLElement} container - One `.dpma-hub-recently-viewed` box.
 * @param {string}      className - Class(es) for the note.
 * @param {string}      text      - The note's text.
 */
function appendRecentlyViewedNote( container, className, text ) {
	if ( ! text ) {
		return;
	}
	const note = document.createElement( 'p' );
	note.className = className;
	note.textContent = text;
	container.appendChild( note );
}

/**
 * Collapse the extra category rows the server rendered visible.
 *
 * Each "show more" button starts collapsed (`expanded: false` in its context),
 * so every `.dpma-hub-extra` starts hidden. `hidden` is what the show-more action
 * flips and what assistive technology reads; hub.css has already hidden the rows
 * visually on a JS-capable page, so this only catches up the markup.
 */
function collapseExtraRows() {
	document.querySelectorAll( '.dpma-hub-extra' ).forEach( function ( item ) {
		item.hidden = true;
		item.classList.remove( 'is-open' );
	} );
}

/**
 * Tell the page this module is running.
 *
 * The hub's head marker script (js-marker.js) marks the document `dpma-js` ahead of the markup so
 * hub.css can hide the extra rows from the first paint (tabs.js owns the
 * inactive panels, through its own `dpma-tabs-js` marker), and
 * then withdraws that marker unless `dpma-hub-ready` is present by `load` (or
 * at once, if a module fetch fails) — so a module that never loads (blocked,
 * 404, a script error) leaves every document reachable instead of hidden
 * behind a dead button. Setting both here also restores the enhanced state if
 * the module runs after the marker was withdrawn.
 */
function markHubReady() {
	document.documentElement.classList.add( 'dpma-js', 'dpma-hub-ready' );
}

function init() {
	markHubReady();
	collapseExtraRows();
	initRecentlyViewed( getConfig( 'dpma-hub-config' ) );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
