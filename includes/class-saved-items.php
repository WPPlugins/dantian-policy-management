<?php
/**
 * Saved Items Manager
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Class Saved_Items
 *
 * Manages saved bookmarks and saved searches for logged-in users.
 */
class Saved_Items {

	/**
	 * Singleton instance
	 *
	 * @var Saved_Items|null
	 */
	private static ?Saved_Items $instance = null;

	/**
	 * Outcome codes a form-post toggle can end in, and the only values a queued notice is shown as.
	 */
	private const RESULT_CODES = array( 'added', 'removed', 'limit', 'error' );

	/**
	 * Redirect_Notice screen for the outcome of a no-JS "Save this search" post
	 * (rendered beside the search results by Search_Results::render_save_search_form()).
	 */
	public const SAVE_SEARCH_SCREEN = 'saved_search_save';

	/**
	 * Redirect_Notice screen for the outcome of a no-JS saved-search removal
	 * (rendered above the [dpma_saved_searches] list).
	 */
	public const DELETE_SEARCH_SCREEN = 'saved_search_delete';

	/**
	 * Outcome codes of a save, and the only values its queued notice is shown as.
	 */
	private const SAVE_SEARCH_CODES = array( 'saved', 'empty', 'limit', 'login', 'error' );

	/**
	 * Outcome codes of a removal, and the only values its queued notice is shown
	 * as. `confirm` is the no-JS confirm step: the row awaiting confirmation.
	 */
	private const DELETE_SEARCH_CODES = array( 'removed', 'invalid', 'not_found', 'login', 'confirm' );

	/**
	 * Longest saved-search query, in characters. The search log caps at the same
	 * length, so a stored query is never larger than one the log would keep.
	 */
	private const MAX_QUERY_LENGTH = 255;

	/**
	 * Times a list change is attempted when another request of the same user keeps
	 * changing the list underneath it (see write_list()).
	 */
	private const WRITE_ATTEMPTS = 3;

	/**
	 * Get singleton instance
	 *
	 * @return Saved_Items
	 */
	public static function instance(): Saved_Items {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		add_action( 'wp_ajax_dpma_toggle_bookmark', array( $this, 'ajax_toggle_bookmark' ) );
		add_action( 'admin_post_dpma_toggle_bookmark', array( $this, 'post_toggle_bookmark' ) );
		add_action( 'admin_post_nopriv_dpma_toggle_bookmark', array( $this, 'post_toggle_bookmark_logged_out' ) );
		add_action( 'wp_ajax_dpma_save_search', array( $this, 'ajax_save_search' ) );
		add_action( 'admin_post_dpma_save_search', array( $this, 'post_save_search' ) );
		add_action( 'admin_post_nopriv_dpma_save_search', array( $this, 'post_saved_search_logged_out' ) );
		add_action( 'wp_ajax_dpma_delete_saved_search', array( $this, 'ajax_delete_saved_search' ) );
		add_action( 'admin_post_dpma_delete_saved_search', array( $this, 'post_delete_saved_search' ) );
		add_action( 'admin_post_nopriv_dpma_delete_saved_search', array( $this, 'post_saved_search_logged_out' ) );
	}

	/**
	 * User meta key of the current site's bookmark list. A personal-data store: the
	 * key is owned by the privacy registry, which is its single source.
	 *
	 * Document ids belong to one site, so each site of a network keeps its own list:
	 * a write prunes the ids missing on its site, which a shared list would lose for
	 * every other site.
	 *
	 * @return string
	 */
	private static function bookmarks_key(): string {
		return Privacy_Registry::user_meta_key( Privacy_Registry::STORES['bookmarks'] );
	}

	/**
	 * User meta key of the current site's saved searches. A personal-data store: the
	 * key is owned by the privacy registry, which is its single source.
	 *
	 * A query runs against one site's documents, so each site of a network keeps its
	 * own list, under its own limit.
	 *
	 * @return string
	 */
	private static function saved_searches_key(): string {
		return Privacy_Registry::user_meta_key( Privacy_Registry::STORES['saved_searches'] );
	}

