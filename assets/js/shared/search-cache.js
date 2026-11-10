/**
 * IndexedDB-backed search cache.
 *
 * Replaces the per-tab sessionStorage cache with a persistent, cross-tab
 * IndexedDB store for logged-out visitors. A logged-in user's results (which may
 * include role-gated documents) are held in memory only — see persistsToDisk().
 * Falls back to an in-memory Map when IndexedDB is unavailable.
 *
 * @module dpma-search-cache
 * @package
 */

import { getConfig } from 'dpma-config';

const DB_NAME = 'dpma_search_cache';
const DB_VERSION = 1;
const STORE_NAME = 'searches';
const MAX_AGE = 5 * 60 * 1000; // 5-minute TTL
const MAX_ENTRIES = 200;

/**
 * The namespace used while the server has not said who is browsing.
 *
 * Distinct from `'guest'` on purpose: `'guest'` is the one namespace that may
 * be written to disk (see persistsToDisk()), so it must only ever be bound
 * because the server positively said so. An absent or blank key (a filtered or
 * missing island) is "unknown", which stays in memory and fails closed. Not a
 * value the server emits (it sends `'guest'` or a hex hash).
 *
 * @type {string}
 */
const UNKNOWN_USER = '__unknown__';

let dbPromise = null;
const memoryFallback = new Map();
let useMemory = false;

/**
 * Current user namespace prefix. Mixed into every cache key so two users
 * sharing a browser cannot observe each other's role-gated results.
 *
 * JS1 remediation (2026-05-18). Without this binding, the IDB store
 * keyed entries on `q_<query>` alone — user A's search results persist
 * for 5 minutes after they log out and surface to user B on first
 * query of the same term.
 *
 * Default is UNKNOWN_USER, which never persists to disk. The key is bound from
 * the frontend config island (`userKey`: the literal 'guest' for a logged-out
 * visitor, else a salted hash of the user's id, roles and plugin
 * capabilities) when the module evaluates, and again through `setUserKey()`,
 * which also runs the cross-user purge.
 *
 * @type {string}
 */
let userKey = UNKNOWN_USER;

/* Bound SYNCHRONOUSLY at module evaluation, before any getCache/setCache can
   run. The binding used to arrive only via a fire-and-forget dynamic import in
   frontend/index.js, whose comment argued the worst case was a cache miss —
   true for READS, but a setCache() resolving inside that window wrote the
   authorised results under the shared 'guest' namespace, where the next
   visitor's guest-bucket read could return them. Reading the island here costs
   one synchronous DOM lookup and removes the window entirely (audit
   2026-08-12, JS-C-07). setUserKey() still runs from index.js — it owns the
   cross-user PURGE, which is genuinely async. */
( function bindUserKeyFromIsland() {
	const config = getConfig( 'dpma-frontend-config' );
	if ( config && 'string' === typeof config.userKey && '' !== config.userKey ) {
		userKey = config.userKey;
	}
} )();

/**
 * Whether results for the CURRENT user may be written to IndexedDB.
 *
 * Only the logged-out `guest` bucket persists to disk. A logged-in user's
 * results can include role-gated documents (titles and excerpts of restricted
 * policies) and are keyed by the raw search terms; written to IndexedDB they
 * outlive the session on a shared device, and survive a permission change for
 * the rest of their TTL. The server's search response carries no per-result
 * "restricted" marker, so the client cannot tell restricted results from public
 * ones — it therefore treats every authenticated result set as potentially
 * restricted and keeps it in memory only (this tab, this page load). Guest
 * results are public by construction (JS26-F7-10).
 *
 * @return {boolean} True when the current user's results may be persisted.
 */
function persistsToDisk() {
	return 'guest' === userKey;
}

/**
 * Open (or create) the IndexedDB database.
 *
 * @return {Promise<IDBDatabase>} Promise resolving to the opened IndexedDB instance.
 */
function openDB() {
	if (dbPromise) {
		return dbPromise;
	}

	dbPromise = new Promise((resolve, reject) => {
		if (typeof indexedDB === 'undefined') {
			reject(new Error('IndexedDB not available'));
			return;
		}

		const request = indexedDB.open(DB_NAME, DB_VERSION);

		request.onupgradeneeded = (event) => {
			const db = event.target.result;
			if (!db.objectStoreNames.contains(STORE_NAME)) {
				const store = db.createObjectStore(STORE_NAME, {
					keyPath: 'key',
				});
				store.createIndex('timestamp', 'timestamp', { unique: false });
			}
		};

		request.onsuccess = (event) => {
			resolve(event.target.result);
		};

		request.onerror = () => {
			reject(request.error);
		};
	});

	dbPromise.catch(() => {
		useMemory = true;
		dbPromise = null;
	});

	return dbPromise;
}

