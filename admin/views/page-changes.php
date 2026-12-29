<?php
/**
 * The Changes screen: every update, activation, theme switch and PHP version
 * change on record, newest first by day, each with the problems that started
 * within the hour after it.
 *
 * Expects $hsmon (from HSMON_Overview::build_changes()).
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

$hsmon_base = admin_url( 'admin.php?page=' . HSMON_Admin::CHANGES_PAGE );
?>
<div class="wrap hsmon-wrap">
	<?php
	$hsmon_head = array(
		'screen' => HSMON_Admin::CHANGES_PAGE,
		'title'  => __( 'Changes', 'hera-site-monitor' ),
		'help'   => 'https://herapress.com/docs/site-monitor-changes-and-updates/',
	);
	require HSMON_PLUGIN_DIR . 'admin/views/part-head.php';
	?>

	<div class="hsmon-stats">
		<div class="hsmon-stat">
			<span class="hsmon-stat__value"><?php echo esc_html( number_format_i18n( $hsmon['total'] ) ); ?></span>
			<span class="hsmon-stat__label"><?php esc_html_e( 'Changes on record', 'hera-site-monitor' ); ?></span>
		</div>
		<div class="hsmon-stat">
			<span class="hsmon-stat__value"><?php echo esc_html( number_format_i18n( $hsmon['week'] ) ); ?></span>
			<span class="hsmon-stat__label"><?php esc_html_e( 'In the last 7 days', 'hera-site-monitor' ); ?></span>
		</div>
		<div class="hsmon-stat<?php echo $hsmon['followed'] ? ' hsmon-stat--critical' : ' hsmon-stat--ok'; ?>">
			<span class="hsmon-stat__value"><?php echo esc_html( number_format_i18n( $hsmon['followed'] ) ); ?></span>
			<span class="hsmon-stat__label"><?php esc_html_e( 'Followed by a problem', 'hera-site-monitor' ); ?></span>
		</div>
	</div>

	<section class="hsmon-panel" id="hsmon-changes">
		<header class="hsmon-panel__head">
			<h2><?php esc_html_e( 'What changed, and what followed', 'hera-site-monitor' ); ?></h2>
		</header>
		<?php if ( ! $hsmon['total'] ) : ?>
			<p class="hsmon-empty"><?php esc_html_e( 'No change on record yet. Updates, activated or deactivated plugins, theme switches and PHP version changes are listed here as they happen.', 'hera-site-monitor' ); ?></p>
		<?php else : ?>
			<ul class="subsubsub hsmon-views">
				<?php /* translators: %s: number of changes. */ ?>
				<li><a href="<?php echo esc_url( $hsmon_base ); ?>"<?php echo 'all' === $hsmon['view'] ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( sprintf( __( 'All (%s)', 'hera-site-monitor' ), number_format_i18n( $hsmon['total'] ) ) ); ?></a> |</li>
				<?php /* translators: %s: number of changes. */ ?>
				<li><a href="<?php echo esc_url( add_query_arg( 'hsmon_view', 'followed', $hsmon_base ) ); ?>"<?php echo 'followed' === $hsmon['view'] ? ' class="current" aria-current="page"' : ''; ?>><?php echo esc_html( sprintf( __( 'Followed by a problem (%s)', 'hera-site-monitor' ), number_format_i18n( $hsmon['followed'] ) ) ); ?></a></li>
			</ul>
		<?php endif; ?>

		<?php if ( $hsmon['total'] && ! $hsmon['entries'] ) : ?>
			<p class="hsmon-empty"><?php esc_html_e( 'No problem started within an hour after any change on record.', 'hera-site-monitor' ); ?></p>
		<?php elseif ( $hsmon['entries'] ) : ?>
			<ol class="hsmon-log">
				<?php
				$hsmon_day = '';
				foreach ( $hsmon['entries'] as $hsmon_entry ) :
					$hsmon_this_day = wp_date( 'Y-m-d', $hsmon_entry['when'] );
					if ( $hsmon_this_day !== $hsmon_day ) :
						$hsmon_day = $hsmon_this_day;
						?>
						<li class="hsmon-log__day"><?php echo esc_html( HSMON_Overview::day( $hsmon_entry['when'] ) ); ?></li>
					<?php endif; ?>
					<?php $hsmon_worst = in_array( 'critical', wp_list_pluck( $hsmon_entry['problems'], 'severity' ), true ) ? 'critical' : 'warning'; ?>
					<li class="hsmon-log__change<?php echo $hsmon_entry['problems'] ? ' hsmon-change hsmon-change--' . esc_attr( $hsmon_worst ) : ''; ?>">
						<div class="hsmon-change__body">
							<span class="hsmon-change__text"><?php echo esc_html( $hsmon_entry['text'] ); ?></span>
							<time class="hsmon-change__when" datetime="<?php echo esc_attr( gmdate( 'c', $hsmon_entry['when'] ) ); ?>"><?php echo esc_html( wp_date( get_option( 'time_format' ), $hsmon_entry['when'] ) ); ?></time>
							<?php if ( $hsmon_entry['problems'] ) : ?>
								<ol class="hsmon-ev__after">
									<?php foreach ( $hsmon_entry['problems'] as $hsmon_after ) : ?>
										<?php
										$hsmon_after_time = strtotime( $hsmon_after['first_seen'] . ' UTC' );
										if ( null !== $hsmon_after['resolved_at'] ) {
											$hsmon_after_state = __( 'fixed', 'hera-site-monitor' );
										} elseif ( null !== $hsmon_after['ignored_at'] ) {
											$hsmon_after_state = __( 'ignored', 'hera-site-monitor' );
										} else {
											$hsmon_after_state = __( 'open', 'hera-site-monitor' );
										}
										?>
										<li class="hsmon-after">
											<span class="hsmon-label hsmon-label--<?php echo esc_attr( $hsmon_after['severity'] ); ?>"><?php echo esc_html( HSMON_Admin::severity_label( $hsmon_after['severity'] ) ); ?></span>
											<span>
												<?php /* translators: %s: a span of time, such as "2 mins". */ ?>
												<time class="hsmon-after__gap" datetime="<?php echo esc_attr( gmdate( 'c', $hsmon_after_time ) ); ?>"><?php echo esc_html( sprintf( __( '%s later:', 'hera-site-monitor' ), human_time_diff( $hsmon_entry['when'], $hsmon_after_time ) ) ); ?></time>
												<?php /* translators: 1: a problem in a few words, 2: number of times, 3: open, fixed or ignored. */ ?>
												<?php echo esc_html( sprintf( _n( '%1$s, %2$s time, %3$s', '%1$s, %2$s times, %3$s', (int) $hsmon_after['occurrences'], 'hera-site-monitor' ), HSMON_Overview::headline( $hsmon_after ), number_format_i18n( (int) $hsmon_after['occurrences'] ), $hsmon_after_state ) ); ?>
											</span>
										</li>
									<?php endforeach; ?>
								</ol>
							<?php endif; ?>
						</div>
					</li>
				<?php endforeach; ?>
			</ol>
			<?php HSMON_Admin::pager( $hsmon['pager'], 'followed' === $hsmon['view'] ? add_query_arg( 'hsmon_view', 'followed', $hsmon_base ) : $hsmon_base, '#hsmon-changes' ); ?>
			<?php /* translators: %s: number of changes kept. */ ?>
			<p class="hsmon-legend hsmon-faint"><?php echo esc_html( sprintf( __( 'The last %s changes are kept. A problem is listed under a change when it started within the hour after it.', 'hera-site-monitor' ), number_format_i18n( HSMON_Changes::LOG_SIZE ) ) ); ?></p>
		<?php endif; ?>
	</section>
</div>
