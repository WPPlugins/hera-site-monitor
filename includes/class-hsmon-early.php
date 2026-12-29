<?php
/**
 * The optional early catcher: a must-use plugin that keeps a PHP fatal error
 * raised before this plugin's own error catcher starts, for this plugin to
 * record when it next loads. Added only when the owner turns it on, removed
 * when it is turned off and when this plugin is deactivated or deleted.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Copies the shipped mu-plugin file into place, removes it, and records what it kept.
 */
class HSMON_Early {

	/**
	 * yes when the owner turned the early catcher on.
	 */
	const OPTION = 'hsmon_early_catcher';

	/**
	 * This plugin's basename, kept while the box is ticked. The must-use file does nothing
	 * on a site without it, or while the plugin of that basename is not active. Unlike the
	 * plugin's other options it is autoloaded, since the must-use file reads it on every request.
	 */
	const PLUGIN_OPTION = 'hsmon_early_plugin';

	/**
	 * The fatal errors the must-use file kept because this plugin's error catcher had not started.
	 * After an update the plugin can run with an older copy of that file until an administrator who
	 * can install plugins opens wp-admin on a site where the box is ticked (maybe_refresh()). So this
	 * name and PLUGIN_OPTION never change, and the keys of each error are only ever added to, never
	 * renamed or removed: HSMON_Error_Catcher::record_kept() gives a key an older copy lacks a default.
	 */
	const FATAL_OPTION = 'hsmon_early_fatal';

	/**
	 * Network-wide, as the file is: the plugin version the file was last copied for, whether
	 * this plugin created the must-use folder, and why the last copy failed.
	 */
	const FILE_OPTION = 'hsmon_early_file';

	/**
	 * File name, the same in this plugin's mu-plugin folder and in mu-plugins.
	 */
	const FILE = 'hera-site-monitor-early.php';

	/**
	 * The header line that tells this plugin's file apart from another file of the same name.
	 */
	const MARKER = 'Plugin Name: Hera Site Monitor early error catcher';

	/**
	 * Follow the setting, and record what the must-use file kept.
	 */
	public static function init() {
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'after_setting_changed' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'after_setting_changed' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_refresh' ) );

		if ( self::enabled() ) {
			self::import();
		}
	}

	/**
	 * Whether the owner turned the early catcher on.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return 'yes' === get_option( self::OPTION, 'no' );
	}

	/**
	 * Whether the current user may turn the early catcher on or off: it writes a
	 * PHP file that every site of a network loads, so it takes the right to
	 * install plugins, which core withholds under DISALLOW_FILE_MODS and from
	 * everyone but network administrators on a multisite network.
	 *
	 * @return bool
	 */
	public static function can_change() {
		return current_user_can( 'install_plugins' );
	}

	/**
	 * Record the fatal errors the must-use file kept, and forget them.
	 *
	 * @return int Events written.
	 */
	public static function import() {
		$kept = get_option( self::FATAL_OPTION );
		// Of two requests that read the same errors, only the one whose delete removed them records them.
		if ( false === $kept || ! delete_option( self::FATAL_OPTION ) ) {
			return 0;
		}

		return is_array( $kept ) ? HSMON_Error_Catcher::record_kept( $kept ) : 0;
	}

	/**
	 * Why the box is ticked but its file is not in mu-plugins, for the settings screen.
	 *
	 * @return string
	 */
	public static function why_missing() {
		if ( ! wp_is_file_mod_allowed( 'hsmon_early_catcher' ) ) {
			return __( 'This site does not let plugins change its files (DISALLOW_FILE_MODS), so errors cannot be caught earlier.', 'hera-site-monitor' );
		}
		// The file there is not this plugin's.
		if ( '' !== self::listed() ) {
			return self::taken_message();
		}

		// The copy failed for a reason the settings showed once, right after the save: say it again.
		$state = self::file_state();
		if ( '' !== self::error_message( $state['error'] ) ) {
			return self::error_message( $state['error'] );
		}

		return __( 'The file is not in wp-content/mu-plugins. An administrator who can install plugins can save these settings to copy it again.', 'hera-site-monitor' );
	}

	/**
	 * Whether this plugin's file is in mu-plugins.
	 *
	 * @return bool
	 */
	public static function is_installed() {
		$file = self::listed();

		return '' !== $file && self::is_ours( $file );
	}

