<?php
/**
 * One screen of the Screenshots card: the whole page, which scrolls on hover,
 * and which the card's script makes a button that stays scrolled on a click
 * and that Show the change can take to a box; one still picture; or an empty
 * screen, which says why. While new screenshots are on their way it is dimmed
 * under a progress bar.
 *
 * Expects $hsmon_screen, one of HSMON_Overview::screenshots()'s screens.
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;

$hsmon_srcset = array();
foreach ( $hsmon_screen['srcset'] as $hsmon_source ) {
	$hsmon_srcset[] = esc_url( $hsmon_source[0] ) . ' ' . absint( $hsmon_source[1] ) . 'w';
}
?>
<?php if ( 'scroll' === $hsmon_screen['kind'] ) : ?>
	<div class="hsmon-screen hsmon-screen--scroll" id="hsmon-screen-<?php echo esc_attr( $hsmon_screen['device'] ); ?>" data-label="<?php echo esc_attr( $hsmon_screen['press'] ); ?>">
		<span class="hsmon-screen__page">
			<img src="<?php echo esc_url( $hsmon_screen['src'] ); ?>"<?php echo $hsmon_srcset ? ' srcset="' . esc_attr( implode( ', ', $hsmon_srcset ) ) . '" sizes="' . esc_attr( $hsmon_screen['sizes'] ) . '"' : ''; ?> width="<?php echo esc_attr( $hsmon_screen['width'] ); ?>" height="<?php echo esc_attr( $hsmon_screen['height'] ); ?>" alt="<?php echo esc_attr( $hsmon_screen['alt'] ); ?>" loading="lazy" referrerpolicy="no-referrer" />
			<?php foreach ( $hsmon_screen['boxes'] as $hsmon_box ) : ?>
				<span class="hsmon-screen__box" style="<?php echo esc_attr( $hsmon_box ); ?>"></span>
			<?php endforeach; ?>
		</span>
		<span class="hsmon-screen__track" aria-hidden="true">
			<?php foreach ( $hsmon_screen['marks'] as $hsmon_mark ) : ?>
				<span class="hsmon-screen__mark" style="<?php echo esc_attr( $hsmon_mark ); ?>"></span>
			<?php endforeach; ?>
			<span class="hsmon-screen__thumb" style="<?php echo esc_attr( $hsmon_screen['track'] ); ?>"></span>
		</span>
		<span class="hsmon-screen__hint" aria-hidden="true"><span class="hsmon-hover" data-click="<?php esc_attr_e( 'Hover or click to scroll', 'hera-site-monitor' ); ?>"><?php esc_html_e( 'Hover to scroll', 'hera-site-monitor' ); ?></span><span class="hsmon-touch"><?php esc_html_e( 'Tap to scroll', 'hera-site-monitor' ); ?></span></span>
	</div>
<?php else : ?>
	<div class="hsmon-screen hsmon-screen--<?php echo esc_attr( $hsmon_screen['kind'] ); ?><?php echo $hsmon_screen['busy'] ? ' is-busy' : ''; ?>">
		<?php if ( 'still' === $hsmon_screen['kind'] ) : ?>
			<span class="hsmon-screen__page">
				<?php if ( $hsmon_screen['width'] ) : ?>
					<img src="<?php echo esc_url( $hsmon_screen['src'] ); ?>"<?php echo $hsmon_srcset ? ' srcset="' . esc_attr( implode( ', ', $hsmon_srcset ) ) . '" sizes="' . esc_attr( $hsmon_screen['sizes'] ) . '"' : ''; ?> width="<?php echo esc_attr( $hsmon_screen['width'] ); ?>" height="<?php echo esc_attr( $hsmon_screen['height'] ); ?>" alt="<?php echo esc_attr( $hsmon_screen['alt'] ); ?>" loading="lazy" referrerpolicy="no-referrer" />
				<?php else : ?>
					<img src="<?php echo esc_url( $hsmon_screen['src'] ); ?>" alt="<?php echo esc_attr( $hsmon_screen['alt'] ); ?>" loading="lazy" referrerpolicy="no-referrer" />
				<?php endif; ?>
				<?php foreach ( $hsmon_screen['boxes'] as $hsmon_box ) : ?>
					<span class="hsmon-screen__box" style="<?php echo esc_attr( $hsmon_box ); ?>" aria-hidden="true"></span>
				<?php endforeach; ?>
			</span>
		<?php elseif ( '' !== $hsmon_screen['empty'] ) : ?>
			<span class="hsmon-screen__empty"><?php echo esc_html( $hsmon_screen['empty'] ); ?></span>
		<?php endif; ?>
		<?php if ( $hsmon_screen['busy'] ) : ?>
			<span class="hsmon-screen__busy" aria-hidden="true">
				<span class="hsmon-screen__bar"></span>
				<span class="hsmon-screen__pill"><?php esc_html_e( 'Taking a new screenshot', 'hera-site-monitor' ); ?></span>
			</span>
		<?php endif; ?>
	</div>
<?php endif; ?>
