<?php
/**
 * Meta Fields — Meta sanitize callbacks
 *
 * Extracted from class-meta-fields.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-refusal.php';

trait Meta_Fields_Sanitize_Trait {

	/**
	 * Most documents the FAQ "Related Document" picker lists. The query asks for one
	 * more so a surplus row proves the list is incomplete and a hint says so.
	 */
	private const FAQ_SOURCE_LIMIT = 200;

	/**
	 * The FAQ source search: its AJAX action, which is also its nonce action, the
	 * most matches one request answers, and the most reads one request may make, so
	 * a user who may pick few documents cannot walk the library in one request.
	 */
	private const FAQ_SOURCE_SEARCH_ACTION      = 'dpma_search_faq_sources';
	private const FAQ_SOURCE_SEARCH_SIZE        = 20;
	private const FAQ_SOURCE_SEARCH_MAX_BATCHES = 20;

	/**
	 * Review cycle (days) stored for an empty or invalid value, and the longest cycle
	 * kept; the classic box's `max` and the settings' default period agree.
	 */
	private const REVIEW_CYCLE_DEFAULT = 365;
	private const REVIEW_CYCLE_MAX     = 3650;

	/**
	 * Sanitize review cycle (days)
	 *
	 * @param mixed $value Value to sanitize.
	 * @return int 1..REVIEW_CYCLE_MAX; REVIEW_CYCLE_DEFAULT when empty, zero, negative or not a number.
	 */
	public function sanitize_meta_review_cycle( $value ): int {
		// F-S41-02, F-S42-07 — absint() is a coercion, not a validator: absint( -30 ) is
		// 30, a different valid period. The classic box allows 1..3650 days; the same
		// bounds hold for every writer (REST, import), with the default for a value
		// that is not a positive number. REST also rejects a negative earlier through
		// the schema minimum (see get_rest_schema_for_meta()).
		$days = is_numeric( $value ) ? (int) $value : 0;

		return $days > 0 ? min( self::REVIEW_CYCLE_MAX, $days ) : self::REVIEW_CYCLE_DEFAULT;
	}

	/**
	 * Sanitize next review date
	 *
	 * @param mixed $value Value to sanitize.
	 * @return string
	 */
	public function sanitize_meta_next_review_date( $value ): string {
		return $this->sanitize_calendar_day( $value );
	}

	/**
	 * Validate a calendar day stored as `Y-m-d`.
	 *
	 * The date meta keys are REST-writable and compared as text and cast as SQL
	 * DATE downstream, so a free-form string either dropped the document from
	 * every list or sorted after today and hid it as "not yet effective"
	 * (F23-05). A value is kept only when it is a real day that formats back to
	 * exactly what was submitted, which also refuses roll-overs such as
	 * 2026-02-31.
	 *
	 * @param mixed $value Value to validate.
	 * @return string The same `Y-m-d` day, or '' when it is empty or not a real day.
	 */
	private function sanitize_calendar_day( $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$value = sanitize_text_field( $value );
		if ( '' === $value ) {
			return '';
		}

		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $value, wp_timezone() );

		return ( false !== $day && $day->format( 'Y-m-d' ) === $value ) ? $value : '';
	}

	/**
	 * Sanitize audience
	 *
	 * @param mixed $value Value to sanitize.
	 * @return array
	 */
	public function sanitize_meta_audience( $value ): array {
		// F6-03 — array_map() sanitises VALUES only; keys passed through
		// untouched, and nothing checked the slugs against real roles.
		// Audience::sanitize_role_list() discards keys, validates against
		// registered roles and de-duplicates.
		// D-8 J8 — a store write (Role_Terms::save()) keeps every role key it was
		// given, whose input the caller validated: a role deleted from the site
		// stays on the post that lists it, which stays restricted.
		if ( class_exists( Audience_Store::class, false ) && Audience_Store::writing_verbatim() ) {
			return Audience_Store::sanitized_listed( $value );
		}
		return \Dpma\Audience::sanitize_role_list( $value );
	}

	/**
	 * Sanitize document owner.
	 *
	 * The value is the slug of an owner title configured in the settings
	 * (`dpma_document_owner_roles`, slug => label), never a person: the person is
	 * resolved through the owner assignments. Anything else is stored as empty,
	 * from every surface that writes the key (the classic box, REST, an import).
	 * The classic save does not rewrite a value that has not changed, so a stored
	 * title since removed from the settings is not blanked by an unrelated save.
	 *
	 * @param mixed $value Value to sanitize.
	 * @return string
	 */
	public function sanitize_meta_document_owner( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$slug  = sanitize_text_field( (string) $value );
		$roles = get_option( 'dpma_document_owner_roles', array() );

		return '' !== $slug && is_array( $roles ) && array_key_exists( $slug, $roles ) ? $slug : '';
	}

	/**
	 * Sanitize confidentiality classification
	 *
	 * @param mixed $value Value to sanitize.
	 * @return string
	 */
	public function sanitize_meta_confidentiality( $value ): string {
		if ( ! is_string( $value ) ) {
			// F-S41-03 — type-check before any cast: an array or object is not a level.
			return '';
		}
		$allowed = array( 'public', 'internal', 'confidential', 'restricted' );
		$value   = sanitize_key( $value );
		return in_array( $value, $allowed, true ) ? $value : '';
	}

	/**
	 * Sanitize ack required
	 *
	 * @param mixed $value Value to sanitize.
	 * @return bool
	 */
	public function sanitize_meta_ack_required( $value ): bool {
		return (bool) $value;
	}

	/**
	 * Sanitize ack target roles
	 *
	 * @param mixed $value Value to sanitize.
	 * @return array
	 */
	public function sanitize_meta_ack_target_roles( $value ): array {
		// F6-03 — array_map() sanitises VALUES only; keys passed through
		// untouched, and nothing checked the slugs against real roles.
		// Audience::sanitize_role_list() discards keys, validates against
		// registered roles and de-duplicates.
		// D-8 J8 — a store write (Role_Terms::save()) keeps every role key it was
		// given, whose input the caller validated: a role deleted from the site
		// stays on the post that lists it, which stays restricted.
		if ( class_exists( Ack_Role_Store::class, false ) && Ack_Role_Store::writing_verbatim() ) {
			return Ack_Role_Store::sanitized_listed( $value );
		}
		return \Dpma\Audience::sanitize_role_list( $value );
	}

	/**
	 * Sanitize related document IDs — Related_Documents is the one
	 * validator. Named for `_dpma_related_documents` with the leading
	 * underscore preserved (resolve_meta_sanitizer()).
	 *
	 * @param mixed $value Value to sanitize.
	 * @return int[]
	 */
	public function sanitize_meta__related_documents( $value ): array {
		return Related_Documents::sanitize_ids( $value );
	}

	/**
	 * Sanitize ack target user-list ids (G15). Filter to existing
	 * `dpma_user_list` posts so the saved meta only references valid
	 * lists.
	 *
	 * @param mixed $value Value to sanitize.
	 * @return int[]
	 */
	public function sanitize_meta_ack_target_user_lists( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}
		// Resolve every posted ID's post row in one query; get_post_type() below then
		// reads the object cache instead of querying once per ID. No terms or meta needed.
		$ids = array();
		foreach ( $value as $maybe_id ) {
			$id = absint( $maybe_id );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}
		if ( $ids ) {
			_prime_post_caches( array_values( $ids ), false, false );
		}

		$out = array();
		foreach ( $value as $maybe_id ) {
			$id = absint( $maybe_id );
			if ( $id <= 0 ) {
				continue;
			}
			if ( get_post_type( $id ) !== \Dpma\User_List::CPT ) {
				continue;
			}
			$out[ $id ] = $id;
		}
		return array_values( $out );
	}

	/**
	 * Sanitize ack renewal days
	 *
	 * @param mixed $value Value to sanitize.
	 * @return int
	 */
	public function sanitize_meta_ack_renewal_days( $value ): int {
		// XD-php-014 — absint() is a coercion, not a validator: absint( -5 ) is 5, a
		// different valid renewal period. A negative (or non-numeric) value is stored
		// as 0, "no renewal period set", and REST rejects it earlier through the
		// schema minimum (see get_rest_schema_for_meta()).
		return ( is_numeric( $value ) && (int) $value > 0 ) ? (int) $value : 0;
	}

	/**
	 * Sanitize ack expiry type
	 *
	 * @param mixed $value Value to sanitize.
	 * @return string
	 */
	public function sanitize_meta_ack_expiry_type( $value ): string {
		$value = is_string( $value ) ? $value : 'days';
		return in_array( $value, array( 'days', 'date', 'schedule' ), true ) ? $value : 'days';
	}

	/**
	 * Sanitize ack expiry date (MM-DD, no year — recurring annual date).
	 *
	 * A real calendar day only: a format-only check let 02-30 through to roll over into March.
	 *
	 * @param mixed $value Value to sanitize.
	 * @return string
	 */
	public function sanitize_meta_ack_expiry_date( $value ): string {
		$value = is_string( $value ) ? $value : '';
		return ( '' !== $value && Clock::is_month_day( $value ) ) ? $value : '';
	}

	/**
	 * Sanitize ack expiry schedule (the stable id of a schedule in `dpma_ack_schedules`).
	 *
	 * Not checked against the current schedules: an id whose schedule was
	 * deleted must stay stored as itself, so the editor can show it as missing,
	 * rather than be coerced to 0 (another schedule's id).
	 *
	 * @param mixed $value Value to sanitize.
	 * @return int
	 */
	public function sanitize_meta_ack_expiry_schedule( $value ): int {
		return absint( $value );
	}

	/**
	 * Sanitize current version
	 *
	 * @param mixed $value Value to sanitize.
	 * @return string
	 */
	public function sanitize_meta_current_version( $value ): string {
		return sanitize_text_field( $value );
	}

	/**
	 * Sanitize the changelog audit trail.
	 *
	 * This is the registered sanitize callback for `dpma_changelog` — the
	 * declared trust boundary behind the plugin's tamper-evidence claim. It
	 * used to `return $value` untouched for any array: no shape check, no field
	 * sanitisation, no depth limit. Nothing exploits it today because every
	 * known writer happens to build its array server-side, but a
	 * boundary that enforces nothing protects no future writer — an extension,
	 * an importer, a `wp eval` — from inheriting zero protection (F6-08).
	 *
	 * WHAT THIS GUARANTEES: the stored value is a list of flat-ish arrays whose
	 * leaves are safe scalars. No objects, no HTML in text fields, no unbounded
	 * nesting.
	 *
	 * It drops exactly one RECOGNISED key, `staged_content` (see
	 * sanitize_changelog_entry()).
	 *
	 * WHAT IT DELIBERATELY DOES NOT DO: drop unrecognised keys. This is an
	 * AUDIT TRAIL: an entry written by an older or newer release of this plugin,
	 * by an importer or by a `wp eval` repair may carry fields this release does
	 * not name, and silently deleting them on the next save would be data loss
	 * strictly worse than the laxity being fixed. Unknown keys are therefore
	 * kept and sanitised, not discarded — except a key whose value sanitises to
	 * nothing (see sanitize_changelog_entry()), which is not stored empty. This
	 * is a structural guarantee, not a schema validator, and saying so is the
	 * point.
	 *
	 * @param mixed $value Value to sanitize.
	 * @return array
	 */
	public function sanitize_meta_changelog( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$clean = array();

		foreach ( $value as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$clean[] = self::sanitize_changelog_entry( $entry );
		}

		// Appending with [] re-indexes by construction, which matters: the
		// changelog is an ordered list, and a sparse or string-keyed array here
		// would break every `$changelog[ $index ]` lookup in the AJAX handlers.
		return $clean;
	}

	/**
	 * Sanitise one changelog entry.
	 *
	 * @param array $entry Raw entry.
	 * @return array
	 */
	private static function sanitize_changelog_entry( array $entry ): array {
		// A user ID only. Free text names no account, so it is not an attribution
		// the audit trail can stand behind: it is stored as 0 (no user).
		$user_ref_keys = array( 'author', 'approved_by' );
		$textarea_keys = array( 'description', 'note' );

		$clean = array();

		foreach ( $entry as $key => $field ) {
			$key = sanitize_key( (string) $key );

			if ( '' === $key ) {
				continue;
			}

			if ( in_array( $key, $user_ref_keys, true ) ) {
				$clean[ $key ] = is_int( $field ) || ( is_string( $field ) && ctype_digit( $field ) ) ? (int) $field : 0;
				continue;
			}

			if ( 'staged_content' === $key ) {
				// The one known key that is dropped: a full copy of the document
				// body awaiting approval. It belongs in `_dpma_pending_version`
				// only — an audit trail that duplicates every approved document
				// is unbounded meta growth, and it was never a string, so keeping
				// it here would store "Array" (OOS-05).
				continue;
			}

			if ( in_array( $key, $textarea_keys, true ) ) {
				// F-S31-05 — the type guard comes first: an array cast to a string
				// stored "Array", and an object without __toString threw. A
				// non-scalar has no meaning as a description, so it is dropped like
				// the object branch below drops it.
				if ( ! is_scalar( $field ) && null !== $field ) {
					continue;
				}
				$clean[ $key ] = sanitize_textarea_field( (string) $field );
				continue;
			}

			if ( is_array( $field ) ) {
				// One level of nesting, flattened to safe scalars. Deeper
				// structures are not part of any entry shape this plugin
				// writes, and an unbounded recursion here is a denial-of-service
				// surface on a value that arrives from a filterable meta write.
				$nested = array();
				foreach ( $field as $nested_key => $nested_value ) {
					$nested_key = sanitize_key( (string) $nested_key );
					// The top-level rule: a key that sanitises to nothing names
					// nothing, so its value is not stored under ''.
					if ( '' === $nested_key || ! is_scalar( $nested_value ) ) {
						continue;
					}
					$nested[ $nested_key ] = sanitize_text_field( (string) $nested_value );
				}
				// A value that flattens to nothing (a list of rows, say) holds
				// nothing this boundary can keep: drop the key rather than store
				// it empty.
				if ( array() === $nested ) {
					continue;
				}
				$clean[ $key ] = $nested;
				continue;
			}

			if ( ! is_scalar( $field ) && null !== $field ) {
				// Objects and resources never belong in post meta that is
				// serialised and read back as an audit record.
				continue;
			}

			$clean[ $key ] = sanitize_text_field( (string) $field );
		}

		return $clean;
	}

	/**
	 * The capability that makes a user a possible author of a document version.
	 *
	 * The same test the changelog editor's author picker uses to list users.
	 *
	 * @return string
	 */
	private function changelog_author_capability(): string {
		$post_type_object = get_post_type_object( $this->document_cpt );

		return $post_type_object ? (string) $post_type_object->cap->edit_posts : 'edit_posts';
	}

	/**
	 * The user to record as a changelog entry's author, or null when they cannot be.
	 *
	 * @param int $user_id Posted user id.
	 * @return \WP_User|null The user, when they exist and may edit documents.
	 */
	private function changelog_author_candidate( int $user_id ) {
		$user = get_userdata( $user_id );

		return ( $user && user_can( $user, $this->changelog_author_capability() ) ) ? $user : null;
	}

	/**
	 * The date to store for an edited changelog entry.
	 *
	 * F24-07 — the date is compared and shown as the day the version shipped, so a
	 * posted value replaces the stored one only when it is a real `Y-m-d` day.
	 * Anything else (including an empty post) keeps what the entry already holds.
	 *
	 * @param string $posted   Posted, already text-sanitised date ('' when not posted).
	 * @param string $existing The entry's current date.
	 * @return string
	 */
	private function changelog_date_or_existing( string $posted, string $existing ): string {
		$day = $this->sanitize_calendar_day( $posted );

		return '' !== $day ? $day : $existing;
	}

	/**
	 * Sanitize view count
	 *
	 * Sanitize document meta: view_count
	 *
	 * @param mixed $value Value to sanitize.
	 * @return int
	 */
	public function sanitize_meta__view_count( $value ): int {
		return absint( $value );
	}

	/**
	 * Derive the current version from a changelog's newest entry.
	 *
	 * The changelog is stored oldest-first / newest-last — both
	 * Meta_Fields_Versioning_Trait::apply_pending_version() and
	 * ::maybe_create_initial_version() append with `$changelog[] = $entry`,
	 * and repair_version_sync() below reads it through this method — so "newest"
	 * is the highest surviving array position, not the highest semver. Walk
	 * from the end and skip malformed / versionless rows so a mutation
	 * (edit or delete) can never leave the current version pointing at an
	 * entry that no longer exists.
	 *
	 * C-2: an emptied changelog returns '' — NEVER the legacy two-part '1.0'
	 * fallback (that string masked this exact bug: it is not even a version
	 * the changelog's own seed format, 'X.Y.Z', ever produces).
	 *
	 * Pure: no WordPress calls, no globals, no side effects — safe to unit
	 * test directly (see tests/php/unit/ChangelogMutationAuditGuardTest.php).
	 *
	 * @param array $changelog Changelog entries.
	 * @return string The newest valid version, or '' if none exists.
	 */
	public static function derive_current_version( array $changelog ): string {
		foreach ( array_reverse( $changelog ) as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['version'] ) ) {
				return (string) $entry['version'];
			}
		}
		return '';
	}

	/**
	 * Reduce a changelog entry to the scalar fields worth recording in the
	 * audit log (version / type / date / author / approved_by, the last two as
	 * identity_for_log() shapes them) — never the whole entry, so a long
	 * description never lands in wp_dpma_event_log context.
	 *
	 * @param mixed $entry Changelog entry (expected array; tolerates anything).
	 * @return array<string, mixed>
	 */
	private static function summarize_changelog_entry_for_log( $entry ): array {
		if ( ! is_array( $entry ) ) {
			return array();
		}
		return array(
			'version'     => $entry['version'] ?? '',
			'type'        => $entry['type'] ?? '',
			'date'        => $entry['date'] ?? '',
			'author'      => self::identity_for_log( $entry['author'] ?? '' ),
			'approved_by' => self::identity_for_log( $entry['approved_by'] ?? '' ),
		);
	}

	/**
	 * An author / approver as the audit log records it (PV-F-S50-01).
	 *
	 * A user id is kept: the eraser and the event log's subject index reach it.
	 *
	 * @param mixed $value Stored author / approved_by value.
	 * @return int|string The user id, or '' when there is no attribution.
	 */
	private static function identity_for_log( $value ) {
		return is_numeric( $value ) && (int) $value > 0 ? (int) $value : '';
	}

	/**
	 * Handle manual repair of version sync from the Settings page.
	 */
	public function handle_repair_version_sync(): void {
		check_admin_referer( 'dpma_repair_version_sync', 'dpma_repair_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		$result = $this->repair_version_sync();

		// The outcome (two counts) is kept on the server, not on the URL: a query
		// flag lets anyone who can get an admin to open a crafted link choose what
		// the success notice says. Own screen id: the 'dpma-settings' slot belongs
		// to the notices Admin and the setup wizard take on every Settings load.
		\Dpma\Redirect_Notice::queue(
			'dpma-settings-tools',
			'repaired',
			array(
				'fixed' => (int) $result['fixed'],
				'total' => (int) $result['total'],
			)
		);
		wp_safe_redirect( admin_url( 'admin.php?page=dpma-tools&tab=maintenance' ) );
		exit;
	}

	/**
	 * Scan all documents and sync dpma_current_version from changelog.
	 *
	 * Documents are visited in ID order, 100 to a page, each page starting at the
	 * first ID above the previous page's last (a keyset cursor, not an OFFSET), so a
	 * page boundary can never skip or repeat a document (the default newest-first
	 * order has no tiebreak for documents sharing a date) and a late page costs no
	 * more than the first. Each batch's meta is read in one query and released
	 * when the batch is done, so memory stays flat however many documents there are.
	 *
	 * @return array{ total: int, fixed: int, details: array } `details` is always empty: it is
	 *         kept so existing callers of this public method still find the key, and no caller
	 *         reads it (the Settings handler reports only `fixed` and `total`).
	 */
	public function repair_version_sync(): array {
		// Admin-triggered repair tool. Paged 100/batch to bound memory on large estates.
		$total    = 0;
		$fixed    = 0;
		$after_id = 0;

		do {
			// F-S52-01 — keyset paging in ID order (the cron review-date scan's pattern):
			// batch k starts at the first ID above the last one seen, instead of an OFFSET
			// that rescans k x 100 rows. The repair writes only `dpma_current_version`, which
			// the cursor does not depend on. get_posts() skips the `posts_where` filter the
			// cursor is unless suppress_filters is off; the plugin's own gate stands down
			// through dpma_apply_visibility.
			$cursor = static function ( $where ) use ( $after_id ): string {
				global $wpdb;

				return (string) $where . $wpdb->prepare( ' AND %i.ID > %d', $wpdb->posts, $after_id );
			};

			add_filter( 'posts_where', $cursor );
			try {
				$document_ids = get_posts(
					array(
						'post_type'             => $this->document_cpt,
						'dpma_apply_visibility' => false, // Admin repair tool: the version sync scans every document.
						'suppress_filters'      => false, // The ID cursor is a posts_where filter.
						'post_status'           => 'any',
						'posts_per_page'        => 100,
						'orderby'               => 'ID',
						'order'                 => 'ASC',
						'no_found_rows'         => true,
						'fields'                => 'ids',
					)
				);
			} finally {
				remove_filter( 'posts_where', $cursor );
			}

			$total += count( $document_ids );

			// fields => ids skips the meta cache; load the batch's meta in one query
			// instead of one lazy query per document below.
			if ( $document_ids ) {
				update_meta_cache( 'post', $document_ids );
			}

			foreach ( $document_ids as $post_id ) {
				$changelog       = get_post_meta( $post_id, 'dpma_changelog', true );
				$current_version = get_post_meta( $post_id, 'dpma_current_version', true );

				if ( ! is_array( $changelog ) || empty( $changelog ) ) {
					continue;
				}

				// F-S41-05 — the same reader as the AJAX paths: the newest row that carries
				// a version, so a newest row without one does not hide the document.
				$expected_version = sanitize_text_field( self::derive_current_version( $changelog ) );
				if ( '' === $expected_version ) {
					continue;
				}

				if ( $current_version !== $expected_version ) {
					update_post_meta( $post_id, 'dpma_current_version', $expected_version );
					++$fixed;
				}
			}

			// Release the batch's meta: without it the runtime cache keeps every
			// document's full meta for the rest of the request. A persistent cache is
			// shared with other requests and is left alone.
			if ( ! wp_using_ext_object_cache() ) {
				foreach ( $document_ids as $post_id ) {
					wp_cache_delete( $post_id, 'post_meta' );
				}
			}

			$has_more = count( $document_ids ) === 100;
			if ( $document_ids ) {
				$after_id = (int) max( $document_ids );
			}
		} while ( $has_more );

		return array(
			'total'   => $total,
			'fixed'   => $fixed,
			'details' => array(),
		);
	}

	/**
	 * Store a document's whole changelog from an admin edit.
	 *
	 * The meta API (update_post_meta()) unslashes its value, so the array is slashed first or
	 * every backslash in every entry (for example `C:\Policies\x`) is lost each time one entry
	 * is edited or deleted (OOS-PERF-15). The one place the two changelog-editing
	 * AJAX handlers write through, so neither can forget.
	 *
	 * @param int   $post_id   Document ID.
	 * @param array $changelog The complete changelog, entries unslashed.
	 * @return void
	 */
	private function write_changelog_meta( int $post_id, array $changelog ): void {
		update_post_meta( $post_id, 'dpma_changelog', wp_slash( $changelog ) );
	}

	/**
	 * Why the current user may not edit or delete entries of $post_id's version
	 * history: '' when they may, 'capability' or 'approval' when not.
	 *
	 * The one rule the two changelog AJAX handlers and the Version & Changelog
	 * box (which shows Edit/Delete only when this is '') share:
	 *  - F-S31-03 — the version history is approval-sensitive meta, which REST
	 *    ({@see authorize_meta_write()}) refuses to anyone without the authoring
	 *    capability, so edit_post alone is not enough here either. OOS-PHP-12 —
	 *    the same capability REST asks: the document type's authoring primitive
	 *    ({@see Visibility::authoring_capability()}).
	 *    `edit_post_meta` cannot be asked instead: the changelog is server-managed
	 *    and that answer is always false.
	 *  - F24-01 — while version approval is on, the history is the approval
	 *    record: only someone with approval authority over this document (its
	 *    owner, an approver role, an administrator) may rewrite or remove an
	 *    entry, or a user whose own changes are held could edit the record of
	 *    what was approved.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	private function changelog_rewrite_refusal( int $post_id ): string {
		if ( ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( Visibility::authoring_capability() ) ) {
			return 'capability';
		}
		if ( (bool) get_option( 'dpma_enable_version_approval', false ) && ! $this->user_has_approval_authority( $post_id, get_current_user_id() ) ) {
			return 'approval';
		}
		return '';
	}

	/**
	 * End a changelog AJAX request with a 403 when
	 * {@see changelog_rewrite_refusal()} refuses it.
	 *
	 * @param int $post_id Document ID.
	 * @return void
	 */
	private function refuse_changelog_rewrite( int $post_id ): void {
		$refusal = $this->changelog_rewrite_refusal( $post_id );
		if ( 'capability' === $refusal ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}
		if ( 'approval' === $refusal ) {
			wp_send_json_error( array( 'message' => __( 'Only the document owner, an approver or an administrator can change the version history while version approval is on.', 'dantian-policy-management' ) ), 403 );
		}
	}

	/**
	 * A changelog row position read from the request: a whole number from zero up.
	 *
	 * The text is parsed instead of passed through absint(), which would turn a
	 * posted -1 into the row after it: anything that is not a non-negative integer
	 * is refused.
	 *
	 * @param string $posted The sanitised posted value ('' when absent).
	 * @return int The position, or -1 when the value is not one.
	 */
	private static function changelog_index_from_text( string $posted ): int {
		$index = filter_var( $posted, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
		return false === $index ? -1 : $index;
	}

	/**
	 * AJAX handler: Update changelog entry
	 */
	public function ajax_update_changelog_entry(): void {
		// Security check
		check_ajax_referer( 'dpma_changelog_ajax', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		$index   = self::changelog_index_from_text( isset( $_POST['index'] ) ? sanitize_text_field( wp_unslash( $_POST['index'] ) ) : '' );

		if ( ! $post_id || $index < 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters.', 'dantian-policy-management' ) ), 400 );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		// Object-level authorization was the hard part and was done correctly;
		// the type check does NOT follow from it. Without this, a caller who can
		// edit a page or a product can attach a dpma_changelog structure to it —
		// plugin meta accumulating on unrelated content, muddying the audit
		// surface the changelog exists to be.
		if ( get_post_type( $post_id ) !== $this->document_cpt ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters.', 'dantian-policy-management' ) ), 400 );
		}

		$this->refuse_changelog_rewrite( $post_id );

		$changelog = get_post_meta( $post_id, 'dpma_changelog', true ) ?: array();

		// XD-php-015 — a row whose position is past the end of the history: the
		// history shrank since the row was shown (FREE-L11: the Version history
		// modal stays open while another session edits). The same conflict as a
		// mismatched entry below, not a missing one.
		if ( ! isset( $changelog[ $index ] ) ) {
			wp_send_json_error(
				array( 'message' => __( 'This version history has changed since the page loaded, so nothing was saved. Reload the page and try again.', 'dantian-policy-management' ) ),
				409
			);
		}

		// XD-php-015: the index is POSITIONAL and shifts with every deletion —
		// the same hazard JS26-F2-02 closed for delete. The caller states which
		// entry it means (the version and date its row displayed); a mismatch is
		// refused as a conflict instead of rewriting the neighbour.
		if ( ! isset( $_POST['expect_version'], $_POST['expect_date'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters.', 'dantian-policy-management' ) ), 400 );
		}
		$expect_version = sanitize_text_field( wp_unslash( $_POST['expect_version'] ) );
		$expect_date    = sanitize_text_field( wp_unslash( $_POST['expect_date'] ) );
		if (
			(string) ( $changelog[ $index ]['version'] ?? '' ) !== $expect_version
			|| (string) ( $changelog[ $index ]['date'] ?? '' ) !== $expect_date
		) {
			wp_send_json_error(
				array( 'message' => __( 'This version history has changed since the page loaded, so nothing was saved. Reload the page and try again.', 'dantian-policy-management' ) ),
				409
			);
		}

		// C-2: snapshot the entry's auditable fields before mutation so the
		// audit row below can record what actually changed, not just "an
		// edit happened".
		$before_entry = self::summarize_changelog_entry_for_log( $changelog[ $index ] );

		// Update entry fields
		if ( isset( $_POST['version'] ) ) {
			$posted_version = sanitize_text_field( wp_unslash( $_POST['version'] ) );
			// A version is X.Y.Z (or X.Y); anything else is refused,
			// not stored as a label the version arithmetic cannot read.
			if ( ! preg_match( '/^\d+\.\d+(\.\d+)?$/', $posted_version ) ) {
				wp_send_json_error( array( 'message' => __( 'Enter the version as numbers, for example 1.2.0.', 'dantian-policy-management' ) ), 400 );
			}
			// F-DATE-VERSION: a hand-edited version string can be entered as a
			// two-part "X.Y" — normalise it to this plugin's X.Y.Z standard
			// (see calculate_next_version() in Meta_Fields_Versioning_Trait) so
			// a manually-edited changelog entry can't diverge from the
			// auto-computed format.
			if ( preg_match( '/^\d+\.\d+$/', $posted_version ) ) {
				$posted_version .= '.0';
			}
			$changelog[ $index ]['version'] = $posted_version;
		}
		$posted_type                    = isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '';
		// ?? '' on both fallbacks: an entry is not guaranteed to carry 'type' or
		// 'date' (an imported changelog, a hand-edited row). Reading them bare emitted a PHP 8
		// "Undefined array key" warning and then stored null over the field.
		$changelog[ $index ]['type']    = in_array( $posted_type, array( 'major', 'minor', 'patch' ), true ) ? $posted_type : ( $changelog[ $index ]['type'] ?? '' );
		$changelog[ $index ]['date']    = $this->changelog_date_or_existing(
			isset( $_POST['date'] ) ? sanitize_text_field( wp_unslash( $_POST['date'] ) ) : '',
			(string) ( $changelog[ $index ]['date'] ?? '' )
		);

		// Update description
		if ( isset( $_POST['changes'] ) ) {
			$changes = sanitize_textarea_field( wp_unslash( $_POST['changes'] ) );
			// The editor re-posts the stored text with every save. Only a real
			// rewrite makes the entry person-authored: its system code (the key
			// a screen translates by) is dropped, so the stored entry no longer
			// claims to be system-written text it has stopped being.
			if ( (string) ( $changelog[ $index ]['description'] ?? '' ) !== $changes ) {
				unset( $changelog[ $index ]['system'] );
			}
			$changelog[ $index ]['description'] = $changes;
		}

		// Update author (numeric user ID only; preserve existing on invalid values).
		//
		// F6-01 — "preserve existing on invalid values" is what the comment
		// promised and not what the code did: an id for a user that does not
		// exist was still written, leaving the changelog attributing a version
		// to a phantom account with an empty author_name. An unresolvable id
		// now leaves the existing attribution untouched.
		//
		// PRIV-43 — and it must be someone who could have authored it: the editor's
		// picker lists only users who can edit documents (changelog_author_choices()),
		// so the same test applies here, instead of copying any account's display
		// name into the audit record.
		if ( isset( $_POST['author'] ) ) {
			$author_raw = sanitize_text_field( wp_unslash( $_POST['author'] ) );
			if ( '' !== $author_raw && is_numeric( $author_raw ) ) {
				$author_id = absint( $author_raw );

				if ( $author_id ) {
					$user = $this->changelog_author_candidate( $author_id );
					if ( $user ) {
						$changelog[ $index ]['author']      = $author_id;
						$changelog[ $index ]['author_name'] = $user->display_name;
					}
				} else {
					// An explicit 0 is the honest "unattributed" value.
					$changelog[ $index ]['author']      = 0;
					$changelog[ $index ]['author_name'] = '';
				}
			}
		}

		// Update approved_by — who approved a version that already shipped.
		//
		// Only a numeric user id can be recorded, and only
		// honestly:
		// the value the row already holds (the editor always re-posts it) is a
		// no-op. Non-numeric input is ignored (the existing value is kept). A different id is accepted from an
		// administrator when the user genuinely holds approval authority
		// (validate_approver_id()) or is 0 (unattributed), or from anyone
		// recording THEMSELVES as approver (they passed the authority gate
		// above). Anything else is refused (400), never silently recorded as 0.
		if ( isset( $_POST['approved_by'] ) ) {
			$approved_by_raw = sanitize_text_field( wp_unslash( $_POST['approved_by'] ) );
			$existing        = (string) ( $changelog[ $index ]['approved_by'] ?? '' );
			if ( '' !== $approved_by_raw && $approved_by_raw !== $existing && is_numeric( $approved_by_raw ) ) {
				$approver_id = absint( $approved_by_raw );
				$actor       = get_current_user_id();
				$is_admin    = current_user_can( 'manage_options' );
				$accepted    = ( $actor > 0 && $approver_id === $actor )
					|| ( $is_admin && ( 0 === $approver_id || $this->validate_approver_id( $approver_id, $post_id ) === $approver_id ) );
				if ( ! $accepted ) {
					wp_send_json_error( array( 'message' => __( 'That person cannot be recorded as the approver of this version.', 'dantian-policy-management' ) ), 400 );
				}
				$changelog[ $index ]['approved_by'] = $approver_id;
			}
		}

		// Save updated changelog
		$this->write_changelog_meta( $post_id, $changelog );

		// C-2: re-derive the current version from the mutated changelog so an
		// edit can never leave dpma_current_version pointing at a stale entry.
		$current_version = self::derive_current_version( $changelog );
		update_post_meta( $post_id, 'dpma_current_version', $current_version );

		// C-2: the "auditable change history" is silently rewritable — log
		// what changed, by whom, on which document.
		Event_Log::info(
			'changelog_entry_updated',
			// The editing user is the actor (the event's user_id column); the
			// before/after snapshots keep author/approved_by, which the eraser
			// walks.
			array(
				'post_id'         => $post_id,
				'index'           => $index,
				'before'          => $before_entry,
				'after'           => self::summarize_changelog_entry_for_log( $changelog[ $index ] ),
				'current_version' => $current_version,
			)
		);

		$entry = $changelog[ $index ];

		// The row as the server renders it: the browser swaps it in rather than
		// rebuilding the row from the saved text, so it is the row a reload shows.
		// This request passed refuse_changelog_rewrite(), so the row carries Edit/Delete.
		$row_html = $this->changelog_row_html( $entry, $index, true );

		// The browser keeps the live row's Edit/Delete buttons (a fragment cannot carry
		// buttons through its sanitiser) and renames them: an edit can change the version.
		$action_labels = self::changelog_action_labels( (string) ( $entry['version'] ?? '' ) );

		wp_send_json_success(
			array(
				'message'       => __( 'Changelog entry updated.', 'dantian-policy-management' ),
				'row_html'      => $row_html,
				'action_labels' => $action_labels,
			)
		);
	}

	/**
	 * The accessible names of a Version History row's Edit and Delete buttons.
	 *
	 * A list of rows needs buttons that name their row (WCAG 2.4.6); the visible
	 * "Edit" / "Delete" stays inside the accessible name (2.5.3). A row with no
	 * version keeps the generic name. The row renderer (Meta_Fields_Metaboxes_Trait)
	 * prints them and the inline save's response carries them, because an edit
	 * can change the version.
	 *
	 * @param string $version The entry's version.
	 * @return array{edit: string, delete: string} The two names.
	 */
	private static function changelog_action_labels( string $version ): array {
		return array(
			'edit'   => '' !== $version
				/* translators: %s: version number of the changelog entry. */
				? sprintf( __( 'Edit version %s', 'dantian-policy-management' ), $version )
				: __( 'Edit this version', 'dantian-policy-management' ),
			'delete' => '' !== $version
				/* translators: %s: version number of the changelog entry. */
				? sprintf( __( 'Delete version %s', 'dantian-policy-management' ), $version )
				: __( 'Delete this version', 'dantian-policy-management' ),
		);
	}

	/**
	 * AJAX handler: Delete changelog entry
	 */
	public function ajax_delete_changelog_entry(): void {
		// Security check
		check_ajax_referer( 'dpma_changelog_ajax', 'nonce' );

		$post_id = isset( $_POST['post_id'] ) ? absint( wp_unslash( $_POST['post_id'] ) ) : 0;
		$index   = self::changelog_index_from_text( isset( $_POST['index'] ) ? sanitize_text_field( wp_unslash( $_POST['index'] ) ) : '' );

		if ( ! $post_id || $index < 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters.', 'dantian-policy-management' ) ), 400 );
		}

		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		// Object-level authorization was the hard part and was done correctly;
		// the type check does NOT follow from it. Without this, a caller who can
		// edit a page or a product can attach a dpma_changelog structure to it —
		// plugin meta accumulating on unrelated content, muddying the audit
		// surface the changelog exists to be.
		if ( get_post_type( $post_id ) !== $this->document_cpt ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters.', 'dantian-policy-management' ) ), 400 );
		}

		$this->refuse_changelog_rewrite( $post_id );

		// Destructive Admin Actions (rules/php -> Destructive Admin Actions): a
		// JS confirm() dialog is UX, not a control — the request replays
		// without it. Require an explicit confirmation parameter from the
		// caller. This is a replay guard, not an authorization control — an
		// attacker already holding a valid nonce can send this flag too; the
		// audit row below is the substantive fix for this finding.
		$confirm = isset( $_POST['confirm'] ) ? sanitize_text_field( wp_unslash( $_POST['confirm'] ) ) : '';
		if ( '1' !== $confirm ) {
			wp_send_json_error( array( 'message' => __( 'Deletion requires confirmation.', 'dantian-policy-management' ) ), 400 );
		}

		$changelog = get_post_meta( $post_id, 'dpma_changelog', true ) ?: array();

		if ( ! isset( $changelog[ $index ] ) ) {
			wp_send_json_error( array( 'message' => __( 'Changelog entry not found.', 'dantian-policy-management' ) ), 409 );
		}

		// JS26-F2-02: the index is POSITIONAL, and positions shift with every
		// deletion. A second request carrying an index the client read before an
		// earlier delete landed (a double-activated "Yes", a second tab) used to
		// remove whichever entry had moved into that slot — a different version,
		// from an audit trail. The caller states which entry it means (the
		// version and date it displayed for that row) and a mismatch is refused
		// as a conflict instead of deleting the neighbour. Version and date are
		// what the row renders verbatim for every entry shape, legacy included.
		if ( ! isset( $_POST['expect_version'], $_POST['expect_date'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters.', 'dantian-policy-management' ) ), 400 );
		}
		$expect_version = sanitize_text_field( wp_unslash( $_POST['expect_version'] ) );
		$expect_date    = sanitize_text_field( wp_unslash( $_POST['expect_date'] ) );
		if (
			(string) ( $changelog[ $index ]['version'] ?? '' ) !== $expect_version
			|| (string) ( $changelog[ $index ]['date'] ?? '' ) !== $expect_date
		) {
			wp_send_json_error(
				array( 'message' => __( 'This version history has changed since the page loaded, so nothing was deleted. Reload the page and try again.', 'dantian-policy-management' ) ),
				409
			);
		}

		// C-2: snapshot the entry being removed so the audit row records what
		// was deleted, not just that a deletion happened.
		$deleted_entry = self::summarize_changelog_entry_for_log( $changelog[ $index ] );

		// Remove entry
		array_splice( $changelog, $index, 1 );

		// Save updated changelog
		$this->write_changelog_meta( $post_id, $changelog );

		// C-2: re-derive the current version from the mutated changelog so a
		// deletion can never leave dpma_current_version pointing at a version
		// that no longer exists.
		$current_version = self::derive_current_version( $changelog );
		update_post_meta( $post_id, 'dpma_current_version', $current_version );

		// C-2: a changelog deletion is irreversible — log it as a security
		// event, the higher-signal event class for removing audit evidence.
		Event_Log::security_event(
			'changelog_entry_deleted',
			// The deleting user is the actor (the event's user_id column).
			array(
				'post_id'         => $post_id,
				'index'           => $index,
				'deleted_entry'   => $deleted_entry,
				'current_version' => $current_version,
			)
		);

		wp_send_json_success(
			array(
				'message' => __( 'Changelog entry deleted.', 'dantian-policy-management' ),
			)
		);
	}

	/**
	 * Render FAQ settings meta box
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_faq_settings_meta_box( \WP_Post $post ): void {
		// Privacy + audience are inherited from the FAQ's linked source
		// document — see save_faq_settings() and sync_faq_visibility_from_source().
		// We expose a read-only summary so the operator can see what the FAQ
		// currently inherits without leaving the screen, and tell them to edit
		// the source document if they want to change it.
		$source_doc_id = (int) get_post_meta( $post->ID, '_dpma_faq_source_document_id', true );
		$source_post   = $source_doc_id > 0 ? get_post( $source_doc_id ) : null;
		// F-S31-04 — the same rule as the Source Document box beside this one: the
		// linked document's title, edit link and audience are shown only to a user
		// who may pick it. Linking a document does not entitle every editor of the
		// FAQ to see what it is called.
		$may_see_source = $source_post instanceof \WP_Post && $this->user_can_pick_faq_source( $source_doc_id );

		// D-8 — the FAQ's own stored list (the store reads whichever record is
		// current). A role since deleted from the site still restricts the FAQ,
		// so it is named rather than left out.
		$audience         = Audience_Store::editable( $post->ID );
		$confidentiality  = (string) get_post_meta( $post->ID, 'dpma_confidentiality', true );
		$publicly_visible = ( 'public' === $confidentiality );

		$role_names      = wp_roles()->get_names();
		$audience_labels = array();
		foreach ( $audience as $role_slug ) {
			$audience_labels[] = isset( $role_names[ $role_slug ] )
				? translate_user_role( (string) $role_names[ $role_slug ] )
				: self::deleted_role_label( $role_slug );
		}
		?>
		<div class="dpma-faq-settings-field dpma-admin-root">
			<label><strong><?php esc_html_e( 'Privacy &amp; audience', 'dantian-policy-management' ); ?></strong></label>
			<?php if ( $source_post instanceof \WP_Post ) : ?>
				<p class="dpma-validation-summary">
					<?php
					if ( $may_see_source ) {
						printf(
							/* translators: %s: source document title (as a link) */
							esc_html__( 'Inherited from %s.', 'dantian-policy-management' ),
							'<a href="' . esc_url( (string) ( get_edit_post_link( $source_doc_id, 'url' ) ?: '' ) ) . '"><strong>' . esc_html( (string) $source_post->post_title ) . '</strong></a>'
						);
					} else {
						printf(
							/* translators: %s: placeholder naming the source document by ID only, for a user who may not see it */
							esc_html__( 'Inherited from %s.', 'dantian-policy-management' ),
							sprintf(
								/* translators: %d: document post ID */
								esc_html__( 'Document #%d (not visible to you)', 'dantian-policy-management' ),
								(int) $source_doc_id
							)
						);
					}
					?>
				</p>
				<ul class="dpma-validation-list">
					<li>
						<?php esc_html_e( 'Public access:', 'dantian-policy-management' ); ?>
						<strong><?php echo $publicly_visible ? esc_html__( 'Yes', 'dantian-policy-management' ) : esc_html__( 'No', 'dantian-policy-management' ); ?></strong>
					</li>
					<?php if ( $may_see_source ) : ?>
						<li>
							<?php esc_html_e( 'Audience:', 'dantian-policy-management' ); ?>
							<?php if ( empty( $audience_labels ) ) : ?>
								<em><?php esc_html_e( 'no roles set on the source document', 'dantian-policy-management' ); ?></em>
							<?php else : ?>
								<?php echo esc_html( implode( ', ', $audience_labels ) ); ?>
							<?php endif; ?>
						</li>
					<?php endif; ?>
				</ul>
				<p class="description dpma-validation-hint">
					<?php esc_html_e( 'To change who can see this FAQ, edit the source document\'s confidentiality and target audience. The FAQ syncs automatically when the source document is saved.', 'dantian-policy-management' ); ?>
				</p>
			<?php else : ?>
				<p class="dpma-validation-summary">
					<em><?php esc_html_e( 'No source document linked.', 'dantian-policy-management' ); ?></em>
				</p>
				<p class="description dpma-validation-hint">
					<?php esc_html_e( 'FAQs without a source document are kept private (logged-in editors only) until you link one in the Source Document panel.', 'dantian-policy-management' ); ?>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render FAQ source document meta box
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_faq_source_meta_box( \WP_Post $post ): void {
		// This box's own nonce: save_faq_settings() verifies it.
		wp_nonce_field( 'dpma_save_faq_meta', 'dpma_faq_meta_nonce' );

		$source_doc_id = get_post_meta( $post->ID, '_dpma_faq_source_document_id', true );
		$order         = (int) get_post_meta( $post->ID, 'dpma_faq_order', true );

		// Documents for the dropdown. Capped (FAQ_SOURCE_LIMIT) to keep the <select> usable
		// on large estates; the query asks for one extra row so a surplus proves the list
		// is cut short and a hint says so. Only titles and statuses are printed, so terms
		// are never loaded, and core's all-keys meta prime is off: the per-document check
		// below, for a user who cannot edit others' documents, reads only the three gate
		// keys, which Visibility::prime_gate_meta() loads for the listed ids in one query.
		// F-S46-04 — the cap and the "first 200" hint must describe what THIS user may
		// pick, so a user who cannot edit others' documents has the visibility gate
		// (posts_where) narrow the set in SQL before the LIMIT; otherwise the first 200
		// titles of the whole estate crowd out pickable ones and the hint reports
		// documents they cannot see. Whoever can edit others' documents may pick any, so
		// their query is the unfiltered authoring one. Either way the per-document check
		// (user_can_pick_faq_source()) below stays the backstop.
		$gate_to_viewer = $this->faq_source_read_is_gated();
		// S64-01 — the check below asks core, and core loads each document's whole row to
		// answer. A user it could only ever say yes to is not asked: their list reads what
		// it prints, so opening a FAQ does not load up to 201 document bodies.
		$pick_any = $this->user_can_pick_every_faq_source();
		if ( $pick_any ) {
			$documents = $this->faq_source_option_rows();
		} else {
			$documents = get_posts(
				// The unfiltered authoring read for whoever may pick any document; the
				// visibility gate (get_posts() suppresses filters by default) otherwise.
				( $gate_to_viewer
					? array(
						'dpma_apply_visibility' => true,
						'suppress_filters'      => false,
					)
					: array( 'dpma_apply_visibility' => false )
				) + array(
					'post_type'              => $this->document_cpt,
					'posts_per_page'         => self::FAQ_SOURCE_LIMIT + 1,
					'no_found_rows'          => true,
					'post_status'            => 'any',
					'orderby'                => 'title',
					'order'                  => 'ASC',
					'update_post_term_cache' => false,
					'update_post_meta_cache' => false,
				)
			);
		}

		$list_truncated = count( $documents ) > self::FAQ_SOURCE_LIMIT;
		if ( $list_truncated ) {
			$documents = array_slice( $documents, 0, self::FAQ_SOURCE_LIMIT );
		}

		// The visibility predicate below reads only the gate keys of each document;
		// prime exactly those, once, for the ids that will be asked about.
		if ( array() !== $documents && $gate_to_viewer ) {
			Visibility::instance()->prime_gate_meta( array_map( static fn( object $doc ): int => (int) $doc->ID, $documents ) );
		}

		// F24-04 — a FAQ editor is not necessarily a document reader: the FAQ type has
		// its own capabilities, so holding them says nothing about the documents. Listing a
		// title discloses that the document exists and what it is about, so list only
		// documents this user may pick.
		if ( ! $pick_any ) {
			$documents = array_values(
				array_filter(
					$documents,
					fn( object $doc ): bool => $this->user_can_pick_faq_source( (int) $doc->ID )
				)
			);
		}
		$listed = array_map( static fn( object $doc ): int => (int) $doc->ID, $documents );

		// A link to a document beyond the cap is not in the list. If this user may pick it,
		// name it (one cached post read) rather than calling it "not visible to you".
		$linked_outside = null;
		if ( (int) $source_doc_id > 0 && ! in_array( (int) $source_doc_id, $listed, true ) && $this->user_can_pick_faq_source( (int) $source_doc_id ) ) {
			$linked_post    = get_post( (int) $source_doc_id );
			$linked_outside = $linked_post instanceof \WP_Post ? $linked_post : null;
		}

		// A cut list is what the search box is for: the module shows it only when this
		// config island is on the page.
		if ( $list_truncated ) {
			add_action( 'admin_print_footer_scripts', array( $this, 'print_faq_source_picker_config' ), 1 );
		}
		?>
		<div class="dpma-source-field dpma-admin-root">
			<label for="_dpma_faq_source_document_id"><?php esc_html_e( 'Related Document', 'dantian-policy-management' ); ?></label>
			<select name="_dpma_faq_source_document_id" id="_dpma_faq_source_document_id" class="widefat">
				<option value="0"><?php esc_html_e( '— None —', 'dantian-policy-management' ); ?></option>
				<?php if ( $linked_outside instanceof \WP_Post ) : ?>
					<?php // The linked document is beyond the list cap but visible to this user: keep it selected and name it. ?>
					<option value="<?php echo esc_attr( (string) $linked_outside->ID ); ?>" selected>
						<?php echo esc_html( $linked_outside->post_title ); ?>
					</option>
				<?php elseif ( (int) $source_doc_id > 0 && ! in_array( (int) $source_doc_id, $listed, true ) ) : ?>
					<?php // An existing link to a document this user cannot see stays selected, so saving does not unlink it; the title is not shown. ?>
					<option value="<?php echo esc_attr( (string) (int) $source_doc_id ); ?>" selected>
						<?php
						printf(
							/* translators: %d: document post ID */
							esc_html__( 'Document #%d (not visible to you)', 'dantian-policy-management' ),
							(int) $source_doc_id
						);
						?>
					</option>
				<?php endif; ?>
				<?php foreach ( $documents as $doc ) : ?>
					<option value="<?php echo esc_attr( $doc->ID ); ?>" <?php selected( $source_doc_id, $doc->ID ); ?>>
						<?php echo esc_html( $doc->post_title ); ?>
						<?php if ( 'publish' !== $doc->post_status ) : ?>
							(<?php echo esc_html( $this->faq_source_status_label( $doc->post_status ) ); ?>)
						<?php endif; ?>
					</option>
				<?php endforeach; ?>
			</select>
			<p class="description"><?php esc_html_e( 'Link this FAQ to a source document for reference.', 'dantian-policy-management' ); ?></p>
			<?php if ( $list_truncated ) : ?>
				<p class="description dpma-source-list-truncated">
					<?php
					printf(
						/* translators: %s: maximum number of documents listed in the picker */
						esc_html__( 'Only the first %s documents (by title) are listed. A document linked beyond that stays linked.', 'dantian-policy-management' ),
						esc_html( number_format_i18n( self::FAQ_SOURCE_LIMIT ) )
					);
					?>
				</p>
				<?php // With JavaScript the module hides the hint above and adds the search box; without it the bounded list is the whole control. ?>
				<noscript>
					<p class="description"><?php esc_html_e( 'To choose a document outside this list, turn on JavaScript to search for it.', 'dantian-policy-management' ); ?></p>
				</noscript>
			<?php endif; ?>
			
			<?php
			// F6-11 — get_edit_post_link() returns string|null: null when the
			// current user cannot edit the target or the post type has no edit
			// link. Passing null to esc_url() is deprecated on PHP 8.1+. Test
			// once and render the button only when there is somewhere to go.
			$source_edit_link = ( $source_doc_id && get_post( $source_doc_id ) )
				? (string) ( get_edit_post_link( $source_doc_id ) ?: '' )
				: '';
			?>
			<?php if ( '' !== $source_edit_link ) : ?>
				<a href="<?php echo esc_url( $source_edit_link ); ?>" class="button button-small dpma-source-link" target="_blank">
					<?php esc_html_e( 'Edit Source Document', 'dantian-policy-management' ); ?>
				</a>
			<?php endif; ?>
		</div>

		<div class="dpma-source-field dpma-admin-root">
			<label for="dpma_faq_order"><?php esc_html_e( 'Sort order', 'dantian-policy-management' ); ?></label>
			<input type="number" id="dpma_faq_order" name="dpma_faq_order" value="<?php echo esc_attr( (string) $order ); ?>" min="0" max="9999" step="1" class="small-text">
			<p class="description"><?php esc_html_e( 'Lower numbers appear first in FAQ lists sorted by order. Leave at 0 to sort alphabetically.', 'dantian-policy-management' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Whether this user's reads of the picker's documents go through the visibility gate.
	 *
	 * Whoever can edit others' documents may pick any, so their read is the unfiltered
	 * authoring one (F-S46-04).
	 *
	 * @return bool
	 */
	private function faq_source_read_is_gated(): bool {
		$document_type = get_post_type_object( $this->document_cpt );
		$edit_others   = $document_type && isset( $document_type->cap->edit_others_posts )
			? (string) $document_type->cap->edit_others_posts
			: 'edit_others_posts';

		return ! current_user_can( $edit_others );
	}

	/**
	 * WordPress's translated label for a document status, not the slug (F24-09).
	 *
	 * @param string $status Post status.
	 * @return string Plain text (the caller escapes it).
	 */
	private function faq_source_status_label( string $status ): string {
		$status_object = get_post_status_object( $status );

		return $status_object ? (string) $status_object->label : ucfirst( $status );
	}

	/**
	 * Print the search box's config island, for a picker whose list was cut.
	 *
	 * Runs on `admin_print_footer_scripts`, so the module reads it wherever the
	 * editor put the box. The route is named here and nowhere in the script.
	 *
	 * @return void
	 */
	public function print_faq_source_picker_config(): void {
		Json_Island::print(
			'dpma-faq-source-picker-config',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::FAQ_SOURCE_SEARCH_ACTION,
				'nonce'   => wp_create_nonce( self::FAQ_SOURCE_SEARCH_ACTION ),
				'i18n'    => array(
					'label'       => __( 'Search documents', 'dantian-policy-management' ),
					'placeholder' => __( 'Search documents by title…', 'dantian-policy-management' ),
					'first'       => sprintf(
						/* translators: %s: number of documents listed */
						_n( 'Showing the first %s document — type to search.', 'Showing the first %s documents — type to search.', self::FAQ_SOURCE_LIMIT, 'dantian-policy-management' ),
						number_format_i18n( self::FAQ_SOURCE_LIMIT )
					),
					'searching'   => __( 'Searching…', 'dantian-policy-management' ),
					'matches'     => __( 'Showing matching documents. Choose one from the list.', 'dantian-policy-management' ),
					'more'        => __( 'Showing the first matches — type more to narrow the list.', 'dantian-policy-management' ),
					'narrow'      => __( 'Nothing found yet — type more of the title to narrow the search.', 'dantian-policy-management' ),
					'none'        => __( 'No documents match your search.', 'dantian-policy-management' ),
					'failed'      => __( 'Could not search. Try again, or clear the search box.', 'dantian-policy-management' ),
				),
			)
		);
	}

	/**
	 * Whether a post is a published FAQ with no source document linked.
	 *
	 * Reads the row's own post meta (primed by the list table and the edit screen),
	 * never the linked post. Such a FAQ is private (D-7): only the people who can
	 * edit it see it.
	 *
	 * @param \WP_Post $post Post to test.
	 * @return bool
	 */
	private function is_published_faq_without_source( \WP_Post $post ): bool {
		return Content_Keys::faq() === $post->post_type
			&& 'publish' === $post->post_status
			&& (int) get_post_meta( $post->ID, '_dpma_faq_source_document_id', true ) <= 0;
	}

	/**
	 * The FAQ visibility sentence, said the same way on the classic edit screen and
	 * in the block editor's pre-publish panel.
	 *
	 * @return string
	 */
	private function faq_no_source_sentence(): string {
		return __( 'No source document is linked, so only people who can edit this FAQ will see it. Link a document in the Source Document box to show it to that document\'s audience.', 'dantian-policy-management' );
	}

	/**
	 * `display_post_states` filter: a published FAQ with no source document says it
	 * is private, on its list row.
	 *
	 * @param array<string,string> $states Post states keyed by slug.
	 * @param \WP_Post             $post   The row's post.
	 * @return array<string,string>
	 */
	public function add_faq_no_source_post_state( array $states, \WP_Post $post ): array {
		if ( $this->is_published_faq_without_source( $post ) ) {
			$states['dpma_faq_no_source'] = esc_html__( 'Private: no source document', 'dantian-policy-management' );
		}
		return $states;
	}

	/**
	 * `admin_notices` action: the classic editor and no-JS path of the block editor's
	 * pre-publish panel. Warns on the edit screen of a published FAQ with no source
	 * document; the block editor shows its panel instead.
	 *
	 * @return void
	 */
	public function maybe_show_faq_no_source_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || Content_Keys::faq() !== $screen->post_type ) {
			return;
		}
		if ( method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			return;
		}

		$post = get_post();
		if ( ! ( $post instanceof \WP_Post ) || ! $this->is_published_faq_without_source( $post ) ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s</p></div>',
			esc_html( $this->faq_no_source_sentence() )
		);
	}

	/**
	 * Data for the block editor's FAQ pre-publish panel (`dpma-faq-publish-check`).
	 *
	 * @param int $source_id The FAQ's linked document id as stored (0 for none).
	 * @return array<string,mixed>
	 */
	public function faq_publish_check_config( int $source_id ): array {
		return array(
			'sourceId' => max( 0, $source_id ),
			'i18n'     => array(
				'title' => __( 'Who can see this FAQ', 'dantian-policy-management' ),
				'text'  => $this->faq_no_source_sentence(),
			),
		);
	}

	/**
	 * AJAX: the documents this user may pick as a FAQ's source whose title matches.
	 *
	 * The way past the picker's {@see self::FAQ_SOURCE_LIMIT} cut. Request (GET):
	 * `nonce`, `search`. Response data: `items` (`id`, `title`, the label the list
	 * would print) and `has_more`.
	 *
	 * @return void
	 */
	public function ajax_search_faq_sources(): void {
		check_ajax_referer( self::FAQ_SOURCE_SEARCH_ACTION, 'nonce' );

		$faq_type = get_post_type_object( $this->faq_cpt );
		if ( ! $faq_type || ! isset( $faq_type->cap->edit_posts ) || ! current_user_can( (string) $faq_type->cap->edit_posts ) ) {
			wp_send_json_error( __( 'Unauthorized', 'dantian-policy-management' ), 403 );
		}

		$term  = Request::get_text( 'search' );
		$found = '' === $term
			? array(
				'documents' => array(),
				'has_more'  => false,
			)
			: $this->search_pickable_faq_sources( $term );

		$items = array();
		foreach ( $found['documents'] as $document ) {
			// faq-source-picker.js writes the title with textContent, and a stored
			// title is entity-encoded (`Health &amp; Safety`): decode it at this JSON
			// boundary, before the status label is appended.
			$title   = Json_Text::plain( (string) $document->post_title );
			$items[] = array(
				'id'    => (int) $document->ID,
				'title' => 'publish' === $document->post_status
					? $title
					: sprintf( '%1$s (%2$s)', $title, $this->faq_source_status_label( $document->post_status ) ),
			);
		}

		wp_send_json_success(
			array(
				'items'    => $items,
				'has_more' => $found['has_more'],
			)
		);
	}

	/**
	 * The first documents this user may pick whose title matches `$term`.
	 *
	 * The same documents as the list in {@see self::render_faq_source_meta_box()}: any
	 * status, gated in SQL for a user who cannot edit others' documents, then every
	 * row checked (F24-04). The gate does not know the pick rule, so rows the check
	 * refuses can sort first: candidates are read a batch at a time until the answer
	 * is full. The search matches titles only (F-S8-01), because a body match would
	 * say whether a document the user cannot open contains a word.
	 *
	 * `has_more` is also true when the read limit stopped the scan with candidates
	 * unread, so an empty answer then is not reported as "no match".
	 *
	 * @param string $term Search text, not empty.
	 * @return array{documents:array<int,\WP_Post>,has_more:bool} Up to a request's worth of documents, in title order.
	 */
	private function search_pickable_faq_sources( string $term ): array {
		$gate_to_viewer = $this->faq_source_read_is_gated();
		$wanted         = self::FAQ_SOURCE_SEARCH_SIZE + 1;
		$pickable       = array();
		$page           = 0;

		do {
			++$page;
			$batch = get_posts(
				( $gate_to_viewer
					? array(
						'dpma_apply_visibility' => true,
						'suppress_filters'      => false,
					)
					: array( 'dpma_apply_visibility' => false )
				) + array(
					'post_type'              => $this->document_cpt,
					'post_status'            => 'any',
					's'                      => $term,
					'search_columns'         => array( 'post_title' ),
					// The ID tie-break makes the order total, so no row falls between batches.
					'orderby'                => array(
						'title' => 'ASC',
						'ID'    => 'ASC',
					),
					'posts_per_page'         => $wanted,
					'paged'                  => $page,
					'no_found_rows'          => true,
					'update_post_term_cache' => false,
					'update_post_meta_cache' => false,
				)
			);

			if ( array() !== $batch && $gate_to_viewer ) {
				Visibility::instance()->prime_gate_meta( array_map( static fn( \WP_Post $doc ): int => (int) $doc->ID, $batch ) );
			}

			foreach ( $batch as $document ) {
				if ( $this->user_can_pick_faq_source( (int) $document->ID ) ) {
					$pickable[] = $document;
				}
			}

			$full        = count( $pickable ) >= $wanted;
			$rows_remain = count( $batch ) === $wanted;
		} while ( ! $full && $rows_remain && $page < self::FAQ_SOURCE_SEARCH_MAX_BATCHES );

		return array(
			'documents' => array_slice( $pickable, 0, self::FAQ_SOURCE_SEARCH_SIZE ),
			'has_more'  => $full || $rows_remain,
		);
	}

	/**
	 * The picker's options for a user who may pick every document, without post rows.
	 *
	 * The same documents, in the same order, as the checked read in
	 * {@see self::render_faq_source_meta_box()}, one more than the cap so a surplus
	 * proves the list was cut. The selection stays a query asking for IDs, and the
	 * stored titles come from one narrow read, as the hub-page selector's do. The
	 * rows are not post objects and never reach a post cache.
	 *
	 * @return array<int,object{ID:int,post_title:string,post_status:string}> Options, in title order.
	 */
	private function faq_source_option_rows(): array {
		$ids    = array_map(
			'intval',
			get_posts(
				array(
					'dpma_apply_visibility'  => false,
					'post_type'              => $this->document_cpt,
					'posts_per_page'         => self::FAQ_SOURCE_LIMIT + 1,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'post_status'            => 'any',
					'orderby'                => 'title',
					'order'                  => 'ASC',
					'update_post_term_cache' => false,
					'update_post_meta_cache' => false,
				)
			)
		);
		$titles = Visibility::stored_titles_for( $ids );

		$statuses = $this->faq_source_statuses( $ids );
		$rows     = array();
		foreach ( $ids as $id ) {
			// A document deleted between the reads has no row and is left out.
			if ( isset( $titles[ $id ] ) ) {
				$rows[] = (object) array(
					'ID'          => $id,
					'post_title'  => $titles[ $id ],
					'post_status' => $statuses[ $id ] ?? (string) get_post_status( $id ),
				);
			}
		}
		return $rows;
	}

	/**
	 * The status of each listed document, one IDs query per registered status.
	 *
	 * `any` is every status not excluded from search, so these are the statuses
	 * the list can hold. A document left over carries a status WordPress no longer
	 * has: the caller reads that document alone, so it keeps its label.
	 *
	 * @param int[] $ids Listed document IDs.
	 * @return array<int,string> Document ID => status.
	 */
	private function faq_source_statuses( array $ids ): array {
		if ( array() === $ids ) {
			return array();
		}

		$statuses = array();
		foreach ( get_post_stati( array( 'exclude_from_search' => false ) ) as $status ) {
			$matching = get_posts(
				array(
					'dpma_apply_visibility'  => false,
					'post_type'              => $this->document_cpt,
					'post__in'               => $ids,
					'posts_per_page'         => count( $ids ),
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'post_status'            => $status,
					'orderby'                => 'none',
					'update_post_term_cache' => false,
					'update_post_meta_cache' => false,
				)
			);
			foreach ( $matching as $id ) {
				$statuses[ (int) $id ] = (string) $status;
			}
		}
		return $statuses;
	}

	/**
	 * Whether every document is one the current user may pick, known without reading any.
	 *
	 * With `map_meta_cap` on, core maps `edit_post` on a document to these four
	 * primitives at most, for any status the picker lists, so a user who holds them
	 * all passes {@see self::user_can_pick_faq_source()} on every document. A type
	 * registered without `map_meta_cap` answers `edit_post` its own way, so the proof
	 * does not apply and the per-document check runs. The proof also holds only while
	 * nothing else can answer `edit_post`, so a capability filter this method cannot
	 * vouch for ends it too (F24-04). A wrong "no" costs bytes; a wrong "yes" would
	 * list a title.
	 *
	 * @return bool
	 */
	private function user_can_pick_every_faq_source(): bool {
		$document_type = get_post_type_object( $this->document_cpt );
		if ( ! $document_type || empty( $document_type->map_meta_cap ) ) {
			return false;
		}

		foreach ( array( 'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts' ) as $primitive ) {
			if ( ! isset( $document_type->cap->$primitive ) || ! current_user_can( (string) $document_type->cap->$primitive ) ) {
				return false;
			}
		}

		return ! $this->capability_filters_may_refuse_edit_post();
	}

	/**
	 * Whether a callback on the capability filters could refuse `edit_post` on one document.
	 *
	 * `has_filter()` cannot answer this: Free and core hook these filters on every
	 * request. Their callbacks are named here because none of them refuses
	 * `edit_post`, and anything unnamed counts as one that might.
	 *
	 * @return bool
	 */
	private function capability_filters_may_refuse_edit_post(): bool {
		global $wp_filter;

		foreach ( array( 'map_meta_cap', 'user_has_cap' ) as $hook ) {
			$priorities = isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : array();
			foreach ( $priorities as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( ! self::capability_callback_leaves_edit_post_alone( $callback['function'] ) ) {
						return true;
					}
				}
			}
		}
		return false;
	}

	/**
	 * Whether a capability filter callback is one known not to refuse `edit_post`.
	 *
	 * Core's three only grant; Free's own act on `edit_term`, `delete_term`,
	 * CAP_APPROVE_PENDING and CAP_DECIDE_PENDING alone.
	 *
	 * @param mixed $callback The registered callback.
	 * @return bool
	 */
	private static function capability_callback_leaves_edit_post_alone( $callback ): bool {
		if ( is_string( $callback ) ) {
			return in_array( $callback, array( 'wp_maybe_grant_install_languages_cap', 'wp_maybe_grant_resume_extensions_caps', 'wp_maybe_grant_site_health_caps' ), true );
		}

		if ( ! is_array( $callback ) ) {
			return false;
		}

		$target = $callback[0] ?? null;
		$method = $callback[1] ?? '';

		return ( $target instanceof CPT_Manager && 'restrict_document_type_term_changes' === $method )
			|| ( $target instanceof self && in_array( $method, array( 'map_approve_pending_cap', 'map_decide_pending_cap' ), true ) );
	}

	/**
	 * Whether the current user may link a document as a FAQ's source.
	 *
	 * A user who can edit the document may; otherwise they must be able to read it
	 * AND pass the plugin's own audience/confidentiality gate. A missing id or a
	 * post that is not a document is never a valid source.
	 *
	 * @param int $document_id Candidate source document ID.
	 * @return bool
	 */
	private function user_can_pick_faq_source( int $document_id ): bool {
		if ( $document_id <= 0 || get_post_type( $document_id ) !== $this->document_cpt ) {
			return false;
		}

		if ( current_user_can( 'edit_post', $document_id ) ) {
			return true;
		}

		return current_user_can( 'read_post', $document_id ) && Visibility::instance()->user_can_view( $document_id );
	}

	/**
	 * Whether the current user may write a link from a FAQ to a source document.
	 *
	 * The F24-04 rule, shared by every writer of `_dpma_faq_source_document_id`,
	 * because the FAQ inherits the source's confidentiality and audience. Unlinking (0) and re-posting the
	 * link the FAQ already carries are not new links and stay allowed; anything
	 * else must be a document the user may pick.
	 *
	 * @since 1.0.0
	 *
	 * @param int $faq_id      FAQ post ID.
	 * @param int $document_id Candidate source document ID (0 unlinks).
	 * @return bool
	 */
	public function user_can_link_faq_source( int $faq_id, int $document_id ): bool {
		if ( 0 === $document_id ) {
			return true;
		}

		if ( $faq_id > 0 && $document_id === (int) get_post_meta( $faq_id, '_dpma_faq_source_document_id', true ) ) {
			return true;
		}

		return $this->user_can_pick_faq_source( $document_id );
	}

	/**
	 * Sanitize FAQ meta: order
	 *
	 * @param mixed $value Value to sanitize.
	 * @return int
	 */
	public function sanitize_faq_meta_faq_order( $value ): int {
		return absint( $value );
	}

	/**
	 * Sanitize FAQ meta: audience
	 *
	 * @param mixed $value Value to sanitize.
	 * @return array
	 */
	public function sanitize_faq_meta_audience( $value ): array {
		// F6-03 — array_map() sanitises VALUES only; keys passed through
		// untouched, and nothing checked the slugs against real roles.
		// Audience::sanitize_role_list() discards keys, validates against
		// registered roles and de-duplicates.
		// D-8 J8 — a store write (Role_Terms::save()) keeps every role key it was
		// given, whose input the caller validated: a role deleted from the site
		// stays on the post that lists it, which stays restricted.
		if ( class_exists( Audience_Store::class, false ) && Audience_Store::writing_verbatim() ) {
			return Audience_Store::sanitized_listed( $value );
		}
		return \Dpma\Audience::sanitize_role_list( $value );
	}

	/**
	 * Sanitize FAQ meta: confidentiality (F-S46-01) — the document's levels, as
	 * the FAQ copies its source document's.
	 *
	 * @param mixed $value Value to sanitize.
	 * @return string
	 */
	public function sanitize_faq_meta_confidentiality( $value ): string {
		return $this->sanitize_meta_confidentiality( $value );
	}

	/**
	 * Sanitize FAQ meta: view_count
	 *
	 * @param mixed $value Value to sanitize.
	 * @return int
	 */
	public function sanitize_faq_meta__view_count( $value ): int {
		return absint( $value );
	}

	/**
	 * Sanitize FAQ meta: source document ID
	 *
	 * @param mixed $value Value to sanitize.
	 * @return int
	 */
	public function sanitize_faq_meta__faq_source_document_id( $value ): int {
		// F-S41-06 — a FAQ's source is a DOCUMENT; any other post id (a page, an
		// attachment, a missing post) is stored as 0, "none", at this registered
		// boundary rather than at each writer (as sanitize_meta_superseded_by() does).
		$source_id = absint( $value );

		return ( $source_id > 0 && get_post_type( $source_id ) === $this->document_cpt ) ? $source_id : 0;
	}
}
