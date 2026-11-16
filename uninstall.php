<?php
/**
 * Plugin uninstall handler (Dantian Policy Management & Acknowledgements).
 *
 * @package Dpma
 */

// WP_UNINSTALL_PLUGIN is the guard WordPress defines for this file
// specifically, and is the stricter of the two: it proves we are inside a
// genuine uninstall rather than merely inside WordPress. The ABSPATH guard
// below is redundant at runtime (ABSPATH is always defined by the time this
// runs) and is present because the pre-commit direct-file-access scanner
// looks for it by name — TI-PRECOMMIT-ABSPATH-UNINSTALL-GUARD.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

defined( 'ABSPATH' ) || exit;

/*
 * Runs only when the user clicks "Delete" on the plugin in wp-admin → Plugins
 * (i.e. WP_UNINSTALL_PLUGIN is defined). Deactivation does NOT trigger this
 * file.
 *
 * Default behaviour: remove the plugin code plus the temporary background-job
 * working data (the async job rows and the jobs/ work folder, under uploads or
 * outside the web root — STEP 0 below always does this). Everything else is
 * PRESERVED: tables, capabilities, the Policy Auditor role, options, content,
 * and taxonomy terms, unless an admin has explicitly enabled an opt-in toggle
 * under Policy Management → Settings → System Configuration → Uninstall
 * Behaviour.
 *
 * Opt-in toggles (each defaults to false):
 *   - dpma_uninstall_remove_data
 *       Delete the plugin's data: every Document and FAQ post (and post meta +
 *       term relationships), the taxonomy terms, the plugin's user meta and the
 *       option stores that name people, and DROP the plugin-owned custom tables
 *       (every `table` store in Privacy_Registry::STORES). Destroys the ack
 *       evidence trail. Attachments preserved. No other table is touched.
 *   - dpma_uninstall_remove_config
 *       Delete the options and transients the plugin declares (Owned_Options),
 *       its scheduled cron events, the Policy Auditor role, and the plugin
 *       capabilities on every WordPress role.
 *
 * No other flag arms deletion: the five granular flags these replaced
 * (`dpma_uninstall_remove_options`, `_content`, `_taxonomy_terms`, `_tables`
 * and `_caps_role`, O-7, F-S13-03) are never read, so a stored one cannot arm
 * deletion invisibly.
 *
 * WordPress does not allow plugins to prompt at delete time — the dialog
 * shown is WP's own "Are you sure?", not a plugin hook. The opt-in
 * checkboxes therefore live in Settings and are read here.
 *
 * Multisite (L-3): this script cleans up the CURRENT site only — it does not
 * iterate get_sites() + switch_to_blog(). Multisite network-activation is not
 * a supported deployment (see PLUGIN-SCOPE.md "Multisite support: Not
 * required"), and every destructive action here except the job working data
 * (STEP 0) is opt-in and off by default, so nothing else is orphaned unless an
 * admin explicitly enables cleanup. If
 * network activation is ever supported, wrap the cleanup body in a per-blog
 * loop before relying on it.
 */

global $wpdb;

// Every personal-data store is declared once, in Privacy_Registry::STORES, and
// the steps below loop it instead of carrying their own copies of the key and
// table lists (those copies drifted). The registry and the audience-list class
// are pure declarations; this file runs with no autoloader, so it loads them.
require_once __DIR__ . '/includes/class-privacy-registry.php';
require_once __DIR__ . '/includes/class-user-list.php';
// The capabilities the plugin owns, for the role clean-up (a pure declaration).
require_once __DIR__ . '/includes/class-capability-registry.php';
// E3: the post type and taxonomy keys resolve through the same leaf class the plugin uses (it calls only get_option() and sanitize_key()).
require_once __DIR__ . '/includes/class-content-keys.php';
// D-8: the role-term stores name their taxonomies; the file only declares classes.
require_once __DIR__ . '/includes/class-role-terms.php';

// Read all opt-in flags BEFORE we delete anything. If the options table is
// wiped first, we lose the flags and can't proceed deterministically.
// The Settings UI exposes two umbrella checkboxes (data / configuration); each
// step below follows the umbrella that includes it, and only that (O-7).
$dpma_remove_data   = (bool) get_option( 'dpma_uninstall_remove_data', false );
$dpma_remove_config = (bool) get_option( 'dpma_uninstall_remove_config', false );

$dpma_remove_options       = $dpma_remove_config;
$dpma_remove_content       = $dpma_remove_data;
$dpma_remove_terms         = $dpma_remove_data;
$dpma_remove_tables        = $dpma_remove_data;
$dpma_remove_caps_and_role = $dpma_remove_config;

// Read CPT and taxonomy keys from settings BEFORE we wipe options: they may have
// been remapped via the setup wizard or Settings. Content_Keys holds the one
// resolution rule (a stored non-empty string, else the dpma_-prefixed default).
$dpma_document_cpt             = \Dpma\Content_Keys::document();
$dpma_faq_cpt                  = \Dpma\Content_Keys::faq();
$dpma_document_type_tax        = \Dpma\Content_Keys::document_type();
$dpma_document_category_tax    = \Dpma\Content_Keys::document_category();
$dpma_document_tag_tax         = \Dpma\Content_Keys::document_tag();
$dpma_faq_category_tax         = \Dpma\Content_Keys::faq_category();
$dpma_regulatory_framework_tax = \Dpma\Content_Keys::regulatory_framework();

