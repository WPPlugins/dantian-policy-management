/**
 * Meta Fields Module.
 *
 * Handles interactive document meta box fields on the document edit screen:
 * – Superseded-by field visibility toggle (classic editor)
 * – Risk rating → suggested review cycle (classic editor)
 * – Comprehension question pool authoring UI (classic editor — the block
 *   editor authors the quiz in the content & quiz modal, FREE-L11)
 * – Block-editor meta-box save guard (apiFetch middleware)
 * – Owner review attest button
 *
 * (The acknowledgement-expiry type toggle moved to acknowledgement-panel.js
 * with its markup; the handler left here bound to nothing — JS26-F2-19.)
 *
 * A Script Module (`dpma-meta-fields`, registered in
 * Plugin::register_script_modules()): it imports the shared row renumbering
 * from `dpma-row-list` and the shared live region from `dpma-utils` instead of
 * keeping local copies, which a classic script could not import.
 *
 * i18n: strings come from the PHP-emitted `dpma-meta-fields-config` data
 * island (Meta_Fields::enqueue_meta_fields_script()).
 *
 * @module @dpma/meta-fields
 * @package
 */

import { getConfig } from 'dpma-config';
import {
	announceToScreenReader,
	fillTokens,
	markDisclosureReady,
	pluralText,
	runExclusive,
} from 'dpma-utils';
import { reindexRows } from 'dpma-row-list';
import { errorText, postFormData } from 'dpma-fetch-helpers';

const config = getConfig('dpma-meta-fields-config');
const i18n = config.i18n || {};

/**
 * Progressive disclosure: show `panel` while `isOpen()` is true, driven by the
 * `change` event on `control`.
 *
 * Without JavaScript the panel is visible, so every field stays reachable. The
 * server tags a panel whose saved state is closed `dpma-pre-collapsed`, which
 * the admin disclosure marker (disclosure-marker.js) hides from the first
 * frame, so it never paints open and then collapses. This module takes the
 * state over on load, keeps it in step afterwards and drops the tag. The live
 * state is the `dpma-hidden` CLASS.
 *
 * @param {HTMLElement} control Element whose `change` event drives the panel.
 * @param {HTMLElement} panel   Panel to show or hide.
 * @param {Function}    isOpen  Returns true when the panel should be shown.
 */
function bindDisclosure(control, panel, isOpen) {
	const sync = function () {
		panel.classList.toggle('dpma-hidden', !isOpen());
		panel.classList.remove('dpma-pre-collapsed');
	};
	sync();
	control.addEventListener('change', sync);
}

// Superseded-by field: show when document status is "superseded", hide otherwise.
(function () {
	const statusSelect = document.getElementById('dpma_document_status');
	const supersededFields = document.getElementById('dpma-superseded-fields');

	if (!statusSelect || !supersededFields) {
		return;
	}

	bindDisclosure(statusSelect, supersededFields, function () {
		return statusSelect.value === 'superseded';
	});
})();

// WS6-B1 — risk rating suggests the review cycle (override-safe).
// The cycle is only auto-updated while its current value is still a matrix
// default (i.e. the author has not hand-set it); a hand-set value is never
// overwritten. The hint always reflects the suggestion for the chosen tier.
(function () {
	const riskSelect = document.getElementById('dpma_risk_rating');
	const cycleInput = document.getElementById('dpma_review_cycle');

	if (!riskSelect || !cycleInput) {
		return;
	}

	let matrix = {};
	try {
		matrix = JSON.parse(riskSelect.getAttribute('data-cycle-matrix')) || {};
	} catch (_e) {
		return;
	}

	const hint = document.getElementById('dpma-risk-cycle-hint');

	const defaults = Object.keys(matrix).map(function (k) {
		return Number(matrix[k]);
	});
	defaults.push(365); // the global fallback default

	function updateHint() {
		if (!hint) {
			return;
		}
		const days = matrix[riskSelect.value];
		hint.textContent = days
			? fillTokens(
					pluralText(
						i18n.riskCycleHintPlural,
						days,
						'',
						''
					),
					{ count: days }
				)
			: '';
	}

	riskSelect.addEventListener('change', function () {
		const suggested = Number(matrix[riskSelect.value] || 0);
		const current = Number(cycleInput.value || 0);
		// Only seed when the current value is a known default — never
		// overwrite a hand-set cycle.
		if (suggested && defaults.indexOf(current) !== -1) {
			cycleInput.value = String(suggested);
		}
		updateHint();
	});

	updateHint();
})();