/**
 * Whether the IndexedDB database may already exist in this browser.
 *
 * `openDB()` CREATES the database when it is absent, so the purge and the
 * load-time sweep, which exist only to remove rows already on disk, would
 * otherwise create an empty database in every browser that merely loaded a plugin
 * page. `indexedDB.databases()` lists existing databases without opening or
 * creating one. Where it is missing or rejects, the answer is "may exist", so
 * the purge still runs: the shared-device guarantee outranks the saved work. A
 * database this page already opened exists by definition. Anything that WRITES
 * (setCache) still opens the database as before; only the maintenance is gated.
 *
 * @return {Promise<boolean>} False only when IndexedDB is unavailable or
 *                            positively reports no `DB_NAME` database.
 */
function databaseMayExist() {
	if (typeof indexedDB === 'undefined') {
		return Promise.resolve(false);
	}
	if (dbPromise || typeof indexedDB.databases !== 'function') {
		return Promise.resolve(true);
	}
	return indexedDB.databases().then(
		(list) =>
			!Array.isArray(list) ||
			list.some((info) => info && info.name === DB_NAME),
		() => true
	);
}

/**
 * Generate a cache key from a search query string.
 *
 * @param {string} query  - Search query.
 * @param {string} suffix - Optional suffix to differentiate cache partitions.
 * @return {string} Cache key.
 */
function cacheKey(query, suffix) {
	// The user namespace is the FIRST segment so we can range-scan it
	// later if we ever want to delete every entry for a specific user
	// (e.g. on explicit logout signal). The query + suffix follow.
	return (
		'u_' +
		userKey +
		':q_' +
		query.toLowerCase().trim() +
		(suffix ? '_' + suffix : '')
	);
}

/**
 * Set the current user namespace and purge every cached entry that is not in it.
 *
 * Called once from the frontend entry (frontend/index.js) with the
 * server-localised user key. A non-string or empty key is not treated as the
 * logged-out visitor: it binds UNKNOWN_USER, which stays in memory only and
 * purges every other namespace from disk.
 *
 * Nothing is remembered between page loads to decide whether to purge. The
 * previous version persisted the last user key bound on the device (for every
 * user, with no timestamp) so it could tell when the user changed; that record
 * was a long-lived identifier the 5-minute cache disclosure did not mention,
 * and it is no longer needed: only the `guest` namespace is ever written to
 * disk (persistsToDisk()), so on every bind the entries to remove are simply
 * the ones outside the current namespace, which a cursor over the store's keys
 * finds without reading any cached payload. The store holds at most
 * MAX_ENTRIES rows, so the walk is cheap. The same walk deletes the old marker
 * record and any entry an earlier version wrote for a signed-in user.
 *
 * Safe to call multiple times; idempotent.
 *
 * @param {string} key - User namespace identifier (e.g. the server's salted hash prefix).
 *                     Treated as opaque; only its equality matters.
 * @return {Promise<void>} Resolves when the cross-user purge completes.
 */
export async function setUserKey(key) {
	const next = typeof key === 'string' && key !== '' ? key : UNKNOWN_USER;
	const previous = userKey;
	userKey = next;

	// Wipe in-memory entries that belong to other users.
	if (next !== previous) {
		for (const k of Array.from(memoryFallback.keys())) {
			if (!k.startsWith('u_' + userKey + ':')) {
				memoryFallback.delete(k);
			}
		}
	}

	if (useMemory || typeof indexedDB === 'undefined') {
		return;
	}

	// Fixed before the first await: a later bind must not change what this purge keeps.
	const prefix = 'u_' + next + ':';
	try {
		// No database yet means nothing on disk to purge; do not create one for it.
		if (!(await databaseMayExist())) {
			return;
		}
		const db = await openDB();
		const tx = db.transaction(STORE_NAME, 'readwrite');
		const store = tx.objectStore(STORE_NAME);
		const cursorReq = store.openKeyCursor();
		await new Promise((resolve) => {
			cursorReq.onsuccess = (event) => {
				const cursor = event.target.result;
				if (!cursor) {
					resolve();
					return;
				}
				if (!String(cursor.primaryKey).startsWith(prefix)) {
					store.delete(cursor.primaryKey);
				}
				cursor.continue();
			};
			cursorReq.onerror = () => resolve();
		});
	} catch {
		// Purge is best-effort; the per-key user namespace already
		// prevents cross-user reads even if the eviction sweep fails.
	}
}

/**
 * Evict expired entries and trim to MAX_ENTRIES, oldest first (LRU).
 *
 * Walks the `timestamp` index with a KEY cursor in the default `next`
 * (oldest-to-newest) direction. A key cursor yields only the index key (the
 * timestamp itself) and the primary key, so no cached payload is ever read or
 * structured-cloned just to learn how old it is. Entries are deleted by
 * primary key through the store.
 *
 * Because the walk is oldest-first, everything past the TTL cutoff sits at the
 * front, and the size-trim must also remove the OLDEST entries once the store
 * exceeds MAX_ENTRIES (the surplus count is computed up front via idx.count(),
 * then the first `surplus` positions visited — the oldest — are deleted).
 * Once an entry is both inside the TTL (`key >= cutoff`) and past the surplus
 * (`position >= surplus`), every later entry is newer still and stays, so the
 * walk stops there instead of visiting the whole store on every write.
 * FF-05: an earlier version deleted everything past position MAX_ENTRIES
 * in this same ascending walk, which deletes the NEWEST entries first and
 * inverts LRU.
 *
 * Runs opportunistically — failures are silently ignored.
 *
 * @param {IDBDatabase} db
 */
