<?php
/**
 * Settings — Owner/analytics/approver role field renders.
 *
 * Extracted from class-settings.php — S2-4.
 *
 * @package Dpma\Admin
 */

namespace Dpma\Admin;

use Dpma\Approver_Rule;
use Dpma\Content_Keys;
use Dpma\Document_Template;
use Dpma\Plugin;

defined( 'ABSPATH' ) || exit;

trait Settings_Roles_Fields_Trait {

	/**
	 * Render the Document Owner Roles repeater field.
	 *
	 * Each owner-title row carries its own assignee: a select posted as
	 * `<assignments option>[rows][<row index>]`, the same index as the row's
	 * `[slug]` input, so a title added or renamed is assigned in the same save
	 * (sanitize_owner_assignments() resolves the index to the title it became).
	 *
	 * @param array $args Field arguments: `option`, `description`, and optionally
	 *                    `assignments_option` (the owner assignments option).
	 */
	public function render_owner_roles_field( array $args ): void {
		$option        = $args['option'];
		$assign_option = (string) ( $args['assignments_option'] ?? 'dpma_document_owner_assignments' );
		$roles         = get_option( $option, array() );
		$assignments   = get_option( $assign_option, array() );
		$description   = $args['description'] ?? '';

		$roles       = is_array( $roles ) ? $roles : array();
		$assignments = is_array( $assignments ) ? $assignments : array();

		$saved_ids = array();
		foreach ( $roles as $slug => $label ) {
			$saved = isset( $assignments[ $slug ] ) ? absint( $assignments[ $slug ] ) : 0;
			if ( $saved > 0 ) {
				$saved_ids[ $saved ] = $saved;
			}
		}

		// PV-F-S16-01 / D-02 — the picker lists the site's users, which is what
		// `list_users` governs, and owner assignments are administrator-only. A
		// user who may not do both sees each row's assignee as text and posts no
		// assignee. A viewer who may change the assignments still posts each saved
		// row's title key, so a renamed title keeps its assignee and a removed one
		// drops its pair (sanitize_owner_assignments() carries stored pairs only).
		$owner = array(
			'option' => $assign_option,
			'user'   => 0,
			'picker' => null,
			'names'  => array(),
			'carry'  => false,
		);
		if ( current_user_can( 'list_users' ) && $this->current_user_can_change_option( $assign_option ) ) {
			// One lookup for every row, the template included (PF-F17-2).
			$owner['picker'] = $this->get_owner_picker_users( $this->get_owner_assignment_allowed_roles(), array_values( $saved_ids ) );
		} else {
			$owner['names'] = $this->get_owner_assignee_names( array_values( $saved_ids ) );
			$owner['carry'] = $this->current_user_can_change_option( $assign_option );
		}

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';

		// Outside the rows container: removing every row must still post the key.
		$this->print_presence_sentinel( $option );
		if ( null !== $owner['picker'] || $owner['carry'] ) {
			// C-03: with every row removed no select posts, and an absent key would
			// keep the assignments of titles that no longer exist.
			$this->print_presence_sentinel( $assign_option );
		}

		printf(
			'<div class="dpma-owner-roles-repeater" id="%1$s" data-repeater data-option-name="%1$s" data-remove-label="%2$s" data-remove-label-pattern="%3$s">',
			esc_attr( $option ),
			esc_attr__( 'Remove owner title', 'dantian-policy-management' ),
			// OOS-3: JS keeps each row's remove-button aria-label in sync with
			// that row's own label (or slug, if the label is empty) as the admin
			// types, using this pattern. The PHP-rendered generic "Remove owner title"
			// above stays as the fallback for a row with nothing typed yet, and
			// for the brief pre-JS-init moment.
			/* translators: %s: the row's owner title name, or its key if no name has been entered yet. */
			esc_attr__( 'Remove owner title: %s', 'dantian-policy-management' )
		);

		// The row index a no-JS admin's extra row posts under: past every rendered
		// row (the empty-state branch below renders row 0).
		$next_index = empty( $roles ) ? 1 : count( $roles );

		echo '<div class="dpma-owner-roles-repeater__rows">';
		if ( ! empty( $roles ) ) {
			$index = 0;
			foreach ( $roles as $slug => $label ) {
				$owner['user'] = isset( $assignments[ $slug ] ) ? absint( $assignments[ $slug ] ) : 0;
				$this->render_owner_roles_row( $option, (string) $index, (string) $slug, (string) $label, $owner );
				++$index;
			}
		} else {
			// No owner titles saved yet — render one empty row so a no-JS admin can
			// still add an owner title without relying on the "Add owner title" button.
			$this->render_owner_roles_row( $option, '0', '', '', $owner );
		}
		$owner['user'] = 0;
		echo '</div>'; // .dpma-owner-roles-repeater__rows

		// A <noscript> is never parsed into the DOM when JS runs, so this row (and its
		// index) exist only for an admin without JS, who would otherwise be unable to
		// add a title beyond the saved ones. A blank row is dropped by the sanitiser.
		echo '<noscript>';
		$this->render_owner_roles_row( $option, (string) $next_index, '', '', $owner );
		echo '</noscript>';

		echo '<template class="dpma-owner-roles-repeater__template">';
		$this->render_owner_roles_row( $option, '__INDEX__', '', '', $owner );
		echo '</template>';

		// no-js-path: without JS the <noscript> blank row above posts one more owner title; the sanitiser keeps it once both fields are filled.
		printf(
			'<button type="button" class="button dpma-owner-roles-repeater__add">%s</button>',
			esc_html__( '+ Add owner title', 'dantian-policy-management' )
		);

		echo '</div>'; // .dpma-owner-roles-repeater

		if ( ! empty( $owner['picker']['truncated'] ) ) {
			printf(
				'<p class="description dpma-owner-picker-truncated">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: maximum number of users listed in each owner picker. */
						__( 'Only the first %s eligible users (alphabetically) are listed. Users who are already assigned stay listed, but anyone further down the list cannot be newly assigned here.', 'dantian-policy-management' ),
						number_format_i18n( self::OWNER_PICKER_LIMIT )
					)
				)
			);
		}
		echo '</div>'; // .dpma-field-input

		if ( $description ) {
			printf( '<div class="dpma-field-description">%s</div>', esc_html( $description ) );
		}

		// FREE-M9: the same titles pick who may sign off a document review, which
		// is configured on Approval & Review — point there from where they are made.
		echo '<div class="dpma-field-hint">' . wp_kses(
			sprintf(
				/* translators: %s: link to the Approval & Review settings tab */
				__( 'Owner titles are also used to choose who may sign off a document review — see %s.', 'dantian-policy-management' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=workflows' ) ) . '">' . esc_html__( 'Settings → Approval & Review', 'dantian-policy-management' ) . '</a>'
			),
			array( 'a' => array( 'href' => array() ) )
		) . '</div>';

		// Show example
		echo '<div class="dpma-field-hint">';
		echo '<strong>' . esc_html__( 'Example:', 'dantian-policy-management' ) . '</strong> ';
		// F4-15 — one string, one call. The two bare words used to be separate
		// translatable fragments joined by hardcoded punctuation, which handed
		// translators "slug" and "display name" with no context and no way to
		// reorder them.
		printf(
			/* translators: 1: example owner title key, 2: example owner title name */
			esc_html__( 'title key = %1$s, title name = %2$s', 'dantian-policy-management' ),
			esc_html( 'director-qa' ),
			/* translators: example job title shown as a sample owner title name */
			esc_html__( 'Director – Quality Assurance & Compliance', 'dantian-policy-management' )
		);
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Render a single Document Owner Roles repeater row.
	 *
	 * Used both for existing saved rows (numeric $index) and for the inert
	 * `<template>` row cloned by JS on "Add owner title" ($index === '__INDEX__').
	 * The template's markup is escaped identically to a real row — it just
	 * carries placeholder attribute values that JS replaces with a fresh
	 * index before the row is appended to the DOM. The assignee select is
	 * named with the same index, so it is renumbered with the rest of the row.
	 *
	 * @param string $option Option name (input name-prefix).
	 * @param string $index  Numeric row index as a string, or the literal
	 *                       placeholder '__INDEX__' for the template row.
	 * @param string $slug   Owner title key value.
	 * @param string $label  Owner title name value.
	 * @param array  $owner  The row's assignee: `option` (assignments option),
	 *                       `user` (saved user ID, 0 for none), `picker` (the
	 *                       get_owner_picker_users() result, or null when the
	 *                       viewer may not pick), `names` (user ID => display
	 *                       name of the saved assignees, for that case) and
	 *                       `carry` (whether that viewer may still change the
	 *                       assignments, so each saved row posts its title key).
	 */
	private function render_owner_roles_row( string $option, string $index, string $slug, string $label, array $owner ): void {
		$row_id     = $option . '-row-' . $index;
		$slug_id    = $row_id . '-slug';
		$label_id   = $row_id . '-label';
		$slug_name  = sprintf( '%s[%s][slug]', $option, $index );
		$label_name = sprintf( '%s[%s][label]', $option, $index );

		echo '<div class="dpma-owner-roles-repeater__row">';

		printf(
			'<label class="screen-reader-text" for="%s">%s</label>',
			esc_attr( $slug_id ),
			esc_html__( 'Title key', 'dantian-policy-management' )
		);
		printf(
			'<input type="text" id="%1$s" name="%2$s" value="%3$s" class="regular-text dpma-owner-roles-repeater__slug" placeholder="%4$s">',
			esc_attr( $slug_id ),
			esc_attr( $slug_name ),
			esc_attr( $slug ),
			esc_attr__( 'title-key', 'dantian-policy-management' )
		);

		printf(
			'<label class="screen-reader-text" for="%s">%s</label>',
			esc_attr( $label_id ),
			esc_html__( 'Title name', 'dantian-policy-management' )
		);
		printf(
			'<input type="text" id="%1$s" name="%2$s" value="%3$s" class="regular-text dpma-owner-roles-repeater__label" placeholder="%4$s">',
			esc_attr( $label_id ),
			esc_attr( $label_name ),
			esc_attr( $label ),
			esc_attr__( 'Title name', 'dantian-policy-management' )
		);

		$this->render_owner_roles_row_assignee( $row_id . '-owner', $index, $owner );

		// A viewer who may not pick posts the key this saved row is stored under,
		// never a user ID; a new row (no key yet) posts nothing.
		if ( null === $owner['picker'] && ! empty( $owner['carry'] ) && '' !== $slug ) {
			printf(
				'<input type="hidden" name="%1$s" value="%2$s">',
				esc_attr( sprintf( '%s[was][%s]', (string) $owner['option'], $index ) ),
				esc_attr( $slug )
			);
		}

		// no-js-exempt: removing a row is a convenience; without JS clear both fields and save, since the sanitiser drops a blank row.
		printf(
			'<button type="button" class="button-link dpma-owner-roles-repeater__remove" aria-label="%s">&times;</button>',
			esc_attr__( 'Remove owner title', 'dantian-policy-management' )
		);

		echo '</div>'; // .dpma-owner-roles-repeater__row
	}

	/**
	 * Print an owner-title row's assignee: a select for a viewer who may pick,
	 * otherwise the saved assignee as text with nothing posted.
	 *
	 * @param string $select_id The select's id.
	 * @param string $index     The row index, or '__INDEX__' for the template row.
	 * @param array  $owner     See render_owner_roles_row().
	 * @return void
	 */
	private function render_owner_roles_row_assignee( string $select_id, string $index, array $owner ): void {
		$user_id = (int) $owner['user'];

		if ( null === $owner['picker'] ) {
			printf(
				'<span class="dpma-owner-roles-repeater__owner">%s</span>',
				esc_html(
					sprintf(
						/* translators: %s: display name of the user assigned to the owner title, or "— Unassigned —". */
						__( 'Assigned user: %s', 'dantian-policy-management' ),
						$owner['names'][ $user_id ] ?? __( '— Unassigned —', 'dantian-policy-management' )
					)
				)
			);
			return;
		}

		printf(
			'<label class="screen-reader-text" for="%s">%s</label>',
			esc_attr( $select_id ),
			esc_html__( 'Assigned user', 'dantian-policy-management' )
		);
		printf(
			'<select name="%1$s" id="%2$s" class="regular-text dpma-owner-roles-repeater__owner">',
			esc_attr( sprintf( '%s[rows][%s]', (string) $owner['option'], $index ) ),
			esc_attr( $select_id )
		);
		printf(
			"<option value='0'%1\$s>%2\$s</option>",
			selected( $user_id, 0, false ),
			esc_html__( '— Unassigned —', 'dantian-policy-management' )
		);
		foreach ( $owner['picker']['users'] as $id => $user ) {
			$name = (string) $user->display_name;
			if ( isset( $owner['picker']['ineligible'][ $id ] ) ) {
				$name = sprintf(
					/* translators: %s: user display name. */
					__( '%s (no longer eligible)', 'dantian-policy-management' ),
					$name
				);
			}
			printf(
				"<option value='%1\$s'%2\$s>%3\$s</option>",
				esc_attr( (string) $id ),
				selected( $user_id, $id, false ),
				esc_html( $name )
			);
		}
		echo '</select>';
	}

	/**
	 * Render a generic checklist of slug => label choices for an array option
	 * (R101-24 sign-off owner roles, R101-28 default audience roles).
	 *
	 * @param array $args { option, choices (slug => label), legend, description, empty }.
	 */
	public function render_role_checklist_field( array $args ): void {
		$option   = (string) $args['option'];
		$choices  = is_array( $args['choices'] ?? null ) ? $args['choices'] : array();
		$selected = (array) get_option( $option, array() );

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';

		if ( empty( $choices ) && ! empty( $args['empty'] ) ) {
			// FREE-M9: the empty state may carry a link to where the choices are made.
			printf( '<p class="description">%s</p>', wp_kses( (string) $args['empty'], array( 'a' => array( 'href' => array() ) ) ) );
		}

		echo '<fieldset class="dpma-role-checklist">';
		printf( '<legend class="screen-reader-text">%s</legend>', esc_html( (string) ( $args['legend'] ?? '' ) ) );

		// Hidden field: an all-unchecked list still posts the option, so it saves
		// as an empty array instead of being treated as "not on this form".
		printf( '<input type="hidden" name="%s" value="">', esc_attr( $option ) );

		foreach ( $choices as $slug => $label ) {
			printf(
				'<label><input type="checkbox" name="%1$s[]" value="%2$s"%3$s> %4$s</label>',
				esc_attr( $option ),
				esc_attr( (string) $slug ),
				checked( in_array( (string) $slug, array_map( 'strval', $selected ), true ), true, false ),
				esc_html( (string) $label )
			);
		}

		echo '</fieldset>';
		echo '</div>';

		if ( ! empty( $args['description'] ) ) {
			printf( '<div class="dpma-field-description">%s</div>', wp_kses( (string) $args['description'], array( 'a' => array( 'href' => array() ) ) ) );
		}
		echo '</div>';
	}
	/**
	 * Render analytics excluded roles field (checkbox list).
	 *
	 * A checkbox list (vs. a `<select multiple>`) removes the need for a
	 * "Ctrl+click" instruction, which also fails on macOS (Cmd+click).
	 *
	 * @param array $args Field arguments.
	 */
	public function render_analytics_excluded_roles_field( array $args ): void {
		$option         = $args['option'];
		$selected_roles = (array) get_option( $option, array() );
		$description    = $args['description'] ?? '';
		$all_roles      = wp_roles()->roles;

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		echo '<fieldset class="dpma-role-checklist">';
		printf(
			'<legend class="screen-reader-text">%s</legend>',
			esc_html__( 'Select which user roles to exclude from analytics reports', 'dantian-policy-management' )
		);

		// Hidden field ensures an empty array is submitted when nothing is checked.
		printf( '<input type="hidden" name="%s" value="">', esc_attr( $option ) );

		foreach ( $all_roles as $role_slug => $role_data ) {
			$is_checked = in_array( $role_slug, $selected_roles, true );
			printf(
				'<label><input type="checkbox" name="%1$s[]" value="%2$s"%3$s> %4$s</label>',
				esc_attr( $option ),
				esc_attr( $role_slug ),
				checked( $is_checked, true, false ),
				esc_html( translate_user_role( $role_data['name'] ) )
			);
		}

		echo '</fieldset>';
		echo '</div>';

		if ( $description ) {
			printf( '<div class="dpma-field-description">%s</div>', esc_html( $description ) );
		}

		echo '<div class="dpma-field-hint">' . esc_html__( 'Leave all unchecked to include every role in analytics reports.', 'dantian-policy-management' ) . '</div>';
		echo '</div>';
	}

	/**
	 * Render owner assignment roles field (checkbox list)
	 *
	 * An empty list means any role (Approver_Rule::owner_assignment_roles()), which
	 * reaches who can approve, so the description always says what that leads to and
	 * a warning shows while no role is ticked. The server prints the warning for an
	 * empty saved list, so it needs no script. owner-roles-warning.js follows the
	 * boxes from there, filling the same live region from the template, and the group
	 * is described by the region so a screen reader hears it on arriving at the boxes.
	 *
	 * @param array $args Field arguments.
	 */
	public function render_owner_assignment_roles_field( array $args ): void {
		$option         = $args['option'];
		$selected_roles = get_option( $option, array( 'administrator', 'editor' ) );
		$description    = $args['description'] ?? '';
		$all_roles      = wp_roles()->roles;

		Plugin::enqueue_module( 'dpma-owner-roles-warning', Plugin::asset_url( 'assets/js/admin/owner-roles-warning.js' ), array(), DPMA_VERSION );

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		echo '<fieldset class="dpma-role-checklist" aria-describedby="dpma-owner-roles-warning dpma-owner-roles-outcome">';
		printf(
			'<legend class="screen-reader-text">%s</legend>',
			esc_html__( 'Select which user roles can be assigned as document owners', 'dantian-policy-management' )
		);

		// An all-unticked list must still post the key (C-03).
		$this->print_presence_sentinel( $option );

		foreach ( $all_roles as $role_slug => $role_data ) {
			$is_checked = in_array( $role_slug, (array) $selected_roles, true );
			printf(
				'<label><input type="checkbox" name="%1$s[]" value="%2$s"%3$s> %4$s</label>',
				esc_attr( $option ),
				esc_attr( $role_slug ),
				checked( $is_checked, true, false ),
				esc_html( translate_user_role( $role_data['name'] ) )
			);
		}

		echo '</fieldset>';

		// no-js-exempt: the warning is printed server-side for an empty saved list; JS only adds the live update as the last box is unticked.
		echo '<div id="dpma-owner-roles-warning" role="status" data-dpma-any-role-warning>';
		if ( array() === Approver_Rule::owner_assignment_roles() ) {
			$this->print_owner_roles_any_role_warning();
		}
		echo '</div>';

		echo '<template data-dpma-any-role-warning-text>';
		$this->print_owner_roles_any_role_warning();
		echo '</template>';
		echo '</div>';

		printf(
			'<div class="dpma-field-description" id="dpma-owner-roles-outcome">%s %s</div>',
			esc_html( $description ),
			esc_html__( 'If no role is ticked, any role can be assigned, so an assigned person of any role, Subscriber included, can approve once they can read the document.', 'dantian-policy-management' )
		);
		echo '</div>';
	}

	/**
	 * Print the warning shown while no owner role is ticked.
	 *
	 * Core's notice classes carry the colour, and the word "Warning" says the same
	 * without it.
	 */
	private function print_owner_roles_any_role_warning(): void {
		printf(
			'<div class="notice notice-warning inline"><p><strong>%s</strong> %s</p></div>',
			esc_html__( 'Warning:', 'dantian-policy-management' ),
			esc_html__( 'No role is ticked, so any role can be assigned as an owner. An assigned person of any role, Subscriber included, can approve once they can read the document. Tick at least one role to limit who can be assigned.', 'dantian-policy-management' )
		);
	}

	/**
	 * Most eligible users an owner-assignment picker lists besides the saved
	 * assignees. The pickers are an assignment control, not a user directory:
	 * past this many, the list says so rather than growing without bound.
	 */
	private const OWNER_PICKER_LIMIT = 200;

	/**
	 * Users for the owner-assignment pickers: one capped query for the first page
	 * of eligible users alphabetically, plus primary-key `include` lookups so that
	 * every saved assignee who still exists on the site is listed (and selected).
	 *
	 * A saved assignee missing from the page is either eligible but past the cap
	 * (looked up with the role gate, only when the page was cut off) or no longer
	 * eligible because their role left `dpma_owner_assignment_roles` (looked up
	 * without it, and flagged so the option says so). Dropping the latter would
	 * preselect "Unassigned" and the next save would silently erase the
	 * assignment (F-S10-01). A deleted user is not found by either lookup and
	 * disappears, which forget_deleted_user() already reconciles.
	 *
	 * @param string[] $allowed_roles Roles whose users may own documents; empty means any role.
	 * @param int[]    $saved_ids     User IDs currently saved as assignees.
	 * @return array{users: array<int, object>, ineligible: array<int, true>, truncated: bool} Users sorted by display name; `ineligible` keys the saved assignees outside the allowed roles.
	 */
	private function get_owner_picker_users( array $allowed_roles, array $saved_ids ): array {
		// `count_total` off: WP_User_Query otherwise prefixes SQL_CALC_FOUND_ROWS, and
		// the total is never read (the +1 row below marks truncation).
		$base = array(
			'fields'      => array( 'ID', 'display_name' ),
			'role__in'    => $allowed_roles,
			'orderby'     => 'display_name',
			'order'       => 'ASC',
			'count_total' => false,
		);

		// One row past the cap tells "exactly at the cap" from "cut off".
		$page      = (array) get_users( $base + array( 'number' => self::OWNER_PICKER_LIMIT + 1 ) );
		$truncated = count( $page ) > self::OWNER_PICKER_LIMIT;
		$page      = array_slice( $page, 0, self::OWNER_PICKER_LIMIT );

		$users = array();
		foreach ( $page as $user ) {
			$users[ (int) $user->ID ] = $user;
		}

		// Bounded by the number of owner titles; `include` is a primary-key lookup.
		$missing = array_values( array_diff( $saved_ids, array_keys( $users ) ) );
		if ( $truncated && $missing ) {
			foreach ( (array) get_users( $base + array( 'include' => $missing ) ) as $user ) {
				$users[ (int) $user->ID ] = $user;
			}
			$missing = array_values( array_diff( $missing, array_keys( $users ) ) );
		}

		// With no role restriction every user on the site is eligible, so a saved
		// ID still missing here no longer exists on it.
		$ineligible = array();
		if ( $missing && $allowed_roles ) {
			$former = (array) get_users(
				array(
					'fields'      => array( 'ID', 'display_name' ),
					'include'     => $missing,
					'count_total' => false,
				)
			);
			foreach ( $former as $user ) {
				$users[ (int) $user->ID ]      = $user;
				$ineligible[ (int) $user->ID ] = true;
			}
		}

		uasort(
			$users,
			static fn( $a, $b ): int => strcasecmp( (string) $a->display_name, (string) $b->display_name ) ?: ( (int) $a->ID <=> (int) $b->ID )
		);

		return array(
			'users'      => $users,
			'ineligible' => $ineligible,
			'truncated'  => $truncated,
		);
	}

	/**
	 * Display names of the saved owner assignees, for a viewer who may not use
	 * the picker.
	 *
	 * Names only the users already assigned (one lookup bounded by the number of
	 * owner titles); the user directory is not queried.
	 *
	 * @param int[] $saved_ids User IDs saved as assignees.
	 * @return array<int,string> User ID => display name; a deleted user is absent.
	 */
	private function get_owner_assignee_names( array $saved_ids ): array {
		if ( array() === $saved_ids ) {
			return array();
		}

		$names = array();
		$found = (array) get_users(
			array(
				'fields'      => array( 'ID', 'display_name' ),
				'include'     => $saved_ids,
				'count_total' => false,
			)
		);
		foreach ( $found as $user ) {
			$names[ (int) $user->ID ] = (string) $user->display_name;
		}

		return $names;
	}

	/**
	 * Render an approval role list (checkbox list): "Who can approve" and "Roles
	 * whose changes skip approval".
	 *
	 * @param array $args Field arguments: `option`, `legend`, and optionally `default`
	 *                    (the list while nothing is stored), `note` and `description`.
	 */
	public function render_approver_roles_field( array $args ): void {
		$option         = $args['option'];
		$selected_roles = get_option( $option, $args['default'] ?? array() );
		$description    = $args['description'] ?? '';
		$all_roles      = wp_roles()->roles;

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		echo '<fieldset class="dpma-role-checklist">';
		printf(
			'<legend class="screen-reader-text">%s</legend>',
			esc_html( $args['legend'] )
		);

		// An all-unticked list must still post the key (C-03).
		$this->print_presence_sentinel( $option );

		foreach ( $all_roles as $role_slug => $role_data ) {
			$is_checked = in_array( $role_slug, (array) $selected_roles, true );
			printf(
				'<label><input type="checkbox" name="%1$s[]" value="%2$s"%3$s> %4$s</label>',
				esc_attr( $option ),
				esc_attr( $role_slug ),
				checked( $is_checked, true, false ),
				esc_html( translate_user_role( $role_data['name'] ) )
			);
		}

		echo '</fieldset>';
		echo '</div>';

		if ( ! empty( $args['note'] ) ) {
			printf( '<p class="description">%s</p>', esc_html( $args['note'] ) );
		}

		if ( $description ) {
			printf( '<div class="dpma-field-description">%s</div>', esc_html( $description ) );
		}
		echo '</div>';
	}

	/**
	 * Render suggestion roles field (multi-select per document type)
	 *
	 * One row per document type, then the "Other (no type)" row
	 * (Content_Keys::UNTYPED_DOCUMENT_TYPE) for documents with no type (C3). The
	 * Form type gets no row: Edit_Suggestions::may_suggest_on() refuses Forms, so
	 * roles ticked there would do nothing.
	 *
	 * @param array $args Field arguments.
	 */
	public function render_doctype_suggestion_roles_field( array $args ): void {
		$option            = $args['option'];
		$selected_roles    = get_option( $option, array() );
		$description       = $args['description'] ?? '';
		$document_type_tax = Content_Keys::document_type();
		$all_roles         = wp_roles()->roles;

		// Get all document type terms
		$terms = get_terms(
			array(
				'taxonomy'   => $document_type_tax,
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $terms ) ) {
			$terms = array();
		}

		// Matrix rows as key => legend. FREE-M3 (C3): the untyped row renders even
		// when no type exists, because then every document is untyped. V5a OOS-1:
		// the Form type is skipped, keyed on its slug like Document_Template's own
		// Form test, never on the translatable name.
		$rows = array();
		foreach ( $terms as $term ) {
			if ( Document_Template::FORM_TYPE_SLUG === (string) $term->slug ) {
				continue;
			}
			$rows[ (string) $term->slug ] = (string) $term->name;
		}
		$rows[ Content_Keys::UNTYPED_DOCUMENT_TYPE ] = Content_Keys::untyped_label();

		echo '<div class="dpma-field-wrap">';

		if ( $description ) {
			printf( '<div class="dpma-field-description dpma-u-mb-16">%s</div>', esc_html( $description ) );
		}

		// Present-marker: a multi-select with nothing selected submits no key at
		// all, which the retain-unrendered guard would read as "not rendered".
		// This hidden input guarantees the option is always present when the
		// section renders, so the user can clear every role. Stripped by
		// sanitize_doctype_suggestion_roles() (non-array value).
		printf( '<input type="hidden" name="%s[__present]" value="1">', esc_attr( $option ) );

		// R-18: the per-type role matrix is ~20 checkboxes; keep it behind a
		// closed disclosure. Closed <details> inputs still submit with the form.
		echo '<details class="dpma-doctype-suggestion-roles-disclosure">';
		echo '<summary>' . esc_html__( 'Choose roles for each document type', 'dantian-policy-management' ) . '</summary>';
		echo '<div class="dpma-doctype-suggestion-roles">';

		// Tracks whether the EFFECTIVE selection (only keys matching a currently
		// rendered row) has any role ticked, so the safety-net notice below
		// reflects reality even when the stored option also carries orphaned
		// keys (a document-type slug was renamed/deleted upstream).
		$has_any_suggestion_role = false;

		foreach ( $rows as $row_key => $row_label ) {
			$term_roles = isset( $selected_roles[ $row_key ] ) ? (array) $selected_roles[ $row_key ] : array();

			if ( ! empty( $term_roles ) ) {
				$has_any_suggestion_role = true;
			}

			// OOS-SUGGEST-CTRLCLICK: a checkbox list instead of a `<select multiple>`.
			// A multi-select needs an undiscoverable Ctrl/Cmd+click and is unusable
			// on touch; checkboxes submit the same `option[slug][]` array shape, so
			// the sanitizer + the `[__present]` clear-all marker are unchanged.
			echo '<fieldset class="dpma-doctype-role-group">';
			printf( '<legend class="dpma-doctype-role-group__title">%s</legend>', esc_html( $row_label ) );

			foreach ( $all_roles as $role_slug => $role_data ) {
				// Skip administrator - they always have access
				if ( 'administrator' === $role_slug ) {
					continue;
				}

				$checked = in_array( $role_slug, $term_roles, true );
				printf(
					'<label class="dpma-doctype-role-option"><input type="checkbox" name="%1$s[%2$s][]" value="%3$s"%4$s> %5$s</label>',
					esc_attr( $option ),
					esc_attr( $row_key ),
					esc_attr( $role_slug ),
					checked( $checked, true, false ),
					esc_html( translate_user_role( $role_data['name'] ) )
				);
			}

			echo '</fieldset>';
		}

		echo '</div>';
		echo '</details>';

		// Display-only notice: Edit Suggestions is enabled but no role has been
		// ticked for any CURRENTLY RENDERED row, so the feature is
		// silently inert for every non-administrator. $has_any_suggestion_role
		// is computed above from $rows (the effective selection), not from the
		// raw stored option — a stored option whose keys are all orphaned
		// (renamed/deleted doc-type slug) must still trigger this notice.
		// Mirrors the approver-roles empty-selection notice above —
		// administrators-always-can-suggest is unaffected.
		if ( ! $has_any_suggestion_role && \Dpma\Feature_Flags::is_suggestions_enabled() ) {
			printf(
				'<p class="description dpma-description-warning">%s</p>',
				esc_html__( 'Only administrators can currently suggest edits — tick at least one role above to let other users suggest.', 'dantian-policy-management' )
			);
		}

		echo '<div class="dpma-field-hint">' . esc_html__( 'Tick the roles allowed to suggest edits for each document type. Administrators can always suggest. Forms are filled in, not edited, so they never take suggestions.', 'dantian-policy-management' ) . '</div>';
		echo '</div>';
	}
} // end trait Settings_Roles_Fields_Trait
