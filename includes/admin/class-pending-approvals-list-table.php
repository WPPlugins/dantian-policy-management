<?php
/**
 * Pending Approvals list table (Free).
 *
 * The queue table of the Pending Approvals admin page. Kept in its own file so
 * the plugin's autoloader can load it by class name.
 *
 * @package Dpma
 */

namespace Dpma\Admin;

use Dpma\Content_Keys;
use Dpma\Meta_Fields;
use Dpma\Query_Args;
use Dpma\Request;
use Dpma\Versioning;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * List table for pending version approvals.
 *
 * @package Dpma
 */
class Pending_Approvals_List_Table extends \WP_List_Table {

	/**
	 * Markup the Actions cell may carry; everything else is stripped on output.
	 */
	private const ACTION_KSES = array(
		'a'      => array(
			'href'   => true,
			'class'  => true,
			'target' => true,
			'rel'    => true,
		),
		'form'   => array(
			'method' => true,
			'action' => true,
			'class'  => true,
		),
		'input'  => array(
			'type'  => true,
			'name'  => true,
			'value' => true,
		),
		'p'      => array(
			'class' => true,
		),
		'button' => array(
			'type'                            => true,
			'class'                           => true,
			'data-dpma-confirm-reason'        => true,
			'data-dpma-confirm-reason-mode'   => true,
			'data-dpma-confirm-reason-required' => true,
		),
	);

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'pending-approval',
				'plural'   => 'pending-approvals',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Column definitions.
	 *
	 * @return array<string, string>
	 * @since 1.0.0
	 */
	public function get_columns(): array {
		return array(
			'title'       => __( 'Document', 'dantian-policy-management' ),
			'version'     => __( 'Version', 'dantian-policy-management' ),
			'change_type' => __( 'Change Type', 'dantian-policy-management' ),
			'description' => __( 'Description', 'dantian-policy-management' ),
			'author'      => __( 'Submitted By', 'dantian-policy-management' ),
			'date'        => __( 'Submitted', 'dantian-policy-management' ),
			'actions'     => __( 'Actions', 'dantian-policy-management' ),
		);
	}

	/**
	 * Sortable columns.
	 *
	 * Title only. The "Submitted" column shows the submission date held inside the
	 * serialized `_dpma_pending_version` record, which the query cannot order by;
	 * ordering on `post_date` would sort by a different date than the one shown, and
	 * sorting the hydrated rows would order within one page of a paginated table
	 * only. The default order (newest document first) is left as it was, unlabelled.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 * @since 1.0.0
	 */
	public function get_sortable_columns(): array {
		return array(
			'title' => array( 'title', false ),
		);
	}

	/**
	 * IDs of the documents that carry a pending version.
	 *
	 * The queue query is shared with the menu bubble's count
	 * ({@see Pending_Approvals::pending_document_ids()}); this seam stays so a
	 * subclass or a test can supply its own set.
	 *
	 * @since 1.0.0
	 *
	 * @param string $document_cpt Document post type.
	 * @return int[]
	 */
	protected function pending_document_ids( string $document_cpt ): array {
		return Pending_Approvals::pending_document_ids( $document_cpt );
	}

	/**
	 * Narrow the queue query to the documents the current user may see.
	 *
	 * The page opens for anyone with `dpma_manage_settings`, and an
	 * administrator-side query is not visibility-filtered, so without this every
	 * such user was shown the title, the change description and the author of
	 * EVERY pending change, including those on documents they neither own nor
	 * may edit. An administrator sees the whole queue. Anyone else sees the
	 * documents they may decide (they own them) or edit. A pending-version
	 * query for the others is emptied, not skipped: an empty `post__in` would
	 * mean "no restriction" to WP_Query.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $query_args   WP_Query args of the queue.
	 * @param string              $document_cpt Document post type.
	 * @return array<string,mixed> The args, restricted to the documents the user may see.
	 */
	protected function scope_query_to_viewer( array $query_args, string $document_cpt ): array {
		if ( current_user_can( 'manage_options' ) ) {
			return $query_args;
		}

		// F-S17-01 — the bubble's rule and prime, so the per-document check reads
		// no post or owner meta row singly.
		$visible = Pending_Approvals::visible_pending_document_ids( $this->pending_document_ids( $document_cpt ) );

		$query_args['post__in'] = array() === $visible ? array( 0 ) : $visible;
		return $query_args;
	}

