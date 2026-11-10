<?php
/**
 * Re-acknowledgement required notification.
 *
 * Variables in scope: $user_name, $document_title, $document_url, $version,
 * $site_name, $brand_primary.
 *
 * D0067 — $document_title is the title the RECIPIENT may see: a document they
 * may not view arrives as the neutral label ("Restricted document #N") with
 * $document_url '' (its permalink carries the title-derived slug). A
 * template substituted through `dpma_email_template_path` gets the same values
 * and should drop its link the way this one does.
 *
 * @package Dpma
 */

defined( 'ABSPATH' ) || exit;

/**
 * Include-scope variables supplied by Email::render_template().
 *
 * @var string $document_title
 * @var string $document_url
 * @var string $user_name
 * @var string $version
 */

include __DIR__ . '/email-header.php';
?>
<h2 style="color: #dc3545;"><?php esc_html_e( 'Document Updated – Acknowledgement Required', 'dantian-policy-management' ); ?></h2>
<p>
	<?php
	printf(
		/* translators: %s: user display name */
		esc_html__( 'Hello %s,', 'dantian-policy-management' ),
		esc_html( $user_name )
	);
	?>
</p>
<p><?php esc_html_e( 'The following document has been updated with significant changes and requires your acknowledgement:', 'dantian-policy-management' ); ?></p>
<div style="background: #f8d7da; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #dc3545;">
	<p><strong><?php esc_html_e( 'Document:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $document_title ); ?></p>
	<p><strong><?php esc_html_e( 'New Version:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $version ); ?></p>
</div>
<p><?php esc_html_e( 'Please review the updated document and acknowledge it at your earliest convenience.', 'dantian-policy-management' ); ?></p>
<?php if ( '' !== $document_url ) : ?>
<p>
	<a href="<?php echo esc_url( $document_url ); ?>" style="display: inline-block; background: #dc3545; color: #fff; padding: 10px 20px; text-decoration: none; border-radius: 5px;">
		<?php esc_html_e( 'Review &amp; Acknowledge', 'dantian-policy-management' ); ?>
	</a>
</p>
<?php endif; ?>
<?php
include __DIR__ . '/email-footer.php';
