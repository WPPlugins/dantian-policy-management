<?php
/**
 * Admin Dashboard Compliance Widget
 *
 * Adds a WordPress dashboard widget showing at-a-glance compliance status:
 * overdue documents, pending approvals, and expiring acknowledgements.
 *
 * @package Dpma
 */

namespace Dpma\Admin;

use Dpma\Acknowledgements;
use Dpma\Content_Keys;
use Dpma\Kpi_Invalidation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-kpi-invalidation.php';

/**
 * Class Dashboard_Widget
 */
class Dashboard_Widget {

	/**
	 * Singleton instance
	 *
	 * @var Dashboard_Widget|null
	 */
	private static ?Dashboard_Widget $instance = null;

	/**
	 * When the outstanding-users figure was built, if what the widget printed
	 * was served from before the last acknowledgement; null when it is current.
	 *
	 * @var int|null
	 */
	private ?int $outstanding_stale_since = null;

	/**
	 * Get singleton instance
	 *
	 * @return Dashboard_Widget
	 */
	public static function instance(): Dashboard_Widget {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		add_action( 'wp_dashboard_setup', array( $this, 'register_widget' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_widget_styles' ) );
		// The expiring figure is the Compliance Overview's KPI payload (F-S5-01),
		// which the shared KPI generation marks stale on every request
		// (Plugin::register_kpi_cache_invalidation()); nothing is deleted here.
	}

	/**
	 * Register the dashboard widget.
	 */
	public function register_widget(): void {
		if ( ! current_user_can( 'dpma_view_analytics' ) ) {
			return;
		}

		wp_add_dashboard_widget(
			'dpma_compliance_snapshot',
			__( 'Dantian Policy Management — Compliance Snapshot', 'dantian-policy-management' ),
			array( $this, 'render_widget' )
		);

		// The widget renders on this request (a widget hidden through Screen
		// Options is still printed, only not shown), so its counts are read here.
		self::prime_count_caches();
	}

	/**
	 * Render the widget content.
	 */
	public function render_widget(): void {
		$overdue_count          = $this->get_overdue_document_count();
		// Null = the queue is not on offer to this viewer (feature off, or no
		// capability for the page the row links to): the row is not printed.
		$pending_approval_count = Pending_Approvals::viewer_pending_count_or_null();
		// Null = the acknowledgement page is not on offer to this viewer (system
		// off, or no capability to open it): neither row is printed and neither
		// count is computed.
		$show_ack_rows          = self::viewer_can_open_acknowledgements();
		$expiring_ack_count     = $show_ack_rows ? $this->get_expiring_acknowledgement_count() : null;
		$outstanding_user_count = $show_ack_rows ? $this->get_outstanding_user_count() : null;

		$document_cpt = Content_Keys::document();
		$overdue_url  = add_query_arg(
			array(
				'post_type'           => $document_cpt,
				'dpma_review_overdue' => 1,
			),
			admin_url( 'edit.php' )
		);

		/**
		 * Filters where the dashboard widget's counts link to.
		 *
		 * Keys: 'overdue' (documents overdue for review) and 'pending'
		 * (versions pending approval). The defaults are Free's own screens;
		 * an extension with a richer screen for either may point it there. A
		 * viewer who cannot open Free's document list is sent to the Compliance
		 * Overview instead, unless the 'overdue' URL was filtered.
		 *
		 * @since 1.0.0
		 *
		 * @param array{overdue:string,pending:string} $links Key => URL.
		 */
		$widget_links = (array) apply_filters(
			'dpma_dashboard_widget_links',
			array(
				'overdue' => $overdue_url,
				'pending' => admin_url( 'admin.php?page=dpma-pending-approvals' ),
			)
		);
		$pending_url  = (string) ( $widget_links['pending'] ?? '' );
		$filtered_url = (string) ( $widget_links['overdue'] ?? '' );

		// Free's own link opens the document list, which needs the document
		// type's edit capability; the Compliance Overview (dpma_view_analytics,
		// the widget's own gate) shows the same review-overdue figure. A URL an
		// extension filtered in is the extension's to get right.
		if ( $filtered_url === $overdue_url && ! self::viewer_can_edit_documents( $document_cpt ) ) {
			$overdue_url = admin_url( 'admin.php?page=dpma-overview' );
		} else {
			$overdue_url = $filtered_url;
		}

		?>
		<div class="dpma-dashboard-widget dpma-admin-root">
			<ul class="dpma-dashboard-widget-list">
				<li class="dpma-dashboard-widget-item <?php echo esc_attr( $overdue_count > 0 ? 'dpma-status-danger' : 'dpma-status-ok' ); ?>">
					<span class="dpma-dashboard-widget-count"><?php echo esc_html( number_format_i18n( $overdue_count ) ); ?></span>
					<span class="dpma-dashboard-widget-label">
						<a href="<?php echo esc_url( $overdue_url ); ?>">
							<?php echo esc_html( _n( 'document overdue for review', 'documents overdue for review', $overdue_count, 'dantian-policy-management' ) ); ?>
						</a>
					</span>
				</li>

				<?php if ( null !== $pending_approval_count ) : ?>
				<li class="dpma-dashboard-widget-item <?php echo esc_attr( $pending_approval_count > 0 ? 'dpma-status-warning' : 'dpma-status-ok' ); ?>">
					<span class="dpma-dashboard-widget-count"><?php echo esc_html( number_format_i18n( $pending_approval_count ) ); ?></span>
					<span class="dpma-dashboard-widget-label">
						<a href="<?php echo esc_url( $pending_url ); ?>">
							<?php echo esc_html( _n( 'version pending approval', 'versions pending approval', $pending_approval_count, 'dantian-policy-management' ) ); ?>
						</a>
					</span>
				</li>
				<?php endif; ?>

				<?php if ( null !== $expiring_ack_count ) : ?>
				<li class="dpma-dashboard-widget-item <?php echo esc_attr( $expiring_ack_count > 0 ? 'dpma-status-warning' : 'dpma-status-ok' ); ?>">
					<span class="dpma-dashboard-widget-count"><?php echo esc_html( number_format_i18n( $expiring_ack_count ) ); ?></span>
					<span class="dpma-dashboard-widget-label">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=dpma-acknowledgements&tab=overview&orderby=earliest_expiry&order=asc' ) ); ?>">
							<?php echo esc_html( _n( 'acknowledgement expiring within 30 days', 'acknowledgements expiring within 30 days', $expiring_ack_count, 'dantian-policy-management' ) ); ?>
						</a>
					</span>
				</li>
				<?php endif; ?>

				<?php if ( null !== $outstanding_user_count ) : ?>
				<li class="dpma-dashboard-widget-item <?php echo esc_attr( $outstanding_user_count > 0 ? 'dpma-status-danger' : 'dpma-status-ok' ); ?>">
					<span class="dpma-dashboard-widget-count"><?php echo esc_html( number_format_i18n( $outstanding_user_count ) ); ?></span>
					<span class="dpma-dashboard-widget-label">
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=dpma-acknowledgements&tab=reports&filter=outstanding' ) ); ?>">
							<?php echo esc_html( _n( 'user with outstanding acknowledgements', 'users with outstanding acknowledgements', $outstanding_user_count, 'dantian-policy-management' ) ); ?>
						</a>
					</span>
				</li>
				<?php endif; ?>
			</ul>
			<?php if ( null !== $this->outstanding_stale_since ) : ?>
			<p class="description">
				<?php
				printf(
					/* translators: %s: how long ago the figure was calculated, e.g. "3 minutes". */
					esc_html__( 'Users with outstanding acknowledgements: last calculated %s ago; refreshing in the background.', 'dantian-policy-management' ),
					esc_html( human_time_diff( $this->outstanding_stale_since, time() ) )
				);
				?>
			</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Whether the acknowledgement rows' page is on offer to the viewer.
	 *
	 * The expiring and outstanding rows link to the Acknowledgements page, which
	 * Admin::add_menu_pages() registers only while the acknowledgement system is
	 * on, behind `dpma_view_acknowledgements`. A row with no page behind it is a
	 * dead link (a 403 for an auditor), the same rule as the pending row
	 * ({@see Pending_Approvals::viewer_pending_count_or_null()}).
	 *
	 * @return bool
	 */
	private static function viewer_can_open_acknowledgements(): bool {
		return \Dpma\Feature_Flags::is_ack_system_enabled() && current_user_can( 'dpma_view_acknowledgements' );
	}

	/**
	 * Whether the viewer may open the document type's list screen.
	 *
	 * @param string $document_cpt Document post type.
	 * @return bool
	 */
	private static function viewer_can_edit_documents( string $document_cpt ): bool {
		$type = get_post_type_object( $document_cpt );

		return current_user_can( $type ? $type->cap->edit_posts : 'edit_posts' );
	}

	/**
	 * Enqueue the widget's stylesheet on the dashboard.
	 *
	 * F3-23: this trio used to run inside render_widget(), i.e. from the widget
	 * body — long after admin_head has been printed. It happened to produce
	 * styled output only because WordPress still prints late-added inline styles
	 * in the footer; the same shape on another settings screen (DECISIONS
	 * 2026-07-19) dropped its stylesheet outright and shipped both tab panels
	 * stacked. Registration belongs on the hook that exists for it, and
	 * render_widget() emits markup only.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 * @return void
	 */
	public function enqueue_widget_styles( string $hook_suffix ): void {
		// Same gate as register_widget(): without the capability there is no
		// widget on the page, so there is nothing for this CSS to style.
		if ( 'index.php' !== $hook_suffix || ! current_user_can( 'dpma_view_analytics' ) ) {
			return;
		}

		// The dashboard-widget CSS goes through wp_add_inline_style rather than a
		// raw inline-style emission.
		$css = '.dpma-dashboard-widget-list{margin:0;padding:0;list-style:none;}'
			. '.dpma-dashboard-widget-item{display:flex;align-items:baseline;gap:8px;padding:8px 0;border-bottom:1px solid #f0f0f0;}'
			. '.dpma-dashboard-widget-item:last-child{border-bottom:none;}'
			. '.dpma-dashboard-widget-count{font-size:1.4em;font-weight:600;min-width:2em;text-align:right;}'
			. '.dpma-dashboard-widget-label a{text-decoration:none;color:inherit;}'
			. '.dpma-dashboard-widget-label a:hover{color:var(--wp-admin-theme-color,#2271b1);}'
			. '.dpma-status-danger .dpma-dashboard-widget-count{color:#d63638;}'
			. '.dpma-status-warning .dpma-dashboard-widget-count{color:#dba617;}'
			. '.dpma-status-ok .dpma-dashboard-widget-count{color:#00a32a;}';

		wp_register_style( 'dpma-dashboard-widget', false, array(), DPMA_VERSION );
		wp_enqueue_style( 'dpma-dashboard-widget' );
		wp_add_inline_style( 'dpma-dashboard-widget', $css );
	}

	/**
	 * Read the widget's cached counts in one query (FREE-L19).
	 *
	 * Only the dashboard reads these, so they are primed when the widget is
	 * registered (wp_dashboard_setup, before any widget renders) rather than in
	 * Plugin::prime_admin_option_caches(), which runs on every admin page. Each
	 * transient is two option rows (value + timeout) when no external object
	 * cache is active; read one by one they cost a query apiece.
	 * wp_prime_option_caches() @since 6.4 — within the WP 6.7 floor.
	 *
	 * @return void
	 */
	private static function prime_count_caches(): void {
		if ( wp_using_ext_object_cache() ) {
			return;
		}

		$keys = array( Acknowledgements::KPI_GENERATION_OPTION );
		foreach ( array( 'dpma_overdue_doc_count', Acknowledgements::OVERVIEW_KPI_CACHE_KEY, Acknowledgements::OUTSTANDING_COUNT_CACHE_KEY ) as $transient ) {
			$keys[] = '_transient_' . $transient;
			$keys[] = '_transient_timeout_' . $transient;
		}
		wp_prime_option_caches( $keys );
	}

	/**
	 * Count documents overdue for review.
	 *
	 * @return int
	 */
	private function get_overdue_document_count(): int {
		// RF-P1: cache the found_posts + postmeta-JOIN count in a short-lived
		// transient; invalidated via
		// Plugin::register_kpi_cache_invalidation() when a document's review date
		// or status is written or it enters or leaves 'publish' (F-S16-03). A
		// drop this request deferred lands first (F-S41-01).
		Kpi_Invalidation::flush();
		$cached = get_transient( 'dpma_overdue_doc_count' );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		// F03-06: the KPI's own count, so the predicate and the list this links to
		// match it (published documents, every document, not the viewer's).
		$count = Compliance_Overview::count_review_overdue_documents();
		set_transient( 'dpma_overdue_doc_count', $count, 5 * MINUTE_IN_SECONDS );
		return $count;
	}

	/**
	 * Count acknowledgements expiring within 30 days.
	 *
	 * The Compliance Overview's own KPI (F-S5-01, F-S16-03): required people on
	 * in-force, ack-required documents whose current, version-valid
	 * acknowledgement expires inside the window, read from the Overview's KPI
	 * payload. A raw count over the acknowledgement table also counted archived
	 * documents, people who left the audience and version-invalidated rows, so the
	 * dashboard disagreed with the Overview it summarises. The payload is shared
	 * by every viewer and served stale-while-revalidate, so a recorded
	 * acknowledgement queues one background rebuild rather than a count here; only
	 * a cold miss builds it on this request.
	 *
	 * @return int
	 */
	private function get_expiring_acknowledgement_count(): int {
		$kpis = Compliance_Overview::instance()->get_kpis();

		return (int) ( $kpis['expiring_soon_count'] ?? 0 );
	}

	/**
	 * Count users with outstanding acknowledgements.
	 *
	 * Stale-while-revalidate (F-S18-02): an acknowledgement used to delete this
	 * figure, so the first dashboard load after each one counted the whole
	 * library's outstanding dataset inline. The figure built before the last write
	 * is now returned as it is, its age is remembered for the widget's "updated"
	 * line, and a background event rebuilds it; only a cold miss counts here. A
	 * figure older than Acknowledgements::KPI_SOFT_TTL is revalidated the same way:
	 * time moves who is outstanding with no write to announce it.
	 *
	 * @return int
	 */
	private function get_outstanding_user_count(): int {
		$cached = Acknowledgements::kpi_cache_read( Acknowledgements::OUTSTANDING_COUNT_CACHE_KEY, Acknowledgements::KPI_SOFT_TTL );
		if ( null !== $cached ) {
			$this->outstanding_stale_since = $cached['stale'] ? $cached['generated_at'] : null;
			return (int) $cached['value'];
		}

		return self::build_outstanding_user_count();
	}

	/**
	 * Rebuild the outstanding-users figure now, for the background refresh.
	 *
	 * @return void
	 */
	public static function refresh_counts(): void {
		self::build_outstanding_user_count();
	}

	/**
	 * Count the users with an outstanding acknowledgement and cache the figure
	 * under the generation read before the count.
	 *
	 * One pass of the outstanding map (a user is outstanding when they appear in
	 * it), the same definition the Outstanding Users report lists.
	 *
	 * @return int
	 */
	private static function build_outstanding_user_count(): int {
		$generation = Acknowledgements::kpi_generation();
		$count      = count( Acknowledgements::instance()->get_outstanding_doc_ids_by_user() );

		set_transient( Acknowledgements::OUTSTANDING_COUNT_CACHE_KEY, Acknowledgements::kpi_cache_entry( $count, $generation ), Acknowledgements::KPI_CACHE_TTL );
		return $count;
	}
}
