<?php
/**
 * Shortcodes — Acknowledgement user views
 *
 * Extracted from class-shortcodes.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

// The one reader of `dpma_document_list_max` (F-S52-02); loaded here so a host of this trait finds it.
require_once __DIR__ . '/class-document-list-ceiling.php';

trait Shortcodes_Acknowledgements_Trait {
	public function render_my_acknowledgements( array $atts = array() ): string {
		// The base sheet first, before any branch can return markup: the gates and
		// "no results" notices use its classes too, and outside post_content this
		// is the only enqueue (OOS-F1-A). No entry module: nothing here drives it.
		wp_enqueue_style( 'dpma-frontend' );

		if ( ! is_user_logged_in() ) {
			return $this->render_login_gate( __( 'Please log in to view your acknowledgements.', 'dantian-policy-management' ) );
		}

		$atts = shortcode_atts(
			array(
				'show_acknowledged' => 'true',
				'show_pending'      => 'true',
				'user_id'           => 0,
				// A11Y-04: the "Acknowledgement Status for %s" title was a
				// hardcoded <h3> and is this shortcode's first heading, so it
				// skipped <h2> beneath the page <h1> (WCAG 1.3.1). Not
				// axe-confirmed — it renders only when viewing another user's
				// acknowledgements, which the crawl did not exercise — but it
				// is the same defect as the confirmed ones in this cluster.
				'heading_level'     => '2',
			),
			$atts,
			'dpma_my_acknowledgements'
		);

		$heading_tag = $this->clamp_heading_tag( $atts['heading_level'] );

		$user_id        = get_current_user_id();
		$requested_user = absint( $atts['user_id'] );

		// Check if viewing another user's acknowledgements
		$viewing_other_user = ( $requested_user > 0 && $requested_user !== $user_id );

		// If viewing another user, check permissions and switch user_id; the name
		// shown in the heading is read in the same step.
		$user_display_name = '';
		if ( $viewing_other_user ) {
			// F-S33-06 — the object-level meta capability over THIS user, as the
			// AJAX sibling asks (map_meta_cap applies the core rules a class check
			// skips, e.g. only a super admin acting on one on multisite).
			//
			// OOS-PHP-26 (PV-F-S57-01) — the user is read only after that proof, and
			// an ID that holds no user gets the very same reply, so this page cannot
			// be used to tell which IDs exist.
			$user = current_user_can( 'edit_user', $requested_user ) ? get_userdata( $requested_user ) : false;
			if ( ! $user ) {
				// 2E-007: no onward link here — this IS the "my
				// acknowledgements" shortcode; the page author configured it
				// to request another user's records, which this visitor
				// can't view. State who may view someone else's records,
				// without leaking which capability, rather than a dead end.
				return $this->render_permission_gate( __( 'Viewing another person\'s acknowledgements is limited to administrators who manage other users. This page is configured to show a specific person\'s records — contact your site administrator if that seems wrong.', 'dantian-policy-management' ) );
			}
			$user_id           = $requested_user;
			$user_display_name = $user->display_name;
		}

		$show_acknowledged = $atts['show_acknowledged'] === 'true';
		$show_pending      = $atts['show_pending'] === 'true';

		$acknowledgements = Acknowledgements::instance();

		// F-S47-02 — classify over IDs. The candidates are the cached
		// ack-required universe (the same one the outstanding summaries use),
		// narrowed to what this viewer may list by the SQL visibility filter, as
		// the meta-scan query this replaces was. The candidates' post rows and
		// predicate data are primed in one batch before the loop decides who
		// must acknowledge what; no term cache is primed for that, and none is
		// needed after it: the rendered rows read no term.
		//
		// The universe is bounded by admin curation of the ack-required flag, so
		// there is no default ceiling; a site that hooked `dpma_document_list_max`
		// keeps the bound it chose (as the hub does).
		//
		// F-S50-01 — that bound cuts the CANDIDATES, in date order, before the
		// obligation predicate runs, so a cut list can leave out arbitrary
		// obligations. The query asks for one row past the bound: a row past it is
		// the signal that the list may be incomplete, and is said so below rather
		// than the table passing as the whole picture.
		$universe  = $acknowledgements->get_ack_required_document_ids();
		$ceiling   = Document_List_Ceiling::read();
		$truncated = false;

		$candidate_doc_ids = array();
		if ( ! empty( $universe ) ) {
			$candidate_doc_ids = array_map(
				'intval',
				(array) get_posts(
					array(
						'post_type'              => Content_Keys::document(),
						'post_status'            => 'publish',
						'post__in'               => $universe,
						'posts_per_page'         => $ceiling > 0 ? $ceiling + 1 : count( $universe ),
						'fields'                 => 'ids',
						'suppress_filters'       => false, // The visibility SQL filter hooks the query clauses.
						'dpma_apply_visibility'  => true, // S3-1: SQL visibility filter.
						'no_found_rows'          => true, // PERF-F5-R: found_posts/max_num_pages never read here.
						'update_post_meta_cache' => false, // Primed once below.
						'update_post_term_cache' => false, // No row reads a term.
					)
				)
			);
			if ( $ceiling > 0 && count( $candidate_doc_ids ) > $ceiling ) {
				$candidate_doc_ids = array_slice( $candidate_doc_ids, 0, $ceiling );
				$truncated         = true;
			}
		}

		// F-S56-01 — the ids-only query loaded no post row, and the predicate
		// reads each candidate's post (the actionable check), meta, role terms,
		// list members and this user's ack row: prime them all for the batch
		// before the loop, so the get_user_acknowledgement() /
		// has_valid_acknowledgement() calls inside it are cache hits too.
		$acknowledgements->prime_obligation_batch( $candidate_doc_ids, $user_id );

		$rows = array();

		foreach ( $candidate_doc_ids as $document_id ) {
			if ( ! $acknowledgements->user_must_acknowledge( $document_id, $user_id ) ) {
				continue;
			}

			$record    = $acknowledgements->get_user_acknowledgement( $document_id, $user_id );
			$has_valid = $record ? $acknowledgements->has_valid_acknowledgement( $document_id, $user_id ) : false;

			$status = Acknowledgements::status_for( $record, $has_valid );

			if ( $status === 'acknowledged' && ! $show_acknowledged ) {
				continue;
			}
			if ( $status !== 'acknowledged' && ! $show_pending ) {
				continue;
			}

			$rows[] = array(
				'document_id' => $document_id,
				'record'      => $record,
				'status'      => $status,
			);
		}

		// The rendered rows' post objects come from the cache the batch prime above
		// filled, in the order the query returned them. A row prints the permalink,
		// title, status, dates and version, so no term is read and none is primed.
		if ( ! empty( $rows ) ) {
			foreach ( $rows as $index => $row ) {
				$document = get_post( $row['document_id'] );
				if ( ! $document ) {
					unset( $rows[ $index ] );
					continue;
				}
				$rows[ $index ]['document'] = $document;
			}
		}

		// F-S50-01 — the notice shares the voice of the other list notices. It also
		// follows an empty result: nothing found within a cut list is not the same as
		// nothing required, and its styles live in the reports sheet.
		$ceiling_text = '';
		if ( $truncated ) {
			wp_enqueue_style( 'dpma-frontend-reports' );
			$ceiling_text = sprintf(
				/* translators: %s: the number of documents the site limits this list to, formatted for the site locale. */
				__( 'This list may be incomplete: the site limits how many documents it checks to %s.', 'dantian-policy-management' ),
				number_format_i18n( $ceiling )
			);
		}

		if ( empty( $rows ) ) {
			$none = '<p class="dpma-no-results">' . esc_html__( 'No acknowledgement requirements found.', 'dantian-policy-management' ) . '</p>';
			if ( '' !== $ceiling_text ) {
				$none .= '<p class="dpma-ack-ceiling-truncated dpma-notice dpma-notice-info" role="status">' . esc_html( $ceiling_text ) . '</p>';
			}
			return $none;
		}

		wp_enqueue_style( 'dpma-frontend-reports' );

		// One label map for the whole render, not one per row (F-S45-02).
		$status_labels = Acknowledgements::status_labels();

		ob_start();
		?>
		<div class="dpma-acknowledgements">
			<?php if ( '' !== $ceiling_text ) : ?>
				<p class="dpma-ack-ceiling-truncated dpma-notice dpma-notice-info" role="status"><?php echo esc_html( $ceiling_text ); ?></p>
			<?php endif; ?>
			<?php if ( $viewing_other_user && $user_display_name ) : ?>
				<<?php echo esc_html( $heading_tag ); ?> class="dpma-acknowledgements-title">
					<?php
					printf(
						/* translators: %s: User display name */
						esc_html__( 'Acknowledgement Status for %s', 'dantian-policy-management' ),
						esc_html( $user_display_name )
					);
					?>
				</<?php echo esc_html( $heading_tag ); ?>>
			<?php endif; ?>
			<?php
			// Show "Reading record" column only when read-time capture is
			// actually enabled (dpma_readtime_telemetry_enabled, off by
			// default) AND the org has opted to surface it to users
			// (dpma_readtime_show_user_record, on by default). Without the
			// capture check, the column rendered "—" for every row whenever
			// capture was off but the show-to-user preference was left at
			// its default — a disabled feature surfacing its own absence.
			$show_reading_record = (bool) get_option( 'dpma_readtime_telemetry_enabled', false )
				&& (bool) get_option( 'dpma_readtime_show_user_record', true );
			?>
			<table class="dpma-ack-table" role="table">
				<caption class="screen-reader-text"><?php esc_html_e( 'Acknowledgement Status', 'dantian-policy-management' ); ?></caption>
				<thead role="rowgroup">
					<tr role="row">
						<th scope="col" role="columnheader"><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Status', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Acknowledged On', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Expires', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Version', 'dantian-policy-management' ); ?></th>
						<?php if ( $show_reading_record ) : ?>
							<th scope="col" role="columnheader"><?php esc_html_e( 'Reading record', 'dantian-policy-management' ); ?></th>
						<?php endif; ?>
					</tr>
				</thead>
				<tbody role="rowgroup">
					<?php foreach ( $rows as $row ) : ?>
						<?php
						$record        = $row['record'];
						$status        = $row['status'];
						$ack_date      = $record ? Acknowledgements::format_acknowledged_at( $record, false, '—' ) : '—';
						$expires       = $record ? Clock::format_utc_for_site( (string) $record->expires_at, (string) get_option( 'date_format' ), '—' ) : '—';
						$version       = $record ? $record->version : Meta_Fields::current_version( $row['document']->ID );

						$reading_record = '';
						if ( $show_reading_record && $record ) {
							$dwell = isset( $record->dwell_seconds ) && null !== $record->dwell_seconds ? (int) $record->dwell_seconds : null;
							$reach = isset( $record->scroll_pct ) && null !== $record->scroll_pct ? (int) $record->scroll_pct : null;
							if ( null !== $dwell || null !== $reach ) {
								$bits = array();
								if ( null !== $dwell ) {
									$mins   = intdiv( $dwell, 60 );
									$secs   = $dwell % 60;
									$bits[] = $mins > 0
										? sprintf(
											/* translators: 1: whole minutes, 2: remaining seconds (zero-padded). Keep the unit letters short, e.g. 5m03s. */
											__( '%1$dm%2$02ds', 'dantian-policy-management' ),
											$mins,
											$secs
										)
										: sprintf(
											/* translators: %d: seconds. Keep the unit letter short, e.g. 42s. */
											__( '%ds', 'dantian-policy-management' ),
											$secs
										);
								}
								if ( null !== $reach ) {
									$bits[] = sprintf(
										/* translators: %d: reading reach percent */
										__( '%d%% reach', 'dantian-policy-management' ),
										$reach
									);
								}
								$reading_record = implode(
									/* translators: separator between the parts of a reading record (time read, reach), e.g. "2m05s · 80% reach" */
									_x( ' · ', 'reading-record separator', 'dantian-policy-management' ),
									$bits
								);
							}
						}
						?>
						<tr role="row">
							<td role="cell" data-label="<?php echo esc_attr__( 'Document', 'dantian-policy-management' ); ?>">
								<a href="<?php echo esc_url( get_permalink( $row['document']->ID ) ); ?>">
									<?php echo esc_html( $row['document']->post_title ); ?>
								</a>
							</td>
							<td role="cell" data-label="<?php echo esc_attr__( 'Status', 'dantian-policy-management' ); ?>">
								<span class="dpma-status dpma-status-<?php echo esc_attr( $status ); ?>">
									<?php echo esc_html( $status_labels[ $status ] ?? $status ); ?>
								</span>
							</td>
							<td role="cell" data-label="<?php echo esc_attr__( 'Acknowledged On', 'dantian-policy-management' ); ?>"><?php echo esc_html( $ack_date ); ?></td>
							<td role="cell" data-label="<?php echo esc_attr__( 'Expires', 'dantian-policy-management' ); ?>"><?php echo esc_html( $expires ); ?></td>
							<td role="cell" data-label="<?php echo esc_attr__( 'Version', 'dantian-policy-management' ); ?>"><?php echo esc_html( $version ); ?></td>
							<?php if ( $show_reading_record ) : ?>
								<td role="cell" data-label="<?php echo esc_attr__( 'Reading record', 'dantian-policy-management' ); ?>">
									<?php if ( '' !== $reading_record ) : ?>
										<?php echo esc_html( $reading_record ); ?>
									<?php else : ?>
										<span class="dpma-ack-record-empty">—</span>
									<?php endif; ?>
								</td>
							<?php endif; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		return ob_get_clean();
	}

	/**
	 * Render compliance report for trainers/admins.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_compliance_report( array $atts = array() ): string {
		// The base sheet first, before any branch can return markup: the gates and
		// "no results" notices use its classes too, and outside post_content this
		// is the only enqueue (OOS-F1-A). No entry module: nothing here drives it.
		wp_enqueue_style( 'dpma-frontend' );

		// UXR-01: a logged-out visitor is not "denied" — they simply need to
		// log in. Show the neutral/informational login gate (with the correct
		// redirect back) instead of the red permission dead-end, which is
		// reserved for a logged-in user who lacks the capability.
		if ( ! is_user_logged_in() ) {
			return $this->render_login_gate( __( 'Please log in to view this compliance report.', 'dantian-policy-management' ) );
		}

		$capability = apply_filters( 'dpma_compliance_report_capability', 'manage_options' );
		if ( ! current_user_can( $capability ) ) {
			// 2E-007: state who this surface is for and route the visitor to
			// the thing they can see instead — their own acknowledgements —
			// when a page for it is actually known (never invented; see
			// resolve_my_acknowledgements_page_url()).
			return $this->render_permission_gate(
				__( 'This report covers the whole organisation and is limited to compliance administrators.', 'dantian-policy-management' ),
				$this->resolve_my_acknowledgements_page_url(),
				__( 'View your own acknowledgements', 'dantian-policy-management' )
			);
		}

		$atts = shortcode_atts(
			array(
				'document_id' => 0,
				'roles'       => '',
				'limit'       => 200,
			),
			$atts,
			'dpma_compliance_report'
		);

		$document_id = absint( $atts['document_id'] );
		if ( ! $document_id ) {
			if ( ! current_user_can( 'edit_pages' ) ) {
				return '';
			}
			return '<p class="dpma-error">' . esc_html__( 'This shortcode needs a document. Add the document ID, e.g. [dpma_compliance_report document_id="123"] (find the ID in the address bar when editing the document).', 'dantian-policy-management' ) . '</p>';
		}

		// F26-05: the capability above is a class-level gate (the filter exists so
		// a site can delegate this report to trainers), so the chosen post is
		// checked here as an object: it must be a document, and a user who is not
		// a site administrator must be able to edit it or, when it is published,
		// view it. A draft or restricted-audience document answers exactly like a
		// missing one, so its existence and roster are not disclosed.
		$document = get_post( $document_id );
		if ( ! $document || Content_Keys::document() !== $document->post_type ) {
			return '<p class="dpma-error">' . esc_html__( 'Document not found.', 'dantian-policy-management' ) . '</p>';
		}
		if (
			! current_user_can( 'manage_options' )
			&& ! current_user_can( 'edit_post', $document_id )
			&& ! ( 'publish' === $document->post_status && Visibility::instance()->user_can_view( $document_id ) )
		) {
			return '<p class="dpma-error">' . esc_html__( 'Document not found.', 'dantian-policy-management' ) . '</p>';
		}

		// Audience: roles ∪ saved-selector lists (G15). When the shortcode
		// is invoked with a `roles=…` filter, restrict to the requested
		// roles and drop the selector-list audience for the duration of
		// this report so the filter remains predictable.
		$target_roles = \Dpma\Audience::get_target_roles( $document_id );
		$audience_ids = array();
		// F-S50-02 — whether the SITE's audience limit cut this audience, apart from
		// the report's own `limit`: past it people are neither listed nor counted.
		$audience_cut = false;
		if ( ! empty( $atts['roles'] ) ) {
			$requested_roles = array_map( 'sanitize_key', array_filter( array_map( 'trim', explode( ',', $atts['roles'] ) ) ) );
			$target_roles    = array_intersect( $target_roles, $requested_roles );
			if ( ! empty( $target_roles ) ) {
				// BL-F1-06: through the audience chokepoint, so the ceiling and
				// its truncation record apply here too. A bare get_users(
				// role__in ) materialised every matching user.
				foreach ( \Dpma\Audience::get_user_ids_for_roles( array_values( $target_roles ), $audience_cut ) as $rid ) {
					$audience_ids[ (int) $rid ] = (int) $rid;
				}
			}
		} else {
			$audience_ids = array_flip( \Dpma\Audience::get_target_user_ids( $document_id ) );
			$audience_cut = isset( \Dpma\Audience::get_truncated_documents()[ $document_id ] );
		}

		if ( empty( $audience_ids ) ) {
			return '<p class="dpma-no-results">' . esc_html__( 'No audience configured for this document.', 'dantian-policy-management' ) . '</p>';
		}

		$acknowledgements = Acknowledgements::instance();

		// OOS-V1-2 (FREE-H3) — the roster is the REQUIRED audience, as on the
		// admin report (Acknowledgements_Admin::policy_report_page()): someone in
		// the target audience who may not open the document (a Restricted or
		// Confidential one with no Target Audience, or one their role is not in)
		// is not obligated, and must not be listed as "pending".
		$audience_ids = array_flip( $acknowledgements->get_required_user_ids( $document_id, array_keys( $audience_ids ) ) );
		if ( empty( $audience_ids ) ) {
			return '<p class="dpma-no-results">' . esc_html__( 'Nobody in this document\'s acknowledgement audience can open it, so nobody is required to acknowledge it. Check its Target Audience.', 'dantian-policy-management' ) . '</p>';
		}

		// get_users() reads a `number` below 1 as "no limit", so the floor keeps
		// limit="0" (or a non-numeric value) from lifting the cap.
		$limit = max( 1, absint( $atts['limit'] ) );
		$users = get_users(
			array(
				'include' => array_keys( $audience_ids ),
				'fields'  => array( 'ID', 'display_name' ),
				'number'  => $limit,
			)
		);

		if ( empty( $users ) ) {
			return '<p class="dpma-no-results">' . esc_html__( 'No users found for the selected roles.', 'dantian-policy-management' ) . '</p>';
		}

		wp_enqueue_style( 'dpma-frontend-reports' );

		// PF-F37-5 — read only the rows this report renders: one SELECT over the
		// document x the (at most `limit`) listed people, misses null-filled so the
		// per-row reads below are cache hits. The document's whole history, joined
		// to users, was loaded to show at most `limit` people.
		$acknowledgements->prewarm_matrix(
			array( $document_id ),
			array_map( static fn( $listed ) => (int) $listed->ID, $users )
		);

		// One label map for the whole render, not one per row (F-S45-02).
		$status_labels = Acknowledgements::status_labels();

		ob_start();
		?>
		<div class="dpma-compliance-report">
			<h2 class="dpma-compliance-report-title">
			<?php
				// RF-7: one heading carries both the report name and the document,
				// instead of stacking "Compliance for: {doc}" above the generic
				// "Document Compliance Report" table caption.
				/* translators: %s: document title */
				echo esc_html( sprintf( __( 'Compliance Report — %s', 'dantian-policy-management' ), $document->post_title ) );
			?>
			</h2>
			<?php if ( $audience_cut ) : ?>
				<?php // F-S50-02: the site's audience limit cut this audience; the roster below is not everyone. ?>
				<p class="dpma-compliance-report-audience-cut dpma-notice dpma-notice-info" role="status">
					<?php
					printf(
						/* translators: %s: the site's audience limit, as a number of people */
						esc_html__( 'This audience exceeds the site\'s audience limit of %s people; people beyond it are not listed or counted here.', 'dantian-policy-management' ),
						esc_html( number_format_i18n( \Dpma\Audience::max_audience_users() ) )
					);
					?>
				</p>
			<?php endif; ?>
			<?php if ( count( $audience_ids ) > $limit ) : ?>
				<?php // F26-06: an incomplete roster must never read as a complete one. ?>
				<p class="dpma-compliance-report-truncated dpma-notice dpma-notice-info" role="status">
					<?php
					printf(
						$audience_cut
							/* translators: 1: number of people listed, 2: number of people counted in the audience (a minimum: the site's audience limit cut it) */
							? esc_html__( 'Showing %1$s of at least %2$s people in this audience. Raise the limit attribute, or use the admin compliance report or export, to see everyone.', 'dantian-policy-management' )
							/* translators: 1: number of people listed, 2: number of people in the audience */
							: esc_html__( 'Showing %1$s of %2$s people in this audience. Raise the limit attribute, or use the admin compliance report or export, to see everyone.', 'dantian-policy-management' ),
						esc_html( number_format_i18n( count( $users ) ) ),
						esc_html( number_format_i18n( count( $audience_ids ) ) )
					);
					?>
				</p>
			<?php endif; ?>
			<table class="dpma-ack-table" role="table">
				<caption class="screen-reader-text"><?php esc_html_e( 'Document Compliance Report', 'dantian-policy-management' ); ?></caption>
				<thead role="rowgroup">
					<tr role="row">
						<th scope="col" role="columnheader"><?php esc_html_e( 'User', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Status', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Acknowledged On', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Expires', 'dantian-policy-management' ); ?></th>
						<th scope="col" role="columnheader"><?php esc_html_e( 'Version', 'dantian-policy-management' ); ?></th>
					</tr>
				</thead>
				<tbody role="rowgroup">
					<?php foreach ( $users as $user ) : ?>
						<?php
						$record    = $acknowledgements->get_user_acknowledgement( $document_id, (int) $user->ID );
						$has_valid = $record ? $acknowledgements->has_valid_acknowledgement( $document_id, (int) $user->ID ) : false;
						$status    = Acknowledgements::status_for( $record, $has_valid );

						$ack_date = $record ? Acknowledgements::format_acknowledged_at( $record, false, '—' ) : '—';
						$expires  = $record ? Clock::format_utc_for_site( (string) $record->expires_at, (string) get_option( 'date_format' ), '—' ) : '—';
						$version  = $record ? $record->version : Meta_Fields::current_version( $document_id );
						?>
						<tr role="row">
							<td role="cell" data-label="<?php echo esc_attr__( 'User', 'dantian-policy-management' ); ?>"><?php echo esc_html( $user->display_name ); ?></td>
							<td role="cell" data-label="<?php echo esc_attr__( 'Status', 'dantian-policy-management' ); ?>">
								<span class="dpma-status dpma-status-<?php echo esc_attr( $status ); ?>">
									<?php echo esc_html( $status_labels[ $status ] ?? $status ); ?>
								</span>
							</td>
							<td role="cell" data-label="<?php echo esc_attr__( 'Acknowledged On', 'dantian-policy-management' ); ?>"><?php echo esc_html( $ack_date ); ?></td>
							<td role="cell" data-label="<?php echo esc_attr__( 'Expires', 'dantian-policy-management' ); ?>"><?php echo esc_html( $expires ); ?></td>
							<td role="cell" data-label="<?php echo esc_attr__( 'Version', 'dantian-policy-management' ); ?>"><?php echo esc_html( $version ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
		return ob_get_clean();
	}
}
