<?php
/**
 * Acknowledgements Admin Page
 *
 * @package Dpma
 */

namespace Dpma\Admin;

use Dpma\Acknowledgements;
use Dpma\Ack_Campaigns;
use Dpma\Audience;
use Dpma\Bulk_Reminder_Queue;
use Dpma\Compliance_Rate;
use Dpma\Content_Keys;
use Dpma\Document_Status;
use Dpma\Json_Island;
use Dpma\Json_Text;
use Dpma\Plugin;
use Dpma\Plural_Forms;
use Dpma\Redirect_Notice;
use Dpma\Refusal;
use Dpma\Request;
use Dpma\Visibility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-atomic.php';
require_once dirname( __DIR__ ) . '/class-refusal.php';

// No file-wide suppressions are used in this class. AJAX and admin-post handlers verify
// their nonce and capability before reading input. List-table display parameters are read
// through Request. The two log reads carry the per-line DirectQuery/NoCaching pair, with
// every identifier bound through %i.

// WP_List_Table is not loaded on all admin entry points (e.g. plugins.php).
if ( ! class_exists( '\\WP_List_Table', false ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Class Acknowledgements_Admin
 *
 * Manages the acknowledgements admin page with table display and pending user modal.
 */
class Acknowledgements_Admin {

	/**
	 * Redirect_Notice screen id for the result of a no-JS campaign blast, shown on the campaign report.
	 */
	private const BLAST_NOTICE_SCREEN = 'dpma-ack-campaign-blast';

	/**
	 * Redirect_Notice screen id for the result of a no-JS Overview reminder (F-S4-06).
	 */
	private const OVERVIEW_REMINDER_NOTICE_SCREEN = 'dpma-overview-reminder';

	/**
	 * Outcome codes send_reminders() reports; the Overview prints only these.
	 */
	private const REMINDER_OUTCOME_CODES = array( 'invalid', 'not_found', 'none_owed', 'cap_reached', 'queued', 'queue_failed', 'sent', 'failed' );

	/**
	 * The counts a reminder outcome carries — the only values kept in its redirect notice.
	 */
	private const REMINDER_COUNT_KEYS = array( 'sent_count', 'failed_count', 'skipped_count', 'queued_count' );

	/**
	 * PF-F05-1 — pending users listed per page in the "pending users" modal.
	 *
	 * The modal is a human-facing list, so it is paged with the position and total
	 * shown (DECISIONS 2026-06-13: truncation must be visible). "Select all" is not
	 * limited by it: that selects every pending user server-side.
	 */
	private const PENDING_MODAL_PER_PAGE = 50;

	/**
	 * S19-06 — pending documents named per user on the campaign report.
	 *
	 * The Pending Documents column lists this many titles; the user's `pending` figure
	 * stays the true count. The stored report set keeps no more IDs than the column
	 * prints.
	 */
	private const CAMPAIGN_PENDING_TITLES = 6;

	/**
	 * F-S16-02 — rows printed per page by the policy, campaign and outstanding-users
	 * reports.
	 *
	 * Each report is a human-facing screen over an audience that can reach tens of
	 * thousands of users, so it prints one page with "Showing X–Y of N" and real
	 * paging links (they work without JavaScript). The figures above the table are
	 * computed over the whole audience; the full lists stay in the CSV and
	 * attestation exports.
	 */
	private const REPORT_ROWS_PER_PAGE = 50;

	/**
	 * F01-10 — rows shown on the Logs tab.
	 *
	 * The tab is a screen, not an export, so it is bounded (DECISIONS 2026-06-13,
	 * rule 2). The query asks for one row more than this so it can tell "exactly
	 * this many" from "more than this many" and say so.
	 */
	private const LOGS_ROW_LIMIT = 500;

	/**
	 * Singleton instance
	 *
	 * @var Acknowledgements_Admin|null
	 */
	private static ?Acknowledgements_Admin $instance = null;

	/**
	 * The ack-required documents, title-ordered, memoised for the request:
	 * document ID => stored title.
	 *
	 * @var array<int,string>|null
	 */
	private ?array $ack_required_docs = null;

	/**
	 * Get singleton instance
	 *
	 * @return Acknowledgements_Admin
	 */
	public static function instance(): Acknowledgements_Admin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_action( 'wp_ajax_dpma_get_pending_users', array( $this, 'ajax_get_pending_users' ) );
		add_action( 'wp_ajax_dpma_send_reminder', array( $this, 'ajax_send_reminder' ) );
		add_action( 'wp_ajax_dpma_send_bulk_reminders', array( $this, 'ajax_send_bulk_reminders' ) );
		// F-S4-06 — the Compliance Overview's per-row reminder when JavaScript is off.
		add_action( 'admin_post_dpma_send_reminder', array( $this, 'handle_send_reminder_post' ) );
		add_action( 'wp_ajax_dpma_schedule_bulk_reminders', array( $this, 'ajax_schedule_bulk_reminders' ) );
		add_action( 'wp_ajax_dpma_delegate_acknowledgement', array( $this, 'ajax_delegate_acknowledgement' ) );
		// Per-user acknowledgement-status CSV export (§4.3).
		add_action( 'admin_post_dpma_user_ack_status_csv', array( $this, 'handle_user_csv_export' ) );

		// The scheduled-send and drain cron events are NOT hooked here: this class
		// exists only when is_admin() is true and WP-Cron runs outside wp-admin
		// (OOS-PHP-01). Cron::__construct() hooks them to Bulk_Reminder_Queue.
		// Campaign reminder blast.
		add_action( 'wp_ajax_dpma_campaign_blast', array( $this, 'ajax_campaign_blast' ) );
		// F-S1-17 — the same blast from the report's form when JavaScript is off.
		add_action( 'admin_post_dpma_campaign_blast', array( $this, 'handle_campaign_blast_post' ) );
	}

	/**
	 * Enqueue admin assets
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( string $hook ): void {
		if ( ! Plugin::is_admin_page( $hook, 'dpma-acknowledgements' ) ) {
			return;
		}

		// admin-acks.css is enqueued once, as 'dpma-admin-acks' (after
		// 'dpma-admin-core'), by Plugin::enqueue_admin_assets(). It used to be
		// enqueued here a second time under 'dpma-ack-admin'; WordPress de-duplicates
		// by handle, not URL, so the screen shipped the sheet twice (PF-F01-1).

		// Enqueue by id only — the graph is declared in
		// Plugin::register_script_modules() (audit 2026-08-12, JS-B-16).
		Plugin::enqueue_module( 'dpma-ack-admin' );

		// Enqueue report toggle module
		Plugin::enqueue_module( 'dpma-report-toggle' );

		// Output ack admin config as inline JSON for the module
		add_action(
			'admin_print_footer_scripts',
			function () {
				static $printed = false;
				if ( $printed ) {
					return;
				}
				$printed = true;
				Json_Island::print(
					'dpma-ack-admin-config',
					array(
						'ajaxUrl' => admin_url( 'admin-ajax.php' ),
						'nonce'   => wp_create_nonce( 'dpma_ack_admin' ),
						'i18n'    => array(
							// JS-B-10: the modal's async content swap was silent. Both count-bearing
							// sentences ship every plural form the locale has (ack-admin.js selects
							// one for the count) instead of a fake "user(s)" plural.
							'pendingUsersLoaded'    => Plural_Forms::table(
								'ack_pending_users_loaded',
								static function ( int $count ): string {
									/* translators: {count} is replaced client-side with the number of pending users; keep the token as written. */
									return _n( '{count} pending user loaded.', '{count} pending users loaded.', $count, 'dantian-policy-management' );
								}
							),
							'loading'               => __( 'Loading...', 'dantian-policy-management' ),
							'error'                 => __( 'An error occurred. Please try again.', 'dantian-policy-management' ),
							'sendReminder'          => __( 'Send Reminder to Selected', 'dantian-policy-management' ),
							'sendToSelected'        => Plural_Forms::table(
								'ack_send_to_selected',
								static function ( int $count ): string {
									/* translators: {count} is replaced client-side with the number of selected users; keep the token as written. */
									return _n( 'Send Reminder to {count} Selected', 'Send Reminder to {count} Selected', $count, 'dantian-policy-management' );
								}
							),
							'cancel'                => __( 'Cancel', 'dantian-policy-management' ),
							'confirm'               => __( 'Confirm', 'dantian-policy-management' ),
							'sent'                  => __( 'Reminder sent successfully.', 'dantian-policy-management' ),
							'confirmBulkReminder'   => Plural_Forms::table(
								'ack_confirm_bulk_reminder',
								static function ( int $count ): string {
									/* translators: {count} is replaced client-side with the number of selected users; keep the token as written. */
									return _n( 'Send an acknowledgement reminder to {count} selected user?', 'Send acknowledgement reminders to {count} selected users?', $count, 'dantian-policy-management' );
								}
							),
							'confirmSingleReminder' => __( 'Send acknowledgement reminder to this user?', 'dantian-policy-management' ),
							'schedule'              => __( 'Schedule…', 'dantian-policy-management' ),
							'scheduleToSelected'    => Plural_Forms::table(
								'ack_schedule_to_selected',
								static function ( int $count ): string {
									/* translators: {count} is replaced client-side with the number of selected users; keep the token as written. */
									return _n( 'Schedule for {count} Selected', 'Schedule for {count} Selected', $count, 'dantian-policy-management' );
								}
							),
							'scheduled'             => __( 'Reminders scheduled.', 'dantian-policy-management' ),
							// Shown when the bulk-send response carries no message of its own.
							'queued'                => __( 'Reminders queued.', 'dantian-policy-management' ),
							'scheduleFuture'        => __( 'Please select a future date and time.', 'dantian-policy-management' ),
							/* translators: {name} is replaced in the browser with the user's display name; keep "{name}" exactly as written. */
							'delegateConfirm'       => __( 'Acknowledge this document on behalf of {name}? This action is recorded in the audit trail.', 'dantian-policy-management' ),
							'delegateReason'        => __( 'Reason for delegation (required):', 'dantian-policy-management' ),
							'delegateReasonRequired' => __( 'A reason is required to acknowledge on behalf of another user.', 'dantian-policy-management' ),
							'delegated'             => __( 'Acknowledgement recorded.', 'dantian-policy-management' ),
							// The pending-users table is built client-side from the AJAX rows (WPORG-FM-14).
							'noPending'             => __( 'No pending acknowledgements.', 'dantian-policy-management' ),
							'pendingUsersRegion'    => __( 'Pending users', 'dantian-policy-management' ),
							'selectAllTitle'        => __( 'Select all', 'dantian-policy-management' ),
							'selectAllUsers'        => __( 'Select all users', 'dantian-policy-management' ),
							'colUser'               => __( 'User', 'dantian-policy-management' ),
							'colEmail'              => __( 'Email', 'dantian-policy-management' ),
							'colRole'               => __( 'Role', 'dantian-policy-management' ),
							'colActions'            => __( 'Actions', 'dantian-policy-management' ),
							/* translators: %s: user display name */
							'selectUser'            => __( 'Select %s', 'dantian-policy-management' ),
							/* translators: %s: user display name */
							'sendReminderTo'        => __( 'Send reminder to %s', 'dantian-policy-management' ),
							/* translators: %s: user display name */
							'acknowledgeOnBehalfOf' => __( 'Acknowledge on behalf of %s', 'dantian-policy-management' ),
							'rowSendReminder'       => __( 'Send Reminder', 'dantian-policy-management' ),
							'rowAcknowledgeOnBehalf' => __( 'Acknowledge on Behalf', 'dantian-policy-management' ),
							'previous'              => __( 'Previous', 'dantian-policy-management' ),
							'next'                  => __( 'Next', 'dantian-policy-management' ),
						),
					)
				);

				Json_Island::print(
					'dpma-report-toggle-config',
					array(
						'i18n' => array(
							'userReportSelected'   => __( 'User report selected.', 'dantian-policy-management' ),
							'policyReportSelected' => __( 'Document report selected.', 'dantian-policy-management' ),
							'campaignReportSelected' => __( 'Campaign report selected.', 'dantian-policy-management' ),
						),
					)
				);
			},
			5
		);
	}

	/**
	 * Render acknowledgements page
	 */
	public function render_page(): void {
		// G12 — read-only auditor access: accept either the manage cap
		// (full ack admin) or the view-only cap (auditor role). Write
		// operations on this screen (proxy delegate, bulk reminders)
		// re-check the manage cap individually.
		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) && ! current_user_can( 'dpma_view_acknowledgements' ) ) {
			Refusal::deny( __( 'You do not have sufficient permissions to access this page.', 'dantian-policy-management' ) );
		}

		// UX review 2026-05-19 Tier-3 Bundle D — 2E-009: auditor read-only mode.
		// Users who have dpma_view_acknowledgements but NOT dpma_manage_acknowledgements
		// see the data but not the action controls. CSS class gates the write UI.
		$is_readonly = ! current_user_can( 'dpma_manage_acknowledgements' )
			&& current_user_can( 'dpma_view_acknowledgements' );

		$requested_tab = Request::get_key( 'tab', array(), 'overview' );
		$tabs          = array(
			'overview'    => __( 'Overview', 'dantian-policy-management' ),
			'logs'        => __( 'Acknowledgement Logs', 'dantian-policy-management' ),
			'reports'     => __( 'Reports', 'dantian-policy-management' ),
		);
		$active_tab    = isset( $tabs[ $requested_tab ] ) ? $requested_tab : 'overview';

		// PF-F12-1 — only the ACTIVE tab does its data work. Each tab used to be built
		// on every page view (the list table's per-document sweep, the logs query, the
		// reports dropdowns, the attestation form) and then hidden by CSS. The tab strip
		// below navigates to ?tab=… instead, so an inactive tab costs nothing.
		$list_table = null;
		if ( 'overview' === $active_tab ) {
			$list_table = new Acknowledgements_List_Table();
			$list_table->prepare_items();
		}
		?>
		<div class="wrap dpma-settings-wrap dpma-admin-root<?php echo esc_attr( $is_readonly ? ' dpma-ack-readonly' : '' ); ?>">
			<h1><?php esc_html_e( 'Acknowledgements', 'dantian-policy-management' ); ?></h1>

			<?php if ( $is_readonly ) : ?>
				<div class="notice notice-info inline">
					<p>
						<span class="dashicons dashicons-visibility dpma-u-va-middle" aria-hidden="true"></span>
						<?php esc_html_e( 'View-only mode — you can read acknowledgement data but cannot send reminders or act on behalf of users.', 'dantian-policy-management' ); ?>
					</p>
				</div>
			<?php endif; ?>

			<?php
			if ( 'reports' === $active_tab && 'campaign' === Request::get_key( 'report_type', array(), '' ) ) {
				$this->restore_blast_notice();
			}
			settings_errors();
			?>

			<?php
			$shortcut_cards = array();
			// Links to dpma-settings, which needs its own capability: no link without it.
			if ( current_user_can( 'dpma_manage_settings' ) ) {
				$shortcut_cards[] = array(
					'url'   => admin_url( 'admin.php?page=dpma-settings&tab=compliance' ),
					'label' => __( 'Acknowledgement Settings', 'dantian-policy-management' ),
					'icon'  => 'dashicons-admin-settings',
				);
			}

			/**
			 * Filters the shortcut cards above the Acknowledgements screen.
			 *
			 * Free's own card (Acknowledgement Settings) is the first item when the
			 * viewer may manage settings; an extension may append cards for its own
			 * screens. The list may arrive empty, and the nav is then not printed.
			 *
			 * @since 1.0.0
			 *
			 * @param array<int,array{url:string,label:string,icon:string}> $shortcut_cards Cards.
			 */
			$shortcut_cards = apply_filters( 'dpma_ack_shortcut_cards', $shortcut_cards );
			?>
			<?php if ( array() !== (array) $shortcut_cards ) : ?>
			<nav class="dpma-shortcut-cards" aria-label="<?php esc_attr_e( 'Related screens', 'dantian-policy-management' ); ?>">
				<?php foreach ( (array) $shortcut_cards as $shortcut_card ) : ?>
					<?php
					if ( ! is_array( $shortcut_card ) || empty( $shortcut_card['url'] ) || empty( $shortcut_card['label'] ) ) {
						continue;
					}
					?>
				<a class="dpma-shortcut-card" href="<?php echo esc_url( (string) $shortcut_card['url'] ); ?>">
					<span class="dashicons <?php echo esc_attr( sanitize_html_class( (string) ( $shortcut_card['icon'] ?? 'dashicons-admin-links' ) ) ); ?> dpma-shortcut-card__icon" aria-hidden="true"></span>
					<span class="dpma-shortcut-card__label"><?php echo esc_html( (string) $shortcut_card['label'] ); ?></span>
				</a>
				<?php endforeach; ?>
			</nav>
			<?php endif; ?>

			<?php /* No data-storage-key: the server decides the active tab from ?tab= (each tab is a plain link), and ack-admin.js only adds keyboard focus movement, so the shared client-side tab switcher (and its remembered-tab write, which would key a tab this screen does not build) must not bind here, and the pre-paint tab marker is not enqueued for it. */ ?>
			<div id="dpma-ack-tabs" class="dpma-settings-tabs">
				<div class="dpma-tabs-nav" role="tablist">
					<?php
					foreach ( $tabs as $tab_id => $label ) :
						$is_active = ( $tab_id === $active_tab );
						$tab_url   = add_query_arg(
							array(
								'page' => 'dpma-acknowledgements',
								'tab'  => $tab_id,
							),
							admin_url( 'admin.php' )
						);
						?>
						<?php /* A link, not a button: the inactive panels are not rendered, so each tab must navigate with JavaScript off. No tabindex here for the same reason (a tabindex="-1" link is unreachable by keyboard); ack-admin.js applies the roving tabindex once it runs. */ ?>
						<a href="<?php echo esc_url( $tab_url ); ?>"
							id="dpma-tab-btn-<?php echo esc_attr( $tab_id ); ?>"
							class="dpma-tabs-nav__button<?php echo esc_attr( $is_active ? ' is-active' : '' ); ?>"
							role="tab"
							aria-controls="dpma-tab-panel-<?php echo esc_attr( $tab_id ); ?>"
							aria-selected="<?php echo esc_attr( $is_active ? 'true' : 'false' ); ?>"
							data-tab-target="dpma-tab-panel-<?php echo esc_attr( $tab_id ); ?>">
							<?php echo esc_html( $label ); ?>
						</a>
					<?php endforeach; ?>
				</div>

				<div class="dpma-tab-panels">
					<section id="dpma-tab-panel-overview"
						class="dpma-tab-panel<?php echo esc_attr( 'overview' === $active_tab ? ' is-active' : '' ); ?>"
						role="tabpanel"
						aria-labelledby="dpma-tab-btn-overview"
						<?php if ( 'overview' !== $active_tab ) : ?>
							hidden
						<?php endif; ?>
						>
						<?php if ( 'overview' === $active_tab ) : ?>
							<?php $rows_stale_since = Acknowledgements_List_Table::rows_stale_since(); ?>
							<?php if ( null !== $rows_stale_since ) : ?>
								<p class="description">
									<?php
									printf(
										/* translators: %s: how long ago the totals were calculated, e.g. "3 minutes". */
										esc_html__( 'These totals were last calculated %s ago and are refreshing in the background.', 'dantian-policy-management' ),
										esc_html( human_time_diff( $rows_stale_since, time() ) )
									);
									?>
								</p>
							<?php endif; ?>
							<form method="get">
								<input type="hidden" name="page" value="dpma-acknowledgements">
								<input type="hidden" name="tab" value="overview">
								<?php $list_table->search_box( __( 'Search Documents', 'dantian-policy-management' ), 'dpma-doc' ); ?>
								<?php $list_table->display(); ?>
							</form>
						<?php endif; ?>
					</section>

					<section id="dpma-tab-panel-logs"
						class="dpma-tab-panel<?php echo esc_attr( 'logs' === $active_tab ? ' is-active' : '' ); ?>"
						role="tabpanel"
						aria-labelledby="dpma-tab-btn-logs"
						<?php if ( 'logs' !== $active_tab ) : ?>
							hidden
						<?php endif; ?>
						>
						<?php
						if ( 'logs' === $active_tab ) :
							$this->render_logs_tab();
						endif;
						?>
					</section>

					<section id="dpma-tab-panel-reports"
						class="dpma-tab-panel<?php echo esc_attr( 'reports' === $active_tab ? ' is-active' : '' ); ?>"
						role="tabpanel"
						aria-labelledby="dpma-tab-btn-reports"
						<?php if ( 'reports' !== $active_tab ) : ?>
							hidden
						<?php endif; ?>
						>
						<?php
						if ( 'reports' === $active_tab ) :
							$this->render_reports_tab();
						endif;
						?>
					</section>
				</div>
			</div>
		</div>

		<?php
		// F-S1-09 — the schedule field is owned by the server, in the site timezone
		// ajax_schedule_bulk_reminders() reads it back in: tomorrow 09:00, never
		// earlier than now. The browser's clock and zone play no part, so what the
		// admin sees is what is stored; the description names the zone.
		$schedule_now      = new \DateTimeImmutable( 'now', wp_timezone() );
		$schedule_default  = $schedule_now->modify( 'tomorrow 09:00' )->format( 'Y-m-d\TH:i' );
		$schedule_min      = $schedule_now->format( 'Y-m-d\TH:i' );
		$schedule_tz_label = wp_timezone_string();
		if ( preg_match( '/^[+-]\d/', $schedule_tz_label ) ) {
			$schedule_tz_label = 'UTC' . $schedule_tz_label;
		}
		?>
		<!-- Pending Users Modal — UX review 2026-05-19: inline styles moved
			 to admin-acks.css; `hidden` attribute replaces inline display:none.
			 Schedule disclosure now has aria-expanded/aria-controls. -->
		<div id="dpma-pending-modal" class="dpma-modal dpma-admin-root" hidden role="dialog" aria-modal="true" aria-labelledby="dpma-pending-modal-title">
			<div class="dpma-modal-content">
				<?php /* no-js-exempt: control inside the pending-users dialog, which stays hidden and is opened only by the module; without JS "View pending" links to the server-rendered report. */ ?>
				<button type="button" class="dpma-modal-close" aria-label="<?php esc_attr_e( 'Close', 'dantian-policy-management' ); ?>">&times;</button>
				<h2 id="dpma-pending-modal-title"><?php esc_html_e( 'Pending Acknowledgements', 'dantian-policy-management' ); ?></h2>
				<?php
				// XD-php-023 — the bulk-send and schedule controls are not in the page at all for a
				// read-only auditor (ack-admin.js is null-safe about their absence); the server
				// endpoints re-check the manage capability regardless.
				?>
				<?php if ( ! $is_readonly ) : ?>
				<div class="dpma-modal-actions" hidden>
					<div class="dpma-reminder-actions">
						<?php /* no-js-exempt: control inside the pending-users dialog, which stays hidden and is opened only by the module; without JS "View pending" links to the server-rendered report. */ ?>
						<button type="button" id="dpma-bulk-send-reminder" class="button button-primary" disabled>
							<?php esc_html_e( 'Send Reminder to Selected', 'dantian-policy-management' ); ?>
						</button>
						<?php /* no-js-exempt: control inside the pending-users dialog, which stays hidden and is opened only by the module; without JS "View pending" links to the server-rendered report. */ ?>
						<button type="button" id="dpma-schedule-reminder" class="button" disabled
							aria-expanded="false" aria-controls="dpma-schedule-panel"
							title="<?php esc_attr_e( 'Select users to enable scheduling.', 'dantian-policy-management' ); ?>">
							<?php esc_html_e( 'Schedule…', 'dantian-policy-management' ); ?>
						</button>
						<span id="dpma-bulk-status" class="dpma-bulk-status" role="status" aria-live="polite"></span>
					</div>
					<div id="dpma-schedule-panel" class="dpma-schedule-panel" hidden>
						<label class="dpma-schedule-panel__label" for="dpma-schedule-datetime">
							<?php esc_html_e( 'Send reminders at:', 'dantian-policy-management' ); ?>
						</label>
						<?php /* no-js-exempt: control inside the pending-users dialog, which stays hidden and is opened only by the module; without JS "View pending" links to the server-rendered report. */ ?>
						<input type="datetime-local" id="dpma-schedule-datetime" class="regular-text dpma-schedule-panel__datetime"
							value="<?php echo esc_attr( $schedule_default ); ?>"
							min="<?php echo esc_attr( $schedule_min ); ?>"
							aria-describedby="dpma-schedule-tz">
						<?php /* no-js-exempt: control inside the pending-users dialog, which stays hidden and is opened only by the module; without JS "View pending" links to the server-rendered report. */ ?>
						<button type="button" id="dpma-confirm-schedule" class="button button-primary">
							<?php esc_html_e( 'Confirm Schedule', 'dantian-policy-management' ); ?>
						</button>
						<?php /* no-js-exempt: control inside the pending-users dialog, which stays hidden and is opened only by the module; without JS "View pending" links to the server-rendered report. */ ?>
						<button type="button" id="dpma-cancel-schedule" class="button">
							<?php esc_html_e( 'Cancel', 'dantian-policy-management' ); ?>
						</button>
						<p class="description" id="dpma-schedule-tz">
							<?php
							printf(
								/* translators: %s: the site timezone, e.g. "Pacific/Auckland" or "UTC+12:00". */
								esc_html__( 'Site timezone: %s', 'dantian-policy-management' ),
								esc_html( $schedule_tz_label )
							);
							?>
						</p>
					</div>
				</div>
				<?php endif; ?>
				<div id="dpma-pending-users-list">
					<!-- Populated via AJAX -->
				</div>
			</div>
		</div>
		<?php

		// Enqueue the shared tabs CSS + JS. Same handles the Settings page
		// uses so this loads at most once even when both screens are wired
		// up on the same request. Acknowledgements-specific shortcut card
		// + scheduler styles live in admin-acks.css which is enqueued
		// separately by the admin asset loader.
		// F3-06 — the body-time enqueue that used to sit here is gone. It called
		// wp_enqueue_style() during page render, which is too late for
		// print_late_styles() in admin (that requires group=1, which a regular
		// enqueue does not set), so the CSS was silently dropped and the tab JS
		// had no CSS partner to hide inactive panels. The plugin's own comment at
		// class-plugin.php records this exact measured finding. This screen is now
		// in the admin_enqueue_scripts condition there, where it belongs.
		// F4-12 — moved to Settings::enqueue_settings_shell_assets() on
		// admin_enqueue_scripts; dpma-acknowledgements is in TABS_SHELL_SCREENS.
	}

	/**
	 * Every published acknowledgement-required document, title-ordered.
	 *
	 * PF-F12-5 — the Logs and Reports dropdowns and the per-user report each re-ran
	 * a `dpma_ack_required` meta scan with a 500-row ceiling and full post + term
	 * priming, while the cached ID universe (a transient, flushed on any document
	 * save) already holds exactly this set with no ceiling. So this reads the
	 * universe, then ONE `post__in` query for the rows: documents past the 500th
	 * alphabetically are no longer silently missing, and a second panel in the same
	 * request costs nothing.
	 *
	 * Like the queries it replaces this is a system listing (no `dpma_apply_visibility`
	 * pre-filter): every obligation is listed and counted, whoever is looking. It is
	 * not a grant to see every title (D0067, F-S2-04): a surface names these
	 * documents through {@see document_titles()}, which masks a title the viewer may
	 * not see. Titles only — no post row, term or post meta is loaded here (S19-02):
	 * the query returns ids and the stored titles are read in one projection, so a
	 * surface that reads more loads it for the rows it uses, as the user report and
	 * the user export do.
	 *
	 * @return array<int,string> Document ID => stored title, in display order.
	 */
	private function ack_required_documents(): array {
		if ( null !== $this->ack_required_docs ) {
			return $this->ack_required_docs;
		}

		$ids = array_map( 'intval', Acknowledgements::instance()->get_ack_required_document_ids() );

		// An empty post__in is ignored by WP_Query and would list every document.
		if ( empty( $ids ) ) {
			$this->ack_required_docs = array();
			return $this->ack_required_docs;
		}

		$listed = get_posts(
			array(
				'post_type'              => Content_Keys::document(),
				'dpma_apply_visibility'  => false, // System listing: an administrator sees every obligation.
				'post_status'            => 'publish',
				'post__in'               => $ids,
				'posts_per_page'         => count( $ids ), // The whole cached universe; it is bounded by ack-required curation, not by a ceiling here.
				'fields'                 => 'ids',
				'orderby'                => array(
					'title' => 'ASC',
					'ID'    => 'ASC',
				),
				'update_post_term_cache' => false,
				'update_post_meta_cache' => false, // Titles only; a surface that reads meta loads it for the rows it uses.
				'no_found_rows'          => true,
			)
		);

		// The query decides the order; the projection answers in its own.
		$listed = array_map( 'intval', $listed );
		$stored = Visibility::stored_titles_for( $listed );

		$this->ack_required_docs = array();
		foreach ( $listed as $doc_id ) {
			if ( isset( $stored[ $doc_id ] ) ) {
				$this->ack_required_docs[ $doc_id ] = $stored[ $doc_id ];
			}
		}

		return $this->ack_required_docs;
	}

	/**
	 * D0067 / F-S2-04 — the title each listed document may be shown under to the
	 * current viewer, for the documents {@see ack_required_documents()} listed.
	 *
	 * @param array<int,string> $docs Document ID => stored title, in display order.
	 * @return array<int, array{title:string, masked:bool}> See viewer_titles().
	 */
	private static function document_titles( array $docs ): array {
		return self::viewer_titles( array_keys( $docs ), $docs );
	}

	/**
	 * D0067 / F-S2-04 — the title each document may be shown under to the current
	 * viewer, in the order a list prints them.
	 *
	 * Holding an acknowledgement capability is not a grant to see every title: a
	 * document the viewer may not view ({@see Visibility::user_can_see_title()}) is
	 * named with the neutral label, record-keepers included, and is kept, never
	 * dropped (an obligation is still counted). Its row also loses its permalink,
	 * whose slug is derived from the title (D0056), so `masked` is returned with it.
	 * Masked entries come last ({@see Visibility::titles_masked_last()}).
	 *
	 * @param int[]                  $post_ids     Document IDs, in display order.
	 * @param array<int,string>|null $known_titles Stored titles by ID the caller already holds ({@see Visibility::titles_for_viewer()}).
	 * @return array<int, array{title:string, masked:bool}> Document ID => plain-text title or mask, and whether it is the mask.
	 */
	private static function viewer_titles( array $post_ids, ?array $known_titles = null ): array {
		return Visibility::instance()->titles_masked_last( $post_ids, $known_titles );
	}

	/**
	 * Render logs tab
	 */
	private function render_logs_tab(): void {
		$selected_doc = Request::get_id( 'doc_filter' );
		// F-S2-01 — a subject's email and IP go only to a viewer the shared identity
		// predicate admits; for anyone else the IP column is left out and the email
		// is not printed (nor fetched: see get_acknowledgement_logs()).
		$show_identity = Acknowledgements::current_user_sees_subject_identity();
		// The logs table's columns: seven, or six without the IP Address column.
		$column_count = $show_identity ? 7 : 6;

		// Get all documents with acknowledgement requirement
		$documents = $this->ack_required_documents();

		// Get logs
		[ $logs, $logs_truncated ] = self::cap_logs( $this->get_acknowledgement_logs( $selected_doc, $show_identity ) );

		// F-S2-04 — each row's title is the one the viewer may see. D0093 — by row, not
		// by document: the title as acknowledged, and one document's rows can differ.
		$stored_titles = Acknowledgements::stored_titles_by_ack( array_map( static fn( object $log_row ): int => (int) $log_row->id, $logs ) );
		$log_records   = array();
		foreach ( $logs as $log_row ) {
			$log_records[ (int) $log_row->id ] = array(
				'document_id' => (int) $log_row->document_id,
				'title'       => $stored_titles[ (int) $log_row->id ] ?? null,
			);
		}
		$log_titles = Visibility::instance()->record_titles( $log_records );
		foreach ( $logs as $log_row ) {
			$log_row->post_title = $log_titles[ (int) $log_row->id ]['title'] ?? '';
			if ( ! $show_identity ) {
				// The export's redaction, applied on screen: an email-shaped name is masked and
				// the free-text delegation reason (about the subject) is withheld; who acted stays.
				$log_row->display_name      = Acknowledgements::subject_label( $log_row, false );
				$log_row->delegation_reason = '';
			}
		}
		?>
		<div class="dpma-logs-filter">
			<form method="get">
				<input type="hidden" name="page" value="dpma-acknowledgements">
				<input type="hidden" name="tab" value="logs">
				<label for="doc_filter" class="dpma-u-semibold"><?php esc_html_e( 'Filter by Document:', 'dantian-policy-management' ); ?></label>
				<select name="doc_filter" id="doc_filter" class="postform">
					<option value="0"><?php esc_html_e( 'All Documents', 'dantian-policy-management' ); ?></option>
					<?php foreach ( self::document_titles( $documents ) as $doc_id => $doc_title ) : ?>
						<option value="<?php echo esc_attr( (string) $doc_id ); ?>" <?php selected( $selected_doc, $doc_id ); ?>>
							<?php echo esc_html( $doc_title['title'] ); ?>
						</option>
					<?php endforeach; ?>
				</select>
				<button type="submit" class="button"><?php esc_html_e( 'Filter', 'dantian-policy-management' ); ?></button>
			</form>
		</div>

		<?php if ( $logs_truncated ) : ?>
			<?php /* F01-10 — the cut-off must be visible: a log that looks complete but is not is worse than a short one. */ ?>
			<div class="notice notice-warning inline">
				<p>
					<?php
					// The complete record is the Attestation record section of Evidence & Exports;
					// a viewer that screen would not open gets the name without a link.
					$attestation_url   = Exports_Screen::url( 'attestation' );
					$attestation_label = esc_html__( 'Attestation record', 'dantian-policy-management' );
					echo wp_kses(
						sprintf(
							/* translators: 1: number of acknowledgement rows shown, 2: name of the Attestation record section on the Evidence & Exports screen, as a link when the viewer can open it. */
							__( 'Showing only the %1$d most recent acknowledgements. The %2$s on the Evidence & Exports screen holds the complete record.', 'dantian-policy-management' ),
							self::LOGS_ROW_LIMIT,
							'' !== $attestation_url ? '<a href="' . esc_url( $attestation_url ) . '">' . $attestation_label . '</a>' : $attestation_label
						),
						array( 'a' => array( 'href' => array() ) )
					);
					?>
				</p>
			</div>
		<?php endif; ?>

			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Acknowledgement logs', 'dantian-policy-management' ); ?>">
			<table class="wp-list-table widefat fixed striped">
				<caption class="screen-reader-text"><?php esc_html_e( 'Acknowledgement Logs', 'dantian-policy-management' ); ?></caption>
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'User', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Version', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Acknowledged At', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Expires At', 'dantian-policy-management' ); ?></th>
						<th scope="col">
							<?php esc_html_e( 'Reading record', 'dantian-policy-management' ); ?>
							<span class="dashicons dashicons-info-outline dpma-help-icon" title="<?php esc_attr_e( 'Dwell time on the document page · % of content blocks the user actually viewed (paused on for ≥0.5s). Recorded only when read-time telemetry is enabled.', 'dantian-policy-management' ); ?>" aria-hidden="true"></span>
						</th>
						<?php if ( $show_identity ) : ?>
							<th scope="col"><?php esc_html_e( 'IP Address', 'dantian-policy-management' ); ?></th>
						<?php endif; ?>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! empty( $logs ) ) : ?>
						<?php
						$log_doc_ids = array_unique(
							array_map(
								static function ( $l ) {
									return (int) $l->document_id;
								},
								$logs
							)
						);

						// PF-F12-8 — the rows are a raw $wpdb result, so nothing has warmed the
						// post cache for them. Load every distinct document's post row in one
						// query: the per-row permalink is then a cache hit instead of a query
						// per document.
						_prime_post_caches( $log_doc_ids, false, false );

						$delegator_ids = array();
						foreach ( $logs as $l ) {
							$row_delegator = (int) ( $l->delegated_by ?? 0 );
							if ( $row_delegator > 0 ) {
								$delegator_ids[ $row_delegator ] = $row_delegator;
							}
						}

						// The "Delegated by" badge reads each delegator's display name; prime
						// them in one pass.
						if ( ! empty( $delegator_ids ) ) {
							cache_users( array_values( $delegator_ids ) );
						}
						?>
						<?php foreach ( $logs as $log ) : ?>
							<tr>
								<td>
									<strong><?php echo esc_html( $log->display_name ); ?></strong>
									<?php if ( $show_identity ) : ?>
										<br><span class="dpma-u-text-muted-sm"><?php echo esc_html( $log->user_email ); ?></span>
									<?php endif; ?>
									<?php
									$d_entry = self::delegation_for_log( $log );
									if ( null !== $d_entry ) :
										$delegator      = get_userdata( $d_entry['delegated_by'] );
										$delegator_name = $delegator ? Acknowledgements::subject_label( $delegator, $show_identity ) : __( 'Unknown', 'dantian-policy-management' );
										?>
										<br><span class="dpma-badge dpma-badge--delegated" title="<?php echo esc_attr( $show_identity ? $d_entry['reason'] : '' ); ?>">
											<?php
											printf(
												/* translators: %s: delegator display name */
												esc_html__( 'Delegated by %s', 'dantian-policy-management' ),
												esc_html( $delegator_name )
											);
											?>
										</span>
									<?php endif; ?>
								</td>
								<td>
									<?php if ( ! empty( $log_titles[ (int) $log->id ]['masked'] ) || ! empty( $log_titles[ (int) $log->id ]['deleted'] ) ) : ?>
										<?php /* D0056 — no permalink for a masked title: the slug is derived from it. A gone post has none. */ ?>
										<?php echo esc_html( $log->post_title ); ?>
									<?php else : ?>
										<a href="<?php echo esc_url( get_permalink( $log->document_id ) ); ?>" target="_blank">
											<?php echo esc_html( $log->post_title ); ?>
										</a>
									<?php endif; ?>
								</td>
								<td><?php echo esc_html( $log->version ); ?></td>
								<td><?php echo esc_html( Acknowledgements::format_acknowledged_at( $log, true ) ); ?></td>
								<td>
									<?php if ( $log->expires_at ) : ?>
										<?php echo esc_html( Acknowledgements::format_expires_at( $log ) ); ?>
									<?php else : ?>
										<span class="dpma-u-text-muted"><?php esc_html_e( 'Never', 'dantian-policy-management' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<?php
									$dwell = isset( $log->dwell_seconds ) && null !== $log->dwell_seconds ? (int) $log->dwell_seconds : null;
									$reach = isset( $log->scroll_pct ) && null !== $log->scroll_pct ? (int) $log->scroll_pct : null;
									if ( null === $dwell && null === $reach ) {
										echo '<span class="dpma-u-text-muted">—</span>';
									} else {
										if ( null !== $dwell ) {
											echo esc_html( self::format_dwell_time( $dwell ) );
										}
										if ( null !== $reach ) {
											if ( null !== $dwell ) {
												echo ' <span class="dpma-u-text-muted">·</span> ';
											}
											printf(
												'<span title="%s">%s</span>',
												esc_attr( __( 'Percent of content blocks the user paused on for ≥0.5s', 'dantian-policy-management' ) ),
												esc_html( self::format_reach( $reach ) )
											);
										}
									}
									?>
								</td>
								<?php if ( $show_identity ) : ?>
									<td><?php echo esc_html( $log->ip_address ?: '—' ); ?></td>
								<?php endif; ?>
							</tr>
						<?php endforeach; ?>
					<?php else : ?>
						<tr>
							<td colspan="<?php echo esc_attr( (string) $column_count ); ?>" class="dpma-td-empty-state">
								<?php esc_html_e( 'No acknowledgement logs found.', 'dantian-policy-management' ); ?>
							</td>
						</tr>
					<?php endif; ?>
				</tbody>
			</table>
			</div>
		<?php
	}

	/**
	 * Trim the fetched log rows to the display limit.
	 *
	 * @param array $logs Rows from get_acknowledgement_logs() (up to one past the limit).
	 * @return array{0:array,1:bool} The rows to show, and whether more existed.
	 */
	private static function cap_logs( array $logs ): array {
		if ( count( $logs ) <= self::LOGS_ROW_LIMIT ) {
			return array( $logs, false );
		}

		return array( array_slice( $logs, 0, self::LOGS_ROW_LIMIT ), true );
	}

	/**
	 * Get acknowledgement logs
	 *
	 * Returns up to one row more than LOGS_ROW_LIMIT; pass the result through
	 * {@see cap_logs()} to learn whether the list was cut.
	 *
	 * F-S2-01 — `ip_address` and `user_email` are selected only for a viewer who
	 * may see a subject's identity; for anyone else the database returns '' in
	 * their place, so the row keeps one shape without carrying the values.
	 *
	 * @param int  $document_id   Optional document ID to filter by.
	 * @param bool $with_identity Whether to return the subject's email and IP
	 *                            ({@see Acknowledgements::current_user_sees_subject_identity()}).
	 * @return array
	 */
	private function get_acknowledgement_logs( int $document_id = 0, bool $with_identity = false ): array {
		global $wpdb;

		// Table name is bound via the %i identifier placeholder below — no esc_sql()/interpolation.
		$table_name = $wpdb->prefix . 'dpma_acknowledgements';

		if ( $document_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct read of a plugin-owned custom log table; no Core API and no object-cacheable key. All identifiers bound via %i, value via %d.
			$results = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT a.id, a.user_id, a.document_id, a.version, a.acknowledged_at, a.expires_at, a.dwell_seconds, a.scroll_pct, CASE WHEN %d = 1 THEN a.ip_address ELSE \'\' END AS ip_address, a.delegated_by, a.delegation_reason, u.display_name, CASE WHEN %d = 1 THEN u.user_email ELSE \'\' END AS user_email, p.post_title
					FROM %i a
					LEFT JOIN %i u ON a.user_id = u.ID
					LEFT JOIN %i p ON a.document_id = p.ID
					WHERE a.document_id = %d
					ORDER BY a.acknowledged_at DESC
					LIMIT %d',
					(int) $with_identity,
					(int) $with_identity,
					$table_name,
					$wpdb->users,
					$wpdb->posts,
					$document_id,
					self::LOGS_ROW_LIMIT + 1
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct read of a plugin-owned custom log table; no Core API and no object-cacheable key. All identifiers bound via %i.
			$results = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT a.id, a.user_id, a.document_id, a.version, a.acknowledged_at, a.expires_at, a.dwell_seconds, a.scroll_pct, CASE WHEN %d = 1 THEN a.ip_address ELSE \'\' END AS ip_address, a.delegated_by, a.delegation_reason, u.display_name, CASE WHEN %d = 1 THEN u.user_email ELSE \'\' END AS user_email, p.post_title
					FROM %i a
					LEFT JOIN %i u ON a.user_id = u.ID
					LEFT JOIN %i p ON a.document_id = p.ID
					ORDER BY a.acknowledged_at DESC
					LIMIT %d',
					(int) $with_identity,
					(int) $with_identity,
					$table_name,
					$wpdb->users,
					$wpdb->posts,
					self::LOGS_ROW_LIMIT + 1
				)
			);
		}

		return $results ?: array();
	}

	/**
	 * A reading time as a short, translatable duration ("3m05s" / "45s").
	 *
	 * @param int $seconds Seconds spent on the document.
	 * @return string
	 */
	private static function format_dwell_time( int $seconds ): string {
		return Acknowledgements::format_dwell_time( $seconds );
	}

	/**
	 * The share of a document a reader viewed, as a translatable label.
	 *
	 * @param int $percent Percent of content blocks viewed.
	 * @return string
	 */
	private static function format_reach( int $percent ): string {
		return sprintf(
			/* translators: %d: percentage of the document's content blocks the reader viewed. */
			__( '%d%% reach', 'dantian-policy-management' ),
			$percent
		);
	}

	/**
	 * Display names of user roles, in the viewer's language.
	 *
	 * A role slug ("editor") is an identifier, not a label: showing it, or its
	 * ucfirst(), bypasses the role-name translations WordPress ships. A slug with
	 * no registered role (one a plugin removed) falls back to the capitalised slug.
	 *
	 * @param string[] $roles Role slugs.
	 * @return string Comma-separated role names.
	 */
	private static function role_labels( array $roles ): string {
		$names  = wp_roles()->role_names;
		$labels = array();

		foreach ( $roles as $slug ) {
			$slug     = (string) $slug;
			$labels[] = isset( $names[ $slug ] ) ? translate_user_role( $names[ $slug ] ) : ucfirst( $slug );
		}

		return implode( ', ', $labels );
	}

	/**
	 * Resolve the "Delegated by" provenance for one acknowledgement log row.
	 *
	 * A proxy acknowledgement stores its provenance on the row itself
	 * (`delegated_by`, `delegation_reason`). A self-acknowledgement has none and
	 * yields null (no badge).
	 *
	 * @param object $log Acknowledgement row (document_id, user_id, delegated_by, delegation_reason).
	 * @return array{delegated_by:int, reason:string}|null Provenance, or null when not delegated.
	 */
	private static function delegation_for_log( object $log ): ?array {
		$row_delegator = (int) ( $log->delegated_by ?? 0 );
		if ( $row_delegator > 0 ) {
			return array(
				'delegated_by' => $row_delegator,
				'reason'       => (string) ( $log->delegation_reason ?? '' ),
			);
		}

		return null;
	}

	/**
	 * Count the people with at least one outstanding acknowledgement.
	 *
	 * The campaign report tallies outstanding document x user pairs; a reminder
	 * reaches people, so the button and confirm text need this figure instead.
	 *
	 * @param array<int, array<string, mixed>> $rows_by_user Per-user campaign rows, each with a 'pending' count.
	 * @return int Number of rows whose pending count is above zero.
	 */
	private static function count_pending_users( array $rows_by_user ): int {
		$count = 0;
		foreach ( $rows_by_user as $row ) {
			if ( (int) ( $row['pending'] ?? 0 ) > 0 ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * The KPI colour modifier for a report's Pending card.
	 *
	 * Pending is only an alarm while something is pending: "0 Pending" is the
	 * good outcome, so it takes the quiet neutral tint instead of the danger one.
	 *
	 * @param int $pending Outstanding acknowledgements.
	 * @return string KPI modifier slug (`danger` or `neutral`).
	 */
	private static function pending_kpi_modifier( int $pending ): string {
		return $pending > 0 ? 'danger' : 'neutral';
	}

	/**
	 * Render reports tab
	 */
	private function render_reports_tab(): void {
		// F-S14-03 follow-up — every report here reads the bulk audience, so say
		// which documents' audiences the audience size limit cut.
		include __DIR__ . '/views/audience-truncation-notice.php';

		// The files (CSV, PDF, ZIP) live on one screen of their own. The link shows
		// to a viewer that screen would open for, which is the screen's own gate.
		$exports_url = Exports_Screen::url();
		if ( '' !== $exports_url ) :
			?>
			<p class="description">
				<?php
				echo wp_kses(
					sprintf(
						/* translators: %s: link to the Evidence & Exports screen. */
						__( 'To download a file of these records, open %s.', 'dantian-policy-management' ),
						'<a href="' . esc_url( $exports_url ) . '">' . esc_html__( 'Evidence & Exports', 'dantian-policy-management' ) . '</a>'
					),
					array( 'a' => array( 'href' => array() ) )
				);
				?>
			</p>
			<?php
		endif;

		// Check for outstanding users filter (from dashboard widget link).
		$filter = Request::get_key( 'filter' );
		if ( 'outstanding' === $filter ) {
			$this->render_outstanding_users_report();
			return;
		}

		// Read-only report selectors; capability checked in render entry.
		$report_type       = Request::get_key( 'report_type', array(), 'user' );
		$selected_user     = Request::get_id( 'user_id' );
		$selected_doc      = Request::get_id( 'doc_id' );
		$selected_campaign = Request::get_id( 'campaign_id' );

		// Get all documents with acknowledgement requirement
		$documents = $this->ack_required_documents();

		// PV-F-S11-01 — the user picker lists the people this screen is about: those with
		// an acknowledgement obligation, i.e. the union of the audiences of the documents
		// above. It used to enumerate the whole user table, with every email address, for
		// anyone who can view acknowledgements. Only the union is needed, so audiences are
		// resolved in one pass that unions each distinct audience once and primes just the
		// two meta keys that decide an audience (this query primes no post meta).
		$audience_ids = Audience::get_target_user_ids_union( array_keys( $documents ) );

		// The email in the label is personal data of someone the viewer may have no other
		// reason to see: it is shown only to a viewer the shared subject-identity
		// predicate admits (F-S2-01), the rule every report on this screen follows.
		$show_emails = Acknowledgements::current_user_sees_subject_identity();

		// F3-08 — bound the user list that populates the report <select>.
		//
		// This fetched and hydrated EVERY user on the site, with full user
		// objects, on every render of the Reports tab — purely to build a
		// dropdown. `fields` now asks for just the columns the <option>
		// needs, and the count is capped.
		//
		// The cap is safe here in a way it would not be for an audience (see
		// DECISIONS 2026-08-15): this list only decides which users are
		// PRE-LISTED for convenience. A user past the ceiling is still fully
		// reportable — `user_id` is read straight from the query string, so a
		// direct link or a hand-edited URL reports on them normally, and nothing
		// is excluded from compliance by not appearing in this dropdown. The
		// report itself holds the requested ID to the screen's subject
		// (F-S2-02): a user with no acknowledgement obligation is reportable
		// only by a viewer who may list users; anyone else is told "User not
		// found." (render_user_report()).
		//
		// F-S13-03 — D0011 sets 200 as the ceiling for a UI list, and a cut is
		// announced under the select (the note below) rather than left silent.
		$user_select_limit = max( 1, (int) apply_filters( 'dpma_report_user_select_limit', 200 ) );
		$all_users         = get_users(
			array(
				// An empty `include` is ignored by WP_User_Query and would list every user.
				'include'     => ! empty( $audience_ids ) ? $audience_ids : array( 0 ),
				'orderby'     => 'display_name',
				'order'       => 'ASC',
				'number'      => $user_select_limit,
				// The list is the result; nothing reads a total.
				'count_total' => false,
				// Exactly the columns the <option> renders — ID, the label and, for a
				// viewer who may see a subject's identity, the email in the parenthetical. Trimming
				// further breaks the label; see the loop that consumes this.
				'fields'      => $show_emails ? array( 'ID', 'display_name', 'user_email' ) : array( 'ID', 'display_name' ),
			)
		);

		$campaigns = Ack_Campaigns::get_campaign_terms();
		?>
		<div class="dpma-reports-container dpma-u-mt-20">
			<div class="dpma-report-filters">
				<h2><?php esc_html_e( 'Generate Report', 'dantian-policy-management' ); ?></h2>

				<form method="get" class="dpma-report-filter-form">
					<input type="hidden" name="page" value="dpma-acknowledgements">
					<input type="hidden" name="tab" value="reports">

					<div class="dpma-report-type-row">
						<label class="dpma-report-type-label">
							<?php esc_html_e( 'Report Type', 'dantian-policy-management' ); ?>
						</label>
						<div class="dpma-report-type-group" role="group" aria-label="<?php esc_attr_e( 'Report type', 'dantian-policy-management' ); ?>">
							<label class="dpma-report-type-btn">
								<input type="radio" name="report_type" value="user" <?php checked( $report_type, 'user' ); ?>>
								<?php esc_html_e( 'User', 'dantian-policy-management' ); ?>
							</label>
							<label class="dpma-report-type-btn">
								<input type="radio" name="report_type" value="policy" <?php checked( $report_type, 'policy' ); ?>>
								<?php esc_html_e( 'Document', 'dantian-policy-management' ); ?>
							</label>
							<label class="dpma-report-type-btn">
								<input type="radio" name="report_type" value="campaign" <?php checked( $report_type, 'campaign' ); ?>>
								<?php esc_html_e( 'Campaign', 'dantian-policy-management' ); ?>
							</label>
						</div>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=dpma-acknowledgements&tab=reports&filter=outstanding' ) ); ?>" class="dpma-report-outstanding-link">
							<?php esc_html_e( 'Outstanding Users Report', 'dantian-policy-management' ); ?>
						</a>
					</div>

					<?php
					// F-S4-14 — all three selects render visible, so the form works with no
					// JavaScript (the handler reads the id that matches report_type). The
					// inactive rows carry dpma-js-collapsed, which only hides them under
					// body.js (admin-core.css); report-toggle.js moves it with the radio.
					?>
					<div class="dpma-user-select dpma-report-select-row <?php echo esc_attr( 'user' === $report_type ? '' : 'dpma-js-collapsed' ); ?>">
						<label for="user_id" class="dpma-report-select-label">
							<?php esc_html_e( 'Select User', 'dantian-policy-management' ); ?>
						</label>
						<select name="user_id" id="user_id" class="postform dpma-report-select"<?php echo count( $audience_ids ) > $user_select_limit ? ' aria-describedby="dpma-user-select-cut"' : ''; ?>>
							<option value="0"><?php esc_html_e( '— Select User —', 'dantian-policy-management' ); ?></option>
							<?php foreach ( $all_users as $user ) : ?>
								<option value="<?php echo esc_attr( $user->ID ); ?>" <?php selected( $selected_user, $user->ID ); ?>>
									<?php echo esc_html( $show_emails ? $user->display_name . ' (' . $user->user_email . ')' : Acknowledgements::subject_label( $user, false ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<?php if ( count( $audience_ids ) > $user_select_limit ) : ?>
							<p class="description" id="dpma-user-select-cut">
								<?php
								echo esc_html(
									sprintf(
										/* translators: 1: number of users listed in the picker, 2: number of users with an acknowledgement obligation */
										__( 'Showing the first %1$d of %2$d users', 'dantian-policy-management' ),
										$user_select_limit,
										count( $audience_ids )
									)
								);
								?>
							</p>
						<?php endif; ?>
					</div>

					<div class="dpma-policy-select dpma-report-select-row <?php echo esc_attr( 'policy' === $report_type ? '' : 'dpma-js-collapsed' ); ?>">
						<label for="doc_id" class="dpma-report-select-label">
							<?php esc_html_e( 'Select Document', 'dantian-policy-management' ); ?>
						</label>
						<select name="doc_id" id="doc_id" class="postform dpma-report-select">
							<option value="0"><?php esc_html_e( '— Select Document —', 'dantian-policy-management' ); ?></option>
							<?php foreach ( self::document_titles( $documents ) as $doc_id => $doc_title ) : ?>
								<option value="<?php echo esc_attr( (string) $doc_id ); ?>" <?php selected( $selected_doc, $doc_id ); ?>>
									<?php echo esc_html( $doc_title['title'] ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</div>

					<div class="dpma-campaign-select dpma-report-select-row <?php echo esc_attr( 'campaign' === $report_type ? '' : 'dpma-js-collapsed' ); ?>">
						<label for="campaign_id" class="dpma-report-select-label">
							<?php esc_html_e( 'Select Campaign', 'dantian-policy-management' ); ?>
						</label>
						<select name="campaign_id" id="campaign_id" class="postform dpma-report-select">
							<option value="0"><?php esc_html_e( '— Select Campaign —', 'dantian-policy-management' ); ?></option>
							<?php foreach ( $campaigns as $campaign ) : ?>
								<option value="<?php echo esc_attr( (string) $campaign->term_id ); ?>" <?php selected( $selected_campaign, (int) $campaign->term_id ); ?>>
									<?php echo esc_html( $campaign->name ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<?php
						// UXR-005: "Campaign" names a named group of documents
						// (e.g. "FY26 Onboarding Pack") used for roll-up
						// reporting and bulk reminders — see the taxonomy
						// registration in class-ack-campaigns.php.
						?>
						<p class="description"><?php esc_html_e( 'A campaign is a named group of documents (e.g. "FY26 Onboarding Pack") for roll-up reporting and bulk reminders.', 'dantian-policy-management' ); ?></p>
					</div>

					<div class="dpma-report-submit-row">
						<button type="submit" class="button button-primary dpma-report-submit">
							<?php esc_html_e( 'Generate Report', 'dantian-policy-management' ); ?>
						</button>
					</div>
				</form>

			</div>

			<?php if ( $report_type === 'user' && $selected_user > 0 ) : ?>
				<?php $this->render_user_report( $selected_user ); ?>
			<?php elseif ( $report_type === 'policy' && $selected_doc > 0 ) : ?>
				<?php $this->render_policy_report( $selected_doc ); ?>
			<?php elseif ( $report_type === 'campaign' && $selected_campaign > 0 ) : ?>
				<?php $this->render_campaign_report( $selected_campaign ); ?>
			<?php else : ?>
				<div class="notice notice-info inline">
					<p><?php esc_html_e( 'Please select a user, document, or campaign above to generate a report.', 'dantian-policy-management' ); ?></p>
				</div>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * P-S5-02 — the user a per-user report or export is about, if they are one of
	 * this site's users.
	 *
	 * The ID comes from the request, and on multisite get_userdata() resolves it
	 * across the whole network: a user who is not a member of this site would have
	 * their name and email printed by a report about them. Such an ID is treated
	 * as no user at all, so the caller answers it exactly as it answers an ID with
	 * no account.
	 *
	 * @param int $user_id Requested user ID.
	 * @return \WP_User|null The user, or null when there is none on this site.
	 */
	private static function report_user( int $user_id ): ?\WP_User {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return null;
		}
		if ( is_multisite() && ! is_user_member_of_blog( $user_id ) ) {
			return null;
		}
		return $user;
	}

	/**
	 * Render user report
	 *
	 * @param int $user_id User ID.
	 */
	private function render_user_report( int $user_id ): void {
		$user = self::report_user( $user_id );
		if ( ! $user ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'User not found.', 'dantian-policy-management' ) . '</p></div>';
			return;
		}

		$acknowledgements = Acknowledgements::instance();

		// Get all documents with acknowledgement requirement
		$all_docs    = $this->ack_required_documents();
		$all_doc_ids = array_keys( $all_docs );

		// The shared list loads no post rows, meta or terms (the dropdowns need only
		// titles), and user_must_acknowledge() and each permalink below read them.
		// S19-04 — prime_obligation_batch() is the one primer for that loop: the post
		// rows, only the meta keys the predicate reads, the role and audience terms
		// (RA-F-S1-01) and, F3-08, this user's acknowledgement rows in one SELECT
		// instead of two per document (it null-fills the documents with no row, so the
		// misses are cache hits too). Nothing here reads a post's terms: the permalink
		// is a plain slug.
		$acknowledgements->prime_obligation_batch( $all_doc_ids, $user_id );

		// F-S2-04 — each document under the title the viewer may see, in list order.
		$report_data = array();
		foreach ( self::document_titles( $all_docs ) as $doc_id => $doc_title ) {
			// Check if user must acknowledge this document
			$must_acknowledge = $acknowledgements->user_must_acknowledge( $doc_id, $user_id );
			if ( ! $must_acknowledge ) {
				continue; // Skip docs this user doesn't need to acknowledge
			}

			$has_ack = $acknowledgements->has_valid_acknowledgement( $doc_id, $user_id );
			$ack     = $acknowledgements->get_user_acknowledgement( $doc_id, $user_id );

			$report_data[] = array(
				'document_id'  => $doc_id,
				'title'        => $doc_title['title'],
				'masked'       => $doc_title['masked'],
				'acknowledged' => $has_ack,
				'ack_data'     => $ack,
			);
		}

		// F-S2-02 — `user_id` is an ID the client chose. The screen is about the people
		// who owe an acknowledgement, so a user who owes none is reported only to a
		// viewer who may list users anyway; anyone else gets the same answer as for an
		// ID with no account, so the report is no oracle for which accounts exist (or
		// for their names and email addresses). Bound to the obligations computed
		// above, not to the picker, whose list stops at its size limit.
		if ( array() === $report_data && ! current_user_can( 'list_users' ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'User not found.', 'dantian-policy-management' ) . '</p></div>';
			return;
		}

		$acknowledged_count = count( array_filter( $report_data, fn( $item ) => $item['acknowledged'] ) );
		$pending_count      = count( $report_data ) - $acknowledged_count;
		$ack_records        = array_map(
			static function ( $item ) {
				return $item['ack_data'];
			},
			$report_data
		);
		$compq_summary      = \Dpma\Comprehension::aggregate_score_summary( $ack_records );
		// F-S2-01 — the email only for a viewer the shared identity predicate admits.
		$show_identity = Acknowledgements::current_user_sees_subject_identity();
		?>
		<div class="dpma-report-result dpma-report-panel">
			<div class="dpma-report-result-header">
				<div>
					<h2 class="dpma-u-m-0"><?php esc_html_e( 'User Acknowledgement Report', 'dantian-policy-management' ); ?></h2>
					<p class="dpma-report-subtitle">
						<strong><?php echo esc_html( Acknowledgements::subject_label( $user, $show_identity ) ); ?></strong>
						<?php if ( $show_identity ) : ?>
							(<?php echo esc_html( $user->user_email ); ?>)
						<?php endif; ?>
						<?php if ( (bool) get_user_meta( $user_id, '_dpma_ack_reminder_optout', true ) ) : ?>
							<?php /* B-L4 — so a compliance manager can tell "ignored the reminder" from "never received one". Reminder emails only; acknowledgement is still required. */ ?>
							<span class="dpma-badge" title="<?php esc_attr_e( 'This user has opted out of acknowledgement reminder emails. The initial request still sent; only repeat reminders are suppressed. Acknowledgement is still required.', 'dantian-policy-management' ); ?>">
								<?php esc_html_e( 'Reminders opted out', 'dantian-policy-management' ); ?>
							</span>
						<?php endif; ?>
					</p>
				</div>
				<div class="dpma-report-header-actions">
				<?php /* F01-07 — the export handler requires the manage capability; a view-only auditor would only reach "Permission denied". */ ?>
				<?php if ( current_user_can( 'dpma_manage_acknowledgements' ) ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="dpma_user_ack_status_csv">
					<input type="hidden" name="user_id" value="<?php echo esc_attr( $user_id ); ?>">
					<?php wp_nonce_field( 'dpma_user_ack_csv', 'dpma_user_ack_csv_nonce' ); ?>
					<button type="submit" class="button">
						<?php esc_html_e( 'Export CSV', 'dantian-policy-management' ); ?>
					</button>
				</form>
				<?php endif; ?>
				</div>
			</div>

			<?php
			/*
			 KPI card AAA-contrast palette (.dpma-kpi--* in admin-acks.css) mirrors the frontend
			 * .dpma-ack-summary-card variants so the two surfaces
			 * stay visually equivalent. Bg / text pairs:
			 *   success  #d1f0d1 / #0a3622  (~11.7:1)
			 *   danger   #f8d7da / #58151c  (~10.1:1)
			 *   info     #e7f3ff / #0a3776  (~ 9.0:1)
			 *   neutral  #f0f0f1 / #1d2327  (~13.4:1)
			 */
			?>
			<div class="dpma-report-summary">
				<div class="dpma-kpi dpma-kpi--success">
					<div class="dpma-kpi__value"><?php echo esc_html( $acknowledged_count ); ?></div>
					<div class="dpma-kpi__label"><?php esc_html_e( 'Acknowledged', 'dantian-policy-management' ); ?></div>
				</div>
				<div class="dpma-kpi dpma-kpi--<?php echo esc_attr( self::pending_kpi_modifier( (int) $pending_count ) ); ?>">
					<div class="dpma-kpi__value"><?php echo esc_html( $pending_count ); ?></div>
					<div class="dpma-kpi__label"><?php esc_html_e( 'Pending', 'dantian-policy-management' ); ?></div>
				</div>
				<div class="dpma-kpi dpma-kpi--neutral">
					<div class="dpma-kpi__value"><?php echo esc_html( count( $report_data ) ); ?></div>
					<div class="dpma-kpi__label"><?php esc_html_e( 'Total Required', 'dantian-policy-management' ); ?></div>
				</div>
				<?php if ( null !== $compq_summary['avg'] ) : ?>
					<div class="dpma-kpi dpma-kpi--info">
						<div class="dpma-kpi__value"><?php echo esc_html( (string) $compq_summary['avg'] ); ?>%</div>
						<div class="dpma-kpi__label">
							<?php
							printf(
								/* translators: %d: number of acknowledgements that contributed to the average */
								esc_html__( 'Avg Comprehension (%d)', 'dantian-policy-management' ),
								(int) $compq_summary['count']
							);
							?>
						</div>
					</div>
				<?php endif; ?>
			</div>

			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'User acknowledgement report', 'dantian-policy-management' ); ?>">
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Version', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Acknowledged At', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Expires At', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Comprehension', 'dantian-policy-management' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $report_data as $item ) : ?>
						<?php
						$comprehension_display = $item['ack_data']
							? \Dpma\Comprehension::format_score_display(
								$item['ack_data']->comprehension_score ?? null,
								$item['ack_data']->comprehension_questions ?? null
							)
							: '—';
						?>
						<tr>
							<td>
								<?php if ( $item['masked'] ) : ?>
									<?php /* OOS-27 / D0056 — no permalink for a masked title: the slug is derived from it. */ ?>
									<?php echo esc_html( $item['title'] ); ?>
								<?php else : ?>
									<a href="<?php echo esc_url( get_permalink( $item['document_id'] ) ); ?>" target="_blank">
										<?php echo esc_html( $item['title'] ); ?>
									</a>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $item['acknowledged'] ) : ?>
									<span class="dpma-report-state--done">✓ <?php esc_html_e( 'Acknowledged', 'dantian-policy-management' ); ?></span>
								<?php else : ?>
									<span class="dpma-report-state--pending">✗ <?php esc_html_e( 'Pending', 'dantian-policy-management' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php echo esc_html( $item['ack_data'] ? (string) $item['ack_data']->version : '—' ); ?>
							</td>
							<td>
								<?php echo esc_html( $item['ack_data'] ? Acknowledgements::format_acknowledged_at( $item['ack_data'], true ) : '—' ); ?>
							</td>
							<td>
								<?php if ( $item['ack_data'] && $item['ack_data']->expires_at ) : ?>
									<?php echo esc_html( Acknowledgements::format_expires_at( $item['ack_data'] ) ); ?>
								<?php else : ?>
									<span class="dpma-u-text-muted">—</span>
								<?php endif; ?>
							</td>
							<td>
								<?php echo esc_html( $comprehension_display ); ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		</div>
		<?php
	}

	/**
	 * The window of a paged report: the clamped page, the page count and the offset.
	 *
	 * @param int $total     Rows in the whole list.
	 * @param int $requested Requested page (1-based; 0 when absent).
	 * @return array{page:int,pages:int,first:int}
	 */
	private function report_page_window( int $total, int $requested ): array {
		$pages = max( 1, (int) ceil( $total / self::REPORT_ROWS_PER_PAGE ) );
		$page  = min( max( 1, $requested ), $pages );

		return array(
			'page'  => $page,
			'pages' => $pages,
			'first' => ( $page - 1 ) * self::REPORT_ROWS_PER_PAGE,
		);
	}

	/**
	 * Print "Showing X–Y of N" and core-style paging links under a report table.
	 *
	 * Prints nothing for a single page. The links are plain GET links to the same
	 * report with `paged` changed, so paging works without JavaScript and keeps every
	 * other report parameter (document, campaign, status filter).
	 *
	 * @param int $page    Current page (1-based).
	 * @param int $pages   Number of pages.
	 * @param int $first   Zero-based offset of the first row on this page.
	 * @param int $shown   Rows printed on this page.
	 * @param int $total   Rows in the whole list.
	 */
	private function render_report_pagination( int $page, int $pages, int $first, int $shown, int $total ): void {
		if ( $pages < 2 || $shown < 1 ) {
			return;
		}

		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%', remove_query_arg( 'paged' ) ),
				'format'    => '',
				'current'   => $page,
				'total'     => $pages,
				'prev_text' => __( '&laquo; Previous', 'dantian-policy-management' ),
				'next_text' => __( 'Next &raquo;', 'dantian-policy-management' ),
			)
		);
		?>
		<div class="tablenav bottom">
			<div class="tablenav-pages">
				<span class="displaying-num">
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: first row number, 2: last row number, 3: total rows */
							__( 'Showing %1$s–%2$s of %3$s', 'dantian-policy-management' ),
							number_format_i18n( $first + 1 ),
							number_format_i18n( $first + $shown ),
							number_format_i18n( $total )
						)
					);
					?>
				</span>
				<?php
				if ( is_string( $links ) && '' !== $links ) {
					echo wp_kses_post( $links );
				}
				?>
			</div>
		</div>
		<?php
	}

	/**
	 * The policy report's set for one document: its REQUIRED users in display-name
	 * order, and which of them hold a valid acknowledgement.
	 *
	 * The set arithmetic: the REQUIRED users ({@see Acknowledgements::get_required_user_ids()},
	 * the denominator every count uses) against the document's valid set
	 * ({@see Acknowledgements::get_valid_ack_user_ids_by_doc_with_expiry()}, the bulk twin of
	 * has_valid_acknowledgement()), so it needs no hydrated user and no per-pair read.
	 * The REQUIRED set is not free, though: on a restricted document its view test
	 * ({@see \Dpma\Visibility::filter_viewers()}) loads the users whose capabilities it
	 * must resolve, so that cost follows the audience (F-S13-01). The users are ordered
	 * by display name from an ID-only query. This is the part the report caches
	 * (F-S13-03); {@see policy_report_page()} pages over it.
	 *
	 * @param int   $document_id  Document ID.
	 * @param int[] $audience_ids Target audience (user IDs).
	 * @return array{value: array{ordered:int[],acked:int[]}, expires: string|null} The set, and the earliest
	 *                                                                             expiry among the valid
	 *                                                                             acknowledgements it read.
	 */
	private function policy_report_set( int $document_id, array $audience_ids ): array {
		$acknowledgements = Acknowledgements::instance();
		$required         = $acknowledgements->get_required_user_ids( $document_id, $audience_ids );
		$read             = $acknowledgements->get_valid_ack_user_ids_by_doc_with_expiry( array( $document_id ) );
		$valid            = $read['sets'][ $document_id ] ?? array();

		$ordered = array();
		if ( ! empty( $required ) ) {
			$ordered = array_map(
				'intval',
				get_users(
					array(
						'include'     => $required,
						'orderby'     => 'display_name',
						'order'       => 'ASC',
						'fields'      => 'ID',
						// The list is the result; nothing reads a total.
						'count_total' => false,
					)
				)
			);
		}

		$acked = array();
		foreach ( $ordered as $user_id ) {
			if ( isset( $valid[ $user_id ] ) ) {
				$acked[] = $user_id;
			}
		}

		return array(
			'value'   => array(
				'ordered' => $ordered,
				'acked'   => $acked,
			),
			'expires' => $read['expires'],
		);
	}

	/**
	 * One page of the policy report, with the figures for the whole audience.
	 *
	 * The figures come from the set ({@see policy_report_set()}); only the page being
	 * printed is hydrated and has its acknowledgement rows loaded.
	 *
	 * @param int                              $document_id  Document ID.
	 * @param array{ordered:int[],acked:int[]} $set          The document's set.
	 * @param bool                             $pending_only True to page over the users who have not acknowledged.
	 * @param int                              $requested    Requested page (1-based; 0 when absent).
	 * @return array{acknowledged:int,pending:int,total:int,table_total:int,page:int,pages:int,first:int,rows:array<int,array{user:\WP_User,acknowledged:bool,ack_data:?object}>}
	 */
	private function policy_report_page( int $document_id, array $set, bool $pending_only, int $requested ): array {
		$acknowledgements = Acknowledgements::instance();
		$ordered          = array_map( 'intval', (array) ( $set['ordered'] ?? array() ) );
		$acked            = array_fill_keys( array_map( 'intval', (array) ( $set['acked'] ?? array() ) ), true );

		$acknowledged = 0;
		$table_ids    = array();
		foreach ( $ordered as $user_id ) {
			if ( isset( $acked[ $user_id ] ) ) {
				++$acknowledged;
				if ( $pending_only ) {
					continue;
				}
			}
			$table_ids[] = $user_id;
		}

		$window   = $this->report_page_window( count( $table_ids ), $requested );
		$page_ids = array_slice( $table_ids, $window['first'], self::REPORT_ROWS_PER_PAGE );

		// Hydrate and load the acknowledgement rows for this page only: prewarm_matrix()
		// keeps the table's two row reads per user cache hits, absent acks included.
		$rows = array();
		if ( ! empty( $page_ids ) ) {
			cache_users( $page_ids );
			$acknowledgements->prewarm_matrix( array( $document_id ), $page_ids );
			foreach ( $page_ids as $user_id ) {
				$user = get_userdata( $user_id );
				if ( ! $user ) {
					continue;
				}
				$rows[] = array(
					'user'         => $user,
					'acknowledged' => isset( $acked[ $user_id ] ),
					'ack_data'     => $acknowledgements->get_user_acknowledgement( $document_id, $user_id ),
				);
			}
		}

		return array(
			'acknowledged' => $acknowledged,
			'pending'      => count( $ordered ) - $acknowledged,
			'total'        => count( $ordered ),
			'table_total'  => count( $table_ids ),
			'page'         => $window['page'],
			'pages'        => $window['pages'],
			'first'        => $window['first'],
			'rows'         => $rows,
		);
	}

	/**
	 * The campaign report's per-user tally and totals, from per-document sets.
	 *
	 * Every audience is resolved in one batch (a grouped read per distinct role), the
	 * documents' posts and the predicate's meta keys are primed once, and each document's valid set is read
	 * once (get_valid_ack_user_ids_by_doc_with_expiry(), the bulk twin of
	 * has_valid_acknowledgement()). This is the part the report caches (F-S13-03).
	 * A (document, user) pair is then required (get_required_user_ids()) and acknowledged
	 * (in the valid set) or pending, with no acknowledgement row cached. The tally
	 * hydrates no user itself, but on a restricted document the required set's view
	 * test ({@see \Dpma\Visibility::filter_viewers()}) loads the users whose capabilities it
	 * must resolve, so that cost follows each document's audience (F-S13-01). Users
	 * appear in the order their first required pair is met; the pending documents are
	 * IDs, titled by the caller for the page it prints. S19-06 — a user's list holds
	 * the first CAMPAIGN_PENDING_TITLES of them (the column prints no more), while
	 * `pending` stays the true count.
	 *
	 * @param int[] $document_ids Campaign document IDs.
	 * @return array{value: array{required_pairs:int,acknowledged:int,pending:int,rows:array<int,array{required:int,acked:int,pending:int,documents:int[]}>}, expires: string|null}
	 *         The tally, and the earliest expiry among the valid acknowledgements it read.
	 */
	private function campaign_report_rows( array $document_ids ): array {
		$acknowledgements = Acknowledgements::instance();
		$document_ids     = array_map( 'intval', $document_ids );
		$acknowledgements->prime_obligation_documents( $document_ids );
		$audience_by_doc = Audience::get_target_user_ids_bulk( $document_ids );

		$required_by_doc = array();
		foreach ( $document_ids as $document_id ) {
			if ( ! get_post( $document_id ) ) {
				continue;
			}
			$audience_ids = $audience_by_doc[ $document_id ] ?? array();
			if ( empty( $audience_ids ) ) {
				continue;
			}
			$required = $acknowledgements->get_required_user_ids( $document_id, $audience_ids );
			if ( ! empty( $required ) ) {
				$required_by_doc[ $document_id ] = $required;
			}
		}

		$out = array(
			'required_pairs' => 0,
			'acknowledged'   => 0,
			'pending'        => 0,
			'rows'           => array(),
		);
		if ( empty( $required_by_doc ) ) {
			return array(
				'value'   => $out,
				'expires' => null,
			);
		}

		$read  = $acknowledgements->get_valid_ack_user_ids_by_doc_with_expiry( array_keys( $required_by_doc ) );
		$valid = $read['sets'];
		foreach ( $required_by_doc as $document_id => $required ) {
			$valid_set = $valid[ $document_id ] ?? array();
			foreach ( $required as $user_id ) {
				$user_id = (int) $user_id;
				if ( ! isset( $out['rows'][ $user_id ] ) ) {
					$out['rows'][ $user_id ] = array(
						'required'  => 0,
						'acked'     => 0,
						'pending'   => 0,
						'documents' => array(),
					);
				}

				++$out['rows'][ $user_id ]['required'];
				++$out['required_pairs'];

				if ( isset( $valid_set[ $user_id ] ) ) {
					++$out['rows'][ $user_id ]['acked'];
					++$out['acknowledged'];
				} else {
					++$out['rows'][ $user_id ]['pending'];
					++$out['pending'];
					if ( count( $out['rows'][ $user_id ]['documents'] ) < self::CAMPAIGN_PENDING_TITLES ) {
						$out['rows'][ $user_id ]['documents'][] = $document_id;
					}
				}
			}
		}

		return array(
			'value'   => $out,
			'expires' => $read['expires'],
		);
	}

	/**
	 * Render policy report
	 *
	 * @param int $document_id Document ID.
	 */
	private function render_policy_report( int $document_id ): void {
		// F-S2-03 — `?doc_id=` is whatever the query string says. The dropdown only offers
		// ack-required documents, so the server holds the request to the same set: the
		// document post type, and a member of the cached ack-required universe.
		$document = get_post( $document_id );
		if (
			! $document
			|| Content_Keys::document() !== get_post_type( $document )
			|| ! in_array( $document_id, array_map( 'intval', Acknowledgements::instance()->get_ack_required_document_ids() ), true )
		) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Document not found.', 'dantian-policy-management' ) . '</p></div>';
			return;
		}

		// F-S13-03 — the audience and the set built from it are kept across page
		// clicks while they are exact (Acknowledgements::report_set()); a click to
		// another page, or between "all" and "pending", slices the same set.
		$set = Acknowledgements::report_set(
			'policy_' . $document_id,
			'',
			function () use ( $document_id ): array {
				$audience_ids = Audience::get_target_user_ids( $document_id );
				if ( empty( $audience_ids ) ) {
					return array(
						'value'   => array( 'targeted' => false ),
						'expires' => null,
					);
				}
				$built                      = $this->policy_report_set( $document_id, $audience_ids );
				$built['value']['targeted'] = true;
				return $built;
			}
		);

		if ( ! is_array( $set ) || empty( $set['targeted'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This document has no target audience configured.', 'dantian-policy-management' ) . '</p></div>';
			return;
		}

		// F-S1-17 — `status=pending` is where the overview's "View pending" link
		// lands without JavaScript: the summary keeps the whole audience, the table
		// lists only the users who have not acknowledged.
		$pending_only = 'pending' === Request::get_key( 'status', array( 'pending' ) );

		// F-S16-02 — the figures come from sets over the whole audience; only the
		// page being printed is hydrated.
		$report             = $this->policy_report_page( $document_id, $set, $pending_only, Request::get_id( 'paged' ) );
		$acknowledged_count = $report['acknowledged'];
		$pending_count      = $report['pending'];
		// Floored to one decimal: 199 of 200 is 99.5%, never "100%" beside "1 Pending".
		$completion_rate    = Compliance_Rate::percent( (int) $acknowledged_count, (int) $report['total'] );
		$table_rows         = $report['rows'];
		// F-S2-01 — the Email column only for a viewer the shared identity predicate admits.
		$show_identity = Acknowledgements::current_user_sees_subject_identity();
		?>
		<div class="dpma-report-result dpma-report-panel">
			<div class="dpma-report-result-header">
				<div>
					<h2 class="dpma-u-m-0"><?php esc_html_e( 'Document Acknowledgement Report', 'dantian-policy-management' ); ?></h2>
					<p class="dpma-report-subtitle">
						<strong><?php echo esc_html( Visibility::instance()->title_for_viewer( $document_id ) ); ?></strong>
					</p>
				</div>
			</div>

			<div class="dpma-report-summary">
				<div class="dpma-kpi dpma-kpi--success">
					<div class="dpma-kpi__value"><?php echo esc_html( $acknowledged_count ); ?></div>
					<div class="dpma-kpi__label"><?php esc_html_e( 'Acknowledged', 'dantian-policy-management' ); ?></div>
				</div>
				<div class="dpma-kpi dpma-kpi--<?php echo esc_attr( self::pending_kpi_modifier( (int) $pending_count ) ); ?>">
					<div class="dpma-kpi__value"><?php echo esc_html( $pending_count ); ?></div>
					<div class="dpma-kpi__label"><?php esc_html_e( 'Pending', 'dantian-policy-management' ); ?></div>
				</div>
				<div class="dpma-kpi dpma-kpi--info">
					<div class="dpma-kpi__value"><?php echo esc_html( Compliance_Rate::format( $completion_rate ) ); ?></div>
					<div class="dpma-kpi__label"><?php esc_html_e( 'Completion Rate', 'dantian-policy-management' ); ?></div>
				</div>
			</div>

			<?php if ( $pending_only ) : ?>
				<p class="description">
					<?php esc_html_e( 'Showing only the users who have not acknowledged this document.', 'dantian-policy-management' ); ?>
					<a href="<?php echo esc_url( remove_query_arg( 'status' ) ); ?>"><?php esc_html_e( 'Show all users', 'dantian-policy-management' ); ?></a>
				</p>
			<?php endif; ?>

			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Document acknowledgement report', 'dantian-policy-management' ); ?>">
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'User', 'dantian-policy-management' ); ?></th>
						<?php if ( $show_identity ) : ?>
							<th scope="col"><?php esc_html_e( 'Email', 'dantian-policy-management' ); ?></th>
						<?php endif; ?>
						<th scope="col"><?php esc_html_e( 'Role', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Acknowledged At', 'dantian-policy-management' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Expires At', 'dantian-policy-management' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( $pending_only && empty( $table_rows ) ) : ?>
						<tr>
							<td colspan="<?php echo esc_attr( $show_identity ? '6' : '5' ); ?>"><?php esc_html_e( 'No pending acknowledgements.', 'dantian-policy-management' ); ?></td>
						</tr>
					<?php endif; ?>
					<?php foreach ( $table_rows as $item ) : ?>
						<tr>
							<td><?php echo esc_html( Acknowledgements::subject_label( $item['user'], $show_identity ) ); ?></td>
							<?php if ( $show_identity ) : ?>
								<td><?php echo esc_html( $item['user']->user_email ); ?></td>
							<?php endif; ?>
							<td><?php echo esc_html( self::role_labels( $item['user']->roles ) ); ?></td>
							<td>
								<?php if ( $item['acknowledged'] ) : ?>
									<span class="dpma-report-state--done">✓ <?php esc_html_e( 'Acknowledged', 'dantian-policy-management' ); ?></span>
								<?php else : ?>
									<span class="dpma-report-state--pending">✗ <?php esc_html_e( 'Pending', 'dantian-policy-management' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php echo esc_html( $item['ack_data'] ? Acknowledgements::format_acknowledged_at( $item['ack_data'], true ) : '—' ); ?>
							</td>
							<td>
								<?php if ( $item['ack_data'] && $item['ack_data']->expires_at ) : ?>
									<?php echo esc_html( Acknowledgements::format_expires_at( $item['ack_data'] ) ); ?>
								<?php else : ?>
									<span class="dpma-u-text-muted">—</span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
			<?php $this->render_report_pagination( $report['page'], $report['pages'], $report['first'], count( $table_rows ), $report['table_total'] ); ?>
		</div>
		<?php
	}

	/**
	 * Render campaign report with aggregate rollup across all campaign documents.
	 *
	 * @param int $campaign_id Campaign term ID.
	 */
	private function render_campaign_report( int $campaign_id ): void {
		$campaign = get_term( $campaign_id, Ack_Campaigns::TAXONOMY );
		if ( ! $campaign || is_wp_error( $campaign ) ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'Campaign not found.', 'dantian-policy-management' ) . '</p></div>';
			return;
		}

		$document_ids = Ack_Campaigns::get_campaign_document_ids( $campaign_id );

		if ( empty( $document_ids ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This campaign does not currently contain any published acknowledgement-required documents.', 'dantian-policy-management' ) . '</p></div>';
			return;
		}

		// F-S16-02 — the totals and each user's tally come from per-document sets
		// over the whole campaign; only the page being printed is hydrated.
		// F-S13-03 — the tally is kept across page clicks while it is exact, for
		// this list of documents (Acknowledgements::report_set()). S19-06 — the 'v2:'
		// prefix keeps an entry stored before the document lists were bounded from
		// being read as this shape.
		$tally                = Acknowledgements::report_set(
			'campaign_' . $campaign_id,
			'v2:' . implode( ',', array_map( 'intval', $document_ids ) ),
			fn(): array => $this->campaign_report_rows( $document_ids )
		);
		$total_required_pairs = $tally['required_pairs'];
		$total_acknowledged   = $tally['acknowledged'];
		$total_pending        = $tally['pending'];

		$window        = $this->report_page_window( count( $tally['rows'] ), Request::get_id( 'paged' ) );
		$page_user_ids = array_slice( array_keys( $tally['rows'] ), $window['first'], self::REPORT_ROWS_PER_PAGE );
		cache_users( $page_user_ids );

		// F-S2-04 — the Pending Documents column names each document under the title
		// the viewer may see, read once for the whole page.
		$pending_doc_ids = array();
		foreach ( $page_user_ids as $page_user_id ) {
			foreach ( array_slice( $tally['rows'][ $page_user_id ]['documents'], 0, self::CAMPAIGN_PENDING_TITLES ) as $pending_doc_id ) {
				$pending_doc_ids[ (int) $pending_doc_id ] = (int) $pending_doc_id;
			}
		}
		$pending_titles = self::viewer_titles( array_values( $pending_doc_ids ) );

		$rows_by_user = array();
		foreach ( $page_user_ids as $page_user_id ) {
			$user = get_userdata( $page_user_id );
			if ( ! $user ) {
				continue;
			}
			$titles = array();
			foreach ( array_slice( $tally['rows'][ $page_user_id ]['documents'], 0, self::CAMPAIGN_PENDING_TITLES ) as $pending_doc_id ) {
				if ( isset( $pending_titles[ (int) $pending_doc_id ] ) ) {
					$titles[] = $pending_titles[ (int) $pending_doc_id ]['title'];
				}
			}
			$rows_by_user[ $page_user_id ] = array(
				'user'      => $user,
				'required'  => $tally['rows'][ $page_user_id ]['required'],
				'acked'     => $tally['rows'][ $page_user_id ]['acked'],
				'pending'   => $tally['rows'][ $page_user_id ]['pending'],
				'documents' => $titles,
				// F-S13-04 — the column prints at most CAMPAIGN_PENDING_TITLES titles, so
				// the rest are counted rather than left unmentioned.
				'more'      => max( 0, (int) $tally['rows'][ $page_user_id ]['pending'] - count( $titles ) ),
			);
		}

		// Null when the campaign's documents require nobody: no data, never 0% or 100%.
		$completion_rate = Compliance_Rate::percent( $total_acknowledged, $total_required_pairs );

		// People owing at least one document. $total_pending above counts outstanding
		// document x user pairs, which is not the number of people a reminder reaches.
		$pending_users = self::count_pending_users( $tally['rows'] );

		// F-S2-01 — the Email column only for a viewer the shared identity predicate admits.
		$show_identity = Acknowledgements::current_user_sees_subject_identity();
		?>
		<div class="dpma-report-result dpma-report-panel">
			<h2 class="dpma-u-mt-0"><?php esc_html_e( 'Campaign Acknowledgement Report', 'dantian-policy-management' ); ?></h2>
			<p class="dpma-report-subtitle"><strong><?php echo esc_html( $campaign->name ); ?></strong></p>

			<div class="dpma-report-summary">
				<div class="dpma-kpi dpma-kpi--neutral">
					<div class="dpma-kpi__value"><?php echo esc_html( count( $document_ids ) ); ?></div>
					<div class="dpma-kpi__label"><?php esc_html_e( 'Documents', 'dantian-policy-management' ); ?></div>
				</div>
				<div class="dpma-kpi dpma-kpi--success">
					<div class="dpma-kpi__value"><?php echo esc_html( number_format_i18n( $total_acknowledged ) ); ?></div>
					<div class="dpma-kpi__label"><?php esc_html_e( 'Acknowledged', 'dantian-policy-management' ); ?></div>
				</div>
				<div class="dpma-kpi dpma-kpi--<?php echo esc_attr( self::pending_kpi_modifier( (int) $total_pending ) ); ?>">
					<div class="dpma-kpi__value"><?php echo esc_html( number_format_i18n( $total_pending ) ); ?></div>
					<div class="dpma-kpi__label"><?php esc_html_e( 'Pending', 'dantian-policy-management' ); ?></div>
				</div>
				<div class="dpma-kpi dpma-kpi--info">
					<?php if ( null === $completion_rate ) : ?>
						<div class="dpma-kpi__value"><span aria-hidden="true">&mdash;</span><span class="screen-reader-text"><?php esc_html_e( 'No data', 'dantian-policy-management' ); ?></span></div>
					<?php else : ?>
						<div class="dpma-kpi__value"><?php echo esc_html( Compliance_Rate::format( $completion_rate ) ); ?></div>
					<?php endif; ?>
					<div class="dpma-kpi__label"><?php esc_html_e( 'Completion Rate', 'dantian-policy-management' ); ?></div>
				</div>
			</div>

			<?php if ( null === $completion_rate ) : ?>
				<div class="notice notice-info inline"><p><?php esc_html_e( 'No one is required to acknowledge these documents, so there is no completion rate yet. Check each document\'s Target Audience and acknowledgement settings.', 'dantian-policy-management' ); ?></p></div>
			<?php endif; ?>

			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Campaign report', 'dantian-policy-management' ); ?>">
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'User', 'dantian-policy-management' ); ?></th>
						<?php if ( $show_identity ) : ?>
							<th><?php esc_html_e( 'Email', 'dantian-policy-management' ); ?></th>
						<?php endif; ?>
						<th><?php esc_html_e( 'Required', 'dantian-policy-management' ); ?></th>
						<th><?php esc_html_e( 'Acknowledged', 'dantian-policy-management' ); ?></th>
						<th><?php esc_html_e( 'Pending', 'dantian-policy-management' ); ?></th>
						<th><?php esc_html_e( 'Pending Documents', 'dantian-policy-management' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rows_by_user ) ) : ?>
						<tr>
							<td colspan="<?php echo esc_attr( $show_identity ? '6' : '5' ); ?>" class="dpma-table-empty-cell"><?php esc_html_e( 'No required acknowledgements found for this campaign.', 'dantian-policy-management' ); ?></td>
						</tr>
					<?php else : ?>
						<?php foreach ( $rows_by_user as $row ) : ?>
							<tr>
								<td><?php echo esc_html( Acknowledgements::subject_label( $row['user'], $show_identity ) ); ?></td>
								<?php if ( $show_identity ) : ?>
									<td><?php echo esc_html( $row['user']->user_email ); ?></td>
								<?php endif; ?>
								<td><?php echo esc_html( (string) $row['required'] ); ?></td>
								<td><?php echo esc_html( (string) $row['acked'] ); ?></td>
								<td><?php echo esc_html( (string) $row['pending'] ); ?></td>
								<td>
									<?php
									echo esc_html( implode( ', ', (array) $row['documents'] ) );
									if ( $row['more'] > 0 ) {
										echo ' ';
										echo esc_html(
											sprintf(
												/* translators: %d: number of further pending documents not listed */
												_n( 'and %d more', 'and %d more', $row['more'], 'dantian-policy-management' ),
												$row['more']
											)
										);
									}
									?>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			</div>
			<?php
			$this->render_report_pagination( $window['page'], $window['pages'], $window['first'], count( $rows_by_user ), count( $tally['rows'] ) );

			// F01-07 — the blast needs the manage capability. A view-only auditor
			// reaches this report (G12), so do not draw a control whose handler can only
			// answer "Permission denied".
			if ( $pending_users > 0 && current_user_can( 'dpma_manage_acknowledgements' ) ) :
				?>
				<?php
				/*
				 * A fully-formed sentence with the count already interpolated by _n(),
				 * built here rather than inline in the attribute so no stray markup
				 * whitespace lands in the message. The JS used to concatenate a
				 * `data-pending` count in front of the fragment "user(s) will
				 * receive…", which cannot be ordered correctly in every locale and
				 * forced an "(s)" plural (audit 2026-08-12, JS-B-12). `data-pending`
				 * itself is gone — nothing reads it now.
				 */
				$blast_confirm = sprintf(
					/* translators: %d: number of users who will receive the campaign reminder email. */
					_n(
						'%d user will receive a campaign reminder email. Proceed?',
						'%d users will receive a campaign reminder email. Proceed?',
						$pending_users,
						'dantian-policy-management'
					),
					$pending_users
				);

				if ( 'blast' !== Request::get_key( 'dpma_confirm', array( 'blast' ) ) ) :
					// F-S1-17 — a real form: without JavaScript it posts to
					// handle_campaign_blast_post(), which first asks for confirmation;
					// initCampaignBlast() intercepts the submit, confirms inline and
					// sends the same fields to the AJAX twin.
					?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-u-mt-16">
				<input type="hidden" name="action" value="dpma_campaign_blast">
				<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $campaign_id ); ?>">
				<input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( 'dpma_ack_admin' ) ); ?>">
				<button type="submit" class="button button-secondary" id="dpma-campaign-blast-btn"
					data-i18n-confirm="<?php echo esc_attr( $blast_confirm ); ?>"
					data-i18n-sending="<?php esc_attr_e( 'Sending…', 'dantian-policy-management' ); ?>"
					data-i18n-sent="<?php esc_attr_e( '✔ Sent', 'dantian-policy-management' ); ?>"
					data-i18n-error="<?php esc_attr_e( 'An error occurred.', 'dantian-policy-management' ); ?>">
					<?php
					printf(
						esc_html(
							/* translators: %d: number of users with pending acknowledgements */
							_n(
								'Send reminder to %d pending user',
								'Send reminders to %d pending users',
								$pending_users,
								'dantian-policy-management'
							)
						),
						absint( $pending_users )
					);
					?>
				</button>
				<span id="dpma-campaign-blast-result" class="dpma-u-ms-10"></span>
			</form>
					<?php
				else :
					// F-S1-17c — the confirm step of a no-JavaScript blast. Its button
					// has no #dpma-campaign-blast-btn, so initCampaignBlast() leaves it
					// to post natively; `confirmed=1` is what lets the handler send.
					?>
			<div class="notice notice-warning inline dpma-campaign-blast-confirm" id="dpma-campaign-blast-confirm">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<p><?php echo esc_html( $blast_confirm ); ?></p>
					<input type="hidden" name="action" value="dpma_campaign_blast">
					<input type="hidden" name="campaign_id" value="<?php echo esc_attr( (string) $campaign_id ); ?>">
					<input type="hidden" name="nonce" value="<?php echo esc_attr( wp_create_nonce( 'dpma_ack_admin' ) ); ?>">
					<input type="hidden" name="confirmed" value="1">
					<p>
						<button type="submit" class="button button-primary"><?php esc_html_e( 'Send reminders', 'dantian-policy-management' ); ?></button>
						<a class="button" href="<?php echo esc_url( $this->campaign_report_url( $campaign_id ) ); ?>"><?php esc_html_e( 'Cancel', 'dantian-policy-management' ); ?></a>
					</p>
				</form>
			</div>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render outstanding users report — auto-populated from dashboard widget link.
	 *
	 * Shows all users with at least one outstanding acknowledgement, with counts
	 * and a link to each user's individual report.
	 */
	private function render_outstanding_users_report(): void {
		// F-S16-01 — this screen prints a COUNT per user, so it reads the map of
		// user => owed document IDs (three set reads, no document x user matrix and
		// no per-document descriptors) and counts each entry.
		// F-S13-03 — the map is the whole library's, so it is kept across page
		// clicks while it is exact (Acknowledgements::report_set()), for this
		// ack-required universe.
		// S19-06 — the screen prints a count per user, so the set holds the count
		// (user => int), not the owed document IDs; the 'counts:' prefix keeps an entry
		// stored with the ID lists from being read as this shape.
		$acknowledgements     = Acknowledgements::instance();
		$outstanding_by_user  = (array) Acknowledgements::report_set(
			'outstanding',
			'counts:' . implode( ',', array_map( 'intval', $acknowledgements->get_ack_required_document_ids() ) ),
			static function () use ( $acknowledgements ): array {
				$built = $acknowledgements->get_outstanding_doc_ids_by_user_with_expiry();
				return array(
					'value'   => array_map( 'count', $built['map'] ),
					'expires' => $built['expires'],
				);
			}
		);
		$outstanding_user_ids = array_keys( $outstanding_by_user );

		// F-S16-02 — one page of rows; the headline count above the table is the
		// whole list.
		$window    = $this->report_page_window( count( $outstanding_user_ids ), Request::get_id( 'paged' ) );
		$page_rows = array_slice( $outstanding_user_ids, $window['first'], self::REPORT_ROWS_PER_PAGE );

		// PF-F12-6 — load the page's users (and their usermeta) in two queries so
		// the row loop's get_userdata() and ->roles reads are cache hits.
		if ( ! empty( $page_rows ) ) {
			cache_users( $page_rows );
		}

		$back_url = admin_url( 'admin.php?page=dpma-acknowledgements&tab=reports' );

		// F-S2-01 — the Email column only for a viewer the shared identity predicate admits.
		$show_identity = Acknowledgements::current_user_sees_subject_identity();
		?>
		<div class="dpma-reports-container dpma-u-mt-20">
			<div class="dpma-u-mb-15">
				<a href="<?php echo esc_url( $back_url ); ?>" class="button">&larr; <?php esc_html_e( 'Back to Reports', 'dantian-policy-management' ); ?></a>
			</div>

			<div class="dpma-report-result dpma-report-panel">
				<h2 class="dpma-u-mt-0"><?php esc_html_e( 'Users with Outstanding Acknowledgements', 'dantian-policy-management' ); ?></h2>
				<p class="description">
					<?php
					printf(
						esc_html(
							/* translators: %d: number of users with outstanding acknowledgements */
							_n(
								'%d user has outstanding acknowledgements.',
								'%d users have outstanding acknowledgements.',
								count( $outstanding_user_ids ),
								'dantian-policy-management'
							)
						),
						count( $outstanding_user_ids )
					);
					?>
				</p>

				<?php if ( empty( $outstanding_user_ids ) ) : ?>
					<div class="notice notice-success inline dpma-u-mt-15">
						<p><?php esc_html_e( 'All users are up to date — no outstanding acknowledgements found.', 'dantian-policy-management' ); ?></p>
					</div>
				<?php else : ?>
					<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Users with outstanding acknowledgements', 'dantian-policy-management' ); ?>">
					<table class="wp-list-table widefat fixed striped dpma-u-mt-15">
						<thead>
							<tr>
								<th scope="col"><?php esc_html_e( 'User', 'dantian-policy-management' ); ?></th>
								<?php if ( $show_identity ) : ?>
									<th scope="col"><?php esc_html_e( 'Email', 'dantian-policy-management' ); ?></th>
								<?php endif; ?>
								<th scope="col"><?php esc_html_e( 'Role', 'dantian-policy-management' ); ?></th>
								<th scope="col" class="dpma-u-w-120"><?php esc_html_e( 'Outstanding', 'dantian-policy-management' ); ?></th>
								<th scope="col" class="dpma-u-w-140"><?php esc_html_e( 'Actions', 'dantian-policy-management' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php
							foreach ( $page_rows as $user_id ) :
								$user = get_userdata( $user_id );
								if ( ! $user ) {
									continue;
								}
								$outstanding = (int) ( $outstanding_by_user[ $user_id ] ?? 0 );
								$report_url  = admin_url( 'admin.php?page=dpma-acknowledgements&tab=reports&report_type=user&user_id=' . $user_id );
								?>
								<tr>
									<td><strong><?php echo esc_html( Acknowledgements::subject_label( $user, $show_identity ) ); ?></strong></td>
									<?php if ( $show_identity ) : ?>
										<td><?php echo esc_html( $user->user_email ); ?></td>
									<?php endif; ?>
									<td><?php echo esc_html( self::role_labels( $user->roles ) ); ?></td>
									<td>
										<span class="dpma-outstanding-count">
											<?php echo esc_html( (string) $outstanding ); ?>
										</span>
									</td>
									<td>
										<a href="<?php echo esc_url( $report_url ); ?>" class="button button-small">
											<?php esc_html_e( 'View Report', 'dantian-policy-management' ); ?>
										</a>
									</td>
								</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
					</div>
					<?php $this->render_report_pagination( $window['page'], $window['pages'], $window['first'], count( $page_rows ), count( $outstanding_user_ids ) ); ?>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * AJAX handler to get pending users for a document
	 */
	public function ajax_get_pending_users(): void {
		check_ajax_referer( 'dpma_ack_admin', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		$document_id = isset( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;
		if ( ! $document_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid document ID.', 'dantian-policy-management' ) ) );
		}

		// PF-F05-1 — decide WHO is pending from IDs alone, then hydrate and render
		// only the requested page. The audience can be tens of thousands of users;
		// the modal shows PENDING_MODAL_PER_PAGE of them.
		//
		// S19-05 — the modal pages over one set, so a click to another page serves the
		// stored set while it is exact (Acknowledgements::report_set()) instead of
		// rebuilding the audience, the ordering and the valid set. The two cheap gates
		// stay live and outside the set: a document that is not actionable (or that a
		// client made up) stores nothing and answers at once, and one just unpublished
		// is refused on the next click. The send path (resolve_all_pending_user_ids())
		// never reads the stored set.
		$pending_ids = array();
		if ( $this->pending_gates_open( $document_id ) ) {
			$pending_ids = array_map(
				'intval',
				(array) Acknowledgements::report_set(
					'pending_' . $document_id,
					'',
					fn(): array => $this->pending_user_set( $document_id )
				)
			);
		}
		$total    = count( $pending_ids );
		$per_page = self::PENDING_MODAL_PER_PAGE;

		if ( 0 === $total ) {
			wp_send_json_success(
				array(
					'rows'     => array(),
					'total'    => 0,
					'page'     => 1,
					'pages'    => 1,
					'per_page' => $per_page,
					'summary'  => '',
					'proxy'    => false,
				)
			);
		}

		$pages = (int) ceil( $total / $per_page );
		$page  = isset( $_POST['page'] ) ? max( 1, absint( wp_unslash( $_POST['page'] ) ) ) : 1;
		$page  = min( $page, $pages );
		$first = ( $page - 1 ) * $per_page;

		// PERF-S1-07 — hydrate only this page: one user + usermeta prime for at most
		// PENDING_MODAL_PER_PAGE users, then each get_userdata() below is a cache hit.
		$page_ids = array_slice( $pending_ids, $first, $per_page );
		cache_users( $page_ids );

		// The response is data, not markup: ack-admin.js builds the table with
		// createElement()/textContent, so nothing here is ever parsed as HTML on the
		// client. Labels ship once in the dpma-ack-admin-config island. display_name is
		// stored entity-encoded (O&#039;Brien) and the client prints it as text, so it is
		// decoded here (Json_Text::plain) or the entities would show literally.
		$rows = array();
		foreach ( $page_ids as $pending_id ) {
			$pending_user = get_userdata( $pending_id );
			if ( $pending_user ) {
				$rows[] = array(
					'id'    => (int) $pending_user->ID,
					'name'  => Json_Text::plain( (string) $pending_user->display_name ),
					'email' => (string) $pending_user->user_email,
					'roles' => self::role_labels( $pending_user->roles ),
				);
			}
		}

		wp_send_json_success(
			array(
				'rows'     => $rows,
				'total'    => $total,
				'page'     => $page,
				'pages'    => $pages,
				'per_page' => $per_page,
				// Formatted here so number_format_i18n() and the translated sentence stay server-side.
				'summary'  => sprintf(
					/* translators: 1: first row number, 2: last row number, 3: total pending users */
					__( 'Showing %1$s–%2$s of %3$s', 'dantian-policy-management' ),
					number_format_i18n( $first + 1 ),
					number_format_i18n( $first + count( $rows ) ),
					number_format_i18n( $total )
				),
				'proxy'    => (bool) get_option( 'dpma_proxy_ack_enabled', false ),
			)
		);
	}

	/**
	 * Get the IDs of users who haven't acknowledged a document but should
	 *
	 * IDs only, in user_login order (the order the modal has always listed):
	 * deciding who is pending needs the document's valid set, not a hydrated WP_User
	 * per audience member (PF-F05-1, PERF-S1-07, F-S13-02). The caller hydrates just
	 * the page it shows.
	 *
	 * Always built fresh: this feeds the reminder-recipient AJAX, which must not act
	 * on a stored copy. The modal's page clicks read {@see pending_user_set()} through
	 * Acknowledgements::report_set() instead.
	 *
	 * @param int $document_id Document ID.
	 * @return int[] Pending user IDs.
	 */
	private function get_pending_user_ids( int $document_id ): array {
		if ( ! $this->pending_gates_open( $document_id ) ) {
			return array();
		}

		return $this->pending_user_set( $document_id )['value'];
	}

	/**
	 * Whether anyone can be pending on a document at all: the two cheap gates.
	 *
	 * @param int $document_id Document ID.
	 * @return bool
	 */
	private function pending_gates_open( int $document_id ): bool {
		$ack_required = get_post_meta( $document_id, 'dpma_ack_required', true );
		if ( ! $ack_required ) {
			return false;
		}

		// F-S2-01 — nobody is pending on a draft, private, scheduled, trashed,
		// retired or not-yet-effective document: the shared actionable rule the
		// obligation predicate and the write gate apply.
		return Document_Status::is_actionable( $document_id );
	}

	/**
	 * The users pending on a document, in user_login order, and when the set stops
	 * being exact by time alone.
	 *
	 * The audience, the ordering, the required step and the document's valid set,
	 * for a document that passed {@see pending_gates_open()}. The set is the same
	 * for every viewer (user IDs only), which is what lets report_set() keep it.
	 *
	 * @param int $document_id Document ID.
	 * @return array{value: int[], expires: string|null} The pending user IDs, and the earliest `expires_at`
	 *                                                  (UTC) among the valid acknowledgements it read.
	 */
	private function pending_user_set( int $document_id ): array {
		$acknowledgements = Acknowledgements::instance();
		$audience_ids     = Audience::get_target_user_ids( $document_id );
		if ( empty( $audience_ids ) ) {
			return array(
				'value'   => array(),
				'expires' => null,
			);
		}

		// One ID-only query: orders by user_login and drops IDs that no longer
		// exist, without building a WP_User per row. No total is read, so no
		// SQL_CALC_FOUND_ROWS over the audience IN list.
		$ordered_ids = array_map(
			'intval',
			get_users(
				array(
					'include'     => $audience_ids,
					'fields'      => 'ID',
					'count_total' => false,
				)
			)
		);

		// PERF-S1-07 — every ID here came out of the audience expansion, so each is
		// targeted by definition. Acknowledgements::get_required_user_ids() is the
		// canonical "who must acknowledge" step for an already-resolved audience: it
		// applies the dpma_user_must_acknowledge exemptions (only when something is
		// hooked) without re-reading every user's roles to re-prove membership. That
		// re-read is what forced cache_users() to hydrate the whole audience (user row
		// plus all usermeta) on every page click; the caller now hydrates only the
		// page it shows.
		$required = array_flip( $acknowledgements->get_required_user_ids( $document_id, $ordered_ids ) );

		// F-S13-02 — pending is the required audience less the document's valid
		// set: the valid-set read returns exactly the pairs
		// has_valid_acknowledgement() accepts, so this is the same set the per-user
		// predicate gave, read once and bounded by this document's ack rows rather
		// than by an audience-sized matrix. The earliest expiry among those pairs
		// bounds how long a stored copy may be served (report_set()).
		$read  = $acknowledgements->get_valid_ack_user_ids_by_doc_with_expiry( array( $document_id ) );
		$valid = $read['sets'][ $document_id ] ?? array();

		$pending = array();
		foreach ( $ordered_ids as $user_id ) {
			if ( isset( $required[ $user_id ] ) && ! isset( $valid[ $user_id ] ) ) {
				$pending[] = $user_id;
			}
		}

		return array(
			'value'   => $pending,
			'expires' => $read['expires'],
		);
	}

	/**
	 * The pending users a bulk "select all" stands for, less any the admin un-ticked.
	 *
	 * PF-F05-1 — the modal shows one page, so "select all" cannot be the checked
	 * boxes in the DOM. The client sends `all_pending` (plus the IDs it un-ticked)
	 * and the server resolves the set here. The result is still only a candidate
	 * list: reminder_recipients_owed() re-validates every ID against current state.
	 *
	 * @param int   $document_id Document ID.
	 * @param int[] $excluded    User IDs the admin un-ticked.
	 * @return int[] Candidate user IDs, in the modal's order.
	 */
	private function resolve_all_pending_user_ids( int $document_id, array $excluded ): array {
		return array_values( array_diff( $this->get_pending_user_ids( $document_id ), array_map( 'intval', $excluded ) ) );
	}

	/**
	 * AJAX handler to send reminder email
	 */
	public function ajax_send_reminder(): void {
		check_ajax_referer( 'dpma_ack_admin', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		$user_id     = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$document_id = isset( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;

		if ( ! $user_id || ! $document_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters.', 'dantian-policy-management' ) ) );
		}

		$user = get_userdata( $user_id );
		$post = get_post( $document_id );

		if ( ! $user || ! $post ) {
			wp_send_json_error( array( 'message' => __( 'User or document not found.', 'dantian-policy-management' ) ) );
		}

		// F01-01 / WPORG-H12 — a named admin chasing one person is still bound by
		// the audience: this endpoint used to email ANY user about ANY post. The
		// opt-out is ignored on purpose (B-L4); whether the user is required to
		// acknowledge, and has not, is not.
		if ( empty( Bulk_Reminder_Queue::reminder_recipients_owed( array( $user_id ), $document_id, false ) ) ) {
			wp_send_json_error( array( 'message' => __( 'This user is not required to acknowledge this document, or already has.', 'dantian-policy-management' ) ) );
		}

		// F01-02 — a single send counts against the same per-document daily cap
		// as the bulk endpoint, or the cap is a speed bump for a loop of one-user
		// requests.
		$now = time();
		if ( ! self::claim_reminder_allowance( $document_id, 1, $now ) ) {
			wp_send_json_error( array( 'message' => self::daily_cap_reached_message() ) );
		}

		// Delegate to the Email class for consistent HTML rendering.
		$email = \Dpma\Email::instance();
		$sent  = $email->send_admin_reminder( $user_id, $document_id );

		if ( $sent ) {
			wp_send_json_success( array( 'message' => __( 'Reminder sent successfully.', 'dantian-policy-management' ) ) );
		} else {
			// F-S2-02 — nothing went out, so the unit reserved above is given back, as the
			// bulk path does for its failed sends.
			self::release_reminder_allowance( $document_id, 1, $now );
			wp_send_json_error( array( 'message' => __( 'Failed to send email.', 'dantian-policy-management' ) ) );
		}
	}



	/**
	 * AJAX handler to send bulk reminders
	 *
	 * The JavaScript path of the bulk modal and of the Compliance Overview's
	 * per-row "Send reminder" button. The work is send_reminders(), shared with
	 * the no-JS admin-post handler (F-S4-06).
	 */
	public function ajax_send_bulk_reminders(): void {
		check_ajax_referer( 'dpma_ack_admin', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		$user_ids    = isset( $_POST['user_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['user_ids'] ) ) : array();
		$document_id = isset( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;

		// PF-F05-1 — "select all" in the paged modal: the server resolves the whole
		// pending set (less the IDs the admin un-ticked) instead of trusting a
		// client list that can only hold one page.
		$all_pending = ! empty( $_POST['all_pending'] );
		$excluded    = isset( $_POST['excluded_user_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['excluded_user_ids'] ) ) : array();

		$result = $this->send_reminders( $document_id, $user_ids, $all_pending, $excluded );

		if ( $result['success'] ) {
			wp_send_json_success( $result['data'] );
		}
		wp_send_json_error( $result['data'] );
	}

	/**
	 * Admin-post handler — a Compliance Overview "Send reminder" submitted without JavaScript (F-S4-06).
	 *
	 * Same nonce, capability and work as ajax_send_bulk_reminders(): one recipient
	 * filter, one daily-cap reservation, one send. A reminder is a write but not a
	 * destructive one, so there is no confirm step. The outcome goes back to the
	 * Overview as a one-shot code with its counts ({@see Redirect_Notice}), which
	 * {@see self::restore_overview_reminder_notice()} turns into the same sentence
	 * the AJAX path answers with.
	 */
	public function handle_send_reminder_post(): void {
		check_admin_referer( 'dpma_ack_admin', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'dantian-policy-management' ), 403 );
		}

		$user_ids    = isset( $_POST['user_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['user_ids'] ) ) : array();
		$document_id = isset( $_POST['document_id'] ) && is_scalar( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;

		$result = $this->send_reminders( $document_id, $user_ids, false, array() );

		Redirect_Notice::queue(
			self::OVERVIEW_REMINDER_NOTICE_SCREEN,
			$result['code'],
			array_intersect_key( $result['data'], array_flip( self::REMINDER_COUNT_KEYS ) )
		);

		// Back to the tab that holds the reminder buttons (D0099).
		wp_safe_redirect( Compliance_Overview::tab_url( Compliance_Overview::TAB_EXPIRING ) );
		exit;
	}

	/**
	 * Re-add the reminder outcome the admin-post handler left for the Overview, once.
	 *
	 * Reads and removes the waiting notice, so a reload shows nothing. A code
	 * outside the allow-list prints nothing. Call it immediately before the
	 * Overview prints `settings_errors( 'dpma-overview' )`.
	 *
	 * @return void
	 */
	public static function restore_overview_reminder_notice(): void {
		$notice = Redirect_Notice::take( self::OVERVIEW_REMINDER_NOTICE_SCREEN );
		if ( null === $notice || ! in_array( $notice['code'], self::REMINDER_OUTCOME_CODES, true ) ) {
			return;
		}

		$counts = array();
		foreach ( self::REMINDER_COUNT_KEYS as $key ) {
			$counts[ $key ] = absint( $notice['args'][ $key ] ?? 0 );
		}

		$success = in_array( $notice['code'], array( 'sent', 'queued' ), true );
		add_settings_error(
			'dpma-overview',
			'dpma_send_reminder',
			esc_html( self::reminder_outcome_message( $notice['code'], $counts ) ),
			$success ? 'success' : 'error'
		);
	}

	/**
	 * The sentence for a reminder outcome — one wording for the AJAX reply and the no-JS notice.
	 *
	 * @param string            $code   One of REMINDER_OUTCOME_CODES.
	 * @param array<string,int> $counts sent_count, failed_count, skipped_count, queued_count.
	 * @return string
	 */
	private static function reminder_outcome_message( string $code, array $counts ): string {
		$sent_count    = (int) ( $counts['sent_count'] ?? 0 );
		$failed_count  = (int) ( $counts['failed_count'] ?? 0 );
		$skipped_count = (int) ( $counts['skipped_count'] ?? 0 );
		$queued_count  = (int) ( $counts['queued_count'] ?? 0 );

		switch ( $code ) {
			case 'invalid':
				return __( 'Invalid parameters.', 'dantian-policy-management' );
			case 'not_found':
				return __( 'Document not found.', 'dantian-policy-management' );
			case 'none_owed':
				return __( 'None of the selected users need a reminder: they have already acknowledged, opted out of reminders, or are not required to acknowledge this document.', 'dantian-policy-management' );
			case 'cap_reached':
				return self::daily_cap_reached_message();
			case 'queue_failed':
				return __( 'The reminders could not be queued. Nothing was sent; please try again.', 'dantian-policy-management' );
			case 'queued':
				return sprintf(
					/* translators: %d: number of recipients queued */
					_n(
						'Queued a reminder for %d user. It will be sent in the background within a few minutes.',
						'Queued reminders for %d users. They will be sent in the background within a few minutes.',
						$queued_count,
						'dantian-policy-management'
					),
					$queued_count
				);
		}

		// 'sent' and 'failed': the batch result.
		if ( $failed_count > 0 ) {
			// F-S2-06 — two counts, so two plural forms: each clause agrees with its own
			// number, and the sentence that joins them is one translatable template.
			$sent_clause   = sprintf(
				/* translators: %s: number of reminder emails sent */
				_n( 'Sent %s reminder', 'Sent %s reminders', $sent_count, 'dantian-policy-management' ),
				number_format_i18n( $sent_count )
			);
			$failed_clause = sprintf(
				/* translators: %s: number of reminder emails that failed to send */
				_n( '%s failed', '%s failed', $failed_count, 'dantian-policy-management' ),
				number_format_i18n( $failed_count )
			);
			$message       = sprintf(
				/* translators: 1: the "Sent N reminders" clause, 2: the "N failed" clause */
				__( '%1$s; %2$s.', 'dantian-policy-management' ),
				$sent_clause,
				$failed_clause
			);
		} else {
			$message = sprintf(
				/* translators: %d: number of reminder emails sent */
				_n( 'Sent %d reminder.', 'Sent %d reminders.', $sent_count, 'dantian-policy-management' ),
				$sent_count
			);
		}

		if ( $skipped_count > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %d: number of selected users who were left out */
				_n(
					'%d selected user was skipped: already acknowledged, opted out of reminders, or not required to acknowledge.',
					'%d selected users were skipped: already acknowledged, opted out of reminders, or not required to acknowledge.',
					$skipped_count,
					'dantian-policy-management'
				),
				$skipped_count
			);
		}

		return $message;
	}

	/**
	 * A reminder outcome: the shape send_reminders() returns.
	 *
	 * @param bool              $success Whether the request succeeded.
	 * @param string            $code    One of REMINDER_OUTCOME_CODES.
	 * @param array<string,int> $counts  Counts to report (and to word the message from).
	 * @return array{success:bool,code:string,data:array<string,mixed>}
	 */
	private static function reminder_outcome( bool $success, string $code, array $counts = array() ): array {
		return array(
			'success' => $success,
			'code'    => $code,
			'data'    => array_merge( array( 'message' => self::reminder_outcome_message( $code, $counts ) ), $counts ),
		);
	}

	/**
	 * The candidates a reminder is still owed to — the one recipient filter behind
	 * every path that stores, queues or sends a bulk reminder.
	 *
	 * F01-01 — the same recipient filter on both sides of the inline threshold.
	 * What follows (the cap, the queue, the send) only ever sees people who are
	 * still owed a reminder; the queue's drain checks again because state can
	 * change between the click and the send.
	 *
	 * F-S16-03 — except a "select all" past the threshold. Its candidates came
	 * from the server's own pending resolution (required and not valid), and a
	 * batch that is only going to be queued is re-checked, user by user, by the
	 * drain. The full filter would hydrate every one of them (user row, usermeta
	 * and acknowledgement row) just to count them for the cap, before a request
	 * the cap may refuse. So opt-outs are dropped with one ID-only query, and the
	 * full filter runs only when what is left is small enough to send inline.
	 * The queued count can then include someone the drain later skips (it says
	 * "queued", not "sent"). An explicit client list keeps the full filter: nothing
	 * vouches for those IDs.
	 *
	 * F-S2-01 — the schedule endpoint shares this, so a hand-built POST cannot
	 * store (and count against the daily cap) IDs nobody is owed a reminder for.
	 *
	 * @param int        $document_id Document ID.
	 * @param array<int> $user_ids    Candidate user IDs.
	 * @param bool       $all_pending Whether the candidates are the server's own pending resolution.
	 * @param int        $inline_max  The inline-send threshold (`dpma_bulk_reminder_inline_max`).
	 * @return array<int> The candidates still owed a reminder.
	 */
	private function filter_reminder_recipients( int $document_id, array $user_ids, bool $all_pending, int $inline_max ): array {
		if ( $all_pending && count( $user_ids ) > $inline_max ) {
			$user_ids = Bulk_Reminder_Queue::without_opted_out( $user_ids );
			if ( count( $user_ids ) <= $inline_max ) {
				$user_ids = Bulk_Reminder_Queue::reminder_recipients_owed( $user_ids, $document_id );
			}
			return $user_ids;
		}

		return Bulk_Reminder_Queue::reminder_recipients_owed( $user_ids, $document_id );
	}

	/**
	 * Send reminders for one document — the one implementation behind every manual send path.
	 *
	 * Shared by ajax_send_bulk_reminders() (bulk modal, Overview button with
	 * JavaScript) and handle_send_reminder_post() (Overview button without it).
	 * The caller has already checked the nonce and the manage capability.
	 *
	 * @param int        $document_id Document ID.
	 * @param array<int> $user_ids    Requested recipients (ignored when $all_pending).
	 * @param bool       $all_pending Resolve every pending user server-side.
	 * @param array<int> $excluded    With $all_pending: IDs the admin un-ticked.
	 * @return array{success:bool,code:string,data:array<string,mixed>} Outcome; `data['message']` is always set.
	 */
	private function send_reminders( int $document_id, array $user_ids, bool $all_pending, array $excluded ): array {
		if ( ( empty( $user_ids ) && ! $all_pending ) || ! $document_id ) {
			return self::reminder_outcome( false, 'invalid' );
		}

		$post = get_post( $document_id );
		if ( ! $post ) {
			return self::reminder_outcome( false, 'not_found' );
		}

		if ( $all_pending ) {
			$user_ids = $this->resolve_all_pending_user_ids( $document_id, $excluded );
		}

		// The inline threshold, read once: it also decides how far the recipient filter
		// needs to go (see filter_reminder_recipients()) and where the send is queued.
		$inline_max = max( 1, (int) apply_filters( 'dpma_bulk_reminder_inline_max', 25 ) );

		$requested_count = count( array_unique( $user_ids ) );
		$user_ids        = $this->filter_reminder_recipients( $document_id, $user_ids, $all_pending, $inline_max );
		$skipped_count   = $requested_count - count( $user_ids );

		if ( empty( $user_ids ) ) {
			return self::reminder_outcome( false, 'none_owed' );
		}

		// S3-4: per-document daily cap on bulk reminder sends. Prevents a compromised
		// or misbehaving admin from blasting hundreds of emails per button click.
		//
		// F01-02 — the cap is per document per day across EVERY reminder endpoint
		// (see claim_reminder_allowance()); the single-send and schedule endpoints
		// share this counter, so splitting a blast across them no longer escapes it.
		//
		// F-S2-02 — reserved here, atomically, for both branches below. The inline
		// branch used to read the counter, send, then write "read value + sent" —
		// a stale base that let a concurrent click's reservation be overwritten.
		$now = time();
		if ( ! self::claim_reminder_allowance( $document_id, count( $user_ids ), $now ) ) {
			return self::reminder_outcome( false, 'cap_reached' );
		}

		// F3-10 — hand anything beyond a handful to the cron drain instead of
		// sending it inline.
		//
		// The daily cap permits 500 sends per document and nothing bounded a
		// SINGLE request below it. With remote SMTP each send is an external
		// round-trip, so a 500-recipient click blows max_execution_time on a
		// normal host — and the failure was silent and lossy: the loop died
		// mid-way, the remainder was dropped with no record of where it
		// stopped, and because the cap counter was only written AFTER the loop,
		// the sends that did happen were never counted against the cap either.
		//
		// Threshold rather than always-queue, deliberately. overview.js reuses
		// this same endpoint for a SINGLE-user send and reports "Reminder sent
		// ✓" on a delivered send; queueing that would make the button assert
		// something that has not happened yet. Small batches stay synchronous
		// and honest, large ones stop being a request-timeout hazard. Honesty
		// holds on both outcomes: a queued response carries `queued_count` (the
		// clients say "queued", not "sent"), and a synchronous batch in which
		// nothing was delivered is answered with an error below, never `success`.
		if ( count( $user_ids ) > $inline_max ) {
			// The allowance was reserved above, before enqueueing. Advancing it
			// after the send is what let two rapid clicks both pass the cap
			// check, and what lost the count on a timeout.
			//
			// F-S20-01 — the queue can refuse the job (a failed index write). Then
			// nothing will be sent, so the allowance goes back and the user is told.
			if ( ! Bulk_Reminder_Queue::enqueue(
				array(
					'document_id' => $document_id,
					'user_ids'    => array_values( $user_ids ),
				)
			) ) {
				self::release_reminder_allowance( $document_id, count( $user_ids ), $now );
				return self::reminder_outcome( false, 'queue_failed' );
			}

			return self::reminder_outcome(
				true,
				'queued',
				array(
					'sent_count'   => 0,
					'queued_count' => count( $user_ids ),
				)
			);
		}

		// Delegate to the Email class for consistent HTML rendering.
		$email = \Dpma\Email::instance();

		$sent_count   = 0;
		$failed_count = 0;

		foreach ( $user_ids as $user_id ) {
			$sent = $email->send_admin_reminder( $user_id, $document_id );

			if ( $sent ) {
				++$sent_count;
			} else {
				++$failed_count;
			}
		}

		// The reservation covered every recipient; give back what was not sent.
		self::release_reminder_allowance( $document_id, $failed_count, $now );

		$counts = array(
			'sent_count'    => $sent_count,
			'failed_count'  => $failed_count,
			'skipped_count' => $skipped_count,
		);

		// F-S3-01 — `success` means "delivered", not "request handled". A batch in
		// which every send failed is an error, so neither the Overview button nor
		// the bulk modal reports a follow-up that never happened. A partial result
		// (some sent, some failed) stays a success and says so in the message.
		if ( 0 === $sent_count && $failed_count > 0 ) {
			return self::reminder_outcome( false, 'failed', $counts );
		}

		return self::reminder_outcome( true, 'sent', $counts );
	}

	/**
	 * AJAX handler — send a campaign reminder blast to all pending users.
	 *
	 * The JavaScript path of the campaign report's blast form. The work is
	 * run_campaign_blast(), shared with the no-JS admin-post handler.
	 */
	public function ajax_campaign_blast(): void {
		check_ajax_referer( 'dpma_ack_admin', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		$campaign_id = isset( $_POST['campaign_id'] ) ? absint( wp_unslash( $_POST['campaign_id'] ) ) : 0;
		$result      = $this->run_campaign_blast( $campaign_id );

		if ( $result['success'] ) {
			wp_send_json_success( $result['data'] );
		}
		wp_send_json_error( $result['data'] );
	}

	/**
	 * Admin-post handler — the campaign blast form submitted without JavaScript (F-S1-17).
	 *
	 * Same nonce, capability and work as ajax_campaign_blast(); the outcome comes
	 * back to the campaign report as an admin notice, kept as server state for the
	 * signed-in user ({@see Redirect_Notice}) and restored by render_page() before it
	 * prints the screen's notices.
	 *
	 * F-S1-17c — the report's own button posts without `confirmed=1`, so a first
	 * click sends nothing: it returns to the report with `dpma_confirm=blast`,
	 * which draws the confirm step. Only that step's post (carrying
	 * `confirmed=1`) reaches run_campaign_blast().
	 */
	public function handle_campaign_blast_post(): void {
		check_admin_referer( 'dpma_ack_admin', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'dantian-policy-management' ), 403 );
		}

		$campaign_id = isset( $_POST['campaign_id'] ) && is_scalar( $_POST['campaign_id'] ) ? absint( wp_unslash( $_POST['campaign_id'] ) ) : 0;
		$confirmed   = isset( $_POST['confirmed'] ) && is_scalar( $_POST['confirmed'] ) && '1' === sanitize_key( wp_unslash( (string) $_POST['confirmed'] ) );

		if ( ! $confirmed ) {
			wp_safe_redirect( add_query_arg( 'dpma_confirm', 'blast', $this->campaign_report_url( $campaign_id ) ) . '#dpma-campaign-blast-confirm' );
			exit;
		}

		$result = $this->run_campaign_blast( $campaign_id );

		// The notice is kept for the report screen as one-shot server state: the entry
		// is {setting, code, message, type}, the shape add_settings_error() takes.
		Redirect_Notice::queue(
			self::BLAST_NOTICE_SCREEN,
			'settings_errors',
			array(
				'errors' => array(
					array(
						'setting' => 'dpma_campaign_blast',
						'code'    => 'dpma_campaign_blast',
						'message' => (string) $result['data']['message'],
						'type'    => $result['success'] ? 'success' : 'error',
					),
				),
			)
		);

		wp_safe_redirect( $this->campaign_report_url( $campaign_id ) );
		exit;
	}

	/**
	 * Re-add the campaign blast notice the admin-post handler left for the report, once.
	 *
	 * Reads and removes the waiting notice, so a reload shows nothing. Call it
	 * immediately before `settings_errors()` on the campaign report only.
	 *
	 * @return void
	 */
	private function restore_blast_notice(): void {
		$notice = Redirect_Notice::take( self::BLAST_NOTICE_SCREEN );
		if ( null === $notice || ! is_array( $notice['args']['errors'] ?? null ) ) {
			return;
		}

		foreach ( $notice['args']['errors'] as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}
			$type = (string) ( $error['type'] ?? 'error' );
			// Core prints a settings error's message as HTML, so only markup that
			// is safe in post content survives the round trip.
			add_settings_error(
				sanitize_key( (string) ( $error['setting'] ?? '' ) ),
				sanitize_key( (string) ( $error['code'] ?? '' ) ),
				wp_kses_post( (string) ( $error['message'] ?? '' ) ),
				in_array( $type, array( 'error', 'success', 'warning', 'info', 'updated' ), true ) ? $type : 'error'
			);
		}
	}

	/**
	 * The campaign report screen for one campaign.
	 *
	 * @param int $campaign_id Campaign term ID.
	 * @return string Unescaped admin URL; escape at output.
	 */
	private function campaign_report_url( int $campaign_id ): string {
		return add_query_arg(
			array(
				'page'        => 'dpma-acknowledgements',
				'tab'         => 'reports',
				'report_type' => 'campaign',
				'campaign_id' => $campaign_id,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Send a campaign reminder blast to all pending users.
	 *
	 * Resolves every user in the campaign's document audiences who still has
	 * at least one outstanding acknowledgement, then fires a consolidated
	 * reminder email per user listing their pending documents. The one
	 * implementation behind both the AJAX and the admin-post entry points; the
	 * caller has already checked the nonce and the manage capability.
	 *
	 * S38-02 — who owes something comes from the set read model, whatever the
	 * audience. Pairs are judged only for the people this request mails: past the
	 * inline threshold the IDs are queued and the drain judges them a batch at a time.
	 *
	 * @param int $campaign_id Campaign term ID.
	 * @return array{success:bool,data:array<string,mixed>} Outcome; `data['message']` is always set.
	 */
	private function run_campaign_blast( int $campaign_id ): array {
		if ( ! $campaign_id ) {
			return array(
				'success' => false,
				'data'    => array( 'message' => __( 'Invalid campaign.', 'dantian-policy-management' ) ),
			);
		}

		$campaign = get_term( $campaign_id, Ack_Campaigns::TAXONOMY );
		if ( ! $campaign || is_wp_error( $campaign ) ) {
			return array(
				'success' => false,
				'data'    => array( 'message' => __( 'Campaign not found.', 'dantian-policy-management' ) ),
			);
		}

		// S3-4: per-campaign daily blast cap. One blast per day prevents email reputation damage.
		//
		// F-S2-04 — claimed atomically here, at the guard. It used to be read here
		// and written much further down from that stale read, so two concurrent
		// blasts both passed. Every "nothing to send" return below gives the
		// allowance back, so a blast that sends nothing still does not burn the
		// day's single allowance (F3-02).
		$now = time();
		if ( ! self::claim_blast_allowance( $campaign_id, $now ) ) {
			return array(
				'success' => false,
				'data'    => array(
					'message' => __( 'This campaign has already been blasted today. Wait until tomorrow to send again.', 'dantian-policy-management' ),
				),
			);
		}

		$document_ids = Ack_Campaigns::get_campaign_document_ids( $campaign_id );
		if ( empty( $document_ids ) ) {
			self::release_blast_allowance( $campaign_id, $now );
			return array(
				'success' => false,
				'data'    => array( 'message' => __( 'Campaign contains no published documents.', 'dantian-policy-management' ) ),
			);
		}

		$document_ids = array_map( 'intval', (array) $document_ids );
		$owed         = Acknowledgements::instance()->get_outstanding_user_ids_for_documents( $document_ids );

		if ( empty( $owed ) ) {
			self::release_blast_allowance( $campaign_id, $now );
			return self::blast_sent_nothing( 0 );
		}

		// F01-08 — people who opted out of reminder emails are not sent one, so they
		// must not be counted as sent either. The mailer skips them silently (its
		// return type is void), and this handler used to count every pending user,
		// so "Campaign reminders sent to N users" overstated what went out.
		$recipients      = Bulk_Reminder_Queue::without_opted_out( $owed );
		$opted_out_count = count( $owed ) - count( $recipients );

		if ( empty( $recipients ) ) {
			self::release_blast_allowance( $campaign_id, $now );
			return self::blast_sent_nothing( $opted_out_count );
		}

		// BL-F3-10 — bound the number of sends one request makes. A campaign can
		// span the whole audience, and one consolidated email per person is an
		// external round-trip each with remote SMTP, so an unbounded loop here
		// blows max_execution_time and drops the remainder with no record of where
		// it stopped. Past the same inline threshold the bulk reminders use, the
		// recipients are handed to the cron drain (DECISIONS 2026-07-17), which
		// sends them in bounded batches and re-checks each person first.
		$inline_max = max( 1, (int) apply_filters( 'dpma_bulk_reminder_inline_max', 25 ) );

		if ( count( $recipients ) > $inline_max ) {
			$queued = count( $recipients );

			// F-S20-01 — a refused job is neither queued nor reported as queued: the
			// day's blast allowance goes back and the admin can try again.
			if ( ! Bulk_Reminder_Queue::enqueue(
				array(
					'campaign_id' => $campaign_id,
					'user_ids'    => $recipients,
				)
			) ) {
				self::release_blast_allowance( $campaign_id, $now );
				return array(
					'success' => false,
					'data'    => array( 'message' => __( 'The reminders could not be queued. Nothing was sent; please try again.', 'dantian-policy-management' ) ),
				);
			}

			return array(
				'success' => true,
				'data'    => array(
					'message'         => sprintf(
						/* translators: %d: number of users whose campaign reminder was queued */
						_n(
							'Campaign reminder queued for %d user. It will be sent in the background within a few minutes.',
							'Campaign reminders queued for %d users. They will be sent in the background within a few minutes.',
							$queued,
							'dantian-policy-management'
						),
						$queued
					) . self::opted_out_notice( $opted_out_count, true ),
					'sent_count'      => 0,
					'queued_count'    => $queued,
					'opted_out_count' => $opted_out_count,
				),
			);
		}

		// F3-08/F3-10 — one SELECT for the cross-product of the few people left, so the
		// predicate calls inside the collector are cache hits. The stored opt-out is
		// read again here, as the mailer reads it, because this is what goes out.
		$pending_by_user = Bulk_Reminder_Queue::collect_campaign_pending(
			$document_ids,
			array_fill_keys( $document_ids, $recipients ),
			$campaign->name
		);

		[ $pending_by_user, $also_opted_out ] = Bulk_Reminder_Queue::split_opted_out( $pending_by_user );
		$opted_out_count                     += $also_opted_out;

		if ( empty( $pending_by_user ) ) {
			self::release_blast_allowance( $campaign_id, $now );
			return self::blast_sent_nothing( $opted_out_count );
		}

		$sent_count = Bulk_Reminder_Queue::send_campaign_reminders( $campaign_id, $pending_by_user );

		return array(
			'success' => true,
			'data'    => array(
				'message'         => sprintf(
					/* translators: %d: number of users emailed */
					_n(
						'Campaign reminder sent to %d user.',
						'Campaign reminders sent to %d users.',
						$sent_count,
						'dantian-policy-management'
					),
					$sent_count
				) . self::opted_out_notice( $opted_out_count, true ),
				'sent_count'      => $sent_count,
				'opted_out_count' => $opted_out_count,
			),
		);
	}

	/**
	 * The result of a campaign blast that found nobody to mail.
	 *
	 * @param int $opted_out Number of users left out because they opted out.
	 * @return array{success:bool,data:array<string,mixed>} Outcome; `data['message']` is always set.
	 */
	private static function blast_sent_nothing( int $opted_out ): array {
		if ( $opted_out <= 0 ) {
			return array(
				'success' => true,
				'data'    => array(
					'message'    => __( 'All campaign documents are acknowledged — no reminders needed.', 'dantian-policy-management' ),
					'sent_count' => 0,
				),
			);
		}

		return array(
			'success' => true,
			'data'    => array(
				'message'         => self::opted_out_notice( $opted_out, false ),
				'sent_count'      => 0,
				'opted_out_count' => $opted_out,
			),
		);
	}

	/**
	 * The sentence appended to a campaign-blast result when people were skipped.
	 *
	 * @param int  $opted_out Number of users left out because they opted out.
	 * @param bool $appended  True when this follows another sentence (adds a leading space).
	 * @return string '' when nobody was skipped.
	 */
	private static function opted_out_notice( int $opted_out, bool $appended ): string {
		if ( $opted_out <= 0 ) {
			return $appended ? '' : __( 'No reminders were sent.', 'dantian-policy-management' );
		}

		$text = sprintf(
			/* translators: %d: number of users who opted out of reminder emails */
			_n(
				'%d pending user opted out of reminder emails and was skipped.',
				'%d pending users opted out of reminder emails and were skipped.',
				$opted_out,
				'dantian-policy-management'
			),
			$opted_out
		);

		return $appended ? ' ' . $text : __( 'No reminders were sent.', 'dantian-policy-management' ) . ' ' . $text;
	}

	/**
	 * The per-document daily cap on reminder sends.
	 *
	 * @return int
	 */
	private static function reminder_daily_cap(): int {
		return (int) apply_filters( 'dpma_bulk_reminder_daily_cap', 500 );
	}

	/**
	 * Transient key of a document's reminder counter for the UTC day of a timestamp.
	 *
	 * @param int $document_id Document ID.
	 * @param int $timestamp   Unix time the reminders are sent.
	 * @return string
	 */
	private static function reminder_cap_key( int $document_id, int $timestamp ): string {
		return 'dpma_bulk_reminder_cap_' . $document_id . '_' . gmdate( 'Ymd', $timestamp );
	}

	/**
	 * Message shown when a document's daily reminder cap is used up.
	 *
	 * @return string
	 */
	private static function daily_cap_reached_message(): string {
		return sprintf(
			/* translators: %d: daily cap number */
			__( 'Daily bulk reminder cap of %d reached for this document. Try again tomorrow or narrow your recipient list.', 'dantian-policy-management' ),
			self::reminder_daily_cap()
		);
	}

	/**
	 * Reserve room under a document's daily reminder cap for a later send.
	 *
	 * S3-4 / F01-02 — the cap exists so a compromised or misbehaving admin cannot
	 * blast hundreds of emails at one document, so it has to sit on every endpoint
	 * that can send: it was read and written only by the bulk one. The reservation
	 * is made for the day the mail goes out, and lives long enough to still be
	 * counted on that day.
	 *
	 * F-S2-02 — an atomic Dpma\Atomic reservation: the read-check-write runs under
	 * the counter's mutex, so two concurrent requests cannot both pass the cap
	 * from the same stale count.
	 *
	 * @param int $document_id Document ID.
	 * @param int $count       Number of recipients.
	 * @param int $timestamp   Unix time the reminders are sent.
	 * @return bool False when the reservation would exceed the cap (nothing is reserved).
	 */
	private static function claim_reminder_allowance( int $document_id, int $count, int $timestamp ): bool {
		return \Dpma\Atomic::reserve(
			self::reminder_cap_key( $document_id, $timestamp ),
			$count,
			self::reminder_daily_cap(),
			max( DAY_IN_SECONDS, $timestamp - time() + DAY_IN_SECONDS )
		);
	}

	/**
	 * Transient key of a campaign's blast counter for the UTC day of a timestamp.
	 *
	 * @param int $campaign_id Campaign term ID.
	 * @param int $timestamp   Unix time of the blast.
	 * @return string
	 */
	private static function blast_cap_key( int $campaign_id, int $timestamp ): string {
		return 'dpma_campaign_blast_' . $campaign_id . '_' . gmdate( 'Ymd', $timestamp );
	}

	/**
	 * Claim one of a campaign's daily blasts (S3-4; default one a day).
	 *
	 * F-S2-04 — an atomic Dpma\Atomic reservation, so two concurrent blasts of
	 * one campaign cannot both pass the cap.
	 *
	 * @param int $campaign_id Campaign term ID.
	 * @param int $timestamp   Unix time of the blast.
	 * @return bool False when the day's blasts are used up (nothing is claimed).
	 */
	private static function claim_blast_allowance( int $campaign_id, int $timestamp ): bool {
		return \Dpma\Atomic::reserve(
			self::blast_cap_key( $campaign_id, $timestamp ),
			1,
			(int) apply_filters( 'dpma_campaign_blast_daily_cap', 1 ),
			DAY_IN_SECONDS
		);
	}

	/**
	 * Give back a blast claimed by {@see claim_blast_allowance()} that found
	 * nobody to mail.
	 *
	 * @param int $campaign_id Campaign term ID.
	 * @param int $timestamp   Unix time the blast was claimed for.
	 */
	private static function release_blast_allowance( int $campaign_id, int $timestamp ): void {
		\Dpma\Atomic::give_back( self::blast_cap_key( $campaign_id, $timestamp ), 1 );
	}

	/**
	 * Give back a reservation made by {@see claim_reminder_allowance()}.
	 *
	 * @param int $document_id Document ID.
	 * @param int $count       Number of recipients reserved.
	 * @param int $timestamp   Unix time the reminders were to be sent.
	 */
	private static function release_reminder_allowance( int $document_id, int $count, int $timestamp ): void {
		\Dpma\Atomic::give_back( self::reminder_cap_key( $document_id, $timestamp ), $count );
	}

	/**
	 * AJAX handler to schedule bulk reminders for a future date/time.
	 */
	public function ajax_schedule_bulk_reminders(): void {
		check_ajax_referer( 'dpma_ack_admin', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		$user_ids    = isset( $_POST['user_ids'] ) ? array_values( array_unique( array_filter( array_map( 'absint', (array) wp_unslash( $_POST['user_ids'] ) ) ) ) ) : array();
		$document_id = isset( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;
		$scheduled   = isset( $_POST['scheduled_at'] ) ? sanitize_text_field( wp_unslash( $_POST['scheduled_at'] ) ) : '';

		// PF-F05-1 — server-side "select all" (see ajax_send_bulk_reminders()).
		$all_pending = ! empty( $_POST['all_pending'] );
		$excluded    = isset( $_POST['excluded_user_ids'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['excluded_user_ids'] ) ) : array();

		if ( ( empty( $user_ids ) && ! $all_pending ) || ! $document_id || empty( $scheduled ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters.', 'dantian-policy-management' ) ) );
		}

		// F-S2-03 — the ID is the client's: it has to be a document, not any post.
		$post = get_post( $document_id );
		if ( ! $post || Content_Keys::document() !== get_post_type( $post ) ) {
			wp_send_json_error( array( 'message' => __( 'Document not found.', 'dantian-policy-management' ) ) );
		}

		if ( $all_pending ) {
			$user_ids = $this->resolve_all_pending_user_ids( $document_id, $excluded );
		}

		// F-S2-01 — the same recipient filter as the send paths. What is stored, counted
		// against the day's allowance and reported back is only ever people who are still
		// owed a reminder; the drain checks again when the batch is released.
		$user_ids = $this->filter_reminder_recipients( $document_id, $user_ids, $all_pending, max( 1, (int) apply_filters( 'dpma_bulk_reminder_inline_max', 25 ) ) );
		if ( empty( $user_ids ) ) {
			wp_send_json_error( array( 'message' => self::reminder_outcome_message( 'none_owed', array() ) ) );
		}

		// Parse datetime in site timezone and convert to UTC timestamp.
		$site_tz = wp_timezone();
		$dt      = \DateTime::createFromFormat( 'Y-m-d\TH:i', $scheduled, $site_tz );

		if ( ! $dt ) {
			wp_send_json_error( array( 'message' => __( 'Invalid date/time format.', 'dantian-policy-management' ) ) );
		}

		$timestamp = $dt->getTimestamp();

		if ( $timestamp <= time() ) {
			wp_send_json_error( array( 'message' => __( 'Scheduled time must be in the future.', 'dantian-policy-management' ) ) );
		}

		// PV-F-S10-01 — a scheduled batch holds its recipients' user IDs until it
		// is sent, so how long it may wait is bounded.
		if ( $timestamp > Bulk_Reminder_Queue::latest_schedule_time() ) {
			wp_send_json_error(
				array(
					'message' => sprintf(
						/* translators: %d: the most days ahead a reminder can be scheduled */
						_n(
							'Reminders can be scheduled at most %d day ahead.',
							'Reminders can be scheduled at most %d days ahead.',
							Bulk_Reminder_Queue::SCHEDULE_HORIZON_DAYS,
							'dantian-policy-management'
						),
						Bulk_Reminder_Queue::SCHEDULE_HORIZON_DAYS
					),
				)
			);
		}

		// F01-02 — reserve the allowance against the day the batch will SEND.
		// Without this, batch after batch could be scheduled a minute apart, each
		// with distinct args so WordPress's duplicate-event guard never applied, and
		// the daily cap enforced on the bulk endpoint meant nothing. It also bounds
		// how many IDs can pile up in the scheduled-reminders store for one day.
		if ( ! self::claim_reminder_allowance( $document_id, count( $user_ids ), $timestamp ) ) {
			wp_send_json_error( array( 'message' => self::daily_cap_reached_message() ) );
		}

		// The batch goes to the registered scheduled-reminders store; the cron
		// event carries only its id (PV-F-S10-01).
		if ( ! Bulk_Reminder_Queue::schedule( $document_id, $user_ids, $timestamp ) ) {
			self::release_reminder_allowance( $document_id, count( $user_ids ), $timestamp );
			wp_send_json_error( array( 'message' => __( 'Failed to schedule reminders.', 'dantian-policy-management' ) ) );
		}

		$formatted = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp );

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: 1: number of users, 2: formatted date/time */
					_n(
						'A reminder for %1$d user is scheduled for %2$s.',
						'Reminders for %1$d users are scheduled for %2$s.',
						count( $user_ids ),
						'dantian-policy-management'
					),
					count( $user_ids ),
					$formatted
				),
			)
		);
	}

	/**
	 * Stream a per-user acknowledgement-status CSV (§4.3).
	 *
	 * Columns: Document ID, Document Title, Version, Status, Acknowledged At (UTC),
	 * Expires At (UTC), Comprehension Score, Ack Source.
	 */
	public function handle_user_csv_export(): void {
		// The export is read-only and the capability below already authorises it for any
		// user, so the nonce is a fixed action and is verified before any input is read.
		check_admin_referer( 'dpma_user_ack_csv', 'dpma_user_ack_csv_nonce' );

		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) ) {
			Refusal::deny( __( 'Permission denied.', 'dantian-policy-management' ) );
		}

		$user_id = isset( $_POST['user_id'] ) && is_scalar( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		if ( ! $user_id ) {
			Refusal::deny( __( 'Invalid user.', 'dantian-policy-management' ), 400 );
		}

		$user = self::report_user( $user_id );
		if ( ! $user ) {
			wp_die( esc_html__( 'User not found.', 'dantian-policy-management' ), '', array( 'response' => 404 ) );
		}

		$acknowledgements = Acknowledgements::instance();

		// F01-04 — an export is walked in full, never capped (DECISIONS 2026-06-13,
		// rule 3). It used to be a single `posts_per_page => 100` query while the
		// report it is exported from lists more, so on a site with more than 100
		// acknowledgement-required documents the file an auditor was handed silently
		// left out the rest. F-S16-05 — it then paged the `dpma_ack_required` meta scan
		// with an offset (each page rescanned from the start). Now it walks the same
		// cached ID universe the report lists, title and ID ordered, in chunks: every
		// document is in exactly one chunk, and a chunk's post meta is loaded in one
		// query before user_must_acknowledge() reads it.
		// F-S2-04 — each document under the title the exporting viewer may see, in
		// the report's order (masked titles after the visible ones).
		$chunk_size = 200;
		$rows       = array();

		foreach ( array_chunk( self::document_titles( $this->ack_required_documents() ), $chunk_size, true ) as $chunk_titles ) {
			$chunk_ids = array_keys( $chunk_titles );
			// The shared list loads no post rows, meta or terms, and user_must_acknowledge()
			// reads them. S19-04 — the same one primer as render_user_report(), once per chunk.
			$acknowledgements->prime_obligation_batch( $chunk_ids, $user_id );

			foreach ( $chunk_titles as $doc_id => $doc_title ) {
				if ( ! $acknowledgements->user_must_acknowledge( $doc_id, $user_id ) ) {
					continue;
				}
				$ack    = $acknowledgements->get_user_acknowledgement( $doc_id, $user_id );
				$has    = $acknowledgements->has_valid_acknowledgement( $doc_id, $user_id );
				$rows[] = array(
					'document_id'         => $doc_id,
					'document_title'      => $doc_title['title'],
					'version'             => $ack ? (string) $ack->version : '',
					'status'              => $has ? 'acknowledged' : 'pending',
					'acknowledged_at'     => $ack ? (string) $ack->acknowledged_at : '',
					'expires_at'          => $ack ? (string) ( $ack->expires_at ?? '' ) : '',
					'comprehension_score' => $ack ? (string) ( $ack->comprehension_score ?? '' ) : '',
					'ack_source'          => $ack ? (string) $ack->ack_source : '',
				);
			}
		}

		$filename = 'dpma-user-ack-status-' . $user_id . '-' . gmdate( 'Y-m-d' ) . '.csv';

		// Core's no-store headers (Cache-Control, Pragma, Expires): the download
		// holds compliance data and must not be kept by a browser or shared cache.
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: ' . \Dpma\Response_Body::content_disposition( 'attachment', $filename ) );

		// `php://output` is the HTTP response stream. SplFileObject::fputcsv() (via
		// CSV_Safe) streams the rows to it; the object closes it when released.
		$out = new \SplFileObject( 'php://output', 'w' );

		// UTF-8 BOM for Excel compatibility.
		$out->fwrite( "\xEF\xBB\xBF" );

		\Dpma\CSV_Safe::write_literal_row(
			$out,
			array(
				__( 'Document ID', 'dantian-policy-management' ),
				__( 'Document Title', 'dantian-policy-management' ),
				__( 'Version', 'dantian-policy-management' ),
				__( 'Status', 'dantian-policy-management' ),
				__( 'Acknowledged At', 'dantian-policy-management' ),
				__( 'Expires At', 'dantian-policy-management' ),
				__( 'Comprehension Score', 'dantian-policy-management' ),
				__( 'Ack Source', 'dantian-policy-management' ),
			)
		);

		foreach ( $rows as $row ) {
			// Neutralise spreadsheet formula injection — document titles and ack
			// sources are author-controlled and reach this CSV (M-2).
			\Dpma\CSV_Safe::write_row( $out, array_values( $row ) );
		}

		$out = null; // Closes the response stream.
		exit;
	}

	/**
	 * AJAX handler for proxy/delegated acknowledgement.
	 */
	public function ajax_delegate_acknowledgement(): void {
		check_ajax_referer( 'dpma_ack_admin', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_acknowledgements' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		// F3-03 — honour the feature switch here, not only in the markup.
		//
		// dpma_proxy_ack_enabled is a registered setting with a control on the
		// settings screen, and the ONLY place it was consulted was the code that
		// decides whether to draw the "Acknowledge on Behalf" button. A direct
		// POST to this action therefore wrote a legally-significant
		// "acknowledged on behalf of X" row into the compliance audit trail on a
		// site whose owner had deliberately switched proxy acknowledgement off.
		//
		// A capability is not a substitute for the switch: the operator turning
		// it off is saying "nobody does this here", not "only managers do".
		if ( ! (bool) get_option( 'dpma_proxy_ack_enabled', false ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'Acknowledging on behalf of another user is disabled in settings.', 'dantian-policy-management' ),
				),
				403 // Obs C-O1 — switched off is a refusal, as Owner_Attestation's 'disabled' is.
			);
		}

		$user_id     = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$document_id = isset( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;
		$reason      = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';

		if ( ! $user_id || ! $document_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters.', 'dantian-policy-management' ) ) );
		}

		// A delegation reason is mandatory for audit-trail integrity: a proxy
		// acknowledgement must always carry an explanation of why it was made.
		if ( '' === $reason ) {
			wp_send_json_error( array( 'message' => __( 'A reason is required to acknowledge on behalf of another user.', 'dantian-policy-management' ) ) );
		}

		$user = get_userdata( $user_id );
		if ( ! $user ) {
			wp_send_json_error( array( 'message' => __( 'User not found.', 'dantian-policy-management' ) ) );
		}

		$post = get_post( $document_id );
		if ( ! $post ) {
			wp_send_json_error( array( 'message' => __( 'Document not found.', 'dantian-policy-management' ) ) );
		}

		// F01-03 — a proxy acknowledgement is a legally significant "acknowledged on
		// behalf of X" row in the audit trail, and it is shown in the Logs tab and
		// the attestation exports. The markup only offers the button for pending
		// users, but the server enforced none of it: a manager could POST ANY post
		// ID (a page, an attachment, a draft, a document the user is not in the
		// audience for) with any user ID. Require what the button implies: a
		// published, in-force document of the configured type (the shared
		// actionable rule, F-S2-01) that this user must acknowledge.
		if ( ! Document_Status::is_actionable( $post ) ) {
			wp_send_json_error( array( 'message' => __( 'Only a published document that is in force can be acknowledged.', 'dantian-policy-management' ) ) );
		}

		$acknowledgements = Acknowledgements::instance();

		if ( ! $acknowledgements->user_must_acknowledge( $document_id, $user_id ) ) {
			wp_send_json_error( array( 'message' => __( 'This user is not required to acknowledge this document.', 'dantian-policy-management' ) ) );
		}

		// Check if already acknowledged.
		if ( $acknowledgements->has_valid_acknowledgement( $document_id, $user_id ) ) {
			wp_send_json_error( array( 'message' => __( 'User already has a valid acknowledgement for this document.', 'dantian-policy-management' ) ) );
		}

		$result = $acknowledgements->record_acknowledgement(
			$document_id,
			$user_id,
			'proxy',
			null,
			null,
			array(
				'delegated_by'      => get_current_user_id(),
				'delegation_reason' => $reason,
			)
		);

		if ( ! $result ) {
			wp_send_json_error( array( 'message' => __( 'Failed to record acknowledgement.', 'dantian-policy-management' ) ) );
		}

		$delegator = wp_get_current_user();

		wp_send_json_success(
			array(
				'message' => sprintf(
				/* translators: 1: user display name, 2: delegator display name */
					__( 'Acknowledgement recorded for %1$s (delegated by %2$s).', 'dantian-policy-management' ),
					// display_name is stored entity-encoded; ack-admin.js prints this as text.
					Json_Text::plain( (string) $user->display_name ),
					Json_Text::plain( (string) $delegator->display_name )
				),
			)
		);
	}
}

/**
 * Acknowledgements List Table
 */
class Acknowledgements_List_Table extends \WP_List_Table {

	/**
	 * Constructor
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'document',
				'plural'   => 'documents',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Get table columns
	 *
	 * @return array
	 */
	public function get_columns(): array {
		return array(
			'title'           => __( 'Document', 'dantian-policy-management' ),
			'total_required'  => __( 'Required', 'dantian-policy-management' ),
			'total_completed' => __( 'Completed', 'dantian-policy-management' ),
			'total_pending'   => __( 'Pending', 'dantian-policy-management' ),
			'earliest_expiry' => __( 'Earliest Expiry', 'dantian-policy-management' ),
			'completion_rate' => __( 'Completion %', 'dantian-policy-management' ),
			'actions'         => __( 'Actions', 'dantian-policy-management' ),
		);
	}

	/**
	 * Get sortable columns
	 *
	 * @return array
	 */
	protected function get_sortable_columns(): array {
		return array(
			'title'           => array( 'title', false ),
			'earliest_expiry' => array( 'earliest_expiry', false ),
			'completion_rate' => array( 'completion_rate', false ),
		);
	}

	/**
	 * Prepare items for display
	 */
	public function prepare_items(): void {
		$per_page     = 20;
		$current_page = $this->get_pagenum();

		$columns  = $this->get_columns();
		$hidden   = array();
		$sortable = $this->get_sortable_columns();

		$this->_column_headers = array( $columns, $hidden, $sortable );

		// F-S2-04 — the cached rows are the same for every viewer; the titles this
		// viewer may see are applied before the sort and the search, so neither the
		// order nor a search for a hidden title gives it away.
		$data = self::rows_for_viewer( self::get_acknowledgement_data() );

		// Handle sorting
		$orderby = Request::get_key( 'orderby', array(), 'title' );
		$order   = Request::get_key( 'order', array( 'asc', 'desc' ), 'asc' );

		usort(
			$data,
			function ( $a, $b ) use ( $orderby, $order ) {
				if ( 'completion_rate' === $orderby ) {
					// From the counts, so a row cached before the floor rule sorts by its true rate.
					$result = Compliance_Rate::compare(
						Compliance_Rate::percent( (int) $a['total_completed'], (int) $a['total_required'] ),
						Compliance_Rate::percent( (int) $b['total_completed'], (int) $b['total_required'] )
					);
				} elseif ( 'earliest_expiry' === $orderby ) {
					// Null expiry (no expiry set) sorts last regardless of direction.
					if ( null === $a['earliest_expiry'] && null === $b['earliest_expiry'] ) {
						$result = 0;
					} elseif ( null === $a['earliest_expiry'] ) {
						return 1;
					} elseif ( null === $b['earliest_expiry'] ) {
						return -1;
					} else {
						$result = strcmp( $a['earliest_expiry'], $b['earliest_expiry'] );
					}
				} else {
					$result = strcmp( $a['title'], $b['title'] );
				}
				return ( 'asc' === $order ) ? $result : -$result;
			}
		);

		// Handle search. List-table search arrives via the GET query string only.
		$search = Request::get_text( 's' );
		if ( $search ) {
			$data = array_filter(
				$data,
				function ( $item ) use ( $search ) {
					return false !== stripos( $item['title'], $search );
				}
			);
		}

		$total_items = count( $data );

		$this->items = array_slice( $data, ( $current_page - 1 ) * $per_page, $per_page );

		// The rows may come from the cached summary, which loaded no posts this request:
		// load the visible page's documents in one query, not one per row's edit link
		// and permalink. Titles and status only; the cache-fill branch primes the whole set.
		_prime_post_caches( array_map( 'intval', array_column( $this->items, 'id' ) ), false, false );

		$this->set_pagination_args(
			array(
				'total_items' => $total_items,
				'per_page'    => $per_page,
				'total_pages' => ceil( $total_items / $per_page ),
			)
		);
	}

	/**
	 * How long the summary rows are reused across loads, pages, sorts and searches.
	 *
	 * The Compliance Overview KPI cache's lifetime (one shared value): every
	 * acknowledgement, version, audience and publish event marks both stale at once
	 * (the KPI generation, Plugin::register_kpi_cache_invalidation()) and a
	 * background event rebuilds them, and rows older than Acknowledgements::KPI_SOFT_TTL
	 * are revalidated in the background, so the lifetime only bounds what no event
	 * announces and WP-Cron does not run. A document save drops the rows outright:
	 * they carry its title.
	 */
	private const ROWS_CACHE_TTL = Acknowledgements::KPI_CACHE_TTL;

	/**
	 * Build time of the rows served stale to this request, or null.
	 *
	 * @var int|null
	 */
	private static ?int $rows_stale_since = null;

	/**
	 * Get acknowledgement data for all documents requiring acknowledgement
	 *
	 * One row per published ack-required document: required / completed / pending
	 * counts, the earliest expiry among the completed acknowledgements, and the
	 * completion rate.
	 *
	 * Sorting by completion needs every document's figure, so the whole set is
	 * built — but from per-document SETS, never the document x user matrix that
	 * prewarm_matrix() null-fills in PHP memory (PF-F12-2): one bulk audience
	 * resolution, one valid-set read (Acknowledgements::get_valid_ack_expiries_by_doc(),
	 * the bulk twin of has_valid_acknowledgement()), then a per-document
	 * intersection with the REQUIRED audience. The result is user-independent and
	 * cached, so paging, sorting and searching reuse it.
	 *
	 * Documents come from the cached ack-required ID set, with no row ceiling: the
	 * former 500-document get_posts() bound silently dropped documents past it.
	 *
	 * Stale-while-revalidate (F-S18-02): rows built before the last acknowledgement
	 * are served as they are, {@see self::rows_stale_since()} says when they were
	 * built, and one background event rebuilds them. A cold miss, or $rebuild (the
	 * background refresh), builds. Static so the refresh needs no list table, whose
	 * constructor needs an admin screen the cron request lacks.
	 *
	 * @param bool $rebuild True to build and cache whatever is stored.
	 * @return array
	 */
	private static function get_acknowledgement_data( bool $rebuild = false ): array {
		self::$rows_stale_since = null;

		if ( ! $rebuild ) {
			$cached = Acknowledgements::kpi_cache_read( Acknowledgements::OVERVIEW_ROWS_CACHE_KEY, Acknowledgements::KPI_SOFT_TTL );
			if ( null !== $cached && is_array( $cached['value'] ) ) {
				self::$rows_stale_since = $cached['stale'] ? $cached['generated_at'] : null;
				return $cached['value'];
			}
		}

		// Read first: a write that lands during the build leaves these rows stale.
		$generation       = Acknowledgements::kpi_generation();
		$acknowledgements = Acknowledgements::instance();
		$doc_ids          = array_map( 'intval', $acknowledgements->get_ack_required_document_ids() );

		// Titles and status for the whole set in one query, not one per row.
		_prime_post_caches( $doc_ids, false, false );

		$documents = array();
		foreach ( $doc_ids as $doc_id ) {
			$doc = get_post( $doc_id );
			// The ID set is cached; a document unpublished since is not listed.
			if ( $doc instanceof \WP_Post && 'publish' === $doc->post_status ) {
				$documents[ $doc_id ] = $doc;
			}
		}

		// S34-06 — the required set's view test and the valid set read these keys of
		// every document; the bulk resolver below primes only the audience's.
		$acknowledgements->prime_obligation_documents( array_keys( $documents ) );

		// Audience::get_target_user_ids_bulk() resolves each DISTINCT role once
		// across the batch (with the F1-06 ceiling) and honours user-LIST targeting,
		// so this tab agrees with the Compliance Overview.
		$audiences = Audience::get_target_user_ids_bulk( array_keys( $documents ) );
		$expiries  = $acknowledgements->get_valid_ack_expiries_by_doc( array_keys( $documents ) );

		$data = array();
		foreach ( $documents as $doc_id => $doc ) {
			// PF-01: size on the REQUIRED audience (anyone a callback excuses is excluded),
			// the same denominator the overview and per-document report use.
			$user_ids = $acknowledgements->get_required_user_ids( $doc_id, $audiences[ $doc_id ] ?? array() );
			if ( empty( $user_ids ) ) {
				continue;
			}

			$total_required = count( $user_ids );

			// Completed = required users holding a valid acknowledgement, judged by
			// the canonical predicate (honours dpma_reack_trigger_level and expiry, F7).
			$valid           = $expiries[ $doc_id ] ?? array();
			$total_completed = 0;
			$earliest_expiry = null;
			foreach ( $user_ids as $user_id ) {
				if ( ! array_key_exists( (int) $user_id, $valid ) ) {
					continue;
				}
				++$total_completed;
				$expires_at = $valid[ (int) $user_id ];
				if ( $expires_at && ( null === $earliest_expiry || $expires_at < $earliest_expiry ) ) {
					$earliest_expiry = $expires_at;
				}
			}

			$total_pending   = max( 0, $total_required - $total_completed );
			$completion_rate = Compliance_Rate::percent( $total_completed, $total_required );

			$data[] = array(
				'id'              => $doc_id,
				'title'           => $doc->post_title,
				'total_required'  => $total_required,
				'total_completed' => $total_completed,
				'total_pending'   => $total_pending,
				'earliest_expiry' => $earliest_expiry,
				'completion_rate' => $completion_rate,
			);
		}

		set_transient( Acknowledgements::OVERVIEW_ROWS_CACHE_KEY, Acknowledgements::kpi_cache_entry( $data, $generation ), self::ROWS_CACHE_TTL );

		return $data;
	}

	/**
	 * D0067 / F-S2-04 — the cached summary rows under the titles the current viewer
	 * may see.
	 *
	 * The rows are cached for every viewer alike, with the titles stored when they
	 * were built. The title printed is the post's live one, and a row whose post
	 * has been deleted since is left out. A document this viewer may not view keeps
	 * its row (its figures are still reported) under the neutral label, flagged
	 * `title_masked` so the title cell prints no Edit or View link.
	 *
	 * @param array<int, array<string, mixed>> $data Rows from get_acknowledgement_data().
	 * @return array<int, array<string, mixed>> The same rows, `title` for this viewer.
	 */
	private static function rows_for_viewer( array $data ): array {
		if ( array() === $data ) {
			return $data;
		}

		// The rows come from a cache and can outlive a post or its title, so no viewer
		// is handed the cached title: the stored titles are read live, in one narrow
		// query, and a row whose post is gone is not listed (it would link to nothing).
		// Visibility still decides each title, so a gated viewer's masking is unchanged.
		$visibility = Visibility::instance();
		$stored     = Visibility::stored_titles_for( array_map( 'intval', array_column( $data, 'id' ) ) );
		$data       = array_values(
			array_filter(
				$data,
				static fn( array $row ): bool => isset( $stored[ (int) $row['id'] ] )
			)
		);
		$titles     = $visibility->titles_for_viewer( array_column( $data, 'id' ), $stored );

		foreach ( $data as $i => $row ) {
			$id                         = (int) $row['id'];
			$data[ $i ]['title']        = $titles[ $id ] ?? $visibility->masked_title( $id );
			$data[ $i ]['title_masked'] = ! $visibility->user_can_see_title( $id );
		}

		return $data;
	}

	/**
	 * Rebuild the cached rows now, for the background refresh.
	 *
	 * @return void
	 */
	public static function refresh_rows_cache(): void {
		self::get_acknowledgement_data( true );
	}

	/**
	 * When the rows the last prepare_items() showed were built, if they were
	 * served from before the last acknowledgement; null when they are current.
	 *
	 * @return int|null Unix time.
	 */
	public static function rows_stale_since(): ?int {
		return self::$rows_stale_since;
	}

	/**
	 * The words behind an expiry date's urgency styling.
	 *
	 * An item that has expired and one that is merely due soon share the
	 * `dpma-compliance-overdue` class, so the label is what tells them apart for
	 * a reader who cannot see the colour or the glyph. Plain text; the caller escapes it.
	 *
	 * @param int $days_left Whole days until the earliest expiry (<= 0 once passed).
	 * @return string Plain-text label; '' when the date is not urgent.
	 */
	private static function expiry_urgency_label( int $days_left ): string {
		if ( $days_left <= 0 ) {
			return __( 'Expired', 'dantian-policy-management' );
		}
		if ( $days_left <= 7 ) {
			return __( 'Due within 7 days', 'dantian-policy-management' );
		}
		if ( $days_left <= 30 ) {
			return __( 'Due within 30 days', 'dantian-policy-management' );
		}
		return '';
	}

	/**
	 * Empty state. A search that matches nothing says so; with no search, the
	 * table says how a document starts being tracked and links to the documents
	 * list only for a viewer who may edit documents.
	 */
	public function no_items(): void {
		if ( '' !== Request::get_text( 's' ) ) {
			echo esc_html__( 'No documents match your search.', 'dantian-policy-management' );
			return;
		}

		$type     = get_post_type_object( Content_Keys::document() );
		$can_edit = null !== $type && current_user_can( $type->cap->edit_posts );

		// A viewer who cannot edit documents is told the state only, never how to change it.
		if ( ! $can_edit ) {
			echo esc_html__( 'No acknowledgements have been recorded yet.', 'dantian-policy-management' );
			return;
		}

		echo wp_kses_post(
			sprintf(
				/* translators: 1: opening link tag to the documents list, 2: closing link tag. */
				esc_html__( 'No document requires acknowledgement yet. %1$sTurn on Require acknowledgement on a document%2$s to track it here.', 'dantian-policy-management' ),
				'<a href="' . esc_url( admin_url( 'edit.php?post_type=' . Content_Keys::document() ) ) . '">',
				'</a>'
			)
		);
	}

	/**
	 * Default column display
	 *
	 * @param array  $item        Item data.
	 * @param string $column_name Column name.
	 * @return string
	 */
	protected function column_default( $item, $column_name ) {
		switch ( $column_name ) {
			case 'total_required':
			case 'total_completed':
				return esc_html( (string) $item[ $column_name ] );

			case 'total_pending':
				if ( $item['total_pending'] > 0 ) {
					// The count is plain text; the single actionable control is the
					// "View pending (N)" button in the Actions column (R-20).
					return esc_html( (string) $item['total_pending'] );
				}
				return '0';

			case 'earliest_expiry':
				if ( ! empty( $item['earliest_expiry'] ) ) {
					$expiry_dt   = \Dpma\Clock::parse_utc( (string) $item['earliest_expiry'] );
					$expiry_time = null !== $expiry_dt ? $expiry_dt->getTimestamp() : 0;
					$days_left   = (int) ceil( ( $expiry_time - time() ) / DAY_IN_SECONDS );
					$date_str    = \Dpma\Clock::format_utc_for_site( (string) $item['earliest_expiry'], (string) get_option( 'date_format' ) );
					$class       = $days_left <= 7 ? 'dpma-compliance-overdue' : ( $days_left <= 30 ? 'dpma-compliance-due-soon' : '' );
					// The class and its CSS glyph are decoration (the glyph has empty
					// alt text), so the urgency is also written for assistive tech.
					$urgency = self::expiry_urgency_label( $days_left );
					return sprintf(
						'<span class="%s">%s%s</span>',
						esc_attr( $class ),
						esc_html( $date_str ),
						'' !== $urgency ? ' <span class="screen-reader-text">' . esc_html( $urgency ) . '</span>' : ''
					);
				}
				return '<span class="dpma-u-text-muted">' . esc_html__( 'No expiry', 'dantian-policy-management' ) . '</span>';

			case 'completion_rate':
				// Display and band both come from the counts (a cached row may predate the
				// floor rule), in the vocabulary the Compliance Overview uses (FREE-L16).
				return wp_kses(
					Compliance_Rate::badge_html( (int) $item['total_completed'], (int) $item['total_required'], true ),
					Compliance_Rate::ALLOWED_HTML
				);

			default:
				return isset( $item[ $column_name ] ) ? esc_html( (string) $item[ $column_name ] ) : '';
		}
	}

	/**
	 * Column for title
	 *
	 * @param array $item Item data.
	 * @return string
	 */
	protected function column_title( $item ): string {
		// D0067 — a masked title gets no links: a viewer who could edit the document
		// would see its title, and the permalink's slug is derived from it (D0056).
		if ( ! empty( $item['title_masked'] ) ) {
			return sprintf( '<strong>%s</strong>', esc_html( $item['title'] ) );
		}

		$edit_url = get_edit_post_link( $item['id'] );
		$view_url = get_permalink( $item['id'] );

		$view_link = sprintf(
			'<span class="view"><a href="%s" target="_blank">%s</a></span>',
			esc_url( (string) $view_url ),
			esc_html__( 'View', 'dantian-policy-management' )
		);

		// F-S13-02 — get_edit_post_link() is null when the viewer lacks edit_post (a
		// view-only auditor reads this screen): no title link and no Edit action then.
		if ( ! is_string( $edit_url ) || '' === $edit_url ) {
			return sprintf(
				'<strong>%s</strong><div class="row-actions">%s</div>',
				esc_html( $item['title'] ),
				$view_link
			);
		}

		return sprintf(
			'<strong><a href="%s">%s</a></strong><div class="row-actions"><span class="edit"><a href="%s">%s</a> | </span>%s</div>',
			esc_url( $edit_url ),
			esc_html( $item['title'] ),
			esc_url( $edit_url ),
			esc_html__( 'Edit', 'dantian-policy-management' ),
			$view_link
		);
	}

	/**
	 * Column for actions
	 *
	 * @param array $item Item data.
	 * @return string
	 */
	protected function column_actions( $item ): string {
		// F01-07 — the pending-users dialog it opens is served by a handler that
		// requires the manage capability; a view-only auditor would get an error.
		if ( $item['total_pending'] > 0 && current_user_can( 'dpma_manage_acknowledgements' ) ) {
			// F-S1-17 — a real link to the server-rendered policy report, filtered
			// to the users still pending, so it works without JavaScript;
			// ack-admin.js intercepts a plain click and opens the dialog instead.
			$pending_url = add_query_arg(
				array(
					'page'        => 'dpma-acknowledgements',
					'tab'         => 'reports',
					'report_type' => 'policy',
					'doc_id'      => (int) $item['id'],
					'status'      => 'pending',
				),
				admin_url( 'admin.php' )
			);

			return sprintf(
				'<a href="%s" class="button dpma-view-pending" data-document-id="%d">%s</a>',
				esc_url( $pending_url ),
				$item['id'],
				esc_html(
					sprintf(
						/* translators: %d: number of pending acknowledgements */
						__( 'View pending (%d)', 'dantian-policy-management' ),
						$item['total_pending']
					)
				)
			);
		}
		return '—';
	}
}
