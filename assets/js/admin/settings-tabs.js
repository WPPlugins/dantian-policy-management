/**
 * Settings page tab switching, plus the `[data-dpma-confirm="true"]` inline
 * confirmation on settings-screen action buttons.
 *
 * The server picks the open tab (`?tab=`, else the last one this user opened,
 * else the first) and renders it active, so this module never switches tabs
 * after first paint: it wires the strip, and records each choice in core's user
 * settings (`setUserSetting`, the `wp-settings-<uid>` cookie that core syncs to
 * the `wp_user-settings` user option) for the server to read next time.
 * `tabs-marker.js` hides the inactive panels from the first frame; this module
 * tells it the page is ready once the strip is wired. A WYSIWYG field is printed
 * as a plain textarea (`data-dpma-editor`, see Settings::render_wysiwyg_field());
 * its editor starts here the first time its tab is shown, so hidden tabs never
 * start TinyMCE. An unstarted textarea still saves with the form.
 *
 * The confirmation itself is the shared primitive in `dpma-row-list`
 * (single instance, named group, Escape, focus return); this module only binds
 * it to the trigger buttons. Colour-picker sync moved to settings-fields.js,
 * which owns the settings field behaviours (JS26-F3-16).
 *
 * @module admin/settings-tabs
 */

import { inlineConfirm } from 'dpma-row-list';

/**
 * Prefix of the core user-setting name a container's last tab is stored under;
 * the server reads the same name (Settings::remembered_tab()).
 */
const REMEMBER_PREFIX = 'dpma_tab_';

/**
 * Start the editors of the plain textareas in a panel that has just been shown.
 *
 * Each textarea holds its editor settings as JSON in `data-dpma-editor`. A textarea
 * is marked started only once core's `wp.editor.initialize()` is ready to run, so
 * a missing editor script leaves the plain, still-saving textarea and a later
 * activation tries again.
 *
 * @param {Document|HTMLElement} root Panel (or document) to search.
 */
function startEditors(root) {
	const editor = window.wp && window.wp.editor;
	if (
		!editor ||
		typeof editor.initialize !== 'function' ||
		typeof editor.getDefaultSettings !== 'function'
	) {
		return;
	}

	root.querySelectorAll('textarea[data-dpma-editor]').forEach((textarea) => {
		if (!textarea.id || textarea.dataset.dpmaEditorStarted === 'true') {
			return;
		}

		let settings;
		try {
			settings = JSON.parse(textarea.dataset.dpmaEditor);
		} catch {
			return;
		}
		if (!settings || typeof settings !== 'object') {
			return;
		}

		// A user without rich editing has no TinyMCE: keep the Quicktags toolbar.
		if (!window.tinymce) {
			settings.tinymce = false;
		}

		textarea.dataset.dpmaEditorStarted = 'true';
		// The look core gives the editor's own textarea (the Code tab) in place of
		// the plain box's.
		textarea.classList.remove('large-text');
		textarea.classList.add('wp-editor-area');
		editor.initialize(textarea.id, settings);
	});
}

/**
 * Tell the pre-paint marker (tabs-marker.js) that this module ran, so it keeps
 * the inactive panels hidden instead of withdrawing itself at `load`.
 */
function markReady() {
	document.documentElement.classList.add(
		'dpma-admin-tabs-js',
		'dpma-admin-tabs-ready'
	);
}

/**
 * Remember the last tab in core's user settings when core's `utils` script is
 * on the page (it is on every admin screen). Skipped when the stored value
 * already matches, so a reload does not rewrite the cookie.
 *
 * @param {string} storageKey Container's data-storage-key.
 * @param {string} tabId      Short tab id.
 */
function rememberTab(storageKey, tabId) {
	if (
		typeof window.setUserSetting !== 'function' ||
		typeof window.getUserSetting !== 'function'
	) {
		return;
	}
	const name = REMEMBER_PREFIX + storageKey;
	if (window.getUserSetting(name) !== tabId) {
		window.setUserSetting(name, tabId);
	}
}

/**
 * Bind the inline confirmation to every `[data-dpma-confirm="true"]` button.
 *
 * A confirmed button is clicked again programmatically; the WeakSet lets that
 * second click through to its form submit.
 */
