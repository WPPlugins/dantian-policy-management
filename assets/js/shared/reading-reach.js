/**
 * Reading Reach Tracker (G7).
 *
 * Replaces pixel-scroll-percent with a content-block-reach metric measured
 * via IntersectionObserver. A "block" is any `<p>`, `<h1>`-`<h6>`, `<li>`,
 * `<blockquote>`, `<figure>`, `<table>`, `<pre>` inside the document content
 * container, counted once: where blocks nest (`li > p`, `blockquote > p`,
 * `figure > table`) only the innermost one is a block, so a wrapper never
 * double-counts its contents and a long wrapper cannot be credited by showing
 * its first line. A block is considered "seen" once it has been at least
 * partially in the viewport for `MIN_VISIBLE_MS` consecutive milliseconds.
 *
 * Unseen blocks that have no layout box right now (inside a closed
 * `<details>`, a hidden tab panel, `display:none`) can never intersect, so
 * they are left out of the percentage's denominator until they render. They
 * keep their position in the block index space whether or not a panel happens
 * to be open.
 *
 * Why this metric: pixel scroll is gameable — pressing End yields 100%
 * without reading anything. Block-reach defends against this because
 * jumping to the bottom only intersects the header + last paragraph(s);
 * the middle of the document remains "unseen" until those blocks are
 * actually paused on.
 *
 * Cost: finding the unreachable blocks reads layout (`getClientRects()` on each
 * unseen block), and a caller may poll `getReachPct()` every second. The result
 * is therefore cached and re-measured only after something that can change
 * which blocks have a box (a `<details>` toggle, a resize of the container or
 * window, a `hidden` / `open` / `class` / `style` attribute change). Where the
 * browser cannot observe layout the cache is never trusted and every read
 * measures, as it always did.
 *
 * Architecture:
 *  - Module-level singleton state. `initReadingReachTracker()` is
 *    idempotent — calling twice (e.g. once from readtime-capture.js, once
 *    from reading-progress.js) initialises only once.
 *  - It measures the current page view only: every block starts unseen.
 *  - Subscribers receive `dpma:reading-reach` events on `document`
 *    with `detail = { pct }`.
 *  - `getReachPct()` returns the latest computed reach percent (0-100).
 *  - `isReadingReachActive()` lets callers know whether the tracker has
 *    been initialised on this page (so they can choose to fall back to
 *    pixel scroll if not).
 *  - `getSeenIndices()`, `getBlockIndex()` and `getTotalBlocks()` describe
 *    WHICH blocks have been seen, for a reader-facing view of where the
 *    reader has been: the table of contents marks a section read once every
 *    block in it is seen. The set is handed out as a copy, and none of the
 *    three reads layout.
 *
 * @module dpma-reading-reach
 * @package
 */

const state = {
	initialised: false,
	container: null,
	observer: null,
	// element → { seen: bool, timer: number|null, index: number }
	blocks: new Map(),
	// Set of seen block indices (Set<number>). Authoritative source for
	// reach %.
	seenIndices: new Set(),
	totalCount: 0,
	dispatchPending: false,
	// What the last dispatch reported ({ seen, total, pct }), so an unchanged
	// reach is not announced again.
	lastEmit: null,
	// Trailing-debounce timer for the notification that follows a layout change.
	layoutTimer: null,
	// Layout cache. `unreachableCount` is the number of unseen blocks that had
	// no layout box at the last measurement; `layoutDirty` says a layout change
	// may have happened since. `layoutTracked` is false when the browser has no
	// way to tell us (then every read measures).
	unreachableCount: 0,
	layoutDirty: true,
	layoutTracked: false,
};

const CONTAINER_SELECTOR = '.dpma-document-body';
const DEFAULT_BLOCK_SELECTOR =
	'p, h1, h2, h3, h4, h5, h6, li, blockquote, figure, table, pre';
// How long a block must stay in the viewport before it counts as seen.
const MIN_VISIBLE_MS = 500;
const EVENT_NAME = 'dpma:reading-reach';
// Quiet period after the last layout change before the reach is re-announced:
// one layout sweep per burst, never one per mutation.
const LAYOUT_NOTIFY_MS = 200;

/**
 * Reach percent of the blocks a reader can actually reach right now.
 *
 * The denominator is the total block count minus the unseen blocks that have
 * no layout box (closed `<details>`, hidden panels). Those cannot intersect the
 * viewport, so counting them would leave the reach percent (the progress bar,
 * the TOC and read-time capture) short of 100 with no hint why. Seen blocks
 * always stay counted.
 *
 * @return {number} Percent 0-100.
 */
function computeReachPct() {
	if (state.totalCount === 0) {
		return 0;
	}
	const required = state.totalCount - countUnreachable();
	if (required <= 0) {
		return 0;
	}
	return Math.min(100, Math.round((state.seenIndices.size / required) * 100));
}

