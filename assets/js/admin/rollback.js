/**
 * Version snapshot rollback and diff viewer.
 *
 * Replaces blocking confirm()/alert() with inline confirmation UI
 * and screen-reader-announced status messages.
 *
 * `init( root, config )` binds one root (FREE-L11): the classic Version &
 * Changelog box binds the page at load from its `dpma-rollback-config` island;
 * the block editor's Version history modal binds its body with the
 * configuration its REST payload carries. Every lookup is scoped to the root.
 *
 * @module admin/rollback
 */

import { getConfig } from 'dpma-config';
import { errorText, postMultipart } from 'dpma-fetch-helpers';
import { announceToScreenReader, safeHref, stripActiveContent } from 'dpma-utils';
import { inlineConfirm } from 'dpma-row-list';

/**
 * In-flight diff request per diff container: `{ controller, mode }`.
 *
 * Present only while a load is pending. Re-opening a row reuses it instead of
 * sending a duplicate request, and a mode switch aborts and clears it so an
 * old-mode response can never land after the new one (PF-F07-4).
 *
 * @type {WeakMap<HTMLElement, {controller: AbortController, mode: string}>}
 */
const diffLoads = new WeakMap();

/**
 * Abort the pending diff load for a container, if any, and clear its busy state.
 *
 * @param {HTMLElement} diffContainer - The `.dpma-rollback-diff` element.
 */
function cancelDiffLoad(diffContainer) {
	const pending = diffLoads.get(diffContainer);
	if (pending) {
		diffLoads.delete(diffContainer);
		pending.controller.abort();
		diffContainer.removeAttribute('aria-busy');
	}
}

/**
 * Show an inline notice adjacent to the trigger button.
 * @param {HTMLElement} btn     - Trigger button.
 * @param {string}      message - Notice message text.
 * @param {string}      type    - Notice variant.
 */
function showNotice(btn, message, type) {
	removeNotice(btn);
	const notice = document.createElement('span');
	notice.className = 'dpma-rollback-notice dpma-rollback-notice--' + type;
	notice.textContent = message;
	btn.parentNode.insertBefore(notice, btn.nextSibling);
	/* One announcement, through the shared persistent live region. A freshly
	   inserted, pre-filled role="alert" is not reliably announced, so the visible
	   notice carries no role of its own. */
	announceToScreenReader(message, 'error' === type ? 'assertive' : 'polite');
}

function removeNotice(btn) {
	btn.parentNode
		?.querySelectorAll('.dpma-rollback-notice, .dpma-rollback-reload')
		.forEach((el) => el.remove());
}

/**
 * Offer a Reload button next to the notice: the one safe next step after a
 * restore whose outcome could not be confirmed (see restoreSnapshot()).
 *
 * @param {HTMLElement} btn  - The Restore button the notice sits beside.
 * @param {Object}      i18n - Localized strings object.
 */
function showReloadButton(btn, i18n) {
	const reload = document.createElement('button');
	reload.type = 'button';
	reload.className = 'button button-small dpma-rollback-reload';
	reload.textContent = i18n.reload || '';
	reload.addEventListener('click', () => window.location.reload());
	const notice = btn.parentNode?.querySelector('.dpma-rollback-notice');
	notice?.parentNode?.insertBefore(reload, notice.nextSibling);
}

/**
 * Wire up diff mode toggle buttons.
 * @param {Document|HTMLElement} root           - Bound root.
 * @param {Function}             getCurrentMode - Returns active diff mode.
 * @param {Function}             setCurrentMode - Sets active diff mode.
 */
