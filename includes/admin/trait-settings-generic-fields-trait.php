<?php
/**
 * Settings — generic field render callbacks (text, textarea, checkbox, email, etc.).
 *
 * Extracted from class-settings.php as part of S2-4.
 *
 * @package Dpma\Admin
 */

namespace Dpma\Admin;

use Dpma\Plugin;

defined( 'ABSPATH' ) || exit;

trait Settings_Generic_Fields_Trait {

	/**
	 * Render text field
	 *
	 * @param array $args Field arguments.
	 */
	public function render_text_field( array $args ): void {
		$option      = $args['option'];
		// OOS-V5b-1: no explicit fallback — an explicit one wins over the
		// register_setting() default, so a field with a registered default rendered
		// blank on a fresh install and the first save persisted ''. With none, an
		// unsaved option reads as its registered default (a saved '' stays '').
		$value       = (string) get_option( $option );
		$description = $args['description'] ?? '';
		$placeholder = (string) ( $args['placeholder'] ?? '' );

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		printf(
			'<input type="text" id="%1$s" name="%1$s" value="%2$s" class="regular-text"%3$s>',
			esc_attr( $option ),
			esc_attr( $value ),
			'' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : ''
		);
		echo '</div>';

		if ( $description ) {
			$this->render_field_description( $description, 'div', 'dpma-field-description' );
		}
		echo '</div>';
	}

	/**
	 * Render textarea field
	 *
	 * @param array $args Field arguments.
	 */
	public function render_textarea_field( array $args ): void {
		$option      = $args['option'];
		// OOS-V5b-1: see render_text_field() — the registered default shows when unsaved.
		$value       = (string) get_option( $option );
		$description = $args['description'] ?? '';
		$rows        = $args['rows'] ?? 4;
		$placeholder = (string) ( $args['placeholder'] ?? '' );

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		printf(
			'<textarea id="%1$s" name="%1$s" rows="%3$d" class="large-text"%4$s>%2$s</textarea>',
			esc_attr( $option ),
			esc_textarea( $value ),
			intval( $rows ),
			'' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : ''
		);
		echo '</div>';

		if ( $description ) {
			$this->render_field_description( $description, 'div', 'dpma-field-description' );
		}
		echo '</div>';
	}

	/**
	 * Render WYSIWYG (wp_editor) field
	 *
	 * @param array $args Field arguments.
	 */
	public function render_wysiwyg_field( array $args ): void {
		$option      = $args['option'];
		$value       = get_option( $option, '' );
		$description = $args['description'] ?? '';
		$rows        = $args['rows'] ?? 8;

		$this->render_deferred_editor_field( (string) $option, (string) $value, (int) $rows );

		if ( $description ) {
			$this->render_field_description( $description, 'p', 'description' );
		}
	}

	/**
	 * Print a WYSIWYG field as a plain textarea, with the editor started later.
	 *
	 * The settings form must hold every field (options.php saves them from the one
	 * form), so each editor sits in a panel the page opens hidden; building them with
	 * wp_editor() started TinyMCE and Quicktags for fields nobody was looking at. The
	 * textarea carries the field's name, id and saved value, so the setting saves
	 * exactly as before whether or not the editor ever starts (the tab never opened,
	 * scripts not running). settings-tabs.js calls wp.editor.initialize() on it when
	 * its tab is shown, with the settings in `data-dpma-editor`: the toolbar, plugins
	 * and Quicktags buttons core prints for wp_editor( ..., array( 'teeny' => true ) ),
	 * copied here by hand because wp.editor.initialize() takes the full default
	 * toolbar otherwise. wp_enqueue_editor() (WP 4.8+) loads the editor scripts; the
	 * download itself is unchanged.
	 *
	 * @param string $option Option name, used as the textarea name and id.
	 * @param string $value  Saved content.
	 * @param int    $rows   Textarea rows.
	 */
	private function render_deferred_editor_field( string $option, string $value, int $rows ): void {
		wp_enqueue_editor();

		$settings = array(
			'tinymce'   => array(
				'wpautop'  => true,
				'indent'   => false,
				'toolbar1' => 'bold,italic,underline,blockquote,strikethrough,bullist,numlist,alignleft,aligncenter,alignright,undo,redo,link,fullscreen',
				'toolbar2' => '',
				'toolbar3' => '',
				'toolbar4' => '',
				'plugins'  => 'colorpicker,lists,fullscreen,image,wordpress,wpeditimage,wplink',
			),
			'quicktags' => array( 'buttons' => 'strong,em,link,block,del,ins,img,ul,ol,li,code,more,close' ),
		);
		$rows     = max( 1, $rows );

		// no-js-path: without JS this stays a plain textarea that posts its saved value; the editor is only a nicer way to edit it.
		printf(
			'<textarea id="%1$s" name="%1$s" rows="%2$d" cols="40" class="large-text" data-dpma-editor="%3$s">%4$s</textarea>',
			esc_attr( $option ),
			intval( $rows ),
			esc_attr( (string) wp_json_encode( $settings ) ),
			esc_textarea( $value )
		);
	}

