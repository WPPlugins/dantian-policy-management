<?php
/**
 * Version Intent — what a save asks the versioning layer to do.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * The Version & Changelog input and the effective-date / scheduling input of
 * ONE save of a document, read once from wherever the editor sent it (FREE-L11,
 * DECISIONS 2026-10-25).
 *
 * The write gate (Meta_Fields::hold_unapproved_write()), the scheduler
 * (Versioning::maybe_schedule_pending_version()), the version save
 * (Meta_Fields::save_versioning()), the snapshot writer and the admin-override
 * reader all read this object instead of the request, so the classic editor's
 * POST and the block editor's REST save reach them as the same input.
 *
 * Two parts, each present only when the editor rendered it — absence means "not
 * rendered", never "cleared" (R-03 (1)):
 *  - the changelog part: description, change type, approved-by, the
 *    administrator override;
 *  - the schedule part: effective date and "Schedule this update".
 *
 * Immutable. The adapters only read and sanitise; every rule about what the
 * input may do (who may be recorded as approver, who may schedule, what a
 * draft ignores) lives in the consumers, so the two adapters cannot drift.
 */
final class Version_Intent {

	/**
	 * The change types a changelog entry may carry.
	 *
	 * @var string[]
	 */
	public const CHANGE_TYPES = array( 'major', 'minor', 'patch' );

	/**
	 * Intents captured for THIS request, keyed by document ID (see set()).
	 *
	 * @var array<int, Version_Intent>
	 */
	private static array $request_intents = array();

	/**
	 * Change description (plain text).
	 *
	 * @var string
	 */
	private string $description;

	/**
	 * Change type: one of CHANGE_TYPES, or '' when none was given.
	 *
	 * @var string
	 */
	private string $type;

	/**
	 * User the editor named as approver (0 = none). Not validated here.
	 *
	 * @var int
	 */
	private int $approved_by;

	/**
	 * Whether an administrator ticked "Approve immediately".
	 *
	 * @var bool
	 */
	private bool $admin_override;

	/**
	 * Whether the changelog part was rendered.
	 *
	 * @var bool
	 */
	private bool $has_changelog;

	/**
	 * Whether the schedule part was rendered.
	 *
	 * @var bool
	 */
	private bool $has_schedule;

	/**
	 * Whether "Schedule this update" was ticked.
	 *
	 * @var bool
	 */
	private bool $schedule_requested;

	/**
	 * Effective date as given (sanitised text; the consumers validate the day).
	 *
	 * @var string
	 */
	private string $effective_from;

	/**
	 * Where the intent came from: 'post' (classic form) or 'rest'.
	 *
	 * @var string
	 */
	private string $source;

	/**
	 * Build an intent. Use the adapters.
	 *
	 * @param array<string, mixed> $fields Field values (see the properties).
	 * @param string               $source 'post' or 'rest'.
	 */
	private function __construct( array $fields, string $source ) {
		$type = (string) ( $fields['type'] ?? '' );

		$this->description        = (string) ( $fields['description'] ?? '' );
		$this->type               = in_array( $type, self::CHANGE_TYPES, true ) ? $type : '';
		$this->approved_by        = (int) ( $fields['approved_by'] ?? 0 );
		$this->admin_override     = (bool) ( $fields['admin_override'] ?? false );
		$this->has_changelog      = (bool) ( $fields['has_changelog'] ?? false );
		$this->has_schedule       = (bool) ( $fields['has_schedule'] ?? false );
		$this->schedule_requested = (bool) ( $fields['schedule_requested'] ?? false );
		$this->effective_from     = (string) ( $fields['effective_from'] ?? '' );
		$this->source             = $source;
	}

