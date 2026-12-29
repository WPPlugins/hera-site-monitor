<?php
/**
 * The events sent to HeraPress after Connect: PHP errors, updates and
 * other changes, page check results, store and email counts and the
 * maintenance mode, queued here and sent in small batches with the
 * heartbeat.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

/**
 * Collects what happened since the last send and sends it within the hub's limits.
 */
class HSMON_Outbox {

	/**
	 * The queue of events not yet accepted by the hub, oldest first.
	 */
	const OPTION = 'hsmon_outbox';

	/**
	 * Events kept while the hub cannot be reached; older ones are dropped first.
	 */
	const MAX_PENDING = 200;

	/**
	 * The hub takes at most 50 events and 64 KB a batch.
	 */
	const BATCH_EVENTS = 50;

	/**
	 * Bytes of JSON a batch may hold, under the hub's 64 KB.
	 */
	const BATCH_BYTES = 60000;

	/**
	 * Batches one send may use.
	 */
	const BATCHES_PER_RUN = 2;

	/**
	 * Batches an hour, under the hub's 30.
	 */
	const BATCHES_PER_HOUR = 25;

	/**
	 * The hub refuses events older than 7 days; a day of margin.
	 */
	const LOOKBACK = 6 * DAY_IN_SECONDS;

	/**
	 * A problem HeraPress already knows goes again at most this often, in
	 * seconds, with every occurrence since.
	 */
	const REPEAT_EVERY = HOUR_IN_SECONDS;

	/**
	 * Events a UTC day after which repeats wait for the next day, so the hub's
	 * 500 stored events a day keep room for new problems.
	 */
	const DAY_RESERVE = 400;

	/**
	 * Request kinds the hub knows, as the error catcher stores them.
	 */
	const REQUEST_TYPES = array( 'front', 'admin', 'ajax', 'cron', 'rest', 'cli' );

	/**
	 * The change log's entries sent as change events, with the hub's action.
	 * A theme's deletion is not in the log, so it is not sent.
	 */
	const CHANGES = array(
		'plugin:activated'   => 'activated',
		'plugin:deactivated' => 'deactivated',
		'plugin:removed'     => 'deleted',
		'theme:switched'     => 'switched',
		'php:changed'        => 'changed',
	);

	/**
	 * Empty the queue.
	 */
	public static function reset() {
		update_option( self::OPTION, array(), false );
	}

	/**
	 * The queued events.
	 *
	 * @return array[]
	 */
	public static function pending() {
		$queue = get_option( self::OPTION, array() );

		return is_array( $queue ) ? array_values( $queue ) : array();
	}

	/**
	 * Add what happened since the last collection to the queue.
	 */
	public static function collect() {
		$state  = HSMON_Connection::state();
		$events = array_merge( self::php_errors( $state ), self::updates( $state ), self::page_results( $state ), self::store_counts( $state ), self::email_failures( $state ), self::maintenance( $state ) );
		HSMON_Connection::update_state( $state );

		self::enqueue( $events );
	}

	/**
	 * Add events to the queue. An event that carries the key of a problem,
	 * a PHP error or the failed emails, joins the one of that problem still
	 * waiting in the queue, so a repeat held back for the hour goes as one
	 * event with every occurrence since.
	 *
	 * @param array[] $events Events, each with an event_id, and _key when it repeats a problem.
	 */
	private static function enqueue( array $events ) {
		if ( empty( $events ) ) {
			return;
		}
		$queue = self::pending();
		$known = wp_list_pluck( $queue, 'event_id' );
		$state = HSMON_Connection::state();
		// Events of a batch on its way to the hub leave the queue by their ids once it answers, so nothing joins them meanwhile.
		$sending = isset( $state['sending'] ) && is_array( $state['sending'] ) ? $state['sending'] : array();
		foreach ( $events as $event ) {
			if ( in_array( $event['event_id'], $known, true ) ) {
				continue;
			}
			$at = isset( $event['_key'] ) ? self::queued( $queue, $event['_key'], $sending ) : null;
			if ( null === $at ) {
				$queue[] = $event;
			} else {
				$queue[ $at ] = self::join( $queue[ $at ], $event );
			}
		}
		update_option( self::OPTION, array_slice( $queue, -self::MAX_PENDING ), false );
	}

