/**
 * Reading Progress Indicator.
 *
 * Creates and updates a reading progress bar at the top of the document.
 *
 * Two data sources:
 *  - Default (telemetry off): pixel scroll position through `.dpma-document-body`.
 *  - Telemetry on (G7): block-reach % from the shared reading-reach tracker,
 *    which counts content blocks the user has actually paused on. The bar then
 *    shows the same reach % that read-time capture stores on the acknowledgement
 *    record — pressing End yields a low reach %, not a misleading 100%.
 *
 * @module @dpma/document-reading-progress
 * @package
 */

/**
 * DOM element references.
 */
const elements = {
	progressBar: null,
	progressContainer: null,
	documentBody: null,
};

/**
 * Update progress bar width based on scroll position.
 */
function updateProgress() {
	if (!elements.progressBar || !elements.documentBody) {
		return;
	}

	const documentBody = elements.documentBody;
	const documentRect = documentBody.getBoundingClientRect();
	const documentTop = documentRect.top + window.scrollY;
	const documentHeight = documentBody.offsetHeight;
	const windowHeight = window.innerHeight;
	const scrollTop = window.scrollY;

	const scrollStart = documentTop - windowHeight * 0.5;
	const scrollEnd = documentTop + documentHeight - windowHeight * 0.5;
	const scrollRange = scrollEnd - scrollStart;

	let progress = 0;
	if (scrollRange > 0) {
		progress = ((scrollTop - scrollStart) / scrollRange) * 100;
		progress = Math.max(0, Math.min(100, progress));
	}

	// Drive the bar through a custom property consumed by a compositor-only
	// scaleX() in document.css, not width — this runs on every scroll frame, so
	// animating width would force a layout pass per frame and hurt INP. The bar
	// spans 100% and scales from the start edge.
	elements.progressBar.style.setProperty('--dpma-progress', String(progress / 100));

}

/**
 * Update progress bar from a reach percent (block-reach mode).
 *
 * @param {number} pct - Reach percent (0-100).
 */
function updateProgressFromReach(pct) {
	if (!elements.progressBar) {
		return;
	}
	const clamped = Math.max(0, Math.min(100, pct));
	elements.progressBar.style.setProperty('--dpma-progress', String(clamped / 100));
}

/**
 * Detect whether the page has an acknowledgement form with read-time
 * telemetry active. When true, the progress bar should consume the
 * block-reach metric instead of pixel scroll so it shows the same reach %
 * that is stored on the acknowledgement record.
 *
 * @return {boolean} True when at least one ack form on the page has
 *   `data-readtime-active="1"`.
 */
function isTelemetryActiveOnPage() {
	const ackForm = document.querySelector(
		'.dpma-ack-form[data-readtime-active="1"]'
	);
	return ackForm !== null;
}

/**
 * Initialize the reading progress indicator.
 */
export function initReadingProgress() {
	elements.documentBody = document.querySelector('.dpma-document-body');

	if (!elements.documentBody) {
		return;
	}

	// Create progress bar element
	/* Decorative, and marked so. This was role="progressbar" with an
	   aria-valuenow rewritten on every rAF-throttled scroll frame — and ARIA
	   progressbar value changes ARE surfaced by several screen-reader/browser
	   pairs, so a scroll ornament became a continuous stream of announcements
	   while the user read. The role was applied by shape ("it looks like a
	   progress bar") rather than by purpose: progressbar is for task progress
	   the user is waiting on, not scroll position, which a screen-reader user
	   already has from their own reading position (audit 2026-08-12, JS-A-11). */
	const progressContainer = document.createElement('div');
	progressContainer.className = 'dpma-reading-progress';
	progressContainer.setAttribute('aria-hidden', 'true');

	const progressBar = document.createElement('div');
	progressBar.className = 'dpma-reading-progress-bar';

	progressContainer.appendChild(progressBar);

	const documentWrapper = document.querySelector('.dpma-document');
	if (!documentWrapper) {
		// Nowhere to mount the bar: attach no listeners and start no tracker
		// for a bar that does not exist.
		return;
	}
	documentWrapper.insertBefore(progressContainer, documentWrapper.firstChild);
	elements.progressBar = progressBar;
	elements.progressContainer = progressContainer;

	// Mode selection: when an ack form on the page declares telemetry
	// active, drive the bar from the shared block-reach tracker. The bar
	// then shows the same reach % stored on the record (and pressing End
	// won't misleadingly fill it). Otherwise fall back to pixel scroll —
	// the original behaviour.
	//
	// Telemetry defaults off, so the tracker is fetched with import() only
	// on a page that uses it (read-time capture preloads it there as its own
	// dependency) instead of shipping to every document view.
	if (isTelemetryActiveOnPage()) {
		import('dpma-reading-reach').then(function (tracker) {
			if (tracker.initReadingReachTracker()) {
				tracker.subscribeToReadingReach(function (detail) {
					updateProgressFromReach(detail.pct);
				});
				// Seed from the tracker's current reach, not 0: another consumer may
				// have started it first, and its initial emit precedes this subscribe.
				updateProgressFromReach(tracker.getReachPct());
				return;
			}
			// If the tracker can't initialise (no IntersectionObserver, or
			// no content blocks) fall back to the pixel-scroll path so
			// the bar still shows something.
			startPixelScroll();
		}, startPixelScroll);
		return;
	}

	startPixelScroll();
}

/**
 * Drive the bar from the pixel scroll position (the default mode, and the
 * fallback when the block-reach tracker is unavailable).
 *
 * The bar depends on body geometry and viewport height, so every source of
 * change feeds one rAF-throttled update: scroll, a viewport resize or
 * rotation, and the body itself growing or shrinking (lazy media, font swaps)
 * which fires neither of the others.
 */
function startPixelScroll() {
	let ticking = false;
	const schedule = function () {
		if (!ticking) {
			window.requestAnimationFrame(function () {
				updateProgress();
				ticking = false;
			});
			ticking = true;
		}
	};
	window.addEventListener('scroll', schedule, { passive: true });
	window.addEventListener('resize', schedule, { passive: true });
	// The first read comes from the observer: its initial callback fires after
	// layout, and schedule() then reads in the next frame, so inserting the bar
	// does not force a layout inside this task. (A requestAnimationFrame callback
	// runs before its frame's layout, so scheduling alone would force it there.)
	// A browser without ResizeObserver has no such signal, so it schedules the
	// read itself. Until it lands the bar shows its CSS default of 0 (it is
	// aria-hidden), for a frame or two on a reload at a scrolled position.
	if (typeof window.ResizeObserver === 'function') {
		new window.ResizeObserver(schedule).observe(elements.documentBody);
	} else {
		schedule();
	}
}