if ( ! function_exists( 'dpma_uninstall_outside_roots' ) ) {
	/**
	 * The plugin's folders outside the web root, proved from the stored record: the
	 * current one and any earlier one whose originals are still to be moved.
	 *
	 * The record is data, so a recursive delete follows a path only when the record
	 * names this site (a clone's record points at another site's folder), the folder
	 * carries the one name the plugin gives it, it is exactly where the record says
	 * (a symlink is left alone), and the filesystem is direct. This file loads no
	 * Private_Storage, so the option name and the folder name are repeated here.
	 *
	 * @return string[] Real paths; none when absent or unproved.
	 */
	function dpma_uninstall_outside_roots(): array {
		$record = get_option( 'dpma_private_root', array() );
		if ( ! is_array( $record ) || md5( ABSPATH ) !== ( $record['site'] ?? '' ) ) {
			return array();
		}

		$proved = array();
		foreach ( array_merge( array( $record['root'] ?? '' ), (array) ( $record['prior_root'] ?? array() ) ) as $root ) {
			if ( ! is_string( $root ) || 1 !== preg_match( '/^dantian-policy-management-private-[a-f0-9]{10}$/', basename( $root ) ) ) {
				continue;
			}
			$real = realpath( $root );
			if ( false === $real || wp_normalize_path( $real ) !== wp_normalize_path( $root ) ) {
				continue;
			}
			if ( ! function_exists( 'get_filesystem_method' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			if ( 'direct' === get_filesystem_method( array(), dirname( $real ) ) ) {
				$proved[] = $real;
			}
		}
		return $proved;
	}
}

if ( ! function_exists( 'dpma_uninstall_delete_contained' ) ) {
	/**
	 * Delete a folder, but only when every entry beneath it resolves inside it.
	 *
	 * @param WP_Filesystem_Base $fs  Filesystem.
	 * @param string             $dir Folder (a real path).
	 * @return void
	 */
	function dpma_uninstall_delete_contained( WP_Filesystem_Base $fs, string $dir ): void {
		if ( is_dir( $dir ) && dpma_uninstall_tree_is_contained( $fs, trailingslashit( $dir ), trailingslashit( wp_normalize_path( $dir ) ) ) ) {
			$fs->delete( $dir, true );
		}
	}
}

if ( ! function_exists( 'dpma_uninstall_type_is_foreign' ) ) {
	/**
	 * Whether a configured post type or taxonomy belongs to someone other than this plugin.
	 *
	 * The slug options say which type the plugin was told to use, not which it
	 * registered: CPT_Manager adopts a type that WordPress, the theme or another
	 * plugin registered first. Uninstall runs with this plugin deactivated, so a
	 * type that is registered now is not ours, and its posts or terms are never
	 * deleted. The exception is a same-process deactivate-and-uninstall (WP-CLI),
	 * where CPT_Manager is still loaded and says which types it registered itself.
	 *
	 * @param string $kind 'post_type' or 'taxonomy'.
	 * @param string $slug Configured key.
	 * @return bool True when the type is registered and this plugin did not register it.
	 */
	function dpma_uninstall_type_is_foreign( string $kind, string $slug ): bool {
		$registered = 'taxonomy' === $kind ? taxonomy_exists( $slug ) : post_type_exists( $slug );
		if ( ! $registered ) {
			return false;
		}

		return ! ( class_exists( '\\Dpma\\CPT_Manager', false ) && \Dpma\CPT_Manager::registered_by_plugin( $kind, $slug ) );
	}
}

if ( ! function_exists( 'dpma_uninstall_tree_is_contained' ) ) {
	/**
	 * Whether every entry under $dir resolves inside $root (depth-capped).
	 *
	 * @param WP_Filesystem_Base $fs    Filesystem instance.
	 * @param string             $dir   Directory, trailing slash.
	 * @param string             $root  Normalised realpath of the tree root, trailing slash.
	 * @param int                $depth Current depth.
	 * @return bool False — vetoing the delete — on anything unreadable, unresolvable or escaping.
	 */
	function dpma_uninstall_tree_is_contained( WP_Filesystem_Base $fs, string $dir, string $root, int $depth = 0 ): bool {
		if ( $depth > 10 ) {
			return false;
		}
		$entries = $fs->dirlist( $dir, true, false );
		if ( ! is_array( $entries ) ) {
			return false;
		}
		foreach ( $entries as $name => $entry ) {
			$real = realpath( $dir . $name );
			if ( false === $real || 0 !== strpos( trailingslashit( wp_normalize_path( $real ) ), $root ) ) {
				return false;
			}
			if ( 'd' === $entry['type'] && ! dpma_uninstall_tree_is_contained( $fs, trailingslashit( $dir . $name ), $root, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}
}

if ( ! function_exists( 'dpma_uninstall_delete_options_by_prefix' ) ) {
	/**
	 * Delete every option whose name starts with a prefix, one delete_option() per row.
	 *
	 * Core has no delete-by-prefix, but a raw `DELETE … LIKE` leaves a persistent
	 * object cache serving the removed rows (alloptions and the per-option keys),
	 * so a reinstall reads the old values back. The names are read directly and
	 * each goes through delete_option(), which removes the row and its cache
	 * entries together. The set is bounded: the plugin's own rows.
	 *
	 * A transient kept in an external object cache never reaches wp_options, so
	 * no query can find it; those expire on their own timeout.
	 *
	 * @param string $prefix Option-name prefix to remove.
	 * @return void
	 */
	function dpma_uninstall_delete_options_by_prefix( string $prefix ): void {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the names only; the rows are then removed through delete_option(), which keeps the object cache coherent.
		$names = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT option_name FROM %i WHERE option_name LIKE %s',
				$wpdb->options,
				$wpdb->esc_like( $prefix ) . '%'
			)
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( (array) $names as $row ) {
			delete_option( (string) $row->option_name );
		}
	}
}

if ( ! function_exists( 'dpma_uninstall_delete_transient_family' ) ) {
	/**
	 * Delete every transient and site transient whose name starts with a prefix,
	 * and their timeout rows.
	 *
	 * @param string $prefix Transient-name prefix (an Owned_Options::TRANSIENT_PREFIXES entry).
	 * @return void
	 */
	function dpma_uninstall_delete_transient_family( string $prefix ): void {
		foreach ( array( '_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_' ) as $dpma_row_prefix ) {
			dpma_uninstall_delete_options_by_prefix( $dpma_row_prefix . $prefix );
		}
	}
}

if ( ! function_exists( 'dpma_uninstall_delete_related_transients' ) ) {
	/**
	 * Delete the transients a store names in `related_keys` (PV-F-S58-02).
	 *
	 * `related_keys` is read by each uninstall step by its parent store's kind:
	 * an option store's are row prefixes, a post-meta store's are meta keys. The
	 * related keys of a table or a user-meta-prefix store are neither, and have
	 * no other reader: they are the transients that hold the same data (the
	 * acknowledgement overview cache, a quiz-attempt count). Only a key
	 * Owned_Options declares is removed: an exact transient name by name, a family by its prefix, so a
	 * look-alike (`dpma_overview_kpi_v1_x`) is not swept and a key that is not a
	 * transient is left to the step that owns it.
	 *
	 * @param array<int, string> $related_keys A store's related_keys.
	 * @return void
	 */
	function dpma_uninstall_delete_related_transients( array $related_keys ): void {
		require_once __DIR__ . '/includes/class-owned-options.php';

		foreach ( $related_keys as $dpma_related_key ) {
			$dpma_related_key = (string) $dpma_related_key;
			if ( in_array( $dpma_related_key, \Dpma\Owned_Options::TRANSIENTS, true ) ) {
				delete_transient( $dpma_related_key );
			} elseif ( in_array( $dpma_related_key, \Dpma\Owned_Options::TRANSIENT_PREFIXES, true ) ) {
				dpma_uninstall_delete_transient_family( $dpma_related_key );
			}
		}
	}
}

if ( ! function_exists( 'dpma_uninstall_term_taxonomy_ids_of' ) ) {
	/**
	 * The term_taxonomy ids a set of objects is related to (F-S49-02).
	 *
	 * Read before the objects are deleted: the relationship rows are removed with
	 * them, and a recount needs to know which terms they leave behind.
	 *
	 * @param array<int|string, mixed> $object_ids Post IDs.
	 * @return int[] term_taxonomy ids.
	 */
	function dpma_uninstall_term_taxonomy_ids_of( array $object_ids ): array {
		global $wpdb;

		$object_ids = array_values( array_filter( array_map( 'intval', $object_ids ) ) );
		if ( array() === $object_ids ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall-time read of the term relationships core cannot walk while the post type is unregistered; caching is irrelevant during uninstall.
		$tt_ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT term_taxonomy_id FROM %i WHERE object_id IN (' . implode( ', ', array_fill( 0, count( $object_ids ), '%d' ) ) . ')',
				array_merge( array( $wpdb->term_relationships ), $object_ids )
			)
		);

		return array_map( 'intval', $tt_ids );
	}
}

if ( ! function_exists( 'dpma_uninstall_taxonomy_rows' ) ) {
	/**
	 * The term_taxonomy rows of one taxonomy, read straight from the table (STEP 2).
	 *
	 * Core's get_terms() needs the taxonomy registered, and the plugin's are not while it
	 * is deactivated. STEP 2 reads the rows once, and again after wp_delete_term()
	 * when core could delete them, to remove what it left behind.
	 *
	 * @param string $taxonomy Taxonomy key.
	 * @return object[] Rows with term_taxonomy_id and term_id.
	 */
	function dpma_uninstall_taxonomy_rows( string $taxonomy ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall-time read of one taxonomy's term_taxonomy rows, which core cannot list while the taxonomy is unregistered; nothing is cached for a plugin that is being removed.
		return (array) $wpdb->get_results(
			$wpdb->prepare(
				'SELECT term_taxonomy_id, term_id FROM %i WHERE taxonomy = %s',
				$wpdb->term_taxonomy,
				$taxonomy
			)
		);
	}
}

if ( ! function_exists( 'dpma_uninstall_count_published_objects' ) ) {
	/**
	 * How many published posts a term_taxonomy row still relates (F-S49-02).
	 *
	 * What core's post-term count callback (_update_post_term_count()) counts,
	 * for a taxonomy that is not registered and so has no callback to ask. The
	 * ids are read first and counted in chunks, so no JOIN or list outgrows a
	 * query.
	 *
	 * @param int $tt_id term_taxonomy id.
	 * @return int
	 */
	function dpma_uninstall_count_published_objects( int $tt_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall-time read of the objects still related to a kept term; caching is irrelevant during uninstall.
		$related = (array) $wpdb->get_col(
			$wpdb->prepare( 'SELECT object_id FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_relationships, $tt_id )
		);
		$object_ids = array_map( 'intval', $related );

		$count = 0;
		foreach ( array_chunk( $object_ids, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall-time count of the published posts among a kept term's objects; caching is irrelevant during uninstall.
			$count += (int) $wpdb->get_var(
				$wpdb->prepare(
					'SELECT COUNT(*) FROM %i WHERE post_status = %s AND ID IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
					array_merge( array( $wpdb->posts, 'publish' ), $chunk )
				)
			);
		}

		return $count;
	}
}

if ( ! function_exists( 'dpma_uninstall_recount_terms' ) ) {
	/**
	 * Recount the terms that content removal left behind (F-S49-02).
	 *
	 * Core's wp_delete_post() decrements a term's count only for the taxonomies of
	 * a registered post type, and the plugin's types are not registered while it
	 * is deactivated; the direct relationship delete removes rows but never
	 * touches term_taxonomy.count. A term that survives (an adopted taxonomy such
	 * as core `category`, or the plugin's own when its terms are kept) therefore
	 * kept counting documents that no longer exist. Rows STEP 2 removed are gone
	 * from term_taxonomy and drop out here.
	 *
	 * A registered taxonomy is recounted by core, which applies the taxonomy's own
	 * count callback and clears the caches. An unregistered one has no taxonomy
	 * object for core to read, so its count is written directly and the cached
	 * term objects, which carry the count, are evicted.
	 *
	 * @param int[] $tt_ids term_taxonomy ids the deleted posts were related to.
	 * @return void
	 */
	function dpma_uninstall_recount_terms( array $tt_ids ): void {
		global $wpdb;

		foreach ( array_chunk( array_values( array_unique( array_map( 'intval', $tt_ids ) ) ), 100 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall-time read of which term rows survived; caching is irrelevant during uninstall.
			$rows = (array) $wpdb->get_results(
				$wpdb->prepare(
					'SELECT term_taxonomy_id, term_id, taxonomy FROM %i WHERE term_taxonomy_id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
					array_merge( array( $wpdb->term_taxonomy ), $chunk )
				)
			);

			$by_taxonomy = array();
			foreach ( $rows as $row ) {
				$by_taxonomy[ (string) $row->taxonomy ][ (int) $row->term_taxonomy_id ] = (int) $row->term_id;
			}

			foreach ( $by_taxonomy as $taxonomy => $term_ids_by_tt ) {
				if ( taxonomy_exists( $taxonomy ) ) {
					if ( function_exists( 'wp_update_term_count_now' ) ) {
						wp_update_term_count_now( array_keys( $term_ids_by_tt ), $taxonomy );
					}
					continue;
				}

				foreach ( $term_ids_by_tt as $tt_id => $term_id ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- Uninstall-time recount of a kept term of an unregistered taxonomy, which core's count callbacks cannot reach; the term cache is cleared below.
					$wpdb->update(
						$wpdb->term_taxonomy,
						array( 'count' => dpma_uninstall_count_published_objects( $tt_id ) ),
						array( 'term_taxonomy_id' => $tt_id ),
						array( '%d' ),
						array( '%d' )
					);
				}
				clean_term_cache( array_values( $term_ids_by_tt ), $taxonomy, false );
			}
		}
	}
}

/*
 * ─────────────────────────────────────────────────────────────────────────
 * STEP 0 — ALWAYS: background job working data (D-4).
 *
 * The async job pipeline's rows (dpma_job_{user}_{id}, and their lease and
 * cancel rows) and their work folders (jobs/, under uploads or in the folder
 * outside the web root) are temporary working data — a finished job is deleted
 * after 24 hours anyway — so they go on every uninstall, before and independent
 * of the opt-in blocks below. The folder outside the web root goes whole unless
 * it holds imported originals: those are durable and follow the Remove content
 * opt-in (STEP 1c), as they do under uploads. Multisite stays current-site only. Names come from
 * the registry's `async_jobs` / `async_job_files` stores, and the folder must
 * resolve to exactly where its name says and pass the containment check before
 * the recursive delete. A pending dpma_job_tick event is harmless once its row
 * is gone (it fires into no handler and is dropped); it is unscheduled with the
 * other Cron::SINGLE_EVENT_HOOKS when configuration removal is chosen (STEP 3).
 * ─────────────────────────────────────────────────────────────────────────
 */
foreach ( \Dpma\Privacy_Registry::STORES as $dpma_store ) {
	if ( 'always' !== $dpma_store['uninstall'] ) {
		continue;
	}
	if ( 'option_prefix' === $dpma_store['kind'] ) {
		dpma_uninstall_delete_options_by_prefix( (string) $dpma_store['key'] );
	} elseif ( 'upload_dir' === $dpma_store['kind'] && function_exists( 'wp_upload_dir' ) ) {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$dpma_uploads  = wp_upload_dir( null, false );
		$dpma_base     = ( is_array( $dpma_uploads ) && ! empty( $dpma_uploads['basedir'] ) ) ? realpath( $dpma_uploads['basedir'] ) : false;
		$dpma_dir_real = false === $dpma_base ? false : realpath( $dpma_base . DIRECTORY_SEPARATOR . (string) $dpma_store['key'] );
		if ( false !== $dpma_dir_real && wp_normalize_path( $dpma_dir_real ) === trailingslashit( wp_normalize_path( $dpma_base ) ) . (string) $dpma_store['key'] && WP_Filesystem() ) {
			global $wp_filesystem;
			$dpma_dir_root = trailingslashit( wp_normalize_path( $dpma_dir_real ) );
			if ( dpma_uninstall_tree_is_contained( $wp_filesystem, trailingslashit( $dpma_dir_real ), $dpma_dir_root ) ) {
				$wp_filesystem->delete( $dpma_dir_real, true );
			}
		}
	}
}

// Read now: STEP 3 may delete the record, and STEP 1c still needs it.
$dpma_outside_roots = dpma_uninstall_outside_roots();
if ( array() !== $dpma_outside_roots && function_exists( 'WP_Filesystem' ) && WP_Filesystem() ) {
	global $wp_filesystem;
	foreach ( $dpma_outside_roots as $dpma_outside_root ) {
		dpma_uninstall_delete_contained( $wp_filesystem, $dpma_outside_root . DIRECTORY_SEPARATOR . 'jobs' );
		dpma_uninstall_delete_contained( $wp_filesystem, $dpma_outside_root . DIRECTORY_SEPARATOR . 'import-tmp' );

		$dpma_originals = $wp_filesystem->dirlist( $dpma_outside_root . DIRECTORY_SEPARATOR . 'imports', true, false );
		$dpma_originals = is_array( $dpma_originals ) ? array_diff( array_keys( $dpma_originals ), array( '.htaccess', 'index.php', 'index.html', 'web.config' ) ) : array();
		if ( array() === $dpma_originals ) {
			dpma_uninstall_delete_contained( $wp_filesystem, $dpma_outside_root );
		}
	}
}

/*
 * ─────────────────────────────────────────────────────────────────────────
 * STEP 1 — OPT-IN: Remove plugin content.
 *
 * Done first so the post deletion can clean up term relationships before
 * the term deletion runs. Done before the options wipe so reading any
 * remaining option-driven slug overrides still works.
 *
 * Uses wp_delete_post( $id, true ) for full hard-delete (includes meta
 * and term relationships). Attachments are preserved — they may be
 * referenced by other content, and deleting them would surprise users.
 * Bounded paginated query keeps memory reasonable on large libraries.
 * ─────────────────────────────────────────────────────────────────────────
 */
$dpma_touched_tt_ids = array();
if ( $dpma_remove_content && function_exists( 'wp_delete_post' ) ) {
	// PRIV-25 — audience lists are plugin content too: they name people.
	$dpma_content_post_types = array( \Dpma\User_List::CPT );
	$dpma_candidate_cpts = array_unique(
		array_filter(
			array(
				$dpma_document_cpt,
				$dpma_faq_cpt,
			)
		)
	);
	foreach ( $dpma_candidate_cpts as $dpma_configured_cpt ) {
		// A slug that points at another registrant's type (core, a theme, another
		// plugin) is not plugin content — never delete its posts.
		if ( '' !== $dpma_configured_cpt && ! dpma_uninstall_type_is_foreign( 'post_type', $dpma_configured_cpt ) ) {
			$dpma_content_post_types[] = $dpma_configured_cpt;
		}
	}
	foreach ( $dpma_content_post_types as $dpma_cpt ) {
		$dpma_batch_size = 100;
		$dpma_last_id    = 0;
		do {
			// Keyset pagination (ID > last seen), not "the first 100 again": if a
			// third-party pre_delete_post filter short-circuits a delete, that post
			// stays and a re-select would return it forever. Moving past each ID
			// guarantees every pass makes progress.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- keyset-paged ID read (moves past each ID); removal goes through wp_delete_post().
			$dpma_post_ids = (array) $wpdb->get_col(
				$wpdb->prepare(
					'SELECT ID FROM %i WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT %d',
					$wpdb->posts,
					$dpma_cpt,
					$dpma_last_id,
					$dpma_batch_size
				)
			);
			// F-S49-02 — note the terms these posts sit in BEFORE they go: the
			// relationships leave with them, and a term that survives (a kept or
			// adopted taxonomy) needs its count redone after STEP 2.
			foreach ( dpma_uninstall_term_taxonomy_ids_of( $dpma_post_ids ) as $dpma_touched_id ) {
				$dpma_touched_tt_ids[ $dpma_touched_id ] = $dpma_touched_id;
			}
			foreach ( $dpma_post_ids as $dpma_post_id ) {
				$dpma_post_id = (int) $dpma_post_id;
				$dpma_last_id = $dpma_post_id;
				if ( wp_delete_post( $dpma_post_id, true ) ) {
					// wp_delete_post() only clears relationships for taxonomies that are
					// registered, and this plugin's are not while it is deactivated.
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Removes the deleted post's term relationships, which core skips for unregistered taxonomies; caching is irrelevant during uninstall.
					$wpdb->delete( $wpdb->term_relationships, array( 'object_id' => $dpma_post_id ), array( '%d' ) );
				}
			}
			$dpma_post_id_count = count( $dpma_post_ids );
		} while ( $dpma_post_id_count === $dpma_batch_size );
	}
}

/*
 * ─────────────────────────────────────────────────────────────────────────
 * STEP 1b — OPT-IN (rides on Remove content): per-user and per-post meta, and
 * the option stores that name people.
 *
 * User meta lives on user rows (wp_usermeta), NOT post meta, so STEP 1's
 * content-post deletion does not reach it (P-5). Every user-meta store the
 * registry marks for content removal is deleted for every user; a prefix
 * store (a key with a dynamic tail) is matched on its prefix.
 *
 * Post-meta stores mostly leave with the posts STEP 1 deletes, but not on an
 * adopted post type, whose posts STEP 1 keeps (F-S38-02). Every post-meta
 * store marked for content removal, with its related keys, is therefore
 * deleted from every post. The keys are the plugin's own, so this touches no
 * other registrant's meta, and it is a no-op where STEP 1 already removed the
 * posts. Runs after STEP 1 so plugin posts still leave through wp_delete_post().
 *
 * An option store marked for content removal holds user IDs (owner assignments,
 * the reminder ledger and queues, the scheduled reminder batches), so it goes
 * here through delete_option() rather than waiting for the configuration purge
 * in STEP 3 (OOS-PHP-28, OOS-F-UN-1), and the queued events it declares in
 * `events` are unscheduled with it.
 *
 * Kept change text (RA-PRIV-S1-04) is the exception to "delete the marker only":
 * it is a revision of the document, marked by Privacy_Registry::META_KEPT_REVIEW_TEXT,
 * and on an adopted type STEP 1 keeps the parent so the revision no longer leaves
 * with it. The marker is what identifies it, so the marked revisions are deleted
 * BEFORE the marker is removed. wp_delete_post_revision() refuses any post that
 * is not a revision, so the adopted post itself and core's own unmarked
 * revisions are never touched.
 * ─────────────────────────────────────────────────────────────────────────
 */
if ( $dpma_remove_content && function_exists( 'wp_delete_post_revision' ) ) {
	$dpma_batch_size = 100;
	$dpma_last_id    = 0;
	do {
		// Keyset pagination (post_id > last seen): a revision a third-party
		// pre_delete_post filter keeps, or an ID that is not a revision, is passed
		// over rather than selected again, so every pass makes progress.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the IDs carrying the plugin's marker; the revisions are removed through wp_delete_post_revision().
		$dpma_revision_ids = (array) $wpdb->get_col(
			$wpdb->prepare(
				'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s AND post_id > %d ORDER BY post_id ASC LIMIT %d',
				$wpdb->postmeta,
				\Dpma\Privacy_Registry::META_KEPT_REVIEW_TEXT,
				$dpma_last_id,
				$dpma_batch_size
			)
		);
		foreach ( $dpma_revision_ids as $dpma_revision_id ) {
			$dpma_last_id = (int) $dpma_revision_id;
			wp_delete_post_revision( $dpma_last_id );
		}
		$dpma_revision_id_count = count( $dpma_revision_ids );
	} while ( $dpma_revision_id_count === $dpma_batch_size );
}

if ( $dpma_remove_content && function_exists( 'delete_metadata' ) ) {
	foreach ( \Dpma\Privacy_Registry::STORES as $dpma_store ) {
		if ( 'content' !== $dpma_store['uninstall'] ) {
			continue;
		}
		if ( 'user_meta' === $dpma_store['kind'] ) {
			// A per-site store goes for this site only, on this site's opt-in. Another
			// site's key stays, as that site's other data does (L-3 above), and so do
			// the keys of sites already deleted: nothing here reaches them.
			delete_metadata( 'user', 0, \Dpma\Privacy_Registry::user_meta_key( $dpma_store ), '', true );
		} elseif ( 'user_meta_prefix' === $dpma_store['kind'] ) {
			// No Core API matches a meta_key prefix, so the distinct keys are read
			// directly and each is deleted for every user through delete_metadata(),
			// which clears the user_meta cache of each user it touches.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Reads the plugin's meta keys only; the rows are removed through delete_metadata().
			$dpma_meta_keys = (array) $wpdb->get_col(
				$wpdb->prepare(
					'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s',
					$wpdb->usermeta,
					$wpdb->esc_like( (string) $dpma_store['key'] ) . '%'
				)
			);
			foreach ( $dpma_meta_keys as $dpma_meta_key ) {
				delete_metadata( 'user', 0, (string) $dpma_meta_key, '', true );
			}
			// PV-F-S58-02 — the transients that hold the same data (a quiz-attempt count).
			dpma_uninstall_delete_related_transients( (array) ( $dpma_store['related_keys'] ?? array() ) );
		} elseif ( 'option' === $dpma_store['kind'] ) {
			// An option store that names people (owner assignments, the reminder
			// ledger, queues and scheduled batches — OOS-PHP-28) is personal data,
			// not configuration. Its queued send events (the store's `events`)
			// carry its batch ids, or recipient IDs in older events, so they go too;
			// they are args-bearing, which only wp_unschedule_hook() matches.
			delete_option( (string) $dpma_store['key'] );
			// Its `related_keys` are row prefixes: the mail queue keeps each job in
			// its own dpma_bulk_reminder_queue_{id} row behind the index (RA-F-S1-03),
			// and a parked confirmation in a dpma_bulk_reminder_spill_{uuid} row (S38-04).
			foreach ( (array) ( $dpma_store['related_keys'] ?? array() ) as $dpma_prefix ) {
				dpma_uninstall_delete_options_by_prefix( (string) $dpma_prefix );
			}
			if ( function_exists( 'wp_unschedule_hook' ) ) {
				foreach ( (array) ( $dpma_store['events'] ?? array() ) as $dpma_hook ) {
					wp_unschedule_hook( (string) $dpma_hook );
				}
			}
		} elseif ( 'post_meta' === $dpma_store['kind'] ) {
			// delete_metadata() with delete_all clears the post_meta cache of every post it touches.
			$dpma_post_meta_keys = array_merge( array( $dpma_store['key'] ), $dpma_store['related_keys'] ?? array() );
			foreach ( $dpma_post_meta_keys as $dpma_meta_key ) {
				delete_metadata( 'post', 0, (string) $dpma_meta_key, '', true );
			}
		}
	}

	// A page's shortcode warnings sit on the site's own pages, which no step here
	// deletes, so they go by key (F-S64-04).
	delete_metadata( 'post', 0, '_dpma_shortcode_config_warnings', '', true );
}

/*
 * ─────────────────────────────────────────────────────────────────────────
 * STEP 1c — OPT-IN (rides on Remove content & data): private upload folders.
 *
 * Every folder the plugin owns lives under one root,
 * uploads/dantian-policy-management/ (pdf-cache/, import-tmp/, imports/ — the mirror of
 * Private_Storage::ROOT and ALLOWED_SUBDIRS; this file runs standalone and
 * loads only the declaration classes required above, not Private_Storage, so
 * the names are duplicated deliberately). The
 * root is removed whole. The PDF cache can hold rendered copies of documents, and imports/ the
 * original of each imported PDF whose text could not be read (PRIV-24), so
 * neither may outlive a data removal. User attachments are never touched. What
 * STEP 0 left of the folder outside the web root (imported originals) goes too.
 *
 * Every target is a literal name under the uploads basedir and must realpath()
 * to exactly <uploads>/<name> (a symlinked or relocated folder is skipped);
 * every entry beneath it must resolve inside it before the recursive delete
 * (WP_Filesystem_Direct::delete() follows a symlinked directory), and removal
 * goes through WP_Filesystem. Anything that fails a check is left on disk.
 * ─────────────────────────────────────────────────────────────────────────
 */
if ( $dpma_remove_content && function_exists( 'wp_upload_dir' ) ) {
	if ( ! function_exists( 'WP_Filesystem' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
	}

	if ( array() !== $dpma_outside_roots && WP_Filesystem() ) {
		global $wp_filesystem;
		foreach ( $dpma_outside_roots as $dpma_outside_root ) {
			dpma_uninstall_delete_contained( $wp_filesystem, $dpma_outside_root );
		}
	}

	$dpma_uploads = wp_upload_dir( null, false );
	$dpma_base    = ( is_array( $dpma_uploads ) && ! empty( $dpma_uploads['basedir'] ) ) ? realpath( $dpma_uploads['basedir'] ) : false;

	if ( false !== $dpma_base && WP_Filesystem() ) {
		global $wp_filesystem;

		$dpma_base_norm = trailingslashit( wp_normalize_path( $dpma_base ) );

		// Free's root.
		$dpma_upload_dir = 'dantian-policy-management';
		$dpma_dir_real   = realpath( $dpma_base . DIRECTORY_SEPARATOR . $dpma_upload_dir );

		// Identity, not a prefix: a missing folder or a symlink resolving elsewhere is skipped.
		if ( false !== $dpma_dir_real && wp_normalize_path( $dpma_dir_real ) === $dpma_base_norm . $dpma_upload_dir ) {
			$dpma_dir_root = trailingslashit( wp_normalize_path( $dpma_dir_real ) );
			if ( dpma_uninstall_tree_is_contained( $wp_filesystem, trailingslashit( $dpma_dir_real ), $dpma_dir_root ) ) {
				$wp_filesystem->delete( $dpma_dir_real, true );
			}
		}
	}
}

/*
 * ─────────────────────────────────────────────────────────────────────────
 * STEP 2 — OPT-IN: Remove plugin taxonomy terms.
 *
 * Run after content deletion so we don't have to walk relationships.
 * Operates on raw taxonomy slugs read from options earlier.
 *
 * The plugin is deactivated when this runs, so its taxonomies are normally NOT
 * registered and core's wp_delete_term() cannot be relied on to clean up. The
 * rows are therefore removed from all four term tables directly, per term:
 * relationships and the term_taxonomy row first, then the term's meta and the
 * wp_terms row unless another taxonomy still shares that term id. The caches
 * wp_delete_term() would have cleared are then cleared to match: the term
 * objects (clean_term_cache(), which also bumps the terms last_changed and
 * needs no registered taxonomy for this), the removed terms' meta, and the
 * relationship list of every object that lost a term.
 *
 * Core caches each hierarchical taxonomy's parent→children map in a
 * `{taxonomy}_children` option. clean_term_cache() removes it only for a
 * taxonomy that is registered as hierarchical, which these are not here, and
 * the name carries the taxonomy key, not the dpma_ prefix, so STEP 3 never
 * reaches it (OOS-PHP-25). It is deleted through delete_option() for each of
 * the plugin's hierarchical taxonomies (document type, document category, FAQ
 * category, regulatory framework — CPT_Manager registers them hierarchical).
 *
 * D-8: the audience and acknowledgement role taxonomies are content state, not
 * vocabulary. A document left without its audience terms is hidden from every
 * reader, so they go with the content removal ($dpma_remove_content, which
 * removes the documents) and not with the vocabulary terms ($dpma_remove_terms),
 * although both ride on the one Remove content & data switch. Their keys are fixed and dpma_-prefixed, so
 * they are always this plugin's and skip the adopted-type check (which knows
 * only CPT_Manager's registrations). The acknowledgement campaign taxonomy
 * (F-S67-01) is the same: a document's campaign membership is content state. It
 * is hierarchical, so its `_children` option goes with its terms.
 * ─────────────────────────────────────────────────────────────────────────
 */
// F-S67-01: Ack_Campaigns is not loaded here (its dependencies are not); the key is pinned to Ack_Campaigns::TAXONOMY by UninstallTaxonomyCoverageGuardTest.
$dpma_ack_campaign_tax        = 'dpma_ack_campaign';
$dpma_hierarchical_taxonomies = array_values(
	array_unique(
		array_filter(
			array(
				$dpma_ack_campaign_tax,
				$dpma_document_type_tax,
				$dpma_document_category_tax,
				$dpma_faq_category_tax,
				$dpma_regulatory_framework_tax,
			)
		)
	)
);
$dpma_taxonomies              = array();
if ( $dpma_remove_terms ) {
	$dpma_taxonomies = array_values(
		array_unique(
			array(
				$dpma_document_type_tax,
				$dpma_document_category_tax,
				$dpma_document_tag_tax,
				$dpma_faq_category_tax,
				$dpma_regulatory_framework_tax,
			)
		)
	);
}
$dpma_owned_taxonomies = $dpma_remove_content ? array( \Dpma\Audience_Store::TAXONOMY, \Dpma\Ack_Role_Store::TAXONOMY, $dpma_ack_campaign_tax ) : array();
$dpma_taxonomies       = array_values( array_unique( array_merge( $dpma_taxonomies, $dpma_owned_taxonomies ) ) );
if ( array() !== $dpma_taxonomies && function_exists( 'wp_delete_term' ) ) {
	foreach ( $dpma_taxonomies as $dpma_tax ) {
		// A taxonomy registered by core, the theme or another plugin is not ours
		// (CPT_Manager adopts one rather than registering it). Its terms and
		// term_taxonomy rows are site content: leave all of it.
		if ( ! in_array( $dpma_tax, $dpma_owned_taxonomies, true ) && dpma_uninstall_type_is_foreign( 'taxonomy', $dpma_tax ) ) {
			continue;
		}

		// Read the rows directly from term_taxonomy so this does not depend on the taxonomy being registered.
		$dpma_term_rows = dpma_uninstall_taxonomy_rows( $dpma_tax );

		// Only when this plugin registered the taxonomy in this very process
		// (WP-CLI deactivate-and-uninstall) can core delete the terms properly.
		if ( taxonomy_exists( $dpma_tax ) ) {
			foreach ( $dpma_term_rows as $dpma_term_row ) {
				wp_delete_term( (int) $dpma_term_row->term_id, $dpma_tax );
			}
			// Re-read what wp_delete_term() left behind.
			$dpma_term_rows = dpma_uninstall_taxonomy_rows( $dpma_tax );
		}

		$dpma_term_ids      = array();
		$dpma_removed_terms = array();
		$dpma_term_objects  = array();
		foreach ( $dpma_term_rows as $dpma_term_row ) {
			$dpma_tt_id      = (int) $dpma_term_row->term_taxonomy_id;
			$dpma_term_id    = (int) $dpma_term_row->term_id;
			$dpma_term_ids[] = $dpma_term_id;

			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Uninstall-time cleanup of plugin-owned taxonomy rows; no Core API works while the taxonomy is unregistered. The caches these rows feed are cleared after the loop.
			$dpma_term_objects = array_merge(
				$dpma_term_objects,
				(array) $wpdb->get_col(
					$wpdb->prepare( 'SELECT object_id FROM %i WHERE term_taxonomy_id = %d', $wpdb->term_relationships, $dpma_tt_id )
				)
			);
			$wpdb->delete( $wpdb->term_relationships, array( 'term_taxonomy_id' => $dpma_tt_id ), array( '%d' ) );
			$wpdb->delete( $wpdb->term_taxonomy, array( 'term_taxonomy_id' => $dpma_tt_id ), array( '%d' ) );

			// A term id can be shared by taxonomies (a slug reused across them); keep the term while any row still points at it.
			$dpma_still_shared = (int) $wpdb->get_var(
				$wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_id = %d', $wpdb->term_taxonomy, $dpma_term_id )
			);
			if ( 0 === $dpma_still_shared ) {
				$wpdb->delete( $wpdb->termmeta, array( 'term_id' => $dpma_term_id ), array( '%d' ) );
				$wpdb->delete( $wpdb->terms, array( 'term_id' => $dpma_term_id ), array( '%d' ) );
				$dpma_removed_terms[] = $dpma_term_id;
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery
		}

		if ( array() !== $dpma_term_ids ) {
			clean_term_cache( array_values( array_unique( $dpma_term_ids ) ), $dpma_tax );
		}
		if ( array() !== $dpma_removed_terms ) {
			wp_cache_delete_multiple( array_values( array_unique( $dpma_removed_terms ) ), 'term_meta' );
		}
		if ( array() !== $dpma_term_objects ) {
			wp_cache_delete_multiple( array_values( array_unique( array_map( 'intval', $dpma_term_objects ) ) ), $dpma_tax . '_relationships' );
		}
		// Last, so nothing above (wp_delete_term() reparenting children) rebuilds it.
		if ( in_array( $dpma_tax, $dpma_hierarchical_taxonomies, true ) ) {
			delete_option( $dpma_tax . '_children' );
		}
	}
}

// F-S49-02 — after STEP 2, so a term it removed is not recounted.
if ( array() !== $dpma_touched_tt_ids ) {
	dpma_uninstall_recount_terms( array_values( $dpma_touched_tt_ids ) );
}

/*
 * ─────────────────────────────────────────────────────────────────────────
 * STEP 3 — OPT-IN: Remove plugin options + transients + scheduled events.
 *
 * Deletes the options and transients the plugin declares in Owned_Options, and
 * nothing else: each exact name, and each row family by its declared prefix.
 * A row that merely starts with dpma_ was not necessarily written by this
 * plugin, so the bare prefix is never swept; neither is any other prefix (the
 * retired pre-release kbpm_ namespace included). Also clears the plugin's
 * scheduled cron events.
 * ─────────────────────────────────────────────────────────────────────────
 */
if ( $dpma_remove_options ) {
	// Clear known scheduled events first — wp_clear_scheduled_hook reads
	// the cron option, which we are about to drop.
	if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
		// PRIVF-13 — derive the hook list, never duplicate it.
		//
		// Cron::HOOKS is the single source of truth for scheduled events
		// (DECISIONS.md 2026-05-07: no sibling list elsewhere), and
		// Cron::get_hooks() hands it over. The options purge below removes only
		// the rows Owned_Options declares, never core's `cron` option, so the
		// events are cleared here or they outlive the plugin's configuration.
		//
		// The require is lazy, as class-user-list.php is at the top of this
		// file: uninstall.php runs standalone with no autoloader.
		$dpma_cron_hooks   = array();
		$dpma_single_hooks = array();
		if ( file_exists( __DIR__ . '/includes/class-cron.php' ) ) {
			require_once __DIR__ . '/includes/class-cron.php';
			if ( is_callable( array( '\Dpma\Cron', 'get_hooks' ) ) ) {
				$dpma_cron_hooks = (array) \Dpma\Cron::get_hooks();
			}
			if ( class_exists( '\Dpma\Cron' ) && defined( '\Dpma\Cron::SINGLE_EVENT_HOOKS' ) ) {
				$dpma_single_hooks = (array) \Dpma\Cron::SINGLE_EVENT_HOOKS;
			}
		}

		foreach ( $dpma_cron_hooks as $dpma_hook ) {
			wp_clear_scheduled_hook( $dpma_hook );
		}

		// The args-bearing single events (a post ID / user-ID list in the args)
		// are matched on hook AND args, so the no-args clear above cannot remove
		// them; wp_unschedule_hook() removes every queued event for a hook.
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			foreach ( $dpma_single_hooks as $dpma_hook ) {
				wp_unschedule_hook( $dpma_hook );
			}
		}
	}

	// Delete the declared options and transients. Every row goes through
	// delete_option() / delete_transient() (the family sweeps through
	// dpma_uninstall_delete_options_by_prefix()), so a persistent object cache
	// does not keep serving them to a reinstall. The inventory is a pure
	// declaration; this file runs with no autoloader, so it loads it.
	require_once __DIR__ . '/includes/class-owned-options.php';

	foreach ( \Dpma\Owned_Options::NAMES as $dpma_option_name ) {
		delete_option( $dpma_option_name );
	}
	foreach ( \Dpma\Owned_Options::PREFIXES as $dpma_prefix ) {
		dpma_uninstall_delete_options_by_prefix( $dpma_prefix );
	}
	// S38-04 — parked confirmations leave with the queue rows they wait to join.
	dpma_uninstall_delete_options_by_prefix( \Dpma\Privacy_Registry::OPTION_BULK_REMINDER_SPILL_PREFIX );
	foreach ( \Dpma\Owned_Options::TRANSIENTS as $dpma_transient_name ) {
		delete_transient( $dpma_transient_name );
	}
	foreach ( \Dpma\Owned_Options::TRANSIENT_PREFIXES as $dpma_prefix ) {
		dpma_uninstall_delete_transient_family( $dpma_prefix );
	}

	// Screen options (wpgate 2026-11-08): the user meta core keeps per screen for
	// the plugin's post types and taxonomies (closed, hidden and ordered meta
	// boxes, layout, hidden columns, per-page counts; Meta_Fields writes
	// closedpostboxes_{document type} itself). The names carry the type key, not
	// the dpma_ prefix, so no purge above reaches them. A configured key another
	// plugin registered is adopted, not ours, and keeps its rows; the fixed
	// dpma_-prefixed keys are always ours. delete_metadata() also drops each
	// affected user's meta cache, as STEP 1b does.
	$dpma_screen_types = array();
	foreach ( array( $dpma_document_cpt, $dpma_faq_cpt ) as $dpma_type ) {
		if ( ! dpma_uninstall_type_is_foreign( 'post_type', $dpma_type ) ) {
			$dpma_screen_types[] = array( \Dpma\Content_Keys::KIND_POST_TYPE, $dpma_type );
		}
	}
	$dpma_screen_types[] = array( \Dpma\Content_Keys::KIND_POST_TYPE, \Dpma\User_List::CPT );
	foreach ( array( $dpma_document_type_tax, $dpma_document_category_tax, $dpma_document_tag_tax, $dpma_faq_category_tax, $dpma_regulatory_framework_tax ) as $dpma_tax ) {
		if ( ! dpma_uninstall_type_is_foreign( 'taxonomy', $dpma_tax ) ) {
			$dpma_screen_types[] = array( \Dpma\Content_Keys::KIND_TAXONOMY, $dpma_tax );
		}
	}
	foreach ( array( $dpma_ack_campaign_tax, \Dpma\Audience_Store::TAXONOMY, \Dpma\Ack_Role_Store::TAXONOMY ) as $dpma_tax ) {
		$dpma_screen_types[] = array( \Dpma\Content_Keys::KIND_TAXONOMY, $dpma_tax );
	}
	foreach ( $dpma_screen_types as $dpma_screen_type ) {
		foreach ( \Dpma\Content_Keys::screen_option_keys( $dpma_screen_type[0], $dpma_screen_type[1] ) as $dpma_meta_key ) {
			delete_metadata( 'user', 0, $dpma_meta_key, '', true );
		}
	}
}

/*
 * ─────────────────────────────────────────────────────────────────────────
 * STEP 4 — OPT-IN: Capability and custom role cleanup.
 *
 * Removes every capability Capability_Registry declares (the Activator's
 * grants) and the audience lists' primitives. Iterating
 * every role rather than the known set catches sites where the caps were
 * granted by hand or copied to a custom role.
 *
 * Default is preserve: capabilities without the plugin code simply do
 * nothing (no harm), and admins may reinstall and expect previous role
 * assignments to be intact.
 * ─────────────────────────────────────────────────────────────────────────
 */
if ( $dpma_remove_caps_and_role ) {
	// The owned names come from Capability_Registry (loaded at the top of this file), so a grant added to the plugin cannot be missed here.
	$dpma_plugin_caps = \Dpma\Capability_Registry::owned();

	// G15 user-list CPT primitive caps (auto-generated). class-user-list.php is
	// loaded at the top of this file.
	if ( class_exists( '\\Dpma\\User_List' ) ) {
		$dpma_plugin_caps = array_merge( $dpma_plugin_caps, \Dpma\User_List::get_full_caps() );
	}
	$dpma_plugin_caps = array_unique( $dpma_plugin_caps );

	if ( function_exists( 'wp_roles' ) ) {
		$dpma_roles = wp_roles();
		if ( $dpma_roles && ! empty( $dpma_roles->roles ) ) {
			foreach ( array_keys( $dpma_roles->roles ) as $dpma_role_slug ) {
				$dpma_role = get_role( $dpma_role_slug );
				if ( ! $dpma_role ) {
					continue;
				}
				foreach ( $dpma_plugin_caps as $dpma_cap ) {
					if ( $dpma_role->has_cap( $dpma_cap ) ) {
						$dpma_role->remove_cap( $dpma_cap );
					}
				}
			}
		}
	}

	// Remove the Policy Auditor role — only created by this plugin. A third
	// party that relies on a role of this name must create it itself; the
	// Activator's add_role() recreates it on the next activation.
	if ( function_exists( 'remove_role' ) && get_role( 'dpma_auditor' ) ) {
		remove_role( 'dpma_auditor' );
	}
}

/*
 * ─────────────────────────────────────────────────────────────────────────
 * STEP 5 — OPT-IN: Drop custom tables.
 *
 * Every table store in Privacy_Registry::STORES. Default is preserve because these
 * tables hold the acknowledgement evidence trail — destroying them is
 * irreversible and forfeits compliance history.
 * ─────────────────────────────────────────────────────────────────────────
 */
if ( $dpma_remove_tables ) {
	// Every table store in the registry — the same set Activator creates (a
	// unit test compares the two), so a new table cannot be left behind.
	foreach ( \Dpma\Privacy_Registry::by_kind( 'table' ) as $dpma_store ) {
		if ( 'tables' !== $dpma_store['uninstall'] ) {
			continue;
		}
		// PV-F-S58-02 — the transients that hold the table's data too (the
		// acknowledgement overview cache).
		dpma_uninstall_delete_related_transients( (array) ( $dpma_store['related_keys'] ?? array() ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Opt-in DROP of one of the plugin's own tables (named by Privacy_Registry, the set Activator creates); core has no API to drop a table, and a table is not object-cached.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . $dpma_store['key'] ) );
	}
}
