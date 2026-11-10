<?php
/**
 * Meta Fields — Meta box rendering
 *
 * Extracted from class-meta-fields.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-approver-rule.php';

trait Meta_Fields_Metaboxes_Trait {

	/**
	 * Most users the Approved By and Author dropdowns list. The query asks for one
	 * more so a surplus row proves the list is incomplete and a hint says so.
	 */
	private const USER_CHOICE_LIMIT = 200;

	/**
	 * Most documents the Superseded By select lists (the same ceiling as the other
	 * selectors). supersede_candidates() asks for one more, so a surplus row proves
	 * the list is incomplete and a hint says so.
	 */
	private const DOCUMENT_CHOICE_LIMIT = 200;

	/**
	 * Per-request memo of supersede_candidates(), keyed by "document ID|user ID".
	 *
	 * @var array<string, array<int, string>>
	 */
	private array $supersede_candidates_memo = array();

	/**
	 * Per-request memo of whether supersede_candidates() was cut short, keyed by "document ID|user ID".
	 *
	 * @var array<string, bool>
	 */
	private array $supersede_truncated_memo = array();

	/**
	 * S63-02 — per-request memo of changelog_choices_data(), keyed by "approver IDs|user ID".
	 *
	 * @var array<string, array{choices: array{approvers: array, authors: array}, truncated: bool}>
	 */
	private array $changelog_choices_memo = array();

	/**
	 * Add meta boxes to document and FAQ edit screens
	 */
	public function add_meta_boxes(): void {
		// Document meta boxes.
		//
		// R-03: the governance fields (owner, confidentiality, audience, portal
		// order, risk, review schedule, status) are edited in the block editor's
		// "Governance" sidebar panel (assets/js/admin/governance-panel.js), which
		// writes them as REST post meta. These two boxes therefore serve the
		// classic editor only: `__back_compat_meta_box` makes do_meta_boxes()
		// skip them in the block editor, so the bottom metabox drawer no longer
		// holds a second, hidden copy of the same fields.
		add_meta_box(
			'dpma_document_settings',
			__( 'Document Settings', 'dantian-policy-management' ),
			array( $this, 'render_settings_meta_box' ),
			$this->document_cpt,
			'side',
			'high',
			array( '__back_compat_meta_box' => true )
		);

		if ( Feature_Flags::is_ack_system_enabled() ) {
			// F-UXR-02 Stage 3: a single full-width authoring box for the
			// acknowledgement CONTENT (intro + statement) and the comprehension
			// quiz. F-S57-04: always shown, because it also holds the classic
			// editor's only control for the requirement itself. FREE-L11: classic
			// editor only — the block editor edits the same settings in the
			// Acknowledgement panel and its content & quiz modal over REST
			// (ack-content-modal.js), so `__back_compat_meta_box` keeps this box
			// out of its metabox area.
			add_meta_box(
				'dpma_acknowledgement_settings',
				__( 'Acknowledgement Content & Comprehension', 'dantian-policy-management' ),
				array( $this, 'render_acknowledgement_meta_box' ),
				$this->document_cpt,
				'normal',
				'high',
				array( '__back_compat_meta_box' => true )
			);

			// Campaigns: its own box in both editors. It used to be folded
			// into the content box above; that box is classic-only now, and the
			// campaign taxonomy has no REST surface, so the assignment keeps the
			// core `tax_input` POST it always had (no Free handler involved).
			if ( \Dpma\Feature_Flags::is_ack_campaigns_enabled() ) {
				add_meta_box(
					'dpma_ack_campaigns',
					__( 'Campaigns', 'dantian-policy-management' ),
					array( $this, 'render_ack_campaigns_meta_box' ),
					$this->document_cpt,
					'side',
					'default'
				);
			}
		}

		if ( (bool) get_option( 'dpma_enable_versioning', true ) ) {
			// FREE-L11: classic editor only. The block editor authors the
			// changelog entry in its Version panel (version-panel.js), sent with
			// the REST save as `dpma_version_intent`, and shows the Version
			// History / snapshots / rollback in the panel's Version history modal
			// (the same renderer: render_version_history_body()).
			add_meta_box(
				'dpma_versioning',
				__( 'Version & Changelog', 'dantian-policy-management' ),
				array( $this, 'render_versioning_meta_box' ),
				$this->document_cpt,
				'normal',
				'high',
				array( '__back_compat_meta_box' => true )
			);
		}

		add_meta_box(
			'dpma_document_compliance',
			__( 'Compliance & Status', 'dantian-policy-management' ),
			array( $this, 'render_compliance_meta_box' ),
			$this->document_cpt,
			'side',
			'default',
			array( '__back_compat_meta_box' => true )
		);

		// Related documents. Classic editor only: the block editor
		// edits the same list in its "Related documents" sidebar panel.
		add_meta_box(
			'dpma_related_documents',
			__( 'Related documents', 'dantian-policy-management' ),
			array( $this, 'render_related_documents_meta_box' ),
			$this->document_cpt,
			'side',
			'default',
			array( '__back_compat_meta_box' => true )
		);

		// Effective From + "Schedule this update". Classic editor only (FREE-L11,
		// owner decision Q1, superseding R-03 consequence 3): the block editor
		// sets both in its Version panel, and they travel with its REST save in
		// the `dpma_version_intent` schedule part, which the scheduler
		// (Versioning::maybe_schedule_pending_version()) reads in that request.
		add_meta_box(
			'dpma_document_effective',
			__( 'Effective date & scheduling', 'dantian-policy-management' ),
			array( $this, 'render_effective_date_meta_box' ),
			$this->document_cpt,
			'side',
			'default',
			array( '__back_compat_meta_box' => true )
		);

		// FAQ meta boxes. The question and answer are the post title and content.
		add_meta_box(
			'dpma_faq_settings',
			__( 'FAQ Settings', 'dantian-policy-management' ),
			array( $this, 'render_faq_settings_meta_box' ),
			$this->faq_cpt,
			'side',
			'default'
		);

		add_meta_box(
			'dpma_faq_source',
			__( 'Source Document', 'dantian-policy-management' ),
			array( $this, 'render_faq_source_meta_box' ),
			$this->faq_cpt,
			'side',
			'default'
		);
	}

	/**
	 * How a stored audience role that the site no longer has is named.
	 *
	 * @param string $role_slug Stored role key.
	 */
	private static function deleted_role_label( string $role_slug ): string {
		return sprintf(
			/* translators: %s: key of a user role that has been deleted from the site */
			__( '%s (deleted role)', 'dantian-policy-management' ),
			$role_slug
		);
	}

	/**
	 * Render document settings meta box
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_settings_meta_box( \WP_Post $post ): void {
		// Classic editor only (`__back_compat_meta_box`), so this nonce prints
		// once per form. The block editor needs none (FREE-L11): no Free box
		// renders there, and its REST save carries the versioning input as
		// the `dpma_version_intent` field.
		wp_nonce_field( 'dpma_save_meta', 'dpma_meta_nonce' );
		// F-S31-03 — the save authorises every governance key through
		// edit_post_meta (the rule REST applies); a user it would refuse sees the
		// fields read-only, and no marker is posted for them.
		$can_edit = current_user_can( 'edit_post_meta', $post->ID, 'dpma_confidentiality' );
		$this->open_governance_fieldset( $can_edit, 'dpma_governance_settings_fields' );

		// review_cycle + next_review_date live in the Compliance & Status box
		// (render_compliance_meta_box()), not here.
		// D-8 — the list as stored, from whichever record is current.
		$audience        = Audience_Store::editable( $post->ID );
		$owner           = get_post_meta( $post->ID, 'dpma_document_owner', true );
		$default_level   = (string) get_option( 'dpma_default_confidentiality_level', 'restricted' );
		// F23-07 — an empty stored value is the real "Unclassified" choice, so only a
		// document with NO stored value falls back to the site default. `?:` could not
		// tell the two apart and re-selected the default on every render.
		$confidentiality = metadata_exists( 'post', $post->ID, 'dpma_confidentiality' )
			? (string) get_post_meta( $post->ID, 'dpma_confidentiality', true )
			: $default_level;

		$roles = wp_roles()->roles;
		?>
		<div class="dpma-meta-field dpma-admin-root">
			<label for="dpma_confidentiality"><?php esc_html_e( 'Confidentiality', 'dantian-policy-management' ); ?></label>
			<select id="dpma_confidentiality" name="dpma_confidentiality" class="widefat">
				<option value="" <?php selected( $confidentiality, '' ); ?>><?php esc_html_e( '— Unclassified —', 'dantian-policy-management' ); ?></option>
				<option value="public" <?php selected( $confidentiality, 'public' ); ?>><?php esc_html_e( 'Public', 'dantian-policy-management' ); ?></option>
				<option value="internal" <?php selected( $confidentiality, 'internal' ); ?>><?php esc_html_e( 'Internal Use', 'dantian-policy-management' ); ?></option>
				<option value="confidential" <?php selected( $confidentiality, 'confidential' ); ?>><?php esc_html_e( 'Confidential', 'dantian-policy-management' ); ?></option>
				<option value="restricted" <?php selected( $confidentiality, 'restricted' ); ?>><?php esc_html_e( 'Restricted', 'dantian-policy-management' ); ?></option>
			</select>
			<p class="description"><?php esc_html_e( 'Public: anyone. Internal and Unclassified: every signed-in user. Restricted and Confidential: only the Target Audience roles, plus administrators, auditors and people who can edit it; with no Target Audience, only those people.', 'dantian-policy-management' ); ?></p>
		</div>

		<div class="dpma-meta-field dpma-admin-root">
			<label for="dpma_audience"><?php esc_html_e( 'Target Audience (Roles)', 'dantian-policy-management' ); ?></label>
			<fieldset>
				<legend class="screen-reader-text"><?php esc_html_e( 'Select target roles', 'dantian-policy-management' ); ?></legend>
				<?php foreach ( $roles as $role_slug => $role_data ) : ?>
					<label>
						<input type="checkbox" name="dpma_audience[]" value="<?php echo esc_attr( $role_slug ); ?>" <?php checked( in_array( $role_slug, $audience, true ) ); ?>>
						<?php echo esc_html( translate_user_role( $role_data['name'] ) ); ?>
					</label>
				<?php endforeach; ?>
				<?php
				// J8 — a role deleted from the site still restricts the document.
				// It stays listed, ticked, so a save keeps it (the document stays
				// restricted) unless it is unticked on purpose.
				foreach ( array_diff( $audience, array_keys( $roles ) ) as $deleted_slug ) :
					?>
					<label>
						<input type="checkbox" name="dpma_audience[]" value="<?php echo esc_attr( $deleted_slug ); ?>" checked="checked">
						<?php echo esc_html( self::deleted_role_label( $deleted_slug ) ); ?>
					</label>
				<?php endforeach; ?>
			</fieldset>
			<?php
			// FREE-H3 — who can open it, from the saved level and audience (the
			// block editor's Governance panel shows the same readout live).
			$visible_to = Visibility::effective_audience_label( $confidentiality, $audience );
			?>
			<p class="<?php echo esc_attr( $visible_to['editors_only'] ? 'description dpma-governance__warning' : 'description' ); ?>"><?php echo esc_html( $visible_to['text'] ); ?></p>
		</div>

		<div class="dpma-meta-field dpma-admin-root">
			<label for="dpma_document_owner"><?php esc_html_e( 'Document Owner', 'dantian-policy-management' ); ?></label>
			<?php
			$owner_roles = get_option( 'dpma_document_owner_roles', array() );
			if ( ! empty( $owner_roles ) ) :
				?>
				<select name="dpma_document_owner" id="dpma_document_owner" class="widefat">
					<option value=""><?php esc_html_e( '— Select Owner —', 'dantian-policy-management' ); ?></option>
					<?php foreach ( $owner_roles as $slug => $label ) : ?>
						<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $owner, $slug ); ?>>
							<?php echo esc_html( $label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			<?php else : ?>
				<p class="description">
					<?php
					// RF-1/M-1: owner titles are configured on the User Management
					// tab, not the Features landing — deep-link there directly.
					printf(
						/* translators: 1: opening anchor tag, 2: closing anchor tag */
						esc_html__( 'No owner titles configured. %1$sAdd them under User Management%2$s.', 'dantian-policy-management' ),
						'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=users' ) ) . '">',
						'</a>'
					);
					?>
				</p>
			<?php endif; ?>
		</div>

		<?php
		// Review Cycle (days) and Next Review Date inputs live in the
		// Compliance & Status box (render_compliance_meta_box()). The save
		// logic in save_meta() reads these input names from $_POST
		// regardless of which meta box renders them.
		?>

		<div class="dpma-meta-field dpma-admin-root">
			<hr class="dpma-metabox-divider">
			<label for="dpma_menu_order"><?php esc_html_e( 'Portal order', 'dantian-policy-management' ); ?></label>
			<input
				type="number"
				id="dpma_menu_order"
				name="dpma_menu_order"
				value="<?php echo esc_attr( (string) (int) $post->menu_order ); ?>"
				class="small-text"
				min="0"
				step="1"
			/>
			<p class="description"><?php esc_html_e( 'Controls the reading order within the Docs Portal ([dpma_docs]). Use steps of 10 (0, 10, 20…) to leave room for new documents.', 'dantian-policy-management' ); ?></p>
		</div>
		<?php
		$this->close_governance_fieldset( $can_edit );
	}

	/**
	 * Open a classic governance box's fields (F-S31-03).
	 *
	 * Editable: prints the field-presence marker save_document_settings() looks
	 * for. Read-only: prints a notice and opens a disabled fieldset instead, so
	 * the fields show their stored values and none of them is submitted.
	 *
	 * F-S30-03 — each box prints its own marker (`dpma_governance_settings_fields`
	 * or `dpma_governance_compliance_fields`), so the save can tell which box was
	 * rendered and never reads a missing box as "cleared".
	 *
	 * @param bool   $can_edit Whether the current user may write these fields.
	 * @param string $marker   Field-presence marker name for this box.
	 * @return void
	 */
	private function open_governance_fieldset( bool $can_edit, string $marker ): void {
		if ( $can_edit ) {
			echo '<input type="hidden" name="' . esc_attr( $marker ) . '" value="1">';
			return;
		}
		echo '<p class="description">' . esc_html__( 'You can view these settings but not change them.', 'dantian-policy-management' ) . '</p>';
		echo '<fieldset class="dpma-meta-readonly" disabled><div class="dpma-admin-root">';
	}

	/**
	 * Close what {@see open_governance_fieldset()} opened.
	 *
	 * @param bool $can_edit Whether the current user may write these fields.
	 * @return void
	 */
	private function close_governance_fieldset( bool $can_edit ): void {
		if ( ! $can_edit ) {
			echo '</div></fieldset>';
		}
	}

	/**
	 * The whole rollback confirmation sentence for one version.
	 *
	 * F23-10 — the question used to reach the page as a fragment ("Are you sure you
	 * want to rollback to version") that rollback.js completed with the version
	 * number, so translators could not move the placeholder. This is one
	 * translatable sentence with the number in it; the Restore button carries it as
	 * `data-confirm`.
	 *
	 * @param string $version Version label being restored.
	 * @return string
	 */
	private function restore_confirmation_message( string $version ): string {
		return sprintf(
			/* translators: %s: version number being restored */
			__( 'Restore version %s? The current content will be backed up first.', 'dantian-policy-management' ),
			$version
		);
	}

	/**
	 * Risk tier => suggested review cycle in days.
	 *
	 * Shared by the classic Compliance & Status box (data-cycle-matrix, read by
	 * meta-fields.js) and the block-editor Governance panel config, so both
	 * surfaces suggest the same cycle. The editor UI seeds the review cycle
	 * from it only when the author has not overridden it, and never overwrites
	 * a hand-set value.
	 *
	 * F-S30-04 — derived from the cadence matrix with no filter of its own: the
	 * single seam is `dpma_risk_cadence_matrix` (applied by
	 * Document_Status::get_cadence_matrix()), which also drives the review
	 * reminders, so the suggested cycle and the reminder engine always agree.
	 *
	 * @return array<string,int> Tier => days.
	 */
	public function risk_review_cycle_matrix(): array {
		return array_map(
			static fn ( array $row ): int => (int) $row['review_cycle'],
			\Dpma\Document_Status::get_cadence_matrix()
		);
	}

	/**
	 * Published documents that can be chosen as "Superseded By" for $post_id.
	 *
	 * Shared by the classic Compliance & Status box and the block-editor
	 * Governance panel config. Capped at DOCUMENT_CHOICE_LIMIT — beyond this a
	 * flat select is unusable; {@see supersede_candidates_truncated()} says when
	 * the cap cut the list, and the linked document is always offered
	 * ({@see supersede_linked_outside_candidates()}).
	 *
	 * D-2 (F-S20-04) — the list is shown to the user editing the document, so it
	 * is a viewer query (`dpma_apply_visibility => true`): a user who may not
	 * view a document is neither offered it nor told its title. The audience
	 * bypass and the users who can edit every document see every one (the
	 * predicate's own rule). Titles are plain text from
	 * {@see Visibility::titles_for_viewer()}; escape at output.
	 *
	 * @param int $post_id Document being edited (excluded from the list).
	 * @return array<int,string> Document ID => plain-text title, ordered by title.
	 */
	public function supersede_candidates( int $post_id ): array {
		// Two classic boxes list the same candidates; query once per request and
		// viewer (the list depends on who asks).
		$memo_key = $post_id . '|' . get_current_user_id();
		if ( isset( $this->supersede_candidates_memo[ $memo_key ] ) ) {
			return $this->supersede_candidates_memo[ $memo_key ];
		}

		// F-S51-01 / S63-01 — only the titles are read. The query returns ids (still
		// filtered by the visibility predicate) and `ID, post_title` is read for them
		// in one projection, instead of hydrating up to 201 whole rows with their bodies.
		$docs = get_posts(
			array(
				'post_type'              => $this->document_cpt,
				'dpma_apply_visibility'  => true,
				'suppress_filters'       => false, // get_posts() suppresses filters by default; the visibility gate is one.
				'post_status'            => 'publish',
				// The cap, one probe row, and one more in case the document being edited is
				// among them: it is dropped in PHP below rather than by an `exclude` (NOT IN).
				'posts_per_page'         => self::DOCUMENT_CHOICE_LIMIT + 2,
				'no_found_rows'          => true,
				'fields'                 => 'ids',
				// Only the title is read, and it lives on the post row: skip the meta and term cache hydration.
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'orderby'                => 'title',
				'order'                  => 'ASC',
			)
		);

		// A document cannot supersede itself.
		$docs = array_values( array_diff( array_map( 'intval', $docs ), array( $post_id ) ) );

		$this->supersede_truncated_memo[ $memo_key ] = count( $docs ) > self::DOCUMENT_CHOICE_LIMIT;

		$ids = array_slice( $docs, 0, self::DOCUMENT_CHOICE_LIMIT );

		$candidates = Visibility::instance()->titles_for_viewer( $ids, Visibility::stored_titles_for( $ids ) );
		$this->supersede_candidates_memo[ $memo_key ] = $candidates;
		return $candidates;
	}

	/**
	 * Whether more documents qualified than supersede_candidates() lists.
	 *
	 * @param int $post_id Document being edited.
	 * @return bool
	 */
	public function supersede_candidates_truncated( int $post_id ): bool {
		$this->supersede_candidates( $post_id );
		return $this->supersede_truncated_memo[ $post_id . '|' . get_current_user_id() ] ?? false;
	}

	/**
	 * The hint shown under a Superseded By select whose list was cut short.
	 *
	 * @return string Translated, unescaped text (escape at output).
	 */
	public function supersede_truncated_notice(): string {
		return sprintf(
			/* translators: %d: number of documents listed. */
			_n(
				'Showing the first %d document (by title); a linked document is always listed.',
				'Showing the first %d documents (by title); a linked document is always listed.',
				self::DOCUMENT_CHOICE_LIMIT,
				'dantian-policy-management'
			),
			self::DOCUMENT_CHOICE_LIMIT
		);
	}

	/**
	 * The hint shown under a Related documents picker whose list was cut short.
	 *
	 * The picker draws on the same capped candidate list as Superseded By, but a
	 * linked document stays listed above it, so only the cap is worth saying.
	 *
	 * @return string Translated, unescaped text (escape at output).
	 */
	public function related_truncated_notice(): string {
		return sprintf(
			/* translators: %d: number of documents listed. */
			_n(
				'Showing the first %d document (by title); documents beyond that cannot be added from this list.',
				'Showing the first %d documents (by title); documents beyond that cannot be added from this list.',
				self::DOCUMENT_CHOICE_LIMIT,
				'dantian-policy-management'
			),
			self::DOCUMENT_CHOICE_LIMIT
		);
	}

	/**
	 * The stored "Superseded By" document when the candidate list does not carry it.
	 *
	 * The select's options are the candidate query, which is capped and published-
	 * only. A stored link outside it (past the cap, or no longer published) would
	 * have no option, the browser would post "", and the save would clear the link
	 * (F-S40-01). Both editors list this entry first, selected.
	 *
	 * D-2 (F-S40-03) — the link is kept whoever opens the editor, but its title
	 * passes the title filter: a document the viewer may not see is listed under
	 * its masked label ({@see Visibility::masked_title()}), so the save keeps the
	 * link and the title does not leak.
	 *
	 * @param int $post_id Document being edited.
	 * @return array<int,string> Document ID => plain-text title, mask, or "Document #ID"; empty when the link is listed already or unset.
	 */
	public function supersede_linked_outside_candidates( int $post_id ): array {
		$linked = max( 0, (int) get_post_meta( $post_id, 'dpma_superseded_by', true ) );
		if ( $linked <= 0 || $linked === $post_id ) {
			return array();
		}

		$candidates = $this->supersede_candidates( $post_id );
		if ( isset( $candidates[ $linked ] ) ) {
			return array();
		}

		$title = Visibility::instance()->titles_for_viewer( array( $linked ) )[ $linked ] ?? '';

		return array(
			$linked => '' !== $title
				? $title
				/* translators: %d: document ID */
				: sprintf( __( 'Document #%d', 'dantian-policy-management' ), $linked ),
		);
	}

	/**
	 * Render the "Related documents" box (classic editor).
	 *
	 * Already-linked documents are listed first, in their stored order, so a
	 * save keeps that order; a linked document outside the candidate list is
	 * still offered (and stays selected). The `dpma_related_documents_fields`
	 * marker tells save_document_settings() the box was posted.
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_related_documents_meta_box( \WP_Post $post ): void {
		$current    = Related_Documents::get_ids( (int) $post->ID );
		$candidates = $this->supersede_candidates( (int) $post->ID );
		$truncated  = $this->supersede_candidates_truncated( (int) $post->ID );

		// The truncation hint (when shown) describes the select as well as the help line.
		$described_by = $truncated ? 'dpma-related-documents-help dpma-related-documents-truncated' : 'dpma-related-documents-help';

		// D-2 (F-S40-03) — a linked document outside the candidate list is titled
		// through the batch title filter (one query for the rows): one the viewer
		// may not see stays listed and selected, under its masked label.
		$outside = Visibility::instance()->titles_for_viewer( array_diff( $current, array_keys( $candidates ) ) );

		$options = array();
		foreach ( $current as $doc_id ) {
			$options[ $doc_id ] = $candidates[ $doc_id ] ?? $outside[ $doc_id ] ?? '';
		}
		foreach ( $candidates as $doc_id => $doc_title ) {
			if ( ! isset( $options[ $doc_id ] ) ) {
				$options[ $doc_id ] = $doc_title;
			}
		}
		?>
		<input type="hidden" name="dpma_related_documents_fields" value="1">
		<div class="dpma-meta-field dpma-admin-root">
			<label for="dpma_related_documents"><?php esc_html_e( 'Related documents', 'dantian-policy-management' ); ?></label>
			<select multiple id="dpma_related_documents" name="dpma_related_documents[]" size="8" class="widefat" aria-describedby="<?php echo esc_attr( $described_by ); ?>">
				<?php foreach ( $options as $doc_id => $doc_title ) : ?>
					<option value="<?php echo esc_attr( (string) $doc_id ); ?>" <?php selected( in_array( (int) $doc_id, $current, true ) ); ?>>
						<?php echo esc_html( '' !== (string) $doc_title ? (string) $doc_title : sprintf( /* translators: %d: document ID */ __( 'Document #%d', 'dantian-policy-management' ), (int) $doc_id ) ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<p class="description" id="dpma-related-documents-help">
				<?php
				printf(
					/* translators: %d: maximum number of related documents */
					esc_html__( 'Published documents readers should see next. Readers see them below the document and in its PDF, filtered to what each reader may see. Up to %d.', 'dantian-policy-management' ),
					(int) Related_Documents::MAX
				);
				?>
			</p>
			<?php if ( $truncated ) : ?>
				<p class="description dpma-related-list-truncated" id="dpma-related-documents-truncated"><?php echo esc_html( $this->related_truncated_notice() ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render the "Effective date & scheduling" meta box (classic editor only — the
	 * block editor sets these in its Version panel; FREE-L11).
	 *
	 * Effective From and "Schedule this update" are the schedule part of the
	 * save's Version Intent (Version_Intent::from_post()), read by
	 * Versioning::maybe_schedule_pending_version() together with the content
	 * save. Two field-presence markers (FREE-L11, R-03 (1)): `dpma_effective_fields`
	 * says the editable Effective From was posted, `dpma_schedule_fields` that
	 * the schedule box was. A POST with neither (another plugin's metabox
	 * request) never cancels a schedule; this box posted with the checkbox
	 * unticked does.
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_effective_date_meta_box( \WP_Post $post ): void {
		$effective_from = (string) get_post_meta( $post->ID, 'dpma_effective_from', true );

		// WS6-C — pending scheduled version (held until its effective date).
		$pending_version = get_post_meta( $post->ID, Privacy_Registry::META_PENDING_VERSION_SCHEDULED, true );

		// F-S31-03 — Effective From is saved only for a user the meta rule
		// allows; anyone else sees it read-only and posts no marker. The schedule
		// box stays: its absence from a POST means "cancel the schedule".
		$can_edit = current_user_can( 'edit_post_meta', $post->ID, 'dpma_effective_from' );
		?>
		<?php if ( $can_edit ) : ?>
		<input type="hidden" name="dpma_effective_fields" value="1">
		<?php endif; ?>
		<div class="dpma-meta-field dpma-admin-root">
			<label for="dpma_effective_from"><?php esc_html_e( 'Effective From', 'dantian-policy-management' ); ?></label>
			<input type="date" id="dpma_effective_from" name="dpma_effective_from" value="<?php echo esc_attr( $effective_from ); ?>" class="widefat"<?php echo esc_attr( $can_edit ? '' : ' disabled' ); ?>>
			<p class="description"><?php esc_html_e( 'Date this version becomes effective. Future-dated documents are hidden from non-editors until the date is reached.', 'dantian-policy-management' ); ?></p>
			<?php
			// F10 — make the future-dated state explicit at authoring time. A
			// date set in the site's future silently hides the document from
			// every non-editor, which is a one-keystroke trap (especially for
			// admins west of UTC). Warn here so it is a deliberate choice.
			if ( '' !== $effective_from && $effective_from > Clock::today() ) :
				// F23-06 — a stored day is a calendar date on the site's clock; reading it
				// with strtotime() made it UTC midnight, which wp_date() then shifted to
				// the previous day on any site west of UTC.
				$effective_label = Clock::format_local_date( $effective_from, (string) get_option( 'date_format', 'F j, Y' ), $effective_from );
				?>
				<p class="dpma-meta-warning" role="status">
					<?php
					printf(
						/* translators: %s: formatted effective date. */
						esc_html__( 'Heads up: this document is dated to take effect on %s, so non-editors cannot see it until then.', 'dantian-policy-management' ),
						esc_html( $effective_label )
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( is_array( $pending_version ) && ! empty( $pending_version['effective_from'] ) && ! empty( $pending_version['unsealed'] ) ) : ?>
				<p class="dpma-meta-warning" role="status">
					<?php
					// F-S51-02 — the go-live refused a payload whose seal it could not prove.
					printf(
						/* translators: %s: scheduled effective date. */
						esc_html__( 'The update scheduled for %s did not go live: it could not be verified as the update that was scheduled. The scheduled update is kept but will not publish automatically. Untick the box below and save to cancel it, then schedule it again.', 'dantian-policy-management' ),
						esc_html( $pending_version['effective_from'] )
					);
					?>
				</p>
			<?php elseif ( is_array( $pending_version ) && ! empty( $pending_version['effective_from'] ) && ! empty( $pending_version['conflict'] ) ) : ?>
				<p class="dpma-meta-warning" role="status">
					<?php
					// F-S26-03 — the go-live refused to overwrite a change made to the
					// live document after the update was scheduled.
					printf(
						/* translators: %s: scheduled effective date. */
						esc_html__( 'The update scheduled for %s did not go live: the live document was changed after the update was scheduled, and publishing it would have overwritten that change. The scheduled update is kept but will not publish automatically. Untick the box below and save to cancel it, then make the changes again on the current version.', 'dantian-policy-management' ),
						esc_html( $pending_version['effective_from'] )
					);
					?>
				</p>
			<?php elseif ( is_array( $pending_version ) && ! empty( $pending_version['effective_from'] ) && 'publish' !== $post->post_status ) : ?>
				<p class="dpma-meta-warning" role="status">
					<?php
					// F-S39-02 — a scheduled version never goes live into a document
					// that is not published; it is held until the document is.
					printf(
						/* translators: %s: scheduled effective date. */
						esc_html__( 'The update scheduled for %s is on hold because this document is not published. It goes live on or after that date only once the document is published again. Untick the box below and save to cancel it.', 'dantian-policy-management' ),
						esc_html( $pending_version['effective_from'] )
					);
					?>
				</p>
			<?php elseif ( is_array( $pending_version ) && ! empty( $pending_version['effective_from'] ) ) : ?>
				<p class="dpma-meta-warning" role="status">
					<?php
					printf(
						/* translators: %s: scheduled effective date. */
						esc_html__( 'An update is scheduled to go live on %s. The current version stays live until then. Leave the box below ticked to keep the schedule; untick it and save to cancel.', 'dantian-policy-management' ),
						esc_html( $pending_version['effective_from'] )
					);
					?>
				</p>
			<?php endif; ?>

			<?php if ( (bool) get_option( 'dpma_enable_versioning', true ) ) : ?>
			<input type="hidden" name="dpma_schedule_fields" value="1">
			<label class="dpma-schedule-version-label">
				<input type="checkbox" id="dpma_schedule_version" name="dpma_schedule_version" value="1" <?php checked( ! empty( $pending_version ) ); ?>>
				<?php esc_html_e( 'Schedule this update — keep the current version live until the date above, then publish these changes automatically', 'dantian-policy-management' ); ?>
			</label>
			<p class="description"><?php esc_html_e( 'Needs a future Effective From date on an already-published document. Without scheduling, a future date hides the whole document until the date is reached.', 'dantian-policy-management' ); ?></p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render compliance and status meta box (classic editor only — the block
	 * editor edits these fields in the Governance sidebar panel).
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_compliance_meta_box( \WP_Post $post ): void {
		$document_status = get_post_meta( $post->ID, 'dpma_document_status', true ) ?: 'active';
		$superseded_date = get_post_meta( $post->ID, 'dpma_superseded_date', true );
		$superseded_by   = get_post_meta( $post->ID, 'dpma_superseded_by', true );
		$risk_rating     = get_post_meta( $post->ID, 'dpma_risk_rating', true ) ?: '';

		// WS6-B1 — review schedule lives here now (was the Owner Attestation box).
		$review_cycle = (int) ( get_post_meta( $post->ID, 'dpma_review_cycle', true ) ?: 365 );
		$next_review  = (string) get_post_meta( $post->ID, 'dpma_next_review_date', true );

		$risk_cycle_matrix = $this->risk_review_cycle_matrix();
		$can_edit          = current_user_can( 'edit_post_meta', $post->ID, 'dpma_document_status' );
		$this->open_governance_fieldset( $can_edit, 'dpma_governance_compliance_fields' );
		?>

		<div class="dpma-meta-field dpma-admin-root">
			<label for="dpma_risk_rating"><?php esc_html_e( 'Risk Rating', 'dantian-policy-management' ); ?></label>
			<select id="dpma_risk_rating" name="dpma_risk_rating" class="widefat" data-cycle-matrix="<?php echo esc_attr( (string) wp_json_encode( $risk_cycle_matrix ) ); ?>">
				<option value="" <?php selected( $risk_rating, '' ); ?>><?php esc_html_e( '— Unrated —', 'dantian-policy-management' ); ?></option>
				<option value="low" <?php selected( $risk_rating, 'low' ); ?>><?php esc_html_e( 'Low', 'dantian-policy-management' ); ?></option>
				<option value="medium" <?php selected( $risk_rating, 'medium' ); ?>><?php esc_html_e( 'Medium', 'dantian-policy-management' ); ?></option>
				<option value="high" <?php selected( $risk_rating, 'high' ); ?>><?php esc_html_e( 'High', 'dantian-policy-management' ); ?></option>
				<option value="critical" <?php selected( $risk_rating, 'critical' ); ?>><?php esc_html_e( 'Critical', 'dantian-policy-management' ); ?></option>
			</select>
			<p class="description"><?php esc_html_e( 'Risk classification for this document. Suggests the review cycle below and groups compliance reporting by tier.', 'dantian-policy-management' ); ?></p>
		</div>

		<div class="dpma-meta-field dpma-admin-root">
			<label for="dpma_review_cycle"><?php esc_html_e( 'Review Cycle (days)', 'dantian-policy-management' ); ?></label>
			<input type="number" id="dpma_review_cycle" name="dpma_review_cycle" value="<?php echo esc_attr( (string) $review_cycle ); ?>" min="1" max="3650" class="small-text">
			<span class="description" id="dpma-risk-cycle-hint" aria-live="polite"></span>
		</div>

		<div class="dpma-meta-field dpma-admin-root">
			<label for="dpma_next_review_date"><?php esc_html_e( 'Next Review Date', 'dantian-policy-management' ); ?></label>
			<input type="date" id="dpma_next_review_date" name="dpma_next_review_date" value="<?php echo esc_attr( $next_review ); ?>" class="widefat">
			<p class="description"><?php esc_html_e( 'When set, periodic review reminders are sent to the assigned owner before this date.', 'dantian-policy-management' ); ?></p>
		</div>

		<div class="dpma-meta-field dpma-admin-root">
			<label for="dpma_document_status"><?php esc_html_e( 'Lifecycle', 'dantian-policy-management' ); ?></label>
			<select id="dpma_document_status" name="dpma_document_status" class="widefat">
				<option value="active" <?php selected( $document_status, 'active' ); ?>><?php esc_html_e( 'Active', 'dantian-policy-management' ); ?></option>
				<option value="superseded" <?php selected( $document_status, 'superseded' ); ?>><?php esc_html_e( 'Superseded (replaced by a newer document)', 'dantian-policy-management' ); ?></option>
				<option value="archived" <?php selected( $document_status, 'archived' ); ?>><?php esc_html_e( 'Archived (retired, no replacement)', 'dantian-policy-management' ); ?></option>
			</select>
			<p class="description"><?php esc_html_e( 'Superseded and Archived documents leave active compliance: they are removed from the default hub and search, stop generating acknowledgement requirements, no longer gate pages, and are excluded from compliance KPIs. They stay reachable by direct link with a status banner.', 'dantian-policy-management' ); ?></p>
			<?php if ( 'superseded' === $document_status && empty( $superseded_by ) ) : ?>
				<p class="dpma-meta-warning" role="alert">
					<?php esc_html_e( 'Superseded requires a replacing document — choose one under "Superseded By" below, or use Archived if nothing replaces this document.', 'dantian-policy-management' ); ?>
				</p>
			<?php endif; ?>
		</div>

		<?php
		// Tagged `dpma-pre-collapsed` while the saved status is not "superseded":
		// the admin disclosure marker hides it from the first frame and withdraws
		// if meta-fields.js fails, so the field stays reachable (the notice above
		// points at "Superseded By"). meta-fields.js takes the state over on load.
		?>
		<div id="dpma-superseded-fields" class="<?php echo esc_attr( 'superseded' === $document_status ? '' : 'dpma-pre-collapsed' ); ?>">
			<div class="dpma-meta-field dpma-admin-root">
				<label for="dpma_superseded_date"><?php esc_html_e( 'Superseded Date', 'dantian-policy-management' ); ?></label>
				<input type="date" id="dpma_superseded_date" name="dpma_superseded_date" value="<?php echo esc_attr( $superseded_date ); ?>" class="widefat">
			</div>

			<div class="dpma-meta-field dpma-admin-root">
				<label for="dpma_superseded_by"><?php esc_html_e( 'Superseded By', 'dantian-policy-management' ); ?></label>
				<select id="dpma_superseded_by" name="dpma_superseded_by" class="widefat">
					<option value=""><?php esc_html_e( '— Select Document —', 'dantian-policy-management' ); ?></option>
					<?php foreach ( $this->supersede_linked_outside_candidates( (int) $post->ID ) + $this->supersede_candidates( (int) $post->ID ) as $doc_id => $doc_title ) : ?>
						<option value="<?php echo esc_attr( (string) $doc_id ); ?>" <?php selected( (int) $superseded_by, $doc_id ); ?>>
							<?php echo esc_html( $doc_title ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<p class="description"><?php esc_html_e( 'Link to the document that replaces this one.', 'dantian-policy-management' ); ?></p>
				<?php if ( $this->supersede_candidates_truncated( (int) $post->ID ) ) : ?>
					<p class="description dpma-superseded-list-truncated"><?php echo esc_html( $this->supersede_truncated_notice() ); ?></p>
				<?php endif; ?>
			</div>
		</div>

		<?php
		$this->close_governance_fieldset( $can_edit );
		// Superseded-by visibility toggle handled by assets/js/admin/meta-fields.js (F-3).
	}

	/**
	 * Render acknowledgement settings meta box
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_acknowledgement_meta_box( \WP_Post $post ): void {
		$ack_custom_text = get_post_meta( $post->ID, 'dpma_ack_custom_text', true ) ?: '';
		$ack_intro_text  = get_post_meta( $post->ID, 'dpma_ack_intro_text', true ) ?: '';
		$ack_required    = (bool) get_post_meta( $post->ID, 'dpma_ack_required', true );
		$can_set_ack     = $this->may_change_ack_required( (int) $post->ID );
		// F-UXR-02 Stage 2b: the acknowledgement GOVERNANCE fields — target roles,
		// target user lists, renewal days, and expiry type/date/schedule — moved
		// to the always-visible editor sidebar "Acknowledgement" panel, where they
		// are REST-owned. This metabox now renders only the authoring content
		// (intro + statement text). The R2 default-audience fallback runs in
		// Meta_Fields_Save_Trait::sync_ack_audience() on both save paths, so the
		// guarantee the old render-time pre-fill supported is kept (the FR-F1
		// audience union is retired, FREE-H3 D-3).
		?>
		<div class="dpma-meta-field dpma-ack-required-field dpma-admin-root">
			<?php
			// F-S57-04 — field-presence marker, apart from the content marker below:
			// a user who may not change the requirement can still edit the content,
			// and a form cached from before this control carries only that one.
			if ( $can_set_ack ) :
				?>
				<input type="hidden" name="dpma_ack_required_field" value="1">
			<?php endif; ?>
			<label for="dpma_ack_required">
				<input type="checkbox" id="dpma_ack_required" name="dpma_ack_required" value="1" <?php checked( $ack_required ); ?> <?php disabled( ! $can_set_ack ); ?>>
				<?php esc_html_e( 'Require acknowledgement', 'dantian-policy-management' ); ?>
			</label>
			<p class="description">
				<?php
				if ( $can_set_ack ) {
					esc_html_e( 'Readers in the audience must acknowledge this document. The content and quiz below are used only while this is on.', 'dantian-policy-management' );
				} else {
					esc_html_e( 'You cannot change this setting because your changes to this document need approval. Ask the document owner or an administrator to change it.', 'dantian-policy-management' );
				}
				?>
			</p>
		</div>

		<div id="dpma-ack-settings">
			<?php // F-S31-02 — field-presence marker: the save writes the two texts only when this box was rendered. ?>
			<input type="hidden" name="dpma_ack_content_fields" value="1">
			<div class="dpma-meta-field dpma-admin-root">
				<label for="dpma_ack_intro_text"><?php esc_html_e( 'Introduction/Explanatory Text', 'dantian-policy-management' ); ?></label>
				<?php
				wp_editor(
					$ack_intro_text,
					'dpma_ack_intro_text',
					array(
						'textarea_name' => 'dpma_ack_intro_text',
						'textarea_rows' => 6,
						'media_buttons' => false,
						'teeny'         => true,
						'quicktags'     => true,
					)
				);
				?>
				<p class="description"><?php esc_html_e( 'Explanatory text displayed above the acknowledgement form. Supports basic HTML formatting (bold, italic, lists, links). Leave blank for default message.', 'dantian-policy-management' ); ?></p>
			</div>

			<div class="dpma-meta-field dpma-admin-root">
				<label for="dpma_ack_custom_text"><?php esc_html_e( 'Checkbox Statement Text', 'dantian-policy-management' ); ?></label>
				<textarea id="dpma_ack_custom_text" name="dpma_ack_custom_text" rows="3" class="large-text"><?php echo esc_textarea( $ack_custom_text ); ?></textarea>
				<p class="description"><?php esc_html_e( 'Custom text displayed next to the acknowledgement checkbox. Leave blank to use the default "I have read and understood this document".', 'dantian-policy-management' ); ?></p>
			</div>

			<?php
			// F-UXR-02 Stage 3: the comprehension quiz authoring UI, merged in
			// from its former standalone "Comprehension Questions" metabox. It is
			// wrapped in #dpma_comprehension_pool so meta-fields.js still finds
			// the question-builder root.
			?>
			<hr>
			<div class="dpma-meta-field dpma-admin-root">
				<h4 class="dpma-ack-content-subheading"><?php esc_html_e( 'Comprehension quiz', 'dantian-policy-management' ); ?></h4>
				<p class="description"><?php esc_html_e( 'Optional. Require staff to pass a short quiz before they can acknowledge this document.', 'dantian-policy-management' ); ?></p>
			</div>
			<div id="dpma_comprehension_pool">
				<?php $this->render_comprehension_meta_box( $post ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render the Acknowledgement Campaigns box (both editors).
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_ack_campaigns_meta_box( \WP_Post $post ): void {
		?>
		<p class="description"><?php esc_html_e( 'Group this document into one or more named campaigns for roll-up reporting and bulk reminders.', 'dantian-policy-management' ); ?></p>
		<div class="dpma-admin-root">
		<?php \Dpma\Ack_Campaigns::instance()->render_campaigns_meta_box( $post ); ?>
		</div>
		<?php
	}

	/**
	 * Render the G8 comprehension-question pool (merged into the
	 * Acknowledgement Content & Comprehension metabox — F-UXR-02 Stage 3).
	 *
	 * Authoring UI for the per-document multiple-choice question pool.
	 * Pool entries are stored in `dpma_comprehension_pool` post meta;
	 * per-doc overrides for show-count and passing-percent live alongside.
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_comprehension_meta_box( \WP_Post $post ): void {
		wp_nonce_field( 'dpma_save_comprehension', 'dpma_comprehension_nonce' );

		// F-UXR-02 Stage 3: rendered inside #dpma-ack-settings (see
		// render_acknowledgement_meta_box). No standalone postbox any more.

		$enabled         = (bool) get_post_meta( $post->ID, Comprehension::ENABLED_META_KEY, true );
		$show_count_doc  = (int) get_post_meta( $post->ID, Comprehension::SHOW_COUNT_META_KEY, true );
		$passing_pct_doc = (int) get_post_meta( $post->ID, Comprehension::PASSING_PCT_META_KEY, true );
		$pool            = Comprehension::get_pool( $post->ID );

		$global_show    = (int) get_option( 'dpma_comprehension_show_count', Comprehension::DEFAULT_SHOW_COUNT );
		$global_passing = (int) get_option( 'dpma_comprehension_passing_pct', Comprehension::DEFAULT_PASSING_PCT );
		?>
		<div class="dpma-meta-field dpma-admin-root">
			<label for="dpma_comprehension_enabled">
				<input type="checkbox" id="dpma_comprehension_enabled" name="dpma_comprehension_enabled" value="1" <?php checked( $enabled ); ?>>
				<?php esc_html_e( 'Require a passing comprehension quiz before acknowledgement', 'dantian-policy-management' ); ?>
			</label>
			<p class="description">
				<?php esc_html_e( 'When enabled, users must answer a randomised subset of the questions below correctly before the acknowledge button unlocks. Acknowledgement records will store the questions presented and the answers given.', 'dantian-policy-management' ); ?>
			</p>
		</div>

		<?php
		// F-UXR-02: progressive disclosure — the quiz config (counts, pool) is
		// hidden until "Require a passing comprehension quiz" is checked. The
		// enable checkbox above is the always-visible entrance; meta-fields.js
		// toggles this container on that checkbox. While the saved state is off it
		// is tagged `dpma-pre-collapsed`, which the admin disclosure marker hides
		// from the first frame and withdraws if meta-fields.js fails, so the fields
		// stay reachable without JavaScript and when the module is unavailable.
		?>
		<div id="dpma-comprehension-config" class="<?php echo esc_attr( $enabled ? '' : 'dpma-pre-collapsed' ); ?>">
		<div class="dpma-meta-field dpma-meta-field-inline-group dpma-admin-root">
			<div>
				<label for="dpma_comprehension_show_count"><?php esc_html_e( 'Questions to show per attempt', 'dantian-policy-management' ); ?></label><br>
				<input type="number" id="dpma_comprehension_show_count" name="dpma_comprehension_show_count" value="<?php echo esc_attr( (string) ( $show_count_doc > 0 ? $show_count_doc : '' ) ); ?>" min="1" max="20" class="small-text" placeholder="<?php echo esc_attr( (string) $global_show ); ?>">
				<p class="description">
					<?php
					printf(
						/* translators: %d: site default */
						esc_html__( 'Leave blank to use the site default (%d).', 'dantian-policy-management' ),
						(int) $global_show
					);
					?>
				</p>
			</div>
			<div>
				<label for="dpma_comprehension_passing_pct"><?php esc_html_e( 'Passing score (%)', 'dantian-policy-management' ); ?></label><br>
				<input type="number" id="dpma_comprehension_passing_pct" name="dpma_comprehension_passing_pct" value="<?php echo esc_attr( (string) ( $passing_pct_doc > 0 ? $passing_pct_doc : '' ) ); ?>" min="1" max="100" class="small-text" placeholder="<?php echo esc_attr( (string) $global_passing ); ?>">
				<p class="description">
					<?php
					printf(
						/* translators: %d: site default percent */
						esc_html__( 'Leave blank to use the site default (%d%%).', 'dantian-policy-management' ),
						(int) $global_passing
					);
					?>
				</p>
			</div>
		</div>

		<hr>

		<div class="dpma-comprehension-pool dpma-admin-root" data-pool-root>
			<?php
			// P09-02 — the IDs this form was rendered with, so the save can tell a
			// question the user removed (listed here, not posted back) from one added
			// since the page loaded (not listed here). The empty value is deliberate: it
			// marks the field as present when the pool is empty, and is dropped on save.
			?>
			<input type="hidden" name="dpma_comprehension_pool_known[]" value="">
			<?php foreach ( $pool as $q ) : ?>
				<input type="hidden" name="dpma_comprehension_pool_known[]" value="<?php echo esc_attr( (string) $q['id'] ); ?>">
			<?php endforeach; ?>
			<?php if ( empty( $pool ) ) : ?>
				<p class="description">
					<?php esc_html_e( 'No questions yet. Add at least one question with 2–6 answer options (True/False questions have 2) and mark the correct answer.', 'dantian-policy-management' ); ?>
				</p>
			<?php endif; ?>

			<div class="dpma-comprehension-questions" data-questions-list>
				<?php foreach ( $pool as $i => $q ) : ?>
					<?php $this->render_comprehension_question_row( (int) $i, $q ); ?>
				<?php endforeach; ?>
			</div>

			<?php
			// OOS-039 — a <noscript> is never parsed into the DOM when JS runs, so this
			// blank question exists only for an author without JS, who could otherwise
			// add no question at all. It posts under the index past every saved row
			// (the pool is a list), with no ID (save_pool() mints one); left blank, it
			// is dropped on save and not reported as a question that was not saved.
			?>
			<noscript>
				<div class="dpma-comprehension-questions">
					<?php $this->render_comprehension_question_row( count( $pool ), null, true ); ?>
				</div>
			</noscript>

			<p>
				<?php /* no-js-path: without JS the <noscript> blank question above posts one more question on save; left blank it is dropped. */ ?>
				<button type="button" class="button button-secondary" data-add-question>
					<?php esc_html_e( '+ Add Question', 'dantian-policy-management' ); ?>
				</button>
			</p>

			<template data-question-template>
				<?php $this->render_comprehension_question_row( -1, null ); ?>
			</template>
		</div>

		</div><?php // end #dpma-comprehension-config ?>

		<?php
		// Comprehension pool authoring UI handled by assets/js/admin/meta-fields.js (F-3).
	}

	/**
	 * Render a single comprehension question editor row.
	 *
	 * Pass index = -1 to render the hidden <template> prototype used by the
	 * "Add Question" button on the client side, or `$in_noscript` for the blank
	 * question the box renders inside <noscript> for an author without JS.
	 *
	 * @param int        $index       Index in the pool (or -1 for the prototype).
	 * @param array|null $q           Question shape ['id','question','options','correct'] or null.
	 * @param bool       $in_noscript The row is rendered inside a <noscript>: every
	 *                                option slot is shown (nothing can reveal one), the
	 *                                JS-only buttons are left out, and no nested
	 *                                <noscript> is emitted.
	 */
	private function render_comprehension_question_row( int $index, ?array $q, bool $in_noscript = false ): void {
		$is_template = $index < 0;
		$is_new      = null === $q;
		// OOS-039 — a SAVED row carries the no-JS removal checkboxes and a spare
		// option slot, each inside <noscript>. Never the <template>: its content is
		// parsed with scripting off, so a <noscript> there would become live markup
		// in every row the Add button clones.
		$offer_no_js = ! $is_new && ! $is_template && ! $in_noscript;
		// JS26-F2-03: `name` carries the concrete index, but EVERY row — saved
		// or the <template> prototype — carries the `__INDEX__` placeholder in
		// data-name-template, so meta-fields.js renumbers all rows in DOM order
		// after a structural change. Saved rows used to bake their literal
		// index into the template too; they were never renumbered, and a
		// question added after a removal reused a saved question's index and
		// overwrote it on save.
		$idx_attr = $is_template ? '__INDEX__' : (string) $index;
		$qid         = $q['id'] ?? '';
		$question    = $q['question'] ?? '';
		$q_type      = isset( $q['type'] ) ? $q['type'] : \Dpma\Comprehension::TYPE_SINGLE;
		$is_multi    = \Dpma\Comprehension::TYPE_MULTI === $q_type;
		$is_tf       = \Dpma\Comprehension::TYPE_TF === $q_type;

		// Build options array, stripping trailing empties so the slot count
		// is accurate.
		$raw_options = isset( $q['options'] ) && is_array( $q['options'] )
			? array_values( $q['options'] )
			: array();
		while ( ! empty( $raw_options ) && '' === trim( (string) end( $raw_options ) ) ) {
			array_pop( $raw_options );
		}
		$actual_count = count( $raw_options );
		if ( $is_tf ) {
			// TF always exactly 2 slots.
			$opt_count = 2;
		} elseif ( $in_noscript ) {
			// Without JS no hidden slot can be revealed, so all six are shown; the
			// save strips the trailing blank ones.
			$opt_count = 6;
		} elseif ( $is_template ) {
			// New-question template: start with 4 visible slots.
			$opt_count = 4;
		} else {
			// Existing question: show exactly the options that are stored
			// (minimum 2 to keep the UI coherent, maximum 6). This prevents
			// phantom empty slots appearing when a question has fewer than 4 options.
			$opt_count = min( 6, max( 2, $actual_count ) );
		}
		$options = array_pad( array_slice( $raw_options, 0, $opt_count ), $opt_count, '' );

		// The first hidden slot of a saved choice question is rendered inside
		// <noscript> instead, visible: without JS it is the one more option an author
		// can add per save. With JS it does not exist, and meta-fields.js reveals the
		// next hidden slot (or clones one, below six) — its names and values follow
		// DOM position (reindexOptions()), so the missing slot leaves no gap.
		$noscript_slot = ( $offer_no_js && ! $is_tf && $opt_count < 6 ) ? $opt_count : -1;
		$remove_q_text = str_replace( '{number}', (string) ( $index + 1 ), self::remove_question_label_template() );

		// The slot number is substituted into these (the same two strings the
		// meta-fields.js island carries, so reindexing after an add or remove
		// keeps every option announced by its current position).
		$option_label         = self::option_label_template();
		$option_correct_label = self::option_correct_label_template();
		$remove_option_label  = self::remove_option_label_template();

		$correct_multi  = $is_multi && is_array( $q['correct'] ?? null ) ? $q['correct'] : array();
		$correct_single = ( ! $is_multi ) ? (int) ( $q['correct'] ?? 0 ) : 0;
		// New questions (template) open for editing; existing questions closed by default.
		?>
		<details class="dpma-comprehension-question dpma-admin-root" data-question-row <?php echo esc_attr( $is_new ? 'open' : '' ); ?>>
			<summary class="dpma-question-summary dpma-question-summary-row">
				<strong>
					<?php
					// F6-22 — a bare 'Q' is untranslatable: the translator sees
					// one letter with no indication of meaning, and it collides
					// with any other single-Q string in the catalogue. The number
					// stays in its own span because JS rewrites it by the
					// data-row-label hook, so this cannot collapse into one
					// sprintf without breaking the reorder handler.
					echo esc_html_x( 'Q', 'abbreviation for Question, prefixes a question number', 'dantian-policy-management' );
					?>
					<span data-row-label><?php echo esc_html( (string) ( $index + 1 ) ); ?></span>
				</strong>
				<span class="dpma-question-preview" data-question-preview><?php echo esc_html( '' !== $question ? $question : '—' ); ?></span>
			</summary>

			<div class="dpma-comprehension-question__body dpma-question-body-box">
				<div class="dpma-question-summary-row dpma-question-summary-row--tight">
					<label class="dpma-question-type-label">
						<?php esc_html_e( 'Type:', 'dantian-policy-management' ); ?>
						<select
							data-name-template="dpma_comprehension_pool[__INDEX__][type]"
							name="<?php echo esc_attr( 'dpma_comprehension_pool[' . $idx_attr . '][type]' ); ?>"
							data-question-type-select>
							<option value="single_choice"<?php selected( $q_type, 'single_choice' ); ?>><?php esc_html_e( 'Single choice', 'dantian-policy-management' ); ?></option>
							<option value="true_false"<?php selected( $q_type, 'true_false' ); ?>><?php esc_html_e( 'True / False', 'dantian-policy-management' ); ?></option>
							<option value="multi_choice"<?php selected( $q_type, 'multi_choice' ); ?>><?php esc_html_e( 'Multiple correct', 'dantian-policy-management' ); ?></option>
						</select>
					</label>
					<?php
					// F-S4-09 — meta-fields.js names this "Remove question N" (the
					// island's removeQuestionLabel) on load and after every renumber;
					// the button only works with the module, so the name comes with it.
					?>
					<?php if ( ! $in_noscript ) : ?>
						<?php /* no-js-path: without JS the <noscript> "Remove question N" checkbox beside it takes the question out on save. */ ?>
						<button type="button" class="button-link dpma-question-remove-btn" data-remove-question>
							<?php esc_html_e( 'Remove', 'dantian-policy-management' ); ?>
						</button>
					<?php endif; ?>
					<?php if ( $offer_no_js ) : ?>
						<noscript>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( 'dpma_comprehension_pool[' . $idx_attr . '][remove]' ); ?>" value="1">
								<?php echo esc_html( $remove_q_text ); ?>
							</label>
						</noscript>
					<?php endif; ?>
				</div>

				<input type="hidden"
					data-name-template="dpma_comprehension_pool[__INDEX__][id]"
					name="<?php echo esc_attr( 'dpma_comprehension_pool[' . $idx_attr . '][id]' ); ?>"
					value="<?php echo esc_attr( $qid ); ?>">

				<label class="dpma-question-option-label">
					<span class="screen-reader-text"><?php esc_html_e( 'Question text', 'dantian-policy-management' ); ?></span>
					<textarea
						class="widefat"
						rows="2"
						data-name-template="dpma_comprehension_pool[__INDEX__][question]"
						name="<?php echo esc_attr( 'dpma_comprehension_pool[' . $idx_attr . '][question]' ); ?>"
						placeholder="<?php esc_attr_e( 'e.g. Within how many days must an incident be reported?', 'dantian-policy-management' ); ?>"><?php echo esc_textarea( $question ); ?></textarea>
				</label>

				<fieldset data-options-fieldset>
					<legend class="screen-reader-text">
						<?php
						if ( $is_multi ) {
							esc_html_e( 'Answer options — check all correct ones.', 'dantian-policy-management' );
						} else {
							esc_html_e( 'Answer options — select the correct one.', 'dantian-policy-management' );
						}
						?>
					</legend>
					<?php
					// Render up to 6 option rows; $opt_count governs how many are visible.
					$render_count = $opt_count;
					for ( $oi = 0; $oi < 6; $oi++ ) :
						$opt       = $options[ $oi ] ?? '';
						$is_spare  = $noscript_slot === $oi;
						$is_hidden = ! $is_spare && ( ( $is_tf && $oi >= 2 ) || ( ! $is_tf && $oi >= $render_count ) );
						$is_checked  = $is_multi
							? in_array( $oi, $correct_multi, true )
							: $correct_single === $oi;
						$is_readonly = $is_tf && $oi < 2;
						?>
						<?php if ( $is_spare ) : ?>
							<noscript>
						<?php endif; ?>
						<div class="dpma-option-row" data-option-row="<?php echo esc_attr( (string) $oi ); ?>"<?php echo esc_attr( $is_hidden ? ' hidden' : '' ); ?>>
							<input
								type="<?php echo esc_attr( $is_multi ? 'checkbox' : 'radio' ); ?>"
								data-name-template="dpma_comprehension_pool[__INDEX__][correct]<?php echo esc_attr( $is_multi ? '[]' : '' ); ?>"
								name="<?php echo esc_attr( 'dpma_comprehension_pool[' . $idx_attr . '][correct]' . ( $is_multi ? '[]' : '' ) ); ?>"
								value="<?php echo esc_attr( (string) $oi ); ?>"
								<?php checked( $is_checked ); ?>
								data-correct-input
								aria-label="<?php echo esc_attr( str_replace( '{number}', (string) ( $oi + 1 ), $option_correct_label ) ); ?>">
							<input type="text"
								class="dpma-option-text"
								data-name-template="dpma_comprehension_pool[__INDEX__][options][<?php echo esc_attr( (string) $oi ); ?>]"
								name="<?php echo esc_attr( 'dpma_comprehension_pool[' . $idx_attr . '][options][' . $oi . ']' ); ?>"
								value="<?php echo esc_attr( (string) $opt ); ?>"
								aria-label="<?php echo esc_attr( str_replace( '{number}', (string) ( $oi + 1 ), $option_label ) ); ?>"
								placeholder="<?php esc_attr_e( 'Option text', 'dantian-policy-management' ); ?>"
								<?php wp_readonly( $is_readonly ); ?>>
							<?php // Always rendered; hidden for True / False and revealed by meta-fields.js when the type changes (the saved type is not the current one). ?>
							<?php $remove_this_option = str_replace( '{number}', (string) ( $oi + 1 ), $remove_option_label ); ?>
							<?php if ( ! $in_noscript && ! $is_spare ) : ?>
								<?php /* no-js-path: without JS the <noscript> "Remove option N" checkbox beside it takes the option out on save. */ ?>
								<button type="button" class="button-link dpma-option-remove" data-remove-option aria-label="<?php echo esc_attr( $remove_this_option ); ?>" title="<?php echo esc_attr( $remove_this_option ); ?>"<?php echo esc_attr( $is_tf ? ' hidden' : '' ); ?>><span aria-hidden="true">×</span></button>
							<?php endif; ?>
							<?php if ( $offer_no_js && ! $is_tf && ! $is_hidden && ! $is_spare ) : ?>
								<noscript>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( 'dpma_comprehension_pool[' . $idx_attr . '][remove_options][]' ); ?>" value="<?php echo esc_attr( (string) $oi ); ?>">
										<?php echo esc_html( $remove_this_option ); ?>
									</label>
								</noscript>
							<?php endif; ?>
						</div>
						<?php if ( $is_spare ) : ?>
							</noscript>
						<?php endif; ?>
					<?php endfor; ?>
					<?php if ( ! $in_noscript ) : ?>
						<?php /* no-js-path: without JS a saved question shows one more blank option slot in <noscript> above; left blank it is dropped on save. */ ?>
						<p data-add-option-wrap<?php echo esc_attr( $is_tf ? ' hidden' : '' ); ?>>
							<button type="button" class="button button-small" data-add-option><?php esc_html_e( '+ Add option', 'dantian-policy-management' ); ?></button>
						</p>
					<?php endif; ?>
					<p class="description" data-options-hint>
						<?php
						if ( $is_tf ) {
							esc_html_e( 'Two predefined options. Select the correct one.', 'dantian-policy-management' );
						} elseif ( $is_multi ) {
							esc_html_e( 'Check every option that is correct. Use + / − to adjust options (2–6).', 'dantian-policy-management' );
						} else {
							esc_html_e( 'Select the radio next to the correct answer. Use + / − to adjust options (2–6).', 'dantian-policy-management' );
						}
						?>
					</p>
				</fieldset>
			</div>
		</details>
		<?php
	}

	/**
	 * User IDs the "Approved By" control may offer for a document: exactly the
	 * users validate_approver_id() accepts (the resolved owner when eligible, then
	 * holders of an eligible role). Never every user.
	 *
	 * @param int $post_id Document ID.
	 * @return int[]
	 */
	public function get_approver_choices( int $post_id ): array {
		return $this->approver_choice_set( $post_id )['ids'];
	}

	/**
	 * The approver choices plus whether the role-holder list was cut short.
	 *
	 * Role holders are bounded: the query asks for one more than the ceiling so a
	 * surplus row proves the list is incomplete, and the caller says so on screen.
	 * Nothing is lost to validation: validate_approver_id() does not consult this
	 * list, so a user past the ceiling is still accepted on save.
	 *
	 * @param int $post_id Document ID.
	 * @return array{ids: int[], truncated: bool}
	 */
	private function approver_choice_set( int $post_id ): array {
		$ids       = array();
		$truncated = false;
		$owner     = $this->resolve_document_owner( $post_id );
		if ( $owner > 0 && Approver_Rule::is_eligible( $owner ) ) {
			$ids[] = $owner;
		}

		$roles = Approver_Rule::eligible_roles();
		if ( ! empty( $roles ) ) {
			$users = (array) get_users(
				array(
					'role__in' => $roles,
					'fields'   => 'ID',
					'orderby'  => 'display_name',
					'number'   => self::USER_CHOICE_LIMIT + 1,
				)
			);

			$truncated = count( $users ) > self::USER_CHOICE_LIMIT;
			foreach ( array_slice( $users, 0, self::USER_CHOICE_LIMIT ) as $user_id ) {
				$ids[] = (int) $user_id;
			}
		}

		return array(
			'ids'       => array_values( array_unique( $ids ) ),
			'truncated' => $truncated,
		);
	}

	/**
	 * Prime the user cache for every user the Version & Changelog box names.
	 *
	 * The approver select, the pending-version notice, the changelog rows, the
	 * snapshot table and the inline-editor JSON each resolve users with
	 * get_userdata(). Without this they are one users query plus one usermeta
	 * query per distinct user; with it the whole box costs one of each.
	 * 0 is not a user id and is skipped.
	 *
	 * @param int[]                          $approver_choices Approver choice ids.
	 * @param int                            $owner_id         Resolved document owner (0 = none).
	 * @param array<string,mixed>            $pending          Pending version workflow record, or empty.
	 * @param array<int,array<string,mixed>> $changelog        Changelog entries.
	 * @param array<int,array<string,mixed>> $snapshots        Version snapshots.
	 */
	private function prime_versioning_users( array $approver_choices, int $owner_id, array $pending, array $changelog, array $snapshots ): void {
		$candidates = array_merge( $approver_choices, array( $owner_id, $pending['author'] ?? 0 ) );

		foreach ( $changelog as $entry ) {
			if ( is_array( $entry ) ) {
				$candidates[] = $entry['author'] ?? 0;
				$candidates[] = $entry['approved_by'] ?? 0;
			}
		}
		foreach ( $snapshots as $snapshot ) {
			if ( is_array( $snapshot ) ) {
				$candidates[] = $snapshot['author'] ?? 0;
			}
		}

		$ids = array();
		foreach ( $candidates as $candidate ) {
			if ( is_numeric( $candidate ) && (int) $candidate > 0 ) {
				$ids[ (int) $candidate ] = (int) $candidate;
			}
		}

		if ( ! empty( $ids ) ) {
			cache_users( array_values( $ids ) );
		}
	}

	/**
	 * Shape a list of user ids as `{ value, label }` choices for the changelog
	 * inline editor, led by a "none" choice with value '0' (the stored value
	 * for "not recorded"). Ids that no longer resolve to a user are skipped.
	 *
	 * @param int[]  $user_ids    User ids, in display order.
	 * @param string $placeholder Label of the leading value-0 choice.
	 * @return array<int, array{value: string, label: string}>
	 */
	private function changelog_user_choices( array $user_ids, string $placeholder ): array {
		$choices = array(
			array(
				'value' => '0',
				'label' => $placeholder,
			),
		);

		foreach ( $user_ids as $user_id ) {
			$user = get_userdata( (int) $user_id );
			if ( $user ) {
				$choices[] = array(
					'value' => (string) $user->ID,
					'label' => Json_Text::plain( (string) $user->display_name ),
				);
			}
		}

		return $choices;
	}

	/**
	 * Author choices for the changelog inline editor: users who can edit
	 * documents, led by the value-0 "not recorded" choice. One query, with the
	 * display name selected alongside the id so no per-user lookup follows.
	 *
	 * Bounded to USER_CHOICE_LIMIT; $truncated is set when more users qualify so
	 * the caller can say so on screen.
	 *
	 * @param bool $truncated Set to true when the list was cut at the ceiling.
	 * @return array<int, array{value: string, label: string}>
	 */
	private function changelog_author_choices( bool &$truncated = false ): array {
		$capability = $this->changelog_author_capability();

		$choices = array(
			array(
				'value' => '0',
				'label' => __( '— Select Author —', 'dantian-policy-management' ),
			),
		);

		$users = (array) get_users(
			array(
				'capability' => $capability,
				'fields'     => array( 'ID', 'display_name' ),
				'orderby'    => 'display_name',
				'number'     => self::USER_CHOICE_LIMIT + 1,
			)
		);

		$truncated = count( $users ) > self::USER_CHOICE_LIMIT;

		foreach ( array_slice( $users, 0, self::USER_CHOICE_LIMIT ) as $user ) {
			$choices[] = array(
				'value' => (string) $user->ID,
				'label' => Json_Text::plain( (string) $user->display_name ),
			);
		}

		return $choices;
	}

	/**
	 * Render versioning meta box
	 *
	 * @param \WP_Post $post Current post object.
	 */
	public function render_versioning_meta_box( \WP_Post $post ): void {
		$current_version = self::current_version( $post->ID );
		$changelog       = get_post_meta( $post->ID, 'dpma_changelog', true ) ?: array();

		// Everything this box names is read up front so ONE cache_users() call can prime
		// every user it will resolve (approver select, pending notice, changelog rows,
		// snapshot table, inline-editor JSON) before any single-user lookup.
		$approval_owner_id = (int) $this->resolve_document_owner( (int) $post->ID );
		$approver_set      = $this->approver_choice_set( (int) $post->ID );
		$approver_choices  = $approver_set['ids'];
		$pending           = get_post_meta( $post->ID, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
		// Metadata only: the table below prints id, version, date, author and hash, and a
		// diff or restore fetches that one snapshot's body by id.
		$snapshots         = Versioning::instance()->get_snapshot_summaries( $post->ID );

		$this->prime_versioning_users(
			$approver_choices,
			$approval_owner_id,
			is_array( $pending ) ? $pending : array(),
			is_array( $changelog ) ? $changelog : array(),
			$snapshots
		);

		// Parse version for preview calculations
		$version_parts = $this->parse_version( $current_version );

		// FREE-M4 — a document that has never gone live has no history: its
		// 1.0.0 entry is recorded when it is first published, so there is no
		// entry to add and nobody to record as approver yet.
		$awaiting_first_publish = $this->awaiting_first_publish( (int) $post->ID );
		?>
		<?php // FREE-L11 — field-presence marker: this save carries the Version & Changelog input. ?>
		<input type="hidden" name="dpma_versioning_fields" value="1">

		<div class="dpma-changelog-section dpma-admin-root">
			<div class="dpma-add-changelog">
				<div class="dpma-changelog-form">
					<div class="dpma-version-info dpma-version-info-bar">
						<?php // A never-published document has no live version yet: the first-publish line below names the version it starts at. ?>
						<?php if ( ! $awaiting_first_publish ) : ?>
						<div>
							<strong><?php esc_html_e( 'Current Version:', 'dantian-policy-management' ); ?></strong>
							<span class="dpma-version-current-number"><?php echo esc_html( $current_version ); ?></span>
						</div>
						<?php endif; ?>
						<?php // A never-hidden live region: a region that is itself toggled hidden drops its first announcement. ?>
						<div role="status" aria-atomic="true">
							<div id="dpma-version-preview" class="dpma-version-preview-wrap" hidden>
								<strong><?php esc_html_e( 'New Version:', 'dantian-policy-management' ); ?></strong>
								<span id="dpma-version-preview-number" class="dpma-version-preview-number"></span>
							</div>
						</div>
					</div>

					<?php if ( $awaiting_first_publish ) : ?>
						<p class="description dpma-changelog-first-publish">
							<?php
							printf(
								/* translators: %s: the version number the document starts at, e.g. 1.0.0. */
								esc_html__( 'Version %s will be recorded when you publish.', 'dantian-policy-management' ),
								esc_html( self::current_version( $post->ID ) )
							);
							?>
						</p>
					<?php else : ?>
					<h4 class="dpma-changelog-add-heading"><?php esc_html_e( 'Add Changelog Entry', 'dantian-policy-management' ); ?></h4>
					<p class="description dpma-changelog-add-hint"><?php esc_html_e( 'Adding a changelog entry will automatically increment the version number based on the change type selected.', 'dantian-policy-management' ); ?></p>

					<div class="dpma-meta-field">
						<label for="dpma_new_change_type"><?php esc_html_e( 'Change Type', 'dantian-policy-management' ); ?></label>
						<select id="dpma_new_change_type" name="dpma_new_change_type"
							data-major="<?php echo esc_attr( $version_parts['major'] ); ?>"
							data-minor="<?php echo esc_attr( $version_parts['minor'] ); ?>"
							data-patch="<?php echo esc_attr( $version_parts['patch'] ); ?>">
							<option value="patch"><?php esc_html_e( 'Patch (typos, minor fixes) — +0.0.1', 'dantian-policy-management' ); ?></option>
							<option value="minor"><?php esc_html_e( 'Minor (content updates) — +0.1.0', 'dantian-policy-management' ); ?></option>
							<option value="major"><?php esc_html_e( 'Major (significant changes, invalidates acknowledgements) — +1.0.0', 'dantian-policy-management' ); ?></option>
						</select>
					</div>
					<div class="dpma-meta-field">
						<label for="dpma_new_change_description"><?php esc_html_e( 'Description of Changes', 'dantian-policy-management' ); ?></label>
						<textarea id="dpma_new_change_description" name="dpma_new_change_description" rows="2" class="large-text" placeholder="<?php esc_attr_e( 'Describe what changed in this version...', 'dantian-policy-management' ); ?>"></textarea>
					</div>
					<div class="dpma-meta-field">
						<?php
						// OOS-V7b-2 — only the approver select is a control the field name
						// can label; the owner line and the "no approver yet" note are text.
						$approver_select = ! ( get_option( 'dpma_enable_version_approval', false ) && $approval_owner_id > 0 ) && ! empty( $approver_choices );
						?>
						<?php if ( $approver_select ) : ?>
							<label for="dpma_new_approved_by"><?php esc_html_e( 'Approved By', 'dantian-policy-management' ); ?></label>
						<?php else : ?>
							<strong class="dpma-approved-by-heading"><?php esc_html_e( 'Approved By', 'dantian-policy-management' ); ?></strong>
						<?php endif; ?>
						<?php
						if ( get_option( 'dpma_enable_version_approval', false ) && $approval_owner_id > 0 ) :
							// F-S45-01 — one neutral line: it names no approver, so it never
							// contradicts an extension that decides some documents another way.
							?>
							<p class="description"><?php esc_html_e( 'Approval required before this version goes live', 'dantian-policy-management' ); ?></p>
						<?php elseif ( empty( $approver_choices ) ) : ?>
							<input type="hidden" name="dpma_new_approved_by" id="dpma_new_approved_by" value="0">
							<p class="description">
								<?php
								printf(
									/* translators: 1: opening link tag, 2: closing link tag. */
									esc_html__( 'No one can be recorded as approver yet. Choose approver roles or a document owner in %1$sSettings → User Management%2$s.', 'dantian-policy-management' ),
									'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=users' ) ) . '">',
									'</a>'
								);
								?>
							</p>
						<?php else : ?>
							<select name="dpma_new_approved_by" id="dpma_new_approved_by">
								<option value="0"><?php esc_html_e( '— Select Approver —', 'dantian-policy-management' ); ?></option>
								<?php foreach ( $approver_choices as $approver_choice_id ) : ?>
									<?php $approver_choice_user = get_userdata( $approver_choice_id ); ?>
									<?php if ( $approver_choice_user ) : ?>
										<option value="<?php echo esc_attr( (string) $approver_choice_id ); ?>"><?php echo esc_html( $approver_choice_user->display_name ); ?></option>
									<?php endif; ?>
								<?php endforeach; ?>
							</select>
							<?php if ( $approver_set['truncated'] ) : ?>
								<p class="description">
									<?php
									echo esc_html(
										sprintf(
											/* translators: %d: number of approvers listed. */
											_n( 'Showing the first %d approver.', 'Showing the first %d approvers.', self::USER_CHOICE_LIMIT, 'dantian-policy-management' ),
											(int) self::USER_CHOICE_LIMIT
										)
									);
									?>
								</p>
							<?php endif; ?>
						<?php endif; ?>
					</div>
					<?php endif; ?>
					<?php if ( get_option( 'dpma_enable_version_approval', false ) && current_user_can( 'manage_options' ) ) : ?>
						<?php if ( ! $awaiting_first_publish ) : ?>
						<div class="dpma-meta-field">
							<label class="dpma-toggle-label">
								<input type="checkbox" name="dpma_admin_approve_override" value="1">
								<span class="dpma-toggle-text"><?php esc_html_e( 'Approve immediately (administrator override — bypasses owner approval)', 'dantian-policy-management' ); ?></span>
							</label>
						</div>
						<?php endif; ?>
					<?php elseif ( current_user_can( 'manage_options' ) ) : ?>
						<?php
						// Discoverability prompt: version approval is a default-off
						// global feature. Rather than leave the sign-off workflow
						// invisible on the edit screen, point admins to the setting
						// that enables it (near the version controls, admins only).
						//
						// 2E-008: the setting-off message is only half the story when a
						// version was already submitted while approval was on and now sits
						// stranded (RF-01) — check for that same pending-version state and
						// say so, linking to the existing notice further down this screen.
						// NV-1: this box is registered with `__back_compat_meta_box`, so it
						// renders in the classic editor only. The block-editor path is the
						// sidebar panel shipped via the dpma-acknowledgement-panel-config
						// island and rendered by assets/js/admin/acknowledgement-panel.js;
						// the duplication is deliberate, not accidental.
						$dpma_stranded_pending_version = get_post_meta( $post->ID, Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
						?>
						<div class="dpma-meta-field">
							<div class="notice notice-info inline dpma-feature-hint">
								<p>
									<?php
									printf(
										/* translators: 1: opening link tag to the Features settings tab, where the Enable Version Approval switch lives; 2: closing link tag. */
										esc_html__( 'Version approval is off — new versions publish immediately. %1$sEnable it in Settings → Features → Enable Version Approval%2$s to require owner sign-off before a version goes live.', 'dantian-policy-management' ),
										'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=features' ) ) . '">',
										'</a>'
									);
									?>
								</p>
								<?php if ( ! empty( $dpma_stranded_pending_version ) && is_array( $dpma_stranded_pending_version ) ) : ?>
									<p>
										<?php
										printf(
											/* translators: 1: opening link tag to the pending version notice further down this screen; 2: closing link tag. */
											esc_html__( 'One earlier version is still awaiting sign-off — %1$sreview pending versions%2$s.', 'dantian-policy-management' ),
											'<a href="#dpma-pending-version-notice">',
											'</a>'
										);
										?>
									</p>
								<?php endif; ?>
							</div>
						</div>
					<?php endif; ?>
				</div>
			</div>

			<?php
			// Display pending version notice ($pending was read, and its author primed, above).
			if ( ! empty( $pending ) && is_array( $pending ) ) :
				$pending_author      = get_userdata( $pending['author'] ?? 0 );
				$pending_author_name = $pending_author ? $pending_author->display_name : __( 'Unknown', 'dantian-policy-management' );
				?>
				<div id="dpma-pending-version-notice" class="dpma-pending-version-notice dpma-pending-version-box">
					<h4 class="dpma-pending-version-title">
						<?php esc_html_e( 'Pending Version Approval', 'dantian-policy-management' ); ?>
					</h4>
					<p class="dpma-pending-version-text">
						<?php
						printf(
							/* translators: 1: version number, 2: author name, 3: date */
							esc_html__( 'Version %1$s submitted by %2$s on %3$s is awaiting approval.', 'dantian-policy-management' ),
							'<strong>' . esc_html( $pending['version'] ?? '' ) . '</strong>',
							esc_html( $pending_author_name ),
							esc_html( $pending['date'] ?? '' )
						);
						?>
					</p>
					<p class="dpma-pending-version-text"><em><?php echo esc_html( $pending['description'] ?? '' ); ?></em></p>
					<?php
					// LEAD-8 — when approval makes a go-live candidate live is part of what is approved.
					$go_live = self::pending_go_live_label( $pending );
					?>
					<?php if ( '' !== $go_live ) : ?>
						<p class="dpma-pending-version-text dpma-pending-go-live"><?php echo esc_html( $go_live ); ?></p>
					<?php endif; ?>
					<?php if ( $this->user_can_decide_pending( $post->ID ) ) : // D-03 — the one approval rule. ?>
						<?php
						$preview_url = add_query_arg( array( 'dpma_preview_version' => '1' ), get_permalink( $post->ID ) );
						$can_approve = $this->user_can_approve_pending( $post->ID );
						$fingerprint = self::fingerprint_of_pending( $pending );

						/*
						 * Without JavaScript the buttons are named submit buttons inside core's post
						 * form; Meta_Fields::maybe_handle_classic_decision_post() answers them on
						 * admin_action_editpost, first by drawing the confirm step below, then by
						 * deciding through decide_pending() (the AJAX handlers' one write). Nothing on
						 * this path saves the post. version-approval.js intercepts the same clicks.
						 */
						$confirm_decision = Request::get_key( self::ARG_DECIDE_CONFIRM, array( 'approve', 'reject' ), '' );
						if ( 'approve' === $confirm_decision && ! $can_approve ) {
							$confirm_decision = '';
						}
						?>
						<input type="hidden" name="<?php echo esc_attr( self::FIELD_DECISION_NONCE ); ?>" value="<?php echo esc_attr( wp_create_nonce( self::DECISION_NONCE_ACTION ) ); ?>">
						<input type="hidden" name="<?php echo esc_attr( self::FIELD_DECIDE_FINGERPRINT ); ?>" value="<?php echo esc_attr( $fingerprint ); ?>">
						<?php if ( '' !== $confirm_decision ) : ?>
							<div class="notice notice-warning inline dpma-pending-confirm-step" role="group" aria-labelledby="dpma-pending-confirm-question">
								<p id="dpma-pending-confirm-question">
									<?php
									echo 'approve' === $confirm_decision
										? esc_html__( 'Are you sure you want to approve this pending version?', 'dantian-policy-management' )
										: esc_html__( 'Reject this pending version?', 'dantian-policy-management' );
									?>
								</p>
								<?php if ( 'reject' === $confirm_decision ) : ?>
									<p>
										<label for="dpma-pending-reason"><?php esc_html_e( 'Reason for rejection (sent to the author):', 'dantian-policy-management' ); ?></label><br>
										<textarea id="dpma-pending-reason" name="<?php echo esc_attr( self::FIELD_DECIDE_REASON ); ?>" rows="3" class="large-text" required></textarea>
									</p>
								<?php endif; ?>
								<p>
									<button type="submit" name="<?php echo esc_attr( self::FIELD_DECIDE_CONFIRMED ); ?>" value="<?php echo esc_attr( $confirm_decision ); ?>" class="button button-primary">
										<?php echo 'approve' === $confirm_decision ? esc_html__( 'Approve', 'dantian-policy-management' ) : esc_html__( 'Reject', 'dantian-policy-management' ); ?>
									</button>
									<a class="button" href="<?php echo esc_url( (string) get_edit_post_link( (int) $post->ID, 'raw' ) ); ?>"><?php esc_html_e( 'Cancel', 'dantian-policy-management' ); ?></a>
								</p>
							</div>
						<?php else : ?>
						<div class="dpma-pending-version-actions">
							<?php if ( $preview_url ) : ?>
								<a href="<?php echo esc_url( $preview_url ); ?>" class="button" target="_blank" rel="noopener noreferrer">
									<?php esc_html_e( 'Preview', 'dantian-policy-management' ); ?>
								</a>
							<?php endif; ?>
							<?php // F-S32-01 — the decision is bound to the change shown here. ?>
							<?php if ( $can_approve ) : ?>
							<button type="submit" name="<?php echo esc_attr( self::FIELD_DECIDE ); ?>" value="approve" class="button button-primary dpma-approve-pending-btn"
								data-post-id="<?php echo esc_attr( $post->ID ); ?>"
								data-fingerprint="<?php echo esc_attr( $fingerprint ); ?>"
								data-nonce="<?php echo esc_attr( wp_create_nonce( 'dpma_approve_pending' ) ); ?>">
								<?php esc_html_e( 'Approve', 'dantian-policy-management' ); ?>
							</button>
							<?php endif; ?>
							<button type="submit" name="<?php echo esc_attr( self::FIELD_DECIDE ); ?>" value="reject" class="button button-link-delete dpma-reject-pending-btn"
								data-post-id="<?php echo esc_attr( $post->ID ); ?>"
								data-fingerprint="<?php echo esc_attr( $fingerprint ); ?>"
								data-nonce="<?php echo esc_attr( wp_create_nonce( 'dpma_reject_pending' ) ); ?>">
								<?php esc_html_e( 'Reject', 'dantian-policy-management' ); ?>
							</button>
						</div>
							<?php
								// Approve was left out: say why, and who can approve, beside Reject.
								$withheld_note = $can_approve ? '' : $this->approve_withheld_note( $post->ID );
							if ( '' !== $withheld_note ) {
								printf( '<p class="description dpma-approve-withheld-note">%s</p>', esc_html( $withheld_note ) );
							}

								Plugin::enqueue_module( 'dpma-admin-version-approval' );

								Json_Island::defer(
									'dpma-admin-version-approval-config',
									array(
										'ajaxUrl' => admin_url( 'admin-ajax.php' ),
										'i18n'    => array(
											'approve'                 => __( 'Approve', 'dantian-policy-management' ),
											'reject'                  => __( 'Reject', 'dantian-policy-management' ),
											'cancel'                  => __( 'Cancel', 'dantian-policy-management' ),
											'approving'               => __( 'Approving…', 'dantian-policy-management' ),
											'rejecting'               => __( 'Rejecting…', 'dantian-policy-management' ),
											'approved'                => __( 'Version approved.', 'dantian-policy-management' ),
											'reload'                  => __( 'Reload the page', 'dantian-policy-management' ),
											'rejected'                => __( 'Version rejected.', 'dantian-policy-management' ),
											'approvalFailed'          => __( 'Approval failed.', 'dantian-policy-management' ),
											'rejectionFailed'         => __( 'Rejection failed.', 'dantian-policy-management' ),
											'approveConfirm'          => __( 'Are you sure you want to approve this pending version?', 'dantian-policy-management' ),
											'rejectConfirm'           => __( 'Reject this pending version?', 'dantian-policy-management' ),
											'rejectReason'            => __( 'Reason for rejection (sent to the author):', 'dantian-policy-management' ),
											'rejectReasonPlaceholder' => __( 'Why is this version being rejected?', 'dantian-policy-management' ),
											// Shown if the page lost its AJAX endpoint (a cached or
											// filtered island); the decision cannot be sent.
											'missingAjaxUrl'          => __( 'This action is unavailable. Reload the page and try again.', 'dantian-policy-management' ),
										),
									)
								);
							?>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			<?php endif; ?>

		</div>

		<?php
		// FREE-L11 — the Version History, snapshots and rollback: the same renderer
		// the block editor's Version history modal shows.
		$this->render_version_history_body( $post, is_array( $changelog ) ? $changelog : array(), $snapshots, $approver_set, true );
	}

	/**
	 * Print one Version History row (a `<tr>`).
	 *
	 * The only renderer of a changelog row: the classic box and the block editor's
	 * Version history modal print it in the table loop, and the inline save returns
	 * it ({@see changelog_row_html()}), so the row is the same however it is reached.
	 *
	 * @param array<string,mixed> $entry    The changelog entry.
	 * @param int                 $index    The entry's position in the stored (oldest-first) array.
	 * @param bool                $can_edit Whether to print Edit/Delete ({@see changelog_rewrite_refusal()}).
	 */
	private function render_changelog_row( array $entry, int $index, bool $can_edit ): void {
		// `data-value` keeps the stored text (the inline editor edits it); the cell
		// shows a system-written entry in the viewer's language (F-S39-07).
		$changes         = $entry['description'] ?? '';
		$changes_shown   = Versioning::entry_description( $entry );
		$version         = $entry['version'] ?? '';
		$type            = $entry['type'] ?? 'minor';
		$date            = $entry['date'] ?? '';
		$author_id       = $entry['author'] ?? 0;
		$approved_by_raw = $entry['approved_by'] ?? '';

		// Get author name - check author_name first, then resolve from author ID
		$author_display = '—';
		if ( ! empty( $entry['author_name'] ) ) {
			$author_display = $entry['author_name'];
		} elseif ( ! empty( $entry['author'] ) && is_numeric( $entry['author'] ) ) {
			$author_user = get_userdata( (int) $entry['author'] );
			if ( $author_user ) {
				$author_display = $author_user->display_name;
			}
		}

		// The approver is a user ID.
		$approved_display = '—';
		if ( ! empty( $entry['approved_by'] ) && is_numeric( $entry['approved_by'] ) ) {
			$approved_user = get_userdata( (int) $entry['approved_by'] );
			if ( $approved_user ) {
				$approved_display = $approved_user->display_name;
			}
		}
		// F-S44-04 — approved from the emailed link with no approver to name.
		$channel_label = self::decision_channel_label( (array) $entry );
		if ( '' !== $channel_label ) {
			$approved_display = $channel_label;
		}
		?>
		<tr class="dpma-changelog-row" data-index="<?php echo esc_attr( $index ); ?>">
			<td class="dpma-version" data-value="<?php echo esc_attr( $version ); ?>"><?php echo esc_html( $version ); ?></td>
			<td class="dpma-type" data-value="<?php echo esc_attr( $type ); ?>">
				<?php if ( $type === 'major' ) : ?>
					<span class="dpma-badge dpma-badge-major"><?php esc_html_e( 'Major', 'dantian-policy-management' ); ?></span>
				<?php elseif ( $type === 'patch' ) : ?>
					<span class="dpma-badge dpma-badge-patch"><?php esc_html_e( 'Patch', 'dantian-policy-management' ); ?></span>
				<?php else : ?>
					<span class="dpma-badge dpma-badge-minor"><?php esc_html_e( 'Minor', 'dantian-policy-management' ); ?></span>
				<?php endif; ?>
			</td>
			<td class="dpma-date" data-value="<?php echo esc_attr( $date ); ?>"><?php echo esc_html( $date ); ?></td>
			<td class="dpma-changes" data-value="<?php echo esc_attr( $changes ); ?>">
				<?php echo esc_html( $changes_shown ); ?>
			</td>
			<td class="dpma-author" data-value="<?php echo esc_attr( $author_id ); ?>"><?php echo esc_html( $author_display ); ?></td>
			<td class="dpma-approved" data-value="<?php echo esc_attr( $approved_by_raw ); ?>"><?php echo esc_html( $approved_display ); ?></td>
			<td class="dpma-actions">
				<?php
				if ( $can_edit ) :
					// F-S3-07: a list of rows needs buttons that name their row (WCAG 2.4.6);
					// the visible "Edit" / "Delete" stays inside the accessible name (2.5.3).
					$action_labels = self::changelog_action_labels( (string) $version );
					$edit_label    = $action_labels['edit'];
					$delete_label  = $action_labels['delete'];
					// no-js-exempt: the inline editor is changelog.js; without JS the history stays visible and read-only, by design (rewriting a published entry is not offered as a plain form post).
					?>
					<button type="button" class="button button-small dpma-edit-entry" aria-label="<?php echo esc_attr( $edit_label ); ?>">
						<?php esc_html_e( 'Edit', 'dantian-policy-management' ); ?>
					</button>
					<?php /* no-js-exempt: deleting a published entry is a changelog.js inline confirm; without JS the history stays read-only by design, so a stray click cannot erase the audit record. */ ?>
					<button type="button" class="button button-small button-link-delete dpma-delete-entry" aria-label="<?php echo esc_attr( $delete_label ); ?>">
						<?php esc_html_e( 'Delete', 'dantian-policy-management' ); ?>
					</button>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * The Version History row for one entry as markup, for the inline save's response
	 * ({@see render_changelog_row()}).
	 *
	 * @param array<string,mixed> $entry    The changelog entry.
	 * @param int                 $index    Its position in the stored array.
	 * @param bool                $can_edit Whether to print Edit/Delete.
	 * @return string The `<tr>`.
	 */
	private function changelog_row_html( array $entry, int $index, bool $can_edit ): string {
		ob_start();
		$this->render_changelog_row( $entry, $index, $can_edit );
		return trim( (string) ob_get_clean() );
	}

	/**
	 * FREE-L11 — the Version History (changelog rows), the version snapshots
	 * and rollback: the part of the classic Version & Changelog box the block
	 * editor shows in its Version history modal, from the REST route
	 * `dpma/v1/documents/{id}/version-history` ({@see version_history_payload()}).
	 * One renderer, so the row markup is the same in both editors.
	 *
	 * @param \WP_Post                           $post          Document.
	 * @param array                              $changelog     Its changelog.
	 * @param array                              $snapshots     Its snapshot summaries.
	 * @param array{ids: int[], truncated: bool} $approver_set  Approver choices (approver_choice_set()).
	 * @param bool                               $print_islands Print the inline editor's and rollback's JSON islands
	 *                                                          (the classic box); the REST payload carries them as data.
	 */
	private function render_version_history_body( \WP_Post $post, array $changelog, array $snapshots, array $approver_set, bool $print_islands ): void {
		?>
		<div class="dpma-version-history dpma-admin-root">
			<?php if ( ! empty( $changelog ) ) : ?>
				<div class="dpma-changelog-list">
					<h5><?php esc_html_e( 'Version History', 'dantian-policy-management' ); ?></h5>
					<?php
					// The column headers carry ids so the inline editor's fields
					// can take their accessible names from them (JS26-F2-06).
					//
					// F24-01 / F-S31-03 — Edit/Delete only for someone the
					// handlers accept: the same rule, from the same predicate.
					$can_edit_history = '' === $this->changelog_rewrite_refusal( (int) $post->ID );
					?>
					<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Change log', 'dantian-policy-management' ); ?>">
					<table class="widefat striped dpma-changelog-table">
						<thead>
							<tr>
								<th scope="col" id="dpma-changelog-col-version"><?php esc_html_e( 'Version', 'dantian-policy-management' ); ?></th>
								<th scope="col" id="dpma-changelog-col-type"><?php esc_html_e( 'Type', 'dantian-policy-management' ); ?></th>
								<th scope="col" id="dpma-changelog-col-date"><?php esc_html_e( 'Date', 'dantian-policy-management' ); ?></th>
								<th scope="col" id="dpma-changelog-col-changes"><?php esc_html_e( 'Changes', 'dantian-policy-management' ); ?></th>
								<th scope="col" id="dpma-changelog-col-author"><?php esc_html_e( 'Author', 'dantian-policy-management' ); ?></th>
								<th scope="col" id="dpma-changelog-col-approved"><?php esc_html_e( 'Approved By', 'dantian-policy-management' ); ?></th>
								<th scope="col" class="dpma-actions-col"><?php esc_html_e( 'Actions', 'dantian-policy-management' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( array_reverse( $changelog ) as $index => $entry ) : ?>
								<?php
								// One renderer for the row: the AJAX save returns the same markup
								// (changelog_row_html()). Stored oldest-first, shown newest-first,
								// so the stored index is the reversed position.
								$this->render_changelog_row( (array) $entry, count( $changelog ) - 1 - $index, $can_edit_history );
								?>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>
					<input type="hidden" id="dpma-ajax-nonce" value="<?php echo esc_attr( wp_create_nonce( 'dpma_changelog_ajax' ) ); ?>">
					<input type="hidden" id="dpma-post-id" value="<?php echo esc_attr( $post->ID ); ?>">
					<?php
					// JS26-F2-01: the inline editor's user dropdowns are built from
					// this DATA, not cloned from #dpma_new_approved_by. That control
					// renders as a <select>, a hidden input or not at all depending
					// on site configuration, and cloning the hidden-input shape threw
					// on every Edit click on a fresh install. Same id list the add
					// form offers (get_approver_choices()), so the edit path can
					// never offer an approver the save path would reject.
					//
					// JS26-F2-24: authors are a SEPARATE list — anyone who can edit
					// documents. The author dropdown used to be the approver list,
					// so a non-approver author could not be chosen, and with no
					// approver control at all it degraded to a raw user-ID box.
					//
					// PV-F-S38-01: the roster is the inline EDITOR's data, so it is
					// printed only for someone who can open that editor — the same
					// $can_edit_history that shows the Edit button. Anyone else was
					// handed every author and approver name for nothing, and cost
					// the render a user query. changelog.js reads a missing island
					// as an empty list.
					$authors_truncated = false;
					if ( $can_edit_history ) {
						$changelog_choices = $this->changelog_choices_data( $approver_set['ids'], $authors_truncated );
						if ( $print_islands ) {
							Json_Island::defer( 'dpma-changelog-choices', $changelog_choices );
						}
					}
					if ( $can_edit_history && ( $approver_set['truncated'] || $authors_truncated ) ) :
						?>
						<p class="description">
							<?php
							echo esc_html(
								sprintf(
									/* translators: %d: number of users listed in each dropdown. */
									_n( 'The Author and Approved By choices when editing a version show the first %d matching user.', 'The Author and Approved By choices when editing a version show the first %d matching users.', self::USER_CHOICE_LIMIT, 'dantian-policy-management' ),
									(int) self::USER_CHOICE_LIMIT
								)
							);
							?>
						</p>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>

		<?php
		// Rollback section ($snapshots was read, and its authors primed, above).
		?>
		<div class="dpma-rollback-section dpma-rollback-section-divider dpma-admin-root" id="dpma-rollback-section">
			<h4><?php esc_html_e( 'Version Snapshots & Rollback', 'dantian-policy-management' ); ?></h4>
			
			<?php if ( ! empty( $snapshots ) ) : ?>
				<?php
				/*
				 * Without JavaScript (classic box only: $print_islands) the buttons below are named
				 * submit buttons inside core's post form; Versioning::maybe_handle_classic_rollback_post()
				 * answers them on admin_action_editpost and redirects back here with the diff, the
				 * mode or a confirm step in the query string. rollback.js intercepts the same clicks.
				 * Nothing on this path saves the post, and none of it writes without the nonce.
				 */
				$snapshot_ids = array_map( 'intval', array_column( $snapshots, 'id' ) );
				$open_diff    = $print_islands ? Request::get_id( Versioning::ARG_DIFF ) : 0;
				$open_diff    = in_array( $open_diff, $snapshot_ids, true ) ? $open_diff : 0;
				$confirm_id   = $print_islands ? Request::get_id( Versioning::ARG_CONFIRM ) : 0;
				$confirm_id   = in_array( $confirm_id, $snapshot_ids, true ) ? $confirm_id : 0;
				$diff_mode    = $print_islands ? Request::get_key( Versioning::ARG_MODE, array( 'side-by-side', 'inline' ), 'side-by-side' ) : 'side-by-side';
				if ( $print_islands ) {
					wp_nonce_field( Versioning::NONCE_ACTION, Versioning::FIELD_NONCE, false );
					?>
					<input type="hidden" name="<?php echo esc_attr( Versioning::FIELD_MODE_NOW ); ?>" value="<?php echo esc_attr( $diff_mode ); ?>">
					<?php if ( $open_diff > 0 ) : ?>
						<input type="hidden" name="<?php echo esc_attr( Versioning::FIELD_OPEN ); ?>" value="<?php echo absint( $open_diff ); ?>">
					<?php endif; ?>
					<?php
				}
				?>
				<p class="description"><?php esc_html_e( 'Restore document content from a previous saved version. This will create a backup of the current content first.', 'dantian-policy-management' ); ?></p>

				<?php if ( $confirm_id > 0 ) : ?>
					<?php
					$confirm_version = '';
					foreach ( $snapshots as $candidate ) {
						if ( (int) ( $candidate['id'] ?? 0 ) === $confirm_id ) {
							$confirm_version = (string) ( $candidate['version'] ?? '' );
							break;
						}
					}
					?>
					<div class="notice notice-warning inline dpma-rollback-confirm-step" id="dpma-rollback-confirm" role="group" aria-labelledby="dpma-rollback-confirm-question">
						<p id="dpma-rollback-confirm-question"><?php echo esc_html( $this->restore_confirmation_message( $confirm_version ) ); ?></p>
						<p>
							<button type="submit" name="<?php echo esc_attr( Versioning::FIELD_RESTORE_CONFIRMED ); ?>" value="<?php echo absint( $confirm_id ); ?>" class="button button-primary">
								<?php esc_html_e( 'Confirm', 'dantian-policy-management' ); ?>
							</button>
							<a class="button" href="<?php echo esc_url( (string) get_edit_post_link( (int) $post->ID, 'raw' ) ); ?>"><?php esc_html_e( 'Cancel', 'dantian-policy-management' ); ?></a>
						</p>
					</div>
				<?php endif; ?>

				<?php
				// Not a <label>: it names a group of two buttons, labels no field. The id is
				// unique because this markup is also served into the block editor's history modal.
				$diff_mode_label_id = wp_unique_id( 'dpma-diff-mode-label-' );
				?>
				<div class="dpma-diff-mode-toggle dpma-diff-mode-row" role="group" aria-labelledby="<?php echo esc_attr( $diff_mode_label_id ); ?>">
					<span class="dpma-diff-mode-label" id="<?php echo esc_attr( $diff_mode_label_id ); ?>"><?php esc_html_e( 'Diff view:', 'dantian-policy-management' ); ?></span>
					<button type="submit" name="<?php echo esc_attr( Versioning::FIELD_MODE ); ?>" value="side-by-side" class="button button-small dpma-diff-mode-btn" data-mode="side-by-side" aria-pressed="<?php echo esc_attr( 'side-by-side' === $diff_mode ? 'true' : 'false' ); ?>">
						<?php esc_html_e( 'Side by Side', 'dantian-policy-management' ); ?>
					</button>
					<button type="submit" name="<?php echo esc_attr( Versioning::FIELD_MODE ); ?>" value="inline" class="button button-small dpma-diff-mode-btn" data-mode="inline" aria-pressed="<?php echo esc_attr( 'inline' === $diff_mode ? 'true' : 'false' ); ?>">
						<?php esc_html_e( 'Inline', 'dantian-policy-management' ); ?>
					</button>
				</div>
				
				<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Version history', 'dantian-policy-management' ); ?>">
				<table class="widefat striped dpma-version-history-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Version', 'dantian-policy-management' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Date', 'dantian-policy-management' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Saved By', 'dantian-policy-management' ); ?></th>
							<th scope="col">
								<?php esc_html_e( 'Content hash', 'dantian-policy-management' ); ?>
								<span class="dashicons dashicons-info-outline dpma-hash-info-icon" title="<?php esc_attr_e( 'SHA-256 of the canonicalised version content. Recorded at snapshot time and matched against acknowledgement records to prove the document version a user attested to has not changed.', 'dantian-policy-management' ); ?>" aria-hidden="true"></span>
							</th>
							<th scope="col"><?php esc_html_e( 'Actions', 'dantian-policy-management' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( array_reverse( $snapshots ) as $snapshot ) : ?>
							<?php
							// F21-03 — rows are keyed by the snapshot's table id, not its list
							// position: a save between page load and the click shifts every
							// position. rollback.js reads the snapshot id from the buttons'
							// `data-index`; the diff row is reached via the View Changes
							// button's aria-controls.
							$index       = (int) ( $snapshot['id'] ?? 0 );
							$author      = get_userdata( $snapshot['author'] ?? 0 );
							$author_name = $author ? $author->display_name : __( 'Unknown', 'dantian-policy-management' );
							$hash        = isset( $snapshot['content_hash'] ) && is_string( $snapshot['content_hash'] ) ? $snapshot['content_hash'] : '';
							?>
							<tr>
								<td><?php echo esc_html( $snapshot['version'] ?? '—' ); ?></td>
								<td><?php echo esc_html( Clock::format_utc_for_site( (string) ( $snapshot['date'] ?? '' ), '', '—' ) ); // F-S30-02 — stored UTC. ?></td>
								<td><?php echo esc_html( $author_name ); ?></td>
								<td>
									<?php if ( '' !== $hash ) : ?>
										<code title="<?php echo esc_attr( $hash ); ?>" class="dpma-hash-code">
											<?php echo esc_html( substr( $hash, 0, 12 ) . '…' ); ?>
										</code>
									<?php else : ?>
											<span class="dpma-legacy-note" title="<?php esc_attr_e( 'This snapshot has no content hash. Saving the document creates a hashed snapshot for the new version.', 'dantian-policy-management' ); ?>">
											<?php esc_html_e( 'Not hashed', 'dantian-policy-management' ); ?>
										</span>
									<?php endif; ?>
								</td>
								<td>
									<button type="submit" name="<?php echo esc_attr( Versioning::FIELD_RESTORE ); ?>" value="<?php echo absint( $index ); ?>" class="button button-small dpma-rollback-btn" 
										data-index="<?php echo absint( $index ); ?>"
										data-version="<?php echo esc_attr( $snapshot['version'] ?? '' ); ?>"
										data-confirm="<?php echo esc_attr( $this->restore_confirmation_message( (string) ( $snapshot['version'] ?? '' ) ) ); ?>">
										<?php esc_html_e( 'Restore', 'dantian-policy-management' ); ?>
									</button>
									<button type="submit" name="<?php echo esc_attr( Versioning::FIELD_VIEW ); ?>" value="<?php echo absint( $index ); ?>" class="button button-small dpma-rollback-diff-btn" 
										data-index="<?php echo absint( $index ); ?>"
										aria-expanded="<?php echo esc_attr( $index === $open_diff ? 'true' : 'false' ); ?>"
										aria-controls="dpma-rollback-diff-<?php echo absint( $index ); ?>">
										<?php esc_html_e( 'View Changes', 'dantian-policy-management' ); ?>
									</button>
								</td>
							</tr>
							<tr class="dpma-rollback-diff-row" id="dpma-rollback-diff-<?php echo absint( $index ); ?>"<?php echo esc_attr( $index === $open_diff ? '' : ' hidden' ); ?>>
								<td colspan="5">
									<?php // Not a live region: rollback.js announces "Changes loaded." once instead of the whole diff (JS26-F3-11). ?>
									<?php if ( $index === $open_diff ) : ?>
										<?php // Server-rendered for the no-JS View Changes: the same markup the AJAX diff returns (already wp_kses_post'd), so rollback.js treats it as loaded. ?>
										<div class="dpma-rollback-diff" data-loaded="true"><?php echo wp_kses_post( Versioning::instance()->snapshot_diff_html( (int) $post->ID, $index, $diff_mode ) ); ?></div>
									<?php else : ?>
										<div class="dpma-rollback-diff"></div>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				</div>
			<?php else : ?>
				<p class="description dpma-meta-description-muted">
					<?php esc_html_e( 'No version snapshots available yet.', 'dantian-policy-management' ); ?>
					<?php esc_html_e( 'Each time the content of a published document changes, a snapshot of the outgoing version is saved here so it can be compared or restored.', 'dantian-policy-management' ); ?>
				</p>
			<?php endif; ?>
		</div>

		<?php
		if ( $print_islands && ! empty( $snapshots ) ) {
			Plugin::enqueue_module( 'dpma-rollback' );
			Json_Island::defer( 'dpma-rollback-config', $this->rollback_module_config( (int) $post->ID ) );
		}
	}

	/**
	 * FREE-L11 — what the block editor's Version history modal shows: the
	 * server-rendered Version History / snapshots fragment and, as data, the
	 * inline editor's user choices and the rollback module's configuration
	 * (the classic box prints those as JSON islands).
	 *
	 * @param \WP_Post $post Document.
	 * @return array{html: string, choices: array|null, rollback: array|null}
	 */
	public function version_history_payload( \WP_Post $post ): array {
		$changelog = get_post_meta( $post->ID, 'dpma_changelog', true );
		$changelog = is_array( $changelog ) ? $changelog : array();
		$snapshots = Versioning::instance()->get_snapshot_summaries( $post->ID );
		$approvers = $this->approver_choice_set( (int) $post->ID );
		$this->prime_versioning_users( $approvers['ids'], 0, array(), $changelog, $snapshots );

		ob_start();
		$this->render_version_history_body( $post, $changelog, $snapshots, $approvers, false );
		$html = (string) ob_get_clean();

		$truncated = false;
		$choices   = '' === $this->changelog_rewrite_refusal( (int) $post->ID )
			? $this->changelog_choices_data( $approvers['ids'], $truncated )
			: null;

		return array(
			'html'     => $html,
			'choices'  => $choices,
			'rollback' => empty( $snapshots ) ? null : $this->rollback_module_config( (int) $post->ID ),
		);
	}

	/**
	 * The changelog inline editor's user choices (the `dpma-changelog-choices`
	 * data): approvers — the ids the add form offers — and authors, a separate
	 * list (JS26-F2-24).
	 *
	 * S63-02 — the version history payload reads this twice in one request, once
	 * while it renders the body and once for its data, so the answer is held per
	 * approver list and viewer. Each caller keeps its own gate (PV-F-S38-01): the
	 * memo is only reached by a viewer who may edit the history.
	 *
	 * @param int[] $approver_ids      Approver choice ids.
	 * @param bool  $authors_truncated Set when the author list was cut short.
	 * @return array{approvers: array, authors: array}
	 */
	private function changelog_choices_data( array $approver_ids, bool &$authors_truncated ): array {
		$memo_key = implode( ',', $approver_ids ) . '|' . get_current_user_id();
		if ( ! isset( $this->changelog_choices_memo[ $memo_key ] ) ) {
			$truncated = false;
			$choices   = array(
				'approvers' => $this->changelog_user_choices(
					$approver_ids,
					__( '— Select Approver —', 'dantian-policy-management' )
				),
				'authors'   => $this->changelog_author_choices( $truncated ),
			);

			$this->changelog_choices_memo[ $memo_key ] = array(
				'choices'   => $choices,
				'truncated' => $truncated,
			);
		}

		$authors_truncated = $this->changelog_choices_memo[ $memo_key ]['truncated'];
		return $this->changelog_choices_memo[ $memo_key ]['choices'];
	}

	/**
	 * The rollback module's configuration (the `dpma-rollback-config` data).
	 *
	 * @param int $post_id Document ID.
	 * @return array<string, mixed>
	 */
	private function rollback_module_config( int $post_id ): array {
		return array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			// Context for the AJAX calls travels in this island, not in a hidden input
			// owned by another section (the changelog's `#dpma-post-id` only renders
			// when a changelog exists).
			'postId'  => $post_id,
			'nonce'   => wp_create_nonce( 'dpma_rollback_nonce' ),
			'i18n'    => array(
				// F23-10: the question itself is each Restore button's data-confirm.
				// This whole-sentence fallback is only for markup without it.
				'confirmRestore'   => __( 'Restore this version? The current content will be backed up first.', 'dantian-policy-management' ),
				'restoring'        => __( 'Restoring...', 'dantian-policy-management' ),
				'rollbackFailed'   => __( 'Rollback failed.', 'dantian-policy-management' ),
				// Fallback for a success response that carries no message payload
				// (audit 2026-08-12, JS-C-19).
				'rollbackComplete' => __( 'Rollback complete.', 'dantian-policy-management' ),
				'restore'          => __( 'Restore', 'dantian-policy-management' ),
				'error'            => __( 'An error occurred.', 'dantian-policy-management' ),
				// F-S5-04: a restore is not idempotent, so when no usable response came back
				// the outcome is unknown. Reload shows the true state before another attempt.
				'outcomeUnknown'   => __( 'We could not confirm the restore. Reload the page to check before trying again.', 'dantian-policy-management' ),
				'reload'           => __( 'Reload', 'dantian-policy-management' ),
				'loadingChanges'   => __( 'Loading changes…', 'dantian-policy-management' ),
				'unableToLoad'     => __( 'Unable to load changes.', 'dantian-policy-management' ),
				// JS26-F3-11: announced once, instead of reading the whole diff.
				'changesLoaded'    => __( 'Changes loaded.', 'dantian-policy-management' ),
				'confirm'          => __( 'Confirm', 'dantian-policy-management' ),
				'cancel'           => __( 'Cancel', 'dantian-policy-management' ),
			),
		);
	}
}
