<?php
/**
 * Async job persistence (D-4): one non-autoloaded options row per job.
 *
 * @package Dpma
 */

namespace Dpma\Jobs;

defined( 'ABSPATH' ) || exit;

/**
 * Stores jobs as `dpma_job_{owner}_{id}` option rows (autoload off).
 *
 * The owner's user id is part of the row name, so a per-user lookup is a
 * direct get_option() — another user's job is structurally unreachable, not
 * filtered — and a per-user listing is one bounded prefix query. Erasure is
 * not: Async_Jobs::erase_user() reads every job (all_jobs()) and matches each
 * record's owner, rather than trusting the row name alone.
 * No custom table: jobs are few, short-lived and read by id.
 *
 * Reads go round the object cache (wp_cache_delete() before get_option(), raw
 * SQL for listings) because the runner and a status poll can run on different
 * PHP workers, and a persistent object cache would otherwise serve one of them
 * a stale state.
 */
final class Job_Store {

	/**
	 * Row name prefix of a job record (`dpma_job_{owner}_{id}`).
	 */
	public const PREFIX = 'dpma_job_';

	/**
	 * Row name prefix of a job's lease (Option_Lock row).
	 */
	public const LOCK_PREFIX = 'dpma_job_lock_';

	/**
	 * Row name prefix of a job's cancel flag.
	 */
	public const CANCEL_PREFIX = 'dpma_job_cancel_';

	/**
	 * GC position: the option_id the last sweep stopped after.
	 */
	public const GC_CURSOR = 'dpma_jobs_gc_cursor';

	/**
	 * Work-folder GC position: the last folder name the sweep examined, so the
	 * next pass resumes after it (F-S28-01).
	 */
	public const DIR_GC_CURSOR = 'dpma_jobs_dir_gc_cursor';

	/**
	 * Lease/cancel-row GC position: the option_id the last sweep stopped after
	 * (F-S29-03).
	 */
	public const AUX_GC_CURSOR = 'dpma_jobs_aux_gc_cursor';

	/**
	 * Post meta key of a job's replay stamp (`{job id}:{unit}`) on whatever the
	 * job created. It is read only while the job can still run a step, so the GC
	 * deletes it with the job.
	 */
	public const ORIGIN_META = '_dpma_job_origin';

	/**
	 * Orphan-stamp GC position: the meta_id the last sweep stopped after.
	 */
	public const ORIGIN_GC_CURSOR = 'dpma_jobs_origin_gc_cursor';

	/**
	 * Largest serialised record save() accepts. Bulk working state belongs in
	 * the job's work directory, not the row.
	 */
	public const MAX_BYTES = 65536;

	/**
	 * Job rows all_jobs() reads per query.
	 */
	private const ALL_JOBS_BATCH = 200;

	/**
	 * Whether $id has the shape of a job id (32 lowercase hex characters).
	 *
	 * @param string $id Candidate id.
	 * @return bool
	 */
	public static function valid_id( string $id ): bool {
		return 1 === preg_match( '/^[a-f0-9]{32}$/', $id );
	}

	/**
	 * Option name of a job record.
	 *
	 * @param int    $owner Owner user id.
	 * @param string $id    Job id.
	 * @return string
	 */
	public static function option_name( int $owner, string $id ): string {
		return self::PREFIX . $owner . '_' . $id;
	}

	/**
	 * The owner user id a job record's option name carries (0 when the name is
	 * not a job record). The privacy registry's `async_job_owner` parser.
	 *
	 * @param string $name Option name.
	 * @return int
	 */
	public static function owner_from_option_name( string $name ): int {
		return 1 === preg_match( '/^dpma_job_([1-9][0-9]*)_[a-f0-9]{32}$/', $name, $m ) ? (int) $m[1] : 0;
	}

	/**
	 * A user's job, read past the object cache; null when there is none.
	 *
	 * @param int    $owner Owner user id.
	 * @param string $id    Job id.
	 * @return Job|null
	 */
	public static function load_job( int $owner, string $id ): ?Job {
		if ( $owner <= 0 || ! self::valid_id( $id ) ) {
			return null;
		}
		$name = self::option_name( $owner, $id );
		wp_cache_delete( $name, 'options' );
		$job = Job::from_array( get_option( $name, null ) );

		return ( null !== $job && $job->id === $id && $job->owner === $owner ) ? $job : null;
	}

