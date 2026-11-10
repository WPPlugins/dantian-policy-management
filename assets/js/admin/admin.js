/**
 * Admin Meta Box Module.
 *
 * Handles the version-number preview on the document edit screen and the
 * dismissal persistence for dismissible plugin notices, wherever one prints.
 *
 * @module @dpma/admin
 * @package
 */

import { postFormData } from 'dpma-fetch-helpers';
import { debounce } from 'dpma-utils';

/**
 * Update version number preview when change type or description changes.
 */
function updateVersionPreview() {
	const changeTypeSelect = document.getElementById('dpma_new_change_type');
	const previewContainer = document.getElementById('dpma-version-preview');
	const previewNumber = document.getElementById(
		'dpma-version-preview-number'
	);

	if (!changeTypeSelect || !previewContainer || !previewNumber) {
		return;
	}

	const changeDescription = document.getElementById(
		'dpma_new_change_description'
	);

	const hasDescription =
		changeDescription && changeDescription.value.trim().length > 0;

	if (!hasDescription) {
		previewContainer.hidden = true;
		return;
	}

	previewContainer.hidden = false;

	// Major version 0 is legitimate; only a missing/non-numeric value defaults to 1.
	const parsedMajor = parseInt(changeTypeSelect.dataset.major, 10);
	const major = Number.isNaN(parsedMajor) ? 1 : parsedMajor;
	const minor = parseInt(changeTypeSelect.dataset.minor, 10) || 0;
	const patch = parseInt(changeTypeSelect.dataset.patch, 10) || 0;
	const changeType = changeTypeSelect.value;

	let newVersion;
	switch (changeType) {
		case 'major':
			newVersion = major + 1 + '.0.0';
			break;
		case 'minor':
			newVersion = major + '.' + (minor + 1) + '.0';
			break;
		case 'patch':
		default:
			newVersion = major + '.' + minor + '.' + (patch + 1);
			break;
	}

	previewNumber.textContent = newVersion;
}

/**
 * Initialize versioning interactions.
 */
function initVersioning() {
	const changeTypeSelect = document.getElementById('dpma_new_change_type');
	const changeDescription = document.getElementById(
		'dpma_new_change_description'
	);

	if (changeTypeSelect) {
		changeTypeSelect.addEventListener('change', updateVersionPreview);
	}

	if (changeDescription) {
		// JS-02: debounce the keystroke-driven preview update.
		changeDescription.addEventListener(
			'input',
			debounce(updateVersionPreview, 150)
		);
	}

	updateVersionPreview();
}

/**
 * Persist notice dismissals via AJAX so notices tagged with
 * data-dpma-dismiss-key do not reappear after page reload.
 *
 * WP's built-in .notice-dismiss button fires first and hides the notice;
 * this handler piggybacks on that click to store the dismissal in user meta.
 */
function initNoticeDismiss() {
	if (!window.ajaxurl) {
		return;
	}
	document.addEventListener('click', function (e) {
		const btn = e.target.closest('.notice-dismiss');
		if (!btn) {
			return;
		}
		const notice = btn.closest('[data-dpma-dismiss-key]');
		if (!notice) {
			return;
		}
		// A notice without a nonce cannot be persisted; do not send the literal
		// string "null" (getAttribute() returns null for a missing attribute).
		const nonce = notice.getAttribute('data-nonce');
		if (!nonce) {
			return;
		}
		// postFormData() refuses a request with no nonce field, POSTs
		// same-origin form-encoded data and enforces the shared deadline.
		postFormData(window.ajaxurl, {
			action: 'dpma_dismiss_notice',
			dismiss_key: notice.getAttribute('data-dpma-dismiss-key'),
			_ajax_nonce: nonce,
		}).catch(function () {
			/* Deliberately swallowed, and that is the point: this fired with
			   no .then/.catch and no await, so a network failure or a non-2xx
			   produced an unhandled rejection in the console while the
			   dismissal was silently lost — the notice returned on the next
			   load with no indication why. An explicitly ignored failure is
			   reviewable; an unhandled rejection is noise. Not surfaced to the
			   user: a notice that reappears is self-evident, and an error
			   toast about a failed DISMISSAL would be more intrusive than the
			   notice it failed to dismiss (audit 2026-08-12, JS-C-16). */
		});
	});
}

// ES modules are implicitly deferred — DOM is ready when this runs.
initVersioning();
initNoticeDismiss();
