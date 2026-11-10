/**
 * Acknowledgement panel for the Block Editor (document sidebar).
 *
 * Surfaces the single most important per-document governance decision —
 * "Require acknowledgement" — in the always-visible editor Settings sidebar,
 * alongside Document Type and audience. Previously this toggle lived only in
 * the classic "Acknowledgement Settings" metabox at the bottom of the editor
 * (inside the default-collapsed Meta Boxes panel), where a first-time user
 * could easily miss it and publish a policy that silently requires no
 * acknowledgement — defeating the core purpose of the plugin (first-run R-1).
 *
 * F-UXR-02 Stage 2b makes the panel the EDITABLE home for acknowledgement
 * governance. When acknowledgement is ON it renders:
 *   - completeness warnings (aria-live): "no audience", "quiz on / no questions",
 *     "period schedule missing" (the document's schedule was deleted);
 *   - WHO must acknowledge — target roles + target user lists (editable
 *     checkboxes) plus a "Must acknowledge: …" summary, and (FREE-H3) a
 *     coverage warning when people who must acknowledge cannot open the
 *     document: only the Target Audience grants visibility;
 *   - TIMING — expiry mode (rolling days / annual date / period schedule) with
 *     the matching renewal-days / MM-DD-date / schedule control (editable);
 *   - CONTENT & QUIZ — a status of the statement + comprehension quiz with an
 *     "Edit content & quiz" button that opens the Acknowledgement content &
 *     quiz modal (ack-content-modal.js, FREE-L11).
 *
 * Governance meta (`dpma_ack_required`, `dpma_ack_target_user_lists`,
 * `dpma_ack_renewal_days`, `dpma_ack_expiry_type/date/schedule`) is
 * REST-registered post meta written here via editPost(); the target roles are
 * their own edit-context REST field, `dpma_ack_roles` (D-8: stored as terms,
 * written through Ack_Role_Store), with `meta.dpma_ack_target_roles` kept only
 * as a shim for other REST clients and read here only when the server has no
 * field. The classic metabox no longer renders or saves any of it. The
 * R2 default-audience fallback runs server-side in
 * Meta_Fields_Save_Trait::sync_ack_audience() (rest_after_insert + metabox POST),
 * so it holds regardless of which surface changed the data (the FR-F1 union of
 * the ack roles into the Target Audience is retired, FREE-H3 D-3). The authoring
 * CONTENT (intro, statement, quiz) is edited in the modal over REST too
 * (FREE-L11); the classic "Acknowledgement Content & Comprehension" box is
 * classic-editor only.
 *
 * WordPress core block-editor scripts (wp.*) are available as globals because
 * the PHP enqueue declares wp-plugins / wp-edit-post / wp-element etc. as
 * classic-script dependencies; they attach to window.wp at load.
 *
 * i18n: strings come from the PHP-emitted data island (getConfig), NOT from
 * the wp-i18n package — a Script Module cannot depend on the wp-i18n classic
 * script, so the strings are localised server-side.
 *
 * @module @dpma/acknowledgement-panel
 * @package
 */

import { getConfig } from 'dpma-config';
import { formatPositional, pluralText, runExclusive } from 'dpma-utils';

/* The document post type is a runtime option (dpma_document_cpt). It comes from
   the one dpma-editor-context island; with no island nothing mounts, rather
   than the panel guessing a slug the site may not use. */
const POST_TYPE = getConfig( 'dpma-editor-context' ).postType || '';
const META_KEY = 'dpma_ack_required';

const config = getConfig( 'dpma-acknowledgement-panel-config' );

/* Every string comes from the PHP-emitted island (config.i18n); a key the
   island does not ship reads as undefined, never as English baked in here. */
const I18N = config.i18n || {};

/* The question count needs the locale's own plural form, so PHP ships a table
   (Plural_Forms::table) rather than a string. */
const COMPREHENSION_ON = I18N.comprehensionOn;

const ROLE_LABELS = config.roles || {};
const USER_LIST_LABELS = config.userLists || {};
/* True when the server's list cap left user lists out of USER_LIST_LABELS; the
   lists section then says so (F-S39-04) instead of looking complete. */
const USER_LISTS_TRUNCATED = true === config.userListsTruncated;
/**
 * F-S19-01 (D0070) — the document's stored user lists that are not published,
 * keyed by id: { title, status: 'trash'|'unpublished' }. Only a published list
 * binds the acknowledgement audience; these stay on the document (so publishing
 * the list again restores its members) and the panel says they do not count.
 */
const UNPUBLISHED_LISTS = new Map(
	( Array.isArray( config.userListsUnpublished )
		? config.userListsUnpublished
		: []
	).map( ( list ) => [
		Number( list.id ),
		{
			title: String( list.title ),
			status: 'trash' === list.status ? 'trash' : 'unpublished',
		},
	] )
);

/**
 * The selected user lists that count toward the audience: only a published list
 * binds (F-S19-01), and every stored published list is in USER_LIST_LABELS (the
 * server includes the document's own lists even when its cap cut the rest). A
 * list absent from the labels is unpublished, trashed or permanently deleted
 * and binds no one, which is the server's rule (CR-JS-06).
 *
 * @param {number[]} targetLists - Selected user-list ids.
 * @return {number[]} The ids that bind the audience.
 */
