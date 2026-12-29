<?php
/**
 * The HeraPress card beside the results: what only an outside check can see
 * and the Connect button, or once connected what HeraPress saw: uptime
 * and alerts, with Send a test alert, the connection, See history and
 * See report and, on the free plan, one plain line about the paid plans.
 * When HeraPress no longer serves, or soon stops serving, this
 * version of the plugin, it says so first. The screenshots have a card
 * of their own. Each user can fold the Connect card.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

$hsmon_connection = HSMON_Connection::get();
$hsmon_hub        = HSMON_Connection::state();
$hsmon_queued     = count( HSMON_Outbox::pending() );
$hsmon_folded     = HSMON_Admin::card_folded();
?>
<section class="hsmon-hub<?php echo HSMON_Connection::is_connected() ? ' hsmon-hub--on' : ''; ?><?php echo $hsmon_folded && ! HSMON_Connection::is_connected() ? ' hsmon-hub--folded' : ''; ?>" id="hsmon-hub">
	<?php if ( HSMON_Connection::is_connected() ) : ?>
		<?php
		$hsmon_monitor = HSMON_Connection::monitor();
		$hsmon_up      = $hsmon_monitor ? $hsmon_monitor['uptime'] : null;
		$hsmon_alerts  = $hsmon_monitor ? $hsmon_monitor['alerts'] : null;
		$hsmon_board   = HSMON_Connection::dashboard_url();
		?>
		<h2><span class="hsmon-mark hsmon-mark--small" aria-hidden="true"></span><?php esc_html_e( 'Connected to HeraPress', 'hera-site-monitor' ); ?></h2>
		<?php $hsmon_version = HSMON_Connection::version_notice(); ?>
		<?php if ( '' !== $hsmon_version['refused'] || $hsmon_version['deprecated'] ) : ?>
			<p class="hsmon-hub__version<?php echo '' !== $hsmon_version['refused'] ? ' hsmon-hub__version--refused' : ''; ?>">
				<?php
				if ( '' !== $hsmon_version['refused'] ) {
					echo esc_html( $hsmon_version['refused'] );
				} elseif ( $hsmon_version['sunset'] ) {
					/* translators: %s: a date, such as "March 1, 2028". */
					echo esc_html( sprintf( __( 'HeraPress will stop serving this version of Hera Site Monitor on %s. Update the plugin to keep monitoring this site.', 'hera-site-monitor' ), wp_date( get_option( 'date_format' ), $hsmon_version['sunset'] ) ) );
				} else {
					esc_html_e( 'HeraPress will soon stop serving this version of Hera Site Monitor. Update the plugin to keep monitoring this site.', 'hera-site-monitor' );
				}
				// On a network, plugins are updated from the network's Plugins screen.
				if ( current_user_can( 'update_plugins' ) ) {
					echo ' <a href="' . esc_url( is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) ) . '">' . esc_html__( 'Go to Plugins', 'hera-site-monitor' ) . '</a>';
				}
				?>
			</p>
		<?php endif; ?>
		<?php if ( HSMON_Connection::moved() ) : ?>
			<p class="hsmon-hub__moved">
				<span class="hsmon-label hsmon-label--warning"><?php esc_html_e( 'Copy of another site', 'hera-site-monitor' ); ?></span>
				<?php echo esc_html( HSMON_Connection::moved_note() ); ?>
			</p>
		<?php elseif ( null === $hsmon_monitor && HSMON_Connection::is_local() ) : ?>
			<p><?php esc_html_e( 'HeraPress does not check local sites from outside or take their screenshots. It sends this site\'s alerts when the plugin reports a fatal error, a broken page or a burst of failed orders. The alerts sent show here within 15 minutes.', 'hera-site-monitor' ); ?></p>
		<?php elseif ( null === $hsmon_monitor ) : ?>
			<?php $hsmon_every = (int) max( 1, round( HSMON_Connection::outside_every() / MINUTE_IN_SECONDS ) ); ?>
			<p>
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: number of minutes. */
						_n( 'HeraPress checks this site from outside every %s minute and takes daily desktop and mobile screenshots of the home page. Its first results show here within 15 minutes.', 'HeraPress checks this site from outside every %s minutes and takes daily desktop and mobile screenshots of the home page. Its first results show here within 15 minutes.', $hsmon_every, 'hera-site-monitor' ),
						number_format_i18n( $hsmon_every )
					)
				);
				?>
			</p>
		<?php else : ?>
			<?php $hsmon_days = (int) $hsmon_monitor['history_days']; ?>
			<?php $hsmon_fresh = HSMON_Connection::freshness(); ?>
			<?php if ( ! $hsmon_fresh['current'] ) : ?>
				<p class="hsmon-hub__stale">
					<span class="hsmon-label hsmon-label--stale"><?php esc_html_e( 'Not current', 'hera-site-monitor' ); ?></span>
					<?php
					echo esc_html( HSMON_Overview::stale_note( $hsmon_fresh ) ) . ' ';
					esc_html_e( 'What you see below is from then.', 'hera-site-monitor' );
					if ( 'no_answer' === $hsmon_fresh['reason'] ) {
						echo ' ';
						esc_html_e( 'Problems found on this site are kept and sent when it answers.', 'hera-site-monitor' );
					}
					?>
				</p>
			<?php endif; ?>
			<div class="hsmon-hub__part">
				<h3><?php esc_html_e( 'Uptime', 'hera-site-monitor' ); ?></h3>
				<?php if ( null === $hsmon_up ) : ?>
					<p><?php esc_html_e( 'HeraPress does not check local sites from outside or take their screenshots. It sends this site\'s alerts when the plugin reports a fatal error, a broken page or a burst of failed orders.', 'hera-site-monitor' ); ?></p>
				<?php else : ?>
					<p>
						<?php
						if ( 'down' === $hsmon_up['state'] ) {
							/* translators: %s: when, such as "Today, 9:12 am". */
							echo esc_html( $hsmon_up['since'] ? sprintf( __( 'Down since %s.', 'hera-site-monitor' ), HSMON_Overview::when( $hsmon_up['since'] ) ) : __( 'Down.', 'hera-site-monitor' ) );
						} elseif ( 'up' === $hsmon_up['state'] ) {
							/* translators: %s: when, such as "Yesterday, 3:14 am". */
							echo esc_html( $hsmon_up['since'] ? sprintf( __( 'Up since %s.', 'hera-site-monitor' ), HSMON_Overview::when( $hsmon_up['since'] ) ) : __( 'Up.', 'hera-site-monitor' ) );
						} elseif ( 'maintenance' === $hsmon_up['state'] ) {
							esc_html_e( 'HeraPress sees a maintenance or coming soon page. It does not count as downtime.', 'hera-site-monitor' );
						} elseif ( 'could_not_see' === $hsmon_up['state'] ) {
							esc_html_e( 'HeraPress could not see the site: a bot check or a firewall answered instead.', 'hera-site-monitor' );
						} else {
							esc_html_e( 'Waiting for the first check from outside.', 'hera-site-monitor' );
						}
						if ( $hsmon_up['interval'] ) {
							echo ' ';
							/* translators: %s: a span of time, such as "10 mins". */
							echo esc_html( sprintf( __( 'Checked every %s.', 'hera-site-monitor' ), human_time_diff( 0, $hsmon_up['interval'] ) ) );
						}
						if ( $hsmon_up['checked_at'] ) {
							echo ' ';
							/* translators: %s: how long ago, such as "5 mins ago". */
							echo esc_html( sprintf( __( 'Last checked %s.', 'hera-site-monitor' ), HSMON_Admin::time_ago( gmdate( 'Y-m-d H:i:s', $hsmon_up['checked_at'] ) ) ) );
						}
						if ( 'could_not_see' === $hsmon_up['state'] ) {
							HSMON_Admin::help_link( HSMON_Overview::outside_help() );
						}
						?>
					</p>
					<?php if ( $hsmon_up['days'] ) : ?>
						<?php
						$hsmon_day_words = array();
						foreach ( $hsmon_up['days'] as $hsmon_day ) {
							$hsmon_day_words[] = null === $hsmon_day['percent']
								/* translators: %s: a date. */
								? sprintf( __( '%s no check could see the site', 'hera-site-monitor' ), $hsmon_day['date'] )
								/* translators: 1: a date, 2: a percentage, such as 99.98. */
								: sprintf( __( '%1$s %2$s%%', 'hera-site-monitor' ), $hsmon_day['date'], number_format_i18n( $hsmon_day['percent'], 2 ) );
						}
						?>
						<span class="hsmon-strip hsmon-strip--days" role="img" aria-label="<?php echo esc_attr( implode( ', ', $hsmon_day_words ) ); ?>">
							<?php foreach ( $hsmon_up['days'] as $hsmon_day_i => $hsmon_day ) : ?>
								<?php
								if ( null === $hsmon_day['percent'] ) {
									$hsmon_day_mark = 'u';
								} else {
									$hsmon_day_mark = $hsmon_day['percent'] >= 99.9 ? 'o' : ( $hsmon_day['percent'] >= 99 ? 'w' : 'x' );
								}
								?>
								<i class="hsmon-strip__<?php echo esc_attr( $hsmon_day_mark ); ?>" title="<?php echo esc_attr( $hsmon_day_words[ $hsmon_day_i ] ); ?>"></i>
							<?php endforeach; ?>
						</span>
					<?php endif; ?>
					<?php if ( null !== $hsmon_up['percent'] ) : ?>
						<p class="hsmon-hub__meta">
							<?php
							// HeraPress counts these over the history the site's plan keeps (plan.history_days), not over 7 days.
							/* translators: %s: number of days. */
							$hsmon_span = sprintf( _n( 'over the last %s day', 'over the last %s days', $hsmon_days, 'hera-site-monitor' ), number_format_i18n( $hsmon_days ) );
							echo esc_html(
								$hsmon_up['incidents']
									/* translators: 1: a percentage, such as 99.98, 2: a span of days, such as "over the last 7 days", 3: number of outages, 4: how long the site was down, such as "2 mins". */
									? sprintf( _n( '%1$s%% up %2$s, %3$s outage, %4$s down.', '%1$s%% up %2$s, %3$s outages, %4$s down.', $hsmon_up['incidents'], 'hera-site-monitor' ), number_format_i18n( $hsmon_up['percent'], 2 ), $hsmon_span, number_format_i18n( $hsmon_up['incidents'] ), human_time_diff( 0, max( 60, $hsmon_up['down_seconds'] ) ) )
									/* translators: 1: a percentage, such as 99.98, 2: a span of days, such as "over the last 7 days". */
									: sprintf( __( '%1$s%% up %2$s, no outage.', 'hera-site-monitor' ), number_format_i18n( $hsmon_up['percent'], 2 ), $hsmon_span )
							);
							?>
						</p>
					<?php endif; ?>
					<?php if ( $hsmon_up['last_incident'] && $hsmon_up['last_incident']['started_at'] ) : ?>
						<?php $hsmon_last = $hsmon_up['last_incident']; ?>
						<p class="hsmon-hub__meta">
							<?php
							$hsmon_cause = $hsmon_last['http_status'] ? sprintf( /* translators: %d: HTTP status code. */ __( 'HTTP %d', 'hera-site-monitor' ), $hsmon_last['http_status'] ) : str_replace( '_', ' ', $hsmon_last['cause'] );
							echo esc_html(
								$hsmon_last['ended_at']
									/* translators: 1: when it started, such as "Yesterday, 3:12 am", 2: how long, such as "2 mins", 3: what HeraPress saw, such as "HTTP 503" or "timeout". */
									? sprintf( __( 'Last outage: %1$s, for %2$s (%3$s).', 'hera-site-monitor' ), HSMON_Overview::when( $hsmon_last['started_at'] ), human_time_diff( $hsmon_last['started_at'], max( $hsmon_last['ended_at'], $hsmon_last['started_at'] + 60 ) ), $hsmon_cause )
									/* translators: 1: when it started, such as "Today, 9:12 am", 2: what HeraPress saw, such as "HTTP 503" or "timeout". */
									: sprintf( __( 'Outage since %1$s (%2$s).', 'hera-site-monitor' ), HSMON_Overview::when( $hsmon_last['started_at'] ), $hsmon_cause )
							);
							?>
						</p>
					<?php endif; ?>
				<?php endif; ?>
			</div>

			<?php if ( null !== $hsmon_alerts ) : ?>
				<div class="hsmon-hub__part">
					<?php /* translators: %s: number of days. */ ?>
					<h3><?php echo esc_html( sprintf( _n( 'Alerts in the last %s day', 'Alerts in the last %s days', $hsmon_days, 'hera-site-monitor' ), number_format_i18n( $hsmon_days ) ) ); ?></h3>
					<p>
						<?php
						if ( $hsmon_alerts['sent'] ) {
							/* translators: 1: number of alerts, 2: emails sent, 3: Telegram messages sent. */
							echo esc_html( sprintf( _n( '%1$s alert sent: %2$s by email, %3$s by Telegram.', '%1$s alerts sent: %2$s by email, %3$s by Telegram.', $hsmon_alerts['sent'], 'hera-site-monitor' ), number_format_i18n( $hsmon_alerts['sent'] ), number_format_i18n( $hsmon_alerts['email'] ), number_format_i18n( $hsmon_alerts['telegram'] ) ) );
						} else {
							esc_html_e( 'No alert was needed.', 'hera-site-monitor' );
						}
						?>
					</p>
					<?php $hsmon_failed = $hsmon_alerts['failed_email'] + $hsmon_alerts['failed_telegram']; ?>
					<?php if ( $hsmon_failed ) : ?>
						<p class="hsmon-hub__failed">
							<span class="hsmon-label hsmon-label--warning"><?php esc_html_e( 'Not delivered', 'hera-site-monitor' ); ?></span>
							<?php
							/* translators: 1: number of alert messages, 2: of them by email, 3: of them by Telegram. */
							echo esc_html( sprintf( _n( '%1$s alert message could not be delivered: %2$s by email, %3$s by Telegram.', '%1$s alert messages could not be delivered: %2$s by email, %3$s by Telegram.', $hsmon_failed, 'hera-site-monitor' ), number_format_i18n( $hsmon_failed ), number_format_i18n( $hsmon_alerts['failed_email'] ), number_format_i18n( $hsmon_alerts['failed_telegram'] ) ) );
							echo ' ';
							esc_html_e( 'Check the addresses and chats in your HeraPress dashboard, then click Send a test alert.', 'hera-site-monitor' );
							?>
						</p>
					<?php endif; ?>
					<?php if ( $hsmon_alerts['blocked'] ) : ?>
						<p class="hsmon-hub__blocked">
							<span class="hsmon-label hsmon-label--warning"><?php esc_html_e( 'Email not delivered', 'hera-site-monitor' ); ?></span>
							<?php esc_html_e( "Alert emails are not delivered: the mail server of your HeraPress account's address refused earlier alerts. Change the address in your HeraPress dashboard, or connect Telegram.", 'hera-site-monitor' ); ?>
						</p>
					<?php endif; ?>
					<?php if ( $hsmon_alerts['telegram_linked'] ) : ?>
						<p class="hsmon-hub__meta">
							<?php
							esc_html_e( 'Telegram is linked: alerts also arrive in a Telegram chat.', 'hera-site-monitor' );
							echo ' ';
							printf(
								/* translators: %s: the bot command /sites. */
								esc_html__( 'To stop them there, send %s to the bot in that chat, or unlink the chat in your HeraPress dashboard.', 'hera-site-monitor' ),
								'<code>/sites</code>'
							);
							// With one chat, as on the free plan, HeraPress refuses a second one.
							if ( 1 === $hsmon_alerts['chats_max'] ) {
								echo ' ';
								esc_html_e( "This site's plan allows one Telegram chat, and a group counts as one. To use another chat, unlink this one first.", 'hera-site-monitor' );
							}
							?>
						</p>
					<?php elseif ( $hsmon_alerts['telegram_available'] ) : ?>
						<div class="hsmon-telegram" id="hsmon-telegram">
							<button type="button" class="button hsmon-telegram__start" hidden><?php esc_html_e( 'Connect Telegram', 'hera-site-monitor' ); ?></button>
							<noscript><a href="<?php echo esc_url( $hsmon_board ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Connect Telegram in your HeraPress dashboard', 'hera-site-monitor' ); ?></a></noscript>
							<div class="hsmon-telegram__panel" tabindex="-1" hidden></div>
						</div>
					<?php endif; ?>
					<?php
					// A local site too: its alerts go out like any site's, though HeraPress does not check it from outside.
					$hsmon_test = $hsmon_alerts['test_alert'];
					$hsmon_none = 0 === $hsmon_test['remaining_today'];
					$hsmon_said = HSMON_Admin::test_alert_notice();
					// The block carries id hsmon-test-alert, which submit_button() would give the button too.
					$hsmon_button = array( 'id' => 'hsmon-test-alert-button' );
					if ( $hsmon_none ) {
						$hsmon_button['disabled'] = 'disabled';
					}
					?>
					<div class="hsmon-test-alert" id="hsmon-test-alert">
						<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
							<input type="hidden" name="action" value="<?php echo esc_attr( HSMON_Connection::TEST_ALERT_ACTION ); ?>" />
							<?php wp_nonce_field( HSMON_Connection::TEST_ALERT_ACTION ); ?>
							<?php submit_button( __( 'Send a test alert', 'hera-site-monitor' ), 'secondary', 'hsmon-test-alert', false, $hsmon_button ); ?>
						</form>
						<p class="hsmon-hub__meta hsmon-test-alert__meta"><?php echo esc_html( HSMON_Admin::test_alert_meta( $hsmon_test ) ); ?></p>
						<p class="hsmon-test-alert__said<?php echo $hsmon_said ? ' hsmon-test-alert__said--' . esc_attr( $hsmon_said[0] ) : ''; ?>"<?php echo $hsmon_said ? '' : ' hidden'; ?>><?php echo $hsmon_said ? esc_html( $hsmon_said[1] ) : ''; ?></p>
					</div>
				</div>
			<?php endif; ?>
		<?php endif; ?>
		<p class="hsmon-hub__meta">
			<?php
			if ( $hsmon_monitor && '' !== $hsmon_monitor['plan'] ) {
				/* translators: %s: plan name, such as Free. */
				echo esc_html( sprintf( __( '%s plan.', 'hera-site-monitor' ), $hsmon_monitor['plan'] ) ) . ' ';
			}
			if ( ! empty( $hsmon_hub['last_contact'] ) ) {
				/* translators: %s: how long ago, such as "5 mins ago". */
				echo esc_html( sprintf( __( 'Last contact with HeraPress %s.', 'hera-site-monitor' ), HSMON_Admin::time_ago( gmdate( 'Y-m-d H:i:s', (int) $hsmon_hub['last_contact'] ) ) ) );
			} else {
				esc_html_e( 'The first contact with HeraPress happens within 15 minutes.', 'hera-site-monitor' );
			}
			if ( $hsmon_queued > 0 ) {
				echo ' ';
				/* translators: %s: number of events. */
				echo esc_html( sprintf( _n( '%s event is waiting to be sent.', '%s events are waiting to be sent.', $hsmon_queued, 'hera-site-monitor' ), number_format_i18n( $hsmon_queued ) ) );
			}
			if ( isset( $hsmon_connection['environment'] ) && in_array( $hsmon_connection['environment'], array( 'local', 'staging' ), true ) ) {
				echo ' ';
				// The 3 free sites are the free plan's; a paid plan counts its sites its own way.
				HSMON_Connection::on_free_plan() ? esc_html_e( 'HeraPress sees this as a local or staging site, so it does not count towards your 3 free sites.', 'hera-site-monitor' ) : esc_html_e( 'HeraPress sees this as a local or staging site.', 'hera-site-monitor' );
			}
			?>
		</p>
		<?php
		$hsmon_history = $hsmon_monitor ? HSMON_Overview::history_link( $hsmon_monitor ) : '';
		$hsmon_report  = $hsmon_monitor ? $hsmon_monitor['report_url'] : '';
		?>
		<?php if ( '' !== $hsmon_history && HSMON_Overview::free_plan( $hsmon_monitor ) ) : ?>
			<p class="hsmon-hub__meta hsmon-hub__plan">
				<?php
				/* translators: %s: number of days. */
				echo esc_html( sprintf( _n( 'The free plan keeps %s day of history. Paid HeraPress plans keep more.', 'The free plan keeps %s days of history. Paid HeraPress plans keep more.', $hsmon_monitor['history_days'], 'hera-site-monitor' ), number_format_i18n( $hsmon_monitor['history_days'] ) ) );
				?>
				<?php if ( '' !== $hsmon_monitor['plans_url'] ) : ?>
					<a class="hsmon-hub__plans" href="<?php echo esc_url( $hsmon_monitor['plans_url'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See plans', 'hera-site-monitor' ); ?><svg class="hsmon-newtab" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true" focusable="false"><path d="M4.5 2.5h-2v7h7v-2M7 2.5h2.5V5M9.5 2.5 5.5 6.5" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'hera-site-monitor' ); ?></span></a>
				<?php endif; ?>
			</p>
		<?php endif; ?>
		<p class="hsmon-hub__actions">
			<a class="button button-primary" href="<?php echo esc_url( $hsmon_board ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open your HeraPress dashboard', 'hera-site-monitor' ); ?></a>
			<?php if ( '' !== $hsmon_history ) : ?>
				<a class="hsmon-hub__history" href="<?php echo esc_url( $hsmon_history ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See history', 'hera-site-monitor' ); ?><svg class="hsmon-newtab" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true" focusable="false"><path d="M4.5 2.5h-2v7h7v-2M7 2.5h2.5V5M9.5 2.5 5.5 6.5" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'hera-site-monitor' ); ?></span></a>
			<?php endif; ?>
			<?php if ( '' !== $hsmon_report ) : ?>
				<a class="hsmon-hub__report" href="<?php echo esc_url( $hsmon_report ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'See report', 'hera-site-monitor' ); ?><svg class="hsmon-newtab" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true" focusable="false"><path d="M4.5 2.5h-2v7h7v-2M7 2.5h2.5V5M9.5 2.5 5.5 6.5" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'hera-site-monitor' ); ?></span></a>
			<?php endif; ?>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . HSMON_Admin::SETTINGS_PAGE ) ); ?>"><?php esc_html_e( 'Connection settings', 'hera-site-monitor' ); ?></a>
		</p>
	<?php else : ?>
		<?php if ( isset( $hsmon_hub['ended_by'] ) && 'hub' === $hsmon_hub['ended_by'] ) : ?>
			<p class="hsmon-hub__ended"><?php esc_html_e( "HeraPress ended this site's connection: it was disconnected from the HeraPress dashboard, or HeraPress had not heard from it for 30 days. Connect again to resume.", 'hera-site-monitor' ); ?></p>
		<?php endif; ?>
		<h2><span class="hsmon-mark hsmon-mark--small" aria-hidden="true"></span><?php esc_html_e( 'See your site from outside', 'hera-site-monitor' ); ?></h2>
		<?php if ( ! $hsmon_folded ) : ?>
			<p><?php esc_html_e( 'Hera Site Monitor sees problems from inside your site. It cannot tell you when the server is down, or how a page looks on a phone. A free HeraPress account adds what only an outside check can see:', 'hera-site-monitor' ); ?></p>
			<ul class="hsmon-benefits">
				<li><span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span><span><strong><?php esc_html_e( 'Uptime from outside', 'hera-site-monitor' ); ?></strong> <?php esc_html_e( 'every 5 minutes, checked twice before you hear about it.', 'hera-site-monitor' ); ?></span></li>
				<li><span class="dashicons dashicons-camera" aria-hidden="true"></span><span><strong><?php esc_html_e( 'Daily screenshots', 'hera-site-monitor' ); ?></strong> <?php esc_html_e( 'of the home page on desktop and mobile, with changed areas boxed.', 'hera-site-monitor' ); ?></span></li>
				<li><span class="dashicons dashicons-email-alt" aria-hidden="true"></span><span><strong><?php esc_html_e( 'Alerts by email', 'hera-site-monitor' ); ?></strong> <?php esc_html_e( 'when the site goes down, a fatal error happens or a page breaks, and 7 days of history.', 'hera-site-monitor' ); ?></span></li>
			</ul>
			<figure class="hsmon-example">
				<img src="<?php echo esc_url( HSMON_PLUGIN_URL . 'admin/images/example-visual-check.svg' ); ?>" width="600" height="330" alt="<?php esc_attr_e( 'Example of a visual check: the approved look of a page beside today\'s capture, with the changed areas boxed in red.', 'hera-site-monitor' ); ?>" />
				<figcaption><?php esc_html_e( 'Example from a demo site, not your site.', 'hera-site-monitor' ); ?></figcaption>
			</figure>
		<?php endif; ?>
		<div class="hsmon-hub__actions">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( HSMON_Connection::CONNECT_ACTION ); ?>" />
				<?php wp_nonce_field( HSMON_Connection::CONNECT_ACTION ); ?>
				<?php submit_button( __( 'Connect to HeraPress', 'hera-site-monitor' ), 'primary', 'hsmon-connect', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="hsmon-fold">
				<input type="hidden" name="action" value="<?php echo esc_attr( HSMON_Admin::CARD_ACTION ); ?>" />
				<input type="hidden" name="hsmon_fold" value="<?php echo $hsmon_folded ? '0' : '1'; ?>" />
				<?php wp_nonce_field( HSMON_Admin::CARD_ACTION ); ?>
				<button type="submit" class="button-link"><?php echo $hsmon_folded ? esc_html__( 'Show what HeraPress adds', 'hera-site-monitor' ) : esc_html__( 'Maybe later', 'hera-site-monitor' ); ?></button>
			</form>
		</div>
		<p class="description">
			<?php esc_html_e( "Free for up to 3 sites; local and staging sites don't count. Nothing is sent until you connect.", 'hera-site-monitor' ); ?>
			<a href="https://herapress.com/docs/site-monitor-connect-to-herapress/" target="_blank" rel="noopener"><?php esc_html_e( 'What is sent', 'hera-site-monitor' ); ?></a>
		</p>
	<?php endif; ?>
</section>
