/**
 * Governance panel for the Block Editor (document sidebar).
 *
 * R-03: the governance metadata a document depends on — Document Owner,
 * Confidentiality, Target Audience (roles), Portal order, Risk Rating, Review
 * Cycle, Next Review Date, Document Status (+ Superseded Date / Superseded By)
 * — used to live in the classic "Document Settings" and "Compliance & Status"
 * metaboxes. The block editor renders classic metaboxes in a bottom drawer
 * that is collapsed by default, so those fields were effectively hidden while
 * type / acknowledgement / version had sidebar panels. This panel is now their
 * block-editor home; the two classic boxes are classic-editor only
 * (`__back_compat_meta_box`).
 *
 * Values are REST-registered post meta (auth_callback `authorize_meta_write`,
 * registered sanitizers) written through the editor's entity store via
 * editPost(). The Target Audience is its own edit-context REST field,
 * `dpma_audience` (D-8: stored as terms, written through Audience_Store); the
 * `meta.dpma_audience` key stays only as a shim for other REST clients, and
 * is read here only when the server has no field. Portal order is the post's core `menu_order` (the document CPT
 * supports page-attributes). The server-side consequences of a governance
 * change — superseded cleanup, acknowledgement-audience coherence and FAQ
 * visibility propagation — are queued by the governance meta writes themselves
 * (Meta_Fields_Save_Trait::queue_visibility_mirror()) and run at
 * `wp_after_insert_post`, for this panel and for the classic POST save alike.
 *
 * Effective From + "Schedule this update" are set in the Version & Changelog
 * panel (FREE-L11, owner decision Q1): they travel with the REST save in its
 * `dpma_version_intent`. This panel's "Effective date & scheduling" button
 * opens that panel at the date field.
 *
 * A second panel, "Related documents", edits the document's ordered
 * related-document list (`_dpma_related_documents`, validated server-side by
 * Related_Documents). Nothing persists until the document is updated.
 *
 * WordPress core block-editor scripts (wp.*) are available as globals because
 * the PHP enqueue declares wp-plugins / wp-edit-post / wp-element etc. as
 * classic-script dependencies; they attach to window.wp at load.
 *
 * i18n: strings and option labels come from the PHP-emitted data island
 * (getConfig), NOT from the wp-i18n package — a Script Module cannot depend on
 * the wp-i18n classic script, so the strings are localised server-side.
 *
 * @module @dpma/governance-panel
 * @package
 */

import { getConfig } from 'dpma-config';
import {
	announceToScreenReader,
	fillTokens,
	formatPositional,
	pluralText,
} from 'dpma-utils';

const config = getConfig( 'dpma-governance-panel-config' );

/* The document post type is a runtime option (dpma_document_cpt). It comes from
   the one dpma-editor-context island; with no island nothing mounts, rather
   than the panel guessing a slug the site may not use. */
const POST_TYPE = getConfig( 'dpma-editor-context' ).postType || '';
const PLUGIN_NAME = 'dpma-governance-panel';
const PANEL_NAME = 'dpma-governance-panel';

/** Full editor-panel id of a PluginDocumentSettingPanel: `<plugin>/<panel>`. */
const PANEL_ID = PLUGIN_NAME + '/' + PANEL_NAME;

/** core/preferences flag: the panel has been opened by default once. */
const PREF_SCOPE = 'dpma';
const PREF_OPENED_ONCE = 'governancePanelOpenedOnce';

/** Editor-panel id of the Version & Changelog panel (version-panel.js). */
const VERSION_PANEL_ID = 'dpma-version-panel/dpma-version-panel';

/** DOM id of the Version panel's Effective from field (version-panel.js). */
const EFFECTIVE_FIELD_ID = 'dpma-version-effective-from';

/**
 * Strings supplied by PHP through the data island (config.i18n). There are no
 * English fallbacks here: the island ships every key (the English-fallback
 * guard's island-key parity proves it), so a missing key renders empty rather
 * than as a second, untranslatable copy.
 */
const I18N = config.i18n || {};

/* The Version & Changelog panel is enqueued only when versioning is on, so the
   note and button that point at it render only then (the server decides once,
   in print_governance_panel_config()). */
const VERSIONING_ENABLED = true === config.versioningEnabled;

const ROLE_LABELS =
	config.roles && 'object' === typeof config.roles ? config.roles : {};
const OWNER_TITLES = Array.isArray( config.ownerTitles )
	? config.ownerTitles
	: [];
const OWNER_SETTINGS_URL = config.ownerSettingsUrl || '';
const RISK_MATRIX =
	config.riskCycleMatrix && 'object' === typeof config.riskCycleMatrix
		? config.riskCycleMatrix
		: {};
