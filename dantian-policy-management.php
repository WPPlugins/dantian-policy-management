<?php
/**
 * Plugin Name:       Dantian Policy Management & Acknowledgements
 * Plugin URI:        https://studio.dantianhealth.com.au/plugins/policy-management/
 * Description:       The WordPress plugin that answers "did everyone read the new policy?" — policy management with built-in acknowledgement tracking, version control, and role-based access. Self-hosted, WordPress-native, no SaaS account required.
 * Version: 1.0.1
 * Requires at least: 6.7
 * Requires PHP:      8.2
 * Author:            Dantian Health Digital Wellness
 * Author URI:        https://studio.dantianhealth.com.au
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dantian-policy-management
 * Domain Path:       /languages
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Runtime requirement: the PHP mbstring extension.
 *
 * Plugin code calls mb_* functions directly, and the bundled Dompdf, its font
 * and SVG libraries and Parsedown all require the extension. composer.json
 * declares `ext-mbstring` and replaces symfony/polyfill-mbstring, so no global
 * polyfill ships (WPORG-FM-06). WordPress has no plugin-header field for a PHP
 * extension, so the check lives here: on a host without mbstring the plugin
 * explains itself in an admin notice and returns before defining or booting
 * anything — it never fatals.
 */
if ( ! extension_loaded( 'mbstring' ) ) {
	add_action(
		'admin_notices',
		function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>'
				. esc_html__( 'Dantian Policy Management needs the PHP mbstring extension, which is not enabled on this server. Ask your host to enable it; the plugin stays inactive until then.', 'dantian-policy-management' )
				. '</p></div>';
		}
	);

	// F-S1-02: the plugin may have booted on this host before mbstring went
	// away, so its cron events can still be queued. Deactivating it clears them
	// through the same teardown Deactivator runs. Cron loads without mbstring,
	// the plugin's constants or its autoloader; the Deactivator's view-buffer
	// flush needs the booted plugin, so it is not called here.
	register_deactivation_hook(
		__FILE__,
		static function () {
			require_once __DIR__ . '/includes/class-cron.php';
			Cron::unschedule_all();
		}
	);
	return;
}

/**
 * Plugin constants
 */
