/**
 * Portal category ordering — admin table re-sort after a save + AJAX save.
 *
 * F2-10 — extracted from a ~100-line PHP string that was injected with
 * wp_add_inline_script(). The API was the right one (not a raw <script>
 * literal), but the consequences were real: ESLint never saw this code, so
 * the project's JS standards were unenforced on the single largest body of
 * JS in the plugin; build-modules could not see it; and it used
 * esc_js()-interpolated translations instead of the config-object pattern
 * every other DPMA script uses.
 *
 * Config arrives in the `#dpma-portal-order-config` JSON data island
 * (ajaxUrl, i18n) printed by enqueue_portal_order_admin_script(); the per-row
 * nonce is on each input's data-nonce. A missing island
 * key leaves the text blank rather than shipping untranslated copy.
 *
 * A Script Module (F-S4-10): saves go through the shared fetchResult(), which
 * carries the deadline, the caller's supersede signal, keepalive and the body
 * nonce check, instead of the local fetch twin this file carried as a classic
 * script.
 *
 * @module admin/portal-order
 */
import { getConfig } from 'dpma-config';
import { fetchResult } from 'dpma-fetch-helpers';

(function() {
	const cfg     = getConfig('dpma-portal-order-config');
	const ajaxUrl = cfg.ajaxUrl || '';
	const i18n    = cfg.i18n || {};

	// Recursively build groups at a given level from a flat row array.
	// Returns sorted groups where each group's children are also recursively sorted.
	function buildSortedGroups(rows, level) {
		const groups = [];
		let cur = null;
		const levelClass = 'level-' + level;

		rows.forEach(function(row) {
			if (row.classList.contains(levelClass)) {
				const input  = row.querySelector('.dpma-portal-order-input');
				const title  = row.querySelector('.row-title');
				cur = {
					root:  row,
					kids:  [],
					order: input ? (parseInt(input.value, 10) || 0) : 9999,
					name:  title ? title.textContent.trim().toLowerCase() : ''
				};
				groups.push(cur);
			} else if (cur) {
				cur.kids.push(row);
			}
		});

		// Sort this level by portal order then name.
		groups.sort( function ( a, b ) {
			if ( a.order !== b.order ) {
				return a.order - b.order;
			}
			// localeCompare rather than a nested ternary: same ordering, and it
			// sorts accented category names correctly, which < and > do not.
			return a.name.localeCompare( b.name );
		} );

		// Recursively sort children within each group.
		groups.forEach(function(g) {
			if (g.kids.length > 0) {
				const childGroups = buildSortedGroups(g.kids, level + 1);
				const flat = [];
				childGroups.forEach(function(cg) {
					flat.push(cg.root);
					cg.kids.forEach(function(r) { flat.push(r); });
				});
				g.kids = flat;
			}
		});

		return groups;
	}

	// A column sort the admin asked the server for (?orderby=name, count, or
	// the sortable Portal order column) is the order the table must keep: core
	// then renders a flat, server-sorted list, and re-sorting it here into the
	// portal hierarchy would silently undo the header the admin just clicked
	// (F-S4-05). Only the default view is re-sorted, and only after a save.
	const serverSorted = new URLSearchParams(window.location.search).has('orderby');

	// Sort ALL categories recursively: roots sorted among themselves, then
	// children sorted within each parent independently at every depth.
	function sortTableByOrder() {
		if (serverSorted) {return;}
		const tbody = document.querySelector('#the-list');
		if (!tbody) {return;}
		const rows = Array.from(tbody.querySelectorAll('tr'));
		if (rows.length === 0) {return;}

		// Re-appending a node that contains the focused element blurs it, so a
		// keyboard or spinner edit would lose its place the moment the save
		// returned (audit 2026-10-06, JS26-F3-14). Remember it and put it back.
		const active = tbody.ownerDocument.activeElement;
		const target = [];
		buildSortedGroups(rows, 0).forEach(function(g) {
			target.push(g.root);
			g.kids.forEach(function(r) { target.push(r); });
		});

		// Move nothing that is already in place. A list that is in order (the
		// usual case on load, and after a save that did not change the order)
		// costs one comparison and no DOM write; otherwise only the rows from
		// the first mismatch onward are re-appended. A different row count
		// (rows the groups did not capture) keeps the full re-append.
		const current = tbody.children;
		let from = 0;
		if (current.length === target.length) {
			while (from < target.length && current[from] === target[from]) {
				from++;
			}
			if (from === target.length) {return;}
		}

		for (let i = from; i < target.length; i++) {
			tbody.appendChild(target[i]);
		}

		if (
			active &&
			active !== tbody.ownerDocument.body &&
			active.isConnected &&
			tbody.ownerDocument.activeElement !== active
		) {
			active.focus();
		}
	}

	// No sort on load: the server orders the default view by portal order, then
	// name (Portal_Order_Term_List), before the page is cut, so every page of a
	// paginated list already arrives in order. Re-sorting here reordered only
	// the page in hand. The table is re-sorted after a save, below.

	// A number input fires `change` on every spin step, and each save bumps the
	// member-portal cache version. Treat the value as committed only once it has
	// stopped changing: one trailing save per term, and only the latest response
	// writes status or re-sorts the table (PF-F07-3).
	const SAVE_DEBOUNCE_MS = 400;

	// termId -> { timer, controller, statusTimer, status, order, nonce }
	const saves = new Map();

	function clearStatusLater(entry) {
		clearTimeout(entry.statusTimer);
		entry.statusTimer = setTimeout(function() {
			if (entry.status) {entry.status.textContent = '';}
		}, 2000);
	}

	/**
	 * The reason a save failed, from the most specific signal available: the
	 * server's own message, then a session-expired notice for a bad nonce (403 /
	 * the bare -1 check_ajax_referer() answers with), then the generic error.
	 *
	 * @param {{status: number, data: (Object|null)}} out fetchResult() outcome.
	 * @return {string} Text for the status region.
	 */
	function failureText(out) {
		const res = out.data;
		if (res && res.data && res.data.message) {
			return res.data.message;
		}
		// check_ajax_referer() answers a bad nonce with a 403 and the bare -1,
		// which fetchResult() reports as data: null.
		if (403 === out.status) {
			return i18n.sessionExpired || i18n.error || '';
		}
		return i18n.error || '';
	}

	function sendSave(termId, keepalive) {
		const entry = saves.get(termId);
		if (!entry) {return;}
		clearTimeout(entry.timer);
		entry.timer = null;

		// Supersede any request still in flight for this term.
		if (entry.controller) {entry.controller.abort();}
		const controller = typeof AbortController === 'undefined' ? null : new AbortController();
		entry.controller = controller;

		const data = new FormData();
		data.append('action', 'dpma_save_category_portal_order');
		data.append('term_id', termId);
		data.append('order', entry.order);
		data.append('nonce', entry.nonce);
		const options = { method: 'POST', body: data };
		if (controller) {options.signal = controller.signal;}
		if (keepalive) {options.keepalive = true;}

		const isLatest = function() {
			return saves.get(termId) === entry && entry.controller === controller;
		};
		// fetchResult() keeps the HTTP status next to the body: an expired nonce
		// is a 403 whose body is the bare number -1, not an error envelope.
		fetchResult(ajaxUrl, options)
			.then(function(out) {
				if (!isLatest()) {return;}
				const res = out.data;
				if (res && res.success) {
					if (entry.status) {entry.status.textContent = ( i18n.saved || '' );}
					sortTableByOrder();
					clearStatusLater(entry);
					return;
				}
				// A failure stays on screen until the next edit replaces it: only
				// "Saved" is cleared, so the reason cannot vanish unread.
				if (entry.status) {entry.status.textContent = failureText(out);}
			})
			.catch(function(err) {
				// A request superseded by a newer value is not an error.
				if (!isLatest() || ( err && err.name === 'AbortError' )) {return;}
				if (entry.status) {entry.status.textContent = ( i18n.error || '' );}
			});
	}

	document.addEventListener('change', function(e) {
		const input = e.target;
		if (!input.classList.contains('dpma-portal-order-input')) {return;}
		const status = input.nextElementSibling;
		const termId = input.dataset.termId;
		const nonce  = input.dataset.nonce;
		let order  = parseInt(input.value, 10);
		if (isNaN(order) || order < 0) { input.value = 0; order = 0; }
		if (status) {status.textContent = ( i18n.saving || '' );}

		let entry = saves.get(termId);
		if (!entry) {
			entry = { timer: null, controller: null, statusTimer: null };
			saves.set(termId, entry);
		}
		clearTimeout(entry.timer);
		clearTimeout(entry.statusTimer);
		// A newer value invalidates whatever is in flight now, so its response
		// can no longer write status or re-sort.
		if (entry.controller) {
			entry.controller.abort();
			entry.controller = null;
		}
		entry.status = status;
		entry.order  = order;
		entry.nonce  = nonce;
		entry.timer  = setTimeout(function() { sendSave(termId, false); }, SAVE_DEBOUNCE_MS);
	});

	// Do not lose a value still waiting out the debounce when the page goes away:
	// send it now, with keepalive so the request outlives the navigation.
	window.addEventListener('pagehide', function() {
		saves.forEach(function(entry, termId) {
			if (entry.timer) {sendSave(termId, true);}
		});
	});
})();
