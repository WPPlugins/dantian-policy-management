/**
 * Toast Notification Module.
 *
 * Provides a non-intrusive, accessible notification system for frontend actions.
 * Supports success, error, and info variants with auto-dismiss and keyboard close.
 *
 * @module dpma-toast
 * @package
 */

import { announceToScreenReader, getI18n } from 'dpma-utils';
import { getConfig } from 'dpma-config';

/**
 * Toast container element reference.
 *
 * @type {HTMLElement|null}
 */
let container = null;

/**
 * Auto-dismiss delay in milliseconds, for success and info toasts. Error
 * toasts are persistent by default (see showToast()).
 *
 * @type {number}
 */
const DISMISS_DELAY = 4000;

/**
 * Shortest time a toast stays up after a hover or focus pause ends, so the
 * reader is never handed back a toast that is about to vanish.
 *
 * @type {number}
 */
const MIN_RESUME_DELAY = 2000;

/**
 * The only toast types this module renders. Anything else falls back to
 * 'info' — see the className note in showToast().
 *
 * @type {string[]}
 */
const TOAST_TYPES = [ 'success', 'error', 'info' ];

/**
 * Default icon map for toast types.
 *
 * @type {Object<string, string>}
 */
const ICONS = {
	success: '\u2713',
	error: '\u2717',
	info: '\u2139',
};

/**
 * Accessible name for the dismiss button.
 *
 * Read from the `dpma-frontend-config` island's `i18n` bag, the plugin's
 * Script Module i18n channel (a module cannot use wp.i18n). A page whose
 * island lacks the key gets an empty label, never English copy.
 *
 * @return {string} Localised label.
 */
function getDismissLabel() {
	const config = getConfig('dpma-frontend-config');
	return getI18n(config.i18n, 'dismissNotification', '');
}

/**
 * Ensure the toast container exists in the DOM.
 *
 * The container is deliberately NOT a live region. Announcements go through
 * `announceToScreenReader()` (the persistent, shared status region), which is
 * the single announcement channel. A live container as well would read every
 * toast twice, and a live region created in the same tick as its first
 * content is the pattern assistive tech announces unreliably anyway.
 *
 * @return {HTMLElement} The container element.
 */
function ensureContainer() {
	if (container && document.body.contains(container)) {
		return container;
	}

	container = document.createElement('div');
	container.className = 'dpma-toast-container';
	/* Exempt from modal background inerting (see inertBackground() in
	   modal.js). A toast raised while a dialog is open or after one has
	   opened (the suggest-edit success toast) would otherwise sit inside an
	   inert subtree: its dismiss button dead and its text hidden from AT. */
	container.setAttribute('data-dpma-live-region', '');
	document.body.appendChild(container);

	return container;
}

/**
 * Check if the user prefers reduced motion.
 *
 * @return {boolean} True when reduced motion is preferred.
 */
function prefersReducedMotion() {
	return (
		window.matchMedia &&
		window.matchMedia('(prefers-reduced-motion: reduce)').matches
	);
}

/**
 * Control that held focus when each toast was raised, so a keyboard dismissal
 * can hand focus back to it. Weakly keyed: an entry dies with its toast.
 *
 * @type {WeakMap<HTMLElement, HTMLElement>}
 */
const openers = new WeakMap();

/**
 * Whether an element can take programmatic focus right now.
 *
 * @param {HTMLElement|null|undefined} el - Candidate.
 * @return {boolean} True when connected and not inside an inert subtree.
 */
function isFocusable(el) {
	return !!el && el.isConnected && !el.closest('[inert]');
}

/**
 * Move focus off a toast that is about to be removed.
 *
 * Destroying a subtree that holds focus drops focus to <body>, which sends a
 * keyboard user back to the top of the document (WCAG 2.4.3). Error toasts
 * never auto-dismiss, so their close button is the only way out and every
 * keyboard dismissal of one hits this. Focus goes to a neighbouring toast's
 * close button, else back to the control that raised the toast. It is moved
 * BEFORE the exit animation starts, so focus never sits on a node that is
 * animating out. When the toast does not hold focus (auto-dismiss) nothing
 * moves, and when no target survives focus is left alone rather than forced.
 *
 * @param {HTMLElement} toast - Toast about to be removed.
 */
function releaseFocus(toast) {
	if (!toast.contains(toast.ownerDocument.activeElement)) {
		return;
	}

	// Next live toast first, else the previous one.
	let neighbour = toast.nextElementSibling;
	while (neighbour && neighbour.classList.contains('dpma-toast--exiting')) {
		neighbour = neighbour.nextElementSibling;
	}
	if (!neighbour) {
		neighbour = toast.previousElementSibling;
		while (
			neighbour &&
			neighbour.classList.contains('dpma-toast--exiting')
		) {
			neighbour = neighbour.previousElementSibling;
		}
	}
	const nextClose =
		neighbour && neighbour.querySelector('.dpma-toast__close');
	const opener = openers.get(toast);

	if (isFocusable(nextClose)) {
		nextClose.focus();
	} else if (isFocusable(opener)) {
		opener.focus();
	}
}

/**
 * Remove a toast element from the DOM.
 *
 * @param {HTMLElement} toast - Toast element to remove.
 */
