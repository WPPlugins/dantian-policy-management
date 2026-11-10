/**
 * Shared progress UI of the async job pipeline (D-4).
 *
 * Starts a background job over REST (`POST dpma/v1/jobs`), polls its status,
 * and renders progress, cancel, failure and the finished download into a
 * server-rendered region:
 *
 *   <div class="dpma-job" data-dpma-job-region hidden>
 *     <progress max="100" value="0"></progress>
 *     <p role="status" aria-live="polite" aria-atomic="true"></p>
 *     <p role="alert" hidden></p>
 *     <button type="button" data-dpma-job-cancel>…</button>
 *     <a class="button button-primary" data-dpma-job-download hidden>…</a>
 *   </div>
 *
 * Strings come only from JSON islands: the shared one
 * (`#dpma-job-runner-config`), plus an optional per-page island named by the
 * region's `data-dpma-job-config` attribute, so each plugin's strings stay in
 * its own text domain. Server strings are written with textContent only.
 *
 * Accessibility: the status line is announced when the status changes and at
 * most once per 25% of progress (never on every poll); on completion focus
 * moves to the download link, on failure to the error, and on cancel back to
 * the submit button. The submit button is aria-disabled while a job runs.
 *
 * Without JavaScript the form posts to its own server handler, which starts
 * the same background job and redirects to that job's status page.
 *
 * @module dpma-job-runner
 * @package
 */

import { fetchResult, restEndpoint } from 'dpma-fetch-helpers';
import { getConfig } from 'dpma-config';
import { formatPositional, safeHref } from 'dpma-utils';

const BASE_CONFIG_ID = 'dpma-job-runner-config';
const TERMINAL = ['complete', 'failed', 'cancelled'];
const BACKOFF_AFTER_MS = 30000;
// Consecutive failed polls (network errors or 5xx answers) before the runner
// stops and says so; with the back-off this is about 45 s of silence.
const MAX_POLL_FAILURES = 6;
// A region that was hidden is in the accessibility tree only after it has been
// shown for a moment; the first status text is written after this delay so a
// screen reader sees it as a change to a live region it already knows.
const FIRST_ANNOUNCE_DELAY_MS = 100;

// One click listener per cancel button, however many times a region is
// (re)attached. The listener calls the CURRENT run's cancel handler, held here.
const cancelBindings = new WeakMap();

// One run per progress region. `regionRuns` holds the region's live run (so a
// second `attachProgress()` or submit cannot start a second one beside it);
// `regionResumes` holds the pending resume lookup of a region, which is not a
// run yet but is about to become one if the user already has a job going.
const regionRuns = new WeakMap();
const regionResumes = new WeakMap();

// The in-flight "active jobs" request, keyed by REST root. Every consumer that
// resumes on page load asks for the same list, so a second caller joins the
// request already on the wire instead of sending its own. The entry lives only
// while the request does: it is dropped the moment the request settles, so it
// holds no answer, and a resume after a submit asks again and sees the new job.
const activeJobLookups = new Map();

/**
 * The runner config for a region: the shared island, overlaid by the
 * region's own island when it names one.
 *
 * @param {HTMLElement|null} region - Progress region.
 * @return {Object} Config with an `i18n` map.
 */
function configFor(region) {
	const base = getConfig(BASE_CONFIG_ID);
	// A region without its own island has no id to look up; getConfig() would
	// otherwise ask for an element whose id is the string "undefined".
	const extraId = region && region.dataset ? region.dataset.dpmaJobConfig : '';
	const extra = extraId ? getConfig(extraId) : {};
	return {
		pollMs: 2000,
		maxPollMs: 10000,
		...base,
		...extra,
		i18n: { ...(base.i18n || {}), ...(extra.i18n || {}) },
	};
}

/**
 * The parts of a progress region.
 *
 * @param {HTMLElement} region - Progress region.
 * @return {Object} Elements (any may be null).
 */
