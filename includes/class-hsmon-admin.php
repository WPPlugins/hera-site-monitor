<?php
/**
 * The Site Monitor admin screen.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the menu, its stylesheet and the overview page.
 */
class HSMON_Admin {

	/**
	 * Slug of the overview page.
	 */
	const PAGE = 'hsmon-overview';

	/**
	 * Slug of the page checks screen.
	 */
	const PAGES_PAGE = 'hsmon-pages';

	/**
	 * Slug of the changes screen.
	 */
	const CHANGES_PAGE = 'hsmon-changes';

	/**
	 * Slug of the settings page.
	 */
	const SETTINGS_PAGE = 'hsmon-settings';

	/**
	 * Who may see the screens.
	 */
	const CAPABILITY = 'manage_options';

	/**
	 * The admin-post action that runs the page checks now.
	 */
	const CHECK_ACTION = 'hsmon_check_pages';

	/**
	 * The AJAX action the overview asks while it waits for a page check.
	 */
	const STATUS_ACTION = 'hsmon_page_status';

	/**
	 * The admin-post action that ignores a problem until it gets worse.
	 */
	const IGNORE_ACTION = 'hsmon_ignore';

	/**
	 * The admin-post action that stops ignoring a problem.
	 */
	const UNIGNORE_ACTION = 'hsmon_unignore';

	/**
	 * The admin-post action that folds or unfolds the HeraPress card for the current user.
	 */
	const CARD_ACTION = 'hsmon_hub_card';

	/**
	 * User meta that keeps the HeraPress card folded for that user.
	 */
	const CARD_META = 'hsmon_hub_card';

	/**
	 * How long the overview keeps waiting for a check that is about to run, in seconds.
	 */
	const WATCH_WINDOW = 5 * MINUTE_IN_SECONDS;

	/**
	 * Hook suffixes returned by add_menu_page() and add_submenu_page(), by
	 * screen, used to load assets on these screens only.
	 *
	 * @var array<string, string>
	 */
	private $hook_suffixes = array();

	/**
	 * Single instance.
	 *
	 * @var HSMON_Admin|null
	 */
	private static $instance = null;

