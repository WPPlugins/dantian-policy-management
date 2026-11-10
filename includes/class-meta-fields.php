<?php
/**
 * Meta Fields Manager
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-meta-fields-columns.php';
require_once __DIR__ . '/trait-meta-fields-registration.php';
require_once __DIR__ . '/trait-meta-fields-metaboxes.php';
require_once __DIR__ . '/trait-meta-fields-save.php';
require_once __DIR__ . '/trait-meta-fields-versioning.php';
require_once __DIR__ . '/trait-meta-fields-sanitize.php';
require_once __DIR__ . '/trait-meta-fields-approval-guard.php';
// REST_EDITOR_META_KEYS and the meta registration name its key.
require_once __DIR__ . '/class-related-documents.php';
// FREE-L11 — every versioning reader takes this save's input from it.
require_once __DIR__ . '/class-version-intent.php';

/**
 * Class Meta_Fields
 *
 * Registers and manages custom meta fields for documents.
 *
 * Version approval — the write-layer rule (S1, HD-2). A change by a user whose
 * changes need approval never goes live without it, and a pending change never
 * takes an approved version off the front end:
 *  - LIVE document (`publish`): the change is held as a pending version
 *    against the live row (hold_unapproved_write(), PHP-B02); the approved
 *    content and the `publish` status stay served until the owner decides.
 *  - NOT-live document (never published, or taken offline): there is nothing
 *    on the front end to protect, so the row itself is the candidate. A move
 *    into `publish`/`future` is held as core `pending` with the requested
 *    status in the pending entry (hold_go_live_write()); any later change to
 *    the row re-opens review; approval publishes it and stamps the version
 *    (commit_go_live_candidate()).
 *  - Taking a document offline (draft, private, trash) is never held; putting
 *    it back requires approval.
 *  - The hold's inputs (the owner, and any an extension adds) and records
 *    (changelog, current version) are approval-sensitive meta: writable only
 *    with approval authority once the document is governed
 *    (authorize_meta_write()).
 */
class Meta_Fields {


	use Meta_Fields_Columns_Trait;
	use Meta_Fields_Registration_Trait;
	use Meta_Fields_Metaboxes_Trait;
	use Meta_Fields_Save_Trait;
	use Meta_Fields_Versioning_Trait;
	use Meta_Fields_Sanitize_Trait;
	use Meta_Fields_Approval_Guard_Trait;


	/**
	 * Nonce action of the classic box's no-JS Approve / Reject buttons (answered by
	 * {@see Meta_Fields::maybe_handle_classic_decision_post()}).
	 */
	public const DECISION_NONCE_ACTION = 'dpma_pending_decision';

	/**
	 * Classic Pending Version Approval notice, no JavaScript — the form fields its buttons
	 * post. The notice sits inside core's post form (`action=editpost`), so the buttons are
	 * named submit buttons answered by an `admin_action_editpost` router, not a separate
	 * admin-post form (forms cannot nest).
	 *
	 * FIELD_DECIDE is the first step (value `approve` or `reject`) and only draws the
	 * confirm step; FIELD_DECIDE_CONFIRMED is that step's own button and is what decides.
	 */
	public const FIELD_DECISION_NONCE     = 'dpma_pending_decision_nonce';
	public const FIELD_DECIDE             = 'dpma_pending_decide';
	public const FIELD_DECIDE_CONFIRMED   = 'dpma_pending_decide_confirmed';
	public const FIELD_DECIDE_FINGERPRINT = 'dpma_pending_fingerprint';
	public const FIELD_DECIDE_REASON      = 'dpma_pending_reason';

	/**
	 * Edit-screen query argument that draws the confirm step (display state only:
	 * nothing is written because of it).
	 */
	public const ARG_DECIDE_CONFIRM = 'dpma_pending_confirm';

	/**
	 * Meta capability: approve a document's pending change directly.
	 *
	 * Asked with the document ID and held by whoever may decide it, or else mapped
	 * to `edit_post` (map_approve_pending_cap()), so `map_meta_cap` can keep Approve
	 * from someone who may still Reject. No role is granted it.
	 *
	 * @since 1.0.0
	 */
	public const CAP_APPROVE_PENDING = 'dpma_approve_pending_version';

	/**
	 * Meta capability: decide (approve or reject) a document's pending change.
	 *
	 * Asked with the document ID and mapped to Approver_Rule::may_decide()
	 * (map_decide_pending_cap()), so `map_meta_cap` can narrow it. No role is
	 * granted it.
	 *
	 * @since 1.0.0
	 */
	public const CAP_DECIDE_PENDING = 'dpma_decide_pending_version';