	/**
	 * Add or remove the file after the setting was saved, and say why if that failed.
	 */
	public static function after_setting_changed() {
		$result = self::sync();
		// The settings screen shows the reason; WP-CLI and other callers have no such screen.
		if ( is_wp_error( $result ) && function_exists( 'add_settings_error' ) ) {
			add_settings_error( self::OPTION, $result->get_error_code(), $result->get_error_message(), 'error' );
		}
	}

	/**
	 * Make mu-plugins match the setting: the current file when on, no file when off.
	 *
	 * @return true|\WP_Error
	 */
	public static function sync() {
		if ( self::enabled() ) {
			update_option( self::PLUGIN_OPTION, plugin_basename( HSMON_PLUGIN_FILE ), true );
			return self::install();
		}

		delete_option( self::PLUGIN_OPTION );
		// On a network the file serves every site that ticked the box, so one site's setting never removes it.
		return is_multisite() ? true : self::remove();
	}

	/**
	 * After an update the file in mu-plugins is the one the old version copied, and an update
	 * runs no activation hook: copy the current one, once per version of this plugin.
	 */
	public static function maybe_refresh() {
		if ( ! self::can_change() || ! self::enabled() ) {
			return;
		}

		$state = self::file_state();
		if ( HSMON_VERSION !== $state['version'] ) {
			self::sync();
		}
	}

	/**
	 * Copy the shipped file into mu-plugins, or refresh it after an update.
	 *
	 * @return true|\WP_Error
	 */
	public static function install() {
		$result = self::copy();
		// Kept until a copy works, so the settings can still say why once the message of the save is gone.
		self::set_file_state( 'error', is_wp_error( $result ) ? $result->get_error_code() : '' );

		return $result;
	}

	/**
	 * The copy itself, for install().
	 *
	 * @return true|\WP_Error
	 */
	private static function copy() {
		// Tried once per version, whatever the result: saving the settings tries again.
		self::set_file_state( 'version', HSMON_VERSION );

		if ( ! wp_is_file_mod_allowed( 'hsmon_early_catcher' ) ) {
			return new WP_Error( 'hsmon_early_file_mods', __( 'This site does not let plugins change its files (DISALLOW_FILE_MODS), so errors cannot be caught earlier.', 'hera-site-monitor' ) );
		}

		$filesystem = self::filesystem();
		if ( is_wp_error( $filesystem ) ) {
			return $filesystem;
		}

		$target = self::listed();
		if ( '' === $target ) {
			$folder = self::mu_folder();
			if ( ! $filesystem->is_dir( $folder ) ) {
				if ( ! $filesystem->mkdir( $folder ) ) {
					return new WP_Error( 'hsmon_early_folder', self::error_message( 'hsmon_early_folder' ) );
				}
				// Removed with the file, once nothing else is in it.
				self::set_file_state( 'made_folder', true );
			}
			$target = trailingslashit( $folder ) . self::FILE;
		}

		if ( $filesystem->exists( $target ) ) {
			if ( ! self::is_ours( $target ) ) {
				return new WP_Error( 'hsmon_early_taken', self::taken_message() );
			}
			if ( $filesystem->get_contents( $target ) === $filesystem->get_contents( self::source() ) ) {
				return true;
			}
		}

		if ( ! $filesystem->copy( self::source(), $target, true, FS_CHMOD_FILE ) ) {
			return new WP_Error( 'hsmon_early_copy', self::error_message( 'hsmon_early_copy' ) );
		}

		return true;
	}

	/**
	 * Remove this plugin's file from mu-plugins, and the folder too when this plugin created it
	 * and nothing else is in it. Another file of the same name is never touched.
	 *
	 * @return true|\WP_Error
	 */
	public static function remove() {
		$file = self::listed();
		if ( '' !== $file && self::is_ours( $file ) ) {
			// Whatever way WordPress writes files here: from WP-CLI, or after the site moved, the files can have another
			// owner than the one the copy was made with, and the file must not stay behind.
			wp_delete_file( $file );
			if ( file_exists( $file ) ) {
				return new WP_Error( 'hsmon_early_delete', __( 'The early catcher file could not be removed from wp-content/mu-plugins. You can delete it there yourself.', 'hera-site-monitor' ) );
			}
		}

		// Also when no file of this plugin was left to delete, as when it went missing: the version it was copied for is
		// forgotten with the rest, so the next visit that can copy it does (maybe_refresh()).
		$state = self::file_state();
		if ( $state['made_folder'] ) {
			self::remove_folder( self::mu_folder() );
		}
		delete_site_option( self::FILE_OPTION );

		return true;
	}

