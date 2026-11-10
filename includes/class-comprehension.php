<?php
/**
 * Comprehension question pool — pool storage, sampling, signed quiz tokens,
 * grading, and attempts gate.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-atomic.php';

/**
 * Class Comprehension
 *
 * Manages per-document multi-choice question pools and the pre-acknowledgement
 * comprehension gate. Storage is post meta on the document; the ack record
 * carries the evidence trail (presented IDs + answers + score) via the
 * `comprehension_*` columns on `dpma_acknowledgements`.
 */
class Comprehension {

	/**
	 * Post meta key holding the question pool.
	 *
	 * Pool shape: array of question objects with stable string IDs:
	 *   [
	 *     'id'       => 'q_abc123',
	 *     'type'     => 'single_choice'|'true_false'|'multi_choice',
	 *     'question' => 'string',
	 *     'options'  => ['a','b'],        // exactly 2 for true_false, 2-6 for others
	 *     'correct'  => 0,                // option index: int for single/tf, int[] for multi
	 *   ]
	 */
	public const POOL_META_KEY = 'dpma_comprehension_pool';

	/**
	 * Post meta: question IDs a write took out of the pool, with the time they left.
	 *
	 * Lets {@see self::merge_pool()} refuse to bring a removed question back from a
	 * form that was rendered before the removal. Short-lived and capped; not data
	 * about a person.
	 */
	public const REMOVED_IDS_META_KEY = '_dpma_comprehension_removed_ids';

	/**
	 * How long a removal is remembered, in seconds (7 days).
	 */
	public const REMOVED_IDS_TTL = 604800;

	/**
	 * Most removals remembered per document; the oldest go first.
	 */
	public const REMOVED_IDS_CAP = 100;

	/** Question type constants. */
	public const TYPE_SINGLE = 'single_choice';
	public const TYPE_TF     = 'true_false';
	public const TYPE_MULTI  = 'multi_choice';

	/** Per-document toggle. */
	public const ENABLED_META_KEY = 'dpma_comprehension_enabled';

	/** Per-document show-count override (else falls back to global default). */
	public const SHOW_COUNT_META_KEY = 'dpma_comprehension_show_count';

	/** Per-document passing percent override (else falls back to global default). */
	public const PASSING_PCT_META_KEY = 'dpma_comprehension_passing_pct';

	/** Default number of questions to show per attempt. */
	public const DEFAULT_SHOW_COUNT = 3;

	/** Default passing percentage. */
	public const DEFAULT_PASSING_PCT = 80;

	/** Default attempt limit before cooldown. */
	public const DEFAULT_RETRY_LIMIT = 3;

	/** Default cooldown after final failed attempt (hours). */
	public const DEFAULT_COOLDOWN_HOURS = 24;

	/** Quiz token TTL (seconds). Issued at quiz fetch, used at ack submit. */
	public const TOKEN_TTL = 1800;

	/**
	 * Seconds a submission waits for another submission by the same user for the same document.
	 *
	 * Grading takes milliseconds, so a longer wait means a stuck or abusive holder (F-S30-01).
	 */
	private const ATTEMPT_LOCK_WAIT = 2;

	/**
	 * Seconds after which a held pool lock counts as abandoned (its saver crashed).
	 *
	 * A pool save takes milliseconds; ten seconds leaves a slow database room
	 * while keeping the wait for a crashed holder short (F-S21-04).
	 */
	private const POOL_LOCK_TTL = 10;

	/**
	 * Milliseconds a pool save waits for another save of the same document.
	 *
	 * Longer than {@see self::POOL_LOCK_TTL}, so a crashed holder's row is
	 * reclaimed within the wait and the wait ends with the lock taken: a save is
	 * serialised, never refused, because no caller can be told it did not happen.
	 */
	private const POOL_LOCK_WAIT_MS = 12000;

	/**
	 * F-S52-02 — the last pool get_pool() validated, for this request only.
	 *
	 * One slot: the document, the stored value it was derived from, and the
	 * result. It is served only while the freshly read stored value is identical
	 * (`===`) to the one it came from, so any write (save_pool(), another path,
	 * a re-stubbed test) makes the next read revalidate; no invalidation hook is
	 * needed. Never persisted: the pool holds the answers.
	 *
	 * @var array{document_id:int, raw:array, pool:array}|null
	 */
	private static ?array $pool_memo = null;

	/**
	 * Whether the comprehension gate is enabled for this document.
	 *
	 * The gate is dependent on the acknowledgement system: it has nothing
	 * to gate when the document is not requiring an acknowledgement in the
	 * first place. A document that flips ack-required off therefore
	 * silently disables comprehension too, regardless of the per-doc
	 * comprehension toggle, which keeps the admin from having to remember
	 * two switches in sync.
	 *
	 * @param int $document_id Document ID.
	 * @return bool
	 */
	public static function is_enabled_for_document( int $document_id ): bool {
		if ( $document_id <= 0 ) {
			return false;
		}
		if ( ! (bool) get_post_meta( $document_id, 'dpma_ack_required', true ) ) {
			return false;
		}
		if ( ! (bool) get_post_meta( $document_id, self::ENABLED_META_KEY, true ) ) {
			return false;
		}
		// Disabled if pool is empty — there is nothing to ask.
		$pool = self::get_pool( $document_id );
		return ! empty( $pool );
	}

	/**
	 * Number of questions to show per attempt for a document.
	 *
	 * @param int $document_id Document ID.
	 * @return int
	 */
	public static function get_show_count( int $document_id ): int {
		$per_doc = (int) get_post_meta( $document_id, self::SHOW_COUNT_META_KEY, true );
		if ( $per_doc > 0 ) {
			return $per_doc;
		}
		$global = (int) get_option( 'dpma_comprehension_show_count', self::DEFAULT_SHOW_COUNT );
		return max( 1, $global );
	}

	/**
	 * Passing percent (0-100) for a document.
	 *
	 * @param int $document_id Document ID.
	 * @return int
	 */
	public static function get_passing_pct( int $document_id ): int {
		$per_doc = (int) get_post_meta( $document_id, self::PASSING_PCT_META_KEY, true );
		if ( $per_doc > 0 ) {
			return min( 100, $per_doc );
		}
		$global = (int) get_option( 'dpma_comprehension_passing_pct', self::DEFAULT_PASSING_PCT );
		return max( 1, min( 100, $global ) );
	}

	/**
	 * Site-wide attempt limit before cooldown.
	 *
	 * @return int
	 */
	public static function get_retry_limit(): int {
		$val = (int) get_option( 'dpma_comprehension_retry_limit', self::DEFAULT_RETRY_LIMIT );
		return max( 1, $val );
	}

	/**
	 * Site-wide cooldown after final failed attempt (hours).
	 *
	 * @return int
	 */
	public static function get_cooldown_hours(): int {
		$val = (int) get_option( 'dpma_comprehension_cooldown_hours', self::DEFAULT_COOLDOWN_HOURS );
		return max( 1, $val );
	}

