/**
 * Tab Navigation Module — WordPress Interactivity API store.
 *
 * ARIA-compliant tab/panel switching with full keyboard navigation, expressed
 * declaratively. State is a single `activeId` (the active panel's id) held in
 * the tablist region's `data-wp-context`. Each tab and panel carries its OWN
 * `data-wp-context` with its `panelId`, and derives selected/hidden purely by
 * comparing the inherited `activeId` to its own `panelId` — `getContext()` only,
 * no `getElement()`. Reading reactive context signals (rather than the live DOM)
 * is what lets the bindings re-evaluate once the store's context initialises,
 * which keeps the server-rendered initial state correct through hydration.
 *
 * Server-rendered markup contract (see render_hub_tabs_menu / _content):
 *   - region:  data-wp-interactive="dpma/tabs"
 *              data-wp-context='{ "activeId": "<initial panel id>" }'
 *   - tab:     data-wp-context='{ "panelId": "<panel id>" }'
 *              data-wp-on--click / --keydown,
 *              data-wp-bind--aria-selected / --tabindex,
 *              data-wp-class--dpma-tab-active
 *   - panel:   data-wp-context='{ "panelId": "<panel id>" }'
 *              data-wp-bind--hidden, data-wp-class--dpma-tabs__item-open
 *
 * Keyboard roving-focus stays an action (the Interactivity API does not abstract
 * arrow-key navigation); the DOM re-paint it used to drive imperatively is now
 * automatic from the single `activeId` write. It calls `preventDefault()` on the
 * keydown (so arrow keys do not also scroll the page), so it is wrapped in
 * `withSyncEvent()` to keep synchronous event access as the Interactivity API
 * moves actions to asynchronous dispatch.
 *
 * @module @dpma/frontend-tabs
 * @package
 */

import * as interactivity from '@wordpress/interactivity';
import { withSyncEventIfAvailable } from 'dpma-utils';

const { store, getContext, getElement } = interactivity;

/**
 * Tell the page the tabs store is running.
 *
 * The hub's head script (assets/js/hub/js-marker.js) sets a `dpma-tabs-js`
 * marker before first paint so hub.css hides the inactive panels from the
 * first frame, and withdraws it unless `dpma-tabs-ready` is present by `load`
 * (or at once, if a module fetch fails), so a tabs module that never loads
 * (blocked, 404, a script error) leaves every panel reachable instead of
 * hidden behind a strip of dead tabs. It is independent of the hub module's
 * own `dpma-js` / `dpma-hub-ready` pair. Setting both here also restores the
 * enhanced state if the store loads after the marker was withdrawn.
 */
function markTabsReady() {
	document.documentElement.classList.add( 'dpma-tabs-js', 'dpma-tabs-ready' );
}

markTabsReady();

const { state } = store( 'dpma/tabs', {
	state: {
		/**
		 * True when this tab/panel's own panel is the active one.
		 *
		 * @return {boolean} Whether this element is selected.
		 */
		get isSelected() {
			const ctx = getContext();
			return ctx.activeId === ctx.panelId;
		},

		/**
		 * Roving tabindex: only the active tab is in the tab order.
		 *
		 * @return {number} 0 for the active tab, -1 otherwise.
		 */
		get tabIndex() {
			return state.isSelected ? 0 : -1;
		},

		/**
		 * Panels are hidden unless selected (separate getter because directive
		 * values cannot carry a `!` expression).
		 *
		 * @return {boolean} Whether this panel should be hidden.
		 */
		get isHidden() {
			const ctx = getContext();
			return ctx.activeId !== ctx.panelId;
		},
	},

	actions: {
		/**
		 * Activate this tab by writing its panel id to the region's shared
		 * `activeId`. The write propagates to the inherited context, so every
		 * tab/panel re-evaluates from the one change.
		 */
		activate() {
			const ctx = getContext();
			ctx.activeId = ctx.panelId;
		},

		/**
		 * Keyboard navigation: Arrow/Home/End move the active tab (roving
		 * focus). Computes the target tab from the DOM, updates state, moves
		 * focus — the aria/tabindex/hidden re-paint is reactive.
		 *
		 * @param {KeyboardEvent} event - The keydown event.
		 */
		onKeydown: withSyncEventIfAvailable( interactivity, function ( event ) {
			const navKeys = [
				'ArrowLeft',
				'ArrowRight',
				'ArrowUp',
				'ArrowDown',
				'Home',
				'End',
			];
			if ( ! navKeys.includes( event.key ) ) {
				return;
			}

			const { ref } = getElement();
			const tablist = ref.closest( '[role="tablist"]' );
			if ( ! tablist ) {
				return;
			}
			const tabs = Array.from(
				tablist.querySelectorAll( '[role="tab"]' )
			);
			const current = tabs.indexOf( ref );
			if ( current === -1 ) {
				return;
			}

			event.preventDefault();

			let target = current;
			switch ( event.key ) {
				case 'ArrowLeft':
				case 'ArrowUp':
					target = current <= 0 ? tabs.length - 1 : current - 1;
					break;
				case 'ArrowRight':
				case 'ArrowDown':
					target = current >= tabs.length - 1 ? 0 : current + 1;
					break;
				case 'Home':
					target = 0;
					break;
				case 'End':
					target = tabs.length - 1;
					break;
			}

			const nextTab = tabs[ target ];
			if ( ! nextTab ) {
				return;
			}
			getContext().activeId = nextTab.getAttribute( 'aria-controls' );
			nextTab.focus();
		} ),
	},
} );
