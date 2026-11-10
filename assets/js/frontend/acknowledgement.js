/**
 * Acknowledgement Form Module.
 *
 * Handles the document acknowledgement form (checkbox + submit).
 *
 * @module @dpma/frontend-acknowledgement
 * @package
 */

import {
	announceToScreenReader,
	fillTokens,
	pluralText,
	runExclusive,
	safeHref,
} from 'dpma-utils';
import {
	fetchJSON,
	fetchResult,
	postMultipart,
	restEndpoint,
} from 'dpma-fetch-helpers';
import { showToast } from 'dpma-toast';
import {
	comprehensionBlocksSubmit,
	ensureAckGate,
	getAckGate,
	getComprehension,
	getReadtimeTracker,
	setComprehension,
	toggleDescribedBy,
} from 'dpma-ack-gate';

/**
 * Maximum number of retry attempts for failed acknowledgement requests.
 */
const MAX_RETRIES = 3;

/**
 * Base delay (ms) for exponential backoff: 1s, 2s, 4s.
 */
const BASE_DELAY = 1000;

/**
 * Most question rows the quiz slot reserves while the quiz is requested. A
 * document that shows more questions than this still reserves only this many,
 * so a large pool does not over-reserve and then shrink when the quiz arrives.
 */
const QUIZ_RESERVE_MAX_ROWS = 5;

/**
 * Render the comprehension quiz UI inside the host container.
 *
 * @param {HTMLElement} host      - Container in the ack form.
 * @param {Array}       questions - Question objects {id, question, options}.
 * @param {Object}      i18n      - i18n strings.
 * @param {HTMLElement} intro     - The quiz gate's persistent reason element,
 *                                shown here as the quiz instruction.
 */
function renderComprehensionQuiz(host, questions, i18n, intro) {
	host.replaceChildren();
	host.hidden = false;

	const heading = document.createElement('h4');
	heading.className = 'dpma-comprehension-heading';
	heading.textContent = i18n.compqHeading || '';
	/* The quiz is new required content inserted ABOVE the (still disabled)
	   Acknowledge button. Focus moves here so the user is actually inside the
	   region that just appeared, rather than left on the checkbox wondering why
	   the button will not enable (audit 2026-08-12, JS-A-02). */
	heading.setAttribute('tabindex', '-1');
	heading.id = 'dpma-comprehension-heading';
	host.appendChild(heading);

	/* Names the server-rendered role="group" wrapper. Done here rather than
	   with a static aria-label in PHP because the heading is the group's real
	   label and only exists once the quiz has rendered. */
	host.setAttribute('aria-labelledby', heading.id);

	/* The instruction is the gate's reason element, not a fresh paragraph: it
	   tells the reader what is blocking the button while the quiz is unanswered,
	   and the button's description points at it (dpma-ack-gate). */
	intro.className = 'dpma-comprehension-intro';
	intro.textContent = i18n.compqIntro || '';
	intro.hidden = false;
	host.appendChild(intro);

	questions.forEach(function (q, qi) {
		const qType = q.type || 'single_choice';
		const isMulti = qType === 'multi_choice';
		const groupRole = isMulti ? 'group' : 'radiogroup';

		// Use a div + role="radiogroup"/"group" with an aria-labelledby heading
		// rather than a real <fieldset>/<legend>. Fieldsets render the
		// legend over the top border in every browser (a notch in the
		// box), which makes it look like the card "doesn't enclose" the
		// content.
		const card = document.createElement('div');
		card.className = 'dpma-comprehension-question';
		card.setAttribute('role', groupRole);
		card.setAttribute('data-question-id', String(q.id));
		card.setAttribute('data-question-type', qType);

		const qHeading = document.createElement('p');
		qHeading.className = 'dpma-comprehension-question-text';
		const qHeadingId = 'dpma-cq-h-' + String(q.id);
		qHeading.id = qHeadingId;
		qHeading.textContent = String(qi + 1) + '. ' + String(q.question || '');
		card.setAttribute('aria-labelledby', qHeadingId);
		card.appendChild(qHeading);

		if (isMulti) {
			const hint = document.createElement('p');
			hint.className = 'dpma-comprehension-multi-hint';
			hint.id = 'dpma-cq-hint-' + String(q.id);
			hint.textContent =
				i18n.selectAllCorrect || '';
			// The instruction belongs to the group's accessible description, so a
			// screen-reader user who tabs into the checkboxes hears it.
			card.setAttribute('aria-describedby', hint.id);
			card.appendChild(hint);
		}

		(q.options || []).forEach(function (opt, oi) {
			const label = document.createElement('label');
			label.className = 'dpma-comprehension-option';

			const input = document.createElement('input');
			input.type = isMulti ? 'checkbox' : 'radio';
			input.name = 'dpma_compq_' + String(q.id) + (isMulti ? '[]' : '');
			input.value = String(oi);
			input.setAttribute('data-comprehension-input', '1');

			const span = document.createElement('span');
			span.className = 'dpma-comprehension-option-text';
			span.textContent = String(opt);

			label.appendChild(input);
			label.appendChild(span);
			card.appendChild(label);
		});

		host.appendChild(card);
	});
}

