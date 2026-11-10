/**
 * User Acknowledgements shortcode — progressive enhancement of the selector.
 *
 * The selector is a GET form the server answers on its own (`?dpma_ack_user=`),
 * so the lookup works without JavaScript. This module keeps the page in place:
 * it takes the form's submit and the selector's change, asks
 * dpma_load_user_acknowledgements for the same server-rendered results the GET
 * view prints, and swaps them in. Config comes from the widget's JSON island
 * (`{wrapperId}-config`).
 *
 * @module frontend/user-acknowledgements
 * @package
 */

import { getConfig } from 'dpma-config';
import { debounce, sanitizeServerFragment } from 'dpma-utils';
import { replaceAndRestore } from 'dpma-dom-update';
import { errorText, postFormData } from 'dpma-fetch-helpers';

/**
 * Replace the results region's content with a single status line.
 *
 * Built with createElement + textContent (no markup string, no escaping to get
 * wrong) and styled by the existing `dpma-no-results` / `dpma-error` classes, so
 * the colour follows the theme tokens and the opt-in dark-mode bundle instead of
 * a hard-coded inline hex (JS26-F6-11, JS-A-03).
 *
 * @param {HTMLElement} target    - The results container.
 * @param {string}      message   - Plain-text message.
 * @param {string}      cssClass  - 'dpma-no-results' | 'dpma-error'.
 * @param {Object}      [options] - replaceAndRestore() options (announce, politeness).
 */
function showStatus(target, message, cssClass, options = {}) {
	const line = document.createElement('p');
	line.className = cssClass;
	line.textContent = message;
	replaceAndRestore(target, line, options);
}

/**
 * Turn the server-rendered results into nodes owned by this document.
 *
 * Two layers: the server escapes every value at output (the same renderer the
 * no-JS view prints); here the markup is parsed into an inert document and
 * reduced to the table/list allowlist of sanitizeServerFragment() before any
 * node is adopted, so a gap in the first layer cannot run script or style the
 * page.
 *
 * @param {string} markup - The handler's `html`.
 * @return {DocumentFragment} The nodes to place in the results region.
 */
function resultsFragment(markup) {
	const doc = new DOMParser().parseFromString(markup, 'text/html');
	sanitizeServerFragment(doc.body);
	const frag = document.createDocumentFragment();
	Array.from(doc.body.childNodes).forEach((node) => {
		frag.appendChild(document.adoptNode(node));
	});
	return frag;
}

/**
 * How long the selector rests before a changed selection asks the server, so
 * stepping through the options with the arrow keys sends one lookup, not one per
 * option.
 */
const CHANGE_DEBOUNCE_MS = 250;

/**
 * Initialise a single user-acknowledgements widget.
 *
 * @param {string} wrapperId - The DOM id of the widget wrapper.
 */
