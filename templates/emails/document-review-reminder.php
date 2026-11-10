<?php
/**
 * Document review reminder for the document owner.
 *
 * Variables in scope: $user_name, $document_title, $document_url,
 * $days_remaining (negative once the review date has passed), $review_date,
 * $site_name, $brand_primary.
 *
 * D0067 — $document_title is the title the RECIPIENT may see: a document they
 * may not view arrives as the neutral label ("Restricted document #N") with
 * $document_url '' (its permalink carries the title-derived slug). A template
 * substituted through `dpma_email_template_path` gets the same empty URL and
 * should drop its link the way this one does.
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
 * @var string $review_date
 * @var string $user_name
 */

$dpma_days_left = (int) $days_remaining;
if ( $dpma_days_left < 0 ) {
	$dpma_days_overdue = abs( $dpma_days_left );
	$dpma_timing       = sprintf(
		/* translators: %d: number of days the document review is overdue */
		_n( 'This document\'s review is overdue by %d day.', 'This document\'s review is overdue by %d days.', $dpma_days_overdue, 'dantian-policy-management' ),
		$dpma_days_overdue
	);
} elseif ( 0 === $dpma_days_left ) {
	$dpma_timing = __( 'This document is due for review today.', 'dantian-policy-management' );
} else {
	$dpma_timing = sprintf(
		/* translators: %d: number of days until the document review is due */
		_n( 'This document is due for review in %d day.', 'This document is due for review in %d days.', $dpma_days_left, 'dantian-policy-management' ),
		$dpma_days_left
	);
}

include __DIR__ . '/email-header.php';
?>
<h2 style="color: <?php echo esc_attr( $brand_primary ); ?>;"><?php esc_html_e( 'Document Review Reminder', 'dantian-policy-management' ); ?></h2>
<p>
	<?php
	printf(
		/* translators: %s: user display name */
		esc_html__( 'Hello %s,', 'dantian-policy-management' ),
		esc_html( $user_name )
	);
	?>
</p>
<p><?php echo esc_html( $dpma_timing ); ?></p>
<div style="background: #e8f4fd; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid <?php echo esc_attr( $brand_primary ); ?>;">
	<p><strong><?php esc_html_e( 'Document:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $document_title ); ?></p>
	<p><strong><?php esc_html_e( 'Review Date:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $review_date ); ?></p>
</div>
<?php if ( '' !== $document_url ) : ?>
<p>
	<a href="<?php echo esc_url( $document_url ); ?>" style="display: inline-block; background: <?php echo esc_attr( $brand_primary ); ?>; color: #fff; padding: 10px 20px; text-decoration: none; border-radius: 5px;">
		<?php esc_html_e( 'Review Document', 'dantian-policy-management' ); ?>
	</a>
</p>
<?php endif; ?>
<?php
include __DIR__ . '/email-footer.php';
