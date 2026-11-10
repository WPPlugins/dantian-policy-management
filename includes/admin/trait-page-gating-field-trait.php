<?php
/**
 * Settings — Page gating rules field, modal, and inline script.
 *
 * Extracted from class-settings.php — S2-4.
 *
 * @package Dpma\Admin
 */

namespace Dpma\Admin;

use Dpma\Content_Keys;
use Dpma\Json_Island;
use Dpma\Page_Gating;
use Dpma\Plugin;
use Dpma\Plural_Forms;
use Dpma\Request;
use Dpma\Visibility;

defined( 'ABSPATH' ) || exit;

trait Settings_Page_Gating_Field_Trait {

	/**
	 * Redirect_Notice screen id for the notices the no-JS gating handlers leave for the Page Gating screen.
	 */
	private const PAGE_GATING_NOTICE_SCREEN = 'dpma-page-gating';

	/**
	 * Query argument that shows the no-JS "add a gating rule" form (S11-01).
	 *
	 * The form is a 200-page query and a list of options; most loads never use it
	 * (the script removes it), so the Page Gating screen prints a link carrying
	 * this argument and builds the form only when the argument is present.
	 */
	private const GATING_NOJS_ADD_ARG = 'dpma_gating_add';

	/**
	 * The furthest page the gating pickers' search will serve (F-S9-03).
	 *
	 * A request with no cursor names its page by number, and that number sets how
	 * many matches the search reads (an OFFSET for pages, a scan for documents), so
	 * it is capped. The picker's "load more" continues by cursor
	 * ({@see self::query_gating_candidates()}), which has no depth to cap; this
	 * limit only bounds the number-addressed form.
	 */
	private const GATING_SEARCH_MAX_PAGED = 50;

	/**
	 * Most candidate rows one document search reads before it stops (F-S9-03).
	 *
	 * 20 batches of 100. The pick rule can reject most of a library for a given
	 * user, which keeps the scan going even on page 1; this bounds the work per
	 * request, not only the matches wanted. A scan that stops here hands back a
	 * cursor, so the next request continues past it instead of starting over.
	 */
	private const GATING_SEARCH_MAX_SCANNED = 2000;

	/**
	 * Memo of {@see self::gone_gating_documents()}: the labels ask once per document.
	 *
	 * @var array<int,int>|null
	 */
	private ?array $gone_gating_documents = null;

	/**
	 * Render page gating rules field — table with edit modal
	 *
	 * @param array $args Field arguments.
	 */
	public function render_page_gating_rules_field( array $args ): void {
		$option       = $args['option'];
		$rules        = get_option( $option, array() );
		$description  = $args['description'] ?? '';
		$document_cpt = Content_Keys::document();

		// Documents for the modal multi-select: the bounded published set, plus
		// every document a stored rule already requires (F05-09).
		$documents = $this->gating_picker_documents( $document_cpt, is_array( $rules ) ? $rules : array() );

		echo '<div class="dpma-field-wrap dpma-page-gating-field">';

		if ( $description ) {
			printf( '<div class="dpma-field-description dpma-u-mb-16">%s</div>', esc_html( $description ) );
		}

		/* ── Rules table ─────────────────────────────────────── */
		echo '<div class="dpma-table-scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Page gating rules', 'dantian-policy-management' ) . '">';
		echo '<table class="widefat striped dpma-gating-table" id="dpma-gating-table">';
		echo '<caption class="screen-reader-text">' . esc_html__( 'Page Gating Rules', 'dantian-policy-management' ) . '</caption>';
		echo '<thead><tr>';
		echo '<th scope="col">' . esc_html__( 'Content Type', 'dantian-policy-management' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Page / Document', 'dantian-policy-management' ) . '</th>';
		echo '<th scope="col">' . esc_html__( 'Required Document(s)', 'dantian-policy-management' ) . '</th>';
		echo '<th scope="col" class="dpma-u-w-120">' . esc_html__( 'Actions', 'dantian-policy-management' ) . '</th>';
		echo '</tr></thead><tbody>';

		if ( ! empty( $rules ) && is_array( $rules ) ) {
			$this->prime_gating_rule_titles( $rules, $document_cpt );

			foreach ( $rules as $index => $rule ) {
				$this->render_gating_table_row( $option, $index, $rule, $document_cpt );
			}
		} else {
			echo '<tr class="dpma-gating-empty-row"><td colspan="4"><em>';
			esc_html_e( 'No gating rules configured yet.', 'dantian-policy-management' );
			echo '</em></td></tr>';
		}

		echo '</tbody></table>';
		echo '</div>';

		// F-S4-11: the Add button and each row's Edit/Delete icons drive the
		// script's modal, so they show only once page-gating.js has taken over
		// (admin-settings.css hides `.dpma-gating-js-only` until the field is
		// `.is-enhanced`). Until then — no JavaScript, or a module that failed to
		// load — the server-rendered `.dpma-gating-nojs` controls add and delete
		// rules through real form posts, and the script removes them when it
		// enhances the field. Delete is a button on each row; Add is one link that
		// opens the form (S11-01), so the form's page query is paid only by a
		// visitor who asks for it.
		// no-js-path: link to this screen with dpma_gating_add=1 (a GET that only shows the form), which prints the fieldset that posts admin-post dpma_add_gating_rule.
		echo '<p class="dpma-u-mt-10 dpma-gating-js-only">';
		echo '<button type="button" class="button" id="dpma-gating-add-rule">';
		echo esc_html__( '+ Add Gating Rule', 'dantian-policy-management' );
		echo '</button></p>';

		$this->render_gating_nojs_add_entry( $document_cpt, $documents );

		/* ── Hidden inputs container (synced by JS) ──────────── */
		echo '<div id="dpma-gating-hidden-inputs">';
		if ( ! empty( $rules ) && is_array( $rules ) ) {
			foreach ( $rules as $index => $rule ) {
				$this->render_gating_hidden_fields( $option, $index, $rule );
			}
		}
		echo '</div>';

		// ── Edit / Add modal ──────────────────────────────────
		// F-S4-01: printed in the admin footer, OUTSIDE the options form this
		// field renders into. Its search boxes and selects are working controls,
		// not settings; as descendants of the form, Enter in one of them was an
		// implicit submission that saved the page and threw away the draft rule.
		// page-gating.js finds the dialog by id, so where it sits does not matter
		// to the script.
		add_action(
			'admin_footer',
			function () use ( $document_cpt, $documents ): void {
				$this->render_gating_modal( $document_cpt, $documents );
				$this->render_gating_nojs_forms();
			}
		);

		echo '</div>'; // .dpma-page-gating-field

		$this->print_page_gating_script( $option, $document_cpt, $documents );
	}

