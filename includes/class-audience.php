<?php
/**
 * Audience expansion utility.
 *
 * Per AID-3 (DECISIONS 2026-04-30): a document's required-ack audience
 * is the union of:
 *   - users in any of `dpma_ack_target_roles`
 *   - users in any of `dpma_ack_target_user_lists` (G15)
 *
 * Consumers (reminder cron, KPI dashboard, evidence pack, outstanding-
 * ack queries, the per-doc/per-user "must this user ack?" check) call
 * into this class instead of reasoning about roles in isolation. The
 * static helpers here are intentionally lightweight — they mostly defer
 * to WP's user/role primitives and the User_List CPT, with a per-request
 * memo so the same audience isn't re-resolved within a request, whichever
 * documents name it.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-atomic.php';

/**
 * Class Audience
 */
class Audience {

	public const META_TARGET_ROLES      = 'dpma_ack_target_roles';
	public const META_TARGET_USER_LISTS = 'dpma_ack_target_user_lists';

	/**
	 * The document meta {@see get_target_roles()}, {@see get_target_user_lists()} and
	 * so {@see user_is_targeted()} read — and only those (F-S48-01).
	 * Acknowledgements::ACK_PREDICATE_META_KEYS includes it, and a unit test fails
	 * when a reader here starts reading another key.
	 */
	public const PREDICATE_META_KEYS = array( self::META_TARGET_ROLES, self::META_TARGET_USER_LISTS );

	/**
	 * F1-06 — default ceiling for role → user expansion.
	 *
	 * The 2026-06-13 unbounded-query policy was written for `WP_Query` /
	 * `posts_per_page` and never extended to `get_users()`, so every audience
	 * expansion ran uncapped. On a site whose audience is "subscriber" — the
	 * default target role, and the shape of any org-wide policy deployment —
	 * that materialises the entire user base into a PHP array, on a path
	 * reached from a frontend shortcode, the compliance KPIs, the reminder
	 * cron and the evidence pack.
	 *
	 * The ceiling is deliberately HIGH rather than tight. It is a MEMORY bound
	 * on the bulk resolvers, not an assignment rule: a user past it still owes
	 * the acknowledgement (the single-user check, {@see user_is_targeted()},
	 * applies no ceiling), but drops out of the bulk reports, KPIs and
	 * reminders that expand the audience, and so would never appear there as
	 * non-compliant. Truncating quietly would trade a performance problem for a
	 * compliance one, which is the worse failure. So the cap exists to stop a
	 * pathological site exhausting memory, not to trim normal ones — and when
	 * it is reached, {@see expand_roles_to_user_ids()} records it in the audit
	 * trail instead of failing silently.
	 *
	 * Sites set it in Settings → Acknowledgements & Notifications
	 * ({@see self::OPTION_MAX_USERS}); the `dpma_audience_max_users` filter
	 * still applies on top of the setting.
	 */
	public const DEFAULT_MAX_AUDIENCE_USERS = 20000;

	/**
	 * Smallest audience size limit the setting accepts.
	 *
	 * Below this the bulk lists would hide people on ordinary sites, which is
	 * the compliance failure the ceiling must not cause.
	 */
	public const MIN_MAX_AUDIENCE_USERS = 1000;

	/**
	 * Largest audience size limit the setting accepts — still a memory bound.
	 */
	public const MAX_MAX_AUDIENCE_USERS = 200000;

	/**
	 * Option holding the site's audience size limit.
	 */
	public const OPTION_MAX_USERS = 'dpma_audience_max_users';

	/**
	 * Option recording which documents' audiences were cut by the limit.
	 *
	 * Shape: document ID => the limit that cut it. Read by the report screens to
	 * say a report is missing people, so it is never autoloaded. A document is
	 * dropped as soon as its audience expands in full again. Not capped: it holds
	 * one small entry per cut document, bounded by the acknowledgement-required
	 * library, and a cap smaller than that set made every pass rewrite the option
	 * (F-S29-03). The notice that reads it lists the first few and counts the rest.
	 */
	public const OPTION_TRUNCATIONS = 'dpma_audience_truncations';

	/**
	 * {@see Atomic} mutex around changing the truncation record.
	 */
	private const TRUNCATION_LOCK = 'audience_truncations';

	/**
	 * Milliseconds a change to the truncation record waits for its mutex.
	 *
	 * The critical section is one option read and one write, so a wait this long means
	 * a stuck holder; the change is then skipped (see {@see note_document_truncations()}).
	 */
	private const TRUNCATION_LOCK_WAIT_MS = 250;

	/**
	 * Per-request copy of the truncation record; null until first read.
	 *
	 * The option is per site, so {@see flush_cache()} drops the copy on `switch_blog`.
	 *
	 * @var array<int,int>|null
	 */
	private static ?array $truncations = null;

	/**
	 * Guard against re-logging the same truncation on every call in a request.
	 *
	 * @var array<string,bool>
	 */
	private static array $truncation_logged = array();

	/**
	 * The post meta key holding a user list's members; the same key as
	 * {@see User_List::META_MEMBERS}, restated because User_List may not be loaded.
	 */
	private const LIST_MEMBERS_META = 'dpma_user_list_members';

	/**
	 * The user-list post type; the same slug as {@see User_List::CPT}, restated
	 * because User_List may not be loaded.
	 */
	private const LIST_CPT = 'dpma_user_list';

	/**
	 * Per-request membership sets of user lists, for the per-user audience test.
	 *
	 * Blog ID => list ID => user ID => the member's slot (an array_flip of the
	 * list's members), so `isset()` answers "is this user on the list" without
	 * re-reading and unserialising the list's meta for every (document, user) pair.
	 * Keyed by blog so `switch_to_blog()` never answers from another site's list.
	 *
	 * @var array<int,array<int,array<int,int>>>
	 */
	private static array $list_member_sets = array();