	/**
	 * A job by id alone, for the runner (a cron event carries only the id).
	 *
	 * @param string $id Job id.
	 * @return Job|null
	 */
	public static function find_job( string $id ): ?Job {
		global $wpdb;
		if ( ! self::valid_id( $id ) ) {
			return null;
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Lookup of a job row by the id suffix of its name; the runner must read the current row, not a cached copy.
			$wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s LIMIT 5',
				$wpdb->options,
				$wpdb->esc_like( self::PREFIX ) . '%' . $wpdb->esc_like( '_' . $id )
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			$owner = self::owner_from_option_name( (string) $row['option_name'] );
			$job   = $owner > 0 ? Job::from_array( maybe_unserialize( $row['option_value'] ) ) : null;
			if ( null !== $job && $job->id === $id && $job->owner === $owner ) {
				return $job;
			}
		}
		return null;
	}

	/**
	 * Every job a user has, oldest first.
	 *
	 * Not capped: a user can hold at most Async_Jobs::max_active() running jobs
	 * and start Async_Jobs::START_LIMIT per START_WINDOW, and every finished job
	 * is deleted after its TTL, so the set is bounded by those limits rather than
	 * by a silent LIMIT that would undercount the active-job cap.
	 *
	 * @param int $owner Owner user id.
	 * @return Job[]
	 */
	public static function jobs_for_user( int $owner ): array {
		global $wpdb;
		if ( $owner <= 0 ) {
			return array();
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Prefix listing of one user's job rows (autoload off, so not in alloptions); must be current for the active-job cap.
			$wpdb->prepare(
				'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_id ASC',
				$wpdb->options,
				$wpdb->esc_like( self::PREFIX . $owner . '_' ) . '%'
			),
			ARRAY_A
		);

		$jobs = array();
		foreach ( (array) $rows as $row ) {
			if ( self::owner_from_option_name( (string) $row['option_name'] ) !== $owner ) {
				continue;
			}
			$job = Job::from_array( maybe_unserialize( $row['option_value'] ) );
			if ( null !== $job && $job->owner === $owner ) {
				$jobs[] = $job;
			}
		}
		return $jobs;
	}

	/**
	 * Every job on the site, oldest first, for erasure: who a job is about is
	 * decided by its type from its arguments, so no query on the row name can find it.
	 *
	 * Read in batches until the rows run out, never stopping at a limit: an erasure
	 * that did would keep a person's report and report nothing. It leaves the GC
	 * position alone. The set is bounded as jobs_for_user() explains, per user.
	 *
	 * @return Job[]
	 */
	public static function all_jobs(): array {
		$jobs  = array();
		$after = 0;
		do {
			$rows  = self::job_rows( $after, self::ALL_JOBS_BATCH );
			$jobs  = array_merge( $jobs, self::jobs_from_rows( $rows ) );
			$last  = end( $rows );
			$after = false === $last ? $after : (int) $last['option_id'];
			$more  = self::ALL_JOBS_BATCH === count( $rows );
		} while ( $more );

		return $jobs;
	}

	/**
	 * Persist a job.
	 *
	 * @param Job  $job        Job.
	 * @param bool $must_exist Refuse to (re)create a row that is gone — the runner
	 *                         passes true so a job erased mid-tick stays erased.
	 *                         The write is then one conditional UPDATE, so it cannot
	 *                         recreate a record that an erasure deletes at any point
	 *                         before it (an existence check followed by a separate
	 *                         write left that gap).
	 * @return true|\WP_Error
	 */
	public static function save_job( Job $job, bool $must_exist = false ): true|\WP_Error {
		$record     = $job->to_array();
		$serialized = maybe_serialize( $record );
		if ( strlen( $serialized ) > self::MAX_BYTES ) {
			return new \WP_Error( 'dpma_job_record_too_large', 'Job record exceeds the storage limit.' );
		}
		$name = self::option_name( $job->owner, $job->id );
		if ( $must_exist ) {
			return self::save_existing( $name, $serialized );
		}
		update_option( $name, $record, false );
		return true;
	}

	/**
	 * Delete a job's record and its cancel flag.
	 *
	 * @param Job $job Job.
	 * @return void
	 */
	public static function delete_job( Job $job ): void {
		delete_option( self::option_name( $job->owner, $job->id ) );
		self::clear_cancel( $job->id );
	}

	/**
	 * Record a cancel request (written without the lease, so cancelling never
	 * waits on a long step; a duplicate request is a no-op).
	 *
	 * @param string $id Job id.
	 * @return void
	 */
	public static function request_cancel( string $id ): void {
		if ( self::valid_id( $id ) ) {
			add_option( self::CANCEL_PREFIX . $id, time(), '', false );
		}
	}

	/**
	 * Whether a cancel has been requested, read uncached.
	 *
	 * @phpstan-impure The flag is written by another request at any time.
	 *
	 * @param string $id Job id.
	 * @return bool
	 */
	public static function cancel_requested( string $id ): bool {
		return self::valid_id( $id ) && self::row_exists( self::CANCEL_PREFIX . $id );
	}

