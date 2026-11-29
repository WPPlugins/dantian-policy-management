<?php
/**
 * Site Health integration. Three tests:
 *
 * `dpma_private_storage_reachable` (FREE-L18) is ASYNC: it writes a throwaway
 * file into the plugin's uploads folder and requests its URL (a loopback
 * request), and reports where private files rest and what, if anything, a web
 * address can still reach.
 * With `has_rest` set, core's site-health.js requests the test's REST route
 * (`dpma/v1/site-health/private-storage`) through `wp.apiRequest` after paint,
 * which sends the REST nonce, and renders the result; the weekly scheduled
 * check calls `async_direct_test`, because a cron run cannot authenticate
 * against an endpoint (F-S21-01).
 *
 * `dpma_audience_storage` (D-8 P-5) is a direct test that only READS the result
 * of the daily `dpma_audience_health_check` cron event
 * ({@see Cron::run_audience_health_check()}), which keeps it in one non-autoloaded
 * option: the queries behind it run in cron, never on a Site Health page load.
 *
 * `dpma_view_throttle_table` (F-S37-03) is a direct test with one
 * table-existence probe: it reports the window after an update in which the
 * anti-abuse throttle's table has not been created yet, so FAQ feedback is refused.
 *
 * Site Health tests: the `site_status_tests` filter (WP 5.2) and the
 * `async_direct_test` key (WP 5.6) — both within the WP 6.7 floor.
 * Source: https://developer.wordpress.org/reference/hooks/site_status_tests/
 *
 * @package Dpma
 */

namespace Dpma\Admin;

use Dpma\Cron;
use Dpma\Private_Storage;
use Dpma\Robots_Txt;
use Dpma\View_Throttle;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site Health tests.
 */
class Site_Health {

	/**
	 * Singleton instance.
	 *
	 * @var Site_Health|null
	 */
	private static ?Site_Health $instance = null;

