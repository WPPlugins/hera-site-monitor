<?php
/**
 * The event store: one row per distinct problem, with how often it happened.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Records, lists and expires events.
 */
class HSMON_Events {

	/**
	 * Severities, most serious first.
	 */
	const SEVERITIES = array( 'critical', 'warning', 'notice' );

	/**
	 * Longest summary kept, in characters.
	 */
	const SUMMARY_LENGTH = 1000;

	/**
	 * Days back a problem must have been seen to count in the status and the
	 * menu count: the same window Site Health uses.
	 */
	const CURRENT_DAYS = 7;

	/**
	 * Record an event. A repeat of the same problem (same type and identity)
	 * updates its row and adds to its count instead of adding a row, and
	 * reopens it if it had been marked as fixed, noting when it came back.
	 *
	 * @param array $event {
	 *     @type string $type        Short key, such as php_error or page_check.
	 *     @type string $severity    One of self::SEVERITIES; anything else is stored as notice.
	 *     @type string $summary     What happened, in words a site owner can read.
	 *     @type string $identity    What makes two events the same problem. Defaults to the summary.
	 *     @type string $source      Where it came from, such as plugin:example or theme:example.
	 *     @type array  $details     Anything else worth keeping; stored as JSON.
	 *     @type int    $occurrences How many times it happened. Default 1.
	 *     @type int    $seen_at     Unix time it last happened. Default now.
	 * }
	 * @return bool Whether the event was stored.
	 */
	public static function record( array $event ) {
		global $wpdb;

		$type = sanitize_key( isset( $event['type'] ) ? $event['type'] : '' );
		if ( '' === $type ) {
			return false;
		}

		$severity = isset( $event['severity'] ) && in_array( $event['severity'], self::SEVERITIES, true ) ? $event['severity'] : 'notice';
		$summary  = self::limit( self::scrub( isset( $event['summary'] ) ? (string) $event['summary'] : '' ), self::SUMMARY_LENGTH );
		$identity = isset( $event['identity'] ) ? (string) $event['identity'] : $summary;
		$source   = self::limit( isset( $event['source'] ) ? (string) $event['source'] : '', 191 );
		$details  = isset( $event['details'] ) ? (string) wp_json_encode( self::scrub_deep( $event['details'] ) ) : '';
		$count    = max( 1, isset( $event['occurrences'] ) ? (int) $event['occurrences'] : 1 );
		$seen_at  = isset( $event['seen_at'] ) ? (int) $event['seen_at'] : time();
		$seen     = gmdate( 'Y-m-d H:i:s', $seen_at );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$stored = $wpdb->query(
			$wpdb->prepare(
				'INSERT INTO %i (type, severity, fingerprint, source, summary, details, occurrences, first_seen, last_seen)
				VALUES (%s, %s, %s, %s, %s, %s, %d, %s, %s)
				ON DUPLICATE KEY UPDATE severity = %s, source = %s, summary = %s, details = %s,
					occurrences = occurrences + %d, last_seen = GREATEST(last_seen, %s),
					reopened_at = IF(resolved_at IS NULL, reopened_at, %s), resolved_at = NULL',
				HSMON_Install::table_name(),
				$type,
				$severity,
				md5( $type . '|' . $identity ),
				$source,
				$summary,
				$details,
				$count,
				$seen,
				$seen,
				$severity,
				$source,
				$summary,
				$details,
				$count,
				$seen,
				$seen
			)
		);

		if ( false !== $stored && class_exists( 'HSMON_Stats' ) ) {
			// On the day it happened: the must-use file can keep an error for days before the plugin records it.
			if ( 'php_error' === $type && 'critical' === $severity ) {
				HSMON_Stats::add( 'php_fatal', $count, $seen_at );
			} elseif ( 'mail_failed' === $type ) {
				HSMON_Stats::add( 'mail_failed', $count, $seen_at );
			}
		}

		// After Connect, a fatal error is sent in a request of its own right away instead of at the next heartbeat.
		if ( false !== $stored && 'php_error' === $type && 'critical' === $severity && class_exists( 'HSMON_Connection' ) && HSMON_Connection::is_connected() && ! wp_next_scheduled( HSMON_Connection::FLUSH_HOOK ) ) {
			wp_schedule_single_event( time(), HSMON_Connection::FLUSH_HOOK );
		}

		return false !== $stored;
	}

