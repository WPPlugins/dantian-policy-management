<?php
/**
 * Overdue-acknowledgement follow-up email (WS6-B1 repeat-after-due).
 *
 * Variables in scope: $user_name, $document_title, $document_url,
 * $days_overdue, $repeats (true when more follow-ups come after this one), $expired_at,
 * $site_name, $brand_primary, $reason ('expired'|'version'),
 * $version (current version; set when $reason is 'version').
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
 * @var int $days_overdue
 * @var string $document_title
 * @var string $document_url
 * @var string $expired_at
 * @var string $reason
 * @var bool $repeats
 * @var string $user_name
 * @var string $version
 */

include __DIR__ . '/email-header.php';
?>
<?php if ( 'version' === $reason ) : ?>
<h2 style="color: #d63638;"><?php esc_html_e( 'New Version Requires Acknowledgement', 'dantian-policy-management' ); ?></h2>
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
	printf(
		/* translators: 1: document title, 2: version number, 3: date the acknowledgement became overdue */
		esc_html__( 'A new version (%2$s) of "%1$s" requires your re-acknowledgement. It has been overdue since %3$s.', 'dantian-policy-management' ),
		esc_html( $document_title ),
		esc_html( $version ),
		esc_html( $expired_at )
	);
	?>
</p>
<div style="background: #fcf0f1; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #d63638;">
	<p><strong><?php esc_html_e( 'Document:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $document_title ); ?></p>
	<p><strong><?php esc_html_e( 'Overdue since:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $expired_at ); ?></p>
</div>
<?php else : ?>
<h2 style="color: #d63638;"><?php esc_html_e( 'Acknowledgement Overdue', 'dantian-policy-management' ); ?></h2>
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
	printf(
		esc_html(
			/* translators: %d: number of days */
			_n(
				'Your acknowledgement for the following document expired %d day ago and is still outstanding:',
				'Your acknowledgement for the following document expired %d days ago and is still outstanding:',
				(int) $days_overdue,
				'dantian-policy-management'
			)
		),
		(int) $days_overdue
	);
	?>
</p>
<div style="background: #fcf0f1; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid #d63638;">
	<p><strong><?php esc_html_e( 'Document:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $document_title ); ?></p>
	<p><strong><?php esc_html_e( 'Expired:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $expired_at ); ?></p>
</div>
<?php endif; ?>
<p>
	<?php
	if ( $repeats ) {
		esc_html_e( 'Please review and re-acknowledge the document now. You will continue to receive this reminder until the acknowledgement is completed.', 'dantian-policy-management' );
	} else {
		esc_html_e( 'Please review and re-acknowledge the document now. This is the only follow-up reminder you will receive.', 'dantian-policy-management' );
	}
	?>
</p>
<?php if ( '' !== $document_url ) : ?>
<p>
	<a href="<?php echo esc_url( $document_url ); ?>" style="display: inline-block; background: <?php echo esc_attr( $brand_primary ); ?>; color: #fff; padding: 10px 20px; text-decoration: none; border-radius: 5px;">
		<?php esc_html_e( 'Review Document', 'dantian-policy-management' ); ?>
	</a>
</p>
<?php endif; ?>
<?php
include __DIR__ . '/email-footer.php';
