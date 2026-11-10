/**
 * Attestation export form: a PDF export runs as a background job.
 *
 * PF-F22-4 — a PDF used to be rendered in one synchronous Dompdf pass of up
 * to 5,000 rows inside the form's admin-post request. With this module the
 * PDF choice starts the `dpma.attestation_pdf` job and shows its progress in
 * the form's job region; the finished file (one PDF, or a ZIP of numbered
 * parts) is offered as a download link there.
 *
 * The CSV choice is untouched: it posts to the synchronous handler, which
 * already streams in bounded chunks, with or without JavaScript. Without
 * JavaScript a PDF submit also posts to that handler, which starts the same
 * background job and redirects to its status page.
 *
 * @module dpma-attestation-export
 * @package
 */

import { mountJobForm, resumeActive } from 'dpma-job-runner';

const JOB_TYPE = 'dpma.attestation_pdf';

/**
 * The filters the job takes, from the form's own fields (no action, no nonce:
 * the job is started over REST with the REST nonce).
 *
 * @param {HTMLFormElement} form - Export form.
 * @return {Object} Job args.
 */
function collectArgs(form) {
	const data = new FormData(form);
	const args = {};
	['from', 'to', 'document_id', 'role_at_ack', 'ack_source'].forEach(
		(name) => {
			const value = data.get(name);
			if ('string' === typeof value) {
				args[name] = value;
			}
		}
	);
	return args;
}

/**
 * Whether this submit is a PDF export.
 *
 * @param {HTMLFormElement} form - Export form.
 * @return {boolean} True for PDF.
 */
function isPdf(form) {
	const format = form.querySelector('[name="format"]');
	return !!format && 'pdf' === format.value;
}

function init() {
	const form = document.querySelector('form.dpma-attestation-form');
	if (!form || !form.querySelector('[data-dpma-job-region]')) {
		return;
	}
	mountJobForm(form, {
		type: JOB_TYPE,
		collectArgs,
		shouldStart: isPdf,
	});
	resumeActive(form, [JOB_TYPE]);
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', init);
} else {
	init();
}
