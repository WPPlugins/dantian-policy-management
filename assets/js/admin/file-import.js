/**
 * File import — the commit step cannot be submitted twice.
 *
 * Committing a ZIP preview creates a draft per file and can take a while on a
 * large archive. The server now refuses a second request for the same preview,
 * but a reader who clicks again still gets an "already submitted" error page for
 * an import that is in fact running. This disables the submit button the moment
 * the form is sent, says that the import is under way, and puts the button back
 * if the page is restored from the back/forward cache after a failed or
 * abandoned attempt (audit 2026-10-06, F16-03).
 *
 * Any form carrying `data-dpma-submit-once` gets the behaviour; the optional
 * `data-busy-label` attribute is the translated text shown on the button and
 * announced while the request runs.
 *
 * Background commit (PF-F27-1): when the page carries the commit job's JSON
 * island (`#dpma-file-import-job`), the commit form starts the
 * `dpma.file_import_commit` job instead of posting, its progress shows in the
 * server-rendered region the island names, and a commit still running after a
 * reload resumes there. When the job finishes, the tab reloads on the same
 * result notice the synchronous commit redirects to. Without JavaScript the
 * form still posts to the synchronous handler.
 *
 * @module @dpma/admin-file-import
 * @package
 */

import { getConfig } from 'dpma-config';
import { announceToScreenReader, runExclusive } from 'dpma-utils';
import { mountJobForm, resumeActive, submitControls } from 'dpma-job-runner';

const JOB_CONFIG_ID = 'dpma-file-import-job';
const RESULT_STATUSES = ['success', 'partial', 'error'];

/**
 * Per submitting form, the function that releases its busy submit buttons.
 *
 * A native submit navigates away, so the buttons are held busy by a task that
 * only settles if the page comes back from the bfcache (see `restore()`).
 *
 * @type {WeakMap<HTMLFormElement, Function>}
 */
const releasers = new WeakMap();

/**
 * Read or write a submit control's visible label: an `<input type="submit">`
 * carries it in `value`, a `<button>` in its text.
 *
 * @param {HTMLElement} control - Submit control.
 * @param {string=}     [label] - New label; omit to read.
 * @return {string} The label.
 */
function labelOf(control, label) {
	const prop = 'INPUT' === control.tagName ? 'value' : 'textContent';
	if (undefined !== label) {
		control[prop] = label;
	}
	return control[prop];
}

/**
 * Put a form's submit buttons back to their pre-submit state.
 *
 * @param {HTMLFormElement} form - The form to restore.
 */
function restore(form) {
	delete form.dataset.dpmaSubmitting;
	form.removeAttribute('aria-busy');
	const release = releasers.get(form);
	if (release) {
		releasers.delete(form);
		// Settling the busy task with `false` re-enables the buttons.
		release(false);
	}
	submitControls(form).forEach((button) => {
		if (button.dataset.dpmaLabel !== undefined) {
			labelOf(button, button.dataset.dpmaLabel);
			delete button.dataset.dpmaLabel;
		}
	});
}

/**
 * Guard one form against a second submit.
 *
 * @param {HTMLFormElement} form - A form marked `data-dpma-submit-once`.
 */
function guard(form) {
	form.addEventListener('submit', (event) => {
		// A second submit while the first is in flight (Enter key, a second
		// click that beat the disabled state) is dropped, not sent.
		if (form.dataset.dpmaSubmitting) {
			event.preventDefault();
			return;
		}

		form.dataset.dpmaSubmitting = 'true';
		form.setAttribute('aria-busy', 'true');
		const busyLabel = form.dataset.busyLabel || '';

		const buttons = submitControls(form);
		buttons.forEach((button) => {
			if (busyLabel) {
				button.dataset.dpmaLabel = labelOf(button);
				labelOf(button, busyLabel);
			}
		});
		// Held busy (aria-disabled, focus stays) until the page navigates away.
		// The submit buttons carry no name/value, so this does not change what
		// is posted; a repeat activation reaches the dataset guard above.
		runExclusive(
			buttons,
			() =>
				new Promise((resolve) => {
					releasers.set(form, resolve);
				})
		);

		if (busyLabel) {
			announceToScreenReader(busyLabel);
		}
	});
}

/**
 * Load the page that shows the import results.
 *
 * The result URL differs from the current one only by its fragment, and
 * assigning a fragment-only change is an in-page jump that does not reload, so
 * the new drafts would never appear. When the target is this same document,
 * reload it; otherwise navigate.
 *
 * @param {string} url - Result URL from the job's JSON island.
 */
function showResults(url) {
	const here = window.location;
	const target = new URL(url, here.href);

	if (
		target.origin === here.origin &&
		target.pathname === here.pathname &&
		target.search === here.search
	) {
		here.reload();
		return;
	}

	here.assign(target.href);
}

/**
 * Run the commit as a background job when the page offers it.
 *
 * @return {HTMLFormElement|null} The commit form now handled by the job, if any.
 */
function initBackgroundCommit() {
	const cfg = getConfig(JOB_CONFIG_ID);
	const region = cfg.regionId ? document.getElementById(cfg.regionId) : null;
	if (!region || !cfg.type) {
		return null;
	}

	const action = document.querySelector(
		'form input[name="action"][value="dpma_file_import_commit"]'
	);
	const commitForm = action ? action.form : null;

	if (commitForm) {
		mountJobForm(commitForm, {
			type: cfg.type,
			region,
		});
	}

	region.addEventListener('dpma-job:finished', (event) => {
		const job = event.detail || {};
		const status = job.result ? job.result.status : '';
		if (
			'complete' === job.status &&
			RESULT_STATUSES.includes(status) &&
			cfg.resultUrls &&
			cfg.resultUrls[status]
		) {
			showResults(cfg.resultUrls[status]);
		}
	});

	// The progress region sits outside the commit form, so name its submit.
	resumeActive(region.parentElement || document.body, [cfg.type], {
		submit: commitForm ? submitControls(commitForm)[0] || null : null,
	});

	return commitForm;
}

/**
 * Wire every marked form, and re-enable them on a bfcache restore.
 */
export function init() {
	const jobForm = initBackgroundCommit();
	const forms = Array.from(
		document.querySelectorAll('form[data-dpma-submit-once]')
	).filter((form) => form !== jobForm);
	if (!forms.length) {
		return;
	}

	forms.forEach(guard);

	// Back/forward restores the page exactly as it was left — button disabled
	// and busy — even though nothing is being submitted any more.
	window.addEventListener('pageshow', (event) => {
		if (event.persisted) {
			forms.forEach(restore);
		}
	});
}

// ES modules are implicitly deferred — the DOM is ready when this runs.
init();