	/**
	 * Read and normalise the pool. Drops malformed entries silently —
	 * authors can tell from the meta box that fewer questions are listed.
	 *
	 * @param int $document_id Document ID.
	 * @return array<int,array{id:string,type:string,question:string,options:string[],correct:int|int[]}>
	 */
	public static function get_pool( int $document_id ): array {
		$raw = get_post_meta( $document_id, self::POOL_META_KEY, true );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		if ( null !== self::$pool_memo && $document_id === self::$pool_memo['document_id'] && $raw === self::$pool_memo['raw'] ) {
			return self::$pool_memo['pool'];
		}

		$out  = array();
		$seen = array();
		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			// The stored ID is returned verbatim: graded attempts reference it, so a
			// read must never rewrite it (sanitize_question() normalises IDs for the
			// save path). An entry without one is unusable and dropped.
			$id = is_scalar( $entry['id'] ?? null ) ? (string) $entry['id'] : '';
			if ( '' === $id ) {
				continue;
			}

			// One schema for read and save (OOS-02): type, 2–6 options (True/False
			// exactly 2), int|int[] answers. Stored data is already sanitised, so the
			// read path validates only — see question_shape() / sanitize_question().
			$clean = self::question_shape( $entry );
			if ( null === $clean ) {
				continue;
			}

			// A stored pool can already hold a repeated ID (written before save_pool()
			// kept them unique). Grading keys on the ID, so only the first is served.
			if ( isset( $seen[ $id ] ) ) {
				continue;
			}
			$seen[ $id ] = true;

			$clean['id'] = $id;
			$out[]       = $clean;
		}

