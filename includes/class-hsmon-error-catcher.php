<?php
/**
 * Records PHP fatal errors, with the plugin or theme they came from.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Writes the fatal error that ended a request, at shutdown.
 */
class HSMON_Error_Catcher {

	/**
	 * Error types that stop the request.
	 */
	const FATAL_TYPES = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

	/**
	 * Events waiting for shutdown, keyed by fingerprint.
	 *
	 * @var array<string, array>
	 */
	private static $buffer = array();

	/**
	 * Memory released at shutdown, so a request that ran out of memory can still be recorded.
	 *
	 * @var string|null
	 */
	private static $reserve = null;

	/**
	 * The fatal error as WordPress's fatal error handler or the start of its shutdown
	 * action saw it, before anything run there could raise an error of its own.
	 *
	 * @var array|null
	 */
	private static $fatal = null;

	/**
	 * Whether register() already ran.
	 *
	 * @var bool
	 */
	private static $registered = false;

	/**
	 * Install the shutdown function. Runs when the plugin file loads. A request that dies
	 * before then is recorded only by the must-use file of Catch errors earlier, which keeps
	 * the error for record_kept().
	 */
	public static function register() {
		if ( self::$registered ) {
			return;
		}
		self::$registered = true;
		self::$reserve    = str_repeat( ' ', 65536 );

		register_shutdown_function( array( __CLASS__, 'shutdown' ) );
		// WordPress registered its own shutdown function, which runs the shutdown action, before any plugin
		// loaded. A notice raised there, such as wp_ob_end_flush_all()'s under zlib output compression,
		// replaces the fatal error in error_get_last() before this plugin's shutdown function reads it.
		add_action( 'shutdown', array( __CLASS__, 'note_fatal' ), PHP_INT_MIN );
		// WordPress's fatal error handler runs before the shutdown action. On some versions, 6.5 among them, the
		// error page it draws raises "called incorrectly" notices on a site with WP_DEBUG on, which replace the
		// fatal error the same way. The handler passes the error to this filter before it draws the page.
		add_filter( 'wp_php_error_args', array( __CLASS__, 'note_handled_fatal' ), 10, 2 );
		// Tells the must-use file that this catcher records the request's fatal error itself.
		do_action( 'hsmon_error_catcher_started' );
	}

	/**
	 * Keep the fatal error that ended the request, first thing in WordPress's shutdown action.
	 */
	public static function note_fatal() {
		$last = error_get_last();
		if ( is_array( $last ) && ( $last['type'] & self::FATAL_TYPES ) ) {
			self::$fatal = $last;
		}
	}

	/**
	 * Keep the fatal error WordPress's fatal error handler is about to show its error page for.
	 *
	 * @param array      $args  The arguments of the error page, returned as they are.
	 * @param array|null $error What error_get_last() held when the handler started. Optional, since code that applies
	 *                          this filter with one argument would otherwise stop the shutdown functions after it.
	 * @return array
	 */
	public static function note_handled_fatal( $args, $error = null ) {
		if ( is_array( $error ) && isset( $error['type'] ) && ( $error['type'] & self::FATAL_TYPES ) ) {
			self::$fatal = $error;
		}

		return $args;
	}

	/**
	 * Shutdown: note the fatal error the request died of, if it did, then write it.
	 */
	public static function shutdown() {
		self::$reserve = null;

		try {
			$last = error_get_last();
			if ( ! ( is_array( $last ) && ( $last['type'] & self::FATAL_TYPES ) ) && null !== self::$fatal ) {
				$last = self::$fatal;
			}
			if ( is_array( $last ) && ( $last['type'] & self::FATAL_TYPES ) ) {
				self::collect( (string) $last['message'], (string) $last['file'], (int) $last['line'], self::trace_culprit( (string) $last['message'] ) );
			}
			self::flush();
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- monitoring must never break the page it watches.
		}
	}

	/**
	 * Write the collected events to the event table and empty the buffer. Called at shutdown.
	 *
	 * @return int Events written.
	 */
	private static function flush() {
		global $wpdb;

		$events       = self::$buffer;
		self::$buffer = array();

		if ( empty( $events ) || ! $wpdb instanceof wpdb ) {
			return 0;
		}

		// A request that died because the database went away must not print a second error.
		$suppressed = $wpdb->suppress_errors( true );
		$written    = 0;
		foreach ( $events as $event ) {
			$written += HSMON_Events::record( $event ) ? 1 : 0;
		}
		$wpdb->suppress_errors( $suppressed );

		return $written;
	}

