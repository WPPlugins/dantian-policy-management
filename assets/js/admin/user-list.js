/**
 * Dpma — User List admin (G15).
 *
 * Powers the Members meta box on the dpma_user_list edit screen:
 *   - Debounced REST search against /wp/v2/users?search=
 *   - Click-to-add a result into the members table
 *   - Per-row Remove button
 *   - One hidden JSON field carries the whole member set through the standard
 *     form POST (the table rows are display only, so a list of thousands cannot
 *     be cut short by PHP's max_input_vars)
 *
 * Without JavaScript the server's own paths apply: the search box (named)
 * takes usernames / emails to add, and each server-rendered Remove is a submit
 * button carrying its member's ID. Once this module has taken over it removes
 * the search box's name and prevents the Remove submit, so the JSON field is
 * the only thing that changes membership.
 *
 * Load order: a Script Module, enqueued only on post.php / post-new.php for
 * the dpma_user_list post type. The REST calls need wp.apiFetch (the
 * `wp-api-fetch` classic package), which a module cannot declare as a
 * dependency, so PHP pulls it in through a data-only classic handle — the same
 * arrangement the document-type panel uses. fetchJSON() in fetch-helpers.js is
 * not used here because it accepts only a JSON-object root and /wp/v2/users
 * answers with an array; both requests still take their deadline from the
 * shared withDeadline(), so a hung request cannot leave the UI waiting forever.
 *
 * @module @dpma/user-list-admin
 * @package
 */
import { getConfig } from 'dpma-config';
import { withDeadline } from 'dpma-fetch-helpers';
import {
	announceToScreenReader,
	debounce,
	fillTokens,
	pluralText,
} from 'dpma-utils';

