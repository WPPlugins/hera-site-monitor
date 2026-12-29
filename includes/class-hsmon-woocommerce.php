<?php
/**
 * Store signals for WooCommerce shops: a spike of failed orders, orders that
 * stop coming in, and a cart page that lost its cart. Loaded only when
 * WooCommerce is active. It reads orders and never places one.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce checks, run with the hourly page checks.
 */
class HSMON_WooCommerce {

	/**
	 * When orders failed, as Unix times, for the last eight days.
	 */
	const FAILED_OPTION = 'hsmon_wc_failed';

	/**
	 * Failed orders in an hour that can count as a spike.
	 */
	const SPIKE_MIN = 3;

	/**
	 * How many times the usual hourly rate makes a spike.
	 */
	const SPIKE_RATIO = 3;

	/**
	 * Hours without an order that are compared with the same hours before.
	 */
	const QUIET_HOURS = 3;

	/**
	 * Days of the same hours the quiet check compares with.
	 */
	const QUIET_DAYS = 14;

	/**
	 * Orders the store usually gets in those hours before silence counts.
	 */
	const QUIET_MIN_EXPECTED = 5;

	/**
	 * Hook into WooCommerce and the hourly checks.
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_failed', array( __CLASS__, 'order_failed' ) );
		add_action( HSMON_Page_Check::CRON_HOOK, array( __CLASS__, 'evaluate' ), 20 );
	}

	/**
	 * Note when an order failed. Only the time is kept.
	 */
	public static function order_failed() {
		$times   = (array) get_option( self::FAILED_OPTION, array() );
		$times[] = time();
		$oldest  = time() - 8 * DAY_IN_SECONDS;

		$times = array_values(
			array_filter(
				array_map( 'intval', $times ),
				function ( $time ) use ( $oldest ) {
					return $time >= $oldest;
				}
			)
		);

		update_option( self::FAILED_OPTION, array_slice( $times, -5000 ), false );
	}

	/**
	 * Look at the failed orders and the order flow, record what is wrong and
	 * mark as fixed what is not wrong any more.
	 *
	 * @return array[] The findings.
	 */
	public static function evaluate() {
		$now      = time();
		$findings = array();

		$spike = self::spike_finding( (array) get_option( self::FAILED_OPTION, array() ), $now );
		if ( $spike ) {
			$findings[] = $spike;
		}

		$previous = array();
		for ( $day = 1; $day <= self::QUIET_DAYS; $day++ ) {
			$end        = $now - $day * DAY_IN_SECONDS;
			$previous[] = self::count_orders( $end - self::QUIET_HOURS * HOUR_IN_SECONDS, $end );
		}
		$quiet = self::quiet_finding( self::count_orders( $now - self::QUIET_HOURS * HOUR_IN_SECONDS, $now ), $previous );
		if ( $quiet ) {
			$findings[] = $quiet;
		}

		$fingerprints = array();
		foreach ( $findings as $finding ) {
			$identity       = 'store|' . $finding['kind'];
			$fingerprints[] = HSMON_Events::fingerprint( 'store', $identity );
			HSMON_Events::record(
				array(
					'type'     => 'store',
					'severity' => $finding['severity'],
					'summary'  => $finding['summary'],
					'identity' => $identity,
					'source'   => 'store',
					'details'  => array(
						'kind'   => $finding['kind'],
						'count'  => (int) $finding['count'],
						'usual'  => round( (float) $finding['usual'], 1 ),
						'window' => (int) $finding['window'],
					),
				)
			);
		}
		HSMON_Events::resolve_missing( 'store', 'store', $fingerprints );

		return $findings;
	}

	/**
	 * A spike of failed orders in the last hour, compared with the hourly rate of the seven days before. Pure.
	 *
	 * @param int[] $times When orders failed.
	 * @param int   $now   Now.
	 * @return array|null Finding.
	 */
	public static function spike_finding( array $times, $now ) {
		$last_hour = 0;
		$before    = 0;
		foreach ( $times as $time ) {
			$time = (int) $time;
			if ( $time > $now - HOUR_IN_SECONDS && $time <= $now ) {
				++$last_hour;
			} elseif ( $time > $now - 8 * DAY_IN_SECONDS && $time <= $now - DAY_IN_SECONDS ) {
				++$before;
			}
		}

		$usual = $before / ( 7 * 24 );
		if ( $last_hour < self::SPIKE_MIN || $last_hour < self::SPIKE_RATIO * $usual ) {
			return null;
		}

		return array(
			'kind'     => 'failed_orders',
			'count'    => $last_hour,
			'usual'    => $usual,
			'window'   => 60,
			'severity' => 'critical',
			'summary'  => sprintf(
				/* translators: 1: number of failed orders, 2: the usual number per hour. */
				_n( '%1$s order failed in the last hour, against about %2$s an hour usually. A payment method may have stopped working, or someone may be testing stolen cards on your checkout.', '%1$s orders failed in the last hour, against about %2$s an hour usually. A payment method may have stopped working, or someone may be testing stolen cards on your checkout.', $last_hour, 'hera-site-monitor' ),
				number_format_i18n( $last_hour ),
				self::rate( $usual )
			),
		);
	}