/**
 * Read the user's chosen answers from the rendered quiz.
 *
 * @param {HTMLElement} host - Host container.
 * @return {Object} answers keyed by question_id.
 */
function readQuizAnswers(host) {
	const answers = {};
	host.querySelectorAll('[data-question-id]').forEach(function (card) {
		const qid = card.getAttribute('data-question-id');
		const qType =
			card.getAttribute('data-question-type') || 'single_choice';
		if (!qid) {
			return;
		}
		if (qType === 'multi_choice') {
			const checked = card.querySelectorAll(
				'input[type="checkbox"]:checked'
			);
			if (checked.length > 0) {
				answers[qid] = Array.from(checked).map(function (el) {
					return parseInt(el.value, 10);
				});
			}
		} else {
			const checked = card.querySelector('input[type="radio"]:checked');
			if (checked) {
				answers[qid] = parseInt(checked.value, 10);
			}
		}
	});
	return answers;
}

/**
 * Fetch a comprehension quiz from the REST endpoint.
 *
 * @param {HTMLFormElement} form   - The ack form.
 * @param {Object}          config - Frontend config bag (restUrl, nonce).
 * @return {Promise<Object|null>} Quiz payload or null on error.
 */
function fetchComprehensionQuiz(form, config) {
	if (!config || !config.restUrl || !config.nonce) {
		return Promise.resolve(null);
	}
	const docId = parseInt(form.getAttribute('data-document-id') || '0', 10);
	if (docId <= 0) {
		return Promise.resolve(null);
	}

	/* fetchResult() resolves every HTTP outcome as { ok, status, data } —
	   the cooldown branch needs the FAILURE body (`data.error`, `data.message`)
	   of a non-2xx, which fetchJSON() would discard. `data` is null when the
	   body is not a JSON object. A request that produced no HTTP response
	   (network error, deadline) still rejects, and counts as "no result". */
	return fetchResult(
		restEndpoint(config.restUrl, 'dpma/v1/comprehension-quiz'),
		{
			method: 'POST',
			nonce: String(config.nonce),
			body: { document_id: docId },
		}
	).catch(function () {
		return null;
	});
}

/**
 * Handle an acknowledgement form submission.
 *
 * The whole submission, retries included, runs as one exclusive task on the
 * submit button. While it runs the button is `aria-disabled`, not `disabled`:
 * the native attribute blurs the focused button, so a failed submission used to
 * leave keyboard focus on <body>. A second submit (a double click, a repeated
 * Enter) is refused until the task ends, and the button is re-enabled when it
 * fails.
 *
 * @param {HTMLFormElement} form   - The acknowledgement form.
 * @param {Object}          config - Configuration with ajaxUrl and ackNonce.
 */
function handleAcknowledgement(form, config) {
	const submitButton = form.querySelector('button[type="submit"]');
	if (!submitButton) {
		return;
	}

	const run = runExclusive(submitButton, function () {
		return submitAcknowledgement(form, config, 1);
	});

	if (run) {
		/* runExclusive() clears aria-disabled when the task fails, whatever the
		   gate said meanwhile (the reader may have unticked the box during the
		   request). Re-derive the button from the gate once the task settles. */
		run.catch(function () {
			return false;
		}).then(function () {
			const gate = getAckGate(form);
			if (gate) {
				gate.evaluate();
			}
		});
	}
}

/**
 * Send the acknowledgement, retrying a transport failure with backoff.
 *
 * @param {HTMLFormElement} form    - The acknowledgement form.
 * @param {Object}          config  - Configuration with ajaxUrl and ackNonce.
 * @param {number}          attempt - Current attempt number (1-based).
 * @return {Promise<boolean>} Resolves `true` once the acknowledgement is
 *         recorded and `false` when it ended without being recorded.
 */
