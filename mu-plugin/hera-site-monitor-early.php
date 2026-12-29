<?php
/**
 * Plugin Name: Hera Site Monitor early error catcher
 * Description: Lets Hera Site Monitor record PHP fatal errors raised while WordPress loads the other plugins. Added and removed under Site Monitor > Settings. It does nothing while Hera Site Monitor is not active.
 * Version:     1.0.0
 * Author:      HeraPress
 * License:     GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

// Hera Site Monitor reads what this file writes, and after an update it can run with an older copy of this file until
// an administrator who can install plugins opens wp-admin on a site where the box is ticked. So the option names and
// the action hsmon_error_catcher_started never change, and the keys of a kept error are only ever added to.
( function () {
	// Hera Site Monitor keeps its basename here, autoloaded, while Catch errors earlier is ticked on this site. Read
	// from the autoloaded options, so a site of a network that did not tick the box costs no database query.
	$options = wp_load_alloptions();
	$plugin  = isset( $options['hsmon_early_plugin'] ) ? $options['hsmon_early_plugin'] : '';
	if ( ! is_string( $plugin ) || '' === $plugin ) {
		return;
	}
	$active = in_array( $plugin, (array) get_option( 'active_plugins', array() ), true );
	if ( ! $active && is_multisite() ) {
		$active = array_key_exists( $plugin, (array) get_site_option( 'active_sitewide_plugins', array() ) );
	}
	if ( ! $active ) {
		return;
	}

	$fatal_types = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
	// Released at shutdown, so a request that ran out of memory can still be recorded.
	$reserve = str_repeat( ' ', 65536 );
	$noted   = null;

	// A notice raised in WordPress's own shutdown action can replace the fatal error in error_get_last().
	add_action(
		'shutdown',
		function () use ( $fatal_types, &$noted ) {
			$last = error_get_last();
			if ( is_array( $last ) && ( $last['type'] & $fatal_types ) ) {
				$noted = $last;
			}
		},
		PHP_INT_MIN
	);
	// So can the error page of WordPress's fatal error handler, which runs before that action: on some versions,
	// 6.5 among them, it raises "called incorrectly" notices on a site with WP_DEBUG on. The handler passes the
	// error to this filter before it draws the page.
	add_filter(
		'wp_php_error_args',
		function ( $args, $error = null ) use ( $fatal_types, &$noted ) {
			if ( is_array( $error ) && isset( $error['type'] ) && ( $error['type'] & $fatal_types ) ) {
				$noted = $error;
			}
			return $args;
		},
		10,
		2
	);

	register_shutdown_function(
		function () use ( $fatal_types, &$reserve, &$noted ) {
			global $wpdb;

			$reserve = null;
			// Hera Site Monitor's own catcher started in time, and records the error itself.
			if ( did_action( 'hsmon_error_catcher_started' ) ) {
				return;
			}

			$last = error_get_last();
			if ( ! ( is_array( $last ) && ( $last['type'] & $fatal_types ) ) ) {
				$last = $noted;
			}
			if ( ! is_array( $last ) || ! $wpdb instanceof wpdb ) {
				return;
			}

			// A cut can split a character, and the database refuses an option that holds invalid UTF-8.
			$text = function ( $value, $length ) {
				$value = substr( (string) $value, 0, $length );
				if ( ! preg_match( '//u', $value ) ) {
					$value = function_exists( 'mb_scrub' ) ? mb_scrub( $value, 'UTF-8' ) : (string) preg_replace( '/[\x80-\xFF]/', '?', $value );
				}
				return $value;
			};

			if ( defined( 'WP_CLI' ) && WP_CLI ) {
				$context = 'cli';
			} elseif ( wp_doing_cron() ) {
				$context = 'cron';
			} elseif ( wp_doing_ajax() ) {
				$context = 'ajax';
			} elseif ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
				$context = 'rest';
			} else {
				$context = is_admin() ? 'admin' : 'front';
			}
			// The path only: the query string may carry personal data.
			$path = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH ) : '';

			// A request that died because the database went away must not print a second error.
			$suppressed = $wpdb->suppress_errors( true );
			try {
				$kept = get_option( 'hsmon_early_fatal', array() );
				$kept = is_array( $kept ) ? $kept : array();
				$key  = md5( $last['file'] . ':' . $last['line'] );
				$seen = isset( $kept[ $key ]['count'] ) ? (int) $kept[ $key ]['count'] : 0;
				unset( $kept[ $key ] );
				$kept[ $key ] = array(
					'message' => $text( $last['message'], 2000 ),
					'file'    => $text( $last['file'], 500 ),
					'line'    => (int) $last['line'],
					'time'    => time(),
					'count'   => $seen + 1,
					'context' => $context,
					'path'    => is_string( $path ) ? $text( $path, 200 ) : '',
				);
				// The five latest, and short: after a request ran out of memory there is little to spare.
				update_option( 'hsmon_early_fatal', array_slice( $kept, -5, null, true ), false );
			} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- monitoring must never break the page it watches.
			}
			$wpdb->suppress_errors( $suppressed );
		}
	);
} )();