define( 'DPMA_VERSION', '1.0.1' );
define( 'DPMA_PLUGIN_FILE', __FILE__ );
define( 'DPMA_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'DPMA_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'DPMA_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

/**
 * Database schema version (Activator::DB_VERSION reads this).
 *
 * Independent of DPMA_VERSION: it moves only when the schema or stored data
 * needs a migration — see the contract on Activator::DB_VERSION before bumping
 * it (a matching step in Activator::migration_steps() is required). Defined
 * here so the `init` closure below can tell "nothing to do" without loading
 * the Activator.
 */
define( 'DPMA_DB_VERSION', '1.0.1' );

/**
 * Autoloader for plugin classes
 */
spl_autoload_register(
	function ( $class_name ) {
		$prefix   = 'Dpma\\';
		$base_dir = DPMA_PLUGIN_DIR . 'includes/';

		$len = strlen( $prefix );
		if ( strncmp( $prefix, $class_name, $len ) !== 0 ) {
				return;
		}

		$relative_class = substr( $class_name, $len );

		// Classes whose file name does not follow the class-<name>.php mapping.
		// Plugin::load_dependencies() require_once's these on a normal request, but
		// the activation hook runs before that bootstrap (the plugin is not active
		// yet), so without this map an activation path that reaches one fatals
		// (tests/autoloader-reachability-guard.php keeps every such class mapped).
		$class_map = array(
			'Async_Jobs'             => 'jobs/class-async-jobs.php',
			'Jobs\\Job_Type'         => 'jobs/interface-job-type.php',
			'Audience_Store'         => 'class-role-terms.php',
			'Ack_Role_Store'         => 'class-role-terms.php',
			'Default_Template'       => 'pdf/class-default-template.php',
			'PDF_Template_Interface' => 'pdf/interface-template.php',
			'Admin\\Acknowledgements_List_Table' => 'admin/class-acknowledgements-admin.php',
		);
		if ( isset( $class_map[ $relative_class ] ) ) {
			require_once $base_dir . $class_map[ $relative_class ];
			return;
		}

		// Split namespace parts from class name: sub-namespaces map to sub-directories,
		// only the final class name gets the `class-` prefix and underscore→hyphen conversion.
		// Without this split, `Dpma\Admin\Settings` maps to `class-admin/settings.php`
		// (broken) instead of the correct `admin/class-settings.php`.
		$parts      = explode( '\\', $relative_class );
		$class_name = array_pop( $parts );
		$sub_dir    = $parts ? strtolower( implode( '/', $parts ) ) . '/' : '';
		$file       = $base_dir . $sub_dir . 'class-' . strtolower( str_replace( '_', '-', $class_name ) ) . '.php';

		if ( file_exists( $file ) ) {
			require_once $file;
		}
	}
);

/**
 * Global helper functions (not classes — loaded explicitly).
 */
require_once DPMA_PLUGIN_DIR . 'includes/helpers.php';

/**
 * The bundled libraries sit in vendor-prefixed/ and load on demand, not here.
 * Dompdf (with its font, SVG, CSS and HTML5 libraries) and Smalot PdfParser load
 * through dpma_load_vendor() at each point of use: Composer's `files` autoloads
 * are eager, and requiring the autoloader at boot would compile the bundled
 * libraries' shim files on every request (PF-F11-1). Parsedown loads through
 * dpma_parsedown(), which requires its own file and needs no autoloader.
 */

/**
 * Plugin activation hook
 */
register_activation_hook(
	__FILE__,
	function ( $network_wide = false ) {
		// Network activation is not supported: the activator creates tables and
		// capabilities for the current site only, so the other subsites would run
		// without them. WordPress records the plugin as active only after this hook
		// returns, so stopping here leaves it inactive.
		if ( is_multisite() && $network_wide ) {
			wp_die(
				esc_html__( 'Dantian Policy Management cannot be network-activated. Activate it on each site from that site\'s Plugins screen.', 'dantian-policy-management' ),
				esc_html__( 'Network activation is not supported', 'dantian-policy-management' ),
				array( 'back_link' => true )
			);
		}

		require_once DPMA_PLUGIN_DIR . 'includes/class-activator.php';
		Activator::activate();
	}
);

/**
 * Plugin deactivation hook
 */
register_deactivation_hook(
	__FILE__,
	function () {
		require_once DPMA_PLUGIN_DIR . 'includes/class-deactivator.php';
		Deactivator::deactivate();
	}
);

/**
 * Initialize the plugin
 */
add_action(
	'plugins_loaded',
	function () {
		require_once DPMA_PLUGIN_DIR . 'includes/class-plugin.php';
		Plugin::instance();
	}
);

// W10 residual — the PDF options (Activator::AUTOLOAD_OFF_OPTIONS) are read only
// while a PDF is built, so a NEW row for one is stored `auto-off`. That is a
// property of the option, not of the screen that registers it: a first write from
// WP-CLI, cron or a front-end request fires no admin_init, so the hook lives here
// and runs on every request (it used to be added inside the settings registration).
//
// PF-F11-2 — the large Activator is loaded only when the option name starts
// with the prefix every listed name shares (Activator::AUTOLOAD_OFF_PREFIX; a guard
// test keeps this literal equal to it). Every other option returns untouched at a
// strpos(), so the steady-state cost is one string comparison per added option.
add_filter(
	'wp_default_autoload_value',
	static function ( $autoload, $option ) {
		if ( ! is_string( $option ) || 0 !== strpos( $option, 'dpma_pdf_' ) ) {
			return $autoload;
		}
		require_once DPMA_PLUGIN_DIR . 'includes/class-activator.php';
		return Activator::default_autoload_value( $autoload, $option );
	},
	10,
	2
);

// Run schema/migration upgrades only on admin context (M-7, perf audit
// 2026-05-06). Frontend never needs migrations to run mid-request; the
// activation hook handles fresh installs and admin_init fires before any
// admin operation that depends on migrated schema. This removes the seven
// per-request get_option() calls previously paid on every frontend load.
//
// F-S13-02 — admin_init is where the check runs, not who may run the work:
// it also fires on admin-ajax and admin-post, logged out included.
// maybe_upgrade() itself does the work only for an administrator's wp-admin
// load, cron or WP-CLI, and hands it to the single cron event below otherwise.
//
// F-S27-03 — steady state returns BEFORE loading the Activator,
// so an admin-ajax call (Heartbeat, a logged-out FAQ request) or an admin-post
// does not load it to learn that nothing is pending. Upgrade_State::is_current()
// is the same check every early return in maybe_upgrade() asks, not a copy of
// it, and reads only autoloaded options. The cron event below always runs the
// work: it is queued only when there is some.
$dpma_run_upgrade = static function () {
	require_once DPMA_PLUGIN_DIR . 'includes/class-activator.php';
	Activator::maybe_upgrade();
};
add_action(
	'admin_init',
	static function () use ( $dpma_run_upgrade ) {
		if ( Upgrade_State::is_current() ) {
			return;
		}
		$dpma_run_upgrade();
	},
	1
);
// Activator::PENDING_UPGRADE_HOOK (a literal here: the constant would load the
// Activator on every request). Listed in Cron::HOOKS for teardown.
add_action( 'dpma_run_pending_upgrade', $dpma_run_upgrade );
unset( $dpma_run_upgrade );

// PERF-F18 (perf audit 2026-08-12) — seed the autoloaded hot options on `init`,
// NOT on admin_init alongside the migrations above.
//
// The autoload seeding used to live inside maybe_upgrade() and so inherited its
// admin-only gate. That gate is right for schema migrations and wrong for this:
// a `wp plugin activate` fires no admin_init, and on a frontend-only site where
// admins rarely log in it might never fire at all — leaving the brand-colour
// reads in enqueue_frontend_assets() as two uncached SELECTs on every front-end
// request, indefinitely.
//
// Cheap to leave on init: the method returns on a single read of its own
// AUTOLOADED sentinel, so once seeded the steady-state cost is an array lookup
// in alloptions and zero queries. Same self-heal shape as
// Cron::maybe_schedule_once(), and for the same reason.
//
// PF-F11-2 — steady state returns BEFORE loading the Activator
// on every request. This is the method's own early return, hoisted: the hot
// options are seeded once dpma_autoload_flags_v5 is set (v5: the search and
// FAQ collection switches joined the hot set, S46-01, S56-02). The sentinel is
// autoloaded: zero queries. The method keeps its own check; this is only the
// fast path.
add_action(
	'init',
	function () {
		if ( get_option( 'dpma_autoload_flags_v5' ) ) {
			return;
		}

		require_once DPMA_PLUGIN_DIR . 'includes/class-activator.php';
		Activator::maybe_autoload_hot_options();
	},
	1
);