function bindingLists( targetLists ) {
	return targetLists.filter( ( id ) =>
		Object.prototype.hasOwnProperty.call( USER_LIST_LABELS, String( id ) )
	);
}

/**
 * The site's expiry schedules, in settings order: [{ id, name }] (F-S1-18).
 * `id` is the schedule's stable id, which is what `dpma_ack_expiry_schedule`
 * stores; it never changes and a deleted schedule's id is never reused.
 */
const SCHEDULES = Array.isArray( config.schedules )
	? config.schedules.map( ( s ) => ( {
			id: Number( s.id ),
			name: String( s.name ),
	  } ) )
	: [];

/**
 * Whether a stored schedule id names an existing schedule.
 *
 * @param {*} value - Stored `dpma_ack_expiry_schedule` value.
 * @return {boolean} True when a schedule has that id.
 */
function scheduleExists( value ) {
	const id = Number( value );
	return SCHEDULES.some( ( s ) => s.id === id );
}

/**
 * Site-wide default ack target roles (F-1). Meta_Fields_Save_Trait::sync_ack_audience()
 * assigns these roles on save when a document has neither ack roles nor ack
 * user lists set, so the panel must treat them as an audience too — otherwise
 * it warns "No audience set" about a document that WILL have one once saved.
 */
const DEFAULT_ACK_ROLES = Array.isArray( config.defaultAckRoles )
	? config.defaultAckRoles
	: [];

/**
 * FREE-H3 — the confidentiality levels on which an empty Target Audience means
 * "editors only" (Visibility::FAIL_CLOSED_LEVELS). The fallback is the shipped
 * rule, so a missing island never reads as "every signed-in user".
 */
const FAIL_CLOSED_LEVELS = Array.isArray( config.failClosedLevels )
	? config.failClosedLevels
	: [ 'restricted', 'confidential' ];

/**
 * NV-1: version-approval discoverability state, shipped by PHP only when the
 * current user can act on it (current_user_can( 'manage_options' )) — see
 * class-cpt-manager.php. Null for a non-admin, so the sidebar panel below
 * renders nothing rather than a disabled prompt.
 */
const VERSION_APPROVAL =
	config.versionApproval && 'object' === typeof config.versionApproval
		? config.versionApproval
		: null;

/**
 * Whether the acknowledgement system is on, as decided by PHP
 * (`dpma_enable_ack_system`, the same option that registers the classic
 * acknowledgement box — see class-cpt-manager.php). When it is off PHP still loads
 * this module for the version-approval prompt above, but the acknowledgement
 * panel must not render: it would offer settings that nothing honours. An
 * island without the key (an older cached page) counts as on.
 */
const ACK_ENABLED = false !== config.ackEnabled;

/**
 * The content & quiz modal is a separate module that most editor sessions never
 * open, so it loads on the first click on "Edit content & quiz" instead of with
 * the panel. One shared promise: a second call during the fetch joins it, and a
 * failed fetch is dropped so the next click retries.
 */
let modalPromise = null;

/**
 * Load the content & quiz modal module once.
 *
 * @return {Promise<{AckContentModal: Function}>} The modal module.
 */
function loadModal() {
	if ( ! modalPromise ) {
		modalPromise = import( 'dpma-ack-content-modal' ).catch( ( err ) => {
			modalPromise = null;
			throw err;
		} );
	}
	return modalPromise;
}

/**
 * The site's default pass mark (0 = none shipped), read once from the modal's
 * island. Read here, not imported from the modal, so the modal stays lazy.
 */
let defaultPassingPct = null;

/**
 * @return {number} The site default pass mark, or 0.
 */
function getDefaultPassingPct() {
	if ( null === defaultPassingPct ) {
		defaultPassingPct =
			Number(
				getConfig( 'dpma-ack-content-modal-config' ).defaultPassingPct
			) || 0;
	}
	return defaultPassingPct;
}

const { createElement: el, useEffect, useRef, useState } = window.wp.element;
const { useSelect, useDispatch } = window.wp.data;

/**
 * Stable fallbacks for useSelect mappers. A `|| {}` literal is a new object on
 * every store change, which makes the shallow-equality check fail and re-renders
 * the panel for every unrelated editor update while the field is absent.
 */
const EMPTY_OBJECT = Object.freeze( {} );
const { registerPlugin } = window.wp.plugins;
const PluginDocumentSettingPanel =
	window.wp.editor?.PluginDocumentSettingPanel ||
	window.wp.editPost?.PluginDocumentSettingPanel;
const {
	ToggleControl,
	Button,
	CheckboxControl,
	RadioControl,
	SelectControl,
	TextControl,
} = window.wp.components;

/**
 * Build the completeness-warning nodes for the aria-live region.
 *
 * @param {Object}  audience             - Audience shape.
 * @param {boolean} audience.hasAudience - Whether any role/list is targeted.
 * @param {Object}  summary              - Content summary (contentSummary()).
 * @return {Array} Array of warning elements (possibly empty).
 */
