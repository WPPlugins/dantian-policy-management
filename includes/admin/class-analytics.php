<?php
/**
 * Analytics Page
 *
 * @package Dpma
 */

namespace Dpma\Admin;

use Dpma\Clock;
use Dpma\Content_Keys;
use Dpma\Json_Island;
use Dpma\Plugin;
use Dpma\Refusal;
use Dpma\Request;
use Dpma\Visibility;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-refusal.php';

// This class is render-only: it performs NO state changes and reads NO $_POST data, so
// there is no nonce to verify (NonceVerification.Missing does not apply). The only request
// input is a handful of read-only $_GET display filters (period/date range/tab/role), each
// capability-gated by current_user_can( 'dpma_view_analytics' ) at the top of the render
// method and read through Dpma\Request — no NonceVerification suppression is used in this
// file, so any future $_GET/$_POST read added here WILL be flagged.

// This class issues many read-only analytics queries against plugin-owned custom
// tables. EVERY query is one entirely literal SQL string passed through a single
// $wpdb->prepare( $query, $args ) call: table/JOIN identifiers bind via the %i
// identifier placeholder (WP 6.2+), dates via %s, and the role filter via the fixed
// four-placeholder clause documented on Analytics::ROLE_FILTER_SQL. No variable —
// not even a pre-prepared fragment — is ever concatenated into a query string, so
// this file carries NO PreparedSQL suppression of any kind (it previously
// concatenated a separately-prepared role clause onto each query, which was safe but
// required a PreparedSQL.NotPrepared suppression at every call site and could
// not be verified by shape — by a linter or by a reviewer).
// The only per-query suppressions that remain are DirectQuery / NoCaching: direct
// reads of plugin-owned custom tables that are not object-cacheable. There is
// deliberately no file-wide suppression.

/**
 * Class Analytics
 *
 * Handles the search analytics dashboard.
 *
 * @phpstan-consistent-constructor
 */
class Analytics {

	/**
	 * The canonical role-filter clause appended to every analytics aggregate.
	 *
	 * Fixed four-placeholder arity; bind order is excluded-roles CSV,
	 * excluded-roles CSV, role, role. See {@see get_role_conditions()} for the
	 * NULL-semantics and index rationale.
	 *
	 * IMPORTANT — this constant is the documented reference form, NOT the string
	 * the queries use. Each query inlines the clause as a literal instead of
	 * concatenating this constant, because WPCS cannot trace a class constant
	 * into $wpdb->prepare() and reports `PreparedSQL.NotPrepared` on
	 * `'…' . self::ROLE_FILTER_SQL` (verified against the project ruleset). Using
	 * the constant would therefore reintroduce, at all ten call sites, exactly
	 * the suppression this rewrite exists to delete. AnalyticsRoleFilterTest
	 * asserts every inlined copy still matches this constant verbatim, so the two
	 * cannot drift.
	 *
	 * @var string
	 */
	protected const ROLE_FILTER_SQL = " AND ( %s = '' OR ( user_role IS NOT NULL AND NOT FIND_IN_SET( user_role, %s ) ) ) AND ( %s = '' OR user_role = %s )";

	/**
	 * Option holding the aggregate-cache generation (an integer).
	 *
	 * Every aggregate's cache key includes it (get_cached_aggregate()) and
	 * flush_aggregate_cache() bumps it, so one write orphans every cached
	 * aggregate at once, whatever its namespace or parameters. An option, not
	 * an object-cache last_changed salt: without a persistent object cache that
	 * salt is new on every request, which would turn the transient cache off.
	 *
	 * @var string
	 */
	public const CACHE_GEN_OPTION = 'dpma_analytics_cache_gen';

	/**
	 * Transient holding the distinct roles in the search log (filter dropdown).
	 *
	 * @var string
	 */
	private const ROLES_CACHE_KEY = 'dpma_analytics_roles';

	/**
	 * Per-request memo of role_is_identifying(), keyed by role, log and window.
	 *
	 * @var array<string,bool>
	 */
	private array $role_cohort_cache = array();

	/**
	 * Singleton instance. Protected for late-static-binding inheritance.
	 *
	 * @var static|null
	 */
	protected static ?Analytics $instance = null;

	/**
	 * Cached view-log table existence check for this request.
	 *
	 * @var bool|null
	 */
	protected static ?bool $view_logs_table_exists = null;

	/**
	 * Cached view-log row presence check for this request.
	 *
	 * @var bool|null
	 */
	protected static ?bool $view_logs_has_rows = null;

	/**
	 * Get singleton instance.
	 *
	 * @return static
	 * @since 1.0.0
	 */
	public static function instance(): static {
		if ( null === static::$instance ) {
			static::$instance = new static();
		}
		return static::$instance;
	}

