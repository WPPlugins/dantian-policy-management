<?php
/**
 * File Import (G24 Tier 1) admin tab template.
 *
 * Provided by {@see \Dpma\File_Import::maybe_render_tab()}. The caller injects:
 *
 * @var array<string, mixed>|false $preview   Pending preview state, or false when none.
 * @var array<string, mixed>|false $results   Last commit result set, or false.
 * @var string                     $status    One-shot notice state derived server-side (never from the URL): '', 'error' or 'cancelled'.
 * @var string                     $error_msg Pending error text stored server-side for this user ('' when none); shown when $status === 'error'.
 * @var array{files: int, file_bytes: int, total_bytes: int} $import_limits The importer's enforced limits (filtered file count, per-file bytes, total extracted bytes).
 *
 * @package Dpma\Admin
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Variables are in include scope, not global scope.

$max_upload_label  = size_format( wp_max_upload_size() );

// F4-16 — name the confidentiality level the importer ACTUALLY applies.
// The copy below used to say "Internal" in two places while
// File_Import::commit() writes get_option( 'dpma_default_confidentiality_level',
// 'restricted' ) — so on a default install it understated the protection
// (really Restricted), and on a site whose operator had set the default to
// Public it OVERSTATED it, telling the admin their fresh imports were
// Internal when they were world-readable. Confidentiality is not cosmetic
// here: it decides who can read an imported document.
$dpma_default_conf_labels = array(
	''             => __( 'Unclassified', 'dantian-policy-management' ),
	'public'       => __( 'Public', 'dantian-policy-management' ),
	'internal'     => __( 'Internal Use', 'dantian-policy-management' ),
	'confidential' => __( 'Confidential', 'dantian-policy-management' ),
	'restricted'   => __( 'Restricted', 'dantian-policy-management' ),
);
$dpma_default_conf_key    = (string) get_option( 'dpma_default_confidentiality_level', 'restricted' );
$dpma_default_conf_label  = $dpma_default_conf_labels[ $dpma_default_conf_key ] ?? $dpma_default_conf_key;

/**
 * Confidence badge helper — outputs an inline coloured badge.
 *
 * @param string $confidence One of: good | ok | low | fallback
 */
$confidence_badge = static function ( string $confidence ): void {
	$map = array(
		'good'     => array( 'dpma-confidence-badge--good', __( 'Good', 'dantian-policy-management' ) ),
		'ok'       => array( 'dpma-confidence-badge--ok', __( 'OK', 'dantian-policy-management' ) ),
		'low'      => array( 'dpma-confidence-badge--low', __( 'Low', 'dantian-policy-management' ) ),
		'fallback' => array( 'dpma-confidence-badge--low', __( 'No text', 'dantian-policy-management' ) ),
	);
	$modifier = $map[ $confidence ][0] ?? 'dpma-confidence-badge--neutral';
	$label    = $map[ $confidence ][1] ?? $confidence;
	printf(
		'<span class="dpma-confidence-badge %s">%s</span>',
		esc_attr( $modifier ),
		esc_html( $label )
	);
};
?>
<h2><?php esc_html_e( 'File Import — ZIP of Documents', 'dantian-policy-management' ); ?></h2>
<p class="description">
	<?php esc_html_e( 'Upload a ZIP archive containing Word (.docx), PDF, plain text (.txt) or Markdown (.md) files. Each file becomes a draft document with content extracted in-place — no external services required. Review the preview before any drafts are created.', 'dantian-policy-management' ); ?>
</p>

<?php if ( 'error' === $status && '' !== $error_msg ) : ?>
	<div class="notice notice-error inline dpma-u-my-12">
		<p><?php echo esc_html( $error_msg ); ?></p>
	</div>
<?php elseif ( 'cancelled' === $status ) : ?>
	<div class="notice notice-info inline dpma-u-my-12">
		<p><?php esc_html_e( 'Import cancelled. Temporary files removed.', 'dantian-policy-management' ); ?></p>
	</div>
<?php endif; ?>