function buildWarnings( audience, summary ) {
	const warnings = [];

	if ( ! audience.hasAudience ) {
		warnings.push(
			el(
				'p',
				{
					key: 'no-audience',
					className: 'dpma-ack-dash__warning',
				},
				I18N.warnNoAudience
			)
		);
	}

	if ( summary.quiz_enabled && Number( summary.quiz_count ) === 0 ) {
		warnings.push(
			el(
				'p',
				{
					key: 'quiz-empty',
					className: 'dpma-ack-dash__warning',
				},
				I18N.warnQuizNoQuestions
			)
		);
	}

	return warnings;
}

/**
 * Toggle a value's membership in an array immutably.
 *
 * @param {Array}         arr   - Current array.
 * @param {string|number} value - Value to add or remove.
 * @param {boolean}       on    - True to add, false to remove.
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
 * The "Must acknowledge: …" summary of the selected acknowledgement audience.
 * It names who must ACKNOWLEDGE; who can open the document is the Target
 * Audience (governance panel), which this audience does not widen.
 *
 * @param {string[]} roleLabels - Selected role display names.
 * @param {string[]} listLabels - Selected user-list display names.
 * @return {string|null} The note text, or null when no audience is set.
 */
function mustAcknowledgeText( roleLabels, listLabels ) {
	const roleStr = roleLabels.join( ', ' );
	const listStr = listLabels.join( ', ' );
	if ( ! roleStr && ! listStr ) {
		return null;
	}
	if ( roleStr && listStr ) {
		return formatPositional(
			pluralText( I18N.mustAcknowledgeWithLists, listLabels.length, '', '' ),
			roleStr,
			listStr
		);
	}
	return formatPositional( I18N.mustAcknowledge || '', roleStr || listStr );
}

/**
 * FREE-H3 — the coverage warnings: who must acknowledge but cannot open the
 * document, by the rule the server applies (Visibility::empty_audience_admits()).
 * User lists cannot be resolved here, so their coverage is stated by role.
 *
 * @param {Object}   args             - Inputs.
 * @param {string}   args.level       - Edited `dpma_confidentiality`.
 * @param {string[]} args.viewers     - Edited Target Audience role keys.
 * @param {string[]} args.ackRoles    - Roles that must acknowledge (explicit or the site default).
 * @param {number[]} args.targetLists - Selected user lists.
 * @return {Object[]} Warning nodes.
 */
function coverageWarningNodes( { level, viewers, ackRoles, targetLists } ) {
	if ( 'public' === level || ( ! ackRoles.length && ! targetLists.length ) ) {
		return [];
	}
	if ( ! viewers.length ) {
		return FAIL_CLOSED_LEVELS.includes( level )
			? [
					el(
						'p',
						{ key: 'coverage', className: 'dpma-ack-dash__warning' },
						I18N.coverageNobody
					),
			  ]
			: [];
	}
	const nodes = [];
	const missing = ackRoles.filter( ( slug ) => ! viewers.includes( slug ) );
	if ( missing.length ) {
		nodes.push(
			el(
				'p',
				{ key: 'coverage', className: 'dpma-ack-dash__warning' },
				formatPositional(
					I18N.coverageMissing || '',
					missing.map( ( slug ) => ROLE_LABELS[ slug ] || slug ).join( ', ' )
				)
			)
		);
	}
	if ( targetLists.length ) {
		nodes.push(
			el(
				'p',
				{ key: 'coverage-lists', className: 'dpma-ack-dash__note' },
				I18N.coverageLists
			)
		);
	}
	return nodes;
}

/**
 * Read the explicit audience (target roles + user lists) from the edited post.
 *
 * @param {Object}     meta     - Edited post meta.
 * @param {string[]|*} ackRoles - Edited `dpma_ack_roles` field (not an array when the server has none).
 * @return {{targetRoles: string[], targetLists: number[]}} Normalised audience.
 */
function getAudience( meta, ackRoles ) {
	let targetRoles = [];
	if ( Array.isArray( ackRoles ) ) {
		targetRoles = ackRoles;
	} else if ( Array.isArray( meta.dpma_ack_target_roles ) ) {
		targetRoles = meta.dpma_ack_target_roles;
	}
	return {
		targetRoles,
		targetLists: Array.isArray( meta.dpma_ack_target_user_lists )
			? meta.dpma_ack_target_user_lists.map( Number )
			: [],
	};
}

/**
 * Build the completeness-warning nodes for the sidebar's aria-live region.
 *
 * F-1: an empty-meta document still gets an audience on save via the
 * site-wide default roles (Meta_Fields_Save_Trait::sync_ack_audience()), so the
 * panel counts that inherited default as "has an audience" rather than warning
 * about a document that will not actually go unread.
 *
 * @param {Object}     meta     - Edited post meta.
 * @param {string[]|*} ackRoles - Edited `dpma_ack_roles` field.
 * @param {Object}     summary  - Content summary (contentSummary()).
 * @param {string[]}   viewers  - Edited Target Audience role keys (FREE-H3 coverage).
 * @return {Array} Warning/note elements (possibly empty).
 */
