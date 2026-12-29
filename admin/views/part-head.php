<?php
/**
 * The top of every Site Monitor screen: the Hera mark, the title, the
 * screen's actions and the tabs between the screens.
 *
 * Expects $hsmon_head: screen (a page slug), title, help (documentation
 * address), and optionally status (from HSMON_Overview::status()) and check
 * (whether to show Check pages now).
 *
 * @package HeraSiteMonitor
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="hsmon-head">
	<span class="hsmon-mark" aria-hidden="true"></span>
	<h1><?php echo esc_html( $hsmon_head['title'] ); ?></h1>
	<?php if ( ! empty( $hsmon_head['status'] ) ) : ?>
		<span class="hsmon-label hsmon-label--lg hsmon-label--<?php echo esc_attr( $hsmon_head['status']['state'] ); ?>"><?php echo esc_html( $hsmon_head['status']['word'] ); ?></span>
	<?php endif; ?>
	<div class="hsmon-head__actions">
		<?php if ( ! empty( $hsmon_head['check'] ) ) : ?>
			<?php $hsmon_listed = count( HSMON_Page_Check::pages() ); ?>
			<?php /* translators: %s: number of pages. */ ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="hsmon-check-now" data-hsmon-busy="<?php echo esc_attr( sprintf( _n( 'Checking %s page. This usually takes less than a minute.', 'Checking %s pages. This usually takes less than a minute.', $hsmon_listed, 'hera-site-monitor' ), number_format_i18n( $hsmon_listed ) ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( HSMON_Admin::CHECK_ACTION ); ?>" />
				<input type="hidden" name="hsmon_back" value="<?php echo esc_attr( $hsmon_head['screen'] ); ?>" />
				<?php wp_nonce_field( HSMON_Admin::CHECK_ACTION ); ?>
				<span class="hsmon-busy" role="status"></span>
				<button type="submit" class="button"><span class="dashicons dashicons-update" aria-hidden="true"></span><?php esc_html_e( 'Check pages now', 'hera-site-monitor' ); ?></button>
			</form>
		<?php endif; ?>
		<a class="hsmon-head__link" href="<?php echo esc_url( $hsmon_head['help'] ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Help', 'hera-site-monitor' ); ?></a>
	</div>
</div>
<hr class="wp-header-end">
<?php HSMON_Admin::tabs( $hsmon_head['screen'] ); ?>
