<?php
/**
 * Meta Fields — Save handlers and visibility propagation
 *
 * Extracted from class-meta-fields.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-approver-rule.php';

/*
 * Nonce verification — per-handler, NOT file-wide.
 *
 * `do_save_meta()` verifies one of three form nonces (`dpma_meta_nonce`,
 * `dpma_comprehension_nonce`, `dpma_faq_meta_nonce`) AND `current_user_can( 'edit_post',
 * $post_id )` AND the post-type before dispatching to the private `save_*` helpers. Because
 * PHPCS's NonceVerification sniff cannot trace that guarantee across the method boundary,
 * each `save_*` helper ALSO verifies its own form nonce in-scope (defence in depth) before
 * touching $_POST. The Version & Changelog and effective-date input is not read here at all:
 * it arrives as the save's `Version_Intent` (FREE-L11), whose classic adapter
 * (`Version_Intent::from_post()`) verifies the metabox nonce itself — so the admin approval
 * override, which the disposition reads from several callers (the write gate among them), is
 * nonce-bound wherever it is asked for, and is additionally gated by
 * `current_user_can( 'manage_options' )`. There is deliberately no nonce or sanitisation (WordPress.Security.*) suppression in this file; the one SlowDBQuery suppression (the linked-FAQ lookup) is registered.
 */

trait Meta_Fields_Save_Trait {
	/**
	 * Posts owed a visibility re-derivation this request: FAQs whose source link
	 * changed (post id => true) and documents whose governance meta changed
	 * (post id => the governance keys written, key => true). A document queued
	 * as `true` has no key information and gets the whole bundle. Filled by
	 * {@see queue_visibility_mirror()}, drained by {@see mirror_visibility()}.
	 *
	 * @var array<int, true|array<string, true>>
	 */
	private array $pending_visibility_mirror = array();

	/**
	 * Posts whose re-derivation is running now (post id => true). The
	 * re-derivation writes the very keys that queue it (the superseded cleanup,
	 * the default acknowledgement roles), so those writes are not queued.
	 *
	 * @var array<int, true>
	 */
	private array $mirroring_visibility = array();

	/**
	 * Whether the `shutdown` drain of {@see flush_visibility_mirror()} has run.
	 * A write queued after it would wait for a drain that never comes, so from
	 * then on {@see queue_visibility_mirror()} mirrors at once.
	 *
	 * @var bool
	 */
	private bool $visibility_mirror_drained = false;

