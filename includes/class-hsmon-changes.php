<?php
/**
 * Notices what changed on the site (updates, activations, theme and PHP
 * switches) so a problem can be tied to the change that came just before it.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a snapshot of versions and a log of the changes between snapshots.
 */
class HSMON_Changes {

	/**
	 * The versions of WordPress, PHP, the plugins and the theme at the last look.
	 */
	const SNAPSHOT_OPTION = 'hsmon_versions';

	/**
	 * The latest changes, newest last.
	 */
	const LOG_OPTION = 'hsmon_changes';

	/**
	 * The one-off WP-Cron event that checks the pages after a change.
	 */
	const RECHECK_HOOK = 'hsmon_after_change_check';

	/**
	 * Changes kept in the log.
	 */
	const LOG_SIZE = 100;

	/**
	 * Seconds after a change before the pages are checked, in a fresh request.
	 */
	const RECHECK_DELAY = 90;

	/**
	 * How long after a change a new problem is tied to it, in seconds.
	 */
	const WINDOW = HOUR_IN_SECONDS;

	/**
	 * Whether a look is due at the end of this request.
	 *
	 * @var bool
	 */
	private static $pending = false;

	/**
	 * The WordPress version that core reported, in this request, it had just updated to.
	 *
	 * @var string|null
	 */
	private static $updated_core = null;

