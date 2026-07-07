<?php
/**
 * REST endpoints that back the admin dashboard.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes cache state under /w3tc-cache-insights/v1/ (read-only, except the
 * clean-old maintenance action).
 */
class REST {

	const NS = 'w3tc-cache-insights/v1';

	/**
	 * Register routes.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Define routes.
	 *
	 * @return void
	 */
	public function routes() {
		$args = array(
			'methods'             => \WP_REST_Server::READABLE,
			'permission_callback' => array( $this, 'can' ),
		);

		register_rest_route(
			self::NS,
			'/overview',
			array_merge(
				$args,
				array( 'callback' => array( $this, 'overview' ) )
			)
		);

		register_rest_route(
			self::NS,
			'/snapshot',
			array_merge(
				$args,
				array(
					'callback' => array( $this, 'snapshot' ),
					'args'     => array(
						'force' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				)
			)
		);

		register_rest_route(
			self::NS,
			'/pages',
			array_merge(
				$args,
				array(
					'callback' => array( $this, 'pages' ),
					'args'     => array(
						'limit' => array(
							'type'    => 'integer',
							'default' => 200,
							'minimum' => 1,
							'maximum' => 1000,
						),
					),
				)
			)
		);

		register_rest_route(
			self::NS,
			'/tree',
			array_merge(
				$args,
				array(
					'callback' => array( $this, 'tree' ),
					'args'     => array(
						'path' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				)
			)
		);

		register_rest_route(
			self::NS,
			'/cache-dir',
			array_merge(
				$args,
				array(
					'callback' => array( $this, 'cache_dir' ),
					'args'     => array(
						'force' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				)
			)
		);

		register_rest_route(
			self::NS,
			'/clean-old',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => array( $this, 'can' ),
				'callback'            => array( $this, 'clean_old' ),
				'args'                => array(
					'path' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/activity',
			array_merge(
				$args,
				array( 'callback' => array( $this, 'activity' ) )
			)
		);

		register_rest_route(
			self::NS,
			'/purge-log',
			array_merge(
				$args,
				array( 'callback' => array( $this, 'purge_log' ) )
			)
		);
	}

	/**
	 * Capability gate.
	 *
	 * @return bool
	 */
	public function can() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * GET /overview.
	 *
	 * @return \WP_REST_Response
	 */
	public function overview() {
		return rest_ensure_response( ( new Collector() )->get_overview() );
	}

	/**
	 * GET /snapshot.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function snapshot( $request ) {
		$force = (bool) $request->get_param( 'force' );
		return rest_ensure_response( ( new Collector() )->get_snapshot( $force ) );
	}

	/**
	 * GET /pages.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function pages( $request ) {
		$limit = (int) $request->get_param( 'limit' );
		return rest_ensure_response( ( new Collector() )->get_page_cache_urls( $limit ) );
	}

	/**
	 * GET /cache-dir.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function cache_dir( $request ) {
		$force = (bool) $request->get_param( 'force' );
		return rest_ensure_response( ( new Collector() )->get_cache_directory( $force ) );
	}

	/**
	 * POST /clean-old — delete `_old` regeneration copies under a path.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function clean_old( $request ) {
		$path = (string) $request->get_param( 'path' );
		return rest_ensure_response( ( new Collector() )->clean_old_files( $path ) );
	}

	/**
	 * GET /tree.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function tree( $request ) {
		$path = (string) $request->get_param( 'path' );
		return rest_ensure_response( ( new Collector() )->get_tree( $path ) );
	}

	/**
	 * GET /activity.
	 *
	 * @return \WP_REST_Response
	 */
	public function activity() {
		return rest_ensure_response(
			array(
				'entries' => Activity_Log::get_entries(),
				'counts'  => Activity_Log::get_counts(),
			)
		);
	}

	/**
	 * GET /purge-log.
	 *
	 * @return \WP_REST_Response
	 */
	public function purge_log() {
		return rest_ensure_response( array( 'modules' => ( new Purge_Log() )->get_all() ) );
	}
}
