<?php
/**
 * Pending Approvals admin page (Free).
 *
 * Provides the centralised version-approval queue for site administrators
 * and document owners: one approve/reject action per pending version. An
 * extension may replace this controller through the
 * `dpma_pending_approvals_handler_class` filter.
 *
 * @package Dpma
 */

namespace Dpma\Admin;

use Dpma\Approver_Rule;
use Dpma\Content_Keys;
use Dpma\Feature_Flags;
use Dpma\Kpi_Invalidation;
use Dpma\Meta_Fields;
use Dpma\Plugin;
use Dpma\Privacy_Registry;
use Dpma\Query_Args;
use Dpma\Redirect_Notice;
use Dpma\Request;
use Dpma\Visibility;
use Dpma\Wizard_Pages;

defined( 'ABSPATH' ) || exit;

require_once dirname( __DIR__ ) . '/class-kpi-invalidation.php';

/**
 * Pending Approvals page controller (Free).
 *
 * @package Dpma
 * @phpstan-consistent-constructor
 */
class Pending_Approvals {

	/**
	 * Singleton instance. Protected + static so subclasses get their own slot
	 * via late static binding in instance().
	 *
	 * @var static|null
	 */
	protected static ?Pending_Approvals $instance = null;

	/**
	 * Singleton. Uses late static binding so a subclass returns its own
	 * instance rather than this base.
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
		add_action( 'admin_init', array( $this, 'handle_actions' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		// R-09 — give document owners who cannot open the admin queue a route
		// to it. Instantiated on admin requests only, which is sufficient: the
		// admin-bar node is only required inside wp-admin.
		add_action( 'admin_bar_menu', array( $this, 'add_owner_admin_bar_node' ), 80 );
		add_action( 'admin_page_access_denied', array( $this, 'redirect_denied_owner' ) );
		// LEAD-1 — the documents list the approver's admin-bar node links to.
		add_action( 'pre_get_posts', array( $this, 'filter_awaiting_approval_list' ) );
		// The cached front-end queue URL is dropped by Plugin::register_kpi_cache_invalidation(),
		// which is bound on every request — a block-editor (REST), WP-CLI or cron page
		// write never constructs this admin-only controller.
	}

	/**
	 * Per-request cache of pending-version counts keyed by user ID.
	 *
	 * @var array<int,int>
	 */
	private array $user_pending_counts = array();

	/**
	 * Number of documents with a version awaiting this user's approval.
	 *
	 * Ownership is a slug in post meta mapped to a user by the
	 * `dpma_document_owner_assignments` option, so the mapping is inverted: the
	 * slugs assigned to this user are read from the option and one query counts
	 * the pending documents that carry one of them. A user who owns no slug (the
	 * common case) costs no query, and neither does an owner while nothing at all is
	 * pending (the site-wide count is a cached transient and bounds this one from
	 * above). Otherwise the total is read from `found_posts`, so the count has no
	 * ceiling, and held per user across requests: the cached value records the
	 * generation it was counted under, the same one as the viewer count, which every
	 * pending, approve, reject, withdraw and owner-assignment event bumps (see
	 * owner_count_key()). Cached per request too.
	 *
	 * The count is of the queue's rows, and a row needs the read rule. An eligible
	 * owner is named on every document they own, so reads them all and the total
	 * stands. An owner who is not eligible reads only by the view rule, so theirs
	 * are asked one by one ({@see self::readable_owned_pending_count()}).
	 *
	 * @param int $user_id User ID.
	 * @return int
	 * @since 1.0.0
	 */
	public function get_pending_count_for_user( int $user_id ): int {
		if ( isset( $this->user_pending_counts[ $user_id ] ) ) {
			return $this->user_pending_counts[ $user_id ];
		}

		$count = 0;
		$slugs = array();
		if ( $user_id > 0 ) {
			$assignments = get_option( 'dpma_document_owner_assignments', array() );
			foreach ( is_array( $assignments ) ? $assignments : array() as $slug => $assigned_user_id ) {
				if ( absint( $assigned_user_id ) === $user_id ) {
					$slugs[] = (string) $slug;
				}
			}
		}

		if ( array() !== $slugs && 0 !== $this->get_pending_count() ) {
			// F-S19-02 — the admin bar asks on every admin page; hold the answer per user.
			// The generation is read first and stored with the result (F-S35-02).
			$cache_key  = self::owner_count_key( $user_id );
			$generation = self::count_generation();
			$cached     = self::read_cached_count( $cache_key, $generation );
			if ( null !== $cached ) {
				$this->user_pending_counts[ $user_id ] = $cached;
				return $this->user_pending_counts[ $user_id ];
			}

			$count = Approver_Rule::is_eligible( $user_id )
				? $this->owned_pending_total( $slugs )
				: $this->readable_owned_pending_count( $user_id );
			set_transient(
				$cache_key,
				array(
					'g' => $generation,
					'n' => $count,
				),
				self::VIEWER_COUNT_TTL
			);
		}

		$this->user_pending_counts[ $user_id ] = $count;
		return $count;
	}

	/**
	 * How many pending documents carry one of the given owner slugs.
	 *
	 * @param string[] $slugs Owner slugs.
	 * @return int
	 */
	private function owned_pending_total( array $slugs ): int {
		// The owner IN on meta_value is unindexed, but runs only for a slug-holding
		// owner, reads 1 row and is cached per user.
		$query = new \WP_Query(
			Query_Args::with_pending_version(
				array(
					'post_type'      => Content_Keys::document(),
					'post_status'    => 'any',
					'posts_per_page' => 1, // Only the total is read.
					'fields'         => 'ids',
				),
				array(
					'key'     => 'dpma_document_owner',
					'value'   => $slugs,
					'compare' => 'IN',
				)
			)
		);

		return (int) $query->found_posts;
	}

	/**
	 * How many pending documents a user owns and may read: the rows the queue gives
	 * an owner who is not eligible.
	 *
	 * Walks the queue in the keyset chunks the viewer count uses, so it has no
	 * ceiling either; only such an owner pays for it, and the caller holds the answer
	 * per user.
	 *
	 * @param int $user_id User ID.
	 * @return int
	 */
	private function readable_owned_pending_count( int $user_id ): int {
		$meta_fields = Meta_Fields::instance();
		$visibility  = Visibility::instance();
		$count       = 0;
		$after_id    = 0;
		do {
			$chunk = $this->pending_ids_for_count( Content_Keys::document(), $after_id );
			if ( array() !== $chunk ) {
				_prime_post_caches( $chunk, false, false );
				$visibility->prime_meta_keys( $chunk, array( 'dpma_document_owner' ) );
				foreach ( $chunk as $document_id ) {
					if ( $meta_fields->resolve_document_owner( $document_id ) === $user_id
						&& $visibility->user_can_read_document( $document_id, $user_id ) ) {
						++$count;
					}
				}
				$after_id = max( $chunk );
			}
			// A chunk shorter than the ceiling is the last one.
			$more = count( $chunk ) >= self::VIEWER_SCAN_LIMIT;
		} while ( $more );

		return $count;
	}