function buildWarningNodes( meta, ackRoles, summary, viewers ) {
	const { targetRoles, targetLists } = getAudience( meta, ackRoles );
	const countedLists = bindingLists( targetLists );
	/* The save path's default (sync_ack_audience()) applies only when NO list is
	   stored, so an unpublished list still keeps the default off; it just binds
	   no one, which the no-audience warning then says (F-S19-01). */
	const hasExplicitAudience =
		targetRoles.length > 0 || targetLists.length > 0;
	const usesDefaultAudience =
		! hasExplicitAudience && DEFAULT_ACK_ROLES.length > 0;
	const hasAudience =
		targetRoles.length > 0 ||
		countedLists.length > 0 ||
		usesDefaultAudience;

	const warningNodes = buildWarnings( { hasAudience }, summary );
	targetLists.forEach( ( id ) => {
		const list = UNPUBLISHED_LISTS.get( id );
		if ( list ) {
			warningNodes.push(
				el(
					'p',
					{
						key: 'list-unpublished-' + id,
						className: 'dpma-ack-dash__warning',
					},
					formatPositional(
						( 'trash' === list.status
							? I18N.warnListTrashed
							: I18N.warnListUnpublished ) || '',
						list.title
					)
				)
			);
		}
	} );
	/* F-S1-18: a document whose schedule was deleted keeps the deleted id; the
	   server falls back to rolling days for it, so say so instead of showing
	   another schedule as selected. */
	if (
		'schedule' === meta.dpma_ack_expiry_type &&
		! scheduleExists( meta.dpma_ack_expiry_schedule ?? 0 )
	) {
		warningNodes.push(
			el(
				'p',
				{
					key: 'schedule-missing',
					className: 'dpma-ack-dash__warning',
				},
				I18N.warnScheduleMissing
			)
		);
	}
	if ( usesDefaultAudience ) {
		warningNodes.push(
			el(
				'p',
				{
					key: 'default-audience',
					className: 'dpma-ack-dash__note',
				},
				formatPositional(
					I18N.defaultAudienceApplies || '',
					DEFAULT_ACK_ROLES.map(
						( slug ) => ROLE_LABELS[ slug ] || slug
					).join( ', ' )
				)
			)
		);
	}
	return warningNodes.concat(
		coverageWarningNodes( {
			level: meta.dpma_confidentiality || '',
			viewers,
			ackRoles: usesDefaultAudience ? DEFAULT_ACK_ROLES : targetRoles,
			targetLists: countedLists,
		} )
	);
}

const MAX_RENEWAL_DAYS = 3650;
const EXPIRY_DATE_PATTERN = /^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/;

/**
 * Whether text is a real calendar date in MM-DD form.
 *
 * The pattern checks the shape; the Date.UTC round-trip rejects days the month
 * does not have (02-31, 04-31). The year is a leap year so 02-29 stays valid.
 *
 * @param {string} text - Raw input text.
 * @return {boolean} True for a real MM-DD date.
 */
function isValidExpiryDate( text ) {
	if ( ! EXPIRY_DATE_PATTERN.test( text ) ) {
		return false;
	}
	const month = parseInt( text.slice( 0, 2 ), 10 );
	const day = parseInt( text.slice( 3, 5 ), 10 );
	return new Date( Date.UTC( 2024, month - 1, day ) ).getUTCDate() === day;
}

/**
 * Parse renewal-days text into a valid whole number of days, or null.
 *
 * @param {string} text - Raw input text.
 * @return {number|null} Days (1-3650), or null when the text is not valid.
 */
function parseRenewalDays( text ) {
	if ( ! /^\d+$/.test( text.trim() ) ) {
		return null;
	}
	const n = parseInt( text, 10 );
	return n >= 1 && n <= MAX_RENEWAL_DAYS ? n : null;
}

/**
 * Hold the editor's save while a timing field holds text it cannot commit.
 *
 * The timing controls keep invalid text locally and never write it to post meta,
 * so without this the editor would save the OLD value while the field still
 * shows the rejected one. The lock is released when the text becomes valid and
 * when the control unmounts (expiry mode switched, acknowledgement turned off).
 * `lockPostSaving` also blocks Save draft: that is core's semantics for it.
 *
 * @param {string}  lockName - Lock id, unique per control.
 * @param {boolean} invalid  - Whether the control holds invalid text.
 */
function useSaveLockWhileInvalid( lockName, invalid ) {
	const { lockPostSaving, unlockPostSaving } = useDispatch( 'core/editor' );
	useEffect( () => {
		if ( invalid ) {
			lockPostSaving( lockName );
		} else {
			unlockPostSaving( lockName );
		}
		return () => unlockPostSaving( lockName );
	}, [ invalid, lockName, lockPostSaving, unlockPostSaving ] );
}

/**
 * Renewal-days input. Keeps the typed text locally and commits to post meta
 * only values that pass validation, so an in-progress edit (cleared field,
 * "-5") is neither coerced by the server nor silently rewritten under the
 * cursor. An invalid value is flagged with aria-invalid and an error message.
 *
 * @param {Object}   props          - Component props.
 * @param {number}   props.value    - Committed meta value.
 * @param {Function} props.onCommit - Called with a valid number of days.
 * @return {Object} Control element.
 */
