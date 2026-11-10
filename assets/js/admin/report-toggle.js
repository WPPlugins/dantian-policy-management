/**
 * Report Type Toggle Module.
 *
 * Shows/hides user or policy select fields based on report type radio.
 * Extracted from class-acknowledgements-admin.php inline script.
 *
 * @module @dpma/report-toggle
 * @package
 */

import { getConfig } from 'dpma-config';
import { announceToScreenReader } from 'dpma-utils';

function init() {
	const config = getConfig('dpma-report-toggle-config');
	const i18n = config.i18n || {};

	const radios = document.querySelectorAll('input[name="report_type"]');
	const userSelect = document.querySelector('.dpma-user-select');
	const policySelect = document.querySelector('.dpma-policy-select');
	const campaignSelect = document.querySelector('.dpma-campaign-select');

	if (
		radios.length === 0 ||
		!userSelect ||
		!policySelect ||
		!campaignSelect
	) {
		return;
	}

	function show(el) {
		// The server renders every row visible and tags the inactive ones
		// `dpma-js-collapsed`, which only hides them while the page runs scripts
		// (`body.js`); the class is what has to come off or go on.
		el.classList.remove('dpma-js-collapsed');
		el.removeAttribute('aria-hidden');
	}

	function hide(el) {
		el.classList.add('dpma-js-collapsed');
		el.setAttribute('aria-hidden', 'true');
	}

	function applyVisibility(value) {
		if (value === 'user') {
			show(userSelect);
			hide(policySelect);
			hide(campaignSelect);
		} else if (value === 'policy') {
			hide(userSelect);
			show(policySelect);
			hide(campaignSelect);
		} else {
			hide(userSelect);
			hide(policySelect);
			show(campaignSelect);
		}
	}

	function announceSelection(value) {
		if (value === 'user') {
			announceToScreenReader(
				i18n.userReportSelected || ''
			);
		} else if (value === 'policy') {
			announceToScreenReader(
				i18n.policyReportSelected || ''
			);
		} else {
			announceToScreenReader(
				i18n.campaignReportSelected || ''
			);
		}
	}

	radios.forEach(function (radio) {
		radio.addEventListener('change', function () {
			applyVisibility(this.value);
			announceSelection(this.value);
		});
	});

	// Sync visibility to whichever radio is checked on load. The PHP
	// template already renders the matching state server-side, but the
	// browser can restore a different radio selection from bfcache/
	// autofill without a fresh server render — keep the client in sync
	// with the actual control state, silently (no announcement on load).
	const checkedRadio = document.querySelector(
		'input[name="report_type"]:checked'
	);
	if (checkedRadio) {
		applyVisibility(checkedRadio.value);
	}
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', init);
} else {
	init();
}
