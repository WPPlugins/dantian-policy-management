<?php
/**
 * Shortcodes — user acknowledgements view and its server-rendered lookup
 *
 * Extracted from class-shortcodes.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

trait Shortcodes_User_Views_Trait {
	/**
	 * Query parameter naming the user [dpma_user_acknowledgements] shows.
	 *
	 * Namespaced, so it never collides with a theme's or another plugin's
	 * generic `user_id` (F-S8-02).
	 *
	 * @since 1.0.0
	 */
	private const USER_ACK_QUERY_VAR = 'dpma_ack_user';

	/**
	 * Render the user acknowledgements lookup: a user dropdown and the results.
	 *
	 * The selector is a GET form (`?dpma_ack_user=<id>`), so the lookup works
	 * without JavaScript: the shortcode authorises the requested user exactly as
	 * the AJAX handler does and renders the results server-side. With JavaScript
	 * the module takes the form's submit and the selector's change and swaps in
	 * the same server-rendered results from ajax_load_user_acknowledgements()
	 * (one renderer, print_user_ack_results(), for both paths — F-S8-02).
	 *
	 * Usage: [dpma_user_acknowledgements role="student"], or
	 * [dpma_user_acknowledgements role__in="editor,author"] for several roles.
	 * With neither attribute the list is every role the viewer may manage.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render_user_acknowledgements( array $atts = array() ): string {
		// The base sheet first, before any branch can return markup: the gates and
		// "no results" notices use its classes too, and outside post_content this
		// is the only enqueue (OOS-F1-A). No entry module: nothing here drives it.
		wp_enqueue_style( 'dpma-frontend' );

		// Check permissions. Split so a logged-out visitor gets the login
		// gate (with a way to log in) and a logged-in-but-unauthorised user
		// gets the permission gate — the combined authorisation outcome
		// (must be logged in AND have edit_users) is unchanged.
		if ( ! is_user_logged_in() ) {
			return $this->render_login_gate( __( 'Please log in to view this information.', 'dantian-policy-management' ) );
		}
		if ( ! current_user_can( 'edit_users' ) ) {
			// 2E-007: this tool looks up ANY user's acknowledgements — state
			// that plainly and route the visitor to the thing they can
			// actually see (their own acknowledgements), when a page for it
			// is known (never invented; see resolve_my_acknowledgements_page_url()).
			return $this->render_permission_gate(
				__( 'This tool is limited to administrators who manage other users.', 'dantian-policy-management' ),
				$this->resolve_my_acknowledgements_page_url(),
				__( 'View your own acknowledgements', 'dantian-policy-management' )
			);
		}

		$atts = shortcode_atts(
			array(
				'role'              => '',
				'role__in'          => '',
				'show_pending'      => 'true',
				'show_acknowledged' => 'true',
				'orderby'           => 'display_name',
				'order'             => 'ASC',
				'heading_level'     => '3', // M-F-6 — heading level for the user name title (h2–h6).
			),
			$atts,
			'dpma_user_acknowledgements'
		);

		// Resolve heading element (M-F-6) — clamp to h2–h6 range.
		$ack_heading_tag = $this->resolve_ack_heading_tag( $atts['heading_level'] );

		$role_filter = $this->resolve_user_ack_role_filter( $atts );

		// F-S48-02 — parse the flags once. The GET read below and the config island
		// both use the booleans; a raw author string never reaches the island, which
		// the browser reads as script data.
		$show_pending      = 'true' === sanitize_key( $atts['show_pending'] );
		$show_acknowledged = 'true' === sanitize_key( $atts['show_acknowledged'] );

		$unique_id = wp_unique_id( 'dpma-user-ack-' );

		// F-S8-02 — the no-JS read path. A GET view of another user's record, so
		// it passes the same per-target authorisation as the AJAX route
		// (resolve_user_ack_target(): the user exists and the viewer holds
		// `edit_user` over them); a refused target renders the refusal, never data.
		$requested_user_id = Request::public_id( self::USER_ACK_QUERY_VAR );
		$target            = null;
		$target_rows       = array();
		if ( $requested_user_id > 0 ) {
			$target = $this->resolve_user_ack_target( $requested_user_id );
			if ( null === $target['user'] ) {
				$requested_user_id = 0;
			} else {
				$target_rows = $this->collect_user_ack_rows(
					$requested_user_id,
					$show_pending,
					$show_acknowledged
				);
			}
		}

		wp_enqueue_style( 'dpma-frontend-reports' );

		ob_start();
		?>
		<div class="dpma-user-acknowledgements-wrapper" id="<?php echo esc_attr( $unique_id ); ?>">
			<div class="dpma-user-selector-section">
				<form class="dpma-user-ack-form" method="get">
					<label for="<?php echo esc_attr( $unique_id ); ?>-selector" class="dpma-user-selector-label">
						<?php esc_html_e( 'Select User:', 'dantian-policy-management' ); ?>
					</label>
					<?php
					$this->render_user_selector(
						$unique_id,
						$role_filter,
						sanitize_key( $atts['orderby'] ),
						strtoupper( $atts['order'] ) === 'DESC' ? 'DESC' : 'ASC',
						$requested_user_id
					);
					// The page's own query vars (`?page_id=` on plain permalinks),
					// which a GET form's submit would otherwise drop.
					Search_Results::render_query_fields();
					?>
					<button type="submit" class="dpma-button dpma-user-ack-submit"><?php esc_html_e( 'Show acknowledgements', 'dantian-policy-management' ); ?></button>
				</form>
			</div>

			<div class="dpma-user-ack-results">
				<?php if ( null !== $target && null !== $target['user'] ) : ?>
					<?php $this->print_user_ack_results( $target['user'], $target_rows, $ack_heading_tag ); ?>
				<?php elseif ( null !== $target ) : ?>
					<p class="dpma-error"><?php echo esc_html( $target['message'] ); ?></p>
				<?php else : ?>
					<p class="dpma-no-results">
						<?php esc_html_e( 'Select a user to view their acknowledgement status.', 'dantian-policy-management' ); ?>
					</p>
				<?php endif; ?>
			</div>
		</div>

		<?php
		// Enqueue the external ES module and queue its config island for the footer.
		// Pre-registered with its dependency graph in
		// Plugin::register_frontend_script_modules(); enqueue by id only.
		Plugin::enqueue_module( 'dpma-user-ack' );

		Json_Island::defer(
			$unique_id . '-config',
			array(
				'ajaxUrl'          => admin_url( 'admin-ajax.php' ),
				'nonce'            => wp_create_nonce( 'dpma_user_ack_nonce' ),
				'showPending'      => $show_pending ? 'true' : 'false',
				'showAcknowledged' => $show_acknowledged ? 'true' : 'false',
				// XD-php-003: carry the configured heading level so the AJAX
				// refresh renders the same tag as the initial server render
				// (the handler defaults to 3, so without this a heading_level="2"
				// shortcode rendered h2 then h3 on refresh — WCAG 1.3.1 drift).
				'headingLevel'     => (string) absint( $atts['heading_level'] ),
				'i18n'             => array(
					'selectUser'    => __( 'Select a user to view their acknowledgement status.', 'dantian-policy-management' ),
					'loading'       => __( 'Loading...', 'dantian-policy-management' ),
					'error'         => __( 'Error loading acknowledgements.', 'dantian-policy-management' ),
					// JS-A-03: the results swap was silent.
					'resultsLoaded' => __( 'Acknowledgement results updated.', 'dantian-policy-management' ),
				),
			)
		);
		?>
		<?php
		return ob_get_clean();
	}

	/**
	 * Resolve the roles [dpma_user_acknowledgements] lists (F-S48-01).
	 *
	 * An explicit `role` wins, then `role__in` (comma-separated), and with neither
	 * there is no role restriction: the list covers every role, narrowed only by
	 * the per-person `edit_user` check. `role` defaults to empty so the two are
	 * told apart: a default of `subscriber` shadowed `role__in` unless `role=""`
	 * was also set.
	 *
	 * @param array $atts Shortcode attributes after shortcode_atts().
	 * @return string[] Role slugs; empty for every role.
	 * @since 1.0.0
	 */
	private function resolve_user_ack_role_filter( array $atts ): array {
		$role = sanitize_key( trim( (string) ( $atts['role'] ?? '' ) ) );
		if ( '' !== $role ) {
			return array( $role );
		}

		$roles = array_filter(
			array_map(
				static fn( string $slug ): string => sanitize_key( trim( $slug ) ),
				explode( ',', (string) ( $atts['role__in'] ?? '' ) )
			),
			static fn( string $slug ): bool => '' !== $slug
		);
		if ( array() !== $roles ) {
			return array_values( array_unique( $roles ) );
		}

		return array();
	}

	/**
	 * Print the user <select> for [dpma_user_acknowledgements], bounded.
	 *
	 * Core's wp_dropdown_users() cannot be bounded: it passes get_users() only a
	 * fixed allow-list of arguments, and `number` is not on it. So the users are
	 * read here, at most 200, and a role larger than that is cut VISIBLY — a note
	 * names the cut and the way to narrow the list (never a silent ceiling).
	 * Search-as-you-type is the longer-term answer for very large roles.
	 * Only users the viewer may `edit_user` are listed, matching the AJAX handler.
	 *
	 * @param string   $unique_id   Wrapper id; the select is `{$unique_id}-selector`.
	 * @param string[] $role_filter Role slugs to list, or empty for every role.
	 * @param string   $orderby     get_users() orderby.
	 * @param string   $order       ASC or DESC.
	 * @param int      $selected    User shown in the results (pre-selected), or 0.
	 * @since 1.0.0
	 */
	private function render_user_selector( string $unique_id, array $role_filter, string $orderby, string $order, int $selected = 0 ): void {
		$limit    = 200;
		$selector = $unique_id . '-selector';
		$note_id  = $unique_id . '-selector-note';

		$query = array(
			'orderby' => $orderby,
			'order'   => $order,
			// One more than is shown, to know whether the list was cut.
			'number'  => $limit + 1,
			'fields'  => array( 'ID', 'display_name' ),
		);
		if ( ! empty( $role_filter ) ) {
			$query['role__in'] = $role_filter;
		}

		// PV-F-S45-02: list only the users the AJAX handler will serve. `edit_users`
		// gates the shortcode, but the handler proves `edit_user` over each target
		// (map_meta_cap: e.g. only a super admin acts on another user on multisite),
		// so the options are filtered by the same meta capability. Read in bounded
		// pages until one more than the limit is collected, so denied users do not
		// shrink the list and the "first N" note stays truthful.
		$users      = array();
		$max_pages  = 5;
		$page_size  = $limit + 1;
		$exhausted  = false;
		$scan_bound = false;
		for ( $page = 1; $page <= $max_pages; $page++ ) {
			$query['paged'] = $page;
			$batch          = get_users( $query );
			foreach ( $batch as $candidate ) {
				if ( current_user_can( 'edit_user', (int) $candidate->ID ) ) {
					$users[] = $candidate;
					if ( count( $users ) > $limit ) {
						break 2;
					}
				}
			}
			if ( count( $batch ) < $page_size ) {
				$exhausted = true;
				break;
			}
		}
		// The scan bound was hit with rows still unread: the list is cut too.
		if ( ! $exhausted && count( $users ) <= $limit ) {
			$scan_bound = true;
		}
		$truncated = count( $users ) > $limit || $scan_bound;
		if ( count( $users ) > $limit ) {
			$users = array_slice( $users, 0, $limit );
		}
		?>
		<select name="<?php echo esc_attr( self::USER_ACK_QUERY_VAR ); ?>" id="<?php echo esc_attr( $selector ); ?>" class="dpma-user-ack-selector"
			<?php
			if ( $truncated ) :
				?>
				aria-describedby="<?php echo esc_attr( $note_id ); ?>"<?php endif; ?>>
			<option value="0"><?php echo esc_html__( '— Select a user —', 'dantian-policy-management' ); ?></option>
			<?php foreach ( $users as $listed_user ) : ?>
				<option value="<?php echo esc_attr( (string) $listed_user->ID ); ?>"
					<?php
					if ( (int) $listed_user->ID === $selected ) :
						?>
						selected<?php endif; ?>><?php echo esc_html( $listed_user->display_name ); ?></option>
			<?php endforeach; ?>
		</select>
		<?php if ( $truncated ) : ?>
			<p class="dpma-notice dpma-notice-info" id="<?php echo esc_attr( $note_id ); ?>">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of users listed. */
						__( 'Showing the first %s users. Use the role attribute to narrow the list.', 'dantian-policy-management' ),
						number_format_i18n( count( $users ) )
					)
				);
				?>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Resolve the heading tag for the acknowledgements title (M-F-6).
	 *
	 * Clamps the requested heading level to the h2–h6 range so callers can't
	 * request an out-of-range or non-numeric tag. Shared by both the shortcode
	 * render and the AJAX render path so the two stay in sync.
	 *
	 * @param int|string $level Requested heading level (e.g. '3').
	 * @return string Heading tag, e.g. 'h3'.
	 */
	private function resolve_ack_heading_tag( $level ): string {
		$ack_heading_level = max( 2, min( 6, (int) $level ) );
		return 'h' . $ack_heading_level;
	}

	/**
	 * AJAX handler to load acknowledgements for a specific user.
	 *
	 * @return void
	 */
	public function ajax_load_user_acknowledgements(): void {
		check_ajax_referer( 'dpma_user_ack_nonce', 'nonce' );

		if ( ! current_user_can( 'edit_users' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dantian-policy-management' ) ), 403 );
		}

		// Resolve heading element (M-F-6) — clamp to h2–h6 range; same rule as
		// render_user_acknowledgements() so both render paths stay in sync.
		$ack_heading_tag = $this->resolve_ack_heading_tag(
			isset( $_POST['heading_level'] ) ? absint( wp_unslash( $_POST['heading_level'] ) ) : 3
		);

		$user_id = isset( $_POST['user_id'] ) ? absint( wp_unslash( $_POST['user_id'] ) ) : 0;
		$target  = $this->resolve_user_ack_target( $user_id );
		if ( null === $target['user'] ) {
			wp_send_json_error( array( 'message' => $target['message'] ), $target['status'] );
		}

		$show_pending      = isset( $_POST['show_pending'] ) && 'true' === sanitize_key( wp_unslash( $_POST['show_pending'] ) );
		$show_acknowledged = isset( $_POST['show_acknowledged'] ) && 'true' === sanitize_key( wp_unslash( $_POST['show_acknowledged'] ) );

		// F-S8-02 — markup from the one renderer the no-JS shortcode path uses.
		// The module parses it inert, strips active content and adopts the nodes.
		ob_start();
		$this->print_user_ack_results(
			$target['user'],
			$this->collect_user_ack_rows( $user_id, $show_pending, $show_acknowledged ),
			$ack_heading_tag
		);
		wp_send_json_success( array( 'html' => (string) ob_get_clean() ) );
	}

	/**
	 * Authorise a looked-up user for [dpma_user_acknowledgements] (both paths).
	 *
	 * The caller has already proved the `edit_users` class capability. This
	 * proves the right over THIS target, so the AJAX route and the GET (no-JS)
	 * view refuse exactly the same requests.
	 *
	 * @param int $user_id Requested user ID (0 when absent or malformed).
	 * @return array{user: ?object, status: int, message: string} `user` is the
	 *         get_userdata() result when allowed, null with an HTTP status and
	 *         plain-text reason when refused. A missing user and a forbidden one
	 *         are the same refusal (403); only a blank or malformed ID is a 400.
	 * @since 1.0.0
	 */
	private function resolve_user_ack_target( int $user_id ): array {
		if ( ! $user_id ) {
			return array(
				'user'    => null,
				'status'  => 400,
				'message' => __( 'Invalid user ID.', 'dantian-policy-management' ),
			);
		}

		// F29-04 — `edit_users` is a capability CLASS; the target user arrives from the
		// request, so prove the right over THIS user. `edit_user` is a meta
		// capability resolved by map_meta_cap, which applies the core rules a bare
		// class check skips (for example, only a super admin may act on one on
		// multisite).
		//
		// PV-F-S57-01 — this runs BEFORE the user is read, and a user who does not
		// exist is refused with the very same status and message: telling "no such
		// user" from "not yours" would make this lookup an existence probe (on
		// multisite, a network user admin would learn which IDs hold a super admin).
		$user = current_user_can( 'edit_user', $user_id ) ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			return array(
				'user'    => null,
				'status'  => 403,
				'message' => __( 'Permission denied.', 'dantian-policy-management' ),
			);
		}

		return array(
			'user'    => $user,
			'status'  => 200,
			'message' => '',
		);
	}

	/**
	 * Read one user's acknowledgement rows for [dpma_user_acknowledgements].
	 *
	 * @param int  $user_id           An authorised target (resolve_user_ack_target()).
	 * @param bool $show_pending      Whether to list rows not validly acknowledged.
	 * @param bool $show_acknowledged Whether to list validly acknowledged rows.
	 * @return array[] Rows of `document` (WP_Post), `record` (object|null), `status`.
	 * @since 1.0.0
	 */
	private function collect_user_ack_rows( int $user_id, bool $show_pending, bool $show_acknowledged ): array {
		// Get acknowledgement data. The documents are the cached ack-required
		// universe (published, flagged required) narrowed to what the viewer may
		// see — the set every other obligation path already reads — so there is no
		// postmeta scan here and no ceiling: a ceiling would silently drop required
		// documents from the list (PF-F40-2).
		$document_cpt     = Content_Keys::document();
		$acknowledgements = Acknowledgements::instance();
		$universe         = $acknowledgements->get_ack_required_document_ids();
		$doc_ids          = array();

		// An empty post__in is ignored by the query, which would list every document.
		if ( array() !== $universe ) {
			// F-S51-02 — ids only: the lookup used to hydrate every row and every meta
			// row of every required document (changelog blobs included) to classify
			// them. `get_posts()` suppresses filters by default, which would drop the
			// visibility clause, so they are switched back on.
			$doc_ids = array_map(
				'intval',
				get_posts(
					array(
						'post_type'              => $document_cpt,
						'post_status'            => 'publish',
						'post__in'               => $universe,
						'posts_per_page'         => count( $universe ),
						'suppress_filters'       => false,
						'dpma_apply_visibility'  => true, // S3-1: SQL visibility filter.
						'fields'                 => 'ids',
						'no_found_rows'          => true, // PERF-F5-R: found_posts/max_num_pages never read here.
						'update_post_meta_cache' => false, // Only the predicate's keys are read; primed narrowly below.
						'update_post_term_cache' => false, // The lookup reads titles and links, never terms.
					)
				)
			);
		}

		// Everything the classification loop reads, one query per kind for the visible
		// documents: their post rows, the predicate's meta keys and the gate keys, the
		// acknowledgement-role and audience terms, the post rows and member meta of the
		// user lists they target, and this user's acknowledgement rows. The one shared
		// batch helper, so this lookup cannot drift from the other obligation surfaces.
		$acknowledgements->prime_obligation_batch( $doc_ids, $user_id );

		$rows = array();

		foreach ( $doc_ids as $doc_id ) {
			if ( ! $acknowledgements->user_must_acknowledge( $doc_id, $user_id ) ) {
				continue;
			}

			$record    = $acknowledgements->get_user_acknowledgement( $doc_id, $user_id );
			$has_valid = $record ? $acknowledgements->has_valid_acknowledgement( $doc_id, $user_id ) : false;

			$status = Acknowledgements::status_for( $record, $has_valid );

			if ( $status === 'acknowledged' && ! $show_acknowledged ) {
				continue;
			}
			if ( $status !== 'acknowledged' && ! $show_pending ) {
				continue;
			}

			// A row primed above; a document deleted mid-request is simply not listed.
			$document = get_post( $doc_id );
			if ( ! $document instanceof \WP_Post ) {
				continue;
			}

			$rows[] = array(
				'document' => $document,
				'record'   => $record,
				'status'   => $status,
			);
		}

		return $rows;
	}

	/**
	 * Build the structured view model for one user's acknowledgement lookup.
	 *
	 * Every string here is plain text (never pre-escaped); the escaping boundary
	 * is print_user_ack_results(), which escapes each value at output.
	 *
	 * @param object  $user        The user being looked up (a get_userdata() WP_User).
	 * @param array[] $rows        Rows of `document` (WP_Post), `record` (object|null), `status`.
	 * @param string  $heading_tag Resolved heading tag (h2-h6).
	 * @return array<string,mixed> View model; `empty` true carries only `emptyText`.
	 * @since 1.0.0
	 */
	private function build_user_ack_view( object $user, array $rows, string $heading_tag ): array {
		if ( empty( $rows ) ) {
			return array(
				'empty'     => true,
				'emptyText' => __( 'No acknowledgement requirements found for this user.', 'dantian-policy-management' ),
			);
		}

		// Summary metrics — align with the wp-admin user report so the
		// frontend and admin views show the same at-a-glance counts plus
		// the avg-comprehension card when any quizzed acks exist.
		$ack_records   = array_map(
			static function ( $r ) {
				return $r['record'];
			},
			$rows
		);
		$ack_count     = count(
			array_filter( $rows, static fn( $r ) => 'acknowledged' === $r['status'] )
		);
		$total_count   = count( $rows );
		$pending_count = $total_count - $ack_count;
		$compq_summary = Comprehension::aggregate_score_summary( $ack_records );

		$cards = array(
			array(
				'variant' => 'success',
				'value'   => (string) $ack_count,
				'label'   => __( 'Acknowledged', 'dantian-policy-management' ),
			),
			array(
				'variant' => 'danger',
				'value'   => (string) $pending_count,
				'label'   => __( 'Pending', 'dantian-policy-management' ),
			),
			array(
				'variant' => 'info',
				'value'   => (string) $total_count,
				'label'   => __( 'Total Required', 'dantian-policy-management' ),
			),
		);
		if ( null !== $compq_summary['avg'] ) {
			$cards[] = array(
				'variant' => 'neutral',
				'value'   => (string) $compq_summary['avg'] . '%',
				'label'   => sprintf(
					/* translators: %d: number of acknowledgements that contributed to the average */
					__( 'Avg Comprehension (%d)', 'dantian-policy-management' ),
					(int) $compq_summary['count']
				),
			);
		}

		$status_labels = Acknowledgements::status_labels();

		$table_rows = array();
		foreach ( $rows as $row ) {
			$record  = $row['record'];
			$status  = $row['status'];
			$version = $record ? $record->version : Meta_Fields::current_version( $row['document']->ID );

			$table_rows[] = array(
				'title'         => wp_strip_all_tags( (string) $row['document']->post_title ),
				'url'           => esc_url_raw( (string) get_permalink( $row['document']->ID ) ),
				'status'        => sanitize_html_class( $status ),
				'statusLabel'   => $status_labels[ $status ] ?? $status,
				'acknowledged'  => $record ? Acknowledgements::format_acknowledged_at( $record, false, '—' ) : '—',
				'expires'       => $record && ! empty( $record->expires_at ) ? Acknowledgements::format_expires_at( $record, '—' ) : '—',
				'version'       => (string) $version,
				'comprehension' => $record
					? Comprehension::format_score_display(
						$record->comprehension_score ?? null,
						$record->comprehension_questions ?? null
					)
					: '—',
			);
		}

		// R16: the heading and the table caption both state whose records these
		// are (the LOOKED-UP user, not the viewing admin) so screen-reader table
		// navigation, which can jump straight to the caption, names the subject.
		$title = sprintf(
			/* translators: %s: User display name */
			__( 'Acknowledgement Status for %s', 'dantian-policy-management' ),
			(string) $user->display_name
		);

		return array(
			'empty'        => false,
			'headingTag'   => $heading_tag,
			'title'        => $title,
			'summaryLabel' => __( 'Acknowledgement summary', 'dantian-policy-management' ),
			'cards'        => $cards,
			'caption'      => $title,
			'columns'      => array(
				'document'      => __( 'Document', 'dantian-policy-management' ),
				'status'        => __( 'Status', 'dantian-policy-management' ),
				'acknowledged'  => __( 'Acknowledged On', 'dantian-policy-management' ),
				'expires'       => __( 'Expires', 'dantian-policy-management' ),
				'version'       => __( 'Version', 'dantian-policy-management' ),
				'comprehension' => __( 'Comprehension', 'dantian-policy-management' ),
			),
			'rows'         => $table_rows,
		);
	}

	/**
	 * Print one user's acknowledgement results (heading, summary cards, table).
	 *
	 * The one renderer for [dpma_user_acknowledgements]: the shortcode prints it
	 * for the GET (no-JS) view and the AJAX handler buffers it for the module to
	 * swap in, so the two paths cannot drift (F-S8-02).
	 *
	 * @param object  $user        The authorised looked-up user.
	 * @param array[] $rows        Rows from collect_user_ack_rows().
	 * @param string  $heading_tag Resolved heading tag (h2-h6).
	 * @since 1.0.0
	 */
	private function print_user_ack_results( object $user, array $rows, string $heading_tag ): void {
		$view = $this->build_user_ack_view( $user, $rows, $heading_tag );

		if ( $view['empty'] ) {
			?>
			<p class="dpma-no-results"><?php echo esc_html( $view['emptyText'] ); ?></p>
			<?php
			return;
		}

		// Every class name written out in full, so the CSS reachability guard can
		// prove each is emitted and no other variant can become a class.
		$card_variant_classes = array(
			'success' => 'dpma-ack-summary-card--success',
			'danger'  => 'dpma-ack-summary-card--danger',
			'info'    => 'dpma-ack-summary-card--info',
			'neutral' => 'dpma-ack-summary-card--neutral',
		);
		$heading = tag_escape( $view['headingTag'] );
		$columns = $view['columns'];
		?>
		<<?php echo esc_attr( $heading ); ?> class="dpma-acknowledgements-title dpma-heading-no-top-margin"><?php echo esc_html( $view['title'] ); ?></<?php echo esc_attr( $heading ); ?>>
		<div class="dpma-ack-summary" role="group" aria-label="<?php echo esc_attr( $view['summaryLabel'] ); ?>">
			<?php foreach ( $view['cards'] as $card ) : ?>
				<div class="<?php echo esc_attr( trim( 'dpma-ack-summary-card ' . ( $card_variant_classes[ $card['variant'] ] ?? '' ) ) ); ?>">
					<div class="dpma-ack-summary-card__value"><?php echo esc_html( $card['value'] ); ?></div>
					<div class="dpma-ack-summary-card__label"><?php echo esc_html( $card['label'] ); ?></div>
				</div>
			<?php endforeach; ?>
		</div>
		<table class="dpma-ack-table" role="table">
			<caption class="screen-reader-text"><?php echo esc_html( $view['caption'] ); ?></caption>
			<thead role="rowgroup">
				<tr role="row">
					<?php foreach ( $columns as $column_label ) : ?>
						<th scope="col" role="columnheader"><?php echo esc_html( $column_label ); ?></th>
					<?php endforeach; ?>
				</tr>
			</thead>
			<tbody role="rowgroup">
				<?php foreach ( $view['rows'] as $row ) : ?>
					<tr role="row">
						<td role="cell" data-label="<?php echo esc_attr( $columns['document'] ); ?>"><a href="<?php echo esc_url( $row['url'] ); ?>"><?php echo esc_html( $row['title'] ); ?></a></td>
						<td role="cell" data-label="<?php echo esc_attr( $columns['status'] ); ?>"><span class="<?php echo esc_attr( 'dpma-status dpma-status-' . $row['status'] ); ?>"><?php echo esc_html( $row['statusLabel'] ); ?></span></td>
						<td role="cell" data-label="<?php echo esc_attr( $columns['acknowledged'] ); ?>"><?php echo esc_html( $row['acknowledged'] ); ?></td>
						<td role="cell" data-label="<?php echo esc_attr( $columns['expires'] ); ?>"><?php echo esc_html( $row['expires'] ); ?></td>
						<td role="cell" data-label="<?php echo esc_attr( $columns['version'] ); ?>"><?php echo esc_html( $row['version'] ); ?></td>
						<td role="cell" data-label="<?php echo esc_attr( $columns['comprehension'] ); ?>"><?php echo esc_html( $row['comprehension'] ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		<?php
	}
}
