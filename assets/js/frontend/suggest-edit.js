/**
 * Suggest Edit — WordPress Interactivity API store (dpma/suggest).
 *
 * REBUILD (2026-06-08): the modal was previously built entirely in JS
 * (`createElement`×18, appended to <body>). It is now **server-rendered** inside
 * the `.dpma-suggest-edit` region (trigger + dialog share one context), and the
 * interaction is declarative: open/close (`isOpen` → `hidden`), the status
 * message/tone, and the submit-button label/disabled state all bind to context.
 * The irreducibly-imperative a11y machinery — focus-trap, focus-restore, ESC,
 * focus-on-open — and the `dpma_submit_suggestion` fetch stay in actions (events
 * run after hydration, so `getElement()` is safe there). All strings are
 * precomputed, fully translated, into context — no in-JS i18n.
 *
 * Per-document: one trigger + one modal per `.dpma-suggest-edit` region, so
 * state lives in the region CONTEXT (not global), and document_id / nonce are
 * server-rendered straight into the form.
 *
 * No-JS path (F-S8-03): the trigger is a link that renders the form inline and
 * open (`?dpma_suggest=1`), and the form posts to admin-post.php under the same
 * action. `open()` and `submit()` cancel those defaults and run the dialog and
 * the admin-ajax request instead. A page loaded with the inline form starts with
 * `context.inline` set: the dialog sits in the page flow, not modal, so Esc and
 * backdrop clicks leave it alone; opening it from the trigger turns it back into
 * the overlay.
 *
 * @module @dpma/frontend-suggest-edit
 * @package
 */

import * as interactivity from '@wordpress/interactivity';
import { announceToScreenReader, withSyncEventIfAvailable } from 'dpma-utils';
import { openModal } from 'dpma-modal';
import { showToast } from 'dpma-toast';
import { errorText, postMultipart } from 'dpma-fetch-helpers';

const { store, getContext, getElement } = interactivity;

// One open modal at a time per page — the openModal() handle for it, whose
// cleanup() is the single lifecycle exit.
let modalHandle = null;

// The not-yet-completed open started by focusModalWhenVisible(): a cancel
// handle for its MutationObserver and rAF poll. Cleared when the open settles
// or is cancelled; doClose() and the next open cancel it, so a dialog the user
// dismissed before it became visible is never opened behind their back.
let pendingOpen = null;

// The post-success auto-close timer. Tied to the dialog lifecycle: cleared by
// doClose() and open() so it can never close, or steal focus from, a dialog
// the user has since dismissed or reopened (JS26-F6-10).
let closeTimer = null;

// Regions whose submit request is still in flight. Kept outside the context so
// open() can tell "stale busy flag" from "request genuinely outstanding".
const pendingRegions = new WeakSet();

function cancelPendingOpen() {
	if ( pendingOpen !== null ) {
		pendingOpen.cancel();
		pendingOpen = null;
	}
}

function clearCloseTimer() {
	if ( closeTimer !== null ) {
		window.clearTimeout( closeTimer );
		closeTimer = null;
	}
}

/**
 * Move focus into the dialog once it is actually visible, then trap it.
 *
 * The `hidden` attribute is cleared by the async `data-wp-bind--hidden`
 * re-render, which is NOT guaranteed to have flushed by the first animation
 * frame after `ctx.isOpen = true`. Focusing a still-`hidden` field is a silent
 * no-op (focus stays on the trigger), so we retry across a few frames until the
 * dialog is laid out, then focus its first field — falling back to the dialog
 * element itself so focus always lands inside the modal (WCAG 2.4.3 / dialog
 * focus-on-open). Without this, focus-on-open races and intermittently fails.
 *
 * The wait is cancellable (`pendingOpen`): closing, or opening again, before the
 * dialog became visible abandons it. Visibility is only ever *observed* here —
 * the Interactivity `hidden` binding owns it, and the wait never reveals the
 * dialog itself, so it cannot override a close.
 *
 * @param {HTMLElement} modal - The `.dpma-suggest-modal` dialog element.
 */
