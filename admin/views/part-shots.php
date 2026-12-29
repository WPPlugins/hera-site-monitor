<?php
/**
 * The Screenshots card under the tiles: HeraPress's latest captures of the
 * home page, one device at a time under a Desktop and a Mobile tab, with the
 * details on the left and the device frame on the right, and Take new
 * screenshots. Without JavaScript the tabs stay hidden and both devices show,
 * one after the other; hsmon-shots.js makes them tab panels.
 *
 * Expects $hsmon_card, from HSMON_Overview::screenshots().
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

$hsmon_icon    = function ( $device ) {
	if ( 'desktop' === $device ) {
		?>
		<svg class="hsmon-devicon" width="20" height="20" viewBox="0 0 20 20" aria-hidden="true" focusable="false"><rect x="3" y="4" width="14" height="9" rx="1" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M1.5 15.5h17" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
		<?php
	} else {
		?>
		<svg class="hsmon-devicon" width="20" height="20" viewBox="0 0 20 20" aria-hidden="true" focusable="false"><rect x="6" y="2.5" width="8" height="15" rx="1.6" fill="none" stroke="currentColor" stroke-width="1.5"/><path d="M9 15h2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/></svg>
		<?php
	}
};
$hsmon_new_tab = function () {
	?>
	<svg class="hsmon-newtab" width="12" height="12" viewBox="0 0 12 12" aria-hidden="true" focusable="false"><path d="M4.5 2.5h-2v7h7v-2M7 2.5h2.5V5M9.5 2.5 5.5 6.5" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'hera-site-monitor' ); ?></span>
	<?php
};
?>
<section class="hsmon-shotcard hsmon-grid__full" id="hsmon-shots" aria-labelledby="hsmon-shots-title">
	<div class="hsmon-shotcard__head">
		<div class="hsmon-shotcard__intro">
			<div class="hsmon-shotcard__title">
				<h2 id="hsmon-shots-title"><?php esc_html_e( 'Screenshots', 'hera-site-monitor' ); ?></h2>
				<?php if ( $hsmon_card['label'] ) : ?>
					<span class="hsmon-label hsmon-label--<?php echo esc_attr( $hsmon_card['label'][1] ); ?>"><?php echo esc_html( $hsmon_card['label'][0] ); ?></span>
				<?php endif; ?>
			</div>
			<p class="hsmon-shotcard__say"<?php echo $hsmon_card['waiting'] ? ' role="status"' : ''; ?>><?php echo esc_html( $hsmon_card['say'] ); ?><?php HSMON_Admin::help_link( $hsmon_card['help'] ); ?></p>
		</div>
		<div class="hsmon-shotcard__take">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( HSMON_Connection::CAPTURE_ACTION ); ?>" />
				<?php wp_nonce_field( HSMON_Connection::CAPTURE_ACTION ); ?>
				<?php submit_button( __( 'Take new screenshots', 'hera-site-monitor' ), 'secondary', 'hsmon-capture', false, $hsmon_card['take']['disabled'] ? array( 'disabled' => 'disabled' ) : array() ); ?>
			</form>
			<?php if ( '' !== $hsmon_card['take']['note'] ) : ?>
				<p class="hsmon-shotcard__meta"><?php echo esc_html( $hsmon_card['take']['note'] ); ?></p>
			<?php endif; ?>
			<?php $hsmon_refused = HSMON_Admin::capture_notice(); ?>
			<?php if ( '' !== $hsmon_refused ) : ?>
				<p class="hsmon-shotcard__said" role="alert"><?php echo esc_html( $hsmon_refused ); ?></p>
			<?php endif; ?>
		</div>
	</div>

	<div class="hsmon-devtabs" role="tablist" aria-label="<?php esc_attr_e( 'Device', 'hera-site-monitor' ); ?>">
		<?php foreach ( $hsmon_card['screens'] as $hsmon_screen ) : ?>
			<?php $hsmon_open = $hsmon_card['open'] === $hsmon_screen['device']; ?>
			<button type="button" role="tab" class="hsmon-devtab" id="hsmon-tab-<?php echo esc_attr( $hsmon_screen['device'] ); ?>" aria-selected="<?php echo $hsmon_open ? 'true' : 'false'; ?>" aria-controls="hsmon-panel-<?php echo esc_attr( $hsmon_screen['device'] ); ?>" tabindex="<?php echo $hsmon_open ? '0' : '-1'; ?>">
				<?php $hsmon_icon( $hsmon_screen['device'] ); ?>
				<span class="hsmon-devtab__name"><?php echo esc_html( $hsmon_screen['name'] ); ?></span>
				<?php if ( $hsmon_screen['chip'] ) : ?>
					<span class="hsmon-chip hsmon-chip--<?php echo esc_attr( $hsmon_screen['chip'][1] ); ?>"><span class="hsmon-chip__dot" aria-hidden="true"></span><?php echo esc_html( $hsmon_screen['chip'][0] ); ?></span>
				<?php endif; ?>
			</button>
		<?php endforeach; ?>
	</div>

	<?php foreach ( $hsmon_card['screens'] as $hsmon_screen ) : ?>
		<div class="hsmon-devpanel<?php echo $hsmon_card['open'] === $hsmon_screen['device'] ? ' is-open' : ''; ?>" id="hsmon-panel-<?php echo esc_attr( $hsmon_screen['device'] ); ?>">
			<h3 class="hsmon-devpanel__name"><?php $hsmon_icon( $hsmon_screen['device'] ); ?><?php echo esc_html( $hsmon_screen['name'] ); ?></h3>
			<div class="hsmon-devpanel__body">
				<div class="hsmon-devpanel__details">
					<div class="hsmon-devpanel__lead">
						<?php if ( $hsmon_screen['label'] ) : ?>
							<span class="hsmon-label hsmon-label--<?php echo esc_attr( $hsmon_screen['label'][1] ); ?>"><?php echo esc_html( $hsmon_screen['label'][0] ); ?></span>
						<?php endif; ?>
						<p class="hsmon-devpanel__say"><?php echo esc_html( $hsmon_screen['say'] ); ?><?php HSMON_Admin::help_link( $hsmon_screen['help'] ); ?></p>
						<?php if ( $hsmon_screen['jumps'] ) : ?>
							<button type="button" class="hsmon-showchange" aria-controls="hsmon-screen-<?php echo esc_attr( $hsmon_screen['device'] ); ?>" data-jumps="<?php echo esc_attr( implode( ' ', $hsmon_screen['jumps'] ) ); ?>" data-first="<?php esc_attr_e( 'Show the change', 'hera-site-monitor' ); ?>" data-next="<?php esc_attr_e( 'Show the next change', 'hera-site-monitor' ); ?>"><svg class="hsmon-showchange__icon" width="14" height="14" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><rect x="2" y="3.5" width="10" height="7" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.6"/></svg><span class="hsmon-showchange__text"><?php esc_html_e( 'Show the change', 'hera-site-monitor' ); ?></span></button>
						<?php endif; ?>
					</div>
					<?php if ( $hsmon_screen['rows'] ) : ?>
						<dl class="hsmon-devpanel__facts">
							<?php foreach ( $hsmon_screen['rows'] as $hsmon_row ) : ?>
								<dt><?php echo esc_html( $hsmon_row[0] ); ?></dt>
								<dd><?php echo esc_html( $hsmon_row[1] ); ?></dd>
							<?php endforeach; ?>
						</dl>
					<?php endif; ?>
					<?php if ( $hsmon_screen['main'] || '' !== $hsmon_screen['full'] ) : ?>
						<div class="hsmon-devpanel__actions">
							<?php if ( $hsmon_screen['main'] ) : ?>
								<a class="button<?php echo $hsmon_screen['main'][2] ? ' button-primary' : ''; ?> hsmon-devpanel__main" href="<?php echo esc_url( $hsmon_screen['main'][0] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $hsmon_screen['main'][1] ); ?><?php $hsmon_new_tab(); ?></a>
							<?php endif; ?>
							<?php if ( '' !== $hsmon_screen['full'] ) : ?>
								<a class="hsmon-devpanel__full" href="<?php echo esc_url( $hsmon_screen['full'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open full size', 'hera-site-monitor' ); ?><?php $hsmon_new_tab(); ?></a>
							<?php endif; ?>
						</div>
					<?php endif; ?>
					<?php if ( '' !== $hsmon_screen['note'] ) : ?>
						<p class="hsmon-devpanel__note"><?php echo esc_html( $hsmon_screen['note'] ); ?></p>
					<?php endif; ?>
				</div>
				<div class="hsmon-devpanel__stage">
					<figure class="hsmon-device hsmon-device--<?php echo esc_attr( $hsmon_screen['device'] ); ?>">
						<?php if ( 'desktop' === $hsmon_screen['device'] ) : ?>
							<div class="hsmon-laptop">
								<div class="hsmon-laptop__lid"><?php require HSMON_PLUGIN_DIR . 'admin/views/part-screen.php'; ?></div>
								<div class="hsmon-laptop__base" aria-hidden="true"></div>
							</div>
						<?php else : ?>
							<div class="hsmon-phone"><?php require HSMON_PLUGIN_DIR . 'admin/views/part-screen.php'; ?></div>
						<?php endif; ?>
					</figure>
				</div>
			</div>
		</div>
	<?php endforeach; ?>

	<?php if ( $hsmon_card['others'] ) : ?>
		<div class="hsmon-shotcard__others">
			<h3><?php esc_html_e( 'Other pages', 'hera-site-monitor' ); ?></h3>
			<ul class="hsmon-shots">
				<?php foreach ( $hsmon_card['others'] as $hsmon_other ) : ?>
					<li class="hsmon-shot">
						<?php if ( '' !== $hsmon_other['thumb'] ) : ?>
							<img src="<?php echo esc_url( $hsmon_other['thumb'] ); ?>" alt="<?php echo esc_attr( $hsmon_other['name'] ); ?>" loading="lazy" referrerpolicy="no-referrer" />
						<?php endif; ?>
						<span>
							<strong><?php echo esc_html( $hsmon_other['name'] ); ?></strong>
							<span class="hsmon-label hsmon-label--<?php echo esc_attr( $hsmon_other['label'][1] ); ?>"><?php echo esc_html( $hsmon_other['label'][0] ); ?></span>
							<?php if ( '' !== $hsmon_other['review'] ) : ?>
								<a class="hsmon-shot__link" href="<?php echo esc_url( $hsmon_other['review'] ); ?>" target="_blank" rel="noopener"><?php echo $hsmon_other['changed'] ? esc_html__( 'Review in HeraPress', 'hera-site-monitor' ) : esc_html__( 'Open in HeraPress', 'hera-site-monitor' ); ?><?php $hsmon_new_tab(); ?></a>
							<?php endif; ?>
							<?php if ( '' !== $hsmon_other['note'] ) : ?>
								<span class="hsmon-shot__note"><?php echo esc_html( $hsmon_other['note'] ); ?></span>
							<?php endif; ?>
						</span>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
	<?php endif; ?>

	<?php if ( $hsmon_card['boxes'] || '' !== $hsmon_card['checked'] ) : ?>
		<div class="hsmon-shotcard__foot">
			<?php if ( $hsmon_card['boxes'] ) : ?>
				<span class="hsmon-shotcard__key"><span class="hsmon-shotcard__swatch" aria-hidden="true"></span><?php esc_html_e( 'Changed since the approved look', 'hera-site-monitor' ); ?></span>
			<?php endif; ?>
			<?php if ( $hsmon_card['marks'] ) : ?>
				<span class="hsmon-shotcard__key"><span class="hsmon-shotcard__swatch hsmon-shotcard__swatch--mark" aria-hidden="true"></span><?php esc_html_e( 'Where on the page it changed', 'hera-site-monitor' ); ?></span>
			<?php endif; ?>
			<?php if ( '' !== $hsmon_card['checked'] ) : ?>
				<span><?php echo esc_html( $hsmon_card['checked'] ); ?></span>
			<?php endif; ?>
		</div>
	<?php endif; ?>
</section>