	/**
	 * Constructor. Protected so subclasses can call parent::__construct().
	 *
	 * @since 1.0.0
	 */
	protected function __construct() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
	}

	/**
	 * Enqueue analytics assets
	 *
	 * @param string $hook Current admin page hook.
	 * @since 1.0.0
	 */
	public function enqueue_assets( string $hook ): void {
		// The hook prefix is locale-dependent; use a suffix check.
		if ( ! str_ends_with( $hook, '_page_dpma-analytics' ) ) {
			return;
		}

		// Enqueue lightweight analytics module (native canvas rendering).
		// analytics.js uses ES module import syntax; must be loaded as type="module".
		// By id only: the module is registered with its source, minified build and
		// dpma-config dependency in Plugin::register_script_modules().
		Plugin::enqueue_module( 'dpma-analytics' );

		// Pre-paint marker for the Top Searches overflow rows the module collapses
		// (assets/js/admin/disclosure-marker.js). It must run from
		// admin_enqueue_scripts to land in <head>; analytics.js marks it ready.
		Plugin::enqueue_head_marker( 'dpma-admin-disclosure-js-marker' );
	}

	/**
	 * Get table name
	 *
	 * @return string
	 * @since 1.0.0
	 */
	protected function get_table_name(): string {
		global $wpdb;
		// Raw table name (no esc_sql): it is bound through the %i identifier
		// placeholder at every query site. esc_sql() + %i would double-quote.
		return $wpdb->prefix . 'dpma_search_logs';
	}

	/**
	 * Build the bound values for the role filter appended to every analytics
	 * aggregate.
	 *
	 * Why this is shaped the way it is. The role filter used to be a
	 * variable-length `user_role NOT IN (%s, %s, …)` fragment built with
	 * array_fill(), prepared separately, and CONCATENATED onto each query's
	 * prepared string. That was safe (the fragment carried only literal
	 * placeholders) but it meant every query was assembled from two prepare()
	 * calls, which no static analyser — and no reviewer — can verify by shape,
	 * so every call site carried a `PreparedSQL.NotPrepared` suppression.
	 *
	 * The clause is now a compile-time constant ({@see ROLE_FILTER_SQL}) with a
	 * fixed four-placeholder arity, so every query is ONE literal SQL string
	 * passed through ONE $wpdb->prepare( $query, $args ) call with no variable
	 * ever reaching the SQL text. No suppressions remain.
	 *
	 * Anonymous visitors are logged as `'guest'` in all three logs: the search,
	 * view and download writers all store {@see \Dpma\View_Counter::primary_role()},
	 * which returns `'guest'` for a visitor with no role. So the three reports
	 * hold the same anonymous population and the clause treats it alike: `'guest'`
	 * is counted under All Roles unless the site lists it in
	 * `dpma_analytics_excluded_roles`, and selected on its own like any role.
	 *
	 * NULL appears only in legacy search-log rows, written by an older writer
	 * (the column is still `user_role VARCHAR(100) DEFAULT NULL` — see Activator).
	 * For those rows the clause preserves the previous NULL semantics exactly:
	 *   - no exclusions configured -> `'' = ''` is true, the branch short-circuits
	 *     and NULL rows are counted, exactly as when no fragment was appended;
	 *   - exclusions configured -> the explicit `user_role IS NOT NULL` reproduces
	 *     SQL's three-valued `NULL NOT IN (…)` result, which filtered NULL rows out;
	 *   - role filter empty -> short-circuits; role filter set -> `user_role = %s`,
	 *     which excludes NULL rows just as it did before.
	 * FIND_IN_SET replaces the dynamic IN() list because role slugs are
	 * sanitize_key()-normalised (`[a-z0-9_-]`) and so can never contain the comma
	 * that delimits the set. $wpdb->prepare() inlines bound values as SQL literals
	 * rather than issuing a server-side prepared statement, so MySQL constant-folds
	 * the `%s = ''` guards at optimisation time and the role-leading index of the
	 * table queried stays usable when a specific role is selected:
	 * `role_searched_idx (user_role, searched_at)` on the search log,
	 * `role_viewed_idx (user_role, viewed_at)` on the view log and
	 * `user_role_idx (user_role)` on the download log. The search log's index
	 * also serves the DISTINCT role scan in get_available_roles().
	 *
	 * Call sites bind the result as FOUR EXPLICIT arguments —
	 * `$rc['excluded'], $rc['excluded'], $rc['role'], $rc['role']` — rather than
	 * spreading an array. That is deliberate: a static check of the placeholder
	 * count sees `prepare( $sql, $args )` and `prepare( $sql, ...$args )` as a
	 * SINGLE replacement parameter and reports
	 * PreparedSQLPlaceholders.ReplacementsWrongNumber ("Found 1 replacement
	 * parameters, expected 7"). Because this clause has fixed arity, every
	 * argument can be passed individually and the count verifies statically — no
	 * suppression required.
	 *
	 * @param string $role Dashboard role filter (single slug, or empty for all).
	 * @return array{excluded:string,role:string} Values bound into ROLE_FILTER_SQL.
	 * @since 1.0.0
	 */
	protected function get_role_conditions( string $role = '' ): array {
		$excluded = get_option( 'dpma_analytics_excluded_roles', array() );
		$excluded = is_array( $excluded ) ? array_map( 'sanitize_key', $excluded ) : array();
		// Defensive: sanitize_key() cannot emit a comma, so no element can smuggle
		// an extra member into the FIND_IN_SET set. Empty entries are dropped so a
		// stray '' cannot match a NULL-coalesced column.
		$excluded_csv = implode( ',', array_filter( $excluded ) );

		return array(
			'excluded' => $excluded_csv,
			'role'     => $role,
		);
	}

	/**
	 * Resolve the per-role report filter from the request.
	 *
	 * Empty means "all roles" — the correct default, but it must come from the
	 * request, not a hard-coded assignment. See AnalyticsRoleFilterGuardTest.
	 *
	 * The slug is also part of every aggregate's transient key, so it is limited
	 * to a role that can exist: a registered role, "guest", or one found in the
	 * search log (a role since removed — the same set the filter dropdown offers).
	 * Anything else is "all roles", which bounds the key space the way
	 * {@see self::is_valid_ymd()} bounds the dates.
	 *
	 * @return string Sanitised role slug, or '' for all roles.
	 * @since 1.0.0
	 */
	protected function resolve_request_role(): string {
		$role = Request::get_key( 'role' );

		if ( '' === $role || wp_roles()->is_role( $role ) ) {
			return $role;
		}

		return in_array( $role, $this->get_available_roles(), true ) ? $role : '';
	}

	/**
	 * A logged role slug as the label an operator recognises.
	 *
	 * Registered roles show their translated display name. Guests are logged
	 * under the slug "guest", which is not a registered role. A role that has
	 * since been removed falls back to its slug so the row is not blank.
	 *
	 * @param string               $slug  Logged role slug.
	 * @param array<string,string> $names Registered role names, keyed by slug.
	 * @return string
	 * @since 1.0.0
	 */
	protected function role_display_name( string $slug, array $names ): string {
		if ( '' === $slug || 'guest' === $slug ) {
			return __( 'Guest', 'dantian-policy-management' );
		}

		return isset( $names[ $slug ] ) ? translate_user_role( $names[ $slug ] ) : ucfirst( $slug );
	}

	/**
	 * Whether a role filter names so few people that it would identify them.
	 *
	 * The search log keeps the person's role when "Track Search User Identity" is
	 * off. A role with one holder is therefore that person, and listing the query
	 * text of that role's searches shows what one named person looked for. A role
	 * held by fewer than three people by default
	 * ({@see self::min_role_cohort()}) is treated the same way: the screen then
	 * shows counts only. Storage is unchanged and the disclosure says so. The same
	 * rule withholds the per-document view and download reports and the per-day
	 * search, view and download series (PV-F-S13-01, F-S4-01), which would
	 * otherwise show what one named person opened and when they searched.
	 *
	 * "Guest" is never identifying: guests are anonymous visitors, not a role with
	 * holders. "All roles" is the whole site minus the roles excluded from the
	 * analytics (`dpma_analytics_excluded_roles`): when the people left in the
	 * reports number fewer than the minimum, the all-roles view is as identifying as
	 * a one-person role, so it is withheld the same way (F-S4-03). A role nobody
	 * holds any more cannot be shown to have been a crowd, so it counts as
	 * identifying.
	 *
	 * The count above is of accounts, but the reports also hold the anonymous
	 * population (all three logs record `guest`). So on All Roles, when `guest` is
	 * not excluded from the analytics and the report's own log holds a guest row in
	 * the window, the view is not one person's reading and is shown (F-S15-03,
	 * D0076). Any guest row lifts it; a site with no guest rows in that log and
	 * window stays withheld. Guest rows in another log do not count: each report
	 * reads its own.
	 *
	 * @param string $role Role slug from the dashboard filter ('' = all roles).
	 * @param string $log  The log the report reads: 'search', 'view' or 'download'.
	 * @param string $from Window start, UTC `Y-m-d H:i:s` (see {@see self::get_date_range()}).
	 * @param string $to   Window end, UTC `Y-m-d H:i:s`.
	 * @return bool True when query text and per-document reports must be withheld for this filter.
	 * @since 1.0.0
	 */
	protected function role_is_identifying( string $role, string $log = 'search', string $from = '', string $to = '' ): bool {
		if ( 'guest' === $role ) {
			return false;
		}

		$memo_key = $role . '|' . $log . '|' . $from . '|' . $to;
		if ( isset( $this->role_cohort_cache[ $memo_key ] ) ) {
			return $this->role_cohort_cache[ $memo_key ];
		}

		$minimum = $this->min_role_cohort( $role );

		$query = array(
			'fields'      => 'ID',
			'number'      => $minimum,
			'count_total' => false,
		);
		if ( '' === $role ) {
			// All Roles is every role not excluded from the analytics; the exclusion
			// list is read the way the aggregates read it, so the two cannot differ.
			$query['role__not_in'] = array_values( array_filter( explode( ',', (string) $this->get_role_conditions( '' )['excluded'] ) ) );
		} else {
			$query['role'] = $role;
		}

		// Bounded: at most $minimum IDs are read, however large the cohort is.
		$holders = get_users( $query );

		$identifying = count( is_array( $holders ) ? $holders : array() ) < $minimum;

		// The accounts alone are too few. Guests are people too: when the site keeps
		// them in the reports and this log recorded one in the window, the view is
		// not a single person's reading.
		if ( $identifying && '' === $role && $this->log_has_guest_rows( $log, $from, $to ) ) {
			$identifying = false;
		}

		$this->role_cohort_cache[ $memo_key ] = $identifying;
		return $identifying;
	}

	/**
	 * Whether a report's log holds a guest row in the window, with guests counted
	 * in the reports.
	 *
	 * One bounded existence read on the role-leading index of the log. Guests the
	 * site lists in `dpma_analytics_excluded_roles` are not in the reports, so
	 * their rows do not count. The answer is cached like the aggregates, so
	 * erasing or purging rows retires it with them.
	 *
	 * @param string $log  The log the report reads: 'search', 'view' or 'download'.
	 * @param string $from Window start, UTC `Y-m-d H:i:s`.
	 * @param string $to   Window end, UTC `Y-m-d H:i:s`.
	 * @return bool
	 * @since 1.0.0
	 */
	private function log_has_guest_rows( string $log, string $from, string $to ): bool {
		if ( in_array( 'guest', explode( ',', (string) $this->get_role_conditions( '' )['excluded'] ), true ) ) {
			return false;
		}

		// Table and date column are fixed per log, never taken from the request.
		if ( 'view' === $log ) {
			$exists = $this->view_logs_table_exists();
			$table  = $this->get_view_table_name();
			$column = 'viewed_at';
		} elseif ( 'download' === $log ) {
			$exists = $this->download_logs_table_exists();
			$table  = $this->get_download_table_name();
			$column = 'downloaded_at';
		} else {
			$exists = true;
			$table  = $this->get_table_name();
			$column = 'searched_at';
		}

		if ( ! $exists ) {
			return false;
		}

		global $wpdb;
		$found = $this->get_cached_aggregate(
			'guest_rows',
			array( $log, $from, $to ),
			static function () use ( $wpdb, $table, $column, $from, $to ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned custom table; one existence read, cached via get_cached_aggregate().
				return null === $wpdb->get_var(
					$wpdb->prepare( "SELECT 1 FROM %i WHERE user_role = 'guest' AND %i BETWEEN %s AND %s LIMIT 1", $table, $column, $from, $to )
				) ? 0 : 1;
			}
		);

		return 1 === (int) $found;
	}

	/**
	 * The smallest number of people a role filter must cover before the
	 * analytics screen shows the detail behind it.
	 *
	 * One source for {@see self::role_is_identifying()} and the note that
	 * explains the withholding, so the note states the minimum that was applied
	 * rather than the default (F-S4-02).
	 *
	 * @param string $role Role slug from the dashboard filter ('' = all roles).
	 * @return int The minimum cohort, never below 1.
	 * @since 1.0.0
	 */
	protected function min_role_cohort( string $role ): int {
		/**
		 * Filters the smallest number of people a role filter must cover before
		 * the analytics screen lists the search text behind it.
		 *
		 * @since 1.0.0
		 *
		 * @param int    $minimum Default 3. Values below 1 are treated as 1.
		 * @param string $role    The role being filtered ('' = All Roles: everyone whose role is not excluded from the analytics).
		 */
		return max( 1, absint( apply_filters( 'dpma_analytics_min_role_cohort', 3, $role ) ) );
	}

	/**
	 * The note shown in place of a query-text, view or download report for a
	 * small-cohort role.
	 *
	 * @param string $role Role slug from the dashboard filter ('' = all roles).
	 * @since 1.0.0
	 */
	protected function render_small_cohort_note( string $role = '' ): void {
		$minimum = $this->min_role_cohort( $role );

		// The all-roles cohort is small when the excluded roles leave fewer than
		// the minimum, so "choose All Roles" would be no way out of it (F-S4-03).
		$note = '' === $role
			? sprintf(
				/* translators: %s: the smallest number of people a role filter must cover before the detail is shown. */
				_n(
					'The roles included in these reports have fewer than %s person between them, and no guest activity is included for this period, so what they searched for, viewed and downloaded is not listed: it could identify one person. The overview counts above still include them.',
					'The roles included in these reports have fewer than %s people between them, and no guest activity is included for this period, so what they searched for, viewed and downloaded is not listed: it could identify one person. The overview counts above still include them.',
					$minimum,
					'dantian-policy-management'
				),
				number_format_i18n( $minimum )
			)
			: sprintf(
				/* translators: %s: the smallest number of people a role filter must cover before the detail is shown. */
				_n(
					'This role has fewer than %s person, so what they searched for, viewed and downloaded is not listed: it could identify one person. The overview counts above still include them. Choose All Roles to see the detail.',
					'This role has fewer than %s people, so what they searched for, viewed and downloaded is not listed: it could identify one person. The overview counts above still include them. Choose All Roles to see the detail.',
					$minimum,
					'dantian-policy-management'
				),
				number_format_i18n( $minimum )
			);
		echo '<p class="description">' . esc_html( $note ) . '</p>';
	}

	/**
	 * Distinct user roles present in the search log, for the filter dropdown,
	 * plus `guest`.
	 *
	 * Guest is always offered: the view and download logs record guests whether
	 * or not the search log does, and search logging is off by default. It is the
	 * dropdown's caller that removes a role the site excludes from the analytics.
	 *
	 * @return string[] Role slugs.
	 * @since 1.0.0
	 */
	protected function get_available_roles(): array {
		// The role set changes only when a new role first performs a search, so
		// a stale-for-an-hour filter dropdown is harmless.
		$cache_key = self::ROLES_CACHE_KEY;
		$cached    = get_transient( $cache_key );
		if ( is_array( $cached ) ) {
			return $this->with_guest_role( $cached );
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned custom table, not object-cacheable; identifier bound via %i; result cached in the transient below.
		$roles = $wpdb->get_col(
			$wpdb->prepare( "SELECT DISTINCT user_role FROM %i WHERE user_role != '' ORDER BY user_role ASC", $this->get_table_name() )
		);
		$roles = is_array( $roles ) ? array_map( 'sanitize_key', $roles ) : array();

		set_transient( $cache_key, $roles, HOUR_IN_SECONDS );
		return $this->with_guest_role( $roles );
	}

	/**
	 * A role list with `guest` in it once, in slug order.
	 *
	 * @param string[] $roles Role slugs.
	 * @return string[]
	 * @since 1.0.0
	 */
	private function with_guest_role( array $roles ): array {
		$roles[] = 'guest';
		$roles   = array_values( array_unique( $roles ) );
		sort( $roles );
		return $roles;
	}

	/**
	 * Get the frontend hub page URL for search links.
	 *
	 * @return string Hub page permalink or empty string if not configured.
	 * @since 1.0.0
	 */
	protected function get_hub_search_base_url(): string {
		$hub_page_id = (int) get_option( 'dpma_hub_page', 0 );
		if ( ! $hub_page_id ) {
			return '';
		}
		$permalink = get_permalink( $hub_page_id );
		return $permalink ? (string) $permalink : '';
	}

	/**
	 * Render a search query as a clickable link to the frontend hub, or plain text fallback.
	 *
	 * @param string $query   The search query text.
	 * @param string $hub_url The hub page base URL (empty = plain text fallback).
	 * @return string Escaped HTML — either an anchor element or plain text.
	 * @since 1.0.0
	 */
	protected function render_search_query_link( string $query, string $hub_url ): string {
		if ( empty( $hub_url ) ) {
			return esc_html( $query );
		}
		$search_url = add_query_arg( 'dpma_search', rawurlencode( $query ), $hub_url );
		return sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( $search_url ),
			esc_html( $query )
		);
	}

	/**
	 * Is this a real calendar date in Y-m-d form?
	 *
	 * DateTimeImmutable::createFromFormat() alone is not enough — it is lenient
	 * and happily resolves '2026-02-31' to 3 March. Formatting the result back
	 * and comparing is what rejects a date that does not exist.
	 *
	 * @param string $value Candidate date string.
	 * @return bool
	 */
	protected static function is_valid_ymd( string $value ): bool {
		if ( '' === $value ) {
			return false;
		}

		$date = \DateTimeImmutable::createFromFormat( 'Y-m-d', $value );

		return $date instanceof \DateTimeImmutable && $date->format( 'Y-m-d' ) === $value;
	}

	/**
	 * Longest custom date range, in calendar years from its start date.
	 *
	 * A long range is plotted by ISO week, so the bucket count follows the span
	 * asked for rather than the data held. Ten years is at most about 520 weekly
	 * points; without a limit a mistyped year (`0025`) asks for ~100,000 and the
	 * walk runs out of memory (S21-01). A longer range is refused and the page
	 * falls back to the preset period.
	 *
	 * @var int
	 */
	protected const MAX_CUSTOM_RANGE_YEARS = 10;

	/**
	 * How a request's custom date range resolves: usable, rejected, or absent.
	 *
	 * The one predicate behind both the query window ({@see self::get_date_range()})
	 * and the filter form ({@see self::render_page()}), so what the form claims and
	 * what the cards report cannot disagree. A range is usable only when both
	 * bounds are real `Y-m-d` dates, the start is not after the end (an inverted
	 * range matches nothing; it is treated as invalid, not as empty) and the end is
	 * no later than {@see self::MAX_CUSTOM_RANGE_YEARS} years after the start.
	 * "Rejected" means the visitor supplied at least one bound and the range is
	 * not usable, so the page can say it fell back to the preset period.
	 * "Too long" is the one rejected case where both bounds are real and in order,
	 * so the page can name the right reason.
	 *
	 * @param string $date_from Requested start date.
	 * @param string $date_to   Requested end date.
	 * @return array{custom:bool,rejected:bool,too_long:bool}
	 */
	protected static function resolve_custom_range( string $date_from, string $date_to ): array {
		$ordered  = self::is_valid_ymd( $date_from ) && self::is_valid_ymd( $date_to ) && $date_from <= $date_to;
		$too_long = false;

		if ( $ordered ) {
			$start    = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date_from, new \DateTimeZone( 'UTC' ) );
			$end      = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date_to, new \DateTimeZone( 'UTC' ) );
			$too_long = ! $start instanceof \DateTimeImmutable
				|| ! $end instanceof \DateTimeImmutable
				|| $end > $start->modify( '+' . self::MAX_CUSTOM_RANGE_YEARS . ' years' );
		}

		$custom = $ordered && ! $too_long;

		return array(
			'custom'   => $custom,
			'rejected' => ! $custom && ( '' !== $date_from || '' !== $date_to ),
			'too_long' => $too_long,
		);
	}

	/**
	 * Print the notice shown when a requested date range was not usable.
	 *
	 * @param string $period   The preset period the page fell back to (already normalised).
	 * @param bool   $too_long Whether the range was well formed but longer than the limit.
	 * @return void
	 */
	protected function render_rejected_range_notice( string $period, bool $too_long = false ): void {
		$days = absint( $period );
		?>
		<div class="notice notice-warning inline">
			<p>
				<?php
				if ( $too_long ) {
					// The "10 years" in these strings is self::MAX_CUSTOM_RANGE_YEARS; a test pins the two together.
					echo esc_html(
						sprintf(
							/* translators: %d: number of days in the period the page fell back to. */
							_n(
								'The date range is longer than 10 years, so the last %d day is shown. Choose a range of 10 years or less.',
								'The date range is longer than 10 years, so the last %d days are shown. Choose a range of 10 years or less.',
								$days,
								'dantian-policy-management'
							),
							$days
						)
					);
				} else {
					echo esc_html(
						sprintf(
							/* translators: %d: number of days in the period the page fell back to. */
							_n(
								'The date range was not valid, so the last %d day is shown. Choose a start date that is not after the end date.',
								'The date range was not valid, so the last %d days are shown. Choose a start date that is not after the end date.',
								$days,
								'dantian-policy-management'
							),
							$days
						)
					);
				}
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * Whether the Visitors metric can be measured.
	 *
	 * Unique visitors need a stored user ID, which is only recorded when
	 * identity tracking is on (privacy default: off). Without it every view
	 * counts as its own visitor, so Visitors would always equal Views.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public function visitors_metric_available(): bool {
		return (bool) get_option( 'dpma_view_log_user_id', false );
	}

	/**
	 * Notice on the search reports while search logging is off (PV-F-S21-05).
	 *
	 * A new site starts with logging off, so empty search reports there mean
	 * "nothing is recorded", not "nobody searched". An absent option reads as
	 * on, as every reader of it does. The settings link is offered only to a
	 * user who can change the setting.
	 *
	 * @return void
	 */
	protected function render_search_logging_off_notice(): void {
		if ( get_option( 'dpma_enable_search_logging', false ) ) {
			return;
		}

		echo '<div class="notice notice-info inline"><p>';
		if ( current_user_can( 'dpma_manage_settings' ) ) {
			echo wp_kses(
				sprintf(
					/* translators: %s: link to the Settings → Access & Privacy tab, where Enable Search Logging is. */
					__( 'Search logging is off, so searches are not being recorded and these reports show only searches logged while it was on. Turn on Enable Search Logging under %s to start collecting them.', 'dantian-policy-management' ),
					'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=privacy' ) ) . '">' . esc_html__( 'Settings → Access & Privacy', 'dantian-policy-management' ) . '</a>'
				),
				array(
					'a' => array( 'href' => array() ),
				)
			);
		} else {
			esc_html_e( 'Search logging is off, so searches are not being recorded and these reports show only searches logged while it was on.', 'dantian-policy-management' );
		}
		echo '</p></div>';
	}

	/**
	 * Note shown where Visitors is hidden because identity tracking is off.
	 *
	 * @since 1.0.0
	 */
	protected function render_visitors_unavailable_note(): void {
		$url = admin_url( 'admin.php?page=dpma-settings&tab=privacy' );
		echo '<p class="description">' . wp_kses(
			sprintf(
				/* translators: %s: link to the Analytics & Data Retention settings. */
				__( 'Unique visitors are counted only when identity tracking is on (%s).', 'dantian-policy-management' ),
				'<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings → Access & Privacy → Analytics & Data Retention', 'dantian-policy-management' ) . '</a>'
			),
			array(
				'a' => array( 'href' => array() ),
			)
		) . '</p>';
	}

	/**
	 * The quick-period values the selector offers, in days.
	 *
	 * @var string[]
	 */
	protected const PERIODS = array( '7', '30', '90', '365' );

	/**
	 * Longest window (in site-local days) a trend is plotted by day.
	 *
	 * About three months: the 7, 30 and 90-day presets stay daily. A longer window
	 * (the 365-day preset, or a custom range of any span) is plotted by ISO week,
	 * so a chart and its table stay about 53 rows a year rather than one per day
	 * (F-S15-01, owner decision P-5).
	 *
	 * @var int
	 */
	protected const WEEKLY_TREND_ABOVE_DAYS = 92;

	/**
	 * Limit a requested quick period to the values the selector offers.
	 *
	 * The period reaches the transient key and the date maths, so an arbitrary
	 * integer would mint a new set of cached aggregates per value (the same
	 * unbounded key space the custom-range validation closes) and a very large
	 * one overflows strtotime(). Anything not offered is the 30-day default.
	 *
	 * @param string $period Requested period.
	 * @return string One of PERIODS.
	 */
	protected static function normalise_period( string $period ): string {
		return in_array( $period, self::PERIODS, true ) ? $period : '30';
	}

	/**
	 * Get date range for queries
	 *
	 * @param string $period    Time period in days.
	 * @param string $date_from Custom start date (Y-m-d format).
	 * @param string $date_to   Custom end date (Y-m-d format).
	 * @return array Array with 'from' and 'to' dates in MySQL format.
	 * @since 1.0.0
	 */
	protected function get_date_range( string $period, string $date_from = '', string $date_to = '' ): array {
		// UTC, to match the columns being queried.
		//
		// Every plugin-owned DATETIME column is stored on UTC, so log_search()
		// and log_view() store UTC and a site-local bound would be off by the
		// site's offset. On the plugin's
		// primary market (UTC+12/+13) that is up to 13 hours of the wrong rows.
		//
		// The operator still THINKS in site-local calendar days — they picked
		// "1 March" meaning their 1 March — so the bounds are built from the
		// site-local day and then converted, rather than being computed in UTC
		// from the start.
		//
		// Both bounds must be REAL Y-m-d dates, not merely non-empty. These
		// values reach the cache key via the range array, so accepting arbitrary
		// text let any dpma_view_analytics holder mint unlimited distinct
		// transient rows by varying the parameter — each miss running the full
		// aggregate. Validating here bounds the key space to the set of legal
		// ranges, at the point the values enter the range rather than at each
		// of the call sites.
		if ( self::resolve_custom_range( $date_from, $date_to )['custom'] ) {
			return array(
				'from' => (string) get_gmt_from_date( $date_from . ' 00:00:00' ),
				'to'   => (string) get_gmt_from_date( $date_to . ' 23:59:59' ),
			);
		}

		// "Last N days" holds N calendar days, today included, so the window
		// opens N - 1 days back (a "-N days" start covered N + 1 days).
		$days   = absint( self::normalise_period( $period ) );
		$offset = max( 0, $days - 1 );

		return array(
			'from' => (string) get_gmt_from_date( wp_date( 'Y-m-d 00:00:00', strtotime( "-{$offset} days" ) ) ),
			'to'   => (string) get_gmt_from_date( wp_date( 'Y-m-d 23:59:59' ) ),
		);
	}

	/**
	 * Split a UTC window into runs that share one UTC offset in the site's timezone.
	 *
	 * The log columns are UTC but the operator reads days on the site calendar.
	 * MySQL can only do that conversion with a named-timezone table many hosts do
	 * not load, so the day is derived from a numeric offset instead
	 * (`DATE( col + INTERVAL n SECOND )`). One offset is only right between
	 * daylight-saving changes, so the window is cut at each transition inside it
	 * and every run gets the offset that applied during it.
	 *
	 * @param array{from:string,to:string} $range UTC bounds, `Y-m-d H:i:s`.
	 * @return array<int,array{from:string,to:string,offset:int}> Contiguous runs covering the window.
	 */
	protected function local_day_segments( array $range ): array {
		$tz   = wp_timezone();
		$from = Clock::parse_utc( $range['from'] );
		$to   = Clock::parse_utc( $range['to'] );

		if ( null === $from || null === $to || $to < $from ) {
			return array(
				array(
					'from'   => $range['from'],
					'to'     => $range['to'],
					'offset' => $tz->getOffset( new \DateTimeImmutable( 'now', new \DateTimeZone( 'UTC' ) ) ),
				),
			);
		}

		$begin       = $from->getTimestamp();
		$end         = $to->getTimestamp();
		$transitions = $tz->getTransitions( $begin, $end );

		// A fixed-offset or UTC zone has nothing to split on.
		if ( ! is_array( $transitions ) || array() === $transitions ) {
			return array(
				array(
					'from'   => $range['from'],
					'to'     => $range['to'],
					'offset' => $tz->getOffset( $from ),
				),
			);
		}

		// The first entry describes the zone at the window's start.
		$segments = array();
		$seg_from = $range['from'];
		$offset   = (int) $transitions[0]['offset'];

		foreach ( array_slice( $transitions, 1 ) as $transition ) {
			$at = (int) $transition['ts'];
			if ( $at <= $begin || $at > $end ) {
				continue;
			}
			$segments[] = array(
				'from'   => $seg_from,
				'to'     => gmdate( 'Y-m-d H:i:s', $at - 1 ),
				'offset' => $offset,
			);
			$seg_from   = gmdate( 'Y-m-d H:i:s', $at );
			$offset     = (int) $transition['offset'];
		}

		$segments[] = array(
			'from'   => $seg_from,
			'to'     => $range['to'],
			'offset' => $offset,
		);

		return $segments;
	}

	/**
	 * Run a per-day aggregate once per offset segment and merge the days.
	 *
	 * The day that contains a daylight-saving change has activity on both sides of
	 * it, so it comes back from two segments and its counts are added. Distinct
	 * counts (visitors, users) are added too, which can count a person who was
	 * active on both sides of the change twice on that one day.
	 *
	 * A weekly trend runs through here too (F-S15-01): its query keys each row by
	 * the Monday of the site-local ISO week, and a week that contains a change is
	 * merged the same way, with the same caveat for that one week.
	 *
	 * @param array{from:string,to:string} $range     UTC bounds.
	 * @param string                       $date_prop Row property holding the site-local `Y-m-d` day (or week's Monday).
	 * @param array<int,string>            $sum_props Row properties to add when a day repeats.
	 * @param callable                     $query     Runs the aggregate for one segment: function ( int $offset, string $from, string $to ): array<int,object>.
	 * @return array<int,object> One row per site-local day, oldest first.
	 */
	protected function query_daily_buckets( array $range, string $date_prop, array $sum_props, callable $query ): array {
		$days = array();

		foreach ( $this->local_day_segments( $range ) as $segment ) {
			foreach ( (array) $query( $segment['offset'], $segment['from'], $segment['to'] ) as $row ) {
				$day = (string) $row->{$date_prop};
				if ( ! isset( $days[ $day ] ) ) {
					$days[ $day ] = $row;
					continue;
				}
				foreach ( $sum_props as $prop ) {
					$days[ $day ]->{$prop} = (int) $days[ $day ]->{$prop} + (int) $row->{$prop};
				}
			}
		}

		ksort( $days );

		return array_values( $days );
	}

	/**
	 * The first and last site-local calendar day of a UTC window.
	 *
	 * @param array{from:string,to:string} $range UTC bounds, `Y-m-d H:i:s`.
	 * @return array{0:string,1:string} First and last day, `Y-m-d`.
	 * @since 1.0.0
	 */
	protected function local_window_days( array $range ): array {
		return array(
			(string) get_date_from_gmt( $range['from'], 'Y-m-d' ),
			(string) get_date_from_gmt( $range['to'], 'Y-m-d' ),
		);
	}

	/**
	 * Whether a trend over this window is plotted by ISO week rather than by day.
	 *
	 * True when the window spans more than WEEKLY_TREND_ABOVE_DAYS site-local
	 * calendar days. The renderers ask once and use the answer for the query, its
	 * cache key, the fill and the labels, so they cannot disagree.
	 *
	 * The bounds run from a local midnight to a local 23:59:59, so the elapsed
	 * time is a whole number of days give or take a daylight-saving hour; rounding
	 * it counts the local days without converting either bound, which keeps the
	 * decision free of any read before the aggregate cache is consulted.
	 *
	 * @param array{from:string,to:string} $range UTC bounds.
	 * @return bool
	 * @since 1.0.0
	 */
	protected function trend_is_weekly( array $range ): bool {
		$from = Clock::parse_utc( $range['from'] );
		$to   = Clock::parse_utc( $range['to'] );
		if ( null === $from || null === $to || $to < $from ) {
			return false;
		}

		$days = (int) round( ( $to->getTimestamp() - $from->getTimestamp() + 1 ) / DAY_IN_SECONDS );

		return $days > self::WEEKLY_TREND_ABOVE_DAYS;
	}

	/**
	 * Give a daily trend one row for every site-local day of the window.
	 *
	 * The daily-bucket query returns only the days that HAVE data, so plotting its
	 * rows draws a 7-day window with activity on two days as two neighbouring
	 * points. This walks the window's calendar days and emits a zero row for each
	 * day without data, so the chart and its table show the whole selected range.
	 * Days are stepped as calendar dates, not as 86400-second increments, so a
	 * daylight-saving day is neither doubled nor skipped.
	 *
	 * Applied after the cache read, so the cached payload stays sparse. Only a
	 * window of at most WEEKLY_TREND_ABOVE_DAYS days is filled by day; a longer one
	 * is filled by week ({@see self::fill_weekly_series()}).
	 *
	 * @param array{from:string,to:string} $range     UTC bounds.
	 * @param array<int,object>            $rows      Rows from query_daily_buckets(), oldest first.
	 * @param string                       $date_prop Row property holding the site-local `Y-m-d` day.
	 * @param array<int,string>            $props     Numeric row properties, zero on a day without data.
	 * @return array<int,object> One row per site-local day, oldest first.
	 * @since 1.0.0
	 */
	protected function fill_daily_series( array $range, array $rows, string $date_prop, array $props ): array {
		list( $first, $last ) = $this->local_window_days( $range );

		$cursor = \DateTimeImmutable::createFromFormat( '!Y-m-d', $first, new \DateTimeZone( 'UTC' ) );
		$end    = \DateTimeImmutable::createFromFormat( '!Y-m-d', $last, new \DateTimeZone( 'UTC' ) );
		if ( false === $cursor || false === $end || $cursor > $end ) {
			return $rows;
		}

		return $this->fill_series( $cursor, $end, '+1 day', $rows, $date_prop, $props );
	}

	/**
	 * Give a weekly trend one row for every ISO week the window touches.
	 *
	 * The weekly query keys each row by the Monday of its site-local ISO week, so
	 * the walk runs from the Monday of the window's first day to the Monday of its
	 * last, a week at a time, with a zero row for each week without data. The
	 * first and last weeks can be partial: they hold only the window's days.
	 *
	 * @param array{from:string,to:string} $range     UTC bounds.
	 * @param array<int,object>            $rows      Rows keyed by week, oldest first.
	 * @param string                       $date_prop Row property holding the week's Monday, `Y-m-d`.
	 * @param array<int,string>            $props     Numeric row properties, zero in a week without data.
	 * @return array<int,object> One row per ISO week, oldest first.
	 * @since 1.0.0
	 */
	protected function fill_weekly_series( array $range, array $rows, string $date_prop, array $props ): array {
		list( $first, $last ) = $this->local_window_days( $range );

		$cursor = \DateTimeImmutable::createFromFormat( '!Y-m-d', $first, new \DateTimeZone( 'UTC' ) );
		$end    = \DateTimeImmutable::createFromFormat( '!Y-m-d', $last, new \DateTimeZone( 'UTC' ) );
		if ( false === $cursor || false === $end || $cursor > $end ) {
			return $rows;
		}

		// ISO weekday: 1 = Monday .. 7 = Sunday.
		$cursor = $cursor->modify( '-' . ( (int) $cursor->format( 'N' ) - 1 ) . ' days' );
		$end    = $end->modify( '-' . ( (int) $end->format( 'N' ) - 1 ) . ' days' );

		return $this->fill_series( $cursor, $end, '+1 week', $rows, $date_prop, $props );
	}

	/**
	 * Walk calendar buckets from $cursor to $end, keeping each data row and adding
	 * a zero row for each bucket without one.
	 *
	 * @param \DateTimeImmutable $cursor    First bucket (midnight, UTC-labelled calendar date).
	 * @param \DateTimeImmutable $end       Last bucket.
	 * @param string             $step      DateTimeImmutable::modify() step: '+1 day' or '+1 week'.
	 * @param array<int,object>  $rows      Sparse rows.
	 * @param string             $date_prop Row property holding the bucket's `Y-m-d` key.
	 * @param array<int,string>  $props     Numeric row properties, zero in a bucket without data.
	 * @return array<int,object> One row per bucket, oldest first.
	 */
	private function fill_series( \DateTimeImmutable $cursor, \DateTimeImmutable $end, string $step, array $rows, string $date_prop, array $props ): array {
		$by_day = array();
		foreach ( $rows as $row ) {
			$by_day[ (string) $row->{$date_prop} ] = $row;
		}

		$filled = array();
		while ( $cursor <= $end ) {
			$day = $cursor->format( 'Y-m-d' );
			if ( isset( $by_day[ $day ] ) ) {
				$filled[] = $by_day[ $day ];
			} else {
				$row = new \stdClass();
				$row->{$date_prop} = $day;
				foreach ( $props as $prop ) {
					$row->{$prop} = 0;
				}
				$filled[] = $row;
			}
			$cursor = $cursor->modify( $step );
		}

		return $filled;
	}

	/**
	 * The window's first and last day, formatted for a chart caption.
	 *
	 * Taken from the selected range, not from the first and last data row, so a
	 * window with activity only today still reads "from Oct 19 to Oct 25". Uses the
	 * site's date format, which carries the year (a 365-day window crosses one).
	 *
	 * @param array{from:string,to:string} $range UTC bounds.
	 * @return array{0:string,1:string} First and last day, formatted.
	 * @since 1.0.0
	 */
	protected function trend_caption_bounds( array $range ): array {
		list( $first, $last ) = $this->local_window_days( $range );

		return array(
			Clock::format_local_date( $first, '', $first ),
			Clock::format_local_date( $last, '', $last ),
		);
	}

	/**
	 * Render analytics page
	 *
	 * @since 1.0.0
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'dpma_view_analytics' ) ) {
			Refusal::deny( __( 'You do not have permission to access this page.', 'dantian-policy-management' ) );
		}

		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Analytics', 'dantian-policy-management' ); ?></h1>

			<?php $this->render_search_panel(); ?>
		</div>
		<?php
	}

	/**
	 * Print the search and documents panel: the period, role and date filters and the cards.
	 *
	 * Resolves the period, the custom date range and the role filter from the request. The
	 * caller has already checked `dpma_view_analytics`; the filters are read-only display
	 * choices, so no nonce applies (no state change).
	 *
	 * @since 1.0.0
	 */
	protected function render_search_panel(): void {
		$period    = self::normalise_period( Request::get_text( 'period', '30' ) );
		$date_from = Request::get_text( 'date_from' );
		$date_to   = Request::get_text( 'date_to' );

		// The same predicate the query window uses (get_date_range()): a range that
		// is not usable is reported as such, the Quick Period stays enabled and the
		// rejected text is not echoed back into the date inputs.
		$custom_range = self::resolve_custom_range( $date_from, $date_to );
		$using_custom = $custom_range['custom'];
		if ( ! $using_custom ) {
			$date_from = '';
			$date_to   = '';
		}

		// The role filter: the request role limited to a role that can exist, the
		// dropdown's roles minus the excluded ones, and each slug's display name.
		$role            = $this->resolve_request_role();
		$excluded_roles  = get_option( 'dpma_analytics_excluded_roles', array() );
		$available_roles = array_diff( $this->get_available_roles(), is_array( $excluded_roles ) ? $excluded_roles : array() );

		// Resolve each role slug to its registered display name (not the raw
		// slug, e.g. "Dpma_auditor"). Slugs come from logged history, so a role
		// may no longer exist (renamed, or its registering plugin deactivated)
		// — fall back to ucfirst() rather than a blank label.
		$wp_role_names = wp_roles()->get_names();

		if ( $custom_range['rejected'] ) {
			$this->render_rejected_range_notice( $period, $custom_range['too_long'] );
		}
		$this->render_search_logging_off_notice();
		?>
		<div class="dpma-analytics-filters dpma-admin-root">
			<form method="get" class="dpma-analytics-filter-form">
				<input type="hidden" name="page" value="dpma-analytics">
				
				<div>
					<label for="period"><?php esc_html_e( 'Quick Period:', 'dantian-policy-management' ); ?></label><br>
					<select name="period" id="period"
						<?php
						if ( $using_custom ) :
							?>
							disabled<?php endif; ?>>
						<option value="7" <?php selected( $period, '7' ); ?>><?php esc_html_e( 'Last 7 days', 'dantian-policy-management' ); ?></option>
						<option value="30" <?php selected( $period, '30' ); ?>><?php esc_html_e( 'Last 30 days', 'dantian-policy-management' ); ?></option>
						<option value="90" <?php selected( $period, '90' ); ?>><?php esc_html_e( 'Last 90 days', 'dantian-policy-management' ); ?></option>
						<option value="365" <?php selected( $period, '365' ); ?>><?php esc_html_e( 'Last 365 days', 'dantian-policy-management' ); ?></option>
					</select>
				</div>

				<div>
					<label for="role"><?php esc_html_e( 'User Role:', 'dantian-policy-management' ); ?></label><br>
					<select name="role" id="role">
						<option value=""><?php esc_html_e( 'All Roles', 'dantian-policy-management' ); ?></option>
						<?php foreach ( $available_roles as $role_slug ) : ?>
							<option value="<?php echo esc_attr( $role_slug ); ?>" <?php selected( $role, $role_slug ); ?>>
								<?php echo esc_html( $this->role_display_name( $role_slug, $wp_role_names ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</div>

				<div>
					<label for="date_from"><?php esc_html_e( 'From:', 'dantian-policy-management' ); ?></label><br>
					<input type="date" name="date_from" id="date_from" min="1970-01-01" value="<?php echo esc_attr( $date_from ); ?>">
				</div>
				
				<div>
					<label for="date_to"><?php esc_html_e( 'To:', 'dantian-policy-management' ); ?></label><br>
					<input type="date" name="date_to" id="date_to" min="1970-01-01" value="<?php echo esc_attr( $date_to ); ?>">
				</div>
				
				<div>
					<button type="submit" class="button"><?php esc_html_e( 'Apply', 'dantian-policy-management' ); ?></button>
					<a href="<?php echo esc_url( admin_url( 'admin.php?page=dpma-analytics' ) ); ?>" class="button"><?php esc_html_e( 'Reset', 'dantian-policy-management' ); ?></a>
				</div>
			</form>
		</div>

		<div class="dpma-analytics-grid dpma-admin-root">
			<div class="dpma-analytics-card dpma-card-overview">
				<h2><?php esc_html_e( 'Search Overview', 'dantian-policy-management' ); ?></h2>
				<?php $this->render_overview_stats( $period, $date_from, $date_to, $role ); ?>
			</div>
			
			<div class="dpma-analytics-card dpma-card-trend">
				<h2><?php esc_html_e( 'Search Trend', 'dantian-policy-management' ); ?></h2>
				<?php $this->render_search_trend( $period, $date_from, $date_to, $role ); ?>
			</div>

			<div class="dpma-analytics-card dpma-card-role">
				<h2><?php esc_html_e( 'Searches by Role', 'dantian-policy-management' ); ?></h2>
				<?php $this->render_searches_by_role( $period, $date_from, $date_to, $role ); ?>
			</div>

			<div class="dpma-analytics-card dpma-card-top">
				<h2><?php esc_html_e( 'Top Searches', 'dantian-policy-management' ); ?></h2>
				<?php $this->render_top_searches( $period, $date_from, $date_to, $role ); ?>
			</div>

			<div class="dpma-analytics-card dpma-card-failed">
				<h2><?php esc_html_e( 'Failed Searches', 'dantian-policy-management' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Searches with zero results may indicate content gaps.', 'dantian-policy-management' ); ?></p>
				<?php $this->render_failed_searches( $period, $date_from, $date_to, $role ); ?>
			</div>

			<div class="dpma-analytics-card dpma-card-gaps">
				<h2><?php esc_html_e( 'Content Gaps', 'dantian-policy-management' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Recurring zero-result queries suggest missing content. Use the action links to create matching documents or FAQs.', 'dantian-policy-management' ); ?></p>
				<?php $this->render_content_gaps( $period, $date_from, $date_to, $role ); ?>
			</div>

			<div class="dpma-analytics-card dpma-card-views">
				<h2><?php esc_html_e( 'Most Viewed Documents', 'dantian-policy-management' ); ?></h2>
				<?php $this->render_view_stats( $period, $date_from, $date_to, $role ); ?>
			</div>

			<div class="dpma-analytics-card dpma-card-view-trend">
				<h2><?php esc_html_e( 'View Trend', 'dantian-policy-management' ); ?></h2>
				<?php $this->render_view_trend( $period, $date_from, $date_to, $role ); ?>
			</div>

			<?php if ( get_option( 'dpma_enable_pdf_download_tracking', false ) ) : ?>
			<div class="dpma-analytics-card dpma-card-downloads">
				<h2><?php esc_html_e( 'Most Downloaded Documents', 'dantian-policy-management' ); ?></h2>
				<?php $this->render_download_stats( $period, $date_from, $date_to, $role ); ?>
			</div>

			<div class="dpma-analytics-card dpma-card-download-trend">
				<h2><?php esc_html_e( 'Download Trend', 'dantian-policy-management' ); ?></h2>
				<?php $this->render_download_trend( $period, $date_from, $date_to, $role ); ?>
			</div>
			<?php endif; ?>
		</div>
		<?php if ( current_user_can( 'dpma_manage_settings' ) ) : ?>
			<?php
			// 2E-016: this was a real settings form (dpma_analytics_excluded_roles,
			// posting to options.php) embedded in a reporting screen, where nobody
			// looks for configuration. The field now renders under Settings ->
			// Access & Privacy (dpma_analytics_section) — see
			// trait-settings-registration-trait.php — alongside the plugin's other
			// data-capture and retention settings. Point here instead of duplicating the form.
			?>
		<p class="dpma-analytics-config-pointer dpma-admin-root">
			<?php
			echo wp_kses(
				sprintf(
					/* translators: %s: link to the Settings → Access & Privacy tab */
					__( 'Want to exclude certain roles from these reports? Configure it under %s.', 'dantian-policy-management' ),
					// F8(a) 2026-08-21 / FREE-M10 2026-10-25: retargeted. The role-exclusion
					// control moved from the Search tab to System Configuration and then to the
					// Analytics & Data Retention section of Access & Privacy; a pointer left on
					// an older tab would land the admin where the setting it names is not.
					'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=privacy' ) ) . '">' . esc_html__( 'Settings → Access & Privacy', 'dantian-policy-management' ) . '</a>'
				),
				array(
					'a' => array( 'href' => array() ),
				)
			);
			?>
		</p>
			<?php
			endif;
	}

	/**
	 * Render overview stats
	 *
	 * @param string $period    Time period in days.
	 * @param string $date_from Custom start date.
	 * @param string $date_to   Custom end date.
	 * @param string $role      Role filter (empty = all non-excluded roles).
	 * @since 1.0.0
	 */
	protected function render_overview_stats( string $period, string $date_from = '', string $date_to = '', string $role = '' ): void {
		global $wpdb;
		$table = $this->get_table_name();
		$range = $this->get_date_range( $period, $date_from, $date_to );
		$rc    = $this->get_role_conditions( $role );

		// One conditional-aggregation pass: the three summary figures share the
		// same table and WHERE, so they are read together rather than as three
		// round trips — and cached with the other aggregates (PF-F13-1), because
		// this is the first scan of the log every load of the screen ran.
		$figures = $this->get_cached_aggregate(
			'overview_stats',
			array( $range['from'], $range['to'], $role ),
			function () use ( $wpdb, $table, $range, $rc ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table; result cached via get_cached_aggregate().
				$row = $wpdb->get_row(
					$wpdb->prepare(
						'SELECT COUNT(*) AS total,'
						. ' COUNT(DISTINCT query) AS uniq,'
						. ' SUM( CASE WHEN result_count > 0 THEN 1 ELSE 0 END ) AS with_results'
						. ' FROM %i WHERE searched_at >= %s AND searched_at <= %s'
						. ' AND ( %s = \'\' OR ( user_role IS NOT NULL AND NOT FIND_IN_SET( user_role, %s ) ) )'
						. ' AND ( %s = \'\' OR user_role = %s )',
						$table,
						$range['from'],
						$range['to'],
						$rc['excluded'],
						$rc['excluded'],
						$rc['role'],
						$rc['role']
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

				// Always an array of integers: a no-row result must be cacheable
				// (a stored null reads back as a miss on some object caches).
				return array(
					'total'        => (int) ( $row->total ?? 0 ),
					'uniq'         => (int) ( $row->uniq ?? 0 ),
					'with_results' => (int) ( $row->with_results ?? 0 ),
				);
			}
		);
		$total        = (int) ( $figures['total'] ?? 0 );
		$unique       = (int) ( $figures['uniq'] ?? 0 );
		$with_results = (int) ( $figures['with_results'] ?? 0 );

		$success_rate = $total > 0 ? round( ( $with_results / $total ) * 100, 1 ) : 0;
		?>
		<div class="dpma-stats-grid">
			<div class="dpma-stat">
				<span class="dpma-stat-value"><?php echo esc_html( number_format_i18n( $total ) ); ?></span>
				<span class="dpma-stat-label"><?php esc_html_e( 'Total Searches', 'dantian-policy-management' ); ?></span>
			</div>
			<div class="dpma-stat">
				<span class="dpma-stat-value"><?php echo esc_html( number_format_i18n( $unique ) ); ?></span>
				<span class="dpma-stat-label"><?php esc_html_e( 'Unique Queries', 'dantian-policy-management' ); ?></span>
			</div>
			<div class="dpma-stat">
				<?php if ( $total > 0 ) : ?>
					<span class="dpma-stat-value"><?php echo esc_html( $success_rate ); ?>%</span>
				<?php else : ?>
					<?php
					// UXR-012: 0 searches out of 0 is "no data", not a genuine
					// 0% failure rate. Rendering "0%" here misreads as every
					// search having failed; a real 0% (searches that all
					// returned nothing) still renders above unchanged.
					?>
					<span class="dpma-stat-value dpma-stat-value--empty"><?php esc_html_e( 'No searches yet', 'dantian-policy-management' ); ?></span>
				<?php endif; ?>
				<span class="dpma-stat-label"><?php esc_html_e( 'Success Rate', 'dantian-policy-management' ); ?></span>
			</div>
		</div>
		<?php
	}

	/**
	 * Wrap an aggregate-query closure in a short-TTL transient (F-1).
	 *
	 * The analytics dashboard re-runs the same GROUP BY / JOIN aggregates on
	 * every load; a 5-minute transient keyed on the parameter vector collapses
	 * repeated renders (and concurrent admins) to one query per window.
	 * WP_DEBUG bypasses the cache so developers always see live data.
	 *
	 * @param string   $cache_namespace Cache namespace (one per query type).
	 * @param array    $params          Parameter vector the result depends on.
	 * @param callable $compute         Closure returning the query result.
	 * @param int      $ttl             TTL in seconds (default 300).
	 * @return mixed Cached or freshly computed result.
	 */
	protected function get_cached_aggregate( string $cache_namespace, array $params, callable $compute, int $ttl = 300 ) {
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			return $compute();
		}

		// The excluded-roles option is part of what the aggregate MEANS, so it
		// belongs in the key. Without it, changing the exclusion list kept
		// serving aggregates computed under the old list for up to the full TTL.
		$params['_excluded_roles'] = get_option( 'dpma_analytics_excluded_roles', array() );
		// The generation flush_aggregate_cache() bumps when log rows are erased
		// or purged: an aggregate computed from rows that are gone is never read.
		$params['_generation'] = (int) get_option( self::CACHE_GEN_OPTION, 0 );

		$cache_key = 'dpma_analytics_' . $cache_namespace . '_' . substr( md5( (string) wp_json_encode( $params ) ), 0, 16 );

		$cached = get_transient( $cache_key );
		if ( false !== $cached ) {
			return $cached;
		}

		$result = $compute();
		set_transient( $cache_key, $result, $ttl );
		return $result;
	}

	/**
	 * Drop every cached analytics aggregate and the cached role list.
	 *
	 * The aggregates hold counts by role and document and the most-searched
	 * query text, all computed from the log tables. Call it whenever log rows
	 * are removed (an erasure, a log purge, a retention sweep), so what was
	 * removed stops being reported at once. It runs on the
	 * `dpma_personal_data_erased` action, which every one of those paths fires.
	 *
	 * The generation bump retires every aggregate at once, wherever transients
	 * are stored (a persistent object cache included). It only orphans the rows
	 * though, and they hold query text, so when transients are `wp_options` rows
	 * they are deleted as well (PV-F-S13-02) rather than left at rest until
	 * core's expired-transient sweep. The bump comes first: a request that
	 * recomputes between the two steps already writes under the new generation.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function flush_aggregate_cache(): void {
		global $wpdb;

		update_option( self::CACHE_GEN_OPTION, (int) get_option( self::CACHE_GEN_OPTION, 0 ) + 1, false );
		delete_transient( self::ROLES_CACHE_KEY );

		if ( wp_using_ext_object_cache() ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- No Core API pattern-deletes transients, and the rows removed ARE the cached aggregates; the generation option and the excluded-roles option are not `_transient_` rows and are untouched.
		$wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( '_transient_dpma_analytics_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_dpma_analytics_' ) . '%'
			)
		);
	}

	/**
	 * Render top searches
	 *
	 * @param string $period    Time period in days.
	 * @param string $date_from Custom start date.
	 * @param string $date_to   Custom end date.
	 * @param string $role      Role filter (empty = all non-excluded roles).
	 * @since 1.0.0
	 */
	protected function render_top_searches( string $period, string $date_from = '', string $date_to = '', string $role = '' ): void {
		$range = $this->get_date_range( $period, $date_from, $date_to );
		// PV-F-S11-02: counts only for a role small enough to identify a person.
		if ( $this->role_is_identifying( $role, 'search', $range['from'], $range['to'] ) ) {
			$this->render_small_cohort_note( $role );
			return;
		}

		global $wpdb;
		$table = $this->get_table_name();
		$rc    = $this->get_role_conditions( $role );

		// Cached via short-TTL transient at the closure boundary (F-1).
		$results = $this->get_cached_aggregate(
			'top_searches',
			array( $range['from'], $range['to'], $role ),
			function () use ( $wpdb, $table, $range, $rc ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table; result cached via get_cached_aggregate().
				return $wpdb->get_results(
					$wpdb->prepare(
						'SELECT query, COUNT(*) as count, AVG(result_count) as avg_results, SUM(result_count) as total_hits
                FROM %i
                WHERE searched_at >= %s AND searched_at <= %s'
						. ' AND ( %s = \'\' OR ( user_role IS NOT NULL AND NOT FIND_IN_SET( user_role, %s ) ) )'
						. ' AND ( %s = \'\' OR user_role = %s )'
						. ' GROUP BY query ORDER BY count DESC LIMIT 20',
						$table,
						$range['from'],
						$range['to'],
						$rc['excluded'],
						$rc['excluded'],
						$rc['role'],
						$rc['role']
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		);

		if ( empty( $results ) ) {
			echo '<p>' . esc_html__( 'No search data available for this period.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		$hub_url = $this->get_hub_search_base_url();

		// Every row renders visible. The module collapses all but the top few behind a
		// "Show all" toggle and only then unhides the toggle (see B-8), so without JS
		// nothing is hidden and no dead control is shown.
		$visible_count = 5;
		$total_rows    = count( $results );
		$show_all_text = sprintf(
			/* translators: %d: total number of search queries */
			_n( 'Show all %d search', 'Show all %d searches', $total_rows, 'dantian-policy-management' ),
			$total_rows
		);
		?>
		<div class="dpma-top-searches">
			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Top searches', 'dantian-policy-management' ); ?>">
			<table class="wp-list-table widefat fixed striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Search Query', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-col-number"><?php esc_html_e( 'Count', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-col-number"><?php esc_html_e( 'Total Hits', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-col-number"><?php esc_html_e( 'Avg. Results', 'dantian-policy-management' ); ?></th>
					</tr>
				</thead>
				<?php
				/*
				 * Two tbody elements — valid HTML, and it gives the disclosure
				 * something to point at. The overflow rows previously had no
				 * shared id, so the toggle could maintain aria-expanded but
				 * could not name what it expanded; aria-controls was
				 * unaddable without exactly this markup change (audit
				 * 2026-08-12, JS-B-14). It also turns N `hidden` writes into
				 * one.
				 */
				?>
				<tbody>
					<?php foreach ( $results as $i => $row ) : ?>
						<?php if ( $i >= $visible_count ) : ?>
							<?php continue; ?>
						<?php endif; ?>
						<tr class="dpma-top-search-row">
							<td><?php echo wp_kses_post( $this->render_search_query_link( $row->query, $hub_url ) ); ?></td>
							<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (int) $row->count ) ); ?></td>
							<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (int) $row->total_hits ) ); ?></td>
							<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (float) $row->avg_results, 1 ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
				<?php if ( $total_rows > $visible_count ) : ?>
					<?php
					/*
					 * `dpma-pre-collapsed`, not `hidden`: the admin disclosure marker
					 * hides it from the first frame and withdraws if analytics.js
					 * fails, and the module takes over the state with `hidden`. Without
					 * JavaScript every row stays visible.
					 */
					?>
					<tbody id="dpma-top-searches-extra" class="dpma-pre-collapsed">
						<?php foreach ( $results as $i => $row ) : ?>
							<?php if ( $i < $visible_count ) : ?>
								<?php continue; ?>
							<?php endif; ?>
							<tr class="dpma-top-search-row dpma-top-search-row--extra">
								<td><?php echo wp_kses_post( $this->render_search_query_link( $row->query, $hub_url ) ); ?></td>
								<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (int) $row->count ) ); ?></td>
								<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (int) $row->total_hits ) ); ?></td>
								<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (float) $row->avg_results, 1 ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				<?php endif; ?>
			</table>
			</div>
			<?php if ( $total_rows > $visible_count ) : ?>
				<p class="dpma-top-searches__toggle-wrap" hidden>
					<?php /* no-js-exempt: progressive disclosure — every row renders without JS; this control stays hidden until the module runs. */ ?>
					<button type="button" class="button-link dpma-top-searches__toggle"
						data-dpma-top-search-toggle
						aria-expanded="false"
						aria-controls="dpma-top-searches-extra"
						data-show-all="<?php echo esc_attr( $show_all_text ); ?>"
						data-show-fewer="<?php esc_attr_e( 'Show fewer', 'dantian-policy-management' ); ?>">
						<?php echo esc_html( $show_all_text ); ?>
					</button>
				</p>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render a trend chart together with its table alternative.
	 *
	 * Exists so a chart cannot ship without a text alternative. The two bar
	 * charts on this page already had a `<details><table>` sibling, added
	 * chart-by-chart during a UX pass; the three TREND charts were skipped, so
	 * for a screen-reader user — or anyone in forced-colors, or with canvas
	 * unavailable — that data did not exist at all (WCAG 2.2 1.1.1 Level A,
	 * audit 2026-08-12, JS-B-13). Nothing enforced the pairing, so each new
	 * chart re-rolled the dice; routing both through one method is the fix.
	 *
	 * @param string                                                    $canvas_id     Canvas element id.
	 * @param string                                                    $aria_label    Accessible name for the canvas.
	 * @param string                                                    $label_heading Heading for the label column.
	 * @param array<int, string>                                        $labels        X-axis labels, one per row.
	 * @param array<int, array{heading: string, data: array<int, int>}> $series   One entry per plotted series.
	 * @return void
	 */
	protected function render_chart_with_table( string $canvas_id, string $aria_label, string $label_heading, array $labels, array $series ): void {
		?>
		<div class="dpma-chart-container">
			<?php
			/*
			 * role="img" + aria-label: a bare <canvas> exposes nothing. The
			 * label is composed server-side, where the series and range are
			 * already known, so it cannot drift from what is plotted.
			 */
			?>
			<canvas id="<?php echo esc_attr( $canvas_id ); ?>" role="img" aria-label="<?php echo esc_attr( $aria_label ); ?>"></canvas>
		</div>

		<details class="dpma-u-mt-16">
			<summary class="dpma-table-toggle-summary"><?php esc_html_e( 'View as Table', 'dantian-policy-management' ); ?></summary>
			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php echo esc_attr( $aria_label ); ?>">
			<table class="wp-list-table widefat fixed striped dpma-u-mt-8">
				<caption class="screen-reader-text"><?php echo esc_html( $aria_label ); ?></caption>
				<thead>
					<tr>
						<th scope="col"><?php echo esc_html( $label_heading ); ?></th>
						<?php foreach ( $series as $s ) : ?>
							<th scope="col" class="dpma-col-number"><?php echo esc_html( $s['heading'] ); ?></th>
						<?php endforeach; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $labels as $i => $label ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $label ); ?></th>
							<?php foreach ( $series as $s ) : ?>
								<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (int) ( $s['data'][ $i ] ?? 0 ) ) ); ?></td>
							<?php endforeach; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		</details>
		<?php
	}

	/**
	 * Render search trend
	 *
	 * @param string $period    Time period in days.
	 * @param string $date_from Custom start date.
	 * @param string $date_to   Custom end date.
	 * @param string $role      Role filter (empty = all non-excluded roles).
	 * @since 1.0.0
	 */
	protected function render_search_trend( string $period, string $date_from = '', string $date_to = '', string $role = '' ): void {
		$range = $this->get_date_range( $period, $date_from, $date_to );
		// F-S4-01: the same small-cohort rule as the view and download trends
		// (D-09, PV-F-S13-01). The per-day search series of a one- or two-person
		// role is those people's search timing, so it is withheld too.
		if ( $this->role_is_identifying( $role, 'search', $range['from'], $range['to'] ) ) {
			$this->render_small_cohort_note( $role );
			return;
		}

		global $wpdb;
		$table = $this->get_table_name();
		$rc     = $this->get_role_conditions( $role );
		$weekly = $this->trend_is_weekly( $range );

		// Get search counts per day, or per ISO week over a long window (F-S15-01) —
		// cached via short-TTL transient (F-1), the weekly series under its own key.
		// The series has no row cap: it is one row per bucket that has data, and a
		// cap on an ascending series drops the most recent days (F02-01). The view
		// and download trends below follow the same rules.
		$results = $this->get_cached_aggregate(
			$weekly ? 'search_trend_weekly' : 'search_trend',
			array( $range['from'], $range['to'], $role ),
			function () use ( $wpdb, $table, $range, $rc, $weekly ) {
				// One aggregate per daylight-saving segment of the window, merged by
				// site-local day (F02-02): the column is UTC, the operator's days are not.
				// Weekly, the day steps back to its ISO week's Monday (WEEKDAY() is 0 on
				// a Monday), which groups exactly as YEARWEEK( day, 3 ) does and names
				// the week by a date.
				return $this->query_daily_buckets(
					$range,
					'search_date',
					array( 'count' ),
					function ( int $offset, string $from, string $to ) use ( $wpdb, $table, $rc, $weekly ) {
						// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table; result cached via get_cached_aggregate().
						return $wpdb->get_results(
							$wpdb->prepare(
								'SELECT DATE( searched_at + INTERVAL %d SECOND ) - INTERVAL ( %d * WEEKDAY( searched_at + INTERVAL %d SECOND ) ) DAY as search_date, COUNT(*) as count
                FROM %i
                WHERE searched_at >= %s AND searched_at <= %s'
								. ' AND ( %s = \'\' OR ( user_role IS NOT NULL AND NOT FIND_IN_SET( user_role, %s ) ) )'
								. ' AND ( %s = \'\' OR user_role = %s )'
								. ' GROUP BY search_date',
								$offset,
								$weekly ? 1 : 0,
								$offset,
								$table,
								$from,
								$to,
								$rc['excluded'],
								$rc['excluded'],
								$rc['role'],
								$rc['role']
							)
						);
						// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					}
				);
			}
		);

		if ( empty( $results ) ) {
			echo '<p>' . esc_html__( 'No search data available for this period.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		// One point per site-local day (or ISO week) of the window, zero where nothing
		// happened; the cached rows above are sparse (FREE-M2).
		$results = $weekly
			? $this->fill_weekly_series( $range, $results, 'search_date', array( 'count' ) )
			: $this->fill_daily_series( $range, $results, 'search_date', array( 'count' ) );

		// Prepare data for analytics chart rendering.
		$labels = array();
		$data   = array();
		foreach ( $results as $row ) {
			$labels[] = Clock::format_local_date( (string) $row->search_date, 'M j', (string) $row->search_date );
			$data[]   = (int) $row->count;
		}
		list( $caption_first, $caption_last ) = $this->trend_caption_bounds( $range );
		$this->render_chart_with_table(
			'dpma-search-trend-chart',
			$weekly
				? sprintf(
					/* translators: 1: first date in the range, 2: last date in the range. */
					__( 'Weekly search volume from %1$s to %2$s, each point the week of the date shown.', 'dantian-policy-management' ),
					$caption_first,
					$caption_last
				)
				: sprintf(
					/* translators: 1: first date in the range, 2: last date in the range. */
					__( 'Daily search volume from %1$s to %2$s.', 'dantian-policy-management' ),
					$caption_first,
					$caption_last
				),
			$this->trend_label_heading( $weekly ),
			$labels,
			array(
				array(
					'heading' => __( 'Searches', 'dantian-policy-management' ),
					'data'    => $data,
				),
			)
		);
		?>
		<?php
		Json_Island::defer(
			'dpma-chart-data',
			array(
				'labels' => $labels,
				'data'   => $data,
			)
		);
		?>
		<p class="description dpma-u-mt-12"><?php echo esc_html( $weekly ? __( 'Weekly search volume over selected period.', 'dantian-policy-management' ) : __( 'Daily search volume over selected period.', 'dantian-policy-management' ) ); ?></p>
		<?php
	}

	/**
	 * Render failed searches
	 *
	 * @param string $period    Time period in days.
	 * @param string $date_from Custom start date.
	 * @param string $date_to   Custom end date.
	 * @param string $role      Role filter (empty = all non-excluded roles).
	 * @since 1.0.0
	 */
	protected function render_failed_searches( string $period, string $date_from = '', string $date_to = '', string $role = '' ): void {
		$range = $this->get_date_range( $period, $date_from, $date_to );
		// PV-F-S11-02: counts only for a role small enough to identify a person.
		if ( $this->role_is_identifying( $role, 'search', $range['from'], $range['to'] ) ) {
			$this->render_small_cohort_note( $role );
			return;
		}

		global $wpdb;
		$table = $this->get_table_name();
		$rc    = $this->get_role_conditions( $role );

		// Cached via short-TTL transient at the closure boundary (PF-F13-1).
		$results = $this->get_cached_aggregate(
			'failed_searches',
			array( $range['from'], $range['to'], $role ),
			function () use ( $wpdb, $table, $range, $rc ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table; result cached via get_cached_aggregate().
				return $wpdb->get_results(
					$wpdb->prepare(
						'SELECT query, COUNT(*) as count
                FROM %i
                WHERE searched_at >= %s AND searched_at <= %s AND result_count = 0'
						. ' AND ( %s = \'\' OR ( user_role IS NOT NULL AND NOT FIND_IN_SET( user_role, %s ) ) )'
						. ' AND ( %s = \'\' OR user_role = %s )'
						. ' GROUP BY query ORDER BY count DESC LIMIT 15',
						$table,
						$range['from'],
						$range['to'],
						$rc['excluded'],
						$rc['excluded'],
						$rc['role'],
						$rc['role']
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		);

		if ( empty( $results ) ) {
			echo '<p>' . esc_html__( 'No failed searches in this period.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		$hub_url = $this->get_hub_search_base_url();
		?>
		<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Failed searches', 'dantian-policy-management' ); ?>">
		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Search Query', 'dantian-policy-management' ); ?></th>
					<th scope="col" class="dpma-col-number"><?php esc_html_e( 'Count', 'dantian-policy-management' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $results as $row ) : ?>
					<tr>
						<td><?php echo wp_kses_post( $this->render_search_query_link( $row->query, $hub_url ) ); ?></td>
						<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (int) $row->count ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/**
	 * Render content gaps — recurring zero-result queries with action links.
	 *
	 * @param string $period    Time period in days.
	 * @param string $date_from Custom start date.
	 * @param string $date_to   Custom end date.
	 * @param string $role      Role filter (empty = all non-excluded roles).
	 */
	protected function render_content_gaps( string $period, string $date_from = '', string $date_to = '', string $role = '' ): void {
		$range = $this->get_date_range( $period, $date_from, $date_to );
		// PV-F-S11-02: counts only for a role small enough to identify a person.
		if ( $this->role_is_identifying( $role, 'search', $range['from'], $range['to'] ) ) {
			$this->render_small_cohort_note( $role );
			return;
		}

		global $wpdb;
		$table = $this->get_table_name();
		$rc    = $this->get_role_conditions( $role );

		// Cached via short-TTL transient at the closure boundary (PF-F13-1).
		$results = $this->get_cached_aggregate(
			'content_gaps',
			array( $range['from'], $range['to'], $role ),
			function () use ( $wpdb, $table, $range, $rc ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table; result cached via get_cached_aggregate().
				return $wpdb->get_results(
					$wpdb->prepare(
						'SELECT query, COUNT(*) as count, MAX(searched_at) as last_searched
                FROM %i
                WHERE searched_at >= %s AND searched_at <= %s AND result_count = 0'
						. ' AND ( %s = \'\' OR ( user_role IS NOT NULL AND NOT FIND_IN_SET( user_role, %s ) ) )'
						. ' AND ( %s = \'\' OR user_role = %s )'
						. ' GROUP BY query HAVING count >= 2 ORDER BY count DESC LIMIT 15',
						$table,
						$range['from'],
						$range['to'],
						$rc['excluded'],
						$rc['excluded'],
						$rc['role'],
						$rc['role']
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		);

		if ( empty( $results ) ) {
			echo '<p>' . esc_html__( 'No recurring content gaps detected in this period. Gaps appear when the same query returns zero results two or more times.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		$doc_cpt        = Content_Keys::document();
		$faq_cpt        = Content_Keys::faq();
		$can_create_doc = $this->can_create_posts_of( $doc_cpt );
		$can_create_faq = $this->can_create_posts_of( $faq_cpt );
		$hub_url        = $this->get_hub_search_base_url();
		?>
		<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Content gaps', 'dantian-policy-management' ); ?>">
		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Search Query', 'dantian-policy-management' ); ?></th>
					<th scope="col" class="dpma-col-number"><?php esc_html_e( 'Searches', 'dantian-policy-management' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last Searched', 'dantian-policy-management' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'dantian-policy-management' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $results as $row ) :
					$title_param = rawurlencode( $row->query );
					$doc_url     = admin_url( "post-new.php?post_type={$doc_cpt}&post_title={$title_param}" );
					$faq_url     = admin_url( "post-new.php?post_type={$faq_cpt}&post_title={$title_param}" );
					// Stored UTC: rendered through the Clock, never strtotime() (which reads it in the server zone).
					$last_date   = Clock::format_utc_for_site( (string) $row->last_searched, (string) get_option( 'date_format' ), '—' );
					?>
					<tr>
						<td><?php echo wp_kses_post( $this->render_search_query_link( $row->query, $hub_url ) ); ?></td>
						<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (int) $row->count ) ); ?></td>
						<td><?php echo esc_html( $last_date ); ?></td>
						<td>
							<div class="dpma-gaps-actions">
								<?php if ( $can_create_doc ) : ?>
									<a href="<?php echo esc_url( $doc_url ); ?>" class="button button-small">
										<?php esc_html_e( 'Create Document', 'dantian-policy-management' ); ?>
									</a>
								<?php endif; ?>
								<?php if ( $can_create_faq ) : ?>
									<a href="<?php echo esc_url( $faq_url ); ?>" class="button button-small">
										<?php esc_html_e( 'Create FAQ', 'dantian-policy-management' ); ?>
									</a>
								<?php endif; ?>
							</div>
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/**
	 * Render searches by role
	 *
	 * @param string $period    Time period in days.
	 * @param string $date_from Custom start date.
	 * @param string $date_to   Custom end date.
	 * @param string $role      Role filter (empty = all non-excluded roles).
	 *
	 * @since 1.0.0
	 */
	protected function render_searches_by_role( string $period, string $date_from = '', string $date_to = '', string $role = '' ): void {
		global $wpdb;
		$table = $this->get_table_name();
		$range = $this->get_date_range( $period, $date_from, $date_to );
		$rc    = $this->get_role_conditions( $role );

		// Cached via short-TTL transient at the closure boundary (PF-F13-1).
		$results = $this->get_cached_aggregate(
			'searches_by_role',
			array( $range['from'], $range['to'], $role ),
			function () use ( $wpdb, $table, $range, $rc ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table; result cached via get_cached_aggregate().
				return $wpdb->get_results(
					$wpdb->prepare(
						'SELECT user_role, COUNT(*) as count
                FROM %i
                WHERE searched_at >= %s AND searched_at <= %s'
						. ' AND ( %s = \'\' OR ( user_role IS NOT NULL AND NOT FIND_IN_SET( user_role, %s ) ) )'
						. ' AND ( %s = \'\' OR user_role = %s )'
						. ' GROUP BY user_role ORDER BY count DESC',
						$table,
						$range['from'],
						$range['to'],
						$rc['excluded'],
						$rc['excluded'],
						$rc['role'],
						$rc['role']
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		);

		if ( empty( $results ) ) {
			echo '<p>' . esc_html__( 'No search data available for this period.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		$wp_role_names = wp_roles()->get_names();
		?>
		<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Searches by role', 'dantian-policy-management' ); ?>">
		<table class="wp-list-table widefat fixed striped">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'User Role', 'dantian-policy-management' ); ?></th>
					<th scope="col" class="dpma-col-number"><?php esc_html_e( 'Searches', 'dantian-policy-management' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $results as $row ) : ?>
					<tr>
						<td><?php echo esc_html( $this->role_display_name( (string) $row->user_role, $wp_role_names ) ); ?></td>
						<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (int) $row->count ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/**
	 * The view-trend chart's JSON data island.
	 *
	 * When the Visitors metric cannot be measured the series is sent empty, so
	 * the chart does not plot a line equal to Views beside a note saying the
	 * metric is unavailable (F02-03). The chart script skips an empty or absent
	 * series; the key is sent empty so the island keeps one shape.
	 *
	 * @param array<int,string> $labels   X-axis labels.
	 * @param array<int,int>    $views    Views per day.
	 * @param array<int,int>    $visitors Visitors per day.
	 * @return array{labels:array<int,string>,views:array<int,int>,visitors:array<int,int>}
	 * @since 1.0.0
	 */
	protected function view_trend_island( array $labels, array $views, array $visitors ): array {
		return array(
			'labels'   => $labels,
			'views'    => $views,
			'visitors' => $this->visitors_metric_available() ? $visitors : array(),
		);
	}

	/**
	 * Accessible name for the view-trend chart, naming only what is plotted.
	 *
	 * @param string $first First date label in the range.
	 * @param string $last  Last date label in the range.
	 * @return string
	 * @since 1.0.0
	 */
	protected function view_trend_aria_label( string $first, string $last ): string {
		if ( $this->visitors_metric_available() ) {
			/* translators: 1: first date in the range, 2: last date in the range. */
			return sprintf( __( 'Daily document views and unique visitors from %1$s to %2$s.', 'dantian-policy-management' ), $first, $last );
		}

		/* translators: 1: first date in the range, 2: last date in the range. */
		return sprintf( __( 'Daily document views from %1$s to %2$s.', 'dantian-policy-management' ), $first, $last );
	}

	/**
	 * Accessible name for the weekly view-trend chart, naming only what is plotted.
	 *
	 * @param string $first First date label in the range.
	 * @param string $last  Last date label in the range.
	 * @return string
	 * @since 1.0.0
	 */
	protected function view_trend_weekly_aria_label( string $first, string $last ): string {
		if ( $this->visitors_metric_available() ) {
			/* translators: 1: first date in the range, 2: last date in the range. */
			return sprintf( __( 'Weekly document views and unique visitors from %1$s to %2$s, each point the week of the date shown.', 'dantian-policy-management' ), $first, $last );
		}

		/* translators: 1: first date in the range, 2: last date in the range. */
		return sprintf( __( 'Weekly document views from %1$s to %2$s, each point the week of the date shown.', 'dantian-policy-management' ), $first, $last );
	}

	/**
	 * The note under the view-trend chart, naming only what is plotted and how often.
	 *
	 * @param bool $weekly Whether the chart is plotted by ISO week.
	 * @return string
	 * @since 1.0.0
	 */
	protected function view_trend_description( bool $weekly ): string {
		if ( $this->visitors_metric_available() ) {
			return $weekly
				? __( 'Weekly document views (total page loads) and unique visitors over selected period.', 'dantian-policy-management' )
				: __( 'Daily document views (total page loads) and unique visitors over selected period.', 'dantian-policy-management' );
		}

		return $weekly
			? __( 'Weekly document views (total page loads) over selected period.', 'dantian-policy-management' )
			: __( 'Daily document views (total page loads) over selected period.', 'dantian-policy-management' );
	}

	/**
	 * Heading of a trend table's label column: the day, or the week a row covers.
	 *
	 * @param bool $weekly Whether the trend is plotted by ISO week.
	 * @return string
	 * @since 1.0.0
	 */
	protected function trend_label_heading( bool $weekly ): string {
		if ( $weekly ) {
			/* translators: Heading of a trend table's first column; each row is the week that starts on the date shown. */
			return __( 'Week of', 'dantian-policy-management' );
		}

		return __( 'Date', 'dantian-policy-management' );
	}

	/**
	 * Render view trend chart (views and visitors over time).
	 *
	 * Similar to the search trend chart but for document views.
	 * Shows two datasets: total views and unique visitors per day.
	 *
	 * @param string $period    Time period in days.
	 * @param string $date_from Custom start date.
	 * @param string $date_to   Custom end date.
	 * @param string $role      Role filter.
	 *
	 * @since 1.0.0
	 */
	protected function render_view_trend( string $period = '30', string $date_from = '', string $date_to = '', string $role = '' ): void {
		$range = $this->get_date_range( $period, $date_from, $date_to );
		// PV-F-S13-01: the same small-cohort rule as the query-text cards (D-09,
		// extended 2026-10-27). A per-document or per-day series for a role of one or
		// two people is that person's reading, so it is withheld, not just their
		// search text.
		if ( $this->role_is_identifying( $role, 'view', $range['from'], $range['to'] ) ) {
			$this->render_small_cohort_note( $role );
			return;
		}

		global $wpdb;

		$view_table = $this->get_view_table_name();
		$rc         = $this->get_role_conditions( $role );
		$doc_cpt    = Content_Keys::document();
		$weekly     = $this->trend_is_weekly( $range );
		// S21-02: the distinct count is worked out only when the Visitors metric can
		// be shown. With identity tracking off every user_id is 0 and the column is
		// hidden at render, so the database is told to skip it.
		$visitors = $this->visitors_metric_available() ? 1 : 0;

		// Per site-local day, one aggregate per daylight-saving segment (F02-02);
		// cached like the other aggregates (PF-F13-1). The view log also holds FAQ
		// views and has no post_type column, so the series joins the post and keeps
		// the document type (F-S4-02); the slug is part of the cache key so renaming
		// the post type never serves the old aggregate. Over a long window the
		// bucket is the ISO week (F-S15-01), counted in SQL so a visitor active on
		// several days of a week is one visitor, under its own cache key.
		$results = $this->get_cached_aggregate(
			$weekly ? 'view_trend_weekly' : 'view_trend',
			array( $range['from'], $range['to'], $role, $doc_cpt, $visitors ),
			function () use ( $wpdb, $view_table, $range, $rc, $doc_cpt, $weekly, $visitors ) {
				return $this->query_daily_buckets(
					$range,
					'view_date',
					array( 'views', 'visitors' ),
					function ( int $offset, string $from, string $to ) use ( $wpdb, $view_table, $rc, $doc_cpt, $weekly, $visitors ) {
						// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table joined to wp_posts; result cached via get_cached_aggregate().
						return $wpdb->get_results(
							$wpdb->prepare(
								"SELECT DATE( v.viewed_at + INTERVAL %d SECOND ) - INTERVAL ( %d * WEEKDAY( v.viewed_at + INTERVAL %d SECOND ) ) DAY AS view_date,
                        COUNT(*) AS views,
                        COUNT(DISTINCT CASE WHEN %d = 1 THEN CASE WHEN v.user_id > 0 THEN v.user_id ELSE CONCAT('g_', v.id) END END) AS visitors
                 FROM %i v
                 INNER JOIN %i p ON p.ID = v.post_id AND p.post_type = %s
                 WHERE v.viewed_at >= %s AND v.viewed_at <= %s"
								// v is the only joined table carrying user_role, so the
								// unqualified column stays unambiguous.
								. ' AND ( %s = \'\' OR ( user_role IS NOT NULL AND NOT FIND_IN_SET( user_role, %s ) ) )'
								. ' AND ( %s = \'\' OR user_role = %s )'
								. ' GROUP BY view_date',
								$offset,
								$weekly ? 1 : 0,
								$offset,
								$visitors,
								$view_table,
								$wpdb->posts,
								$doc_cpt,
								$from,
								$to,
								$rc['excluded'],
								$rc['excluded'],
								$rc['role'],
								$rc['role']
							)
						);
						// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					}
				);
			}
		);

		if ( empty( $results ) ) {
			echo '<p>' . esc_html__( 'No view data available for this period. View trend data will appear once documents are viewed. View counts are updated hourly.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		// One point per site-local day (or ISO week) of the window, zero where nothing happened (FREE-M2).
		$results = $weekly
			? $this->fill_weekly_series( $range, $results, 'view_date', array( 'views', 'visitors' ) )
			: $this->fill_daily_series( $range, $results, 'view_date', array( 'views', 'visitors' ) );

		$labels   = array();
		$views    = array();
		$visitors = array();
		foreach ( $results as $row ) {
			$labels[]   = Clock::format_local_date( (string) $row->view_date, 'M j', (string) $row->view_date );
			$views[]    = (int) $row->views;
			$visitors[] = (int) $row->visitors;
		}
		$series = array(
			array(
				'heading' => __( 'Views', 'dantian-policy-management' ),
				'data'    => $views,
			),
		);
		if ( $this->visitors_metric_available() ) {
			$series[] = array(
				'heading' => __( 'Visitors', 'dantian-policy-management' ),
				'data'    => $visitors,
			);
		}
		list( $caption_first, $caption_last ) = $this->trend_caption_bounds( $range );
		$this->render_chart_with_table(
			'dpma-view-trend-chart',
			$weekly ? $this->view_trend_weekly_aria_label( $caption_first, $caption_last ) : $this->view_trend_aria_label( $caption_first, $caption_last ),
			$this->trend_label_heading( $weekly ),
			$labels,
			$series
		);
		if ( ! $this->visitors_metric_available() ) {
			$this->render_visitors_unavailable_note();
		}
		?>
		<?php
		Json_Island::defer( 'dpma-view-trend-data', $this->view_trend_island( $labels, $views, $visitors ) );
		?>
		<p class="description dpma-u-mt-12"><?php echo esc_html( $this->view_trend_description( $weekly ) ); ?></p>
		<?php
	}

	/**
	 * Get the view logs table name.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	protected function get_view_table_name(): string {
		global $wpdb;
		// Raw table name (no esc_sql): it is bound through the %i identifier
		// placeholder at every query site. esc_sql() + %i would double-quote.
		return $wpdb->prefix . 'dpma_view_logs';
	}

	/**
	 * Check if the view logs table exists.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	protected function view_logs_table_exists(): bool {
		if ( null !== self::$view_logs_table_exists ) {
			return self::$view_logs_table_exists;
		}

		global $wpdb;
		$table = $this->get_view_table_name();

		self::$view_logs_table_exists = dpma_owned_table_exists( $table );

		return self::$view_logs_table_exists;
	}

	/**
	 * Check whether any view-log rows exist (regardless of filter range).
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	protected function view_logs_has_rows(): bool {
		if ( null !== self::$view_logs_has_rows ) {
			return self::$view_logs_has_rows;
		}

		if ( ! $this->view_logs_table_exists() ) {
			self::$view_logs_has_rows = false;
			return false;
		}

		global $wpdb;
		$table = $this->get_view_table_name();
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Table identifier bound via the %i placeholder; existence-check only on a plugin-owned custom table (not object-cacheable).
			self::$view_logs_has_rows = ( null !== $wpdb->get_var( $wpdb->prepare( 'SELECT 1 FROM %i LIMIT 1', $table ) ) );
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return self::$view_logs_has_rows;
	}

	/**
	 * A document title as plain text, for chart labels and table cells.
	 *
	 * The function get_the_title() returns display-filtered text (texturized,
	 * entity-encoded, "Protected:" prefixed). A canvas draws that literally
	 * (`Staff&#8217;s`), and escaping it again for a table cell shows `&amp;amp;`.
	 * The stored title, stripped of tags and decoded, is correct for both;
	 * callers escape for their own output context.
	 *
	 * D-2 (F-S4-01) — it is the D-2 title filter's answer for the viewer
	 * rendering the page ({@see Visibility::title_for_viewer()}): a document the
	 * viewer may not see keeps its row and count under a neutral label. It is
	 * asked here, at render, and never inside get_cached_aggregate(): that
	 * transient is shared by every viewer of the period.
	 *
	 * @param int|string $post_id Post ID.
	 * @return string
	 * @since 1.0.0
	 */
	protected function plain_title( $post_id ): string {
		return Visibility::instance()->title_for_viewer( (int) $post_id );
	}

	/**
	 * Prime the post cache for the documents a ranked listing names.
	 *
	 * The top-N rows come from a custom-table aggregate, so no query has loaded
	 * the posts; each row's title and editor link would otherwise read its post
	 * on its own (one wp_posts query per row). One primed IN() read covers the
	 * list. No terms are read; the meta read is the D-2 title filter's gate keys,
	 * primed narrowly for a viewer the audience bypass does not cover.
	 *
	 * @param array<int,object> $rows Aggregate rows carrying a post_id property.
	 * @since 1.0.0
	 */
	protected function prime_listed_posts( array $rows ): void {
		$ids = array();
		foreach ( $rows as $row ) {
			$id = (int) ( $row->post_id ?? 0 );
			if ( $id > 0 ) {
				$ids[ $id ] = $id;
			}
		}

		if ( array() !== $ids ) {
			_prime_post_caches( array_values( $ids ), false, false );
			// The D-2 title filter reads the gate meta of each listed document.
			if ( ! Visibility::current_user_bypasses_audience() ) {
				Visibility::instance()->prime_gate_meta( array_values( $ids ) );
			}
		}
	}

	/**
	 * A document title cell: linked to the editor only for a viewer who can edit it.
	 *
	 * The analytics screen is open to `dpma_view_analytics` holders, including
	 * auditor roles without edit rights. For them get_edit_post_link() is null, and
	 * an `href=""` anchor just reloads this page.
	 *
	 * @param int|string|false $post_id Post ID.
	 * @return string Escaped HTML.
	 * @since 1.0.0
	 */
	protected function post_title_cell( $post_id ): string {
		$title = esc_html( $this->plain_title( $post_id ) );
		// A row whose title is withheld (D-2) is not linked either.
		$link = Visibility::instance()->user_can_see_title( (int) $post_id ) ? get_edit_post_link( (int) $post_id ) : null;

		return $link ? '<a href="' . esc_url( $link ) . '">' . $title . '</a>' : $title;
	}

	/**
	 * Whether the current user may create posts of a type (for "Create" buttons).
	 *
	 * Core enforces this on the target screen with a bare capability error, so the
	 * affordance is only offered to a user who can use it.
	 *
	 * @param string $post_type Post type slug.
	 * @return bool
	 * @since 1.0.0
	 */
	protected function can_create_posts_of( string $post_type ): bool {
		$object = get_post_type_object( $post_type );

		return $object && current_user_can( $object->cap->create_posts );
	}

	/**
	 * Render view statistics for documents.
	 *
	 * Queries the dpma_view_logs table so that views, unique visitors, and
	 * role filtering are all supported. Falls back to post-meta totals
	 * when the log table has no data yet (pre-upgrade views).
	 *
	 * @param string $period    Time period in days.
	 * @param string $date_from Custom start date.
	 * @param string $date_to   Custom end date.
	 * @param string $role      Role filter.
	 * @since 1.0.0
	 */
	protected function render_view_stats( string $period = '30', string $date_from = '', string $date_to = '', string $role = '' ): void {
		$range = $this->get_date_range( $period, $date_from, $date_to );
		// PV-F-S13-01: the same small-cohort rule as the query-text cards (D-09,
		// extended 2026-10-27). A per-document or per-day series for a role of one or
		// two people is that person's reading, so it is withheld, not just their
		// search text.
		if ( $this->role_is_identifying( $role, 'view', $range['from'], $range['to'] ) ) {
			$this->render_small_cohort_note( $role );
			return;
		}

		global $wpdb;

		$view_table = $this->get_view_table_name();
		$rc         = $this->get_role_conditions( $role );
		$doc_cpt    = Content_Keys::document();
		// S21-02: the distinct count is worked out only when the Visitors metric can
		// be shown (see render_view_trend()); it is part of the cache key below.
		$visitors = $this->visitors_metric_available() ? 1 : 0;

		// Query view logs for views + unique visitors per document — cached
		// via short-TTL transient; the JOIN+GROUP BY is the heaviest of the
		// analytics aggregates (F-1). The view log also holds FAQ views and has
		// no post_type column, so the join keeps the document type (F-S4-02); the
		// slug is part of the cache key so renaming the post type never serves
		// the old aggregate.
		$results = $this->get_cached_aggregate(
			'view_stats',
			array( $range['from'], $range['to'], $role, $doc_cpt, $visitors ),
			function () use ( $wpdb, $view_table, $range, $rc, $doc_cpt, $visitors ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table joined to wp_posts; result cached via get_cached_aggregate().
				return $wpdb->get_results(
					$wpdb->prepare(
						"SELECT v.post_id,
                        COUNT(*) AS views,
                        COUNT(DISTINCT CASE WHEN %d = 1 THEN CASE WHEN v.user_id > 0 THEN v.user_id ELSE CONCAT('g_', v.id) END END) AS visitors
                 FROM %i v
                 INNER JOIN %i p ON p.ID = v.post_id AND p.post_status = 'publish' AND p.post_type = %s
                 WHERE v.viewed_at >= %s AND v.viewed_at <= %s"
						// v is the only joined table carrying user_role, so the
						// unqualified column stays unambiguous.
						. ' AND ( %s = \'\' OR ( user_role IS NOT NULL AND NOT FIND_IN_SET( user_role, %s ) ) )'
						. ' AND ( %s = \'\' OR user_role = %s )'
						. ' GROUP BY v.post_id ORDER BY views DESC LIMIT 15',
						$visitors,
						$view_table,
						$wpdb->posts,
						$doc_cpt,
						$range['from'],
						$range['to'],
						$rc['excluded'],
						$rc['excluded'],
						$rc['role'],
						$rc['role']
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		);

		if ( empty( $results ) ) {
			// Show legacy lifetime totals only when no view-log data exists at all.
			if ( ! $this->view_logs_has_rows() ) {
				$this->render_view_stats_legacy();
				return;
			}

			echo '<p>' . esc_html__( 'No view data available for this period. View counts are updated hourly.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		$this->prime_listed_posts( $results );

		$show_visitors = $this->visitors_metric_available();

		// Prepare data for bar chart (views only – chart stays simple).
		$labels = array();
		$data   = array();

		foreach ( $results as $row ) {
			$labels[] = $this->plain_title( $row->post_id );
			$data[]   = (int) $row->views;
		}
		?>
		<div class="dpma-chart-container">
			<?php
			/*
			 * role="img" + aria-label. These bar charts already have a
			 * `<details><table>` alternative below them, so the DATA was
			 * reachable — but a bare <canvas> still announces nothing at all,
			 * so the picture itself had no accessible name (JS-B-13).
			 */
			?>
			<canvas id="dpma-views-chart" role="img" aria-label="<?php esc_attr_e( 'Most viewed documents, by view count.', 'dantian-policy-management' ); ?>"></canvas>
		</div>
		<?php
		Json_Island::defer(
			'dpma-views-chart-data',
			array(
				'labels' => $labels,
				'data'   => $data,
			)
		);
		?>

		<details class="dpma-u-mt-16">
			<summary class="dpma-table-toggle-summary"><?php esc_html_e( 'View as Table', 'dantian-policy-management' ); ?></summary>
			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Most viewed documents', 'dantian-policy-management' ); ?>">
			<table class="wp-list-table widefat fixed striped dpma-u-mt-8">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-col-number"><?php esc_html_e( 'Views', 'dantian-policy-management' ); ?></th>
						<?php if ( $show_visitors ) : ?>
						<th scope="col" class="dpma-col-number"><?php esc_html_e( 'Visitors', 'dantian-policy-management' ); ?></th>
						<?php endif; ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $results as $row ) : ?>
						<tr>
							<td><?php echo wp_kses_post( $this->post_title_cell( $row->post_id ) ); ?></td>
							<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (int) $row->views ) ); ?></td>
							<?php if ( $show_visitors ) : ?>
							<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (int) $row->visitors ) ); ?></td>
							<?php endif; ?>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			</div>
		</details>
		<?php
		if ( ! $show_visitors ) {
			$this->render_visitors_unavailable_note();
		}
	}

	/**
	 * Fallback: render view stats from the per-document view count (post meta).
	 *
	 * Used when the dpma_view_logs table has no rows (view logging off, or no
	 * logged view yet); the count is kept either way. No role filtering or
	 * visitors column.
	 *
	 * @since 1.0.0
	 */
	protected function render_view_stats_legacy(): void {
		$args = array(
			// F3-14 — the configured slug, as every other query in this class
			// does. With the literal, a site that renamed the CPT (a first-class
			// wizard step) saw "No view data available yet" even where legacy
			// meta totals existed.
			'post_type'      => Content_Keys::document(),
			'post_status'    => 'publish',
			'posts_per_page' => 15,
			// D0044: declared intent. Admin report: titles are gated per viewer
			// by D-2 (plain_title()), so the document set is not visibility-scoped.
			'dpma_apply_visibility' => false,
			// PERF-F22: this query never reads found_posts or max_num_pages and
			// never paginates — it renders a fixed top-15 chart. Without the
			// flag WP adds SQL_CALC_FOUND_ROWS, which on a meta-JOINed,
			// meta_value_num-ordered query forces MySQL to materialise the
			// whole matching set instead of stopping at LIMIT 15, then costs a
			// second SELECT FOUND_ROWS(). SQL_CALC_FOUND_ROWS is also
			// deprecated as of MySQL 8.0.17.
			'no_found_rows'  => true,
			// Ordered by the named NUMERIC clause below (core sorts by
			// CAST(meta_value AS SIGNED)), so no meta_key and one postmeta join.
			'orderby'        => array( 'views' => 'DESC' ),
			'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Legacy fallback only (no view-log rows yet): a fixed top-15 read, no found_rows, of the documents with a lifetime view count above 0; ordering by that value is a filesort over the viewed documents only.
				'views' => array(
					'key'     => '_dpma_view_count',
					'value'   => '0',
					'compare' => '>',
					'type'    => 'NUMERIC',
				),
			),
		);

		$query = new \WP_Query( $args );

		if ( ! $query->have_posts() ) {
			echo '<p>' . esc_html__( 'No view data available yet.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		$labels = array();
		$data   = array();

		while ( $query->have_posts() ) {
			$query->the_post();
			$view_count = (int) get_post_meta( get_the_ID(), '_dpma_view_count', true );

			$labels[] = $this->plain_title( get_the_ID() );
			$data[]   = $view_count;
		}

		wp_reset_postdata();
		?>
		<p class="description"><?php esc_html_e( 'Showing each document\'s total view count. Role filtering and visitor counts appear once the view log has recorded views.', 'dantian-policy-management' ); ?></p>
		<div class="dpma-chart-container">
			<?php
			/*
			 * role="img" + aria-label. These bar charts already have a
			 * `<details><table>` alternative below them, so the DATA was
			 * reachable — but a bare <canvas> still announces nothing at all,
			 * so the picture itself had no accessible name (JS-B-13).
			 */
			?>
			<canvas id="dpma-views-chart" role="img" aria-label="<?php esc_attr_e( 'Most viewed documents, by legacy view count.', 'dantian-policy-management' ); ?>"></canvas>
		</div>
		<?php
		Json_Island::defer(
			'dpma-views-chart-data',
			array(
				'labels' => $labels,
				'data'   => $data,
			)
		);
		?>

		<details class="dpma-u-mt-16">
			<summary class="dpma-table-toggle-summary"><?php esc_html_e( 'View as Table', 'dantian-policy-management' ); ?></summary>
			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Most viewed documents, legacy view count', 'dantian-policy-management' ); ?>">
			<table class="wp-list-table widefat fixed striped dpma-u-mt-8">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></th>
						<th scope="col" class="dpma-col-number"><?php esc_html_e( 'Views', 'dantian-policy-management' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					$query->rewind_posts();
					while ( $query->have_posts() ) :
						$query->the_post();
						$view_count = (int) get_post_meta( get_the_ID(), '_dpma_view_count', true );
						?>
						<tr>
							<td><?php echo wp_kses_post( $this->post_title_cell( get_the_ID() ) ); ?></td>
							<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( $view_count ) ); ?></td>
						</tr>
					<?php endwhile; ?>
				</tbody>
			</table>
			</div>
		</details>
		<?php
		wp_reset_postdata();
	}

	/**
	 * Get the PDF downloads table name.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	protected function get_download_table_name(): string {
		global $wpdb;
		return $wpdb->prefix . 'dpma_pdf_downloads';
	}

	/**
	 * Cached download-log table existence check for this request.
	 *
	 * @var bool|null
	 */
	private static ?bool $download_logs_table_exists = null;

	/**
	 * Check if the PDF downloads table exists.
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	protected function download_logs_table_exists(): bool {
		if ( null !== self::$download_logs_table_exists ) {
			return self::$download_logs_table_exists;
		}

		global $wpdb;
		$table = $this->get_download_table_name();

		self::$download_logs_table_exists = dpma_owned_table_exists( $table );

		return self::$download_logs_table_exists;
	}

	/**
	 * Render download statistics for documents.
	 *
	 * Queries the dpma_pdf_downloads table for the most downloaded documents
	 * in the selected period. Follows the same pattern as render_view_stats().
	 *
	 * @param string $period    Time period in days.
	 *
	 * @param string $date_from Custom start date.
	 * @param string $date_to   Custom end date.
	 * @param string $role      Role filter.
	 * @since 1.0.0
	 */
	protected function render_download_stats( string $period = '30', string $date_from = '', string $date_to = '', string $role = '' ): void {
		$range = $this->get_date_range( $period, $date_from, $date_to );
		// PV-F-S13-01: the same small-cohort rule as the query-text cards (D-09,
		// extended 2026-10-27). A per-document or per-day series for a role of one or
		// two people is that person's reading, so it is withheld, not just their
		// search text.
		if ( $this->role_is_identifying( $role, 'download', $range['from'], $range['to'] ) ) {
			$this->render_small_cohort_note( $role );
			return;
		}

		if ( ! $this->download_logs_table_exists() ) {
			echo '<p>' . esc_html__( 'Download tracking table not found. Please deactivate and reactivate the plugin to create it.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		$rc      = $this->get_role_conditions( $role );
		$results = $this->query_download_stats( $range, $rc );

		if ( empty( $results ) ) {
			echo '<p>' . esc_html__( 'No download data available for this period.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		$this->prime_listed_posts( $results );

		$labels = array();
		$data   = array();

		foreach ( $results as $row ) {
			$labels[] = $this->plain_title( $row->post_id );
			$data[]   = (int) $row->downloads;
		}
		?>
		<div class="dpma-chart-container">
			<?php
			/*
			 * role="img" + aria-label. These bar charts already have a
			 * `<details><table>` alternative below them, so the DATA was
			 * reachable — but a bare <canvas> still announces nothing at all,
			 * so the picture itself had no accessible name (JS-B-13).
			 */
			?>
			<canvas id="dpma-downloads-chart" role="img" aria-label="<?php esc_attr_e( 'Most downloaded documents, by download count.', 'dantian-policy-management' ); ?>"></canvas>
		</div>
		<?php
		Json_Island::defer(
			'dpma-downloads-chart-data',
			array(
				'labels' => $labels,
				'data'   => $data,
			)
		);
		?>

		<details class="dpma-u-mt-16">
			<summary class="dpma-table-toggle-summary"><?php esc_html_e( 'View as Table', 'dantian-policy-management' ); ?></summary>
			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Most downloaded documents', 'dantian-policy-management' ); ?>">
			<?php $this->render_download_table( $results ); ?>
			</div>
		</details>
		<?php
	}

	/**
	 * Most-downloaded documents in the range: post_id and total downloads.
	 *
	 * @since 1.0.0
	 *
	 * @param array{from:string,to:string}       $range Date range (UTC bounds).
	 * @param array{excluded:string,role:string} $rc    Role conditions.
	 * @return array<int,object> Rows: post_id, downloads — top 15 by downloads.
	 */
	protected function query_download_stats( array $range, array $rc ): array {
		global $wpdb;

		$dl_table = $this->get_download_table_name();

		// Cached via short-TTL transient; JOIN+GROUP BY aggregate (F-1).
		return (array) $this->get_cached_aggregate(
			'download_stats',
			array( $range['from'], $range['to'], $rc['role'] ),
			static function () use ( $wpdb, $dl_table, $range, $rc ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table joined to wp_posts; result cached via get_cached_aggregate().
				return $wpdb->get_results(
					$wpdb->prepare(
						"SELECT d.post_id, COUNT(*) AS downloads
                 FROM %i d
                 INNER JOIN %i p ON p.ID = d.post_id AND p.post_status = 'publish'
                 WHERE d.downloaded_at >= %s AND d.downloaded_at <= %s"
						// d is the only joined table carrying user_role, so the
						// unqualified column stays unambiguous.
						. ' AND ( %s = \'\' OR ( user_role IS NOT NULL AND NOT FIND_IN_SET( user_role, %s ) ) )'
						. ' AND ( %s = \'\' OR user_role = %s )'
						. ' GROUP BY d.post_id ORDER BY downloads DESC LIMIT 15',
						$dl_table,
						$wpdb->posts,
						$range['from'],
						$range['to'],
						$rc['excluded'],
						$rc['excluded'],
						$rc['role'],
						$rc['role']
					)
				);
				// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		);
	}

	/**
	 * Print the most-downloaded documents table: Document and Downloads.
	 *
	 * @since 1.0.0
	 *
	 * @param array<int,object> $results Rows from query_download_stats().
	 */
	protected function render_download_table( array $results ): void {
		?>
		<table class="wp-list-table widefat fixed striped dpma-u-mt-8">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></th>
					<th scope="col" class="dpma-col-number"><?php esc_html_e( 'Downloads', 'dantian-policy-management' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $results as $row ) : ?>
					<tr>
						<td><?php echo wp_kses_post( $this->post_title_cell( $row->post_id ) ); ?></td>
						<td class="dpma-col-number"><?php echo esc_html( number_format_i18n( (int) $row->downloads ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}

	/**
	 * Render download trend chart (daily downloads over time).
	 *
	 * @param string $period    Time period in days.
	 * @param string $date_from Custom start date.
	 * @param string $date_to   Custom end date.
	 * @param string $role      Role filter.
	 * @since 1.0.0
	 */
	protected function render_download_trend( string $period = '30', string $date_from = '', string $date_to = '', string $role = '' ): void {
		$range = $this->get_date_range( $period, $date_from, $date_to );
		// PV-F-S13-01: the same small-cohort rule as the query-text cards (D-09,
		// extended 2026-10-27). A per-document or per-day series for a role of one or
		// two people is that person's reading, so it is withheld, not just their
		// search text.
		if ( $this->role_is_identifying( $role, 'download', $range['from'], $range['to'] ) ) {
			$this->render_small_cohort_note( $role );
			return;
		}

		if ( ! $this->download_logs_table_exists() ) {
			echo '<p>' . esc_html__( 'Download tracking table not found.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		global $wpdb;

		$dl_table = $this->get_download_table_name();
		$rc       = $this->get_role_conditions( $role );
		$weekly   = $this->trend_is_weekly( $range );

		// Per site-local day (or ISO week over a long window, F-S15-01, counted in
		// SQL so a user is one user per week), one aggregate per daylight-saving
		// segment (F02-02); cached like the other aggregates (PF-F13-1).
		$results = $this->get_cached_aggregate(
			$weekly ? 'download_trend_weekly' : 'download_trend',
			array( $range['from'], $range['to'], $role ),
			function () use ( $wpdb, $dl_table, $range, $rc, $weekly ) {
				return $this->query_daily_buckets(
					$range,
					'dl_date',
					array( 'downloads', 'users' ),
					function ( int $offset, string $from, string $to ) use ( $wpdb, $dl_table, $rc, $weekly ) {
						// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Direct query on a plugin-owned custom table; result cached via get_cached_aggregate().
						return $wpdb->get_results(
							$wpdb->prepare(
								"SELECT DATE( downloaded_at + INTERVAL %d SECOND ) - INTERVAL ( %d * WEEKDAY( downloaded_at + INTERVAL %d SECOND ) ) DAY AS dl_date,
                        COUNT(*) AS downloads,
                        COUNT(DISTINCT CASE WHEN user_id > 0 THEN user_id ELSE CONCAT('g_', id) END) AS users
                 FROM %i
                 WHERE downloaded_at >= %s AND downloaded_at <= %s"
								. ' AND ( %s = \'\' OR ( user_role IS NOT NULL AND NOT FIND_IN_SET( user_role, %s ) ) )'
								. ' AND ( %s = \'\' OR user_role = %s )'
								. ' GROUP BY dl_date',
								$offset,
								$weekly ? 1 : 0,
								$offset,
								$dl_table,
								$from,
								$to,
								$rc['excluded'],
								$rc['excluded'],
								$rc['role'],
								$rc['role']
							)
						);
						// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
					}
				);
			}
		);

		if ( empty( $results ) ) {
			echo '<p>' . esc_html__( 'No download data available for this period. Download trend data will appear once documents are downloaded as PDF.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		// One point per site-local day (or ISO week) of the window, zero where nothing happened (FREE-M2).
		$results = $weekly
			? $this->fill_weekly_series( $range, $results, 'dl_date', array( 'downloads', 'users' ) )
			: $this->fill_daily_series( $range, $results, 'dl_date', array( 'downloads', 'users' ) );

		$labels    = array();
		$downloads = array();
		$users     = array();
		foreach ( $results as $row ) {
			$labels[]    = Clock::format_local_date( (string) $row->dl_date, 'M j', (string) $row->dl_date );
			$downloads[] = (int) $row->downloads;
			$users[]     = (int) $row->users;
		}
		list( $caption_first, $caption_last ) = $this->trend_caption_bounds( $range );
		$this->render_chart_with_table(
			'dpma-download-trend-chart',
			$weekly
				? sprintf(
					/* translators: 1: first date in the range, 2: last date in the range. */
					__( 'Weekly PDF downloads and unique users from %1$s to %2$s, each point the week of the date shown.', 'dantian-policy-management' ),
					$caption_first,
					$caption_last
				)
				: sprintf(
					/* translators: 1: first date in the range, 2: last date in the range. */
					__( 'Daily PDF downloads and unique users from %1$s to %2$s.', 'dantian-policy-management' ),
					$caption_first,
					$caption_last
				),
			$this->trend_label_heading( $weekly ),
			$labels,
			array(
				array(
					'heading' => __( 'Downloads', 'dantian-policy-management' ),
					'data'    => $downloads,
				),
				array(
					'heading' => __( 'Users', 'dantian-policy-management' ),
					'data'    => $users,
				),
			)
		);
		?>
		<?php
		Json_Island::defer(
			'dpma-download-trend-data',
			array(
				'labels'    => $labels,
				'downloads' => $downloads,
				'users'     => $users,
			)
		);
		?>
		<p class="description dpma-u-mt-12"><?php echo esc_html( $weekly ? __( 'Weekly PDF downloads and unique users over selected period.', 'dantian-policy-management' ) : __( 'Daily PDF downloads and unique users over selected period.', 'dantian-policy-management' ) ); ?></p>
		<?php
	}
}