function partsOf(region) {
	return {
		progress: region.querySelector('progress'),
		status: region.querySelector('[role="status"]'),
		error: region.querySelector('[role="alert"]'),
		cancel:
			region.querySelector('[data-dpma-job-cancel]') ||
			region.querySelector('button'),
		download:
			region.querySelector('[data-dpma-job-download]') ||
			region.querySelector('a'),
	};
}

/**
 * Mark a submit control busy (or not) without removing it from the tab order.
 *
 * @param {HTMLElement|null} submit - Submit control.
 * @param {boolean}          busy   - Busy state.
 */
function setBusy(submit, busy) {
	if (!submit) {
		return;
	}
	if (busy) {
		submit.setAttribute('aria-disabled', 'true');
	} else {
		submit.removeAttribute('aria-disabled');
	}
}

/**
 * Move focus off the cancel button before it is hidden, so it does not fall to
 * <body>: to the submit control when there is one, else to the status line.
 *
 * @param {Object}           parts  - Region parts.
 * @param {HTMLElement|null} submit - Submit control.
 */
function leaveCancel(parts, submit) {
	if (!parts.cancel || parts.cancel.ownerDocument.activeElement !== parts.cancel) {
		return;
	}
	if (submit) {
		submit.focus();
	} else if (parts.status) {
		parts.status.tabIndex = -1;
		parts.status.focus();
	}
}

/**
 * Show an error in the region and move focus to it.
 *
 * @param {Object} parts   - Region parts.
 * @param {string} message - Text.
 */
function showError(parts, message) {
	if (!parts.error) {
		return;
	}
	parts.error.textContent = message;
	parts.error.hidden = false;
	parts.error.tabIndex = -1;
	parts.error.focus();
}

/**
 * Clear what a previous run left in a region, so nothing of it can be read as
 * the state of the run about to start.
 *
 * Hides the error and the download link (and drops the link's `href`, so a
 * stale file cannot be reached any other way), and rewinds the progress bar.
 * The status line is the caller's: it is a live region, and when it is first
 * written decides whether it is announced.
 *
 * @param {Object} parts - Region parts.
 */
function resetRegion(parts) {
	if (parts.error) {
		parts.error.hidden = true;
		parts.error.textContent = '';
	}
	if (parts.download) {
		parts.download.hidden = true;
		parts.download.removeAttribute('href');
	}
	if (parts.progress) {
		parts.progress.value = 0;
	}
}

/**
 * Status text for a job.
 *
 * @param {Object} job  - Job as returned by the REST API.
 * @param {Object} i18n - Strings.
 * @return {string} Text.
 */
function statusText(job, i18n) {
	const progress = job.progress || {};
	if ('queued' === job.status) {
		return i18n.queued || '';
	}
	if (progress.label && i18n[progress.label]) {
		return formatPositional(i18n[progress.label], progress.done, progress.total);
	}
	if (progress.total > 0) {
		return formatPositional(i18n.progress || '', progress.done, progress.total);
	}
	return i18n.running || '';
}

/**
 * A form's submit controls, as the browser itself defines them: every
 * form-associated control whose `type` is "submit" — a typeless `<button>`
 * (which defaults to submit), `<input type="submit">`, and a control outside
 * the form tied to it with `form="…"`. One definition, so a hand-written
 * selector cannot drift between callers.
 *
 * @param {HTMLFormElement} form - The form.
 * @return {HTMLElement[]} Submit controls, in document order.
 */
export function submitControls(form) {
	return Array.from(form.elements).filter((el) => 'submit' === el.type);
}

/**
 * Poll a job and render its progress into a region until it finishes.
 *
 * Dispatches `dpma-job:finished` on the region (detail: the job) when the job
 * reaches a terminal status, so a page can act on a job's `result`.
 *
 * @param {HTMLElement}      region            - Progress region.
 * @param {string}           jobId             - Job id.
 * @param {Object}           [options]         - Options.
 * @param {HTMLElement|null} [options.submit]  - Control to re-enable and to focus on cancel.
 * @param {Object}           [options.initial] - Job already known (e.g. the 202 body).
 * @return {{stop: Function}} Handle to stop polling.
 */
