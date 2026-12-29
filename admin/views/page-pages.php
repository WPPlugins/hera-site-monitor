<?php
/**
 * The Page checks screen: every page on the list across the full width, with
 * its last 24 results, its status code, its load times and everything found.
 *
 * Expects $hsmon (from HSMON_Overview::build_pages()) and $hsmon_waiting.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

$hsmon_notice = HSMON_Admin::current_notice();
$hsmon_labels = array(
	'ok'        => 'ok',
	'broken'    => 'critical',
	'problem'   => 'warning',
	'unchecked' => 'off',
	'pending'   => 'off',
);
$hsmon_count  = function ( $state ) use ( $hsmon ) {
	return isset( $hsmon['counts'][ $state ] ) ? (int) $hsmon['counts'][ $state ] : 0;
};
$hsmon_secs   = function ( $ms ) {
	/* translators: %s: seconds, such as 0.42. */
	return sprintf( __( '%s s', 'hera-site-monitor' ), number_format_i18n( $ms / 1000, 2 ) );
};
?>
<div class="wrap hsmon-wrap">
	<?php
	$hsmon_head = array(
		'screen' => HSMON_Admin::PAGES_PAGE,
		'title'  => __( 'Page checks', 'hera-site-monitor' ),
		'check'  => true,
		'help'   => 'https://herapress.com/docs/site-monitor-page-checks/',
	);
	require HSMON_PLUGIN_DIR . 'admin/views/part-head.php';
	?>

	<?php if ( $hsmon_notice ) : ?>
		<div class="notice notice-<?php echo esc_attr( $hsmon_notice[0] ); ?> is-dismissible"><p><?php echo esc_html( $hsmon_notice[1] ); ?><?php HSMON_Admin::notice_link( $hsmon_notice ); ?></p></div>
	<?php endif; ?>

	<div class="hsmon-stats">
		<div class="hsmon-stat">
			<span class="hsmon-stat__value"><?php echo esc_html( number_format_i18n( count( $hsmon['pages'] ) ) ); ?></span>
			<span class="hsmon-stat__label"><?php echo esc_html( _n( 'page on the list', 'pages on the list', count( $hsmon['pages'] ), 'hera-site-monitor' ) ); ?></span>
		</div>
		<div class="hsmon-stat hsmon-stat--ok">
			<span class="hsmon-stat__value"><?php echo esc_html( number_format_i18n( $hsmon_count( 'ok' ) ) ); ?></span>
			<span class="hsmon-stat__label"><?php esc_html_e( 'OK', 'hera-site-monitor' ); ?></span>
		</div>
		<div class="hsmon-stat hsmon-stat--critical">
			<span class="hsmon-stat__value"><?php echo esc_html( number_format_i18n( $hsmon_count( 'broken' ) + $hsmon_count( 'problem' ) ) ); ?></span>
			<span class="hsmon-stat__label"><?php esc_html_e( 'With a problem', 'hera-site-monitor' ); ?></span>
		</div>
		<div class="hsmon-stat">
			<span class="hsmon-stat__value"><?php echo esc_html( number_format_i18n( $hsmon_count( 'unchecked' ) ) ); ?></span>
			<span class="hsmon-stat__label"><?php esc_html_e( 'Could not check', 'hera-site-monitor' ); ?></span>
		</div>
		<div class="hsmon-stat">
			<span class="hsmon-stat__value"><?php echo esc_html( number_format_i18n( $hsmon['checks'] ) ); ?></span>
			<span class="hsmon-stat__label"><?php esc_html_e( 'Checks this week', 'hera-site-monitor' ); ?></span>
		</div>
	</div>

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
		<?php if ( $hsmon_waiting ) : ?>
			<span class="hsmon-waiting" role="status"><?php esc_html_e( 'This screen shows the results by itself once the check has run.', 'hera-site-monitor' ); ?></span>
		<?php endif; ?>
	</p>

	<section class="hsmon-panel" id="hsmon-pages">
		<header class="hsmon-panel__head">
			<h2><?php esc_html_e( 'Pages on the list', 'hera-site-monitor' ); ?></h2>
			<a class="button button-small hsmon-panel__meta" href="<?php echo esc_url( admin_url( 'admin.php?page=' . HSMON_Admin::SETTINGS_PAGE ) ); ?>"><?php esc_html_e( 'Choose pages', 'hera-site-monitor' ); ?></a>
		</header>
		<div class="hsmon-table-wrap">
			<table class="widefat striped hsmon-table hsmon-pages">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Page', 'hera-site-monitor' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Result', 'hera-site-monitor' ); ?></th>
						<th scope="col" class="num"><?php esc_html_e( 'Status code', 'hera-site-monitor' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Last 24 checks', 'hera-site-monitor' ); ?></th>
						<th scope="col" class="num"><?php esc_html_e( 'Load time', 'hera-site-monitor' ); ?></th>
						<th scope="col"><?php esc_html_e( 'What was found', 'hera-site-monitor' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $hsmon['pages'] as $hsmon_row ) : ?>
						<?php
						$hsmon_history = str_pad( $hsmon_row['history'], HSMON_Page_Check::HISTORY_SIZE, '-', STR_PAD_LEFT );
						$hsmon_tally   = count_chars( $hsmon_row['history'], 1 );
						?>
						<tr>
							<td>
								<a href="<?php echo esc_url( $hsmon_row['url'] ); ?>"><?php echo esc_html( $hsmon_row['path'] ); ?></a>
								<?php if ( '' !== $hsmon_row['landing'] ) : ?>
									<span class="hsmon-landing"><?php echo esc_html( $hsmon_row['landing'] ); ?></span>
								<?php endif; ?>
							</td>
							<td><span class="hsmon-label hsmon-label--<?php echo esc_attr( $hsmon_labels[ $hsmon_row['state'] ] ); ?>" data-state="<?php echo esc_attr( $hsmon_row['state'] ); ?>"><?php echo esc_html( $hsmon_row['word'] ); ?></span></td>
							<td class="num">
								<?php if ( 'pending' !== $hsmon_row['state'] ) : ?>
									<?php echo $hsmon_row['code'] ? esc_html( $hsmon_row['code'] ) : '<span class="hsmon-faint">' . esc_html__( 'No answer', 'hera-site-monitor' ) . '</span>'; ?>
								<?php endif; ?>
							</td>
							<td>
								<span class="hsmon-strip" role="img" aria-label="<?php echo esc_attr( sprintf( /* translators: 1: checks that passed, 2: checks with a problem, 3: checks that could not run. */ __( '%1$s OK, %2$s with a problem, %3$s could not run', 'hera-site-monitor' ), number_format_i18n( isset( $hsmon_tally[111] ) ? $hsmon_tally[111] : 0 ), number_format_i18n( ( isset( $hsmon_tally[119] ) ? $hsmon_tally[119] : 0 ) + ( isset( $hsmon_tally[120] ) ? $hsmon_tally[120] : 0 ) ), number_format_i18n( isset( $hsmon_tally[117] ) ? $hsmon_tally[117] : 0 ) ) ); ?>">
									<?php foreach ( str_split( $hsmon_history ) as $hsmon_letter ) : ?>
										<i class="hsmon-strip__<?php echo esc_attr( '-' === $hsmon_letter ? 'none' : $hsmon_letter ); ?>"></i>
									<?php endforeach; ?>
								</span>
							</td>
							<td class="num hsmon-times">
								<?php if ( $hsmon_row['ms'] ) : ?>
									<strong><?php echo esc_html( $hsmon_secs( $hsmon_row['ms'] ) ); ?></strong>
									<?php if ( $hsmon_row['times']['count'] > 1 ) : ?>
										<?php /* translators: 1: average load time, 2: slowest load time. */ ?>
										<span class="hsmon-times__more"><?php echo esc_html( sprintf( __( 'avg %1$s · max %2$s', 'hera-site-monitor' ), $hsmon_secs( $hsmon_row['times']['average'] ), $hsmon_secs( $hsmon_row['times']['slowest'] ) ) ); ?></span>
									<?php endif; ?>
								<?php else : ?>
									<span class="hsmon-faint"><?php esc_html_e( 'Not measured', 'hera-site-monitor' ); ?></span>
								<?php endif; ?>
							</td>
							<td class="hsmon-found">
								<?php if ( $hsmon_row['found'] ) : ?>
									<?php foreach ( $hsmon_row['found'] as $hsmon_line ) : ?>
										<p><strong><?php echo esc_html( $hsmon_line['label'] ); ?>.</strong> <?php echo esc_html( $hsmon_line['text'] ); ?><?php HSMON_Admin::help_link( $hsmon_line['help'] ); ?></p>
									<?php endforeach; ?>
								<?php elseif ( 'pending' === $hsmon_row['state'] ) : ?>
									<span class="hsmon-faint"><?php echo esc_html( $hsmon_row['details'] ); ?></span>
								<?php else : ?>
									<span class="hsmon-faint"><?php esc_html_e( 'Nothing wrong found.', 'hera-site-monitor' ); ?></span>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<p class="hsmon-legend">
			<span><i class="hsmon-strip__o"></i><?php esc_html_e( 'OK', 'hera-site-monitor' ); ?></span>
			<span><i class="hsmon-strip__w"></i><?php esc_html_e( 'Problem found', 'hera-site-monitor' ); ?></span>
			<span><i class="hsmon-strip__x"></i><?php esc_html_e( 'Broken', 'hera-site-monitor' ); ?></span>
			<span><i class="hsmon-strip__u"></i><?php esc_html_e( 'Could not check', 'hera-site-monitor' ); ?></span>
			<span class="hsmon-faint"><?php esc_html_e( 'One mark per check, the oldest on the left.', 'hera-site-monitor' ); ?></span>
		</p>
	</section>
</div>
