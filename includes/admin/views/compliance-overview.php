<?php
/**
 * Compliance Overview view (G3).
 *
 * Rendered by Compliance_Overview::render_page().
 *
 * @package Dpma
 *
 * @var array                $kpis       Aggregation result; see Compliance_Overview::get_kpis().
 * @var array<string,string> $tabs       Tab id => label; see Compliance_Overview::tabs().
 * @var string               $active_tab The open tab, one of $tabs' ids; see Compliance_Overview::active_tab().
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Variables are in include scope, not global scope.

$overall            = $kpis['overall'];
$role_breakdown     = $kpis['role_breakdown'];
$risk_breakdown     = $kpis['risk_breakdown'] ?? array();
$expiring_soon      = $kpis['expiring_soon'];
$overdue            = $kpis['overdue'];
// F-S4-02 — each list is a bounded preview; these say it holds more than it shows.
$expiring_soon_more = ! empty( $kpis['expiring_soon_more'] );
$overdue_more       = ! empty( $kpis['overdue_more'] );
$pending_approvals  = (int) ( $kpis['pending_approvals'] ?? 0 );
$review_overdue     = (int) $kpis['review_overdue'];
// D-2 (F-S5-03) — the cached lists are viewer-independent; each document is
// named through the title filter for the viewer rendering them.
$title_filter = \Dpma\Visibility::instance();
$generated_at_human = wp_date(
	get_option( 'date_format' ) . ' ' . get_option( 'time_format' ),
	$kpis['generated_at']
);

// "Overall compliance" is only meaningful once at least one acknowledgement is
// required. With nothing required, a literal "100%" reads as a misleading green
// all-clear, so present a neutral "no data yet" state instead.
// The band is judged on the counts, by the one helper every screen shares (FREE-L16).
$has_compliance_data = $overall['required'] > 0;
$overall_band        = \Dpma\Compliance_Rate::band( (int) $overall['acked'], (int) $overall['required'] );
$percentage_class    = 'dpma-rate-band dpma-rate-band--' . $overall_band;
?>
<div class="wrap dpma-overview-wrap dpma-admin-root">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Compliance Overview', 'dantian-policy-management' ); ?></h1>
	<?php if ( $overall['required'] > 0 ) : ?>
		<?php
		// 2E-017: this is a nonce-protected POST submit, not a link, so it cannot
		// be the GET-linkable core "Add New"-style page-title-action directly —
		// it needs its own <form>. Styling the button itself as
		// .page-title-action (core's native slot for a header-row action next to
		// wp-heading-inline) and keeping the wrapping form inline-flow via
		// .dpma-overview-title-action-form (assets/css/admin-overview.css)
		// reproduces the native look without converting the export to a GET link.
		?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-overview-title-action-form">
		<input type="hidden" name="action" value="dpma_compliance_overview_csv">
		<?php wp_nonce_field( 'dpma_compliance_overview_csv' ); ?>
		<button type="submit" class="page-title-action">
			<?php esc_html_e( 'Export CSV', 'dantian-policy-management' ); ?>
		</button>
	</form>
	<?php endif; ?>
	<hr class="wp-header-end">
	<?php settings_errors( 'dpma-overview' ); ?>
	<?php
	// F-S14-03 follow-up — say which documents' bulk lists the audience size limit cut.
	include __DIR__ . '/audience-truncation-notice.php';
	?>
	<?php
	if ( 0 === $overall['required'] && ! get_user_meta( get_current_user_id(), \Dpma\Privacy_Registry::USER_META_DISMISSED_NOTICE_PREFIX . \Dpma\Privacy_Registry::site_scoped_notice_key( 'setup_prompt' ), true ) ) :
		// UX review 2026-05-19 Tier-3 Bundle C — 2E-D7: copy distinguishes
		// "wizard complete + no documents yet" from "plugin first activated".
		$wizard_done = (bool) get_option( 'dpma_setup_complete' );
		// no-js-exempt: core's common.js adds the dismiss button to an is-dismissible notice; without JS there is no dismiss control and the notice stays until the first acknowledgement is required.
		?>
	<div class="notice notice-info inline is-dismissible dpma-overview-empty-state"
		data-dpma-dismiss-key="setup_prompt"
		data-nonce="<?php echo esc_attr( wp_create_nonce( 'dpma_dismiss_notice' ) ); ?>">
		<h2 class="dpma-u-mt-half-em">
			<?php
			if ( $wizard_done ) :
				esc_html_e( 'You\'re set up — now add your first document', 'dantian-policy-management' );
			else :
				esc_html_e( 'Get started with compliance tracking', 'dantian-policy-management' );
			endif;
			?>
		</h2>
		<?php if ( $wizard_done ) : ?>
		<p><?php esc_html_e( 'Your plugin is configured. Create a document, set "Require Acknowledgement" in its settings, and assign an audience to start tracking compliance.', 'dantian-policy-management' ); ?></p>
		<?php else : ?>
		<p><?php esc_html_e( 'No acknowledgement data yet. Follow these steps to start tracking compliance:', 'dantian-policy-management' ); ?></p>
		<?php endif; ?>
		<ol>
			<li>
				<?php
				printf(
					/* translators: %s: link to add new document */
					esc_html__( '%s and set "Require Acknowledgement" in its settings.', 'dantian-policy-management' ),
					'<a href="' . esc_url( admin_url( 'post-new.php?post_type=' . \Dpma\Content_Keys::document() ) ) . '">' . esc_html__( 'Create a document', 'dantian-policy-management' ) . '</a>'
				);
				?>
			</li>
			<li>
				<?php
				printf(
					/* translators: %s: link to the Acknowledgements & Notifications settings tab */
					esc_html__( 'Assign an audience (roles or users) to the document, or configure the default audience in %s.', 'dantian-policy-management' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=compliance' ) ) . '">' . esc_html__( 'Settings → Acknowledgements & Notifications', 'dantian-policy-management' ) . '</a>'
				);
				?>
			</li>
			<li>
				<?php
				printf(
					/* translators: %s: the [dpma_hub] shortcode. */
					esc_html__( 'Create a page with the %s shortcode so users can find and read documents.', 'dantian-policy-management' ),
					'<code>[dpma_hub]</code>'
				);
				?>
			</li>
		</ol>
		<p>
			<a class="button button-primary" href="<?php echo esc_url( admin_url( 'post-new.php?post_type=' . \Dpma\Content_Keys::document() ) ); ?>">
				<?php esc_html_e( 'Create your first document', 'dantian-policy-management' ); ?>
			</a>
			<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=dpma-settings' ) ); ?>">
				<?php esc_html_e( 'Open Settings', 'dantian-policy-management' ); ?>
			</a>
		</p>
	</div>
	<?php endif; ?>

	<?php
	// D0099 — one tab per server-rendered page (core's nav-tab links, &tab=), so
	// each tab works without JavaScript; the tab list is Compliance_Overview::tabs().
	?>
	<nav class="nav-tab-wrapper wp-clearfix dpma-overview-tabs" aria-label="<?php esc_attr_e( 'Compliance Overview sections', 'dantian-policy-management' ); ?>">
		<?php foreach ( $tabs as $dpma_tab_id => $dpma_tab_label ) : ?>
			<?php if ( (string) $dpma_tab_id === $active_tab ) : ?>
		<a href="<?php echo esc_url( \Dpma\Admin\Compliance_Overview::tab_url( (string) $dpma_tab_id ) ); ?>" class="nav-tab nav-tab-active" aria-current="page"><?php echo esc_html( $dpma_tab_label ); ?></a>
			<?php else : ?>
		<a href="<?php echo esc_url( \Dpma\Admin\Compliance_Overview::tab_url( (string) $dpma_tab_id ) ); ?>" class="nav-tab"><?php echo esc_html( $dpma_tab_label ); ?></a>
			<?php endif; ?>
		<?php endforeach; ?>
	</nav>

	<?php if ( \Dpma\Admin\Compliance_Overview::TAB_SUMMARY === $active_tab ) : ?>
		<div class="dpma-overview-grid">
			<div class="dpma-overview-card dpma-overview-card-headline">
				<h2><?php esc_html_e( 'Overall compliance', 'dantian-policy-management' ); ?></h2>
				<div class="dpma-overview-headline-number <?php echo esc_attr( $percentage_class ); ?>">
					<?php if ( $has_compliance_data ) : ?>
						<?php
						// The sign's placement and spacing are the locale's (the same msgid as
						// Compliance_Rate::format()); the figure is wrapped so the sign can sit
						// smaller around it.
						$dpma_headline_pct = sprintf(
							/* translators: %s: a percentage figure, e.g. 87.5. */
							__( '%s%%', 'dantian-policy-management' ),
							'<span class="dpma-overview-pct-number">' . esc_html( number_format_i18n( $overall['percentage'], 1 ) ) . '</span>'
						);
						echo wp_kses(
							'<span class="dpma-overview-pct-text">' . $dpma_headline_pct . '</span>',
							array( 'span' => array( 'class' => true ) )
						);
						?>
					<?php else : ?>
						<span aria-hidden="true">&mdash;</span>
						<span class="screen-reader-text"><?php esc_html_e( 'No data yet', 'dantian-policy-management' ); ?></span>
					<?php endif; ?>
				</div>
				<?php if ( $has_compliance_data ) : ?>
					<?php
					// FREE-M11: the band is a body-size chip in words beside the figure; a
					// glyph inherited at headline size read as a loading indicator.
					?>
					<p class="dpma-overview-headline-status">
						<?php echo wp_kses( \Dpma\Compliance_Rate::chip_html( (int) $overall['acked'], (int) $overall['required'] ), \Dpma\Compliance_Rate::ALLOWED_HTML ); ?>
					</p>
				<?php endif; ?>
				<p class="dpma-overview-card-meta">
					<?php
					if ( $has_compliance_data ) {
						printf(
							/* translators: 1: number of acknowledgements recorded, 2: total required */
							esc_html__( '%1$s of %2$s required acknowledgements recorded and currently valid.', 'dantian-policy-management' ),
							'<strong>' . esc_html( number_format_i18n( $overall['acked'] ) ) . '</strong>',
							'<strong>' . esc_html( number_format_i18n( $overall['required'] ) ) . '</strong>'
						);
					} else {
						esc_html_e( 'No acknowledgements are required yet. Compliance will appear once you require acknowledgement on a document and assign an audience.', 'dantian-policy-management' );
					}
					?>
				</p>
				<?php
				// The headline figure leads to the people behind it. The Overview needs
				// dpma_view_analytics; the Outstanding Users report needs
				// dpma_view_acknowledgements, so link only a viewer who may open it.
				if (
					$has_compliance_data
					&& (int) $overall['acked'] < (int) $overall['required']
					&& \Dpma\Feature_Flags::is_ack_system_enabled()
					&& current_user_can( 'dpma_view_acknowledgements' )
				) :
					?>
					<p class="dpma-overview-card-action">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=dpma-acknowledgements&tab=reports&filter=outstanding' ) ); ?>"><?php esc_html_e( 'See who is outstanding', 'dantian-policy-management' ); ?></a>
					</p>
				<?php endif; ?>
			</div>

			<div class="dpma-overview-grid__secondary">
				<div class="dpma-overview-card">
					<h2><?php esc_html_e( 'Pending approvals', 'dantian-policy-management' ); ?></h2>
					<div class="dpma-overview-secondary-number">
						<?php echo esc_html( number_format_i18n( $pending_approvals ) ); ?>
					</div>
					<p class="dpma-overview-card-meta">
						<?php
						// The queue needs dpma_manage_settings; this page needs only
						// dpma_view_analytics. Link only a viewer who may open it.
						if ( $pending_approvals > 0 && current_user_can( 'dpma_manage_settings' ) ) :
							?>
							<a href="<?php echo esc_url( admin_url( 'admin.php?page=dpma-pending-approvals' ) ); ?>">
								<?php esc_html_e( 'Review pending versions →', 'dantian-policy-management' ); ?>
							</a>
						<?php elseif ( $pending_approvals > 0 ) : ?>
							<?php esc_html_e( 'Versions awaiting approval.', 'dantian-policy-management' ); ?>
						<?php else : ?>
							<?php esc_html_e( 'No versions awaiting approval.', 'dantian-policy-management' ); ?>
						<?php endif; ?>
					</p>
				</div>

				<div class="dpma-overview-card">
					<h2><?php esc_html_e( 'Documents past review cycle', 'dantian-policy-management' ); ?></h2>
					<div class="dpma-overview-secondary-number">
						<?php echo esc_html( number_format_i18n( $review_overdue ) ); ?>
					</div>
					<p class="dpma-overview-card-meta">
						<?php if ( $review_overdue > 0 ) : ?>
							<?php
							// UX review 2026-05-19 Tier-4 Bundle E — 2E-025: link to
							// pre-filtered list showing only past-review-cycle documents.
							$filtered_url = admin_url(
								'edit.php?post_type=' . sanitize_key( \Dpma\Content_Keys::document() )
								. '&dpma_review_overdue=1'
							);
							?>
							<a href="<?php echo esc_url( $filtered_url ); ?>">
								<?php esc_html_e( 'View overdue documents →', 'dantian-policy-management' ); ?>
							</a>
						<?php else : ?>
							<?php esc_html_e( 'No documents past their review-cycle date.', 'dantian-policy-management' ); ?>
						<?php endif; ?>
					</p>
				</div>

				<div class="dpma-overview-card">
					<h2><?php esc_html_e( 'Expiring soon (30 days)', 'dantian-policy-management' ); ?></h2>
					<div class="dpma-overview-secondary-number">
						<?php
						echo esc_html(
							$expiring_soon_more
								/* translators: %s: number of acknowledgements listed; the list holds more than this. */
								? sprintf( __( '%s+', 'dantian-policy-management' ), number_format_i18n( count( $expiring_soon ) ) )
								: number_format_i18n( count( $expiring_soon ) )
						);
						?>
					</div>
					<p class="dpma-overview-card-meta">
						<?php if ( count( $expiring_soon ) === 0 ) : ?>
							<?php esc_html_e( 'No acknowledgements expiring in the next 30 days.', 'dantian-policy-management' ); ?>
						<?php else : ?>
							<a href="<?php echo esc_url( \Dpma\Admin\Compliance_Overview::tab_url( \Dpma\Admin\Compliance_Overview::TAB_EXPIRING, 'dpma-overview-expiring-table' ) ); ?>">
								<?php esc_html_e( 'View expiring acknowledgements →', 'dantian-policy-management' ); ?>
							</a>
						<?php endif; ?>
					</p>
				</div>

				<div class="dpma-overview-card">
					<h2><?php esc_html_e( 'Already expired', 'dantian-policy-management' ); ?></h2>
					<div class="dpma-overview-secondary-number<?php echo esc_attr( count( $overdue ) > 0 ? ' dpma-rate-band dpma-rate-band--bad' : '' ); ?>">
						<?php
						echo esc_html(
							$overdue_more
								/* translators: %s: number of acknowledgements listed; the list holds more than this. */
								? sprintf( __( '%s+', 'dantian-policy-management' ), number_format_i18n( count( $overdue ) ) )
								: number_format_i18n( count( $overdue ) )
						);
						?>
					</div>
					<p class="dpma-overview-card-meta">
						<?php if ( count( $overdue ) === 0 ) : ?>
							<?php esc_html_e( 'No acknowledgements past their expiry date.', 'dantian-policy-management' ); ?>
						<?php else : ?>
							<a href="<?php echo esc_url( \Dpma\Admin\Compliance_Overview::tab_url( \Dpma\Admin\Compliance_Overview::TAB_EXPIRING, 'dpma-overview-expired-table' ) ); ?>">
								<?php esc_html_e( 'View expired acknowledgements →', 'dantian-policy-management' ); ?>
							</a>
						<?php endif; ?>
					</p>
				</div>
			</div>
		</div>

		<?php if ( ! empty( $kpis['campaign_kpis'] ) ) : ?>
			<?php
			// UX review 2026-05-19 Pass 4 — 2E-D2: long campaign lists used to
			// swamp the headline KPI. Wrap in <details> and default-collapse
			// when there are more than ten campaigns.
			$campaign_count   = count( $kpis['campaign_kpis'] );
			$campaigns_open   = ( $campaign_count <= 10 );
			?>
			<details class="dpma-overview-collapsible"<?php echo esc_attr( $campaigns_open ? ' open' : '' ); ?>>
				<summary>
					<?php esc_html_e( 'Campaign completion', 'dantian-policy-management' ); ?>
					<span class="dpma-overview-collapsible__count">
						<?php
						printf(
							/* translators: %s: number of campaigns */
							esc_html( _n( '(%s campaign)', '(%s campaigns)', $campaign_count, 'dantian-policy-management' ) ),
							esc_html( number_format_i18n( $campaign_count ) )
						);
						?>
					</span>
				</summary>
			<p class="description">
				<?php esc_html_e( 'Completion rate per acknowledgement campaign across its assigned audience.', 'dantian-policy-management' ); ?>
			</p>
			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Campaign completion', 'dantian-policy-management' ); ?>">
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Campaign', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-overview-num"><?php esc_html_e( 'Documents', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-overview-num"><?php esc_html_e( 'Acknowledged', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-overview-num"><?php esc_html_e( 'Pending', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-overview-num"><?php esc_html_e( 'Completion', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Due Date', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Actions', 'dantian-policy-management' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $kpis['campaign_kpis'] as $row ) : ?>
						<?php
						// FREE-H1: a campaign whose documents require nobody has no data — a
						// neutral dash and a way to fix it, never "✓ 100.0%".
						$dpma_campaign_no_data = 0 === (int) $row['required'];

						// Build the due-date cell with colour coding.
						$due_output = '&mdash;';
						if ( '' !== $row['due_date'] ) {
							// F4-17: compare like with like. `due_date` is an
							// admin-entered calendar date in the site's own
							// timezone; gmdate() yields the UTC calendar day, which
							// on a UTC+12/+13 site is yesterday for the first
							// 12-13 hours of local time — so campaigns were
							// reported overdue up to half a day early.
							$today = \Dpma\Clock::today();
							// Show the day in the site's date format like the rest of the screen;
							// a value that is not a real Y-m-d day is shown as stored.
							$due_label = \Dpma\Clock::format_local_date( (string) $row['due_date'], '', (string) $row['due_date'] );
							if ( $row['due_date'] < $today ) {
								$due_output = '<span class="dpma-overdue">'
									. sprintf(
										/* translators: %s: the campaign due date. */
										esc_html__( '%s (overdue)', 'dantian-policy-management' ),
										esc_html( $due_label )
									)
									. '</span>';
							} else {
								// Same basis for the countdown: whole site-calendar
								// days (Clock), not a UTC instant diff. A due date that
								// is not a real day gets no countdown cue.
								$days_left  = \Dpma\Clock::local_days_between( $today, (string) $row['due_date'] );
								$soon_class = ( null !== $days_left && $days_left <= 14 ) ? ' dpma-due-soon' : '';
								$due_output = '<span class="dpma-due-date' . esc_attr( $soon_class ) . '">'
									. esc_html( $due_label ) . '</span>';
							}
						}
						?>
						<tr>
							<td><?php echo esc_html( $row['name'] ); ?></td>
							<td class="dpma-overview-num"><?php echo esc_html( number_format_i18n( (int) $row['doc_count'] ) ); ?></td>
							<td class="dpma-overview-num"><?php echo esc_html( number_format_i18n( $row['acked'] ) ); ?></td>
							<td class="dpma-overview-num"><?php echo esc_html( number_format_i18n( $row['required'] - $row['acked'] ) ); ?></td>
							<td class="dpma-overview-num">
								<?php if ( $dpma_campaign_no_data ) : ?>
									<span class="dpma-rate-band dpma-rate-band--none" aria-hidden="true">&mdash;</span>
									<span class="screen-reader-text">
										<?php
										echo esc_html(
											0 === (int) $row['doc_count']
												? __( 'No documents assigned', 'dantian-policy-management' )
												: __( 'No one is required to acknowledge these documents', 'dantian-policy-management' )
										);
										?>
									</span>
									<?php $dpma_campaign_edit = get_edit_term_link( (int) $row['id'], \Dpma\Ack_Campaigns::TAXONOMY ); ?>
									<?php if ( $dpma_campaign_edit ) : ?>
										<a href="<?php echo esc_url( $dpma_campaign_edit ); ?>" class="dpma-overview-campaign-edit">
											<?php echo esc_html( 0 === (int) $row['doc_count'] ? __( 'Assign documents', 'dantian-policy-management' ) : __( 'Edit campaign', 'dantian-policy-management' ) ); ?>
										</a>
									<?php endif; ?>
								<?php else : ?>
									<?php echo wp_kses( \Dpma\Compliance_Rate::badge_html( (int) $row['acked'], (int) $row['required'] ), \Dpma\Compliance_Rate::ALLOWED_HTML ); ?>
								<?php endif; ?>
							</td>
							<td>
								<?php
								// F4-04 — allow `class`, which the markup actually uses. The old
								// allowlist permitted `style` (never emitted here) and nothing else,
								// so wp_kses() stripped every class on the way out and BOTH status
								// cues were silently dropped. The overdue case survived because the
								// literal text "(overdue)" sits inside the span; the due-soon case
								// has no text fallback at all, so the <=14-day warning was invisible
								// in production — on the compliance dashboard of a compliance product.
								//
								// `style` is deliberately NOT carried over: nothing emits it, and an
								// allowlist should describe what the markup does, not what it might.
								echo wp_kses( $due_output, array( 'span' => array( 'class' => array() ) ) );
								?>
							</td>
							<td>
								<a href="<?php echo esc_url( admin_url( 'admin.php?page=dpma-acknowledgements&tab=reports&report_type=campaign&campaign_id=' . (int) $row['id'] ) ); ?>">
									<?php esc_html_e( 'View report →', 'dantian-policy-management' ); ?>
								</a>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			</details>
		<?php endif; ?>

	<?php endif; ?>

	<?php if ( \Dpma\Admin\Compliance_Overview::TAB_BY_ROLE === $active_tab ) : ?>
		<?php if ( empty( $risk_breakdown ) && empty( $role_breakdown ) ) : ?>
		<p class="description"><?php esc_html_e( 'No figures by role or risk tier yet. They appear once a document requires acknowledgement from an audience.', 'dantian-policy-management' ); ?></p>
		<?php endif; ?>

		<?php if ( ! empty( $risk_breakdown ) ) : ?>
			<h2 class="dpma-overview-section-heading"><?php esc_html_e( 'Compliance by risk tier', 'dantian-policy-management' ); ?></h2>
			<?php
			// WS6-B2 — plain-count exposure line: counts don't distort the way a
			// blended weighted score would. Highest tiers first.
			$dpma_exposure_parts = array();
			foreach ( array( 'critical', 'high' ) as $dpma_exposure_tier ) {
				if ( ! empty( $risk_breakdown[ $dpma_exposure_tier ]['outstanding_docs'] ) ) {
					$dpma_exposure_parts[] = sprintf(
						/* translators: 1: number of documents, 2: risk tier label. */
						_n( '%1$s %2$s document has outstanding acknowledgements', '%1$s %2$s documents have outstanding acknowledgements', $risk_breakdown[ $dpma_exposure_tier ]['outstanding_docs'], 'dantian-policy-management' ),
						number_format_i18n( $risk_breakdown[ $dpma_exposure_tier ]['outstanding_docs'] ),
						$risk_breakdown[ $dpma_exposure_tier ]['label']
					);
				}
			}
			?>
			<?php if ( ! empty( $dpma_exposure_parts ) ) : ?>
				<p class="dpma-overview-risk-exposure" role="status">
					<span class="dashicons dashicons-warning" aria-hidden="true"></span>
					<?php
					echo esc_html(
						sprintf(
							/* translators: %s: list of risk-tier exposure clauses, already joined with the locale's list separators. */
							__( '%s.', 'dantian-policy-management' ),
							wp_sprintf_l( '%l', $dpma_exposure_parts )
						)
					);
					?>
				</p>
			<?php endif; ?>
			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Compliance by risk tier', 'dantian-policy-management' ); ?>">
			<table class="widefat striped dpma-overview-risk-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Risk tier', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Documents', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Acknowledged / Required', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Compliance', 'dantian-policy-management' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $risk_breakdown as $dpma_risk_tier => $dpma_risk_row ) : ?>
						<tr class="<?php echo esc_attr( 'critical' === $dpma_risk_tier && ! empty( $dpma_risk_row['outstanding_docs'] ) ? 'dpma-overview-risk-row--critical' : '' ); ?>">
							<td><strong><?php echo esc_html( $dpma_risk_row['label'] ); ?></strong></td>
							<td><?php echo esc_html( number_format_i18n( $dpma_risk_row['docs'] ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $dpma_risk_row['acked'] ) . ' / ' . number_format_i18n( $dpma_risk_row['required'] ) ); ?></td>
							<td><?php echo esc_html( \Dpma\Compliance_Rate::format( \Dpma\Compliance_Rate::percent( (int) $dpma_risk_row['acked'], (int) $dpma_risk_row['required'] ) ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $role_breakdown ) ) : ?>
			<h2 id="dpma-overview-role" class="dpma-overview-section-heading"><?php esc_html_e( 'Compliance by role', 'dantian-policy-management' ); ?></h2>
			<p class="description">
				<?php esc_html_e( 'Compliance rate per WordPress role — acknowledged ÷ required, based on each role\'s current membership and the documents targeting that role.', 'dantian-policy-management' ); ?>
			</p>
			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Compliance by role', 'dantian-policy-management' ); ?>">
			<table class="widefat striped dpma-overview-role-table">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Role', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-overview-num"><?php esc_html_e( 'Acknowledged', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-overview-num"><?php esc_html_e( 'Required', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-overview-num"><?php esc_html_e( 'Rate', 'dantian-policy-management' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $role_breakdown as $row ) : ?>
						<tr>
							<td><?php echo esc_html( $row['role_label'] ); ?></td>
							<td class="dpma-overview-num"><?php echo esc_html( number_format_i18n( $row['ack_count'] ) ); ?></td>
							<td class="dpma-overview-num"><?php echo esc_html( number_format_i18n( $row['required'] ?? $row['ack_count'] ) ); ?></td>
							<td class="dpma-overview-num">
								<?php echo wp_kses( \Dpma\Compliance_Rate::badge_html( (int) $row['ack_count'], (int) ( $row['required'] ?? 0 ) ), \Dpma\Compliance_Rate::ALLOWED_HTML ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		<?php endif; ?>

	<?php endif; ?>

	<?php if ( \Dpma\Admin\Compliance_Overview::TAB_EXPIRING === $active_tab ) : ?>
		<?php
		// UX review 2026-05-19 Pass 4 — 2E-004: inline "Send reminder" action
		// on the Expiring soon + Already expired tables so the natural KPI
		// follow-up ("nudge the people who are out of compliance") doesn't
		// require context-switching to the Acknowledgements modal. Nonce
		// supports the existing `dpma_send_bulk_reminders` AJAX endpoint
		// which accepts a single user_id in its user_ids[] array.
		$can_send_reminders = current_user_can( 'dpma_manage_acknowledgements' );
		$reminder_nonce     = $can_send_reminders ? wp_create_nonce( 'dpma_ack_admin' ) : '';
		if ( $can_send_reminders ) :
			// XD-php-001 / F-S4-10: overview.js (a Script Module) reads its nonce,
			// the admin-ajax URL and its strings from this island. It prints from the
			// footer, so it is in the DOM before the deferred module runs.
			\Dpma\Json_Island::defer(
				'dpma-overview-config',
				array(
					'nonce'   => $reminder_nonce,
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'i18n'    => array(
						'sending'        => __( 'Sending…', 'dantian-policy-management' ),
						'reminderSent'   => __( 'Reminder sent ✓', 'dantian-policy-management' ),
						'reminderFailed' => __( 'Could not send reminder.', 'dantian-policy-management' ),
						'networkError'   => __( 'Network error — please retry.', 'dantian-policy-management' ),
						'sessionExpired' => __( 'Your session has expired. Reload the page and try again.', 'dantian-policy-management' ),
					),
				)
			);
			?>
		<?php endif; ?>

		<?php if ( ! empty( $expiring_soon ) ) : ?>
			<h2 id="dpma-overview-expiring-table" class="dpma-overview-section-heading"><?php esc_html_e( 'Acknowledgements expiring soon', 'dantian-policy-management' ); ?></h2>
			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Acknowledgements expiring soon', 'dantian-policy-management' ); ?>">
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'User', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Version', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Acknowledged', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Expires', 'dantian-policy-management' ); ?></th>
						<?php if ( $can_send_reminders ) : ?>
							<th scope="col" class="dpma-col-actions"><?php esc_html_e( 'Action', 'dantian-policy-management' ); ?></th>
						<?php endif; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $expiring_soon as $row ) : ?>
						<?php
						$user     = get_userdata( (int) $row->user_id );
						$doc      = get_post( (int) $row->document_id );
						$user_lbl = $user ? $user->display_name : sprintf( '#%d', (int) $row->user_id );
						$doc_lbl  = $doc ? $title_filter->title_for_viewer( (int) $doc->ID ) : sprintf( '#%d', (int) $row->document_id );
						// This page is gated on dpma_view_analytics, not edit_post: for a viewer who
						// cannot edit the document get_edit_post_link() returns null, so the title
						// is shown unlinked rather than as an anchor with an empty href. A withheld
						// title (D-2) is not linked either.
						$edit_url = $doc && $title_filter->user_can_see_title( (int) $doc->ID ) ? get_edit_post_link( $doc->ID ) : null;
						?>
						<tr>
							<td><?php echo esc_html( $user_lbl ); ?></td>
							<td>
								<?php if ( $edit_url ) : ?>
									<a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $doc_lbl ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $doc_lbl ); ?>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( (string) $row->version ); ?></td>
							<td><?php echo esc_html( \Dpma\Acknowledgements::format_acknowledged_at( $row ) ); ?></td>
							<td><?php echo esc_html( \Dpma\Acknowledgements::format_expires_at( $row ) ); ?></td>
							<?php if ( $can_send_reminders ) : ?>
								<td class="dpma-col-actions">
									<?php
									// F-S4-06 — a real form, so the reminder sends without JavaScript
									// (Acknowledgements_Admin::handle_send_reminder_post(), the same
									// send_reminders() the AJAX path runs). overview.js keeps the click
									// and sends it in place instead.
									?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-overview-reminder-form">
										<input type="hidden" name="action" value="dpma_send_reminder">
										<input type="hidden" name="nonce" value="<?php echo esc_attr( $reminder_nonce ); ?>">
										<input type="hidden" name="document_id" value="<?php echo esc_attr( (string) (int) $row->document_id ); ?>">
										<input type="hidden" name="user_ids[]" value="<?php echo esc_attr( (string) (int) $row->user_id ); ?>">
										<button type="submit" class="button button-small dpma-overview-send-reminder"
											data-user-id="<?php echo esc_attr( (string) (int) $row->user_id ); ?>"
											data-document-id="<?php echo esc_attr( (string) (int) $row->document_id ); ?>">
											<?php
											// F-S4-07 — every row's button says "Send reminder"; the hidden
											// tail names whom and what for, so each has a distinct accessible
											// name that still begins with the visible label (WCAG 2.5.3).
											// overview.js rewrites only the visible label.
											?>
											<span class="dpma-reminder-label"><?php esc_html_e( 'Send reminder', 'dantian-policy-management' ); ?></span><span class="screen-reader-text">
											<?php
											printf(
												/* translators: 1: user display name, 2: document title */
												esc_html__( 'to %1$s for %2$s', 'dantian-policy-management' ),
												esc_html( $user_lbl ),
												esc_html( $doc_lbl )
											);
											?>
											</span>
										</button>
									</form>
								</td>
							<?php endif; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $overdue ) ) : ?>
			<h2 id="dpma-overview-expired-table" class="dpma-overview-section-heading"><?php esc_html_e( 'Already expired', 'dantian-policy-management' ); ?></h2>
			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Already expired', 'dantian-policy-management' ); ?>">
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'User', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Version', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Expired', 'dantian-policy-management' ); ?></th>
						<?php if ( $can_send_reminders ) : ?>
							<th scope="col" class="dpma-col-actions"><?php esc_html_e( 'Action', 'dantian-policy-management' ); ?></th>
						<?php endif; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $overdue as $row ) : ?>
						<?php
						$user     = get_userdata( (int) $row->user_id );
						$doc      = get_post( (int) $row->document_id );
						$user_lbl = $user ? $user->display_name : sprintf( '#%d', (int) $row->user_id );
						$doc_lbl  = $doc ? $title_filter->title_for_viewer( (int) $doc->ID ) : sprintf( '#%d', (int) $row->document_id );
						// This page is gated on dpma_view_analytics, not edit_post: for a viewer who
						// cannot edit the document get_edit_post_link() returns null, so the title
						// is shown unlinked rather than as an anchor with an empty href. A withheld
						// title (D-2) is not linked either.
						$edit_url = $doc && $title_filter->user_can_see_title( (int) $doc->ID ) ? get_edit_post_link( $doc->ID ) : null;
						?>
						<tr>
							<td><?php echo esc_html( $user_lbl ); ?></td>
							<td>
								<?php if ( $edit_url ) : ?>
									<a href="<?php echo esc_url( $edit_url ); ?>"><?php echo esc_html( $doc_lbl ); ?></a>
								<?php else : ?>
									<?php echo esc_html( $doc_lbl ); ?>
								<?php endif; ?>
							</td>
							<td><?php echo esc_html( (string) $row->version ); ?></td>
							<td><?php echo esc_html( \Dpma\Acknowledgements::format_expires_at( $row ) ); ?></td>
							<?php if ( $can_send_reminders ) : ?>
								<td class="dpma-col-actions">
									<?php
									// F-S4-06 — a real form, so the reminder sends without JavaScript
									// (Acknowledgements_Admin::handle_send_reminder_post(), the same
									// send_reminders() the AJAX path runs). overview.js keeps the click
									// and sends it in place instead.
									?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-overview-reminder-form">
										<input type="hidden" name="action" value="dpma_send_reminder">
										<input type="hidden" name="nonce" value="<?php echo esc_attr( $reminder_nonce ); ?>">
										<input type="hidden" name="document_id" value="<?php echo esc_attr( (string) (int) $row->document_id ); ?>">
										<input type="hidden" name="user_ids[]" value="<?php echo esc_attr( (string) (int) $row->user_id ); ?>">
										<button type="submit" class="button button-small dpma-overview-send-reminder"
											data-user-id="<?php echo esc_attr( (string) (int) $row->user_id ); ?>"
											data-document-id="<?php echo esc_attr( (string) (int) $row->document_id ); ?>">
											<?php
											// F-S4-07 — every row's button says "Send reminder"; the hidden
											// tail names whom and what for, so each has a distinct accessible
											// name that still begins with the visible label (WCAG 2.5.3).
											// overview.js rewrites only the visible label.
											?>
											<span class="dpma-reminder-label"><?php esc_html_e( 'Send reminder', 'dantian-policy-management' ); ?></span><span class="screen-reader-text">
											<?php
											printf(
												/* translators: 1: user display name, 2: document title */
												esc_html__( 'to %1$s for %2$s', 'dantian-policy-management' ),
												esc_html( $user_lbl ),
												esc_html( $doc_lbl )
											);
											?>
											</span>
										</button>
									</form>
								</td>
							<?php endif; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		<?php endif; ?>

		<?php if ( empty( $expiring_soon ) && empty( $overdue ) ) : ?>
		<p class="description"><?php esc_html_e( 'No acknowledgements expiring in the next 30 days.', 'dantian-policy-management' ); ?></p>
		<p class="description"><?php esc_html_e( 'No acknowledgements past their expiry date.', 'dantian-policy-management' ); ?></p>
		<?php endif; ?>

	<?php endif; ?>

	<?php if ( ! \Dpma\Admin\Compliance_Overview::is_own_tab( $active_tab ) ) : ?>
		<?php
		/**
		 * Fires to print the content of a Compliance Overview tab another plugin
		 * added through `dpma_compliance_overview_tabs`, while that tab is open.
		 *
		 * @param string $active_tab The open tab's id.
		 */
		do_action( 'dpma_compliance_overview_render_tab', $active_tab );
		?>
	<?php else : ?>
		<?php
		// UX review 2026-05-19 Pass 4 — 2E-D2: timestamp moved from above the
		// headline (where it competed for visual weight) to a small footer at
		// the bottom of the page.
		?>
		<p class="dpma-overview-footer-meta">
			<?php
			printf(
				/* translators: %s: human-readable date/time the KPIs were last computed */
				esc_html__( 'Last refreshed %s. Cached for 5 minutes; refreshes in the background after an acknowledgement is recorded.', 'dantian-policy-management' ),
				'<strong>' . esc_html( $generated_at_human ) . '</strong>'
			);
			?>
		</p>
	<?php endif; ?>
</div>

<?php
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- End of the include-scope variable block opened at the top of this view.