export function attachProgress(region, jobId, options = {}) {
	const cfg = configFor(region);
	const i18n = cfg.i18n;
	const parts = partsOf(region);
	const submit = options.submit || null;
	const url = restEndpoint(cfg.restRoot, 'jobs/' + jobId);
	const state = {
		status: '',
		bucket: -1,
		done: -1,
		lastProgressAt: Date.now(),
		interval: cfg.pollMs,
		timer: null,
		stopped: false,
		networkNoticeShown: false,
		failures: 0,
		job: null,
	};
	// Detaches this run from the cancel button once it ends (set below).
	let releaseCancel = () => {};

	// This run's claim on the region. A run still live on the region is
	// stopped and handed over, never left polling beside this one.
	const claim = {
		halt() {
			state.stopped = true;
			clearTimeout(state.timer);
			releaseCancel();
			setBusy(submit, false);
		},
	};
	const prior = regionRuns.get(region);
	if (prior) {
		prior.halt();
	}
	regionRuns.set(region, claim);
	const unclaim = () => {
		if (regionRuns.get(region) === claim) {
			regionRuns.delete(region);
		}
	};

	const wasHidden = region.hidden;
	region.hidden = false;
	resetRegion(parts);
	if (parts.cancel) {
		parts.cancel.hidden = false;
		setBusy(parts.cancel, false);
		if (i18n.cancel) {
			parts.cancel.textContent = i18n.cancel;
		}
	}
	setBusy(submit, true);

	const writeStatus = (text) => {
		if (parts.status && parts.status.textContent !== text) {
			parts.status.textContent = text;
		}
	};

	// Until the region has been visible for a moment, hold the latest status
	// text and write it once (last text wins); later updates are immediate.
	let announceReady = !wasHidden;
	let pendingText = null;
	if (wasHidden) {
		setTimeout(() => {
			announceReady = true;
			if (null !== pendingText) {
				writeStatus(pendingText);
				pendingText = null;
			}
		}, FIRST_ANNOUNCE_DELAY_MS);
	}

	const announce = (text) => {
		if (!announceReady) {
			pendingText = text;
			return;
		}
		writeStatus(text);
	};

	const finish = (job) => {
		state.stopped = true;
		clearTimeout(state.timer);
		releaseCancel();
		unclaim();
		setBusy(submit, false);
		leaveCancel(parts, submit);
		if (parts.cancel) {
			parts.cancel.hidden = true;
		}
		if ('complete' === job.status) {
			if (parts.progress) {
				parts.progress.value = 100;
			}
			// Only an http(s) (or relative) URL reaches the href; anything
			// else leaves the link hidden and reports the failure.
			const href =
				job.download_url && parts.download
					? safeHref(job.download_url, '')
					: '';
			if (href) {
				parts.download.href = href;
				// A placeholder template, so a translation can order the label
				// and the file name as its language needs; fall back to the plain
				// label when the template or the name is missing.
				parts.download.textContent =
					job.file && job.file.name && i18n.downloadNamed
						? formatPositional(i18n.downloadNamed, job.file.name)
						: i18n.download;
				parts.download.hidden = false;
				announce(i18n.complete || '');
				parts.download.focus();
			} else if (job.download_url && parts.download) {
				announce('');
				showError(parts, i18n.failed || '');
			} else {
				announce(i18n.completeNoFile || '');
			}
		} else if ('failed' === job.status) {
			announce('');
			showError(
				parts,
				(job.error && job.error.message) || i18n.failed || ''
			);
		} else {
			announce(i18n.cancelled || '');
			if (submit) {
				submit.focus();
			}
		}
		region.dispatchEvent(
			new CustomEvent('dpma-job:finished', { detail: job })
		);
	};

	// Stop polling for good and show why (focus moves to the message).
	const stopWithError = (message) => {
		state.stopped = true;
		clearTimeout(state.timer);
		releaseCancel();
		unclaim();
		setBusy(submit, false);
		leaveCancel(parts, submit);
		if (parts.cancel) {
			parts.cancel.hidden = true;
		}
		showError(parts, message);
	};

	// A poll that got no usable answer: back off, say so once, and give up
	// after MAX_POLL_FAILURES in a row rather than poll a failing server forever.
	const pollFailed = () => {
		state.failures++;
		if (state.failures >= MAX_POLL_FAILURES) {
			stopWithError(i18n.serverError || i18n.failed || '');
			return;
		}
		if (!state.networkNoticeShown) {
			state.networkNoticeShown = true;
			announce(i18n.network || '');
		}
		state.interval = Math.min(state.interval * 2, cfg.maxPollMs);
	};

	const render = (job) => {
		state.job = job;
		const progress = job.progress || {};
		const percent = Math.max(0, Math.min(100, Number(progress.percent) || 0));
		if (parts.progress) {
			parts.progress.value = percent;
		}
		if (job.status !== state.status || progress.done !== state.done) {
			state.lastProgressAt = Date.now();
			state.interval = cfg.pollMs;
		} else if (Date.now() - state.lastProgressAt > BACKOFF_AFTER_MS) {
			state.interval = Math.min(state.interval * 2, cfg.maxPollMs);
		}

		// Announce on a status change, and at most once per 25% of progress.
		const bucket = Math.floor(percent / 25);
		if (job.status !== state.status || bucket !== state.bucket) {
			announce(statusText(job, i18n));
		}
		state.status = job.status;
		state.bucket = bucket;
		state.done = progress.done;

		if (TERMINAL.includes(job.status)) {
			finish(job);
		}
	};

	// A poll can run a whole heavy step on the server when cron is not doing it,
	// so its deadline is the server's step budget for the job (`poll_timeout_ms`),
	// not the shared default. Without a usable value the helper's default applies.
	const pollTimeout = () => {
		const ms = state.job ? Number(state.job.poll_timeout_ms) : 0;
		return Number.isFinite(ms) && ms > 0 ? ms : undefined;
	};

	const poll = async () => {
		if (state.stopped) {
			return;
		}
		let res = null;
		try {
			res = await fetchResult(url, {
				nonce: cfg.nonce,
				timeout: pollTimeout(),
			});
		} catch (err) {
			res = null;
		}
		if (state.stopped) {
			return;
		}
		const code = res && res.data ? res.data.code : '';
		if (res && res.ok && res.data) {
			if (state.networkNoticeShown) {
				// Replace the "Lost contact" line with the current status.
				state.bucket = -1;
			}
			state.failures = 0;
			state.networkNoticeShown = false;
			render(res.data);
		} else if (
			res &&
			(401 === res.status || 'rest_cookie_invalid_nonce' === code)
		) {
			// Logged out, or the page's REST nonce expired: polling again
			// cannot succeed until the page is reloaded.
			stopWithError(i18n.sessionExpired || i18n.failed || '');
			return;
		} else if (res && (404 === res.status || 403 === res.status)) {
			stopWithError((res.data && res.data.message) || i18n.failed || '');
			return;
		} else {
			pollFailed();
		}
		if (!state.stopped) {
			state.timer = setTimeout(poll, state.interval);
		}
	};

	const cancelRun = async () => {
		// aria-disabled, not `disabled`: the button just pressed keeps focus.
		if (
			state.stopped ||
			'true' === parts.cancel.getAttribute('aria-disabled')
		) {
			return;
		}
		setBusy(parts.cancel, true);
		announce(i18n.cancelling || '');
		let res = null;
		try {
			res = await fetchResult(
				restEndpoint(cfg.restRoot, 'jobs/' + jobId + '/cancel'),
				{ method: 'POST', nonce: cfg.nonce }
			);
		} catch (err) {
			res = null;
		}
		if (state.stopped) {
			return;
		}
		if (res && res.ok && res.data) {
			if ('cancelled' === res.data.status) {
				finish({ id: jobId, status: 'cancelled' });
			}
			// 'cancelling': a runner holds the job and stops after its
			// current step; the next poll sees the cancelled status.
			return;
		}
		// Refused (e.g. 409, the task already finished) or not sent: the
		// button works again, and the status says why instead of
		// "Cancelling…". The next status change rewrites the line.
		setBusy(parts.cancel, false);
		announce(
			(res && res.data && res.data.message) ||
				i18n.cancelRefused ||
				(state.job ? statusText(state.job, i18n) : '')
		);
	};

	if (parts.cancel) {
		let binding = cancelBindings.get(parts.cancel);
		if (!binding) {
			binding = { run: null };
			const holder = binding;
			parts.cancel.addEventListener('click', () => {
				if (holder.run) {
					holder.run();
				}
			});
			cancelBindings.set(parts.cancel, binding);
		}
		binding.run = cancelRun;
	}
	// Let go of this run's handler once it ends, unless a newer run took over.
	releaseCancel = () => {
		const binding = parts.cancel ? cancelBindings.get(parts.cancel) : null;
		if (binding && binding.run === cancelRun) {
			binding.run = null;
		}
	};

	if (options.initial) {
		render(options.initial);
	}
	if (!state.stopped) {
		state.timer = setTimeout(poll, options.initial ? cfg.pollMs : 0);
	}

	return {
		stop() {
			state.stopped = true;
			clearTimeout(state.timer);
			releaseCancel();
			unclaim();
		},
	};
}