function initWidget(wrapperId) {
	const config = getConfig(wrapperId + '-config');
	if (!config.ajaxUrl) {
		return;
	}

	const wrapper = document.getElementById(wrapperId);
	if (!wrapper) {
		return;
	}

	const form = wrapper.querySelector('.dpma-user-ack-form');
	const selector = wrapper.querySelector('.dpma-user-ack-selector');
	const resultsDiv = wrapper.querySelector('.dpma-user-ack-results');

	if (!form || !selector || !resultsDiv) {
		return;
	}

	const i18n = config.i18n || {};

	// The in-flight request for this widget. Each lookup supersedes the last,
	// so a slow response for an earlier selection can never overwrite the table
	// for the user currently shown in the <select> (JS26-F6-09).
	let activeRequest = null;

	// The user id the in-flight request is for, and the one whose results are on
	// screen. Both are cleared whenever a status line replaces the results.
	let requestedId = '';
	let shownId = '';

	const abortActive = () => {
		if (activeRequest) {
			activeRequest.abort();
			activeRequest = null;
			requestedId = '';
			resultsDiv.removeAttribute('aria-busy');
		}
	};

	const load = () => {
		const userId = selector.value;

		abortActive();

		if (!userId || userId === '0') {
			shownId = '';
			showStatus(resultsDiv, i18n.selectUser, 'dpma-no-results');
			return;
		}

		// Show loading state. aria-busy marks the region as updating so AT does
		// not read a half-swapped table mid-flight (audit 2026-08-12, JS-A-03).
		// A table already on screen stays in place, dimmed by the aria-busy rule
		// in frontend-reports.css, so the page does not collapse and then jump
		// again when the response lands; only an empty region gets the line.
		resultsDiv.setAttribute('aria-busy', 'true');
		if (!resultsDiv.querySelector('table')) {
			shownId = '';
			showStatus(resultsDiv, i18n.loading, 'dpma-no-results');
		}

		const params = new URLSearchParams({
			action: 'dpma_load_user_acknowledgements',
			nonce: config.nonce,
			user_id: userId,
			show_pending: config.showPending,
			show_acknowledged: config.showAcknowledged,
			// XD-php-003: keep the AJAX-rendered heading tag in sync with the
			// initial render (server clamps via resolve_ack_heading_tag).
			heading_level: config.headingLevel || '3',
		});

		const request = new AbortController();
		activeRequest = request;
		requestedId = userId;
		const isCurrent = () => activeRequest === request;

		postFormData(config.ajaxUrl, params, { signal: request.signal })
			.then((data) => {
				if (!isCurrent()) {
					return;
				}
				activeRequest = null;
				requestedId = '';
				resultsDiv.removeAttribute('aria-busy');

				if (data.success && typeof data.data?.html === 'string') {
					shownId = userId;
					/* Announced through the shared managed live region rather than
					   making this container aria-live: the container is replaced
					   wholesale, and a live region whose subtree is swapped out
					   announces inconsistently across AT. */
					replaceAndRestore(resultsDiv, resultsFragment(data.data.html), {
						announce: i18n.resultsLoaded,
					});
					return;
				}

				// Defensive: a 2xx body that reports success:false or carries no
				// markup. The handler's own refusals are 4xx and land in the catch.
				shownId = '';
				const message = data.data?.message || i18n.error;
				showStatus(resultsDiv, message, 'dpma-error', {
					announce: message,
					politeness: 'assertive',
				});
			})
			.catch((err) => {
				// A superseded request rejects with AbortError — the newer
				// request owns the region now, so stay silent.
				if (!isCurrent()) {
					return;
				}
				activeRequest = null;
				requestedId = '';
				shownId = '';
				resultsDiv.removeAttribute('aria-busy');
				// The handler answers refusals with wp_send_json_error() and a 4xx
				// status, so they arrive here: show the server's own reason
				// ("Permission denied.") when it sent one, the generic translated
				// error otherwise.
				const message = errorText(err, i18n.error);
				showStatus(resultsDiv, message, 'dpma-error', {
					announce: message,
					politeness: 'assertive',
				});
			});
	};

	// A changed selection waits for the selector to rest. The previous lookup is
	// aborted at change time, not when the timer fires, so a slow response for the
	// earlier user cannot land under a <select> that already shows another one.
	const debouncedLoad = debounce(load, CHANGE_DEBOUNCE_MS);

	// The GET submit is the no-JS path; with JS the lookup happens in place. It
	// is an explicit request, so it refreshes a user already shown (their
	// acknowledgements may have changed) and skips only the same user in flight.
	form.addEventListener('submit', (event) => {
		event.preventDefault();
		debouncedLoad.cancel();
		if (activeRequest && requestedId === selector.value) {
			return;
		}
		load();
	});

	selector.addEventListener('change', () => {
		const userId = selector.value;

		if (!userId || userId === '0') {
			debouncedLoad.cancel();
			load();
			return;
		}

		if (activeRequest && requestedId === userId) {
			// Already fetching this user (A to B to A inside the window).
			debouncedLoad.cancel();
			return;
		}

		abortActive();

		if (shownId === userId) {
			// Back to the user whose results are still on screen.
			debouncedLoad.cancel();
			return;
		}

		debouncedLoad();
	});
}

// Self-initialise: find all widgets on the page.
document
	.querySelectorAll('.dpma-user-acknowledgements-wrapper')
	.forEach((el) => {
		initWidget(el.id);
	});
