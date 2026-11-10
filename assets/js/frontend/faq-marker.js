/*
 * FAQ search pre-paint marker (S5-01).
 *
 * Inlined in <head> on a src-less handle (Plugin::enqueue_head_marker()). A
 * classic script, not a module: modules are deferred by spec, and this has to
 * run before first paint so frontend-faq.css can hide a search-only list and the
 * no-JS submit button from the first frame. Hiding them only after faqs.js had
 * loaded painted the no-JS layout first and shifted the page when the module
 * ran. Without JavaScript the class is never set, so the list and the button
 * stay.
 *
 * The class promises that the FAQ module will take the list over, so it revokes
 * itself. It does not wait on a flag the FAQ module sets: that module is a
 * dynamic import(), which does not delay `load`, so the flag could arrive after
 * the revoke and the list would flash back. The frontend entry, a static module
 * that does run before `load`, sets `dpma-faq-ready` before it calls import(),
 * and removes this class itself if that import is rejected. A page still not
 * marked ready at `load`, or after a failed module or module-preload fetch, has
 * no entry running, so the class is withdrawn and the list shows. A last-resort
 * timer covers a `load` that never comes. Not DOMContentLoaded: that can fire
 * before the entry has run. Same shape as the TOC marker
 * (assets/js/document/toc-marker.js).
 */
( function ( root, win ) {
	root.classList.add( 'dpma-faq-js' );

	function revokeUnready() {
		if ( ! root.classList.contains( 'dpma-faq-ready' ) ) {
			root.classList.remove( 'dpma-faq-js' );
		}
	}

	function isModuleFetch( target ) {
		if ( ! target || ! target.tagName ) {
			return false;
		}
		if ( 'SCRIPT' === target.tagName ) {
			return 'module' === target.type;
		}
		return 'LINK' === target.tagName && 'modulepreload' === target.rel;
	}

	win.addEventListener( 'load', revokeUnready, { once: true } );
	win.addEventListener(
		'error',
		function ( event ) {
			if ( isModuleFetch( event.target ) ) {
				revokeUnready();
			}
		},
		true
	);
	win.setTimeout( revokeUnready, 20000 );
}( document.documentElement, window ) );
