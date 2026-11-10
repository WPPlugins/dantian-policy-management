<?php
/**
 * Kpi_Invalidation — the request-level coalescer behind the KPI cache
 * invalidation (F-S41-01).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Collects the KPI invalidations a request makes and writes them once.
 *
 * WHY. Every acknowledgement, version event, audience change and user
 * lifecycle event marks the whole-library aggregates stale (a write to the
 * `dpma_kpi_generation` option) and drops the small count badges. An import, a
 * bulk role change or a governance drain fires those once per user or
 * document, so a request paid N option writes and 3N transient deletes for one
 * logical "the figures changed". A mark is now recorded here and written once,
 * by the LAST shutdown callback; every reader flushes first, so nothing in the
 * request that made a change can read the generation or a count from before it
 * (the same contract as PDF_Manager::bump_pdf_cache_version()).
 *
 * The public seam is on Acknowledgements (bump_kpi_generation(),
 * invalidate_kpi_count(), flush_kpi_invalidation()). This state lives in its
 * own class so marking needs nothing else of Acknowledgements loaded.
 *
 * @since 1.0.0
 */
final class Kpi_Invalidation {

	/**
	 * What this request marked and has not written yet, keyed by the site it
	 * was marked on (F-S30-01).
	 *
	 * A mark belongs to a site, not to the request: a network admin adding a
	 * user to another site marks that site's figures inside switch_to_blog(),
	 * and the request flushes after restore_current_blog(). Each slot holds:
	 *
	 * - `generation`: the whole-library aggregates must move.
	 * - `report_sets`: the paged reports' cached sets must be rebuilt. Set by an
	 *   input to those sets that is not a KPI input
	 *   ({@see Acknowledgements::invalidate_report_sets()}). A generation move
	 *   needs no mark here: the sets are stamped with the generation as well.
	 * - `count_drops`: count transients to delete, keyed by name.
	 *
	 * @var array<int,array{generation?:bool,report_sets?:bool,count_drops?:array<string,true>}>
	 */
	private static array $pending = array();

	/**
	 * Mark the whole-library aggregates stale.
	 *
	 * @return void
	 */
	public static function mark_generation(): void {
		self::$pending[ get_current_blog_id() ]['generation'] = true;
		self::defer();
	}

	/**
	 * Mark the paged reports' cached sets stale, leaving the figures alone.
	 *
	 * @return void
	 */
	public static function mark_report_sets(): void {
		self::$pending[ get_current_blog_id() ]['report_sets'] = true;
		self::defer();
	}

	/**
	 * Mark a count transient for deletion.
	 *
	 * @param string $transient Transient name.
	 * @return void
	 */
	public static function mark_count( string $transient ): void {
		self::$pending[ get_current_blog_id() ]['count_drops'][ $transient ] = true;
		self::defer();
	}

	/**
	 * Move the generation now, with anything else this request marked, for a
	 * change that must not wait for the end of the request (an erasure's hard
	 * drop: a build that began before it must not pass as current after it).
	 *
	 * @return void
	 */
	public static function move_generation_now(): void {
		self::$pending[ get_current_blog_id() ]['generation'] = true;
		self::flush();
	}

	/**
	 * Write what this request marked: each count deleted once, the generation
	 * moved once, on the site each was marked on. Does nothing when nothing is
	 * pending.
	 *
	 * The current site's marks are written in place. On a network, marks made
	 * while another site was switched to are written inside a switch to that
	 * site, so its figures, not the current site's, are the ones that move.
	 *
	 * The shutdown callback, and called by every reader of the generation or a
	 * count before it reads.
	 *
	 * @return void
	 */
	public static function flush(): void {
		if ( array() === self::$pending ) {
			return;
		}

		$pending       = self::$pending;
		self::$pending = array();

		$current = get_current_blog_id();
		if ( isset( $pending[ $current ] ) ) {
			self::write( $pending[ $current ] );
			unset( $pending[ $current ] );
		}
		if ( array() === $pending ) {
			return;
		}

		// Off a network there is no other site to write to: a switch there only
		// moved the blog ID, so the marks are written where they always were.
		$multisite = is_multisite();
		foreach ( $pending as $blog_id => $marks ) {
			if ( $multisite ) {
				switch_to_blog( $blog_id );
			}
			self::write( $marks );
			if ( $multisite ) {
				restore_current_blog();
			}
		}
	}

	/**
	 * Write one site's marks on the site now current.
	 *
	 * @param array{generation?:bool,report_sets?:bool,count_drops?:array<string,true>} $marks The site's slot.
	 * @return void
	 */
	private static function write( array $marks ): void {
		foreach ( array_keys( $marks['count_drops'] ?? array() ) as $transient ) {
			delete_transient( $transient );
		}
		if ( ! empty( $marks['generation'] ) ) {
			// A random token, not a counter: two writers cannot land on the same
			// value, which would let a reader that built between them pass as
			// current. Not autoloaded: read only where the figures are built.
			update_option( Acknowledgements::KPI_GENERATION_OPTION, bin2hex( random_bytes( 8 ) ), false );
		}
		if ( ! empty( $marks['report_sets'] ) ) {
			Acknowledgements::rotate_report_set_generation();
		}
	}

	/**
	 * Make sure what was just marked is written before the request ends.
	 *
	 * The flush is the LAST shutdown callback (PHP_INT_MAX): Meta_Fields drains
	 * its governance queue at shutdown priority 10, and each document it drains
	 * marks the figures stale. A mark made once that slot is running or has run,
	 * or after shutdown has finished, has nothing left to write it, so it is
	 * written now.
	 *
	 * @return void
	 */
	private static function defer(): void {
		if ( ! self::shutdown_flush_is_ahead() ) {
			self::flush();
			return;
		}

		if ( false === has_action( 'shutdown', array( __CLASS__, 'flush' ) ) ) {
			add_action( 'shutdown', array( __CLASS__, 'flush' ), PHP_INT_MAX );
		}
	}

	/**
	 * Whether the shutdown flush is still to run in this request.
	 *
	 * Before shutdown it is. While shutdown runs it is only when the priority
	 * now running is below the flush's slot: WordPress runs a callback added
	 * mid-hook at a later priority, but not one added at the priority running.
	 *
	 * @return bool
	 */
	private static function shutdown_flush_is_ahead(): bool {
		if ( ! did_action( 'shutdown' ) ) {
			return true;
		}
		if ( ! doing_action( 'shutdown' ) ) {
			return false;
		}

		global $wp_filter;
		$hook     = $wp_filter['shutdown'] ?? null;
		$priority = is_object( $hook ) && method_exists( $hook, 'current_priority' ) ? $hook->current_priority() : false;

		return is_int( $priority ) && $priority < PHP_INT_MAX;
	}
}
