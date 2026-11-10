/**
 * PDF Header Image Uploader.
 *
 * Uses wp.media for image selection.
 * This is NOT an ES module — it is enqueued as a regular script with
 * wp.media dependency. jQuery dependency removed.
 *
 * Config passed via data attributes on the upload button:
 * - data-option:      The settings option key.
 * - data-title:       Media frame title.
 * - data-button-text: Media frame confirm-button label.
 * - data-change-text: Upload button label after an image is selected.
 * - data-remove-text: Label for the remove button that appears post-select.
 * - data-upload-text: Upload button initial label (shown after remove).
 * - data-preview-alt: Alt text for the preview image built after a selection.
 * - data-unavailable-text: Explanation shown beside the button when the media
 *                          library failed to load (wp.media is missing).
 *
 * A missing attribute renders empty, with no English fallback; the PHP that
 * renders the button is responsible for emitting the translated values.
 *
 * @package
 */

(function () {
	'use strict';

	const wpMedia = window.wp || {};

	/**
	 * One wp.media frame per image option, built on first use.
	 *
	 * Building a frame per click re-created the modal view tree and re-fetched
	 * the attachment library on every open, and never disposed of it. The frame
	 * title and button text are per-button data attributes, so the frame is
	 * keyed by the button's `option` (the button itself when it has none).
	 *
	 * @type {Map<string|HTMLButtonElement, Object>}
	 */
	const frames = new Map();

	/**
	 * The upload button that opened the frame most recently.
	 *
	 * The `select` handler is bound once per frame, so it must resolve the
	 * target at select time, not capture the first-clicked button in a closure
	 * (the stale-closure bug a single shared frame used to have: it always wrote
	 * to the first-clicked button's field).
	 *
	 * @type {HTMLButtonElement|null}
	 */
	let activeButton = null;

	/**
	 * Write the selected attachment into the active button's field.
	 *
	 * @param {Object} frame Media frame whose selection was confirmed.
	 */
	function applySelection(frame) {
		const button = activeButton;
		if (!button) {
			return;
		}
		const option = button.dataset.option;
		// Every lookup below is scoped to this button's own field wrapper, so a
		// second image field on the page can never be read or written by mistake.
		const wrap = button.closest('.dpma-image-upload-wrap');
		const attachment = frame.state().get('selection').first().toJSON();

		const hiddenInput = wrap
			? wrap.querySelector('input[type="hidden"]')
			: null;
		if (hiddenInput) {
			hiddenInput.value = attachment.id;
		}

		// Build preview via DOM API — no innerHTML with dynamic data.
		const preview = wrap
			? wrap.querySelector('.dpma-image-preview')
			: null;
		if (preview) {
			const img = document.createElement('img');
			// Match the server-rendered preview (wp_get_attachment_image()
			// at the 'medium' size, same class and alt text) so the image
			// looks and reads the same before and after a reload.
			const medium = attachment.sizes && attachment.sizes.medium;
			const source = medium || attachment;
			// The URL is an internal WordPress media library URL — trusted source.
			img.src = source.url;
			if (source.width && source.height) {
				img.width = source.width;
				img.height = source.height;
			}
			img.className = 'dpma-image-preview-img';
			img.alt = button.dataset.previewAlt || '';
			preview.replaceChildren(img);
		}

		button.textContent = button.dataset.changeText || '';

		// Insert remove button if one is not already present for this option.
		if (wrap && !wrap.querySelector('.dpma-remove-image-button')) {
			const removeBtn = document.createElement('button');
			removeBtn.type = 'button';
			removeBtn.className = 'button dpma-remove-image-button';
			removeBtn.dataset.option = option;
			removeBtn.textContent = button.dataset.removeText || '';
			button.insertAdjacentElement('afterend', removeBtn);
		}
	}

	/**
	 * Open the wp.media frame for the given upload button.
	 *
	 * @param {HTMLButtonElement} button Clicked upload button.
	 */
	function openMediaFrame(button) {
		/* Degrade instead of throwing. If the media dependency ever fails to
		   load, `wpMedia.media` is undefined and this used to be a bare
		   TypeError on click (JS-C-08). markUnavailable() has already told the
		   user why at init; this guard just refuses the action. */
		if (typeof wpMedia.media !== 'function') {
			return;
		}

		activeButton = button;
		const key = button.dataset.option || button;
		let frame = frames.get(key);
		if (!frame) {
			const created = wpMedia.media({
				title: button.dataset.title || '',
				button: { text: button.dataset.buttonText || '' },
				multiple: false,
				library: { type: 'image' },
			});
			created.on('select', function () {
				applySelection(created);
			});
			frames.set(key, created);
			frame = created;
		}

		frame.open();
	}

	/**
	 * Handle remove-image button click.
	 *
	 * @param {HTMLButtonElement} removeBtn Clicked remove button.
	 */
	function handleRemove(removeBtn) {
		const wrap = removeBtn.closest('.dpma-image-upload-wrap');

		const hiddenInput = wrap
			? wrap.querySelector('input[type="hidden"]')
			: null;
		if (hiddenInput) {
			hiddenInput.value = '';
		}

		const preview = wrap
			? wrap.querySelector('.dpma-image-preview')
			: null;
		if (preview) {
			preview.replaceChildren();
		}

		const uploadBtn = wrap
			? wrap.querySelector('.dpma-upload-image-button')
			: null;
		if (uploadBtn) {
			uploadBtn.textContent = uploadBtn.dataset.uploadText || '';
		}

		// The remove button holds focus and is about to be destroyed; hand
		// focus to the (relabelled) upload button first so it does not drop
		// to <body>.
		if (uploadBtn) {
			uploadBtn.focus();
		}

		removeBtn.remove();
	}

	/**
	 * When the media library failed to load, say so beside every upload button
	 * instead of leaving it to do nothing: mark it aria-disabled (focusable, so
	 * the reason is reachable) and tie a visible explanation to it.
	 */
	function markUnavailable() {
		if (typeof wpMedia.media === 'function') {
			return;
		}
		document
			.querySelectorAll('.dpma-upload-image-button')
			.forEach(function (button, index) {
				button.setAttribute('aria-disabled', 'true');
				const text = button.dataset.unavailableText;
				if (!text) {
					return;
				}
				const note = document.createElement('span');
				note.className = 'description dpma-image-unavailable';
				note.id = 'dpma-image-unavailable-' + index;
				note.textContent = text;
				button.setAttribute('aria-describedby', note.id);
				const after = button.parentNode.querySelector(
					'.dpma-remove-image-button'
				);
				(after || button).insertAdjacentElement('afterend', note);
			});
	}

	if ('loading' === document.readyState) {
		document.addEventListener('DOMContentLoaded', markUnavailable);
	} else {
		markUnavailable();
	}

	// Delegated listeners — covers dynamically inserted remove buttons.
	document.addEventListener('click', function (e) {
		const uploadBtn = e.target.closest('.dpma-upload-image-button');
		if (uploadBtn) {
			e.preventDefault();
			openMediaFrame(uploadBtn);
			return;
		}

		const removeBtn = e.target.closest('.dpma-remove-image-button');
		if (removeBtn) {
			e.preventDefault();
			handleRemove(removeBtn);
		}
	});
})();
