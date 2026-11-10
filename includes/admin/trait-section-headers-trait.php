<?php
/**
 * Settings — section headers, plus the small renderers and registries that grew beside them.
 *
 * Extracted from class-settings.php — S2-4. The name records that history; the file holds:
 * - the heading/description render for every settings section (`render_*_section()`);
 * - the page-picker and colour field renderers;
 * - the email-template registry (subject keys, labels, defaults) and its settings section;
 * - the Tools section (analytics purge, version-sync repair);
 * - the export/import option allowlist.
 *
 * A split by concern waits for the god-class milestone (DECISIONS 2026-05-07).
 *
 * @see Settings_Section_Headers_Trait::get_exportable_option_keys() The export list, and the import write allowlist.
 * @see Settings_Section_Headers_Trait::get_email_template_keys()    The email-template registry (filter `dpma_email_template_keys`).
 * @see Settings_Section_Headers_Trait::render_tools_section()       Data purge and Version Repair forms.
 *
 * @package Dpma\Admin
 */

namespace Dpma\Admin;

use Dpma\Redirect_Notice;
use Dpma\User_List;
use Dpma\Visibility;

defined( 'ABSPATH' ) || exit;

// Post-redirect outcomes (purge, repair) are read from server state
// (Redirect_Notice::take()), never from the query string.
trait Settings_Section_Headers_Trait {

	/**
	 * Print the translated button labels settings-tabs.js shows on the inline
	 * confirmation of a `data-dpma-confirm` button. One helper so every
	 * destructive-action button on the settings screens carries identical,
	 * translated labels; the JS only falls back to English when they are absent.
	 */
	private function render_confirm_label_attributes(): void {
		?>
		data-dpma-confirm-ok="<?php esc_attr_e( 'Yes, continue', 'dantian-policy-management' ); ?>" data-dpma-confirm-cancel="<?php esc_attr_e( 'Cancel', 'dantian-policy-management' ); ?>"
		<?php
	}

	/**
	 * Pages the hub-page selector lists before it asks the admin to search.
	 */
	private const PAGE_PICKER_LIMIT = 200;

