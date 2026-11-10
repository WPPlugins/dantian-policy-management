/**
 * Suggestion moderation admin behaviours.
 *
 * Two independent enhancements, each a no-op when its markup is absent:
 *
 *  1. Confirm gate — on the Moderation review screen, any submit button with
 *     `data-dpma-requires-confirm="<checkbox-id>"` stays disabled until that
 *     checkbox is ticked. Protects the destructive "Apply As-Is" action; the
 *     server enforces the same confirmation, so this is UX only.
 *
 *  2. Floating suggestion panel — on the document edit screen, when a suggestion
 *     is being integrated, the "Suggestion to Integrate" meta box is lifted into
 *     a fixed, collapsible panel pinned to the side of the screen so the
 *     suggested content stays visible while the editor scrolls and edits. It can
 *     be collapsed to a slim tab on the edge and pulled back out. The meta box
 *     remains the no-JS fallback.
 *
 * @module @dpma/admin-suggestion-moderation
 * @package
 */

import { getConfig } from 'dpma-config';

/* ---- 1. Confirm gate ------------------------------------------------- */

function initConfirmGates() {
	const buttons = document.querySelectorAll(
		'[data-dpma-requires-confirm]'
	);
	buttons.forEach( function ( button ) {
		const checkboxId = button.getAttribute(
			'data-dpma-requires-confirm'
		);
		const checkbox = document.getElementById( checkboxId );
		if ( ! checkbox ) {
			return;
		}
		const sync = function () {
			button.disabled = ! checkbox.checked;
		};
		sync();
		checkbox.addEventListener( 'change', sync );
	} );
}

/* ---- 2. Floating suggestion panel ------------------------------------ */

function strings() {
	const data = getConfig( 'dpma-suggestion-panel-config' );
	return {
		title: data.title || '',
		collapse: data.collapse || '',
		expand: data.expand || '',
	};
}

/**
 * Whether the block editor's settings sidebar (Document / Block) is open.
 *
 * Reads the editor store rather than a core-internal class name: the class the
 * sidebar renders under has changed between WordPress releases (`.edit-post-sidebar`
 * before 6.6, `.editor-sidebar` after), and the store answer does not depend on
 * the sidebar having mounted yet. `wp.data` is a classic-script global, so it is
 * feature-detected; in the classic editor (no `core/edit-post` store) this falls
 * through to a DOM probe that matches either class and finds nothing there.
 *
 * @return {boolean} True when the settings sidebar is open.
 */
function isSettingsSidebarOpen() {
	const data = window.wp && window.wp.data;
	if ( data && 'function' === typeof data.select ) {
		const editPost = data.select( 'core/edit-post' );
		if (
			editPost &&
			'function' === typeof editPost.isEditorSidebarOpened
		) {
			return !! editPost.isEditorSidebarOpened();
		}
	}
	return !! document.querySelector(
		'.interface-interface-skeleton__sidebar :is( .editor-sidebar, .edit-post-sidebar )'
	);
}