	/**
	 * The classic form adapter: the intent the document edit form posted.
	 *
	 * Null without a valid `dpma_meta_nonce` (a REST request, cron, a forged
	 * post): such a request carries no intent at all.
	 *
	 * Each part is read only when its box's field-presence marker was posted:
	 * `dpma_versioning_fields` (Version & Changelog), `dpma_effective_fields` /
	 * `dpma_schedule_fields` (Effective date & scheduling). The nonce prints from
	 * the classic-only settings box, and the boxes after it are conditional (the
	 * versioning box renders only while `dpma_enable_versioning` is on), so a
	 * request can carry the nonce without a given box. A part without its marker
	 * is "not rendered" — never "no entry" or "schedule unticked".
	 *
	 * The nonce is form-wide, so the intent is also bound to the document the form
	 * edits (`post_ID`): any other document saved during the same request (a
	 * programmatic save, a hook that updates a sibling) gets no intent.
	 *
	 * @param int $post_id Document the intent is asked for.
	 * @return self|null
	 */
	public static function from_post( int $post_id ): ?self {
		$posted = isset( $_POST['post_ID'] ) && is_scalar( $_POST['post_ID'] ) ? absint( wp_unslash( (string) $_POST['post_ID'] ) ) : 0;
		if ( $posted < 1 || $posted !== $post_id ) {
			return null;
		}

		if ( ! isset( $_POST['dpma_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dpma_meta_nonce'] ) ), 'dpma_save_meta' ) ) {
			return null;
		}

		$fields = array(
			'has_changelog' => isset( $_POST['dpma_versioning_fields'] ),
			'has_schedule'  => isset( $_POST['dpma_effective_fields'] ) || isset( $_POST['dpma_schedule_fields'] ),
		);

		if ( $fields['has_changelog'] ) {
			$fields['description'] = isset( $_POST['dpma_new_change_description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['dpma_new_change_description'] ) ) : '';
			$fields['type']        = isset( $_POST['dpma_new_change_type'] ) ? sanitize_key( wp_unslash( $_POST['dpma_new_change_type'] ) ) : '';
			// A scalar only: absint() reads an array as 1, which would name user 1 or tick the box.
			$fields['approved_by'] = isset( $_POST['dpma_new_approved_by'] ) && is_scalar( $_POST['dpma_new_approved_by'] ) ? absint( wp_unslash( $_POST['dpma_new_approved_by'] ) ) : 0;
			// The one checkbox, bounded to 1, honoured only for an administrator.
			$fields['admin_override'] = isset( $_POST['dpma_admin_approve_override'] )
				&& is_scalar( $_POST['dpma_admin_approve_override'] )
				&& 1 === absint( wp_unslash( $_POST['dpma_admin_approve_override'] ) )
				&& current_user_can( 'manage_options' );
		}

		if ( $fields['has_schedule'] ) {
			$fields['schedule_requested'] = ! empty( $_POST['dpma_schedule_version'] );
			$fields['effective_from']     = isset( $_POST['dpma_effective_from'] ) ? sanitize_text_field( wp_unslash( $_POST['dpma_effective_from'] ) ) : '';
		}

		return new self( $fields, 'post' );
	}

	/**
	 * The REST adapter: the `dpma_version_intent` field of a block-editor save.
	 *
	 * The field is write-only and edit-context (Meta_Fields::register_version_intent_field());
	 * core has validated it against its schema. A REST save always carries the
	 * changelog part: no metabox request follows it any more (the classic
	 * Version & Changelog box is classic-editor only — DECISIONS 2026-10-25
	 * "Transition"), so a save that sends no field (or `null`) is a save with
	 * no entry typed, exactly as the classic box posted with an empty
	 * description: the automatic entry, the suggestion hand-off and the hold
	 * rules then apply to it in this request. The schedule part is present only
	 * when the field's `schedule` is an object (absent = "not rendered", never
	 * "unticked"). Re-sanitised here: the schema is a shape, not a sanitiser.
	 *
	 * @param \WP_REST_Request $request REST request.
	 * @param int              $post_id Document the request writes.
	 * @return self
	 */
	public static function from_rest( \WP_REST_Request $request, int $post_id ): self {
		unset( $post_id );
		$raw    = $request->get_param( 'dpma_version_intent' );
		$fields = array( 'has_changelog' => true );

		if ( is_array( $raw ) ) {
			$fields['description']    = is_string( $raw['description'] ?? null ) ? sanitize_textarea_field( $raw['description'] ) : '';
			$fields['type']           = is_string( $raw['type'] ?? null ) ? sanitize_key( $raw['type'] ) : '';
			$fields['approved_by']    = absint( $raw['approved_by'] ?? 0 );
			$fields['admin_override'] = true === ( $raw['admin_override'] ?? false ) && current_user_can( 'manage_options' );

			$schedule               = $raw['schedule'] ?? null;
			$fields['has_schedule'] = is_array( $schedule );
			if ( is_array( $schedule ) ) {
				$fields['schedule_requested'] = true === ( $schedule['requested'] ?? false );
				$fields['effective_from']     = is_string( $schedule['effective_from'] ?? null ) ? sanitize_text_field( $schedule['effective_from'] ) : '';
			}
		}

		return new self( $fields, 'rest' );
	}

	/**
	 * This intent without its changelog part (Q4: a never-published document's
	 * first version is the seeded 1.0.0, so an entry sent for it is ignored).
	 *
	 * @return self
	 */
	public function without_changelog(): self {
		return new self(
			array(
				'has_schedule'       => $this->has_schedule,
				'schedule_requested' => $this->schedule_requested,
				'effective_from'     => $this->effective_from,
			),
			$this->source
		);
	}

	/**
	 * Keep an intent for $post_id for the rest of this request.
	 *
	 * @param int  $post_id Document ID.
	 * @param self $intent  Intent.
	 */
	public static function set( int $post_id, self $intent ): void {
		self::$request_intents[ $post_id ] = $intent;
	}

	/**
	 * Forget the intent kept for $post_id.
	 *
	 * @param int $post_id Document ID.
	 */
	public static function forget( int $post_id ): void {
		unset( self::$request_intents[ $post_id ] );
	}

	/**
	 * The intent of this request's save of $post_id: the one kept for it
	 * (set()), else what the classic form posted, else null.
	 *
	 * The form is read on every call, never cached: the request's input is
	 * the one source of truth.
	 *
	 * @param int $post_id Document ID.
	 * @return self|null
	 */
	public static function for_post( int $post_id ): ?self {
		return self::$request_intents[ $post_id ] ?? self::from_post( $post_id );
	}

	/**
	 * Change description.
	 *
	 * @return string
	 */
	public function description(): string {
		return $this->description;
	}

	/**
	 * Change type (one of CHANGE_TYPES, or '').
	 *
	 * @return string
	 */
	public function type(): string {
		return $this->type;
	}

	/**
	 * The approver the editor named (0 = none). Unvalidated.
	 *
	 * @return int
	 */
	public function approved_by(): int {
		return $this->approved_by;
	}

	/**
	 * Whether an administrator asked to approve this save immediately.
	 *
	 * @return bool
	 */
	public function admin_override(): bool {
		return $this->admin_override;
	}

	/**
	 * Whether the changelog part was rendered.
	 *
	 * @return bool
	 */
	public function has_changelog(): bool {
		return $this->has_changelog;
	}

	/**
	 * Whether the schedule part was rendered.
	 *
	 * @return bool
	 */
	public function has_schedule(): bool {
		return $this->has_schedule;
	}

	/**
	 * Whether "Schedule this update" was ticked.
	 *
	 * @return bool
	 */
	public function schedule_requested(): bool {
		return $this->schedule_requested;
	}

	/**
	 * The effective date as given.
	 *
	 * @return string
	 */
	public function effective_from(): string {
		return $this->effective_from;
	}

	/**
	 * 'post' (classic form) or 'rest'.
	 *
	 * @return string
	 */
	public function source(): string {
		return $this->source;
	}
}
