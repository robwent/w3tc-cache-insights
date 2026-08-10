<?php
/**
 * Main orchestrator.
 *
 * @package W3TC_Cache_Insights
 */

namespace W3TCCI;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the addon together and gates everything behind an active W3TC install.
 */
class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton.
	 *
	 * @return Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Whether W3 Total Cache is present and active.
	 *
	 * We check for the public API function rather than the plugin file so we
	 * work regardless of how/where W3TC is installed (mu-plugin, symlink, etc.).
	 *
	 * @return bool
	 */
	public static function is_w3tc_active() {
		return function_exists( 'w3tc_config' ) && defined( 'W3TC_VERSION' );
	}

	/**
	 * Installed W3TC version, or empty string if not active.
	 *
	 * @return string
	 */
	public static function w3tc_version() {
		return defined( 'W3TC_VERSION' ) ? (string) W3TC_VERSION : '';
	}

	/**
	 * Asset version string that changes whenever the file changes, so a CDN or
	 * browser can't serve a stale admin.js/css after a deploy (the plugin
	 * version alone stays pinned between releases).
	 *
	 * @param string $rel Path relative to the plugin root, e.g. 'assets/admin.js'.
	 * @return string
	 */
	public static function asset_ver( $rel ) {
		$mtime = @filemtime( W3TCCI_DIR . ltrim( $rel, '/' ) ); // phpcs:ignore WordPress.PHP.NoSilentErrors.Discouraged
		return $mtime ? W3TCCI_VERSION . '.' . $mtime : W3TCCI_VERSION;
	}

	/**
	 * Initialise hooks.
	 *
	 * @return void
	 */
	public function init() {
		if ( ! self::is_w3tc_active() ) {
			add_action( 'admin_notices', array( $this, 'render_missing_w3tc_notice' ) );
			return;
		}

		// The activity feed listens on the front end + admin (flushes happen
		// anywhere), but stays cheap: it only writes when a flush fires.
		( new Activity_Log() )->register();

		if ( is_admin() ) {
			( new Admin() )->register();
			( new Dashboard_Widget() )->register();

			// Keep the WP-Cron fallback schedule in sync with settings.
			// Admin-only so front-end loads never pay the option read.
			add_action( 'admin_init', array( $this, 'reconcile_wpcron' ) );
		}

		( new REST() )->register();

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( '\WP_CLI' ) ) {
			\WP_CLI::add_command( 'cache-insights', '\W3TCCI\CLI' );
		}

		// WP-Cron fallback for hosts without CLI/system-cron access. The
		// handler re-checks settings at fire time; registering it is free.
		add_filter( 'cron_schedules', array( $this, 'cron_schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval
		add_action( 'w3tcci_prime_tick', array( $this, 'wpcron_tick' ) );
	}

	/**
	 * Add the fallback tick interval.
	 *
	 * @param array $schedules Cron schedules.
	 * @return array
	 */
	public function cron_schedules( $schedules ) {
		$schedules['w3tcci_5min'] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 5 minutes (W3TC Cache Insights)', 'w3tc-cache-insights' ),
		);
		return $schedules;
	}

	/**
	 * Schedule/unschedule the WP-Cron fallback to match settings. Also
	 * called after settings saves via REST.
	 *
	 * @return void
	 */
	public function reconcile_wpcron() {
		$settings  = Primer_Settings::all();
		$wanted    = ! empty( $settings['enabled'] ) && 'wpcron' === $settings['scheduler'];
		$scheduled = (bool) wp_next_scheduled( 'w3tcci_prime_tick' );

		if ( $wanted && ! $scheduled ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'w3tcci_5min', 'w3tcci_prime_tick' );
		} elseif ( ! $wanted && $scheduled ) {
			wp_clear_scheduled_hook( 'w3tcci_prime_tick' );
		}
	}

	/**
	 * One WP-Cron priming tick: small batch, hard time budget — this runs
	 * inside PHP-FPM alongside real traffic, so it must stay polite.
	 *
	 * @return void
	 */
	public function wpcron_tick() {
		$settings = Primer_Settings::all();

		if ( empty( $settings['enabled'] ) || 'wpcron' !== $settings['scheduler'] ) {
			return;
		}

		( new Primer() )->run(
			array(
				'batch'       => min( 25, max( 1, (int) $settings['batch_size'] ) ),
				'time_budget' => 20,
			)
		);
	}

	/**
	 * Tell the admin W3TC is required.
	 *
	 * @return void
	 */
	public function render_missing_w3tc_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>';
		echo esc_html__( 'W3TC Cache Insights needs W3 Total Cache to be installed and active.', 'w3tc-cache-insights' );
		echo '</p></div>';
	}
}
