<?php
/**
 * Adds the plugin's findings to Tools > Site Health, and notices when
 * WordPress fails to send an email.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Site Health tests and the email failure listener.
 */
class HSMON_Site_Health {

	/**
	 * Days of PHP errors and email failures the tests look back on.
	 */
	const DAYS = 7;

	/**
	 * Hours after which page checks are late.
	 */
	const LATE_HOURS = 3;

	/**
	 * Hook into Site Health and wp_mail().
	 */
	public static function init() {
		add_filter( 'site_status_tests', array( __CLASS__, 'register' ) );
		add_action( 'wp_mail_failed', array( __CLASS__, 'mail_failed' ) );
	}

	/**
	 * Add the tests. They read stored results only, so they run directly.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public static function register( $tests ) {
		$tests = (array) $tests;

		$tests['direct']['hsmon_php_errors']  = array(
			'label' => __( 'PHP errors seen by Hera Site Monitor', 'hera-site-monitor' ),
			'test'  => array( __CLASS__, 'test_php_errors' ),
		);
		$tests['direct']['hsmon_page_checks'] = array(
			'label' => __( 'Page checks by Hera Site Monitor', 'hera-site-monitor' ),
			'test'  => array( __CLASS__, 'test_page_checks' ),
		);
		$tests['direct']['hsmon_email']       = array(
			'label' => __( 'Email sending seen by Hera Site Monitor', 'hera-site-monitor' ),
			'test'  => array( __CLASS__, 'test_email' ),
		);

		return $tests;
	}

	/**
	 * PHP errors in the last seven days.
	 *
	 * @return array Site Health result.
	 */
	public static function test_php_errors() {
		$counts = HSMON_Events::open_counts_since( time() - self::DAYS * DAY_IN_SECONDS, 'php_error' );

		if ( $counts['critical'] > 0 ) {
			return self::result(
				'hsmon_php_errors',
				'critical',
				/* translators: %s: number of fatal errors. */
				sprintf( _n( '%s PHP fatal error happened on this site in the last 7 days', '%s different PHP fatal errors happened on this site in the last 7 days', $counts['critical'], 'hera-site-monitor' ), number_format_i18n( $counts['critical'] ) ),
				__( 'A fatal error stops the request it happens on: a page shows "There has been a critical error on this website" or a blank page, and a scheduled task or a background request stops. The Site Monitor screen says which.', 'hera-site-monitor' )
			);
		}

		return self::result(
			'hsmon_php_errors',
			'good',
			__( 'No open PHP fatal error from the last 7 days', 'hera-site-monitor' ),
			__( 'Hera Site Monitor records PHP fatal errors on every page load, including pages only your visitors see.', 'hera-site-monitor' )
		);
	}

	/**
	 * The latest page checks, and whether they still run.
	 *
	 * @return array Site Health result.
	 */
	public static function test_page_checks() {
		$status = (array) get_option( HSMON_Page_Check::STATUS_OPTION, array() );
		$pages  = isset( $status['pages'] ) ? (array) $status['pages'] : array();

		if ( empty( $status['checked_at'] ) ) {
			if ( ! wp_next_scheduled( HSMON_Page_Check::CRON_HOOK ) ) {
				return self::result(
					'hsmon_page_checks',
					'recommended',
					__( 'The page checks are not scheduled', 'hera-site-monitor' ),
					__( 'Deactivate and activate Hera Site Monitor to schedule them again.', 'hera-site-monitor' )
				);
			}
			if ( HSMON_Page_Check::stalled() ) {
				$text = __( 'No page check has run since Hera Site Monitor was activated, although the first one was due well over an hour ago and the site was visited since. WordPress runs its scheduled tasks (WP-Cron) when someone visits the site, and the checks wait for them.', 'hera-site-monitor' );
				if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) {
					$text .= ' ' . __( 'WP-Cron is switched off in wp-config.php, so a task on the server has to run WordPress\'s scheduled tasks.', 'hera-site-monitor' );
				}
				return self::result( 'hsmon_page_checks', 'recommended', __( 'The page checks have not started', 'hera-site-monitor' ), $text );
			}
			return self::result(
				'hsmon_page_checks',
				'good',
				__( 'The page checks start within minutes', 'hera-site-monitor' ),
				__( 'A few minutes after activation, Hera Site Monitor requests your pages as a logged-out visitor, then their own stylesheets and scripts, and looks for signs that a page is broken. It does so again every hour.', 'hera-site-monitor' )
			);
		}

		// A page counts here only while it has an open problem: the owner may have ignored it, or marked it as fixed.
		$open = HSMON_Events::open_sources_since( time() - self::DAYS * DAY_IN_SECONDS, 'page_check' );
		foreach ( $pages as $url => $result ) {
			$source = HSMON_Page_Check::source( (string) $url );
			if ( isset( $result['state'] ) && in_array( $result['state'], array( 'problem', 'unchecked' ), true ) && ! isset( $open[ $source ] ) ) {
				$pages[ $url ]['state']    = 'ok';
				$pages[ $url ]['severity'] = '';
			} elseif ( isset( $result['severity'], $open[ $source ] ) && 'critical' === $result['severity'] && 'critical' !== $open[ $source ] ) {
				$pages[ $url ]['severity'] = $open[ $source ];
			}
		}

		$severities = wp_list_pluck( $pages, 'severity' );
		$states     = wp_list_pluck( $pages, 'state' );