	/**
	 * Where a file belongs: plugin:<folder>, mu-plugin:<name>, theme:<folder>, core or other.
	 *
	 * @param string $file Absolute path.
	 * @return string
	 */
	public static function source_of( $file ) {
		$file     = wp_normalize_path( (string) $file );
		$relative = plugin_basename( $file );
		$themes   = trailingslashit( wp_normalize_path( get_theme_root() ) );

		// plugin_basename() makes the path of a plugin's or a must-use plugin's file relative to the
		// folder that holds them, and leaves any other path whole.
		if ( '' !== $relative && trim( $file, '/' ) !== $relative ) {
			return ( self::in_mu_plugins( $file ) ? 'mu-plugin:' : 'plugin:' ) . self::first_part( $relative );
		}
		if ( 0 === strpos( $file, $themes ) ) {
			return 'theme:' . self::first_part( substr( $file, strlen( $themes ) ) );
		}

		$abspath = trailingslashit( wp_normalize_path( ABSPATH ) );
		if ( 0 === strpos( $file, $abspath . 'wp-includes/' ) || 0 === strpos( $file, $abspath . 'wp-admin/' ) ) {
			return 'core';
		}

		return 'other';
	}

	/**
	 * Whether a file is in the must-use plugins folder, the folder of the files wp_get_mu_plugins() lists.
	 *
	 * @param string $file Normalized absolute path.
	 * @return bool
	 */
	private static function in_mu_plugins( $file ) {
		$listed = wp_get_mu_plugins();

		return ! empty( $listed ) && 0 === strpos( $file, trailingslashit( wp_normalize_path( dirname( reset( $listed ) ) ) ) );
	}

	/**
	 * The folder, or the file name without .php, that a path relative to a plugins or themes folder starts with.
	 *
	 * @param string $relative Relative path.
	 * @return string
	 */
	private static function first_part( $relative ) {
		return (string) preg_replace( '/\.php$/', '', (string) strtok( $relative, '/' ) );
	}

	/**
	 * The plugin, theme or must-use plugin among the files of a PHP stack trace
	 * printed in an uncaught exception's message, for a fatal error raised in
	 * core code that a plugin called.
	 *
	 * @param string $message Error message, stack trace included.
	 * @return array|null Source, relative file and line of the first such frame.
	 */
	public static function trace_culprit( $message ) {
		if ( ! preg_match_all( '/#\d+ (\S+?)\((\d+)\)/', (string) $message, $frames, PREG_SET_ORDER ) ) {
			return null;
		}

		foreach ( $frames as $frame ) {
			$culprit = self::culprit_from( $frame[1], (int) $frame[2] );
			if ( null !== $culprit ) {
				return $culprit;
			}
		}

		return null;
	}

	/**
	 * A message without the server's install path and without its stack trace.
	 *
	 * @param string $message PHP error message.
	 * @return string
	 */
	public static function clean_message( $message ) {
		$message = (string) $message;
		$cut     = strpos( $message, 'Stack trace:' );
		if ( false !== $cut ) {
			$message = substr( $message, 0, $cut );
		}

		$root = trailingslashit( wp_normalize_path( ABSPATH ) );

		return trim( HSMON_Events::scrub_message( str_replace( array( $root, str_replace( '/', '\\', $root ), ABSPATH ), '', $message ) ) );
	}

	/**
	 * A culprit for a frame, if the frame is in a plugin, theme or must-use plugin other than this one.
	 *
	 * @param string $file Absolute path.
	 * @param int    $line Line.
	 * @return array|null
	 */
	private static function culprit_from( $file, $line ) {
		$source = self::source_of( $file );
		if ( in_array( $source, array( 'core', 'other', 'plugin:' . self::own_folder() ), true ) ) {
			return null;
		}

		return array(
			'source' => $source,
			'file'   => HSMON_Events::relative_path( $file ),
			'line'   => $line,
		);
	}

	/**
	 * This plugin's folder name, as source_of() names it.
	 *
	 * @return string
	 */
	private static function own_folder() {
		return self::first_part( plugin_basename( HSMON_PLUGIN_FILE ) );
	}