	/**
	 * Where the queue holds the event of a problem, by its key, that is not
	 * on its way to the hub.
	 *
	 * @param array[]  $queue   Queued events.
	 * @param string   $key     The problem's key.
	 * @param string[] $sending The ids of the batch being sent.
	 * @return int|null
	 */
	private static function queued( array $queue, $key, array $sending ) {
		foreach ( $queue as $at => $event ) {
			if ( isset( $event['_key'] ) && $event['_key'] === $key && ! in_array( $event['event_id'], $sending, true ) ) {
				return $at;
			}
		}

		return null;
	}

	/**
	 * One event for a problem out of the one waiting and a newer one: the
	 * newer one's fields, ignored included, with the occurrences of both.
	 *
	 * @param array $waiting The event in the queue.
	 * @param array $newer   The newer event of the same problem.
	 * @return array
	 */
	private static function join( array $waiting, array $newer ) {
		$joined = $newer;
		if ( isset( $waiting['count'], $newer['count'] ) ) {
			$joined['count'] = min( 1000000, (int) $waiting['count'] + (int) $newer['count'] );
		}
		if ( isset( $waiting['failures'], $newer['failures'] ) ) {
			$joined['failures']       = min( 1000000, (int) $waiting['failures'] + (int) $newer['failures'] );
			$joined['window_minutes'] = min( 10080, (int) $waiting['window_minutes'] + (int) $newer['window_minutes'] );
		}

		return $joined;
	}

	/**
	 * Until when the event of a problem HeraPress already knows waits: an hour
	 * after it was last sent, or the next UTC day once the day's sends reached
	 * DAY_RESERVE. A new problem, and one whose ignored differs from its last
	 * send (an Ignore, a Stop ignoring, or a problem that got worse while
	 * ignored), goes at once.
	 *
	 * @param array $event An event.
	 * @param array $state Hub state.
	 * @return int A Unix time, 0 when it may go now.
	 */
	public static function held_until( array $event, array $state ) {
		$key     = isset( $event['_key'] ) ? (string) $event['_key'] : '';
		$last    = '' !== $key && isset( $state['sent_keys'][ $key ] ) ? (array) $state['sent_keys'][ $key ] : array();
		$ignored = ! empty( $event['ignored'] );
		if ( 2 !== count( $last ) || (bool) $last[1] !== $ignored ) {
			return 0;
		}

		$until = (int) $last[0] + self::REPEAT_EVERY;
		if ( self::sent_today( $state ) >= self::DAY_RESERVE ) {
			$until = max( $until, ( intdiv( time(), DAY_IN_SECONDS ) + 1 ) * DAY_IN_SECONDS );
		}

		return $until > time() ? $until : 0;
	}

	/**
	 * Events sent to the hub this UTC day.
	 *
	 * @param array $state Hub state.
	 * @return int
	 */
	private static function sent_today( array $state ) {
		return isset( $state['events_day'] ) && gmdate( 'Y-m-d' ) === $state['events_day'] ? (int) $state['events_today'] : 0;
	}

