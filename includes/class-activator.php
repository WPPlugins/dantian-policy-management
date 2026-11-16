<?php
/**
 * Plugin activation handler
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-option-lock.php';
require_once __DIR__ . '/class-content-keys.php';
require_once __DIR__ . '/class-schema-stamp.php';
require_once __DIR__ . '/class-upgrade-state.php';

/**
 * Class Activator
 *
 * Handles plugin activation tasks including database table creation
 * and initial options setup.
 */
class Activator {

	/**
	 * Database schema version for upgrade tracking.
	 *
	 * Independent of the plugin's marketing version: it moves only when the
	 * schema or the stored data needs a migration. 1.0.0 is the baseline — the
	 * schema create_tables() builds and the data shape every writer produces.
	 *
	 * The contract:
	 *
	 * 1. activate() stamps this value on a FRESH install only (no stored value):
	 *    the tables were just built by current code, so nothing is owed. A
	 *    reactivation never moves an existing stamp.
	 * 2. maybe_upgrade() builds the schema (dbDelta) and grants the capability
	 *    ledger once per DB_VERSION, and runs every step of migration_steps()
	 *    whose gate is above the stored version, stamping the highest gate whose
	 *    step (and every earlier one) completed.
	 * 3. A stamp ABOVE this build (a newer release migrated the database and the
	 *    site was rolled back) is left alone, and administrators are told
	 *    ({@see newer_schema_notice()}).
	 *
	 * ADDING A STEP: bump DPMA_DB_VERSION in the main plugin file, add the
	 * matching `'<new>' => callable(): bool` entry to {@see migration_steps()}
	 * (the last gate equals this constant), and add a capability_grants() entry
	 * keyed by it if the granted set changes. A step returns true only when its
	 * work is complete; a resumable one keeps its own cursor and `_done` marker,
	 * runs its batches through claim_migration_batch() under the upgrade lock,
	 * and its options are listed in Owned_Options.
	 */
	private const DB_VERSION = DPMA_DB_VERSION;

	/**
	 * Autoloaded stamp of the tables seen to exist, for one schema version
	 * (F-S40-02). Read by dpma_owned_table_exists(). Named in Upgrade_State,
	 * whose fast path reads it (F-S27-03).
	 */
	private const VERIFIED_TABLES_OPTION = Upgrade_State::VERIFIED_TABLES_OPTION;

	/**
	 * Prefix shared by every name in {@see AUTOLOAD_OFF_OPTIONS}.
	 *
	 * The main plugin file hooks `wp_default_autoload_value` on every request but
	 * must not load this large class for unrelated options (PF-F11-2), so it
	 * pre-checks the option name against this prefix before calling
	 * {@see default_autoload_value()}. The bootstrap carries the same literal (it
	 * cannot read this constant without loading the class); a guard test keeps the
	 * two equal and keeps every list entry under it. A name added to the list that
	 * does not start with it would never reach the filter.
	 *
	 * @var string
	 */
	public const AUTOLOAD_OFF_PREFIX = 'dpma_pdf_';

	/**
	 * Options read only while a PDF is built — never by an ordinary page, REST or
	 * admin request — so they must not ride in the autoloaded alloptions bootstrap.
	 *
	 * PF-P19-3: register_setting() has no `autoload` argument (the `'autoload' =>
	 * false` keys that used to say this were silently dropped), so a value saved
	 * through options.php was stored autoloaded after all. {@see default_autoload_value()}
	 * gives every new row `auto-off`, and a later update_option() keeps the row's
	 * flag. Nothing maybe_autoload_hot_options() seeds may ever be listed here.
	 *
	 * @var string[]
	 */
	public const AUTOLOAD_OFF_OPTIONS = array(
		'dpma_pdf_header_image',
		'dpma_pdf_boilerplate',
		'dpma_pdf_cover_page',
		'dpma_pdf_header_content',
		'dpma_pdf_footer_content',
		'dpma_pdf_org_legal_name',
		'dpma_pdf_regulatory_id_label',
		'dpma_pdf_regulatory_id',
		'dpma_pdf_version_history_mode',
	);

	/**
	 * Run activation tasks
	 */
	public static function activate(): void {
		// Decided before anything below writes a version, so a reactivation of an
		// existing install can never be mistaken for a first install.
		$fresh_install = self::is_fresh_install();

		$built = self::create_tables();
		if ( array() === self::missing_tables( $built ) ) {
			self::stamp_verified_tables( $built );
		}
		self::set_default_options();
		self::seed_fresh_install_defaults( $fresh_install );

		// PV-F-S41-01 — the deleted-account index key exists before the first
		// account is deleted. An upgrading site that never reactivates gets it on
		// first use (Privacy::ensure_hash_key() is first-writer-wins either way).
		Privacy::ensure_hash_key();

		// PERF-F18: seed the autoloaded hot options here, on the activation
		// path itself. This used to be reachable only from maybe_upgrade(),
		// which is hooked on admin_init — so `wp plugin activate` never ran it
		// (no admin_init during a CLI activation) and the options stayed
		// non-autoloaded until a human happened to open a wp-admin page.
		self::maybe_autoload_hot_options();

		// F-S16-01: a fresh install receives the whole capability ledger; a
		// reactivation only what is newer than its schema version, so it never
		// hands back a capability the operator removed.
		self::create_capabilities( self::capability_floor( Schema_Stamp::classify() ) );

		// C-M3: write the private-storage guard files for every allowed
		// subdirectory now, rather than leaving each one unguarded until some
		// feature happens to write to it first. Refreshes stale guards too, so a
		// re-activation after a manual file copy repairs them.
		Private_Storage::protect_all_dirs();

		// Ensure custom post types/taxonomies exist before flushing rewrites
		$cpt_manager = CPT_Manager::instance();
		$cpt_manager->register_post_types();
		$cpt_manager->register_taxonomies();

		// F-S22-02: the default document types and FAQ categories, once the
		// taxonomies they go into are registered.
		self::seed_default_terms();

		flush_rewrite_rules();

		update_option( 'dpma_version', DPMA_VERSION );
		self::stamp_version_if_fresh();

		// Trigger redirect to setup wizard on first activation.
		if ( ! get_option( 'dpma_setup_complete' ) ) {
			set_transient( 'dpma_activation_redirect', 1, 30 );
		}
	}

	/**
	 * Whether this activation is the first on this site.
	 *
	 * Neither the schema version nor the plugin version has ever been stored. The
	 * same signal stamp_version_if_fresh() relies on, plus `dpma_version`, which
	 * every earlier release wrote on activation.
	 *
	 * @return bool
	 */
	private static function is_fresh_install(): bool {
		return false === get_option( 'dpma_db_version' ) && false === get_option( 'dpma_version' );
	}

	/**
	 * Defaults that differ between a NEW install and an upgrade.
	 *
	 * Two personal-data collections start OFF on a new site: device IP capture
	 * on acknowledgements (PV-F-S18-01) and the search log, which stores the
	 * text people search for (PV-F-S21-05). Each option is seeded false here,
	 * and only here: set_default_options() runs first and must not seed it, or
	 * this add_option() finds it stored. Device IP capture also reads off when
	 * the option was never saved (Acknowledgements::records_ack_ip() and its
	 * registered setting both default to false), and so does the search log. add_option() never overwrites a stored
	 * value, so a reactivation cannot flip a choice the administrator made.
	 *
	 * @param bool $fresh_install Result of is_fresh_install(), taken before activation wrote anything.
	 * @return void
	 */
	private static function seed_fresh_install_defaults( bool $fresh_install ): void {
		if ( $fresh_install ) {
			add_option( 'dpma_record_ack_ip', false );
			add_option( 'dpma_enable_search_logging', false );
		}
	}