		self::$pool_memo = array(
			'document_id' => $document_id,
			'raw'         => $raw,
			'pool'        => $out,
		);
		return $out;
	}


	/**
	 * Persist the pool. Sanitises every entry; drops malformed ones. Caller is
	 * responsible for the capability + nonce check.
	 *
	 * Without `$known_ids` this is a full overwrite. With it, the write is a merge
	 * (see {@see self::merge_pool()}): the form that posted the pool was rendered
	 * at some earlier moment, and a question another editor saved since (a second
	 * tab or a second editor) must not be deleted just because the stale form did
	 * not list it.
	 *
	 * An entry that fails the schema is not saved. When it names a question the
	 * stored pool holds (an edit that left a blank option, say), the stored
	 * question is kept in its place: without that, the merge read the missing ID
	 * as a deletion and tombstoned the saved question (F-S4-04). Callers report
	 * what was not saved through {@see self::invalid_entries()}.
	 *
	 * The read, merge and write run while holding the document's pool lock
	 * (F-S21-04): two overlapping saves (two editors, or an editor and
	 * another writer) each read the pool, and the later write dropped what the
	 * earlier one had added. A second save now waits for the first and reads
	 * what it wrote. The wait is bounded and outlasts the lock's TTL, so it ends
	 * with the lock taken; should it still not be had, the save runs anyway, as
	 * it did before the lock, rather than be lost unreported.
	 *
	 * @param int        $document_id Document ID.
	 * @param array      $raw_pool    Raw pool from the editor; entries take the shape
	 *                                documented on {@see self::sanitize_question()}.
	 * @param array|null $known_ids   IDs of the questions the posting form was rendered
	 *                                with; null = the caller has no such list (overwrite).
	 *                                Used only to tell a deletion from a question the
	 *                                form never saw.
	 * @return array Cleaned pool actually written.
	 */
	public static function save_pool( int $document_id, array $raw_pool, ?array $known_ids = null ): array {
		$written = array();
		$save    = static function () use ( $document_id, $raw_pool, $known_ids, &$written ): void {
			$written = self::write_pool( $document_id, $raw_pool, $known_ids );
		};

		if ( ! Atomic::locked( 'comprehension_pool|' . $document_id, $save, self::POOL_LOCK_WAIT_MS, self::POOL_LOCK_TTL ) ) {
			$save();
		}

		return $written;
	}

	/**
	 * The body of {@see self::save_pool()}: read, merge, write. Call it only
	 * while holding the document's pool lock.
	 *
	 * @param int        $document_id Document ID.
	 * @param array      $raw_pool    Raw pool from the editor.
	 * @param array|null $known_ids   IDs the posting form was rendered with, or null.
	 * @return array Cleaned pool actually written.
	 */
	private static function write_pool( int $document_id, array $raw_pool, ?array $known_ids ): array {
		// Read what the previous lock holder wrote, not a copy of the meta primed
		// earlier in this request: without a persistent object cache the runtime
		// cache keeps the value it loaded, and the merge would run on it.
		wp_cache_delete( $document_id, 'post_meta' );

		$cleaned = array();
		$seen    = array();
		$stored  = self::get_pool( $document_id );

		$stored_by_id = array();
		foreach ( $stored as $stored_question ) {
			$stored_by_id[ (string) $stored_question['id'] ] = $stored_question;
		}

		foreach ( $raw_pool as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$question = self::sanitize_question( $entry );
			if ( null === $question ) {
				// Rejected. A rejected edit of a saved question keeps the saved one,
				// once; a rejected new entry has nothing to keep.
				$posted_id = is_scalar( $entry['id'] ?? null ) ? sanitize_key( (string) $entry['id'] ) : '';
				if ( '' !== $posted_id && isset( $stored_by_id[ $posted_id ] ) && ! isset( $seen[ $posted_id ] ) ) {
					$seen[ $posted_id ] = true;
					$cleaned[]          = $stored_by_id[ $posted_id ];
				}
				continue;
			}

			// F-S15-04: an ID names one question. grade() indexes the pool by ID, so a
			// repeated one made the later entry answer for both. Client-supplied IDs are
			// accepted here (a stale form posts the ones it was rendered with), which makes
			// this the one chokepoint that can keep them unique: the first entry keeps its
			// ID, a later entry sharing it is re-keyed.
			while ( '' === $question['id'] || isset( $seen[ $question['id'] ] ) ) {
				$question['id'] = self::generate_question_id();
			}
			$seen[ $question['id'] ] = true;

			$cleaned[] = $question;
		}

		$removed = self::get_removed_ids( $document_id );

		if ( null !== $known_ids ) {
			$cleaned = self::merge_pool( $stored, $cleaned, $known_ids, array_map( 'strval', array_keys( $removed ) ) );
		}

		// update_post_meta() unslashes its value: slash the pool so a backslash in a
		// question or an option (`C:\Policies\x`) is stored as typed.
		update_post_meta( $document_id, self::POOL_META_KEY, wp_slash( $cleaned ) );
		self::record_removed_ids( $document_id, $removed, $stored, $cleaned );
		return $cleaned;
	}

	/**
	 * The entries of a raw pool that the question schema rejects — the ones
	 * save_pool() does not save as posted.
	 *
	 * Pure: the same {@see self::sanitize_question()} test save_pool() applies,
	 * so a caller can tell the editor what was not saved. A rejected entry whose
	 * `id` names a stored question kept that stored version (save_pool()); one
	 * without was not saved at all.
	 *
	 * @param array $raw_pool Raw pool as posted (the shape save_pool() takes).
	 * @return array<int, array{index:int,id:string}> 0-based position in `$raw_pool`
	 *         and the sanitised posted ID ('' for a new entry), in posted order.
	 */
	public static function invalid_entries( array $raw_pool ): array {
		$invalid = array();
		foreach ( array_values( $raw_pool ) as $position => $entry ) {
			// A blank new entry (the classic box's spare no-JS row, or an added row
			// left empty) is not a question anyone tried to write: save_pool() drops
			// it, and it is not reported as one that was not saved.
			if ( is_array( $entry ) && ! self::is_blank_entry( $entry ) && null === self::sanitize_question( $entry ) ) {
				$invalid[] = array(
					'index' => (int) $position,
					'id'    => is_scalar( $entry['id'] ?? null ) ? sanitize_key( (string) $entry['id'] ) : '',
				);
			}
		}
		return $invalid;
	}

	/**
	 * Whether a posted entry is a blank NEW question: no ID, no question text,
	 * no option text. Its type and correct-answer inputs are ignored — a form
	 * row posts defaults for both before anyone types into it.
	 *
	 * @param array $entry Raw question entry.
	 * @return bool
	 */
	private static function is_blank_entry( array $entry ): bool {
		if ( is_scalar( $entry['id'] ?? null ) && '' !== sanitize_key( (string) $entry['id'] ) ) {
			return false;
		}
		if ( is_scalar( $entry['question'] ?? null ) && '' !== trim( (string) $entry['question'] ) ) {
			return false;
		}
		$options = isset( $entry['options'] ) && is_array( $entry['options'] ) ? $entry['options'] : array();
		foreach ( $options as $option ) {
			if ( is_scalar( $option ) && '' !== trim( (string) $option ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Apply the classic quiz box's no-JS removal checkboxes to a posted pool.
	 *
	 * Without JavaScript the box's Remove buttons do nothing, so each saved
	 * question carries a "Remove question N" checkbox (`remove` = '1') and each
	 * of its visible options a "Remove option N" checkbox (`remove_options[]` =
	 * the option's slot). This resolves both before the pool is saved:
	 *
	 *  - A ticked question is left out. The form rendered its ID (known_ids), so
	 *    save_pool()'s merge reads the missing ID as a deletion — the same path a
	 *    question the JS Remove button took out of the form follows.
	 *  - Ticked options are left out and the survivors closed up. The correct
	 *    answer is a slot, so it is re-pointed at its option's new position;
	 *    a correct answer whose option was removed is dropped, and a question left
	 *    with no correct answer is rejected by the schema (its saved version is
	 *    kept and the editor is told), never saved pointing at the wrong option.
	 *
	 * Pure. Neither key is part of the question schema; both are removed from
	 * every entry returned.
	 *
	 * @param array $raw_pool Raw pool as posted (the shape save_pool() takes).
	 * @return array The pool to save, in posted order.
	 */
	public static function apply_form_removals( array $raw_pool ): array {
		$out = array();
		foreach ( $raw_pool as $key => $entry ) {
			if ( ! is_array( $entry ) ) {
				$out[ $key ] = $entry;
				continue;
			}
			if ( is_scalar( $entry['remove'] ?? null ) && '1' === (string) $entry['remove'] ) {
				continue;
			}

			$drop = array();
			if ( isset( $entry['remove_options'] ) && is_array( $entry['remove_options'] ) ) {
				foreach ( $entry['remove_options'] as $slot ) {
					$slot = is_scalar( $slot ) && ! is_bool( $slot ) ? filter_var( $slot, FILTER_VALIDATE_INT ) : false;
					if ( false !== $slot ) {
						$drop[ (int) $slot ] = true;
					}
				}
			}
			unset( $entry['remove'], $entry['remove_options'] );

			if ( array() !== $drop && isset( $entry['options'] ) && is_array( $entry['options'] ) ) {
				$entry = self::without_option_slots( $entry, $drop );
			}
			$out[ $key ] = $entry;
		}
		return $out;
	}

	/**
	 * Remove option slots from a posted entry, re-pointing its correct answer(s).
	 *
	 * @param array            $entry Raw question entry with an `options` array keyed by slot.
	 * @param array<int, true> $drop  Slots to remove.
	 * @return array The entry with contiguous options and re-pointed `correct`.
	 */
	private static function without_option_slots( array $entry, array $drop ): array {
		$options  = array();
		$position = array();
		foreach ( $entry['options'] as $slot => $text ) {
			$slot = filter_var( $slot, FILTER_VALIDATE_INT );
			if ( false !== $slot && isset( $drop[ (int) $slot ] ) ) {
				continue;
			}
			if ( false !== $slot ) {
				$position[ (int) $slot ] = count( $options );
			}
			$options[] = $text;
		}
		$entry['options'] = $options;

		if ( ! array_key_exists( 'correct', $entry ) ) {
			return $entry;
		}
		$was_list = is_array( $entry['correct'] );
		$correct  = array();
		foreach ( (array) $entry['correct'] as $slot ) {
			$slot = is_scalar( $slot ) && ! is_bool( $slot ) ? filter_var( $slot, FILTER_VALIDATE_INT ) : false;
			if ( false !== $slot && isset( $position[ (int) $slot ] ) ) {
				$correct[] = $position[ (int) $slot ];
			}
		}
		if ( $was_list ) {
			$entry['correct'] = $correct;
		} else {
			// -1 is out of range for every question, so the schema rejects it.
			$entry['correct'] = array() === $correct ? -1 : $correct[0];
		}
		return $entry;
	}

	/**
	 * FREE-L11 — THE writer of a document's quiz settings: the enabled toggle,
	 * the per-document question count and pass mark, and the pool.
	 *
	 * Both editors write through it — the classic box's POST
	 * (Meta_Fields::save_comprehension_settings()) and the block editor's
	 * `dpma_comprehension` REST field — so the rules cannot drift between them:
	 * a count or pass mark of 0 means "use the site default" (its meta is
	 * deleted), the count is capped at 20 and the pass mark at 100, and the pool
	 * is saved by save_pool() (a merge, with tombstones, when `known_ids` is
	 * given — P09-02). Caller is responsible for the capability + nonce check.
	 *
	 * @param int                  $document_id Document ID.
	 * @param array<string, mixed> $input       `enabled` (bool), `show_count` (int),
	 *                                          `passing_pct` (int), `pool` (raw
	 *                                          questions, see sanitize_question()),
	 *                                          `known_ids` (string[]|null: the IDs
	 *                                          the editor was rendered with; null =
	 *                                          overwrite).
	 * @return array Cleaned pool actually written.
	 */
	public static function save_settings( int $document_id, array $input ): array {
		update_post_meta( $document_id, self::ENABLED_META_KEY, empty( $input['enabled'] ) ? 0 : 1 );

		$show_count = is_scalar( $input['show_count'] ?? null ) ? absint( $input['show_count'] ) : 0;
		if ( $show_count > 0 ) {
			update_post_meta( $document_id, self::SHOW_COUNT_META_KEY, min( 20, $show_count ) );
		} else {
			delete_post_meta( $document_id, self::SHOW_COUNT_META_KEY );
		}

		$passing = is_scalar( $input['passing_pct'] ?? null ) ? absint( $input['passing_pct'] ) : 0;
		if ( $passing > 0 ) {
			update_post_meta( $document_id, self::PASSING_PCT_META_KEY, min( 100, $passing ) );
		} else {
			delete_post_meta( $document_id, self::PASSING_PCT_META_KEY );
		}

		$known_ids = null;
		if ( isset( $input['known_ids'] ) && is_array( $input['known_ids'] ) ) {
			$known_ids = array();
			foreach ( $input['known_ids'] as $known_id ) {
				$known_id = is_scalar( $known_id ) ? sanitize_key( (string) $known_id ) : '';
				if ( '' !== $known_id ) {
					$known_ids[] = $known_id;
				}
			}
		}

		return self::save_pool( $document_id, is_array( $input['pool'] ?? null ) ? $input['pool'] : array(), $known_ids );
	}

	/**
	 * The stored pool as it may be written: every entry sanitised and passed
	 * through the question schema.
	 *
	 * The pool key's registered sanitize_callback, so every writer (save_pool(),
	 * import, duplicator, WP-CLI, REST meta, any other writer) stores what get_pool()
	 * and the graders read. Each entry runs through {@see self::sanitize_question()}: text
	 * is stripped of markup and the ID is a sanitize_key() value, the form the
	 * readers match on. The pass is idempotent, so save_pool()'s output is
	 * unchanged. An ID that is empty after sanitising, or repeats an earlier
	 * entry's, is re-keyed; every other ID is kept because graded attempts
	 * reference it.
	 *
	 * @param mixed $value Value being stored.
	 * @return array<int, array>
	 */
	public static function sanitize_stored_pool( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$out  = array();
		$seen = array();
		foreach ( $value as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}
			$clean = self::sanitize_question( $entry );
			if ( null === $clean ) {
				continue;
			}
			while ( '' === $clean['id'] || isset( $seen[ $clean['id'] ] ) ) {
				$clean['id'] = self::generate_question_id();
			}
			$seen[ $clean['id'] ] = true;
			$out[]                = $clean;
		}
		return $out;
	}

	/**
	 * The IDs recently taken out of a document's pool, with the time each left.
	 *
	 * Entries older than {@see self::REMOVED_IDS_TTL} are not returned.
	 *
	 * @param int $document_id Document ID.
	 * @return array<string,int> Question ID => Unix time it was removed.
	 */
	private static function get_removed_ids( int $document_id ): array {
		$raw = get_post_meta( $document_id, self::REMOVED_IDS_META_KEY, true );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$oldest = time() - self::REMOVED_IDS_TTL;
		$out    = array();
		foreach ( $raw as $id => $removed_at ) {
			if ( (int) $removed_at >= $oldest ) {
				$out[ (string) $id ] = (int) $removed_at;
			}
		}
		return $out;
	}

	/**
	 * Remember what a pool write removed, and forget what it put back.
	 *
	 * A stored ID that is not in the written pool was removed by this write, by
	 * the form or by another writer alike. An ID that IS in the written pool is
	 * live again (a restore), so it must not stay on the list.
	 *
	 * @param int               $document_id Document ID.
	 * @param array<string,int> $before      The list as read before the write (expired entries already dropped).
	 * @param array<int,array>  $stored      The pool before the write.
	 * @param array<int,array>  $written     The pool just written.
	 * @return void
	 */
	private static function record_removed_ids( int $document_id, array $before, array $stored, array $written ): void {
		$live = array();
		foreach ( $written as $question ) {
			$live[ (string) ( $question['id'] ?? '' ) ] = true;
		}

		$after = $before;
		$now   = time();
		foreach ( $stored as $question ) {
			$id = (string) ( $question['id'] ?? '' );
			if ( '' !== $id && ! isset( $live[ $id ] ) ) {
				$after[ $id ] = $now;
			}
		}
		foreach ( array_keys( $after ) as $id ) {
			if ( isset( $live[ (string) $id ] ) ) {
				unset( $after[ $id ] );
			}
		}

		if ( count( $after ) > self::REMOVED_IDS_CAP ) {
			arsort( $after );
			$after = array_slice( $after, 0, self::REMOVED_IDS_CAP, true );
		}

		// Compare with what is stored, not with the pruned read: an expired entry
		// still sitting in the meta is dropped by the first write after it expires.
		$current = get_post_meta( $document_id, self::REMOVED_IDS_META_KEY, true );
		$current = is_array( $current ) ? $current : array();
		if ( $after === $current ) {
			return;
		}
		if ( array() === $after ) {
			delete_post_meta( $document_id, self::REMOVED_IDS_META_KEY );
			return;
		}
		update_post_meta( $document_id, self::REMOVED_IDS_META_KEY, $after );
	}

	/**
	 * Merge a form's pool with the stored one without losing what the form never saw.
	 *
	 * A question in the stored pool survives when the form did not render it
	 * (its ID is not in `$known_ids`) and did not post it: it was added after the
	 * page loaded. A question the form DID render but did not post was deleted by
	 * the user, and goes. Every posted question is kept as posted, in the posted
	 * order; the survivors follow it.
	 *
	 * `$known_ids` comes from the request, so it is trusted for nothing but this
	 * distinction: it cannot add, change or select a question, only keep a stored
	 * one from being removed.
	 *
	 * `$removed_ids` is the opposite guard, and comes from the server (the
	 * recently-removed list save_pool() keeps): a posted question whose ID is on it
	 * was removed after the form was rendered, so the stale form must not put it
	 * back.
	 *
	 * @param array<int,array> $stored      The stored pool (get_pool()).
	 * @param array<int,array> $submitted   The sanitised posted pool, every entry with an id.
	 * @param array            $known_ids   IDs the form was rendered with (any values; cleaned here).
	 * @param array            $removed_ids IDs removed since the form was rendered (any values; non-scalars ignored).
	 * @return array<int,array>
	 */
	public static function merge_pool( array $stored, array $submitted, array $known_ids, array $removed_ids = array() ): array {
		$gone = array();
		foreach ( $removed_ids as $id ) {
			if ( is_scalar( $id ) && '' !== (string) $id ) {
				$gone[ (string) $id ] = true;
			}
		}
		if ( array() !== $gone ) {
			$submitted = array_values(
				array_filter(
					$submitted,
					static function ( $question ) use ( $gone ): bool {
						return ! isset( $gone[ (string) ( $question['id'] ?? '' ) ] );
					}
				)
			);
		}

		$known = array();
		foreach ( $known_ids as $id ) {
			if ( ! is_scalar( $id ) ) {
				continue;
			}
			$id = sanitize_key( (string) $id );
			if ( '' !== $id ) {
				$known[ $id ] = true;
			}
		}

		$posted = array();
		foreach ( $submitted as $question ) {
			$posted[ (string) ( $question['id'] ?? '' ) ] = true;
		}

		$merged = $submitted;
		foreach ( $stored as $question ) {
			$id = (string) ( $question['id'] ?? '' );
			if ( '' === $id || isset( $known[ $id ] ) || isset( $posted[ $id ] ) ) {
				continue;
			}
			$merged[] = $question;
		}

		return $merged;
	}

	/**
	 * Validate and sanitise ONE question entry — the single definition of the
	 * question schema. save_pool() uses it for the live pool, and anything else
	 * that stores questions should reuse it, so they can never disagree about
	 * what a valid question is.
	 *
	 * Schema:
	 *  - `type`     single_choice | true_false | multi_choice (unknown or missing
	 *               falls back to single_choice).
	 *  - `question` non-empty text.
	 *  - `options`  2-6 non-empty strings; exactly 2 for true_false. Trailing
	 *               empty slots are stripped before counting; an empty slot
	 *               before the last filled one invalidates the entry.
	 *  - `correct`  int option index for single_choice / true_false; int[] of
	 *               option indexes (at least one in range) for multi_choice.
	 *  - `id`       sanitised key, or '' when the entry carries none — the
	 *               caller decides whether to mint one.
	 *
	 * @param array $entry Raw question entry.
	 * @return array{id:string,type:string,question:string,options:string[],correct:int|int[]}|null
	 *         The cleaned entry, or null when it is not a valid question.
	 */
	public static function sanitize_question( array $entry ): ?array {
		// Sanitise the free text, then apply the one shape/validity rule set.
		// A non-scalar value is empty, never cast (F-S21-03): `(string)` turned a
		// nested array into the text "Array" (with a warning), which then passed the
		// non-empty checks and was saved as a question or option.
		$entry['question'] = is_scalar( $entry['question'] ?? null ) ? sanitize_textarea_field( (string) $entry['question'] ) : '';
		if ( isset( $entry['options'] ) && is_array( $entry['options'] ) ) {
			$entry['options'] = array_map(
				static function ( $opt ): string {
					return is_scalar( $opt ) ? sanitize_text_field( (string) $opt ) : '';
				},
				array_values( $entry['options'] )
			);
		}

		$question = self::question_shape( $entry );
		if ( null === $question ) {
			return null;
		}

		$question['id'] = is_scalar( $entry['id'] ?? null ) ? sanitize_key( (string) $entry['id'] ) : '';
		return $question;
	}

	/**
	 * The question schema itself — pure, no text sanitising (OOS-02).
	 *
	 * Shared by sanitize_question() (save path: sanitise, then validate) and
	 * get_pool() (read path: stored data is already sanitised, so only validate).
	 * Rules: type single_choice | true_false | multi_choice (default single);
	 * non-empty question; trailing empty option slots stripped; True/False exactly
	 * 2 options, others 2–6, none empty; `correct` an in-range int (single/TF) or a
	 * non-empty int[] (multi). A non-scalar question, option or id counts as empty
	 * (never cast to "Array"), so a non-scalar option rejects the question rather
	 * than being skipped, which would shift the indexes `correct` points at.
	 *
	 * @param array $entry Raw question entry.
	 * @return array{id:string,type:string,question:string,options:string[],correct:int|int[]}|null
	 */
	private static function question_shape( array $entry ): ?array {
		$valid_types = array( self::TYPE_SINGLE, self::TYPE_TF, self::TYPE_MULTI );

		$question = is_scalar( $entry['question'] ?? null ) ? (string) $entry['question'] : '';
		if ( '' === trim( $question ) ) {
			return null;
		}

		$type = isset( $entry['type'] ) && in_array( $entry['type'], $valid_types, true )
			? $entry['type']
			: self::TYPE_SINGLE;

		$options = isset( $entry['options'] ) && is_array( $entry['options'] )
			? array_map(
				static function ( $opt ): string {
					return is_scalar( $opt ) ? (string) $opt : '';
				},
				array_values( $entry['options'] )
			)
			: array();

		// Strip trailing empty slots — the admin metabox renders up to 6 slots
		// but only fills as many as the question has. Hidden slots submit as
		// empty strings and must be removed before count/validation.
		while ( ! empty( $options ) && '' === trim( (string) end( $options ) ) ) {
			array_pop( $options );
		}

		// Option count per type.
		$opt_count = count( $options );
		if ( self::TYPE_TF === $type && 2 !== $opt_count ) {
			return null;
		}
		if ( self::TYPE_TF !== $type && ( $opt_count < 2 || $opt_count > 6 ) ) {
			return null;
		}
		foreach ( $options as $opt ) {
			if ( '' === trim( $opt ) ) {
				return null;
			}
		}

		// Correct answer per type.
		if ( self::TYPE_MULTI === $type ) {
			$raw_correct = isset( $entry['correct'] ) && is_array( $entry['correct'] )
				? $entry['correct']
				: ( isset( $entry['correct'] ) ? array( $entry['correct'] ) : array() );
			// Validate, do not coerce: absint() turned a malformed -1 into a valid but
			// WRONG index 1, and a repeated index ([0,0]) passed here and then could
			// never match grade()'s exact-set comparison, so a user who picked option 0
			// could never answer the question correctly. A malformed index (not a whole
			// number, or negative) rejects the question; an index past the last option is
			// dropped as before (options can be trimmed after the key was set); each
			// remaining index is kept once.
			$correct = array();
			foreach ( $raw_correct as $candidate ) {
				$index = is_bool( $candidate ) ? false : filter_var( $candidate, FILTER_VALIDATE_INT );
				if ( false === $index || $index < 0 ) {
					return null;
				}
				if ( $index < $opt_count ) {
					$correct[ $index ] = $index;
				}
			}
			$correct = array_values( $correct );
			if ( empty( $correct ) ) {
				return null;
			}
		} else {
			// Validate, do not coerce, as the multi branch does (F-S21-02): `(int)` read
			// '1abc' as 1 and 'abc', '' or false as 0, saving an answer key the editor
			// never chose. A value that is not a whole number rejects the question.
			$candidate = $entry['correct'] ?? null;
			if ( is_array( $candidate ) ) {
				$candidate = reset( $candidate );
			}
			$correct = ( null === $candidate || is_bool( $candidate ) || ! is_scalar( $candidate ) )
				? false
				: filter_var( $candidate, FILTER_VALIDATE_INT );
			if ( false === $correct || $correct < 0 || $correct >= $opt_count ) {
				return null;
			}
		}

		return array(
			'id'       => is_scalar( $entry['id'] ?? null ) ? (string) $entry['id'] : '',
			'type'     => $type,
			'question' => $question,
			'options'  => $options,
			'correct'  => $correct,
		);
	}


	/**
	 * Generate a stable, opaque question identifier.
	 *
	 * @return string
	 */
	public static function generate_question_id(): string {
		return 'q_' . substr( md5( wp_generate_password( 12, false ) . microtime( true ) ), 0, 12 );
	}

	/**
	 * Sample N questions from the pool for an attempt. Returns the
	 * client-safe shape (no correct-answer index).
	 *
	 * With a user the subset is deterministic per attempt (F-S44-03): the pool is
	 * ranked by an HMAC of (user, document, version, failed attempts so far,
	 * question ID) under the site's auth salt and the first N are served. Issuing
	 * is stateless and unthrottled, so a random draw let a reader reload until a
	 * favourable subset came up, or harvest the whole pool before a graded
	 * attempt. Now a reload returns the same questions, and a new subset comes
	 * only after a graded failure, which already counts toward the cooldown. A
	 * pool no larger than the show count is unaffected. Without a user (no one to
	 * bind the draw to) the draw is random as before.
	 *
	 * @param int    $document_id Document ID.
	 * @param int    $user_id     User the quiz is issued to; 0 = random draw.
	 * @param string $version     Document version the quiz is issued for.
	 * @return array{quiz:array<int,array{id:string,type:string,question:string,options:string[]}>,question_ids:string[]}
	 */
	public static function sample_quiz( int $document_id, int $user_id = 0, string $version = '' ): array {
		$pool = self::get_pool( $document_id );
		if ( empty( $pool ) ) {
			return array(
				'quiz'         => array(),
				'question_ids' => array(),
			);
		}

		$show_count = min( count( $pool ), self::get_show_count( $document_id ) );
		$indices    = array_keys( $pool );
		if ( $user_id > 0 ) {
			$failed = self::get_failed_attempts( $user_id, $document_id );
			$key    = wp_salt( 'auth' );
			$rank   = array();
			foreach ( $indices as $i ) {
				$rank[ $i ] = hash_hmac( 'sha256', implode( '|', array( 'dpma-compq-pick', $user_id, $document_id, $version, $failed, $pool[ $i ]['id'] ) ), $key );
			}
			usort(
				$indices,
				static fn( int $a, int $b ): int => strcmp( $rank[ $a ], $rank[ $b ] )
			);
		} else {
			shuffle( $indices );
		}
		$picked = array_slice( $indices, 0, $show_count );

		$quiz         = array();
		$question_ids = array();
		foreach ( $picked as $i ) {
			$q              = $pool[ $i ];
			$question_ids[] = $q['id'];
			$quiz[]         = array(
				'id'       => $q['id'],
				'type'     => $q['type'] ?? self::TYPE_SINGLE,
				'question' => $q['question'],
				'options'  => $q['options'],
			);
		}

		return array(
			'quiz'         => $quiz,
			'question_ids' => $question_ids,
		);
	}

	/**
	 * Mint a signed quiz token binding the user, document, version, and
	 * the picked question IDs together. The ack handler verifies this on
	 * submission so a user can't substitute a different/easier question
	 * set than the one the server actually issued for this attempt.
	 *
	 * Token shape: "{expires}.{hex_hmac}" — the question IDs and metadata
	 * are sent alongside in the AJAX payload; the HMAC binds them.
	 *
	 * @param int      $user_id      User ID.
	 * @param int      $document_id  Document ID.
	 * @param string   $version      Document version at issue time.
	 * @param string[] $question_ids Picked question IDs.
	 * @return string Token ({expires}.{hex_hmac}).
	 */
	public static function mint_token( int $user_id, int $document_id, string $version, array $question_ids ): string {
		$expires = time() + self::TOKEN_TTL;
		$payload = self::token_payload( $user_id, $document_id, $version, $question_ids, $expires );
		return $expires . '.' . hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	}

	/**
	 * Verify a quiz token previously minted by mint_token().
	 *
	 * @param string   $token        Token string.
	 * @param int      $user_id      User ID.
	 * @param int      $document_id  Document ID.
	 * @param string   $version      Document version.
	 * @param string[] $question_ids Question IDs claimed by the client.
	 * @return bool True on a fresh, well-formed match.
	 */
	public static function verify_token( string $token, int $user_id, int $document_id, string $version, array $question_ids ): bool {
		if ( '' === $token || false === strpos( $token, '.' ) ) {
			return false;
		}
		[ $expires_raw, $sig ] = explode( '.', $token, 2 );
		$expires               = (int) $expires_raw;
		if ( $expires < time() ) {
			return false;
		}
		$payload  = self::token_payload( $user_id, $document_id, $version, $question_ids, $expires );
		$expected = hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
		return hash_equals( $expected, $sig );
	}

	/**
	 * Canonical payload string used to derive the HMAC. Question IDs are
	 * sorted so the order on the wire doesn't matter.
	 *
	 * @param int      $user_id      User ID.
	 * @param int      $document_id  Document ID.
	 * @param string   $version      Document version.
	 * @param string[] $question_ids Question IDs.
	 * @param int      $expires      Token expiry (unix).
	 * @return string
	 */
	private static function token_payload( int $user_id, int $document_id, string $version, array $question_ids, int $expires ): string {
		$ids = array_map( 'strval', $question_ids );
		sort( $ids );
		return wp_json_encode(
			array(
				// F-S15-03: purpose label. wp_salt( 'auth' ) keys several unrelated HMACs, so
				// the signed payload names what it is for (as the read-time token does).
				'p'   => 'dpma-compq',
				'u'   => $user_id,
				'd'   => $document_id,
				'v'   => $version,
				'q'   => $ids,
				'exp' => $expires,
			)
		);
	}

	/**
	 * The option index a submitted answer names, or -1 when it names none.
	 *
	 * Validates; it does not coerce. `(int) ''` and `(int) 'abc'` are 0, which is
	 * a real option, so a blank or junk answer was scored as the first option and
	 * recorded as having been picked (F-S19-07). Only a whole number of 0 or more
	 * (an int, or the decimal string the form posts) is an index. Booleans,
	 * arrays, null, floats and negatives are not.
	 *
	 * @param mixed $raw Submitted answer for a single-choice or true/false question.
	 * @return int The index (>= 0), or -1.
	 */
	public static function answer_index( $raw ): int {
		if ( ! is_int( $raw ) && ! is_string( $raw ) ) {
			return -1;
		}

		$index = filter_var( $raw, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
		return false === $index ? -1 : $index;
	}

	/**
	 * The option indices a multi-choice answer names: each valid one, in the
	 * order given. A malformed entry is dropped (see {@see self::answer_index()}),
	 * never turned into another index; a non-array answer names none.
	 *
	 * @param mixed $raw Submitted answer for a multi-choice question.
	 * @return int[]
	 */
	public static function answer_indices( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		return array_values(
			array_filter(
				array_map( array( self::class, 'answer_index' ), $raw ),
				static fn( int $index ): bool => $index >= 0
			)
		);
	}

	/**
	 * Grade a set of answers against the pool. Returns the per-question
	 * detail (for the ack record evidence trail) and an overall score.
	 *
	 * Answers shape on input: array keyed by question_id with the user's
	 * picked option index (0..5), or for a multi_choice question the list of
	 * picked indices. Missing or invalid answers count wrong: a blank or
	 * non-numeric answer is recorded as -1 (no pick), never as option 0, and a
	 * malformed multi_choice entry is dropped ({@see self::answer_index()}).
	 *
	 * @param int                     $document_id  Document ID.
	 * @param string[]                $question_ids Picked question IDs (issued by mint_token).
	 * @param array<string,int|int[]> $answers      User answers keyed by question_id.
	 * @return array{
	 *     correct_count:int,
	 *     total:int,
	 *     score_pct:int,
	 *     passed:bool,
	 *     details:array<int,array{id:string,type:string,picked:int|int[],correct:int|int[],is_correct:bool}>
	 * }
	 */
	public static function grade( int $document_id, array $question_ids, array $answers ): array {
		$pool  = self::get_pool( $document_id );
		$by_id = array();
		foreach ( $pool as $q ) {
			$by_id[ $q['id'] ] = $q;
		}

		$total   = count( $question_ids );
		$correct = 0;
		$details = array();

		foreach ( $question_ids as $qid ) {
			$q_def  = $by_id[ $qid ] ?? null;
			$q_type = isset( $q_def['type'] ) ? $q_def['type'] : self::TYPE_SINGLE;

			if ( self::TYPE_MULTI === $q_type ) {
				// Multi-choice: user must select exactly the right set.
				// Each option counts once: a repeated index is not a different answer.
				$user_picks  = array_values( array_unique( self::answer_indices( $answers[ $qid ] ?? null ) ) );
				$correct_arr = isset( $q_def['correct'] ) && is_array( $q_def['correct'] )
					? array_map( 'intval', $q_def['correct'] )
					: array();
				sort( $user_picks );
				sort( $correct_arr );
				// A malformed question with an empty correct-set must never be
				// auto-passed by a user who also selects nothing — guard with an
				// explicit count check (clearer than empty(), and resolves
				// PHPStan empty.variable on a known-array value).
				$is_correct = ( $user_picks === $correct_arr && count( $correct_arr ) > 0 );
				if ( $is_correct ) {
					++$correct;
				}
				$details[] = array(
					'id'         => $qid,
					'type'       => $q_type,
					'picked'     => $user_picks,
					'correct'    => $correct_arr,
					'is_correct' => $is_correct,
				);
			} else {
				$picked      = self::answer_index( $answers[ $qid ] ?? null );
				$correct_idx = isset( $q_def['correct'] ) && ! is_array( $q_def['correct'] )
					? (int) $q_def['correct']
					: -1;
				$is_correct  = ( $picked === $correct_idx && $correct_idx >= 0 );
				if ( $is_correct ) {
					++$correct;
				}
				$details[] = array(
					'id'         => $qid,
					'type'       => $q_type,
					'picked'     => $picked,
					'correct'    => $correct_idx,
					'is_correct' => $is_correct,
				);
			}
		}

		// The pass gate is judged on the counts, never on a rounded score: 6 of 7
		// (85.71%) must not pass an 86% mark. The recorded score floors, so it can
		// never read at or above a mark the attempt did not reach.
		$score_pct = $total > 0 ? intdiv( $correct * 100, $total ) : 0;
		$passed    = $total > 0 && $correct * 100 >= self::get_passing_pct( $document_id ) * $total;

		return array(
			'correct_count' => $correct,
			'total'         => $total,
			'score_pct'     => $score_pct,
			'passed'        => $passed,
			'details'       => $details,
		);
	}

	/**
	 * Format the comprehension score for display in admin/audit surfaces.
	 *
	 * Returns one of:
	 *  - `'—'` when the ack pre-dates G8 or the document had no quiz at
	 *    the time of acknowledgement (score column is NULL).
	 *  - `'100% (3/3)'` when a score and question list are both present.
	 *  - `'100%'` when the score is present but the question list is not
	 *    decodable (legacy / corrupt JSON).
	 *
	 * Pure formatting — caller is responsible for sourcing the raw row
	 * fields out of the `dpma_acknowledgements` table.
	 *
	 * @param int|string|null $score          Raw `comprehension_score` column value.
	 * @param string|null     $questions_json Raw `comprehension_questions` JSON.
	 * @return string Display-ready, already-escaped-friendly string. Caller
	 *                should still escape on output.
	 */
	public static function format_score_display( $score, ?string $questions_json = null ): string {
		if ( null === $score || '' === $score ) {
			return '—';
		}

		$score_int = max( 0, min( 100, (int) $score ) );
		$count     = 0;
		if ( null !== $questions_json && '' !== $questions_json ) {
			$decoded = json_decode( (string) $questions_json, true );
			if ( is_array( $decoded ) ) {
				$count = count( $decoded );
			}
		}

		if ( $count > 0 ) {
			$correct = (int) round( ( $score_int / 100 ) * $count );
			return sprintf(
				/* translators: 1: score percent, 2: correct answers, 3: number of questions. */
				__( '%1$d%% (%2$d/%3$d)', 'dantian-policy-management' ),
				$score_int,
				$correct,
				$count
			);
		}

		/* translators: %d: score percent. */
		return sprintf( __( '%d%%', 'dantian-policy-management' ), $score_int );
	}

	/**
	 * Compute the average comprehension score for a list of acknowledgement
	 * records. Used to drive the "Avg comprehension" summary card on both
	 * the [dpma_user_acknowledgements] frontend output and the wp-admin
	 * user-report page.
	 *
	 * @param array<int,object|null> $records  Raw rows from the
	 *   `dpma_acknowledgements` table; nulls (= no ack yet) are
	 *   ignored.
	 * @return array{count:int,avg:int|null} `count` is the number of
	 *   records that contributed (i.e. have a non-null comprehension_score);
	 *   `avg` is the integer 0–100 average across those, or `null` if the
	 *   list contributed nothing (callers can hide the card).
	 */
	public static function aggregate_score_summary( array $records ): array {
		$total = 0;
		$count = 0;
		foreach ( $records as $r ) {
			if ( ! is_object( $r ) ) {
				continue;
			}
			if ( ! isset( $r->comprehension_score ) || null === $r->comprehension_score ) {
				continue;
			}
			$total += max( 0, min( 100, (int) $r->comprehension_score ) );
			++$count;
		}
		if ( 0 === $count ) {
			return array(
				'count' => 0,
				'avg'   => null,
			);
		}
		return array(
			'count' => $count,
			'avg'   => (int) round( $total / $count ),
		);
	}

	/**
	 * Grade one submission and account for it, as a single step per user and document.
	 *
	 * The retry limit is a counter that is read, compared and written back. Done
	 * as separate steps, many parallel submissions (the quiz token is reusable for
	 * its whole TTL) all pass the cooldown check before any of them has recorded
	 * a failure, and the counter's lost updates cap what is stored anyway, so a
	 * member could try the answer combinations in parallel until one passed. Here
	 * the cooldown check, the grading and the counter update run while holding the
	 * plugin's mutex ({@see Atomic::locked()}) keyed on (user, document): a second
	 * submission waits for the first to finish and then sees its failure, so the
	 * limit counts every graded attempt.
	 *
	 * Status is one of: `busy` (the lock could not be taken in time; nothing was
	 * graded), `cooldown` (the limit was already reached), `failed`, or `passed`.
	 *
	 * @param int      $user_id      User ID.
	 * @param int      $document_id  Document ID.
	 * @param string[] $question_ids Question IDs the quiz token covers.
	 * @param array    $answers      User answers keyed by question ID.
	 * @return array{status:string,grade?:array,attempts?:int}
	 */
	public static function submit_attempt( int $user_id, int $document_id, array $question_ids, array $answers ): array {
		$result = array( 'status' => 'busy' );

		$ran = Atomic::locked(
			'comprehension_attempt|' . $user_id . '|' . $document_id,
			function () use ( $user_id, $document_id, $question_ids, $answers, &$result ): void {
				if ( self::is_in_cooldown( $user_id, $document_id ) ) {
					$result = array( 'status' => 'cooldown' );
					return;
				}

				$grade = self::grade( $document_id, $question_ids, $answers );

				if ( ! $grade['passed'] ) {
					$result = array(
						'status'   => 'failed',
						'grade'    => $grade,
						'attempts' => self::record_failed_attempt( $user_id, $document_id ),
					);
					return;
				}

				self::clear_attempts( $user_id, $document_id );

				$result = array(
					'status' => 'passed',
					'grade'  => $grade,
				);
			},
			self::ATTEMPT_LOCK_WAIT * 1000
		);

		return $ran ? $result : array( 'status' => 'busy' );
	}

	/**
	 * Transient key for tracking failed attempts per (user, document).
	 *
	 * @param int $user_id     User ID.
	 * @param int $document_id Document ID.
	 * @return string
	 */
	private static function attempts_key( int $user_id, int $document_id ): string {
		return 'dpma_compq_atmpt_' . $user_id . '_' . $document_id;
	}

	/**
	 * Whether the user is currently locked out by cooldown after exceeding
	 * the retry limit.
	 *
	 * @param int $user_id     User ID.
	 * @param int $document_id Document ID.
	 * @return bool
	 */
	public static function is_in_cooldown( int $user_id, int $document_id ): bool {
		return self::get_failed_attempts( $user_id, $document_id ) >= self::get_retry_limit();
	}

	/**
	 * Read the current failed-attempts counter (capped at the retry limit
	 * to avoid runaway transient growth on misuse).
	 *
	 * @param int $user_id     User ID.
	 * @param int $document_id Document ID.
	 * @return int
	 */
	public static function get_failed_attempts( int $user_id, int $document_id ): int {
		$transient = get_transient( self::attempts_key( $user_id, $document_id ) );

		// F1-13 — the transient is the fast path, user meta is the floor.
		//
		// With a persistent object cache a transient IS a cache entry: it can be
		// evicted before its TTL under memory pressure, on a flush, or on a
		// cache-server restart. Every one of those silently reset this counter
		// to 0 — clearing an in-force cooldown and handing back a full set of
		// attempts. The failure was one-directional: it could only ever WEAKEN
		// the gate, and it left no trace.
		//
		// The durable record is the higher of the two, so an eviction costs a
		// slower read rather than a free retry.
		$durable = self::get_durable_attempt_record( $user_id, $document_id );

		if ( false === $transient ) {
			return $durable['count'];
		}

		return max( 0, (int) $transient, $durable['count'] );
	}

	/**
	 * Read the durable attempt record, treating an elapsed window as cleared.
	 *
	 * User meta has no TTL, so the expiry the transient carried implicitly is
	 * stored explicitly here and applied on read. Without that, a single failed
	 * attempt would count against a user forever.
	 *
	 * @param int $user_id     User ID.
	 * @param int $document_id Document ID.
	 * @return array{count:int,expires:int}
	 */
	private static function get_durable_attempt_record( int $user_id, int $document_id ): array {
		$empty = array(
			'count'   => 0,
			'expires' => 0,
		);

		if ( $user_id <= 0 ) {
			return $empty;
		}

		$record = get_user_meta( $user_id, self::attempts_meta_key( $document_id ), true );

		if ( ! is_array( $record ) || empty( $record['expires'] ) ) {
			return $empty;
		}

		if ( (int) $record['expires'] <= time() ) {
			return $empty;
		}

		return array(
			'count'   => max( 0, (int) ( $record['count'] ?? 0 ) ),
			'expires' => (int) $record['expires'],
		);
	}

	/**
	 * Meta key for the durable attempt record.
	 *
	 * @param int $document_id Document ID.
	 * @return string
	 */
	private static function attempts_meta_key( int $document_id ): string {
		return Privacy_Registry::USER_META_COMPQ_ATTEMPTS_PREFIX . $document_id;
	}

	/**
	 * Record a failed attempt. When the count reaches the retry limit, the
	 * cooldown TTL replaces the short attempt-window TTL.
	 *
	 * @param int $user_id     User ID.
	 * @param int $document_id Document ID.
	 * @return int New attempt count.
	 */
	public static function record_failed_attempt( int $user_id, int $document_id ): int {
		$key   = self::attempts_key( $user_id, $document_id );
		$count = self::get_failed_attempts( $user_id, $document_id ) + 1;
		$limit = self::get_retry_limit();

		// Cap at limit so reads don't keep climbing past the cooldown gate.
		$store = min( $count, $limit );
		$ttl   = ( $count >= $limit )
			? self::get_cooldown_hours() * HOUR_IN_SECONDS
			: HOUR_IN_SECONDS;

		set_transient( $key, $store, $ttl );

		// Mirror to user meta with an explicit expiry, so an object-cache
		// eviction cannot clear a live cooldown (F1-13).
		if ( $user_id > 0 ) {
			// A personal-data store: exported, erased and purged through the
			// registry key (Privacy_Registry::STORES['compq_attempts']).
			update_user_meta(
				$user_id,
				Privacy_Registry::USER_META_COMPQ_ATTEMPTS_PREFIX . $document_id,
				array(
					'count'   => $store,
					'expires' => time() + $ttl,
				)
			);
		}

		return $count;
	}

	/**
	 * Clear the attempts counter. Called after a successful pass
	 * ({@see self::submit_attempt()}), by {@see self::clear_document_attempts()}
	 * when a version is committed, and by the privacy eraser.
	 *
	 * The result is for a caller that has to report what it did (the privacy
	 * eraser); the other callers ignore it.
	 *
	 * @param int $user_id     User ID.
	 * @param int $document_id Document ID.
	 * @return bool True when the durable record is gone afterwards (deleted, or
	 *              there was none); false when it is still stored.
	 */
	public static function clear_attempts( int $user_id, int $document_id ): bool {
		delete_transient( self::attempts_key( $user_id, $document_id ) );

		// Both stores, or a pass would clear the fast path and leave the floor
		// still gating the user.
		if ( $user_id > 0 ) {
			$meta_key = self::attempts_meta_key( $document_id );
			// delete_user_meta() is false both when nothing was stored and when the
			// delete failed: the record is gone only if it reads back empty.
			if ( ! delete_user_meta( $user_id, $meta_key ) && '' !== get_user_meta( $user_id, $meta_key, true ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Clear every user's attempts record for one document.
	 *
	 * The record is keyed on (user, document) with no version in it, so a
	 * cooldown earned on the text a reader failed would outlive that text.
	 * Reads only the IDs of the users holding a record for this document, and
	 * clears both stores of each, plus the transient of a guest (user 0).
	 *
	 * @since 1.0.0
	 *
	 * @param int $document_id Document ID.
	 * @return void
	 */
	public static function clear_document_attempts( int $document_id ): void {
		$user_ids = get_users(
			array(
				'meta_key' => self::attempts_meta_key( $document_id ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Exact key, one lookup per committed version, limited to users holding a failure record.
				'fields'   => 'ID',
				'number'   => -1,
			)
		);

		foreach ( (array) $user_ids as $user_id ) {
			self::clear_attempts( (int) $user_id, $document_id );
		}

		// A guest has a transient and no user meta.
		self::clear_attempts( 0, $document_id );
	}

	/**
	 * `dpma_version_approved` listener: a committed version lifts the cooldown
	 * earned on the content it replaced, whatever the bump type.
	 *
	 * The first version of a document (`initial`) replaces nothing, so it
	 * clears nothing.
	 *
	 * @since 1.0.0
	 *
	 * @param int                 $post_id Document ID.
	 * @param array<string,mixed> $entry   The committed changelog entry.
	 * @return void
	 */
	public static function clear_on_version_approved( $post_id, $entry = array() ): void {
		if ( ! empty( $entry['initial'] ) ) {
			return;
		}

		$document_id = (int) $post_id;
		if ( $document_id > 0 ) {
			self::clear_document_attempts( $document_id );
		}
	}
}