	/**
	 * Hook into the moments a change can happen.
	 */
	public static function init() {
		add_action( '_core_updated_successfully', array( __CLASS__, 'core_updated' ) );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'after_update' ), 20 );
		add_action( 'automatic_updates_complete', array( __CLASS__, 'after_update' ), 20 );
		add_action( 'activated_plugin', array( __CLASS__, 'look_later' ) );
		add_action( 'deactivated_plugin', array( __CLASS__, 'look_later' ) );
		add_action( 'switch_theme', array( __CLASS__, 'look_later' ) );
		add_action( HSMON_Install::DAILY_HOOK, array( __CLASS__, 'daily' ) );
		add_action( self::RECHECK_HOOK, array( 'HSMON_Page_Check', 'run_all' ) );
	}

	/**
	 * Keep the version core just updated to. Core leaves the global $wp_version
	 * at the version that started this request, and fires this before
	 * upgrader_process_complete.
	 *
	 * @param string $version The new WordPress version.
	 */
	public static function core_updated( $version ) {
		self::$updated_core = (string) $version;
	}

	/**
	 * After an update: look now, since the files on disk are already the new ones.
	 */
	public static function after_update() {
		self::detect( 'hook', true );
	}

	/**
	 * After an activation, deactivation or theme switch: look once, when the request ends.
	 */
	public static function look_later() {
		if ( ! self::$pending ) {
			self::$pending = true;
			add_action( 'shutdown', array( __CLASS__, 'look_at_shutdown' ) );
		}
	}

	/**
	 * The look queued by look_later().
	 */
	public static function look_at_shutdown() {
		self::$pending = false;
		// uninstall.php ran in this same request, as with `wp plugin uninstall --deactivate`: write nothing back.
		if ( false === get_option( 'hsmon_db_version' ) ) {
			return;
		}
		self::detect( 'hook', true );
	}

	/**
	 * The daily look, which also catches changes made outside WordPress, such as files uploaded by SFTP or git.
	 */
	public static function daily() {
		self::detect( 'found', false );
	}

	/**
	 * Compare the site with the last snapshot, log the differences and store the new snapshot.
	 *
	 * @param string $how     hook when WordPress reported the change as it happened, found when a later look noticed it.
	 * @param bool   $recheck Whether to check the pages again shortly after.
	 * @return array[] The changes found.
	 */
	public static function detect( $how = 'found', $recheck = false ) {
		if ( function_exists( 'wp_clean_plugins_cache' ) ) {
			wp_clean_plugins_cache( false );
		}

		$current = self::current_snapshot();
		$stored  = get_option( self::SNAPSHOT_OPTION );

		if ( ! is_array( $stored ) || ( empty( $stored['plugins'] ) && empty( $stored['core'] ) ) ) {
			update_option( self::SNAPSHOT_OPTION, $current, false );
			return array();
		}

		$changes = self::diff( $stored, $current, time(), $how );
		if ( empty( $changes ) ) {
			return array();
		}

		$log = array_merge( (array) get_option( self::LOG_OPTION, array() ), $changes );
		update_option( self::LOG_OPTION, array_slice( $log, -self::LOG_SIZE ), false );
		update_option( self::SNAPSHOT_OPTION, $current, false );

		if ( $recheck ) {
			self::schedule_recheck();
		}

		return $changes;
	}

	/**
	 * Check the pages again a minute and a half from now, in a fresh request.
	 */
	public static function schedule_recheck() {
		if ( ! wp_next_scheduled( self::RECHECK_HOOK ) ) {
			wp_schedule_single_event( time() + self::RECHECK_DELAY, self::RECHECK_HOOK );
		}
	}

	/**
	 * Take a snapshot without logging anything, as on activation.
	 */
	public static function reset_snapshot() {
		update_option( self::SNAPSHOT_OPTION, self::current_snapshot(), false );
	}

	/**
	 * The versions in use now.
	 *
	 * @return array
	 */
	public static function current_snapshot() {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		$plugins = array();
		foreach ( get_plugins() as $file => $data ) {
			$plugins[ $file ] = array(
				'name'    => $data['Name'],
				'version' => $data['Version'],
				'active'  => in_array( $file, $active, true ),
			);
		}

		$theme  = wp_get_theme();
		$parent = $theme->parent();

		return array(
			'core'    => self::core_version(),
			'php'     => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
			'plugins' => $plugins,
			'theme'   => self::theme_data( $theme ),
			'parent'  => $parent ? self::theme_data( $parent ) : null,
		);
	}

	/**
	 * The changes between two snapshots. Pure.
	 *
	 * @param array  $earlier Earlier snapshot.
	 * @param array  $later   Later snapshot.
	 * @param int    $time    When the change was seen.
	 * @param string $how     hook or found.
	 * @return array[]
	 */
	public static function diff( array $earlier, array $later, $time, $how ) {
		$changes = array();
		$add     = function ( $kind, $action, $name, $from = '', $to = '' ) use ( &$changes, $time, $how ) {
			$changes[] = array(
				'time'   => (int) $time,
				'kind'   => $kind,
				'action' => $action,
				'name'   => (string) $name,
				'from'   => (string) $from,
				'to'     => (string) $to,
				'how'    => $how,
			);
		};

		if ( ! empty( $earlier['core'] ) && ! empty( $later['core'] ) && $earlier['core'] !== $later['core'] ) {
			$add( 'core', 'updated', 'WordPress', $earlier['core'], $later['core'] );
		}
		if ( ! empty( $earlier['php'] ) && ! empty( $later['php'] ) && $earlier['php'] !== $later['php'] ) {
			$add( 'php', 'changed', 'PHP', $earlier['php'], $later['php'] );
		}

		$old_plugins = isset( $earlier['plugins'] ) ? (array) $earlier['plugins'] : array();
		$new_plugins = isset( $later['plugins'] ) ? (array) $later['plugins'] : array();
		foreach ( $new_plugins as $file => $plugin ) {
			if ( ! isset( $old_plugins[ $file ] ) ) {
				$add( 'plugin', 'installed', $plugin['name'], '', $plugin['version'] );
				if ( $plugin['active'] ) {
					$add( 'plugin', 'activated', $plugin['name'] );
				}
				continue;
			}
			$before = $old_plugins[ $file ];
			if ( $before['version'] !== $plugin['version'] ) {
				$add( 'plugin', 'updated', $plugin['name'], $before['version'], $plugin['version'] );
			}
			if ( $before['active'] !== $plugin['active'] ) {
				$add( 'plugin', $plugin['active'] ? 'activated' : 'deactivated', $plugin['name'] );
			}
		}
		foreach ( array_diff_key( $old_plugins, $new_plugins ) as $plugin ) {
			$add( 'plugin', 'removed', $plugin['name'], $plugin['version'] );
		}

		foreach ( array( 'theme', 'parent' ) as $key ) {
			$before = isset( $earlier[ $key ] ) ? $earlier[ $key ] : null;
			$after  = isset( $later[ $key ] ) ? $later[ $key ] : null;
			if ( ! is_array( $before ) || ! is_array( $after ) ) {
				continue;
			}
			if ( $before['slug'] !== $after['slug'] ) {
				if ( 'theme' === $key ) {
					$add( 'theme', 'switched', $after['name'], $before['name'], $after['name'] );
				}
			} elseif ( $before['version'] !== $after['version'] ) {
				$add( 'theme', 'updated', $after['name'], $before['version'], $after['version'] );
			}
		}

		return $changes;
	}

	/**
	 * The latest changes, newest first.
	 *
	 * @param int $limit How many.
	 * @return array[]
	 */
	public static function recent( $limit = 10 ) {
		return array_slice( array_reverse( (array) get_option( self::LOG_OPTION, array() ) ), 0, max( 1, (int) $limit ) );
	}

	/**
	 * The changes in the hour before a problem was first seen, newest first, at
	 * most three. Hera Site Monitor's own installation or activation is left
	 * out: it is when the watching started, so a problem found then may be
	 * older. Its updates stay, since an update of this plugin can break a site
	 * too.
	 *
	 * @param string $first_seen Y-m-d H:i:s in UTC.
	 * @return array[]
	 */
	public static function before( $first_seen ) {
		$seen = strtotime( $first_seen . ' UTC' );
		if ( false === $seen ) {
			return array();
		}

		$found = array();
		foreach ( self::recent( self::LOG_SIZE ) as $change ) {
			if ( $change['time'] <= $seen && $change['time'] >= $seen - self::WINDOW && ! self::is_own_start( $change ) ) {
				$found[] = $change;
			}
		}

		return array_slice( $found, 0, 3 );
	}

	/**
	 * Whether a problem was first seen within an hour of Hera Site Monitor's own
	 * installation or activation, before or after the logged entry: the entry is
	 * logged at the first look after the activation, so problems recorded since
	 * the activation can come first.
	 *
	 * @param string $first_seen Y-m-d H:i:s in UTC.
	 * @return bool
	 */
	public static function near_own_start( $first_seen ) {
		$seen = strtotime( $first_seen . ' UTC' );
		if ( false === $seen ) {
			return false;
		}

		foreach ( self::recent( self::LOG_SIZE ) as $change ) {
			if ( self::is_own_start( $change ) && abs( (int) $change['time'] - $seen ) <= self::WINDOW ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a logged change is Hera Site Monitor itself being installed or activated.
	 *
	 * @param array $change A logged change.
	 * @return bool
	 */
	public static function is_own_start( array $change ) {
		static $own = null;
		if ( null === $own ) {
			// The log keeps the Plugin Name header as get_plugins() reads it, untranslated.
			$own = (string) get_file_data( HSMON_PLUGIN_FILE, array( 'name' => 'Plugin Name' ) )['name'];
		}

		return isset( $change['kind'], $change['action'], $change['name'] )
			&& 'plugin' === $change['kind']
			&& in_array( $change['action'], array( 'installed', 'activated' ), true )
			&& $own === $change['name'];
	}

	/**
	 * A change in words, such as "Plugin WooCommerce updated from 11.1.0 to 11.2.1".
	 *
	 * @param array $change A logged change.
	 * @return string
	 */
	public static function describe( array $change ) {
		$name = $change['name'];
		$from = $change['from'];
		$to   = $change['to'];

		switch ( $change['kind'] . ':' . $change['action'] ) {
			case 'plugin:updated':
				/* translators: 1: plugin name, 2: old version, 3: new version. */
				return sprintf( __( 'Plugin %1$s updated from %2$s to %3$s', 'hera-site-monitor' ), $name, $from, $to );
			case 'plugin:installed':
				/* translators: 1: plugin name, 2: version. */
				return sprintf( __( 'Plugin %1$s %2$s installed', 'hera-site-monitor' ), $name, $to );
			case 'plugin:removed':
				/* translators: %s: plugin name. */
				return sprintf( __( 'Plugin %s removed', 'hera-site-monitor' ), $name );
			case 'plugin:activated':
				/* translators: %s: plugin name. */
				return sprintf( __( 'Plugin %s activated', 'hera-site-monitor' ), $name );
			case 'plugin:deactivated':
				/* translators: %s: plugin name. */
				return sprintf( __( 'Plugin %s deactivated', 'hera-site-monitor' ), $name );
			case 'theme:updated':
				/* translators: 1: theme name, 2: old version, 3: new version. */
				return sprintf( __( 'Theme %1$s updated from %2$s to %3$s', 'hera-site-monitor' ), $name, $from, $to );
			case 'theme:switched':
				/* translators: 1: previous theme name, 2: new theme name. */
				return sprintf( __( 'Theme switched from %1$s to %2$s', 'hera-site-monitor' ), $from, $to );
			case 'core:updated':
				/* translators: 1: old WordPress version, 2: new WordPress version. */
				return sprintf( __( 'WordPress updated from %1$s to %2$s', 'hera-site-monitor' ), $from, $to );
			case 'php:changed':
				/* translators: 1: old PHP version, 2: new PHP version. */
				return sprintf( __( 'PHP changed from %1$s to %2$s', 'hera-site-monitor' ), $from, $to );
			default:
				return $name;
		}
	}

	/**
	 * The WordPress version now installed: the one core reported updating to in
	 * this request, otherwise the one running.
	 *
	 * @return string
	 */
	private static function core_version() {
		return null !== self::$updated_core ? self::$updated_core : (string) get_bloginfo( 'version' );
	}

	/**
	 * The part of a theme the snapshot keeps.
	 *
	 * @param WP_Theme $theme Theme.
	 * @return array{slug: string, name: string, version: string}
	 */
	private static function theme_data( $theme ) {
		return array(
			'slug'    => (string) $theme->get_stylesheet(),
			'name'    => (string) $theme->get( 'Name' ),
			'version' => (string) $theme->get( 'Version' ),
		);
	}
}
