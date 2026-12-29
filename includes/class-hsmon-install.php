<?php
/**
 * Database table, options and scheduled clean-up.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades what the plugin stores.
 */
class HSMON_Install {

	/**
	 * The daily WP-Cron event that removes old events.
	 */
	const DAILY_HOOK = 'hsmon_daily_maintenance';

	/**
	 * The hourly WP-Cron event that checks the site's pages (HSMON_Page_Check::CRON_HOOK).
	 */
	const PAGE_CHECK_HOOK = 'hsmon_page_checks';

	/**
	 * The table that holds one row per distinct problem.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'hsmon_events';
	}

	/**
	 * Every option the plugin owns, with its default value. None is autoloaded.
	 *
	 * @return array<string, mixed>
	 */
	public static function default_options() {
		return array(
			'hsmon_db_version'     => '',
			'hsmon_retention_days' => 30,
			'hsmon_pages'          => array(),
			'hsmon_page_status'    => array(),
			'hsmon_page_baselines' => array(),
			'hsmon_versions'       => array(),
			'hsmon_changes'        => array(),
			'hsmon_wc_failed'      => array(),
			'hsmon_early_catcher'  => 'no',
			'hsmon_connection'     => array(),
			'hsmon_hub_state'      => array(),
			'hsmon_outbox'         => array(),
			'hsmon_stats'          => array(),
			'hsmon_page_history'   => array(),
			'hsmon_page_times'     => array(),
			'hsmon_hub_monitor'    => array(),
		);
	}

	/**
	 * Create or update the table, add missing options and schedule the clean-up.
	 */
	public static function install() {
		self::create_table();

		foreach ( self::default_options() as $name => $value ) {
			if ( false === get_option( $name ) ) {
				add_option( $name, $value, '', false );
			}
		}

		// The first snapshot of versions. An existing one is kept, so the changes
		// of an update that also updated this plugin are not lost.
		$versions = get_option( 'hsmon_versions' );
		if ( empty( $versions ) && class_exists( 'HSMON_Changes' ) ) {
			HSMON_Changes::reset_snapshot();
		}

		self::schedule_when_ready();
		update_option( 'hsmon_db_version', HSMON_DB_VERSION, false );
	}

	/**
	 * Run install() when the stored schema version is behind the code, which
	 * also covers a plugin updated without being reactivated.
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'hsmon_db_version' ) !== HSMON_DB_VERSION ) {
			self::install();
			return;
		}

		self::schedule_when_ready();
	}

	/**
	 * Schedule now, or at init when called earlier, as on plugins_loaded:
	 * wp_schedule_event() runs the cron_schedules filter, where plugins such
	 * as WooCommerce translate their labels, and translations load at init.
	 */
	public static function schedule_when_ready() {
		if ( did_action( 'init' ) ) {
			self::schedule();
			return;
		}
		add_action( 'init', array( __CLASS__, 'schedule' ) );
	}

	/**
	 * Seconds between scheduling the hourly page checks and their first run,
	 * so a new install shows its first results while the owner is still there.
	 */
	const FIRST_CHECK_DELAY = 2 * MINUTE_IN_SECONDS;

	/**
	 * Schedule the daily clean-up and the hourly page checks once.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY_HOOK );
		}
		if ( ! wp_next_scheduled( self::PAGE_CHECK_HOOK ) ) {
			wp_schedule_event( time() + self::FIRST_CHECK_DELAY, 'hourly', self::PAGE_CHECK_HOOK );
		}
		if ( class_exists( 'HSMON_Connection' ) ) {
			HSMON_Connection::schedule();
		}
	}

	/**
	 * Remove every scheduled event of the plugin.
	 */
	public static function unschedule() {
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		wp_clear_scheduled_hook( self::PAGE_CHECK_HOOK );
		wp_clear_scheduled_hook( 'hsmon_after_change_check' );
		wp_clear_scheduled_hook( 'hsmon_hub_heartbeat' );
		wp_clear_scheduled_hook( 'hsmon_hub_flush' );
	}

	/**
	 * Create the event table with dbDelta(), which also adds new columns on upgrade.
	 */
	private static function create_table() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table_name();
		$collate = $wpdb->get_charset_collate();

		// dbDelta() needs two spaces after PRIMARY KEY and each key on its own line.
		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				type varchar(32) NOT NULL,
				severity varchar(16) NOT NULL,
				fingerprint char(32) NOT NULL,
				source varchar(191) NOT NULL DEFAULT '',
				summary text NOT NULL,
				details longtext NULL,
				occurrences bigint(20) unsigned NOT NULL DEFAULT 1,
				first_seen datetime NOT NULL,
				last_seen datetime NOT NULL,
				resolved_at datetime NULL,
				reopened_at datetime NULL,
				ignored_at datetime NULL,
				ignored_count bigint(20) unsigned NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY fingerprint (fingerprint),
				KEY last_seen (last_seen),
				KEY type_severity (type, severity)
			) {$collate};"
		);
	}
}
