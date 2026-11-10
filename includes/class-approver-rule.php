<?php
/**
 * Approver Rule — who may approve, for a person and for a person on a document.
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class Approver_Rule
 *
 * The one approver rule (D0078, D0079). is_eligible() answers for a person.
 * may_decide() answers for a person on a document, and is what
 * Meta_Fields::CAP_DECIDE_PENDING maps to, so anything may narrow it on
 * `map_meta_cap`. author_may_sign() is the single self-approval test.
 * CAP_READ_NAMED answers who reads one document because of being named on it, and
 * Visibility::user_can_read_document() is what asks.
 *
 * Eligibility is deliberately not `dpma_approver_roles`: that list decides whose
 * saves skip approval, and it must not move when eligibility does.
 *
 * Static, because the Meta_Fields traits have hosts without the Meta_Fields class.
 */
final class Approver_Rule {

	/**
	 * Option: the roles a site allows to approve. Absent means DEFAULT_ELIGIBLE, and
	 * nothing writes it on upgrade.
	 */
	public const OPTION_ELIGIBLE_ROLES = 'dpma_approver_eligible_roles';

	/**
	 * Roles eligible until a site says otherwise. A default and not a rule: a site
	 * can remove Editor.
	 */
	public const DEFAULT_ELIGIBLE = array( 'administrator', 'editor' );

	/**
	 * Meta capability: read one document because of being named on it. Asked with
	 * the document ID and mapped by map_read_named_cap(), so `map_meta_cap` can name
	 * more people. It grants reading alone, never `edit_post`.
	 */
	public const CAP_READ_NAMED = 'dpma_read_named_document';

	/**
	 * Per-request answers of another_eligible_exists().
	 *
	 * @var array<string, bool>
	 */
	private static array $others_memo = array();

	/**
	 * Every role that may approve.
	 *
	 * The site's list, plus `dpma_approver_roles` so no role a site already listed
	 * loses eligibility, plus every role holding `manage_options`. The default is
	 * passed here because a `register_setting()` default does not apply in cron or
	 * on the front end, where the setting is not registered.
	 *
	 * @return string[] Role slugs.
	 */
	public static function eligible_roles(): array {
		$roles = array_merge(
			(array) get_option( self::OPTION_ELIGIBLE_ROLES, self::DEFAULT_ELIGIBLE ),
			(array) get_option( 'dpma_approver_roles', array() ),
			self::manage_options_roles()
		);

		return array_values( array_unique( array_filter( $roles, 'is_string' ) ) );
	}

	/**
	 * Whether a person may approve at all: THE person rule.
	 *
	 * An administrator, a holder of an eligible role, or the holder of an owner title
	 * who has a role allowed to hold one. Owner titles cannot fold into the role
	 * list: a site may widen the owner roles without meaning anyone else in them to
	 * approve. An empty owner role list means any role, as it does at the picker, so
	 * then a Subscriber given an owner title is eligible: the settings field says so.
	 *
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function is_eligible( int $user_id ): bool {
		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			return false;
		}

		if ( user_can( $user, 'manage_options' ) || self::holds_any_role( $user, self::eligible_roles() ) ) {
			return true;
		}

		$assignments = get_option( 'dpma_document_owner_assignments', array() );

		if ( ! is_array( $assignments ) || ! in_array( $user_id, array_map( 'absint', $assignments ), true ) ) {
			return false;
		}

		$owner_roles = self::owner_assignment_roles();

		return array() === $owner_roles || self::holds_any_role( $user, $owner_roles );
	}

	/**
	 * The WordPress roles whose users may be assigned as document owners.
	 *
	 * The one reading of `dpma_owner_assignment_roles`, shared by the picker, the
	 * owner-assignments sanitiser and is_eligible(), so what is offered, what is
	 * accepted and who may sign cannot drift. An empty list means no restriction.
	 *
	 * @return string[] Role slugs; empty for any role.
	 */
	public static function owner_assignment_roles(): array {
		$roles = get_option( 'dpma_owner_assignment_roles', array( 'administrator', 'editor' ) );

		return is_array( $roles ) ? array_values( array_filter( $roles, 'is_string' ) ) : array();
	}