function init() {
	/* The config island is the feature gate: getConfig() answers {} for a
	   missing or unparseable island, so presence is tested explicitly. */
	if (!document.getElementById('dpma-user-list-admin-config')) {
		return;
	}
	/* No nonce middleware of our own: core's inline script on wp-api-fetch
	   registers one with the REST nonce and heartbeat keeps it fresh, and it
	   overwrites any X-WP-Nonce that differs from its own. */
	if (!window.wp || !window.wp.apiFetch) {
		return;
	}
	const config = getConfig('dpma-user-list-admin-config');
	const i18n = config.i18n || {};
	// Role slug => translated role name, the same names the server-rendered
	// rows print (translate_user_role). /wp/v2/users answers with slugs only.
	const roleLabels = config.roleLabels || {};
	const { apiFetch } = window.wp;

	const wrap = document.querySelector('.dpma-user-list-members');
	const searchInput = document.getElementById('dpma-user-list-search-input');
	const resultsBox = document.getElementById('dpma-user-list-search-results');
	const tableBody = document.querySelector('#dpma-user-list-table tbody');
	const membersField = document.getElementById('dpma-user-list-members-json');

	if (!wrap || !searchInput || !resultsBox || !tableBody || !membersField) {
		return;
	}

	/* The server pre-fills the field with EVERY stored member id, including any
	   past the rows it printed; this list starts from that and is the single
	   source of truth for membership. */
	/* Members saved but not printed as rows (the server's display cap). They
	   stay in memberIds and so in the saved list; the empty-state row must not
	   claim the list is empty while any remain. */
	const hiddenCount = parseInt(wrap.dataset.hiddenCount, 10) || 0;
	let memberIds = null;
	try {
		const parsed = JSON.parse(membersField.value);
		if (Array.isArray(parsed)) {
			memberIds = parsed
				.map((value) => parseInt(value, 10))
				.filter((value) => value > 0);
		}
	} catch (e) {
		memberIds = null;
	}
	if (null === memberIds) {
		/* An unreadable field: rebuild from the printed rows, unless some members
		   were not printed. Then rewriting the field could drop them, so the
		   editor is left alone and the server keeps the stored list. */
		if (hiddenCount > 0) {
			return;
		}
		memberIds = Array.from(tableBody.querySelectorAll('tr[data-user-id]'))
			.map((row) => parseInt(row.dataset.userId, 10))
			.filter((value) => value > 0);
	}

	/* From here on this module owns membership: typed search text must not
	   also be submitted as a no-JS add. */
	searchInput.removeAttribute('name');

	function getMemberIds() {
		return memberIds.slice();
	}

	function writeMemberIds() {
		membersField.value = JSON.stringify(memberIds);
	}

	function clearResults() {
		while (resultsBox.firstChild) {
			resultsBox.removeChild(resultsBox.firstChild);
		}
	}

	// XD-php-002 (WCAG 4.1.3): the outcome of each search is spoken through the
	// shared persistent live region (announceToScreenReader), not by making the
	// results container itself live: a live region holding the whole list of
	// buttons would re-read every name on each keystroke. Only the count, the
	// "no results" message or the error is announced. The form for the count
	// comes from the server's plural table (Plural_Forms), so locales with more
	// than two forms read right.
	function resultCountMessage(count) {
		return fillTokens(
			pluralText(
				i18n.resultsCount,
				count,
				'',
				''
			),
			{ count }
		);
	}

	/**
	 * Show a search result as added (unavailable, labelled) or addable again.
	 * Kept in one place so adding AND removing a member reconcile the same way.
	 *
	 * The button is marked `aria-disabled`, not `disabled`: the native attribute
	 * would blur the "+" button the user just activated and drop keyboard focus
	 * to <body>. `onAddClicked` refuses an unavailable button, and the
	 * `getMemberIds()` check there is the guard that actually prevents a double
	 * add. admin-core.css gives `.button[aria-disabled="true"]` the disabled look.
	 *
	 * @param {HTMLButtonElement} btn    The result's "+" button.
	 * @param {boolean}           inList Whether the user is now a member.
	 */
	function setResultState(btn, inList) {
		const name = btn.dataset.userName;
		if (inList) {
			btn.setAttribute('aria-disabled', 'true');
			btn.title = i18n.alreadyIn;
		} else {
			btn.removeAttribute('aria-disabled');
			btn.removeAttribute('title');
		}
		// The accessible name follows the state too, so a screen reader does
		// not offer "Add" on a user who is already in the list.
		btn.setAttribute(
			'aria-label',
			fillTokens(inList ? i18n.alreadyInNamed : i18n.addLabel, {
				name,
			})
		);
		const label = btn.nextElementSibling;
		if (label) {
			label.textContent = inList
				? fillTokens(i18n.alreadyInNamed, { name })
				: name;
		}
	}

	/**
	 * Render a page of search results.
	 *
	 * @param {Array}  users - The users returned (the request caps them at 10).
	 * @param {number} total - Every match, from the X-WP-Total header; 0 when unknown.
	 */
	function renderResults(users, total) {
		clearResults();
		if (!users.length) {
			const empty = document.createElement('p');
			empty.className = 'description';
			empty.textContent = i18n.noResults;
			resultsBox.appendChild(empty);
			announceToScreenReader(i18n.noResults);
			return;
		}
		// The request is capped, so a larger total means the list is only the
		// first page of matches: say so instead of announcing it as the whole set.
		const capped = total > users.length;
		const partialMessage = capped
			? fillTokens(i18n.resultsPartial, {
					count: users.length,
					total,
			  })
			: '';
		announceToScreenReader(
			capped ? partialMessage : resultCountMessage(users.length)
		);

		const existingIds = new Set(getMemberIds());
		const ul = document.createElement('ul');
		ul.className = 'dpma-user-list-results';

		users.forEach((user) => {
			const li = document.createElement('li');

			const userName = user.name || user.slug || '';

			const btn = document.createElement('button');
			btn.type = 'button';
			btn.className = 'button button-small';
			btn.textContent = '+';
			btn.dataset.userId = String(user.id);
			btn.dataset.userName = userName;
			btn.dataset.userEmail = user.email || '';
			btn.dataset.userLogin = user.username || '';
			// `context=edit` already answers with roles; carry them so an add
			// needs no second request.
			btn.dataset.userRoles = (
				Array.isArray(user.roles) ? user.roles : []
			).join(',');
			btn.addEventListener('click', onAddClicked);

			const label = document.createElement('span');

			li.appendChild(btn);
			li.appendChild(label);
			setResultState(btn, existingIds.has(user.id));
			ul.appendChild(li);
		});
		resultsBox.appendChild(ul);
		if (capped) {
			const partial = document.createElement('p');
			partial.className = 'description dpma-user-list-results-partial';
			partial.textContent = partialMessage;
			resultsBox.appendChild(partial);
		}
	}

	function onAddClicked(e) {
		const btn = e.currentTarget;
		const id = parseInt(btn.dataset.userId, 10);
		if (
			!id ||
			'true' === btn.getAttribute('aria-disabled') ||
			getMemberIds().includes(id)
		) {
			return;
		}
		// Drop the empty-state row if present.
		const emptyRow = tableBody.querySelector('.dpma-user-list-empty');
		if (emptyRow) {
			emptyRow.remove();
		}
		// Build a new row. The Role column is filled from the search result's
		// roles, with the same translated names the server-rendered rows show.
		const tr = document.createElement('tr');
		tr.dataset.userId = String(id);
		// Cells are appended below — no need to clear.
		const tdUser = document.createElement('td');
		const strong = document.createElement('strong');
		strong.textContent = btn.dataset.userName;
		tdUser.appendChild(strong);
		// Same second line the server-rendered rows carry, so a row looks the
		// same before and after save.
		if (btn.dataset.userLogin) {
			const login = document.createElement('span');
			login.className = 'description';
			tdUser.appendChild(document.createElement('br'));
			login.textContent = btn.dataset.userLogin;
			tdUser.appendChild(login);
		}

		const tdEmail = document.createElement('td');
		tdEmail.textContent = btn.dataset.userEmail;

		const tdRoles = document.createElement('td');
		tdRoles.textContent = (btn.dataset.userRoles || '')
			.split(',')
			.filter(Boolean)
			.map((slug) =>
				Object.prototype.hasOwnProperty.call(roleLabels, slug)
					? roleLabels[slug]
					: slug
			)
			.join(', ');

		const tdAction = document.createElement('td');
		const removeBtn = document.createElement('button');
		removeBtn.type = 'button';
		removeBtn.className = 'button button-small dpma-user-list-remove';
		removeBtn.textContent = i18n.remove;
		// Name the member, as the server-rendered rows do, so a screen-reader
		// buttons list does not read several identical "Remove" entries.
		removeBtn.setAttribute(
			'aria-label',
			fillTokens(i18n.removeLabel, {
				name: btn.dataset.userName,
			})
		);
		tdAction.appendChild(removeBtn);

		tr.appendChild(tdUser);
		tr.appendChild(tdEmail);
		tr.appendChild(tdRoles);
		tr.appendChild(tdAction);
		tableBody.appendChild(tr);
		memberIds.push(id);
		writeMemberIds();

		// Mark the result unavailable so the user can't double-add.
		setResultState(btn, true);
		// The new row appears silently; say what happened (WCAG 4.1.3).
		announceToScreenReader(
			fillTokens(i18n.memberAdded, { name: btn.dataset.userName })
		);
	}

	/**
	 * Remove a member row and reconcile everything that depended on it: put
	 * keyboard focus somewhere real, restore the empty state, and make the
	 * matching search result addable again.
	 *
	 * @param {HTMLTableRowElement} tr The member row to remove.
	 */
	function removeMemberRow(tr) {
		const rows = Array.from(tableBody.querySelectorAll('tr[data-user-id]'));
		const index = rows.indexOf(tr);
		const userId = tr.dataset.userId;
		const neighbour = rows[index + 1] || rows[index - 1] || null;
		// Read the name before the row (and its text) is gone.
		const nameEl = tr.querySelector('strong');
		const name = nameEl ? nameEl.textContent.trim() : '';

		tr.remove();
		memberIds = memberIds.filter((memberId) => String(memberId) !== userId);
		writeMemberIds();
		// Only focus moves visibly; say what happened (WCAG 4.1.3).
		announceToScreenReader(fillTokens(i18n.memberRemoved, { name }));

		// A result for this user may still be on screen, disabled and marked
		// "(already in list)".
		resultsBox
			.querySelectorAll('button[data-user-id]')
			.forEach((resultBtn) => {
				if (resultBtn.dataset.userId === userId) {
					setResultState(resultBtn, false);
				}
			});

		if (neighbour) {
			// Destroying the focused Remove button drops focus to <body>; hand
			// it to the next row's Remove (or the previous one's).
			const next = neighbour.querySelector('.dpma-user-list-remove');
			if (next) {
				next.focus();
			}
			return;
		}

		// Last listed row gone: with members still held past the display cap the
		// list is not empty, so only focus moves; otherwise restore the empty-state
		// row the server renders for an empty list. Focus returns to the search
		// field either way.
		if (hiddenCount > 0) {
			searchInput.focus();
			return;
		}
		const emptyRow = document.createElement('tr');
		emptyRow.className = 'dpma-user-list-empty';
		const emptyCell = document.createElement('td');
		emptyCell.colSpan = 4;
		const emptyText = document.createElement('em');
		emptyText.textContent = i18n.noMembers;
		emptyCell.appendChild(emptyText);
		emptyRow.appendChild(emptyCell);
		tableBody.appendChild(emptyRow);
		searchInput.focus();
	}

	// One delegated handler serves server-rendered AND client-added rows.
	function onRemoveClicked(e) {
		const btn =
			e.target && e.target.closest
				? e.target.closest('.dpma-user-list-remove')
				: null;
		if (!btn) {
			return;
		}
		// Server-rendered Remove buttons are submits (the no-JS path).
		e.preventDefault();
		const tr = btn.closest('tr');
		if (tr) {
			removeMemberRow(tr);
		}
	}

	tableBody.addEventListener('click', onRemoveClicked);

	/* The debounce limits how often a search STARTS; it does not order the
	   responses. "jan" then "janet" fires two requests, and if the first
	   resolves last it would paint "jan" results under the "janet" query. Every
	   search takes a sequence number, supersedes (aborts) the one before it, and
	   only the latest is allowed to render. */
	let searchSeq = 0;
	let searchController = null;

	const onSearch = debounce((query) => {
		searchSeq += 1;
		const seq = searchSeq;
		if (searchController) {
			searchController.abort();
			searchController = null;
		}
		if (!query || query.length < 2) {
			clearResults();
			return;
		}
		searchController =
			typeof window.AbortController === 'function'
				? new window.AbortController()
				: null;
		// A supersede aborts searchController (silently, via the seq check
		// below); the shared deadline adds the 60 s bound, and its TimeoutError
		// leaves searchSeq alone, so a hung search shows the error message.
		const searchRequest = withDeadline(
			searchController ? searchController.signal : undefined
		);
		apiFetch({
			path:
				'/wp/v2/users?context=edit&per_page=10&_fields=id,name,slug,email,username,roles&search=' +
				encodeURIComponent(query),
			signal: searchRequest.signal,
			// The raw Response: the total match count is in a header.
			parse: false,
		})
			.then((response) =>
				response.json().then((users) => ({
					users,
					total: parseInt(response.headers.get('X-WP-Total'), 10) || 0,
				}))
			)
			.then(({ users, total }) => {
				if (seq === searchSeq) {
					renderResults(users, total);
				}
			})
			.catch(() => {
				if (seq !== searchSeq) {
					// Superseded (aborted or outrun): the newer search owns the box.
					return;
				}
				clearResults();
				const err = document.createElement('p');
				err.className = 'description dpma-user-list-search-error';
				err.textContent = i18n.searchError;
				resultsBox.appendChild(err);
				announceToScreenReader(i18n.searchError, 'assertive');
			})
			.finally(searchRequest.cleanup);
	}, 250);

	searchInput.addEventListener('input', (e) => onSearch(e.target.value));
}

init();