/**
 * Number of unseen blocks that have no layout box right now.
 *
 * Measures (one `getClientRects()` per unseen block) only when a layout change
 * may have happened since the last measurement, or when layout changes cannot be
 * observed at all; otherwise returns the cached count. A block that becomes seen
 * leaves the count in `markSeenRecord()`, so seeing blocks never forces a
 * measurement.
 *
 * @return {number} Unseen blocks without a layout box.
 */
function countUnreachable() {
	if (!state.layoutDirty && state.layoutTracked) {
		return state.unreachableCount;
	}
	let unreachable = 0;
	state.blocks.forEach(function (record, element) {
		record.unreachable =
			!record.seen && element.getClientRects().length === 0;
		if (record.unreachable) {
			unreachable++;
		}
	});
	state.unreachableCount = unreachable;
	state.layoutDirty = false;
	return unreachable;
}

/**
 * Note that which blocks have a layout box may have changed. Cheap: the next
 * reach computation measures, nothing is read here. Subscribers are told after
 * a quiet period (trailing debounce), because a panel that opens without a
 * `toggle` event would otherwise leave the reach shown stale until a block is
 * next seen. The notification only dispatches when the reach actually changed.
 */
function invalidateLayout() {
	state.layoutDirty = true;
	if (state.layoutTimer !== null) {
		window.clearTimeout(state.layoutTimer);
	}
	state.layoutTimer = window.setTimeout(function () {
		state.layoutTimer = null;
		emitUpdate();
	}, LAYOUT_NOTIFY_MS);
}

/**
 * Record a block as seen and keep the caches that depend on it consistent.
 *
 * @param {Object} record - The block's entry in `state.blocks`.
 */
function markSeenRecord(record) {
	record.seen = true;
	record.timer = null;
	if (record.unreachable) {
		// Seen blocks are always counted; it no longer belongs to the unreachable set.
		record.unreachable = false;
		state.unreachableCount--;
	}
	state.seenIndices.add(record.index);
}

/**
 * Start watching for layout changes that the `toggle` listener cannot see.
 * Each source only marks the cache dirty; it never reads layout itself.
 *
 * @param {Element} container - The document content container.
 */
function observeLayout(container) {
	if (typeof window.ResizeObserver !== 'function') {
		return;
	}
	// The container resizes when a panel opens, an image loads or a media query
	// hides a section (the observer also reports once on observe()).
	new window.ResizeObserver(invalidateLayout).observe(container);
	window.addEventListener('resize', invalidateLayout);
	// A panel revealed by script usually flips one of these, and may do so
	// without changing the container's size (an overlaid or absolutely
	// positioned panel).
	if (typeof window.MutationObserver === 'function') {
		new window.MutationObserver(invalidateLayout).observe(container, {
			attributes: true,
			attributeFilter: ['hidden', 'open', 'class', 'style', 'aria-hidden'],
			subtree: true,
		});
	}
	state.layoutTracked = true;
}

/**
 * Compute and cache the latest reach percent, then dispatch a custom event
 * so subscribers (the progress bar, the TOC, read-time capture) can update. Coalesced via rAF to avoid event spam during rapid intersection
 * changes, and dispatched only when the seen count, the total or the percent
 * differs from the last dispatch (the first emit always fires). A block that
 * moves no whole percent still notifies: the TOC and read-time capture read the
 * seen set when they hear, not the event.
 */
function emitUpdate() {
	if (state.dispatchPending) {
		return;
	}
	state.dispatchPending = true;

	window.requestAnimationFrame(function () {
		state.dispatchPending = false;

		const seen = state.seenIndices.size;
		const total = state.totalCount;
		const detail = { pct: computeReachPct() };
		const last = state.lastEmit;
		if (
			last &&
			last.seen === seen &&
			last.total === total &&
			last.pct === detail.pct
		) {
			return;
		}
		state.lastEmit = { seen, total, pct: detail.pct };
		document.dispatchEvent(new CustomEvent(EVENT_NAME, { detail }));
	});
}

/**
 * Mark a block as seen once it has been in viewport long enough.
 *
 * @param {Element} block - The content block element.
 */
function markBlockSeen(block) {
	const record = state.blocks.get(block);
	if (!record || record.seen) {
		return;
	}
	markSeenRecord(record);

	// Once seen, stop observing (no value in further callbacks).
	if (state.observer) {
		state.observer.unobserve(block);
	}

	emitUpdate();
}

/**
 * IntersectionObserver callback. For each entry, start or cancel a "seen"
 * timer based on whether the block is currently intersecting.
 *
 * @param {IntersectionObserverEntry[]} entries
 */
