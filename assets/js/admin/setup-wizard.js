/**
 * Setup Wizard — step navigation and AJAX save.
 *
 * The brand-colour fields use the native <input type="color"> control; the
 * module uses no jQuery.
 *
 * @module @dpma/admin-setup-wizard
 * @package
 */

(function () {
	'use strict';

	const wizard = document.getElementById('dpma-setup-wizard');
	if (!wizard) {
		return;
	}

	/**
	 * Bounded `fetch` — a local twin of `withDeadline()` in
	 * `assets/js/shared/fetch-helpers.js` (OOS-PERF-02).
	 *
	 * Duplicated rather than imported ON PURPOSE: this file is a CLASSIC script,
	 * not a registered Script Module, so it has no import map and a bare specifier
	 * would not resolve at runtime. Importing here would fail silently in the
	 * browser while looking correct in review — the exact failure the 2026-08-12 JS
	 * audit found when entry modules were registered with empty deps.
	 *
	 * Keep in sync with the shared helper. If this file is ever promoted to a
	 * Script Module, delete this and import instead.
	 *
	 * @param {string} url       - The URL to fetch.
	 * @param {Object} [options] - Standard fetch options.
	 * @param {number} [timeout] - Deadline in ms.
	 * @return {Promise<Response>} The fetch response.
	 */
	function dpmaFetchWithDeadline(url, options, timeout) {
		const ms = typeof timeout === 'number' ? timeout : 60000;
		if (!ms || typeof AbortController === 'undefined') {
			return fetch(url, options);
		}
		const controller = new AbortController();
		const timer = setTimeout(function () {
			controller.abort();
		}, ms);
		return fetch(
			url,
			Object.assign({}, options, { signal: controller.signal })
		).finally(function () {
			clearTimeout(timer);
		});
	}

	/**
	 * Return a URL only if it uses a safe http(s) scheme, else '#'. Local mirror
	 * of the shared safeHref() — this classic IIFE cannot import the module
	 * helper. Keeps created-link hrefs uniform with the rest of the client
	 * (FA-09.2 uniformity; page.url is get_permalink()-derived PHP-side).
	 *
	 * @param {string} url - Candidate URL.
	 * @return {string} Safe URL, or '#' when the scheme is not http/https.
	 */
	function safeHref(url) {
		try {
			const parsed = new URL(String(url), window.location.origin);
			if (parsed.protocol === 'http:' || parsed.protocol === 'https:') {
				return parsed.href;
			}
		} catch (e) {
			/* unparseable — fall through */
		}
		return '#';
	}

	/* Read the `#dpma-wizard-config` JSON island emitted by PHP via
	   wp_print_inline_script_tag() (class-setup-wizard.php) — the same island
	   contract the module-based siblings read through getConfig(). A missing or
	   unparseable island returns {}, as every other module does. */
	function readWizardConfig() {
		const el = document.getElementById('dpma-wizard-config');
		if (el) {
			try {
				return JSON.parse(el.textContent);
			} catch (_e) {
				/* fall through */
			}
		}
		return {};
	}

	const config = readWizardConfig();
	const panels = wizard.querySelectorAll('.dpma-wizard-panel');
	const steps = wizard.querySelectorAll('.dpma-wizard-steps__item');
	const status = wizard.querySelector('.dpma-wizard-status');
	let current = 0;

	/* Two fixed live regions — the polite status the markup ships and an
	   assertive alert created here, once, at init — rather than flipping
	   `role` on one region at runtime, which screen readers announce
	   unreliably. The alert region exists in the DOM, empty, before any message
	   is written to it, which is what makes the announcement dependable. */
	const alertRegion = (function () {
		if (!status || !status.parentNode) {
			return null;
		}
		const region = document.createElement('div');
		region.className = 'dpma-wizard-status';
		region.setAttribute('role', 'alert');
		status.parentNode.insertBefore(region, status.nextSibling);
		return region;
	})();

	/**
	 * Announce a non-urgent outcome in the polite status region.
	 *
	 * @param {string} message - Text to announce.
	 */
	function reportWizardStatus(message) {
		if (alertRegion) {
			alertRegion.textContent = '';
		}
		if (status) {
			status.textContent = message;
		}
	}

	/**
	 * Announce a failure or warning in the assertive alert region.
	 *
	 * @param {string} message - Text to announce.
	 */
	function reportWizardError(message) {
		if (!alertRegion) {
			if (status) {
				status.textContent = message;
			}
			return;
		}
		if (status) {
			status.textContent = '';
		}
		alertRegion.textContent = message;
	}

	/**
	 * Prefer the server's own explanation of a failure ("You do not have
	 * permission to run setup.") over a generic client string.
	 *
	 * @param {*}      res      - Parsed response, if any.
	 * @param {string} fallback - Context-specific message.
	 * @return {string} Message to show.
	 */
	function failureMessage(res, fallback) {
		return (res && res.data && res.data.message) || fallback;
	}

	/**
	 * Whether acknowledgements are currently enabled, read live from the
	 * compliance step's toggle. Steps/fields that only make sense when
	 * acknowledgements are on are marked `data-depends-on="acks"` and are
	 * skipped/hidden when this returns false. Defaults to true when the toggle
	 * is absent (e.g. a step list without that step).
	 *
	 * @return {boolean} True when the acknowledgement system is enabled.
	 */
	function acksEnabled() {
		const cb = wizard.querySelector(
			'input[name="dpma_enable_ack_system"]'
		);
		return cb ? cb.checked : true;
	}

	/**
	 * Whether a panel should be skipped during navigation given current state.
	 *
	 * @param {number} index Panel index.
	 * @return {boolean} True when the panel depends on acks and acks are off.
	 */
	function shouldSkipPanel(index) {
		const p = panels[index];
		return (
			!!p &&
			p.getAttribute('data-depends-on') === 'acks' &&
			!acksEnabled()
		);
	}

	/**
	 * Find the next navigable panel index in a direction, skipping panels whose
	 * dependency is unmet. Keyed off data attributes — never hardcoded indices —
	 * so the skip logic does not depend on how many steps the list holds.
	 *
	 * @param {number} from Starting panel index.
	 * @param {number} dir  Direction: +1 forward, -1 backward.
	 * @return {number} The next navigable index (may be out of range; showPanel guards).
	 */
	function nextVisibleIndex(from, dir) {
		let i = from + dir;
		while (i >= 0 && i < panels.length && shouldSkipPanel(i)) {
			i += dir;
		}
		return i;
	}

	/**
	 * Show/hide non-panel elements that depend on acks (review summary rows and
	 * the step-progress pill for the audience step). Panels themselves are not
	 * hidden here — navigation skips them — so they never flash on screen.
	 */
	function applyAcksDependents() {
		const on = acksEnabled();
		wizard
			.querySelectorAll('[data-depends-on="acks"]')
			.forEach(function (el) {
				if (el.classList.contains('dpma-wizard-panel')) {
					return;
				}
				el.hidden = !on;
			});
	}

	/**
	 * Show a specific panel index.
	 *
	 * @param {number}  index           Panel index to show.
	 * @param {Object}  [options]       Options.
	 * @param {boolean} [options.focus] Move focus to the panel heading. Pass
	 *                                  false for the bootstrap render.
	 */
	function showPanel(index, options = {}) {
		if (index < 0 || index >= panels.length) {
			return;
		}

		panels.forEach(function (p, i) {
			p.classList.toggle('is-active', i === index);
		});

		steps.forEach(function (s, i) {
			s.classList.remove('is-active', 'is-complete');
			if (i < index) {
				s.classList.add('is-complete');
			} else if (i === index) {
				s.classList.add('is-active');
			}

			/* The step indicators carry their state programmatically so a
			   screen-reader user knows which of the nine steps they are on:
			   `disabled` encodes the reachability rule the click handler
			   enforces. */
			const button = s.querySelector('.dpma-wizard-steps__button');
			if (!button) {
				return;
			}
			if (i === index) {
				button.setAttribute('aria-current', 'step');
			} else {
				button.removeAttribute('aria-current');
			}
			button.disabled = i > index;
		});

		current = index;

		// Initialise colour pickers on branding step.
		if (
			panels[index] &&
			panels[index].getAttribute('data-step') === 'branding'
		) {
			initColourPickers(panels[index]);
		}

		/* Focus the heading for screen readers — but only on a user-initiated
		   transition. showPanel(0) also runs at bootstrap, where moving focus
		   would bypass the admin skip link and browser chrome and scroll the
		   page on load. The tabindex is what makes step transitions announce
		   correctly. */
		const heading = panels[index].querySelector('h2');
		if (heading) {
			heading.setAttribute('tabindex', '-1');
			if (options.focus !== false) {
				heading.focus();
			}
		}
	}

	/**
	 * Normalise any colour value the browser will not accept.
	 *
	 * <input type="color"> requires a lowercase 7-character #rrggbb value and
	 * silently falls back to #000000 for anything else — including the empty
	 * string a never-configured site stores, and the 3-digit shorthand a
	 * previous free-text field allowed. Coercing here keeps a stored '#0af' or
	 * '' from being silently rewritten to black on first save.
	 *
	 * @param {HTMLElement} container Element containing .dpma-color-picker inputs.
	 */
	function initColourPickers(container) {
		container
			.querySelectorAll('.dpma-color-picker')
			.forEach(function (input) {
				const raw = String(input.value || '').trim();
				const short = /^#([0-9a-f])([0-9a-f])([0-9a-f])$/i.exec(raw);

				if (short) {
					input.value = (
						'#' +
						short[1] +
						short[1] +
						short[2] +
						short[2] +
						short[3] +
						short[3]
					).toLowerCase();
					return;
				}

				if (/^#[0-9a-f]{6}$/i.test(raw)) {
					input.value = raw.toLowerCase();
					return;
				}

				// Unset or unparseable — fall back to THIS field's own default
				// (data-default-color, as the old wpColorPicker markup carried)
				// rather than letting the browser impose black, or letting both
				// brand colours collapse to the same value.
				const fallback = String(input.dataset.defaultColor || '').trim();
				input.value = /^#[0-9a-f]{6}$/i.test(fallback)
					? fallback.toLowerCase()
					: '#000000';
			});
	}

	/**
	 * Collect form data from the active panel.
	 *
	 * The panel's own hidden fields (action / step / nonce for the no-JS form
	 * post) are skipped: this request sets them itself.
	 *
	 * @param {HTMLElement} panel Active wizard panel.
	 * @return {FormData} Form payload for the current wizard step save request.
	 */
	function collectFields(panel) {
		const data = new FormData();
		data.append('action', 'dpma_wizard_save_step');
		data.append('nonce', config.nonce || '');
		data.append('step', panel.getAttribute('data-step') || '');

		panel
			.querySelectorAll('input[name], select[name], textarea[name]')
			.forEach(function (field) {
				// A disabled control (an administrator-only setting shown
				// read-only to a delegated manager, F-S8-01) is not
				// submitted, as a form would not submit it.
				if (field.type === 'hidden' || field.disabled) {
					return;
				}
				if (field.type === 'checkbox') {
					// F1: a multi-value checkbox group (name="foo[]", e.g. the
					// default-audience roles) must send the option VALUE, and
					// only when checked — appending '1'/'0' destroyed the role
					// slug so the server saved an empty audience. A scalar
					// boolean toggle still sends 1/0 so its state is explicit.
					if (field.name.slice(-2) === '[]') {
						if (field.checked) {
							data.append(field.name, field.value);
						}
					} else {
						data.append(field.name, field.checked ? '1' : '0');
					}
				} else if (field.type === 'radio') {
					if (field.checked) {
						data.append(field.name, field.value);
					}
				} else {
					data.append(field.name, field.value);
				}
			});

		return data;
	}

	/**
	 * Patch the pages list in the Review panel after the pages step saves.
	 * Called with the array returned in the AJAX response data.
	 *
	 * @param {Array<{title:string,url:string}>} pages Created page data.
	 */
	function updateReviewPages(pages) {
		const el = document.getElementById('dpma-wizard-review-pages');
		if (!el || !Array.isArray(pages) || !pages.length) {
			return;
		}
		el.textContent = '';
		pages.forEach(function (page, i) {
			if (i > 0) {
				el.appendChild(document.createTextNode(', '));
			}
			const a = document.createElement('a');
			a.href = safeHref(page.url);
			a.target = '_blank';
			a.rel = 'noopener';
			a.textContent = page.title + ' ↗';
			el.appendChild(a);
		});
	}

	/**
	 * Patch the Finish panel's "Recommended next steps" after the pages step
	 * creates pages. The Finish panel is server-rendered at page load — before
	 * these pages exist — so without this it always shows the "create a page
	 * yourself / Settings →" fallback (whose same-tab Settings link bails out of
	 * the wizard). Here we swap each created page's step to a "ready — view it ↗"
	 * line (XSS-safe DOM API; link opens in a new tab).
	 *
	 * @param {Object<string,{title:string,url:string}>} pagesByKey Created pages keyed by definition key (e.g. hub, my_acks).
	 */
	function updateFinishSteps(pagesByKey) {
		if (!pagesByKey) {
			return;
		}
		const i18n = config.i18n || {};
		const templates = { hub: i18n.hubReady, my_acks: i18n.myAcksReady };

		Object.keys(templates).forEach(function (key) {
			const page = pagesByKey[key];
			const template = templates[key];
			if (!page || !template) {
				return;
			}
			const li = wizard.querySelector(
				'[data-finish-step="' + key + '"]'
			);
			if (!li) {
				return;
			}
			const link = document.createElement('a');
			link.href = safeHref(page.url);
			link.target = '_blank';
			link.rel = 'noopener';
			link.textContent = i18n.viewItNow || '';
			/* The arrow is decoration outside the translated phrase, so a
			   translation is never concatenated with it and a screen reader
			   does not read "up right arrow". */
			const arrow = document.createElement('span');
			arrow.setAttribute('aria-hidden', 'true');
			arrow.textContent = ' ↗';
			link.appendChild(arrow);

			// Split on the `{link}` token (the house token convention, same as
			// `pluralDays()`), so a translation can place the link anywhere in
			// the sentence. A template missing the token gets the link appended.
			const parts = String(template).split('{link}');
			li.textContent = '';
			li.appendChild(document.createTextNode(parts[0] || ''));
			li.appendChild(link);
			if (parts.length > 1) {
				li.appendChild(document.createTextNode(parts.slice(1).join('')));
			}
		});
	}

	/**
	 * The "N day(s)" label in the locale's own plural form.
	 *
	 * A local twin of `pluralText()` / `fillTokens()` in
	 * `assets/js/shared/utils.js`, duplicated on purpose for the same reason as
	 * the bounded `fetch` above: this file is a CLASSIC script with no import map.
	 * `table` is the `{ forms, map }` object `Dpma\Plural_Forms::table()` prints in
	 * the config island (`forms` = the distinct translated strings, `map` = one digit
	 * per count 0-199 naming that count's form; larger counts reuse the slot of the
	 * same last two digits, 100-199). A locale with three to six plural forms gets
	 * the right one, which a singular/plural pair could not. Without a table (or
	 * a usable form) the bare number is shown: an English pair would put
	 * untranslated text in front of a non-English reader.
	 *
	 * @param {{forms: string[], map: string}|undefined} table Plural table from the island.
	 * @param {number}                                   days  Number of days.
	 * @return {string} The label, e.g. "30 days".
	 */
	function pluralDays(table, days) {
		const n = Math.floor(Math.abs(days));
		const shown = formatCount(days);
		if (table && Array.isArray(table.forms) && typeof table.map === 'string') {
			const slot = n < 200 ? n : 100 + (n % 100);
			const form = table.forms[parseInt(table.map.charAt(slot), 10)];
			if (typeof form === 'string' && form !== '') {
				return form.replace('{count}', shown);
			}
		}
		return shown;
	}

	/**
	 * A count in the page's own locale digits and grouping.
	 *
	 * Classic-script twin of the `Intl.NumberFormat` use in the shared modules.
	 * The document language is a valid BCP 47 tag on a WordPress admin page; an
	 * unusable one falls back to the bare number rather than throwing.
	 *
	 * @param {number} count The number to show.
	 * @return {string} The formatted number.
	 */
	function formatCount(count) {
		try {
			return new Intl.NumberFormat(
				document.documentElement.lang || undefined
			).format(count);
		} catch (e) {
			return String(count);
		}
	}

	/**
	 * Patch the Review panel's [data-review-field] nodes from the panel that
	 * was just saved (R13). The Review panel is server-rendered once at page
	 * load, so without this it keeps showing the values the visitor started
	 * with even after they change and save an earlier step.
	 *
	 * @param {HTMLElement} panel The panel that was just saved.
	 */
	function patchReviewFields(panel) {
		const review = config.review || {};
		const roleLabels = review.roleLabels || {};
		const i18n = config.i18n || {};

		/**
		 * Find the review node for a given field name, if any.
		 *
		 * @param {string} name Field name (matches its data-review-field).
		 * @return {?Element} The matching node, or null.
		 */
		function target(name) {
			return wizard.querySelector('[data-review-field="' + name + '"]');
		}

		// Checkbox-group values (name="foo[]") are gathered per group name
		// across the whole pass, then resolved once below.
		const groups = {};

		panel
			.querySelectorAll('input[name], select[name], textarea[name]')
			.forEach(function (field) {
				if (field.type === 'hidden') {
					return;
				}
				const name = field.name;

				if (name.slice(-2) === '[]') {
					const groupName = name.slice(0, -2);
					if (!groups[groupName]) {
						groups[groupName] = [];
					}
					if (field.checked) {
						groups[groupName].push(field.value);
					}
					return;
				}

				if (field.type === 'checkbox') {
					const el = target(name);
					if (el) {
						el.textContent = field.checked
							? i18n.reviewYes || ''
							: i18n.reviewNo || '';
					}
					return;
				}

				if (name === 'dpma_ack_default_period') {
					const el = target(name);
					if (el) {
						const days = parseInt(field.value, 10) || 0;
						el.textContent = pluralDays(i18n.daysPlural, days);
					}
					return;
				}

				// A blank From address is a choice (the WordPress default
				// sender is used), so name it, as the server render does.
				if (name === 'dpma_email_from_address') {
					const el = target(name);
					if (el) {
						el.textContent =
							field.value.trim() || i18n.reviewDefaultSender || '';
					}
					return;
				}

				const el = target(name);
				if (el) {
					el.textContent = field.value;
				}
			});

		Object.keys(groups).forEach(function (groupName) {
			const el = target(groupName);
			if (!el) {
				return;
			}
			const values = groups[groupName];
			if (!values.length) {
				el.textContent = i18n.audienceNone || '';
				return;
			}
			el.textContent = values
				.map(function (value) {
					return roleLabels[value] || value;
				})
				.join(', ');
		});
	}

	/**
	 * Save the current step via AJAX, then advance.
	 *
	 * The button is marked busy with `aria-disabled`, not `disabled`: the native
	 * attribute blurs the focused button, and when the save fails focus would be
	 * left on <body>. The attribute is also the in-flight guard (a second
	 * activation is refused while it is set) and admin-core.css gives
	 * `.button[aria-disabled="true"]` the disabled look. This is the same
	 * semantics as `runExclusive()` in `assets/js/shared/row-list.js`; this file
	 * is a CLASSIC script with no import map (see the note on
	 * `dpmaFetchWithDeadline`), so it cannot import that helper.
	 *
	 * @param {HTMLButtonElement} btn The button that triggered the save.
	 */
	function saveAndAdvance(btn) {
		const stepName = btn.getAttribute('data-save');
		if (!stepName) {
			showPanel(nextVisibleIndex(current, 1));
			return;
		}

		if ('true' === btn.getAttribute('aria-disabled')) {
			return;
		}

		const panel = panels[current];
		const data = collectFields(panel);
		const label = btn.textContent;

		btn.setAttribute('aria-disabled', 'true');
		// Without the island's label the button keeps its own (translated) one.
		btn.textContent = (config.i18n && config.i18n.saving) || label;

		dpmaFetchWithDeadline(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: data,
		})
			.then(function (res) {
				return res.json();
			})
			.then(function (res) {
				if (!res || typeof res !== 'object' || Array.isArray(res)) {
					throw new Error('Unexpected response shape');
				}
				btn.removeAttribute('aria-disabled');
				// Restore the button label in every branch — the success path
				// advances the panel, so without this the just-saved panel's
				// button stays frozen on "Saving…" when the user navigates back.
				btn.textContent = label;

				if (res.success) {
					// When the next panel is the finish/success screen,
					// also mark the wizard complete server-side. Driven by
					// markup rather than a hardcoded step name, so reordering the
					// steps does not need this re-wired. UX
					// review 2026-05-19 Pass 4 — 2E-001.
					const nextIdx = nextVisibleIndex(current, 1);
					const next = panels[nextIdx];
					if (next && next.getAttribute('data-step') === 'finish') {
						markFinish();
					}
					// Patch the review panel pages list when the pages step
					// returns created page links in the AJAX response.
					if (res.data && res.data.pages) {
						updateReviewPages(res.data.pages);
					}
					// Patch the Finish panel's next-steps the same way.
					if (res.data && res.data.pages_by_key) {
						updateFinishSteps(res.data.pages_by_key);
					}
					// Refresh acks-dependent review rows / pills before showing
					// the next panel (the Review panel may be next).
					applyAcksDependents();
					// R13: patch the Review panel's summary from the fields
					// this panel just saved, so it never shows stale values.
					patchReviewFields(panel);
					showPanel(nextIdx);
					// UX-004 — surface a server read-back warning (e.g. an
					// empty default audience) instead of the plain "Saved".
					if (res.data && res.data.warning) {
						reportWizardError(res.data.warning);
					} else {
						reportWizardStatus(
							(config.i18n && config.i18n.saved) || ''
						);
					}
				} else {
					btn.textContent = label;
					reportWizardError(
						failureMessage(
							res,
							(config.i18n && config.i18n.error) || ''
						)
					);
				}
			})
			.catch(function () {
				btn.removeAttribute('aria-disabled');
				btn.textContent = label;
				reportWizardError(
					(config.i18n && config.i18n.error) || ''
				);
			});
	}

	/**
	 * Mark the wizard as finished via AJAX.
	 */
	function markFinish() {
		const failed = (config.i18n && config.i18n.finishFailed) || '';
		const data = new FormData();
		data.append('action', 'dpma_wizard_save_step');
		data.append('nonce', config.nonce || '');
		data.append('step', 'finish');

		/* The response is inspected: a failure (for example a 403 from an
		   expired nonce) surfaces in the live region the page already has,
		   rather than leaving the wizard incomplete with no explanation. */
		dpmaFetchWithDeadline(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: data,
		})
			.then(function (response) {
				return response.json();
			})
			.then(function (res) {
				if (!res || true !== res.success) {
					reportWizardError(failureMessage(res, failed));
				}
			})
			.catch(function () {
				reportWizardError(failed);
			});
	}

	/**
	 * Skip the entire wizard.
	 */
	function skipWizard() {
		const failed = (config.i18n && config.i18n.skipFailed) || '';
		const data = new FormData();
		data.append('action', 'dpma_wizard_skip');
		data.append('nonce', config.nonce || '');
		// The server skips only a confirmed request, as for the no-JS form.
		data.append('confirmed', '1');

		/* Navigate only on a confirmed skip: a 403 or a wp_send_json_error
		   leaves the wizard unmarked, so the failure is reported rather than
		   hidden by a redirect. saveAndAdvance() validates its response the
		   same way. */
		dpmaFetchWithDeadline(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: data,
		})
			.then(function (response) {
				return response.json();
			})
			.then(function (res) {
				if (res && true === res.success) {
					if (config.settingsUrl) {
						window.location.assign(config.settingsUrl);
					} else {
						window.location.reload();
					}
					return;
				}
				reportWizardError(failureMessage(res, failed));
			})
			.catch(function () {
				reportWizardError(failed);
			});
	}

	/* Event delegation. Every control here also works without JS — Next submits
	   its panel's form, Back / Skip / "Let's Go" are links, the step buttons
	   submit a GET form — so each handled click calls preventDefault() and the
	   module does the work in place. */
	wizard.addEventListener('click', function (e) {
		const target = e.target;

		if (target.classList.contains('dpma-wizard-next')) {
			e.preventDefault();
			saveAndAdvance(target);
			return;
		}

		if (target.classList.contains('dpma-wizard-prev')) {
			e.preventDefault();
			showPanel(nextVisibleIndex(current, -1));
			return;
		}

		if (target.classList.contains('dpma-wizard-skip')) {
			e.preventDefault();
			// UX review 2026-05-19 Tier-4 Bundle E — 2E-D5: confirm before
			// marking setup complete so admins know skipping is reversible.
			const dialog = document.getElementById('dpma-wizard-skip-dialog');
			if (dialog && typeof dialog.showModal === 'function') {
				dialog.showModal();
			} else {
				// Fallback for browsers without <dialog> support: never skip
				// unasked. The link's own href is the confirm page the no-JS flow
				// uses (the same form and PHP strings as the dialog), so go there
				// rather than call skipWizard(). window.confirm() is not used: the
				// admin JS keeps nothing blocking (audit 2026-08-12, JS-B-12).
				window.location.assign(target.href);
			}
		}
	});

	// Keyboard: Enter on a step indicator goes to that step.
	/* A native <button> fires click for Enter, Space and mouse alike, so one
	   click handler covers every input. `closest` because the event target is
	   usually the inner label span. */
	wizard.addEventListener('click', function (e) {
		const button = e.target.closest('.dpma-wizard-steps__button');
		if (!button) {
			return;
		}
		e.preventDefault();
		const item = button.closest('.dpma-wizard-steps__item');
		const idx = Array.prototype.indexOf.call(steps, item);
		if (idx >= 0 && idx <= current) {
			showPanel(idx);
		}
	});

	// Start on the panel the server shows (`?step=`, the no-JS position) —
	// without stealing focus.
	const serverIndex = Array.prototype.findIndex.call(panels, function (p) {
		return p.classList.contains('is-active');
	});
	showPanel(serverIndex >= 0 ? serverIndex : 0, { focus: false });

	// Keep acks-dependent review rows and the audience step pill in sync with
	// the acknowledgement toggle; set their initial state once on load.
	const acksToggle = wizard.querySelector(
		'input[name="dpma_enable_ack_system"]'
	);
	if (acksToggle) {
		acksToggle.addEventListener('change', applyAcksDependents);
	}
	applyAcksDependents();

	// Wire the Skip confirm <dialog> — UX review 2026-05-19 Tier-4 Bundle E — 2E-D5.
	// Its form is the same one the no-JS confirm page posts; here the confirm
	// submit is taken over (AJAX skip), while "Go back" (formmethod="dialog")
	// closes the dialog natively.
	const skipDialog = document.getElementById('dpma-wizard-skip-dialog');
	const skipForm = skipDialog ? skipDialog.querySelector('form') : null;
	if (skipForm) {
		skipForm.addEventListener('submit', function (e) {
			if (
				e.submitter &&
				e.submitter.getAttribute('formmethod') === 'dialog'
			) {
				return;
			}
			e.preventDefault();
			skipDialog.close();
			skipWizard();
		});
	}
	// ESC closes the dialog natively; also dismiss on backdrop click.
	if (skipDialog) {
		skipDialog.addEventListener('click', function (e) {
			if (e.target === skipDialog) {
				skipDialog.close();
			}
		});
	}
})();