	/**
	 * Get bookmarked document IDs for a user.
	 *
	 * Answers only for the signed-in user: visibility is judged against the
	 * current user, so any other id gets nothing.
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	public function get_bookmarks( int $user_id ): array {
		if ( get_current_user_id() !== $user_id ) {
			return array();
		}

		$bookmarks = get_user_meta( $user_id, self::bookmarks_key(), true );

		if ( ! is_array( $bookmarks ) ) {
			return array();
		}

		$bookmarks = array_filter( array_map( 'absint', $bookmarks ) );
		$bookmarks = array_values( array_unique( $bookmarks ) );

		// M-7 — re-check visibility at the data access layer. A user may
		// have saved a bookmark while having access, then lost access via
		// role change or document audience update. Filter through
		// {@see can_see()} so the contract is enforced here regardless of what
		// the renderer does.

		// Load every bookmarked post row in one query so the per-bookmark
		// capability check below hits the cache instead of fetching each post
		// singly (`read_post` reads only the row: status, type, author). The
		// visibility gate then gets its own batch: the audience terms (D-8) in
		// one query and the gate meta keys in one keyed SELECT, not a term query
		// per restricted bookmark and every meta row of every document.
		if ( array() !== $bookmarks ) {
			_prime_post_caches( $bookmarks, false, false );

			// A deleted document's id is still stored until the next bookmark write
			// prunes it, and a miss caches nothing, so asking core about it would cost
			// a post query per stale id on every read. Keep the ids whose row the
			// prime just cached, in stored order. A false miss only hides the row for
			// this render and stores nothing; {@see prune_missing()}, which deletes,
			// keeps the authoritative get_post() lookup.
			$bookmarks = array_keys( array_filter( wp_cache_get_multiple( $bookmarks, 'posts' ) ) );
		}

		if ( array() !== $bookmarks ) {
			Visibility::instance()->prime_gate_meta( $bookmarks );
		}

		$visible = array();
		foreach ( $bookmarks as $post_id ) {
			if ( $this->can_see( $post_id ) ) {
				$visible[] = $post_id;
			}
		}
		return $visible;
	}

	/**
	 * Check if a document is bookmarked.
	 *
	 * Answers only for the signed-in user: visibility is judged against the
	 * current user, so any other id gets nothing.
	 *
	 * @param int $user_id User ID.
	 * @param int $document_id Document ID.
	 * @return bool
	 */
	public function is_bookmarked( int $user_id, int $document_id ): bool {
		if ( get_current_user_id() !== $user_id ) {
			return false;
		}

		if ( ! $this->is_stored_bookmark( $user_id, $document_id ) ) {
			return false;
		}

		// Same visibility contract as get_bookmarks() (M-7), asked of the one
		// document in question rather than of every stored bookmark.
		return $this->can_see( $document_id );
	}

	/**
	 * Whether the current user may see a document: core's per-post read
	 * capability AND this plugin's audience gate.
	 *
	 * The one predicate behind every bookmark read, the cap trim and the add
	 * gate. `read_post` covers the post's own state (missing, trashed, draft,
	 * private); {@see Visibility::user_can_view()} covers role targeting,
	 * confidentiality and the effective date, which `read_post` knows nothing
	 * about. Both are per-request cheap (the callers that loop over a list prime the
	 * post rows, then {@see Visibility::prime_gate_meta()} primes the audience terms
	 * and gate meta; user_can_view() is memoised).
	 *
	 * @param int $document_id Document post ID.
	 * @return bool
	 */
	private function can_see( int $document_id ): bool {
		return current_user_can( 'read_post', $document_id )
			&& Visibility::instance()->user_can_view( $document_id );
	}

	/**
	 * Most bookmarks a user may keep. Filterable; 0 means unlimited.
	 *
	 * @return int
	 */
	private static function bookmarks_limit(): int {
		return absint( apply_filters( 'dpma_bookmarks_limit', 20 ) );
	}

	/**
	 * The translated "list is full" message for bookmarks.
	 *
	 * @return string
	 */
	private static function bookmarks_limit_message(): string {
		$limit = self::bookmarks_limit();

		return sprintf(
			/* translators: %d: the most bookmarks a user can keep. */
			_n(
				'You can keep up to %d bookmark. Remove one to add another.',
				'You can keep up to %d bookmarks. Remove one to add another.',
				$limit,
				'dantian-policy-management'
			),
			$limit
		);
	}

	/**
	 * The stored bookmark list with room for one more entry, or null when the
	 * list is full.
	 *
	 * F20-05 — an entry the user can no longer see is hidden from them
	 * (get_bookmarks() filters it) yet would still count toward the limit and
	 * block a bookmark they CAN see. When the list is at the limit, those are
	 * dropped first, so only what the user can see counts. Nothing the user can
	 * see is ever dropped: a list still full after that is refused, not trimmed.
	 *
	 * @param int        $user_id User ID.
	 * @param int[]|null $stored  The stored list the caller is working from, so the room is
	 *                            judged against the very copy it will write back; null reads it.
	 * @return int[]|null The list to append to, or null when it is full.
	 */
	private function bookmarks_with_room( int $user_id, ?array $stored = null ): ?array {
		$stored = $stored ?? $this->get_stored_bookmarks( $user_id );
		$limit  = self::bookmarks_limit();
		$audit  = $limit > 0 && count( $stored ) >= $limit && get_current_user_id() === $user_id;

		// A deleted document is neither listed nor counted (PV-F-S43-03). The one
		// prime that checks the ids exist loads the post rows only (no terms, no
		// meta); the filter below primes the visibility gate itself, and only when it
		// has something to decide.
		$bookmarks = $this->prune_missing( $stored );

		if ( $limit > 0 && count( $bookmarks ) >= $limit ) {
			if ( $audit ) {
				// As get_bookmarks() does: the audience terms (D-8) in one query and the
				// gate meta keys in one keyed SELECT, so the can_see() checks below read
				// memory, not a term query per restricted bookmark and every meta row.
				Visibility::instance()->prime_gate_meta( $bookmarks );
				$bookmarks = array_values(
					array_filter(
						$bookmarks,
						function ( $id ) {
							return $this->can_see( $id );
						}
					)
				);
			}

			if ( count( $bookmarks ) >= $limit ) {
				return null;
			}
		}

		return $bookmarks;
	}