	/**
	 * F6-03 — the one sanitizer for any stored list of audience role slugs.
	 *
	 * The four write paths for `dpma_audience` / `dpma_ack_target_roles` each
	 * did `array_map( 'sanitize_text_field', … )`, which the project's own rules
	 * file marks ✗ for precisely the reason it bites here: **`array_map` touches
	 * values only — keys pass through unsanitised**. A crafted
	 * `dpma_audience[<arbitrary key>]=x` therefore reached post meta with its
	 * key intact. Values were not checked against real roles either, so
	 * arbitrary strings could be stored in the field that drives the
	 * visibility/audience gate.
	 *
	 * This returns a clean LIST: keys discarded by `array_values()`, every slug
	 * `sanitize_key()`d and required to be a role actually registered on this
	 * site, de-duplicated.
	 *
	 * Dropping unregistered slugs matches `Settings_Sanitize_Trait::sanitize_role_slugs()`,
	 * which validates the settings-side role lists the same way — so this is
	 * the meta side adopting an existing accepted policy,
	 * not a new one. An unregistered slug grants nothing anyway: the audience
	 * gate resolves roles to users, and a role with no definition has no users.
	 *
	 * @param mixed $value Raw submitted value.
	 * @return array<int,string> Registered role slugs, reindexed and unique.
	 */
	public static function sanitize_role_list( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$known = function_exists( 'wp_roles' ) ? array_keys( wp_roles()->roles ) : array();
		$clean = array();

		foreach ( $value as $slug ) {
			if ( ! is_scalar( $slug ) ) {
				continue;
			}

			$slug = sanitize_key( (string) $slug );

			if ( '' !== $slug && in_array( $slug, $known, true ) ) {
				$clean[] = $slug;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * The effective audience-expansion ceiling.
	 *
	 * @return int Always >= 1.
	 */
	public static function max_audience_users(): int {
		// The settings sanitizer holds a saved value to the range, but a value
		// written around it (update_option() from code, a hand-edited import)
		// must not escape it either. An unusable value takes the default.
		$stored  = get_option( self::OPTION_MAX_USERS, self::DEFAULT_MAX_AUDIENCE_USERS );
		$setting = is_numeric( $stored ) && (int) $stored > 0
			? max( self::MIN_MAX_AUDIENCE_USERS, min( self::MAX_MAX_AUDIENCE_USERS, (int) $stored ) )
			: self::DEFAULT_MAX_AUDIENCE_USERS;

		/**
		 * Filter the maximum number of users a role-based audience expands to.
		 *
		 * The ceiling bounds the memory the bulk audience expansions use, and
		 * nothing else: per-user obligations still apply to a user past it (the
		 * write gate, the user's own view and the owed check do not apply it).
		 * Bulk reports, KPIs and reminders cover only the first N users by ID,
		 * so raise it on a large estate; lowering it hides users from those
		 * surfaces, never from their own obligation.
		 *
		 * @param int $max The site's audience size limit setting (default 20,000).
		 */
		$max = (int) apply_filters( 'dpma_audience_max_users', $setting );

		return max( 1, $max );
	}

	/**
	 * Expand a set of role slugs to user IDs under the audience ceiling.
	 *
	 * Single chokepoint for the role → users query, so the cap, the filter and
	 * the truncation record cannot drift between the per-document resolver and
	 * the batch one.
	 *
	 * @param array<int,string> $roles     Role slugs. `role__in` semantics.
	 * @param bool              $truncated Set to whether the ceiling cut the result.
	 * @param bool              $memoise   Share the expansion with every other caller in the request. The
	 *                                     document resolvers do; get_user_ids_for_roles() asks fresh.
	 * @return int[]
	 */
	private static function expand_roles_to_user_ids( array $roles, bool &$truncated = false, bool $memoise = true ): array {
		$truncated = false;
		if ( empty( $roles ) ) {
			return array();
		}

		$max = self::max_audience_users();

		// F-S28-03 — the expansion is a function of the role SET (and the ceiling),
		// not of the document: many documents share a role set, and each used to
		// pay its own users query. This memo also outlives a list edit, which drops
		// the resolved audiences ({@see forget_list_members()}). Role order does not
		// change the result (ordered by ID), so the key sorts the slugs; the ceiling
		// is in the key because it is filterable and a setting.
		$memo_key = '';
		if ( $memoise ) {
			$memo_key = self::role_set_key( $roles ) . '|' . $max;
			if ( isset( self::$role_expansion_cache[ $memo_key ] ) ) {
				// The truncation record was written by the call that filled this entry
				// (record_truncation() is deduped per role set), so only the flag is
				// replayed.
				$truncated = self::$role_expansion_cache[ $memo_key ]['truncated'];
				return self::$role_expansion_cache[ $memo_key ]['ids'];
			}
		}

		// Ask for one MORE than the ceiling: if we get it back, the audience is
		// genuinely larger than the cap and users are being excluded. Without
		// the sentinel a full page is indistinguishable from an exact fit, and
		// the truncation is invisible. Same pattern as the evidence pack's
		// MAX_ACK_ROWS + 1.
		$ids = array_map(
			'intval',
			(array) get_users(
				array(
					'role__in' => array_values( $roles ),
					'fields'   => 'ID',
					'number'   => $max + 1,
					'orderby'  => 'ID',
					'order'    => 'ASC',
				)
			)
		);

		if ( count( $ids ) > $max ) {
			$ids       = array_slice( $ids, 0, $max );
			$truncated = true;
			self::record_truncation( $roles, $max );
		}

		if ( $memoise ) {
			self::$role_expansion_cache[ $memo_key ] = array(
				'ids'       => $ids,
				'truncated' => $truncated,
			);
		}

		return $ids;
	}

	/**
	 * A role set in its canonical form: slugs as strings, each once, sorted.
	 *
	 * Role order never changes who an audience holds (the expansion is ordered by
	 * ID), so every key and log entry for "this set of roles" is built from this form.
	 *
	 * @param array<int,string> $roles Role slugs.
	 * @return string[]
	 */
	private static function role_set( array $roles ): array {
		$set = array_values( array_unique( array_map( 'strval', $roles ) ) );
		sort( $set );

		return $set;
	}

	/**
	 * The identity of a role set: what the expansion memo and the truncation log
	 * de-duplicate on, so one concept has one key.
	 *
	 * @param array<int,string> $roles Role slugs, in any order.
	 * @return string
	 */
	private static function role_set_key( array $roles ): string {
		return md5( (string) wp_json_encode( self::role_set( $roles ) ) );
	}

	/**
	 * The truncation record, validated, read once per request.
	 *
	 * @return array<int,int> Document ID => the limit that cut its audience.
	 */
	private static function truncation_records(): array {
		if ( null !== self::$truncations ) {
			return self::$truncations;
		}

		$raw     = get_option( self::OPTION_TRUNCATIONS, array() );
		$records = array();
		if ( is_array( $raw ) ) {
			foreach ( $raw as $document_id => $limit ) {
				if ( is_int( $document_id ) && $document_id > 0 && is_numeric( $limit ) && (int) $limit > 0 ) {
					$records[ $document_id ] = (int) $limit;
				}
			}
		}

		self::$truncations = $records;
		return $records;
	}

	/**
	 * Keep the truncation record in step with a document's latest expansion.
	 *
	 * The single-document path of {@see note_document_truncations()}.
	 *
	 * @param int  $document_id Document post ID.
	 * @param bool $truncated   Whether the ceiling cut this document's audience.
	 */
	private static function note_document_truncation( int $document_id, bool $truncated ): void {
		self::note_document_truncations( array( $document_id => $truncated ) );
	}

	/**
	 * Keep the truncation record in step with the latest expansion of many documents.
	 *
	 * Writes only when the state changes — a document newly cut, cut under a
	 * different limit, or no longer cut — so a report run does not write an
	 * option on every request. Every change due is applied in ONE read-modify-write
	 * under ONE mutex, so a bulk pass over N cut documents costs one lock and at
	 * most one option write, not N (F-S29-03).
	 *
	 * F-S18-03 — the record is one option shared by every request, and this runs
	 * from read paths (KPIs, cron, shortcodes). The "has it changed" test is made
	 * against the request's snapshot, which is cheap and takes no lock; once a change
	 * is due, it is applied to the record as stored NOW, under a mutex, so a document
	 * another request recorded since the snapshot is not overwritten. Only the
	 * documents named here are touched.
	 *
	 * When the mutex cannot be had within a quarter of a second the write is skipped:
	 * the record is a report aid, and the next expansion of the document records it
	 * again. This request still reports what it found (its snapshot carries the change).
	 *
	 * @param array<int,bool> $changes Document post ID => whether the ceiling cut its audience.
	 */
	private static function note_document_truncations( array $changes ): void {
		$max = self::max_audience_users();

		// Against the request's snapshot: nothing to do is the common case, and costs no lock.
		$snapshot = self::truncation_records();
		$due      = array();
		foreach ( $changes as $document_id => $truncated ) {
			$document_id = (int) $document_id;
			if ( $document_id <= 0 ) {
				continue;
			}
			if ( $truncated ? ( $snapshot[ $document_id ] ?? 0 ) === $max : ! isset( $snapshot[ $document_id ] ) ) {
				continue;
			}
			$due[ $document_id ] = (bool) $truncated;
		}
		if ( array() === $due ) {
			return;
		}

		$written = Atomic::locked(
			self::TRUNCATION_LOCK,
			static function () use ( $due, $max ): void {
				$records = self::stored_truncation_records();
				$changed = false;
				foreach ( $due as $document_id => $truncated ) {
					$changed = self::apply_truncation( $records, $document_id, $truncated, $max ) || $changed;
				}

				self::$truncations = $records;
				if ( ! $changed ) {
					return; // Another request already recorded the same thing.
				}

				if ( empty( $records ) ) {
					delete_option( self::OPTION_TRUNCATIONS );
					return;
				}

				update_option( self::OPTION_TRUNCATIONS, $records, false );
			},
			self::TRUNCATION_LOCK_WAIT_MS
		);

		if ( ! $written ) {
			// Not stored (the mutex stayed held): the snapshot still reports it for this request.
			foreach ( $due as $document_id => $truncated ) {
				self::apply_truncation( $snapshot, $document_id, $truncated, $max );
			}
			self::$truncations = $snapshot;
		}
	}

	/**
	 * Drop a deleted document's entry from the truncation record.
	 *
	 * Since the record lost its entry cap (F-S29-03) nothing else removes an entry for a
	 * document that no longer exists: the entry would sit in the option for good and the
	 * Reports notice would keep naming it. A document with no entry costs one read of the
	 * request's snapshot — no lock, no write; one with an entry is dropped by the same
	 * single locked read-modify-write the expansion paths use
	 * ({@see note_document_truncations()}).
	 *
	 * @internal Hook callback for core's `deleted_post` action (post ID, post object).
	 *
	 * @param mixed $post_id Deleted post ID.
	 * @param mixed $post    Deleted post object.
	 */
	public static function forget_deleted_document( $post_id = 0, $post = null ): void {
		if ( ! $post instanceof \WP_Post || Content_Keys::document() !== $post->post_type ) {
			return;
		}

		self::note_document_truncation( (int) $post_id, false );
	}

	/**
	 * One document's change applied to a truncation record.
	 *
	 * @param array<int,int> $records     The record, changed in place.
	 * @param int            $document_id Document post ID.
	 * @param bool           $truncated   Whether the ceiling cut its audience.
	 * @param int            $max         The ceiling that applied.
	 * @return bool Whether the record changed.
	 */
	private static function apply_truncation( array &$records, int $document_id, bool $truncated, int $max ): bool {
		if ( $truncated ) {
			if ( ( $records[ $document_id ] ?? 0 ) === $max ) {
				return false;
			}
			$records[ $document_id ] = $max;
			return true;
		}

		if ( ! isset( $records[ $document_id ] ) ) {
			return false;
		}
		unset( $records[ $document_id ] );

		return true;
	}

	/**
	 * The truncation record as stored now, read past this request's object-cache copy.
	 *
	 * For the read-modify-write under {@see TRUNCATION_LOCK}: a copy cached before the
	 * lock was taken must not be the base of the write. Drops the option's own cache
	 * key and, as core's update_option() does, only this option's entry in the
	 * negative-lookup cache.
	 *
	 * @return array<int,int> Document ID => the limit that cut its audience.
	 */
	private static function stored_truncation_records(): array {
		$not_options = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $not_options ) && isset( $not_options[ self::OPTION_TRUNCATIONS ] ) ) {
			unset( $not_options[ self::OPTION_TRUNCATIONS ] );
			wp_cache_set( 'notoptions', $not_options, 'options' );
		}
		wp_cache_delete( self::OPTION_TRUNCATIONS, 'options' );

		self::$truncations = null;

		return self::truncation_records();
	}

	/**
	 * Documents whose audience the current limit cut, for the report screens.
	 *
	 * Only records made under the limit in force now: after the limit changes an
	 * older record no longer says whether the audience still exceeds it, and the
	 * next expansion of that document records it afresh if it does.
	 *
	 * @return array<int,int> Document ID => the limit that cut its audience.
	 */
	public static function get_truncated_documents(): array {
		$max = self::max_audience_users();

		return array_filter(
			self::truncation_records(),
			static fn( int $limit ): bool => $limit === $max
		);
	}

	/**
	 * Record, once per distinct role set per request, that the ceiling excluded users.
	 *
	 * Called from every path that truncates, so the trace cannot be skipped by
	 * the one that happens to cap last.
	 *
	 * @param array<int,string> $roles Role slugs whose combined audience was cut.
	 * @param int               $max   The ceiling that applied.
	 */
	private static function record_truncation( array $roles, int $max ): void {
		// This runs inside per-document loops and must not flood the log. The same
		// key as the expansion memo: one role set is one entry, in whatever order or
		// multiplicity it was named.
		$signature = self::role_set_key( $roles );
		if ( isset( self::$truncation_logged[ $signature ] ) ) {
			return;
		}
		self::$truncation_logged[ $signature ] = true;

		Event_Log::warning(
			'audience_truncated',
			array(
				'roles' => self::role_set( $roles ),
				'limit' => $max,
				// Bulk reports, KPIs and reminders cover the first N users by
				// ID; the single-user obligation check applies no ceiling.
				'scope' => 'bulk_audiences_only',
			)
		);
	}

	/**
	 * The users holding any of the given roles, under the audience ceiling.
	 *
	 * For callers outside document-audience resolution that still need a
	 * role → users expansion (the approver-role recipients of an approval
	 * request): same chokepoint, so the cap and its truncation record apply.
	 *
	 * A caller that reports on the audience (the compliance report) passes
	 * `$truncated` to learn whether the ceiling cut the list; the others ignore it.
	 *
	 * @param array<int,string> $roles     Role slugs.
	 * @param bool|null         $truncated Out: whether the ceiling excluded users. Set on return.
	 * @return int[] User IDs, ascending.
	 */
	public static function get_user_ids_for_roles( array $roles, ?bool &$truncated = null ): array {
		$cut = false;

		// Fresh read, as before: this helper serves recipient lists and shortcodes,
		// not the per-document loops the shared expansion exists for.
		$ids       = self::expand_roles_to_user_ids( $roles, $cut, false );
		$truncated = $cut;

		return $ids;
	}

	/**
	 * Per-request cache of role-set expansions, keyed by "{roles_hash}|{ceiling}".
	 *
	 * Holds at most one ID array (bounded by the ceiling) per distinct role set.
	 * The key carries no blog ID: {@see flush_cache()} runs on `switch_blog`, so
	 * the memo never answers for another site (F-S19-02).
	 *
	 * @var array<string, array{ids:int[],truncated:bool}>
	 */
	private static array $role_expansion_cache = array();

	/**
	 * Per-request cache of resolved audiences, keyed by {@see audience_key()}.
	 *
	 * An audience is a function of its role set, its lists, the ceiling and the
	 * site, never of the document naming it, so documents sharing an audience
	 * share one entry and memory follows the distinct audiences, not the
	 * documents (S37-01). `truncated` lets a hit keep each document's own
	 * truncation record. The key carries no blog ID: {@see flush_cache()} runs on
	 * `switch_blog`, so the memo never answers for another site (F-S19-02). A
	 * same-request list edit drops it ({@see forget_list_members()},
	 * {@see forget_list_status()}).
	 *
	 * @var array<string, array{ids:int[],truncated:bool}>
	 */
	private static array $resolve_cache = array();

	/**
	 * Get the document's configured target roles.
	 *
	 * @param int $document_id Document post ID.
	 * @return string[]
	 */
	public static function get_target_roles( int $document_id ): array {
		// D-8: the role store reads the terms; this row is the fallback when the
		// store is not loaded.
		if ( class_exists( Ack_Role_Store::class, false ) ) {
			return Ack_Role_Store::get( $document_id );
		}
		$roles = get_post_meta( $document_id, self::META_TARGET_ROLES, true );
		if ( ! is_array( $roles ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'sanitize_key', $roles ) ) );
	}

