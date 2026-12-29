<?php
/**
 * Daily counts of the work done and of what went wrong, kept for two weeks,
 * so the overview can say "this week" and compare with the week before.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Adds to and reads the daily counts in the hsmon_stats option.
 */
class HSMON_Stats {

	/**
	 * Option holding the counts: UTC date (Y-m-d) => name => count.
	 */
	const OPTION = 'hsmon_stats';

	/**
	 * Days kept, today included.
	 */
	const DAYS = 15;

	/**
	 * Hook into the moments worth counting that no other class sees.
	 */
	public static function init() {
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'mail_sent' ) );
	}

	/**
	 * Count one email WordPress handed to its mailer without an error.
	 */
	public static function mail_sent() {
		self::add( 'mail_sent' );
	}

	/**
	 * Add to the count of a name on the day something happened, today by default.
	 *
	 * @param string   $name  Such as php_fatal, checks, check_problems, mail_sent, mail_failed.
	 * @param int      $count How much to add.
	 * @param int|null $time  Unix time it happened, such as an error the must-use file kept days before the plugin
	 *                        could record it. Default now.
	 */
	public static function add( $name, $count = 1, $time = null ) {
		$count  = (int) $count;
		$time   = null === $time ? time() : min( (int) $time, time() );
		$oldest = gmdate( 'Y-m-d', time() - ( self::DAYS - 1 ) * DAY_IN_SECONDS );
		$day    = gmdate( 'Y-m-d', $time );
		if ( $count <= 0 || $day < $oldest ) {
			return;
		}

		// A long request, such as the hourly page check, would otherwise write back its own early
		// copy and lose what its loopback requests counted meanwhile.
		wp_cache_delete( self::OPTION, 'options' );
		$stats = self::all();
		$name  = sanitize_key( $name );

		$stats[ $day ][ $name ] = ( isset( $stats[ $day ][ $name ] ) ? (int) $stats[ $day ][ $name ] : 0 ) + $count;

		$stats = array_filter(
			$stats,
			function ( $day ) use ( $oldest ) {
				return $day >= $oldest;
			},
			ARRAY_FILTER_USE_KEY
		);
		ksort( $stats );
		update_option( self::OPTION, $stats, false );
	}

	/**
	 * The count of each day, oldest first, ending today.
	 *
	 * @param string|string[] $names One name, or several added together.
	 * @param int             $days  How many days, today included.
	 * @return int[]
	 */
	public static function series( $names, $days = 7 ) {
		$stats  = self::all();
		$series = array();

		for ( $back = (int) $days - 1; $back >= 0; $back-- ) {
			$day   = gmdate( 'Y-m-d', time() - $back * DAY_IN_SECONDS );
			$total = 0;
			foreach ( (array) $names as $name ) {
				$total += isset( $stats[ $day ][ $name ] ) ? (int) $stats[ $day ][ $name ] : 0;
			}
			$series[] = $total;
		}

		return $series;
	}

	/**
	 * The total of the last seven days, or of the seven days before them.
	 *
	 * @param string|string[] $names      One name, or several added together.
	 * @param bool            $week_before Whether to count the seven days before the last seven.
	 * @return int
	 */
	public static function week( $names, $week_before = false ) {
		$series = self::series( $names, 14 );

		return array_sum( $week_before ? array_slice( $series, 0, 7 ) : array_slice( $series, 7 ) );
	}

	/**
	 * Every stored day.
	 *
	 * @return array<string, array<string, int>>
	 */
	private static function all() {
		$stats = get_option( self::OPTION, array() );

		return is_array( $stats ) ? $stats : array();
	}
}
