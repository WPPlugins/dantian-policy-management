/**
 * Configuration helper for reading inline JSON config blocks.
 *
 * PHP outputs: <script type="application/json" id="dpma-xxx-config">{...}</script>
 * JS reads:   import { getConfig } from 'dpma-config';
 *             const data = getConfig('dpma-xxx-config');
 *
 * @module dpma-config
 * @package
 */

/**
 * Read configuration data from a JSON script element in the DOM.
 *
 * @param {string} elementId - The ID of the <script type="application/json"> element.
 * @return {Object} Parsed configuration object, or empty object if not found.
 */
export function getConfig(elementId) {
	const el = document.getElementById(elementId);

	if (!el) {
		return {};
	}

	let parsed;
	try {
		parsed = JSON.parse(el.textContent);
	} catch (e) {
		return {};
	}

	/* Valid JSON that is not an object was the unguarded third case. An island
	   containing `null`, `[]`, `"x"` or `42` used to be returned as-is, and
	   every consumer then does `config.i18n || {}` or destructures it — which
	   throws a TypeError on `null` and silently yields `undefined` on the
	   others. Most consumers call this at MODULE EVALUATION, so the throw takes
	   the whole module down rather than degrading one feature (audit
	   2026-08-12, JS-C-12). Mirrors parseJSONResponse() in fetch-helpers.js. */
	if (
		null === parsed ||
		'object' !== typeof parsed ||
		Array.isArray( parsed )
	) {
		return {};
	}

	/* Strip the prototype-pollution keys once, here, so consumers that
	   Object.assign() this over a defaults literal (version-panel.js,
	   acknowledgement-panel.js) do not each have to. Bracket notation and an
	   own-property test, deliberately: JSON.parse is the one path that creates
	   `__proto__` as a real OWN data property rather than the inherited
	   accessor, and dot notation would blur which of the two is being removed. */
	[ '__proto__', 'constructor', 'prototype' ].forEach( function ( key ) {
		if ( Object.prototype.hasOwnProperty.call( parsed, key ) ) {
			delete parsed[ key ];
		}
	} );

	return parsed;
}
