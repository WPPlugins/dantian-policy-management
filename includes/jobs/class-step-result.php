<?php
/**
 * Outcome of one job step (D-4).
 *
 * @package Dpma
 */

namespace Dpma\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * What a Job_Type::step() call achieved: progress (with the new cursor), done
 * (with the output file and/or a small result), a retryable error, or a failure.
 */
final class Step_Result {

	public const PROGRESS = 'progress';
	public const DONE     = 'done';
	public const RETRY    = 'retry';
	public const FAIL     = 'fail';

	/**
	 * Use the named constructors.
	 *
	 * @param string              $kind   One of the constants.
	 * @param array<string,mixed> $cursor New cursor (progress).
	 * @param int                 $done   Units done so far (progress).
	 * @param string              $label  Progress text key (progress).
	 * @param array<string,mixed> $file   Output file: path, display_name, mime (done).
	 * @param array<string,mixed> $result Small result payload (done).
	 * @param \WP_Error|null      $error  Error (retry / fail).
	 */
	private function __construct(
		public readonly string $kind,
		public readonly array $cursor = array(),
		public readonly int $done = 0,
		public readonly string $label = '',
		public readonly array $file = array(),
		public readonly array $result = array(),
		public readonly ?\WP_Error $error = null
	) {
	}

	/**
	 * More to do: the cursor to resume from and the units done so far.
	 *
	 * @param array<string,mixed> $cursor New cursor.
	 * @param int                 $done   Units done so far.
	 * @param string              $label  Progress text key.
	 * @return self
	 */
	public static function progress( array $cursor, int $done, string $label = '' ): self {
		return new self( self::PROGRESS, $cursor, max( 0, $done ), $label );
	}

	/**
	 * Finished. $file, when given, is an output written inside the job's work
	 * directory: array{path: string, display_name: string, mime?: string}.
	 *
	 * @param array<string,mixed>|null $file   Output file, or null for none.
	 * @param array<string,mixed>      $result Small JSON-safe result.
	 * @return self
	 */
	public static function done( ?array $file = null, array $result = array() ): self {
		return new self( self::DONE, array(), 0, '', (array) $file, $result );
	}

	/**
	 * A transient failure: the step is retried with back-off, up to the limit.
	 *
	 * @param \WP_Error $error Why.
	 * @return self
	 */
	public static function retry( \WP_Error $error ): self {
		return new self( self::RETRY, array(), 0, '', array(), array(), $error );
	}

	/**
	 * A permanent failure: the job fails and cleanup() runs.
	 *
	 * @param \WP_Error $error Why.
	 * @return self
	 */
	public static function fail( \WP_Error $error ): self {
		return new self( self::FAIL, array(), 0, '', array(), array(), $error );
	}
}
