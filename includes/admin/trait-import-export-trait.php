<?php
/**
 * Settings — Import/export settings + tools page rendering.
 *
 * Extracted from class-settings.php — S2-4.
 *
 * @package Dpma\Admin
 */

namespace Dpma\Admin;

use Dpma\Content_Keys;
use Dpma\Feature_Flags;
use Dpma\Redirect_Notice;
use Dpma\Refusal;
use Dpma\Request;
use Dpma\Settings_Policy;

defined( 'ABSPATH' ) || exit;

// The administrator-only settings policy decides what an import withholds; the
// autoloader resolves it at runtime, named here so the trait loads on its own.
require_once dirname( __DIR__ ) . '/class-settings-policy.php';

trait Settings_Import_Export_Trait {

	/**
	 * Render the Settings Import / Export section on the Tools page.
	 */
	public function render_import_export_section(): void {
		// The outcome of the last import is kept on the server, not in the URL (see
		// handle_import_settings()). It is read once, so a reload shows nothing.
		$import_result     = '';
		$import_notes      = array();
		$import_collection = array();
		$import_withheld   = array();
		$notice            = Redirect_Notice::take( 'dpma-tools-settings-import' );
		if ( null !== $notice && in_array( $notice['code'], array( 'success', 'error', 'too_large' ), true ) ) {
			$import_result = $notice['code'];
			// Reduced to the known note names and to keys the importer itself can flag.
			$import_notes      = array_intersect( self::import_notice_strings( $notice['args'], 'notes' ), array( 'skipped', 'other_site', 'withheld', 'collection' ) );
			$import_collection = self::import_notice_strings( $notice['args'], 'collection' );
			$import_withheld   = self::import_notice_strings( $notice['args'], 'withheld' );
		}
		?>
		<p class="dpma-section-description"><?php esc_html_e( 'Back up your plugin settings to a JSON file, or restore settings from a previously exported file. This covers configuration only — not document content or records of anyone\'s activity. It does name document owners by user ID and holds the email addresses set for plugin emails, so keep the file private.', 'dantian-policy-management' ); ?></p>

		<?php
		// F4-14 — one map keyed by status, not a hand-maintained if/elseif
		// chain. `too_large` was redirected to by both over-limit paths but
		// handled by neither branch, so an administrator who uploaded a file
		// over the limit landed back on a page showing NO message at all —
		// indistinguishable from never having submitted the form. A map makes
		// the next added status fail visibly here rather than silently.
		$status_notices = array(
			'success'   => array(
				'success',
				__( 'Settings imported successfully.', 'dantian-policy-management' ),
			),
			'error'     => array(
				'error',
				__( 'Settings import failed. Please check the file and try again.', 'dantian-policy-management' ),
			),
			'too_large' => array(
				'error',
				sprintf(
					/* translators: %s: human-readable maximum upload size, e.g. "256 KB" */
					__( 'That file is larger than the %s settings-import limit. Export a fresh copy, or remove unused settings before importing.', 'dantian-policy-management' ),
					size_format( self::SETTINGS_IMPORT_MAX_BYTES )
				),
			),
		);
		?>
		<?php if ( isset( $status_notices[ $import_result ] ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( $status_notices[ $import_result ][0] ); ?> inline dpma-u-flush-mb-12">
				<p><?php echo esc_html( $status_notices[ $import_result ][1] ); ?></p>
			</div>
			<?php if ( 'success' === $import_result && in_array( 'skipped', $import_notes, true ) ) : ?>
				<div class="notice notice-warning inline dpma-u-flush-mb-12">
					<p><?php esc_html_e( 'Some settings were not applied because they refer to a page, content type or taxonomy that does not match this site, and were left as they were. The import is recorded in the event log with the setting names.', 'dantian-policy-management' ); ?></p>
				</div>
			<?php endif; ?>
			<?php if ( 'success' === $import_result && in_array( 'withheld', $import_notes, true ) ) : ?>
				<div class="notice notice-warning inline dpma-u-flush-mb-12">
					<p><?php esc_html_e( 'These settings were not imported and were left as they were. A settings file must not be able to open your content to visitors or arm deletion of your data; review them on the Settings page:', 'dantian-policy-management' ); ?></p>
					<ul class="ul-disc">
						<?php foreach ( self::import_withheld_notice_labels( $import_withheld ) as $withheld_label ) : ?>
							<li><?php echo esc_html( $withheld_label ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>
			<?php
			// Read back only keys the importer itself can flag, shown by their labels.
			$collection_labels = array_intersect_key(
				self::import_collection_labels(),
				array_flip( $import_collection )
			);
			?>
			<?php if ( 'success' === $import_result && in_array( 'collection', $import_notes, true ) && ! empty( $collection_labels ) ) : ?>
				<div class="notice notice-warning inline dpma-u-flush-mb-12">
					<p><?php esc_html_e( 'This import switched on recording of information about people, or kept it for longer. Check that each of these is what you want on this site:', 'dantian-policy-management' ); ?></p>
					<ul class="ul-disc">
						<?php foreach ( $collection_labels as $collection_label ) : ?>
							<li><?php echo esc_html( $collection_label ); ?></li>
						<?php endforeach; ?>
					</ul>
				</div>
			<?php endif; ?>
			<?php if ( 'success' === $import_result && in_array( 'other_site', $import_notes, true ) ) : ?>
				<div class="notice notice-warning inline dpma-u-flush-mb-12">
					<p><?php esc_html_e( 'This file was exported from a different site. Document owners were not imported, because a user ID means a different person on each site; assign them again. Check the Document Hub page too, which points at a page by ID.', 'dantian-policy-management' ); ?></p>
				</div>
			<?php endif; ?>
		<?php endif; ?>

		<div class="dpma-tool-panel">
			<div class="dpma-tool-columns">
				<div class="dpma-tool-column">
					<h2 class="dpma-u-mt-0"><?php esc_html_e( 'Import Settings', 'dantian-policy-management' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Upload a previously exported JSON file to restore settings. Existing values will be overwritten.', 'dantian-policy-management' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" enctype="multipart/form-data" class="dpma-form-top-gap">
						<?php wp_nonce_field( 'dpma_import_settings', '_dpma_import_settings_nonce' ); ?>
						<input type="hidden" name="action" value="dpma_import_settings">
						<label for="dpma_settings_import_file" class="screen-reader-text"><?php esc_html_e( 'Import file (.json)', 'dantian-policy-management' ); ?></label>
						<input type="file" id="dpma_settings_import_file" name="dpma_import_file" accept=".json" required class="dpma-u-mb-8">
						<br>
						<button type="submit" class="button button-secondary" data-dpma-confirm="true" <?php $this->render_confirm_label_attributes(); ?> data-dpma-confirm-message="<?php echo esc_attr( __( 'This will overwrite your current settings with the imported values. Continue?', 'dantian-policy-management' ) ); ?>">
							<?php esc_html_e( 'Import Settings', 'dantian-policy-management' ); ?>
						</button>
					</form>
				</div>

				<div class="dpma-tool-column">
					<h2 class="dpma-u-mt-0"><?php esc_html_e( 'Export Settings', 'dantian-policy-management' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Download a JSON file containing all plugin settings. This does not include document content or records of anyone\'s activity, but it does name document owners by user ID and holds the email addresses set for plugin emails, so keep the file private.', 'dantian-policy-management' ); ?></p>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-form-top-gap">
						<?php wp_nonce_field( 'dpma_export_settings', '_dpma_export_settings_nonce' ); ?>
						<input type="hidden" name="action" value="dpma_export_settings">
						<button type="submit" class="button button-secondary"><?php esc_html_e( 'Export Settings', 'dantian-policy-management' ); ?></button>
					</form>
				</div>
			</div>
		</div>
		<?php
	}
	/**
	 * Handle settings export — stream a JSON file download.
	 */
	public function handle_export_settings(): void {
		check_admin_referer( 'dpma_export_settings', '_dpma_export_settings_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		$keys = $this->get_exportable_option_keys();
		$data = array(
			'_meta' => array(
				'plugin'   => 'dantian-policy-management',
				'version'  => DPMA_VERSION,
				'exported' => gmdate( 'c' ),
				'site'     => get_bloginfo( 'name' ),
				// The importer compares this to its own home URL to tell a restore
				// from a copy of another site, whose IDs mean something else here.
				'home'     => home_url(),
			),
		);

		// One query for every key not already in the cache (most exportable
		// options are not autoloaded), instead of one miss per key below.
		wp_prime_option_caches( $keys );
		foreach ( $keys as $key ) {
			$data['settings'][ $key ] = get_option( $key );
		}

		$filename = 'dpma-settings-' . gmdate( 'Y-m-d' ) . '.json';

		nocache_headers();
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: ' . \Dpma\Response_Body::content_disposition( 'attachment', $filename ) );

		// Sends the JSON content type, encodes and ends the request.
		wp_send_json( $data, null, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Maximum accepted size for an uploaded settings JSON file.
	 *
	 * Settings exports are small by nature — even a fully populated install
	 * fits well under 256 KB. Capping the read bounds an attacker who
	 * controls the upload from forcing the server to decode a multi-megabyte
	 * JSON payload (parser DoS).
	 */
	private const SETTINGS_IMPORT_MAX_BYTES = 262144; // 256 KB

	/**
	 * How many rejected keys the import's audit-log entry names; the entry also
	 * carries the total, so a file of thousands of unknown keys cannot bloat it.
	 */
	private const SETTINGS_IMPORT_LOGGED_REJECTED_KEYS = 50;

	/**
	 * Record one key the import refused, for the audit-log entry.
	 *
	 * The key comes from the uploaded file, so it is sanitised before it is stored
	 * (F-S21-03): a non-string key (a JSON list index) is named by a placeholder, a
	 * key with nothing printable left by another, and the list stops growing at
	 * {@see self::SETTINGS_IMPORT_LOGGED_REJECTED_KEYS} while the count keeps going.
	 *
	 * @param array<int,string> $names Names recorded so far.
	 * @param int               $total Every key refused so far.
	 * @param mixed             $key   The refused key as the file wrote it.
	 */
	private static function note_rejected_import_key( array &$names, int &$total, $key ): void {
		++$total;
		if ( count( $names ) >= self::SETTINGS_IMPORT_LOGGED_REJECTED_KEYS ) {
			return;
		}

		if ( ! is_string( $key ) ) {
			$names[] = '(non-string-key)';
			return;
		}

		$clean   = sanitize_key( $key );
		$names[] = '' !== $clean ? $clean : '(unprintable-key)';
	}

	/**
	 * Decide whether an imported option value should be applied.
	 *
	 * Mirrors the setup wizard's `save_step_content_types()` guard
	 * (`if ( '' !== $value )`) for the same set of system slug options.
	 * These options back live taxonomy/CPT registrations
	 * (`[dpma_docs]`, the document-view TOC); overwriting one with an
	 * empty string silently breaks those surfaces site-wide. A blank
	 * value in an otherwise well-formed export is treated as "no value
	 * to import" for these keys rather than "clear this setting".
	 *
	 * Pure logic — no WordPress calls — so it is unit-testable in
	 * isolation from the rest of the import pipeline.
	 *
	 * @param string $key   Option key (already allowlist-checked by the caller).
	 * @param mixed  $value Sanitized value about to be written.
	 * @return bool True if the value should be written via update_option().
	 */
	public static function should_apply_imported_option( string $key, $value ): bool {
		$protected_slug_keys = array(
			'dpma_document_cpt',
			'dpma_faq_cpt',
			'dpma_document_type_tax',
			'dpma_document_category_tax',
			'dpma_document_tag_tax',
		);

		if ( in_array( $key, $protected_slug_keys, true ) && '' === (string) $value ) {
			return false;
		}

		return true;
	}

	/**
	 * Key prefixes an import never writes: the uninstall data-removal switches,
	 * including any added later.
	 *
	 * @var string[]
	 */
	private const IMPORT_WITHHELD_PREFIXES = array(
		'dpma_uninstall_remove_',
	);

	/**
	 * Whether an option is never written by an import, though it is exported.
	 *
	 * D-1 — the withheld set follows the administrator-only declaration
	 * ({@see Settings_Policy::ADMIN_ONLY_OPTIONS}), not a list of its own:
	 *
	 * - the exposure and destructive classes ({@see Settings_Policy::IMPORT_WITHHELD_CLASSES})
	 *   are withheld from every import: anonymous REST access, guest
	 *   visibility, the default confidentiality level and Target Audience, page
	 *   gating and its rules, search suggestions drawn from other visitors'
	 *   searches, and the `dpma_uninstall_remove_*` switches. A settings file
	 *   passed around or restored from an old backup would otherwise open
	 *   content to visitors or arm deletion of the site's data silently;
	 * - defence in depth: an import run by a user without `manage_options`
	 *   withholds every administrator-only option. The only caller,
	 *   {@see self::handle_import_settings()}, is `manage_options`-only, so that
	 *   clause is not reached today; it keeps administrator-only options out of
	 *   a lesser user's import should the handler's gate ever be widened to
	 *   `dpma_manage_settings`.
	 *
	 * They stay in the export (so a backup records them); the importer leaves
	 * the live value alone and names them, and an administrator sets them on the
	 * Settings page.
	 *
	 * @param string $key Option key.
	 * @return bool True when the importer must not write it.
	 */
	public static function is_withheld_from_import( string $key ): bool {
		if ( in_array( Settings_Policy::class_of( $key ), Settings_Policy::IMPORT_WITHHELD_CLASSES, true ) ) {
			return true;
		}

		foreach ( self::IMPORT_WITHHELD_PREFIXES as $prefix ) {
			if ( 0 === strpos( $key, $prefix ) ) {
				return true;
			}
		}

		return Settings_Policy::is_admin_only( $key ) && ! current_user_can( 'manage_options' );
	}

	/**
	 * What the withheld-settings notice calls each withheld option.
	 *
	 * Every option of a class an import withholds has a label here (a unit
	 * guard holds it so), and the uninstall switches share one.
	 *
	 * @return array<string,string> Option key => label.
	 */
	public static function import_withheld_labels(): array {
		$uninstall = __( 'The uninstall data-removal switches', 'dantian-policy-management' );

		return array(
			'dpma_rest_allow_anonymous'            => __( 'Anonymous REST API access', 'dantian-policy-management' ),
			'dpma_hide_documents_from_guests'      => __( 'Hide documents from guests', 'dantian-policy-management' ),
			'dpma_default_confidentiality_level'   => __( 'Default confidentiality level', 'dantian-policy-management' ),
			'dpma_default_target_audience'         => __( 'Default Target Audience', 'dantian-policy-management' ),
			'dpma_enable_page_gating'              => __( 'Page Gating', 'dantian-policy-management' ),
			'dpma_page_gating_rules'               => __( 'Page Gating rules', 'dantian-policy-management' ),
			'dpma_search_suggest_from_log'         => __( 'Suggest from search history', 'dantian-policy-management' ),
			'dpma_uninstall_remove_data'           => $uninstall,
			'dpma_uninstall_remove_config'         => $uninstall,
		);
	}

	/**
	 * The notice's list for the options an import withheld, each named once.
	 *
	 * An option with no label of its own (an administrator-only setting
	 * withheld from an import by a user without `manage_options`) is counted
	 * under one line.
	 *
	 * @param string[] $keys Withheld option keys, as queued by the importer.
	 * @return string[] Labels.
	 */
	private static function import_withheld_notice_labels( array $keys ): array {
		$labels = self::import_withheld_labels();
		$named  = array();
		$other  = false;
		foreach ( $keys as $key ) {
			if ( isset( $labels[ $key ] ) ) {
				$named[] = $labels[ $key ];
			} elseif ( self::is_withheld_from_import( $key ) ) {
				$other = true;
			}
		}

		$named = array_values( array_unique( $named ) );
		if ( $other ) {
			$named[] = __( 'Other settings only an administrator can change', 'dantian-policy-management' );
		}

		return $named;
	}

	/**
	 * Whether an imported value differs from the one the site holds.
	 *
	 * A value comparison, not a truthiness test: two different non-empty values of
	 * an enum switch (the default confidentiality level) both read as "on". Empty
	 * forms of a switch — false, null, '', 0 and '0' — are one and the same "off",
	 * so a file that agrees with a site that never saved the option is not a
	 * difference. Arrays and objects compare by their serialised form.
	 *
	 * @param mixed $imported Value from the file.
	 * @param mixed $current  Value this site holds now.
	 * @return bool
	 */
	public static function import_value_differs( $imported, $current ): bool {
		if ( ( is_scalar( $imported ) || null === $imported ) && ( is_scalar( $current ) || null === $current ) ) {
			return self::switch_form( $imported ) !== self::switch_form( $current );
		}

		return maybe_serialize( $imported ) !== maybe_serialize( $current );
	}

	/**
	 * Normalise a scalar switch value so every "off" form compares equal.
	 *
	 * @param scalar|null $value Switch value.
	 * @return string
	 */
	private static function switch_form( $value ): string {
		if ( false === $value || null === $value || '' === $value || 0 === $value || '0' === $value ) {
			return '';
		}

		return (string) $value;
	}

	/**
	 * Collection and retention settings an import applies, but reports. Every key
	 * here has a label in {@see self::import_collection_labels()}.
	 *
	 * @var string[]
	 */
	private const IMPORT_COLLECTION_OPTIONS = array(
		'dpma_enable_search_logging',
		'dpma_readtime_telemetry_enabled',
		'dpma_enable_view_logging',
		'dpma_view_log_user_id',
		'dpma_search_log_user_id',
		'dpma_record_ack_ip',
		'dpma_enable_pdf_download_tracking',
		'dpma_faq_feedback_store_ip',
		'dpma_analytics_excluded_roles',
		'dpma_ack_retention_days',
		'dpma_edit_suggestions_retention_days',
		'dpma_faq_feedback_retention_days',
		'dpma_pdf_downloads_retention_days',
		'dpma_search_log_retention_days',
		'dpma_view_log_retention_days',
		'dpma_event_log_retention_days',
	);

	/**
	 * Whether an option is a collection or retention setting the import reports.
	 *
	 * @param string $key Option key.
	 * @return bool
	 */
	public static function is_import_collection_option( string $key ): bool {
		return in_array( $key, self::IMPORT_COLLECTION_OPTIONS, true );
	}

	/**
	 * Collection and retention settings an import applies, but reports.
	 *
	 * Unlike the exposure switches these are ordinary configuration, so a restore
	 * must still bring them back. But a file from elsewhere can also switch on
	 * recording of search terms, viewer identities or IP addresses, or keep that
	 * data longer, without anyone choosing it on this site. The importer applies
	 * them, then lists each one switched on or kept longer in a notice. The label
	 * is what the notice shows; the keys are also the only values the notice will
	 * read back from the server-side notice queued for the redirect.
	 *
	 * @return array<string,string> Option key => label.
	 */
	public static function import_collection_labels(): array {
		return array(
			'dpma_enable_search_logging'           => __( 'Log search terms', 'dantian-policy-management' ),
			'dpma_readtime_telemetry_enabled'      => __( 'Record reading time', 'dantian-policy-management' ),
			'dpma_enable_view_logging'             => __( 'Log document views', 'dantian-policy-management' ),
			'dpma_view_log_user_id'                => __( 'Record who viewed a document', 'dantian-policy-management' ),
			'dpma_search_log_user_id'              => __( 'Record who ran a search', 'dantian-policy-management' ),
			'dpma_record_ack_ip'                   => __( 'Record IP addresses on acknowledgements', 'dantian-policy-management' ),
			'dpma_enable_pdf_download_tracking'    => __( 'Track PDF downloads', 'dantian-policy-management' ),
			'dpma_faq_feedback_store_ip'           => __( 'Store IP addresses with FAQ feedback', 'dantian-policy-management' ),
			'dpma_analytics_excluded_roles'        => __( 'Roles left out of analytics', 'dantian-policy-management' ),
			'dpma_ack_retention_days'              => __( 'Keep acknowledgement records for', 'dantian-policy-management' ),
			'dpma_edit_suggestions_retention_days' => __( 'Keep edit suggestions for', 'dantian-policy-management' ),
			'dpma_faq_feedback_retention_days'     => __( 'Keep FAQ feedback for', 'dantian-policy-management' ),
			'dpma_pdf_downloads_retention_days'    => __( 'Keep PDF download records for', 'dantian-policy-management' ),
			'dpma_search_log_retention_days'       => __( 'Keep the search log for', 'dantian-policy-management' ),
			'dpma_view_log_retention_days'         => __( 'Keep the view log for', 'dantian-policy-management' ),
			'dpma_event_log_retention_days'        => __( 'Keep the event log for', 'dantian-policy-management' ),
		);
	}

	/**
	 * Whether a collection option is a retention window in days.
	 *
	 * @param string $key Option key.
	 * @return bool
	 */
	private static function is_retention_option( string $key ): bool {
		return '_retention_days' === substr( $key, -15 );
	}

	/**
	 * Whether an imported collection or retention value widens what is recorded.
	 *
	 * Value-based, not a truthiness test of the file:
	 * - an on/off collection switch widens when it goes from off to on;
	 * - a retention window widens when it gets longer, where 0 means "keep
	 *   indefinitely" and so is longer than any number of days;
	 * - the roles left out of analytics widen when a role that was excluded no
	 *   longer is.
	 * Anything else is not a collection setting and never widens.
	 *
	 * Pure logic — no WordPress calls.
	 *
	 * @param string $key       Option key.
	 * @param mixed  $new_value Sanitized value about to be written.
	 * @param mixed  $old_value Value this site holds now (for a retention window, the
	 *                          effective number of days).
	 * @return bool
	 */
	public static function import_widens_collection( string $key, $new_value, $old_value ): bool {
		if ( 'dpma_analytics_excluded_roles' === $key ) {
			return array() !== array_diff( (array) $old_value, (array) $new_value );
		}

		if ( ! self::is_import_collection_option( $key ) ) {
			return false;
		}

		if ( self::is_retention_option( $key ) ) {
			$new_days = (int) $new_value;
			$old_days = (int) $old_value;
			$new_days = 0 === $new_days ? PHP_INT_MAX : $new_days;
			$old_days = 0 === $old_days ? PHP_INT_MAX : $old_days;
			return $new_days > $old_days;
		}

		return '' !== self::switch_form( is_scalar( $new_value ) ? $new_value : null ) && '' === self::switch_form( is_scalar( $old_value ) ? $old_value : null );
	}

	/**
	 * Options whose sanitizer reads a value without a `[__present]` marker as
	 * "this form did not render the control" and returns the stored value.
	 *
	 * @var string[]
	 */
	private const PRESENCE_MARKED_OPTIONS = array(
		'dpma_doctype_suggestion_roles',
	);

	/**
	 * Mark an imported value as a complete write for presence-gated options.
	 *
	 * An export holds the stored, already-clean value, which has no
	 * `[__present]` marker. The option's sanitizer takes a marker-less array
	 * for a partial form post from another settings tab and keeps the stored
	 * value, so the imported matrix was thrown away while the import reported
	 * success. Programmatic writers carry the marker (the setup wizard does);
	 * the import is one, so it adds it here. The sanitizer strips it on output.
	 *
	 * Pure logic — no WordPress calls.
	 *
	 * @param string $key   Option key (already allowlist-checked by the caller).
	 * @param mixed  $value Decoded value from the export file.
	 * @return mixed The value, with the marker added for presence-gated array options.
	 */
	public static function mark_imported_value( string $key, $value ) {
		if ( is_array( $value ) && in_array( $key, self::PRESENCE_MARKED_OPTIONS, true ) ) {
			$value['__present'] = '1';
		}

		return $value;
	}

	/**
	 * Options that hold user IDs. A user ID means a different person on each site,
	 * so these are not imported from a file that came from another site.
	 *
	 * @var string[]
	 */
	private const USER_ID_OPTIONS = array(
		'dpma_document_owner_assignments',
	);

	/**
	 * Check an imported value against THIS site before it is written.
	 *
	 * An export carries pointers that only mean something on the site that made
	 * it — the Document Hub page is a post ID, and the content-type and taxonomy
	 * slugs name where this site's documents live. Restoring a file from another
	 * site would point the Hub at an unrelated post, and hide every existing
	 * document if the type slug changed (posts are not migrated). The page gating
	 * rules also name pages, but they are withheld from every import
	 * ({@see self::is_withheld_from_import()}) and never reach this check. So:
	 *
	 * - the Hub page must be a page;
	 * - a content-type or taxonomy slug is not changed while content exists
	 *   under the current one.
	 *
	 * A user ID cannot be checked at all: the sanitizer only asks whether the user
	 * exists here, and an ID that exists here but means someone else passes. So the options in {@see self::USER_ID_OPTIONS} (the
	 * document owner assignments) are left out of a file from another site; a
	 * restore on the same site brings them back.
	 *
	 * @param string $key             Option key (already allowlist-checked by the caller).
	 * @param mixed  $value           Sanitized value about to be written.
	 * @param bool   $from_other_site Whether the file was exported from a different site
	 *                                (see {@see self::export_is_from_other_site()}).
	 * @return array{apply:bool,value:mixed,dropped:string[]} Whether to write, the value to write,
	 *         and what was left out (option keys; a rule is `option[index]`).
	 */
	public static function check_site_bound_import_value( string $key, $value, bool $from_other_site = false ): array {
		if ( $from_other_site && in_array( $key, self::USER_ID_OPTIONS, true ) ) {
			return array(
				'apply'   => false,
				'value'   => $value,
				'dropped' => array( $key ),
			);
		}

		// The option keys that name the site's document type, FAQ type or taxonomies.
		// Changing one re-points the plugin at content that lives under the old name.
		if ( in_array( $key, Content_Keys::options(), true ) ) {
			$current = Content_Keys::get( $key );
			if ( is_string( $value ) && $value !== $current && self::identity_has_content( $key, $current ) ) {
				return array(
					'apply'   => false,
					'value'   => $value,
					'dropped' => array( $key ),
				);
			}
			return array(
				'apply'   => true,
				'value'   => $value,
				'dropped' => array(),
			);
		}

		if ( 'dpma_hub_page' === $key ) {
			// The same rule options.php applies on save (F-S12-05): a page, or unset.
			$page_id = is_scalar( $value ) ? absint( $value ) : 0;
			if ( $page_id > 0 && 0 === self::sanitize_hub_page( $page_id ) ) {
				return array(
					'apply'   => false,
					'value'   => $value,
					'dropped' => array( $key ),
				);
			}
		}

		return array(
			'apply'   => true,
			'value'   => $value,
			'dropped' => array(),
		);
	}

	/**
	 * Whether content exists under the content type or taxonomy an identity
	 * option currently names.
	 *
	 * @param string $key     Identity option key (see {@see Content_Keys::options()}).
	 * @param string $current The slug the option holds on this site now.
	 * @return bool
	 */
	private static function identity_has_content( string $key, string $current ): bool {
		if ( '' === $current ) {
			return false;
		}

		if ( 'dpma_document_cpt' === $key || 'dpma_faq_cpt' === $key ) {
			$counts = wp_count_posts( $current );
			return array_sum( array_map( 'intval', (array) $counts ) ) > 0;
		}

		$terms = wp_count_terms(
			array(
				'taxonomy'   => $current,
				'hide_empty' => false,
			)
		);

		return ! is_wp_error( $terms ) && (int) $terms > 0;
	}

	/**
	 * Whether an export file came from a different site than this one.
	 *
	 * Exports record the home URL (older ones only the site title); a file that
	 * records neither is treated as the same site, since nothing can be shown.
	 *
	 * @param array<string,mixed> $meta The file's `_meta` block.
	 * @return bool
	 */
	public static function export_is_from_other_site( array $meta ): bool {
		if ( ! empty( $meta['home'] ) && is_string( $meta['home'] ) ) {
			return untrailingslashit( $meta['home'] ) !== untrailingslashit( home_url() );
		}

		return ! empty( $meta['site'] ) && is_string( $meta['site'] ) && get_bloginfo( 'name' ) !== $meta['site'];
	}

	/**
	 * Handle settings import from uploaded JSON file.
	 *
	 * Security contract (S1 remediation, 2026-05-18):
	 *
	 * - Nonce and capability checked first in this handler (the
	 *   dpma_import_settings nonce, then current_user_can manage_options).
	 * - Upload file is required to pass `is_uploaded_file()` so attackers
	 *   cannot point us at an arbitrary server path via tmp_name forgery.
	 * - Read is capped at {@see self::SETTINGS_IMPORT_MAX_BYTES} to bound
	 *   the JSON parser's worst case.
	 * - Each imported option key MUST appear in
	 *   {@see self::get_exportable_option_keys()} — the export-side
	 *   allowlist is reused as the import-side allowlist.
	 * - The settings an import withholds (the exposure and data-deletion
	 *   switches; see {@see self::is_withheld_from_import()}) are exported but
	 *   never written. The same method also withholds every administrator-only
	 *   setting from a user without `manage_options`, as defence in depth: this
	 *   handler is `manage_options`-only, so that clause only matters should the
	 *   gate above ever be widened.
	 * - Each value is routed through the registered `sanitize_option_{key}`
	 *   filter so the same sanitize callback `register_setting()` runs in
	 *   the normal UI save path also runs here. Without this, an admin
	 *   with the same cap could write an option value the UI would have
	 *   rejected (e.g. unsanitised HTML into a text-only field, an array
	 *   into a scalar option). The sanitizer is applied before the
	 *   should_apply_imported_option() guard needs the clean value, and
	 *   update_option() then runs it a second time, because core's
	 *   update_option() calls sanitize_option() itself. Sanitizers
	 *   therefore have to be idempotent, and an option whose sanitizer
	 *   treats a value without a presence marker as "partial form post"
	 *   gets that marker from {@see self::mark_imported_value()}: an
	 *   import carries the whole value, not a partial form.
	 *
	 * Side effects: writes 0..N rows in `wp_options`, fires
	 * `update_option_{key}` for each. No external HTTP calls. No DB
	 * writes outside `wp_options`. Redirects on success or any failure;
	 * never returns to the caller.
	 *
	 * Callers: `admin_post_dpma_import_settings` (wp-admin/admin-post.php
	 * via the Tools page form).
	 */
	public function handle_import_settings(): void {
		check_admin_referer( 'dpma_import_settings', '_dpma_import_settings_nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			Refusal::deny( __( 'You do not have permission to perform this action.', 'dantian-policy-management' ) );
		}

		$redirect_url = admin_url( 'admin.php?page=dpma-tools' );

		if ( ! isset( $_FILES['dpma_import_file'] ) || ! isset( $_FILES['dpma_import_file']['error'] ) || UPLOAD_ERR_OK !== (int) $_FILES['dpma_import_file']['error'] ) {
			self::queue_import_result( 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		// F-S9-03: $_FILES is never slashed, so the path is read without wp_unslash() (that would
		// strip a Windows path's backslashes); is_uploaded_file() proves PHP received it in this request.
		$tmp_file = isset( $_FILES['dpma_import_file']['tmp_name'] ) && is_string( $_FILES['dpma_import_file']['tmp_name'] ) ? sanitize_text_field( $_FILES['dpma_import_file']['tmp_name'] ) : '';
		if ( '' === $tmp_file || ! is_uploaded_file( $tmp_file ) ) {
			self::queue_import_result( 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		// Reject implausibly large uploads BEFORE reading them. A
		// settings export is small; multi-megabyte payloads are either
		// corrupt or hostile.
		$reported_size = isset( $_FILES['dpma_import_file']['size'] )
			? (int) $_FILES['dpma_import_file']['size']
			: 0;
		if ( $reported_size > self::SETTINGS_IMPORT_MAX_BYTES ) {
			self::queue_import_result( 'too_large' );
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
			self::queue_import_result( 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		// Belt and braces: even if the reported $_FILES size lied, refuse a
		// buffer over the cap before json_decode().
		if ( strlen( $contents ) > self::SETTINGS_IMPORT_MAX_BYTES ) {
			self::queue_import_result( 'too_large' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$data = json_decode( $contents, true );

		if ( ! is_array( $data ) || empty( $data['_meta']['plugin'] ) || 'dantian-policy-management' !== $data['_meta']['plugin'] ) {
			self::queue_import_result( 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		if ( empty( $data['settings'] ) || ! is_array( $data['settings'] ) ) {
			self::queue_import_result( 'error' );
			wp_safe_redirect( $redirect_url );
			exit;
		}

		$allowed_keys = array_flip( $this->get_exportable_option_keys() );

		// The mirror of the export path: one query for every incoming key not
		// already cached (most are not autoloaded), instead of a miss on each
		// get_option()/update_option() in the loop below.
		wp_prime_option_caches( array_map( 'strval', array_keys( array_intersect_key( $data['settings'], $allowed_keys ) ) ) );

		// Decided before the first write: a user ID in a file from another site names
		// a different person here, so those options are not applied.
		$from_other_site = self::export_is_from_other_site( (array) $data['_meta'] );

		$imported_count = 0;
		$rejected_keys  = array();
		$rejected_count = 0;
		$skipped_keys   = array();
		$withheld_keys  = array();
		$changed_keys   = array();
		$collection_keys = array();

		// Apply in the export list's order, not the file's: a sanitizer that judges
		// one option against another (the owner assignments against the allowed
		// owner roles, F-S14-08) must see the sibling restored first, whatever
		// order an older export file wrote them in. Unknown keys follow.
		$in_order = array_replace( array_intersect_key( $allowed_keys, $data['settings'] ), $data['settings'] );

		foreach ( $in_order as $key => $value ) {
			if ( ! is_string( $key ) || ! isset( $allowed_keys[ $key ] ) ) {
				self::note_rejected_import_key( $rejected_keys, $rejected_count, $key );
				continue;
			}

			// F06-08 / D-1 — the withheld settings are exported but never
			// imported; see is_withheld_from_import().
			if ( self::is_withheld_from_import( $key ) ) {
				// A file that agrees with the live value changes nothing; only a
				// difference is worth a warning.
				if ( self::import_value_differs( $value, get_option( $key ) ) ) {
					$withheld_keys[] = $key;
				}
				continue;
			}

			// Apply the SAME sanitize callback that register_setting()
			// installed on the normal save path: core's sanitize_option()
			// runs the `sanitize_option_{$option_name}` filter internally
			// (wp-includes/formatting.php) for non-core option names. If
			// no register_setting() declared a sanitizer for $key, the
			// filter is a no-op and the raw decoded value passes
			// through — but $key is allowlisted, so an unsanitised
			// pass-through cannot ship a key we did not intend to
			// accept. update_option() below sanitizes again (core calls
			// sanitize_option() inside it), so sanitizers must be idempotent.
			$sanitized = sanitize_option( $key, self::mark_imported_value( $key, $value ) );

			if ( ! self::should_apply_imported_option( $key, $sanitized ) ) {
				self::note_rejected_import_key( $rejected_keys, $rejected_count, $key );
				continue;
			}

			// Pointers that only mean something on the site that exported them are
			// checked against this one; what does not resolve is left out and named.
			$checked      = self::check_site_bound_import_value( $key, $sanitized, $from_other_site );
			$skipped_keys = array_merge( $skipped_keys, $checked['dropped'] );
			if ( ! $checked['apply'] ) {
				continue;
			}
			$sanitized = $checked['value'];

			// update_option() returns false when the stored value already
			// equals the imported one (or the write failed), so the count is
			// the number of settings the import actually changed.
			// A collection or retention setting is applied like any other; what it
			// held before is read first so the notice can say it was widened.
			$previous = null;
			if ( self::is_import_collection_option( $key ) ) {
				$previous = self::is_retention_option( $key ) ? \Dpma\Cron::retention_days( $key ) : get_option( $key );
			}

			if ( update_option( $key, $sanitized ) ) {
				++$imported_count;
				$changed_keys[] = $key;
				if ( null !== $previous && self::import_widens_collection( $key, $sanitized, $previous ) ) {
					$collection_keys[] = $key;
				}
			}
		}

		// Operator-facing audit trail. Useful when a re-imported export
		// turns out to have dropped or transformed a setting the
		// operator expected to round-trip unchanged.
		\Dpma\Event_Log::info(
			'settings_import',
			// The importing user is the actor: the event's user_id column.
			array(
				'imported_count' => $imported_count,
				'rejected_keys'  => $rejected_keys,
				'rejected_count' => $rejected_count,
				'skipped_keys'   => $skipped_keys,
				'withheld_keys'  => $withheld_keys,
				'changed_keys'   => $changed_keys,
			)
		);

		$notes = array();
		if ( ! empty( $skipped_keys ) ) {
			$notes[] = 'skipped';
		}
		if ( ! empty( $withheld_keys ) ) {
			$notes[] = 'withheld';
		}
		if ( ! empty( $collection_keys ) ) {
			$notes[] = 'collection';
		}
		if ( $from_other_site ) {
			$notes[] = 'other_site';
		}

		// Kept on the server and shown once on the plain Tools URL: the result is
		// never text a link can supply.
		self::queue_import_result( 'success', $notes, $collection_keys, $withheld_keys );
		wp_safe_redirect( $redirect_url );
		exit;
	}

	/**
	 * Park a settings import's outcome for the Tools screen's next render.
	 *
	 * @param string   $status     'success', 'error' or 'too_large'.
	 * @param string[] $notes      Note names, from the importer's fixed list.
	 * @param string[] $collection Option keys the import widened collection for.
	 * @param string[] $withheld   Option keys the import withheld that the file would have changed.
	 */
	private static function queue_import_result( string $status, array $notes = array(), array $collection = array(), array $withheld = array() ): void {
		$args = array();
		if ( array() !== $notes ) {
			$args['notes'] = array_values( $notes );
		}
		if ( array() !== $collection ) {
			$args['collection'] = array_values( $collection );
		}
		if ( array() !== $withheld ) {
			$args['withheld'] = array_values( $withheld );
		}
		// Its own screen id: the file-import tool on this screen takes 'dpma-tools'.
		Redirect_Notice::queue( 'dpma-tools-settings-import', $status, $args );
	}

	/**
	 * The string entries of one list in a queued notice's args.
	 *
	 * @param array<string, mixed> $args Args from Redirect_Notice::take().
	 * @param string               $key  'notes', 'collection' or 'withheld'.
	 * @return string[]
	 */
	private static function import_notice_strings( array $args, string $key ): array {
		$list = isset( $args[ $key ] ) && is_array( $args[ $key ] ) ? $args[ $key ] : array();
		return array_values( array_filter( $list, 'is_string' ) );
	}

	/**
	 * Render dedicated Page Gating settings page.
	 *
	 * Moved from the former Compliance settings tab in Phase D (admin menu restructure).
	 * Uses the same option group as the main settings form so options.php
	 * handles the save with no extra registration.
	 */
	public function render_page_gating_page(): void {
		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			Refusal::deny( __( 'You do not have permission to access this page.', 'dantian-policy-management' ) );
		}
		?>
		<div class="wrap dpma-settings-wrap dpma-admin-root">
			<h1><?php esc_html_e( 'Page Gating', 'dantian-policy-management' ); ?></h1>

			<?php
			$this->restore_settings_errors( self::PAGE_GATING_NOTICE_SCREEN );
			settings_errors();
			?>

			<?php
			// F-S4-05: "custom" — page-gating.js owns this form's unsaved-changes
			// guard (its rules are staged into hidden inputs, which fire no input
			// events), so the generic settings guard stands aside.
			?>
			<form method="post" action="options.php" data-dpma-dirty-guard="custom">
				<?php settings_fields( 'dpma_page_gating_group' ); // R1: own group — this form renders only the gating section; posting the shared group null-wrote every other setting. ?>
				<?php $this->render_settings_sections( array( 'dpma_page_gating_section' ), 'dpma-page-gating' ); ?>
				<?php
				// D-02 — the rules are administrator-only: a delegated manager sees them read-only, with nothing to save.
				if ( current_user_can( 'manage_options' ) ) {
					submit_button();
				}
				?>
			</form>
		</div>
		<?php
		// F4-12 — the print_settings_tabs_styles()/_script() pair that stood here
		// moved to Settings::enqueue_settings_shell_assets() on
		// admin_enqueue_scripts. A body-render enqueue lands after <head> is
		// printed; this screen is in TABS_SHELL_SCREENS.
	}

	/**
	 * Settle every Tools tab into one shape, whatever an extension registered.
	 *
	 * An extension may add a tab as a bare label string, or as an array with a
	 * `label` and a `group`. Either key can be missing or not a string. The label
	 * falls back to the tab id and the group to 'advanced', so the nav and the
	 * panel loops read the same definition and a label-less tab can no longer be
	 * printed as "Array".
	 *
	 * A tab may also say `'lazy' => true` (the lazy-tab contract, shared with the
	 * Analytics shell): its panel is built only while it is the requested tab
	 * (`?tab=<id>`), and is otherwise a plain link to that URL. Anything but a literal
	 * true leaves the tab eager.
	 *
	 * Pure logic — no WordPress calls.
	 *
	 * @param array<int|string, mixed> $tabs Tab id => label or tab definition.
	 * @return array<int|string, array{label:string,group:string,lazy:bool}>
	 */
	public static function normalise_tools_tabs( array $tabs ): array {
		$normalised = array();
		foreach ( $tabs as $tab_id => $tab_def ) {
			$lazy = false;
			if ( is_array( $tab_def ) ) {
				$label = isset( $tab_def['label'] ) && is_string( $tab_def['label'] ) && '' !== $tab_def['label'] ? $tab_def['label'] : (string) $tab_id;
				$group = isset( $tab_def['group'] ) && is_string( $tab_def['group'] ) ? $tab_def['group'] : 'advanced';
				$lazy  = isset( $tab_def['lazy'] ) && true === $tab_def['lazy'];
			} else {
				$label = is_scalar( $tab_def ) ? (string) $tab_def : (string) $tab_id;
				$group = 'advanced';
			}
			$normalised[ $tab_id ] = array(
				'label' => $label,
				'group' => $group,
				'lazy'  => $lazy,
			);
		}

		return $normalised;
	}

	/**
	 * The tab this user last opened on a shell screen, or '' when none is stored.
	 *
	 * Core's user settings own the storage: settings-tabs.js writes the tab with
	 * setUserSetting() (the `wp-settings-<uid>` cookie, which core folds into the
	 * `wp_user-settings` user option), and core reads it back here. No plugin
	 * option, meta key or cookie is added. The value is only ever compared with
	 * the screen's own tab ids, never used as a path, query or markup.
	 *
	 * @param string $storage_key The container's data-storage-key.
	 * @return string The stored tab id (ASCII letters, digits, `_`, `-`), or ''.
	 */
	public static function remembered_tab( string $storage_key ): string {
		if ( ! function_exists( 'get_user_setting' ) ) {
			return '';
		}

		$stored = get_user_setting( 'dpma_tab_' . $storage_key, '' );

		return is_string( $stored ) ? (string) preg_replace( '/[^A-Za-z0-9_-]/', '', $stored ) : '';
	}

	/**
	 * The Tools tab the request opens: the requested one when it exists, else the tab
	 * this user last opened, else the first.
	 *
	 * The server decides, so it knows which lazy panel to build, and renders that tab
	 * active; settings-tabs.js keeps what the server chose and never restores a tab of
	 * its own. A remembered tab is restored only when its panel is built on a plain
	 * visit: a lazy tab opens through its own `?tab=` URL, so it is never picked from
	 * memory (an extension that builds a lazy tab reads that URL, not the stored choice).
	 *
	 * Pure logic — no WordPress calls.
	 *
	 * @param array<int|string, mixed> $tabs       Normalised tab map (see normalise_tools_tabs()).
	 * @param string                   $requested  The `tab` query value ('' when absent).
	 * @param string                   $remembered The stored tab id ('' when none).
	 * @return string A tab id, or '' when there are no tabs.
	 */
	public static function resolve_requested_tools_tab( array $tabs, string $requested, string $remembered = '' ): string {
		$ids = array_map( 'strval', array_keys( $tabs ) );
		if ( in_array( $requested, $ids, true ) ) {
			return $requested;
		}

		if ( '' !== $remembered && in_array( $remembered, $ids, true ) && empty( $tabs[ $remembered ]['lazy'] ) ) {
			return $remembered;
		}

		return $ids[0] ?? '';
	}

	/**
	 * The real URL of a Tools tab: where a lazy tab's placeholder link goes, and
	 * where settings-tabs.js navigates when a not-yet-built tab is opened.
	 *
	 * @param string $tab_id Tab id.
	 * @return string
	 */
	private static function tools_tab_url( string $tab_id ): string {
		return add_query_arg(
			array(
				'page' => 'dpma-tools',
				'tab'  => $tab_id,
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Print the stand-in for a lazy tab that is not the open one.
	 *
	 * The link is the no-JS way in; with JS, settings-tabs.js reads the same URL from
	 * the section's `data-dpma-lazy-href` and navigates when the tab is chosen.
	 *
	 * @param string $label Tab label.
	 * @param string $url   The tab's real URL.
	 */
	private static function render_lazy_tab_placeholder( string $label, string $url ): void {
		?>
		<p class="dpma-lazy-tab-link">
			<a href="<?php echo esc_url( $url ); ?>">
				<?php
				printf(
					/* translators: %s: name of the tab */
					esc_html__( 'Open %s', 'dantian-policy-management' ),
					esc_html( $label )
				);
				?>
			</a>
		</p>
		<?php
	}

	/**
	 * Render dedicated tools page.
	 */
	public function render_tools_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			Refusal::deny( __( 'You do not have permission to access this page.', 'dantian-policy-management' ) );
		}

		// UX review 2026-05-19 Tier-3 Bundle B — 2E-026: base tabs declare
		// section-group membership via `_group` key so the vertical nav can
		// render dividers between the SETTINGS and IMPORT groups. An extension
		// injects into these groups through the dpma_tools_tabs filter (a tab's
		// 'group' key).
		$tabs = array(
			// 2E-014: this tab does BOTH import and export of plugin settings
			// (JSON backup/restore), so "Import / Export" duplicated the group's
			// own "IMPORT" band header immediately above it. Renamed to what the
			// tab actually does; slug stays `import-export` (deep-linked
			// elsewhere). It is the settings
			// counterpart to the content importers (the CSV importers), but it is
			// not itself a content import, so PF-03 files it in its own 'settings'
			// band (first in the rail, so it stays the default active tab) rather
			// than under IMPORT.
			'import-export' => array(
				'label' => __( 'Settings Backup / Restore', 'dantian-policy-management' ),
				'group' => 'settings',
			),
		);

		// Frameworks is an Import-band tab — declared before PDF Export so the
		// rail's IMPORT group stays contiguous (a tab grouped 'import' but
		// positioned among the export tabs would split the band into two headers).
		if ( get_option( 'dpma_enable_regulatory_frameworks', false ) ) {
			$tabs['frameworks'] = array(
				// RP-7: the tab is a bulk taxonomy CSV importer, not the Framework
				// Library — name it for what it does (verb-true) so "Regulatory
				// Frameworks" doesn't read as the library surface. Tab id stays
				// `frameworks` so existing ?tab=frameworks deep-links keep working.
				'label' => __( 'Import frameworks from CSV', 'dantian-policy-management' ),
				// Import band: this tab bulk-loads / updates framework mappings; it
				// is an ingest flow, not a downloadable export.
				'group' => 'import',
				// Lazy-tab contract: the importer and the assignment export are
				// built only while this tab is the open one.
				'lazy'  => true,
			);
		}

		// Free registers only its own tabs; other code adds tabs through
		// `dpma_tools_tabs` and renders them on `dpma_tools_render_tab_content`.

		/**
		 * Filter the Tools page tab map. Extensions hook this to
		 * register additional tabs. Each tab entry can be either a plain
		 * label string (backwards-compatible) or an array with 'label'
		 * (string) and 'group' (string: 'settings'|'import', or a group of the
		 * extension's own, which prints under no band header).
		 * Tab content is rendered via the `dpma_tools_render_tab_content`
		 * action.
		 *
		 * @param array<string, string|array{label:string,group:string}> $tabs Tab id => label or tab definition.
		 */
		$tabs = apply_filters( 'dpma_tools_tabs', $tabs );

		// F-13 (2026-11-07): the data-purge and version-repair tools. They post to
		// admin-post.php, so they sit on this screen rather than beside the Save
		// button of the settings form, where a destructive action read as part of
		// that form. The tab is added AFTER the filter so it is always last: a
		// tab declared before the filter would split an extension's band (an
		// extension inserts its tabs by position) and print two headers, and a
		// first tab would become the default. It is not lazy: the outcome of a
		// purge or repair is printed by the panel, so the panel is built on every
		// load of this screen.
		$tabs['maintenance'] = array(
			'label' => __( 'Logs & Version Repair', 'dantian-policy-management' ),
			'group' => 'maintenance',
		);

		// One definition shape for both loops below (tab nav and tab panels).
		$tabs = self::normalise_tools_tabs( $tabs );

		// The open tab is decided here, from the URL, so a lazy panel is built only
		// when it is the one shown. The framework CSV import handlers redirect with
		// tab=frameworks and park their outcome in a Redirect_Notice (F-010).
		$active_tab = self::resolve_requested_tools_tab(
			$tabs,
			Request::get_key( 'tab' ),
			self::remembered_tab( 'dpma_tools_active_tab' )
		);

		?>
		<div class="wrap dpma-settings-wrap dpma-admin-root">
			<h1><?php esc_html_e( 'Dantian Policy Management Tools', 'dantian-policy-management' ); ?></h1>

			<?php
			// With Regulatory Frameworks off there is no frameworks tab to print a refused
			// import's outcome, so the screen prints it before the tab guard.
			if ( ! get_option( 'dpma_enable_regulatory_frameworks', false ) ) {
				$this->render_framework_disabled_notices();
			}
			?>

			<div class="dpma-settings-tabs dpma-settings-tabs--vertical" data-storage-key="dpma_tools_active_tab">
				<div class="dpma-tabs-nav" role="tablist" aria-orientation="vertical">
					<?php
					// UX review 2026-05-19 Tier-3 Bundle B — 2E-026: emit
					// group-divider spans between named sections so the long
					// vertical strip reads as organised categories.
					$group_labels = array(
						'settings'    => __( 'Settings', 'dantian-policy-management' ),
						'import'      => __( 'Import', 'dantian-policy-management' ),
						'maintenance' => __( 'Maintenance', 'dantian-policy-management' ),
					);
					$current_group = null;
					foreach ( $tabs as $tab_id => $tab_def ) :
						// normalise_tools_tabs() has already settled label and group.
						$label    = $tab_def['label'];
						$group    = $tab_def['group'];
						$btn_id   = 'dpma-tab-btn-' . $tab_id;
						$panel_id = 'dpma-tab-panel-' . $tab_id;
						$is_open  = (string) $tab_id === $active_tab;

						// A group of an extension's own has no band header.
						$band = $group_labels[ $group ] ?? '';
						if ( $group !== $current_group && '' !== $band ) {
							$current_group = $group;
							echo '<span class="dpma-tools-nav-group" aria-hidden="true">' . esc_html( $band ) . '</span>';
						}
						?>
						<?php /* no-js-exempt: tab switcher — every panel renders and stays visible unless the pre-paint marker is set, and that is withdrawn at load unless settings-tabs.js ran; a deferred panel carries an "Open …" link to its own URL. */ ?>
						<button type="button" id="<?php echo esc_attr( $btn_id ); ?>" class="dpma-tabs-nav__button<?php echo esc_attr( $is_open ? ' is-active' : '' ); ?>" role="tab" aria-controls="<?php echo esc_attr( $panel_id ); ?>" aria-selected="<?php echo esc_attr( $is_open ? 'true' : 'false' ); ?>" data-tab-target="<?php echo esc_attr( $panel_id ); ?>">
							<?php echo esc_html( $label ); ?>
						</button>
						<?php
					endforeach;
					?>
				</div>

				<div class="dpma-tab-panels">
					<section id="dpma-tab-panel-import-export" class="dpma-tab-panel<?php echo esc_attr( 'import-export' === $active_tab ? ' is-active' : '' ); ?>" role="tabpanel" aria-labelledby="dpma-tab-btn-import-export">
						<?php $this->render_import_export_section(); ?>
					</section>

					<?php if ( get_option( 'dpma_enable_regulatory_frameworks', false ) ) : ?>
						<?php
						$framework_deferred = ! empty( $tabs['frameworks']['lazy'] ) && 'frameworks' !== $active_tab;
						?>
					<section id="dpma-tab-panel-frameworks" class="dpma-tab-panel<?php echo esc_attr( 'frameworks' === $active_tab ? ' is-active' : '' ); ?>" role="tabpanel" aria-labelledby="dpma-tab-btn-frameworks"
						<?php if ( $framework_deferred ) : ?>
						data-dpma-lazy-href="<?php echo esc_url( self::tools_tab_url( 'frameworks' ) ); ?>"
						<?php endif; ?>
					>
						<?php if ( $framework_deferred ) : ?>
							<?php self::render_lazy_tab_placeholder( $tabs['frameworks']['label'], self::tools_tab_url( 'frameworks' ) ); ?>
						<?php else : ?>
							<?php $this->render_framework_import_section(); ?>
							<?php $this->render_framework_assignment_section(); ?>
						<?php endif; ?>
					</section>
					<?php endif; ?>

					<?php
					// Render any extension tabs registered via the
					// `dpma_tools_tabs` filter. Each handler hooks
					// `dpma_tools_render_tab_content` and matches on $tab_id.
					//
					// A tab that declared `'lazy' => true` is built only while it is the
					// open one: otherwise the section holds a link to its ?tab= URL and
					// the action does not fire for it (the lazy-tab contract).
					$builtin_tabs = array( 'import-export', 'frameworks', 'maintenance' );
					foreach ( $tabs as $tab_id => $tab_def ) {
						if ( in_array( $tab_id, $builtin_tabs, true ) ) {
							continue;
						}
						$panel_id = 'dpma-tab-panel-' . $tab_id;
						$btn_id   = 'dpma-tab-btn-' . $tab_id;
						$is_open  = (string) $tab_id === $active_tab;
						$deferred = $tab_def['lazy'] && ! $is_open;
						$section_class = $is_open ? 'dpma-tab-panel is-active' : 'dpma-tab-panel';
						if ( $deferred ) {
							printf(
								'<section id="%1$s" class="%3$s" role="tabpanel" aria-labelledby="%2$s" data-dpma-lazy-href="%4$s">',
								esc_attr( $panel_id ),
								esc_attr( $btn_id ),
								esc_attr( $section_class ),
								esc_url( self::tools_tab_url( (string) $tab_id ) )
							);
						} else {
							printf(
								'<section id="%1$s" class="%3$s" role="tabpanel" aria-labelledby="%2$s">',
								esc_attr( $panel_id ),
								esc_attr( $btn_id ),
								esc_attr( $section_class )
							);
						}
						if ( $deferred ) {
							self::render_lazy_tab_placeholder( $tab_def['label'], self::tools_tab_url( (string) $tab_id ) );
						} else {
							/**
							 * Fires inside an extension tab panel on the Tools page.
							 *
							 * @param string $tab_id The tab being rendered.
							 */
							do_action( 'dpma_tools_render_tab_content', (string) $tab_id );
						}
						echo '</section>';
					}
					?>

					<?php // F-13: the maintenance tab is last in the nav, so its panel follows the extension panels in the no-JS reading order too. ?>
					<section id="dpma-tab-panel-maintenance" class="dpma-tab-panel<?php echo esc_attr( 'maintenance' === $active_tab ? ' is-active' : '' ); ?>" role="tabpanel" aria-labelledby="dpma-tab-btn-maintenance">
						<div class="dpma-tool-panel">
							<h2 class="dpma-u-mt-0"><?php esc_html_e( 'Logs & Version Repair', 'dantian-policy-management' ); ?></h2>
							<p class="dpma-section-description"><?php esc_html_e( 'Data management and repair tools. These actions affect analytics and version metadata — use carefully.', 'dantian-policy-management' ); ?></p>
							<?php $this->render_tools_section(); ?>
						</div>
					</section>
				</div>
			</div>
		</div>
		<?php

		// F4-12 — the print_settings_tabs_styles()/_script() pair that stood here
		// moved to Settings::enqueue_settings_shell_assets() on
		// admin_enqueue_scripts. A body-render enqueue lands after <head> is
		// printed; this screen is in TABS_SHELL_SCREENS.
	}
} // end trait Settings_Import_Export_Trait