	/**
	 * No orders in the last hours while the same hours of the days before had
	 * enough of them that silence is unusual. Pure.
	 *
	 * @param int   $current  Orders in the last hours.
	 * @param int[] $previous Orders in the same hours of each day before.
	 * @return array|null Finding.
	 */
	public static function quiet_finding( $current, array $previous ) {
		if ( (int) $current > 0 || count( $previous ) < 7 ) {
			return null;
		}

		$expected = array_sum( $previous ) / count( $previous );
		$busy     = count(
			array_filter(
				$previous,
				function ( $count ) {
					return $count > 0;
				}
			)
		);

		if ( $expected < self::QUIET_MIN_EXPECTED || $busy < count( $previous ) * 0.7 ) {
			return null;
		}

		return array(
			'kind'     => 'no_orders',
			'count'    => 0,
			'usual'    => $expected,
			'window'   => self::QUIET_HOURS * 60,
			'severity' => 'warning',
			'summary'  => sprintf(
				/* translators: 1: number of hours, 2: the usual number of orders in those hours. */
				__( 'No order came in during the last %1$d hours, while these hours usually bring about %2$s. Check that the checkout and the payment methods work.', 'hera-site-monitor' ),
				self::QUIET_HOURS,
				self::rate( $expected )
			),
		);
	}

	/**
	 * Orders created between two times that were paid or are waiting for payment by a manual method.
	 *
	 * @param int $start Unix time.
	 * @param int $end   Unix time.
	 * @return int
	 */
	public static function count_orders( $start, $end ) {
		$result = wc_get_orders(
			array(
				'type'         => 'shop_order',
				'status'       => array_merge( wc_get_is_paid_statuses(), array( 'on-hold' ) ),
				'date_created' => (int) $start . '...' . (int) $end,
				'limit'        => 1,
				'paginate'     => true,
				'return'       => 'ids',
			)
		);

		return is_object( $result ) && isset( $result->total ) ? (int) $result->total : 0;
	}

	/**
	 * A rate for a sentence: one decimal when it has one, none when it is whole, as in "2" or "2.5".
	 *
	 * @param float $value Rate.
	 * @return string
	 */
	private static function rate( $value ) {
		$value = round( (float) $value, 1 );

		return number_format_i18n( $value, floor( $value ) === $value ? 0 : 1 );
	}

	/**
	 * The cart page's address, if the store has one.
	 *
	 * @return string
	 */
	public static function cart_url() {
		$id  = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'cart' ) : 0;
		$url = $id > 0 && 'publish' === get_post_status( $id ) ? get_permalink( $id ) : '';

		return is_string( $url ) ? $url : '';
	}

	/**
	 * Whether a cart page still shows WooCommerce's cart, with or without
	 * products, unless the store is in "coming soon" mode. Pure.
	 *
	 * @param string $body Page HTML.
	 * @return array|null Finding.
	 */
	public static function cart_finding( $body ) {
		// A store kept in WooCommerce's "coming soon" mode hides its pages on purpose.
		if ( false !== strpos( (string) $body, 'woocommerce-coming-soon' ) ) {
			return null;
		}

		// Markers of the cart itself, each a whole class of a real start tag outside scripts, styles, templates
		// and comments: a theme's CSS names the same classes, as Storefront's .wc-block-cart__submit-container
		// on every page, and the Cart Link block prints wc-block-cart-link on every page. The body class
		// woocommerce-cart is no proof: it stays when the cart is gone.
		$markup = preg_replace( '#<(script|style|template)\b[^>]*>.*?</\1>|<!--.*?-->#is', '', (string) $body );
		$found  = preg_match( '/<[a-z][a-z0-9-]*\s[^<>]*?\bclass=(["\'])[^"\'<>]*?(?<![\w-])(?:wp-block-woocommerce-cart|woocommerce-cart-form|wc-block-cart|cart-empty|wc-empty-cart-message)(?![\w-])/i', null === $markup ? (string) $body : $markup );
		// False is a page too large for the pattern to read, which says nothing about the cart.
		if ( 0 !== $found ) {
			return null;
		}

		return array(
			'kind'     => 'cart_missing',
			'severity' => 'warning',
			'summary'  => __( 'The cart page no longer shows WooCommerce\'s cart. A theme, page builder or plugin change may have removed it, and customers may not be able to reach the checkout without it.', 'hera-site-monitor' ),
		);
	}
}
