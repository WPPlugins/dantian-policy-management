<?php
/**
 * Approval blocked notice: a held change's owner can no longer approve it, so the
 * request has gone to the next person who can (D0084).
 *
 * Variables in scope: $user_name, $document_title, $document_url, $version,
 * $site_name, $brand_primary.
 *
 * D0067 — $document_title is the title the RECIPIENT may see: a document they may
 * not view arrives as the neutral label with $document_url '' (its permalink
 * carries the title-derived slug). A template substituted through
 * `dpma_email_template_path` gets the same values and should drop its link the way
 * this one does.
 *
 * @package Dpma
 */

defined( 'ABSPATH' ) || exit;

/**
 * Include-scope variables supplied by Email::render_template().
 *
 * @var string $brand_primary
 * @var string $document_title
 * @var string $document_url
 * @var string $user_name
 */

// $version is optional and read where it prints, so the template assigns
// nothing in include scope and needs no prefix-sniff suppression.

include __DIR__ . '/email-header.php';
?>
<h2 style="color: #d63638;"><?php esc_html_e( 'Approval Blocked', 'dantian-policy-management' ); ?></h2>
<p>
	<?php
	printf(
		/* translators: %s: user display name */
		esc_html__( 'Hello %s,', 'dantian-policy-management' ),
		esc_html( $user_name )
	);
	?>
</p>
<p><?php esc_html_e( 'A change to the following document is waiting for approval, but the document\'s owner is no longer in a role that can approve changes. The approval link they were sent has stopped working.', 'dantian-policy-management' ); ?></p>
<div style="background: #fcf0f1; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #d63638;">
	<p><strong><?php esc_html_e( 'Document:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $document_title ); ?></p>
	<?php if ( '' !== (string) ( $version ?? '' ) ) : ?>
	<p><strong><?php esc_html_e( 'Proposed Version:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( (string) ( $version ?? '' ) ); ?></p>
	<?php endif; ?>
</div>
<p><?php esc_html_e( 'The request has been sent on to the administrator account or, when that account cannot decide this change, to the people in the approver roles. Nothing goes live until one of them decides. To put it right, an administrator can assign the owner title to someone who can approve, who is then sent a fresh link, or add the owner\'s role under Who can approve.', 'dantian-policy-management' ); ?></p>
<?php if ( '' !== $document_url ) : ?>
<p>
	<a href="<?php echo esc_url( $document_url ); ?>" style="display: inline-block; background: <?php echo esc_attr( $brand_primary ); ?>; color: #fff; padding: 10px 20px; text-decoration: none; border-radius: 5px;">
		<?php esc_html_e( 'View Document', 'dantian-policy-management' ); ?>
	</a>
</p>
<?php endif; ?>
<?php
include __DIR__ . '/email-footer.php';