function RenewalDaysControl( { value, onCommit } ) {
	const [ text, setText ] = useState( String( value ) );

	// Re-sync when the committed value changes from elsewhere (e.g. undo).
	useEffect( () => {
		setText( ( current ) =>
			parseRenewalDays( current ) === value ? current : String( value )
		);
	}, [ value ] );

	const invalid = parseRenewalDays( text ) === null;
	useSaveLockWhileInvalid( 'dpma-ack-renewal', invalid );

	return el( TextControl, {
		type: 'number',
		min: 1,
		max: MAX_RENEWAL_DAYS,
		label: I18N.renewalLabel,
		help: invalid ? I18N.renewalInvalid : undefined,
		'aria-invalid': invalid ? 'true' : undefined,
		value: text,
		onChange: ( val ) => {
			setText( val );
			const n = parseRenewalDays( val );
			if ( n !== null ) {
				onCommit( n );
			}
		},
		__nextHasNoMarginBottom: true,
		__next40pxDefaultSize: true,
	} );
}

/**
 * Annual expiry date (MM-DD) input. Same local-text / commit-when-valid
 * contract as RenewalDaysControl; an empty field commits '' (no date set).
 *
 * @param {Object}   props          - Component props.
 * @param {string}   props.value    - Committed meta value.
 * @param {Function} props.onCommit - Called with a valid MM-DD string or ''.
 * @return {Object} Control element.
 */
function ExpiryDateControl( { value, onCommit } ) {
	const [ text, setText ] = useState( value );

	// Re-sync when the committed value changes from elsewhere (e.g. undo).
	useEffect( () => {
		setText( value );
	}, [ value ] );

	const invalid = '' !== text && ! isValidExpiryDate( text );
	useSaveLockWhileInvalid( 'dpma-ack-expiry-date', invalid );

	return el( TextControl, {
		label: I18N.expiryDateLabel,
		help: invalid ? I18N.expiryDateInvalid : I18N.expiryDateHelp,
		placeholder: I18N.expiryDatePlaceholder,
		'aria-invalid': invalid ? 'true' : undefined,
		value: text,
		onChange: ( val ) => {
			setText( val );
			if ( '' === val || isValidExpiryDate( val ) ) {
				onCommit( val );
			}
		},
		__nextHasNoMarginBottom: true,
		__next40pxDefaultSize: true,
	} );
}

/**
 * Editable governance controls + status, rendered below the toggle when ack is
 * required. WHO (roles/lists) and TIMING (expiry mode + field) write REST meta
 * via setMeta; CONTENT & QUIZ is a status of the edited content with the
 * button that opens the content & quiz modal.
 *
 * @param {Object}     props               - Component props.
 * @param {Object}     props.meta          - Edited post meta.
 * @param {string[]|*} props.ackRoles      - Edited `dpma_ack_roles` field.
 * @param {Object}     props.summary       - Content summary (edited state, see contentSummary()).
 * @param {Function}   props.setMeta       - (key, value) => void; writes one meta key.
 * @param {Function}   props.setAckRoles   - (roles) => void; writes the target roles.
 * @param {Function}   props.onEditContent - Click handler: opens the content & quiz modal.
 * @return {Object} Governance element tree.
 */
