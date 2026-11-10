<?php
/**
 * Settings — Document Types management panel.
 *
 * Extracted from class-settings.php as part of S2-4 (settings class split).
 * Provides the Document Types companion panel, add/edit/delete handlers,
 * and hub-category tree deletion. It also holds two helpers the panel does not
 * own: the upgrade panel and the Redirect_Notice relay that carries settings
 * errors across a redirect. A split by concern waits for the god-class
 * milestone (DECISIONS 2026-05-07).
 *
 * @see Settings_Document_Types_Trait::render_upgrade_panel()    The upgrade panel (not a Document Types screen).
 * @see Settings_Document_Types_Trait::carry_settings_errors()   Notice relay: queue settings errors before a redirect.
 * @see Settings_Document_Types_Trait::restore_settings_errors() Notice relay: replay them on the next Settings load.
 *
 * @package Dpma\Admin
 */

namespace Dpma\Admin;

use Dpma\Content_Keys;
use Dpma\Redirect_Notice;
use Dpma\Request;

defined( 'ABSPATH' ) || exit;

// Nonce + capability verified inline in each handle_* method via check_admin_referer();
// PHPCS confirms clean without a file-wide nonce disable.
trait Settings_Document_Types_Trait {

	/**
	 * Redirect_Notice screen id for the notices the document-type handlers leave for the Settings screen.
	 * Its own id: 'dpma-settings' belongs to the Settings screen's other one-shot notices.
	 */
	private const DOCUMENT_TYPES_NOTICE_SCREEN = 'dpma-settings-document-types';

	/**
	 * Settings tab the Document Types panel is a companion of, as it is named in `?tab=`.
	 */
	private const DOCUMENT_TYPES_TAB = 'content';

	/**
	 * URL of the Document Types panel on the Settings screen.
	 *
	 * The tab state lives in `?tab=<id>`, which the server reads, so the Content tab is open
	 * before any script runs. The retired `#dpma-tab-panel-<id>` fragment never reached the
	 * server: the first tab opened and the tab script then scrolled to the top. A fragment
	 * here names an element the browser can jump to (the edit row, the delete confirmation),
	 * never a tab panel, so the tab script leaves it alone.
	 *
	 * @param array<string,int|string> $args     Extra query args (`edit_type`, `delete_type`).
	 * @param string                   $fragment Element id to land on, without the `#`; empty for none.
	 * @return string Admin URL, not yet escaped for output.
	 */
	private function document_types_url( array $args = array(), string $fragment = '' ): string {
		$url = add_query_arg(
			array_merge(
				array(
					'page' => 'dpma-settings',
					'tab'  => self::DOCUMENT_TYPES_TAB,
				),
				$args
			),
			admin_url( 'admin.php' )
		);

		return '' === $fragment ? $url : $url . '#' . $fragment;
	}

	/**
	 * `dpma_settings_companion_panels` — print the Document Types panel beside the settings form.
	 *
	 * @param mixed $active_tab Id of the tab the request opens.
	 */
	public function print_document_types_companion( $active_tab = '' ): void {
		$this->render_document_types_panel( self::DOCUMENT_TYPES_TAB === $active_tab );
	}

	/**
	 * Render the Document Types companion panel (outside the settings form).
	 *
	 * @param bool $is_active Whether the Content tab it belongs to is the open one.
	 */
	private function render_document_types_panel( bool $is_active = false ): void {
		$panel_id      = 'dpma-tab-panel-document_types';
		// Companion of the Content tab — Document Types sit alongside the
		// post-type/taxonomy slugs (moved there in the 2026-06-10 IA reorg).
		$companion_for = self::DOCUMENT_TYPES_TAB;
		$type_tax      = Content_Keys::document_type();
		$cat_tax       = Content_Keys::document_category();

		$terms = get_terms(
			array(
				'taxonomy'   => $type_tax,
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);

		if ( is_wp_error( $terms ) ) {
			$terms = array();
		}

		$defaults   = array( 'policy', 'procedure', 'guide', 'form' );
		$edit_id    = Request::get_id( 'edit_type' );
		$delete_id  = Request::get_id( 'delete_type' );
		$admin_url  = admin_url( 'admin-post.php' );
		$return_url = $this->document_types_url();

		printf(
			'<section id="%1$s" class="dpma-tab-panel dpma-tab-panel--companion%4$s" data-dpma-companion-of="%2$s" role="region" aria-label="%3$s">',
			esc_attr( $panel_id ),
			esc_attr( $companion_for ),
			esc_attr__( 'Document Types', 'dantian-policy-management' ),
			esc_attr( $is_active ? ' is-active' : '' )
		);

		echo '<div class="dpma-settings-section">';
		echo '<h2 class="dpma-settings-section__title">' . esc_html__( 'Manage Document Types', 'dantian-policy-management' ) . '</h2>';
		echo '<p class="dpma-section-description">'
			. esc_html__( 'Add, rename, or remove document types. These appear in the document editor, admin filters, shortcodes, and optionally as Document Hub tabs.', 'dantian-policy-management' )
			. '</p>';
		echo '<div class="dpma-settings-section__content">';

		// ── Delete confirmation ─────────────────────────────────────────
		if ( $delete_id ) {
			$this->render_document_type_delete_confirm( $delete_id, $type_tax, $cat_tax, $return_url, $admin_url );
		}

		// ── Types table ─────────────────────────────────────────────────
		echo '<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Document types', 'dantian-policy-management' ) . '">';
		echo '<table class="widefat striped dpma-doc-types-table">';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Name', 'dantian-policy-management' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Slug', 'dantian-policy-management' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Documents', 'dantian-policy-management' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Hub Tab', 'dantian-policy-management' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Docs Portal', 'dantian-policy-management' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Actions', 'dantian-policy-management' ) . '</th>';
		echo '</tr></thead><tbody>';

		if ( empty( $terms ) ) {
			echo '<tr><td colspan="6">' . esc_html__( 'No document types found.', 'dantian-policy-management' ) . '</td></tr>';
		}

