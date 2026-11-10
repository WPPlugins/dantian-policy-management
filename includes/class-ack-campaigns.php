<?php
/**
 * Acknowledgement Campaigns.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-refusal.php';

/**
 * Class Ack_Campaigns
 */
class Ack_Campaigns {

	/**
	 * Taxonomy slug.
	 */
	public const TAXONOMY = 'dpma_ack_campaign';

	/**
	 * Singleton instance.
	 *
	 * @var Ack_Campaigns|null
	 */
	private static ?Ack_Campaigns $instance = null;

	/**
	 * Term IDs already resolved from term taxonomy IDs this request, by site.
	 *
	 * A term taxonomy ID names one term for the life of its row, so the pairing is
	 * safe to remember. Term taxonomy IDs are per site, hence the blog key. The
	 * archive flag is not stored here: it is read live for every decision.
	 *
	 * @var array<int,array<int,int>>
	 */
	private static array $term_ids_by_tt_id = array();

	/**
	 * Distinct document counts of the parent campaigns, by site, filled by the
	 * first parent row the Documents column renders.
	 *
	 * @var array<int,array<int,int>>
	 */
	private static array $parent_document_counts = array();

	/**
	 * Get singleton instance.
	 *
	 * @return Ack_Campaigns
	 */
	public static function instance(): Ack_Campaigns {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'register_taxonomy' ) );
		add_action( 'init', array( $this, 'register_term_meta' ) );
		// Term meta form fields and save.
		add_action( self::TAXONOMY . '_add_form_fields', array( $this, 'render_add_term_fields' ) );
		add_action( self::TAXONOMY . '_edit_form_fields', array( $this, 'render_edit_term_fields' ) );
		add_action( 'created_' . self::TAXONOMY, array( $this, 'save_term_fields' ) );
		add_action( 'edited_' . self::TAXONOMY, array( $this, 'save_term_fields' ) );
		// Custom columns in the campaign term list.
		add_filter( 'manage_edit-' . self::TAXONOMY . '_columns', array( $this, 'add_term_columns' ) );
		add_filter( 'manage_' . self::TAXONOMY . '_custom_column', array( $this, 'render_term_column' ), 10, 3 );
		// Clone and archive row actions.
		add_filter( self::TAXONOMY . '_row_actions', array( $this, 'add_row_actions' ), 10, 2 );
		add_action( 'admin_post_dpma_clone_campaign', array( $this, 'handle_clone_campaign' ) );
		add_action( 'admin_post_dpma_toggle_archive_campaign', array( $this, 'handle_toggle_archive' ) );
		add_action( 'admin_notices', array( $this, 'render_admin_notices' ) );
		// An archived campaign takes no new documents, whichever path assigns them.
		add_action( 'set_object_terms', array( $this, 'drop_archived_campaigns_from_assignment' ), 10, 6 );
	}

	/**
	 * Register the campaign taxonomy for the configured document CPT.
	 */
	public function register_taxonomy(): void {
		$document_cpt = Content_Keys::document();

		// Campaigns follow the acknowledgement-system switch (on by default). The
		// taxonomy is always registered so existing terms and document associations
		// survive when that switch is turned off, but all of its admin UI (submenu,
		// checklist, quick-edit) is suppressed while it is off.
		$ui = Feature_Flags::is_ack_campaigns_enabled();

		register_taxonomy(
			self::TAXONOMY,
			array( $document_cpt ),
			array(
				'labels'             => array(
					'name'                       => __( 'Campaigns', 'dantian-policy-management' ),
					'singular_name'              => __( 'Campaign', 'dantian-policy-management' ),
					'menu_name'                  => __( 'Campaigns', 'dantian-policy-management' ),
					'all_items'                  => __( 'All Campaigns', 'dantian-policy-management' ),
					'edit_item'                  => __( 'Edit Campaign', 'dantian-policy-management' ),
					'view_item'                  => __( 'View Campaign', 'dantian-policy-management' ),
					'update_item'                => __( 'Update Campaign', 'dantian-policy-management' ),
					'add_new_item'               => __( 'Add New Campaign', 'dantian-policy-management' ),
					'new_item_name'              => __( 'New Campaign Name', 'dantian-policy-management' ),
					'search_items'               => __( 'Search Campaigns', 'dantian-policy-management' ),
					'not_found'                  => __( 'No campaigns found.', 'dantian-policy-management' ),
					'no_terms'                   => __( 'No campaigns', 'dantian-policy-management' ),
					'items_list_navigation'      => __( 'Campaigns list navigation', 'dantian-policy-management' ),
					'items_list'                 => __( 'Campaigns list', 'dantian-policy-management' ),
					'filter_by_item'             => __( 'Filter by campaign', 'dantian-policy-management' ),
					'parent_item'                => __( 'Parent Campaign', 'dantian-policy-management' ),
					'parent_item_colon'          => __( 'Parent Campaign:', 'dantian-policy-management' ),
					'parent_field_description'   => __( 'Optional. Choose a parent to nest this campaign under it. A parent campaign includes the documents of its child campaigns.', 'dantian-policy-management' ),
					'item_link'                  => __( 'Campaign Link', 'dantian-policy-management' ),
					'item_link_description'      => __( 'A link to a campaign.', 'dantian-policy-management' ),
					/* translators: tab label in document edit screen taxonomy panel */
					'most_used'                  => __( 'Most Used', 'dantian-policy-management' ),
					'back_to_items'              => __( '&larr; Go to Campaigns', 'dantian-policy-management' ),
				),
				'description'        => __( 'Group documents into named acknowledgement campaigns (e.g. "FY26 Onboarding Pack") for roll-up reporting and bulk reminders.', 'dantian-policy-management' ),
				'public'             => false,
				'show_ui'            => $ui,
				'show_in_menu'       => $ui,
				'show_admin_column'  => $ui,
				'show_in_quick_edit' => $ui,
				'show_in_rest'       => false, // No block-editor sidebar panel: campaigns is
											   // folded into the Acknowledgement Settings meta
											   // box (render_acknowledgement_meta_box). Nothing
											   // consumes this taxonomy over REST.
				'hierarchical'       => true,  // multiple campaigns per document.
				'meta_box_cb'        => false, // No classic-editor box either; folded in.
				'capabilities'       => array(
					'manage_terms' => 'dpma_manage_acknowledgements',
					'edit_terms'   => 'dpma_manage_acknowledgements',
					'delete_terms' => 'dpma_manage_acknowledgements',
					'assign_terms' => Visibility::authoring_capability(), // The document type's own edit cap (the CPT registers at init 5, before this).
				),
			)
		);
	}

	/**
	 * Get campaign terms for select fields.
	 *
	 * @param bool $include_archived Include archived campaigns. Default false.
	 * @return array<int,\WP_Term>
	 */
	public static function get_campaign_terms( bool $include_archived = false ): array {
		$terms = get_terms(
			array(
				'taxonomy'               => self::TAXONOMY,
				'hide_empty'             => false,
				'update_term_meta_cache' => true, // Primes the archived flag for every term in one query.
			)
		);

		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return array();
		}

		if ( ! $include_archived ) {
			$terms = array_values(
				array_filter(
					$terms,
					static fn( $term ) => ! self::is_campaign_archived( (int) $term->term_id )
				)
			);
		}

		return $terms;
	}

	/**
	 * Get campaign IDs assigned to a document.
	 *
	 * @param int $document_id Document ID.
	 * @return int[]
	 */
	public static function get_document_campaign_ids( int $document_id ): array {
		// get_the_terms() reads the object-term cache (primed by a loop, or held by
		// a persistent cache); wp_get_post_terms() would query on every call.
		$terms = get_the_terms( $document_id, self::TAXONOMY );

		if ( ! is_array( $terms ) ) {
			return array();
		}

		return array_values( array_map( static fn( $term ) => absint( $term->term_id ), $terms ) );
	}

	/**
	 * Get campaign names assigned to a document.
	 *
	 * @param int $document_id Document ID.
	 * @return string[]
	 */
	public static function get_document_campaign_names( int $document_id ): array {
		// get_the_terms() reads the object-term cache WP_Query primes for the
		// callers' document loops; the previous non-cached lookup re-queried
		// per document (PERF-01, deep-audit 2026-07-05). Returns false when
		// no terms — handled by the is_array guard below.
		$terms = get_the_terms( $document_id, self::TAXONOMY );

		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return array();
		}

		$names = array();
		foreach ( $terms as $term ) {
			$names[] = (string) $term->name;
		}

		return $names;
	}

	/**
	 * Get document IDs assigned to a campaign.
	 *
	 * Every published document in the campaign, with no ceiling: a silent cap
	 * would under-count a large campaign's documents (and its required/acked
	 * figures) with no sign anything was dropped.
	 *
	 * @param int $campaign_id Campaign term ID.
	 * @return int[]
	 */
	public static function get_campaign_document_ids( int $campaign_id ): array {
		return self::query_campaign_document_ids( array( $campaign_id ) );
	}

	/**
	 * Get the document IDs of several campaigns in one query.
	 *
	 * Equal, campaign by campaign, to get_campaign_document_ids(): the published
	 * documents assigned to the campaign or to one of its child terms, newest
	 * first. A document in two campaigns is in both lists, and a campaign with no
	 * documents is present with an empty list.
	 *
	 * @param int[] $campaign_ids Campaign term IDs.
	 * @return array<int,int[]> Campaign term ID => document IDs.
	 */
	public static function get_campaign_document_ids_bulk( array $campaign_ids ): array {
		$campaign_ids = array_values( array_unique( array_filter( array_map( 'absint', $campaign_ids ) ) ) );
		$result       = array_fill_keys( $campaign_ids, array() );
		if ( array() === $campaign_ids ) {
			return $result;
		}

		$post_ids = self::query_campaign_document_ids( $campaign_ids );
		if ( array() === $post_ids ) {
			return $result;
		}

		// A document belongs to the campaigns it is assigned to, and to the ancestor
		// campaigns of any child term it is assigned to (the tax query includes
		// children). get_term_children() reads the taxonomy's cached child map.
		$owners = array();
		foreach ( $campaign_ids as $campaign_id ) {
			$owners[ $campaign_id ][] = $campaign_id;
			$children                 = get_term_children( $campaign_id, self::TAXONOMY );
			if ( is_wp_error( $children ) || ! is_array( $children ) ) {
				continue;
			}
			foreach ( $children as $child_id ) {
				$owners[ (int) $child_id ][] = $campaign_id;
			}
		}

		// One campaign-term read for every matched document. update_object_term_cache()
		// would load every taxonomy of the document type (type, category, tag,
		// framework, campaign) to read one, so ask for the campaign relationships
		// alone and skip their term meta, which membership does not need.
		$rows = wp_get_object_terms(
			$post_ids,
			self::TAXONOMY,
			array(
				'fields'                 => 'all_with_object_id',
				'update_term_meta_cache' => false,
			)
		);

		$terms_by_post = array();
		if ( ! is_wp_error( $rows ) ) {
			foreach ( $rows as $row ) {
				// all_with_object_id adds a runtime object_id that WP_Term does not declare.
				$row_vars = get_object_vars( $row );
				$obj_id   = isset( $row_vars['object_id'] ) ? (int) $row_vars['object_id'] : 0;

				$terms_by_post[ $obj_id ][] = (int) $row->term_id;
			}
		}

		// Walk the documents in the query's order so each campaign lists them as before.
		foreach ( $post_ids as $post_id ) {
			foreach ( $terms_by_post[ $post_id ] ?? array() as $term_id ) {
				foreach ( $owners[ $term_id ] ?? array() as $campaign_id ) {
					$result[ $campaign_id ][ $post_id ] = $post_id;
				}
			}
		}

		return array_map( 'array_values', $result );
	}

	/**
	 * Published documents assigned to any of the given campaigns (or their child
	 * terms), newest first.
	 *
	 * @param int[] $campaign_ids Campaign term IDs.
	 * @return int[]
	 */
	private static function query_campaign_document_ids( array $campaign_ids ): array {
		$document_cpt = Content_Keys::document();
		$posts        = get_posts(
			array(
				'post_type'              => $document_cpt,
				'dpma_apply_visibility'  => false, // System query: campaign membership, not a listing.
				'post_status'            => 'publish',
				'posts_per_page'         => -1, // Campaign membership is curated; a ceiling would silently drop documents.
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- Term-ID filter on the plugin's own campaign taxonomy (term_relationships is indexed); fields=ids, no found_rows and no cache priming, over the curated set of documents a campaign names.
					array(
						'taxonomy' => self::TAXONOMY,
						'field'    => 'term_id',
						'terms'    => $campaign_ids,
					),
				),
			)
		);

		if ( ! is_array( $posts ) ) {
			return array();
		}

		return array_values( array_map( 'absint', $posts ) );
	}

	// -------------------------------------------------------------------------
	// Due-date term meta
	// -------------------------------------------------------------------------

	/**
	 * Register the due-date term meta field.
	 */
	public function register_term_meta(): void {
		register_term_meta(
			self::TAXONOMY,
			'dpma_campaign_due_date',
			array(
				'type'              => 'string',
				'single'            => true,
				'sanitize_callback' => array( self::class, 'sanitize_due_date' ),
				'auth_callback'     => static fn(): bool => current_user_can( 'dpma_manage_acknowledgements' ),
				'show_in_rest'      => false,
			)
		);
		register_term_meta(
			self::TAXONOMY,
			'dpma_campaign_archived',
			array(
				'type'              => 'boolean',
				'single'            => true,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'auth_callback'     => static fn(): bool => current_user_can( 'dpma_manage_acknowledgements' ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Render the due-date field on the Add Campaign form.
	 */
	public function render_add_term_fields(): void {
		?>
		<div class="form-field">
			<label for="dpma_campaign_due_date"><?php esc_html_e( 'Due Date', 'dantian-policy-management' ); ?></label>
			<input type="date" id="dpma_campaign_due_date" name="dpma_campaign_due_date" value="">
			<p><?php esc_html_e( 'Optional completion deadline. Displayed on the Compliance Overview dashboard.', 'dantian-policy-management' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Render the due-date field on the Edit Campaign form.
	 *
	 * @param \WP_Term $term The term being edited.
	 */
	public function render_edit_term_fields( \WP_Term $term ): void {
		$due_date = self::get_campaign_due_date( (int) $term->term_id );
		?>
		<tr class="form-field">
			<th scope="row">
				<label for="dpma_campaign_due_date"><?php esc_html_e( 'Due Date', 'dantian-policy-management' ); ?></label>
			</th>
			<td>
				<input type="date" id="dpma_campaign_due_date" name="dpma_campaign_due_date" value="<?php echo esc_attr( $due_date ); ?>">
				<p class="description"><?php esc_html_e( 'Optional completion deadline. Displayed on the Compliance Overview dashboard.', 'dantian-policy-management' ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Save the due-date term meta.
	 *
	 * Fires on both `created_{taxonomy}` and `edited_{taxonomy}`, which also fire
	 * for Quick Edit and any programmatic `wp_update_term()`. Those requests
	 * carry no due-date field, so a missing field means "leave the stored date
	 * alone"; only a submitted field is written (blank removes the date).
	 * The hooks carry no nonce, so the fields are read through
	 * Request::term_form_field(), which checks the nonce the Add / Edit Term
	 * form carried; this method adds the capability and the form-action check.
	 *
	 * @param int $term_id Term ID.
	 */
	public function save_term_fields( int $term_id ): void {
		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) ) {
			return;
		}

		// Only the Add (`add-tag`) and Edit (`editedtag`) term forms submit the
		// due-date field; Quick Edit (`inline-save-tax`) and other callers do not.
		$action = sanitize_key( (string) Request::term_form_field( $term_id, 'action' ) );
		$raw    = Request::term_form_field( $term_id, 'dpma_campaign_due_date' );
		if ( ! in_array( $action, array( 'add-tag', 'editedtag' ), true ) || null === $raw ) {
			return;
		}

		if ( '' === $raw ) {
			delete_term_meta( $term_id, 'dpma_campaign_due_date' );
			return;
		}

		// Accept only a real YYYY-MM-DD calendar date; a malformed or impossible
		// value never overwrites a good date.
		$due = self::sanitize_due_date( $raw );
		if ( '' === $due ) {
			return;
		}

		update_term_meta( $term_id, 'dpma_campaign_due_date', $due );
	}

	/**
	 * The one rule for a campaign due date, shared by the term form and the
	 * registered term meta (so a REST or update_term_meta() write obeys it too).
	 *
	 * A due date is a real calendar day in `Y-m-d`: the shape alone is not enough
	 * (`2026-02-30`, `2026-99-99`), so the parsed date must format back to the
	 * input unchanged.
	 *
	 * @param mixed $raw Submitted value.
	 * @return string The date, or '' when it is not a real calendar date.
	 */
	public static function sanitize_due_date( $raw ): string {
		if ( ! is_scalar( $raw ) ) {
			return '';
		}

		$raw = sanitize_text_field( (string) $raw );
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
			return '';
		}

		$day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $raw, new \DateTimeZone( 'UTC' ) );
		if ( false === $day || $day->format( 'Y-m-d' ) !== $raw ) {
			return '';
		}

		return $raw;
	}

	// -------------------------------------------------------------------------
	// Campaign list table columns
	// -------------------------------------------------------------------------

	/**
	 * Add Due Date and Documents columns to the campaign list table.
	 *
	 * @param array<string,string> $columns Default columns.
	 * @return array<string,string>
	 */
	public function add_term_columns( array $columns ): array {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'name' === $key ) {
				$new['campaign_doc_count'] = __( 'Documents', 'dantian-policy-management' );
				$new['campaign_due_date']  = __( 'Due Date', 'dantian-policy-management' );
				$new['campaign_status']    = __( 'Status', 'dantian-policy-management' );
			}
		}
		return $new;
	}

	/**
	 * Render custom column cells in the campaign list table.
	 *
	 * @param string $content Default cell content.
	 * @param string $column  Column slug.
	 * @param int    $term_id Term ID.
	 * @return string
	 */
	public function render_term_column( string $content, string $column, int $term_id ): string {
		if ( 'campaign_doc_count' === $column ) {
			$term = get_term( $term_id, self::TAXONOMY );
			if ( ! $term instanceof \WP_Term ) {
				return esc_html( '0' );
			}

			// PF-F20-1: a campaign without children shows the count core already
			// maintains for it (published documents of the attached post type).
			// get_term() is served from the term cache the list table primed, and
			// get_term_children() reads the cached hierarchy, so this is no query
			// at all and no ceiling.
			$children = get_term_children( $term_id, self::TAXONOMY );
			if ( ! is_array( $children ) || array() === $children ) {
				return esc_html( (string) (int) $term->count );
			}

			// A parent campaign includes its children's documents, and a document
			// held by both counts once, which the term's own count cannot say.
			return esc_html( (string) self::parent_document_count( $term_id ) );
		}

		if ( 'campaign_due_date' === $column ) {
			$due = self::get_campaign_due_date( $term_id );
			if ( '' === $due ) {
				return '&mdash;';
			}
			$class = self::classify_due_date( $due );
			if ( 'overdue' === $class['status'] ) {
				return '<span class="dpma-campaign-due-overdue">'
					. sprintf(
						/* translators: %s: the campaign due date. */
						esc_html__( '%s (overdue)', 'dantian-policy-management' ),
						esc_html( $due )
					)
					. '</span>';
			}
			if ( 'soon' === $class['status'] ) {
				return '<span class="dpma-campaign-due-soon">' . esc_html( $due ) . '</span>';
			}
			return esc_html( $due );
		}

		if ( 'campaign_status' === $column ) {
			if ( self::is_campaign_archived( $term_id ) ) {
				return '<span class="dpma-campaign-status-archived">' . esc_html__( 'Archived', 'dantian-policy-management' ) . '</span>';
			}
			return '<span class="dpma-campaign-status-active">' . esc_html__( 'Active', 'dantian-policy-management' ) . '</span>';
		}

		return $content;
	}

	// -------------------------------------------------------------------------
	// Static helpers
	// -------------------------------------------------------------------------

	/**
	 * Distinct published documents in a parent campaign and its child campaigns.
	 *
	 * The first parent asked for loads every parent campaign of the site and counts
	 * them in one membership read, so a list page of parents costs two queries
	 * however many rows it shows. A parent the list does not know (created while
	 * the request ran) is counted on its own.
	 *
	 * @param int $term_id Parent campaign term ID.
	 * @return int
	 */
	private static function parent_document_count( int $term_id ): int {
		$blog_id = get_current_blog_id();

		if ( ! isset( self::$parent_document_counts[ $blog_id ] ) ) {
			self::$parent_document_counts[ $blog_id ] = array();

			$parents = get_terms(
				array(
					'taxonomy'   => self::TAXONOMY,
					'hide_empty' => false,
					'fields'     => 'id=>parent',
				)
			);
			if ( is_array( $parents ) ) {
				$parent_ids = array_values( array_unique( array_filter( array_map( 'intval', $parents ) ) ) );
				foreach ( self::get_campaign_document_ids_bulk( $parent_ids ) as $parent_id => $document_ids ) {
					self::$parent_document_counts[ $blog_id ][ (int) $parent_id ] = count( $document_ids );
				}
			}
		}

		if ( ! isset( self::$parent_document_counts[ $blog_id ][ $term_id ] ) ) {
			$own = self::get_campaign_document_ids_bulk( array( $term_id ) );
			self::$parent_document_counts[ $blog_id ][ $term_id ] = count( $own[ $term_id ] ?? array() );
		}

		return self::$parent_document_counts[ $blog_id ][ $term_id ];
	}

	/**
	 * Get the due date for a campaign, or '' if not set.
	 *
	 * @param int $campaign_id Campaign term ID.
	 * @return string YYYY-MM-DD or ''.
	 */
	public static function get_campaign_due_date( int $campaign_id ): string {
		$val = get_term_meta( $campaign_id, 'dpma_campaign_due_date', true );
		return is_string( $val ) ? $val : '';
	}

	/**
	 * Classify a campaign due date against the site's calendar.
	 *
	 * A due date is a calendar day the admin typed in the site's own timezone, so
	 * it is compared with the site's current day (not the UTC day) and the days
	 * left are whole calendar days between the two dates, which a DST change or a
	 * UTC-instant difference cannot skew.
	 *
	 * @param string $due       Due date, `Y-m-d`.
	 * @param string $today_ymd Today on the site calendar, `Y-m-d`; '' = now.
	 * @return array{status:string,days:int} Status is `overdue`, `soon` (due within 14 days, including today) or `later`; days is negative once overdue.
	 */
	public static function classify_due_date( string $due, string $today_ymd = '' ): array {
		if ( '' === $today_ymd ) {
			$today_ymd = Clock::today();
		}

		$utc       = new \DateTimeZone( 'UTC' );
		$due_day   = \DateTimeImmutable::createFromFormat( '!Y-m-d', $due, $utc );
		$today_day = \DateTimeImmutable::createFromFormat( '!Y-m-d', $today_ymd, $utc );
		if ( false === $due_day || false === $today_day ) {
			return array(
				'status' => 'later',
				'days'   => 0,
			);
		}

		$days = (int) $today_day->diff( $due_day )->format( '%r%a' );
		if ( $days < 0 ) {
			$status = 'overdue';
		} else {
			$status = $days <= 14 ? 'soon' : 'later';
		}

		return array(
			'status' => $status,
			'days'   => $days,
		);
	}

	/**
	 * Return whether a campaign is archived.
	 *
	 * @param int $campaign_id Campaign term ID.
	 * @return bool
	 */
	public static function is_campaign_archived( int $campaign_id ): bool {
		$val = get_term_meta( $campaign_id, 'dpma_campaign_archived', true );
		return ! empty( $val );
	}

	// -------------------------------------------------------------------------
	// Row actions — Clone and Archive/Restore
	// -------------------------------------------------------------------------

	/**
	 * Add Clone and Archive/Restore row actions to the campaign list table.
	 *
	 * @param array<string,string> $actions Default row actions.
	 * @param \WP_Term             $term    The campaign term.
	 * @return array<string,string>
	 */
	public function add_row_actions( array $actions, \WP_Term $term ): array {
		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) ) {
			return $actions;
		}

		$clone_url = add_query_arg(
			array(
				'action'   => 'dpma_clone_campaign',
				'term_id'  => $term->term_id,
				'_wpnonce' => wp_create_nonce( 'dpma_clone_campaign_' . $term->term_id ),
			),
			admin_url( 'admin-post.php' )
		);

		$actions['clone'] = '<a href="' . esc_url( $clone_url ) . '">' . esc_html__( 'Clone', 'dantian-policy-management' ) . '</a>';

		$is_archived   = self::is_campaign_archived( $term->term_id );
		$archive_label = $is_archived ? __( 'Restore', 'dantian-policy-management' ) : __( 'Archive', 'dantian-policy-management' );
		$archive_key   = $is_archived ? 'restore' : 'archive';

		// The link names the state it sets, and the nonce is bound to it: a repeated
		// or stale click then repeats the outcome the user chose instead of reversing it.
		$archive_url = add_query_arg(
			array(
				'action'   => 'dpma_toggle_archive_campaign',
				'term_id'  => $term->term_id,
				'state'    => $archive_key,
				'_wpnonce' => wp_create_nonce( 'dpma_campaign_' . $archive_key . '_' . $term->term_id ),
			),
			admin_url( 'admin-post.php' )
		);

		$actions[ $archive_key ] = '<a href="' . esc_url( $archive_url ) . '">' . esc_html( $archive_label ) . '</a>';

		return $actions;
	}

	/**
	 * Whether a campaign row-action request may proceed.
	 *
	 * Gates a Clone / Archive request on the feature being on, the nonce bound to
	 * the term, and the class capability; dies with the standard message
	 * otherwise.
	 *
	 * @param string $nonce_prefix Nonce action prefix; the term ID is appended.
	 * @return int The campaign term ID.
	 */
	private function authorise_row_action( string $nonce_prefix ): int {
		// The ID only names the nonce action checked below.
		$term_id = Request::get_id( 'term_id' );

		if ( ! $term_id
			|| ! check_admin_referer( $nonce_prefix . $term_id )
			|| ! current_user_can( 'dpma_manage_acknowledgements' )
			|| ! Feature_Flags::is_ack_campaigns_enabled()
		) {
			Refusal::deny( __( 'You are not allowed to perform this action.', 'dantian-policy-management' ) );
		}

		return $term_id;
	}

	/**
	 * Queue the outcome for the campaign list, redirect back to it, then stop.
	 *
	 * The outcome travels as a one-shot server-side notice, not as query args.
	 *
	 * @param string              $code        Outcome code (cloned, clone_failed, clone_recent, archived, restored).
	 * @param array<string,mixed> $notice_args Small values the notice needs (counts).
	 */
	private function redirect_to_campaign_list( string $code, array $notice_args = array() ): void {
		$document_cpt = Content_Keys::document();
		Redirect_Notice::queue( 'edit-' . self::TAXONOMY, $code, $notice_args );
		wp_safe_redirect(
			add_query_arg(
				array(
					'orderby' => 'id',
					'order'   => 'desc',
				),
				admin_url( 'edit-tags.php?taxonomy=' . self::TAXONOMY . '&post_type=' . $document_cpt )
			)
		);
		exit;
	}

	/**
	 * Pick a campaign name for a clone that no existing term already uses.
	 *
	 * `wp_insert_term()` refuses a duplicate name, so the first copy is
	 * "Name (Copy)" and later copies of the same source count up
	 * ("Name (Copy 2)", "Name (Copy 3)", ...).
	 *
	 * @param string $source_name Name of the campaign being cloned.
	 * @return string
	 */
	private static function unique_copy_name( string $source_name ): string {
		/* translators: %s: the name of the campaign being cloned. */
		$name = sprintf( __( '%s (Copy)', 'dantian-policy-management' ), $source_name );

		for ( $n = 2; $n <= 100; $n++ ) {
			if ( ! term_exists( $name, self::TAXONOMY ) ) {
				break;
			}
			/* translators: 1: campaign name, 2: copy number */
			$name = sprintf( __( '%1$s (Copy %2$d)', 'dantian-policy-management' ), $source_name, $n );
		}

		return $name;
	}

	/**
	 * Seconds after a clone during which the same user cloning the same
	 * campaign again is treated as a replay of the link, not a new request.
	 */
	private const CLONE_REPLAY_WINDOW = 15;

	/**
	 * Transient name of the replay window for one user cloning one campaign.
	 *
	 * @param int $term_id Source campaign term ID.
	 * @return string
	 */
	private static function clone_claim_key( int $term_id ): string {
		return 'dpma_clone_campaign_' . get_current_user_id() . '_' . $term_id;
	}

	/**
	 * Handle the Clone campaign admin-post action.
	 *
	 * Duplicates the term name, due date, and document assignments. The copy is
	 * a standalone, top-level campaign holding the source's effective document
	 * set: the source's own documents and those of its child campaigns, the
	 * same roll-up the reports show. The new campaign is created as Active
	 * regardless of the source's state. Every such document is copied whatever
	 * its status, except documents the user cannot edit, which are skipped and
	 * counted in the notice.
	 *
	 * The link is a nonce'd GET (like core's row actions), so a double-click or
	 * a reload replays it; the same user cloning the same campaign inside
	 * {@see self::CLONE_REPLAY_WINDOW} seconds is refused with a notice instead
	 * of making a second copy.
	 */
	public function handle_clone_campaign(): void {
		$term_id = $this->authorise_row_action( 'dpma_clone_campaign_' );

		$source = get_term( $term_id, self::TAXONOMY );
		if ( ! $source instanceof \WP_Term ) {
			Refusal::deny( __( 'Campaign not found.', 'dantian-policy-management' ), 404 );
		}

		// One claim per (user, source) inside the replay window, taken under the
		// counter's mutex so two near-simultaneous requests cannot both pass. A
		// claim that cannot be counted is refused as well.
		$claim_key = self::clone_claim_key( $term_id );
		if ( ! Atomic::reserve( $claim_key, 1, 1, self::CLONE_REPLAY_WINDOW ) ) {
			$this->redirect_to_campaign_list( 'clone_recent' );
			return;
		}

		$new_term = wp_insert_term( self::unique_copy_name( $source->name ), self::TAXONOMY );
		if ( is_wp_error( $new_term ) ) {
			Atomic::give_back( $claim_key, 1 ); // Nothing was made, so a retry is not a replay.
			$this->redirect_to_campaign_list( 'clone_failed' );
			return;
		}

		$new_term_id = (int) $new_term['term_id'];

		// Copy due date; leave the new campaign's due date blank if source has none.
		$due_date = self::get_campaign_due_date( $term_id );
		if ( '' !== $due_date ) {
			update_term_meta( $new_term_id, 'dpma_campaign_due_date', $due_date );
		}

		// Assign the source's effective documents to the new campaign: its own and
		// its child campaigns', since a parent campaign includes its children's
		// documents. Read the term relationships directly: get_campaign_document_ids()
		// is a published-only reporting query and would drop drafts and private
		// documents.
		$own = get_objects_in_term( $term_id, self::TAXONOMY );
		$own = is_array( $own ) ? array_map( 'intval', $own ) : array();

		$inherited = array();
		$children  = get_term_children( $term_id, self::TAXONOMY );
		if ( is_array( $children ) && array() !== $children ) {
			$from_children = get_objects_in_term( array_map( 'intval', $children ), self::TAXONOMY );
			$inherited     = is_array( $from_children ) ? array_diff( array_map( 'intval', $from_children ), $own ) : array();
		}

		$assigned      = array_values( array_unique( array_merge( $own, $inherited ) ) );
		$from_children = count( array_unique( $inherited ) );
		$skipped       = 0;

		if ( array() !== $assigned ) {
			// PF-F20-2: one assignment per document used to cost an unprimed post
			// read (current_user_can( 'edit_post' ), wp_set_post_terms()) and a
			// term recount each. Read every post in one query up front (terms and
			// meta are not needed), and recount the two terms once, after the loop,
			// instead of once per document. try/finally so counting is never left
			// deferred for the rest of the request; a caller's deferral is left in
			// place rather than released (OOS-06).
			_prime_post_caches( $assigned, false, false );
			$was_deferred = (bool) wp_defer_term_counting();
			wp_defer_term_counting( true );
			try {
				foreach ( $assigned as $doc_id ) {
					if ( ! current_user_can( 'edit_post', $doc_id ) ) {
						++$skipped;
						continue;
					}
					wp_set_post_terms( $doc_id, array( $new_term_id ), self::TAXONOMY, true );
				}
			} finally {
				if ( ! $was_deferred ) {
					wp_defer_term_counting( false );
				}
			}
		}

		$notice_args = array();
		if ( $skipped > 0 ) {
			$notice_args['skipped'] = $skipped;
		}
		if ( $from_children > 0 ) {
			$notice_args['from_children'] = $from_children;
		}

		$this->redirect_to_campaign_list( 'cloned', $notice_args );
	}

	/**
	 * Handle the Archive / Restore campaign admin-post action.
	 *
	 * Sets the dpma_campaign_archived term meta flag to the state the request
	 * names (`archive` or `restore`) and redirects back. A request for the state
	 * the campaign already holds changes nothing, so a double-click or a stale
	 * list page cannot reverse the action.
	 */
	public function handle_toggle_archive(): void {
		$state = Request::get_key( 'state', array( 'archive', 'restore' ) );
		if ( '' === $state ) {
			Refusal::deny( __( 'Invalid campaign action.', 'dantian-policy-management' ), 400 );
		}

		$term_id = $this->authorise_row_action( 'dpma_campaign_' . $state . '_' );

		$term = get_term( $term_id, self::TAXONOMY );
		if ( ! $term instanceof \WP_Term ) {
			Refusal::deny( __( 'Campaign not found.', 'dantian-policy-management' ), 404 );
		}

		$is_archived = self::is_campaign_archived( $term_id );
		if ( 'archive' === $state && ! $is_archived ) {
			update_term_meta( $term_id, 'dpma_campaign_archived', '1' );
		} elseif ( 'restore' === $state && $is_archived ) {
			delete_term_meta( $term_id, 'dpma_campaign_archived' );
		}

		$this->redirect_to_campaign_list( 'archive' === $state ? 'archived' : 'restored' );
	}

	/**
	 * Keep archived campaigns from receiving new document assignments.
	 *
	 * The Campaigns meta box only offers an archived campaign to a document that
	 * is already in it, but a hand-posted `tax_input`, Quick Edit's checklist and
	 * any code path write terms without that list. This enforces the rule at the
	 * write: a campaign newly added by the call that is archived is removed again.
	 * An archived campaign the document already held (`$old_tt_ids`) is left alone,
	 * because the meta box re-posts it on every save.
	 *
	 * @param int                   $object_id  Object (document) ID.
	 * @param array<int|string>|int $terms      Terms as passed to the writer.
	 * @param int[]                 $tt_ids     Term taxonomy IDs now assigned.
	 * @param string                $taxonomy   Taxonomy slug.
	 * @param bool                  $append     Whether the terms were appended.
	 * @param int[]                 $old_tt_ids Term taxonomy IDs assigned before the call.
	 */
	public function drop_archived_campaigns_from_assignment( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt_ids ): void {
		static $running = false;

		if ( self::TAXONOMY !== $taxonomy || $running ) {
			return;
		}

		$added = array_values( array_diff( array_map( 'intval', (array) $tt_ids ), array_map( 'intval', (array) $old_tt_ids ) ) );
		if ( array() === $added ) {
			return;
		}

		// A clone writes one term per document, and each write clears the term query
		// cache, so asking get_terms() every time is a query per document. Resolve
		// only the term taxonomy IDs not yet seen this request.
		$blog_id = get_current_blog_id();
		$unknown = array_values(
			array_filter(
				$added,
				static fn( int $tt_id ): bool => ! isset( self::$term_ids_by_tt_id[ $blog_id ][ $tt_id ] )
			)
		);
		if ( array() !== $unknown ) {
			$found = get_terms(
				array(
					'taxonomy'         => self::TAXONOMY,
					'term_taxonomy_id' => $unknown,
					'hide_empty'       => false,
				)
			);
			if ( ! is_array( $found ) ) {
				return;
			}
			foreach ( $found as $found_term ) {
				if ( $found_term instanceof \WP_Term ) {
					self::$term_ids_by_tt_id[ $blog_id ][ (int) $found_term->term_taxonomy_id ] = (int) $found_term->term_id;
				}
			}
		}

		$archived = array();
		foreach ( $added as $tt_id ) {
			$term_id = self::$term_ids_by_tt_id[ $blog_id ][ $tt_id ] ?? 0;
			if ( $term_id > 0 && self::is_campaign_archived( $term_id ) ) {
				$archived[] = $term_id;
			}
		}
		if ( array() === $archived ) {
			return;
		}

		// The removal writes through the same term API; do not re-enter.
		$running = true;
		try {
			wp_remove_object_terms( (int) $object_id, $archived, self::TAXONOMY );
		} finally {
			$running = false;
		}
	}

	/**
	 * Render admin notices on the campaign list table screen.
	 *
	 * Takes the one-shot notice queued by the clone/archive/restore redirect
	 * and outputs a dismissible notice.
	 */
	public function render_admin_notices(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'edit-' . self::TAXONOMY !== $screen->id ) {
			return;
		}

		$notice = Redirect_Notice::take( 'edit-' . self::TAXONOMY );
		if ( null === $notice ) {
			return;
		}
		$msg = $notice['code'];

		$notices = array(
			'cloned'   => __( 'Campaign cloned successfully.', 'dantian-policy-management' ),
			'archived' => __( 'Campaign archived.', 'dantian-policy-management' ),
			'restored' => __( 'Campaign restored.', 'dantian-policy-management' ),
		);

		if ( 'clone_failed' === $msg ) {
			echo '<div class="notice notice-error is-dismissible"><p>' . esc_html__( 'The campaign could not be cloned.', 'dantian-policy-management' ) . '</p></div>';
			return;
		}

		if ( 'clone_recent' === $msg ) {
			echo '<div class="notice notice-warning is-dismissible"><p>' . esc_html__( 'This campaign was only just cloned. Wait a few seconds before cloning it again.', 'dantian-policy-management' ) . '</p></div>';
			return;
		}

		if ( ! isset( $notices[ $msg ] ) ) {
			return;
		}

		$text          = $notices[ $msg ];
		$skipped       = absint( $notice['args']['skipped'] ?? 0 );
		$from_children = absint( $notice['args']['from_children'] ?? 0 );
		if ( 'cloned' === $msg && $from_children > 0 ) {
			$text .= ' ' . sprintf(
				/* translators: %d: number of documents */
				_n(
					'%d document came from a child campaign.',
					'%d documents came from child campaigns.',
					$from_children,
					'dantian-policy-management'
				),
				$from_children
			);
		}
		if ( 'cloned' === $msg && $skipped > 0 ) {
			$text .= ' ' . sprintf(
				/* translators: %d: number of documents */
				_n(
					'%d document was not copied because you cannot edit it.',
					'%d documents were not copied because you cannot edit them.',
					$skipped,
					'dantian-policy-management'
				),
				$skipped
			);
		}

		echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}


	/**
	 * Render the Campaigns meta box — a checkbox list of available campaigns.
	 *
	 * Uses the standard `tax_input[taxonomy][]` name so WP core handles saving
	 * on post update without a custom save_post hook. A hidden value="0" ensures
	 * all terms are removed when no checkboxes are checked.
	 *
	 * @param \WP_Post $post The current document being edited.
	 */
	public function render_campaigns_meta_box( \WP_Post $post ): void {
		$tax_name = self::TAXONOMY;
		$terms    = self::get_campaign_terms( true ); // Archived ones too: the filter below needs the flag.
		$assigned = self::get_document_campaign_ids( $post->ID );

		// An archived campaign is offered only while the document is still in it.
		// The box posts the full set, so hiding an assigned one would unassign it
		// on the next save.
		$offered = array_values(
			array_filter(
				$terms,
				static fn( $term ) => in_array( (int) $term->term_id, $assigned, true ) || ! self::is_campaign_archived( (int) $term->term_id )
			)
		);

		// The link goes to a screen that needs the taxonomy's manage_terms
		// capability; read the registered capability rather than repeating it, and
		// show anyone else plain text instead of a link that ends on a refusal.
		$tax_object = get_taxonomy( $tax_name );
		$can_create = is_object( $tax_object ) && current_user_can( $tax_object->cap->manage_terms );
		?>
		<div class="dpma-meta-field">
			<?php if ( empty( $offered ) ) : ?>
				<p class="description">
					<?php
					if ( array() !== $terms ) {
						// Campaigns exist, but every one is archived and none holds this document.
						if ( $can_create ) {
							esc_html_e( 'All campaigns are archived. Restore one on the Campaigns screen to assign documents.', 'dantian-policy-management' );
						} else {
							esc_html_e( 'All campaigns are archived. Ask an acknowledgements manager to restore one.', 'dantian-policy-management' );
						}
					} elseif ( $can_create ) {
						printf(
							wp_kses(
								/* translators: %s: URL of the Add Campaign screen */
								__( 'No campaigns yet. <a href="%s">Create a campaign</a> to assign documents.', 'dantian-policy-management' ),
								array( 'a' => array( 'href' => array() ) )
							),
							esc_url(
								add_query_arg(
									array(
										'taxonomy'  => $tax_name,
										'post_type' => Content_Keys::document(),
									),
									admin_url( 'edit-tags.php' )
								)
							)
						);
					} else {
						esc_html_e( 'No campaigns yet. Ask an acknowledgements manager to create one.', 'dantian-policy-management' );
					}
					?>
				</p>
			<?php else : ?>
				<input type="hidden"
					name="tax_input[<?php echo esc_attr( $tax_name ); ?>][]"
					value="0" />
				<fieldset>
					<legend class="screen-reader-text">
						<?php esc_html_e( 'Assign to acknowledgement campaigns', 'dantian-policy-management' ); ?>
					</legend>
					<?php foreach ( $offered as $term ) : ?>
						<?php $in_campaign = in_array( (int) $term->term_id, $assigned, true ); ?>
						<label>
							<input type="checkbox"
								name="tax_input[<?php echo esc_attr( $tax_name ); ?>][]"
								value="<?php echo esc_attr( (string) $term->term_id ); ?>"
								<?php checked( $in_campaign ); ?>>
							<?php
							if ( self::is_campaign_archived( (int) $term->term_id ) ) {
								echo esc_html(
									sprintf(
										/* translators: %s: campaign name */
										__( '%s (archived)', 'dantian-policy-management' ),
										$term->name
									)
								);
							} else {
								echo esc_html( $term->name );
							}
							?>
						</label>
					<?php endforeach; ?>
				</fieldset>
			<?php endif; ?>
		</div>
		<?php
	}
}