	/**
	 * Load many documents' acknowledgement roles and audiences in two queries.
	 *
	 * Both lists are terms of taxonomies attached to no post type (D-8b),
	 * which neither update_meta_cache() nor WP_Query primes, so a loop over
	 * documents that reads them ({@see get_target_roles()}, the view test of
	 * Acknowledgements::get_required_user_ids()) would cost a query per
	 * document.
	 *
	 * @param int[] $document_ids Document post IDs.
	 */
	public static function prime_role_terms( array $document_ids ): void {
		if ( ! class_exists( Ack_Role_Store::class, false ) ) {
			return;
		}
		Ack_Role_Store::prime( $document_ids );
		Audience_Store::prime( $document_ids );
	}

	/**
	 * J8 — the roles of a submitted list to store: the registered roles
	 * sanitize_role_list() kept, plus every submitted entry the post already
	 * lists, so a role deleted from the site stays on the documents that name
	 * it (they stay restricted) instead of being dropped as unknown, which
	 * would open a document restricted to that role alone.
	 *
	 * Only a role already stored can survive this way: a new unknown slug is
	 * still refused, as sanitize_role_list() refuses it.
	 *
	 * @param array<int,string> $clean     sanitize_role_list() of the submission.
	 * @param mixed             $submitted The submitted list.
	 * @param array<int,string> $stored    The post's stored list (Role_Terms::editable()).
	 * @return array<int,string>
	 */
	public static function keep_listed_roles( array $clean, $submitted, array $stored ): array {
		if ( ! is_array( $submitted ) ) {
			return $clean;
		}
		$kept = $clean;
		foreach ( $submitted as $slug ) {
			if ( is_string( $slug ) && '' !== $slug && in_array( $slug, $stored, true ) ) {
				$kept[] = $slug;
			}
		}

		return array_values( array_unique( $kept ) );
	}

