<?php
/**
 * Compliance Overview — KPI landing page (G3)
 *
 * Top-level admin landing for users with dpma_view_analytics, in tabs (D0099):
 *   - Summary: overall compliance percentage (acks vs required across visible
 *     documents), pending version approvals (links to the dpma-pending-approvals
 *     page), documents past review cycle, the expiring / expired counts, and
 *     campaign completion
 *   - By role & risk tier: compliance per risk tier, and per role (by each
 *     user's current primary role)
 *   - Expiring & expired: acks expiring within the next 30 days, and acks
 *     already expired, each with a reminder action
 * The tab list is one registry ({@see self::tabs()}): Free's own three tabs are
 * its entries, and another plugin adds a tab of its own through the same filter.
 *
 * All aggregations are read-only and cached. The figures are trusted for 5
 * minutes (SOFT_TTL), but the transient is kept for an hour (CACHE_TTL): a view
 * after the soft age serves the old figures with their "last refreshed" time while
 * one background event rebuilds them, so the first view after a short idle is not an
 * inline build. When an acknowledgement is recorded the transient is marked stale
 * (the KPI generation moves on), not deleted, and is served and refreshed the same
 * way. The "Pending approvals" figure is
 * not in it: it depends on who is looking, so it is computed per request by
 * the one resolver the menu bubble and the dashboard widget share
 * ({@see Pending_Approvals::viewer_pending_count_or_null()}).
 *
 * @package Dpma
 */

namespace Dpma\Admin;

use Dpma\Compliance_Rate;
use Dpma\Content_Keys;
use Dpma\Refusal;
use Dpma\Request;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-refusal.php';

/**
 * Class Compliance_Overview
 */
class Compliance_Overview {

	/**
	 * Singleton instance
	 *
	 * @var Compliance_Overview|null
	 */
	private static ?Compliance_Overview $instance = null;

	/**
	 * Transient key for the cached aggregation result.
	 */
	private const CACHE_KEY = 'dpma_overview_kpi_v1';

	/**
	 * How long a stored payload is kept, in seconds.
	 *
	 * Longer than it is trusted ({@see self::SOFT_TTL}): the copy must still be there
	 * when an admin returns after a short idle, to be served while a background event
	 * rebuilds it. It is also the bound on staleness when WP-Cron does not run.
	 * Equals Acknowledgements::KPI_CACHE_TTL, which the widget and the Acknowledgements
	 * tab use (a test pins the three together); a literal here, so this class loads
	 * and its constants resolve without the Acknowledgements class.
	 */
	private const CACHE_TTL = HOUR_IN_SECONDS;

	/**
	 * How long a payload is trusted, in seconds.
	 *
	 * Time passing changes the figures with no write to mark them stale (an
	 * acknowledgement expiring, a review date being crossed, a role change), so a
	 * payload older than this is revalidated in the background on the next view.
	 */
	private const SOFT_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * "Expiring soon" window in days.
	 */
	private const EXPIRING_SOON_DAYS = 30;

	/**
	 * Rows the "Expiring soon" and "Already expired" lists show at most: each is
	 * a preview of the most urgent, bounded so the render stays bounded.
	 */
	private const LIST_LIMIT = 25;

	/**
	 * Candidate rows read per query while a list fills to LIST_LIMIT
	 * (F-S4-02, see fill_list()).
	 */
	private const LIST_PAGE = 50;

	/**
	 * Most candidate pages one list reads (F-S16-01). A list that reaches it
	 * reports `more` rather than walking on: the walk must not grow with the
	 * departed users' expired rows that stay in the table for ever.
	 */
	private const LIST_MAX_PAGES = 20;

	/**
	 * Largest document-ID list bound into one overdue read (see fetch_overdue_count_by_doc()).
	 */
	private const OVERDUE_DOC_CHUNK = 500;

	/**
	 * Most (document, user) pairs one overdue read returns: memory follows the
	 * page, not every user who ever acknowledged.
	 */
	private const OVERDUE_PAIR_PAGE_ROWS = 5000;

	/**
	 * The Summary tab: the headline figure, the KPI cards and campaign completion.
	 */
	public const TAB_SUMMARY = 'summary';

	/**
	 * The By role & risk tier tab: the per-risk-tier and per-role tables.
	 */
	public const TAB_BY_ROLE = 'by-role';

	/**
	 * The Expiring & expired tab: the two acknowledgement lists and their reminders.
	 */
	public const TAB_EXPIRING = 'expiring';

	/**
	 * Pairs per overdue read; a property so a test can shrink the page.
	 *
	 * @var int
	 */
	private int $overdue_pair_page_rows = self::OVERDUE_PAIR_PAGE_ROWS;

	/**
	 * Get singleton instance
	 *
	 * @return Compliance_Overview
	 */
	public static function instance(): Compliance_Overview {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		// A recorded or invalidated acknowledgement, and a version entering, leaving or
		// being approved, do NOT delete the cache here: they bump the KPI generation
		// (Plugin::register_kpi_cache_invalidation(), bound on every request, front
		// end and REST included), so the figures are served stale with their as-of
		// time while one background refresh rebuilds them.
		// The case below is different: a person changed a setting and expects to see
		// its effect, so it drops the cache. (Campaign created / edited / deleted /
		// archived and document-assignment changes are bound in
		// Plugin::register_kpi_cache_invalidation(), which also runs on REST requests.)
		// The audience size limit decides how many people each document's KPIs
		// count, so a new limit must not wait out the cache TTL.
		add_action( 'update_option_' . \Dpma\Audience::OPTION_MAX_USERS, array( $this, 'invalidate_cache' ) );
		add_action( 'add_option_' . \Dpma\Audience::OPTION_MAX_USERS, array( $this, 'invalidate_cache' ) );

		// UX review 2026-05-19 Tier-4 Bundle E — 2E-025: filter the documents
		// CPT list to show only past-review-cycle docs when ?dpma_review_overdue=1.
		add_action( 'pre_get_posts', array( $this, 'filter_overdue_review_query' ) );

		// CSV export handler — fires on admin-post.php for logged-in users.
		add_action( 'admin_post_dpma_compliance_overview_csv', array( $this, 'handle_csv_export' ) );
	}

	/**
	 * The meta_query clauses that select documents past their review date.
	 *
	 * ONE definition of "review overdue" for the KPI count, the dashboard
	 * widget count and the list the "View overdue documents" link opens, so the
	 * number and the rows cannot disagree (F03-06). It compares against the
	 * SITE's calendar day — `dpma_next_review_date` is a site-local `Y-m-d` — and
	 * leaves out retired (archived / superseded) documents, which are out of
	 * active compliance scope. Callers add their own `post_status`.
	 *
	 * @return array[] Clauses joined by the default AND relation.
	 */
	public static function review_overdue_meta_query(): array {
		return array(
			array(
				'key'     => 'dpma_next_review_date',
				'value'   => \Dpma\Clock::today(),
				'compare' => '<',
				'type'    => 'DATE',
			),
			\Dpma\Document_Status::active_meta_query(),
		);
	}

	/**
	 * Apply a meta_query filter when the ?dpma_review_overdue=1 URL param
	 * is present on the documents CPT admin list. Called from the
	 * Compliance Overview "View overdue documents →" link.
	 *
	 * @param \WP_Query $query The current query.
	 */
	public function filter_overdue_review_query( \WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}

		if ( in_array( Request::get_text( 'dpma_review_overdue' ), array( '', '0' ), true ) ) {
			return;
		}

		$document_cpt = Content_Keys::document();
		if ( $query->get( 'post_type' ) !== $document_cpt ) {
			return;
		}

		// Restrict to the same set the KPI and the dashboard widget count (F03-06):
		// the shared predicate, so the rows listed here are the number that was
		// clicked. Not `(array)` — an unset meta_query is '' and casts to
		// array( '' ). See Visibility::filter_future_effective_documents().
		$existing_meta = $query->get( 'meta_query' );
		$existing_meta = is_array( $existing_meta ) ? $existing_meta : array();
		$existing_meta = array_merge( $existing_meta, self::review_overdue_meta_query() );