function initDiffModeToggle(root, getCurrentMode, setCurrentMode) {
	/* The selected mode is carried by aria-pressed alone: it is both the
	   assistive-tech state and what the stylesheet keys on (audit 2026-10-06,
	   JS26-F3-10). Set the initial state here so it is correct before the first
	   click. */
	root.querySelectorAll('.dpma-diff-mode-btn').forEach((b) => {
		b.setAttribute(
			'aria-pressed',
			String(b.dataset.mode === getCurrentMode())
		);
	});

	root.querySelectorAll('.dpma-diff-mode-btn').forEach((btn) => {
		btn.addEventListener('click', (e) => {
			/* A submit button in the classic box: without JS it posts to the
			   server, which redraws the screen in this mode (see
			   Versioning::maybe_handle_classic_rollback_post()). With JS the
			   mode switches in place. */
			e.preventDefault();
			const mode = btn.dataset.mode;
			if (mode === getCurrentMode()) {
				return;
			}
			setCurrentMode(mode);

			// Update active button state.
			root.querySelectorAll('.dpma-diff-mode-btn').forEach((b) => {
				b.setAttribute('aria-pressed', String(b.dataset.mode === mode));
			});

			// Clear cached diffs so they reload in the new mode, and abort any
			// load still pending in the old mode.
			root.querySelectorAll('.dpma-rollback-diff').forEach((el) => {
				cancelDiffLoad(el);
				delete el.dataset.loaded;
			});

			// Reload any currently visible diff: each expanded button names
			// its row through aria-controls.
			root
				.querySelectorAll('.dpma-rollback-diff-btn[aria-expanded="true"]')
				.forEach((diffBtn) => {
					const row = root.querySelector(
						`#${diffBtn.getAttribute('aria-controls')}`
					);
					if (row) {
						// Trigger reload by simulating close + open.
						row.setAttribute('hidden', '');
						diffBtn.setAttribute('aria-expanded', 'false');
						diffBtn.click();
					}
				});
		});
	});
}

/**
 * Wire up rollback buttons.
 * @param {Document|HTMLElement} root   - Bound root.
 * @param {Object}               config - Module configuration (carries `postId`, `nonce`, `ajaxUrl`).
 * @param {Object}               i18n   - Localized strings object.
 */
function initRollbackButtons(root, config, i18n) {
	root.querySelectorAll('.dpma-rollback-btn').forEach((btn) => {
		btn.addEventListener('click', (e) => {
			e.preventDefault();
			const index = btn.dataset.index;

			/* The server prints the whole question, version number included, as one
			   translatable sentence in `data-confirm` (audit 2026-10-06, F23-10) — the
			   script no longer completes a sentence fragment, so translators control
			   the word order. The island string is only a safety net for markup that
			   lacks the attribute. */
			const confirmMsg = btn.dataset.confirm || i18n.confirmRestore || '';

			removeNotice(btn);

			/* The shared inline confirm (JS26-F3-16) owns the prompt contract:
			   one prompt per Restore button — re-activating it returns to the
			   open prompt instead of stacking a second one, which used to send
			   two `dpma_rollback_version` requests (JS26-F3-09) — a group named
			   by the question, Escape cancels, focus returns to Restore. The
			   request runs while the prompt is open and its buttons refuse a
			   second activation; a failure re-enables them for retry or cancel. */
			inlineConfirm({
				host: btn,
				message: confirmMsg,
				confirmLabel: i18n.confirm || '',
				cancelLabel: i18n.cancel || '',
				className: 'dpma-rollback-confirm',
				onConfirm: () =>
					restoreSnapshot(btn, index, config, i18n),
			});
		});
	});
}

/**
 * Send the rollback request for one snapshot.
 *
 * @param {HTMLElement} btn    - The Restore button.
 * @param {string}      index  - Snapshot id (the Restore button's `data-index`).
 * @param {Object}      config - Module configuration (carries `postId`, `nonce`, `ajaxUrl`).
 * @param {Object}      i18n   - Localized strings object.
 * @return {Promise<boolean>} True when the prompt must stay locked (restored, held, or outcome unknown); false re-enables it for a retry.
 */