// Comprehension question pool authoring UI.
// Handles add / remove / reindex for the question list, and reveals the quiz
// config (counts + pool) only when "Require a passing comprehension quiz" is on.
(function () {
	const root = document.getElementById('dpma_comprehension_pool');
	if (!root) {
		return;
	}

	const listEl = root.querySelector('[data-questions-list]');
	const addBtn = root.querySelector('[data-add-question]');
	const tpl = root.querySelector('[data-question-template]');

	if (!listEl || !addBtn || !tpl) {
		return;
	}

	// Progressive disclosure: reveal the quiz config (counts + question pool)
	// only when "Require a passing comprehension quiz" is checked. The enable
	// checkbox is the always-visible entrance; the config is visible without
	// JavaScript, the server tags it `dpma-pre-collapsed` while the saved state
	// is off, and this takes the state over on load.
	const enabledCheckbox = document.getElementById('dpma_comprehension_enabled');
	const configEl = document.getElementById('dpma-comprehension-config');

	if (enabledCheckbox && configEl) {
		bindDisclosure(enabledCheckbox, configEl, function () {
			return enabledCheckbox.checked;
		});
	}

	/**
	 * Whether a comprehension option row is currently hidden.
	 *
	 * State lives on the `hidden` property; the server renders a collapsed slot
	 * with the `hidden` attribute.
	 *
	 * @param {HTMLElement} optRow [data-option-row] element.
	 * @return {boolean} True when the row is hidden.
	 */
	function isOptionRowHidden(optRow) {
		return optRow.hidden;
	}

	/**
	 * Show or hide a comprehension option row through the `hidden` property.
	 *
	 * @param {HTMLElement} optRow [data-option-row] element.
	 * @param {boolean}     hide   True to hide the row.
	 */
	function setOptionRowHidden(optRow, hide) {
		optRow.hidden = hide;
	}

	/**
	 * Renumber a question's option rows in DOM order.
	 *
	 * Options are POSITIONAL on both sides: the server compacts the submitted
	 * `[options]` with array_values() and reads `correct` as a position in the
	 * compacted list. Removing a middle option used to leave the survivors'
	 * `[options][n]` names and their correct-answer VALUES at their old slots,
	 * so after compaction the stored correct answer pointed at a different
	 * option, or out of range and the question was dropped (JS26-F2-04). Each
	 * row's slot, option-text name and correct-input value are re-derived from
	 * its position, so what is submitted is what the author sees.
	 *
	 * The template keeps a literal slot in `[options][n]`, so a freshly cloned
	 * row is valid before `reindexOptions()` runs; only the slot is rewritten
	 * here.
	 *
	 * @param {HTMLElement} row [data-question-row] element.
	 */
	function reindexOptions(row) {
		const optRows = row.querySelectorAll('[data-option-row]');
		// F-S4-09 — at the two-option minimum the visible × buttons say so
		// (aria-disabled) instead of silently doing nothing.
		const atMinimum =
			Array.from(optRows).filter(function (r) {
				return !isOptionRowHidden(r);
			}).length <= 2;
		optRows.forEach(function (optRow, k) {
			optRow.setAttribute('data-option-row', String(k));

			const remove = optRow.querySelector('[data-remove-option]');
			if (remove) {
				if (i18n.removeOptionLabel) {
					const removeLabel = fillTokens(i18n.removeOptionLabel, {
						number: k + 1,
					});
					remove.setAttribute('aria-label', removeLabel);
					remove.setAttribute('title', removeLabel);
				}
				if (atMinimum) {
					remove.setAttribute('aria-disabled', 'true');
				} else {
					remove.removeAttribute('aria-disabled');
				}
			}

			const correct = optRow.querySelector('[data-correct-input]');
			if (correct) {
				correct.value = String(k);
				// Accessible name carries the slot number so each option is
				// announced distinctly; the island supplies the translation.
				if (i18n.optionCorrectLabel) {
					correct.setAttribute(
						'aria-label',
						fillTokens(i18n.optionCorrectLabel, { number: k + 1 })
					);
				}
			}

			const text = optRow.querySelector('input.dpma-option-text');
			if (text && i18n.optionLabel) {
				text.setAttribute(
					'aria-label',
					fillTokens(i18n.optionLabel, { number: k + 1 })
				);
			}
			const tplAttr = text ? text.getAttribute('data-name-template') : '';
			if (tplAttr) {
				text.setAttribute(
					'data-name-template',
					tplAttr.replace(/\[options\]\[\d+\]$/, '[options][' + k + ']')
				);
			}
		});
	}

	/**
	 * Renumber every question row in DOM order.
	 *
	 * Each field's `name` is rebuilt from its `data-name-template`, in which
	 * every row — saved or added — carries the `__INDEX__` placeholder
	 * (render_comprehension_question_row()). Saved rows used to bake their
	 * literal index into the template, so they were never renumbered and a
	 * question added after a removal reused a saved question's index, which
	 * PHP's form parsing then let overwrite the saved question (JS26-F2-03).
	 * Keeping indices contiguous in DOM order also keeps the row count equal to
	 * the next free index.
	 */
	function reindex() {
		reindexRows(listEl.querySelectorAll('[data-question-row]'), {
			prepare(row, idx) {
				// Options first: it rewrites the option-text name TEMPLATE
				// that the row pass then turns into a name.
				reindexOptions(row);
				const label = row.querySelector('[data-row-label]');
				if (label) {
					label.textContent = String(idx + 1);
				}
				const removeQ = row.querySelector('[data-remove-question]');
				if (removeQ && i18n.removeQuestionLabel) {
					removeQ.setAttribute(
						'aria-label',
						fillTokens(i18n.removeQuestionLabel, { number: idx + 1 })
					);
				}
			},
		});
	}

	/**
	 * Update the question row UI when the type selector changes.
	 * - Shows/hides option rows C and D for true_false.
	 * - Swaps radio <-> checkbox for multi_choice.
	 * - Updates name attributes to add/remove [] suffix.
	 * - Clears any existing selections.
	 *
	 * @param {HTMLElement} row     [data-question-row] element.
	 * @param {string}      newType New type value.
	 */
	function applyQuestionType(row, newType) {
		const isTf = newType === 'true_false';
		const isMulti = newType === 'multi_choice';
		const inputs = row.querySelectorAll('[data-correct-input]');

		inputs.forEach(function (input) {
			const optRow = input.closest('[data-option-row]');
			const oi = optRow ? parseInt(optRow.dataset.optionRow, 10) : -1;

			// Adjust row visibility by type:
			// TF: show only rows 0-1, hide 2+.
			// Non-TF: rows 0-1 always visible; rows 2+ visible only if they
			// already have content (prevent phantom blank slots appearing when
			// switching from TF or from a question with fewer options).
			if (optRow) {
				if (isTf) {
					setOptionRowHidden(optRow, oi >= 2);
				} else {
					const textInput =
						optRow.querySelector('input[type="text"]');
					const hasContent =
						textInput && textInput.value.trim() !== '';
					if (oi < 2 || hasContent) {
						setOptionRowHidden(optRow, false);
					}
					// rows 2+ with no content remain in their current hidden state
				}
			}

			// Swap radio <-> checkbox.
			const newInputType = isMulti ? 'checkbox' : 'radio';
			if (input.type !== newInputType) {
				input.type = newInputType;
			}

			// Update name template: add [] suffix for multi_choice.
			const nameTpl = input.getAttribute('data-name-template') || '';
			const baseTpl = nameTpl.replace(/\[\]$/, '');
			const newTpl = isMulti ? baseTpl + '[]' : baseTpl;
			input.setAttribute('data-name-template', newTpl);

			input.checked = false;
		});

		// True/False: pre-fill option text fields with "True" / "False",
		// make them read-only, and CLEAR any stale text from hidden rows
		// so they don't get submitted as non-empty options (which would
		// make the TF option-count check fail in save_pool).
		//
		// JS26-F2-13: this text is SAVED as the question's option text and
		// shown to learners, so it comes translated from the config island;
		// a missing key yields an empty value, never English.
		const optionTrue = i18n.optionTrue || '';
		const optionFalse = i18n.optionFalse || '';
		const optionTextInputs = row.querySelectorAll(
			'[data-option-row] input[type="text"]'
		);
		optionTextInputs.forEach(function (ti) {
			const optRow = ti.closest('[data-option-row]');
			const oi = optRow ? parseInt(optRow.dataset.optionRow, 10) : -1;
			if (isTf) {
				if (oi === 0) {
					ti.value = optionTrue;
				}
				if (oi === 1) {
					ti.value = optionFalse;
				}
				if (oi >= 2) {
					ti.value = '';
				} // clear stale text in hidden rows
				ti.readOnly = oi < 2;
			} else {
				ti.readOnly = false;
			}
		});

		// Show/hide the option controls — not applicable for true_false. The
		// server renders them for every type (hidden for True / False), because
		// the saved type is not the type the author switches to.
		const addOptBtn = row.querySelector('[data-add-option]');
		if (addOptBtn) {
			addOptBtn.hidden = isTf;
			const addOptWrap = addOptBtn.closest('[data-add-option-wrap]');
			if (addOptWrap) {
				addOptWrap.hidden = isTf;
			}
		}
		row.querySelectorAll('[data-remove-option]').forEach(function (btn) {
			btn.hidden = isTf;
		});

		// Update hint text.
		const hint = row.querySelector('[data-options-hint]');
		if (hint) {
			if (isTf) {
				hint.textContent =
					i18n.hintTrueFalse || '';
			} else if (isMulti) {
				hint.textContent =
					i18n.hintMultiChoice || '';
			} else {
				hint.textContent =
					i18n.hintSingleChoice || '';
			}
		}
	}

	// Keep the accordion summary preview in sync as the admin types.
	listEl.addEventListener('input', function (e) {
		const textarea = e.target.closest(
			'textarea[data-name-template*="[question]"]'
		);
		if (!textarea) {
			return;
		}
		const row = textarea.closest('[data-question-row]');
		if (!row) {
			return;
		}
		const preview = row.querySelector('[data-question-preview]');
		if (preview) {
			preview.textContent = textarea.value.trim() || '—';
		}
	});

	// Type selector — update UI when changed.
	listEl.addEventListener('change', function (e) {
		const select = e.target.closest('[data-question-type-select]');
		if (!select) {
			return;
		}
		const row = select.closest('[data-question-row]');
		if (row) {
			applyQuestionType(row, select.value);
			reindex();
		}
	});

	/**
	 * Focus the first candidate that actually accepts focus.
	 *
	 * `focus()` is a silent no-op on an element that is not rendered or not
	 * focusable (for instance inside a closed <details>), so focus is verified
	 * through the owner document's `activeElement` before a candidate is accepted.
	 *
	 * @param {Array<HTMLElement|null|undefined>} candidates Preferred first.
	 */
	function focusFirstAccepting(candidates) {
		for (const target of candidates) {
			if (target && target.isConnected) {
				target.focus();
				if (target.ownerDocument.activeElement === target) {
					return;
				}
			}
		}
	}

	/**
	 * Announce a count message in the right plural form for the locale.
	 *
	 * @param {{forms: string[], map: string}|undefined} table Plural table from the island.
	 * @param {number}                                   count The count the message is about.
	 */
	function announceCount(table, count) {
		announceToScreenReader(
			fillTokens(pluralText(table, count, '', ''), {
				count,
			})
		);
	}
	
	function questionCount() {
		return listEl.querySelectorAll('[data-question-row]').length;
	}

	addBtn.addEventListener('click', function () {
		const clone = tpl.content.firstElementChild.cloneNode(true);
		listEl.appendChild(clone);
		reindex();

		/* Focus moves INTO the new row and the new count is announced. Focus
		   used to stay on the Add button with nothing announced, so a keyboard
		   or screen-reader user got no signal a row had appeared and had to
		   tab blindly through the new fields to find it (JS-C-14). */
		const firstField = clone.querySelector('input, select, textarea');
		if (firstField) {
			firstField.focus();
		}
		announceCount(
			i18n.questionAddedPlural,
			questionCount()
		);
	});

	listEl.addEventListener('click', function (e) {
		// Remove entire question.
		const removeQ = e.target.closest('[data-remove-question]');
		if (removeQ) {
			const row = removeQ.closest('[data-question-row]');
			if (row) {
				/* The activated button lives inside `row`, so removing it
				   destroys focus. Move to a survivor first: the next row's
				   header, else the previous one's, else the Add button,
				   which is where the user would go next once the list is
				   empty (JS-C-14). The header (<summary>) is the anchor
				   because saved rows render collapsed, and the Remove
				   button inside a closed <details> cannot take focus. */
				focusFirstAccepting([
					row.nextElementSibling?.querySelector('summary'),
					row.previousElementSibling?.querySelector('summary'),
					addBtn,
				]);
				row.remove();
				reindex();
				announceCount(
					i18n.questionRemovedPlural,
					questionCount()
				);
			}
			return;
		}

		// Add an option to a question.
		//
		// JS26-F2-05: PHP always renders six option slots and hides the unused
		// ones (the `hidden` attribute). This handler used to count EVERY slot, so the
		// "next index" was always 6, it returned at the 6-option cap and never
		// added anything. Adding an option now reveals the first hidden slot;
		// only when none is left (and fewer than six exist) is a slot cloned.
		const addOpt = e.target.closest('[data-add-option]');
		if (addOpt) {
			const row = addOpt.closest('[data-question-row]');
			const fieldset = row
				? row.querySelector('[data-options-fieldset]')
				: null;
			if (!fieldset) {
				return;
			}
			const optRows = Array.from(
				fieldset.querySelectorAll('[data-option-row]')
			);
			let slot = optRows.find(function (r) {
				return isOptionRowHidden(r);
			});

			if (!slot) {
				const lastRow = optRows[optRows.length - 1];
				if (!lastRow || optRows.length >= 6) {
					return; // hard cap: 6 options
				}
				slot = lastRow.cloneNode(true);
				lastRow.after(slot);
			}

			setOptionRowHidden(slot, false);
			const correct = slot.querySelector('[data-correct-input]');
			if (correct) {
				const typeSelect = row.querySelector(
					'[data-question-type-select]'
				);
				correct.type =
					typeSelect && typeSelect.value === 'multi_choice'
						? 'checkbox'
						: 'radio';
				correct.checked = false;
			}
			const text = slot.querySelector('input.dpma-option-text');
			if (text) {
				text.value = '';
				text.readOnly = false;
			}

			// Slot number, option name and correct value all follow the
			// row's position (JS26-F2-04).
			reindex();

			/* JS26-F2-12: focus moves into the new option and the new count
			   is announced, as the question-level add does (JS-C-14). */
			if (text) {
				text.focus();
			}
			const visibleCount = Array.from(
				fieldset.querySelectorAll('[data-option-row]')
			).filter(function (r) {
				return !isOptionRowHidden(r);
			}).length;
			announceCount(
				i18n.optionAddedPlural,
				visibleCount
			);
			return;
		}

		// Remove an individual option row.
		const removeOpt = e.target.closest('[data-remove-option]');
		if (removeOpt) {
			const qRow = removeOpt.closest('[data-question-row]');
			const fieldset = qRow
				? qRow.querySelector('[data-options-fieldset]')
				: null;
			// Count only visible option rows to respect the 2-minimum.
			const optRows = fieldset
				? Array.from(
						fieldset.querySelectorAll('[data-option-row]')
					).filter(function (r) {
						return !isOptionRowHidden(r);
					})
				: [];
			if (optRows.length <= 2) {
				// F-S4-09 — the button is aria-disabled here; say why.
				if (i18n.minOptions) {
					announceToScreenReader(i18n.minOptions);
				}
				return;
			}
			const optRow = removeOpt.closest('[data-option-row]');
			if (optRow) {
				/* JS26-F2-12: the activated × button lives inside the row being
				   removed, so focus moves to a survivor first — the next
				   visible option's text, else the previous one's, else the
				   "+ Add option" button — and the new count is announced.
				   Focus used to fall to <body>. */
				const at = optRows.indexOf(optRow);
				const neighbour = optRows[at + 1] || optRows[at - 1] || null;
				const survivor =
					(neighbour &&
						neighbour.querySelector('input.dpma-option-text')) ||
					qRow.querySelector('[data-add-option]');
				if (survivor) {
					survivor.focus();
				}
				optRow.remove();
				// Renumbers the survivors' names AND correct-answer values
				// (JS26-F2-04).
				reindex();
				announceCount(
					i18n.optionRemovedPlural,
					optRows.length - 1
				);
			}
		}
	});

	/**
	 * Drop the blank visible options of a choice question before the form posts.
	 *
	 * The server rejects a question with a blank option between filled ones
	 * (F-S4-04), so a stray empty slot used to cost the whole question. Blank
	 * rows are removed while more than the two-option minimum stays visible;
	 * the correct-answer input travels with its row, so `reindex()` keeps every
	 * survivor's answer where the author put it. What is still incomplete after
	 * this is reported by the server on the screen the save returns to.
	 */
	function compactBlankOptions() {
		listEl.querySelectorAll('[data-question-row]').forEach(function (row) {
			const typeSelect = row.querySelector('[data-question-type-select]');
			if (typeSelect && typeSelect.value === 'true_false') {
				return;
			}
			const visible = Array.from(
				row.querySelectorAll('[data-option-row]')
			).filter(function (r) {
				return !isOptionRowHidden(r);
			});
			let remaining = visible.length;
			visible.forEach(function (optRow) {
				const text = optRow.querySelector('input.dpma-option-text');
				if (remaining > 2 && text && text.value.trim() === '') {
					optRow.remove();
					remaining--;
				}
			});
		});
		reindex();
	}

	const postForm = root.closest('form');
	if (postForm) {
		postForm.addEventListener('submit', compactBlankOptions);
	}

	reindex();
})();

