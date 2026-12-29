<?php
/**
 * Uninstall handler.
 *
 * Removes everything the plugin stored: the event table ({prefix}hsmon_events),
 * every hsmon_ option and transient, every scheduled task (the clean-up, the page checks and
 * the HeraPress heartbeat), each user's choice to fold the HeraPress card and
 * the early catcher file in wp-content/mu-plugins if it was turned on. A site connected to HeraPress tells the hub it leaves.
 * Events are diagnostics the plugin wrote itself, so nothing is kept. On a
 * multisite network every site is cleaned.
 *
 * @package HeraSiteMonitor
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// The rule that tells the connected site from a copy of it, which HSMON_Connection uses too.
require_once __DIR__ . '/includes/hsmon-site-address.php';
// What finds and removes the early catcher file.
require_once __DIR__ . '/includes/class-hsmon-early.php';

/**
 * Remove the plugin's data from the current site.
 */
function hsmon_uninstall_site() {
	global $wpdb;

	// A connected site tells HeraPress it leaves, so the hub ends the connection and deletes its data after 30 days.
	// A copy of the site at another address does not: the connection is the connected site's, which stays monitored.
	$hsmon_connection = get_option( 'hsmon_connection' );
	if ( is_array( $hsmon_connection ) && ! empty( $hsmon_connection['token'] ) && ! hsmon_is_copy( $hsmon_connection ) ) {
		$hsmon_plugin = get_file_data( __DIR__ . '/hera-site-monitor.php', array( 'version' => 'Version' ) );
		wp_remote_post(
			'https://api.herapress.com/api/v1/connections/' . rawurlencode( $hsmon_connection['token'] ) . '/disconnect',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/json',
					// The one every request to HeraPress carries (HSMON_Hub::request()), which the readme lists. WordPress's own names the site's address.
					'User-Agent' => 'HeraSiteMonitor/' . $hsmon_plugin['version'] . ' WordPress/' . get_bloginfo( 'version' ),
				),
			)
		);
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- dropping this plugin's own table on uninstall; core has no API for it.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'hsmon_events' ) );

	foreach ( array( 'hsmon_db_version', 'hsmon_retention_days', 'hsmon_pages', 'hsmon_page_status', 'hsmon_page_baselines', 'hsmon_versions', 'hsmon_changes', 'hsmon_wc_failed', 'hsmon_early_catcher', 'hsmon_early_plugin', 'hsmon_early_fatal', 'hsmon_connection', 'hsmon_hub_state', 'hsmon_outbox', 'hsmon_stats', 'hsmon_page_history', 'hsmon_page_times', 'hsmon_hub_monitor' ) as $hsmon_option ) {
		delete_option( $hsmon_option );
	}
	delete_metadata( 'user', 0, 'hsmon_hub_card', '', true );
	// The notices of Connect, Take new screenshots and Send a test alert, one per user, which expire after 10 minutes at most anyway.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- transients named per user; core can only delete them one name at a time.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_hsmon_' ) . '%', $wpdb->esc_like( '_transient_timeout_hsmon_' ) . '%' ) );

	wp_clear_scheduled_hook( 'hsmon_daily_maintenance' );
	wp_clear_scheduled_hook( 'hsmon_page_checks' );
	wp_clear_scheduled_hook( 'hsmon_after_change_check' );
	wp_clear_scheduled_hook( 'hsmon_hub_heartbeat' );
	wp_clear_scheduled_hook( 'hsmon_hub_flush' );
}

// The early catcher file, only when it is this plugin's, the way Health Check & Troubleshooting removes its own.
// Deactivation usually removed it already; on a network it can still be there.
HSMON_Early::remove();
delete_site_option( HSMON_Early::FILE_OPTION );

if ( is_multisite() ) {
	// Every site: get_sites() stops at 100 unless told otherwise.
	$hsmon_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $hsmon_sites as $hsmon_site_id ) {
		switch_to_blog( $hsmon_site_id );
		hsmon_uninstall_site();
		restore_current_blog();
	}
} else {
	hsmon_uninstall_site();
}
