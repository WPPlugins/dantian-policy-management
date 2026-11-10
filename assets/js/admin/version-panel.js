/**
 * Version & Changelog panel for the Block Editor (document sidebar).
 *
 * The block editor's home for versioning (first-run M-2 / RF-2; FREE-L11 —
 * the classic "Version & Changelog" and "Effective date & scheduling" boxes
 * are classic-editor only):
 *  - the changelog entry for the next Update — change type, "What changed",
 *    the next-version preview, "Approved by" (version approval off) and the
 *    administrator override (approval on);
 *  - the effective date and "Schedule this update" (owner decision Q1);
 *  - a never-published document shows only "Version 1.0.0 will be recorded
 *    when you publish." (Q4 / FREE-M4): its first version is recorded then;
 *  - the Version history modal: the changelog rows, snapshots, diff and
 *    rollback, server-rendered by the classic box's renderer
 *    (`dpma/v1/documents/{id}/version-history`) and driven by changelog.js /
 *    rollback.js, initialised on the modal's body.
 *
 * The entry and schedule travel with the ONE REST save as the write-only,
 * edit-context field `dpma_version_intent` (editPost), which the server reads
 * before its write gate and scheduler run. It is an action, not state: the
 * field reads back as null, so once a save persists it the edit is dropped and
 * the form is empty again; a refused or failed save keeps it. The version
 * arithmetic stays on the server; the panel only previews it.
 *
 * The version-approval hold is rendered as STATE, not only as one-shot
 * notices (R-08, R-10, R-11, R-13). The state is the document's
 * `dpma_review_state` REST field (edit context), which the editor preloads and
 * receives again from every save — so the panel is right on load and after
 * each save without an extra request or polling:
 *  - a pending change shows as a persistent block with a preview link, and
 *    Approve / Reject for the document's owner or an administrator;
 *  - another author's pending change locks content saves (the server refuses
 *    them with 409 `dpma_pending_change_exists`), with the reason in the panel;
 *  - a save the approval gate held replaces core's "Post updated. View" with
 *    one snackbar that says where the change went;
 *  - the owner's decision is told once to the change's author, then kept as a
 *    line in the panel until the document is next saved;
 *  - a ticked "Schedule this update" the server refused (nothing changed, the
 *    approval hold, an unrecorded outgoing version) comes back on that save as
 *    the `dpma_schedule_held` REST field and is raised as a notice at once,
 *    instead of waiting for the next admin load (OOS-PHP-24).
 *
 * WordPress core block-editor scripts (wp.*) are available as globals because
 * the PHP enqueue declares wp-plugins / wp-edit-post / wp-element etc. as
 * classic-script dependencies; they attach to window.wp at load.
 *
 * i18n: strings come from the PHP-emitted data island (getConfig), NOT from
 * the wp-i18n package — a Script Module cannot depend on the wp-i18n classic
 * script, so the strings are localised server-side.
 *
 * @module @dpma/version-panel
 * @package
 */

import { getConfig } from 'dpma-config';
import { errorText, postFormData, withDeadline } from 'dpma-fetch-helpers';
import { formatPositional, safeHref, stripActiveContent } from 'dpma-utils';

/* The document post type is a runtime option (dpma_document_cpt). It comes from
   the one dpma-editor-context island; with no island nothing mounts, rather
   than the panel guessing a slug the site may not use. */
const POST_TYPE = getConfig( 'dpma-editor-context' ).postType || '';

const config = getConfig( 'dpma-version-panel-config' );

/* Translated strings come from the data island; no English is baked in here. */
const I18N = config.i18n || {};

const CURRENT_VERSION = config.currentVersion || '';
const VERSIONING_ENABLED = !! config.enabled;
const AJAX_URL = config.ajaxUrl || '';
const CAN_APPROVE = !! config.canApprove;
const APPROVALS_URL = safeUrl( config.approvalsUrl );
const APPROVAL_ON = !! config.approvalOn;
const CAN_OVERRIDE = !! config.canOverride;
const HISTORY_PATH = config.historyPath || '';

/**
 * Who the entry may name as approver while version approval is off (the ids
 * the server's validate_approver_id() accepts): [{ value, label }].
 */
const APPROVER_CHOICES = Array.isArray( config.approverChoices )
	? config.approverChoices
			.filter( ( c ) => c && Number( c.value ) > 0 )
			.map( ( c ) => ( {
				value: String( Number( c.value ) ),
				label: String( c.label ?? '' ),
			} ) )
	: [];

/** The write-only REST field the entry and schedule travel in. */
const INTENT_FIELD = 'dpma_version_intent';

/** DOM id of the Effective from field (the Governance panel focuses it). */
const EFFECTIVE_FIELD_ID = 'dpma-version-effective-from';

/** Change types, in the classic box's order. */
const CHANGE_TYPES = [ 'patch', 'minor', 'major' ];

/** core/notices id for the held-change notice (one at a time, replaced in place). */
const PENDING_NOTICE_ID = 'dpma-pending-approval';

/** core/notices id for the save refused because another change is pending (R-08). */
const CONFLICT_NOTICE_ID = 'dpma-pending-conflict';

/** core/notices id for the held-save snackbar (R-11). */
const HELD_NOTICE_ID = 'dpma-change-held';

