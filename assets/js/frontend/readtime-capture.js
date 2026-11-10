/**
 * Read-time capture (G7 — Free).
 *
 * Captures how long an acknowledgement form's document has been read (dwell
 * seconds, paused while the tab is hidden) and how far through the content the
 * reader has actually got (block-reach percent via the shared
 * `dpma-reading-reach` tracker). On submit, Free's acknowledgement module
 * reads these values from the tracker registered with `dpma-ack-gate` and
 * attaches them to the ack payload, where they are stored on the acknowledgement record.
 *
 * Capture is passive: nothing here gates the acknowledge button. Other
 * modules may read the tracker through `getReadtimeTracker(form)` (from
 * `dpma-ack-gate`):
 *
 *  - `dwellSeconds()`          current dwell count for this session
 *  - `scrollPct()`             current reach percent, or null when the reach
 *                              tracker could not initialise (so "unmeasurable"
 *                              is never recorded as 0)
 *  - `stop()`                  tear the tracker down once the form is done with
 *                              (clears the 1 Hz timer and the visibility and
 *                              reach listeners); idempotent. Called on the
 *                              form's `dpma:acknowledged` event.
 *
 * @module @dpma/readtime-capture
 * @package
 */

import {
	initReadingReachTracker,
	getReachPct,
	isReadingReachActive,
	subscribeToReadingReach,
} from 'dpma-reading-reach';
import { getReadtimeTracker, setReadtimeTracker } from 'dpma-ack-gate';

/**
 * Install the capture tracker on one acknowledgement form.
 *
 * @param {HTMLFormElement} form - The acknowledgement form.
 */
function installCapture(form) {
	const active = form.getAttribute('data-readtime-active') === '1';
	if (!active) {
		return;
	}

	let dwellSeconds = 0;
	let dwellTimer = null;
	let reachAvailable = false;
	let stopped = false;
	function startTimer() {
		if (dwellTimer || stopped) {
			return;
		}
		dwellTimer = setInterval(function () {
			dwellSeconds += 1;
		}, 1000);
	}

	function stopTimer() {
		if (dwellTimer) {
			clearInterval(dwellTimer);
			dwellTimer = null;
		}
	}

	// Count only while the tab is visible — background time is not reading.
	if (!document.hidden) {
		startTimer();
	}
	function onVisibilityChange() {
		if (document.hidden) {
			stopTimer();
		} else {
			startTimer();
		}
	}
	document.addEventListener('visibilitychange', onVisibilityChange);

	// Content-block reach. Idempotent init: the reading bar may have
	// initialised the shared tracker already.
	reachAvailable = initReadingReachTracker();

	const tracker = setReadtimeTracker(form, {
		dwellSeconds() {
			return dwellSeconds;
		},
		scrollPct() {
			// Distinguish "not measurable on this page" (null → the ack
			// record stores no reach value) from a genuine 0% reach.
			if (!reachAvailable && !isReadingReachActive()) {
				return null;
			}
			return getReachPct();
		},
		stop() {
			if (stopped) {
				return;
			}
			stopped = true;
			stopTimer();
			document.removeEventListener(
				'visibilitychange',
				onVisibilityChange
			);
			unsubscribeReach();
		},
	});

	// Note when the shared reach tracker becomes measurable after install, so
	// scrollPct() stops reporting "unmeasurable" (null).
	const unsubscribeReach = subscribeToReadingReach(function () {
		if (!reachAvailable) {
			reachAvailable = isReadingReachActive();
		}
	});

	// The form is done once its acknowledgement is recorded: stop the 1 Hz
	// dwell timer and its listeners rather than letting them run for a form
	// that is gone (JS26-F5-13).
	form.addEventListener('dpma:acknowledged', function () {
		tracker.stop();
	});
}

/**
 * Install capture on a form once.
 *
 * @param {HTMLFormElement} form - The acknowledgement form.
 */
function processForm(form) {
	if (!form || getReadtimeTracker(form)) {
		return;
	}
	installCapture(form);
}

/**
 * Initialise capture across all ack forms. Robust to execution order vs the
 * acknowledgement module: the event listener catches forms initialised after
 * this module loads; the initial scan catches forms initialised before it.
 */
function initReadtimeCapture() {
	document.addEventListener('dpma:ack-form-init', function (e) {
		const detail = (e && e.detail) || {};
		if (detail.form) {
			processForm(detail.form);
		}
	});

	document.querySelectorAll('.dpma-ack-form').forEach(function (form) {
		processForm(form);
	});
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', initReadtimeCapture);
} else {
	initReadtimeCapture();
}
