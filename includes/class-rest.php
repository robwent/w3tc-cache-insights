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

		register_rest_route(
			self::NS,
			'/prime/status',
			array_merge(
				$args,
				array(
					'callback' => array( $this, 'prime_status' ),
					'args'     => array(
						'scan' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
				)
			)
		);

		register_rest_route(
			self::NS,
			'/prime/settings',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => array( $this, 'can' ),
				'callback'            => array( $this, 'prime_settings' ),
			)
		);

		register_rest_route(
			self::NS,
			'/prime/test',
			array(
				'methods'             => \WP_REST_Server::CREATABLE,
				'permission_callback' => array( $this, 'can' ),
				'callback'            => array( $this, 'prime_test' ),
				'args'                => array(
					'url' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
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
		$is_pro = false;
		if ( class_exists( '\W3TC\Util_Environment' ) && method_exists( '\W3TC\Util_Environment', 'is_w3tc_pro' ) && function_exists( 'w3tc_config' ) ) {
			$is_pro = (bool) \W3TC\Util_Environment::is_w3tc_pro( w3tc_config() );
		}

		return rest_ensure_response(
			array(
				'modules' => ( new Purge_Log() )->get_all(),
				'is_pro'  => $is_pro,
			)
		);
	}

	/**
	 * GET /prime/status — settings, inventory counts and run history for the
	 * priming panel. Being a web request, this is also where the server IP
	 * gets captured as a loopback-target suggestion (CLI can't see it).
	 *
	 * ?scan=true adds live warm/cold/due-refresh counts from a stat scan of
	 * the whole inventory — a stat is sub-microsecond warm, so even tens of
	 * thousands of URLs stay well inside a normal request.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function prime_status( $request ) {
		Primer_Settings::capture_detected_ip();
		Primer_Store::ensure_schema();

		$supported = Cache_Map::supported();

		$out = array(
			'supported'   => true === $supported,
			'reason'      => true === $supported ? '' : $supported,
			'settings'    => Primer_Settings::all(),
			'sitemap_url' => Primer_Settings::sitemap_url(),
			'max_load'    => Primer_Settings::effective_max_load(),
			'lifetime'    => true === $supported ? Cache_Map::lifetime() : 0,
			'counts'      => Primer_Store::counts(),
			'synced_at'   => Primer_Store::synced_at(),
			'runs'        => Primer_Store::runs(),
			'failing_urls' => Primer_Store::failing(),
		);

		if ( true === $supported && (bool) $request->get_param( 'scan' ) ) {
			$threshold   = max( 1, min( 100, (int) Primer_Settings::get( 'refresh_threshold_pct' ) ) );
			$refresh_age = $out['lifetime'] > 0 ? (int) floor( $out['lifetime'] * $threshold / 100 ) : 0;
			$scan        = array(
				'warm'        => 0,
				'cold'        => 0,
				'failing'     => 0,
				'due_refresh' => 0,
				'oldest_age'  => 0,
			);

			clearstatcache();
			foreach ( Primer_Store::inventory( (int) Primer_Settings::get( 'retry_failed_hours' ) ) as $row ) {
				$age = Cache_Map::age( (string) $row['url'] );
				if ( null === $age ) {
					if ( ! empty( $row['failing_recent'] ) ) {
						++$scan['failing'];
					} else {
						++$scan['cold'];
					}
					continue;
				}
				++$scan['warm'];
				$scan['oldest_age'] = max( $scan['oldest_age'], $age );
				if ( $refresh_age > 0 && $age >= $refresh_age ) {
					++$scan['due_refresh'];
				}
			}

			$out['scan'] = $scan;
		}

		return rest_ensure_response( $out );
	}

	/**
	 * POST /prime/settings — update primer settings (JSON body of key =>
	 * value; unknown keys ignored) and reconcile the WP-Cron fallback.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function prime_settings( $request ) {
		$updates = $request->get_json_params();
		$stored  = Primer_Settings::update( is_array( $updates ) ? $updates : array() );

		Plugin::instance()->reconcile_wpcron();

		return rest_ensure_response( array( 'settings' => $stored ) );
	}

	/**
	 * POST /prime/test — the end-to-end self-test behind the settings
	 * "Test" button: request a URL through the configured transport, then
	 * verify its cache file appeared.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function prime_test( $request ) {
		$url = trim( (string) $request->get_param( 'url' ) );

		return rest_ensure_response(
			Requester::self_test( Primer_Settings::all(), '' === $url ? null : $url, true )
		);
	}
}
