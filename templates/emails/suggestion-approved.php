<?php
/**
 * Edit-suggestion approved notification.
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
 * @var bool $document_restricted
 * @var string $document_title
 * @var string $document_url
 * @var string|null $review_note Optional; empty or absent shows no note.
 * @var string|null $reviewer_name Optional; absent prints nothing.
 * @var string $user_name
 */

include __DIR__ . '/email-header.php';
?>
<h2 style="color: #28a745;"><?php esc_html_e( 'Your Edit Suggestion Was Approved', 'dantian-policy-management' ); ?></h2>
<p>
	<?php
	printf(
		/* translators: %s: user display name */
		esc_html__( 'Hello %s,', 'dantian-policy-management' ),
		esc_html( $user_name )
	);
	?>
</p>
<p><?php esc_html_e( 'Great news! Your edit suggestion for the following document has been approved:', 'dantian-policy-management' ); ?></p>
<div style="background: #d4edda; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #28a745;">
	<p><strong><?php esc_html_e( 'Document:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $document_title ); ?></p>
	<p><strong><?php esc_html_e( 'Reviewed by:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $reviewer_name ?? '' ); ?></p>
</div>
<?php if ( ! empty( $review_note ) ) : ?>
	<p><strong><?php esc_html_e( 'Note from reviewer:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $review_note ); ?></p>
<?php endif; ?>
<p><?php esc_html_e( 'Thank you for helping improve our documentation!', 'dantian-policy-management' ); ?></p>
<?php if ( '' !== $document_url ) : ?>
<p>
	<a href="<?php echo esc_url( $document_url ); ?>" style="display: inline-block; background: #28a745; color: #fff; padding: 10px 20px; text-decoration: none; border-radius: 5px;">
		<?php esc_html_e( 'View Document', 'dantian-policy-management' ); ?>
	</a>
</p>
<?php endif; ?>
<?php
include __DIR__ . '/email-footer.php';