/** core/notices id for the owner's decision, told to the author (R-13). */
const OUTCOME_NOTICE_ID = 'dpma-review-outcome';

/** core/notices id for "nothing was scheduled", told on the save that refused it (OOS-PHP-24). */
const SCHEDULE_HELD_NOTICE_ID = 'dpma-schedule-held';

/**
 * Ids core's editor gives every save notice ("Post updated.", "Updating
 * failed."): SAVE_POST_NOTICE_ID in older editors (WP 6.x), "editor-save"
 * from WP 7.1. Both are recognised so the panel works across the floor.
 */
const SAVE_NOTICE_IDS = [ 'SAVE_POST_NOTICE_ID', 'editor-save' ];

/** lockPostSaving() lock name while another author's change is pending (R-08). */
const SAVE_LOCK = 'dpma-pending-change';

/** lockPostSaving() lock name once an approval has made this editor's text stale. */
const APPROVED_SAVE_LOCK = 'dpma-approved';

/** REST error code of a save refused because another change is pending. */
const CONFLICT_CODE = 'dpma_pending_change_exists';

/** Post fields whose change the approval gate holds or refuses. */
const CONTENT_FIELDS = [ 'title', 'content', 'excerpt' ];

const {
	createElement: el,
	useEffect,
	useRef,
	useState,
} = window.wp.element;
const { useSelect, useDispatch } = window.wp.data;
const { registerPlugin } = window.wp.plugins;
const PluginDocumentSettingPanel =
	window.wp.editor?.PluginDocumentSettingPanel ||
	window.wp.editPost?.PluginDocumentSettingPanel;
const PluginPrePublishPanel =
	window.wp.editor?.PluginPrePublishPanel ||
	window.wp.editPost?.PluginPrePublishPanel;
const {
	Button,
	CheckboxControl,
	Modal,
	SelectControl,
	Spinner,
	TextareaControl,
	TextControl,
} = window.wp.components;

/**
 * Scheme-validate a URL that reaches an href / navigation sink.
 *
 * The URLs here are server-generated today, but `escape` is not scheme
 * validation: a `javascript:` URL still runs on click. Anything that is not
 * http(s) becomes '' so the caller can drop the link instead of rendering a
 * dead or dangerous one.
 *
 * @param {string} url Candidate URL, possibly empty.
 * @return {string} A safe absolute URL, or '' when absent or unsafe.
 */
function safeUrl( url ) {
	return url ? safeHref( String( url ), '' ) : '';
}

/**
 * POST to admin-ajax.php and parse the JSON reply.
 *
 * Goes through the shared fetch chokepoint, which enforces the nonce field, the
 * 2xx status, the JSON-object shape and a request deadline. The deadline is the
 * point: the decision modal blocks its own dismissal while a request is in
 * flight, so a request that never settled left the modal undismissable.
 *
 * @param {string}                 action WordPress AJAX action.
 * @param {Object<string, string>} params Request fields (nonce included).
 * @return {Promise<Object>} The wp_send_json_* payload.
 */
function ajaxPost( action, params ) {
	return postFormData( AJAX_URL, { action, ...params } );
}

/**
 * The next version calculate_next_version() records (PHP mirror, preview only).
 *
 * @param {string} current - Current version.
 * @param {string} type    - 'major' | 'minor' | 'patch'.
 * @return {string} Next version.
 */
function nextVersion( current, type ) {
	let [ major = 1, minor = 0, patch = 0 ] = String( current || '1.0' )
		.split( '.' )
		.map( ( n ) => parseInt( n, 10 ) || 0 );
	if ( 'major' === type ) {
		major++;
		minor = 0;
		patch = 0;
	} else if ( 'minor' === type ) {
		minor++;
		patch = 0;
	} else {
		patch++;
	}
	return `${ major }.${ minor }.${ patch }`;
}

/**
 * The intent to send, or null when it asks for nothing (so clearing the form
 * leaves the post un-dirtied).
 *
 * @param {Object} intent - Candidate intent.
 * @return {Object|null} Intent in the field's schema shape.
 */
function normaliseIntent( intent ) {
	const out = {
		description: String( intent.description || '' ),
		type: CHANGE_TYPES.includes( intent.type ) ? intent.type : '',
		approved_by: Math.max( 0, parseInt( intent.approved_by, 10 ) || 0 ),
		admin_override: !! intent.admin_override,
		schedule:
			intent.schedule && 'object' === typeof intent.schedule
				? {
						requested: !! intent.schedule.requested,
						effective_from: String(
							intent.schedule.effective_from || ''
						),
				  }
				: null,
	};
	const empty =
		'' === out.description &&
		'' === out.type &&
		0 === out.approved_by &&
		! out.admin_override &&
		null === out.schedule;
	return empty ? null : out;
}

/**
 * Today on the browser's clock as Y-m-d (for the future-date note only; the
 * server decides on the site's clock).
 *
 * @return {string} Date.
 */
function todayYmd() {
	const today = new Date();
	return [
		today.getFullYear(),
		String( today.getMonth() + 1 ).padStart( 2, '0' ),
		String( today.getDate() ).padStart( 2, '0' ),
	].join( '-' );
}

/**
 * The line that names a scheduled update: refused as unverifiable (F-S51-02),
 * refused as a conflict (F-S26-03), or still on its way.
 *
 * @param {Object} scheduled - The scheduled update the state ships.
 * @return {string} The message, with a %s for its date.
 */
