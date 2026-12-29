<?php
/**
 * Requests the site's own pages as a logged-out visitor, then their own
 * stylesheets and scripts, and looks for the signs of a broken page.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Page checks through loopback requests: the site asks itself for its pages.
 */
class HSMON_Page_Check {

	/**
	 * The hourly WP-Cron event.
	 */
	const CRON_HOOK = 'hsmon_page_checks';

	/**
	 * Extra pages to check, besides the home page.
	 */
	const PAGES_OPTION = 'hsmon_pages';

	/**
	 * The result of the latest run.
	 */
	const STATUS_OPTION = 'hsmon_page_status';

	/**
	 * Size and stylesheet count of each page at its last good check.
	 */
	const BASELINE_OPTION = 'hsmon_page_baselines';

	/**
	 * The results of the last checks of each page, oldest first: one letter per
	 * check, o (OK), w (problem found), x (broken) or u (could not check).
	 */
	const HISTORY_OPTION = 'hsmon_page_history';

	/**
	 * Checks kept in that history for each page.
	 */
	const HISTORY_SIZE = 24;

	/**
	 * The load times of the same checks, in milliseconds, oldest first; 0 when
	 * the page did not answer.
	 */
	const TIMES_OPTION = 'hsmon_page_times';

	/**
	 * Pages checked, the home page included, unless the hsmon_max_pages filter says otherwise.
	 */
	const MAX_PAGES = 10;

	/**
	 * Stylesheets checked per page, and scripts checked per page, unless the
	 * hsmon_max_assets_per_page filter says otherwise. A cap per page, not per
	 * run, so a page with many scripts cannot use up the checks of the pages after it.
	 */
	const MAX_ASSETS_PER_PAGE = 30;

	/**
	 * Findings that mean the page itself could not be checked.
	 */
	const UNCHECKED_KINDS = array( 'unreachable', 'challenge', 'blocked', 'redirected', 'unexpected', 'maintenance_mode', 'password' );

	/**
	 * Redirects a check follows on this site before it calls them a loop, as WordPress's own client does.
	 */
	const MAX_REDIRECTS = 5;

	/**
	 * When a request first found the hourly check much too late (stalled()).
	 */
	const LATE_SEEN_TRANSIENT = 'hsmon_page_checks_late_seen';

	/**
	 * Hook the scheduled run.
	 */
	public static function init() {
		add_action( self::CRON_HOOK, array( __CLASS__, 'run_all' ) );
		add_action( 'add_option_' . self::PAGES_OPTION, array( __CLASS__, 'after_pages_added' ), 10, 2 );
		add_action( 'update_option_' . self::PAGES_OPTION, array( __CLASS__, 'after_pages_changed' ), 10, 2 );
	}

	/**
	 * The page list was saved for the first time.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  The new list.
	 */
	public static function after_pages_added( $option, $value ) {
		self::after_pages_changed( array(), $value );
	}