	/**
	 * Run the queue query.
	 *
	 * A seam so a test can supply the page of documents without a database.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $query_args WP_Query args of the queue page.
	 * @return \WP_Query
	 */
	protected function run_queue_query( array $query_args ): \WP_Query {
		// The queue paginates, so the total (found_posts) is read by prepare_items().
		$query_args['no_found_rows'] = false;
		return new \WP_Query( $query_args );
	}

	/**
	 * Build one queue row.
	 *
	 * The per-row seam of prepare_items(): an extension that needs more keys on a
	 * row overrides this and adds them to
	 * what this returns, rather than copying the whole query, sort and paging
	 * code of prepare_items(), which had already drifted from this one
	 * (P-S19-01). Called once per pending document, in the order the page lists them.
	 *
	 * @since 1.0.0
	 *
	 * @param \WP_Post            $post        The document.
	 * @param array<string,mixed> $pending     Its `_dpma_pending_version` record.
	 * @param string              $author_name Display name of the submitter, or the localised "Unknown".
	 * @return array<string,mixed> The row: ID, title, version, change_type, description, author_name, date,
	 *                             go_live (the requested go-live line, '' when not a go-live candidate) and
	 *                             go_live_time (the scheduled site-local time, '' when on approval),
	 *                             comparable (whether the preview compares it with the live text),
	 *                             approve_label and approve_class (the Approve button's text and classes).
	 */
	protected function build_item( \WP_Post $post, array $pending, string $author_name ): array {
		return array(
			'ID'            => $post->ID,
			'title'         => $post->post_title,
			'version'       => $pending['version'] ?? '',
			'change_type'   => $pending['type'] ?? '',
			'description'   => $pending['description'] ?? '',
			'author_name'   => $author_name,
			'date'          => $pending['date'] ?? '',
			// LEAD-8 — when it goes live is part of what is approved.
			'go_live'       => Meta_Fields::pending_go_live_label( $pending ),
			'go_live_time'  => Meta_Fields::pending_go_live_time( $pending ),
			// F-4 — whether the preview can show this change against the live text.
			'comparable'    => Versioning::pending_comparable( $pending ),
			// The Approve button's text and classes; column_actions() draws exactly these.
			'approve_label' => __( 'Approve', 'dantian-policy-management' ),
			'approve_class' => 'button button-small button-primary dpma-approve-btn',
			// D0078 — a change nobody can be asked to decide says so in the queue.
			// The mark may outlive the cause, so a marked row is checked again.
			'blocked'       => ! empty( $pending['stall_flagged'] ) && Meta_Fields::instance()->pending_stalled( $post->ID ),
		);
	}

	/**
	 * Prepare items for display.
	 *
	 * @since 1.0.0
	 */
	public function prepare_items(): void {
		$this->_column_headers = array(
			$this->get_columns(),
			array(),
			$this->get_sortable_columns(),
		);

		$document_cpt = Content_Keys::document();
		$per_page     = 20;
		$current_page = $this->get_pagenum();

		$query_args = array(
			'post_type'              => $document_cpt,
			'post_status'            => 'any',
			'posts_per_page'         => $per_page,
			'paged'                  => $current_page,
			// PF-P24-4: rows show post fields and pending-version meta only, so the
			// term cache WP_Query primes by default would be a wasted query per page.
			'update_post_term_cache' => false,
		);
		$query_args = Query_Args::with_pending_version( $query_args );

		$query_args = $this->scope_query_to_viewer( $query_args, (string) $document_cpt );

		// Sorting.
		$orderby = Request::get_key( 'orderby', array( 'title', 'date' ), 'date' );
		$order   = Request::get_key( 'order', array( 'asc', 'desc' ), 'desc' );

		if ( 'title' === $orderby ) {
			$query_args['orderby'] = 'title';
			$query_args['order']   = 'asc' === $order ? 'ASC' : 'DESC';
		} else {
			$query_args['orderby'] = 'date';
			$query_args['order']   = 'asc' === $order ? 'ASC' : 'DESC';
		}

		$query = $this->run_queue_query( $query_args );

		// The submitter lives inside the pending-version meta array, so core's
		// post_author priming does not cover it. Read every row's pending record
		// first and warm the user cache for all the submitters in one call, so the
		// per-row get_userdata() below resolves from cache.
		$pending_by_post = array();
		$author_ids      = array();
		foreach ( $query->posts as $post ) {
			$pending = get_post_meta( $post->ID, '_dpma_pending_version', true );
			if ( empty( $pending ) || ! is_array( $pending ) ) {
				continue;
			}
			$pending_by_post[ $post->ID ] = $pending;
			if ( ! empty( $pending['author'] ) ) {
				$author_ids[] = (int) $pending['author'];
			}
		}
		if ( array() !== $author_ids ) {
			cache_users( array_values( array_unique( $author_ids ) ) );
		}

		$this->items = array();

		foreach ( $query->posts as $post ) {
			if ( ! isset( $pending_by_post[ $post->ID ] ) ) {
				continue;
			}
			$pending = $pending_by_post[ $post->ID ];

			$author = get_userdata( $pending['author'] ?? 0 );

			$this->items[] = $this->build_item(
				$post,
				$pending,
				$author ? $author->display_name : __( 'Unknown', 'dantian-policy-management' )
			);
		}

		$this->set_pagination_args(
			array(
				'total_items' => $query->found_posts,
				'per_page'    => $per_page,
				'total_pages' => $query->max_num_pages,
			)
		);
	}