const SUPERSEDE_CANDIDATES = Array.isArray( config.supersedeCandidates )
	? config.supersedeCandidates
	: [];
/** The stored Superseded By document when the candidate list lacks it ({value, label}). */
const SUPERSEDED_KNOWN = Array.isArray( config.supersededKnown )
	? config.supersededKnown
	: [];
/** Whether the candidate list was capped (a hint is shown under the select). */
const SUPERSEDE_TRUNCATED = true === config.supersedeTruncated;
/**
 * The Superseded By select's options. Every input is an island constant, so the
 * list is built once, not on each render. The stored link outside the candidate
 * cap comes first, then the candidates, so a stored value stays selectable.
 */
const SUPERSEDE_OPTIONS = Object.freeze(
	[ { label: I18N.supersededByPlaceholder, value: '' } ].concat(
		SUPERSEDED_KNOWN.concat( SUPERSEDE_CANDIDATES ).map( ( doc ) => ( {
			label: doc.label,
			value: String( doc.value ),
		} ) )
	)
);
const CONFIDENTIALITY_OPTIONS = Array.isArray( config.confidentialityOptions )
	? config.confidentialityOptions
	: [];
const RISK_OPTIONS = Array.isArray( config.riskOptions )
	? config.riskOptions
	: [];
const STATUS_OPTIONS = Array.isArray( config.statusOptions )
	? config.statusOptions
	: [];

/**
 * FREE-H3 — the confidentiality levels on which an empty Target Audience means
 * "editors only" (Visibility::FAIL_CLOSED_LEVELS). The fallback is the shipped
 * rule, so a missing island never reads as "every signed-in user".
 */
const FAIL_CLOSED_LEVELS = Array.isArray( config.failClosedLevels )
	? config.failClosedLevels
	: [ 'restricted', 'confidential' ];

/** core/notices id of the "editors only" save warning. */
const VISIBILITY_NOTICE_ID = 'dpma-visibility-editors-only';

/** Related documents panel. */
const RELATED_PANEL_NAME = 'dpma-related-documents';
const RELATED_MAX = Number( config.relatedMax ) > 0 ? Number( config.relatedMax ) : 25;
/** Titles for linked documents outside the candidate list ({value, label}). */
const RELATED_KNOWN = Array.isArray( config.relatedKnown )
	? config.relatedKnown
	: [];

/** Matches the registered default of `dpma_review_cycle`. */
const DEFAULT_REVIEW_CYCLE = 365;

/**
 * Review-cycle values that are still a default (a risk-matrix value or the
 * global 365), i.e. not hand-set. Only these are replaced by a risk-tier
 * suggestion — the same override-safe rule as the classic box (meta-fields.js).
 */
const CYCLE_DEFAULTS = Object.values( RISK_MATRIX )
	.map( Number )
	.concat( [ DEFAULT_REVIEW_CYCLE ] );

const { createElement: el, useEffect, useMemo, useRef, useState } =
	window.wp.element;
const { useSelect, useDispatch } = window.wp.data;

/**
 * Stable fallback for useSelect mappers. A `|| {}` literal is a new object on
 * every store change, which makes the shallow-equality check fail and re-renders
 * the panel for every unrelated editor update while the field is absent.
 */
const EMPTY_OBJECT = Object.freeze( {} );
const { registerPlugin } = window.wp.plugins;
const PluginDocumentSettingPanel =
	window.wp.editor?.PluginDocumentSettingPanel ||
	window.wp.editPost?.PluginDocumentSettingPanel;
const PluginPrePublishPanel =
	window.wp.editor?.PluginPrePublishPanel ||
	window.wp.editPost?.PluginPrePublishPanel;
const { Button, CheckboxControl, ComboboxControl, SelectControl, TextControl } =
	window.wp.components;

/**
 * A list of labels as the reader's locale writes it ("A, B, and C" in en-US).
 * The separators and the conjunction belong to the locale, not to this code, so
 * none are shipped as strings. `<html lang>` is WordPress's own locale tag; an
 * absent or invalid tag falls back to the browser default.
 *
 * @param {string[]} labels - Labels to join.
 * @return {string} Locale-formatted list.
 */
function joinRoleLabels( labels ) {
	const lang = document.documentElement.lang || undefined;
	try {
		return new Intl.ListFormat( lang, {
			style: 'long',
			type: 'conjunction',
		} ).format( labels );
	} catch ( e ) {
		// A malformed language tag throws RangeError: use the default locale.
		return new Intl.ListFormat( undefined, {
			style: 'long',
			type: 'conjunction',
		} ).format( labels );
	}
}

