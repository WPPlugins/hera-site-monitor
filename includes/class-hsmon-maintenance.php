<?php
/**
 * Whether WordPress shows visitors a maintenance or coming soon page, and
 * what turned it on, as WordPress itself knows it. HeraPress sees such a page
 * from outside only by its words; this says for sure.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads the switches of WordPress and of the usual maintenance plugins.
 */
class HSMON_Maintenance {

	/**
	 * The maintenance mode in force, or null when visitors see the site.
	 *
	 * @return array{mode: string, source_type: string, source_slug: string}|null
	 */
	public static function current() {
		// WordPress writes this file while it installs updates and shows its maintenance page for
		// 10 minutes at most after the time it holds.
		$started = self::update_started();
		if ( $started && time() - $started < 10 * MINUTE_IN_SECONDS ) {
			return self::mode( 'core_update', 'core', '' );
		}

		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		foreach ( array(
			'coming-soon/coming-soon.php' => 'coming-soon',
			'seedprod-coming-soon-pro-5/seedprod-coming-soon-pro-5.php' => 'seedprod-coming-soon-pro-5',
		) as $file => $slug ) {
			if ( is_plugin_active( $file ) ) {
				$found = self::seedprod( get_option( 'seedprod_settings' ), $slug );
				if ( $found ) {
					return $found;
				}
			}
		}
		if ( is_plugin_active( 'wp-maintenance-mode/wp-maintenance-mode.php' ) ) {
			$settings = get_option( 'wpmm_settings' );
			if ( is_array( $settings ) && isset( $settings['general']['status'] ) && 1 === (int) $settings['general']['status'] ) {
				return self::mode( 'maintenance', 'plugin', 'wp-maintenance-mode' );
			}
		}
		if ( is_plugin_active( 'cmp-coming-soon-maintenance/niteo-cmp.php' ) && '1' === (string) get_option( 'niteoCS_status', '0' ) ) {
			// 1 is maintenance, 2 coming soon, 3 a redirect to another site, which shows no page here.
			$activation = (string) get_option( 'niteoCS_activation', '2' );
			if ( '1' === $activation || '2' === $activation ) {
				return self::mode( '1' === $activation ? 'maintenance' : 'coming_soon', 'plugin', 'cmp-coming-soon-maintenance' );
			}
		}
		if ( is_plugin_active( 'maintenance/maintenance.php' ) && self::webfactory_on( get_option( 'mtnc-options' ), get_option( 'maintenance_options' ) ) ) {
			return self::mode( 'maintenance', 'plugin', 'maintenance' );
		}
		if ( is_plugin_active( 'elementor/elementor.php' ) ) {
			$mode = (string) get_option( 'elementor_maintenance_mode_mode', '' );
			// Elementor shows its mode only once a template is chosen for it.
			if ( ( 'maintenance' === $mode || 'coming_soon' === $mode ) && (int) get_option( 'elementor_maintenance_mode_template_id', 0 ) > 0 ) {
				return self::mode( $mode, 'plugin', 'elementor' );
			}
		}
		// WooCommerce's coming soon mode can cover only the store pages, which leaves the site itself open.
		if ( class_exists( 'WooCommerce' ) && 'yes' === get_option( 'woocommerce_coming_soon' ) && 'yes' !== get_option( 'woocommerce_store_pages_only' ) ) {
			return self::mode( 'coming_soon', 'plugin', 'woocommerce' );
		}

		return null;
	}

	/**
	 * When WordPress started the update its .maintenance file is for, or 0.
	 * The file is read, never run: wp_is_maintenance_mode() would run it, and
	 * WP-CLI turns that function off.
	 *
	 * @return int Unix time.
	 */
	public static function update_started() {
		if ( ! is_readable( ABSPATH . '.maintenance' ) ) {
			return 0;
		}
		$code = (string) file_get_contents( ABSPATH . '.maintenance' );

		return preg_match( '/\$upgrading\s*=\s*(\d+)/', $code, $match ) ? (int) $match[1] : 0;
	}

	/**
	 * Whether Maintenance by WebFactory is on. Version 4.30 and later keep the
	 * switch in mtnc-options; earlier versions kept it in maintenance_options,
	 * which 4.30 reads once when it upgrades and then leaves behind, so the old
	 * switch counts only where the new one does not exist. Pure.
	 *
	 * @param mixed $current The mtnc-options option.
	 * @param mixed $legacy  The maintenance_options option.
	 * @return bool
	 */
	public static function webfactory_on( $current, $legacy ) {
		if ( is_array( $current ) && isset( $current['options'] ) && is_array( $current['options'] ) && array_key_exists( 'status', $current['options'] ) ) {
			return 1 === (int) $current['options']['status'];
		}

		return is_array( $legacy ) && ! empty( $legacy['state'] ) && '1' === (string) $legacy['state'];
	}

	/**
	 * SeedProd's switches, kept as JSON text in one option. Pure.
	 *
	 * @param mixed  $settings The seedprod_settings option.
	 * @param string $slug     The SeedProd plugin that is active.
	 * @return array|null
	 */
	public static function seedprod( $settings, $slug ) {
		$settings = is_string( $settings ) ? json_decode( $settings, true ) : $settings;
		if ( ! is_array( $settings ) ) {
			return null;
		}
		$on = function ( $key ) use ( $settings ) {
			return isset( $settings[ $key ] ) && in_array( $settings[ $key ], array( true, 1, '1', 'true' ), true );
		};
		if ( $on( 'enable_maintenance_mode' ) ) {
			return self::mode( 'maintenance', 'plugin', $slug );
		}
		if ( $on( 'enable_coming_soon_mode' ) ) {
			return self::mode( 'coming_soon', 'plugin', $slug );
		}

		return null;
	}

	/**
	 * One mode, in the hub's words.
	 *
	 * @param string $mode   maintenance, coming_soon or core_update.
	 * @param string $type   plugin, theme, core or unknown.
	 * @param string $slug   The plugin or theme, empty for core.
	 * @return array{mode: string, source_type: string, source_slug: string}
	 */
	private static function mode( $mode, $type, $slug ) {
		return array(
			'mode'        => $mode,
			'source_type' => $type,
			'source_slug' => $slug,
		);
	}
}