	/**
	 * Toggle bookmark state.
	 *
	 * Removing always works. Adding to a full list is refused (the list is left
	 * as it was and 'limit' is returned) — an earlier bookmark is never dropped
	 * silently to make room; callers that can tell the user check
	 * {@see bookmarks_with_room()} first and say why.
	 *
	 * The change is applied to the list as stored at the moment of the write
	 * ({@see write_list()}), so a bookmark toggled by another request of the same
	 * user in the meantime is kept, and the limit is judged against it.
	 *
	 * @param int $user_id User ID.
	 * @param int $document_id Document ID.
	 * @return string What happened, one of RESULT_CODES: 'added', 'removed', 'limit' (the list
	 *                was full, nothing stored) or 'error' (every write attempt lost the race
	 *                or failed, nothing stored).
	 */
	public function toggle_bookmark( int $user_id, int $document_id ): string {
		$outcome = 'error';

		$written = $this->write_bookmarks(
			$user_id,
			function ( $raw ) use ( $user_id, $document_id, &$outcome ): ?array {
				$stored = self::normalise_bookmarks( $raw );

				if ( in_array( $document_id, $stored, true ) ) {
					// PV-F-S43-03 — the write sheds ids of documents that have since been deleted.
					$outcome = 'removed';
					return $this->prune_missing( array_values( array_diff( $stored, array( $document_id ) ) ) );
				}

				$bookmarks = $this->bookmarks_with_room( $user_id, $stored );
				if ( null === $bookmarks ) {
					$outcome = 'limit';
					return null;
				}

				$bookmarks[] = $document_id;
				$outcome     = 'added';

				return array_values( array_unique( $bookmarks ) );
			}
		);

		return $written ? $outcome : 'error';
	}

	/**
	 * Apply a change to one of the user's stored lists without losing a concurrent one.
	 *
	 * The bookmark and saved-search lists are each one serialized user-meta value,
	 * so the whole list is rewritten on every change; two requests of the same user
	 * working from the same copy would overwrite each other, and both could take the
	 * last free slot. The write is a compare-and-swap: core's update_user_meta()
	 * with `$prev_value` adds the value read as a WHERE on the UPDATE (and
	 * add_user_meta() with `$unique` guards the first write). When another request
	 * got there first the object cache is dropped, the list re-read and `$mutate`
	 * run again against it — room check included — for up to
	 * {@see self::WRITE_ATTEMPTS} attempts.
	 *
	 * Limit: core ignores an empty `$prev_value`, so a list that is stored but empty
	 * is overwritten rather than compared.
	 *
	 * @param int      $user_id User ID.
	 * @param string   $key     User meta key of the list.
	 * @param callable $mutate  Given the raw stored value, returns the list to store, or null to
	 *                          store nothing (a refused or no-op change). Runs once per attempt, so
	 *                          anything it records for the caller is overwritten by the last run.
	 * @param callable $put     Given the user id, the list to store and the raw value that was read
	 *                          (`''` when there is no row), stores it as a compare-and-swap and
	 *                          returns whether it did. The two wrappers below name the store's key
	 *                          in the writer call, which is what the privacy store inventory reads.
	 * @return bool True when the change is stored (or there was nothing to store); false when every
	 *              attempt lost the race, in which case nothing of this change is stored.
	 */
	private function write_list( int $user_id, string $key, callable $mutate, callable $put ): bool {
		for ( $attempt = 0; $attempt < self::WRITE_ATTEMPTS; $attempt++ ) {
			if ( $attempt > 0 ) {
				// The conflict may be a stale object-cache copy: read the database's.
				wp_cache_delete( $user_id, 'user_meta' );
			}

			$raw = get_user_meta( $user_id, $key, true );
			$new = $mutate( $raw );

			if ( null === $new ) {
				return true;
			}

			if ( $put( $user_id, $new, $raw ) ) {
				return true;
			}

			// false is also what core answers when the value is already the one asked for.
			wp_cache_delete( $user_id, 'user_meta' );
			$current = get_user_meta( $user_id, $key, true );

			if ( $current === $new ) {
				return true;
			}

			if ( $current === $raw ) {
				// Nothing moved underneath us and the write still failed: not a race, so no retry.
				return false;
			}
		}

		return false;
	}

	/**
	 * {@see write_list()} for the bookmarks list.
	 *
	 * @param int      $user_id User ID.
	 * @param callable $mutate  As for write_list().
	 * @return bool
	 */
	private function write_bookmarks( int $user_id, callable $mutate ): bool {
		return $this->write_list(
			$user_id,
			self::bookmarks_key(),
			$mutate,
			static function ( int $uid, array $value, $raw ): bool {
				// No row yet: the unique add refuses when another request created it first.
				// Core's meta API unslashes what it is given, so the list goes in slashed
				// (a backslash in a saved query would otherwise be stripped). `$raw` is the
				// stored value as read, which core compares as it is.
				return '' === $raw
					? false !== add_user_meta( $uid, self::bookmarks_key(), wp_slash( $value ), true )
					: (bool) update_user_meta( $uid, self::bookmarks_key(), wp_slash( $value ), $raw );
			}
		);
	}

	/**
	 * {@see write_list()} for the saved-searches list.
	 *
	 * @param int      $user_id User ID.
	 * @param callable $mutate  As for write_list().
	 * @return bool
	 */
	private function write_saved_searches( int $user_id, callable $mutate ): bool {
		return $this->write_list(
			$user_id,
			self::saved_searches_key(),
			$mutate,
			static function ( int $uid, array $value, $raw ): bool {
				// No row yet: the unique add refuses when another request created it first.
				// Core's meta API unslashes what it is given, so the list goes in slashed
				// (a backslash in a saved query would otherwise be stripped). `$raw` is the
				// stored value as read, which core compares as it is.
				return '' === $raw
					? false !== add_user_meta( $uid, self::saved_searches_key(), wp_slash( $value ), true )
					: (bool) update_user_meta( $uid, self::saved_searches_key(), wp_slash( $value ), $raw );
			}
		);
	}

