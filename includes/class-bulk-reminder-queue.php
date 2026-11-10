<?php
/**
 * Bulk acknowledgement-reminder queue and its cron callbacks.
 *
 * OOS-PHP-01 — the queue, the drain and the scheduled-send callback lived on
 * Admin\Acknowledgements_Admin, which is loaded and instantiated only when
 * is_admin() is true. The WP-Cron request that fires `dpma_drain_bulk_reminders`
 * and `dpma_send_scheduled_bulk_reminder` (wp-cron.php, a front-end spawn, or
 * WP-CLI) is not an admin request, so both events fired with no callback and
 * every queued, scheduled and campaign reminder was dropped without a trace.
 *
 * This class holds everything those events need and nothing that renders a
 * screen. Cron::__construct() registers its callbacks in every context, by
 * class name, so the file is loaded (through the autoloader) only when an event
 * actually fires. The admin screen keeps its AJAX handlers and calls in here.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-atomic.php';

/**
 * Bulk-reminder queue service. Stateless: every method is static.
 */
final class Bulk_Reminder_Queue {

	/**
	 * How far ahead a reminder batch may be scheduled, in days.
	 *
	 * PV-F-S10-01 — a scheduled batch holds user IDs until it is sent, so the
	 * wait is bounded; nothing a reminder is for stays relevant for longer.
	 */
	public const SCHEDULE_HORIZON_DAYS = 365;

	/**
	 * Queue kinds that carry their own work items (F-S30-01 / F-S32-03).
	 *
	 * A queued job is either the original `{ document_id | campaign_id, user_ids }`
	 * (no `kind`) or `{ kind, items }`: the scheduled expiry, overdue, document
	 * review and annual compliance reminders the daily sweeps resolved, and the acknowledgement
	 * confirmation emails. They share this queue so there is ONE background mail
	 * path: one lock, one per-tick budget ({@see batch_size()}), one hourly
	 * self-heal and one personal-data eraser.
	 *
	 * Every item names its recipient as `user_id` and carries a `key` that
	 * identifies it (the ledger key for a reminder) so a repeat enqueue is a no-op.
	 *
	 * F-S25-01 — the version approval request is the exception: its item is
	 * `{ key, document_id }` and names no person. Its recipients (the owner, or
	 * the approver roles, or the administrator) are resolved when it is sent, and
	 * it carries no token: the link is a bearer credential stored only as its
	 * hash (P-4), so it is minted in the run that mails it
	 * ({@see Meta_Fields::deliver_approval_request()}).
	 *
	 * F-S21-01 — the document review notice is the second exception: its item is
	 * `{ key, document_id, days_until, next_review }` and names no person. The
	 * owner is resolved when it is sent, from the document's current owner
	 * assignment, so a queued notice never holds a user ID (the ledger it is
	 * recorded in, `dpma_review_reminder_queue`, is keyed by document and date).
	 *
	 * S23-02 — a suggestion's decision notice is `{ key, user_id, suggestion_id,
	 * decision }`: its text is read from the row when it is sent
	 * ({@see Email::deliver_suggestion_decision()}), so the item holds no reviewer ID
	 * and no review note.
	 */
	public const KIND_EXPIRY              = 'expiry';
	public const KIND_OVERDUE             = 'overdue';
	public const KIND_OVERDUE_INVALIDATED = 'overdue_invalidated';
	public const KIND_COMPLIANCE          = 'compliance';
	public const KIND_ACK_CONFIRMATION    = 'ack_confirmation';
	public const KIND_APPROVAL_REQUEST    = 'approval_request';
	public const KIND_REVIEW              = 'review';
	public const KIND_SUGGESTION_DECISION = 'suggestion_decision';

	/**
	 * Every kind that carries items.
	 *
	 * @var string[]
	 */
	private const ITEM_KINDS = array(
		self::KIND_EXPIRY,
		self::KIND_OVERDUE,
		self::KIND_OVERDUE_INVALIDATED,
		self::KIND_COMPLIANCE,
		self::KIND_ACK_CONFIRMATION,
		self::KIND_APPROVAL_REQUEST,
		self::KIND_REVIEW,
		self::KIND_SUGGESTION_DECISION,
	);

	/**
	 * The kinds whose items name a document, not a person (`document_id`, no `user_id`).
	 *
	 * @var string[]
	 */
	private const DOCUMENT_ITEM_KINDS = array( self::KIND_APPROVAL_REQUEST, self::KIND_REVIEW );

	/**
	 * RA-F-S1-04 — kinds every take serves before anything else, in their own order.
	 *
	 * A confirmation states that an acknowledgement was just recorded; the D-1
	 * contract is that it arrives about a minute later. Taken in queue order it
	 * waited behind any sweep backlog (hours at one batch per tick with SMTP).
	 * An approval request (F-S25-01) is the same: a held change waits on it, and
	 * it went out at once before it was queued. So did a suggestion's decision
	 * notice (S23-02).
	 *
	 * @var string[]
	 */
	private const PRIORITY_KINDS = array( self::KIND_ACK_CONFIRMATION, self::KIND_APPROVAL_REQUEST, self::KIND_SUGGESTION_DECISION );

	/**
	 * Kinds whose key cannot already be queued, so an enqueue reads only the tail row.
	 *
	 * Each is queued from a request someone is waiting on. F-S29-05 — a confirmation
	 * is queued once per STORED acknowledgement row
	 * ({@see Email::send_acknowledgement_confirmation()} runs from
	 * `dpma_acknowledgement_recorded`, which fires once per row written, under the
	 * per-(document, user) mutex), and its key carries the acknowledgement's second.
	 * S23-02 — a decision notice is queued by the one guarded UPDATE that moved its
	 * suggestion out of pending, and its key carries the suggestion and the decision.
	 *
	 * @var string[]
	 */
	private const UNIQUE_KEY_KINDS = array( self::KIND_ACK_CONFIRMATION, self::KIND_SUGGESTION_DECISION );

	/**
	 * The event that drains the queue.
	 */
	private const DRAIN_HOOK = 'dpma_drain_bulk_reminders';

	/**
	 * Set while a request-end advance runs the drain: that tick takes one batch only.
	 *
	 * @var bool
	 */
	private static bool $one_batch = false;

	/**
	 * RA-F-REQBATCH — set while a request-end advance runs: the most queue items
	 * that tick sends, because the visitor's request is still open while it mails.
	 *
	 * @var int|null
	 */
	private static ?int $visitor_cap = null;

	/**
	 * F3-10 — the index of pending queue rows, drained by cron.
	 *
	 * RA-F-S1-03 — the queue used to be this one option holding every job, so each
	 * enqueue and each take read and rewrote the whole backlog under the lock: a
	 * confirmation enqueue paid O(queue bytes) in the member's request, a drain's
	 * total I/O was O(n²), and a 20,000-user sweep could outgrow max_allowed_packet,
	 * when update_option() fails silently. It now holds only
	 * `{ v: 2, next: <next row id>, segs: [ { kind, from, to }, … ] }`: the queue, in
	 * order, as runs of consecutive row ids of one kind ('' for a recipient job).
	 * Each job, or fixed-size chunk of one, is its own row ({@see ROW_PREFIX}). A
	 * take touches the index and one or two small rows, whatever the backlog, and
	 * so does an enqueue of a {@see UNIQUE_KEY_KINDS} kind (the ones someone waits
	 * on). An enqueue of a sweep kind or an approval request also reads every
	 * queued row of its own kind to drop an item already queued (cron and editor
	 * context, where backlogs are small).
	 *
	 * `autoload=false`, like every row: read only by the queue's own paths.
	 */
	private const QUEUE_OPTION = Privacy_Registry::OPTION_BULK_REMINDER_QUEUE;

	/**
	 * Name prefix of the queue rows: `dpma_bulk_reminder_queue_{row id}`.
	 *
	 * A row holds one job in the original shapes, `{ document_id | campaign_id,
	 * user_ids }` or `{ kind, items }`. Declared with the index in the privacy
	 * registry, so the eraser, the purge and uninstall cover every row.
	 */
	private const ROW_PREFIX = Privacy_Registry::OPTION_BULK_REMINDER_QUEUE_ROW_PREFIX;

	/**
	 * S38-04 — name prefix of the parked rows: `dpma_bulk_reminder_spill_{uuid}`.
	 *
	 * A member's confirmation waits only {@see Atomic::COUNTER_WAIT_MS} for the queue
	 * lock. If it is still held (its holder died, or a long section is running) the
	 * confirmation is written here, in the row shape `{ kind, items }`, and
	 * {@see adopt_spilled()} moves it onto the queue under the lock at the next drain.
	 *
	 * F-S32-02 — so is any item whose full wait ended with the lock still held, and an
	 * erasure that could not get it ({@see SPILL_ERASURE}). A sweep's items go here too:
	 * every sweep runs daily and matches an item on one day only (a one-day expiry band,
	 * a multiple of the overdue interval, a compliance reminder day, a review lead day),
	 * so the next run would not offer it again. A row holds up to {@see ITEMS_PER_ROW}
	 * items, so a large sweep is a few writes, in the cron run that could not get the lock.
	 *
	 * The name is unique and no request but the writer knows it, so this write needs no
	 * lock and cannot lose anyone else's: the F-S18-01 lost update is a read-modify-write
	 * of the index, and a parked row touches neither the index nor a queue row. After that
	 * one write a row only changes under the lock. It holds a user ID, so it is declared
	 * with the queue in the privacy registry, and {@see erase_user_from_queue()} reaches it.
	 */
	private const SPILL_PREFIX = Privacy_Registry::OPTION_BULK_REMINDER_SPILL_PREFIX;

	/**
	 * F-S32-02 — `kind` of a parked row that asks for an erasure, not a send.
	 *
	 * Its one item is `{ user_id }`, so {@see erase_from_spilled()} finds it like any
	 * row naming the person, and applying the erasure deletes it. The ID is kept only
	 * until then. Not an item kind: it never reaches the queue.
	 */
	private const SPILL_ERASURE = 'erasure';

	/**
	 * {@see erasure_hold()}: the erasure is parked, and the next drain applies it.
	 */
	public const ERASURE_PARKED = 'parked';

	/**
	 * {@see erasure_hold()}: the erasure could not be parked either, so nothing will
	 * apply it and the request must be run again.
	 */
	public const ERASURE_PARK_FAILED = 'park_failed';

	/**
	 * Index format version; a stored value without it is not an index and reads as empty.
	 */
	private const INDEX_VERSION = 2;

	/**
	 * Most work items one row holds. A take of one batch rewrites at most this many.
	 */
	private const ITEMS_PER_ROW = 100;

	/**
	 * Queue rows read with one database query: the size of one batch of {@see read_rows()}.
	 */
	private const ROW_READ_BATCH = 100;

	/**
	 * Most recipient IDs one row of a recipient job holds.
	 */
	private const IDS_PER_ROW = 1000;

	/**
	 * Largest serialized row written, in bytes. A chunk above it is split before it
	 * is written, so no value nears MySQL's max_allowed_packet (4 MB on 5.7 defaults).
	 */
	private const MAX_ROW_BYTES = 262144;

	/**
	 * PV-F-S10-01 — batches scheduled for a later time, keyed by schedule id:
	 * `{ id => { document_id, user_ids, send_at } }`.
	 *
	 * The recipient list used to travel as the cron event's arguments, which put
	 * user IDs in core's autoloaded `cron` option where the privacy registry
	 * cannot declare, export or purge them. The event now carries only the id.
	 * `autoload=false`, written under the queue lock like the queue itself.
	 */
	private const SCHEDULED_OPTION = Privacy_Registry::OPTION_SCHEDULED_REMINDERS;

	/**
	 * The event that releases a scheduled batch to the queue (args: the schedule id).
	 *
	 * Declared in {@see Privacy_Registry}, the one class uninstall.php and
	 * Cron::SINGLE_EVENT_HOOKS can read without loading this one.
	 */
	public const SCHEDULED_HOOK = Privacy_Registry::EVENT_SCHEDULED_BULK_REMINDER;

	/**
	 * Seconds the queue lock is held before it counts as abandoned (its holder died).
	 *
	 * The default {@see Atomic::LOCK_TTL}, named here because the wait below depends
	 * on it. A holder alive past it loses the lock to the next taker; its own release
	 * is then a no-op (a release deletes by token).
	 */
	private const LOCK_TTL = Atomic::LOCK_TTL;