function removeToast(toast) {
	if (!toast || !toast.parentNode) {
		return;
	}

	releaseFocus(toast);

	if (prefersReducedMotion()) {
		toast.remove();
		return;
	}

	toast.classList.add('dpma-toast--exiting');
	toast.addEventListener(
		'animationend',
		function () {
			toast.remove();
		},
		{ once: true }
	);

	// Fallback removal in case animationend doesn't fire.
	setTimeout(function () {
		if (toast.parentNode) {
			toast.remove();
		}
	}, 400);
}

/**
 * Show a toast notification.
 *
 * @param {string}  message               - Text to display.
 * @param {Object}  [options]             - Options.
 * @param {string}  [options.type='info'] - 'success', 'error', or 'info'.
 * @param {number}  [options.duration]    - Auto-dismiss delay in ms (0 to disable). Default: 4000,
 *                                        except 'error' toasts, which stay until dismissed
 *                                        (WCAG 2.2.1: a failure must not vanish unread).
 *                                        The timer pauses while the toast is hovered or
 *                                        holds focus.
 * @param {string}  [options.ariaLabel]   - Custom aria-label for the dismiss button.
 * @param {boolean} [options.announce]    - Whether to announce this toast to screen readers
 *                                        (via the shared status region; assertive for errors).
 *                                        Default true. Set false when the caller already
 *                                        announces the same event itself, so the toast is
 *                                        shown visually without a duplicate announcement.
 */
export function showToast(message, options) {
	options = options || {};
	const type = TOAST_TYPES.includes( options.type ) ? options.type : 'info';
	let defaultDuration = DISMISS_DELAY;
	if (type === 'error') {
		defaultDuration = 0;
	}
	const duration =
		options.duration !== undefined ? options.duration : defaultDuration;
	const dismissLabel = options.ariaLabel || getDismissLabel();
	const announce = options.announce !== false;

	const wrap = ensureContainer();

	// The control focused when the toast is raised, outside the toast area, is
	// where focus returns to if the reader dismisses the toast by keyboard.
	const opener = wrap.ownerDocument.activeElement;

	const toast = document.createElement('div');
	/* Allowlisted, not escaped. `escapeHtml()` was an HTML entity encoder
	   applied to a CSS class token — the wrong control for the context: it
	   does not stop an unexpected token injecting extra classes (spaces
	   survive escaping) and is not needed, since `className` is a DOM property
	   assignment, not an HTML sink. Its only real effect was to make a reader
	   believe the value had been validated. Allowlisting fixes the class token
	   and the ICONS lookup below in one step, because an allowlisted key
	   cannot reach the prototype chain (audit 2026-08-12, JS-C-11). */
	toast.className = 'dpma-toast dpma-toast--' + type;
	// No role="status" / aria-live on the toast or its container: the
	// announcement is made once, below, through announceToScreenReader().

	const icon = document.createElement('span');
	icon.className = 'dpma-toast__icon';
	icon.setAttribute('aria-hidden', 'true');
	icon.textContent = ICONS[type] || ICONS.info;
	toast.appendChild(icon);

	const text = document.createElement('span');
	text.className = 'dpma-toast__message';
	text.textContent = message;
	toast.appendChild(text);

	const closeBtn = document.createElement('button');
	closeBtn.type = 'button';
	closeBtn.className = 'dpma-toast__close';
	closeBtn.setAttribute('aria-label', dismissLabel);
	closeBtn.textContent = '\u00d7';
	closeBtn.addEventListener('click', function () {
		removeToast(toast);
	});
	toast.appendChild(closeBtn);

	// Keyboard: Escape to dismiss.
	toast.addEventListener('keydown', function (e) {
		if (e.key === 'Escape') {
			removeToast(toast);
		}
	});

	wrap.appendChild(toast);

	if (
		opener instanceof HTMLElement &&
		opener !== wrap.ownerDocument.body &&
		!wrap.contains(opener)
	) {
		openers.set(toast, opener);
	}

	// Announce to screen readers, unless the caller already owns its own
	// announcement of this event (options.announce === false).
	if (announce) {
		announceToScreenReader(
			message,
			type === 'error' ? 'assertive' : 'polite'
		);
	}

	// Auto-dismiss, paused while the reader is hovering over or focused
	// inside the toast so it cannot disappear under the pointer or while a
	// keyboard user is moving to its close button.
	if (duration > 0) {
		autoDismiss(toast, duration);
	}
}

/**
 * Remove a toast after `duration` ms, pausing while it is hovered or holds
 * focus and resuming (with at least MIN_RESUME_DELAY left) when both end.
 *
 * @param {HTMLElement} toast    - Toast element.
 * @param {number}      duration - Delay in milliseconds.
 */
function autoDismiss(toast, duration) {
	let remaining = duration;
	let startedAt = 0;
	let timer = null;

	function start() {
		startedAt = Date.now();
		timer = setTimeout(function () {
			timer = null;
			removeToast(toast);
		}, remaining);
	}

	function pause() {
		if (timer === null) {
			return;
		}
		clearTimeout(timer);
		timer = null;
		remaining = Math.max(
			MIN_RESUME_DELAY,
			remaining - (Date.now() - startedAt)
		);
	}

	function resume() {
		if (
			timer !== null ||
			toast.matches(':hover') ||
			toast.matches(':focus-within')
		) {
			return;
		}
		start();
	}

	toast.addEventListener('mouseenter', pause);
	toast.addEventListener('focusin', pause);
	toast.addEventListener('mouseleave', resume);
	toast.addEventListener('focusout', resume);

	start();
}