	/**
	 * Get the singleton, registering its hooks once.
	 *
	 * @return Site_Health
	 */
	public static function instance(): Site_Health {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->register_hooks();
		}
		return self::$instance;
	}

	/**
	 * Register the hooks.
	 *
	 * The tests filter is registered on every request this class boots for:
	 * wp-admin, and wp-cron.php, where core's weekly scheduled check reads
	 * `site_status_tests` to build the cached Site Health result (F-S19-02).
	 *
	 * @return void
	 */
	private function register_hooks(): void {
		add_filter( 'site_status_tests', array( $this, 'register_tests' ) );
	}

	/**
	 * Add this plugin's tests.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public function register_tests( $tests ) {
		$tests = is_array( $tests ) ? $tests : array();

		$tests['async']['dpma_private_storage_reachable'] = array(
			'label'             => __( 'Policy Management uploads folder is private', 'dantian-policy-management' ),
			'test'              => rest_url( 'dpma/v1/site-health/private-storage' ),
			'has_rest'          => true,
			'async_direct_test' => array( $this, 'test_private_storage_reachable' ),
		);

		$tests['direct']['dpma_audience_storage'] = array(
			'label' => __( 'Policy Management audience records', 'dantian-policy-management' ),
			'test'  => array( $this, 'test_audience_storage' ),
		);

		$tests['direct']['dpma_view_throttle_table'] = array(
			'label' => __( 'Policy Management feedback throttle', 'dantian-policy-management' ),
			'test'  => array( $this, 'test_view_throttle_table' ),
		);

		$tests['direct']['dpma_robots_txt'] = array(
			'label' => __( 'Policy Management PDF downloads in robots.txt', 'dantian-policy-management' ),
			'test'  => array( $this, 'test_robots_txt' ),
		);

		return $tests;
	}

	/**
	 * Register the async test's REST route.
	 *
	 * Called by {@see \Dpma\REST_API} on `rest_api_init`, because this class boots
	 * only on admin screens and in cron while a REST request is neither. The permission check is
	 * the one core's own async tests use.
	 *
	 * @return void
	 */
	public static function register_rest_routes(): void {
		register_rest_route(
			'dpma/v1',
			'/site-health/private-storage',
			array(
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => static function () {
					return rest_ensure_response( self::instance()->test_private_storage_reachable() );
				},
				'permission_callback' => static function (): bool {
					return current_user_can( 'view_site_health_checks' );
				},
			)
		);
	}

	/**
	 * Test: can the plugin's uploads folder be fetched by URL?
	 *
	 * Background exports, import sandboxes and imported originals rest outside the
	 * web root wherever a place can be used, and the PDF cache stays in
	 * `wp-content/uploads/dantian-policy-management/`. Without such a place the rest
	 * stays there too, and exports and imports start only while this server refuses
	 * direct requests. Apache honours the folder's `.htaccess`; nginx, IIS and
	 * OpenLiteSpeed need the deny rule. This check measures the server again, looks for a place again, and
	 * says which of those states the site is in.
	 *
	 * @return array{label:string,status:string,badge:array{label:string,color:string},description:string,actions:string,test:string}
	 */
	public function test_private_storage_reachable(): array {
		$result = array(
			'label'       => __( 'Policy Management uploads folder is private', 'dantian-policy-management' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Policy Management', 'dantian-policy-management' ),
				'color' => 'blue',
			),
			'description' => '',
			'actions'     => '',
			'test'        => 'dpma_private_storage_reachable',
		);

		$outside = '' !== Private_Storage::retry_outside_parent();
		$served  = Private_Storage::refresh_storage_verdict();
		$fault   = Private_Storage::rejected_parent_fault();

		if ( '' !== $fault ) {
			return $this->rejected_path_result( $result, $fault );
		}
		if ( ! $outside ) {
			return $this->uploads_result( $result, false === $served || Private_Storage::uploads_refused() );
		}
		return $this->outside_result( $result, $served );
	}

	/**
	 * The result while private files rest outside the web root.
	 *
	 * @param array     $result Result so far.
	 * @param bool|null $served What the server answered for the uploads folder.
	 * @return array
	 */
	private function outside_result( array $result, ?bool $served ): array {
		$safe = esc_html__( 'Background exports, import sandboxes and imported originals are kept outside the web folder, so no web address reaches them.', 'dantian-policy-management' );

		if ( Private_Storage::uploads_leftovers() > 0 ) {
			$result['status']         = 'critical';
			$result['badge']['color'] = 'red';
			$result['label']          = __( 'Policy Management still has files in an old folder', 'dantian-policy-management' );
			$result['description']    = '<p>' . esc_html__( 'Old export files and imported originals have not been cleared from their old folder yet. This happens by itself in the background; if this message stays for more than a day, check that scheduled tasks are running.', 'dantian-policy-management' ) . '</p>';
			return $result;
		}

		if ( true === $served ) {
			$url_path                 = $this->private_storage_url_path();
			$result['status']         = 'recommended';
			$result['badge']['color'] = 'orange';
			$result['label']          = __( 'Policy Management PDF cache can be opened by its web address', 'dantian-policy-management' );
			$result['description']    = '<p>' . $safe . ' ' . sprintf(
				/* translators: %s: URL path of the plugin's uploads folder, for example /wp-content/uploads/dantian-policy-management/ */
				esc_html__( 'The PDF cache in %s can still be opened by anyone who has a file\'s unguessable address. Apache sites are protected by the folder\'s .htaccess file; nginx, IIS and OpenLiteSpeed ignore it and need a rule.', 'dantian-policy-management' ),
				'<code>' . esc_html( $url_path ) . '</code>'
			) . '</p>' . $this->deny_rule_markup( $url_path );
			return $result;
		}

		$result['label']       = __( 'Policy Management keeps private files outside the web folder', 'dantian-policy-management' );
		$result['description'] = '<p>' . $safe . ' ' . ( false === $served
			? esc_html__( 'The web server refuses requests for the plugin\'s uploads folder too.', 'dantian-policy-management' )
			: esc_html__( 'The check of the plugin\'s uploads folder, which now holds only the PDF cache, did not complete.', 'dantian-policy-management' )
		) . '</p>';
		return $result;
	}

	/**
	 * The result while no folder outside the web root can be used.
	 *
	 * @param array $result  Result so far.
	 * @param bool  $refused Whether the server refuses direct requests for the uploads folder.
	 * @return array
	 */
	private function uploads_result( array $result, bool $refused ): array {
		if ( $refused ) {
			$result['description'] = '<p>' . esc_html__( 'No folder outside the web root could be used, so background exports and imports stay in the plugin\'s uploads folder, and this server refuses direct requests for it. This is checked again daily.', 'dantian-policy-management' ) . '</p>';
			return $result;
		}

		$result['status']         = 'critical';
		$result['badge']['color'] = 'red';
		$result['label']          = __( 'Policy Management exports and imports cannot start on this server', 'dantian-policy-management' );
		$result['description']    = '<p>' . esc_html__( 'Background exports and imports will not start on this server, because no folder outside the web root could be used and the server has not been shown to refuse direct requests for the plugin\'s uploads folder. Nothing personal has been written. Either of these fixes it.', 'dantian-policy-management' ) . '</p>'
			. '<p>' . sprintf(
				/* translators: %s: the name of the configuration file, wp-config.php */
				esc_html__( 'Add this line to %s, naming a folder outside the web root that PHP can write to:', 'dantian-policy-management' ),
				'<code>wp-config.php</code>'
			) . '</p>'
			. '<pre><code>' . esc_html( "define( 'DPMA_PRIVATE_DIR', '/a/folder/outside/the/web/root' );" ) . '</code></pre>'
			. $this->deny_rule_markup( $this->private_storage_url_path() );
		return $result;
	}

	/**
	 * The result when the configured folder was ignored.
	 *
	 * @param array  $result Result so far.
	 * @param string $fault  Private_Storage::rejected_parent_fault().
	 * @return array
	 */
	private function rejected_path_result( array $result, string $fault ): array {
		$reasons = array(
			'not_allowed'     => __( 'PHP\'s open_basedir setting does not allow it', 'dantian-policy-management' ),
			'not_writable'    => __( 'it is missing or not writable', 'dantian-policy-management' ),
			'not_direct'      => __( 'WordPress cannot write to it directly', 'dantian-policy-management' ),
			'inside_web_root' => __( 'it is inside the web root', 'dantian-policy-management' ),
		);

		$result['status']         = 'critical';
		$result['badge']['color'] = 'red';
		$result['label']          = __( 'Policy Management ignored the private folder set for it', 'dantian-policy-management' );
		$result['description']    = '<p>' . sprintf(
			/* translators: 1: the DPMA_PRIVATE_DIR constant, 2: why the folder cannot be used, for example "it is inside the web root" */
			esc_html__( 'The folder set with %1$s or the dpma_private_storage_parent filter cannot be used: %2$s. Choose a folder outside the web root that PHP can write to.', 'dantian-policy-management' ),
			'<code>DPMA_PRIVATE_DIR</code>',
			esc_html( $reasons[ $fault ] ?? $reasons['inside_web_root'] )
		) . '</p>';
		return $result;
	}

	/**
	 * The URL path of the plugin's private uploads folder, from the uploads base
	 * URL the reachability probe requests, so the deny rule names the folder that
	 * was tested (a relocated uploads directory included). Falls back to the
	 * default location when the base URL has no path.
	 *
	 * @return string Path with leading and trailing slash, e.g. /wp-content/uploads/dantian-policy-management/.
	 */
	private function private_storage_url_path(): string {
		$uploads = wp_upload_dir();
		$base    = empty( $uploads['baseurl'] ) ? '' : untrailingslashit( (string) $uploads['baseurl'] );
		$path    = '' === $base ? null : wp_parse_url( $base, PHP_URL_PATH );
		$prefix  = ( is_string( $path ) && '' !== $path ) ? untrailingslashit( $path ) : '/wp-content/uploads';

		return $prefix . '/' . Private_Storage::ROOT . '/';
	}

	/**
	 * The server rules that close the folder, as Site Health markup (the same rules
	 * as the readme FAQ): nginx, OpenLiteSpeed, Apache with `.htaccess` turned off,
	 * and IIS. The server this request reports itself as comes first; the others
	 * follow, because a proxy or CDN in front can serve the files while PHP names
	 * the server behind it.
	 *
	 * OpenLiteSpeed reads only rewrite rules from `.htaccess` and loads a changed
	 * file only after a graceful restart
	 * (https://docs.openlitespeed.org/config/rewriterules/), so the folder's own
	 * guard may never be read there; a rule in the site root's `.htaccess`, which
	 * it does load, closes the folder.
	 *
	 * @param string $url_path URL path of the private uploads folder, from private_storage_url_path().
	 * @return string Escaped HTML.
	 */
	private function deny_rule_markup( string $url_path ): string {
		$rules = array(
			'nginx'     => '<p>' . esc_html__( 'On nginx, add this to your server block and reload nginx (adjust the path if your uploads folder is elsewhere). Where nginx sits in front of Apache and serves files itself, as on Plesk and some cPanel servers, the rule goes in nginx\'s settings too (on Plesk: Additional nginx directives).', 'dantian-policy-management' ) . '</p>'
				. '<pre><code>' . esc_html( 'location ^~ ' . $url_path . ' { deny all; return 403; }' ) . '</code></pre>',
			'litespeed' => '<p>' . sprintf(
				/* translators: 1: the file name .htaccess, 2: the "# BEGIN WordPress" marker line in that file */
				esc_html__( 'On OpenLiteSpeed, which ignores the folder\'s own deny rule, add these lines to the %1$s file in your site\'s root folder, above the %2$s line, then restart the web server. Site Health checks the folder again each time it runs.', 'dantian-policy-management' ),
				'<code>.htaccess</code>',
				'<code># BEGIN WordPress</code>'
			) . '</p>'
				. '<pre><code>' . esc_html( "RewriteEngine On\nRewriteRule " . self::root_rewrite_pattern( $url_path ) . ' - [F,L,NC]' ) . '</code></pre>',
			'apache'    => '<p>' . esc_html__( 'On Apache with .htaccess files turned off (AllowOverride None), add this to the site\'s server configuration and reload Apache:', 'dantian-policy-management' ) . '</p>'
				. '<pre><code>' . esc_html( '<Directory "' . untrailingslashit( Private_Storage::base_dir() ) . "\">\n    Require all denied\n</Directory>" ) . '</code></pre>',
			'iis'       => '<p>' . sprintf(
				/* translators: 1: the file name web.config, 2: the URL path to deny */
				esc_html__( 'On IIS, the folder\'s own %1$s file closes it once the URL Rewrite module is installed. Otherwise, in IIS Manager open Request Filtering, and on the URL tab deny the sequence %2$s.', 'dantian-policy-management' ),
				'<code>web.config</code>',
				'<code>' . esc_html( $url_path ) . '</code>'
			) . '</p>',
		);

		$first = self::server_kind();
		if ( isset( $rules[ $first ] ) ) {
			$rules = array( $first => $rules[ $first ] ) + $rules;
		}
		return implode( '', $rules );
	}

	/**
	 * The kind of web server this request reports itself as: nginx, litespeed,
	 * apache, iis, or '' when the name says nothing known. Only orders the advice.
	 *
	 * @return string
	 */
	public static function server_kind(): string {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) ) : '';
		foreach ( array(
			'litespeed' => 'litespeed',
			'nginx'     => 'nginx',
			'iis'       => 'microsoft-iis',
			'apache'    => 'apache',
		) as $kind => $needle ) {
			if ( str_contains( $software, $needle ) ) {
				return $kind;
			}
		}
		return '';
	}

	/**
	 * The RewriteRule pattern for a folder, as written in the site root's
	 * `.htaccess`: per-directory rewrite patterns match the path without the
	 * directory's own prefix, so the home URL's path (a site in a subfolder) and
	 * the leading slash are removed, and a dot is escaped.
	 *
	 * @param string $url_path URL path with leading and trailing slash.
	 * @return string For example ^wp-content/uploads/dantian-policy-management/.
	 */
	public static function root_rewrite_pattern( string $url_path ): string {
		$home = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
		$home = is_string( $home ) ? trailingslashit( $home ) : '/';
		$path = str_starts_with( $url_path, $home ) ? substr( $url_path, strlen( $home ) ) : ltrim( $url_path, '/' );

		return '^' . str_replace( '.', '\\.', $path );
	}

	/**
	 * Test: does the repeat-view throttle's table exist?
	 *
	 * Without a persistent object cache the throttle that views and FAQ feedback
	 * share claims its windows in the `dpma_view_throttle` table, which
	 * Activator::create_tables() builds. The table is missing only when the
	 * database refused that build (dbDelta reports nothing); the build is retried
	 * at most hourly. While it is missing, every claim's statement fails, and a
	 * feedback submission fails closed: it is refused rather than accepted
	 * unthrottled. This says so, so that a refused submission has an explanation.
	 * With a persistent object cache the table is not used, so nothing is probed.
	 *
	 * @return array{label:string,status:string,badge:array{label:string,color:string},description:string,actions:string,test:string}
	 */
	public function test_view_throttle_table(): array {
		global $wpdb;

		$result = array(
			'label'       => __( 'Policy Management feedback throttle is ready', 'dantian-policy-management' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Policy Management', 'dantian-policy-management' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'The storage that limits how often a visitor can send FAQ feedback and register a view is in place.', 'dantian-policy-management' ) . '</p>',
			'actions'     => '',
			'test'        => 'dpma_view_throttle_table',
		);

		if ( wp_using_ext_object_cache() || dpma_table_exists( $wpdb->prefix . View_Throttle::TABLE ) ) {
			return $result;
		}

		$result['status']         = 'recommended';
		$result['badge']['color'] = 'orange';
		$result['label']          = __( 'Policy Management feedback is paused: a database table is missing', 'dantian-policy-management' );
		$result['description']    = '<p>' . esc_html__( 'FAQ feedback is refused because the table that limits how often a visitor can send it could not be created. The plugin tries to create it again at most once an hour; if this notice stays, check that the database user may create tables. Document and FAQ views are counted as usual in the meantime.', 'dantian-policy-management' ) . '</p>';

		return $result;
	}

	/**
	 * Test: does robots.txt ask crawlers to skip document PDF downloads? (F-6)
	 *
	 * The robots.txt WordPress generates gets the rule from {@see \Dpma\Robots_Txt}.
	 * A physical robots.txt in the site root is served by the web server instead,
	 * so no filter reaches it: when one exists without the rule, this says which
	 * lines to add. A direct test: one small file read, on the Site Health screen only.
	 *
	 * @return array{label:string,status:string,badge:array{label:string,color:string},description:string,actions:string,test:string}
	 */
	public function test_robots_txt(): array {
		$result = array(
			'label'       => __( 'Search crawlers skip Policy Management PDF downloads', 'dantian-policy-management' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Policy Management', 'dantian-policy-management' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'Each "Download PDF" link creates a PDF of its document. robots.txt asks search crawlers not to follow these links, because the document page itself is what search engines index.', 'dantian-policy-management' ) . '</p>',
			'actions'     => '',
			'test'        => 'dpma_robots_txt',
		);

		if ( ! get_option( 'blog_public' ) ) {
			// WordPress asks search engines to stay away from the whole site.
			return $result;
		}

		$path = self::physical_robots_txt_path();
		if ( '' === $path ) {
			return $result;
		}

		$fs   = Private_Storage::filesystem();
		$text = $fs ? $fs->get_contents( $path ) : false;
		if ( is_string( $text ) && Robots_Txt::has_rules( $text ) ) {
			return $result;
		}

		$result['status']         = 'recommended';
		$result['badge']['color'] = 'orange';
		$result['label']          = __( 'Search crawlers may follow Policy Management PDF download links', 'dantian-policy-management' );
		$result['description']    = '<p>' . esc_html__( 'This site has its own robots.txt file, which the web server sends instead of the one WordPress writes, so the plugin cannot add its rule to it. Crawlers that follow a document\'s "Download PDF" link make the site create a PDF for each visit. Add these lines under "User-agent: *" in that file (or in your SEO plugin\'s robots.txt editor, if it writes the file):', 'dantian-policy-management' ) . '</p>'
			. '<pre><code>' . esc_html( implode( "\n", Robots_Txt::rules() ) ) . '</code></pre>';
		if ( ! is_string( $text ) ) {
			$result['description'] .= '<p>' . esc_html__( 'The file could not be read, so it may already have these lines.', 'dantian-policy-management' ) . '</p>';
		}

		return $result;
	}

	/**
	 * Path of a physical robots.txt in the site root, or '' when there is none.
	 *
	 * @return string
	 */
	private static function physical_robots_txt_path(): string {
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		$path = trailingslashit( get_home_path() ) . 'robots.txt';
		return is_file( $path ) ? $path : '';
	}

	/**
	 * Test: is the audience record of every document and FAQ in good order?
	 *
	 * A DIRECT test that only reads the result the daily
	 * `dpma_audience_health_check` event stored (one non-autoloaded option) — no
	 * query of its own. Severities follow the design (D-8 section 6): a missing
	 * audience record is critical (the post is hidden from everyone but the
	 * bypass roles); the stored copy disagreeing with the terms is critical when
	 * it would WIDEN access.
	 *
	 * @return array{label:string,status:string,badge:array{label:string,color:string},description:string,actions:string,test:string}
	 */
	public function test_audience_storage(): array {
		$record = get_option( Cron::AUDIENCE_HEALTH_OPTION, array() );
		$counts = is_array( $record ) && isset( $record['counts'] ) && is_array( $record['counts'] ) ? $record['counts'] : null;

		$result = array(
			'label'       => __( 'Policy Management audience records are consistent', 'dantian-policy-management' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Policy Management', 'dantian-policy-management' ),
				'color' => 'blue',
			),
			'description' => '',
			'actions'     => '',
			'test'        => 'dpma_audience_storage',
		);

		if ( null === $counts ) {
			$result['label']       = __( 'Policy Management audience records have not been checked yet', 'dantian-policy-management' );
			$result['description'] = '<p>' . esc_html__( 'A daily background check looks for documents and FAQs whose audience record is missing or inconsistent. It has not run yet; its result will appear here.', 'dantian-policy-management' ) . '</p>';
			return $result;
		}

		$samples = isset( $record['sample_ids'] ) && is_array( $record['sample_ids'] ) ? $record['sample_ids'] : array();
		$count   = static function ( string $key ) use ( $counts ): int {
			return max( 0, (int) ( $counts[ $key ] ?? 0 ) );
		};
		/**
		 * The sample ids of a check, as a sentence.
		 *
		 * @param string $key Check key.
		 * @return string Escaped text, or ''.
		 */
		$examples = static function ( string $key ) use ( $samples ): string {
			$ids = isset( $samples[ $key ] ) && is_array( $samples[ $key ] ) ? array_slice( array_map( 'intval', $samples[ $key ] ), 0, 10 ) : array();
			if ( array() === $ids ) {
				return '';
			}
			return ' ' . sprintf(
				/* translators: %s: post IDs, such as "#12, #15" */
				esc_html__( 'For example: %s.', 'dantian-policy-management' ),
				esc_html( '#' . implode( ', #', $ids ) )
			);
		};

		// Severity: 0 informational, 1 recommended, 2 critical.
		$findings = array();

		$missing = $count( 'missing' );
		if ( $missing > 0 ) {
			$findings[] = array(
				2,
				sprintf(
					/* translators: %d: number of documents or FAQs */
					esc_html( _n( '%d document or FAQ has no audience record, so it is hidden from everyone except administrators and auditors. Open it and save its audience to restore access.', '%d documents or FAQs have no audience record, so they are hidden from everyone except administrators and auditors. Open each one and save its audience to restore access.', $missing, 'dantian-policy-management' ) ),
					$missing
				) . $examples( 'missing' ),
			);
		}

		$both = $count( 'sentinel_and_roles' );
		if ( $both > 0 ) {
			$findings[] = array(
				2,
				sprintf(
					/* translators: %d: number of documents or FAQs */
					esc_html( _n( '%d document or FAQ has both the "no Target Audience" marker and a role audience. The role audience applies. Save its audience again to repair it.', '%d documents or FAQs have both the "no Target Audience" marker and a role audience. The role audience applies. Save each audience again to repair them.', $both, 'dantian-policy-management' ) ),
					$both
				) . $examples( 'sentinel_and_roles' ),
			);
		}

		$removed = $count( 'removed_roles' );
		if ( $removed > 0 ) {
			$named = array();
			foreach ( isset( $record['removed_roles'] ) && is_array( $record['removed_roles'] ) ? $record['removed_roles'] : array() as $role ) {
				if ( ! is_array( $role ) ) {
					continue;
				}
				$docs    = max( 0, (int) ( $role['docs'] ?? 0 ) );
				$slug    = '<code>' . esc_html( (string) ( $role['slug'] ?? '' ) ) . '</code>';
				$named[] = ( \Dpma\Ack_Role_Store::TAXONOMY === ( $role['taxonomy'] ?? '' ) )
					? sprintf(
						/* translators: 1: role key, 2: number of documents */
						esc_html( _n( '%1$s (%2$d document, acknowledgement list)', '%1$s (%2$d documents, acknowledgement list)', $docs, 'dantian-policy-management' ) ),
						$slug,
						$docs
					)
					: sprintf(
						/* translators: 1: role key, 2: number of documents */
						esc_html( _n( '%1$s (%2$d document)', '%1$s (%2$d documents)', $docs, 'dantian-policy-management' ) ),
						$slug,
						$docs
					);
			}
			// The names are joined by core's translated list separators, so no English
			// punctuation is hard-coded; the part of the list that is not shown is a
			// whole translated sentence after it.
			$more      = $removed - count( $named );
			$remainder = $more > 0
				? ' ' . sprintf(
					/* translators: %d: number of further roles that are not named above */
					esc_html( _n( '%d more role is not named here.', '%d more roles are not named here.', $more, 'dantian-policy-management' ) ),
					$more
				)
				: '';

			$findings[] = array(
				1,
				sprintf(
					/* translators: 1: number of roles, 2: list of role keys */
					esc_html( _n( '%1$d role named in an audience or acknowledgement list no longer exists: %2$s. Nothing was changed, because removing it could open a restricted document. Add the role back, or choose a new audience for those documents.', '%1$d roles named in audience or acknowledgement lists no longer exist: %2$s. Nothing was changed, because removing them could open a restricted document. Add the roles back, or choose a new audience for those documents.', $removed, 'dantian-policy-management' ) ),
					$removed,
					wp_sprintf_l( '%l', $named )
				) . $remainder,
			);
		}

		$orphaned = $count( 'unregistered_only' );
		if ( $orphaned > 0 ) {
			$findings[] = array(
				1,
				sprintf(
					/* translators: %d: number of documents or FAQs */
					esc_html( _n( '%d document or FAQ lists only roles that no longer exist, so only administrators and auditors can open it.', '%d documents or FAQs list only roles that no longer exist, so only administrators and auditors can open them.', $orphaned, 'dantian-policy-management' ) ),
					$orphaned
				) . $examples( 'unregistered_only' ),
			);
		}

		// The stored copy of the audience (one release): disagreement that would
		// WIDEN access is critical; the rest is worth a look.
		$open = $count( 'parity_open_with_restricted_meta' );
		if ( $open > 0 ) {
			$findings[] = array(
				2,
				sprintf(
					/* translators: %d: number of documents or FAQs */
					esc_html( _n( '%d document or FAQ is restricted to roles by its stored audience copy but carries the "no Target Audience" marker, so more people can open it than that copy names (every signed-in user, unless it is Restricted or Confidential).', '%d documents or FAQs are restricted to roles by their stored audience copy but carry the "no Target Audience" marker, so more people can open them than that copy names (every signed-in user, unless they are Restricted or Confidential).', $open, 'dantian-policy-management' ) ),
					$open
				) . $examples( 'parity_open_with_restricted_meta' ),
			);
		}
		$unlisted = $count( 'parity_roles_not_in_meta' );
		if ( $unlisted > 0 ) {
			$findings[] = array(
				1,
				sprintf(
					/* translators: %d: number of documents or FAQs */
					esc_html( _n( '%d document or FAQ has an audience role its stored copy does not list.', '%d documents or FAQs have an audience role their stored copy does not list.', $unlisted, 'dantian-policy-management' ) ),
					$unlisted
				) . $examples( 'parity_roles_not_in_meta' ),
			);
		}
		$differ = $count( 'parity_count_mismatch' );
		if ( $differ > 0 ) {
			$findings[] = array(
				1,
				sprintf(
					/* translators: %d: number of documents or FAQs */
					esc_html( _n( '%d document or FAQ lists a different number of roles than its stored copy.', '%d documents or FAQs list a different number of roles than their stored copy.', $differ, 'dantian-policy-management' ) ),
					$differ
				) . $examples( 'parity_count_mismatch' ),
			);
		}
		if ( ( $open > 0 || $unlisted > 0 || $differ > 0 ) && empty( $record['parity']['complete'] ) ) {
			$findings[] = array(
				0,
				sprintf(
					/* translators: %d: post ID */
					esc_html__( 'The comparison with the stored copy has covered documents up to number %d so far and carries on tomorrow.', 'dantian-policy-management' ),
					max( 0, (int) ( $record['parity']['through'] ?? 0 ) )
				),
			);
		}

		$stray = $count( 'stray' );
		if ( $stray > 0 ) {
			$findings[] = array(
				0,
				sprintf(
					/* translators: %d: number of posts */
					esc_html( _n( '%d audience record points at something that is not a document or FAQ.', '%d audience records point at something that is not a document or FAQ.', $stray, 'dantian-policy-management' ) ),
					$stray
				) . $examples( 'stray' ),
			);
		}

		$worst = 0;
		$items = '';
		foreach ( $findings as $finding ) {
			$worst  = max( $worst, $finding[0] );
			$items .= '<li>' . $finding[1] . '</li>';
		}

		if ( 2 === $worst ) {
			$result['status']         = 'critical';
			$result['badge']['color'] = 'red';
			$result['label']          = __( 'Some Policy Management audience records are missing or inconsistent', 'dantian-policy-management' );
		} elseif ( 1 === $worst ) {
			$result['status']         = 'recommended';
			$result['badge']['color'] = 'orange';
			$result['label']          = __( 'Policy Management audience records have items to review', 'dantian-policy-management' );
		}

		$description = '';
		if ( isset( $record['at'] ) ) {
			$description .= '<p>' . sprintf(
				/* translators: %s: date and time of the last check */
				esc_html__( 'Last checked: %s.', 'dantian-policy-management' ),
				esc_html( wp_date( get_option( 'date_format', 'Y-m-d' ) . ' ' . get_option( 'time_format', 'H:i' ), (int) $record['at'] ) )
			) . '</p>';
		}
		if ( '' === $items ) {
			$description .= '<p>' . esc_html__( 'Every document and FAQ has an audience record that agrees with its stored copy.', 'dantian-policy-management' ) . '</p>';
		} else {
			$description .= '<ul>' . $items . '</ul>';
		}
		$result['description'] = $description;

		return $result;
	}
}