	/**
	 * Whether an eligible person stands in a document's approval: an administrator,
	 * a holder of an eligible role, or its owner. An owner title on another document
	 * makes someone eligible, but gives them no standing on this one.
	 *
	 * This is who the "Approved By" control offers and accepts.
	 *
	 * @param int $post_id Document ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function has_standing( int $post_id, int $user_id ): bool {
		if ( ! self::is_eligible( $user_id ) ) {
			return false;
		}

		$user = get_userdata( $user_id );

		return user_can( $user, 'manage_options' )
			|| self::holds_any_role( $user, self::eligible_roles() )
			|| self::document_owner( $post_id ) === $user_id;
	}

	/**
	 * Whether a person may decide a document's pending change: THE document rule.
	 *
	 * Standing, and being able to read the document: an approver cannot sign what
	 * they cannot read. It asks for no edit right, because approvers do not edit
	 * (D0078). That retires the F1-04 guard, and eligibility replaces it: a
	 * Subscriber named as owner fails is_eligible() until their role is listed.
	 *
	 * @param int $post_id Document ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function may_decide( int $post_id, int $user_id ): bool {
		return self::has_standing( $post_id, $user_id )
			&& Visibility::instance()->user_can_read_document( $post_id, $user_id );
	}

	/**
	 * Filter: map_meta_cap — CAP_READ_NAMED to whether a person is named on a document.
	 *
	 * @param array  $caps    Required primitive capabilities.
	 * @param string $cap     Capability being checked.
	 * @param int    $user_id User ID.
	 * @param array  $args    Capability arguments; [0] is the document ID.
	 * @return array
	 */
	public static function map_read_named_cap( $caps, $cap, $user_id, $args ) {
		if ( self::CAP_READ_NAMED !== $cap ) {
			return $caps;
		}

		$post_id = (int) ( $args[0] ?? 0 );

		return $post_id > 0 && self::is_named( $post_id, (int) $user_id ) ? array( 'exist' ) : array( 'do_not_allow' );
	}

	/**
	 * Whether a person is named on a document.
	 *
	 * Its owner for as long as they are, and while a change waits with no owner to
	 * take it, the holders of an eligible role: they are who may sign it. Eligible
	 * role holders on a document with a signing owner are not on it, so reach it
	 * through the view rule or not at all. Everything needs eligibility, so a
	 * Subscriber owner reads nothing this way until their role may hold the title.
	 *
	 * @param int $post_id Document ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	private static function is_named( int $post_id, int $user_id ): bool {
		if ( ! self::is_eligible( $user_id ) ) {
			return false;
		}

		if ( self::document_owner( $post_id ) === $user_id ) {
			return true;
		}

		return self::holds_any_role( get_userdata( $user_id ), self::eligible_roles() ) && self::awaits_role_holders( $post_id );
	}

	/**
	 * Whether a pending change waits on the holders of an eligible role: there is no
	 * eligible owner, or the owner is its author.
	 *
	 * This is link_signer() without its question about anyone else, and it cannot ask
	 * it: another_eligible_exists() tests who can read, which asks is_named(), which
	 * would ask this again. An author-owner has to count here for that to resolve the way
	 * D0079 means: if a role holder exists they are named, so they can sign, so the
	 * owner cannot. If none exists, nobody is named by this and the owner signs.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	private static function awaits_role_holders( int $post_id ): bool {
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		if ( ! is_array( $pending ) || array() === $pending ) {
			return false;
		}

		$owner = self::document_owner( $post_id );

		return 0 === $owner || ! self::is_eligible( $owner ) || (int) ( $pending['author'] ?? 0 ) === $owner;
	}

	/**
	 * Whether a person may approve $post_id's pending change, as far as authorship
	 * goes: the one self-approval test (D0079).
	 *
	 * Someone else signs whenever someone else can. An author who is the only person
	 * able to sign may, so a change never stalls. It narrows Approve and not Reject,
	 * because discarding your own change approves nothing, and it stays out of
	 * CAP_APPROVE_PENDING, because a save's promotion of a held change is always its
	 * author's.
	 *
	 * @param int $post_id Document ID.
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public static function author_may_sign( int $post_id, int $user_id ): bool {
		$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		$author  = is_array( $pending ) ? (int) ( $pending['author'] ?? 0 ) : 0;

		return 0 === $author || $user_id !== $author
			|| ! self::another_eligible_exists( $post_id, $user_id );
	}

	/**
	 * Whether anyone but $exclude could actually sign $post_id.
	 *
	 * Counts only people who pass the document rule. Anyone else would leave the
	 * author refused for the sake of a signature nobody can give, which is the stall
	 * D0079 rules out, so an owner title on another document does not count.
	 *
	 * @param int $post_id Document ID.
	 * @param int $exclude User to leave out, the author.
	 * @return bool
	 */
	public static function another_eligible_exists( int $post_id, int $exclude ): bool {
		$key = get_current_blog_id() . '|' . $post_id . '|' . $exclude;
		if ( ! isset( self::$others_memo[ $key ] ) ) {
			self::$others_memo[ $key ] = self::find_another_signer( $post_id, $exclude );
		}

		return self::$others_memo[ $key ];
	}

