/**
 * Owner Roles Warning Module.
 *
 * With no role ticked under "WordPress roles allowed to be owners", any role can
 * be assigned and so can approve. The server prints the warning for an empty
 * saved list; this follows the boxes while the page is open, filling and clearing
 * the same `role="status"` region, so the change is announced. Its text comes from
 * the `<template>` the server prints beside the region.
 *
 * @module @dpma/owner-roles-warning
 * @package
 */

function init() {
	const region = document.querySelector('[data-dpma-any-role-warning]');
	const template = document.querySelector(
		'template[data-dpma-any-role-warning-text]'
	);
	const fieldset = region?.closest('.dpma-field-wrap')?.querySelector('fieldset');

	if (!template || !fieldset) {
		return;
	}

	const boxes = fieldset.querySelectorAll('input[type="checkbox"]');

	const sync = () => {
		const noneTicked = !Array.from(boxes).some((box) => box.checked);

		if (!noneTicked) {
			region.replaceChildren();
		} else if (region.childElementCount === 0) {
			region.append(template.content.cloneNode(true));
		}
	};

	fieldset.addEventListener('change', sync);

	// A browser may restore the boxes on reload, past what the server printed.
	sync();
}

init();