	/**
	 * Render the PDF template the exports use, as a read-only card.
	 *
	 * One card for the active template ({@see \Dpma\PDF_Manager::active_template()}):
	 * a page-1 preview thumbnail, name, description and a "Preview PDF" link that
	 * streams a live sample in the user's branding. The link is a plain link to the
	 * admin-post sample handler, so it works without JavaScript.
	 *
	 * @param array $args Field arguments.
	 */
	public function render_pdf_template_field( array $args ): void {
		$description = $args['description'] ?? '';
		$template    = \Dpma\PDF_Manager::instance()->active_template();
		// Optional on the template contract (RA-PHP-S1-04): a template written
		// against 1.0.0 need not define it.
		$thumbs = method_exists( $template, 'get_preview_image_urls' ) ? array_values( array_filter( array_map( 'strval', (array) $template->get_preview_image_urls() ) ) ) : array();

		$sample_url = add_query_arg(
			array(
				'action'   => 'dpma_pdf_template_sample',
				'_wpnonce' => wp_create_nonce( 'dpma_pdf_template_sample' ),
			),
			admin_url( 'admin-post.php' )
		);

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		echo '<div class="dpma-tpl-card dpma-tpl-card--active">';

		echo '<div class="dpma-tpl-card__thumbs">';
		foreach ( $thumbs as $thumb ) {
			printf(
				'<img class="dpma-tpl-card__thumb" src="%1$s" alt="" loading="lazy">',
				esc_url( $thumb )
			);
		}
		if ( array() === $thumbs ) {
			echo '<span class="dpma-tpl-card__thumb dpma-tpl-card__thumb--empty" aria-hidden="true"></span>';
		}
		echo '</div>';

		printf( '<span class="dpma-tpl-card__name">%s</span>', esc_html( $template->get_label() ) );
		printf( '<span class="dpma-tpl-card__desc">%s</span>', esc_html( $template->get_description() ) );

		printf(
			'<a href="%1$s" target="_blank" rel="noopener" class="button button-small dpma-tpl-preview">%2$s</a>',
			esc_url( $sample_url ),
			esc_html__( 'Preview PDF', 'dantian-policy-management' )
		);

		echo '</div>'; // .dpma-tpl-card
		echo '</div>'; // .dpma-field-input

		if ( $description ) {
			$this->render_field_description( $description, 'div', 'dpma-field-description' );
		}
		echo '</div>'; // .dpma-field-wrap
	}

	/**
	 * Render the PDF version-history mode radio field
	 *
	 * @param array $args Field arguments.
	 */
	public function render_version_history_mode_field( array $args ): void {
		$option      = $args['option'];
		$value       = get_option( $option, 'full' );
		$description = $args['description'] ?? '';

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		printf(
			'<label class="dpma-choice-label"><input type="radio" name="%1$s" value="full" %2$s> %3$s</label>',
			esc_attr( $option ),
			checked( $value, 'full', false ),
			esc_html__( 'Full history — include all changelog entries', 'dantian-policy-management' )
		);
		printf(
			'<label class="dpma-u-block"><input type="radio" name="%1$s" value="current" %2$s> %3$s</label>',
			esc_attr( $option ),
			checked( $value, 'current', false ),
			esc_html__( 'Current version only — most recent changelog entry', 'dantian-policy-management' )
		);
		echo '</div>';

		if ( $description ) {
			$this->render_field_description( $description, 'div', 'dpma-field-description' );
		}
		echo '</div>';
	}

