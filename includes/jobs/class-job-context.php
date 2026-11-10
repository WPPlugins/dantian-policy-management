<?php
/**
 * Per-tick handle a job step works through (D-4).
 *
 * @package Dpma
 */

namespace Dpma\Jobs;

use Dpma\Private_Storage;

defined( 'ABSPATH' ) || exit;

/**
 * The job's private work directory and the tick's deadline.
 *
 * A type never computes a storage path itself: it writes where this hands it,
 * inside Free's private `jobs/` folder, so serve()'s confinement and the GC and
 * uninstall sweeps cover every type's files.
 */
final class Job_Context {

	/**
	 * Build the handle.
	 *
	 * @param string $work_dir Absolute work directory, trailing slash.
	 * @param float  $deadline microtime(true) value the tick should stop by.
	 */
	public function __construct(
		private readonly string $work_dir,
		private readonly float $deadline
	) {
	}

	/**
	 * Absolute path of the job's private work directory (trailing slash).
	 *
	 * @return string
	 */
	public function work_dir(): string {
		return $this->work_dir;
	}

	/**
	 * A fresh, unguessable output path in the work directory. The file name is a
	 * random token; the name a user sees is the job file's display_name.
	 *
	 * @param string $ext Extension without the dot (letters and digits only).
	 * @return string
	 */
	public function output_path( string $ext ): string {
		$ext = substr( (string) preg_replace( '/[^a-z0-9]/', '', strtolower( $ext ) ), 0, 8 );
		return $this->work_dir . Private_Storage::token( 24 ) . ( '' === $ext ? '' : '.' . $ext );
	}

	/**
	 * The microtime(true) value the tick should finish by.
	 *
	 * @return float
	 */
	public function deadline(): float {
		return $this->deadline;
	}

	/**
	 * Seconds left in this tick (never negative).
	 *
	 * @return float
	 */
	public function time_left(): float {
		return max( 0.0, $this->deadline - microtime( true ) );
	}
}
