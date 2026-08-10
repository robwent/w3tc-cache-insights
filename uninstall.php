<?php
/**
 * Uninstall cleanup: remove the plugin's options, transients and the
 * primer's inventory table.
 *
 * @package W3TC_Cache_Insights
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Delete one site's data.
 *
 * @return void
 */
function w3tcci_uninstall_site() {
	global $wpdb;

	delete_option( 'w3tcci_activity' );
	delete_option( 'w3tcci_activity_counts' );
	delete_option( 'w3tcci_primer_settings' );
	delete_option( 'w3tcci_primer_runs' );
	delete_option( 'w3tcci_sitemap_synced_at' );
	delete_option( 'w3tcci_db_version' );
	delete_transient( 'w3tcci_snapshot' );
	delete_transient( 'w3tcci_cachedir' );

	wp_clear_scheduled_hook( 'w3tcci_prime_tick' );

	// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}w3tcci_urls" );
}

w3tcci_uninstall_site();

// Multisite: clean per-site data too.
if ( is_multisite() ) {
	$sites = get_sites( array( 'fields' => 'ids' ) );
	foreach ( $sites as $site_id ) {
		switch_to_blog( $site_id );
		w3tcci_uninstall_site();
		restore_current_blog();
	}
}