	/**
	 * Who an emailed approval link signs for: the document's owner when they are
	 * eligible and may sign this change, else nobody (0).
	 *
	 * Both ends ask this. The link is bound to the answer at mint and tested against
	 * it at redemption, so an owner who loses eligibility loses the link with no hook
	 * for each way that can happen, as a reassigned owner does (S1-NEW-2).
	 *
	 * @param int $post_id Document ID.
	 * @return int User ID, or 0.
	 */
	public static function link_signer( int $post_id ): int {
		$owner = self::document_owner( $post_id );

		return $owner > 0 && self::is_eligible( $owner ) && self::author_may_sign( $post_id, $owner ) ? $owner : 0;
	}

	/**
	 * The user assigned to a document's owner title, 0 when there is none.
	 *
	 * @param int $post_id Document ID.
	 * @return int User ID.
	 */
	public static function document_owner( int $post_id ): int {
		$owner_slug = get_post_meta( $post_id, 'dpma_document_owner', true );
		if ( empty( $owner_slug ) ) {
			return 0;
		}

		$assignments = get_option( 'dpma_document_owner_assignments', array() );
		return isset( $assignments[ $owner_slug ] ) ? absint( $assignments[ $owner_slug ] ) : 0;
	}

	/**
	 * The search behind another_eligible_exists().
	 *
	 * Administrators pass the document rule without a test, so one row ends the
	 * search on most sites. The rest are bounded by the Audience ceiling.
	 *
	 * @param int $post_id Document ID.
	 * @param int $exclude User to leave out.
	 * @return bool
	 */
	private static function find_another_signer( int $post_id, int $exclude ): bool {
		$administrators = get_users(
			array(
				'role__in' => self::manage_options_roles(),
				'exclude'  => array( $exclude ),
				'fields'   => 'ID',
				'number'   => 1,
			)
		);
		if ( ! empty( $administrators ) ) {
			return true;
		}

		$candidates   = Audience::get_user_ids_for_roles( self::eligible_roles() );
		$candidates[] = self::document_owner( $post_id );
		$candidates   = array_diff( array_unique( array_filter( $candidates ) ), array( $exclude ) );
		cache_users( $candidates );

		foreach ( $candidates as $user_id ) {
			if ( self::may_decide( $post_id, (int) $user_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The roles that hold `manage_options`.
	 *
	 * @return string[] Role slugs.
	 */
	private static function manage_options_roles(): array {
		$roles = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			if ( ! empty( $role['capabilities']['manage_options'] ) ) {
				$roles[] = (string) $slug;
			}
		}

		return $roles;
	}

	/**
	 * Whether an account holds any of $roles, tested against every role it holds.
	 *
	 * @param object $user  The account.
	 * @param array  $roles Role slugs.
	 * @return bool
	 */
	private static function holds_any_role( object $user, array $roles ): bool {
		return array() !== array_intersect( (array) $user->roles, $roles );
	}
}