	/**
	 * Render image upload field
	 *
	 * @param array $args Field arguments.
	 */
	public function render_image_upload_field( array $args ): void {
		$option      = $args['option'];
		$image_id    = get_option( $option, 0 );
		$description = $args['description'] ?? '';

		// wp_get_attachment_image() (not a hand-built <img> from
		// wp_get_attachment_image_url()) so core emits width/height from the
		// attachment's stored metadata — reserves the box before load and
		// avoids reflow (PERF-F12). Core escapes every attribute internally.
		$image_html  = $image_id ? wp_get_attachment_image(
			$image_id,
			'medium',
			false,
			array(
				'class' => 'dpma-image-preview-img',
				'alt'   => __( 'Selected image preview', 'dantian-policy-management' ),
			)
		) : '';
		$button_text = $image_id ? __( 'Change Image', 'dantian-policy-management' ) : __( 'Upload Image', 'dantian-policy-management' );
		?>
		<div class="dpma-image-upload-wrap">
			<input type="hidden" id="<?php echo esc_attr( $option ); ?>" name="<?php echo esc_attr( $option ); ?>" value="<?php echo esc_attr( $image_id ); ?>">

			<div class="dpma-image-preview dpma-u-mb-10">
				<?php if ( $image_html ) : ?>
					<?php
					// Escaped at the output site rather than relying on the producer.
					// NOT wp_kses_post(): its 'img' allowlist (wp-includes/kses.php)
					// omits srcset, sizes and decoding, all of which
					// wp_get_attachment_image() emits — running it through the generic
					// post allowlist would silently downgrade a responsive image to a
					// fixed one. The explicit allowlist below is the same tag with
					// nothing dropped.
					echo wp_kses(
						$image_html,
						array(
							'img' => array(
								'src'      => true,
								'srcset'   => true,
								'sizes'    => true,
								'alt'      => true,
								'class'    => true,
								'width'    => true,
								'height'   => true,
								'loading'  => true,
								'decoding' => true,
							),
						)
					);
					?>
				<?php endif; ?>
			</div>
			
			<?php
			// media-uploader.js reads every label it renders from these data
			// attributes, so the media frame and the buttons it rebuilds after
			// a select / remove stay translated (JS26-F2-16).
			?>
			<?php /* no-js-exempt: opens the WordPress media library, a JS-only picker; without JS the saved image is kept unchanged. */ ?>
			<button type="button" class="button dpma-upload-image-button"
				data-option="<?php echo esc_attr( $option ); ?>"
				data-title="<?php esc_attr_e( 'Select Image', 'dantian-policy-management' ); ?>"
				data-button-text="<?php esc_attr_e( 'Use this image', 'dantian-policy-management' ); ?>"
				data-change-text="<?php esc_attr_e( 'Change Image', 'dantian-policy-management' ); ?>"
				data-upload-text="<?php esc_attr_e( 'Upload Image', 'dantian-policy-management' ); ?>"
				data-remove-text="<?php esc_attr_e( 'Remove Image', 'dantian-policy-management' ); ?>"
				data-preview-alt="<?php esc_attr_e( 'Selected image preview', 'dantian-policy-management' ); ?>"
				data-unavailable-text="<?php esc_attr_e( 'The media library could not be loaded, so an image cannot be chosen. Reload the page to try again.', 'dantian-policy-management' ); ?>">
				<?php echo esc_html( $button_text ); ?>
			</button>
			
			<?php if ( $image_id ) : ?>
				<?php /* no-js-exempt: clears the stored image through the module; without JS the saved image is kept unchanged. */ ?>
				<button type="button" class="button dpma-remove-image-button" data-option="<?php echo esc_attr( $option ); ?>">
					<?php esc_html_e( 'Remove Image', 'dantian-policy-management' ); ?>
				</button>
			<?php endif; ?>
			
			<?php if ( $description ) : ?>
				<?php $this->render_field_description( $description, 'p', 'description' ); ?>
			<?php endif; ?>
		</div>
		<?php
		// F4-12 — wp_enqueue_media() and the uploader script moved to
		// Plugin::enqueue_admin_assets(), on admin_enqueue_scripts. This field
		// body emits markup only.
	}

	/**
	 * Render number field
	 *
	 * @param array $args Field arguments.
	 */
	public function render_number_field( array $args ): void {
		$option      = $args['option'];
		$min         = $args['min'] ?? 0;
		$max         = $args['max'] ?? 9999;
		$description = $args['description'] ?? '';

		// Only pass a second argument to get_option() when the field explicitly
		// declares a default. Passing ANY second argument — even one derived from
		// $min — suppresses the default registered via register_setting() (WP core
		// filter_default_option() treats a passed default as always-wins). Do not
		// reintroduce a fabricated default here.
		$value = array_key_exists( 'default', $args )
			? get_option( $option, $args['default'] )
			: get_option( $option );

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		printf(
			'<input type="number" id="%1$s" name="%1$s" value="%2$s" min="%3$d" max="%4$d" class="small-text">',
			esc_attr( $option ),
			esc_attr( $value ),
			intval( $min ),
			intval( $max )
		);
		echo '</div>';

		if ( $description ) {
			$this->render_field_description( $description, 'div', 'dpma-field-description' );
		}
		echo '</div>';
	}

	/**
	 * Render email field
	 *
	 * @param array $args Field arguments.
	 */
	public function render_email_field( array $args ): void {
		$option      = $args['option'];
		$value       = get_option( $option, '' );
		$description = $args['description'] ?? '';

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		printf(
			'<input type="email" id="%1$s" name="%1$s" value="%2$s" class="regular-text">',
			esc_attr( $option ),
			esc_attr( $value )
		);
		echo '</div>';

		if ( $description ) {
			$this->render_field_description( $description, 'div', 'dpma-field-description' );
		}
		echo '</div>';
	}