	/**
	 * Permalink of the published page that hosts [dpma_pending_approvals].
	 *
	 * The page the setup wizard stored wins when it is still published and still
	 * holds the shortcode; otherwise the newest published page that does is used.
	 *
	 * @return string URL, or '' when no such page exists.
	 * @since 1.0.0
	 */
	public function get_frontend_queue_url(): string {
		$cached = get_transient( 'dpma_frontend_queue_url' );
		if ( false !== $cached ) {
			return 'none' === $cached ? '' : (string) $cached;
		}

		$url     = '';
		$page_id = Wizard_Pages::live_page_id( 'pending_approvals' );
		// live_page_id() also admits a private page, which 404s for the
		// subscribers being redirected here, and an admin may have removed the
		// shortcode, so the pointer is trusted only when both still hold.
		if ( $page_id > 0
			&& 'publish' === get_post_status( $page_id )
			&& has_shortcode( (string) get_post_field( 'post_content', $page_id ), 'dpma_pending_approvals' ) ) {
			$url = (string) get_permalink( $page_id );
		}

		if ( '' === $url ) {
			$pages = get_posts(
				array(
					'post_type'        => 'page',
					'post_status'      => 'publish',
					's'                => '[dpma_pending_approvals',
					'posts_per_page'   => 5,
					'no_found_rows'    => true,
					'suppress_filters' => false,
				)
			);
			foreach ( $pages as $page ) {
				if ( has_shortcode( (string) $page->post_content, 'dpma_pending_approvals' ) ) {
					$url = (string) get_permalink( $page );
					break;
				}
			}
		}

		set_transient( 'dpma_frontend_queue_url', '' === $url ? 'none' : $url, DAY_IN_SECONDS );
		return $url;
	}

	/**
	 * Forget the cached front-end queue URL.
	 *
	 * @since 1.0.0
	 */
	public function flush_frontend_queue_url(): void {
		delete_transient( 'dpma_frontend_queue_url' );
	}

	/**
	 * Admin-bar route to the pending changes awaiting this user.
	 *
	 * A holder of an approver role (`dpma_approver_roles`) without
	 * `dpma_manage_settings` has no queue page and owns no slug the owner count
	 * reads, so the approver arm of the decision rule had no entry point
	 * (LEAD-1): they get "N awaiting your approval", linking to where they can
	 * reach those documents ({@see self::decision_route_url()}).
	 * Anyone else gets the owner's "Approvals (N)" node for document owners with
	 * pending versions.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar.
	 * @since 1.0.0
	 */
	public function add_owner_admin_bar_node( $wp_admin_bar ): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		// The role check costs no query, so nobody outside the approver roles
		// pays for the approver scan.
		if ( ! current_user_can( 'dpma_manage_settings' ) && Meta_Fields::instance()->current_user_holds_approver_role() ) {
			$this->add_approver_admin_bar_node( $wp_admin_bar );
			return;
		}

		$count = $this->get_pending_count_for_user( get_current_user_id() );
		if ( $count < 1 ) {
			return;
		}

		if ( current_user_can( 'dpma_manage_settings' ) ) {
			$href = admin_url( 'admin.php?page=dpma-pending-approvals' );
		} else {
			$href = $this->decision_route_url();
			if ( '' === $href ) {
				return;
			}
		}