	/**
	 * Record the fatal errors that the must-use file of Catch errors earlier kept because
	 * they were raised before this catcher started, each with the request it ended. The file
	 * in mu-plugins can be an older version's copy, whose errors lack the keys added since
	 * (HSMON_Early::FATAL_OPTION): each of those gets a default.
	 *
	 * @param array $kept Errors as the must-use file keeps them.
	 * @return int Events written.
	 */
	public static function record_kept( array $kept ) {
		foreach ( $kept as $error ) {
			if ( ! is_array( $error ) || ! isset( $error['message'], $error['file'], $error['line'] ) ) {
				continue;
			}

			$message = (string) $error['message'];
			$time    = isset( $error['time'] ) ? (int) $error['time'] : 0;
			self::collect(
				$message,
				(string) $error['file'],
				(int) $error['line'],
				self::trace_culprit( $message ),
				array(
					'context'     => isset( $error['context'] ) ? sanitize_key( $error['context'] ) : 'front',
					'path'        => isset( $error['path'] ) ? sanitize_text_field( (string) $error['path'] ) : '',
					'occurrences' => isset( $error['count'] ) ? max( 1, (int) $error['count'] ) : 1,
					'seen_at'     => $time > 0 ? min( $time, time() ) : time(),
				)
			);
		}

		return self::flush();
	}

	/**
	 * Add a fatal error to the buffer.
	 *
	 * @param string     $message Message.
	 * @param string     $file    File.
	 * @param int        $line    Line.
	 * @param array|null $culprit Plugin or theme frame, used when the file is core code.
	 * @param array      $origin  The request it ended and how often, when that was not this request:
	 *                            context, path, occurrences and seen_at.
	 */
	private static function collect( $message, $file, $line, $culprit, array $origin = array() ) {
		$origin   = $origin + array(
			'context'     => self::context(),
			'path'        => self::request_path(),
			'occurrences' => 1,
			'seen_at'     => time(),
		);
		$relative = HSMON_Events::relative_path( $file );
		$identity = 'php|fatal|' . $relative . ':' . $line;

		$source = self::source_of( $file );
		if ( in_array( $source, array( 'core', 'other' ), true ) && is_array( $culprit ) ) {
			$source = $culprit['source'];
		}

		$details = array(
			'kind'    => 'fatal',
			'file'    => $relative,
			'line'    => $line,
			'context' => $origin['context'],
			'path'    => $origin['path'],
		);
		$limit   = self::limit_of( $message );
		if ( '' !== $limit ) {
			$details['limit'] = $limit;
		}
		if ( is_array( $culprit ) && $culprit['source'] === $source && $culprit['file'] !== $relative ) {
			$details['called_from'] = $culprit['file'] . ':' . $culprit['line'];
		}

		self::$buffer[ md5( $identity ) ] = array(
			'type'        => 'php_error',
			'severity'    => 'critical',
			'summary'     => self::clean_message( $message ),
			'identity'    => $identity,
			'source'      => $source,
			'details'     => $details,
			'occurrences' => $origin['occurrences'],
			'seen_at'     => $origin['seen_at'],
		);
	}

	/**
	 * Which limit a fatal error is, when PHP stopped the request for running out
	 * of memory or time: such an error carries no stack trace, so its file says
	 * only where PHP stopped, not which code used the memory or the time. Pure.
	 *
	 * @param string $message PHP error message.
	 * @return string memory, time, or an empty string.
	 */
	public static function limit_of( $message ) {
		if ( preg_match( '/^(Allowed memory size of \d+ bytes exhausted|Out of memory)/', (string) $message ) ) {
			return 'memory';
		}
		if ( preg_match( '/^Maximum execution time of \d+ seconds? exceeded/', (string) $message ) ) {
			return 'time';
		}

		return '';
	}

	/**
	 * What kind of request raised the error.
	 *
	 * @return string cli, cron, ajax, rest, admin or front.
	 */
	private static function context() {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return 'cli';
		}
		if ( wp_doing_cron() ) {
			return 'cron';
		}
		if ( wp_doing_ajax() ) {
			return 'ajax';
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			return 'rest';
		}

		return is_admin() ? 'admin' : 'front';
	}

	/**
	 * The path of the request, without its query string, which may carry personal data.
	 *
	 * @return string
	 */
	private static function request_path() {
		if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
			return '';
		}

		$path = wp_parse_url( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ), PHP_URL_PATH );

		return is_string( $path ) ? $path : '';
	}
}
