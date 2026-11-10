/**
 * Bookmarks (frontend) — WordPress Interactivity API store (dpma/bookmarks).
 *
 * Per-document bookmark TOGGLE. The button's visible state — `aria-label` /
 * `title`, the filled/empty star, and the busy-while-saving state — is
 * declarative, derived from a single `bookmarked` boolean in the button's
 * `data-wp-context`. The star is CSS: the server prints both inline SVG stars
 * and the stylesheet shows the one that matches the bound `data-bookmarked`
 * attribute, so the toggle needs no icon font. The server round-trip (`dpma_toggle_bookmark`) and the
 * toast stay imperative inside the action (the same boundary tabs uses for
 * keyboard nav and show-more uses for the reveal). Labels are precomputed,
 * fully translated, server-side into context — no in-JS i18n.
 *
 * State is derived from `getContext()` (reactive), never `getElement()`, so the
 * server-rendered initial label/icon survive hydration if the store registers
 * late (the toolkit late-hydration rule).
 *
 * The button is the submit button of an admin-post form
 * (`action=dpma_toggle_bookmark`), which is the no-JavaScript path; the action
 * prevents that submit and does the same toggle over AJAX instead. Because it
 * reads the event synchronously (`preventDefault()`), the action is wrapped in
 * `withSyncEvent()` — the Interactivity API is moving actions to asynchronous
 * dispatch, and an unwrapped action's `preventDefault()` would land after the
 * browser had already posted the form (a double toggle).
 *
 * Markup contract (see class-document-template render):
 *   <form class="dpma-bookmark-form" method="post" action="…/admin-post.php">
 *   <button type="submit" class="dpma-bookmark-toggle" data-wp-interactive="dpma/bookmarks"
 *           data-wp-context='{ "bookmarked": bool, "busy": false, "postId": N,
 *                              "addLabel": …, "removeLabel": …,
 *                              "addedToast": …, "removedToast": … }'
 *           data-wp-on--click="actions.toggle"
 *           data-wp-bind--aria-label="state.label" data-wp-bind--title="state.label"
 *           data-wp-bind--aria-disabled="context.busy"
 *           data-wp-bind--data-bookmarked="context.bookmarked">
 *     <svg class="dpma-icon dpma-icon--star-empty" …></svg>
 *     <svg class="dpma-icon dpma-icon--star-filled" …></svg>
 *   </button>
 *   </form>
 *
 * @module @dpma/frontend-bookmarks
 * @package
 */

import * as interactivity from '@wordpress/interactivity';
import { getConfig } from 'dpma-config';
import { errorText, postFormData } from 'dpma-fetch-helpers';
import { showToast } from 'dpma-toast';
import { getI18n, withSyncEventIfAvailable } from 'dpma-utils';

const { store, getContext } = interactivity;

/**
 * Show an error toast, or nothing when the server supplied no text: the
 * message is server-translated, so an empty one means there is nothing to say
 * (no in-JS English fallback).
 *
 * @param {string} message Translated message, possibly empty.
 */
function showErrorToast( message ) {
	if ( message ) {
		showToast( message, { type: 'error' } );
	}
}

store( 'dpma/bookmarks', {
	state: {
		/**
		 * Current aria-label / title for the button's state.
		 *
		 * @return {string} The label to display.
		 */
		get label() {
			const ctx = getContext();
			return ctx.bookmarked ? ctx.removeLabel : ctx.addLabel;
		},
	},

	actions: {
		/**
		 * Toggle this document's bookmark: POST to admin-ajax and, on success,
		 * flip `bookmarked` (which re-paints icon + label declaratively) and
		 * toast. `busy` marks the button aria-disabled for the round-trip (never
		 * native `disabled`, which would drop keyboard focus to the body); the
		 * action itself refuses a re-entrant click while busy. The button's
		 * native form post (the no-JS path) is prevented whenever the AJAX
		 * toggle runs or is already running, so a click never both posts and
		 * toggles; without the AJAX config the form post is left to happen.
		 * Wrapped in `withSyncEvent()` so that `preventDefault()` still runs
		 * during dispatch.
		 *
		 * @param {MouseEvent} event The click on the submit button.
		 */
		toggle: withSyncEventIfAvailable( interactivity, function ( event ) {
			const ctx = getContext();
			if ( ctx.busy ) {
				event.preventDefault();
				return;
			}
			const config = getConfig( 'dpma-frontend-config' );
			if ( ! ctx.postId || ! config.ajaxUrl || ! config.frontendNonce ) {
				return;
			}
			event.preventDefault();

			ctx.busy = true;

			const errorMessage = getI18n( config.i18n, 'error', '' );

			// postFormData() is the admin-ajax chokepoint: it enforces the nonce
			// field, rejects a non-2xx response and guarantees a plain object.
			postFormData(
				config.ajaxUrl,
				new URLSearchParams( {
					action: 'dpma_toggle_bookmark',
					nonce: config.frontendNonce,
					document_id: ctx.postId,
				} )
			)
				.then( function ( result ) {
					// A full list is answered with HTTP 200
					// {success:false,data:{message}}. The message is server-side
					// translated, so show it rather than failing silently.
					if ( ! result.success ) {
						showErrorToast( result.data?.message || errorMessage );
						return;
					}
					ctx.bookmarked = !! result.data?.bookmarked;
					showToast(
						ctx.bookmarked ? ctx.addedToast : ctx.removedToast,
						{ type: 'success' }
					);
				} )
				.catch( function ( err ) {
					// A refusal (expired nonce, signed out, invalid or hidden
					// document) answers with its 4xx status and a server-translated
					// message, shown as it is (Obs C-O1). A transport failure or a
					// malformed body has none: use the shared frontend i18n bag's
					// generic error string, which is still server-translated.
					showErrorToast( errorText( err, errorMessage ) );
				} )
				.finally( function () {
					ctx.busy = false;
				} );
		} ),
	},
} );
