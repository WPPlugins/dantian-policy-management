/*
 * Hub JS-capable marker (XD-php-008).
 *
 * Inlined in <head> on a src-less handle (Plugin::enqueue_head_marker()). A
 * classic script, not a module: modules are deferred by spec, and this marker
 * has to run before first paint so hub.css can hide the inactive tab panels
 * and the extra rows from the first frame (no flash of the uncollapsed list).
 * Without JavaScript neither class is ever set and nothing is hidden.
 *
 * The marker is a promise that a module will run, so it is self-revoking:
 * unless the hub module has added `dpma-hub-ready` (and the tabs store
 * `dpma-tabs-ready`) to <html>, the matching class is withdrawn and the hidden
 * rows and panels become reachable again. Module scripts, static imports
 * included, run before `load`, so a class still unready at `load` belongs to a
 * module that failed. A failed module or module-preload fetch revokes at once,
 * without waiting for slow images, and a last-resort timer covers a `load`
 * that never comes. A slow but healthy load is never revoked, so the page does
 * not expand and then collapse again (F-S11-02). Not DOMContentLoaded: the hub
 * module marks itself ready from its own DOMContentLoaded listener, which is
 * registered after this one. Each module re-adds its class if it runs late.
 * The two classes are revoked independently, so one module failing never
 * hides content the other owns. `dpma-js` keys the hub's show-more rows;
 * `dpma-tabs-js` keys the tab strip.
 */
( function ( root, win ) {
	root.classList.add( 'dpma-js' );
	root.classList.add( 'dpma-tabs-js' );

	function revokeUnready() {
		if ( ! root.classList.contains( 'dpma-hub-ready' ) ) {
			root.classList.remove( 'dpma-js' );
		}
		if ( ! root.classList.contains( 'dpma-tabs-ready' ) ) {
			root.classList.remove( 'dpma-tabs-js' );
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