/**
 * FREE-H3 — who can open the document, by the rule the server applies
 * (Visibility::empty_audience_admits()): Public opens for everyone; with
 * Target Audience roles, those roles and editors; with none, every signed-in
 * user on Internal Use or Unclassified, and editors only on Restricted or
 * Confidential.
 *
 * @param {string}   level    - Edited `dpma_confidentiality` ('' = unclassified).
 * @param {string[]} audience - Edited Target Audience role keys.
 * @return {{text: string, editorsOnly: boolean}} Readout text and whether it is the warning case.
 */
function effectiveVisibility( level, audience ) {
	if ( 'public' === level ) {
		return { text: I18N.visibleEveryone, editorsOnly: false };
	}
	if ( audience.length ) {
		return {
			text: formatPositional(
				I18N.visibleRoles,
				joinRoleLabels( audience.map( ( slug ) => ROLE_LABELS[ slug ] || slug ) )
			),
			editorsOnly: false,
		};
	}
	if ( FAIL_CLOSED_LEVELS.includes( level ) ) {
		return { text: I18N.visibleEditorsOnly, editorsOnly: true };
	}
	return { text: I18N.visibleSignedIn, editorsOnly: false };
}

/**
 * The edited Target Audience: the `dpma_audience` REST field (edit context),
 * or the meta shim on an older server.
 *
 * @param {*}      audienceField - Edited `dpma_audience` field.
 * @param {Object} meta          - Edited post meta.
 * @return {string[]} Role keys.
 */
function editedAudience( audienceField, meta ) {
	if ( Array.isArray( audienceField ) ) {
		return audienceField;
	}
	return Array.isArray( meta.dpma_audience ) ? meta.dpma_audience : [];
}

/**
 * Toggle a value's membership in an array immutably.
 *
 * @param {Array}   arr   - Current array.
 * @param {string}  value - Value to add or remove.
 * @param {boolean} on    - True to add, false to remove.
 * @return {Array} New array.
 */
function toggleMembership( arr, value, on ) {
	const set = new Set( arr );
	if ( on ) {
		set.add( value );
	} else {
		set.delete( value );
	}
	return Array.from( set );
}

/**
 * Parse a whole number from number-input text, or null when the text is empty,
 * not a plain non-negative integer, or below `min`.
 *
 * @param {string} val - Raw input value.
 * @param {number} min - Smallest acceptable value.
 * @return {number|null} Parsed integer, or null.
 */
function parseCount( val, min ) {
	if ( ! /^\d+$/.test( String( val ).trim() ) ) {
		return null;
	}
	const n = parseInt( val, 10 );
	return n < min ? null : n;
}

/**
 * Whole-number input that keeps the typed text locally. The controlled
 * TextControl used to commit a sanitised value on every keystroke, so clearing
 * the field snapped it straight back to the default and the user could never
 * backspace and retype. Here an in-range value commits as it is typed; an
 * empty or out-of-range one is held as text only, and on blur it is settled:
 * above `max` clamps to `max`, anything else reverts to the committed value.
 *
 * @param {Object}   props          - Component props.
 * @param {number}   props.value    - Committed value.
 * @param {number}   props.min      - Smallest acceptable value.
 * @param {number}   [props.max]    - Largest acceptable value (unbounded when omitted).
 * @param {Function} props.onCommit - Called with each valid number.
 * @param {Object}   props.control  - Remaining TextControl props (label, help, ...).
 * @return {Object} Control element.
 */
function CountControl( { value, min, max, onCommit, ...control } ) {
	const [ text, setText ] = useState( String( value ) );
	const limit = undefined === max ? Infinity : max;

	// Re-sync when the committed value changes from elsewhere (risk-tier
	// suggestion, undo); a value the user is mid-way through typing that
	// already equals the committed one is left alone.
	useEffect( () => {
		setText( ( current ) =>
			parseCount( current, min ) === value ? current : String( value )
		);
	}, [ value, min ] );

	return el( TextControl, {
		...control,
		type: 'number',
		min,
		max,
		step: 1,
		value: text,
		onChange: ( val ) => {
			setText( val );
			const n = parseCount( val, min );
			if ( null !== n && n <= limit ) {
				onCommit( n );
			}
		},
		onBlur: () => {
			const n = parseCount( text, min );
			if ( null !== n && n > limit ) {
				setText( String( limit ) );
				onCommit( limit );
			} else if ( null === n ) {
				setText( String( value ) );
			}
		},
		__nextHasNoMarginBottom: true,
		__next40pxDefaultSize: true,
	} );
}