function initConfirmActions() {
	const confirmedButtons = new WeakSet();

	document
		.querySelectorAll('[data-dpma-confirm="true"]')
		.forEach((button) => {
			button.addEventListener('click', (event) => {
				if (confirmedButtons.has(button)) {
					confirmedButtons.delete(button);
					return;
				}

				const message =
					button.getAttribute('data-dpma-confirm-message') || '';
				const confirmLabel =
					button.getAttribute('data-dpma-confirm-ok') || '';
				const cancelLabel =
					button.getAttribute('data-dpma-confirm-cancel') || '';
				event.preventDefault();
				event.stopImmediatePropagation();

				// F-S5-12: fail closed. A destructive action whose message or
				// labels are missing is a markup bug; letting the click through
				// as a plain submit would run it with no confirmation at all.
				// Stop it and raise an error naming the button (the house lint
				// bans console.*; a throw inside a listener is reported to the
				// console without disturbing the page), so it is broken visibly
				// in development rather than silently unconfirmed.
				if (!message || !confirmLabel || !cancelLabel) {
					throw new Error(
						'dpma-settings-tabs: submit blocked, the [data-dpma-confirm] button "' +
							(button.id || button.textContent.trim()) +
							'" is missing its message or labels.'
					);
				}

				inlineConfirm({
					host: button,
					placement: 'after',
					className: 'dpma-settings-confirm',
					message,
					confirmLabel,
					cancelLabel,
					onConfirm: (prompt) => {
						prompt.close(button);
						confirmedButtons.add(button);
						button.click();
					},
				});
			});
		});
}