function AckGovernance( {
	meta,
	ackRoles,
	summary,
	setMeta,
	setAckRoles,
	onEditContent,
} ) {
	const { targetRoles, targetLists } = getAudience( meta, ackRoles );

	const roleEntries = Object.entries( ROLE_LABELS );
	const listEntries = Object.entries( USER_LIST_LABELS );

	// --- WHO must acknowledge (editable) -----------------------------------
	const roleControls = roleEntries.map( ( [ slug, label ] ) =>
		el( CheckboxControl, {
			key: 'role-' + slug,
			label,
			checked: targetRoles.includes( slug ),
			onChange: ( on ) =>
				setAckRoles( toggleMembership( targetRoles, slug, on ) ),
			__nextHasNoMarginBottom: true,
		} )
	);

	// J8 — a role deleted from the site that the document still targets stays
	// shown, ticked, so it can be seen and unticked. The server keeps it on
	// save; it is never offered as a choice. OOS-55 (as CR-JS-03): the row
	// stays for the rest of the session once seen, unticked, so unticking it
	// does not unmount the checkbox that holds keyboard focus (and the role
	// can be ticked again). Slugs are only ever added, in the order first
	// seen; rendering is idempotent.
	const seenDeletedRoles = useRef( new Set() );
	targetRoles.forEach( ( slug ) => {
		if ( ! Object.prototype.hasOwnProperty.call( ROLE_LABELS, slug ) ) {
			seenDeletedRoles.current.add( slug );
		}
	} );
	const deletedRoleControls = Array.from( seenDeletedRoles.current ).map(
		( slug ) =>
			el( CheckboxControl, {
				key: 'deleted-role-' + slug,
				label: formatPositional( I18N.deletedRole || '', slug ),
				checked: targetRoles.includes( slug ),
				onChange: ( on ) =>
					setAckRoles( toggleMembership( targetRoles, slug, on ) ),
				__nextHasNoMarginBottom: true,
			} )
	);

	// F-S19-01 — a selected list that is not published stays shown, ticked, so it
	// can be seen and unticked; it is kept on save and never offered as a choice.
	// CR-JS-03: the row stays for the rest of the session once seen, unticked,
	// so unticking it does not unmount the checkbox that holds keyboard focus
	// (and the list can be ticked again). Ids are only ever added, in the order
	// first seen; rendering is idempotent.
	const seenUnpublishedLists = useRef( new Set() );
	targetLists.forEach( ( id ) => {
		if ( UNPUBLISHED_LISTS.has( id ) ) {
			seenUnpublishedLists.current.add( id );
		}
	} );
	const unpublishedListControls = Array.from(
		seenUnpublishedLists.current
	).map( ( id ) => {
		const list = UNPUBLISHED_LISTS.get( id );
		return el( CheckboxControl, {
			key: 'unpublished-list-' + id,
			label: formatPositional(
				( 'trash' === list.status
					? I18N.listTrashedOption
					: I18N.listUnpublishedOption ) || '',
				list.title
			),
			checked: targetLists.includes( id ),
			onChange: ( on ) =>
				setMeta(
					'dpma_ack_target_user_lists',
					toggleMembership( targetLists, id, on )
				),
			__nextHasNoMarginBottom: true,
		} );
	} );

	// "No user lists" only when there is nothing at all to show.
	const hasListControls =
		listEntries.length > 0 || unpublishedListControls.length > 0;
	const listControls = hasListControls
		? listEntries.map( ( [ id, name ] ) =>
				el( CheckboxControl, {
					key: 'list-' + id,
					label: name,
					checked: targetLists.includes( Number( id ) ),
					onChange: ( on ) =>
						setMeta(
							'dpma_ack_target_user_lists',
							toggleMembership(
								targetLists,
								Number( id ),
								on
							)
						),
					__nextHasNoMarginBottom: true,
				} )
		  )
		: [ el(
				'p',
				{ key: 'nolists', className: 'dpma-ack-dash__subtle' },
				I18N.noLists
		  ) ];

	const visibleNote = mustAcknowledgeText(
		targetRoles.map( ( slug ) => ROLE_LABELS[ slug ] || slug ),
		bindingLists( targetLists ).map( ( id ) => USER_LIST_LABELS[ String( id ) ] )
	);

	const whoSection = el(
		'div',
		{ className: 'dpma-ack-dash__who' },
		el(
			'h3',
			{ key: 'h', className: 'dpma-ack-dash__heading' },
			I18N.whoHeading
		),
		el(
			'fieldset',
			{ key: 'roles', className: 'dpma-ack-dash__fieldset' },
			el(
				'legend',
				{ className: 'dpma-ack-dash__legend' },
				I18N.rolesLegend
			),
			roleControls,
			deletedRoleControls
		),
		el(
			'fieldset',
			{ key: 'lists', className: 'dpma-ack-dash__fieldset' },
			el(
				'legend',
				{ className: 'dpma-ack-dash__legend' },
				I18N.listsLegend
			),
			listControls,
			unpublishedListControls,
			USER_LISTS_TRUNCATED
				? el(
						'p',
						{ key: 'lists-cut', className: 'dpma-ack-dash__subtle' },
						I18N.listsTruncated
				  )
				: null
		),
		visibleNote
			? el(
					'p',
					{ key: 'visible', className: 'dpma-ack-dash__subtle' },
					visibleNote
			  )
			: null
	);

	// --- TIMING (editable) --------------------------------------------------
	const expiryType = meta.dpma_ack_expiry_type || 'days';
	const expiryOptions = [
		{ label: I18N.expiryModeDays, value: 'days' },
		{ label: I18N.expiryModeDate, value: 'date' },
	];
	if ( SCHEDULES.length ) {
		expiryOptions.push( {
			label: I18N.expiryModeSchedule,
			value: 'schedule',
		} );
	}

	const timingChildren = [
		el(
			'h3',
			{ key: 'h', className: 'dpma-ack-dash__heading' },
			I18N.timingHeading
		),
		el( RadioControl, {
			key: 'mode',
			label: I18N.expiryModeLabel,
			selected: expiryType,
			options: expiryOptions,
			onChange: ( val ) => {
				setMeta( 'dpma_ack_expiry_type', val );
				/* Switching INTO schedule mode with no valid schedule picks the
				   first one, so the select shows what will really be used. A
				   document already in schedule mode is never re-pointed. */
				if (
					'schedule' === val &&
					SCHEDULES.length &&
					! scheduleExists( meta.dpma_ack_expiry_schedule ?? 0 )
				) {
					setMeta( 'dpma_ack_expiry_schedule', SCHEDULES[ 0 ].id );
				}
			},
		} ),
	];

	if ( 'days' === expiryType ) {
		timingChildren.push(
			el( RenewalDaysControl, {
				key: 'renewal',
				value: Number( meta.dpma_ack_renewal_days ?? 365 ),
				onCommit: ( n ) => setMeta( 'dpma_ack_renewal_days', n ),
			} )
		);
	} else if ( 'date' === expiryType ) {
		timingChildren.push(
			el( ExpiryDateControl, {
				key: 'date',
				value: meta.dpma_ack_expiry_date || '',
				onCommit: ( val ) => setMeta( 'dpma_ack_expiry_date', val ),
			} )
		);
	} else if ( 'schedule' === expiryType ) {
		const scheduleValue = String( meta.dpma_ack_expiry_schedule ?? 0 );
		const scheduleOptions = SCHEDULES.map( ( s ) => ( {
			label: s.name,
			value: String( s.id ),
		} ) );
		/* F-S1-18: a stored id with no schedule is shown as missing (the
		   warning above explains it), not as whichever option comes first. */
		if ( ! scheduleExists( scheduleValue ) ) {
			scheduleOptions.unshift( {
				label: I18N.scheduleMissingOption,
				value: scheduleValue,
				disabled: true,
			} );
		}
		timingChildren.push(
			el( SelectControl, {
				key: 'sched',
				label: I18N.scheduleLabel,
				value: scheduleValue,
				options: scheduleOptions,
				onChange: ( val ) =>
					setMeta( 'dpma_ack_expiry_schedule', Number( val ) ),
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} )
		);
	}

	const timingSection = el(
		'div',
		{ className: 'dpma-ack-dash__timing' },
		timingChildren
	);

	// --- Content & quiz (status of the edited content) ---------------------
	const statementLine = summary.has_custom_statement
		? I18N.statementCustom
		: I18N.statementDefault;
	const quizCount = Number( summary.quiz_count ) || 0;
	const comprehensionLine = summary.quiz_enabled
		? formatPositional(
				pluralText(
					COMPREHENSION_ON,
					quizCount,
					'',
					''
				),
				quizCount,
				Number( summary.passing_pct ) || 0
		  )
		: I18N.comprehensionOff;

	const contentSection = el(
		'div',
		{ className: 'dpma-ack-dash__content' },
		el(
			'h3',
			{ key: 'h', className: 'dpma-ack-dash__heading' },
			I18N.contentHeading
		),
		el(
			'p',
			{ key: 'statement', className: 'dpma-ack-dash__line' },
			statementLine
		),
		el(
			'p',
			{ key: 'comprehension', className: 'dpma-ack-dash__line' },
			comprehensionLine
		),
		el(
			Button,
			{
				key: 'edit',
				variant: 'secondary',
				className: 'dpma-ack-dash__edit',
				onClick: onEditContent,
			},
			I18N.editButton
		)
	);

	return el(
		'div',
		{ className: 'dpma-ack-dash' },
		whoSection,
		timingSection,
		contentSection
	);
}

