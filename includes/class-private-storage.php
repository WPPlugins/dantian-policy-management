<?php
/**
 * Private file storage — the single sanctioned home for creating protected
 * upload subdirectories, minting unguessable file/dir names, and serving a
 * private file through a capability/ownership check.
 *
 * C-1: the plugin previously guarded its private upload dirs with an Apache
 * `.htaccess` "Deny from all". nginx (and IIS) ignore `.htaccess`, so on the
 * common production stack a file in those dirs is fetchable by direct URL. Do
 * NOT rely on `.htaccess` for genuinely private files. Two portable protections
 * replace it here:
 *
 *   1. Unguessable names so a file cannot be fetched by guessing its path even
 *      where the web server serves the uploads tree. Two shapes of this are in
 *      force across these dirs: a random token ({@see token()}) where the
 *      caller has no need to re-derive the name, and — where a caller DOES
 *      need to re-derive a name deterministically (e.g. a content-addressed
 *      cache key) — an HMAC of the derivation inputs keyed with `wp_salt()`.
 *      A derived name that is NOT salt-keyed is guessable from public inputs
 *      alone and does NOT satisfy this control (C-1, PDF output cache, fixed
 *      2026-08-20 — {@see \Dpma\PDF_Manager::pdf_cache_path()}).
 *   2. A capability-checked PHP reader ({@see serve()}) — the sanctioned way to
 *      expose a private file to a user *when a feature needs to*. It confines
 *      the request to the private base (no path traversal) and runs an
 *      authorize callback before streaming a byte.
 *
 * @package Dpma
 */

namespace Dpma;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/class-option-lock.php';

/*
 * NOTE — keep the ABSPATH guard above within the FIRST 50 LINES of this file.
 * Direct-file-access scanners read only the first 50 lines of a file
 * (`array_slice( $lines, 0, 50 )`) looking for it, so a guard that exists but
 * sits at line 51+ is reported as MISSING. Anything narrative belongs below
 * this point, not above it.
 *
 * State of play: these directories hold import sandboxes, the Dompdf font/PDF
 * cache, the work directories of the async jobs (`jobs/`) and (PRIV-24)
 * the original of each imported PDF whose text could not be read. No code path
 * emits a direct URL into them. Files handed to a user go through
 * {@see serve()}: the imported PDFs from File_Import::handle_pdf_download(),
 * which checks `edit_post` on the draft, and a finished job's output file from
 * Jobs_Rest::handle_download(), which checks the job type's `can_access()`.
 * Read control 2 as the rule for every feature that must hand a private file to
 * a user: route it through {@see serve()}; do not publish the upload URL. On
 * nginx/IIS a direct URL is a bearer token with no authorization behind it —
 * once it leaks (referrer, log, backup, share) the file is public forever.
 *
 * The `.htaccess`/`index.*` pair written by {@see protect_dir()} is retained as
 * Apache defence-in-depth only, never as the primary control.
 *
 * F-0: a checked door does nothing while the wall beside it is missing, so where
 * the bytes REST is decided here too. The folders in OUTSIDE_SUBDIRS (job output,
 * imported originals, import sandboxes) live outside the web root wherever a safe
 * place exists ({@see outside_parent()}), so no URL reaches them on any server.
 * Where none exists they stay under uploads, but only while this server is
 * measured refusing direct requests ({@see uploads_refused()}); otherwise work
 * that would write personal data does not start ({@see jobs_may_start()}) and
 * Site Health gives the two fixes. Location and permission to start are separate
 * decisions, so a job cannot change folders mid-run when a verdict expires.
 *
 * C-M3: {@see protect_all_dirs()} is called at activation (and on upgrade) so
 * these guard files are written up front instead of lazily on first feature
 * write, closing the timing gap between deploy and first use. This closes
 * only the *timing* of the Apache-only mechanism above — it does not make the
 * mechanism work on nginx/IIS.
 */

/**
 * Static utility for private upload storage.
 */
class Private_Storage {

	/**
	 * Guard `.htaccess`: Apache 2.4 (`Require all denied`) with a 2.2 fallback
	 * (F20-08), so neither form relies on mod_access_compat, plus a mod_rewrite
	 * deny for LiteSpeed. OpenLiteSpeed reads only rewrite rules from `.htaccess`
	 * and ignores `Require`/`Order`/`Deny`. On a live LiteSpeed site (edition
	 * unconfirmed) the authz-only guard served the canary, 2026-11-15; this
	 * rewrite form had not yet been seen to deny there (no restart). Source:
	 * https://docs.openlitespeed.org/config/rewriterules/ — OLS also loads a
	 * changed `.htaccess` only after a graceful restart, which is why Site Health
	 * and the readme give the root-`.htaccess` rule too.
	 */
	public const GUARD_HTACCESS = "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder allow,deny\n\tDeny from all\n</IfModule>\n<IfModule mod_rewrite.c>\n\tRewriteEngine On\n\tRewriteRule .* - [F,L]\n</IfModule>\n";

	/**
	 * Guard `web.config` for IIS, which ignores `.htaccess`: a URL Rewrite rule that
	 * answers 403 for anything in the folder. `<clear />` drops the rules the folder
	 * inherits, so a nested guard never repeats a parent's rule name (a duplicate
	 * is a configuration error). Without the URL Rewrite module IIS refuses the
	 * unknown section with a 500, which serves nothing either. Source:
	 * https://learn.microsoft.com/iis/extensions/url-rewrite-module/url-rewrite-module-configuration-reference
	 */
	public const GUARD_WEBCONFIG = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n\t<system.webServer>\n\t\t<rewrite>\n\t\t\t<rules>\n\t\t\t\t<clear />\n\t\t\t\t<rule name=\"dpma-deny\" stopProcessing=\"true\">\n\t\t\t\t\t<match url=\".*\" />\n\t\t\t\t\t<action type=\"CustomResponse\" statusCode=\"403\" statusReason=\"Forbidden\" statusDescription=\"Forbidden\" />\n\t\t\t\t</rule>\n\t\t\t</rules>\n\t\t</rewrite>\n\t</system.webServer>\n</configuration>\n";

	/**
	 * Free's uploads root, named for Free's own slug (WPORG §7). Every Free
	 * folder lives beneath it, so uninstall, the readme's nginx rule and Plugin
	 * Check all name exactly one path.
	 */
	public const ROOT = 'dantian-policy-management';

	/**
	 * Subdirectories of ROOT the plugin serves from; any other path is refused.
	 *
	 * @var string[]
	 */
	private const ALLOWED_SUBDIRS = array(
		'pdf-cache',
		'import-tmp',
		// PRIV-24: imported PDFs whose text could not be read (File_Import).
		'imports',
		// D-4: per-job work directories of the async job pipeline
		// (jobs/{dir token}/), served only through serve().
		'jobs',
	);

	/**
	 * The subdirectories that rest outside the web root when a place exists. The
	 * rest of ALLOWED_SUBDIRS stays under uploads: the PDF cache holds HMAC-named,
	 * unattributed renders (D0026).
	 *
	 * @var string[]
	 */
	private const OUTSIDE_SUBDIRS = array( 'jobs', 'imports', 'import-tmp' );

	/**
	 * The only files a guard-only folder may contain.
	 *
	 * @var string[]
	 */
	private const GUARD_FILES = array( '.htaccess', 'index.php', 'index.html', 'web.config' );

