<?php
/**
 * Structured event log — replaces ad-hoc debug output calls.
 *
 * Provides info/warning/error/security_event methods backed by a custom
 * DB table with bounded retention. Records migrations, flag transitions,
 * blocked requests and the governance actions the plugin fires
 * (see register_governance_audit()).
 *
 * Usage (static):
 *   \Dpma\Event_Log::info( 'dpma_rest_anon_blocked', [ 'endpoint' => '/search' ] );
 *   \Dpma\Event_Log::security_event( 'rest_token_rejected', [ 'token' => '***' ] );
 *
 * A write is best effort: if the custom table is unavailable the entry is
 * dropped, and the first failure of a request is reported through
 * wp_trigger_error() (see report_write_failure()).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

class Event_Log {

	const TABLE_SUFFIX = 'dpma_event_log';

	/**
	 * F-S38-04 (D-12) — the subject index: one row per person an entry names.
	 *
	 * The personal-data exporter and eraser used to find a person's entries by
	 * OR'd leading-wildcard LIKEs over the `context` JSON, a full scan of the
	 * log per page. Each entry now records the user IDs it names (the actor
	 * column and every identity key in the context, any depth) here, so they
	 * read the person's event ids from an index range instead. The rows hold
	 * user IDs as keys only; they are written with the entry, deleted with it
	 * by prune(), and deleted for a person by the eraser (Privacy_Registry
	 * store `event_log_subjects`).
	 */
	const SUBJECTS_TABLE_SUFFIX = 'dpma_event_log_subjects';

	/**
	 * `subject_type` of a row keyed by a WordPress user ID. The log names
	 * people by user ID only (Privacy_Registry::EVENT_IDENTITY_KEYS); the
	 * column leaves room for another key type without a schema change.
	 */
	const SUBJECT_TYPE_USER = 'user';

	/**
	 * Autoloaded marker: every entry written before the index existed has been
	 * indexed. Until it exists the exporter and eraser keep the
	 * LIKE scan, so a person's entries are never missed; a subject write that
	 * fails deletes it, and the backfill runs again.
	 */
	const SUBJECTS_READY_OPTION = 'dpma_event_subjects_ready';

	/**
	 * The backfill's cursor (the last event id indexed), while it runs.
	 */
	const SUBJECTS_CURSOR_OPTION = 'dpma_migrate_event_subjects_cursor';

	/**
	 * Entries the backfill reads per batch.
	 */
	const SUBJECTS_BACKFILL_BATCH = 500;

	/**
	 * Entries prune() deletes per statement.
	 */
	const PRUNE_BATCH = 1000;

	/**
	 * PRIVF-06 / PRIV-02 — the `context` keys that may hold a WordPress user ID.
	 *
	 * The `user_id` COLUMN records the actor (write() stores the current user),
	 * so a writer never repeats the actor in context. A person who is not the
	 * actor goes under `subject_user_id`; `approved_by`, `rejected_by` and
	 * `author` are the changelog's own fields (`approved_by` exists on
	 * `version_approved` and `rejected_by` on `version_rejected`, because
	 * token-path decisions run as user 0). The eraser and exporter walk
	 * these keys at any depth, plus the legacy keys older rows carry
	 * (Privacy_Registry::EVENT_LEGACY_IDENTITY_KEYS). A unit test fails on any
	 * other identity-shaped key in a writer.
	 *
	 * Alias of Privacy_Registry::EVENT_IDENTITY_KEYS, kept for its name.
	 *
	 * @var string[]
	 */
	const USER_ID_CONTEXT_KEYS = Privacy_Registry::EVENT_IDENTITY_KEYS;

	/**
	 * Events the retention prune never deletes (S7-1).
	 *
	 * Each explains a change to a record that is kept indefinitely: an erasure
	 * that anonymised and rehashed (or deleted) acknowledgement rows, or a
	 * rehash or re-seal of acknowledgement rows. The two re-seal events are not
	 * written by any 1.0.0 code path; they are audit entries already on live
	 * sites, recording a rehash and a re-seal done before 1.0.0, and they keep
	 * explaining those rows' integrity hashes. Pruned at 30 days, the explanation would vanish while the changed record — and its
	 * changed integrity hash — remained. None carries a user id in its context, but
	 * every row's actor column holds the ID of the staff member who made the change
	 * (never the person whose record it was), which the privacy-policy text says;
	 * that actor ID is erased like any other row's. Other plugins add their own
	 * through the `dpma_event_log_retained_events` filter (see retained_events()).
	 *
	 * @var string[]
	 */
	const RETAINED_EVENTS = array(
		'ack_records_redacted',
		'ack_records_erased',
		'ack_records_rehashed', // An audit entry already on live sites (a pre-1.0.0 rehash); no 1.0.0 code writes it.
		'ack_records_resealed', // An audit entry already on live sites (the pre-1.0.0 re-seal to the keyed seal); no 1.0.0 code writes it.
	);

	const LEVEL_INFO     = 'info';
	const LEVEL_WARNING  = 'warning';
	const LEVEL_ERROR    = 'error';
	const LEVEL_SECURITY = 'security';

	/**
	 * Default retention: 30 days. The effective window is the
	 * dpma_event_log_retention_days setting (Cron::RETENTION_DEFAULTS).
	 */
	const DEFAULT_RETENTION_DAYS = 30;

	/**
	 * Whether this request has already reported a failed write.
	 *
	 * @var bool
	 */
	private static $write_failure_reported = false;

	/**
	 * Log an informational event.
	 *
	 * @param string $event   Machine-readable event key (snake_case).
	 * @param array  $context Optional context key-value pairs.
	 */
	public static function info( string $event, array $context = array() ): void {
		self::write( self::LEVEL_INFO, $event, $context );
	}

	/**
	 * Log a warning.
	 */
	public static function warning( string $event, array $context = array() ): void {
		self::write( self::LEVEL_WARNING, $event, $context );
	}

	/**
	 * Log an error.
	 */
	public static function error( string $event, array $context = array() ): void {
		self::write( self::LEVEL_ERROR, $event, $context );
	}

	/**
	 * Log a security-relevant event (invalid token, blocked path, cap check failed, etc.).
	 */
	public static function security_event( string $event, array $context = array() ): void {
		self::write( self::LEVEL_SECURITY, $event, $context );
	}

	/**
	 * F11 — subscribe the audit log to the governance actions the plugin already
	 * fires, so the log is populated by default. Without these listeners the
	 * event-log table stayed empty after acknowledgements, version submissions,
	 * approvals, rejections, and sign-offs.
	 *
	 * Call once during plugin boot. Context is small scalar values: document
	 * IDs, version labels and short codes, plus a rejection's sanitised reason
	 * text. A person is recorded by user ID only (the keys in
	 * {@see self::USER_ID_CONTEXT_KEYS}), never by name.
	 *
	 * @return void
	 */
	public static function register_governance_audit(): void {
		add_action(
			'dpma_acknowledgement_recorded',
			static function ( $document_id, $user_id, $version ) {
				self::info(
					'acknowledgement_recorded',
					array(
						'document_id'     => (int) $document_id,
						'subject_user_id' => (int) $user_id,
						'version'         => (string) $version,
					)
				);
			},
			10,
			3
		);

		add_action(
			'dpma_acknowledgements_invalidated',
			static function ( $document_id, $new_version ) {
				self::info(
					'acknowledgements_invalidated',
					array(
						'document_id' => (int) $document_id,
						'new_version' => (string) $new_version,
					)
				);
			},
			10,
			2
		);

		// F-S39-01 — recorded in the request that made the hold, whether or not
		// approval emails are on, with the author of the held change.
		add_action(
			'dpma_version_held',
			static function ( $post_id, $entry = array() ) {
				self::info(
					'version_pending_approval',
					array(
						'document_id' => (int) $post_id,
						'version'     => is_array( $entry ) && isset( $entry['version'] ) ? (string) $entry['version'] : '',
						'author'      => is_array( $entry ) && isset( $entry['author'] ) ? (int) $entry['author'] : 0,
					)
				);
			},
			10,
			2
		);

		add_action(
			'dpma_version_approved',
			static function ( $post_id, $entry = array() ) {
				$context = array(
					'document_id' => (int) $post_id,
					'version'     => is_array( $entry ) && isset( $entry['version'] ) ? (string) $entry['version'] : '',
					// P-L3: token-path approvals run as the anonymous WP user
					// (uid 0), so the event-log actor cannot identify the
					// approver. The approver IS recorded on the changelog entry
					// (approved_by); surface it in the event context too so an
					// auditor reading only dpma_event_log sees who approved.
					'approved_by' => is_array( $entry ) && isset( $entry['approved_by'] ) ? (int) $entry['approved_by'] : 0,
				);
				// F-S44-04: with no approver resolved, how it was approved.
				if ( is_array( $entry ) && ! empty( $entry['via'] ) ) {
					$context['via'] = sanitize_key( (string) $entry['via'] );
				}
				self::info( 'version_approved', $context );
			},
			10,
			2
		);

		add_action(
			'dpma_version_rejected',
			static function ( $post_id, $entry = array(), $reason = '' ) {
				$context = array(
					'document_id' => (int) $post_id,
					'version'     => is_array( $entry ) && isset( $entry['version'] ) ? (string) $entry['version'] : '',
					'reason'      => sanitize_text_field( (string) $reason ),
					// F15-01: a token-path rejection runs as uid 0, like the approve
					// side (P-L3); the decider is recorded on the entry.
					'rejected_by' => is_array( $entry ) && isset( $entry['rejected_by'] ) ? (int) $entry['rejected_by'] : 0,
				);
				// F-S44-04: with no decider resolved, how it was rejected.
				if ( is_array( $entry ) && ! empty( $entry['via'] ) ) {
					$context['via'] = sanitize_key( (string) $entry['via'] );
				}
				self::info( 'version_rejected', $context );
			},
			10,
			3
		);

		// S1-1 / F25-01 — a document awaiting approval to go live was switched
		// back to draft, made private or trashed before a decision.
		add_action(
			'dpma_pending_version_withdrawn',
			static function ( $post_id, $entry = array() ) {
				self::info(
					'pending_version_withdrawn',
					array(
						'document_id' => (int) $post_id,
						'version'     => is_array( $entry ) && isset( $entry['version'] ) ? (string) $entry['version'] : '',
						'initial'     => is_array( $entry ) && ! empty( $entry['initial'] ),
					)
				);
			},
			10,
			2
		);

		// A held change's approval link was voided (the change was re-staged or
		// resubmitted): an approval-trail event. Carries no user id and is not
		// retained, so the ordinary prune window applies.
		add_action(
			'dpma_version_pending_voided',
			static function ( $post_id, $reason = '' ) {
				self::info(
					'version_pending_voided',
					array(
						'document_id' => (int) $post_id,
						'reason'      => sanitize_key( (string) $reason ),
					)
				);
			},
			10,
			2
		);

		add_action(
			'dpma_version_rollback',
			static function ( $post_id, $version = '' ) {
				self::info(
					'version_rollback',
					array(
						'document_id' => (int) $post_id,
						'version'     => (string) $version,
					)
				);
			},
			10,
			2
		);

		add_action(
			'dpma_owner_attestation_recorded',
			static function ( $document_id, $user_id ) {
				self::info(
					'owner_attestation_recorded',
					array(
						'document_id'     => (int) $document_id,
						'subject_user_id' => (int) $user_id,
					)
				);
			},
			10,
			2
		);

		add_action(
			'dpma_suggestion_approved',
			static function ( $suggestion_id ) {
				self::info( 'suggestion_approved', array( 'suggestion_id' => (int) $suggestion_id ) );
			},
			10,
			1
		);

		add_action(
			'dpma_suggestion_rejected',
			static function ( $suggestion_id ) {
				self::info( 'suggestion_rejected', array( 'suggestion_id' => (int) $suggestion_id ) );
			},
			10,
			1
		);
	}

	/**
	 * Write a log entry.
	 *
	 * @param string $level   One of the LEVEL_* constants.
	 * @param string $event   Machine-readable key.
	 * @param array  $context Arbitrary context data; will be JSON-encoded.
	 */
	private static function write( string $level, string $event, array $context ): void {
		global $wpdb;

		if ( ! ( $wpdb instanceof \wpdb ) ) {
			return;
		}

		$table   = $wpdb->prefix . self::TABLE_SUFFIX;
		$actor   = (int) get_current_user_id();
		$encoded = wp_json_encode( $context );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Insert into plugin-owned dpma_event_log custom table via $wpdb->insert(); values parameterized by WP format specifiers; no core object-cache layer for custom tables.
		$inserted = $wpdb->insert(
			$table,
			array(
				'level'      => sanitize_key( $level ),
				'event'      => sanitize_key( $event ),
				'context'    => $encoded,
				'user_id'    => $actor,
				'created_at' => current_time( 'mysql', true ), // UTC.
			),
			array( '%s', '%s', '%s', '%d', '%s' )
		);

		if ( false === $inserted ) {
			self::report_write_failure( $level, $event );
			return;
		}

		// Read from the stored JSON, exactly as the backfill, the exporter and
		// the eraser read the entry.
		$subjects = self::subject_user_ids( is_string( $encoded ) ? json_decode( $encoded, true ) : null, $actor );
		if ( array() === $subjects ) {
			return;
		}

		// Best effort, like the entry itself: a subject row that cannot be
		// written never takes the entry with it. It does stop the index being
		// trusted until the backfill has run again, so the entry is still found.
		$event_id = (int) $wpdb->insert_id;
		if ( $event_id <= 0 || ! self::insert_subjects( array( $event_id => $subjects ) ) ) {
			self::invalidate_subject_index( $event_id );
		}
	}

	/**
	 * Report, once per request, that an entry could not be written.
	 *
	 * Through wp_trigger_error(), which reaches the debug log when WP_DEBUG is on.
	 * Never an event-log entry: the table is what just failed, and a row per
	 * failed write would retry the same insert on every call for the rest of the
	 * request. The message names the level and event key only, never the context
	 * or the database error text, which can quote the values written. The check
	 * for the function keeps the class loadable without WordPress, as the test
	 * bootstraps load it.
	 *
	 * @param string $level Entry level.
	 * @param string $event Entry event key.
	 */
	private static function report_write_failure( string $level, string $event ): void {
		if ( self::$write_failure_reported ) {
			return;
		}
		self::$write_failure_reported = true;

		if ( function_exists( 'wp_trigger_error' ) ) {
			wp_trigger_error(
				__METHOD__,
				sprintf(
					'An event log entry (%1$s, "%2$s") could not be written to the event log table; further failed writes in this request are not reported.',
					sanitize_key( $level ),
					sanitize_key( $event )
				),
				E_USER_WARNING
			);
		}
	}

	/**
	 * The user IDs an entry names: the actor, and every identity key of the
	 * context at any depth (current and legacy keys, the ones the exporter and
	 * eraser match) whose value is a positive numeric ID.
	 *
	 * @param mixed $context Entry context (decoded).
	 * @param int   $actor   The entry's `user_id` column (0 = none).
	 * @return int[] Distinct user IDs, ascending.
	 */
	public static function subject_user_ids( $context, int $actor = 0 ): array {
		$ids = array();
		if ( $actor > 0 ) {
			$ids[ $actor ] = true;
		}
		self::collect_subject_ids( $context, $ids );
		$out = array_map( 'intval', array_keys( $ids ) );
		sort( $out );
		return $out;
	}

	/**
	 * Walk one context node for identity keys.
	 *
	 * @param mixed            $node Decoded context node.
	 * @param array<int, true> $ids  User IDs found so far.
	 * @return void
	 */
	private static function collect_subject_ids( $node, array &$ids ): void {
		if ( ! is_array( $node ) ) {
			return;
		}
		$keys = array_merge( Privacy_Registry::EVENT_IDENTITY_KEYS, Privacy_Registry::EVENT_LEGACY_IDENTITY_KEYS );
		foreach ( $node as $key => $value ) {
			if ( is_array( $value ) ) {
				self::collect_subject_ids( $value, $ids );
			} elseif ( in_array( (string) $key, $keys, true ) && is_numeric( $value ) && (int) $value > 0 ) {
				$ids[ (int) $value ] = true;
			}
		}
	}

	/**
	 * Write subject rows, ignoring rows that already exist.
	 *
	 * @param array<int, int[]> $subjects Event id => user IDs.
	 * @param bool              $probe    Check the table exists first (the
	 *                                    backfill's caller has confirmed it).
	 * @return bool False when the table is missing or the write failed.
	 */
	private static function insert_subjects( array $subjects, bool $probe = true ): bool {
		global $wpdb;

		$table = $wpdb->prefix . self::SUBJECTS_TABLE_SUFFIX;
		if ( $probe && ! dpma_owned_table_exists( $table ) ) {
			return false;
		}

		// One literal single-row statement per subject (an event carries one to
		// three; the backfill writes a bounded batch from cron).
		$written = true;
		foreach ( $subjects as $event_id => $user_ids ) {
			foreach ( $user_ids as $user_id ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Write to the plugin-owned subject index; the table is bound via %i and every value via %d / %s.
				$result = $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (event_id, subject_type, subject_key) VALUES (%d, %s, %s)', $table, (int) $event_id, self::SUBJECT_TYPE_USER, (string) (int) $user_id ) );
				if ( false === $result ) {
					$written = false;
				}
			}
		}

		return $written;
	}

	/**
	 * Whether the exporter and eraser may read a person's entries from the
	 * subject index: the backfill has completed and the table exists.
	 *
	 * @return bool
	 */
	public static function subject_index_ready(): bool {
		global $wpdb;

		return false !== get_option( self::SUBJECTS_READY_OPTION, false )
			&& dpma_table_exists( $wpdb->prefix . self::SUBJECTS_TABLE_SUFFIX );
	}

	/**
	 * Stop trusting the subject index until the backfill has run again (a
	 * subject row could not be written, or an erasure could not rewrite an
	 * entry). The exporter and eraser fall back to the LIKE scan meanwhile;
	 * Activator::maybe_upgrade() reruns the backfill, and INSERT IGNORE keeps
	 * the rows already there.
	 *
	 * With the id of the first entry the index may now miss, the backfill's
	 * cursor is only lowered to just before it (never raised), so the rerun
	 * covers what the failure could have missed instead of the whole log.
	 * Without an id (0) the backfill restarts from the beginning.
	 *
	 * @param int $from_event_id Lowest event id whose subject rows may be missing or stale; 0 when unknown.
	 * @return void
	 */
	public static function invalidate_subject_index( int $from_event_id = 0 ): void {
		// Each read first: delete_option() queries even for a row that is not
		// there, and while the index is being rebuilt every write naming a person
		// comes through here.
		$was_ready = false !== get_option( self::SUBJECTS_READY_OPTION, false );
		if ( $was_ready ) {
			delete_option( self::SUBJECTS_READY_OPTION );
		}

		$cursor = get_option( self::SUBJECTS_CURSOR_OPTION, false );
		if ( $from_event_id <= 0 ) {
			if ( false !== $cursor ) {
				delete_option( self::SUBJECTS_CURSOR_OPTION );
			}
			return;
		}

		// No cursor and never ready: the backfill has not started, so it reads
		// every entry anyway. No cursor and ready: it finished, and only this
		// entry (and any after it, harmlessly) needs reading again.
		if ( false === $cursor && ! $was_ready ) {
			return;
		}

		$lowered = $from_event_id - 1;
		if ( false !== $cursor && (int) $cursor <= $lowered ) {
			return;
		}
		if ( $lowered <= 0 ) {
			if ( false !== $cursor ) {
				delete_option( self::SUBJECTS_CURSOR_OPTION );
			}
			return;
		}
		// Not autoloaded: read only while the backfill runs.
		update_option( self::SUBJECTS_CURSOR_OPTION, $lowered, false );
	}

	/**
	 * Index the entries the subject index does not yet cover (a rebuild after
	 * a failed subject write).
	 *
	 * Reads the log in id order from the cursor, a batch of
	 * SUBJECTS_BACKFILL_BATCH at a time, and writes each entry's subject rows
	 * with INSERT IGNORE, so a rerun, or an entry indexed by write() meanwhile,
	 * is harmless. Each batch first asks $claim_batch (the upgrade budget and
	 * lock renewal); the cursor is stored after every full batch, and the
	 * autoloaded ready marker is written only once a batch comes back short.
	 *
	 * Run under the upgrade lock, once both tables are confirmed to exist
	 * (Activator::run_event_subjects_backfill()).
	 *
	 * @param callable():bool $claim_batch Whether the next batch may run.
	 * @return bool True once every entry is indexed (marker written).
	 */
	public static function backfill_subjects( callable $claim_batch ): bool {
		global $wpdb;

		if ( false !== get_option( self::SUBJECTS_READY_OPTION, false ) ) {
			return true;
		}

		$log    = $wpdb->prefix . self::TABLE_SUFFIX;
		$cursor = (int) get_option( self::SUBJECTS_CURSOR_OPTION, 0 );
		do {
			if ( ! $claim_batch() ) {
				return false;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Subject-index rebuild read: one primary-key keyset page (LIMIT) of the plugin-owned event log. A live recovery path, not migration code: backfill_subjects() reruns whenever invalidate_subject_index() fires (a failed index write, a prune, an erasure). Each page is read once.
			$rows = (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, context, user_id FROM %i WHERE id > %d ORDER BY id ASC LIMIT %d', $log, $cursor, self::SUBJECTS_BACKFILL_BATCH ), ARRAY_A );

			$batch = array();
			foreach ( $rows as $row ) {
				$ids = self::subject_user_ids( json_decode( (string) $row['context'], true ), (int) $row['user_id'] );
				if ( array() !== $ids ) {
					$batch[ (int) $row['id'] ] = $ids;
				}
			}
			if ( array() !== $batch && ! self::insert_subjects( $batch, false ) ) {
				return false; // The cursor is not moved past an unwritten batch.
			}

			$full = self::SUBJECTS_BACKFILL_BATCH === count( $rows );
			if ( array() !== $rows ) {
				$cursor = (int) $rows[ count( $rows ) - 1 ]['id'];
			}
			if ( $full ) {
				// Not autoloaded: read only while this migration runs.
				update_option( self::SUBJECTS_CURSOR_OPTION, $cursor, false );
			}
		} while ( $full );

		delete_option( self::SUBJECTS_CURSOR_OPTION );
		// Autoloaded: the exporter, the eraser and maybe_upgrade() read it.
		update_option( self::SUBJECTS_READY_OPTION, time(), true );
		return true;
	}

	/**
	 * Create or update the event log table and its subject index. Called from
	 * Activator::create_tables().
	 *
	 * `user_created_idx` serves the eraser's actor rewrite
	 * (`user_id = %d`). The subject index (F-S38-04) serves the
	 * exporter's and eraser's per-person reads: `subject_idx` is the range
	 * (subject_type, subject_key) in event-id order; the primary key makes a
	 * rewrite idempotent and serves prune()'s delete by event id.
	 */
	public static function maybe_create_table(): void {
		global $wpdb;

		$table           = $wpdb->prefix . self::TABLE_SUFFIX;
		$subjects_table  = $wpdb->prefix . self::SUBJECTS_TABLE_SUFFIX;
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            level VARCHAR(20) NOT NULL,
            event VARCHAR(100) NOT NULL,
            context LONGTEXT DEFAULT NULL,
            user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY level_idx (level),
            KEY event_idx (event),
            KEY created_at_idx (created_at),
            KEY user_created_idx (user_id, created_at)
        ) {$charset_collate};";

		$sql_subjects = "CREATE TABLE {$subjects_table} (
            event_id BIGINT UNSIGNED NOT NULL,
            subject_type VARCHAR(16) NOT NULL,
            subject_key VARCHAR(64) NOT NULL,
            PRIMARY KEY (event_id, subject_type, subject_key),
            KEY subject_idx (subject_type, subject_key, event_id)
        ) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		dbDelta( $sql_subjects );
	}

	/**
	 * The events the retention prune keeps: Free's own list plus any a plugin
	 * adds through the filter.
	 *
	 * Free's own events are always kept, whatever a filter callback returns.
	 *
	 * @return string[] Event names.
	 */
	private static function retained_events(): array {
		/**
		 * Filters the log events the retention prune never deletes.
		 *
		 * The default is the built-in list. A plugin that writes events which
		 * explain a change to a record it keeps indefinitely adds their names.
		 *
		 * @param string[] $events Event names.
		 */
		$filtered = array_filter( array_map( 'sanitize_key', (array) apply_filters( 'dpma_event_log_retained_events', self::RETAINED_EVENTS ) ) );

		return array_values( array_unique( array_merge( self::RETAINED_EVENTS, $filtered ) ) );
	}

	/**
	 * Prune log entries older than the configured retention window.
	 * Called by cron (the `dpma_event_log_prune` event, listed in Cron::HOOKS).
	 */
	public static function prune(): void {
		global $wpdb;

		// PRIV-18 — the saved setting, else the default, then the filter of the
		// same name: the resolver every other window and the privacy-policy
		// text use, so what is deleted and what is published cannot differ.
		$days = Cron::retention_days( 'dpma_event_log_retention_days' );

		// 0 or negative means "keep indefinitely", matching
		// Cron::purge_option_window_tables(), which guards every retention value the same
		// way. Unclamped, this method did the opposite of that convention
		// silently: a filter returning 0 set the cutoff to now and a negative
		// value set it in the FUTURE, so the DELETE below removed the entire
		// governance audit log — the one table whose whole purpose is to still
		// be there afterwards.
		if ( $days <= 0 ) {
			return;
		}

		$table = $wpdb->prefix . self::TABLE_SUFFIX;

		// (The `$cutoff = current_time( 'mysql', true ); // Start from now.`
		// that stood here was overwritten on the next line — a dead statement
		// whose comment implied an intent the code did not have.)
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );

		$subjects = $wpdb->prefix . self::SUBJECTS_TABLE_SUFFIX;
		$indexed  = dpma_owned_table_exists( $subjects );
		$retained = self::retained_events();

		// F-S38-04: an entry's subject rows go with it, so the index never keeps
		// a user ID the log no longer holds. The expired entries are taken by id
		// a batch at a time (oldest first): the subject rows, then the entries.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Event log retention purge on plugin-owned custom tables; $table and $subjects are bound via %i and every value via %s / %d.
		do {
			$ids = array_map(
				'intval',
				(array) $wpdb->get_col(
					$wpdb->prepare(
						'SELECT id FROM %i WHERE created_at < %s AND event NOT IN (' . implode( ', ', array_fill( 0, count( $retained ), '%s' ) ) . ') ORDER BY id ASC LIMIT %d',
						array_merge( array( $table, $cutoff ), $retained, array( self::PRUNE_BATCH ) )
					)
				)
			);
			$found = count( $ids );
			if ( 0 === $found ) {
				break;
			}

			// PV-F-S34-02: the child rows first. A subject row that cannot be removed
			// stops the run with both kept (tomorrow retries), so a user ID never
			// outlives the entry that justified it.
			if ( $indexed ) {
				$subject_rows = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE event_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $subjects ), $ids ) ) );
				if ( false === $subject_rows ) {
					break;
				}
			}

			$deleted = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ')', array_merge( array( $table ), $ids ) ) );
			if ( ! $deleted ) {
				if ( $indexed && false === $deleted ) {
					// The entries are still there but their subject rows are not: the index
					// is incomplete from the oldest of them, so it stops being trusted until
					// the backfill has rebuilt it.
					self::invalidate_subject_index( min( $ids ) );
				}
				// A delete that failed would select the same batch again: stop until tomorrow's run.
				$found = 0;
			}
		} while ( self::PRUNE_BATCH === $found );

		// PV-F-S34-02: subject rows whose entry is gone (a delete that failed on an
		// earlier run) are swept, a batch at a time. An entry is written before its
		// subject rows, so a live entry never looks orphaned.
		if ( $indexed ) {
			do {
				$orphans = array_map(
					'intval',
					(array) $wpdb->get_col(
						$wpdb->prepare(
							'SELECT DISTINCT s.event_id FROM %i s LEFT JOIN %i l ON l.id = s.event_id WHERE l.id IS NULL LIMIT %d',
							$subjects,
							$table,
							self::PRUNE_BATCH
						)
					)
				);
				$found   = count( $orphans );
				if ( 0 === $found ) {
					break;
				}

				$swept = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE event_id IN (' . implode( ', ', array_fill( 0, count( $orphans ), '%d' ) ) . ')', array_merge( array( $subjects ), $orphans ) ) );
				if ( ! $swept ) {
					// Would select the same batch again: stop until tomorrow's run.
					break;
				}
			} while ( self::PRUNE_BATCH === $found );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}
}
