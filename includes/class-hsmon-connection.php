<?php
/**
 * The connection to HeraPress: Connect, the callback, Disconnect and the
 * heartbeat. Nothing here runs before the administrator clicks Connect
 * (WordPress.org guideline 7). The hub in these comments is HeraPress's
 * server, behind app.herapress.com and api.herapress.com.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Connects the site to a HeraPress account and keeps in touch with the hub.
 */
class HSMON_Connection {

	/**
	 * The stored connection: token, id, site_url, environment, plan_name, connected_at.
	 */
	const OPTION = 'hsmon_connection';

	/**
	 * What the plugin knows of the hub: last contact, config ETag, wait-until, outbox cursors.
	 */
	const STATE_OPTION = 'hsmon_hub_state';

	/**
	 * The heartbeat, every 15 minutes while connected.
	 */
	const HEARTBEAT_HOOK = 'hsmon_hub_heartbeat';

	/**
	 * A one-off send of the outbox, scheduled when a fatal error is recorded.
	 */
	const FLUSH_HOOK = 'hsmon_hub_flush';

	/**
	 * The heartbeat's WP-Cron schedule.
	 */
	const SCHEDULE = 'hsmon_fifteen_minutes';

	/**
	 * The admin-post action of the Connect button.
	 */
	const CONNECT_ACTION = 'hsmon_connect';

	/**
	 * The admin-post action the hub sends the browser back to.
	 */
	const CALLBACK_ACTION = 'hsmon_connect_callback';

	/**
	 * The admin-post action of the Disconnect button.
	 */
	const DISCONNECT_ACTION = 'hsmon_disconnect';

	/**
	 * The AJAX action an open Site Monitor screen asks while the site is connected.
	 */
	const CHECK_ACTION = 'hsmon_hub_check';

	/**
	 * How often open screens may ask HeraPress about the connection, in seconds.
	 */
	const CHECK_EVERY = 30;

	/**
	 * After HeraPress could not be reached or failed, open screens wait this
	 * long before asking it again, in seconds, so a hub that hangs does not
	 * hold a PHP worker for every open tab.
	 */
	const FAIL_WAIT = 120;

	/**
	 * What HeraPress saw of the site from outside, as data, with its etag,
	 * fetched_at and wait_until. Comments call that data the monitor results.
	 */
	const MONITOR_OPTION = 'hsmon_hub_monitor';

	/**
	 * The shape of that copy. A copy an earlier version of the plugin kept has
	 * other fields, so it is read again instead of shown.
	 */
	const MONITOR_FORMAT = 6;

	/**
	 * How old that copy may get before an open screen asks again, in seconds.
	 */
	const MONITOR_FRESH = 300;

	/**
	 * A copy whose screenshot links run out within this many seconds is read
	 * again without its ETag, so HeraPress sends new links: they are signed
	 * for 90 minutes, and HeraPress may answer 304 while they run out.
	 */
	const LINKS_MARGIN = 300;

	/**
	 * Without contact with HeraPress for this long, two heartbeats, its copy is
	 * no longer current; in seconds. Also the least time HeraPress's own last
	 * check may lag behind the copy before the copy counts as old news.
	 */
	const STALE_AFTER = 1800;

	/**
	 * How often HeraPress checks a free site from outside, in seconds, until a
	 * copy of what it saw says otherwise.
	 */
	const OUTSIDE_EVERY = 300;

	/**
	 * The only host thumbnails load from: HeraPress's image storage at Hetzner.
	 */
	const IMAGE_HOST = 'your-objectstorage.com';

	/**
	 * The admin-post action of Take new screenshots.
	 */
	const CAPTURE_ACTION = 'hsmon_take_screenshots';

	/**
	 * While new screenshots are on their way, an open screen asks for the
	 * monitor results this often, in seconds: the hub allows two reads a minute.
	 */
	const CAPTURE_POLL = 30;

	/**
	 * A request for new screenshots older than this, in seconds, is no longer
	 * waited for: HeraPress drops it after 30 minutes.
	 */
	const CAPTURE_WAIT = 1800;

	/**
	 * The admin-post action of Send a test alert.
	 */
	const TEST_ALERT_ACTION = 'hsmon_test_alert';

	/**
	 * Boxes of a changed screenshot kept at most, as many as the hub sends.
	 */
	const MAX_REGIONS = 10;

	/**
	 * The AJAX action of Connect Telegram.
	 */
	const TELEGRAM_ACTION = 'hsmon_telegram_code';

	/**
	 * The only host a Telegram link from HeraPress may point at.
	 */
	const TELEGRAM_HOST = 't.me';

	/**
	 * Hook into WordPress.
	 */
	public static function init() {
		add_action( self::HEARTBEAT_HOOK, array( __CLASS__, 'heartbeat' ) );
		add_action( self::FLUSH_HOOK, array( __CLASS__, 'flush' ) );
		add_action( 'admin_post_' . self::CONNECT_ACTION, array( __CLASS__, 'handle_connect' ) );
		add_action( 'admin_post_' . self::CALLBACK_ACTION, array( __CLASS__, 'handle_callback' ) );
		add_action( 'admin_post_' . self::DISCONNECT_ACTION, array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'wp_ajax_' . self::CHECK_ACTION, array( __CLASS__, 'handle_check' ) );
		add_action( 'admin_post_' . self::CAPTURE_ACTION, array( __CLASS__, 'handle_capture' ) );
		add_action( 'admin_post_' . self::TEST_ALERT_ACTION, array( __CLASS__, 'handle_test_alert' ) );
		add_action( 'wp_ajax_' . self::TEST_ALERT_ACTION, array( __CLASS__, 'handle_test_alert_ajax' ) );
		add_action( 'wp_ajax_' . self::TELEGRAM_ACTION, array( __CLASS__, 'handle_telegram_code' ) );
	}

	/**
	 * Make the 15-minute schedule known to WP-Cron.
	 */
	public static function add_schedule() {
		add_filter( 'cron_schedules', array( __CLASS__, 'cron_schedules' ) );
	}

	/**
	 * Add the 15-minute schedule.
	 *
	 * @param array $schedules WP-Cron schedules.
	 * @return array
	 */
	public static function cron_schedules( $schedules ) {
		// The filter is added when the plugin file loads, and code may read the schedules before
		// translations can load, which WordPress reports as a notice.
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => did_action( 'after_setup_theme' ) ? __( 'Every 15 minutes (Hera Site Monitor)', 'hera-site-monitor' ) : 'Every 15 minutes (Hera Site Monitor)',
		);

