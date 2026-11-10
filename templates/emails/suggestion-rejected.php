<?php
/**
 * Edit-suggestion rejected notification.
 *
 * Variables in scope: $user_name, $document_title, $document_url,
 * $reviewer_name, $review_note, $document_restricted, $site_name,
 * $brand_primary.
 *
 * D0067 — $document_title is the title the RECIPIENT may see. When they may not
 * view the document, $document_restricted is true, $document_title is the
 * neutral label ("Restricted document #N"), $document_url is '' (its permalink
 * carries the title-derived slug) and $review_note is '' (it may quote the
 * document). A template substituted through `dpma_email_template_path` gets the
 * same values and should drop its link the way this one does.
 *
 * @package Dpma
 */

defined( 'ABSPATH' ) || exit;

/**
 * Include-scope variables supplied by Email::render_template().
 *
 * @var string $brand_primary
 * @var bool $document_restricted
 * @var string $document_title
 * @var string $document_url
 * @var string|null $review_note Optional; empty or absent shows no note.
 * @var string|null $reviewer_name Optional; absent prints nothing.
 * @var string $user_name
 */

include __DIR__ . '/email-header.php';
?>
<h2 style="color: #6c757d;"><?php esc_html_e( 'Your Edit Suggestion Was Not Accepted', 'dantian-policy-management' ); ?></h2>
<p>
	<?php
	printf(
		/* translators: %s: user display name */
		esc_html__( 'Hello %s,', 'dantian-policy-management' ),
		esc_html( $user_name )
	);
	?>
</p>
<p><?php esc_html_e( 'Thank you for submitting an edit suggestion for the following document:', 'dantian-policy-management' ); ?></p>
<div style="background: #f8f9fa; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #6c757d;">
	<p><strong><?php esc_html_e( 'Document:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $document_title ); ?></p>
	<p><strong><?php esc_html_e( 'Reviewed by:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $reviewer_name ?? '' ); ?></p>
</div>
<p><?php esc_html_e( 'After review, your suggestion was not accepted at this time.', 'dantian-policy-management' ); ?></p>
<?php if ( ! empty( $review_note ) ) : ?>
	<div style="background: #fff; padding: 15px; border-radius: 5px; margin: 20px 0; border: 1px solid #ddd;">
		<p><strong><?php esc_html_e( 'Reason:', 'dantian-policy-management' ); ?></strong></p>
		<p><?php echo esc_html( $review_note ); ?></p>
	</div>
<?php elseif ( empty( $document_restricted ) ) : ?>
	<p><em><?php esc_html_e( 'No specific reason was provided.', 'dantian-policy-management' ); ?></em></p>
<?php endif; ?>
<p><?php esc_html_e( 'We appreciate your contribution to improving our documentation. Please feel free to submit other suggestions in the future.', 'dantian-policy-management' ); ?></p>
<?php if ( '' !== $document_url ) : ?>
<p>
	<a href="<?php echo esc_url( $document_url ); ?>" style="display: inline-block; background: <?php echo esc_attr( $brand_primary ); ?>; color: #fff; padding: 10px 20px; text-decoration: none; border-radius: 5px;">
		<?php esc_html_e( 'View Document', 'dantian-policy-management' ); ?>
	</a>
</p>
<?php endif; ?>
<?php
include __DIR__ . '/email-footer.php';