/**
 * Defense-in-depth (F1): the block editor saves the legacy meta boxes through
 * a separate `meta-box-loader=1` POST, distinct from the REST save of the post
 * itself. If that request fails Gutenberg drops the meta-box values silently
 * and reports the save as successful.
 *
 * FREE-L11: no Free document save rides on that request any more — the
 * acknowledgement content, the quiz, the changelog entry and the schedule
 * travel with the REST save. It still carries the boxes the block editor
 * keeps (Acknowledgement Campaigns, Document Review, an extension's boxes),
 * so a dropped one must still not look saved.
 *
 * Gutenberg sends that POST through `apiFetch` (`url` option, `parse: false`),
 * so the guard is an apiFetch middleware registered with `apiFetch.use()`, the
 * supported seam, rather than a replacement for the page-global `window.fetch`.
 * It watches only the meta-box-loader POST and raises a visible editor notice
 * on failure, so a dropped save can never look like a saved one.
 *
 * `wp-api-fetch` and `wp-data` are core classic scripts the editor already
 * loads; Meta_Fields::enqueue_meta_fields_script() enqueues them explicitly.
 */
function installMetaBoxSaveGuard() {
	const wpGlobal = window.wp;
	if (!wpGlobal || !wpGlobal.apiFetch || typeof wpGlobal.apiFetch.use !== 'function') {
		return;
	}
	const message = i18n.metaBoxSaveFailed || '';

	const notifyFailure = function () {
		try {
			const notices = wpGlobal.data
				? wpGlobal.data.dispatch('core/notices')
				: null;
			if (notices) {
				notices.createErrorNotice(message, {
					id: 'dpma-meta-box-save-failed',
					isDismissible: true,
				});
			}
		} catch (_e) {
			// The guard only runs in the block editor, which always registers the
			// core/notices store; without it there is no surface to report on.
		}
	};

	wpGlobal.apiFetch.use(function (options, next) {
		const url = (options && options.url) || '';
		if (url.indexOf('meta-box-loader=1') === -1) {
			return next(options);
		}
		return next(options)
			.then(function (response) {
				if (response && response.ok === false) {
					notifyFailure();
				}
				return response;
			})
			.catch(function (error) {
				notifyFailure();
				throw error;
			});
	});
}