	/**
	 * F01-09 / F-S18-01 — seconds a queue operation waits for the queue lock: one
	 * second more than {@see LOCK_TTL}.
	 *
	 * A wait shorter than the TTL gave up on a holder that had not yet expired, and
	 * every caller then went on unlocked: two takes mailed the same head row and two
	 * appends read the same `next` and overwrote each other's rows. The critical
	 * sections are not short either (an enqueue of one kind reads every row of that
	 * kind, the eraser every row). Waiting past the TTL means a caller gets the lock
	 * from a holder that finishes, or takes it over from one that died.
	 *
	 * F-S32-02 — that is not a promise: a run of live holders can outlast any wait, and
	 * then the lock is still held. No caller writes then. A take sends nothing and the
	 * drain re-arms; {@see enqueue()} and {@see schedule()} answer false; an item is
	 * parked ({@see enqueue_items()}); a scheduled batch stays
	 * for the heal ({@see release_scheduled()}); an erasure is parked ({@see park_erasure()}).
	 * Only an appender or an eraser goes on without the lock, and only when the database
	 * refused the mutex row ({@see acquire_lock()}).
	 *
	 * S38-04 — a member's confirmation does not wait this long: see {@see SPILL_PREFIX}.
	 */
	private const LOCK_WAIT = self::LOCK_TTL + 1;

	/**
	 * Milliseconds a queue operation waits for the queue lock: always {@see LOCK_WAIT}.
	 *
	 * A property only so a test can stand a lock that stays held without sitting
	 * through the real wait once per call site; nothing here writes it.
	 *
	 * @var int
	 */
	private static int $lock_wait_ms = self::LOCK_WAIT * 1000;

	/**
	 * What held back this request's erasure of each person ({@see erasure_hold()}).
	 *
	 * @var array<int,string>
	 */
	private static array $erasure_holds = array();

	/**
	 * {@see Atomic} mutex name of the queue lock: every write to the queue, its
	 * index, its rows and the scheduled store happens while holding it.
	 */
	private const QUEUE_LOCK = 'brq_queue';

	/**
	 * {@see Atomic} mutex name of the drain lease, which keeps request-end advances
	 * (see Cron::maybe_advance_mail_queue()) single-flight: while the drain event is
	 * overdue every request would otherwise start a drain of its own. Batches are
	 * taken atomically under the queue lock, so a cron-fired drain running beside
	 * one is safe, merely not serialised.
	 */
	private const DRAIN_LEASE_LOCK = 'brq_drain';

	/**
	 * Seconds after which a drain lease counts as abandoned. A request-end advance
	 * sends one small batch, far inside this; a holder that died (a fatal mid-send)
	 * stops blocking later advances once it has passed.
	 */
	private const DRAIN_LEASE_TTL = 120;

	/**
	 * Recipients one cron run mails, shared by every job.
	 *
	 * The same `dpma_bulk_reminder_inline_max` threshold the inline send and the
	 * campaign blast use, so "how many sends fit in one request" has one answer.
	 *
	 * @return int At least 1.
	 */
	public static function batch_size(): int {
		return max( 1, (int) apply_filters( 'dpma_bulk_reminder_inline_max', 25 ) );
	}

	/**
	 * Queue a bulk-reminder job for the cron drain.
	 *
	 * The one place that writes the queue index and rows and schedules the drain. A job
	 * is `{ document_id, user_ids }` for a document reminder, or
	 * `{ campaign_id, user_ids }` for a campaign blast.
	 *
	 * F-S20-01 — the result says whether the job was stored. A failed index write
	 * (a database error, a value over max_allowed_packet) stores nothing; a caller
	 * that already spent a daily allowance on the job gives it back and tells the
	 * user, instead of reporting reminders that were never queued.
	 *
	 * F-S32-02 — a queue lock that stayed held is answered the same way: an unlocked
	 * append could overwrite someone else's rows.
	 *
	 * @param array<string,mixed> $job Job to append.
	 * @return bool True when the job is on the queue; false when the write failed or the
	 *              lock stayed held (no drain is scheduled for a job that was not stored).
	 */
	public static function enqueue( array $job ): bool {
		// F01-09 — appending changes the shared index (a read-modify-write): two
		// concurrent enqueues, or one landing between the drain's read and its write
		// back, overwrote each other and dropped a batch whose daily-cap allowance was
		// already spent. The queue lock serialises the three.
		$lock = self::acquire_lock();
		if ( null === $lock ) {
			return false;
		}

		try {
			$stored = null !== self::append_job( self::load_index(), $job );
		} finally {
			self::release_lock( $lock );
		}

		if ( $stored ) {
			self::ensure_drain_scheduled();
		}

		return $stored;
	}

