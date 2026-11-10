<?php
/**
 * Related documents — the one owner of a document's "Related documents" list.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

/**
 * Class Related_Documents
 *
 * A document may link other published documents as related reading.
 * Readers see them under the body and as Appendix A of the PDF, filtered to the
 * documents each reader may see. Editors maintain the list in the document
 * editor (the Related documents panel in the block editor, a side box in the
 * classic editor); it is stored in `_dpma_related_documents`.
 *
 * Every write goes through sanitize_ids(), and every renderer reads through
 * visible_posts(); nothing reaches the stored list without passing the same
 * validator.
 *
 * Static, no state beyond a per-request read memo.
 *
 * @since 1.0.0
 */
final class Related_Documents {

	/**
	 * Post meta key holding the ordered list of related document IDs.
	 */
	public const META_KEY = '_dpma_related_documents';

	/**
	 * Most related documents one document may list.
	 */
	public const MAX = 25;

	/**
	 * Per-request memo of visible_posts(): "user:post" => WP_Post[].
	 *
	 * @var array<string, \WP_Post[]>
	 */
	private static array $visible = array();

	/**
	 * The document post type.
	 */
	private static function document_cpt(): string {
		return Content_Keys::document();
	}

	/**
	 * Validate a proposed list of related document IDs.
	 *
	 * Keeps, in first-seen order and at most MAX: positive IDs other than the
	 * document itself that are published documents the saving user may read.
	 * Audience and confidentiality are applied when the list is rendered, so a
	 * link another editor made to a document this user cannot see is not lost.
	 *
	 * With no saving user (cron, WP-CLI, a migration — server code writing the
	 * meta directly) there is nobody to check `read_post` for; the published
	 * document check still applies.
	 *
	 * @param mixed    $raw     Proposed IDs (array or scalar).
	 * @param int      $self_id The document the list belongs to (excluded).
	 * @param int|null $user_id User the write is checked for (default: current user).
	 * @return int[]
	 */
	public static function sanitize_ids( $raw, int $self_id = 0, ?int $user_id = null ): array {
		$ids = array();
		foreach ( (array) $raw as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$id = absint( $value );
			if ( $id > 0 && $id !== $self_id && ! isset( $ids[ $id ] ) ) {
				$ids[ $id ] = true;
			}
		}
		$ids = array_slice( array_keys( $ids ), 0, self::MAX );
		// An empty post__in means "no restriction" to WP_Query, not "none".
		if ( array() === $ids ) {
			return array();
		}

		$published = get_posts(
			array(
				'post_type'             => self::document_cpt(),
				'post__in'              => $ids,
				'post_status'           => 'publish',
				'posts_per_page'        => count( $ids ),
				'orderby'               => 'post__in',
				'no_found_rows'         => true,
				'fields'                => 'ids',
				// Write context: the viewer gate does not apply to what an editor links.
				'dpma_apply_visibility' => false,
			)
		);
		$published = array_flip( array_map( 'intval', (array) $published ) );
		$user_id   = $user_id ?? get_current_user_id();

		// read_post resolves each post through get_post(): load the rows the checks
		// below will ask for in one query (no terms, no meta) rather than singly.
		if ( $user_id > 0 && array() !== $published ) {
			_prime_post_caches( array_keys( $published ), false, false );
		}

		$clean = array();
		foreach ( $ids as $id ) {
			if ( isset( $published[ $id ] ) && ( $user_id <= 0 || user_can( $user_id, 'read_post', $id ) ) ) {
				$clean[] = $id;
			}
		}
		return $clean;
	}

	/**
	 * The stored list, normalised but not re-validated (a cheap read).
	 *
	 * @param int $post_id Document ID.
	 * @return int[]
	 */
	public static function get_ids( int $post_id ): array {
		$stored = get_post_meta( $post_id, self::META_KEY, true );
		$ids    = array_map( 'absint', is_array( $stored ) ? $stored : array() );
		$ids    = array_values( array_diff( array_unique( $ids ), array( 0, $post_id ) ) );
		return array_slice( $ids, 0, self::MAX );
	}