function submitAcknowledgement(form, config, attempt) {
	if (!config.ajaxUrl) {
		return Promise.resolve(false);
	}

	const documentId = form.querySelector('input[name="document_id"]');
	if (!documentId) {
		return Promise.resolve(false);
	}

	const submitButton = form.querySelector('button[type="submit"]');
	if (!submitButton) {
		return Promise.resolve(false);
	}

	const i18n = config.i18n || {};

	// G8 — comprehension submit guard. Run *before* any UI mutation so a
	// disabled-bypass click (or any race where the user clicks before the
	// quiz finished loading) bails cleanly with a friendly inline message
	// instead of being sent to the server with no token.
	if (comprehensionBlocksSubmit(form)) {
		showInlineError(
			form,
			i18n.compqIntro || ''
		);
		return Promise.resolve(false);
	}

	const banner = form.closest('.dpma-ack-banner');
	// R101-26: when the reader arrived from a page gate's intercept, the banner
	// carries the gated page (server-validated permalink + title) so a return
	// link can be offered once they acknowledge.
	const returnUrl = banner ? banner.dataset.returnUrl || '' : '';
	const returnTitle = banner ? banner.dataset.returnTitle || '' : '';

	// A fresh submit supersedes the previous error; a retry (attempt > 1)
	// keeps the form as it is.
	if (attempt === 1) {
		clearInlineError(form);
	}

	// In-flight: the button is already aria-disabled (runExclusive); only the
	// label changes here.
	if (attempt > 1) {
		submitButton.textContent = (
			i18n.ackRetrying || ''
		)
			.replace('{attempt}', String(attempt))
			.replace('{max}', String(MAX_RETRIES));
	} else {
		submitButton.textContent = i18n.ackProcessing || '';
	}

	const formData = new FormData();
	formData.append('action', 'dpma_acknowledge');
	formData.append('document_id', documentId.value);
	formData.append('nonce', config.ackNonce || '');
	// The reader's declaration, verified by the server: the no-JS form posts the
	// checkbox itself, so the script sends the same field when it is ticked.
	const confirmBox = form.querySelector('input[name="dpma_confirm"]');
	if (confirmBox && confirmBox.checked) {
		formData.append('dpma_confirm', '1');
	}

	// G7 — read-time capture: the capture module registers the tracker
	// with dpma-ack-gate; attach its values to the ack payload. scrollPct()
	// is null when reach could not be measured on this page — omit the
	// field so the record stores "not measured" rather than 0.
	const rt = getReadtimeTracker(form);
	if (rt) {
		formData.append('dwell_seconds', String(rt.dwellSeconds()));
		const reach = rt.scrollPct();
		if (typeof reach === 'number' && Number.isFinite(reach)) {
			formData.append('scroll_pct', String(reach));
		}
		// The server-signed render time of this form. The server caps the
		// dwell above at the time since then; without it the dwell is
		// unverified (not recorded).
		const readtimeToken = form.getAttribute('data-readtime-token');
		if (readtimeToken) {
			formData.append('readtime_token', readtimeToken);
		}
	}

	// G8 — comprehension trail. The quiz step (if active) hangs the issued
	// token plus the user's answers in the dpma-ack-gate state so the submit
	// payload binds to the same question set the server signed. The guard
	// at the top of this function has already short-circuited any submit
	// where the token or answers aren't ready, so by the time we reach
	// here the payload is complete.
	const cq = getComprehension(form);
	if (cq && cq.active && cq.token) {
		formData.append('comprehension_token', cq.token);
		(cq.questionIds || []).forEach(function (qid) {
			formData.append('comprehension_question_ids[]', String(qid));
		});
		const answers = cq.answers || {};
		Object.keys(answers).forEach(function (qid) {
			const val = answers[qid];
			if (Array.isArray(val)) {
				// multi_choice — submit each selected index separately so PHP
				// receives comprehension_answers[qid][] as an array.
				val.forEach(function (v) {
					formData.append(
						'comprehension_answers[' + qid + '][]',
						String(v)
					);
				});
			} else {
				formData.append(
					'comprehension_answers[' + qid + ']',
					String(val)
				);
			}
		});
	}

	/**
	 * The server answered: the acknowledgement is recorded, or refused with a message.
	 *
	 * @param {Object} data - Parsed admin-ajax response.
	 * @return {boolean} True once recorded.
	 */
	function onRecorded(data) {
		if (data.success) {
			/* The acknowledgement is recorded: announce it on the form. The
			   read-time capture stops its tracker on this event (JS26-F5-13);
			   a listener on the form can finish its own work for it. */
			form.dispatchEvent(new CustomEvent('dpma:acknowledged'));
			if (banner) {
				banner.classList.remove('dpma-ack-required');
				banner.classList.add('dpma-ack-confirmed');
				// Build banner content via DOM API — no innerHTML with dynamic values.
				const ackIcon = document.createElement('span');
				ackIcon.className = 'dpma-ack-icon';
				ackIcon.setAttribute('aria-hidden', 'true');
				ackIcon.textContent = '✓';
				const ackContent = document.createElement('div');
				ackContent.className = 'dpma-ack-content';
				const titleStrong = document.createElement('strong');
				/* The banner is a role="region" named by aria-labelledby, which
				   pointed at the <h3> that replaceChildren() just removed. Carry
				   the id over to the thank-you title so the region keeps its
				   accessible name (BA-pre-1). */
				const labelId = banner.getAttribute('aria-labelledby');
				if (labelId) {
					titleStrong.id = labelId;
				}
				titleStrong.textContent =
					i18n.ackThanksTitle || '';
				ackContent.appendChild(titleStrong);
				ackContent.appendChild(
					document.createTextNode(
						' ' +
							(i18n.ackConfirmedText || '')
					)
				);
				if (data.data && data.data.expires) {
					const expiresP = document.createElement('p');
					expiresP.className = 'dpma-ack-expires';
					/* One translatable sentence with a {date} token, so the date
					   sits wherever the language puts it (a label with the date
					   appended fixed the word order). */
					expiresP.textContent = fillTokens(i18n.ackExpiresOn || '', {
						date: data.data.expires,
					});
					ackContent.appendChild(expiresP);
				}
				banner.replaceChildren(ackIcon, ackContent);
			}
			// RP-09 — the banner above is the only node this handler used
			// to refresh. The top-of-content obligation callout (defined in
			// class-document-template.php) goes stale until reload unless
			// it is refreshed here too. DOM API only — no innerHTML.
			const obligationCallout = document.querySelector(
				'.dpma-ack-obligation'
			);
			if (obligationCallout) {
				// The callout holds no focus (the submit control that does is
				// in the form), so removing it needs no focus move.
				obligationCallout.remove();
			}
			// The PDF is demoted to a secondary action only while the
			// acknowledgement is owed (class-document-template.php);
			// once it is recorded the PDF is the primary button again.
			const pdfDownload = document.querySelector(
				'.dpma-pdf-download--secondary'
			);
			if (pdfDownload) {
				pdfDownload.classList.remove(
					'dpma-pdf-download--secondary'
				);
			}
			let returnLink = null;
			if (returnUrl && banner) {
				const returnP = document.createElement('p');
				returnP.className = 'dpma-ack-return';
				returnLink = document.createElement('a');
				// Server-built permalink, still scheme-validated (JS-01).
				returnLink.href = safeHref(returnUrl);
				returnLink.textContent = returnTitle || returnUrl;
				/* The whole sentence is one translatable string with a {title}
				   token, so the link can sit wherever the language wants it
				   (the "Return to:" label used to be a fragment with the link
				   concatenated after it). */
				const returnParts = (
					i18n.ackReturnTo || ''
				).split('{title}');
				returnP.appendChild(document.createTextNode(returnParts[0]));
				returnP.appendChild(returnLink);
				if (returnParts.length > 1) {
					returnP.appendChild(
						document.createTextNode(
							returnParts.slice(1).join('{title}')
						)
					);
				}
				const returnHost =
					banner.querySelector('.dpma-ack-content') || banner;
				returnHost.appendChild(returnP);
			}
			/* Swapping the banner removed the focused Acknowledge button, so
			   focus fell to <body>. Put it on the next action — the way back
			   to the gated page when there is one, else the confirmation —
			   and say the way back exists (BA-JS-02). */
			const ownerDoc = banner ? banner.ownerDocument : document;
			if (
				banner &&
				(!ownerDoc.activeElement ||
					ownerDoc.activeElement === ownerDoc.body)
			) {
				if (returnLink) {
					returnLink.focus();
				} else {
					banner.setAttribute('tabindex', '-1');
					banner.focus();
				}
			}
			/* One announcement, one translated sentence: the announcer clears and
			   re-sets its region, so a second call would drop the first. With a
			   way back the sentence carries the {title} token; without one it
			   is the plain confirmation. */
			announceToScreenReader(
				returnLink && i18n.ackSuccessReturnSr
					? fillTokens(i18n.ackSuccessReturnSr, {
							title: returnLink.textContent,
					  })
					: i18n.ackSuccessSr || ''
			);
			// The swapped banner is in view (the submit button lived in it and
			// focus moves onto it), so it is the one visible confirmation; a
			// toast on top would say the same thing twice. Only a form with no
			// banner around it falls back to the toast, whose own announcement
			// is silenced (`announce: false`) because the call above is the one
			// screen-reader users hear.
			if (!banner) {
				showToast(
					i18n.ackSuccessSr || '',
					{ type: 'success', announce: false }
				);
			}
			// UX review 2026-05-19 Tier-3 Bundle C — 2E-022 / 2E-D4:
			// After a successful acknowledgement, surface the user's next
			// required document so forward momentum doesn't stall. The
			// REST call is best-effort — failure is silently swallowed.
			if (config && config.restUrl && banner) {
				fetchJSON(
					restEndpoint(
						config.restUrl,
						'dpma/v1/my-outstanding-acknowledgements'
					),
					{ nonce: config.nonce }
				)
					.then(function (res) {
						if (
							!res ||
							!res.outstanding ||
							!res.outstanding.length
						) {
							return;
						}
						const next = res.outstanding[0];
						const nextP = document.createElement('p');
						nextP.className = 'dpma-ack-next';
						const nextLink = document.createElement('a');
						// REST-provided URL — scheme-validate (JS-01).
						nextLink.href = safeHref(next.permalink);
						nextLink.textContent = next.title;
						/* The whole sentence is one translatable string with a {title}
						   token (F19-04); the title goes in as a link between the text
						   either side of the token, so word order is the translator's. */
						const nextParts = (
							i18n.ackNextDocument || ''
						).split('{title}');
						nextP.appendChild(
							document.createTextNode(nextParts[0])
						);
						nextP.appendChild(nextLink);
						if (nextParts.length > 1) {
							nextP.appendChild(
								document.createTextNode(
									nextParts.slice(1).join('{title}')
								)
							);
						}
						// Append below the existing banner content.
						const content =
							banner.querySelector('.dpma-ack-content');
						if (content) {
							content.appendChild(nextP);
							/* Arrives after the success announcement, with no focus move of
							   its own, so say that the link now exists (BA-pre-3). */
							announceToScreenReader(
								fillTokens(
									i18n.ackNextDocument || '',
									{ title: next.title }
								)
							);
						}
					})
					.catch(function () {
						// Best-effort. Silent failure.
					});
			}
			return true;
		}

		// Server returned an explicit error — do not retry.
		showInlineError(
			form,
			data.data?.message ||
				i18n.error || ''
		);
		submitButton.textContent = i18n.ackButton || '';
		return false;
	}

	/**
	 * The REQUEST failed. Only a rejection of the request itself is classified and
	 * retried (see below); an error thrown while building the success view above is
	 * not a transport failure, so it must not replay the state-changing POST.
	 *
	 * @param {Error} err - Rejection reason from postMultipart().
	 * @return {boolean|Promise<boolean>} Outcome of this attempt, or of the retry.
	 */
	function onRequestFailed(err) {
		/* Classify before deciding to retry. This chain used to retry on
		   ANY rejection and report every one as "Unable to connect" — so a
		   malformed or HTML response (PHP fatal, WAF interstitial, proxy
		   error page) replayed the state-changing dpma_acknowledge POST
		   three times and then told the user, untruthfully, to check their
		   connection (audit 2026-08-12, JS-A-08).

		   The window widened after this site moved onto postMultipart():
		   the shared helper now also throws on a non-2xx and on an
		   unexpected body shape, both of which are answers from a server
		   that IS reachable. A genuine transport failure is the one case
		   fetch() reports as a TypeError; everything else is terminal. */
		const isTransport = err instanceof TypeError;

		if (!isTransport) {
			/* Only a message the SERVER supplied is user copy, and fetch-
			   helpers marks those with `serverMessage`. `status` alone is
			   not that mark: it is set on every non-2xx, where the message
			   is the helper's own "Request failed (400)". Anything else
			   here — a deadline abort ("signal is aborted without reason"),
			   "Invalid JSON in response (500)" — is a developer diagnostic
			   and must not reach the reader (JS26-F5-08).

			   admin-ajax answers a request it will not route for this
			   session with a bare 400 (signed out: there is no nopriv
			   handler) or 403 (a rejected nonce), with no message of its
			   own. Retrying cannot fix either; the reader has to reload and
			   sign in again, so say that. */
			const isSessionRefusal =
				err && (400 === err.status || 403 === err.status);
			showInlineError(
				form,
				(err && err.serverMessage ? err.message : '') ||
					(isSessionRefusal ? i18n.ackSessionExpired : '') ||
					i18n.error || ''
			);
			submitButton.textContent = i18n.ackButton || '';
			return false;
		}

		// Network / transport failure — retry with exponential backoff.
		if (attempt < MAX_RETRIES) {
			const delay = BASE_DELAY * Math.pow(2, attempt - 1);
			/* The retry is part of the same exclusive task: the button stays
			   busy through the wait and the next attempt's outcome becomes
			   this task's outcome. */
			return new Promise(function (resolve) {
				setTimeout(function () {
					resolve(submitAcknowledgement(form, config, attempt + 1));
				}, delay);
			});
		}

		showInlineError(
			form,
			i18n.ackRetryFailed || ''
		);
		submitButton.textContent = i18n.ackButton || '';
		// Same reasoning as the success path above — the explicit
		// announceToScreenReader() call is this handler's single
		// announcement; silence the toast's own duplicate.
		announceToScreenReader(
			i18n.ackRetryFailed || ''
		);
		showToast(
			i18n.ackRetryFailed || '',
			{ type: 'error', announce: false }
		);
		return false;
	}

	// then(onFulfilled, onRejected), not then().catch(): the rejection handler is
	// attached to the request promise alone.
	return postMultipart(config.ajaxUrl, formData).then(
		onRecorded,
		onRequestFailed
	);
}

