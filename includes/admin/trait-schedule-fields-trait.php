<?php
/**
 * Settings — Schedule field renders: mm/dd date, ack schedules, report frequency.
 *
 * Extracted from class-settings.php — S2-4.
 *
 * @package Dpma\Admin
 */

namespace Dpma\Admin;

defined( 'ABSPATH' ) || exit;

trait Settings_Schedule_Fields_Trait {

	/**
	 * Render MM-DD date field
	 *
	 * @param array $args Field arguments.
	 */
	public function render_mm_dd_date_field( array $args ): void {
		$option      = $args['option'];
		$value       = get_option( $option, '' );
		$description = $args['description'] ?? '';

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		// The title attribute stays as the format hint; the description (when there
		// is one) is also tied to the input so it is read with the field.
		printf(
			'<input type="text" id="%1$s" name="%1$s" value="%2$s" class="small-text" placeholder="%5$s" pattern="(0[1-9]|1[0-2])-(0[1-9]|[12][0-9]|3[01])" title="%3$s"%4$s>',
			esc_attr( $option ),
			esc_attr( $value ),
			esc_attr__( 'Format: MM-DD (e.g., 06-30 for June 30)', 'dantian-policy-management' ),
			$description ? ' aria-describedby="' . esc_attr( $option . '-description' ) . '"' : '',
			/* translators: Placeholder hint for a month-and-day field: MM is the two-digit month, DD the two-digit day. The pattern still requires digits separated by a hyphen. */
			esc_attr__( 'MM-DD', 'dantian-policy-management' )
		);
		echo '</div>';

		if ( $description ) {
			printf(
				'<div class="dpma-field-description" id="%1$s">%2$s</div>',
				esc_attr( $option . '-description' ),
				esc_html( $description )
			);
		}
		echo '</div>';
	}