	/**
	 * The page list changed: a page taken off it is no longer checked, so its
	 * result and its open problems go; a page put on it is checked a minute
	 * and a half later instead of at the next hourly run.
	 *
	 * @param mixed $old_value The list before.
	 * @param mixed $value     The list now.
	 */
	public static function after_pages_changed( $old_value, $value ) {
		self::forget_unlisted();

		$added = array_diff( array_map( 'strval', (array) $value ), array_map( 'strval', (array) $old_value ) );
		if ( empty( $added ) ) {
			return;
		}

		HSMON_Changes::schedule_recheck();
		// Only the settings screen shows this; elsewhere the function is not loaded.
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error(
				self::PAGES_OPTION,
				'hsmon_pages_added',
				__( 'Settings saved. The pages you added are checked within a few minutes, and their results show on the Site Monitor screen.', 'hera-site-monitor' ),
				'success'
			);
		}
	}

	/**
	 * Drop the results and mark as fixed the open problems of pages that are
	 * no longer checked.
	 */
	public static function forget_unlisted() {
		$listed = self::pages();
		$status = get_option( self::STATUS_OPTION );

		if ( is_array( $status ) && ! empty( $status['pages'] ) ) {
			$kept = array_intersect_key( (array) $status['pages'], array_flip( $listed ) );
			if ( count( $kept ) !== count( $status['pages'] ) ) {
				$status['pages'] = $kept;
				update_option( self::STATUS_OPTION, $status, false );
			}
		}

		foreach ( array( self::HISTORY_OPTION, self::TIMES_OPTION ) as $option ) {
			$kept = get_option( $option );
			if ( is_array( $kept ) && array_diff_key( $kept, array_flip( $listed ) ) ) {
				update_option( $option, array_intersect_key( $kept, array_flip( $listed ) ), false );
			}
		}

		HSMON_Events::resolve_other_sources( 'page_check', array_map( array( __CLASS__, 'source' ), $listed ) );
	}

	/**
	 * When the pages are checked next: the hourly run, or the check after a
	 * change when that comes first. 0 when neither is scheduled.
	 *
	 * @return int Unix time.
	 */
	public static function next_run() {
		$times = array_filter( array( (int) wp_next_scheduled( self::CRON_HOOK ), (int) wp_next_scheduled( HSMON_Changes::RECHECK_HOOK ) ) );

		return $times ? min( $times ) : 0;
	}

	/**
	 * A page address as the settings show it: from the slash when it is on this
	 * site, such as /contact/, the way the owner can type it.
	 *
	 * @param string $url Stored address.
	 * @return string
	 */
	public static function display_address( $url ) {
		$url  = (string) $url;
		$home = untrailingslashit( home_url() );

		return 0 === strpos( $url, $home . '/' ) ? substr( $url, strlen( $home ) ) : $url;
	}

	/**
	 * The pages to check: the home page first, the cart page of a WooCommerce
	 * store next, then the ones the owner added.
	 *
	 * @return string[]
	 */
	public static function pages() {
		$always = array( home_url( '/' ) );
		if ( class_exists( 'HSMON_WooCommerce' ) && '' !== HSMON_WooCommerce::cart_url() ) {
			$always[] = HSMON_WooCommerce::cart_url();
		}
		$extra = array_slice( (array) get_option( self::PAGES_OPTION, array() ), 0, self::max_pages() - 1 );

		return array_values( array_unique( array_map( 'strval', array_merge( $always, $extra ) ) ) );
	}

	/**
	 * How many pages are checked at most, the home page included.
	 *
	 * @return int
	 */
	public static function max_pages() {
		/**
		 * Filters how many pages are checked, the home page included.
		 *
		 * @param int $max Default 10.
		 */
		return max( 1, (int) apply_filters( 'hsmon_max_pages', self::MAX_PAGES ) );
	}

	/**
	 * Clean the list of extra pages from the settings form: one address per
	 * line, on this site only, home page and repeats left out.
	 *
	 * @param mixed $value Textarea text or a list.
	 * @return string[]
	 */
	public static function sanitize_pages( $value ) {
		$lines = is_array( $value ) ? $value : preg_split( '/[\r\n]+/', (string) $value );
		$home  = home_url( '/' );
		$pages = array();

		foreach ( (array) $lines as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line ) {
				continue;
			}
			if ( '/' === substr( $line, 0, 1 ) && '//' !== substr( $line, 0, 2 ) ) {
				$line = home_url( $line );
			}
			$url = esc_url_raw( $line, array( 'http', 'https' ) );
			if ( '' === $url || ! self::is_own_url( $url ) || untrailingslashit( $url ) === untrailingslashit( $home ) ) {
				continue;
			}
			$pages[] = $url;
		}

		return array_slice( array_values( array_unique( $pages ) ), 0, self::max_pages() - 1 );
	}

	/**
	 * Whether an address is on this site's own host.
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function is_own_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		$home  = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) || ! is_array( $home ) || empty( $parts['host'] ) || empty( $home['host'] ) || strtolower( $parts['host'] ) !== strtolower( $home['host'] ) ) {
			return false;
		}

		// Another port of the same host is another service, such as a database or a cache.
		$default = function ( array $address ) {
			return isset( $address['scheme'] ) && 'http' === strtolower( $address['scheme'] ) ? 80 : 443;
		};
		$port    = function ( array $address ) use ( $default ) {
			return isset( $address['port'] ) ? (int) $address['port'] : $default( $address );
		};
		if ( $port( $parts ) === $port( $home ) ) {
			return true;
		}

		// http:// and https:// on their usual ports are the same site, unless the site itself answers on another port.
		return $port( $home ) === $default( $home ) && $port( $parts ) === $default( $parts );
	}

	/**
	 * Whether the hourly page check has stopped running because WordPress's
	 * scheduled tasks (WP-Cron) do not run: its event is more than an hour and
	 * a half late, and an earlier request already found it late at least half
	 * an hour before. WordPress starts a late task at the end of the next
	 * request, so on a site that was only quiet the request that finds it late
	 * starts it, and a server task that runs every hour keeps it under that.
	 *
	 * @return bool
	 */
	public static function stalled() {
		$due = self::due_at();
		if ( $due && $due >= time() - 90 * MINUTE_IN_SECONDS ) {
			return false;
		}
		$seen = (int) get_transient( self::LATE_SEEN_TRANSIENT );
		if ( ! $seen ) {
			set_transient( self::LATE_SEEN_TRANSIENT, time(), DAY_IN_SECONDS );
			return false;
		}

		return $seen < time() - 30 * MINUTE_IN_SECONDS;
	}

	/**
	 * When the hourly page check is due, or 0 when it is not scheduled.
	 *
	 * @return int Unix time.
	 */
	public static function due_at() {
		return (int) wp_next_scheduled( self::CRON_HOOK );
	}

	/**
	 * Check every page, one after the other, and store the result.
	 *
	 * @return array<string, array> Result per page.
	 */
	public static function run_all() {
		$asset_results = array();
		$results       = array();

		foreach ( self::pages() as $url ) {
			$results[ $url ] = self::check_page( $url, $asset_results );
		}

		update_option(
			self::STATUS_OPTION,
			array(
				'checked_at' => time(),
				'pages'      => $results,
			),
			false
		);
		HSMON_Events::resolve_other_sources( 'page_check', array_map( array( __CLASS__, 'source' ), array_keys( $results ) ) );
		self::remember( $results );
		delete_transient( self::LATE_SEEN_TRANSIENT );

		return $results;
	}

	/**
	 * Add a run's results to each page's history and to the daily counts.
	 *
	 * @param array<string, array> $results Result per page.
	 */
	public static function remember( array $results ) {
		$stored  = get_option( self::HISTORY_OPTION, array() );
		$timed   = get_option( self::TIMES_OPTION, array() );
		$history = array();
		$times   = array();

		foreach ( $results as $url => $result ) {
			$before_times  = is_array( $timed ) && isset( $timed[ $url ] ) ? array_map( 'intval', (array) $timed[ $url ] ) : array();
			$times[ $url ] = array_slice( array_merge( $before_times, array( isset( $result['ms'] ) ? (int) $result['ms'] : 0 ) ), -self::HISTORY_SIZE );

			$before = is_array( $stored ) && isset( $stored[ $url ] ) ? (string) $stored[ $url ] : '';
			if ( 'unchecked' === $result['state'] ) {
				$letter = 'u';
			} elseif ( 'ok' === $result['state'] ) {
				$letter = 'o';
			} else {
				$letter = 'critical' === $result['severity'] ? 'x' : 'w';
			}
			$history[ $url ] = substr( $before . $letter, -self::HISTORY_SIZE );
		}

		update_option( self::HISTORY_OPTION, $history, false );
		update_option( self::TIMES_OPTION, $times, false );
		HSMON_Stats::add( 'checks', count( $results ) );
		HSMON_Stats::add( 'check_problems', count( wp_list_filter( $results, array( 'state' => 'problem' ) ) ) );
	}

	/**
	 * The last results of a page, oldest first, as letters (see HISTORY_OPTION).
	 *
	 * @param string $url Page address.
	 * @return string
	 */
	public static function history( $url ) {
		$history = get_option( self::HISTORY_OPTION, array() );

		return is_array( $history ) && isset( $history[ $url ] ) ? (string) $history[ $url ] : '';
	}

	/**
	 * The load times of a page's last checks that answered: the last one, the
	 * average and the slowest, in milliseconds; 0 when none was measured.
	 *
	 * @param string $url Page address.
	 * @return array{last: int, average: int, slowest: int, count: int}
	 */
	public static function times( $url ) {
		$timed    = get_option( self::TIMES_OPTION, array() );
		$measured = array_values( array_filter( array_map( 'intval', is_array( $timed ) && isset( $timed[ $url ] ) ? (array) $timed[ $url ] : array() ) ) );

		return array(
			'last'    => $measured ? (int) end( $measured ) : 0,
			'average' => $measured ? (int) round( array_sum( $measured ) / count( $measured ) ) : 0,
			'slowest' => $measured ? max( $measured ) : 0,
			'count'   => count( $measured ),
		);
	}

	/**
	 * Check one page, record what is wrong and mark as fixed what is not wrong any more.
	 *
	 * @param string $url           Page address.
	 * @param array  $asset_results Stylesheet and script results already known in this run.
	 * @return array{state: string, severity: string, code: int, findings: string[], kinds: string[], ms: int, landing?: string}
	 */
	public static function check_page( $url, array &$asset_results ) {
		$started  = microtime( true );
		$request  = self::request_own( 'GET', add_query_arg( 'hsmon_check', time(), $url ), self::request_args( 10 ) );
		$response = $request['response'];
		$load_ms  = (int) round( ( microtime( true ) - $started ) * 1000 );
		$baseline = self::baseline( $url );

		$code    = null;
		$landed  = array();
		$checked = '';
		if ( ! is_wp_error( $response ) && ( '' !== $request['left'] || ( $request['first'] && ! self::same_address( $url, $request['url'] ) ) ) ) {
			$landed = array(
				'url'  => remove_query_arg( 'hsmon_check', '' !== $request['left'] ? $request['left'] : $request['url'] ),
				'code' => $request['first'],
			);
		}
		// A home page that sends every visitor to another page of the site, such as /en/, is that page.
		if ( $landed && self::same_address( $url, home_url( '/' ) ) && self::is_own_url( $landed['url'] ) ) {
			$checked = $landed['url'];
			$landed  = array();
		}
		$at = '' === $checked ? $url : $checked;
		if ( is_wp_error( $response ) ) {
			$findings = self::analyze_response( $url, 0, array(), '', $response->get_error_message(), $baseline );
		} elseif ( $landed ) {
			$findings = array( self::redirected_finding( $url, $landed['url'] ) );
			// The page's own answer, such as 302, rather than that of the page it sent the check on to.
			$code = $landed['code'];
		} else {
			$body        = (string) wp_remote_retrieve_body( $response );
			$status      = (int) wp_remote_retrieve_response_code( $response );
			$maintenance = HSMON_Maintenance::current();
			if ( ! is_array( $maintenance ) && self::shows_coming_soon( $body ) ) {
				// WooCommerce's coming soon page answers 200, also while only the store pages are closed.
				$maintenance = array(
					'mode'       => 'coming_soon',
					'store_only' => 'yes' === get_option( 'woocommerce_store_pages_only' ),
				);
			}
			$findings = self::analyze_response( $at, $status, wp_remote_retrieve_headers( $response ), $body, '', $baseline, $maintenance );
			if ( 200 === $status && ! self::is_unchecked( $findings ) && self::asks_password( $at, $body ) ) {
				$findings = array( self::finding( 'password', 'notice', __( 'The page asks for a password, so the check cannot see it.', 'hera-site-monitor' ), true ) );
			}

			if ( ! self::is_unchecked( $findings ) && 200 === $status ) {
				// The cart page shows a maintenance or coming soon mode's page while the mode is on.
				if ( ! is_array( $maintenance ) && class_exists( 'HSMON_WooCommerce' ) && HSMON_WooCommerce::cart_url() === $url ) {
					$cart = HSMON_WooCommerce::cart_finding( $body );
					if ( $cart ) {
						$findings[] = array_merge(
							$cart,
							array(
								'unchecked' => false,
								'subject'   => '',
							)
						);
					}
				}

				/**
				 * Filters how many stylesheets, and how many scripts, are checked on each page.
				 *
				 * @param int $max Default 30.
				 */
				$per_page = max( 1, (int) apply_filters( 'hsmon_max_assets_per_page', self::MAX_ASSETS_PER_PAGE ) );
				$assets   = array_merge(
					array_slice( self::extract_assets( $body, $at, 'css' ), 0, $per_page ),
					array_slice( self::extract_assets( $body, $at, 'js' ), 0, $per_page )
				);

				foreach ( $assets as $asset ) {
					$key = $asset['kind'] . '|' . $asset['url'];
					if ( ! array_key_exists( $key, $asset_results ) ) {
						$asset_results[ $key ] = self::check_asset( $asset );
					}
					if ( is_array( $asset_results[ $key ] ) ) {
						$findings[] = $asset_results[ $key ];
					}
				}

				// Only a healthy page becomes the new normal; otherwise a page that lost
				// its content would close its own warning at the next check.
				// Nor does a page that may show a maintenance or coming soon mode's page instead of its own.
				if ( ! is_array( $maintenance ) && ! self::has_critical( $findings ) && ! in_array( 'shrunk', wp_list_pluck( $findings, 'kind' ), true ) ) {
					self::save_baseline( $url, strlen( $body ), count( self::extract_assets( $body, $at, 'css', true ) ), self::text_length( $body ) );
				}
			}
		}

		$result = self::record( $url, $response, $findings, $code, $checked );
		// How long the page itself took to arrive, before its stylesheets and scripts were checked.
		$result['ms'] = is_wp_error( $response ) ? 0 : $load_ms;
		if ( '' !== $checked ) {
			$result['landing'] = self::display_address( $checked );
		}

		return $result;
	}

	/**
	 * Request an address of this site, following its redirects only while they
	 * stay on this site, so a page or a file that redirects elsewhere never makes
	 * the site ask another site for anything.
	 *
	 * @param string $method GET or HEAD.
	 * @param string $url    Address.
	 * @param array  $args   Request arguments.
	 * @return array{response: array|\WP_Error, url: string, first: int, left: string} The last answer and where it came from, the status of the first redirect, and the other site a redirect pointed to.
	 */
	private static function request_own( $method, $url, array $args ) {
		$args['redirection'] = 0;
		$at                  = $url;
		$first               = 0;

		for ( $hop = 0; ; $hop++ ) {
			$response = 'HEAD' === $method ? wp_remote_head( $at, $args ) : wp_remote_get( $at, $args );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
			$location = $code >= 300 && $code < 400 ? wp_remote_retrieve_header( $response, 'location' ) : '';
			$location = is_array( $location ) ? (string) reset( $location ) : (string) $location;
			if ( '' === $location ) {
				return array(
					'response' => $response,
					'url'      => $at,
					'first'    => $first,
					'left'     => '',
				);
			}

			$first = $first ? $first : $code;
			$next  = WP_Http::make_absolute_url( $location, $at );
			// A cookie the site sets on a redirect goes with the next request, as a visitor's browser sends it.
			foreach ( wp_remote_retrieve_cookies( $response ) as $cookie ) {
				if ( $cookie instanceof WP_Http_Cookie && '' !== (string) $cookie->name ) {
					$args['cookies'][ $cookie->name ] = $cookie;
				}
			}
			if ( ! self::is_own_url( $next ) ) {
				return array(
					'response' => $response,
					'url'      => $at,
					'first'    => $first,
					'left'     => $next,
				);
			}
			if ( $hop >= self::MAX_REDIRECTS ) {
				return array(
					// In the words of WordPress's own client, which the check reads as a redirect loop.
					'response' => new WP_Error( 'http_request_failed', 'Too many redirects.' ),
					'url'      => $at,
					'first'    => $first,
					'left'     => '',
				);
			}
			$at = $next;
		}
	}

	/**
	 * Whether a page is WooCommerce's coming soon page: its mark in the head, or
	 * its block. With a classic theme and only the store pages closed, WooCommerce
	 * prints the theme's head before it adds the mark, so only the block is there.
	 * Pure.
	 *
	 * @param string $body Page HTML.
	 * @return bool
	 */
	public static function shows_coming_soon( $body ) {
		// The class in a real start tag: the block editor's Code block escapes < but not quotes, so a
		// post that shows the block's markup keeps class="..." without a tag around it.
		return false !== strpos( $body, "name='woo-coming-soon-page'" ) || false !== strpos( $body, 'name="woo-coming-soon-page"' )
			|| 1 === preg_match( '/<[a-z][a-z0-9-]*\s[^<>]*?\bclass=(["\'])[^"\'<>]*?\bwp-block-woocommerce-coming-soon\b/i', $body );
	}

	/**
	 * How many characters of text a visitor can read on a page: its body without
	 * scripts, styles, icons, drop-down lists, comments and tags. Pure.
	 *
	 * @param string $html Page HTML.
	 * @return int|null Null when the page could not be read.
	 */
	public static function text_length( $html ) {
		$html = (string) $html;
		if ( preg_match( '/<body[\s>]/i', $html, $at, PREG_OFFSET_CAPTURE ) ) {
			$html = substr( $html, $at[0][1] );
		}
		// Possessive, so a large inline script or font does not run into PCRE's backtracking limit.
		$html = preg_replace( array( '#<(script|style|noscript|template|svg|select)\b[^>]*+>(?:[^<]++|<(?!/\1\s*>))*+</\1\s*>#i', '#<!--(?:[^-]++|-(?!->))*+-->#' ), ' ', $html );
		if ( null === $html ) {
			return null;
		}
		$text = preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' ) );

		return null === $text ? null : (int) mb_strlen( trim( $text ), 'UTF-8' );
	}

	/**
	 * Whether a page shows WordPress's password form instead of its content
	 * because the post behind it has a password.
	 *
	 * @param string $url  Page address.
	 * @param string $body Page HTML.
	 * @return bool
	 */
	private static function asks_password( $url, $body ) {
		if ( false === strpos( $body, 'post-password-form' ) ) {
			return false;
		}
		$post = url_to_postid( $url );

		return $post > 0 && '' !== (string) get_post_field( 'post_password', $post );
	}

	/**
	 * Whether two addresses lead to the same page: the same host, port, path
	 * and query, whatever the scheme, a final slash or the order of the query.
	 * Pure.
	 *
	 * @param string $a Address.
	 * @param string $b Address.
	 * @return bool
	 */
	public static function same_address( $a, $b ) {
		$key = function ( $url ) {
			$parts = wp_parse_url( (string) $url );
			if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
				return '';
			}
			$query = array();
			if ( isset( $parts['query'] ) ) {
				parse_str( $parts['query'], $query );
			}
			unset( $query['hsmon_check'] );
			ksort( $query );
			$port = isset( $parts['port'] ) && ! in_array( (int) $parts['port'], array( 80, 443 ), true ) ? (int) $parts['port'] : 0;
			$path = strtolower( untrailingslashit( rawurldecode( isset( $parts['path'] ) ? $parts['path'] : '' ) ) );

			return strtolower( $parts['host'] ) . ':' . $port . $path . '?' . http_build_query( $query );
		};

		return '' !== $key( $a ) && $key( $a ) === $key( $b );
	}

	/**
	 * The finding for a page that sent the check on to another address. A
	 * WooCommerce checkout does that while the cart is empty, and the check
	 * never has a cart.
	 *
	 * @param string $url    Page address.
	 * @param string $landed Where the check ended up.
	 * @return array
	 */
	private static function redirected_finding( $url, $landed ) {
		$where = self::display_address( $landed );

		if ( function_exists( 'wc_get_checkout_url' ) && class_exists( 'HSMON_WooCommerce' ) && self::same_address( $url, wc_get_checkout_url() ) && self::same_address( $landed, HSMON_WooCommerce::cart_url() ) ) {
			/* translators: %s: address of the cart page, such as /cart/. */
			$summary = sprintf( __( 'WooCommerce sends visitors with an empty cart from the checkout to the cart page (%s). The check has no cart, so the checkout itself could not be checked.', 'hera-site-monitor' ), $where );
		} else {
			/* translators: %s: the address the page sent the check on to, such as /new-page/. */
			$summary = sprintf( __( 'The page sent the check on to %s, so this page itself could not be checked. If the page has moved, put its new address on the list instead.', 'hera-site-monitor' ), $where );
		}

		return self::finding( 'redirected', 'notice', $summary, true, $where );
	}

	/**
	 * What is wrong with a page answer. Pure: no request, no storage.
	 *
	 * @param string            $url      Page address.
	 * @param int               $code     HTTP status, 0 when the request failed.
	 * @param array|\ArrayAccess $headers Response headers.
	 * @param string            $body     Response body.
	 * @param string            $error    Transport error message, empty when there was an answer.
	 * @param array|null        $baseline {size, styles, text?} at the last good check.
	 * @param array|null        $maintenance The maintenance mode in force (HSMON_Maintenance::current()), or {mode: coming_soon, store_only: bool} for WooCommerce's coming soon page while only its store pages are closed, or null.
	 * @return array[] Findings: kind, severity, summary, and unchecked when the page could not be checked.
	 */
	public static function analyze_response( $url, $code, $headers, $body, $error = '', $baseline = null, $maintenance = null ) {
		$findings = array();

		if ( '' !== $error ) {
			if ( false !== stripos( $error, 'redirect' ) ) {
				return array( self::finding( 'redirect_loop', 'critical', __( 'The page redirects in a loop and never loads.', 'hera-site-monitor' ) ) );
			}
			/* translators: %s: the error the site's own request ran into. */
			return array( self::finding( 'unreachable', 'notice', sprintf( __( 'The site could not load this page to check it: %s', 'hera-site-monitor' ), $error ), true ) );
		}

		if ( 403 === $code && ( false !== stripos( $body, 'challenge-platform' ) || false !== stripos( $body, 'cf-chl' ) || false !== stripos( $body, '<title>Just a moment' ) ) ) {
			return array( self::finding( 'challenge', 'notice', __( 'Cloudflare answered with its browser check instead of the page, so the page could not be checked.', 'hera-site-monitor' ), true ) );
		}

		if ( 401 === $code || 403 === $code || 429 === $code ) {
			/* translators: %d: HTTP status code. */
			return array( self::finding( 'blocked', 'notice', sprintf( __( 'The page refused the check (HTTP %d). A firewall, a security plugin or password protection may stop the site from loading its own pages.', 'hera-site-monitor' ), $code ), true ) );
		}

		// WordPress's own error pages answer 500 with <body id="error-page">: a page that only quotes their words is not broken.
		$error_page = $code >= 500 || false !== strpos( $body, 'id="error-page"' );

		if ( $error_page && false !== strpos( $body, 'There has been a critical error on this website' ) ) {
			return array( self::finding( 'critical_error', 'critical', __( 'The page shows WordPress\'s "There has been a critical error on this website" message.', 'hera-site-monitor' ) ) );
		}

		if ( $error_page && false !== strpos( $body, 'Error establishing a database connection' ) ) {
			return array( self::finding( 'db_error', 'critical', __( 'The page shows "Error establishing a database connection".', 'hera-site-monitor' ) ) );
		}

		if ( 503 === $code && false !== strpos( $body, 'Briefly unavailable for scheduled maintenance' ) ) {
			return array( self::finding( 'maintenance', 'warning', __( 'The page shows WordPress\'s maintenance message, "Briefly unavailable for scheduled maintenance". If no update is running, an update may have stopped half way.', 'hera-site-monitor' ) ) );
		}

		// A maintenance or coming soon mode turned on in WordPress or a plugin answers 503 on purpose; WooCommerce's coming soon page answers 200.
		if ( is_array( $maintenance ) && ( 503 === $code || self::shows_coming_soon( $body ) ) ) {
			if ( ! empty( $maintenance['store_only'] ) ) {
				$summary = __( 'The store is in coming soon mode, so visitors see its coming soon page and the page itself could not be checked.', 'hera-site-monitor' );
			} elseif ( isset( $maintenance['mode'] ) && 'coming_soon' === $maintenance['mode'] ) {
				$summary = __( 'The site is in coming soon mode, so visitors see its coming soon page and the page itself could not be checked.', 'hera-site-monitor' );
			} else {
				$summary = __( 'The site is in maintenance mode, so visitors see its maintenance page and the page itself could not be checked.', 'hera-site-monitor' );
			}

			return array( self::finding( 'maintenance_mode', 'notice', $summary, true ) );
		}

		if ( $code >= 500 ) {
			/* translators: %d: HTTP status code. */
			return array( self::finding( 'server_error', 'critical', sprintf( __( 'The page answers with a server error (HTTP %d).', 'hera-site-monitor' ), $code ) ) );
		}

		if ( 404 === $code || 410 === $code ) {
			/* translators: %d: HTTP status code. */
			return array( self::finding( 'not_found', 'warning', sprintf( __( 'The page answers "not found" (HTTP %d).', 'hera-site-monitor' ), $code ) ) );
		}

		// Any other answer, such as 406 or 451 from a security rule, says nothing about the page.
		if ( 200 !== $code ) {
			/* translators: %d: HTTP status code. */
			return array( self::finding( 'unexpected', 'notice', sprintf( __( 'The page answered with HTTP %d instead of the page, so it could not be checked. A firewall or a security plugin may have refused the check.', 'hera-site-monitor' ), $code ), true ) );
		}

		if ( '' === trim( $body ) || ( '' === trim( wp_strip_all_tags( $body ) ) && ! preg_match( '/<(img|svg|video|iframe|canvas)\b/i', $body ) ) ) {
			return array( self::finding( 'blank', 'critical', __( 'The page is blank.', 'hera-site-monitor' ) ) );
		}

		if ( preg_match( '/(?:<b>)?(Fatal error|Parse error|Warning|Notice|Deprecated)(?:<\/b>)?:\s.{1,500}? in (?:<b>)?\S+(?:<\/b>)? on line (?:<b>)?\d+/s', $body, $match ) ) {
			/* translators: %s: PHP message kind, such as Warning. */
			$findings[] = self::finding( 'php_messages', 'warning', sprintf( __( 'PHP messages ("%s") are printed into the page, where visitors can see them.', 'hera-site-monitor' ), $match[1] ) );
		}

		if ( 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) ) {
			$insecure = self::insecure_active_urls( $body );
			if ( $insecure ) {
				$findings[] = self::finding(
					'mixed_content',
					'warning',
					/* translators: 1: number of files, 2: one of their addresses. */
					sprintf( _n( '%1$d file is loaded over insecure http:// on this https page, and browsers block it: %2$s', '%1$d files are loaded over insecure http:// on this https page, and browsers block them, for example %2$s', count( $insecure ), 'hera-site-monitor' ), count( $insecure ), $insecure[0] )
				);
			}
		}

		// While a maintenance or coming soon mode is on, a page may show visitors that mode's page at 200,
		// such as Elementor's coming soon template, which says nothing about the page itself.
		if ( is_array( $baseline ) && ! is_array( $maintenance ) ) {
			$size   = strlen( $body );
			$styles = count( self::extract_assets( $body, $url, 'css', true ) );
			// The theme's header, footer, scripts and styles can make most of a page's HTML, so the
			// text a visitor reads shows a lost part of the page where the size of the HTML does not.
			$text = isset( $baseline['text'] ) && $baseline['text'] >= 1000 ? self::text_length( $body ) : null;
			if ( $baseline['styles'] > 0 && 0 === $styles ) {
				/* translators: %d: number of stylesheets at the last good check. */
				$findings[] = self::finding( 'unstyled', 'critical', sprintf( __( 'The page no longer loads any stylesheet, so it shows without its design. At the last good check it loaded %d.', 'hera-site-monitor' ), $baseline['styles'] ) );
			} elseif ( null !== $text && $text < $baseline['text'] / 4 ) {
				$findings[] = self::finding(
					'shrunk',
					'warning',
					/* translators: 1: characters of text on the page now, 2: characters of text at the last good check. */
					sprintf( __( 'The page shows much less text than at the last good check (%1$s characters instead of %2$s). Part of it may be missing.', 'hera-site-monitor' ), number_format_i18n( $text ), number_format_i18n( $baseline['text'] ) )
				);
			} elseif ( $baseline['size'] > 5000 && $size < $baseline['size'] / 4 ) {
				$findings[] = self::finding(
					'shrunk',
					'warning',
					/* translators: 1: page size now, 2: page size at the last good check, both in characters. */
					sprintf( __( 'The page is much smaller than at the last good check (%1$s characters instead of %2$s). Part of it may be missing.', 'hera-site-monitor' ), number_format_i18n( $size ), number_format_i18n( $baseline['size'] ) )
				);
			}
		}

		return $findings;
	}

	/**
	 * The stylesheets and scripts a page loads from its own site.
	 *
	 * @param string      $html      Page HTML.
	 * @param string      $page_url  Page address, for relative addresses.
	 * @param string|null $only      css or js to keep one kind.
	 * @param bool        $any_host  Whether files on other hosts count too.
	 * @return array<int, array{kind: string, url: string}>
	 */
	public static function extract_assets( $html, $page_url, $only = null, $any_host = false ) {
		$assets = array();

		if ( 'js' !== $only && preg_match_all( '/<link\b[^>]*>/i', $html, $tags ) ) {
			foreach ( $tags[0] as $tag ) {
				if ( preg_match( '/\brel=["\']?stylesheet\b/i', $tag ) && preg_match( '/\bhref=(["\'])(.*?)\1/i', $tag, $href ) ) {
					$assets[] = array(
						'kind' => 'css',
						'url'  => $href[2],
					);
				}
			}
		}

		if ( 'css' !== $only && preg_match_all( '/<script\b[^>]*\bsrc=(["\'])(.*?)\1[^>]*>/i', $html, $tags ) ) {
			foreach ( $tags[2] as $src ) {
				$assets[] = array(
					'kind' => 'js',
					'url'  => $src,
				);
			}
		}

		$found = array();
		foreach ( $assets as $asset ) {
			$url = html_entity_decode( $asset['url'], ENT_QUOTES );
			if ( '//' === substr( $url, 0, 2 ) ) {
				$url = wp_parse_url( $page_url, PHP_URL_SCHEME ) . ':' . $url;
			} elseif ( '/' === substr( $url, 0, 1 ) ) {
				$url = home_url( $url );
			}
			if ( ! preg_match( '#^https?://#i', $url ) || ( ! $any_host && ! self::is_own_url( $url ) ) ) {
				continue;
			}
			$found[ $asset['kind'] . '|' . $url ] = array(
				'kind' => $asset['kind'],
				'url'  => $url,
			);
		}

		return array_values( $found );
	}

	/**
	 * What is wrong with a stylesheet or script answer. Pure.
	 *
	 * @param string $kind    css or js.
	 * @param string $url     File address.
	 * @param int    $code    HTTP status.
	 * @param string $type    Content-Type header, may be empty.
	 * @param bool   $nosniff Whether X-Content-Type-Options: nosniff was sent.
	 * @return array|null Finding, or null when the file is fine.
	 */
	public static function classify_asset( $kind, $url, $code, $type, $nosniff ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$type = strtolower( trim( (string) strtok( (string) $type, ';' ) ) );

		// The site refused its own request for the file, or was too busy for it (a firewall, HEAD blocked, a rate limit): that says nothing about the file.
		if ( in_array( $code, array( 401, 403, 429, 503 ), true ) ) {
			return null;
		}

		if ( $code >= 400 ) {
			if ( 'css' === $kind ) {
				/* translators: 1: HTTP status code, 2: file path. */
				return self::finding( 'css_missing', 'critical', sprintf( __( 'A stylesheet the page needs cannot be loaded (HTTP %1$d): %2$s. The page may show without its design.', 'hera-site-monitor' ), $code, $path ), false, $path );
			}
			/* translators: 1: HTTP status code, 2: file path. */
			return self::finding( 'js_missing', 'warning', sprintf( __( 'A script the page needs cannot be loaded (HTTP %1$d): %2$s. Menus, sliders or forms may stop working.', 'hera-site-monitor' ), $code, $path ), false, $path );
		}

		if ( $code < 200 || $code >= 300 || '' === $type ) {
			return null;
		}

		if ( 'css' === $kind && 'text/css' !== $type ) {
			/* translators: 1: the file type the server sent, 2: file path. */
			return self::finding( 'css_blocked', 'critical', sprintf( __( 'A stylesheet is sent as "%1$s" instead of "text/css", so browsers refuse it: %2$s.', 'hera-site-monitor' ), $type, $path ), false, $path );
		}

		if ( 'js' === $kind && $nosniff && ! preg_match( '#(java|ecma)script#', $type ) ) {
			/* translators: 1: the file type the server sent, 2: file path. */
			return self::finding( 'js_blocked', 'warning', sprintf( __( 'A script is sent as "%1$s" with "nosniff", so browsers refuse it: %2$s.', 'hera-site-monitor' ), $type, $path ), false, $path );
		}

		return null;
	}

	/**
	 * Request a stylesheet or script and classify the answer. A failed request says nothing.
	 *
	 * @param array{kind: string, url: string} $asset File.
	 * @return array|null
	 */
	private static function check_asset( array $asset ) {
		$request = self::request_own( 'HEAD', $asset['url'], self::request_args( 5 ) );
		if ( ! is_wp_error( $request['response'] ) && in_array( (int) wp_remote_retrieve_response_code( $request['response'] ), array( 405, 501 ), true ) ) {
			$request = self::request_own( 'GET', $asset['url'], self::request_args( 5 ) + array( 'limit_response_size' => 1024 ) );
		}
		$response = $request['response'];
		// A file that moved to another site is not this site's to judge.
		if ( is_wp_error( $response ) || '' !== $request['left'] ) {
			return null;
		}

		return self::classify_asset(
			$asset['kind'],
			$asset['url'],
			(int) wp_remote_retrieve_response_code( $response ),
			(string) wp_remote_retrieve_header( $response, 'content-type' ),
			'nosniff' === strtolower( trim( (string) wp_remote_retrieve_header( $response, 'x-content-type-options' ) ) )
		);
	}

	/**
	 * Script, stylesheet and frame addresses that use http:// in the page.
	 *
	 * @param string $html Page HTML.
	 * @return string[]
	 */
	private static function insecure_active_urls( $html ) {
		$urls = array();
		if ( preg_match_all( '/<(script|iframe)\b[^>]*\bsrc=(["\'])(http:\/\/[^"\']+)\2/i', $html, $m ) ) {
			$urls = array_merge( $urls, $m[3] );
		}
		foreach ( self::extract_assets( $html, home_url(), 'css', true ) as $asset ) {
			if ( 0 === stripos( $asset['url'], 'http://' ) ) {
				$urls[] = $asset['url'];
			}
		}

		return array_values( array_unique( $urls ) );
	}

	/**
	 * Store a page's findings as events and close the ones that went away.
	 *
	 * @param string          $url      Page address.
	 * @param array|\WP_Error $response The page answer.
	 * @param array[]         $findings Findings.
	 * @param int|null        $code     The page's status code, when not that of the answer.
	 * @param string          $checked  Where the page was checked, when the home page sent the check on to another page of the site.
	 * @return array{state: string, severity: string, code: int, findings: string[], kinds: string[], found: array[]}
	 */
	private static function record( $url, $response, array $findings, $code = null, $checked = '' ) {
		$source       = self::source( $url );
		$fingerprints = array();
		$path         = (string) wp_parse_url( $url, PHP_URL_PATH );

		foreach ( $findings as $finding ) {
			$identity       = 'page|' . $url . '|' . $finding['kind'] . '|' . $finding['subject'];
			$fingerprints[] = HSMON_Events::fingerprint( 'page_check', $identity );
			HSMON_Events::record(
				array(
					'type'     => 'page_check',
					'severity' => $finding['severity'],
					'summary'  => $finding['summary'],
					'identity' => $identity,
					'source'   => $source,
					'details'  => array_merge(
						array(
							'kind' => $finding['kind'],
							'url'  => $url,
							'path' => '' === $path ? '/' : $path,
						),
						'' === $checked ? array() : array( 'landing' => self::display_address( $checked ) )
					),
				)
			);
		}

		// A page that could not be loaded says nothing about its other problems.
		if ( ! self::is_unchecked( $findings ) ) {
			HSMON_Events::resolve_missing( 'page_check', $source, $fingerprints );
		}

		if ( self::is_unchecked( $findings ) ) {
			$state = 'unchecked';
		} else {
			$state = empty( $findings ) ? 'ok' : 'problem';
		}

		$severity = '';
		foreach ( HSMON_Events::SEVERITIES as $level ) {
			if ( in_array( $level, wp_list_pluck( $findings, 'severity' ), true ) ) {
				$severity = $level;
				break;
			}
		}

		return array(
			'state'    => $state,
			'severity' => $severity,
			'code'     => null !== $code ? (int) $code : ( is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response ) ),
			'findings' => wp_list_pluck( $findings, 'summary' ),
			'kinds'    => array_values( array_unique( wp_list_pluck( $findings, 'kind' ) ) ),
			'found'    => array_map(
				function ( $finding ) {
					return array(
						'kind'    => $finding['kind'],
						'subject' => $finding['subject'],
					);
				},
				$findings
			),
		);
	}

	/**
	 * The event source of a page: page:<path>.
	 *
	 * @param string $url Page address.
	 * @return string
	 */
	public static function source( $url ) {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );

		return 'page:' . ( '' === $path ? '/' : $path ) . ( '' === $query ? '' : '?' . $query );
	}

	/**
	 * Arguments of every request the checks send: logged out, uncached, to this site only.
	 *
	 * @param int $timeout Seconds.
	 * @return array
	 */
	private static function request_args( $timeout ) {
		return array(
			'timeout'     => $timeout,
			// request_own() follows redirects itself, and only on this site.
			'redirection' => 0,
			'user-agent'  => 'Hera Site Monitor/' . HSMON_VERSION . '; ' . home_url( '/' ),
			'cookies'     => array(),
			'headers'     => array( 'Cache-Control' => 'no-cache' ),
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter for requests a site sends to itself, as Site Health uses it.
			'sslverify'   => apply_filters( 'https_local_ssl_verify', false ),
		);
	}

	/**
	 * A finding.
	 *
	 * @param string $kind      Short key.
	 * @param string $severity  One of HSMON_Events::SEVERITIES.
	 * @param string $summary   Plain-language text.
	 * @param bool   $unchecked Whether the page could not be checked at all.
	 * @param string $subject   What the finding is about inside the page, such as a file path.
	 * @return array
	 */
	private static function finding( $kind, $severity, $summary, $unchecked = false, $subject = '' ) {
		return array(
			'kind'      => $kind,
			'severity'  => $severity,
			'summary'   => $summary,
			'unchecked' => $unchecked,
			'subject'   => $subject,
		);
	}

	/**
	 * Whether the findings say the page could not be checked.
	 *
	 * @param array[] $findings Findings.
	 * @return bool
	 */
	private static function is_unchecked( array $findings ) {
		return in_array( true, wp_list_pluck( $findings, 'unchecked' ), true );
	}

	/**
	 * Whether any finding is critical.
	 *
	 * @param array[] $findings Findings.
	 * @return bool
	 */
	private static function has_critical( array $findings ) {
		return in_array( 'critical', wp_list_pluck( $findings, 'severity' ), true );
	}

	/**
	 * A page's size and stylesheet count at its last good check.
	 *
	 * @param string $url Page address.
	 * @return array{size: int, styles: int, text?: int}|null
	 */
	private static function baseline( $url ) {
		$all = (array) get_option( self::BASELINE_OPTION, array() );

		return isset( $all[ md5( $url ) ] ) && is_array( $all[ md5( $url ) ] ) ? $all[ md5( $url ) ] : null;
	}

	/**
	 * Forget a page's size and stylesheet count, so the next good check takes the
	 * page as it is then: the owner said a smaller page, or one without its own
	 * stylesheets, is how it should be now.
	 *
	 * @param string $url Page address.
	 */
	public static function forget_baseline( $url ) {
		$all = (array) get_option( self::BASELINE_OPTION, array() );
		unset( $all[ md5( (string) $url ) ] );
		update_option( self::BASELINE_OPTION, $all, false );
	}

	/**
	 * Remember a page's size, stylesheet count and text after a good check.
	 *
	 * @param string   $url    Page address.
	 * @param int      $size   Characters of HTML.
	 * @param int      $styles Stylesheets.
	 * @param int|null $text   Characters of text a visitor reads, null when unknown.
	 */
	private static function save_baseline( $url, $size, $styles, $text ) {
		$all                = (array) get_option( self::BASELINE_OPTION, array() );
		$all[ md5( $url ) ] = array(
			'size'   => (int) $size,
			'styles' => (int) $styles,
		);
		if ( null !== $text ) {
			$all[ md5( $url ) ]['text'] = (int) $text;
		}

		update_option( self::BASELINE_OPTION, array_slice( $all, -50, null, true ), false );
	}
}