	/**
	 * Default column output.
	 *
	 * @param array  $item        Row data.
	 * @param string $column_name Column key.
	 * @return string
	 * @since 1.0.0
	 */
	public function column_default( $item, $column_name ): string {
		if ( 'author' === $column_name ) {
			return esc_html( $item['author_name'] ?? '' );
		}
		if ( 'date' === $column_name ) {
			$raw = (string) ( $item['date'] ?? '' );

			// F04-03 — a bare Y-m-d is a day on the SITE's calendar; the rule that
			// renders it without shifting it (and tolerates a legacy datetime) is
			// shared with the [dpma_pending_approvals] shortcode.
			return esc_html( \Dpma\Clock::format_stored_day_or_datetime( $raw, '', $raw ) );
		}
		return esc_html( $item[ $column_name ] ?? '' );
	}

	/**
	 * Title column with link.
	 *
	 * @param array $item Row data.
	 * @return string
	 * @since 1.0.0
	 */
	public function column_title( array $item ): string {
		// F-S17-07 — the owner or an approver named on a document may open this
		// queue without the right to edit it; get_edit_post_link() is then null,
		// so the title prints as plain text rather than as an empty link.
		$edit_link = get_edit_post_link( $item['ID'] );
		if ( $edit_link ) {
			$html = sprintf(
				'<strong><a href="%s">%s</a></strong>',
				esc_url( $edit_link ),
				esc_html( $item['title'] )
			);
		} else {
			$html = sprintf( '<strong>%s</strong>', esc_html( $item['title'] ) );
		}
		// LEAD-8 — a go-live candidate says when approval makes it live.
		$go_live = (string) ( $item['go_live'] ?? '' );
		if ( '' !== $go_live ) {
			$html .= sprintf( '<br><span class="description dpma-pending-go-live">%s</span>', esc_html( $go_live ) );
		}
		if ( ! empty( $item['blocked'] ) ) {
			$html .= sprintf(
				'<br><span class="description dpma-pending-blocked">%s</span>',
				esc_html__( 'Approval blocked: the document owner cannot approve it', 'dantian-policy-management' )
			);
		}
		return $html;
	}

	/**
	 * Change-type column. Free renders the change type as its translated
	 * label in plain text; an extension overriding this controller may render badges with
	 * its own CSS.
	 *
	 * @param array $item Row data.
	 * @return string
	 * @since 1.0.0
	 */
	public function column_change_type( array $item ): string {
		// A stored value of another shape must not reach change_type_label()'s string type.
		$type = (string) ( $item['change_type'] ?? '' );
		if ( '' === $type ) {
			return '—';
		}
		return esc_html( $this->change_type_label( $type ) );
	}

	/**
	 * The translated label of a change type.
	 *
	 * The one owner of the wording, so an extension that draws the type its own
	 * way (in a badge, say) shows the same, translated text instead of
	 * re-implementing the map and printing the raw type (P-S19-02). Plain text;
	 * the caller escapes it.
	 *
	 * @since 1.0.0
	 *
	 * @param string $type Change type as stored: 'patch', 'minor', 'major' or another value.
	 * @return string The translated label; an unrecognised type is returned as stored.
	 */
	protected function change_type_label( string $type ): string {
		// Localised labels — keep parity with semver-style change types.
		$label_map = array(
			'patch' => __( 'Patch', 'dantian-policy-management' ),
			'minor' => __( 'Minor', 'dantian-policy-management' ),
			'major' => __( 'Major', 'dantian-policy-management' ),
		);
		// An unrecognised type has no translation: show it as stored rather than
		// re-casing it by English rules.
		return $label_map[ $type ] ?? $type;
	}