	/**
	 * Stamp the schema version on a FRESH install only.
	 *
	 * Contract part 1. An absent version means the tables were just created by
	 * current code, so nothing is owed and the install is stamped current. An EXISTING version is left alone for
	 * maybe_upgrade() to advance step by step: overwriting it on a reactivation
	 * (or a reinstall that kept its data) would jump it past migrations that
	 * have not run — their data would then be read as already migrated.
	 *
	 * Multisite: network activation is refused (main plugin file). Each site
	 * activates on its own, so activate() — tables, set_default_options(),
	 * seed_fresh_install_defaults() — and this stamp run per site.
	 *
	 * add_option() autoloads by default, as it must: Schema_Stamp reads the
	 * value on the upgrade fast path.
	 *
	 * @return void
	 */
	private static function stamp_version_if_fresh(): void {
		if ( false === get_option( 'dpma_db_version' ) ) {
			add_option( 'dpma_db_version', self::DB_VERSION );
		}
	}

	/**
	 * Shared wall-clock deadline for every resumable migrator in this request.
	 *
	 * Null until the first migrator batch of the request sets it
	 * ({@see claim_migration_batch()}). Every batch, in any step, is checked
	 * against this one deadline, so several resumable steps cannot each spend a
	 * full budget inside one admin page load (F7-05).
	 *
	 * @var float|null
	 */
	private static ?float $request_deadline = null;

	/**
	 * Migrator batches already run in this request.
	 *
	 * The first batch of a request always runs — that is what guarantees a
	 * budget of 0 still makes progress (one 100-row batch per request) — and
	 * every later batch, in any call, is checked against the shared deadline.
	 *
	 * @var int|null
	 */
	private static ?int $request_batches = null;

	/**
	 * Options row of the upgrade lock ({@see with_upgrade_lock()}).
	 */
	public const UPGRADE_LOCK = 'dpma_upgrade_lock';

	/**
	 * Seconds after which a held upgrade lock counts as abandoned by a crashed
	 * holder. A live holder renews it before every migrator batch
	 * ({@see still_holds_upgrade_lock()}), so this bounds one batch, not a run:
	 * a run longer than this (a WP-CLI operator raising the budget filter) keeps
	 * its lock, and a holder that died frees it within two minutes.
	 */
	private const UPGRADE_LOCK_TTL = 120;

	/**
	 * Single cron event that carries pending upgrade work when no administrator
	 * is loading wp-admin (F-S13-02). Registered in the main plugin file and
	 * listed in Cron::HOOKS, so deactivation and uninstall clear it.
	 */
	public const PENDING_UPGRADE_HOOK = 'dpma_run_pending_upgrade';

	/**
	 * Delay before the follow-up event when a run leaves work pending. A
	 * budgeted migration resumes every five minutes from cron alone; a host
	 * that keeps refusing an index (retried at most hourly anyway) costs one
	 * cheap event per five minutes, not one per cron spawn.
	 */
	private const PENDING_UPGRADE_FOLLOW_UP = 5 * MINUTE_IN_SECONDS;

	/**
	 * Token of the upgrade lock while this request holds it; null otherwise,
	 * and null again once a renewal finds the lock taken over.
	 *
	 * @var string|null
	 */
	private static ?string $request_upgrade_lock = null;

	/**
	 * How many nested with_upgrade_lock() / migrator holds this request has open.
	 * The lock row is released only when the outermost one ends.
	 *
	 * @var int|null
	 */
	private static ?int $request_upgrade_lock_depth = null;

	/**
	 * Check and run database upgrades on plugin load.
	 *
	 * Builds the tables (dbDelta) and provisions the capabilities and the auditor
	 * role once per {@see DB_VERSION} (`dpma_schema_built_for`), while the
	 * verified-tables stamp is not this schema's. A build the host refused is
	 * retried at most hourly (`dpma_schema_retry_after`). When the stored schema
	 * version is behind, every pending step of {@see migration_steps()} runs in
	 * ascending order through {@see run_migration_steps()}, and the highest gate
	 * reached by the contiguous prefix of complete steps is stamped: the version
	 * is never stamped past work that has not been done. The event-log subject
	 * index is backfilled whenever its marker is absent (D-12).
	 *
	 * Runs only for an administrator's wp-admin load, cron or WP-CLI
	 * ({@see may_run_upgrade_work()}); the work runs under the exclusive upgrade
	 * lock ({@see with_upgrade_lock()}). Work left pending is carried by the
	 * single {@see PENDING_UPGRADE_HOOK} cron event as well.
	 *
	 * F-S1-01: a database a newer release has migrated (the site was rolled
	 * back) is left exactly as it is — no schema build, no step, no stamp, no
	 * marker — and administrators are told to reinstall that release.
	 */
	public static function maybe_upgrade(): void {
		if ( Schema_Stamp::is_newer() ) {
			add_action( 'admin_notices', array( self::class, 'newer_schema_notice' ) );
			return;
		}

		// F-S13-02: admin_init is a request-path hook, not an authentication
		// boundary — it fires on every admin-ajax and admin-post request, logged
		// out ones included. Upgrade work runs only for an administrator's
		// wp-admin page load, from cron or from WP-CLI; any other request that
		// finds work pending hands it to a single cron event instead.
		if ( ! self::may_run_upgrade_work() ) {
			self::schedule_upgrade_work( 0 );
			return;
		}

		// F-S13-01: the work below is not safe to run twice at once, so it runs
		// under one exclusive lock, an INSERT IGNORE options row
		// ({@see with_upgrade_lock()}); a request that misses it skips the work
		// WITHOUT stamping the version, and a later load carries on. Steady state
		// takes no lock: once nothing is pending this is autoloaded reads only.
		if ( self::upgrade_pending() && self::acquire_upgrade_lock() ) {
			try {
				$schema             = Schema_Stamp::classify();
				$current_db_version = $schema['version'];
				$behind             = version_compare( $current_db_version, self::DB_VERSION, '<' );

				// S1-13: while a resumable step holds the version back, building the
				// schema and granting the capabilities is done once per DB_VERSION
				// (the non-autoloaded `dpma_schema_built_for` marker), not on every run.
				// Otherwise the build is owed while the verified-tables stamp is not
				// this schema's ({@see schema_build_wait()}).
				//
				// S1-03: the marker records a VERIFIED build. dbDelta says nothing useful
				// when a host refuses a CREATE, so every table the build is responsible
				// for is probed afterwards and the marker is withheld while one is
				// missing. The rebuild is then retried at most hourly.
				$build_due = $behind
					? self::DB_VERSION !== get_option( 'dpma_schema_built_for' ) && time() >= (int) get_option( 'dpma_schema_retry_after', 0 )
					: 0 === self::schema_build_wait();
				if ( $build_due ) {
					$built = self::create_tables();

					// Capabilities and the auditor role are provisioned here as well as on
					// activation: an in-place update fires no activation hook, so this gate
					// is the only place an existing install receives a new grant, and a
					// site that never ran the ledger (no stamp) receives all of it. Only
					// the ledger entries newer than the site's version are granted
					// (F-S16-01): a capability the operator removed stays removed.
					self::create_capabilities( self::capability_floor( $schema ) );

					if ( array() === self::missing_tables( $built ) ) {
						update_option( 'dpma_schema_built_for', self::DB_VERSION, false );
						self::stamp_verified_tables( $built );
						// A site WordPress never activated the plugin on (no stamp) is
						// now built in this release's shape: stamp it, so a later build
						// grants only the ledger entries newer than this one.
						if ( Schema_Stamp::NONE === $schema['kind'] ) {
							add_option( 'dpma_db_version', self::DB_VERSION );
						}
					} else {
						update_option( 'dpma_schema_retry_after', time() + HOUR_IN_SECONDS, false );
					}
				}

				if ( $behind ) {
					$reached = self::run_migration_steps( $current_db_version, self::migration_steps() );
					if ( $reached !== $current_db_version ) {
						// Autoloaded: Schema_Stamp reads it on the fast path and on
						// front-end requests ({@see stamp_version_if_fresh()}).
						update_option( 'dpma_db_version', $reached, true );
					}
				}

				// D-12: an install without the event-log subject index marker (a fresh
				// install, or one whose index stopped being trusted) indexes here. Zero
				// queries once the marker exists.
				self::maybe_backfill_event_subjects();
			} finally {
				self::release_upgrade_lock();
			}
		}

		// Work this run could not finish (its budget ran out, or another request
		// held the lock) continues from cron as well as on the next admin load,
		// so a site whose administrators rarely log in still completes it.
		self::schedule_upgrade_work( self::PENDING_UPGRADE_FOLLOW_UP );
	}