	/**
	 * Remove the must-use folder this plugin created, once nothing else is in it. As with the file, whatever
	 * way WordPress writes files here, and quietly when it cannot, as wp_delete_file() does.
	 *
	 * @param string $folder Path.
	 */
	private static function remove_folder( $folder ) {
		if ( ! class_exists( 'WP_Filesystem_Direct', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		}

		$direct = new WP_Filesystem_Direct( null );
		if ( array() === $direct->dirlist( $folder ) ) {
			$direct->rmdir( $folder );
		}
	}

	/**
	 * The shipped file.
	 *
	 * @return string
	 */
	public static function source() {
		return HSMON_PLUGIN_DIR . 'mu-plugin/' . self::FILE;
	}

	/**
	 * Where the first copy goes.
	 *
	 * @return string
	 */
	public static function target() {
		return trailingslashit( self::mu_folder() ) . self::FILE;
	}

	/**
	 * The must-use plugins folder. No WordPress function returns it before a file is in it,
	 * so the first copy, and the removal of a folder that copy created, read the constant
	 * here; the file itself is found with wp_get_mu_plugins() (listed()).
	 *
	 * @return string
	 */
	private static function mu_folder() {
		return WPMU_PLUGIN_DIR;
	}

	/**
	 * The must-use plugin with this plugin's file name, whoever it belongs to, or an empty string.
	 *
	 * @return string
	 */
	private static function listed() {
		foreach ( wp_get_mu_plugins() as $file ) {
			if ( self::FILE === basename( $file ) ) {
				return $file;
			}
		}

		return '';
	}

	/**
	 * Whether a file carries this plugin's header.
	 *
	 * @param string $file Path.
	 * @return bool
	 */
	private static function is_ours( $file ) {
		$data = get_file_data( $file, array( 'name' => 'Plugin Name' ) );

		return self::MARKER === 'Plugin Name: ' . $data['name'];
	}

	/**
	 * Why another file of the same name stops the copy.
	 *
	 * @return string
	 */
	private static function taken_message() {
		/* translators: %s: file name. */
		return sprintf( __( 'Another file named %s is already in wp-content/mu-plugins, so it was left alone.', 'hera-site-monitor' ), self::FILE );
	}

	/**
	 * Why the last copy failed, in words for the settings, or an empty string.
	 *
	 * @param string $code The WP_Error code of the copy.
	 * @return string
	 */
	private static function error_message( $code ) {
		switch ( $code ) {
			case 'hsmon_early_filesystem':
				return __( 'WordPress cannot write files directly on this server, so errors cannot be caught earlier. Everything else works as usual.', 'hera-site-monitor' );
			case 'hsmon_early_folder':
				return __( 'The wp-content/mu-plugins folder could not be created, so errors cannot be caught earlier.', 'hera-site-monitor' );
			case 'hsmon_early_copy':
				return __( 'The file could not be copied into wp-content/mu-plugins, so errors cannot be caught earlier.', 'hera-site-monitor' );
		}

		return '';
	}

	/**
	 * What is known about the file in mu-plugins.
	 *
	 * @return array{version: string, made_folder: bool, error: string}
	 */
	private static function file_state() {
		$state = get_site_option( self::FILE_OPTION, array() );
		$state = is_array( $state ) ? $state : array();

		return array(
			'version'     => isset( $state['version'] ) ? (string) $state['version'] : '',
			'made_folder' => ! empty( $state['made_folder'] ),
			'error'       => isset( $state['error'] ) ? (string) $state['error'] : '',
		);
	}

	/**
	 * Note one thing about the file in mu-plugins.
	 *
	 * @param string $key   version, made_folder or error.
	 * @param mixed  $value Its value.
	 */
	private static function set_file_state( $key, $value ) {
		$state         = self::file_state();
		$state[ $key ] = $value;
		update_site_option( self::FILE_OPTION, $state );
	}

	/**
	 * WordPress's filesystem, when it can write files directly. Asking for FTP
	 * details is not worth it for an optional file.
	 *
	 * @return \WP_Filesystem_Base|\WP_Error
	 */
	private static function filesystem() {
		global $wp_filesystem;

		require_once ABSPATH . 'wp-admin/includes/file.php';

		if ( 'direct' !== get_filesystem_method() || ! WP_Filesystem() ) {
			return new WP_Error( 'hsmon_early_filesystem', self::error_message( 'hsmon_early_filesystem' ) );
		}

		return $wp_filesystem;
	}
}
