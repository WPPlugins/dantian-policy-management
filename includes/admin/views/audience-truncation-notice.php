<?php
/**
 * Notice: documents whose audience the audience size limit cut (F-S14-03 follow-up).
 *
 * Shared by the Compliance Overview and the acknowledgement Reports tab. Bulk
 * reports, reminders and exports list at most the configured number of people
 * per document ({@see \Dpma\Audience::max_audience_users()}); people past it
 * still owe their acknowledgement but are missing from those lists. This says so
 * where the lists are read, names each document, and points to the setting.
 *
 * Not dismissible: it disappears once the documents' audiences fit the limit.
 * Renders nothing when no current document was cut.
 *
 * @package Dpma
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Variables are in include scope, not global scope.

// The record holds every cut document (F-S29-03), so the notice names the first few
// and counts the rest rather than printing an unbounded list.
$truncation_list_max = 20;
$truncation_limit    = \Dpma\Audience::max_audience_users();
$truncation_links    = array();
$truncated_ids       = array_keys( \Dpma\Audience::get_truncated_documents() );

// Which recorded documents are still live (not deleted, not in the trash), as bare IDs in
// record order: counting the rest needs the whole list, but not a single post row, so no
// document is hydrated for it. The query is bounded by the record itself. Every status but
// the trash is kept, auto-drafts included, as before; 'any' would drop those. An empty
// post__in matches every post, so an empty record never reaches the query.
$truncation_live_ids = array();
if ( array() !== $truncated_ids ) {
	$truncation_live_ids = get_posts(
		array(
			'post_type'              => \Dpma\Content_Keys::document(),
			'post__in'               => $truncated_ids,
			'orderby'                => 'post__in',
			'post_status'            => array_values( array_diff( get_post_stati(), array( 'trash' ) ) ),
			'posts_per_page'         => count( $truncated_ids ),
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'dpma_apply_visibility'  => false, // IDs only: each title below is read through the viewer's title gate, which masks what they may not see.
		)
	);
}

$truncation_listed = array_slice( $truncation_live_ids, 0, $truncation_list_max );
$truncation_more   = count( $truncation_live_ids ) - count( $truncation_listed );

// D0067 — a cut document the viewer may not see is named by the neutral label, not
// its title. Only the listed documents are named: the helper primes their post rows
// and the gate meta in one pass, and keeps every ID, masked where needed.
$truncation_titles = \Dpma\Visibility::instance()->titles_for_viewer( $truncation_listed );

foreach ( $truncation_listed as $truncated_doc_id ) {
	$truncation_links[] = sprintf(
		'<a href="%1$s">%2$s</a>',
		esc_url(
			add_query_arg(
				array(
					'page'        => 'dpma-acknowledgements',
					'tab'         => 'reports',
					'report_type' => 'policy',
					'doc_id'      => (int) $truncated_doc_id,
				),
				admin_url( 'admin.php' )
			)
		),
		esc_html( $truncation_titles[ (int) $truncated_doc_id ] ?? '' )
	);
}

if ( empty( $truncation_links ) ) {
	return;
}

$truncation_total = count( $truncation_links ) + $truncation_more;
$truncation_list  = wp_sprintf_l( '%l', $truncation_links );
if ( $truncation_more > 0 ) {
	$truncation_list = sprintf(
		esc_html(
			/* translators: 1: a list of linked document titles; 2: how many further documents are not listed, a formatted number. */
			_n(
				'%1$s, and %2$s more document',
				'%1$s, and %2$s more documents',
				$truncation_more,
				'dantian-policy-management'
			)
		),
		$truncation_list,
		esc_html( number_format_i18n( $truncation_more ) )
	);
}
?>
<div class="notice notice-warning inline dpma-audience-truncation-notice">
	<p>
		<?php
		printf(
			esc_html(
				/* translators: 1: the audience size limit, a formatted number of people (e.g. 20,000); 2: a list of linked document titles. */
				_n(
					'This document has more people in its audience roles than the audience size limit (%1$s), so compliance reports, reminders and exports list only the first %1$s of them: %2$s. Everyone in the audience still owes their acknowledgement.',
					'These documents have more people in their audience roles than the audience size limit (%1$s), so compliance reports, reminders and exports list only the first %1$s of each: %2$s. Everyone in the audience still owes their acknowledgement.',
					$truncation_total,
					'dantian-policy-management'
				)
			),
			esc_html( number_format_i18n( $truncation_limit ) ),
			wp_kses( $truncation_list, array( 'a' => array( 'href' => array() ) ) )
		);
		?>
	</p>
	<?php if ( current_user_can( 'dpma_manage_settings' ) ) : ?>
	<p>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=dpma-settings&tab=compliance#dpma_audience_max_users' ) ); ?>">
			<?php
			// F-S13-04 — the limit is administrator-only (D-1): a delegated settings
			// manager sees the field read-only, so the link offers a look, not a change.
			if ( \Dpma\Settings_Policy::current_user_can_change_option( 'dpma_audience_max_users' ) ) {
				esc_html_e( 'Change the audience size limit', 'dantian-policy-management' );
			} else {
				esc_html_e( 'View the audience size limit', 'dantian-policy-management' );
			}
			?>
		</a>
	</p>
	<?php endif; ?>
</div>
<?php
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound
