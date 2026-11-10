/**
 * Acknowledgement content & quiz modal for the Block Editor (FREE-L11).
 *
 * Opened from the Acknowledgement panel's "Edit content & quiz" button. It is
 * the block editor's home for the acknowledgement CONTENT — the introduction
 * (TinyMCE, owner decision Q3: full parity with the classic box), the checkbox
 * statement — and the comprehension quiz. The classic "Acknowledgement Content
 * & Comprehension" box is classic-editor only (`__back_compat_meta_box`).
 *
 * Every edit goes into the editor's own state through editPost(): the intro
 * and statement as REST post meta (`dpma_ack_intro_text`,
 * `dpma_ack_custom_text`), the quiz as the edit-context REST field
 * `dpma_comprehension`, which the server writes through
 * Comprehension::save_settings() — the writer the classic box uses, with the
 * P09-02 merge (`known_ids`: the question IDs this editor was opened with) and
 * tombstones. Nothing is saved until the editor's Update; "Done" only closes.
 * These edits are not approval-gated (owner decision Q2).
 *
 * Questions are keyed by a stable id minted when they are added (dpma-row-list
 * rule 1), never by their position, so a removal cannot re-key a neighbour.
 *
 * i18n: strings come from the PHP-emitted `dpma-ack-content-modal-config` island
 * (printed by CPT_Manager::ack_content_modal_config()), never from wp-i18n — a
 * Script Module cannot depend on that classic script.
 *
 * @module @dpma/ack-content-modal
 * @package
 */

import { getConfig } from 'dpma-config';
import { announceToScreenReader, fillTokens } from 'dpma-utils';

const MODAL = getConfig( 'dpma-ack-content-modal-config' );
const I18N = MODAL.i18n || {};

/** Question types Comprehension::question_shape() accepts. */
const TYPE_SINGLE = 'single_choice';
const TYPE_TF = 'true_false';
const TYPE_MULTI = 'multi_choice';

/** Option bounds Comprehension::question_shape() enforces (True/False: exactly 2). */
const MIN_OPTIONS = 2;
const MAX_OPTIONS = 6;

/** The quiz field and the two content meta keys this modal writes. */
const QUIZ_FIELD = 'dpma_comprehension';
const INTRO_KEY = 'dpma_ack_intro_text';
const STATEMENT_KEY = 'dpma_ack_custom_text';

/** Pause in typing, in ms, before the intro editor reports its HTML up. */
const INTRO_DEBOUNCE_MS = 250;

const {
	createElement: el,
	memo,
	useCallback,
	useEffect,
	useLayoutEffect,
	useMemo,
	useRef,
} = window.wp.element;
const { useSelect, useDispatch } = window.wp.data;
const {
	Button,
	CheckboxControl,
	Modal,
	SelectControl,
	TextareaControl,
	TextControl,
} = window.wp.components;

/* ---------------------------------------------------------------------- */
/* Pool helpers                                                            */
/* ---------------------------------------------------------------------- */

/**
 * A new opaque question id, in the server's `q_` + 12 hex shape
 * (Comprehension::generate_question_id()).
 *
 * @return {string} Id.
 */