function init() {
	initConfirmActions();

	const container =
		document.querySelector('.dpma-settings-tabs[data-storage-key]') ||
		document.getElementById('dpma-settings-tabs');
	if (!container) {
		startEditors(document);
		markReady();
		return;
	}

	const storageKey =
		container.dataset.storageKey || 'dpma_settings_active_tab';

	const tabButtons = Array.from(
		container.querySelectorAll('.dpma-tabs-nav__button')
	);
	const panels = container.querySelectorAll('.dpma-tab-panel');

	function activateTab(button) {
		tabButtons.forEach((btn) => {
			const isActive = btn === button;
			btn.classList.toggle('is-active', isActive);
			btn.setAttribute('aria-selected', String(isActive));
			btn.setAttribute('tabindex', isActive ? '0' : '-1');
		});
	}

	/**
	 * Show or hide a panel with the one mechanism that removes it from layout
	 * and the accessibility tree together: the `hidden` attribute.
	 *
	 * @param {HTMLElement} panel   Panel element.
	 * @param {boolean}     visible Whether the panel is the active one.
	 */
	function setPanelVisible(panel, visible) {
		panel.hidden = !visible;
	}

	function activatePanel(panelId) {
		// Determine which tab id this panel belongs to (panel IDs follow
		// the convention `dpma-tab-panel-<tabId>`). Companion
		// panels (e.g. Document Types under Content Management) are toggled together
		// with their parent tab via data-dpma-companion-of.
		const tabId = panelId.replace(/^dpma-tab-panel-/, '');

		panels.forEach((panel) => {
			const isActive = panel.id === panelId;
			panel.classList.toggle('is-active', isActive);
			setPanelVisible(panel, isActive);
		});

		// Toggle companion panels: visible iff their parent tab is active.
		const companionPanels = container.querySelectorAll(
			'[data-dpma-companion-of]'
		);
		companionPanels.forEach((panel) => {
			const isCompanion = panel.dataset.dpmaCompanionOf === tabId;
			panel.classList.toggle('is-active', isCompanion);
			setPanelVisible(panel, isCompanion);
		});

		// The Upgrade tab has no settings fields, so the shared
		// Save button is hidden there. The global Save Changes button sits
		// inside the form, after every panel, so it has to be hidden
		// explicitly rather than following panel visibility. [hidden] removes
		// it from the accessibility tree as well as the layout; restored on
		// any other tab.
		const submitWrap = document.getElementById(
			'dpma-settings-submit-wrap'
		);
		if (submitWrap) {
			submitWrap.hidden = tabId === 'upgrade';
		}
	}

	/**
	 * The real URL of a tab whose panel the server did not build (the lazy-tab
	 * contract: the panel is a placeholder carrying `data-dpma-lazy-href`).
	 * Empty when the panel is built, or when the URL is not on this origin.
	 *
	 * @param {HTMLElement|undefined} button Tab button.
	 * @return {string} Same-origin URL, or ''.
	 */
	function getLazyHref(button) {
		const target = button ? button.dataset.tabTarget : '';
		const panel = target ? document.getElementById(target) : null;
		const href = panel ? panel.dataset.dpmaLazyHref : '';
		if (!href) {
			return '';
		}
		try {
			const url = new URL(href, window.location.href);
			return url.origin === window.location.origin ? url.href : '';
		} catch {
			return '';
		}
	}

	/**
	 * Whether a URL fragment names an element this engine owns: a tab panel
	 * (`dpma-tab-panel-<tab>`, the legacy way tab links addressed a tab) or a
	 * companion panel. Any other fragment is an in-page anchor that belongs to
	 * the page and is never rewritten or cleared.
	 *
	 * @param {string} fragment Fragment without the leading `#`.
	 * @return {boolean} True when the fragment is an owned panel id.
	 */
	function ownsFragment(fragment) {
		if (!fragment) {
			return false;
		}
		let id = fragment;
		try {
			id = decodeURIComponent(fragment);
		} catch {
			// Keep the raw fragment.
		}
		if (tabButtons.some((btn) => btn.dataset.tabTarget === id)) {
			return true;
		}
		const panel = container.querySelector('#' + CSS.escape(id));
		return !!(panel && panel.dataset.dpmaCompanionOf);
	}

	/**
	 * Keep the tab state in `?tab=<short>` (other query args and any fragment
	 * the page owns are left as they are). A legacy owned-panel fragment is
	 * normalised away, because an element-id fragment makes every later load of
	 * the URL scroll the browser to that panel. The initial activation writes
	 * nothing unless it is normalising such a legacy fragment.
	 *
	 * @param {string}  target  Active tab's panel id.
	 * @param {boolean} initial Whether this is the load-time activation.
	 * @return {boolean} True when a legacy fragment was removed.
	 */
	function syncUrl(target, initial) {
		if (
			!window.history ||
			typeof window.history.replaceState !== 'function'
		) {
			return false;
		}
		const url = new URL(window.location.href);
		const legacyFragment = ownsFragment(url.hash.slice(1));
		if (initial && !legacyFragment) {
			return false;
		}
		url.searchParams.set('tab', target.replace(/^dpma-tab-panel-/, ''));
		if (legacyFragment) {
			url.hash = '';
		}
		window.history.replaceState(null, '', url);
		return legacyFragment;
	}

	function activateByIndex(index, shouldFocus = false, initial = false) {
		const clamped = Math.max(0, Math.min(tabButtons.length - 1, index));
		const button = tabButtons[clamped];
		const target = button ? button.dataset.tabTarget : '';

		if (!button || !target) {
			return;
		}

		// A tab whose panel is not built yet cannot be switched to in place. Arrow,
		// Home and End only move focus along the tab strip (a keystroke must not
		// leave the page); choosing it (click, Enter, Space) opens its own URL, which
		// builds the panel on the server.
		const lazyHref = getLazyHref(button);
		if (lazyHref) {
			if (shouldFocus) {
				button.focus();
			} else {
				window.location.assign(lazyHref);
			}
			return;
		}

		activateTab(button);
		activatePanel(target);

		const shownPanel = document.getElementById(target);
		if (shownPanel) {
			startEditors(shownPanel);
		}

		// Never persist the Upgrade tab — it has no Save button, so
		// restoring it traps every later visit to the settings page there.
		if (target !== 'dpma-tab-panel-upgrade') {
			rememberTab(storageKey, target.replace(/^dpma-tab-panel-/, ''));
		}

		const removedLegacyFragment = syncUrl(target, initial);
		if (initial && removedLegacyFragment) {
			// The browser's jump on load was to the legacy panel anchor, not
			// where the reader wanted to be: return to the top, once.
			window.scrollTo(0, 0);
		}

		if (shouldFocus) {
			button.focus();
		}
	}

	function getInitialIndex() {
		const hashTarget = window.location.hash
			? window.location.hash.slice(1)
			: '';
		if (hashTarget) {
			// Direct match: hash is the data-tab-target of a top-level tab.
			const hashIndex = tabButtons.findIndex(
				(btn) => btn.dataset.tabTarget === hashTarget
			);
			if (hashIndex >= 0) {
				return hashIndex;
			}
			// Companion-panel match: hash is the id of a panel that is
			// rendered as a companion of a parent tab (e.g. the Document
			// Types panel, which lives under the Content Management tab via
			// data-dpma-companion-of="content"). Resolve the companion's parent
			// tab id and activate that — this is what server-side
			// redirects to a companion panel are asking for.
			const hashPanel = container.querySelector(
				'#' + CSS.escape(hashTarget)
			);
			if (hashPanel && hashPanel.dataset.dpmaCompanionOf) {
				const parentTarget =
					'dpma-tab-panel-' + hashPanel.dataset.dpmaCompanionOf;
				const parentIndex = tabButtons.findIndex(
					(btn) => btn.dataset.tabTarget === parentTarget
				);
				if (parentIndex >= 0) {
					return parentIndex;
				}
			}
		}

		// UXP-02: URL ?tab=foo deep-link support, uniform across every
		// container this module binds to (the Settings tabs, and any other
		// markup that reuses the identical dpma-tab-panel-<short> panel-id
		// convention). Nothing page-specific here: any container matched above
		// gets this for free. The short id
		// maps onto data-tab-target = `dpma-tab-panel-<short>`. The engine writes
		// the active tab here (syncUrl) and never an element-id fragment; a legacy
		// `#dpma-tab-panel-<short>` link is checked first. UX review 2026-05-19 Pass 4 — 2E-016.
		try {
			const params = new URLSearchParams(window.location.search);
			const tabParam = params.get('tab');
			if (tabParam) {
				const wantedTarget = 'dpma-tab-panel-' + tabParam;
				const queryIndex = tabButtons.findIndex(
					(btn) => btn.dataset.tabTarget === wantedTarget
				);
				if (queryIndex >= 0) {
					return queryIndex;
				}
			}
		} catch {
			// URLSearchParams unavailable — fall through.
		}

		// No stored-tab restore here: the server already resolved ?tab=, else
		// the remembered tab, else the first, and rendered that one active. A
		// client restore would switch the tab after paint and could disagree
		// with the panel the server built.
		return tabButtons.findIndex(
			(btn) =>
				btn.classList.contains('is-active') ||
				btn.getAttribute('aria-selected') === 'true'
		);
	}

	// UXP-03: WAI-ARIA tabs pattern navigates a VERTICAL tablist with
	// ArrowUp/ArrowDown and a HORIZONTAL tablist with ArrowLeft/ArrowRight
	// (https://www.w3.org/WAI/ARIA/apg/patterns/tabs/). Read the orientation
	// off the tablist element itself so every adopter (Settings' vertical
	// rail, an extension's horizontal tabs) gets the correct
	// axis without per-page JS. Defaults to horizontal, matching the
	// implicit ARIA default when aria-orientation is absent.
	const tabsListEl = container.querySelector('[role="tablist"]');
	const isVerticalTablist =
		tabsListEl?.getAttribute('aria-orientation') === 'vertical';
	const nextKey = isVerticalTablist ? 'ArrowDown' : 'ArrowRight';
	const previousKey = isVerticalTablist ? 'ArrowUp' : 'ArrowLeft';

	tabButtons.forEach((button, index) => {
		button.addEventListener('click', () => {
			activateByIndex(index);
		});

		button.addEventListener('keydown', (event) => {
			if (event.key === nextKey) {
				event.preventDefault();
				activateByIndex((index + 1) % tabButtons.length, true);
			}

			if (event.key === previousKey) {
				event.preventDefault();
				activateByIndex(
					(index - 1 + tabButtons.length) % tabButtons.length,
					true
				);
			}

			if (event.key === 'Home') {
				event.preventDefault();
				activateByIndex(0, true);
			}

			if (event.key === 'End') {
				event.preventDefault();
				activateByIndex(tabButtons.length - 1, true);
			}
		});
	});

	const activeIndex = getInitialIndex();
	activateByIndex(activeIndex >= 0 ? activeIndex : 0, false, true);

	// Same-page legacy hash links (e.g. a "Configure …" link that points at
	// `#dpma-tab-panel-system` while the user is already on the settings page) only
	// change the hash — no reload — so getInitialIndex() never re-runs. Listen
	// for hashchange and switch to the matching tab. Only acts on a direct tab
	// match so unrelated in-page anchors don't hijack the active tab. replaceState
	// (used by activateByIndex) does not fire hashchange, so there is no loop.
	window.addEventListener('hashchange', () => {
		const hashTarget = window.location.hash
			? window.location.hash.slice(1)
			: '';
		if (!hashTarget) {
			return;
		}
		const idx = tabButtons.findIndex(
			(btn) => btn.dataset.tabTarget === hashTarget
		);
		if (idx >= 0) {
			activateByIndex(idx);
		}
	});

	// The enhancement markers: set only now that the initial tab is active, so
	// the stylesheet's hide of inactive panels depends on this module having
	// actually run. If it fails to load or throws earlier, neither is set (the
	// pre-paint marker withdraws itself at load) and every panel stays visible
	// and reachable.
	container.classList.add('is-js');
	markReady();
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', init);
} else {
	init();
}
