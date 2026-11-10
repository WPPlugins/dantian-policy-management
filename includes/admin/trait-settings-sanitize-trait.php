<?php
/**
 * Settings — sanitize callbacks and frontend meta field helpers.
 *
 * Extracted from class-settings.php as part of S2-4.
 *
 * @package Dpma\Admin
 */

namespace Dpma\Admin;

use Dpma\Acknowledgements;
use Dpma\Approver_Rule;
use Dpma\Content_Keys;
use Dpma\Document_Status;
use Dpma\Visibility;

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/class-approver-rule.php';

trait Settings_Sanitize_Trait {

	/**
	 * The owner title key each posted repeater row index became in this request.
	 *
	 * Set by sanitize_owner_roles() from the repeater's rows, and read by
	 * sanitize_owner_assignments(), which options.php runs later in the same
	 * request, to resolve each row's assignee select. Null until the rows shape
	 * has been sanitized: a key-keyed value (import, update_option(), core's
	 * second pass on a first save) leaves it as it is.
	 *
	 * @var array<int|string,string>|null
	 */
	private ?array $owner_role_row_slugs = null;

	/**
	 * Sanitize the acknowledgement expiry schedules (F-S1-18).
	 *
	 * Returns the {@see Acknowledgements::SCHEDULES_OPTION} shape
	 * `{ next_id, schedules: [ { id, name, dates } ] }`. A schedule keeps the
	 * id it was posted with, so deleting one never re-points a document at
	 * another; a row with no id (added on the settings screen) or a repeated id
	 * is given `next_id`, which only ever goes up — it starts from the stored
	 * high-water mark and is raised past every kept id — so a deleted
	 * schedule's id is never handed out again.
	 *
	 * Accepts every shape that reaches it:
	 * - the settings form, `{ schedules: [ { id?, name, dates: "MM-DD, …" } ] }`;
	 * - this method's own output (core and the settings import each run the
	 *   sanitizer twice, so it must be idempotent);
	 * - the empty-table presence sentinel (`''`): no schedules, high-water kept.
	 *
	 * @param mixed $value Input value.
	 * @return array{next_id:int, schedules:list<array{id:int, name:string, dates:string[]}>}
	 */
	public function sanitize_ack_schedules( $value ): array {
		$stored  = Acknowledgements::normalize_expiry_schedules( get_option( Acknowledgements::SCHEDULES_OPTION, array() ) );
		$next_id = $stored['next_id'];
		$rows    = array();

		if ( is_array( $value ) && array_key_exists( 'schedules', $value ) ) {
			$rows = is_array( $value['schedules'] ) ? array_values( $value['schedules'] ) : array();
			if ( isset( $value['next_id'] ) && is_numeric( $value['next_id'] ) && (int) $value['next_id'] <= 1000000000 ) {
				$next_id = max( $next_id, (int) $value['next_id'] );
			}
		}

		// Raise the high-water mark past every id that will be kept BEFORE
		// allocating, so a new row can never take an id a later posted row holds.
		foreach ( $rows as $row ) {
			$id = is_array( $row ) ? $this->posted_schedule_id( $row ) : null;
			if ( null !== $id ) {
				$next_id = max( $next_id, $id + 1 );
			}
		}

		$sanitized = array();
		$used_ids  = array();

		foreach ( $rows as $schedule ) {
			if ( ! is_array( $schedule ) ) {
				continue;
			}

			$name = sanitize_text_field( $schedule['name'] ?? '' );
			if ( empty( $name ) ) {
				continue;
			}

			$dates_raw = $schedule['dates'] ?? '';
			if ( is_string( $dates_raw ) ) {
				$dates_raw = array_map( 'trim', explode( ',', $dates_raw ) );
			}

			if ( ! is_array( $dates_raw ) || empty( $dates_raw ) ) {
				continue;
			}

			$dates = array();
			foreach ( $dates_raw as $date ) {
				if ( ! is_scalar( $date ) ) {
					continue;
				}
				$date = sanitize_text_field( (string) $date );
				if ( $this->is_valid_mm_dd( $date ) ) {
					$dates[] = $date;
				}
			}

			// Duplicates collapse first: `01-01, 01-01` is one boundary, not two.
			$dates = array_values( array_unique( $dates ) );

			if ( count( $dates ) < 2 ) {
				continue; // A schedule needs at least 2 boundary dates to be useful
			}

			$id = $this->posted_schedule_id( $schedule );
			if ( null === $id || isset( $used_ids[ $id ] ) ) {
				$id = $next_id;
				++$next_id;
			}
			$used_ids[ $id ] = true;

			sort( $dates );
			$sanitized[] = array(
				'id'    => $id,
				'name'  => $name,
				'dates' => $dates,
			);
		}

		return array(
			'next_id'   => $next_id,
			'schedules' => $sanitized,
		);
	}

	/**
	 * The id a posted schedule row carries, or null when it carries none.
	 *
	 * @param array<string,mixed> $row Posted row.
	 * @return int|null
	 */
	private function posted_schedule_id( array $row ): ?int {
		if ( ! isset( $row['id'] ) || ! is_scalar( $row['id'] ) ) {
			return null;
		}
		$raw = trim( (string) $row['id'] );
		// Nine digits bounds the id far above any real count of schedules and
		// keeps `next_id` an int (an overlong digit string casts to PHP_INT_MAX).
		return ( '' !== $raw && strlen( $raw ) <= 9 && ctype_digit( $raw ) ) ? (int) $raw : null;
	}

	/**
	 * Sanitize reminder days array
	 *
	 * @param mixed $value Input value.
	 * @return array
	 */
	public function sanitize_reminder_days( $value ): array {
		if ( is_string( $value ) ) {
			$value = array_map( 'trim', explode( ',', $value ) );
		}

		if ( ! is_array( $value ) ) {
			return array( 30, 7, 1 );
		}

		return $this->normalise_day_list( $value );
	}

	/**
	 * The one definition of a valid reminder-day list, shared by the plain reminder
	 * settings and the risk-cadence matrix: {@see Document_Status::normalise_day_list()}.
	 *
	 * @param array<int|string,mixed> $raw Submitted entries.
	 * @return int[]
	 */
	private function normalise_day_list( array $raw ): array {
		return Document_Status::normalise_day_list( $raw );
	}

