<?php
/**
 * Consolidated annual compliance reminder.
 *
 * Variables in scope: $user_name, $documents (array of doc objects with
 * document_url/title/version/optional campaigns), $document_count,
 * $days_remaining, $compliance_date, $site_name, $brand_primary.
 * An empty $compliance_date means no deadline is configured: the email then
 * states no deadline and omits the "Days remaining" box.
 *
 * D0067 — each row's document_title is the title the RECIPIENT may see: a
 * document they may not view arrives as the neutral label ("Restricted
 * document #N") with document_url '' (its permalink carries the title-derived
 * slug), and is listed without a link. A template substituted through
 * `dpma_email_template_path` gets the same rows.
 *
 * @package Dpma
 */

defined( 'ABSPATH' ) || exit;

/**
 * Include-scope variables supplied by Email::render_template().
 *
 * @var string $brand_primary
 * @var string $user_name
 */

$dpma_documents      = isset( $documents ) && is_array( $documents ) ? $documents : array();
$dpma_document_count = (int) ( $document_count ?? 0 );
$dpma_days_remaining = (int) ( $days_remaining ?? 0 );
$dpma_deadline       = (string) ( $compliance_date ?? '' );
$dpma_has_deadline   = '' !== $dpma_deadline;

// Urgency styling only applies when there is a real deadline to be near.
$dpma_is_urgent = $dpma_has_deadline && $dpma_days_remaining <= 7;
$dpma_color     = $dpma_is_urgent ? '#dc3545' : '#ffc107';
$dpma_bg        = $dpma_is_urgent ? '#f8d7da' : '#fff3cd';

include __DIR__ . '/email-header.php';
?>
<h2 style="color: <?php echo esc_attr( $dpma_color ); ?>;">
	<?php esc_html_e( 'Action Required: Outstanding Policy Acknowledgements', 'dantian-policy-management' ); ?>
</h2>
<p>
	<?php
	printf(
		/* translators: %s: user display name */
		esc_html__( 'Hello %s,', 'dantian-policy-management' ),
		esc_html( $user_name )
	);
	?>
</p>
<p>
	<?php
	if ( $dpma_has_deadline ) {
		printf(
			esc_html(
				/* translators: 1: number of documents, 2: deadline date (a campaign Due Date or the annual compliance date) */
				_n(
					'You have %1$d document that requires your acknowledgement before the deadline of %2$s.',
					'You have %1$d documents that require your acknowledgement before the deadline of %2$s.',
					$dpma_document_count,
					'dantian-policy-management'
				)
			),
			(int) $dpma_document_count,
			esc_html( $dpma_deadline )
		);
	} else {
		printf(
			esc_html(
				/* translators: %d: number of documents */
				_n(
					'You have %d document that requires your acknowledgement.',
					'You have %d documents that require your acknowledgement.',
					$dpma_document_count,
					'dantian-policy-management'
				)
			),
			(int) $dpma_document_count
		);
	}
	?>
</p>
<?php if ( $dpma_has_deadline ) : ?>
<div style="background: <?php echo esc_attr( $dpma_bg ); ?>; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid <?php echo esc_attr( $dpma_color ); ?>;">
	<p>
		<strong><?php esc_html_e( 'Days remaining:', 'dantian-policy-management' ); ?></strong>
		<?php echo esc_html( (string) $dpma_days_remaining ); ?>
	</p>
</div>
<?php endif; ?>
<p><strong><?php esc_html_e( 'Documents awaiting your acknowledgement:', 'dantian-policy-management' ); ?></strong></p>
<ol style="padding-left: 20px;">
	<?php foreach ( $dpma_documents as $dpma_doc ) : ?>
		<?php
		$dpma_doc_url         = isset( $dpma_doc->document_url ) ? $dpma_doc->document_url : '';
		$dpma_doc_title       = isset( $dpma_doc->document_title ) ? $dpma_doc->document_title : '';
		$dpma_doc_version     = isset( $dpma_doc->version ) ? $dpma_doc->version : '';
		$dpma_campaign_suffix = '';
		if ( isset( $dpma_doc->campaigns ) && is_array( $dpma_doc->campaigns ) && ! empty( $dpma_doc->campaigns ) ) {
			$dpma_campaign_suffix = ' — ' . sprintf(
				/* translators: %s: comma-separated campaign names */
				__( 'Campaign: %s', 'dantian-policy-management' ),
				implode( ', ', array_map( 'sanitize_text_field', $dpma_doc->campaigns ) )
			);
		}
		?>
		<li style="margin-bottom: 10px;">
			<?php if ( '' !== $dpma_doc_url ) : ?>
			<a href="<?php echo esc_url( $dpma_doc_url ); ?>" style="color: <?php echo esc_attr( $brand_primary ); ?>; text-decoration: none;">
				<?php echo esc_html( $dpma_doc_title ); ?>
			</a>
			<?php else : ?>
				<?php echo esc_html( $dpma_doc_title ); ?>
			<?php endif; ?>
			<?php
			printf(
				/* translators: %s: document version */
				' ' . esc_html__( '(v%s)', 'dantian-policy-management' ),
				esc_html( $dpma_doc_version )
			);
			?>
			<?php echo esc_html( $dpma_campaign_suffix ); ?>
		</li>
	<?php endforeach; ?>
</ol>
<p><?php esc_html_e( 'Please review and acknowledge each document by clicking the links above.', 'dantian-policy-management' ); ?></p>
<?php if ( $dpma_has_deadline ) : ?>
<p style="color: #666; font-size: 14px;">
	<?php esc_html_e( 'You will receive this reminder again if any documents remain unacknowledged as the deadline approaches.', 'dantian-policy-management' ); ?>
</p>
<?php endif; ?>
<?php
include __DIR__ . '/email-footer.php';