/**
 * Turn a form's submit into a background job start.
 *
 * @param {HTMLFormElement}  form                  - Form (keeps its server action for no-JS).
 * @param {Object}           options               - Options.
 * @param {string}           options.type          - Job type id.
 * @param {Function}         [options.collectArgs] - (form) => args object.
 * @param {HTMLElement|null} [options.region]      - Progress region (default: the form's own).
 * @param {Function}         [options.shouldStart] - (form, event) => boolean; false leaves the submit to the form's synchronous action.
 * @return {void}
 */
export function mountJobForm(
	form,
	{ type, collectArgs, region = null, shouldStart = null }
) {
	const target = region || form.querySelector('[data-dpma-job-region]');
	if (!target || !type) {
		return; // Leave the synchronous submit in place.
	}

	form.addEventListener('submit', async (event) => {
		if (shouldStart && !shouldStart(form, event)) {
			return; // Not a background submit: the form posts as it would without JS.
		}
		const submit =
			event.submitter ||
			submitControls(form)[0] ||
			null;
		event.preventDefault();
		// A resume lookup for this region is still in flight: wait for it, so
		// a job the user already has running is not started a second time.
		const resuming = regionResumes.get(target);
		if (resuming) {
			await resuming;
		}
		if (regionRuns.has(target)) {
			// One run per region: keep the existing one and point at it.
			const live = partsOf(target);
			if (live.status) {
				live.status.tabIndex = -1;
				live.status.focus();
			}
			return;
		}
		if (submit && 'true' === submit.getAttribute('aria-disabled')) {
			return;
		}

		const cfg = configFor(target);
		const parts = partsOf(target);
		setBusy(submit, true);
		// A re-run: the region still shows the previous run's status, full
		// progress bar and download link for the whole start request, and after
		// a failed start would show them beside the new error. Wipe them first;
		// say "waiting" at once only when the region is already on screen (a
		// first run is announced by attachProgress once the region is shown).
		const wasHidden = target.hidden;
		resetRegion(parts);
		if (parts.status && !wasHidden) {
			parts.status.textContent = cfg.i18n.queued || '';
		}
		target.hidden = false;

		let res;
		try {
			res = await fetchResult(restEndpoint(cfg.restRoot, 'jobs'), {
				method: 'POST',
				nonce: cfg.nonce,
				body: {
					type,
					args: collectArgs ? collectArgs(form) : {},
				},
			});
		} catch (err) {
			res = { ok: false, status: 0, data: null };
		}

		if (!res.ok || !res.data || !res.data.id) {
			setBusy(submit, false);
			// Nothing started, so there is no "waiting" to report.
			if (parts.status) {
				parts.status.textContent = '';
			}
			showError(
				parts,
				(res.data && res.data.message) || cfg.i18n.startFailed || ''
			);
			return;
		}
		attachProgress(target, res.data.id, { submit, initial: res.data });
	});
}

/**
 * Resume progress display for the current user's unfinished jobs after a
 * reload. A region is matched by `data-dpma-job-type`, else the container's
 * first region.
 *
 * @param {HTMLElement}      container        - Element holding the progress region(s).
 * @param {string[]}         types            - Job type ids this page shows.
 * @param {Object}           [options]        - Options.
 * @param {HTMLElement|null} [options.submit] - Submit control to mark busy; default: the submit of the form enclosing the region (a region outside its form needs this).
 * @return {Promise<number>} Jobs resumed.
 */
export async function resumeActive(
	container,
	types,
	{ submit = null } = {}
) {
	const regions = Array.from(
		container.querySelectorAll('[data-dpma-job-region]')
	);
	if (0 === regions.length) {
		return 0;
	}
	// Claim every region at once, before the lookup: a submit during the
	// request waits for it instead of starting a second job.
	let settle = () => {};
	const lookup = new Promise((resolve) => {
		settle = resolve;
	});
	regions.forEach((region) => regionResumes.set(region, lookup));
	try {
		return await resumeFrom(regions, types, submit);
	} finally {
		regions.forEach((region) => {
			if (regionResumes.get(region) === lookup) {
				regionResumes.delete(region);
			}
		});
		settle();
	}
}

/**
 * Request the user's active jobs, single-flight per REST root.
 *
 * Callers that arrive while a request is in flight share its promise; each
 * filters the list by its own job types. The shared entry is cleared when the
 * request settles (success or failure), so a later call fetches fresh.
 *
 * @param {Object} cfg - The runner config of a region (`restRoot`, `nonce`).
 * @return {Promise<Object>} The `fetchResult()` answer.
 */