		foreach ( $terms as $term ) {
			$is_default = in_array( $term->slug, $defaults, true );

			// The hub builds its tabs from document_type terms and hides one by the
			// flag on the TYPE term, so the column reads exactly what the hub reads.
			$has_hub_tab  = $this->type_has_hub_tab( (int) $term->term_id );
			$is_docs_type = $this->is_docs_type( $term );

			if ( $edit_id === $term->term_id ) {
				$this->render_document_type_edit_row( $term, $type_tax, $is_default, $has_hub_tab, $is_docs_type, $admin_url );
			} else {
				$this->render_document_type_row( $term, $is_default, $has_hub_tab, $is_docs_type, $return_url );
			}
		}

		echo '</tbody></table>';
		echo '</div>';

		// ── Add new type form ───────────────────────────────────────────
		$this->render_document_type_add_form( $admin_url );

		echo '</div>'; // .dpma-settings-section__content
		echo '</div>'; // .dpma-settings-section
		echo '</section>';
	}

	/**
	 * F4-01 — gate a document-type CRUD handler on the plugin cap AND the
	 * taxonomy's own capability.
	 *
	 * These handlers call `wp_insert_term()`, `wp_update_term()` and
	 * `wp_delete_term()`, and the delete path cascades through an entire hub
	 * category tree in a second taxonomy. That is `manage_categories`-class
	 * authority in WordPress terms. The gate was `dpma_manage_settings` alone —
	 * a plugin-invented capability that carries no taxonomy authority at all, so
	 * the check was strictly weaker than the strongest action reachable through
	 * it.
	 *
	 * No live exposure on a default install (only `administrator` receives
	 * `dpma_manage_settings`, and administrators hold the taxonomy caps), but
	 * the capability is documented as delegable — so the moment a site grants it
	 * to a non-admin, that user could restructure taxonomies WordPress never
	 * gave them rights over.
	 *
	 * Reads the capability off the registered taxonomy object rather than
	 * hardcoding `manage_categories`, so a site that customises `capabilities`
	 * on registration is honoured.
	 *
	 * A handler that also writes to a second taxonomy (the delete handler's hub
	 * category tree) asks again for that taxonomy, so the check follows every
	 * taxonomy the handler touches, not only the one the form names.
	 *
	 * @param string $cap_key    Which taxonomy cap to require: 'manage_terms', 'edit_terms' or 'delete_terms'.
	 * @param string $tax_option Option holding the taxonomy slug: 'dpma_document_type_tax' (default)
	 *                           or 'dpma_document_category_tax'.
	 */
	private function require_document_type_capability( string $cap_key, string $tax_option = 'dpma_document_type_tax' ): void {
		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			$this->deny_document_type_access();
		}

		$taxonomy = get_taxonomy( Content_Keys::get( $tax_option ) );

		// An unregistered taxonomy means the CRUD target does not exist; refuse
		// rather than fall through to an unguarded write.
		if ( ! $taxonomy ) {
			$this->deny_document_type_access();
		}

		$required = $taxonomy->cap->{$cap_key} ?? 'manage_categories';

		if ( ! current_user_can( $required ) ) {
			$this->deny_document_type_access();
		}
	}

	/**
	 * Ends the request with a 403 and the standard permission message.
	 *
	 * The message is escaped here, at the wp_die() call, so no caller has to
	 * trust a pre-escaped variable.
	 */
	private function deny_document_type_access(): never {
		wp_die(
			esc_html__( 'You do not have permission to perform this action.', 'dantian-policy-management' ),
			'',
			array( 'response' => 403 )
		);
	}

	/**
	 * Whether a document type's tab is shown in the Document Hub ([dpma_hub]).
	 *
	 * The hub builds its tabs from document_type terms and drops a tab when the
	 * type term carries `_dpma_hub_tab_hidden` (Shortcodes_Hub). A type with no
	 * flag therefore shows its tab, which is why the default is "shown".
	 *
	 * @param int $type_term_id Document type term ID.
	 * @return bool True when the type's tab is shown in the hub.
	 */
	private function type_has_hub_tab( int $type_term_id ): bool {
		return ! get_term_meta( $type_term_id, '_dpma_hub_tab_hidden', true );
	}

	/**
	 * Show or hide a document type's tab in the Document Hub ([dpma_hub]).
	 *
	 * Writes the flag on the TYPE term — the term the hub reads — and never
	 * touches a document_category term. Showing deletes the flag rather than
	 * storing a falsy value, so a shown tab leaves no meta row behind.
	 *
	 * @param int  $type_term_id Document type term ID.
	 * @param bool $show         True to show the tab, false to hide it.
	 * @return void
	 */
	private function set_type_hub_tab( int $type_term_id, bool $show ): void {
		if ( $show ) {
			delete_term_meta( $type_term_id, '_dpma_hub_tab_hidden' );
			return;
		}

		update_term_meta( $type_term_id, '_dpma_hub_tab_hidden', '1' );
	}

	/**
	 * Whether a document type is enabled for the Docs Portal ([dpma_docs]).
	 * Defaults to true for the 'guide' slug when no meta has been saved yet.
	 *
	 * @param \WP_Term $term Document type term.
	 * @return bool
	 */
	private function is_docs_type( \WP_Term $term ): bool {
		$meta = get_term_meta( $term->term_id, '_dpma_docs_type', true );

		if ( '' === $meta ) {
			// No meta saved yet: default on for 'guide', off for everything else.
			return 'guide' === $term->slug;
		}

		return '1' === $meta;
	}

	/**
	 * Render a single document type row in view mode.
	 *
	 * @param \WP_Term $term         Term object.
	 * @param bool     $is_default   Whether this is a built-in type.
	 * @param bool     $has_hub_tab  Whether the type's tab is shown in [dpma_hub].
	 * @param bool     $is_docs_type Whether this type appears in [dpma_docs].
	 * @param string   $return_url   Base URL to return to after actions.
	 */
	private function render_document_type_row( \WP_Term $term, bool $is_default, bool $has_hub_tab, bool $is_docs_type, string $return_url ): void {
		$edit_url   = $this->document_types_url( array( 'edit_type' => $term->term_id ), 'dpma-doc-type-edit' );
		$delete_url = $this->document_types_url( array( 'delete_type' => $term->term_id ), 'dpma-doc-type-delete-confirm' );

		echo '<tr>';
		echo '<td>';
		echo '<strong>' . esc_html( $term->name ) . '</strong>';
		if ( $is_default ) {
			echo ' <span class="dpma-settings-badge dpma-settings-badge--default">' . esc_html__( 'Built-in', 'dantian-policy-management' ) . '</span>';
		}
		echo '</td>';
		echo '<td><code>' . esc_html( $term->slug ) . '</code></td>';
		echo '<td>' . absint( $term->count ) . '</td>';
		echo '<td>';
		if ( $has_hub_tab ) {
			echo '<span class="dashicons dashicons-yes-alt dpma-icon-yes" aria-hidden="true"></span>';
			echo '<span class="screen-reader-text">' . esc_html__( 'Yes', 'dantian-policy-management' ) . '</span>';
		} else {
			echo '<span class="dashicons dashicons-minus dpma-icon-no" aria-hidden="true"></span>';
			echo '<span class="screen-reader-text">' . esc_html__( 'No', 'dantian-policy-management' ) . '</span>';
		}
		echo '</td>';
		echo '<td>';
		if ( $is_docs_type ) {
			echo '<span class="dashicons dashicons-yes-alt dpma-icon-yes" aria-hidden="true"></span>';
			echo '<span class="screen-reader-text">' . esc_html__( 'Yes', 'dantian-policy-management' ) . '</span>';
		} else {
			echo '<span class="dashicons dashicons-minus dpma-icon-no" aria-hidden="true"></span>';
			echo '<span class="screen-reader-text">' . esc_html__( 'No', 'dantian-policy-management' ) . '</span>';
		}
		echo '</td>';
		echo '<td>';
		echo '<a href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Edit', 'dantian-policy-management' ) . '</a>';
		echo ' | ';
		echo '<a href="' . esc_url( $delete_url ) . '" class="dpma-delete-link">' . esc_html__( 'Delete', 'dantian-policy-management' ) . '</a>';
		echo '</td>';
		echo '</tr>';
	}

	/**
	 * Render a document type row in edit mode.
	 *
	 * @param \WP_Term $term         Term object.
	 * @param string   $type_tax     Document type taxonomy slug.
	 * @param bool     $is_default   Whether this is a built-in type.
	 * @param bool     $has_hub_tab  Whether the type's tab is shown in [dpma_hub].
	 * @param bool     $is_docs_type Whether this type appears in [dpma_docs].
	 * @param string   $admin_url    admin-post.php URL.
	 */
	private function render_document_type_edit_row( \WP_Term $term, string $type_tax, bool $is_default, bool $has_hub_tab, bool $is_docs_type, string $admin_url ): void {
		$cancel_url = $this->document_types_url();

		echo '<tr id="dpma-doc-type-edit" class="dpma-doc-type-editing">';
		echo '<td colspan="6">';
		echo '<form method="post" data-dpma-dirty-guard="1" action="' . esc_url( $admin_url ) . '">';
		echo '<input type="hidden" name="action" value="dpma_edit_document_type">';
		echo '<input type="hidden" name="term_id" value="' . absint( $term->term_id ) . '">';
		wp_nonce_field( 'dpma_edit_document_type_' . $term->term_id, 'dpma_doctype_edit_nonce' );
		echo '<div class="dpma-inline-edit">';
		echo '<label for="dpma-edit-name-' . absint( $term->term_id ) . '" class="screen-reader-text">' . esc_html__( 'Type name', 'dantian-policy-management' ) . '</label>';
		printf(
			'<input type="text" id="dpma-edit-name-%1$d" name="type_name" value="%2$s" class="regular-text" required>',
			absint( $term->term_id ),
			esc_attr( $term->name )
		);
		echo ' <code>' . esc_html( $term->slug ) . '</code>';
		if ( $is_default ) {
			echo ' <span class="dpma-settings-badge dpma-settings-badge--default">' . esc_html__( 'Built-in', 'dantian-policy-management' ) . '</span>';
		}
		echo '</div>';
		echo '<div class="dpma-inline-edit dpma-u-mt-8">';
		printf(
			'<label><input type="checkbox" name="hub_tab" value="1"%s> %s</label>',
			checked( $has_hub_tab, true, false ),
			esc_html__( 'Show as Document Hub tab', 'dantian-policy-management' )
		);
		echo '&nbsp;&nbsp;&nbsp;';
		printf(
			'<label><input type="checkbox" name="docs_type" value="1"%s> %s</label>',
			checked( $is_docs_type, true, false ),
			esc_html__( 'Show in Docs Portal ([dpma_docs])', 'dantian-policy-management' )
		);
		echo ' <span class="dpma-inline-edit__actions">';
		echo '<button type="submit" class="button button-primary button-small">' . esc_html__( 'Save', 'dantian-policy-management' ) . '</button>';
		echo ' <a href="' . esc_url( $cancel_url ) . '" class="button button-secondary button-small">' . esc_html__( 'Cancel', 'dantian-policy-management' ) . '</a>';
		echo '</span>';
		echo '</div>';
		echo '</form>';
		echo '</td>';
		echo '</tr>';
	}

	/**
	 * Render the delete confirmation for a document type.
	 *
	 * @param int    $term_id    Term ID to delete.
	 * @param string $type_tax   Document type taxonomy slug.
	 * @param string $cat_tax    Document category taxonomy slug.
	 * @param string $return_url Cancel URL.
	 * @param string $admin_url  admin-post.php URL.
	 */
	private function render_document_type_delete_confirm( int $term_id, string $type_tax, string $cat_tax, string $return_url, string $admin_url ): void {
		$term = get_term( $term_id, $type_tax );

		if ( ! $term || is_wp_error( $term ) ) {
			return;
		}

		$defaults    = array( 'policy', 'procedure', 'guide', 'form' );
		$is_default  = in_array( $term->slug, $defaults, true );
		$hub_cat     = $this->resolve_type_hub_category( $term->slug, $cat_tax );
		$hub_summary = null !== $hub_cat ? $this->hub_category_tree_summary( $hub_cat, $cat_tax ) : array(
			'documents' => 0,
			'children'  => 0,
		);

		echo '<div id="dpma-doc-type-delete-confirm" class="dpma-delete-confirm notice notice-warning" tabindex="-1">';
		echo '<h3>' . esc_html__( 'Confirm Deletion', 'dantian-policy-management' ) . '</h3>';

		if ( $is_default ) {
			echo '<p><strong>' . esc_html__( 'This is a built-in document type.', 'dantian-policy-management' ) . '</strong></p>';
		}

		if ( $term->count > 0 ) {
			printf(
				'<p>' . esc_html(
					/* translators: 1: number of documents, 2: type name */
					_n(
						'%1$d document is assigned to "%2$s". It will have no type after deletion.',
						'%1$d documents are assigned to "%2$s". They will have no type after deletion.',
						$term->count,
						'dantian-policy-management'
					)
				) . '</p>',
				absint( $term->count ),
				esc_html( $term->name )
			);
		} else {
			printf(
				/* translators: %s: document type name */
				'<p>' . esc_html__( 'No documents are assigned to "%s".', 'dantian-policy-management' ) . '</p>',
				esc_html( $term->name )
			);
		}

		echo '<form method="post" action="' . esc_url( $admin_url ) . '">';
		echo '<input type="hidden" name="action" value="dpma_delete_document_type">';
		echo '<input type="hidden" name="term_id" value="' . absint( $term->term_id ) . '">';
		wp_nonce_field( 'dpma_delete_document_type_' . $term->term_id, 'dpma_doctype_delete_nonce' );

		if ( null !== $hub_cat ) {
			// The category the handler must act on: it deletes only when its own
			// resolution of the type's slug is this term.
			echo '<input type="hidden" name="hub_category_id" value="' . absint( $hub_cat->term_id ) . '">';
			echo '<p>';
			printf(
				'<label><input type="checkbox" name="delete_hub_category" value="1"> %s</label>',
				esc_html( $this->hub_category_delete_label( $hub_cat->name, $hub_summary['children'], $hub_summary['documents'] ) )
			);
			echo '</p>';
		}

		echo '<p>';
		echo '<button type="submit" class="button button-primary dpma-delete-link">'
			. esc_html__( 'Confirm Delete', 'dantian-policy-management' )
			. '</button>';
		echo ' <a href="' . esc_url( $return_url ) . '" class="button button-secondary">'
			. esc_html__( 'Cancel', 'dantian-policy-management' )
			. '</a>';
		echo '</p>';
		echo '</form>';
		echo '</div>';
	}

	/**
	 * The label of the "also delete the hub category" checkbox.
	 *
	 * Each branch is one whole translatable sentence with every value a placeholder,
	 * so a translator can reorder it; the count nouns are whole noun phrases.
	 *
	 * @param string $name      Hub category name.
	 * @param int    $children  Sub-categories deleted with it.
	 * @param int    $documents Distinct documents in the category and its sub-categories.
	 * @return string Plain text; the caller escapes it.
	 */
	private function hub_category_delete_label( string $name, int $children, int $documents ): string {
		if ( $children > 0 ) {
			return sprintf(
				/* translators: 1: hub category name, 2: number of sub-categories deleted with it (e.g. "2 sub-categories"), 3: number of distinct documents in the whole tree (e.g. "5 documents"). The documents themselves are not deleted. */
				__( 'Also delete the matching hub tab category "%1$s" and its %2$s (%3$s assigned; the documents are kept)', 'dantian-policy-management' ),
				$name,
				sprintf(
					/* translators: %d: number of sub-categories */
					_n( '%d sub-category', '%d sub-categories', $children, 'dantian-policy-management' ),
					$children
				),
				sprintf(
					/* translators: %d: number of documents */
					_n( '%d document', '%d documents', $documents, 'dantian-policy-management' ),
					$documents
				)
			);
		}

		return sprintf(
			/* translators: 1: hub category name, 2: number of distinct documents assigned to it */
			_n(
				'Also delete the matching hub tab category "%1$s" (%2$d document assigned)',
				'Also delete the matching hub tab category "%1$s" (%2$d documents assigned)',
				$documents,
				'dantian-policy-management'
			),
			$name,
			$documents
		);
	}

	/**
	 * The hub category that matches a document type's slug.
	 *
	 * One resolver for the delete confirmation and the delete handler, so the screen
	 * offers, and the handler removes, the same term. Order: the slug itself, then
	 * its "s" plural, then an "-ies" plural when it ends in "y" (policy -> policies).
	 *
	 * @param string $slug    Document type slug.
	 * @param string $cat_tax Document category taxonomy slug.
	 * @return \WP_Term|null
	 */
	private function resolve_type_hub_category( string $slug, string $cat_tax ): ?\WP_Term {
		$candidates = array( $slug, $slug . 's' );
		if ( str_ends_with( $slug, 'y' ) ) {
			$candidates[] = substr( $slug, 0, -1 ) . 'ies';
		}

		foreach ( $candidates as $candidate ) {
			$found = get_term_by( 'slug', $candidate, $cat_tax );
			if ( $found instanceof \WP_Term ) {
				return $found;
			}
		}

		return null;
	}

	/**
	 * What deleting a hub category takes with it: its sub-categories and the documents in the tree.
	 *
	 * @param \WP_Term $category Hub category.
	 * @param string   $cat_tax  Document category taxonomy slug.
	 * @return array{documents:int,children:int} Distinct documents across the whole tree; descendant count.
	 */
	private function hub_category_tree_summary( \WP_Term $category, string $cat_tax ): array {
		$children = get_term_children( $category->term_id, $cat_tax );
		$children = is_wp_error( $children ) ? array() : array_map( 'intval', $children );

		$objects = get_objects_in_term( array_merge( array( (int) $category->term_id ), $children ), $cat_tax );

		return array(
			'documents' => is_wp_error( $objects ) ? 0 : count( array_unique( $objects ) ),
			'children'  => count( $children ),
		);
	}

	/**
	 * Render the Add New Document Type form.
	 *
	 * @param string $admin_url admin-post.php URL.
	 */
	private function render_document_type_add_form( string $admin_url ): void {
		echo '<div class="dpma-add-type-form">';
		echo '<h3>' . esc_html__( 'Add New Document Type', 'dantian-policy-management' ) . '</h3>';
		echo '<form method="post" data-dpma-dirty-guard="1" action="' . esc_url( $admin_url ) . '">';
		echo '<input type="hidden" name="action" value="dpma_add_document_type">';
		wp_nonce_field( 'dpma_add_document_type', 'dpma_doctype_add_nonce' );

		echo '<div class="dpma-add-type-fields">';

		echo '<div class="dpma-add-type-field">';
		echo '<label for="dpma-new-type-name">' . esc_html__( 'Name', 'dantian-policy-management' ) . '</label>';
		echo '<input type="text" id="dpma-new-type-name" name="type_name" class="regular-text" required>';
		echo '</div>';

		echo '<div class="dpma-add-type-field">';
		echo '<label>';
		echo '<input type="checkbox" name="hub_tab" value="1" checked>';
		echo ' ' . esc_html__( 'Show as Document Hub tab', 'dantian-policy-management' );
		echo '</label>';
		echo '<p class="description">'
			. esc_html__( 'Shows this type as a tab in the Document Hub ([dpma_hub]). Untick to hide the tab; you can change this later.', 'dantian-policy-management' )
			. '</p>';
		echo '</div>';

		echo '<div class="dpma-add-type-field">';
		echo '<label>';
		echo '<input type="checkbox" name="add_docs_type" value="1">';
		echo ' ' . esc_html__( 'Show in Docs Portal ([dpma_docs])', 'dantian-policy-management' );
		echo '</label>';
		echo '<p class="description">'
			. esc_html__( 'Documents of this type will appear in documentation portals built with [dpma_docs].', 'dantian-policy-management' )
			. '</p>';
		echo '</div>';

		echo '</div>';

		echo '<p><button type="submit" class="button button-primary">'
			. esc_html__( 'Add Document Type', 'dantian-policy-management' )
			. '</button></p>';
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Handle adding a new document type.
	 */
	public function handle_add_document_type(): void {
		check_admin_referer( 'dpma_add_document_type', 'dpma_doctype_add_nonce' );

		$this->require_document_type_capability( 'manage_terms' );

		$name      = isset( $_POST['type_name'] ) ? sanitize_text_field( wp_unslash( $_POST['type_name'] ) ) : '';
		$hub_tab   = ! empty( $_POST['hub_tab'] );
		$docs_type = ! empty( $_POST['add_docs_type'] );
		$type_tax  = Content_Keys::document_type();

		if ( '' === $name ) {
			$this->redirect_document_types( 'error', __( 'Type name cannot be empty.', 'dantian-policy-management' ) );
			return;
		}

		$slug = sanitize_title( $name );

		// A name made only of punctuation sanitises to nothing; core would then
		// derive a slug of its own that this handler never saw.
		if ( '' === $slug ) {
			$this->redirect_document_types( 'error', __( 'Use letters or numbers in the type name.', 'dantian-policy-management' ) );
			return;
		}

		if ( term_exists( $slug, $type_tax ) ) {
			$this->redirect_document_types( 'error', __( 'A document type with that slug already exists.', 'dantian-policy-management' ) );
			return;
		}

		$result = wp_insert_term( $name, $type_tax, array( 'slug' => $slug ) );

		if ( is_wp_error( $result ) ) {
			$this->redirect_document_types( 'error', $result->get_error_message() );
			return;
		}

		// The slug core stored, not the one requested: it can uniquify the slug (one
		// shared with a term of another taxonomy), and the role matrix is looked up by
		// the stored one.
		$stored = get_term( (int) $result['term_id'], $type_tax );
		$slug   = $stored instanceof \WP_Term ? $stored->slug : $slug;

		// Save Docs Portal preference as term meta.
		if ( $docs_type ) {
			update_term_meta( (int) $result['term_id'], '_dpma_docs_type', '1' );
		}

		$message = sprintf(
			/* translators: %s: document type name */
			__( 'Document type "%s" added.', 'dantian-policy-management' ),
			$name
		);

		// The Document Hub builds its tabs from document types, so showing or
		// hiding the tab is a flag on this type term — no category is created.
		$this->set_type_hub_tab( (int) $result['term_id'], $hub_tab );
		if ( ! $hub_tab ) {
			$message .= ' ' . __( 'Its Document Hub tab is hidden.', 'dantian-policy-management' );
		}

		if ( $this->seed_suggestion_roles_for_new_type( $slug ) ) {
			$message .= ' ' . sprintf(
				/* translators: %s: label of the edit-suggestion row for documents with no type, e.g. "Other (no type)" */
				__( 'It starts with the edit-suggestion roles of "%s".', 'dantian-policy-management' ),
				Content_Keys::untyped_label()
			);
		}

		$this->redirect_document_types( 'success', $message );
	}

	/**
	 * Give a new document type the "Other (no type)" row's suggestion roles.
	 *
	 * FREE-M3: the Edit Suggestion role matrix had a row only for the types that
	 * existed when it was seeded, so a type added later denied every
	 * non-administrator until someone found its row. A new type starts from the
	 * untyped row instead — the roles that already apply to documents before they
	 * are given a type — and the admin can change it under Settings → Features.
	 * Nothing is written when that row is empty or the type already has a row.
	 *
	 * @param string $slug Slug of the document type just created.
	 * @return bool Whether roles were copied.
	 */
	private function seed_suggestion_roles_for_new_type( string $slug ): bool {
		$matrix = get_option( 'dpma_doctype_suggestion_roles', array() );
		if ( ! is_array( $matrix ) || isset( $matrix[ $slug ] ) ) {
			return false;
		}

		$untyped_roles = $matrix[ Content_Keys::UNTYPED_DOCUMENT_TYPE ] ?? array();
		if ( ! is_array( $untyped_roles ) || empty( $untyped_roles ) ) {
			return false;
		}

		$matrix[ $slug ] = $untyped_roles;

		// The sanitizer keeps the stored matrix unless the input carries the
		// grid's [__present] marker (P-M1); this write is the whole matrix, so it
		// carries the marker, as the wizard's seed does (Journey F-1).
		$matrix['__present'] = '1';

		return (bool) update_option( 'dpma_doctype_suggestion_roles', $matrix );
	}

	/**
	 * Handle editing a document type label.
	 */
	public function handle_edit_document_type(): void {
		$term_id = isset( $_POST['term_id'] ) ? absint( wp_unslash( $_POST['term_id'] ) ) : 0;
		check_admin_referer( 'dpma_edit_document_type_' . $term_id, 'dpma_doctype_edit_nonce' );

		// edit_terms: this handler renames an existing term (wp_update_term()); it
		// creates and deletes nothing.
		$this->require_document_type_capability( 'edit_terms' );

		$new_name  = isset( $_POST['type_name'] ) ? sanitize_text_field( wp_unslash( $_POST['type_name'] ) ) : '';
		$hub_tab   = ! empty( $_POST['hub_tab'] );
		$docs_type = ! empty( $_POST['docs_type'] );
		$type_tax  = Content_Keys::document_type();

		if ( '' === $new_name ) {
			$this->redirect_document_types( 'error', __( 'Type name cannot be empty.', 'dantian-policy-management' ) );
			return;
		}

		$term = get_term( $term_id, $type_tax );
		if ( ! $term || is_wp_error( $term ) ) {
			$this->redirect_document_types( 'error', __( 'Document type not found.', 'dantian-policy-management' ) );
			return;
		}

		$result = wp_update_term( $term_id, $type_tax, array( 'name' => $new_name ) );

		if ( is_wp_error( $result ) ) {
			$this->redirect_document_types( 'error', $result->get_error_message() );
			return;
		}

		// Save Docs Portal preference as term meta on the document type itself.
		// No manual portal-version bump (F-S21-02): the cached portal list is an ID
		// list per tag and the type filter runs per request after it, so neither a
		// rename nor this flag stales it.
		update_term_meta( $term_id, '_dpma_docs_type', $docs_type ? '1' : '0' );

		$message = sprintf(
			/* translators: %s: new document type name */
			__( 'Document type renamed to "%s".', 'dantian-policy-management' ),
			$new_name
		);

		// Show or hide this type's tab in [dpma_hub]. The hub reads the flag from
		// the type term itself, so this never looks up, creates, or renames a
		// document_category term (a type rename no longer renames a category).
		$this->set_type_hub_tab( $term_id, $hub_tab );
		if ( ! $hub_tab ) {
			$message .= ' ' . __( 'Hub tab hidden.', 'dantian-policy-management' );
		}

		$this->redirect_document_types(
			'success',
			$message
		);
	}

	/**
	 * Handle deleting a document type.
	 */
	public function handle_delete_document_type(): void {
		$term_id = isset( $_POST['term_id'] ) ? absint( wp_unslash( $_POST['term_id'] ) ) : 0;
		check_admin_referer( 'dpma_delete_document_type_' . $term_id, 'dpma_doctype_delete_nonce' );

		// delete_terms, not manage_terms: this handler also cascade-deletes an
		// entire hub category tree in a SECOND taxonomy via
		// delete_hub_category_tree(), so it is the most destructive of the three.
		$this->require_document_type_capability( 'delete_terms' );

		$type_tax        = Content_Keys::document_type();
		$cat_tax         = Content_Keys::document_category();
		$delete_hub_cat  = ! empty( $_POST['delete_hub_category'] );
		$posted_hub_cat  = isset( $_POST['hub_category_id'] ) ? absint( wp_unslash( $_POST['hub_category_id'] ) ) : 0;

		// The cascade deletes terms in the category taxonomy, which has capabilities
		// of its own. Resolve it before the first write: checked afterwards, a refusal
		// would leave the type deleted and its category tree kept.
		if ( $delete_hub_cat ) {
			$this->require_document_type_capability( 'delete_terms', 'dpma_document_category_tax' );
		}

		$term = get_term( $term_id, $type_tax );
		if ( ! $term || is_wp_error( $term ) ) {
			$this->redirect_document_types( 'error', __( 'Document type not found.', 'dantian-policy-management' ) );
			return;
		}

		// The category tree goes only when it is the one the confirmation named: the
		// handler resolves the type's slug again, and a different (or no) answer
		// than the posted term means the screen's promise no longer holds.
		$hub_cat = null;
		if ( $delete_hub_cat ) {
			$resolved = $this->resolve_type_hub_category( $term->slug, $cat_tax );
			if ( null !== $resolved && $posted_hub_cat > 0 && (int) $resolved->term_id === $posted_hub_cat ) {
				$hub_cat = $resolved;
			}
		}

		$name = $term->name;
		$slug = $term->slug;
		// What the category cascade removed and what it could not — recorded either
		// way so the audit row distinguishes "type only" from "type plus its tree".
		$hub_tree = array(
			'deleted' => 0,
			'failed'  => array(),
		);

		// wp_delete_term() re-sets each attached document's terms, and every
		// wp_set_object_terms() recounts. Defer the counts so each term is recounted
		// once when the deletes are done (F-S21-01). The previous state is restored,
		// not forced off, as the framework importer does; the redirects below run
		// after it, because exit would skip a `finally`.
		$was_deferred = (bool) wp_defer_term_counting();
		wp_defer_term_counting( true );
		try {
			$result = wp_delete_term( $term_id, $type_tax );

			if ( ! is_wp_error( $result ) && false !== $result && null !== $hub_cat ) {
				$hub_tree = $this->delete_hub_category_tree( $hub_cat->term_id, $cat_tax );
			}
		} finally {
			wp_defer_term_counting( $was_deferred );
		}

		if ( is_wp_error( $result ) || false === $result ) {
			$this->redirect_document_types( 'error', __( 'Failed to delete document type.', 'dantian-policy-management' ) );
			return;
		}

		$message = sprintf(
			/* translators: %s: document type name */
			__( 'Document type "%s" deleted.', 'dantian-policy-management' ),
			$name
		);

		// '' unless the hub category itself went; a cascade that failed part-way is
		// worded by what happened, not by what was asked for.
		$hub_cat_deleted = '';
		$notice_type     = 'success';
		if ( null !== $hub_cat ) {
			$parent_failed = in_array( (int) $hub_cat->term_id, $hub_tree['failed'], true );
			$total         = $hub_tree['deleted'] + count( $hub_tree['failed'] );

			if ( ! $parent_failed ) {
				$hub_cat_deleted = $hub_cat->name;
			}

			if ( array() === $hub_tree['failed'] ) {
				$message .= ' ' . __( 'The matching hub tab category was also deleted.', 'dantian-policy-management' );
			} elseif ( $parent_failed ) {
				$notice_type = 'error';
				$message    .= ' ' . __( 'The matching hub tab category could not be deleted.', 'dantian-policy-management' );
			} else {
				$notice_type = 'error';
				$message    .= ' ' . sprintf(
					/* translators: 1: number of hub tab categories that were deleted, 2: number of categories in the tree, including the hub tab category itself */
					_n(
						'Only %1$d of %2$d category in the matching hub tab tree was deleted; the rest could not be deleted.',
						'Only %1$d of %2$d categories in the matching hub tab tree were deleted; the rest could not be deleted.',
						$total,
						'dantian-policy-management'
					),
					$hub_tree['deleted'],
					$total
				);
			}
		} elseif ( $delete_hub_cat ) {
			$message .= ' ' . __( 'The matching hub tab category was not deleted because it is no longer the one the confirmation showed.', 'dantian-policy-management' );
		}

		// F4-07 — record the deletion. This handler removes a governance
		// taxonomy that documents are classified by, and optionally
		// cascade-deletes a hub category AND all of its children. It is
		// irreversible and nothing recorded who did it, what went, or when.
		//
		// The plugin has a first-class audit facility and already uses it for
		// materially smaller events — the settings importer logs every import.
		// A compliance product that logs an import but not the destruction of a
		// classification tree has its priorities inverted.
		\Dpma\Event_Log::security_event(
			'document_type_deleted',
			// The deleting user is the actor: the event's user_id column.
			array(
				'term_id'                => $term_id,
				'name'                   => $name,
				'slug'                   => $slug,
				'hub_tree_also_deleted'  => $hub_cat_deleted,
				'hub_tree_deleted_count' => $hub_tree['deleted'],
				'hub_tree_failed_ids'    => $hub_tree['failed'],
			)
		);

		$this->redirect_document_types( $notice_type, $message );
	}

	/**
	 * Delete a hub parent category and every category beneath it.
	 *
	 * WordPress's wp_delete_term() re-parents a deleted term's children to its own
	 * parent, so deleting only the direct children leaves the grandchildren
	 * re-parented first to the hub category and then, when that goes, to the root,
	 * where they appear as top-level hub tabs. The whole subtree is deleted,
	 * deepest first.
	 *
	 * A delete that returns a WP_Error or anything but true is a failure: the
	 * caller words its notice and its audit row by the outcome, not by the request.
	 *
	 * @param int    $parent_term_id Parent category term ID.
	 * @param string $taxonomy       Category taxonomy slug.
	 * @return array{deleted:int, failed:int[]} Terms deleted, and the ids that could not be.
	 */
	private function delete_hub_category_tree( int $parent_term_id, string $taxonomy ): array {
		$deleted = 0;
		$failed  = array();

		// All descendants, parents before their children (depth-first).
		$descendants = get_term_children( $parent_term_id, $taxonomy );

		if ( ! is_wp_error( $descendants ) ) {
			foreach ( array_reverse( $descendants ) as $descendant_id ) {
				if ( true === wp_delete_term( (int) $descendant_id, $taxonomy ) ) {
					++$deleted;
				} else {
					$failed[] = (int) $descendant_id;
				}
			}
		}

		if ( true === wp_delete_term( $parent_term_id, $taxonomy ) ) {
			++$deleted;
		} else {
			$failed[] = $parent_term_id;
		}

		return array(
			'deleted' => $deleted,
			'failed'  => $failed,
		);
	}

	/**
	 * Render the Upgrade tab panel (outside the settings form).
	 *
	 * @param bool $is_active Whether the Upgrade tab is the open one.
	 */
	private function render_upgrade_panel( bool $is_active = false ): void {
		$extended = $this->upgrade_panel_is_extended();

		$panel_id   = 'dpma-tab-panel-upgrade';
		$tab_btn_id = 'dpma-tab-btn-upgrade';
		printf(
			'<section id="%1$s" class="dpma-tab-panel dpma-tab-panel--upgrade%3$s" role="tabpanel" aria-labelledby="%2$s">',
			esc_attr( $panel_id ),
			esc_attr( $tab_btn_id ),
			esc_attr( $is_active ? ' is-active' : '' )
		);
		echo '<div class="dpma-settings-section">';
		echo '<h2 class="dpma-settings-section__title">' . esc_html__( 'Dantian Policy Management Pro', 'dantian-policy-management' ) . '</h2>';
		echo '<div class="dpma-settings-section__content">';

		if ( $extended ) {
			/**
			 * Renders the upgrade panel's content in place of Free's own copy.
			 *
			 * A render slot: an extension may supply the panel's content; Free's
			 * own copy is shown otherwise. Output must be escaped by the callback.
			 *
			 * @since 1.0.0
			 */
			do_action( 'dpma_upgrade_panel' );
		} else {
			echo '<div class="notice notice-info inline dpma-u-flush-mb-16">';
			echo '<p>' . esc_html__( 'Free runs your policy library and records who acknowledged which version, when. Pro is for when acknowledgement has to be managed — enforced reading, escalation when people don\'t act, and reporting shaped for an accreditor.', 'dantian-policy-management' ) . '</p>';
			echo '</div>';

			echo '<p class="dpma-section-description dpma-upgrade-heading">' . esc_html__( 'What changes when you upgrade:', 'dantian-policy-management' ) . '</p>';
			echo '<ul class="dpma-upgrade-list">';
			// Each bullet states the Free baseline and leads on what the paid tier
			// ADDS — never claim a capability Free already ships (reminders and
			// the per-person attestation export are Free; see readme.txt).
			echo '<li><strong>' . esc_html__( 'Walk into an audit with the pack, not just the trail.', 'dantian-policy-management' ) . '</strong> ' . esc_html__( 'Free exports the per-person attestation record — who acknowledged which version, and when. Pro adds the audit-day packaging: sealed evidence packs, bulk document export, and accreditation-matrix reporting.', 'dantian-policy-management' ) . '</li>';
			echo '<li><strong>' . esc_html__( 'Escalate what reminders can\'t fix.', 'dantian-policy-management' ) . '</strong> ' . esc_html__( 'Free already sends automated acknowledgement reminders on a configurable schedule. Pro adds escalation chains and manager digests on top, so persistent non-compliance lands with someone who can act on it.', 'dantian-policy-management' ) . '</li>';
			echo '<li><strong>' . esc_html__( 'Never let an approval stall silently.', 'dantian-policy-management' ) . '</strong> ' . esc_html__( 'Multi-stage review with escalation means a policy can\'t sit unapproved in someone\'s inbox while its review date quietly passes.', 'dantian-policy-management' ) . '</li>';
			echo '<li><strong>' . esc_html__( 'Show leadership the real picture.', 'dantian-policy-management' ) . '</strong> ' . esc_html__( 'Free shows compliance rates by role and risk tier. Pro adds the accreditation readiness matrix and a per-document compliance dashboard.', 'dantian-policy-management' ) . '</li>';
			echo '</ul>';

			echo '<div class="dpma-upsell-actions">';
			echo '<a class="button button-primary" href="' . esc_url( 'https://studio.dantianhealth.com.au/plugins/policy-management/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'See what Pro adds', 'dantian-policy-management' ) . '</a>';
			echo '</div>';
		}

		echo '</div>';
		echo '</div>';
		echo '</section>';
	}

	/**
	 * Redirect back to the Document Types settings tab with a notice.
	 *
	 * @param string $type    Notice type ('success' or 'error').
	 * @param string $message Notice message, plain text: it may carry a term name or a
	 *                        WP_Error message. Core echoes a settings error's message as
	 *                        HTML, so it is escaped here, once, for every caller.
	 */
	private function redirect_document_types( string $type, string $message ): void {
		add_settings_error( 'dpma_settings_group', 'dpma_doc_type', esc_html( $message ), 'success' === $type ? 'updated' : 'error' );
		$this->carry_settings_errors( self::DOCUMENT_TYPES_NOTICE_SCREEN );

		wp_safe_redirect( $this->document_types_url() );
		exit;
	}

	/**
	 * Keep this request's settings notices for the screen the handler redirects to.
	 *
	 * An admin-post handler runs outside options.php, so nothing hands its notices
	 * over the redirect. They are kept as server state in the signed-in user's
	 * {@see Redirect_Notice} row, under a screen id the landing screen passes to
	 * {@see self::restore_settings_errors()}; nothing about them travels in the URL.
	 *
	 * @param string $screen Redirect_Notice screen id the landing screen restores from.
	 * @return void
	 */
	private function carry_settings_errors( string $screen ): void {
		$errors = array();
		foreach ( get_settings_errors() as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}
			$errors[] = array(
				'setting' => (string) ( $error['setting'] ?? '' ),
				'code'    => (string) ( $error['code'] ?? '' ),
				'message' => (string) ( $error['message'] ?? '' ),
				'type'    => (string) ( $error['type'] ?? 'error' ),
			);
		}

		if ( array() !== $errors ) {
			Redirect_Notice::queue( $screen, 'settings_errors', array( 'errors' => $errors ) );
		}
	}

	/**
	 * Re-add the settings notices a handler kept for this screen, once.
	 *
	 * Call this immediately before `settings_errors()` on the landing screen. It
	 * reads and removes the waiting notice for `$screen`, so a reload shows nothing
	 * and another screen's notice is left alone.
	 *
	 * @param string $screen Redirect_Notice screen id the handler passed to carry_settings_errors().
	 * @return void
	 */
	private function restore_settings_errors( string $screen ): void {
		$notice = Redirect_Notice::take( $screen );
		if ( null === $notice || ! is_array( $notice['args']['errors'] ?? null ) ) {
			return;
		}

		foreach ( $notice['args']['errors'] as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}
			$type = (string) ( $error['type'] ?? 'error' );
			if ( ! in_array( $type, array( 'error', 'success', 'warning', 'info', 'updated' ), true ) ) {
				$type = 'error';
			}
			// Core prints a settings error's message as HTML, so only markup that
			// is safe in post content survives the round trip.
			add_settings_error(
				sanitize_key( (string) ( $error['setting'] ?? '' ) ),
				sanitize_key( (string) ( $error['code'] ?? '' ) ),
				wp_kses_post( (string) ( $error['message'] ?? '' ) ),
				$type
			);
		}
	}
} // end trait Settings_Document_Types_Trait