	/**
	 * The most recent events, newest first.
	 *
	 * @param int  $limit            How many rows at most.
	 * @param bool $include_resolved Whether events marked as fixed are listed too.
	 * @return array<int, array<string, mixed>>
	 */
	public static function recent( $limit = 50, $include_resolved = false ) {
		global $wpdb;

		$table = HSMON_Install::table_name();
		$limit = max( 1, (int) $limit );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		if ( $include_resolved ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY last_seen DESC, id DESC LIMIT %d', $table, $limit ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE resolved_at IS NULL ORDER BY last_seen DESC, id DESC LIMIT %d', $table, $limit ), ARRAY_A );
		}
		// phpcs:enable

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The problems of one view of the overview, most serious first.
	 *
	 * A problem the owner chose to ignore stays out of the "attention" view
	 * until it gets worse: until it has happened at least as many times again
	 * as before it was ignored, and at least 10 more times.
	 *
	 * @param string $view   attention (open, not ignored), ignored, or fixed (in the last 7 days).
	 * @param int    $limit  How many rows at most.
	 * @param int    $offset How many rows to skip, for a later page.
	 * @return array<int, array<string, mixed>>
	 */
	public static function listing( $view, $limit = 50, $offset = 0 ) {
		global $wpdb;

		$table  = HSMON_Install::table_name();
		$limit  = max( 1, (int) $limit );
		$offset = max( 0, (int) $offset );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		if ( 'ignored' === $view ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE resolved_at IS NULL AND ignored_at IS NOT NULL AND occurrences < ignored_count + GREATEST(10, ignored_count) ORDER BY ignored_at DESC LIMIT %d OFFSET %d', $table, $limit, $offset ), ARRAY_A );
		} elseif ( 'fixed' === $view ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE resolved_at IS NOT NULL AND resolved_at >= %s ORDER BY resolved_at DESC LIMIT %d OFFSET %d', $table, gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ), $limit, $offset ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE resolved_at IS NULL AND NOT (ignored_at IS NOT NULL AND occurrences < ignored_count + GREATEST(10, ignored_count)) ORDER BY FIELD(severity, 'critical', 'warning', 'notice'), last_seen DESC, id DESC LIMIT %d OFFSET %d", $table, $limit, $offset ), ARRAY_A );
		}
		// phpcs:enable

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * How many problems each view of the overview holds.
	 *
	 * @return array{attention: int, ignored: int, fixed: int}
	 */
	public static function view_counts() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT
					SUM(resolved_at IS NULL AND NOT (ignored_at IS NOT NULL AND occurrences < ignored_count + GREATEST(10, ignored_count))) AS attention,
					SUM(resolved_at IS NULL AND ignored_at IS NOT NULL AND occurrences < ignored_count + GREATEST(10, ignored_count)) AS ignored,
					SUM(resolved_at IS NOT NULL AND resolved_at >= %s) AS fixed
				FROM %i',
				gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ),
				HSMON_Install::table_name()
			),
			ARRAY_A
		);

		return array(
			'attention' => isset( $row['attention'] ) ? (int) $row['attention'] : 0,
			'ignored'   => isset( $row['ignored'] ) ? (int) $row['ignored'] : 0,
			'fixed'     => isset( $row['fixed'] ) ? (int) $row['fixed'] : 0,
		);
	}

	/**
	 * Ignore an open problem until it gets worse.
	 *
	 * @param int $id Event ID.
	 * @return bool Whether an open problem was ignored.
	 */
	public static function ignore( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ignored_at = %s, ignored_count = occurrences WHERE id = %d AND resolved_at IS NULL', HSMON_Install::table_name(), gmdate( 'Y-m-d H:i:s' ), (int) $id ) );

		return (int) $changed > 0;
	}

	/**
	 * Whether the owner ignores a problem and it has not got worse since, the
	 * rule of the views above.
	 *
	 * @param array $event Event row, with occurrences, ignored_at and ignored_count.
	 * @return bool
	 */
	public static function is_ignored( array $event ) {
		if ( empty( $event['ignored_at'] ) ) {
			return false;
		}
		$count = isset( $event['ignored_count'] ) ? (int) $event['ignored_count'] : 0;

		return (int) $event['occurrences'] < $count + max( 10, $count );
	}

	/**
	 * Stop ignoring a problem.
	 *
	 * @param int $id Event ID.
	 * @return bool Whether an ignored problem was changed.
	 */
	public static function unignore( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$changed = $wpdb->query( $wpdb->prepare( 'UPDATE %i SET ignored_at = NULL, ignored_count = NULL WHERE id = %d AND ignored_at IS NOT NULL', HSMON_Install::table_name(), (int) $id ) );

		return (int) $changed > 0;
	}

	/**
	 * One event row.
	 *
	 * @param int $id Event ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', HSMON_Install::table_name(), (int) $id ), ARRAY_A );

		return is_array( $row ) ? $row : null;
	}

	/**
	 * The sources with an open problem of one type seen since a time, ignored
	 * ones only once they got worse, each with its most serious severity.
	 *
	 * @param int    $since Unix time.
	 * @param string $type  Event type.
	 * @return array<string, string> Source => severity.
	 */
	public static function open_sources_since( $since, $type ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT source, severity FROM %i WHERE resolved_at IS NULL AND NOT (ignored_at IS NOT NULL AND occurrences < ignored_count + GREATEST(10, ignored_count)) AND last_seen >= %s AND type = %s', HSMON_Install::table_name(), gmdate( 'Y-m-d H:i:s', (int) $since ), sanitize_key( $type ) ), ARRAY_A );

		$rank    = array_flip( array_reverse( self::SEVERITIES ) );
		$sources = array();
		foreach ( (array) $rows as $row ) {
			$source = (string) $row['source'];
			if ( ! isset( $sources[ $source ] ) || ( isset( $rank[ $row['severity'] ], $rank[ $sources[ $source ] ] ) && $rank[ $row['severity'] ] > $rank[ $sources[ $source ] ] ) ) {
				$sources[ $source ] = (string) $row['severity'];
			}
		}

		return $sources;
	}

	/**
	 * How many open problems of each severity were seen since a given time.
	 * Problems the owner chose to ignore count only once they got worse.
	 *
	 * @param int    $since Unix time.
	 * @param string $type  Only events of this type; all types when empty.
	 * @return array<string, int> Every severity as a key, zero included.
	 */
	public static function open_counts_since( $since, $type = '' ) {
		global $wpdb;

		$table = HSMON_Install::table_name();
		$after = gmdate( 'Y-m-d H:i:s', (int) $since );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		if ( '' === $type ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT severity, COUNT(*) AS n FROM %i WHERE resolved_at IS NULL AND NOT (ignored_at IS NOT NULL AND occurrences < ignored_count + GREATEST(10, ignored_count)) AND last_seen >= %s GROUP BY severity', $table, $after ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT severity, COUNT(*) AS n FROM %i WHERE resolved_at IS NULL AND NOT (ignored_at IS NOT NULL AND occurrences < ignored_count + GREATEST(10, ignored_count)) AND last_seen >= %s AND type = %s GROUP BY severity', $table, $after, sanitize_key( $type ) ), ARRAY_A );
		}
		// phpcs:enable

		$counts = array_fill_keys( self::SEVERITIES, 0 );
		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row['severity'] ] ) ) {
				$counts[ $row['severity'] ] = (int) $row['n'];
			}
		}

		return $counts;
	}

	/**
	 * Whether a problem was seen within the last CURRENT_DAYS days.
	 *
	 * @param array $event Event row.
	 * @return bool
	 */
	public static function is_current( array $event ) {
		$seen = isset( $event['last_seen'] ) ? strtotime( $event['last_seen'] . ' UTC' ) : false;

		return false !== $seen && $seen >= time() - self::CURRENT_DAYS * DAY_IN_SECONDS;
	}

	/**
	 * Mark an event as fixed. It reopens by itself if the problem happens again.
	 *
	 * @param int $id Event ID.
	 * @return bool Whether an open event was marked.
	 */
	public static function resolve( $id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$changed = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET resolved_at = %s WHERE id = %d AND resolved_at IS NULL',
				HSMON_Install::table_name(),
				gmdate( 'Y-m-d H:i:s' ),
				(int) $id
			)
		);

		return (int) $changed > 0;
	}

	/**
	 * The fingerprint that identifies a problem.
	 *
	 * @param string $type     Event type.
	 * @param string $identity What makes two events the same problem.
	 * @return string
	 */
	public static function fingerprint( $type, $identity ) {
		return md5( sanitize_key( $type ) . '|' . $identity );
	}

	/**
	 * Mark as fixed the open events of a type and source that were not seen
	 * again in the latest check, so a problem that went away leaves the list.
	 *
	 * @param string   $type         Event type.
	 * @param string   $source       Event source.
	 * @param string[] $fingerprints Fingerprints still present, to keep open.
	 * @return int Events marked as fixed.
	 */
	public static function resolve_missing( $type, $source, array $fingerprints ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$open = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, fingerprint FROM %i WHERE type = %s AND source = %s AND resolved_at IS NULL',
				HSMON_Install::table_name(),
				sanitize_key( $type ),
				$source
			),
			ARRAY_A
		);

		$resolved = 0;
		foreach ( (array) $open as $row ) {
			if ( ! in_array( $row['fingerprint'], $fingerprints, true ) && self::resolve( (int) $row['id'] ) ) {
				++$resolved;
			}
		}

		return $resolved;
	}

	/**
	 * Mark as fixed the open events of one type whose source is not in the list,
	 * such as the problems of a page that is no longer checked.
	 *
	 * @param string   $type    Event type.
	 * @param string[] $sources Sources still watched.
	 * @return int Events marked as fixed.
	 */
	public static function resolve_other_sources( $type, array $sources ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$open = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, source FROM %i WHERE type = %s AND resolved_at IS NULL',
				HSMON_Install::table_name(),
				sanitize_key( $type )
			),
			ARRAY_A
		);

		$resolved = 0;
		foreach ( (array) $open as $row ) {
			if ( ! in_array( $row['source'], $sources, true ) && self::resolve( (int) $row['id'] ) ) {
				++$resolved;
			}
		}

		return $resolved;
	}

	/**
	 * Delete events not seen for longer than the retention period. Runs daily.
	 *
	 * @return int Rows deleted.
	 */
	public static function purge_expired() {
		global $wpdb;

		/**
		 * Filters how many days an event is kept after it was last seen.
		 *
		 * @param int $days Default from the hsmon_retention_days option, 30 unless changed.
		 */
		$days = max( 1, (int) apply_filters( 'hsmon_retention_days', (int) get_option( 'hsmon_retention_days', 30 ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE last_seen < %s',
				HSMON_Install::table_name(),
				gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS )
			)
		);

		return (int) $deleted;
	}

	/**
	 * Replace what a PHP error message can quote of a visitor or a secret: the
	 * query part of a web address, a database user name and a session id. For
	 * the text of a PHP error only, since a page's own address keeps its query.
	 *
	 * @param string $text PHP error message.
	 * @return string
	 */
	public static function scrub_message( $text ) {
		// A key or an email address often travels in a query string: keep the address, drop its query.
		$text = (string) preg_replace( '#\b(https?://[^\s?\#\'"<>()]+)\?[^\s\#\'"<>()]*#i', '$1?[query]', (string) $text );
		// MySQL's "Access denied for user 'name'@'host'".
		$text = (string) preg_replace( "/'[^'\\s]{1,80}'@'[^'\\s]{1,255}'/", "'[user]'@'[host]'", $text );

		return (string) preg_replace( '/\bsess_[A-Za-z0-9\-]+(?:,[A-Za-z0-9\-]+)*/', 'sess_[id]', $text );
	}

	/**
	 * Replace email addresses and IP addresses with placeholders, so text that
	 * quotes a visitor's data does not keep it.
	 *
	 * @param string $text Any text.
	 * @return string
	 */
	public static function scrub( $text ) {
		// A summary is cut to 1,000 characters when it is stored: scrubbing more only costs time.
		$text = substr( (string) $text, 0, 4000 );
		// Invalid UTF-8 makes the database refuse the whole row, and the patterns below fail on it.
		if ( ! preg_match( '//u', $text ) ) {
			$text = function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : (string) preg_replace( '/[\x80-\xFF]/', '?', $text );
		}

		$email    = array(
			'/"[^"\r\n]{1,64}"@[\p{L}\p{N}.\-]{1,253}\.\p{L}{2,63}/u',
			'/[\p{L}\p{N}._%+\-]{1,64}(?:@|%40)[\p{L}\p{N}.\-]{1,253}\.\p{L}{2,63}/iu',
		);
		$scrubbed = preg_replace( $email, '[email]', $text );
		// Should a /u pattern still fail, fall back to ASCII addresses.
		$text = null !== $scrubbed ? $scrubbed : (string) preg_replace( '/[A-Z0-9._%+\-]{1,64}(?:@|%40)[A-Z0-9.\-]{1,253}\.[A-Z]{2,63}/i', '[email]', $text );

		// IPv6 first, so an IPv4-mapped address goes whole; only where it is not part of a word and holds a
		// digit, so Class::method, DB::add() and clock times such as 12:30:45 stay as written.
		$text = (string) preg_replace_callback(
			'/(?<![\w:\\\\])(?=[0-9A-Fa-f:.]{0,45}:[0-9A-Fa-f.]{0,45}:)[0-9A-Fa-f:.]{2,45}(?:%[0-9A-Za-z]{1,32})?(?![\w:])/',
			function ( $found ) {
				$address   = (string) strtok( $found[0], '%' );
				$candidate = rtrim( $address, '.' );

				return preg_match( '/\d/', $candidate ) && false !== filter_var( $candidate, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? '[ip]' . substr( $address, strlen( $candidate ) ) : $found[0];
			},
			$text
		);

		// IPv4, also before a full stop that ends a sentence.
		return (string) preg_replace( '/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?!\.?\d)/', '[ip]', $text );
	}

	/**
	 * Scrub every string in a nested array.
	 *
	 * @param mixed $value Array, string or scalar.
	 * @return mixed
	 */
	public static function scrub_deep( $value ) {
		if ( is_array( $value ) ) {
			return array_map( array( __CLASS__, 'scrub_deep' ), $value );
		}

		return is_string( $value ) ? self::scrub( $value ) : $value;
	}

	/**
	 * A path made relative to the WordPress install, so the screen shows
	 * wp-content/plugins/example/example.php instead of the server's full path.
	 *
	 * @param string $file Absolute path.
	 * @return string
	 */
	public static function relative_path( $file ) {
		$file = wp_normalize_path( (string) $file );
		$root = wp_normalize_path( untrailingslashit( ABSPATH ) ) . '/';

		if ( 0 === strpos( $file, $root ) ) {
			return substr( $file, strlen( $root ) );
		}

		$content = wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) ) . '/';
		if ( 0 === strpos( $file, $content ) ) {
			return 'wp-content/' . substr( $file, strlen( $content ) );
		}

		return basename( $file );
	}

	/**
	 * Cut text to a length, counting characters rather than bytes.
	 *
	 * @param string $text   Text.
	 * @param int    $length Maximum characters.
	 * @return string
	 */
	private static function limit( $text, $length ) {
		return mb_strlen( $text ) > $length ? mb_substr( $text, 0, $length - 1 ) . '…' : $text;
	}
}