let inlineErrorSeq = 0;

/**
 * Show an inline error message instead of a blocking alert.
 *
 * The message stays until the reader's next submit or until the confirmation
 * gate changes (see clearInlineError()) — it is a form error on a
 * compliance-blocking path, not a toast, so a timer must not remove it before
 * it has been read. It is also tied to the submit button through
 * `aria-describedby`, so a reader who missed the alert can rediscover it
 * (JS26-F5-07).
 *
 * @param {HTMLElement} container - Container to show message in.
 * @param {string}      message   - Error message.
 */
function showInlineError(container, message) {
	let errorEl = container.querySelector('.dpma-inline-error');

	if (!errorEl) {
		errorEl = document.createElement('div');
		errorEl.className = 'dpma-inline-error';
		errorEl.setAttribute('role', 'alert');
		inlineErrorSeq += 1;
		errorEl.id = 'dpma-inline-error-' + inlineErrorSeq;
		container.appendChild(errorEl);
	}

	errorEl.textContent = message;

	const submitBtn = container.querySelector('button[type="submit"]');
	if (submitBtn) {
		toggleDescribedBy(submitBtn, errorEl.id, true);
	}
}

/**
 * Remove the inline error (if any) and its `aria-describedby` link.
 *
 * @param {HTMLElement} container - Container the error was shown in.
 */