	/**
	 * Parse a submitted whole number, or null when it is not one in $min..$max:
	 * {@see Document_Status::parse_int_in_range()}.
	 *
	 * @param mixed $value Submitted value.
	 * @param int   $min   Lowest accepted value.
	 * @param int   $max   Highest accepted value.
	 * @return int|null
	 */
	private static function parse_int_in_range( $value, int $min, int $max ): ?int {
		return Document_Status::parse_int_in_range( $value, $min, $max );
	}

	/**
	 * Sanitize owner roles
	 *
	 * @param mixed $value Input value.
	 * @return array
	 */
	public function sanitize_owner_roles( $value ): array {
		$dropped   = array();
		$row_slugs = null;
		$clean     = $this->parse_owner_roles( $value, $dropped, $row_slugs );

		if ( null !== $row_slugs ) {
			$this->owner_role_row_slugs = $row_slugs;
		}

		if ( ! empty( $dropped ) ) {
			// F-S13-02 — each title is quoted by a translatable pattern and the list
			// is joined by core's translated separators (wp_sprintf_l), so no English
			// punctuation is assembled outside a translatable string.
			$quoted = array_map(
				static function ( string $name ): string {
					/* translators: %s: the key or name of an owner title row that was not saved. */
					return sprintf( _x( '“%s”', 'quoted owner title', 'dantian-policy-management' ), $name );
				},
				$dropped
			);

			add_settings_error(
				'dpma_document_owner_roles',
				'incomplete_owner_role_row',
				sprintf(
					/* translators: %s: list of the keys or names identifying each dropped row, each in quotation marks */
					_n(
						'The owner title row %s was not saved because only the title key or the title name was filled in — both are required.',
						'The owner title rows %s were not saved because only the title key or the title name was filled in for each — both are required.',
						count( $dropped ),
						'dantian-policy-management'
					),
					// settings_errors() interpolates the message straight
					// into markup without escaping it, so escape at the
					// point of output. Both values are already sanitized
					// (sanitize_key / sanitize_text_field) — this is the
					// belt to that braces.
					esc_html( wp_sprintf_l( '%l', $quoted ) )
				),
				'warning'
			);
		}

		return $clean;
	}

	/**
	 * Normalise a submitted owner-role value without raising any notice.
	 *
	 * Pure: the same input always yields the same roles, so a sibling sanitizer
	 * can preview what the owner-role option is about to store without queuing
	 * its dropped-row warning a second time.
	 *
	 * @param mixed                         $value     Input value (newline text, repeater rows or slug => label).
	 * @param string[]                      $dropped   Receives the slug/label naming each half-filled row.
	 * @param array<int|string,string>|null $row_slugs Receives, for repeater rows, each kept row's index => key;
	 *                                                 left null for any other shape.
	 * @return array<string,string> Slug => label.
	 */
	private function parse_owner_roles( $value, array &$dropped, ?array &$row_slugs = null ): array {
		if ( is_string( $value ) ) {
			$lines = array_filter( array_map( 'trim', explode( "\n", $value ) ) );
			$roles = array();
			foreach ( $lines as $line ) {
				if ( strpos( $line, ':' ) !== false ) {
					list( $slug, $label ) = array_map( 'trim', explode( ':', $line, 2 ) );
					$slug                 = sanitize_key( $slug );
					$label                = sanitize_text_field( $label );
					if ( $slug && $label ) {
						$roles[ $slug ] = $label;
					}
				}
			}
			return $roles;
		}

		if ( is_array( $value ) ) {
			$clean = array();
			foreach ( $value as $key => $val ) {
				// Repeater row shape: array( 'slug' => …, 'label' => … ), as
				// submitted by the Document Owner Roles repeater UI.
				if ( is_array( $val ) ) {
					$row_slugs ??= array();

					$raw_slug  = $val['slug'] ?? '';
					$raw_label = $val['label'] ?? '';
					// A nested slug or label (rows[0][slug][]=x) is not a role: skip the
					// row rather than cast an array to the string "array".
					if ( ! is_scalar( $raw_slug ) || ! is_scalar( $raw_label ) ) {
						continue;
					}
					$slug  = sanitize_key( (string) $raw_slug );
					$label = sanitize_text_field( (string) $raw_label );
				} else {
					// The stored shape, slug => label (a save of the stored value).
					$slug  = sanitize_key( (string) $key );
					$label = sanitize_text_field( (string) $val );
				}

				if ( '' !== $slug && '' !== $label ) {
					$clean[ $slug ] = $label;
					if ( is_array( $val ) ) {
						$row_slugs[ $key ] = $slug;
					}
				} elseif ( '' !== $slug || '' !== $label ) {
					// F-3: a half-filled row is genuinely unstorable, but the
					// admin must be told — WordPress core prints its own
					// generic "Settings saved." regardless, so a silent drop
					// here looks like swallowed input. A wholly blank row (the
					// repeater's own template row) hits neither branch and is
					// never reported. Name the row by whichever field the
					// admin actually filled in.
					$dropped[] = '' !== $slug ? $slug : $label;
				}
			}

			return $clean;
		}

		return array();
	}