	/**
	 * Keep only the ids of documents that still exist.
	 *
	 * Bookmarks are the person's own preference data, stored on their profile and
	 * never tied to the document's delete lifecycle. They are pruned when the
	 * person next changes their bookmarks: a delete-time sweep would have to scan
	 * every user's serialized meta. Existence only: a document the person can no
	 * longer see is not dropped here (get_bookmarks() hides it from them).
	 *
	 * @param int[] $ids Stored document ids.
	 * @return int[] The ids whose post still exists, in order.
	 */
	private function prune_missing( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}

		_prime_post_caches( $ids, false, false );

		return array_values(
			array_filter(
				$ids,
				static function ( $id ): bool {
					return null !== get_post( $id );
				}
			)
		);
	}

	/**
	 * Whether a document is in the user's STORED bookmark list.
	 *
	 * Unlike {@see is_bookmarked()} this does not filter by what the user can
	 * currently read, so it still sees an entry whose document they have since
	 * lost access to (or that was deleted).
	 *
	 * @param int $user_id     User ID.
	 * @param int $document_id Document ID.
	 * @return bool
	 */
	public function is_stored_bookmark( int $user_id, int $document_id ): bool {
		return in_array( $document_id, $this->get_stored_bookmarks( $user_id ), true );
	}

	/**
	 * The raw stored bookmark list, with no visibility filtering.
	 *
	 * The read path, get_bookmarks(), filters by visibility for the current user,
	 * which would silently drop previously-bookmarked items the user can no
	 * longer see and break the toggle for them. Visibility filtering is a
	 * read-side concern.
	 *
	 * @param int $user_id User ID.
	 * @return int[]
	 */
	private function get_stored_bookmarks( int $user_id ): array {
		return self::normalise_bookmarks( get_user_meta( $user_id, self::bookmarks_key(), true ) );
	}

	/**
	 * The ids in a raw stored bookmark value: positive, unique, in order.
	 *
	 * @param mixed $raw Value of the bookmarks user meta.
	 * @return int[]
	 */
	private static function normalise_bookmarks( $raw ): array {
		return is_array( $raw )
			? array_values( array_unique( array_filter( array_map( 'absint', $raw ) ) ) )
			: array();
	}

	/**
	 * Get saved searches for a user.
	 *
	 * @param int $user_id User ID.
	 * @return array
	 */
	public function get_saved_searches( int $user_id ): array {
		return self::normalise_saved_searches( get_user_meta( $user_id, self::saved_searches_key(), true ) );
	}

	/**
	 * The usable entries in a raw stored saved-searches value.
	 *
	 * @param mixed $raw Value of the saved-searches user meta.
	 * @return array
	 */
	private static function normalise_saved_searches( $raw ): array {
		if ( ! is_array( $raw ) ) {
			return array();
		}

		return array_values(
			array_filter(
				$raw,
				static function ( $entry ) {
					return is_array( $entry ) && ! empty( $entry['query'] );
				}
			)
		);
	}

	/**
	 * Save a search query for a user.
	 *
	 * Applied to the list as stored at the moment of the write ({@see write_list()}),
	 * so a search saved by another request in the meantime is kept and counted
	 * toward the limit.
	 *
	 * @param int    $user_id User ID.
	 * @param string $query Search query.
	 * @return string What happened, one of RESULT_CODES: 'added' (saved, or already saved),
	 *                'limit' (the list was full, nothing stored) or 'error' (the query is
	 *                empty once sanitised, or every write attempt lost the race or failed).
	 */
	public function save_search( int $user_id, string $query ): string {
		$query = $this->sanitize_query( $query );

		if ( '' === $query ) {
			return 'error';
		}

		$outcome = 'error';

		$written = $this->write_saved_searches(
			$user_id,
			function ( $raw ) use ( $query, &$outcome ): ?array {
				$saved = self::normalise_saved_searches( $raw );

				// A search already saved is not a new entry.
				if ( $this->has_saved_search( $saved, $query ) ) {
					$outcome = 'added';
					return null;
				}

				// A new one is refused when the list is full rather than pushing the oldest
				// out unannounced.
				if ( $this->saved_searches_full( $saved ) ) {
					$outcome = 'limit';
					return null;
				}

				array_unshift(
					$saved,
					array(
						'query'    => $query,
						'saved_at' => current_time( 'mysql', true ),
					)
				);
				$outcome = 'added';

				return $saved;
			}
		);

		return $written ? $outcome : 'error';
	}

	/**
	 * Most saved searches a user may keep. Filterable; 0 means unlimited.
	 *
	 * @return int
	 */
	private static function saved_searches_limit(): int {
		return absint( apply_filters( 'dpma_saved_searches_limit', 20 ) );
	}

	/**
	 * Whether a list of saved searches has no room for another entry.
	 *
	 * @param array $saved Current saved searches.
	 * @return bool
	 */
	private function saved_searches_full( array $saved ): bool {
		$limit = self::saved_searches_limit();

		return $limit > 0 && count( $saved ) >= $limit;
	}

	/**
	 * Whether a (sanitised) query is already among the saved searches.
	 *
	 * @param array  $saved Current saved searches.
	 * @param string $query Sanitised query.
	 * @return bool
	 */
	private function has_saved_search( array $saved, string $query ): bool {
		$existing = array_map(
			function ( $entry ) {
				return $this->fold_query( (string) $entry['query'] );
			},
			$saved
		);

		return in_array( $this->fold_query( $query ), $existing, true );
	}

	/**
	 * Delete a saved search query for a user.
	 *
	 * Applied to the list as stored at the moment of the write ({@see write_list()}),
	 * so a search saved by another request in the meantime is kept.
	 *
	 * @param int    $user_id User ID.
	 * @param string $query Search query.
	 * @return array Updated saved searches.
	 */
	public function delete_saved_search( int $user_id, string $query ): array {
		$query  = $this->sanitize_query( $query );
		$result = array();

		$written = $this->write_saved_searches(
			$user_id,
			function ( $raw ) use ( $query, &$result ): array {
				$result = array_values(
					array_filter(
						self::normalise_saved_searches( $raw ),
						function ( $entry ) use ( $query ) {
							return $this->fold_query( (string) $entry['query'] ) !== $this->fold_query( $query );
						}
					)
				);

				return $result;
			}
		);

		return $written ? $result : $this->get_saved_searches( $user_id );
	}

	/**
	 * Sanitize search query: plain text, trimmed, and bounded to
	 * MAX_QUERY_LENGTH characters.
	 *
	 * @param string $query Query string.
	 * @return string
	 */
	private function sanitize_query( string $query ): string {
		return mb_substr( trim( sanitize_text_field( $query ) ), 0, self::MAX_QUERY_LENGTH, 'UTF-8' );
	}

	/**
	 * The form a query is compared in: case-folded (multibyte-aware, so "École"
	 * and "école" are one search) and cut to the same bound as a stored one. An
	 * entry saved before the bound existed is longer than the (now bounded) input
	 * that asks to delete it, so both sides of every comparison are cut the same
	 * way and the old entry stays removable.
	 *
	 * @param string $query Stored or incoming query.
	 * @return string
	 */
	private function fold_query( string $query ): string {
		return mb_strtolower( mb_substr( $query, 0, self::MAX_QUERY_LENGTH, 'UTF-8' ), 'UTF-8' );
	}

	/**
	 * Gate and apply one bookmark toggle for the current user.
	 *
	 * The single implementation behind both the AJAX and the form-post
	 * handler; each verifies its own nonce and reads its own field first.
	 *
	 * @param int $document_id Document post ID from the request.
	 * Obs C-O1 — a refusal carries the HTTP status the AJAX answer sends:
	 * 403 for a signed-out caller, 404 for a document that is missing or that the
	 * caller may not see (one status for both, as one message is, so a gated ID
	 * stays indistinguishable from a missing one).
	 *
	 * @return array{ok:bool,bookmarked:bool,message:string,code?:string,status?:int} Outcome; the message is server-translated, `code` is 'limit' when the add was refused because the list is full, and `status` is set on a refusal.
	 */
	private function toggle_request( int $document_id ): array {
		$invalid = array(
			'ok'         => false,
			'bookmarked' => false,
			'message'    => __( 'Invalid document.', 'dantian-policy-management' ),
			'status'     => 404,
		);

		if ( ! is_user_logged_in() ) {
			return array(
				'ok'         => false,
				'bookmarked' => false,
				'message'    => __( 'You must be logged in to save bookmarks.', 'dantian-policy-management' ),
				'status'     => 403,
			);
		}

		if ( ! $document_id ) {
			return $invalid;
		}

		// F20-05 — the gates below decide whether a document may be ADDED. A
		// bookmark already in the user's own list can always be removed, whatever
		// has happened to the document since (deleted, audience changed): a user
		// who cannot remove it can neither see it nor free its slot. Removing
		// one's own entry discloses nothing about the document.
		if ( $this->is_stored_bookmark( get_current_user_id(), $document_id ) ) {
			return $this->toggle_outcome( $this->toggle_bookmark( get_current_user_id(), $document_id ) );
		}

		if ( ! get_post( $document_id ) ) {
			return $invalid;
		}

		// Pin the target to the document CPT, so a bookmark can only ever be
		// persisted against a document post — not an arbitrary post used as an
		// existence oracle (M-1). F9 — and require the same two-part visibility
		// the read side applies ({@see can_see()}): core's read_post does not
		// reflect this plugin's own audience gate (role targeting,
		// confidentiality tier, effective-date rules), so a write can never
		// persist a document the user's real audience rules would refuse to
		// show. One generic "Invalid document" answer keeps a gated ID
		// indistinguishable from a missing one.
		$cpt = Content_Keys::document();
		if ( get_post_type( $document_id ) !== $cpt || ! $this->can_see( $document_id ) ) {
			return $invalid;
		}

		// A full list refuses the add and says so; nothing is dropped to make room.
		if ( null === $this->bookmarks_with_room( get_current_user_id() ) ) {
			return array(
				'ok'         => false,
				'bookmarked' => false,
				'message'    => self::bookmarks_limit_message(),
				'code'       => 'limit',
			);
		}

		return $this->toggle_outcome( $this->toggle_bookmark( get_current_user_id(), $document_id ) );
	}

	/**
	 * A toggle request's answer, from what the write reported.
	 *
	 * A change that was not stored (a full list, or a write that lost every
	 * attempt) is never answered as a success.
	 *
	 * @param string $outcome One of RESULT_CODES, as toggle_bookmark() returns it.
	 * @return array{ok:bool,bookmarked:bool,message:string,code?:string}
	 */
	private function toggle_outcome( string $outcome ): array {
		$result = array(
			'ok'         => in_array( $outcome, array( 'added', 'removed' ), true ),
			'bookmarked' => 'added' === $outcome,
			'message'    => self::bookmark_message( $outcome ),
		);

		if ( ! $result['ok'] ) {
			$result['code'] = $outcome;
		}

		return $result;
	}

	/**
	 * The one wording table for bookmark outcomes, shared by the AJAX answers and the no-JS notices.
	 *
	 * @param string $code One of RESULT_CODES.
	 * @return string Translated message.
	 */
	private static function bookmark_message( string $code ): string {
		switch ( $code ) {
			case 'added':
				return __( 'Added to bookmarks.', 'dantian-policy-management' );
			case 'removed':
				return __( 'Removed from bookmarks.', 'dantian-policy-management' );
			case 'limit':
				return self::bookmarks_limit_message();
			default:
				return __( 'The bookmark could not be changed. Please try again.', 'dantian-policy-management' );
		}
	}

	/**
	 * AJAX handler: toggle bookmark.
	 */
	public function ajax_toggle_bookmark(): void {
		if ( ! check_ajax_referer( 'dpma_frontend', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'dantian-policy-management' ) ), 403 );
		}

		$document_id = isset( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;
		$result      = $this->toggle_request( $document_id );

		if ( ! $result['ok'] ) {
			$error = array( 'message' => $result['message'] );
			if ( isset( $result['code'] ) ) {
				$error['code'] = 'bookmark_' . $result['code'];
			}
			wp_send_json_error( $error, $result['status'] ?? null );
		}

		wp_send_json_success(
			array(
				'bookmarked' => $result['bookmarked'],
				'message'    => $result['message'],
			)
		);
	}

	/**
	 * Form-post handler (admin-post.php): toggle bookmark.
	 *
	 * The no-JavaScript path of the same toggle as ajax_toggle_bookmark(),
	 * through the same toggle_request(): same nonce, same gates. The outcome
	 * is queued for the user's next view of that document's form, where the
	 * document template renders it once as a server-side notice.
	 */
	public function post_toggle_bookmark(): void {
		check_admin_referer( 'dpma_frontend', 'nonce' );

		$document_id = isset( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;
		$result      = $this->toggle_request( $document_id );

		if ( ! $result['ok'] ) {
			$code = $result['code'] ?? 'error';
		} else {
			$code = $result['bookmarked'] ? 'added' : 'removed';
		}

		Redirect_Notice::queue( self::notice_screen( $document_id ), $code );

		wp_safe_redirect( $this->return_url() . '#' . self::anchor_id( $document_id ) );
		exit;
	}

	/**
	 * Form-post handler for a visitor who is not logged in (admin_post_nopriv).
	 *
	 * The form is only drawn for logged-in users, so this is a session that
	 * expired on the page: nothing is written, the visitor is sent to log in
	 * and brought back to the page afterwards.
	 */
	public function post_toggle_bookmark_logged_out(): void {
		wp_safe_redirect( wp_login_url( $this->return_url() ) );
		exit;
	}

	/**
	 * The page a form post returns to: the referring page when it is on an
	 * allowed host (wp_get_referer() enforces that), the home page otherwise.
	 *
	 * @return string URL.
	 */
	private function return_url(): string {
		$back = wp_get_referer();
		return $back ? $back : home_url( '/' );
	}

	/**
	 * The outcome of a form-post toggle on one document, when the current user
	 * has one waiting.
	 *
	 * Takes the notice queued by post_toggle_bookmark() for that document, so it
	 * shows once, on that document's form only. The code is limited to
	 * RESULT_CODES and the message comes from the server, never from the URL.
	 *
	 * @param int $document_id Document post ID whose form is being rendered.
	 * @return array{code:string,message:string}|null Null when there is no outcome.
	 */
	public static function returned_result( int $document_id ): ?array {
		$notice = Redirect_Notice::take( self::notice_screen( $document_id ) );
		if ( null === $notice || ! in_array( $notice['code'], self::RESULT_CODES, true ) ) {
			return null;
		}
		$code = $notice['code'];

		return array(
			'code'    => $code,
			'message' => self::bookmark_message( $code ),
		);
	}

	/**
	 * The Redirect_Notice screen id for one document's bookmark form.
	 *
	 * @param int $document_id Document post ID.
	 * @return string Screen identifier shared by the producer and the consumer.
	 */
	private static function notice_screen( int $document_id ): string {
		return 'bookmark_' . $document_id;
	}

	/**
	 * The page anchor a document's bookmark form carries, so a form post can
	 * return the reader to it.
	 *
	 * @param int $document_id Document post ID.
	 * @return string Element id.
	 */
	public static function anchor_id( int $document_id ): string {
		return 'dpma-bookmark-' . $document_id;
	}

	/**
	 * Gate and apply one "save this search" for the current user.
	 *
	 * The single implementation behind both the AJAX and the form-post handler
	 * (one refusal check, one write); each verifies its own nonce first.
	 *
	 * @param string $query The submitted query.
	 * @return array{ok:bool,code:string,message:string} Outcome; the message is server-translated.
	 */
	private function save_search_request( string $query ): array {
		if ( ! is_user_logged_in() ) {
			return $this->saved_search_outcome( false, 'login' );
		}

		$query = $this->sanitize_query( $query );
		if ( '' === $query ) {
			return $this->saved_search_outcome( false, 'empty' );
		}

		// A search already saved re-saves as a no-op; a new one is refused when the
		// list is full, with a message the user can act on.
		$current = $this->get_saved_searches( get_current_user_id() );
		if ( ! $this->has_saved_search( $current, $query ) && $this->saved_searches_full( $current ) ) {
			return $this->saved_search_outcome( false, 'limit' );
		}

		$outcome = $this->save_search( get_current_user_id(), $query );

		if ( 'added' !== $outcome ) {
			// 'limit' when a concurrent save took the last slot, else 'error'.
			return $this->saved_search_outcome( false, 'limit' === $outcome ? 'limit' : 'error' );
		}

		return $this->saved_search_outcome( true, 'saved' );
	}

	/**
	 * Gate and apply one saved-search removal for the current user.
	 *
	 * The single implementation behind both the AJAX and the form-post handler.
	 *
	 * @param string $query The submitted query.
	 * @return array{ok:bool,code:string,message:string} Outcome; the message is server-translated.
	 */
	private function delete_saved_search_request( string $query ): array {
		$refusal = $this->delete_saved_search_refusal( $query );
		if ( '' !== $refusal ) {
			return $this->saved_search_outcome( false, $refusal );
		}

		$this->delete_saved_search( get_current_user_id(), $query );

		return $this->saved_search_outcome( true, 'removed' );
	}

	/**
	 * Why a removal cannot happen, if it cannot. Checked before the no-JS confirm
	 * step too, so nobody is asked to confirm a removal that cannot succeed.
	 *
	 * @param string $query The submitted query.
	 * @return string '' when the removal can go ahead, else one of DELETE_SEARCH_CODES.
	 */
	private function delete_saved_search_refusal( string $query ): string {
		if ( ! is_user_logged_in() ) {
			return 'login';
		}

		$query = $this->sanitize_query( $query );
		if ( '' === $query ) {
			return 'invalid';
		}

		if ( ! $this->has_saved_search( $this->get_saved_searches( get_current_user_id() ), $query ) ) {
			return 'not_found';
		}

		return '';
	}

	/**
	 * Build a request outcome from its code.
	 *
	 * @param bool   $ok   Whether the request succeeded.
	 * @param string $code Outcome code.
	 * @return array{ok:bool,code:string,message:string}
	 */
	private function saved_search_outcome( bool $ok, string $code ): array {
		return array(
			'ok'      => $ok,
			'code'    => $code,
			'message' => self::saved_search_message( $code ),
		);
	}

	/**
	 * The one wording table for saved-search outcomes, shared by the AJAX answers
	 * and the no-JS notices.
	 *
	 * @param string $code Outcome code.
	 * @return string Translated message.
	 */
	private static function saved_search_message( string $code ): string {
		switch ( $code ) {
			case 'saved':
				return __( 'Search saved.', 'dantian-policy-management' );
			case 'removed':
				return __( 'Saved search removed.', 'dantian-policy-management' );
			case 'empty':
				return __( 'Enter a search term before saving.', 'dantian-policy-management' );
			case 'invalid':
				return __( 'Invalid search.', 'dantian-policy-management' );
			case 'not_found':
				return __( 'Saved search not found.', 'dantian-policy-management' );
			case 'login':
				return __( 'You must be logged in to manage saved searches.', 'dantian-policy-management' );
			case 'error':
				return __( 'The search could not be saved. Please try again.', 'dantian-policy-management' );
			case 'limit':
				$limit = self::saved_searches_limit();
				return sprintf(
					/* translators: %d: the most saved searches a user can keep. */
					_n(
						'You can keep up to %d saved search. Remove one to save another.',
						'You can keep up to %d saved searches. Remove one to save another.',
						$limit,
						'dantian-policy-management'
					),
					$limit
				);
			default:
				return ''; // Every caller passes one of SAVE_SEARCH_CODES / DELETE_SEARCH_CODES.
		}
	}

	/**
	 * The outcome of a no-JS saved-search post, when the current user has one waiting.
	 *
	 * Takes the notice queued by post_save_search() / post_delete_saved_search(),
	 * so it shows once. The code is limited to that screen's codes and the
	 * message comes from the server, never from the URL.
	 *
	 * A `confirm` entry (the no-JS remove confirm step) carries the opaque key of
	 * the row awaiting confirmation (see saved_search_key()) and no message.
	 *
	 * @param string $screen self::SAVE_SEARCH_SCREEN or self::DELETE_SEARCH_SCREEN.
	 * @return array{code:string,message:string,key:string}|null Null when there is no outcome.
	 */
	public static function saved_search_result( string $screen ): ?array {
		$codes = self::DELETE_SEARCH_SCREEN === $screen ? self::DELETE_SEARCH_CODES : self::SAVE_SEARCH_CODES;

		$notice = Redirect_Notice::take( $screen );
		if ( null === $notice || ! in_array( $notice['code'], $codes, true ) ) {
			return null;
		}

		if ( 'confirm' === $notice['code'] ) {
			return array(
				'code'    => 'confirm',
				'message' => '',
				'key'     => sanitize_key( (string) ( $notice['args']['key'] ?? '' ) ),
			);
		}

		return array(
			'code'    => $notice['code'],
			'message' => self::saved_search_message( $notice['code'] ),
			'key'     => '',
		);
	}

	/**
	 * An opaque, stable key naming one of the current user's saved searches in
	 * the no-JS confirm step, so the query text itself is not copied into the
	 * notice row.
	 *
	 * @param string $query Stored or submitted query.
	 * @return string Key (keyed hash; not reversible without the site's salts).
	 */
	public function saved_search_key( string $query ): string {
		return substr( wp_hash( $this->fold_query( $this->sanitize_query( $query ) ) ), 0, 16 );
	}

	/**
	 * The page a saved-search form post returns to, without any fragment.
	 *
	 * @return string URL.
	 */
	private function saved_search_return_url(): string {
		return (string) strtok( $this->return_url(), '#' );
	}

	/**
	 * AJAX handler: save search.
	 */
	public function ajax_save_search(): void {
		if ( ! check_ajax_referer( 'dpma_frontend', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'dantian-policy-management' ) ), 403 );
		}

		$result = $this->save_search_request( isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '' );

		if ( ! $result['ok'] ) {
			$error = array( 'message' => $result['message'] );
			if ( 'limit' === $result['code'] ) {
				$error['code'] = 'saved_search_limit';
			}
			wp_send_json_error( $error );
		}

		wp_send_json_success(
			array(
				'message' => $result['message'],
				'saved'   => $this->get_saved_searches( get_current_user_id() ),
			)
		);
	}

	/**
	 * Form-post handler (admin-post.php): save a search.
	 *
	 * The no-JavaScript path of ajax_save_search(), through the same
	 * save_search_request(): same nonce, same gates, same write. The outcome is
	 * queued as an allowlisted code for the results page to show once.
	 */
	public function post_save_search(): void {
		check_admin_referer( 'dpma_frontend', 'nonce' );

		$result = $this->save_search_request( isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '' );

		Redirect_Notice::queue( self::SAVE_SEARCH_SCREEN, $result['code'] );

		wp_safe_redirect( $this->saved_search_return_url() . '#dpma-saved-search-notice' );
		exit;
	}

	/**
	 * AJAX handler: delete saved search.
	 */
	public function ajax_delete_saved_search(): void {
		if ( ! check_ajax_referer( 'dpma_frontend', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed.', 'dantian-policy-management' ) ), 403 );
		}

		$result = $this->delete_saved_search_request( isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '' );

		if ( ! $result['ok'] ) {
			$error = array( 'message' => $result['message'] );
			if ( 'not_found' === $result['code'] ) {
				// F-S8-10: machine-readable "already gone", so the client can treat
				// the removal as done instead of failing on every retry.
				$error['code'] = 'saved_search_not_found';
			}
			wp_send_json_error( $error );
		}

		wp_send_json_success(
			array(
				'message' => $result['message'],
				'saved'   => $this->get_saved_searches( get_current_user_id() ),
			)
		);
	}

	/**
	 * Form-post handler (admin-post.php): remove a saved search.
	 *
	 * The no-JavaScript path of ajax_delete_saved_search(), through the same
	 * delete_saved_search_request(). Removal is destructive, so the row's own
	 * Remove button (no `confirmed=1`) only asks: a `confirm` step naming the row
	 * is queued (server-side, like every outcome — nothing rides the URL) and
	 * [dpma_saved_searches] draws that row's confirm form, whose post carries
	 * `confirmed=1`. A refused request is answered at once, so nobody is asked
	 * to confirm a removal that cannot succeed.
	 */
	public function post_delete_saved_search(): void {
		check_admin_referer( 'dpma_frontend', 'nonce' );

		$query     = isset( $_POST['query'] ) ? sanitize_text_field( wp_unslash( $_POST['query'] ) ) : '';
		$confirmed = isset( $_POST['confirmed'] ) && '1' === sanitize_key( wp_unslash( $_POST['confirmed'] ) );
		$target    = $this->saved_search_return_url();

		if ( ! $confirmed && '' === $this->delete_saved_search_refusal( $query ) ) {
			Redirect_Notice::queue( self::DELETE_SEARCH_SCREEN, 'confirm', array( 'key' => $this->saved_search_key( $query ) ) );
			wp_safe_redirect( $target . '#dpma-saved-search-confirm' );
			exit;
		}

		$result = $this->delete_saved_search_request( $query );

		Redirect_Notice::queue( self::DELETE_SEARCH_SCREEN, $result['code'] );

		wp_safe_redirect( $target . '#dpma-saved-search-notice' );
		exit;
	}

	/**
	 * Form-post handler for a visitor who is not logged in (admin_post_nopriv),
	 * for both saved-search actions.
	 *
	 * The forms are only drawn for logged-in users, so this is a session that
	 * expired on the page: nothing is written, the visitor is sent to log in and
	 * brought back to the page afterwards.
	 */
	public function post_saved_search_logged_out(): void {
		wp_safe_redirect( wp_login_url( $this->saved_search_return_url() ) );
		exit;
	}
}
