/*
 * Admin tab-screen pre-paint marker (F-S9-01).
 *
 * Inlined in <head> on a src-less handle (Plugin::enqueue_head_marker()) on the
 * screens whose tab container carries a `data-storage-key`. A classic script,
 * not a module: modules are deferred by spec, and this has to run before first
 * paint so admin-tabs.css can hide the inactive panels from the first frame.
 * The server has already marked the open panel `is-active`; hiding the rest
 * only after the module ran painted every panel first and then collapsed them.
 * Without JavaScript the class is never set and every panel stays visible.
 *
 * The class promises that settings-tabs.js will run, so it revokes itself.
 * Module scripts, static imports included, run before `load`, so a page still
 * not marked `dpma-admin-tabs-ready` at `load` has a module that failed. A
 * failed module or module-preload fetch revokes at once, without waiting for
 * slow images, and a last-resort timer covers a `load` that never comes.
 * settings-tabs.js re-adds the class if it runs late. Not DOMContentLoaded:
 * the module's own listener may not have run yet. Same rule as the hub marker
 * (assets/js/hub/js-marker.js).
 */
( function ( root, win ) {
	root.classList.add( 'dpma-admin-tabs-js' );

	function revokeUnready() {
		if ( ! root.classList.contains( 'dpma-admin-tabs-ready' ) ) {
			root.classList.remove( 'dpma-admin-tabs-js' );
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