	/**
	 * Sanitize owner assignments
	 *
	 * Accepts the settings form's `rows` shape, one assignee per owner-title
	 * repeater row (`rows[<row index>] => user ID`), the `was` shape of a viewer
	 * who may not pick an assignee (`was[<row index>] => the title key the row was
	 * saved under`, which carries a stored assignee to a renamed title and posts
	 * no user ID), and the stored shape (owner title key => user ID) that an
	 * import, update_option() or core's second sanitize pass sends. All are
	 * judged by the same checks.
	 *
	 * @param mixed $value Input value.
	 * @return array
	 */
	public function sanitize_owner_assignments( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$stored = get_option( 'dpma_document_owner_assignments', array() );
		$stored = is_array( $stored ) ? $stored : array();

		// Titles whose stored assignee a rename carried over: not a new pick.
		$carried = array();

		if ( isset( $value['rows'] ) && is_array( $value['rows'] ) ) {
			$value = $this->owner_assignments_from_rows( $value['rows'] ) ?? $stored;
		} elseif ( isset( $value['was'] ) && is_array( $value['was'] ) ) {
			$value = $this->owner_assignments_carried_over( $value['was'], $stored, $carried ) ?? $stored;
		}

		$owner_roles = get_option( 'dpma_document_owner_roles', array() );
		$candidates  = array();

		foreach ( $value as $slug => $user_id ) {
			$slug = sanitize_key( $slug );
			if ( ! isset( $owner_roles[ $slug ] ) ) {
				continue;
			}

			if ( ! is_scalar( $user_id ) ) {
				continue;
			}

			// A whole number only: absint() would turn "-5" or "5abc" into user 5 and
			// assign the document to someone the admin never chose (F-S14-03).
			$user_id = self::parse_int_in_range( $user_id, 1, PHP_INT_MAX );
			if ( null !== $user_id ) {
				$candidates[ $slug ] = $user_id;
			}
		}

		if ( array() === $candidates ) {
			return array();
		}

		// Keep only a user that exists: a deleted user's id would be stored and
		// later dereferenced as the document owner. Every candidate is loaded in one
		// batch first, so each get_userdata() below reads the user cache.
		cache_users( array_values( array_unique( $candidates ) ) );

		// D0036 — the role policy binds the saved value, not only the picker: a user
		// holding none of the allowed roles is refused and named. No allowed roles
		// means no restriction, as the picker lists it. The allowed roles are
		// registered ahead of the assignments, so options.php has already stored
		// this save's list when it is read here.
		$allowed = $this->get_owner_assignment_allowed_roles();
		$clean   = array();
		$refused = array();

		// CR-F-02 — an assignment that is unchanged from the stored one survives even
		// when its user has since left the allowed roles: the picker keeps that owner
		// preselected and labelled "(no longer eligible)" (F-S10-01), so every save of
		// the form posts them back. The role check binds a NEW pick only. options.php
		// has not stored this save yet, so $stored (read above) holds the previous
		// pairs.
		foreach ( $candidates as $slug => $user_id ) {
			$user = get_userdata( $user_id );
			if ( false === $user ) {
				continue;
			}

			$unchanged = isset( $carried[ $slug ] ) || ( isset( $stored[ $slug ] ) && is_scalar( $stored[ $slug ] ) && (string) $user_id === (string) $stored[ $slug ] );
			if ( ! $unchanged && array() !== $allowed && array() === array_intersect( (array) $user->roles, $allowed ) ) {
				/* translators: 1: owner title key, 2: display name of the user who was not assigned. */
				$refused[] = sprintf( _x( '“%1$s” (%2$s)', 'refused owner assignment', 'dantian-policy-management' ), $slug, sanitize_text_field( (string) $user->display_name ) );
				continue;
			}

			$clean[ $slug ] = $user_id;
		}

		if ( array() !== $refused ) {
			add_settings_error(
				'dpma_document_owner_assignments',
				'owner_assignment_role_not_allowed',
				sprintf(
					/* translators: %s: list of the owner titles and users that were not assigned, each in quotation marks */
					_n(
						'The owner assignment %s was not saved because the user does not hold any of the WordPress roles allowed to be owners.',
						'The owner assignments %s were not saved because the users do not hold any of the WordPress roles allowed to be owners.',
						count( $refused ),
						'dantian-policy-management'
					),
					// settings_errors() prints the message unescaped, so escape here.
					esc_html( wp_sprintf_l( '%l', $refused ) )
				),
				'warning'
			);
		}

		return $clean;
	}

	/**
	 * Key the form's per-row assignees by the owner title each row became.
	 *
	 * Each owner-title repeater row posts its assignee under the row's own index,
	 * so a title added or renamed on this save is assigned in the same save. The
	 * index resolves through the map sanitize_owner_roles() recorded earlier in
	 * the request; a row it did not keep (blank or half-filled) has no title, so
	 * its assignee is dropped with it.
	 *
	 * @param array<int|string,mixed> $rows Row index => posted user ID.
	 * @return array<string,mixed>|null Owner title key => posted user ID, or null
	 *                                  when no owner-title rows were sanitized in
	 *                                  this request, so a row index means nothing.
	 */
	private function owner_assignments_from_rows( array $rows ): ?array {
		if ( null === $this->owner_role_row_slugs ) {
			return null;
		}

		$by_slug = array();
		foreach ( $rows as $index => $user_id ) {
			if ( isset( $this->owner_role_row_slugs[ $index ] ) ) {
				$by_slug[ $this->owner_role_row_slugs[ $index ] ] = $user_id;
			}
		}

		return $by_slug;
	}

	/**
	 * Carry the stored assignees along with the owner titles that were renamed.
	 *
	 * A viewer who may not pick an assignee posts no user ID. Each saved row
	 * instead posts the key it was saved under (`was[<row index>]`), and the
	 * stored pair for that key is moved to the key the row became (the map
	 * sanitize_owner_roles() recorded earlier in the request). Only pairs already
	 * stored are moved, so no assignee is invented, and one pair is claimed at most
	 * once: a prior key that is still a title keeps its own pair, and a second row
	 * naming the same prior key gets nothing. A title removed from the list is not
	 * among the rows, so its pair is dropped.
	 *
	 * @param array<int|string,mixed> $was     Row index => the title key the row was saved under.
	 * @param array<int|string,mixed> $stored  The stored assignments, owner title key => user ID.
	 * @param array<string,true>      $carried Receives the keys whose assignee came from a different key.
	 * @return array<string,mixed>|null Owner title key => stored user ID, or null when
	 *                                  no owner-title rows were sanitized in this
	 *                                  request, so a row index means nothing.
	 */
	private function owner_assignments_carried_over( array $was, array $stored, array &$carried ): ?array {
		if ( null === $this->owner_role_row_slugs ) {
			return null;
		}

		$kept   = array_flip( $this->owner_role_row_slugs );
		$priors = array();

		foreach ( $this->owner_role_row_slugs as $index => $slug ) {
			$prior = $slug;
			if ( isset( $was[ $index ] ) && is_scalar( $was[ $index ] ) ) {
				$prior = sanitize_key( (string) $was[ $index ] );
			}

			$priors[ $slug ] = '' === $prior ? $slug : $prior;
		}

		$claimed = array();
		$by_slug = array();
		foreach ( $priors as $slug => $prior ) {
			if ( $prior === $slug ) {
				if ( isset( $stored[ $slug ] ) ) {
					$by_slug[ $slug ] = $stored[ $slug ];
				}
				continue;
			}

			if ( isset( $kept[ $prior ] ) || isset( $claimed[ $prior ] ) || ! isset( $stored[ $prior ] ) ) {
				continue;
			}

			$by_slug[ $slug ]  = $stored[ $prior ];
			$carried[ $slug ]  = true;
			$claimed[ $prior ] = true;
		}

		return $by_slug;
	}