/**
 * Open the Version & Changelog panel and move keyboard focus to its Effective
 * from field, where the effective date and "Schedule this update" live
 * (FREE-L11). The panel's open state is the editor's own panel preference.
 */
function focusVersionScheduling() {
	const editorSelect = window.wp.data.select( 'core/editor' );
	const editorDispatch = window.wp.data.dispatch( 'core/editor' );
	if (
		editorSelect?.isEditorPanelOpened &&
		editorDispatch?.toggleEditorPanelOpened &&
		! editorSelect.isEditorPanelOpened( VERSION_PANEL_ID )
	) {
		editorDispatch.toggleEditorPanelOpened( VERSION_PANEL_ID );
	}

	// The field mounts once React has rendered the opened panel.
	window.requestAnimationFrame( () => {
		const field = document.getElementById( EFFECTIVE_FIELD_ID );
		// Missing (the panel did not mount) or disabled (the server says this
		// user may not set the date): focus() would do nothing, so say why.
		if ( ! field || field.disabled ) {
			if ( I18N.effectiveUnavailable ) {
				announceToScreenReader( I18N.effectiveUnavailable );
			}
			return;
		}
		const reduceMotion = window.matchMedia(
			'(prefers-reduced-motion: reduce)'
		).matches;
		field.scrollIntoView( {
			behavior: reduceMotion ? 'auto' : 'smooth',
			block: 'center',
		} );
		field.focus( { preventScroll: true } );
	} );
}

/**
 * Document Owner control: a select of the configured owner titles, with the
 * user assigned to the chosen title as help text. When no titles are
 * configured, explains where to add them (as the classic box did).
 *
 * C-01: the owner is an approval input. When the server says the current
 * user may not change it (`dpma_review_state.can_change_authority === false`)
 * the select is disabled with the reason as help — the server refuses the
 * change regardless (403 before the write).
 *
 * @param {Object}   props          - Component props.
 * @param {string}   props.value    - Stored owner title slug.
 * @param {Function} props.onChange - (slug) => void.
 * @param {boolean}  props.locked   - The current user may not change it.
 * @return {Object} Element tree.
 */
function OwnerControl( { value, onChange, locked } ) {
	if ( ! OWNER_TITLES.length ) {
		return el(
			'div',
			{ className: 'dpma-governance__field' },
			el(
				'p',
				{ className: 'dpma-governance__legend' },
				I18N.ownerLabel
			),
			el(
				'p',
				{ className: 'dpma-governance__subtle' },
				I18N.noOwnerTitles + ' ',
				OWNER_SETTINGS_URL
					? el( 'a', { href: OWNER_SETTINGS_URL }, I18N.addOwnerTitles )
					: null
			)
		);
	}

	const options = [ { label: I18N.ownerPlaceholder, value: '' } ].concat(
		OWNER_TITLES.map( ( title ) => ( {
			label: title.label,
			value: title.value,
		} ) )
	);

	// A stored title that is no longer configured stays visible (by slug)
	// rather than silently appearing unset.
	if ( value && ! OWNER_TITLES.some( ( title ) => title.value === value ) ) {
		options.push( { label: value, value } );
	}

	const selected = OWNER_TITLES.find( ( title ) => title.value === value );
	const assigned =
		selected && selected.assignee
			? formatPositional( I18N.ownerAssignedTo, selected.assignee )
			: '';
	const help = locked
		? [ assigned, I18N.ownerLocked ].filter( Boolean ).join( ' ' )
		: assigned || undefined;

	return el(
		'div',
		{ className: 'dpma-governance__field' },
		el( SelectControl, {
			label: I18N.ownerLabel,
			value: value || '',
			options,
			help,
			disabled: !! locked,
			onChange,
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
		} )
	);
}

/**
 * Governance sidebar panel component.
 *
 * @return {Object|null} Panel element, or null for other post types.
 */