	/**
	 * Load what the rules table names, ahead of its rows.
	 *
	 * Each row names its page and its required documents by title. They load in one
	 * pass (posts only: no term or meta caches are read) rather than one get_post()
	 * per title; ones already cached are skipped. A gated page that is itself a
	 * document is named through the title gate ({@see Visibility::title_for_viewer()}),
	 * which reads the audience-gate keys, so those are primed in one narrow read.
	 * The required documents are primed with the picker's list
	 * ({@see self::gating_picker_documents()}); a plain page is not gated.
	 *
	 * @param array<int|string,mixed> $rules        Stored gating rules.
	 * @param string                  $document_cpt Document CPT slug.
	 * @return void
	 */
	private function prime_gating_rule_titles( array $rules, string $document_cpt ): void {
		$title_ids = array();
		$gated_ids = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}
			$page_id     = absint( $rule['page_id'] ?? 0 );
			$title_ids[] = $page_id;
			if ( $page_id > 0 && sanitize_key( $rule['page_type'] ?? 'page' ) === $document_cpt ) {
				$gated_ids[] = $page_id;
			}
			if ( isset( $rule['required_documents'] ) && is_array( $rule['required_documents'] ) ) {
				foreach ( $rule['required_documents'] as $doc_id ) {
					$title_ids[] = absint( $doc_id );
				}
			}
		}

		$title_ids = array_values( array_unique( array_filter( $title_ids ) ) );
		if ( array() !== $title_ids ) {
			_prime_post_caches( $title_ids, false, false );
		}

		$this->prime_gating_gate_meta_for_ids( array_values( array_unique( $gated_ids ) ) );
	}

	/**
	 * Documents offered by the gating modal's multi-select.
	 *
	 * The first 200 published documents by title (PERF PHP-13: bounded) that the
	 * current user may pick (the same read-access rule as the modal's search,
	 * {@see self::user_can_pick_gating_document()}: a title in a list discloses
	 * that the document exists), PLUS every document a stored rule already
	 * requires, whatever its status, position or visibility. Without that, a rule
	 * pointing at a document past the cap, or a private one, had no matching
	 * option: the modal could not show it selected, and re-saving the rule dropped
	 * it (F05-09). The rules table already names those documents, so listing them
	 * discloses nothing new. A document past the cap is found with the modal's
	 * search box ({@see self::ajax_search_gating_documents()}).
	 *
	 * @param string           $document_cpt Document CPT slug.
	 * @param array<int,mixed> $rules        Stored gating rules.
	 * @return \WP_Post[]
	 */
	private function gating_picker_documents( string $document_cpt, array $rules ): array {
		$documents = get_posts(
			array(
				'post_type'              => $document_cpt,
				'dpma_apply_visibility'  => false, // Admin picker: the per-document check (user_can_pick_gating_document()) follows.
				'posts_per_page'         => 200, // PERF PHP-13: bounded; stored-rule documents are added below.
				'post_status'            => 'publish',
				'orderby'                => 'title',
				'order'                  => 'ASC',
				// Neither terms nor the whole meta cache are read: the pick rule reads
				// three gate keys, primed below for what needs them (F-S22-01).
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$stored = array();

		foreach ( $rules as $rule ) {
			if ( is_array( $rule ) && isset( $rule['required_documents'] ) && is_array( $rule['required_documents'] ) ) {
				foreach ( $rule['required_documents'] as $doc_id ) {
					$stored[ absint( $doc_id ) ] = true;
				}
			}
		}
		unset( $stored[0] );

		// The pick rule decides which documents are listed and (F-S9-02) whether a
		// listed one is named: a stored-rule document skips it for the first, not
		// for the second, and the name goes through the audience gate whatever the
		// pick rule did, so every listed document's gate keys are primed.
		$this->prime_gating_gate_meta( $documents );

		// Only what this user could open (F24-04) — except a document a stored rule
		// already requires, which must stay in the list so editing the rule keeps it.
		$documents = array_values(
			array_filter(
				$documents,
				fn( $doc ): bool => isset( $stored[ (int) $doc->ID ] ) || $this->user_can_pick_gating_document( (int) $doc->ID )
			)
		);

		$listed  = array_map( static fn( $doc ): int => (int) $doc->ID, $documents );
		$missing = array_values( array_diff( array_keys( $stored ), $listed ) );

		if ( empty( $missing ) ) {
			return $documents;
		}

		$extra = get_posts(
			array(
				'post_type'              => $document_cpt,
				'dpma_apply_visibility'  => false, // Admin picker: a document a stored rule requires stays listed whatever its visibility.
				'post__in'               => $missing,
				'post_status'            => 'any',
				'posts_per_page'         => count( $missing ),
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$this->prime_gating_gate_meta( $extra );

		$documents = array_merge( $documents, $extra );
		usort( $documents, static fn( $a, $b ): int => strnatcasecmp( (string) $a->post_title, (string) $b->post_title ) );

		return $documents;
	}

	/**
	 * Output one visible table row for a saved gating rule.
	 */
	private function render_gating_table_row( string $option, int $index, array $rule, string $document_cpt ): void {
		$page_id       = absint( $rule['page_id'] ?? 0 );
		$page_type     = sanitize_key( $rule['page_type'] ?? 'page' );
		$required_docs = isset( $rule['required_documents'] ) && is_array( $rule['required_documents'] )
			? array_map( 'intval', $rule['required_documents'] )
			: array();

		$type_label = ( $page_type === $document_cpt )
			? __( 'Document', 'dantian-policy-management' )
			: __( 'Page', 'dantian-policy-management' );

		// D-2 — the gated page may itself be a document: its title passes the filter.
		$page_title = $page_id ? Visibility::instance()->title_for_viewer( $page_id ) : '—';

		// Build document title list (F-S9-02: a document the user may not pick is
		// listed under the neutral label; its ID stays in data-required-docs).
		$doc_titles = array();
		foreach ( $required_docs as $did ) {
			$t = $did > 0 ? $this->gating_document_label( $did ) : '';
			if ( '' !== $t ) {
				$doc_titles[] = $t;
			}
		}
		$doc_display = ! empty( $doc_titles ) ? implode( ', ', $doc_titles ) : '—';

		printf(
			'<tr class="dpma-gating-row" data-index="%d" data-page-type="%s" data-page-id="%d" data-required-docs="%s">',
			absint( $index ),
			esc_attr( $page_type ),
			absint( $page_id ),
			esc_attr( wp_json_encode( $required_docs ) )
		);

		printf( '<td>%s</td>', esc_html( $type_label ) );
		printf( '<td>%s</td>', esc_html( $page_title ) );
		printf( '<td>%s', esc_html( $doc_display ) );
		if ( array() !== array_intersect( $required_docs, $this->gone_gating_documents() ) ) {
			// `inline` keeps core's script from moving the notice to the top of the screen.
			printf(
				'<div class="notice notice-warning inline"><p>%s</p></div>',
				esc_html( $this->gone_rule_warning() )
			);
		}
		echo '</td>';
		echo '<td>';
		// no-js-exempt: Edit opens the modal, which only the module shows; without JS a rule is changed by deleting and re-adding it.
		printf(
			'<button type="button" class="button button-small dpma-gating-edit dpma-gating-js-only" title="%1$s" aria-label="%2$s">',
			esc_attr__( 'Edit', 'dantian-policy-management' ),
			esc_attr(
				sprintf(
					/* translators: %s: title of the page/document the gating rule applies to. */
					__( 'Edit gating rule for %s', 'dantian-policy-management' ),
					$page_title
				)
			)
		);
		echo '<span class="dashicons dashicons-edit dpma-u-va-text-bottom"></span></button> ';
		// no-js-path: admin-post dpma_delete_gating_rule — the Delete submit button after this one posts the same delete.
		printf(
			'<button type="button" class="button button-small button-link-delete dpma-gating-delete dpma-gating-js-only" title="%1$s" aria-label="%2$s">',
			esc_attr__( 'Delete', 'dantian-policy-management' ),
			esc_attr(
				sprintf(
					/* translators: %s: title of the page/document the gating rule applies to. */
					__( 'Delete gating rule for %s', 'dantian-policy-management' ),
					$page_title
				)
			)
		);
		echo '<span class="dashicons dashicons-trash dpma-u-va-text-bottom"></span></button>';
		// F-S4-11: no-JS delete. It submits the separate delete form (the `form`
		// attribute; a form cannot nest inside the options form) with the rule's
		// index AND page, so a rule list that changed since this page loaded is
		// refused rather than the wrong rule deleted.
		printf(
			'<button type="submit" class="button button-small button-link-delete dpma-gating-nojs" form="dpma-gating-nojs-delete" name="rule" value="%1$s" aria-label="%2$s">%3$s</button>',
			esc_attr( absint( $index ) . ':' . $page_id ),
			esc_attr(
				sprintf(
					/* translators: %s: title of the page/document the gating rule applies to. */
					__( 'Delete gating rule for %s', 'dantian-policy-management' ),
					$page_title
				)
			),
			esc_html__( 'Delete', 'dantian-policy-management' )
		);
		echo '</td></tr>';
	}

	/**
	 * Render hidden form inputs that actually POST to options.php.
	 */
	private function render_gating_hidden_fields( string $option, int $index, array $rule ): void {
		$page_id       = absint( $rule['page_id'] ?? 0 );
		$page_type     = sanitize_key( $rule['page_type'] ?? 'page' );
		$required_docs = isset( $rule['required_documents'] ) && is_array( $rule['required_documents'] )
			? array_map( 'intval', $rule['required_documents'] )
			: array();

		printf(
			'<input type="hidden" name="%s[%d][page_type]" value="%s">',
			esc_attr( $option ),
			absint( $index ),
			esc_attr( $page_type )
		);
		printf(
			'<input type="hidden" name="%s[%d][page_id]" value="%d">',
			esc_attr( $option ),
			absint( $index ),
			absint( $page_id )
		);
		foreach ( $required_docs as $did ) {
			printf(
				'<input type="hidden" name="%s[%d][required_documents][]" value="%d">',
				esc_attr( $option ),
				absint( $index ),
				absint( $did )
			);
		}
	}

	/**
	 * Output the no-JS way to add a rule: a link, or the form once it is asked for (S11-01).
	 *
	 * The form lists 200 pages and the pickable documents, and the script removes it
	 * the moment it takes over, so building it on every load paid that query for a
	 * control only a visitor without JavaScript (or with a failed module) uses. A
	 * single link, `.dpma-gating-nojs` so the script removes it as well, reloads this
	 * screen with {@see self::GATING_NOJS_ADD_ARG}; reading the form is a GET, and the
	 * rule is still added by the POST the form makes. The argument only chooses what
	 * is printed, so it needs no nonce.
	 *
	 * @param string     $document_cpt Document CPT slug.
	 * @param \WP_Post[] $documents    Documents the modal offers ({@see self::gating_picker_documents()}).
	 */
	private function render_gating_nojs_add_entry( string $document_cpt, array $documents ): void {
		if ( 1 === Request::get_id( self::GATING_NOJS_ADD_ARG ) ) {
			$this->render_gating_nojs_add_fieldset( $document_cpt, $documents );
			return;
		}

		printf(
			'<p class="dpma-gating-nojs"><a href="%1$s">%2$s</a></p>',
			esc_url( $this->page_gating_url( true ) . '#dpma-gating-nojs-add-rule' ),
			esc_html__( 'Add a gating rule', 'dantian-policy-management' )
		);
	}

	/**
	 * Output the no-JS "add a rule" controls (F-S4-11).
	 *
	 * Named controls owned (via the `form` attribute) by the admin-post form that
	 * render_gating_nojs_forms() prints outside the options form, so they post to
	 * handle_add_gating_rule() and never ride along with an options.php save.
	 * The page list is bounded like the document list: the first 200 published
	 * pages by title (read as IDs, then one narrow title read), plus the documents
	 * the modal would offer. Past those, the
	 * script's searchable picker is the way in.
	 *
	 * @param string     $document_cpt Document CPT slug.
	 * @param \WP_Post[] $documents    Documents the modal offers ({@see self::gating_picker_documents()}).
	 */
	private function render_gating_nojs_add_fieldset( string $document_cpt, array $documents ): void {
		// The select needs an ID and a title per page, not the page rows: the query
		// returns IDs in title order and one narrow read supplies the stored titles.
		$page_ids = get_posts(
			array(
				'post_type'              => 'page',
				'post_status'            => 'publish',
				'posts_per_page'         => 200, // Bounded, as the document list is.
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$page_ids = array_map( 'intval', is_array( $page_ids ) ? $page_ids : array() );
		$titles   = Visibility::stored_titles_for( $page_ids );
		$pages    = array();
		foreach ( $page_ids as $page_id ) {
			// A page deleted between the two reads has no row and is left out.
			if ( isset( $titles[ $page_id ] ) ) {
				$pages[ $page_id ] = $titles[ $page_id ];
			}
		}

		// A document is gated only if this user could pick it in the modal.
		$gateable_documents = array_filter(
			$documents,
			fn( $doc ): bool => 'publish' === $doc->post_status && $this->user_can_pick_gating_document( (int) $doc->ID )
		);
		?>
		<fieldset id="dpma-gating-nojs-add-rule" class="dpma-gating-nojs dpma-gating-nojs-add">
			<legend><?php esc_html_e( 'Add a gating rule', 'dantian-policy-management' ); ?></legend>
			<p class="description"><?php esc_html_e( 'To change a rule, delete it and add it again.', 'dantian-policy-management' ); ?></p>
			<p>
				<label for="dpma-gating-nojs-page"><?php esc_html_e( 'Page / Document', 'dantian-policy-management' ); ?></label><br>
				<select id="dpma-gating-nojs-page" name="page_id" form="dpma-gating-nojs-add" required aria-describedby="dpma-gating-nojs-page-help">
					<option value=""><?php esc_html_e( '— Select —', 'dantian-policy-management' ); ?></option>
					<optgroup label="<?php esc_attr_e( 'Pages', 'dantian-policy-management' ); ?>">
						<?php foreach ( $pages as $page_id => $page_title ) : ?>
							<option value="<?php echo (int) $page_id; ?>"><?php echo esc_html( $page_title ); ?></option>
						<?php endforeach; ?>
					</optgroup>
					<optgroup label="<?php esc_attr_e( 'Documents', 'dantian-policy-management' ); ?>">
						<?php foreach ( $gateable_documents as $doc ) : ?>
							<option value="<?php echo (int) $doc->ID; ?>"><?php echo esc_html( $this->gating_document_label( (int) $doc->ID ) ); ?></option>
						<?php endforeach; ?>
					</optgroup>
				</select>
				<span id="dpma-gating-nojs-page-help" class="description"><?php esc_html_e( 'Lists the first 200 pages and documents by title.', 'dantian-policy-management' ); ?></span>
			</p>
			<p>
				<label for="dpma-gating-nojs-docs"><?php esc_html_e( 'Required Document(s)', 'dantian-policy-management' ); ?></label><br>
				<select id="dpma-gating-nojs-docs" name="required_documents[]" form="dpma-gating-nojs-add" multiple="multiple" size="6" required aria-describedby="dpma-gating-nojs-docs-help">
					<?php foreach ( $documents as $doc ) : ?>
						<option value="<?php echo (int) $doc->ID; ?>"><?php echo esc_html( $this->gating_document_label( (int) $doc->ID ) ); ?></option>
					<?php endforeach; ?>
				</select>
				<span id="dpma-gating-nojs-docs-help" class="description"><?php esc_html_e( 'Ctrl+click (Cmd+click on Mac) to select multiple documents.', 'dantian-policy-management' ); ?></span>
			</p>
			<p><button type="submit" class="button" form="dpma-gating-nojs-add"><?php esc_html_e( 'Add Rule', 'dantian-policy-management' ); ?></button></p>
		</fieldset>
		<?php
	}

	/**
	 * Output the two admin-post forms the no-JS controls submit (F-S4-11).
	 *
	 * Printed in the admin footer, outside the options form: a form cannot nest
	 * inside another, so the controls in the field reach these through their
	 * `form` attribute. Each carries its action and nonce; the visible controls
	 * carry the data.
	 */
	private function render_gating_nojs_forms(): void {
		$forms = array(
			'dpma-gating-nojs-add'    => 'dpma_add_gating_rule',
			'dpma-gating-nojs-delete' => 'dpma_delete_gating_rule',
		);
		foreach ( $forms as $form_id => $action ) {
			printf(
				'<form id="%1$s" class="dpma-gating-nojs-form" method="post" action="%2$s"><input type="hidden" name="action" value="%3$s"><input type="hidden" name="_wpnonce" value="%4$s"></form>',
				esc_attr( $form_id ),
				esc_url( admin_url( 'admin-post.php' ) ),
				esc_attr( $action ),
				esc_attr( wp_create_nonce( $action ) )
			);
		}
	}

	/**
	 * Admin-post handler: add a gating rule from the no-JS form (F-S4-11).
	 *
	 * Same nonce-then-capability order as every settings handler. The gated post
	 * must be a published page or document. The rule is appended and written with
	 * update_option(), so the option's registered sanitize callback
	 * (sanitize_page_gating_rules()) is the one implementation that validates and
	 * normalises every rule, including the pick rule for documents
	 * ({@see self::user_can_pick_gating_document()}, XD-php-053), exactly as on an
	 * options.php save, and its notices are the ones shown.
	 */
	public function handle_add_gating_rule(): void {
		check_admin_referer( 'dpma_add_gating_rule' );

		// D-02 — a gating rule decides what guests can reach; only an administrator changes one.
		if ( ! $this->current_user_can_change_option( 'dpma_page_gating_rules' ) ) {
			wp_die( esc_html__( 'You do not have permission to change page gating rules.', 'dantian-policy-management' ), 403 );
		}

		$document_cpt = Content_Keys::document();
		$rules        = get_option( 'dpma_page_gating_rules', array() );
		$rules        = is_array( $rules ) ? array_values( $rules ) : array();

		$page_id = isset( $_POST['page_id'] ) && is_scalar( $_POST['page_id'] ) ? absint( wp_unslash( $_POST['page_id'] ) ) : 0;
		$doc_ids = isset( $_POST['required_documents'] ) && is_array( $_POST['required_documents'] )
			? array_map( 'absint', wp_unslash( $_POST['required_documents'] ) )
			: array();

		$page    = $page_id > 0 ? get_post( $page_id ) : null;
		$page_ok = $page instanceof \WP_Post
			&& 'publish' === $page->post_status
			&& in_array( $page->post_type, array( 'page', $document_cpt ), true );

		if ( ! $page_ok ) {
			$this->redirect_page_gating( 'error', __( 'The rule was not added. Choose a published page or document to gate.', 'dantian-policy-management' ), true );
			return;
		}

		$required = array();
		foreach ( $doc_ids as $doc_id ) {
			if ( $doc_id > 0 ) {
				$required[ $doc_id ] = $doc_id;
			}
		}

		if ( empty( $required ) ) {
			$this->redirect_page_gating( 'error', __( 'The rule was not added. Choose at least one required document.', 'dantian-policy-management' ), true );
			return;
		}

		$rules[] = array(
			'page_id'            => $page_id,
			'page_type'          => $page->post_type,
			'required_documents' => array_values( $required ),
		);
		update_option( 'dpma_page_gating_rules', $rules );

		$this->redirect_page_gating();
	}

	/**
	 * Admin-post handler: delete a gating rule from the no-JS form (F-S4-11).
	 *
	 * The button posts `<index>:<page id>`. The rule is deleted only when the
	 * stored rule at that index still names that page; otherwise the list has
	 * changed since the page was loaded and nothing is deleted. The remaining
	 * rules are written with update_option(), through the same sanitize callback
	 * as an options.php save.
	 */
	public function handle_delete_gating_rule(): void {
		check_admin_referer( 'dpma_delete_gating_rule' );

		// D-02 — a gating rule decides what guests can reach; only an administrator changes one.
		if ( ! $this->current_user_can_change_option( 'dpma_page_gating_rules' ) ) {
			wp_die( esc_html__( 'You do not have permission to change page gating rules.', 'dantian-policy-management' ), 403 );
		}

		$rules  = get_option( 'dpma_page_gating_rules', array() );
		$rules  = is_array( $rules ) ? $rules : array();
		$posted = isset( $_POST['rule'] ) && is_scalar( $_POST['rule'] ) ? sanitize_text_field( wp_unslash( $_POST['rule'] ) ) : '';

		$parts   = explode( ':', $posted );
		$index   = 2 === count( $parts ) && ctype_digit( $parts[0] ) ? (int) $parts[0] : -1;
		$page_id = 2 === count( $parts ) ? absint( $parts[1] ) : 0;

		if ( ! isset( $rules[ $index ] ) || ! is_array( $rules[ $index ] ) || absint( $rules[ $index ]['page_id'] ?? 0 ) !== $page_id ) {
			$this->redirect_page_gating( 'error', __( 'Nothing was deleted: the gating rules changed after this page was loaded. Check the list and try again.', 'dantian-policy-management' ) );
			return;
		}

		unset( $rules[ $index ] );
		update_option( 'dpma_page_gating_rules', array_values( $rules ) );

		$this->redirect_page_gating( 'success', __( 'Gating rule deleted.', 'dantian-policy-management' ) );
	}

	/**
	 * The Page Gating screen's URL.
	 *
	 * @param bool $add_form Whether the URL asks for the no-JS add form ({@see self::GATING_NOJS_ADD_ARG}).
	 * @return string
	 */
	private function page_gating_url( bool $add_form = false ): string {
		$args = array( 'page' => 'dpma-page-gating' );
		if ( $add_form ) {
			$args[ self::GATING_NOJS_ADD_ARG ] = 1;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Return to the Page Gating screen with this request's notices.
	 *
	 * Queues `$message` (if any) beside the notices the sanitize callback added,
	 * and keeps them for the screen as server state ({@see \Dpma\Redirect_Notice}); the
	 * Page Gating screen restores them before it prints its notices.
	 *
	 * A refused add comes back with the no-JS add form open, not the link that
	 * opens it, so the visitor is not asked to click again to retry (S11-01).
	 *
	 * @param string $type            'success' or 'error'; ignored when `$message` is empty.
	 * @param string $message         Notice text.
	 * @param bool   $reopen_add_form Whether to return to the open no-JS add form.
	 */
	private function redirect_page_gating( string $type = 'success', string $message = '', bool $reopen_add_form = false ): void {
		if ( '' !== $message ) {
			add_settings_error( 'dpma_page_gating_rules', 'dpma_gating_nojs', $message, 'success' === $type ? 'success' : 'error' );
		}
		$this->carry_settings_errors( self::PAGE_GATING_NOTICE_SCREEN );

		wp_safe_redirect( $this->page_gating_url( $reopen_add_form && 'error' === $type ) );
		exit;
	}

	/**
	 * Output the gating edit/add modal markup.
	 */
	private function render_gating_modal( string $document_cpt, array $documents ): void {
		?>
		<div id="dpma-gating-modal" class="dpma-gating-modal dpma-admin-root" hidden role="dialog" aria-modal="true" aria-labelledby="dpma-gating-modal-title">
			<div class="dpma-gating-modal__overlay"></div>
			<div class="dpma-gating-modal__dialog">
				<div class="dpma-gating-modal__header">
					<h3 id="dpma-gating-modal-title"><?php esc_html_e( 'Add Gating Rule', 'dantian-policy-management' ); ?></h3>
					<?php /* no-js-exempt: control inside the gating dialog, which stays hidden and is opened only by the module. */ ?>
					<button type="button" class="dpma-gating-modal__close" aria-label="<?php esc_attr_e( 'Close', 'dantian-policy-management' ); ?>">&times;</button>
				</div>
				<div class="dpma-gating-modal__body">
					<div class="dpma-gating-modal__field">
						<label for="dpma-gating-m-type"><?php esc_html_e( 'Content Type', 'dantian-policy-management' ); ?></label>
						<?php /* no-js-exempt: control inside the gating dialog, which stays hidden and is opened only by the module. */ ?>
						<select id="dpma-gating-m-type">
							<option value="page"><?php esc_html_e( 'Page', 'dantian-policy-management' ); ?></option>
							<option value="<?php echo esc_attr( $document_cpt ); ?>"><?php esc_html_e( 'Document', 'dantian-policy-management' ); ?></option>
						</select>
					</div>
					<div class="dpma-gating-modal__field">
						<label for="dpma-gating-m-page"><?php esc_html_e( 'Page / Document', 'dantian-policy-management' ); ?></label>
						<?php // The list shows the first matches alphabetically; the search box reaches the rest, like the document picker below. ?>
						<?php /* no-js-exempt: control inside the gating dialog, which stays hidden and is opened only by the module. */ ?>
						<input type="search" id="dpma-gating-m-page-search" class="dpma-gating-modal__search" autocomplete="off" aria-describedby="dpma-gating-m-page-status" placeholder="<?php esc_attr_e( 'Search by title…', 'dantian-policy-management' ); ?>" aria-label="<?php esc_attr_e( 'Search pages and posts', 'dantian-policy-management' ); ?>">
						<?php /* no-js-exempt: control inside the gating dialog, which stays hidden and is opened only by the module. */ ?>
						<select id="dpma-gating-m-page">
							<option value="0"><?php esc_html_e( '— Loading… —', 'dantian-policy-management' ); ?></option>
						</select>
						<p id="dpma-gating-m-page-status" class="description dpma-gating-modal__status" role="status"></p>
						<?php /* no-js-exempt: control inside the gating dialog, which stays hidden and is opened only by the module. */ ?>
						<button type="button" class="button" id="dpma-gating-m-page-more" hidden><?php esc_html_e( 'Load more', 'dantian-policy-management' ); ?></button>
					</div>
					<div class="dpma-gating-modal__field">
						<label for="dpma-gating-m-docs"><?php esc_html_e( 'Required Document(s)', 'dantian-policy-management' ); ?></label>
						<?php // F05-09: the list below is the first 200 documents; the search box reaches the rest. ?>
						<?php /* no-js-exempt: control inside the gating dialog, which stays hidden and is opened only by the module. */ ?>
						<input type="search" id="dpma-gating-m-doc-search" class="dpma-gating-modal__search" autocomplete="off" aria-describedby="dpma-gating-m-doc-status" placeholder="<?php esc_attr_e( 'Search documents by title…', 'dantian-policy-management' ); ?>" aria-label="<?php esc_attr_e( 'Search documents', 'dantian-policy-management' ); ?>">
						<?php /* no-js-exempt: control inside the gating dialog, which stays hidden and is opened only by the module. */ ?>
						<select id="dpma-gating-m-docs" multiple="multiple" size="6">
							<?php foreach ( $documents as $doc ) : ?>
								<option value="<?php echo (int) $doc->ID; ?>"><?php echo esc_html( $this->gating_document_label( (int) $doc->ID ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Ctrl+click (Cmd+click on Mac) to select multiple documents. Documents you have selected stay selected while you search.', 'dantian-policy-management' ); ?></p>
						<p id="dpma-gating-m-doc-status" class="description dpma-gating-modal__status" role="status"></p>
						<?php /* no-js-exempt: control inside the gating dialog, which stays hidden and is opened only by the module. */ ?>
						<button type="button" class="button" id="dpma-gating-m-doc-more" hidden><?php esc_html_e( 'Load more documents', 'dantian-policy-management' ); ?></button>
					</div>
				</div>
				<div class="dpma-gating-modal__footer">
					<?php /* no-js-exempt: control inside the gating dialog, which stays hidden and is opened only by the module. */ ?>
					<button type="button" class="button" id="dpma-gating-modal-cancel"><?php esc_html_e( 'Cancel', 'dantian-policy-management' ); ?></button>
					<?php /* no-js-exempt: control inside the gating dialog, which stays hidden and is opened only by the module. */ ?>
					<button type="button" class="button button-primary" id="dpma-gating-modal-save"><?php esc_html_e( 'Add Rule', 'dantian-policy-management' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Document id → title map for the page-gating module's docMap.
	 *
	 * The page-gating module names a rule's documents with textContent, so the
	 * titles are plain text ({@see self::gating_document_label()}), keyed by id.
	 * Every listed document keeps its entry, so a rule's stored documents stay
	 * on it when it is edited and saved again. A deleted or trashed document
	 * cannot be listed, so it is added here for the same reason (F-2).
	 *
	 * @param array $documents Document posts (ID, post_title).
	 * @return array<int,string> Plain-text titles (or the neutral label) keyed by document id.
	 */
	private function gating_document_title_map( array $documents ): array {
		$doc_map = array();
		foreach ( $documents as $doc ) {
			$doc_map[ (int) $doc->ID ] = $this->gating_document_label( (int) $doc->ID );
		}

		foreach ( $this->gone_gating_documents() as $document_id ) {
			$doc_map[ $document_id ] = $this->gating_document_label( $document_id );
		}

		return $doc_map;
	}

	/**
	 * The deleted or trashed documents the stored rules still require (F-2).
	 *
	 * @return array<int,int> Document IDs, keyed by ID.
	 */
	private function gone_gating_documents(): array {
		if ( null === $this->gone_gating_documents ) {
			$this->gone_gating_documents = array();

			foreach ( Page_Gating::instance()->broken_rules() as $document_ids ) {
				foreach ( $document_ids as $document_id ) {
					$this->gone_gating_documents[ $document_id ] = $document_id;
				}
			}
		}

		return $this->gone_gating_documents;
	}

	/**
	 * The warning a rule row carries while it requires a deleted or trashed document.
	 *
	 * One string for the server-rendered row and for the row the page-gating module
	 * rebuilds after an edit, so the two say the same thing.
	 *
	 * @return string Plain text; escape at output.
	 */
	private function gone_rule_warning(): string {
		return __( 'This rule keeps the page blocked until you remove or replace the deleted document.', 'dantian-policy-management' );
	}

	/**
	 * F-S9-02 / D-2 — a gating document's name for the current user, as plain text.
	 *
	 * A document a stored rule requires is listed whatever the user may open,
	 * so editing the rule keeps it (F05-09); listing it keeps the ID, not the
	 * title. The title is shown only when the user could pick the document
	 * ({@see self::user_can_pick_gating_document()}, which already holds the
	 * view rule) and through the shared title filter
	 * ({@see Visibility::title_for_viewer()}); otherwise it is
	 * {@see Visibility::masked_title()}. Escape at output.
	 *
	 * F-2 — a deleted or trashed document a rule still requires is called what it
	 * is ({@see Visibility::deleted_title()}), whatever the pick rule says: the
	 * pick rule refuses it, and "Restricted" would tell the administrator who has
	 * to fix the rule the wrong thing.
	 *
	 * @param int $document_id Document ID.
	 * @return string
	 */
	private function gating_document_label( int $document_id ): string {
		$visibility = Visibility::instance();

		if ( isset( $this->gone_gating_documents()[ $document_id ] ) ) {
			return $visibility->deleted_title( $document_id );
		}

		return $this->user_can_pick_gating_document( $document_id )
			? $visibility->title_for_viewer( $document_id )
			: $visibility->masked_title( $document_id );
	}

	/**
	 * Print the JSON config island the page-gating module reads.
	 *
	 * @param string $option       Option name.
	 * @param string $document_cpt Document CPT slug.
	 * @param array  $documents    Documents the modal offers ({@see self::gating_picker_documents()}).
	 */
	private function print_page_gating_script( string $option, string $document_cpt, array $documents ): void {
		$doc_map = $this->gating_document_title_map( $documents );

		// Enqueue by id only — the graph is declared in
		// Plugin::register_script_modules() (audit 2026-08-12, JS-B-16).
		Plugin::enqueue_module( 'dpma-page-gating' );

		// Output config as inline JSON for the module
		$gating_config = array(
			'optionName' => $option,
			'docCpt'     => $document_cpt,
			'docMap'     => (object) $doc_map,
			'goneDocs'   => array_values( $this->gone_gating_documents() ),
			'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
			'nonce'      => wp_create_nonce( 'dpma_admin_nonce' ),
			'i18n'       => array(
				'emptyRow'          => __( 'No gating rules configured yet.', 'dantian-policy-management' ),
				'goneRuleWarning'   => $this->gone_rule_warning(),
				'document'          => __( 'Document', 'dantian-policy-management' ),
				'page'              => __( 'Page', 'dantian-policy-management' ),
				'loading'           => __( '— Loading… —', 'dantian-policy-management' ),
				'select'            => __( '— Select —', 'dantian-policy-management' ),
				'confirmDelete'     => __( 'Delete this gating rule?', 'dantian-policy-management' ),
				'selectPage'        => __( 'Please select a page or document.', 'dantian-policy-management' ),
				'selectDocument'    => __( 'Please select at least one required document.', 'dantian-policy-management' ),
				'edit'              => __( 'Edit', 'dantian-policy-management' ),
				'delete'            => __( 'Delete', 'dantian-policy-management' ),
				// Mirrors the server-rendered per-row accessible names above, so
				// the JS row renderer names rows identically (audit 2026-08-12,
				// JS-B-08) instead of leaving icon-only buttons unnamed.
				/* translators: %s: page or document title. */
				'editRuleFor'       => __( 'Edit gating rule for %s', 'dantian-policy-management' ),
				/* translators: %s: page or document title. */
				'deleteRuleFor'     => __( 'Delete gating rule for %s', 'dantian-policy-management' ),
				'addRule'           => __( 'Add Gating Rule', 'dantian-policy-management' ),
				'editRule'          => __( 'Edit Gating Rule', 'dantian-policy-management' ),
				'ruleDeleted'       => __( 'Gating rule removed. Click Save Changes to apply it.', 'dantian-policy-management' ),
				'ruleStaged'        => __( 'Gating rule added. Click Save Changes to apply it.', 'dantian-policy-management' ),
				// JS26-F3-05: an edit is staged, not saved, until the form is submitted.
				'ruleUpdatedStaged' => __( 'Gating rule updated. Click Save Changes to apply it.', 'dantian-policy-management' ),
				'cancel'            => __( 'Cancel', 'dantian-policy-management' ),
				// JS26-F3-01: the page/post list request failed.
				'loadPagesFailed'   => __( 'Could not load the list. Close this dialog and try again, or reload the page.', 'dantian-policy-management' ),
				// F05-09: the document search inside the modal.
				'docSearching'      => __( 'Searching documents…', 'dantian-policy-management' ),
				'docSearchNone'     => __( 'No documents match your search.', 'dantian-policy-management' ),
				'docSearchFailed'   => __( 'Could not search documents. Try again, or clear the search box.', 'dantian-policy-management' ),
				'docSearchCleared'  => __( 'Showing the first documents again.', 'dantian-policy-management' ),
				'docsShownPlural'   => Plural_Forms::table(
					'gatingDocsShown',
					static function ( int $count ): string {
						/* translators: {count} is replaced client-side with the number of matching documents listed so far; keep the token as written. */
						return _n( 'Showing {count} matching document.', 'Showing {count} matching documents.', $count, 'dantian-policy-management' );
					}
				),
				// The page / document search inside the modal.
				'pageSearching'     => __( 'Searching…', 'dantian-policy-management' ),
				'pageSearchNone'    => __( 'Nothing matches your search.', 'dantian-policy-management' ),
				'pageSearchFailed'  => __( 'Could not search. Try again, or clear the search box.', 'dantian-policy-management' ),
				'pagesShownPlural'  => Plural_Forms::table(
					'gatingPagesShown',
					static function ( int $count ): string {
						/* translators: {count} is replaced client-side with the number of matches listed so far; keep the token as written. */
						return _n( 'Showing {count} match.', 'Showing {count} matches.', $count, 'dantian-policy-management' );
					}
				),
				'unsavedChanges'    => __( 'You have unsaved gating rule changes. Click “Save Changes” below to apply them — they are not active until you do.', 'dantian-policy-management' ),
			),
		);

		Json_Island::defer( 'dpma-page-gating-config', $gating_config );
		// F4-12 — the dpma-admin-settings enqueue that stood here is gone.
		// Its own comment called it "a no-op", which was true and is exactly
		// the problem: a second enqueue path whose correctness depended on
		// another one happening to have run first. Plugin::enqueue_admin_assets()
		// owns the handle on admin_enqueue_scripts, and dpma-page-gating is in
		// its condition.
	}

	/**
	 * Whether the current user may pick a document as a gating requirement.
	 *
	 * The same rule as the FAQ source picker (F24-04): a user who can edit the
	 * document may; otherwise they must be able to read it AND pass the plugin's
	 * audience/confidentiality gate. A title in a result list discloses that the
	 * document exists, so a delegated settings manager is only offered what they
	 * could open.
	 *
	 * @param int $document_id Candidate document ID.
	 * @return bool
	 */
	private function user_can_pick_gating_document( int $document_id ): bool {
		if ( $document_id <= 0 ) {
			return false;
		}

		if ( current_user_can( 'edit_post', $document_id ) ) {
			return true;
		}

		return current_user_can( 'read_post', $document_id ) && Visibility::instance()->user_can_view( $document_id );
	}

	/**
	 * Load the audience-gate meta for the documents the picker is about to name.
	 *
	 * Two readers ask the audience predicate about a document, and both reach the
	 * three keys of {@see Visibility::prime_gate_meta()}: the pick rule
	 * ({@see self::user_can_pick_gating_document()}) for a user who may not edit it,
	 * and the title gate ({@see Visibility::title_for_viewer()}, through
	 * {@see self::gating_document_label()}) for every listed document, editable or
	 * not, because the gate's exemption is the audience bypass, not `edit_post`. So
	 * every document is primed in one narrow read, except for a user who bypasses
	 * the audience gate ({@see Visibility::current_user_bypasses_audience()}, the
	 * test the title gate makes first), who is never asked about meta. The picker
	 * queries leave core's all-keys post-meta cache off (F-S22-01).
	 *
	 * @param array<int|string,mixed> $posts Candidate document posts (objects with an ID).
	 * @return void
	 */
	private function prime_gating_gate_meta( array $posts ): void {
		$ids = array();
		foreach ( $posts as $post ) {
			$id = is_object( $post ) ? (int) ( $post->ID ?? 0 ) : 0;
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}

		$this->prime_gating_gate_meta_for_ids( $ids );
	}

	/**
	 * {@see self::prime_gating_gate_meta()} for document IDs.
	 *
	 * @param int[] $ids Document IDs the title gate or the pick rule will be asked about.
	 * @return void
	 */
	private function prime_gating_gate_meta_for_ids( array $ids ): void {
		if ( array() === $ids || Visibility::current_user_bypasses_audience() ) {
			return;
		}

		Visibility::instance()->prime_gate_meta( $ids );
	}

	/**
	 * One page of the published documents this user may pick whose title matches `$term`.
	 *
	 * @param string $term  Search text; '' lists documents alphabetically.
	 * @param int    $paged 1-based page (ignored when `$after` is set).
	 * @param int    $after ID of the last document already read; the page starts after it. 0 starts at the top.
	 * @return array{posts:array<int,mixed>,pages:int,after:int} The page's posts, the page count and the ID to continue after (0 when nothing remains).
	 */
	protected function query_gating_documents( string $term, int $paged, int $after = 0 ): array {
		return $this->query_gating_posts( Content_Keys::document(), $term, $paged, $after );
	}

	/**
	 * One page of published posts of `$post_type` whose title matches `$term`.
	 *
	 * F-S8-01 — the search matches titles only (`search_columns`, WP 6.2). The
	 * pickers search by title, and a body match answered "does any page or
	 * document I cannot open contain this word?" through the result count.
	 *
	 * Documents are listed through {@see self::query_pickable_gating_documents()},
	 * so the page count is taken from the documents this user may pick, never
	 * from the unfiltered query: a count of matches the user cannot see is a
	 * yes/no answer about them.
	 *
	 * With `$after` set the list continues by keyset: the rows after that post in
	 * (title, ID) order, one more than a page so the next page's existence is known
	 * without a count. Otherwise the page is addressed by number, and the ID to
	 * continue after comes back for the "load more" that follows.
	 *
	 * @param string $post_type Post type slug (the caller has checked it against the picker's allowlist).
	 * @param string $term      Search text; '' lists posts alphabetically.
	 * @param int    $paged     1-based page (ignored when `$after` is set).
	 * @param int    $after     ID of the last post already read; the page starts after it. 0 starts at the top.
	 * @return array{posts:array<int,mixed>,pages:int,after:int} The page's posts, the page count and the ID to continue after (0 when nothing remains).
	 */
	protected function query_gating_posts( string $post_type, string $term, int $paged, int $after = 0 ): array {
		if ( Content_Keys::document() === $post_type ) {
			return $this->query_pickable_gating_documents( $post_type, $term, $paged, $after );
		}

		$per_page = 20;

		if ( $after > 0 ) {
			$rows  = $this->query_gating_candidates( $post_type, $term, $after, $per_page + 1 );
			$more  = count( $rows ) > $per_page;
			$posts = array_slice( $rows, 0, $per_page );

			return array(
				'posts' => $posts,
				'pages' => $more ? 2 : 1,
				'after' => $more ? $this->gating_last_id( $posts ) : 0,
			);
		}

		$query = new \WP_Query(
			array(
				'post_type'              => $post_type,
				'post_status'            => 'publish',
				's'                      => $term,
				'search_columns'         => array( 'post_title' ),
				// The ID tie-break makes the order total, so a continuation by (title, ID) lines up with it.
				'orderby'                => array(
					'title' => 'ASC',
					'ID'    => 'ASC',
				),
				'posts_per_page'         => $per_page,
				'paged'                  => $paged,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$pages = (int) $query->max_num_pages;

		return array(
			'posts' => $query->posts,
			'pages' => $pages,
			'after' => $paged < $pages ? $this->gating_last_id( $query->posts ) : 0,
		);
	}

	/**
	 * The ID of the last post in a list, 0 when there is none.
	 *
	 * @param array<int,mixed> $posts Posts, in order.
	 * @return int
	 */
	private function gating_last_id( array $posts ): int {
		$last = end( $posts );
		return $last instanceof \WP_Post ? (int) $last->ID : 0;
	}

	/**
	 * One page of the published documents this user may pick, counted after the check.
	 *
	 * The pick rule ({@see self::user_can_pick_gating_document()}) admits a
	 * document the user can edit even when the audience gate would hide it, so
	 * it cannot be expressed as the query's visibility clause. Candidates are
	 * read in title order a batch at a time and checked one by one until the
	 * requested page and one item beyond it are known, so the answer never
	 * reflects a document the user may not pick. Each query reads one batch, and
	 * what is kept grows with the requested page, not with the number of
	 * documents.
	 *
	 * The scan also stops after {@see self::GATING_SEARCH_MAX_SCANNED} candidates
	 * (F-S9-03), so a user who may pick few documents cannot make one request
	 * read the whole library. It reports where it stopped (`after`), and the next
	 * request continues from there by keyset (F-S20-01): "load more" costs the
	 * same at any depth, and a document past the budget is reachable.
	 *
	 * `after` is the last document of this page when more pickable documents
	 * exist, or the last candidate read when the budget stopped the scan; 0 once
	 * the candidates run out. A request that names a page by number instead of a
	 * cursor still works: it reads from the top and skips the earlier pages' items.
	 *
	 * `pages` is exact once the candidates run out for a page addressed by number.
	 * While more pickable documents exist past this page, or candidates remain
	 * unread because the budget stopped the scan, it is `$paged + 1`, a lower bound
	 * that keeps `has_more` true without counting the rest.
	 *
	 * @param string $post_type Document post type.
	 * @param string $term      Search text; '' lists documents alphabetically.
	 * @param int    $paged     1-based page (ignored when `$after` is set).
	 * @param int    $after     ID of the last candidate already read; the scan starts after it. 0 starts at the top.
	 * @return array{posts:array<int,mixed>,pages:int,after:int} The page's posts, the page count and the ID to continue after.
	 */
	protected function query_pickable_gating_documents( string $post_type, string $term, int $paged, int $after = 0 ): array {
		$per_page = 20;
		$batch    = 100;
		$resumed  = $after > 0;
		$skip     = $resumed ? 0 : ( $paged - 1 ) * $per_page;
		$wanted   = $skip + $per_page + 1;
		$pickable = array();
		$read     = 0;
		$anchor   = $after;
		$page_end = 0;

		do {
			$candidates = $this->query_gating_candidates( $post_type, $term, $anchor, $batch );
			$exhausted  = count( $candidates ) < $batch;
			$this->prime_gating_gate_meta( $candidates );
			foreach ( $candidates as $candidate ) {
				if ( $candidate instanceof \WP_Post && $this->user_can_pick_gating_document( (int) $candidate->ID ) ) {
					$pickable[] = $candidate;
					if ( count( $pickable ) === $skip + $per_page ) {
						$page_end = (int) $candidate->ID;
					}
					if ( count( $pickable ) >= $wanted ) {
						break 2;
					}
				}
			}
			$anchor = $this->gating_last_id( $candidates );
			$read  += $batch;
		} while ( ! $exhausted && $anchor > 0 && $read < self::GATING_SEARCH_MAX_SCANNED );

		$found     = count( $pickable );
		$more      = $found >= $wanted;
		$truncated = ! $more && ! $exhausted;

		if ( $more ) {
			$pages = $paged + 1;
			$next  = $page_end;
		} elseif ( $truncated ) {
			$pages = $paged + 1;
			$next  = $anchor;
		} else {
			$pages = $resumed ? $paged : (int) ceil( $found / $per_page );
			$next  = 0;
		}

		return array(
			'posts' => array_slice( $pickable, $skip, $per_page ),
			'pages' => $pages,
			'after' => $next,
		);
	}

	/**
	 * A batch of published posts of `$post_type` whose title matches `$term`, in (title, ID) order, after one post.
	 *
	 * A keyset read, not an OFFSET: the database starts at the anchor post's
	 * (title, ID) position, so a batch costs the same however far down the list it is.
	 * The anchor's title is read in the query itself, so the position is never
	 * carried by the client; a deleted anchor ends the list. The ID tie-break gives a
	 * total order.
	 *
	 * @param string $post_type Post type slug.
	 * @param string $term      Search text; '' matches every title.
	 * @param int    $after     ID of the post to start after; 0 starts at the top.
	 * @param int    $limit     Rows to return.
	 * @return array<int,mixed> The batch's posts.
	 */
	protected function query_gating_candidates( string $post_type, string $term, int $after, int $limit ): array {
		$keyset = null;
		if ( $after > 0 ) {
			$keyset = static function ( $where ) use ( $after ): string {
				global $wpdb;
				// Read-only: the table name and the placeholders of one WHERE fragment. This trait
				// writes no rows itself (its settings writes go through update_option()).
				return (string) $where . $wpdb->prepare( ' AND ( %i.post_title, %i.ID ) > ( SELECT after_post.post_title, after_post.ID FROM %i AS after_post WHERE after_post.ID = %d )', $wpdb->posts, $wpdb->posts, $wpdb->posts, $after );
			};
			add_filter( 'posts_where', $keyset );
		}

		try {
			$query = new \WP_Query(
				array(
					'post_type'              => $post_type,
					'post_status'            => 'publish',
					's'                      => $term,
					'search_columns'         => array( 'post_title' ),
					'orderby'                => array(
						'title' => 'ASC',
						'ID'    => 'ASC',
					),
					'posts_per_page'         => $limit,
					'no_found_rows'          => true,
					'ignore_sticky_posts'    => true,
					// The pick rule reads three gate keys, primed per batch by the caller
					// for the posts that need them (F-S22-01).
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
		} finally {
			if ( null !== $keyset ) {
				remove_filter( 'posts_where', $keyset );
			}
		}

		return $query->posts;
	}

	/**
	 * The requested page of a gating picker search, held between 1 and the page limit.
	 *
	 * @return int 1-based page, at most {@see self::GATING_SEARCH_MAX_PAGED}.
	 */
	private function gating_search_page(): int {
		return min( self::GATING_SEARCH_MAX_PAGED, max( 1, Request::get_id( 'paged' ) ) );
	}

	/**
	 * The keyed material a gating search cursor is masked and signed with.
	 *
	 * Bound to the user, the post type and the search text, so a cursor is good
	 * only for the list it was issued for.
	 *
	 * @param string $post_type Post type being searched.
	 * @param string $term      Search text.
	 * @return string 32 raw bytes.
	 */
	private function gating_cursor_key( string $post_type, string $term ): string {
		return hash_hmac( 'sha256', get_current_user_id() . '|' . $post_type . '|' . $term, wp_salt( 'auth' ), true );
	}

	/**
	 * Encode the ID to continue after as an opaque cursor.
	 *
	 * The ID may name the last document a scan READ rather than one it listed, so
	 * it can be a document this user may not pick. The cursor therefore never
	 * carries it in the clear (it is masked with the user-bound key) and is signed,
	 * so a client cannot forge an ID to learn where a hidden title sorts.
	 *
	 * @param int    $after     Post ID to continue after; <= 0 means none.
	 * @param string $post_type Post type being searched.
	 * @param string $term      Search text.
	 * @return string 32 hex characters; '' when there is nothing to continue.
	 */
	private function gating_cursor_encode( int $after, string $post_type, string $term ): string {
		if ( $after <= 0 ) {
			return '';
		}

		$key  = $this->gating_cursor_key( $post_type, $term );
		$mask = unpack( 'J', substr( $key, 0, 8 ) );
		$body = bin2hex( pack( 'J', $after ^ (int) ( $mask[1] ?? 0 ) ) );

		return $body . substr( hash_hmac( 'sha256', $body, $key ), 0, 16 );
	}

	/**
	 * The ID a cursor continues after, 0 when the cursor is not one this user was issued for this list.
	 *
	 * @param string $cursor    The cursor from the request.
	 * @param string $post_type Post type being searched.
	 * @param string $term      Search text.
	 * @return int Post ID, or 0 when the cursor is malformed, altered or from another user, type or search.
	 */
	private function gating_cursor_decode( string $cursor, string $post_type, string $term ): int {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/', $cursor ) ) {
			return 0;
		}

		$key  = $this->gating_cursor_key( $post_type, $term );
		$body = substr( $cursor, 0, 16 );
		if ( ! hash_equals( substr( hash_hmac( 'sha256', $body, $key ), 0, 16 ), substr( $cursor, 16 ) ) ) {
			return 0;
		}

		$raw  = hex2bin( $body );
		$mask = unpack( 'J', substr( $key, 0, 8 ) );
		$id   = false === $raw ? false : unpack( 'J', $raw );

		return false === $id ? 0 : max( 0, (int) $id[1] ^ (int) ( $mask[1] ?? 0 ) );
	}

	/**
	 * Where a gating search request starts: after a cursor's post, or at a page number.
	 *
	 * A cursor wins over `paged`. A cursor this user was not issued for this list
	 * is refused rather than treated as "from the top", so a forged one learns nothing.
	 *
	 * @param string $post_type Post type being searched.
	 * @param string $term      Search text.
	 * @return array{after:int,paged:int} The ID to start after (0 for the top) and the page number.
	 */
	private function gating_search_start( string $post_type, string $term ): array {
		$cursor = Request::get_key( 'cursor' );
		if ( '' === $cursor ) {
			return array(
				'after' => 0,
				'paged' => $this->gating_search_page(),
			);
		}

		$after = $this->gating_cursor_decode( $cursor, $post_type, $term );
		if ( $after <= 0 ) {
			wp_send_json_error( __( 'Invalid cursor.', 'dantian-policy-management' ), 400 );
		}

		return array(
			'after' => $after,
			'paged' => 1,
		);
	}

	/**
	 * The `id` / `title` rows a gating picker answers with, for posts the caller
	 * has already held to the pick rule.
	 *
	 * The title is {@see Visibility::titles_for_viewer()}'s, the projection
	 * {@see self::gating_document_label()} uses for the same document: the
	 * `post_title` display filters, tags stripped, entities decoded, and the
	 * neutral label for a title the viewer may not see (D0067). A page is not
	 * gated, so it comes back as its plain title. The stored titles are passed
	 * as `$known_titles`, so a viewer the audience bypass covers reads no more
	 * post rows. Plain text: page-gating.js writes it with textContent.
	 *
	 * @param array<int,\WP_Post> $posts Posts to list, in display order.
	 * @return array<int,array{id:int,title:string}>
	 */
	private function gating_picker_items( array $posts ): array {
		$ids   = array();
		$known = array();
		foreach ( $posts as $post ) {
			$ids[]                    = (int) $post->ID;
			$known[ (int) $post->ID ] = (string) $post->post_title;
		}
		$titles = Visibility::instance()->titles_for_viewer( $ids, $known );

		$items = array();
		foreach ( $ids as $id ) {
			$items[] = array(
				'id'    => $id,
				'title' => $titles[ $id ] ?? '',
			);
		}
		return $items;
	}

	/**
	 * AJAX handler: search documents for the page-gating modal's requirement picker.
	 *
	 * The picker used to be a pre-rendered list of the first 200 documents, so a
	 * document past that could never be chosen for a NEW rule (F05-09). The modal
	 * now searches by title and pages through the matches.
	 *
	 * Nonce and capability are the same pair as the page/post list the modal
	 * already loads, plus the check the rule writers make: `dpma_page_gating_rules`
	 * is an administrator-only option, so a delegated settings manager who cannot
	 * change it is refused here too. Matches are published documents of the configured document
	 * type whose title matches, 20 per request, filtered through the FAQ-source
	 * picker's read-access rule ({@see self::user_can_pick_gating_document()}).
	 * The page and its count come from the documents that pass the rule
	 * ({@see self::query_pickable_gating_documents()}), and the rule is applied
	 * again here to each item before it is listed.
	 *
	 * Request (GET): `search` (optional title text), then either `cursor` (from the
	 * previous response; wins) or `paged` (1-based).
	 * Response data: `items` (`id`, `title`), `page`, `pages`, `has_more`, `cursor`
	 * (what to send to continue; '' when there is no more).
	 */
	public function ajax_search_gating_documents(): void {
		check_ajax_referer( 'dpma_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_settings' ) || ! $this->current_user_can_change_option( 'dpma_page_gating_rules' ) ) {
			wp_send_json_error( __( 'Unauthorized', 'dantian-policy-management' ), 403 );
		}

		$term  = Request::get_text( 'search' );
		$start = $this->gating_search_start( Content_Keys::document(), $term );
		$paged = $start['paged'];
		$found = $this->query_gating_documents( $term, $paged, $start['after'] );

		$pickable = array();
		foreach ( $found['posts'] as $document ) {
			if ( $document instanceof \WP_Post && $this->user_can_pick_gating_document( (int) $document->ID ) ) {
				$pickable[] = $document;
			}
		}
		$items = $this->gating_picker_items( $pickable );

		$pages    = min( $found['pages'], self::GATING_SEARCH_MAX_PAGED );
		$has_more = $paged < $pages;

		wp_send_json_success(
			array(
				'items'    => $items,
				'page'     => $paged,
				'pages'    => $pages,
				'has_more' => $has_more,
				'cursor'   => $has_more ? $this->gating_cursor_encode( $found['after'], Content_Keys::document(), $term ) : '',
			)
		);
	}

	/**
	 * AJAX handler: search the page / document list in the page-gating modal.
	 *
	 * The page select used to be filled by `dpma_get_posts_by_type`,
	 * which returned the first 200 published posts of the type and no more, so a
	 * site with more pages than that could not gate the later ones. The modal now
	 * searches by title and pages through the matches, the same way as the
	 * required-document picker ({@see self::ajax_search_gating_documents()}).
	 *
	 * Nonce and capability are the pair the page list carried; `post_type` is
	 * held to the two types the selector offers (F06-06). Matches are published
	 * posts whose title matches, 20 per request. Documents are filtered through
	 * the FAQ-source picker's read-access rule
	 * ({@see self::user_can_pick_gating_document()}) before they are paged and
	 * counted, as in the document search.
	 *
	 * Request (GET): `post_type` (`page` or the document type), `search`
	 * (optional title text), then either `cursor` (from the previous response;
	 * wins) or `paged` (1-based).
	 * Response data: `items` (`id`, `title`), `page`, `pages`, `has_more`, `cursor`
	 * (what to send to continue; '' when there is no more).
	 *
	 * @since 1.0.0
	 */
	public function ajax_search_gating_pages(): void {
		check_ajax_referer( 'dpma_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'dpma_manage_settings' ) ) {
			wp_send_json_error( __( 'Unauthorized', 'dantian-policy-management' ), 403 );
		}

		$document_cpt = Content_Keys::document();
		$post_type    = Request::get_key( 'post_type', array(), 'page' );

		if ( ! in_array( $post_type, array( 'page', $document_cpt ), true ) ) {
			wp_send_json_error( __( 'Invalid post type.', 'dantian-policy-management' ), 400 );
		}

		$term  = Request::get_text( 'search' );
		$start = $this->gating_search_start( $post_type, $term );
		$paged = $start['paged'];
		$found = $this->query_gating_posts( $post_type, $term, $paged, $start['after'] );

		$pickable = array();
		foreach ( $found['posts'] as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			if ( $post_type === $document_cpt && ! $this->user_can_pick_gating_document( (int) $post->ID ) ) {
				continue;
			}
			$pickable[] = $post;
		}
		$items = $this->gating_picker_items( $pickable );

		$pages    = min( $found['pages'], self::GATING_SEARCH_MAX_PAGED );
		$has_more = $paged < $pages;

		wp_send_json_success(
			array(
				'items'    => $items,
				'page'     => $paged,
				'pages'    => $pages,
				'has_more' => $has_more,
				'cursor'   => $has_more ? $this->gating_cursor_encode( $found['after'], $post_type, $term ) : '',
			)
		);
	}
} // end trait Settings_Page_Gating_Field_Trait
