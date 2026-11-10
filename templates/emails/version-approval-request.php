<?php
/**
 * Version approval request email to whoever may approve the change: the document's
 * owner or, with no owner, the administrator account, else the holders of an eligible
 * role (D0084).
 *
 * Variables in scope: $user_name, $document_title, $document_url,
 * $version, $change_type, $author_name, $description,
 * $approve_url, $reject_url, $preview_url, $site_name, $brand_primary,
 * $is_initial (S1-1: a first publish — the document is new and not yet
 * published).
 *
 * D0067 — $document_title is the title the RECIPIENT may see: a document they
 * may not view arrives as the neutral label ("Restricted document #N") with
 * $document_url '' (its permalink carries the title-derived slug), $preview_url '' and $description '' (it may quote it); $document_restricted is then true. A
 * template substituted through `dpma_email_template_path` gets the same values
 * and should drop its link the way this one does.
 *
 * F-S30-02, D0078 — being named reads the document: its owner, and the holders of an
 * eligible role while the change waits on them. Each recipient is still tested for
 * viewing it. A recipient who may not, or an address with no account (the site's
 * admin address with no account), gets the neutral label, and $approve_url,
 * $reject_url and $preview_url are '' too: the mail then says to pass the request
 * on instead of offering the buttons.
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
 * @var string $user_name
 */

// Optional variables are read where they print (`?? ''`), so the template
// assigns nothing in include scope and needs no prefix-sniff suppression.
// F30-07: $change_type is the stored key (major / minor / patch), not display
// text; it prints as the translated label. An unrecognised key is shown as stored.

include __DIR__ . '/email-header.php';
?>
<h2 style="color: #dba617;">
	<?php
	if ( ! empty( $is_initial ) ) {
		esc_html_e( 'Approval Required to Publish', 'dantian-policy-management' );
	} else {
		esc_html_e( 'Version Approval Required', 'dantian-policy-management' );
	}
	?>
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
<?php if ( ! empty( $is_initial ) ) : ?>
<p><?php esc_html_e( 'A new document has been submitted for publication and requires your approval. It is not published yet: readers will see it only once you approve it.', 'dantian-policy-management' ); ?></p>
<?php else : ?>
<p><?php esc_html_e( 'A new version change has been submitted for the following document and requires your approval:', 'dantian-policy-management' ); ?></p>
<?php endif; ?>
<div style="background: #fff8e5; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #dba617;">
	<p><strong><?php esc_html_e( 'Document:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $document_title ); ?></p>
	<p>
		<strong><?php esc_html_e( 'Proposed Version:', 'dantian-policy-management' ); ?></strong>
		<?php
		printf(
			/* translators: 1: version number, 2: change type label (Major, Minor or Patch) */
			esc_html__( '%1$s (%2$s)', 'dantian-policy-management' ),
			esc_html( $version ?? '' ),
			esc_html(
				array(
					'major' => __( 'Major', 'dantian-policy-management' ),
					'minor' => __( 'Minor', 'dantian-policy-management' ),
					'patch' => __( 'Patch', 'dantian-policy-management' ),
				)[ strtolower( (string) ( $change_type ?? '' ) ) ] ?? (string) ( $change_type ?? '' )
			)
		);
		?>
	</p>
	<p><strong><?php esc_html_e( 'Submitted By:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $author_name ?? '' ); ?></p>
	<?php if ( empty( $document_restricted ) ) : ?>
	<p><strong><?php esc_html_e( 'Changes:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $description ?? '' ); ?></p>
	<?php endif; ?>
</div>
<?php if ( '' === ( $approve_url ?? '' ) ) : ?>
<p><?php esc_html_e( 'Approving or rejecting this version needs an account that can read the document, and this address does not have one. Ask a site administrator to pass this request to someone who can read it.', 'dantian-policy-management' ); ?></p>
<?php else : ?>
<p><?php esc_html_e( 'You can preview how the document will look, then approve or reject directly, or sign in and decide on the document\'s page.', 'dantian-policy-management' ); ?></p>
<p style="margin: 24px 0;">
	<?php if ( '' !== ( $preview_url ?? '' ) ) : ?>
	<a href="<?php echo esc_url( $preview_url ?? '' ); ?>" style="display: inline-block; background: <?php echo esc_attr( $brand_primary ); ?>; color: #fff; padding: 10px 20px; text-decoration: none; border-radius: 5px; font-weight: 600; margin-right: 8px;">
		<?php esc_html_e( 'Preview Changes', 'dantian-policy-management' ); ?>
	</a>
	<?php endif; ?>
	<a href="<?php echo esc_url( $approve_url ?? '' ); ?>" style="display: inline-block; background: #00a32a; color: #fff; padding: 12px 24px; text-decoration: none; border-radius: 5px; font-weight: 600;">
		<?php esc_html_e( 'Approve Version', 'dantian-policy-management' ); ?>
	</a>
	<?php if ( '' !== ( $reject_url ?? '' ) ) : ?>
	<a href="<?php echo esc_url( $reject_url ?? '' ); ?>" style="display: inline-block; background: #d63638; color: #fff; padding: 12px 24px; text-decoration: none; border-radius: 5px; font-weight: 600; margin-left: 8px;">
		<?php esc_html_e( 'Reject Version', 'dantian-policy-management' ); ?>
	</a>
	<?php endif; ?>
</p>
<?php endif; ?>
<?php if ( '' !== $document_url ) : ?>
<p>
	<a href="<?php echo esc_url( $document_url ); ?>" style="color: <?php echo esc_attr( $brand_primary ); ?>; text-decoration: none;">
		<?php esc_html_e( 'Sign in to decide on the document page', 'dantian-policy-management' ); ?>
	</a>
</p>
<?php endif; ?>
<?php
include __DIR__ . '/email-footer.php';