function initFloatingPanel() {
	const metaBox = document.getElementById( 'dpma_pending_suggestion' );
	if ( ! metaBox ) {
		return;
	}
	const inside = metaBox.querySelector( '.inside' );
	if ( ! inside ) {
		return;
	}

	/* The labels come from the server-printed island. Without them the panel
	   would have unnamed controls, so leave the meta box (the no-JS fallback)
	   as the active surface rather than ship English literals. */
	const i18n = strings();
	if ( ! i18n.title || ! i18n.collapse || ! i18n.expand ) {
		return;
	}

	// Hide the original meta box from view (kept in the DOM for fallback /
	// no-JS, but the floating panel is the active surface once JS runs).
	metaBox.classList.add( 'dpma-suggestion-metabox-hoisted' );

	const panel = document.createElement( 'aside' );
	panel.className = 'dpma-suggestion-float dpma-admin-root';
	// Needed so BOTH controls can name what they toggle (JS-C-13).
	panel.id = 'dpma-suggestion-float-panel';
	panel.setAttribute( 'aria-label', i18n.title );

	// Header with title + collapse toggle.
	const header = document.createElement( 'div' );
	header.className = 'dpma-suggestion-float__header';

	const heading = document.createElement( 'span' );
	heading.className = 'dpma-suggestion-float__title';
	heading.textContent = i18n.title;
	header.appendChild( heading );

	const collapseBtn = document.createElement( 'button' );
	collapseBtn.type = 'button';
	collapseBtn.className = 'dpma-suggestion-float__toggle';
	collapseBtn.setAttribute( 'aria-expanded', 'true' );
	collapseBtn.setAttribute( 'aria-controls', 'dpma-suggestion-float-panel' );
	collapseBtn.setAttribute( 'aria-label', i18n.collapse );
	const collapseIcon = document.createElement( 'span' );
	collapseIcon.className = 'dashicons dashicons-arrow-right-alt2';
	collapseIcon.setAttribute( 'aria-hidden', 'true' );
	collapseBtn.appendChild( collapseIcon );
	header.appendChild( collapseBtn );

	// Body — move the meta box's inner content into the panel so the
	// server-rendered suggestion (content + note + changelog) is reused
	// verbatim, including its existing <details> and Cancel link.
	const body = document.createElement( 'div' );
	body.className = 'dpma-suggestion-float__body';
	while ( inside.firstChild ) {
		body.appendChild( inside.firstChild );
	}

	panel.appendChild( header );
	panel.appendChild( body );

	// Collapsed "tab" the user pulls the panel back out from.
	const tab = document.createElement( 'button' );
	tab.type = 'button';
	tab.className = 'dpma-suggestion-float__tab dpma-admin-root';
	tab.setAttribute( 'aria-label', i18n.expand );
	/* The tab is the ONLY control visible in the collapsed state, and it
	   carried neither aria-expanded nor aria-controls — so the element
	   advertising the state (collapseBtn) was `hidden` and unreachable exactly
	   when the state was `false`, and a screen-reader user was left with an
	   unlabelled control and no indication of what it did (JS-C-13). Both
	   controls now point at the panel and both keep the state in sync. */
	tab.setAttribute( 'aria-expanded', 'false' );
	tab.setAttribute( 'aria-controls', 'dpma-suggestion-float-panel' );
	tab.hidden = true;
	const tabIcon = document.createElement( 'span' );
	tabIcon.className = 'dashicons dashicons-text-page';
	tabIcon.setAttribute( 'aria-hidden', 'true' );
	const tabLabel = document.createElement( 'span' );
	tabLabel.className = 'dpma-suggestion-float__tab-label';
	tabLabel.textContent = i18n.title;
	tab.append( tabIcon, tabLabel );

	const setCollapsed = function () {
		panel.hidden = true;
		tab.hidden = false;
		collapseBtn.setAttribute( 'aria-expanded', 'false' );
		tab.setAttribute( 'aria-expanded', 'false' );
	};
	const collapse = function () {
		setCollapsed();
		tab.focus();
	};
	const expand = function () {
		panel.hidden = false;
		tab.hidden = true;
		collapseBtn.setAttribute( 'aria-expanded', 'true' );
		tab.setAttribute( 'aria-expanded', 'true' );
		collapseBtn.focus();
	};

	collapseBtn.addEventListener( 'click', collapse );
	tab.addEventListener( 'click', expand );
	/* Scoped to the panel. A document-level Escape handler closed this panel
	   from anywhere on the edit screen — including out of a modal or a field
	   the user was actually in — so it now only acts when focus is inside the
	   panel it collapses (JS-C-13). */
	document.addEventListener( 'keydown', function ( event ) {
		if ( 'Escape' !== event.key || panel.hidden ) {
			return;
		}
		const active = ( panel.ownerDocument || document ).activeElement;
		if ( panel.contains( active ) ) {
			collapse();
		}
	} );

	/* Place the panel and its tab at the START of the editing surface, not the
	   end of <body>. Both are position: fixed, so where they sit in the DOM has
	   no visual effect — but it decides tab order, and at the end of <body> they
	   came after the entire editor UI, so a keyboard user had to tab through all
	   of it to reach the suggestion they were there to integrate. The classic
	   editor's #poststuff and the block editor's skeleton body are the
	   outermost containers that hold the editing UI; <body> remains the
	   fallback. */
	const anchor =
		document.getElementById( 'poststuff' ) ||
		document.querySelector( '.interface-interface-skeleton__body' ) ||
		document.body;
	anchor.insertBefore( panel, anchor.firstChild );
	panel.after( tab );

	/* Start as the slim tab, without moving focus, wherever an expanded panel
	   would cover the editing surface: a narrow viewport (the panel spans the
	   screen there) or the block editor's settings sidebar being open (the panel
	   would sit over it). An author-opened overlay that hides the focused
	   control fails WCAG 2.2 SC 2.4.11; the tab still expands it on click. */
	if (
		window.matchMedia( '(max-width: 782px)' ).matches ||
		isSettingsSidebarOpen()
	) {
		setCollapsed();
	}
}

/* ---- Init ------------------------------------------------------------ */

// In the block editor, classic meta boxes are relocated into the meta-box
// area after the editor initialises, so the suggestion meta box may not be
// in the DOM yet at DOMContentLoaded. Poll briefly for it, then give up.
function waitForPanel( attempts ) {
	if ( document.getElementById( 'dpma_pending_suggestion' ) ) {
		initFloatingPanel();
		return;
	}
	if ( attempts <= 0 ) {
		return;
	}
	window.setTimeout( function () {
		waitForPanel( attempts - 1 );
	}, 300 );
}

function init() {
	initConfirmGates();
	waitForPanel( 20 );
}

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}