function scheduledMessage( scheduled ) {
	if ( scheduled.unsealed ) {
		return I18N.scheduledUnsealed;
	}
	return scheduled.conflict ? I18N.scheduledConflict : I18N.scheduledNotice;
}

/**
 * The changelog entry form and the effective date / schedule (FREE-L11). Every
 * value is read from the edited `dpma_version_intent`, so a save that persists
 * it empties the form and a refused one keeps the author's text.
 *
 * @param {Object}   props                - Props.
 * @param {Object}   props.reviewState    - `dpma_review_state` of the saved record.
 * @param {*}        props.intent         - Edited `dpma_version_intent` (null when untouched).
 * @param {Function} props.setIntent      - ( intent|null ) => void.
 * @param {string}   props.currentVersion - The approved version.
 * @param {boolean}  props.firstPublish   - The document has never been published (Q4).
 * @return {Object} Element.
 */
function VersionEntryForm( {
	reviewState,
	intent,
	setIntent,
	currentVersion,
	firstPublish,
} ) {
	const state = reviewState || {};
	const base = intent && 'object' === typeof intent ? intent : {};
	const description = String( base.description || '' );
	const type = CHANGE_TYPES.includes( base.type ) ? base.type : '';
	const scheduled = state.scheduled || null;
	const schedule =
		base.schedule && 'object' === typeof base.schedule
			? base.schedule
			: {
					requested: !! scheduled,
					effective_from: String( state.effective_from || '' ),
			  };
	const effectiveFrom = String( schedule.effective_from || '' );

	const update = ( changes ) =>
		setIntent(
			normaliseIntent( {
				description,
				type,
				approved_by: base.approved_by,
				admin_override: base.admin_override,
				schedule: base.schedule ?? null,
				...changes,
			} )
		);
	const updateSchedule = ( changes ) =>
		update( { schedule: { ...schedule, ...changes } } );

	const children = [];

	if ( firstPublish ) {
		children.push(
			el(
				'p',
				{
					key: 'first',
					className:
						'dpma-version-panel__line dpma-version-panel__first',
				},
				formatPositional(
					I18N.firstPublish,
					state.first_version || '1.0.0'
				)
			)
		);
	} else {
		children.push(
			el( SelectControl, {
				key: 'type',
				label: I18N.changeTypeLabel,
				value: type || 'patch',
				options: [
					{ value: 'patch', label: I18N.typePatch },
					{ value: 'minor', label: I18N.typeMinor },
					{ value: 'major', label: I18N.typeMajor },
				],
				onChange: ( val ) => update( { type: val } ),
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} ),
			el( TextareaControl, {
				key: 'what',
				className: 'dpma-version-panel__what',
				label: I18N.whatChangedLabel,
				help: I18N.whatChangedHelp,
				placeholder: I18N.whatChangedPlaceholder,
				value: description,
				rows: 3,
				onChange: ( val ) => update( { description: val } ),
				__nextHasNoMarginBottom: true,
			} ),
			// The preview line is always mounted, so its text change is announced.
			el(
				'p',
				{
					key: 'next',
					className:
						'dpma-version-panel__line dpma-version-panel__next',
					'aria-live': 'polite',
				},
				description.trim() || type
					? formatPositional(
							I18N.nextVersion,
							nextVersion( currentVersion, type || 'patch' )
					  )
					: null
			)
		);

		if ( ! APPROVAL_ON && APPROVER_CHOICES.length ) {
			children.push(
				el( SelectControl, {
					key: 'approver',
					label: I18N.approvedByLabel,
					value: String( Number( base.approved_by ) || 0 ),
					options: [
						{ value: '0', label: I18N.approverNone },
						...APPROVER_CHOICES,
					],
					onChange: ( val ) =>
						update( { approved_by: Number( val ) || 0 } ),
					__nextHasNoMarginBottom: true,
					__next40pxDefaultSize: true,
				} )
			);
		}

		if ( CAN_OVERRIDE ) {
			children.push(
				el( CheckboxControl, {
					key: 'override',
					label: I18N.overrideLabel,
					checked: !! base.admin_override,
					onChange: ( on ) => update( { admin_override: on } ),
					__nextHasNoMarginBottom: true,
				} )
			);
		}
	}

	children.push(
		el( TextControl, {
			key: 'effective',
			id: EFFECTIVE_FIELD_ID,
			type: 'date',
			label: I18N.effectiveLabel,
			help: I18N.effectiveHelp,
			value: effectiveFrom,
			disabled: false === state.can_set_effective,
			onChange: ( val ) => updateSchedule( { effective_from: val } ),
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
		} )
	);
	/* One live region that is ALWAYS mounted: a status node inserted already
	   carrying its text is not reliably announced, so the warnings are its
	   children and the region itself never appears or disappears. Each warning
	   stays its own paragraph (its own whole sentence for translation). */
	const futureWarning =
		effectiveFrom && effectiveFrom > todayYmd() && ! schedule.requested;
	const scheduledWarning = ! firstPublish && scheduled;
	children.push(
		el(
			'div',
			{ key: 'schedule-status', role: 'status' },
			futureWarning
				? el(
						'p',
						{
							key: 'future',
							className: 'dpma-version-panel__warning',
						},
						formatPositional( I18N.effectiveFuture, effectiveFrom )
				  )
				: null,
			scheduledWarning
				? el(
						'p',
						{
							key: 'scheduled',
							className:
								scheduled.unsealed || scheduled.conflict
									? 'dpma-version-panel__warning dpma-version-panel__warning--conflict'
									: 'dpma-version-panel__warning',
						},
						formatPositional(
							scheduledMessage( scheduled ),
							scheduled.effective_from
						)
				  )
				: null
		)
	);

	if ( ! firstPublish ) {
		children.push(
			el( CheckboxControl, {
				key: 'schedule',
				label: I18N.scheduleLabel,
				help: I18N.scheduleHelp,
				checked: !! schedule.requested,
				onChange: ( on ) => updateSchedule( { requested: on } ),
				__nextHasNoMarginBottom: true,
			} )
		);
	}

	return el( 'div', { className: 'dpma-version-panel__form' }, children );
}