	/**
	 * Where the outside root was found (not autoloaded): parent, root, site (md5 of
	 * ABSPATH), the time it was checked, and prior_root: the earlier roots whose
	 * imported originals are still to be moved. A record whose `site` differs is
	 * another site's, copied here with the database, and is ignored.
	 */
	public const ROOT_OPTION = 'dpma_private_root';

	/**
	 * The last measured answer of the web server (not autoloaded): `served`
	 * (bool|null) and `at` (Unix time).
	 */
	public const VERDICT_OPTION = 'dpma_private_storage_verdict';

	/**
	 * The only folder name a prior root may have: the record is data, and it decides
	 * what gets read and deleted.
	 */
	private const PRIOR_ROOT_NAME = '/^dantian-policy-management-private-[a-f0-9]{10}$/';

	/**
	 * Seconds a measured verdict stays valid. Two days, so one missed daily check
	 * does not stop work.
	 */
	private const VERDICT_TTL = 172800;

	/**
	 * Seconds before a recorded "no safe place" is tried again.
	 */
	private const PARENT_RETRY = 86400;

	/**
	 * Depth cap for the containment walk before a recursive delete.
	 */
	private const MAX_DEPTH = 10;

	/**
	 * File mode for working and output files that hold personal data (rendered
	 * PDFs, packaged ZIPs, import files): owner read/write, group read, no access
	 * for other local accounts. Not 0600: a WP-CLI cron run under another user in
	 * the same group must still read a file a web request wrote, or the queued job
	 * stalls. Applied only when the filesystem method is `direct`; the guard files
	 * stay at FS_CHMOD_FILE, since the web server must read `.htaccess`.
	 *
	 * @since 1.0.0
	 */
	public const PRIVATE_FILE_MODE = 0640;

	/**
	 * Folder mode outside the web root: wp_mkdir_p() copies its parent's mode,
	 * which under a 0755 or 1777 parent would let other local accounts in. The
	 * group keeps access for the same reason as PRIVATE_FILE_MODE.
	 *
	 * @since 1.0.0
	 */
	public const PRIVATE_DIR_MODE = 0750;

	/**
	 * Whether the fallback from PRIVATE_FILE_MODE was already logged this request.
	 *
	 * @var bool
	 */
	private static bool $mode_fallback_logged = false;

	/**
	 * Per-request memo of directories dir() has already created and guarded, so
	 * a cached-PDF hit does not stat three guard files on every download.
	 *
	 * @var array<string,string>
	 */
	private static array $ready = array();

	/**
	 * Per-request memo of {@see outside_parent()}; null until it has been worked out.
	 *
	 * @var string|null
	 */
	private static ?string $parent = null;

	/**
	 * Why the configured parent (constant or filter) was ignored this request, ''
	 * when it was not. One of the candidate_fault() codes.
	 *
	 * @var string
	 */
	private static string $rejected = '';