		return $schedules;
	}

	/**
	 * The stored connection, or an empty array.
	 *
	 * @return array
	 */
	public static function get() {
		$connection = get_option( self::OPTION, array() );

		return is_array( $connection ) ? $connection : array();
	}

	/**
	 * Whether the site is connected.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$connection = self::get();

		return ! empty( $connection['token'] );
	}

	/**
	 * A site's address as HeraPress tells one site from another; see
	 * hsmon_site_address().
	 *
	 * @param string $url An address, such as home_url( '/' ).
	 * @return string Such as example.com or example.com/shop.
	 */
	public static function site_address( $url ) {
		return hsmon_site_address( $url );
	}

	/**
	 * The address the site was connected with, kept so that a search and
	 * replace over the database does not change it; see hsmon_connected_address().
	 *
	 * @return string
	 */
	public static function connected_address() {
		return hsmon_connected_address( self::get() );
	}

	/**
	 * Whether this site now answers at another address than the one it was
	 * connected with: a copy of the database on a staging or local site, or
	 * a site moved to a new address. Such a copy sends HeraPress nothing, since
	 * its errors would be alerted as the connected site's, and its Disconnect
	 * forgets the connection here only, so the connected site stays monitored.
	 *
	 * @return bool
	 */
	public static function moved() {
		$connection = self::get();

		return ! empty( $connection['token'] ) && hsmon_is_copy( $connection );
	}

	/**
	 * Whether HeraPress treats the site as local, which it does not check
	 * from outside: the monitor results hold no uptime for it, and before the
	 * first of them the environment kept with the connection says so.
	 *
	 * @return bool
	 */
	public static function is_local() {
		$monitor = self::monitor();
		if ( null !== $monitor ) {
			return null === $monitor['uptime'];
		}
		$connection = self::get();

		return isset( $connection['environment'] ) && 'local' === $connection['environment'];
	}

	/**
	 * Whether the site is on HeraPress's free plan, as the monitor results last
	 * said. False before the first of them, when the plan is not known yet.
	 *
	 * @return bool
	 */
	public static function on_free_plan() {
		$monitor = self::monitor();

		return null !== $monitor && HSMON_Overview::free_plan( $monitor );
	}

	/**
	 * Whether HeraPress could not be reached, or failed, at the last try and
	 * has not answered since, within FAIL_WAIT seconds.
	 *
	 * @return bool
	 */
	public static function failing() {
		$state   = self::state();
		$error   = isset( $state['last_error'] ) ? (int) $state['last_error'] : 0;
		$contact = isset( $state['last_contact'] ) ? (int) $state['last_contact'] : 0;

		return $error > $contact && time() - $error < self::FAIL_WAIT;
	}

	/**
	 * What the plugin knows of the hub.
	 *
	 * @return array
	 */
	public static function state() {
		$state = get_option( self::STATE_OPTION, array() );

		return is_array( $state ) ? $state : array();
	}

	/**
	 * Merge values into the hub state.
	 *
	 * @param array $values Values.
	 */
	public static function update_state( array $values ) {
		update_option( self::STATE_OPTION, array_merge( self::state(), $values ), false );
	}

	/**
	 * The address of the hub's Connect page for this site.
	 *
	 * @return string
	 */
	public static function connect_url() {
		$callback = add_query_arg(
			array(
				'action'   => self::CALLBACK_ACTION,
				'_wpnonce' => wp_create_nonce( self::CALLBACK_ACTION ),
			),
			admin_url( 'admin-post.php' )
		);

		return add_query_arg(
			rawurlencode_deep(
				array(
					'site_url'       => home_url( '/' ),
					'callback_url'   => $callback,
					'product'        => 'hera-site-monitor',
					'plugin_version' => HSMON_VERSION,
					'wp_version'     => get_bloginfo( 'version' ),
				)
			),
			HSMON_Hub::APP . '/connect'
		);
	}

	/**
	 * The page of this site in the HeraPress dashboard: the link in the monitor
	 * results, whose path carries the site's public id, or, before the first of
	 * them, the numbered page, which the hub redirects to it.
	 *
	 * @return string
	 */
	public static function dashboard_url() {
		$monitor = self::monitor();
		if ( $monitor && '' !== $monitor['dashboard_url'] ) {
			return $monitor['dashboard_url'];
		}
		$connection = self::get();

		return empty( $connection['id'] ) ? HSMON_Hub::APP . '/' : HSMON_Hub::APP . '/sites/' . (int) $connection['id'];
	}

	/**
	 * The Connect button: send the browser to the hub.
	 */
	public static function handle_connect() {
		if ( ! current_user_can( HSMON_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'hera-site-monitor' ), 403 );
		}
		check_admin_referer( self::CONNECT_ACTION );

		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_app_host' ) );
		wp_safe_redirect( self::connect_url() );
		exit;
	}

	/**
	 * Allow the redirect to the hub's dashboard.
	 *
	 * @param string[] $hosts Allowed hosts.
	 * @return string[]
	 */
	public static function allow_app_host( $hosts ) {
		$hosts[] = (string) wp_parse_url( HSMON_Hub::APP, PHP_URL_HOST );

		return $hosts;
	}

	/**
	 * The hub sent the browser back with a one-time token: finish Connect. An
	 * error without a token, such as Cancel, ends it without asking HeraPress.
	 */
	public static function handle_callback() {
		if ( ! current_user_can( HSMON_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'hera-site-monitor' ), 403 );
		}
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::CALLBACK_ACTION ) ) {
			wp_die( esc_html__( 'This link has expired. Start again with Connect to HeraPress.', 'hera-site-monitor' ), 403 );
		}

		$token          = isset( $_GET['token'] ) ? sanitize_text_field( wp_unslash( $_GET['token'] ) ) : '';
		$callback_nonce = isset( $_GET['callback_nonce'] ) ? sanitize_text_field( wp_unslash( $_GET['callback_nonce'] ) ) : '';
		$error          = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';

		// Cancel on the hub's Connect page comes back as error=access_denied without a token (RFC 6749 4.1.2.1).
		if ( '' !== $error && '' === $token ) {
			$notice = 'access_denied' === $error ? 'connect-cancelled' : 'connect-failed';
			delete_transient( 'hsmon_connect_error_' . get_current_user_id() );
			$screen = admin_url( 'admin.php?page=' . HSMON_Admin::PAGE );
			// From an old tab after another tab connected the site, it changed nothing, so it says nothing.
			wp_safe_redirect( self::is_connected() ? $screen : add_query_arg( 'hsmon_notice', $notice, $screen ) );
			exit;
		}

		$was_connected = self::is_connected();
		$result        = self::complete( $token, $callback_nonce );
		if ( true === $result ) {
			$notice = 'connected';
		} elseif ( 'CONNECTION_ALREADY_ACTIVE' === $result->get_error_code() || ( $was_connected && self::is_connected() ) ) {
			// A callback opened again from the browser's history after Connect: the hub knows its token no more once rotated (404 INVALID_TOKEN), and the connection stands.
			$notice = 'already-connected';
		} else {
			// The free-site limit is information on what to do, not an error.
			$notice = 'SITE_LIMIT_REACHED' === $result->get_error_code() ? 'site-limit' : 'connect-failed';
			set_transient( 'hsmon_connect_error_' . get_current_user_id(), $result->get_error_message(), 10 * MINUTE_IN_SECONDS );
		}

		wp_safe_redirect( add_query_arg( 'hsmon_notice', $notice, admin_url( 'admin.php?page=' . HSMON_Admin::PAGE ) ) );
		exit;
	}

	/**
	 * Exchange the one-time token for the connection's credentials. The
	 * token came in the callback's address, so it may sit in the browser's
	 * history and the server's logs: the site asks for a new one with
	 * rotate_token, which ends the one from the address, and keeps only that.
	 *
	 * @param string $token          The token from the callback address.
	 * @param string $callback_nonce The nonce from the callback address.
	 * @return true|\WP_Error
	 */
	public static function complete( $token, $callback_nonce ) {
		if ( ! preg_match( '/^hera_conn_[A-Za-z0-9]{20,100}$/', (string) $token ) || ! preg_match( '/^[A-Za-z0-9]{16,128}$/', (string) $callback_nonce ) ) {
			return new WP_Error( 'INVALID_TOKEN', __( 'HeraPress sent back an incomplete answer. Start again with Connect to HeraPress.', 'hera-site-monitor' ) );
		}

		$response = HSMON_Hub::request(
			'POST',
			'/connect/complete',
			array(
				'token'          => $token,
				'callback_nonce' => $callback_nonce,
				'fingerprint'    => array(
					'plugin_version'  => HSMON_VERSION,
					'wp_version'      => get_bloginfo( 'version' ),
					'server_software' => isset( $_SERVER['SERVER_SOFTWARE'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ), 0, 64 ) : '',
				),
				'rotate_token'   => true,
			)
		);

		$data = isset( $response['body']['data'] ) && is_array( $response['body']['data'] ) ? $response['body']['data'] : array();
		if ( 200 === $response['code'] && ! empty( $data['connection']['id'] ) ) {
			$durable = isset( $data['token'] ) && is_string( $data['token'] ) && preg_match( '/^hera_conn_[A-Za-z0-9]{56}$/', $data['token'] ) ? $data['token'] : '';
			if ( '' === $durable ) {
				// A hub that ignored rotate_token left the address's token working: end that connection rather than keep a credential the logs may hold.
				HSMON_Hub::request( 'POST', '/connections/' . rawurlencode( $token ) . '/disconnect' );
				return new WP_Error( 'NO_TOKEN', __( 'HeraPress did not finish the connection safely, so this site is not connected. Start again with Connect to HeraPress.', 'hera-site-monitor' ) );
			}
			$site_url = isset( $data['connection']['site_url'] ) ? esc_url_raw( $data['connection']['site_url'] ) : '';
			update_option(
				self::OPTION,
				array(
					'token'        => $durable,
					'id'           => (int) $data['connection']['id'],
					'site_url'     => $site_url,
					'site_ref'     => hsmon_site_ref( hsmon_site_address( '' !== $site_url ? $site_url : home_url( '/' ) ) ),
					'environment'  => isset( $data['connection']['environment'] ) ? sanitize_key( $data['connection']['environment'] ) : '',
					'plan_name'    => isset( $data['plan_name'] ) ? sanitize_text_field( $data['plan_name'] ) : '',
					'connected_at' => time(),
				),
				false
			);
			update_option( self::STATE_OPTION, array(), false );
			update_option( self::MONITOR_OPTION, array(), false );
			HSMON_Outbox::reset();
			self::schedule();
			// The first heartbeat and the first events go a minute later, in a request of their own.
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::FLUSH_HOOK );

			return true;
		}

		$code = HSMON_Hub::error_code( $response );
		if ( 'CONNECTION_ALREADY_ACTIVE' === $code ) {
			return new WP_Error( $code, __( 'This site is already connected to HeraPress.', 'hera-site-monitor' ) );
		}
		if ( 0 === $response['code'] ) {
			return new WP_Error( 'UNREACHABLE', __( 'HeraPress could not be reached. Check that your server can make outgoing requests, then start again.', 'hera-site-monitor' ) );
		}
		$message = HSMON_Hub::error_message( $response );
		if ( in_array( $code, array( 'INVALID_NONCE', 'CONNECT_TIMEOUT', 'INVALID_TOKEN' ), true ) || '' === $message ) {
			$message = __( 'The connection was not finished in time. Start again with Connect to HeraPress.', 'hera-site-monitor' );
		}

		return new WP_Error( '' === $code ? 'HTTP_' . $response['code'] : $code, $message );
	}

	/**
	 * The Disconnect button.
	 */
	public static function handle_disconnect() {
		if ( ! current_user_can( HSMON_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'hera-site-monitor' ), 403 );
		}
		check_admin_referer( self::DISCONNECT_ACTION );
		$connection = self::get();
		$board      = self::dashboard_url();
		$told       = self::disconnect();

		$notice = 'disconnected';
		if ( 'copy' === $told || 'here' === $told ) {
			$notice = 'copy' === $told ? 'disconnected-copy' : 'disconnected-here';
			// The notice names the connected site and links its page in HeraPress, which the forgotten connection no longer gives.
			set_transient(
				'hsmon_disconnect_' . get_current_user_id(),
				array(
					'site'  => hsmon_connected_address( $connection ),
					'board' => $board,
				),
				10 * MINUTE_IN_SECONDS
			);
		}
		wp_safe_redirect( add_query_arg( 'hsmon_notice', $notice, admin_url( 'admin.php?page=' . HSMON_Admin::SETTINGS_PAGE ) ) );
		exit;
	}

	/**
	 * An open Site Monitor screen asks whether the connection still stands, so
	 * a disconnect in the HeraPress dashboard shows without waiting for the
	 * next heartbeat, whether HeraPress's view changed or became current
	 * again, and whether the screenshot links have run out. HeraPress is asked
	 * at most every CHECK_EVERY seconds, however many screens are open.
	 */
	public static function handle_check() {
		check_ajax_referer( self::CHECK_ACTION );
		if ( ! current_user_can( HSMON_Admin::CAPABILITY ) ) {
			wp_send_json_error( null, 403 );
		}

		$state = self::state();
		$due   = empty( $state['checked_at'] ) || time() - (int) $state['checked_at'] >= self::CHECK_EVERY;
		$wait  = ! empty( $state['wait_until'] ) && time() < (int) $state['wait_until'];
		if ( self::is_connected() && ! self::moved() && ! self::failing() && $due && ! $wait ) {
			self::update_state( array( 'checked_at' => time() ) );
			self::poll_config();
		}
		if ( self::monitor_due() ) {
			self::poll_monitor();
		}

		wp_send_json_success(
			array(
				'connected' => self::is_connected(),
				'monitor'   => null !== self::monitor(),
				'waiting'   => self::capture_waiting(),
				'telegram'  => self::telegram_linked(),
				'outside'   => self::outside_key(),
				'expired'   => self::links_expired(),
				// The screen asks less often while HeraPress does not answer.
				'reachable' => ! self::failing(),
			)
		);
	}

	/**
	 * The Connect Telegram button: a one-time code from HeraPress, handed to
	 * this admin's browser only, which draws its QR code and offers a new one
	 * once it runs out. The code is never stored; only when it runs out is
	 * kept, so the screen notices the link.
	 */
	public static function handle_telegram_code() {
		check_ajax_referer( self::TELEGRAM_ACTION );
		if ( ! current_user_can( HSMON_Admin::CAPABILITY ) ) {
			wp_send_json_error( null, 403 );
		}

		$code = self::telegram_link_code();
		if ( is_wp_error( $code ) ) {
			wp_send_json_error( array( 'message' => $code->get_error_message() ) );
		}
		// Seconds left rather than a time, so a browser whose clock is off still knows when the code ends.
		$code['expires_in'] = max( 0, $code['expires_at'] - time() );
		wp_send_json_success( $code );
	}

	/**
	 * Ask HeraPress for a one-time code that links a Telegram chat to this
	 * site's alerts.
	 *
	 * @return array{code: string, deep_link: string, group_link: string, expires_at: int}|WP_Error
	 */
	public static function telegram_link_code() {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'NOT_CONNECTED', __( 'This site is not connected to HeraPress.', 'hera-site-monitor' ) );
		}
		if ( self::moved() ) {
			return self::moved_error();
		}

		$response = HSMON_Hub::request( 'POST', '/connections/' . rawurlencode( self::get()['token'] ) . '/telegram/link-code' );
		// HeraPress's limit on codes, so a 429 here does not pause the site's other requests. A 409 says the site already has as many chats as its plan allows.
		if ( in_array( $response['code'], array( 403, 409, 429, 503 ), true ) ) {
			self::update_state(
				array(
					'last_contact'    => time(),
					'version_refused' => null,
				)
			);
			$message = HSMON_Hub::error_message( $response );
			$code    = HSMON_Hub::error_code( $response );
			if ( '' === $message ) {
				$message = 409 === $response['code']
					? __( 'This site already sends alerts to as many Telegram chats as its plan allows. Unlink a chat in your HeraPress dashboard to connect another.', 'hera-site-monitor' )
					: __( 'HeraPress cannot link Telegram right now. Try again later.', 'hera-site-monitor' );
			}
			return new WP_Error( '' !== $code ? $code : 'HTTP_' . $response['code'], $message );
		}
		if ( ! self::answered( $response ) ) {
			return self::not_answered( $response, __( 'HeraPress ended this site\'s connection.', 'hera-site-monitor' ) );
		}

		$body    = is_array( $response['body'] ) ? $response['body'] : array();
		$link    = function ( $key ) use ( $body ) {
			$url = isset( $body[ $key ] ) && is_string( $body[ $key ] ) ? esc_url_raw( $body[ $key ], array( 'https' ) ) : '';
			return self::TELEGRAM_HOST === (string) wp_parse_url( $url, PHP_URL_HOST ) ? $url : '';
		};
		$code    = isset( $body['code'] ) && is_string( $body['code'] ) && preg_match( '/^[A-Z0-9]{4,16}$/', $body['code'] ) ? $body['code'] : '';
		$expires = isset( $body['expires_at'] ) && is_string( $body['expires_at'] ) ? (int) strtotime( $body['expires_at'] ) : 0;
		if ( 201 !== $response['code'] || '' === $code || '' === $link( 'deep_link' ) ) {
			return new WP_Error( 'HTTP_' . $response['code'], __( 'HeraPress did not send a code. Try again later.', 'hera-site-monitor' ) );
		}

		$expires = $expires > time() ? min( $expires, time() + HOUR_IN_SECONDS ) : time() + 10 * MINUTE_IN_SECONDS;
		self::update_state( array( 'telegram_wait_until' => $expires ) );

		return array(
			'code'       => $code,
			'deep_link'  => $link( 'deep_link' ),
			'group_link' => $link( 'group_link' ),
			'expires_at' => $expires,
		);
	}

	/**
	 * Whether a Telegram chat receives this site's alerts, as the monitor results last said.
	 *
	 * @return bool
	 */
	public static function telegram_linked() {
		$monitor = self::monitor();

		return ! empty( $monitor['alerts']['telegram_linked'] );
	}

	/**
	 * Whether a code from Connect Telegram may still be used and no chat is linked yet.
	 *
	 * @return bool
	 */
	public static function telegram_waiting() {
		$state = self::state();

		return ! empty( $state['telegram_wait_until'] ) && time() < (int) $state['telegram_wait_until'] && ! self::telegram_linked();
	}

	/**
	 * The Take new screenshots button: ask HeraPress, then go back to
	 * the Screenshots card, which says that they are on their way or why not.
	 */
	public static function handle_capture() {
		if ( ! current_user_can( HSMON_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'hera-site-monitor' ), 403 );
		}
		check_admin_referer( self::CAPTURE_ACTION );
		$result = self::request_captures();

		$notice = 'screenshots';
		if ( is_wp_error( $result ) ) {
			set_transient( 'hsmon_capture_error_' . get_current_user_id(), $result->get_error_message(), 5 * MINUTE_IN_SECONDS );
			$notice = 'screenshots-refused';
		}
		wp_safe_redirect( add_query_arg( 'hsmon_notice', $notice, admin_url( 'admin.php?page=' . HSMON_Admin::PAGE ) ) . '#hsmon-shots' );
		exit;
	}

	/**
	 * The Send a test alert button without JavaScript: ask HeraPress,
	 * then go back to the button, under which the card says that the alert is
	 * on its way or why not.
	 */
	public static function handle_test_alert() {
		if ( ! current_user_can( HSMON_Admin::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'hera-site-monitor' ), 403 );
		}
		check_admin_referer( self::TEST_ALERT_ACTION );
		$result = self::request_test_alert();

		$notice = 'test-alert';
		if ( is_wp_error( $result ) ) {
			set_transient( 'hsmon_test_alert_error_' . get_current_user_id(), $result->get_error_message(), 5 * MINUTE_IN_SECONDS );
			$notice = 'test-alert-refused';
		}
		wp_safe_redirect( add_query_arg( 'hsmon_notice', $notice, admin_url( 'admin.php?page=' . HSMON_Admin::PAGE ) ) . '#hsmon-test-alert' );
		exit;
	}

	/**
	 * The Send a test alert button: ask HeraPress and answer the screen,
	 * which shows the answer under the button without leaving the page.
	 */
	public static function handle_test_alert_ajax() {
		check_ajax_referer( self::TEST_ALERT_ACTION );
		if ( ! current_user_can( HSMON_Admin::CAPABILITY ) ) {
			wp_send_json_error( null, 403 );
		}

		$result  = self::request_test_alert();
		$said    = HSMON_Admin::test_alert_said( $result );
		$monitor = self::monitor();
		$test    = isset( $monitor['alerts']['test_alert'] ) ? $monitor['alerts']['test_alert'] : null;
		$answer  = array(
			'type'    => $said[0],
			'message' => $said[1],
			'meta'    => $test ? HSMON_Admin::test_alert_meta( $test ) : '',
			'none'    => $test && 0 === $test['remaining_today'],
		);
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( $answer );
		}
		wp_send_json_success( $answer );
	}

	/**
	 * Ask HeraPress to send one test alert to every address and chat the
	 * site's alerts go to. How many are left today is kept with the alerts in
	 * the monitor results.
	 *
	 * @return true|WP_Error
	 */
	public static function request_test_alert() {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'NOT_CONNECTED', __( 'This site is not connected to HeraPress.', 'hera-site-monitor' ) );
		}
		if ( self::moved() ) {
			return self::moved_error();
		}

		$response = HSMON_Hub::request( 'POST', '/connections/' . rawurlencode( self::get()['token'] ) . '/test-alert' );
		$accepted = $response['code'] >= 200 && $response['code'] < 300;
		// The limit of this button only, so a 429 here does not pause the site's other requests.
		if ( $accepted || 429 === $response['code'] ) {
			self::update_state(
				array(
					'last_contact'    => time(),
					'version_refused' => null,
				)
			);
			self::keep_test_alert( is_array( $response['body'] ) ? $response['body'] : array() );
			if ( $accepted ) {
				return true;
			}
			$message = HSMON_Hub::error_message( $response );
			return new WP_Error( 'RATE_LIMITED', '' !== $message ? $message : __( 'No test alerts are left today. Try again tomorrow.', 'hera-site-monitor' ) );
		}
		if ( ! self::answered( $response ) ) {
			return self::not_answered( $response, __( 'HeraPress ended this site\'s connection.', 'hera-site-monitor' ) );
		}

		$message = HSMON_Hub::error_message( $response );
		$code    = HSMON_Hub::error_code( $response );
		if ( 409 === $response['code'] ) {
			return new WP_Error( '' !== $code ? $code : 'NO_RECIPIENTS', '' !== $message ? $message : __( 'HeraPress has nowhere to send a test alert. Turn on site alert emails in your HeraPress dashboard, or connect Telegram.', 'hera-site-monitor' ) );
		}

		return new WP_Error( '' !== $code ? $code : 'HTTP_' . $response['code'], '' !== $message ? $message : __( 'HeraPress could not send a test alert. Try again later.', 'hera-site-monitor' ) );
	}

	/**
	 * Keep what HeraPress answered about the test alerts left today, until the
	 * next monitor results bring it again.
	 *
	 * @param array $body The hub's answer to a test alert.
	 */
	private static function keep_test_alert( array $body ) {
		$kept = self::kept();
		if ( ! isset( $kept['data']['alerts'] ) || ! is_array( $kept['data']['alerts'] ) ) {
			return;
		}
		$kept['data']['alerts']['test_alert'] = self::clean_limit( $body );
		update_option( self::MONITOR_OPTION, $kept, false );
	}

	/**
	 * Ask HeraPress to capture the home page now. Its answer, and the limit it
	 * reports, is kept with the screenshots in the monitor results.
	 *
	 * @return true|WP_Error
	 */
	public static function request_captures() {
		if ( ! self::is_connected() ) {
			return new WP_Error( 'NOT_CONNECTED', __( 'This site is not connected to HeraPress.', 'hera-site-monitor' ) );
		}
		if ( self::moved() ) {
			return self::moved_error();
		}

		$response = HSMON_Hub::request( 'POST', '/connections/' . rawurlencode( self::get()['token'] ) . '/captures' );
		// The limit of this button only, so a 429 here does not pause the site's other requests.
		if ( 202 === $response['code'] || 429 === $response['code'] ) {
			self::update_state(
				array(
					'last_contact'    => time(),
					'version_refused' => null,
				)
			);
			self::keep_capture_now( is_array( $response['body'] ) ? $response['body'] : array() );
			if ( 202 === $response['code'] ) {
				return true;
			}
			$message = HSMON_Hub::error_message( $response );
			return new WP_Error( 'RATE_LIMITED', '' !== $message ? $message : __( 'HeraPress cannot take new screenshots right now. Try again later.', 'hera-site-monitor' ) );
		}
		if ( ! self::answered( $response ) ) {
			return self::not_answered( $response, __( 'HeraPress ended this site\'s connection, so it takes no screenshots.', 'hera-site-monitor' ) );
		}
		if ( 409 === $response['code'] ) {
			return new WP_Error( 'NOT_CHECKED', __( 'HeraPress does not check local sites from outside, so it takes no screenshots of this one.', 'hera-site-monitor' ) );
		}

		$message = HSMON_Hub::error_message( $response );
		return new WP_Error( 'HTTP_' . $response['code'], '' !== $message ? $message : __( 'HeraPress could not take new screenshots. Try again later.', 'hera-site-monitor' ) );
	}

	/**
	 * Keep the state of Take new screenshots that HeraPress answered with, until the
	 * next monitor results bring it again.
	 *
	 * @param array $body The hub's answer to a capture request.
	 */
	private static function keep_capture_now( array $body ) {
		$kept = self::kept();
		if ( ! isset( $kept['data'] ) || ! is_array( $kept['data'] ) ) {
			return;
		}
		if ( ! isset( $kept['data']['screenshots'] ) || ! is_array( $kept['data']['screenshots'] ) ) {
			$kept['data']['screenshots'] = array(
				'per_day'   => 0,
				'to_review' => 0,
				'latest'    => array(),
			);
		}
		$kept['data']['screenshots']['capture_now'] = self::clean_limit( $body );
		update_option( self::MONITOR_OPTION, $kept, false );
	}

	/**
	 * Whether new screenshots were asked for and have not arrived yet.
	 *
	 * @return bool
	 */
	public static function capture_waiting() {
		$monitor = self::monitor();
		$asked   = isset( $monitor['screenshots']['capture_now']['requested_at'] ) ? (int) $monitor['screenshots']['capture_now']['requested_at'] : 0;

		return $asked > 0 && time() - $asked < self::CAPTURE_WAIT;
	}

	/**
	 * A button's daily limit as the hub reports it, as the types they are:
	 * capture_now or test_alert in the monitor results, or a button's whole answer.
	 *
	 * @param mixed $value The hub's capture_now or test_alert.
	 * @return array{requested_at: int, next_allowed_at: int, remaining_today: int|null}
	 */
	private static function clean_limit( $value ) {
		$value = is_array( $value ) ? $value : array();
		$time  = function ( $at ) {
			$at = is_string( $at ) ? strtotime( $at ) : false;
			return false === $at ? 0 : $at;
		};

		return array(
			'requested_at'    => $time( isset( $value['requested_at'] ) ? $value['requested_at'] : null ),
			'next_allowed_at' => $time( isset( $value['next_allowed_at'] ) ? $value['next_allowed_at'] : null ),
			'remaining_today' => isset( $value['remaining_today'] ) && is_numeric( $value['remaining_today'] ) ? max( 0, (int) $value['remaining_today'] ) : null,
		);
	}

	/**
	 * Tell the hub the site leaves, then forget the credentials either
	 * way. A copy of the site on another address tells the hub nothing, since
	 * the connection is the connected site's.
	 *
	 * @return true|string True when HeraPress took it, or had already ended
	 *                     the connection (410, or 404 after its purge); copy
	 *                     for a copy of the site, which forgot it here only;
	 *                     here when HeraPress could not be told, so it goes on
	 *                     checking and alerting until the site is disconnected
	 *                     in the HeraPress dashboard.
	 */
	public static function disconnect() {
		$connection = self::get();
		$told       = true;
		if ( ! empty( $connection['token'] ) && self::moved() ) {
			$told = 'copy';
		} elseif ( ! empty( $connection['token'] ) ) {
			$response = HSMON_Hub::request( 'POST', '/connections/' . rawurlencode( $connection['token'] ) . '/disconnect' );
			$done     = ( $response['code'] >= 200 && $response['code'] < 300 ) || in_array( $response['code'], array( 404, 410 ), true );
			$told     = $done ? true : 'here';
		}
		self::forget();

		return $told;
	}

	/**
	 * Delete the credentials, the outbox and the schedule.
	 *
	 * @param string $reason Empty, or hub when HeraPress ended the connection.
	 */
	public static function forget( $reason = '' ) {
		update_option( self::OPTION, array(), false );
		update_option( self::STATE_OPTION, '' === $reason ? array() : array( 'ended_by' => $reason ), false );
		update_option( self::MONITOR_OPTION, array(), false );
		HSMON_Outbox::reset();
		wp_clear_scheduled_hook( self::HEARTBEAT_HOOK );
		wp_clear_scheduled_hook( self::FLUSH_HOOK );
	}

	/**
	 * Schedule the heartbeat while connected.
	 */
	public static function schedule() {
		if ( self::is_connected() && ! wp_next_scheduled( self::HEARTBEAT_HOOK ) ) {
			wp_schedule_event( time() + 15 * MINUTE_IN_SECONDS, self::SCHEDULE, self::HEARTBEAT_HOOK );
		}
	}

	/**
	 * Every 15 minutes: the heartbeat, the connection's state, the outbox, then the monitor results.
	 */
	public static function heartbeat() {
		if ( ! self::is_connected() ) {
			wp_clear_scheduled_hook( self::HEARTBEAT_HOOK );
			return;
		}
		$state = self::state();
		if ( self::moved() || ( ! empty( $state['wait_until'] ) && time() < (int) $state['wait_until'] ) ) {
			return;
		}

		$token    = rawurlencode( self::get()['token'] );
		$response = HSMON_Hub::request(
			'POST',
			'/connections/' . $token . '/heartbeat',
			array(
				'meta' => array(
					'php_version'    => PHP_VERSION,
					'wp_version'     => get_bloginfo( 'version' ),
					'plugin_version' => HSMON_VERSION,
				),
			)
		);
		if ( ! self::answered( $response ) ) {
			return;
		}

		self::poll_config();
		if ( self::is_connected() && ! self::moved() ) {
			self::flush();
			self::poll_monitor();
		}
	}

	/**
	 * Collect what happened since the last send and send it.
	 */
	public static function flush() {
		if ( ! self::is_connected() || self::moved() ) {
			return;
		}
		HSMON_Outbox::collect();
		HSMON_Outbox::flush();
	}

	/**
	 * Read the connection's state at the hub. An unchanged state is a 304.
	 */
	private static function poll_config() {
		$state   = self::state();
		$headers = empty( $state['etag'] ) ? array() : array( 'If-None-Match' => $state['etag'] );

		$response = HSMON_Hub::request( 'GET', '/connections/' . rawurlencode( self::get()['token'] ) . '/config', null, $headers );
		if ( ! self::answered( $response ) || 200 !== $response['code'] || empty( $response['body']['connection'] ) ) {
			return;
		}

		$connection                = self::get();
		$connection['environment'] = sanitize_key( (string) $response['body']['connection']['environment'] );
		// The hub's own address of the connection, which no search and replace on this database reaches: a copy whose stored address was rewritten to its own is told apart here, before it sends any event.
		if ( ! empty( $response['body']['connection']['site_url'] ) && is_string( $response['body']['connection']['site_url'] ) ) {
			$connection['site_ref'] = hsmon_site_ref( hsmon_site_address( $response['body']['connection']['site_url'] ) );
		}
		$connection['plan_name'] = isset( $response['body']['plan_name'] ) ? sanitize_text_field( $response['body']['plan_name'] ) : $connection['plan_name'];
		update_option( self::OPTION, $connection, false );
		self::update_state( array( 'etag' => isset( $response['headers']['etag'] ) ? $response['headers']['etag'] : '' ) );
	}

	/**
	 * Read what HeraPress saw of the site from outside. An unchanged
	 * answer is a 304; a 429 pauses only this route. A copy whose screenshot
	 * links are about to run out is asked for in full.
	 */
	public static function poll_monitor() {
		if ( ! self::is_connected() || self::moved() ) {
			return;
		}
		$kept    = self::kept();
		$expires = self::links_expire( $kept );
		$renew   = $expires > 0 && $expires - time() < self::LINKS_MARGIN;
		$headers = empty( $kept['etag'] ) || $renew ? array() : array( 'If-None-Match' => $kept['etag'] );

		$response = HSMON_Hub::request( 'GET', '/connections/' . rawurlencode( self::get()['token'] ) . '/monitor', null, $headers );
		if ( 429 === $response['code'] ) {
			$kept['format']     = self::MONITOR_FORMAT;
			$kept['wait_until'] = time() + HSMON_Hub::retry_after( $response );
			update_option( self::MONITOR_OPTION, $kept, false );
			return;
		}
		if ( ! self::answered( $response ) ) {
			return;
		}

		if ( 304 === $response['code'] && isset( $kept['data'] ) ) {
			$kept['fetched_at'] = time();
		} elseif ( 200 === $response['code'] && is_array( $response['body'] ) ) {
			$kept = array(
				'format'     => self::MONITOR_FORMAT,
				'etag'       => isset( $response['headers']['etag'] ) ? $response['headers']['etag'] : '',
				'fetched_at' => time(),
				'data'       => self::clean_monitor( $response['body'] ),
			);
		} else {
			return;
		}
		unset( $kept['wait_until'] );
		update_option( self::MONITOR_OPTION, $kept, false );
	}

	/**
	 * The stored monitor results with their ETag and times, or an empty array
	 * when there are none or an earlier version of the plugin kept them.
	 *
	 * @return array
	 */
	private static function kept() {
		$kept = (array) get_option( self::MONITOR_OPTION, array() );

		return isset( $kept['format'] ) && self::MONITOR_FORMAT === (int) $kept['format'] ? $kept : array();
	}

	/**
	 * When the first of a copy's screenshot links runs out, as a Unix time,
	 * or 0 when it has none.
	 *
	 * @param array $kept The stored monitor results.
	 * @return int
	 */
	private static function links_expire( array $kept ) {
		$expires = 0;
		foreach ( isset( $kept['data']['screenshots']['latest'] ) ? (array) $kept['data']['screenshots']['latest'] : array() as $shot ) {
			$at = isset( $shot['expires_at'] ) ? (int) $shot['expires_at'] : 0;
			if ( $at > 0 && ( 0 === $expires || $at < $expires ) ) {
				$expires = $at;
			}
		}

		return $expires;
	}

	/**
	 * Whether a screenshot link in the stored copy has run out, so the
	 * screen would show a broken picture until the copy is read again.
	 *
	 * @return bool
	 */
	public static function links_expired() {
		$expires = self::links_expire( self::kept() );

		return $expires > 0 && $expires <= time();
	}

	/**
	 * Whether an open screen should ask HeraPress for the monitor results
	 * again: connected at this address, nothing fresh kept, no pause asked by
	 * HeraPress, and HeraPress not failing within the last FAIL_WAIT seconds.
	 * Fresh is 5 minutes, or 30 seconds while new screenshots are on their way
	 * or a Telegram code waits to be used.
	 *
	 * @return bool
	 */
	public static function monitor_due() {
		$kept  = self::kept();
		$fresh = self::capture_waiting() || self::telegram_waiting() ? self::CAPTURE_POLL : self::MONITOR_FRESH;

		return self::is_connected()
			&& ! self::moved()
			&& ! self::failing()
			&& ( empty( $kept['fetched_at'] ) || time() - (int) $kept['fetched_at'] >= $fresh )
			&& ( empty( $kept['wait_until'] ) || time() >= (int) $kept['wait_until'] );
	}

	/**
	 * The last copy of what HeraPress saw, or null before the first one.
	 *
	 * @return array|null
	 */
	public static function monitor() {
		$kept = self::kept();

		// On a copy of the site at another address, what HeraPress saw is the connected site's, not this one's.
		return self::is_connected() && ! self::moved() && isset( $kept['data'] ) && is_array( $kept['data'] ) ? $kept['data'] : null;
	}

	/**
	 * How often HeraPress checks the site from outside, in seconds: the
	 * interval in the last copy of what it saw, or OUTSIDE_EVERY without one.
	 *
	 * @return int
	 */
	public static function outside_every() {
		$kept     = self::kept();
		$interval = isset( $kept['data']['uptime']['interval'] ) ? (int) $kept['data']['uptime']['interval'] : 0;

		return $interval > 0 ? $interval : self::OUTSIDE_EVERY;
	}

	/**
	 * Whether the copy of what HeraPress saw still says how the site is now.
	 * It is not when the site has had no contact with HeraPress for two
	 * heartbeats (no_answer when its requests failed, no_contact when none was
	 * sent), or when HeraPress's last check from outside was already old when
	 * the copy was fetched (not_checked), as when HeraPress's checker stopped.
	 *
	 * @return array{current: bool, reason: string, since: int} Since: the last contact or the last check, as a Unix time.
	 */
	public static function freshness() {
		$kept    = self::kept();
		$current = array(
			'current' => true,
			'reason'  => '',
			'since'   => 0,
		);
		if ( null === self::monitor() ) {
			return $current;
		}

		$state   = self::state();
		$contact = isset( $state['last_contact'] ) ? (int) $state['last_contact'] : 0;
		$error   = isset( $state['last_error'] ) ? (int) $state['last_error'] : 0;
		if ( $contact > 0 && time() - $contact > self::STALE_AFTER ) {
			return array(
				'current' => false,
				'reason'  => $error > $contact ? 'no_answer' : 'no_contact',
				'since'   => $contact,
			);
		}

		$checked  = isset( $kept['data']['uptime']['checked_at'] ) ? (int) $kept['data']['uptime']['checked_at'] : 0;
		$interval = isset( $kept['data']['uptime']['interval'] ) ? (int) $kept['data']['uptime']['interval'] : 0;
		$fetched  = isset( $kept['fetched_at'] ) ? (int) $kept['fetched_at'] : 0;
		if ( $checked > 0 && $fetched > 0 && $fetched - $checked > max( 3 * $interval, self::STALE_AFTER ) ) {
			return array(
				'current' => false,
				'reason'  => 'not_checked',
				'since'   => $checked,
			);
		}

		return $current;
	}

	/**
	 * HeraPress's view of the site in a few letters, such as up or down:old,
	 * so an open overview can tell that it changed and reload.
	 *
	 * @return string
	 */
	public static function outside_key() {
		$monitor = self::monitor();
		if ( null === $monitor ) {
			return '';
		}
		$key = null === $monitor['uptime'] ? 'local' : $monitor['uptime']['state'];

		return self::freshness()['current'] ? $key : $key . ':old';
	}

	/**
	 * Keep only the fields of the hub's answer the screens show, each as the type it is.
	 * Links must go to the HeraPress dashboard, screenshots to its image storage.
	 *
	 * @param array $body The hub's answer.
	 * @return array
	 */
	public static function clean_monitor( array $body ) {
		$text = function ( $value ) {
			return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
		};
		$time = function ( $value ) {
			$at = is_string( $value ) ? strtotime( $value ) : false;
			return false === $at ? 0 : $at;
		};
		$link = function ( $value, $host ) {
			$url  = is_string( $value ) ? esc_url_raw( $value, array( 'https' ) ) : '';
			$seen = (string) wp_parse_url( $url, PHP_URL_HOST );
			return '' !== $url && ( $seen === $host || substr( $seen, -strlen( '.' . $host ) ) === '.' . $host ) ? $url : '';
		};
		$size = function ( $value ) {
			return is_numeric( $value ) ? max( 0, min( 100000, (int) $value ) ) : 0;
		};
		$app  = (string) wp_parse_url( HSMON_Hub::APP, PHP_URL_HOST );

		$data = array(
			'dashboard_url' => $link( isset( $body['dashboard_url'] ) ? $body['dashboard_url'] : '', $app ),
			// The History card of the site's page, the printable report and the paid plans, each opened as sent.
			'history_url'   => $link( isset( $body['history_url'] ) ? $body['history_url'] : '', $app ),
			'report_url'    => $link( isset( $body['report_url'] ) ? $body['report_url'] : '', $app ),
			'plans_url'     => $link( isset( $body['plans_url'] ) ? $body['plans_url'] : '', $app ),
			'plan'          => isset( $body['plan']['name'] ) ? $text( $body['plan']['name'] ) : '',
			'plan_code'     => isset( $body['plan']['code'] ) && is_string( $body['plan']['code'] ) ? sanitize_key( $body['plan']['code'] ) : '',
			'history_days'  => isset( $body['plan']['history_days'] ) ? max( 1, (int) $body['plan']['history_days'] ) : 7,
			'uptime'        => null,
			'screenshots'   => null,
			'alerts'        => null,
		);

		if ( isset( $body['uptime'] ) && is_array( $body['uptime'] ) ) {
			$up    = $body['uptime'];
			$state = isset( $up['state'] ) ? $text( $up['state'] ) : '';
			$days  = array();
			foreach ( array_slice( isset( $up['days'] ) ? (array) $up['days'] : array(), -7 ) as $day ) {
				if ( is_array( $day ) && isset( $day['date'] ) ) {
					$days[] = array(
						'date'        => $text( $day['date'] ),
						// Null on a day when no check could see the site, as on a day of maintenance.
						'percent'     => isset( $day['uptime_percent'] ) && is_numeric( $day['uptime_percent'] ) ? (float) $day['uptime_percent'] : null,
						'avg_ms'      => isset( $day['avg_response_ms'] ) ? (int) $day['avg_response_ms'] : 0,
						'maintenance' => isset( $day['maintenance_checks'] ) ? (int) $day['maintenance_checks'] : 0,
						'blocked'     => isset( $day['blocked_checks'] ) ? (int) $day['blocked_checks'] : 0,
					);
				}
			}
			$last           = isset( $up['last_incident'] ) && is_array( $up['last_incident'] ) ? $up['last_incident'] : null;
			$data['uptime'] = array(
				'state'         => in_array( $state, array( 'up', 'down', 'pending', 'maintenance', 'could_not_see' ), true ) ? $state : 'pending',
				'since'         => $time( isset( $up['since'] ) ? $up['since'] : null ),
				'checked_at'    => $time( isset( $up['last_checked_at'] ) ? $up['last_checked_at'] : null ),
				'interval'      => isset( $up['interval_seconds'] ) ? (int) $up['interval_seconds'] : 0,
				'percent'       => isset( $up['uptime_percent_7d'] ) && is_numeric( $up['uptime_percent_7d'] ) ? (float) $up['uptime_percent_7d'] : null,
				'incidents'     => isset( $up['incidents_7d'] ) ? (int) $up['incidents_7d'] : 0,
				'down_seconds'  => isset( $up['down_seconds_7d'] ) ? (int) $up['down_seconds_7d'] : 0,
				'days'          => $days,
				'last_incident' => $last ? array(
					'started_at'  => $time( isset( $last['started_at'] ) ? $last['started_at'] : null ),
					'ended_at'    => $time( isset( $last['ended_at'] ) ? $last['ended_at'] : null ),
					'cause'       => isset( $last['cause'] ) ? $text( $last['cause'] ) : '',
					'http_status' => isset( $last['http_status'] ) ? (int) $last['http_status'] : 0,
				) : null,
			);
		}

		if ( isset( $body['screenshots'] ) && is_array( $body['screenshots'] ) ) {
			$latest = array();
			foreach ( array_slice( isset( $body['screenshots']['latest'] ) ? (array) $body['screenshots']['latest'] : array(), 0, 20 ) as $shot ) {
				if ( ! is_array( $shot ) ) {
					continue;
				}
				$verdict  = isset( $shot['verdict'] ) ? $text( $shot['verdict'] ) : '';
				$verdict  = in_array( $verdict, array( 'baseline', 'no_change', 'changed', 'could_not_see' ), true ) ? $verdict : 'no_change';
				$change   = isset( $shot['change'] ) ? $text( $shot['change'] ) : '';
				$thumb    = $link( isset( $shot['thumb_url'] ) ? $shot['thumb_url'] : '', self::IMAGE_HOST );
				$image    = $link( isset( $shot['image_url'] ) ? $shot['image_url'] : '', self::IMAGE_HOST );
				$full     = $link( isset( $shot['full_url'] ) ? $shot['full_url'] : '', self::IMAGE_HOST );
				$expires  = $time( isset( $shot['thumb_expires_at'] ) ? $shot['thumb_expires_at'] : null );
				$latest[] = array(
					'page'         => isset( $shot['page'] ) ? $text( $shot['page'] ) : '/',
					'device'       => isset( $shot['device'] ) && 'mobile' === $shot['device'] ? 'mobile' : 'desktop',
					'captured_at'  => $time( isset( $shot['captured_at'] ) ? $shot['captured_at'] : null ),
					'verdict'      => $verdict,
					// A changed capture that reads as broken (break) or waits for review; an unknown value, or one on another verdict, counts as none.
					'change'       => 'changed' === $verdict && in_array( $change, array( 'break', 'review' ), true ) ? $change : '',
					'reason'       => isset( $shot['reason'] ) && is_string( $shot['reason'] ) ? substr( sanitize_key( $shot['reason'] ), 0, 40 ) : '',
					'thumb_url'    => $thumb,
					'review_url'   => $link( isset( $shot['review_url'] ) ? $shot['review_url'] : '', $app ),
					// The whole page and its size in CSS pixels. A capture without that preview shows thumb_url instead.
					'image_url'    => $image,
					'image_width'  => $size( isset( $shot['image_width'] ) ? $shot['image_width'] : 0 ),
					'image_height' => $size( isset( $shot['image_height'] ) ? $shot['image_height'] : 0 ),
					'regions'      => self::clean_regions( isset( $shot['regions'] ) ? $shot['regions'] : null ),
					'full_url'     => $full,
					// When the three signed links run out (thumb_expires_at); an hour is assumed when HeraPress does not say, less than the 90 minutes they are signed for.
					'expires_at'   => '' === $thumb . $image . $full ? 0 : ( $expires ? $expires : time() + HOUR_IN_SECONDS ),
				);
			}
			$data['screenshots'] = array(
				'per_day'     => isset( $body['screenshots']['per_day'] ) ? (int) $body['screenshots']['per_day'] : 0,
				'to_review'   => isset( $body['screenshots']['to_review'] ) ? (int) $body['screenshots']['to_review'] : 0,
				'latest'      => $latest,
				'capture_now' => self::clean_limit( isset( $body['screenshots']['capture_now'] ) ? $body['screenshots']['capture_now'] : null ),
			);
		}

		if ( isset( $body['alerts'] ) && is_array( $body['alerts'] ) ) {
			$alerts         = $body['alerts'];
			$data['alerts'] = array(
				'sent'               => isset( $alerts['sent_7d'] ) ? (int) $alerts['sent_7d'] : 0,
				'email'              => isset( $alerts['channels_7d']['email'] ) ? (int) $alerts['channels_7d']['email'] : 0,
				'telegram'           => isset( $alerts['channels_7d']['telegram'] ) ? (int) $alerts['channels_7d']['telegram'] : 0,
				'telegram_available' => ! empty( $alerts['telegram_available'] ),
				'telegram_linked'    => ! empty( $alerts['telegram_linked'] ),
				'blocked'            => isset( $alerts['blocked_recipients'] ) ? max( 0, (int) $alerts['blocked_recipients'] ) : 0,
				'failed_email'       => isset( $alerts['failed_7d']['email'] ) ? max( 0, (int) $alerts['failed_7d']['email'] ) : 0,
				'failed_telegram'    => isset( $alerts['failed_7d']['telegram'] ) ? max( 0, (int) $alerts['failed_7d']['telegram'] ) : 0,
				'chats_max'          => isset( $alerts['telegram_chats_max'] ) && is_numeric( $alerts['telegram_chats_max'] ) ? max( 0, (int) $alerts['telegram_chats_max'] ) : null,
				'test_alert'         => self::clean_limit( isset( $alerts['test_alert'] ) ? $alerts['test_alert'] : null ),
			);
		}

		return $data;
	}

	/**
	 * The boxes around what changed on a screenshot (regions): at most
	 * MAX_REGIONS, each four whole numbers of CSS pixels on the whole page.
	 *
	 * @param mixed $value The hub's regions.
	 * @return array[] Each: x, y, w, h.
	 */
	public static function clean_regions( $value ) {
		$boxes = array();
		foreach ( array_slice( is_array( $value ) ? array_values( $value ) : array(), 0, self::MAX_REGIONS ) as $box ) {
			if ( ! is_array( $box ) || ! isset( $box['x'], $box['y'], $box['w'], $box['h'] ) || count( array_filter( array( $box['x'], $box['y'], $box['w'], $box['h'] ), 'is_numeric' ) ) < 4 ) {
				continue;
			}
			$box = array(
				'x' => (int) $box['x'],
				'y' => (int) $box['y'],
				'w' => (int) $box['w'],
				'h' => (int) $box['h'],
			);
			if ( $box['x'] >= 0 && $box['y'] >= 0 && $box['w'] > 0 && $box['h'] > 0 ) {
				$boxes[] = $box;
			}
		}

		return $boxes;
	}

	/**
	 * Note an answer of the hub: 410 ends the connection, 429 waits, 426 means
	 * HeraPress no longer serves this version, anything else is contact.
	 *
	 * @param array $response From HSMON_Hub::request().
	 * @return bool Whether the request was answered and the connection still stands.
	 */
	public static function answered( array $response ) {
		// 410: the connection was ended at the hub. 404: the hub no longer knows it, as after the 30-day purge.
		if ( 410 === $response['code'] || ( 404 === $response['code'] && 'CONNECTION_NOT_FOUND' === HSMON_Hub::error_code( $response ) ) ) {
			self::forget( 'hub' );
			return false;
		}
		if ( 429 === $response['code'] ) {
			self::update_state( array( 'wait_until' => time() + HSMON_Hub::retry_after( $response ) ) );
			return false;
		}
		// Queued events stay queued: the updated plugin sends them.
		if ( 426 === $response['code'] ) {
			$message = HSMON_Hub::error_message( $response );
			self::update_state(
				array(
					'version_refused' => array(
						'version' => HSMON_VERSION,
						'message' => '' !== $message ? $message : __( 'This version of Hera Site Monitor is no longer supported. Update the plugin to keep monitoring this site.', 'hera-site-monitor' ),
					),
				)
			);
			return false;
		}
		if ( 0 === $response['code'] || $response['code'] >= 500 ) {
			self::update_state( array( 'last_error' => time() ) );
			return false;
		}

		$state = array(
			'last_contact'    => time(),
			'version_refused' => null,
		);
		// A 304 may carry no headers, so only a full answer says whether this version is deprecated.
		if ( $response['code'] >= 200 && $response['code'] < 300 ) {
			$sunset                      = isset( $response['headers']['sunset'] ) ? strtotime( $response['headers']['sunset'] ) : false;
			$state['version_deprecated'] = empty( $response['headers']['deprecation'] ) || 'false' === strtolower( trim( $response['headers']['deprecation'] ) ) ? null : array(
				'version' => HSMON_VERSION,
				'sunset'  => false === $sunset ? 0 : $sunset,
			);
		}
		self::update_state( $state );

		return true;
	}

	/**
	 * What a button says when HeraPress did not take its request: HeraPress's
	 * own words when it no longer serves this version, else that it could not
	 * be reached, or that it ended the connection.
	 *
	 * @param array  $response From HSMON_Hub::request(), not answered().
	 * @param string $ended    The words for an ended connection.
	 * @return \WP_Error
	 */
	private static function not_answered( array $response, $ended ) {
		if ( 426 === $response['code'] ) {
			return new WP_Error( 'UPGRADE_REQUIRED', self::version_notice()['refused'] );
		}

		return new WP_Error( 'UNREACHABLE', self::is_connected() ? __( 'HeraPress could not be reached. Try again in a few minutes.', 'hera-site-monitor' ) : $ended );
	}

	/**
	 * What a button says on a copy of the site at another address, which asks
	 * HeraPress nothing.
	 *
	 * @return \WP_Error
	 */
	private static function moved_error() {
		return new WP_Error( 'MOVED', self::moved_note() );
	}

	/**
	 * Why a copy of the site at another address sends HeraPress nothing, and
	 * what to do, in a few sentences.
	 *
	 * @return string
	 */
	public static function moved_note() {
		return sprintf(
			/* translators: 1: the address the site was connected with, such as example.com, 2: its address now, such as staging.example.com. */
			__( 'This site was connected to HeraPress as %1$s, and its address is now %2$s. A copy of a site, such as a staging or local copy, keeps the connection of the site it was copied from, so this copy sends HeraPress nothing and its problems are not reported as those of %1$s. To monitor this copy, or if the site moved here, click Disconnect under Site Monitor > Settings, which forgets the connection here only, then connect it again. If %1$s no longer exists, disconnect it in your HeraPress dashboard too.', 'hera-site-monitor' ),
			self::connected_address(),
			self::site_address( home_url( '/' ) )
		);
	}

	/**
	 * What HeraPress said about this version of the plugin: refused,
	 * with the message to show, or deprecated, with the date it stops being
	 * served (0 when HeraPress gave none, or one already past). A note about
	 * an earlier version, kept until the first answer after an update, is not
	 * shown.
	 *
	 * @return array{refused: string, deprecated: bool, sunset: int}
	 */
	public static function version_notice() {
		$state      = self::state();
		$refused    = isset( $state['version_refused']['version'] ) && HSMON_VERSION === $state['version_refused']['version'] ? (string) $state['version_refused']['message'] : '';
		$deprecated = isset( $state['version_deprecated']['version'] ) && HSMON_VERSION === $state['version_deprecated']['version'];

		$sunset = $deprecated ? (int) $state['version_deprecated']['sunset'] : 0;

		return array(
			'refused'    => $refused,
			'deprecated' => '' === $refused && $deprecated,
			// A date already past while HeraPress still serves this version says nothing true.
			'sunset'     => $sunset > time() ? $sunset : 0,
		);
	}
}
