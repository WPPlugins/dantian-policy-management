<?php
/**
 * Settings — regulatory framework import/export handlers.
 *
 * Extracted from class-settings.php as part of S2-4.
 *
 * @package Dpma\Admin
 */

namespace Dpma\Admin;

use Dpma\Content_Keys;
use Dpma\Redirect_Notice;
use Dpma\Refusal;

defined( 'ABSPATH' ) || exit;

// Every state-changing import/export handler in this trait calls
// check_admin_referer() + current_user_can( 'manage_options' ) at its top before
// reading $_FILES / $_POST. The outcome of an import reaches the Tools screen as
// server state (Redirect_Notice), not as a query flag.
trait Settings_Framework_Trait {

	/**
	 * Render Regulatory Framework taxonomy import section on the Tools page.
	 */
	public function render_framework_import_section(): void {
		$taxonomy = Content_Keys::regulatory_framework();
		?>
		<h2 class="dpma-u-mt-0"><?php esc_html_e( 'Framework Taxonomy', 'dantian-policy-management' ); ?></h2>
		<p class="dpma-section-description"><?php esc_html_e( 'Use this section to create or update your framework taxonomy in bulk. Download the template, complete hierarchy levels, then import the CSV.', 'dantian-policy-management' ); ?></p>

		<?php
		// The import result is read once, then discarded.
		$taxonomy_report = self::take_framework_outcome( 'framework_import' );
		$import_result   = $taxonomy_report['status'];
		?>
		<?php if ( 'success' === $import_result ) : ?>
			<div class="notice notice-success inline dpma-u-flush-mb-12">
				<p>
					<?php
					if ( isset( $taxonomy_report['created'] ) ) {
						printf(
							/* translators: %s: number of framework terms created */
							esc_html( _n( 'Framework taxonomy imported: %s term created.', 'Framework taxonomy imported: %s terms created.', (int) $taxonomy_report['created'], 'dantian-policy-management' ) ),
							esc_html( number_format_i18n( (int) $taxonomy_report['created'] ) )
						);
					} else {
						esc_html_e( 'Framework taxonomy imported successfully.', 'dantian-policy-management' );
					}
					?>
				</p>
			</div>
		<?php elseif ( 'partial' === $import_result ) : ?>
			<div class="notice notice-warning inline dpma-u-flush-mb-12">
				<p>
					<?php
					if ( isset( $taxonomy_report['created'], $taxonomy_report['skipped'] ) ) {
						// One sentence per count, so each takes its own plural form.
						echo esc_html(
							implode(
								' ',
								array(
									sprintf(
										/* translators: %s: number of framework terms created */
										_n( 'Framework taxonomy partly imported: %s term created.', 'Framework taxonomy partly imported: %s terms created.', (int) $taxonomy_report['created'], 'dantian-policy-management' ),
										number_format_i18n( (int) $taxonomy_report['created'] )
									),
									sprintf(
										/* translators: %s: number of CSV rows that stopped early because a term could not be created */
										_n( '%s row stopped early because a term could not be created.', '%s rows stopped early because a term could not be created.', (int) $taxonomy_report['skipped'], 'dantian-policy-management' ),
										number_format_i18n( (int) $taxonomy_report['skipped'] )
									),
									__( 'Check those rows and import again; existing terms are reused.', 'dantian-policy-management' ),
								)
							)
						);
					} else {
						esc_html_e( 'Framework taxonomy partly imported: some rows stopped early because a term could not be created. Check the CSV and import again; existing terms are reused.', 'dantian-policy-management' );
					}
					?>
				</p>
			</div>
		<?php elseif ( 'error' === $import_result ) : ?>
			<div class="notice notice-error inline dpma-u-flush-mb-12">
				<p><?php esc_html_e( 'Framework taxonomy import failed. Check the CSV format and try again.', 'dantian-policy-management' ); ?></p>
			</div>
		<?php elseif ( 'disabled' === $import_result ) : ?>
			<div class="notice notice-warning inline dpma-u-flush-mb-12">
				<p><?php esc_html_e( 'Enable Regulatory Frameworks in Features before importing taxonomy data.', 'dantian-policy-management' ); ?></p>
			</div>
		<?php endif; ?>

		<div class="dpma-tool-panel">
			<div class="dpma-tool-columns">
				<div class="dpma-tool-column">
					<h3 class="dpma-u-mt-0"><?php esc_html_e( 'Step 1: Download CSV Template', 'dantian-policy-management' ); ?></h3>
					<p class="description">
						<?php
						printf(
							/* translators: %s: taxonomy slug */
							esc_html__( 'Template columns: level_1 to level_5. Each row creates a hierarchy path in taxonomy "%s".', 'dantian-policy-management' ),
							esc_html( $taxonomy )
						);
						?>
					</p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-form-top-gap">
						<?php wp_nonce_field( 'dpma_export_framework_template', 'dpma_fw_export_template_nonce' ); ?>
						<input type="hidden" name="action" value="dpma_export_framework_template">
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Download Template', 'dantian-policy-management' ); ?></button>
					</form>
				</div>

				<div class="dpma-tool-column">
					<h3 class="dpma-u-mt-0"><?php esc_html_e( 'Step 2: Upload Completed CSV', 'dantian-policy-management' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Upload a CSV using level_1..level_5 headers. Existing terms are reused; missing terms are created.', 'dantian-policy-management' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="dpma-form-top-gap">
						<?php wp_nonce_field( 'dpma_import_framework_taxonomy', 'dpma_fw_import_taxonomy_nonce' ); ?>
						<input type="hidden" name="action" value="dpma_import_framework_taxonomy">
						<label for="dpma-framework-import-file"><?php esc_html_e( 'Completed framework CSV', 'dantian-policy-management' ); ?></label><br>
						<input type="file" id="dpma-framework-import-file" name="dpma_framework_import_file" accept=".csv,text/csv" required class="dpma-u-mb-8">
						<br>
						<button type="submit" class="button button-secondary" data-dpma-confirm="true" <?php $this->render_confirm_label_attributes(); ?> data-dpma-confirm-message="<?php echo esc_attr( __( 'This will create missing framework terms from your CSV. Continue?', 'dantian-policy-management' ) ); ?>">
							<?php esc_html_e( 'Import Frameworks', 'dantian-policy-management' ); ?>
						</button>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Render document-to-framework assignment import/export section.
	 */
	public function render_framework_assignment_section(): void {
		?>
		<h2 class="dpma-u-mt-32"><?php esc_html_e( 'Document Framework Assignments', 'dantian-policy-management' ); ?></h2>
		<p class="dpma-section-description"><?php esc_html_e( 'Export current document-framework assignments, update the CSV offline, and import it back by post ID. Only framework term assignments are changed.', 'dantian-policy-management' ); ?></p>
		<p class="description dpma-u-flush-mb-12"><?php esc_html_e( 'Recommended flow: export current assignments, optionally export framework paths or use the blank template, then import your updated assignment file.', 'dantian-policy-management' ); ?></p>

		<?php
		// The import result is read once, then discarded.
		$import_report = self::take_framework_outcome( 'framework_assign_import' );
		$import_result = $import_report['status'];
		?>
		<?php if ( 'success' === $import_result ) : ?>
			<div class="notice notice-success inline dpma-u-flush-mb-12">
				<p>
					<?php
					if ( isset( $import_report['updated'] ) ) {
						printf(
							/* translators: %s: number of documents whose framework assignments were updated */
							esc_html( _n( 'Framework assignments imported: %s document updated.', 'Framework assignments imported: %s documents updated.', (int) $import_report['updated'], 'dantian-policy-management' ) ),
							esc_html( number_format_i18n( (int) $import_report['updated'] ) )
						);
					} else {
						esc_html_e( 'Framework assignments imported successfully.', 'dantian-policy-management' );
					}
					if ( ! empty( $import_report['unchanged'] ) ) {
						echo ' ';
						printf(
							/* translators: %s: number of documents that already held the listed framework assignments */
							esc_html( _n( '%s document already had these assignments and was left as it was.', '%s documents already had these assignments and were left as they were.', (int) $import_report['unchanged'], 'dantian-policy-management' ) ),
							esc_html( number_format_i18n( (int) $import_report['unchanged'] ) )
						);
					}
					?>
				</p>
			</div>
		<?php elseif ( 'partial' === $import_result ) : ?>
			<div class="notice notice-warning inline dpma-u-flush-mb-12">
				<p>
					<?php
					if ( isset( $import_report['updated'], $import_report['skipped'] ) ) {
						// One sentence per count, so each takes its own plural form.
						$unresolved_count = (int) ( $import_report['unresolved_count'] ?? 0 );
						$sentences        = array(
							sprintf(
								/* translators: %s: number of documents whose framework assignments were updated */
								_n( '%s document updated.', '%s documents updated.', (int) $import_report['updated'], 'dantian-policy-management' ),
								number_format_i18n( (int) $import_report['updated'] )
							),
						);
						if ( ! empty( $import_report['unchanged'] ) ) {
							$sentences[] = sprintf(
								/* translators: %s: number of documents that already held the listed framework assignments */
								_n( '%s document already had these assignments and was left as it was.', '%s documents already had these assignments and were left as they were.', (int) $import_report['unchanged'], 'dantian-policy-management' ),
								number_format_i18n( (int) $import_report['unchanged'] )
							);
						}
						$sentences[] = sprintf(
							/* translators: %s: number of documents skipped because a framework path was not found */
							_n( '%s document skipped.', '%s documents skipped.', (int) $import_report['skipped'], 'dantian-policy-management' ),
							number_format_i18n( (int) $import_report['skipped'] )
						);
						if ( $unresolved_count > 0 ) {
							$sentences[] = sprintf(
								/* translators: %s: number of framework paths in the file that do not exist */
								_n( '%s framework path was not found.', '%s framework paths were not found.', $unresolved_count, 'dantian-policy-management' ),
								number_format_i18n( $unresolved_count )
							);
						}
						$sentences[] = __( 'Their existing assignments were left unchanged.', 'dantian-policy-management' );
						echo esc_html( implode( ' ', $sentences ) );
					} else {
						esc_html_e( 'Some documents were skipped because a framework path was not found; their existing assignments were left unchanged.', 'dantian-policy-management' );
					}
					?>
				</p>
				<?php if ( ! empty( $import_report['unresolved'] ) ) : ?>
					<ul class="dpma-u-flush-mb-12">
						<?php foreach ( (array) $import_report['unresolved'] as $unresolved ) : ?>
							<li>
								<?php
								printf(
									/* translators: 1: document (post) ID, 2: the framework path that was not found */
									esc_html__( 'Document %1$s: %2$s', 'dantian-policy-management' ),
									esc_html( (string) ( $unresolved['post_id'] ?? '' ) ),
									esc_html( (string) ( $unresolved['path'] ?? '' ) )
								);
								?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		<?php elseif ( 'error' === $import_result ) : ?>
			<div class="notice notice-error inline dpma-u-flush-mb-12">
				<p><?php esc_html_e( 'Framework assignment import failed. Check the CSV format and try again.', 'dantian-policy-management' ); ?></p>
			</div>
		<?php elseif ( 'unconfirmed' === $import_result ) : ?>
			<div class="notice notice-error inline dpma-u-flush-mb-12">
				<p><?php esc_html_e( 'Tick the confirmation box to import assignments. Nothing was changed.', 'dantian-policy-management' ); ?></p>
			</div>
		<?php elseif ( 'disabled' === $import_result ) : ?>
			<div class="notice notice-warning inline dpma-u-flush-mb-12">
				<p><?php esc_html_e( 'Enable Regulatory Frameworks in Features before importing assignments.', 'dantian-policy-management' ); ?></p>
			</div>
		<?php endif; ?>

		<div class="dpma-tool-panel">
			<div class="dpma-tool-columns">
				<div class="dpma-tool-column">
					<h3 class="dpma-u-mt-0"><?php esc_html_e( 'Step 1: Export Current Assignments', 'dantian-policy-management' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Downloads all documents with post ID, title, and framework path list.', 'dantian-policy-management' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-form-top-gap">
						<?php wp_nonce_field( 'dpma_export_framework_assignments', 'dpma_fw_export_assignments_nonce' ); ?>
						<input type="hidden" name="action" value="dpma_export_framework_assignments">
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Export Assignments CSV', 'dantian-policy-management' ); ?></button>
					</form>
				</div>

				<div class="dpma-tool-column">
					<h3 class="dpma-u-mt-0"><?php esc_html_e( 'Step 2 (Optional): Export Existing Framework Paths', 'dantian-policy-management' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Downloads all framework hierarchy paths from the site in a single framework_paths column for reuse in assignment uploads.', 'dantian-policy-management' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-form-top-gap">
						<?php wp_nonce_field( 'dpma_export_framework_paths', 'dpma_fw_export_paths_nonce' ); ?>
						<input type="hidden" name="action" value="dpma_export_framework_paths">
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Export Framework Paths CSV', 'dantian-policy-management' ); ?></button>
					</form>
				</div>

				<div class="dpma-tool-column">
					<h3 class="dpma-u-mt-0"><?php esc_html_e( 'Step 3 (Optional): Download Blank Template', 'dantian-policy-management' ); ?></h3>
					<p class="description"><?php esc_html_e( 'Use this if your source list already has post IDs and framework paths.', 'dantian-policy-management' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-form-top-gap">
						<?php wp_nonce_field( 'dpma_export_framework_assignment_template', 'dpma_fw_assignment_template_nonce' ); ?>
						<input type="hidden" name="action" value="dpma_export_framework_assignment_template">
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Download Assignment Template', 'dantian-policy-management' ); ?></button>
					</form>
				</div>

				<div class="dpma-tool-column">
					<h3 class="dpma-u-mt-0"><?php esc_html_e( 'Step 4: Import Updated Assignments', 'dantian-policy-management' ); ?></h3>
					<p class="description"><?php esc_html_e( 'CSV headers required: post_id, framework_paths. Use " > " for hierarchy and " | " between multiple frameworks.', 'dantian-policy-management' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="dpma-form-top-gap">
						<?php wp_nonce_field( 'dpma_import_framework_assignments', 'dpma_fw_import_assignments_nonce' ); ?>
						<input type="hidden" name="action" value="dpma_import_framework_assignments">
						<label for="dpma-framework-assignment-file"><?php esc_html_e( 'Completed assignments CSV', 'dantian-policy-management' ); ?></label><br>
						<input type="file" id="dpma-framework-assignment-file" name="dpma_framework_assignment_file" accept=".csv,text/csv" required class="dpma-u-mb-8">
						<br>
						<label class="dpma-purge-confirm"><input type="checkbox" name="dpma_fw_assign_confirm" value="1" required> <?php esc_html_e( 'I understand this replaces the framework assignments of every document listed in the file.', 'dantian-policy-management' ); ?></label>
						<br>
						<button type="submit" class="button button-secondary" data-dpma-confirm="true" <?php $this->render_confirm_label_attributes(); ?> data-dpma-confirm-message="<?php echo esc_attr( __( 'This will overwrite framework assignments for listed post IDs only. Continue?', 'dantian-policy-management' ) ); ?>">
							<?php esc_html_e( 'Import Assignments', 'dantian-policy-management' ); ?>
						</button>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Export current document -> framework assignments as CSV.
	 */
	public function handle_export_framework_assignments(): void {
		check_admin_referer( 'dpma_export_framework_assignments', 'dpma_fw_export_assignments_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		$taxonomy = Content_Keys::regulatory_framework();
		$cpt      = Content_Keys::document();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="dpma-framework-assignments-' . gmdate( 'Y-m-d' ) . '.csv"' );

		// `php://output` is the HTTP response stream. SplFileObject::fputcsv() (via
		// CSV_Safe) streams the rows to it; the object closes it when released.
		$output = new \SplFileObject( 'php://output', 'w' );

		$this->write_framework_assignments_csv( $output, (string) $taxonomy, (string) $cpt );

		$output = null; // Closes the response stream.
		exit;
	}

	/**
	 * Stream the document -> framework assignments CSV to $output.
	 *
	 * Split from the HTTP handler so the cost of the walk can be tested without
	 * the response headers and exit.
	 *
	 * @param \SplFileObject $output   Open output stream.
	 * @param string         $taxonomy Framework taxonomy slug.
	 * @param string         $cpt      Document post type.
	 */
	private function write_framework_assignments_csv( $output, string $taxonomy, string $cpt ): void {
		\Dpma\CSV_Safe::write_literal_row( $output, array( 'post_id', 'post_title', 'framework_paths' ) );

		// The whole hierarchy once (get_terms primes the term objects), so each
		// term's ancestor path is built in memory rather than by get_term() per
		// term and ancestor.
		$term_map = taxonomy_exists( $taxonomy ) ? $this->get_framework_term_map( $taxonomy ) : array();

		// PERF PHP-18 / F-S23-03: the export is complete (a cap would silently
		// truncate it), so it is listed as bare IDs once, ordered, and written in
		// bounded batches. Paging the listing with OFFSET made every batch re-walk
		// all the rows before it; the IDs are the only thing held for the whole
		// export, and the post objects and term relationships are primed per batch
		// and evicted once the batch is written.
		$document_ids = get_posts(
			array(
				'post_type'              => $cpt,
				'dpma_apply_visibility'  => false, // Admin export: the framework-assignment CSV covers every document.
				'post_status'            => array( 'publish', 'draft', 'pending', 'future', 'private' ),
				'posts_per_page'         => -1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		// update_object_term_cache() fills the relationship cache of every taxonomy
		// the document type has, so each of them is evicted with the batch.
		$relationship_groups = array();
		foreach ( array_unique( array_merge( array( $taxonomy ), get_object_taxonomies( $cpt ) ) ) as $cached_taxonomy ) {
			$relationship_groups[] = $cached_taxonomy . '_relationships';
		}

		foreach ( array_chunk( $document_ids, 200 ) as $documents ) {
			// fields => ids returns bare IDs and primes nothing, so the per-document
			// get_post_field() / get_the_terms() below would each cost a query.
			// Prime the batch's post objects and object-term relationships once.
			_prime_post_caches( $documents, false, false );
			update_object_term_cache( $documents, $cpt );

			foreach ( $documents as $post_id ) {
				$paths = array();

				if ( array() !== $term_map ) {
					$terms = get_the_terms( $post_id, $taxonomy );
					if ( ! is_wp_error( $terms ) && is_array( $terms ) ) {
						foreach ( $terms as $term ) {
							$paths[] = $this->get_framework_term_path_from_map( (int) $term->term_id, $term_map );
						}
					}
				}

				sort( $paths );
				// Neutralise spreadsheet formula injection — titles and term-path
				// labels are author-controlled and reach this CSV (M-2). The title is
				// the stored one: an export is data, not get_the_title()'s display
				// output (texturized, entity-encoded, "Private:" prefix).
				\Dpma\CSV_Safe::write_row(
					$output,
					array(
						$post_id,
						get_post_field( 'post_title', $post_id, 'raw' ),
						implode( ' | ', $paths ),
					)
				);
			}

			// This batch is written: drop its posts and relationships from the cache so
			// memory stays flat over a large library. Targeted deletes (one call per
			// group, not one per document), not wp_cache_flush_runtime(), which would
			// also drop unrelated cached state. With a persistent object cache the
			// shared entries go too; they are refilled on the next read, which is
			// acceptable for an admin export that runs rarely.
			wp_cache_delete_multiple( $documents, 'posts' );
			foreach ( $relationship_groups as $group ) {
				wp_cache_delete_multiple( $documents, $group );
			}
		}
	}

	/**
	 * Export all framework hierarchy paths in assignment-import format.
	 */
	public function handle_export_framework_paths(): void {
		check_admin_referer( 'dpma_export_framework_paths', 'dpma_fw_export_paths_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		$taxonomy = Content_Keys::regulatory_framework();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="dpma-framework-paths-' . gmdate( 'Y-m-d' ) . '.csv"' );

		// `php://output` is the HTTP response stream. SplFileObject::fputcsv() (via
		// CSV_Safe) streams the rows to it; the object closes it when released.
		$output = new \SplFileObject( 'php://output', 'w' );

		$this->write_framework_paths_csv( $output, (string) $taxonomy );

		$output = null; // Closes the response stream.
		exit;
	}

	/**
	 * Stream every framework hierarchy path (assignment-import format) to $output.
	 *
	 * Split from the HTTP handler so the cost of the walk can be tested without
	 * the response headers and exit.
	 *
	 * @param \SplFileObject $output   Open output stream.
	 * @param string         $taxonomy Framework taxonomy slug.
	 */
	private function write_framework_paths_csv( $output, string $taxonomy ): void {
		\Dpma\CSV_Safe::write_literal_row( $output, array( 'framework_paths' ) );

		if ( ! taxonomy_exists( $taxonomy ) ) {
			return;
		}

		// One query for the whole hierarchy; every path is built from it in
		// memory (fields => ids would leave the term objects unprimed, and the
		// old walk then cost a get_term() per term and per ancestor).
		$term_map = $this->get_framework_term_map( $taxonomy );
		$paths    = array();

		foreach ( array_keys( $term_map ) as $term_id ) {
			$paths[] = $this->get_framework_term_path_from_map( $term_id, $term_map );
		}

		$paths = array_filter( array_unique( $paths ) );
		sort( $paths, SORT_NATURAL | SORT_FLAG_CASE );

		foreach ( $paths as $path ) {
			// Author-controlled term-path label — neutralise formula injection (M-2).
			\Dpma\CSV_Safe::write_literal_row( $output, array( \Dpma\CSV_Safe::escape_cell( $path ) ) );
		}
	}

	/**
	 * Download blank assignment CSV template.
	 */
	public function handle_export_framework_assignment_template(): void {
		check_admin_referer( 'dpma_export_framework_assignment_template', 'dpma_fw_assignment_template_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="dpma-framework-assignment-template.csv"' );

		// `php://output` is the HTTP response stream. SplFileObject::fputcsv() (via
		// CSV_Safe) streams the rows to it; the object closes it when released.
		$output = new \SplFileObject( 'php://output', 'w' );

		\Dpma\CSV_Safe::write_literal_row( $output, array( 'post_id', 'post_title', 'framework_paths' ) );

		/*
		 * The second row is a sample the user overwrites. Its words are translated;
		 * the " > " (level) and " | " (path) separators are the import's syntax and
		 * stay literal.
		 */
		/* translators: Sample document title in the first data row of the framework assignment CSV template. */
		$sample_title = __( 'Example Document', 'dantian-policy-management' );
		/* translators: Sample framework family name in the sample row of the framework CSV templates. */
		$sample_iso = __( 'ISO Standards', 'dantian-policy-management' );
		/* translators: Sample standard name under the sample family in the framework CSV templates. */
		$sample_iso_standard = __( 'ISO 9001', 'dantian-policy-management' );
		/* translators: Sample clause name under the sample standard in the framework CSV templates. */
		$sample_clause = __( 'Clause 4', 'dantian-policy-management' );
		/* translators: Sample framework family name (privacy legislation) in the sample row of the framework CSV templates. */
		$sample_privacy = __( 'Privacy Laws', 'dantian-policy-management' );
		/* translators: Sample privacy framework name (the Australian Privacy Principles) in the framework CSV templates. */
		$sample_app = __( 'APP', 'dantian-policy-management' );
		/* translators: Sample principle name under the sample privacy framework in the framework CSV templates. */
		$sample_app_6 = __( 'APP 6', 'dantian-policy-management' );

		\Dpma\CSV_Safe::write_row(
			$output,
			array(
				'123',
				$sample_title,
				$sample_iso . ' > ' . $sample_iso_standard . ' > ' . $sample_clause . ' | ' . $sample_privacy . ' > ' . $sample_app . ' > ' . $sample_app_6,
			)
		);

		$output = null; // Closes the response stream.
		exit;
	}

	/**
	 * Import document -> framework assignments from CSV.
	 */
	public function handle_import_framework_assignments(): void {
		check_admin_referer( 'dpma_import_framework_assignments', 'dpma_fw_import_assignments_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		$redirect_url = admin_url( 'admin.php?page=dpma-tools&tab=frameworks' );

		// F-S11-01: the import REPLACES the terms of every listed document, so the
		// confirmation is checked here, not only by the form's JS prompt. A request
		// without the field (JS off, a replayed POST) changes nothing.
		$confirmed = isset( $_POST['dpma_fw_assign_confirm'] ) && '1' === sanitize_key( wp_unslash( $_POST['dpma_fw_assign_confirm'] ) );
		if ( ! $confirmed ) {
			self::queue_framework_outcome( 'framework_assign_import', 'unconfirmed' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		if ( ! get_option( 'dpma_enable_regulatory_frameworks', false ) ) {
			self::queue_framework_outcome( 'framework_assign_import', 'disabled' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		if ( ! isset( $_FILES['dpma_framework_assignment_file'] ) || ! isset( $_FILES['dpma_framework_assignment_file']['error'] ) || UPLOAD_ERR_OK !== (int) $_FILES['dpma_framework_assignment_file']['error'] ) {
			self::queue_framework_outcome( 'framework_assign_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		// F-S9-03: $_FILES is never slashed, so the path is read without wp_unslash() (that would
		// strip a Windows path's backslashes); is_uploaded_file() proves PHP received it in this request.
		$tmp_file = isset( $_FILES['dpma_framework_assignment_file']['tmp_name'] ) && is_string( $_FILES['dpma_framework_assignment_file']['tmp_name'] ) ? sanitize_text_field( $_FILES['dpma_framework_assignment_file']['tmp_name'] ) : '';
		if ( '' === $tmp_file || ! is_uploaded_file( $tmp_file ) ) {
			self::queue_framework_outcome( 'framework_assign_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		// F3-004: bound the upload like the settings import (admin-gated self-DoS).
		if ( isset( $_FILES['dpma_framework_assignment_file']['size'] ) && (int) $_FILES['dpma_framework_assignment_file']['size'] > MB_IN_BYTES ) {
			self::queue_framework_outcome( 'framework_assign_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$taxonomy = Content_Keys::regulatory_framework();
		$cpt      = Content_Keys::document();

		if ( ! taxonomy_exists( $taxonomy ) ) {
			self::queue_framework_outcome( 'framework_assign_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		global $wp_filesystem;
		if ( ! ( $wp_filesystem instanceof \WP_Filesystem_Base ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$contents = $wp_filesystem instanceof \WP_Filesystem_Base
			? $wp_filesystem->get_contents( $tmp_file )
			: false;

		if ( false === $contents ) {
			self::queue_framework_outcome( 'framework_assign_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		// F3-004: belt-and-braces — bound the actual bytes read in case the reported size lied.
		if ( strlen( $contents ) > MB_IN_BYTES ) {
			self::queue_framework_outcome( 'framework_assign_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$rows = $this->parse_csv_rows( $contents );
		if ( empty( $rows ) ) {
			self::queue_framework_outcome( 'framework_assign_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$header = array_shift( $rows );

		$normalized_header = array_map(
			static function ( $value ) {
				$value = trim( (string) $value );
				$value = preg_replace( '/^\xEF\xBB\xBF/', '', $value );
				return strtolower( $value );
			},
			$header
		);

		$post_index      = array_search( 'post_id', $normalized_header, true );
		$framework_index = array_search( 'framework_paths', $normalized_header, true );

		if ( false === $post_index || false === $framework_index ) {
			self::queue_framework_outcome( 'framework_assign_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		// The outcome is recorded and reported, never assumed: it is logged by the
		// importer, queued below and read once on the redirect target (see
		// render_framework_assignment_section()).
		$result = $this->run_framework_assignment_import( $rows, (int) $post_index, (int) $framework_index, (string) $taxonomy, (string) $cpt );

		$status = $result['skipped'] > 0 ? 'partial' : 'success';

		self::queue_framework_outcome( 'framework_assign_import', $status, $result );
		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * How many per-document changes one event-log row carries.
	 *
	 * The trail is complete, so it is split across rows rather than cut: a single
	 * row grows with the file, and a failed insert would lose the only
	 * before/after record of writes that already happened.
	 */
	private const FRAMEWORK_CHANGES_PER_EVENT = 500;

	/**
	 * Apply the rows and record the import.
	 *
	 * One summary event carries the counts, the number of changed documents and an
	 * import id. For every document that changed, the terms it held before and the
	 * terms written follow in `framework_assignments_imported_changes` events of at
	 * most {@see self::FRAMEWORK_CHANGES_PER_EVENT} entries sharing that id: a
	 * replace-semantics import is otherwise untraceable. The per-document list is
	 * for the log only; the notice queued for the Tools screen gets the counts.
	 *
	 * @param array<int,array<int,string>> $rows            Data rows (header removed).
	 * @param int                          $post_index      Column index of post_id.
	 * @param int                          $framework_index Column index of framework_paths.
	 * @param string                       $taxonomy        Framework taxonomy slug.
	 * @param string                       $cpt             Document post type.
	 * @return array{updated:int,unchanged:int,skipped:int,unresolved_count:int,unresolved:array<int,array{post_id:int,path:string}>}
	 */
	private function run_framework_assignment_import( array $rows, int $post_index, int $framework_index, string $taxonomy, string $cpt ): array {
		$result  = $this->apply_framework_assignment_rows( $rows, $post_index, $framework_index, $taxonomy, $cpt );
		$changes = $result['changes'];
		unset( $result['changes'] );

		$import_id = wp_generate_uuid4();
		$batches  = array_chunk( $changes, self::FRAMEWORK_CHANGES_PER_EVENT );

		\Dpma\Event_Log::security_event(
			'framework_assignments_imported',
			array(
				'import_id'     => $import_id,
				'updated'       => $result['updated'],
				'unchanged'     => $result['unchanged'],
				'skipped'       => $result['skipped'],
				'unresolved'    => $result['unresolved_count'],
				'changes_total' => count( $changes ),
			)
		);

		foreach ( $batches as $index => $batch ) {
			\Dpma\Event_Log::security_event(
				'framework_assignments_imported_changes',
				array(
					'import_id' => $import_id,
					'part'      => $index + 1,
					'parts'     => count( $batches ),
					'changes'   => $batch,
				)
			);
		}

		return $result;
	}

	/**
	 * The framework terms each listed document holds now, read in batches.
	 *
	 * @param int[]  $post_ids Document IDs.
	 * @param string $taxonomy Framework taxonomy slug.
	 * @return array<int,int[]>|null Post ID => sorted term IDs; null when the read failed (the before-state is then unknown).
	 */
	private function read_framework_assignments( array $post_ids, string $taxonomy ): ?array {
		$held = array_fill_keys( $post_ids, array() );

		foreach ( array_chunk( $post_ids, 500 ) as $batch ) {
			$terms = wp_get_object_terms( $batch, $taxonomy, array( 'fields' => 'all_with_object_id' ) );
			if ( is_wp_error( $terms ) ) {
				return null;
			}
			foreach ( $terms as $term ) {
				// 'all_with_object_id' adds the owning post's ID to each term object.
				$fields = get_object_vars( $term );
				if ( isset( $fields['object_id'], $fields['term_id'] ) ) {
					$held[ (int) $fields['object_id'] ][] = (int) $fields['term_id'];
				}
			}
		}

		foreach ( $held as $post_id => $term_ids ) {
			sort( $term_ids );
			$held[ $post_id ] = $term_ids;
		}

		return $held;
	}

	/**
	 * Apply the parsed CSV rows to the document -> framework assignments.
	 *
	 * A row whose paths do not ALL resolve is skipped whole: wp_set_object_terms()
	 * replaces a document's terms, so writing only the resolved subset would erase
	 * the assignments the admin meant to keep (a typo, a renamed term, a different
	 * hierarchy separator). An explicitly empty cell still clears the document.
	 *
	 * The rows are first reduced to one final term set per document: replace
	 * semantics make the last valid row the one that stands, so a document listed
	 * several times is written once. A document that already holds its final set
	 * is not written and is counted as unchanged; every other document is written
	 * and its before/after term IDs are returned in `changes` (the before-state is
	 * read in batches, once per document). `updated` and `unchanged` count
	 * documents; `skipped` counts rows.
	 *
	 * @param array<int,array<int,string>> $rows            Data rows (header removed).
	 * @param int                          $post_index      Column index of post_id.
	 * @param int                          $framework_index Column index of framework_paths.
	 * @param string                       $taxonomy        Framework taxonomy slug.
	 * @param string                       $cpt             Document post type.
	 * @return array{updated:int,unchanged:int,skipped:int,unresolved_count:int,unresolved:array<int,array{post_id:int,path:string}>,changes:array<int,array{post_id:int,before:int[]|null,after:int[]}>}
	 *         `unresolved` lists at most 20 entries; `unresolved_count` is the full total. `before` is null only when the previous terms could not be read.
	 */
	private function apply_framework_assignment_rows( array $rows, int $post_index, int $framework_index, string $taxonomy, string $cpt ): array {
		$result = array(
			'updated'          => 0,
			'unchanged'        => 0,
			'skipped'          => 0,
			'unresolved_count' => 0,
			'unresolved'       => array(),
			'changes'          => array(),
		);

		// The file is read in two passes. The first resolves every row to the term set
		// its document ends with, in chunks of rows: each chunk's posts are primed in
		// one query (the loop get_post()s every row; terms and meta are never read
		// from them) and leave the runtime cache once the chunk is read, so a large
		// file is never one unbounded IN() nor held in the cache whole. The second
		// pass reads what each document holds, in batches, and writes the ones that
		// differ: a batch's changed documents are primed in one query (the write and
		// its listeners read the post) and leave the runtime cache once written, so
		// the second pass is bounded the same way. A document whose terms could not
		// be read has an unknown before-state and is always written.
		$final = array();

		// Hierarchy path => term ID (0 when unresolved), so a path shared by many
		// rows is looked up once.
		$resolved = array();

		// The hierarchy, read once on the first path to resolve (a file that only
		// clears assignments never needs it). Nothing is created on this path, so
		// it stays valid for the whole file.
		$term_index = null;

		// Recount each term once at the end, not per wp_set_object_terms() call.
		$was_deferred = (bool) wp_defer_term_counting();
		wp_defer_term_counting( true );
		try {
			foreach ( array_chunk( $rows, 200 ) as $chunk ) {
				$chunk_ids = array();
				foreach ( $chunk as $row ) {
					$id = isset( $row[ $post_index ] ) ? absint( $row[ $post_index ] ) : 0;
					if ( $id > 0 ) {
						$chunk_ids[ $id ] = $id;
					}
				}

				if ( array() !== $chunk_ids ) {
					// Every ID of the chunk: one seen in an earlier chunk was evicted with it.
					_prime_post_caches( array_values( $chunk_ids ), false, false );
				}

				foreach ( $chunk as $row ) {
					$post_id = isset( $row[ $post_index ] ) ? absint( $row[ $post_index ] ) : 0;
					if ( $post_id <= 0 ) {
						continue;
					}

					$post = get_post( $post_id );
					if ( ! $post || $cpt !== $post->post_type ) {
						continue;
					}

					$paths_text = isset( $row[ $framework_index ] ) ? \Dpma\CSV_Safe::unescape_cell( (string) $row[ $framework_index ] ) : '';
					$paths_text = trim( sanitize_text_field( $paths_text ) );

					$term_ids   = array();
					$unresolved = array();
					if ( '' !== $paths_text ) {
						$paths = array_filter( array_map( 'trim', explode( '|', $paths_text ) ) );
						foreach ( $paths as $path ) {
							$term_index ??= $this->build_framework_term_index( $taxonomy );
							$term_id      = $resolved[ $path ] ??= $this->resolve_framework_path_to_term_id( $path, $term_index );
							if ( $term_id > 0 ) {
								$term_ids[] = $term_id;
							} else {
								$unresolved[] = $path;
							}
						}
					}

					if ( array() !== $unresolved ) {
						++$result['skipped'];
						foreach ( $unresolved as $path ) {
							++$result['unresolved_count'];
							if ( count( $result['unresolved'] ) < 20 ) {
								$result['unresolved'][] = array(
									'post_id' => $post_id,
									'path'    => $path,
								);
							}
						}
						continue;
					}

					$term_ids = array_values( array_unique( array_map( 'absint', $term_ids ) ) );
					sort( $term_ids );

					// Last valid row wins, as the replace would have left it.
					$final[ $post_id ] = $term_ids;
				}

				if ( array() !== $chunk_ids ) {
					wp_cache_delete_multiple( array_values( $chunk_ids ), 'posts' );
				}
			}

			foreach ( array_chunk( $final, 200, true ) as $batch ) {
				$post_ids = array_keys( $batch );
				$held     = $this->read_framework_assignments( $post_ids, $taxonomy );

				// Only the documents that differ are written, so only those are hydrated:
				// the write path and its listeners read the post, and a document that
				// already holds its final set is never touched. A batch whose before-state
				// could not be read ($held is null) writes every document.
				$changed = array();
				foreach ( $batch as $post_id => $term_ids ) {
					$before = null === $held ? null : ( $held[ $post_id ] ?? array() );
					if ( $before === $term_ids ) {
						++$result['unchanged'];
						continue;
					}
					$changed[ $post_id ] = $before;
				}

				if ( array() === $changed ) {
					continue;
				}

				// One query for the batch (no terms, no meta: the write reads neither from the
				// post), instead of one SELECT * per document from the write's own post read.
				$changed_ids = array_keys( $changed );
				_prime_post_caches( $changed_ids, false, false );

				foreach ( $changed as $post_id => $before ) {
					$term_ids = $batch[ $post_id ];
					$set = wp_set_object_terms( $post_id, $term_ids, $taxonomy, false );
					if ( is_wp_error( $set ) ) {
						// Not written: neither counted as updated nor logged as a change.
						++$result['skipped'];
						continue;
					}
					++$result['updated'];
					$result['changes'][] = array(
						'post_id' => $post_id,
						'before'  => $before,
						'after'   => $term_ids,
					);
				}

				// Written: the post bodies leave the runtime cache with the batch.
				wp_cache_delete_multiple( $changed_ids, 'posts' );
			}
		} finally {
			wp_defer_term_counting( $was_deferred );
		}

		return $result;
	}

	/**
	 * Print the refusal an import queued while Regulatory Frameworks was off.
	 *
	 * Both importers refuse then and redirect to the frameworks tab, but the Tools
	 * screen builds that tab only while the toggle is on, so nothing there would
	 * read the outcome. The screen calls this in its place, which also takes the
	 * queued outcomes so a stale refusal cannot surface once the toggle is on.
	 * Any other status is dropped: the import it describes cannot have run.
	 */
	public function render_framework_disabled_notices(): void {
		$messages = array(
			'framework_import'        => __( 'Enable Regulatory Frameworks in Features before importing taxonomy data.', 'dantian-policy-management' ),
			'framework_assign_import' => __( 'Enable Regulatory Frameworks in Features before importing assignments.', 'dantian-policy-management' ),
		);

		foreach ( $messages as $kind => $message ) {
			$outcome = self::take_framework_outcome( $kind );
			if ( 'disabled' !== $outcome['status'] ) {
				continue;
			}
			?>
			<div class="notice notice-warning inline dpma-u-flush-mb-12">
				<p><?php echo esc_html( $message ); ?></p>
			</div>
			<?php
		}
	}

	/**
	 * Redirect_Notice screen id for one framework import's result.
	 *
	 * Each import section reads its own slot: the Tools screen prints both in the
	 * same request, and the file-import tool already takes 'dpma-tools'.
	 *
	 * @param string $kind 'framework_import' or 'framework_assign_import'.
	 * @return string
	 */
	private static function framework_notice_screen( string $kind ): string {
		return 'dpma-tools-' . $kind;
	}

	/**
	 * Queue an import's outcome for the Tools screen: a status plus the result counts.
	 *
	 * @param string              $kind   'framework_import' or 'framework_assign_import'.
	 * @param string              $status 'success', 'partial', 'error', 'disabled' or 'unconfirmed'.
	 * @param array<string,mixed> $result Result counts from the importer (none for a refusal).
	 */
	private static function queue_framework_outcome( string $kind, string $status, array $result = array() ): void {
		Redirect_Notice::queue( self::framework_notice_screen( $kind ), $kind, array( 'status' => $status ) + $result );
	}

	/**
	 * Take (once) the outcome an import queued: its status and any result counts.
	 *
	 * An unknown status reads as no outcome, so nothing in the request or in a
	 * stale notice can make this screen print a message.
	 *
	 * @param string $kind 'framework_import' or 'framework_assign_import'.
	 * @return array<string,mixed> Result counts plus 'status' (empty string when there is nothing to show).
	 */
	private static function take_framework_outcome( string $kind ): array {
		$notice = Redirect_Notice::take( self::framework_notice_screen( $kind ) );
		if ( null === $notice || $kind !== $notice['code'] ) {
			return array( 'status' => '' );
		}

		$args   = $notice['args'];
		$status = isset( $args['status'] ) && is_string( $args['status'] ) ? $args['status'] : '';
		if ( ! in_array( $status, array( 'success', 'partial', 'error', 'disabled', 'unconfirmed' ), true ) ) {
			return array( 'status' => '' );
		}

		$args['status'] = $status;
		return $args;
	}

	/**
	 * Every term of the framework taxonomy, keyed by term ID.
	 *
	 * One query (get_terms with fields => all primes the term cache); the
	 * exports build every path from this map. The export is complete by design,
	 * so the term set is deliberately not capped.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return array<int, \WP_Term>
	 */
	private function get_framework_term_map( string $taxonomy ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'fields'     => 'all',
			)
		);
		if ( is_wp_error( $terms ) || ! is_array( $terms ) ) {
			return array();
		}

		$map = array();
		foreach ( $terms as $term ) {
			$map[ (int) $term->term_id ] = $term;
		}
		return $map;
	}

	/**
	 * Index of the framework taxonomy's existing terms for in-memory path lookups.
	 *
	 * The importers used to ask term_exists() once per path segment, one or two
	 * SELECTs each, and a wp_insert_term() between rows invalidated the term
	 * cache those lookups relied on. One get_terms() read replaces them.
	 *
	 * The `slug` and `name` maps take "{parent}\0{key}" to a term ID, the lowest
	 * ID winning a collision as term_exists() orders by term_id. The `absent` map
	 * remembers the labels term_exists() has already answered "no" to.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return array{taxonomy:string,slug:array<string,int>,name:array<string,int>,absent:array<string,true>}
	 */
	private function build_framework_term_index( string $taxonomy ): array {
		$index = array(
			'taxonomy' => $taxonomy,
			'slug'     => array(),
			'name'     => array(),
			'absent'   => array(),
		);

		foreach ( $this->get_framework_term_map( $taxonomy ) as $term_id => $term ) {
			$parent = $term->parent;

			$slug = strtolower( $term->slug );
			if ( '' !== $slug ) {
				$key = $parent . "\0" . $slug;
				if ( ! isset( $index['slug'][ $key ] ) || $term_id < $index['slug'][ $key ] ) {
					$index['slug'][ $key ] = $term_id;
				}
			}

			// A stored name is already in its database form, which is what a label
			// is normalised to below.
			$key = $parent . "\0" . mb_strtolower( $term->name );
			if ( ! isset( $index['name'][ $key ] ) || $term_id < $index['name'][ $key ] ) {
				$index['name'][ $key ] = $term_id;
			}
		}

		return $index;
	}

	/**
	 * The index key a label is stored under, as term_exists() would compare it.
	 *
	 * The lookup unslashes and trims the label, matches its sanitize_title()
	 * form against the slug, and otherwise the name WP_Term_Query normalises with
	 * sanitize_term_field( 'name', …, 'db' ), under a case-insensitive collation.
	 *
	 * @param array<string,mixed> $index     Term index.
	 * @param string              $label     Level or segment label.
	 * @param int                 $parent_id Parent term ID.
	 * @return array{0:string,1:string} Slug key and name key; empty strings for a blank label.
	 */
	private function framework_term_index_keys( array $index, string $label, int $parent_id ): array {
		$text = trim( (string) wp_unslash( $label ) );
		if ( '' === $text ) {
			return array( '', '' );
		}

		return array(
			$parent_id . "\0" . strtolower( sanitize_title( $text ) ),
			$parent_id . "\0" . mb_strtolower( stripslashes( (string) sanitize_term_field( 'name', $text, 0, $index['taxonomy'], 'db' ) ) ),
		);
	}

	/**
	 * Resolve a label under a parent to an existing term ID, 0 when none exists.
	 *
	 * The slug is tried before the name, as term_exists() does. A hit costs no
	 * query. A miss still asks term_exists() once, because MySQL's collation
	 * equates names (accents, trailing spaces) the index keys do not, and
	 * wp_insert_term() would reject such a sibling as a duplicate; the answer is
	 * remembered either way.
	 *
	 * @param array<string,mixed> $index     Term index (updated).
	 * @param string              $label     Level or segment label.
	 * @param int                 $parent_id Parent term ID.
	 * @return int Term ID or 0.
	 */
	private function resolve_framework_term_in_index( array &$index, string $label, int $parent_id ): int {
		list( $slug_key, $name_key ) = $this->framework_term_index_keys( $index, $label, $parent_id );
		if ( '' === $name_key ) {
			return 0;
		}

		if ( isset( $index['slug'][ $slug_key ] ) ) {
			return $index['slug'][ $slug_key ];
		}
		if ( isset( $index['name'][ $name_key ] ) ) {
			return $index['name'][ $name_key ];
		}
		if ( isset( $index['absent'][ $name_key ] ) ) {
			return 0;
		}

		$found = term_exists( $label, $index['taxonomy'], $parent_id );
		// term_exists() with a taxonomy returns array|null, never an int.
		if ( is_array( $found ) && ! empty( $found['term_id'] ) ) {
			$index['name'][ $name_key ] = (int) $found['term_id'];
			return (int) $found['term_id'];
		}

		$index['absent'][ $name_key ] = true;
		return 0;
	}

	/**
	 * Record a term this request just created so later rows find it in memory.
	 *
	 * @param array<string,mixed> $index     Term index (updated).
	 * @param string              $label     Label the term was created from.
	 * @param int                 $parent_id Parent term ID.
	 * @param int                 $term_id   New term ID.
	 */
	private function add_framework_term_to_index( array &$index, string $label, int $parent_id, int $term_id ): void {
		list( , $name_key ) = $this->framework_term_index_keys( $index, $label, $parent_id );
		if ( '' === $name_key || $term_id <= 0 ) {
			return;
		}

		$index['name'][ $name_key ] = $term_id;
		unset( $index['absent'][ $name_key ] );
	}

	/**
	 * Full hierarchy path ("A > B > C") of a term, built from a preloaded map.
	 *
	 * Same result as the get_term() walk it replaces: an unknown term gives an
	 * empty string, and an ancestor missing from the map ends the walk there.
	 *
	 * @param int                $term_id Term ID.
	 * @param array<int, object> $map     Term map from get_framework_term_map().
	 * @return string
	 */
	private function get_framework_term_path_from_map( int $term_id, array $map ): string {
		if ( ! isset( $map[ $term_id ] ) ) {
			return '';
		}

		$parts     = array( self::encode_framework_path_segment( $map[ $term_id ]->name ) );
		$parent_id = (int) $map[ $term_id ]->parent;
		$seen      = array( $term_id => true );

		// $seen stops a corrupt parent cycle from looping forever.
		while ( $parent_id > 0 && isset( $map[ $parent_id ] ) && ! isset( $seen[ $parent_id ] ) ) {
			$seen[ $parent_id ] = true;
			array_unshift( $parts, self::encode_framework_path_segment( $map[ $parent_id ]->name ) );
			$parent_id = (int) $map[ $parent_id ]->parent;
		}

		return implode( ' > ', $parts );
	}

	/**
	 * A term name as one segment of an exported path.
	 *
	 * Names are stored in their database form (`Health &amp; Safety`); the export
	 * writes the text they stand for. The two characters the importers split on,
	 * `|` between assignments and `>` between levels, are written as entities so a
	 * name containing one cannot be read as a separator. Formula-injection
	 * neutralising is the writer's job and runs on the finished path.
	 *
	 * @param string $name Stored term name.
	 * @return string
	 */
	private static function encode_framework_path_segment( string $name ): string {
		return str_replace(
			array( '|', '>' ),
			array( '&#124;', '&gt;' ),
			html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' )
		);
	}

	/**
	 * One segment of an imported path, back to the text it stands for.
	 *
	 * The inverse of {@see self::encode_framework_path_segment()}, applied after
	 * the path has been split on the raw separators. The lookup then normalises
	 * the text to the stored database form, so `Health & Safety` and the older
	 * `Health &amp; Safety` find the same term.
	 *
	 * @param string $segment Path segment.
	 * @return string
	 */
	private static function decode_framework_path_segment( string $segment ): string {
		return trim( html_entity_decode( $segment, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * Resolve hierarchy path text (A > B > C) to a term ID in taxonomy.
	 *
	 * Each segment is looked up under the previous one in the term index; only a
	 * segment the index cannot see falls back to term_exists().
	 *
	 * @param string              $path       Hierarchical path.
	 * @param array<string,mixed> $term_index Term index from build_framework_term_index() (updated).
	 * @return int Term ID or 0 when unresolved.
	 */
	private function resolve_framework_path_to_term_id( string $path, array &$term_index ): int {
		$segments = array_values(
			array_filter(
				array_map( array( self::class, 'decode_framework_path_segment' ), explode( '>', $path ) ),
				static function ( $value ) {
					return '' !== $value;
				}
			)
		);

		if ( empty( $segments ) ) {
			return 0;
		}

		$parent  = 0;
		$term_id = 0;

		foreach ( $segments as $segment ) {
			$term_id = $this->resolve_framework_term_in_index( $term_index, $segment, $parent );
			if ( $term_id <= 0 ) {
				return 0;
			}
			$parent = $term_id;
		}

		return $term_id;
	}

	/**
	 * Download sample CSV template for framework taxonomy import.
	 */
	public function handle_export_framework_template(): void {
		check_admin_referer( 'dpma_export_framework_template', 'dpma_fw_export_template_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: attachment; filename="dpma-regulatory-framework-template.csv"' );

		// `php://output` is the HTTP response stream. SplFileObject::fputcsv() (via
		// CSV_Safe) streams the rows to it; the object closes it when released.
		$output = new \SplFileObject( 'php://output', 'w' );

		\Dpma\CSV_Safe::write_literal_row( $output, array( 'level_1', 'level_2', 'level_3', 'level_4', 'level_5' ) );
		// The rows below are samples the user overwrites, so their words are translated.
		/* translators: Sample framework family name in the sample rows of the framework CSV templates. */
		$sample_iso = __( 'ISO Standards', 'dantian-policy-management' );
		/* translators: Sample standard name under the sample family in the framework CSV templates. */
		$sample_iso_standard = __( 'ISO 9001', 'dantian-policy-management' );
		/* translators: Sample clause name under the sample standard in the framework CSV templates. */
		$sample_clause_4 = __( 'Clause 4', 'dantian-policy-management' );
		/* translators: Sample clause name under the sample standard in the framework CSV templates. */
		$sample_clause_5 = __( 'Clause 5', 'dantian-policy-management' );
		/* translators: Sample framework family name (privacy legislation) in the sample rows of the framework CSV templates. */
		$sample_privacy = __( 'Privacy Laws', 'dantian-policy-management' );
		/* translators: Sample privacy framework name (the Australian Privacy Principles) in the framework CSV templates. */
		$sample_app = __( 'APP', 'dantian-policy-management' );
		/* translators: Sample principle name under the sample privacy framework in the framework CSV templates. */
		$sample_app_6 = __( 'APP 6', 'dantian-policy-management' );
		/* translators: Sample principle name under the sample privacy framework in the framework CSV templates. */
		$sample_app_11 = __( 'APP 11', 'dantian-policy-management' );

		\Dpma\CSV_Safe::write_row( $output, array( $sample_iso, $sample_iso_standard, $sample_clause_4, '', '' ) );
		\Dpma\CSV_Safe::write_row( $output, array( $sample_iso, $sample_iso_standard, $sample_clause_5, '', '' ) );
		\Dpma\CSV_Safe::write_row( $output, array( $sample_privacy, $sample_app, $sample_app_6, '', '' ) );
		\Dpma\CSV_Safe::write_row( $output, array( $sample_privacy, $sample_app, $sample_app_11, '', '' ) );

		$output = null; // Closes the response stream.
		exit;
	}

	/**
	 * Import framework taxonomy hierarchy from CSV.
	 */
	public function handle_import_framework_taxonomy(): void {
		check_admin_referer( 'dpma_import_framework_taxonomy', 'dpma_fw_import_taxonomy_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		$redirect_url = admin_url( 'admin.php?page=dpma-tools&tab=frameworks' );

		if ( ! get_option( 'dpma_enable_regulatory_frameworks', false ) ) {
			self::queue_framework_outcome( 'framework_import', 'disabled' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		if ( ! isset( $_FILES['dpma_framework_import_file'] ) || ! isset( $_FILES['dpma_framework_import_file']['error'] ) || UPLOAD_ERR_OK !== (int) $_FILES['dpma_framework_import_file']['error'] ) {
			self::queue_framework_outcome( 'framework_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		// F-S9-03: $_FILES is never slashed, so the path is read without wp_unslash() (that would
		// strip a Windows path's backslashes); is_uploaded_file() proves PHP received it in this request.
		$tmp_file = isset( $_FILES['dpma_framework_import_file']['tmp_name'] ) && is_string( $_FILES['dpma_framework_import_file']['tmp_name'] ) ? sanitize_text_field( $_FILES['dpma_framework_import_file']['tmp_name'] ) : '';
		if ( '' === $tmp_file || ! is_uploaded_file( $tmp_file ) ) {
			self::queue_framework_outcome( 'framework_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		// F3-004: bound the upload like the settings import — an oversized CSV is an
		// admin-gated self-DoS. Reported size is a cheap pre-read guard; the read
		// below is also length-checked in case the reported size lied.
		if ( isset( $_FILES['dpma_framework_import_file']['size'] ) && (int) $_FILES['dpma_framework_import_file']['size'] > MB_IN_BYTES ) {
			self::queue_framework_outcome( 'framework_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$taxonomy = Content_Keys::regulatory_framework();
		if ( ! taxonomy_exists( $taxonomy ) ) {
			self::queue_framework_outcome( 'framework_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		global $wp_filesystem;
		if ( ! ( $wp_filesystem instanceof \WP_Filesystem_Base ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}

		$contents = $wp_filesystem instanceof \WP_Filesystem_Base
			? $wp_filesystem->get_contents( $tmp_file )
			: false;

		if ( false === $contents ) {
			self::queue_framework_outcome( 'framework_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		// F3-004: belt-and-braces — bound the actual bytes read in case the reported size lied.
		if ( strlen( $contents ) > MB_IN_BYTES ) {
			self::queue_framework_outcome( 'framework_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$rows = $this->parse_csv_rows( $contents );
		if ( empty( $rows ) ) {
			self::queue_framework_outcome( 'framework_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$header = array_shift( $rows );

		$normalized_header = array_map(
			static function ( $value ) {
				$value = trim( (string) $value );
				$value = preg_replace( '/^\xEF\xBB\xBF/', '', $value );
				return strtolower( $value );
			},
			$header
		);

		$level_indexes = array();
		for ( $i = 1; $i <= 5; $i++ ) {
			$index = array_search( 'level_' . $i, $normalized_header, true );
			if ( false !== $index ) {
				$level_indexes[] = (int) $index;
			}
		}

		if ( empty( $level_indexes ) ) {
			self::queue_framework_outcome( 'framework_import', 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$result = $this->import_framework_taxonomy_rows( $rows, $level_indexes, (string) $taxonomy );

		// The outcome is recorded and reported, never assumed: it is queued below
		// and read once on the redirect target (see render_framework_import_section()).
		\Dpma\Event_Log::security_event(
			'framework_taxonomy_imported',
			array(
				'created' => $result['created'],
				'skipped' => $result['skipped'],
			)
		);

		$status = $result['skipped'] > 0 ? 'partial' : 'success';

		self::queue_framework_outcome( 'framework_import', $status, $result );
		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Create the framework taxonomy hierarchy described by the parsed CSV rows.
	 *
	 * Each row is one path (level_1 > level_2 > ...). When a level cannot be
	 * created the row ends there and is counted as skipped: carrying on would
	 * attach the next level to the grandparent, writing a wrong hierarchy.
	 *
	 * A blank level is padding only AFTER the last filled one (the template pads
	 * short paths with empty cells). A blank before a filled level (`A,,C`, or a
	 * leading `,B`) makes the row malformed: it is checked before anything is
	 * created, counted as skipped, and writes no terms, because the intended parent
	 * of the deeper level cannot be known.
	 *
	 * @param array<int,array<int,string>> $rows          Data rows (header removed).
	 * @param int[]                        $level_indexes Column indexes of level_1..level_5 present in the file.
	 * @param string                       $taxonomy      Framework taxonomy slug.
	 * @return array{created:int,skipped:int}
	 */
	private function import_framework_taxonomy_rows( array $rows, array $level_indexes, string $taxonomy ): array {
		$result = array(
			'created' => 0,
			'skipped' => 0,
		);

		// The existing hierarchy once, so a level is resolved in memory instead of by
		// a term_exists() per level per row. Terms created below are added to it.
		$term_index = $this->build_framework_term_index( $taxonomy );

		// Each wp_insert_term() ends in clean_term_cache(), which for a hierarchical
		// taxonomy deletes and rebuilds the whole {taxonomy}_children option: O(N²)
		// over an import. Invalidation is suspended for the inserts and every created
		// term is cleaned once, after the suspension is lifted (core skips a clean
		// while it is on). The clean is in the finally so a failure part-way still
		// leaves the hierarchy right for the terms that were written.
		$created_ids   = array();
		$was_suspended = wp_suspend_cache_invalidation( true );
		try {
			foreach ( $rows as $row ) {
				// The row's labels first: a malformed row creates nothing.
				$labels    = array();
				$gap       = false;
				$malformed = false;
				foreach ( $level_indexes as $index ) {
					$label = isset( $row[ $index ] ) ? trim( sanitize_text_field( $row[ $index ] ) ) : '';
					if ( '' === $label ) {
						$gap = true;
						continue;
					}
					if ( $gap ) {
						$malformed = true;
						break;
					}
					$labels[] = $label;
				}

				if ( $malformed ) {
					++$result['skipped'];
					continue;
				}

				$parent = 0;

				foreach ( $labels as $label ) {
					$existing_id = $this->resolve_framework_term_in_index( $term_index, $label, $parent );
					if ( $existing_id > 0 ) {
						$parent = $existing_id;
						continue;
					}

					$inserted = wp_insert_term(
						$label,
						$taxonomy,
						array(
							'parent' => $parent,
						)
					);

					if ( is_wp_error( $inserted ) ) {
						++$result['skipped'];
						continue 2;
					}

					++$result['created'];
					$parent_id = isset( $inserted['term_id'] ) ? (int) $inserted['term_id'] : 0;
					if ( $parent_id > 0 ) {
						$created_ids[] = $parent_id;
					}
					// The query cache stays honest for the next insert: core's own
					// lookups in wp_insert_term() (the get_term_by( 'slug' ) in
					// wp_unique_term_slug()) would otherwise serve an answer cached
					// before this term existed, and store a duplicate slug.
					wp_cache_set_terms_last_changed();
					$this->add_framework_term_to_index( $term_index, $label, $parent, $parent_id );
					$parent = $parent_id;
				}
			}
		} finally {
			wp_suspend_cache_invalidation( $was_suspended );
			if ( array() !== $created_ids ) {
				clean_term_cache( $created_ids, $taxonomy );
			}
		}

		return $result;
	}

	/**
	 * Parse CSV text into rows.
	 *
	 * @param string $contents CSV file contents.
	 * @return array<int, array<int, string>>
	 */
	private function parse_csv_rows( string $contents ): array {
		$contents = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $contents );

		if ( '' === trim( $contents ) ) {
			return array();
		}

		// F4-08 — parse as CSV, not line-by-line.
		//
		// The previous implementation preg_split() the file on newlines and ran
		// str_getcsv() over each fragment. That is not CSV: RFC 4180 permits a
		// line break INSIDE a quoted field, and a correct parser has to track
		// quote state across lines. A framework label or path containing a
		// newline therefore split into two bogus rows and shifted every column
		// after it — silently, because both importers simply `continue` on rows
		// they cannot resolve. Both write to the database (wp_insert_term,
		// wp_set_object_terms), so a mis-parse is a mis-import, not a display
		// glitch.
		//
		// CSV_Safe::read_rows() is the one place the dialect (separator,
		// enclosure, and the explicit RFC-4180 `$escape` that PHP 8.4 requires)
		// is declared, and it tracks quote state across lines.
		$rows = array();

		foreach ( \Dpma\CSV_Safe::read_rows( $contents ) as $parsed ) {
			// A blank line comes back as array( null ); imploding it yields '',
			// so the emptiness test below covers that case too — no separate
			// check needed.
			$joined = trim( implode( '', array_map( 'strval', $parsed ) ) );
			if ( '' === $joined ) {
				continue;
			}

			$rows[] = array_map( 'strval', $parsed );
		}

		return $rows;
	}
} // end trait Settings_Framework_Trait
