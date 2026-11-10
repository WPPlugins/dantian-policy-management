<?php
/**
 * Admin-initiated acknowledgement reminder.
 *
 * Variables in scope: $user_name, $document_title, $document_url,
 * $days_remaining (days until the recipient's current acknowledgement expires;
 * 0 when there is none), $custom_body (raw, admin-saved plain text), $site_name,
 * $brand_primary.
 *
 * If $custom_body is set, render it as the body verbatim (escaped, with
 * placeholder substitutions). Otherwise, fall back to the standard reminder
 * layout: an "expires in N days" reminder when the recipient holds an
 * acknowledgement that is still valid ($days_remaining > 0, the Overview's
 * "Expiring soon" Send-reminder path), else the "requires your
 * acknowledgement" reminder. F-1 (2026-11-09 advanced-smoke): a reminder must
 * not tell someone with a valid acknowledgement that they have not given one.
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
 * @var string|null $custom_body Optional; empty or absent renders the standard layout.
 * @var int $days_remaining
 * @var string $document_title
 * @var string $document_url
 * @var string $user_name
 */

include __DIR__ . '/email-header.php';

if ( ! empty( $custom_body ) ) {
	// Substitute placeholders first, then escape the whole string at the point
	// of output (late escaping). nl2br() wraps the already-escaped result in
	// safe <br> tags so newlines render in HTML email clients.
	echo wp_kses(
		nl2br(
			str_replace(
				array( '{user_name}', '{document_title}', '{document_url}', '{days_remaining}' ),
				array( esc_html( $user_name ), esc_html( $document_title ), esc_url( $document_url ), $days_remaining > 0 ? (string) (int) $days_remaining : '' ),
				esc_html( $custom_body )
			)
		),
		array( 'br' => array() )
	);
} else {
	$dpma_expiring = (int) $days_remaining > 0;
	?>
	<h2 style="color: <?php echo esc_attr( $brand_primary ); ?>;">
		<?php
		if ( $dpma_expiring ) {
			esc_html_e( 'Acknowledgement Expiring Soon', 'dantian-policy-management' );
		} else {
			esc_html_e( 'Acknowledgement Reminder', 'dantian-policy-management' );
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
	<p>
		<?php
		if ( $dpma_expiring ) {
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
		} else {
			esc_html_e( 'This is a reminder that the following document requires your acknowledgement:', 'dantian-policy-management' );
		}
		?>
	</p>
	<div style="background: #e8f4fd; padding: 15px; border-radius: 5px; margin: 20px 0; border-left: 4px solid <?php echo esc_attr( $brand_primary ); ?>;">
		<p><strong><?php esc_html_e( 'Document:', 'dantian-policy-management' ); ?></strong> <?php echo esc_html( $document_title ); ?></p>
	</div>
	<p>
		<?php
		if ( $dpma_expiring ) {
			esc_html_e( 'Please review and re-acknowledge the document before the expiry date.', 'dantian-policy-management' );
		} else {
			esc_html_e( 'Please review and acknowledge it at your earliest convenience.', 'dantian-policy-management' );
		}
		?>
	</p>
	<?php if ( '' !== $document_url ) : ?>
	<p>
		<a href="<?php echo esc_url( $document_url ); ?>" style="display: inline-block; background: <?php echo esc_attr( $brand_primary ); ?>; color: #fff; padding: 10px 20px; text-decoration: none; border-radius: 5px;">
			<?php
			if ( $dpma_expiring ) {
				esc_html_e( 'Review Document', 'dantian-policy-management' );
			} else {
				esc_html_e( 'Review &amp; Acknowledge', 'dantian-policy-management' );
			}
			?>
		</a>
	</p>
	<?php endif; ?>
	<?php
}

include __DIR__ . '/email-footer.php';
