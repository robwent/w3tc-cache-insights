<?php
/**
 * Plugin Name:       W3TC Cache Insights
 * Plugin URI:        https://github.com/robwent/w3tc-cache-insights
 * Description:        A lightweight dashboard that shows what W3 Total Cache is actually caching — sizes, entry counts, backend stats, recent purges and a live flush feed — plus a safe cleanup for leftover _old files and an opt-in origin cache primer that keeps the page cache warm after purges. Reuses W3TC's own measurement code; no debug logging or Pro licence required.
 * Version:           0.4.0
 * Requires at least:  5.6
 * Requires PHP:       7.2
 * Author:            Robert Went
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       w3tc-cache-insights
 * Update URI:        https://github.com/robwent/w3tc-cache-insights
 *
 * @package W3TC_Cache_Insights
 */

defined( 'ABSPATH' ) || exit;

define( 'W3TCCI_VERSION', '0.4.0' );
define( 'W3TCCI_FILE', __FILE__ );
define( 'W3TCCI_DIR', plugin_dir_path( __FILE__ ) );
define( 'W3TCCI_URL', plugin_dir_url( __FILE__ ) );

/**
 * Minimum W3TC version this addon has been verified against. W3TC exposes only
 * a small stable public surface (w3tc_config(), w3tc_flush_*(), documented
 * hooks); everything else this addon reads is internal and guarded at call
 * time. This constant powers the admin notice when the installed W3TC is older
 * than what we've tested.
 */
define( 'W3TCCI_MIN_W3TC_VERSION', '2.5.0' );

require_once W3TCCI_DIR . 'includes/class-cache-map.php';
require_once W3TCCI_DIR . 'includes/class-collector.php';
require_once W3TCCI_DIR . 'includes/class-purge-log.php';
require_once W3TCCI_DIR . 'includes/class-activity-log.php';
require_once W3TCCI_DIR . 'includes/class-primer-settings.php';
require_once W3TCCI_DIR . 'includes/class-primer-store.php';
require_once W3TCCI_DIR . 'includes/class-sitemap-reader.php';
require_once W3TCCI_DIR . 'includes/class-requester.php';
require_once W3TCCI_DIR . 'includes/class-primer.php';
require_once W3TCCI_DIR . 'includes/class-rest.php';
require_once W3TCCI_DIR . 'includes/class-admin.php';
require_once W3TCCI_DIR . 'includes/class-dashboard-widget.php';
require_once W3TCCI_DIR . 'includes/class-github-updater.php';
require_once W3TCCI_DIR . 'includes/class-plugin.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once W3TCCI_DIR . 'includes/class-cli.php';
}

/**
 * Create the primer's inventory table on activation (also ensured lazily
 * from the primer's own entry points, for updates without reactivation).
 */
register_activation_hook(
	__FILE__,
	static function () {
		if ( class_exists( '\W3TCCI\Primer_Store' ) ) {
			\W3TCCI\Primer_Store::ensure_schema();
		}
	}
);

/**
 * Boot the plugin once all plugins are loaded, so we can reliably detect W3TC.
 *
 * Guarded against a half-finished deploy: when the plugin is updated by copying
 * files individually, there's a brief window where this main file is already
 * the new version but an include is still mid-copy (0 bytes / truncated), so the
 * class isn't defined yet. Rather than fatal, we skip this request — the next
 * one (once the copy + any OPcache refresh completes) boots normally.
 *
 * @return void
 */
function w3tcci_bootstrap() {
	if ( ! class_exists( '\W3TCCI\Plugin' ) ) {
		return;
	}
	\W3TCCI\Plugin::instance()->init();
}
add_action( 'plugins_loaded', 'w3tcci_bootstrap', 20 );

// Self-hosted updates from GitHub releases (independent of W3TC being active,
// and guarded like the bootstrap above against half-finished deploys).
if ( class_exists( '\W3TCCI\GitHub_Updater' ) ) {
	( new \W3TCCI\GitHub_Updater() )->register();
}
