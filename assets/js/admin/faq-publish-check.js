/**
 * FAQ pre-publish check for the Block Editor.
 *
 * A FAQ with no source document is private: only people who can edit it see it.
 * That rule is right, but the only hint sat in the FAQ Settings box. This adds a
 * pre-publish panel that says so before the author publishes. It warns and never
 * blocks publishing.
 *
 * The Source Document box is a classic meta box, so its value is not in the editor
 * store. The panel reads the box's <select> and follows its `change` events; with
 * no <select> on the page (the box is hidden in Screen Options) it falls back to
 * the value the server printed. The classic editor has no pre-publish panel: the
 * server prints the same sentence as an admin notice there, so nothing depends on
 * this script.
 *
 * @module dpma-faq-publish-check
 * @package
 */

import { getConfig } from 'dpma-config';

const config = getConfig( 'dpma-faq-publish-check-config' );
const I18N = config.i18n || {};
const SELECT_ID = '_dpma_faq_source_document_id';
const PLUGIN_NAME = 'dpma-faq-publish-check';

const { registerPlugin } = window.wp.plugins;
const PluginPrePublishPanel =
	window.wp.editor?.PluginPrePublishPanel ||
	window.wp.editPost?.PluginPrePublishPanel;
const { createElement: el, useEffect, useState } = window.wp.element;

/**
 * The linked document's id as the Source Document box holds it right now.
 *
 * @return {number} 0 when nothing is linked.
 */
function currentSourceId() {
	const select = document.getElementById( SELECT_ID );
	const raw = select ? select.value : config.sourceId;
	const id = parseInt( raw, 10 );
	return Number.isFinite( id ) && id > 0 ? id : 0;
}

/**
 * Pre-publish panel shown while no source document is linked.
 *
 * @return {?Object} The panel, or null when a document is linked.
 */
function FaqPublishCheck() {
	const [ sourceId, setSourceId ] = useState( currentSourceId );

	useEffect( () => {
		const onChange = ( event ) => {
			if ( event.target && SELECT_ID === event.target.id ) {
				setSourceId( currentSourceId() );
			}
		};
		/* Delegated, so a box mounted after this panel is still heard. */
		document.addEventListener( 'change', onChange );
		setSourceId( currentSourceId() );
		return () => document.removeEventListener( 'change', onChange );
	}, [] );

	if ( sourceId > 0 || ! PluginPrePublishPanel || ! I18N.text ) {
		return null;
	}
	return el(
		PluginPrePublishPanel,
		{
			title: I18N.title,
			initialOpen: true,
			className: 'dpma-faq-publish-check',
		},
		el( 'p', null, I18N.text )
	);
}

/**
 * Register the panel.
 *
 * @return {void}
 */
export function init() {
	window.wp.domReady( () => {
		registerPlugin( PLUGIN_NAME, {
			render: FaqPublishCheck,
			icon: null,
		} );
	} );
}

// ES modules are implicitly deferred — DOM is ready when this runs.
init();
