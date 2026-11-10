<?php
/**
 * Plugin deactivation handler
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Deactivator
 *
 * Handles plugin deactivation tasks.
 */
class Deactivator {

	/**
	 * Run deactivation tasks
	 */
	public static function deactivate(): void {
		self::clear_scheduled_events();
		// Drop the stored rules rather than flush: `init` has already registered this
		// plugin's post types and rules in this request, so a flush would rebuild them
		// in. Core regenerates the option on the next request, with the plugin unloaded.
		delete_option( 'rewrite_rules' );
	}

	/**
	 * Clear scheduled cron events.
	 *
	 * Buffered view counts are flushed first, then Cron::unschedule_all() removes
	 * every event Cron registers and resets its bootstrap guard — the same
	 * teardown the main file runs when the plugin is deactivated on a host
	 * without mbstring, so the two paths cannot drift.
	 */
	private static function clear_scheduled_events(): void {
		// Flush any buffered view counts before deactivation so they are not
		// lost when the cron hook is unscheduled below.
		if ( class_exists( '\Dpma\View_Counter' ) ) {
			View_Counter::instance()->flush_view_buffer();
		}

		// Load the class file directly so this does not depend on the plugin
		// having booted in this request.
		require_once __DIR__ . '/class-cron.php';
		Cron::unschedule_all();
	}
}