		if ( in_array( 'critical', $severities, true ) ) {
			return self::result(
				'hsmon_page_checks',
				'critical',
				__( 'A page of this site looks broken', 'hera-site-monitor' ),
				self::page_list( $pages, 'problem' )
			);
		}

		if ( in_array( 'problem', $states, true ) ) {
			return self::result(
				'hsmon_page_checks',
				'recommended',
				__( 'The page checks found a problem', 'hera-site-monitor' ),
				self::page_list( $pages, 'problem' )
			);
		}

		if ( in_array( 'unchecked', $states, true ) ) {
			return self::result(
				'hsmon_page_checks',
				'recommended',
				__( 'Some pages could not be checked', 'hera-site-monitor' ),
				'<p>' . esc_html__( 'The site could not load these pages the way a visitor gets them, so they were not checked. Each one says why: often the host, a firewall, a security plugin or a password stopped the site from loading its own pages.', 'hera-site-monitor' ) . '</p>' . self::page_list( $pages, 'unchecked' )
			);
		}

		if ( (int) $status['checked_at'] < time() - self::LATE_HOURS * HOUR_IN_SECONDS ) {
			return self::result(
				'hsmon_page_checks',
				'recommended',
				__( 'The page checks are late', 'hera-site-monitor' ),
				/* translators: %s: how long ago, such as "5 hours". */
				sprintf( __( 'The last page check ran %s ago, although it should run every hour. WordPress runs scheduled tasks when someone visits the site, so on a quiet site, or when WP-Cron is switched off without a server task in its place, the checks fall behind.', 'hera-site-monitor' ), human_time_diff( (int) $status['checked_at'], time() ) )
			);
		}

		return self::result(
			'hsmon_page_checks',
			'good',
			__( 'The checked pages look fine', 'hera-site-monitor' ),
			/* translators: %s: number of pages. */
			sprintf( _n( '%s page was checked within the last hours and nothing was wrong.', '%s pages were checked within the last hours and nothing was wrong.', count( $pages ), 'hera-site-monitor' ), number_format_i18n( count( $pages ) ) )
		);
	}

	/**
	 * Whether WordPress failed to send email in the last seven days.
	 *
	 * @return array Site Health result.
	 */
	public static function test_email() {
		$counts = HSMON_Events::open_counts_since( time() - self::DAYS * DAY_IN_SECONDS, 'mail_failed' );

		if ( array_sum( $counts ) > 0 ) {
			return self::result(
				'hsmon_email',
				'recommended',
				__( 'WordPress could not send some emails in the last 7 days', 'hera-site-monitor' ),
				__( 'Order emails, password resets and notifications from this site may not arrive. Many hosts need an SMTP plugin or service for WordPress to send email reliably. The error is listed on the Site Monitor screen.', 'hera-site-monitor' )
			);
		}

		return self::result(
			'hsmon_email',
			'good',
			__( 'No failed email in the last 7 days', 'hera-site-monitor' ),
			__( 'Hera Site Monitor notes every email WordPress fails to send.', 'hera-site-monitor' )
		);
	}

	/**
	 * Record a failed email. Only the error message is kept, with addresses
	 * removed: never the recipients, subject or content.
	 *
	 * @param \WP_Error $error The error wp_mail() reported.
	 */
	public static function mail_failed( $error ) {
		if ( ! $error instanceof \WP_Error ) {
			return;
		}

		$message = $error->get_error_message();

		HSMON_Events::record(
			array(
				'type'     => 'mail_failed',
				'severity' => 'warning',
				/* translators: %s: the error message of the mail library. */
				'summary'  => sprintf( __( 'WordPress could not send an email: %s', 'hera-site-monitor' ), $message ),
				'identity' => 'mail|' . $message,
				'source'   => 'core',
			)
		);
	}

	/**
	 * A Site Health result.
	 *
	 * @param string $test        Test ID.
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Headline.
	 * @param string $description Explanation, plain text or the HTML of page_list().
	 * @return array
	 */
	private static function result( $test, $status, $label, $description ) {
		$description = 0 === strpos( $description, '<' ) ? $description : '<p>' . esc_html( $description ) . '</p>';

		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Site Monitor', 'hera-site-monitor' ),
				'color' => 'critical' === $status ? 'red' : 'blue',
			),
			'description' => $description,
			'actions'     => sprintf(
				'<p><a href="%s">%s</a></p>',
				esc_url( admin_url( 'admin.php?page=hsmon-overview' ) ),
				esc_html__( 'Open the Site Monitor screen', 'hera-site-monitor' )
			),
			'test'        => $test,
		);
	}

	/**
	 * The pages in one state, with what was found, as an HTML list.
	 *
	 * @param array  $pages Page results by address.
	 * @param string $state ok, problem or unchecked.
	 * @return string
	 */
	private static function page_list( array $pages, $state ) {
		$items = '';
		foreach ( $pages as $url => $result ) {
			if ( isset( $result['state'] ) && $state === $result['state'] ) {
				$items .= '<li><strong>' . esc_html( substr( HSMON_Page_Check::source( $url ), 5 ) ) . '</strong>: ' . esc_html( implode( ' ', (array) $result['findings'] ) ) . '</li>';
			}
		}

		return '' === $items ? '' : '<ul>' . $items . '</ul>';
	}
}