	/**
	 * Remove a job's cancel flag.
	 *
	 * @param string $id Job id.
	 * @return void
	 */
	public static function clear_cancel( string $id ): void {
		if ( self::valid_id( $id ) ) {
			delete_option( self::CANCEL_PREFIX . $id );
		}
	}

	/**
	 * The next GC batch of job records, resuming after the last sweep's
	 * position so live jobs at the front cannot starve the rest.
	 *
	 * @param int $limit Most records.
	 * @return Job[]
	 */
	public static function gc_batch( int $limit ): array {
		$limit = max( 1, $limit );
		$rows  = self::job_rows( max( 0, (int) get_option( self::GC_CURSOR, 0 ) ), $limit );

		// A short batch reached the end: the next sweep starts from the top.
		$next = count( $rows ) < $limit ? 0 : (int) $rows[ count( $rows ) - 1 ]['option_id'];
		update_option( self::GC_CURSOR, $next, false );

		return self::jobs_from_rows( $rows );
	}

	/**
	 * The next batch of lease and cancel rows, for the GC's stale-row pass,
	 * resuming after the last sweep's position so live leases at the front
	 * cannot starve a stale row behind them (F-S29-03).
	 *
	 * @param int $limit Most rows.
	 * @return array<string,string> Option name => value.
	 */
	public static function aux_rows( int $limit ): array {
		global $wpdb;
		$limit = max( 1, $limit );
		$after = max( 0, (int) get_option( self::AUX_GC_CURSOR, 0 ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- GC sweep over lease/cancel rows by name prefix, bounded by LIMIT and resumed by option_id.
			$wpdb->prepare(
				'SELECT option_id, option_name, option_value FROM %i WHERE option_id > %d AND ( option_name LIKE %s OR option_name LIKE %s ) ORDER BY option_id ASC LIMIT %d',
				$wpdb->options,
				$after,
				$wpdb->esc_like( self::LOCK_PREFIX ) . '%',
				$wpdb->esc_like( self::CANCEL_PREFIX ) . '%',
				$limit
			),
			ARRAY_A
		);
		$rows = (array) $rows;

		// A short batch reached the end: the next sweep starts from the top.
		$next = count( $rows ) < $limit ? 0 : (int) $rows[ count( $rows ) - 1 ]['option_id'];
		if ( $next !== $after ) {
			update_option( self::AUX_GC_CURSOR, $next, false );
		}

		$out = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['option_name'] ] = (string) $row['option_value'];
		}
		return $out;
	}

	/**
	 * A job's replay stamps: the post meta rows `{job id}:{unit}` it left on what it
	 * created. At most $limit rows, oldest first.
	 *
	 * @param string $job_id Job id.
	 * @param int    $limit  Most rows.
	 * @return array<int,int> meta_id => post_id.
	 */
	public static function origin_stamp_ids( string $job_id, int $limit ): array {
		global $wpdb;
		if ( ! self::valid_id( $job_id ) ) {
			return array();
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup of one job's replay stamps by meta_key (indexed) and value prefix; the rows feed delete_origin_stamps(), which clears the meta cache.
			$wpdb->prepare(
				'SELECT meta_id, post_id FROM %i WHERE meta_key = %s AND meta_value LIKE %s ORDER BY meta_id ASC LIMIT %d',
				$wpdb->postmeta,
				self::ORIGIN_META,
				$wpdb->esc_like( $job_id . ':' ) . '%',
				max( 1, $limit )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row['meta_id'] ] = (int) $row['post_id'];
		}
		return $out;
	}

	/**
	 * Delete replay stamps in one statement, then drop what core's per-row delete
	 * would have: each post's meta cache and the posts last-changed token.
	 *
	 * Core's `deleted_post_meta` hooks are not fired for this private key. Every
	 * listener on them is guarded by key, and none names the stamp key.
	 *
	 * @param array<int,int> $rows meta_id => post_id, as origin_stamp_ids() returns.
	 * @return int Rows deleted.
	 */
	public static function delete_origin_stamps( array $rows ): int {
		global $wpdb;
		$mids = array_values( array_filter( array_map( 'intval', array_keys( $rows ) ) ) );
		if ( array() === $mids ) {
			return 0;
		}

		// The key stays in the predicate so an id that is not a replay stamp is never deleted.
		$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Set delete of one job's replay stamps by meta_id (primary key) and meta_key, prepared; the meta cache is cleared below.
			$wpdb->prepare(
				'DELETE FROM %i WHERE meta_key = %s AND meta_id IN ( ' . implode( ', ', array_fill( 0, count( $mids ), '%d' ) ) . ' )',
				array_merge( array( $wpdb->postmeta, self::ORIGIN_META ), $mids )
			)
		);

		$deleted = (int) $deleted;
		if ( $deleted > 0 ) {
			wp_cache_delete_multiple( array_values( array_unique( array_filter( array_map( 'intval', $rows ) ) ) ), 'post_meta' );
			wp_cache_set_posts_last_changed();
		}
		return $deleted;
	}

	/**
	 * The next batch of replay stamps, whatever job wrote them, for the GC's orphan
	 * pass. Resumes after the last pass's position, so the sweep covers every stamp
	 * over successive passes while each one stays bounded.
	 *
	 * @param int $limit Most rows.
	 * @return array<int,string> meta_id => stamp value.
	 */
	public static function origin_stamp_batch( int $limit ): array {
		global $wpdb;
		$limit = max( 1, $limit );
		$after = max( 0, (int) get_option( self::ORIGIN_GC_CURSOR, 0 ) );

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- GC sweep over replay stamps by meta_key (indexed), bounded by LIMIT and resumed by meta_id.
			$wpdb->prepare(
				'SELECT meta_id, meta_value FROM %i WHERE meta_key = %s AND meta_id > %d ORDER BY meta_id ASC LIMIT %d',
				$wpdb->postmeta,
				self::ORIGIN_META,
				$after,
				$limit
			),
			ARRAY_A
		);
		$rows = (array) $rows;

		// A short batch reached the end: the next sweep starts from the top.
		$next = count( $rows ) < $limit ? 0 : (int) $rows[ count( $rows ) - 1 ]['meta_id'];
		if ( $next !== $after ) {
			update_option( self::ORIGIN_GC_CURSOR, $next, false );
		}

		$out = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row['meta_id'] ] = (string) $row['meta_value'];
		}
		return $out;
	}

	/**
	 * The next job record rows after an option_id, lease and cancel rows excluded.
	 *
	 * @param int $after Option ID to resume after.
	 * @param int $limit Most rows.
	 * @return array<int, array<string, mixed>>
	 */
	private static function job_rows( int $after, int $limit ): array {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- GC sweep over job rows by name prefix, bounded by LIMIT and resumed by option_id.
			$wpdb->prepare(
				'SELECT option_id, option_name, option_value FROM %i WHERE option_id > %d AND option_name LIKE %s AND option_name NOT LIKE %s AND option_name NOT LIKE %s ORDER BY option_id ASC LIMIT %d',
				$wpdb->options,
				$after,
				$wpdb->esc_like( self::PREFIX ) . '%',
				$wpdb->esc_like( self::LOCK_PREFIX ) . '%',
				$wpdb->esc_like( self::CANCEL_PREFIX ) . '%',
				$limit
			),
			ARRAY_A
		);

		return (array) $rows;
	}

	/**
	 * The valid job records among rows job_rows() read.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows.
	 * @return Job[]
	 */
	private static function jobs_from_rows( array $rows ): array {
		$jobs = array();
		foreach ( $rows as $row ) {
			$owner = self::owner_from_option_name( (string) $row['option_name'] );
			$job   = $owner > 0 ? Job::from_array( maybe_unserialize( $row['option_value'] ) ) : null;
			if ( null !== $job && $job->owner === $owner ) {
				$jobs[] = $job;
			}
		}
		return $jobs;
	}

	/**
	 * Overwrite a job record that still exists; never create one.
	 *
	 * @param string $name       Option name of the record.
	 * @param string $serialized The record, serialised as the options API stores it.
	 * @return true|\WP_Error `dpma_job_gone` when the row does not exist.
	 */
	private static function save_existing( string $name, string $serialized ): true|\WP_Error {
		global $wpdb;

		$changed = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- A conditional write of an existing job row: no Core API updates a row only if it exists, and update_option() would recreate an erased one. The cache entry is dropped below.
			$wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s', $wpdb->options, $serialized, $name )
		);
		wp_cache_delete( $name, 'options' );

		if ( false === $changed ) {
			return new \WP_Error( 'dpma_job_not_saved', 'The job could not be saved.' );
		}
		// MySQL counts 0 rows for an UPDATE that left the value as it was, so 0 means
		// "gone" only when the row is missing as well.
		if ( 0 === (int) $changed && ! self::row_exists( $name ) ) {
			return new \WP_Error( 'dpma_job_gone', 'The job no longer exists.' );
		}
		return true;
	}

	/**
	 * Whether an options row exists, read uncached.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	private static function row_exists( string $name ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Existence check that must see the current row, not a cached copy.
			$wpdb->prepare( 'SELECT option_id FROM %i WHERE option_name = %s', $wpdb->options, $name )
		);
	}
}