<?php if ( is_array( $results ) && ! empty( $results['rows'] ) ) : ?>
	<?php
	$created       = isset( $results['created_count'] ) ? (int) $results['created_count'] : 0;
	$import_errors = isset( $results['error_count'] ) ? (int) $results['error_count'] : 0;
	$total   = isset( $results['total'] ) ? (int) $results['total'] : 0;
	$session = isset( $results['session_id'] ) ? (string) $results['session_id'] : '';
	$cpt     = \Dpma\Content_Keys::document();
	$drafts_url = add_query_arg(
		array(
			'post_type'   => $cpt,
			'post_status' => 'draft',
		),
		admin_url( 'edit.php' )
	);
	?>
	<div class="notice <?php echo esc_attr( 0 === $import_errors ? 'notice-success' : 'notice-warning' ); ?> inline dpma-notice-inline-gap">
		<p>
			<?php
			// Each count carries its own plural form; the phrases are joined by one translatable pattern.
			$dpma_drafts_phrase = sprintf(
				/* translators: %s: number of drafts created */
				_n( '%s draft created', '%s drafts created', $created, 'dantian-policy-management' ),
				number_format_i18n( $created )
			);
			$dpma_errors_phrase = sprintf(
				/* translators: %s: number of files that failed to import */
				_n( '%s error', '%s errors', $import_errors, 'dantian-policy-management' ),
				number_format_i18n( $import_errors )
			);
			$dpma_files_phrase = sprintf(
				/* translators: %s: total number of files attempted */
				_n( 'out of %s file', 'out of %s files', $total, 'dantian-policy-management' ),
				number_format_i18n( $total )
			);
			printf(
				/* translators: 1: drafts-created phrase (e.g. "3 drafts created"), 2: errors phrase (e.g. "1 error"), 3: files phrase (e.g. "out of 4 files") */
				esc_html__( 'Import complete — %1$s, %2$s %3$s.', 'dantian-policy-management' ),
				esc_html( $dpma_drafts_phrase ),
				esc_html( $dpma_errors_phrase ),
				esc_html( $dpma_files_phrase )
			);
			?>
			&nbsp;
			<a href="<?php echo esc_url( $drafts_url ); ?>"><?php esc_html_e( 'Review imported drafts', 'dantian-policy-management' ); ?></a>
			<?php
			/**
			 * Fires after the import result's own links, inside the result notice.
			 *
			 * A render slot: an extension may print further actions for the
			 * finished import (escaped by the callback).
			 *
			 * @since 1.0.0
			 *
			 * @param string $session Import session ID ('' when unknown).
			 */
			do_action( 'dpma_file_import_result_actions', $session );
			?>
			<?php if ( '' !== $session ) : ?>
				<br><small><?php echo esc_html( sprintf( /* translators: %s: import session id */ __( 'Session id: %s', 'dantian-policy-management' ), $session ) ); ?></small>
			<?php endif; ?>
		</p>
	</div>

	<div class="notice notice-warning inline dpma-u-my-12">
		<p>
			<strong><?php esc_html_e( 'Every imported draft requires human review before publication.', 'dantian-policy-management' ); ?></strong>
			<?php
			printf(
				/* translators: %s: the configured default confidentiality level, e.g. "Restricted" */
				esc_html__( 'Automated extraction is best-effort: heading hierarchy, lists, governance metadata (owner, audience, framework, effective date) and the accuracy of extracted body text must be verified by a person before the document goes live. Drafts take your configured default confidentiality (%s) and remain unpublished until you act on them.', 'dantian-policy-management' ),
				esc_html( $dpma_default_conf_label )
			);
			?>
		</p>
	</div>

	<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Import results', 'dantian-policy-management' ); ?>">
	<table class="widefat striped dpma-u-mt-8">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Filename', 'dantian-policy-management' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Status', 'dantian-policy-management' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Note', 'dantian-policy-management' ); ?></th>
			</tr>
		</thead>
		<tbody>
		<?php
		// Row statuses are internal keys; show a translated label, never the key.
		$dpma_row_status_labels = array(
			'created' => __( 'Created', 'dantian-policy-management' ),
			'error'   => __( 'Error', 'dantian-policy-management' ),
		);
		?>
		<?php foreach ( $results['rows'] as $row ) : ?>
			<?php
			$row_status = isset( $row['status'] ) ? (string) $row['status'] : '';
			$row_class  = 'created' === $row_status ? 'dpma-row-ok' : 'dpma-row-err';
			$row_post_id = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
			// The draft may have been deleted since the import, or may not be editable by this user: get_edit_post_link() then returns null.
			$row_edit_url = 'created' === $row_status && $row_post_id > 0 ? get_edit_post_link( $row_post_id ) : null;
			?>
			<tr class="<?php echo esc_attr( $row_class ); ?>">
				<td><?php echo esc_html( (string) ( $row['name'] ?? '' ) ); ?></td>
				<td>
					<?php if ( is_string( $row_edit_url ) && '' !== $row_edit_url ) : ?>
						<a href="<?php echo esc_url( $row_edit_url ); ?>"><?php esc_html_e( 'Created', 'dantian-policy-management' ); ?></a>
					<?php else : ?>
						<?php echo esc_html( $dpma_row_status_labels[ $row_status ] ?? $row_status ); ?>
					<?php endif; ?>
				</td>
				<td><?php echo esc_html( (string) ( $row['note'] ?? '' ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
	<hr class="dpma-u-my-24">
<?php endif; ?>

<?php if ( is_array( $preview ) && ! empty( $preview['files'] ) ) : ?>
	<?php
	$archive_name = isset( $preview['archive_name'] ) ? (string) $preview['archive_name'] : '';
	$truncated    = ! empty( $preview['truncated'] );
	$skipped      = isset( $preview['skipped'] ) && is_array( $preview['skipped'] ) ? $preview['skipped'] : array();
	$skipped_more = isset( $preview['skipped_more'] ) ? max( 0, (int) $preview['skipped_more'] ) : 0;
	$skipped_all  = count( $skipped ) + $skipped_more;
	$file_count   = count( (array) $preview['files'] );
	$total_words  = 0;
	foreach ( (array) $preview['files'] as $f ) {
		$total_words += isset( $f['words'] ) ? (int) $f['words'] : 0;
	}
	?>

	<h3><?php esc_html_e( 'Preview — review before importing', 'dantian-policy-management' ); ?></h3>
	<p>
		<?php
		$dpma_files_ready_phrase = sprintf(
			/* translators: %s: number of files ready to import */
			_n( '%s file ready to import', '%s files ready to import', $file_count, 'dantian-policy-management' ),
			number_format_i18n( $file_count )
		);
		$dpma_words_phrase = sprintf(
			/* translators: %s: total number of words extracted */
			_n( '%s word extracted', '%s words extracted', $total_words, 'dantian-policy-management' ),
			number_format_i18n( $total_words )
		);
		printf(
			/* translators: 1: ZIP filename, 2: files phrase (e.g. "3 files ready to import"), 3: words phrase (e.g. "1,200 words extracted") */
			esc_html__( 'Archive %1$s — %2$s, %3$s.', 'dantian-policy-management' ),
			esc_html( $archive_name ),
			esc_html( $dpma_files_ready_phrase ),
			esc_html( $dpma_words_phrase )
		);
		?>
	</p>

	<?php if ( $truncated ) : ?>
		<?php // F-S26-02 — the analysis stopped at the file cap; saying so keeps the partial table from reading as the whole archive. ?>
		<div class="notice notice-warning inline dpma-u-my-12">
			<p>
				<?php
				printf(
					/* translators: %s: the most files one import analyses */
					esc_html( _n( 'This archive holds more files than one import can take (the limit is %s file). The rest were not analysed and will not be imported. Split the archive and import the remainder separately.', 'This archive holds more files than one import can take (the limit is %s files). The rest were not analysed and will not be imported. Split the archive and import the remainder separately.', (int) $import_limits['files'], 'dantian-policy-management' ) ),
					esc_html( number_format_i18n( (int) $import_limits['files'] ) )
				);
				?>
			</p>
		</div>
	<?php endif; ?>

	<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Preview — review before importing', 'dantian-policy-management' ); ?>">
	<table class="widefat striped dpma-u-mt-8">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Filename', 'dantian-policy-management' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Type', 'dantian-policy-management' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Detected', 'dantian-policy-management' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Words', 'dantian-policy-management' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Confidence', 'dantian-policy-management' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Note', 'dantian-policy-management' ); ?></th>
			</tr>
		</thead>
		<tbody>
		<?php
		$file_import = \Dpma\File_Import::instance();
		foreach ( (array) $preview['files'] as $row ) :
			$method     = isset( $row['method'] ) ? (string) $row['method'] : '';
			$confidence = isset( $row['confidence'] ) ? (string) $row['confidence'] : 'low';
			?>
			<tr>
				<td><?php echo esc_html( (string) ( $row['original'] ?? '' ) ); ?></td>
				<td><?php echo esc_html( strtoupper( (string) ( $row['ext'] ?? '' ) ) ); ?></td>
				<td><?php echo esc_html( $file_import->method_label( $method ) ); ?></td>
				<td><?php echo esc_html( number_format_i18n( (int) ( $row['words'] ?? 0 ) ) ); ?></td>
				<td><?php $confidence_badge( $confidence ); ?></td>
				<td><?php echo esc_html( (string) ( $row['note'] ?? '' ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>

	<?php if ( ! empty( $skipped ) ) : ?>
		<details class="dpma-u-mt-12">
			<summary><?php echo esc_html( sprintf( /* translators: %s: number of skipped entries */ _n( '%s entry skipped', '%s entries skipped', $skipped_all, 'dantian-policy-management' ), number_format_i18n( $skipped_all ) ) ); ?></summary>
			<ul class="dpma-disc-list">
				<?php foreach ( $skipped as $skip_entry ) : ?>
					<li><strong><?php echo esc_html( (string) ( $skip_entry['name'] ?? '' ) ); ?></strong> — <?php echo esc_html( (string) ( $skip_entry['reason'] ?? '' ) ); ?></li>
				<?php endforeach; ?>
				<?php if ( $skipped_more > 0 ) : ?>
					<li><?php echo esc_html( sprintf( /* translators: %s: number of skipped entries not listed */ _n( '%s more entry is not listed.', '%s more entries are not listed.', $skipped_more, 'dantian-policy-management' ), number_format_i18n( $skipped_more ) ) ); ?></li>
				<?php endif; ?>
			</ul>
		</details>
	<?php endif; ?>

	<div class="dpma-u-mt-16">
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-form-inline-block-gap" data-dpma-submit-once data-busy-label="<?php echo esc_attr__( 'Importing…', 'dantian-policy-management' ); ?>">
			<?php wp_nonce_field( 'dpma_file_import', '_dpma_import_commit_nonce' ); ?>
			<input type="hidden" name="action" value="dpma_file_import_commit" />
			<?php
			/**
			 * Fires inside the import commit form, before its submit button.
			 *
			 * A render slot: receives the preview's import session ID. Output
			 * must be escaped by the callback.
			 *
			 * @since 1.0.0
			 * @since 1.0.0 Receives the preview's import session ID.
			 *
			 * @param string $session_id The preview's import session ID.
			 */
			do_action( 'dpma_file_import_commit_form_fields', (string) ( $preview['session_id'] ?? '' ) );
			?>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Import as Drafts', 'dantian-policy-management' ); ?></button>
		</form>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-form-inline-block">
			<?php wp_nonce_field( 'dpma_file_import', '_dpma_import_cancel_nonce' ); ?>
			<input type="hidden" name="action" value="dpma_file_import_cancel" />
			<button type="submit" class="button"><?php esc_html_e( 'Cancel', 'dantian-policy-management' ); ?></button>
		</form>
	</div>

<?php else : ?>

	<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'dpma_file_import', '_dpma_file_import_upload_nonce' ); ?>
		<input type="hidden" name="action" value="dpma_file_import_preview" />

		<table class="form-table" role="presentation">
			<tbody>
				<tr>
					<th scope="row">
						<label for="dpma_file_import_zip"><?php esc_html_e( 'ZIP archive', 'dantian-policy-management' ); ?></label>
					</th>
					<td>
						<input type="file" id="dpma_file_import_zip" name="dpma_file_import_zip" accept=".zip,application/zip,application/x-zip-compressed" required />
						<p class="description">
							<?php
							printf(
								/* translators: %s: maximum upload size */
								esc_html__( 'Maximum upload size: %s.', 'dantian-policy-management' ),
								esc_html( $max_upload_label )
							);
							echo ' ';
							/* translators: 1: maximum number of files in the archive, 2: maximum size of one file, 3: maximum total size of all files once extracted */
							$contents_copy = _n( 'Allowed contents: .pdf, .docx, .txt, .md (up to %1$s file, %2$s each, %3$s in total once extracted).', 'Allowed contents: .pdf, .docx, .txt, .md (up to %1$s files, %2$s each, %3$s in total once extracted).', $import_limits['files'], 'dantian-policy-management' );
							printf(
								esc_html( $contents_copy ),
								esc_html( number_format_i18n( $import_limits['files'] ) ),
								esc_html( (string) size_format( $import_limits['file_bytes'] ) ),
								esc_html( (string) size_format( $import_limits['total_bytes'] ) )
							);
							?>
						</p>
					</td>
				</tr>
			</tbody>
		</table>

		<p>
			<button type="submit" class="button button-primary"><?php esc_html_e( 'Analyse ZIP', 'dantian-policy-management' ); ?></button>
		</p>
		<p class="description">
			<?php esc_html_e( 'No documents are created at this step. The archive is analysed in the background, with a progress page that moves on to the preview of every file detected before any drafts are inserted.', 'dantian-policy-management' ); ?>
		</p>
	</form>

	<h3 class="dpma-u-mt-32"><?php esc_html_e( 'How it works', 'dantian-policy-management' ); ?></h3>
	<ol class="dpma-u-ms-24">
		<li><?php esc_html_e( 'Drag your existing policies into a folder and zip it.', 'dantian-policy-management' ); ?></li>
		<li><?php esc_html_e( 'Upload the ZIP — every file is extracted into a sandbox and analysed in the background.', 'dantian-policy-management' ); ?></li>
		<li>
		<?php
		printf(
			/* translators: %s: the configured default confidentiality level, e.g. "Restricted" */
			esc_html__( 'Review the preview, then commit. Each file becomes a draft document at your configured default confidentiality (%s).', 'dantian-policy-management' ),
			esc_html( $dpma_default_conf_label )
		);
		?>
		</li>
		<li><?php esc_html_e( 'Open Documents → Drafts to set governance fields (owner, audience).', 'dantian-policy-management' ); ?></li>
	</ol>

<?php endif; ?>

<?php
// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- End of the include-scope variable block opened at the top of this template.