function fetchActiveJobs(cfg) {
	const key = cfg.restRoot;
	const inFlight = activeJobLookups.get(key);
	if (inFlight) {
		return inFlight;
	}
	const request = fetchResult(
		restEndpoint(cfg.restRoot, 'jobs', { status: 'active' }),
		{ nonce: cfg.nonce }
	);
	const lookup = request.finally(() => {
		if (activeJobLookups.get(key) === lookup) {
			activeJobLookups.delete(key);
		}
	});
	activeJobLookups.set(key, lookup);
	return lookup;
}

/**
 * Fetch the user's active jobs and attach the ones this page shows.
 *
 * @param {HTMLElement[]}    regions - The container's progress regions (at least one).
 * @param {string[]}         types   - Job type ids this page shows.
 * @param {HTMLElement|null} submit  - Submit control to mark busy, or null.
 * @return {Promise<number>} Jobs resumed.
 */
async function resumeFrom(regions, types, submit) {
	const first = regions[0];
	const cfg = configFor(first);
	let res;
	try {
		res = await fetchActiveJobs(cfg);
	} catch (err) {
		return 0;
	}
	if (!res.ok || !res.data || !Array.isArray(res.data.jobs)) {
		return 0;
	}

	let resumed = 0;
	res.data.jobs.forEach((job) => {
		if (!types.includes(job.type)) {
			return;
		}
		const region =
			regions.find((el) => el.dataset.dpmaJobType === job.type) || first;
		if (regionRuns.has(region)) {
			return; // One job per region.
		}
		const form = region.closest('form');
		attachProgress(region, job.id, {
			initial: job,
			submit: submit || (form ? submitControls(form)[0] || null : null),
		});
		resumed++;
	});
	return resumed;
}