/**
 * The Version history modal (FREE-L11): the server-rendered Version History,
 * snapshots and rollback, with changelog.js and rollback.js bound to its body.
 * The body's markup is the classic box's, so React does not render into it:
 * it is parsed inert, stripped of active content, and adopted.
 *
 * @param {Object}   props         - Props.
 * @param {Function} props.onClose - Close (the Modal returns focus to the trigger).
 * @return {Object} Element.
 */
function HistoryModal( { onClose } ) {
	const bodyRef = useRef( null );
	const [ status, setStatus ] = useState( 'loading' );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
		let live = true;
		// A hung load must end in the Retry state, not an endless "Loading":
		// the deadline's TimeoutError lands in the catch below. Closing the
		// modal aborts the request.
		const ctrl = new window.AbortController();
		const deadline = withDeadline( ctrl.signal );
		setStatus( 'loading' );
		// The two modules do not depend on the response, so they load beside
		// it rather than after it; the loader caches them, so a Retry costs
		// nothing. The deadline covers the fetch only. An import failure
		// still lands in the catch below, as the Retry state.
		const modules = Promise.all( [
			import( 'dpma-admin-changelog' ),
			import( 'dpma-rollback' ),
		] );
		const history = window.wp
			.apiFetch( { path: HISTORY_PATH, signal: deadline.signal } )
			.finally( deadline.cleanup );
		Promise.all( [ history, modules ] )
			.then( ( [ payload, [ changelog, rollback ] ] ) => {
				const body = bodyRef.current;
				if (
					! live ||
					! body ||
					! payload ||
					'string' !== typeof payload.html
				) {
					throw new Error( 'version-history' );
				}
				const doc = new window.DOMParser().parseFromString(
					payload.html,
					'text/html'
				);
				stripActiveContent( doc.body );
				/* Snapshot the nodes BEFORE adopting any: `childNodes` is live
				   and `adoptNode()` removes a node from its parent, so mapping
				   over it directly skips every second node. */
				body.replaceChildren(
					...Array.from( doc.body.childNodes ).map( ( node ) =>
						document.adoptNode( node )
					)
				);
				changelog.init( body, { choices: payload.choices || null } );
				if ( payload.rollback ) {
					rollback.init( body, payload.rollback );
				}
				setStatus( 'ready' );
			} )
			.catch( () => {
				if ( live ) {
					setStatus( 'error' );
				}
			} );
		return () => {
			live = false;
			ctrl.abort();
		};
	}, [ attempt ] );

	let statusLine = null;
	if ( 'loading' === status ) {
		statusLine = el(
			'p',
			{ className: 'dpma-history-modal__status', role: 'status' },
			el( Spinner ),
			' ',
			I18N.historyLoading
		);
	} else if ( 'error' === status ) {
		statusLine = el(
			'div',
			{ className: 'dpma-history-modal__status' },
			el( 'p', { role: 'alert' }, I18N.historyFailed ),
			el(
				Button,
				{
					variant: 'secondary',
					onClick: () => setAttempt( ( n ) => n + 1 ),
				},
				I18N.historyRetry
			)
		);
	}

	return el(
		Modal,
		{
			title: I18N.historyTitle,
			className: 'dpma-history-modal',
			onRequestClose: onClose,
		},
		statusLine,
		el( 'div', {
			ref: bodyRef,
			className: 'dpma-history-modal__body',
			hidden: 'ready' !== status,
		} )
	);
}

/**
 * Confirm-and-send dialog for the owner's Approve / Reject (R-10). Calls the
 * same AJAX actions, with the same nonces, as the metabox buttons.
 *
 * @param {Object}   props
 * @param {string}   props.kind        'approve' or 'reject'.
 * @param {number}   props.postId      Document ID.
 * @param {string}   props.version     Pending version number.
 * @param {string}   props.fingerprint The reviewed change's fingerprint (F-S32-01).
 * @param {Function} props.onClose     Close without deciding.
 * @param {Function} props.onDone      Called with ( kind, data ) on success.
 * @return {Object} Element.
 */