function GovernancePanel() {
	const { postType, meta, audienceField, menuOrder, ownerLocked } = useSelect(
		( select ) => {
			const editor = select( 'core/editor' );
			const post = editor.getCurrentPost();
			const reviewState = ( post && post.dpma_review_state ) || null;
			return {
				postType: editor.getCurrentPostType(),
				meta: editor.getEditedPostAttribute( 'meta' ) || EMPTY_OBJECT,
				audienceField: editor.getEditedPostAttribute( 'dpma_audience' ),
				menuOrder: editor.getEditedPostAttribute( 'menu_order' ),
				// Absent (older server, no edit context) → not locked.
				ownerLocked:
					!! reviewState &&
					false === reviewState.can_change_authority,
			};
		},
		[]
	);

	const { editPost } = useDispatch( 'core/editor' );

	// OOS-55: the deleted-role slugs seen this session (a hook, so it sits
	// above the early return below).
	const seenDeletedRoles = useRef( new Set() );

	if ( postType !== POST_TYPE ) {
		return null;
	}

	const setMeta = ( key, value ) => editPost( { meta: { [ key ]: value } } );

	// The dpma_audience REST field (edit context). An older server without it
	// still has the meta key.
	const hasAudienceField = Array.isArray( audienceField );
	const audience = editedAudience( audienceField, meta );
	const setAudience = ( next ) =>
		hasAudienceField
			? editPost( { dpma_audience: next } )
			: setMeta( 'dpma_audience', next );
	const riskRating = meta.dpma_risk_rating || '';
	const reviewCycle = meta.dpma_review_cycle ?? DEFAULT_REVIEW_CYCLE;
	const status = meta.dpma_document_status || 'active';
	const supersededBy = Number( meta.dpma_superseded_by ) || 0;

	/**
	 * Risk change also seeds the review cycle from the risk matrix, but only
	 * while the cycle is still a default — a hand-set cycle is never
	 * overwritten.
	 *
	 * @param {string} value - New risk tier.
	 */
	const onRiskChange = ( value ) => {
		const edits = { dpma_risk_rating: value };
		const suggested = Number( RISK_MATRIX[ value ] || 0 );
		if ( suggested && CYCLE_DEFAULTS.includes( Number( reviewCycle ) ) ) {
			edits.dpma_review_cycle = suggested;
		}
		editPost( { meta: edits } );
	};

	const suggestedCycle = Number( RISK_MATRIX[ riskRating ] || 0 );

	const roleControls = Object.entries( ROLE_LABELS ).map(
		( [ slug, label ] ) =>
			el( CheckboxControl, {
				key: 'role-' + slug,
				label,
				checked: audience.includes( slug ),
				onChange: ( on ) =>
					setAudience( toggleMembership( audience, slug, on ) ),
				__nextHasNoMarginBottom: true,
			} )
	);

	// J8 — a role deleted from the site that the document still lists stays
	// shown, ticked, so the editor sees why the document is restricted and can
	// untick it. The server keeps it on save; it is never offered as a choice.
	// OOS-55 (as CR-JS-03): the row stays for the rest of the session once
	// seen, unticked, so unticking it does not unmount the checkbox that holds
	// keyboard focus (and the role can be ticked again). Slugs are only ever
	// added, in the order first seen; rendering is idempotent.
	audience.forEach( ( slug ) => {
		if ( ! Object.prototype.hasOwnProperty.call( ROLE_LABELS, slug ) ) {
			seenDeletedRoles.current.add( slug );
		}
	} );
	const deletedRoleControls = Array.from( seenDeletedRoles.current ).map(
		( slug ) =>
			el( CheckboxControl, {
				key: 'deleted-role-' + slug,
				label: formatPositional( I18N.deletedRole, slug ),
				checked: audience.includes( slug ),
				onChange: ( on ) =>
					setAudience( toggleMembership( audience, slug, on ) ),
				__nextHasNoMarginBottom: true,
			} )
	);

	const supersededFields =
		'superseded' === status
			? [
					el(
						'div',
						{ key: 'superseded-date', className: 'dpma-governance__field' },
						el( TextControl, {
							type: 'date',
							label: I18N.supersededDateLabel,
							value: meta.dpma_superseded_date || '',
							onChange: ( val ) =>
								setMeta( 'dpma_superseded_date', val ),
							__nextHasNoMarginBottom: true,
							__next40pxDefaultSize: true,
						} )
					),
					el(
						'div',
						{ key: 'superseded-by', className: 'dpma-governance__field' },
						el( SelectControl, {
							label: I18N.supersededByLabel,
							help:
								SUPERSEDE_TRUNCATED && I18N.supersededByTruncated
									? I18N.supersededByHelp +
									  ' ' +
									  I18N.supersededByTruncated
									: I18N.supersededByHelp,
							value: supersededBy ? String( supersededBy ) : '',
							options: SUPERSEDE_OPTIONS,
							onChange: ( val ) =>
								setMeta(
									'dpma_superseded_by',
									Number( val ) || 0
								),
							__nextHasNoMarginBottom: true,
							__next40pxDefaultSize: true,
						} )
					),
			  ]
			: [];

	const visibility = effectiveVisibility(
		meta.dpma_confidentiality || '',
		audience
	);

	const statusWarning =
		'superseded' === status && ! supersededBy
			? el(
					'p',
					{ className: 'dpma-governance__warning' },
					I18N.supersededNeedsReplacement
			  )
			: null;

	return el(
		PluginDocumentSettingPanel,
		{
			name: PANEL_NAME,
			title: I18N.panelTitle,
			className: 'dpma-governance-panel',
		},
		el( OwnerControl, {
			value: meta.dpma_document_owner || '',
			onChange: ( val ) => setMeta( 'dpma_document_owner', val ),
			locked: ownerLocked,
		} ),
		el(
			'div',
			{ className: 'dpma-governance__field' },
			el( SelectControl, {
				label: I18N.confidentialityLabel,
				help: I18N.confidentialityHelp,
				value: meta.dpma_confidentiality || '',
				options: CONFIDENTIALITY_OPTIONS,
				onChange: ( val ) => setMeta( 'dpma_confidentiality', val ),
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} )
		),
		el(
			'fieldset',
			{ className: 'dpma-governance__fieldset' },
			el(
				'legend',
				{ className: 'dpma-governance__legend' },
				I18N.audienceLabel
			),
			roleControls,
			deletedRoleControls
		),
		el(
			'p',
			{
				className: visibility.editorsOnly
					? 'dpma-governance__warning'
					: 'description',
				'aria-live': 'polite',
			},
			visibility.text
		),
		el(
			'div',
			{ className: 'dpma-governance__field' },
			el( SelectControl, {
				label: I18N.riskLabel,
				help: I18N.riskHelp,
				value: riskRating,
				options: RISK_OPTIONS,
				onChange: onRiskChange,
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} )
		),
		el(
			'div',
			{ className: 'dpma-governance__field' },
			el( CountControl, {
				min: 1,
				max: 3650,
				label: I18N.reviewCycleLabel,
				help: suggestedCycle
					? fillTokens(
							pluralText(
								I18N.riskCycleHintPlural,
								suggestedCycle,
								'',
								''
							),
							{ count: suggestedCycle }
					  )
					: undefined,
				value: Number( reviewCycle ),
				onCommit: ( n ) => setMeta( 'dpma_review_cycle', n ),
			} )
		),
		el(
			'div',
			{ className: 'dpma-governance__field' },
			el( TextControl, {
				type: 'date',
				label: I18N.nextReviewLabel,
				help: I18N.nextReviewHelp,
				value: meta.dpma_next_review_date || '',
				onChange: ( val ) => setMeta( 'dpma_next_review_date', val ),
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} )
		),
		el(
			'div',
			{ className: 'dpma-governance__field' },
			el( SelectControl, {
				label: I18N.statusLabel,
				help: I18N.statusHelp,
				value: status,
				options: STATUS_OPTIONS,
				onChange: ( val ) => setMeta( 'dpma_document_status', val ),
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} ),
			el( 'div', { 'aria-live': 'polite' }, statusWarning )
		),
		supersededFields,
		el(
			'div',
			{ className: 'dpma-governance__field' },
			el( CountControl, {
				min: 0,
				label: I18N.portalOrderLabel,
				help: I18N.portalOrderHelp,
				value: Number( menuOrder ?? 0 ),
				onCommit: ( n ) => editPost( { menu_order: n } ),
			} )
		),
		VERSIONING_ENABLED
			? el(
					'p',
					{ className: 'dpma-governance__subtle' },
					I18N.effectiveNote
			  )
			: null,
		VERSIONING_ENABLED
			? el(
					Button,
					{
						variant: 'secondary',
						className: 'dpma-governance__effective',
						onClick: focusVersionScheduling,
					},
					I18N.effectiveButton
			  )
			: null
	);
}