	/**
	 * Get the document's configured target user-list IDs.
	 *
	 * The stored configuration, whatever each list's status: an unpublished list
	 * stays named here and binds no one until it is published again
	 * ({@see get_user_list_member_ids()}).
	 *
	 * @param int $document_id Document post ID.
	 * @return int[]
	 */
	public static function get_target_user_lists( int $document_id ): array {
		$ids = get_post_meta( $document_id, self::META_TARGET_USER_LISTS, true );
		if ( ! is_array( $ids ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'absint', $ids ) ) );
	}

	/**
	 * The memo key of one audience: {@see $resolve_cache}.
	 *
	 * Role order never changes who an audience holds, so the canonical set is
	 * hashed. List order is kept: it is the order of the listed members in the
	 * answer. The ceiling is in the key because it is filterable and a setting,
	 * as it is for {@see $role_expansion_cache}.
	 *
	 * @param array<int,string> $roles Role slugs, in any order.
	 * @param int[]             $lists User-list post IDs.
	 * @param int               $max   The ceiling in force.
	 * @return string
	 */
	private static function audience_key( array $roles, array $lists, int $max ): string {
		return md5( (string) wp_json_encode( array( self::role_set( $roles ), $lists ) ) ) . '|' . $max;
	}

	/**
	 * Resolve the document's full required-ack audience as a deduplicated
	 * array of user IDs.
	 *
	 * Caches per request by audience, not by document ({@see $resolve_cache}), so
	 * the same expansion isn't repeated in tight loops (e.g. KPI batch). The
	 * truncation record is per document, so a memo hit still updates it.
	 *
	 * @param int $document_id Document post ID.
	 * @return int[]
	 */
	public static function get_target_user_ids( int $document_id ): array {
		$roles = self::get_target_roles( $document_id );
		$lists = self::get_target_user_lists( $document_id );
		if ( empty( $roles ) && empty( $lists ) ) {
			self::note_document_truncation( $document_id, false );
			return array();
		}
		$key = self::audience_key( $roles, $lists, self::max_audience_users() );
		if ( isset( self::$resolve_cache[ $key ] ) ) {
			self::note_document_truncation( $document_id, self::$resolve_cache[ $key ]['truncated'] );
			return self::$resolve_cache[ $key ]['ids'];
		}

		// Before the members are read: an entry naming a list must never exist unwatched.
		if ( ! empty( $lists ) ) {
			self::watch_list_member_writes();
		}

		$ids       = array();
		$truncated = false;
		foreach ( self::expand_roles_to_user_ids( $roles, $truncated ) as $uid ) {
			$ids[ $uid ] = $uid;
		}
		self::note_document_truncation( $document_id, $truncated );
		foreach ( $lists as $list_id ) {
			foreach ( self::get_user_list_member_ids( $list_id ) as $uid ) {
				$ids[ $uid ] = $uid;
			}
		}

		$resolved                    = array_values( $ids );
		self::$resolve_cache[ $key ] = array(
			'ids'       => $resolved,
			'truncated' => $truncated,
		);
		return $resolved;
	}

	/**
	 * Resolve the target audiences for many documents at once.
	 *
	 * Behaviour-identical to calling {@see get_target_user_ids()} per document,
	 * but resolves each role → user-ID set once per UNIQUE role across the whole
	 * batch (one grouped user query per distinct role) instead of one
	 * `role__in` usermeta scan per document. On a compliance surface where every
	 * row targets the same audience this turns N `wp_usermeta` scans into a
	 * handful. (PERF-01 / PERF-02.)
	 *
	 * Reads and fills the memo the single resolver uses ({@see $resolve_cache}):
	 * only an audience the request has not resolved yet is built, once however
	 * many documents name it, and every document holding it shares one array
	 * until a caller changes its copy (S37-01). The truncation record stays per
	 * document, written once for the batch.
	 *
	 * It primes the two keys that decide an audience and the role terms, and no
	 * other meta of the documents (S34-06): a caller that goes on to read more of
	 * them, the view test's gate keys included, primes those itself.
	 *
	 * @param int[] $document_ids Document post IDs.
	 * @return array<int,int[]> Map of document_id => deduplicated user-ID array.
	 */
	public static function get_target_user_ids_bulk( array $document_ids ): array {
		$batch = self::resolve_documents( $document_ids );
		if ( array() === $batch['documents'] ) {
			return array();
		}

		$result  = array();
		$changes = array(); // Document ID => cut, applied to the record once after the loop.
		foreach ( $batch['documents'] as $doc_id ) {
			$entry              = isset( $batch['keys'][ $doc_id ] ) ? $batch['entries'][ $batch['keys'][ $doc_id ] ] : null;
			$result[ $doc_id ]  = $entry['ids'] ?? array();
			$changes[ $doc_id ] = $entry['truncated'] ?? false;
		}

		// F-S29-03 — one lock and at most one option write for the whole batch.
		self::note_document_truncations( $changes );

		return $result;
	}

	/**
	 * The users of every given document's audience, as one set.
	 *
	 * For a caller that needs who is asked of ANY of the documents and not which
	 * document asks them (the Reports tab's user picker). It resolves exactly as
	 * {@see get_target_user_ids_bulk()} does, from the same memo, ceiling and
	 * truncation record (so the set is the union of that map), and unions the
	 * DISTINCT audiences once each instead of walking documents x users.
	 *
	 * It primes only the two meta keys that decide an audience (and the role
	 * terms), never every meta row of every document: the caller lists a whole
	 * library, and nothing it does reads another key.
	 *
	 * @internal
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $document_ids Document post IDs.
	 * @return int[] Distinct user IDs, in the order their audiences first name them.
	 */
	public static function get_target_user_ids_union( array $document_ids ): array {
		$batch = self::resolve_documents( $document_ids );
		if ( array() === $batch['documents'] ) {
			return array();
		}

		$union   = array();
		$changes = array(); // Document ID => cut, applied to the record once.
		$seen    = array(); // Audience keys already unioned.
		foreach ( $batch['documents'] as $doc_id ) {
			if ( ! isset( $batch['keys'][ $doc_id ] ) ) {
				$changes[ $doc_id ] = false;
				continue;
			}

			$key                = $batch['keys'][ $doc_id ];
			$changes[ $doc_id ] = $batch['entries'][ $key ]['truncated'];
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			foreach ( $batch['entries'][ $key ]['ids'] as $user_id ) {
				$union[ (int) $user_id ] = true;
			}
		}

		self::note_document_truncations( $changes );

		return array_keys( $union );
	}

	/**
	 * The target audiences of many documents, limited to some users.
	 *
	 * For a caller that holds a batch of people and needs only theirs (the mail
	 * queue's compliance drain). Every document's answer is its
	 * {@see get_target_user_ids_bulk()} audience restricted to the given users, in
	 * the audience's own order, so a limited answer cannot differ from the whole
	 * one: the ceiling, the truncation record and the listed members all come from
	 * the same memo entries (S37-01), and no audience is built a second way.
	 *
	 * Each DISTINCT audience is filtered once, however many documents hold it, and
	 * those documents share the filtered array until a caller changes its copy. The
	 * cost is the documents plus the distinct audiences once each, with the
	 * resolution itself paid on the first call of a request only; it is not the
	 * size of the batch's people.
	 *
	 * @param int[] $document_ids Document post IDs.
	 * @param int[] $user_ids     User IDs to keep.
	 * @return array<int,int[]> Map of document_id => the users of its audience among $user_ids.
	 *                          A document with no audience, or none of the users, maps to an empty array.
	 */
	public static function get_target_user_ids_for_users( array $document_ids, array $user_ids ): array {
		$batch = self::resolve_documents( $document_ids );
		if ( array() === $batch['documents'] ) {
			return array();
		}

		$wanted   = array_flip( array_map( 'intval', $user_ids ) );
		$filtered = array(); // Audience key => its members among $wanted.
		$result   = array();
		$changes  = array();
		foreach ( $batch['documents'] as $doc_id ) {
			if ( ! isset( $batch['keys'][ $doc_id ] ) ) {
				$result[ $doc_id ]  = array();
				$changes[ $doc_id ] = false;
				continue;
			}

			$key = $batch['keys'][ $doc_id ];
			if ( ! isset( $filtered[ $key ] ) ) {
				$filtered[ $key ] = array() === $wanted
					? array()
					: array_values(
						array_filter(
							$batch['entries'][ $key ]['ids'],
							static fn( $user_id ): bool => isset( $wanted[ (int) $user_id ] )
						)
					);
			}
			$result[ $doc_id ]  = $filtered[ $key ];
			$changes[ $doc_id ] = $batch['entries'][ $key ]['truncated'];
		}

		self::note_document_truncations( $changes );

		return $result;
	}

	/**
	 * Find each document's audience entry, building the ones the memo does not hold.
	 *
	 * The shared first half of the bulk resolvers.
	 *
	 * @param int[] $document_ids Document post IDs.
	 * @return array{documents:int[],keys:array<int,string>,entries:array<string,array{ids:int[],truncated:bool}>}
	 *         The cleaned document IDs, each document's audience key (none for a document with
	 *         no audience), and the memo entry of every key.
	 */
	private static function resolve_documents( array $document_ids ): array {
		$document_ids = array_values( array_unique( array_map( 'absint', $document_ids ) ) );
		$document_ids = array_values( array_filter( $document_ids ) );
		if ( empty( $document_ids ) ) {
			return array(
				'documents' => array(),
				'keys'      => array(),
				'entries'   => array(),
			);
		}

		// The two audience keys of every doc in one query, so the per-doc reads
		// below are memory, and the role terms the roles below and the callers'
		// view test read (D-8). Not core's meta cache: it is all-keys-per-post,
		// and its changelog blobs are the weight of a whole-library read.
		Visibility::instance()->prime_meta_keys( $document_ids, self::PREDICATE_META_KEYS );
		self::prime_role_terms( $document_ids );

		$max      = self::max_audience_users();
		$doc_keys = array(); // Document ID => audience key; none for a document with no audience.
		$entries  = array(); // Audience key => its memo entry, for this batch.
		$missing  = array(); // Audience key => the roles and lists to build it from.
		foreach ( $document_ids as $doc_id ) {
			$roles = self::get_target_roles( $doc_id );
			$lists = self::get_target_user_lists( $doc_id );
			if ( empty( $roles ) && empty( $lists ) ) {
				continue;
			}

			$key                 = self::audience_key( $roles, $lists, $max );
			$doc_keys[ $doc_id ] = $key;
			if ( isset( self::$resolve_cache[ $key ] ) ) {
				$entries[ $key ] = self::$resolve_cache[ $key ];
			} elseif ( ! isset( $missing[ $key ] ) ) {
				$missing[ $key ] = array(
					'roles' => $roles,
					'lists' => $lists,
				);
			}
		}

		$entries += self::resolve_audiences( $missing, $max );

		return array(
			'documents' => $document_ids,
			'keys'      => $doc_keys,
			'entries'   => $entries,
		);
	}

	/**
	 * Build the audiences the memo does not hold, and store them in it.
	 *
	 * @param array<string, array{roles:array<int,string>,lists:int[]}> $audiences Audience key => what it names.
	 * @param int                                                       $max       The ceiling in force.
	 * @return array<string, array{ids:int[],truncated:bool}> Audience key => its memo entry.
	 */
	private static function resolve_audiences( array $audiences, int $max ): array {
		$all_roles = array();
		$all_lists = array();
		foreach ( $audiences as $audience ) {
			foreach ( $audience['roles'] as $role ) {
				$all_roles[ $role ] = true;
			}
			foreach ( $audience['lists'] as $list_id ) {
				$all_lists[ (int) $list_id ] = true;
			}
		}

		// Resolve each distinct role / list ONCE (the whole point of the batch).
		$role_map     = array();
		$role_was_cut = array();
		foreach ( array_keys( $all_roles ) as $role ) {
			// F1-06 — same chokepoint as the per-document resolver, so the cap
			// and its truncation record cannot drift between the two paths.
			$cut                   = false;
			$role_map[ $role ]     = self::expand_roles_to_user_ids( array( $role ), $cut );
			$role_was_cut[ $role ] = $cut;
		}
		$list_map = array();
		if ( array() !== $all_lists ) {
			// Before the members are read: an entry naming a list must never exist unwatched.
			self::watch_list_member_writes();
			// F-S19-01 — every distinct list's post row in one query: membership is
			// gated on the list being published, which reads the row. The members
			// meta is read per list straight after, so it is primed in the same pass.
			_prime_post_caches( array_keys( $all_lists ), false, true );
		}
		foreach ( array_keys( $all_lists ) as $list_id ) {
			$list_map[ (int) $list_id ] = self::get_user_list_member_ids( (int) $list_id );
		}

		$entries = array();
		foreach ( $audiences as $key => $audience ) {
			// F11-10 — cap the UNION of the audience's roles, exactly as the
			// single-document path does. Capping each role separately and then
			// merging let a multi-role document exceed the ceiling here, so which
			// audience a surface saw depended on whether it resolved in bulk or
			// singly. Each role set above is its first $max users by ID, so the
			// first $max of their ascending union is the first $max of the whole
			// union: identical to get_target_user_ids().
			$role_ids = array();
			// A role cut by its own expansion leaves this audience cut too, even
			// when the union then lands exactly on the ceiling.
			$truncated = false;
			foreach ( $audience['roles'] as $role ) {
				$truncated = $truncated || ! empty( $role_was_cut[ $role ] );
				foreach ( $role_map[ $role ] ?? array() as $uid ) {
					$role_ids[ $uid ] = $uid;
				}
			}
			$role_ids = array_values( $role_ids );
			sort( $role_ids );
			if ( count( $role_ids ) > $max ) {
				$role_ids  = array_slice( $role_ids, 0, $max );
				$truncated = true;
				self::record_truncation( $audience['roles'], $max );
			}

			$ids = array();
			foreach ( $role_ids as $uid ) {
				$ids[ $uid ] = $uid;
			}
			foreach ( $audience['lists'] as $list_id ) {
				foreach ( $list_map[ (int) $list_id ] ?? array() as $uid ) {
					$ids[ $uid ] = $uid;
				}
			}

			$entries[ $key ]             = array(
				'ids'       => array_values( $ids ),
				'truncated' => $truncated,
			);
			self::$resolve_cache[ $key ] = $entries[ $key ];
		}

		return $entries;
	}

	/**
	 * Whether the given user is targeted by the document's ack
	 * configuration (role match OR user-list membership).
	 *
	 * Optimisation: avoids materialising the full audience for the
	 * common single-user case — only checks the user's roles vs the
	 * document's target_roles and the user's ID vs each target list's
	 * members.
	 *
	 * This is the audience truth for one user, so it applies NO audience
	 * ceiling: the ceiling ({@see max_audience_users()}) bounds the memory the
	 * bulk resolvers use, and per-user obligations still apply past it.
	 *
	 * @param int $document_id Document post ID.
	 * @param int $user_id WP user ID.
	 * @return bool
	 */
	public static function user_is_targeted( int $document_id, int $user_id ): bool {
		if ( $user_id <= 0 ) {
			return false;
		}
		$roles = self::get_target_roles( $document_id );
		$lists = self::get_target_user_lists( $document_id );
		if ( empty( $roles ) && empty( $lists ) ) {
			return false;
		}
		if ( ! empty( $roles ) ) {
			$user = get_userdata( $user_id );
			if ( $user && ! empty( array_intersect( $roles, (array) $user->roles ) ) ) {
				return true;
			}
		}
		foreach ( $lists as $list_id ) {
			if ( isset( self::user_list_member_set( $list_id )[ $user_id ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A user list's members as a lookup set, built once per request per list.
	 *
	 * The per-user test runs inside (document, user) pair loops, and each call used
	 * to read the list's meta (unserialised by core on every read) and scan it
	 * linearly. A same-request edit of the list's members drops the set
	 * ({@see forget_list_members()}), so the answer is never stale.
	 *
	 * @param int $list_id User-list post ID.
	 * @return array<int,int> User ID => slot; test with isset().
	 */
	private static function user_list_member_set( int $list_id ): array {
		$blog_id = (int) get_current_blog_id();
		if ( isset( self::$list_member_sets[ $blog_id ][ $list_id ] ) ) {
			return self::$list_member_sets[ $blog_id ][ $list_id ];
		}

		self::watch_list_member_writes();
		$set = array_flip( self::get_user_list_member_ids( $list_id ) );

		self::$list_member_sets[ $blog_id ][ $list_id ] = $set;
		return $set;
	}

	/**
	 * Register, once, the listeners that keep the membership sets and the audience
	 * memo honest.
	 *
	 * Lazy: nothing is hooked until a set or a memo entry naming a list exists, so a
	 * request that resolves no list pays nothing.
	 */
	private static function watch_list_member_writes(): void {
		if ( false !== has_action( 'updated_post_meta', array( self::class, 'forget_list_members' ) ) ) {
			return;
		}
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'forget_list_members' ), 10, 3 );
		}
	}

	/**
	 * Drop a user list's membership set, and the audience memo, when its members
	 * meta changes.
	 *
	 * Hooked to core's added/updated/deleted_post_meta, which pass the meta ID(s),
	 * the post ID and the meta key; key-guarded so any other post meta is ignored.
	 * The memo's keys are hashes, so which entries name the list cannot be told and
	 * all of them go; the role expansions do not hold list members and stay.
	 *
	 * @internal Hook callback.
	 *
	 * @param mixed $meta_id   Meta ID, or IDs when deleted. Unused.
	 * @param mixed $object_id Post ID.
	 * @param mixed $meta_key  Meta key.
	 */
	public static function forget_list_members( $meta_id, $object_id = 0, $meta_key = '' ): void {
		unset( $meta_id );
		if ( self::LIST_MEMBERS_META !== $meta_key ) {
			return;
		}
		unset( self::$list_member_sets[ (int) get_current_blog_id() ][ (int) $object_id ] );
		self::$resolve_cache = array();
	}

	/**
	 * Drop the audience memos when a user list's status changes.
	 *
	 * Only a published list binds an audience ({@see get_user_list_member_ids()}),
	 * so trashing, unpublishing or re-publishing a list changes every audience that
	 * names it. The resolved audiences are memoised by the documents' stored list
	 * IDs, which do not change, so the memos are dropped here for a later read in
	 * the same request to see the new status.
	 *
	 * @internal Hook callback for core's `transition_post_status`.
	 *
	 * @param mixed $new_status New post status.
	 * @param mixed $old_status Old post status.
	 * @param mixed $post       The post whose status changed.
	 */
	public static function forget_list_status( $new_status, $old_status, $post = null ): void {
		if ( $new_status === $old_status || ! $post instanceof \WP_Post || self::LIST_CPT !== $post->post_type ) {
			return;
		}
		self::flush_cache();
	}

	/**
	 * Get the member IDs for a single user list. Thin wrapper over the
	 * User_List CPT helper, with safe defaults when the class isn't
	 * loaded (defensive — User_List loads in normal Free bootstrap).
	 *
	 * F-S19-01 (D0070) — only a PUBLISHED user list binds an audience. A list in
	 * the Trash, a draft or any other unpublished list resolves to no members here,
	 * the one gate every resolver path (single, bulk, per-user) goes through. The
	 * document keeps the list's ID ({@see get_target_user_lists()}), so publishing
	 * the list again restores its members. {@see User_List::get_members()} stays
	 * unfiltered: the list's own edit screen shows the members of a draft.
	 *
	 * @param int $list_id User-list post ID.
	 * @return int[]
	 */
	public static function get_user_list_member_ids( int $list_id ): array {
		if ( $list_id <= 0 ) {
			return array();
		}
		$list = get_post( $list_id );
		if ( ! $list instanceof \WP_Post || self::LIST_CPT !== $list->post_type || 'publish' !== $list->post_status ) {
			return array();
		}
		if ( class_exists( __NAMESPACE__ . '\\User_List' ) ) {
			return User_List::instance()->get_members( $list_id );
		}
		// Fallback path — read the meta directly if User_List isn't loaded
		// (e.g. unit tests, partial bootstrap).
		$members = get_post_meta( $list_id, self::LIST_MEMBERS_META, true );
		if ( ! is_array( $members ) ) {
			return array();
		}
		return array_values( array_filter( array_map( 'absint', $members ) ) );
	}

	/**
	 * Reset the per-request cache. Used by tests and by save handlers
	 * that mutate target_roles / target_user_lists meta within the
	 * same request.
	 *
	 * Also hooked to core's `switch_blog` (registered in Plugin), which fires for
	 * `switch_to_blog()` and `restore_current_blog()`: every memo here holds one
	 * site's answers (F-S19-02).
	 */
	public static function flush_cache(): void {
		self::$resolve_cache         = array();
		self::$role_expansion_cache  = array();
		self::$truncations           = null;
		self::$list_member_sets      = array();
	}
}