	/**
	 * WS6-B1 — risk-tier cadence matrix editor.
	 *
	 * One row per tier: review cycle (days), pre-due reminder lead days
	 * (comma-separated), overdue repeat interval (days, 0 = off).
	 *
	 * F07-03 — the inputs hold only what an administrator has saved (the raw
	 * option); the effective defaults from Document_Status::get_cadence_matrix()
	 * are placeholders. Pre-filling the effective values wrote every default
	 * (and every value a filter callback added through the `dpma_risk_cadence_matrix`
	 * filter) into the stored option on the first save, freezing them. A blank
	 * field is "use the default" (sanitize_risk_cadence_matrix()).
	 *
	 * @param array $args Field args (option, description).
	 */
	public function render_risk_cadence_matrix_field( array $args ): void {
		$matrix = \Dpma\Document_Status::get_cadence_matrix();
		$saved  = get_option( 'dpma_risk_cadence_matrix', array() );
		$saved  = is_array( $saved ) ? $saved : array();
		$labels = array(
			'critical' => __( 'Critical', 'dantian-policy-management' ),
			'high'     => __( 'High', 'dantian-policy-management' ),
			'medium'   => __( 'Medium', 'dantian-policy-management' ),
			'low'      => __( 'Low', 'dantian-policy-management' ),
		);
		// The column titles double as the inputs' accessible names ("Critical: Review cycle (days)"):
		// a placeholder is an example value, not a name.
		$col_cycle    = __( 'Review cycle (days)', 'dantian-policy-management' );
		$col_reminder = __( 'Pre-due reminders (days before, comma-separated)', 'dantian-policy-management' );
		$col_overdue  = __( 'Overdue repeat (days, 0 = off)', 'dantian-policy-management' );
		/* translators: 1: risk tier name, 2: column name */
		$name_fmt = __( '%1$s: %2$s', 'dantian-policy-management' );
		?>
		<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Review cycle by risk tier', 'dantian-policy-management' ); ?>">
		<table class="widefat striped dpma-cadence-matrix">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Risk tier', 'dantian-policy-management' ); ?></th>
					<th scope="col"><?php echo esc_html( $col_cycle ); ?></th>
					<th scope="col"><?php echo esc_html( $col_reminder ); ?></th>
					<th scope="col"><?php echo esc_html( $col_overdue ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $labels as $tier => $label ) : ?>
					<?php
					$row     = $matrix[ $tier ] ?? array();
					$own     = is_array( $saved[ $tier ] ?? null ) ? $saved[ $tier ] : array();
					$own_day = isset( $own['reminder_days'] ) ? implode( ', ', (array) $own['reminder_days'] ) : '';
					?>
					<tr>
						<th scope="row"><?php echo esc_html( $label ); ?></th>
						<td>
							<input type="number" min="1" max="3650" class="small-text"
								name="dpma_risk_cadence_matrix[<?php echo esc_attr( $tier ); ?>][review_cycle]"
								aria-label="<?php echo esc_attr( sprintf( $name_fmt, $label, $col_cycle ) ); ?>"
								value="<?php echo esc_attr( isset( $own['review_cycle'] ) ? (string) $own['review_cycle'] : '' ); ?>"
								placeholder="<?php echo esc_attr( (string) ( $row['review_cycle'] ?? '' ) ); ?>">
						</td>
						<td>
							<input type="text" class="regular-text"
								name="dpma_risk_cadence_matrix[<?php echo esc_attr( $tier ); ?>][reminder_days]"
								aria-label="<?php echo esc_attr( sprintf( $name_fmt, $label, $col_reminder ) ); ?>"
								value="<?php echo esc_attr( $own_day ); ?>"
								placeholder="<?php echo esc_attr( implode( ', ', (array) ( $row['reminder_days'] ?? array() ) ) ); ?>">
						</td>
						<td>
							<input type="number" min="0" max="365" class="small-text"
								name="dpma_risk_cadence_matrix[<?php echo esc_attr( $tier ); ?>][overdue_every]"
								aria-label="<?php echo esc_attr( sprintf( $name_fmt, $label, $col_overdue ) ); ?>"
								value="<?php echo esc_attr( isset( $own['overdue_every'] ) ? (string) $own['overdue_every'] : '' ); ?>"
								placeholder="<?php echo esc_attr( (string) ( $row['overdue_every'] ?? '' ) ); ?>">
						</td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
		$this->render_field_description( __( 'Leave a field blank to use the default shown in grey. Enter 0 under reminders to switch that tier\'s pre-due reminders off.', 'dantian-policy-management' ), 'p', 'description' );
		if ( ! empty( $args['description'] ) ) {
			$this->render_field_description( $args['description'], 'p', 'description' );
		}
	}

