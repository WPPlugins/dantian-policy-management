<?php
/**
 * Version rejected notification.
 *
 * Variables in scope: $user_name, $document_title, $document_url,
 * $version, $description, $reason, $site_name, $brand_primary.
 *
 * D0067 — $document_title is the title the RECIPIENT may see: a document they
 * may not view arrives as the neutral label ("Restricted document #N") with
 * $document_url '' (its permalink carries the title-derived slug), and $description and $reason are '' (they may quote it); $document_restricted is then true. A
 * template substituted through `dpma_email_template_path` gets the same values
 * and should drop its link the way this one does.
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
 * @var string|null $description Optional; absent prints nothing.
 * @var string|null $reason Optional; empty or absent shows no reason.
 * @var string $user_name
 * @var string|null $version Optional; absent prints nothing.
 */

include __DIR__ . '/email-header.php';
?>
<h2 style="color: #d63638;"><?php esc_html_e( 'Version Change Rejected', 'dantian-policy-management' ); ?></h2>
<p>
	<?php
	printf(
		/* translators: %s: user display name */
		esc_html__( 'Hello %s,', 'dantian-policy-management' ),
		esc_html( $user_name )
	);
	?>
</p>
<p><?php esc_html_e( 'Your proposed version change for the following document was not approved:', 'dantian-policy-management' ); ?></p>
<div style="background: #fcf0f1; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #d63638;">
	<p><strong><?php esc_html_e( 'Document:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $document_title ); ?></p>
	<p><strong><?php esc_html_e( 'Proposed Version:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $version ?? '' ); ?></p>
	<?php if ( empty( $document_restricted ) ) : ?>
	<p><strong><?php esc_html_e( 'Changes:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $description ?? '' ); ?></p>
	<?php endif; ?>
</div>
<?php if ( ! empty( $reason ) ) : ?>
	<div style="background: #fff; padding: 15px; border-radius: 5px; margin: 20px 0; border: 1px solid #ddd;">
		<p><strong><?php esc_html_e( 'Reason:', 'dantian-policy-management' ); ?></strong></p>
		<p><?php echo esc_html( $reason ); ?></p>
	</div>
<?php elseif ( empty( $document_restricted ) ) : ?>
	<p><em><?php esc_html_e( 'No specific reason was provided.', 'dantian-policy-management' ); ?></em></p>
<?php endif; ?>
<p><?php esc_html_e( 'Please review the feedback and submit a revised version if needed.', 'dantian-policy-management' ); ?></p>
<?php if ( '' !== $document_url ) : ?>
<p>
	<a href="<?php echo esc_url( $document_url ); ?>" style="display: inline-block; background: <?php echo esc_attr( $brand_primary ); ?>; color: #fff; padding: 10px 20px; text-decoration: none; border-radius: 5px;">
		<?php esc_html_e( 'Edit Document', 'dantian-policy-management' ); ?>
	</a>
</p>
<?php endif; ?>
<?php
include __DIR__ . '/email-footer.php';