function handleIntersections(entries) {
	entries.forEach(function (entry) {
		const block = entry.target;
		const record = state.blocks.get(block);
		if (!record || record.seen) {
			return;
		}

		if (entry.isIntersecting) {
			if (record.timer === null) {
				record.timer = window.setTimeout(function () {
					markBlockSeen(block);
				}, MIN_VISIBLE_MS);
			}
		} else if (record.timer !== null) {
			window.clearTimeout(record.timer);
			record.timer = null;
		}
	});
}

/**
 * Initialise the reading-reach tracker. Idempotent — a second call is a
 * no-op. Returns whether tracking was successfully started (false if the
 * environment lacks IntersectionObserver, the container can't be found,
 * or there are no content blocks to observe).
 *
 * @return {boolean} True when the tracker is now active (or was already).
 */
export function initReadingReachTracker() {
	if (state.initialised) {
		return true;
	}

	if (typeof window === 'undefined' || !('IntersectionObserver' in window)) {
		return false;
	}

	const container = document.querySelector(CONTAINER_SELECTOR);
	if (!container) {
		return false;
	}

	// Innermost blocks only: a block that contains another block is skipped,
	// so nested matches (`li > p`, `blockquote > p`, `figure > table`) are
	// counted once and the percentage is not inflated by wrappers.
	const blocks = Array.from(container.querySelectorAll(DEFAULT_BLOCK_SELECTOR)).filter(
		function (block) {
			return ! block.querySelector(DEFAULT_BLOCK_SELECTOR);
		}
	);
	if (blocks.length === 0) {
		return false;
	}

	state.initialised = true;
	state.container = container;
	state.totalCount = blocks.length;

	state.observer = new IntersectionObserver(handleIntersections, {
		root: null,
		rootMargin: '0px',
		threshold: 0,
	});

	blocks.forEach(function (block, index) {
		state.blocks.set(block, { seen: false, timer: null, index });
		state.observer.observe(block);
	});

	// A `<details>` opening (or closing) changes which blocks are reachable,
	// and `toggle` does not bubble, hence the capturing listener.
	container.addEventListener(
		'toggle',
		function () {
			invalidateLayout();
			emitUpdate();
		},
		true
	);
	observeLayout(container);

	// Emit an initial update so subscribers know the total count even
	// before any block has been seen.
	emitUpdate();

	return true;
}

/**
 * Get the latest reach percent (0-100). Returns 0 if the tracker is not
 * initialised on this page.
 *
 * @return {number} Reach percent in the range 0-100.
 */
export function getReachPct() {
	if (!state.initialised) {
		return 0;
	}
	return computeReachPct();
}

/**
 * Whether the tracker has been initialised on this page.
 *
 * @return {boolean} True if `initReadingReachTracker()` previously succeeded.
 */
export function isReadingReachActive() {
	return state.initialised;
}

/**
 * Indices of the blocks seen so far on this page, in the order they were seen.
 * Indices follow document order (0 is the first block); see `getBlockIndex()`.
 *
 * Returns a copy: changing it does not change the reach.
 *
 * @return {number[]} Seen block indices; empty if the tracker is not initialised.
 */
export function getSeenIndices() {
	return Array.from( state.seenIndices );
}

/**
 * Number of blocks the tracker counts on this page (seen or not). Block indices
 * run from 0 to this number minus one.
 *
 * @return {number} Block count; 0 if the tracker is not initialised.
 */
export function getTotalBlocks() {
	return state.totalCount;
}

/**
 * Index of the block an element starts at: the element's own index when it is
 * a block, otherwise the index of the first block inside or after it in
 * document order (a heading that wraps a paragraph starts at that paragraph).
 *
 * A block element is found by lookup; any other element is compared with the
 * blocks in document order (a DOM position test, which reads no layout).
 *
 * @param {Element} element - An element inside the document content container.
 * @return {number} Block index; `getTotalBlocks()` when no block follows it, -1
 *                  if the tracker is not initialised.
 */
export function getBlockIndex( element ) {
	if ( ! state.initialised ) {
		return -1;
	}
	const record = state.blocks.get( element );
	if ( record ) {
		return record.index;
	}
	// A collapsed range just before the element: a block inside or after the
	// element compares as after it (1); a block before it compares as -1.
	const range = document.createRange();
	range.setStartBefore( element );
	range.collapse( true );
	for ( const [ block, entry ] of state.blocks ) {
		if ( range.comparePoint( block, 0 ) > 0 ) {
			return entry.index;
		}
	}
	return state.totalCount;
}

/**
 * Subscribe to reach updates. Returns an unsubscribe function.
 *
 * @param {(detail: {pct:number}) => void} callback
 * @return {() => void} Call to remove this listener.
 */
export function subscribeToReadingReach(callback) {
	function listener(event) {
		callback(event.detail);
	}
	document.addEventListener(EVENT_NAME, listener);
	return function unsubscribe() {
		document.removeEventListener(EVENT_NAME, listener);
	};
}