/**
 * NV-1: version-approval discoverability prompt, as its own sidebar panel
 * beside Acknowledgement — the block-editor counterpart of the prompt in the
 * classic "Version & Changelog" box (classic-editor only, FREE-L11). Renders
 * nothing when the current user cannot act on it (VERSION_APPROVAL is null)
 * or when version approval is already on (nothing to discover).
 *
 * The stranded-pending-version line names the state in words and points to
 * the Version & Changelog panel, which shows the pending change.
 *
 * @return {Object|null} Panel element, or null when nothing to show.
 */
function VersionApprovalNotice() {
	if ( ! VERSION_APPROVAL || VERSION_APPROVAL.enabled ) {
		return null;
	}

	return el(
		PluginDocumentSettingPanel,
		{
			name: 'dpma-version-approval-panel',
			title: I18N.versionApprovalTitle,
			className: 'dpma-version-approval-panel',
		},
		el(
			'p',
			{ key: 'off', className: 'dpma-version-approval-panel__line' },
			I18N.versionApprovalOff
		),
		el(
			'p',
			{ key: 'link', className: 'dpma-version-approval-panel__line' },
			el(
				'a',
				{ href: VERSION_APPROVAL.settingsUrl },
				I18N.versionApprovalEnable
			)
		),
		VERSION_APPROVAL.stranded
			? el(
					'p',
					{ key: 'stranded', className: 'dpma-version-approval-panel__subtle' },
					I18N.versionApprovalPending
			  )
			: null
	);
}

/**
 * The content & quiz status from the EDITED state (the modal writes into the
 * editor's state, so the sidebar follows it before the save), falling back to
 * the last-saved REST summary for what the editor does not hold.
 *
 * @param {Object} meta  - Edited post meta.
 * @param {Object} quiz  - Edited `dpma_comprehension` reduced to scalars, so a keystroke in a question does not re-render the panel: hasQuiz (false without edit context), enabled, count, passingPct.
 * @param {Object} saved - Last-saved `dpma_ack_content_summary`.
 * @return {{has_custom_statement: boolean, quiz_enabled: boolean, quiz_count: number, passing_pct: number}} Summary.
 */
function contentSummary( meta, quiz, saved ) {
	const statement = meta.dpma_ack_custom_text;
	const summary = {
		has_custom_statement:
			'string' === typeof statement
				? '' !== statement.trim()
				: !! saved.has_custom_statement,
		quiz_enabled: !! saved.quiz_enabled,
		quiz_count: Number( saved.quiz_count ) || 0,
		passing_pct: Number( saved.passing_pct ) || 0,
	};
	if ( quiz.hasQuiz ) {
		summary.quiz_enabled = quiz.enabled;
		summary.quiz_count = quiz.count;
		summary.passing_pct = quiz.passingPct;
	}
	if ( ! summary.passing_pct ) {
		// 0 = the site default pass mark.
		summary.passing_pct = getDefaultPassingPct();
	}
	return summary;
}

/**
 * Acknowledgement sidebar panel component.
 */