	/**
	 * Send queued events, a few batches at a time. A batch the hub answered
	 * leaves the queue, refused events included, since the hub refuses them
	 * again; it stays only when the hub was unreachable, busy or failing.
	 * A 429 here pauses only the events: the hub's daily limit answers one
	 * until midnight UTC, and the heartbeat must go on meanwhile, or the hub
	 * reports the site offline.
	 */
	public static function flush() {
		$connection = HSMON_Connection::get();
		if ( empty( $connection['token'] ) ) {
			return;
		}

		for ( $i = 0; $i < self::BATCHES_PER_RUN; $i++ ) {
			$queue  = self::pending();
			$state  = HSMON_Connection::state();
			$recent = array_values(
				array_filter(
					isset( $state['batches'] ) ? (array) $state['batches'] : array(),
					function ( $time ) {
						return (int) $time > time() - HOUR_IN_SECONDS;
					}
				)
			);
			$paused = ( ! empty( $state['wait_until'] ) && time() < (int) $state['wait_until'] ) || ( ! empty( $state['events_wait_until'] ) && time() < (int) $state['events_wait_until'] );
			$batch  = $paused || count( $recent ) >= self::BATCHES_PER_HOUR ? array() : self::take( $queue, $state );
			if ( empty( $batch ) ) {
				return;
			}

			$recent[] = time();
			$ids      = wp_list_pluck( $batch, 'event_id' );
			HSMON_Connection::update_state(
				array(
					'batches' => $recent,
					'sending' => $ids,
				)
			);

			$response = HSMON_Hub::request( 'POST', '/connections/' . rawurlencode( $connection['token'] ) . '/events', array( 'events' => array_map( array( __CLASS__, 'wire' ), $batch ) ) );
			HSMON_Connection::update_state( array( 'sending' => array() ) );
			if ( 429 === $response['code'] ) {
				HSMON_Connection::update_state( array( 'events_wait_until' => time() + HSMON_Hub::retry_after( $response ) ) );
				return;
			}
			if ( ! HSMON_Connection::answered( $response ) ) {
				return;
			}

			update_option(
				self::OPTION,
				array_values(
					array_filter(
						self::pending(),
						function ( $event ) use ( $ids ) {
							return ! in_array( $event['event_id'], $ids, true );
						}
					)
				),
				false
			);
			self::note_sent( $batch );
		}
	}

	/**
	 * Note a batch the hub answered: when each problem in it was sent and
	 * whether it went as ignored, and the day's count.
	 *
	 * @param array[] $batch The events sent.
	 */
	private static function note_sent( array $batch ) {
		$state = HSMON_Connection::state();
		$keys  = isset( $state['sent_keys'] ) ? (array) $state['sent_keys'] : array();
		foreach ( $batch as $event ) {
			if ( isset( $event['_key'] ) ) {
				unset( $keys[ $event['_key'] ] );
				$keys[ $event['_key'] ] = array( time(), ! empty( $event['ignored'] ) );
			}
		}

		HSMON_Connection::update_state(
			array(
				'last_sent'    => time(),
				'sent_keys'    => array_slice( $keys, -500, null, true ),
				'events_day'   => gmdate( 'Y-m-d' ),
				'events_today' => self::sent_today( $state ) + count( $batch ),
			)
		);
	}

	/**
	 * The events of the queue that may go now and fit one batch, in order.
	 *
	 * @param array[] $queue Queued events.
	 * @param array   $state Hub state.
	 * @return array[]
	 */
	private static function take( array $queue, array $state ) {
		$batch = array();
		$bytes = 16;
		foreach ( $queue as $event ) {
			if ( self::held_until( $event, $state ) ) {
				continue;
			}
			$size = strlen( (string) wp_json_encode( self::wire( $event ) ) ) + 1;
			if ( count( $batch ) >= self::BATCH_EVENTS || ( ! empty( $batch ) && $bytes + $size > self::BATCH_BYTES ) ) {
				break;
			}
			$batch[] = $event;
			$bytes  += $size;
		}

		return $batch;
	}

	/**
	 * An event as the hub takes it, without the plugin's own fields.
	 *
	 * @param array $event A queued event.
	 * @return array
	 */
	public static function wire( array $event ) {
		unset( $event['_key'] );

		return $event;
	}