/**
 * Candidate documents by ID (published documents other than this one).
 *
 * @type {Map<number, string>}
 */
const RELATED_TITLES = new Map(
	SUPERSEDE_CANDIDATES.map( ( doc ) => [ Number( doc.value ), doc.label ] )
);

/**
 * Display title for a related document ID.
 *
 * @param {number} id - Document ID.
 * @return {string} Title, or the "Document #%d" fallback.
 */
function relatedTitle( id ) {
	if ( RELATED_TITLES.has( id ) ) {
		return RELATED_TITLES.get( id );
	}
	const known = RELATED_KNOWN.find( ( doc ) => Number( doc.value ) === id );
	return known && known.label ? known.label : formatPositional( I18N.relatedUnknown, id );
}

/**
 * Normalise a stored related-documents value to a list of positive integers.
 *
 * @param {*} value - Meta value from the editor store.
 * @return {number[]} IDs, in order.
 */
function relatedIds( value ) {
	return Array.isArray( value )
		? value.map( Number ).filter( ( id ) => id > 0 )
		: [];
}

/**
 * The one reducer for every addition from the panel's combobox: keep IDs that
 * are candidates, are not this document, are not already listed, up to the
 * maximum.
 *
 * @param {number[]} current  - Current list.
 * @param {Array}    proposed - Proposed IDs.
 * @param {number}   selfId   - This document's ID.
 * @return {{next: number[], added: number[]}} New list and the IDs added.
 */
