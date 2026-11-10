/**
 * Custom Document Type panel for the Block Editor.
 *
 * Replaces the default taxonomy panel with a custom one that has no
 * "Add New" button. Reads taxonomy slug, REST base and post type via getConfig()
 * from a `<script type="application/json" id="dpma-document-type-config">`
 * island that PHP prints on `admin_print_footer_scripts`
 * (see class-cpt-manager.php) — wp_add_inline_script() cannot target this
 * Script Module handle, so the config is delivered as a JSON island instead.
 *
 * WordPress core block editor scripts (wp.*) are available as globals
 * because the PHP enqueue declares wp-plugins / wp-edit-post / wp-element
 * etc. as classic-script dependencies; they attach to window.wp at load.
 *
 * @module @dpma/document-type-panel
 * @package
 */

import { getConfig } from 'dpma-config';

const config = getConfig('dpma-document-type-config');
// The taxonomy key and its REST base both come from the island: the key is a
// per-site option and the REST base follows the taxonomy's registration, so
// neither is guessed here. With either missing nothing mounts.
const taxonomySlug = config.taxonomy || '';
const restBase = config.restBase || '';
// The document post type comes from the one dpma-editor-context island; with no
// island nothing mounts rather than guessing a slug.
const postType = getConfig('dpma-editor-context').postType || '';

// Strings come from the PHP-emitted data island (config.i18n), NOT from the
// wp-i18n package — a Script Module cannot depend on the classic wp-i18n
// script, so the strings are localised server-side and read from the island.
const i18n = config.i18n || {};

const { createElement: el } = window.wp.element;
const { useState, useEffect, useMemo, Fragment } = window.wp.element;
const { useSelect, useDispatch } = window.wp.data;

/**
 * Stable fallback for useSelect mappers. A `|| []` literal is a new array on
 * every store change, which makes the shallow-equality check fail and re-renders
 * the panel for every unrelated editor update while no term is assigned.
 */
const EMPTY_ARRAY = Object.freeze([]);
const { registerPlugin } = window.wp.plugins;
// wp.editor owns PluginDocumentSettingPanel since WordPress 6.6 (the plugin requires 6.7).
const { PluginDocumentSettingPanel } = window.wp.editor;
const { Button, CheckboxControl, Spinner } = window.wp.components;
const apiFetch = window.wp.apiFetch;
const { addQueryArgs } = window.wp.url;

// wp-editor and wp-html-entities are declared on the editor-deps handle, so both are
// loaded before this module runs. /wp/v2 returns entity-encoded term names
// ("Health &amp; Safety"); core's own taxonomy panel decodes them, so this
// replacement must too.
const { decodeEntities } = window.wp.htmlEntities;

/** Terms requested per REST page (the /wp/v2 maximum). */
const PER_PAGE = 100;

/** Upper bound on pages fetched, so a misbehaving endpoint cannot loop forever. */
const MAX_PAGES = 50;

/** Give up on a hung terms request after this long. */
const FETCH_DEADLINE_MS = 30000;

/**
 * Fetch every term of the taxonomy, paging through /wp/v2 until a short page.
 *
 * @param {AbortSignal} signal - Aborts the in-flight request.
 * @return {Promise<{terms: Array, truncated: boolean}>} The terms fetched, and
 *         whether MAX_PAGES ended the loop on a full page (more may exist).
 */
async function fetchAllTerms(signal) {
	const all = [];
	let truncated = false;
	for (let page = 1; page <= MAX_PAGES; page++) {
		const batch = await apiFetch({
			path: addQueryArgs('/wp/v2/' + restBase, {
				per_page: PER_PAGE,
				page,
				hide_empty: false,
				_fields: 'id,name,parent',
			}),
			signal,
		});
		all.push(...batch);
		if (batch.length < PER_PAGE) {
			break;
		}
		if (page === MAX_PAGES) {
			truncated = true;
		}
	}
	return { terms: all, truncated };
}

/**
 * Order terms depth-first under their parents, as the classic meta box's
 * wp_terms_checklist() does. A term whose parent is missing from the fetched set
 * (or that sits in a parent cycle) is treated as a root so it is never dropped.
 *
 * @param {Array} terms - Flat term list from /wp/v2.
 * @return {Array} Root nodes, each `{ term, children }`.
 */
function buildTermTree(terms) {
	const ids = new Set(terms.map((term) => term.id));
	const byParent = new Map();
	terms.forEach((term) => {
		const parentId = term.parent && ids.has(term.parent) ? term.parent : 0;
		if (!byParent.has(parentId)) {
			byParent.set(parentId, []);
		}
		byParent.get(parentId).push(term);
	});

	const seen = new Set();
	const build = (parentId) =>
		(byParent.get(parentId) || [])
			.filter((term) => !seen.has(term.id) && seen.add(term.id))
			.map((term) => ({ term, children: build(term.id) }));

	const roots = build(0);
	// Anything left unvisited is in a parent cycle: surface it as a root.
	terms.forEach((term) => {
		if (!seen.has(term.id)) {
			seen.add(term.id);
			roots.push({ term, children: build(term.id) });
		}
	});
	return roots;
}