function AcknowledgementPanel() {
	const {
		required,
		postType,
		meta,
		ackRoles,
		audienceField,
		hasQuiz,
		quizEnabled,
		quizCount,
		quizPassingPct,
		saved,
	} = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const m = editor.getEditedPostAttribute( 'meta' ) || EMPTY_OBJECT;
		const current = editor.getCurrentPost() || {};
		// Scalars, not the quiz object: its identity changes on every keystroke
		// in a question, which would re-render this panel each time.
		const quizField = editor.getEditedPostAttribute( 'dpma_comprehension' );
		const hasField = !! quizField && 'object' === typeof quizField;
		return {
			required: !! m[ META_KEY ],
			postType: editor.getCurrentPostType(),
			meta: m,
			ackRoles: editor.getEditedPostAttribute( 'dpma_ack_roles' ),
			// FREE-H3 — the Target Audience, for the coverage warning.
			audienceField: editor.getEditedPostAttribute( 'dpma_audience' ),
			hasQuiz: hasField,
			quizEnabled: hasField && !! quizField.enabled,
			quizCount: hasField && Array.isArray( quizField.pool ) ? quizField.pool.length : 0,
			quizPassingPct: hasField ? Number( quizField.passing_pct ) || 0 : 0,
			saved: current.dpma_ack_content_summary || EMPTY_OBJECT,
		};
	}, [] );
	const [ contentOpen, setContentOpen ] = useState( false );
	const [ ModalComponent, setModalComponent ] = useState( null );
	let viewers = [];
	if ( Array.isArray( audienceField ) ) {
		viewers = audienceField;
	} else if ( Array.isArray( meta.dpma_audience ) ) {
		viewers = meta.dpma_audience;
	}

	const { editPost } = useDispatch( 'core/editor' );
	const { createErrorNotice } = useDispatch( 'core/notices' );
	const setMeta = ( key, value ) => editPost( { meta: { [ key ]: value } } );
	// The dpma_ack_roles REST field (edit context); an older server without it
	// still has the meta key.
	const setAckRoles = ( roles ) =>
		Array.isArray( ackRoles )
			? editPost( { dpma_ack_roles: roles } )
			: setMeta( 'dpma_ack_target_roles', roles );

	/* Open the content & quiz modal, fetching its module on the first use. The
	   button is busy (aria-disabled, focus stays) while that fetch runs, so a
	   double click cannot open two. */
	const openContentModal = ( event ) => {
		if ( ModalComponent ) {
			setContentOpen( true );
			return;
		}
		const pending = runExclusive(
			event && event.currentTarget,
			() =>
				loadModal().then( ( m ) => {
					setModalComponent( () => m.AckContentModal );
					setContentOpen( true );
				} ),
			{ releaseOnSuccess: true }
		);
		if ( pending ) {
			pending.catch( () => {
				if ( I18N.modalLoadFailed ) {
					createErrorNotice( I18N.modalLoadFailed, {
						type: 'snackbar',
					} );
				}
			} );
		}
	};

	// Only render for the document post type.
	if ( postType !== POST_TYPE ) {
		return null;
	}

	// Acknowledgements are off site-wide: only the version-approval prompt shows.
	if ( ! ACK_ENABLED ) {
		return el( VersionApprovalNotice );
	}

	const summary = contentSummary(
		meta,
		{
			hasQuiz,
			enabled: quizEnabled,
			count: quizCount,
			passingPct: quizPassingPct,
		},
		saved
	);

	// Two sibling sidebar panels: Acknowledgement (this module's original
	// purpose) and, when applicable, the NV-1 version-approval discoverability
	// prompt. registerPlugin() takes one render callback, so both are returned
	// as a keyed array rather than each calling registerPlugin separately.
	return [
		el(
			PluginDocumentSettingPanel,
			{
				key: 'dpma-acknowledgement-panel',
				name: 'dpma-acknowledgement-panel',
				title: I18N.panelTitle,
				className: 'dpma-acknowledgement-panel',
			},
			el( ToggleControl, {
				label: I18N.toggleLabel,
				help: required ? I18N.toggleHelpOn : I18N.toggleHelpOff,
				checked: required,
				onChange: ( value ) => {
					editPost( { meta: { [ META_KEY ]: value } } );
				},
			} ),
			// The live region is mounted unconditionally (empty while ack is
			// off) so a warning that appears when ack is switched on is a
			// content change inside an existing region, which screen readers
			// announce, rather than content present at region creation.
			el(
				'div',
				{
					key: 'warnings',
					className: 'dpma-ack-dash__warnings',
					'aria-live': 'polite',
				},
				required
					? buildWarningNodes( meta, ackRoles, summary, viewers )
					: null
			),
			required
				? el( AckGovernance, {
						meta,
						ackRoles,
						summary,
						setMeta,
						setAckRoles,
						onEditContent: openContentModal,
				  } )
				: null,
			// FREE-L11 — the content & quiz modal. The Modal returns focus to
			// "Edit content & quiz" when it closes.
			required && contentOpen && ModalComponent
				? el( ModalComponent, {
						key: 'content-modal',
						onClose: () => setContentOpen( false ),
				  } )
				: null
		),
		el( VersionApprovalNotice, { key: 'dpma-version-approval-panel' } ),
	];
}

/**
 * Initialise the panel after WP core scripts are ready.
 */
export function init() {
	window.wp.domReady( () => {
		registerPlugin( 'dpma-acknowledgement-panel', {
			render: AcknowledgementPanel,
			icon: null,
		} );
	} );
}

// ES modules are implicitly deferred — DOM is ready when this runs.
init();