	/**
	 * The WordPress roles whose users may be assigned as document owners.
	 *
	 * Approver_Rule::owner_assignment_roles() is the one reading of
	 * `dpma_owner_assignment_roles`. An empty list means no restriction.
	 *
	 * @return string[] Role slugs; empty for any role.
	 */
	private function get_owner_assignment_allowed_roles(): array {
		return Approver_Rule::owner_assignment_roles();
	}

	/**
	 * The owner roles as they will stand once the current save completes.
	 *
	 * Sign-off roles are registered after dpma_document_owner_roles, and
	 * options.php sanitizes and writes a group's options in registration order,
	 * so get_option() already returns the list this save wrote (or kept). A
	 * settings import writes the keys in file order and the export lists the
	 * owner roles first, so the stored value decides there too.
	 *
	 * @return array<string,string> Slug => label.
	 */
	private function owner_roles_being_saved(): array {
		$stored = get_option( 'dpma_document_owner_roles', array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Sanitize the delegated sign-off owner roles (R101-24): keep only slugs of
	 * owner roles that will exist once this save completes (F09-08).
	 *
	 * @param mixed $value Submitted value.
	 * @return string[]
	 */
	public function sanitize_signoff_owner_roles( $value ): array {
		$owner_roles = array_map( 'strval', array_keys( $this->owner_roles_being_saved() ) );
		$clean       = array();

		foreach ( (array) $value as $slug ) {
			if ( ! is_scalar( $slug ) ) {
				continue;
			}
			$slug = sanitize_key( (string) $slug );
			if ( '' !== $slug && in_array( $slug, $owner_roles, true ) ) {
				$clean[] = $slug;
			}
		}

		return array_values( array_unique( $clean ) );
	}

	/**
	 * Sanitize a submitted list of role slugs.
	 *
	 * Drops the empty hidden-fallback value the multi-select fields submit,
	 * validates every slug against the roles actually registered on the
	 * site, de-duplicates, and reindexes so the stored value is always a
	 * clean list of real role slugs.
	 *
	 * @param mixed $value Input value (array of slugs).
	 * @return array<int,string>
	 */
	public function sanitize_role_slugs( $value ): array {
		$all_roles = array_keys( wp_roles()->roles );
		$clean     = array();

		foreach ( (array) $value as $slug ) {
			if ( ! is_scalar( $slug ) ) {
				continue;
			}
			$slug = sanitize_key( (string) $slug );
			if ( '' !== $slug && in_array( $slug, $all_roles, true ) ) {
				$clean[] = $slug;
			}
		}

		return array_values( array_unique( $clean ) );
	}



	/**
	 * Sanitize the per-document-type Edit Suggestion role matrix (F6).
	 *
	 * Shape: `array( '<doctype-slug>' => array( '<role-slug>', … ) )`, plus the
	 * "Other (no type)" row under Content_Keys::UNTYPED_DOCUMENT_TYPE. Keys are
	 * sanitised as taxonomy slugs and values as role slugs; the renderer's
	 * hidden present-marker and any non-array entries are dropped, and document
	 * types with no roles selected are omitted entirely.
	 *
	 * @param mixed $value Input value.
	 * @return array<string,array<int,string>>
	 */
	public function sanitize_doctype_suggestion_roles( $value ): array {
		// Journey F-1 (2026-07-19): core sanitizes TWICE when update_option()
		// falls through to add_option() (first save of a defaulted option) —
		// the second pass receives the FIRST pass's OUTPUT, which no longer
		// carries the [__present] marker, so the marker gate below read the
		// legitimate fresh save as "grid not rendered" and discarded it
		// ("Settings saved." while the selection was lost). Memo the last
		// output for the request and pass it through unchanged.
		static $last_clean = null;
		if ( null !== $last_clean && $value === $last_clean ) {
			return $last_clean;
		}

		$stored = get_option( 'dpma_doctype_suggestion_roles', array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		// P-M1: this matrix shares an option group with several settings tabs, so
		// a save from ANY tab re-runs this sanitizer. The grid emits a hidden
		// `[__present]` marker (render_doctype_suggestion_roles_field) whenever it
		// is actually rendered. Without that marker the grid was NOT on the saved
		// tab, so the input can't represent the matrix — return the stored value
		// unchanged rather than wiping it to array() (the observed data loss: a
		// populated matrix silently became array() on an unrelated tab save).
		if ( ! is_array( $value ) || ! isset( $value['__present'] ) ) {
			$last_clean = $stored;
			return $stored;
		}

		// Validate every submitted role slug against the roles actually
		// registered on this site, matching the allowlist discipline the sibling
		// sanitizers already apply (sanitize_role_slugs() -> wp_roles()->roles).
		// sanitize_key()
		// alone only normalises the character set — it would happily store an
		// arbitrary slug that grants nothing and can never be cleared from the UI.
		$all_roles = array_keys( wp_roles()->roles );

		$clean = array();
		foreach ( $value as $doctype => $roles ) {
			if ( '__present' === $doctype || ! is_array( $roles ) ) {
				continue; // Drops the hidden present-marker and any scalar noise.
			}
			$doctype_slug = sanitize_key( $doctype );
			if ( '' === $doctype_slug ) {
				continue;
			}
			$role_slugs = array();
			foreach ( $roles as $role ) {
				if ( ! is_scalar( $role ) ) {
					continue;
				}
				$role_slug = sanitize_key( (string) $role );
				if ( '' !== $role_slug && in_array( $role_slug, $all_roles, true ) ) {
					$role_slugs[] = $role_slug;
				}
			}
			if ( ! empty( $role_slugs ) ) {
				$clean[ $doctype_slug ] = array_values( array_unique( $role_slugs ) );
			}
		}

		// P-M1: preserve stored entries the grid could not represent. A stored
		// doc-type slug that is no longer a current document_type term has no row
		// on the grid, so it is absent from the submission for the same reason an
		// intentionally-cleared current row is — but only the stale one must be
		// kept (a cleared current row is an honoured user choice). Distinguish by
		// the live term list.
		$document_type_tax = Content_Keys::document_type();
		$current_terms     = get_terms(
			array(
				'taxonomy'   => $document_type_tax,
				'hide_empty' => false,
				'fields'     => 'slugs',
			)
		);
		$rendered_slugs = is_wp_error( $current_terms ) ? array() : array_map( 'sanitize_key', (array) $current_terms );

		// FREE-M3 (C3): the "Other (no type)" row is always on the grid, so an
		// absent submission for it is a cleared row, not a stale slug. Its key
		// (`__untyped`) is a well-formed slug that survives sanitize_key() above;
		// only `__present` is dropped there. A current Form term counts as
		// rendered too: the grid skips it (Forms take no suggestions), so a row
		// stored for it before that is dropped on the next save, not kept.
		$rendered_slugs[] = Content_Keys::UNTYPED_DOCUMENT_TYPE;

		// Stored entries for document types the grid cannot render are carried
		// forward exactly as stored. They were validated against the site's
		// roles on the save that stored them; they are not re-validated against
		// the live role list, because a role-providing plugin that is
		// temporarily inactive would otherwise erase configuration the grid
		// cannot show. Each key and role must still be a well-formed slug as
		// stored — a malformed value is dropped, never rewritten into a new one.
		$slug_pattern = '/^[a-z0-9_-]+$/';
		foreach ( $stored as $slug => $roles ) {
			if ( ! is_string( $slug ) || 1 !== preg_match( $slug_pattern, $slug ) || isset( $clean[ $slug ] ) || in_array( $slug, $rendered_slugs, true ) || ! is_array( $roles ) || empty( $roles ) ) {
				continue;
			}
			$role_slugs = array();
			foreach ( $roles as $role ) {
				// A live role, or one this matrix stored (its plugin may be inactive).
				if ( is_string( $role ) && 1 === preg_match( $slug_pattern, $role ) ) {
					$role_slugs[] = $role;
				}
			}
			if ( ! empty( $role_slugs ) ) {
				$clean[ $slug ] = array_values( array_unique( $role_slugs ) );
			}
		}

		$last_clean = $clean;
		return $clean;
	}



	/**
	 * Get frontend document metadata field choices.
	 *
	 * @return array<string,string>
	 */
	private function get_frontend_document_meta_field_choices(): array {
		return array(
			// Version group.
			'version'               => __( 'Version', 'dantian-policy-management' ),
			'effective_from'        => __( 'Effective from', 'dantian-policy-management' ),
			'modified_date'         => __( 'Last version update', 'dantian-policy-management' ),
			'version_history'       => __( 'Version history', 'dantian-policy-management' ),
			// Review group.
			'last_reviewed'         => __( 'Last reviewed', 'dantian-policy-management' ),
			'next_review'           => __( 'Next review due', 'dantian-policy-management' ),
			'review_cycle'          => __( 'Review cycle', 'dantian-policy-management' ),
			// Document metadata.
			'owner'                 => __( 'Owner', 'dantian-policy-management' ),
			'document_status'       => __( 'Status banner (superseded/archived)', 'dantian-policy-management' ),
			'regulatory_frameworks' => __( 'Regulatory frameworks', 'dantian-policy-management' ),
			'related_documents'     => __( 'Related documents', 'dantian-policy-management' ),
			// Metrics.
			'reading_time'          => __( 'Reading time', 'dantian-policy-management' ),
			'view_count'            => __( 'View count', 'dantian-policy-management' ),
		);
	}

	/**
	 * Get default frontend document metadata field configuration.
	 *
	 * Returns the new associative format where each field key maps to an array
	 * with 'roles' (array of role slugs, or ['all']) and 'pdf_export' (bool).
	 *
	 * @return array<string,array{roles:string[],pdf_export:bool,knowledge_hub:bool,document_hub:bool}>
	 */
	private function get_default_frontend_document_meta_fields(): array {
		$defaults = array();
		foreach ( array_keys( $this->get_frontend_document_meta_field_choices() ) as $key ) {
			$defaults[ $key ] = array(
				'roles'         => array( 'all' ),
				'pdf_export'    => true,
				'knowledge_hub' => true,
				'document_hub'  => false,
			);
		}
		return $defaults;
	}

	/**
	 * Read the stored option.
	 *
	 * A pure read. An empty stored array counts as "not set" and returns the
	 * defaults, not "every field off".
	 *
	 * @return array<string,array{roles:string[],pdf_export:bool,knowledge_hub:bool,document_hub:bool}>
	 */
	public function get_frontend_document_meta_fields_config(): array {
		$stored = get_option( 'dpma_frontend_document_meta_fields', null );

		// No value stored yet — return defaults.
		if ( empty( $stored ) || ! is_array( $stored ) ) {
			return $this->get_default_frontend_document_meta_fields();
		}

		// Ensure all known fields exist (handles new fields added after initial save).
		$defaults = $this->get_default_frontend_document_meta_fields();
		foreach ( $defaults as $key => $default_config ) {
			if ( ! isset( $stored[ $key ] ) ) {
				$stored[ $key ] = $default_config;
			}
		}

		return $stored;
	}

	/**
	 * Sanitize frontend document metadata field configuration.
	 *
	 * @param mixed $value Input value.
	 * @return array<string,array{roles:string[],pdf_export:bool,knowledge_hub:bool,document_hub:bool}>
	 */
	public function sanitize_frontend_document_meta_fields( $value ): array {
		if ( ! is_array( $value ) ) {
			return $this->get_default_frontend_document_meta_fields();
		}

		$allowed    = array_keys( $this->get_frontend_document_meta_field_choices() );
		$all_roles  = array_keys( wp_roles()->roles );
		$clean      = array();

		foreach ( $allowed as $field_key ) {
			if ( ! isset( $value[ $field_key ] ) || ! is_array( $value[ $field_key ] ) ) {
				$clean[ $field_key ] = array(
					'roles'         => array(),
					'pdf_export'    => false,
					'knowledge_hub' => false,
					'document_hub'  => false,
				);
				continue;
			}

			$field_data = $value[ $field_key ];

			// Sanitize roles ('none' is a UI-only value meaning empty).
			$roles = array();
			if ( isset( $field_data['roles'] ) && is_array( $field_data['roles'] ) ) {
				foreach ( $field_data['roles'] as $role ) {
					// A nested entry (roles[][]=x) is junk, not a role: skip it rather
					// than cast an array to a string.
					if ( ! is_scalar( $role ) ) {
						continue;
					}
					$role = sanitize_key( (string) $role );
					if ( 'none' === $role ) {
						$roles = array();
						break;
					}
					if ( 'all' === $role || in_array( $role, $all_roles, true ) ) {
						$roles[] = $role;
					}
				}
			}

			$clean[ $field_key ] = array(
				'roles'         => array_values( array_unique( $roles ) ),
				'pdf_export'    => ! empty( $field_data['pdf_export'] ),
				'knowledge_hub' => ! empty( $field_data['knowledge_hub'] ),
				'document_hub'  => ! empty( $field_data['document_hub'] ),
			);
		}

		return $clean;
	}

	/**
	 * Sanitize the Document Hub root page (F-S12-05).
	 *
	 * The one rule for what may be saved as the hub: a post ID whose type is
	 * `page`, else 0 (unset). Both writers use it — options.php through
	 * register_setting() and the settings importer — so a non-page ID is refused
	 * the same way on either path. Publish status is deliberately NOT required
	 * here: the picker keeps a saved draft page selectable, and the setup wizard
	 * writes the page it has just created. Whether the page may be shown to a
	 * visitor is decided at read time, where its status can have changed since.
	 *
	 * @param mixed $value Input value.
	 * @return int A page ID, or 0.
	 */
	public static function sanitize_hub_page( $value ): int {
		// A whole number only (F-S14-03): absint() would read "-5" or "5abc" as page 5.
		$page_id = self::parse_int_in_range( $value, 1, PHP_INT_MAX );

		return ( null !== $page_id && 'page' === get_post_type( $page_id ) ) ? $page_id : 0;
	}

	/**
	 * Sanitize a field that holds a little HTML (the PDF header and footer text).
	 *
	 * A named method rather than a bare `wp_kses_post`: kses takes a string, and a
	 * crafted request can post an array for the field. Anything that is not a
	 * string is dropped; a string keeps the tags a post may carry.
	 *
	 * @param mixed $value Input value.
	 * @return string
	 */
	public function sanitize_html_text( $value ): string {
		return is_string( $value ) ? wp_kses_post( $value ) : '';
	}

	/**
	 * Sanitize MM-DD date format
	 *
	 * @param mixed $value Input value.
	 * @return string
	 */
	public function sanitize_mm_dd_date( $value ): string {
		$value = sanitize_text_field( $value );

		// Allow empty value
		if ( empty( $value ) ) {
			return '';
		}

		// Validate MM-DD as a real calendar day, and say so when it is refused:
		// a saved 02-30 would otherwise be dropped without a word.
		if ( ! $this->is_valid_mm_dd( $value ) ) {
			add_settings_error(
				'dpma_annual_compliance_date',
				'invalid_month_day',
				__( 'The annual compliance date is not a real calendar day, so it was not saved. Use MM-DD, for example 06-30.', 'dantian-policy-management' )
			);
			return '';
		}

		return $value;
	}

	/**
	 * Whether a value is a real `MM-DD` calendar day.
	 *
	 * Delegates to the one validator, {@see \Dpma\Clock::is_month_day()}: `02-29`
	 * stays valid (the date recurs and is read against the year it falls in),
	 * while `02-30`, `04-31` and the like are refused.
	 *
	 * @param string $value Candidate `MM-DD`.
	 * @return bool
	 */
	private function is_valid_mm_dd( string $value ): bool {
		return \Dpma\Clock::is_month_day( $value );
	}

	/**
	 * Sanitize the primary brand colour, warning when it is too light to read as text.
	 *
	 * The value is kept as chosen (it is a fill and border colour as well, and a
	 * rejection would throw away a deliberate branding choice). Link, tab and
	 * navigation TEXT uses a darker shade the frontend derives from it, so the
	 * page stays readable; this only tells the admin that is happening (WCAG 2.2
	 * SC 1.4.3, audit 2026-10-06 A11Y-10). A settings_error of type `warning`,
	 * not an error, so the save still goes through.
	 *
	 * @param mixed $value Submitted value.
	 * @return string A #rgb / #rrggbb colour, or '' when the value is not one.
	 */
	public function sanitize_brand_colour_primary( $value ): string {
		$colour = sanitize_hex_color( is_string( $value ) ? $value : '' );
		$colour = is_string( $colour ) ? $colour : '';

		$message = \Dpma\Brand_Contrast::warning_message( $colour );
		if ( '' === $message ) {
			return $colour;
		}

		$this->add_brand_colour_warning_once( 'dpma_brand_colour_primary', 'dpma_brand_colour_contrast', $message );

		return $colour;
	}

	/**
	 * Sanitize the secondary brand colour, noting when a white label will not read on it.
	 *
	 * The secondary is a fill (the button hover and focus colour), never text, so the
	 * only check is the label one the primary's warning already includes. A
	 * settings_error of type `warning`, so the save still goes through.
	 *
	 * @param mixed $value Submitted value.
	 * @return string A #rgb / #rrggbb colour, or '' when the value is not one.
	 */
	public function sanitize_brand_colour_secondary( $value ): string {
		$colour = sanitize_hex_color( is_string( $value ) ? $value : '' );
		$colour = is_string( $colour ) ? $colour : '';

		$message = \Dpma\Brand_Contrast::label_warning_message( $colour );
		if ( '' !== $message ) {
			$this->add_brand_colour_warning_once( 'dpma_brand_colour_secondary', 'dpma_brand_colour_label', $message );
		}

		return $colour;
	}

	/**
	 * Queue a brand-colour warning unless this request already queued it.
	 *
	 * A first save runs the sanitize callback twice (add_option after update_option);
	 * the note is said once.
	 *
	 * @param string $setting Settings-error setting slug.
	 * @param string $code    Settings-error code.
	 * @param string $message Warning text.
	 */
	private function add_brand_colour_warning_once( string $setting, string $code, string $message ): void {
		foreach ( get_settings_errors( $setting ) as $existing ) {
			if ( $code === ( $existing['code'] ?? '' ) ) {
				return;
			}
		}

		add_settings_error( $setting, $code, $message, 'warning' );
	}

	/**
	 * Sanitize re-acknowledgement trigger level
	 *
	 * @param mixed $value Input value.
	 * @return string
	 */
	public function sanitize_reack_trigger_level( $value ): string {
		$allowed = array( 'patch', 'minor', 'major' );
		$value   = sanitize_key( $value );

		return in_array( $value, $allowed, true ) ? $value : 'major';
	}

	/**
	 * Sanitize version history mode.
	 *
	 * @param mixed $value Input value.
	 * @return string
	 */
	public function sanitize_version_history_mode( $value ): string {
		$allowed = array( 'full', 'current' );
		$value   = is_scalar( $value ) ? sanitize_key( (string) $value ) : '';

		return in_array( $value, $allowed, true ) ? $value : 'full';
	}

	/**
	 * Prime what the page-gating rules loop below is about to read.
	 *
	 * The loop reads every named page and document with get_post(), and asks the
	 * pick rule ({@see self::user_can_pick_gating_document()})
	 * about each one a stored rule does not already name; for a user who can read
	 * a document without editing it, that rule reads the three audience and
	 * confidentiality meta keys. Both are loaded here once, before the loop:
	 * the posts in one query, and the gate meta of exactly the documents the rule
	 * will be asked about for a user who cannot edit them. An administrator, and a
	 * save that changes no requirement, prime no gate meta.
	 *
	 * @param array                      $rules          Posted rules.
	 * @param array<int,array<int,true>> $stored_by_page What each stored rule already names, by page ID.
	 * @param string                     $document_cpt   Document post type.
	 */
	private function prime_gating_rule_inputs( array $rules, array $stored_by_page, string $document_cpt ): void {
		$posts = array();
		$asked = array();

		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			$page_id = isset( $rule['page_id'] ) && is_scalar( $rule['page_id'] ) ? absint( $rule['page_id'] ) : 0;
			if ( $page_id > 0 ) {
				$posts[ $page_id ] = $page_id;
				if ( ! isset( $stored_by_page[ $page_id ] ) ) {
					$asked[ $page_id ] = $page_id;
				}
			}

			if ( ! isset( $rule['required_documents'] ) || ! is_array( $rule['required_documents'] ) ) {
				continue;
			}
			foreach ( $rule['required_documents'] as $doc_id ) {
				$doc_id = is_scalar( $doc_id ) ? absint( $doc_id ) : 0;
				if ( $doc_id <= 0 ) {
					continue;
				}
				$posts[ $doc_id ] = $doc_id;
				if ( ! isset( $stored_by_page[ $page_id ][ $doc_id ] ) ) {
					$asked[ $doc_id ] = $doc_id;
				}
			}
		}

		if ( array() === $posts ) {
			return;
		}

		// Post objects only: the loop reads post_type, never terms or meta.
		_prime_post_caches( array_values( $posts ), false, false );

		// The pick rule returns at edit_post, and at a failed read_post, without
		// reading gate meta; only a document it reaches the audience predicate for
		// needs it.
		$gate_ids = array();
		foreach ( $asked as $id ) {
			$post = get_post( $id );
			if ( ! $post || $document_cpt !== $post->post_type ) {
				continue;
			}
			if ( current_user_can( 'edit_post', $id ) || ! current_user_can( 'read_post', $id ) ) {
				continue;
			}
			$gate_ids[] = $id;
		}
		if ( array() !== $gate_ids ) {
			Visibility::instance()->prime_gate_meta( $gate_ids );
		}
	}

	/**
	 * Sanitize page gating rules
	 *
	 * XD-php-053 — the pick rule ({@see self::user_can_pick_gating_document()})
	 * is applied here, on the one path every write of this option takes
	 * (options.php, the no-JS handler, import), not only in the pickers. What
	 * the stored rule for the same page already names — the gated page itself,
	 * or one of that rule's requirements — is exempt, so a delegated settings
	 * manager re-saving the rules never drops what an administrator set. The
	 * exemption is per rule (RA-PHP-S1-09): a document stored on one page's rule
	 * is not thereby pickable for another page. A write with no current user
	 * (WP-CLI without `--user`) can therefore add no new document.
	 *
	 * The rule itself is Settings_Page_Gating_Field_Trait's, which Settings uses
	 * alongside this trait.
	 *
	 * F-S14-02 — a rule's page_type is read from the gated post, never from the
	 * request, and a rule for a post that is missing, not live or of a type the
	 * picker does not offer is refused. A rule stored before this check that no
	 * longer qualifies is dropped, with the incomplete-rules notice, on the next
	 * save.
	 *
	 * @param mixed $value Input value.
	 * @return array
	 */
	public function sanitize_page_gating_rules( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$sanitized    = array();
		$skipped      = 0;
		$refused      = 0;
		$document_cpt = Content_Keys::document();

		// What each stored rule already names, keyed by its page: re-saving a
		// rule needs no pick for its own page or its own requirements.
		$stored_by_page = array();
		$stored_rules   = get_option( 'dpma_page_gating_rules', array() );
		foreach ( is_array( $stored_rules ) ? $stored_rules : array() as $stored_rule ) {
			if ( ! is_array( $stored_rule ) || ! isset( $stored_rule['page_id'] ) || ! is_scalar( $stored_rule['page_id'] ) ) {
				continue;
			}
			$stored_page                    = absint( $stored_rule['page_id'] );
			$stored_by_page[ $stored_page ] = $stored_by_page[ $stored_page ] ?? array();
			if ( isset( $stored_rule['required_documents'] ) && is_array( $stored_rule['required_documents'] ) ) {
				foreach ( $stored_rule['required_documents'] as $stored_doc ) {
					if ( is_scalar( $stored_doc ) ) {
						$stored_by_page[ $stored_page ][ absint( $stored_doc ) ] = true;
					}
				}
			}
		}

		// A rule can only bind to a post type the picker offers: a page or a
		// document. Any other type has no screen that shows or edits the rule, so
		// such a rule is refused rather than stored.
		$allowed_types = array( 'page', $document_cpt );

		// A rule only means something for a post a visitor can reach.
		$gateable_statuses = array( 'publish', 'private', 'future' );

		$this->prime_gating_rule_inputs( $value, $stored_by_page, $document_cpt );

		foreach ( $value as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			$page_id       = isset( $rule['page_id'] ) && is_scalar( $rule['page_id'] ) ? absint( $rule['page_id'] ) : 0;
			$required_docs = array();

			// The rule's identity comes from the post, never from the request (F-S14-02):
			// enforcement keys on the post's own type and id, so a posted page_type that
			// disagrees, or a post that is gone or not live, would be stored as a rule
			// that matches nothing and leaves the page open. Both are refused here.
			$page = $page_id > 0 ? get_post( $page_id ) : null;
			if ( ! $page || ! in_array( $page->post_status, $gateable_statuses, true ) || ! in_array( $page->post_type, $allowed_types, true ) ) {
				++$skipped;
				continue;
			}
			$page_type = $page->post_type;

			// A document gated as the page is judged by what the post is, under the
			// same pick rule; a page its stored rule already gates is exempt.
			if ( $document_cpt === $page_type && ! isset( $stored_by_page[ $page_id ] ) && ! $this->user_can_pick_gating_document( $page_id ) ) {
				++$refused;
				continue;
			}

			if ( isset( $rule['required_documents'] ) && is_array( $rule['required_documents'] ) ) {
				foreach ( $rule['required_documents'] as $doc_id ) {
					if ( ! is_scalar( $doc_id ) ) {
						continue;
					}
					// A new requirement must resolve to a document. One this rule
					// already stores stays whatever became of the post: dropping it
					// here would open the gate on an ordinary save (F-2), so only
					// the administrator removing it from the rule ends it.
					$doc_id = absint( $doc_id );
					$doc    = $doc_id > 0 ? get_post( $doc_id ) : null;
					if ( ! $doc || $document_cpt !== $doc->post_type ) {
						if ( isset( $stored_by_page[ $page_id ][ $doc_id ] ) ) {
							$required_docs[ $doc_id ] = $doc_id;
						}
						continue;
					}
					if ( ! isset( $stored_by_page[ $page_id ][ $doc_id ] ) && ! $this->user_can_pick_gating_document( $doc_id ) ) {
						++$refused;
						continue;
					}
					$required_docs[ $doc_id ] = $doc_id;
				}
			}

			// Only keep rules with at least one required document (the page was checked above).
			if ( ! empty( $required_docs ) ) {
				$sanitized[] = array(
					'page_id'            => $page_id,
					'page_type'          => $page_type,
					'required_documents' => array_values( $required_docs ),
				);
			} else {
				++$skipped;
			}
		}

		// WordPress's update_option() sanitizes an option's value a SECOND
		// time on the option's very first-ever save: it runs
		// sanitize_option() itself, and when it finds no existing DB row for
		// an "old" value that matches the registered default (exactly the
		// cold-install case), it delegates to add_option(), which sanitizes
		// the already-sanitized value again. That runs this callback — and
		// the add_settings_error() calls below — twice for one form submit.
		// Guard with a static flag so notices are only queued once per
		// request; $sanitized is unaffected (re-sanitizing is idempotent)
		// and is still returned on every call.
		static $notices_added = false;

		if ( $notices_added ) {
			return $sanitized;
		}
		$notices_added = true;

		// Add admin notice if rules were skipped
		if ( $skipped > 0 ) {
			add_settings_error(
				'dpma_page_gating_rules',
				'incomplete_rules',
				sprintf(
					/* translators: %d: number of incomplete gating rules that were skipped */
					_n(
						'%d incomplete gating rule was not saved. Each rule must have a page/post selected and at least one required document.',
						'%d incomplete gating rules were not saved. Each rule must have a page/post selected and at least one required document.',
						$skipped,
						'dantian-policy-management'
					),
					$skipped
				),
				'warning'
			);
		}

		if ( $refused > 0 ) {
			add_settings_error(
				'dpma_page_gating_rules',
				'refused_documents',
				sprintf(
					/* translators: %d: number of documents left out of the gating rules */
					_n(
						'%d document was left out of the gating rules because you do not have access to it.',
						'%d documents were left out of the gating rules because you do not have access to them.',
						$refused,
						'dantian-policy-management'
					),
					$refused
				),
				'warning'
			);
		}

		// Add success notice
		if ( ! empty( $sanitized ) ) {
			add_settings_error(
				'dpma_page_gating_rules',
				'rules_saved',
				sprintf(
					/* translators: %d: number of page gating rules saved */
					_n(
						'%d page gating rule saved successfully.',
						'%d page gating rules saved successfully.',
						count( $sanitized ),
						'dantian-policy-management'
					),
					count( $sanitized )
				),
				'success'
			);
		}

		return $sanitized;
	}

	/**
	 * WS6-B1 — sanitize the risk cadence matrix.
	 *
	 * Values and keys are both constrained: only the four known tiers are
	 * accepted; review_cycle 1-3650; reminder_days a unique desc-sorted list
	 * of 1-365; overdue_every 0-365. A value outside its range, a negative, or a
	 * non-number is left out (the tier default applies), never clamped or mirrored
	 * to another number (F-S13-01).
	 *
	 * F07-03 — a blank field means "use the default": it is left out of the
	 * stored row (and a tier whose fields are all blank is left out), so
	 * Document_Status::get_cadence_matrix() keeps supplying the default and a
	 * later change to a default reaches the site. The editor shows the effective
	 * values as placeholders for exactly this reason. A typed `0` is a value:
	 * `0` in overdue_every turns the repeat off, and `0` in reminder_days stores
	 * an empty list (no pre-due reminders for that tier).
	 *
	 * @param mixed $input Raw option value.
	 * @return array
	 */
	public function sanitize_risk_cadence_matrix( $input ): array {
		$clean = array();
		if ( ! is_array( $input ) ) {
			return $clean;
		}

		// The contract (ranges, the unique descending day list, a blank or invalid
		// field left out so the default applies) lives in Document_Status, which the
		// read side applies to the saved option and to the filtered value as well.
		foreach ( Document_Status::risk_tiers() as $tier ) {
			$out = Document_Status::validate_cadence_row( $input[ $tier ] ?? null );
			if ( array() !== $out ) {
				$clean[ $tier ] = $out;
			}
		}

		return $clean;
	}
} // end trait Settings_Sanitize_Trait