	/**
	 * Render acknowledgement expiry schedules repeater field.
	 *
	 * @param array $args Field arguments.
	 */
	public function render_ack_schedules_field( array $args ): void {
		$option      = $args['option'];
		$schedules   = \Dpma\Acknowledgements::normalize_expiry_schedules( get_option( $option, array() ) )['schedules'];
		$description = $args['description'] ?? '';
		// F-S1-18: rows post as `{$option}[schedules][<row>][…]`, and each saved
		// row carries its stable id in a hidden input, so the sanitizer keeps it
		// whatever rows are removed around it. The <row> index only groups one
		// row's fields; rows added on screen post no id and are given one.
		$rows_name = $option . '[schedules]';
		?>
		<div class="dpma-field-wrap">
			<?php
			// Outside the rows: removing every schedule must still post the key (C-03).
			$this->print_presence_sentinel( $option );
			?>
			<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Acknowledgement schedules', 'dantian-policy-management' ); ?>">
			<table class="widefat dpma-ack-schedules-table" id="dpma-ack-schedules"
				data-option-name="<?php echo esc_attr( $rows_name ); ?>">
				<thead>
					<tr>
						<th id="dpma-ack-schedules-col-name"><?php esc_html_e( 'Schedule Name', 'dantian-policy-management' ); ?></th>
						<th id="dpma-ack-schedules-col-dates"><?php esc_html_e( 'Boundary Dates (MM-DD)', 'dantian-policy-management' ); ?></th>
						<th class="dpma-schedule-actions"><?php esc_html_e( 'Actions', 'dantian-policy-management' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( ! empty( $schedules ) ) : ?>
						<?php foreach ( $schedules as $i => $schedule ) : ?>
							<?php
							// JS26-F3-12: inputs are named by their column header (a
							// placeholder is not a label), and each Remove button
							// by the schedule it removes.
							$schedule_name = $schedule['name'];
							?>
							<tr>
								<td>
									<input type="hidden" name="<?php echo esc_attr( $rows_name ); ?>[<?php echo esc_attr( (string) $i ); ?>][id]" value="<?php echo esc_attr( (string) $schedule['id'] ); ?>">
									<input type="text" name="<?php echo esc_attr( $rows_name ); ?>[<?php echo esc_attr( (string) $i ); ?>][name]" value="<?php echo esc_attr( $schedule_name ); ?>" class="regular-text" aria-labelledby="dpma-ack-schedules-col-name" placeholder="<?php esc_attr_e( 'e.g., Semester', 'dantian-policy-management' ); ?>">
								</td>
								<td>
									<input type="text" name="<?php echo esc_attr( $rows_name ); ?>[<?php echo esc_attr( (string) $i ); ?>][dates]" value="<?php echo esc_attr( implode( ', ', $schedule['dates'] ) ); ?>" class="regular-text" aria-labelledby="dpma-ack-schedules-col-dates" placeholder="<?php esc_attr_e( '01-15, 07-15', 'dantian-policy-management' ); ?>">
								</td>
								<td class="dpma-schedule-actions">
									<?php /* no-js-exempt: removing a row is a convenience; without JS clear its name and save, since the sanitiser drops a row with no name. */ ?>
									<button type="button" class="button dpma-remove-schedule"
										<?php if ( '' !== $schedule_name ) : ?>
											aria-label="<?php echo esc_attr( sprintf( /* translators: %s: acknowledgement schedule name. */ __( 'Remove schedule %s', 'dantian-policy-management' ), $schedule_name ) ); ?>"
										<?php endif; ?>
									><?php esc_html_e( 'Remove', 'dantian-policy-management' ); ?></button>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
			</div>
			<?php
			// A <noscript> is never parsed into the DOM when JS runs, so this row exists only
			// for an admin without JS, who would otherwise be unable to add a schedule. It posts
			// under an index past every rendered row, with no id (the sanitiser allocates one),
			// and a blank row is dropped by the sanitiser.
			$next_row = empty( $schedules ) ? 0 : max( array_map( 'intval', array_keys( $schedules ) ) ) + 1;
			?>
			<noscript>
				<table class="dpma-ack-schedules-table">
					<tbody>
						<tr>
							<td>
								<input type="text" name="<?php echo esc_attr( $rows_name ); ?>[<?php echo esc_attr( (string) $next_row ); ?>][name]" value="" class="regular-text" aria-labelledby="dpma-ack-schedules-col-name" placeholder="<?php esc_attr_e( 'e.g., Semester', 'dantian-policy-management' ); ?>">
							</td>
							<td>
								<input type="text" name="<?php echo esc_attr( $rows_name ); ?>[<?php echo esc_attr( (string) $next_row ); ?>][dates]" value="" class="regular-text" aria-labelledby="dpma-ack-schedules-col-dates" placeholder="<?php esc_attr_e( '01-15, 07-15', 'dantian-policy-management' ); ?>">
							</td>
						</tr>
					</tbody>
				</table>
			</noscript>
			<p>
				<?php /* no-js-path: without JS the <noscript> row above posts one more schedule; the sanitiser keeps it once name and dates are filled. */ ?>
				<button type="button" class="button dpma-add-schedule" id="dpma-add-schedule"
					data-placeholder-name="<?php esc_attr_e( 'e.g., Semester', 'dantian-policy-management' ); ?>"
					data-placeholder-dates="<?php esc_attr_e( '01-15, 07-15', 'dantian-policy-management' ); ?>"
					data-label-remove="<?php esc_attr_e( 'Remove', 'dantian-policy-management' ); ?>"
					<?php /* translators: %s: acknowledgement schedule name. */ ?>
					data-label-remove-pattern="<?php esc_attr_e( 'Remove schedule %s', 'dantian-policy-management' ); ?>">
				<?php esc_html_e( '+ Add Schedule', 'dantian-policy-management' ); ?>
			</button>
			</p>
			<?php if ( $description ) : ?>
				<div class="dpma-field-description"><?php echo esc_html( $description ); ?></div>
			<?php endif; ?>
		</div>
		<?php // Schedule add/remove handled by assets/js/admin/settings-fields.js (F-3). ?>
		<?php
	}
} // end trait Settings_Schedule_Fields_Trait
