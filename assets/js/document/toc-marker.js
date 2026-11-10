/*
 * Document TOC pre-paint marker (F-S3-01).
 *
 * Inlined in <head> on a src-less handle (Plugin::enqueue_head_marker()). A
 * classic script, not a module: modules are deferred by spec, and this has to
 * run before first paint so document.css and frontend-docsite.css can collapse
 * the narrow-layout "On this page" list from the first frame. Collapsing it
 * only after hydration shifted the article down and back up. Without
 * JavaScript the class is never set and the list stays open.
 *
 * The class promises that toc.js will run, so it revokes itself. Module
 * scripts, static imports included, run before `load`, so a page still not
 * marked `dpma-toc-ready` at `load` has a module that failed. A failed module
 * or module-preload fetch revokes at once, without waiting for slow images,
 * and a last-resort timer covers a `load` that never comes. toc.js re-adds
 * the class if it runs late. Not DOMContentLoaded: that can fire before the
 * module has run. Same rule as the hub marker (assets/js/hub/js-marker.js).
 */
( function ( root, win ) {
	root.classList.add( 'dpma-toc-js' );

	function revokeUnready() {
		if ( ! root.classList.contains( 'dpma-toc-ready' ) ) {
			root.classList.remove( 'dpma-toc-js' );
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
