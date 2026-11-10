<?php
/**
 * Shared email HTML footer partial.
 *
 * Variables in scope: $site_name (string).
 *
 * @package Dpma
 */

defined( 'ABSPATH' ) || exit;

/**
 * Include-scope variables supplied by Email::render_template().
 *
 * @var string $site_name
 */
?>
	<hr style="border: none; border-top: 1px solid #eee; margin: 30px 0;">
	<p style="color: #666; font-size: 12px;">
		<?php
		printf(
			/* translators: %s: site name */
			esc_html__( 'This email was sent by %s', 'dantian-policy-management' ),
			esc_html( $site_name )
		);
		?>
	</p>
</body>
</html>