installMetaBoxSaveGuard();

/**
 * Document Review meta box: the "Mark reviewed and current" button posts the
 * sign-off to the `dpma_owner_attest` AJAX action (without JavaScript it is a
 * submit button the post save answers; Owner_Attestation::attest() either
 * way). The markup is printed by Owner_Attestation::render_meta_box() only
 * when the action layer is enabled and the viewer may sign off, so a page
 * without the button is a no-op.
 */
function initOwnerAttestation() {
	const btn = document.getElementById('dpma-attest-submit');
	if (!btn) {
		return;
	}
	// F-S4-03 — the server renders a named submit so the sign-off works without
	// JavaScript (it saves the post and Owner_Attestation records the review).
	// Here it signs off in place: it stops being a submit button, so Enter in
	// another field of the post form can never pick it as the form's default
	// button, and the click never posts the form.
	btn.type = 'button';
	btn.addEventListener('click', function (event) {
		event.preventDefault();
		const status = document.getElementById('dpma-attest-status');
		const noteField = document.getElementById('dpma-attest-note');
		const nonce = document.getElementById('dpma-attest-nonce').value;
		const docId = document.getElementById('dpma-attest-document-id').value;

		const params = new URLSearchParams({
			action: 'dpma_owner_attest',
			document_id: docId,
			note: (noteField && noteField.value) || '',
			nonce,
		});

		// F-S4-01 — the shared busy state: aria-disabled while the request is in
		// flight (focus stays on the button), a second activation is ignored, and
		// the button is released only when the sign-off was not recorded. After a
		// success it stays aria-disabled: the review is recorded.
		runExclusive(btn, function () {
			status.textContent = i18n.attestRecording || '';
			return postFormData(config.ajaxUrl, params)
				.then(function (data) {
					if (data && data.success) {
						// F-S4-02 — the visible status span has no live role (adding one
						// would announce twice); the outcome is spoken through the
						// module's shared live region.
						status.textContent = i18n.attestRecorded || '';
						announceToScreenReader(status.textContent);
						// The attestation moved the review date forward; the open form
						// still holds the old one and the next Update would post it back.
						const dateInput = document.getElementById(
							'dpma_next_review_date'
						);
						if (dateInput && data.data && data.data.next_review_date) {
							dateInput.value = data.data.next_review_date;
						}
						return true;
					}
					status.textContent =
						(data && data.data && data.data.message) ||
						i18n.attestFailed ||
						'';
					announceToScreenReader(status.textContent, 'assertive');
					return false;
				})
				.catch(function (error) {
					status.textContent = errorText(
						error,
						i18n.attestNetworkError || ''
					);
					announceToScreenReader(status.textContent, 'assertive');
					return false;
				});
		});
	});
}

// Both disclosures above are bound (the comprehension one only when its pool UI
// is on the page). A group the server tagged that no binding took over has no
// control driving it, so show it rather than leave it hidden by the marker, then
// tell the marker this module has taken over.
document
	.querySelectorAll(
		'#dpma-superseded-fields.dpma-pre-collapsed, #dpma-comprehension-config.dpma-pre-collapsed'
	)
	.forEach((panel) => panel.classList.remove('dpma-pre-collapsed'));
markDisclosureReady();

initOwnerAttestation();
