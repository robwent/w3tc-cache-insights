<?php
/**
 * Uninstall cleanup: remove the plugin's option and transient.
 *
 * @package W3TC_Cache_Insights
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'w3tcci_activity' );
delete_option( 'w3tcci_activity_counts' );
delete_transient( 'w3tcci_snapshot' );

// Multisite: clean per-site data too.
if ( is_multisite() ) {
	$sites = get_sites( array( 'fields' => 'ids' ) );
	foreach ( $sites as $site_id ) {
		switch_to_blog( $site_id );
		delete_option( 'w3tcci_activity' );
		delete_option( 'w3tcci_activity_counts' );
		delete_transient( 'w3tcci_snapshot' );
		restore_current_blog();
	}
}