function addRelated( current, proposed, selfId ) {
	const next = current.slice();
	const added = [];
	( Array.isArray( proposed ) ? proposed : [] ).forEach( ( raw ) => {
		const id = Number( raw );
		if (
			next.length < RELATED_MAX &&
			Number.isInteger( id ) &&
			id > 0 &&
			id !== selfId &&
			RELATED_TITLES.has( id ) &&
			! next.includes( id )
		) {
			next.push( id );
			added.push( id );
		}
	} );
	return { next, added };
}

/**
 * Related documents sidebar panel component.
 *
 * @return {Object|null} Panel element, or null for other post types.
 */
function RelatedDocumentsPanel() {
	// Select the stored value, not relatedIds() of it: that builds a new array
	// on every store change and would re-render the panel each time. Derive the
	// normalised list once per stored value instead.
	const { postType, postId, storedRelated } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const meta = editor.getEditedPostAttribute( 'meta' ) || EMPTY_OBJECT;
		return {
			postType: editor.getCurrentPostType(),
			postId: Number( editor.getCurrentPostId() ),
			storedRelated: meta._dpma_related_documents,
		};
	}, [] );
	const related = useMemo(
		() => relatedIds( storedRelated ),
		[ storedRelated ]
	);
	// The picker's choices: candidates not already related. A Set lookup, built
	// only when the related list changes (hooks stay above the early return).
	const options = useMemo( () => {
		const taken = new Set( related );
		return SUPERSEDE_CANDIDATES.filter(
			( doc ) => ! taken.has( Number( doc.value ) )
		).map( ( doc ) => ( { value: String( doc.value ), label: doc.label } ) );
	}, [ related ] );
	const { editPost } = useDispatch( 'core/editor' );
	const listRef = useRef( null );
	const fieldRef = useRef( null );
	// Index of the row a Remove click just took out, or -1. Removing unmounts
	// the focused button, so once the shorter list has rendered focus is put on
	// the Remove button now at that position (the last one if it was the last),
	// else on the add field.
	const removedIndexRef = useRef( -1 );

	useEffect( () => {
		const index = removedIndexRef.current;
		if ( index < 0 ) {
			return;
		}
		removedIndexRef.current = -1;
		const buttons = listRef.current
			? listRef.current.querySelectorAll( '.dpma-related-panel__remove' )
			: [];
		if ( buttons.length ) {
			buttons[ Math.min( index, buttons.length - 1 ) ].focus();
			return;
		}
		const input = fieldRef.current
			? fieldRef.current.querySelector( 'input' )
			: null;
		if ( input ) {
			input.focus();
		}
	}, [ related ] );

	if ( postType !== POST_TYPE ) {
		return null;
	}

	const setMeta = ( key, value ) => editPost( { meta: { [ key ]: value } } );
	const removeRelated = ( id, title ) => {
		removedIndexRef.current = related.indexOf( id );
		setMeta(
			'_dpma_related_documents',
			related.filter( ( other ) => other !== id )
		);
		if ( I18N.relatedRemoved ) {
			announceToScreenReader( formatPositional( I18N.relatedRemoved, title ) );
		}
	};
	const full = related.length >= RELATED_MAX;
	// The cap message wins; otherwise say when the candidate list was cut short.
	let relatedHelp;
	if ( full ) {
		relatedHelp = I18N.relatedMaxReached;
	} else if ( SUPERSEDE_TRUNCATED && I18N.relatedTruncated ) {
		relatedHelp = I18N.relatedTruncated;
	}

	const items = related.map( ( id ) => {
		const title = relatedTitle( id );
		return el(
			'li',
			{ key: 'related-' + id, className: 'dpma-related-panel__item' },
			el( 'span', { className: 'dpma-related-panel__title' }, title ),
			el(
				Button,
				{
					variant: 'link',
					isDestructive: true,
					className: 'dpma-related-panel__remove',
					'aria-label': formatPositional( I18N.relatedRemoveLabel, title ),
					onClick: () => removeRelated( id, title ),
				},
				I18N.relatedRemove
			)
		);
	} );

	return el(
		PluginDocumentSettingPanel,
		{
			name: RELATED_PANEL_NAME,
			title: I18N.relatedPanelTitle,
			className: 'dpma-related-panel',
		},
		el( 'p', { className: 'dpma-governance__subtle' }, I18N.relatedHelp ),
		items.length
			? el(
					'ol',
					{ className: 'dpma-related-panel__list', ref: listRef },
					items
			  )
			: el( 'p', { className: 'dpma-governance__subtle' }, I18N.relatedEmpty ),
		el(
			'div',
			{ className: 'dpma-governance__field', ref: fieldRef },
			el( ComboboxControl, {
				label: I18N.relatedAddLabel,
				value: null,
				options,
				disabled: full,
				help: relatedHelp,
				onChange: ( val ) => {
					if ( ! val ) {
						return;
					}
					const { next, added } = addRelated( related, [ val ], postId );
					if ( added.length ) {
						setMeta( '_dpma_related_documents', next );
						if ( I18N.relatedAdded ) {
							announceToScreenReader(
								formatPositional(
									I18N.relatedAdded,
									relatedTitle( added[ 0 ] )
								)
							);
						}
					}
				},
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} )
		)
	);
}

