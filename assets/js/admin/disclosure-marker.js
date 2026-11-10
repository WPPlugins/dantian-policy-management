/*
 * Admin disclosure pre-paint marker.
 *
 * Inlined in <head> on a src-less handle (Plugin::enqueue_head_marker()) on the
 * screens whose server-rendered markup carries `dpma-pre-collapsed` on a block
 * its owning module will collapse: the Top Searches overflow rows (Analytics),
 * the classic editor's conditional field groups and the Settings conditional
 * rows. A classic script, not a module: modules are deferred by spec, and this
 * has to run before first paint so admin-core.css can hide those blocks from
 * the first frame instead of painting them open and collapsing them afterwards.
 * Without JavaScript the class is never set and every block stays visible.
 *
 * The class promises that the screen's owning module will run, so it revokes
 * itself. It is a separate marker from the tab one (tabs-marker.js) because it
 * answers a different question: that marker proves settings-tabs.js ran, this
 * one proves the module that clears `dpma-pre-collapsed` ran. Module scripts,
 * static imports included, run before `load`, so a page still not marked
 * `dpma-admin-disclosure-ready` at `load` has a module that failed. A failed
 * module or module-preload fetch revokes at once, without waiting for slow
 * images, and a last-resort timer covers a `load` that never comes. Revoking
 * shows every block again, which is what the screen does without this marker.
 * The module (dpma-utils markDisclosureReady()) sets the ready class after it
 * has taken over each block it owns. Not DOMContentLoaded: the module's own
 * listener may not have run yet. Same rule as the tab marker.
 */
( function ( root, win ) {
	root.classList.add( 'dpma-admin-disclosure-js' );

	function revokeUnready() {
		if ( ! root.classList.contains( 'dpma-admin-disclosure-ready' ) ) {
			root.classList.remove( 'dpma-admin-disclosure-js' );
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