async function restoreSnapshot(btn, index, config, i18n) {
	btn.textContent = i18n.restoring || '';

	const formData = new FormData();
	formData.append('action', 'dpma_rollback_version');
	formData.append('nonce', config.nonce);
	formData.append('post_id', String(config.postId));
	formData.append('snapshot_id', index);

	let data;
	try {
		data = await postMultipart(config.ajaxUrl, formData);
	} catch (err) {
		btn.textContent = i18n.restore || '';

		/* A restore is not idempotent and a throw here does NOT mean "not done":
		   a deadline, a dropped connection, a 5xx or an unreadable body can all
		   follow a restore the server already carried out. Only a refusal the
		   server wrote itself with a 4xx status is definitive, and only that
		   re-enables the prompt. Anything else keeps it locked and points to a
		   reload, so the user checks the document before trying again. */
		const refused =
			true === err?.serverMessage && err.status >= 400 && err.status < 500;
		if (refused) {
			showNotice(btn, errorText(err, i18n.error || ''), 'error');
			return false;
		}

		showNotice(btn, i18n.outcomeUnknown || '', 'error');
		showReloadButton(btn, i18n);
		return true;
	}

	if (!data.success) {
		btn.textContent = i18n.restore || '';
		showNotice(
			btn,
			data.data?.message || i18n.rollbackFailed || '',
			'error'
		);
		return false;
	}

	/* Optional-chained to match the failure branch. The rollback has ALREADY
	   happened on the server by this point; a missing data payload used to
	   throw, get swallowed by the catch, and present "An error occurred" plus a
	   re-enabled Restore button — inviting a destructive operation a second
	   time. The notice text is cosmetic; the operation is not (audit
	   2026-08-12, JS-C-19). Success leaves the prompt's buttons disabled until
	   the reload. */
	showNotice(
		btn,
		data.data?.message || i18n.rollbackComplete || '',
		'success'
	);

	/* A restore on a document that needs its owner's approval is only STAGED:
	   the live content has not changed, so there is nothing to reload into. Stay
	   put with the notice, and keep the prompt busy (return true) so the same
	   restore cannot be sent again while the first one waits for approval. */
	if (true === data.data?.held) {
		btn.textContent = i18n.restore || '';
		return true;
	}

	/* A completed restore goes to the document's edit screen as soon as the
	   response arrives. The outcome notice is kept on the server for that
	   screen (it survives the navigation, which a timed reload never did), so
	   no pause is needed to read this one. */
	const redirect = data.data?.redirect;
	window.location.assign(
		safeHref(
			'string' === typeof redirect && '' !== redirect
				? redirect
				: window.location.href,
			window.location.href
		)
	);
	return true;
}

/**
 * Wire up diff viewer buttons.
 * @param {Document|HTMLElement} root           - Bound root.
 * @param {Object}               config         - Module configuration (carries `postId`, `nonce`, `ajaxUrl`).
 * @param {Object}               i18n           - Localized strings object.
 * @param {Function}             getCurrentMode - Returns active diff mode.
 */