function newQuestionId() {
	const bytes = new Uint8Array( 6 );
	window.crypto.getRandomValues( bytes );
	return (
		'q_' +
		Array.from( bytes, ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' )
	);
}

/**
 * The True / False option texts (saved as the options and shown to learners).
 *
 * @return {string[]} Two option texts.
 */
function trueFalseOptions() {
	return [ I18N.optionTrue || '', I18N.optionFalse || '' ];
}

/**
 * Normalise one question (from the server or this editor) to
 * the shape this editor renders. The server re-validates on save.
 *
 * @param {Object} raw - Question.
 * @return {{id: string, type: string, question: string, options: string[], correct: number|number[]}} Question.
 */
function normaliseQuestion( raw ) {
	const q = raw && 'object' === typeof raw ? raw : {};
	const type = [ TYPE_SINGLE, TYPE_TF, TYPE_MULTI ].includes( q.type )
		? q.type
		: TYPE_SINGLE;
	let options = Array.isArray( q.options ) ? q.options.map( String ) : [];
	if ( TYPE_TF === type ) {
		options = trueFalseOptions();
	} else {
		while ( options.length < MIN_OPTIONS ) {
			options.push( '' );
		}
		options = options.slice( 0, MAX_OPTIONS );
	}
	let correct;
	if ( TYPE_MULTI === type ) {
		const list = Array.isArray( q.correct ) ? q.correct : [ q.correct ];
		correct = list
			.map( Number )
			.filter( ( n ) => Number.isInteger( n ) && n >= 0 && n < options.length );
	} else {
		const n = Number( Array.isArray( q.correct ) ? q.correct[ 0 ] : q.correct );
		correct = Number.isInteger( n ) && n >= 0 && n < options.length ? n : 0;
	}
	return {
		id: q.id ? String( q.id ) : newQuestionId(),
		type,
		question: String( q.question ?? '' ),
		options,
		correct,
	};
}

/**
 * Normalised questions by the object they came from, so a question keeps ONE
 * identity across reads and renders (a memoised row compares it by reference).
 * Each result is also its own key: the editor store holds the objects
 * writeQuizLive() wrote back, so without that the next read would treat a
 * normalised question as new raw input and mint another copy of it.
 *
 * The cached objects are shared: nothing may mutate them (QuestionRow spreads).
 */
const NORMALISED = new WeakMap();

/**
 * normaliseQuestion() through NORMALISED. A non-object cannot be a WeakMap key,
 * so it is normalised afresh (as the empty question it stands for).
 *
 * @param {Object} raw - Question.
 * @return {Object} Normalised question, the same object for the same input.
 */
function normaliseCached( raw ) {
	if ( ! raw || 'object' !== typeof raw ) {
		return normaliseQuestion( raw );
	}
	let normalised = NORMALISED.get( raw );
	if ( ! normalised ) {
		normalised = normaliseQuestion( raw );
		NORMALISED.set( raw, normalised );
		NORMALISED.set( normalised, normalised );
	}
	return normalised;
}

/**
 * Whether the server would keep a question (Comprehension::question_shape()).
 *
 * @param {Object} q - Normalised question.
 * @return {boolean} Complete.
 */
function isComplete( q ) {
	const options = q.options.slice();
	while ( options.length && '' === options[ options.length - 1 ].trim() ) {
		options.pop();
	}
	if ( '' === q.question.trim() || options.length < MIN_OPTIONS ) {
		return false;
	}
	if ( options.some( ( o ) => '' === o.trim() ) ) {
		return false;
	}
	return TYPE_MULTI === q.type
		? q.correct.some( ( n ) => n < options.length )
		: q.correct < options.length;
}

/**
 * Change a question's type, keeping what still fits.
 *
 * @param {Object} q    - Question.
 * @param {string} type - New type.
 * @return {Object} New question.
 */
function withType( q, type ) {
	if ( TYPE_TF === type ) {
		const single = Array.isArray( q.correct ) ? q.correct[ 0 ] ?? 0 : q.correct;
		return { ...q, type, options: trueFalseOptions(), correct: single > 1 ? 0 : single };
	}
	const options =
		TYPE_TF === q.type ? [ '', '' ] : q.options.slice( 0, MAX_OPTIONS );
	if ( TYPE_MULTI === type ) {
		const list = Array.isArray( q.correct ) ? q.correct : [ q.correct ];
		return { ...q, type, options, correct: list.filter( ( n ) => n < options.length ) };
	}
	const single = Array.isArray( q.correct ) ? q.correct[ 0 ] ?? 0 : q.correct;
	return { ...q, type, options, correct: single < options.length ? single : 0 };
}

/**
 * The quiz field as the editor holds it RIGHT NOW (not a render-time
 * snapshot), every field the writer spreads read live, so writes made in the
 * same tick compose instead of clobbering each other.
 *
 * @return {{enabled: boolean, show_count: number, passing_pct: number, pool: Object[], known_ids: string[]}} Quiz.
 */
function readQuiz() {
	const editor = window.wp.data.select( 'core/editor' );
	const edited = editor.getEditedPostAttribute( QUIZ_FIELD );
	const base = edited && 'object' === typeof edited ? edited : {};
	const saved = ( editor.getCurrentPost() || {} )[ QUIZ_FIELD ];
	/* P09-02: the IDs the editor was opened with — the last-saved pool's —
	   so the server keeps a question added elsewhere since and does not bring
	   back one removed here. */
	return {
		enabled: !! base.enabled,
		show_count: Number( base.show_count ) || 0,
		passing_pct: Number( base.passing_pct ) || 0,
		pool: Array.isArray( base.pool ) ? base.pool.map( normaliseCached ) : [],
		known_ids: saved && Array.isArray( saved.known_ids ) ? saved.known_ids : [],
	};
}

/**
 * Write the whole quiz field (the server's writer takes it as one input),
 * starting from the live value. editPost() is synchronous to the store.
 *
 * @param {Object} changes - Keys of the quiz to change.
 */
function writeQuizLive( changes ) {
	const current = readQuiz();
	window.wp.data.dispatch( 'core/editor' ).editPost( {
		[ QUIZ_FIELD ]: { ...current, ...changes, known_ids: current.known_ids },
	} );
}

/**
 * Move focus to the logical neighbour of a control that a list mutation
 * unmounted (React drops the focused node, so focus would fall to <body>,
 * outside the modal's focus constraint). Resolved by position AFTER the write:
 * options are keyed by index, so node identity cannot be carried across it.
 *
 * Question removed: the question now at its old position, else the one before
 * it, else "Add question". Option removed: the option now at its old index,
 * else that question's "Add option", else its question text.
 *
 * @param {Element} root   - The quiz section container.
 * @param {Object}  target - { kind: 'question', index } | { kind: 'option', qid, index }.
 * @param {Array}   pool   - The pool as written.
 */
function moveFocusAfterRemoval( root, target, pool ) {
	const byId = ( id ) =>
		Array.from( root.querySelectorAll( '[data-dpma-q-id]' ) ).find(
			( node ) => node.getAttribute( 'data-dpma-q-id' ) === id
		);
	const focus = ( node ) => {
		if ( node && 'function' === typeof node.focus ) {
			node.focus();
			return true;
		}
		return false;
	};

	if ( 'question' === target.kind ) {
		const next = pool[ target.index ] || pool[ target.index - 1 ];
		const box = next ? byId( next.id ) : null;
		if ( focus( box && box.querySelector( '.dpma-ack-modal__question-text textarea' ) ) ) {
			return;
		}
		focus( root.querySelector( '[data-dpma-focus="add-question"]' ) );
		return;
	}

	const box = byId( target.qid );
	if ( ! box ) {
		focus( root.querySelector( '[data-dpma-focus="add-question"]' ) );
		return;
	}
	const inputs = box.querySelectorAll( '.dpma-ack-modal__option-text input' );
	if (
		focus( inputs[ target.index ] ) ||
		focus( box.querySelector( '[data-dpma-focus="add-option"]' ) )
	) {
		return;
	}
	focus( box.querySelector( '.dpma-ack-modal__question-text textarea' ) );
}

/* ---------------------------------------------------------------------- */
/* Components                                                              */
/* ---------------------------------------------------------------------- */

/**
 * The introduction editor: core's classic editor (TinyMCE) in the modal, the
 * same pattern as core's Classic block modal. The textarea is uncontrolled —
 * TinyMCE owns it once initialised — and every change is reported up.
 *
 * Without the classic editor scripts (a site that dequeued them) the textarea
 * itself is the editor (plan §6 risk 7 fallback).
 *
 * @param {Object}   props          - Props.
 * @param {string}   props.value    - Initial HTML.
 * @param {Function} props.onChange - ( html ) => void.
 * @return {Object} Element.
 */
function IntroEditor( { value, onChange } ) {
	const idRef = useRef( 'dpma-ack-intro-' + newQuestionId() );
	const onChangeRef = useRef( onChange );
	onChangeRef.current = onChange;
	const id = idRef.current;

	useEffect( () => {
		const oldEditor = window.wp.oldEditor;
		const l10n = window.wpEditorL10n && window.wpEditorL10n.tinymce;
		if ( ! oldEditor || ! window.tinymce || ! l10n ) {
			return undefined;
		}
		window.tinymce.EditorManager.overrideDefaults( {
			base_url: l10n.baseURL,
			suffix: l10n.suffix,
		} );

		// Serialising the editor and dispatching editPost re-renders the modal and
		// the sidebar panel, so report at most once per pause in typing, and only
		// when the HTML really differs from what was last reported (core's Classic
		// block does the same). `flush` reports at once: it runs on blur and
		// before the editor is removed, so the last keystrokes are never lost.
		let current = null;
		let lastValue = null;
		let timer = null;
		const flush = () => {
			if ( null !== timer ) {
				clearTimeout( timer );
				timer = null;
			}
			if ( ! current || current.removed ) {
				return;
			}
			const html = current.getContent();
			if ( html !== lastValue ) {
				lastValue = html;
				onChangeRef.current( html );
			}
		};
		const schedule = () => {
			if ( null !== timer ) {
				clearTimeout( timer );
			}
			timer = setTimeout( flush, INTRO_DEBOUNCE_MS );
		};

		oldEditor.initialize( id, {
			tinymce: {
				...l10n.settings,
				setup( editor ) {
					current = editor;
					// The loaded content is the baseline, so a key that changes
					// nothing (arrows, modifiers) never dirties the post.
					editor.on( 'init', () => {
						lastValue = editor.getContent();
					} );
					// Typing, toolbar commands (an undo level is a change), undo,
					// redo and paste; not SetContent, which fires on load and would
					// dirty the post.
					editor.on( 'input change undo redo paste', schedule );
					editor.on( 'blur', flush );
				},
			},
		} );
		return () => {
			flush();
			current = null;
			oldEditor.remove( id );
		};
	}, [ id ] );

	return el(
		'div',
		{ className: 'dpma-ack-modal__field dpma-ack-modal__intro' },
		el( 'label', { htmlFor: id, className: 'dpma-ack-modal__label' }, I18N.introLabel ),
		el( 'textarea', {
			id,
			className: 'wp-editor-area dpma-ack-modal__intro-text',
			rows: 6,
			defaultValue: value,
			'aria-describedby': id + '-help',
			onChange: ( event ) => onChangeRef.current( event.target.value ),
		} ),
		el(
			'p',
			{ id: id + '-help', className: 'dpma-ack-modal__help' },
			I18N.introHelp
		)
	);
}

/**
 * One question editor row.
 *
 * @param {Object}   props              - Props.
 * @param {Object}   props.question     - Normalised question.
 * @param {number}   props.position     - 1-based position (labels only, never identity).
 * @param {Function} props.onChange     - ( id, question ) => void.
 * @param {Function} props.onRemove     - ( id ) => void.
 * @param {Function} props.onFocusAfter - ( target ) => void; names where focus goes once the next write lands.
 * @return {Object} Element.
 */
const QuestionRow = memo( function QuestionRow( {
	question: q,
	position,
	onChange: onChangeById,
	onRemove: onRemoveById,
	onFocusAfter,
} ) {
	const onChange = ( next ) => onChangeById( q.id, next );
	const isMulti = TYPE_MULTI === q.type;
	const isTf = TYPE_TF === q.type;
	const groupName = 'dpma-ack-modal-correct-' + q.id;
	let hint = I18N.hintSingleChoice;
	if ( isTf ) {
		hint = I18N.hintTrueFalse;
	} else if ( isMulti ) {
		hint = I18N.hintMultiChoice;
	}

	const setOption = ( index, text ) =>
		onChange( {
			...q,
			options: q.options.map( ( o, i ) => ( i === index ? text : o ) ),
		} );

	const setCorrect = ( index, on ) => {
		if ( isMulti ) {
			const next = new Set( q.correct );
			if ( on ) {
				next.add( index );
			} else {
				next.delete( index );
			}
			onChange( { ...q, correct: Array.from( next ).sort( ( a, b ) => a - b ) } );
		} else if ( on ) {
			onChange( { ...q, correct: index } );
		}
	};

	const removeOption = ( index ) => {
		onFocusAfter( { kind: 'option', qid: q.id, index } );
		const options = q.options.filter( ( o, i ) => i !== index );
		let correct;
		if ( isMulti ) {
			correct = q.correct
				.filter( ( n ) => n !== index )
				.map( ( n ) => ( n > index ? n - 1 : n ) );
		} else if ( q.correct === index ) {
			correct = 0;
		} else {
			correct = q.correct > index ? q.correct - 1 : q.correct;
		}
		onChange( { ...q, options, correct } );
	};

	const optionRows = q.options.map( ( text, index ) => {
		const number = { number: index + 1 };
		const checked = isMulti ? q.correct.includes( index ) : q.correct === index;
		return el(
			'div',
			{ key: index, className: 'dpma-ack-modal__option' },
			el( 'input', {
				type: isMulti ? 'checkbox' : 'radio',
				name: groupName,
				className: 'dpma-ack-modal__correct',
				checked,
				'aria-label': fillTokens( I18N.optionCorrectLabel || '', number ),
				onChange: ( event ) => setCorrect( index, event.target.checked ),
			} ),
			el( TextControl, {
				className: 'dpma-ack-modal__option-text',
				label: fillTokens( I18N.optionLabel || '', number ),
				hideLabelFromVision: true,
				placeholder: I18N.optionPlaceholder,
				value: text,
				readOnly: isTf,
				onChange: ( val ) => setOption( index, val ),
				__nextHasNoMarginBottom: true,
				__next40pxDefaultSize: true,
			} ),
			! isTf && q.options.length > MIN_OPTIONS
				? el(
						Button,
						{
							variant: 'tertiary',
							isDestructive: true,
							size: 'small',
							className: 'dpma-ack-modal__option-remove',
							label: fillTokens( I18N.removeOption || '', number ),
							showTooltip: false,
							// no-js-exempt: block-editor modal control; the quiz is authored in React editor state and saved by the editor's Update, so it has no non-JS surface.
							onClick: () => removeOption( index ),
						},
						'×'
				  )
				: null
		);
	} );

	return el(
		'fieldset',
		{ className: 'dpma-ack-modal__question', 'data-dpma-q-id': q.id },
		el(
			'legend',
			{ className: 'dpma-ack-modal__question-legend' },
			fillTokens( I18N.questionHeading || '', { number: position } )
		),
		el( TextareaControl, {
			className: 'dpma-ack-modal__question-text',
			label: fillTokens( I18N.questionLabel || '', { number: position } ),
			placeholder: I18N.questionPlaceholder,
			value: q.question,
			rows: 2,
			onChange: ( val ) => onChange( { ...q, question: val } ),
			__nextHasNoMarginBottom: true,
		} ),
		el( SelectControl, {
			label: I18N.typeLabel,
			value: q.type,
			options: [
				{ value: TYPE_SINGLE, label: I18N.typeSingle },
				{ value: TYPE_TF, label: I18N.typeTrueFalse },
				{ value: TYPE_MULTI, label: I18N.typeMulti },
			],
			onChange: ( val ) => onChange( withType( q, val ) ),
			__nextHasNoMarginBottom: true,
			__next40pxDefaultSize: true,
		} ),
		el(
			'div',
			{ className: 'dpma-ack-modal__options', role: 'group', 'aria-label': hint },
			optionRows
		),
		el( 'p', { className: 'dpma-ack-modal__help' }, hint ),
		el(
			'div',
			{ className: 'dpma-ack-modal__question-actions' },
			! isTf && q.options.length < MAX_OPTIONS
				? el(
						Button,
						{
							variant: 'secondary',
							size: 'small',
							'data-dpma-focus': 'add-option',
							// no-js-exempt: block-editor modal control; the quiz is authored in React editor state and saved by the editor's Update, so it has no non-JS surface.
							onClick: () => onChange( { ...q, options: [ ...q.options, '' ] } ),
						},
						I18N.addOption
				  )
				: null,
			el(
				Button,
				{
					variant: 'tertiary',
					isDestructive: true,
					size: 'small',
					// no-js-exempt: block-editor modal control; the quiz is authored in React editor state and saved by the editor's Update, so it has no non-JS surface.
					onClick: () => onRemoveById( q.id ),
				},
				I18N.removeQuestion
			)
		),
		isComplete( q )
			? null
			: el( 'p', { className: 'dpma-ack-modal__incomplete' }, I18N.incompleteQuestion )
	);
} );

/**
 * The acknowledgement content & quiz modal.
 *
 * @param {Object}   props         - Props.
 * @param {Function} props.onClose - Close the modal (focus returns to the trigger).
 * @return {Object} Element.
 */
export function AckContentModal( { onClose } ) {
	const { meta, quiz } = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		return {
			meta: editor.getEditedPostAttribute( 'meta' ) || {},
			quiz: editor.getEditedPostAttribute( QUIZ_FIELD ),
		};
	}, [] );
	const { editPost } = useDispatch( 'core/editor' );

	const base = quiz && 'object' === typeof quiz ? quiz : {};
	const rawPool = base.pool;
	const pool = useMemo(
		() => ( Array.isArray( rawPool ) ? rawPool.map( normaliseCached ) : [] ),
		[ rawPool ]
	);
	const enabled = !! base.enabled;
	const showCount = Number( base.show_count ) || 0;
	const passingPct = Number( base.passing_pct ) || 0;

	const writeQuiz = writeQuizLive;

	/* The row callbacks read the live pool (not this render's), so they keep
	   one identity across renders and a memoised row is not re-rendered by them. */
	const focusAfter = useRef( null );
	const setQuestion = useCallback(
		( id, next ) =>
			writeQuizLive( {
				pool: readQuiz().pool.map( ( q ) => ( q.id === id ? next : q ) ),
			} ),
		[]
	);
	const setFocusAfter = useCallback( ( target ) => {
		focusAfter.current = target;
	}, [] );

	const addQuestion = () => {
		writeQuizLive( { pool: [ ...readQuiz().pool, normaliseQuestion( {} ) ] } );
		announceToScreenReader( I18N.questionAdded || '' );
	};

	const removeQuestion = useCallback( ( id ) => {
		const live = readQuiz().pool;
		focusAfter.current = {
			kind: 'question',
			index: live.findIndex( ( q ) => q.id === id ),
		};
		writeQuizLive( { pool: live.filter( ( q ) => q.id !== id ) } );
		announceToScreenReader( I18N.questionRemoved || '' );
	}, [] );

	/* Where focus goes once a removal's write has rendered (see moveFocusAfterRemoval). */
	const quizRef = useRef( null );
	useLayoutEffect( () => {
		const target = focusAfter.current;
		if ( ! target || ! quizRef.current ) {
			return;
		}
		focusAfter.current = null;
		moveFocusAfterRemoval( quizRef.current, target, pool );
	}, [ pool ] );

	const quizConfig = enabled
		? el(
				'div',
				{ className: 'dpma-ack-modal__quiz-config', ref: quizRef },
				el(
					'div',
					{ className: 'dpma-ack-modal__inline' },
					el( TextControl, {
						type: 'number',
						min: 1,
						max: 20,
						label: I18N.showCountLabel,
						help: I18N.showCountHelp,
						placeholder: String( MODAL.defaultShowCount ?? '' ),
						value: showCount > 0 ? String( showCount ) : '',
						onChange: ( val ) => writeQuiz( { show_count: Math.max( 0, parseInt( val, 10 ) || 0 ) } ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} ),
					el( TextControl, {
						type: 'number',
						min: 1,
						max: 100,
						label: I18N.passingLabel,
						help: I18N.passingHelp,
						placeholder: String( MODAL.defaultPassingPct ?? '' ),
						value: passingPct > 0 ? String( passingPct ) : '',
						onChange: ( val ) => writeQuiz( { passing_pct: Math.max( 0, parseInt( val, 10 ) || 0 ) } ),
						__nextHasNoMarginBottom: true,
						__next40pxDefaultSize: true,
					} )
				),
				pool.length
					? null
					: el( 'p', { className: 'dpma-ack-modal__help' }, I18N.noQuestions ),
				pool.map( ( q, index ) =>
					el( QuestionRow, {
						key: q.id,
						question: q,
						position: index + 1,
						onChange: setQuestion,
						onRemove: removeQuestion,
						onFocusAfter: setFocusAfter,
					} )
				),
				el(
					Button,
					{
						variant: 'secondary',
						className: 'dpma-ack-modal__add-question',
						'data-dpma-focus': 'add-question',
						// no-js-exempt: block-editor modal control; the quiz is authored in React editor state and saved by the editor's Update, so it has no non-JS surface.
						onClick: addQuestion,
					},
					I18N.addQuestion
				)
		  )
		: null;

	return el(
		Modal,
		{
			title: I18N.title,
			className: 'dpma-ack-modal',
			onRequestClose: onClose,
			// TinyMCE's own dialogs (links) open outside the modal.
			shouldCloseOnClickOutside: false,
		},
		el( IntroEditor, {
			value: String( meta[ INTRO_KEY ] ?? '' ),
			onChange: ( html ) => editPost( { meta: { [ INTRO_KEY ]: html } } ),
		} ),
		el( TextareaControl, {
			className: 'dpma-ack-modal__field',
			label: I18N.statementLabel,
			help: I18N.statementHelp,
			value: String( meta[ STATEMENT_KEY ] ?? '' ),
			rows: 3,
			onChange: ( val ) => editPost( { meta: { [ STATEMENT_KEY ]: val } } ),
			__nextHasNoMarginBottom: true,
		} ),
		el(
			'section',
			{ className: 'dpma-ack-modal__quiz', 'aria-labelledby': 'dpma-ack-modal-quiz-heading' },
			el( 'h2', { id: 'dpma-ack-modal-quiz-heading', className: 'dpma-ack-modal__heading' }, I18N.quizHeading ),
			el( 'p', { className: 'dpma-ack-modal__help' }, I18N.quizIntro ),
			el( CheckboxControl, {
				label: I18N.quizEnable,
				help: I18N.quizEnableHelp,
				checked: enabled,
				onChange: ( on ) => writeQuiz( { enabled: on } ),
				__nextHasNoMarginBottom: true,
			} ),
			quizConfig
		),
		el( 'p', { className: 'dpma-ack-modal__help' }, I18N.savedOnUpdate ),
		el(
			'div',
			{ className: 'dpma-ack-modal__actions' },
			el( Button, { variant: 'primary', onClick: onClose }, I18N.done )
		)
	);
}