function clearInlineError(container) {
	const errorEl = container.querySelector('.dpma-inline-error');
	if (!errorEl) {
		return;
	}
	const submitBtn = container.querySelector('button[type="submit"]');
	if (submitBtn) {
		toggleDescribedBy(submitBtn, errorEl.id, false);
	}
	errorEl.remove();
}

/**
 * Install the G8 comprehension-quiz gate on a form. Issues a quiz from the
 * REST endpoint when the user first checks the confirmation box and renders
 * the questions inline. The submit button stays disabled until every question
 * is answered. The first submit attempt forwards the answers to the ack
 * endpoint, which performs the authoritative grading.
 *
 * @param {HTMLFormElement}   form         - The acknowledgement form.
 * @param {HTMLInputElement}  checkbox     - Confirmation checkbox.
 * @param {HTMLButtonElement} submitButton - Submit button to gate.
 * @param {Object}            i18n         - i18n strings.
 * @param {Object}            config       - Frontend config (restUrl, nonce).
 */
function installComprehensionGate(form, checkbox, submitButton, i18n, config) {
	const active = form.getAttribute('data-compq-active') === '1';
	if (!active) {
		return;
	}

	const host = form.querySelector('[data-comprehension-host]');
	if (!host) {
		return;
	}

	let quizLoaded = false;
	let quizPending = false;
	let allAnsweredCache = false;
	const gate = getAckGate(form);
	setComprehension(form, {
		active: true,
		token: '',
		questionIds: [],
		answers: {},
	});

	// Recompute on demand and on each answer-change event. Avoids the cost
	// of querying the DOM on every gate evaluation for a value that only
	// changes when the user picks/unpicks a radio.
	function recomputeAllAnswered() {
		const qs = host.querySelectorAll('[data-question-id]');
		if (qs.length === 0) {
			allAnsweredCache = false;
			return;
		}
		for (let i = 0; i < qs.length; i++) {
			const qType =
				qs[i].getAttribute('data-question-type') || 'single_choice';
			if (qType === 'multi_choice') {
				// At least one checkbox checked is sufficient to proceed.
				if (!qs[i].querySelector('input[type="checkbox"]:checked')) {
					allAnsweredCache = false;
					return;
				}
			} else if (!qs[i].querySelector('input[type="radio"]:checked')) {
				allAnsweredCache = false;
				return;
			}
		}
		allAnsweredCache = true;
	}

	// Contribute the comprehension gate to the form's composite submit gate.
	// Independent of any other predicate — the registry ANDs them. Before the
	// quiz is issued (or while it is loading) the predicate is false, keeping
	// the button disabled until every question is answered.
	/* The one element that says why the quiz is blocking the button: the quiz
	   instruction while questions are unanswered, or the load / cooldown error.
	   Its text and class switch with the state; the gate shows it and links it
	   to the button only while this predicate fails. `data-ack-reason-keep`: it
	   stays in place once the quiz is answered, so the questions do not shift.
	   Empty and hidden until the quiz has something to say. */
	const reasonEl = document.createElement('p');
	reasonEl.id =
		'dpma-compq-reason-' + (form.getAttribute('data-document-id') || '0');
	reasonEl.setAttribute('data-ack-reason-keep', '');
	reasonEl.hidden = true;

	/**
	 * Put one error into the reason element and show it as the host's content.
	 *
	 * @param {string} message - Error to show.
	 */
	function showQuizReasonError(message) {
		reasonEl.className = 'dpma-comprehension-error';
		reasonEl.textContent = message;
		reasonEl.hidden = false;
		host.replaceChildren(reasonEl);
		host.hidden = false;
	}

	gate.addPredicate(function () {
		return quizLoaded && allAnsweredCache;
	}, reasonEl);

	/* Server-rendered "Try again" control for a quiz that failed to load. It
	   lives outside the host, whose children are replaced on every render. */
	const retryBtn = form.querySelector('[data-compq-retry]');

	/**
	 * Show why the quiz is unavailable and offer to load it again.
	 *
	 * The gate predicate stays false, so the Acknowledge button stays
	 * aria-disabled with this message as its stated reason: the server refuses
	 * the acknowledgement without a quiz token for every failure except an
	 * empty pool, so releasing the gate here would only produce an enabled
	 * button that refuses.
	 *
	 * @param {string} message - Error to show.
	 */
	function showQuizLoadError(message) {
		showQuizReasonError(message);
		if (retryBtn) {
			retryBtn.hidden = false;
		}
		announceToScreenReader(message);
	}

	/**
	 * Withdraw the load error and its "Try again" control.
	 *
	 * Focus on the control would fall to <body> when it is hidden, so it moves
	 * to the confirmation checkbox first; a rendered quiz then takes it on.
	 */
	function clearQuizLoadError() {
		if (retryBtn && !retryBtn.hidden) {
			if (retryBtn.ownerDocument.activeElement === retryBtn) {
				checkbox.focus();
			}
			retryBtn.hidden = true;
		}
	}

	/**
	 * Open the quiz slot, busy, before the quiz is requested.
	 *
	 * The quiz arrives after a round trip and is taller than anything on the
	 * page at the moment the box is ticked, so it used to push the button and
	 * everything below it down when it landed. The host is shown now with a
	 * loading line and room for the questions the document shows (read from
	 * `data-compq-show`, clamped); the stylesheet reserves that room only while
	 * the host is `aria-busy`. Done in ensureQuiz() so a retry gets it too.
	 */
	function reserveQuizSpace() {
		const shown = parseInt(form.getAttribute('data-compq-show') || '', 10);
		const rows = Math.min(
			QUIZ_RESERVE_MAX_ROWS,
			Math.max(1, Number.isNaN(shown) ? 1 : shown)
		);
		/* A load error from an earlier attempt is the reason element, which
		   the host's children are about to replace: empty it so the button
		   stops pointing at text that is no longer on the page. */
		reasonEl.hidden = true;
		reasonEl.textContent = '';
		const loading = document.createElement('p');
		loading.className = 'dpma-comprehension-loading';
		loading.textContent = i18n.loading || '';
		host.replaceChildren(loading);
		host.style.setProperty('--dpma-compq-rows', String(rows));
		host.setAttribute('aria-busy', 'true');
		host.hidden = false;
		gate.evaluate();
	}

	/**
	 * Drop the reservation. Every outcome calls this first: the quiz, a
	 * cooldown or load message, or no quiz at all then sizes the host itself.
	 */
	function releaseQuizSpace() {
		host.removeAttribute('aria-busy');
		host.style.removeProperty('--dpma-compq-rows');
	}

	/**
	 * Request the quiz once; a failed request may be repeated.
	 *
	 * @return {Promise<boolean>} True once a quiz (or the server's "no quiz
	 *         required") is in place, false when the request failed or did
	 *         not start.
	 */
	function ensureQuiz() {
		if (quizLoaded || quizPending) {
			return Promise.resolve(quizLoaded);
		}
		quizPending = true;
		/* The host is not a live region (F-S6-07): every outcome below is
		   spoken once, by its own announceToScreenReader() call, so nothing
		   needs to hold AT back while the quiz is built. */
		reserveQuizSpace();
		return fetchComprehensionQuiz(form, config).then(function (result) {
			quizPending = false;
			releaseQuizSpace();

			if (!result || !result.ok || !result.data) {
				const failure = result && result.data ? result.data : null;
				// Check both WP REST error code and our custom error field.
				const errCode = failure
					? failure.error || failure.code || ''
					: '';

				if (errCode === 'cooldown') {
					clearQuizLoadError();
					// Retry limit exceeded — block and show message.
					const cooldownMessage =
						(failure && failure.message) ||
						i18n.compqCooldown || '';
					showQuizReasonError(cooldownMessage);
					/* Assertive: the user is locked out of a compliance action
					   and previously received no feedback at all. */
					announceToScreenReader(cooldownMessage, 'assertive');
				} else if (errCode === 'pool_empty') {
					/* The document's question pool was emptied after this page
					   was rendered. The server decides "quiz required" with the
					   same predicate (no pool, no quiz), so it now accepts the
					   acknowledgement without a token: stand the quiz down here
					   too, so the submit guard and the payload agree with it. */
					clearQuizLoadError();
					host.replaceChildren();
					host.hidden = true;
					reasonEl.hidden = true;
					reasonEl.textContent = '';
					getComprehension(form).active = false;
					quizLoaded = true;
					allAnsweredCache = true;
				} else {
					/* Network, 5xx, an expired nonce: the server still requires
					   a token, so the quiz stays required. Say so, and offer to
					   load it again. */
					showQuizLoadError(
						(failure &&
							'string' === typeof failure.message &&
							failure.message) ||
							i18n.compqLoadFailed ||
							i18n.error ||
							''
					);
				}
				gate.evaluate();
				return quizLoaded;
			}
			const data = result.data;
			const questions = data.questions || [];
			clearQuizLoadError();
			renderComprehensionQuiz(host, questions, i18n, reasonEl);

			/* WCAG 2.2 SC 4.1.3 Status Messages / 3.2.2 On Input, on a
			   compliance-blocking control. Ticking the box previously produced
			   silence: no announcement, no focus move, and an Acknowledge
			   button that stayed disabled for no stated reason. */
			announceToScreenReader(
				fillTokens(
					pluralText(
						i18n.compqAddedPlural,
						questions.length,
						'',
						''
					),
					{ count: questions.length }
				)
			);

			const quizHeading = host.querySelector(
				'.dpma-comprehension-heading'
			);
			if (quizHeading) {
				quizHeading.focus();
			}
			setComprehension(form, {
				active: true,
				token: String(data.token || ''),
				questionIds: (data.questions || []).map(function (q) {
					return String(q.id);
				}),
				answers: {},
			});
			quizLoaded = true;
			recomputeAllAnswered();
			host.addEventListener('change', function (e) {
				if (
					e.target &&
					e.target.matches('[data-comprehension-input]')
				) {
					getComprehension(form).answers = readQuizAnswers(host);
					recomputeAllAnswered();
					gate.evaluate();
				}
			});
			gate.evaluate();
			return true;
		});
	}

	if (retryBtn) {
		retryBtn.addEventListener('click', function () {
			/* Busy through the request: the button keeps focus, and resolves
			   false (so it is released) when the load fails again. On success
			   it is hidden and focus moves to the quiz heading. */
			runExclusive(retryBtn, ensureQuiz);
		});
	}

	checkbox.addEventListener('change', function () {
		if (checkbox.checked) {
			ensureQuiz();
		}
		gate.evaluate();
	});

	// Initial sync so the button starts in the correct state even before
	// the first user event — important so a hot-reload or persisted form
	// state doesn't render the button enabled momentarily.
	gate.evaluate();
}