	/**
	 * Options the document editor (post.php / post-new.php) reads one at a time.
	 *
	 * None is autoloaded on a fresh install (never saved, or saved with autoload
	 * off), so each read was its own query: the 2026-11-08 wpgate run measured the
	 * editor at 31 (edit) and 36 (new) plugin queries against a budget of 30.
	 * prime_editor_option_caches() loads them in one. EditorOptionPrimeTest pins
	 * this list against the get_option() calls of the methods the editor runs, so
	 * a new read there fails until it is added here.
	 *
	 * @var string[]
	 */
	public const EDITOR_PRIMED_OPTIONS = array(
		// Approver_Rule::eligible_roles() — the approver picker.
		'dpma_approver_eligible_roles',
		'dpma_approver_roles',
		// CPT_Manager::print_governance_panel_config() — the owner panel.
		'dpma_document_owner_roles',
		'dpma_document_owner_assignments',
		// Document_Status::get_cadence_matrix() — the review cadence.
		'dpma_risk_cadence_matrix',
		// CPT_Manager::ack_content_modal_config() — the comprehension check.
		'dpma_comprehension_show_count',
		'dpma_comprehension_passing_pct',
		// The expiry schedules and the default acknowledgement roles (the ack panel).
		'dpma_ack_schedules',
		'dpma_default_ack_target_roles',
		// Also read by print_governance_panel_config() (autoloaded; listed so the pin stays exact).
		'dpma_enable_versioning',
		// post-new.php: seed_new_document_defaults() and invalidate_search_cache() on the auto-draft insert.
		'dpma_default_confidentiality_level',
		'dpma_default_target_audience',
		'dpma_search_cache_version',
	);

	/**
	 * Singleton instance
	 *
	 * @var Meta_Fields|null
	 */
	private static ?Meta_Fields $instance = null;

	/**
	 * Document CPT slug
	 *
	 * @var string
	 */
	private string $document_cpt;

	/**
	 * FAQ CPT slug
	 *
	 * @var string
	 */
	private string $faq_cpt;