/**
 * Custom Document Type Panel Component.
 */
function DocumentTypePanel() {
	const [terms, setTerms] = useState([]);
	const [loading, setLoading] = useState(true);
	const [failed, setFailed] = useState(false);
	const [truncated, setTruncated] = useState(false);
	const [attempt, setAttempt] = useState(0);

	// Get current post's assigned terms and post type.
	const { selectedTermIds, currentPostType } = useSelect((select) => {
		const editor = select('core/editor');
		return {
			selectedTermIds:
				editor.getEditedPostAttribute(taxonomySlug) || EMPTY_ARRAY,
			currentPostType: editor.getCurrentPostType(),
		};
	}, []);

	const { editPost } = useDispatch('core/editor');

	const termTree = useMemo(() => buildTermTree(terms), [terms]);

	// Fetch all terms on mount, and again on each retry. The request carries a
	// deadline and is aborted on unmount so a hung or stale response can never
	// leave the spinner up or write state into an unmounted panel.
	useEffect(() => {
		const controller = new AbortController();
		let cancelled = false;
		const timer = setTimeout(() => controller.abort(), FETCH_DEADLINE_MS);

		setLoading(true);
		setFailed(false);

		fetchAllTerms(controller.signal)
			.then((result) => {
				if (!cancelled) {
					setTerms(result.terms);
					setTruncated(result.truncated);
					setLoading(false);
				}
			})
			.catch(() => {
				// A failed load is NOT an empty taxonomy: say so, and offer a retry.
				if (!cancelled) {
					setFailed(true);
					setLoading(false);
				}
			})
			.finally(() => clearTimeout(timer));

		return () => {
			cancelled = true;
			clearTimeout(timer);
			controller.abort();
		};
	}, [attempt]);

	// Only render for our post type.
	if (currentPostType !== postType) {
		return null;
	}

	/**
	 * Toggle a term selection.
	 * @param {number}  termId  - Selected taxonomy term ID.
	 * @param {boolean} checked - Whether the term is checked.
	 */
	function onTermChange(termId, checked) {
		const newTermIds = checked
			? selectedTermIds.concat([termId])
			: selectedTermIds.filter((id) => id !== termId);
		editPost({ [taxonomySlug]: newTermIds });
	}

	// Build content.
	let content;
	if (loading) {
		content = el(Spinner);
	} else if (failed) {
		content = el(
			'div',
			null,
			el(
				'p',
				{ role: 'alert' },
				i18n.loadFailed || ''
			),
			el(
				Button,
				{
					variant: 'secondary',
					onClick: () => setAttempt((n) => n + 1),
				},
				i18n.retry || ''
			)
		);
	} else if (terms.length === 0) {
		content = el(
			'p',
			null,
			i18n.noTypesFound || ''
		);
	} else {
		const renderNodes = (nodes) =>
			nodes.map(({ term, children }) =>
				el(
					Fragment,
					{ key: term.id },
					el(CheckboxControl, {
						label: decodeEntities(term.name),
						checked: selectedTermIds.indexOf(term.id) !== -1,
						onChange: (checked) => onTermChange(term.id, checked),
					}),
					children.length > 0
						? el(
								'div',
								{
									className: 'dpma-document-type-list__children',
									role: 'group',
									'aria-label': decodeEntities(term.name),
								},
								renderNodes(children)
						  )
						: null
				)
			);
		content = el(
			'div',
			{ className: 'dpma-document-type-list' },
			renderNodes(termTree)
		);
	}

	return el(
		PluginDocumentSettingPanel,
		{
			name: 'dpma-document-type-panel',
			title: i18n.panelTitle || '',
			className: 'dpma-document-type-panel',
		},
		content,
		// The page cap cut the list short: say so rather than pass it off as complete.
		truncated && !loading && !failed
			? el(
					'p',
					{
						className:
							'description dpma-document-type-panel__incomplete',
					},
					i18n.listIncomplete || ''
			  )
			: null,
		el(
			'p',
			{ className: 'description dpma-document-type-panel__help' },
			i18n.manageTypesHelp || ''
		)
	);
}

/**
 * Initialise the panel after WP core scripts are ready.
 */
export function init() {
	// Without the taxonomy, its REST base and the document post type there is
	// nothing safe to mount, and the core panel stays in place.
	if (!taxonomySlug || !restBase || !postType) {
		return;
	}

	window.wp.domReady(() => {
		// Remove the default taxonomy panel for document_type.
		// removeEditorPanel() moved from core/edit-post to core/editor in
		// WP 6.5 (core/edit-post's copy is deprecated); plugin floor is WP 6.7.
		// See: developer.wordpress.org/block-editor/reference-guides/data/data-core-editor/#removeeditorpanel
		const editorStore = window.wp.data.dispatch('core/editor');
		if (editorStore && editorStore.removeEditorPanel) {
			editorStore.removeEditorPanel('taxonomy-panel-' + taxonomySlug);
		}

		// Register our custom panel.
		registerPlugin('dpma-document-type-panel', {
			render: DocumentTypePanel,
			icon: null,
		});
	});
}

// ES modules are implicitly deferred — DOM is ready when this runs.
init();