		$wp_admin_bar->add_node(
			array(
				'id'    => 'dpma-approvals',
				'title' => esc_html(
					sprintf(
						/* translators: %s: number of document versions awaiting the user's approval. */
						_n( 'Approvals (%s)', 'Approvals (%s)', $count, 'dantian-policy-management' ),
						number_format_i18n( $count )
					)
				),
				'href'  => esc_url( $href ),
			)
		);
	}

	/**
	 * Query var of the documents list filtered to the pending changes the
	 * current user may decide (LEAD-1): `edit.php?post_type=<document>&dpma_awaiting_approval=1`.
	 *
	 * @since 1.0.0
	 */
	public const AWAITING_APPROVAL_QUERY_VAR = 'dpma_awaiting_approval';

	/**
	 * Scope a cached count row is stamped with when it holds the approver count
	 * (see approver_pending_count()); an owner or viewer row carries none.
	 *
	 * @var string
	 */
	private const APPROVER_COUNT_SCOPE = 'approver';

	/**
	 * Per-request cache of the current user's approver count.
	 *
	 * @var array{count:int,truncated:bool}|null
	 */
	private ?array $approver_pending = null;

	/**
	 * Per-request result of {@see self::decidable_pending_document_ids()}, for the user it was run for.
	 *
	 * Held so the filtered documents list and the admin-bar count of the same
	 * request share one scan; the user ID is part of the key, so a request that
	 * switches user never serves one user's answer to another.
	 *
	 * @var array{user:int,ids:int[],truncated:bool}|null
	 */
	private ?array $decidable_memo = null;

	/**
	 * Number of documents shown by the filtered documents list this request.
	 *
	 * @var int
	 */
	private int $awaiting_list_count = 0;

	/**
	 * Whether the scan behind the filtered documents list stopped at its limit, so more may be waiting.
	 *
	 * @var bool
	 */
	private bool $awaiting_list_truncated = false;

	/**
	 * The admin-bar "N awaiting your approval" node of an approver-role holder.
	 *
	 * @param \WP_Admin_Bar $wp_admin_bar Admin bar.
	 */
	private function add_approver_admin_bar_node( $wp_admin_bar ): void {
		$pending = $this->approver_pending_count();
		// A scan cut short that found none may still have some beyond its limit: draw "0+".
		if ( $pending['count'] < 1 && ! $pending['truncated'] ) {
			return;
		}

		$number = number_format_i18n( $pending['count'] );
		$title  = $pending['truncated']
			? sprintf(
				/* translators: %s: number of pending document changes the user may decide, found among the first ones looked through; more may be waiting. */
				_n( '%s+ awaiting your approval', '%s+ awaiting your approval', $pending['count'], 'dantian-policy-management' ),
				$number
			)
			: sprintf(
				/* translators: %s: number of pending document changes the user may approve or reject. */
				_n( '%s awaiting your approval', '%s awaiting your approval', $pending['count'], 'dantian-policy-management' ),
				$number
			);

		$wp_admin_bar->add_node(
			array(
				'id'    => 'dpma-approvals',
				'title' => esc_html( $title ),
				'href'  => esc_url( $this->decision_route_url() ),
			)
		);
	}

	/**
	 * Where the current user reaches the changes waiting on them.
	 *
	 * Someone who can author documents has the admin list. Anyone else cannot open
	 * it (D0078: approvers do not edit), so they get the front-end queue, or with no
	 * queue page the preview of the first document they may decide, which carries
	 * the decision panel.
	 *
	 * @return string Unescaped URL, or '' when there is nowhere to send them.
	 */
	private function decision_route_url(): string {
		if ( Visibility::current_user_can_author() ) {
			return self::awaiting_approval_list_url();
		}

		$queue = $this->get_frontend_queue_url();
		if ( '' !== $queue ) {
			return $queue;
		}

		list( $ids ) = $this->decidable_pending_document_ids();
		if ( array() === $ids ) {
			return '';
		}

		return add_query_arg( array( 'dpma_preview_version' => '1' ), (string) get_permalink( $ids[0] ) );
	}

	/**
	 * The documents list filtered to the pending changes the current user may decide.
	 *
	 * @since 1.0.0
	 *
	 * @return string Unescaped URL.
	 */
	public static function awaiting_approval_list_url(): string {
		return add_query_arg(
			array(
				'post_type'                       => Content_Keys::document(),
				self::AWAITING_APPROVAL_QUERY_VAR => '1',
			),
			admin_url( 'edit.php' )
		);
	}

	/**
	 * The pending documents the current user may decide, from one bounded scan.
	 *
	 * The scan is the queue's own ({@see self::pending_document_ids()}, at most
	 * {@see self::VIEWER_SCAN_LIMIT}); each document is asked the one decision
	 * rule, Meta_Fields::user_can_decide_pending() (Approver_Rule::may_decide(),
	 * which asks for no edit right), after one prime of the scan's posts and of
	 * the one meta key the rule reads, the document owner. The posts are primed
	 * without their meta, so the staged bodies are not loaded to read that key.
	 * Held for the request, per user: the documents list and the admin-bar count
	 * of one page load run the scan once. A change the user submitted and may not
	 * approve while someone else can (D0079) is left out, so the admin-bar count, the
	 * list it links to and the menu bubble agree on what the viewer can act on.
	 *
	 * @return array{0:int[],1:bool} The documents, and whether the scan was cut at the ceiling.
	 */
	private function decidable_pending_document_ids(): array {
		$user_id = get_current_user_id();
		if ( null !== $this->decidable_memo && $user_id === $this->decidable_memo['user'] ) {
			return array( $this->decidable_memo['ids'], $this->decidable_memo['truncated'] );
		}

		$document_cpt = Content_Keys::document();
		$ids          = self::pending_document_ids( $document_cpt );
		$truncated    = self::pending_scan_truncated( $document_cpt );
		if ( array() !== $ids ) {
			_prime_post_caches( $ids, false, false );
			Visibility::instance()->prime_meta_keys( $ids, array( 'dpma_document_owner' ) );
			$meta_fields = Meta_Fields::instance();
			$ids         = array_values( array_filter( $ids, static fn( int $id ): bool => $meta_fields->user_can_decide_pending( $id ) ) );
			// What they can act on, as the menu bubble and the Overview tile count it:
			// not a change they submitted and may not approve (D0079).
			$ids = self::without_unsignable_own_changes( $ids );
		}

		$this->decidable_memo = array(
			'user'      => $user_id,
			'ids'       => $ids,
			'truncated' => $truncated,
		);

		return array( $ids, $truncated );
	}

	/**
	 * How many pending changes the current user may decide, for the admin bar.
	 *
	 * Nothing pending site-wide (the cached global count) costs no scan. The
	 * answer is held in the user's owner-count row under the shared generation,
	 * so every pending, approve, reject, withdraw and owner-assignment event makes
	 * it stale, and a role change drops it ({@see self::forget_viewer_count()}).
	 * The row is stamped with its scope, so an owner count stored there is never
	 * read as this one, nor this one as an owner count.
	 *
	 * @return array{count:int,truncated:bool}
	 */
	private function approver_pending_count(): array {
		if ( null !== $this->approver_pending ) {
			return $this->approver_pending;
		}

		$user_id = get_current_user_id();
		if ( $user_id <= 0 || 0 === $this->get_pending_count() ) {
			$this->approver_pending = array(
				'count'     => 0,
				'truncated' => false,
			);
			return $this->approver_pending;
		}

		// The generation is read first and stored with the result (F-S35-02).
		$cache_key  = self::owner_count_key( $user_id );
		$generation = self::count_generation();
		$cached     = self::read_cached_row( $cache_key, $generation, self::APPROVER_COUNT_SCOPE );
		if ( null !== $cached ) {
			$this->approver_pending = array(
				'count'     => $cached['n'],
				'truncated' => $cached['t'],
			);
			return $this->approver_pending;
		}

		list( $ids, $truncated ) = $this->decidable_pending_document_ids();
		$this->approver_pending  = array(
			'count'     => count( $ids ),
			'truncated' => $truncated,
		);
		set_transient(
			$cache_key,
			array(
				'g' => $generation,
				'n' => $this->approver_pending['count'],
				's' => self::APPROVER_COUNT_SCOPE,
				't' => $truncated,
			),
			self::VIEWER_COUNT_TTL
		);

		return $this->approver_pending;
	}

	/**
	 * Narrow the documents list to the pending changes the current user may
	 * decide, when it was opened with {@see self::AWAITING_APPROVAL_QUERY_VAR}.
	 *
	 * Hooked to `pre_get_posts`; only the main query of the documents list
	 * screen is touched. The documents are the ones the admin-bar node counts;
	 * none lists nothing (`post__in` of 0), never everything.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Query $query The query being prepared.
	 * @return void
	 */
	public function filter_awaiting_approval_list( $query ): void {
		global $pagenow;

		if ( ! $query instanceof \WP_Query || ! is_admin() || 'edit.php' !== $pagenow || ! $query->is_main_query() ) {
			return;
		}

		$document_cpt = Content_Keys::document();
		if ( $document_cpt !== $query->get( 'post_type' ) || '1' !== Request::get_key( self::AWAITING_APPROVAL_QUERY_VAR, array( '1' ) ) ) {
			return;
		}

		list( $ids, $truncated ) = $this->decidable_pending_document_ids();
		$requested               = array_filter( array_map( 'intval', (array) $query->get( 'post__in' ) ) );
		if ( array() !== $requested ) {
			$ids = array_values( array_intersect( $ids, $requested ) );
		}

		$this->awaiting_list_count     = count( $ids );
		$this->awaiting_list_truncated = $truncated;
		$query->set( 'post__in', array() === $ids ? array( 0 ) : $ids );
		add_filter( 'views_edit-' . $document_cpt, array( $this, 'add_awaiting_approval_view' ) );
	}

	/**
	 * Name the filtered documents list in the list's views row, as the current view.
	 *
	 * Added by filter_awaiting_approval_list() only while the filter is on, so the
	 * reader can see what the list holds and leave it through "All".
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $views View links, keyed by view.
	 * @return array<string,string>
	 */
	public function add_awaiting_approval_view( $views ): array {
		$views = is_array( $views ) ? $views : array();

		$views['dpma-awaiting-approval'] = sprintf(
			'<a href="%1$s" class="current" aria-current="page">%2$s <span class="count">(%3$s)</span></a>',
			esc_url( self::awaiting_approval_list_url() ),
			esc_html__( 'Awaiting your approval', 'dantian-policy-management' ),
			esc_html( number_format_i18n( $this->awaiting_list_count ) . ( $this->awaiting_list_truncated ? '+' : '' ) )
		);

		return $views;
	}

	/**
	 * Front-end queue URL to send a denied approvals-page request to.
	 *
	 * @return string URL, or '' when the request was for another page or no queue page exists.
	 * @since 1.0.0
	 */
	public function denied_redirect_target(): string {
		if ( 'dpma-pending-approvals' !== Request::get_key( 'page' ) ) {
			return '';
		}
		return $this->get_frontend_queue_url();
	}

	/**
	 * Send a denied approvals-page request to the front-end queue.
	 *
	 * @since 1.0.0
	 */
	public function redirect_denied_owner(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$target = $this->denied_redirect_target();
		if ( '' !== $target ) {
			wp_safe_redirect( $target );
			exit;
		}
	}

	/**
	 * Enqueue admin assets on the Pending Approvals screen only.
	 * The confirm-reason-dialog module wires the Reject row action's
	 * `data-dpma-confirm-reason` attribute to a styled accessible
	 * `<dialog>` (replacing the previous inline `onclick="prompt(...)"`).
	 *
	 * @since 1.0.0
	 */
	public function enqueue_assets( string $hook ): void {
		// The hook prefix is locale-dependent; use a suffix check.
		if ( ! str_ends_with( $hook, '_page_dpma-pending-approvals' ) ) {
			return;
		}
		Plugin::enqueue_module( 'dpma-admin-confirm-reason-dialog' );
	}

	/**
	 * Most pending documents the non-administrator scope looks through — and the
	 * [dpma_pending_approvals] shortcode, which shares the ceiling.
	 *
	 * Only documents that carry an in-flight version count, so this is far
	 * above any real queue. A scan that reaches it says so
	 * ({@see pending_scan_truncated()}): the surfaces ask for one row more than
	 * this to tell "exactly the ceiling" from "more".
	 */
	public const VIEWER_SCAN_LIMIT = 500;

	/**
	 * Whether the latest pending-document scan of a document type was cut at
	 * {@see self::VIEWER_SCAN_LIMIT}, `post type => bool` (F-S48-02).
	 *
	 * @var array<string,bool>
	 */
	private static array $scan_truncated = array();

	/**
	 * IDs of the documents that carry a pending version.
	 *
	 * At most {@see self::VIEWER_SCAN_LIMIT}; whether there were more is
	 * {@see pending_scan_truncated()}.
	 *
	 * @since 1.0.0
	 *
	 * @param string $document_cpt Document post type.
	 * @return int[]
	 */
	public static function pending_document_ids( string $document_cpt ): array {
		$query = new \WP_Query(
			Query_Args::with_pending_version(
				array(
					'post_type'      => $document_cpt,
					'post_status'    => 'any',
					// One more than the ceiling: how a scan that was cut is told from one that was not.
					'posts_per_page' => self::VIEWER_SCAN_LIMIT + 1,
					'no_found_rows'  => true,
					'fields'         => 'ids',
				)
			)
		);
		return self::cap_pending_scan( $document_cpt, array_map( 'intval', $query->posts ) );
	}

	/**
	 * Cut a pending-document scan to {@see self::VIEWER_SCAN_LIMIT} and record
	 * whether it had more (F-S48-02).
	 *
	 * @since 1.0.0
	 *
	 * @param string $document_cpt Document post type the scan was for.
	 * @param int[]  $ids          The scan, at most one row past the ceiling.
	 * @return int[] The first VIEWER_SCAN_LIMIT of them.
	 */
	public static function cap_pending_scan( string $document_cpt, array $ids ): array {
		self::$scan_truncated[ $document_cpt ] = count( $ids ) > self::VIEWER_SCAN_LIMIT;

		return array_slice( $ids, 0, self::VIEWER_SCAN_LIMIT );
	}

	/**
	 * Whether the latest pending-document scan of a document type was cut at the
	 * ceiling, so the list built from it is not the whole queue.
	 *
	 * @since 1.0.0
	 *
	 * @param string $document_cpt Document post type.
	 * @return bool
	 */
	public static function pending_scan_truncated( string $document_cpt ): bool {
		return self::$scan_truncated[ $document_cpt ] ?? false;
	}

	/**
	 * Whether the current (non-administrator) user may see a pending change in
	 * the queue: they own the document or may edit it. Everyone who may decide
	 * it can edit it (Meta_Fields::user_can_decide_pending(), D-03), so this
	 * also covers every decider; an owner who cannot edit sees the row without
	 * the Approve / Reject buttons.
	 *
	 * The one rule behind both the queue's rows
	 * ({@see Pending_Approvals_List_Table::scope_query_to_viewer()}) and the menu
	 * bubble's count ({@see self::get_pending_count_for_viewer()}).
	 *
	 * @since 1.0.0
	 *
	 * @param int $document_id Document with a pending version.
	 * @return bool
	 */
	public static function viewer_may_see_pending( int $document_id ): bool {
		$user_id = get_current_user_id();

		return current_user_can( 'edit_post', $document_id )
			|| ( $user_id > 0 && Meta_Fields::instance()->resolve_document_owner( $document_id ) === $user_id )
			|| Meta_Fields::instance()->user_can_decide_pending( $document_id );
	}

	/**
	 * The documents of a pending-document scan the current user may see, in
	 * scan order ({@see self::viewer_may_see_pending()} applied to each).
	 *
	 * The rule reads each document's post (edit_post's capability map) and its
	 * owner meta, so the posts and that one meta key are loaded for the whole scan
	 * before the first check (F-S17-01); no other meta, staged bodies included, is.
	 * The queue's rows ({@see Pending_Approvals_List_Table::scope_query_to_viewer()}) and the menu
	 * bubble's count ({@see self::get_pending_count_for_viewer()}) both filter
	 * through here, so they cannot drift apart in what they show or what they
	 * cost.
	 *
	 * @since 1.0.0
	 *
	 * @param int[] $document_ids Documents with a pending version.
	 * @return int[]
	 */
	public static function visible_pending_document_ids( array $document_ids ): array {
		$document_ids = array_map( 'intval', $document_ids );
		if ( array() === $document_ids ) {
			return array();
		}

		_prime_post_caches( $document_ids, false, false );
		Visibility::instance()->prime_meta_keys( $document_ids, array( 'dpma_document_owner' ) );

		return array_values( array_filter( $document_ids, array( self::class, 'viewer_may_see_pending' ) ) );
	}

	/**
	 * One chunk of the pending documents the viewer-scoped count looks through (a
	 * seam for a subclass or a test; the queue's own scan is
	 * {@see self::pending_document_ids()}).
	 *
	 * At most {@see self::VIEWER_SCAN_LIMIT} IDs, ascending, all greater than
	 * `$after_id`: a keyset, so the caller walks the whole queue a chunk at a time
	 * (a chunk shorter than the ceiling is the last one) and holds one chunk of IDs
	 * however long the queue is (F-S18-01). The count is never cut at the ceiling.
	 *
	 * @since 1.0.0
	 *
	 * @param string $document_cpt Document post type.
	 * @param int    $after_id     Return only documents with a larger ID; 0 for the first chunk.
	 * @return int[]
	 */
	protected function pending_ids_for_count( string $document_cpt, int $after_id = 0 ): array {
		global $wpdb;

		$after = static function ( string $where ) use ( $wpdb, $after_id ): string {
			return $where . $wpdb->prepare( ' AND %i.ID > %d', $wpdb->posts, $after_id );
		};
		if ( $after_id > 0 ) {
			add_filter( 'posts_where', $after );
		}

		try {
			$query = new \WP_Query(
				Query_Args::with_pending_version(
					array(
						'post_type'      => $document_cpt,
						'post_status'    => 'any',
						'posts_per_page' => self::VIEWER_SCAN_LIMIT,
						'orderby'        => 'ID',
						'order'          => 'ASC',
						'no_found_rows'  => true,
						'fields'         => 'ids',
					)
				)
			);
		} finally {
			remove_filter( 'posts_where', $after );
		}

		return array_map( 'intval', $query->posts );
	}

	/**
	 * Per-request cache of the viewer-scoped pending count.
	 *
	 * @var int|null
	 */
	private ?int $viewer_pending_count = null;

	/**
	 * Transient name prefix of a user's cached viewer-scoped count; the user ID
	 * follows (see viewer_count_key()).
	 *
	 * @var string
	 */
	private const VIEWER_COUNT_PREFIX = 'dpma_pending_viewer_count_';

	/**
	 * Option holding the viewer-count generation (a random token).
	 *
	 * Every user's cached viewer and owner counts record the generation they were
	 * computed under, so one write by flush_viewer_counts() makes all of them
	 * stale without listing users. A token, not a counter (F-S7-02): two writers
	 * that read the same value can never land on the same new one, so neither
	 * invalidation is lost.
	 *
	 * @var string
	 */
	private const VIEWER_COUNT_GEN_OPTION = 'dpma_pending_viewer_gen';

	/**
	 * How long a user's viewer-scoped count is cached, in seconds.
	 *
	 * @var int
	 */
	private const VIEWER_COUNT_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * The transient name of a user's cached viewer-scoped count.
	 *
	 * One fixed row per user (F-S35-02). The generation is in the value, not the
	 * name: a bump makes the stored value a miss and the next recompute overwrites
	 * the same row, so no row is orphaned however many bumps pass between a
	 * reviewer's visits, and the name can be primed in a batch before the
	 * generation is known.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private static function viewer_count_key( int $user_id ): string {
		return self::VIEWER_COUNT_PREFIX . $user_id;
	}

	/**
	 * The current viewer-count generation, shared by the viewer and owner counts.
	 *
	 * @return string The stored token, or '' before the first flush.
	 */
	private static function count_generation(): string {
		$generation = get_option( self::VIEWER_COUNT_GEN_OPTION, '' );

		return is_scalar( $generation ) ? (string) $generation : '';
	}

	/**
	 * The count held in a cache row, when it was computed under $generation.
	 *
	 * @param string $key        Transient name (viewer_count_key() or owner_count_key()).
	 * @param string $generation Current viewer-count generation.
	 * @return int|null The count, or null on a miss or a superseded generation.
	 */
	private static function read_cached_count( string $key, string $generation ): ?int {
		$cached = self::read_cached_row( $key, $generation );

		return null === $cached ? null : $cached['n'];
	}

	/**
	 * A cache row, when it was computed under $generation for $scope.
	 *
	 * @param string $key        Transient name (viewer_count_key() or owner_count_key()).
	 * @param string $generation Current viewer-count generation.
	 * @param string $scope      The scope the row must be stamped with ('' for a viewer or owner count).
	 * @return array{n:int,t:bool}|null The count and whether its scan was cut, or null on a miss.
	 */
	private static function read_cached_row( string $key, string $generation, string $scope = '' ): ?array {
		$cached = get_transient( $key );

		if ( ! is_array( $cached ) || ! isset( $cached['g'], $cached['n'] ) || ! is_scalar( $cached['g'] ) || (string) $cached['g'] !== $generation ) {
			return null;
		}

		$stored_scope = isset( $cached['s'] ) && is_string( $cached['s'] ) ? $cached['s'] : '';
		if ( $stored_scope !== $scope ) {
			return null;
		}

		return array(
			'n' => (int) $cached['n'],
			't' => ! empty( $cached['t'] ),
		);
	}

	/**
	 * Transient name prefix of a user's cached owner count; the user ID follows
	 * (see owner_count_key()).
	 *
	 * @var string
	 */
	private const OWNER_COUNT_PREFIX = 'dpma_pending_owner_count_';

	/**
	 * The transient name of a user's cached owner count (or, for an approver-role
	 * holder, their approver count, stamped with its scope: see
	 * approver_pending_count()).
	 *
	 * A fixed row per user, valid for the viewer-count generation stored in its
	 * value (see viewer_count_key()): the owner count changes on the same events
	 * (a version pending, approved, rejected or withdrawn, an owner assignment
	 * saved), so flush_viewer_counts() makes both kinds stale at once. A role
	 * change drops the row too (forget_viewer_count()), since the approver count
	 * depends on the user's roles.
	 *
	 * @param int $user_id User ID.
	 * @return string
	 */
	private static function owner_count_key( int $user_id ): string {
		return self::OWNER_COUNT_PREFIX . $user_id;
	}

	/**
	 * Make every user's cached viewer-scoped count stale.
	 *
	 * Runs with the shared count flush (Plugin::register_kpi_cache_invalidation()),
	 * on every event that adds, decides or withdraws a pending version.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function flush_viewer_counts(): void {
		// A fresh random token, not a read-increment-write (F-S7-02): two
		// concurrent events cannot write the same value, so a count cached
		// between them cannot survive the second. Not autoloaded: written on
		// every pending/approve/reject event, read only when a count is computed.
		update_option( self::VIEWER_COUNT_GEN_OPTION, wp_generate_uuid4(), false );
	}

	/**
	 * Drop one user's cached viewer-scoped count and the row their owner or
	 * approver count is held in.
	 *
	 * Both the viewer count and the approver count depend on what the user may
	 * edit, and the approver count on their roles, so a role change makes them
	 * stale (the owner count recomputes in one query). Hooked to set_user_role /
	 * add_user_role / remove_user_role.
	 *
	 * @since 1.0.0
	 *
	 * @param int|string $user_id User ID.
	 * @return void
	 */
	public static function forget_viewer_count( $user_id ): void {
		delete_transient( self::viewer_count_key( (int) $user_id ) );
		delete_transient( self::owner_count_key( (int) $user_id ) );
	}

	/**
	 * Drop both of a user's cached counts (viewer and owner).
	 *
	 * Each has the user ID in its name, so an account leaving the site takes them
	 * with it (PV-F-S33-02). Hooked to `deleted_user`.
	 *
	 * @since 1.0.0
	 *
	 * @param int|string $user_id User ID.
	 * @return void
	 */
	public static function forget_user_counts( $user_id ): void {
		self::forget_viewer_count( $user_id );
	}

	/**
	 * Drop a user's cached counts when their personal data is erased.
	 *
	 * Hooked to `dpma_personal_data_erased`, which passes the store and the user
	 * ID; user ID 0 is a purge or a retention sweep that names nobody.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $store_id Store id (unused).
	 * @param mixed $user_id  The person whose data was erased, or 0.
	 * @return void
	 */
	public static function forget_erased_counts( $store_id, $user_id = 0 ): void {
		if ( (int) $user_id > 0 ) {
			self::forget_user_counts( (int) $user_id );
		}
	}

	/**
	 * Drop the cached counts when a document awaiting approval is trashed,
	 * permanently deleted or restored.
	 *
	 * The queue counts pending documents in any status but trash, so each of
	 * these changes what it shows, yet none fires a version event: without this
	 * the menu bubble, dashboard widget and Overview KPI keep a phantom (or miss
	 * a restored) pending item until the cache expires (V3 OOS-1). Bound with the
	 * shared count flush in Plugin::register_kpi_cache_invalidation() on
	 * `trashed_post`, `before_delete_post` (the pending meta still exists then)
	 * and `untrashed_post`, on every request: a block-editor trash is a REST
	 * request, which never constructs this admin-only controller.
	 *
	 * @since 1.0.0
	 *
	 * @param int|string $post_id Post ID.
	 * @return void
	 */
	public static function flush_counts_for_document( $post_id ): void {
		$post_id = (int) $post_id;
		if ( $post_id <= 0
			|| Content_Keys::document() !== get_post_type( $post_id )
			|| ! metadata_exists( 'post', $post_id, '_dpma_pending_version' ) ) {
			return;
		}

		delete_transient( 'dpma_pending_version_count' );
		self::flush_viewer_counts();
	}

	/**
	 * Pending-version count for the current user: the changes they can act on.
	 *
	 * The count behind the "Pending Approvals" menu bubble, the dashboard widget and
	 * the Compliance Overview tile. It is the number of pending documents the queue
	 * lists to them (an administrator sees the whole queue; anyone else the documents
	 * they own or may edit or decide, by the queue's own rule), less the changes they
	 * submitted themselves and may not approve while someone else can (D0079). The
	 * queue still lists those, with Reject and the reason Approve is withheld, but a
	 * count that announced them would announce work the viewer cannot do. A viewer
	 * who is the only person able to sign still counts their own change.
	 *
	 * Nothing pending site-wide (the cached global count) costs no scan. Otherwise the
	 * answer is held per user under the shared generation (F-S5-05).
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function get_pending_count_for_viewer(): int {
		$sees_every_row = current_user_can( 'manage_options' );
		if ( $sees_every_row && 0 === $this->get_pending_count() ) {
			return 0;
		}

		if ( null === $this->viewer_pending_count ) {
			// F-S5-05 — the bubble is computed on every admin page, and this
			// scan visits every pending document; hold the result per user.
			// The generation is read before the scan and stored with its result, so a
			// bump that lands during the scan leaves a value the next read treats as
			// stale (F-S35-02).
			$user_id    = get_current_user_id();
			$generation = self::count_generation();
			$cached     = self::read_cached_count( self::viewer_count_key( $user_id ), $generation );
			if ( null !== $cached ) {
				$this->viewer_pending_count = $cached;
				return $this->viewer_pending_count;
			}

			// F-S18-01 — exact, not the first VIEWER_SCAN_LIMIT: the pending documents are
			// read in keyset chunks, each primed and counted before the next is read.
			$count    = 0;
			$after_id = 0;
			do {
				$chunk   = $this->pending_ids_for_count( Content_Keys::document(), $after_id );
				$listed  = $sees_every_row ? $chunk : self::visible_pending_document_ids( $chunk );
				$count  += count( self::without_unsignable_own_changes( $listed ) );
				// A chunk shorter than the ceiling is the last one.
				$more = count( $chunk ) >= self::VIEWER_SCAN_LIMIT;
				if ( array() !== $chunk ) {
					$after_id = max( $chunk );
				}
			} while ( $more );
			$this->viewer_pending_count = $count;
			set_transient(
				self::viewer_count_key( $user_id ),
				array(
					'g' => $generation,
					'n' => $count,
				),
				self::VIEWER_COUNT_TTL
			);
		}

		return $this->viewer_pending_count;
	}

	/**
	 * The documents of a pending-document scan, less the changes the current user
	 * submitted and may not approve (D0079: someone else signs whenever someone else can).
	 *
	 * The author is read from each document's pending entry, loaded for the whole scan in
	 * one keyed prime, and only the viewer's own changes pay for the "can anyone else
	 * sign" search, which Approver_Rule holds for the request.
	 *
	 * @param int[] $document_ids Documents with a pending version.
	 * @return int[]
	 */
	private static function without_unsignable_own_changes( array $document_ids ): array {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || array() === $document_ids ) {
			return $document_ids;
		}

		Visibility::instance()->prime_meta_keys( $document_ids, array( Privacy_Registry::META_PENDING_VERSION_WORKFLOW ) );

		return array_values(
			array_filter(
				$document_ids,
				static fn( int $document_id ): bool => Approver_Rule::author_may_sign( $document_id, $user_id )
			)
		);
	}

	/**
	 * The handler behind the queue, when the queue is switched on at all.
	 *
	 * The one place the "is there a Pending Approvals queue" gate and the
	 * `dpma_pending_approvals_handler_class` seam are resolved: the versioning
	 * switch, then the handler (Free's own, or an extension's).
	 * The admin menu, the Compliance Overview KPI and the dashboard widget all
	 * ask here, so they cannot disagree about whether the queue exists.
	 *
	 * @since 1.0.0
	 *
	 * @return object|null The handler instance, or null when the queue is off or has no usable handler.
	 */
	public static function active_controller(): ?object {
		if ( ! (bool) get_option( 'dpma_enable_versioning', true ) ) {
			return null;
		}

		$handler = Plugin::resolve_handler_class( 'dpma_pending_approvals_handler_class' );
		if ( '' === $handler || ! class_exists( $handler ) || ! is_callable( array( $handler, 'instance' ) ) ) {
			return null;
		}

		$controller = $handler::instance();
		if ( ! is_object( $controller ) || ! method_exists( $controller, 'get_pending_count' ) || ! method_exists( $controller, 'get_pending_count_for_viewer' ) || ! method_exists( $controller, 'render_page' ) ) {
			return null;
		}

		return $controller;
	}

	/**
	 * The pending-approval count for the current viewer, or null when the queue
	 * is not on offer to them.
	 *
	 * Null (the caller shows nothing) when the queue is off, when it would not be
	 * registered ({@see Feature_Flags::should_offer_pending_approvals()}), or when
	 * the viewer lacks the capability its submenu needs: a count with no page
	 * behind it is a dead link. Otherwise the number is the one the queue and the
	 * menu bubble apply ({@see self::get_pending_count_for_viewer()}), which
	 * {@see self::active_controller()} requires of every handler.
	 *
	 * @since 1.0.0
	 *
	 * @return int|null
	 */
	public static function viewer_pending_count_or_null(): ?int {
		// Checked first: WordPress hides the submenu from everyone else, so the
		// per-document scan would be paid on their every load for a number nobody sees.
		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			return null;
		}

		$controller = self::active_controller();
		if ( null === $controller ) {
			return null;
		}

		$global_count = (int) $controller->get_pending_count();
		if ( ! Feature_Flags::should_offer_pending_approvals( (bool) get_option( 'dpma_enable_version_approval', false ), $global_count ) ) {
			return null;
		}

		// The viewer's count is a subset of the global one: nothing pending means
		// nothing for them, so skip the per-document scan.
		if ( 0 === $global_count ) {
			return 0;
		}

		return (int) $controller->get_pending_count_for_viewer();
	}

	/**
	 * Get count of pending approvals.
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public function get_pending_count(): int {
		// RF-P1: this count drives the "Pending Approvals" menu bubble, computed
		// in Admin::add_menu_pages() on the admin_menu hook — i.e. on EVERY
		// wp-admin page load, not just plugin screens. Cache it in a short-lived
		// transient (same pattern as the dashboard-widget counts) so the
		// found_posts + postmeta-JOIN query does not fire on unrelated admin
		// screens. Invalidated immediately on version pending/approve/reject via
		// Plugin::register_kpi_cache_invalidation(), which defers the drop to the
		// end of the request; a drop deferred in this one lands first (F-S41-01).
		Kpi_Invalidation::flush();
		$cached = get_transient( 'dpma_pending_version_count' );
		if ( false !== $cached ) {
			return (int) $cached;
		}

		$document_cpt = Content_Keys::document();
		$query        = new \WP_Query(
			Query_Args::with_pending_version(
				array(
					'post_type'      => $document_cpt,
					'post_status'    => 'any',
					'posts_per_page' => 1,
					'fields'         => 'ids',
				)
			)
		);
		$count = (int) $query->found_posts;
		set_transient( 'dpma_pending_version_count', $count, 5 * MINUTE_IN_SECONDS );
		return $count;
	}

	/**
	 * Respond when a non-admin, non-owner attempts an approval action.
	 *
	 * Free redirects back with a notice (Min-5 — user stays in context).
	 * A subclass may override this (for example to call wp_die()).
	 *
	 * @since 1.0.0
	 */
	protected function handle_permission_denied(): void {
		// Min-5 — redirect back with a notice instead of a hard wp_die().
		// Same security posture (no privilege escalation is possible — the
		// action is dropped here), but the user lands back on the queue
		// with a clear message rather than a blank error page.
		Redirect_Notice::queue( 'dpma-pending-approvals', 'permission_denied' );
		wp_safe_redirect( add_query_arg( array( 'page' => 'dpma-pending-approvals' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * Handle approve/reject URL actions.
	 *
	 * @since 1.0.0
	 */
	public function handle_actions(): void {
		// F3-19 — sanitize_key( wp_unslash() ) to match every sibling routing
		// check (class-admin.php, class-setup-wizard.php,
		// class-compliance-overview.php). The strict comparison made the raw
		// read functionally safe, but this was the slice's only unsanitised
		// superglobal read and inconsistency is what makes the safe ones hard
		// to spot.
		if ( 'dpma-pending-approvals' !== Request::get_key( 'page' ) ) {
			return;
		}

		// F5 — Approve/Reject are destructive and must never fire on a bare
		// GET: a nonce alone does not defend a state change on a safe
		// method, because the logged-in admin's own browser/tooling
		// (prefetcher, link checker, accessibility crawler, "open all in
		// tabs", email-client preview) supplies the nonce for free just by
		// following the link. Reading the action only from $_POST — never
		// $_GET — means a GET request carrying the same query args (even
		// with a valid nonce) is refused here: it never reaches
		// check_admin_referer() or the mutation below.
		//
		// The document id comes first because the nonce is scoped to it; the action
		// and every other field are read only once that nonce has verified.
		$document_id = isset( $_POST['document_id'] ) && is_scalar( $_POST['document_id'] ) ? absint( wp_unslash( $_POST['document_id'] ) ) : 0;
		if ( ! $document_id ) {
			return;
		}

		check_admin_referer( 'dpma_pending_action_' . $document_id );

		$action = isset( $_POST['action'] ) ? sanitize_text_field( wp_unslash( $_POST['action'] ) ) : '';
		if ( ! in_array( $action, array( 'approve', 'reject' ), true ) ) {
			return;
		}

		$meta_fields = Meta_Fields::instance();

		// F04-06 — ask the one rule the AJAX handlers and the editor panel use, and
		// STOP on a refusal. This used to carry its own copy of the rule (a drift
		// risk against the AJAX path) and fell through to the approve/reject below
		// whenever handle_permission_denied() returned. The default redirects and
		// exits, so it held — but an override may die or return, the method is
		// protected and documented as an override point, and a subclass that only
		// queued a notice would have turned this into an unauthorised
		// approve/reject. The refusal must not depend on a side effect of an
		// overridable method.
		$allowed = 'approve' === $action
			? $meta_fields->user_can_approve_pending( $document_id )
			: $meta_fields->user_can_decide_pending( $document_id );
		if ( ! $allowed ) {
			$this->handle_permission_denied();
			return;
		}

		// F-S32-01 — the decision applies only to the change the row showed.
		$fingerprint = isset( $_POST['fingerprint'] ) ? sanitize_key( wp_unslash( $_POST['fingerprint'] ) ) : '';

		// F-S3-02 — a decision is taken only from a confirmed post. The row's
		// Approve / Reject submit without `confirmed`; with JavaScript the
		// confirm-reason dialog adds `confirmed=1` (and Reject's reason) before it
		// re-submits, so those users see no change. Without JavaScript the first
		// post decides nothing: it returns to the queue, where render_page() draws
		// a server confirm step (with the reason field for Reject) whose own post
		// carries `confirmed=1`. The reason never travels in the URL.
		$confirmed = isset( $_POST['confirmed'] ) && is_scalar( $_POST['confirmed'] ) && '1' === sanitize_key( wp_unslash( (string) $_POST['confirmed'] ) );
		if ( ! $confirmed ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'         => 'dpma-pending-approvals',
						'dpma_confirm' => $action,
						'document_id'  => $document_id,
						'fingerprint'  => $fingerprint,
					),
					admin_url( 'admin.php' )
				) . '#dpma-pending-confirm'
			);
			exit;
		}

		if ( 'approve' === $action ) {
			$outcome = $meta_fields->decide_pending( $document_id, 'approve', $fingerprint, get_current_user_id() );
			$done    = 'version_approved';
		} else {
			// F04-10 — the same sanitiser as the AJAX path (sanitize_textarea_field): the
			// reason is multi-line free text, and sanitize_text_field() collapsed its
			// newlines here, so the reason stored and emailed to the author differed by
			// which screen the reviewer used.
			$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';

			// D0078 — no reason, no rejection: back to the confirm step, with nothing decided.
			if ( Meta_Fields::rejection_reason_refused( $reason ) ) {
				Redirect_Notice::queue( 'dpma-pending-approvals', 'version_reason_required' );
				wp_safe_redirect(
					add_query_arg(
						array(
							'page'         => 'dpma-pending-approvals',
							'dpma_confirm' => $action,
							'document_id'  => $document_id,
							'fingerprint'  => $fingerprint,
						),
						admin_url( 'admin.php' )
					) . '#dpma-pending-confirm'
				);
				exit;
			}

			$outcome = $meta_fields->decide_pending( $document_id, 'reject', $fingerprint, 0, $reason );
			$done    = 'version_rejected';
		}

		if ( Meta_Fields::DECISION_DECIDED === $outcome ) {
			$msg = $done;
		} elseif ( Meta_Fields::DECISION_STALE === $outcome ) {
			$msg = 'version_stale';
		} elseif ( Meta_Fields::DECISION_BUSY === $outcome ) {
			$msg = 'version_busy';
		} else {
			$msg = 'version_error';
		}

		Redirect_Notice::queue( 'dpma-pending-approvals', $msg );
		wp_safe_redirect( add_query_arg( array( 'page' => 'dpma-pending-approvals' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/**
	 * The list-table class the queue page draws.
	 *
	 * The seam an extension overrides to show its own columns or rows while
	 * inheriting render_page() whole (the capability gate, the notices, the
	 * "version approval is off" warning), instead of copying the method and
	 * drifting from it. render_page() ignores a class that is not a
	 * WP_List_Table, so a bad override cannot break the page.
	 *
	 * @since 1.0.0
	 *
	 * @return class-string<\WP_List_Table>
	 */
	protected function list_table_class(): string {
		return Pending_Approvals_List_Table::class;
	}

	/**
	 * Render the pending approvals page.
	 *
	 * @since 1.0.0
	 */
	public function render_page(): void {
		// F04-08 — capability gate only. The submenu is registered with
		// `dpma_manage_settings` (Admin::add_menu_pages()), so WordPress refuses
		// everyone without it before this runs, and redirect_denied_owner() sends
		// document owners to the front-end queue. The "owner of a pending document"
		// allowance that used to sit here could only ever run for users who already
		// held the capability its final check required, so it was dead — and it
		// still ran a 200-row owner-scan query on every non-administrator visit. This
		// keeps the server-side check for a direct call that bypasses the menu.
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'dpma_manage_settings' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'dantian-policy-management' ), '', array( 'response' => 403 ) );
		}

		// The outcome of the last approve/reject, queued for this user by the handlers (read once).
		$outcome = Redirect_Notice::take( 'dpma-pending-approvals' );
		$message = $outcome['code'] ?? '';
		$notices = array(
			'version_approved' => array( 'success', __( 'Version approved successfully.', 'dantian-policy-management' ) ),
			'version_rejected' => array( 'info', __( 'Version rejected.', 'dantian-policy-management' ) ),
			'version_error'    => array( 'error', __( 'Could not process the request. The pending version may have already been handled.', 'dantian-policy-management' ) ),
			'version_stale'    => array( 'warning', Meta_Fields::stale_decision_message() ),
			'version_busy'     => array( 'warning', Meta_Fields::busy_decision_message() ),
			'version_reason_required' => array( 'error', Meta_Fields::reason_required_message() ),
			// F04-07 — handle_permission_denied() redirects with this key; without an entry the refusal showed nothing.
			'permission_denied' => array( 'error', __( 'You do not have permission to approve or reject that version. Only an administrator, the document owner or an approver who can read the document can.', 'dantian-policy-management' ) ),
		);

		$table_class = $this->list_table_class();
		if ( ! is_a( $table_class, \WP_List_Table::class, true ) ) {
			$table_class = Pending_Approvals_List_Table::class;
		}
		$list_table = new $table_class();
		$list_table->prepare_items();

		// F-S48-02 — a non-administrator's queue is built from a scan of at most
		// VIEWER_SCAN_LIMIT pending documents; when it was cut, say so.
		$scan_cut = ! current_user_can( 'manage_options' )
			&& self::pending_scan_truncated( Content_Keys::document() );
		?>
		<div class="wrap dpma-pending-approvals-wrap dpma-admin-root">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Pending Approvals', 'dantian-policy-management' ); ?></h1>
			<hr class="wp-header-end">

			<?php if ( ! (bool) get_option( 'dpma_enable_version_approval', false ) ) : ?>
				<div class="notice notice-warning">
					<p>
						<?php
						echo wp_kses(
							sprintf(
								/* translators: 1: opening link tag to the Features settings tab, where the Enable Version Approval switch lives; 2: closing link tag. */
								__( 'Version approval is currently off. The versions below are in-flight and awaiting resolution — approve or reject them here, or re-enable version approval in %1$sSettings → Features → Enable Version Approval%2$s.', 'dantian-policy-management' ),
								'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=features' ) ) . '">',
								'</a>'
							),
							array( 'a' => array( 'href' => array() ) )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php if ( isset( $notices[ $message ] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notices[ $message ][0] ); ?> is-dismissible">
					<p><?php echo esc_html( $notices[ $message ][1] ); ?></p>
				</div>
			<?php endif; ?>

			<?php if ( $scan_cut ) : ?>
				<div class="notice notice-warning">
					<p>
						<?php
						printf(
							/* translators: %s: number of pending changes the queue looks through, formatted for the site locale. */
							esc_html__( 'Showing the first %s pending changes. Resolve some to see the rest.', 'dantian-policy-management' ),
							esc_html( number_format_i18n( self::VIEWER_SCAN_LIMIT ) )
						);
						?>
					</p>
				</div>
			<?php endif; ?>

			<?php
			$this->render_decision_confirm();

			// A11Y-05 — no <form> wrapper. This was the core WP_List_Table
			// idiom, where the form is meaningful because core pairs it with
			// search_box() and/or bulk-action submits. The wrapper was carried
			// over; the things that justify it were not.
			// Pending_Approvals_List_Table declares no get_bulk_actions(), no
			// column_cb() and renders no search box, so the form contained a
			// single hidden input and no submit control of any kind — an
			// interactive landmark announced with no way to act on it
			// (pa11y WCAG2AA…H32.2). Pagination and row actions are plain
			// links and need no form.
			//
			// If filtering is ever added to this screen, restore the <form>
			// TOGETHER WITH a search_box() or a bulk-action submit — not on
			// its own.
			$list_table->display();
			?>
		</div>
		<?php
	}

	/**
	 * The server confirm step of an Approve / Reject posted without JavaScript.
	 *
	 * F-S3-02 — handle_actions() answers an unconfirmed post by returning here
	 * with `dpma_confirm=<approve|reject>`, the document and the fingerprint of
	 * the change the row showed. This draws the prompt (and, for Reject, the
	 * reason field) and a post carrying a fresh row-bound nonce and
	 * `confirmed=1` to the same handler, so the decision is made by the one
	 * chain the JavaScript path uses. Nothing is drawn for a document the user
	 * may not decide, a direct approval the seam withholds, or a document with
	 * no pending change: the handler would refuse each of them anyway.
	 *
	 * @since 1.0.0
	 */
	private function render_decision_confirm(): void {
		$action      = Request::get_key( 'dpma_confirm', array( 'approve', 'reject' ) );
		$document_id = Request::get_id( 'document_id' );
		if ( '' === $action || $document_id <= 0 ) {
			return;
		}

		$meta_fields = Meta_Fields::instance();
		$allowed = 'approve' === $action
			? $meta_fields->user_can_approve_pending( $document_id )
			: $meta_fields->user_can_decide_pending( $document_id );
		if ( ! $allowed || '' === $meta_fields->pending_fingerprint( $document_id ) ) {
			return;
		}

		$queue_url = add_query_arg( array( 'page' => 'dpma-pending-approvals' ), admin_url( 'admin.php' ) );
		$title     = get_the_title( $document_id );

		if ( 'approve' === $action ) {
			// LEAD-8 — a scheduled go-live is not "immediately".
			$pending      = get_post_meta( $document_id, \Dpma\Privacy_Registry::META_PENDING_VERSION_WORKFLOW, true );
			$go_live_time = Meta_Fields::pending_go_live_time( is_array( $pending ) ? $pending : array() );
			$prompt       = '' !== $go_live_time
				/* translators: 1: document title, 2: date and time the document is scheduled to go live, in the site's timezone. */
				? sprintf( __( 'Approve the pending version of “%1$s”? It is scheduled to go live on %2$s.', 'dantian-policy-management' ), $title, $go_live_time )
				/* translators: %s: document title. */
				: sprintf( __( 'Approve the pending version of “%s”? It will go live immediately.', 'dantian-policy-management' ), $title );
			$submit = __( 'Approve', 'dantian-policy-management' );
		} else {
			/* translators: %s: document title. */
			$prompt = sprintf( __( 'Reject the pending version of “%s”?', 'dantian-policy-management' ), $title );
			$submit = __( 'Reject', 'dantian-policy-management' );
		}
		?>
		<div class="notice notice-warning inline dpma-pending-confirm" id="dpma-pending-confirm">
			<form method="post" action="<?php echo esc_url( $queue_url ); ?>">
				<p><?php echo esc_html( $prompt ); ?></p>
				<?php if ( 'reject' === $action ) : ?>
					<p>
						<label for="dpma-pending-confirm-reason"><?php esc_html_e( 'Reason for rejection (sent to the author):', 'dantian-policy-management' ); ?></label><br>
						<textarea id="dpma-pending-confirm-reason" name="reason" rows="4" class="large-text" required></textarea>
					</p>
				<?php endif; ?>
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( 'dpma_pending_action_' . $document_id ) ); ?>">
				<input type="hidden" name="fingerprint" value="<?php echo esc_attr( Request::get_key( 'fingerprint' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>">
				<input type="hidden" name="document_id" value="<?php echo esc_attr( (string) $document_id ); ?>">
				<input type="hidden" name="confirmed" value="1">
				<p>
					<button type="submit" class="button button-primary"><?php echo esc_html( $submit ); ?></button>
					<a class="button" href="<?php echo esc_url( $queue_url ); ?>"><?php esc_html_e( 'Cancel', 'dantian-policy-management' ); ?></a>
				</p>
			</form>
		</div>
		<?php
	}
}