function DecisionModal( {
	kind,
	postId,
	version,
	fingerprint,
	onClose,
	onDone,
} ) {
	const [ reason, setReason ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( '' );
	const approving = 'approve' === kind;
	// A rejection states its reason: the author is told it. The server refuses one
	// without, so this only spares the round trip.
	const reasonMissing = ! approving && '' === reason.trim();

	const submit = () => {
		setBusy( true );
		setError( '' );
		// F-S32-01: the server refuses a decision on a change other than the
		// one shown here (it was re-staged since) and says so.
		const params = approving
			? {
					post_id: String( postId ),
					nonce: config.approveNonce || '',
					fingerprint: fingerprint || '',
			  }
			: {
					post_id: String( postId ),
					nonce: config.rejectNonce || '',
					fingerprint: fingerprint || '',
					reason,
			  };
		ajaxPost(
			approving
				? 'dpma_approve_pending_version'
				: 'dpma_reject_pending_version',
			params
		)
			.then( ( resp ) => {
				if ( resp && resp.success ) {
					onDone( kind, resp.data || {} );
					return;
				}
				setBusy( false );
				setError(
					( resp && resp.data && resp.data.message ) ||
						I18N.decisionFailed
				);
			} )
			.catch( ( err ) => {
				// A refusal is an HTTP 4xx/5xx (403 permission, 409 stale or
				// busy, ...): postFormData() rejects with the server's own
				// words on `err`, which say why; a network failure has none.
				setBusy( false );
				setError( errorText( err, I18N.decisionFailed ) );
			} );
	};

	return el(
		Modal,
		{
			title: approving ? I18N.approveTitle : I18N.rejectTitle,
			className: 'dpma-pending-decision',
			onRequestClose: busy ? () => {} : onClose,
		},
		approving
			? el( 'p', null, formatPositional( I18N.approveConfirm, version ) )
			: el( TextareaControl, {
					label: I18N.rejectReason,
					value: reason,
					onChange: setReason,
					className: 'dpma-pending-reject-reason',
					required: true,
					__nextHasNoMarginBottom: true,
			  } ),
		error
			? el(
					'p',
					{
						role: 'alert',
						className: 'dpma-pending-decision__error',
					},
					error
			  )
			: null,
		el(
			'div',
			{ className: 'dpma-pending-decision__actions' },
			el(
				Button,
				{ variant: 'tertiary', onClick: onClose, disabled: busy },
				I18N.cancel
			),
			el(
				Button,
				{
					variant: 'primary',
					isDestructive: ! approving,
					isBusy: busy,
					disabled: busy || reasonMissing,
					onClick: submit,
					className: approving
						? 'dpma-pending-approve-confirm'
						: 'dpma-pending-reject-confirm',
				},
				( () => {
					if ( busy ) {
						return I18N.working;
					}
					return approving ? I18N.approve : I18N.reject;
				} )()
			)
		)
	);
}

/**
 * Version & Changelog sidebar panel component.
 */
function VersionPanel() {
	const {
		postType,
		postId,
		postLink,
		pendingApproval,
		reviewState,
		scheduleHeld,
		postStatus,
		saveNotice,
		saveError,
		contentEdited,
		intent,
	} = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const post = editor.getCurrentPost();
		const type = editor.getCurrentPostType();
		const id = editor.getCurrentPostId();
		const core = select( 'core' );
		const edits =
			type && id
				? core.getEntityRecordNonTransientEdits( 'postType', type, id )
				: null;
		return {
			postType: type,
			postId: id,
			postLink: safeUrl( post && post.link ),
			/* PHP-B02 — the server flags the saved record
			   (`dpma_pending_approval`) when the current user's change is held
			   for approval and the editor is showing their pending version. */
			pendingApproval: !! ( post && post.dpma_pending_approval ),
			reviewState: ( post && post.dpma_review_state ) || null,
			/* OOS-PHP-24 — the saved record's `dpma_schedule_held`: set only by the
			   save response that refused a ticked schedule (a preload and an
			   autosave leave it out), so it IS the "after a real save" signal. A
			   fresh object arrives with every save. */
			scheduleHeld: ( post && post.dpma_schedule_held ) || null,
			/* S1-1 / F25-01 — a held move into publish/future leaves the
			   document in core `pending`: it is not published at all. */
			postStatus: ( post && post.status ) || '',
			saveNotice:
				select( 'core/notices' )
					.getNotices()
					.find( ( notice ) =>
						SAVE_NOTICE_IDS.includes( notice.id )
					) ||
				null,
			saveError:
				type && id
					? core.getLastEntitySaveError( 'postType', type, id )
					: null,
			contentEdited:
				!! edits &&
				CONTENT_FIELDS.some( ( field ) =>
					Object.prototype.hasOwnProperty.call( edits, field )
				),
			intent: editor.getEditedPostAttribute( INTENT_FIELD ) ?? null,
		};
	}, [] );
	const {
		createWarningNotice,
		createErrorNotice,
		createSuccessNotice,
		removeNotice,
	} = useDispatch( 'core/notices' );
	const { editPost, lockPostSaving, unlockPostSaving } =
		useDispatch( 'core/editor' );
	const [ historyOpen, setHistoryOpen ] = useState( false );

	/* The pending change a refused save reported (R-08): it may have been made
	   after this editor loaded, so the record's state does not know it yet. */
	const [ conflict, setConflict ] = useState( null );
	const [ decision, setDecision ] = useState( null );
	const [ rejectedHere, setRejectedHere ] = useState( false );
	const outcomeTold = useRef( false );
	/* A control that survives a reject: the Reject button that opened the
	   decision modal is unmounted by the same render that closes the modal, so
	   the modal has nothing to hand focus back to (WCAG 2.4.3). */
	const historyButtonRef = useRef( null );

	const isDocument = postType === POST_TYPE;
	const pending = rejectedHere
		? null
		: ( reviewState && reviewState.pending ) || conflict;
	const locked =
		! rejectedHere &&
		( !! ( reviewState && reviewState.locked ) || !! conflict );
	const outcome = ( reviewState && reviewState.outcome ) || null;
	const ownerName = ( reviewState && reviewState.owner_name ) || '';

	// A new record (a save, a reload) is the truth again.
	useEffect( () => {
		setRejectedHere( false );
	}, [ reviewState ] );

	// A reject removes the pending block (and the Reject button that opened the
	// modal) in the same render that closes the modal. Put keyboard focus on a
	// control that is still mounted instead of letting it fall to <body>.
	useEffect( () => {
		if ( rejectedHere && historyButtonRef.current ) {
			historyButtonRef.current.focus();
		}
	}, [ rejectedHere ] );

	// Core still says "Post updated." — say what actually happened, on load
	// and after every save.
	useEffect( () => {
		if ( ! isDocument ) {
			return;
		}
		if ( pendingApproval ) {
			createWarningNotice( I18N.pendingApproval, {
				id: PENDING_NOTICE_ID,
				isDismissible: true,
			} );
		} else {
			removeNotice( PENDING_NOTICE_ID );
		}
	}, [ isDocument, pendingApproval, createWarningNotice, removeNotice ] );

	// OOS-PHP-24 — a ticked "Schedule this update" the server refused: say so on
	// the save that refused it. The notice is the server's own sentence (the same
	// one the classic screen prints), and a later save that held nothing clears it.
	useEffect( () => {
		if ( ! isDocument ) {
			return;
		}
		if ( scheduleHeld && scheduleHeld.message ) {
			createWarningNotice( scheduleHeld.message, {
				id: SCHEDULE_HELD_NOTICE_ID,
				isDismissible: true,
			} );
		} else {
			removeNotice( SCHEDULE_HELD_NOTICE_ID );
		}
	}, [ isDocument, scheduleHeld, createWarningNotice, removeNotice ] );

	// R-08 — while another author's change is pending, a content change cannot
	// be saved (the server refuses it). Lock saving only while the content is
	// edited: a metadata-only save is allowed through and must stay possible.
	const lockSaving = isDocument && locked && contentEdited;
	useEffect( () => {
		if ( lockSaving ) {
			lockPostSaving( SAVE_LOCK );
		} else {
			unlockPostSaving( SAVE_LOCK );
		}
	}, [ lockSaving, lockPostSaving, unlockPostSaving ] );
	useEffect( () => () => unlockPostSaving( SAVE_LOCK ), [ unlockPostSaving ] );

	// R-08 / R-11 — replace core's save notice when it would mislead.
	useEffect( () => {
		if ( ! isDocument || ! saveNotice ) {
			return;
		}

		if (
			'error' === saveNotice.status &&
			saveError &&
			CONFLICT_CODE === saveError.code
		) {
			const data = saveError.data || {};
			const refused = {
				version: data.pending_version || '',
				submitted: data.submitted || '',
				author_name: data.pending_author || '',
				preview_url: safeUrl( data.preview_url ),
				/* The server sends the fingerprint (and whether Approve is open)
				   only to a user who may decide this change (F-S7-03). */
				fingerprint: data.fingerprint || '',
				can_approve: !! data.can_approve,
				approve_withheld_note: data.approve_withheld_note || '',
				status: data.pending_status || '',
				is_yours: false,
			};
			setConflict( refused );
			SAVE_NOTICE_IDS.forEach( ( noticeId ) => removeNotice( noticeId ) );
			const actions = [];
			if ( refused.preview_url ) {
				actions.push( {
					label: I18N.pendingPreview,
					url: refused.preview_url,
				} );
			}
			if ( CAN_APPROVE && APPROVALS_URL ) {
				actions.push( {
					label: I18N.openApprovals,
					url: APPROVALS_URL,
				} );
			}
			createErrorNotice(
				formatPositional(
					I18N.conflictNotice,
					refused.author_name || I18N.anotherAuthor,
					refused.version,
					refused.submitted
				),
				{ id: CONFLICT_NOTICE_ID, actions }
			);
			return;
		}

		if ( 'success' === saveNotice.status ) {
			setConflict( null );
			removeNotice( CONFLICT_NOTICE_ID );
			// R-11 — the gate held this save: the live page does NOT have the
			// change, so core's "View Document" would show the wrong thing.
			if ( reviewState && reviewState.held ) {
				SAVE_NOTICE_IDS.forEach( ( noticeId ) => removeNotice( noticeId ) );
				/* S1-1 / F25-01 — a held Publish: the document is not live,
				   so there is no approved version to view. */
				if ( 'pending' === postStatus ) {
					createSuccessNotice(
						ownerName
							? formatPositional( I18N.heldGoLive, ownerName )
							: I18N.heldGoLiveNoOne,
						{ id: HELD_NOTICE_ID, type: 'snackbar' }
					);
					return;
				}
				createSuccessNotice(
					ownerName
						? formatPositional( I18N.heldSnackbar, ownerName )
						: I18N.heldSnackbarNoOne,
					{
						id: HELD_NOTICE_ID,
						type: 'snackbar',
						actions: postLink
							? [ { label: I18N.viewApproved, url: postLink } ]
							: [],
					}
				);
			}
		}
	}, [
		isDocument,
		saveNotice,
		saveError,
		reviewState,
		postStatus,
		ownerName,
		postLink,
		removeNotice,
		createErrorNotice,
		createSuccessNotice,
	] );

	// R-13 — tell the change's author the owner's decision, once.
	useEffect( () => {
		if (
			! isDocument ||
			! outcome ||
			! outcome.is_yours ||
			outcome.seen ||
			outcomeTold.current
		) {
			return;
		}
		outcomeTold.current = true;
		const by = outcome.by_name || I18N.theOwner;

		if ( 'rejected' === outcome.outcome ) {
			const actions = [];
			const revisionUrl = safeUrl( outcome.revision_url );
			// Whole-sentence variants, not two sentences joined with a space: a
			// translation can order and punctuate each one for its language.
			let message;
			if ( outcome.reason ) {
				message = formatPositional(
					revisionUrl
						? I18N.outcomeRejectedPreserved
						: I18N.outcomeRejected,
					outcome.version,
					by,
					outcome.reason
				);
			} else {
				message = formatPositional(
					revisionUrl
						? I18N.outcomeRejectedNRPreserved
						: I18N.outcomeRejectedNR,
					outcome.version,
					by
				);
			}
			if ( revisionUrl ) {
				actions.push( {
					label: I18N.openRevisions,
					url: revisionUrl,
				} );
			}
			createWarningNotice( message, { id: OUTCOME_NOTICE_ID, actions } );
		} else {
			createSuccessNotice( formatPositional( I18N.outcomeApproved, outcome.version, by ), {
				id: OUTCOME_NOTICE_ID,
			} );
		}

		if ( postId && config.seenNonce ) {
			ajaxPost( 'dpma_review_outcome_seen', {
				post_id: String( postId ),
				nonce: config.seenNonce,
			} ).catch( () => {} );
		}
	}, [ isDocument, outcome, postId, createWarningNotice, createSuccessNotice ] );

	// Only render for the document post type, and only when versioning is on.
	if ( ! isDocument || ! VERSIONING_ENABLED ) {
		return null;
	}

	const onDecided = ( kind, data ) => {
		if ( 'approve' === kind ) {
			// The approved text is now the live row; this editor still holds the
			// old one, and saving it would overwrite the approval. Reload.
			//
			// The reload can be refused (core's unsaved-changes prompt answered
			// "Stay"), and then this page is what the user is left with: so lock
			// saving first (the stale text must not be saved over the approval),
			// close the modal, and leave the result and a Reload action in a
			// notice rather than a dialog stuck on "Saving…".
			const target = safeUrl( data.redirect ) || window.location.href;
			lockPostSaving( APPROVED_SAVE_LOCK );
			setDecision( null );
			createSuccessNotice( data.message || I18N.decisionApproved, {
				id: OUTCOME_NOTICE_ID,
				actions: [ { label: I18N.reloadEditor, url: target } ],
			} );
			window.location.assign( target );
			return;
		}
		setDecision( null );
		setRejectedHere( true );
		createSuccessNotice( data.message || I18N.decisionRejected, {
			type: 'snackbar',
		} );
	};

	const previewUrl = pending ? safeUrl( pending.preview_url ) : '';
	const currentVersion =
		( reviewState && reviewState.current_version ) || CURRENT_VERSION;
	const firstPublish = !! ( reviewState && reviewState.awaiting_first_publish );

	/* Whether a decision is offered at all: a decision is bound to the change's
	   fingerprint, which the server withholds from a user who may not decide it
	   (F-S7-03). Whether Approve is offered: the server refuses a stale click
	   either way. */
	const canDecide = CAN_APPROVE && !! pending && !! pending.fingerprint;
	const canApproveDirect =
		canDecide && false !== pending.can_approve;

	const pendingAuthor = pending
		? pending.author_name || I18N.anotherAuthor
		: '';

	const pendingBlock = pending
		? el(
				'div',
				{
					key: 'pending',
					className: 'dpma-pending-block',
				},
				el(
					'p',
					{
						className: 'dpma-pending-block__status',
						role: 'status',
					},
					el(
						'strong',
						null,
						pending.status
					)
				),
				! pending.is_yours && pending.author_name
					? el(
							'p',
							{ className: 'dpma-version-panel__subtle' },
							formatPositional( I18N.pendingBy, pending.author_name )
					  )
					: null,
				/* LEAD-8 — when approval makes a go-live candidate live is part of
				   what is approved. The line is the classic box's own, translated
				   by PHP ('' when the change is not a go-live candidate). */
				'string' === typeof pending.go_live && '' !== pending.go_live
					? el(
							'p',
							{
								className:
									'dpma-pending-go-live dpma-version-panel__line',
							},
							pending.go_live
					  )
					: null,
				locked
					? el(
							'p',
							{
								className:
									'dpma-pending-locked dpma-version-panel__line',
							},
							formatPositional(
								I18N.lockedReason,
								pendingAuthor,
								pending.version,
								pending.submitted
							)
					  )
					: null,
				el(
					'div',
					{ className: 'dpma-pending-block__actions' },
					previewUrl
						? el(
								Button,
								{
									variant: 'link',
									className: 'dpma-pending-preview',
									href: previewUrl,
									target: '_blank',
									rel: 'noopener noreferrer',
								},
								I18N.pendingPreview,
								el(
									'span',
									{ className: 'screen-reader-text' },
									' ' + I18N.opensNewTab
								)
						  )
						: null,
					canApproveDirect
						? el(
								Button,
								{
									variant: 'primary',
									className: 'dpma-pending-approve',
									onClick: () => setDecision( 'approve' ),
								},
								I18N.approve
						  )
						: null,
					canDecide
						? el(
								Button,
								{
									variant: 'secondary',
									isDestructive: true,
									className: 'dpma-pending-reject',
									onClick: () => setDecision( 'reject' ),
								},
								I18N.reject
						  )
						: null,
					CAN_APPROVE && APPROVALS_URL
						? el(
								Button,
								{
									variant: 'link',
									className: 'dpma-pending-queue',
									href: APPROVALS_URL,
								},
								I18N.openApprovals
						  )
						: null
				),
				/* Approve is withheld from a user who may still reject: say why
				   and who can approve. The sentence is the server's, already
				   translated (approve_withheld_note()). */
				canDecide &&
				! canApproveDirect &&
				'string' === typeof pending.approve_withheld_note &&
				'' !== pending.approve_withheld_note
					? el(
							'p',
							{
								className:
									'dpma-pending-approve-withheld dpma-version-panel__subtle',
							},
							pending.approve_withheld_note
					  )
					: null
		  )
		: null;

	const outcomeLine = outcome
		? el(
				'div',
				{ key: 'outcome', className: 'dpma-last-outcome' },
				el(
					'p',
					{ className: 'dpma-version-panel__line' },
					formatPositional(
						'rejected' === outcome.outcome
							? I18N.lastRejected
							: I18N.lastApproved,
						outcome.version,
						outcome.by_name || I18N.theOwner,
						outcome.date
					)
				),
				'rejected' === outcome.outcome && outcome.reason
					? el(
							'p',
							{ className: 'dpma-version-panel__subtle' },
							formatPositional( I18N.lastReason, outcome.reason )
					  )
					: null
		  )
		: null;

	return el(
		PluginDocumentSettingPanel,
		{
			name: 'dpma-version-panel',
			title: I18N.panelTitle,
			className: 'dpma-version-panel',
		},
		pendingBlock,
		currentVersion && ! firstPublish
			? el(
					'p',
					{ key: 'current', className: 'dpma-version-panel__line' },
					formatPositional( I18N.currentLabel, currentVersion )
			  )
			: null,
		outcomeLine,
		el(
			'p',
			{ key: 'help', className: 'dpma-version-panel__subtle' },
			I18N.help
		),
		el( VersionEntryForm, {
			key: 'form',
			reviewState,
			intent,
			setIntent: ( next ) => editPost( { [ INTENT_FIELD ]: next } ),
			currentVersion,
			firstPublish,
		} ),
		HISTORY_PATH && ! firstPublish
			? el(
					Button,
					{
						key: 'history',
						ref: historyButtonRef,
						variant: 'secondary',
						className: 'dpma-version-panel__history',
						onClick: () => setHistoryOpen( true ),
					},
					I18N.historyButton
			  )
			: null,
		historyOpen
			? el( HistoryModal, {
					key: 'history-modal',
					onClose: () => setHistoryOpen( false ),
			  } )
			: null,
		decision && pending
			? el( DecisionModal, {
					key: 'decision',
					kind: decision,
					postId,
					version: pending.version,
					fingerprint: pending.fingerprint,
					onClose: () => setDecision( null ),
					onDone: onDecided,
			  } )
			: null
	);
}