/**
 * Initialize acknowledgement form handling.
 *
 * @param {Object} config - Configuration with ajaxUrl and ackNonce.
 */
export function initAcknowledgement(config) {
	const ackForms = document.querySelectorAll('.dpma-ack-form');
	const i18n = (config && config.i18n) || {};

	ackForms.forEach(function (form) {
		const checkbox = form.querySelector('input[type="checkbox"]');
		const submitButton = form.querySelector('button[type="submit"]');

		if (checkbox && submitButton) {
			// Install the composite submit-gate first so every gate below
			// registers its predicate against it. The checkbox 'change'
			// listener that re-evaluates the gate lives inside the registry
			// (dpma-ack-gate).
			// The server renders the button enabled, because without this
			// module the form posts to admin-post.php and the checkbox's native
			// `required` is the gate; the registry's first evaluation disables
			// it here until the gates pass.
			ensureAckGate(form, checkbox, submitButton);
			// Changing the confirmation is the reader acting on the error:
			// drop it.
			checkbox.addEventListener('change', function () {
				clearInlineError(form);
			});
			installComprehensionGate(
				form,
				checkbox,
				submitButton,
				i18n,
				config
			);

			// Announce the initialised form so another module can attach its
			// own gate predicate + tracker. The gate registry on the form is
			// the contract; attach order does not matter because predicates
			// are AND-ed.
			document.dispatchEvent(
				new CustomEvent('dpma:ack-form-init', {
					detail: { form },
				})
			);

			// Take the submit over from the no-JS post: this path adds the
			// read-time and comprehension trail, retries a transport failure
			// and updates the page in place.
			form.addEventListener('submit', function (e) {
				e.preventDefault();
				handleAcknowledgement(form, config);
			});
		}
	});
}