function initDiffViewerButtons(root, config, i18n, getCurrentMode) {
	root.querySelectorAll('.dpma-rollback-diff-btn').forEach((btn) => {
		btn.addEventListener('click', async (e) => {
			e.preventDefault();

			const index = btn.dataset.index;
			const diffRow = root.querySelector(
				`#${btn.getAttribute('aria-controls')}`
			);
			const diffContainer = diffRow
				? diffRow.querySelector('.dpma-rollback-diff')
				: null;

			if (!diffRow || !diffContainer) {
				return;
			}

			if (!diffRow.hasAttribute('hidden')) {
				diffRow.setAttribute('hidden', '');
				btn.setAttribute('aria-expanded', 'false');
				return;
			}

			btn.setAttribute('aria-expanded', 'true');
			diffRow.removeAttribute('hidden');

			// Loaded in the current mode, or already loading in it: a re-open
			// reuses the request in flight instead of sending another.
			const inFlight = diffLoads.get(diffContainer);
			if (
				diffContainer.dataset.loaded ||
				(inFlight && inFlight.mode === getCurrentMode())
			) {
				return;
			}
			cancelDiffLoad(diffContainer);

			diffContainer.textContent =
				i18n.loadingChanges || '';
			diffContainer.setAttribute('aria-busy', 'true');

			const formData = new FormData();
			formData.append('action', 'dpma_get_snapshot_diff');
			formData.append('nonce', config.nonce);
			formData.append('post_id', String(config.postId));
			formData.append('snapshot_id', index);
			const mode = getCurrentMode();
			formData.append('diff_mode', mode);

			const load = { controller: new AbortController(), mode };
			diffLoads.set(diffContainer, load);
			// Only the load that is still current, in the current mode, may write.
			const isCurrent = () =>
				diffLoads.get(diffContainer) === load &&
				!load.controller.signal.aborted &&
				load.mode === getCurrentMode();

			try {
				const data = await postMultipart(config.ajaxUrl, formData, {
					signal: load.controller.signal,
				});

				if (!isCurrent()) {
					return;
				}

				if (data.success && data.data && data.data.html) {
					/* Two layers: the server passes the diff through wp_kses_post
					   (and gates it by nonce and capability); here it is parsed
					   into an inert document, stripped of active content, and only
					   then adopted, so a gap in the first layer cannot run script. */
					const doc = new DOMParser().parseFromString(
						data.data.html,
						'text/html'
					);
					stripActiveContent(doc.body);
					/* Snapshot the nodes BEFORE adopting any: `childNodes` is
					   live and `adoptNode()` removes a node from its parent, so
					   mapping over it directly skips every second node. */
					diffContainer.replaceChildren(
						...Array.from(doc.body.childNodes).map((node) =>
							document.adoptNode(node)
						)
					);
					diffContainer.dataset.loaded = 'true';
					/* A short status instead of the whole diff table being read
					   out by a live region (audit 2026-10-06, JS26-F3-11). */
					announceToScreenReader(
						i18n.changesLoaded || ''
					);
				} else {
					const failMsg =
						data.data?.message ||
						i18n.unableToLoad || '';
					diffContainer.textContent = failMsg;
					announceToScreenReader(failMsg);
				}
			} catch (err) {
				// A superseded or cancelled load is not a failure.
				if (!isCurrent()) {
					return;
				}
				// A refusal answers with its 4xx status and a server message (Obs C-O1).
				const failMsg = errorText(err, i18n.unableToLoad || '');
				diffContainer.textContent = failMsg;
				announceToScreenReader(failMsg);
			} finally {
				// Release the slot and busy state only if this load still owns
				// them; a newer load (or cancelDiffLoad) has already handled it.
				if (diffLoads.get(diffContainer) === load) {
					diffLoads.delete(diffContainer);
					diffContainer.removeAttribute('aria-busy');
				}
			}
		});
	});
}

/** Roots already bound by init() (a root is bound once). */
const boundRoots = new WeakSet();

/**
 * Initialise the rollback module on a root. Early-returns if the
 * configuration, or the post ID / nonce it carries, is missing, or the root is
 * already bound.
 *
 * @param {Document|HTMLElement} [root]   - Root to bind (default: the page).
 * @param {Object}               [config] - Configuration; default: the page's
 *                                        `dpma-rollback-config` island.
 */
export function init(root = document, config = getConfig('dpma-rollback-config')) {
	if (!root || !config || !config.postId || !config.nonce || boundRoots.has(root)) {
		return;
	}
	boundRoots.add(root);

	const i18n = config.i18n || {};

	// Diff mode state — shared between the toggle and the viewer. The server
	// marks the mode it rendered (a no-JS mode switch reloads the box in it).
	let currentDiffMode =
		root.querySelector('.dpma-diff-mode-btn[aria-pressed="true"]')?.dataset
			.mode || 'side-by-side';
	const getCurrentMode = () => currentDiffMode;
	const setCurrentMode = (mode) => {
		currentDiffMode = mode;
	};

	initDiffModeToggle(root, getCurrentMode, setCurrentMode);
	initRollbackButtons(root, config, i18n);
	initDiffViewerButtons(root, config, i18n, getCurrentMode);
}

// ES modules are implicitly deferred — DOM is ready when this runs. Binds the
// classic box (its island is in the page); a no-op in the block editor.
init();