	/**
	 * Render checkbox field
	 *
	 * @param array $args Field arguments.
	 */
	public function render_checkbox_field( array $args ): void {
		$option = $args['option'];
		// Do not pass a fallback — let register_setting() defaults take effect.
		$value        = get_option( $option );
		$description  = $args['description'] ?? '';
		$toggle_label = $args['toggle_label'] ?? __( 'Enable', 'dantian-policy-management' );

		echo '<div class="dpma-field-wrap dpma-field-wrap--checkbox">';
		echo '<div class="dpma-field-input">';

		// Hidden fallback ensures the option is always present in $_POST,
		// even when the checkbox is unchecked. Without this, WordPress's
		// update_option() receives null, sanitizes it to false, and — for
		// options not yet in the DB — silently skips the INSERT because
		// the sanitized false equals the option's registered default (also
		// false), triggering an early return.
		printf(
			'<input type="hidden" name="%s" value="0">',
			esc_attr( $option )
		);
		printf(
			'<label class="dpma-toggle-label"><input type="checkbox" id="%1$s" name="%1$s" value="1" %2$s> <span class="dpma-toggle-text">%3$s</span></label>',
			esc_attr( $option ),
			checked( $value, true, false ),
			esc_html( $toggle_label )
		);
		echo '</div>';

		if ( $description ) {
			$this->render_field_description( $description, 'div', 'dpma-field-description' );
		}

		$this->render_feature_action_links( $option, ! empty( $value ) );

		echo '</div>';
	}

	/**
	 * Render contextual "next step" links for a feature toggle.
	 *
	 * When a feature is enabled, surface the destinations it unlocks right at the
	 * toggle — e.g. enabling Edit Suggestions links to the moderation queue
	 * (`Settings::feature_links_suggestions()`). The links come from the
	 * `dpma_feature_action_links_{$option}` filter,
	 * and only render while the option is on, so the pathway appears exactly when it
	 * becomes relevant.
	 *
	 * @param string $option  The option name the checkbox controls.
	 * @param bool   $enabled Whether the option is currently enabled.
	 */
	private function render_feature_action_links( string $option, bool $enabled ): void {
		/**
		 * Filter the contextual action links shown beneath a feature toggle.
		 *
		 * @param array $links List of links, each `array( 'label' => string, 'url' => string )`.
		 */
		$links = apply_filters( "dpma_feature_action_links_{$option}", array() );

		if ( ! $enabled || empty( $links ) || ! is_array( $links ) ) {
			return;
		}

		echo '<div class="dpma-feature-links">';
		foreach ( $links as $link ) {
			if ( empty( $link['label'] ) || empty( $link['url'] ) ) {
				continue;
			}
			printf(
				'<a class="dpma-feature-link" href="%s">%s</a>',
				esc_url( $link['url'] ),
				esc_html( $link['label'] )
			);
		}
		echo '</div>';
	}

	/**
	 * Render frontend document metadata field configuration table.
	 *
	 * @param array $args Field arguments.
	 */
	public function render_frontend_document_meta_fields_field( array $args ): void {
		$option      = $args['option'];
		$config      = $this->get_frontend_document_meta_fields_config();
		$choices     = $this->get_frontend_document_meta_field_choices();
		$description = $args['description'] ?? '';
		$all_roles   = wp_roles()->roles;

		// Column titles are reused as each checkbox's accessible name ("Author: PDF Export").
		$col_pdf  = __( 'PDF Export', 'dantian-policy-management' );
		$col_hub  = __( 'Document Hub', 'dantian-policy-management' );
		$col_docs = __( 'Docs Portal ([dpma_docs])', 'dantian-policy-management' );
		/* translators: 1: meta field name, 2: column name */
		$name_fmt = __( '%1$s: %2$s', 'dantian-policy-management' );

		echo '<div class="dpma-field-wrap dpma-meta-fields-wrap">';

		if ( $description ) {
			$this->render_field_description( $description, 'div', 'dpma-field-description dpma-u-mb-12' );
		}

		echo '<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Document meta field visibility', 'dantian-policy-management' ) . '">';
		// F-S4-08: what settings-fields.js announces when the role-select mutex
		// clears choices the admin did not touch.
		printf(
			'<table class="widefat dpma-meta-fields-table" data-announce-selected-all="%s" data-announce-selected-none="%s" data-announce-cleared-all="%s" data-announce-cleared-none="%s">',
			esc_attr__( 'All selected. The other choices were cleared.', 'dantian-policy-management' ),
			esc_attr__( 'None selected. The other choices were cleared.', 'dantian-policy-management' ),
			esc_attr__( 'All was cleared, so only the selected roles can see this field.', 'dantian-policy-management' ),
			esc_attr__( 'None was cleared, so the selected roles can see this field.', 'dantian-policy-management' )
		);
		echo '<thead>';
		echo '<tr>';
		echo '<th class="dpma-meta-col-field">' . esc_html__( 'Meta Field', 'dantian-policy-management' ) . '</th>';
		echo '<th class="dpma-meta-col-roles">' . esc_html__( 'Visible To (Roles)', 'dantian-policy-management' ) . '</th>';
		// no-js-exempt: select-all convenience over the named per-role checkboxes below, which each post on their own.
		echo '<th class="dpma-meta-col-toggle"><span class="dpma-col-title">' . esc_html( $col_pdf ) . '</span>'
			. '<label class="dpma-col-toggle-label" title="' . esc_attr__( 'Select / deselect all', 'dantian-policy-management' ) . '">'
			. '<input type="checkbox" class="dpma-col-toggle" data-col="pdf_export" aria-label="' . esc_attr__( 'Select all PDF Export', 'dantian-policy-management' ) . '"> <span>' . esc_html__( 'All', 'dantian-policy-management' ) . '</span></label></th>';
		// no-js-exempt: select-all convenience over the named per-role checkboxes below, which each post on their own.
		echo '<th class="dpma-meta-col-toggle"><span class="dpma-col-title">' . esc_html( $col_hub ) . '</span>'
			. '<label class="dpma-col-toggle-label" title="' . esc_attr__( 'Select / deselect all', 'dantian-policy-management' ) . '">'
			. '<input type="checkbox" class="dpma-col-toggle" data-col="knowledge_hub" aria-label="' . esc_attr__( 'Select all Document Hub', 'dantian-policy-management' ) . '"> <span>' . esc_html__( 'All', 'dantian-policy-management' ) . '</span></label></th>';
		// no-js-exempt: select-all convenience over the named per-role checkboxes below, which each post on their own.
		echo '<th class="dpma-meta-col-toggle"><span class="dpma-col-title">' . esc_html( $col_docs ) . '</span>'
			. '<label class="dpma-col-toggle-label" title="' . esc_attr__( 'Select / deselect all', 'dantian-policy-management' ) . '">'
			. '<input type="checkbox" class="dpma-col-toggle" data-col="document_hub" aria-label="' . esc_attr__( 'Select all Docs Portal', 'dantian-policy-management' ) . '"> <span>' . esc_html__( 'All', 'dantian-policy-management' ) . '</span></label></th>';
		echo '</tr>';
		echo '</thead>';
		echo '<tbody>';