		// The counts are published documents only. The "All" view lists drafts and
		// archived documents too, so narrow it to publish — but leave a status view
		// the admin picked explicitly alone.
		$status = $query->get( 'post_status' );
		if ( '' === $status || array() === $status || 'all' === $status || 'any' === $status ) {
			$query->set( 'post_status', 'publish' );
		}
		$query->set( 'meta_query', $existing_meta );
	}

	/**
	 * Drop the cached aggregation, so the next view builds it fresh.
	 *
	 * For a change an administrator made on purpose and expects to see, and for
	 * an extension that changes who is outstanding outside the plugin's own
	 * events. Only a change of the audience size limit option is wired to it
	 * here; a campaign's due date or documents reach the page when the cached
	 * payload is next refreshed ({@see self::get_kpis()}).
	 * Acknowledgements and version events do not come here: they mark the cache
	 * stale instead ({@see \Dpma\Acknowledgements::bump_kpi_generation()}).
	 */
	public function invalidate_cache(): void {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * Rebuild the cached KPIs now, for the background refresh.
	 *
	 * @return void
	 */
	public function refresh_kpis(): void {
		$this->build_kpis();
	}

	/**
	 * Render the overview page.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'dpma_view_analytics' ) ) {
			Refusal::deny( __( 'You do not have permission to view this page.', 'dantian-policy-management' ) );
		}

		// The header's export button and setup prompt read the figures on every tab.
		$kpis = $this->get_kpis();

		// D0099: each tab is its own server-rendered page (?tab=), so it works
		// without JavaScript and only the open tab's sections are built.
		$tabs       = self::tabs();
		$active_tab = self::active_tab( $tabs );

		// The pending-approvals number depends on who is looking (a non-administrator
		// sees only the pending documents they own or may edit), so it is computed
		// per viewer here and never stored in the KPI transient every viewer shares.
		$kpis['pending_approvals'] = $this->count_pending_approvals_for_viewer();

		if ( self::TAB_EXPIRING === $active_tab ) {
			// UX review 2026-05-19 Pass 4 — 2E-004: inline reminder action on
			// Expiring soon + Already expired tables. Enqueued only on the tab
			// that holds them; markup gates rendering of the buttons on cap check.
			// A Script Module registered in Plugin::register_script_modules()
			// (F-S4-10), so it imports the shared fetch helper instead of
			// carrying a local twin; the admin footer prints it.
			if ( current_user_can( 'dpma_manage_acknowledgements' ) ) {
				\Dpma\Plugin::enqueue_module( 'dpma-overview' );
			}
		}

		$this->prime_list_labels( $kpis );

		// F-S4-06 — the outcome of a reminder sent without JavaScript, once,
		// ahead of the view's settings_errors( 'dpma-overview' ).
		if ( current_user_can( 'dpma_manage_acknowledgements' ) ) {
			Acknowledgements_Admin::restore_overview_reminder_notice();
		}

		include __DIR__ . '/views/compliance-overview.php';
	}

	/**
	 * The Compliance Overview's tabs, in order: tab id => label.
	 *
	 * One registry for every tab the screen shows (D0099). Free's own three tabs
	 * are its entries, and the view prints their sections. Another plugin adds a
	 * tab through `dpma_compliance_overview_tabs`; while that tab is open the view
	 * prints the screen's header and tab links, then fires
	 * `dpma_compliance_overview_render_tab` with the tab's id for its content.
	 * An entry that is not a string id with a non-empty label is dropped, and a
	 * filter that leaves no tab gets Free's own back.
	 *
	 * @return array<string,string> Tab id => label (plain text, not escaped).
	 */
	public static function tabs(): array {
		$own = array(
			self::TAB_SUMMARY  => __( 'Summary', 'dantian-policy-management' ),
			self::TAB_BY_ROLE  => __( 'By role & risk tier', 'dantian-policy-management' ),
			self::TAB_EXPIRING => __( 'Expiring & expired', 'dantian-policy-management' ),
		);

		/**
		 * Filters the tabs of the Compliance Overview screen.
		 *
		 * Add `id => label` to add a tab: the screen links it as `&tab=<id>` and,
		 * while it is open, fires `dpma_compliance_overview_render_tab` with the id
		 * for its content. The screen requires `dpma_view_analytics`; add a tab only
		 * for a viewer who may also see what it shows, and check that again where it
		 * renders. The first tab is the one the screen opens on.
		 *
		 * @param array<string,string> $tabs Tab id (a sanitize_key() value) => label.
		 */
		$filtered = apply_filters( 'dpma_compliance_overview_tabs', $own );

		$tabs = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $id => $label ) {
			$key = is_string( $id ) ? sanitize_key( $id ) : '';
			if ( '' === $key || ! is_string( $label ) || '' === trim( $label ) ) {
				continue;
			}
			$tabs[ $key ] = $label;
		}

		return array() === $tabs ? $own : $tabs;
	}

	/**
	 * The open tab: the requested `?tab=` when it is one of $tabs, else the first.
	 *
	 * @param array<string,string> $tabs Tabs from tabs().
	 * @return string Tab id.
	 */
	public static function active_tab( array $tabs ): string {
		$ids = array_map( 'strval', array_keys( $tabs ) );

		return Request::get_key( 'tab', $ids, $ids[0] ?? self::TAB_SUMMARY );
	}

	/**
	 * Whether a tab is one of Free's own, whose sections the view prints.
	 *
	 * @param string $tab Tab id.
	 * @return bool
	 */
	public static function is_own_tab( string $tab ): bool {
		return in_array( $tab, array( self::TAB_SUMMARY, self::TAB_BY_ROLE, self::TAB_EXPIRING ), true );
	}

	/**
	 * The URL of a tab of this screen, optionally at an in-page anchor.
	 *
	 * @param string $tab      Tab id.
	 * @param string $fragment Element id to jump to, or '' for the top.
	 * @return string Unescaped URL.
	 */
	public static function tab_url( string $tab, string $fragment = '' ): string {
		$url = admin_url( 'admin.php?page=dpma-overview&tab=' . sanitize_key( $tab ) );

		return '' === $fragment ? $url : $url . '#' . sanitize_key( $fragment );
	}

	/**
	 * Load every user and document the expiring / expired tables label, and every
	 * campaign term the view links to, in bulk.
	 *
	 * The cached KPIs hold raw rows, and the view resolves each row's user and
	 * document lazily; unprimed, that is a user and a post query per row (up to
	 * 25 + 25), on every view, cache hit or not (PF-F20-3). A campaign with no data
	 * prints an "Edit campaign" link, which reads its term (F-S24-01): a cache hit
	 * has run no term query, so those terms are primed in one call here. Runs before
	 * the view so the template stays free of logic.
	 *
	 * @param array $kpis KPIs from get_kpis().
	 */
	private function prime_list_labels( array $kpis ): void {
		$user_ids = array();
		$doc_ids  = array();
		foreach ( array( 'expiring_soon', 'overdue' ) as $list ) {
			foreach ( (array) ( $kpis[ $list ] ?? array() ) as $row ) {
				$user_ids[ (int) $row->user_id ]    = (int) $row->user_id;
				$doc_ids[ (int) $row->document_id ] = (int) $row->document_id;
			}
		}

		// The view tests `0 === required` to decide a campaign has no data and links it.
		$campaign_ids = array();
		foreach ( (array) ( $kpis['campaign_kpis'] ?? array() ) as $row ) {
			if ( 0 === (int) ( $row['required'] ?? 0 ) ) {
				$campaign_ids[ (int) $row['id'] ] = (int) $row['id'];
			}
		}
		if ( ! empty( $campaign_ids ) ) {
			_prime_term_caches( array_values( $campaign_ids ), false );
		}

		if ( ! empty( $user_ids ) ) {
			cache_users( array_values( $user_ids ) );
		}
		if ( ! empty( $doc_ids ) ) {
			_prime_post_caches( array_values( $doc_ids ), false, false );
			// D-2 — the view titles each row through the title filter, which reads
			// the gate meta of a document the audience bypass does not cover.
			if ( ! \Dpma\Visibility::current_user_bypasses_audience() ) {
				\Dpma\Visibility::instance()->prime_gate_meta( array_values( $doc_ids ) );
			}
		}
	}

	/**
	 * Get all KPIs (cached).
	 *
	 * The cache is shared by every viewer, so it holds only viewer-independent
	 * figures: slugs and counts, plus each campaign's name (a term name the
	 * administrator typed, not a translated label). The role and risk-tier labels
	 * are added after the read in the current locale ({@see self::decorate_labels()}),
	 * and the pending-approvals count is per viewer and is added at render time
	 * ({@see self::render_page()}).
	 *
	 * Stale-while-revalidate: a payload built before the last acknowledgement, or
	 * more than SOFT_TTL ago, is returned as it is (its `generated_at` is the as-of
	 * time the page prints) and a background refresh is queued; only a cold miss
	 * builds it here.
	 *
	 * @return array{
	 *   overall: array{required:int, acked:int, percentage:?float},
	 *   role_breakdown: array<int, array{role:string, role_label:string, ack_count:int}>,
	 *   expiring_soon: array<int, object>,
	 *   expiring_soon_more: bool,
	 *   expiring_soon_count: int,
	 *   overdue: array<int, object>,
	 *   overdue_more: bool,
	 *   review_overdue: int,
	 *   generated_at: int,
	 * }
	 */
	public function get_kpis(): array {
		// Stale-while-revalidate (F-S18-02): a payload built before the last write is
		// still served, with its own generated_at, while one background event rebuilds
		// it. Only a cold miss builds on the request.
		// Older than it is trusted (SOFT_TTL): the read serves it now and queues one
		// background rebuild, de-duplicated, as it does for a generation-stale copy.
		// A payload stored before `expiring_soon_count` joined it is a miss: the
		// dashboard widget reads that figure, and a stale copy without it would
		// show nothing until its background refresh lands.
		$cached = \Dpma\Acknowledgements::kpi_cache_read( self::CACHE_KEY, self::SOFT_TTL );
		if ( null !== $cached && is_array( $cached['value'] ) && isset( $cached['value']['generated_at'], $cached['value']['expiring_soon_count'] ) ) {
			return $this->decorate_labels( self::derive_rates( $cached['value'] ) );
		}

		return $this->decorate_labels( $this->build_kpis() );
	}

	/**
	 * Build the viewer-independent KPI payload and cache it under the generation
	 * read before the build.
	 *
	 * @return array The undecorated payload (see get_kpis()).
	 */
	private function build_kpis(): array {
		// Read first: a write that lands during the build leaves this payload stale.
		$generation = \Dpma\Acknowledgements::kpi_generation();

		// PF-F14-2: resolve the shared dataset ONCE — required documents,
		// campaign documents, their required audiences and the valid
		// acknowledgement sets — and let every breakdown reduce over it, instead
		// of each re-resolving it (four required-ID queries and four ack reads).
		$context = $this->build_kpi_context( $this->get_required_document_ids(), true );

		// F-S4-02 — the two lists cover the same in-force, ack-required documents
		// as every figure beside them, and fill to LIST_LIMIT rows that survive
		// the per-user checks; `*_more` says the list holds more than it shows.
		$expiring_soon = $this->fetch_expiring_soon( $context['required_doc_ids'], $context['required'] );
		$overdue       = $this->fetch_overdue( $context['required_doc_ids'], $context['required'] );

		$kpis = array(
			'overall'             => $this->compute_overall_compliance( $context ),
			'role_breakdown'      => $this->compute_role_breakdown( $context ),
			'risk_breakdown'      => $this->compute_risk_breakdown( $context ),
			'campaign_kpis'       => $this->compute_campaign_kpis( $context ),
			'expiring_soon'       => $expiring_soon['rows'],
			'expiring_soon_more'  => $expiring_soon['more'],
			'expiring_soon_count' => $this->count_expiring_soon( $context ),
			'overdue'             => $overdue['rows'],
			'overdue_more'        => $overdue['more'],
			'review_overdue'      => $this->count_review_overdue_documents(),
			'generated_at'        => time(),
		);

		set_transient( self::CACHE_KEY, \Dpma\Acknowledgements::kpi_cache_entry( $kpis, $generation ), self::CACHE_TTL );

		return $kpis;
	}

	/**
	 * Re-derive every percentage of a cached payload from the counts beside it.
	 *
	 * The counts are the payload's facts; a percentage is their reading by
	 * {@see Compliance_Rate::percent()}. A payload cached before that rule (0/0 stored
	 * as 100.0, 1999/2000 rounded to 100.0) is served until its background refresh
	 * lands, so its percentages are recomputed here rather than trusted. Idempotent
	 * for a payload built under the rule.
	 *
	 * @param array $kpis Payload as cached.
	 * @return array The same payload, its percentages taken from its counts.
	 */
	private static function derive_rates( array $kpis ): array {
		if ( isset( $kpis['overall']['required'], $kpis['overall']['acked'] ) ) {
			$kpis['overall']['percentage'] = Compliance_Rate::percent( (int) $kpis['overall']['acked'], (int) $kpis['overall']['required'] );
		}

		$sections = array(
			'role_breakdown' => 'ack_count',
			'campaign_kpis'  => 'acked',
		);
		foreach ( $sections as $section => $acked_key ) {
			if ( empty( $kpis[ $section ] ) || ! is_array( $kpis[ $section ] ) ) {
				continue;
			}
			foreach ( $kpis[ $section ] as $i => $row ) {
				if ( isset( $row['required'], $row[ $acked_key ] ) ) {
					$kpis[ $section ][ $i ]['percentage'] = Compliance_Rate::percent( (int) $row[ $acked_key ], (int) $row['required'] );
				}
			}
		}

		if ( ! empty( $kpis['risk_breakdown'] ) && is_array( $kpis['risk_breakdown'] ) ) {
			foreach ( $kpis['risk_breakdown'] as $tier => $row ) {
				if ( isset( $row['required'], $row['acked'] ) ) {
					$kpis['risk_breakdown'][ $tier ]['pct'] = Compliance_Rate::percent( (int) $row['acked'], (int) $row['required'] );
				}
			}
		}

		return $kpis;
	}

	/**
	 * Fill in the display labels of a viewer-independent KPI payload.
	 *
	 * The cached payload is shared by every viewer and holds slugs, counts and the
	 * campaign names (administrator-typed, never translated), but no translated label.
	 * The role and risk-tier names are translated here, after the transient is read
	 * (or after a fresh build), so each viewer sees them in their own locale and
	 * the cache is never keyed by language. A payload written before labels left
	 * the cache is overwritten the same way.
	 *
	 * @param array $kpis Payload as cached.
	 * @return array The same payload with `role_label` on each role row and `label` on each risk tier.
	 */
	private function decorate_labels( array $kpis ): array {
		if ( ! empty( $kpis['role_breakdown'] ) && is_array( $kpis['role_breakdown'] ) ) {
			$role_names = wp_roles()->get_names();
			foreach ( $kpis['role_breakdown'] as $i => $row ) {
				$slug = (string) ( $row['role'] ?? '' );

				if ( isset( $role_names[ $slug ] ) ) {
					$label = translate_user_role( $role_names[ $slug ] );
				} elseif ( 'unknown' === $slug ) {
					// The bucket for a user who holds no role (see primary_roles_for()).
					$label = __( 'No role', 'dantian-policy-management' );
				} else {
					$label = $slug;
				}

				$kpis['role_breakdown'][ $i ]['role_label'] = $label;
			}
		}

		if ( ! empty( $kpis['risk_breakdown'] ) && is_array( $kpis['risk_breakdown'] ) ) {
			$labels = self::risk_tier_labels();
			foreach ( $kpis['risk_breakdown'] as $tier => $row ) {
				$kpis['risk_breakdown'][ $tier ]['label'] = $labels[ $tier ] ?? (string) $tier;
			}
		}

		return $kpis;
	}

	/**
	 * Risk-tier slug => display name, in the current locale.
	 *
	 * The slugs are also the order the risk table lists its tiers in.
	 *
	 * @return array<string, string>
	 */
	private static function risk_tier_labels(): array {
		return array(
			'critical' => __( 'Critical', 'dantian-policy-management' ),
			'high'     => __( 'High', 'dantian-policy-management' ),
			'medium'   => __( 'Medium', 'dantian-policy-management' ),
			'low'      => __( 'Low', 'dantian-policy-management' ),
			'unrated'  => __( 'Unrated', 'dantian-policy-management' ),
		);
	}

	/**
	 * The dataset every KPI breakdown reduces over, resolved once per build.
	 *
	 * - `required_doc_ids`: the in-force, ack-required documents.
	 * - `required`: document_id => REQUIRED user IDs (the target audience from one
	 *   Audience::get_target_user_ids_bulk() call, limited to who may view the
	 *   document and minus anyone the `dpma_user_must_acknowledge` filter
	 *   excuses — get_required_user_ids(), F-S12-02).
	 * - `valid`: document_id => set of users holding a valid acknowledgement
	 *   (user_id => true), from ONE read-model call, held as the model returns it.
	 *   "Valid" is exactly has_valid_acknowledgement() because that is the model
	 *   (ACC-1: a local producer once kept its own, expiry-only definition).
	 * - `campaigns`: campaign_id => { term, doc_ids } when $with_campaigns.
	 *
	 * Campaign documents are resolved in the same batch as the required ones, so a
	 * document in both is resolved and read once.
	 *
	 * @param int[] $required_doc_ids In-force ack-required document IDs.
	 * @param bool  $with_campaigns   Also resolve every active campaign's documents.
	 * @return array{required_doc_ids: int[], required: array<int, int[]>, valid: array<int, array<int, true>>, campaigns: array<int, array{term: object, doc_ids: int[]}>}
	 */
	private function build_kpi_context( array $required_doc_ids, bool $with_campaigns ): array {
		$required_doc_ids = array_values( array_map( 'intval', $required_doc_ids ) );

		$campaigns = array();
		$all_docs  = array_fill_keys( $required_doc_ids, true );
		if ( $with_campaigns ) {
			$terms = \Dpma\Ack_Campaigns::get_campaign_terms();
			// One tax query for every campaign's documents, not one per campaign.
			$campaign_docs = \Dpma\Ack_Campaigns::get_campaign_document_ids_bulk(
				array_map( static fn( $term ) => (int) $term->term_id, $terms )
			);
			foreach ( $terms as $term ) {
				$campaign_id = (int) $term->term_id;
				$doc_ids     = array_map( 'intval', $campaign_docs[ $campaign_id ] ?? array() );

				$campaigns[ $campaign_id ] = array(
					'term'    => $term,
					'doc_ids' => $doc_ids,
				);
				foreach ( $doc_ids as $doc_id ) {
					$all_docs[ $doc_id ] = true;
				}
			}
		}
		$all_docs = array_keys( $all_docs );

		// S34-06 — the keys the figures read of the whole library, keyed: the audience
		// and obligation keys, the risk tier the breakdown reads per document, and the
		// view test's gate keys. A key left out costs that document all of its meta.
		$visibility = \Dpma\Visibility::instance();
		$visibility->prime_meta_keys( $all_docs, array( ...\Dpma\Acknowledgements::ACK_PREDICATE_META_KEYS, 'dpma_risk_rating' ) );
		$visibility->prime_gate_meta( $all_docs );

		// One grouped user query per distinct role across the whole batch (PERF-02).
		$audiences = \Dpma\Audience::get_target_user_ids_bulk( $all_docs );
		$acks      = \Dpma\Acknowledgements::instance();

		// get_required_user_ids() returns ints already, so the audience is kept as it
		// comes: no per-document copy.
		$required = array();
		foreach ( $all_docs as $doc_id ) {
			$required[ $doc_id ] = $acks->get_required_user_ids( $doc_id, $audiences[ $doc_id ] ?? array() );
		}

		// The read model's sets (user_id => true) are used as they are: the
		// consumers only test membership and count.
		$valid = $acks->get_valid_ack_user_ids_by_doc( $all_docs );

		return array(
			'required_doc_ids' => $required_doc_ids,
			'required'         => $required,
			'valid'            => $valid,
			'campaigns'        => $campaigns,
		);
	}

	/**
	 * How many of $user_ids hold a valid acknowledgement of the document.
	 *
	 * @param array $context  Context from build_kpi_context().
	 * @param int   $doc_id   Document ID.
	 * @param int[] $user_ids Required user IDs.
	 * @return int
	 */
	private static function count_valid( array $context, int $doc_id, array $user_ids ): int {
		$valid = $context['valid'][ $doc_id ] ?? array();
		if ( empty( $valid ) ) {
			return 0;
		}
		$count = 0;
		foreach ( $user_ids as $user_id ) {
			if ( isset( $valid[ $user_id ] ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * How many of $user_ids hold a valid acknowledgement of the document that
	 * expires inside the window.
	 *
	 * A person is counted once, on their latest row: $expiring comes from
	 * Acknowledgements::expiring_user_ids_by_doc(), which has the latest-row rule,
	 * and the valid set drops a version-invalidated user (overdue, not expiring).
	 * The export column therefore agrees with the "Expiring soon" list beside it.
	 *
	 * @param array            $context  Context from build_kpi_context().
	 * @param int              $doc_id   Document ID.
	 * @param int[]            $user_ids Required user IDs.
	 * @param array<int, true> $expiring Users whose current acknowledgement expires in the window.
	 * @return int
	 */
	private static function count_expiring( array $context, int $doc_id, array $user_ids, array $expiring ): int {
		if ( empty( $expiring ) ) {
			return 0;
		}
		$valid = $context['valid'][ $doc_id ] ?? array();
		$count = 0;
		foreach ( $user_ids as $user_id ) {
			if ( isset( $expiring[ $user_id ], $valid[ $user_id ] ) ) {
				++$count;
			}
		}
		return $count;
	}

	/**
	 * How many required people hold a valid acknowledgement that expires inside
	 * the "expiring soon" window, across every in-force, ack-required document.
	 *
	 * The KPI the dashboard widget prints (F-S5-01): the sum of the per-document
	 * `expiring_soon` figure the export carries ({@see self::compute_per_document_compliance()}),
	 * from the same context, so the two cannot disagree. A person is counted once
	 * per document they are still required to acknowledge, on their latest row,
	 * and not when a newer version invalidated that row (they are overdue, not
	 * expiring).
	 *
	 * @param array $context Context from build_kpi_context().
	 * @return int
	 */
	private function count_expiring_soon( array $context ): int {
		$doc_ids = array();
		foreach ( $context['required_doc_ids'] as $doc_id ) {
			if ( ! empty( $context['required'][ $doc_id ] ) ) {
				$doc_ids[] = $doc_id;
			}
		}
		if ( empty( $doc_ids ) ) {
			return 0;
		}

		$expiring_users = \Dpma\Acknowledgements::instance()->expiring_user_ids_by_doc( $doc_ids, self::EXPIRING_SOON_DAYS );

		$count = 0;
		foreach ( $doc_ids as $doc_id ) {
			$count += self::count_expiring( $context, $doc_id, $context['required'][ $doc_id ], $expiring_users[ $doc_id ] ?? array() );
		}
		return $count;
	}

	/**
	 * Overall compliance: required acks vs valid acks across all documents.
	 *
	 * "Required" = number of distinct (user, document) pairs where the document
	 *  has dpma_ack_required=true and the user is in the document's REQUIRED
	 *  audience (roles ∪ saved-selector lists, G15-correct, minus waived users).
	 *  "Acked" = those pairs holding a valid acknowledgement.
	 *
	 * @param array $context Context from build_kpi_context().
	 * @return array{required:int, acked:int, percentage:?float}
	 */
	private function compute_overall_compliance( array $context ): array {
		if ( empty( $context['required_doc_ids'] ) ) {
			// Nothing requires acknowledgement — this is a "no data" state,
			// not perfect compliance. A null percentage forces every
			// consumer to decide how to render "nothing was measured".
			return array(
				'required'   => 0,
				'acked'      => 0,
				'percentage' => null,
			);
		}

		$total_required = 0;
		$total_acked    = 0;
		foreach ( $context['required_doc_ids'] as $doc_id ) {
			$audience        = $context['required'][ $doc_id ] ?? array();
			$total_required += count( $audience );
			$total_acked    += self::count_valid( $context, $doc_id, $audience );
		}

		if ( 0 === $total_required ) {
			// Documents require acknowledgement, but every audience resolved
			// to nobody (misconfiguration) — still "no data", not compliance.
			return array(
				'required'   => 0,
				'acked'      => 0,
				'percentage' => null,
			);
		}

		return array(
			'required'   => $total_required,
			'acked'      => $total_acked,
			'percentage' => Compliance_Rate::percent( $total_acked, $total_required ),
		);
	}

	/**
	 * Per-role compliance breakdown with required/acked counts and a percentage.
	 *
	 * "Required" = every (user, document) pair where the document has
	 * dpma_ack_required=1 and the user currently belongs to an audience role
	 * that targets them. "Acked" = that same set intersected with valid
	 * (non-expired) ack records.
	 *
	 * Users are attributed to their current primary WordPress role. This means
	 * the required count reflects today's workforce, not historical role-at-ack
	 * snapshots — which is the right frame for "is the organisation compliant now?"
	 *
	 * Returns an empty list if there are no audience-configured required
	 * documents (e.g. fresh install with no ack_required documents yet).
	 *
	 * @param array $context Context from build_kpi_context().
	 * @return array<int, array{role:string, ack_count:int, required:int, percentage:?float}> Role slug rows (labels are added by decorate_labels()).
	 */
	private function compute_role_breakdown( array $context ): array {
		// Required audiences of the in-force documents: doc_id => user_id[].
		$audience_map = array();
		foreach ( $context['required_doc_ids'] as $doc_id ) {
			if ( ! empty( $context['required'][ $doc_id ] ) ) {
				$audience_map[ $doc_id ] = $context['required'][ $doc_id ];
			}
		}

		if ( empty( $audience_map ) ) {
			return array();
		}

		// Current primary role for every user in any audience.
		// A keyed set built in place: never one list of every (document, user) pair.
		$all_user_ids = array();
		foreach ( $audience_map as $audience_ids ) {
			foreach ( $audience_ids as $uid ) {
				$all_user_ids[ $uid ] = $uid;
			}
		}
		$user_role_map = $this->primary_roles_for( array_values( $all_user_ids ) );

		$required_by_role = array();
		$acked_by_role    = array();

		foreach ( $audience_map as $doc_id => $audience_ids ) {
			$valid_uid_set = $context['valid'][ $doc_id ] ?? array();

			foreach ( $audience_ids as $uid ) {
				$role = $user_role_map[ $uid ] ?? 'unknown';

				if ( ! isset( $required_by_role[ $role ] ) ) {
					$required_by_role[ $role ] = 0;
					$acked_by_role[ $role ]    = 0;
				}

				$required_by_role[ $role ]++;
				if ( isset( $valid_uid_set[ $uid ] ) ) {
					$acked_by_role[ $role ]++;
				}
			}
		}

		$out = array();

		foreach ( $required_by_role as $slug => $req ) {
			$acked = $acked_by_role[ $slug ] ?? 0;

			// The slug only: the label is added after the cache read (decorate_labels()).
			$out[] = array(
				'role'       => $slug,
				'ack_count'  => $acked,
				'required'   => $req,
				'percentage' => Compliance_Rate::percent( $acked, $req ),
			);
		}

		// Sort by compliance percentage ascending so worst-performing roles appear first.
		usort(
			$out,
			static function ( $a, $b ) {
				return Compliance_Rate::compare( $a['percentage'], $b['percentage'] );
			}
		);

		return $out;
	}

	/**
	 * Each user's current primary role, keyed by user ID.
	 *
	 * Read from the stored roles alone ({@see \Dpma\Visibility::primary_roles()}):
	 * one narrow SELECT, held for the request, so no user row or user meta is
	 * hydrated to read one role (S22-03; PF-F14-1 had primed whole users). Where a
	 * `get_user_metadata` filter is hooked, one cache_users() call loads every user
	 * row and their meta in two IN() queries and the get_userdata() reads are cache
	 * hits, as before. Either way a user with no role is 'unknown'.
	 *
	 * @param int[] $user_ids User IDs.
	 * @return array<int, string> user_id => role slug, or 'unknown' for a user with no role.
	 */
	private function primary_roles_for( array $user_ids ): array {
		$user_ids = array_values( array_unique( array_filter( array_map( 'intval', $user_ids ) ) ) );
		if ( empty( $user_ids ) ) {
			return array();
		}

		// S22-03 — the stored roles alone (one narrow, request-memoised SELECT), so
		// no user is hydrated to read one role. A user without a role is 'unknown'.
		$stored = \Dpma\Visibility::primary_roles( $user_ids );
		if ( null !== $stored ) {
			$roles = array();
			foreach ( $user_ids as $user_id ) {
				$roles[ $user_id ] = $stored[ $user_id ] ?? 'unknown';
			}
			return $roles;
		}

		// A get_user_metadata filter is hooked: load the users as WP_User reads them.
		cache_users( $user_ids );

		$roles = array();
		foreach ( $user_ids as $user_id ) {
			$user = get_userdata( $user_id );
			if ( $user ) {
				$roles[ $user_id ] = ! empty( $user->roles ) ? (string) reset( $user->roles ) : 'unknown';
			}
		}
		return $roles;
	}

	/**
	 * Compute completion KPIs for every active Ack Campaign.
	 *
	 * For each campaign: tallies required and acknowledged (user, document) pairs
	 * across its documents' REQUIRED audiences, from the shared context (campaign
	 * documents are resolved in the same batch as the required ones). Returns an
	 * empty array when no campaigns exist so the view section is simply omitted.
	 *
	 * A campaign whose documents require nobody (none assigned, or audiences that
	 * resolve to nobody) has no data: its percentage is null, never 100.
	 *
	 * @param array $context Context from build_kpi_context().
	 * @return array<int, array{id:int, name:string, due_date:string, doc_count:int, required:int, acked:int, percentage:?float}>
	 */
	private function compute_campaign_kpis( array $context ): array {
		$out = array();
		foreach ( $context['campaigns'] as $campaign_id => $campaign ) {
			$required = 0;
			$acked    = 0;
			foreach ( $campaign['doc_ids'] as $doc_id ) {
				$audience  = $context['required'][ $doc_id ] ?? array();
				$required += count( $audience );
				$acked    += self::count_valid( $context, $doc_id, $audience );
			}

			$out[] = array(
				'id'         => (int) $campaign_id,
				'name'       => $campaign['term']->name,
				'due_date'   => \Dpma\Ack_Campaigns::get_campaign_due_date( (int) $campaign_id ),
				'doc_count'  => count( $campaign['doc_ids'] ),
				'required'   => $required,
				'acked'      => $acked,
				'percentage' => Compliance_Rate::percent( $acked, $required ),
			);
		}

		return $out;
	}

	/**
	 * Acks expiring within the EXPIRING_SOON_DAYS window: the most imminent
	 * LIST_LIMIT that still describe a current, required, version-valid
	 * acknowledgement of an in-force document.
	 *
	 * @param int[]                  $doc_ids  In-force, ack-required document IDs (the KPI context's).
	 * @param array<int, int[]>|null $required Document ID => required user IDs (the KPI context's), or null to test each row alone.
	 * @return array{rows: array<int, object>, more: bool}
	 */
	private function fetch_expiring_soon( array $doc_ids, ?array $required = null ): array {
		// A version-invalidated row means the user is outstanding, not "expiring".
		return $this->fill_list( 'expiring', $doc_ids, $required );
	}

	/**
	 * Acks already expired (expires_at < now): the LIST_LIMIT most recently
	 * expired that still describe a current, required acknowledgement of an
	 * in-force document.
	 *
	 * @param int[]                  $doc_ids  In-force, ack-required document IDs (the KPI context's).
	 * @param array<int, int[]>|null $required Document ID => required user IDs (the KPI context's), or null to test each row alone.
	 * @return array{rows: array<int, object>, more: bool}
	 */
	private function fetch_overdue( array $doc_ids, ?array $required = null ): array {
		return $this->fill_list( 'overdue', $doc_ids, $required );
	}

	/**
	 * F-S4-02 — fill a list to LIST_LIMIT rows that pass the per-user checks.
	 *
	 * The SQL restricts candidates to the in-force, ack-required documents (so a
	 * retired, draft or trashed document's rows never take a slot) and to each
	 * pair's latest row. The per-user checks (still required of the user, may
	 * view, version-valid for "expiring") cannot be expressed in SQL, so
	 * candidates are read a page at a time, in the list's order, until one row
	 * beyond LIST_LIMIT survives or the candidates run out: the list is the
	 * LIST_LIMIT most urgent surviving rows, never fewer because rows dropped
	 * after a LIMIT, and `more` is exact.
	 *
	 * F-S16-01 — the pages follow a keyset cursor on (expires_at, id), so a page
	 * costs the same however deep the walk is, and the walk stops after
	 * LIST_MAX_PAGES: a list cut by that ceiling reports `more`, so the
	 * truncation shows. The KPI build passes the context's required sets, which
	 * lets a row for a user no longer required (a departed user's expired rows
	 * stay in the table) be dropped by membership, without the per-row
	 * obligation predicate.
	 *
	 * @param string                 $kind     'expiring' or 'overdue'.
	 * @param int[]                  $doc_ids  In-force, ack-required document IDs.
	 * @param array<int, int[]>|null $required Document ID => required user IDs, or null to test each row alone.
	 * @return array{rows: array<int, object>, more: bool}
	 */
	private function fill_list( string $kind, array $doc_ids, ?array $required = null ): array {
		$doc_ids = array_values( array_unique( array_filter( array_map( 'intval', $doc_ids ) ) ) );
		if ( empty( $doc_ids ) ) {
			return array(
				'rows' => array(),
				'more' => false,
			);
		}

		$kept   = array();
		$sets   = array();
		$cursor = null;
		$pages  = 0;
		$more   = false;
		do {
			$page = $this->fetch_list_page( $kind, $doc_ids, $cursor );
			++$pages;
			if ( array() !== $page ) {
				$cursor = end( $page );
			}
			$this->prime_list_page( $page );
			$kept = array_merge( $kept, $this->keep_current_required_rows( $page, 'expiring' === $kind, $required, $sets ) );

			$surplus    = count( $kept ) > self::LIST_LIMIT;
			$may_remain = self::LIST_PAGE === count( $page );
			// Out of pages with candidates still unread: the list may hold more than it found.
			$capped = ! $surplus && $may_remain && $pages >= self::LIST_MAX_PAGES;
			$more   = $surplus || $capped;
		} while ( ! $more && $may_remain );

		return array(
			'rows' => array_slice( $kept, 0, self::LIST_LIMIT ),
			'more' => $more,
		);
	}

	/**
	 * One page of list candidates: latest rows of the given documents, in the
	 * list's order (`id` breaks ties so pages never overlap).
	 *
	 * The page after the first starts past the last row of the one before, by
	 * the ORDER BY key (`expires_at`, `id`): `>` in the expiring list's ascending
	 * order, `<` in the overdue list's descending order.
	 *
	 * @param string      $kind    'expiring' or 'overdue'.
	 * @param int[]       $doc_ids Document IDs (non-empty).
	 * @param object|null $after   Last row of the previous page, or null for the first page.
	 * @return array<int, object>
	 */
	private function fetch_list_page( string $kind, array $doc_ids, ?object $after = null ): array {
		global $wpdb;

		// Raw table name — bound via %i below (no esc_sql; %i quotes it).
		$ack_table = $wpdb->prefix . 'dpma_acknowledgements';
		$now       = \Dpma\Acknowledgements::expiry_cutoff_sql();
		// The rows are cached in the KPI transient every administrator shares, so
		// the SELECTs name only the columns the view and keep_current_required_rows()
		// read (not role_at_ack: PV-F-S12-02).
		// Both queries keep only each pair's latest row (the NOT EXISTS probe, with
		// the id tie-break — the read model's rule); the probe binds one extra %i.
		// The keyset cursor is the last row of the previous page. The first page binds a
		// cursor past every row (the oldest datetime and id 0 for the ascending list, the
		// newest and the largest id for the descending one), so one statement serves every page.
		if ( null !== $after ) {
			$cursor_args = array( (string) $after->expires_at, (string) $after->expires_at, (int) $after->id );
		} elseif ( 'expiring' === $kind ) {
			$cursor_args = array( '1000-01-01 00:00:00', '1000-01-01 00:00:00', 0 );
		} else {
			$cursor_args = array( '9999-12-31 23:59:59', '9999-12-31 23:59:59', PHP_INT_MAX );
		}

		if ( 'expiring' === $kind ) {
			// Stored values are UTC: the window end is parsed from the cutoff, never strtotime().
			$cutoff = \Dpma\Clock::parse_utc( $now );
			if ( null === $cutoff ) {
				return array();
			}
			$threshold = $cutoff->modify( '+' . self::EXPIRING_SOON_DAYS . ' days' )->format( 'Y-m-d H:i:s' );
			$args      = array_merge( array( $ack_table, $now, $threshold ), $doc_ids, $cursor_args, array( $ack_table, self::LIST_PAGE ) );

			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table that is not object-cacheable. Tables (outer + the latest-row probe) via %i, dates via %s, the page via %d; the IN list is a run of literal %d tokens, the keyset cursor via %s/%d, and the args are passed as one array.
			return (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT a.id, a.user_id, a.document_id, a.version, a.acknowledged_at, a.expires_at
					 FROM %i a
					 WHERE a.expires_at IS NOT NULL
					   AND a.expires_at > %s
					   AND a.expires_at <= %s
					   AND a.document_id IN (' . implode( ', ', array_fill( 0, count( $doc_ids ), '%d' ) ) . ')
					   AND ( a.expires_at > %s OR ( a.expires_at = %s AND a.id > %d ) )
					   AND NOT EXISTS (
					       SELECT 1 FROM %i newer
					       WHERE newer.document_id = a.document_id
					         AND newer.user_id = a.user_id
					         AND ( newer.acknowledged_at > a.acknowledged_at
					             OR ( newer.acknowledged_at = a.acknowledged_at AND newer.id > a.id ) )
					   )
					 ORDER BY a.expires_at ASC, a.id ASC
					 LIMIT %d',
					$args
				)
			);
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		$args = array_merge( array( $ack_table, $now ), $doc_ids, $cursor_args, array( $ack_table, self::LIST_PAGE ) );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table that is not object-cacheable. Tables (outer + the latest-row probe) via %i, the date via %s, the page via %d; the IN list is a run of literal %d tokens, the keyset cursor via %s/%d, and the args are passed as one array.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT a.id, a.user_id, a.document_id, a.version, a.acknowledged_at, a.expires_at
				 FROM %i a
				 WHERE a.expires_at IS NOT NULL
				   AND a.expires_at < %s
				   AND a.document_id IN (' . implode( ', ', array_fill( 0, count( $doc_ids ), '%d' ) ) . ')
				   AND ( a.expires_at < %s OR ( a.expires_at = %s AND a.id < %d ) )
				   AND NOT EXISTS (
				       SELECT 1 FROM %i newer
				       WHERE newer.document_id = a.document_id
				         AND newer.user_id = a.user_id
				         AND ( newer.acknowledged_at > a.acknowledged_at
				             OR ( newer.acknowledged_at = a.acknowledged_at AND newer.id > a.id ) )
				   )
				 ORDER BY a.expires_at DESC, a.id DESC
				 LIMIT %d',
				$args
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Prime what the per-user checks read for one page of candidates: the users
	 * (roles, for the audience and view tests) and the documents (row and meta,
	 * for the actionable and view tests), one query each.
	 *
	 * @param array<int, object> $rows Candidate rows.
	 * @return void
	 */
	private function prime_list_page( array $rows ): void {
		$user_ids = array();
		$doc_ids  = array();
		foreach ( $rows as $row ) {
			$user_ids[ (int) $row->user_id ]    = (int) $row->user_id;
			$doc_ids[ (int) $row->document_id ] = (int) $row->document_id;
		}
		if ( empty( $rows ) ) {
			return;
		}

		cache_users( array_values( $user_ids ) );
		// The rows are the context's documents: their meta keys are primed already.
		_prime_post_caches( array_values( $doc_ids ), false, false );
	}

	/**
	 * Drop list rows that no longer describe a user's current, required ack.
	 *
	 * The SQL already restricts to each (document, user) pair's latest row; this
	 * removes users who are no longer required and, for the expiring list, rows
	 * whose version is invalid for the document's current version.
	 *
	 * With the KPI context's required sets (F-S16-01) a row for a user outside the
	 * document's set is dropped by membership: the set is built by the rule
	 * user_must_acknowledge() applies, so the per-row predicate is spared the
	 * departed users' rows. It still decides every row that passes, because it also
	 * refuses a document whose effective date is ahead, which the set does not. And
	 * with a `dpma_user_must_acknowledge` listener hooked, which may also name a user
	 * outside the audience, membership is not used and every row meets the predicate.
	 *
	 * @param array<int, object>           $rows          Candidate rows (one page).
	 * @param bool                         $require_valid Drop version-invalid rows.
	 * @param array<int, int[]>|null       $required      Document ID => required user IDs, or null to test each row alone.
	 * @param array<int, array<int, true>> $sets      Document ID => its required users as a set (user ID => true), built on first use and kept across pages.
	 * @return array<int, object>
	 */
	private function keep_current_required_rows( array $rows, bool $require_valid, ?array $required = null, array &$sets = array() ): array {
		$acks = \Dpma\Acknowledgements::instance();
		$out  = array();
		$by_set = null !== $required && ! has_filter( 'dpma_user_must_acknowledge' );
		foreach ( $rows as $row ) {
			$doc  = (int) $row->document_id;
			$user = (int) $row->user_id;
			if ( $by_set ) {
				$sets[ $doc ] ??= array_fill_keys( array_map( 'intval', $required[ $doc ] ?? array() ), true );
				if ( ! isset( $sets[ $doc ][ $user ] ) ) {
					continue;
				}
			}
			if ( ! $acks->user_must_acknowledge( $doc, $user ) ) {
				continue;
			}
			if ( $require_valid && ! $acks->is_acknowledgement_version_valid( (string) $row->version, (string) get_post_meta( $doc, 'dpma_current_version', true ) ) ) {
				continue;
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Count the pending version approvals the current viewer's queue would list,
	 * when the queue is on offer to them.
	 *
	 * Asks the one resolver the Pending Approvals menu bubble and the dashboard
	 * widget use ({@see Pending_Approvals::viewer_pending_count_or_null()}), which
	 * applies the versioning switch, the queue capability and the
	 * viewer-scoped rule ({@see Pending_Approvals::get_pending_count_for_viewer()}).
	 * Zero when the queue is not on offer: the card's link needs the same capability.
	 *
	 * @return int
	 */
	private function count_pending_approvals_for_viewer(): int {
		return (int) ( Pending_Approvals::viewer_pending_count_or_null() ?? 0 );
	}

	/**
	 * Count documents past their review cycle date.
	 *
	 * Shared by the KPI and the dashboard widget (which caches it), so both count
	 * by the one predicate and the one query.
	 *
	 * @return int
	 */
	public static function count_review_overdue_documents(): int {
		$cpt = Content_Keys::document();

		$query = new \WP_Query(
			array(
				'post_type'             => $cpt,
				'post_status'           => 'publish',
				'posts_per_page'        => 1,
				'fields'                => 'ids',
				'no_found_rows'         => false,
				'dpma_apply_visibility' => false, // Shared cache: a system computation over every document, not a viewer render.
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Count-only: one id row and found_posts over the review-date predicate on the indexed dpma_next_review_date key; the dashboard caller caches it 5 minutes.
				'meta_query'            => self::review_overdue_meta_query(),
			)
		);

		$count = (int) $query->found_posts;
		wp_reset_postdata();

		return $count;
	}

	/**
	 * Document IDs that have dpma_ack_required = true.
	 *
	 * @return int[]
	 */
	private function get_required_document_ids(): array {
		$cpt = Content_Keys::document();

		// OOS-PERF-2: ack-required universe from the cached ID set (no per-render
		// scan, no ceiling). The WS6-A active-status filter is applied on the
		// bounded post__in set so KPIs still measure in-force policy only.
		$ack_required_ids = \Dpma\Acknowledgements::instance()->get_ack_required_document_ids();
		if ( empty( $ack_required_ids ) ) {
			return array();
		}

		$query = new \WP_Query(
			array(
				'post_type'             => $cpt,
				'post_status'           => 'publish',
				'post__in'              => $ack_required_ids,
				'posts_per_page'        => count( $ack_required_ids ),
				'fields'                => 'ids',
				'no_found_rows'         => true,
				'dpma_apply_visibility' => false, // Shared cache: a system computation over every document, not a viewer render.
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- active-status filter on the bounded post__in set.
				'meta_query'            => array(
					// WS6-A — retired (archived/superseded) documents are out of
					// active compliance scope: KPIs measure in-force policy only.
					\Dpma\Document_Status::active_meta_query(),
				),
			)
		);

		$ids = array_map( 'intval', (array) $query->posts );
		wp_reset_postdata();

		return $ids;
	}



	// -------------------------------------------------------------------------
	// CSV export
	// -------------------------------------------------------------------------

	/**
	 * Build one CSV data row from a compliance row, neutralising spreadsheet
	 * formula-injection in every author-controlled cell.
	 *
	 * The document title (and any other free-text cell) is author-controlled,
	 * so a value like `=HYPERLINK(...)` or a DDE payload would execute when the
	 * export is opened in Excel/Sheets/LibreOffice. Every cell is routed through
	 * {@see \Dpma\CSV_Safe::escape_cell()}, matching the plugin's other CSV
	 * exports (attestation evidence pack, per-user acknowledgement status).
	 *
	 * @param array<string,mixed> $row Compliance row from compute_per_document_compliance().
	 * @return array<int,string>       Formula-safe cells ready for fputcsv().
	 */
	private static function build_export_row( array $row ): array {
		// Classified on the counts, never on the rounded percentage: 1999 of 2000 is
		// not "Complete" (FREE-REG-L1). The band and its label are Compliance_Rate's,
		// the same words the screen shows.
		$status = Compliance_Rate::label( Compliance_Rate::band( (int) $row['acked'], (int) $row['required'] ) );

		return array_map(
			array( \Dpma\CSV_Safe::class, 'escape_cell' ),
			array(
				$row['doc_id'],
				$row['title'],
				$row['required'],
				$row['acked'],
				null === $row['pct'] ? '' : number_format( (float) $row['pct'], 1 ),
				$row['expiring_soon'],
				$row['overdue'],
				$status,
			)
		);
	}

	/**
	 * The CSV download as a section of the Evidence & Exports screen.
	 *
	 * Posts the same action and nonce as the title button on this screen, so one
	 * handler answers both. Prints the form only; the screen prints the heading.
	 *
	 * @return void
	 */
	public function render_export_section(): void {
		if ( ! current_user_can( 'dpma_view_analytics' ) ) {
			return;
		}

		if ( array() === $this->get_required_document_ids() ) {
			?>
			<div class="notice notice-info inline">
				<p><?php esc_html_e( 'No document requires acknowledgement yet, so there is nothing to summarise. Once one does, the CSV can be downloaded here.', 'dantian-policy-management' ); ?></p>
			</div>
			<?php
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="dpma_compliance_overview_csv">
			<?php wp_nonce_field( 'dpma_compliance_overview_csv' ); ?>
			<p>
				<button type="submit" class="button button-primary">
					<?php esc_html_e( 'Export compliance summary (CSV)', 'dantian-policy-management' ); ?>
				</button>
			</p>
		</form>
		<?php
	}

	/**
	 * Handle the compliance overview CSV download request.
	 *
	 * Triggered via admin-post.php?action=dpma_compliance_overview_csv.
	 * Streams a per-document compliance summary as a UTF-8 CSV and exits.
	 */
	public function handle_csv_export(): void {
		if ( ! current_user_can( 'dpma_view_analytics' ) ) {
			Refusal::deny( __( 'You do not have permission to export this report.', 'dantian-policy-management' ) );
		}

		check_admin_referer( 'dpma_compliance_overview_csv' );

		$rows     = $this->compute_per_document_compliance( $this->build_kpi_context( $this->get_required_document_ids(), false ) );
		$filename = 'compliance-overview-' . gmdate( 'Y-m-d' ) . '.csv';

		// Core's no-store headers (Cache-Control, Pragma, Expires): the download
		// holds compliance data and must not be kept by a browser or shared cache.
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		// `php://output` is the HTTP response stream. SplFileObject (via CSV_Safe)
		// streams the rows to it; the object closes it when released.
		$out = new \SplFileObject( 'php://output', 'w' );

		// BOM for Excel UTF-8 compatibility.
		$out->fwrite( "\xEF\xBB\xBF" );

		\Dpma\CSV_Safe::write_literal_row(
			$out,
			array(
				__( 'Document ID', 'dantian-policy-management' ),
				__( 'Document Title', 'dantian-policy-management' ),
				__( 'Required Users', 'dantian-policy-management' ),
				__( 'Acknowledged', 'dantian-policy-management' ),
				__( 'Compliance %', 'dantian-policy-management' ),
				__( 'Expiring (30 days)', 'dantian-policy-management' ),
				__( 'Overdue', 'dantian-policy-management' ),
				__( 'Status', 'dantian-policy-management' ),
			)
		);

		foreach ( $rows as $row ) {
			// build_export_row() already formula-escapes every cell, so this is the
			// literal writer — it still passes $escape explicitly.
			\Dpma\CSV_Safe::write_literal_row( $out, self::build_export_row( $row ) );
		}

		$out = null; // Closes the response stream.
		exit;
	}

	/**
	 * Per-document compliance rows for CSV export.
	 *
	 * Returns one row per acknowledgement-required document with required/acked
	 * counts, compliance percentage, expiring-soon count, and overdue count.
	 * Built from the same context as the KPIs, so the export and the dashboard
	 * cannot disagree.
	 *
	 * @param array $context Context from build_kpi_context().
	 * @return array<int, array{doc_id:int, title:string, required:int, acked:int, pct:?float, expiring_soon:int, overdue:int}>
	 */
	private function compute_per_document_compliance( array $context ): array {
		$audience_map = array();
		foreach ( $context['required_doc_ids'] as $doc_id ) {
			if ( ! empty( $context['required'][ $doc_id ] ) ) {
				$audience_map[ $doc_id ] = $context['required'][ $doc_id ];
			}
		}

		if ( empty( $audience_map ) ) {
			return array();
		}

		$doc_ids        = array_keys( $audience_map );
		$expiring_users = \Dpma\Acknowledgements::instance()->expiring_user_ids_by_doc( $doc_ids, self::EXPIRING_SOON_DAYS );
		$overdue_by_doc = $this->fetch_overdue_count_by_doc( $audience_map, $context['valid'] );

		// Every title in one query: the ID set carries no post objects, and the
		// bulk audience resolution primes meta only (PF-F14-3). D-2 (F-S5-03) — the
		// titles are the title filter's, for the viewer exporting: the export is
		// built per request, never from the shared KPI cache, so a document the
		// viewer may not see keeps its row and counts under the neutral label.
		$titles = \Dpma\Visibility::instance()->titles_for_viewer( $doc_ids );

		$rows = array();
		foreach ( $audience_map as $doc_id => $audience_ids ) {
			$required = count( $audience_ids );
			$acked    = self::count_valid( $context, $doc_id, $audience_ids );

			$rows[] = array(
				'doc_id'        => $doc_id,
				'title'         => $titles[ $doc_id ] ?? '',
				'required'      => $required,
				'acked'         => $acked,
				'pct'           => Compliance_Rate::percent( $acked, $required ),
				'expiring_soon' => self::count_expiring( $context, $doc_id, $audience_ids, $expiring_users[ $doc_id ] ?? array() ),
				'overdue'       => $overdue_by_doc[ $doc_id ] ?? 0,
			);
		}

		usort(
			$rows,
			static function ( array $a, array $b ): int {
				return Compliance_Rate::compare( $a['pct'], $b['pct'] );
			}
		);

		return $rows;
	}

	/**
	 * WS6-B2 — per-risk-tier compliance segmentation.
	 *
	 * Groups the per-document compliance rows by the document's risk rating.
	 * Deliberately NOT a blended weighted score: a single weighted percentage
	 * hides a critical-policy gap behind low-risk volume. The view renders the
	 * tiers as a table (critical highlighted) plus plain exposure counts.
	 *
	 * Reduces over the shared context directly: the CSV row builder it once
	 * reused added expiring/overdue aggregates and a title read per document that
	 * this table never shows (PF-F14-2). The risk-rating meta is already primed
	 * by build_kpi_context().
	 *
	 * @param array $context Context from build_kpi_context().
	 * @return array<string, array{docs:int, required:int, acked:int, pct:?float, outstanding_docs:int}> Tier slug => figures (labels are added by decorate_labels()).
	 */
	private function compute_risk_breakdown( array $context ): array {
		$rows = array();
		foreach ( $context['required_doc_ids'] as $doc_id ) {
			$audience = $context['required'][ $doc_id ] ?? array();
			if ( empty( $audience ) ) {
				continue;
			}
			$rows[] = array(
				'doc_id'   => $doc_id,
				'required' => count( $audience ),
				'acked'    => self::count_valid( $context, $doc_id, $audience ),
			);
		}
		if ( empty( $rows ) ) {
			return array();
		}

		// Tier slugs only: the label is added after the cache read (decorate_labels()).
		$tiers = array_keys( self::risk_tier_labels() );

		$out = array();
		foreach ( $tiers as $tier ) {
			$out[ $tier ] = array(
				'docs'             => 0,
				'required'         => 0,
				'acked'            => 0,
				'pct'              => null,
				'outstanding_docs' => 0,
			);
		}

		foreach ( $rows as $row ) {
			$risk = (string) get_post_meta( (int) $row['doc_id'], 'dpma_risk_rating', true );
			$tier = in_array( $risk, $tiers, true ) ? $risk : 'unrated';

			++$out[ $tier ]['docs'];
			$out[ $tier ]['required'] += (int) $row['required'];
			$out[ $tier ]['acked']    += (int) $row['acked'];
			if ( (int) $row['acked'] < (int) $row['required'] ) {
				++$out[ $tier ]['outstanding_docs'];
			}
		}

		// Tiers no document landed in are dropped, not reported at 100%.
		$out = array_filter( $out, static fn( array $data ): bool => $data['docs'] > 0 );
		foreach ( $out as $tier => $data ) {
			$out[ $tier ]['pct'] = Compliance_Rate::percent( $data['acked'], $data['required'] );
		}

		return $out;
	}

	/**
	 * Count outstanding ("overdue") acknowledgements for each document.
	 *
	 * Overdue = a user the document REQUIRES (it is in the document's audience)
	 * who has acknowledged it at some point but no longer holds a VALID
	 * acknowledgement — either it expired, or a document version bump invalidated
	 * it under the dpma_reack_trigger_level setting. The audience is the one the
	 * row's Required and Acknowledged columns count, so the figure cannot exceed
	 * Required - Acknowledged: a user who left the audience (re-roled, deleted,
	 * waived, no longer able to view) is not on the chase list. Validity is exactly
	 * the predicate Acknowledgements::get_valid_ack_user_ids_by_doc() applies, so the actionable "who to
	 * chase" count can never disagree with the compliance percentage it sits beside.
	 *
	 * OOS-4: this counted expires_at alone. Once ACC-1 made the headline number
	 * honest, a version-invalidated ack — whose expires_at may be far in the future,
	 * or NULL — was excluded from "acked" yet landed in NEITHER actionable column:
	 * the number moved, the list of people to chase did not. A version-invalidated
	 * ack is overdue, not "expiring soon"; the plugin has already invalidated it and
	 * emailed the user to redo it, so the requirement is outstanding now. The
	 * expiring-soon window stays purely date-based (a forward-looking warning).
	 *
	 * Version validity cannot be expressed in SQL — it depends on a site option and a
	 * semver comparison — so it is read from the one canonical model,
	 * Acknowledgements::get_valid_ack_user_ids_by_doc(): a pair is valid when its
	 * LATEST row is unexpired and version-valid, exactly has_valid_acknowledgement().
	 * A second local definition of "valid" is precisely the ACC-1 defect and is not
	 * reintroduced here (OOS-PERF-03: this once cleared a user on ANY valid row, so
	 * a pair with an older valid row and a newer invalid one disagreed with every
	 * other column).
	 *
	 * Counted per (document, user), never per row. The ack table is an append-only
	 * audit trail with no unique key on (user_id, document_id): the SQL lists the
	 * distinct (document, user) pairs that ever acknowledged, in keyset pages
	 * ordered by (document_id, user_id) so the audience (which can run to
	 * thousands of users) is never bound into SQL. Each pair is kept when its user
	 * is in the document's audience and not in the valid set. A user who is BOTH
	 * date-expired and version-invalidated is counted exactly once, and a user who
	 * has since re-acknowledged is off the chase list entirely.
	 *
	 * The valid sets are the caller's: build_kpi_context() read them once for every
	 * figure of the export, and its `valid` covers a superset of the documents, so
	 * the subtraction is exact and no second keyset scan of the valid model runs
	 * (F-S18-04).
	 *
	 * @param array<int, int[]>            $audience_by_doc Required user IDs by document ID (the context's `required`).
	 * @param array<int, array<int, true>> $valid_by_doc    Valid-acknowledgement sets by document (the context's `valid`).
	 * @return array<int, int> document_id => count of required users with no valid acknowledgement.
	 */
	private function fetch_overdue_count_by_doc( array $audience_by_doc, array $valid_by_doc ): array {
		$doc_ids = array_values( array_unique( array_map( 'intval', array_keys( $audience_by_doc ) ) ) );
		if ( empty( $doc_ids ) ) {
			return array();
		}

		global $wpdb;
		$ack_table = $wpdb->prefix . 'dpma_acknowledgements'; // bound via %i below (no esc_sql; %i quotes the identifier).
		$page_rows = max( 1, $this->overdue_pair_page_rows );
		$out       = array();

		foreach ( array_chunk( $doc_ids, self::OVERDUE_DOC_CHUNK ) as $chunk ) {
			$last_doc     = 0;
			$last_user    = 0;
			$audience     = array(); // user_id => true for the document being read; pairs arrive grouped by document.
			$audience_doc = null;

			do {
				$args = array_merge( array( $ack_table ), $chunk, array( $last_doc, $last_doc, $last_user, $page_rows ) );

				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table that is not object-cacheable. The table is bound via %i and every value via prepare(); the IN list is a run of literal %d tokens, so the args are passed as one array (WordPress.org's Plugin Check counts that array as a single replacement).
				// Every (document, user) pair that has ever acknowledged: the
				// candidates for "overdue". DISTINCT collapses the append-only
				// history to one pair; the keyset resumes after the last pair seen.
				$rows = (array) $wpdb->get_results(
					$wpdb->prepare(
						'SELECT DISTINCT document_id, user_id
						 FROM %i
						 WHERE document_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')
						   AND ( document_id > %d OR ( document_id = %d AND user_id > %d ) )
						 ORDER BY document_id, user_id
						 LIMIT %d',
						$args
					),
					ARRAY_A
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

				$fetched = count( $rows );

				foreach ( $rows as $row ) {
					$did = (int) $row['document_id'];
					$uid = (int) $row['user_id'];

					// The cursor advances over every pair read.
					$last_doc  = $did;
					$last_user = $uid;

					if ( $audience_doc !== $did ) {
						$audience_doc = $did;
						$audience     = array_fill_keys( array_map( 'intval', $audience_by_doc[ $did ] ?? array() ), true );
					}

					// $valid_by_doc holds the users whose LATEST row is currently valid — the
					// one validity read model every other overview column uses
					// (has_valid_acknowledgement()). A required user with a row and no valid
					// latest row is overdue.
					if ( isset( $audience[ $uid ] ) && ! isset( $valid_by_doc[ $did ][ $uid ] ) ) {
						$out[ $did ] = ( $out[ $did ] ?? 0 ) + 1;
					}
				}

				unset( $rows );
			} while ( $fetched >= $page_rows );
		}

		return $out;
	}
}