function focusModalWhenVisible( modal ) {
	cancelPendingOpen();
	if ( ! modal ) {
		return;
	}
	// The dialog is a fixed-position overlay, so `offsetParent` is always null —
	// the reliable "now visible" signal is the `hidden` attribute (cleared by the
	// async `data-wp-bind--hidden` re-render), plus a computed-display guard.
	const isVisible = () =>
		! modal.hidden && window.getComputedStyle( modal ).display !== 'none';

	function applyFocus() {
		// The best-effort timeout path can arrive while the dialog is still
		// hidden (closed meanwhile, or never laid out). Revealing it is not this
		// function's job — openModal() un-hides what it opens — so bail.
		if ( ! isVisible() ) {
			return;
		}
		const field = modal.querySelector( '#dpma-suggest-content' );

		/* The whole dialog contract now comes from `dpma-modal` — trap,
		   background inertness, ARIA, and focus return — instead of this module
		   re-implementing pieces of it (audit 2026-08-12, JS-C-02).

		   Visibility stays owned by the Interactivity API here: `hidden` is
		   bound declaratively via data-wp-bind--hidden, and openModal() is only
		   invoked once the binding has already revealed the dialog, so the two
		   drive `hidden` to the same value rather than fighting over it. */
		if ( ! modal.hasAttribute( 'tabindex' ) ) {
			// Fallback focus target, so focus is never left behind the modal.
			modal.setAttribute( 'tabindex', '-1' );
		}

		modalHandle = openModal( modal, {
			focusFirst:
				field && typeof field.focus === 'function' ? field : modal,
		} );
	}

	// Already laid out — focus synchronously.
	if ( isVisible() ) {
		applyFocus();
		return;
	}

	// Otherwise move focus the instant the async `data-wp-bind--hidden` re-render
	// reveals the dialog. A MutationObserver fires immediately on that flip (no
	// fixed frame budget to outrun under load — the old 20-frame poll was the
	// source of the intermittent focus-on-open failure). A bounded rAF poll backs
	// it up in case visibility flips via CSS rather than the `hidden` attribute,
	// and guarantees a best-effort focus even if the dialog never lays out.
	let settled = false;
	const handle = {
		cancel() {
			settled = true;
			observer.disconnect();
		},
	};
	const finish = () => {
		if ( settled ) {
			return;
		}
		handle.cancel();
		if ( pendingOpen === handle ) {
			pendingOpen = null;
		}
		applyFocus();
	};
	const observer = new window.MutationObserver( () => {
		if ( isVisible() ) {
			finish();
		}
	} );
	observer.observe( modal, {
		attributes: true,
		attributeFilter: [ 'hidden', 'class' ],
	} );
	const poll = ( attempt ) => {
		if ( settled ) {
			return;
		}
		if ( isVisible() || attempt >= 60 ) {
			finish();
			return;
		}
		window.requestAnimationFrame( () => poll( attempt + 1 ) );
	};
	pendingOpen = handle;
	window.requestAnimationFrame( () => poll( 1 ) );
}

/**
 * Find the dialog + trigger for the region an event element belongs to.
 *
 * @param {HTMLElement} el - Any element inside the `.dpma-suggest-edit` region.
 * @return {{region: HTMLElement, modal: HTMLElement, trigger: HTMLElement}} Parts.
 */
function parts( el ) {
	const region = el.closest( '.dpma-suggest-edit' );
	return {
		region,
		modal: region ? region.querySelector( '.dpma-suggest-modal' ) : null,
		trigger: region
			? region.querySelector( '.dpma-suggest-trigger' )
			: null,
	};
}

function doClose( ctx, fromEl ) {
	clearCloseTimer();
	// A dialog dismissed before its open completed must not open afterwards.
	cancelPendingOpen();
	ctx.isOpen = false;

	/* cleanup() is the single exit: it releases the trap, un-inerts the
	   background and restores focus to whatever was focused when the dialog
	   opened — which is the trigger. */
	if ( modalHandle ) {
		modalHandle.cleanup();
		modalHandle = null;
		return;
	}

	// Defensive: dialog closed without ever having completed its open path.
	const { trigger } = parts( fromEl );
	if ( trigger && typeof trigger.focus === 'function' ) {
		trigger.focus();
	}
}

