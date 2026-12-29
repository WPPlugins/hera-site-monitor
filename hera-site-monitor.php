<?php
/**
 * Plugin Name:       Hera Site Monitor
 * Plugin URI:        https://herapress.com/plugins/hera-site-monitor/
 * Description:       Find what is behind a critical error, a broken page or a problem that starts after an update, explained in plain words.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * WC requires at least: 8.0
 * WC tested up to:   11.4.1
 * Author:            HeraPress
 * Author URI:        https://herapress.com/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       hera-site-monitor
 * Domain Path:       /languages
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

define( 'HSMON_VERSION', '1.0.0' );
define( 'HSMON_DB_VERSION', '8' );
define( 'HSMON_PLUGIN_FILE', __FILE__ );
define( 'HSMON_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'HSMON_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-install.php';
require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-events.php';
require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-stats.php';
require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-error-catcher.php';

// As early as the plugin can, so errors raised later in the request, in this plugin's other files too, are seen.
HSMON_Error_Catcher::register();

require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-page-check.php';
require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-changes.php';
require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-site-health.php';
require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-early.php';
require_once HSMON_PLUGIN_DIR . 'includes/hsmon-site-address.php';
require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-hub.php';
require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-connection.php';
require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-outbox.php';
require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-maintenance.php';

// Known before anything schedules the heartbeat: the request that activates the plugin never runs
// hsmon_init(), and wp_schedule_event() refuses a recurrence it does not know.
HSMON_Connection::add_schedule();

/**
 * The store checks read orders through wc_get_orders(), which works with both
 * order storages.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', HSMON_PLUGIN_FILE, true );
		}
	}
);

/**
 * Load the plugin once all plugins are loaded.
 */
function hsmon_init() {
	// The options read on every request, in one query.
	wp_prime_option_caches( array( 'hsmon_db_version', HSMON_Early::OPTION, HSMON_Early::FATAL_OPTION ) );
	HSMON_Install::maybe_upgrade();

	add_action( HSMON_Install::DAILY_HOOK, array( 'HSMON_Events', 'purge_expired' ) );
	HSMON_Page_Check::init();
	HSMON_Stats::init();
	HSMON_Changes::init();
	HSMON_Site_Health::init();
	HSMON_Early::init();
	HSMON_Connection::init();

	if ( class_exists( 'WooCommerce' ) ) {
		require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-woocommerce.php';
		HSMON_WooCommerce::init();
	}

	if ( is_admin() ) {
		require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-admin.php';
		require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-overview.php';
		require_once HSMON_PLUGIN_DIR . 'includes/class-hsmon-page-picker.php';
		HSMON_Admin::instance();
	}
}
add_action( 'plugins_loaded', 'hsmon_init' );

/**
 * On activation, create the event table and schedule the daily clean-up and
 * the hourly page checks. Activation sends nothing anywhere: the first page
 * check runs about 2 minutes later, and only asks this site for its own pages.
 */
function hsmon_activate() {
	HSMON_Install::install();
	HSMON_Early::sync();
}
register_activation_hook( HSMON_PLUGIN_FILE, 'hsmon_activate' );

/**
 * On deactivation the recorded events and the settings are kept;
 * uninstall.php removes them. The early catcher file leaves mu-plugins now,
 * and comes back on activation if it is still turned on.
 *
 * @param bool $network_wide Whether the plugin is deactivated for the whole network.
 */
function hsmon_deactivate( $network_wide = false ) {
	HSMON_Install::unschedule();
	// On a network the file serves every site where the plugin stays active: only a network deactivation removes it.
	if ( ! is_multisite() || $network_wide ) {
		HSMON_Early::remove();
	}
}
register_deactivation_hook( HSMON_PLUGIN_FILE, 'hsmon_deactivate' );