/**
 * FREE-H3 — warn, never block, when a Restricted or Confidential document has
 * no Target Audience: a pre-publish panel before the first publish, and an
 * editor notice after each save while it stays that way (removed once a
 * Target Audience is set or the level changes).
 *
 * @return {Object|null} Pre-publish panel, or null.
 */
function VisibilityGuard() {
	const { postType, editorsOnly, saving } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const meta = editor.getEditedPostAttribute( 'meta' ) || EMPTY_OBJECT;
		return {
			postType: editor.getCurrentPostType(),
			editorsOnly: effectiveVisibility(
				meta.dpma_confidentiality || '',
				editedAudience(
					editor.getEditedPostAttribute( 'dpma_audience' ),
					meta
				)
			).editorsOnly,
			saving: editor.isSavingPost() && ! editor.isAutosavingPost(),
		};
	}, [] );
	const notices = useDispatch( 'core/notices' );
	const wasSaving = useRef( false );

	useEffect( () => {
		if ( postType !== POST_TYPE || ! notices ) {
			return;
		}
		if ( ! editorsOnly ) {
			notices.removeNotice( VISIBILITY_NOTICE_ID );
		} else if ( wasSaving.current && ! saving ) {
			notices.createWarningNotice( I18N.visibilitySaveWarning, {
				id: VISIBILITY_NOTICE_ID,
				isDismissible: true,
			} );
		}
		wasSaving.current = saving;
	}, [ postType, editorsOnly, saving, notices ] );

	if ( postType !== POST_TYPE || ! editorsOnly || ! PluginPrePublishPanel ) {
		return null;
	}
	return el(
		PluginPrePublishPanel,
		{
			title: I18N.visibilityPrePublishTitle,
			initialOpen: true,
			className: 'dpma-visibility-prepublish',
		},
		el(
			'p',
			{ className: 'dpma-governance__warning' },
			I18N.visibilitySaveWarning
		)
	);
}

/**
 * Both document sidebar panels, from one plugin render.
 *
 * @return {Object} Element tree.
 */
function DocumentPanels() {
	return el(
		window.wp.element.Fragment,
		null,
		el( GovernancePanel ),
		el( RelatedDocumentsPanel ),
		el( VisibilityGuard )
	);
}

/**
 * Open the panel the first time this user sees it, then respect their
 * choice: the "opened once" flag lives in the persisted core/preferences
 * store, so a user who later collapses the panel is not overridden.
 */
function openPanelOnce() {
	const prefsSelect = window.wp.data.select( 'core/preferences' );
	const prefsDispatch = window.wp.data.dispatch( 'core/preferences' );
	const editorSelect = window.wp.data.select( 'core/editor' );
	const editorDispatch = window.wp.data.dispatch( 'core/editor' );

	if (
		! prefsSelect ||
		! prefsDispatch ||
		! editorSelect?.isEditorPanelOpened ||
		! editorDispatch?.toggleEditorPanelOpened
	) {
		return;
	}

	if ( prefsSelect.get( PREF_SCOPE, PREF_OPENED_ONCE ) ) {
		return;
	}

	if ( ! editorSelect.isEditorPanelOpened( PANEL_ID ) ) {
		editorDispatch.toggleEditorPanelOpened( PANEL_ID );
	}
	prefsDispatch.set( PREF_SCOPE, PREF_OPENED_ONCE, true );
}

/**
 * Initialise the panel after WP core scripts are ready.
 */
export function init() {
	window.wp.domReady( () => {
		registerPlugin( PLUGIN_NAME, {
			render: DocumentPanels,
			icon: null,
		} );
		openPanelOnce();
	} );
}

// ES modules are implicitly deferred — DOM is ready when this runs.
init();