/**
 * S1-1 / F25-01 — tell a user whose publish will be held, before the click,
 * that publishing sends the document for approval (the button label stays
 * core's). Driven by `dpma_review_state.first_publish_needs_approval`.
 *
 * @return {Object|null} Pre-publish panel, or null.
 */
function FirstPublishNotice() {
	const { postType, reviewState } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		const post = editor.getCurrentPost();
		return {
			postType: editor.getCurrentPostType(),
			reviewState: ( post && post.dpma_review_state ) || null,
		};
	}, [] );

	if (
		! PluginPrePublishPanel ||
		postType !== POST_TYPE ||
		! reviewState ||
		! reviewState.first_publish_needs_approval
	) {
		return null;
	}

	return el(
		PluginPrePublishPanel,
		{
			title: I18N.prePublishTitle,
			initialOpen: true,
			className: 'dpma-first-publish-notice',
		},
		el(
			'p',
			null,
			formatPositional( I18N.prePublishBody, reviewState.owner_name || I18N.anApprover )
		)
	);
}

/**
 * Initialise the panel after WP core scripts are ready.
 */
export function init() {
	window.wp.domReady( () => {
		registerPlugin( 'dpma-version-panel', {
			render: VersionPanel,
			icon: null,
		} );
		registerPlugin( 'dpma-first-publish-notice', {
			render: FirstPublishNotice,
			icon: null,
		} );
	} );
}

// ES modules are implicitly deferred — DOM is ready when this runs.
init();