	/**
	 * Whether this request may run upgrade work (F-S13-02).
	 *
	 * Cron and WP-CLI carry no user and are trusted contexts. An admin-ajax
	 * request never runs it — Heartbeat included, so no editor's open screen
	 * pays a migration budget every minute. Otherwise the current user must be
	 * an administrator of this site: `manage_options` rather than
	 * `activate_plugins`, because on multisite a site administrator does not
	 * hold `activate_plugins` unless the network enables the plugins menu, and
	 * each site's own data must still be upgraded from its own wp-admin.
	 *
	 * @return bool
	 */
	private static function may_run_upgrade_work(): bool {
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}
		if ( wp_doing_ajax() ) {
			return false;
		}
		return current_user_can( 'manage_options' );
	}

	/**
	 * Queue the cron event for upgrade work: in $delay seconds when work is
	 * pending, or when the first deferred step may run again — a subject-index
	 * backfill (F-S27-01) or schema build (S35-02) held by the schema retry
	 * throttle.
	 *
	 * @param int $delay Seconds from now, for pending work.
	 * @return void
	 */
	private static function schedule_upgrade_work( int $delay ): void {
		if ( self::upgrade_pending() ) {
			self::schedule_pending_upgrade( $delay );
			return;
		}
		$waits = array_filter(
			array( self::subjects_wait(), self::schema_build_wait() ),
			static fn( ?int $wait ): bool => null !== $wait && $wait > 0
		);
		if ( array() !== $waits ) {
			self::schedule_pending_upgrade( max( $delay, min( $waits ) ) );
		}
	}

	/**
	 * Queue the single PENDING_UPGRADE_HOOK event, unless one is queued already.
	 *
	 * The check reads the autoloaded `cron` option (wp_next_scheduled()): no query.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	private static function schedule_pending_upgrade( int $delay ): void {
		if ( false === wp_next_scheduled( self::PENDING_UPGRADE_HOOK ) ) {
			wp_schedule_single_event( time() + $delay, self::PENDING_UPGRADE_HOOK );
		}
	}

	/**
	 * Whether a schema version step, the event-log subject-index backfill (D-12)
	 * or a schema build (S35-02) may run now. No query once current: every
	 * option read is autoloaded. While the subject marker is absent the schema
	 * retry throttle it honours is read too (F-S27-01); the build reads its
	 * marker and the throttle only while the verified-tables stamp is stale. A
	 * deferred step is not runnable and must not make every admin load take the
	 * upgrade lock for nothing; {@see schedule_upgrade_work()} queues the cron
	 * event for its expiry.
	 *
	 * The checks are Upgrade_State's, the ones the bootstrap's admin_init fast
	 * path asks before it loads this class (F-S27-03): one statement of what is
	 * pending, so the fast path cannot skip work this method would see.
	 *
	 * @return bool
	 */
	private static function upgrade_pending(): bool {
		// F-S1-01: nothing this build knows is pending over a newer release's schema.
		if ( Schema_Stamp::is_newer() ) {
			return false;
		}

		self::load_event_log();
		$subjects_wait = self::subjects_wait();

		return Upgrade_State::schema_steps_runnable( null !== $subjects_wait && $subjects_wait > 0 )
			|| 0 === self::schema_build_wait();
	}

	/**
	 * The schema build's state (S35-02): null when nothing is owed, 0 when it may
	 * run now, otherwise the seconds left in the schema retry throttle.
	 *
	 * Owed while the autoloaded verified-tables stamp is not this schema's: a
	 * current install (a fresh one included) reads no non-autoloaded option.
	 *
	 * @return int|null
	 */
	private static function schema_build_wait(): ?int {
		if ( Upgrade_State::verified_tables_current() ) {
			return null;
		}
		return max( 0, (int) get_option( 'dpma_schema_retry_after', 0 ) - time() );
	}

	/**
	 * The subject-index backfill's state (D-12, F-S27-01): null when its marker
	 * exists (nothing to do), 0 when it may run now, otherwise the seconds left
	 * in the schema retry throttle ({@see run_event_subjects_backfill()}).
	 *
	 * @return int|null
	 */
	private static function subjects_wait(): ?int {
		self::load_event_log();
		if ( Upgrade_State::event_subjects_ready() ) {
			return null;
		}
		return max( 0, (int) get_option( 'dpma_schema_retry_after', 0 ) - time() );
	}

	/**
	 * Run $work while holding the exclusive upgrade lock (F-S13-01).
	 *
	 * The lock is one non-autoloaded options row taken with INSERT IGNORE
	 * ({@see Option_Lock}), so exactly one of any number of concurrent requests
	 * holds it. It is reentrant within a request: maybe_upgrade() holds it across
	 * its work and a step may take it again inside it, so
	 * work run through this method is serialised with Free's own steps whether
	 * or not the caller already holds the lock. An extension's own
	 * non-idempotent upgrade work shares it through this method.
	 *
	 * When another request holds the lock, $work does not run and the caller
	 * must treat its work as not done (in particular: must not stamp a version).
	 *
	 * @param callable $work The work to run under the lock.
	 * @return bool True when $work ran; false when the lock is held elsewhere.
	 */
	public static function with_upgrade_lock( callable $work ): bool {
		if ( ! self::acquire_upgrade_lock() ) {
			return false;
		}
		try {
			$work();
		} finally {
			self::release_upgrade_lock();
		}
		return true;
	}

	/**
	 * Take (or re-enter) the upgrade lock.
	 *
	 * @return bool False when another request holds it, or this request lost it.
	 */
	private static function acquire_upgrade_lock(): bool {
		$depth = (int) self::$request_upgrade_lock_depth;
		if ( $depth > 0 ) {
			// Re-entry. A hold this request lost to a takeover is not regained here:
			// the new holder may be mid-batch.
			if ( null === self::$request_upgrade_lock ) {
				return false;
			}
			self::$request_upgrade_lock_depth = $depth + 1;
			return true;
		}

		$token = Option_Lock::acquire( self::UPGRADE_LOCK, self::UPGRADE_LOCK_TTL );
		if ( null === $token ) {
			return false;
		}
		self::$request_upgrade_lock       = $token;
		self::$request_upgrade_lock_depth = 1;
		return true;
	}

	/**
	 * End one hold of the upgrade lock; the outermost releases the row.
	 *
	 * Releasing by token leaves a lock that was taken over to its new holder.
	 *
	 * @return void
	 */
	private static function release_upgrade_lock(): void {
		$depth                            = max( 0, (int) self::$request_upgrade_lock_depth - 1 );
		self::$request_upgrade_lock_depth = $depth;
		if ( $depth > 0 ) {
			return;
		}
		if ( null !== self::$request_upgrade_lock ) {
			Option_Lock::release( self::UPGRADE_LOCK, self::$request_upgrade_lock );
		}
		self::$request_upgrade_lock = null;
	}

	/**
	 * Renew the upgrade lock; false when it has been taken over (stop work).
	 *
	 * @return bool
	 */
	private static function still_holds_upgrade_lock(): bool {
		if ( null === self::$request_upgrade_lock ) {
			return false;
		}
		self::$request_upgrade_lock = Option_Lock::refresh( self::UPGRADE_LOCK, self::$request_upgrade_lock );
		return null !== self::$request_upgrade_lock;
	}

	/**
	 * Drop this request's cached copies of non-autoloaded options, so the next
	 * get_option() reads the stored value.
	 *
	 * Used once the upgrade lock is held: a value read before it may since have
	 * been moved on by the request that held the lock, and resuming from a
	 * stale cursor processes rows a second time. A missing option is cached in
	 * `notoptions`, a present one under its own key; both are cleared.
	 *
	 * @param string[] $names Option names (none of them autoloaded).
	 * @return void
	 */
	private static function forget_cached_options( array $names ): void {
		$notoptions = wp_cache_get( 'notoptions', 'options' );
		if ( is_array( $notoptions ) && array() !== array_intersect_key( $notoptions, array_flip( $names ) ) ) {
			wp_cache_set( 'notoptions', array_diff_key( $notoptions, array_flip( $names ) ), 'options' );
		}
		foreach ( $names as $name ) {
			wp_cache_delete( $name, 'options' );
		}
	}

	/**
	 * Filter: wp_default_autoload_value (@since 6.6) — new rows of the options in
	 * {@see AUTOLOAD_OFF_OPTIONS} are stored `auto-off`.
	 *
	 * Everything else keeps what earlier callbacks decided (core's own size-based
	 * default at priority 5 included): the incoming value is returned untouched.
	 * An explicit autoload argument to add_option()/update_option() never reaches
	 * this filter, so a caller that really needs an autoloaded row can still say so.
	 *
	 * @since 1.0.0
	 *
	 * @param bool|null $autoload Autoload decision so far (null = undecided).
	 * @param string    $option   Option name.
	 * @return bool|null
	 */
	public static function default_autoload_value( $autoload, $option ) {
		if ( is_string( $option ) && in_array( $option, self::AUTOLOAD_OFF_OPTIONS, true ) ) {
			return false;
		}
		return $autoload;
	}

	/**
	 * The ordered migration steps: gate => callable(): bool.
	 *
	 * A fresh install is built in its final shape, so nothing is owed. To add
	 * one, key it by the DB_VERSION that introduces the change (the last gate equals {@see DB_VERSION}); it runs when the
	 * stored version is below its gate and returns true only once its work is
	 * complete, so the stored version advances to its gate only then.
	 *
	 * 1.0.1: rewrite the private-storage guard files, whose `.htaccess` gained a
	 * mod_rewrite deny for OpenLiteSpeed (which ignores `Require`/`Deny`). An
	 * in-place update fires no activation hook, so without this step an updated
	 * site keeps the authz-only guard. protect_all_dirs() rewrites only files
	 * whose content differs.
	 *
	 * Known gap, accepted: the step returns true even when a guard write fails
	 * (no direct filesystem, a refused put_contents()), so such a site is stamped
	 * and not retried. Returning false would re-run the filesystem pass on every
	 * administrator page load until it succeeds, which PF-F22-1 removed from the
	 * request path. On Apache that site keeps a guard that works; elsewhere Site
	 * Health measures the folder and gives the root-.htaccess and nginx rules,
	 * and a reactivation rewrites the guards.
	 *
	 * @return array<string,callable():bool>
	 */
	private static function migration_steps(): array {
		return array(
			'1.0.1' => static function (): bool {
				// Only a site stamped below this gate was activated on a 1.0.0 build
				// and holds its guard. A site with no stamp, or one this pass just
				// stamped current, has only guards dir() wrote with current content.
				$stored = get_option( 'dpma_db_version' );
				if ( is_string( $stored ) && version_compare( $stored, '1.0.1', '<' ) ) {
					Private_Storage::protect_all_dirs();
				}
				return true;
			},
		);
	}

	/**
	 * Seed the default document types and FAQ categories (F-S22-02).
	 *
	 * Run from activate(), once the taxonomies are registered. The names are
	 * translated in the site locale, and each flag is set only once every default
	 * term of its taxonomy exists, so a refused insert is retried on the next
	 * activation. A default term is a convenience, not a schema invariant.
	 *
	 * A taxonomy the plugin adopted (registered first by WordPress, the theme or
	 * another plugin) belongs to someone else, so nothing is written into it and
	 * its flag stays unset, as before.
	 *
	 * Runs in the system context (activation): there is no request to check a
	 * capability against.
	 *
	 * @return void
	 */
	private static function seed_default_terms(): void {
		$types_due = ! get_option( 'dpma_default_types_created' ) && CPT_Manager::registered_by_plugin( 'taxonomy', Content_Keys::document_type() );
		$faqs_due  = ! get_option( 'dpma_default_faq_categories_created' ) && CPT_Manager::registered_by_plugin( 'taxonomy', Content_Keys::faq_category() );
		if ( ! $types_due && ! $faqs_due ) {
			return;
		}

		// The site's language, not the language of whoever triggered the run.
		$switched = switch_to_locale( get_locale() );
		try {
			if ( $types_due ) {
				$taxonomy = Content_Keys::document_type();
				$defaults = array(
					'policy'    => __( 'Policy', 'dantian-policy-management' ),
					'procedure' => __( 'Procedure', 'dantian-policy-management' ),
					'guide'     => __( 'Guide', 'dantian-policy-management' ),
					'form'      => __( 'Form', 'dantian-policy-management' ),
				);
				// block_document_type_creation refuses inserts outside the Settings
				// handlers; the seeder is a trusted internal caller.
				$seeded = CPT_Manager::while_allowing_document_type_creation(
					static fn(): bool => self::seed_terms( $taxonomy, $defaults )
				);
				if ( true === $seeded ) {
					update_option( 'dpma_default_types_created', true );
				}
			}

			if ( $faqs_due ) {
				$taxonomy = Content_Keys::faq_category();
				$defaults = array(
					'technical'       => __( 'Technical', 'dantian-policy-management' ),
					'policy'          => __( 'Policy Questions', 'dantian-policy-management' ),
					'getting-started' => __( 'Getting Started', 'dantian-policy-management' ),
					'compliance'      => __( 'Compliance', 'dantian-policy-management' ),
				);
				if ( self::seed_terms( $taxonomy, $defaults ) ) {
					update_option( 'dpma_default_faq_categories_created', true );
				}
			}
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Insert each default term a taxonomy is missing.
	 *
	 * @param string               $taxonomy Taxonomy key, one this plugin registered.
	 * @param array<string,string> $defaults Term name by slug.
	 * @return bool True when every default slug existed or was inserted.
	 */
	private static function seed_terms( string $taxonomy, array $defaults ): bool {
		$complete = true;
		foreach ( $defaults as $slug => $name ) {
			if ( term_exists( $slug, $taxonomy ) ) {
				continue;
			}
			// An array on success, a WP_Error when the insert was refused.
			$complete = ! is_wp_error( wp_insert_term( $name, $taxonomy, array( 'slug' => $slug ) ) ) && $complete;
		}
		return $complete;
	}

	/**
	 * D-12: index the existing event-log entries under the upgrade lock.
	 *
	 * Reentrant inside maybe_upgrade()'s hold. The cursor is re-read fresh once the lock is held, and every batch shares
	 * this request's migration budget and renews the lock
	 * ({@see claim_migration_batch()}).
	 *
	 * @return bool True once every entry is indexed (marker written).
	 */
	private static function run_event_subjects_backfill(): bool {
		global $wpdb;

		self::load_event_log();
		if ( false !== get_option( Event_Log::SUBJECTS_READY_OPTION, false ) ) {
			return true;
		}

		// The tables come from create_tables(), which retries a refused build
		// at most hourly; nothing is indexed, and nothing trusted, until both
		// exist, and inside the retry window the step costs no query.
		if ( time() < (int) get_option( 'dpma_schema_retry_after', 0 ) ) {
			return false;
		}
		if ( ! self::table_is_built( $wpdb->prefix . Event_Log::SUBJECTS_TABLE_SUFFIX ) || ! self::table_is_built( $wpdb->prefix . Event_Log::TABLE_SUFFIX ) ) {
			return false;
		}

		$done = false;
		$ran  = self::with_upgrade_lock(
			static function () use ( &$done ): void {
				self::forget_cached_options( array( Event_Log::SUBJECTS_CURSOR_OPTION ) );
				$done = Event_Log::backfill_subjects(
					static function (): bool {
						return self::claim_migration_batch();
					}
				);
			}
		);
		return $ran && $done;
	}

	/**
	 * The subject-index backfill, for an install with no
	 * `dpma_event_subjects_ready` marker — a fresh install (nothing to index, one
	 * batch), or one whose index stopped being trusted
	 * (Event_Log::invalidate_subject_index()).
	 *
	 * @return void
	 */
	private static function maybe_backfill_event_subjects(): void {
		self::load_event_log();
		if ( Upgrade_State::event_subjects_ready() ) {
			return;
		}
		self::run_event_subjects_backfill();
	}

	/**
	 * Whether a migrator may run its next batch in this request.
	 *
	 * The first batch of a request always runs; every later one is checked
	 * against the request's shared deadline. The upgrade lock is renewed
	 * before every batch, the first included, and a holder that lost it stops.
	 *
	 * @return bool
	 */
	private static function claim_migration_batch(): bool {
		if ( null === self::$request_deadline ) {
			/**
			 * Filters the wall-clock budget, in seconds, that every resumable
			 * upgrade step shares in one request (the first batch always runs).
			 *
			 * One budget covers every upgrade step that works in batches, so a
			 * slow host can lower it and a fast one raise it.
			 *
			 * @since 1.0.0
			 *
			 * @param float $seconds Budget in seconds. Default 5.0.
			 */
			self::$request_deadline = microtime( true ) + (float) apply_filters( 'dpma_upgrade_batch_budget_seconds', 5.0 );
		}
		if ( (int) self::$request_batches > 0 && microtime( true ) >= self::$request_deadline ) {
			return false;
		}
		if ( ! self::still_holds_upgrade_lock() ) {
			return false;
		}
		self::$request_batches = (int) self::$request_batches + 1;
		return true;
	}

	/**
	 * Load the event log, whose subject index maybe_upgrade() builds. The
	 * Activator also runs on activation, before the plugin's own bootstrap.
	 *
	 * @return void
	 */
	private static function load_event_log(): void {
		require_once __DIR__ . '/class-event-log.php';
	}

	/**
	 * Run the pending migration steps and report how far the version may advance.
	 *
	 * Pure with respect to the stored version — it never writes it; the caller
	 * stamps the return value. Runs each step whose gate is above `$from`, in
	 * ascending gate order (key order is ignored), and STOPS at the first step
	 * that returns false: steps never run out of order and never skip past an
	 * incomplete one. Returns the highest gate whose step and every earlier
	 * pending step completed, or `$from` when none did.
	 *
	 * Public so add-on and later migration work registers on the same contract
	 * (a step is just a gate and a callable returning bool).
	 *
	 * @param string                        $from  Stored version before this run.
	 * @param array<string,callable():bool> $steps Gate => step.
	 * @return string Version the stored value may advance to.
	 */
	public static function run_migration_steps( string $from, array $steps ): string {
		uksort(
			$steps,
			static function ( $a, $b ): int {
				return version_compare( (string) $a, (string) $b );
			}
		);

		$reached = $from;
		foreach ( $steps as $gate => $step ) {
			$gate = (string) $gate;
			if ( ! version_compare( $from, $gate, '<' ) ) {
				continue;
			}
			if ( true !== (bool) $step() ) {
				break;
			}
			$reached = $gate;
		}

		return $reached;
	}

	/**
	 * Which of the given tables do not exist.
	 *
	 * Called right after create_tables(), so an absent table is a refused build.
	 *
	 * @param string[] $tables Full table names (with prefix).
	 * @return string[] The ones not found.
	 *
	 * @phpstan-impure Reads the live table catalogue, so a second call after create_tables() can answer differently.
	 */
	private static function missing_tables( array $tables ): array {
		return array_values(
			array_filter(
				$tables,
				static function ( string $table ): bool {
					return ! self::table_is_built( $table );
				}
			)
		);
	}

	/**
	 * Record the plugin tables that exist, for the schema version now running.
	 *
	 * The helper dpma_owned_table_exists() answers "yes" without a query for a table named in
	 * this autoloaded stamp while the stamp's version is DPMA_DB_VERSION (F-S40-02),
	 * so the view, search and PDF-download paths no longer run SHOW TABLES on every
	 * request. Only tables seen to exist are named, so a missing table is never
	 * vouched for: it falls back to the probe.
	 *
	 * @param string[] $tables Full table names (with prefix) that exist.
	 * @return void
	 */
	private static function stamp_verified_tables( array $tables ): void {
		$tables = array_values( array_unique( array_map( 'strval', $tables ) ) );

		if ( array() === $tables ) {
			return;
		}

		update_option(
			self::VERIFIED_TABLES_OPTION,
			array(
				'version' => self::DB_VERSION,
				'tables'  => $tables,
			),
			true
		);
	}

	/**
	 * Whether a table of exactly this name exists right now.
	 *
	 * The helper dpma_table_exists() memoises positive answers for the request,
	 * and a schema probe must read the live catalogue, so this asks it for a
	 * fresh probe: the same SHOW TABLES, neither reading nor writing the memo.
	 *
	 * @param string $table Full table name (with prefix).
	 * @return bool
	 */
	private static function table_is_built( string $table ): bool {
		return dpma_table_exists( $table, true );
	}

	/**
	 * Admin notice: this database was migrated by a newer release (F-S1-01).
	 *
	 * Hooked by maybe_upgrade() on every admin load while the stamp stays above
	 * this build, so it lasts until the newer release is reinstalled.
	 *
	 * @return void
	 */
	public static function newer_schema_notice(): void {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-error"><p>'
			. esc_html(
				sprintf(
					/* translators: 1: database schema version stored on this site, 2: schema version this release supports. */
					__( 'Dantian Policy Management: this site\'s database was upgraded by a newer version of the plugin (schema %1$s; this version supports %2$s). This version does not run its upgrades over it. Reinstall the newer version.', 'dantian-policy-management' ),
					Schema_Stamp::version(),
					self::DB_VERSION
				)
			)
			. '</p></div>';
	}

	/**
	 * One-time: mark small, hot-path flag/config options as autoloaded so their
	 * every-request get_option() reads are served from the single alloptions
	 * bootstrap query instead of a per-request DB hit.
	 *
	 * These options are read on `init` / `wp_enqueue_scripts` / `admin_notices` on
	 * every request but were created lazily (non-autoloaded, or absent), leaking one
	 * DB query each per front-end view and admin page. Self-guarded by its own
	 * autoloaded flag (independent of DB_VERSION), so it runs exactly once on both
	 * fresh installs and upgrades.
	 *
	 * PERF-F18 (perf audit 2026-08-12) — reachability, which is why this is
	 * public and called from two places rather than one.
	 *
	 * It used to be called ONLY from maybe_upgrade(), which is hooked on
	 * `admin_init`. That gate is correct for schema migrations (M-7: the front
	 * end must never pay for them) and this method inherited it purely because
	 * it was appended to the same "runs once on upgrade" method. The two
	 * concerns have opposite requirements — migrations must not run on the
	 * front end; this seeding must run BEFORE the front end can benefit from
	 * it — so adjacency in one method was mistaken for shared lifecycle.
	 *
	 * The consequence was that a WP-CLI activation (no admin_init) and a
	 * frontend-only site where "admins rarely log in" (the exact scenario
	 * Cron::maybe_schedule_once() is designed around) might never run it at
	 * all, leaving enqueue_frontend_assets() paying two uncached SELECTs for
	 * the brand colours on every front-end request — the precise cost commit
	 * 07c67ef3 was written to remove, silently un-removed for a whole install
	 * class.
	 *
	 * Now called from activate() (fresh installs, CLI or UI) and from `init`
	 * (existing installs, front end included), mirroring the self-heal shape
	 * Cron::maybe_schedule_once() already uses. The steady-state cost is one
	 * read of the autoloaded sentinel out of the alloptions array — zero
	 * queries — because the guard option is itself autoloaded.
	 *
	 * @return void
	 */
	public static function maybe_autoload_hot_options(): void {
		if ( get_option( 'dpma_autoload_flags_v5' ) ) {
			return;
		}

		// name => default value used ONLY when the option does not already exist.
		// The taxonomy keys come first; their defaults come from Content_Keys.
		$hot_options = array();
		foreach ( Content_Keys::options() as $option ) {
			if ( Content_Keys::KIND_TAXONOMY === Content_Keys::kind_of( $option ) ) {
				$hot_options[ $option ] = Content_Keys::default_for( $option );
			}
		}
		$hot_options += array(
			'dpma_cron_bootstrapped'            => 0,
			'dpma_enable_regulatory_frameworks' => false,
			'dpma_portal_page_map'              => array(),
			'dpma_enable_dark_mode'             => false,
			'dpma_rewrite_flush_needed'         => 0,
			'dpma_rewrite_selfheal_throttle'    => 0, // G-1: self-heal throttle, read on every init in maybe_flush_portal_rewrite_rules().
			'dpma_setup_complete'               => false,
			'dpma_setup_notice_dismissed'       => false, // read on admin_notices (setup_notice) alongside dpma_setup_complete.
			'dpma_enable_version_approval'      => false, // read on every admin page (add_menu_pages).
			'dpma_annual_compliance_date'       => '',    // read on every admin_init (schedule_events).
			'dpma_brand_colour_primary'         => '',    // F-2: read in enqueue_frontend_assets on every front-end request.
			'dpma_brand_colour_secondary'       => '',    // F-2: read in enqueue_frontend_assets on every front-end request.
			'dpma_readtime_telemetry_enabled'   => false, // F-S37-03: read on every document view (the hub's read-time hook) and in the ack form.
			'dpma_faq_feedback_store_ip'        => false, // S46-01: read on every page with the feedback widget (its collection notice).
			'dpma_search_log_user_id'           => false, // S56-02: read on every search-box render (the logging notice).
		);

		foreach ( $hot_options as $name => $default ) {
			if ( null === get_option( $name, null ) ) {
				add_option( $name, $default ); // add_option defaults to autoload = 'yes'.
			} else {
				wp_set_option_autoload( $name, true ); // WP 6.4+ (plugin floor is 6.7).
			}
		}

		// F7-06: dpma_db_version is read on every request (Schema_Stamp: the
		// upgrade fast path). It is autoloaded only if it exists — creating it
		// here would stamp a schema version nothing has earned.
		if ( false !== get_option( 'dpma_db_version' ) ) {
			wp_set_option_autoload( 'dpma_db_version', true );
		}

		add_option( 'dpma_autoload_flags_v5', 1 ); // Autoloaded guard so this runs once.
	}

	/**
	 * Create custom database tables.
	 *
	 * @return string[] Full names (with prefix) of every table this build is
	 *                  responsible for, whether or not the host accepted it.
	 */
	private static function create_tables(): array {
		global $wpdb;

		$charset_collate = $wpdb->get_charset_collate();

		$acknowledgements_table = esc_sql( $wpdb->prefix . 'dpma_acknowledgements' );
		$search_logs_table      = esc_sql( $wpdb->prefix . 'dpma_search_logs' );
		$edit_suggestions_table = esc_sql( $wpdb->prefix . 'dpma_edit_suggestions' );
		$faq_feedback_table     = esc_sql( $wpdb->prefix . 'dpma_faq_feedback' );

		// acknowledged_at and expires_at both store UTC (A-M2) — the column type
		// carries no timezone of its own, so every writer and every reader of
		// this table must treat both columns as UTC.
		$sql_acknowledgements = "CREATE TABLE {$acknowledgements_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            document_id BIGINT UNSIGNED NOT NULL,
            version VARCHAR(50) NOT NULL,
            acknowledged_at DATETIME NOT NULL,
            expires_at DATETIME DEFAULT NULL,
            ip_address VARCHAR(45) DEFAULT NULL,
            custom_text TEXT DEFAULT NULL,
            role_at_ack VARCHAR(100) DEFAULT NULL,
            ack_source VARCHAR(32) DEFAULT NULL,
            content_hash_at_ack CHAR(64) DEFAULT NULL,
            dwell_seconds INT UNSIGNED DEFAULT NULL,
            scroll_pct TINYINT UNSIGNED DEFAULT NULL,
            comprehension_questions TEXT DEFAULT NULL,
            comprehension_answers TEXT DEFAULT NULL,
            comprehension_score TINYINT UNSIGNED DEFAULT NULL,
            delegated_by BIGINT UNSIGNED DEFAULT NULL,
            delegation_reason TEXT DEFAULT NULL,
            record_integrity_hash CHAR(64) DEFAULT NULL,
            document_title TEXT DEFAULT NULL,
            PRIMARY KEY (id),
            KEY user_document_idx (user_id, document_id),
            KEY document_version_idx (document_id, version),
            KEY expires_idx (expires_at),
            KEY role_at_ack_idx (role_at_ack),
            KEY ack_source_idx (ack_source),
            KEY acknowledged_idx (acknowledged_at, id),
            KEY document_acked_idx (document_id, acknowledged_at),
            KEY delegated_by_idx (delegated_by),
            KEY document_user_idx (document_id, user_id)
        ) {$charset_collate};";

		$sql_search_logs = "CREATE TABLE {$search_logs_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            query VARCHAR(255) NOT NULL,
            user_role VARCHAR(100) DEFAULT NULL,
            user_id BIGINT UNSIGNED DEFAULT NULL,
            result_count INT UNSIGNED NOT NULL DEFAULT 0,
            searched_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY query_idx (query(100)),
            KEY searched_at_idx (searched_at),
            KEY role_searched_idx (user_role, searched_at),
            KEY user_searched_idx (user_id, searched_at)
        ) {$charset_collate};";

		$sql_edit_suggestions = "CREATE TABLE {$edit_suggestions_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            document_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            suggested_content LONGTEXT NOT NULL,
            suggestion_note TEXT DEFAULT NULL,
            status ENUM('pending', 'approved', 'rejected') NOT NULL DEFAULT 'pending',
            created_at DATETIME NOT NULL,
            reviewed_at DATETIME DEFAULT NULL,
            reviewed_by BIGINT UNSIGNED DEFAULT NULL,
            review_note TEXT DEFAULT NULL,
            source_type VARCHAR(30) NOT NULL DEFAULT 'user',
            PRIMARY KEY (id),
            KEY document_status_idx (document_id, status),
            KEY user_idx (user_id),
            KEY status_idx (status),
            KEY reviewed_by_idx (reviewed_by)
        ) {$charset_collate};";

		$sql_faq_feedback = "CREATE TABLE {$faq_feedback_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            faq_id BIGINT UNSIGNED NOT NULL,
            content_type VARCHAR(20) NOT NULL DEFAULT 'faq',
            user_id BIGINT UNSIGNED DEFAULT NULL,
            ip_address VARCHAR(45) DEFAULT NULL,
            is_helpful TINYINT(1) NOT NULL,
            feedback_text TEXT DEFAULT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY faq_id (faq_id),
            KEY content_type (content_type),
            KEY created_at (created_at),
            KEY user_id (user_id),
            KEY faq_created_idx (faq_id, created_at)
        ) {$charset_collate};";

		$view_logs_table = $wpdb->prefix . 'dpma_view_logs';

		$sql_view_logs = "CREATE TABLE {$view_logs_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED DEFAULT 0,
            user_role VARCHAR(100) DEFAULT '',
            viewed_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY viewed_at_idx (viewed_at),
            KEY post_viewed_idx (post_id, viewed_at),
            KEY role_viewed_idx (user_role, viewed_at),
            KEY user_id_idx (user_id, viewed_at)
        ) {$charset_collate};";

		$pdf_downloads_table = $wpdb->prefix . 'dpma_pdf_downloads';

		$sql_pdf_downloads = "CREATE TABLE {$pdf_downloads_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED DEFAULT 0,
            user_role VARCHAR(100) DEFAULT '',
            downloaded_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY post_id_idx (post_id),
            KEY user_role_idx (user_role),
            KEY downloaded_at_idx (downloaded_at),
            KEY user_downloaded_idx (user_id, downloaded_at)
        ) {$charset_collate};";

		// S3-2: version snapshots custom table. Stores full-content version history
		// so audit evidence is never lost. Postmeta stored max 10 snapshots and
		// serialised large content as a single blob — this table stores unlimited
		// snapshots efficiently with per-row indexing.
		$version_snapshots_table = $wpdb->prefix . 'dpma_version_snapshots';
		$sql_version_snapshots   = "CREATE TABLE {$version_snapshots_table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            post_id BIGINT UNSIGNED NOT NULL,
            version VARCHAR(50) NOT NULL,
            title TEXT NOT NULL,
            content LONGTEXT NOT NULL,
            excerpt TEXT DEFAULT NULL,
            content_hash CHAR(64) DEFAULT NULL,
            author BIGINT UNSIGNED DEFAULT 0,
            note TEXT DEFAULT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY post_id_idx (post_id),
            KEY post_version_idx (post_id, version(20)),
            KEY created_at_idx (created_at),
            KEY author_created_idx (author, created_at),
            KEY post_created_idx (post_id, created_at, id),
            KEY post_hash_idx (post_id, content_hash)
        ) {$charset_collate};";

		// D-9 / PF-F27-3: repeat-view throttle for the anonymous view-tracking
		// route on hosts without a persistent object cache (FAQ_Feedback::
		// check_view_throttle()). One row per (salted source hash, object),
		// upserted per view; expired rows are purged hourly. No user ID or IP
		// is stored — only a keyed one-way hash of the throttle source.
		$view_throttle_table = $wpdb->prefix . 'dpma_view_throttle';
		$sql_view_throttle   = "CREATE TABLE {$view_throttle_table} (
            source_hash CHAR(64) NOT NULL,
            object_id BIGINT UNSIGNED NOT NULL,
            expires_at DATETIME NOT NULL,
            PRIMARY KEY (source_hash, object_id),
            KEY expires_idx (expires_at)
        ) {$charset_collate};";

		// Table name => its CREATE statement: the one list of what this build is
		// responsible for. It drives dbDelta below AND is returned, so the check
		// that every table exists afterwards ({@see missing_tables()}) can never
		// disagree with what was built.
		$statements = array(
			$acknowledgements_table  => $sql_acknowledgements,
			$search_logs_table       => $sql_search_logs,
			$edit_suggestions_table  => $sql_edit_suggestions,
			$faq_feedback_table      => $sql_faq_feedback,
			$view_logs_table         => $sql_view_logs,
			$pdf_downloads_table     => $sql_pdf_downloads,
			$version_snapshots_table => $sql_version_snapshots,
			$view_throttle_table     => $sql_view_throttle,
		);

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		foreach ( $statements as $statement ) {
			dbDelta( $statement );
		}

		// P4 remediation (2026-05-18): the Event_Log class was previously
		// defined with a maybe_create_table() entry point that was NEVER
		// called. Every Event_Log::info()/error()/security_event() call
		// silently fell through to the WP_DEBUG_LOG fallback, masking the
		// fact that the structured table never existed. Wiring creation
		// here brings the audit trail under the same dbDelta-managed
		// lifecycle as every other custom table.
		$tables   = array_keys( $statements );
		\Dpma\Event_Log::maybe_create_table();
		$tables[] = $wpdb->prefix . \Dpma\Event_Log::TABLE_SUFFIX;
		$tables[] = $wpdb->prefix . \Dpma\Event_Log::SUBJECTS_TABLE_SUFFIX;

		return $tables;
	}

	/**
	 * Set default plugin options
	 */
	private static function set_default_options(): void {
		$defaults = array();
		foreach ( Content_Keys::options() as $option ) {
			$defaults[ $option ] = Content_Keys::default_for( $option );
		}
		$defaults += array(
			'dpma_ack_default_period'    => 365,
			// F-S14-03 follow-up — the audience size limit (Settings → Acknowledgements).
			\Dpma\Audience::OPTION_MAX_USERS => \Dpma\Audience::DEFAULT_MAX_AUDIENCE_USERS,
			'dpma_ack_reminder_days'     => array( 30, 7, 1 ),
			'dpma_enable_ack_system'     => true,
			'dpma_enable_versioning'     => true,
			// 'dpma_enable_search_logging' is seeded by seed_fresh_install_defaults()
			// only (PV-F-S21-05): seeded true here, the fresh-install off value
			// written after this would be a no-op.
			'dpma_enable_view_logging'   => true,
			'dpma_enable_suggestions'    => false,
			'dpma_enable_page_gating'    => false,
			'dpma_email_from_name'       => get_bloginfo( 'name' ),
			// 'dpma_email_from_address' is deliberately NOT seeded: the
			// site administrator's personal address is not the plugin's sender. Empty means plugin
			// mail carries no From header and wp_mail() applies WordPress's own default sender.
		);

		foreach ( $defaults as $option => $value ) {
			if ( false === get_option( $option ) ) {
				add_option( $option, $value );
			}
		}
	}

	/**
	 * The capability grant ledger: the schema version that introduced a grant =>
	 * role => the capabilities it granted (F-S16-01).
	 *
	 * Grants are additive per version, never re-asserted. A site receives an
	 * entry once, on the upgrade (or activation) that first finds its schema
	 * version below the entry's; from then on the role belongs to the operator,
	 * so a capability removed from it stays removed across every later upgrade.
	 * To give existing sites a new capability, add an entry keyed by the
	 * DB_VERSION that ships it. Never edit an existing entry: a site past its
	 * version would never see the change.
	 *
	 * `1.0.0` is the baseline every fresh install receives on activation. The
	 * Policy Auditor role is created only by the entry that introduced it
	 * ({@see AUDITOR_ROLE_SINCE}).
	 *
	 * @return array<string,array<string,string[]>>
	 */
	private static function capability_grants(): array {
		$administrator = array(
			// F-10: dpma_* capabilities — these are what the
			// admin menu, permission_callbacks, and render guards check post-F-10.
			'dpma_manage_settings',
			'dpma_manage_acknowledgements',
			'dpma_view_acknowledgements',
			'dpma_view_analytics',
			'dpma_approve_edits',
			// Read access is decided by Visibility::user_can_view(); this is
			// its audit-bypass capability.
			'dpma_view_all_documents',
		);
		// G12 — the auditor role: read-only access to documents,
		// acknowledgements, KPI overview, frameworks, attestation export.
		// No edit/admin/settings rights. Hand auditor credentials to an
		// external reviewer without exposing your config.
		$auditor = array(
			'read',
			'dpma_view_analytics',
			'dpma_view_acknowledgements',
			'dpma_view_all_documents',
		);

		// G15 — saved-selector distribution lists. The full set of auto-generated
		// CPT primitive caps for administrators, so the User Lists admin menu and
		// edit screen are reachable, and the read-only subset for the auditor.
		// Auto-generated caps (rather than custom names) avoid the map_meta_cap
		// recursion trap caused by overlapping cap_type override values.
		if ( class_exists( '\\Dpma\\User_List' ) ) {
			$administrator = array_merge( $administrator, \Dpma\User_List::get_full_caps() );
			$auditor       = array_merge( $auditor, \Dpma\User_List::get_read_caps() );
		}

		// F-S15-01: the Document and FAQ types carry their own capability type
		// ({@see CPT_Manager::content_capabilities()}), granted to the roles that
		// edit documents.
		$content = CPT_Manager::content_capabilities();

		return array(
			self::AUDITOR_ROLE_SINCE => array(
				'administrator' => array_merge( $administrator, $content ),
				'editor'        => array_merge( array( 'dpma_approve_edits' ), $content ),
				'dpma_auditor'  => $auditor,
			),
		);
	}

	/**
	 * The ledger version that introduced the Policy Auditor role.
	 */
	private const AUDITOR_ROLE_SINCE = '1.0.0';

	/**
	 * The newest schema version whose ledger entries this site has certainly
	 * received ({@see capability_grants()}).
	 *
	 * No stamp (a fresh install, or a site WordPress never activated this plugin
	 * on, such as a new subsite) never ran the ledger: it receives all of it. Otherwise it is the stored version,
	 * or `dpma_schema_built_for` when that is newer: the upgrade gate granted the
	 * entries up to that DB_VERSION while a resumable step held the stored
	 * version back (a newer release's marker, after a rollback, likewise means
	 * its larger ledger was granted).
	 *
	 * @param array{kind: string, version: string} $schema Schema_Stamp::classify().
	 * @return string
	 */
	private static function capability_floor( array $schema ): string {
		if ( Schema_Stamp::NONE === $schema['kind'] ) {
			return '0';
		}

		$floor = $schema['version'];
		$built = get_option( 'dpma_schema_built_for' );
		if ( is_string( $built ) && version_compare( $built, $floor, '>' ) ) {
			$floor = $built;
		}
		return $floor;
	}

	/**
	 * Grant the ledger entries newer than $floor, up to $through (F-S16-01).
	 *
	 * Only what is new to the site is granted, so a capability the operator
	 * removed from a role is never handed back by a later upgrade. A role that
	 * does not exist is skipped. The Policy Auditor role is created only when
	 * the entry that introduced it is in range: a site that deleted it keeps
	 * it deleted.
	 *
	 * @param string $floor   {@see capability_floor()}; '0' grants the whole ledger.
	 * @param string $through Newest entry to grant; a migration step passes its own gate.
	 * @return void
	 */
	private static function create_capabilities( string $floor, string $through = self::DB_VERSION ): void {
		// Every entry grants to Administrator: a site without that role has no
		// role model this ledger was written for.
		if ( ! get_role( 'administrator' ) ) {
			return;
		}

		if ( version_compare( self::AUDITOR_ROLE_SINCE, $floor, '>' ) ) {
			self::ensure_auditor_role();
		}

		foreach ( self::capability_grants() as $version => $grants ) {
			if ( version_compare( (string) $version, $floor, '>' ) && version_compare( (string) $version, $through, '<=' ) ) {
				self::grant( $grants );
			}
		}
	}

	/**
	 * Add each role's capabilities; a role that does not exist is skipped.
	 *
	 * @param array<string,string[]> $grants Role => capabilities.
	 * @return void
	 */
	private static function grant( array $grants ): void {
		foreach ( $grants as $role_name => $caps ) {
			$role = get_role( $role_name );
			if ( ! $role ) {
				continue;
			}
			foreach ( $caps as $cap ) {
				$role->add_cap( $cap );
			}
		}
	}

	/**
	 * Create the dpma_auditor role when it does not exist.
	 *
	 * Its capabilities come from the ledger ({@see capability_grants()}), as
	 * every other role's do; an existing role is left as it is.
	 */
	private static function ensure_auditor_role(): void {
		if ( null !== get_role( 'dpma_auditor' ) ) {
			return;
		}
		// Stored untranslated, as core stores its own role names: the display name
		// lands in wp_user_roles, so a gettext call here would freeze the
		// activating admin's locale into it for every user, permanently. Display
		// sites call translate_user_role(), which looks the name up in the
		// `default` domain, where a plugin role name is never found; F-S16-08:
		// Plugin::translate_role_name() answers it from this plugin's catalogue.
		add_role( 'dpma_auditor', 'Policy Auditor', array() );
	}
}