		// Column keys against the labels the visitor reads: `knowledge_hub` is the
		// Document Hub column, `document_hub` is the Docs Portal column.
		foreach ( $choices as $field_key => $label ) {
			$field_config   = $config[ $field_key ] ?? array(
				'roles'         => array(),
				'pdf_export'    => false,
				'knowledge_hub' => true,
				'document_hub'  => false,
			);
			$roles         = $field_config['roles'] ?? array();
			$pdf_export    = ! empty( $field_config['pdf_export'] );
			$knowledge_hub = isset( $field_config['knowledge_hub'] ) ? (bool) $field_config['knowledge_hub'] : true;
			$document_hub  = ! empty( $field_config['document_hub'] );
			$has_all       = in_array( 'all', $roles, true );
			$has_none      = empty( $roles );

			$roles_name    = sprintf( '%s[%s][roles][]', esc_attr( $option ), esc_attr( $field_key ) );
			$pdf_name      = sprintf( '%s[%s][pdf_export]', esc_attr( $option ), esc_attr( $field_key ) );
			$hub_name      = sprintf( '%s[%s][knowledge_hub]', esc_attr( $option ), esc_attr( $field_key ) );
			$docs_hub_name = sprintf( '%s[%s][document_hub]', esc_attr( $option ), esc_attr( $field_key ) );
			$select_id     = sprintf( '%s-%s-roles', esc_attr( $option ), esc_attr( $field_key ) );

			echo '<tr>';

			// Meta field label.
			printf( '<td><label for="%s">%s</label></td>', esc_attr( $select_id ), esc_html( $label ) );

			// Roles multi-select.
			echo '<td>';
			printf(
				'<select name="%s" id="%s" multiple="multiple" size="4" class="dpma-meta-role-select dpma-u-w-full">',
				esc_attr( $roles_name ),
				esc_attr( $select_id )
			);
			printf(
				'<option value="none"%s>%s</option>',
				selected( $has_none, true, false ),
				esc_html__( '— None (hidden from all)', 'dantian-policy-management' )
			);
			printf(
				'<option value="all"%s>%s</option>',
				selected( $has_all, true, false ),
				esc_html__( '— All (including logged-out)', 'dantian-policy-management' )
			);
			foreach ( $all_roles as $role_slug => $role_data ) {
				$is_selected = ! $has_all && ! $has_none && in_array( $role_slug, $roles, true );
				printf(
					'<option value="%s"%s>%s</option>',
					esc_attr( $role_slug ),
					selected( $is_selected, true, false ),
					esc_html( translate_user_role( $role_data['name'] ) )
				);
			}
			echo '</select>';
			echo '</td>';

			// PDF export checkbox.
			echo '<td class="dpma-u-text-center">';
			printf( '<input type="hidden" name="%s" value="0">', esc_attr( $pdf_name ) );
			printf( '<input type="checkbox" class="dpma-col-cb" data-col="pdf_export" name="%s" aria-label="%s" value="1"%s>', esc_attr( $pdf_name ), esc_attr( sprintf( $name_fmt, $label, $col_pdf ) ), checked( $pdf_export, true, false ) );
			echo '</td>';

			// Document Hub checkbox.
			echo '<td class="dpma-u-text-center">';
			printf( '<input type="hidden" name="%s" value="0">', esc_attr( $hub_name ) );
			printf( '<input type="checkbox" class="dpma-col-cb" data-col="knowledge_hub" name="%s" aria-label="%s" value="1"%s>', esc_attr( $hub_name ), esc_attr( sprintf( $name_fmt, $label, $col_hub ) ), checked( $knowledge_hub, true, false ) );
			echo '</td>';

			// Docs Portal checkbox.
			echo '<td class="dpma-u-text-center">';
			printf( '<input type="hidden" name="%s" value="0">', esc_attr( $docs_hub_name ) );
			printf( '<input type="checkbox" class="dpma-col-cb" data-col="document_hub" name="%s" aria-label="%s" value="1"%s>', esc_attr( $docs_hub_name ), esc_attr( sprintf( $name_fmt, $label, $col_docs ) ), checked( $document_hub, true, false ) );
			echo '</td>';

			echo '</tr>';
		}