	/**
	 * PHP errors seen since the last collection, one event per error with the
	 * occurrences not sent yet. An error the owner ignores goes with ignored
	 * set, so HeraPress lists it as ignored and sends no alert; once it got
	 * worse its next occurrences go without it.
	 *
	 * @param array $state Hub state, updated with the cursor.
	 * @return array[]
	 */
	private static function php_errors( array &$state ) {
		global $wpdb;

		$cursor = isset( $state['php_cursor'] ) ? (string) $state['php_cursor'] : gmdate( 'Y-m-d H:i:s', time() - self::LOOKBACK );
		$sent   = isset( $state['php_sent'] ) ? (array) $state['php_sent'] : array();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT fingerprint, severity, source, summary, details, occurrences, last_seen, ignored_at, ignored_count FROM %i WHERE type = %s AND last_seen >= %s ORDER BY last_seen ASC LIMIT 100',
				HSMON_Install::table_name(),
				'php_error',
				$cursor
			),
			ARRAY_A
		);

		$events = array();
		foreach ( (array) $rows as $row ) {
			$cursor                      = $row['last_seen'];
			$total                       = (int) $row['occurrences'];
			$new                         = $total - ( isset( $sent[ $row['fingerprint'] ] ) ? (int) $sent[ $row['fingerprint'] ] : 0 );
			$sent[ $row['fingerprint'] ] = $total;
			if ( $new < 1 ) {
				continue;
			}

			$event = self::php_event( $row, 'php-' . substr( $row['fingerprint'], 0, 24 ) . '-' . $total, strtotime( $row['last_seen'] . ' UTC' ), min( 1000000, $new ) );
			if ( HSMON_Events::is_ignored( $row ) ) {
				$event['ignored'] = true;
			}
			$events[] = $event + array( '_key' => 'php:' . $row['fingerprint'] );
		}

		$state['php_cursor'] = $cursor;
		$state['php_sent']   = array_slice( $sent, -500, null, true );

		return $events;
	}

	/**
	 * One PHP error as the hub takes it, from its row in the event table. The hub
	 * keys it by level and culprit, or by its message, so every send of the
	 * same error carries the same fields.
	 *
	 * @param array  $row      Event row.
	 * @param string $event_id The event's id, new for every send.
	 * @param int    $time     When it happened, as a Unix time.
	 * @param int    $count    Occurrences sent with it.
	 * @return array
	 */
	private static function php_event( array $row, $event_id, $time, $count ) {
		$details = json_decode( (string) $row['details'], true );
		$details = is_array( $details ) ? $details : array();
		$culprit = self::culprit( (string) $row['source'] );
		$event   = array(
			'type'         => 'php_error',
			'event_id'     => $event_id,
			'occurred_at'  => self::iso( $time ),
			'level'        => 'critical' === $row['severity'] ? 'fatal' : 'warning',
			'message'      => (string) $row['summary'],
			'count'        => $count,
			'culprit_type' => $culprit[0],
		);
		if ( '' !== $culprit[1] ) {
			$event['culprit_slug'] = $culprit[1];
		}
		if ( ! empty( $details['file'] ) ) {
			$event['file'] = substr( (string) $details['file'], 0, 1000 );
			$event['line'] = isset( $details['line'] ) ? max( 0, (int) $details['line'] ) : 0;
		}
		if ( isset( $details['context'] ) && in_array( $details['context'], self::REQUEST_TYPES, true ) ) {
			$event['request_type'] = $details['context'];
		}

		return $event;
	}

	/**
	 * Tell HeraPress within a minute that the owner ignored a problem or
	 * stopped ignoring it. A PHP error goes as a count of 0, which changes only
	 * its state at the hub and is taken only with ignored sent, true or false;
	 * a page problem changes the page's result, which the send collects. Clicks
	 * within that minute share one batch, so they do not use up the hourly
	 * batches a fatal error's immediate send needs.
	 *
	 * @param int $id Event ID.
	 */
	public static function send_ignore_change( $id ) {
		global $wpdb;

		if ( ! HSMON_Connection::is_connected() ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT type, fingerprint, severity, source, summary, details, occurrences, ignored_at, ignored_count FROM %i WHERE id = %d', HSMON_Install::table_name(), (int) $id ), ARRAY_A );
		if ( ! $row || ! in_array( $row['type'], array( 'php_error', 'page_check' ), true ) ) {
			return;
		}

		if ( 'php_error' === $row['type'] ) {
			$ignored          = HSMON_Events::is_ignored( $row );
			$event            = self::php_event( $row, 'php-' . substr( $row['fingerprint'], 0, 24 ) . '-' . (int) $row['occurrences'] . ( $ignored ? '-i' : '-u' ) . time(), time(), 0 );
			$event['ignored'] = $ignored;
			// Joined with occurrences still held back for the hour, which then go with the new state at once.
			self::enqueue( array( $event + array( '_key' => 'php:' . $row['fingerprint'] ) ) );
		}
		if ( ! wp_next_scheduled( HSMON_Connection::FLUSH_HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, HSMON_Connection::FLUSH_HOOK );
		}
	}

	/**
	 * Updates and installs of plugins and themes, WordPress updates, and the
	 * other changes the hub takes as change events, since the last collection.
	 *
	 * @param array $state Hub state, updated with the cursor.
	 * @return array[]
	 */
	private static function updates( array &$state ) {
		$cursor = isset( $state['changes_cursor'] ) ? (int) $state['changes_cursor'] : time() - self::LOOKBACK;
		$latest = $cursor;
		$events = array();

		foreach ( (array) get_option( HSMON_Changes::LOG_OPTION, array() ) as $change ) {
			$time = isset( $change['time'] ) ? (int) $change['time'] : 0;
			if ( $time <= $cursor ) {
				continue;
			}
			$latest = max( $latest, $time );
			$kind   = isset( $change['kind'] ) ? $change['kind'] . ':' . $change['action'] : '';
			if ( isset( self::CHANGES[ $kind ] ) ) {
				$events[] = self::change_event( $change, self::CHANGES[ $kind ] );
				continue;
			}
			if ( ! in_array( $kind, array( 'plugin:updated', 'plugin:installed', 'theme:updated', 'core:updated' ), true ) ) {
				continue;
			}

			$event = array(
				'type'           => 'update',
				'event_id'       => 'upd-' . substr( md5( (string) wp_json_encode( $change ) ), 0, 24 ),
				'occurred_at'    => self::iso( $time ),
				'component_type' => $change['kind'],
				'name'           => substr( (string) $change['name'], 0, 200 ),
			);
			$new   = self::version( $change['to'] );
			$old   = 'plugin:installed' === $kind ? '' : self::version( $change['from'] );
			if ( '' !== $new ) {
				$event['new_version'] = $new;
			}
			if ( '' !== $old ) {
				$event['old_version'] = $old;
			}
			$events[] = $event;
		}

		$state['changes_cursor'] = $latest;

		return $events;
	}

	/**
	 * A change other than an update, as a change event.
	 *
	 * @param array  $change One entry of the change log.
	 * @param string $action The hub's action for it.
	 * @return array
	 */
	private static function change_event( array $change, $action ) {
		$event = array(
			'type'           => 'change',
			'event_id'       => 'chg-' . substr( md5( (string) wp_json_encode( $change ) ), 0, 24 ),
			'occurred_at'    => self::iso( (int) $change['time'] ),
			'component_type' => $change['kind'],
			'action'         => $action,
		);
		if ( 'php' === $change['kind'] ) {
			$event['old_version'] = self::version( $change['from'] );
			$event['new_version'] = self::version( $change['to'] );
		} else {
			$event['name'] = substr( (string) $change['name'], 0, 200 );
		}
		if ( 'switched' === $action && '' !== (string) $change['from'] ) {
			$event['from_name'] = substr( (string) $change['from'], 0, 200 );
		}

		return $event;
	}

	/**
	 * Rows of the event table of one type seen since a time, oldest first.
	 *
	 * @param string $type   Event type.
	 * @param string $cursor UTC MySQL time.
	 * @return array[]
	 */
	private static function rows_since( $type, $cursor ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT fingerprint, details, occurrences, last_seen FROM %i WHERE type = %s AND last_seen >= %s ORDER BY last_seen ASC LIMIT 100',
				HSMON_Install::table_name(),
				$type,
				$cursor
			),
			ARRAY_A
		);

		return (array) $rows;
	}

	/**
	 * The store's failed-order spikes and quiet hours, each time the hourly
	 * check finds them again: counts and times only.
	 *
	 * @param array $state Hub state, updated with what was sent.
	 * @return array[]
	 */
	private static function store_counts( array &$state ) {
		$cursor = isset( $state['store_cursor'] ) ? (string) $state['store_cursor'] : gmdate( 'Y-m-d H:i:s', time() - self::LOOKBACK );
		$sent   = isset( $state['store_sent'] ) ? (array) $state['store_sent'] : array();
		$events = array();
		foreach ( self::rows_since( 'store', $cursor ) as $row ) {
			$cursor = $row['last_seen'];
			$total  = (int) $row['occurrences'];
			if ( isset( $sent[ $row['fingerprint'] ] ) && (int) $sent[ $row['fingerprint'] ] >= $total ) {
				continue;
			}
			$sent[ $row['fingerprint'] ] = $total;

			$details = json_decode( (string) $row['details'], true );
			if ( ! is_array( $details ) || ! isset( $details['kind'] ) || ! in_array( $details['kind'], array( 'failed_orders', 'no_orders' ), true ) || ! isset( $details['count'] ) ) {
				continue;
			}
			$event = array(
				'type'           => 'store',
				'event_id'       => 'store-' . substr( $row['fingerprint'], 0, 24 ) . '-' . $total,
				'occurred_at'    => self::iso( strtotime( $row['last_seen'] . ' UTC' ) ),
				'signal'         => $details['kind'],
				'count'          => min( 1000000, max( 0, (int) $details['count'] ) ),
				'window_minutes' => min( 10080, max( 1, isset( $details['window'] ) ? (int) $details['window'] : 60 ) ),
			);
			if ( isset( $details['usual'] ) ) {
				$event['usual_count'] = max( 0, (int) round( (float) $details['usual'] ) );
			}
			$events[] = $event;
		}

		$state['store_cursor'] = $cursor;
		$state['store_sent']   = array_slice( $sent, -50, null, true );

		return $events;
	}

	/**
	 * Emails WordPress could not send since the last collection, as one count
	 * with no address and no error text.
	 *
	 * @param array $state Hub state, updated with what was sent.
	 * @return array[]
	 */
	private static function email_failures( array &$state ) {
		$cursor = isset( $state['mail_cursor'] ) ? (string) $state['mail_cursor'] : gmdate( 'Y-m-d H:i:s', time() - self::LOOKBACK );
		$sent   = isset( $state['mail_sent'] ) ? (array) $state['mail_sent'] : array();
		// The first time, the count covers everything since the cursor started.
		$since = isset( $state['mail_collected_at'] ) ? (int) $state['mail_collected_at'] : (int) strtotime( $cursor . ' UTC' );
		$new   = 0;
		$last  = '';
		foreach ( self::rows_since( 'mail_failed', $cursor ) as $row ) {
			$cursor                      = $row['last_seen'];
			$last                        = $row['last_seen'];
			$total                       = (int) $row['occurrences'];
			$new                        += max( 0, $total - ( isset( $sent[ $row['fingerprint'] ] ) ? (int) $sent[ $row['fingerprint'] ] : 0 ) );
			$sent[ $row['fingerprint'] ] = $total;
		}

		$state['mail_cursor']       = $cursor;
		$state['mail_sent']         = array_slice( $sent, -100, null, true );
		$state['mail_collected_at'] = time();
		if ( $new < 1 ) {
			return array();
		}

		return array(
			array(
				'type'           => 'email',
				'event_id'       => 'mail-' . time() . '-' . $new,
				'occurred_at'    => self::iso( strtotime( $last . ' UTC' ) ),
				'failures'       => min( 1000000, $new ),
				'window_minutes' => min( 10080, max( 1, (int) ceil( ( time() - $since ) / MINUTE_IN_SECONDS ) ) ),
				'_key'           => 'mail',
			),
		);
	}

	/**
	 * The maintenance or coming soon mode, when it starts or ends, and once a
	 * day while it lasts, since HeraPress trusts an "on" for 48 hours.
	 *
	 * @param array $state Hub state, updated with what was sent.
	 * @return array[]
	 */
	private static function maintenance( array &$state ) {
		$mode  = HSMON_Maintenance::current();
		$key   = $mode ? implode( '|', $mode ) : 'off';
		$kept  = isset( $state['maintenance'] ) && is_array( $state['maintenance'] ) ? $state['maintenance'] : array( 'key' => 'off' );
		$today = gmdate( 'Y-m-d' );
		$site  = substr( md5( home_url( '/' ) ), 0, 8 );

		if ( $key !== $kept['key'] ) {
			$kept     = array(
				'key'   => $key,
				'since' => $mode ? time() : 0,
				'day'   => $today,
			);
			$event_id = 'mnt-' . $site . '-' . time();
		} elseif ( $mode && ( ! isset( $kept['day'] ) || $kept['day'] !== $today ) ) {
			$kept['day'] = $today;
			$event_id    = 'mnt-' . $site . '-' . $today;
		} else {
			return array();
		}
		$state['maintenance'] = $kept;

		$event = array(
			'type'        => 'maintenance',
			'event_id'    => $event_id,
			'occurred_at' => self::iso( time() ),
			'state'       => $mode ? 'on' : 'off',
		);
		if ( $mode ) {
			$event['mode']        = $mode['mode'];
			$event['source_type'] = $mode['source_type'];
			$event['source_slug'] = '' === $mode['source_slug'] ? null : $mode['source_slug'];
			$event['since']       = self::iso( (int) $kept['since'] );
		}

		return array( $event );
	}

	/**
	 * The latest page check result of each page whose result changed since it
	 * was last sent. A page whose problems the owner all ignores goes with
	 * ignored set; when only some are ignored, the result and the problems
	 * leave those out. Ignoring a problem, its getting worse and Stop ignoring
	 * each send the page again.
	 *
	 * @param array $state Hub state, updated with what was sent.
	 * @return array[]
	 */
	private static function page_results( array &$state ) {
		global $wpdb;

		$status = get_option( HSMON_Page_Check::STATUS_OPTION );
		if ( ! is_array( $status ) || empty( $status['pages'] ) || empty( $status['checked_at'] ) ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- this plugin's own event table, which has no core API and nothing in the object cache to invalidate.
		$open = $wpdb->get_results( $wpdb->prepare( 'SELECT fingerprint, severity, occurrences, ignored_at, ignored_count FROM %i WHERE type = %s AND resolved_at IS NULL', HSMON_Install::table_name(), 'page_check' ), ARRAY_A );
		$open = array_column( (array) $open, null, 'fingerprint' );

		$sent    = isset( $state['pages_sent'] ) ? (array) $state['pages_sent'] : array();
		$round   = isset( $state['pages_round'] ) ? (array) $state['pages_round'] : array();
		$checked = (int) $status['checked_at'];
		$events  = array();
		foreach ( (array) $status['pages'] as $url => $result ) {
			$result    = (array) $result;
			$kinds     = isset( $result['kinds'] ) ? array_values( array_unique( array_map( 'sanitize_key', (array) $result['kinds'] ) ) ) : array();
			$value     = self::loopback_result( $result );
			$code      = isset( $result['code'] ) ? (int) $result['code'] : 0;
			$ignored   = false;
			$found     = self::page_problems( $url, $result, $open );
			$attention = wp_list_filter( $found, array( 'ignored' => false ) );
			if ( $found && ! $attention ) {
				$ignored = true;
			} elseif ( count( $attention ) < count( $found ) ) {
				$kinds = array_values( array_unique( wp_list_pluck( $attention, 'kind' ) ) );
				$value = self::loopback_result(
					array(
						'state'    => isset( $result['state'] ) ? $result['state'] : '',
						'severity' => self::worst_severity( wp_list_pluck( $attention, 'severity' ) ),
					)
				);
			}
			$signature = $value . '|' . implode( ',', $kinds ) . '|' . $code . ( $ignored ? '|ignored' : '' );
			if ( isset( $sent[ $url ] ) && $sent[ $url ] === $signature ) {
				continue;
			}
			$sent[ $url ] = $signature;

			// The hub drops an event whose id it has seen, so a second send of the same check needs an id of its own.
			$again         = isset( $round[ $url ] ) && (int) $round[ $url ][0] === $checked ? (int) $round[ $url ][1] + 1 : 0;
			$round[ $url ] = array( $checked, $again );

			$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
			$event = array(
				'type'        => 'loopback',
				'event_id'    => 'page-' . substr( md5( $url ), 0, 16 ) . '-' . $checked . ( $again ? '-' . $again : '' ),
				'occurred_at' => self::iso( $checked ),
				'path'        => '' === $path ? '/' : $path,
				'result'      => $value,
				'problems'    => array_slice( $kinds, 0, 20 ),
			);
			if ( $code >= 100 && $code <= 599 ) {
				$event['http_status'] = $code;
			}
			if ( $ignored ) {
				$event['ignored'] = true;
			}
			$events[] = $event;
		}

		$state['pages_sent']  = array_intersect_key( $sent, (array) $status['pages'] );
		$state['pages_round'] = array_intersect_key( $round, (array) $status['pages'] );

		return $events;
	}

	/**
	 * What a page's last check found, each with its severity and whether the
	 * owner ignores it, from the open problems the check recorded.
	 *
	 * @param string  $url    Page address.
	 * @param array   $result The page's stored result.
	 * @param array[] $open   Open page problems, by fingerprint.
	 * @return array[] Each: kind, severity, ignored.
	 */
	private static function page_problems( $url, array $result, array $open ) {
		$found = isset( $result['found'] ) ? (array) $result['found'] : array_map(
			function ( $kind ) {
				return array(
					'kind'    => $kind,
					'subject' => '',
				);
			},
			isset( $result['kinds'] ) ? (array) $result['kinds'] : array()
		);

		$problems = array();
		foreach ( $found as $item ) {
			$kind       = isset( $item['kind'] ) ? sanitize_key( $item['kind'] ) : '';
			$subject    = isset( $item['subject'] ) ? (string) $item['subject'] : '';
			$key        = HSMON_Events::fingerprint( 'page_check', 'page|' . $url . '|' . $kind . '|' . $subject );
			$row        = isset( $open[ $key ] ) ? $open[ $key ] : null;
			$problems[] = array(
				'kind'     => $kind,
				'severity' => $row ? (string) $row['severity'] : ( isset( $result['severity'] ) ? (string) $result['severity'] : '' ),
				'ignored'  => $row ? HSMON_Events::is_ignored( $row ) : false,
			);
		}

		return $problems;
	}

	/**
	 * The most serious of some severities.
	 *
	 * @param string[] $severities Severities.
	 * @return string One of HSMON_Events::SEVERITIES, or empty for none.
	 */
	private static function worst_severity( array $severities ) {
		foreach ( HSMON_Events::SEVERITIES as $level ) {
			if ( in_array( $level, $severities, true ) ) {
				return $level;
			}
		}

		return '';
	}

	/**
	 * A page check result in the hub's words. Only a problem that needs
	 * attention is "broken", because the hub emails the owner about it; a
	 * lesser one is "degraded", which the dashboard shows without an email.
	 *
	 * @param array $result One page's stored result.
	 * @return string ok, degraded, broken or could_not_check.
	 */
	public static function loopback_result( array $result ) {
		if ( isset( $result['state'] ) && 'unchecked' === $result['state'] ) {
			return 'could_not_check';
		}
		$severity = isset( $result['severity'] ) ? $result['severity'] : '';
		if ( 'critical' === $severity ) {
			return 'broken';
		}

		return 'warning' === $severity ? 'degraded' : 'ok';
	}

	/**
	 * The hub's culprit type and slug for an event source such as plugin:akismet.
	 *
	 * @param string $source Event source.
	 * @return string[] Type and slug.
	 */
	public static function culprit( $source ) {
		$parts = explode( ':', $source, 2 );
		if ( 2 === count( $parts ) && in_array( $parts[0], array( 'plugin', 'theme', 'mu-plugin' ), true ) ) {
			return array( $parts[0], substr( (string) preg_replace( '/[^A-Za-z0-9._-]/', '', $parts[1] ), 0, 100 ) );
		}

		return array( 'core' === $source ? 'core' : 'unknown', '' );
	}

	/**
	 * A version number the way the hub takes it.
	 *
	 * @param mixed $version Version.
	 * @return string
	 */
	private static function version( $version ) {
		return substr( (string) preg_replace( '/[^A-Za-z0-9._+-]/', '', (string) $version ), 0, 32 );
	}

	/**
	 * A Unix time as ISO 8601 in UTC.
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	private static function iso( $time ) {
		return gmdate( 'c', (int) $time );
	}
}
