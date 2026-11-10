<?php
/**
 * REST API Controller
 *
 * @package Dpma
 */

namespace Dpma;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/trait-rest-routing-auth.php';
require_once __DIR__ . '/trait-rest-content.php';
require_once __DIR__ . '/trait-rest-search-engine.php';
require_once __DIR__ . '/trait-rest-version-approval.php';

/**
 * Class REST_API
 *
 * Handles REST API endpoints for search and other AJAX operations.
 * Includes server-side caching to reduce database load on repeated searches.
 */
class REST_API {


	use REST_API_Routing_Trait;
	use REST_API_Content_Trait;
	use REST_API_Search_Trait;
	use REST_API_Version_Approval_Trait;


	/**
	 * Singleton instance
	 *
	 * @var REST_API|null
	 */
	private static ?REST_API $instance = null;

	/**
	 * API namespace
	 *
	 * @var string
	 */
	private string $namespace = 'dpma/v1';

	/**
	 * Search logs table
	 *
	 * @var string
	 */
	private string $search_logs_table;

	/**
	 * Search cache TTL in seconds (2 minutes).
	 */
	private const SEARCH_CACHE_TTL = 120;

	/**
	 * Get singleton instance
	 *
	 * @return REST_API
	 */
	public static function instance(): REST_API {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor
	 */
	private function __construct() {
		global $wpdb;
		$this->search_logs_table = $wpdb->prefix . 'dpma_search_logs';

		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_action( 'rest_api_init', array( Admin\Site_Health::class, 'register_rest_routes' ) );

		// Invalidate search cache when posts are updated
		add_action( 'save_post', array( $this, 'invalidate_search_cache' ), 10, 2 );
		add_action( 'delete_post', array( $this, 'invalidate_search_cache' ) );
	}
}