	/**
	 * Get singleton instance
	 *
	 * @return Meta_Fields
	 */
	public static function instance(): Meta_Fields {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		$this->document_cpt = Content_Keys::document();
		$this->faq_cpt      = Content_Keys::faq();

		add_action( 'init', array( $this, 'register_meta' ) );
		add_filter( 'map_meta_cap', array( $this, 'map_approve_pending_cap' ), 10, 4 );
		add_filter( 'map_meta_cap', array( $this, 'map_decide_pending_cap' ), 10, 4 );
		add_action( 'rest_api_init', array( $this, 'register_ack_content_summary_field' ) );
		// FREE-L11 — the quiz as one edit-context REST field (the block editor's
		// Ack content & quiz modal), written through Comprehension::save_settings().
		add_action( 'rest_api_init', array( $this, 'register_comprehension_rest_field' ) );
		// D-8 J3 — the editor panels write the two role lists through their own
		// edit-context REST fields; `meta.dpma_audience` / `meta.dpma_ack_target_roles`
		// stay as a shim for other REST clients.
		add_action( 'rest_api_init', array( $this, 'register_role_rest_fields' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );
		add_action( 'save_post', array( $this, 'save_meta' ), 10, 2 );
		// PHP-B02 — the version-approval hold at the content write, for every
		// writer (REST, Quick Edit, importers, WP-CLI), not only the editor form.
		add_filter( 'wp_insert_post_data', array( $this, 'hold_unapproved_write' ), 99, 4 );
		// C-01 — an approval input (the owner) a held writer may not change fails
		// the REST request before core writes the post row.
		// FREE-L11 — the block editor's Version & Changelog entry and schedule
		// travel with its REST save as a write-only field, captured before every
		// reader of it (the authority and conflict checks below included) and
		// forgotten when the request ends.
		add_action( 'rest_api_init', array( $this, 'register_version_intent_field' ) );
		add_filter( 'rest_pre_insert_' . $this->document_cpt, array( $this, 'capture_rest_version_intent' ), 8, 2 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'forget_rest_version_intent' ), 10, 3 );
		add_filter( 'rest_pre_insert_' . $this->document_cpt, array( $this, 'refuse_unauthorised_authority_input' ), 9, 2 );
		add_filter( 'rest_pre_insert_' . $this->document_cpt, array( $this, 'refuse_conflicting_rest_write' ), 10, 2 );
		// D-8 — a role field the user may not change fails before the row is
		// written, and an unchanged role list re-sent in `meta` is not a write.
		add_filter( 'rest_pre_insert_' . $this->document_cpt, array( $this, 'prepare_role_rest_input' ), 9, 2 );
		add_filter( 'rest_prepare_' . $this->document_cpt, array( $this, 'show_pending_to_its_author' ), 10, 3 );
		add_action( 'admin_notices', array( $this, 'maybe_show_change_held_notice' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_stalled_approval_notice' ) );
		add_filter( 'display_post_states', array( $this, 'add_pending_post_state' ), 10, 2 );
		// F-7 — a FAQ with no source document is private (D-7): say so on its list row
		// and, in the classic editor, on its edit screen. The block editor has a
		// pre-publish panel (dpma-faq-publish-check) instead.
		add_filter( 'display_post_states', array( $this, 'add_faq_no_source_post_state' ), 10, 2 );
		add_action( 'admin_notices', array( $this, 'maybe_show_faq_no_source_notice' ) );
		// C-01 — approval authority at the write layer: record when a document
		// first goes live (the approval rule governs it from then on), and keep
		// the approval-sensitive keys out of the Custom Fields box.
		add_action( 'transition_post_status', array( $this, 'mark_went_live' ), 10, 3 );
		// F25-01 / S1-1 — a document held on its way to going live is a
		// `pending` candidate: submit it (and re-open review when it changes)
		// once the row is written, and settle it when it leaves `pending`.
		add_action( 'wp_after_insert_post', array( $this, 'submit_go_live_candidate_after_write' ), 5, 4 );
		add_action( 'transition_post_status', array( $this, 'on_candidate_status_transition' ), 10, 3 );
		// HD-3 — documents scheduled by held users before first publish was
		// gated are listed for administrators to review (no migration).
		add_action( 'admin_notices', array( $this, 'maybe_show_legacy_scheduled_notice' ) );
		// S1-1 — the classic editor says "submitted for approval", not
		// "published", when the gate held the Publish.
		add_filter( 'post_updated_messages', array( $this, 'document_updated_messages' ) );
		add_filter( 'redirect_post_location', array( $this, 'say_submitted_on_redirect' ), 10, 2 );
		add_filter( 'is_protected_meta', array( $this, 'protect_approval_sensitive_meta' ), 10, 3 );
		// F-UXR-02 Stage 2b: acknowledgement governance is now written from the
		// editor sidebar over REST. Re-assert the FR-F1 audience union + R2
		// default-audience fallback after that REST save (a separate request
		// from the classic metabox POST). See Meta_Fields_Save_Trait.
		add_action( 'rest_after_insert_' . $this->document_cpt, array( $this, 'sync_ack_audience_after_rest' ) );
		// The meta sanitize_callback has no object ID, so a REST
		// write of the related-documents list is re-validated against its own
		// document (drops a self-reference) once core has stored it.
		add_action( 'rest_after_insert_' . $this->document_cpt, array( Related_Documents::class, 'normalise_after_rest' ), 10, 2 );
		// FREE-L11 — no `dpma_meta_nonce` in the block editor's metabox form any
		// more: the Free boxes that saved through it are classic-editor only, and
		// the block editor's REST save carries the versioning input itself. The
		// metabox request the remaining boxes send (core-saved campaigns, boxes
		// another module adds) is therefore no Free document save.
		// New documents start at the site's default confidentiality level however
		// they are created — both editors, an importer, WP-CLI (the classic box
		// used to pre-select it at render time). P-S8-02.
		add_action( 'wp_insert_post', array( $this, 'seed_new_document_defaults' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_meta_fields_script' ) );
		// Set Document Settings, Compliance & Status, and Document Review boxes
		// to closed on first visit so the edit screen is less overwhelming.
		add_action( 'load-post.php', array( $this, 'maybe_set_default_closed_boxes' ) );
		add_action( 'load-post-new.php', array( $this, 'maybe_set_default_closed_boxes' ) );
		// wpgate 2026-11-08: batch the editor's single-option reads into one query.
		add_action( 'load-post.php', array( $this, 'prime_editor_option_caches' ), 0 );
		add_action( 'load-post-new.php', array( $this, 'prime_editor_option_caches' ), 0 );

		// UX review 2026-05-19 Tier-3 Bundle C — 2E-002: return path from
		// document edit screen to Compliance Overview so admins can quickly
		// navigate back after publishing a document.
		add_action( 'admin_notices', array( $this, 'maybe_show_overview_return_notice' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_hold_conflict_notice' ) );
		add_action( 'admin_notices', array( $this, 'maybe_show_owner_locked_notice' ) );
		// F-S4-04 — quiz questions the classic save rejected are reported, not dropped silently.
		add_action( 'admin_notices', array( $this, 'maybe_show_comprehension_notice' ) );

		// The governance side effects fire this; it propagates the document's
		// confidentiality and audience to every linked FAQ.
		add_action( 'dpma_document_visibility_updated', array( $this, 'on_document_visibility_updated' ) );

		// PHP H-2 — derived visibility follows the state change itself, so no
		// writer (editor, REST, importer, WP-CLI, any other) can forget it. A
		// write to a FAQ's source link or a document's governance meta queues
		// that post; the queue drains once per post when its insert finishes
		// (wp_after_insert_post — after save_post, and after a REST request's
		// meta) and, for out-of-band writes, at shutdown. See
		// Meta_Fields_Save_Trait::queue_visibility_mirror().
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $meta_hook ) {
			add_action( $meta_hook, array( $this, 'queue_visibility_mirror' ), 10, 3 );
		}
		// D-8 — the audience is terms: their change queues it too.
		add_action( 'set_object_terms', array( $this, 'queue_visibility_mirror_on_audience_terms' ), 10, 6 );
		add_action( 'deleted_term_relationships', array( $this, 'queue_visibility_mirror_on_cleared_audience_terms' ), 10, 3 );
		add_action( 'wp_after_insert_post', array( $this, 'mirror_visibility_after_insert' ), 20, 3 );
		add_action( 'shutdown', array( $this, 'flush_visibility_mirror' ) );

		// AJAX handlers for changelog editing
		add_action( 'wp_ajax_dpma_update_changelog_entry', array( $this, 'ajax_update_changelog_entry' ) );
		add_action( 'wp_ajax_dpma_delete_changelog_entry', array( $this, 'ajax_delete_changelog_entry' ) );

		// The search behind the FAQ "Related Document" picker (S64-01).
		add_action( 'wp_ajax_dpma_search_faq_sources', array( $this, 'ajax_search_faq_sources' ) );

		// AJAX handlers for version approval workflow
		add_action( 'wp_ajax_dpma_approve_pending_version', array( $this, 'ajax_approve_pending_version' ) );
		add_action( 'wp_ajax_dpma_reject_pending_version', array( $this, 'ajax_reject_pending_version' ) );
		// The same decision without JavaScript: the classic notice's named submit
		// buttons, answered before the post save so the stale form cannot be saved
		// over the decision (priority 1, as the rollback router).
		add_action( 'admin_action_editpost', array( $this, 'maybe_handle_classic_decision_post' ), 1 );
		add_action( 'admin_notices', array( $this, 'maybe_show_decision_notice' ) );

		// R-08/R-10/R-11/R-13 — the approval state the block editor's Version &
		// Changelog panel renders (edit context), the author's "seen" mark for
		// the owner's decision, and that decision's lifetime (next save).
		add_action( 'rest_api_init', array( $this, 'register_review_state_field' ) );
		add_action( 'wp_ajax_dpma_review_outcome_seen', array( $this, 'ajax_mark_review_outcome_seen' ) );
		add_action( 'save_post_' . $this->document_cpt, array( $this, 'clear_seen_review_outcome' ) );

		// R-01 — fallback for an approval notice a block-editor REST save left
		// owed (the metabox request that normally sends it never arrived).
		add_action( 'dpma_send_owed_approval_notice', array( $this, 'send_owed_approval_notice' ) );

		// FREE-M4 — a new document is seeded with its 1.0.0 version label; the
		// 1.0.0 history entry is recorded when it first goes live without a
		// hold. Priority 5: ahead of mark_went_live() (10), which this reads, and
		// of on_candidate_status_transition() (10), which records a candidate's.
		add_action( 'wp_after_insert_post', array( $this, 'on_post_created' ), 10, 4 );
		add_action( 'transition_post_status', array( $this, 'record_initial_version_on_first_publish' ), 5, 3 );

		// Manual repair handler (admin_post action).
		add_action( 'admin_post_dpma_repair_version_sync', array( $this, 'handle_repair_version_sync' ) );

		// Admin columns for document list table. Build the hook names from the
		// configured document CPT slug (OOS-DOC-SLUG) so the columns still
		// register on installs that run a custom `dpma_document_cpt` slug — a
		// hardcoded `document` silently no-ops there. Uses the same registered
		// slug core builds `manage_{$post_type}_*` from (matches class-view-counter.php).
		$doc_cpt = Content_Keys::document();
		add_filter( 'manage_' . $doc_cpt . '_posts_columns', array( $this, 'add_document_columns' ) );
		add_action( 'manage_' . $doc_cpt . '_posts_custom_column', array( $this, 'render_document_columns' ), 10, 2 );
		add_filter( 'manage_edit-' . $doc_cpt . '_sortable_columns', array( $this, 'sortable_document_columns' ) );

		// F-DOC-COLUMNS: the Documents list table ships with ~12+ columns
		// (core + our own custom columns + several taxonomy columns), which
		// is dense and cramped by default. Default-hide the more secondary
		// ones; Screen Options still lets any admin re-enable them.
		add_filter( 'default_hidden_columns', array( $this, 'default_hidden_document_columns' ), 10, 2 );

		// Admin list table filters for documents.
		add_action( 'restrict_manage_posts', array( $this, 'render_document_filters' ), 10, 2 );
		add_filter( 'parse_query', array( $this, 'apply_document_filters' ) );

		// Remove the default Months/Date dropdown from the documents list
		add_filter( 'disable_months_dropdown', array( $this, 'disable_date_filter' ), 10, 2 );
	}

	/**
	 * `set_object_terms` — a change of a document's audience terms queues its
	 * re-derivation ({@see queue_visibility_mirror_on_terms()}).
	 *
	 * @param int    $object_id  Object ID.
	 * @param array  $terms      Terms passed in.
	 * @param array  $tt_ids     Term taxonomy IDs now set.
	 * @param string $taxonomy   Taxonomy.
	 * @param bool   $append     Whether the terms were appended.
	 * @param array  $old_tt_ids Term taxonomy IDs before the write.
	 */
	public function queue_visibility_mirror_on_audience_terms( $object_id, $terms = array(), $tt_ids = array(), $taxonomy = '', $append = false, $old_tt_ids = array() ): void {
		$this->queue_visibility_mirror_on_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids );
	}

	/**
	 * `deleted_term_relationships` — as {@see queue_visibility_mirror_on_audience_terms()},
	 * for cleared audience terms ({@see queue_visibility_mirror_on_cleared_terms()}).
	 *
	 * @param int    $object_id Object ID.
	 * @param array  $tt_ids    Term taxonomy IDs removed.
	 * @param string $taxonomy  Taxonomy.
	 */
	public function queue_visibility_mirror_on_cleared_audience_terms( $object_id, $tt_ids = array(), $taxonomy = '' ): void {
		$this->queue_visibility_mirror_on_cleared_terms( $object_id, $tt_ids, $taxonomy );
	}

	/**
	 * Accessible-name template for an option's text input.
	 *
	 * @return string Translated template; `{number}` is the 1-based option position.
	 */
	public static function option_label_template(): string {
		/* translators: {number} is replaced with the option's position in the question; keep the token as written. */
		return __( 'Option {number}', 'dantian-policy-management' );
	}

	/**
	 * Accessible-name template for an option's correct-answer radio or checkbox.
	 *
	 * @return string Translated template; `{number}` is the 1-based option position.
	 */
	public static function option_correct_label_template(): string {
		/* translators: {number} is replaced with the option's position in the question; keep the token as written. */
		return __( 'Option {number} is correct', 'dantian-policy-management' );
	}

	/**
	 * Accessible-name template for an option's remove (×) button.
	 *
	 * Shared by the classic box, the meta-fields.js island and the block
	 * editor's content & quiz modal, so every editor names it the same way.
	 *
	 * @return string Translated template; `{number}` is the 1-based option position.
	 */
	public static function remove_option_label_template(): string {
		/* translators: {number} is replaced with the option's position in the question; keep the token as written. */
		return __( 'Remove option {number}', 'dantian-policy-management' );
	}

	/**
	 * Accessible-name template for a question's Remove button (classic box).
	 *
	 * @return string Translated template; `{number}` is the 1-based question position.
	 */
	public static function remove_question_label_template(): string {
		/* translators: {number} is replaced with the question's position in the quiz; keep the token as written. */
		return __( 'Remove question {number}', 'dantian-policy-management' );
	}

	/**
	 * Enqueue meta-fields interactive script on the document edit screen.
	 *
	 * Covers the superseded-by toggle, expiry-type radio, and comprehension
	 * pool authoring UI — kept in an enqueued script rather than inline script blocks.
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function enqueue_meta_fields_script( string $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || $screen->post_type !== $this->document_cpt ) {
			return;
		}
		// Script Module; source and dependency graph are declared in
		// Plugin::register_script_modules(), so it is enqueued by id only.
		Plugin::enqueue_module( 'dpma-meta-fields' );

		// Pre-paint marker for the conditional field groups meta-fields.js
		// collapses (assets/js/admin/disclosure-marker.js). It must run from
		// admin_enqueue_scripts to land in <head>; the module marks it ready.
		Plugin::enqueue_head_marker( 'dpma-admin-disclosure-js-marker' );

		// XD-php-001: config island for the comprehension-quiz UI strings,
		// read by meta-fields.js via getConfig( 'dpma-meta-fields-config' ).
		add_action(
			'admin_print_footer_scripts',
			static function () {
				if ( ! Plugin::module_enqueued( 'dpma-meta-fields' ) ) {
					return;
				}
				Json_Island::print(
					'dpma-meta-fields-config',
					array(
						'i18n' => array(
							'riskCycleHintPlural' => Plural_Forms::table(
								'metaRiskCycleHint',
								static function ( int $count ): string {
									/* translators: {count} is replaced client-side with the suggested review-cycle length in days; keep the token as written. */
									return _n( '(suggested by risk: {count} day)', '(suggested by risk: {count} days)', $count, 'dantian-policy-management' );
								}
							),
							'hintTrueFalse'    => __( 'Two predefined options. Select the correct one.', 'dantian-policy-management' ),
							'hintMultiChoice'  => __( 'Check every option that is correct. Use + / − to adjust options (2–6).', 'dantian-policy-management' ),
							'hintSingleChoice' => __( 'Select the radio next to the correct answer. Use + / − to adjust options (2–6).', 'dantian-policy-management' ),
							// Repeater add/remove announcements (audit 2026-08-12, JS-C-14).
							'questionAddedPlural' => Plural_Forms::table(
								'metaQuestionAdded',
								static function ( int $count ): string {
									/* translators: {count} is replaced client-side with the new total number of comprehension questions; keep the token as written. */
									return _n( 'Question added. {count} question total.', 'Question added. {count} questions total.', $count, 'dantian-policy-management' );
								}
							),
							'questionRemovedPlural' => Plural_Forms::table(
								'metaQuestionRemoved',
								static function ( int $count ): string {
									/* translators: {count} is replaced client-side with the remaining number of comprehension questions; keep the token as written. */
									return _n( 'Question removed. {count} question remaining.', 'Question removed. {count} questions remaining.', $count, 'dantian-policy-management' );
								}
							),
							'optionAddedPlural' => Plural_Forms::table(
								'metaOptionAdded',
								static function ( int $count ): string {
									/* translators: {count} is replaced client-side with the new number of answer options on the question; keep the token as written. */
									return _n( 'Option added. {count} option.', 'Option added. {count} options.', $count, 'dantian-policy-management' );
								}
							),
							'optionRemovedPlural' => Plural_Forms::table(
								'metaOptionRemoved',
								static function ( int $count ): string {
									/* translators: {count} is replaced client-side with the remaining number of answer options on the question; keep the token as written. */
									return _n( 'Option removed. {count} option remaining.', 'Option removed. {count} options remaining.', $count, 'dantian-policy-management' );
								}
							),
							// Accessible names for the option controls; {number} is the
							// option's 1-based position (kept current by meta-fields.js).
							'optionLabel'         => self::option_label_template(),
							'optionCorrectLabel'  => self::option_correct_label_template(),
							// F-S4-09 — each remove button is named by its position, and
							// the two-option minimum is stated instead of ignored.
							'removeOptionLabel'   => self::remove_option_label_template(),
							'removeQuestionLabel' => self::remove_question_label_template(),
							'minOptions'          => __( 'A question needs at least two options, so this option cannot be removed.', 'dantian-policy-management' ),
							// JS26-F2-13: saved as the True / False question's option
							// text and shown to learners, so it must be translated.
							'optionTrue'       => _x( 'True', 'comprehension quiz answer option', 'dantian-policy-management' ),
							'optionFalse'      => _x( 'False', 'comprehension quiz answer option', 'dantian-policy-management' ),
							// Shown when the block editor's meta-box save request fails
							// (F1): Gutenberg drops the values silently otherwise.
							'metaBoxSaveFailed' => __( 'Some document settings may not have been saved. Please reload this page and try again before navigating away.', 'dantian-policy-management' ),
						) + ( Owner_Attestation::is_enabled() ? Owner_Attestation::client_strings() : array() ),
						'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					)
				);
			},
			1
		);

		// The save guard (an apiFetch middleware, see meta-fields.js) needs the
		// core wp.apiFetch and wp.data globals. The block editor already loads
		// both; the enqueue makes the dependency explicit. The guard acts only on
		// the block editor's `meta-box-loader=1` request, so the classic editor
		// is not made to load either script (F-S4-15).
		if ( method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) {
			wp_enqueue_script( 'wp-api-fetch' );
			wp_enqueue_script( 'wp-data' );
		}
	}

	/**
	 * The classic Pending Version Approval notice's Approve / Reject buttons without JavaScript.
	 *
	 * The notice sits inside core's post form, which posts `action=editpost`, so the buttons are
	 * named submit buttons answered here, on `admin_action_editpost`, before the post save runs.
	 * Every request ends in a redirect back to the edit screen; nothing here saves the post, so
	 * the stale text in the form can never be written over the decision.
	 *
	 * - The first step (FIELD_DECIDE) decides nothing: it redirects with the confirm step drawn.
	 * - The confirm step's own button (FIELD_DECIDE_CONFIRMED, plus the required rejection
	 *   reason) records the decision through decide_pending(), the AJAX handlers' one
	 *   refusal check and one write, with the same approval rule and the same
	 *   fingerprint binding, and queues the outcome for the edit screen.
	 *
	 * @return void
	 */
	public function maybe_handle_classic_decision_post(): void {
		$first     = isset( $_POST[ self::FIELD_DECIDE ] );
		$confirmed = isset( $_POST[ self::FIELD_DECIDE_CONFIRMED ] );
		if ( ! $first && ! $confirmed ) {
			return;
		}

		check_admin_referer( self::DECISION_NONCE_ACTION, self::FIELD_DECISION_NONCE );

		$post_id  = isset( $_POST['post_ID'] ) && is_scalar( $_POST['post_ID'] ) ? absint( wp_unslash( (string) $_POST['post_ID'] ) ) : 0;
		$field    = $confirmed ? self::FIELD_DECIDE_CONFIRMED : self::FIELD_DECIDE;
		$decision = isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ? sanitize_key( wp_unslash( (string) $_POST[ $field ] ) ) : '';
		if ( ! $post_id || ! in_array( $decision, array( 'approve', 'reject' ), true )
			|| ! ( 'approve' === $decision ? $this->user_can_approve_pending( $post_id ) : $this->user_can_decide_pending( $post_id ) ) ) {
			wp_die( esc_html__( 'Permission denied.', 'dantian-policy-management' ), 403 );
		}

		$edit_url = (string) get_edit_post_link( $post_id, 'raw' );
		if ( ! $confirmed ) {
			wp_safe_redirect( add_query_arg( self::ARG_DECIDE_CONFIRM, $decision, $edit_url ) . '#dpma-pending-version-notice' );
			exit;
		}

		// F-S32-01 — bound to the change the approver was shown.
		$fingerprint = isset( $_POST[ self::FIELD_DECIDE_FINGERPRINT ] ) && is_scalar( $_POST[ self::FIELD_DECIDE_FINGERPRINT ] ) ? sanitize_key( wp_unslash( (string) $_POST[ self::FIELD_DECIDE_FINGERPRINT ] ) ) : '';
		$reason      = 'reject' === $decision && isset( $_POST[ self::FIELD_DECIDE_REASON ] ) && is_scalar( $_POST[ self::FIELD_DECIDE_REASON ] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST[ self::FIELD_DECIDE_REASON ] ) ) : '';

		// D0078 — no reason, no rejection: back to the confirm step, with nothing decided.
		if ( 'reject' === $decision && self::rejection_reason_refused( $reason ) ) {
			Redirect_Notice::queue( self::decision_notice_screen( $post_id ), 'decision_reason_required' );
			wp_safe_redirect( add_query_arg( self::ARG_DECIDE_CONFIRM, $decision, $edit_url ) . '#dpma-pending-version-notice' );
			exit;
		}

		$outcome = 'approve' === $decision
			? $this->decide_pending( $post_id, 'approve', $fingerprint, get_current_user_id() )
			: $this->decide_pending( $post_id, 'reject', $fingerprint, 0, $reason );

		$code = $this->decision_notice_code( $decision, $outcome );

		Redirect_Notice::queue( self::decision_notice_screen( $post_id ), $code );
		wp_safe_redirect( $edit_url );
		exit;
	}

	/**
	 * The notice code for a decide_pending() outcome, as the AJAX handlers word it.
	 *
	 * @param string $decision `approve` or `reject`.
	 * @param string $outcome  One of the DECISION_* outcomes.
	 * @return string
	 */
	private function decision_notice_code( string $decision, string $outcome ): string {
		if ( self::DECISION_DECIDED === $outcome ) {
			return 'approve' === $decision ? 'decision_approved' : 'decision_rejected';
		}
		if ( self::DECISION_STALE === $outcome ) {
			return 'decision_stale';
		}
		if ( self::DECISION_BUSY === $outcome ) {
			return 'decision_busy';
		}
		// A failed approval keeps its entry (F25-04); a failed rejection reads as "nothing found".
		return ( 'approve' === $decision && self::DECISION_FAILED === $outcome ) ? 'decision_failed' : 'decision_none';
	}

	/**
	 * Redirect_Notice screen for one document's no-JS decision outcome.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	private static function decision_notice_screen( int $post_id ): string {
		return 'dpma-decision-' . $post_id;
	}

	/**
	 * Print, once, the outcome of a no-JS Approve / Reject on the document's edit screen.
	 * Hooked on admin_notices; Redirect_Notice::take() spends it, so a reload shows
	 * nothing. Only codes in this list print.
	 *
	 * @return void
	 */
	public function maybe_show_decision_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || $this->document_cpt !== $screen->post_type ) {
			return;
		}
		$post = get_post();
		if ( ! $post ) {
			return;
		}

		$messages = array(
			'decision_approved' => array( 'success', __( 'Version approved and published.', 'dantian-policy-management' ) ),
			'decision_rejected' => array( 'success', __( 'Pending version rejected.', 'dantian-policy-management' ) ),
			'decision_stale'    => array( 'error', self::stale_decision_message() ),
			'decision_busy'     => array( 'error', self::busy_decision_message() ),
			'decision_failed'   => array( 'error', __( 'The version could not be published. Nothing was changed — please try again.', 'dantian-policy-management' ) ),
			'decision_none'     => array( 'error', __( 'No pending version found.', 'dantian-policy-management' ) ),
			'decision_reason_required' => array( 'error', self::reason_required_message() ),
		);

		$notice = Redirect_Notice::take( self::decision_notice_screen( (int) $post->ID ), array_keys( $messages ) );
		if ( null === $notice || ! isset( $messages[ $notice['code'] ] ) ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $messages[ $notice['code'] ][0] ),
			esc_html( $messages[ $notice['code'] ][1] )
		);
	}

	/**
	 * Prime the options the document editor reads, in one query.
	 *
	 * Hooked on load-post.php / load-post-new.php, which fire after
	 * set_current_screen(), so the screen names the post type (from the post ID on
	 * post.php). Other post types' editors are left alone. The two transients the
	 * editor reads on every visit (the plural-forms bundle for the user's locale and
	 * the suggestion-applied notice) are two option rows each without a persistent
	 * object cache, so they join the batch then; with one, transients do not live in
	 * wp_options. wp_prime_option_caches() is WP 6.4+, inside the 6.7 floor:
	 * https://developer.wordpress.org/reference/functions/wp_prime_option_caches/
	 *
	 * @return void
	 */
	public function prime_editor_option_caches(): void {
		$screen = get_current_screen();
		if ( ! $screen || $this->document_cpt !== (string) $screen->post_type ) {
			return;
		}

		$keys = self::EDITOR_PRIMED_OPTIONS;
		if ( ! wp_using_ext_object_cache() ) {
			$transients = array( Plural_Forms::transient_name( (string) determine_locale() ) );
			$user_id    = get_current_user_id();
			if ( $user_id > 0 ) {
				$transients[] = 'dpma_suggestion_applied_' . $user_id; // Read by the suggestion-applied notice (Moderation).
			}
			foreach ( $transients as $transient ) {
				$keys[] = '_transient_' . $transient;
				$keys[] = '_transient_timeout_' . $transient;
			}
		}

		wp_prime_option_caches( $keys );
	}

	/**
	 * Set a default collapsed state for secondary meta boxes on first visit.
	 *
	 * Only runs when the user has never opened a document edit screen (the
	 * `closedpostboxes_{cpt}` user meta is absent). This avoids overwriting
	 * preferences the user has already configured. The three boxes closed by
	 * default are Document Settings, Compliance & Status, and Document Review —
	 * they are useful but not needed on every edit. (The first two are
	 * classic-editor only since R-03; the list is a per-user preference read by
	 * both editors, so it stays as it is — FREE-L11 reviewed it.)
	 */
	public function maybe_set_default_closed_boxes(): void {
		// Hooked on load-post.php / load-post-new.php, where the admin screen is
		// already established — derive the CPT from the screen object rather than
		// from $_GET, so there is no request input to nonce-guard.
		$screen    = get_current_screen();
		$post_type = $screen ? (string) $screen->post_type : '';
		if ( $this->document_cpt !== $post_type ) {
			return;
		}

		$user_id  = get_current_user_id();
		$meta_key = 'closedpostboxes_' . $this->document_cpt;

		// get_user_meta returns '' (empty string) when the meta key has never
		// been set; any other value (including an empty array) means the user
		// has already expressed a preference — do not overwrite it.
		if ( '' !== get_user_meta( $user_id, $meta_key, true ) ) {
			return;
		}

		update_user_meta(
			$user_id,
			$meta_key,
			array( 'dpma_document_settings', 'dpma_document_compliance', 'dpma_owner_attestation' )
		);
	}

	/**
	 * Show a small admin notice on the document edit screen with a
	 * "← Back to Compliance Overview" link. Only shown when the user
	 * has the analytics cap (i.e. can see the Overview page).
	 *
	 * UX review 2026-05-19 Tier-3 Bundle C — 2E-002.
	 */
	public function maybe_show_overview_return_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'post' !== $screen->base ) {
			return;
		}
		if ( $screen->post_type !== $this->document_cpt ) {
			return;
		}
		if ( ! current_user_can( 'dpma_view_analytics' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-info inline dpma-overview-return-notice dpma-admin-root"><p>' .
				'<a href="%s">← %s</a>' .
			'</p></div>',
			esc_url( admin_url( 'admin.php?page=dpma-overview' ) ),
			esc_html__( 'Compliance Overview', 'dantian-policy-management' )
		);
	}
}