	/**
	 * Save meta data
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	public function save_meta( int $post_id, \WP_Post $post ): void {
		// F1 reentrancy guard. save_document_settings() (menu_order) and
		// save_versioning() call wp_update_post(), which re-fires save_post →
		// save_meta. The nonce check cannot stop the re-entry because the same
		// $_POST persists for the whole request, so without this guard the
		// handler recurses on every metabox save until memory is exhausted
		// (silent metabox-data loss + HTTP 500 on the block-editor
		// meta-box-loader at the default 256M admin ceiling).
		static $in_progress = array();
		if ( isset( $in_progress[ $post_id ] ) ) {
			return;
		}
		$in_progress[ $post_id ] = true;
		try {
			$this->do_save_meta( $post_id, $post );
		} finally {
			unset( $in_progress[ $post_id ] );
		}
	}

	/**
	 * Persist document / comprehension / FAQ meta from $_POST.
	 *
	 * Wrapped by save_meta() with a reentrancy guard — never hook this
	 * directly, or the wp_update_post() calls below will recurse.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 */
	private function do_save_meta( int $post_id, \WP_Post $post ): void {
		// Handle document meta
		if ( isset( $_POST['dpma_meta_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dpma_meta_nonce'] ) ), 'dpma_save_meta' ) ) {
			if ( ! defined( 'DOING_AUTOSAVE' ) || ! DOING_AUTOSAVE ) {
				if ( $post->post_type === $this->document_cpt && current_user_can( 'edit_post', $post_id ) ) {
					$this->save_document_settings( $post_id );
					$this->save_acknowledgement_settings( $post_id );
					$this->save_versioning( $post_id );
					// R2 audience coherence and the rest of the
					// governance side effects run once this save has finished,
					// queued by the governance meta it wrote. See
					// queue_visibility_mirror().
				}
			}
		} elseif ( $post->post_type === $this->document_cpt ) {
			// FREE-L11 — the block editor's REST save: its Version Intent was
			// captured on rest_pre_insert (capture_rest_version_intent()).
			$this->save_rest_version_intent( $post_id );
		}

		// G8 — comprehension pool. Independent nonce since the meta box is
		// optional and may render without the rest of the document meta box
		// stack on filtered admin views.
		if ( isset( $_POST['dpma_comprehension_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dpma_comprehension_nonce'] ) ), 'dpma_save_comprehension' ) ) {
			if ( ! defined( 'DOING_AUTOSAVE' ) || ! DOING_AUTOSAVE ) {
				if ( $post->post_type === $this->document_cpt && current_user_can( 'edit_post', $post_id ) ) {
					$this->save_comprehension_settings( $post_id );
				}
			}
		}

		// Handle FAQ meta
		if ( isset( $_POST['dpma_faq_meta_nonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dpma_faq_meta_nonce'] ) ), 'dpma_save_faq_meta' ) ) {
			if ( ! defined( 'DOING_AUTOSAVE' ) || ! DOING_AUTOSAVE ) {
				if ( $post->post_type === $this->faq_cpt && current_user_can( 'edit_post', $post_id ) ) {
					$this->save_faq_settings( $post_id );
				}
			}
		}
	}

	/**
	 * FREE-L11 — the versioning half of a REST save: the effective date and the
	 * changelog entry of the Version Intent the request carried, in this one
	 * request (so the write gate, the scheduler and this save agree).
	 *
	 * Only a REST intent: a request without one (cron, WP-CLI, an autosave —
	 * whose intent is never captured) does nothing here.
	 *
	 * @param int $post_id Post ID.
	 */
	private function save_rest_version_intent( int $post_id ): void {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$intent = Version_Intent::for_post( $post_id );
		if ( null === $intent || 'rest' !== $intent->source() ) {
			return;
		}
		if ( $intent->has_schedule() ) {
			$this->save_effective_date_fields( $post_id, $intent );
		}
		$this->save_versioning( $post_id );
	}

	/**
	 * Save FAQ settings
	 *
	 * @param int $post_id Post ID.
	 */
	private function save_faq_settings( int $post_id ): void {
		// Verify this handler's own form nonce (defence in depth — do_save_meta()
		// also checks it before dispatching), so input origin is validated in-scope.
		if ( ! isset( $_POST['dpma_faq_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dpma_faq_meta_nonce'] ) ), 'dpma_save_faq_meta' ) ) {
			return;
		}
		// Note: Question/answer now use post_title/post_content, not meta fields.

		// Each value is written only when its field was posted, so a
		// save that does not carry the Source Document box never resets an
		// order or source written elsewhere (an importer, a REST write).
		if ( isset( $_POST['dpma_faq_order'] ) ) {
			update_post_meta( $post_id, 'dpma_faq_order', min( 9999, absint( wp_unslash( $_POST['dpma_faq_order'] ) ) ) );
		}

		// Privacy + audience are NOT taken from POST — they're derived from
		// the FAQ's linked source document. Submitting either field directly
		// has no effect (no UI exposes them anymore). See
		// {@see sync_faq_visibility_from_source()}.

		if ( isset( $_POST['_dpma_faq_source_document_id'] ) ) {
			$source_id = absint( wp_unslash( $_POST['_dpma_faq_source_document_id'] ) );

			// F24-04 — the FAQ inherits the source's confidentiality and audience, so
			// the posted id must be a document this user may pick. Unlinking (0) and
			// re-posting the stored link (the picker keeps a link the user cannot see)
			// are not new links and stay allowed.
			if ( $this->user_can_link_faq_source( $post_id, $source_id ) ) {
				update_post_meta( $post_id, '_dpma_faq_source_document_id', $source_id );
			}
		}

		// Privacy + audience follow the link write itself: it queues this FAQ
		// ({@see queue_visibility_mirror()}) and the re-derivation runs once
		// the save has finished ({@see mirror_visibility_after_insert()}).
	}

	/**
	 * `added_post_meta` / `updated_post_meta` / `deleted_post_meta` listener —
	 * queues a post whose derived visibility the write may have changed:
	 * a FAQ whose source link changed, or a document whose governance meta
	 * changed. Every writer reaches it (editor, REST, importer, WP-CLI, any
	 * other code that writes post meta), so none has to remember to ask for
	 * the re-derivation.
	 *
	 * Queued, not run: a save writes several keys, and the acknowledgement
	 * settings the side effects read are written after the governance fields.
	 * Writes made by the re-derivation itself are not queued.
	 *
	 * @param int|int[] $meta_id   Meta ID(s) (unused).
	 * @param int       $object_id Post ID.
	 * @param string    $meta_key  Meta key.
	 */
	public function queue_visibility_mirror( $meta_id, $object_id, $meta_key ): void {
		unset( $meta_id );
		$post_id = (int) $object_id;
		if ( $post_id <= 0 || isset( $this->mirroring_visibility[ $post_id ] ) ) {
			return;
		}

		if ( '_dpma_faq_source_document_id' === $meta_key ) {
			$post_type = $this->faq_cpt;
		} elseif ( in_array( $meta_key, self::GOVERNANCE_META_KEYS, true ) ) {
			$post_type = $this->document_cpt;
		} else {
			return;
		}

		if ( get_post_type( $post_id ) !== $post_type ) {
			return;
		}

		if ( $post_type === $this->faq_cpt ) {
			$this->pending_visibility_mirror[ $post_id ] = true;
		} else {
			// A document records WHICH governance key changed, so the side effects
			// can skip the work a key cannot call for (F-S45-03). The key comes from
			// the meta write itself, never from the caller, so no writer can forget
			// it. A document already queued with no key information stays that way.
			$queued = $this->pending_visibility_mirror[ $post_id ] ?? array();
			if ( true !== $queued ) {
				$queued[ (string) $meta_key ]                = true;
				$this->pending_visibility_mirror[ $post_id ] = $queued;
			}
		}

		// F-S47-02 - the drain has already run, so nothing will pick this up: a
		// governance write that landed after it would leave the linked FAQs on the
		// document's previous (possibly wider) visibility. Mirror it now. The drain
		// itself stays where it is: the shutdown callbacks ahead of it send mail that
		// reads the state before the tightening.
		if ( $this->visibility_mirror_drained ) {
			$this->mirror_visibility( $post_id );
		}
	}

	/**
	 * `set_object_terms` listener — a document's audience is stored as terms
	 * (D-8), so a change of them queues the same re-derivation as a change of
	 * its `dpma_audience` meta. FAQ re-mirroring then follows the record
	 * itself rather than the shadow meta row written beside it.
	 *
	 * @param int    $object_id  Object ID.
	 * @param array  $terms      Terms passed in (unused).
	 * @param array  $tt_ids     Term taxonomy IDs now set.
	 * @param string $taxonomy   Taxonomy.
	 * @param bool   $append     Whether the terms were appended (unused).
	 * @param array  $old_tt_ids Term taxonomy IDs before the write.
	 */
	public function queue_visibility_mirror_on_terms( $object_id, $terms = array(), $tt_ids = array(), $taxonomy = '', $append = false, $old_tt_ids = array() ): void {
		unset( $terms, $append );
		if ( Audience_Store::TAXONOMY !== $taxonomy ) {
			return;
		}
		$now    = array_map( 'intval', (array) $tt_ids );
		$before = array_map( 'intval', (array) $old_tt_ids );
		sort( $now );
		sort( $before );
		if ( $now === $before ) {
			return;
		}
		$this->queue_visibility_mirror( 0, $object_id, Audience_Store::META_KEY );
	}

	/**
	 * `deleted_term_relationships` listener — a document whose audience terms
	 * were cleared (missing state, hidden) re-derives too, so its linked FAQs
	 * follow it into missing state.
	 *
	 * @param int    $object_id Object ID.
	 * @param array  $tt_ids    Term taxonomy IDs removed.
	 * @param string $taxonomy  Taxonomy.
	 */
	public function queue_visibility_mirror_on_cleared_terms( $object_id, $tt_ids = array(), $taxonomy = '' ): void {
		if ( Audience_Store::TAXONOMY !== $taxonomy || array() === (array) $tt_ids ) {
			return;
		}
		$this->queue_visibility_mirror( 0, $object_id, Audience_Store::META_KEY );
	}

	/**
	 * `wp_after_insert_post` listener (priority 20) — runs a post's queued
	 * re-derivation once its insert or update has finished: after `save_post`
	 * (where the editor forms write their meta) and, for a REST write, after
	 * core has stored the request's meta. Every FAQ save also re-derives, so a
	 * plain re-save repairs a FAQ whose mirror drifted.
	 *
	 * F-S53-02 — a document's first insert ($update false) skips only the
	 * linked-FAQ sweep: no FAQ can name a post that did not exist until now, so
	 * the sweep's query cannot match. A write after the insert queues the
	 * document again and that run sweeps as usual.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @param bool     $update  Whether this is an update of an existing post (true when not passed).
	 */
	public function mirror_visibility_after_insert( int $post_id, \WP_Post $post, bool $update = true ): void {
		if ( $post->post_type === $this->faq_cpt && ! ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) ) {
			$this->pending_visibility_mirror[ $post_id ] = true;
		}
		if ( isset( $this->pending_visibility_mirror[ $post_id ] ) ) {
			$this->mirror_visibility( $post_id, ! $update );
		}
	}

	/**
	 * `shutdown` listener — drains what out-of-band writers queued (meta
	 * written after the post's insert, such as an importer row or an AI
	 * draft's link), once per post. Writes made after it has run are mirrored
	 * at once ({@see queue_visibility_mirror()}).
	 */
	public function flush_visibility_mirror(): void {
		while ( array() !== $this->pending_visibility_mirror ) {
			$this->mirror_visibility( (int) array_key_first( $this->pending_visibility_mirror ) );
		}
		$this->visibility_mirror_drained = true;
	}

	/**
	 * Re-derive one queued post now and take it off the queue: a FAQ
	 * re-mirrors its source document, a document runs its governance side
	 * effects (which propagate to its linked FAQs). A post deleted since it
	 * was queued, and a document still an auto-draft, are skipped.
	 *
	 * @param int  $post_id      Post ID.
	 * @param bool $first_insert Whether this runs at the post's first insert (a document then skips the linked-FAQ sweep).
	 */
	private function mirror_visibility( int $post_id, bool $first_insert = false ): void {
		// The keys the queued writes changed (true: unknown, run everything).
		$queued = $this->pending_visibility_mirror[ $post_id ] ?? true;
		unset( $this->pending_visibility_mirror[ $post_id ] );
		if ( isset( $this->mirroring_visibility[ $post_id ] ) ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! ( $post instanceof \WP_Post ) ) {
			return;
		}

		if ( $post->post_type === $this->faq_cpt ) {
			$this->mirroring_visibility[ $post_id ] = true;
			try {
				$this->sync_faq_visibility_from_source( $post_id, (int) get_post_meta( $post_id, '_dpma_faq_source_document_id', true ) );
			} finally {
				unset( $this->mirroring_visibility[ $post_id ] );
			}
		} elseif ( $post->post_type === $this->document_cpt && 'auto-draft' !== $post->post_status ) {
			$this->run_queued_governance_side_effects( $post_id, is_array( $queued ) ? array_map( 'strval', array_keys( $queued ) ) : null, $first_insert );
		}
	}

	/**
	 * Mirror privacy (confidentiality) + audience from the linked source
	 * document onto an FAQ post. A FAQ without a source document (none linked,
	 * or the linked post is gone) is private: only the users who can edit it
	 * see it, as the "linked to no document" rule (D-7) says.
	 *
	 * Called from {@see mirror_visibility()} on the FAQ side (the FAQ's link
	 * changed, or the FAQ was saved) and from
	 * {@see propagate_visibility_to_linked_faqs()} on the document side, so
	 * the cache stays correct whichever surface the operator just edited.
	 *
	 * @param int $faq_id        FAQ post id.
	 * @param int $source_doc_id Source document id (0 → no source).
	 */
	public function sync_faq_visibility_from_source( int $faq_id, int $source_doc_id ): void {
		if ( $source_doc_id <= 0 ) {
			$this->make_faq_private( $faq_id, $source_doc_id );
			return;
		}

		$source = get_post( $source_doc_id );
		if ( ! ( $source instanceof \WP_Post ) || $source->post_type !== $this->document_cpt ) {
			$this->make_faq_private( $faq_id, $source_doc_id );
			return;
		}

		// Mirror the source document's confidentiality + audience onto the
		// FAQ. The visibility filter SQL JOIN reads `dpma_confidentiality`
		// so the FAQ inherits the same gate without a per-row PHP fallback
		// in the WHERE clause.
		$source_confidentiality = (string) get_post_meta( $source_doc_id, 'dpma_confidentiality', true );

		if ( '' === $source_confidentiality ) {
			delete_post_meta( $faq_id, 'dpma_confidentiality' );
		} else {
			update_post_meta( $faq_id, 'dpma_confidentiality', $source_confidentiality );
		}
		// D-8 (OOS-D8P3-1) — the audience STATE is copied as stored: the roles
		// (one since deleted from the site included), the unrestricted state, or
		// missing state, which stays missing (hidden). Re-validating the roles
		// here dropped a deleted role, so a document restricted to it alone gave
		// an open FAQ. Empty entries are dropped as the gate drops them, so the
		// listing SQL and user_can_view() still read the FAQ identically.
		//
		// The level is already written, so a copy that fails would leave the new
		// level beside the FAQ's old audience, which can be the wider of the two.
		// Fail closed instead: the FAQ is made private and the failure logged.
		$copied = Audience_Store::copy_state( $source_doc_id, $faq_id );
		if ( is_wp_error( $copied ) ) {
			$this->make_faq_private( $faq_id, $source_doc_id, $copied );
		}
	}

	/**
	 * Store a FAQ as private (D-7): visible only to the users who can edit it.
	 * For a FAQ with no source document, and the fail-closed answer when its
	 * source's audience could not be copied onto it.
	 *
	 * An empty audience list is the unrestricted state and an empty level is
	 * Unclassified, which together admit every signed-in user, so neither is
	 * what "private" is written as. The level is always closed to Restricted
	 * and the audience is cleared to missing state (hidden); the level is what
	 * keeps it closed if ensure_state() later turns that missing state into `any`.
	 *
	 * A failure, the cause that brought the FAQ here or one writing it private,
	 * is logged: the FAQ is then private or as private as the store let it be.
	 *
	 * @param int            $faq_id        FAQ post id.
	 * @param int            $source_doc_id Source document id (0: none).
	 * @param \WP_Error|null $cause         Why the source's audience could not be copied, if that is why.
	 */
	private function make_faq_private( int $faq_id, int $source_doc_id, ?\WP_Error $cause = null ): void {
		update_post_meta( $faq_id, 'dpma_confidentiality', 'restricted' );
		$result = Audience_Store::clear_to_missing( $faq_id );

		$failure = $cause ?? ( is_wp_error( $result ) ? $result : null );
		if ( null !== $failure ) {
			Event_Log::warning(
				'faq_visibility_sync_failed',
				array(
					'faq_id'    => $faq_id,
					'source_id' => $source_doc_id,
					'code'      => $failure->get_error_code(),
				)
			);
		}
	}

	/**
	 * Listener wired to the `dpma_document_visibility_updated` action.
	 * Re-runs propagation for every FAQ linked to the source doc. Public so
	 * other plugins / tests can call directly if they need to.
	 *
	 * @param int $document_id Source document id.
	 */
	public function on_document_visibility_updated( int $document_id ): void {
		$this->propagate_visibility_to_linked_faqs( $document_id );
	}

	/**
	 * After a document is saved, push the updated privacy + audience to every
	 * FAQ that links to it via `_dpma_faq_source_document_id`. Keeps inherited
	 * state on FAQs accurate without requiring the operator to re-save each
	 * FAQ individually.
	 *
	 * Walks the linked FAQs in pages of 200, so the memory per query stays
	 * bounded while no FAQ is skipped however many a document has.
	 *
	 * @param int $document_id Source document id.
	 */
	private function propagate_visibility_to_linked_faqs( int $document_id ): void {
		// F24-06 — every linked FAQ, in pages. A single capped fetch left FAQ #201
		// onward with the old confidentiality and audience after a document was
		// tightened, so a FAQ could stay Public after its source became Confidential.
		// The pages are keyed on the FAQ's source-document meta, which the sync below
		// does not change, and ordered by ID so the paging is stable.
		$batch_size = 200;
		$page       = 1;

		// The caller's term-count deferral, once this method has read it: an importer
		// batches its inserts inside one, and
		// wp_defer_term_counting( false ) would flush and end that batching for the
		// rest of the request. Only a deferral this method began is released.
		$was_deferred = null;

		try {
			do {
				$linked = get_posts(
					array(
						'post_type'              => $this->faq_cpt,
						'dpma_apply_visibility'  => false, // System query: propagation covers every linked FAQ.
						'posts_per_page'         => $batch_size,
						'paged'                  => $page,
						'orderby'                => 'ID',
						'order'                  => 'ASC',
						'post_status'            => 'any',
						'no_found_rows'          => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
						'fields'                 => 'ids',
						// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- bounded by post_count of linked FAQs; admin-side propagation.
						'meta_query'             => array(
							array(
								'key'   => '_dpma_faq_source_document_id',
								'value' => (string) $document_id,
							),
						),
					)
				);

				// The sync reads, and conditionally writes, each FAQ's meta. Load the page's
				// meta in one query so update_post_meta() compares against a primed value
				// (and skips no-op writes) instead of lazy-loading per FAQ.
				if ( $linked ) {
					// `fields => ids` loads no post rows, and the sync's post-type check
					// would read one per FAQ. Prime the rows only; meta and terms have
					// their own batched primes below.
					_prime_post_caches( $linked, false, false );
					update_meta_cache( 'post', $linked );
					// The audience each FAQ's write compares against is terms (D-8),
					// which no meta prime loads.
					Audience_Store::prime( $linked );

					// One term count per touched term for the whole propagation, not per
					// FAQ or per page: defer on the first page that has FAQs (a document
					// with none opens nothing), and release in the `finally` below.
					if ( null === $was_deferred ) {
						$was_deferred = (bool) wp_defer_term_counting();
						wp_defer_term_counting( true );
					}
				}

				foreach ( $linked as $faq_id ) {
					$this->sync_faq_visibility_from_source( (int) $faq_id, $document_id );
				}

				$fetched = count( $linked );
				++$page;
			} while ( $fetched === $batch_size );
		} finally {
			if ( false === $was_deferred ) {
				wp_defer_term_counting( false );
			}
		}
	}

	/**
	 * Governance post-meta keys (the block-editor Governance panel and the
	 * classic governance fieldset write them; so do importers). A change to any
	 * of these on a document queues {@see run_queued_governance_side_effects()}
	 * ({@see queue_visibility_mirror()}).
	 */
	private const GOVERNANCE_META_KEYS = array(
		'dpma_confidentiality',
		'dpma_audience',
		'dpma_document_owner',
		'dpma_review_cycle',
		'dpma_next_review_date',
		'dpma_document_status',
		'dpma_risk_rating',
		'dpma_superseded_date',
		'dpma_superseded_by',
	);

	/**
	 * The governance keys a linked FAQ mirrors from its source document
	 * ({@see sync_faq_visibility_from_source()}). Only a change to one of these
	 * sends the document's side effects to its linked FAQs.
	 */
	private const FAQ_MIRRORED_KEYS = array(
		'dpma_confidentiality',
		'dpma_audience',
	);

	/**
	 * Save document settings from the classic metabox POST.
	 *
	 * Field-presence driven (R-03). The governance fields are written only when
	 * the classic governance box that holds them was posted (the
	 * `dpma_governance_settings_fields` / `dpma_governance_compliance_fields`
	 * marker per box — classic editor), and Effective From only when the save's
	 * Version Intent carries its schedule part (the "Effective date &
	 * scheduling" box was posted — Version_Intent::from_post()). The block
	 * editor's metabox request carries neither governance field nor marker —
	 * those fields are saved by the Governance sidebar panel over REST — so
	 * reading their absence as "cleared" would wipe what the panel just saved.
	 * Inside a posted fieldset the classic semantics are unchanged: an
	 * unticked audience is a deliberate empty audience, and so on.
	 *
	 * @param int $post_id Post ID.
	 */
	private function save_document_settings( int $post_id ): void {
		// Verify this handler's own form nonce (defence in depth — do_save_meta()
		// also checks it before dispatching), so input origin is validated in-scope.
		if ( ! isset( $_POST['dpma_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dpma_meta_nonce'] ) ), 'dpma_save_meta' ) ) {
			return;
		}

		// F-S30-03 — one marker per box, so removing one box cannot reset the
		// other's fields.
		if ( isset( $_POST['dpma_governance_settings_fields'] ) ) {
			$this->save_governance_settings_fields( $post_id );
		}
		if ( isset( $_POST['dpma_governance_compliance_fields'] ) ) {
			$this->save_governance_compliance_fields( $post_id );
		}

		// FREE-L11 — the effective date is the schedule part of this save's
		// Version Intent, present only when the box rendered it.
		$intent = Version_Intent::for_post( $post_id );
		if ( null !== $intent && $intent->has_schedule() ) {
			$this->save_effective_date_fields( $post_id, $intent );
		}

		// The classic Related documents box. Field-presence driven
		// like the fieldsets above, so the block editor's metabox request (which
		// does not carry the box) never clears the list its panel saved over
		// REST. Related_Documents::set_ids() validates every ID and re-checks the
		// user's edit capabilities.
		if ( isset( $_POST['dpma_related_documents_fields'] ) ) {
			$related = isset( $_POST['dpma_related_documents'] ) && is_array( $_POST['dpma_related_documents'] )
				? array_map( 'absint', wp_unslash( $_POST['dpma_related_documents'] ) )
				: array();
			Related_Documents::set_ids( $post_id, $related );
		}
	}

	/**
	 * Save the classic Document Settings box: Portal order, confidentiality,
	 * audience and owner. Caller has checked the box's marker is present.
	 *
	 * F-S31-03: every key is authorised on its own through
	 * `current_user_can( 'edit_post_meta', $post_id, $key )`, which map_meta_cap
	 * resolves to edit_post plus the key's auth_callback,
	 * {@see authorize_meta_write()} — the rule the Governance panel's REST write
	 * already meets. The marker is attacker-supplied, so it proves nothing about
	 * who may write. Each write names its key literally (the privacy inventory
	 * reads them), and GovernanceSaveFieldPresenceTest holds every write here and
	 * in {@see save_governance_compliance_fields()} to that check and to exactly
	 * {@see GOVERNANCE_META_KEYS}.
	 *
	 * @param int $post_id Post ID.
	 */
	private function save_governance_settings_fields( int $post_id ): void {
		// Verify this handler's own form nonce (defence in depth — do_save_meta()
		// also checks it before dispatching), so input origin is validated in-scope.
		if ( ! isset( $_POST['dpma_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dpma_meta_nonce'] ) ), 'dpma_save_meta' ) ) {
			return;
		}
		// Portal order — stored as menu_order on the post row so get_posts()
		// orderby=menu_order works without a meta join. The type supports
		// page-attributes, so core's REST API writes menu_order for anyone who may
		// edit the post; the classic box asks the same, per post (`edit_post`),
		// so the two surfaces cannot disagree about who may set it.
		//
		// F24-05 — wp_update_post() re-fires wp_insert_post_data, save_post and
		// wp_after_insert_post inside this save, so versioning, moderation and every
		// other save listener would run a second, nested time before the hold decision.
		// Every classic governance save posts this field, nearly always unchanged,
		// so write only when the order really differs from the row.
		if ( isset( $_POST['dpma_menu_order'] ) && current_user_can( 'edit_post', $post_id ) ) {
			$new_menu_order = absint( wp_unslash( $_POST['dpma_menu_order'] ) );
			$current_post   = get_post( $post_id );

			if ( ! ( $current_post instanceof \WP_Post ) || (int) $current_post->menu_order !== $new_menu_order ) {
				wp_update_post(
					array(
						'ID'         => $post_id,
						'menu_order' => $new_menu_order,
					)
				);
			}
		}

		if ( current_user_can( 'edit_post_meta', $post_id, 'dpma_confidentiality' ) ) {
			$valid_classifications = array( 'public', 'internal', 'confidential', 'restricted' );
			$confidentiality       = isset( $_POST['dpma_confidentiality'] ) ? sanitize_key( wp_unslash( $_POST['dpma_confidentiality'] ) ) : '';
			if ( ! in_array( $confidentiality, $valid_classifications, true ) ) {
				$confidentiality = '';
			}
			update_post_meta( $post_id, 'dpma_confidentiality', $confidentiality );
		}

		// `dpma_confidentiality` is the single source of truth for the
		// privacy gate. The legacy denormalised `dpma_publicly_visible`
		// cache has been retired — visibility queries now JOIN on the
		// confidentiality key directly.

		// F6-03 — through the shared list sanitizer, not array_map(). The old
		// call sanitised values only, so array KEYS reached post meta untouched,
		// and no slug was ever checked against a real role — in the field that
		// drives the visibility/audience gate.
		// The array_map( 'sanitize_key' ) is not redundant with the call that
		// follows: PHPCS cannot trace sanitisation through a custom function, so
		// without a builtin here the line reads as an unsanitised superglobal.
		// Satisfying the sniff with a real sanitizer beats suppressing it — and
		// sanitize_key() is the right first pass for role slugs anyway.
		// sanitize_role_list() then does what array_map cannot: discard keys and
		// validate each slug against a registered role.
		// J8 — a role the document already lists stays listed when the box posts
		// it back (the box shows it as a deleted role), so a document restricted
		// to a role since deleted stays restricted instead of opening. The store
		// writes whichever record is current (D-8) and keeps it as given.
		if ( current_user_can( 'edit_post_meta', $post_id, 'dpma_audience' ) ) {
			$audience_raw = isset( $_POST['dpma_audience'] )
				? array_map( 'sanitize_key', wp_unslash( (array) $_POST['dpma_audience'] ) )
				: array();
			$saved = Audience_Store::save( $post_id, Audience::keep_listed_roles( Audience::sanitize_role_list( $audience_raw ), $audience_raw, Audience_Store::editable( $post_id ) ) );
			if ( is_wp_error( $saved ) ) {
				// F-S42-04 — the store refused the list; an audience that is not saved
				// is not silent. Logged, and told to the editor on the screen the save
				// returns to ({@see maybe_show_comprehension_notice()}).
				Event_Log::warning(
					'audience_save_failed',
					array(
						'post_id' => $post_id,
						'code'    => $saved->get_error_code(),
					)
				);
				Redirect_Notice::queue( self::audience_notice_screen( $post_id ), 'audience_not_saved' );
			}
		}

		// C-01 / F23-02 — the owner decides who approves this document's changes,
		// so a user whose changes are held may not change it on a governed
		// document. Their other fields save; the owner keeps its stored value and
		// they are told why.
		//
		// F-S42-06 — the control is rendered only when owner titles are configured,
		// so an absent field is not "clear" (R-03): without it nothing is written
		// and no notice is raised. A posted value the stored one already equals is
		// not written either; the sanitizer allow-lists the titles, and a stored
		// title since removed from the settings must not be blanked by a save that
		// did not change it.
		if ( isset( $_POST['dpma_document_owner'] ) ) {
			$owner  = sanitize_text_field( wp_unslash( $_POST['dpma_document_owner'] ) );
			$stored = (string) get_post_meta( $post_id, 'dpma_document_owner', true );
			if ( current_user_can( 'edit_post_meta', $post_id, 'dpma_document_owner' ) ) {
				if ( $stored !== $owner ) {
					update_post_meta( $post_id, 'dpma_document_owner', $owner );
				}
			} elseif ( $stored !== $owner ) {
				set_transient( 'dpma_owner_locked_' . get_current_user_id(), $post_id, 5 * MINUTE_IN_SECONDS );
			}
		}
	}

	/**
	 * Save the classic Compliance & Status box: review cycle and date, status,
	 * risk rating and the superseded fields. Caller has checked the box's marker
	 * is present. Authorised key by key like {@see save_governance_settings_fields()}.
	 *
	 * @param int $post_id Post ID.
	 */
	private function save_governance_compliance_fields( int $post_id ): void {
		// Verify this handler's own form nonce (defence in depth — do_save_meta()
		// also checks it before dispatching), so input origin is validated in-scope.
		if ( ! isset( $_POST['dpma_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dpma_meta_nonce'] ) ), 'dpma_save_meta' ) ) {
			return;
		}

		if ( current_user_can( 'edit_post_meta', $post_id, 'dpma_review_cycle' ) ) {
			// F-S42-07 — the stored bounds (1..3650, default 365), not absint(), which
			// turns a negative into a valid period.
			$review_cycle = $this->sanitize_meta_review_cycle( isset( $_POST['dpma_review_cycle'] ) ? intval( wp_unslash( $_POST['dpma_review_cycle'] ) ) : 0 );
			update_post_meta( $post_id, 'dpma_review_cycle', $review_cycle );
		}

		if ( current_user_can( 'edit_post_meta', $post_id, 'dpma_next_review_date' ) ) {
			$next_review = isset( $_POST['dpma_next_review_date'] ) ? sanitize_text_field( wp_unslash( $_POST['dpma_next_review_date'] ) ) : '';
			update_post_meta( $post_id, 'dpma_next_review_date', $next_review );
		}

		// The posted status also decides whether the superseded fields are
		// posted at all, so it is read whether or not this user may store it.
		$document_status = isset( $_POST['dpma_document_status'] ) ? sanitize_text_field( wp_unslash( $_POST['dpma_document_status'] ) ) : 'active';
		$valid_statuses  = array( 'active', 'superseded', 'archived' );
		$document_status = in_array( $document_status, $valid_statuses, true ) ? $document_status : 'active';
		if ( current_user_can( 'edit_post_meta', $post_id, 'dpma_document_status' ) ) {
			update_post_meta( $post_id, 'dpma_document_status', $document_status );
		}

		// G10 — risk rating.
		if ( current_user_can( 'edit_post_meta', $post_id, 'dpma_risk_rating' ) ) {
			$risk_rating        = isset( $_POST['dpma_risk_rating'] ) ? sanitize_key( wp_unslash( $_POST['dpma_risk_rating'] ) ) : '';
			$valid_risk_ratings = array( '', 'low', 'medium', 'high', 'critical' );
			$risk_rating        = in_array( $risk_rating, $valid_risk_ratings, true ) ? $risk_rating : '';
			update_post_meta( $post_id, 'dpma_risk_rating', $risk_rating );
		}

		if ( 'superseded' === $document_status ) {
			if ( current_user_can( 'edit_post_meta', $post_id, 'dpma_superseded_date' ) ) {
				$superseded_date = isset( $_POST['dpma_superseded_date'] ) ? sanitize_text_field( wp_unslash( $_POST['dpma_superseded_date'] ) ) : '';
				update_post_meta( $post_id, 'dpma_superseded_date', $superseded_date );
			}

			if ( current_user_can( 'edit_post_meta', $post_id, 'dpma_superseded_by' ) ) {
				$superseded_by = isset( $_POST['dpma_superseded_by'] ) ? absint( wp_unslash( $_POST['dpma_superseded_by'] ) ) : 0;
				// F-S42-07 — a document is not superseded by itself; run_governance_side_effects()
				// holds the same rule for the writers that do not come through this box.
				$superseded_by = $superseded_by === $post_id ? 0 : $superseded_by;
				update_post_meta( $post_id, 'dpma_superseded_by', $superseded_by );
			}
		}

		// Superseded cleanup, audience coherence and FAQ visibility
		// propagation follow from the writes above: they queued this document,
		// and the side effects run once the whole save (acknowledgement
		// settings included) has finished. See queue_visibility_mirror().
	}

	/**
	 * Save the effective date of this save's Version Intent (its schedule
	 * part). Caller has checked the schedule part was rendered.
	 *
	 * The schedule checkbox is read by Versioning::maybe_schedule_pending_version()
	 * (save_post priority 9), which may pin the live date through the
	 * `dpma_save_effective_from` filter before this runs.
	 *
	 * @param int            $post_id Post ID.
	 * @param Version_Intent $intent  This save's Version Intent.
	 */
	private function save_effective_date_fields( int $post_id, Version_Intent $intent ): void {
		// F-S31-03 — the same per-key rule as the governance fieldset and REST.
		if ( ! current_user_can( 'edit_post_meta', $post_id, 'dpma_effective_from' ) ) {
			return;
		}
		$effective_from = $intent->effective_from();
		// Versioning pins the live date here when a future version is being
		// scheduled this request, so the meta save doesn't hide the live document
		// behind the future effective date (replaces the former $_POST mutation).
		$effective_from = (string) apply_filters( 'dpma_save_effective_from', $effective_from, $post_id );
		update_post_meta( $post_id, 'dpma_effective_from', $effective_from );
	}

	/**
	 * Server-side consequences of a governance change. They follow the change
	 * itself: any write of a governance key on a document queues them
	 * ({@see queue_visibility_mirror()}), and they run once per document when
	 * its save finishes or at shutdown ({@see mirror_visibility()}) — the
	 * classic fieldset, the Governance panel's REST write, an importer and any
	 * other out-of-band write alike.
	 *
	 *   1. A document that is not Superseded carries no superseded date / link,
	 *      and none names itself as the document that supersedes it.
	 *   2. Acknowledgement-audience coherence (the R2 default fallback) —
	 *      {@see sync_ack_audience()}. Runs before step 3 so linked FAQs are
	 *      synced after it.
	 *   3. `dpma_document_visibility_updated` — propagates confidentiality and
	 *      audience to every linked FAQ.
	 *
	 * Reads stored meta only (no $_POST) and never calls wp_update_post(), so
	 * it is safe from a REST context and cannot re-enter save_post. Idempotent.
	 * It fires `dpma_document_visibility_updated` itself; do not fire that by
	 * hand. Takes the document off the queue and guards against re-entry.
	 *
	 * @param int           $post_id      Document ID.
	 * @param string[]|null $changed      Governance keys the queued writes changed; null when not known (every key).
	 * @param bool          $first_insert Whether this runs at the document's first insert.
	 * @return void
	 */
	private function run_queued_governance_side_effects( int $post_id, ?array $changed, bool $first_insert = false ): void {
		unset( $this->pending_visibility_mirror[ $post_id ] );
		if ( isset( $this->mirroring_visibility[ $post_id ] ) ) {
			return;
		}
		$this->mirroring_visibility[ $post_id ] = true;
		try {
			$this->run_governance_side_effects( $post_id, $changed, $first_insert );
		} finally {
			unset( $this->mirroring_visibility[ $post_id ] );
		}
	}

	/**
	 * The governance side effects themselves; see
	 * {@see run_queued_governance_side_effects()}.
	 *
	 * What a FAQ mirrors is the source document's confidentiality and audience
	 * and nothing else, so the linked-FAQ sweep (`dpma_document_visibility_updated`)
	 * runs only when one of those changed. The acknowledgement sync below writes
	 * only the acknowledgement roles, which no FAQ mirrors, so it never decides
	 * the sweep. `dpma_required_audience_changed` is fired for every governance
	 * change: its listener flushes the KPI caches, and the overdue and overview
	 * counters depend on the review date, risk and status.
	 *
	 * At a document's first insert the sweep is skipped (F-S53-02): its query is
	 * for FAQs naming this document, and none can name a post created just now.
	 * Only that run is skipped; any later run for the document sweeps.
	 *
	 * @param int           $post_id      Document ID.
	 * @param string[]|null $changed      Governance keys that changed; null runs everything.
	 * @param bool          $first_insert Whether this runs at the document's first insert.
	 */
	private function run_governance_side_effects( int $post_id, ?array $changed = null, bool $first_insert = false ): void {
		$mirrored_changed = ! $first_insert && ( null === $changed || array() !== array_intersect( $changed, self::FAQ_MIRRORED_KEYS ) );

		if ( 'superseded' !== (string) get_post_meta( $post_id, 'dpma_document_status', true ) ) {
			delete_post_meta( $post_id, 'dpma_superseded_date' );
			delete_post_meta( $post_id, 'dpma_superseded_by' );
		} elseif ( (int) get_post_meta( $post_id, 'dpma_superseded_by', true ) === $post_id ) {
			// F-S42-07 — a document is not superseded by itself. The registered meta
			// sanitizer is given no post id, so the rule is held here, where every
			// writer (classic, REST, import) arrives.
			delete_post_meta( $post_id, 'dpma_superseded_by' );
		}

		$this->sync_ack_audience( $post_id );

		// Propagate privacy + audience to every FAQ linked back to this
		// document via the action hook. This is its only firing, and the
		// listener handles propagation.
		if ( $mirrored_changed ) {
			do_action( 'dpma_document_visibility_updated', $post_id );
		}

		/**
		 * Fires when who must acknowledge a document may have changed.
		 *
		 * Free fires it after a governance change (audience, status); its
		 * listeners flush the cached acknowledgement numbers.
		 *
		 * @since 1.0.0
		 *
		 * @param int $post_id Document ID (0 when not known).
		 */
		do_action( 'dpma_required_audience_changed', $post_id );
	}

	/**
	 * Seed a brand-new document with the site's default confidentiality level.
	 *
	 * The classic Document Settings box pre-selected
	 * `dpma_default_confidentiality_level` for a document with no level, so a
	 * new document saved through it was classified by default. The block
	 * editor's Governance panel shows the stored value as it is, so the
	 * default is stored once, when the document is created — before either
	 * editor renders — rather than by dirtying the editor on load.
	 *
	 * P-S8-02 — the rule belongs to the first insert of a document, not to the
	 * editors' auto-draft step: a document created any other way (an importer,
	 * WP-CLI, a REST client creating a draft) starts at the same level.
	 * A writer that supplies its own level (an import cell, `meta_input`) keeps
	 * it — only a document with no level yet is seeded — and a later write
	 * overrides the default as it would any value.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post object.
	 * @param bool     $update  Whether this is an update of an existing post.
	 */
	public function seed_new_document_defaults( int $post_id, \WP_Post $post, bool $update ): void {
		if ( $update || $post->post_type !== $this->document_cpt ) {
			return;
		}
		if ( '' === (string) get_post_meta( $post_id, 'dpma_confidentiality', true ) ) {
			$default_level = (string) get_option( 'dpma_default_confidentiality_level', 'restricted' );
			if ( in_array( $default_level, array( 'public', 'internal', 'confidential', 'restricted' ), true ) ) {
				update_post_meta( $post_id, 'dpma_confidentiality', $default_level );
			}
		}

		// FREE-H3 / D-4 — the Default Target Audience, by the same rule: a
		// Restricted or Confidential document with no Target Audience is visible
		// to its editors only, so a new document (the File Import's drafts
		// included, which are inserted through here) starts visible to the roles
		// the site chose. A writer that supplies its own audience keeps it; the
		// REST API writes its meta after this insert and overrides the seed.
		$default_audience = get_option( 'dpma_default_target_audience', array() );
		if ( is_array( $default_audience ) && array() !== $default_audience && array() === Audience_Store::editable( $post_id ) ) {
			$roles = Audience::sanitize_role_list( array_map( 'sanitize_text_field', $default_audience ) );
			if ( array() !== $roles ) {
				$seeded = Audience_Store::save( $post_id, $roles );
				if ( is_wp_error( $seeded ) ) {
					Event_Log::warning(
						'audience_seed_failed',
						array(
							'post_id' => $post_id,
							'code'    => $seeded->get_error_code(),
						)
					);
				}
			}
		}
	}

	/**
	 * Save acknowledgement *content* settings (intro + statement text).
	 *
	 * F-UXR-02 Stage 2b: the acknowledgement GOVERNANCE metas — target roles,
	 * target user lists, renewal days, and expiry type/date/schedule — are no
	 * longer saved here. They are REST-registered post meta owned by the editor
	 * sidebar "Acknowledgement" panel, written on the block-editor REST save
	 * (request A). Posting them from this classic metabox (request B) would race
	 * that REST save and clobber the sidebar's values. This helper persists the
	 * requirement itself (F-S57-04, {@see save_ack_required()}) and the authoring
	 * content (intro + statement text), each only when the box posted its
	 * presence marker. The block editor renders no such box. The R2
	 * default-audience fallback that used to live here runs in
	 * {@see sync_ack_audience()}, which fires on BOTH save paths (the FR-F1
	 * audience union that sat beside it is retired, FREE-H3 D-3).
	 *
	 * @param int $post_id Post ID.
	 */
	private function save_acknowledgement_settings( int $post_id ): void {
		// Verify this handler's own form nonce (defence in depth — do_save_meta()
		// also checks it before dispatching), so input origin is validated in-scope.
		if ( ! isset( $_POST['dpma_meta_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dpma_meta_nonce'] ) ), 'dpma_save_meta' ) ) {
			return;
		}
		// F-S57-04 — the box's requirement checkbox. Its marker is its own, so a
		// form without the control never reads the missing checkbox as "off".
		if ( isset( $_POST['dpma_ack_required_field'] ) ) {
			$this->save_ack_required( $post_id, isset( $_POST['dpma_ack_required'] ) );
		}

		// Every other governance meta is REST-owned (editor sidebar
		// "Acknowledgement" panel). This metabox POST saves only the authoring
		// content below.

		// F-S31-02 — field-presence driven (R-03), like the governance, effective
		// date and related-documents writers. The box is registered only while the
		// acknowledgement system is on, so a save without it (system off, box
		// removed or hidden) posts neither field; reading that absence as "cleared"
		// erased the authored text. Inside a posted box an empty field is still a
		// deliberate clear.
		if ( ! isset( $_POST['dpma_ack_content_fields'] ) ) {
			return;
		}

		// BL-F6-07 — only a string is intro text. An array-valued post used to flow
		// through wp_kses_post() and be stored as an array in a field that is later
		// rendered with esc_textarea().
		$ack_intro_text = ( isset( $_POST['dpma_ack_intro_text'] ) && is_string( $_POST['dpma_ack_intro_text'] ) )
			? wp_kses_post( wp_unslash( $_POST['dpma_ack_intro_text'] ) )
			: '';
		update_post_meta( $post_id, 'dpma_ack_intro_text', $ack_intro_text );

		$ack_custom_text = isset( $_POST['dpma_ack_custom_text'] ) ? sanitize_textarea_field( wp_unslash( $_POST['dpma_ack_custom_text'] ) ) : '';
		update_post_meta( $post_id, 'dpma_ack_custom_text', $ack_custom_text );
	}

	/**
	 * Save the classic box's "Require acknowledgement" checkbox. Caller has
	 * checked the nonce and the box's marker.
	 *
	 * A refused change leaves the stored value and tells the user, as the document
	 * owner does; the rest of the save goes on. A value the document already has
	 * is neither written nor refused. The requirement reaches the audience rule
	 * here on its own: no governance key has to change with it, so the queued side
	 * effects may not run, and {@see sync_ack_audience()} is asked directly, as
	 * the REST save asks it.
	 *
	 * @param int  $post_id  Document ID.
	 * @param bool $required Whether the box was ticked.
	 */
	private function save_ack_required( int $post_id, bool $required ): void {
		if ( (bool) get_post_meta( $post_id, 'dpma_ack_required', true ) === $required ) {
			return;
		}

		if ( ! $this->may_change_ack_required( $post_id ) ) {
			Redirect_Notice::queue( self::ack_required_notice_screen( $post_id ), 'ack_required_not_saved' );
			return;
		}

		update_post_meta( $post_id, 'dpma_ack_required', $required );
		$this->sync_ack_audience( $post_id );
	}

	/**
	 * Whether the current user may change the requirement from the classic box.
	 *
	 * The key's own check, then the approval gate: on a governed document, only a
	 * user whose changes are not held. The box and the save both ask here, so the
	 * control is never offered to someone the save would refuse.
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	private function may_change_ack_required( int $post_id ): bool {
		return current_user_can( 'edit_post_meta', $post_id, 'dpma_ack_required' )
			&& ( ! $this->document_is_governed( $post_id ) || $this->user_has_approval_authority( $post_id, get_current_user_id() ) );
	}

	/**
	 * Keep the acknowledgement audience coherent after a governance change, on
	 * EITHER save path. Reads meta + options only (no $_POST), so it needs no
	 * nonce suppression and is safe to run from a REST context.
	 *
	 * The acknowledgement governance metas (`dpma_ack_required`,
	 * `dpma_ack_target_roles`, `dpma_ack_target_user_lists`) and the visibility
	 * audience (`dpma_audience`) reach the document on two paths: the editor's
	 * sidebar panels over REST, and the classic metabox POST. A change can land on
	 * either, in its own request, so the cross-field rules that once lived inside
	 * save_acknowledgement_settings() must now run on BOTH:
	 *
	 *   - R2 (money-path Blocker): an ack-required document must ask *someone*.
	 *     If it requires acknowledgement but has no target roles AND no target
	 *     user lists, fall back to the site-wide default audience so it is never
	 *     published silently asking no one. A deliberately non-empty selection is
	 *     always respected.
	 *
	 * FR-F1 (the union of the ack target roles into a non-empty visibility
	 * audience) is retired (FREE-H3, D-3): only the Target Audience grants
	 * visibility. Who must acknowledge and who may read stay separate, so an
	 * acknowledgement audience the Target Audience does not cover is flagged in
	 * the editor (the acknowledgement panel's coverage warning and
	 * Acknowledgements::maybe_show_unviewable_audience_notice()), never widened
	 * silently. The union also let someone allowed to change the ack roles widen
	 * visibility without the audience's own edit check.
	 *
	 * Idempotent: a coherent document is never changed, so it is safe to call
	 * from the metabox POST (after the audience write) and from
	 * `rest_after_insert_<cpt>` (after a sidebar governance change). It writes
	 * through the role store (the terms), never
	 * wp_update_post, so it cannot re-enter save_post.
	 *
	 * @param int $post_id Post ID.
	 */
	public function sync_ack_audience( int $post_id ): void {
		if ( ! (bool) get_post_meta( $post_id, 'dpma_ack_required', true ) ) {
			return;
		}

		// D-8 — both role lists through their stores, which read and write
		// the terms.
		$ack_roles = Ack_Role_Store::editable( $post_id );
		$ack_lists = get_post_meta( $post_id, 'dpma_ack_target_user_lists', true );
		$ack_lists = is_array( $ack_lists ) ? $ack_lists : array();

		// R2 — ack required but no audience at all → site-wide default roles,
		// validated against the registered roles as the meta write did.
		if ( array() === $ack_roles && array() === $ack_lists ) {
			$default_roles = get_option( 'dpma_default_ack_target_roles', array() );
			if ( is_array( $default_roles ) && array() !== $default_roles ) {
				$ack_roles = Audience::sanitize_role_list( array_map( 'sanitize_text_field', $default_roles ) );
				$seeded = Ack_Role_Store::save( $post_id, $ack_roles );
				if ( is_wp_error( $seeded ) ) {
					Event_Log::warning(
						'ack_roles_seed_failed',
						array(
							'post_id' => $post_id,
							'code'    => $seeded->get_error_code(),
						)
					);
				}
			}
		}

		Audience::flush_cache();
	}

	/**
	 * `rest_after_insert_<document_cpt>` handler — runs {@see sync_ack_audience()}
	 * after the editor sidebar writes governance meta over REST (request A), so
	 * the R2 fallback applies to sidebar edits too.
	 *
	 * @param \WP_Post $post Inserted/updated document.
	 */
	public function sync_ack_audience_after_rest( \WP_Post $post ): void {
		$this->sync_ack_audience( (int) $post->ID );
	}

	/**
	 * Save G8 comprehension settings + question pool. Caller has already
	 * verified the nonce + capability.
	 *
	 * @param int $post_id Post ID.
	 */
	private function save_comprehension_settings( int $post_id ): void {
		// Verify this handler's own form nonce (defence in depth — do_save_meta()
		// also checks it before dispatching), so input origin is validated in-scope.
		if ( ! isset( $_POST['dpma_comprehension_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['dpma_comprehension_nonce'] ) ), 'dpma_save_comprehension' ) ) {
			return;
		}
		$enabled    = isset( $_POST['dpma_comprehension_enabled'] );
		$show_count = isset( $_POST['dpma_comprehension_show_count'] ) ? absint( wp_unslash( $_POST['dpma_comprehension_show_count'] ) ) : 0;
		$passing    = isset( $_POST['dpma_comprehension_passing_pct'] ) ? absint( wp_unslash( $_POST['dpma_comprehension_passing_pct'] ) ) : 0;

		// Pool is a nested array (questions → options / correct-index). Every leaf is
		// sanitised as it is read; Comprehension::save_pool() then rebuilds a fresh
		// array — discarding all input keys and sanitising each value at context
		// (sanitize_textarea_field question, allow-listed type, sanitize_text_field
		// options, absint correct-index, sanitize_key id) — before update_post_meta().
		$raw_pool = isset( $_POST['dpma_comprehension_pool'] ) && is_array( $_POST['dpma_comprehension_pool'] )
			? map_deep( wp_unslash( $_POST['dpma_comprehension_pool'] ), 'sanitize_textarea_field' )
			: array();

		// OOS-039 — the box's no-JS "Remove question" / "Remove option" checkboxes.
		// Resolved before anything reads the pool, so a ticked question is simply
		// not posted and the known-IDs merge below deletes it like a JS removal.
		$raw_pool = Comprehension::apply_form_removals( (array) $raw_pool );

		// P09-02 — the IDs of the questions this form was rendered with. A form
		// that carries the list is saved as a merge, so a question another editor
		// added since this form loaded is not deleted by this stale POST; one the
		// user removed here still goes. A form without it overwrites, as before.
		// The IDs are only compared, never stored; the renderer always emits one
		// (possibly empty) value so an empty pool counts.
		$known_ids = null;
		if ( isset( $_POST['dpma_comprehension_pool_known'] ) && is_array( $_POST['dpma_comprehension_pool_known'] ) ) {
			$known_ids = array();
			foreach ( map_deep( wp_unslash( $_POST['dpma_comprehension_pool_known'] ), 'sanitize_key' ) as $known_id ) {
				if ( is_string( $known_id ) && '' !== $known_id ) {
					$known_ids[] = $known_id;
				}
			}
		}
		// FREE-L11 — the one writer the block editor's `dpma_comprehension` REST
		// field also uses, so the two editors keep the same rules.
		Comprehension::save_settings(
			$post_id,
			array(
				'enabled'     => $enabled,
				'show_count'  => $show_count,
				'passing_pct' => $passing,
				'pool'        => (array) $raw_pool,
				'known_ids'   => $known_ids,
			)
		);

		// F-S4-04 — a question the schema rejects is not saved as posted (a saved
		// one keeps its last saved version). Say so on the screen the save returns
		// to, instead of dropping it silently. A count, never the text.
		$invalid = count( Comprehension::invalid_entries( (array) $raw_pool ) );
		if ( $invalid > 0 ) {
			Redirect_Notice::queue( self::comprehension_notice_screen( $post_id ), 'questions_not_saved', array( 'count' => $invalid ) );
		}
	}

	/**
	 * Redirect_Notice screen for the quiz-save outcome of one document's edit screen.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	private static function comprehension_notice_screen( int $post_id ): string {
		return 'dpma-comprehension-' . $post_id;
	}

	/**
	 * Redirect_Notice screen for the Target Audience outcome of one document's edit screen.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	private static function audience_notice_screen( int $post_id ): string {
		return 'dpma-audience-' . $post_id;
	}

	/**
	 * Redirect_Notice screen for the requirement outcome of one document's edit screen.
	 *
	 * @param int $post_id Document ID.
	 * @return string
	 */
	private static function ack_required_notice_screen( int $post_id ): string {
		return 'dpma-ack-required-' . $post_id;
	}

	/**
	 * F-S4-04 — print, once, how many quiz questions the last classic save did
	 * not save, (F-S42-04) that it did not save the Target Audience, and
	 * (F-S57-04) that it refused the acknowledgement requirement. Hooked on
	 * admin_notices; Redirect_Notice::take() spends each, so a reload shows nothing.
	 *
	 * @return void
	 */
	public function maybe_show_comprehension_notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || $screen->post_type !== $this->document_cpt ) {
			return;
		}
		$post = get_post();
		if ( ! $post ) {
			return;
		}

		if ( null !== Redirect_Notice::take( self::audience_notice_screen( (int) $post->ID ), array( 'audience_not_saved' ) ) ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html__( 'The Target Audience was not saved. Check the roles and save the document again; until it is saved, readers may be unable to see this document.', 'dantian-policy-management' )
			);
		}

		if ( null !== Redirect_Notice::take( self::ack_required_notice_screen( (int) $post->ID ), array( 'ack_required_not_saved' ) ) ) {
			printf(
				'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
				esc_html__( 'The acknowledgement requirement was not changed: your changes to this document need approval. Your other changes were saved. Ask the document owner or an administrator to change it.', 'dantian-policy-management' )
			);
		}

		$notice = Redirect_Notice::take( self::comprehension_notice_screen( (int) $post->ID ), array( 'questions_not_saved' ) );
		if ( null === $notice ) {
			return;
		}
		$count = max( 1, absint( $notice['args']['count'] ?? 1 ) );

		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of quiz questions that were not saved. */
					_n(
						'%d quiz question was not saved: each question needs question text, 2–6 options with text (no blank option between them) and a correct answer. A question that was already saved keeps its last saved version.',
						'%d quiz questions were not saved: each question needs question text, 2–6 options with text (no blank option between them) and a correct answer. A question that was already saved keeps its last saved version.',
						$count,
						'dantian-policy-management'
					),
					$count
				)
			)
		);
	}

	/**
	 * Save versioning data: record, hold or schedule this save's changelog
	 * entry, from its Version Intent (FREE-L11).
	 *
	 * @param int $post_id Post ID.
	 */
	private function save_versioning( int $post_id ): void {
		// R-03 (1) — the Version & Changelog input was not part of this save
		// (another box's request, or a never-published document's REST save): no
		// automatic entry, no hold, nothing. A REST update always carries the changelog
		// part (Version_Intent::from_rest()): with no entry typed it records the
		// automatic one here, in its own request, as the classic box did.
		$intent = Version_Intent::for_post( $post_id );
		if ( null === $intent || ! $intent->has_changelog() ) {
			return;
		}

		// F25-01 — a document held on its way to going live is a candidate: its
		// row IS the change. Fold the Version & Changelog input into its entry;
		// never hold the row's content here (that would compare it with the last
		// snapshot and revert it).
		$posted_description = $intent->description();
		if ( $this->fold_metabox_entry_into_candidate( $post_id, $posted_description, $intent->type() ) ) {
			return;
		}

		// F03-01 — the Edit Suggestions completion (Moderation, save_post
		// priority 20, after this handler) records this save through
		// submit_version(). Recording it here too would version the content
		// twice. A changelog typed into this metabox is handed to it when the
		// reviewer gave none on the moderation screen.
		if ( $this->suggestion_completion_owns_save( $post_id ) ) {
			$this->hand_metabox_entry_to_suggestion_completion( $post_id, $intent );
			return;
		}

		// F25-03 — the write gate held this save's content (the block editor's
		// REST save carries no override) and this request may approve it.
		if ( $this->promote_own_gate_held_change( $post_id, $intent ) ) {
			return;
		}

		$current_version = self::current_version( $post_id );

		$new_description = $posted_description;
		$system          = array();

		$approved_by = 0;
		if ( ! empty( $new_description ) ) {
			$change_type = '' !== $intent->type() ? $intent->type() : 'patch';

			// F24-02 — under version approval the form does not say who
			// approved: approved_by comes only from the disposition below (an
			// authorised commit) or from the approval itself. Honouring the
			// posted approver let a held author submit a change pre-stamped
			// "approved by <owner>" before the owner had seen it.
			//
			// F6-01 — without approval, the rendered dropdown's role__in filter
			// is markup, not a server-side check. Verify the named user genuinely
			// holds approval authority; an unverifiable approver records 0.
			if ( ! (bool) get_option( 'dpma_enable_version_approval', false ) ) {
				$approved_by = $this->validate_approver_id( $intent->approved_by(), $post_id );
			}
		} elseif ( $this->changelog_less_edit_needs_entry( $post_id )
			|| ( Versioning::is_scheduling( $post_id ) && (bool) get_option( 'dpma_enable_version_approval', false ) ) ) {
			// R101-17 / D-2 — no changelog entry, but the save changed the content
			// of a published document on an approval-enabled site. Every content
			// change there is versioned, so record an automatic patch entry. The
			// disposition below then decides whether it is held for the owner (a
			// user who cannot approve) or committed straight away (an authorised
			// approver — the content stays live and the version still moves, so a
			// later save is never mistaken for an unapproved edit). Sites without
			// the workflow never reach here: no entry, edits stay live.
			// F21-02 — a save that scheduled a version reverted the row, so the
			// edit is not in the row to detect: the scheduled content is the
			// change, and it is versioned the same way when it goes live.
			// F-S36-06 — the automatic description is stored in the site's
			// language, with its code, not in the saving user's.
			$change_type     = 'patch';
			$default         = Versioning::system_entry( Versioning::SYSTEM_NO_DESCRIPTION );
			$new_description = $default['description'];
			$system          = $default['system'];
		} else {
			return;
		}

		// Calculate new version based on change type
		$new_version = $this->calculate_next_version( $current_version, $change_type );

		$new_entry = array(
			'version'     => $new_version,
			'type'        => $change_type,
			'date'        => Clock::today(),
			'description' => $new_description,
			'author'      => get_current_user_id(),
			'approved_by' => $approved_by,
		);
		if ( array() !== $system ) {
			$new_entry['system'] = $system;
		}

		// Version approval workflow check — computed ONCE so the hold
		// decision and the approved_by backfill can never diverge.
		// F-APPROVAL: a misconfigured no-approver commit must NEVER
		// record a fake self-approval.
		$disposition = $this->approval_disposition( $post_id );
		if ( 'hold' === $disposition ) {
			// This is the save_post path: the posts row holds the new content
			// and snapshot[0] is the version to keep live — the invariant
			// hold_saved_content_for_approval() needs (F-PENDING-CONTENT).
			$this->hold_saved_content_for_approval( $post_id, $new_entry );
			return;
		}

		// Auto-committed. Record approved_by HONESTLY: the current user
		// only when they are a genuine approver / admin-override
		// ('auto_authorized'); a misconfigured no-approver commit
		// ('auto_no_approver') records 0 — never a fake self-approval — and
		// says why, with who applied it (F-03).
		if ( get_option( 'dpma_enable_version_approval', false ) && ! $approved_by ) {
			$new_entry = array_merge( $new_entry, $this->approval_stamp_for( $disposition ) );
		}

		// F21-02 — this save scheduled a future version: its content is not
		// live, so nothing is versioned now. The entry travels with the
		// scheduled content and is committed when it goes live
		// (Versioning::apply_scheduled_version()). Scheduling is refused under
		// a hold (PHP-B01), so a scheduling save never reaches the hold above.
		if ( Versioning::is_scheduling( $post_id ) ) {
			unset( $new_entry['version'] );
			Versioning::attach_entry_to_schedule( $post_id, $new_entry );
			return;
		}

		// The content is already live (this is save_post; its outgoing snapshot
		// was filed under the old version on pre_post_update): commit the entry
		// through the one version writer, which fires re-acknowledgement and
		// `dpma_version_approved` like every other commit path (C-02).
		$this->commit_version( $post_id, $new_entry );
	}

	/**
	 * F25-03 — promote the current user's own held change when THIS save is
	 * authorised to approve it.
	 *
	 * The write gate may already hold this user's edit as their pending version
	 * (keeping the approved text live) when the save that may approve it comes
	 * after the hold — a classic POST carrying the administrator override, or
	 * any save by a user who has since become an approver. Committing a new
	 * version there would version the old text and leave the edit pending.
	 * Instead the held entry — the author's own, with staged content — takes
	 * this save's Version & Changelog input and is approved by them now.
	 *
	 * F-S42-02 — that approval is a decision like any other, so it goes through
	 * the same chokepoint (DECISIONS 2026-10-19, "one approval rule"):
	 *  - it is a direct approval: a capability rule that refuses
	 *    CAP_APPROVE_PENDING refuses this one too, and the change stays pending;
	 *  - it takes the document's pending-entry claim, re-reads the entry under
	 *    it and commits through decide_pending_claimed(); while another decision
	 *    holds the claim, nothing is committed.
	 * Either refusal leaves the change pending and tells its author.
	 *
	 * Whether THIS save may approve is approval_disposition() — the rule the
	 * same save would commit under had nothing been held — not
	 * user_can_decide_pending(): that would let an administrator who did not
	 * tick the per-save override approve their own change just by saving.
	 *
	 * @param int            $post_id Document ID.
	 * @param Version_Intent $intent  This save's Version Intent.
	 * @return bool True when this save was the promotion, or a refused one (the
	 *              caller stops: this save must not record a second version).
	 */
	private function promote_own_gate_held_change( int $post_id, Version_Intent $intent ): bool {
		if ( ! $this->is_own_gate_held_change( get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true ) )
			|| 'auto_authorized' !== $this->approval_disposition( $post_id ) ) {
			return false;
		}

		if ( ! current_user_can( Meta_Fields::CAP_APPROVE_PENDING, $post_id ) ) {
			$this->tell_author_change_still_held( $post_id, '' );
			return true;
		}

		if ( ! self::claim_pending_entry( $post_id ) ) {
			$this->tell_author_change_still_held( $post_id, self::busy_decision_message() );
			return true;
		}

		try {
			// Read under the claim: a decision that just finished has cleared it.
			wp_cache_delete( $post_id, 'post_meta' );
			$pending = get_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
			if ( ! $this->is_own_gate_held_change( $pending ) ) {
				// Decided while this save waited: its content is the decided one.
				return true;
			}

			$description = $intent->description();
			$type        = $intent->type();
			if ( '' !== trim( $description ) ) {
				$pending['description'] = $description;
				if ( '' !== $type && $type !== ( $pending['type'] ?? '' ) ) {
					$pending['type']    = $type;
					$pending['version'] = $this->compute_next_version( $post_id, $type );
				}
				// update_post_meta() unslashes its value: slash it (PHP-B05).
				update_post_meta( $post_id, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, wp_slash( $pending ) );
			}

			// A failed promotion leaves the change pending (F25-04); either way
			// this save must not record a second version. Bound by the claim and
			// by this save's own entry, so no fingerprint.
			$this->decide_pending_claimed( $post_id, 'approve', null, get_current_user_id() );
		} finally {
			self::release_pending_entry( $post_id );
		}

		return true;
	}

	/**
	 * Whether $pending is a live document's change the write gate held for the
	 * current user (staged content, not a go-live candidate).
	 *
	 * @param mixed $pending The stored pending entry.
	 * @return bool
	 */
	private function is_own_gate_held_change( $pending ): bool {
		return is_array( $pending ) && ! empty( $pending['staged_content'] ) && empty( $pending['publish_on_approval'] )
			&& (int) ( $pending['author'] ?? 0 ) === get_current_user_id();
	}

	/**
	 * F-S42-02 — tell the author that the save left their change waiting for
	 * approval, with the reason the promotion was refused ('' = the standard
	 * held notice). Shown once on the next screen (maybe_show_change_held_notice()).
	 *
	 * @param int    $post_id Document ID.
	 * @param string $notice  Plain-text reason.
	 * @return void
	 */
	private function tell_author_change_still_held( int $post_id, string $notice ): void {
		set_transient(
			'dpma_change_held_' . get_current_user_id(),
			array(
				'post_id' => $post_id,
				'notice'  => $notice,
			),
			5 * MINUTE_IN_SECONDS
		);
	}

	/**
	 * Whether the Edit Suggestions completion owns this save.
	 *
	 * Moderation::complete_suggestion_application() (save_post priority 20) runs
	 * after save_versioning() in the same request and records the save itself
	 * when the live apply record (Edit_Suggestions::staged_apply_record()) belongs
	 * to the current user. Every editor saves in one request now, and the
	 * completion spends the record itself (479a8a94).
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	private function suggestion_completion_owns_save( int $post_id ): bool {
		$suggestion_edit = Edit_Suggestions::staged_apply_record( $post_id );
		return null !== $suggestion_edit && get_current_user_id() === $suggestion_edit['user_id'];
	}

	/**
	 * Hand the metabox's Version & Changelog input to the suggestion completion
	 * when the reviewer left the moderation screen's changelog empty, so the one
	 * recorded version carries the reviewer's text (F03-01).
	 *
	 * @param int            $post_id Document ID.
	 * @param Version_Intent $intent  This save's Version Intent.
	 */
	private function hand_metabox_entry_to_suggestion_completion( int $post_id, Version_Intent $intent ): void {
		$description = $intent->description();
		if ( '' === trim( $description ) ) {
			return;
		}
		$suggestion_edit = Edit_Suggestions::staged_apply_record( $post_id );
		if ( null === $suggestion_edit || '' !== trim( $suggestion_edit['changelog_entry'] ) ) {
			return;
		}
		$type = $intent->type();

		$suggestion_edit['changelog_entry'] = $description;
		if ( '' !== $type ) {
			$suggestion_edit['version_type'] = $type;
		}
		Edit_Suggestions::save_staged_apply_record( $post_id, $suggestion_edit );
	}

	/**
	 * Whether a save that carries no changelog entry still changed content that
	 * must be versioned under an automatic patch entry (R101-17, D-2).
	 *
	 * All of: versioning is on; the version-approval workflow is on (without it
	 * edits stay unversioned, as before); the document is published (a draft is
	 * not in front of readers); and the row holds an unapproved content edit over
	 * the approved snapshot. (A save the Edit Suggestions completion owns never
	 * reaches here — see suggestion_completion_owns_save().)
	 *
	 * @param int $post_id Document ID.
	 * @return bool True when an automatic patch entry must be recorded.
	 */
	private function changelog_less_edit_needs_entry( int $post_id ): bool {
		if ( ! (bool) get_option( 'dpma_enable_versioning', true ) || ! (bool) get_option( 'dpma_enable_version_approval', false ) ) {
			return false;
		}

		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return false;
		}

		return $this->has_unapproved_content_edit( $post_id );
	}

	/**
	 * F6-01 — validate an operator-supplied "Approved By" user id against the
	 * authority set the UI claims to enforce.
	 *
	 * The approver control is a select narrowed by
	 * `role__in => Approver_Rule::eligible_roles()`, but that constraint
	 * lives only in the markup. A rendered constraint is a UI affordance, not
	 * a server-side check — the same class of mistake as trusting a
	 * `<select>`'s option list. Without this, any user who can edit the
	 * document could post an arbitrary user id and the changelog would record
	 * "Approved by: <that person>", which then renders on the public frontend
	 * version history, in the admin changelog table, and travels into the
	 * attestation and PDF evidence surfaces.
	 *
	 * The disposition machinery below was built so a save "can only be
	 * recorded as approved by the CURRENT user when they are genuinely
	 * authorized". That guarantee held for the implicit backfill and was
	 * bypassed entirely by the explicit POST field. This closes it on the
	 * same terms: an unverifiable approver becomes 0 — the honest "no
	 * approver" value F-APPROVAL already established — never the submitted id.
	 *
	 * The authority set is D0078's: an eligible person with standing on this
	 * document (Approver_Rule::has_standing()), so an owner who is not eligible
	 * cannot be recorded either.
	 *
	 * @param int $user_id Submitted approver user id.
	 * @param int $post_id Document being versioned.
	 * @return int The user id when they genuinely hold approval authority, else 0.
	 */
	private function validate_approver_id( int $user_id, int $post_id ): int {
		return Approver_Rule::has_standing( $post_id, $user_id ) ? $user_id : 0;
	}

	/**
	 * Who to record as the approver of a change that goes live WITHOUT a hold.
	 *
	 * The current user only when they are authorised to approve this document
	 * (owner, approver role or admin override — 'auto_authorized'); 0 when no
	 * approver applies ('auto_no_approver'). The same honesty save_versioning()
	 * applies, for callers outside the editor save (Edit Suggestions) — never a
	 * changelog claiming someone approved what they could not (PHP-B03).
	 *
	 * @param int $post_id Document ID.
	 * @return int User ID to record as approver, or 0.
	 */
	public function auto_approver_id( int $post_id ): int {
		return (int) $this->auto_approval_stamp( $post_id )['approved_by'];
	}

	/**
	 * The approval keys to record on a change that goes live WITHOUT a hold.
	 *
	 * `approved_by` as auto_approver_id() decides it. Under 'auto_no_approver'
	 * (approval on, nobody configured who could approve) it is 0, never a fake
	 * self-approval (PHP-B03), and the entry also says why — `via` =
	 * DECISION_VIA_NO_APPROVER, which the history surfaces show as "No approver
	 * configured" — and who applied the change (`applied_by`). Owner ruling F2
	 * (2026-11-09).
	 *
	 * The stamp of the editor save's backfill and of a direct restore
	 * (Versioning::rollback_to_snapshot()); submit_version() records the same keys.
	 *
	 * @since 1.0.0
	 *
	 * @param int $post_id Document ID.
	 * @return array{approved_by:int,via?:string,applied_by?:int} Entry keys to merge.
	 */
	public function auto_approval_stamp( int $post_id ): array {
		return $this->approval_stamp_for( $this->approval_disposition( $post_id ) );
	}

	/**
	 * The approval keys for a commit by the current user under $disposition.
	 *
	 * @param string $disposition An approval_disposition() answer other than 'hold'.
	 * @return array{approved_by:int,via?:string,applied_by?:int}
	 */
	private function approval_stamp_for( string $disposition ): array {
		if ( 'auto_authorized' === $disposition ) {
			return array( 'approved_by' => get_current_user_id() );
		}

		$stamp = array( 'approved_by' => 0 );
		return 'auto_no_approver' === $disposition ? $stamp + self::no_approver_reason() : $stamp;
	}

	/**
	 * C-01 — tell an editor once that the document owner they chose was not
	 * saved (classic editor; the block editor shows the REST 403 instead).
	 */
	public function maybe_show_owner_locked_notice(): void {
		$key = 'dpma_owner_locked_' . get_current_user_id();
		if ( ! get_transient( $key ) ) {
			return;
		}
		delete_transient( $key );
		printf(
			'<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
			esc_html__( 'The document owner was not changed: the owner decides who approves changes to this document, and your changes need approval. Your other changes were saved. Ask the document owner or an administrator to change it.', 'dantian-policy-management' )
		);
	}

	/**
	 * Compute the approval disposition for a version save on $post_id by the
	 * current user.
	 *
	 * Centralises the authority decision so the hold check and
	 * save_versioning() (approved_by backfill) can never diverge:
	 * a save can only be recorded as approved by the CURRENT user when they
	 * are genuinely authorized ('auto_authorized'). When approval is enabled
	 * but misconfigured with no approver at all, the save still commits
	 * (fail-open on FUNCTION, not on TRUST) but is flagged
	 * 'auto_no_approver' so the caller records approved_by = 0 rather than a
	 * fake self-approval.
	 *
	 * @param int $post_id Post ID.
	 * @return string One of 'auto_authorized' | 'hold' | 'auto_no_approver'.
	 */
	private function approval_disposition( int $post_id ): string {
		return $this->approval_disposition_for( $post_id, get_current_user_id() );
	}

	/**
	 * Whether THIS request's save of $post_id asks for the admin approval override.
	 *
	 * This is read from several places in one save (the write gate on
	 * wp_insert_post_data, the post-save hold, the version commit), none of them
	 * the handler that owns the form, so the answer comes from the save's Version
	 * Intent, whose adapter verifies the form's nonce itself. A request that
	 * carries no intent (cron, a forged post) has no override, whichever code
	 * path asks. Only an administrator can have it honoured (checked again here).
	 *
	 * @param int $post_id Document ID.
	 * @return bool
	 */
	private function posted_admin_override( int $post_id ): bool {
		$intent = Version_Intent::for_post( $post_id );

		return null !== $intent && $intent->admin_override() && current_user_can( 'manage_options' );
	}

	/**
	 * The approval disposition of a write to $post_id by $user_id (C-01).
	 *
	 * The same decision as approval_disposition(), for any user — the meta
	 * auth_callback and the changelog handlers judge the user WordPress names,
	 * not only the current one. The per-save admin-override checkbox is a
	 * request input, so it is honoured only for the current user.
	 *
	 * @param int $post_id Post ID.
	 * @param int $user_id User making the write (0 = nobody: WP-CLI, cron, token).
	 * @return string One of 'auto_authorized' | 'hold' | 'auto_no_approver'.
	 */
	private function approval_disposition_for( int $post_id, int $user_id ): string {
		$approval_enabled = (bool) get_option( 'dpma_enable_version_approval', false );
		if ( ! $approval_enabled ) {
			// The decision table's first row: with approval off nothing below can
			// change the answer, so no owner, role or override is looked up.
			return self::decide_approval_disposition( false, false, false, false );
		}

		// Admin override checkbox — explicit opt-in per save (not automatic), honoured
		// for the current user only.
		$admin_override = $user_id > 0 && get_current_user_id() === $user_id && $this->posted_admin_override( $post_id );

		$owner          = $this->resolve_document_owner( $post_id );
		$auto_owner     = (bool) get_option( 'dpma_approval_auto_approve_owner', true );
		$approver_roles = get_option( 'dpma_approver_roles', array() );
		// The current user through wp_get_current_user() (what this decision has
		// always read); anyone else through get_userdata().
		$is_current     = $user_id > 0 && get_current_user_id() === $user_id;
		$user           = $is_current ? wp_get_current_user() : ( $user_id > 0 ? get_userdata( $user_id ) : false );
		$user_roles     = $user ? (array) $user->roles : array();

		$is_owner_approver = ( $owner > 0 && $owner === $user_id && $auto_owner );
		$is_role_approver  = ( is_array( $approver_roles ) && ! empty( $approver_roles )
			&& ! empty( array_intersect( $approver_roles, $user_roles ) ) );
		$is_authorized     = $is_owner_approver || $is_role_approver;

		$approver_exists = ( $owner > 0 ) || ( is_array( $approver_roles ) && ! empty( $approver_roles ) );

		return self::decide_approval_disposition( $approval_enabled, $admin_override, $is_authorized, $approver_exists );
	}

	/**
	 * Pure decision table for the version-approval authority check.
	 *
	 * No `$this`, no WP calls — unit-testable without a live WP. See
	 * tests/php/unit/ApprovalDispositionTest.php.
	 *
	 * @param bool $approval_enabled       Whether the version-approval workflow is enabled.
	 * @param bool $admin_override         Whether the saving admin explicitly opted into the per-save override.
	 * @param bool $is_authorized_approver Whether the saving user is the document owner (auto-approve) or holds an approver role.
	 * @param bool $approver_exists        Whether ANY approver (owner or approver role) is configured at all.
	 * @return string One of 'auto_authorized' | 'hold' | 'auto_no_approver'.
	 */
	public static function decide_approval_disposition( bool $approval_enabled, bool $admin_override, bool $is_authorized_approver, bool $approver_exists ): string {
		if ( ! $approval_enabled ) {
			return 'auto_authorized';
		}
		if ( $admin_override || $is_authorized_approver ) {
			return 'auto_authorized';
		}
		if ( $approver_exists ) {
			return 'hold';
		}
		return 'auto_no_approver';
	}

	/**
	 * Enablement gate: version approval requires at least one possible
	 * approver (an approver role, or a document-owner assignment) — an
	 * approval workflow with nobody who can ever approve is the
	 * fail-open misconfiguration F-APPROVAL closes. Called from the
	 * `dpma_enable_version_approval` sanitize_callback.
	 *
	 * No `$this`, no WP calls — unit-testable without a live WP.
	 *
	 * @param mixed $approver_roles    Expected array of approver role slugs.
	 * @param mixed $owner_assignments Expected array of owner-slug => user-id assignments.
	 * @return bool True if version approval may be enabled.
	 */
	public static function can_enable_version_approval( $approver_roles, $owner_assignments ): bool {
		return ( is_array( $approver_roles ) && ! empty( $approver_roles ) )
			|| ( is_array( $owner_assignments ) && ! empty( $owner_assignments ) );
	}
}