		echo '</tbody>';
		echo '</table>';
		echo '</div>';

		echo '<div class="dpma-field-hint dpma-u-mt-8">';
		echo esc_html__( 'Select "All" to show a field to everyone. Select specific roles to restrict visibility. Select "None" to hide from all users. Ctrl/Cmd+click to select multiple roles.', 'dantian-policy-management' );
		echo '</div>';

		echo '</div>';

		// Role-select mutex handled by assets/js/admin/settings-fields.js (F-3).
	}

	/**
	 * Render the version history details visibility field (change descriptions
	 * and staff names, on document pages and in PDFs).
	 *
	 * @param array $args Field arguments.
	 */
	public function render_changelog_desc_visibility_field( array $args ): void {
		$option      = $args['option'];
		$value       = get_option( $option, \Dpma\Document_Template::STAFF_DETAILS_VISIBILITY_DEFAULT );
		$description = $args['description'] ?? '';

		$options = array(
			'all'       => __( 'All document viewers (including public)', 'dantian-policy-management' ),
			'logged_in' => __( 'Logged-in users only (recommended)', 'dantian-policy-management' ),
			'editors'   => __( 'Editors and Administrators only', 'dantian-policy-management' ),
		);

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		printf( '<select id="%1$s" name="%1$s">', esc_attr( $option ) );
		foreach ( $options as $key => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $key ),
				selected( $value, $key, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '</div>';

		if ( $description ) {
			$this->render_field_description( $description, 'div', 'dpma-field-description' );
		}
		echo '</div>';
	}

	/**
	 * Render re-acknowledgement trigger level field
	 *
	 * @param array $args Field arguments.
	 */
	public function render_reack_trigger_level_field( array $args ): void {
		$option      = $args['option'];
		$value       = get_option( $option, 'major' );
		$description = $args['description'] ?? '';

		$options = array(
			'major' => __( 'Major changes only (recommended)', 'dantian-policy-management' ),
			'minor' => __( 'Minor and major changes', 'dantian-policy-management' ),
			'patch' => __( 'All changes (patch, minor, and major)', 'dantian-policy-management' ),
		);

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		printf( '<select id="%1$s" name="%1$s">', esc_attr( $option ) );
		foreach ( $options as $key => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $key ),
				selected( $value, $key, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '</div>';

		if ( $description ) {
			$this->render_field_description( $description, 'div', 'dpma-field-description' );
		}
		echo '</div>';
	}

	/**
	 * Render the default confidentiality level dropdown.
	 *
	 * Shown in Settings → Document Settings. Controls what confidentiality
	 * level the ZIP importer and the document metabox default to for newly
	 * created or imported documents.
	 *
	 * @param array $args Field arguments.
	 */
	public function render_default_confidentiality_field( array $args ): void {
		$option = $args['option'];
		$value  = (string) get_option( $option, 'restricted' );

		$levels = array(
			'public'       => __( 'Public', 'dantian-policy-management' ),
			'internal'     => __( 'Internal Use', 'dantian-policy-management' ),
			'restricted'   => __( 'Restricted (recommended)', 'dantian-policy-management' ),
			'confidential' => __( 'Confidential', 'dantian-policy-management' ),
		);

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';
		printf( '<select id="%1$s" name="%1$s">', esc_attr( $option ) );
		foreach ( $levels as $key => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $key ),
				selected( $value, $key, false ),
				esc_html( $label )
			);
		}
		echo '</select>';
		echo '</div>';

		$is_open     = in_array( $value, array( 'internal', 'public' ), true );
		$description = $is_open
			? __(
				'Warning: every newly imported or hand-created document becomes visible at this level immediately, without any per-document review. Manually mark Confidential or Restricted any document that must stay limited.',
				'dantian-policy-management'
			)
			: __(
				'Confidentiality level applied to every newly imported or hand-created document. Restricted and Confidential mark a document as sensitive: they limit who can view it, and the classification is stamped on its PDF exports.',
				'dantian-policy-management'
			);

		if ( $is_open ) {
			$this->render_field_description( $description, 'div', 'notice notice-warning inline dpma-field-description' );
		} else {
			$this->render_field_description( $description, 'div', 'dpma-field-description' );
		}

		echo '</div>';
	}

	/**
	 * Render reminder days field
	 *
	 * @param array $args Field arguments.
	 */
	public function render_reminder_days_field( array $args ): void {
		$option      = $args['option'];
		// No fallback argument: a second get_option() argument would override the
		// register_setting() default, and this renderer serves three reminder
		// options with different registered defaults (F-S9-01).
		$value       = get_option( $option );
		$description = $args['description'] ?? '';

		if ( is_array( $value ) ) {
			$value = implode( ', ', $value );
		}

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input">';

		printf(
			'<input type="text" id="%1$s" name="%1$s" value="%2$s" class="regular-text" autocomplete="off">',
			esc_attr( $option ),
			esc_attr( $value )
		);

		echo '</div>';

		if ( $description ) {
			$this->render_field_description( $description, 'div', 'dpma-field-description' );
		}
		echo '</div>';
	}

	/**
	 * Render a field's helper-text description.
	 *
	 * Single chokepoint for every render_*_field() callback in this trait, so
	 * settings copy renders consistently (RF-11). Short or single-sentence
	 * descriptions are emitted unchanged. A genuinely long, multi-sentence
	 * description keeps its first sentence inline and moves the remainder
	 * into a <details> disclosure, so the field list doesn't read as a wall
	 * of equal-weight italic rationale.
	 *
	 * The description is only folded at a real sentence end (see below).
	 *
	 * The text is plain and escaped with esc_html().
	 *
	 * @param string $description Description text as passed by the caller (already translated where applicable).
	 * @param string $tag         Wrapping element name: 'div' or 'p'.
	 * @param string $class_name  CSS class(es) for the wrapping element.
	 */
	private function render_field_description( string $description, string $tag = 'div', string $class_name = 'dpma-field-description' ): void {
		if ( '' === $description ) {
			return;
		}

		// F-S9-04: the wrapper is an element name, not an attribute value. Allow-list
		// it (every caller passes 'div' or 'p') and escape it with the element-name
		// escaper instead of esc_attr().
		$tag = in_array( $tag, array( 'div', 'p' ), true ) ? $tag : 'div';

		// FREE-L10: a sentence end is a full stop and whitespace followed by an
		// upper-case letter, and not the full stop of a common abbreviation
		// ("e.g.", "i.e.", "etc.", "vs.", "No.") or of a single-letter initial
		// ("z. B.", "p. ex."). Any locale's abbreviation therefore stays whole;
		// a description with no such boundary renders inline, unchanged.
		$boundary  = preg_match( '/(?<!\be\.g|\bi\.e|\betc|\bvs|\bNo|\b\p{L})\.\s+(?=\p{Lu})/u', $description, $found, PREG_OFFSET_CAPTURE );
		$first     = '';
		$remainder = '';
		if ( 1 === $boundary ) {
			$first     = substr( $description, 0, $found[0][1] + 1 );
			$remainder = ltrim( substr( $description, $found[0][1] + strlen( $found[0][0] ) ) );
		}

		// Conservative split: only collapse into a <details> disclosure when the
		// description is genuinely multi-sentence (a remainder follows the first
		// sentence end) AND long enough that a summary is worth the click.
		// Otherwise render the description inline, unchanged.
		if ( 1 !== $boundary || strlen( $description ) <= 140 || '' === $remainder ) {
			printf( '<%1$s class="%2$s">%3$s</%1$s>', tag_escape( $tag ), esc_attr( $class_name ), esc_html( $description ) );
			return;
		}

		// P-L4: every disclosure's visible summary reads "More detail", so a
		// screen-reader user tabbing the page hears it identically N times with
		// nothing to tell the fields apart. Give each summary a distinguishing
		// accessible name derived from this field's own first sentence (unique
		// per field) via aria-label, keeping the compact visible text. No
		// per-caller change needed — this is the single chokepoint.
		$summary_aria = sprintf(
			/* translators: %s: the field's description lead sentence, used to distinguish this disclosure. */
			__( 'More detail: %s', 'dantian-policy-management' ),
			wp_strip_all_tags( $first )
		);

		// A wrapper carrying a <details> disclosure must be a <div>, not a <p>:
		// <details> is flow content and cannot be a child of <p> (phrasing only),
		// so a <p> wrapper auto-closes and breaks the disclosure. The visual
		// styling comes from the class, which reads identically on a div.
		printf(
			'<div class="%1$s">%2$s <details class="dpma-field-description__more"><summary aria-label="%5$s">%3$s</summary>%4$s</details></div>',
			esc_attr( $class_name ),
			esc_html( $first ),
			esc_html__( 'More detail', 'dantian-policy-management' ),
			esc_html( $remainder ),
			esc_attr( $summary_aria )
		);
	}
} // end trait Settings_Generic_Fields_Trait