	/**
	 * Absolute path to the uploads base directory (no trailing slash), or '' on
	 * failure.
	 *
	 * @return string
	 */
	private static function uploads_base(): string {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}
		return untrailingslashit( $uploads['basedir'] );
	}

	/**
	 * Absolute path to Free's root (trailing slash), without creating anything,
	 * or '' when the uploads directory is unavailable.
	 *
	 * @return string
	 */
	public static function base_dir(): string {
		$base = self::uploads_base();
		return '' === $base ? '' : trailingslashit( $base ) . self::ROOT . '/';
	}

	/**
	 * The verified folder outside the web root that private roots are created in,
	 * or '' when there is none.
	 *
	 * First usable wins: the DPMA_PRIVATE_DIR constant, the parent of the web root,
	 * the parent of ABSPATH. A run with no DOCUMENT_ROOT (WP-CLI, system cron)
	 * cannot prove a sibling of the web root is safe, so it only reuses the stored
	 * record and never chooses. The result passes through
	 * `dpma_private_storage_parent`.
	 *
	 * @since 1.0.0
	 *
	 * @return string Real path without a trailing slash, or ''.
	 */
	public static function outside_parent(): string {
		if ( null === self::$parent ) {
			self::$parent = self::resolve_parent( false );
		}
		return self::$parent;
	}

	/**
	 * Work the parent out again now, even when a recent "no safe place" is on
	 * record. For Site Health, where the operator goes after changing something.
	 *
	 * @since 1.0.0
	 *
	 * @return string See {@see outside_parent()}.
	 */
	public static function retry_outside_parent(): string {
		self::$ready  = array();
		self::$parent = self::resolve_parent( true );
		return self::$parent;
	}

	/**
	 * Why a configured parent was ignored, for Site Health: `not_writable`,
	 * `not_direct`, `inside_web_root`, `subfolder_install`, `not_allowed`, or ''.
	 *
	 * @since 1.0.0
	 *
	 * @return string
	 */
	public static function rejected_parent_fault(): string {
		self::outside_parent();
		return self::$rejected;
	}

	/**
	 * A plugin's private root outside the web root, without creating anything. The
	 * hash only separates sites sharing a parent; it is not a secret. The caller
	 * owns its folder: this only says where it goes.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug Plugin slug.
	 * @return string Absolute path with a trailing slash, or '' when there is no outside parent.
	 */
	public static function outside_root_for( string $slug ): string {
		$parent = self::outside_parent();
		return '' === $parent || 1 !== preg_match( '/^[a-z0-9-]+$/', $slug ) ? '' : self::root_under( $parent, $slug );
	}

	/**
	 * The absolute path of a location inside private storage, for the root its first
	 * segment rests in. Creates nothing.
	 *
	 * @since 1.0.0
	 *
	 * @param string $relative Relative path beginning with an ALLOWED_SUBDIRS name, e.g. 'jobs/<token>/<file>'.
	 * @return string Absolute path without a trailing slash, or '' when it is not a private location.
	 */
	public static function path_for( string $relative ): string {
		$relative = trim( str_replace( '\\', '/', $relative ), '/' );
		$segments = explode( '/', $relative );
		if ( ! in_array( $segments[0], self::ALLOWED_SUBDIRS, true ) ) {
			return '';
		}
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return '';
			}
		}

		$root = self::root_of( $segments[0] );
		return '' === $root ? '' : $root . $relative;
	}

	/**
	 * Where a stored relative path rests now: its current location, or an old one
	 * (a prior root, or uploads) while the move has not reached it. Originals are
	 * durable, so a lookup has to keep working through the move.
	 *
	 * @since 1.0.0
	 *
	 * @param string $relative Relative path, as for {@see path_for()}.
	 * @return string Absolute path of a file that exists, or ''.
	 */
	public static function located_path( string $relative ): string {
		$path = self::path_for( $relative );
		if ( '' === $path ) {
			return '';
		}
		if ( file_exists( $path ) ) {
			return $path;
		}
		$relative = trim( str_replace( '\\', '/', $relative ), '/' );
		foreach ( self::prior_roots() as $prior ) {
			if ( file_exists( $prior . '/' . $relative ) ) {
				return $prior . '/' . $relative;
			}
		}
		$old = self::base_dir() . $relative;
		return file_exists( $old ) ? $old : '';
	}

	/**
	 * Whether this server was measured refusing direct requests for the uploads
	 * folder within VERDICT_TTL. A check that could not be made proves nothing, so
	 * only a fresh `false` counts.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function uploads_refused(): bool {
		$verdict = get_option( self::VERDICT_OPTION, array() );
		return self::has_fresh_verdict() && is_array( $verdict ) && false === $verdict['served'];
	}

	/**
	 * Whether work that writes personal data may start here: the files will rest
	 * outside the web root, or the server refuses requests for the uploads folder.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public static function jobs_may_start(): bool {
		return '' !== self::outside_parent() || self::uploads_refused();
	}

	/**
	 * Measure the server now and keep the answer. A check that could not be made
	 * proves nothing, so it does not replace a verdict that is still fresh: one
	 * failed loopback does not stop work the last good measurement allows.
	 *
	 * Makes a loopback request (up to 5 s): Site Health, cron or a work start only,
	 * never a page render.
	 *
	 * @since 1.0.0
	 *
	 * @return bool|null See {@see probe_web_reachability()}.
	 */
	public static function refresh_storage_verdict(): ?bool {
		$served = self::probe_web_reachability();
		if ( null !== $served || ! self::has_fresh_verdict() ) {
			update_option(
				self::VERDICT_OPTION,
				array(
					'served' => $served,
					'at'     => time(),
				),
				false
			);
		}
		return $served;
	}

	/**
	 * Before work that writes personal data: measure the server once when nothing
	 * else settles where the files may rest. Run this outside any lock; the probe
	 * can take five seconds. {@see jobs_may_start()} then gives the answer.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function measure_if_unsettled(): void {
		if ( '' === self::outside_parent() && ! self::has_fresh_verdict() ) {
			self::refresh_storage_verdict();
		}
	}

	/**
	 * The refusal for work {@see jobs_may_start()} will not allow.
	 *
	 * @since 1.0.0
	 *
	 * @return \WP_Error
	 */
	public static function unsafe_storage_error(): \WP_Error {
		return new \WP_Error(
			'dpma_job_storage_unsafe',
			__( 'This task was not started because this server could open its files by web address. An administrator can fix this: see Tools → Site Health.', 'dantian-policy-management' ),
			array( 'status' => 503 )
		);
	}

	/**
	 * Whether a measured answer (served or refused, not "could not check") is
	 * within VERDICT_TTL.
	 *
	 * @return bool
	 */
	private static function has_fresh_verdict(): bool {
		$verdict = get_option( self::VERDICT_OPTION, array() );
		return is_array( $verdict )
			&& is_bool( $verdict['served'] ?? null )
			&& (int) ( $verdict['at'] ?? 0 ) > time() - self::VERDICT_TTL;
	}

	/**
	 * Absolute path of the root a top-level folder rests in (trailing slash), or ''.
	 *
	 * @param string $top An ALLOWED_SUBDIRS name.
	 * @return string
	 */
	private static function root_of( string $top ): string {
		if ( in_array( $top, self::OUTSIDE_SUBDIRS, true ) ) {
			$outside = self::outside_root_for( self::ROOT );
			if ( '' !== $outside ) {
				return $outside;
			}
		}
		return self::base_dir();
	}

	/**
	 * The name a plugin's private root has under a parent.
	 *
	 * @param string $folder Parent folder, no trailing slash.
	 * @param string $slug   Plugin slug.
	 * @return string Absolute path with a trailing slash.
	 */
	private static function root_under( string $folder, string $slug ): string {
		return trailingslashit( $folder ) . $slug . '-private-' . substr( md5( ABSPATH . get_current_blog_id() ), 0, 10 ) . '/';
	}

	/**
	 * Work out the outside parent from the stored record, the configuration and,
	 * in a web request, the candidates.
	 *
	 * @param bool $retry Try the candidates even though "no safe place" was recorded recently.
	 * @return string
	 */
	private static function resolve_parent( bool $retry ): string {
		self::$rejected = '';

		$record     = self::stored_root();
		$kept       = (string) ( $record['parent'] ?? '' );
		$configured = defined( 'DPMA_PRIVATE_DIR' ) ? untrailingslashit( (string) constant( 'DPMA_PRIVATE_DIR' ) ) : '';
		$web_root   = self::web_root();

		$settled = '' !== $kept && '' === self::access_fault( $kept ) && ( '' === $configured || $configured === $kept );
		$due     = null === $record || '' !== $kept || '' !== $configured || $retry
			|| (int) $record['checked'] <= time() - self::PARENT_RETRY;

		$parent = $settled ? $kept : '';
		if ( ! $settled && '' !== $web_root && $due ) {
			$parent = self::choose_parent( $configured, $web_root );
			self::store_root( $parent );
		} elseif ( ! $settled && '' === $web_root && '' !== $kept && '' === self::access_fault( $kept ) ) {
			$parent = $kept; // A new constant waits for a run that can prove it.
		}

		/**
		 * Filters the folder outside the web root that private files are kept in.
		 *
		 * Return '' to keep them under uploads (only while the server refuses direct
		 * requests). A path that fails the same tests as the built-in candidates is
		 * ignored, and Site Health says so.
		 *
		 * @since 1.0.0
		 *
		 * @param string $parent Verified folder, or '' when none was found.
		 */
		$filtered = apply_filters( 'dpma_private_storage_parent', $parent );
		$filtered = is_string( $filtered ) ? untrailingslashit( $filtered ) : '';
		if ( '' === $filtered || $filtered === $parent ) {
			return $filtered;
		}

		$fault = self::candidate_fault( $filtered );
		if ( '' !== $fault ) {
			self::$rejected = $fault;
			return $parent;
		}
		$real = untrailingslashit( wp_normalize_path( (string) realpath( $filtered ) ) );
		self::store_root( $real );
		return $real;
	}

	/**
	 * The first candidate that passes every test, or ''. A constant that fails is
	 * remembered for Site Health and the built-in candidates are tried.
	 *
	 * @param string $configured The constant's value, or ''.
	 * @param string $web_root   Real path of the web root.
	 * @return string
	 */
	private static function choose_parent( string $configured, string $web_root ): string {
		if ( '' !== $configured ) {
			$fault = self::candidate_fault( $configured );
			if ( '' === $fault ) {
				return untrailingslashit( wp_normalize_path( (string) realpath( $configured ) ) );
			}
			self::$rejected = $fault;
		}

		$abspath = realpath( ABSPATH );
		foreach ( array(
			array( dirname( $web_root ), false ),
			array( false === $abspath ? '' : dirname( $abspath ), true ),
		) as $candidate ) {
			if ( '' !== $candidate[0] && '' === self::candidate_fault( $candidate[0], $candidate[1] ) ) {
				return untrailingslashit( wp_normalize_path( (string) realpath( $candidate[0] ) ) );
			}
		}
		return '';
	}

	/**
	 * Why a candidate may not hold private files, or '' when it may.
	 *
	 * @param string $path          Candidate folder.
	 * @param bool   $abspath_based Whether this is the parent of ABSPATH.
	 * @return string `not_allowed`, `not_writable`, `not_direct`, `inside_web_root`, `subfolder_install`, or ''.
	 */
	private static function candidate_fault( string $path, bool $abspath_based = false ): string {
		$fault = self::access_fault( $path );
		if ( '' !== $fault ) {
			return $fault;
		}

		$web_root = self::web_root();
		$real     = realpath( $path );
		if ( '' === $web_root || false === $real ) {
			return 'inside_web_root'; // Without the web root nothing proves it is outside.
		}
		$real = trailingslashit( wp_normalize_path( $real ) );

		$uploads = wp_upload_dir();
		$content = defined( 'WP_CONTENT_DIR' ) ? (string) WP_CONTENT_DIR : '';
		foreach ( array( $web_root, ABSPATH, $content, (string) ( $uploads['basedir'] ?? '' ) ) as $served ) {
			$served = '' === $served ? false : realpath( $served );
			if ( false !== $served && str_starts_with( $real, trailingslashit( wp_normalize_path( $served ) ) ) ) {
				return 'inside_web_root';
			}
		}

		if ( $abspath_based ) {
			$path_part = wp_parse_url( site_url(), PHP_URL_PATH );
			if ( is_string( $path_part ) && '' !== trim( $path_part, '/' ) ) {
				return 'subfolder_install';
			}
		}
		return '';
	}

	/**
	 * Why PHP cannot use a folder directly, or '' when it can. These are the tests a
	 * stored parent must keep passing; the open_basedir test comes first because
	 * is_dir() warns outside it.
	 *
	 * @param string $path Folder.
	 * @return string
	 */
	private static function access_fault( string $path ): string {
		if ( ! self::within_open_basedir( $path, (string) ini_get( 'open_basedir' ) ) ) {
			return 'not_allowed';
		}
		if ( ! is_dir( $path ) || ! wp_is_writable( $path ) ) {
			return 'not_writable';
		}
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		// WP's own write test, which also rules out an FTP-method site whose jailed paths differ.
		return 'direct' === get_filesystem_method( array(), $path ) ? '' : 'not_direct';
	}

	/**
	 * Whether a path is absolute and inside an open_basedir setting.
	 *
	 * @param string $path    Folder.
	 * @param string $setting The open_basedir value ('' when unrestricted).
	 * @return bool
	 */
	private static function within_open_basedir( string $path, string $setting ): bool {
		if ( ! path_is_absolute( $path ) ) {
			return false;
		}
		if ( '' === $setting ) {
			return true;
		}
		$path = trailingslashit( wp_normalize_path( $path ) );
		foreach ( explode( PATH_SEPARATOR, $setting ) as $entry ) {
			if ( '' !== $entry && str_starts_with( $path, trailingslashit( wp_normalize_path( $entry ) ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Real path of the web root, '' when this run has none (WP-CLI, system cron).
	 *
	 * @return string
	 */
	private static function web_root(): string {
		if ( empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
			return '';
		}
		$web = realpath( sanitize_text_field( wp_unslash( $_SERVER['DOCUMENT_ROOT'] ) ) );
		return false === $web ? '' : untrailingslashit( wp_normalize_path( $web ) );
	}

	/**
	 * This site's stored record, or null. A record naming another site is a clone's:
	 * following it would write into that site's folder, and the orphan sweep would
	 * delete its live jobs, which this database does not hold.
	 *
	 * @return array{parent:string,root:string,site:string,checked:int,prior_root:string[]}|null
	 */
	private static function stored_root(): ?array {
		$record = get_option( self::ROOT_OPTION, array() );
		if ( ! is_array( $record ) || md5( ABSPATH ) !== ( $record['site'] ?? '' ) || ! isset( $record['parent'], $record['checked'] ) ) {
			return null;
		}
		return array(
			'parent'     => (string) $record['parent'],
			'root'       => (string) ( $record['root'] ?? '' ),
			'site'       => (string) $record['site'],
			'checked'    => (int) $record['checked'],
			'prior_root' => array_values(
				array_filter(
					(array) ( $record['prior_root'] ?? array() ),
					static fn( $root ): bool => is_string( $root ) && 1 === preg_match( self::PRIOR_ROOT_NAME, basename( $root ) )
				)
			),
		);
	}

	/**
	 * The earlier roots still on this site's record.
	 *
	 * @return string[] Absolute paths, no trailing slash.
	 */
	private static function prior_roots(): array {
		$record = self::stored_root();
		return null === $record ? array() : $record['prior_root'];
	}

	/**
	 * Record a resolved parent. The root is stored too, because uninstall loads no
	 * class that could work it out.
	 *
	 * @param string $folder Parent folder, or '' for "no safe place".
	 * @return void
	 */
	private static function store_root( string $folder ): void {
		$record = self::stored_root();
		if ( null !== $record && $folder === $record['parent'] && $record['checked'] > time() - self::PARENT_RETRY ) {
			return;
		}

		// A root being left may hold originals, which have no expiry: it stays on the
		// record until the daily sweep has moved them. Returning to a root takes it off.
		$root   = '' === $folder ? '' : untrailingslashit( self::root_under( $folder, self::ROOT ) );
		$priors = null === $record ? array() : array_merge( $record['prior_root'], array( $record['root'] ) );

		update_option(
			self::ROOT_OPTION,
			array(
				'parent'     => $folder,
				'root'       => $root,
				'site'       => md5( ABSPATH ),
				'checked'    => time(),
				'prior_root' => array_values( array_unique( array_diff( array_filter( $priors ), array( $root ) ) ) ),
			),
			false
		);
	}

	/**
	 * Close the folders from a root down to a subdirectory to other local accounts.
	 *
	 * @param string   $root     Root, trailing slash.
	 * @param string[] $segments Path segments beneath the root.
	 * @return void
	 */
	private static function close_dirs( string $root, array $segments ): void {
		$fs = self::filesystem();
		if ( null === $fs ) {
			return;
		}
		$path = untrailingslashit( $root );
		$fs->chmod( $path, self::PRIVATE_DIR_MODE );
		foreach ( $segments as $segment ) {
			$path .= '/' . $segment;
			$fs->chmod( $path, self::PRIVATE_DIR_MODE );
		}
	}

	/**
	 * Ensure a protected private subdirectory exists and return its absolute,
	 * trailing-slashed path, in whichever root its first segment rests in. A
	 * directory that already exists is returned as-is (no filesystem bootstrap, no
	 * guard probe); the guard files are written when it is created, and refreshed
	 * by {@see protect_all_dirs()}.
	 *
	 * @param string $subdir One of ALLOWED_SUBDIRS (or a path beneath one).
	 * @return string Absolute trailing-slashed path, or '' on failure/disallowed.
	 */
	public static function dir( string $subdir ): string {
		$subdir = trim( str_replace( '\\', '/', $subdir ), '/' );
		if ( isset( self::$ready[ $subdir ] ) ) {
			return self::$ready[ $subdir ];
		}

		$segments = explode( '/', $subdir );
		if ( ! in_array( $segments[0], self::ALLOWED_SUBDIRS, true ) || in_array( '..', $segments, true ) ) {
			return '';
		}

		$root = self::root_of( $segments[0] );
		if ( '' === $root ) {
			return '';
		}

		$dir = $root . $subdir . '/';

		// Fast path: the directory already exists, so it was created and guarded
		// earlier. Guard freshness is protect_all_dirs()'s job (activation) —
		// re-probing three guard files through WP_Filesystem on
		// every cached-PDF hit bought nothing.
		if ( is_dir( $dir ) ) {
			self::$ready[ $subdir ] = $dir;
			return $dir;
		}

		if ( ! wp_mkdir_p( $dir ) ) {
			return '';
		}
		if ( self::base_dir() !== $root ) {
			self::close_dirs( $root, $segments );
		}

		self::protect_dir( $root );
		self::protect_dir( $root . $segments[0] );
		if ( $segments[0] !== $subdir ) {
			self::protect_dir( $dir );
		}

		self::$ready[ $subdir ] = $dir;
		return $dir;
	}

	/**
	 * Ensure every ALLOWED_SUBDIRS directory exists in its root and carries its
	 * guard files, in one call. C-M3: {@see dir()} only writes the guards lazily, the first
	 * time a feature asks for a given subdirectory — so a directory that no
	 * feature has touched yet sits unguarded from deploy until it does. Calling
	 * this once at activation (and on upgrade) closes that timing window for
	 * every entry in ALLOWED_SUBDIRS, including ones added to the constant
	 * later. Reads the constant rather than repeating its members so it can't
	 * drift out of sync with {@see dir()}'s own allowlist.
	 *
	 * Rewrites any guard file whose content is stale (F20-08), so call it only
	 * from activation — never a request hot path.
	 *
	 * @return void
	 */
	public static function protect_all_dirs(): void {
		$root = self::base_dir();
		if ( '' === $root || ! wp_mkdir_p( $root ) ) {
			return;
		}
		self::protect_dir( $root, true );

		foreach ( self::ALLOWED_SUBDIRS as $subdir ) {
			$home = self::root_of( $subdir );
			$dir  = $home . $subdir . '/';
			if ( ! wp_mkdir_p( $dir ) ) {
				continue;
			}
			if ( $root !== $home ) {
				self::close_dirs( $home, array( $subdir ) );
				self::protect_dir( $home, true );
			}
			self::protect_dir( $dir, true );
			self::$ready[ $subdir ] = $dir;
		}
	}

	/**
	 * Write the defence-in-depth guard files (index.php + index.html + Apache
	 * `.htaccess`) into a directory. Apache-only; the real protection is
	 * unguessable names + {@see serve()} — never these files alone.
	 *
	 * Without $refresh only missing files are written (request-time callers).
	 * With $refresh a guard file whose content differs is rewritten — the only
	 * way a corrected `.htaccess` reaches an existing install (F20-08).
	 *
	 * @param string $dir     Absolute directory path.
	 * @param bool   $refresh Rewrite guard files whose content is stale.
	 * @return void
	 */
	public static function protect_dir( string $dir, bool $refresh = false ): void {
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		if ( ! $wp_filesystem ) {
			return;
		}

		$dir   = trailingslashit( $dir );
		$files = array(
			'.htaccess'  => self::GUARD_HTACCESS,
			'index.php'  => "<?php\n// Silence is golden.\n",
			'index.html' => '',
			'web.config' => self::GUARD_WEBCONFIG,
		);
		foreach ( $files as $name => $contents ) {
			$path = $dir . $name;
			if ( $wp_filesystem->exists( $path ) && ( ! $refresh || $wp_filesystem->get_contents( $path ) === $contents ) ) {
				continue;
			}
			$wp_filesystem->put_contents( $path, $contents, defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 );
		}
	}

	/**
	 * Mint an unguessable, path-safe token for a private file or directory name.
	 *
	 * @param int $length Token length (default 32).
	 * @return string Alphanumeric token.
	 */
	public static function token( int $length = 32 ): string {
		// No special chars — the value is used as a filesystem path segment.
		return wp_generate_password( max( 12, $length ), false, false );
	}

	/**
	 * Whether $path resolves to a real file inside a private root, under a
	 * top-level folder that may rest there (path-traversal safe): any allowed
	 * folder under uploads, only OUTSIDE_SUBDIRS in the outside root, and only
	 * `imports` in a prior root.
	 *
	 * @param string $path Absolute filesystem path.
	 * @return bool
	 */
	public static function is_private_path( string $path ): bool {
		$real = realpath( $path );
		if ( false === $real ) {
			return false;
		}
		// Normalised to forward slashes, so the comparison holds on Windows, where
		// realpath() returns backslashes (F20-07).
		$real = wp_normalize_path( $real );

		if ( self::is_under( $real, self::base_dir(), self::ALLOWED_SUBDIRS )
			|| self::is_under( $real, self::outside_root_for( self::ROOT ), self::OUTSIDE_SUBDIRS ) ) {
			return true;
		}
		foreach ( self::prior_roots() as $prior ) {
			if ( self::is_under( $real, $prior, array( 'imports' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a normalised real path sits in one of a root's top-level folders.
	 *
	 * @param string   $real Normalised real path.
	 * @param string   $root Root ('' = none).
	 * @param string[] $tops Top-level folders accepted there.
	 * @return bool
	 */
	private static function is_under( string $real, string $root, array $tops ): bool {
		$real_root = '' === $root ? false : realpath( $root );
		if ( false === $real_root ) {
			return false;
		}
		$real_root = trailingslashit( wp_normalize_path( $real_root ) );

		// Containment: $real must sit under the root with a separator boundary.
		if ( ! str_starts_with( $real, $real_root ) ) {
			return false;
		}
		$top = explode( '/', substr( $real, strlen( $real_root ) ) )[0];
		return in_array( $top, $tops, true );
	}

	/**
	 * Decide why a private file may NOT be served, or null when it may.
	 *
	 * The serve predicate, read by {@see serve()}. 404 (not private, or not a
	 * file) is distinct from 403 (authorize refused) because a 403 would
	 * confirm the path exists.
	 *
	 * @param string   $abs_path  Absolute path to the requested file.
	 * @param callable $authorize Returns true when the current user may read it.
	 * @return int|null 404, 403, or null when the file may be served.
	 */
	private static function refusal( string $abs_path, callable $authorize ): ?int {
		if ( ! self::is_private_path( $abs_path ) || ! is_file( $abs_path ) ) {
			return 404;
		}
		if ( true !== (bool) $authorize( $abs_path ) ) {
			return 403;
		}
		return null;
	}

	/**
	 * Serve a private file through a capability/ownership check — the sanctioned
	 * PHP proxy that replaces reliance on `.htaccess`. Streams the file and
	 * exits; refuses with 404 when the path is not a real file inside the private
	 * base, and with 403 when the authorize callback does not return true.
	 *
	 * @param string   $abs_path  Absolute path to the file.
	 * @param callable $authorize Returns true when the current user may read it.
	 * @param array    $opts      Optional: 'filename' (download name), 'type'
	 *                            (MIME; defaults from the file-type allowlist).
	 * @return void
	 */
	public static function serve( string $abs_path, callable $authorize, array $opts = array() ): void {
		$refusal = self::refusal( $abs_path, $authorize );
		if ( 404 === $refusal ) {
			wp_die( esc_html__( 'File not found.', 'dantian-policy-management' ), '', array( 'response' => 404 ) );
		}
		if ( null !== $refusal ) {
			wp_die( esc_html__( 'You are not allowed to access this file.', 'dantian-policy-management' ), '', array( 'response' => 403 ) );
		}

		$ext       = strtolower( pathinfo( $abs_path, PATHINFO_EXTENSION ) );
		$type_map  = array(
			'pdf'  => 'application/pdf',
			'csv'  => 'text/csv',
			'zip'  => 'application/zip',
			'json' => 'application/json',
			'txt'  => 'text/plain',
		);
		$type      = isset( $opts['type'] ) ? (string) $opts['type'] : ( $type_map[ $ext ] ?? 'application/octet-stream' );
		$filename  = isset( $opts['filename'] ) ? sanitize_file_name( (string) $opts['filename'] ) : basename( $abs_path );

		Response_Body::discard_output_buffers();

		nocache_headers();
		header( 'Content-Type: ' . $type );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Disposition: ' . Response_Body::content_disposition( 'attachment', $filename ) );
		header( 'Content-Length: ' . (string) filesize( $abs_path ) );

		// Stream the file through the response body class, which reads it in
		// chunks instead of loading it into memory. The file is already confined
		// above, and any active output buffer was discarded first so it cannot
		// hold the file or prepend stray bytes.
		Response_Body::stream_file( $abs_path );
		exit;
	}

	/**
	 * Whether the web server hands out files from the private root by URL.
	 *
	 * Writes a throwaway file with an unguessable name into the uploads root's
	 * `pdf-cache` folder (the one folder that never moves outside the web root, so
	 * this always measures uploads), requests its public URL, and deletes it again
	 * before returning. The file is served only where the deny rule (`.htaccess` on
	 * Apache, the readme's server-block rule on nginx/IIS) is missing. The request
	 * keeps core's default certificate check (F-S48-03), so a site whose
	 * certificate does not verify gets no verdict rather than a probe with
	 * verification switched off. Only this site's own server is asked: an uploads
	 * URL on another host (a CDN, a mapped domain) is not, and gets no request.
	 * Makes a loopback HTTP request (up to 5 s), so it belongs in Site Health or
	 * cron, never in a page render.
	 *
	 * @return bool|null True when the canary was served, false when the server
	 *                   refused it, null when the check could not be made (no
	 *                   writable folder, an uploads URL on another host, or the
	 *                   request failed).
	 */
	public static function probe_web_reachability(): ?bool {
		$dir      = self::dir( 'pdf-cache' );
		$uploads  = wp_upload_dir();
		$fs       = self::filesystem();
		$base_url = empty( $uploads['baseurl'] ) ? '' : untrailingslashit( (string) $uploads['baseurl'] );
		if ( '' === $dir || '' === $base_url || null === $fs ) {
			return null;
		}

		// F-S48-03 — the request carries the default certificate check, so it is only
		// made to this site's own host; anywhere else is not this server's answer.
		$uploads_host = wp_parse_url( $base_url, PHP_URL_HOST );
		$site_host    = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_string( $uploads_host ) || ! is_string( $site_host ) || 0 !== strcasecmp( $uploads_host, $site_host ) ) {
			return null;
		}

		$sentinel = 'DPMA-PRIVATE-CANARY-' . self::token();
		$name     = 'dpma-canary-' . self::token() . '.txt';
		$path     = $dir . $name;
		if ( ! $fs->put_contents( $path, $sentinel . "\n", defined( 'FS_CHMOD_FILE' ) ? FS_CHMOD_FILE : 0644 ) ) {
			return null;
		}

		try {
			$response = wp_remote_get(
				$base_url . '/' . self::ROOT . '/pdf-cache/' . $name,
				array(
					'timeout'     => 5,
					'redirection' => 0,
				)
			);
		} finally {
			$fs->delete( $path );
		}

		if ( is_wp_error( $response ) ) {
			return null;
		}
		return 200 === (int) wp_remote_retrieve_response_code( $response )
			&& false !== strpos( (string) wp_remote_retrieve_body( $response ), $sentinel );
	}

	/**
	 * Recursively delete one directory beneath an allowed subdirectory (for
	 * example `jobs/<token>`), confined to the private base.
	 *
	 * The path must be at least two segments deep (an allowed top-level folder
	 * itself is never removed here), must resolve to exactly where its name says
	 * (a symlinked or relocated folder is left alone), and every entry beneath it
	 * must resolve inside it before the recursive delete (delete_tree()), because WP_Filesystem_Direct::delete()
	 * follows a symlinked directory.
	 *
	 * @param string $subdir Relative path, e.g. 'jobs/AbC123…'.
	 * @return bool True when the directory is gone (or never existed).
	 */
	public static function delete_subdir( string $subdir ): bool {
		$subdir   = trim( str_replace( '\\', '/', $subdir ), '/' );
		$segments = explode( '/', $subdir );
		return in_array( $segments[0], self::ALLOWED_SUBDIRS, true ) && self::delete_beneath( self::root_of( $segments[0] ), $subdir );
	}

	/**
	 * {@see delete_subdir()} under uploads whatever the location, for what an earlier
	 * layout left there.
	 *
	 * @since 1.0.0
	 *
	 * @param string $subdir Relative path, e.g. 'jobs/AbC123…'.
	 * @return bool True when the directory is gone (or never existed).
	 */
	public static function delete_uploads_subdir( string $subdir ): bool {
		$subdir = trim( str_replace( '\\', '/', $subdir ), '/' );
		return in_array( explode( '/', $subdir )[0], self::ALLOWED_SUBDIRS, true ) && self::delete_beneath( self::base_dir(), $subdir );
	}

	/**
	 * The containment-proved delete behind delete_subdir().
	 *
	 * @param string $root   Root, trailing slash ('' = unavailable).
	 * @param string $subdir Normalised relative path.
	 * @return bool
	 */
	private static function delete_beneath( string $root, string $subdir ): bool {
		$segments = explode( '/', $subdir );
		if ( count( $segments ) < 2 || '' === $root ) {
			return false;
		}
		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment || '..' === $segment ) {
				return false;
			}
		}
		unset( self::$ready[ $subdir ] );

		$dir = $root . $subdir;
		if ( ! file_exists( $dir ) ) {
			return true;
		}
		$real     = realpath( $dir );
		$real_top = realpath( $root . $segments[0] );
		if ( false === $real || false === $real_top || is_link( $dir ) ) {
			return false;
		}
		$expected = trailingslashit( wp_normalize_path( $real_top ) ) . implode( '/', array_slice( $segments, 1 ) );
		if ( wp_normalize_path( $real ) !== $expected ) {
			return false;
		}

		$fs = self::filesystem();
		return null !== $fs && self::delete_tree( $fs, $real );
	}

	/**
	 * The directories directly beneath an allowed top-level folder, with their
	 * modification times, without creating anything. Symlinks are skipped.
	 *
	 * @param string $top   One of ALLOWED_SUBDIRS.
	 * @param int    $limit Most entries to return (0 = no limit).
	 * @param string $after Resume strictly after this directory name in byte order
	 *                      ('' = from the first), so a bounded caller can walk the
	 *                      whole folder over successive passes.
	 * @return array<string,int> Directory name => mtime, in byte order.
	 */
	public static function child_dirs( string $top, int $limit = 0, string $after = '' ): array {
		if ( ! in_array( $top, self::ALLOWED_SUBDIRS, true ) ) {
			return array();
		}
		$root = self::root_of( $top );
		return '' === $root ? array() : self::list_dirs( $root . $top . '/', $limit, $after );
	}

	/**
	 * {@see child_dirs()} under uploads whatever the location, for what an earlier
	 * layout left there.
	 *
	 * @since 1.0.0
	 *
	 * @param string $top   One of ALLOWED_SUBDIRS.
	 * @param int    $limit Most entries to return (0 = no limit).
	 * @return array<string,int> Directory name => mtime, in byte order.
	 */
	public static function uploads_child_dirs( string $top, int $limit = 0 ): array {
		$root = self::base_dir();
		if ( '' === $root || ! in_array( $top, self::ALLOWED_SUBDIRS, true ) ) {
			return array();
		}
		return self::list_dirs( $root . $top . '/', $limit, '' );
	}

	/**
	 * The directories directly beneath a folder. Symlinks are skipped.
	 *
	 * @param string $folder Folder, trailing slash.
	 * @param int    $limit  Most entries (0 = no limit).
	 * @param string $after  Resume strictly after this name in byte order.
	 * @return array<string,int>
	 */
	private static function list_dirs( string $folder, int $limit, string $after ): array {
		if ( ! is_dir( $folder ) ) {
			return array();
		}
		$names = scandir( $folder );
		$out   = array();
		foreach ( false === $names ? array() : $names as $name ) {
			// strcmp(), not >: a numeric-looking name must order as bytes, as scandir() sorted it.
			if ( '.' === $name || '..' === $name || ( '' !== $after && strcmp( (string) $name, $after ) <= 0 ) || is_link( $folder . $name ) || ! is_dir( $folder . $name ) ) {
				continue;
			}
			$out[ $name ] = (int) filemtime( $folder . $name );
			if ( $limit > 0 && count( $out ) >= $limit ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Move imported originals left under uploads to the outside root. They have no
	 * expiry, so unlike job folders they cannot be discarded. A stored path is
	 * relative, so it needs no rewrite.
	 *
	 * @since 1.0.0
	 *
	 * @param int $limit Most files handled.
	 * @return bool True when no original is left, also when there is nothing to do.
	 */
	public static function move_uploads_imports( int $limit ): bool {
		$source = self::base_dir() . 'imports/';
		$fs     = self::filesystem();
		if ( '' === self::outside_parent() || null === $fs || ! is_dir( $source ) ) {
			return true;
		}

		return self::move_originals( $fs, $source, $limit );
	}

	/**
	 * Move imported originals out of the earlier roots on the record, then remove
	 * each root they have left. A root goes only when every original is out of it;
	 * an in-flight job or sandbox still in it goes too (they live a day and can be
	 * started again). With no outside root in use nothing moves: originals are
	 * never carried into uploads.
	 *
	 * @since 1.0.0
	 *
	 * @param int $limit Most files handled per root.
	 * @return bool True when no prior root is left, also when there is nothing to do.
	 */
	public static function move_prior_imports( int $limit ): bool {
		$record = self::stored_root();
		$fs     = self::filesystem();
		$root   = untrailingslashit( self::outside_root_for( self::ROOT ) );
		if ( null === $record || array() === $record['prior_root'] || null === $fs || '' === $root ) {
			return true;
		}

		$left = array();
		foreach ( $record['prior_root'] as $prior ) {
			if ( $prior !== $root && ! self::retire_prior_root( $fs, $prior, $limit ) ) {
				$left[] = $prior;
			}
		}

		$record['prior_root'] = $left;
		update_option( self::ROOT_OPTION, $record, false );
		return array() === $left;
	}

	/**
	 * Empty one prior root of its originals and delete it.
	 *
	 * @param \WP_Filesystem_Base $fs    Filesystem.
	 * @param string              $prior Prior root, name already checked.
	 * @param int                 $limit Most files handled.
	 * @return bool True when the root is gone. A root on a parent that has itself
	 *              vanished may be an unmounted disk, so it stays on the record.
	 */
	private static function retire_prior_root( \WP_Filesystem_Base $fs, string $prior, int $limit ): bool {
		if ( ! file_exists( $prior ) ) {
			return is_dir( dirname( $prior ) );
		}
		$real = realpath( $prior );
		if ( false === $real || is_link( $prior ) || wp_normalize_path( $real ) !== wp_normalize_path( $prior ) ) {
			return false; // Not where the record says: left alone.
		}

		$source = $prior . '/imports/';
		if ( is_dir( $source ) && ( ! self::move_originals( $fs, $source, $limit ) || ! self::is_guard_only( $fs, $source ) ) ) {
			return false;
		}
		return self::delete_tree( $fs, $real );
	}

	/**
	 * Move the originals in a folder to the current `imports` folder.
	 *
	 * @param \WP_Filesystem_Base $fs     Filesystem.
	 * @param string              $source Folder, trailing slash.
	 * @param int                 $limit  Most files handled.
	 * @return bool True when no original is left in it.
	 */
	private static function move_originals( \WP_Filesystem_Base $fs, string $source, int $limit ): bool {
		$names = self::uploads_originals( $source );
		if ( array() === $names ) {
			return true;
		}
		$target = self::dir( 'imports' );
		if ( '' === $target ) {
			return false;
		}

		$limit = max( 1, $limit );
		$done  = count( $names ) <= $limit;
		foreach ( array_slice( $names, 0, $limit ) as $name ) {
			$done = self::move_verified( $fs, $source . $name, $target . $name ) && $done;
		}
		return $done;
	}

	/**
	 * How many items are still to be cleared while the outside root is in use, for
	 * Site Health: job folders and imported originals under uploads, and originals
	 * in a prior root.
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public static function uploads_leftovers(): int {
		if ( '' === self::outside_parent() ) {
			return 0;
		}
		$count = count( self::uploads_child_dirs( 'jobs' ) ) + count( self::uploads_originals( self::base_dir() . 'imports/' ) );
		foreach ( self::prior_roots() as $prior ) {
			$count += count( self::uploads_originals( $prior . '/imports/' ) );
		}
		return $count;
	}

	/**
	 * The names of the originals in a folder: only the shape the importer writes,
	 * so a guard file or anything an operator put there stays.
	 *
	 * @param string $folder Folder, trailing slash.
	 * @return string[]
	 */
	private static function uploads_originals( string $folder ): array {
		$names = is_dir( $folder ) ? scandir( $folder ) : false;
		$out   = array();
		foreach ( false === $names ? array() : $names as $name ) {
			if ( 1 === preg_match( '/^[A-Za-z0-9]+\.pdf$/', (string) $name ) && is_file( $folder . $name ) && ! is_link( $folder . $name ) ) {
				$out[] = (string) $name;
			}
		}
		return $out;
	}

	/**
	 * Move one durable file: copy beside the destination, prove the bytes arrived,
	 * put the copy in place, and only then delete the source. The two roots can sit
	 * on different mounts, and WP_Filesystem::move()'s own copy fallback deletes the
	 * source without comparing anything. A destination already holding the same
	 * bytes is a pass that died before its delete; different bytes are never replaced.
	 *
	 * @param \WP_Filesystem_Base $fs     Filesystem.
	 * @param string              $source Source file.
	 * @param string              $target Destination file.
	 * @return bool True when the file now rests only at the destination.
	 */
	private static function move_verified( \WP_Filesystem_Base $fs, string $source, string $target ): bool {
		$hash = hash_file( 'sha256', $source );
		if ( false === $hash ) {
			return false;
		}

		if ( ! file_exists( $target ) ) {
			$part = $target . '.part';
			if ( ! $fs->copy( $source, $part, true, self::file_mode( $fs ) ) ) {
				return false;
			}
			if ( hash_file( 'sha256', $part ) !== $hash || ! self::restrict( $part ) || ! $fs->move( $part, $target ) ) {
				$fs->delete( $part );
				return false;
			}
		} elseif ( hash_file( 'sha256', $target ) !== $hash ) {
			return false;
		}

		return (bool) $fs->delete( $source );
	}

	/**
	 * WP_Filesystem instance, or null when it cannot be initialised.
	 *
	 * The one accessor for the plugin's file work: every job writes inside
	 * private storage, so the jobs and File_Import call this instead of each
	 * carrying a copy of the bootstrap.
	 *
	 * @since 1.0.0
	 *
	 * @return \WP_Filesystem_Base|null
	 */
	public static function filesystem(): ?\WP_Filesystem_Base {
		global $wp_filesystem;
		if ( ! ( $wp_filesystem instanceof \WP_Filesystem_Base ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		return $wp_filesystem instanceof \WP_Filesystem_Base ? $wp_filesystem : null;
	}

	/**
	 * Write a file that holds personal data: `$path.part` (or $staging) at
	 * PRIVATE_FILE_MODE, then rename it over $path. The rename keeps the mode, and
	 * a reader sees the old file, no file, or the whole new one.
	 *
	 * The private mode is used only when the filesystem method is `direct`; under
	 * any other method the file is written at the site's mode, because its owner is
	 * not the PHP user. A file PHP cannot read back at the private mode is put back
	 * at the site's mode, and the fallback is logged once per request.
	 *
	 * @since 1.0.0
	 *
	 * @param string $path    Final path.
	 * @param string $bytes   Content.
	 * @param string $staging Optional staging path (same directory), for a writer that
	 *                        can race another on the same $path; default `$path.part`.
	 * @return bool True when the file is in place.
	 */
	public static function put_private( string $path, string $bytes, string $staging = '' ): bool {
		$fs = self::filesystem();
		if ( null === $fs ) {
			return false;
		}

		$part = '' === $staging ? $path . '.part' : $staging;
		$mode = self::file_mode( $fs );
		if ( $fs->put_contents( $part, $bytes, $mode ) ) {
			self::keep_readable( $fs, $part, $mode );
			if ( $fs->move( $part, $path, true ) ) {
				return true;
			}
		}

		// A staging file from the failed attempt would hold the bytes beside the job.
		$fs->delete( $part );
		return false;
	}

	/**
	 * Restrict a file this plugin did not write itself (a ZIP that libzip wrote
	 * under the process umask) to PRIVATE_FILE_MODE, under the same rules as
	 * put_private().
	 *
	 * @since 1.0.0
	 *
	 * @param string $path File path.
	 * @return bool True when the file now has the mode it should (also when the
	 *              filesystem is not `direct` and the site's mode is kept).
	 */
	public static function restrict( string $path ): bool {
		$fs = self::filesystem();
		if ( null === $fs ) {
			return false;
		}

		$mode = self::file_mode( $fs );
		if ( self::PRIVATE_FILE_MODE !== $mode ) {
			return true;
		}
		if ( ! $fs->chmod( $path, $mode ) ) {
			return false;
		}
		self::keep_readable( $fs, $path, $mode );
		return true;
	}

	/**
	 * The mode for a file of personal data on this filesystem: PRIVATE_FILE_MODE
	 * on `direct`, the site's file mode otherwise.
	 *
	 * @param \WP_Filesystem_Base $fs Filesystem.
	 * @return int
	 */
	private static function file_mode( \WP_Filesystem_Base $fs ): int {
		// Core's `method` names the implementation ('direct', 'ftpext', 'ssh2', ...).
		// A filesystem object that does not carry it is not known to be direct.
		$props = get_object_vars( $fs );
		return 'direct' === ( $props['method'] ?? '' ) ? self::PRIVATE_FILE_MODE : self::site_file_mode();
	}

	/**
	 * The site's file mode (FS_CHMOD_FILE).
	 *
	 * @return int
	 */
	private static function site_file_mode(): int {
		return defined( 'FS_CHMOD_FILE' ) ? (int) FS_CHMOD_FILE : 0644;
	}

	/**
	 * After a write at PRIVATE_FILE_MODE: if PHP cannot read the file back, give it
	 * the site's mode again rather than leave a file the plugin cannot serve.
	 *
	 * @param \WP_Filesystem_Base $fs   Filesystem.
	 * @param string              $path File path.
	 * @param int                 $mode Mode the file was written at.
	 * @return void
	 */
	private static function keep_readable( \WP_Filesystem_Base $fs, string $path, int $mode ): void {
		if ( self::PRIVATE_FILE_MODE !== $mode || is_readable( $path ) ) {
			return;
		}

		$fs->chmod( $path, self::site_file_mode() );
		if ( ! self::$mode_fallback_logged ) {
			self::$mode_fallback_logged = true;
			Event_Log::warning( 'private_file_mode_fallback', array( 'mode' => decoct( self::PRIVATE_FILE_MODE ) ) );
		}
	}

	/**
	 * Whether a folder holds nothing but (a subset of) the three guard files.
	 *
	 * @param \WP_Filesystem_Base $fs  Filesystem instance.
	 * @param string              $dir Folder.
	 * @return bool
	 */
	private static function is_guard_only( \WP_Filesystem_Base $fs, string $dir ): bool {
		$entries = $fs->dirlist( $dir, true, false );
		if ( ! is_array( $entries ) ) {
			return false;
		}
		foreach ( $entries as $name => $entry ) {
			if ( ! in_array( (string) $name, self::GUARD_FILES, true ) || 'f' !== $entry['type'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Recursively delete a folder, but only when every entry beneath it resolves
	 * inside it. WP_Filesystem_Direct::delete() follows a symlinked directory, so
	 * containment is proved first; any escape leaves the whole tree on disk.
	 *
	 * @param \WP_Filesystem_Base $fs  Filesystem instance.
	 * @param string              $dir Folder (realpath-verified).
	 * @return bool
	 */
	private static function delete_tree( \WP_Filesystem_Base $fs, string $dir ): bool {
		$root = trailingslashit( wp_normalize_path( $dir ) );
		if ( ! self::tree_is_contained( $fs, trailingslashit( $dir ), $root, 0 ) ) {
			return false;
		}
		return (bool) $fs->delete( $dir, true );
	}

	/**
	 * Whether every entry under $dir resolves inside $root.
	 *
	 * @param \WP_Filesystem_Base $fs    Filesystem instance.
	 * @param string              $dir   Directory, trailing slash.
	 * @param string              $root  Normalised root, trailing slash.
	 * @param int                 $depth Current depth.
	 * @return bool
	 */
	private static function tree_is_contained( \WP_Filesystem_Base $fs, string $dir, string $root, int $depth ): bool {
		if ( $depth > self::MAX_DEPTH ) {
			return false;
		}
		$entries = $fs->dirlist( $dir, true, false );
		if ( ! is_array( $entries ) ) {
			return false;
		}
		foreach ( $entries as $name => $entry ) {
			$real = realpath( $dir . $name );
			if ( false === $real || ! str_starts_with( trailingslashit( wp_normalize_path( $real ) ), $root ) ) {
				return false;
			}
			if ( 'd' === $entry['type'] && ! self::tree_is_contained( $fs, $dir . $name . '/', $root, $depth + 1 ) ) {
				return false;
			}
		}
		return true;
	}
}
