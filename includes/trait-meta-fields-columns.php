<?php
/**
 * Meta Fields — Document list columns and admin filters
 *
 * Extracted from class-meta-fields.php (S5 god-class split).
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

trait Meta_Fields_Columns_Trait {

	/**
	 * How many tags the Documents list tag filter lists (F-S43-03); more are noted on screen.
	 */
	private const TAG_FILTER_LIMIT = 200;

	/**
	 * Add custom columns to the Documents admin list table.
	 *
	 * Adds Last Modified, Risk, Lifecycle, Acknowledgement Roles and Target
	 * Audience columns after the title.
	 *
	 * @param array $columns Existing columns.
	 * @return array Modified columns.
	 */
	public function add_document_columns( array $columns ): array {
		$new_columns = array();
		foreach ( $columns as $key => $label ) {
			$new_columns[ $key ] = $label;
			if ( $key === 'title' ) {
				$new_columns['dpma_last_modified']   = __( 'Last Modified', 'dantian-policy-management' );
				$new_columns['dpma_risk']            = __( 'Risk', 'dantian-policy-management' );
				// FREE-M8 — this is the document lifecycle (Active / Superseded / Archived), not the post status, so it is not called "Status".
				$new_columns['dpma_status']          = __( 'Lifecycle', 'dantian-policy-management' );
				$new_columns['dpma_ack_roles']       = __( 'Ack. Roles', 'dantian-policy-management' );
				$new_columns['dpma_target_audience'] = __( 'Target Audience', 'dantian-policy-management' );
			}
		}
		return $new_columns;
	}

	/**
	 * Render custom columns in the Documents admin list table.
	 *
	 * @param string $column  Column name.
	 * @param int    $post_id Post ID.
	 */
	public function render_document_columns( string $column, int $post_id ): void {
		if ( 'dpma_risk' === $column ) {
			$risk   = (string) get_post_meta( $post_id, 'dpma_risk_rating', true );
			$labels = array(
				'low'      => __( 'Low', 'dantian-policy-management' ),
				'medium'   => __( 'Medium', 'dantian-policy-management' ),
				'high'     => __( 'High', 'dantian-policy-management' ),
				'critical' => __( 'Critical', 'dantian-policy-management' ),
			);
			echo isset( $labels[ $risk ] ) ? esc_html( $labels[ $risk ] ) : '&mdash;';
			return;
		}

		if ( 'dpma_status' === $column ) {
			$status = (string) get_post_meta( $post_id, 'dpma_document_status', true );
			if ( 'superseded' === $status ) {
				$lifecycle = __( 'Superseded', 'dantian-policy-management' );
			} elseif ( 'archived' === $status ) {
				$lifecycle = __( 'Archived', 'dantian-policy-management' );
			} else {
				$lifecycle = __( 'Active', 'dantian-policy-management' );
			}

			// FREE-M8 — the lifecycle says nothing about whether the document is
			// published, so a draft, pending or scheduled one names its core state
			// instead of reading as plain "Active" (in force).
			$post_status = (string) get_post_status( $post_id );
			if ( '' !== $post_status && ! in_array( $post_status, array( 'publish', 'private' ), true ) ) {
				$state_object = get_post_status_object( $post_status );
				$state_label  = $state_object && isset( $state_object->label ) ? (string) $state_object->label : $post_status;
				printf(
					'<span class="description">%s</span>',
					esc_html(
						sprintf(
							/* translators: 1: document lifecycle (Active, Superseded or Archived), 2: core post status label (Draft, Pending, Scheduled). */
							__( '%1$s — not live (%2$s)', 'dantian-policy-management' ),
							$lifecycle,
							$state_label
						)
					)
				);
				return;
			}
			echo esc_html( $lifecycle );
			return;
		}

		if ( 'dpma_last_modified' === $column ) {
			$post = get_post( $post_id );
			// get_post_datetime() resolves the GMT column into a real
			// DateTimeImmutable, which removes both defects at once: the old
			// strtotime( $post->post_modified ) parsed a SITE-LOCAL string as
			// though it were UTC, and date_i18n() then applied the site offset
			// to that already-shifted value — two errors in the same direction.
			$modified_dt = $post ? get_post_datetime( $post, 'modified', 'gmt' ) : false;
			if ( $modified_dt ) {
				$modified = $modified_dt->getTimestamp();
				printf(
					'<span title="%s">%s<br><small>%s</small></span>',
					esc_attr( wp_date( 'Y-m-d H:i:s', $modified ) ),
					esc_html( wp_date( get_option( 'date_format' ), $modified ) ),
					esc_html( wp_date( get_option( 'time_format' ), $modified ) )
				);
			}
			return;
		}

		if ( 'dpma_ack_roles' === $column ) {
			$ack_required = get_post_meta( $post_id, 'dpma_ack_required', true );
			if ( ! $ack_required ) {
				echo '<span aria-label="' . esc_attr__( 'Not required', 'dantian-policy-management' ) . '">&mdash;</span>';
				return;
			}
			// F-S40-02 — read both audience inputs through the resolver, which also
			// normalises a legacy or imported row (F23-09: a scalar, or an array
			// with null / nested entries, must not fatal the list table). With
			// neither roles nor user lists nobody is targeted: it is not "All".
			$roles      = Audience::get_target_roles( $post_id );
			$list_count = count( Audience::get_target_user_lists( $post_id ) );
			if ( empty( $roles ) ) {
				if ( 0 === $list_count ) {
					printf( '<strong>%s</strong>', esc_html__( 'No one — no acknowledgement audience', 'dantian-policy-management' ) );
					return;
				}
				echo esc_html(
					sprintf(
						/* translators: %d: number of user lists targeted. */
						_n( 'User list only (%d)', 'User lists only (%d)', $list_count, 'dantian-policy-management' ),
						$list_count
					)
				);
				return;
			}
			$wp_roles = wp_roles()->get_names();
			$labels   = array_map(
				function ( string $slug ) use ( $wp_roles ): string {
					return isset( $wp_roles[ $slug ] )
						? translate_user_role( $wp_roles[ $slug ] )
						: ucfirst( $slug );
				},
				$roles
			);
			$text     = implode( ', ', $labels );
			if ( $list_count > 0 ) {
				$text = sprintf(
					/* translators: 1: comma-separated role names, 2: number of user lists, e.g. "2 user lists". */
					__( '%1$s + %2$s', 'dantian-policy-management' ),
					$text,
					sprintf(
						/* translators: %d: number of user lists targeted. */
						_n( '%d user list', '%d user lists', $list_count, 'dantian-policy-management' ),
						$list_count
					)
				);
			}
			echo esc_html( $text );
			return;
		}

		if ( 'dpma_target_audience' === $column ) {
			// F-S44-01 — read the record the gate reads (Audience_Store), not the
			// shadow row. A post with no stored state is hidden from everyone but
			// editors, which the shadow row cannot show.
			$stored = Audience_Store::read( $post_id );
			if ( 'missing' === $stored['state'] ) {
				printf( '<strong>%s</strong>', esc_html__( 'Editors only — audience could not be stored', 'dantian-policy-management' ) );
				return;
			}
			$audience = $stored['roles'];
			if ( empty( $audience ) ) {
				// OOS-V5a-3 (FREE-H3) — an empty Target Audience means different
				// things by level: "All" stated the opposite of the effect on a
				// Restricted or Confidential document, which only editors can open.
				$level = get_post_meta( $post_id, 'dpma_confidentiality', true );
				$level = is_string( $level ) ? $level : '';
				if ( 'public' === $level ) {
					esc_html_e( 'Everyone', 'dantian-policy-management' );
				} elseif ( Visibility::is_fail_closed_level( $level ) ) {
					printf( '<strong>%s</strong>', esc_html__( 'Editors only — no Target Audience', 'dantian-policy-management' ) );
				} else {
					esc_html_e( 'All signed-in users', 'dantian-policy-management' );
				}
				return;
			}
			$wp_roles = wp_roles()->get_names();
			$labels   = array_map(
				function ( string $slug ) use ( $wp_roles ): string {
					return isset( $wp_roles[ $slug ] )
						? translate_user_role( $wp_roles[ $slug ] )
						: ucfirst( $slug );
				},
				$audience
			);
			echo esc_html( implode( ', ', $labels ) );
			return;
		}
	}

	/**
	 * AND a WHERE fragment onto one query and no other.
	 *
	 * @param \WP_Query $query    The query the fragment belongs to.
	 * @param \Closure  $fragment Builds the fragment (a leading ` AND ...`) when the clause is assembled.
	 */
	private static function and_where_for_query( \WP_Query $query, \Closure $fragment ): void {
		add_filter(
			'posts_where',
			static function ( string $where, \WP_Query $q ) use ( $query, $fragment ): string {
				if ( $q !== $query ) {
					return $where;
				}

				return $where . $fragment();
			},
			10,
			2
		);
	}

	/**
	 * The JOIN that brings each document's risk rank into the severity sort.
	 *
	 * The join is a derived table with exactly one row per post that has a
	 * `dpma_risk_rating` row, so a document without a rating joins no rows and sorts
	 * last, and a document is listed once however many rating rows it carries (the key
	 * is single by registration only; `add_post_meta()` can store a second, and WP_Query
	 * adds no GROUP BY to undo the duplicate - RA-F-S1-06). Where a document does carry
	 * several, the most severe rating ranks it (MIN of the severity rank). A
	 * WP_Meta_Query EXISTS / NOT EXISTS clause used to supply this join, but core joins
	 * those forms on `post_id` alone with the key tested in WHERE, so every unrated
	 * document fanned out to all of its unrelated meta rows (F-S43-02). The alias is
	 * fixed, so it cannot collide with core's `mtN` aliases from the other dropdown
	 * filters.
	 *
	 * FIELD() returns 0 for "not found" (a blank or retired rating); NULLIF turns that
	 * into NULL so MIN() ignores it and {@see risk_sort_orderby()} ranks it unrated.
	 *
	 * @param string $postmeta_table The postmeta table name.
	 * @param string $posts_table    The posts table name.
	 * @return string LEFT JOIN fragment (leading space, no trailing space).
	 */
	private static function risk_sort_join( string $postmeta_table, string $posts_table ): string {
		global $wpdb;

		return ' ' . $wpdb->prepare(
			'LEFT JOIN ( SELECT post_id, MIN( NULLIF( FIELD( meta_value, %s, %s, %s, %s ), 0 ) ) AS risk_rank FROM %i WHERE meta_key = %s GROUP BY post_id ) AS dpma_risk ON ( dpma_risk.post_id = %i.ID )',
			'critical',
			'high',
			'medium',
			'low',
			$postmeta_table,
			'dpma_risk_rating',
			$posts_table
		);
	}

	/**
	 * The ORDER BY expression for the severity-ordered risk sort.
	 *
	 * Ranks by the severity rank {@see risk_sort_join()} computed with FIELD(), so the
	 * order is true severity, not alphabetical (critical, high, medium, low), and
	 * COALESCE ranks every unrated (or blank / retired-rated) document 5, after low.
	 * DESC is the exact reverse. The join already yields one row per post, so there is
	 * no aggregate here and no dependency on a GROUP BY.
	 *
	 * The direction is a keyword, not a bindable value, so it picks one of two literal strings.
	 *
	 * @param string $direction   'ASC' or 'DESC'.
	 * @param string $posts_table The posts table name.
	 * @return string ORDER BY expression (without the ORDER BY keyword).
	 */
	private static function risk_sort_orderby( string $direction, string $posts_table ): string {
		global $wpdb;

		if ( 'DESC' === strtoupper( $direction ) ) {
			return $wpdb->prepare( 'COALESCE( dpma_risk.risk_rank, 5 ) DESC, %i.post_title ASC', $posts_table );
		}

		return $wpdb->prepare( 'COALESCE( dpma_risk.risk_rank, 5 ) ASC, %i.post_title ASC', $posts_table );
	}

	/**
	 * Make the Last Modified column sortable.
	 *
	 * @param array $columns Sortable columns.
	 * @return array Modified sortable columns.
	 */
	public function sortable_document_columns( array $columns ): array {
		$columns['dpma_last_modified'] = array( 'modified', true );
		$columns['dpma_risk']          = 'dpma_risk';
		return $columns;
	}

	/**
	 * Default-hide secondary columns on the Documents admin list table.
	 *
	 * The list table ships with the core columns plus our own Last
	 * Modified/Risk/Lifecycle/Ack. Roles/Target Audience columns, several
	 * taxonomy columns (Type, Category, Tag, Regulatory Framework, and
	 * conditionally Ack Campaigns), and a Views column — around a dozen in
	 * total, which is cramped on first load. Author, Tags, and Ack
	 * Campaigns are useful but secondary to the plugin's core compliance
	 * workflow, and Last Modified repeats core's Date column, so they start
	 * hidden here; Screen Options still lets any
	 * admin re-enable them per-user.
	 *
	 * @param string[]   $hidden Column IDs hidden by default.
	 * @param \WP_Screen $screen Current screen.
	 * @return string[] Modified hidden-column list.
	 */
	public function default_hidden_document_columns( array $hidden, \WP_Screen $screen ): array {
		if ( 'edit-' . $this->document_cpt !== $screen->id ) {
			return $hidden;
		}

		$tag_taxonomy = Content_Keys::document_tag();

		return array_values(
			array_unique(
				array_merge(
					$hidden,
					array(
						'author',
						// FREE-L15 — a two-line cell that repeats core's Date column.
						'dpma_last_modified',
						'taxonomy-' . $tag_taxonomy,
						'taxonomy-' . Ack_Campaigns::TAXONOMY,
						// F-17 — with these secondary columns visible Title shrank to ~110px.
						'dpma_ack_roles',
						'dpma_target_audience',
						'dpma_view_count',
						'taxonomy-' . Content_Keys::document_category(),
						// Owner ruling 2026-11-08: secondary for most users; Screen Options shows it.
						'taxonomy-' . Content_Keys::regulatory_framework(),
					)
				)
			)
		);
	}

	/**
	 * Render filter dropdowns on the Documents admin list table.
	 *
	 * @param string $post_type Current post type.
	 * @param string $which     Top or bottom position.
	 */
	public function render_document_filters( string $post_type, string $which ): void {
		if ( $this->document_cpt !== $post_type || 'top' !== $which ) {
			return;
		}

		$wp_roles = wp_roles()->get_names();

		// Ack role, audience and tag are read first: they decide whether the
		// "More filters" disclosure below opens.
		$current_ack      = Request::get_text( 'dpma_filter_ack_role' );
		$current_audience = Request::get_text( 'dpma_filter_audience' );

		// WS6-B3 — Risk filter.
		$current_risk = Request::get_key( 'dpma_filter_risk' );
		echo '<label class="screen-reader-text" for="dpma_filter_risk">' . esc_html__( 'Filter by Risk Rating', 'dantian-policy-management' ) . '</label>';
		echo '<select name="dpma_filter_risk" id="dpma_filter_risk">';
		echo '<option value="">' . esc_html__( 'All Risk Ratings', 'dantian-policy-management' ) . '</option>';
		foreach ( array(
			'critical' => __( 'Critical', 'dantian-policy-management' ),
			'high'     => __( 'High', 'dantian-policy-management' ),
			'medium'   => __( 'Medium', 'dantian-policy-management' ),
			'low'      => __( 'Low', 'dantian-policy-management' ),
		) as $dpma_risk_value => $dpma_risk_label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $dpma_risk_value ), selected( $current_risk, $dpma_risk_value, false ), esc_html( $dpma_risk_label ) );
		}
		echo '</select>';

		// WS6-B3 — Lifecycle filter (find retired documents quickly).
		$current_status = Request::get_key( 'dpma_filter_status' );
		echo '<label class="screen-reader-text" for="dpma_filter_status">' . esc_html__( 'Filter by lifecycle', 'dantian-policy-management' ) . '</label>';
		echo '<select name="dpma_filter_status" id="dpma_filter_status">';
		echo '<option value="">' . esc_html__( 'All lifecycle states', 'dantian-policy-management' ) . '</option>';
		foreach ( array(
			'active'     => __( 'Active', 'dantian-policy-management' ),
			'superseded' => __( 'Superseded', 'dantian-policy-management' ),
			'archived'   => __( 'Archived', 'dantian-policy-management' ),
		) as $dpma_status_value => $dpma_status_label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $dpma_status_value ), selected( $current_status, $dpma_status_value, false ), esc_html( $dpma_status_label ) );
		}
		echo '</select>';

		// Document Type filter
		$type_tax = Content_Keys::document_type();
		if ( taxonomy_exists( $type_tax ) ) {
			$types        = get_terms(
				array(
					'taxonomy'   => $type_tax,
					'hide_empty' => false,
				)
			);
			$types        = is_wp_error( $types ) ? array() : $types;
			$current_type = Request::get_text( 'dpma_filter_type' );
			echo '<label class="screen-reader-text" for="dpma_filter_type">' . esc_html__( 'Filter by Document Type', 'dantian-policy-management' ) . '</label>';
			echo '<select name="dpma_filter_type" id="dpma_filter_type">';
			echo '<option value="">' . esc_html__( 'All Document Types', 'dantian-policy-management' ) . '</option>';
			// FREE-L12 (C3): the untyped bucket carries one label on every surface.
			echo '<option value="__none__"' . selected( $current_type, '__none__', false ) . '>' . esc_html( Content_Keys::untyped_label() ) . '</option>';
			foreach ( $types as $type ) {
				printf(
					'<option value="%s" %s>%s (%d)</option>',
					esc_attr( $type->slug ),
					selected( $current_type, $type->slug, false ),
					esc_html( $type->name ),
					(int) $type->count
				);
			}
			echo '</select>';
		}

		// Document Category filter
		$cat_tax = Content_Keys::document_category();
		if ( taxonomy_exists( $cat_tax ) ) {
			$categories  = get_terms(
				array(
					'taxonomy'   => $cat_tax,
					'hide_empty' => false,
				)
			);
			$categories  = is_wp_error( $categories ) ? array() : $categories;
			$current_cat = Request::get_text( 'dpma_filter_category' );
			echo '<label class="screen-reader-text" for="dpma_filter_category">' . esc_html__( 'Filter by Document Category', 'dantian-policy-management' ) . '</label>';
			echo '<select name="dpma_filter_category" id="dpma_filter_category">';
			echo '<option value="">' . esc_html__( 'All Categories', 'dantian-policy-management' ) . '</option>';
			echo '<option value="__none__"' . selected( $current_cat, '__none__', false ) . '>' . esc_html__( 'No Category', 'dantian-policy-management' ) . '</option>';
			foreach ( $categories as $cat ) {
				printf(
					'<option value="%s" %s>%s (%d)</option>',
					esc_attr( $cat->slug ),
					selected( $current_cat, $cat->slug, false ),
					esc_html( $cat->name ),
					(int) $cat->count
				);
			}
			echo '</select>';
		}

		// FREE-L15 — the three secondary filters sit in a native disclosure so the
		// row stays short; it is open whenever one of them is active, so an
		// active filter is never hidden. Names and ids are unchanged.
		$more_open = '' !== $current_ack || '' !== $current_audience || '' !== Request::get_text( 'dpma_filter_tag' );
		printf(
			'<details class="dpma-more-filters dpma-admin-root"%s><summary>%s</summary>',
			$more_open ? ' open' : '',
			esc_html__( 'More filters', 'dantian-policy-management' )
		);

		// Ack Roles filter
		echo '<label class="screen-reader-text" for="dpma_filter_ack_role">' . esc_html__( 'Filter by Acknowledgement Role', 'dantian-policy-management' ) . '</label>';
		echo '<select name="dpma_filter_ack_role" id="dpma_filter_ack_role">';
		echo '<option value="">' . esc_html__( 'All Ack. Roles', 'dantian-policy-management' ) . '</option>';
		echo '<option value="__none__"' . selected( $current_ack, '__none__', false ) . '>' . esc_html__( 'No Ack. Required', 'dantian-policy-management' ) . '</option>';
		foreach ( $wp_roles as $slug => $name ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $slug ),
				selected( $current_ack, $slug, false ),
				esc_html( translate_user_role( $name ) )
			);
		}
		echo '</select>';

		// Target Audience filter
		echo '<label class="screen-reader-text" for="dpma_filter_audience">' . esc_html__( 'Filter by Audience', 'dantian-policy-management' ) . '</label>';
		echo '<select name="dpma_filter_audience" id="dpma_filter_audience">';
		echo '<option value="">' . esc_html__( 'All Audiences', 'dantian-policy-management' ) . '</option>';
		// FREE-H3 — Restricted/Confidential documents with no Target Audience.
		printf(
			'<option value="%s" %s>%s</option>',
			esc_attr( Visibility::EDITORS_ONLY_FILTER ),
			selected( $current_audience, Visibility::EDITORS_ONLY_FILTER, false ),
			esc_html__( 'No Target Audience (administrators, auditors and editors only)', 'dantian-policy-management' )
		);
		foreach ( $wp_roles as $slug => $name ) {
			printf(
				'<option value="%s" %s>%s</option>',
				esc_attr( $slug ),
				selected( $current_audience, $slug, false ),
				esc_html( translate_user_role( $name ) )
			);
		}
		echo '</select>';

		// Document Tag filter
		$tag_tax = Content_Keys::document_tag();
		if ( taxonomy_exists( $tag_tax ) ) {
			$current_tag = Request::get_text( 'dpma_filter_tag' );
			list( $tags, $tags_truncated ) = self::tag_filter_terms( $tag_tax, $current_tag );
			echo '<label class="screen-reader-text" for="dpma_filter_tag">' . esc_html__( 'Filter by Document Tag', 'dantian-policy-management' ) . '</label>';
			echo '<select name="dpma_filter_tag" id="dpma_filter_tag">';
			echo '<option value="">' . esc_html__( 'All Tags', 'dantian-policy-management' ) . '</option>';
			echo '<option value="__none__"' . selected( $current_tag, '__none__', false ) . '>' . esc_html__( 'No Tag', 'dantian-policy-management' ) . '</option>';
			foreach ( $tags as $tag ) {
				printf(
					'<option value="%s" %s>%s (%d)</option>',
					esc_attr( $tag->slug ),
					selected( $current_tag, $tag->slug, false ),
					esc_html( $tag->name ),
					(int) $tag->count
				);
			}
			echo '</select>';
			if ( $tags_truncated ) {
				printf(
					' <span class="description">%s</span>',
					esc_html(
						sprintf(
							/* translators: %s: number of tags listed in the filter dropdown. */
							_n( 'Showing the %s most-used tag.', 'Showing the %s most-used tags.', self::TAG_FILTER_LIMIT, 'dantian-policy-management' ),
							number_format_i18n( self::TAG_FILTER_LIMIT )
						)
					)
				);
			}
		}

		echo '</details>';
	}

	/**
	 * The tags the Documents list filter offers: the most-used ones, bounded.
	 *
	 * Type and category are small, curated sets and are listed whole. Tags are an
	 * open-ended flat taxonomy, so an unbounded list grows with the library and every
	 * page load of the screen builds one `<option>` per tag. The dropdown lists the
	 * {@see TAG_FILTER_LIMIT} most-used tags (ties broken by the query), always
	 * includes the tag currently being filtered on even when it is outside that set,
	 * and reports when it truncated so the caller can say so. The listed tags are
	 * shown by name, as the unbounded list was. `number` is the limit plus one, so
	 * truncation is detected without a second COUNT query.
	 *
	 * @param string $taxonomy     Tag taxonomy.
	 * @param string $selected_slug Slug currently filtered on ('' or '__none__' for none).
	 * @return array{0:array<int,\WP_Term>,1:bool} The terms (by name) and whether more exist than are listed.
	 */
	private static function tag_filter_terms( string $taxonomy, string $selected_slug ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'number'     => self::TAG_FILTER_LIMIT + 1,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		$terms = is_wp_error( $terms ) ? array() : array_values( (array) $terms );

		$truncated = count( $terms ) > self::TAG_FILTER_LIMIT;
		if ( $truncated ) {
			$terms = array_slice( $terms, 0, self::TAG_FILTER_LIMIT );
		}

		// The selected tag must stay visible and selected even when it is rarely used.
		if ( $truncated && '' !== $selected_slug && '__none__' !== $selected_slug && ! in_array( $selected_slug, wp_list_pluck( $terms, 'slug' ), true ) ) {
			$selected = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'slug'       => $selected_slug,
					'number'     => 1,
				)
			);
			if ( ! is_wp_error( $selected ) ) {
				$terms = array_merge( $terms, array_values( (array) $selected ) );
			}
		}

		usort(
			$terms,
			static function ( $a, $b ): int {
				return strcasecmp( (string) $a->name, (string) $b->name );
			}
		);

		return array( $terms, $truncated );
	}

	/**
	 * Apply custom filter dropdowns to the Documents admin query.
	 *
	 * @param \WP_Query $query The current query.
	 */
	public function apply_document_filters( \WP_Query $query ): void {
		global $pagenow;

		if ( ! is_admin() || 'edit.php' !== $pagenow || ! $query->is_main_query() ) {
			return;
		}

		if ( ( $query->get( 'post_type' ) ?: '' ) !== $this->document_cpt ) {
			return;
		}

		$meta_query = $query->get( 'meta_query' ) ?: array();

		// D-8 — the role lists are terms, so a role filter is a tax_query on the
		// store's taxonomy.
		$role_clauses = array();

		// Ack Roles filter
		$ack_role = Request::get_text( 'dpma_filter_ack_role' );
		if ( '__none__' === $ack_role ) {
			// "No acknowledgement" is a missing row or an empty / '0' one. An OR
			// meta_query joins postmeta unkeyed and multiplies a post per meta row,
			// so it is one correlated NOT EXISTS on this query's WHERE instead.
			self::and_where_for_query(
				$query,
				static function () {
					global $wpdb;

					return $wpdb->prepare(
						' AND NOT EXISTS ( SELECT 1 FROM %i AS dpma_ack WHERE dpma_ack.post_id = %i.ID AND dpma_ack.meta_key = %s AND dpma_ack.meta_value NOT IN ( %s, %s ) )',
						$wpdb->postmeta,
						$wpdb->posts,
						'dpma_ack_required',
						'',
						'0'
					);
				}
			);
		} elseif ( ! empty( $ack_role ) ) {
			$meta_query[] = array(
				'key'     => 'dpma_ack_required',
				'value'   => '1',
				'compare' => '=',
			);
			$role_clauses[] = Ack_Role_Store::role_clause( $ack_role );
		}

		// Target Audience filter
		$audience = Request::get_text( 'dpma_filter_audience' );
		if ( Visibility::EDITORS_ONLY_FILTER === $audience ) {
			$clauses      = Visibility::editors_only_clauses();
			$meta_query   = array_merge( $meta_query, $clauses['meta_query'] );
			$role_clauses = array_merge( $role_clauses, $clauses['tax_query'] );
		} elseif ( ! empty( $audience ) ) {
			$role_clauses[] = Audience_Store::role_clause( $audience );
		}

		// WS6-B3 — Risk filter.
		$risk_filter = Request::get_key( 'dpma_filter_risk' );
		if ( '' !== $risk_filter ) {
			$meta_query[] = array(
				'key'     => 'dpma_risk_rating',
				'value'   => $risk_filter,
				'compare' => '=',
			);
		}

		// WS6-B3 — Status filter ('active' matches missing/empty status too).
		$status_filter = Request::get_key( 'dpma_filter_status' );
		if ( 'active' === $status_filter ) {
			// The same NOT EXISTS the front-end status gate runs, on this query only.
			self::and_where_for_query(
				$query,
				static function () {
					global $wpdb;

					return ' AND ' . Document_Status::not_inactive_where( $wpdb->posts );
				}
			);
		} elseif ( in_array( $status_filter, Document_Status::INACTIVE_STATUSES, true ) ) {
			$meta_query[] = array(
				'key'     => 'dpma_document_status',
				'value'   => $status_filter,
				'compare' => '=',
			);
		}

		// WS6-B3 — severity-ordered risk sort. Alphabetical meta sorting would
		// order critical/high/low/medium; FIELD() gives true severity order, and a
		// LEFT JOIN on the one rating row keeps unrated documents in the list.
		if ( 'dpma_risk' === $query->get( 'orderby' ) ) {
			$dpma_order = ( 'DESC' === strtoupper( (string) $query->get( 'order' ) ) ) ? 'DESC' : 'ASC';

			add_filter(
				'posts_join',
				static function ( string $join, \WP_Query $q ) use ( $query ): string {
					if ( $q !== $query ) {
						return $join;
					}
					global $wpdb;

					return $join . self::risk_sort_join( $wpdb->postmeta, $wpdb->posts );
				},
				10,
				2
			);
			add_filter(
				'posts_orderby',
				static function ( string $orderby, \WP_Query $q ) use ( $query, $dpma_order ): string {
					if ( $q !== $query ) {
						return $orderby;
					}
					global $wpdb;

					return self::risk_sort_orderby( $dpma_order, $wpdb->posts );
				},
				10,
				2
			);
		}

		if ( ! empty( $meta_query ) ) {
			$meta_query['relation'] = 'AND';
			$query->set( 'meta_query', $meta_query );
		}

		// Taxonomy filters (Type, Category, Tag) — all use custom dpma_filter_* params.
		$tax_query    = array_merge( $query->get( 'tax_query' ) ?: array(), $role_clauses );
		$type_tax     = Content_Keys::document_type();
		$category_tax = Content_Keys::document_category();

		$taxonomy_filters = array(
			'dpma_filter_type'     => $type_tax,
			'dpma_filter_category' => $category_tax,
		);

		foreach ( $taxonomy_filters as $param => $taxonomy ) {
			$value = Request::get_text( $param );
			if ( empty( $value ) || ! taxonomy_exists( $taxonomy ) ) {
				continue;
			}
			if ( '__none__' === $value ) {
				// "Has no term" is the NOT EXISTS operator; enumerating every term
				// ID into a NOT IN list costs a full term scan and a growing IN list.
				$tax_query[] = array(
					'taxonomy' => $taxonomy,
					'operator' => 'NOT EXISTS',
				);
			} else {
				$tax_query[] = array(
					'taxonomy' => $taxonomy,
					'field'    => 'slug',
					'terms'    => $value,
				);
			}
		}

		// Tag filter — custom dropdown (WP doesn't auto-generate for non-hierarchical)
		$tag_tax    = Content_Keys::document_tag();
		$tag_filter = Request::get_text( 'dpma_filter_tag' );
		if ( ! empty( $tag_filter ) && taxonomy_exists( $tag_tax ) ) {
			if ( '__none__' === $tag_filter ) {
				// "Has no term" is the NOT EXISTS operator; enumerating every term
				// ID into a NOT IN list costs a full term scan and a growing IN list.
				$tax_query[] = array(
					'taxonomy' => $tag_tax,
					'operator' => 'NOT EXISTS',
				);
			} else {
				$tax_query[] = array(
					'taxonomy' => $tag_tax,
					'field'    => 'slug',
					'terms'    => $tag_filter,
				);
			}
		}

		if ( ! empty( $tax_query ) ) {
			$query->set( 'tax_query', $tax_query );
		}
	}

	/**
	 * Disable the default "Filter by date" (Months) dropdown on the Documents list.
	 *
	 * @param bool   $disable  Whether to disable.
	 * @param string $post_type Current post type.
	 * @return bool
	 */
	public function disable_date_filter( bool $disable, string $post_type ): bool {
		if ( $this->document_cpt === $post_type ) {
			return true;
		}
		return $disable;
	}
}