	/**
	 * Actions column with approve/reject buttons.
	 *
	 * @param array $item Row data.
	 * @return string
	 * @since 1.0.0
	 */
	public function column_actions( array $item ): string {
		$document_id = (int) $item['ID'];

		// F5 — Approve/Reject mutate state, so each is its own nonce-protected
		// POST form rather than an `<a href>`. A destructive action on a safe
		// HTTP method is dangerous even with a valid nonce: the logged-in
		// admin's own browser/tooling (link prefetcher, accessibility
		// crawler, "open all in tabs", email-client preview) supplies the
		// nonce for free merely by following the link — no forgery required.
		// render_page() renders no outer <form> for this list table (see the
		// A11Y-05 note there), so each button gets its own small form scoped
		// to this actions cell rather than nesting one inside another.
		$action_url = add_query_arg(
			array( 'page' => 'dpma-pending-approvals' ),
			admin_url( 'admin.php' )
		);

		// A11Y-09 — one form per row, so the nonce is a bare hidden input. wp_nonce_field()
		// always prints an `id` (here `_wpnonce`), and a page of rows repeated it once per
		// form. Nothing references the id; the handler reads the field by name, and no
		// referer field is needed (the handler verifies this row-bound action).
		$nonce = wp_create_nonce( 'dpma_pending_action_' . $document_id );

		// Preview link: same `dpma_preview_version` mechanism the frontend
		// [dpma_pending_approvals] queue uses (Shortcodes_Approvals_Trait::
		// render_pending_approvals()). init_preview_mode() in
		// class-document-template.php grants preview to an editor of the
		// document, to a reader named on it, and to someone able to decide its
		// change (edit_post, Approver_Rule::CAP_READ_NAMED,
		// Meta_Fields::CAP_DECIDE_PENDING) — so an owner or approver who cannot
		// edit it still previews, and no new preview endpoint is needed.
		// Preview is read-only, so it stays a plain link.
		$preview_url = add_query_arg( array( 'dpma_preview_version' => '1' ), get_permalink( $document_id ) );

		// F04-07 — offer Approve and Reject only to someone the handler will accept.
		// The page is reachable with dpma_manage_settings, but deciding needs the
		// administrator role or ownership of THIS document (the rule the action
		// handler and the editor panel share). Drawing the buttons for every row
		// sent a settings manager who owns nothing into a "permission denied"
		// redirect that looked like the click did nothing. Preview is read-only and
		// stays.
		if ( ! Meta_Fields::instance()->user_can_decide_pending( $document_id ) ) {
			return wp_kses(
				sprintf(
					'<a href="%1$s" class="button button-small dpma-preview-btn" target="_blank" rel="noopener noreferrer">%2$s</a>',
					esc_url( $preview_url ),
					esc_html__( 'Preview', 'dantian-policy-management' )
				) . $this->compare_link( $item, $preview_url ),
				self::ACTION_KSES
			);
		}

		// Both submit buttons hook the confirm-reason-dialog JS module
		// (assets/js/admin/confirm-reason-dialog.js) via
		// `data-dpma-confirm-reason`. For a `<button>` inside a `<form>` the
		// module already writes the collected text into a hidden `reason`
		// field on `trigger.form` and submits it — no JS change was needed to
		// give Approve a confirmation too; it reuses the exact mechanism
		// Reject already had rather than inventing a second idiom. Approve's
		// handler never reads a reason, so its button sets
		// `data-dpma-confirm-reason-mode="confirm"`: the dialog shows no
		// textarea and sends no `reason`, rather than collecting a note that
		// would be silently discarded. The dialog itself (which requires an
		// explicit Confirm click) is what closes the gap this finding is about.
		// F-S3-02 — the forms carry no `confirmed` field: the dialog adds
		// `confirmed=1`, and without JavaScript the handler answers with its own
		// server confirm step (Pending_Approvals::render_decision_confirm()).
		// See dev/docs/audits/2026-05-09-a11y-audit.md
		// (A11Y-2026-05-09-001) for the original prompt()-replacement.
		//
		// `.dpma-pending-action-form { display: inline }` (admin-core.css)
		// keeps the row's existing horizontal button layout — a <form> is
		// block-level by default, so the two controls would otherwise stack
		// instead of sitting beside the Preview link.
		// The Approve button's label and classes are the row's own (build_item()).
		// F-S32-01 — both decisions are bound to the change this row shows.
		$fingerprint = Meta_Fields::instance()->pending_fingerprint( $document_id );

		$html = sprintf(
			'<a href="%1$s" class="button button-small dpma-preview-btn" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( $preview_url ),
			esc_html__( 'Preview', 'dantian-policy-management' )
		) . $this->compare_link( $item, $preview_url );

		// Approve is drawn only for someone the handler will accept.
		$can_approve = Meta_Fields::instance()->user_can_approve_pending( $document_id );
		if ( $can_approve ) {
			// LEAD-8 — a scheduled go-live is not "immediately".
			$go_live_time = (string) ( $item['go_live_time'] ?? '' );
			$confirm      = '' !== $go_live_time
				/* translators: %s: date and time the document is scheduled to go live, in the site's timezone */
				? sprintf( __( 'Approve this version? It is scheduled to go live on %s.', 'dantian-policy-management' ), $go_live_time )
				: __( 'Approve this version? It will go live immediately.', 'dantian-policy-management' );
			$approve_form = sprintf(
				'<form method="post" action="%1$s" class="dpma-pending-action-form"><input type="hidden" name="_wpnonce" value="%2$s"><input type="hidden" name="fingerprint" value="%3$s"><input type="hidden" name="action" value="approve"><input type="hidden" name="document_id" value="%4$d"><button type="submit" class="%5$s" data-dpma-confirm-reason="%6$s" data-dpma-confirm-reason-mode="confirm">%7$s</button></form>',
				esc_url( $action_url ),
				esc_attr( $nonce ),
				esc_attr( $fingerprint ),
				absint( $document_id ),
				esc_attr( (string) $item['approve_class'] ),
				esc_attr( $confirm ),
				esc_html( (string) $item['approve_label'] )
			);
			$html        .= ' ' . $approve_form;
		}

		$reject_form = sprintf(
			'<form method="post" action="%1$s" class="dpma-pending-action-form"><input type="hidden" name="_wpnonce" value="%2$s"><input type="hidden" name="fingerprint" value="%3$s"><input type="hidden" name="action" value="reject"><input type="hidden" name="document_id" value="%4$d"><button type="submit" class="button button-small dpma-reject-btn" data-dpma-confirm-reason-required="1" data-dpma-confirm-reason="%5$s">%6$s</button></form>',
			esc_url( $action_url ),
			esc_attr( $nonce ),
			esc_attr( $fingerprint ),
			absint( $document_id ),
			esc_attr__( 'Reason for rejection (sent to the author):', 'dantian-policy-management' ),
			esc_html__( 'Reject', 'dantian-policy-management' )
		);
		$html       .= ' ' . $reject_form;

		// Approve was left out: say why, and who can approve, beside Reject.
		$withheld_note = $can_approve ? '' : Meta_Fields::instance()->approve_withheld_note( $document_id );
		if ( '' !== $withheld_note ) {
			$html .= sprintf( '<p class="description dpma-approve-withheld-note">%s</p>', esc_html( $withheld_note ) );
		}

		return wp_kses( $html, self::ACTION_KSES );
	}

	/**
	 * The Compare link beside Preview (F-4): the same preview, opened at the comparison.
	 *
	 * Drawn under the Preview link's own condition, and only for a change the preview can
	 * compare (never a go-live candidate, which has no live version to compare with).
	 *
	 * @param array  $item        Row data.
	 * @param string $preview_url The row's preview URL.
	 * @return string Escaped markup, with a leading space; '' when there is nothing to compare.
	 */
	protected function compare_link( array $item, string $preview_url ): string {
		if ( empty( $item['comparable'] ) ) {
			return '';
		}

		return sprintf(
			' <a href="%1$s" class="button button-small dpma-compare-btn" target="_blank" rel="noopener noreferrer">%2$s</a>',
			esc_url( $preview_url . '#dpma-compare' ),
			esc_html__( 'Compare', 'dantian-policy-management' )
		);
	}

	/**
	 * Message when no items found.
	 *
	 * @since 1.0.0
	 */
	public function no_items(): void {
		esc_html_e( 'No pending version approvals.', 'dantian-policy-management' );
	}
}