	/**
	 * Render the single-page selector (the Document Hub root page).
	 *
	 * F-S22-02 — the list is BOUNDED: the first 200 published pages by title,
	 * plus the saved page whatever its status or position (it is always shown as
	 * the selected option, so saving the form can never silently clear it). When
	 * the site has more pages the cut is stated, and settings-fields.js turns the
	 * select into a type-to-search picker that reuses the `dpma_search_gating_pages`
	 * handler (20 matches per request). Without JavaScript the bounded list and
	 * a `<noscript>` note are the whole control, so the setting still works.
	 *
	 * The list is flat: a hierarchy walk over a list cut at a limit would drop
	 * every child whose parent fell past it.
	 *
	 * @param array{option:string,description?:string} $args Field arguments.
	 */
	public function render_page_dropdown_field( array $args ): void {
		$option      = $args['option'];
		$value       = absint( get_option( $option, 0 ) );
		$description = $args['description'] ?? '';
		$limit       = self::PAGE_PICKER_LIMIT;

		// One more than is shown, to know whether the list was cut. The selection stays
		// a WP_Query (so the query filters that scope a page list still apply) but asks
		// for IDs only; the options need an ID and a title, not whole page rows, so one
		// narrow read supplies the stored titles, printed in the query's order.
		$page_query = new \WP_Query(
			array(
				'post_type'              => 'page',
				'post_status'            => 'publish',
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'posts_per_page'         => $limit + 1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$page_ids = array_map( 'intval', is_array( $page_query->posts ) ? $page_query->posts : array() );
		$titles   = Visibility::stored_titles_for( $page_ids );
		$pages    = array();
		foreach ( $page_ids as $page_id ) {
			// A page deleted between the two reads has no row and is left out.
			if ( isset( $titles[ $page_id ] ) ) {
				$pages[ $page_id ] = $titles[ $page_id ];
			}
		}

		if ( array() === $pages ) {
			// No published pages exist yet. Preserve the stored value via a
			// hidden input and guide the admin to create a page first (B-9: an
			// empty list would otherwise leave a blank field).
			printf(
				'<input type="hidden" name="%1$s" id="%1$s" value="%2$s">',
				esc_attr( $option ),
				esc_attr( (string) $value )
			);
			printf(
				'<p class="description">%1$s <a href="%2$s">%3$s</a></p>',
				esc_html__( 'No published pages are available yet.', 'dantian-policy-management' ),
				esc_url( admin_url( 'post-new.php?post_type=page' ) ),
				esc_html__( 'Create a page first, then return here to select it.', 'dantian-policy-management' )
			);
			return;
		}

		$truncated = count( $pages ) > $limit;
		// Page ID => stored title, in the query's title order (the IDs are the keys: keep them).
		$options = array_slice( $pages, 0, $limit, true );

		// The saved page is always an option, selected — even a draft, or one past
		// the cut. One inside the list keeps its alphabetical place; one outside
		// it is offered first, after "none".
		$extra_saved_title = null;
		if ( $value > 0 && ! isset( $options[ $value ] ) && 'page' === get_post_type( $value ) ) {
			$extra_saved_title = (string) get_post_field( 'post_title', $value );
		}

		if ( $truncated ) {
			// The data-* attributes are the picker module's config and its (translated)
			// status texts; nothing here is interpolated into the script.
			// no-js-path: without JS the server-rendered <select> below is the whole control and a <noscript> note says the list is bounded.
			printf(
				'<div class="dpma-page-picker" data-dpma-page-picker data-truncated="1" data-ajax-url="%1$s" data-nonce="%2$s" data-text-label="%3$s" data-text-placeholder="%4$s" data-text-first="%5$s" data-text-searching="%6$s" data-text-matches="%7$s" data-text-more="%8$s" data-text-none="%9$s" data-text-failed="%10$s">',
				esc_url( admin_url( 'admin-ajax.php' ) ),
				esc_attr( wp_create_nonce( 'dpma_admin_nonce' ) ),
				esc_attr__( 'Search pages', 'dantian-policy-management' ),
				esc_attr__( 'Search pages by title…', 'dantian-policy-management' ),
				esc_attr(
					sprintf(
						/* translators: %d: number of pages listed */
						_n( 'Showing the first %d page — type to search.', 'Showing the first %d pages — type to search.', $limit, 'dantian-policy-management' ),
						$limit
					)
				),
				esc_attr__( 'Searching…', 'dantian-policy-management' ),
				esc_attr__( 'Showing matching pages. Choose one from the list.', 'dantian-policy-management' ),
				esc_attr__( 'Showing the first matches — type more to narrow the list.', 'dantian-policy-management' ),
				esc_attr__( 'No pages match your search.', 'dantian-policy-management' ),
				esc_attr__( 'Could not search. Try again, or clear the search box.', 'dantian-policy-management' )
			);
		} else {
			// no-js-path: the server-rendered <select> below holds every page, so the search box (added only by JS) is not needed.
			echo '<div class="dpma-page-picker" data-dpma-page-picker>';
		}

		printf( '<select name="%1$s" id="%1$s">', esc_attr( $option ) );
		printf(
			'<option value="0"%1$s>%2$s</option>',
			selected( 0, $value, false ),
			esc_html__( '— Select Page —', 'dantian-policy-management' )
		);
		if ( null !== $extra_saved_title ) {
			printf(
				'<option value="%1$d" selected="selected">%2$s</option>',
				(int) $value,
				esc_html( self::page_option_label( $value, $extra_saved_title ) )
			);
		}
		foreach ( $options as $page_id => $title ) {
			printf(
				'<option value="%1$d"%2$s>%3$s</option>',
				(int) $page_id,
				selected( $page_id, $value, false ),
				esc_html( self::page_option_label( $page_id, $title ) )
			);
		}
		echo '</select>';

		if ( $truncated ) {
			// With JavaScript the module adds the search box and a status line; this is
			// what a visitor without it reads. Both say the list was cut.
			printf(
				'<noscript><p class="description">%s</p></noscript>',
				esc_html(
					sprintf(
						/* translators: %d: number of pages listed */
						_n( 'Showing the first %d page. To choose another page, turn on JavaScript to search for it.', 'Showing the first %d pages. To choose another page, turn on JavaScript to search for it.', $limit, 'dantian-policy-management' ),
						$limit
					)
				)
			);
		}

		echo '</div>';

		if ( $description ) {
			printf( '<p class="description">%s</p>', esc_html( $description ) );
		}
	}

	/**
	 * An option label for a page: its title, or the core "no title" form.
	 *
	 * @param int    $page_id Page ID.
	 * @param string $title   Stored title.
	 * @return string Plain text (the caller escapes it).
	 */
	private static function page_option_label( int $page_id, string $title ): string {
		if ( '' !== trim( $title ) ) {
			return $title;
		}

		/* translators: %d: page ID */
		return sprintf( __( '#%d (no title)', 'dantian-policy-management' ), $page_id );
	}

	/**
	 * Render branding section description
	 */
	public function render_branding_section(): void {
		// UX review 2026-05-19 Tier-4 Bundle F — 2E-D1: "start here" banner
		// on the first section of Setup tab so the gravitational focal point
		// is clear for first-time admins landing after the wizard.
		if ( get_option( 'dpma_setup_complete' ) ) :
			echo '<p class="dpma-section-description">' . esc_html__( 'Your brand colours are applied to the document hub, PDF exports, and email notifications.', 'dantian-policy-management' ) . '</p>';
		else :
			// One translatable sentence (F06-09): joining two separately translated
			// strings around a hard-coded dash left translators unable to reorder
			// or re-punctuate it. Only <strong> is allowed through.
			echo '<div class="notice notice-info inline dpma-setup-start-here"><p>' . wp_kses(
				__( '<strong>Start here</strong> — Set your brand colours first. These flow through to the frontend, PDFs, and emails.', 'dantian-policy-management' ),
				array( 'strong' => array() )
			) . '</p></div>';
		endif;
	}

	/**
	 * Render colour picker field
	 *
	 * @param array $args Field arguments.
	 */
	public function render_colour_field( array $args ): void {
		$option      = $args['option'];
		$default     = $args['default'] ?? '#0073aa';
		$value       = get_option( $option, $default );
		$description = $args['description'] ?? '';

		echo '<div class="dpma-field-wrap">';
		echo '<div class="dpma-field-input dpma-color-field">';
		printf(
			'<input type="color" id="%1$s" name="%1$s" value="%2$s" class="dpma-color-input dpma-color-input">',
			esc_attr( $option ),
			esc_attr( $value )
		);
		printf(
			'<code id="%1$s-hex" data-color-for="%1$s">%2$s</code>',
			esc_attr( $option ),
			esc_html( $value )
		);
		// no-js-exempt: Reset is a convenience; without JS the colour input above still edits and posts the value directly.
		printf(
			'<button type="button" id="%1$s-reset" class="button button-small dpma-color-reset" data-target="%1$s" data-default="%2$s">%3$s</button>',
			esc_attr( $option ),
			esc_attr( $default ),
			esc_html__( 'Reset', 'dantian-policy-management' )
		);
		echo '</div>';
		// Color picker interaction is handled by initColorPickers() in settings-tabs.js
		// which uses event delegation on .dpma-color-input and .dpma-color-reset.

		if ( $description ) {
			printf( '<div class="dpma-field-description">%s</div>', esc_html( $description ) );
		}
		echo '</div>';
	}

	/**
	 * Render CPT section description
	 */
	public function render_cpt_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Define the slugs for custom post types and taxonomies. These are used throughout the site URLs and database. Change only if necessary and understand the implications.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Render document section description
	 */
	public function render_document_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Choose the page that hosts your Document Hub and how many past version snapshots to retain. (Ownership and approval roles are configured under Users.)', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Render features section description
	 */
	public function render_features_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Enable or disable core features. Edit Suggestions require role configuration below when enabled.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Render Frontend Document Meta Display section description.
	 */
	public function render_meta_display_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Choose which metadata fields appear on frontend document pages.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Render acknowledgement section description
	 */
	public function render_ack_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Control how users acknowledge documents, when reminders are sent, and annual compliance deadlines.', 'dantian-policy-management' ) . '</p>';
		// FREE-M10: the IP-address switch moved to Access & Privacy with the other
		// personal-data settings; leave a pointer where admins used to find it.
		echo '<p class="dpma-section-description">' . wp_kses(
			sprintf(
				/* translators: %s: link to the Access & Privacy settings tab */
				__( 'Whether an IP address is stored with each acknowledgement, and how long records are kept, is set under %s.', 'dantian-policy-management' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=privacy' ) ) . '">' . esc_html__( 'Settings → Access & Privacy', 'dantian-policy-management' ) . '</a>'
			),
			array( 'a' => array( 'href' => array() ) )
		) . '</p>';
		$links = array(
			array(
				'url'   => admin_url( 'admin.php?page=dpma-acknowledgements' ),
				'label' => __( 'View Acknowledgements Dashboard', 'dantian-policy-management' ),
			),
		);

		/**
		 * Filters the links shown under the acknowledgement settings section.
		 *
		 * Free's own link (the Acknowledgements dashboard) is the first item;
		 * an extension may append links to its own screens.
		 *
		 * @since 1.0.0
		 *
		 * @param array<int,array{url:string,label:string}> $links Links.
		 */
		$links = apply_filters( 'dpma_ack_settings_links', $links );

		$links = array_values(
			array_filter(
				(array) $links,
				static function ( $link ): bool {
					return is_array( $link ) && ! empty( $link['url'] ) && ! empty( $link['label'] );
				}
			)
		);
		if ( array() === $links ) {
			return;
		}

		echo '<p class="dpma-section-description">';
		foreach ( $links as $i => $link ) {
			if ( $i > 0 ) {
				echo ' &middot; ';
			}
			printf( '<a href="%s">%s</a>', esc_url( (string) $link['url'] ), esc_html( (string) $link['label'] ) );
		}
		echo '</p>';
	}

	/**
	 * Render version approval section description
	 */
	public function render_version_approval_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'When version approval is on, version changes require the document owner\'s approval before the new version number is published. Administrators can override this and approve directly.', 'dantian-policy-management' ) . '</p>';

		// FREE-L7: say whether approval is on. The switch lives on Features, so
		// with it off this tab otherwise gave no hint why the approval settings
		// below do nothing. This reads the SAVED option; a switch toggled on
		// Features but not yet saved is not reflected until it is.
		$approval_on  = (bool) get_option( 'dpma_enable_version_approval', false );
		$switch_link  = '<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=features' ) ) . '">' . esc_html__( 'Settings → Features → Enable Version Approval', 'dantian-policy-management' ) . '</a>';
		$status_state = '<strong>' . ( $approval_on ? esc_html__( 'On', 'dantian-policy-management' ) : esc_html__( 'Off', 'dantian-policy-management' ) ) . '</strong>';
		echo '<p class="dpma-approval-status">' . wp_kses(
			$approval_on
				? sprintf(
					/* translators: 1: "On" (bold), 2: link to the Features tab, where the Enable Version Approval switch lives */
					__( 'Version approval is %1$s. You can turn it off under %2$s.', 'dantian-policy-management' ),
					$status_state,
					$switch_link
				)
				: sprintf(
					/* translators: 1: "Off" (bold), 2: link to the Features tab, where the Enable Version Approval switch lives */
					__( 'Version approval is %1$s. The approval settings below apply once you turn it on under %2$s.', 'dantian-policy-management' ),
					$status_state,
					$switch_link
				),
			array(
				'a'      => array( 'href' => array() ),
				'strong' => array(),
			)
		) . '</p>';

		// RF-1: version approval cannot be enabled until an approver exists —
		// either an approver role or a document-owner title with a WP user
		// assigned to it (see Meta_Fields::can_enable_version_approval()). That
		// prerequisite chain lives on the User Management tab and is otherwise
		// only surfaced as a save-time rejection. Guide the admin through it
		// inline, but only while the prerequisite is unmet — a configured site
		// does not need the nag.
		if ( ! \Dpma\Meta_Fields::can_enable_version_approval(
			get_option( 'dpma_approver_roles', array() ),
			get_option( 'dpma_document_owner_assignments', array() )
		) ) {
			$users_url    = admin_url( 'admin.php?page=dpma-settings&tab=users' );
			$features_url = admin_url( 'admin.php?page=dpma-settings&tab=features' );
			echo '<div class="notice notice-info inline dpma-approvals-guidance"><p><strong>' . esc_html__( 'Setting up version approvals', 'dantian-policy-management' ) . '</strong></p>';
			echo '<p>' . esc_html__( 'Approvals need someone who can approve a held version. Before the Enable Version Approval switch will take effect, complete these steps on the User Management tab:', 'dantian-policy-management' ) . '</p>';
			// OOS-CSS-04: indent moved to `.dpma-approvals-guidance ol` in
			// admin-settings.css. An inline style attribute is invisible to
			// Stylelint and unoverridable by any theme or user stylesheet.
			echo '<ol>';
			echo '<li>' . wp_kses(
				sprintf(
					/* translators: %s: link to the User Management settings tab */
					__( 'Define an owner title under %s.', 'dantian-policy-management' ),
					'<a href="' . esc_url( $users_url ) . '">' . esc_html__( 'Settings → User Management', 'dantian-policy-management' ) . '</a>'
				),
				array( 'a' => array( 'href' => array() ) )
			) . '</li>';
			echo '<li>' . esc_html__( 'Assign a WordPress user to that owner title (Document Owner Assignments).', 'dantian-policy-management' ) . '</li>';
			echo '<li>' . wp_kses(
				sprintf(
					/* translators: %s: link to the Features settings tab, where the Enable Version Approval switch lives */
					__( 'Enable Version Approval on the %s tab. The per-document Owner selector then appears in the document editor.', 'dantian-policy-management' ),
					'<a href="' . esc_url( $features_url ) . '">' . esc_html__( 'Features', 'dantian-policy-management' ) . '</a>'
				),
				array( 'a' => array( 'href' => array() ) )
			) . '</li>';
			echo '</ol>';
			echo '<p class="description">' . esc_html__( 'Ticking a role under Roles whose changes skip approval achieves the same result if you prefer roles over named owners.', 'dantian-policy-management' ) . '</p></div>';
		}
	}

	/**
	 * Render the Document Review Sign-off section description.
	 *
	 * FREE-L7: the sign-off fields (Document Review Workflow, who may sign off, the
	 * separate-acknowledgement opt-out) used to sit under the version-approval
	 * heading. The review is a periodic "still current" record, independent of
	 * version changes and of the Enable Version Approval switch.
	 */
	public function render_review_signoff_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'A periodic sign-off that a document has been reviewed and is still current. It works independently of version approval and of version changes.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Render reminders section description
	 */
	public function render_reminders_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Configure when acknowledgement and annual compliance reminder emails are sent.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Render the Review Reminders section description (F-12).
	 */
	public function render_review_reminders_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Reminders sent to document owners before a review is due. The review cycle for each risk tier is set under Acknowledgements & Notifications → Reminders & Schedules.', 'dantian-policy-management' ) . '</p>';
	}



	/**
	 * Render the Guest & API Access section description (FREE-M10).
	 */
	public function render_guest_access_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Decide what signed-out visitors and unauthenticated API requests can discover. Per-document visibility and confidentiality always apply on top of these switches.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Render the Version History Visibility section description (FREE-M10).
	 */
	public function render_history_privacy_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Choose who can read the change history of a document, which can name the people who wrote and approved each change.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Render the Acknowledgement Records section description (FREE-M10).
	 */
	public function render_ack_privacy_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Personal data stored with each acknowledgement record.', 'dantian-policy-management' ) . '</p>';
		// PV-F-S21-04: read-time capture also stores personal data on the record, but its
		// switch (and the options that depend on it, some owned by another module) stays with the other
		// read-time options. Point at it rather than mirror it: a second input would post
		// the same option name and the last value would win.
		echo '<p class="dpma-section-description">' . wp_kses(
			sprintf(
				/* translators: 1: name of the "Capture Read Time and Reading Reach" setting, 2: link to the Acknowledgements & Notifications settings tab */
				__( 'When "%1$s" is on, the time spent reading and how much of the document was viewed are also stored on the record. That switch is set under %2$s.', 'dantian-policy-management' ),
				esc_html__( 'Capture Read Time and Reading Reach', 'dantian-policy-management' ),
				'<a href="' . esc_url( admin_url( 'admin.php?page=dpma-settings&tab=compliance' ) ) . '">' . esc_html__( 'Settings → Acknowledgements & Notifications', 'dantian-policy-management' ) . '</a>'
			),
			array( 'a' => array( 'href' => array() ) )
		) . '</p>';
	}

	/**
	 * Render access control section description
	 */
	public function render_access_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Customize the messages shown to users when they try to access restricted documents.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Render email section description
	 */
	public function render_email_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'The sender, reminder text and subject lines of the plugin\'s notification emails.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Get the email template keys with their default subjects.
	 *
	 * Every key listed here MUST have a sender in this plugin. A key with no
	 * sender renders a settings field whose value is silently discarded.
	 *
	 * @return array<string, array{label: string, default: string}>
	 */
	public function get_email_template_keys(): array {
		$keys = array(
			'ack_confirmation'         => array(
				'label'   => __( 'Acknowledgement Confirmation', 'dantian-policy-management' ),
				/* translators: {title} is replaced with the document title; do not translate it. */
				'default' => __( 'Acknowledgement Confirmed: {title}', 'dantian-policy-management' ),
			),
			'ack_reminder'             => array(
				'label'   => __( 'Acknowledgement Expiring Soon', 'dantian-policy-management' ),
				/* translators: {title} is replaced with the document title; do not translate it. */
				'default' => __( 'Acknowledgement Expiring Soon: {title}', 'dantian-policy-management' ),
			),
			'ack_overdue'              => array(
				'label'   => __( 'Acknowledgement Overdue', 'dantian-policy-management' ),
				/* translators: {title} is replaced with the document title; do not translate it. */
				'default' => __( 'Acknowledgement Overdue: {title}', 'dantian-policy-management' ),
			),
			'review_reminder'          => array(
				'label'   => __( 'Document Review Due', 'dantian-policy-management' ),
				/* translators: {title} is replaced with the document title; do not translate it. */
				'default' => __( 'Review Due: {title}', 'dantian-policy-management' ),
			),
			'version_approval'         => array(
				'label'   => __( 'Version Approval Request', 'dantian-policy-management' ),
				/* translators: {title} is replaced with the document title; do not translate it. */
				'default' => __( 'Version Approval Required: {title}', 'dantian-policy-management' ),
			),
			'version_approval_initial' => array(
				'label'   => __( 'Initial Publish Approval Request', 'dantian-policy-management' ),
				/* translators: {title} is replaced with the document title; do not translate it. */
				'default' => __( 'Approval required to publish: {title}', 'dantian-policy-management' ),
			),
			'approval_blocked'         => array(
				'label'   => __( 'Approval Blocked', 'dantian-policy-management' ),
				/* translators: {title} is replaced with the document title; do not translate it. */
				'default' => __( 'Approval blocked: {title}', 'dantian-policy-management' ),
			),
			'version_rejected'         => array(
				'label'   => __( 'Version Rejected', 'dantian-policy-management' ),
				/* translators: {title} is replaced with the document title; do not translate it. */
				'default' => __( 'Version Change Rejected: {title}', 'dantian-policy-management' ),
			),
			'reack_required'           => array(
				'label'   => __( 'Re-acknowledgement Required', 'dantian-policy-management' ),
				/* translators: {title} is replaced with the document title; do not translate it. */
				'default' => __( 'Updated Document Requires Acknowledgement: {title}', 'dantian-policy-management' ),
			),
			'consolidated_compliance'  => array(
				'label'   => __( 'Consolidated Compliance Reminder', 'dantian-policy-management' ),
				// Placeholder shown in the field: the sender's own plural msgids (Email), at a sample count of 3.
				'default' => sprintf(
					/* translators: %d: number of outstanding documents */
					_n(
						'Action Required: %d Document Awaiting Your Acknowledgement',
						'Action Required: %d Documents Awaiting Your Acknowledgement',
						3,
						'dantian-policy-management'
					),
					3
				),
			),
			'suggestion_approved'      => array(
				'label'   => __( 'Edit Suggestion Approved', 'dantian-policy-management' ),
				/* translators: {title} is replaced with the document title; do not translate it. */
				'default' => __( 'Your Edit Suggestion Was Approved: {title}', 'dantian-policy-management' ),
			),
			'suggestion_rejected'      => array(
				'label'   => __( 'Edit Suggestion Rejected', 'dantian-policy-management' ),
				/* translators: {title} is replaced with the document title; do not translate it. */
				'default' => __( 'Your Edit Suggestion Was Not Accepted: {title}', 'dantian-policy-management' ),
			),
			'admin_reminder'           => array(
				'label'   => __( 'Admin Acknowledgement Reminder', 'dantian-policy-management' ),
				'default' => __( 'Reminder: Document Acknowledgement Required', 'dantian-policy-management' ),
			),
		);

		return $keys;
	}

	/**
	 * Render the Email Templates settings section.
	 */
	public function render_email_templates_section(): void {
		$templates = $this->get_email_template_keys();
		?>
		<p class="dpma-section-description">
			<?php /* translators: {title} is a literal placeholder that is replaced with the document title; do not translate it. */ esc_html_e( 'Customise the subject line for each email notification. Leave blank to use the default. Use {title} as a placeholder for the document title where applicable.', 'dantian-policy-management' ); ?>
		</p>
		<div class="dpma-settings-section__content">
		<table class="form-table" role="presentation">
			<tbody>
			<?php
			foreach ( $templates as $key => $info ) :
				$option_name = 'dpma_email_subject_' . $key;
				$value       = get_option( $option_name, '' );
				?>
				<tr>
					<th scope="row">
						<label for="<?php echo esc_attr( $option_name ); ?>"><?php echo esc_html( $info['label'] ); ?></label>
					</th>
					<td>
						<input type="text"
							id="<?php echo esc_attr( $option_name ); ?>"
							name="<?php echo esc_attr( $option_name ); ?>"
							value="<?php echo esc_attr( $value ); ?>"
							class="large-text"
							placeholder="<?php echo esc_attr( $info['default'] ); ?>"
						/>
					</td>
				</tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		</div>
		<?php
	}

	/**
	 * Render search section description
	 */
	public function render_search_section(): void {
		// F8(a) 2026-08-21: analytics retention, privacy controls and role exclusions all
		// moved to the Analytics & Data Retention section on System Configuration. This copy
		// described settings that are no longer on this tab.
		echo '<p class="dpma-section-description">' . esc_html__( 'Configure search behaviour and indexing.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Render PDF section description
	 */
	public function render_pdf_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Configure PDF export layout, branding, and document settings. Organisation fields power the structured page header, footer, and optional cover page.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Render uninstall behaviour section description.
	 */
	public function render_uninstall_section(): void {
		echo '<p class="dpma-section-description">';
		esc_html_e(
			'These options control what this plugin deletes when you remove it via Plugins → Delete in WordPress admin. WordPress does not let plugins prompt you at delete time, so the choice is made here and read at uninstall.',
			'dantian-policy-management'
		);
		echo '</p>';

		echo '<div class="notice notice-warning inline dpma-notice-flush-start">';
		echo '<p><strong>' . esc_html__( 'Opt-in below — destructive and not reversible', 'dantian-policy-management' ) . '</strong></p>';
		echo '<p>' . esc_html__( 'Everything below defaults OFF so an accidental Delete click never destroys anything. If you are decommissioning the site, tick the relevant options BEFORE clicking Delete in Plugins. There is no second confirmation at delete time.', 'dantian-policy-management' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Render user roles section description
	 */
	public function render_user_roles_section(): void {
		echo '<p class="dpma-section-description">';
		esc_html_e(
			'WordPress user roles control platform permissions and are managed by WordPress (Users → edit a user → Role) or a role-editor plugin. The owner titles below are separate governance labels — map each title to a specific user to assign document ownership and approval responsibilities.',
			'dantian-policy-management'
		);
		echo '</p>';
	}

	/**
	 * Render the User Lists section (G15).
	 *
	 * Lists the existing `dpma_user_list` posts with member counts and
	 * action links to the standard CPT edit screens. The Add New button
	 * goes to `post-new.php?post_type=dpma_user_list` so the CPT remains
	 * the underlying CRUD surface — this section is just the discovery
	 * point inside Settings rather than a standalone submenu.
	 */
	public function render_user_lists_section(): void {
		// S1-8: use the constant from User_List so this never drifts from the CPT cap name.
		// Fully-qualified because this file is in namespace Dpma\Admin, not Dpma.
		// General (no-post) gate → plural primitive. Using the singular per-post
		// meta cap here triggers a map_meta_cap "edit_post" _doing_it_wrong notice.
		$can_manage = current_user_can( User_List::CAP_MANAGE_ANY );
		$add_new    = admin_url( 'post-new.php?post_type=dpma_user_list' );

		echo '<p class="dpma-section-description">';
		esc_html_e(
			'Saved-selector distribution lists for ad-hoc user groups beyond WordPress roles. Lists can be assigned to documents in the document editor (Acknowledgement panel → Who must acknowledge → Target user lists) alongside roles — useful when you need "Clinical staff plus three named project leads" without inventing a bespoke role.',
			'dantian-policy-management'
		);
		echo '</p>';

		// Bounded (PERF PHP-20), and the cut is stated (F-S22-03): one more than is
		// shown is fetched, so a site with more lists is told rather than left to
		// assume this is all of them. The post-meta cache stays on — each row reads
		// its member list.
		$shown = 200;
		$lists = get_posts(
			array(
				'post_type'              => User_List::CPT,
				'post_status'            => 'publish',
				'posts_per_page'         => $shown + 1,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_term_cache' => false,
			)
		);

		$truncated = count( $lists ) > $shown;
		$lists     = array_slice( $lists, 0, $shown );

		if ( $can_manage ) {
			printf(
				'<p class="dpma-user-lists-actions"><a href="%1$s" class="button button-primary">%2$s</a></p>',
				esc_url( $add_new ),
				esc_html__( 'Add New User List', 'dantian-policy-management' )
			);
		}

		if ( empty( $lists ) ) {
			echo '<p class="dpma-user-lists-empty"><em>' . esc_html__( 'No user lists yet.', 'dantian-policy-management' ) . '</em></p>';
			return;
		}

		?>
		<div class="dpma-user-lists-wrap">
		<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'User lists', 'dantian-policy-management' ); ?>">
		<table class="widefat striped dpma-user-lists-table">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Name', 'dantian-policy-management' ); ?></th>
					<th scope="col" class="dpma-u-w-110"><?php esc_html_e( 'Members', 'dantian-policy-management' ); ?></th>
					<th scope="col" class="dpma-u-w-140"><?php esc_html_e( 'Last Updated', 'dantian-policy-management' ); ?></th>
					<th scope="col" class="dpma-u-w-110"><?php esc_html_e( 'Action', 'dantian-policy-management' ); ?></th>
				</tr>
			</thead>
			<tbody>
				<?php
				foreach ( $lists as $list ) :
					$members = (array) get_post_meta( $list->ID, User_List::META_MEMBERS, true );
					$count   = count( array_filter( array_map( 'absint', $members ) ) );
					$edit    = admin_url( 'post.php?post=' . $list->ID . '&action=edit' );
					$updated = mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $list->post_modified );
					?>
					<tr>
						<td>
							<?php if ( $can_manage ) : ?>
								<a href="<?php echo esc_url( $edit ); ?>"><strong><?php echo esc_html( $list->post_title ); ?></strong></a>
							<?php else : ?>
								<strong><?php echo esc_html( $list->post_title ); ?></strong>
							<?php endif; ?>
						</td>
						<td><?php echo esc_html( (string) $count ); ?></td>
						<td><?php echo esc_html( $updated ); ?></td>
						<td>
							<?php if ( $can_manage ) : ?>
								<a class="button button-small" href="<?php echo esc_url( $edit ); ?>"><?php esc_html_e( 'Edit', 'dantian-policy-management' ); ?></a>
							<?php endif; ?>
						</td>
					</tr>
					<?php
				endforeach;
				?>
			</tbody>
		</table>
		</div>
		<?php if ( $truncated ) : ?>
			<p class="description dpma-user-lists-truncated">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %d: number of user lists shown */
						_n( 'Showing the first %d user list.', 'Showing the first %d user lists.', $shown, 'dantian-policy-management' ),
						$shown
					)
				);
				if ( $can_manage ) {
					printf(
						' <a href="%1$s">%2$s</a>',
						esc_url( admin_url( 'edit.php?post_type=' . User_List::CPT ) ),
						esc_html__( 'View all user lists', 'dantian-policy-management' )
					);
				}
				?>
			</p>
		<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Render page gating section description
	 */
	public function render_page_gating_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Restrict access to specific Pages or Documents until users have acknowledged required documents. A signed-in user with outstanding documents sees a notice listing them instead of the page; a signed-out visitor is sent to log in first. Administrators bypass all gating checks — use a non-admin account to test.', 'dantian-policy-management' ) . '</p>';
	}

	/**
	 * Render tools section with Data Management and Version Repair.
	 */
	public function render_tools_section(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			echo '<p>' . esc_html__( 'You need administrator privileges to use these tools.', 'dantian-policy-management' ) . '</p>';
			return;
		}

		// The purge and repair handlers keep their outcome on the server
		// (Redirect_Notice, read once here); nothing about it travels in the URL, so
		// no link can make this screen print a success message. Only an allow-listed
		// target and two counts are stored, and the sentence is built here.
		$purge_labels = array(
			'search'    => __( 'Purged search logs successfully.', 'dantian-policy-management' ),
			'views'     => __( 'Purged view logs successfully.', 'dantian-policy-management' ),
			'downloads' => __( 'Purged download logs successfully.', 'dantian-policy-management' ),
			'all'       => __( 'Purged all analytics data successfully.', 'dantian-policy-management' ),
		);

		// Privacy_Registry store id => the name the failure notice prints.
		$store_labels = array(
			'search_logs'   => __( 'search logs', 'dantian-policy-management' ),
			'view_logs'     => __( 'view logs', 'dantian-policy-management' ),
			'pdf_downloads' => __( 'download logs', 'dantian-policy-management' ),
		);

		$purge_notice  = '';
		$purge_failed  = false;
		$repair_notice = '';
		$outcome       = Redirect_Notice::take( 'dpma-settings-tools' );
		if ( null !== $outcome && 'purged' === $outcome['code'] ) {
			$purge_notice = empty( $outcome['args']['ok'] )
				? __( 'No data selected for purging.', 'dantian-policy-management' )
				: ( $purge_labels[ sanitize_key( (string) ( $outcome['args']['target'] ?? '' ) ) ] ?? '' );
		} elseif ( null !== $outcome && 'purge_failed' === $outcome['code'] ) {
			// Only ids the registry knows are printed; anything else stored is dropped.
			$failed_labels = array();
			foreach ( (array) ( $outcome['args']['failed'] ?? array() ) as $store_id ) {
				$store_id = sanitize_key( (string) $store_id );
				if ( isset( $store_labels[ $store_id ] ) ) {
					$failed_labels[] = $store_labels[ $store_id ];
				}
			}
			$purge_failed = true;
			$purge_notice = absint( $outcome['args']['emptied'] ?? 0 ) > 0
				? sprintf(
					/* translators: %s: comma-separated names of the logs the database would not empty, e.g. "view logs, download logs" */
					__( 'Some logs were purged, but these could not be emptied: %s.', 'dantian-policy-management' ),
					implode( ', ', $failed_labels )
				)
				: sprintf(
					/* translators: %s: comma-separated names of the logs the database would not empty, e.g. "search logs" */
					__( 'The logs could not be purged: %s. Nothing was deleted.', 'dantian-policy-management' ),
					implode( ', ', $failed_labels )
				);
		} elseif ( null !== $outcome && 'repaired' === $outcome['code'] ) {
			$repair_notice = sprintf(
				/* translators: 1: number of documents fixed, 2: total documents scanned */
				__( 'Version sync repair complete. %1$d of %2$d documents were corrected.', 'dantian-policy-management' ),
				absint( $outcome['args']['fixed'] ?? 0 ),
				absint( $outcome['args']['total'] ?? 0 )
			);
		}
		?>
		<?php if ( '' !== $purge_notice ) : ?>
			<div class="notice <?php echo $purge_failed ? 'notice-error' : 'notice-success'; ?> inline dpma-u-flush-mb-16">
				<p><?php echo esc_html( $purge_notice ); ?></p>
			</div>
		<?php endif; ?>
		<?php if ( '' !== $repair_notice ) : ?>
			<div class="notice notice-success inline dpma-u-flush-mb-16">
				<p><?php echo esc_html( $repair_notice ); ?></p>
			</div>
		<?php endif; ?>

		<div class="dpma-tool-columns">
			<div class="dpma-tool-column">
				<h3 class="dpma-u-mt-0"><?php esc_html_e( 'Data Management', 'dantian-policy-management' ); ?></h3>
				<p class="description"><?php esc_html_e( 'Permanently delete analytics data. This action cannot be undone.', 'dantian-policy-management' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-form-flex-end dpma-form-top-gap">
					<?php wp_nonce_field( 'dpma_purge_analytics', 'dpma_purge_nonce' ); ?>
					<input type="hidden" name="action" value="dpma_purge_analytics">
					<div>
						<label for="purge_target"><?php esc_html_e( 'Data to purge', 'dantian-policy-management' ); ?></label>
						<select name="purge_target" id="purge_target">
							<option value="search"><?php esc_html_e( 'Search Logs', 'dantian-policy-management' ); ?></option>
							<option value="views"><?php esc_html_e( 'View Logs', 'dantian-policy-management' ); ?></option>
							<option value="downloads"><?php esc_html_e( 'Download Logs', 'dantian-policy-management' ); ?></option>
							<option value="all"><?php esc_html_e( 'All Analytics Data', 'dantian-policy-management' ); ?></option>
						</select>
					</div>
					<label class="dpma-purge-confirm"><input type="checkbox" name="dpma_purge_confirm" value="1" required> <?php esc_html_e( 'I understand this permanently deletes the selected logs.', 'dantian-policy-management' ); ?></label>
						<button type="submit" class="button button-secondary" data-dpma-confirm="true" <?php $this->render_confirm_label_attributes(); ?> data-dpma-confirm-message="<?php echo esc_attr( __( 'Are you sure? This permanently deletes the selected analytics data.', 'dantian-policy-management' ) ); ?>">
						<?php esc_html_e( 'Purge Data', 'dantian-policy-management' ); ?>
					</button>
				</form>
			</div>

			<div class="dpma-tool-column">
				<h3 class="dpma-u-mt-0"><?php esc_html_e( 'Version Repair', 'dantian-policy-management' ); ?></h3>
				<p class="description"><?php esc_html_e( 'If document version numbers appear incorrect (e.g. showing 1.0 when the changelog has a higher version), use this tool to resync all documents.', 'dantian-policy-management' ); ?></p>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="dpma-form-top-gap">
					<?php wp_nonce_field( 'dpma_repair_version_sync', 'dpma_repair_nonce' ); ?>
					<input type="hidden" name="action" value="dpma_repair_version_sync">
					<button type="submit" class="button button-secondary" data-dpma-confirm="true" <?php $this->render_confirm_label_attributes(); ?> data-dpma-confirm-message="<?php echo esc_attr( __( 'This will set every document\'s version number to match its latest changelog entry. Continue?', 'dantian-policy-management' ) ); ?>">
						<?php esc_html_e( 'Repair Version Sync', 'dantian-policy-management' ); ?>
					</button>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Get the list of option keys available for export/import.
	 *
	 * @return string[]
	 */
	private function get_exportable_option_keys(): array {
		$keys = array(
			'dpma_document_cpt',
			'dpma_faq_cpt',
			'dpma_document_type_tax',
			'dpma_document_category_tax',
			'dpma_document_tag_tax',
			'dpma_enable_ack_system',
			'dpma_enable_versioning',
			'dpma_version_snapshot_limit',
			'dpma_changelog_desc_visibility',
			'dpma_approval_auto_approve_owner',
			'dpma_approval_notify_email',
			'dpma_approval_token_expiry_days',
			'dpma_enable_search_logging',
			'dpma_enable_suggestions',
			'dpma_show_view_counts',
			'dpma_frontend_document_meta_fields',
			'dpma_popular_exclude_ack_required',
			'dpma_enable_regulatory_frameworks',
			'dpma_ack_default_period',
			'dpma_reack_trigger_level',
			// F-S14-03 follow-up — the audience size limit for bulk reports and reminders.
			'dpma_audience_max_users',
			// F4-03 — registered in the same change that wired this option's
			// editor. A register_setting() without a matching export entry is the
			// defect this list guards against, and it was reintroduced once already
			// by adding a setting and forgetting this list.
			'dpma_risk_cadence_matrix',
			'dpma_ack_reminder_days',
			'dpma_ack_reminder_body',
			'dpma_readtime_telemetry_enabled',
			'dpma_readtime_show_user_record',
			'dpma_annual_compliance_date',
			'dpma_compliance_reminder_days',
			'dpma_search_excerpt_length',
			'dpma_search_title_only',
			'dpma_search_fuzzy_match',
			'dpma_search_did_you_mean',
			// PRIVF-05's companion control. Added here in the same change that
			// registers it — the rule is that this list and
			// register_setting() never drift, and a new option that misses this
			// line is exactly how the list fell 28 keys behind last time.
			'dpma_search_suggest_from_log',
			'dpma_analytics_excluded_roles',
			'dpma_search_log_retention_days',
			'dpma_view_log_retention_days',
			'dpma_enable_view_logging',
			'dpma_view_log_user_id',
			'dpma_email_from_name',
			'dpma_email_from_address',
			'dpma_document_owner_roles',
			'dpma_owner_assignment_roles',
			'dpma_document_owner_assignments',
			'dpma_enable_review_alerts',
			'dpma_review_reminder_days',
			'dpma_approver_eligible_roles',
			'dpma_approver_roles',
			'dpma_enable_version_approval',
			'dpma_hub_page',
			'dpma_access_denied_login_title',
			'dpma_access_denied_login_message',
			'dpma_access_denied_restricted_title',
			'dpma_access_denied_restricted_message',
			'dpma_pdf_header_content',
			'dpma_pdf_footer_content',
			'dpma_pdf_header_image',
			'dpma_pdf_cover_page',
			'dpma_pdf_boilerplate',
			'dpma_page_gating_rules',
			'dpma_brand_colour_primary',
			'dpma_brand_colour_secondary',
			// Every option this plugin registers belongs here, or a
			// settings backup silently drops it. The list had drifted 28 keys
			// behind register_setting(); the gap is closed in full rather than
			// per-key, so an omission can never again read as a deliberate
			// starve of one option.
			'dpma_doctype_suggestion_roles',
			'dpma_ack_schedules',
			'dpma_proxy_ack_enabled',
			'dpma_login_redirect_outstanding',
			'dpma_record_ack_ip',
			'dpma_owner_attestation_enabled',
			'dpma_comprehension_passing_pct',
			'dpma_comprehension_retry_limit',
			'dpma_comprehension_cooldown_hours',
			'dpma_comprehension_show_count',
			'dpma_default_confidentiality_level',
			'dpma_hide_documents_from_guests',
			'dpma_rest_allow_anonymous',
			'dpma_enable_page_gating',
			'dpma_enable_dark_mode',
			'dpma_pdf_org_legal_name',
			'dpma_pdf_regulatory_id',
			'dpma_pdf_regulatory_id_label',
			'dpma_pdf_version_history_mode',
			'dpma_enable_pdf_download_tracking',
			// Uninstall preferences are site configuration and belong in a
			// settings backup, but they arm destructive behaviour on plugin
			// deletion — an import overwrites the target site's choices here.
			'dpma_uninstall_remove_config',
			'dpma_uninstall_remove_data',
			// F06-02 — the default audience, owner sign-off delegation, the
			// retention family and the IP / user-id capture switches. A backup
			// that omitted these restored the source site's content but not its
			// privacy posture. SettingsExportCoversRegisteredOptionsTest fails
			// when a registered option is missing from this list.
			'dpma_default_ack_target_roles',
			'dpma_default_target_audience',
			'dpma_owner_attestation_signoff_roles',
			'dpma_owner_attestation_require_separate_ack',
			'dpma_ack_retention_days',
			'dpma_edit_suggestions_retention_days',
			'dpma_faq_feedback_retention_days',
			'dpma_pdf_downloads_retention_days',
			'dpma_event_log_retention_days',
			'dpma_faq_feedback_store_ip',
			'dpma_search_log_user_id',
		);

		// F7-13 — derived, not hand-listed. The eleven email-subject options
		// used to be typed out here while register_setting() derives them from
		// get_email_template_keys(). `ack_overdue` was added to that map and
		// never to this list, so a settings export/import round-trip silently
		// dropped a customised overdue-reminder subject and the site reverted to
		// the default with no error. Deriving from the same source makes the
		// twelfth key impossible to forget.
		foreach ( array_keys( $this->get_email_template_keys() ) as $template_key ) {
			$keys[] = 'dpma_email_subject_' . $template_key;
		}

		/**
		 * Filter the option keys included in settings export/import.
		 *
		 * Extensions append their own
		 * option keys so a settings export round-trips their configuration too.
		 *
		 * This list is also the import's write allowlist, so the result is
		 * normalised: only string keys that start with `dpma_` are kept (a core
		 * option such as `default_role` can never be written by an import),
		 * duplicates are dropped, and a non-array result falls back to the core list.
		 *
		 * @param string[] $keys Exportable option keys.
		 */
		$filtered = apply_filters( 'dpma_exportable_option_keys', $keys );
		if ( ! is_array( $filtered ) ) {
			return $keys;
		}

		$normalised = array();
		foreach ( $filtered as $key ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			$clean_key = sanitize_key( $key );
			if ( str_starts_with( $clean_key, 'dpma_' ) ) {
				$normalised[] = $clean_key;
			}
		}

		return array_values( array_unique( $normalised ) );
	}

	/**
	 * Render comprehension gate section description (§4.2).
	 */
	public function render_comprehension_section(): void {
		echo '<p class="dpma-section-description">' . esc_html__( 'Set site-wide defaults for the pre-acknowledgement comprehension quiz. Admins add questions in the document metabox; these settings control how the quiz is drawn and graded. Per-document overrides are available on each document.', 'dantian-policy-management' ) . '</p>';
	}
} // end trait Settings_Section_Headers_Trait
