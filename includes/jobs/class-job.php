<?php
/**
 * Async job record (D-4).
 *
 * @package Dpma
 */

namespace Dpma\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Immutable view of one stored job. Changes are made with the with_*() copies
 * and persisted by Job_Store::save_job().
 *
 * Stored shape (schema `v` = 1): v, id, type, owner, status, args, cursor,
 * total, done, label, attempts, error {code, message}, file {dir_token, name,
 * display_name, mime, bytes, sha256}, result, dir, planned, created, updated,
 * heartbeat, finished, expires, inline_tick (optional, read with a default of
 * false). `dir` is the work directory token
 * (jobs/{dir}/); it is distinct from the id, which travels in URLs, and never
 * leaves the server.
 */
final class Job {

	public const SCHEMA = 1;

	public const QUEUED    = 'queued';
	public const RUNNING   = 'running';
	public const COMPLETE  = 'complete';
	public const FAILED    = 'failed';
	public const CANCELLED = 'cancelled';

	/**
	 * Every status.
	 *
	 * @var string[]
	 */
	public const STATUSES = array( self::QUEUED, self::RUNNING, self::COMPLETE, self::FAILED, self::CANCELLED );

	/**
	 * Statuses a job never leaves.
	 *
	 * @var string[]
	 */
	public const TERMINAL = array( self::COMPLETE, self::FAILED, self::CANCELLED );

	/**
	 * Build a job from its fields.
	 *
	 * @param string              $id        32 hex characters.
	 * @param string              $type      Job type id.
	 * @param int                 $owner     User who started it.
	 * @param string              $status    One of STATUSES.
	 * @param array<string,mixed> $args      Validated arguments.
	 * @param array<string,mixed> $cursor    Type-defined position.
	 * @param int                 $total     Units of work in all.
	 * @param int                 $done      Units done.
	 * @param string              $label     Progress text key.
	 * @param int                 $attempts  Consecutive ticks without progress.
	 * @param array<string,mixed> $error     {code, message} when failed.
	 * @param array<string,mixed> $file      Output file metadata when complete.
	 * @param array<string,mixed> $result    Small result for non-file jobs.
	 * @param string              $dir       Work directory token.
	 * @param bool                $planned   Whether plan() has run.
	 * @param int                 $created   Unix time.
	 * @param int                 $updated   Unix time.
	 * @param int                 $heartbeat Unix time of the last runner save.
	 * @param int                 $finished  Unix time (0 while active).
	 * @param int                 $expires   Unix time the record is deleted (0 while active).
	 * @param bool                $inline_tick Whether the last tick that ran was run by a status poll rather than cron.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $type,
		public readonly int $owner,
		public readonly string $status,
		public readonly array $args,
		public readonly array $cursor,
		public readonly int $total,
		public readonly int $done,
		public readonly string $label,
		public readonly int $attempts,
		public readonly array $error,
		public readonly array $file,
		public readonly array $result,
		public readonly string $dir,
		public readonly bool $planned,
		public readonly int $created,
		public readonly int $updated,
		public readonly int $heartbeat,
		public readonly int $finished,
		public readonly int $expires,
		public readonly bool $inline_tick = false
	) {
	}

	/**
	 * A new queued job.
	 *
	 * @param string              $id    Job id.
	 * @param string              $type  Type id.
	 * @param int                 $owner Owner user id.
	 * @param array<string,mixed> $args  Validated arguments.
	 * @param string              $dir   Work directory token.
	 * @param int                 $now   Unix time.
	 * @return self
	 */
	public static function new_job( string $id, string $type, int $owner, array $args, string $dir, int $now ): self {
		return new self( $id, $type, $owner, self::QUEUED, $args, array(), 0, 0, '', 0, array(), array(), array(), $dir, false, $now, $now, $now, 0, 0 );
	}

	/**
	 * Rebuild a job from its stored array; null when the value is not a job.
	 *
	 * @param mixed $raw Stored value.
	 * @return self|null
	 */
	public static function from_array( $raw ): ?self {
		if ( ! is_array( $raw ) || self::SCHEMA !== ( $raw['v'] ?? null ) ) {
			return null;
		}
		$id     = (string) ( $raw['id'] ?? '' );
		$status = (string) ( $raw['status'] ?? '' );
		$owner  = (int) ( $raw['owner'] ?? 0 );
		if ( ! Job_Store::valid_id( $id ) || $owner <= 0 || ! in_array( $status, self::STATUSES, true ) ) {
			return null;
		}

		return new self(
			$id,
			(string) ( $raw['type'] ?? '' ),
			$owner,
			$status,
			(array) ( $raw['args'] ?? array() ),
			(array) ( $raw['cursor'] ?? array() ),
			max( 0, (int) ( $raw['total'] ?? 0 ) ),
			max( 0, (int) ( $raw['done'] ?? 0 ) ),
			(string) ( $raw['label'] ?? '' ),
			max( 0, (int) ( $raw['attempts'] ?? 0 ) ),
			(array) ( $raw['error'] ?? array() ),
			(array) ( $raw['file'] ?? array() ),
			(array) ( $raw['result'] ?? array() ),
			(string) ( $raw['dir'] ?? '' ),
			(bool) ( $raw['planned'] ?? false ),
			(int) ( $raw['created'] ?? 0 ),
			(int) ( $raw['updated'] ?? 0 ),
			(int) ( $raw['heartbeat'] ?? 0 ),
			(int) ( $raw['finished'] ?? 0 ),
			(int) ( $raw['expires'] ?? 0 ),
			(bool) ( $raw['inline_tick'] ?? false )
		);
	}

	/**
	 * The stored array.
	 *
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'v'           => self::SCHEMA,
			'id'          => $this->id,
			'type'        => $this->type,
			'owner'       => $this->owner,
			'status'      => $this->status,
			'args'        => $this->args,
			'cursor'      => $this->cursor,
			'total'       => $this->total,
			'done'        => $this->done,
			'label'       => $this->label,
			'attempts'    => $this->attempts,
			'error'       => $this->error,
			'file'        => $this->file,
			'result'      => $this->result,
			'dir'         => $this->dir,
			'planned'     => $this->planned,
			'created'     => $this->created,
			'updated'     => $this->updated,
			'heartbeat'   => $this->heartbeat,
			'finished'    => $this->finished,
			'expires'     => $this->expires,
			'inline_tick' => $this->inline_tick,
		);
	}

	/**
	 * Whether the job has finished (complete, failed or cancelled).
	 *
	 * @return bool
	 */
	public function is_terminal(): bool {
		return in_array( $this->status, self::TERMINAL, true );
	}

	/**
	 * Whole-number percentage done (100 when complete).
	 *
	 * @return int
	 */
	public function percent(): int {
		if ( self::COMPLETE === $this->status ) {
			return 100;
		}
		if ( $this->total <= 0 ) {
			return 0;
		}
		return (int) max( 0, min( 100, floor( $this->done * 100 / $this->total ) ) );
	}

	/**
	 * Copy with fields replaced.
	 *
	 * @param array<string,mixed> $changes Field => value.
	 * @return self
	 * @throws \InvalidArgumentException When the change would make the record invalid.
	 */
	public function with_changes( array $changes ): self {
		$copy = self::from_array( array_merge( $this->to_array(), $changes ) );
		if ( null === $copy ) {
			throw new \InvalidArgumentException( 'A job change produced an invalid record.' );
		}
		return $copy;
	}
}