	/**
	 * Get the single instance.
	 *
	 * @return HSMON_Admin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Hook into WordPress.
	 */
	private function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_menu', array( $this, 'menu_count' ), 99 );
		add_filter( 'plugin_action_links_' . plugin_basename( HSMON_PLUGIN_FILE ), array( __CLASS__, 'action_links' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_' . self::RESOLVE_ACTION, array( $this, 'handle_resolve' ) );
		add_action( 'admin_post_' . self::CHECK_ACTION, array( $this, 'handle_check_now' ) );
		add_action( 'admin_post_' . self::IGNORE_ACTION, array( $this, 'handle_ignore' ) );
		add_action( 'admin_post_' . self::UNIGNORE_ACTION, array( $this, 'handle_ignore' ) );
		add_action( 'admin_post_' . self::CARD_ACTION, array( $this, 'handle_card' ) );
		add_action( 'wp_ajax_' . self::STATUS_ACTION, array( $this, 'handle_page_status' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );
		HSMON_Page_Picker::init();
	}

	/**
	 * Suggest text for the site's privacy policy (Settings > Privacy).
	 */
	public function add_privacy_policy_content() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content  = '<p class="privacy-policy-tutorial">' . esc_html__( 'Hera Site Monitor keeps a list of the PHP errors and broken pages it finds, in this site\'s database. Before an error message is stored, email addresses, IP addresses and the query part of web addresses in it are replaced; any other text it quotes is kept. Each problem is removed 30 days after it was last seen.', 'hera-site-monitor' ) . '</p>';
		$content .= '<p class="privacy-policy-tutorial">' . esc_html__( 'When an administrator connects the site to HeraPress, the plugin sends HeraPress the site\'s address, its PHP, WordPress and plugin versions, its web server software, summaries of PHP errors with the same replacements, the updates of plugins, themes and WordPress and other changes such as a plugin activated or a theme switched, the results of the checks of the site\'s own pages, whether a maintenance or coming soon mode is on, and counts of failed orders and of emails that could not be sent. It sends no orders, no customer records and no content of the site\'s pages; an error message can quote other text, which is sent as it is. HeraPress then also loads the site\'s public home page from outside, to check that it is up and to take screenshots of it. Suggested text:', 'hera-site-monitor' ) . '</p>';
		$content .= '<p>' . esc_html__( 'This site uses Hera Site Monitor by HeraPress to find technical problems. When it is connected to HeraPress, technical information about the site, such as error summaries and update notes, is sent to HeraPress (https://herapress.com/). Email addresses and IP addresses in error messages are replaced before they are sent. HeraPress also visits the site\'s public home page to check that it is up and to take screenshots of it.', 'hera-site-monitor' ) . '</p>';

		wp_add_privacy_policy_content( __( 'Hera Site Monitor', 'hera-site-monitor' ), wp_kses_post( $content ) );
	}

	/**
	 * Register the settings saved through options.php.
	 *
	 * No 'default' here: when the stored value equals a registered default,
	 * update_option() saves through add_option(), which rewrites the option's
	 * autoload flag to autoloaded. Every read passes its own default instead.
	 */
	public function register_settings() {
		register_setting(
			self::SETTINGS_PAGE,
			HSMON_Page_Check::PAGES_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_pages_setting' ),
			)
		);
		register_setting(
			self::SETTINGS_PAGE,
			HSMON_Early::OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_early_setting' ),
			)
		);
	}

	/**
	 * A checkbox value: yes when ticked, no otherwise.
	 *
	 * @param mixed $value Submitted value.
	 * @return string
	 */
	public static function sanitize_yes_no( $value ) {
		return 'yes' === $value ? 'yes' : 'no';
	}

	/**
	 * The Catch errors earlier box, which only a user who may install plugins can change.
	 *
	 * @param mixed $value Submitted value.
	 * @return string yes or no.
	 */
	public static function sanitize_early_setting( $value ) {
		if ( ! HSMON_Early::can_change() ) {
			return HSMON_Early::enabled() ? 'yes' : 'no';
		}

		$value = self::sanitize_yes_no( $value );
		// Saved ticked again, the option does not change and runs no hook: copy a missing file back here.
		if ( 'yes' === $value && HSMON_Early::enabled() ) {
			HSMON_Early::after_setting_changed();
		}

		return $value;
	}

	/**
	 * Clean the pages field and say which pages were left out.
	 *
	 * @param mixed $value The chosen addresses, or text with one per line.
	 * @return string[]
	 */
	public static function sanitize_pages_setting( $value ) {
		$pages = HSMON_Page_Check::sanitize_pages( $value );
		$lines = array_filter( array_map( 'trim', is_array( $value ) ? $value : preg_split( '/[\r\n]+/', (string) $value ) ) );

		if ( count( $lines ) > count( $pages ) ) {
			add_settings_error(
				HSMON_Page_Check::PAGES_OPTION,
				'hsmon_pages_skipped',
				sprintf(
					/* translators: %d: how many pages are checked at most, the home page included. */
					__( 'Some pages were left out: the home page, which is always checked, repeated pages, addresses on another site, and pages over the limit of %d in total.', 'hera-site-monitor' ),
					HSMON_Page_Check::max_pages()
				),
				'warning'
			);
		}

		return $pages;
	}

	/**
	 * Tell the overview when the pages were last checked. Read-only.
	 */
	public function handle_page_status() {
		check_ajax_referer( self::STATUS_ACTION );
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( null, 403 );
		}

		wp_send_json_success( array( 'checkedAt' => self::last_checked() ) );
	}

	/**
	 * When the pages were last checked, as a Unix time; 0 before the first check.
	 *
	 * @return int
	 */
	public static function last_checked() {
		$status = get_option( HSMON_Page_Check::STATUS_OPTION );

		return is_array( $status ) && isset( $status['checked_at'] ) ? (int) $status['checked_at'] : 0;
	}

	/**
	 * Whether the overview should wait for a page check and show its results
	 * when it has run: a page on the list has not been checked yet, or the next
	 * check is due within a few minutes.
	 *
	 * @return bool
	 */
	public static function waiting_for_check() {
		$status = get_option( HSMON_Page_Check::STATUS_OPTION );
		$done   = is_array( $status ) && isset( $status['pages'] ) ? (array) $status['pages'] : array();
		if ( array_diff( HSMON_Page_Check::pages(), array_keys( $done ) ) ) {
			return true;
		}

		$next = HSMON_Page_Check::next_run();

		return $next > 0 && $next - time() <= self::WATCH_WINDOW;
	}

	/**
	 * Run the page checks now, then go back to the screen the button was on.
	 */
	public function handle_check_now() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'hera-site-monitor' ), 403 );
		}
		check_admin_referer( self::CHECK_ACTION );

		HSMON_Page_Check::run_all();

		$back = isset( $_POST['hsmon_back'] ) && self::PAGES_PAGE === sanitize_key( wp_unslash( $_POST['hsmon_back'] ) ) ? self::PAGES_PAGE : self::PAGE;
		wp_safe_redirect( add_query_arg( 'hsmon_notice', 'checked', admin_url( 'admin.php?page=' . $back ) ) );
		exit;
	}

	/**
	 * The admin-post action that marks an event as fixed.
	 */
	const RESOLVE_ACTION = 'hsmon_resolve';

	/**
	 * After Mark as fixed on a page that shrank or lost its stylesheets: the
	 * owner says the page looks as it should now, so the next good check takes
	 * it as it is then, instead of reporting it again at every check.
	 *
	 * @param array $event Event row.
	 */
	public static function accept_new_normal( array $event ) {
		if ( 'page_check' !== $event['type'] ) {
			return;
		}
		$details = json_decode( (string) $event['details'], true );
		if ( is_array( $details ) && isset( $details['kind'], $details['url'] ) && in_array( $details['kind'], array( 'shrunk', 'unstyled' ), true ) ) {
			HSMON_Page_Check::forget_baseline( (string) $details['url'] );
		}
	}

	/**
	 * Mark an event as fixed, then go back to the overview.
	 */
	public function handle_resolve() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'hera-site-monitor' ), 403 );
		}

		$id = isset( $_POST['hsmon_event'] ) ? absint( $_POST['hsmon_event'] ) : 0;
		check_admin_referer( self::RESOLVE_ACTION . '_' . $id );

		$event  = HSMON_Events::get( $id );
		$notice = HSMON_Events::resolve( $id ) ? 'resolved' : 'not-resolved';
		if ( 'resolved' === $notice && is_array( $event ) ) {
			self::accept_new_normal( $event );
		}

		wp_safe_redirect( add_query_arg( 'hsmon_notice', $notice, admin_url( 'admin.php?page=' . self::PAGE ) ) );
		exit;
	}

	/**
	 * Ignore a problem until it gets worse, or stop ignoring it, then go back to the overview.
	 */
	public function handle_ignore() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'hera-site-monitor' ), 403 );
		}

		$id     = isset( $_POST['hsmon_event'] ) ? absint( $_POST['hsmon_event'] ) : 0;
		$action = current_action() === 'admin_post_' . self::UNIGNORE_ACTION ? self::UNIGNORE_ACTION : self::IGNORE_ACTION;
		check_admin_referer( $action . '_' . $id );

		if ( self::IGNORE_ACTION === $action ) {
			$changed = HSMON_Events::ignore( $id );
			$notice  = $changed ? 'ignored' : 'not-resolved';
			$view    = 'attention';
		} else {
			$changed = HSMON_Events::unignore( $id );
			$notice  = $changed ? 'unignored' : 'not-resolved';
			$view    = 'ignored';
		}
		if ( $changed ) {
			HSMON_Outbox::send_ignore_change( $id );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'hsmon_notice' => $notice,
					'hsmon_view'   => $view,
				),
				admin_url( 'admin.php?page=' . self::PAGE )
			)
		);
		exit;
	}

	/**
	 * Fold or unfold the HeraPress card for the current user, then go back to the overview.
	 */
	public function handle_card() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'hera-site-monitor' ), 403 );
		}
		check_admin_referer( self::CARD_ACTION );

		if ( isset( $_POST['hsmon_fold'] ) && '1' === sanitize_key( wp_unslash( $_POST['hsmon_fold'] ) ) ) {
			update_user_meta( get_current_user_id(), self::CARD_META, 'folded' );
		} else {
			delete_user_meta( get_current_user_id(), self::CARD_META );
		}

		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) . '#hsmon-hub' );
		exit;
	}

	/**
	 * Whether the current user folded the HeraPress card.
	 *
	 * @return bool
	 */
	public static function card_folded() {
		return 'folded' === get_user_meta( get_current_user_id(), self::CARD_META, true );
	}

	/**
	 * The view of the problem list named in the hsmon_view argument. It only
	 * picks which saved problems are listed and changes nothing, so it carries
	 * no nonce.
	 *
	 * @return string One of HSMON_Overview::VIEWS.
	 */
	public static function current_view() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only choice between fixed views; see the docblock.
		$view = isset( $_GET['hsmon_view'] ) ? sanitize_key( wp_unslash( $_GET['hsmon_view'] ) ) : 'attention';

		return in_array( $view, HSMON_Overview::VIEWS, true ) ? $view : 'attention';
	}

	/**
	 * The page of a list asked for in the hsmon_paged argument, from 1.
	 * Read-only, like current_view().
	 *
	 * @return int
	 */
	public static function current_paged() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page number of a list.
		return isset( $_GET['hsmon_paged'] ) ? max( 1, absint( $_GET['hsmon_paged'] ) ) : 1;
	}

	/**
	 * The view of the changes screen: all changes, or those a problem followed.
	 * Read-only, like current_view().
	 *
	 * @return string
	 */
	public static function current_changes_view() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only choice between two fixed views.
		$view = isset( $_GET['hsmon_view'] ) ? sanitize_key( wp_unslash( $_GET['hsmon_view'] ) ) : 'all';

		return 'followed' === $view ? 'followed' : 'all';
	}

	/**
	 * The message of the notice named in the hsmon_notice argument, if any.
	 * The argument only picks one of a few fixed texts and changes nothing,
	 * so it carries no nonce.
	 *
	 * @return array{0: string, 1: string, 2?: string, 3?: string}|null Notice type and text, and a link's address and words when it has one.
	 */
	public static function current_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only choice between fixed messages; see the docblock.
		$notice = isset( $_GET['hsmon_notice'] ) ? sanitize_key( wp_unslash( $_GET['hsmon_notice'] ) ) : '';
		$left   = in_array( $notice, array( 'disconnected-here', 'disconnected-copy' ), true ) ? get_transient( 'hsmon_disconnect_' . get_current_user_id() ) : array();
		$left   = is_array( $left ) ? $left : array();
		$site   = isset( $left['site'] ) && '' !== $left['site'] ? $left['site'] : __( 'the site', 'hera-site-monitor' );

		switch ( $notice ) {
			case 'resolved':
				return array( 'success', __( 'Marked as fixed. If the problem happens again, it comes back to the list.', 'hera-site-monitor' ) );
			case 'not-resolved':
				return array( 'warning', __( 'That problem was already marked as fixed or no longer exists.', 'hera-site-monitor' ) );
			case 'ignored':
				return array( 'success', __( 'Ignored until it gets worse: it comes back to this list once it has happened as many times again, and at least 10 more times.', 'hera-site-monitor' ) );
			case 'unignored':
				return array( 'success', __( 'No longer ignored. The problem is back on the list.', 'hera-site-monitor' ) );
			case 'checked':
				return array( 'success', __( 'Pages checked. The results are below.', 'hera-site-monitor' ) );
			case 'connected':
				return array( 'success', __( 'Connected to HeraPress.', 'hera-site-monitor' ) );
			case 'already-connected':
				return array( 'info', __( 'This site is already connected to HeraPress.', 'hera-site-monitor' ) );
			case 'disconnected':
				return array( 'success', __( 'Disconnected from HeraPress. Nothing more is sent.', 'hera-site-monitor' ) );
			case 'disconnected-here':
				return array(
					'warning',
					/* translators: %s: the site's address, such as example.com. */
					sprintf( __( 'This site forgot its connection and sends HeraPress nothing more, but HeraPress could not be told. Until you disconnect %s in your HeraPress dashboard, HeraPress keeps checking it from outside and sending its alerts.', 'hera-site-monitor' ), $site ),
					isset( $left['board'] ) ? $left['board'] : HSMON_Hub::APP . '/',
					__( 'Open your HeraPress dashboard', 'hera-site-monitor' ),
				);
			case 'disconnected-copy':
				return array(
					'success',
					/* translators: %s: the address the site was connected with, such as example.com. */
					sprintf( __( 'This copy forgot the connection of %1$s, which stays connected to HeraPress. HeraPress was not told. If %1$s no longer exists, for example because the site moved here, disconnect it in your HeraPress dashboard, or HeraPress keeps checking it and emails you that it is offline.', 'hera-site-monitor' ), $site ),
					isset( $left['board'] ) ? $left['board'] : HSMON_Hub::APP . '/',
					__( 'Open your HeraPress dashboard', 'hera-site-monitor' ),
				);
			case 'site-limit':
				$message = get_transient( 'hsmon_connect_error_' . get_current_user_id() );
				return array( 'info', is_string( $message ) && '' !== $message ? $message : __( 'Your HeraPress account has no free site left. Disconnect one in your HeraPress dashboard to connect this one.', 'hera-site-monitor' ) );
			case 'connect-cancelled':
				return array( 'info', __( 'Connect was cancelled. This site is not connected to HeraPress.', 'hera-site-monitor' ) );
			case 'connect-failed':
				$message = get_transient( 'hsmon_connect_error_' . get_current_user_id() );
				return array( 'error', is_string( $message ) && '' !== $message ? $message : __( 'The connection to HeraPress was not finished. Start again with Connect to HeraPress.', 'hera-site-monitor' ) );
			default:
				return null;
		}
	}

	/**
	 * What Send a test alert answered when its form was sent without
	 * JavaScript, shown under the button rather than at the top of the screen,
	 * where nobody looking at the button would see it.
	 *
	 * @return array{0: string, 1: string}|null Notice type and text.
	 */
	public static function test_alert_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only choice between fixed messages, as in current_notice().
		$notice = isset( $_GET['hsmon_notice'] ) ? sanitize_key( wp_unslash( $_GET['hsmon_notice'] ) ) : '';

		if ( 'test-alert' === $notice ) {
			return self::test_alert_said( true );
		}
		if ( 'test-alert-refused' === $notice ) {
			$message = get_transient( 'hsmon_test_alert_error_' . get_current_user_id() );
			return self::test_alert_said( new WP_Error( 'refused', is_string( $message ) && '' !== $message ? $message : __( 'HeraPress could not send a test alert. Try again later.', 'hera-site-monitor' ) ) );
		}
		return null;
	}

	/**
	 * Open Site Monitor on the plugin's row of the Plugins screen, for those
	 * who can open it: the menu item sits near the bottom of the admin menu.
	 *
	 * @param string[] $links The row's links.
	 * @return string[]
	 */
	public static function action_links( $links ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return $links;
		}
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE ) ) . '">' . esc_html__( 'Open Site Monitor', 'hera-site-monitor' ) . '</a>' );

		return $links;
	}

	/**
	 * The link a notice from current_notice() ends with, when it has one.
	 *
	 * @param array $notice From current_notice().
	 */
	public static function notice_link( array $notice ) {
		if ( ! empty( $notice[2] ) && ! empty( $notice[3] ) ) {
			echo ' <a href="' . esc_url( $notice[2] ) . '" target="_blank" rel="noopener">' . esc_html( $notice[3] ) . '</a>';
		}
	}

	/**
	 * Why HeraPress refused Take new screenshots, shown under the button in
	 * the Screenshots card, which the screen comes back to. When HeraPress
	 * took the request, the card itself says that the screenshots are on
	 * their way.
	 *
	 * @return string Empty when there is nothing to say.
	 */
	public static function capture_notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only choice between fixed messages, as in current_notice().
		$notice = isset( $_GET['hsmon_notice'] ) ? sanitize_key( wp_unslash( $_GET['hsmon_notice'] ) ) : '';
		if ( 'screenshots-refused' !== $notice ) {
			return '';
		}
		$message = get_transient( 'hsmon_capture_error_' . get_current_user_id() );

		return is_string( $message ) && '' !== $message ? $message : __( 'HeraPress could not take new screenshots. Try again later.', 'hera-site-monitor' );
	}

	/**
	 * The line under Send a test alert for what HeraPress answered.
	 *
	 * @param true|WP_Error $result What HSMON_Connection::request_test_alert() returned.
	 * @return array{0: string, 1: string} Notice type and text.
	 */
	public static function test_alert_said( $result ) {
		if ( is_wp_error( $result ) ) {
			return array( 'warning', $result->get_error_message() );
		}
		return array( 'success', __( 'HeraPress is sending a test alert to every email address and Telegram chat this site\'s alerts go to. It usually arrives within a few minutes.', 'hera-site-monitor' ) );
	}

	/**
	 * The line beside Send a test alert: what it does and how many are left today.
	 *
	 * @param array $test The test_alert HeraPress last sent, as HSMON_Connection keeps it.
	 * @return string
	 */
	public static function test_alert_meta( array $test ) {
		$meta = __( "One test message to every email address and Telegram chat this site's alerts go to, even while alerts are muted.", 'hera-site-monitor' );
		if ( null !== $test['remaining_today'] ) {
			$meta .= ' ' . sprintf(
				/* translators: %s: number of times. */
				_n( '%s left today.', '%s left today.', $test['remaining_today'], 'hera-site-monitor' ),
				number_format_i18n( $test['remaining_today'] )
			);
		}
		return $meta;
	}

	/**
	 * The name of a HeraPress environment.
	 *
	 * @param string $environment local, staging or production.
	 * @return string
	 */
	public static function environment_label( $environment ) {
		switch ( $environment ) {
			case 'local':
				return __( 'local site', 'hera-site-monitor' );
			case 'staging':
				return __( 'staging site', 'hera-site-monitor' );
			default:
				return __( 'live site', 'hera-site-monitor' );
		}
	}

	/**
	 * Where an event came from, in words: the plugin or theme name when it is installed.
	 *
	 * @param string $source Stored source, such as plugin:akismet.
	 * @return string
	 */
	public static function source_label( $source ) {
		static $plugins = null;

		$parts = explode( ':', (string) $source, 2 );
		$kind  = $parts[0];
		$name  = isset( $parts[1] ) ? $parts[1] : '';

		switch ( $kind ) {
			case 'plugin':
				if ( null === $plugins ) {
					if ( ! function_exists( 'get_plugins' ) ) {
						require_once ABSPATH . 'wp-admin/includes/plugin.php';
					}
					$plugins = get_plugins();
				}
				foreach ( $plugins as $file => $data ) {
					if ( $name === $file || 0 === strpos( $file, $name . '/' ) || $name . '.php' === $file ) {
						$name = $data['Name'];
						break;
					}
				}
				/* translators: %s: plugin name. */
				return sprintf( __( 'Plugin: %s', 'hera-site-monitor' ), $name );
			case 'theme':
				$theme = wp_get_theme( $name );
				/* translators: %s: theme name. */
				return sprintf( __( 'Theme: %s', 'hera-site-monitor' ), $theme->exists() ? $theme->get( 'Name' ) : $name );
			case 'mu-plugin':
				/* translators: %s: file or folder name of a must-use plugin. */
				return sprintf( __( 'Must-use plugin: %s', 'hera-site-monitor' ), $name );
			case 'page':
				/* translators: %s: path of a page of this site, such as /contact/. */
				return sprintf( __( 'Page: %s', 'hera-site-monitor' ), $name );
			case 'store':
				return __( 'WooCommerce store', 'hera-site-monitor' );
			case 'core':
				return __( 'WordPress core', 'hera-site-monitor' );
			case 'other':
				return __( 'Other code', 'hera-site-monitor' );
			default:
				return (string) $source;
		}
	}

	/**
	 * The label shown before an event's summary, such as "Fatal error".
	 *
	 * @param array $event Row from HSMON_Events::recent().
	 * @return string
	 */
	public static function kind_label( array $event ) {
		$details = json_decode( (string) $event['details'], true );
		$kind    = is_array( $details ) && isset( $details['kind'] ) ? $details['kind'] : '';

		if ( 'php_error' === $event['type'] ) {
			return 'fatal' === $kind ? __( 'Fatal error', 'hera-site-monitor' ) : __( 'PHP warning', 'hera-site-monitor' );
		}
		if ( 'page_check' === $event['type'] ) {
			return __( 'Page check', 'hera-site-monitor' );
		}
		if ( 'mail_failed' === $event['type'] ) {
			return __( 'Email', 'hera-site-monitor' );
		}
		if ( 'store' === $event['type'] ) {
			return __( 'Store', 'hera-site-monitor' );
		}

		return '';
	}

	/**
	 * The changes that came shortly before a problem first appeared, in words,
	 * such as "Started 4 mins after: Plugin X updated from 1.2 to 1.3."
	 *
	 * @param array $event Row from HSMON_Events::recent().
	 * @return string Empty when no change came in the hour before.
	 */
	public static function started_after( array $event ) {
		$changes = HSMON_Changes::before( $event['first_seen'] );
		if ( empty( $changes ) ) {
			return HSMON_Changes::near_own_start( $event['first_seen'] ) ? __( 'Seen since Hera Site Monitor started watching. It may be older.', 'hera-site-monitor' ) : '';
		}

		$what = implode( '; ', array_map( array( 'HSMON_Changes', 'describe' ), $changes ) );
		$seen = strtotime( $event['first_seen'] . ' UTC' );

		if ( 'found' === $changes[0]['how'] ) {
			/* translators: %s: one or more changes, such as "Plugin X updated from 1.2 to 1.3". */
			return sprintf( __( 'Started after a change the daily check found: %s.', 'hera-site-monitor' ), $what );
		}

		/* translators: 1: a span of time, such as "4 mins", 2: one or more changes, such as "Plugin X updated from 1.2 to 1.3". */
		return sprintf( __( 'Started %1$s after: %2$s.', 'hera-site-monitor' ), human_time_diff( $changes[0]['time'], max( $changes[0]['time'], (int) $seen ) ), $what );
	}

	/**
	 * The file and line an event points at, such as "wp-content/plugins/x/x.php, line 12".
	 *
	 * @param array $event Row from HSMON_Events::recent().
	 * @return string
	 */
	public static function location( array $event ) {
		$details = json_decode( (string) $event['details'], true );
		if ( 'php_error' !== $event['type'] || ! is_array( $details ) || empty( $details['file'] ) ) {
			return '';
		}

		/* translators: 1: file path, 2: line number. */
		$where = sprintf( __( '%1$s, line %2$d', 'hera-site-monitor' ), $details['file'], (int) $details['line'] );
		if ( ! empty( $details['called_from'] ) ) {
			/* translators: 1: where the error was raised, 2: file and line of the plugin or theme code that called it. */
			$where = sprintf( __( '%1$s, called from %2$s', 'hera-site-monitor' ), $where, $details['called_from'] );
		}

		return $where;
	}

	/**
	 * Add the top-level Site Monitor menu.
	 */
	public function register_menu() {
		$this->hook_suffixes['overview'] = (string) add_menu_page(
			__( 'Site Monitor', 'hera-site-monitor' ),
			__( 'Site Monitor', 'hera-site-monitor' ),
			self::CAPABILITY,
			self::PAGE,
			array( $this, 'render_overview' ),
			// hsmon-menu.css puts the Hera mark in the empty slot WordPress prints for 'none'.
			'none',
			81
		);
		add_submenu_page(
			self::PAGE,
			__( 'Site Monitor', 'hera-site-monitor' ),
			__( 'Overview', 'hera-site-monitor' ),
			self::CAPABILITY,
			self::PAGE,
			array( $this, 'render_overview' )
		);
		$this->hook_suffixes['pages']    = (string) add_submenu_page(
			self::PAGE,
			__( 'Page checks', 'hera-site-monitor' ),
			__( 'Page checks', 'hera-site-monitor' ),
			self::CAPABILITY,
			self::PAGES_PAGE,
			array( $this, 'render_pages' )
		);
		$this->hook_suffixes['changes']  = (string) add_submenu_page(
			self::PAGE,
			__( 'Changes', 'hera-site-monitor' ),
			__( 'Changes', 'hera-site-monitor' ),
			self::CAPABILITY,
			self::CHANGES_PAGE,
			array( $this, 'render_changes' )
		);
		$this->hook_suffixes['settings'] = (string) add_submenu_page(
			self::PAGE,
			__( 'Site Monitor Settings', 'hera-site-monitor' ),
			__( 'Settings', 'hera-site-monitor' ),
			self::CAPABILITY,
			self::SETTINGS_PAGE,
			array( $this, 'render_settings' )
		);
	}

	/**
	 * Show the number of critical open problems seen in the last 7 days on the
	 * menu item, the way core shows comments waiting for moderation. Added to
	 * the built menu rather than to the menu title, so the screens' hook names
	 * stay the same. HeraPress's "down" stays off it: it comes from one place
	 * outside, which can be a firewall answering the check.
	 */
	public function menu_count() {
		global $menu;

		if ( ! current_user_can( self::CAPABILITY ) || ! is_array( $menu ) ) {
			return;
		}

		$counts = HSMON_Events::open_counts_since( time() - HSMON_Events::CURRENT_DAYS * DAY_IN_SECONDS );
		$count  = $counts['critical'];
		if ( ! $count ) {
			return;
		}

		foreach ( $menu as $position => $item ) {
			if ( isset( $item[2] ) && self::PAGE === $item[2] ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- appends a count to this plugin's own menu item, as core does for Comments.
				$menu[ $position ][0] .= sprintf(
					' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
					$count,
					esc_html( number_format_i18n( $count ) ),
					/* translators: %s: number of critical problems. */
					esc_html( sprintf( _n( '%s critical problem', '%s critical problems', $count, 'hera-site-monitor' ), number_format_i18n( $count ) ) )
				);
				break;
			}
		}
	}

	/**
	 * Render the settings page.
	 */
	public function render_settings() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'hera-site-monitor' ), 403 );
		}

		include HSMON_PLUGIN_DIR . 'admin/views/page-settings.php';
	}

	/**
	 * Load the menu icon wherever the menu item shows, and the screens'
	 * stylesheet and scripts on this plugin's screens only.
	 *
	 * @param string $hook_suffix The current admin page.
	 */
	public function enqueue( $hook_suffix ) {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		wp_enqueue_style( 'hsmon-menu', HSMON_PLUGIN_URL . 'admin/css/hsmon-menu.css', array(), HSMON_VERSION );

		if ( ! in_array( $hook_suffix, array_filter( $this->hook_suffixes ), true ) ) {
			return;
		}

		wp_enqueue_style( 'hsmon-admin', HSMON_PLUGIN_URL . 'admin/css/hsmon-admin.css', array( 'hsmon-menu' ), HSMON_VERSION );

		if ( HSMON_Connection::is_connected() ) {
			self::enqueue_script(
				'hsmon-hub',
				'hsmonHub',
				array(
					'action'    => HSMON_Connection::CHECK_ACTION,
					'nonce'     => wp_create_nonce( HSMON_Connection::CHECK_ACTION ),
					'interval'  => HSMON_Connection::CHECK_EVERY * 1000,
					'maxWait'   => 30 * MINUTE_IN_SECONDS * 1000,
					// The overview shows HeraPress's results once the first copy of them arrives,
					// new screenshots once those asked for have arrived, HeraPress's view once
					// it changes or becomes current again, and new screenshot links once the
					// links it shows have run out.
					'waitData'  => $hook_suffix === $this->hook_suffixes['overview'] && null === HSMON_Connection::monitor(),
					'waitShots' => $hook_suffix === $this->hook_suffixes['overview'] && HSMON_Connection::capture_waiting(),
					'outside'   => $hook_suffix === $this->hook_suffixes['overview'] ? HSMON_Connection::outside_key() : null,
					'expired'   => $hook_suffix === $this->hook_suffixes['overview'] && HSMON_Connection::links_expired(),
					'text'      => array(
						'shots'    => __( 'The new screenshots are in. The screen now shows them.', 'hera-site-monitor' ),
						'telegram' => __( 'Telegram is linked. The screen now shows it.', 'hera-site-monitor' ),
					),
				),
				array( 'wp-a11y' )
			);
		}

		if ( $hook_suffix === $this->hook_suffixes['overview'] ) {
			wp_enqueue_script( 'hsmon-menu', HSMON_PLUGIN_URL . 'admin/js/hsmon-menu.js', array(), HSMON_VERSION, true );
		}
		if ( in_array( $hook_suffix, array( $this->hook_suffixes['overview'], $this->hook_suffixes['pages'], $this->hook_suffixes['settings'] ), true ) ) {
			wp_enqueue_script( 'hsmon-forms', HSMON_PLUGIN_URL . 'admin/js/hsmon-forms.js', array(), HSMON_VERSION, true );
		}

		$monitor = HSMON_Connection::monitor();
		// The Screenshots card, shown once HeraPress's first results are in, except for a local site.
		if ( $hook_suffix === $this->hook_suffixes['overview'] && null !== $monitor && null !== $monitor['uptime'] ) {
			wp_enqueue_script( 'hsmon-shots', HSMON_PLUGIN_URL . 'admin/js/hsmon-shots.js', array(), HSMON_VERSION, true );
		}
		// Send a test alert, in the HeraPress card whenever it shows the alerts part.
		if ( $hook_suffix === $this->hook_suffixes['overview'] && ! empty( $monitor['alerts'] ) ) {
			self::enqueue_script(
				'hsmon-test-alert',
				'hsmonTestAlert',
				array(
					'text' => array(
						'sending' => __( 'Sending a test alert...', 'hera-site-monitor' ),
						'failed'  => __( 'No answer came back. Reload this screen, and try again if the test alert does not arrive.', 'hera-site-monitor' ),
					),
				),
				array( 'wp-a11y' )
			);
		}
		if ( $hook_suffix === $this->hook_suffixes['overview'] && ! empty( $monitor['alerts']['telegram_available'] ) && empty( $monitor['alerts']['telegram_linked'] ) ) {
			// QR Code Generator for JavaScript by Kazuhiko Arase, MIT; its license is next to it.
			wp_enqueue_script( 'hsmon-qrcode', HSMON_PLUGIN_URL . 'admin/js/vendor/qrcode-generator/qrcode.js', array(), '2.0.4', true );
			self::enqueue_script(
				'hsmon-telegram',
				'hsmonTelegram',
				array(
					'action' => HSMON_Connection::TELEGRAM_ACTION,
					'nonce'  => wp_create_nonce( HSMON_Connection::TELEGRAM_ACTION ),
					'text'   => array(
						'scan'    => __( 'Scan this code with your phone. Telegram opens the HeraPress Alerts bot: tap Start, then Connect.', 'hera-site-monitor' ),
						'qr'      => __( 'QR code that opens the HeraPress Alerts bot in Telegram', 'hera-site-monitor' ),
						'open'    => __( 'Open Telegram', 'hera-site-monitor' ),
						'group'   => __( 'Add to a group', 'hera-site-monitor' ),
						/* translators: %s: a one-time code, such as K7M2Q9XA. */
						'code'    => __( 'Or send this code to the bot: %s', 'hera-site-monitor' ),
						'expires' => __( 'The code works once, for 10 minutes. For the next 30 minutes, this screen updates by itself once the chat is linked.', 'hera-site-monitor' ),
						'failed'  => __( 'HeraPress could not give a code. Try again in a few minutes.', 'hera-site-monitor' ),
						'expired' => __( 'This code has expired.', 'hera-site-monitor' ),
						'renew'   => __( 'Get a new code', 'hera-site-monitor' ),
						'stopped' => __( 'This screen has stopped watching for the link. Reload it to see whether the chat is linked.', 'hera-site-monitor' ),
						'reload'  => __( 'Reload this screen', 'hera-site-monitor' ),
					),
				),
				array( 'hsmon-qrcode', 'wp-a11y' )
			);
		}

		if ( $hook_suffix === $this->hook_suffixes['settings'] ) {
			self::enqueue_script(
				'hsmon-settings',
				'hsmonSettings',
				array(
					'action' => HSMON_Page_Picker::FIND_ACTION,
					'nonce'  => wp_create_nonce( HSMON_Page_Picker::FIND_ACTION ),
					'field'  => HSMON_Page_Check::PAGES_OPTION,
					'max'    => HSMON_Page_Check::max_pages() - 1,
					/* translators: 1: pages chosen, 2: most pages that can be chosen. */
					'count'  => __( '%1$s of %2$s chosen', 'hera-site-monitor' ),
					'none'   => __( 'No page found.', 'hera-site-monitor' ),
				)
			);
		}

		// The screens that show page results wait for a pending check.
		if ( in_array( $hook_suffix, array( $this->hook_suffixes['overview'], $this->hook_suffixes['pages'] ), true ) && self::waiting_for_check() ) {
			self::enqueue_script(
				'hsmon-overview',
				'hsmonOverview',
				array(
					'action'    => self::STATUS_ACTION,
					'nonce'     => wp_create_nonce( self::STATUS_ACTION ),
					'checkedAt' => self::last_checked(),
					'interval'  => 15000,
					'maxWait'   => 10 * MINUTE_IN_SECONDS * 1000,
					'text'      => array(
						'done'    => __( 'The page check has finished. The screen now shows its results.', 'hera-site-monitor' ),
						'stopped' => __( 'Reload this screen to see newer results.', 'hera-site-monitor' ),
					),
				),
				array( 'wp-a11y' )
			);
		}
	}

	/**
	 * Load one of the screens' scripts with its data.
	 *
	 * @param string $handle   Script handle, also the file name in admin/js/.
	 * @param string $variable Global variable the script reads its data from.
	 * @param array  $data     The data; the AJAX address is added.
	 * @param array  $deps     Handles of the scripts it needs.
	 */
	private static function enqueue_script( $handle, $variable, array $data, array $deps = array() ) {
		wp_enqueue_script( $handle, HSMON_PLUGIN_URL . 'admin/js/' . $handle . '.js', $deps, HSMON_VERSION, true );
		$data['ajaxUrl'] = admin_url( 'admin-ajax.php' );
		// wp_localize_script() would turn the numbers into strings.
		wp_add_inline_script( $handle, 'var ' . $variable . ' = ' . wp_json_encode( $data ) . ';', 'before' );
	}

	/**
	 * The plain-language name of a severity.
	 *
	 * @param string $severity One of HSMON_Events::SEVERITIES.
	 * @return string
	 */
	public static function severity_label( $severity ) {
		switch ( $severity ) {
			case 'critical':
				return __( 'Critical', 'hera-site-monitor' );
			case 'warning':
				return __( 'Worth a look', 'hera-site-monitor' );
			default:
				return __( 'For information', 'hera-site-monitor' );
		}
	}

	/**
	 * Prints a link to a page on herapress.com after a sentence, opening in a
	 * new tab and saying so, or nothing.
	 *
	 * @param array $link Address and words, or empty.
	 * @return void
	 */
	public static function help_link( array $link ) {
		if ( ! $link ) {
			return;
		}
		printf(
			' <a class="hsmon-help" href="%1$s" target="_blank" rel="noopener">%2$s<svg class="hsmon-newtab" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true" focusable="false"><path d="M4.5 2.5h-2v7h7v-2M7 2.5h2.5V5M9.5 2.5 5.5 6.5" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="screen-reader-text">%3$s</span></a>',
			esc_url( $link[0] ),
			esc_html( $link[1] ),
			esc_html__( '(opens in a new tab)', 'hera-site-monitor' )
		);
	}

	/**
	 * How long ago a stored UTC time was, in words.
	 *
	 * @param string $utc_datetime Y-m-d H:i:s in UTC.
	 * @return string
	 */
	public static function time_ago( $utc_datetime ) {
		$time = strtotime( $utc_datetime . ' UTC' );
		if ( false === $time ) {
			return '';
		}

		/* translators: %s: a span of time, such as "5 mins". */
		return sprintf( __( '%s ago', 'hera-site-monitor' ), human_time_diff( $time, time() ) );
	}

	/**
	 * Render the overview page.
	 */
	public function render_overview() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'hera-site-monitor' ), 403 );
		}

		// Notices changes made outside WordPress, such as files uploaded by SFTP.
		HSMON_Changes::detect( 'found', false );

		$hsmon         = HSMON_Overview::build( self::current_view(), self::current_paged() );
		$hsmon_waiting = self::waiting_for_check();

		include HSMON_PLUGIN_DIR . 'admin/views/page-overview.php';
	}

	/**
	 * Render the page checks screen.
	 */
	public function render_pages() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'hera-site-monitor' ), 403 );
		}

		$hsmon         = HSMON_Overview::build_pages();
		$hsmon_waiting = self::waiting_for_check();

		include HSMON_PLUGIN_DIR . 'admin/views/page-pages.php';
	}

	/**
	 * Render the changes screen.
	 */
	public function render_changes() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'hera-site-monitor' ), 403 );
		}

		HSMON_Changes::detect( 'found', false );

		$hsmon = HSMON_Overview::build_changes( self::current_changes_view(), self::current_paged() );

		include HSMON_PLUGIN_DIR . 'admin/views/page-changes.php';
	}

	/**
	 * Previous and next links and the page numbers of a list, with how many
	 * items it holds; nothing when the list fits on one page.
	 *
	 * @param array  $pager    From HSMON_Overview::pager().
	 * @param string $base     Address of the list's first page.
	 * @param string $fragment Anchor to keep on the list, such as #hsmon-problems.
	 */
	public static function pager( array $pager, $base, $fragment = '' ) {
		if ( $pager['pages'] < 2 ) {
			return;
		}
		$first = $pager['offset'] + 1;
		$last  = min( $pager['total'], $pager['offset'] + $pager['per_page'] );

		echo '<div class="hsmon-pager">';
		/* translators: 1: first item shown, 2: last item shown, 3: all items. */
		echo '<span class="hsmon-pager__info">' . esc_html( sprintf( __( 'Showing %1$s to %2$s of %3$s', 'hera-site-monitor' ), number_format_i18n( $first ), number_format_i18n( $last ), number_format_i18n( $pager['total'] ) ) ) . '</span>';
		echo '<span class="hsmon-pager__links">';
		$link = function ( $page ) use ( $base, $fragment ) {
			return add_query_arg( 'hsmon_paged', $page, $base ) . $fragment;
		};
		if ( $pager['paged'] > 1 ) {
			echo '<a class="button button-small" href="' . esc_url( $link( $pager['paged'] - 1 ) ) . '">' . esc_html__( 'Previous', 'hera-site-monitor' ) . '</a>';
		}
		for ( $page = 1; $page <= $pager['pages']; $page++ ) {
			if ( $page === $pager['paged'] ) {
				echo '<span class="hsmon-pager__current" aria-current="page">' . esc_html( number_format_i18n( $page ) ) . '</span>';
			} else {
				echo '<a class="hsmon-pager__page" href="' . esc_url( $link( $page ) ) . '">' . esc_html( number_format_i18n( $page ) ) . '</a>';
			}
		}
		if ( $pager['paged'] < $pager['pages'] ) {
			echo '<a class="button button-small" href="' . esc_url( $link( $pager['paged'] + 1 ) ) . '">' . esc_html__( 'Next', 'hera-site-monitor' ) . '</a>';
		}
		echo '</span></div>';
	}

	/**
	 * The tabs of the plugin's screens, as the screens' own navigation.
	 *
	 * @param string $current Slug of the screen shown.
	 */
	public static function tabs( $current ) {
		$tabs = array(
			self::PAGE          => __( 'Overview', 'hera-site-monitor' ),
			self::PAGES_PAGE    => __( 'Page checks', 'hera-site-monitor' ),
			self::CHANGES_PAGE  => __( 'Changes', 'hera-site-monitor' ),
			self::SETTINGS_PAGE => __( 'Settings', 'hera-site-monitor' ),
		);
		echo '<nav class="nav-tab-wrapper hsmon-tabs" aria-label="' . esc_attr__( 'Site Monitor screens', 'hera-site-monitor' ) . '">';
		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a href="%1$s" class="nav-tab%2$s"%3$s>%4$s</a>',
				esc_url( admin_url( 'admin.php?page=' . $slug ) ),
				$current === $slug ? ' nav-tab-active' : '',
				$current === $slug ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * The name of a HeraPress environment for the start of a line, such as Live site.
	 *
	 * @param string $environment local, staging or production.
	 * @return string
	 */
	public static function environment_title( $environment ) {
		switch ( $environment ) {
			case 'local':
				return __( 'Local site', 'hera-site-monitor' );
			case 'staging':
				return __( 'Staging site', 'hera-site-monitor' );
			default:
				return __( 'Live site', 'hera-site-monitor' );
		}
	}
}
