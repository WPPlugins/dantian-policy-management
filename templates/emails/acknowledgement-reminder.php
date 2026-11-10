<?php
/**
 * Acknowledgement-expiring reminder email.
 *
 * Variables in scope: $user_name, $document_title, $document_url,
 * $days_remaining, $expires_at, $site_name, $brand_primary.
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
 * @var string $brand_primary
 * @var int $days_remaining
 * @var string $document_title
 * @var string $document_url
 * @var string $expires_at
 * @var string $user_name
 */

include __DIR__ . '/email-header.php';
?>
<h2 style="color: #ffc107;"><?php esc_html_e( 'Acknowledgement Expiring Soon', 'dantian-policy-management' ); ?></h2>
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
	if ( 0 === (int) $days_remaining ) {
		esc_html_e( 'Your acknowledgement for the following document expires today:', 'dantian-policy-management' );
	} else {
		printf(
			esc_html(
				/* translators: %d: number of days */
				_n(
					'Your acknowledgement for the following document will expire in %d day:',
					'Your acknowledgement for the following document will expire in %d days:',
					(int) $days_remaining,
					'dantian-policy-management'
				)
			),
			(int) $days_remaining
		);
	}
	?>
</p>
<div style="background: #fff3cd; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #ffc107;">
	<p><strong><?php esc_html_e( 'Document:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $document_title ); ?></p>
	<p><strong><?php esc_html_e( 'Expires:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $expires_at ); ?></p>
</div>
<p><?php esc_html_e( 'Please review and re-acknowledge the document before the expiry date.', 'dantian-policy-management' ); ?></p>
<?php if ( '' !== $document_url ) : ?>
<p>
	<a href="<?php echo esc_url( $document_url ); ?>" style="display: inline-block; background: <?php echo esc_attr( $brand_primary ); ?>; color: #fff; padding: 10px 20px; text-decoration: none; border-radius: 5px;">
		<?php esc_html_e( 'Review Document', 'dantian-policy-management' ); ?>
	</a>
</p>
<?php endif; ?>
<?php
include __DIR__ . '/email-footer.php';