	/**
	 * Queue resolved work items of one kind for the drain.
	 *
	 * The daily sweeps decide who is owed what and hand the answer here; the drain
	 * sends. Under the queue lock, an item whose `key` is already queued for the
	 * kind is dropped (a catch-up double fire must not queue the same reminder
	 * twice), and new items join the job at the tail of the queue when it is of
	 * the same kind, so a spike of single items stays one job. The dedupe reads
	 * every queued row of the kind, except for a {@see UNIQUE_KEY_KINDS} kind, whose
	 * key cannot be queued already, so only the tail row is read.
	 *
	 * S38-04 — a confirmation is queued inside a member's acknowledge request, so it
	 * waits {@see Atomic::COUNTER_WAIT_MS} for the lock, not {@see LOCK_WAIT}, and is
	 * parked for the next drain when the lock stays out of reach ({@see spill_items()}).
	 * It never goes on to write the queue without the lock.
	 *
	 * F-S32-02 — no other kind writes it past a lock that stayed held either: its items
	 * are parked too. Only a database that refused the mutex row lets the other kinds go
	 * on ({@see acquire_lock()}).
	 *
	 * @param string                         $kind  One of the KIND_* constants.
	 * @param array<int,array<string,mixed>> $items Items: each needs `key`, and `user_id`
	 *                                              (`document_id` for an approval request or a
	 *                                              document review notice).
	 * @return int Items actually queued or parked.
	 */
	public static function enqueue_items( string $kind, array $items ): int {
		if ( ! in_array( $kind, self::ITEM_KINDS, true ) ) {
			return 0;
		}

		// An approval request and a review notice name their document, not a person (see KIND_APPROVAL_REQUEST).
		$subject = in_array( $kind, self::DOCUMENT_ITEM_KINDS, true ) ? 'document_id' : 'user_id';

		$valid = array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) && (int) ( $item[ $subject ] ?? 0 ) > 0 && '' !== (string) ( $item['key'] ?? '' ) ) {
				// RA-F-S1-03 — a compliance item is stored as who and when only: the
				// drain re-derives what the person owes ({@see with_outstanding_documents()})
				// and re-checks every pair against current state anyway.
				if ( self::KIND_COMPLIANCE === $kind ) {
					unset( $item['document_ids'] );
				}
				$valid[] = $item;
			}
		}
		if ( empty( $valid ) ) {
			return 0;
		}

		$member = self::KIND_ACK_CONFIRMATION === $kind;
		$lock   = $member ? self::acquire_lock( Atomic::COUNTER_WAIT_MS ) : self::acquire_lock();
		if ( null === $lock || ( $member && false === $lock ) ) {
			return self::spill_items( $kind, $valid );
		}

		$added = 0;
		try {
			$index = self::load_index();
			$added = (int) self::store_items( $index, $kind, $valid, in_array( $kind, self::UNIQUE_KEY_KINDS, true ) );
		} finally {
			self::release_lock( $lock );
		}

		if ( $added > 0 ) {
			self::ensure_drain_scheduled();
		}

		return $added;
	}

	/**
	 * Add items of one kind to the queue, under the queue lock.
	 *
	 * @param array{v:int, next:int, segs:array<int,array{kind:string, from:int, to:int}>} $index      Index loaded under the lock; left as saved.
	 * @param string                                                                       $kind       One of the KIND_* constants.
	 * @param array<int,array<string,mixed>>                                               $items      Valid items.
	 * @param bool                                                                         $unique_key Whether no item's key can be queued already, so only the tail row is read.
	 * @return int|null Items added (those already queued are dropped), or null when the
	 *                  index write failed and nothing was stored.
	 */
	private static function store_items( array &$index, string $kind, array $items, bool $unique_key ): ?int {
		// Only this kind's rows are read: the dedupe never pays for another kind's
		// backlog (a confirmation queued behind a sweep reads only the confirmations).
		$last     = empty( $index['segs'] ) ? null : $index['segs'][ array_key_last( $index['segs'] ) ];
		$tail_id  = null !== $last && $last['kind'] === $kind ? $last['to'] : 0;
		$tail_job = null;
		$queued   = array();

		if ( $unique_key ) {
			// There is no queued twin to find, so the waiting request reads the tail
			// row it will append to and nothing else, not every row of the kind ahead
			// of it. The other kinds run from cron or an editor's request and keep
			// the full scan below.
			$job = $tail_id > 0 ? self::read_row( $tail_id ) : null;
			if ( null !== $job && ( $job['kind'] ?? '' ) === $kind && is_array( $job['items'] ?? null ) ) {
				$tail_job = $job;
			}
		} else {
			// S38-05 — the kind's rows are read in batches, one query per
			// batch, not one per row; each is still read past any cached copy.
			$row_ids = array();
			foreach ( $index['segs'] as $seg ) {
				if ( $seg['kind'] === $kind ) {
					$row_ids = array_merge( $row_ids, range( $seg['from'], $seg['to'] ) );
				}
			}
			foreach ( self::read_rows( $row_ids ) as $row_id => $job ) {
				if ( null === $job || ( $job['kind'] ?? '' ) !== $kind || ! is_array( $job['items'] ?? null ) ) {
					continue;
				}
				foreach ( $job['items'] as $queued_item ) {
					$queued[ (string) ( $queued_item['key'] ?? '' ) ] = true;
				}
				if ( $row_id === $tail_id ) {
					$tail_job = $job;
				}
			}
		}

		$fresh = array();
		foreach ( $items as $item ) {
			$key = (string) $item['key'];
			if ( isset( $queued[ $key ] ) ) {
				continue;
			}
			$queued[ $key ] = true;
			$fresh[]        = $item;
		}

		if ( empty( $fresh ) ) {
			return 0;
		}

		// New items fill the row at the tail of the queue when it is of the same
		// kind (a spike of single items stays one job); what does not fit
		// follows in new rows.
		//
		// OOS-PHP-20 — an append whose index write fails stores nothing
		// (append_rows() answers null), so those items are not queued and are
		// not counted: the sweep offers them again, and the dedupe above makes
		// that safe. When rows must follow the tail row they are appended
		// FIRST: rewriting the tail row first would leave its new items stored
		// and the rest lost on a failed index write, and a tail row split by
		// the size halving could drop items it already held.
		if ( null !== $tail_job ) {
			$chunks   = self::chunk_job(
				array(
					'kind'  => $kind,
					'items' => array_merge( array_values( $tail_job['items'] ), $fresh ),
				)
			);
			$tail_row = (array) array_shift( $chunks );
			$saved    = self::append_rows( $index, $chunks );
			if ( null === $saved ) {
				return null;
			}
			$index = $saved;
			self::write_row( $tail_id, $tail_row );

			return count( $fresh );
		}

		$saved = self::append_job(
			$index,
			array(
				'kind'  => $kind,
				'items' => $fresh,
			)
		);
		if ( null === $saved ) {
			return null;
		}
		$index = $saved;

		return count( $fresh );
	}

	/**
	 * Park items the queue lock could not be had for ({@see SPILL_PREFIX}), in rows of
	 * the queue's own size ({@see chunk_job()}).
	 *
	 * A row that cannot be written is logged and not counted. The queue is not written
	 * instead: a database refusing this insert would refuse that write too, and without
	 * the lock that write could lose someone else's rows.
	 *
	 * @param string                         $kind  Item kind.
	 * @param array<int,array<string,mixed>> $items Valid items.
	 * @return int Items parked.
	 */
	private static function spill_items( string $kind, array $items ): int {
		$rows = self::chunk_job(
			array(
				'kind'  => $kind,
				'items' => $items,
			)
		);

		$parked = 0;
		foreach ( $rows as $row ) {
			if ( add_option( self::SPILL_PREFIX . wp_generate_uuid4(), $row, '', false ) ) {
				$parked += count( $row['items'] );
			}
		}

		if ( $parked < count( $items ) ) {
			Event_Log::warning( 'bulk_queue_spill_write_failed', array( 'items' => count( $items ) - $parked ) );
		}
		if ( $parked > 0 ) {
			self::ensure_drain_scheduled();
		}

		return $parked;
	}

	/**
	 * Act on up to {@see ROW_READ_BATCH} parked rows, under the queue lock.
	 *
	 * The usual run finds no parked row and takes no lock. Without the lock the rows
	 * wait for the next run. A parked erasure is applied first, so an item naming the
	 * person is not moved in the same pass. Items then go onto the queue. Their rows
	 * are deleted only once they are stored, so a failed index write keeps them; a run
	 * that dies in between leaves an item in both places, and the next move drops it as
	 * already queued (the key dedupe of {@see store_items()}), before any take can have
	 * sent it.
	 *
	 * @return void
	 */
	private static function adopt_spilled(): void {
		$names = self::stored_row_names( self::SPILL_PREFIX );
		if ( array() === $names ) {
			return;
		}

		$lock = self::acquire_lock();
		if ( ! is_string( $lock ) ) {
			return;
		}

		$emptied = array();
		try {
			$names   = array_slice( $names, 0, self::ROW_READ_BATCH );
			$rows    = self::read_fresh_options( $names );
			$erasing = self::parked_erasures( $rows );
			foreach ( $erasing as $user_id ) {
				self::erase_queued( $user_id );
				self::erase_scheduled( $user_id, $emptied );
			}
			if ( array() !== $erasing ) {
				$rows = self::read_fresh_options( $names );
			}

			$parked = array();
			foreach ( $rows as $name => $job ) {
				$kind = is_array( $job ) ? (string) ( $job['kind'] ?? '' ) : '';
				if ( in_array( $kind, self::ITEM_KINDS, true ) && is_array( $job['items'] ?? null ) ) {
					$parked[ $kind ]['items']   = array_merge( $parked[ $kind ]['items'] ?? array(), array_values( $job['items'] ) );
					$parked[ $kind ]['names'][] = $name;
				} else {
					delete_option( $name );
				}
			}

			$index = self::load_index();
			foreach ( $parked as $kind => $run ) {
				if ( null !== self::store_items( $index, $kind, $run['items'], false ) ) {
					foreach ( $run['names'] as $name ) {
						delete_option( $name );
					}
				}
			}
		} finally {
			self::release_lock( $lock );
		}

		self::clear_scheduled_events( $emptied );
	}

	/**
	 * The people parked rows ask to erase.
	 *
	 * @param array<string,mixed> $rows Parked rows, by name.
	 * @return int[] User IDs, each once.
	 */
	private static function parked_erasures( array $rows ): array {
		$user_ids = array();
		foreach ( $rows as $job ) {
			if ( is_array( $job ) && self::SPILL_ERASURE === ( $job['kind'] ?? '' ) ) {
				$user_ids[] = (int) ( $job['items'][0]['user_id'] ?? 0 );
			}
		}

		return array_values( array_unique( array_filter( $user_ids ) ) );
	}

	/**
	 * Make sure a drain event is pending, one minute out.
	 */
	public static function ensure_drain_scheduled(): void {
		if ( ! wp_next_scheduled( self::DRAIN_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::DRAIN_HOOK );
		}
	}

	/**
	 * Advance the drain from a normal request whose cron event is overdue.
	 *
	 * WP-Cron fires only when something loads a page (or never, with
	 * DISABLE_WP_CRON and no system job), so a queue could otherwise sit. Cron's
	 * request-end hook calls this when the drain event is well past due; advances
	 * are single-flight among themselves (a batch is taken atomically, so one beside
	 * a cron-fired drain is safe). Once the queue is empty the stale event is cleared, so later requests do not
	 * see it as overdue.
	 */
	public static function advance_overdue_drain(): void {
		// Single-flight among request-end advances: without it every request that
		// arrives while the event is overdue would drain at once.
		$lease = self::claim_drain_lease();
		if ( null === $lease ) {
			return;
		}

		try {
			// Inside a visitor's request: one small batch, however much time the tick
			// budget allows. The response is never closed early (that would end it for
			// every later shutdown callback on the site), so the small cap is what
			// bounds the visitor's wait.
			self::$one_batch   = true;
			self::$visitor_cap = self::visitor_batch_size();
			self::drain_bulk_reminder_queue();

			if ( ! self::has_queued_work() ) {
				wp_clear_scheduled_hook( self::DRAIN_HOOK );
			}
		} finally {
			self::$one_batch   = false;
			self::$visitor_cap = null;
			self::release_drain_lease( $lease );
		}
	}

	/**
	 * Most queue items a request-end advance sends while the visitor still waits.
	 *
	 * The cap counts queue items, not messages: an approval request is one item
	 * that mails every approver of its document, so a visitor's tick takes one of
	 * those alone (see take_bulk_reminder_batch()), whatever this returns.
	 *
	 * @return int At least 1, never more than {@see batch_size()}.
	 */
	private static function visitor_batch_size(): int {
		/**
		 * Filter how many queued items a visitor's request sends at its end while
		 * the mail-queue drain event is overdue (WP-Cron is not firing). Every
		 * request-end advance uses it: the visitor's request stays open while it
		 * waits for each hand-off to the mail transport. The cap counts queue items,
		 * not messages: an approval request (one item, mailed to all its approvers)
		 * is taken alone in a visitor tick. A cron tick sends the full batch.
		 *
		 * @since 1.0.0
		 *
		 * @param int $count Default 5.
		 */
		$count = (int) apply_filters( 'dpma_mail_queue_visitor_batch', 5 );

		return max( 1, min( $count, self::batch_size() ) );
	}

	/**
	 * Re-arm whatever event the stored work is waiting on.
	 *
	 * PV-F-S10-02 — the queue's retention ("kept only until the queued emails are
	 * sent") and the scheduled store's ("kept until the scheduled send time") each
	 * hang on a single event. A lost event (a cron-cleanup plugin, deactivation,
	 * a failed run) used to strand the user IDs indefinitely. Called from Cron's
	 * hourly self-heal: a non-empty queue gets a drain; a scheduled batch whose
	 * event is gone gets it back for its time, or, once that time has passed, is
	 * released to the queue. The drain re-checks every recipient against current
	 * state, so a batch released late never reminds someone who no longer owes it.
	 * The heal also deletes queue rows the index does not name (F-S20-04): the drain
	 * can never send them, so their retention is theirs to end, not an erasure's.
	 */
	public static function self_heal(): void {
		if ( self::has_queued_work() ) {
			self::ensure_drain_scheduled();
		}

		// F-S20-04 — retention of an unsendable row does not wait for an erasure request.
		// The one read is all it costs when nothing is stored; the lock is taken only
		// when a row exists, and a sweep without it is skipped (an append in flight could
		// not be told from an orphan).
		if ( array() !== self::stored_row_names() ) {
			$lock = self::acquire_lock();
			if ( is_string( $lock ) ) {
				try {
					self::delete_orphan_rows( self::load_index() );
				} finally {
					self::release_lock( $lock );
				}
			}
		}

		foreach ( self::read_scheduled() as $schedule_id => $entry ) {
			$schedule_id = (string) $schedule_id;
			if ( wp_next_scheduled( self::SCHEDULED_HOOK, array( $schedule_id ) ) ) {
				continue;
			}

			$send_at = is_array( $entry ) && isset( $entry['send_at'] ) ? (int) $entry['send_at'] : 0;
			if ( $send_at > time() ) {
				wp_schedule_single_event( $send_at, self::SCHEDULED_HOOK, array( $schedule_id ) );
				continue;
			}

			self::release_scheduled( $schedule_id );
		}
	}

	/**
	 * The latest time a batch may be scheduled for, from now.
	 *
	 * @return int Unix timestamp.
	 */
	public static function latest_schedule_time(): int {
		return time() + self::SCHEDULE_HORIZON_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Store a reminder batch for a later time and arm the event that releases it.
	 *
	 * The batch is written to the registered scheduled-reminders option and the
	 * `dpma_send_scheduled_bulk_reminder` event carries only its id. When the
	 * event fires the batch moves to the queue and the drain sends it.
	 *
	 * @param int   $document_id Document ID.
	 * @param int[] $user_ids    Recipients.
	 * @param int   $send_at     Unix time to send; in the future and within the horizon.
	 * @return bool False when nothing was scheduled (bad input, outside the horizon, the
	 *              queue lock stayed held, or the event could not be created); nothing is
	 *              left stored then. True when the batch is stored and will go: that
	 *              includes a batch whose event failed and whose entry the lock kept
	 *              from being taken back, because the hourly self-heal arms it.
	 */
	public static function schedule( int $document_id, array $user_ids, int $send_at ): bool {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );

		if ( $document_id <= 0 || empty( $user_ids ) || $send_at <= time() || $send_at > self::latest_schedule_time() ) {
			return false;
		}

		$schedule_id = wp_generate_uuid4();

		// Stored before the event exists: a request that dies in between leaves an
		// entry with no event, which Cron's hourly self-heal re-arms, never an
		// event with no entry.
		$lock = self::acquire_lock();
		if ( null === $lock ) {
			return false;
		}

		try {
			$scheduled                 = self::read_scheduled();
			$scheduled[ $schedule_id ] = array(
				'document_id' => $document_id,
				'user_ids'    => $user_ids,
				'send_at'     => $send_at,
			);
			self::write_scheduled( $scheduled );
		} finally {
			self::release_lock( $lock );
		}

		if ( false === wp_schedule_single_event( $send_at, self::SCHEDULED_HOOK, array( $schedule_id ) ) ) {
			return ! self::forget_scheduled( $schedule_id );
		}

		return true;
	}

	/**
	 * Take back a stored batch whose event does not stand.
	 *
	 * @param string $schedule_id Schedule id.
	 * @return bool False when the lock stayed held, so the batch is still stored.
	 */
	private static function forget_scheduled( string $schedule_id ): bool {
		$lock = self::acquire_lock();
		if ( null === $lock ) {
			return false;
		}

		try {
			$scheduled = self::read_scheduled();
			unset( $scheduled[ $schedule_id ] );
			self::write_scheduled( $scheduled );
		} finally {
			self::release_lock( $lock );
		}

		return true;
	}

	/**
	 * Hand one queued mail to its sender, so one recipient's failure stays theirs.
	 *
	 * Obs B-O1 (2026-11-09 advanced-smoke) — a batch's ledger keys are recorded
	 * BEFORE its mail goes out, so a send that throws is never retried (at most
	 * once, D0047). Left uncaught, that throw also ended the loop and silently lost
	 * every later recipient of the batch, while the ledger read "sent" for all of
	 * them. Each send now runs on its own: a throw is logged as
	 * `queued_mail_send_failed` (who and what, by id; the exception's class, not its
	 * message, which can carry an address) and the batch carries on. The ledger
	 * still records an attempt, not a delivery. A send that returns false is not
	 * logged here: the senders return false for a deliberate skip too (a reminder
	 * opt-out, a recipient with no address), so false alone does not mean a mail
	 * was lost. A mail that wp_mail() refuses fires `wp_mail_failed`, which an SMTP
	 * or mail-log plugin records.
	 *
	 * @param callable $send      The send. Its return value is the outcome: false means not sent.
	 * @param string   $kind      Queue kind or send path, for the log.
	 * @param int      $user_id   Recipient user ID (0 when the send has several).
	 * @param int      $object_id Document, campaign or suggestion ID.
	 * @return bool False when the send threw or reported false.
	 */
	public static function send_isolated( callable $send, string $kind, int $user_id, int $object_id ): bool {
		try {
			return false !== $send();
		} catch ( \Throwable $e ) {
			Event_Log::warning(
				'queued_mail_send_failed',
				array(
					'kind'            => $kind,
					'subject_user_id' => $user_id,
					'object_id'       => $object_id,
					'error'           => get_class( $e ),
				)
			);
			return false;
		}
	}

	/**
	 * F3-10 — send queued bulk-reminder batches in cron context.
	 *
	 * Mirrors {@see \Dpma\Email::drain_invalidation_queue()} (DECISIONS
	 * 2026-07-17): bounded and loss-free. A run mails recipients up to one
	 * {@see batch_size()} budget (shared by every recipient job) and item batches
	 * while the tick has time; a visitor's request-end advance mails one small
	 * batch. A batch comes off the queue one job at a time under the queue lock,
	 * and the unsent tail of that job — and every job behind it — is written back
	 * BEFORE any mail goes out. The queue is never cleared up front, so a fatal
	 * part-way through loses at most the batch in hand, and a job enqueued
	 * meanwhile is simply kept. While work remains the run schedules the next
	 * drain a minute out.
	 *
	 * Sending is delegated to {@see send_document_batch()} so there is
	 * exactly ONE bulk send path, and it is the one that re-resolves recipients
	 * against current state (F3-09). Queued recipients are the case that most
	 * needs it: the delay between enqueue and drain is precisely when a user can
	 * acknowledge, opt out, or leave the audience.
	 *
	 * A campaign blast (BL-F3-10) is queued the same way and shares the same
	 * per-run budget, so no single cron run mails the whole audience.
	 */
	public static function drain_bulk_reminder_queue(): void {
		// Inside a visitor's request (the request-end advance) exactly one batch goes.
		$deadline = microtime( true ) + ( self::$one_batch ? 0.0 : self::tick_seconds() );

		// PF-F26-1 — the recipient budget of one cron tick, shared by every recipient job;
		// a request-end advance gets the small visitor batch instead.
		$budget     = self::$visitor_cap ?? self::batch_size();
		$item_limit = self::$visitor_cap ?? self::batch_size();

		do {
			// S38-04 — items parked since the last batch join the queue first.
			self::adopt_spilled();

			// Item jobs (scheduled reminders, confirmations) take their own batches while
			// the tick has time; recipient jobs keep to the shared budget above.
			$taken = self::take_bulk_reminder_batch( $budget, $budget <= 0, $item_limit );
			$count = '' !== $taken['kind'] ? count( $taken['items'] ) : count( $taken['user_ids'] );
			$held  = false;

			if ( $count > 0 ) {
				if ( '' !== $taken['kind'] ) {
					$held = ! self::send_item_batch( $taken['kind'], $taken['items'] );
				} else {
					$budget -= $count;

					if ( $taken['campaign_id'] > 0 ) {
						self::execute_campaign_blast( $taken['campaign_id'], $taken['user_ids'] );
					} else {
						self::send_document_batch( $taken['user_ids'], $taken['document_id'] );
					}
				}
			}

			// An item batch is followed by another only while the tick has time; a
			// recipient batch by another while the shared recipient budget lasts (or time).
			// A visitor's request (the request-end advance) sends the one batch above and
			// stops: the cap bounds one batch, not each batch of a loop (S38-06).
			// A batch whose ledger mutex was held went back on the queue: taking it again
			// in this run would only wait on the same mutex, so the next tick has it.
			$again = ! $held && ! self::$one_batch && $taken['more'] && $count > 0 && ( microtime( true ) < $deadline || ( '' === $taken['kind'] && $budget > 0 ) );
		} while ( $again );

		// Whatever did not fit this tick is drained by the next one.
		if ( self::has_queued_work() ) {
			self::ensure_drain_scheduled();
		}
	}

	/**
	 * Seconds a mail drain may run from now: the one budget of this queue's tick and of
	 * the re-acknowledgement drain ({@see Email::drain_invalidation_queue()}).
	 *
	 * @return float Seconds, never negative.
	 */
	public static function tick_seconds(): float {
		/**
		 * Filter how many seconds one mail drain tick may run.
		 *
		 * This queue's tick takes batches of queued reminder and confirmation mail
		 * until this time is spent, each batch being one {@see batch_size()} of items
		 * taken off the queue and recorded before it is mailed, then arms the next tick
		 * if work remains. The re-acknowledgement drain (`dpma_drain_ack_invalidations`)
		 * stops mailing at the same limit, saves its place and carries on in its next
		 * run. Neither runs past the request's own time limit, and at least one batch
		 * (one mail, for the re-acknowledgement drain) always goes.
		 *
		 * @since 1.0.0
		 *
		 * @param float $seconds Default 20.
		 */
		$seconds = (float) apply_filters( 'dpma_mail_queue_tick_seconds', 20.0 );

		return self::tick_budget( max( 0.0, $seconds ), (int) ini_get( 'max_execution_time' ), max( 0.0, (float) timer_float() ) );
	}

	/**
	 * Seconds a drain tick may spend taking item batches.
	 *
	 * @param float $configured     The `dpma_mail_queue_tick_seconds` budget.
	 * @param int   $max_execution  PHP max_execution_time (0 = unlimited).
	 * @param float $elapsed        Seconds this request has already run.
	 * @return float The configured budget, cut to what is left of the request's own
	 *               limit less a 5 second margin (never negative).
	 */
	private static function tick_budget( float $configured, int $max_execution, float $elapsed ): float {
		if ( $max_execution <= 0 ) {
			return $configured;
		}

		return min( $configured, max( 0.0, $max_execution - $elapsed - 5.0 ) );
	}

	/**
	 * Cron callback of `dpma_send_scheduled_bulk_reminder`: a scheduled batch is due.
	 *
	 * F-S2-03 — the batch is handed to the queue, and the drain sends it in
	 * bounded runs like every other bulk reminder. This callback used to mail
	 * every stored recipient (up to the 500-per-document daily cap) inside the one
	 * cron request, so with remote SMTP the run outlived max_execution_time and
	 * the rest of the batch was lost with no record of where it stopped.
	 *
	 * @param string $schedule_id Schedule id (PV-F-S10-01).
	 */
	public static function run_scheduled_reminder( $schedule_id ): void {
		if ( is_string( $schedule_id ) && '' !== $schedule_id ) {
			self::release_scheduled( $schedule_id );
		}
	}

	/**
	 * Send one drained batch of work items.
	 *
	 * Reminder kinds go through Cron, which owns the sent-ledger, the owed
	 * predicates and the ledger's key formats: it re-checks every item against
	 * current state and records the batch BEFORE any mail goes out. A confirmation
	 * is sent as recorded: the acknowledgement it confirms is a fact, not a
	 * request that can go stale (the mailer still skips a deleted user or document).
	 * An approval request goes to Meta_Fields, which re-checks that its change is
	 * still pending, mints the one link and mails every recipient in this run: the
	 * link exists in clear nowhere else, so its recipients cannot be split across
	 * runs (their number is bounded by the Audience ceiling the resolver reads).
	 * A suggestion's decision notice goes to Email too, and not through Cron's
	 * acknowledgement-system gate: suggestions are not part of that system.
	 *
	 * A reminder batch whose ledger mutex stayed held was neither recorded nor mailed
	 * and is already off the queue; the sweeps advance a mark, so none derives it again.
	 * It goes back on the queue here for the next tick (the dedupe by key keeps a
	 * sweep that queued it meanwhile from doubling it), and the mail still goes at most
	 * once, because it is sent only after the ledger holds its key.
	 *
	 * @param string                         $kind  Queue kind.
	 * @param array<int,array<string,mixed>> $items At most {@see batch_size()} items.
	 * @return bool False when the batch went back on the queue unsent.
	 */
	private static function send_item_batch( string $kind, array $items ): bool {
		if ( self::KIND_APPROVAL_REQUEST === $kind ) {
			$fields = Meta_Fields::instance();
			foreach ( $items as $item ) {
				$document_id = (int) ( $item['document_id'] ?? 0 );
				self::send_isolated(
					static fn() => $fields->deliver_approval_request( $document_id ),
					$kind,
					0,
					$document_id
				);
			}
			return true;
		}

		if ( self::KIND_ACK_CONFIRMATION === $kind ) {
			$email = Email::instance();
			foreach ( $items as $item ) {
				$document_id = (int) ( $item['document_id'] ?? 0 );
				$user_id     = (int) ( $item['user_id'] ?? 0 );
				self::send_isolated(
					static fn() => $email->deliver_acknowledgement_confirmation(
						$document_id,
						$user_id,
						(string) ( $item['version'] ?? '' ),
						(int) ( $item['acknowledged_at'] ?? 0 )
					),
					$kind,
					$user_id,
					$document_id
				);
			}
			return true;
		}

		if ( self::KIND_SUGGESTION_DECISION === $kind ) {
			$email = Email::instance();
			foreach ( $items as $item ) {
				$suggestion_id = (int) ( $item['suggestion_id'] ?? 0 );
				self::send_isolated(
					static fn() => $email->deliver_suggestion_decision( $suggestion_id, (string) ( $item['decision'] ?? '' ) ),
					$kind,
					0,
					$suggestion_id
				);
			}
			return true;
		}

		$queued = $items;
		if ( self::KIND_COMPLIANCE === $kind ) {
			$items = self::with_outstanding_documents( $items );
		}

		if ( Cron::send_queued_reminders( $kind, $items ) ) {
			return true;
		}

		// The items as they were queued, not as the send widened them. One not added
		// (a sweep queued it again meanwhile, or the index write failed) is logged, as a
		// parked confirmation is.
		$kept = self::enqueue_items( $kind, $queued );
		if ( $kept < count( $queued ) ) {
			Event_Log::warning( 'bulk_queue_held_batch_not_kept', array( 'items' => count( $queued ) - $kept ) );
		}

		return false;
	}

	/**
	 * Give each compliance item the documents its person owes now.
	 *
	 * RA-F-S1-03 — compliance items are queued as who and when only, so a sweep
	 * of thousands of people does not store each one's document list. The list is
	 * re-derived here from the one definition of "outstanding", limited to the
	 * batch's people ({@see Acknowledgements::get_outstanding_doc_ids_for_users()}):
	 * one read per batch, outside the queue lock. The steps after audience
	 * resolution follow the batch and not the library's audience (F-S29-01), but
	 * the audiences are resolved whole, once per request: the first batch of a
	 * request pays one user query per distinct audience role, and a later batch
	 * only filters the memoised audiences. The request-end advance of five people
	 * pays for five after that first batch. Cron then re-checks every
	 * pair against current state before it records and mails, as it always has,
	 * so a document acknowledged since the read is not listed.
	 *
	 * @param array<int,array<string,mixed>> $items Compliance items.
	 * @return array<int,array<string,mixed>> The items, each with `document_ids`.
	 */
	private static function with_outstanding_documents( array $items ): array {
		$user_ids = array();
		foreach ( $items as $item ) {
			$user_id              = (int) ( $item['user_id'] ?? 0 );
			$user_ids[ $user_id ] = $user_id;
		}

		if ( array() === $user_ids ) {
			return $items;
		}

		$owed = Acknowledgements::instance()->get_outstanding_doc_ids_for_users( array_values( $user_ids ) );
		foreach ( $items as $position => $item ) {
			$items[ $position ]['document_ids'] = array_values( array_map( 'intval', $owed[ (int) ( $item['user_id'] ?? 0 ) ] ?? array() ) );
		}

		return $items;
	}

	/**
	 * Send one drained batch of document reminders to the users still owed one.
	 *
	 * The drain calls this with at most {@see batch_size()} recipients.
	 *
	 * @param array $user_ids    User IDs to remind.
	 * @param int   $document_id Document ID.
	 */
	private static function send_document_batch( array $user_ids, int $document_id ): void {
		$post = get_post( $document_id );
		if ( ! $post ) {
			return;
		}

		$email = Email::instance();

		foreach ( self::reminder_recipients_owed( $user_ids, $document_id ) as $user_id ) {
			self::send_isolated(
				static fn() => $email->send_admin_reminder( $user_id, $document_id ),
				'document_batch',
				$user_id,
				$document_id
			);
		}
	}

	/**
	 * The users who are still owed a reminder for a document, right now.
	 *
	 * F3-09 / F01-01 — one recipient filter for every bulk send, whichever
	 * branch carries it. The inline branch, the queued drain and the scheduled
	 * cron callback all used to decide separately who got mail, and only the last
	 * two looked at current state: a bulk click on 25 people reminded the ones
	 * who had already acknowledged, while 26 people were filtered. The batch
	 * size decides WHEN mail is sent, never WHO receives it.
	 *
	 * A scheduled callback can fire arbitrarily far in the future and a queued
	 * one after a delay, and a hand-built POST can name any user and any post, so
	 * every ID is re-resolved against CURRENT state: a user who acknowledged in the
	 * interim must not be told they still have to, a user who left the audience or
	 * the site must not be emailed, and (for a batch) the "Reminders opted out"
	 * flag the UI displays must be honoured. On a compliance product a reminder
	 * that contradicts the recorded state undermines the artefact the product
	 * sells. This mirrors Email::drain_invalidation_queue(), which re-resolves its
	 * audience at drain time for the same reason (DECISIONS 2026-07-17).
	 *
	 * An acknowledgement that is valid but about to lapse still counts as owed:
	 * the Compliance Overview "Expiring soon" table sends exactly that reminder
	 * through the same endpoint, and the email states the days remaining.
	 *
	 * @param array $user_ids        Candidate user IDs.
	 * @param int   $document_id     Document ID.
	 * @param bool  $skip_opted_out  Whether to drop users who opted out of reminder emails.
	 *                               A single admin-chosen send ignores the opt-out on
	 *                               purpose (B-L4, see Email::send_admin_reminder()).
	 * @return int[] Users who should be emailed, in the order given.
	 */
	public static function reminder_recipients_owed( array $user_ids, int $document_id, bool $skip_opted_out = true ): array {
		$acks     = Acknowledgements::instance();
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );

		// One SELECT for this document across every candidate, so the per-user
		// predicate calls below are cache hits (F3-08's pattern).
		$acks->prewarm_matrix( array( $document_id ), $user_ids );

		// PF-F12-7 — and the users themselves: cache_users() loads the user objects
		// and all their usermeta in two queries, so the get_userdata() existence
		// check and the opt-out get_user_meta() below are cache hits, not a query
		// per recipient.
		if ( ! empty( $user_ids ) ) {
			cache_users( $user_ids );
		}

		$owed = array();
		foreach ( $user_ids as $user_id ) {
			if ( $user_id <= 0 || ! get_userdata( $user_id ) ) {
				continue;
			}

			// Opted out of reminder emails. The acknowledgement is still
			// required — only the repeat nudge is suppressed (B-L4).
			if ( $skip_opted_out && (bool) get_user_meta( $user_id, '_dpma_ack_reminder_optout', true ) ) {
				continue;
			}

			// No longer targeted.
			if ( ! $acks->user_must_acknowledge( $document_id, $user_id ) ) {
				continue;
			}

			// Already compliant, and not about to lapse.
			if ( $acks->has_valid_acknowledgement( $document_id, $user_id )
				&& ! self::expires_within_reminder_window( $acks->get_user_acknowledgement( $document_id, $user_id ) ) ) {
				continue;
			}

			$owed[] = $user_id;
		}

		return $owed;
	}

	/**
	 * Drop the users who opted out of reminder emails, in one ID-only query.
	 *
	 * The cheap half of {@see reminder_recipients_owed()} for a batch that is only
	 * going to be queued: it hydrates no user, loads no usermeta and no
	 * acknowledgement row, and keeps the candidates in the order given. It does not
	 * decide whether a reminder is owed - the drain re-checks that for every batch
	 * it sends - so call reminder_recipients_owed() instead wherever the answer
	 * is shown or sent now. "Opted out" is the truthiness the filter applies to the
	 * stored flag: a stored '' or '0' is not an opt-out.
	 *
	 * @param array $user_ids Candidate user IDs.
	 * @return int[] The candidates who have not opted out, de-duplicated, in order.
	 */
	public static function without_opted_out( array $user_ids ): array {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		if ( empty( $user_ids ) ) {
			return array();
		}

		$opted_out = get_users(
			array(
				'include'    => $user_ids,
				'fields'     => 'ID',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Bounded by `include` to the batch's own user IDs (primary-key lookup); returns IDs only.
					array(
						'key'     => '_dpma_ack_reminder_optout',
						'value'   => array( '', '0' ),
						'compare' => 'NOT IN',
					),
				),
			)
		);

		return array_values( array_diff( $user_ids, array_map( 'intval', $opted_out ) ) );
	}

	/**
	 * Build the per-user outstanding-document lists for a campaign reminder.
	 *
	 * Pass the audience of each document; the answer is always the CURRENT one,
	 * because every pair is judged by `user_must_acknowledge()` and
	 * `has_valid_acknowledgement()` rather than by who was listed. The queued
	 * send relies on that to drop anyone who acknowledged or left the audience
	 * between the click and the drain.
	 *
	 * @param int[]                 $document_ids    Published campaign documents.
	 * @param array<int,array<int>> $audience_by_doc User IDs to consider, keyed by document ID.
	 * @param string                $campaign_name   Campaign term name, shown in the email.
	 * @return array<int,array<int,object>> Outstanding document rows keyed by user ID; each row is `document_id`, `version` and `campaigns` (no title or URL: Email resolves both for the recipient).
	 */
	public static function collect_campaign_pending( array $document_ids, array $audience_by_doc, string $campaign_name ): array {
		$acknowledgements = Acknowledgements::instance();

		$user_ids = array();
		foreach ( $audience_by_doc as $audience_ids ) {
			foreach ( $audience_ids as $uid ) {
				$user_ids[ (int) $uid ] = (int) $uid;
			}
		}
		if ( ! empty( $user_ids ) ) {
			// S38-03 — the drain arrives with ids alone, and the predicate reads each
			// document's post, meta, terms and target lists: prime them for the batch,
			// not per document. The admin caller's are already cached, so skipped.
			$acknowledgements->prime_obligation_documents( $document_ids );
			$acknowledgements->prewarm_matrix( $document_ids, array_values( $user_ids ) );
			// PF-F12-3 — user_must_acknowledge() reads each user's roles through
			// get_userdata(); prime the users (and usermeta) once, not per pair.
			cache_users( array_values( $user_ids ) );
		}

		/** @var array<int,array<int,object>> $pending_by_user */
		$pending_by_user = array();

		foreach ( $document_ids as $document_id ) {
			foreach ( $audience_by_doc[ $document_id ] ?? array() as $uid ) {
				$uid = (int) $uid;
				if ( ! $acknowledgements->user_must_acknowledge( $document_id, $uid ) ) {
					continue;
				}
				if ( $acknowledgements->has_valid_acknowledgement( $document_id, $uid ) ) {
					continue;
				}
				if ( ! get_post( $document_id ) ) {
					continue;
				}
				if ( ! isset( $pending_by_user[ $uid ] ) ) {
					$pending_by_user[ $uid ] = array();
				}
				// OOS-48 — no title or permalink: Email names each document for the
				// RECIPIENT (D0067) from `document_id` and ignores any it is given, so
				// carrying the raw title and its slug-bearing URL served no one. A
				// descriptor from an older build that still has the keys reads the same.
				$pending_by_user[ $uid ][] = (object) array(
					'document_id' => $document_id,
					'version'     => Meta_Fields::current_version( $document_id ),
					'campaigns'   => array( $campaign_name ),
				);
			}
		}

		return $pending_by_user;
	}

	/**
	 * Send one consolidated campaign reminder to each user.
	 *
	 * @param int                          $campaign_id     Campaign term ID.
	 * @param array<int,array<int,object>> $pending_by_user Outstanding document rows keyed by user ID.
	 * @return int Number of users actually emailed.
	 */
	public static function send_campaign_reminders( int $campaign_id, array $pending_by_user ): int {
		$email = Email::instance();

		// Deadline stated in the email: the campaign's own Due Date, else the next
		// occurrence of the annual compliance date. With neither configured the
		// email states no deadline at all (it used to invent 31 December from an
		// unregistered option).
		$deadline        = self::resolve_campaign_deadline(
			Ack_Campaigns::get_campaign_due_date( $campaign_id ),
			(string) get_option( 'dpma_annual_compliance_date', '' ),
			wp_date( 'Y-m-d' )
		);
		$compliance_date = null === $deadline ? '' : $deadline['date'];
		$days_remaining  = null === $deadline ? 0 : $deadline['days'];

		// F01-08 — count only what the mailer reports sent: it skips a user who opted
		// out and can be refused by the transport.
		$sent_count = 0;
		foreach ( $pending_by_user as $uid => $docs ) {
			$sent = self::send_isolated(
				static fn() => $email->send_consolidated_compliance_reminder( (int) $uid, $docs, $days_remaining, $compliance_date ),
				'campaign_blast',
				(int) $uid,
				$campaign_id
			);
			if ( $sent ) {
				++$sent_count;
			}
		}

		return $sent_count;
	}

	/**
	 * Separate the recipients who opted out of reminder emails.
	 *
	 * The opt-out suppresses repeat nudges, not the obligation (B-L4). The same
	 * flag the mailer honours is read here so the caller can count real sends.
	 *
	 * @param array<int,array<int,object>> $pending_by_user Outstanding document rows keyed by user ID.
	 * @return array{0:array<int,array<int,object>>,1:int} Recipients who will be emailed, and how many were left out.
	 */
	public static function split_opted_out( array $pending_by_user ): array {
		$opted_out = 0;

		foreach ( array_keys( $pending_by_user ) as $user_id ) {
			if ( (bool) get_user_meta( (int) $user_id, '_dpma_ack_reminder_optout', true ) ) {
				unset( $pending_by_user[ $user_id ] );
				++$opted_out;
			}
		}

		return array( $pending_by_user, $opted_out );
	}

	/**
	 * Work out the deadline a campaign reminder may truthfully state.
	 *
	 * Pure (no WordPress calls). The campaign's own Due Date wins; otherwise the
	 * next occurrence, on or after today, of the annual compliance date; with
	 * neither the answer is null and the email must state no deadline.
	 *
	 * @param string $due_ymd     Campaign Due Date (Y-m-d) or ''.
	 * @param string $annual_mmdd Annual compliance date (MM-DD) or ''.
	 * @param string $today_ymd   Today in the site timezone (Y-m-d).
	 * @return array{date:string, days:int}|null Deadline (Y-m-d) and whole days remaining (never negative), or null.
	 */
	public static function resolve_campaign_deadline( string $due_ymd, string $annual_mmdd, string $today_ymd ): ?array {
		$today = self::parse_ymd( $today_ymd );
		if ( null === $today ) {
			return null;
		}

		$due = self::parse_ymd( $due_ymd );
		if ( null !== $due ) {
			return array(
				'date' => $due_ymd,
				'days' => max( 0, (int) $today->diff( $due )->format( '%r%a' ) ),
			);
		}

		if ( 1 !== preg_match( '/^(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])$/', $annual_mmdd ) ) {
			return null;
		}

		// Walk forward from this year so 02-29 lands on the next real leap day and
		// an impossible date (02-30, 02-31) resolves to null rather than rolling over.
		$this_year = (int) $today->format( 'Y' );
		for ( $year = $this_year; $year <= $this_year + 8; $year++ ) {
			$candidate_ymd = $year . '-' . $annual_mmdd;
			$candidate     = self::parse_ymd( $candidate_ymd );
			if ( null !== $candidate && $candidate >= $today ) {
				return array(
					'date' => $candidate_ymd,
					'days' => (int) $today->diff( $candidate )->format( '%a' ),
				);
			}
		}

		return null;
	}

	/**
	 * Parse a strict Y-m-d calendar date.
	 *
	 * @param string $ymd Candidate date.
	 * @return \DateTimeImmutable|null Midnight UTC on that date, or null when not a real date.
	 */
	private static function parse_ymd( string $ymd ): ?\DateTimeImmutable {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $ymd, $m ) ) {
			return null;
		}
		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}
		return new \DateTimeImmutable( $ymd . ' 00:00:00', new \DateTimeZone( 'UTC' ) );
	}

	/**
	 * Send one bounded batch of a queued campaign reminder.
	 *
	 * Called from the drain. Recipients are re-resolved against current state,
	 * and whatever does not fit in this batch goes back on the queue BEFORE any
	 * mail is sent, so a timeout mid-batch cannot lose the remainder.
	 *
	 * @param int   $campaign_id Campaign term ID.
	 * @param int[] $user_ids    Users the blast was queued for.
	 */
	private static function execute_campaign_blast( int $campaign_id, array $user_ids ): void {
		$campaign = get_term( $campaign_id, Ack_Campaigns::TAXONOMY );
		if ( ! $campaign || is_wp_error( $campaign ) ) {
			return;
		}

		$document_ids = array_map( 'intval', (array) Ack_Campaigns::get_campaign_document_ids( $campaign_id ) );
		$user_ids     = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		if ( empty( $document_ids ) || empty( $user_ids ) ) {
			return;
		}

		$batch_size = self::batch_size();
		$batch      = array_slice( $user_ids, 0, $batch_size );
		$remainder  = array_slice( $user_ids, $batch_size );

		// F-S20-01 — this batch is sent either way; a remainder the queue refused
		// (a failed index write) is logged, not dropped unseen.
		if ( ! empty( $remainder ) && ! self::enqueue(
			array(
				'campaign_id' => $campaign_id,
				'user_ids'    => $remainder,
			)
		) ) {
			Event_Log::warning(
				'bulk_queue_remainder_lost',
				array(
					'campaign_id' => $campaign_id,
					'count'       => count( $remainder ),
				)
			);
		}

		$pending_by_user = self::collect_campaign_pending(
			$document_ids,
			array_fill_keys( $document_ids, $batch ),
			$campaign->name
		);

		// Someone may have opted out since the click: drop them before the send.
		[ $pending_by_user ] = self::split_opted_out( $pending_by_user );

		if ( ! empty( $pending_by_user ) ) {
			self::send_campaign_reminders( $campaign_id, $pending_by_user );
		}
	}

	/**
	 * Whether an acknowledgement lapses inside the "Expiring soon" window.
	 *
	 * The window mirrors Compliance_Overview::EXPIRING_SOON_DAYS (30), the list
	 * that offers an admin the per-row reminder. A row with no expiry never lapses.
	 *
	 * @param object|null $ack Acknowledgement row (needs expires_at).
	 * @return bool
	 */
	private static function expires_within_reminder_window( ?object $ack ): bool {
		if ( null === $ack ) {
			return false;
		}

		$expires = Clock::parse_utc( (string) ( $ack->expires_at ?? '' ) );

		return null !== $expires && $expires->getTimestamp() <= time() + 30 * DAY_IN_SECONDS;
	}

	/**
	 * Take the next batch of recipients off the queue.
	 *
	 * Read, slice and write back as one step under the queue lock, so a batch
	 * enqueued meanwhile cannot be wiped (F01-09) and the unsent remainder of a
	 * job — and every job behind it — is already on disk before any mail goes out
	 * (PF-F26-1): a timeout or fatal mid-send loses at most the batch in hand. A
	 * job that has no recipients, or names neither a campaign nor a document, is
	 * dropped.
	 *
	 * F-S32-02 — without the lock nothing is taken, whatever the reason: the drain has
	 * work left and re-arms, so the next tick tries again. Unlike an append, a take gains
	 * nothing from going on when the database refused the mutex row. Its deletes
	 * would fail while its mail went out, and the same head row would go again each tick.
	 *
	 * @param int      $limit      Most recipients to take from a recipient job.
	 * @param bool     $items_only Take only from item jobs (recipient jobs are left in place).
	 * @param int|null $item_limit Most items to take from an item job; null = $limit.
	 * @return array{campaign_id:int, document_id:int, user_ids:int[], kind:string, items:array<int,array<string,mixed>>, more:bool}
	 *         The recipients taken (empty when the queue is empty or the lock could not be
	 *         had) and whether this run should take again.
	 *         `kind` is '' for a recipient job, and the item kind for an item job.
	 */
	private static function take_bulk_reminder_batch( int $limit, bool $items_only = false, ?int $item_limit = null ): array {
		$taken = array(
			'campaign_id' => 0,
			'document_id' => 0,
			'user_ids'    => array(),
			'kind'        => '',
			'items'       => array(),
			'more'        => false,
		);

		$lock = self::acquire_lock();
		if ( ! is_string( $lock ) ) {
			return $taken;
		}

		try {
			$index   = self::load_index();
			$changed = false;

			// RA-F-S1-03 — a batch comes from the first row of a run: only that row is
			// read and rewritten (or deleted once spent), and the small index changes
			// only when a row goes. RA-F-S1-04 — the latency-sensitive runs are looked
			// at first; the rest keep queue order.
			foreach ( self::take_order( $index['segs'] ) as $position ) {
				$seg = $index['segs'][ $position ];
				if ( $items_only && '' === $seg['kind'] ) {
					continue; // Recipient jobs wait for their own budget.
				}

				$found = false;
				while ( $seg['from'] <= $seg['to'] ) {
					$row_id = $seg['from'];
					$job    = self::read_row( $row_id );
					if ( null === $job ) {
						++$seg['from']; // An index entry whose row never landed, or was erased: nothing to send.
						$changed = true;
						continue;
					}

					$kind = isset( $job['kind'] ) ? (string) $job['kind'] : '';
					if ( $items_only && '' === $kind ) {
						break;
					}
					if ( '' !== $kind ) {
						$items = isset( $job['items'] ) && is_array( $job['items'] ) ? array_values( $job['items'] ) : array();

						if ( empty( $items ) || ! in_array( $kind, self::ITEM_KINDS, true ) ) {
							self::delete_row( $row_id );
							++$seg['from'];
							$changed = true;
							continue;
						}

						$per_batch = max( 1, $item_limit ?? $limit );
						if ( null !== self::$visitor_cap && self::KIND_APPROVAL_REQUEST === $kind ) {
							// F-S20-02 — an approval request is one item that mails every
							// approver in the one send (its link exists in clear nowhere else,
							// so it cannot be split). The visitor cap counts items, so a
							// visitor's tick takes one: the wait stays one request's worth.
							$per_batch = 1;
						}
						$batch     = array_slice( $items, 0, $per_batch );
						$remainder = array_slice( $items, $per_batch );

						if ( empty( $remainder ) ) {
							self::delete_row( $row_id );
							++$seg['from'];
							$changed = true;
						} else {
							$job['items'] = $remainder;
							self::write_row( $row_id, $job );
						}

						$taken['kind']  = $kind;
						$taken['items'] = $batch;
						$found          = true;
						break;
					}

					$campaign_id = isset( $job['campaign_id'] ) ? (int) $job['campaign_id'] : 0;
					$document_id = isset( $job['document_id'] ) ? (int) $job['document_id'] : 0;
					$user_ids    = isset( $job['user_ids'] ) && is_array( $job['user_ids'] )
						? array_values( array_unique( array_filter( array_map( 'intval', $job['user_ids'] ) ) ) )
						: array();

					if ( empty( $user_ids ) || ( $campaign_id <= 0 && $document_id <= 0 ) ) {
						self::delete_row( $row_id );
						++$seg['from'];
						$changed = true;
						continue;
					}

					$batch     = array_slice( $user_ids, 0, $limit );
					$remainder = array_slice( $user_ids, $limit );

					if ( empty( $remainder ) ) {
						self::delete_row( $row_id );
						++$seg['from'];
						$changed = true;
					} else {
						$job['user_ids'] = $remainder;
						self::write_row( $row_id, $job );
					}

					$taken['campaign_id'] = $campaign_id;
					$taken['document_id'] = $document_id;
					$taken['user_ids']    = $batch;
					$found                = true;
					break;
				}

				if ( $seg['from'] > $seg['to'] ) {
					unset( $index['segs'][ $position ] );
				} else {
					$index['segs'][ $position ] = $seg;
				}
				if ( $found ) {
					break;
				}
			}

			if ( $changed ) {
				$index['segs'] = array_values( $index['segs'] );
				self::save_index( $index );
			}

			$taken['more'] = ! empty( $index['segs'] );
		} finally {
			self::release_lock( $lock );
		}

		return $taken;
	}

	/**
	 * The order a take visits the index runs in: the runs of a
	 * {@see PRIORITY_KINDS} kind first, then every other run, each group in queue order.
	 *
	 * @param array<int,array{kind:string, from:int, to:int}> $segs Index runs.
	 * @return int[] Positions in $segs.
	 */
	private static function take_order( array $segs ): array {
		$first = array();
		$rest  = array();
		foreach ( $segs as $position => $seg ) {
			if ( in_array( $seg['kind'], self::PRIORITY_KINDS, true ) ) {
				$first[] = $position;
			} else {
				$rest[] = $position;
			}
		}

		return array_merge( $first, $rest );
	}

	/**
	 * Take a person off every queued reminder job (the personal-data eraser).
	 *
	 * Under the queue lock, like every other write to the queue. A job left
	 * with no recipients is dropped.
	 *
	 * PV-F-S27-01 — the index is what the drain and this eraser used to trust, so a
	 * row the index does not name (an index write that failed, a request that died
	 * between the two writes) held its recipients' IDs where nothing could reach
	 * them. The eraser therefore also visits every stored row by name
	 * ({@see stored_row_names()}) and deletes every unindexed row ({@see delete_orphan_rows()}):
	 * under the lock a row outside the index is an orphan the drain can never send,
	 * whoever it names (F-S20-04). It does so even when the index is empty. The
	 * result counts only the jobs the person was removed from.
	 *
	 * S38-04 — a parked item is outside the index too, but is still owed, so only the
	 * person's own items go ({@see erase_from_spilled()}).
	 *
	 * F-S32-02 — a queue lock that stays held parks the erasure ({@see park_erasure()}):
	 * this answers 0, nothing having been removed yet, and the next drain applies it
	 * before it takes anything. {@see erasure_hold()} tells that 0 from an empty result.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id Person being erased.
	 * @return int Jobs the person was removed from.
	 */
	public static function erase_user_from_queue( int $user_id ): int {
		unset( self::$erasure_holds[ $user_id ] );

		// Nearly always nothing is queued: no lock and no row read then.
		if ( $user_id <= 0 || ( ! self::has_queued_work() && array() === self::stored_row_names() ) ) {
			return 0;
		}

		$lock = self::acquire_lock();
		if ( null === $lock ) {
			self::park_erasure( $user_id );
			return 0;
		}

		try {
			return self::erase_queued( $user_id );
		} finally {
			self::release_lock( $lock );
		}
	}

	/**
	 * Take a person off every queued job, parked row and orphan, under the queue lock.
	 *
	 * @param int $user_id Person being erased.
	 * @return int Jobs the person was removed from.
	 */
	private static function erase_queued( int $user_id ): int {
		$removed = 0;

		// Every row is visited: the eraser is rare and must reach the whole queue.
		$index   = self::load_index();
		$kept    = array();
		$changed = false;
		foreach ( $index['segs'] as $seg ) {
			// S38-05 — a run's rows are read in batches, one query per batch.
			foreach ( self::read_rows( range( $seg['from'], $seg['to'] ) ) as $row_id => $job ) {
				if ( null === $job ) {
					$changed = true;
					continue;
				}
				$left = self::job_without_user( $job, $user_id );
				if ( null === $left ) {
					$kept[] = array( $seg['kind'], $row_id );
					continue;
				}
				++$removed;
				if ( array() === $left ) {
					self::delete_row( $row_id );
					$changed = true;
				} else {
					self::write_row( $row_id, $left );
					$kept[] = array( $seg['kind'], $row_id );
				}
			}
		}

		// F-S20-04 — every orphan goes, not only the ones naming this person: an
		// orphan can never be sent, so keeping it past its erasure kept someone
		// else's ID beyond the queue's declared retention. Only those that named
		// the person count as removed from a job.
		$removed += self::delete_orphan_rows( $index, $user_id );
		$removed += self::erase_from_spilled( $user_id );

		if ( $changed ) {
			$index['segs'] = array();
			foreach ( $kept as list( $kind, $row_id ) ) {
				self::index_row( $index, $kind, $row_id );
			}
			self::save_index( $index );
		}

		return $removed;
	}

	/**
	 * Park an erasure the queue lock could not be had for, for the next drain to apply.
	 *
	 * The row covers the queue and the scheduled store alike. Written lock-free like any
	 * parked row ({@see SPILL_PREFIX}), and the drain is armed so it does not wait for
	 * work that may never come.
	 *
	 * @param int $user_id Person being erased.
	 * @return void
	 */
	private static function park_erasure( int $user_id ): void {
		self::$erasure_holds[ $user_id ] = self::ERASURE_PARKED;

		$row = array(
			'kind'  => self::SPILL_ERASURE,
			'items' => array( array( 'user_id' => $user_id ) ),
		);

		if ( add_option( self::SPILL_PREFIX . wp_generate_uuid4(), $row, '', false ) ) {
			self::ensure_drain_scheduled();
			return;
		}

		self::$erasure_holds[ $user_id ] = self::ERASURE_PARK_FAILED;
		Event_Log::warning( 'bulk_queue_erasure_park_failed' );
	}

	/**
	 * What held back this request's last erasure of a person, if anything.
	 *
	 * The erasers count what they removed, and a held lock removes nothing, so their 0
	 * alone cannot tell "nothing of theirs was queued" from "still queued". Asked right
	 * after {@see erase_user_from_queue()} or {@see erase_user_from_scheduled()}, each
	 * of which forgets the previous answer first.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id Person being erased.
	 * @return string {@see ERASURE_PARKED}, {@see ERASURE_PARK_FAILED}, or '' when nothing did.
	 */
	public static function erasure_hold( int $user_id ): string {
		return self::$erasure_holds[ $user_id ] ?? '';
	}

	/**
	 * Take a person out of the parked rows, a parked erasure of theirs included, under
	 * the queue lock.
	 *
	 * A parked row can hold other people's items, which stay owed. A row left empty goes.
	 *
	 * @param int $user_id Person being erased.
	 * @return int Rows deleted.
	 */
	private static function erase_from_spilled( int $user_id ): int {
		$removed = 0;
		foreach ( array_chunk( self::stored_row_names( self::SPILL_PREFIX ), self::ROW_READ_BATCH ) as $names ) {
			foreach ( self::read_fresh_options( $names ) as $name => $job ) {
				$left = self::job_without_user( $job, $user_id );
				if ( null === $left ) {
					continue;
				}
				if ( array() === $left ) {
					delete_option( $name );
				} else {
					update_option( self::SPILL_PREFIX . substr( $name, strlen( self::SPILL_PREFIX ) ), $left, false );
				}
				++$removed;
			}
		}

		return $removed;
	}

	/**
	 * Delete every stored row the index does not name, under the queue lock.
	 *
	 * F-S20-04 — the drain walks only the index, so a row outside it (an index write
	 * that failed after its rows were written, a request that died between the
	 * two writes) can never be sent, yet holds user IDs. Under the lock no append is
	 * mid-flight (the index is written first, then its rows, both under the lock), so
	 * "not named by the index" means orphan. The caller loads the index under the
	 * lock first; the rows are listed after it, never before.
	 *
	 * @param array{v:int, next:int, segs:array<int,array{kind:string, from:int, to:int}>} $index   Index loaded under the lock.
	 * @param int                                                                          $user_id Person to count the rows of; 0 counts every orphan deleted.
	 * @return int Orphans deleted that named $user_id (every one deleted when $user_id is 0).
	 */
	private static function delete_orphan_rows( array $index, int $user_id = 0 ): int {
		$counted = 0;
		foreach ( self::stored_row_names() as $name ) {
			$suffix = substr( $name, strlen( self::ROW_PREFIX ) );
			if ( ! ctype_digit( $suffix ) || self::index_names_row( $index, (int) $suffix ) ) {
				continue;
			}

			$job = self::read_row( (int) $suffix );
			self::delete_row( (int) $suffix );
			if ( $user_id <= 0 || ( null !== $job && null !== self::job_without_user( $job, $user_id ) ) ) {
				++$counted;
			}
		}

		return $counted;
	}

	/**
	 * Whether the index lists a row id in one of its runs.
	 *
	 * @param array{v:int, next:int, segs:array<int,array{kind:string, from:int, to:int}>} $index  Index.
	 * @param int                                                                          $row_id Row id.
	 * @return bool
	 */
	private static function index_names_row( array $index, int $row_id ): bool {
		foreach ( $index['segs'] as $seg ) {
			if ( $row_id >= $seg['from'] && $row_id <= $seg['to'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Take a person off every scheduled reminder batch (the personal-data eraser).
	 *
	 * Under the queue lock. A batch left with no recipients is removed with its
	 * send event; removing the last batch removes the option.
	 *
	 * F-S32-02 — a queue lock that stays held parks the erasure, as
	 * {@see erase_user_from_queue()} does, and {@see erasure_hold()} says so.
	 *
	 * @since 1.0.0
	 *
	 * @param int $user_id Person being erased.
	 * @return int Batches the person was removed from.
	 */
	public static function erase_user_from_scheduled( int $user_id ): int {
		unset( self::$erasure_holds[ $user_id ] );

		if ( $user_id <= 0 ) {
			return 0;
		}
		if ( ! self::names_user( self::read_scheduled(), $user_id ) ) {
			return 0;
		}

		$lock = self::acquire_lock();
		if ( null === $lock ) {
			self::park_erasure( $user_id );
			return 0;
		}

		$emptied = array();
		try {
			$removed = self::erase_scheduled( $user_id, $emptied );
		} finally {
			self::release_lock( $lock );
		}

		self::clear_scheduled_events( $emptied );

		return $removed;
	}

	/**
	 * Take a person off every scheduled batch, under the queue lock.
	 *
	 * @param int      $user_id Person being erased.
	 * @param string[] $emptied Added to: the schedule ids left with no recipients.
	 * @return int Batches the person was removed from.
	 */
	private static function erase_scheduled( int $user_id, array &$emptied ): int {
		$removed   = 0;
		$scheduled = self::read_scheduled();
		foreach ( $scheduled as $schedule_id => $entry ) {
			$left = self::without_user( $entry, $user_id );
			if ( null === $left ) {
				continue;
			}
			++$removed;
			if ( array() === $left ) {
				unset( $scheduled[ $schedule_id ] );
				$emptied[] = (string) $schedule_id;
			} else {
				$scheduled[ $schedule_id ]['user_ids'] = $left;
			}
		}
		if ( $removed > 0 ) {
			self::write_scheduled( $scheduled );
		}

		return $removed;
	}

	/**
	 * Clear the send events of batches erased away, outside the lock: the event would
	 * find no entry and do nothing, but a batch that is gone should not leave a pending
	 * event behind.
	 *
	 * @param string[] $schedule_ids Schedule ids.
	 * @return void
	 */
	private static function clear_scheduled_events( array $schedule_ids ): void {
		foreach ( $schedule_ids as $schedule_id ) {
			wp_clear_scheduled_hook( self::SCHEDULED_HOOK, array( $schedule_id ) );
		}
	}

	/**
	 * A queued job without one person.
	 *
	 * Covers both shapes: `user_ids` for a recipient job, `items` for an item job
	 * (the scheduled reminders and confirmations carry the person as `user_id`).
	 *
	 * @param mixed $job     Queued job.
	 * @param int   $user_id Person.
	 * @return array<string,mixed>|null The job with the person removed, array() when nothing is
	 *                                  left of it, or null when the person was not in it.
	 */
	private static function job_without_user( $job, int $user_id ): ?array {
		if ( is_array( $job ) && isset( $job['items'] ) && is_array( $job['items'] ) ) {
			$left = array_values(
				array_filter(
					$job['items'],
					static fn( $item ): bool => ! is_array( $item ) || (int) ( $item['user_id'] ?? 0 ) !== $user_id
				)
			);
			if ( count( $left ) === count( $job['items'] ) ) {
				return null;
			}

			return array() === $left ? array() : array_merge( $job, array( 'items' => $left ) );
		}

		$left = self::without_user( $job, $user_id );
		if ( null === $left ) {
			return null;
		}

		return array() === $left ? array() : array_merge( (array) $job, array( 'user_ids' => $left ) );
	}

	/**
	 * Whether any job or batch lists a person among its recipients.
	 *
	 * @param array<int|string,mixed> $entries Queued jobs or scheduled batches.
	 * @param int                     $user_id Person.
	 * @return bool
	 */
	private static function names_user( array $entries, int $user_id ): bool {
		foreach ( $entries as $entry ) {
			if ( null !== self::without_user( $entry, $user_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A job's or batch's recipients without one person.
	 *
	 * @param mixed $entry   Queued job or scheduled batch.
	 * @param int   $user_id Person.
	 * @return int[]|null The remaining recipients, or null when the person was not among them.
	 */
	private static function without_user( $entry, int $user_id ): ?array {
		$user_ids = is_array( $entry ) && isset( $entry['user_ids'] ) && is_array( $entry['user_ids'] )
			? array_map( 'intval', $entry['user_ids'] )
			: array();
		if ( ! in_array( $user_id, $user_ids, true ) ) {
			return null;
		}

		return array_values( array_diff( $user_ids, array( $user_id ) ) );
	}

	/**
	 * Move one scheduled batch onto the queue and arm the drain.
	 *
	 * The entry is removed and the job appended under ONE hold of the queue lock,
	 * so the batch is never in both stores (sent twice) or in neither (lost). An
	 * id with no entry — already released — is a no-op.
	 *
	 * F-S32-02 — a lock that stayed held keeps the entry: its event has fired, so the
	 * hourly self-heal finds a due batch with no event and releases it again.
	 *
	 * @param string $schedule_id Schedule id the event carried.
	 */
	private static function release_scheduled( string $schedule_id ): void {
		$released = false;

		$lock = self::acquire_lock();
		if ( null === $lock ) {
			Event_Log::warning( 'bulk_schedule_release_deferred', array( 'schedule_id' => $schedule_id ) );
			return;
		}

		try {
			$scheduled = self::read_scheduled();
			$entry     = $scheduled[ $schedule_id ] ?? null;

			if ( null !== $entry ) {
				$document_id = isset( $entry['document_id'] ) ? (int) $entry['document_id'] : 0;
				$user_ids    = isset( $entry['user_ids'] ) && is_array( $entry['user_ids'] ) ? $entry['user_ids'] : array();
				$moved       = true;

				if ( $document_id > 0 && ! empty( $user_ids ) ) {
					// OOS-PHP-20 — the entry is the batch's only copy until the queue
					// holds it. A failed index write (append_job() answers null) keeps
					// it, so the hourly self-heal releases it again instead of the
					// batch being dropped unsent.
					$moved    = null !== self::append_job(
						self::load_index(),
						array(
							'document_id' => $document_id,
							'user_ids'    => array_values( array_map( 'intval', $user_ids ) ),
						)
					);
					$released = $moved;
				}

				if ( $moved ) {
					unset( $scheduled[ $schedule_id ] );
					self::write_scheduled( $scheduled );
				} else {
					Event_Log::warning( 'bulk_schedule_release_deferred', array( 'schedule_id' => $schedule_id ) );
				}
			}
		} finally {
			self::release_lock( $lock );
		}

		if ( $released ) {
			self::ensure_drain_scheduled();
		}
	}

	/**
	 * The scheduled batches, read past any stale object-cache copy.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function read_scheduled(): array {
		self::forget_cached_option( self::SCHEDULED_OPTION );

		$scheduled = get_option( self::SCHEDULED_OPTION, array() );

		return is_array( $scheduled ) ? $scheduled : array();
	}

	/**
	 * Persist the scheduled batches, under the queue lock. An empty set removes
	 * the option, so nothing personal is left behind once every batch is out.
	 *
	 * @param array<string,array<string,mixed>> $scheduled Batches keyed by schedule id.
	 */
	private static function write_scheduled( array $scheduled ): void {
		if ( empty( $scheduled ) ) {
			delete_option( self::SCHEDULED_OPTION );
			return;
		}

		update_option( self::SCHEDULED_OPTION, $scheduled, false );
	}

	/**
	 * Whether anything is queued: a read of the small index, then, when that is empty,
	 * a read of the parked rows' names. No row and no lock.
	 *
	 * @return bool
	 */
	private static function has_queued_work(): bool {
		$stored = self::read_fresh_option( self::QUEUE_OPTION );
		if ( is_array( $stored ) && isset( $stored['v'] ) && ! empty( $stored['segs'] ) ) {
			return true;
		}

		return self::has_spilled_work();
	}

	/**
	 * Whether anything is parked for the next drain ({@see SPILL_PREFIX}).
	 *
	 * Public for the hourly heal, which otherwise looks only at the index: a parked row
	 * can be the one thing waiting, and it holds a user ID until a drain moves it.
	 *
	 * @return bool
	 */
	public static function has_spilled_work(): bool {
		return array() !== self::stored_row_names( self::SPILL_PREFIX );
	}

	/**
	 * The queue index, under the queue lock.
	 *
	 * The index lists the queue as runs of consecutive row ids of one kind
	 * (`segs`: `{ kind, from, to }`, in queue order), so its size follows the number
	 * of kind changes in the queue, not the number of rows: a 20,000-person sweep is
	 * one run.
	 *
	 * @return array{v:int, next:int, segs:array<int,array{kind:string, from:int, to:int}>}
	 */
	private static function load_index(): array {
		$stored = self::read_fresh_option( self::QUEUE_OPTION );
		$index  = array(
			'v'    => self::INDEX_VERSION,
			'next' => 1,
			'segs' => array(),
		);

		if ( is_array( $stored ) && isset( $stored['v'] ) ) {
			foreach ( (array) ( $stored['segs'] ?? array() ) as $seg ) {
				$from = is_array( $seg ) ? (int) ( $seg['from'] ?? 0 ) : 0;
				$to   = is_array( $seg ) ? (int) ( $seg['to'] ?? 0 ) : 0;
				if ( $from < 1 || $to < $from ) {
					continue;
				}
				$index['segs'][] = array(
					'kind' => (string) ( $seg['kind'] ?? '' ),
					'from' => $from,
					'to'   => $to,
				);
				$index['next']   = max( $index['next'], $to + 1 );
			}
			$index['next'] = max( $index['next'], (int) ( $stored['next'] ?? 1 ) );

		}

		return $index;
	}

	/**
	 * Add a row at the tail of the index: it extends the last run when that run is
	 * of the same kind and ends just before it.
	 *
	 * @param array{v:int, next:int, segs:array<int,array{kind:string, from:int, to:int}>} $index  Index, changed in place.
	 * @param string                                                                       $kind   Row kind ('' = recipient job).
	 * @param int                                                                          $row_id Row id.
	 */
	private static function index_row( array &$index, string $kind, int $row_id ): void {
		$last = array_key_last( $index['segs'] );
		if ( null !== $last && $index['segs'][ $last ]['kind'] === $kind && $index['segs'][ $last ]['to'] === $row_id - 1 ) {
			$index['segs'][ $last ]['to'] = $row_id;
			return;
		}

		$index['segs'][] = array(
			'kind' => $kind,
			'from' => $row_id,
			'to'   => $row_id,
		);
	}

	/**
	 * Append a job at the tail of the queue, under the queue lock.
	 *
	 * @param array{v:int, next:int, segs:array<int,array{kind:string, from:int, to:int}>} $index Current index.
	 * @param array<string,mixed>                                                          $job   Job to append.
	 * @return array{v:int, next:int, segs:array<int,array{kind:string, from:int, to:int}>}|null The index as saved,
	 *         or null when the index could not be saved and nothing was stored ({@see append_rows()}).
	 */
	private static function append_job( array $index, array $job ): ?array {
		return self::append_rows( $index, self::chunk_job( $job ) );
	}

	/**
	 * Append rows at the tail of the queue, under the queue lock.
	 *
	 * The index naming them is written FIRST, then the rows: a request that dies in
	 * between leaves an index entry with no row, which the next take skips, never a
	 * row that the index (and so the drain) cannot see. PV-F-S27-01 — that order only
	 * holds if the index write succeeded, and update_option() fails silently (a database
	 * error, a value over max_allowed_packet). When the index cannot be saved NO row is
	 * written: the failure is logged and null is returned (OOS-PHP-20: a caller that
	 * would otherwise count the rows as queued, or drop the copy it moved them from,
	 * must be able to tell), so no row exists that nothing names.
	 *
	 * @param array{v:int, next:int, segs:array<int,array{kind:string, from:int, to:int}>} $index  Current index.
	 * @param array<int,array<string,mixed>>                                               $chunks Row values, from chunk_job().
	 * @return array{v:int, next:int, segs:array<int,array{kind:string, from:int, to:int}>}|null The index as saved
	 *         (unchanged when there were no rows to append), or null when it could not be saved.
	 */
	private static function append_rows( array $index, array $chunks ): ?array {
		if ( empty( $chunks ) ) {
			return $index;
		}

		$ids = array();
		foreach ( $chunks as $position => $chunk ) {
			$row_id            = $index['next']++;
			$ids[ $position ] = $row_id;
			self::index_row( $index, (string) ( $chunk['kind'] ?? '' ), $row_id );
		}
		if ( ! self::save_index( $index ) ) {
			Event_Log::warning( 'bulk_queue_index_write_failed', array( 'rows' => count( $chunks ) ) );

			return null;
		}

		foreach ( $chunks as $position => $chunk ) {
			self::write_row( $ids[ $position ], $chunk );
		}

		return $index;
	}

	/**
	 * Split a job into rows of bounded size, in order.
	 *
	 * An item job keeps at most {@see ITEMS_PER_ROW} items per row and a recipient
	 * job {@see IDS_PER_ROW} recipients (de-duplicated across the whole job first).
	 * The size is asserted before anything is written: a chunk still above
	 * {@see MAX_ROW_BYTES} once serialized is halved until it fits. A recipient job
	 * without recipients is not stored (the drain would only drop it).
	 *
	 * @param array<string,mixed> $job Job.
	 * @return array<int,array<string,mixed>> Row values.
	 */
	private static function chunk_job( array $job ): array {
		if ( isset( $job['kind'] ) ) {
			$list_key = 'items';
			$list     = is_array( $job['items'] ?? null ) ? array_values( $job['items'] ) : array();
			$per_row  = self::ITEMS_PER_ROW;
		} else {
			$list_key = 'user_ids';
			$list     = is_array( $job['user_ids'] ?? null ) ? array_values( array_unique( array_filter( array_map( 'intval', $job['user_ids'] ) ) ) ) : array();
			$per_row  = self::IDS_PER_ROW;
		}
		if ( empty( $list ) ) {
			return array();
		}

		$pending = array_chunk( $list, $per_row );
		$chunks  = array();
		while ( ! empty( $pending ) ) {
			$part  = (array) array_shift( $pending );
			$chunk = array_merge( $job, array( $list_key => $part ) );
			if ( count( $part ) > 1 && strlen( (string) maybe_serialize( $chunk ) ) > self::MAX_ROW_BYTES ) {
				$half = intdiv( count( $part ) + 1, 2 );
				array_unshift( $pending, array_slice( $part, 0, $half ), array_slice( $part, $half ) );
				continue;
			}
			$chunks[] = $chunk;
		}

		return $chunks;
	}

	/**
	 * Persist the queue index, under the queue lock: the one writer of the index
	 * option. An empty queue removes the option.
	 *
	 * @param array{v:int, next:int, segs:array<int,array{kind:string, from:int, to:int}>} $queue Index.
	 * @return bool Whether the stored index is now this one. update_option() and delete_option()
	 *              answer false for "nothing changed" as well as for "failed", so a false is
	 *              checked against a fresh read before it is believed.
	 */
	private static function save_index( array $queue ): bool {
		if ( empty( $queue['segs'] ) ) {
			return delete_option( self::QUEUE_OPTION ) || false === self::read_fresh_option( self::QUEUE_OPTION );
		}

		return update_option( self::QUEUE_OPTION, $queue, false ) || self::read_fresh_option( self::QUEUE_OPTION ) === $queue;
	}

	/**
	 * Whether any queue row is stored, indexed or not ({@see ROW_PREFIX}).
	 *
	 * Public for the hourly heal, which otherwise looks only at the index: an orphan
	 * row can be the one thing stored, and it holds user IDs until the sweep removes it.
	 *
	 * @return bool
	 */
	public static function has_stored_rows(): bool {
		return array() !== self::stored_row_names();
	}

	/**
	 * The option names of every stored queue row, indexed or not.
	 *
	 * One prefix read. Used where the index cannot be trusted to list every row (the
	 * eraser, PV-F-S27-01); the drain and the appends keep to the index. The parked
	 * rows, which no index names, are listed the same way.
	 *
	 * @param string $prefix Name prefix: {@see ROW_PREFIX} or {@see SPILL_PREFIX}.
	 * @return string[] Option names beginning with the prefix.
	 */
	private static function stored_row_names( string $prefix = self::ROW_PREFIX ): array {
		global $wpdb;

		$names = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- No WP API lists options by name prefix, and a cached answer is what this read exists to get past; the same prefix scan uninstall.php deletes by.
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( $prefix ) . '%'
			)
		);

		return array_values( array_map( 'strval', (array) $names ) );
	}

	/**
	 * One queue row, read past any stale object-cache copy.
	 *
	 * @param int $row_id Row id.
	 * @return array<string,mixed>|null The job, or null when the row is missing.
	 */
	private static function read_row( int $row_id ): ?array {
		$job = self::read_fresh_option( self::ROW_PREFIX . $row_id );

		return is_array( $job ) ? $job : null;
	}

	/**
	 * Many queue rows, each read past any stale object-cache copy, with one query per batch.
	 *
	 * S38-05 — {@see read_row()} costs one SELECT per row, so a scan of a backlog cost a
	 * query per queued row. Here a batch of up to {@see ROW_READ_BATCH} names is first
	 * forgotten ({@see forget_cached_options()}, which also takes them out of
	 * `notoptions`, because core's prime skips a name remembered as missing), then
	 * primed with one `option_name IN (…)` query, and then read from the cache that
	 * query filled. Core records the names it did not find as missing itself.
	 *
	 * Not for a single row: {@see read_row()} forgets its name again on every call, which
	 * would cost the query back here.
	 *
	 * @param int[] $row_ids Row ids.
	 * @return array<int,array<string,mixed>|null> Each row id => its job, or null when the row is missing.
	 */
	private static function read_rows( array $row_ids ): array {
		$jobs = array();
		foreach ( array_chunk( array_values( $row_ids ), self::ROW_READ_BATCH ) as $batch ) {
			$names = array();
			foreach ( $batch as $row_id ) {
				$names[ $row_id ] = self::ROW_PREFIX . $row_id;
			}

			$values = self::read_fresh_options( array_values( $names ) );

			foreach ( $names as $row_id => $name ) {
				$jobs[ $row_id ] = is_array( $values[ $name ] ) ? $values[ $name ] : null;
			}
		}

		return $jobs;
	}

	/**
	 * One batch of options, each read past any stale object-cache copy, with one query.
	 *
	 * @param string[] $names Option names, at most {@see ROW_READ_BATCH}.
	 * @return array<string,mixed> Each name => its stored value, or false when it is missing.
	 */
	private static function read_fresh_options( array $names ): array {
		self::forget_cached_options( $names );
		wp_prime_option_caches( $names );

		$values = array();
		foreach ( $names as $name ) {
			$values[ $name ] = get_option( $name, false );
		}

		return $values;
	}

	/**
	 * Write one queue row, under the queue lock, never autoloaded.
	 *
	 * @param int                 $row_id Row id.
	 * @param array<string,mixed> $job    Row value, bounded by chunk_job().
	 */
	private static function write_row( int $row_id, array $job ): void {
		update_option( self::ROW_PREFIX . $row_id, $job, false );
	}

	/**
	 * Delete one queue row, under the queue lock.
	 *
	 * @param int $row_id Row id.
	 */
	private static function delete_row( int $row_id ): void {
		delete_option( self::ROW_PREFIX . $row_id );
	}

	/**
	 * An option read past any stale object-cache copy.
	 *
	 * The queue's writers run under the queue lock: a copy cached by another
	 * request before it took the lock must not be the base of the next write.
	 *
	 * @param string $name Option name.
	 * @return mixed The stored value, or false.
	 */
	private static function read_fresh_option( string $name ) {
		self::forget_cached_option( $name );

		return get_option( $name, false );
	}

	/**
	 * Drop this request's cached copy of one option, so the next get_option() reads the
	 * database ({@see Option_Lock::forget_cached()}).
	 *
	 * @param string $name Option name.
	 * @return void
	 */
	private static function forget_cached_option( string $name ): void {
		Option_Lock::forget_cached( $name );
	}

	/**
	 * Drop this request's cached copies of several options at once: the batch form of
	 * {@see forget_cached_option()}.
	 *
	 * `notoptions` is read once, only these names are taken out of it and it is written
	 * once, and only when one of them was in it; the options' own entries go in one
	 * `wp_cache_delete_multiple()` call (WP 6.0+).
	 *
	 * @param string[] $names Option names.
	 * @return void
	 */
	private static function forget_cached_options( array $names ): void {
		if ( array() === $names ) {
			return;
		}

		$not_options = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $not_options ) ) {
			$remaining = array_diff_key( $not_options, array_flip( $names ) );
			if ( count( $remaining ) !== count( $not_options ) ) {
				wp_cache_set( 'notoptions', $remaining, 'options' );
			}
		}

		wp_cache_delete_multiple( $names, 'options' );
	}

	/**
	 * Take the queue lock, waiting for a concurrent enqueue, take or erase.
	 *
	 * The plugin's own mutex ({@see Atomic}): an options-row INSERT IGNORE that
	 * exactly one concurrent request wins, with a wait of {@see LOCK_WAIT}, which
	 * outlasts {@see LOCK_TTL}.
	 *
	 * F-S32-02 — the two failures are answered apart because they mean different things.
	 * Null is contention: other requests are writing, so a caller going on could lose
	 * their writes, and it must not write. False is the database failing: a caller
	 * that appends or erases goes on exactly as it did before the lock existed, because
	 * refusing to queue a reminder or to erase a person would be a worse failure than the
	 * race. A caller for whom "not this run" costs nothing skips on both; {@see LOCK_WAIT}
	 * lists what each does.
	 *
	 * @param int|null $wait_ms Milliseconds to wait; null = {@see LOCK_WAIT}. A shorter wait
	 *                          makes null likelier, not different.
	 * @return string|false|null The token to release with; null when the lock stayed held;
	 *                           false when the database refused the mutex row.
	 */
	private static function acquire_lock( ?int $wait_ms = null ): string|false|null {
		return Atomic::attempt( self::QUEUE_LOCK, $wait_ms ?? self::$lock_wait_ms, self::LOCK_TTL );
	}

	/**
	 * Release the queue lock, if it was taken.
	 *
	 * @param string|false|null $token What acquire_lock() returned.
	 * @return void
	 */
	private static function release_lock( string|false|null $token ): void {
		if ( ! is_string( $token ) ) {
			return;
		}

		Atomic::release( self::QUEUE_LOCK, $token );
	}

	/**
	 * Claim the right to run the drain, without waiting.
	 *
	 * @return string|null The lease token, or null when another advance holds it
	 *                     (do not run).
	 */
	private static function claim_drain_lease(): ?string {
		return Atomic::acquire( self::DRAIN_LEASE_LOCK, 0, self::DRAIN_LEASE_TTL );
	}

	/**
	 * Release the drain lease.
	 *
	 * @param string $token What claim_drain_lease() returned.
	 * @return void
	 */
	private static function release_drain_lease( string $token ): void {
		Atomic::release( self::DRAIN_LEASE_LOCK, $token );
	}
}
