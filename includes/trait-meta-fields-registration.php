<?php
/**
 * Meta Fields — Meta registration and REST schema
 *
 * Extracted from class-meta-fields.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

// FREE-L11 — the quiz keys' registration, sanitizers and REST field name it.
require_once __DIR__ . '/class-comprehension.php';

trait Meta_Fields_Registration_Trait {
	/**
	 * Register the document and FAQ post meta: type, default, sanitiser and
	 * write authorisation per key, and REST exposure decided per document key by
	 * get_rest_schema_for_meta().
	 */
	public function register_meta(): void {
		$meta_fields = array(
			'dpma_review_cycle'      => array(
				'type'     => 'integer',
				'default'  => 365,
				'sanitize' => array( $this, 'sanitize_meta_review_cycle' ),
			),
			'dpma_next_review_date'  => array(
				'type'     => 'string',
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_meta_next_review_date' ),
			),
			'dpma_audience'          => array(
				'type'     => 'array',
				'default'  => array(),
				'sanitize' => array( $this, 'sanitize_meta_audience' ),
			),
			'dpma_document_owner'    => array(
				'type'     => 'string',
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_meta_document_owner' ),
			),
			'dpma_confidentiality'   => array(
				'type'     => 'string',
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_meta_confidentiality' ),
			),
			'dpma_ack_required'      => array(
				'type'     => 'boolean',
				'default'  => false,
				'sanitize' => array( $this, 'sanitize_meta_ack_required' ),
			),
			'dpma_ack_target_roles'  => array(
				'type'     => 'array',
				'default'  => array(),
				'sanitize' => array( $this, 'sanitize_meta_ack_target_roles' ),
			),
			'dpma_ack_target_user_lists' => array(
				'type'     => 'array',
				'default'  => array(),
				'sanitize' => array( $this, 'sanitize_meta_ack_target_user_lists' ),
			),
			'dpma_ack_renewal_days'  => array(
				'type'     => 'integer',
				'default'  => 365,
				'sanitize' => array( $this, 'sanitize_meta_ack_renewal_days' ),
			),
			'dpma_ack_expiry_type'   => array(
				'type'     => 'string',
				'default'  => 'days',
				'sanitize' => array( $this, 'sanitize_meta_ack_expiry_type' ),
			),
			'dpma_ack_expiry_date'   => array(
				'type'     => 'string',
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_meta_ack_expiry_date' ),
			),
			// The stable id of an expiry schedule in `dpma_ack_schedules`
			// (Acknowledgements::SCHEDULES_OPTION). Default 0 is the id the
			// first schedule a site creates receives. An id no schedule has any
			// longer resolves to the rolling-days fallback and the editor panel
			// shows it as missing.
			'dpma_ack_expiry_schedule' => array(
				'type'     => 'integer',
				'default'  => 0,
				'sanitize' => array( $this, 'sanitize_meta_ack_expiry_schedule' ),
			),
			// FREE-L11 — the acknowledgement intro (post HTML) and statement
			// (plain text), REST meta for the block editor's Ack content & quiz
			// modal. Ungated: not approval-sensitive (Q2).
			'dpma_ack_intro_text'    => array(
				'type'     => 'string',
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_meta_ack_intro_text' ),
			),
			'dpma_ack_custom_text'   => array(
				'type'     => 'string',
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_meta_ack_custom_text' ),
			),
			'dpma_current_version'   => array(
				'type'     => 'string',
				'default'  => '1.0',
				'sanitize' => array( $this, 'sanitize_meta_current_version' ),
			),
			'dpma_changelog'         => array(
				'type'     => 'array',
				'default'  => array(),
				'sanitize' => array( $this, 'sanitize_meta_changelog' ),
			),
			'_dpma_view_count'       => array(
				'type'     => 'integer',
				'default'  => 0,
				'sanitize' => array( $this, 'sanitize_meta__view_count' ),
			),
			// Phase 2: Versioning & Compliance
			'dpma_effective_from'    => array(
				'type'     => 'string',
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_meta_effective_from' ),
			),
			'dpma_document_status'   => array(
				'type'     => 'string',
				'default'  => 'active',
				'sanitize' => array( $this, 'sanitize_meta_document_status' ),
			),
			'dpma_superseded_date'   => array(
				'type'     => 'string',
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_meta_superseded_date' ),
			),
			'dpma_superseded_by'     => array(
				'type'     => 'integer',
				'default'  => 0,
				'sanitize' => array( $this, 'sanitize_meta_superseded_by' ),
			),
			// G10 — risk rating: low / medium / high / critical.
			'dpma_risk_rating'       => array(
				'type'     => 'string',
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_meta_risk_rating' ),
			),
			// Ordered related-document IDs, owned by Related_Documents.
			Related_Documents::META_KEY => array(
				'type'     => 'array',
				'default'  => array(),
				'sanitize' => array( $this, 'sanitize_meta__related_documents' ),
			),
			// Version snapshots are kept in the wp_dpma_version_snapshots custom
			// table, not in post meta.
		);

		foreach ( $meta_fields as $key => $args ) {
			register_post_meta(
				$this->document_cpt,
				$key,
				array(
					'type'              => $args['type'],
					'single'            => true,
					'default'           => $args['default'],
					'show_in_rest'      => $this->get_rest_schema_for_meta( $key, $args['type'] ),
					'sanitize_callback' => $args['sanitize'],
					// C-01 — one auth_callback for every key: approval-sensitive
					// keys need approval authority on a governed document,
					// server-managed records and `_` keys are server-only.
					'auth_callback'     => array( $this, 'authorize_meta_write' ),
				)
			);
		}

		// F-S26-01 (D-01) — the scheduled-version payload (Versioning) is a
		// server-managed record: registered so that core's meta capabilities
		// (`edit_post_meta` / `add_post_meta`, which XML-RPC `set_custom_fields`
		// and the Custom Fields box check) reach authorize_meta_write(), which
		// refuses it for everyone. Never in REST. No default: an unscheduled
		// document reads '' exactly as before.
		register_post_meta(
			$this->document_cpt,
			Privacy_Registry::META_PENDING_VERSION_SCHEDULED,
			array(
				'type'              => 'object',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => array( $this, 'sanitize_meta_pending_version' ),
				'auth_callback'     => array( $this, 'authorize_meta_write' ),
			)
		);

		// FREE-L11 — the comprehension quiz keys. Registered so core's meta
		// capabilities (`edit_post_meta`) reach authorize_meta_write() — the
		// `dpma_comprehension` REST field asks it before it writes — and every
		// writer meets the stored shape. Never in REST: the pool holds the
		// correct answers, and the quiz travels in its own edit-context field
		// (F6-20). No default: an unconfigured document reads '' as before.
		$quiz_meta_fields = array(
			Comprehension::POOL_META_KEY        => array(
				'type'     => 'array',
				'sanitize' => array( $this, 'sanitize_meta_comprehension_pool' ),
			),
			Comprehension::ENABLED_META_KEY     => array(
				'type'     => 'integer',
				'sanitize' => array( $this, 'sanitize_meta_comprehension_enabled' ),
			),
			Comprehension::SHOW_COUNT_META_KEY  => array(
				'type'     => 'integer',
				'sanitize' => array( $this, 'sanitize_meta_comprehension_show_count' ),
			),
			Comprehension::PASSING_PCT_META_KEY => array(
				'type'     => 'integer',
				'sanitize' => array( $this, 'sanitize_meta_comprehension_passing_pct' ),
			),
		);
		foreach ( $quiz_meta_fields as $key => $args ) {
			register_post_meta(
				$this->document_cpt,
				$key,
				array(
					'type'              => $args['type'],
					'single'            => true,
					'show_in_rest'      => false,
					'sanitize_callback' => $args['sanitize'],
					'auth_callback'     => array( $this, 'authorize_meta_write' ),
				)
			);
		}

		// Register FAQ meta fields
		$faq_meta_fields = array(
			'dpma_faq_order'          => array(
				'type'     => 'integer',
				'default'  => 0,
				'sanitize' => array( $this, 'sanitize_faq_meta_faq_order' ),
			),
			// F-S46-01 — the FAQ's two gate keys, copied from its source document
			// (sync_faq_visibility_from_source()). Registered so core's meta
			// capabilities reach authorize_meta_write(), which refuses both on a
			// FAQ for every user (FAQ_SERVER_MANAGED_META).
			'dpma_audience'           => array(
				'type'     => 'array',
				'default'  => array(),
				'sanitize' => array( $this, 'sanitize_faq_meta_audience' ),
			),
			'dpma_confidentiality'    => array(
				'type'     => 'string',
				'default'  => '',
				'sanitize' => array( $this, 'sanitize_faq_meta_confidentiality' ),
			),
			'_dpma_view_count'        => array(
				'type'     => 'integer',
				'default'  => 0,
				'sanitize' => array( $this, 'sanitize_faq_meta__view_count' ),
			),
			'_dpma_faq_source_document_id' => array(
				'type'     => 'integer',
				'default'  => 0,
				'sanitize' => array( $this, 'sanitize_faq_meta__faq_source_document_id' ),
			),
		);

		foreach ( $faq_meta_fields as $key => $args ) {
			register_post_meta(
				$this->faq_cpt,
				$key,
				array(
					'type'              => $args['type'],
					'single'            => true,
					'default'           => $args['default'],
					// F23-03/F23-04 — no FAQ panel writes meta over REST (the FAQ
					// boxes save classically), so none of it is exposed in wp/v2.
					'show_in_rest'      => false,
					'sanitize_callback' => $args['sanitize'],
					// C-01 — one auth_callback for every key: approval-sensitive
					// keys need approval authority on a governed document,
					// server-managed records and `_` keys are server-only.
					'auth_callback'     => array( $this, 'authorize_meta_write' ),
				)
			);
		}
	}

	/**
	 * Register a read-only computed REST field summarising a document's
	 * acknowledgement content (quiz + custom statement/intro presence) for
	 * the F-UXR-02 sidebar dashboard — without exposing the full question
	 * pool over REST.
	 */
	public function register_ack_content_summary_field(): void {
		register_rest_field(
			$this->document_cpt,
			'dpma_ack_content_summary',
			array(
				'get_callback' => array( $this, 'get_ack_content_summary_field' ),
				'schema'       => array(
					'description' => __( 'Read-only summary of this document\'s acknowledgement content (quiz + statement).', 'dantian-policy-management' ),
					'type'        => array( 'object', 'null' ),
					// F6-20 — edit only. The stated consumer is the F-UXR-02
					// editor sidebar, which reads context=edit. Including
					// 'view' handed the comprehension-quiz configuration —
					// question count and pass mark — to any consumer able to
					// read the document over REST, i.e. to the reader who is
					// about to sit that test.
					'context'     => array( 'edit' ),
					'properties'  => array(
						'quiz_enabled'         => array( 'type' => 'boolean' ),
						'quiz_count'           => array( 'type' => 'integer' ),
						'passing_pct'          => array( 'type' => 'integer' ),
						'has_custom_statement' => array( 'type' => 'boolean' ),
						'has_intro'            => array( 'type' => 'boolean' ),
					),
				),
			)
		);
	}

	/**
	 * FREE-L11 — register `dpma_version_intent`, the write-only REST field that
	 * carries a block-editor save's Version & Changelog entry and schedule
	 * (DECISIONS 2026-10-25).
	 *
	 * Not post meta: core writes meta after `wp_insert_post_data` and
	 * `save_post`, too late for the write gate, and the intent is an action, not
	 * state — as meta it would persist and round-trip in the editor's
	 * dirty-tracked `meta` object. It is read on `rest_pre_insert_{cpt}`
	 * ({@see capture_rest_version_intent()}), so it has no update callback, and
	 * its get callback returns null: a read never carries a value.
	 */
	public function register_version_intent_field(): void {
		register_rest_field(
			$this->document_cpt,
			'dpma_version_intent',
			array(
				'get_callback' => static function () {
					return null;
				},
				'schema'       => array(
					'description'          => __( 'Write-only. The changelog entry and schedule for this save; never returned.', 'dantian-policy-management' ),
					'type'                 => array( 'object', 'null' ),
					'context'              => array( 'edit' ),
					'additionalProperties' => false,
					'properties'           => array(
						'description'    => array(
							'type'      => 'string',
							'maxLength' => 2000,
						),
						'type'           => array(
							'type' => 'string',
							'enum' => array( '', 'major', 'minor', 'patch' ),
						),
						'approved_by'    => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'admin_override' => array( 'type' => 'boolean' ),
						'schedule'       => array(
							'type'                 => array( 'object', 'null' ),
							'additionalProperties' => false,
							'properties'           => array(
								'requested'      => array( 'type' => 'boolean' ),
								'effective_from' => array(
									'type'    => 'string',
									'pattern' => '^(\\d{4}-\\d{2}-\\d{2})?$',
								),
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Requests whose Version Intent this request captured: spl_object_id of the
	 * REST request => document ID (see forget_rest_version_intent()).
	 *
	 * @var array<int, int>
	 */
	private array $rest_intent_requests = array();

	/**
	 * `rest_pre_insert_<document_cpt>` (priority 8) — capture the save's Version
	 * Intent before anything that reads it: the authority and conflict checks
	 * (priorities 9–10), the snapshot on `pre_post_update`, the write gate on
	 * `wp_insert_post_data`, the scheduler and the version save on `save_post`.
	 *
	 * - An autosave is never the author's save (plan §2.2): its intent is not
	 *   captured. Recognised by its `/autosaves` route, because the autosaves
	 *   controller defines DOING_AUTOSAVE only after this filter has run (and
	 *   not at all under the core test suite).
	 * - A new document (no ID yet) and a never-published one carry no changelog:
	 *   their first version is the seeded 1.0.0 (FREE-M4, Q4).
	 *
	 * @param \stdClass|\WP_Error   $prepared_post Post about to be written.
	 * @param \WP_REST_Request|null $request       REST request.
	 * @return \stdClass|\WP_Error The post, unchanged.
	 */
	public function capture_rest_version_intent( $prepared_post, $request = null ) {
		if ( ! is_object( $prepared_post ) || $prepared_post instanceof \WP_Error || ! ( $request instanceof \WP_REST_Request ) ) {
			return $prepared_post;
		}
		$post_id = (int) ( $prepared_post->ID ?? 0 );
		if ( $post_id <= 0 ) {
			return $prepared_post;
		}

		Version_Intent::forget( $post_id );
		if ( str_ends_with( untrailingslashit( $request->get_route() ), '/autosaves' ) ) {
			return $prepared_post;
		}

		$intent = Version_Intent::from_rest( $request, $post_id );
		if ( $intent->has_changelog() && $this->awaiting_first_publish( $post_id ) ) {
			$intent = $intent->without_changelog();
		}
		Version_Intent::set( $post_id, $intent );
		$this->rest_intent_requests[ spl_object_id( $request ) ] = $post_id;

		return $prepared_post;
	}

	/**
	 * `rest_request_after_callbacks` — forget the Version Intent this request
	 * captured, whatever its outcome (a 409 or 403 refusal included), so it can
	 * never reach a later save in the same process.
	 *
	 * @param mixed                 $response Response.
	 * @param mixed                 $handler  Route handler.
	 * @param \WP_REST_Request|null $request  REST request.
	 * @return mixed The response, unchanged.
	 */
	public function forget_rest_version_intent( $response, $handler = null, $request = null ) {
		unset( $handler );
		if ( ! ( $request instanceof \WP_REST_Request ) ) {
			return $response;
		}
		$key = spl_object_id( $request );
		if ( isset( $this->rest_intent_requests[ $key ] ) ) {
			Version_Intent::forget( $this->rest_intent_requests[ $key ] );
			unset( $this->rest_intent_requests[ $key ] );
		}

		return $response;
	}

	/**
	 * FREE-L11 — register `dpma_comprehension`, the document's quiz as one
	 * edit-context REST field for the block editor's Ack content & quiz modal.
	 *
	 * Edit context only, read only by a user who can edit the document: the
	 * pool carries the correct answers, which never reach view context or the
	 * `meta` object (F6-20). Written through Comprehension::save_settings(), the
	 * writer the classic box uses. Not approval-sensitive (Q2).
	 */
	public function register_comprehension_rest_field(): void {
		register_rest_field(
			$this->document_cpt,
			'dpma_comprehension',
			array(
				'get_callback'    => array( $this, 'get_comprehension_rest_field' ),
				'update_callback' => array( $this, 'update_comprehension_rest_field' ),
				'schema'          => array(
					'description'          => __( 'The acknowledgement comprehension quiz: settings and question pool (with answers). Edit context only.', 'dantian-policy-management' ),
					'type'                 => 'object',
					'context'              => array( 'edit' ),
					'additionalProperties' => false,
					// XD-php-021 — core copies arg_options into the endpoint args, so
					// this runs during request validation, before wp_update_post().
					'arg_options'          => array(
						'validate_callback' => array( $this, 'validate_comprehension_rest_field' ),
					),
					'properties'           => array(
						'enabled'     => array( 'type' => 'boolean' ),
						// Out-of-range values are capped by the writer (20 / 100),
						// as the classic box's are, not refused.
						'show_count'  => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'passing_pct' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
						'pool'        => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'id'       => array( 'type' => 'string' ),
									'question' => array( 'type' => 'string' ),
									'type'     => array( 'type' => 'string' ),
									'options'  => array(
										'type'  => 'array',
										'items' => array( 'type' => 'string' ),
									),
									'correct'  => array(
										'type'  => array( 'integer', 'array' ),
										'items' => array( 'type' => 'integer' ),
									),
								),
							),
						),
						// The IDs of the questions the editor was opened with
						// (P09-02): a question added since is kept, one removed
						// here goes, a removed one is not brought back.
						'known_ids'   => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
				),
			)
		);
	}

	/**
	 * Get-callback for the `dpma_comprehension` REST field.
	 *
	 * @param array $post_arr Prepared post response array (contains 'id').
	 * @return array{enabled: bool, show_count: int, passing_pct: int, pool: array, known_ids: string[]}|null
	 */
	public function get_comprehension_rest_field( array $post_arr ): ?array {
		$post_id = (int) ( $post_arr['id'] ?? 0 );
		// The schema keeps the field to the edit context, but core gates a
		// collection's context=edit on the type-level edit_posts capability and
		// per item only on read access, so it is not a per-document edit gate:
		// checked here (F6-20).
		if ( $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}

		$pool = Comprehension::get_pool( $post_id );
		return array(
			'enabled'     => (bool) get_post_meta( $post_id, Comprehension::ENABLED_META_KEY, true ),
			'show_count'  => (int) get_post_meta( $post_id, Comprehension::SHOW_COUNT_META_KEY, true ),
			'passing_pct' => (int) get_post_meta( $post_id, Comprehension::PASSING_PCT_META_KEY, true ),
			'pool'        => $pool,
			'known_ids'   => array_column( $pool, 'id' ),
		);
	}

	/**
	 * Update-callback for the `dpma_comprehension` REST field.
	 *
	 * The pool key's own meta rule decides (`edit_post_meta`, which resolves to
	 * edit_post plus authorize_meta_write()), as the REST meta write of any
	 * other document key does; a refused write fails the request with 403
	 * before anything is written.
	 *
	 * @param mixed    $value Submitted quiz.
	 * @param \WP_Post $post  The document.
	 * @return true|\WP_Error
	 */
	public function update_comprehension_rest_field( $value, $post ) {
		if ( ! ( $post instanceof \WP_Post ) || ! is_array( $value ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'Invalid quiz.', 'dantian-policy-management' ), array( 'status' => 400 ) );
		}
		$post_id = (int) $post->ID;
		if ( ! current_user_can( 'edit_post', $post_id ) || ! current_user_can( 'edit_post_meta', $post_id, Comprehension::POOL_META_KEY ) ) {
			return new \WP_Error(
				'rest_cannot_update',
				__( 'Sorry, you are not allowed to change this document\'s quiz.', 'dantian-policy-management' ),
				array(
					'key'    => 'dpma_comprehension',
					'status' => rest_authorization_required_code(),
				)
			);
		}

		// Defence for direct callers: a REST request has been through
		// validate_comprehension_rest_field() already (XD-php-021).
		$invalid = $this->comprehension_invalid_error( $value );
		if ( null !== $invalid ) {
			return $invalid;
		}

		Comprehension::save_settings( $post_id, $value );
		return true;
	}

	/**
	 * Validate-callback for the `dpma_comprehension` REST field (XD-php-021).
	 *
	 * Refuses a quiz holding a question the schema rejects, with a 400 that names
	 * the questions, instead of silently keeping the saved version of a rejected
	 * edit (the classic save reports the same entries, F-S4-04). It must run
	 * here: an update callback runs after the post row is saved, so an error
	 * from it would report failure on a half-applied save.
	 *
	 * `arg_options` replaces core's own schema validator for this argument, so
	 * that runs first.
	 *
	 * @param mixed            $value   Submitted quiz.
	 * @param \WP_REST_Request $request Request.
	 * @param string           $param   Argument name.
	 * @return true|\WP_Error
	 */
	public function validate_comprehension_rest_field( $value, $request, string $param ) {
		$valid = rest_validate_request_arg( $value, $request, $param );
		if ( true !== $valid ) {
			return $valid;
		}

		$invalid = $this->comprehension_invalid_error( $value );
		return null === $invalid ? true : $invalid;
	}

	/**
	 * The error for a submitted quiz holding questions the schema rejects.
	 *
	 * @param mixed $value Submitted quiz.
	 * @return \WP_Error|null Null when every question in the pool is acceptable.
	 */
	private function comprehension_invalid_error( $value ): ?\WP_Error {
		$pool    = is_array( $value ) && is_array( $value['pool'] ?? null ) ? $value['pool'] : array();
		$invalid = Comprehension::invalid_entries( $pool );
		if ( array() === $invalid ) {
			return null;
		}

		$positions = implode(
			', ',
			array_map(
				static fn( array $row ): int => $row['index'] + 1,
				$invalid
			)
		);
		return new \WP_Error(
			'dpma_comprehension_invalid',
			sprintf(
				/* translators: %s: comma-separated quiz question numbers, counted from 1 in the order shown in the quiz editor. */
				_n(
					'Quiz question %s was not saved: each question needs question text, 2–6 options with text (no blank option between them) and a correct answer.',
					'Quiz questions %s were not saved: each question needs question text, 2–6 options with text (no blank option between them) and a correct answer.',
					count( $invalid ),
					'dantian-policy-management'
				),
				$positions
			),
			array(
				'status'  => 400,
				'invalid' => $invalid,
			)
		);
	}

	/**
	 * Get-callback for the `dpma_ack_content_summary` REST field.
	 *
	 * The schema keeps the field to the edit context, but core gates a
	 * collection's `context=edit` on the type-level `edit_posts` capability and
	 * per item only on read access, so it is not a per-document edit gate:
	 * checked here, like the quiz and role fields (F-S41-01).
	 *
	 * @param array $post_arr Prepared post response array (contains 'id').
	 * @return array{quiz_enabled:bool,quiz_count:int,passing_pct:int,has_custom_statement:bool,has_intro:bool}|null Null for a user who cannot edit the document.
	 */
	public function get_ack_content_summary_field( array $post_arr ): ?array {
		$id = (int) ( $post_arr['id'] ?? 0 );
		if ( $id <= 0 || ! current_user_can( 'edit_post', $id ) ) {
			return null;
		}

		return array(
			'quiz_enabled'         => (bool) get_post_meta( $id, Comprehension::ENABLED_META_KEY, true ),
			'quiz_count'           => count( Comprehension::get_pool( $id ) ),
			'passing_pct'          => (int) get_post_meta( $id, Comprehension::PASSING_PCT_META_KEY, true ),
			'has_custom_statement' => '' !== trim( (string) get_post_meta( $id, 'dpma_ack_custom_text', true ) ),
			'has_intro'            => '' !== trim( wp_strip_all_tags( (string) get_post_meta( $id, 'dpma_ack_intro_text', true ) ) ),
		);
	}

	/**
	 * D-8 J3 — the document's two role lists as their own REST fields, edit
	 * context only. The editor panels read and write these; the meta keys stay
	 * registered in REST as a shim (one release) for other clients.
	 *
	 * Field => role store.
	 *
	 * @var array<string, class-string<Role_Terms>>
	 */
	public const ROLE_REST_FIELDS = array(
		'dpma_audience'  => Audience_Store::class,
		'dpma_ack_roles' => Ack_Role_Store::class,
	);

	/**
	 * Register the `dpma_audience` / `dpma_ack_roles` REST fields on documents.
	 *
	 * Edit context only, like the governance meta (F23): who a document is for
	 * is editor state, not something any reader of the post receives. A write
	 * is authorised by the list's own meta key check (Role_Terms::user_can_set())
	 * and stored through the store (Role_Terms::save()).
	 */
	public function register_role_rest_fields(): void {
		$descriptions = array(
			'dpma_audience'  => __( 'Roles that may view this document (administrators, auditors and editors of the document always can). Empty: every signed-in user on an Internal Use or unclassified document; only those people on a Restricted or Confidential one.', 'dantian-policy-management' ),
			'dpma_ack_roles' => __( 'Roles that must acknowledge this document.', 'dantian-policy-management' ),
		);
		foreach ( array_keys( self::ROLE_REST_FIELDS ) as $field ) {
			register_rest_field(
				$this->document_cpt,
				$field,
				array(
					'get_callback'    => array( $this, 'get_role_rest_field' ),
					'update_callback' => array( $this, 'update_role_rest_field' ),
					'schema'          => array(
						'description' => $descriptions[ $field ],
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'context'     => array( 'edit' ),
					),
				)
			);
		}
	}

	/**
	 * Get-callback for a role REST field: the stored list as an editor edits it.
	 *
	 * @param array  $post_arr   Prepared post response array (contains 'id').
	 * @param string $field_name Field name.
	 * @return string[]|null
	 */
	public function get_role_rest_field( array $post_arr, string $field_name ): ?array {
		$store   = self::ROLE_REST_FIELDS[ $field_name ] ?? '';
		$post_id = (int) ( $post_arr['id'] ?? 0 );
		// The schema keeps the field to the edit context, but core gates a
		// collection's context=edit on the type-level edit_posts capability and
		// per item only on read access, so it is not a per-document edit gate:
		// checked here.
		if ( '' === $store || $post_id <= 0 || ! current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}

		return $store::editable( $post_id );
	}

	/**
	 * Update-callback for a role REST field.
	 *
	 * An unchanged list is not a write (as core treats an unchanged meta
	 * value). Otherwise the list's own meta key check decides, and the store
	 * writes whichever record is current. The submitted roles must be
	 * registered, except those the document already lists (J8: a deleted role
	 * stays, and the document stays restricted).
	 *
	 * F-S46-02 — on a create, the roles were judged before the row existed
	 * (prepare_role_rest_input()) and are applied as judged there: the
	 * document this request creates is not re-judged by what the same request
	 * wrote before this callback runs (core applies `meta`, the owner among
	 * it, before additional fields).
	 *
	 * @param mixed                 $value      Submitted list.
	 * @param \WP_Post              $post       The document.
	 * @param string                $field_name Field name.
	 * @param \WP_REST_Request|null $request    REST request (core passes it).
	 * @return true|\WP_Error
	 */
	public function update_role_rest_field( $value, $post, string $field_name, $request = null ) {
		$store = self::ROLE_REST_FIELDS[ $field_name ] ?? '';
		if ( '' === $store || ! ( $post instanceof \WP_Post ) ) {
			return new \WP_Error( 'rest_invalid_param', __( 'Invalid role list.', 'dantian-policy-management' ), array( 'status' => 400 ) );
		}
		$post_id = (int) $post->ID;
		$listed  = $store::editable( $post_id );
		$roles   = $this->submitted_role_list( $value, $listed );
		if ( self::same_role_list( $roles, $listed ) ) {
			return true;
		}
		$judged_at_create = $request instanceof \WP_REST_Request
			&& null !== $this->role_create_requests
			&& isset( $this->role_create_requests[ $request ] );
		if ( ! $judged_at_create && ! $store::user_can_set( $post_id, get_current_user_id() ) ) {
			return self::role_field_refused( $field_name );
		}
		if ( is_wp_error( $store::save( $post_id, $roles ) ) ) {
			return new \WP_Error(
				'dpma_role_field_not_saved',
				__( 'The role list could not be saved.', 'dantian-policy-management' ),
				array(
					'key'    => $field_name,
					'status' => 500,
				)
			);
		}

		return true;
	}

	/**
	 * `rest_pre_insert_<document_cpt>` (priority 9) — before core writes the row:
	 *
	 * - a role field the user may not change fails the request (403), as an
	 *   approval input does (refuse_unauthorised_authority_input()), so the
	 *   post is not saved without it;
	 * - a role list re-sent unchanged in `meta` is taken out of the request.
	 *   The block editor re-sends its whole meta object on every save, and the
	 *   meta key's sanitizer drops roles this site no longer has, so the
	 *   unchanged list would otherwise be rewritten without them (J8: a
	 *   document restricted to a deleted role would open).
	 *
	 * F-S46-02 — a new document (no row yet) is judged here too, by the same
	 * meta key check as it stands before the row exists: an ungoverned
	 * document of the document type (role_field_settable_on_create()). A
	 * refused create fails before core inserts the row, rather than with a 403
	 * after it, which left a stray document with an open audience. A create
	 * whose role fields pass is remembered, so update_role_rest_field()
	 * applies them as judged here (the roles first; the owner the same request
	 * names is then judged by its own check, refuse_unauthorised_authority_input()).
	 *
	 * @param \stdClass|\WP_Error $prepared_post Post about to be written.
	 * @param \WP_REST_Request    $request       REST request.
	 * @return \stdClass|\WP_Error
	 */
	public function prepare_role_rest_input( $prepared_post, $request = null ) {
		if ( ! is_object( $prepared_post ) || $prepared_post instanceof \WP_Error || ! ( $request instanceof \WP_REST_Request ) ) {
			return $prepared_post;
		}
		$post_id = (int) ( $prepared_post->ID ?? 0 );
		$user_id = get_current_user_id();
		if ( $post_id <= 0 ) {
			return $this->prepare_role_rest_create( $prepared_post, $request, $user_id );
		}

		foreach ( self::ROLE_REST_FIELDS as $field => $store ) {
			$value = $request->get_param( $field );
			if ( null === $value ) {
				continue;
			}
			$listed = $store::editable( $post_id );
			if ( self::same_role_list( $this->submitted_role_list( $value, $listed ), $listed ) ) {
				continue;
			}
			if ( ! $store::user_can_set( $post_id, $user_id ) ) {
				return self::role_field_refused( $field );
			}
		}

		$meta = $request->get_param( 'meta' );
		if ( is_array( $meta ) ) {
			$unchanged = false;
			foreach ( self::ROLE_REST_FIELDS as $store ) {
				$key = $store::META_KEY;
				if ( isset( $meta[ $key ] ) && is_array( $meta[ $key ] )
					&& self::same_role_list( Role_Terms::listed( $meta[ $key ] ), $store::editable( $post_id ) ) ) {
					unset( $meta[ $key ] );
					$unchanged = true;
				}
			}
			if ( $unchanged ) {
				$request->set_param( 'meta', $meta );
			}
		}

		return $prepared_post;
	}

	/**
	 * Create requests whose role fields prepare_role_rest_create() judged and
	 * passed (F-S46-02). Weakly keyed: an entry goes with its request.
	 *
	 * @var \WeakMap<\WP_REST_Request, true>|null
	 */
	private ?\WeakMap $role_create_requests = null;

	/**
	 * The create arm of prepare_role_rest_input(): refuse, before the row is
	 * inserted, a role field the user may not set on a new document. An empty
	 * list is the new document's own state, so it is not a write.
	 *
	 * @param \stdClass        $prepared_post Post about to be inserted.
	 * @param \WP_REST_Request $request       REST request.
	 * @param int              $user_id       Current user.
	 * @return \stdClass|\WP_Error
	 */
	private function prepare_role_rest_create( $prepared_post, \WP_REST_Request $request, int $user_id ) {
		foreach ( self::ROLE_REST_FIELDS as $field => $store ) {
			$value = $request->get_param( $field );
			if ( null === $value || array() === $this->submitted_role_list( $value, array() ) ) {
				continue;
			}
			if ( ! $this->role_field_settable_on_create( $store, $user_id ) ) {
				return self::role_field_refused( $field );
			}
		}

		$this->role_create_requests ??= new \WeakMap();
		$this->role_create_requests[ $request ] = true;

		return $prepared_post;
	}

	/**
	 * Whether $user_id may set a role list on a document that does not exist
	 * yet: the list's meta key rule (authorize_meta_write(), its auth_callback)
	 * for a new post of the document type, which nothing governs yet — judged
	 * by the type, never through get_post( 0 ) (OOS-33). Core has already
	 * required the type's create capability.
	 *
	 * @param string $store   Role store class.
	 * @param int    $user_id User ID.
	 */
	private function role_field_settable_on_create( string $store, int $user_id ): bool {
		return $user_id > 0 && $this->meta_write_allowed( $store::META_KEY, $this->document_cpt, 0, $user_id );
	}

	/**
	 * The 403 a role field the user may not change fails the request with.
	 *
	 * @param string $field Field name.
	 */
	private static function role_field_refused( string $field ): \WP_Error {
		return new \WP_Error(
			'rest_cannot_update',
			__( 'Sorry, you are not allowed to change these roles on this document.', 'dantian-policy-management' ),
			array(
				'key'    => $field,
				'status' => rest_authorization_required_code(),
			)
		);
	}

	/**
	 * A submitted role list as it is stored: role keys through sanitize_key(),
	 * registered roles kept (sanitize_role_list()), and the roles the document
	 * already lists kept even when no longer registered (J8).
	 *
	 * @param mixed    $value  Submitted list.
	 * @param string[] $listed The roles the document already lists (none for a new one).
	 * @return string[]
	 */
	private function submitted_role_list( $value, array $listed ): array {
		$raw = array();
		foreach ( is_array( $value ) ? $value : array() as $entry ) {
			if ( is_string( $entry ) ) {
				$raw[] = sanitize_key( $entry );
			}
		}

		return Audience::keep_listed_roles( Audience::sanitize_role_list( $raw ), $raw, $listed );
	}

	/**
	 * Whether two role lists hold the same roles, in any order.
	 *
	 * @param string[] $a A list.
	 * @param string[] $b Another.
	 */
	private static function same_role_list( array $a, array $b ): bool {
		$a = array_values( array_unique( $a ) );
		$b = array_values( array_unique( $b ) );
		sort( $a );
		sort( $b );

		return $a === $b;
	}

	/**
	 * Get the REST schema declaration for a document meta field.
	 *
	 * F23-01/F23-03/F23-04 — an ALLOW-list. Only the keys the block
	 * editor's Governance and Acknowledgement panels write
	 * (REST_EDITOR_META_KEYS) are in `wp/v2`, and only in edit context: the
	 * document's governance data is editor state, not something any reader of
	 * the post should receive.
	 *
	 * Deliberately out of REST, even read-only:
	 * - `dpma_changelog` — an internal structure that cannot round-trip through
	 *   the editor's meta store; because `meta` is one dirty-tracked attribute,
	 *   editing ANY key re-sends the whole object, and WP rejects the null
	 *   changelog ("invalid stored value, and cannot be updated to null").
	 * - `dpma_current_version` — the same failure, plus a worse one: a version
	 *   bumped server-side (an approval) while the editor is open would be
	 *   re-sent stale, differ, hit the server-only auth_callback and fail the
	 *   save mid-write. The editor reads it from `dpma_review_state` instead.
	 *
	 * @param string $key  Meta key being registered.
	 * @param string $type Meta type configured for the field.
	 * @return bool|array
	 */
	private function get_rest_schema_for_meta( string $key, string $type ) {
		if ( ! in_array( $key, self::REST_EDITOR_META_KEYS, true ) ) {
			return false;
		}

		$schema = array(
			'type'    => $type,
			'context' => array( 'edit' ),
		);

		if ( 'array' === $type ) {
			// G15 — list IDs are integers (post IDs of the dpma_user_list CPT);
			// related documents are document post IDs.
			$integer_lists   = array( 'dpma_ack_target_user_lists', Related_Documents::META_KEY );
			$schema['items'] = array( 'type' => in_array( $key, $integer_lists, true ) ? 'integer' : 'string' );
			if ( Related_Documents::META_KEY === $key ) {
				$schema['maxItems'] = Related_Documents::MAX;
			}
		}

		if ( in_array( $key, array( 'dpma_ack_renewal_days', 'dpma_review_cycle' ), true ) ) {
			// XD-php-014, F-S41-02 — a negative renewal or review period is invalid input:
			// REST answers it with a 400 naming the constraint instead of coercing it to a
			// valid value.
			$schema['minimum'] = 0;
		}

		return array( 'schema' => $schema );
	}

	/**
	 * Sanitize the scheduled-version payload (Versioning, F-S26-01).
	 *
	 * Only server code writes it. Shapes it to the fields Versioning reads, with
	 * their types, so nothing else rides along in the record. The content
	 * fields are kept verbatim: they are filtered when they go live, under the
	 * authority Versioning::apply_scheduled_version() establishes. Type casts
	 * here match the payload's sealed form, so they never break a valid seal.
	 *
	 * @param mixed $value Raw value.
	 * @return array<string, mixed>
	 */
	public function sanitize_meta_pending_version( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$clean = array();
		foreach ( array( 'title', 'content', 'excerpt' ) as $field ) {
			if ( array_key_exists( $field, $value ) && is_scalar( $value[ $field ] ) ) {
				$clean[ $field ] = (string) $value[ $field ];
			}
		}
		if ( isset( $value['effective_from'] ) && is_string( $value['effective_from'] ) ) {
			$clean['effective_from'] = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value['effective_from'] ) ? $value['effective_from'] : '';
		}
		foreach ( array( 'created', 'author', 'approved_by', 'conflict', 'not_live', 'unsealed' ) as $field ) {
			if ( array_key_exists( $field, $value ) ) {
				$clean[ $field ] = absint( $value[ $field ] );
			}
		}
		if ( array_key_exists( 'unfiltered_html', $value ) ) {
			$clean['unfiltered_html'] = (bool) $value['unfiltered_html'];
		}
		if ( isset( $value['entry'] ) && is_array( $value['entry'] ) ) {
			$clean['entry'] = array(
				'type'        => in_array( $value['entry']['type'] ?? '', array( 'major', 'minor', 'patch' ), true ) ? (string) $value['entry']['type'] : 'patch',
				'description' => is_scalar( $value['entry']['description'] ?? '' ) ? (string) ( $value['entry']['description'] ?? '' ) : '',
				'author'      => absint( $value['entry']['author'] ?? 0 ),
				'approved_by' => absint( $value['entry']['approved_by'] ?? 0 ),
			);
			// F-S51-03 — the code of a system-written description, as
			// Versioning::attach_entry_to_schedule() writes it.
			if ( isset( $value['entry']['system'] ) && is_array( $value['entry']['system'] ) ) {
				$clean['entry']['system'] = array_map( 'sanitize_text_field', array_map( 'strval', array_filter( $value['entry']['system'], 'is_scalar' ) ) );
			}
		}
		if ( isset( $value['base_hash'] ) && is_string( $value['base_hash'] ) && 1 === preg_match( '/^[a-f0-9]{64}$/', $value['base_hash'] ) ) {
			$clean['base_hash'] = $value['base_hash'];
		}
		if ( isset( $value['seal'] ) && is_string( $value['seal'] ) && 1 === preg_match( '/^[a-f0-9]{32,128}$/', $value['seal'] ) ) {
			$clean['seal'] = $value['seal'];
		}

		return $clean;
	}

	/**
	 * FREE-L11 — sanitize the acknowledgement intro: post HTML, and only a
	 * string (BL-F6-07: an array-valued write was once stored as an array).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public function sanitize_meta_ack_intro_text( $value ): string {
		return is_string( $value ) ? wp_kses_post( $value ) : '';
	}

	/**
	 * FREE-L11 — sanitize the acknowledgement statement: plain text, newlines kept.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public function sanitize_meta_ack_custom_text( $value ): string {
		return is_scalar( $value ) ? sanitize_textarea_field( (string) $value ) : '';
	}

	/**
	 * FREE-L11 — sanitize the comprehension pool as stored (Comprehension::sanitize_stored_pool()).
	 *
	 * @param mixed $value Raw value.
	 * @return array<int, array>
	 */
	public function sanitize_meta_comprehension_pool( $value ): array {
		return Comprehension::sanitize_stored_pool( $value );
	}

	/**
	 * FREE-L11 — sanitize the per-document quiz toggle: 1 or 0.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public function sanitize_meta_comprehension_enabled( $value ): int {
		return empty( $value ) ? 0 : 1;
	}

	/**
	 * FREE-L11 — sanitize the per-document question count: 0–20.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public function sanitize_meta_comprehension_show_count( $value ): int {
		return is_scalar( $value ) ? min( 20, absint( $value ) ) : 0;
	}

	/**
	 * FREE-L11 — sanitize the per-document pass mark: 0–100.
	 *
	 * @param mixed $value Raw value.
	 * @return int
	 */
	public function sanitize_meta_comprehension_passing_pct( $value ): int {
		return is_scalar( $value ) ? min( 100, absint( $value ) ) : 0;
	}

	/**
	 * Sanitize effective_from field
	 */
	public function sanitize_meta_effective_from( $value ) {
		return $this->sanitize_calendar_day( $value );
	}

	/**
	 * Sanitize document_status field
	 */
	public function sanitize_meta_document_status( $value ) {
		$valid = array( 'active', 'superseded', 'archived' );
		return in_array( $value, $valid, true ) ? $value : 'active';
	}

	/**
	 * Sanitize risk_rating field (G10).
	 */
	public function sanitize_meta_risk_rating( $value ): string {
		if ( ! is_string( $value ) ) {
			// F-S41-03 — type-check before any cast: an array or object is not a rating.
			return '';
		}
		$valid = array( '', 'low', 'medium', 'high', 'critical' );
		return in_array( $value, $valid, true ) ? $value : '';
	}

	/**
	 * Sanitize superseded_date field
	 */
	public function sanitize_meta_superseded_date( $value ) {
		return $this->sanitize_calendar_day( $value );
	}

	/**
	 * Sanitize superseded_by field
	 */
	public function sanitize_meta_superseded_by( $value ) {
		// F24-07 — a document is superseded by another DOCUMENT; any other post id
		// (a page, an attachment, a missing post) is stored as 0, "none".
		$superseded_by = absint( $value );

		return ( $superseded_by > 0 && get_post_type( $superseded_by ) === $this->document_cpt ) ? $superseded_by : 0;
	}
}