function evict(db) {
	try {
		const tx = db.transaction(STORE_NAME, 'readwrite');
		const store = tx.objectStore(STORE_NAME);
		const idx = store.index('timestamp');
		const cutoff = Date.now() - MAX_AGE;

		const countReq = idx.count();

		countReq.onsuccess = () => {
			const surplus = Math.max(0, countReq.result - MAX_ENTRIES);
			const cursorReq = idx.openKeyCursor();
			let position = 0;

			cursorReq.onsuccess = (event) => {
				const cursor = event.target.result;
				if (!cursor) {
					return;
				}
				const isExpired = cursor.key < cutoff;
				const isOldestSurplus = position < surplus;
				if (!isExpired && !isOldestSurplus) {
					// Oldest-first: every remaining entry is newer and in range.
					return;
				}
				store.delete(cursor.primaryKey);
				position++;
				cursor.continue();
			};
		};
	} catch {
		// Non-critical maintenance — ignore.
	}
}

/**
 * Delete one cached row. Best effort: a failure leaves the row for the next
 * visit's purge and the load-time sweep.
 *
 * @param {IDBDatabase} db  - Open database.
 * @param {string}      key - Primary key of the row.
 */
function deleteEntry(db, key) {
	try {
		db.transaction(STORE_NAME, 'readwrite').objectStore(STORE_NAME).delete(key);
	} catch {
		// Non-critical maintenance — ignore.
	}
}

/**
 * Retrieve cached search results.
 *
 * @param {string} query  - Search query.
 * @param {string} suffix - Optional cache partition suffix.
 * @return {Promise<Object|null>} Cached result data, or null if miss/expired.
 */
export async function getCache(query, suffix) {
	const key = cacheKey(query, suffix);

	if (useMemory || !persistsToDisk()) {
		const entry = memoryFallback.get(key);
		if (!entry || Date.now() - entry.timestamp > MAX_AGE) {
			memoryFallback.delete(key);
			return null;
		}
		return entry.results;
	}

	try {
		const db = await openDB();
		return new Promise((resolve) => {
			const tx = db.transaction(STORE_NAME, 'readonly');
			const store = tx.objectStore(STORE_NAME);
			const req = store.get(key);

			req.onsuccess = () => {
				const entry = req.result;
				if (!entry) {
					resolve(null);
				} else if (Date.now() - entry.timestamp > MAX_AGE) {
					// Delete the row when it is found expired, so the 5-minute
					// limit is enforced on storage and not only on read. The read
					// transaction cannot delete, so a second one does.
					deleteEntry(db, key);
					resolve(null);
				} else {
					resolve(entry.results);
				}
			};

			req.onerror = () => {
				resolve(null);
			};
		});
	} catch {
		return null;
	}
}

/**
 * Store search results in the cache.
 *
 * @param {string} query   - Search query.
 * @param {Object} results - Search result data to cache.
 * @param {string} suffix  - Optional cache partition suffix.
 * @return {Promise<void>}
 */
export async function setCache(query, results, suffix) {
	const key = cacheKey(query, suffix);
	const entry = { key, results, timestamp: Date.now() };

	if (useMemory || !persistsToDisk()) {
		memoryFallback.set(key, entry);
		if (memoryFallback.size > MAX_ENTRIES) {
			const oldest = memoryFallback.keys().next().value;
			memoryFallback.delete(oldest);
		}
		return;
	}

	try {
		const db = await openDB();
		const tx = db.transaction(STORE_NAME, 'readwrite');
		tx.objectStore(STORE_NAME).put(entry);

		// Opportunistic eviction.
		evict(db);
	} catch {
		// Fall back to memory for this entry.
		memoryFallback.set(key, entry);
	}
}

/* Sweep expired entries as soon as the module loads. Eviction otherwise ran
   only inside setCache(), so on a shared device a user who searched once and
   logged out left their search terms and any role-gated result titles on disk
   until somebody next ran a search there (audit 2026-10-06, JS26-F7-10). The
   sweep is best effort, deferred off the critical path, and never creates a
   dependency for the page: a failure leaves the cache dormant, as before. */
( function sweepExpiredOnLoad() {
	if ( 'undefined' === typeof indexedDB || 'undefined' === typeof window ) {
		return;
	}

	function sweep() {
		// Only a database that already exists has anything to sweep; opening one
		// that does not would create it on every search page for every visitor.
		databaseMayExist()
			.then( ( mayExist ) => mayExist && openDB().then( evict ) )
			.catch( () => {
				// IndexedDB unavailable: nothing persisted, nothing to sweep.
			} );
	}

	if ( 'function' === typeof window.requestIdleCallback ) {
		window.requestIdleCallback( sweep, { timeout: 5000 } );
	} else {
		window.setTimeout( sweep, 2000 );
	}
} )();