	/**
	 * Replace the document's related list.
	 *
	 * @param int      $post_id Document ID.
	 * @param array    $ids     Proposed IDs, in display order.
	 * @param int|null $user_id User the write is made for (default: current user).
	 * @return int[]|\WP_Error The stored list, or an error when the user may not edit it.
	 */
	public static function set_ids( int $post_id, array $ids, ?int $user_id = null ) {
		$user_id = $user_id ?? get_current_user_id();

		// OOS-PHP-12 — edit_post and the document type's authoring primitive, the
		// capability REST's authorize_meta_write() asks, not the legacy cap.
		if ( ! user_can( $user_id, 'edit_post', $post_id ) || ! user_can( $user_id, Visibility::authoring_capability() ) ) {
			return new \WP_Error( 'dpma_forbidden', __( 'You do not have permission to edit this document\'s related documents.', 'dantian-policy-management' ), array( 'status' => 403 ) );
		}
		if ( get_post_type( $post_id ) !== self::document_cpt() ) {
			return new \WP_Error( 'dpma_invalid_document', __( 'Related documents can only be set on a document.', 'dantian-policy-management' ), array( 'status' => 400 ) );
		}

		$clean = self::sanitize_ids( $ids, $post_id, $user_id );
		if ( array() === $clean ) {
			delete_post_meta( $post_id, self::META_KEY );
		} else {
			update_post_meta( $post_id, self::META_KEY, $clean );
		}
		self::$visible = array();

		return $clean;
	}

	/**
	 * The related documents the current viewer may see, in the stored order.
	 *
	 * The one read path for every renderer (document page, PDF appendix and
	 * the PDF render-cache key), so what is shown and what the cache is keyed
	 * on cannot disagree.
	 *
	 * @param int $post_id Document ID.
	 * @return \WP_Post[]
	 */
	public static function visible_posts( int $post_id ): array {
		$memo = get_current_user_id() . ':' . $post_id;
		if ( isset( self::$visible[ $memo ] ) ) {
			return self::$visible[ $memo ];
		}

		$ids   = self::get_ids( $post_id );
		$posts = array();
		if ( array() !== $ids ) {
			// One query for the rows. Core's all-keys meta prime is off (it would load
			// every meta row, changelog blobs included, of up to MAX documents to read
			// three keys) and so is the term prime: the permalink is the slug, and the
			// audience terms come with the gate prime below.
			$posts = get_posts(
				array(
					'post_type'              => self::document_cpt(),
					'suppress_filters'       => false, // Reader-facing: run the SQL visibility gate; user_can_view() below stays.
					'dpma_apply_visibility'  => true, // In every context: PDF renders run outside the front-end default.
					'post__in'               => $ids,
					'post_status'            => 'publish',
					'posts_per_page'         => count( $ids ),
					'orderby'                => 'post__in',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			$visibility = Visibility::instance();
			// The predicate's own inputs, in one keyed read, before it is asked.
			$visibility->prime_gate_meta( array_map( 'intval', wp_list_pluck( (array) $posts, 'ID' ) ) );
			$posts = array_values(
				array_filter(
					(array) $posts,
					static function ( $related ) use ( $visibility ): bool {
						return $related instanceof \WP_Post && $visibility->user_can_view( (int) $related->ID );
					}
				)
			);
		}

		self::$visible[ $memo ] = $posts;
		return $posts;
	}

	/**
	 * IDs of visible_posts().
	 *
	 * @param int $post_id Document ID.
	 * @return int[]
	 */
	public static function visible_ids( int $post_id ): array {
		return array_map( 'intval', wp_list_pluck( self::visible_posts( $post_id ), 'ID' ) );
	}

	/**
	 * `rest_after_insert_{document_cpt}` — re-validate a list written over REST.
	 *
	 * The registered sanitize_callback has no object ID, so it cannot drop a
	 * self-reference; this pass does, and writes only when the list changed.
	 *
	 * @param \WP_Post         $post    Inserted/updated document.
	 * @param \WP_REST_Request $request REST request.
	 */
	public static function normalise_after_rest( $post, $request ): void {
		if ( ! $post instanceof \WP_Post || ! $request instanceof \WP_REST_Request ) {
			return;
		}
		$meta = $request->get_param( 'meta' );
		if ( ! is_array( $meta ) || ! array_key_exists( self::META_KEY, $meta ) ) {
			return;
		}

		$stored = get_post_meta( $post->ID, self::META_KEY, true );
		$stored = is_array( $stored ) ? array_map( 'intval', $stored ) : array();
		$clean  = self::sanitize_ids( $stored, (int) $post->ID );
		if ( $clean === $stored ) {
			return;
		}
		if ( array() === $clean ) {
			delete_post_meta( $post->ID, self::META_KEY );
		} else {
			update_post_meta( $post->ID, self::META_KEY, $clean );
		}
		self::$visible = array();
	}
}
