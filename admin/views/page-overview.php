<?php
/**
 * The Site Monitor screen: a status word and a sentence, a tile for each
 * thing watched with a way to the screen that shows it in full, the
 * Screenshots card once the site is connected, the problems as a table and
 * the HeraPress card.
 *
 * Expects $hsmon (from HSMON_Overview::build()) and $hsmon_waiting (whether
 * the screen shows the next check's results by itself).
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

$hsmon_notice = HSMON_Admin::current_notice();
$hsmon_words  = array(
	'critical' => __( 'Critical', 'hera-site-monitor' ),
	'warning'  => __( 'Worth a look', 'hera-site-monitor' ),
	'ok'       => __( 'OK', 'hera-site-monitor' ),
);
$hsmon_base   = admin_url( 'admin.php?page=' . HSMON_Admin::PAGE );
?>
<div class="wrap hsmon-wrap">
	<?php
	$hsmon_head = array(
		'screen' => HSMON_Admin::PAGE,
		'title'  => __( 'Site Monitor', 'hera-site-monitor' ),
		'status' => $hsmon['status'],
		'check'  => true,
		'help'   => 'https://herapress.com/docs/site-monitor-overview-screen/',
	);
	require HSMON_PLUGIN_DIR . 'admin/views/part-head.php';
	?>

	<?php if ( $hsmon_notice ) : ?>
		<div class="notice notice-<?php echo esc_attr( $hsmon_notice[0] ); ?> is-dismissible"><p><?php echo esc_html( $hsmon_notice[1] ); ?><?php HSMON_Admin::notice_link( $hsmon_notice ); ?></p></div>
	<?php endif; ?>

	<div class="hsmon-verdict hsmon-verdict--<?php echo esc_attr( $hsmon['status']['state'] ); ?>">
		<p class="hsmon-verdict__say"><?php echo esc_html( $hsmon['verdict'] ); ?><?php HSMON_Admin::help_link( $hsmon['verdict_help'] ); ?></p>
		<p class="hsmon-rhythm">
			<span>
			<?php
			if ( $hsmon['checked_at'] ) {
				/* translators: %s: how long ago, such as "5 mins ago". */
				echo esc_html( sprintf( __( 'Pages checked %s.', 'hera-site-monitor' ), HSMON_Admin::time_ago( gmdate( 'Y-m-d H:i:s', $hsmon['checked_at'] ) ) ) );
			} else {
				esc_html_e( 'Not checked yet: the first check runs by itself, or you can run it now.', 'hera-site-monitor' );
			}
			echo ' ';
			if ( $hsmon['next'] && $hsmon['next'] <= time() ) {
				defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? esc_html_e( 'The next check is due. WP-Cron is switched off on this site, so it runs when a task on the server runs WordPress\'s scheduled tasks.', 'hera-site-monitor' ) : esc_html_e( 'The next check is due and runs at the next visit to the site.', 'hera-site-monitor' );
			} elseif ( $hsmon['next'] ) {
				/* translators: %s: a span of time, such as "35 mins". */
				echo esc_html( sprintf( __( 'Next check in about %s.', 'hera-site-monitor' ), human_time_diff( time(), $hsmon['next'] ) ) );
			}
			?>
			</span>
			<span>
			<?php
			if ( ! HSMON_Connection::is_connected() ) {
				esc_html_e( 'Not watched from outside.', 'hera-site-monitor' );
			} elseif ( HSMON_Connection::moved() ) {
				esc_html_e( 'A copy of another site: it sends HeraPress nothing.', 'hera-site-monitor' );
			} elseif ( HSMON_Connection::is_local() ) {
				esc_html_e( 'Alerts by HeraPress. Local sites are not watched from outside.', 'hera-site-monitor' );
			} elseif ( ! $hsmon['outside']['current'] ) {
				echo esc_html( HSMON_Overview::stale_note( $hsmon['outside']['fresh'] ) );
			} else {
				esc_html_e( 'Watched from outside by HeraPress.', 'hera-site-monitor' );
			}
			?>
			</span>
			<?php if ( $hsmon_waiting ) : ?>
				<span class="hsmon-waiting" role="status"><?php esc_html_e( 'This screen shows the results by itself once the check has run.', 'hera-site-monitor' ); ?></span>
			<?php endif; ?>
		</p>
	</div>

	<div class="hsmon-grid">
		<?php foreach ( $hsmon['tiles'] as $hsmon_tile ) : ?>
			<div class="hsmon-tile hsmon-tile--<?php echo esc_attr( $hsmon_tile['state'] ); ?>" data-tile="<?php echo esc_attr( $hsmon_tile['key'] ); ?>">
				<div class="hsmon-tile__top">
					<span class="hsmon-tile__title"><?php echo esc_html( $hsmon_tile['title'] ); ?></span>
					<?php if ( isset( $hsmon_tile['word'] ) || isset( $hsmon_words[ $hsmon_tile['state'] ] ) ) : ?>
						<span class="hsmon-label hsmon-label--<?php echo esc_attr( $hsmon_tile['state'] ); ?>"><?php echo esc_html( isset( $hsmon_tile['word'] ) ? $hsmon_tile['word'] : $hsmon_words[ $hsmon_tile['state'] ] ); ?></span>
					<?php endif; ?>
				</div>
				<div class="hsmon-tile__value"><?php echo esc_html( $hsmon_tile['value'] ); ?></div>
				<?php if ( '' !== $hsmon_tile['note'] ) : ?>
					<p class="hsmon-tile__note"><?php echo esc_html( $hsmon_tile['note'] ); ?></p>
				<?php endif; ?>
				<?php if ( $hsmon_tile['bars'] ) : ?>
					<?php $hsmon_max = max( 1, max( $hsmon_tile['bars'] ) ); ?>
					<span class="hsmon-bars" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: seven numbers, one per day, such as "0, 2, 1". */ __( 'Per day, the last 7 days: %s', 'hera-site-monitor' ), implode( ', ', array_map( 'number_format_i18n', $hsmon_tile['bars'] ) ) ) ); ?>">
						<?php foreach ( $hsmon_tile['bars'] as $hsmon_bar ) : ?>
							<i class="<?php echo $hsmon_bar ? 'is-set' : ''; ?>" style="<?php echo esc_attr( 'height:' . max( 3, (int) round( 24 * $hsmon_bar / $hsmon_max ) ) . 'px' ); ?>"></i>
						<?php endforeach; ?>
					</span>
				<?php endif; ?>
				<?php if ( $hsmon_tile['link'] ) : ?>
					<a class="button button-primary button-small hsmon-tile__link" href="<?php echo esc_url( $hsmon_tile['link'][0] ); ?>"<?php echo 0 === strpos( $hsmon_tile['link'][0], 'http' ) && false === strpos( $hsmon_tile['link'][0], admin_url() ) ? ' target="_blank" rel="noopener"' : ''; ?>><?php echo esc_html( $hsmon_tile['link'][1] ); ?></a>
				<?php endif; ?>
				<?php if ( $hsmon_tile['extra'] ) : ?>
					<p class="hsmon-tile__extra">
						<?php echo esc_html( $hsmon_tile['extra'][0] ); ?>
						<?php if ( ! empty( $hsmon_tile['extra'][2] ) ) : ?>
							<span class="hsmon-label hsmon-label--<?php echo esc_attr( $hsmon_tile['extra'][2][1] ); ?>"><?php echo esc_html( $hsmon_tile['extra'][2][0] ); ?></span>
						<?php endif; ?>
						<?php if ( $hsmon_tile['extra'][1] ) : ?>
							· <a href="<?php echo esc_url( $hsmon_tile['extra'][1][0] ); ?>"<?php echo 0 === strpos( $hsmon_tile['extra'][1][0], 'http' ) && false === strpos( $hsmon_tile['extra'][1][0], admin_url() ) ? ' target="_blank" rel="noopener"' : ''; ?>><?php echo esc_html( $hsmon_tile['extra'][1][1] ); ?></a>
						<?php endif; ?>
					</p>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>

		<?php if ( null !== $hsmon['shots'] ) : ?>
			<?php
			$hsmon_card = $hsmon['shots'];
			require HSMON_PLUGIN_DIR . 'admin/views/part-shots.php';
			?>
		<?php endif; ?>

		<section class="hsmon-panel hsmon-grid__wide" id="hsmon-problems">
			<header class="hsmon-panel__head">
				<h2><?php esc_html_e( 'Problems', 'hera-site-monitor' ); ?></h2>
			</header>
			<ul class="subsubsub hsmon-views">
				<?php
				$hsmon_view_labels = array(
					/* translators: %s: number of problems. */
					'attention' => __( 'Open (%s)', 'hera-site-monitor' ),
					/* translators: %s: number of problems. */
					'ignored'   => __( 'Ignored (%s)', 'hera-site-monitor' ),
					/* translators: %s: number of problems. */
					'fixed'     => __( 'Fixed in the last 7 days (%s)', 'hera-site-monitor' ),
				);
				foreach ( $hsmon_view_labels as $hsmon_view => $hsmon_label ) :
					?>
					<li><a href="<?php echo esc_url( add_query_arg( 'hsmon_view', $hsmon_view, $hsmon_base ) . '#hsmon-problems' ); ?>"<?php echo $hsmon['view'] === $hsmon_view ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( sprintf( $hsmon_label, number_format_i18n( $hsmon['counts'][ $hsmon_view ] ) ) ); ?></a></li>
				<?php endforeach; ?>
			</ul>

			<?php if ( empty( $hsmon['problems'] ) ) : ?>
				<p class="hsmon-empty">
					<?php
					if ( 'ignored' === $hsmon['view'] ) {
						esc_html_e( 'No problem is ignored. A problem you ignore comes back here only if it gets worse.', 'hera-site-monitor' );
					} elseif ( 'fixed' === $hsmon['view'] ) {
						esc_html_e( 'Nothing was fixed in the last 7 days.', 'hera-site-monitor' );
					} else {
						esc_html_e( 'Nothing to report. Problems found on this site are listed here, with what went wrong, where it came from and how often it happened.', 'hera-site-monitor' );
					}
					?>
				</p>
			<?php else : ?>
				<table class="widefat hsmon-table hsmon-problems">
					<thead>
						<tr>
							<th scope="col" class="hsmon-col-severity"><?php esc_html_e( 'Severity', 'hera-site-monitor' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Problem', 'hera-site-monitor' ); ?></th>
							<th scope="col" class="num"><?php esc_html_e( 'Times', 'hera-site-monitor' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Last seen', 'hera-site-monitor' ); ?></th>
							<th scope="col" class="hsmon-col-actions"><span class="screen-reader-text"><?php esc_html_e( 'Actions', 'hera-site-monitor' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $hsmon['problems'] as $hsmon_problem ) : ?>
							<tr class="hsmon-problem hsmon-problem--<?php echo esc_attr( $hsmon_problem['severity'] ); ?>">
								<td><span class="hsmon-label hsmon-label--<?php echo esc_attr( $hsmon_problem['severity'] ); ?>"><?php echo esc_html( HSMON_Admin::severity_label( $hsmon_problem['severity'] ) ); ?></span></td>
								<td class="hsmon-problem__main">
									<strong class="hsmon-problem__title"><?php echo esc_html( $hsmon_problem['title'] ); ?></strong>
									<span class="hsmon-problem__meta"><?php echo esc_html( $hsmon_problem['source'] . ' · ' . $hsmon_problem['state'] ); ?></span>
									<?php if ( '' !== $hsmon_problem['cause'] ) : ?>
										<span class="hsmon-cause"><?php echo esc_html( $hsmon_problem['cause'] ); ?></span>
									<?php endif; ?>
									<?php if ( $hsmon_problem['quiet'] ) : ?>
										<span class="hsmon-quiet"><?php esc_html_e( 'It no longer counts in the status at the top. If it is solved, choose Mark as fixed under Actions.', 'hera-site-monitor' ); ?></span>
									<?php endif; ?>
									<details class="hsmon-more">
										<summary><?php esc_html_e( 'Details', 'hera-site-monitor' ); ?></summary>
										<p class="hsmon-message"><?php echo esc_html( $hsmon_problem['summary'] ); ?></p>
										<?php if ( '' !== $hsmon_problem['location'] ) : ?>
											<p class="hsmon-location"><?php echo esc_html( $hsmon_problem['location'] ); ?></p>
										<?php endif; ?>
										<?php if ( '' !== $hsmon_problem['why'] ) : ?>
											<p><strong><?php esc_html_e( 'Why it matters:', 'hera-site-monitor' ); ?></strong> <?php echo esc_html( $hsmon_problem['why'] ); ?></p>
										<?php endif; ?>
										<?php if ( '' !== $hsmon_problem['how'] ) : ?>
											<p><strong><?php esc_html_e( 'What to do:', 'hera-site-monitor' ); ?></strong> <?php echo esc_html( $hsmon_problem['how'] ); ?><?php HSMON_Admin::help_link( $hsmon_problem['help'] ); ?></p>
										<?php endif; ?>
										<?php /* translators: %s: how long ago, such as "5 mins ago". */ ?>
										<p class="hsmon-faint"><?php echo esc_html( sprintf( __( 'First seen %s.', 'hera-site-monitor' ), $hsmon_problem['first_seen'] ) ); ?></p>
									</details>
								</td>
								<td class="num"><?php echo esc_html( number_format_i18n( $hsmon_problem['times'] ) ); ?></td>
								<td class="hsmon-nowrap"><?php echo esc_html( $hsmon_problem['last_seen'] ); ?></td>
								<td class="hsmon-col-actions">
									<?php if ( ! $hsmon_problem['resolved'] ) : ?>
										<details class="hsmon-menu">
											<summary class="button button-small"><?php esc_html_e( 'Actions', 'hera-site-monitor' ); ?></summary>
											<div class="hsmon-menu__list">
												<?php if ( $hsmon_problem['open'] ) : ?>
													<a class="hsmon-menu__item" href="<?php echo esc_url( $hsmon_problem['open'][0] ); ?>"><?php echo esc_html( $hsmon_problem['open'][1] ); ?></a>
												<?php endif; ?>
												<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="hsmon-resolve">
													<input type="hidden" name="action" value="<?php echo esc_attr( HSMON_Admin::RESOLVE_ACTION ); ?>" />
													<input type="hidden" name="hsmon_event" value="<?php echo esc_attr( $hsmon_problem['id'] ); ?>" />
													<?php wp_nonce_field( HSMON_Admin::RESOLVE_ACTION . '_' . $hsmon_problem['id'] ); ?>
													<button type="submit" class="hsmon-menu__item" title="<?php esc_attr_e( 'If it happens again, it comes back to the list as "Back again".', 'hera-site-monitor' ); ?>"><?php esc_html_e( 'Mark as fixed', 'hera-site-monitor' ); ?></button>
												</form>
												<?php $hsmon_ignore = $hsmon_problem['ignored'] && 'ignored' === $hsmon['view'] ? HSMON_Admin::UNIGNORE_ACTION : HSMON_Admin::IGNORE_ACTION; ?>
												<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="hsmon-ignore">
													<input type="hidden" name="action" value="<?php echo esc_attr( $hsmon_ignore ); ?>" />
													<input type="hidden" name="hsmon_event" value="<?php echo esc_attr( $hsmon_problem['id'] ); ?>" />
													<?php wp_nonce_field( $hsmon_ignore . '_' . $hsmon_problem['id'] ); ?>
													<button type="submit" class="hsmon-menu__item"><?php echo HSMON_Admin::IGNORE_ACTION === $hsmon_ignore ? esc_html__( 'Ignore until it gets worse', 'hera-site-monitor' ) : esc_html__( 'Stop ignoring', 'hera-site-monitor' ); ?></button>
												</form>
											</div>
										</details>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
				<?php HSMON_Admin::pager( $hsmon['pager'], add_query_arg( 'hsmon_view', $hsmon['view'], $hsmon_base ), '#hsmon-problems' ); ?>
			<?php endif; ?>
		</section>

		<div class="hsmon-grid__side">
			<?php require HSMON_PLUGIN_DIR . 'admin/views/part-hub.php'; ?>
		</div>
	</div>
</div>