store( 'dpma/suggest', {
	state: {
		/**
		 * @return {boolean} True when the dialog should be hidden.
		 */
		get isClosed() {
			return ! getContext().isOpen;
		},
		/**
		 * @return {boolean} True unless the dialog is the inline (no-JS) form.
		 */
		get ariaModal() {
			return ! getContext().inline;
		},
		/**
		 * @return {boolean} True when the status region has nothing to show.
		 */
		get statusHidden() {
			return ! getContext().status;
		},
		/**
		 * @return {boolean} True for a success status.
		 */
		get statusSuccess() {
			return getContext().statusType === 'success';
		},
		/**
		 * @return {boolean} True for an error status.
		 */
		get statusError() {
			return getContext().statusType === 'error';
		},
		/**
		 * @return {string} Submit-button label (swaps while saving).
		 */
		get submitLabel() {
			const ctx = getContext();
			return ctx.busy ? ctx.submittingText : ctx.submitText;
		},
	},

	actions: {
		/**
		 * Open the dialog: show it, reset, move focus, trap. Wrapped so its
		 * `preventDefault()` stops the trigger link's no-JS navigation.
		 *
		 * @param {MouseEvent} event - The trigger click.
		 */
		open: withSyncEventIfAvailable( interactivity, function ( event ) {
			event.preventDefault();
			const ctx = getContext();
			const { ref } = getElement();
			const { region, modal } = parts( ref );
			clearCloseTimer();
			ctx.status = '';
			ctx.statusType = '';
			// Only clear `busy` when nothing is in flight: closing with Esc
			// mid-request and reopening must not allow a second submission.
			ctx.busy = region ? pendingRegions.has( region ) : false;
			// From the trigger the dialog is always the overlay, even on a page
			// that rendered it inline.
			ctx.inline = false;
			ctx.isOpen = true;
			// Reset the form synchronously; the `hidden` binding clears on a
			// later async re-render, so move focus/trap only once the dialog is
			// actually visible (see focusModalWhenVisible — fixes the
			// focus-on-open race).
			if ( modal ) {
				const form = modal.querySelector( '.dpma-suggest-form' );
				if ( form ) {
					form.reset();
				}
			}
			focusModalWhenVisible( modal );
			announceToScreenReader( ctx.openedSr );
		} ),

		/** Close from the ×, Cancel, or backdrop — restores focus to the trigger. */
		close() {
			doClose( getContext(), getElement().ref );
		},

		/**
		 * Close when the backdrop (not the dialog content) is clicked.
		 *
		 * @param {MouseEvent} event - The click event.
		 */
		backdropClick( event ) {
			const { ref } = getElement();
			if ( event.target === ref && ! getContext().inline ) {
				doClose( getContext(), ref );
			}
		},

		/**
		 * ESC closes the open dialog.
		 *
		 * @param {KeyboardEvent} event - The keydown event.
		 */
		onKeydown( event ) {
			const ctx = getContext();
			if ( event.key === 'Escape' && ctx.isOpen && ! ctx.inline ) {
				doClose( ctx, getElement().ref );
			}
		},

		/**
		 * Submit the suggestion via admin-ajax; reflect status declaratively.
		 * Wrapped so its `preventDefault()` stops the native form post during
		 * dispatch.
		 *
		 * @param {SubmitEvent} event - The form submit event.
		 */
		submit: withSyncEventIfAvailable( interactivity, function ( event ) {
			event.preventDefault();
			const ctx = getContext();
			if ( ctx.busy ) {
				return;
			}
			// The admin-ajax URL comes from this region's own context (F-S8-04).
			// Without it the request cannot be sent: say so rather than leaving
			// Submit doing nothing.
			if ( ! ctx.ajaxUrl ) {
				ctx.status = ctx.errorFallback;
				ctx.statusType = 'error';
				announceToScreenReader( ctx.errorFallback, 'assertive' );
				return;
			}
			const { ref: form } = getElement();
			const { region } = parts( form );

			ctx.busy = true;
			ctx.status = '';
			ctx.statusType = '';
			if ( region ) {
				pendingRegions.add( region );
			}

			const formData = new FormData( form );
			// The form carries its own `action` for the no-JS admin-post; the
			// admin-ajax action has the same name.
			formData.set( 'action', 'dpma_submit_suggestion' );

			// Shared chokepoint: refuses a nonce-less POST, rejects non-2xx and
			// non-object bodies, and applies the request deadline.
			postMultipart( ctx.ajaxUrl, formData )
				.then( function ( data ) {
					if ( region ) {
						pendingRegions.delete( region );
					}
					if ( data.success ) {
						ctx.status =
							( data.data && data.data.message ) ||
							ctx.successFallback;
						ctx.statusType = 'success';
						// showToast() announces through the shared status region
						// (JS26-F7-01) — the only announcement of a success (F-S8-05).
						showToast( ctx.submittedSr, { type: 'success' } );
						if ( ! ctx.isOpen ) {
							// Dismissed while the request was in flight: nothing
							// left to close, just release the busy flag.
							ctx.busy = false;
							return;
						}
						clearCloseTimer();
						closeTimer = window.setTimeout( function () {
							closeTimer = null;
							doClose( ctx, form );
							ctx.busy = false;
						}, 2000 );
					} else {
						const message =
							( data.data && data.data.message ) ||
							ctx.errorFallback;
						ctx.status = message;
						ctx.statusType = 'error';
						ctx.busy = false;
						// The status line is visible text, not a live region: the
						// announcer is the one channel for the outcome (F-S8-05).
						announceToScreenReader( message, 'assertive' );
					}
				} )
				.catch( function ( err ) {
					if ( region ) {
						pendingRegions.delete( region );
					}
					// A refusal answers with its 4xx status and a server message
					// (Obs C-O1); anything else falls back to the generic text.
					const message = errorText( err, ctx.errorFallback );
					ctx.status = message;
					ctx.statusType = 'error';
					ctx.busy = false;
					announceToScreenReader( message, 'assertive' );
				} );
		} ),
	},
} );
